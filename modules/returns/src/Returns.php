<?php
declare(strict_types=1);

namespace Modules\Returns;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Settings;
use App\Soft1\Soft1Exception;

/**
 * Επιστροφές & αλλαγές.
 *
 * Ροή: Αναμένεται (requested) → Παραλήφθηκε (received: scan / έλεγχος ειδών) → έλεγχος ολοκληρώθηκε →
 *      Προς επιστροφή χρημάτων (refund) → Ολοκληρώθηκε (done). Ακύρωση (cancelled) όσο δεν έχουν επιστραφεί χρήματα.
 * Ποσό προς επιστροφή = αξία ειδών (εκτός όσων δεν ήρθαν) + μεταφορικά − κράτηση − αξία ειδών αλλαγής.
 * Αρνητικό ποσό = διαφορά που πληρώνει ο πελάτης (αλλαγή με ακριβότερο είδος).
 * Πιστωτικό στο SoftOne: setData με τα είδη που επιστράφηκαν (χειροκίνητα ή αυτόματα στον έλεγχο).
 */
final class Returns
{
    public const STATUSES = [
        'requested' => ['Αναμένεται', 'clock'],
        'received' => ['Σε έλεγχο', 'box'],
        'refund' => ['Προς επιστροφή χρημάτων', 'euro'],
        'done' => ['Ολοκληρώθηκε', 'check'],
        'cancelled' => ['Ακυρώθηκε', 'x'],
    ];

    public const CONDITIONS = [
        'resell' => ['Μεταπωλήσιμο', true],
        'damaged' => ['Φθαρμένο', false],
        'defective' => ['Ελαττωματικό', false],
        'missing' => ['Δεν ήρθε', false],
    ];

    public const DEFAULT_REASONS = [
        ['code' => 'small', 'label' => 'Μικρό μέγεθος', 'fault' => 'customer'],
        ['code' => 'large', 'label' => 'Μεγάλο μέγεθος', 'fault' => 'customer'],
        ['code' => 'not_liked', 'label' => 'Δεν άρεσε', 'fault' => 'customer'],
        ['code' => 'not_as_pictured', 'label' => 'Διαφορετικό από τη φωτογραφία', 'fault' => 'shop'],
        ['code' => 'defective', 'label' => 'Ελαττωματικό', 'fault' => 'shop'],
        ['code' => 'wrong_item', 'label' => 'Λάθος είδος στην αποστολή', 'fault' => 'shop'],
        ['code' => 'late', 'label' => 'Καθυστέρηση παράδοσης', 'fault' => 'shop'],
        ['code' => 'other', 'label' => 'Άλλο', 'fault' => 'customer'],
    ];

    private static ?array $cfg = null;
    private static ?int $attention = null;

    // ------------------------------------------------------------------ ρυθμίσεις

    public static function config(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $c = (array) (Settings::get('returns') ?? []);
        $erp = (array) ($c['erp'] ?? []);
        $reasons = [];
        foreach ((array) ($c['reasons'] ?? self::DEFAULT_REASONS) as $r) {
            $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($r['code'] ?? '')));
            $label = trim((string) ($r['label'] ?? ''));
            if ($code !== '' && $label !== '' && !isset($reasons[$code])) {
                $reasons[$code] = ['code' => $code, 'label' => mb_substr($label, 0, 60), 'fault' => ($r['fault'] ?? '') === 'shop' ? 'shop' : 'customer'];
            }
        }
        return self::$cfg = [
            'window_days' => max(0, (int) ($c['window_days'] ?? 30)),
            'reasons' => $reasons ?: array_column(self::DEFAULT_REASONS, null, 'code'),
            'fee' => max(0.0, round((float) ($c['fee'] ?? 0), 2)),                       // κράτηση ανά επιστροφή όταν φταίει ο πελάτης
            'shipping' => max(0.0, round((float) ($c['shipping'] ?? 0), 2)),             // μεταφορικά που επιστρέφονται όταν φταίει το κατάστημα
            'approve_over' => max(0.0, round((float) ($c['approve_over'] ?? 0), 2)),     // 0 = χωρίς έγκριση
            'cash_max' => max(0.0, round((float) ($c['cash_max'] ?? 500), 2)),           // όριο μετρητών (ν. 4446/2016: 500 €)
            'erp' => [
                'mode' => in_array($erp['mode'] ?? '', ['off', 'manual', 'auto'], true) ? $erp['mode'] : 'manual',
                'object' => preg_match('/^[A-Z][A-Z0-9_]{1,20}$/', (string) ($erp['object'] ?? '')) ? (string) $erp['object'] : 'SALDOC',
                'series' => preg_replace('/[^0-9]/', '', (string) ($erp['series'] ?? '')),
                'whouse' => preg_replace('/[^0-9]/', '', (string) ($erp['whouse'] ?? '')),
                'damaged_whouse' => preg_replace('/[^0-9]/', '', (string) ($erp['damaged_whouse'] ?? '')),
            ],
        ];
    }

    public static function reset(): void
    {
        self::$cfg = null;
        self::$attention = null;
        Refunds::reset();
    }

    public static function reasonLabel(?string $code): string
    {
        return $code ? (self::config()['reasons'][$code]['label'] ?? $code) : '';
    }

    // ------------------------------------------------------------------ αναζήτηση παραγγελίας

    /** Παραγγελίες για νέα επιστροφή: αριθμός, voucher, τηλέφωνο, email, όνομα. @return list<array> */
    public static function findOrders(string $q, int $limit = 12): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $db = App::db();
        $digits = preg_replace('/\D/', '', $q);
        $like = '%' . str_replace(['%', '_'], '', $q) . '%';
        $where = ['o.fincode = ?', 'o.voucher = ?', 'o.email = ?', 'o.customer_name LIKE ?', 'o.fincode LIKE ?'];
        $p = [$q, $q, $q, $like, $like];
        if (str_contains($q, '@')) {
            $where[] = 'o.email LIKE ?';
            $p[] = $like;
        }
        if (ctype_digit($q)) {
            $where[] = 'o.findoc = ?';
            $p[] = (int) $q;
        }
        if (strlen($digits) >= 6) {
            $where[] = 'o.phone LIKE ?';
            $p[] = '%' . substr($digits, -10);
        }
        $rows = $db->all('SELECT o.findoc, o.fincode, o.trndate, o.customer_name, o.phone, o.email, o.payment_name, o.status, o.executed_at, o.closed_at, o.voucher, o.total, o.erp_doc,
                (SELECT COUNT(*) FROM rt_returns r WHERE r.tenant_id = {T} AND r.findoc = o.findoc AND r.status <> \'cancelled\') AS returns
            FROM orders o WHERE o.tenant_id = {T} AND (' . implode(' OR ', $where) . ')
            ORDER BY CASE WHEN o.executed_at IS NULL THEN 1 ELSE 0 END, o.trndate DESC LIMIT ' . (int) $limit, $p);
        $win = self::config()['window_days'];
        foreach ($rows as &$r) {
            $r['days'] = $r['executed_at'] ? (int) floor((time() - strtotime((string) $r['executed_at'])) / 86400) : null;
            $r['late'] = $win > 0 && $r['days'] !== null && $r['days'] > $win;
        }
        unset($r);
        return $rows;
    }

    /** Τεμάχια ανά γραμμή παραγγελίας που έχουν ήδη καταχωριστεί σε άλλες (μη ακυρωμένες) επιστροφές. @return array<int,float> */
    public static function returnedQty(int $findoc, int $exceptReturn = 0): array
    {
        $rows = App::db()->all('SELECT l.mtrlines, SUM(l.qty) q FROM rt_lines l JOIN rt_returns r ON r.tenant_id = {T} AND r.id = l.return_id
            WHERE l.tenant_id = {T} AND r.findoc = ? AND r.id <> ? AND r.status <> \'cancelled\' AND l.mtrlines IS NOT NULL AND (l.cond IS NULL OR l.cond <> \'missing\')
            GROUP BY l.mtrlines', [$findoc, $exceptReturn]);
        return array_map('floatval', array_column($rows, 'q', 'mtrlines'));
    }

    // ------------------------------------------------------------------ δημιουργία

    /**
     * Νέα επιστροφή από παραγγελία (όλες οι γραμμές με ποσότητα 0· τη συμπληρώνει το scan) ή χωρίς παραγγελία.
     * @param array{findoc?:int, customer_name?:string, phone?:string, email?:string, kind?:string, tracking?:string, channel?:string, note?:string, received?:bool} $in
     */
    public static function create(array $in): int
    {
        $db = App::db();
        $o = !empty($in['findoc']) ? $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [(int) $in['findoc']]) : null;
        if (!empty($in['findoc']) && !$o) {
            throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        }
        $received = !empty($in['received']);
        $id = $db->tx(static function (Db $db) use ($in, $o, $received): int {
            $next = 1 + (int) $db->value('SELECT COUNT(*) FROM rt_returns WHERE tenant_id = {T}');
            do {
                $code = 'RT-' . str_pad((string) $next++, 5, '0', STR_PAD_LEFT);
            } while ($db->value('SELECT 1 FROM rt_returns WHERE tenant_id = {T} AND code = ?', [$code]));
            $s = static fn(string $k, int $n) => ($v = trim((string) ($in[$k] ?? ''))) !== '' ? mb_substr($v, 0, $n) : null;
            $id = $db->insert('rt_returns', [
                'code' => $code, 'findoc' => $o ? (int) $o['findoc'] : null, 'fincode' => $o['fincode'] ?? null,
                'customer_name' => $s('customer_name', 200) ?? ($o['customer_name'] ?? null), 'phone' => $s('phone', 40) ?? ($o['phone'] ?? null),
                'email' => $s('email', 160) ?? ($o['email'] ?? null), 'payment_name' => $o['payment_name'] ?? null,
                'kind' => ($in['kind'] ?? '') === 'exchange' ? 'exchange' : 'return', 'status' => $received ? 'received' : 'requested',
                'tracking' => $s('tracking', 60), 'channel' => $s('channel', 20), 'note' => $s('note', 2000),
                'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
                'received_at' => $received ? now() : null, 'received_by' => $received ? Auth::id() : null,
            ]);
            if ($o) {
                foreach ($db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum, id', [(int) $o['findoc']]) as $l) {
                    $sold = max(0.0, (float) $l['qty_ordered'] - (float) $l['qty_short']);
                    $db->insert('rt_lines', self::lineFrom($l) + ['return_id' => $id, 'mtrlines' => (int) $l['mtrlines'], 'qty_sold' => $sold, 'qty' => 0]);
                }
            }
            return $id;
        });
        self::log($id, 'created', ($o ? 'Από την παραγγελία ' . $o['fincode'] : 'Χωρίς παραγγελία') . ($received ? ' · παραλήφθηκε' : ''));
        Audit::log('returns.created', self::code($id), ['findoc' => $o['findoc'] ?? null], 'Νέα επιστροφή ' . self::code($id) . ($o ? ' (παραγγελία ' . $o['fincode'] . ')' : ''), 'info', 'returns');
        event('returns.changed', self::code($id), ['id' => $id]);
        return $id;
    }

    /** Στοιχεία είδους για γραμμή επιστροφής από γραμμή παραγγελίας. */
    private static function lineFrom(array $l): array
    {
        $qo = (float) $l['qty_ordered'];
        $unit = $qo > 0 && (float) $l['lineval'] > 0 ? round((float) $l['lineval'] / $qo, 4) : (float) $l['price'];
        return ['mtrl' => (int) $l['mtrl'], 'erp_mtrl' => $l['erp_mtrl'] ?? null, 'dim1' => $l['dim1'] ?? null, 'dim2' => $l['dim2'] ?? null, 'dim3' => $l['dim3'] ?? null,
            'item_code' => $l['item_code'], 'item_name' => $l['item_name'], 'barcode' => $l['barcode'], 'model_code' => $l['model_code'],
            'color' => $l['color'], 'size' => $l['size'], 'image_url' => $l['image_url'], 'bin' => $l['bin'] !== null ? mb_substr((string) $l['bin'], 0, 160) : null, 'price' => $unit];
    }

    public static function code(int $id): string
    {
        return (string) App::db()->value('SELECT code FROM rt_returns WHERE tenant_id = {T} AND id = ?', [$id]);
    }

    public static function get(int $id): ?array
    {
        return App::db()->one('SELECT * FROM rt_returns WHERE tenant_id = {T} AND id = ?', [$id]);
    }

    /** @return list<array> */
    public static function lines(int $id): array
    {
        return App::db()->all('SELECT * FROM rt_lines WHERE tenant_id = {T} AND return_id = ? ORDER BY id', [$id]);
    }

    public static function editable(array $r): bool
    {
        return in_array($r['status'], ['requested', 'received'], true);
    }

    // ------------------------------------------------------------------ scan / γραμμές

    /**
     * Scan barcode ή κωδικού: +1 στη γραμμή του είδους (έως όσα πουλήθηκαν). Χωρίς παραγγελία: προσθήκη είδους από τον κατάλογο.
     * @return array{ok:bool, msg:string, line?:int}
     */
    public static function scan(int $id, string $code): array
    {
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if (!self::editable($r)) {
            return ['ok' => false, 'msg' => 'Η επιστροφή έχει ελεγχθεί· ανοίξτε την ξανά για αλλαγές.'];
        }
        $code = trim($code);
        if ($code === '') {
            return ['ok' => false, 'msg' => 'Κενό scan.'];
        }
        $db = App::db();
        $cands = array_values(array_filter(self::lines($id), static fn($l) => in_array($code, [(string) $l['barcode'], (string) $l['item_code']], true)));
        if (!$cands && $r['findoc']) {
            return ['ok' => false, 'msg' => 'Το ' . $code . ' δεν υπάρχει στην παραγγελία ' . $r['fincode'] . '.'];
        }
        if (!$cands) {
            // Χωρίς παραγγελία: είδος από τις γραμμές παραγγελιών (τελευταία τιμή)
            $l = $db->one('SELECT * FROM order_lines WHERE tenant_id = {T} AND (barcode = ? OR item_code = ?) ORDER BY id DESC LIMIT 1', [$code, $code]);
            if (!$l) {
                return ['ok' => false, 'msg' => 'Άγνωστο είδος: ' . $code . '.'];
            }
            $lid = $db->insert('rt_lines', self::lineFrom($l) + ['return_id' => $id, 'mtrlines' => null, 'qty_sold' => 0, 'qty' => 1, 'qty_scanned' => 1, 'cond' => 'resell', 'restock' => 1]);
            self::touch($id, true);
            return ['ok' => true, 'msg' => '+1 ' . $l['item_code'] . ' ' . trim($l['color'] . ' ' . $l['size']), 'line' => $lid];
        }
        $done = self::returnedQty((int) $r['findoc'], $id);
        foreach ($cands as $l) {
            $max = (float) $l['qty_sold'] - ($done[(int) $l['mtrlines']] ?? 0.0);
            if (!$l['mtrlines'] || (float) $l['qty'] < $max) {
                $q = (float) $l['qty'] + 1;
                $db->update('rt_lines', ['qty' => $q, 'qty_scanned' => (float) $l['qty_scanned'] + 1, 'cond' => $l['cond'] ?: 'resell'], 'id = ?', [(int) $l['id']]);
                self::touch($id, true);
                return ['ok' => true, 'msg' => '+1 ' . $l['item_code'] . ' ' . trim($l['color'] . ' ' . $l['size']) . ' (' . qty($q) . ')', 'line' => (int) $l['id']];
            }
        }
        return ['ok' => false, 'msg' => 'Έχουν ήδη επιστραφεί όλα τα τεμάχια του ' . $code . '.'];
    }

    /**
     * Αποθήκευση γραμμών από τη φόρμα: ποσότητα, λόγος, κατάσταση, ράφι, αλλαγή, σημείωση· και στοιχεία κεφαλίδας.
     * @return list<string> σφάλματα
     */
    public static function saveLines(int $id, array $post): array
    {
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if (!self::editable($r)) {
            return ['Η επιστροφή έχει ελεγχθεί· ανοίξτε την ξανά για αλλαγές.'];
        }
        $db = App::db();
        $cfg = self::config();
        $errors = [];
        $done = $r['findoc'] ? self::returnedQty((int) $r['findoc'], $id) : [];
        $L = (array) ($post['l'] ?? []);
        foreach (self::lines($id) as $l) {
            $in = (array) ($L[(int) $l['id']] ?? []);
            if (!$in) {
                continue;
            }
            $q = max(0.0, round((float) str_replace(',', '.', (string) ($in['qty'] ?? $l['qty'])), 3));
            $max = $l['mtrlines'] ? (float) $l['qty_sold'] - ($done[(int) $l['mtrlines']] ?? 0.0) : INF;
            if ($q > $max + 0.0001) {
                $errors[] = $l['item_code'] . ': έως ' . qty(max(0, $max)) . ' τεμ.';
                $q = max(0.0, $max);
            }
            if (!empty($in['remove']) && !$l['mtrlines']) {
                $db->run('DELETE FROM rt_lines WHERE tenant_id = {T} AND id = ?', [(int) $l['id']]);
                continue;
            }
            $reason = (string) ($in['reason'] ?? '');
            $cond = (string) ($in['cond'] ?? 'resell');
            $ex = (int) ($in['exchange'] ?? 0);
            $upd = ['qty' => $q, 'reason' => isset($cfg['reasons'][$reason]) ? $reason : null, 'cond' => isset(self::CONDITIONS[$cond]) ? $cond : 'resell',
                'note' => ($n = trim((string) ($in['note'] ?? ''))) !== '' ? mb_substr($n, 0, 250) : null];
            $upd['restock'] = isset($in['restock']) ? (int) (bool) $in['restock'] : (int) self::CONDITIONS[$upd['cond']][1];
            if ($upd['cond'] === 'missing') {
                $upd['restock'] = 0;
            }
            $bin = trim((string) ($in['bin'] ?? ''));
            $upd['bin'] = $bin !== '' ? mb_substr($bin, 0, 160) : $l['bin'];
            if ($ex && $ex !== (int) $l['exchange_mtrl']) {
                $v = array_column(self::variants($l), null, 'mtrl')[$ex] ?? null;
                if ($v) {
                    $upd += ['exchange_mtrl' => $ex, 'exchange_label' => mb_substr(trim($v['item_code'] . ' · ' . $v['color'] . ' ' . $v['size']), 0, 160), 'exchange_price' => (float) $v['price']];
                }
            } elseif (!$ex) {
                $upd += ['exchange_mtrl' => null, 'exchange_label' => null, 'exchange_price' => null];
            }
            $db->update('rt_lines', $upd, 'id = ?', [(int) $l['id']]);
        }
        $h = (array) ($post['h'] ?? []);
        $hu = [];
        foreach (['customer_name' => 200, 'phone' => 40, 'email' => 160, 'tracking' => 60, 'note' => 2000] as $k => $n) {
            if (array_key_exists($k, $h)) {
                $v = trim((string) $h[$k]);
                $hu[$k] = $v !== '' ? mb_substr($v, 0, $n) : null;
            }
        }
        if (isset($h['kind'])) {
            $hu['kind'] = $h['kind'] === 'exchange' ? 'exchange' : 'return';
        }
        foreach (['shipping_refund', 'fee'] as $k) {
            if (isset($h[$k]) && $h[$k] !== '') {
                $hu[$k] = max(0.0, round((float) str_replace(',', '.', (string) $h[$k]), 2));
            }
        }
        if ($hu) {
            $db->update('rt_returns', $hu, 'id = ?', [$id]);
        }
        self::touch($id, true);
        return $errors;
    }

    /** Άλλα μεγέθη / χρώματα του ίδιου μοντέλου (από τις γραμμές παραγγελιών), για αλλαγή. @return list<array> */
    public static function variants(array $l): array
    {
        $model = trim((string) ($l['model_code'] ?? ''));
        if ($model === '') {
            return [];
        }
        $rows = App::db()->all('SELECT mtrl, MAX(item_code) item_code, MAX(color) color, MAX(size) size, MAX(size_sort) size_sort, MAX(price) price, MAX(lineval / CASE WHEN qty_ordered > 0 THEN qty_ordered ELSE 1 END) unit
            FROM order_lines WHERE tenant_id = {T} AND model_code = ? AND mtrl <> ? GROUP BY mtrl ORDER BY MAX(color), MAX(size_sort), MAX(size) LIMIT 80', [$model, (int) $l['mtrl']]);
        foreach ($rows as &$v) {
            $v['mtrl'] = (int) $v['mtrl'];
            $v['price'] = (float) $v['unit'] > 0 ? round((float) $v['unit'], 4) : (float) $v['price'];
            $v['stock'] = (float) (App::db()->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$v['mtrl']]) ?? 0);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ ποσά

    /** Υπολογισμός ποσών από τις γραμμές και τα στοιχεία κεφαλίδας. */
    public static function totals(array $r, array $lines): array
    {
        $items = 0.0;
        $exchange = 0.0;
        $pcs = 0.0;
        $shopFault = false;
        $cfg = self::config();
        foreach ($lines as $l) {
            if ((float) $l['qty'] <= 0) {
                continue;
            }
            if ($l['cond'] !== 'missing') {
                $items += (float) $l['qty'] * (float) $l['price'];
                $pcs += (float) $l['qty'];
            }
            if ($l['exchange_mtrl']) {
                $exchange += (float) $l['qty'] * (float) $l['exchange_price'];
            }
            if (($cfg['reasons'][$l['reason'] ?? '']['fault'] ?? '') === 'shop' || in_array($l['cond'], ['defective'], true)) {
                $shopFault = true;
            }
        }
        $items = round($items, 2);
        $exchange = round($exchange, 2);
        $due = round($items + (float) $r['shipping_refund'] - (float) $r['fee'] - $exchange, 2);
        return ['items' => $items, 'exchange' => $exchange, 'pcs' => $pcs, 'shipping' => (float) $r['shipping_refund'], 'fee' => (float) $r['fee'],
            'due' => $due, 'shop_fault' => $shopFault];
    }

    /** Ενημέρωση ποσών / ώρας αλλαγής (και κατάστασης όταν έχουν επιστραφεί όλα). */
    public static function touch(int $id, bool $recalc = false): void
    {
        $db = App::db();
        $r = self::get($id);
        if (!$r) {
            return;
        }
        $u = ['updated_at' => now()];
        if ($recalc && self::editable($r)) {
            $t = self::totals($r, self::lines($id));
            $u += ['items_value' => $t['items'], 'exchange_value' => $t['exchange'], 'due' => $t['due']];
        }
        $u['refunded'] = round((float) $db->value("SELECT COALESCE(SUM(amount), 0) FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND status = 'done'", [$id]), 2);
        if ($r['status'] === 'refund' && $u['refunded'] >= (float) $r['due'] - 0.005) {
            $u += ['status' => 'done', 'closed_at' => now()];
        }
        $db->update('rt_returns', $u, 'id = ?', [$id]);
        if (($u['status'] ?? '') === 'done') {
            self::log($id, 'done', 'Επιστράφηκαν όλα τα χρήματα · ολοκληρώθηκε');
        }
        self::$attention = null;
        event('returns.changed', (string) $r['code'], ['id' => $id]);
    }

    // ------------------------------------------------------------------ καταστάσεις

    public static function receive(int $id): void
    {
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if ($r['status'] !== 'requested') {
            return;
        }
        App::db()->update('rt_returns', ['status' => 'received', 'received_at' => now(), 'received_by' => Auth::id()], 'id = ?', [$id]);
        self::log($id, 'received', 'Το δέμα παραλήφθηκε');
        self::touch($id);
    }

    /**
     * Ολοκλήρωση ελέγχου: κλειδώνει τα είδη και τα ποσά, πηγαίνει σε «Προς επιστροφή χρημάτων» (ή «Ολοκληρώθηκε» αν δεν οφείλεται τίποτα)
     * και, με αυτόματο SoftOne, στέλνει το πιστωτικό. @return list<string> σφάλματα
     */
    public static function inspect(int $id): array
    {
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if (!self::editable($r)) {
            return ['Ο έλεγχος έχει ήδη ολοκληρωθεί.'];
        }
        $lines = array_values(array_filter(self::lines($id), static fn($l) => (float) $l['qty'] > 0));
        $errors = [];
        if (!$lines) {
            $errors[] = 'Δεν υπάρχει κανένα είδος με ποσότητα· κάντε scan ή συμπληρώστε ποσότητες.';
        }
        foreach ($lines as $l) {
            if (!$l['reason']) {
                $errors[] = $l['item_code'] . ': επιλέξτε λόγο επιστροφής.';
            }
        }
        if ($errors) {
            return $errors;
        }
        $db = App::db();
        $db->run('DELETE FROM rt_lines WHERE tenant_id = {T} AND return_id = ? AND qty <= 0', [$id]);
        $t = self::totals($r, $lines);
        $refunded = (float) $db->value("SELECT COALESCE(SUM(amount), 0) FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND status = 'done'", [$id]);
        $status = $t['due'] > $refunded + 0.005 ? 'refund' : 'done';
        $db->update('rt_returns', ['items_value' => $t['items'], 'exchange_value' => $t['exchange'], 'due' => $t['due'], 'status' => $status,
            'received_at' => $r['received_at'] ?? now(), 'received_by' => $r['received_by'] ?? Auth::id(),
            'inspected_at' => now(), 'inspected_by' => Auth::id(), 'closed_at' => $status === 'done' ? now() : null], 'id = ?', [$id]);
        $msg = 'Έλεγχος ολοκληρώθηκε · ' . qty($t['pcs']) . ' τεμ. · ' . ($t['due'] >= 0 ? 'επιστροφή ' . money($t['due']) : 'πληρώνει ο πελάτης ' . money(-$t['due']));
        self::log($id, 'inspected', $msg);
        Audit::log('returns.inspected', (string) $r['code'], ['due' => $t['due'], 'items' => $t['items'], 'exchange' => $t['exchange']], 'Επιστροφή ' . $r['code'] . ': ' . $msg, 'info', 'returns');
        self::touch($id);
        if (self::config()['erp']['mode'] === 'auto') {
            self::sendErp($id);
        }
        return [];
    }

    /** Ξανά σε έλεγχο (αν δεν έχουν επιστραφεί χρήματα και δεν έχει γίνει πιστωτικό). */
    public static function reopen(int $id): ?string
    {
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if (!in_array($r['status'], ['refund', 'done'], true)) {
            return 'Η επιστροφή είναι ήδη σε έλεγχο.';
        }
        if ((float) $r['refunded'] > 0 || App::db()->value("SELECT 1 FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND status IN ('done', 'sending', 'uncertain')", [$id])) {
            return 'Έχουν ήδη επιστραφεί χρήματα· δεν ανοίγει ξανά.';
        }
        if (in_array($r['erp_status'], ['done', 'sending', 'uncertain'], true)) {
            return 'Έχει γίνει πιστωτικό στο SoftOne· δεν ανοίγει ξανά.';
        }
        App::db()->update('rt_returns', ['status' => 'received', 'inspected_at' => null, 'closed_at' => null], 'id = ?', [$id]);
        App::db()->run("UPDATE rt_refunds SET status = 'cancelled' WHERE tenant_id = {T} AND return_id = ? AND status IN ('pending', 'failed')", [$id]);
        self::log($id, 'reopened', 'Ξανά σε έλεγχο');
        self::touch($id, true);
        return null;
    }

    public static function cancel(int $id, string $why = ''): ?string
    {
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if ($r['status'] === 'cancelled') {
            return null;
        }
        if (App::db()->value("SELECT 1 FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND status IN ('done', 'sending', 'uncertain')", [$id])) {
            return 'Έχουν επιστραφεί χρήματα· δεν ακυρώνεται.';
        }
        if (in_array($r['erp_status'], ['done', 'sending', 'uncertain'], true)) {
            return 'Έχει γίνει πιστωτικό στο SoftOne· δεν ακυρώνεται.';
        }
        App::db()->update('rt_returns', ['status' => 'cancelled', 'closed_at' => now()], 'id = ?', [$id]);
        App::db()->run("UPDATE rt_refunds SET status = 'cancelled' WHERE tenant_id = {T} AND return_id = ? AND status IN ('pending', 'failed')", [$id]);
        self::log($id, 'cancelled', 'Ακυρώθηκε' . ($why !== '' ? ': ' . $why : ''));
        Audit::log('returns.cancelled', (string) $r['code'], ['why' => $why], 'Ακύρωση επιστροφής ' . $r['code'], 'warn', 'returns');
        self::touch($id);
        return null;
    }

    // ------------------------------------------------------------------ SoftOne

    /** Πιστωτικό / δελτίο επιστροφής στο SoftOne. @return array{ok:bool, error?:string} */
    public static function sendErp(int $id): array
    {
        $db = App::db();
        $r = self::get($id) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        $cfg = self::config()['erp'];
        if ($cfg['mode'] === 'off') {
            return ['ok' => false, 'error' => 'Η αποστολή στο SoftOne είναι κλειστή στις ρυθμίσεις.'];
        }
        if (!in_array($r['status'], ['refund', 'done'], true)) {
            return ['ok' => false, 'error' => 'Ολοκληρώστε πρώτα τον έλεγχο των ειδών.'];
        }
        if (in_array($r['erp_status'], ['done', 'sending'], true)) {
            return ['ok' => false, 'error' => 'Το πιστωτικό έχει ήδη σταλεί.'];
        }
        if ($r['erp_status'] === 'uncertain') {
            return ['ok' => false, 'error' => 'Η προηγούμενη αποστολή δεν επιβεβαιώθηκε· ελέγξτε στο SoftOne και επιλύστε την από την Παρακολούθηση SoftOne.'];
        }
        $payload = self::payload($r, self::lines($id));
        $job = $db->insert('outbox', ['kind' => 'returns', 'findoc' => $r['findoc'] ? (int) $r['findoc'] : null,
            'payload' => json_encode(['object' => $cfg['object'], 'data' => $payload, 'return' => $id], JSON_UNESCAPED_UNICODE), 'status' => 'sending', 'attempts' => 1, 'created_at' => now()]);
        $db->update('rt_returns', ['erp_status' => 'sending', 'outbox_id' => $job, 'erp_error' => null], 'id = ?', [$id]);
        try {
            $res = App::soft1()->setData($cfg['object'], $payload);
        } catch (Soft1Exception $e) {
            $st = $e->uncertain ? 'uncertain' : 'failed';
            $db->update('outbox', ['status' => $st, 'last_error' => $e->getMessage()], 'id = ?', [$job]);
            $db->update('rt_returns', ['erp_status' => $st, 'erp_error' => $e->getMessage()], 'id = ?', [$id]);
            self::log($id, 'erp.failed', 'SoftOne: ' . $e->getMessage());
            event('returns.erp_failed', (string) $r['code'], ['id' => $id, 'error' => $e->getMessage()]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode($res, JSON_UNESCAPED_UNICODE)], 'id = ?', [$job]);
        $db->update('rt_returns', ['erp_status' => 'done', 'erp_findoc' => (string) ($res['id'] ?? ''), 'erp_doc' => (string) ($res['fincode'] ?? '') ?: null], 'id = ?', [$id]);
        self::log($id, 'erp.done', 'Πιστωτικό στο SoftOne' . (!empty($res['fincode']) ? ' ' . $res['fincode'] : ''));
        self::touch($id);
        return ['ok' => true];
    }

    /** Επίλυση εργασίας outbox «προς έλεγχο» από την Παρακολούθηση SoftOne. */
    public static function resolveJob(array $job, string $action): string
    {
        $p = json_decode((string) $job['payload'], true) ?: [];
        $id = (int) ($p['return'] ?? 0);
        $db = App::db();
        if ($action === 'done') {
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode(['manual' => 'ok'])], 'id = ?', [(int) $job['id']]);
            $db->update('rt_returns', ['erp_status' => 'done', 'erp_error' => null], 'id = ?', [$id]);
            self::log($id, 'erp.done', 'Το πιστωτικό επιβεβαιώθηκε χειροκίνητα');
            return 'Σημειώθηκε ως καταχωρημένο στο SoftOne.';
        }
        $db->update('outbox', ['status' => 'cancelled'], 'id = ?', [(int) $job['id']]);
        $db->update('rt_returns', ['erp_status' => 'failed', 'erp_error' => 'Δεν καταχωρήθηκε (έλεγχος χρήστη)'], 'id = ?', [$id]);
        return 'Η επιστροφή μπορεί να σταλεί ξανά.';
    }

    /**
     * Το αίτημα προς το SoftOne: κεφαλίδα (σειρά, πελάτης, σχόλια), γραμμές με τα είδη που ήρθαν (QTY1, τιμή) και
     * SOFTIFY.RETURN με όλα τα στοιχεία για custom υπηρεσίες (επιστροφές χρημάτων, αλλαγές, κατάσταση ειδών).
     */
    public static function payload(array $r, array $lines): array
    {
        $cfg = self::config()['erp'];
        $obj = $cfg['object'];
        $o = $r['findoc'] ? App::db()->one('SELECT trdr, erp_findoc, erp_doc FROM orders WHERE tenant_id = {T} AND findoc = ?', [(int) $r['findoc']]) : null;
        $head = array_filter(['SERIES' => $cfg['series'] !== '' ? (int) $cfg['series'] : null, 'TRDR' => isset($o['trdr']) ? (int) $o['trdr'] : null,
            'TRNDATE' => date('Y-m-d'), 'COMMENTS' => 'Επιστροφή ' . $r['code'] . ($r['fincode'] ? ' · παραγγελία ' . $r['fincode'] : '')], static fn($v) => $v !== null);
        $data = [$obj => [$head]];
        if ($cfg['whouse'] !== '') {
            $data['MTRDOC'] = [['WHOUSE' => (int) $cfg['whouse']]];
        }
        $items = [];
        $ex = [];
        foreach ($lines as $l) {
            if ((float) $l['qty'] <= 0) {
                continue;
            }
            if ($l['cond'] !== 'missing') {
                $items[] = array_filter(['MTRL' => (int) ($l['erp_mtrl'] ?: $l['mtrl']), 'QTY1' => (float) $l['qty'], 'PRICE' => round((float) $l['price'], 4),
                    'MTRDIM1' => $l['dim1'] ?: null, 'MTRDIM2' => $l['dim2'] ?: null, 'MTRDIM3' => $l['dim3'] ?: null,
                    'COMMENTS1' => mb_substr(self::reasonLabel($l['reason']) . ' · ' . self::CONDITIONS[$l['cond'] ?: 'resell'][0], 0, 120)], static fn($v) => $v !== null);
            }
            if ($l['exchange_mtrl']) {
                $ex[] = ['MTRL' => (int) $l['exchange_mtrl'], 'QTY1' => (float) $l['qty'], 'PRICE' => round((float) $l['exchange_price'], 4), 'LABEL' => (string) $l['exchange_label'], 'FOR' => (string) $l['item_code']];
            }
        }
        $data['ITELINES'] = $items;
        $refunds = [];
        foreach (App::db()->all("SELECT * FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND status IN ('done', 'pending', 'sending') ORDER BY id", [(int) ($r['id'] ?? 0)]) as $f) {
            $refunds[] = ['METHOD' => $f['method'], 'LABEL' => Refunds::label($f['method']), 'AMOUNT' => (float) $f['amount'], 'STATUS' => $f['status'], 'REFERENCE' => (string) $f['reference']];
        }
        $u = App::db()->one('SELECT name FROM users WHERE tenant_id = {T} AND id = ?', [(int) (Auth::id() ?? 0)]);
        $data['SOFTIFY']['RETURN'] = [
            'ID' => (int) ($r['id'] ?? 0), 'CODE' => (string) $r['code'], 'KIND' => (string) $r['kind'], 'FINDOC' => (int) ($r['findoc'] ?? 0), 'FINCODE' => (string) ($r['fincode'] ?? ''),
            'ORIGINAL_FINDOC' => (string) ($o['erp_findoc'] ?? ''), 'ORIGINAL_DOC' => (string) ($o['erp_doc'] ?? ''), 'CUSTOMER' => (string) ($r['customer_name'] ?? ''),
            'ITEMS_VALUE' => (float) $r['items_value'], 'EXCHANGE_VALUE' => (float) $r['exchange_value'], 'SHIPPING' => (float) $r['shipping_refund'], 'FEE' => (float) $r['fee'],
            'DUE' => (float) $r['due'], 'USER' => (string) ($u['name'] ?? ''), 'DAMAGED_WHOUSE' => $cfg['damaged_whouse'] !== '' ? (int) $cfg['damaged_whouse'] : null,
            'LINES' => array_map(static fn($l) => ['MTRL' => (int) ($l['erp_mtrl'] ?: $l['mtrl']), 'CODE' => (string) $l['item_code'], 'QTY' => (float) $l['qty'],
                'REASON' => (string) $l['reason'], 'CONDITION' => (string) ($l['cond'] ?: 'resell'), 'RESTOCK' => (int) $l['restock'], 'BIN' => (string) ($l['bin'] ?? '')], array_values(array_filter($lines, static fn($l) => (float) $l['qty'] > 0))),
            'EXCHANGE' => $ex, 'REFUNDS' => $refunds,
        ];
        return $data;
    }

    /** Δείγμα για την προεπισκόπηση payload (Ρυθμίσεις → Payloads). */
    public static function sample(): array
    {
        $db = App::db();
        $r = $db->one("SELECT * FROM rt_returns WHERE tenant_id = {T} AND status IN ('refund', 'done') ORDER BY id DESC LIMIT 1");
        $obj = self::config()['erp']['object'];
        if ($r) {
            return ['args' => ['object' => $obj, 'data' => self::payload($r, self::lines((int) $r['id']))], 'note' => 'Από την επιστροφή ' . $r['code']];
        }
        $l = ['mtrl' => 9001, 'erp_mtrl' => null, 'dim1' => null, 'dim2' => null, 'dim3' => null, 'item_code' => 'SKU-1', 'qty' => 1, 'price' => 29.9, 'reason' => 'small', 'cond' => 'resell',
            'restock' => 1, 'bin' => 'A-01', 'exchange_mtrl' => 9002, 'exchange_price' => 29.9, 'exchange_label' => 'SKU-1 · L'];
        $r = ['id' => 0, 'code' => 'RT-00001', 'kind' => 'exchange', 'findoc' => null, 'fincode' => 'ΠΑΡ0001', 'customer_name' => 'Πελάτης', 'items_value' => 29.9, 'exchange_value' => 29.9,
            'shipping_refund' => 0, 'fee' => 0, 'due' => 0];
        return ['args' => ['object' => $obj, 'data' => self::payload($r, [$l])], 'note' => 'Ενδεικτική επιστροφή'];
    }

    // ------------------------------------------------------------------ λίστες / χρονολόγιο

    public static function log(int $id, string $type, string $text): void
    {
        App::db()->insert('rt_log', ['return_id' => $id, 'at' => now(), 'user_id' => Auth::id(), 'type' => $type, 'text' => mb_substr($text, 0, 500)]);
    }

    /** @return list<array> */
    public static function history(int $id): array
    {
        return App::db()->all('SELECT g.*, u.name AS user_name FROM rt_log g LEFT JOIN users u ON u.tenant_id = {T} AND u.id = g.user_id
            WHERE g.tenant_id = {T} AND g.return_id = ? ORDER BY g.id DESC', [$id]);
    }

    /** Πόσες θέλουν ενέργεια: σε έλεγχο, προς επιστροφή χρημάτων, επιστροφές χρημάτων προς έγκριση / με σφάλμα. */
    public static function attention(): int
    {
        if (self::$attention !== null) {
            return self::$attention;
        }
        $db = App::db();
        $n = 0;
        if (can('returns.run')) {
            $n += (int) $db->value("SELECT COUNT(*) FROM rt_returns WHERE tenant_id = {T} AND status = 'received'");
        }
        if (can('returns.refund')) {
            $n += (int) $db->value("SELECT COUNT(*) FROM rt_returns WHERE tenant_id = {T} AND status = 'refund'");
        }
        return self::$attention = $n;
    }

    /** Σύνοψη για τις καρτέλες. */
    public static function counts(): array
    {
        $rows = App::db()->all('SELECT status, COUNT(*) c FROM rt_returns WHERE tenant_id = {T} GROUP BY status');
        $c = array_map('intval', array_column($rows, 'c', 'status'));
        $c['approve'] = (int) App::db()->value("SELECT COUNT(*) FROM rt_refunds WHERE tenant_id = {T} AND status = 'pending' AND needs_approval = 1 AND approved_by IS NULL");
        $c['issues'] = (int) App::db()->value("SELECT COUNT(*) FROM rt_returns WHERE tenant_id = {T} AND erp_status IN ('failed', 'uncertain')")
            + (int) App::db()->value("SELECT COUNT(*) FROM rt_refunds WHERE tenant_id = {T} AND status IN ('failed', 'uncertain')");
        $c['bank'] = (int) App::db()->value("SELECT COUNT(*) FROM rt_refunds WHERE tenant_id = {T} AND status = 'pending' AND method IN ('bank', 'iris') AND (needs_approval = 0 OR approved_by IS NOT NULL)");
        return $c;
    }

    /**
     * Λίστα με φίλτρα: tab (active · refund · done · cancelled · issues · all), q, method, from, to, sort.
     * @return list<array>
     */
    public static function list(array $f, int $limit = 300): array
    {
        $w = ['r.tenant_id = {T}'];
        $p = [];
        $tab = (string) ($f['tab'] ?? 'active');
        match ($tab) {
            'active' => $w[] = "r.status IN ('requested', 'received')",
            'requested', 'received', 'refund', 'done', 'cancelled' => [$w[] = 'r.status = ?', $p[] = $tab],
            'issues' => $w[] = "(r.erp_status IN ('failed', 'uncertain') OR EXISTS (SELECT 1 FROM rt_refunds x WHERE x.tenant_id = {T} AND x.return_id = r.id AND (x.status IN ('failed', 'uncertain') OR (x.status = 'pending' AND x.needs_approval = 1 AND x.approved_by IS NULL))))",
            default => null,
        };
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . str_replace(['%', '_'], '', $q) . '%';
            $w[] = '(r.code LIKE ? OR r.fincode LIKE ? OR r.customer_name LIKE ? OR r.phone LIKE ? OR r.email LIKE ? OR r.tracking LIKE ?)';
            array_push($p, $like, $like, $like, $like, $like, $like);
        }
        if (($m = (string) ($f['method'] ?? '')) !== '') {
            $w[] = 'EXISTS (SELECT 1 FROM rt_refunds x WHERE x.tenant_id = {T} AND x.return_id = r.id AND x.method = ? AND x.status <> \'cancelled\')';
            $p[] = $m;
        }
        if (($k = (string) ($f['kind'] ?? '')) !== '') {
            $w[] = 'r.kind = ?';
            $p[] = $k === 'exchange' ? 'exchange' : 'return';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['from'] ?? ''))) {
            $w[] = 'r.created_at >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['to'] ?? ''))) {
            $w[] = 'r.created_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        $order = match ((string) ($f['sort'] ?? '')) {
            'old' => 'r.id ASC',
            'due' => 'r.due - r.refunded DESC, r.id DESC',
            'updated' => 'COALESCE(r.updated_at, r.created_at) DESC',
            default => 'r.id DESC',
        };
        $rows = App::db()->all('SELECT r.*, u.name AS created_name,
                (SELECT COALESCE(SUM(l.qty), 0) FROM rt_lines l WHERE l.tenant_id = {T} AND l.return_id = r.id) AS pcs,
                (SELECT COUNT(*) FROM rt_refunds x WHERE x.tenant_id = {T} AND x.return_id = r.id AND x.status IN (\'failed\', \'uncertain\')) AS ref_issues,
                (SELECT COUNT(*) FROM rt_refunds x WHERE x.tenant_id = {T} AND x.return_id = r.id AND x.status = \'pending\') AS ref_pending
            FROM rt_returns r LEFT JOIN users u ON u.tenant_id = {T} AND u.id = r.created_by
            WHERE ' . implode(' AND ', $w) . ' ORDER BY ' . $order . ' LIMIT ' . (int) $limit, $p);
        $methods = [];
        if ($rows) {
            $ids = array_column($rows, 'id');
            foreach (App::db()->all('SELECT return_id, method FROM rt_refunds WHERE tenant_id = {T} AND status <> \'cancelled\' AND return_id IN (' . Db::in($ids) . ')', $ids) as $x) {
                $methods[(int) $x['return_id']][$x['method']] = true;
            }
        }
        foreach ($rows as &$r) {
            $r['methods'] = array_keys($methods[(int) $r['id']] ?? []);
        }
        return $rows;
    }

    // ------------------------------------------------------------------ αναφορές

    /** Αναφορές περιόδου: σύνοψη, λόγοι, τρόποι επιστροφής χρημάτων, είδη και μεγέθη με ποσοστό επιστροφών. */
    public static function report(string $from, string $to): array
    {
        $db = App::db();
        $p = [$from . ' 00:00:00', $to . ' 23:59:59'];
        $live = "r.tenant_id = {T} AND r.status <> 'cancelled' AND r.created_at BETWEEN ? AND ?";
        $sum = $db->one("SELECT COUNT(*) n, COALESCE(SUM(r.items_value), 0) value, COALESCE(SUM(r.refunded), 0) refunded, COALESCE(SUM(r.exchange_value), 0) exchange,
                SUM(CASE WHEN r.kind = 'exchange' THEN 1 ELSE 0 END) exchanges, SUM(CASE WHEN r.status = 'done' THEN 1 ELSE 0 END) done
            FROM rt_returns r WHERE $live", $p) ?? [];
        $pcs = (float) $db->value("SELECT COALESCE(SUM(l.qty), 0) FROM rt_lines l JOIN rt_returns r ON r.tenant_id = {T} AND r.id = l.return_id WHERE l.tenant_id = {T} AND $live", $p);
        $closed = $db->all("SELECT r.created_at, r.closed_at FROM rt_returns r WHERE $live AND r.status = 'done' AND r.closed_at IS NOT NULL", $p);
        $days = $closed ? array_sum(array_map(static fn($x) => max(0, strtotime((string) $x['closed_at']) - strtotime((string) $x['created_at'])), $closed)) / count($closed) / 86400 : null;
        $sold = (float) $db->value('SELECT COALESCE(SUM(l.qty_ordered - l.qty_short), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
            WHERE l.tenant_id = {T} AND o.executed_at BETWEEN ? AND ?', $p);
        $reasons = $db->all("SELECT l.reason, SUM(l.qty) q, SUM(l.qty * l.price) v FROM rt_lines l JOIN rt_returns r ON r.tenant_id = {T} AND r.id = l.return_id
            WHERE l.tenant_id = {T} AND $live AND l.qty > 0 GROUP BY l.reason ORDER BY q DESC", $p);
        $conds = $db->all("SELECT l.cond, SUM(l.qty) q FROM rt_lines l JOIN rt_returns r ON r.tenant_id = {T} AND r.id = l.return_id
            WHERE l.tenant_id = {T} AND $live AND l.qty > 0 GROUP BY l.cond ORDER BY q DESC", $p);
        $methods = $db->all("SELECT f.method, COUNT(*) n, SUM(f.amount) amount, SUM(f.bonus) bonus FROM rt_refunds f JOIN rt_returns r ON r.tenant_id = {T} AND r.id = f.return_id
            WHERE f.tenant_id = {T} AND f.status = 'done' AND f.done_at BETWEEN ? AND ? GROUP BY f.method ORDER BY amount DESC", $p);
        // Είδη (μοντέλα) με τις περισσότερες επιστροφές και ποσοστό σε σχέση με τις πωλήσεις της περιόδου
        $models = $db->all("SELECT COALESCE(NULLIF(l.model_code, ''), l.item_code) model, MAX(l.item_name) name, MAX(l.image_url) img, SUM(l.qty) q, SUM(l.qty * l.price) v,
                SUM(CASE WHEN l.reason = 'small' THEN l.qty ELSE 0 END) small, SUM(CASE WHEN l.reason = 'large' THEN l.qty ELSE 0 END) large
            FROM rt_lines l JOIN rt_returns r ON r.tenant_id = {T} AND r.id = l.return_id WHERE l.tenant_id = {T} AND $live AND l.qty > 0
            GROUP BY COALESCE(NULLIF(l.model_code, ''), l.item_code) ORDER BY q DESC LIMIT 25", $p);
        if ($models) {
            $keys = array_column($models, 'model');
            $soldBy = array_column($db->all('SELECT COALESCE(NULLIF(l.model_code, \'\'), l.item_code) model, SUM(l.qty_ordered - l.qty_short) q FROM order_lines l
                JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.executed_at BETWEEN ? AND ?
                AND COALESCE(NULLIF(l.model_code, \'\'), l.item_code) IN (' . Db::in($keys) . ') GROUP BY COALESCE(NULLIF(l.model_code, \'\'), l.item_code)', [...$p, ...$keys]), 'q', 'model');
            foreach ($models as &$m) {
                $m['sold'] = (float) ($soldBy[$m['model']] ?? 0);
                $m['rate'] = $m['sold'] > 0 ? round(100 * (float) $m['q'] / $m['sold'], 1) : null;
                $m['fit'] = (float) $m['small'] >= 2 && (float) $m['small'] >= 2 * (float) $m['large'] ? 'small' : ((float) $m['large'] >= 2 && (float) $m['large'] >= 2 * (float) $m['small'] ? 'large' : null);
            }
            unset($m);
        }
        $sizes = $db->all("SELECT l.size, SUM(l.qty) q FROM rt_lines l JOIN rt_returns r ON r.tenant_id = {T} AND r.id = l.return_id
            WHERE l.tenant_id = {T} AND $live AND l.qty > 0 AND l.size IS NOT NULL AND l.size <> '' GROUP BY l.size", $p);
        $soldSizes = array_column($db->all('SELECT l.size, SUM(l.qty_ordered - l.qty_short) q, MAX(l.size_sort) s FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
            WHERE l.tenant_id = {T} AND o.executed_at BETWEEN ? AND ? AND l.size IS NOT NULL AND l.size <> \'\' GROUP BY l.size', $p), null, 'size');
        foreach ($sizes as &$s) {
            $sold2 = (float) ($soldSizes[$s['size']]['q'] ?? 0);
            $s['sold'] = $sold2;
            $s['sort'] = (int) ($soldSizes[$s['size']]['s'] ?? 0);
            $s['rate'] = $sold2 > 0 ? round(100 * (float) $s['q'] / $sold2, 1) : null;
        }
        unset($s);
        usort($sizes, static fn($a, $b) => [$a['sort'], $a['size']] <=> [$b['sort'], $b['size']]);
        $daily = $db->all("SELECT SUBSTR(r.created_at, 1, 10) d, COUNT(*) n, SUM(r.items_value) v FROM rt_returns r WHERE $live GROUP BY SUBSTR(r.created_at, 1, 10) ORDER BY d", $p);
        return ['sum' => $sum + ['pcs' => $pcs, 'days' => $days, 'sold' => $sold, 'rate' => $sold > 0 ? round(100 * $pcs / $sold, 1) : null],
            'reasons' => $reasons, 'conds' => $conds, 'methods' => $methods, 'models' => $models, 'sizes' => $sizes, 'daily' => $daily];
    }
}
