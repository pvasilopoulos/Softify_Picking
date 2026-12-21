<?php
declare(strict_types=1);

/**
 * Tests: παρακολούθηση αποστολών, συμφωνία αντικαταβολών, οθόνη αποθήκης, ετικέτες.
 * Φορτώνεται από το tests/run.php (μέσα στο κύριο try· η check() υπάρχει ήδη).
 */

use App\Carriers\TestCarrier;
use App\Controllers\LabelsController;
use App\Controllers\TvController;
use App\Core\App;
use App\Core\Settings;
use App\Services\CodRecon;
use App\Services\Tracking;

$sd = App::db();
// ---------- Δοκιμαστική προσομοίωση μεταφορέα ----------
$tc = new TestCarrier('ACS', '');
$mon = strtotime('2026-12-14 10:00:00');   // Δευτέρα
$seq = [];
foreach (['2026-12-14 10:30:00', '2026-12-14 13:00:00', '2026-12-15 09:00:00', '2026-12-15 15:00:00'] as $t) {
    $seq[] = $tc->track(['number' => 'TST-OK-1', 'created_at' => date('Y-m-d H:i:s', $mon)], strtotime($t))['status'];
}
$finals = [];
for ($i = 0; $i < 60; $i++) {
    $finals[] = $tc->track(['number' => 'TST-' . $i, 'created_at' => '2026-12-14 10:00:00'], strtotime('2026-12-17 18:00:00'))['status'];
}
$r1 = $tc->track(['number' => 'TST-OK-1', 'created_at' => '2026-12-14 10:00:00'], strtotime('2026-12-17 18:00:00'));
check('Παρακολούθηση: δοκιμαστικός μεταφορέας προχωρά καταχώριση → μεταφορά → παράδοση, με ιστορικό',
    $seq[0] === 'created' && in_array($seq[1], ['transit', 'failed', 'returning'], true) && count(array_unique($finals)) >= 2
    && !array_diff($finals, ['delivered', 'failed', 'returning']) && !empty($r1['events']) && str_contains(json_encode($r1['events'], JSON_UNESCAPED_UNICODE), 'δοκιμαστικό'),
    json_encode([$seq, array_count_values($finals)]));

// ---------- Tracking: refresh / tick / λίστες ----------
$sd->insert('orders', ['findoc' => 99960001, 'fincode' => 'TRK-1', 'trndate' => now(), 'customer_name' => 'Πελάτης Αποστολής', 'phone' => '6900000000', 'status' => 'executed', 'executed_at' => now(), 'seen_at' => now(), 'synced_at' => now()]);
$sd->insert('orders', ['findoc' => 99960002, 'fincode' => 'TRK-2', 'trndate' => now(), 'customer_name' => 'Πελάτης Δύο', 'status' => 'executed', 'executed_at' => now(), 'seen_at' => now(), 'synced_at' => now()]);
$old = date('Y-m-d H:i:s', time() - 6 * 86400);
$vA = $sd->insert('vouchers', ['findoc' => 99960001, 'carrier' => 'ACS', 'number' => 'TSTA100', 'cod' => 45.5, 'status' => 'active', 'source' => 'test', 'created_at' => $old]);
$vB = $sd->insert('vouchers', ['findoc' => 99960002, 'carrier' => 'ELTA', 'number' => 'MAN200', 'cod' => 30, 'status' => 'active', 'source' => 'manual', 'created_at' => $old]);
$vC = $sd->insert('vouchers', ['findoc' => 99960002, 'carrier' => 'ACS', 'number' => 'TSTC300', 'cod' => 0, 'status' => 'active', 'source' => 'test', 'created_at' => date('Y-m-d H:i:s', time() - 3600)]);
$tk = Tracking::tick(60, null, 0);
$va = $sd->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$vA]);
$vb = $sd->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$vB]);
check('Παρακολούθηση: ο κύκλος ελέγχει μόνο όσα έχουν API (test/live)· χειροκίνητα voucher μένουν χωρίς κατάσταση',
    $tk['checked'] >= 2 && $va['track_status'] !== null && $va['tracked_at'] !== null && $vb['track_status'] === null && !Tracking::canTrack($vb) && Tracking::canTrack($va)
    && Settings::meta('tracking_last') !== null, json_encode([$tk, $va['track_status']]));
$tk2 = Tracking::tick(60);
check('Παρακολούθηση: δεν ξαναρωτά voucher που ελέγχθηκε πρόσφατα', $tk2['checked'] === 0, json_encode($tk2));
// Χειροκίνητη κατάσταση και «θέλουν ενέργεια»
Tracking::setManual($vB, 'failed', 'Δεν απάντησε');
$probs = array_column(Tracking::list('problems')['rows'], 'id');
$bad = false;
try {
    Tracking::setManual($vB, 'xyz');
} catch (\Throwable) {
    $bad = true;
}
Tracking::ack($vB, 'Νέα επίδοση αύριο');
$probs2 = array_column(Tracking::list('problems')['rows'], 'id');
$vb = $sd->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$vB]);
check('Αποστολές: ανεπιτυχής → «θέλουν ενέργεια», «τακτοποιήθηκε» τη βγάζει με σημείωση, άγνωστη κατάσταση απορρίπτεται',
    in_array($vB, $probs, true) && !in_array($vB, $probs2, true) && $bad && $vb['track_ack'] !== null && str_contains((string) $vb['track_note'], 'επίδοση'),
    json_encode([$probs, $probs2]));
// Κόλλησε: χωρίς κίνηση για πάνω από stuck_days
$sd->run("UPDATE vouchers SET track_status = 'transit', track_at = ? WHERE tenant_id = {T} AND id = ?", [date('Y-m-d H:i:s', time() - 5 * 86400), $vA]);
$l = Tracking::list('problems', ['q' => 'TRK-1']);
$all = Tracking::list('all', ['carrier' => 'ACS']);
check('Αποστολές: «κόλλησε» μετά από ' . Tracking::config()['stuck_days'] . ' ημέρες χωρίς κίνηση· φίλτρα μεταφορέα και αναζήτησης',
    array_column($l['rows'], 'id') === [$vA] && !array_diff(array_column($all['rows'], 'carrier'), ['ACS']) && count(array_intersect(array_column($all['rows'], 'id'), [$vA, $vB, $vC])) === 2 && isset($l['kpi']['problems']),
    json_encode(array_column($l['rows'], 'id')));
// Παράδοση: delivered_at και τελική κατάσταση
Tracking::setManual($vA, 'delivered');
$va = $sd->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$vA]);
check('Αποστολές: η παράδοση γράφει ημερομηνία παράδοσης και δεν ξαναελέγχεται',
    $va['delivered_at'] !== null && (Tracking::tick(60, null, 0) || true) && $sd->value('SELECT tracked_at FROM vouchers WHERE tenant_id = {T} AND id = ?', [$vA]) === $va['tracked_at'] && Tracking::label('delivered') !== 'delivered' && Tracking::tone('delivered') === 'ok');
$sv = view('shipments/index', ['title' => 'Αποστολές', 'nav' => 'shipments', 'tab' => 'all', 'f' => ['carrier' => '', 'status' => '', 'q' => ''],
    'carriers' => ['ACS', 'ELTA'], 'cfg' => Tracking::config(), 'last' => null] + Tracking::list('all'));
check('Αποστολές: η σελίδα δείχνει voucher, πελάτη, τηλέφωνο και κατάσταση', str_contains($sv, 'TSTA100') && str_contains($sv, 'Πελάτης Αποστολής') && str_contains($sv, 'tel:6900000000') && str_contains($sv, 'Παραδόθηκε'));

// ---------- Αντικαταβολές ----------
check('Αντικαταβολές: ποσά σε ελληνική και αγγλική μορφή, ημερομηνίες Excel',
    CodRecon::amount('1.234,50') === 1234.5 && CodRecon::amount('1,234.50') === 1234.5 && CodRecon::amount('45,5 €') === 45.5 && CodRecon::amount('abc') === null
    && CodRecon::amount('30') === 30.0 && CodRecon::date('20/12/2026') === '2026-12-20' && CodRecon::date('46011') === '2025-12-20' && CodRecon::norm(' tsta-100 ') === 'TSTA100');
$csv = "\xEF\xBB\xBFΑρ. Αποστολής;Παραλήπτης;Ποσό Αντικαταβολής;Ημ. Απόδοσης\nTSTA100;Πελάτης;45,50;19/12/2026\nMAN200;Δύο;25,00;19/12/2026\nZZZ999;Άγνωστος;12,00;19/12/2026\nTSTC300;Τρία;5,00;19/12/2026\n;ΣΥΝΟΛΟ;87,50;\n";
$rows = CodRecon::readCsv($csv);
$det = CodRecon::detect($rows);
check('Αντικαταβολές: CSV με BOM και «;», αυτόματη εύρεση στηλών voucher, ποσού και ημερομηνίας',
    count($rows) === 6 && $det['header'] && $det['number'] === 0 && $det['amount'] === 2 && $det['date'] === 3 && $det['matches'] >= 2, json_encode($det, JSON_UNESCAPED_UNICODE));
$pre = CodRecon::match($rows, $det);
$n0 = (int) $sd->value('SELECT COUNT(*) FROM cod_imports WHERE tenant_id = {T}');
check('Αντικαταβολές: προεπισκόπηση χωρίς αποθήκευση — συμφωνεί, διαφορά, άγνωστο, χωρίς αντικαταβολή· η γραμμή συνόλου αγνοείται',
    $pre['sum']['lines'] === 4 && $pre['sum']['ok'] === 1 && $pre['sum']['diff'] === 1 && $pre['sum']['unknown'] === 1 && $pre['sum']['nocod'] === 1
    && $pre['sum']['delta'] === 0.0 && $n0 === 0, json_encode($pre['sum']));
$sv1 = CodRecon::match($rows, $det, true, ['carrier' => 'ACS', 'filename' => 'apodosi.csv', 'paid_on' => '2026-12-20']);
$va = $sd->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$vA]);
$again = CodRecon::match($rows, $det);
check('Αντικαταβολές: η καταχώριση σημειώνει τα voucher ως αποδοθέντα· δεύτερη εισαγωγή του ίδιου αρχείου = «ήδη αποδόθηκε»',
    (int) $sd->value('SELECT COUNT(*) FROM cod_lines WHERE tenant_id = {T} AND import_id = ?', [$sv1['sum']['import_id']]) === 4
    && (float) $va['cod_paid'] === 45.5 && $va['cod_paid_on'] === '2026-12-19' && $again['sum']['dup'] === 3 && $again['sum']['ok'] === 0, json_encode($again['sum']));
$pend = array_column(CodRecon::pending(), 'id');
$diffs = CodRecon::openDiffs();
$dl = (int) $sd->value("SELECT id FROM cod_lines WHERE tenant_id = {T} AND result = 'diff'");
CodRecon::fix($dl, 'Θα αποδοθεί η διαφορά');
check('Αντικαταβολές: εκκρεμή χωρίς τα αποδοθέντα, ανοιχτές διαφορές, τακτοποίηση με σημείωση',
    !in_array($vA, $pend, true) && !in_array($vC, $pend, true) && count($diffs) === 3 && count(CodRecon::openDiffs()) === 2
    && $sd->value('SELECT result FROM cod_lines WHERE tenant_id = {T} AND id = ?', [$dl]) === 'fixed' && CodRecon::summary() !== [], json_encode([$pend, count($diffs)]));
$noLines = false;
try {
    CodRecon::match([['α', 'β'], ['', '']], ['header' => true, 'number' => 0, 'amount' => 1]);
} catch (\RuntimeException) {
    $noLines = true;
}
// Αρχείο Excel (.xlsx) χωρίς βιβλιοθήκες
$xf = ROOT . '/storage/test-cod.xlsx';
$z = new \ZipArchive();
$z->open($xf, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
$z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
$z->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="A" sheetId="1" r:id="rId1"/></sheets></workbook>');
$z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
$z->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Voucher</t></si><si><t>Ποσό</t></si><si><t>TSTA100</t></si></sst>');
$z->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row><row r="2"><c r="A2" t="s"><v>2</v></c><c r="C2"><v>45.5</v></c></row></sheetData></worksheet>');
$z->close();
$xr = CodRecon::read($xf, 'apodosi.xlsx');
@unlink($xf);
$xlsErr = false;
try {
    CodRecon::read(__FILE__, 'palio.xls');
} catch (\RuntimeException) {
    $xlsErr = true;
}
check('Αντικαταβολές: ανάγνωση .xlsx (κενά κελιά στη σωστή στήλη), μήνυμα για .xls, σφάλμα χωρίς γραμμές',
    $xr[0] === ['Voucher', 'Ποσό'] && ($xr[1][0] ?? '') === 'TSTA100' && ($xr[1][2] ?? '') === '45.5' && ($xr[1][1] ?? null) === '' && $xlsErr && $noLines, json_encode($xr, JSON_UNESCAPED_UNICODE));

// ---------- Οθόνη αποθήκης ----------
Settings::set('tv', []);
$noTv = TvController::url() === null;
TvController::setToken(true);
$url = (string) TvController::url();
$tok1 = TvController::config()['token'];
TvController::setToken(true);
$tok2 = TvController::config()['token'];
$snap = TvController::snapshot();
Settings::set('tv', ['names' => false] + TvController::config());
$snap2 = TvController::snapshot();
TvController::setToken(false);
check('Οθόνη αποθήκης: μυστικός σύνδεσμος ανά εταιρεία, αλλάζει και ακυρώνεται, στοιχεία χωρίς πελάτες',
    $noTv && preg_match('#^/tv/\d+\.[a-f0-9]{32}$#', $url) && $tok1 !== $tok2 && TvController::url() === null
    && isset($snap['flow']['ready'], $snap['total']['picked'], $snap['ship']['problems']) && count($snap['hours']) === 24 && !str_contains(json_encode($snap, JSON_UNESCAPED_UNICODE), 'Πελάτης')
    && !array_filter($snap2['people'], static fn($p) => !str_starts_with($p['name'], 'Picker ')), json_encode($snap['flow']));
$tvHtml = partial('tv/show', ['key' => '1.' . str_repeat('a', 32), 'title' => 'Αποθήκη', 'color' => '#4f46e5', 'd' => $snap]);
check('Οθόνη αποθήκης: η σελίδα ανανεώνεται μόνη της και δεν ευρετηριάζεται', str_contains($tvHtml, 'noindex') && str_contains($tvHtml, '/data') && str_contains($tvHtml, 'setInterval(load, LIVE || 30000)'));

// ---------- Ετικέτες ----------
$ex = LabelsController::expandBins("A01-A03\nb1a-b1c\n ΑΠΟΘΗΚΗ-2 \nA02\nZ9");
check('Ετικέτες: περιοχές θέσεων (A01-A03, B1A-B1C), χωρίς διπλές, κεφαλαία',
    $ex === ['A01', 'A02', 'A03', 'B1A', 'B1B', 'B1C', 'ΑΠΟΘΗΚΗ-2', 'Z9'] && count(LabelsController::expandBins(implode("\n", array_map(static fn($p) => "$p" . '1-' . $p . '900', ['K', 'L', 'M'])))) === LabelsController::MAX, json_encode($ex, JSON_UNESCAPED_UNICODE));
$lb = partial('labels/print', ['tpl' => 'item-50x30', 't' => LabelsController::TEMPLATES['item-50x30'], 'qr' => false,
    'labels' => [['code' => 'SKU-1', 'barcode' => 'SKU-1', 'name' => 'Φόρεμα', 'color' => 'Μαύρο', 'size' => 'M', 'bin' => 'A01']]]);
$lb2 = partial('labels/print', ['tpl' => 'bin-a4', 't' => LabelsController::TEMPLATES['bin-a4'], 'qr' => true, 'labels' => [['bin' => 'A01'], ['bin' => 'A02']]]);
check('Ετικέτες: σελίδα εκτύπωσης με μέγεθος χαρτιού, barcode Code128 και QR',
    str_contains($lb, 'size:50mm 30mm') && substr_count($lb, 'class="bc"') === 1 && str_contains($lb, 'Φόρεμα') && str_contains($lb2, 'size:A4')
    && substr_count($lb2, 'class="bc"') === 2 && substr_count($lb2, 'class="qr"') === 2);

// ---------- Δικαιώματα ----------
$pm = \App\Core\Perms::all();
check('Δικαιώματα αποστολών: shipments.view, cod.manage, labels.print· οι αντικαταβολές μόνο στον admin από προεπιλογή',
    isset($pm['shipments.view'], $pm['cod.manage'], $pm['labels.print']) && in_array('shipments.view', \App\Core\Perms::DEFAULT_ROLES['packer'][1] ?? [], true)
    && !in_array('cod.manage', \App\Core\Perms::DEFAULT_ROLES['supervisor'][1] ?? [], true), json_encode(array_keys(\App\Core\Perms::DEFAULT_ROLES)));
