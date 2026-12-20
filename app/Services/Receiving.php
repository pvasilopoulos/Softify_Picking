<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Settings;
use App\Soft1\OrderFormat;
use App\Soft1\Soft1Exception;

/**
 * Παραλαβή εμπορευμάτων έναντι παραγγελίας σε προμηθευτή.
 *
 * 1. Οι ανοιχτές παραγγελίες αγοράς έρχονται από το SoftOne (κλήση «purchases»).
 * 2. Ο χρήστης ανοίγει μία, και σαρώνει ό,τι ήρθε· η εφαρμογή δείχνει τι λείπει ή περισσεύει, τη θέση κάθε είδους
 *    και αν το περιμένουν παραγγελίες πελατών (να μπει πρώτο στο ράφι).
 * 3. Με την καταχώριση δημιουργείται στο SoftOne το παραστατικό παραλαβής (π.χ. δελτίο αγοράς) που «διαβάζει» την
 *    παραγγελία (FINDOCS / MTRLINESS) με τις ποσότητες που σαρώθηκαν (κλήση «receive», μέσω outbox).
 * 4. Το τοπικό απόθεμα αυξάνεται αμέσως και ξανατρέχει η κατανομή: όσες παραγγελίες ολοκληρώνονται βγαίνουν για picking.
 */
final class Receiving
{
    public const STATUS = ['open' => ['info', 'Σε εξέλιξη'], 'sending' => ['warn', 'Σε αποστολή'], 'uncertain' => ['warn', 'Προς έλεγχο'],
        'failed' => ['bad', 'Απέτυχε'], 'sent' => ['ok', 'Καταχωρίστηκε'], 'cancelled' => ['', 'Ακυρώθηκε']];

    /** @return array{object:string, series:int, whouse:string, extra:bool, over:bool, header:array} */
    public static function config(): array
    {
        $c = (array) App::config('soft1.receive', []);
        return [
            'object' => (string) ($c['object'] ?? '') ?: 'PURDOC',
            'series' => (int) ($c['series'] ?? 0),
            'whouse' => preg_replace('/\D/', '', (string) ($c['whouse'] ?? '')) ?: Stores::mains()[0],
            'extra' => (bool) ($c['extra'] ?? true),
            'over' => (bool) ($c['over'] ?? true),
            'header' => (array) ($c['header'] ?? []),
        ];
    }

    /** Μπορεί να σταλεί; null = ναι, αλλιώς ο λόγος. */
    public static function blocker(): ?string
    {
        if (self::config()['series'] <= 0) {
            return 'Ορίστε σειρά παραλαβής στις Ρυθμίσεις → Παραστατικά.';
        }
        if (App::config('soft1.mode') === 'live' && App::config('soft1.api') !== 'standard' && trim((string) (((array) App::config('soft1.endpoints'))['receive'] ?? '')) === '') {
            return 'Ορίστε την custom υπηρεσία παραλαβής στις Ρυθμίσεις → Σύνδεση SoftOne.';
        }
        return null;
    }

    // ------------------------------------------------------------------ παραγγελίες αγοράς από το SoftOne

    private static function f(array $r, array $keys, mixed $def = null): mixed
    {
        foreach ($keys as $k) {
            if (isset($r[$k]) && $r[$k] !== '') {
                return $r[$k];
            }
        }
        return $def;
    }

    /**
     * Γραμμές (επίπεδες ή HEADER / DETAILS) → παραγγελίες με γραμμές.
     * @return list<array{findoc:int, fincode:string, date:?string, supplier_id:int, supplier:string, lines:list<array>}>
     */
    public static function normalize(array $rows): array
    {
        $flat = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['HEADER']) && is_array($r['HEADER'])) {
                foreach ((array) ($r['DETAILS'] ?? $r['LINES'] ?? []) as $d) {
                    $flat[] = (array) $d + $r['HEADER'] + ['FINDOC' => $r['FINDOC'] ?? null];
                }
                continue;
            }
            $flat[] = $r;
        }
        $out = [];
        foreach ($flat as $r) {
            $findoc = (int) self::f($r, ['FINDOC'], 0);
            $mtrl = (int) self::f($r, ['MTRL'], 0);
            if ($findoc <= 0 || $mtrl <= 0) {
                continue;
            }
            $out[$findoc] ??= ['findoc' => $findoc, 'fincode' => (string) self::f($r, ['FINCODE'], (string) $findoc), 'date' => self::f($r, ['TRNDATE']),
                'supplier_id' => (int) self::f($r, ['TRDR', 'SUPPLIER'], 0), 'supplier' => (string) self::f($r, ['SUPPLIER_NAME', 'SUP_NAME', 'TRDR_NAME', 'NAME'], ''), 'lines' => []];
            $d1 = (int) self::f($r, ['MTRDIM1', 'DIM1', 'MtrDim1'], 0);
            $d2 = (int) self::f($r, ['MTRDIM2', 'DIM2', 'MtrDim2'], 0);
            $d3 = (int) self::f($r, ['MTRDIM3', 'DIM3', 'MtrDim3'], 0);
            $ord = (float) self::f($r, ['QTY_ORDERED', 'QTY1'], 0);
            $open = (float) self::f($r, ['QTY_OPEN', 'PENDING', 'QTY_PENDING'], $ord);
            if ($open <= 0) {
                continue;
            }
            $out[$findoc]['lines'][] = ['mtrlines' => (int) self::f($r, ['MTRLINES'], 0), 'mtrl' => OrderFormat::sku($mtrl, $d1, $d2, $d3), 'erp_mtrl' => $mtrl,
                'dim1' => $d1 ?: null, 'dim2' => $d2 ?: null, 'dim3' => $d3 ?: null,
                'item_code' => (string) self::f($r, ['ITEM_CODE', 'CODE'], ''), 'item_name' => (string) self::f($r, ['ITEM_NAME', 'DESCRIPTION'], ''),
                'color' => self::f($r, ['COLOR_NAME', 'COLOR']), 'size' => self::f($r, ['SIZE_NAME', 'SIZE']), 'barcode' => self::f($r, ['BARCODE']),
                'bin' => self::f($r, ['BIN', 'ItemPosition']), 'qty_ordered' => $ord ?: $open, 'qty_open' => $open];
        }
        return array_values(array_filter($out, static fn($o) => $o['lines'] !== []));
    }

    /**
     * Ανοιχτές παραγγελίες αγοράς (κρατιούνται 2 λεπτά, ώστε η οθόνη να μη ρωτά το SoftOne σε κάθε ανανέωση).
     * @return array{list:list<array>, at:?string, error:?string}
     */
    public static function orders(bool $fresh = false): array
    {
        $cache = json_decode((string) Settings::meta('po_cache'), true);
        if (!$fresh && is_array($cache) && (int) ($cache['t'] ?? 0) > time() - 120) {
            return ['list' => (array) $cache['list'], 'at' => (string) $cache['at'], 'error' => null];
        }
        try {
            $list = self::normalize(App::soft1()->purchaseOrders());
        } catch (Soft1Exception $e) {
            return ['list' => is_array($cache) ? (array) ($cache['list'] ?? []) : [], 'at' => is_array($cache) ? (string) ($cache['at'] ?? '') : null, 'error' => $e->getMessage()];
        }
        usort($list, static fn($a, $b) => [(string) $a['date'], $a['findoc']] <=> [(string) $b['date'], $b['findoc']]);
        Settings::setMeta('po_cache', (string) json_encode(['t' => time(), 'at' => now(), 'list' => $list], JSON_UNESCAPED_UNICODE));
        return ['list' => $list, 'at' => now(), 'error' => null];
    }

    // ------------------------------------------------------------------ παραλαβή

    /** Νέα παραλαβή για μία παραγγελία αγοράς (ή η ανοιχτή που υπάρχει ήδη). */
    public function start(int $poFindoc): int
    {
        $db = App::db();
        $cur = $db->value("SELECT id FROM receipts WHERE tenant_id = {T} AND po_findoc = ? AND status IN ('open', 'failed', 'uncertain', 'sending') ORDER BY id DESC LIMIT 1", [$poFindoc]);
        if ($cur) {
            return (int) $cur;
        }
        $po = self::normalize(App::soft1()->purchaseOrders($poFindoc));
        $po = array_values(array_filter($po, static fn($p) => $p['findoc'] === $poFindoc))[0] ?? null;
        if (!$po) {
            throw new \RuntimeException('Η παραγγελία αγοράς δεν βρέθηκε ή δεν έχει ανοιχτές γραμμές.');
        }
        return $db->tx(function () use ($db, $po): int {
            $id = $db->insert('receipts', ['po_findoc' => $po['findoc'], 'po_fincode' => $po['fincode'], 'po_date' => $po['date'] ?: null, 'supplier_id' => $po['supplier_id'] ?: null,
                'supplier' => $po['supplier'] ?: null, 'status' => 'open', 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
            foreach ($po['lines'] as $l) {
                $known = $db->one('SELECT bin, image_url, barcode, item_name, color, size FROM order_lines WHERE tenant_id = {T} AND mtrl = ? ORDER BY id DESC LIMIT 1', [$l['mtrl']]) ?? [];
                $db->insert('receipt_lines', ['receipt_id' => $id, 'mtrlines' => $l['mtrlines'] ?: null, 'mtrl' => $l['mtrl'], 'erp_mtrl' => $l['erp_mtrl'],
                    'dim1' => $l['dim1'], 'dim2' => $l['dim2'], 'dim3' => $l['dim3'], 'item_code' => $l['item_code'], 'item_name' => $l['item_name'] ?: ($known['item_name'] ?? null),
                    'color' => $l['color'] ?? ($known['color'] ?? null), 'size' => $l['size'] ?? ($known['size'] ?? null), 'barcode' => $l['barcode'] ?? ($known['barcode'] ?? null),
                    'bin' => $l['bin'] ?? ($known['bin'] ?? null), 'image_url' => $known['image_url'] ?? null,
                    'qty_ordered' => $l['qty_ordered'], 'qty_open' => $l['qty_open'], 'qty_recv' => 0, 'extra' => 0, 'updated_at' => now()]);
            }
            Audit::log('receive.start', 'R' . $id, ['po' => $po['fincode']], 'Παραλαβή ' . $po['fincode'] . ($po['supplier'] ? ' · ' . $po['supplier'] : ''), 'info', 'picking');
            return $id;
        });
    }

    private static function open(int $id): array
    {
        $rc = App::db()->one('SELECT * FROM receipts WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Η παραλαβή δεν βρέθηκε.');
        if (!in_array($rc['status'], ['open', 'failed'], true)) {
            throw new \RuntimeException('Η παραλαβή δεν είναι ανοιχτή για αλλαγές (' . (self::STATUS[$rc['status']][1] ?? $rc['status']) . ').');
        }
        return $rc;
    }

    /**
     * Σάρωση: +$n στο είδος (barcode ή κωδικός). Αν δεν είναι στην παραγγελία, προστίθεται ως «εκτός παραγγελίας»
     * (αν επιτρέπεται) εφόσον το είδος είναι γνωστό από τις παραγγελίες πελατών.
     * @return array{ok:bool, line?:int, msg:string, over?:bool, extra?:bool}
     */
    public function scan(int $id, string $code, float $n = 1): array
    {
        $db = App::db();
        self::open($id);
        $code = trim($code);
        if ($code === '') {
            return ['ok' => false, 'msg' => 'Κενός κωδικός.'];
        }
        $cfg = self::config();
        $lines = $db->all('SELECT * FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? AND (barcode = ? OR item_code = ?) ORDER BY extra, id', [$id, $code, $code]);
        if (!$lines) {
            $k = $db->one('SELECT mtrl, erp_mtrl, dim1, dim2, dim3, item_code, item_name, color, size, barcode, bin, image_url FROM order_lines
                            WHERE tenant_id = {T} AND (barcode = ? OR item_code = ?) ORDER BY id DESC LIMIT 1', [$code, $code]);
            if (!$k) {
                return ['ok' => false, 'msg' => 'Άγνωστος κωδικός: ' . $code];
            }
            // Το ίδιο είδος (MTRL + παραλλαγή) με άλλον κωδικό στην παραγγελία αγοράς: είναι γραμμή της
            $lines = $db->all('SELECT * FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? AND mtrl = ? ORDER BY extra, id', [$id, (int) $k['mtrl']]);
            foreach ($lines as $x) {
                if (!$x['barcode'] && $k['barcode']) {
                    $db->update('receipt_lines', ['barcode' => $k['barcode']], 'id = ?', [$x['id']]);
                }
            }
        }
        if (!$lines) {
            if (!$cfg['extra']) {
                return ['ok' => false, 'msg' => ($k['item_code'] ?: $code) . ' δεν είναι στην παραγγελία αγοράς.'];
            }
            $lid = $db->insert('receipt_lines', ['receipt_id' => $id, 'mtrlines' => null, 'mtrl' => (int) $k['mtrl'], 'erp_mtrl' => $k['erp_mtrl'] ?? (int) $k['mtrl'],
                'dim1' => $k['dim1'], 'dim2' => $k['dim2'], 'dim3' => $k['dim3'], 'item_code' => $k['item_code'], 'item_name' => $k['item_name'], 'color' => $k['color'],
                'size' => $k['size'], 'barcode' => $k['barcode'], 'bin' => $k['bin'], 'image_url' => $k['image_url'], 'qty_ordered' => 0, 'qty_open' => 0, 'qty_recv' => 0, 'extra' => 1, 'updated_at' => now()]);
            $lines = [$db->one('SELECT * FROM receipt_lines WHERE tenant_id = {T} AND id = ?', [$lid])];
        }
        // Πρώτα η γραμμή που δεν έχει συμπληρωθεί (το ίδιο είδος μπορεί να υπάρχει σε πολλές γραμμές)
        $l = array_values(array_filter($lines, static fn($x) => (float) $x['qty_recv'] < (float) $x['qty_open']))[0] ?? $lines[0];
        $new = max(0.0, (float) $l['qty_recv'] + $n);
        if (!$cfg['over'] && !(int) $l['extra'] && $new > (float) $l['qty_open']) {
            return ['ok' => false, 'line' => (int) $l['id'], 'msg' => 'Ήρθαν περισσότερα από όσα παραγγέλθηκαν (' . StockFix::q((float) $l['qty_open']) . ').'];
        }
        $db->update('receipt_lines', ['qty_recv' => $new, 'updated_at' => now()], 'id = ?', [$l['id']]);
        $db->update('receipts', ['updated_at' => now()], 'id = ?', [$id]);
        return ['ok' => true, 'line' => (int) $l['id'], 'msg' => (string) ($l['item_code'] ?: $code), 'qty' => $new,
            'over' => !(int) $l['extra'] && $new > (float) $l['qty_open'], 'extra' => (bool) (int) $l['extra']];
    }

    /** Ποσότητα γραμμής με το χέρι. */
    public function set(int $id, int $line, float $qty): void
    {
        $db = App::db();
        self::open($id);
        $l = $db->one('SELECT * FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? AND id = ?', [$id, $line]) ?? throw new \RuntimeException('Η γραμμή δεν βρέθηκε.');
        $qty = max(0.0, round($qty, 3));
        if (!self::config()['over'] && !(int) $l['extra'] && $qty > (float) $l['qty_open']) {
            throw new \RuntimeException('Ήρθαν περισσότερα από όσα παραγγέλθηκαν (' . StockFix::q((float) $l['qty_open']) . ').');
        }
        $db->update('receipt_lines', ['qty_recv' => $qty, 'updated_at' => now()], 'id = ?', [$line]);
        $db->update('receipts', ['updated_at' => now()], 'id = ?', [$id]);
    }

    /**
     * Κατάσταση για την οθόνη: γραμμές με ζήτηση πελατών, σύνολα.
     * @return array{receipt:array, lines:list<array>, tot:array}
     */
    public static function state(int $id): array
    {
        $db = App::db();
        $rc = $db->one('SELECT r.*, u.name AS user_name FROM receipts r LEFT JOIN users u ON u.tenant_id = r.tenant_id AND u.id = r.created_by WHERE r.tenant_id = {T} AND r.id = ?', [$id])
            ?? throw new \RuntimeException('Η παραλαβή δεν βρέθηκε.');
        $lines = $db->all('SELECT * FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? ORDER BY extra, bin, item_code, id', [$id]);
        $wait = self::waiting(array_map(static fn($l) => (int) $l['mtrl'], $lines));
        $tot = ['open' => 0.0, 'recv' => 0.0, 'missing' => 0.0, 'over' => 0.0, 'lines' => count($lines), 'done' => 0, 'waiting' => 0];
        foreach ($lines as &$l) {
            $l['wait'] = $wait[(int) $l['mtrl']] ?? ['short' => 0.0, 'orders' => 0];
            $o = (float) $l['qty_open'];
            $r = (float) $l['qty_recv'];
            $tot['open'] += $o;
            $tot['recv'] += $r;
            $tot['missing'] += max(0.0, $o - $r);
            $tot['over'] += max(0.0, $r - $o);
            $tot['done'] += $r >= $o && $o > 0 ? 1 : 0;
            $tot['waiting'] += $l['wait']['short'] > 0 ? 1 : 0;
        }
        unset($l);
        return ['receipt' => $rc, 'lines' => $lines, 'tot' => $tot];
    }

    /**
     * Τεμάχια που λείπουν για εκκρεμείς παραγγελίες πελατών (ζήτηση − απόθεμα αποθήκης) και πόσες παραγγελίες.
     * @param list<int> $mtrls
     * @return array<int, array{short:float, orders:int}>
     */
    public static function waiting(array $mtrls): array
    {
        $mtrls = array_values(array_unique(array_filter($mtrls)));
        if (!$mtrls) {
            return [];
        }
        $db = App::db();
        $in = \App\Core\Db::in($mtrls);
        $stock = [];
        foreach ($db->all('SELECT mtrl, qty FROM stock WHERE tenant_id = {T} AND mtrl IN (' . $in . ')', $mtrls) as $s) {
            $stock[(int) $s['mtrl']] = (float) $s['qty'];
        }
        $out = [];
        foreach ($db->all("SELECT l.mtrl, SUM(l.qty_open - l.qty_picked) AS need, COUNT(DISTINCT CASE WHEN o.availability <> 'full' THEN o.findoc END) AS n
                             FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                            WHERE l.tenant_id = {T} AND o.status IN ('open', 'batched') AND l.mtrl IN (" . $in . ') GROUP BY l.mtrl', $mtrls) as $r) {
            $short = max(0.0, (float) $r['need'] - max(0.0, $stock[(int) $r['mtrl']] ?? 0.0));
            if ($short > 0) {
                $out[(int) $r['mtrl']] = ['short' => $short, 'orders' => (int) $r['n']];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ SoftOne

    public function payload(array $rc): array
    {
        $cfg = self::config();
        $lines = App::db()->all('SELECT * FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? AND qty_recv > 0 ORDER BY id', [(int) $rc['id']]);
        $head = array_merge(['SERIES' => $cfg['series'], 'TRDR' => (int) $rc['supplier_id'] ?: null,
            'COMMENTS' => 'Softify Picking · παραλαβή ' . $rc['po_fincode'] . ($rc['note'] ? ' · ' . $rc['note'] : '')], $cfg['header']);
        $ite = [];
        $ctx = [];
        foreach ($lines as $l) {
            $row = array_filter(['MTRL' => (int) ($l['erp_mtrl'] ?: $l['mtrl']), 'QTY1' => (float) $l['qty_recv'],
                'FINDOCS' => (int) $l['extra'] ? null : (int) $rc['po_findoc'], 'MTRLINESS' => (int) $l['extra'] ? null : ((int) $l['mtrlines'] ?: null),
                'MTRDIM1' => (int) $l['dim1'] ?: null, 'MTRDIM2' => (int) $l['dim2'] ?: null, 'MTRDIM3' => (int) $l['dim3'] ?: null], static fn($v) => $v !== null);
            $ite[] = $row;
            $ctx[] = $row + ['ITEM_CODE' => (string) $l['item_code'], 'ITEM_NAME' => (string) $l['item_name'], 'COLOR' => (string) $l['color'], 'SIZE' => (string) $l['size'],
                'BIN' => (string) $l['bin'], 'ORDERED' => (float) $l['qty_open'], 'EXTRA' => (int) $l['extra']];
        }
        return [
            $cfg['object'] => [array_filter($head, static fn($v) => $v !== null)],
            'MTRDOC' => [['WHOUSE' => (int) $cfg['whouse']]],
            'ITELINES' => $ite,
            'SOFTIFY' => ['RECEIPT' => ['ID' => (int) $rc['id'], 'PO_FINDOC' => (int) $rc['po_findoc'], 'PO_FINCODE' => (string) $rc['po_fincode'], 'SUPPLIER_ID' => (int) $rc['supplier_id'],
                'SUPPLIER' => (string) $rc['supplier'], 'QTY' => array_sum(array_column($ite, 'QTY1')), 'LINES' => count($ite), 'NOTE' => (string) ($rc['note'] ?? ''),
                'USER_ID' => (int) ($rc['created_by'] ?? 0)], '@lines' => $ctx],
        ];
    }

    public static function samplePayload(): array
    {
        $cfg = self::config();
        return [$cfg['object'] => [['SERIES' => $cfg['series'], 'TRDR' => 70001, 'COMMENTS' => 'Softify Picking · παραλαβή ΠΑΡ-ΑΓΟ 000412']],
            'MTRDOC' => [['WHOUSE' => (int) $cfg['whouse']]], 'ITELINES' => [['MTRL' => 9001, 'QTY1' => 6, 'FINDOCS' => 880001, 'MTRLINESS' => 1]],
            'SOFTIFY' => ['RECEIPT' => ['ID' => 0, 'PO_FINDOC' => 880001, 'PO_FINCODE' => 'ΠΑΡ-ΑΓΟ 000412', 'SUPPLIER_ID' => 70001, 'SUPPLIER' => 'Προμηθευτής', 'QTY' => 6, 'LINES' => 1, 'NOTE' => '', 'USER_ID' => 0],
                '@lines' => [['MTRL' => 9001, 'QTY1' => 6, 'FINDOCS' => 880001, 'MTRLINESS' => 1, 'ITEM_CODE' => 'SKU-1', 'ITEM_NAME' => 'Δείγμα', 'COLOR' => '', 'SIZE' => '', 'BIN' => 'A-01', 'ORDERED' => 6, 'EXTRA' => 0]]]];
    }

    /**
     * Καταχώριση στο SoftOne. Σε timeout: «προς έλεγχο», χωρίς νέα αποστολή.
     * @return array{status:string, doc:?string, error:?string, ready?:int}
     */
    public function send(int $id, string $note = ''): array
    {
        if ($why = self::blocker()) {
            throw new \RuntimeException($why);
        }
        $db = App::db();
        $rc = self::open($id);
        if ((float) $db->value('SELECT COALESCE(SUM(qty_recv), 0) FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ?', [$id]) <= 0) {
            throw new \RuntimeException('Δεν έχει σαρωθεί κανένα τεμάχιο.');
        }
        if ($note !== '') {
            $db->update('receipts', ['note' => mb_substr(trim($note), 0, 255)], 'id = ?', [$id]);
            $rc['note'] = mb_substr(trim($note), 0, 255);
        }
        $object = self::config()['object'];
        $payload = $this->payload($rc);
        $job = $db->insert('outbox', ['kind' => 'receive', 'findoc' => null, 'payload' => json_encode(['object' => $object, 'data' => $payload, 'receipt' => $id], JSON_UNESCAPED_UNICODE),
            'status' => 'sending', 'attempts' => 1, 'created_at' => now()]);
        $db->update('receipts', ['status' => 'sending', 'outbox_id' => $job, 'error' => null], 'id = ?', [$id]);
        try {
            $r = App::soft1()->setData($object, $payload);
        } catch (Soft1Exception $e) {
            $st = $e->uncertain ? 'uncertain' : 'failed';
            $db->update('outbox', ['status' => $st, 'last_error' => $e->getMessage()], 'id = ?', [$job]);
            $db->update('receipts', ['status' => $st, 'error' => mb_substr($e->getMessage(), 0, 255)], 'id = ?', [$id]);
            Audit::log('receive.failed', 'R' . $id, ['error' => $e->getMessage(), 'uncertain' => $e->uncertain], 'Παραλαβή ' . $rc['po_fincode'] . ': ' . $e->getMessage(), 'warn', 'picking');
            return ['status' => $st, 'doc' => null, 'error' => $e->getMessage()];
        }
        $doc = (string) ($r['fincode'] ?: $r['id']);
        $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode($r, JSON_UNESCAPED_UNICODE)], 'id = ?', [$job]);
        $ready = $this->done($rc, $doc);
        return ['status' => 'sent', 'doc' => $doc, 'error' => null, 'ready' => $ready];
    }

    /**
     * Ολοκλήρωση: απόθεμα αποθήκης +παραληφθέντα (μέχρι τον επόμενο συγχρονισμό), νέα κατανομή.
     * @return int πόσες παραγγελίες πελατών έγιναν πλήρως διαθέσιμες με αυτή την παραλαβή
     */
    public function done(array $rc, string $doc): int
    {
        $db = App::db();
        $db->update('receipts', ['status' => 'sent', 'doc' => $doc, 'error' => null, 'sent_at' => now()], 'id = ?', [$rc['id']]);
        $wh = self::config()['whouse'];
        $toMain = Stores::isMain($wh);
        $lines = $db->all('SELECT mtrl, qty_recv FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? AND qty_recv > 0', [(int) $rc['id']]);
        $mtrls = array_map(static fn($l) => (int) $l['mtrl'], $lines);
        $before = $mtrls ? array_map('intval', $db->column("SELECT DISTINCT o.findoc FROM orders o JOIN order_lines l ON l.tenant_id = {T} AND l.findoc = o.findoc
            WHERE o.tenant_id = {T} AND o.status = 'open' AND o.availability <> 'full' AND l.mtrl IN (" . \App\Core\Db::in($mtrls) . ')', $mtrls)) : [];
        $qty = 0.0;
        foreach ($lines as $l) {
            $q = (float) $l['qty_recv'];
            $qty += $q;
            $st = $db->one('SELECT qty, stores FROM stock WHERE tenant_id = {T} AND mtrl = ?', [(int) $l['mtrl']]);
            if (!$st) {
                $db->insert('stock', ['mtrl' => (int) $l['mtrl'], 'qty' => $toMain ? $q : 0, 'stores' => json_encode([$wh => $q]), 'updated_at' => now()]);
                continue;
            }
            $s = (array) json_decode((string) $st['stores'], true);
            $s[$wh] = round((float) ($s[$wh] ?? 0) + $q, 3);
            $db->run('UPDATE stock SET qty = ?, stores = ? WHERE tenant_id = {T} AND mtrl = ?', [(float) $st['qty'] + ($toMain ? $q : 0), json_encode($s), (int) $l['mtrl']]);
        }
        $ready = 0;
        if ($before) {
            (new Fifo())->run();
            $ready = (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full' AND findoc IN (" . \App\Core\Db::in($before) . ')', $before);
        }
        Settings::setMeta('po_cache', '');
        Audit::log('receive.sent', 'R' . $rc['id'], ['doc' => $doc, 'po' => $rc['po_fincode'], 'qty' => $qty, 'ready' => $ready],
            'Παραλαβή ' . $rc['po_fincode'] . ' · ' . StockFix::q($qty) . ' τεμ. → ' . $doc . ($ready ? ' · ' . $ready . ' παραγγελίες έτοιμες για picking' : ''), 'info', 'picking');
        return $ready;
    }

    /** Από την οθόνη SoftOne: παραλαβή «προς έλεγχο» που δημιουργήθηκε / ξαναστέλνεται / ακυρώνεται. */
    public function resolveJob(array $job, string $action, string $doc = ''): string
    {
        $db = App::db();
        $id = (int) ((array) json_decode((string) $job['payload'], true))['receipt'];
        $rc = $db->one('SELECT * FROM receipts WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Η παραλαβή δεν βρέθηκε.');
        if ($action === 'done') {
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'last_error' => 'Επιβεβαιώθηκε χειροκίνητα: ' . $doc], 'id = ?', [$job['id']]);
            $this->done($rc, $doc);
            return 'Η παραλαβή σημειώθηκε ως καταχωρισμένη (' . $doc . ').';
        }
        $db->update('outbox', ['status' => 'cancelled'], 'id = ?', [$job['id']]);
        $db->update('receipts', ['status' => 'open', 'error' => null], 'id = ?', [$id]);
        if ($action === 'resend') {
            $r = $this->send($id);
            return $r['status'] === 'sent' ? 'Καταχωρίστηκε: ' . $r['doc'] : 'Αποτυχία: ' . $r['error'];
        }
        return 'Η παραλαβή άνοιξε ξανά για διόρθωση.';
    }

    public function cancel(int $id): void
    {
        $rc = self::open($id);
        App::db()->update('receipts', ['status' => 'cancelled', 'updated_at' => now()], 'id = ?', [$id]);
        Audit::log('receive.cancel', 'R' . $id, ['po' => $rc['po_fincode']], 'Ακύρωση παραλαβής ' . $rc['po_fincode'], 'info', 'picking');
    }

    /** @return list<array> */
    public static function recent(int $limit = 20): array
    {
        return App::db()->all('SELECT r.*, u.name AS user_name,
                (SELECT COALESCE(SUM(qty_recv), 0) FROM receipt_lines x WHERE x.tenant_id = r.tenant_id AND x.receipt_id = r.id) AS recv,
                (SELECT COALESCE(SUM(qty_open), 0) FROM receipt_lines x WHERE x.tenant_id = r.tenant_id AND x.receipt_id = r.id) AS expected
            FROM receipts r LEFT JOIN users u ON u.tenant_id = r.tenant_id AND u.id = r.created_by WHERE r.tenant_id = {T} ORDER BY r.id DESC LIMIT ' . max(1, min(100, $limit)));
    }
}
