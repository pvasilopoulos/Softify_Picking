<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Settings;
use App\Services\Batches;
use App\Services\SyncRunner;

final class OrdersController
{
    public const TABS = [
        'open'     => 'Εκκρεμείς',
        'batched'  => 'Σε picking',
        'executed' => 'Εκτελέστηκαν σήμερα',
        'closed'   => 'Κλεισμένες',
    ];

    /** Επιλέξιμες στήλες της λίστας: κλειδί → [ετικέτα, ορατή εξ ορισμού]. Η «Παραγγελία» φαίνεται πάντα. */
    /** Στήλες που προστέθηκαν αργότερα (για χρήστες με παλιές αποθηκευμένες προτιμήσεις). */
    private const ADDED_COLUMNS = ['items', 'findoc', 'fifo'];

    public const COLUMNS = [
        'findoc'   => ['FINDOC SoftOne', false],
        'fifo'     => ['Σειρά FIFO', false],
        'customer' => ['Πελάτης', true],
        'items'    => ['Είδη (εικόνες)', true],
        'phone'    => ['Τηλέφωνο', false],
        'email'    => ['Email', false],
        'address'  => ['Διεύθυνση', false],
        'city'     => ['Πόλη', false],
        'zip'      => ['Τ.Κ.', false],
        'payment'  => ['Πληρωμή', false],
        'carrier'  => ['Μεταφορέας', true],
        'locker'   => ['Locker BOX NOW', false],
        'cod'      => ['Αντικαταβολή', false],
        'series'   => ['Σειρά', false],
        'pieces'   => ['Τεμάχια', true],
        'value'    => ['Αξία', true],
        'status'   => ['Κατάσταση', true],
    ];

    /** Ταξινόμηση λίστας: κλειδί → [ετικέτα, έκφραση SQL]. Με ίδια τιμή, δευτερεύουσα σειρά ο αριθμός παραγγελίας. */
    public const SORTS = [
        'fifo'     => ['Σειρά FIFO', 'COALESCE(o.fifo_rank, 999999)'],
        'order'    => ['Παραγγελία', 'o.findoc'],
        'date'     => ['Ημερομηνία', 'o.trndate'],
        'customer' => ['Πελάτης', 'o.customer_name'],
        'city'     => ['Πόλη', 'o.ship_city'],
        'zip'      => ['Τ.Κ.', 'o.ship_zip'],
        'payment'  => ['Πληρωμή', 'o.payment_name'],
        'carrier'  => ['Μεταφορέας', 'o.courier_name'],
        'cod'      => ['Αντικαταβολή', 'o.cod_amount'],
        'series'   => ['Σειρά', 'o.series'],
        'pieces'   => ['Τεμάχια', 'pieces'],
        'value'    => ['Αξία', 'total'],
        'status'   => ['Κατάσταση', "CASE o.availability WHEN 'full' THEN 0 WHEN 'partial' THEN 1 ELSE 2 END"],
    ];

    /** Επιλέξιμα πεδία των γραμμών ειδών στις λεπτομέρειες. Περιγραφή και ποσότητα φαίνονται πάντα. */
    public const LINE_COLUMNS = [
        'color'    => ['Χρώμα', true],
        'size'     => ['Μέγεθος', true],
        'sku'      => ['SKU', true],
        'model'    => ['Κωδικός μοντέλου', false],
        'category' => ['Σεζόν / κατηγορία', false],
        'bin'      => ['Θέση αποθήκης', true],
        'price'    => ['Τιμή', false],
        'value'    => ['Αξία γραμμής', false],
        'stock'    => ['Απόθεμα', true],
        'image'    => ['Εικόνα', true],
    ];

    /** Στήλες γραμμών → στοιχείο είδους (Ρυθμίσεις → Εμφάνιση ειδών) */
    private const LINE_FIELD = ['color' => 'color', 'size' => 'size', 'sku' => 'sku', 'model' => 'model', 'bin' => 'bin', 'price' => 'price', 'value' => 'price', 'image' => 'image'];

    /**
     * Στήλες που επιτρέπεται να επιλέξει ο χρήστης: ό,τι δείχνει η εταιρεία και, για ποσά, μόνο με το δικαίωμα prices.view.
     * @return array<string, array{0:string,1:bool}>
     */
    public static function allowedColumns(string $which = 'orders'): array
    {
        $money = \App\Services\ItemFields::money();
        if ($which === 'lines') {
            return array_filter(self::LINE_COLUMNS, static fn($c, $k) => !isset(self::LINE_FIELD[$k]) || \App\Services\ItemFields::show('orders', self::LINE_FIELD[$k]), ARRAY_FILTER_USE_BOTH);
        }
        $cols = $money ? self::COLUMNS : array_diff_key(self::COLUMNS, ['cod' => 1, 'value' => 1]);
        return \App\Services\ItemFields::show('orders', 'image') ? $cols : array_diff_key($cols, ['items' => 1]);
    }

    /** @return list<string> ορατές στήλες του τρέχοντος χρήστη ('orders' ή 'lines') */
    public static function visibleColumns(string $which = 'orders'): array
    {
        return array_values(array_intersect(self::savedColumns($which), array_keys(self::allowedColumns($which))));
    }

    /** Επιλογή του χρήστη, χωρίς τον περιορισμό της εταιρείας. @return list<string> */
    private static function savedColumns(string $which): array
    {
        $all = $which === 'lines' ? self::LINE_COLUMNS : self::COLUMNS;
        $saved = Auth::pref($which === 'lines' ? 'orders.line_columns' : 'orders.columns');
        if (!is_array($saved)) {
            return array_keys(array_filter($all, static fn($c) => $c[1]));
        }
        // Στήλες που προστέθηκαν μετά την αποθήκευση των προτιμήσεων εμφανίζονται αν είναι προεπιλεγμένες
        $known = Auth::pref(($which === 'lines' ? 'orders.line_columns' : 'orders.columns') . '_known');
        $known = is_array($known) ? $known : array_diff(array_keys($all), self::ADDED_COLUMNS);
        $new = array_keys(array_filter($all, static fn($c, $k) => $c[1] && !in_array($k, $known, true), ARRAY_FILTER_USE_BOTH));
        return array_values(array_intersect(array_keys($all), array_merge($saved, $new)));
    }

    public function saveColumns(): never
    {
        $which = input('which') === 'lines' ? 'lines' : 'orders';
        $all = $which === 'lines' ? self::LINE_COLUMNS : self::COLUMNS;
        $key = $which === 'lines' ? 'orders.line_columns' : 'orders.columns';
        // στήλες που δεν επιτρέπονται τώρα κρατούν την προηγούμενη επιλογή του χρήστη (αν ξαναεπιτραπούν)
        $blocked = array_diff(array_keys($all), array_keys(self::allowedColumns($which)));
        $cols = array_merge(array_diff(array_map('strval', (array) ($_POST['cols'] ?? [])), $blocked), array_intersect(self::savedColumns($which), $blocked));
        Auth::setPref($key, input('reset') ? null : array_values(array_intersect(array_keys($all), $cols)));
        Auth::setPref($key . '_known', input('reset') ? null : array_keys($all));
        if (is_json_request()) {
            json_out(['ok' => true, 'columns' => self::visibleColumns($which)]);
        }
        redirect((string) ($_SERVER['HTTP_REFERER'] ?? '/orders'));
    }

    /**
     * Μικρογραφίες ειδών για τη λίστα: ένα query για όλες τις παραγγελίες, μοναδικά είδη (ανά βασικό είδος).
     * @return array<int, array{items: list<array{url:string,name:string}>, more:int}>
     */
    private static function thumbs(array $findocs, int $max = 3): array
    {
        $findocs = array_values(array_unique(array_map('intval', $findocs)));
        if (!$findocs || !in_array('items', self::visibleColumns(), true)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($findocs, 500) as $chunk) {
            $rows = App::db()->all('SELECT findoc, mtrl, erp_mtrl, image_url, item_name, color FROM order_lines WHERE tenant_id = {T} AND findoc IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY findoc, id', $chunk);
            $seen = [];
            foreach ($rows as $l) {
                $fd = (int) $l['findoc'];
                $key = $fd . ':' . ((int) $l['erp_mtrl'] ?: (int) $l['mtrl']) . ':' . $l['color'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[$fd] ??= ['items' => [], 'more' => 0];
                if (count($out[$fd]['items']) >= $max) {
                    $out[$fd]['more']++;
                    continue;
                }
                $out[$fd]['items'][] = ['url' => (string) \App\Services\ItemImages::url($l), 'name' => trim($l['item_name'] . ($l['color'] ? ' · ' . $l['color'] : ''))];
            }
        }
        return $out;
    }

    public function index(): string
    {
        // Ο συγχρονισμός τρέχει στο background· η σελίδα δεν τον περιμένει
        try {
            SyncRunner::startIfStale((int) App::config('app.sync_seconds', 60));
        } catch (\Throwable) {
        }
        $sync = SyncRunner::status();
        $syncError = $sync['error'];
        $db = App::db();
        $tab = array_key_exists((string) input('tab'), self::TABS) ? (string) input('tab') : 'open';
        $f = self::filters();
        [$w, $p] = self::where($f, $tab);
        $orders = $db->all(
            'SELECT o.*, b.code AS batch_code, u.name AS picker_name,
                    (SELECT COUNT(*) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS n_lines,
                    (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS pieces,
                    (SELECT COALESCE(SUM(l.lineval), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS total,
                    (SELECT COALESCE(SUM(CASE WHEN l.qty_alloc < l.qty_open THEN l.qty_alloc ELSE l.qty_open END), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS alloc
               FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id
              WHERE o.tenant_id = {T} AND ' . implode(' AND ', $w) . ' ORDER BY ' . self::orderBy($f, $tab) . ' LIMIT 500',
            $p,
        );
        $thumbs = self::thumbs(array_column($orders, 'findoc'));
        // Σύνολα όλων των αποτελεσμάτων (όχι μόνο των 500 που εμφανίζονται)
        $sum = $db->one('SELECT COUNT(*) AS n, COALESCE(SUM(o.cod_amount), 0) AS cod, SUM(CASE WHEN o.cod_amount > 0 THEN 1 ELSE 0 END) AS n_cod,
                    COALESCE(SUM((SELECT SUM(l.qty_open) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc)), 0) AS pieces,
                    COALESCE(SUM((SELECT SUM(l.lineval) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc)), 0) AS total
               FROM orders o WHERE o.tenant_id = {T} AND ' . implode(' AND ', $w), $p) ?? [];
        $late = (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND trndate < ?", [self::lateBefore()]);
        $counts = [];
        foreach (array_keys(self::TABS) as $t) {
            $counts[$t] = (int) ($t === 'executed'
                ? $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [date('Y-m-d 00:00:00')])
                : $db->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = ?', [$t]));
        }
        $av = array_column($db->all("SELECT availability AS a, COUNT(*) AS n FROM orders WHERE tenant_id = {T} AND status = 'open' GROUP BY availability"), 'n', 'a');
        $couriers = $db->all("SELECT courier_code AS code, MAX(courier_name) AS name, MAX(shipment_id) AS shipment_id, MAX(carrier) AS carrier, COUNT(*) AS n FROM orders WHERE tenant_id = {T} AND status = 'open' GROUP BY courier_code ORDER BY n DESC");

        // Γρήγορες προβολές: έτοιμοι συνδυασμοί φίλτρων με το πλήθος τους
        $lb = self::lateBefore();
        $one = "(SELECT COALESCE(SUM(y.qty_open), 0) FROM order_lines y WHERE y.tenant_id = {T} AND y.findoc = o.findoc) = 1";
        $views = [];
        foreach ([
            'ready'  => ['Έτοιμες για picking', ['av' => 'full'], "o.availability = 'full'", []],
            'late'   => ['Καθυστερημένες & έτοιμες', ['av' => 'full', 'late' => '1'], "o.availability = 'full' AND o.trndate < ?", [$lb]],
            'urgent' => ['Επείγουσες', ['prio' => '1'], 'o.priority > 0', []],
            'single' => ['Μονοτεμάχιες έτοιμες', ['av' => 'full', 'pcs' => '1'], "o.availability = 'full' AND $one", []],
            'cod'    => ['Με αντικαταβολή', ['cod' => 'yes'], 'o.cod_amount > 0', []],
            'today'  => ['Σημερινές', ['from' => date('Y-m-d'), 'to' => date('Y-m-d')], 'o.trndate >= ?', [date('Y-m-d 00:00:00')]],
        ] as $k => [$l, $flt, $sql, $prm]) {
            $views[$k] = ['label' => $l, 'f' => $flt, 'n' => (int) $db->value("SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND o.status = 'open' AND $sql", $prm)];
        }
        return view('orders/index', [
            'views' => $views,
            'title' => 'Παραγγελίες', 'nav' => 'orders', 'cols' => self::visibleColumns(), 'tab' => $tab, 'f' => $f, 'orders' => $orders, 'thumbs' => $thumbs, 'counts' => $counts, 'av' => $av,
            'sum' => $sum, 'late' => $late, 'lateDays' => self::lateDays(),
            'couriers' => $couriers, 'payments' => $db->column("SELECT DISTINCT payment_name FROM orders WHERE tenant_id = {T} AND status = 'open' AND payment_name IS NOT NULL ORDER BY payment_name"),
            'categories' => $db->column("SELECT DISTINCT l.category FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status = 'open' AND l.category IS NOT NULL ORDER BY l.category"), 'lastSync' => Settings::meta('last_sync'), 'syncError' => $syncError, 'sync' => $sync, 'mode' => App::soft1()->mode(),
            'myBatches' => $db->all("SELECT b.*, (SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'batched') AS n_left
                                      FROM batches b WHERE b.tenant_id = {T} AND b.status = 'open' ORDER BY b.id DESC LIMIT 6"),
        ]);
    }

    /** Ημέρες μετά τις οποίες μια εκκρεμής παραγγελία θεωρείται καθυστερημένη. */
    public static function lateDays(): int
    {
        return max(1, (int) App::config('app.late_days', 2));
    }

    public static function lateBefore(): string
    {
        return date('Y-m-d 00:00:00', strtotime('-' . (self::lateDays() - 1) . ' days'));
    }

    /** Εξαγωγή CSV της λίστας με τα τρέχοντα φίλτρα (Excel: UTF-8 με BOM, διαχωριστικό «;»). */
    public function export(): never
    {
        $db = App::db();
        $tab = array_key_exists((string) input('tab'), self::TABS) ? (string) input('tab') : 'open';
        $f = self::filters();
        [$w, $p] = self::where($f, $tab);
        $rows = $db->all(
            'SELECT o.*, b.code AS batch_code,
                    (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS pieces,
                    (SELECT COALESCE(SUM(l.lineval), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS total,
                    (SELECT COALESCE(SUM(CASE WHEN l.qty_alloc < l.qty_open THEN l.qty_alloc ELSE l.qty_open END), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS alloc
               FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id
              WHERE o.tenant_id = {T} AND ' . implode(' AND ', $w) . ' ORDER BY ' . self::orderBy($f, $tab) . ' LIMIT 20000',
            $p,
        );
        event('orders_export', null, ['tab' => $tab, 'rows' => count($rows), 'filters' => array_filter($f, static fn($v) => $v !== '')]);
        $st = ['open' => 'Εκκρεμής', 'batched' => 'Σε picking', 'executed' => 'Εκτελέστηκε', 'closed' => 'Έκλεισε στο SoftOne'];
        $av = ['full' => 'Πλήρως', 'partial' => 'Μερικώς', 'none' => 'Χωρίς απόθεμα'];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="paraggelies-' . $tab . '-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $num = static fn($v) => str_replace('.', ',', (string) round((float) $v, 2));
        // Τιμές που ξεκινούν με = + - @ δεν εκτελούνται ως τύποι στο Excel
        $safe = static fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) && !preg_match('/^\+[\d\s]+$/', (string) $v) ? "'" . $v : (string) $v;
        fputcsv($out, ['Παραγγελία', 'FINDOC', 'Ημερομηνία', 'Πελάτης', 'Τηλέφωνο', 'Email', 'Διεύθυνση', 'Πόλη', 'Τ.Κ.', 'Πληρωμή', 'Μεταφορέας', 'Locker',
            'Αντικαταβολή', 'Τεμάχια', 'Αξία', 'Διαθεσιμότητα', 'Κατάσταση', 'Batch', 'Voucher', 'Παραστατικό SoftOne'], ';');
        foreach ($rows as $o) {
            fputcsv($out, array_map($safe, [$o['fincode'], $o['findoc'], dt($o['trndate'], 'd/m/Y H:i'), $o['customer_name'], $o['phone'], $o['email'], $o['ship_address'],
                $o['ship_city'], $o['ship_zip'], $o['payment_name'], $o['courier_name'], $o['locker_id'], $num($o['cod_amount']), $num($o['pieces']), $num($o['total']),
                $av[$o['availability'] ?? ''] ?? '', $st[$o['status']] ?? $o['status'], $o['batch_code'], $o['voucher'], $o['erp_doc']]), ';');
        }
        fclose($out);
        exit;
    }

    /** Φίλτρα λίστας (και «Φέρε μου τις επόμενες»). */
    public static function filters(): array
    {
        $date = static fn(string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) input($k, '')) ? (string) input($k) : '';
        return [
            'q' => trim((string) input('q', '')), 'courier' => (string) input('courier', ''),
            'av' => in_array(input('av'), ['full', 'partial', 'none'], true) ? (string) input('av') : '',
            'from' => $date('from'), 'to' => $date('to'), 'pay' => trim((string) input('pay', '')),
            'pcs' => in_array(input('pcs'), ['1', '2', '3+'], true) ? (string) input('pcs') : '', 'cat' => trim((string) input('cat', '')),
            'cod' => in_array(input('cod'), ['yes', 'no'], true) ? (string) input('cod') : '',
            'prio' => input('prio') === '1' ? '1' : '', 'city' => mb_substr(trim((string) input('city', '')), 0, 60),
            'late' => input('late') === '1' ? '1' : '',
            'sort' => array_key_exists((string) input('sort'), self::SORTS) && (\App\Services\ItemFields::money() || !in_array((string) input('sort'), ['value', 'cod'], true)) ? (string) input('sort') : '',
            'dir' => input('dir') === 'desc' ? 'desc' : (input('dir') === 'asc' ? 'asc' : ''),
        ];
    }

    /** Φίλτρα που περιορίζουν τη λίστα (όχι η ταξινόμηση). */
    public static function activeFilters(array $f): int
    {
        return count(array_filter(array_diff_key($f, ['sort' => 1, 'dir' => 1]), static fn($v) => $v !== ''));
    }

    /** ORDER BY από τη στήλη που επέλεξε ο χρήστης (whitelist)· εξ ορισμού FIFO στις εκκρεμείς, νεότερες πρώτα αλλού. */
    public static function orderBy(array $f, string $tab): string
    {
        if ($f['sort'] === '') {
            return $tab === 'open' ? 'COALESCE(o.fifo_rank, 999999), o.findoc' : ($tab === 'closed' ? '(o.closed_at IS NULL), o.closed_at DESC, o.findoc DESC' : 'o.findoc DESC');
        }
        $dir = $f['dir'] === 'desc' ? 'DESC' : 'ASC';
        $expr = self::SORTS[$f['sort']][1];
        // κενές τιμές πάντα στο τέλος
        return "($expr IS NULL), $expr $dir, o.findoc $dir";
    }

    /** @return array{0:list<string>, 1:list<mixed>} */
    public static function where(array $f, string $tab): array
    {
        $w = [$tab === 'executed' ? "o.status = 'executed' AND o.executed_at >= ?" : 'o.status = ?'];
        $p = [$tab === 'executed' ? date('Y-m-d 00:00:00') : $tab];
        if ($f['q'] !== '') {
            $w[] = '(o.fincode LIKE ? OR o.customer_name LIKE ? OR o.phone LIKE ? OR o.findoc = ? OR EXISTS (SELECT 1 FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = o.findoc AND (x.item_code LIKE ? OR x.item_name LIKE ? OR x.barcode = ?)))';
            $like = '%' . $f['q'] . '%';
            array_push($p, $like, $like, $like, ctype_digit($f['q']) ? (int) $f['q'] : -1, $like, $like, $f['q']);
        }
        if ($f['courier'] !== '') {
            $w[] = 'o.courier_code = ?';
            $p[] = $f['courier'];
        }
        if ($f['av'] !== '') {
            $w[] = 'o.availability = ?';
            $p[] = $f['av'];
        }
        if ($f['from'] !== '') {
            $w[] = 'o.trndate >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to'] !== '') {
            $w[] = 'o.trndate <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        if ($f['pay'] !== '') {
            $w[] = 'o.payment_name = ?';
            $p[] = $f['pay'];
        }
        if ($f['pcs'] !== '') {
            $w[] = '(SELECT COALESCE(SUM(y.qty_open), 0) FROM order_lines y WHERE y.tenant_id = {T} AND y.findoc = o.findoc) ' . ['1' => '= 1', '2' => '= 2', '3+' => '>= 3'][$f['pcs']];
        }
        if (($f['cod'] ?? '') !== '') {
            $w[] = $f['cod'] === 'yes' ? 'o.cod_amount > 0' : 'COALESCE(o.cod_amount, 0) = 0';
        }
        if (($f['prio'] ?? '') !== '') {
            $w[] = 'o.priority > 0';
        }
        if (($f['city'] ?? '') !== '') {
            $w[] = '(o.ship_city LIKE ? OR o.ship_zip LIKE ?)';
            array_push($p, $f['city'] . '%', $f['city'] . '%');
        }
        if (($f['late'] ?? '') !== '') {
            $w[] = 'o.trndate < ?';
            $p[] = self::lateBefore();
        }
        if ($f['cat'] !== '') {
            $w[] = 'EXISTS (SELECT 1 FROM order_lines z WHERE z.tenant_id = {T} AND z.findoc = o.findoc AND z.category = ?)';
            $p[] = $f['cat'];
        }
        return [$w, $p];
    }

    public function show(string $findoc): string
    {
        $db = App::db();
        $o = $db->one('SELECT o.*, b.code AS batch_code FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id WHERE o.tenant_id = {T} AND o.findoc = ?', [(int) $findoc]) ?? abort(404);
        $lines = $db->all('SELECT l.*, s.qty AS stock, s.stores FROM order_lines l LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl WHERE l.tenant_id = {T} AND l.findoc = ? ORDER BY l.linenum', [(int) $findoc]);
        return partial('orders/_panel', ['o' => $o, 'lines' => $lines]);
    }

    /** Ξεκινά συγχρονισμό στο background και επιστρέφει αμέσως. */
    public function sync(): never
    {
        $ok = SyncRunner::start('manual');
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            json_out(['ok' => $ok] + SyncRunner::status());
        }
        flash('success', 'Ο συγχρονισμός ξεκίνησε στο background· η λίστα θα ενημερωθεί μόλις τελειώσει.');
        redirect('/orders');
    }

    /** Έγκριση κλεισίματος πάνω από το όριο ασφαλείας: ισχύει μία φορά, για έως τόσες παραγγελίες. */
    public function approveClose(): never
    {
        $n = (int) ((SyncRunner::state()['result'] ?? [])['close_held'] ?? 0);
        if ($n <= 0) {
            flash('error', 'Δεν υπάρχει κλείσιμο που περιμένει έγκριση.');
            redirect('/orders');
        }
        Settings::setMeta('sync_close_approve', (string) $n);
        \App\Core\Audit::log('sync.close_approved', null, ['orders' => $n], 'Εγκρίθηκε το κλείσιμο ' . $n . ' παραγγελιών πάνω από το όριο', 'warn', 'orders');
        SyncRunner::start('manual');
        flash('success', 'Εγκρίθηκε· ο συγχρονισμός ξεκίνησε και θα κλείσει έως ' . $n . ' παραγγελίες.');
        redirect('/orders');
    }

    /** Κατάσταση συγχρονισμού (για ανανέωση χωρίς φόρτωμα σελίδας). Με kick=1 ξεκινά αν έχει παλιώσει. */
    public function syncStatus(): never
    {
        if (input('kick')) {
            try {
                SyncRunner::startIfStale((int) App::config('app.sync_seconds', 60));
            } catch (\Throwable) {
            }
        }
        json_out(SyncRunner::status());
    }
    public function createBatch(): never
    {
        $ids = array_filter(array_map('intval', (array) input('ids', [])));
        $this->afterBatch(fn() => (new Batches())->create($ids));
    }

    public function nextBatch(): never
    {
        // Οι επόμενες N κατά τον κανόνα διαθεσιμότητας, με τα φίλτρα που είναι ενεργά στη λίστα
        $f = self::filters();
        if ($f['av'] === '' && input('only_full', '1') === '1') {
            $f['av'] = 'full';
        }
        [$w, $p] = self::where($f, 'open');
        $p[] = max(1, min((int) App::config('app.batch_max', 30), (int) input('n', 10)));
        $ids = array_map('intval', App::db()->column('SELECT o.findoc FROM orders o WHERE o.tenant_id = {T} AND ' . implode(' AND ', $w) . ' ORDER BY COALESCE(o.fifo_rank, 999999), o.findoc LIMIT ?', $p));
        if (!$ids) {
            flash('warning', 'Δεν βρέθηκαν εξυπηρετήσιμες παραγγελίες με αυτά τα κριτήρια.');
            redirect('/orders');
        }
        $this->afterBatch(fn() => (new Batches())->create($ids));
    }

    private function afterBatch(callable $fn): never
    {
        try {
            $b = $fn();
            event('batch_create', $b['code']);
            if ($b['taken']) {
                flash('warning', count($b['taken']) . ' παραγγελίες είχαν ήδη μπει σε άλλο batch και παραλείφθηκαν.');
            }
            flash('success', "Δημιουργήθηκε το batch {$b['code']}.");
            if (\App\Services\PickList::config()['autoprint']) {
                $_SESSION['autoprint'] = '/pick/' . (int) $b['id'] . '/print';   // τυπώνεται στην επόμενη σελίδα (εκτυπωτής «Picking list» του σταθμού)
            }
            redirect('/execute/batch/' . $b['id']);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/orders');
        }
    }
}
