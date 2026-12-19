<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Soft1\Soft1Exception;

/**
 * Ενδοδιακίνηση αποθέματος: από ενημερωτικό χώρο (π.χ. Showroom) προς χώρο κατανομής (π.χ. Αποθήκη 1000)
 * με ένα παραστατικό ITEDOC ανά χώρο προέλευσης (αποθήκη προέλευσης και προορισμού στο ίδιο παραστατικό).
 * Στέλνεται στη custom υπηρεσία «transfer» (ή setData στο τυπικό API) μέσω του outbox (kind = transfer).
 */
final class Transfers
{
    public const QTY = ['short' => 'Μόνο την έλλειψη (ζήτηση − απόθεμα κατανομής)', 'all' => 'Όλο το απόθεμα του χώρου προέλευσης'];

    /** @return array{object:string, series:int, to:string, qty:string, sources:list<string>, header:array} */
    public static function config(): array
    {
        $c = (array) App::config('soft1.transfer', []);
        $mains = Stores::mains();
        $to = preg_replace('/\D/', '', (string) ($c['to'] ?? '')) ?: $mains[0];
        return [
            'object' => (string) ($c['object'] ?? '') ?: 'ITEDOC',
            'series' => (int) ($c['series'] ?? 0),
            'to' => $to,
            'qty' => isset(self::QTY[$c['qty'] ?? '']) ? (string) $c['qty'] : 'short',
            'sources' => array_values(array_map('strval', (array) ($c['sources'] ?? []))),
            'header' => (array) ($c['header'] ?? []),
        ];
    }

    /** Μπορεί να σταλεί; null = ναι, αλλιώς ο λόγος. */
    public static function blocker(): ?string
    {
        if (self::config()['series'] <= 0) {
            return 'Ορίστε σειρά ενδοδιακίνησης στις Ρυθμίσεις → Παραστατικά.';
        }
        if (App::config('soft1.mode') === 'live' && App::config('soft1.api') !== 'standard' && trim((string) (((array) App::config('soft1.endpoints'))['transfer'] ?? '')) === '') {
            return 'Ορίστε την custom υπηρεσία ενδοδιακίνησης στις Ρυθμίσεις → Σύνδεση SoftOne.';
        }
        return null;
    }

    /** Χώροι από τους οποίους επιτρέπεται μεταφορά (οι ενημερωτικοί· όλοι, αν δεν έχει επιλεγεί κάποιος). @return list<string> */
    public static function sources(): array
    {
        $mains = Stores::mains();
        $sel = self::config()['sources'];
        return array_values(array_filter(Stores::seen(), static fn($c) => !in_array($c, $mains, true) && ($sel === [] || in_array($c, $sel, true))));
    }

    /** Τεμάχια που βρίσκονται σε μεταφορά (αποστέλλονται ή «προς έλεγχο»), ανά είδος. @return array<int,float> */
    public static function inflight(): array
    {
        $out = [];
        foreach (App::db()->all("SELECT items FROM transfers WHERE tenant_id = {T} AND status IN ('sending', 'uncertain')") as $t) {
            foreach ((array) json_decode((string) $t['items'], true) as $l) {
                $out[(int) $l['mtrl']] = ($out[(int) $l['mtrl']] ?? 0.0) + (float) $l['qty'];
            }
        }
        return $out;
    }

    /** Πρόσφατες ενδοδιακινήσεις ανά είδος (σε μεταφορά ή σταλμένες τις τελευταίες 24 ώρες). @return array<int, list<array{status:string, doc:?string, qty:float, from:string}>> */
    public static function recentByMtrl(): array
    {
        $out = [];
        $since = date('Y-m-d H:i:s', time() - 86400);
        foreach (App::db()->all("SELECT id, status, doc, from_store, items FROM transfers WHERE tenant_id = {T} AND (status IN ('sending', 'uncertain', 'failed') OR (status = 'sent' AND created_at >= ?)) ORDER BY id DESC LIMIT 300", [$since]) as $t) {
            foreach ((array) json_decode((string) $t['items'], true) as $l) {
                $out[(int) $l['mtrl']][] = ['id' => (int) $t['id'], 'status' => (string) $t['status'], 'doc' => $t['doc'], 'qty' => (float) $l['qty'], 'from' => (string) $t['from_store']];
            }
        }
        return $out;
    }

    /**
     * Προτεινόμενες γραμμές μεταφοράς για τα είδη της αναφοράς (ή μόνο για τα $mtrls).
     * Με «μόνο την έλλειψη» η ποσότητα μοιράζεται στους χώρους προέλευσης, πρώτα από όποιον έχει περισσότερα.
     * @return list<array{mtrl:int, from:string, qty:float, max:float, code:string, name:string, color:?string, size:?string, bin:?string}>
     */
    public static function suggest(?array $mtrls = null, ?string $mode = null): array
    {
        $mode ??= self::config()['qty'];
        $src = self::sources();
        $fly = self::inflight();
        $want = $mtrls === null ? null : array_flip(array_map('intval', $mtrls));
        $out = [];
        foreach (StoreReport::build()['rows'] as $r) {
            if ($want !== null && !isset($want[$r['mtrl']])) {
                continue;
            }
            $avail = [];
            foreach ($src as $c) {
                if (($q = (float) ($r['stores'][$c] ?? 0)) > 0) {
                    $avail[$c] = $q;
                }
            }
            if (!$avail) {
                continue;
            }
            arsort($avail);
            $left = $mode === 'all' ? INF : max(0.0, $r['short'] - ($fly[$r['mtrl']] ?? 0.0));
            foreach ($avail as $c => $q) {
                if ($left <= 0) {
                    break;
                }
                $take = min($q, $left);
                $left -= $take;
                $out[] = ['mtrl' => (int) $r['mtrl'], 'from' => (string) $c, 'qty' => $take, 'max' => $q, 'code' => $r['code'], 'name' => $r['name'],
                    'color' => $r['color'], 'size' => $r['size'], 'bin' => $r['bin']];
            }
        }
        return $out;
    }

    /**
     * Δημιουργία ενδοδιακινήσεων: ένα παραστατικό ανά χώρο προέλευσης.
     * @param list<array{mtrl:int|string, from:string, qty:float|string}> $lines
     * @return list<array{id:int, from:string, status:string, doc:?string, error:?string, qty:float, lines:int}>
     */
    public function create(array $lines, string $note = ''): array
    {
        if ($why = self::blocker()) {
            throw new \RuntimeException($why);
        }
        $db = App::db();
        $cfg = self::config();
        $src = self::sources();
        $groups = [];
        foreach ($lines as $l) {
            $mtrl = (int) ($l['mtrl'] ?? 0);
            $from = preg_replace('/\D/', '', (string) ($l['from'] ?? ''));
            $qty = round((float) str_replace(',', '.', (string) ($l['qty'] ?? 0)), 3);
            if ($mtrl <= 0 || $qty <= 0) {
                continue;
            }
            if (!in_array($from, $src, true)) {
                throw new \RuntimeException('Ο χώρος ' . $from . ' δεν επιτρέπεται ως προέλευση ενδοδιακίνησης.');
            }
            $groups[$from][$mtrl] = ($groups[$from][$mtrl] ?? 0.0) + $qty;
        }
        if (!$groups) {
            throw new \RuntimeException('Δεν επιλέχθηκε καμία ποσότητα για μεταφορά.');
        }
        $out = [];
        foreach ($groups as $from => $items) {
            $rows = [];
            $total = 0.0;
            foreach ($items as $mtrl => $qty) {
                $st = $db->one('SELECT qty, stores FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$mtrl]);
                $have = (float) (((array) json_decode((string) ($st['stores'] ?? ''), true))[$from] ?? 0);
                $l = $db->one('SELECT mtrl, erp_mtrl, dim1, dim2, dim3, item_code, item_name, color, size, bin FROM order_lines WHERE tenant_id = {T} AND mtrl = ? ORDER BY id DESC LIMIT 1', [$mtrl])
                    ?? throw new \RuntimeException('Το είδος ' . $mtrl . ' δεν βρέθηκε.');
                if ($qty > $have + 0.0001) {
                    throw new \RuntimeException($l['item_code'] . ': ζητήθηκαν ' . StockFix::q($qty) . ' τεμ. αλλά ο χώρος ' . Stores::label((string) $from) . ' έχει ' . StockFix::q($have) . '.');
                }
                $rows[] = ['mtrl' => (int) $mtrl, 'erp_mtrl' => $l['erp_mtrl'] !== null ? (int) $l['erp_mtrl'] : null, 'dim1' => $l['dim1'], 'dim2' => $l['dim2'], 'dim3' => $l['dim3'],
                    'code' => (string) $l['item_code'], 'name' => (string) $l['item_name'], 'color' => $l['color'], 'size' => $l['size'], 'bin' => $l['bin'], 'qty' => $qty, 'have' => $have];
                $total += $qty;
            }
            $id = $db->insert('transfers', ['from_store' => (string) $from, 'to_store' => $cfg['to'], 'qty' => $total, 'items' => json_encode($rows, JSON_UNESCAPED_UNICODE),
                'note' => mb_substr(trim($note), 0, 255) ?: null, 'status' => 'pending', 'created_by' => Auth::id(), 'created_at' => now()]);
            $out[] = ['id' => $id, 'from' => (string) $from, 'qty' => $total, 'lines' => count($rows)] + $this->send($id);
        }
        return $out;
    }

    /** Payload του ITEDOC για μία ενδοδιακίνηση. */
    public function payload(array $t): array
    {
        $cfg = self::config();
        $lines = (array) json_decode((string) $t['items'], true);
        $from = (string) $t['from_store'];
        $to = (string) $t['to_store'];
        $head = array_merge(['SERIES' => $cfg['series'],
            'COMMENTS' => 'Softify Picking · ενδοδιακίνηση ' . Stores::label($from) . ' → ' . Stores::label($to) . ($t['note'] ? ' · ' . $t['note'] : '')], $cfg['header']);
        $ite = [];
        $ctxLines = [];
        foreach ($lines as $l) {
            $row = array_filter(['MTRL' => (int) ($l['erp_mtrl'] ?: $l['mtrl']), 'QTY1' => (float) $l['qty'],
                'MTRDIM1' => (int) $l['dim1'] ?: null, 'MTRDIM2' => (int) $l['dim2'] ?: null, 'MTRDIM3' => (int) $l['dim3'] ?: null], static fn($v) => $v !== null);
            $ite[] = $row;
            $ctxLines[] = $row + ['ITEM_CODE' => $l['code'], 'ITEM_NAME' => $l['name'], 'COLOR' => (string) $l['color'], 'SIZE' => (string) $l['size'], 'BIN' => (string) $l['bin'], 'FROM_QTY' => (float) ($l['have'] ?? 0)];
        }
        return [
            $cfg['object'] => [$head],
            'MTRDOC' => [['WHOUSE' => (int) $from, 'WHOUSESEC' => (int) $to]],
            'ITELINES' => $ite,
            // Μεταβλητές {TRANSFER.*} και {LINE.*} για τη σύνθεση payload· δεν στέλνεται στο SoftOne
            'SOFTIFY' => ['TRANSFER' => ['ID' => (int) ($t['id'] ?? 0), 'FROM' => $from, 'TO' => $to, 'FROM_NAME' => Stores::label($from), 'TO_NAME' => Stores::label($to),
                'QTY' => (float) $t['qty'], 'LINES' => count($ite), 'NOTE' => (string) ($t['note'] ?? ''), 'USER_ID' => (int) ($t['created_by'] ?? 0)], '@lines' => $ctxLines],
        ];
    }

    /**
     * Αποστολή στο SoftOne. Σε timeout: «προς έλεγχο» στο outbox, χωρίς νέα αποστολή.
     * @return array{status:string, doc:?string, error:?string}
     */
    public function send(int $id): array
    {
        $db = App::db();
        $t = $db->one('SELECT * FROM transfers WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Η ενδοδιακίνηση δεν βρέθηκε.');
        if (!in_array($t['status'], ['pending', 'failed'], true)) {
            throw new \RuntimeException('Η ενδοδιακίνηση δεν είναι σε αναμονή.');
        }
        $object = self::config()['object'];
        $payload = $this->payload($t);
        $job = $db->insert('outbox', ['kind' => 'transfer', 'findoc' => null, 'payload' => json_encode(['object' => $object, 'data' => $payload, 'transfer' => $id], JSON_UNESCAPED_UNICODE),
            'status' => 'sending', 'attempts' => 1, 'created_at' => now()]);
        $db->update('transfers', ['status' => 'sending', 'outbox_id' => $job, 'error' => null], 'id = ?', [$id]);
        $label = Stores::label((string) $t['from_store']) . ' → ' . Stores::label((string) $t['to_store']);
        try {
            $r = App::soft1()->setData($object, $payload);
        } catch (Soft1Exception $e) {
            $st = $e->uncertain ? 'uncertain' : 'failed';
            $db->update('outbox', ['status' => $st, 'last_error' => $e->getMessage()], 'id = ?', [$job]);
            $db->update('transfers', ['status' => $st, 'error' => mb_substr($e->getMessage(), 0, 255)], 'id = ?', [$id]);
            Audit::log('stock.transfer_failed', 'T' . $id, ['error' => $e->getMessage(), 'uncertain' => $e->uncertain], 'Ενδοδιακίνηση ' . $label . ': ' . $e->getMessage(), 'warn', 'picking');
            return ['status' => $st, 'doc' => null, 'error' => $e->getMessage()];
        }
        $doc = (string) ($r['fincode'] ?: $r['id']);
        $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode($r, JSON_UNESCAPED_UNICODE)], 'id = ?', [$job]);
        $this->done($t, $doc);
        return ['status' => 'sent', 'doc' => $doc, 'error' => null];
    }

    /** Ολοκλήρωση: το τοπικό απόθεμα ενημερώνεται αμέσως (μέχρι τον επόμενο συγχρονισμό), audit. */
    public function done(array $t, string $doc): void
    {
        $db = App::db();
        $db->update('transfers', ['status' => 'sent', 'doc' => $doc, 'error' => null, 'sent_at' => now()], 'id = ?', [$t['id']]);
        $from = (string) $t['from_store'];
        $to = (string) $t['to_store'];
        $toMain = Stores::isMain($to);
        foreach ((array) json_decode((string) $t['items'], true) as $l) {
            $st = $db->one('SELECT qty, stores FROM stock WHERE tenant_id = {T} AND mtrl = ?', [(int) $l['mtrl']]);
            if (!$st) {
                continue;
            }
            $s = (array) json_decode((string) $st['stores'], true);
            $q = (float) $l['qty'];
            $s[$from] = round((float) ($s[$from] ?? 0) - $q, 3);
            if (isset($s[$to]) || $toMain) {
                $s[$to] = round((float) ($s[$to] ?? 0) + $q, 3);
            }
            $db->run('UPDATE stock SET qty = ?, stores = ? WHERE tenant_id = {T} AND mtrl = ?',
                [(float) $st['qty'] + ($toMain ? $q : 0), json_encode($s), (int) $l['mtrl']]);
        }
        Audit::log('stock.transfer', 'T' . $t['id'], ['doc' => $doc, 'from' => $from, 'to' => $to, 'qty' => (float) $t['qty']],
            'Ενδοδιακίνηση ' . Stores::label($from) . ' → ' . Stores::label($to) . ' · ' . StockFix::q((float) $t['qty']) . ' τεμ. → ' . $doc, 'info', 'picking');
    }

    /** Από την οθόνη SoftOne: κίνηση «προς έλεγχο» που δημιουργήθηκε / ξαναστέλνεται / ακυρώνεται. */
    public function resolveJob(array $job, string $action, string $doc = ''): string
    {
        $db = App::db();
        $id = (int) ((json_decode((string) $job['payload'], true) ?: [])['transfer'] ?? 0);
        $t = $db->one('SELECT * FROM transfers WHERE tenant_id = {T} AND id = ?', [$id]);
        if ($action === 'done') {
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode(['manual' => $doc], JSON_UNESCAPED_UNICODE)], 'id = ?', [$job['id']]);
            if ($t) {
                $this->done($t, $doc);
            }
            return 'Η ενδοδιακίνηση καταχωρήθηκε ως ολοκληρωμένη.';
        }
        $db->update('outbox', ['status' => 'cancelled', 'last_error' => trim($job['last_error'] . ($action === 'resend' ? ' · ξαναστάλθηκε' : ''))], 'id = ?', [$job['id']]);
        if (!$t) {
            return 'Η κίνηση ακυρώθηκε.';
        }
        $db->update('transfers', ['status' => 'failed'], 'id = ?', [$t['id']]);
        if ($action === 'resend') {
            $r = $this->send((int) $t['id']);
            return $r['status'] === 'sent' ? 'Στάλθηκε: ' . $r['doc'] : 'Αποτυχία: ' . $r['error'];
        }
        $this->cancel((int) $t['id'], 'Ακύρωση από την οθόνη SoftOne');
        return 'Η ενδοδιακίνηση ακυρώθηκε.';
    }

    /** Ακύρωση ενδοδιακίνησης που δεν στάλθηκε (αποτυχία). */
    public function cancel(int $id, string $why = ''): void
    {
        $db = App::db();
        $t = $db->one("SELECT * FROM transfers WHERE tenant_id = {T} AND id = ? AND status IN ('pending', 'failed')", [$id]) ?? throw new \RuntimeException('Η ενδοδιακίνηση δεν μπορεί να ακυρωθεί.');
        $db->update('transfers', ['status' => 'cancelled', 'error' => mb_substr(trim($why), 0, 255) ?: null], 'id = ?', [$id]);
        Audit::log('stock.transfer_cancel', 'T' . $id, ['why' => $why], 'Ακύρωση ενδοδιακίνησης T' . $id, 'info', 'picking');
    }

    /** @return list<array> τελευταίες ενδοδιακινήσεις με τον χρήστη */
    public static function recent(int $limit = 12): array
    {
        return App::db()->all('SELECT t.*, u.name AS user_name FROM transfers t LEFT JOIN users u ON u.tenant_id = t.tenant_id AND u.id = t.created_by
            WHERE t.tenant_id = {T} ORDER BY t.id DESC LIMIT ' . max(1, min(100, $limit)));
    }
}
