<?php
declare(strict_types=1);

/** Tests: αναφορές αντικαταβολών (φίλτρα, ηλικία, αποδόσεις, εξαγωγή, σελίδα). Φορτώνεται από το tests/run.php. */

use App\Core\App;
use App\Services\CodReport;

echo "▶ Αναφορές αντικαταβολών\n";
$cd = App::db();
$now = strtotime('2026-12-21 12:00:00');
$ago = static fn(int $d) => date('Y-m-d H:i:s', $now - $d * 86400);
$crIds = [];
$crAdd = static function (array $v) use ($cd, &$crIds): void {
    $crIds[] = $cd->insert('vouchers', $v + ['findoc' => 880001, 'parcels' => 1, 'status' => 'active', 'test' => 0, 'source' => 'live']);
};
$cd->insert('orders', ['findoc' => 880001, 'fincode' => 'CR-1', 'customer_name' => 'Ελένη Δοκιμή', 'status' => 'executed', 'synced_at' => now(), 'seen_at' => now()]);
// Εκκρεμείς: 3 ημερών (ACS), 20 ημερών παραδοτέα (ACS, καθυστέρηση), 40 ημερών σε μεταφορά (ELTA)
$crAdd(['carrier' => 'CRACS', 'number' => 'CRV-001', 'cod' => 30, 'created_at' => $ago(3), 'delivered_at' => $ago(2)]);
$crAdd(['carrier' => 'CRACS', 'number' => 'CRV-002', 'cod' => 120, 'created_at' => $ago(22), 'delivered_at' => $ago(20)]);
$crAdd(['carrier' => 'CRELT', 'number' => 'CRV-003', 'cod' => 55.5, 'created_at' => $ago(40)]);
// Αποδοθείσες: ακριβές ποσό σε 4 ημέρες, λιγότερα χρήματα σε 10 ημέρες, παλιά απόδοση εκτός περιόδου
$crAdd(['carrier' => 'CRACS', 'number' => 'CRV-101', 'cod' => 40, 'created_at' => $ago(12), 'delivered_at' => $ago(10), 'cod_paid' => 40, 'cod_paid_on' => date('Y-m-d', $now - 6 * 86400)]);
$crAdd(['carrier' => 'CRELT', 'number' => 'CRV-102', 'cod' => 80, 'created_at' => $ago(16), 'delivered_at' => $ago(15), 'cod_paid' => 75, 'cod_paid_on' => date('Y-m-d', $now - 5 * 86400)]);
$crAdd(['carrier' => 'CRACS', 'number' => 'CRV-103', 'cod' => 10, 'created_at' => $ago(200), 'delivered_at' => $ago(199), 'cod_paid' => 10, 'cod_paid_on' => date('Y-m-d', $now - 190 * 86400)]);
$only = static fn(array $rows) => array_values(array_filter($rows, static fn($r) => str_starts_with((string) $r['number'], 'CRV-')));
$nums = static fn(array $rows) => array_column($only($rows), 'number');

$f = CodReport::filters([], 'pending', $now);
check('Φίλτρα: προεπιλογές ανά καρτέλα (εκκρεμείς όλες, ταξινόμηση με τις παλαιότερες πρώτα· αποδόσεις 30 ημερών)', $f['p'] === 'all' && $f['from'] === null && $f['sort'] === 'age' && $f['dir'] === 'desc'
    && CodReport::filters([], 'paid', $now)['from'] === '2026-11-22' && CodReport::filters([], 'paid', $now)['sort'] === 'paid_on');
$bad = CodReport::filters(['carrier' => "x' OR 1", 'from' => '2026-13-45', 'min' => 'abc', 'max' => '1.234,50', 'state' => 'hack', 'sort' => 'password', 'age' => '9'], 'pending', $now);
check('Φίλτρα: άκυρες τιμές αγνοούνται, ποσό με ελληνική μορφή', $bad['carrier'] === null && $bad['from'] === null && $bad['min'] === null && $bad['max'] === 1234.5
    && $bad['state'] === '' && $bad['sort'] === 'age' && $bad['age'] === '');
check('Περίοδοι: προηγούμενος μήνας, αυτός ο μήνας, ανάποδες ημερομηνίες', CodReport::range('prev', $now) === ['2026-11-01', '2026-11-30'] && CodReport::range('month', $now) === ['2026-12-01', '2026-12-21']
    && CodReport::filters(['from' => '2026-12-10', 'to' => '2026-12-01'], 'paid', $now)['from'] === '2026-12-01');

$p = $nums(CodReport::pending($f, $now));
check('Εκκρεμείς: χωρίς τις αποδοθείσες, οι παλαιότερες πρώτα', $p === ['CRV-003', 'CRV-002', 'CRV-001'], json_encode($p));
check('Εκκρεμείς: μεταφορέας, ποσό, αναζήτηση (voucher / παραγγελία / πελάτης)',
    $nums(CodReport::pending(CodReport::filters(['carrier' => 'CRACS'], 'pending', $now), $now)) === ['CRV-002', 'CRV-001']
    && $nums(CodReport::pending(CodReport::filters(['min' => '50', 'max' => '100'], 'pending', $now), $now)) === ['CRV-003']
    && count($nums(CodReport::pending(CodReport::filters(['q' => 'ελένη'], 'pending', $now), $now))) === 3
    && $nums(CodReport::pending(CodReport::filters(['q' => 'crv-002'], 'pending', $now), $now)) === ['CRV-002']);
check('Εκκρεμείς: κατάσταση (σε μεταφορά, καθυστέρηση) και ηλικία οφειλής',
    $nums(CodReport::pending(CodReport::filters(['state' => 'transit'], 'pending', $now), $now)) === ['CRV-003']
    && $nums(CodReport::pending(CodReport::filters(['state' => 'late'], 'pending', $now), $now)) === ['CRV-003', 'CRV-002']
    && $nums(CodReport::pending(CodReport::filters(['age' => '15-30'], 'pending', $now), $now)) === ['CRV-002']);
check('Εκκρεμείς: περίοδος αποστολής και ταξινόμηση κατά ποσό',
    $nums(CodReport::pending(CodReport::filters(['p' => '7'], 'pending', $now), $now)) === ['CRV-001']
    && $nums(CodReport::pending(CodReport::filters(['sort' => '-cod'], 'pending', $now), $now)) === ['CRV-002', 'CRV-003', 'CRV-001']
    && $nums(CodReport::pending(CodReport::filters(['sort' => 'cod'], 'pending', $now), $now)) === ['CRV-001', 'CRV-003', 'CRV-002']);
$ag = CodReport::aging(CodReport::filters(['carrier' => 'CRACS', 'age' => '0-7'], 'pending', $now), $now);
check('Ηλικία οφειλών: ποσά ανά διάστημα (αγνοεί το φίλτρο ηλικίας, κρατά τον μεταφορέα)', $ag['0-7']['amount'] == 30.0 && $ag['15-30']['amount'] == 120.0 && $ag['31+']['n'] === 0);

$pd = $only(CodReport::paid(CodReport::filters([], 'paid', $now)));
check('Αποδόθηκαν: μόνο της περιόδου, διαφορά και ημέρες από την παράδοση', array_column($pd, 'number') === ['CRV-102', 'CRV-101']
    && $pd[0]['delta'] == -5.0 && $pd[0]['days'] === 10 && $pd[1]['days'] === 4, json_encode($pd));
check('Αποδόθηκαν: «με διαφορά», όλες οι περίοδοι', $nums(CodReport::paid(CodReport::filters(['state' => 'diff'], 'paid', $now))) === ['CRV-102']
    && count($nums(CodReport::paid(CodReport::filters(['p' => 'all'], 'paid', $now)))) === 3);
$by = array_column(CodReport::paidByCarrier($pd), null, 'carrier');
check('Αποδόθηκαν ανά μεταφορέα: ποσά, διαφορά, μέσος χρόνος πληρωμής', $by['CRELT']['paid'] == 75.0 && $by['CRELT']['delta'] == -5.0 && $by['CRELT']['diffs'] === 1
    && $by['CRACS']['avg_days'] == 4.0 && count(CodReport::paidByDay($pd)) === 2);

[$name, $head, $rows] = CodReport::export(CodReport::filters(['tab' => 'paid', 'state' => 'diff'], 'paid', $now));
$mine = array_values(array_filter($rows, static fn($r) => str_starts_with($r[0], 'CRV-')));
check('Εξαγωγή: ίδια φίλτρα με την οθόνη, ελληνικά ποσά', $name === 'apodoseis' && count($mine) === 1 && $mine[0][5] === '75,00' && $mine[0][6] === '-5,00' && $head[0] === 'Voucher');
$q = CodReport::query(CodReport::filters(['tab' => 'pending', 'carrier' => 'CRACS', 'sort' => 'cod'], 'pending', $now));
check('Σύνδεσμοι: τα φίλτρα μένουν στη διεύθυνση (ταξινόμηση, μεταφορέας)', str_contains($q, 'carrier=CRACS') && str_contains($q, 'sort=cod') && !str_contains($q, 'from='));

$_GET = ['tab' => 'paid', 'p' => 'all', 'carrier' => 'CRELT'];
$_SERVER['REQUEST_URI'] = '/cod?tab=paid';
$html = (new \App\Controllers\CodController())->index();
$_GET = ['tab' => 'pending', 'state' => 'late'];
$html2 = (new \App\Controllers\CodController())->index();
$_GET = [];
check('Σελίδα: καρτέλα «Αποδόθηκαν» με φίλτρα, ανά μεταφορέα, σύνολα· εκκρεμείς με ηλικία οφειλών',
    str_contains($html, 'CRV-102') && !str_contains($html, 'CRV-101') && str_contains($html, 'Μέσος χρόνος πληρωμής') && str_contains($html, '<tfoot>')
    && str_contains($html, 'name="carrier"') && str_contains($html, '/cod/export?tab=paid')
    && str_contains($html2, 'Ηλικία οφειλών') && str_contains($html2, 'CRV-002') && !str_contains($html2, 'CRV-001') && str_contains($html2, 'Καθαρισμός'));

$cd->run('DELETE FROM vouchers WHERE tenant_id = {T} AND id IN (' . \App\Core\Db::in($crIds) . ')', $crIds);
$cd->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc = 880001');
