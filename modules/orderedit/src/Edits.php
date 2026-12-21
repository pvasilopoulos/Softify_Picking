<?php
declare(strict_types=1);

namespace Modules\Orderedit;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;
use App\Soft1\Soft1Exception;

/**
 * Αλλαγές παραγγελιών: διαφορές από τη φόρμα, έλεγχος σύγκρουσης, έγκριση, αποστολή στο SoftOne και τοπική εφαρμογή.
 *
 * Ροή: η φόρμα στέλνει τις τιμές που είδε ο χρήστης (base) και τις νέες. Αν η τρέχουσα τιμή διαφέρει από αυτή που είδε,
 * είναι σύγκρουση και δεν γράφεται τίποτα. Αλλιώς δημιουργείται αίτημα: «προς έγκριση» αν κάποιο πεδίο θέλει έγκριση,
 * διαφορετικά αποστέλλεται αμέσως. Η αποστολή γράφεται πρώτα στο outbox· σε timeout μένει «προς έλεγχο» και δεν ξαναστέλνεται
 * αυτόματα. Η εφαρμογή αλλάζει τις τοπικές τιμές μόνο όταν απαντήσει θετικά το SoftOne και ξαναδιαβάζει την παραγγελία
 * στον επόμενο συγχρονισμό (το SoftOne είναι η αλήθεια).
 */
final class Edits
{
    public const STATUS = [
        'approval' => ['warn', 'Προς έγκριση'], 'conflict' => ['bad', 'Σύγκρουση'], 'sending' => ['info', 'Αποστέλλεται'],
        'done' => ['ok', 'Στο SoftOne'], 'failed' => ['bad', 'Απέτυχε'], 'uncertain' => ['warn', 'Προς έλεγχο στο SoftOne'],
        'rejected' => ['', 'Απορρίφθηκε'], 'cancelled' => ['', 'Ακυρώθηκε'], 'local' => ['info', 'Μόνο τοπικά'],
    ];
    /** Αιτήματα που κρατούν «κλειδωμένα» τα πεδία τους */
    public const OPEN = ['approval', 'conflict', 'sending', 'failed', 'uncertain'];
    public const BULK_MAX = 100;

    public static function order(int $findoc): ?array
    {
        return App::db()->one('SELECT o.*, b.code AS batch_code FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id WHERE o.tenant_id = {T} AND o.findoc = ?', [$findoc]);
    }

    public static function lines(int $findoc): array
    {
        return App::db()->all('SELECT l.*, s.qty AS stock FROM order_lines l LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl WHERE l.tenant_id = {T} AND l.findoc = ? ORDER BY l.linenum', [$findoc]);
    }

    /** Άλλα μεγέθη / χρώματα του ίδιου είδους που γνωρίζει η εφαρμογή (από τις γραμμές παραγγελιών), με απόθεμα. */
    public static function variants(array $line): array
    {
        $db = App::db();
        [$col, $val] = !empty($line['erp_mtrl']) ? ['erp_mtrl', (int) $line['erp_mtrl']] : ['model_code', (string) $line['model_code']];
        if ($val === '' || $val === 0) {
            return [];
        }
        $rows = $db->all("SELECT l.mtrl, MAX(l.erp_mtrl) AS erp_mtrl, MAX(l.dim1) AS dim1, MAX(l.dim2) AS dim2, MAX(l.dim3) AS dim3, MAX(l.item_code) AS item_code,
                MAX(l.item_name) AS item_name, MAX(l.barcode) AS barcode, MAX(l.color) AS color, MAX(l.size) AS size, MAX(l.size_sort) AS size_sort, MAX(l.bin) AS bin,
                MAX(l.image_url) AS image_url, MAX(s.qty) AS stock
            FROM order_lines l LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl
            WHERE l.tenant_id = {T} AND l.$col = ? AND l.mtrl <> ? GROUP BY l.mtrl", [$val, (int) $line['mtrl']]);
        usort($rows, static fn($a, $b) => [(string) $a['color'], (int) $a['size_sort'], (string) $a['size']] <=> [(string) $b['color'], (int) $b['size_sort'], (string) $b['size']]);
        return $rows;
    }

    /** Πεδία της παραγγελίας που έχουν ήδη αλλαγή σε εξέλιξη (προς έγκριση, αποστολή, έλεγχο). @return array<string, array{id:int, status:string}> */
    public static function locked(int $findoc): array
    {
        $out = [];
        foreach (App::db()->all('SELECT r.id, r.status, i.field, i.mtrlines FROM oe_requests r JOIN oe_items i ON i.tenant_id = {T} AND i.request_id = r.id
            WHERE r.tenant_id = {T} AND r.findoc = ? AND r.status IN (' . Db::in(self::OPEN) . ')', [$findoc, ...self::OPEN]) as $r) {
            $out[$r['field'] . ($r['mtrlines'] !== null ? ':' . $r['mtrlines'] : '')] = ['id' => (int) $r['id'], 'status' => (string) $r['status']];
        }
        return $out;
    }

    /** Αποστολή στο SoftOne σε εξέλιξη ή προς έλεγχο για την παραγγελία (τότε δεν γίνεται νέα αλλαγή). */
    public static function busy(int $findoc): ?string
    {
        $s = App::db()->value("SELECT status FROM oe_requests WHERE tenant_id = {T} AND findoc = ? AND status IN ('sending', 'uncertain', 'failed') ORDER BY id DESC LIMIT 1", [$findoc]);
        return match ($s) {
            'sending' => 'Αποστέλλεται ήδη αλλαγή για αυτή την παραγγελία.',
            'uncertain' => 'Μια αλλαγή αυτής της παραγγελίας είναι «προς έλεγχο» στο SoftOne (οθόνη SoftOne). Επιλύστε την πρώτα.',
            'failed' => 'Μια αλλαγή αυτής της παραγγελίας απέτυχε. Ξαναστείλτε ή ακυρώστε την από την οθόνη SoftOne ή τις «Αλλαγές παραγγελιών».',
            default => null,
        };
    }

    /**
     * Διαφορές της φόρμας με τις τρέχουσες τιμές.
     * $in: f[πεδίο] νέα τιμή, base[πεδίο] τιμή που είδε ο χρήστης, q[mtrlines] νέα ποσότητα, qbase[mtrlines], v[mtrlines] νέο SKU (mtrl), vbase[mtrlines]
     * @return array{items:list<array>, errors:array<string,string>, conflicts:list<array>, reason_needed:bool}
     */
    public static function diff(array $o, array $lines, array $in, ?array $user = null): array
    {
        $acc = Fields::access($o, $user);
        $locked = self::locked((int) $o['findoc']);
        $items = $errors = $conflicts = [];
        $reasonNeeded = false;
        foreach (Fields::all() as $k => $f) {
            if ($f['line'] || !array_key_exists($k, (array) ($in['f'] ?? []))) {
                continue;
            }
            $new = Fields::clean($f, $in['f'][$k]);
            $base = Fields::clean($f, $in['base'][$k] ?? '');
            $cur = Fields::value($f, $o);
            if ($new === $base && $new === $cur) {
                continue;
            }
            if ($new === $base) {
                continue;   // ο χρήστης δεν το άλλαξε (η τιμή άλλαξε στο μεταξύ αλλού: δεν μας αφορά)
            }
            if (!$acc[$k]['can']) {
                $errors[$k] = $acc[$k]['why'] ?? 'Δεν έχετε δικαίωμα αλλαγής';
                continue;
            }
            if (isset($locked[$k])) {
                $errors[$k] = 'Υπάρχει ήδη αλλαγή σε εξέλιξη (' . self::STATUS[$locked[$k]['status']][1] . ')';
                continue;
            }
            if ($base !== $cur) {
                $conflicts[] = ['field' => $k, 'label' => $f['label'], 'base' => $base, 'current' => $cur, 'new' => $new];
                continue;
            }
            if ($new === $cur) {
                continue;
            }
            if ($err = Fields::validate($f, $new)) {
                $errors[$k] = $err;
                continue;
            }
            $reasonNeeded = $reasonNeeded || $f['reason'];
            $items[] = ['field' => $k, 'mtrlines' => null, 'old' => $cur, 'new' => $new, 'approval' => $acc[$k]['level'] === 'approve'];
        }
        // Γραμμές ειδών
        $byMl = [];
        foreach ($lines as $l) {
            $byMl[(string) $l['mtrlines']] = $l;
        }
        foreach ((array) ($in['q'] ?? []) as $ml => $q) {
            $l = $byMl[(string) $ml] ?? null;
            if (!$l || trim((string) $q) === '') {
                continue;
            }
            $new = (float) str_replace(',', '.', (string) $q);
            $base = (float) str_replace(',', '.', (string) ($in['qbase'][$ml] ?? $l['qty_open']));
            $cur = (float) $l['qty_open'];
            if (abs($new - $base) < 0.0005) {
                continue;
            }
            $key = 'line_qty:' . $ml;
            if (!$acc['line_qty']['can']) {
                $errors[$key] = $acc['line_qty']['why'] ?? 'Δεν έχετε δικαίωμα αλλαγής ποσότητας';
            } elseif (isset($locked[$key])) {
                $errors[$key] = 'Υπάρχει ήδη αλλαγή σε εξέλιξη για τη γραμμή';
            } elseif (abs($base - $cur) >= 0.0005) {
                $conflicts[] = ['field' => $key, 'label' => 'Ποσότητα · ' . $l['item_code'], 'base' => qty($base), 'current' => qty($cur), 'new' => qty($new)];
            } elseif ($new < 0 || $new > $cur + 0.0005) {
                $errors[$key] = 'Η ποσότητα μόνο μειώνεται (0 έως ' . qty($cur) . ')';
            } elseif ($new + 0.0005 < (float) $l['qty_picked']) {
                $errors[$key] = 'Έχουν μαζευτεί ' . qty($l['qty_picked']) . ' τεμ. — επιστρέψτε τα πρώτα στο ράφι';
            } else {
                $reasonNeeded = $reasonNeeded || Fields::get('line_qty')['reason'];
                $items[] = ['field' => 'line_qty', 'mtrlines' => (int) $ml, 'old' => (string) (0 + $cur), 'new' => (string) (0 + $new), 'approval' => $acc['line_qty']['level'] === 'approve'];
            }
        }
        foreach ((array) ($in['v'] ?? []) as $ml => $sku) {
            $l = $byMl[(string) $ml] ?? null;
            if (!$l || (string) $sku === '' || (int) $sku === (int) ($in['vbase'][$ml] ?? $l['mtrl'])) {
                continue;
            }
            $key = 'line_variant:' . $ml;
            $qItem = array_filter($items, static fn($i) => $i['field'] === 'line_qty' && $i['mtrlines'] === (int) $ml && (float) $i['new'] == 0.0);
            if ($qItem) {
                continue;   // η γραμμή αφαιρείται
            }
            $vs = array_column(self::variants($l), null, 'mtrl');
            if (!$acc['line_variant']['can']) {
                $errors[$key] = $acc['line_variant']['why'] ?? 'Δεν έχετε δικαίωμα αλλαγής μεγέθους / χρώματος';
            } elseif (isset($locked[$key])) {
                $errors[$key] = 'Υπάρχει ήδη αλλαγή σε εξέλιξη για τη γραμμή';
            } elseif ((int) ($in['vbase'][$ml] ?? $l['mtrl']) !== (int) $l['mtrl']) {
                $conflicts[] = ['field' => $key, 'label' => 'Είδος · γραμμή ' . $l['linenum'], 'base' => (string) ($in['vbase'][$ml] ?? ''), 'current' => (string) $l['item_code'], 'new' => (string) $sku];
            } elseif (!isset($vs[(int) $sku])) {
                $errors[$key] = 'Άγνωστο μέγεθος / χρώμα';
            } elseif ((float) $l['qty_picked'] > 0) {
                $errors[$key] = 'Έχει μαζευτεί ήδη · επιστρέψτε το πρώτα στο ράφι';
            } else {
                $v = $vs[(int) $sku];
                $reasonNeeded = $reasonNeeded || Fields::get('line_variant')['reason'];
                $items[] = ['field' => 'line_variant', 'mtrlines' => (int) $ml, 'old' => (string) $l['mtrl'], 'new' => (string) $v['mtrl'], 'approval' => $acc['line_variant']['level'] === 'approve',
                    'old_label' => self::skuLabel($l), 'new_label' => self::skuLabel($v)];
            }
        }
        return ['items' => $items, 'errors' => $errors, 'conflicts' => $conflicts, 'reason_needed' => $reasonNeeded];
    }

    public static function skuLabel(array $l): string
    {
        return trim($l['item_code'] . ' · ' . trim(($l['color'] ?? '') . ' ' . ($l['size'] ?? '')), ' ·');
    }

    /** Ετικέτα αλλαγής για εμφάνιση: [πεδίο, παλιά, νέα]. */
    public static function describe(array $i, array $linesByMl = []): array
    {
        $f = Fields::get((string) $i['field']) ?? ['label' => $i['field'], 'type' => 'text', 'line' => false, 'key' => $i['field']];
        $old = $i['old_value'] ?? $i['old'] ?? null;
        $new = $i['new_value'] ?? $i['new'] ?? null;
        if ($f['line']) {
            $l = $linesByMl[(string) ($i['mtrlines'] ?? '')] ?? null;
            $name = $l ? $l['item_code'] : 'γραμμή ' . ($i['mtrlines'] ?? '');
            if ($i['field'] === 'line_qty') {
                return ['Ποσότητα · ' . $name, qty($old), (float) $new == 0.0 ? 'αφαίρεση' : qty($new)];
            }
            return ['Μέγεθος / χρώμα · ' . $name, (string) ($i['old_label'] ?? self::skuById((int) $old) ?? $old), (string) ($i['new_label'] ?? self::skuById((int) $new) ?? $new)];
        }
        return [$f['label'], Fields::show($f, $old), Fields::show($f, $new)];
    }

    private static function skuById(int $mtrl): ?string
    {
        $l = App::db()->one('SELECT item_code, color, size FROM order_lines WHERE tenant_id = {T} AND mtrl = ? LIMIT 1', [$mtrl]);
        return $l ? self::skuLabel($l) : null;
    }

    // ---------------------------------------------------------------- αίτημα

    /**
     * Καταχώριση αλλαγών: προς έγκριση ή αποστολή αμέσως.
     * @return array{id:int, status:string, ok:bool, error:?string}
     */
    public static function submit(array $o, array $items, string $reason = '', ?string $bulk = null): array
    {
        if (!$items) {
            throw new \RuntimeException('Δεν υπάρχει καμία αλλαγή.');
        }
        if ($why = self::busy((int) $o['findoc'])) {
            throw new \RuntimeException($why);
        }
        $db = App::db();
        $approval = (bool) array_filter($items, static fn($i) => $i['approval']);
        $id = $db->tx(static function (Db $db) use ($o, $items, $reason, $bulk, $approval): int {
            $id = $db->insert('oe_requests', ['findoc' => (int) $o['findoc'], 'user_id' => Auth::id(), 'reason' => mb_substr(trim($reason), 0, 250) ?: null,
                'status' => $approval ? 'approval' : 'sending', 'bulk' => $bulk, 'created_at' => now()]);
            foreach ($items as $i) {
                $db->insert('oe_items', ['request_id' => $id, 'field' => $i['field'], 'mtrlines' => $i['mtrlines'], 'old_value' => $i['old'], 'new_value' => $i['new'], 'approval' => $i['approval'] ? 1 : 0]);
            }
            return $id;
        });
        if ($approval) {
            event('orderedit.request', (string) $o['findoc'], ['request' => $id, 'fields' => self::labels($items)]);
            return ['id' => $id, 'status' => 'approval', 'ok' => true, 'error' => null];
        }
        $r = self::send($id);
        return ['id' => $id, 'status' => $r['status'] ?? ($r['ok'] ? 'done' : 'failed'), 'ok' => $r['ok'], 'error' => $r['error'] ?? null, 'local' => !empty($r['local'])];
    }

    private static function labels(array $items): string
    {
        return implode(', ', array_unique(array_map(static fn($i) => (Fields::get((string) $i['field'])['label'] ?? $i['field']), $items)));
    }

    public static function request(int $id): ?array
    {
        $db = App::db();
        $r = $db->one('SELECT r.*, u.name AS user_name, d.name AS decided_name, o.fincode, o.customer_name FROM oe_requests r
            LEFT JOIN users u ON u.tenant_id = {T} AND u.id = r.user_id LEFT JOIN users d ON d.tenant_id = {T} AND d.id = r.decided_by
            LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = r.findoc WHERE r.tenant_id = {T} AND r.id = ?', [$id]);
        if ($r) {
            $r['items'] = $db->all('SELECT * FROM oe_items WHERE tenant_id = {T} AND request_id = ? ORDER BY id', [$id]);
        }
        return $r;
    }

    /** Ισχύουν ακόμη οι αρχικές τιμές; Λίστα συγκρούσεων (κενή = εντάξει). */
    public static function stale(array $req, ?array $o = null, ?array $lines = null): array
    {
        $o ??= self::order((int) $req['findoc']);
        if (!$o) {
            return ['Η παραγγελία δεν υπάρχει πια'];
        }
        $lines ??= self::lines((int) $req['findoc']);
        $byMl = array_column($lines, null, 'mtrlines');
        $out = [];
        foreach ($req['items'] as $i) {
            $f = Fields::get((string) $i['field']);
            if (!$f) {
                $out[] = 'Το πεδίο ' . $i['field'] . ' δεν υπάρχει πια';
                continue;
            }
            $cur = self::current($f, $i, $o, $byMl);
            if (!empty($req['local_at']) && $cur === (string) $i['new_value']) {
                continue;   // ήδη εφαρμοσμένη τοπικά
            }
            if ($cur === null || $cur !== (string) $i['old_value']) {
                [$label] = self::describe($i, $byMl);
                $out[] = $label . ': ήταν «' . ($i['old_value'] ?? '') . '», τώρα «' . ($cur ?? 'δεν υπάρχει') . '»';
            }
        }
        return $out;
    }

    /** Τρέχουσα τιμή ενός πεδίου του αιτήματος (γραμμή που σβήστηκε = ποσότητα 0). */
    private static function current(array $f, array $i, array $o, array $byMl): ?string
    {
        if (!$f['line']) {
            return Fields::value($f, $o);
        }
        $l = $byMl[$i['mtrlines']] ?? null;
        if (!$l) {
            return $i['field'] === 'line_qty' ? '0' : null;
        }
        return $i['field'] === 'line_qty' ? (string) (0 + (float) $l['qty_open']) : (string) $l['mtrl'];
    }

    /** Αποστολή αιτήματος στο SoftOne και, με επιτυχία, εφαρμογή στην εφαρμογή. @return array{ok:bool, error?:string, status?:string} */
    public static function send(int $id): array
    {
        $db = App::db();
        $req = self::request($id) ?? throw new \RuntimeException('Το αίτημα δεν βρέθηκε.');
        $o = self::order((int) $req['findoc']);
        $lines = self::lines((int) $req['findoc']);
        if ($stale = self::stale($req, $o, $lines)) {
            $db->update('oe_requests', ['status' => 'conflict', 'error' => implode("\n", $stale)], 'id = ?', [$id]);
            event('orderedit.conflict', (string) $req['findoc'], ['request' => $id]);
            return ['ok' => false, 'status' => 'conflict', 'error' => 'Οι τιμές άλλαξαν στο μεταξύ: ' . implode(' · ', $stale)];
        }
        if (Fields::state($o) === null) {
            $db->update('oe_requests', ['status' => 'cancelled', 'error' => 'Η παραγγελία εκτελέστηκε ή έκλεισε'], 'id = ?', [$id]);
            return ['ok' => false, 'status' => 'cancelled', 'error' => 'Η παραγγελία εκτελέστηκε ή έκλεισε· η αλλαγή ακυρώθηκε.'];
        }
        $mode = Fields::localMode();
        if ($mode === 'local') {
            self::applyLocal($req, $o, $lines, 'local');
            return ['ok' => true, 'status' => 'local', 'local' => true];
        }
        $payload = self::payload($o, $lines, $req);
        $object = Fields::object();
        $job = $db->insert('outbox', ['kind' => 'orderedit', 'findoc' => (int) $req['findoc'], 'payload' => json_encode(['object' => $object, 'data' => $payload, 'request' => $id], JSON_UNESCAPED_UNICODE),
            'status' => 'sending', 'attempts' => 1, 'created_at' => now()]);
        $db->update('oe_requests', ['status' => 'sending', 'outbox_id' => $job, 'error' => null], 'id = ?', [$id]);
        try {
            $r = App::soft1()->setData($object, $payload, (string) (int) $req['findoc']);
        } catch (Soft1Exception $e) {
            $st = $e->uncertain ? 'uncertain' : 'failed';
            $db->update('outbox', ['status' => $st, 'last_error' => $e->getMessage()], 'id = ?', [$job]);
            $db->update('oe_requests', ['status' => $st, 'error' => $e->getMessage()], 'id = ?', [$id]);
            event('orderedit.failed', (string) $req['findoc'], ['request' => $id, 'error' => $e->getMessage(), 'uncertain' => $e->uncertain]);
            // Ρύθμιση «και τοπικά»: η εφαρμογή ενημερώνεται παρά την αποτυχία· η αποστολή μένει για επίλυση
            $local = $mode === 'fallback';
            if ($local && empty($req['local_at'])) {
                self::applyLocal($req, $o, $lines, null);
            }
            return ['ok' => false, 'status' => $st, 'error' => $e->getMessage(), 'local' => $local || !empty($req['local_at'])];
        }
        $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode($r, JSON_UNESCAPED_UNICODE)], 'id = ?', [$job]);
        self::applyDone($req, $o, $lines);
        return ['ok' => true];
    }

    /** Το SoftOne πήρε την αλλαγή: εφαρμογή τοπικά, κατάσταση «στο SoftOne», νέα κατανομή αποθέματος αν άλλαξαν γραμμές. */
    private static function applyDone(array $req, array $o, array $lines): void
    {
        $db = App::db();
        $linesChanged = $db->tx(static function (Db $db) use ($req, $o, $lines): bool {
            $db->update('oe_requests', ['status' => 'done', 'sent_at' => now(), 'error' => null], 'id = ?', [(int) $req['id']]);
            return self::apply($db, $o, $lines, $req['items']);
        });
        if ($linesChanged) {
            (new \App\Services\Fifo())->run();
        }
        event('orderedit', (string) $req['findoc'], ['request' => (int) $req['id'], 'fields' => self::labels(array_map(static fn($i) => ['field' => $i['field']], $req['items'])),
            'batch_id' => $o['batch_id'] ? (int) $o['batch_id'] : null, 'by' => (int) ($req['user_id'] ?? 0)]);
    }

    /**
     * Εφαρμογή μόνο στην εφαρμογή (χωρίς επιβεβαίωση SoftOne): οι τιμές κρατιούνται και μετά τον συγχρονισμό (βλ. onSync).
     * @param ?string $status νέα κατάσταση αιτήματος (null = μένει όπως είναι, π.χ. «απέτυχε»)
     */
    private static function applyLocal(array $req, array $o, array $lines, ?string $status): void
    {
        $db = App::db();
        $linesChanged = $db->tx(static function (Db $db) use ($req, $o, $lines, $status): bool {
            $db->update('oe_requests', ['local_at' => now()] + ($status ? ['status' => $status, 'sent_at' => now(), 'error' => null] : []), 'id = ?', [(int) $req['id']]);
            return self::apply($db, $o, $lines, $req['items'], false);
        });
        if ($linesChanged) {
            (new \App\Services\Fifo())->run();
        }
        event('orderedit.local', (string) $req['findoc'], ['request' => (int) $req['id'], 'fields' => self::labels(array_map(static fn($i) => ['field' => $i['field']], $req['items'])),
            'batch_id' => $o['batch_id'] ? (int) $o['batch_id'] : null, 'by' => (int) ($req['user_id'] ?? 0)]);
    }

    /**
     * Μετά τον συγχρονισμό μιας παραγγελίας: οι αλλαγές που ισχύουν μόνο τοπικά ξαναεφαρμόζονται,
     * εκτός αν το SoftOne έχει πια τη νέα τιμή ή άλλαξε το πεδίο σε κάτι τρίτο (τότε υπερισχύει το SoftOne).
     */
    public static function onSync(Db $db, int $findoc): void
    {
        $ids = $db->column("SELECT id FROM oe_requests WHERE tenant_id = {T} AND findoc = ? AND local_at IS NOT NULL AND status IN ('local', 'failed', 'uncertain') ORDER BY id", [$findoc]);
        foreach ($ids as $id) {
            $req = self::request((int) $id);
            $o = self::order($findoc);
            if (!$req || !$o) {
                continue;
            }
            $lines = self::lines($findoc);
            $byMl = array_column($lines, null, 'mtrlines');
            $again = [];
            foreach ($req['items'] as $i) {
                $f = Fields::get((string) $i['field']);
                if ($f && self::current($f, $i, $o, $byMl) === (string) $i['old_value']) {
                    $again[] = $i;
                }
            }
            if ($again) {
                self::apply($db, $o, $lines, $again, false);
            }
        }
    }

    /** Ακύρωση αλλαγής που είχε εφαρμοστεί τοπικά: ο επόμενος συγχρονισμός επαναφέρει τις τιμές του SoftOne. */
    private static function unLocal(array $req): void
    {
        if (!empty($req['local_at'])) {
            App::db()->run('UPDATE orders SET sync_hash = NULL WHERE tenant_id = {T} AND findoc = ?', [(int) $req['findoc']]);
        }
    }

    /** Τοπική εφαρμογή των τιμών. @return bool αν άλλαξαν γραμμές */
    private static function apply(Db $db, array $o, array $lines, array $items, bool $resync = true): bool
    {
        $findoc = (int) $o['findoc'];
        $set = [];
        $extra = json_decode((string) ($o['extra'] ?? ''), true) ?: [];
        $extraChanged = false;
        $byMl = array_column($lines, null, 'mtrlines');
        $linesChanged = false;
        foreach ($items as $i) {
            $f = Fields::get((string) $i['field']);
            if (!$f) {
                continue;
            }
            $v = (string) $i['new_value'];
            if ($f['line']) {
                $l = $byMl[$i['mtrlines']] ?? null;
                if (!$l) {
                    continue;
                }
                $linesChanged = true;
                if ($i['field'] === 'line_qty') {
                    $q = (float) $v;
                    if ($q <= 0) {
                        $db->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrlines = ?', [$findoc, (int) $l['mtrlines']]);
                    } else {
                        $db->update('order_lines', ['qty_open' => $q, 'qty_alloc' => min((float) $l['qty_alloc'], $q),
                            'lineval' => (float) $l['price'] > 0 ? round((float) $l['price'] * $q, 2) : (float) $l['lineval']], 'findoc = ? AND mtrlines = ?', [$findoc, (int) $l['mtrlines']]);
                    }
                } else {
                    $vs = array_column(self::variants($l), null, 'mtrl');
                    $nv = $vs[(int) $v] ?? null;
                    if ($nv) {
                        $db->update('order_lines', ['mtrl' => (int) $nv['mtrl'], 'erp_mtrl' => $nv['erp_mtrl'] !== null ? (int) $nv['erp_mtrl'] : null,
                            'dim1' => $nv['dim1'], 'dim2' => $nv['dim2'], 'dim3' => $nv['dim3'], 'item_code' => (string) $nv['item_code'], 'item_name' => $nv['item_name'] ?? $l['item_name'],
                            'barcode' => $nv['barcode'], 'color' => $nv['color'], 'size' => $nv['size'], 'size_sort' => (int) $nv['size_sort'], 'bin' => $nv['bin'],
                            'image_url' => $nv['image_url'] ?? $l['image_url'], 'qty_alloc' => 0], 'findoc = ? AND mtrlines = ?', [$findoc, (int) $l['mtrlines']]);
                    }
                }
                continue;
            }
            if ($f['col']) {
                if ($f['key'] === 'courier') {
                    $set['courier_code'] = $v;
                    $set['courier_name'] = Fields::carriers()[$v] ?? $v;
                    $set['shipment_id'] = str_starts_with($v, 'S:') ? substr($v, 2) : null;
                    $set['carrier'] = null;   // ο μεταφορέας της εφαρμογής ξαναβγαίνει από τον νέο κωδικό
                } else {
                    $set[$f['col']] = $v === '' ? null : (in_array($f['type'], ['money', 'number'], true) ? (float) $v : $v);
                }
            } else {
                $extra[$f['sync'] !== '' ? $f['sync'] : $f['key']] = $v;
                $extraChanged = true;
            }
        }
        if ($extraChanged) {
            $set['extra'] = json_encode($extra, JSON_UNESCAPED_UNICODE);
        }
        // Ο επόμενος συγχρονισμός ξαναγράφει την παραγγελία από το SoftOne (επιβεβαίωση των τιμών)· όχι για τοπικές αλλαγές
        if ($resync) {
            $set['sync_hash'] = null;
        }
        if ($set) {
            $db->update('orders', $set, 'findoc = ?', [$findoc]);
        }
        return $linesChanged;
    }

    /** Τιμή προς το SoftOne ανάλογα με τον τύπο. */
    private static function erpValue(array $f, string $v): mixed
    {
        return match (true) {
            $v === '' => '',
            $f['type'] === 'carrier' => str_starts_with($v, 'S:') ? (ctype_digit(substr($v, 2)) ? (int) substr($v, 2) : substr($v, 2)) : (ctype_digit($v) ? (int) $v : $v),
            in_array($f['type'], ['money', 'number'], true) => (float) $v,
            $f['type'] === 'bool' => (int) $v,
            default => $v,
        };
    }

    /**
     * Το αίτημα προς το SoftOne: μόνο τα πεδία που άλλαξαν (data.<OBJ>.<ΠΕΔΙΟ>), η λίστα CHANGES για τη custom υπηρεσία
     * και, όταν αλλάζουν γραμμές, όλες οι γραμμές της παραγγελίας μετά την αλλαγή (ITELINES με MTRLINES).
     */
    public static function payload(array $o, array $lines, array $req): array
    {
        $data = [];
        $changes = [];
        $byMl = array_column($lines, null, 'mtrlines');
        $lineOps = [];
        foreach ($req['items'] as $i) {
            $f = Fields::get((string) $i['field']);
            if (!$f) {
                continue;
            }
            if ($f['line']) {
                $l = $byMl[$i['mtrlines']] ?? null;
                if (!$l) {
                    continue;
                }
                $c = ['TYPE' => 'LINE', 'FIELD' => $i['field'] === 'line_qty' ? 'QTY1' : 'MTRL', 'MTRLINES' => (int) $i['mtrlines'], 'CODE' => (string) $l['item_code']];
                if ($i['field'] === 'line_qty') {
                    $c += ['OLD' => (float) $i['old_value'], 'NEW' => (float) $i['new_value']];
                    $lineOps[(int) $i['mtrlines']]['qty'] = (float) $i['new_value'];
                } else {
                    $nv = array_column(self::variants($l), null, 'mtrl')[(int) $i['new_value']] ?? null;
                    $c += ['OLD' => (int) ($l['erp_mtrl'] ?? $l['mtrl']), 'NEW' => (int) ($nv['erp_mtrl'] ?? $i['new_value']), 'NEW_CODE' => (string) ($nv['item_code'] ?? ''),
                        'DIM1' => $nv['dim1'] ?? null, 'DIM2' => $nv['dim2'] ?? null, 'DIM3' => $nv['dim3'] ?? null];
                    $lineOps[(int) $i['mtrlines']]['variant'] = $nv;
                }
                $changes[] = $c;
                continue;
            }
            $changes[] = ['FIELD' => $f['custom'] && $f['sync'] !== '' ? $f['sync'] : $f['key'], 'LABEL' => $f['label'], 'PATH' => $f['path'], 'OLD' => (string) $i['old_value'], 'NEW' => (string) $i['new_value']];
            if (preg_match('/^([A-Z][A-Z0-9_]*)\.([A-Z][A-Z0-9_]*)$/', $f['path'], $m)) {
                $data[$m[1]][0][$m[2]] = self::erpValue($f, (string) $i['new_value']);
            }
        }
        if ($lineOps) {
            $data['ITELINES'] = [];
            foreach ($lines as $l) {
                $op = $lineOps[(int) $l['mtrlines']] ?? [];
                $q = $op['qty'] ?? (float) $l['qty_open'];
                if ($q <= 0) {
                    continue;   // αφαιρείται: δεν στέλνεται
                }
                $v = $op['variant'] ?? null;
                $data['ITELINES'][] = array_filter(['MTRLINES' => (int) $l['mtrlines'], 'MTRL' => (int) ($v['erp_mtrl'] ?? $v['mtrl'] ?? $l['erp_mtrl'] ?? $l['mtrl']), 'QTY1' => $q,
                    'MTRDIM1' => $v ? $v['dim1'] : null, 'MTRDIM2' => $v ? $v['dim2'] : null], static fn($x) => $x !== null);
            }
        }
        $u = App::db()->one('SELECT name FROM users WHERE tenant_id = {T} AND id = ?', [(int) ($req['user_id'] ?? 0)]);
        $data['SOFTIFY']['EDIT'] = ['REQUEST' => (int) ($req['id'] ?? 0), 'FINDOC' => (int) $o['findoc'], 'FINCODE' => (string) $o['fincode'], 'USER' => (string) ($u['name'] ?? ''),
            'USER_ID' => (int) ($req['user_id'] ?? 0), 'REASON' => (string) ($req['reason'] ?? ''), 'FIELDS' => implode(', ', array_unique(array_map(static fn($c) => $c['LABEL'] ?? $c['FIELD'], $changes))),
            'LINES' => count($lineOps), 'CHANGES' => $changes];
        return $data;
    }

    /** Δείγμα για την προεπισκόπηση payload (Ρυθμίσεις → Payloads). */
    public static function sample(): array
    {
        $db = App::db();
        $o = $db->one("SELECT * FROM orders WHERE tenant_id = {T} AND status IN ('open', 'batched') ORDER BY findoc DESC LIMIT 1")
            ?? ['findoc' => 12345, 'fincode' => 'ΠΑΡ0001', 'ship_address' => 'Ερμού 10', 'comments' => '', 'extra' => null, 'status' => 'open'];
        $req = ['id' => 0, 'user_id' => Auth::id(), 'reason' => 'Δείγμα', 'items' => [
            ['field' => 'ship_address', 'mtrlines' => null, 'old_value' => (string) ($o['ship_address'] ?? ''), 'new_value' => 'Ερμού 12'],
            ['field' => 'comments', 'mtrlines' => null, 'old_value' => (string) ($o['comments'] ?? ''), 'new_value' => 'Παράδοση μετά τις 17:00'],
        ]];
        $real = isset($o['customer_name']);
        return ['args' => ['object' => Fields::object(), 'data' => self::payload($o, $real ? self::lines((int) $o['findoc']) : [], $req)],
            'note' => ($real ? 'Από την παραγγελία ' . $o['fincode'] : 'Ενδεικτική παραγγελία') . ' · αλλαγή διεύθυνσης και σχολίων'];
    }

    // ---------------------------------------------------------------- έγκριση

    public static function approve(int $id, string $note = ''): array
    {
        $req = self::request($id) ?? throw new \RuntimeException('Το αίτημα δεν βρέθηκε.');
        if (!in_array($req['status'], ['approval', 'conflict'], true)) {
            throw new \RuntimeException('Το αίτημα δεν περιμένει έγκριση.');
        }
        if ((int) $req['user_id'] === (int) Auth::id() && !self::canSelfApprove()) {
            throw new \RuntimeException('Δεν μπορείτε να εγκρίνετε δική σας αλλαγή.');
        }
        if ($req['status'] === 'conflict' || ($stale = self::stale($req))) {
            $msg = isset($stale) ? implode(' · ', $stale) : (string) $req['error'];
            App::db()->update('oe_requests', ['status' => 'conflict', 'error' => $msg], 'id = ?', [$id]);
            throw new \RuntimeException('Δεν εγκρίνεται: οι τιμές άλλαξαν στο μεταξύ (' . $msg . '). Απορρίψτε τη και ζητήστε νέα αλλαγή.');
        }
        if ($why = self::busy((int) $req['findoc'])) {
            throw new \RuntimeException($why);
        }
        App::db()->update('oe_requests', ['decided_by' => Auth::id(), 'decided_at' => now(), 'decision_note' => mb_substr(trim($note), 0, 250) ?: null], 'id = ?', [$id]);
        event('orderedit.approve', (string) $req['findoc'], ['request' => $id]);
        return self::send($id);
    }

    public static function canSelfApprove(): bool
    {
        return (Auth::user()['role'] ?? '') === 'admin' || (bool) (Fields::config()['self_approve'] ?? false);
    }

    public static function reject(int $id, string $note = ''): void
    {
        $req = self::request($id) ?? throw new \RuntimeException('Το αίτημα δεν βρέθηκε.');
        if (!in_array($req['status'], ['approval', 'conflict'], true)) {
            throw new \RuntimeException('Το αίτημα δεν περιμένει έγκριση.');
        }
        App::db()->update('oe_requests', ['status' => 'rejected', 'decided_by' => Auth::id(), 'decided_at' => now(), 'decision_note' => mb_substr(trim($note), 0, 250) ?: null], 'id = ?', [$id]);
        event('orderedit.reject', (string) $req['findoc'], ['request' => $id, 'note' => $note]);
    }

    /** Ακύρωση από τον ίδιο τον χρήστη (ή υπεύθυνο): προς έγκριση, σύγκρουση ή αποτυχία. */
    public static function cancel(int $id): void
    {
        $req = self::request($id) ?? throw new \RuntimeException('Το αίτημα δεν βρέθηκε.');
        if (!in_array($req['status'], ['approval', 'conflict', 'failed'], true)) {
            throw new \RuntimeException('Ακυρώνονται μόνο αλλαγές προς έγκριση, σε σύγκρουση ή που απέτυχαν. Για «προς έλεγχο» χρησιμοποιήστε την οθόνη SoftOne.');
        }
        if ((int) $req['user_id'] !== (int) Auth::id() && !can('orderedit.approve')) {
            throw new \RuntimeException('Μόνο ο χρήστης που τη ζήτησε ή όποιος εγκρίνει μπορεί να την ακυρώσει.');
        }
        $db = App::db();
        $db->update('oe_requests', ['status' => 'cancelled', 'decided_by' => Auth::id(), 'decided_at' => now()], 'id = ?', [$id]);
        if ($req['outbox_id']) {
            $db->run("UPDATE outbox SET status = 'cancelled' WHERE tenant_id = {T} AND id = ? AND status IN ('failed', 'uncertain')", [(int) $req['outbox_id']]);
        }
        self::unLocal($req);
        event('orderedit.cancel', (string) $req['findoc'], ['request' => $id]);
    }

    /**
     * Επίλυση από την οθόνη SoftOne (κίνηση που απέτυχε / προς έλεγχο):
     * done = η αλλαγή φαίνεται στο SoftOne · resend = ξανά αποστολή · cancel = ακύρωση.
     */
    public static function resolveJob(array $job, string $action): string
    {
        $db = App::db();
        $pl = json_decode((string) $job['payload'], true) ?: [];
        $id = (int) ($pl['request'] ?? 0);
        $req = $id ? self::request($id) : null;
        if (!$req) {
            $db->update('outbox', ['status' => 'cancelled'], 'id = ?', [(int) $job['id']]);
            return 'Η κίνηση ακυρώθηκε (το αίτημα αλλαγής δεν βρέθηκε).';
        }
        if ($action === 'done') {
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode(['manual' => 'ok'])], 'id = ?', [(int) $job['id']]);
            $o = self::order((int) $req['findoc']);
            if ($o) {
                self::applyDone($req, $o, self::lines((int) $req['findoc']));
            }
            event('orderedit.manual_done', (string) $req['findoc'], ['request' => $id]);
            return 'Η αλλαγή καταχωρήθηκε ως περασμένη στο SoftOne.';
        }
        if ($action === 'resend') {
            $db->update('outbox', ['status' => 'cancelled', 'last_error' => trim($job['last_error'] . ' · ξαναστάλθηκε')], 'id = ?', [(int) $job['id']]);
            $db->update('oe_requests', ['status' => 'approval'], 'id = ?', [$id]);   // προσωρινά, ώστε να μην μπλοκάρει το busy()
            $r = self::send($id);
            return $r['ok'] ? 'Η αλλαγή στάλθηκε στο SoftOne.' : 'Αποτυχία: ' . ($r['error'] ?? '');
        }
        $db->update('outbox', ['status' => 'cancelled'], 'id = ?', [(int) $job['id']]);
        $db->update('oe_requests', ['status' => 'cancelled', 'decided_by' => Auth::id(), 'decided_at' => now()], 'id = ?', [$id]);
        self::unLocal($req);
        event('orderedit.cancel', (string) $req['findoc'], ['request' => $id]);
        return !empty($req['local_at']) ? 'Η αλλαγή ακυρώθηκε· η παραγγελία θα πάρει ξανά τις τιμές του SoftOne στον επόμενο συγχρονισμό.' : 'Η αλλαγή ακυρώθηκε· η παραγγελία μένει όπως ήταν.';
    }

    // ---------------------------------------------------------------- συγχρονισμός, λίστες

    /** Σε κάθε συγχρονισμό: αιτήματα προς έγκριση των οποίων οι αρχικές τιμές άλλαξαν → σύγκρουση. */
    public static function checkConflicts(): ?array
    {
        $db = App::db();
        foreach ($db->column("SELECT id FROM oe_requests WHERE tenant_id = {T} AND status = 'approval' ORDER BY id LIMIT 500") as $id) {
            $req = self::request((int) $id);
            if ($req && ($stale = self::stale($req))) {
                $db->update('oe_requests', ['status' => 'conflict', 'error' => implode("\n", $stale)], 'id = ?', [(int) $id]);
                event('orderedit.conflict', (string) $req['findoc'], ['request' => (int) $id]);
            }
        }
        return null;
    }

    /** Αλλαγές σε εξέλιξη για μία παραγγελία (για το σήμα στην καρτέλα της). */
    public static function openCount(int $findoc): int
    {
        return (int) App::db()->value('SELECT COUNT(*) FROM oe_requests WHERE tenant_id = {T} AND findoc = ? AND status IN (' . Db::in(self::OPEN) . ')', [$findoc, ...self::OPEN]);
    }

    public static function pendingCount(): int
    {
        return (int) App::db()->value("SELECT COUNT(*) FROM oe_requests WHERE tenant_id = {T} AND status IN ('approval', 'conflict')");
    }

    /** Αιτήματα με τα πεδία τους (νεότερα πρώτα). */
    public static function list(array $where = [], int $limit = 200): array
    {
        $db = App::db();
        $sql = 'SELECT r.*, u.name AS user_name, d.name AS decided_name, o.fincode, o.customer_name, o.status AS order_status FROM oe_requests r
            LEFT JOIN users u ON u.tenant_id = {T} AND u.id = r.user_id LEFT JOIN users d ON d.tenant_id = {T} AND d.id = r.decided_by
            LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = r.findoc WHERE r.tenant_id = {T}';
        $p = [];
        if (!empty($where['findoc'])) {
            $sql .= ' AND r.findoc = ?';
            $p[] = (int) $where['findoc'];
        }
        if (!empty($where['status'])) {
            $sql .= ' AND r.status IN (' . Db::in((array) $where['status']) . ')';
            array_push($p, ...(array) $where['status']);
        }
        if (!empty($where['q'])) {
            $sql .= ' AND (o.fincode LIKE ? OR CAST(r.findoc AS CHAR) LIKE ? OR o.customer_name LIKE ? OR u.name LIKE ?)';
            $q = '%' . $where['q'] . '%';
            array_push($p, $q, $q, $q, $q);
        }
        $rows = $db->all($sql . ' ORDER BY r.id DESC LIMIT ' . max(1, min(1000, $limit)), $p);
        if ($rows) {
            $items = [];
            $ids = array_column($rows, 'id');
            foreach ($db->all('SELECT * FROM oe_items WHERE tenant_id = {T} AND request_id IN (' . Db::in($ids) . ') ORDER BY id', $ids) as $i) {
                $items[(int) $i['request_id']][] = $i;
            }
            foreach ($rows as &$r) {
                $r['items'] = $items[(int) $r['id']] ?? [];
            }
            unset($r);
        }
        return $rows;
    }

    // ---------------------------------------------------------------- μαζική αλλαγή

    /** Πεδία που μπορεί να αλλάξει μαζικά ο χρήστης (κεφαλίδας, με δικαίωμα αλλαγής ή έγκρισης). */
    public static function bulkFields(): array
    {
        $out = [];
        foreach (Fields::all() as $k => $f) {
            if (!$f['line'] && $f['on'] && in_array(Fields::level($k), ['edit', 'approve'], true) && Fields::sendable($f)) {
                $out[$k] = $f;
            }
        }
        return $out;
    }

    /** Έλεγχος μαζικής αλλαγής: μία γραμμή ανά παραγγελία με ok / αιτία. */
    public static function bulkCheck(string $field, string $value, array $tokens): array
    {
        $f = self::bulkFields()[$field] ?? throw new \RuntimeException('Διαλέξτε πεδίο που μπορείτε να αλλάξετε.');
        $value = Fields::clean($f, $value);
        if ($err = Fields::validate($f, $value)) {
            throw new \RuntimeException($f['label'] . ': ' . $err);
        }
        $db = App::db();
        $tokens = array_slice($tokens, 0, self::BULK_MAX);
        $found = [];
        if ($tokens) {
            $digits = array_values(array_filter($tokens, 'ctype_digit'));
            foreach ($db->all('SELECT * FROM orders WHERE tenant_id = {T} AND (fincode IN (' . Db::in($tokens) . ')' . ($digits ? ' OR findoc IN (' . Db::in($digits) . ')' : '') . ')', [...$tokens, ...$digits]) as $o) {
                $found['f:' . mb_strtolower((string) $o['fincode'])] ??= $o;
                $found['d:' . $o['findoc']] ??= $o;
            }
        }
        $rows = [];
        $seen = [];
        foreach ($tokens as $t) {
            $o = $found['f:' . mb_strtolower($t)] ?? (ctype_digit($t) ? ($found['d:' . $t] ?? null) : null);
            $row = ['token' => $t, 'findoc' => $o ? (int) $o['findoc'] : null, 'fincode' => $o['fincode'] ?? '', 'customer' => $o['customer_name'] ?? '',
                'old' => $o ? Fields::value($f, $o) : '', 'new' => $value, 'ok' => false, 'reason' => '', 'approval' => false];
            if (!$o) {
                $row['reason'] = 'Δεν βρέθηκε';
            } elseif (isset($seen[$o['findoc']])) {
                $row['reason'] = 'Υπάρχει ήδη στη λίστα';
            } else {
                $seen[$o['findoc']] = true;
                $acc = Fields::access($o)[$field];
                $locked = self::locked((int) $o['findoc']);
                $row['approval'] = $acc['level'] === 'approve';
                $row['reason'] = match (true) {
                    !$acc['can'] => (string) $acc['why'],
                    isset($locked[$field]) => 'Υπάρχει αλλαγή σε εξέλιξη',
                    ($b = self::busy((int) $o['findoc'])) !== null => $b,
                    $row['old'] === $value => 'Έχει ήδη αυτή την τιμή',
                    default => '',
                };
                $row['ok'] = $row['reason'] === '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Εκτέλεση μαζικής αλλαγής: ένα αίτημα ανά παραγγελία. @return array{rows:list<array>, bulk:string} */
    public static function bulkRun(string $field, string $value, array $tokens, string $reason): array
    {
        $f = self::bulkFields()[$field] ?? throw new \RuntimeException('Διαλέξτε πεδίο που μπορείτε να αλλάξετε.');
        if ($f['reason'] && trim($reason) === '') {
            throw new \RuntimeException('Γράψτε αιτία για την αλλαγή του πεδίου «' . $f['label'] . '».');
        }
        @set_time_limit(600);
        $bulk = 'B' . date('ymdHis');
        $rows = self::bulkCheck($field, $value, $tokens);
        foreach ($rows as &$r) {
            if (!$r['ok']) {
                continue;
            }
            $o = self::order((int) $r['findoc']);
            try {
                $res = self::submit($o, [['field' => $field, 'mtrlines' => null, 'old' => $r['old'], 'new' => Fields::clean($f, $value), 'approval' => $r['approval']]], $reason, $bulk);
                $r['status'] = $res['status'];
                $r['ok'] = $res['ok'];
                $r['reason'] = $res['ok'] ? '' : (string) $res['error'];
            } catch (\RuntimeException $e) {
                $r['ok'] = false;
                $r['reason'] = $e->getMessage();
            }
        }
        unset($r);
        event('orderedit.bulk', $bulk, ['field' => $field, 'orders' => count(array_filter($rows, static fn($r) => $r['ok']))]);
        return ['rows' => $rows, 'bulk' => $bulk];
    }
}
