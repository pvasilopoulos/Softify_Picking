<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Soft1\Soft1Exception;

/**
 * Καταμέτρηση στο ράφι → διόρθωση αποθέματος στο SoftOne.
 * Η διαφορά (μετρήθηκαν − σύστημα) στέλνεται ως παραστατικό αποθήκης (π.χ. ITEDOC) με σειρά μείωσης ή αύξησης,
 * αμέσως ή μετά από έγκριση (Ρυθμίσεις → Παραστατικά). Κάθε αποστολή περνά από το outbox (kind = stockfix).
 */
final class StockFix
{
    public const MODES = ['approval' => 'Με έγκριση (δικαίωμα «Έγκριση διόρθωσης αποθέματος»)', 'auto' => 'Αυτόματα, μόλις καταχωριστεί η μέτρηση'];

    /** @return array{object:string, series_minus:int, series_plus:int, header:array, mode:string} */
    public static function config(): array
    {
        $c = (array) App::config('soft1.stockfix', []);
        return [
            'object' => (string) ($c['object'] ?? '') ?: 'ITEDOC',
            'series_minus' => (int) ($c['series_minus'] ?? 0),
            'series_plus' => (int) ($c['series_plus'] ?? 0),
            'header' => (array) ($c['header'] ?? []),
            'mode' => isset(self::MODES[$c['mode'] ?? '']) ? (string) $c['mode'] : 'approval',
        ];
    }

    /** Έχει οριστεί σειρά για την κατεύθυνση της διαφοράς; */
    public static function ready(float $diff): bool
    {
        $c = self::config();
        return $diff < 0 ? $c['series_minus'] > 0 : ($diff > 0 ? $c['series_plus'] > 0 : true);
    }

    /**
     * Καταχώριση μέτρησης για ένα είδος.
     * Χωρίς διαφορά: οι αποκλίσεις κλείνουν («Βρέθηκε»). Με διαφορά: εκκρεμεί έγκριση ή στέλνεται αμέσως.
     * @return array{id:int, status:string, diff:float, doc:?string, error:?string}
     */
    public function count(int $mtrl, float $counted, string $note = ''): array
    {
        $db = App::db();
        if ($db->value("SELECT 1 FROM stock_counts WHERE tenant_id = {T} AND mtrl = ? AND status IN ('pending', 'sending', 'uncertain')", [$mtrl])) {
            throw new \RuntimeException('Υπάρχει ήδη μέτρηση σε αναμονή για αυτό το είδος.');
        }
        $l = $db->one('SELECT mtrl, erp_mtrl, dim1, dim2, dim3, item_code, item_name, color, size, bin FROM order_lines WHERE tenant_id = {T} AND mtrl = ? ORDER BY id DESC LIMIT 1', [$mtrl])
            ?? $db->one('SELECT mtrl, NULL AS erp_mtrl, NULL AS dim1, NULL AS dim2, NULL AS dim3, item_code, item_name, color, size, bin FROM stock_issues WHERE tenant_id = {T} AND mtrl = ? ORDER BY id DESC LIMIT 1', [$mtrl])
            ?? throw new \RuntimeException('Το είδος δεν βρέθηκε.');
        $sys = $db->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$mtrl]);
        $counted = max(0.0, round($counted, 3));
        $diff = round($counted - (float) ($sys ?? 0), 3);
        $id = $db->insert('stock_counts', $l + ['counted' => $counted, 'system_qty' => $sys, 'diff' => $diff, 'note' => mb_substr(trim($note), 0, 255) ?: null,
            'status' => $diff == 0.0 ? 'nochange' : 'pending', 'created_by' => Auth::id(), 'created_at' => now()]);
        Audit::log('stock.count', (string) $l['item_code'], ['counted' => $counted, 'system' => $sys, 'diff' => $diff], 'Μέτρηση ' . $l['item_code'] . ': ' . self::q($counted) . ' (σύστημα ' . ($sys === null ? '—' : self::q((float) $sys)) . ')', 'info', 'picking');
        if ($diff == 0.0) {
            $this->closeIssues($mtrl, 'resolved', 'Καταμέτρηση: ' . self::q($counted) . ' τεμ. — το απόθεμα είναι σωστό');
            return ['id' => $id, 'status' => 'nochange', 'diff' => 0.0, 'doc' => null, 'error' => null];
        }
        if (self::config()['mode'] === 'auto' && self::ready($diff)) {
            return ['id' => $id] + $this->send($id);
        }
        return ['id' => $id, 'status' => 'pending', 'diff' => $diff, 'doc' => null, 'error' => null];
    }

    /** Payload παραστατικού αποθήκης για μία μέτρηση. */
    public function payload(array $c): array
    {
        $cfg = self::config();
        $diff = (float) $c['diff'];
        $head = array_merge(['SERIES' => $diff < 0 ? $cfg['series_minus'] : $cfg['series_plus'],
            'COMMENTS' => 'Softify Picking · καταμέτρηση ' . $c['item_code'] . ($c['bin'] ? ' θέση ' . $c['bin'] : '') . ': ' . self::q((float) $c['counted']) . ' (σύστημα ' . self::q((float) $c['system_qty']) . ')'], $cfg['header']);
        return [
            $cfg['object'] => [$head],
            'ITELINES' => [array_filter(['MTRL' => (int) ($c['erp_mtrl'] ?: $c['mtrl']), 'QTY1' => abs($diff),
                'MTRDIM1' => (int) $c['dim1'] ?: null, 'MTRDIM2' => (int) $c['dim2'] ?: null, 'MTRDIM3' => (int) $c['dim3'] ?: null], static fn($v) => $v !== null)],
            // Μεταβλητές {COUNT.*} για τη σύνθεση payload· δεν στέλνεται στο SoftOne
            'SOFTIFY' => ['COUNT' => ['ID' => (int) ($c['id'] ?? 0), 'MTRL' => (int) ($c['erp_mtrl'] ?: $c['mtrl']), 'ITEM_CODE' => (string) $c['item_code'], 'ITEM_NAME' => (string) ($c['item_name'] ?? ''),
                'COLOR' => (string) ($c['color'] ?? ''), 'SIZE' => (string) ($c['size'] ?? ''), 'BIN' => (string) ($c['bin'] ?? ''), 'COUNTED' => (float) $c['counted'], 'SYSTEM' => (float) $c['system_qty'],
                'DIFF' => $diff, 'QTY' => abs($diff), 'DIRECTION' => $diff < 0 ? 'minus' : 'plus', 'NOTE' => (string) ($c['note'] ?? ''), 'USER_ID' => (int) ($c['created_by'] ?? 0)]],
        ];
    }

    /**
     * Αποστολή στο SoftOne (έγκριση ή αυτόματα). Σε timeout: «προς έλεγχο» στο outbox, χωρίς νέα αποστολή.
     * @return array{status:string, diff:float, doc:?string, error:?string}
     */
    public function send(int $id): array
    {
        $db = App::db();
        $c = $db->one('SELECT * FROM stock_counts WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Η μέτρηση δεν βρέθηκε.');
        if (!in_array($c['status'], ['pending', 'failed'], true)) {
            throw new \RuntimeException('Η μέτρηση δεν είναι σε αναμονή.');
        }
        $diff = (float) $c['diff'];
        if (!self::ready($diff)) {
            throw new \RuntimeException('Ορίστε σειρά ' . ($diff < 0 ? 'μείωσης' : 'αύξησης') . ' αποθέματος στις Ρυθμίσεις → Παραστατικά.');
        }
        $object = self::config()['object'];
        $payload = $this->payload($c);
        $job = $db->insert('outbox', ['kind' => 'stockfix', 'findoc' => null, 'payload' => json_encode(['object' => $object, 'data' => $payload, 'count' => $id], JSON_UNESCAPED_UNICODE),
            'status' => 'sending', 'attempts' => 1, 'created_at' => now()]);
        $db->update('stock_counts', ['status' => 'sending', 'outbox_id' => $job, 'decided_by' => Auth::id(), 'decided_at' => now(), 'error' => null], 'id = ?', [$id]);
        try {
            $r = App::soft1()->setData($object, $payload);
        } catch (Soft1Exception $e) {
            $st = $e->uncertain ? 'uncertain' : 'failed';
            $db->update('outbox', ['status' => $st, 'last_error' => $e->getMessage()], 'id = ?', [$job]);
            $db->update('stock_counts', ['status' => $st, 'error' => mb_substr($e->getMessage(), 0, 255)], 'id = ?', [$id]);
            Audit::log('stock.fix_failed', (string) $c['item_code'], ['error' => $e->getMessage(), 'uncertain' => $e->uncertain], 'Διόρθωση αποθέματος ' . $c['item_code'] . ': ' . $e->getMessage(), 'warn', 'picking');
            return ['status' => $st, 'diff' => $diff, 'doc' => null, 'error' => $e->getMessage()];
        }
        $doc = (string) ($r['fincode'] ?: $r['id']);
        $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode($r, JSON_UNESCAPED_UNICODE)], 'id = ?', [$job]);
        $this->done($c, $doc);
        return ['status' => 'sent', 'diff' => $diff, 'doc' => $doc, 'error' => null];
    }

    /** Ολοκλήρωση: απόθεμα στη μέτρηση (μέχρι τον επόμενο συγχρονισμό), κλείσιμο αποκλίσεων, audit. */
    public function done(array $c, string $doc): void
    {
        $db = App::db();
        $db->update('stock_counts', ['status' => 'sent', 'doc' => $doc, 'error' => null], 'id = ?', [$c['id']]);
        $db->run('UPDATE stock SET qty = ? WHERE tenant_id = {T} AND mtrl = ?', [(float) $c['counted'], $c['mtrl']]);
        $this->closeIssues((int) $c['mtrl'], 'resolved', 'Διόρθωση στο SoftOne ' . $doc . ' (' . ((float) $c['diff'] > 0 ? '+' : '') . self::q((float) $c['diff']) . ')');
        Audit::log('stock.fix', (string) $c['item_code'], ['doc' => $doc, 'diff' => (float) $c['diff'], 'count' => (int) $c['id']], 'Διόρθωση αποθέματος ' . $c['item_code'] . ' ' . self::q((float) $c['diff']) . ' → ' . $doc, 'info', 'picking');
    }

    /** Απόρριψη μέτρησης (οι αποκλίσεις μένουν ανοιχτές για νέα μέτρηση). */
    public function reject(int $id, string $why = ''): void
    {
        $db = App::db();
        $c = $db->one("SELECT * FROM stock_counts WHERE tenant_id = {T} AND id = ? AND status IN ('pending', 'failed')", [$id]) ?? throw new \RuntimeException('Η μέτρηση δεν είναι σε αναμονή.');
        $db->update('stock_counts', ['status' => 'rejected', 'decided_by' => Auth::id(), 'decided_at' => now(), 'error' => mb_substr(trim($why), 0, 255) ?: null], 'id = ?', [$id]);
        Audit::log('stock.fix_reject', (string) $c['item_code'], ['count' => $id, 'why' => $why], 'Απόρριψη διόρθωσης ' . $c['item_code'], 'info', 'picking');
    }

    /** Από την οθόνη SoftOne: κίνηση «προς έλεγχο» που δημιουργήθηκε / ξαναστέλνεται / ακυρώνεται. */
    public function resolveJob(array $job, string $action, string $doc = ''): string
    {
        $db = App::db();
        $id = (int) ((json_decode((string) $job['payload'], true) ?: [])['count'] ?? 0);
        $c = $db->one('SELECT * FROM stock_counts WHERE tenant_id = {T} AND id = ?', [$id]);
        if ($action === 'done') {
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode(['manual' => $doc], JSON_UNESCAPED_UNICODE)], 'id = ?', [$job['id']]);
            if ($c) {
                $this->done($c, $doc);
            }
            return 'Η διόρθωση αποθέματος καταχωρήθηκε ως ολοκληρωμένη.';
        }
        $db->update('outbox', ['status' => 'cancelled', 'last_error' => trim($job['last_error'] . ($action === 'resend' ? ' · ξαναστάλθηκε' : ''))], 'id = ?', [$job['id']]);
        if (!$c) {
            return 'Η κίνηση ακυρώθηκε.';
        }
        $db->update('stock_counts', ['status' => 'failed'], 'id = ?', [$c['id']]);
        if ($action === 'resend') {
            $r = $this->send((int) $c['id']);
            return $r['status'] === 'sent' ? 'Στάλθηκε: ' . $r['doc'] : 'Αποτυχία: ' . $r['error'];
        }
        $this->reject((int) $c['id'], 'Ακύρωση από την οθόνη SoftOne');
        return 'Η κίνηση ακυρώθηκε· η απόκλιση μένει ανοιχτή.';
    }

    private function closeIssues(int $mtrl, string $status, string $text): void
    {
        App::db()->run("UPDATE stock_issues SET status = ?, resolved_at = ?, resolved_by = ?, resolution = ? WHERE tenant_id = {T} AND mtrl = ? AND status = 'open'",
            [$status, now(), Auth::id(), mb_substr($text, 0, 255), $mtrl]);
    }

    public static function q(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, ',', '.'), '0'), ',');
    }
}
