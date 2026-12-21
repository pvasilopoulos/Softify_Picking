<?php
declare(strict_types=1);

/** Tests: μαζική αποδέσμευση παραγγελιών (ανάλυση κειμένου, έλεγχος, αποδέσμευση, λίστα επιστροφής, σελίδα). Φορτώνεται από το tests/run.php. */

use App\Core\App;
use App\Services\Batches;
use App\Services\BulkUnbatch;

echo "▶ Μαζική αποδέσμευση παραγγελιών\n";
$ud = App::db();

check('Ανάλυση: κόμμα, κενό, νέα γραμμή, ερωτηματικό, χωρίς διπλούς', BulkUnbatch::parse(" 101, 102\n103;104 101\t\"105\" ") === ['101', '102', '103', '104', '105']);
check('Ανάλυση: κενό κείμενο', BulkUnbatch::parse(" ,\n ") === []);
check('Ανάλυση: όριο ' . BulkUnbatch::MAX, count(BulkUnbatch::parse(implode(',', range(1, BulkUnbatch::MAX + 20)))) === BulkUnbatch::MAX);

// Δοκιμαστικές παραγγελίες (αριθμός παραγγελίας ≠ FINDOC), μία γραμμή η καθεμία
$uo = [];
foreach ([1, 2, 3, 4] as $i) {
    $f = 880000 + $i;
    $ud->insert('orders', ['findoc' => $f, 'fincode' => 'UB-' . $i, 'customer_name' => 'Πελάτης ' . $i, 'status' => 'open', 'synced_at' => now(), 'seen_at' => now()]);
    $ud->insert('order_lines', ['findoc' => $f, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 990000 + $i, 'item_code' => 'UBSKU-' . $i, 'item_name' => 'Είδος ' . $i, 'bin' => 'A-0' . $i, 'qty_ordered' => 2, 'qty_open' => 2]);
    $uo[] = $f;
}
[$u1, $u2, $u3, $u4] = $uo;
$ub = (new Batches())->create([$u1, $u2, $u3]);
$fc = static fn(int $f) => (string) $ud->value('SELECT fincode FROM orders WHERE tenant_id = {T} AND findoc = ?', [$f]);
// Η 1η έχει συλλεγμένο τεμάχιο, η 3η έχει voucher (συσκευάστηκε)
$ul = $ud->one('SELECT id, item_code, bin FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum LIMIT 1', [$u1]);
$ud->run('UPDATE order_lines SET qty_picked = 1 WHERE tenant_id = {T} AND id = ?', [$ul['id']]);
$ud->run('UPDATE orders SET packed_at = ? WHERE tenant_id = {T} AND findoc = ?', [now(), $u3]);

$tok = [$fc($u1), (string) $u2, $fc($u3), $fc($u4), '99999999999', (string) $u1];
$rows = BulkUnbatch::check($tok);
$by = array_column($rows, null, 'token');
check('Έλεγχος: παραγγελία σε picking → θα αποδεσμευτεί, με συλλεγμένα', $by[$fc($u1)]['ok'] && $by[$fc($u1)]['picked'] == 1 && $by[$fc($u1)]['batch'] === $ub['code']);
check('Έλεγχος: βρίσκει και με FINDOC', $by[(string) $u2]['ok'] && $by[(string) $u2]['findoc'] === $u2);
check('Έλεγχος: με voucher → όχι', !$by[$fc($u3)]['ok'] && str_contains($by[$fc($u3)]['reason'], 'voucher'));
check('Έλεγχος: εκκρεμής (όχι σε picking) → όχι', !$by[$fc($u4)]['ok'] && str_contains($by[$fc($u4)]['reason'], 'Δεν είναι σε picking'));
check('Έλεγχος: άγνωστος αριθμός → δεν βρέθηκε', !$by['99999999999']['ok'] && $by['99999999999']['findoc'] === null);
check('Έλεγχος: ίδια παραγγελία δύο φορές (αριθμός και FINDOC) → η δεύτερη αγνοείται', !$by[(string) $u1]['ok'] && str_contains($by[(string) $u1]['reason'], 'ήδη'));
check('Έλεγχος: τίποτα δεν άλλαξε', $ud->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$u1]) === 'batched');

$evBefore = (int) $ud->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'unbatch'");
$res = BulkUnbatch::run($tok, 'ακύρωση πελάτη');
check('Αποδέσμευση: 2 αποδεσμεύτηκαν, οι υπόλοιπες με αιτία', count($res['released']) === 2 && count($res['failed']) === count($rows) - 2);
check('Αποδέσμευση: επιστρέφουν στις εκκρεμείς, μηδενίζονται τα συλλεγμένα',
    $ud->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$u1]) === 'open' && $ud->value('SELECT batch_id FROM orders WHERE tenant_id = {T} AND findoc = ?', [$u2]) === null
    && (float) $ud->value('SELECT qty_picked FROM order_lines WHERE tenant_id = {T} AND id = ?', [$ul['id']]) == 0);
check('Αποδέσμευση: η συσκευασμένη μένει στο picking', $ud->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$u3]) === 'batched');
check('Λίστα επιστροφής: το συλλεγμένο είδος με θέση και παραγγελία', count($res['returns']) === 1 && $res['returns'][0]['code'] === $ul['item_code']
    && $res['returns'][0]['qty'] == 1 && str_contains(implode(',', $res['returns'][0]['from']), $fc($u1)));
$ev = $ud->one("SELECT data FROM events WHERE tenant_id = {T} AND type = 'unbatch' AND ref = ? ORDER BY id DESC LIMIT 1", [(string) $u1]);
$evd = json_decode((string) ($ev['data'] ?? ''), true) ?: [];
check('Ιστορικό: κάθε αποδέσμευση με αιτία και picking', (int) $ud->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'unbatch'") === $evBefore + 2
    && ($evd['reason'] ?? '') === 'ακύρωση πελάτη' && ($evd['batch'] ?? '') === $ub['code'] && !empty($evd['bulk']));
check('Ιστορικό: συνολικό συμβάν μαζικής αποδέσμευσης', (int) $ud->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'unbatch.bulk'") >= 1);

$html = partial('unbatch/index', ['text' => '', 'reason' => '', 'rows' => $rows, 'last' => $res + ['tenant' => 1], 'max' => BulkUnbatch::MAX]);
check('Σελίδα: αποτέλεσμα, λίστα επιστροφής και έλεγχος', str_contains($html, 'Επιστροφή στο ράφι') && str_contains($html, 'Τι θα γίνει') && str_contains($html, '/unbatch/print'));
$pr = partial('unbatch/print', ['r' => $res]);
check('Εκτύπωση λίστας επιστροφής', str_contains($pr, $ul['item_code']) && str_contains($pr, 'ακύρωση πελάτη'));

// Καθάρισμα: η 3η χωρίς voucher, εκτός picking
$ud->run('UPDATE orders SET packed_at = NULL WHERE tenant_id = {T} AND findoc = ?', [$u3]);
(new Batches())->unbatch($u3);
check('Καθάρισμα: το picking έκλεισε', $ud->value("SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?", [$u3]) === 'open');
$ud->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc IN (' . implode(',', $uo) . ')');
$ud->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc IN (' . implode(',', $uo) . ')');
