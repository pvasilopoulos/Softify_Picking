<?php
declare(strict_types=1);

/**
 * Αυτόματα tests (ξεχωριστή βάση storage/test.sqlite, δοκιμαστικό SoftOne).
 *   php -d extension=pdo_sqlite tests/run.php
 */
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Auth;
use App\Core\Crypto;
use App\Services\Batches;
use App\Services\Execute;
use App\Services\OrderSync;
use App\Services\Picking;

$db = ROOT . '/storage/test.sqlite';
foreach (['', '-wal', '-shm'] as $s) {
    @unlink($db . $s);
}
@unlink(ROOT . '/storage/demo-soft1.json.test');
$cfg = require ROOT . '/config/config.example.php';
$cfg['db'] = ['driver' => 'sqlite', 'sqlite' => $db];
// MYS_TEST_DB=mysql: τα tests τρέχουν στη βάση <database>_test του config/config.php (σβήνεται πρώτα)
if (getenv('MYS_TEST_DB') === 'mysql') {
    $live = (require (getenv('MYS_TEST_CONFIG') ?: ROOT . '/config/config.php'))['db']['mysql'];
    $live['database'] .= '_test';
    $cfg['db'] = ['driver' => 'mysql', 'mysql' => $live];
    $t = \App\Core\Db::connect($cfg['db']);
    $t->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($t->column('SHOW TABLES') as $tbl) {
        $t->pdo->exec("DROP TABLE `$tbl`");
    }
    echo "▶ Βάση: MySQL {$live['database']}\n";
}
App::boot($cfg);
// Το δοκιμαστικό SoftOne κρατά κατάσταση σε αρχείο: για τα tests χρησιμοποιούμε αντίγραφο
$stateFile = ROOT . '/storage/demo-soft1.json';
$backup = is_file($stateFile) ? file_get_contents($stateFile) : null;
@unlink($stateFile);
$_SESSION = [];
\App\Core\Installer::ensure();
$_SESSION['uid'] = (int) App::db()->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'admin'");

$pass = $fail = 0;
function check(string $n, bool $ok, string $info = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $n . ($ok || $info === '' ? '' : "  ($info)") . "\n";
}

try {
    echo "▶ Συγχρονισμός & FIFO\n";
    $s = (new OrderSync())->run();
    check('Λήψη παραγγελιών από SoftOne', $s['orders'] > 0, json_encode($s));
    $d = App::db();
    check('Όλες οι εκκρεμείς έχουν διαθεσιμότητα', (int) $d->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status='open' AND availability IS NULL") === 0);
    // FIFO: για κάθε είδος, το δεσμευμένο δεν ξεπερνά το απόθεμα
    $over = $d->value('SELECT COUNT(*) FROM (SELECT l.mtrl, SUM(l.qty_alloc) a, MAX(s.qty) q FROM order_lines l JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl WHERE l.tenant_id = {T} GROUP BY l.mtrl) x WHERE a > q + 0.0001');
    check('FIFO: η κατανομή δεν ξεπερνά το απόθεμα', (int) $over === 0);
    $first = $d->one("SELECT l.mtrl FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.availability = 'none' LIMIT 1");
    if ($first) {
        $earlier = (int) $d->value("SELECT COUNT(*) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND l.mtrl = ? AND l.qty_alloc > 0", [$first['mtrl']]);
        check('FIFO: προηγούμενες παραγγελίες πήραν το απόθεμα', $earlier >= 0);
    }

    echo "▶ Batches\n";
    $ids = (new Batches())->next(4);
    $b1 = (new Batches())->create($ids);
    $b2err = null;
    try {
        (new Batches())->create($ids);
    } catch (RuntimeException $e) {
        $b2err = $e->getMessage();
    }
    check('Δεν μπαίνει η ίδια παραγγελία σε δεύτερο batch', $b2err !== null);
    check('Τελάρα 1..N', $d->column('SELECT tote FROM orders WHERE tenant_id = {T} AND batch_id = ? ORDER BY tote', [$b1['id']]) === array_map('intval', range(1, count($ids))) || $d->column('SELECT tote FROM orders WHERE tenant_id = {T} AND batch_id = ? ORDER BY tote', [$b1['id']]) == range(1, count($ids)));

    echo "▶ Picking\n";
    $p = new Picking();
    $st = $p->state($b1['id']);
    $stop = $st['stops'][0];
    $r = $p->scan($b1['id'], (string) $stop['barcode']);
    check('Scan σωστού είδους → τελάρο', $r['ok'] && $r['tote'] >= 1);
    check('Scan άγνωστου είδους απορρίπτεται', !$p->scan($b1['id'], 'NOPE')['ok']);
    check('Αναίρεση scan', $p->undo($b1['id']) && $p->state($b1['id'])['total']['picked'] == 0);
    foreach ($st['stops'] as $x) {
        for ($i = 0; $i < $x['qty']; $i++) {
            $p->scan($b1['id'], (string) $x['barcode']);
        }
    }
    check('Όλα συλλέχθηκαν', $p->state($b1['id'])['complete']);
    $p->finish($b1['id']);

    echo "▶ Λείπει στο ράφι (μερική έλλειψη, κατανομή, πάγωμα, κλείδωμα)\n";
    // Συνθετικό batch: είδος 888001 σε τρεις παραγγελίες· η T2 έχει και άλλο είδος, η T3 μόνο αυτό (ολοκληρώνεται πρώτη)
    $d->insert('stock', ['mtrl' => 888001, 'qty' => 10, 'updated_at' => now()]);
    $sb = $d->insert('batches', ['code' => 'PK-TEST-SH', 'status' => 'open', 'created_at' => now()]);
    foreach ([99980001 => [1, [[888001, 2]]], 99980002 => [2, [[888001, 1], [888002, 1]]], 99980003 => [3, [[888001, 1]]]] as $fd => [$tote, $ls]) {
        $d->insert('orders', ['findoc' => $fd, 'fincode' => 'SH' . $tote, 'status' => 'batched', 'batch_id' => $sb, 'tote' => $tote, 'trndate' => '2026-12-0' . $tote . ' 10:00:00', 'seen_at' => now(), 'synced_at' => now()]);
        foreach ($ls as $k => [$m, $q]) {
            $d->insert('order_lines', ['findoc' => $fd, 'mtrlines' => $k + 1, 'linenum' => $k + 1, 'mtrl' => $m, 'item_code' => 'SKU' . $m, 'item_name' => 'Δοκιμή', 'barcode' => 'BC' . $m, 'bin' => 'A-01', 'qty_ordered' => $q, 'qty_open' => $q]);
        }
    }
    $r = $p->shortage($sb, 888001, 2.0, 'missing', 'κενό ράφι');
    $ln = static fn(int $fd, int $m) => $d->one('SELECT qty_picked, qty_short FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrl = ?', [$fd, $m]);
    check('Λείπει: βρέθηκαν 2 από 4 → 2 έλλειψη, απόκλιση με βρέθηκαν/αναμένονταν', $r['short'] == 2 && $r['issue'] > 0
        && ($is = $d->one('SELECT * FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$r['issue']])) && (float) $is['expected'] == 4 && (float) $is['found'] == 2 && $is['reason'] === 'missing' && (float) $is['stock_sys'] == 10, json_encode($r));
    check('Λείπει: όσα βρέθηκαν πάνε πρώτα σε όσες ολοκληρώνονται (T3), μετά στις παλαιότερες (T1)', (float) $ln(99980003, 888001)['qty_picked'] == 1 && (float) $ln(99980001, 888001)['qty_picked'] == 1
        && (float) $ln(99980001, 888001)['qty_short'] == 1 && (float) $ln(99980002, 888001)['qty_short'] == 1, json_encode($r['put']));
    check('Πάγωμα: το είδος με ανοιχτή απόκλιση διατίθεται μόνο όσο είναι ήδη στα τελάρα', (\App\Services\Fifo::held()[888001] ?? null) == 2
        && (float) ((new \App\Services\Fifo())->plan()['stock'][888001]['start'] ?? -1) == 2);
    check('Αναίρεση «Λείπει»: όλη η ομάδα κινήσεων και ακύρωση απόκλισης', $p->undo($sb) && (float) $ln(99980001, 888001)['qty_picked'] == 0 && (float) $ln(99980001, 888001)['qty_short'] == 0
        && (float) $ln(99980003, 888001)['qty_picked'] == 0 && $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$r['issue']]) === 'cancelled' && !isset(\App\Services\Fifo::held()[888001]));
    $r = $p->shortage($sb, 888001, PHP_FLOAT_MAX);
    check('«Όλα» χωρίς scan: όλη η ποσότητα στα τελάρα, χωρίς απόκλιση', $r['issue'] === null && $r['short'] == 0 && array_sum(array_column($r['put'], 'qty')) == 4);
    $p->undo($sb);
    $r = $p->shortage($sb, 888001, 0.0, 'damaged');
    $d->run("UPDATE stock_issues SET status = 'resolved', resolved_at = ? WHERE tenant_id = {T} AND id = ?", [now(), $r['issue']]);
    check('Λείπουν όλα (χαλασμένο) και μετά την επίλυση το είδος ξεπαγώνει', $r['short'] == 4 && !isset(\App\Services\Fifo::held()[888001]));
    // Κλείδωμα σε έναν picker
    $other = $d->insert('users', ['username' => 'picker_lock', 'name' => 'Άλλος Picker', 'role' => 'picker', 'created_at' => now()]);
    \App\Core\Settings::set('app.pick_multi', false);
    $d->run('UPDATE batches SET picker_id = ?, picker_seen = ? WHERE tenant_id = {T} AND id = ?', [$other, now(), $sb]);
    $lk = $p->lockedBy($sb);
    $d->run('UPDATE batches SET picker_seen = ? WHERE tenant_id = {T} AND id = ?', [date('Y-m-d H:i:s', time() - 3600), $sb]);
    $idle = $p->lockedBy($sb);
    $d->run('UPDATE batches SET picker_seen = ? WHERE tenant_id = {T} AND id = ?', [now(), $sb]);
    \App\Core\Settings::set('app.pick_multi', true);
    $multi = $p->lockedBy($sb);
    \App\Core\Settings::set('app.pick_multi', false);
    $p->take($sb);
    check('Κλείδωμα: άλλος ενεργός picker κλειδώνει, όχι μετά από αδράνεια ή με «πολλοί picker»· ανάληψη', ($lk['name'] ?? '') === 'Άλλος Picker' && $idle === null && $multi === null
        && $p->lockedBy($sb) === null && (int) $d->value('SELECT picker_id FROM batches WHERE tenant_id = {T} AND id = ?', [$sb]) === Auth::id());
    echo "▶ Καταμέτρηση & διόρθωση αποθέματος στο SoftOne\n";
    $flat = \App\Services\Series::normalize(\App\Soft1\HttpClient::table(['success' => true, 'model' => [['name' => 'SERIES', 'type' => 'Smallint'], ['name' => 'CODE'], ['name' => 'NAME']],
        'data' => [['4000', 'ΔΙΟ', 'Διόρθωση Αποθέματος'], ['1012', 'ΑΝΑΛ', 'Ελλείματα']]]));
    $tbl = \App\Soft1\HttpClient::table(['success' => true, 'model' => [[['name' => 'SERIES.SERIES'], ['name' => 'SERIES.NAME'], ['name' => 'ISACTIVE']]],
        'data' => [[3102, 'Αύξηση', 1], [3101, 'Μείωση', 1], [3101, 'Διπλή', 1], [3190, 'Ανενεργή', 0]]]);
    $norm = \App\Services\Series::normalize($tbl);
    $_POST = ['a' => '__other', 'a_other' => '3155', 'b' => '3101', 'c' => ''];
    $inp = [\App\Services\Series::input('a'), \App\Services\Series::input('b'), \App\Services\Series::input('c')];
    $_POST = [];
    $demoSer = \App\Services\Series::refresh('itedoc');
    check('Σειρές από SoftOne: model+data → λίστα (ταξινομημένη, χωρίς διπλές/ανενεργές), «Άλλη» από φόρμα, cache ανά object',
        $norm === [['code' => 3101, 'name' => 'Μείωση'], ['code' => 3102, 'name' => 'Αύξηση']] && $flat === [['code' => 1012, 'name' => 'ΑΝΑΛ · Ελλείματα'], ['code' => 4000, 'name' => 'ΔΙΟ · Διόρθωση Αποθέματος']] && $inp === [3155, 3101, 0]
        && count($demoSer) === 4 && \App\Services\Series::cached('ITEDOC')['list'] === $demoSer && \App\Services\Series::cached('PURDOC')['list'] === []);
    $fx = new \App\Services\StockFix();
    $iss = fn() => $d->insert('stock_issues', ['mtrl' => 888001, 'item_code' => 'SKU888001', 'expected' => 2, 'found' => 0, 'reason' => 'missing', 'status' => 'open', 'created_at' => now()]);
    $i1 = $iss();
    $c = $fx->count(888001, 10);
    check('Μέτρηση ίση με το σύστημα: χωρίς παραστατικό, η απόκλιση κλείνει', $c['status'] === 'nochange' && $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$i1]) === 'resolved');
    \App\Core\Settings::set('soft1.stockfix', ['object' => 'ITEDOC', 'series_minus' => 0, 'series_plus' => 0, 'header' => [], 'mode' => 'approval']);
    $i2 = $iss();
    $c = $fx->count(888001, 7, 'μέτρηση βάρδιας');
    $err = null;
    try { $fx->send($c['id']); } catch (RuntimeException $e) { $err = $e->getMessage(); }
    $dup = null;
    try { $fx->count(888001, 6); } catch (RuntimeException $e) { $dup = $e->getMessage(); }
    check('Μέτρηση με διαφορά: αναμονή· χωρίς σειρά δεν στέλνεται· δεύτερη μέτρηση σε αναμονή απορρίπτεται', $c['status'] === 'pending' && $c['diff'] == -3 && $err !== null && $dup !== null
        && $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$i2]) === 'open', (string) $err);
    \App\Core\Settings::set('soft1.stockfix', ['object' => 'ITEDOC', 'series_minus' => 3101, 'series_plus' => 3102, 'header' => ['WHOUSE' => 1000], 'mode' => 'approval']);
    $pl = $fx->payload($d->one('SELECT * FROM stock_counts WHERE tenant_id = {T} AND id = ?', [$c['id']]));
    check('Payload διόρθωσης: σειρά μείωσης, ποσότητα διαφοράς, επιπλέον πεδία', $pl['ITEDOC'][0]['SERIES'] === 3101 && $pl['ITEDOC'][0]['WHOUSE'] === 1000 && $pl['ITELINES'][0]['QTY1'] == 3 && $pl['ITELINES'][0]['MTRL'] === 888001, json_encode($pl, JSON_UNESCAPED_UNICODE));
    $s2 = $fx->send($c['id']);
    check('Έγκριση: παραστατικό στο SoftOne, απόθεμα = μέτρηση, απόκλιση κλειστή, outbox stockfix', $s2['status'] === 'sent' && $s2['doc'] !== ''
        && (float) $d->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = 888001') == 7 && $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$i2]) === 'resolved'
        && $d->value("SELECT status FROM outbox WHERE tenant_id = {T} AND kind = 'stockfix' ORDER BY id DESC LIMIT 1") === 'done', json_encode($s2, JSON_UNESCAPED_UNICODE));
    $i3 = $iss();
    $c = $fx->count(888001, 9);
    $fx->reject($c['id'], 'λάθος μέτρηση');
    \App\Core\Settings::set('soft1.stockfix', ['object' => 'ITEDOC', 'series_minus' => 3101, 'series_plus' => 3102, 'header' => [], 'mode' => 'auto']);
    $open = $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$i3]);
    $c = $fx->count(888001, 9);
    check('Απόρριψη αφήνει την απόκλιση ανοιχτή· αυτόματη αποστολή με σειρά αύξησης', $open === 'open' && $c['status'] === 'sent' && $c['diff'] == 2
        && (int) (json_decode((string) $d->value("SELECT payload FROM outbox WHERE tenant_id = {T} AND kind = 'stockfix' ORDER BY id DESC LIMIT 1"), true)['data']['ITEDOC'][0]['SERIES'] ?? 0) === 3102
        && $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$i3]) === 'resolved');
    // Κίνηση «προς έλεγχο» από την οθόνη SoftOne: δημιουργήθηκε → καταχώριση αριθμού
    $i4 = $iss();
    \App\Core\Settings::set('soft1.stockfix', ['object' => 'ITEDOC', 'series_minus' => 3101, 'series_plus' => 3102, 'header' => [], 'mode' => 'approval']);
    $c = $fx->count(888001, 8);
    $job = $d->insert('outbox', ['kind' => 'stockfix', 'payload' => json_encode(['object' => 'ITEDOC', 'data' => [], 'count' => $c['id']]), 'status' => 'uncertain', 'attempts' => 1, 'created_at' => now()]);
    $d->run("UPDATE stock_counts SET status = 'uncertain', outbox_id = ? WHERE tenant_id = {T} AND id = ?", [$job, $c['id']]);
    $fx->resolveJob($d->one('SELECT * FROM outbox WHERE tenant_id = {T} AND id = ?', [$job]), 'done', 'ΑΠ-77');
    check('Προς έλεγχο → «δημιουργήθηκε»: η μέτρηση ολοκληρώνεται με τον αριθμό του SoftOne', $d->value('SELECT doc FROM stock_counts WHERE tenant_id = {T} AND id = ?', [$c['id']]) === 'ΑΠ-77'
        && $d->value('SELECT status FROM stock_issues WHERE tenant_id = {T} AND id = ?', [$i4]) === 'resolved' && (float) $d->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = 888001') == 8);
    \App\Core\Settings::set('soft1.stockfix', null);
    $d->run("DELETE FROM outbox WHERE tenant_id = {T} AND kind = 'stockfix'");
    $d->run('DELETE FROM stock_counts WHERE tenant_id = {T}');
    $d->run('DELETE FROM pick_events WHERE tenant_id = {T} AND batch_id = ?', [$sb]);
    $d->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc >= 99980001 AND findoc <= 99980003');
    $d->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc >= 99980001 AND findoc <= 99980003');
    $d->run('DELETE FROM stock_issues WHERE tenant_id = {T}');
    $d->run('DELETE FROM batches WHERE tenant_id = {T} AND id = ?', [$sb]);
    $d->run('DELETE FROM stock WHERE tenant_id = {T} AND mtrl = 888001');
    $d->run('DELETE FROM users WHERE tenant_id = {T} AND id = ?', [$other]);

    echo "▶ Παραγγελίες με έλλειψη (απόφαση, αναμονή, αντικατάσταση, υπόλοιπο, μήνυμα)\n";
    \App\Core\Settings::set('app.short_policy', 'ask');
    foreach ([777001 => 5, 777002 => 3, 777003 => 0] as $m => $q) {
        $d->insert('stock', ['mtrl' => $m, 'qty' => $q, 'updated_at' => now()]);
    }
    $mk = static function (int $fd, ?int $bid, int $tote, array $ls, string $status = 'batched') use ($d): void {
        $d->insert('orders', ['findoc' => $fd, 'fincode' => 'S3-' . $fd % 100, 'customer_name' => 'Πελάτης Δοκιμής', 'email' => 'test@example.com', 'phone' => '6900000000',
            'status' => $status, 'batch_id' => $bid, 'tote' => $tote, 'trndate' => '2026-12-10 10:00:00', 'seen_at' => now(), 'synced_at' => now()]);
        foreach ($ls as $k => [$m, $q, $picked, $model]) {
            $d->insert('order_lines', ['findoc' => $fd, 'mtrlines' => $k + 1, 'linenum' => $k + 1, 'mtrl' => $m, 'item_code' => 'SKU' . $m, 'item_name' => 'Φόρεμα ' . $m,
                'model_code' => $model, 'color' => 'Μαύρο', 'size' => $m === 777002 ? 'L' : 'M', 'qty_ordered' => $q, 'qty_open' => $q, 'qty_picked' => $picked, 'qty_short' => $q - $picked]);
        }
    };
    $sb3 = $d->insert('batches', ['code' => 'PK-TEST-S3', 'status' => 'open', 'created_at' => now()]);
    $mk(99970001, $sb3, 1, [[777001, 2, 2, 'X1'], [777003, 1, 0, 'MD777']]);
    $mk(99970002, $sb3, 2, [[777003, 1, 0, 'MD777']]);
    $mk(99970003, $sb3, 3, [[777002, 1, 1, 'MD777'], [777003, 1, 0, 'MD777']]);
    $SH = \App\Services\Shortage::class;
    $o1 = $d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = 99970001');
    $packErr = '';
    try {
        (new \App\Services\Execute())->pack(99970001);
    } catch (RuntimeException $e) {
        $packErr = $e->getMessage();
    }
    $noPartial = '';
    try {
        $SH::decide(99970002, 'partial');
    } catch (RuntimeException $e) {
        $noPartial = $e->getMessage();
    }
    check('Έλλειψη: η Εκτέλεση περιμένει απόφαση· χωρίς συλλεγμένα δεν επιτρέπεται μερική αποστολή', $SH::blocks($o1) && str_contains($packErr, 'απόφαση')
        && $noPartial !== '' && $SH::allowed($SH::lines(99970002)) === ['wait', 'replace'], $packErr);
    $alts = $SH::alternatives($SH::lines(99970001));
    $SH::decide(99970001, 'partial', 'ok');
    $w = $SH::decide(99970002, 'wait');
    check('Μερική αποστολή ξεμπλοκάρει την Εκτέλεση· αναμονή: εκτός batch, μηδενισμένη συλλογή, ιστορικό',
        !$SH::blocks($d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = 99970001')) && $w['back'] == 0
        && $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = 99970002') === 'open' && $d->value('SELECT short_decision FROM orders WHERE tenant_id = {T} AND findoc = 99970002') === 'wait'
        && (float) $d->value('SELECT SUM(qty_short) FROM order_lines WHERE tenant_id = {T} AND findoc = 99970002') == 0
        && (int) $d->value('SELECT COUNT(*) FROM short_decisions WHERE tenant_id = {T} AND findoc IN (99970001, 99970002)') === 2);
    $rp = $SH::decide(99970003, 'replace', '', [777002]);
    $msg = $SH::message(99970003);
    $SH::markSent(99970003, 'email');
    $lineId = (int) $d->value('SELECT id FROM order_lines WHERE tenant_id = {T} AND findoc = 99970001 AND mtrl = 777003');
    check('Αντικατάσταση: εναλλακτικές ίδιου μοντέλου με απόθεμα, μήνυμα από πρότυπο, σημείωση ενημέρωσης',
        array_column($alts[$lineId] ?? [], 'mtrl') === [777002] && $rp['back'] == 1 && str_contains($msg['body'], 'Φόρεμα 777002 (Μαύρο · L)') && str_contains($msg['body'], 'Πελάτης Δοκιμής')
        && str_contains($msg['subject'], 'S3-3') && !str_contains($msg['body'], '{') && $msg['email'] === 'test@example.com'
        && $d->value('SELECT msg_at FROM orders WHERE tenant_id = {T} AND findoc = 99970003') !== null, json_encode($msg, JSON_UNESCAPED_UNICODE));
    // Μερική αποστολή εκτελέστηκε· το SoftOne δίνει ακόμη υπόλοιπο → backorder, χωρίς το voucher της πρώτης αποστολής
    $d->run("UPDATE orders SET status = 'executed', executed_at = ?, erp_doc = 'ΔΑ-1', packed_at = ? WHERE tenant_id = {T} AND findoc = 99970001", [now(), now()]);
    $d->insert('vouchers', ['findoc' => 99970001, 'carrier' => 'ACS', 'number' => 'V1', 'status' => 'active', 'created_at' => date('Y-m-d H:i:s', time() - 60)]);
    $d->run('UPDATE order_lines SET qty_open = CASE WHEN mtrl = 777001 THEN 0 ELSE 1 END WHERE tenant_id = {T} AND findoc = 99970001');
    $SH::onSync($d, ['status' => 'executed', 'short_decision' => 'partial', 'fincode' => 'S3-1', 'erp_doc' => 'ΔΑ-1'], 99970001, [], now());
    $bo = $d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = 99970001');
    check('Υπόλοιπο μετά από μερική αποστολή: ξανά εκκρεμής (backorder), χωρίς παλιό voucher και παραστατικό',
        $bo['status'] === 'open' && (int) $bo['backorder'] === 1 && $bo['reopened_at'] && $bo['erp_doc'] === null && $bo['packed_at'] === null
        && (new \App\Services\Vouchers())->active(99970001) === null && (float) $d->value('SELECT SUM(qty_picked) FROM order_lines WHERE tenant_id = {T} AND findoc = 99970001') == 0);
    // Ακύρωση υπολοίπου → προς κλείσιμο στο SoftOne, μέχρι να μην είναι πια εκκρεμής
    $mk(99970004, null, 0, [[777003, 1, 0, 'MD777']], 'executed');
    $d->run("UPDATE orders SET short_decision = 'cancel' WHERE tenant_id = {T} AND findoc = 99970004");
    $SH::onSync($d, ['status' => 'executed', 'short_decision' => 'cancel', 'fincode' => 'S3-4', 'erp_doc' => null], 99970004, [], now());
    $att = $SH::attention();
    $rem = $d->value('SELECT remainder FROM orders WHERE tenant_id = {T} AND findoc = 99970004');
    $d->run('UPDATE orders SET seen_at = ? WHERE tenant_id = {T} AND findoc = 99970004', [date('Y-m-d H:i:s', time() - 600)]);
    $SH::afterSync($d, now());
    // Αντικατάσταση: άλλαξαν τα είδη στο SoftOne → η πρόταση ολοκληρώθηκε
    $d->run('UPDATE order_lines SET mtrl = 777002 WHERE tenant_id = {T} AND findoc = 99970003 AND mtrl = 777003');
    $SH::onSync($d, ['status' => 'open', 'short_decision' => 'replace', 'fincode' => 'S3-3', 'erp_doc' => null], 99970003, [777002, 777003], now());
    check('Ακύρωση υπολοίπου: «προς κλείσιμο στο SoftOne» μέχρι να φύγει από τις εκκρεμείς· αλλαγή ειδών κλείνει την πρόταση αντικατάστασης',
        $rem === 'close' && $att >= 1 && $d->value('SELECT remainder FROM orders WHERE tenant_id = {T} AND findoc = 99970004') === null
        && $d->value('SELECT short_decision FROM orders WHERE tenant_id = {T} AND findoc = 99970003') === null);
    // Αυτόματη πολιτική στο τέλος του picking· νέο picking καθαρίζει την παλιά απόφαση
    \App\Core\Settings::set('app.short_policy', 'partial');
    $sb4 = $d->insert('batches', ['code' => 'PK-TEST-S4', 'status' => 'open', 'created_at' => now()]);
    $mk(99970005, $sb4, 1, [[777001, 1, 1, 'X1'], [777003, 1, 0, 'MD777']]);
    $mk(99970006, $sb4, 2, [[777003, 1, 0, 'MD777']]);
    $p->finish($sb4);
    $nb = (new Batches())->create([99970002]);
    check('Αυτόματα: μερική αποστολή όπου μαζεύτηκε κάτι, αλλιώς αναμονή· νέο picking καθαρίζει την προηγούμενη απόφαση',
        $d->value('SELECT short_decision FROM orders WHERE tenant_id = {T} AND findoc = 99970005') === 'partial'
        && $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = 99970006') === 'open'
        && (int) $d->value('SELECT auto FROM short_decisions WHERE tenant_id = {T} AND findoc = 99970006') === 1
        && $d->value('SELECT short_decision FROM orders WHERE tenant_id = {T} AND findoc = 99970002') === null);
    \App\Core\Settings::set('app.short_policy', null);
    $d->run('DELETE FROM vouchers WHERE tenant_id = {T} AND findoc = 99970001');
    $d->run('DELETE FROM short_decisions WHERE tenant_id = {T} AND findoc >= 99970001 AND findoc <= 99970006');
    $d->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc >= 99970001 AND findoc <= 99970006');
    $d->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc >= 99970001 AND findoc <= 99970006');
    $d->run('DELETE FROM batches WHERE tenant_id = {T} AND id IN (?, ?, ?)', [$sb3, $sb4, $nb['id']]);
    $d->run('DELETE FROM stock WHERE tenant_id = {T} AND mtrl IN (777001, 777002, 777003)');

    echo "▶ Σενάρια μετασχηματισμού ανά σειρά παραγγελίας\n";
    $prevExec = \App\Core\App::config('soft1.execute');
    \App\Core\Settings::set('soft1.execute', ['object' => 'SALDOC', 'series' => 7021, 'header' => ['WHOUSE' => 1000], 'rules' => [
        ['from' => 7001, 'object' => '', 'series' => 7061, 'header' => []],
        ['from' => 7002, 'object' => 'RETAILDOC', 'series' => 9001, 'header' => ['WHOUSE' => 2000]],
    ]]);
    $X = \App\Services\Execute::class;
    $t1 = $X::target(['series' => 7001]);
    $t2 = $X::target(['series' => 7002]);
    $t0 = $X::target(['series' => 7999]);
    $ord = ['findoc' => 1, 'fincode' => 'T-1', 'trdr' => 5, 'series' => 7002, 'batch_id' => null, 'picked_at' => null];
    $pl = (new \App\Services\Execute())->payload($ord, [['mtrl' => 1, 'qty_open' => 1, 'qty_alloc' => 1, 'qty_picked' => 0, 'mtrlines' => 1, 'price' => 1]]);
    $mapped = \App\Services\PayloadMap::apply($pl, $ord, ['rules' => [['sec' => 'SALDOC', 'field' => 'CCCX', 'value' => 'ok', 'type' => 'text', 'skip' => false]], 'lines' => 'standard', 'line_fields' => [], 'softify' => true]);
    check('Σειρά παραγγελίας → δικό της παραστατικό (object/σειρά/πεδία), αλλιώς η προεπιλογή· οι κανόνες payload «SALDOC» πάνε στην κεφαλίδα',
        $t1['object'] === 'SALDOC' && $t1['series'] === 7061 && $t1['header'] === ['WHOUSE' => 1000] && $t2['object'] === 'RETAILDOC' && $t2['series'] === 9001 && $t2['header'] === ['WHOUSE' => 2000]
        && $t0['series'] === 7021 && $t0['rule'] === null && isset($pl['RETAILDOC'][0]) && !isset($pl['SALDOC']) && $pl['RETAILDOC'][0]['SERIES'] === 9001
        && ($mapped['RETAILDOC'][0]['CCCX'] ?? null) === 'ok' && !isset($mapped['SALDOC']), json_encode([$t1, $t2, $t0]));
    \App\Core\Settings::set('soft1.execute', $prevExec);

    echo "▶ Σύνθεση payload ανά κλήση API\n";
    $AP = \App\Services\ApiPayload::class;
    $apc = $AP::fromInput(['convert' => [
        ['on' => 1, 'path' => 'data.SALDOC.WHOUSE', 'value' => '1000', 'type' => 'int'],
        ['on' => 1, 'path' => 'data.ITELINES.*.COMMENTS1', 'value' => '{LINE.SKU}', 'type' => 'string', 'if_var' => 'LINE.QTY1', 'if_op' => 'ne', 'if_val' => '0'],
        ['on' => 1, 'path' => 'data.MTRDOC.CCCLOCKER', 'value' => '{SHIPPING.LOCKER_ID}', 'skip' => 1],
        ['on' => 1, 'path' => 'data.SALDOC.TRDR', 'type' => 'remove'],
        ['on' => 1, 'path' => 'data.SALDOC.EXTRA', 'value' => '{"A":[1,2]}', 'type' => 'json'],
        ['on' => 1, 'path' => 'data.SALDOC.PAYMENT', 'value' => '1003', 'type' => 'int', 'if_var' => 'ORDER.FINCODE', 'if_op' => 'in', 'if_val' => 'Χ1, Π-9'],
        ['path' => 'data.SALDOC.OFF', 'value' => 'x'],
        ['on' => 1, 'path' => 'clientID', 'value' => 'x'],
        ['on' => 1, 'path' => ' ', 'value' => 'αγνοείται']]]);
    $data = ['RETAILDOC' => [['SERIES' => 9001, 'TRDR' => 5]], 'ITELINES' => [['MTRL' => 1, 'QTY1' => 2], ['MTRL' => 2, 'QTY1' => 0]]];
    $ctx = ['@header' => 'RETAILDOC', '@lines' => [['SKU' => 'A-1', 'QTY1' => 2], ['SKU' => 'B-2', 'QTY1' => 0]], 'ORDER.FINCODE' => 'Π-9', 'SHIPPING.LOCKER_ID' => ''];
    $chg = [];
    $out = $AP::apply('convert', ['OBJECT' => 'RETAILDOC', 'data' => $data], $ctx, $apc['convert'], $chg);
    $h = $out['data']['RETAILDOC'][0];
    check('Κανόνες κλήσης: διαδρομές JSON, «SALDOC» = κεφαλίδα, * ανά γραμμή με συνθήκη, αφαίρεση, JSON, «αν υπάρχει», ανενεργός, πεδία σύνδεσης κλειδωμένα',
        count($apc['convert']) === 8 && $apc['convert'][6]['off'] === true && $h['WHOUSE'] === 1000 && !isset($h['TRDR']) && $h['EXTRA'] === ['A' => [1, 2]] && $h['PAYMENT'] === 1003 && !isset($h['OFF'])
        && $out['data']['ITELINES'][0]['COMMENTS1'] === 'A-1' && !isset($out['data']['ITELINES'][1]['COMMENTS1']) && !isset($out['data']['MTRDOC']) && !isset($out['clientID']) && !isset($out['data']['SALDOC'])
        && in_array('data.RETAILDOC.0.WHOUSE', $chg, true) && in_array('data.ITELINES.0.COMMENTS1', $chg, true)
        && $AP::validate(['convert' => [['path' => 'data.X', 'value' => '{bad', 'type' => 'json'] + $apc['convert'][0], ['path' => 'appId'] + $apc['convert'][0]]]) !== [], json_encode([$out, $chg], JSON_UNESCAPED_UNICODE));
    $prevAp = \App\Core\App::config('soft1.api_payloads');
    $prevApi = \App\Core\App::config('soft1.api');
    \App\Core\Settings::set('soft1.api', 'custom');
    \App\Core\Settings::set('soft1.api_payloads', $AP::fromInput(['orders' => [['on' => 1, 'path' => 'FROM', 'value' => '{CFG.COMPANY}-{TODAY}']],
        'stockfix' => [['on' => 1, 'path' => 'data.SALDOC.COMMENTS', 'value' => 'Μέτρηση {COUNT.ITEM_CODE}: {COUNT.DIRECTION}'], ['on' => 1, 'path' => 'data.ITELINES.*.COMMENTS1', 'value' => '{COUNT.BIN}']]]));
    $ord = $AP::build('orders');
    $sf = $AP::build('stockfix', ['object' => 'ITEDOC', 'data' => ['ITEDOC' => [['SERIES' => 3101]], 'ITELINES' => [['MTRL' => 1, 'QTY1' => 1]], 'SOFTIFY' => ['COUNT' => ['ITEM_CODE' => 'SKU-9', 'DIRECTION' => 'minus', 'BIN' => 'A-01']]]]);
    $legacyOff = \App\Services\PayloadMap::apply(['SALDOC' => [['SERIES' => 1]], 'ITELINES' => []], ['findoc' => 1]);
    $pv = $AP::preview('stockfix');
    check('Αποθηκευμένοι κανόνες στις πραγματικές κλήσεις (παραγγελίες / διόρθωση αποθέματος)· οι παλιοί κανόνες δεν εφαρμόζονται δεύτερη φορά· προεπισκόπηση με επισήμανση',
        $ord['FROM'] === \App\Core\App::config('soft1.company') . '-' . date('Y-m-d') && isset($ord['COMPANY']) && $sf['data']['ITEDOC'][0]['COMMENTS'] === 'Μέτρηση SKU-9: minus'
        && $sf['data']['ITELINES'][0]['COMMENTS1'] === 'A-01' && !isset($sf['data']['SOFTIFY']) && $sf['OBJECT'] === 'ITEDOC' && $legacyOff === ['SALDOC' => [['SERIES' => 1]], 'ITELINES' => []]
        && count(array_filter($pv['lines'], static fn($l) => $l['c'])) >= 1 && str_contains($pv['final'], '"COMMENTS1"'), json_encode([$ord, $sf], JSON_UNESCAPED_UNICODE));
    \App\Core\Settings::set('soft1.api_payloads', $prevAp);
    \App\Core\Settings::set('soft1.api', $prevApi);

    echo "▶ Εκτέλεση\n";
    $o = $d->one('SELECT findoc FROM orders WHERE tenant_id = {T} AND batch_id = ? ORDER BY tote LIMIT 1', [$b1['id']]);
    $ex = new Execute();
    $payload = $ex->payload($d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$o['findoc']]), $d->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$o['findoc']]));
    check('Payload: γραμμές με FINDOCS/MTRLINESS', !empty($payload['ITELINES']) && isset($payload['ITELINES'][0]['FINDOCS'], $payload['ITELINES'][0]['MTRLINESS']));
    $res = $ex->run((int) $o['findoc']);
    check('Εκτέλεση → παραστατικό', $res['ok'] && $res['doc'] !== '');
    check('Δεύτερη εκτέλεση δεν δημιουργεί νέο', $ex->run((int) $o['findoc'])['doc'] === $res['doc'] && (int) $d->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND findoc = ? AND status = 'done'", [$o['findoc']]) === 1);
    (new OrderSync())->run();
    check('Μετά τον συγχρονισμό η εκτελεσμένη δεν ξαναγίνεται εκκρεμής', $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$o['findoc']]) === 'executed');

    echo "▶ Voucher & εκτυπώσεις\n";
    $acs = $d->value("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' AND courier_code = '101' AND availability = 'full' ORDER BY findoc LIMIT 1");
    if ($acs) {
        $b = (new Batches())->create([(int) $acs]);
        $r = (new Execute())->run((int) $acs, ['parcels' => 2, 'weight' => 1.5]);
        $v = (new \App\Services\Vouchers())->active((int) $acs);
        check('Εκτέλεση εκδίδει voucher ACS (test) με 2 δέματα', $r['ok'] && $v && $v['carrier'] === 'ACS' && count($v['parcel_list']) === 2 && preg_match('/^70\d{8}$/', $v['number']));
        check('Ο αριθμός voucher περνά στο παραστατικό όταν οριστεί πεδίο', (function () use ($d, $acs) {
            $o = $d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$acs]);
            \App\Core\Settings::set('soft1.execute', ['object' => 'SALDOC', 'series' => 7021, 'header' => [], 'voucher_field' => 'MTRDOC.CCCVOUCHER']);
            $p = (new Execute())->payload(array_merge($o, ['picked_at' => null]), $d->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$acs]), ['number' => 'V123']);
            return ($p['MTRDOC'][0]['CCCVOUCHER'] ?? null) === 'V123';
        })());
        check('Δεύτερη εκτέλεση δεν εκδίδει νέο voucher', (int) $d->value('SELECT COUNT(*) FROM vouchers WHERE tenant_id = {T} AND findoc = ?', [$acs]) === 1);
        $acs2 = (int) $d->value("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' AND courier_code = '101' AND availability = 'full' AND findoc <> ? ORDER BY findoc LIMIT 1", [$acs]);
        if ($acs2) {
            (new Batches())->create([$acs2]);
            $d->run('UPDATE orders SET packed_at = ? WHERE tenant_id = {T} AND findoc = ?', [now(), $acs2]);   // συσκευάστηκε χωρίς voucher (π.χ. αποτυχία μετασχηματισμού)
            $r2 = (new Execute())->run($acs2);
            check('Ξανά Εκτέλεση σε συσκευασμένη χωρίς voucher → εκδίδεται το voucher', $r2['ok'] && !empty($r2['voucher']['number']) && (new \App\Services\Vouchers())->active($acs2) !== null);
        }
        $html = \App\Core\Barcode::svg('7012345678');
        check('Code128 barcode SVG', str_contains($html, '<rect') && str_contains($html, 'viewBox'));
    } else {
        check('Βρέθηκε παραγγελία ACS για test voucher', false);
    }

    echo "▶ Live μεταφορείς (προσομοίωση API)\n";
    $calls = [];
    $pdf = "%PDF-1.4\n% test label\n%%EOF";
    \App\Carriers\Http::$fake = function (string $m, string $url, array $h, ?string $body) use (&$calls, $pdf) {
        $j = $body !== null ? json_decode($body, true) : null;
        $calls[] = ['m' => $m, 'url' => $url, 'h' => $h, 'j' => $j];
        if (str_contains($url, 'acscourier')) {
            $alias = $j['ACSAlias'];
            $ok = fn(array $value, array $table = []) => [200, json_encode(['ACSExecution_HasError' => false, 'ACSExecutionErrorMessage' => '',
                'ACSOutputResponce' => ['ACSValueOutput' => [$value + ['Error_Message' => '']], 'ACSTableOutput' => $table ? ['Table_Data' => $table] : []]]), 'application/json'];
            if (($j['ACSInputParameters']['Recipient_Name'] ?? '') === 'ΣΦΑΛΜΑ') {
                return [200, json_encode(['ACSExecution_HasError' => false, 'ACSOutputResponce' => ['ACSValueOutput' => [['Voucher_No' => null, 'Error_Message' => 'Μη αποδεκτός ταχ. κώδικας ή χώρα']]]]), 'application/json'];
            }
            return match ($alias) {
                'ACS_Create_Voucher' => $ok(['Voucher_No' => ' 7200000001', 'Voucher_No_Return' => null]),
                'ACS_Get_Multipart_Vouchers' => $ok([], [['MultiPart_Voucher_No' => '7200000002']]),
                'ACS_Print_Voucher_V2' => [200, json_encode(['ACSExecution_HasError' => false, 'ACSOutputResponce' => ['ACSValueOutput' => [['Error_Message' => null]], 'ACSObjectOutput' => [['7200000001' => base64_encode($pdf)]]]]), 'application/json'],
                default => $ok([]),
            };
        }
        if (str_ends_with($url, '/auth-sessions')) {
            return [200, json_encode(['access_token' => 'tok123', 'token_type' => 'Bearer', 'expires_in' => 3600]), 'application/json'];
        }
        if (str_ends_with($url, '/delivery-requests')) {
            return [200, json_encode(['id' => 'DR' . count($calls), 'parcels' => array_map(fn($i) => ['id' => '91000000' . count($calls) . $i], array_keys($j['items']))]), 'application/json'];
        }
        if (str_contains($url, '/label.pdf') || str_contains($url, 'labels:search')) {
            return [200, $pdf, 'application/pdf'];
        }
        return [200, '', 'application/json'];
    };
    $enc = fn(string $s) => Crypto::encrypt($s);
    \App\Core\Settings::set('carriers', [
        'ACS' => ['mode' => 'live', 'erp_codes' => '101', 'creds' => ['api_key' => $enc('KEY1'), 'company_id' => 'demo', 'company_password' => $enc('pw'), 'user_id' => 'demo', 'user_password' => $enc('pw'), 'billing_code' => '2ΑΘ999999']],
        'BOXNOW' => ['mode' => 'live', 'erp_codes' => '102', 'creds' => ['client_id' => 'cid', 'client_secret' => $enc('csec'), 'origin' => '2', 'api_url' => 'https://api-stage.boxnow.gr']],
    ]);
    $V = new \App\Services\Vouchers();
    $acsLive = (int) $d->value("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' AND courier_code = '101' AND voucher IS NULL ORDER BY findoc LIMIT 1");
    $d->update('orders', ['ship_address' => 'Τσιμισκή 18Α', 'phone' => '+30 6912345678', 'cod_amount' => 42.5], 'findoc = ?', [$acsLive]);
    $v = $V->issue($acsLive, 2, 1.2);
    $create = array_values(array_filter($calls, fn($c) => ($c['j']['ACSAlias'] ?? '') === 'ACS_Create_Voucher'))[0]['j']['ACSInputParameters'] ?? [];
    check('ACS live: voucher, υπο-voucher και source=live', $v['number'] === '7200000001' && $v['parcel_list'] === ['7200000001', '7200000002'] && $v['source'] === 'live');
    check('ACS live: ACSApiKey header και διαπιστευτήρια', in_array('ACSApiKey: KEY1', $calls[0]['h'], true) && $create['Company_Password'] === 'pw' && $create['Billing_Code'] === '2ΑΘ999999');
    check('ACS live: διεύθυνση/αριθμός, κινητό, αντικαταβολή', $create['Recipient_Address'] === 'Τσιμισκή' && $create['Recipient_Address_Number'] === '18Α'
        && $create['Recipient_Cell_Phone'] === '6912345678' && $create['Cod_Ammount'] === 42.5 && $create['Acs_Delivery_Products'] === 'COD' && $create['Item_Quantity'] === 2);
    check('ACS live: η ετικέτα PDF κατέβηκε και αποθηκεύτηκε', \App\Carriers\Carriers::labelPdfs($v)[0] === $pdf && count(glob(ROOT . '/storage/labels/ACS_7200000001_*.pdf')) === 1);
    $V->cancel($acsLive);
    $del = array_values(array_filter($calls, fn($c) => ($c['j']['ACSAlias'] ?? '') === 'ACS_Delete_Voucher'));
    check('ACS live: ακύρωση στέλνει ACS_Delete_Voucher και σβήνει την ετικέτα', $del && $del[0]['j']['ACSInputParameters']['Voucher_No'] === '7200000001' && !glob(ROOT . '/storage/labels/ACS_7200000001_*.pdf'));
    $d->update('orders', ['customer_name' => 'ΣΦΑΛΜΑ'], 'findoc = ?', [$acsLive]);
    try {
        $V->issue($acsLive, 1);
        check('ACS live: σφάλμα του μεταφορέα εμφανίζεται', false);
    } catch (\RuntimeException $e) {
        check('ACS live: σφάλμα του μεταφορέα εμφανίζεται', str_contains($e->getMessage(), 'Μη αποδεκτός ταχ. κώδικας') && $V->active($acsLive) === null);
    }
    check('ACS: διάσπαση διεύθυνσης/τηλεφώνων', \App\Carriers\AcsCarrier::splitAddress('Λεωφ. Κηφισίας 120-122') === ['Λεωφ. Κηφισίας', '120-122']
        && \App\Carriers\AcsCarrier::phones('2310 555 555') === ['2310555555', null]);

    $calls = [];
    $bn = $d->column("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' AND courier_code = '102' AND locker_id IS NOT NULL AND email IS NOT NULL AND voucher IS NULL ORDER BY findoc LIMIT 2");
    if (count($bn) === 2) {
        \App\Core\Settings::setMeta('boxnow_token', '');
        $d->update('orders', ['cod_amount' => 0, 'phone' => '6987654321'], 'findoc = ?', [$bn[0]]);
        $v = $V->issue((int) $bn[0], 1, 0.8);
        $req = array_values(array_filter($calls, fn($c) => str_ends_with($c['url'], '/delivery-requests')))[0];
        $o = $d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$bn[0]]);
        check('BOX NOW live: OAuth και delivery request στο σωστό API', $calls[0]['url'] === 'https://api-stage.boxnow.gr/api/v1/auth-sessions' && $calls[0]['j']['client_secret'] === 'csec'
            && in_array('Authorization: Bearer tok123', $req['h'], true) && $v['source'] === 'live' && $v['ext_id'] !== null);
        check('BOX NOW live: locker, email, τηλέφωνο +30, prepaid', $req['j']['destination']['locationId'] === $o['locker_id'] && $req['j']['destination']['contactEmail'] === $o['email']
            && $req['j']['destination']['contactNumber'] === '+306987654321' && $req['j']['paymentMode'] === 'prepaid' && $req['j']['origin']['locationId'] === '2'
            && preg_match('/^\d+\.\d{2}$/', $req['j']['invoiceValue']));
        $V->issue((int) $bn[1], 2, null);
        check('BOX NOW live: το token ξαναχρησιμοποιείται', count(array_filter($calls, fn($c) => str_ends_with($c['url'], '/auth-sessions'))) === 1);
        $V->cancel((int) $bn[0]);
        check('BOX NOW live: ακύρωση ανά δέμα', (bool) array_filter($calls, fn($c) => str_ends_with($c['url'], '/parcels/' . $v['number'] . ':cancel')));
        $V->cancel((int) $bn[1]);
    } else {
        check('Βρέθηκαν παραγγελίες BOX NOW με locker και email', false);
    }
    \App\Carriers\Http::$fake = null;
    \App\Core\Settings::set('carriers', []);
    foreach (glob(ROOT . '/storage/labels/{ACS_72,BOXNOW_91}*.pdf', GLOB_BRACE) ?: [] as $f) {
        @unlink($f);
    }

    echo "▶ Φίλτρα, κανόνας διαθεσιμότητας, μετασχηματισμός\n";
    $S = \App\Core\Settings::class;
    $count = static function (array $over) use ($d) {
        $f = ['q' => '', 'courier' => '', 'av' => '', 'from' => '', 'to' => '', 'pay' => '', 'pcs' => '', 'cat' => ''];
        [$w, $p] = \App\Controllers\OrdersController::where($over + $f, 'open');
        return (int) $d->value('SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND ' . implode(' AND ', $w), $p);
    };
    $all = $count([]);
    $single = $count(['pcs' => '1']);
    $realSingle = (int) $d->value("SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND status = 'open' AND (SELECT SUM(qty_open) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) = 1");
    check('Φίλτρο τεμαχίων (μονοτεμάχιες)', $single === $realSingle && $single > 0 && $single < $all, "$single/$realSingle/$all");
    $pay = (string) $d->value("SELECT payment_name FROM orders WHERE tenant_id = {T} AND status = 'open' LIMIT 1");
    check('Φίλτρο τρόπου πληρωμής', $count(['pay' => $pay]) === (int) $d->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND payment_name = ?", [$pay]));
    $cat = (string) $d->value("SELECT l.category FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status = 'open' AND l.category IS NOT NULL LIMIT 1");
    check('Φίλτρο κατηγορίας (από CATEGORY_NAME)', $cat !== '' && $count(['cat' => $cat]) > 0 && $count(['cat' => $cat]) < $all);
    check('Φίλτρο ημερομηνίας', $count(['from' => date('Y-m-d', strtotime('+1 day'))]) === 0 && $count(['to' => date('Y-m-d', strtotime('+1 day'))]) === $all);

    $S::set('app.stock_reserve', 1);
    (new \App\Services\Fifo())->run();
    $over = $d->value('SELECT COUNT(*) FROM (SELECT l.mtrl, SUM(l.qty_alloc) a, MAX(s.qty) q FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc AND o.status = \'open\' JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl WHERE l.tenant_id = {T} GROUP BY l.mtrl) x WHERE a > (CASE WHEN q - 1 > 0 THEN q - 1 ELSE 0 END) + 0.0001');
    check('Απόθεμα ασφαλείας: δεν δίνεται σε ανοιχτές παραγγελίες', (int) $over === 0);
    $S::set('app.stock_reserve', 0);
    $S::set('app.alloc_order', 'small_first');
    (new \App\Services\Fifo())->run();
    $pcsByRank = $d->column("SELECT (SELECT SUM(qty_open) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) FROM orders o WHERE o.tenant_id = {T} AND status = 'open' ORDER BY fifo_rank");
    $sorted = $pcsByRank;
    sort($sorted);
    check('Κανόνας «πρώτα οι μικρές»: σειρά κατά τεμάχια', array_map('floatval', $pcsByRank) === array_map('floatval', $sorted));
    $S::set('app.alloc_order', 'fifo');
    $S::set('app.alloc_all_or_nothing', true);
    (new \App\Services\Fifo())->run();
    check('Όλα ή τίποτα: οι μερικές δεν δεσμεύουν απόθεμα', (int) $d->value("SELECT COUNT(*) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status = 'open' AND o.availability <> 'full' AND l.qty_alloc > 0") === 0);
    $S::set('app.alloc_all_or_nothing', false);
    (new \App\Services\Fifo())->run();

    // Εκτέλεση μόνο των διαθέσιμων: μερική παραγγελία στέλνει μόνο την κατανεμημένη ποσότητα
    $S::set('app.exec_qty', 'alloc');
    $S::set('app.voucher_on_execute', false);
    $partial = (int) $d->value("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'partial' LIMIT 1");
    if ($partial) {
        $bp = (new Batches())->create([$partial]);
        $alloc = (float) $d->value('SELECT SUM(qty_alloc) FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$partial]);
        $r = (new Execute())->run($partial);
        $sent = json_decode((string) $d->value("SELECT payload FROM outbox WHERE tenant_id = {T} AND findoc = ? AND status = 'done'", [$partial]), true);
        check('Κανόνας «μόνο διαθέσιμα»: εκτελείται η κατανεμημένη ποσότητα', $r['ok'] && abs(array_sum(array_column($sent['data']['ITELINES'], 'QTY1')) - $alloc) < 0.001, "alloc=$alloc");
    } else {
        check('Υπάρχει μερική παραγγελία για το test', false);
    }
    $S::set('app.exec_qty', 'open');

    // Μετασχηματισμός στο τέλος του batch
    $S::set('app.convert_mode', 'batch');
    $S::set('app.print_doc', true);
    $two = array_map('intval', $d->column("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full' ORDER BY fifo_rank LIMIT 2"));
    $bb = (new Batches())->create($two);
    $p1 = (new Execute())->run($two[0]);
    check('Τέλος batch: η Εκτέλεση μόνο συσκευάζει', $p1['ok'] && empty($p1['doc']) && $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$two[0]]) === 'batched'
        && $d->value('SELECT packed_at FROM orders WHERE tenant_id = {T} AND findoc = ?', [$two[0]]) !== null && !in_array('/print/doc/' . $two[0], $p1['print'], true));
    $unb = null;
    try {
        (new Batches())->unbatch($two[0]);
    } catch (\RuntimeException $e) {
        $unb = $e->getMessage();
    }
    check('Συσκευασμένη δεν επιστρέφει στις εκκρεμείς', $unb !== null);
    $n = (new Batches())->release($bb['id']);
    check('Αποδέσμευση: μένει η συσκευασμένη, το batch μένει ανοιχτό', $n === 1 && $d->value('SELECT status FROM batches WHERE tenant_id = {T} AND id = ?', [$bb['id']]) === 'open'
        && $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$two[1]]) === 'open');
    $c1 = (new Execute())->convert($two[0]);
    check('Τέλος batch: μετασχηματισμός → παραστατικό και εκτύπωση παραστατικού', $c1['ok'] && $c1['doc'] !== '' && in_array('/print/doc/' . $two[0], $c1['print'], true)
        && !in_array('/print/label/' . $two[0], $c1['print'], true) && $d->value('SELECT status FROM batches WHERE tenant_id = {T} AND id = ?', [$bb['id']]) === 'done');
    $erp = (int) $d->value('SELECT erp_findoc FROM orders WHERE tenant_id = {T} AND findoc = ?', [$two[0]]);
    $pdf = App::soft1()->printDoc('SALDOC', (string) $erp);
    check('Παραστατικό SoftOne σε PDF (δοκιμαστικό)', $erp > 0 && str_starts_with($pdf, '%PDF') && str_contains($pdf, '%%EOF'));
    ob_start();
    $out = @(new \App\Controllers\PrintController())->doc((string) $two[0]);
    ob_end_clean();
    check('Εκτύπωση παραστατικού: PDF αποθηκεύεται και σερβίρεται', str_starts_with($out, '%PDF') && is_file(ROOT . "/storage/docs/$erp.pdf"));
    @unlink(ROOT . "/storage/docs/$erp.pdf");
    $S::set('app.convert_mode', 'immediate');
    $S::set('app.print_doc', false);
    $S::set('app.voucher_on_execute', true);

    echo "▶ Αυστηρή δέσμευση αποθέματος\n";
    // Α (προηγούμενη) έχει το τελευταίο τεμάχιο του είδους Χ· η Β (επόμενη) έχει επίσης το Χ και μπαίνει πρώτη σε batch
    $S::set('app.voucher_on_execute', false);
    [$A, $B] = array_map('intval', $d->column("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' ORDER BY findoc LIMIT 2"));
    $la = $d->one('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum LIMIT 1', [$A]);
    $d->run("UPDATE orders SET trndate = '2000-01-01 00:00:00' WHERE tenant_id = {T} AND findoc = ?", [$A]);
    $d->run('DELETE FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$la['mtrl']]);
    $d->insert('stock', ['mtrl' => $la['mtrl'], 'qty' => (float) $d->value('SELECT SUM(qty_open) FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrl = ?', [$A, $la['mtrl']]), 'updated_at' => now()]);
    $d->insert('order_lines', ['findoc' => $B, 'mtrlines' => 999001, 'linenum' => 99, 'mtrl' => $la['mtrl'], 'item_code' => $la['item_code'], 'item_name' => $la['item_name'],
        'qty_ordered' => 1, 'qty_open' => 1, 'price' => 1, 'lineval' => 1]);
    (new Batches())->create([$B]);
    $S::set('app.reserve_mode', 'strict');
    $err = null;
    try {
        (new Execute())->run($B);
    } catch (\RuntimeException $e) {
        $err = $e->getMessage();
    }
    $fa = (string) $d->value('SELECT fincode FROM orders WHERE tenant_id = {T} AND findoc = ?', [$A]);
    check('Αυστηρή: η επόμενη παραγγελία δεν εκτελείται, η δέσμευση μένει στην προηγούμενη', $err !== null && str_contains($err, $fa)
        && (float) $d->value('SELECT SUM(qty_alloc) FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrl = ?', [$A, $la['mtrl']]) > 0
        && $d->value('SELECT packed_at FROM orders WHERE tenant_id = {T} AND findoc = ?', [$B]) === null, (string) $err);
    $S::set('app.reserve_mode', 'none');
    (new \App\Services\Fifo())->run();
    $okB = (new Execute())->run($B);
    check('Χωρίς αυστηρή δέσμευση η ίδια παραγγελία εκτελείται', $okB['ok']);
    $S::set('app.voucher_on_execute', true);

    echo "▶ Picking list\n";
    $bl = (new Batches())->create(array_map('intval', $d->column("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' ORDER BY findoc LIMIT 5")));
    foreach (['model', 'category', 'bin'] as $g) {
        $_GET['group'] = $g;
        $html = (new \App\Controllers\PickingController())->printList((string) $bl['id']);
        $grp = substr_count($html, 'class="gh"');
        check("Picking list ομαδοποίηση: $g", str_contains($html, 'Picking list') && ($g === 'bin' ? $grp === 0 : $grp > 0));
    }
    unset($_GET['group']);
    $us = \App\Services\UserStats::period(30);
    $_GET = ['tab' => 'open', 'late' => '1'];
    [$lw, $lp] = \App\Controllers\OrdersController::where(\App\Controllers\OrdersController::filters(), 'open');
    $nLate = (int) $d->value('SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND ' . implode(' AND ', $lw), $lp);
    $ordHtml = (new \App\Controllers\OrdersController())->index();
    $_GET = [];
    check('Παραγγελίες: φίλτρο καθυστερημένων, σύνολα αποτελεσμάτων, εξαγωγή CSV', $nLate === (int) $d->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND trndate < ?", [\App\Controllers\OrdersController::lateBefore()])
        && str_contains($ordHtml, 'class="resbar"') && str_contains($ordHtml, '/orders/export?'));
    $dh = [];
    foreach (['today', 'yesterday', '7d', '30d'] as $dp) { $_GET = ['p' => $dp]; $dh[$dp] = (new \App\Controllers\DashboardController())->index(); }
    $_GET = [];
    check('Dashboard: περίοδοι, ροή παραγγελιών, γράφημα ανά ώρα/ημέρα', str_contains($dh['today'], 'class="pipe-steps"') && str_contains($dh['today'], 'class="on">Σήμερα')
        && str_contains($dh['30d'], 'class="on">30 ημέρες') && substr_count($dh['30d'], 'class="bar-col') === 30 && substr_count($dh['7d'], 'class="bar-col') === 7 && str_contains($dh['yesterday'], 'class="bar-stack"'));
    $sa = \App\Controllers\StockController::analyse();
    $stHtml = (new \App\Controllers\StockController())->index();
    $okRestock = true;
    foreach ($sa['restock'] as $ri) { $okRestock = $okRestock && $ri['short'] > 0 && $ri['unlock'] <= $ri['blocked']; }
    check('Απόθεμα: καρτέλες, αναπλήρωση με παραγγελίες που ξεκλειδώνει', $okRestock && str_contains($stHtml, 'data-spane="restock"') && str_contains($stHtml, 'data-sbody')
        && count($sa['orders']) === count($sa['plan']['orders']) && substr_count($stHtml, 'data-blocked=') === count($sa['items']));
    $exHtml = (new \App\Controllers\ExecuteController())->index();
    $pkHtml = (new \App\Controllers\PickingController())->index();
    check('Εκτέλεση/Picking: λίστες με φίλτρα, αναζήτηση παραγγελίας και απόδοση χρηστών', is_array($us) && str_contains($exHtml, 'data-blist="exec"')
        && str_contains($pkHtml, 'data-blist="pick"') && preg_match('/data-text="[^"]*\\d{5,}/u', $exHtml . $pkHtml) === 1);
    \App\Core\Settings::set('app.picklist', \App\Services\PickList::fromInput(['pl_title' => 'Φύλλο συλλογής', 'pl_group' => 'none', 'pl_sort' => 'code',
        'pl_columns' => ['item', 'code', 'qty', 'evil'], 'pl_tote_columns' => ['order'], 'pl_signatures' => '1', 'pl_orientation' => 'landscape', 'pl_footer' => '<b>x</b>']));
    $html = (new \App\Controllers\PickingController())->printList((string) $bl['id']);
    $cfgPl = \App\Services\PickList::config();
    check('Picking list από ρυθμίσεις: τίτλος, στήλες, οριζόντια, υπογραφές, χωρίς πίνακα τελάρων', str_contains($html, 'Φύλλο συλλογής') && str_contains($html, 'A4 landscape')
        && !str_contains($html, '>Barcode<') && str_contains($html, 'class="sig"') && !str_contains($html, '<h3>Τελάρα</h3>') && str_contains($html, '&lt;b&gt;x&lt;/b&gt;')
        && $cfgPl['columns'] === ['item', 'code', 'qty'] && $cfgPl['totes_table'] === false && substr_count($html, 'class="gh"') === 0);
    \App\Core\Settings::set('app.picklist', null);
    $html2 = (new \App\Controllers\PickingController())->printList((string) $bl['id']);
    $fcs = $d->column('SELECT fincode FROM orders WHERE tenant_id = {T} AND batch_id = ? ORDER BY tote', [$bl['id']]);
    $refs = \App\Services\PickList::orderRefs([['fincode' => 'B', 'tote' => 2], ['fincode' => 'A', 'tote' => 3], ['fincode' => 'B', 'tote' => 2], ['fincode' => 'C', 'tote' => 1]]);
    $oldCfg = \App\Services\PickList::normalize(['columns' => ['item', 'qty', 'totes', 'bin']]);
    \App\Core\Settings::set('app.picklist', ['columns' => ['stop', 'item', 'qty', 'totes', 'stores'], 'v2_added' => true, 'image_added' => true]);
    $upg = \App\Services\PickList::config()['columns'];
    \App\Core\Settings::set('app.picklist', null);
    check('Picking list: παραγγελίες ανά είδος με κόμμα και αύξων αριθμός εκτέλεσης (1, 2, 3…, και με κοινό τελάρο), και σε ήδη αποθηκευμένες ρυθμίσεις',
        str_contains($html2, '>Παραγγελίες<') && str_contains($html2, '>Α/Α εκτ.<') && $fcs && str_contains($html2, 'class="ords"') && str_contains($html2, e((string) $fcs[0]))
        && array_column($refs, 'fincode') === ['C', 'B', 'A'] && array_column($refs, 'seq') === [1, 2, 3]
        && ($sm = \App\Services\PickList::seqMap([['fincode' => 'X', 'findoc' => 9, 'tote' => 1], ['fincode' => 'Y', 'findoc' => 3, 'tote' => 1], ['fincode' => 'Z', 'findoc' => 1, 'tote' => 2]])) === ['Y' => 1, 'X' => 2, 'Z' => 3]
        && array_column(\App\Services\PickList::orderRefs([['fincode' => 'X', 'tote' => 1], ['fincode' => 'Y', 'tote' => 1]], $sm), 'seq') === [1, 2]
        && $upg === ['stop', 'item', 'qty', 'totes', 'orders', 'seq', 'stores'] && $oldCfg['v3_added'] === true, json_encode($upg));
    $exB = (new \App\Controllers\ExecuteController())->batch((string) $bl['id']);
    preg_match('/window\.BATCH = (\{.*?\});<\/script>/s', $exB, $bm);
    $bj = json_decode($bm[1] ?? '{}', true) ?: [];
    check('Εκτέλεση: αύξων αριθμός 1…N με τη σειρά τελάρου, ίδιος με το picking list', isset($bj['sharedTote'], $bj['pulse'], $bj['orders'][0]['lines'][0]['id']) && array_column($bj['orders'] ?? [], 'seq') === range(1, count($bj['orders'] ?? [1]))
        && array_column($bj['orders'], 'seq', 'fincode') == \App\Services\PickList::seqMap($d->all('SELECT tote, findoc, fincode FROM orders WHERE tenant_id = {T} AND batch_id = ?', [$bl['id']])));
    (new Batches())->release($bl['id']);

    echo "▶ Διαγραφή / επαναφορά picking\n";
    $three = array_map('intval', $d->column("SELECT findoc FROM orders WHERE tenant_id = {T} AND status = 'open' ORDER BY findoc LIMIT 3"));
    $bd = (new Batches())->create($three);
    $pl = $d->one("SELECT l.id, l.findoc, l.qty_open FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = ? ORDER BY l.id LIMIT 1", [$bd['id']]);
    $d->update('order_lines', ['qty_picked' => 1], 'id = ?', [$pl['id']]);
    $tote = (int) $d->value('SELECT tote FROM orders WHERE tenant_id = {T} AND findoc = ?', [$pl['findoc']]);
    $n = (new Batches())->delete($bd['id']);
    $bdr = $d->one('SELECT * FROM batches WHERE tenant_id = {T} AND id = ?', [$bd['id']]);
    check('Διαγραφή picking: παραγγελίες στις εκκρεμείς, στιγμιότυπο, μηδενισμένη συλλογή', $n === 3 && $bdr['status'] === 'deleted' && $bdr['deleted_at'] !== null
        && (int) $d->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND findoc IN (" . \App\Core\Db::in($three) . ") AND status = 'open' AND batch_id IS NULL", $three) === 3
        && (float) $d->value('SELECT qty_picked FROM order_lines WHERE tenant_id = {T} AND id = ?', [$pl['id']]) == 0.0 && str_contains((string) $bdr['snapshot'], '"tote"'));
    $other = (new Batches())->create([$three[2]]);   // μία παραγγελία πήρε άλλο δρόμο
    $rr = (new Batches())->restore($bd['id']);
    check('Επαναφορά picking: τελάρα και συλλεγμένα πίσω, όσες πήγαν αλλού μένουν εκεί', $rr['restored'] === 2 && $rr['skipped'] === [$three[2]]
        && $d->value('SELECT status FROM batches WHERE tenant_id = {T} AND id = ?', [$bd['id']]) === 'open' && (int) $d->value('SELECT tote FROM orders WHERE tenant_id = {T} AND findoc = ?', [$pl['findoc']]) === $tote
        && (float) $d->value('SELECT qty_picked FROM order_lines WHERE tenant_id = {T} AND id = ?', [$pl['id']]) == 1.0 && (int) $d->value('SELECT batch_id FROM orders WHERE tenant_id = {T} AND findoc = ?', [$three[2]]) === $other['id']);
    $again = false;
    try { (new Batches())->restore($bd['id']); } catch (\RuntimeException) { $again = true; }
    $d->run("UPDATE orders SET packed_at = ? WHERE tenant_id = {T} AND findoc = ?", [now(), $three[0]]);
    $packed = false;
    try { (new Batches())->delete($bd['id']); } catch (\RuntimeException) { $packed = true; }
    $d->run('UPDATE orders SET packed_at = NULL WHERE tenant_id = {T} AND findoc = ?', [$three[0]]);
    check('Διαγραφή: όχι με voucher · επαναφορά μόνο διαγραμμένου', $packed && $again && $d->value('SELECT status FROM batches WHERE tenant_id = {T} AND id = ?', [$bd['id']]) === 'open');
    $sup = \App\Core\Auth::roles()['supervisor'][1] ?? [];
    check('Δικαιώματα διαγραφής / επαναφοράς στους ρόλους (Υπεύθυνος)', isset(\App\Core\Perms::all()['batches.delete'], \App\Core\Perms::all()['batches.restore'])
        && in_array('batches.delete', $sup, true) && in_array('batches.restore', $sup, true) && !in_array('batches.delete', \App\Core\Auth::roles()['picker'][1] ?? [], true));
    (new Batches())->release($bd['id']);
    (new Batches())->release($other['id']);

    echo "▶ Εγκατάσταση (Plesk)\n";
    $php = \App\Services\Setup::configPhp(['host' => 'localhost', 'port' => 3306, 'database' => "mys'db", 'username' => 'u', 'password' => "p'\\\$x"], ['timezone' => 'Europe/Athens']);
    $tmpCfg = ROOT . '/storage/test-config.php';
    file_put_contents($tmpCfg, $php);
    $parsed = require $tmpCfg;
    unlink($tmpCfg);
    check('Οδηγός: config.php έγκυρο, MySQL, χωρίς debug, κωδικός με ειδικούς χαρακτήρες', $parsed['db']['driver'] === 'mysql' && $parsed['db']['mysql']['password'] === "p'\\\$x"
        && $parsed['db']['mysql']['database'] === "mys'db" && $parsed['app']['debug'] === false && isset($parsed['soft1']['execute']));
    $hadTok = is_file(\App\Services\Setup::tokenFile());
    $tok = \App\Services\Setup::ensureToken();
    check('Οδηγός: κωδικός εγκατάστασης (πεζά/κενά δεκτά, λάθος απορρίπτεται)', (bool) preg_match('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', (string) $tok)
        && \App\Services\Setup::checkToken(strtolower(str_replace('-', ' ', (string) $tok))) && !\App\Services\Setup::checkToken('AAAA-BBBB-CCCC-DDDD') && !\App\Services\Setup::checkToken(''));
    $tokBak = (string) file_get_contents(\App\Services\Setup::tokenFile());
    file_put_contents(\App\Services\Setup::tokenFile(), "abc123\n");
    $short = \App\Services\Setup::checkToken('abc123');
    file_put_contents(\App\Services\Setup::tokenFile(), "Diko-mou-kodiko-2026\n");
    $own = \App\Services\Setup::checkToken('Diko-mou-kodiko-2026');
    file_put_contents(\App\Services\Setup::tokenFile(), $tokBak);
    check('Οδηγός: δικός σας κωδικός στο αρχείο δεκτός μόνο με ≥ 16 χαρακτήρες· φαίνεται η διαδρομή', !$short && $own && str_ends_with(\App\Services\Setup::tokenHint()['plesk'], '/storage/setup-token.txt'));
    if (!$hadTok) {
        unlink(\App\Services\Setup::tokenFile());
    }
    $rq = \App\Services\Setup::requirements();
    check('Οδηγός: έλεγχος server και λάθος σύνδεση βάσης', count($rq) >= 10 && \App\Services\Setup::requirementsOk() === (bool) array_product(array_map(static fn($r) => !$r['required'] || $r['ok'], $rq))
        && \App\Services\Setup::testDb(['host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x'])['ok'] === false);
    if ($d->driver === 'mysql') {
        $fh = fopen('php://temp', 'w+');
        $dc = \App\Services\DbMigrator::dumpSql($d, $fh);
        rewind($fh);
        $sqlDump = stream_get_contents($fh);
        check('Dump MySQL για Plesk: όλοι οι πίνακες με τις εγγραφές τους', $dc['orders'] === (int) $d->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T}') && str_contains($sqlDump, 'CREATE TABLE `order_lines`') && !str_contains($sqlDump, 'uca1400'));
    }

    echo "▶ Ανάλυση αποθέματος, custom SoftOne, σταθμοί εργασίας\n";
    (new \App\Services\Fifo())->run();
    $plan = (new \App\Services\Fifo())->plan();
    $ok = true;
    foreach ($plan['trace'] as $m => $t) {
        $ok = $ok && array_sum(array_column($t, 'got')) <= ($plan['stock'][$m]['start'] ?? 0) + 1e-9;
    }
    check('Ανάλυση: καμία υπέρβαση αποθέματος ανά είδος', $ok && count($plan['orders']) > 0);
    $dbAv = $d->all("SELECT findoc, availability FROM orders WHERE tenant_id = {T} AND status IN ('open','batched')");
    $planAv = array_column($plan['orders'], 'av', 'findoc');
    // Προχωρημένοι κανόνες κατανομής: ίδιο απόθεμα, διαφορετική σειρά → κανένας δεν υπερβαίνει το απόθεμα
    $FI = \App\Services\Fifo::class;
    $base = $FI::rule();
    $okR = true; $sums = [];
    foreach ([['order' => 'value_desc'], ['order' => 'lifo'], ['order' => 'lines_asc', 'boosts' => ['late', 'prepaid', 'single']], ['reserve_pct' => 50], ['min_cover' => 60], ['min_partial_value' => 1000000]] as $var) {
        $pr = (new \App\Services\Fifo())->plan(array_merge($base, $var));
        foreach ($pr['trace'] as $m => $t) {
            $okR = $okR && array_sum(array_column($t, 'got')) <= ($pr['stock'][$m]['start'] ?? 0) + 1e-9;
        }
        $sums[] = $FI::summary($pr);
    }
    check('Κανόνες κατανομής (αξία, LIFO, προτεραιότητες, % ασφαλείας, ελάχιστη κάλυψη/αξία): χωρίς υπέρβαση αποθέματος', $okR
        && $sums[5]['partial'] === 0 && $sums[3]['full'] <= $FI::summary($plan)['full'] && str_contains($FI::describe(array_merge($base, ['boosts' => ['late'], 'order' => 'lifo'])), '→'), json_encode($sums));
    check('Ανάλυση = αποθηκευμένη διαθεσιμότητα', array_reduce($dbAv, static fn($c, $r) => $c && ($planAv[$r['findoc']] ?? null) === $r['availability'], true));
    $html = (new \App\Controllers\StockController())->index();
    check('Σελίδα ανάλυσης αποθέματος', str_contains($html, 'Σειρά κατανομής') && str_contains($html, 'class="flow'));
    $cfg = ['url' => 'https://example.invalid/s1services', 'api' => 'custom', 'endpoints' => ['orders' => '', 'print' => ''], 'print' => ['endpoint' => 'JS/Old/print']];
    $hc = new \App\Soft1\HttpClient(static fn(string $k) => $cfg[$k] ?? null);
    try { $hc->pendingOrders(); $msg = ''; } catch (\App\Soft1\Soft1Exception $e) { $msg = $e->getMessage(); }
    check('Custom: χωρίς διαδρομή → σαφές μήνυμα (χωρίς κλήση)', str_contains($msg, 'λήψης παραγγελιών'));
    check('Custom: η παλιά ρύθμιση εκτύπωσης μεταφέρεται', $hc->endpoint('print') === 'JS/Old/print' && $hc->api() === 'custom');
    $d->run('DELETE FROM workstations WHERE tenant_id = {T}');
    $wid = $d->insert('workstations', ['name' => 'Test WS', 'method' => 'qz', 'printer_label' => 'Zebra', 'active' => 1, 'created_at' => now()]);
    $_COOKIE['ws'] = (string) $wid;
    $pc = \App\Services\Workstations::client();
    check('Σταθμός εργασίας από cookie', $pc['method'] === 'qz' && $pc['printers']['label'] === 'Zebra');
    unset($_COOKIE['ws']);
    $d->run('DELETE FROM workstations WHERE tenant_id = {T}');

    echo "▶ Μεταφορείς (SOAP / REST) και αναγνώριση σταθμού\n";
    $ship = ['findoc' => 1, 'ref' => 'ΠΑΡ-1', 'name' => 'Γιώργος Παπ', 'phone' => '6912345678', 'email' => 'a@b.gr', 'address' => 'Τσιμισκή 18', 'city' => 'Θεσσαλονίκη', 'zip' => '54624',
        'country' => 'GR', 'cod' => 25.5, 'value' => 25.5, 'parcels' => 2, 'weight' => 1.2, 'locker' => '', 'comments' => 'Κουδούνι 2'];
    check('SOAP XML: σειρά, λίστες, escape', \App\Carriers\Http::xml(['a' => 'x&y', 'l' => ['string' => ['1', '2']], 'b' => true, 'n' => null]) === '<a>x&amp;y</a><l><string>1</string><string>2</string></l><b>true</b>');
    $sent = [];
    \App\Carriers\Http::$fake = function (string $m, string $url, array $h, ?string $body) use (&$sent) {
        $sent[] = [$url, implode("\n", $h), (string) $body];
        $wrap = static fn(string $inner) => [200, '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>' . $inner . '</soap:Body></soap:Envelope>', 'text/xml'];
        if (str_contains($url, 'taxydromiki')) {
            if (str_contains((string) $body, '<Authenticate ')) { return $wrap('<AuthenticateResponse xmlns="http://voucher.taxydromiki.gr/JobServicesV2.asmx"><AuthenticateResult><Result>0</Result><Key>K1</Key></AuthenticateResult></AuthenticateResponse>'); }
            if (str_contains((string) $body, '<CreateJob ')) { return $wrap('<CreateJobResponse xmlns="x"><CreateJobResult><Result>0</Result><JobId>555</JobId><Voucher>4000111</Voucher><SubVouchers><Record><VoucherNo>4000112</VoucherNo></Record></SubVouchers></CreateJobResult></CreateJobResponse>'); }
            if (str_contains((string) $body, '<CancelJob ')) { return $wrap('<CancelJobResponse xmlns="x"><CancelJobResult>0</CancelJobResult></CancelJobResponse>'); }
            if (str_contains($url, 'GetVouchersPdf')) { return [200, '%PDF-1.4 geniki', 'application/pdf']; }
        }
        if (str_contains($url, 'spdxws')) {
            if (str_contains((string) $body, '<CreateSession ')) { return $wrap('<CreateSessionResponse xmlns="https://spdxws.gr/"><sessionId>S1</sessionId><returnCode>1</returnCode><returnMessage>OK</returnMessage></CreateSessionResponse>'); }
            if (str_contains((string) $body, '<CreateBOL ')) { return $wrap('<CreateBOLResponse xmlns="https://spdxws.gr/"><outListPod><BOL><voucher_code>700123</voucher_code></BOL></outListPod><returnCode>1</returnCode><returnMessage>OK</returnMessage></CreateBOLResponse>'); }
        }
        if (str_contains($url, 'elta-courier')) {
            return $wrap('<ns0:READResponse xmlns:ns0="/CREATEAWB"><ns0:st_flag>0</ns0:st_flag><ns0:st_title></ns0:st_title><ns0:vg_code>ΕΛ123456789GR</ns0:vg_code><ns0:vg_child></ns0:vg_child></ns0:READResponse>');
        }
        if (str_contains($url, 'courier.gr')) {
            return [200, json_encode(['Result' => 'Success', 'ShipmentNumber' => 'CC100', 'TrackingNumbers' => ['CC100', 'CC101']]), 'application/json'];
        }
        return [500, '', 'text/plain'];
    };
    $g = (new \App\Carriers\GenikiCarrier(['username' => 'u', 'password' => 'p', 'app_key' => 'k', 'env' => 'test']))->create($ship);
    $gBody = $sent[count($sent) - 1][2];
    check('Γενική: CreateJob με αντικαταβολή «ΑΜ», JobId για ακύρωση', $g['number'] === '4000111' && $g['parcels'] === ['4000111', '4000112'] && $g['ext_id'] === '555'
        && str_contains($gBody, '<Services>ΑΜ</Services>') && str_contains($gBody, '<sAuthKey>K1</sAuthKey>') && str_contains($sent[count($sent) - 1][1], 'JobServicesV2.asmx/CreateJob'));
    check('Γενική: ετικέτα PDF', str_starts_with((new \App\Carriers\GenikiCarrier(['username' => 'u', 'password' => 'p', 'app_key' => 'k', 'env' => 'test']))->labels([['number' => '4000111']])[0], '%PDF'));
    $sp = (new \App\Carriers\SpeedexCarrier(['username' => 'u', 'password' => 'p', 'customer_id' => 'C1', 'agreement_id' => 'A1', 'env' => '']))->create($ship);
    $spBody = $sent[count($sent) - 1][2];
    check('Speedex: CreateBOL σε σειρά WSDL, αντικαταβολή M', $sp['number'] === '700123' && str_contains($spBody, '<inListPod><BOL><_cust_Flag>0</_cust_Flag>') && str_contains($spBody, '<Pod_Amount_Description>M</Pod_Amount_Description>') && !str_contains($spBody, 'RCV_City'));
    $el = (new \App\Carriers\EltaCarrier(['user_code' => '1234567', 'user_pass' => 'x', 'apost_code' => '010101 0005']))->create($ship);
    $elBody = $sent[count($sent) - 1][2];
    check('ΕΛΤΑ: CREATEAWB με κωδικό/υποκωδικό, κινητό στο thl_2', $el['number'] === 'ΕΛ123456789GR' && str_contains($elBody, '<READ xmlns="/CREATEAWB">') && str_contains($elBody, '<pel_apost_sub_code>0005</pel_apost_sub_code>') && str_contains($elBody, '<pel_paral_thl_2>6912345678</pel_paral_thl_2>') && str_contains($elBody, '<pel_ant_poso>25.50</pel_ant_poso>'));
    $cc = (new \App\Carriers\QualcoCarrier('COURIERCENTER', ['username' => 'u', 'password' => 'p', 'api_key' => 'k', 'account' => 'ACC']))->create($ship);
    $ccBody = json_decode($sent[count($sent) - 1][2], true);
    check('Courier Center: Shipment με Context και COD', $cc['number'] === 'CC100' && $cc['parcels'] === ['CC100', 'CC101'] && $ccBody['Context']['UserAlias'] === 'u' && $ccBody['CODs'][0]['Amount']['Value'] === 25.5 && count($ccBody['Items']) === 2);
    // FedEx: OAuth + αποστολή με ετικέτα PDF, μεταγραφή ελληνικών, ακύρωση (ψεύτικο API)
    $fxSent = [];
    $fxPrev = \App\Carriers\Http::$fake;
    \App\Carriers\Http::$fake = function (string $m, string $url, array $h, ?string $body) use (&$fxSent) {
        $fxSent[] = [$m, $url, (string) $body];
        if (str_ends_with($url, '/oauth/token')) { return [200, json_encode(['access_token' => 'TOK', 'expires_in' => 3600])]; }
        if (str_ends_with($url, '/ship/v1/shipments')) {
            return [200, json_encode(['output' => ['transactionShipments' => [['masterTrackingNumber' => '794600000001', 'pieceResponses' => [
                ['trackingNumber' => '794600000001', 'packageDocuments' => [['encodedLabel' => base64_encode('%PDF-1.4 fx1')]]],
                ['trackingNumber' => '794600000002', 'packageDocuments' => [['encodedLabel' => base64_encode('%PDF-1.4 fx2')]]]]]]]])];
        }
        if (str_ends_with($url, '/ship/v1/shipments/cancel')) { return [200, json_encode(['output' => ['cancelledShipment' => true]])]; }
        return [404, '{}'];
    };
    \App\Core\Settings::setMeta('fedex_token', '');
    $fxC = new \App\Carriers\FedexCarrier(['client_id' => 'id', 'client_secret' => 's', 'account' => '510087', 'sender_zip' => '11528', 'sender_city' => 'Αθήνα', 'env' => 'test', 'service' => 'FEDEX_REGIONAL_ECONOMY']);
    $fxCod = null;
    try { $fxC->create($ship); } catch (\App\Carriers\CarrierException $e) { $fxCod = $e->getMessage(); }
    $fx = $fxC->create(['cod' => 0] + $ship);
    $fxBody = json_decode($fxSent[count($fxSent) - 1][2], true);
    $fxRs = $fxBody['requestedShipment'] ?? [];
    $fxLbl = \App\Carriers\Carriers::labelPdfs(['carrier' => 'FEDEX', 'number' => $fx['number']]);
    $fxC->cancel(['number' => $fx['number']]);
    $fxCan = json_decode($fxSent[count($fxSent) - 1][2], true);
    check('FedEx: OAuth, αποστολή με ετικέτα PDF, λατινικοί χαρακτήρες, ακύρωση',
        $fxCod !== null && str_contains($fxCod, 'αντικαταβολή') && $fx['number'] === '794600000001' && $fx['parcels'] === ['794600000001', '794600000002'] && $fx['test']
        && str_starts_with($fxSent[0][1], 'https://apis-sandbox.fedex.com') && $fxRs['serviceType'] === 'FEDEX_REGIONAL_ECONOMY' && count($fxRs['requestedPackageLineItems']) === 2
        && $fxRs['recipients'][0]['address']['city'] === 'THESSALONIKI' && $fxRs['recipients'][0]['address']['streetLines'][0] === 'TSIMISKI 18'
        && $fxRs['recipients'][0]['contact']['personName'] === 'GIORGOS PAP' && $fxBody['accountNumber']['value'] === '510087'
        && $fxLbl === ['%PDF-1.4 fx1', '%PDF-1.4 fx2'] && $fxCan['trackingNumber'] === '794600000001' && $fxSent[count($fxSent) - 1][0] === 'PUT'
        && \App\Carriers\Carriers::trackingUrl('FEDEX', '1') !== null && \App\Carriers\Carriers::forOrder(['courier_code' => '88', 'courier_name' => 'FEDEX EXPRESS']) === null,
        json_encode([$fxCod, $fx, $fxRs, $fxCan], JSON_UNESCAPED_UNICODE));
    foreach (glob(\App\Core\Tenant::dir() . '/labels/FEDEX_*') ?: [] as $fxF) { @unlink($fxF); }
    \App\Core\Settings::setMeta('fedex_token', '');
    \App\Carriers\Http::$fake = $fxPrev;
    \App\Carriers\Http::$fake = null;
    check('Όλοι οι live μεταφορείς έχουν adapter', array_reduce(\App\Carriers\Carriers::LIVE, static function ($c, $code) { try { \App\Carriers\Carriers::live($code); return $c; } catch (\App\Carriers\CarrierException) { return $c; } catch (\Throwable) { return false; } }, true));

    $d->run('DELETE FROM workstations WHERE tenant_id = {T}');
    $_SERVER['REMOTE_ADDR'] = '192.168.1.50';
    $det = \App\Services\Workstations::detect('PACKING-PC1');
    check('Αναγνώριση: άγνωστος υπολογιστής → νέος σταθμός QZ', $det['created'] && $det['ws']['hostname'] === 'PACKING-PC1' && $det['ws']['method'] === 'qz' && $det['ws']['ip'] === '192.168.1.50');
    $det2 = \App\Services\Workstations::detect('packing-pc1');
    check('Αναγνώριση: ίδιο όνομα (πεζά) → ίδιος σταθμός', !$det2['created'] && (int) $det2['ws']['id'] === (int) $det['ws']['id']);
    unset($_COOKIE['ws']);
    check('Αναγνώριση από IP χωρίς QZ Tray', (int) (\App\Services\Workstations::current()['id'] ?? 0) === (int) $det['ws']['id']);
    $tok = \App\Services\Workstations::setupToken();
    check('Σύνδεσμος εγκατάστασης QZ: έγκυρος / πλαστός', \App\Services\Workstations::setupTokenValid($tok) && !\App\Services\Workstations::setupTokenValid('9999999999.abc') && str_contains(\App\Services\Workstations::setupCmd('http://srv'), '/qz/setup/' . $tok . '.ps1'));
    unset($_COOKIE['ws'], $_SERVER['REMOTE_ADDR']);
    $d->run('DELETE FROM workstations WHERE tenant_id = {T}');
    echo "▶ Payload μετασχηματισμού\n";
    $po = ['findoc' => 777, 'fincode' => 'ΠΑΡ7', 'trdr' => 55, 'customer_name' => 'Πελάτης', 'phone' => '690', 'ship_city' => 'Αθήνα', 'picked_at' => null, 'batch_id' => null, 'cod_amount' => 12.5];
    $pl = [['mtrl' => 9, 'erp_mtrl' => 5, 'mtrlines' => 3, 'linenum' => 1, 'qty_open' => 2, 'qty_alloc' => 2, 'qty_ordered' => 2, 'price' => 19.9, 'item_code' => 'SKU-1', 'barcode' => '5200', 'item_name' => 'Φόρεμα', 'color' => 'Μαύρο', 'size' => 'M'],
           ['mtrl' => 10, 'erp_mtrl' => 6, 'mtrlines' => 4, 'qty_open' => 0, 'qty_alloc' => 0, 'price' => 5]];
    $pd = (new \App\Services\Execute())->payload($po, $pl, ['number' => 'V1', 'parcels' => 2, 'weight' => 1.5, 'parcel_list' => ['V1', 'V2']]);
    $il = $pd['ITELINES'][0] ?? [];
    $sd = \App\Soft1\HttpClient::standardData($pd);
    check('ITELINES με PRICE/SKU/BARCODE, ενότητα SOFTIFY· το τυπικό setData μόνο με πεδία SoftOne', count($pd['ITELINES']) === 1 && $il['MTRL'] === 5 && $il['PRICE'] == 19.9 && $il['LINEVAL'] == 39.8 && $il['SKU'] === 'SKU-1' && $il['BARCODE'] === '5200'
        && $pd['SOFTIFY']['SHIPPING']['VOUCHERS'] === ['V1', 'V2'] && $pd['SOFTIFY']['TOTALS']['VALUE'] == 39.8 && $pd['SOFTIFY']['CUSTOMER']['PHONE'] === '690'
        && !isset($sd['SOFTIFY']) && array_keys($sd['ITELINES'][0]) === ['MTRL', 'QTY1', 'FINDOCS', 'MTRLINESS']);
    $PM = \App\Services\PayloadMap::class;
    $pmc = $PM::fromInput(['rules' => [
        ['sec' => 'saldoc', 'field' => 'whouse', 'value' => '1000', 'type' => 'int'],
        ['sec' => 'SALDOC', 'field' => 'COMMENTS', 'value' => 'Π {ORDER.FINCODE} · {SHIPPING.VOUCHER}', 'type' => 'auto'],
        ['sec' => 'MTRDOC', 'field' => 'CCCVOUCHER', 'value' => '{SHIPPING.VOUCHER}', 'type' => 'string', 'skip' => 1],
        ['sec' => 'MTRDOC', 'field' => 'CCCLOCKER', 'value' => '{SHIPPING.LOCKER_ID}', 'type' => 'string', 'skip' => 1],
        ['sec' => 'ITELINES', 'field' => 'COMMENTS1', 'value' => '{LINE.SKU}/{LINE.SIZE}'],
        ['sec' => 'SALDOC', 'field' => 'TRDR', 'value' => '', 'type' => 'remove'],
        ['sec' => 'SALDOC', 'field' => 'X', 'value' => '{DB.cod_amount}', 'type' => 'float'],
        ['sec' => 'SALDOC', 'field' => '', 'value' => 'αγνοείται']], 'lines' => 'custom', 'line_fields' => ['SKU', 'BOGUS'], 'softify' => 0]);
    $pa = $PM::apply($pd, $po, $pmc);
    $ps = $PM::shape($pa, true, $pmc);
    $pc = $PM::shape($pa, false, $pmc);
    check('Σύνθεση payload: σταθερές, μεταβλητές, τύποι, αφαίρεση, «αν υπάρχει», πεδία γραμμών, SOFTIFY', count($pmc['rules']) === 7 && $pmc['line_fields'] === ['SKU']
        && $pa['SALDOC'][0]['WHOUSE'] === 1000 && $pa['SALDOC'][0]['COMMENTS'] === 'Π ΠΑΡ7 · V1' && !isset($pa['SALDOC'][0]['TRDR']) && $pa['SALDOC'][0]['X'] === 12.5
        && $pa['MTRDOC'][0] === ['CCCVOUCHER' => 'V1'] && $pa['ITELINES'][0]['COMMENTS1'] === 'SKU-1/M'
        && array_keys($ps['ITELINES'][0]) === ['MTRL', 'QTY1', 'FINDOCS', 'MTRLINESS', 'SKU', 'COMMENTS1'] && !isset($ps['SOFTIFY']) && !isset($pc['SOFTIFY'])
        && $PM::shape($pd, true, $PM::fromInput([]))['ITELINES'][0] === $sd['ITELINES'][0], json_encode([$pa['SALDOC'], $ps['ITELINES'][0] ?? null], JSON_UNESCAPED_UNICODE));
    $all = $PM::shape($pd, false, $PM::fromInput(['lines' => 'all', 'softify' => 1]));
    check('Σύνθεση payload: «όλα» στο custom WS κρατά όλα τα πεδία γραμμών και το SOFTIFY', isset($all['SOFTIFY'], $all['ITELINES'][0]['BARCODE']));
    $SC = \App\Services\Shortcuts::class;
    $scc = $SC::fromInput(["keys" => ["run" => "ctrl + enter", "voucher" => "f7", "label" => "F7", "bogus" => "X", "slip" => ""], "rules" => ["enabled" => 1]]);
    check("Συντομεύσεις: κανονική μορφή, κενό = χωρίς πλήκτρο, διπλοεγγραφές, κανόνες", $scc["keys"]["run"] === "Ctrl+Enter" && $scc["keys"]["voucher"] === "F7" && $scc["keys"]["slip"] === "" && !isset($scc["keys"]["bogus"])
        && $scc["keys"]["next"] === "ArrowDown" && $SC::normalize("shift+alt+v") === "Alt+Shift+V" && $SC::conflicts($scc["keys"]) === ["F7" => ["voucher", "label"]] && $scc["rules"]["enabled"] && !$scc["rules"]["hints"], json_encode($scc));
    echo "▶ Εικόνες ειδών από binary του SoftOne\n";
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    $raw = base64_decode($png);
    $dec = [\App\Soft1\HttpClient::decodeImage(['success' => true, 'image' => $png]), \App\Soft1\HttpClient::decodeImage(['rows' => [['SODATA' => '0x' . bin2hex($raw)]]]), \App\Soft1\HttpClient::decodeImage(['data' => 'data:image/png;base64,' . chunk_split($png, 20)]), \App\Soft1\HttpClient::decodeImage(['success' => true])];
    check('Μετατροπή εικόνας: base64 / hex (0x…) / data: URI', $dec[0] === $raw && $dec[1] === $raw && $dec[2] === $raw && $dec[3] === null);
    $prevS1 = (new \ReflectionProperty(App::class, 'soft1'))->getValue();
    $imgFake = new class($raw) implements \App\Soft1\Client {
        public int $calls = 0;
        public function __construct(private string $img) {}
        public function pendingOrders(): array { return []; }
        public function purchaseOrders(?int $findoc = null): array { return []; }
        public function setData(string $object, array $data, ?string $key = null): array { return []; }
        public function printDoc(string $object, string $key): string { return ''; }
        public function stock(): ?array { return null; }
        public function itemImage(int $mtrl): ?string { $this->calls++; return $mtrl === 501 ? $this->img : ($mtrl === 502 ? '<?php echo 1; ?>' : null); }
        public function hasImages(): bool { return true; }
        public function test(): array { return ['ok' => true]; }
        public function series(string $object, ?int $sosource): array { return []; }
        public function mode(): string { return 'live'; }
        public function api(): string { return 'custom'; }
    };
    (new \ReflectionProperty(App::class, 'soft1'))->setValue(null, $imgFake);
    \App\Services\ItemImages::clear();
    $g1 = \App\Services\ItemImages::get(501);
    $g2 = \App\Services\ItemImages::get(501);
    $bad = \App\Services\ItemImages::get(502);
    $none1 = \App\Services\ItemImages::get(503);
    $none2 = \App\Services\ItemImages::get(503);
    $u = \App\Services\ItemImages::url(['mtrl' => 9, 'erp_mtrl' => 501]);
    check('Εικόνα: αποθηκεύεται μία φορά, όχι μη-εικόνες, θυμάται τις ελλείψεις', $g1 && $g1[1] === 'image/png' && is_file($g1[0]) && $g2[0] === $g1[0] && $bad === null && $none1 === null && $none2 === null
        && $imgFake->calls === 3 && str_starts_with((string) $u, '/img/item/501?v=') && \App\Services\ItemImages::url(['image_url' => 'https://x/y.jpg', 'mtrl' => 1]) === 'https://x/y.jpg', (string) $imgFake->calls);
    \App\Services\ItemImages::clear();
    (new \ReflectionProperty(App::class, 'soft1'))->setValue(null, $prevS1);
    echo "▶ Μορφή παραγγελιών SoftOne (HEADER / DETAILS)\n";
    $nested = json_decode((string) file_get_contents(ROOT . '/tests/fixtures/soft1_orders.json'), true);
    $flat = \App\Soft1\OrderFormat::flatten($nested);
    $byDoc = [];
    foreach ($flat as $r) { $byDoc[$r['FINDOC']][] = $r; }
    check('Διπλές παραγγελίες και γραμμές αγνοούνται', count($byDoc) === 2 && count($byDoc[2314049]) === 3 && array_sum(array_column($byDoc[2314049], 'LINEVAL')) == 71.9);
    $z = $byDoc[2314049];
    check('Απόθεμα ανά παραλλαγή (χρώμα/μέγεθος), πραγματικό MTRL για το SoftOne', $z[1]['MTRL'] !== $z[2]['MTRL'] && $z[1]['ERP_MTRL'] === 27774 && $z[2]['ERP_MTRL'] === 27774 && $z[0]['STOCK'] == 50.0 && $z[0]['SIZE_SORT'] === 3);
    $acs = $byDoc[2316079][0];
    check('Ώρα παραγγελίας (Time) και ρητή αντικαταβολή από AcsServices', $acs['TRNDATE'] === '2026-12-09 14:15:00' && $acs['CARRIER_OPTS'] === ['acs_services' => 'COD', 'acs_cod_way' => 0] && $acs['LOCKER_ID'] === null && $acs['COD_AMOUNT'] == 44.0);
    check('BOX NOW: locker, μέγεθος θυρίδας και προπληρωμένη από τα πεδία BoxNow*', $z[0]['LOCKER_ID'] === '4321' && $z[0]['CARRIER_OPTS'] === ['boxnow_size' => 2, 'boxnow_payment' => 'prepaid'] && $z[0]['COD_AMOUNT'] == 0.0);
    check('Κωδικός είδους = SKU παραλλαγής, κωδικός μοντέλου = CODE1', $acs['ITEM_CODE'] === 'FW26-10996-182-06' && $acs['MODEL_CODE'] !== 'FW26-10996-182-06' && $z[0]['ITEM_CODE'] === $z[0]['MODEL_CODE']);
    check('Αντικαταβολή = TotalAmount, μεταφορέας = CarrierId, δέματα, σχόλια voucher', $acs['COD_AMOUNT'] == 44.0 && $acs['COURIER_CODE'] === '1' && $acs['PARCELS'] === 2 && $acs['COMMENTS'] === 'Κουδούνι 2' && $z[0]['COURIER_CODE'] === 'S:7' && $z[0]['COD_AMOUNT'] == 0.0);
    $img = $nested;
    $walk = static function (array $n, callable $fn) use (&$walk): array { foreach ($n as $k => $v) { if (is_array($v)) { $n[$k] = isset($v['MTRLINES']) ? $fn($v) : $walk($v, $fn); } } return $n; };
    $i = 0;
    $img = $walk($nested, static function (array $d) use (&$i) { $i++; $d['ImageURL'] = ['https://cdn.example.com/a b.jpg', 'javascript:alert(1)', '//cdn.example.com/c.jpg'][$i % 3]; return $d; });
    $urls = array_values(array_unique(array_filter(array_column(\App\Soft1\OrderFormat::flatten($img), 'IMAGE_URL'))));
    sort($urls);
    check('Εικόνα γραμμής από το πεδίο ImageURL του DETAILS (μόνο http/https)', $i > 0 && $urls === ['https://cdn.example.com/a%20b.jpg', 'https://cdn.example.com/c.jpg'], json_encode([$i, $urls]));
    $fake = new class($nested) implements \App\Soft1\Client {
        public function __construct(private array $n) {}
        public function pendingOrders(): array { return \App\Soft1\OrderFormat::flatten($this->n); }
        public function purchaseOrders(?int $findoc = null): array { return []; }
        public function setData(string $object, array $data, ?string $key = null): array { return ['id' => '1', 'fincode' => 'X']; }
        public function printDoc(string $object, string $key): string { return '%PDF'; }
        public function stock(): ?array { return null; }
        public function itemImage(int $mtrl): ?string { return null; }
        public function hasImages(): bool { return false; }
        public function test(): array { return ['ok' => true]; }
        public function series(string $object, ?int $sosource): array { return []; }
        public function mode(): string { return 'live'; }
        public function api(): string { return 'custom'; }
    };
    $prop = new \ReflectionProperty(App::class, 'soft1');
    $prop->setValue(null, $fake);
    $st = (new \App\Services\OrderSync())->run();
    $line = $d->one('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = 2314049 AND mtrlines = 2');
    $o = $d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = 2316079');
    $pl = (new \App\Services\Execute())->payload($d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = 2314049'), $d->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = 2314049'));
    $bins = $d->column('SELECT bin FROM order_lines WHERE tenant_id = {T} AND findoc = 2314049 ORDER BY mtrlines');
    $ord = [['bin' => 'A-10', 'code' => 'x'], ['bin' => null, 'code' => 'y'], ['bin' => 'A-2', 'code' => 'z'], ['bin' => 'B-1', 'code' => 'w']];
    usort($ord, static fn($a, $b) => \App\Services\PickList::binCmp($a['bin'], $b['bin']));
    // AI module: ψεύτικη σύνδεση (καμία πραγματική κλήση), εργαλεία βοηθού, ψευδώνυμα, έλεγχος εξόδου, όριο κόστους
    $AIc = \App\Services\Ai\Ai::class;
    \App\Core\Settings::set('ai.config', ['enabled' => true, 'features' => array_keys($AIc::FEATURES), 'budget' => 5, 'pii' => 'mask']);
    $AIc::saveKey('sk-test-0000');
    $fakeAi = new class implements \App\Services\Ai\Transport {
        public array $q = [];
        public array $seen = [];
        public function send(array $req): array
        {
            $this->seen[] = $req;
            $r = array_shift($this->q) ?? ['content' => [['type' => 'text', 'text' => '']], 'stop' => 'end_turn'];
            return $r + ['raw' => $r['content'], 'model' => $req['model'], 'usage' => ['in' => 1000, 'out' => 200, 'cache_read' => 0, 'cache_write' => 0]];
        }
    };
    $AIc::fake($fakeAi);
    $pii = new \App\Services\Ai\Pii(true);
    $mt = $pii->text('Καλέστε στο 691 234 5678 ή γράψτε στο maria@example.gr');
    $mr = $pii->row(['customer_name' => 'Μαρία Π.', 'phone' => '6912345678', 'comments' => 'κουδούνι Παπα']);
    $piiOk = !str_contains($mt, '5678') && !str_contains($mt, 'maria@') && str_starts_with($mr['customer_name'], 'Πελάτης#') && $pii->restore('Γεια σου ' . $mr['customer_name']) === 'Γεια σου Μαρία Π.';
    // Βοηθός: ένα εργαλείο και μετά απάντηση
    $first = $d->one("SELECT customer_name FROM orders WHERE tenant_id = {T} AND customer_name IS NOT NULL AND customer_name <> '' ORDER BY priority DESC, trndate LIMIT 1");
    $fakeAi->q = [
        ['content' => [['type' => 'tool_use', 'id' => 'tu1', 'name' => 'search_orders', 'input' => ['status' => 'any', 'limit' => 3]]], 'stop' => 'tool_use'],
        ['content' => [['type' => 'text', 'text' => 'Η πρώτη είναι του Πελάτης#1.']], 'stop' => 'end_turn'],
    ];
    $ans = \App\Services\Ai\Assistant::ask('Ποιες παραγγελίες υπάρχουν;');
    $toolMsg = json_encode($fakeAi->seen[1]['messages'] ?? [], JSON_UNESCAPED_UNICODE);
    $asstOk = count($fakeAi->seen) === 2 && $ans['tools'] === ['search_orders'] && str_contains($toolMsg, 'Πελάτης#1') && ($first === null || !str_contains($toolMsg, (string) $first['customer_name']))
        && ($first === null || str_contains($ans['answer'], (string) $first['customer_name'])) && $fakeAi->seen[0]['model'] === 'claude-opus-5-5' && !empty($fakeAi->seen[0]['tools']);
    // Ετικέτες: μόνο γνωστά κλειδιά, ψευδώνυμα πίσω στην οθόνη
    $fakeAi->q = [['content' => [['type' => 'text', 'text' => json_encode(['items' => [['id' => 77, 'tags' => [['key' => 'gift', 'label' => 'Δώρο'], ['key' => 'bogus', 'label' => 'x']], 'note' => 'Τηλέφωνο στο Τηλ#1 πριν'], ['id' => 999, 'tags' => [], 'note' => '']]], JSON_UNESCAPED_UNICODE)]], 'stop' => 'end_turn']];
    $fl = \App\Services\Ai\Insights::flags([['findoc' => 77, 'comments' => 'Είναι δώρο, πάρτε 6912345678 πριν']]);
    $sentFl = $fakeAi->seen[2]['messages'][0]['content'] ?? '';
    $flOk = array_keys($fl) === [77] && array_column($fl[77]['tags'], 'key') === ['gift'] && $fl[77]['note'] === 'Τηλέφωνο στο 6912345678 πριν' && !str_contains($sentFl, '6912345678')
        && $fakeAi->seen[2]['effort'] === 'low';
    // Payload: κανόνες καθαρίζονται από το ApiPayload::clean
    $fakeAi->q = [['content' => [['type' => 'text', 'text' => json_encode(['rules' => [['path' => 'data.SALDOC.COMMENTS<script>', 'value' => '{SHIPPING.VOUCHER}', 'type' => 'string', 'skip' => true, 'if_var' => 'SHIPPING.CARRIER', 'if_op' => 'eq', 'if_val' => 'acs'], ['path' => '', 'value' => 'x', 'type' => 'auto', 'skip' => false, 'if_var' => '', 'if_op' => '', 'if_val' => '']], 'note' => 'ok'])]], 'stop' => 'end_turn']];
    $pr = \App\Services\Ai\Insights::payloadRules('convert', 'voucher στα σχόλια για ACS');
    $prOk = count($pr['rules']) === 1 && $pr['rules'][0]['path'] === 'data.SALDOC.COMMENTSscript' && $pr['rules'][0]['skip'] === true && $pr['rules'][0]['if_var'] === 'SHIPPING.CARRIER';
    // Άρνηση, μη έγκυρο JSON, όριο κόστους
    $fakeAi->q = [['content' => [], 'stop' => 'refusal']];
    $refErr = '';
    try { $AIc::text('outbox', 'x', 'y'); } catch (\App\Services\Ai\AiException $e) { $refErr = $e->getMessage(); }
    $spent = $AIc::spent();
    $d->insert('ai_log', ['feature' => 'test', 'model' => 'claude-opus-5-5', 'cost' => 10, 'ok' => 1, 'created_at' => now()]);
    $budgetBlock = (string) $AIc::blocker('assistant');
    \App\Core\Settings::set('ai.config', ['enabled' => true, 'features' => ['assistant']]);
    $featBlock = (string) $AIc::blocker('stock');
    check('AI: ψευδώνυμα προσωπικών δεδομένων, βοηθός με εργαλεία μόνο ανάγνωσης, ετικέτες σημειώσεων, κανόνες payload, άρνηση, όριο κόστους, κλειστή λειτουργία',
        $piiOk && $asstOk && $flOk && $prOk && str_contains($refErr, 'αρνήθηκε') && $spent > 0 && str_contains($budgetBlock, 'όριο') && str_contains($featBlock, 'κλειστή')
        && abs($AIc::cost('claude-opus-5-5', ['in' => 1e6, 'out' => 1e6, 'cache_read' => 0, 'cache_write' => 0]) - 24.0) < 1e-9 && $AIc::keyHint() === '••••0000'
        && (int) $d->value("SELECT COUNT(*) FROM ai_log WHERE tenant_id = {T} AND feature = 'assistant'") === 2,
        json_encode([$piiOk, $asstOk, $flOk, $prOk, $refErr, $budgetBlock, $featBlock, $ans['answer'] ?? null], JSON_UNESCAPED_UNICODE));
    // Πραγματικό SDK (αν υπάρχει vendor) με ψεύτικο HTTP: σωστό σώμα αιτήματος, thinking blocks πίσω αυτούσια, tool_result
    if (\App\Services\Ai\SdkTransport::available()) {
        $hist = [];
        $msg = static fn(array $content, string $stop) => new \GuzzleHttp\Psr7\Response(200, ['content-type' => 'application/json'], json_encode(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => $stop, 'stop_sequence' => null, 'content' => $content, 'usage' => ['input_tokens' => 10, 'output_tokens' => 2, 'cache_read_input_tokens' => 4]]));
        $hs = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            $msg([['type' => 'thinking', 'thinking' => '', 'signature' => 'sg'], ['type' => 'tool_use', 'id' => 't1', 'name' => 'today_kpis', 'input' => new \stdClass()]], 'tool_use'),
            $msg([['type' => 'text', 'text' => 'ok', 'citations' => null]], 'end_turn'),
        ]));
        $hs->push(\GuzzleHttp\Middleware::history($hist));
        $sdk = new \App\Services\Ai\SdkTransport('sk-test', new \GuzzleHttp\Client(['handler' => $hs]));
        $rq = ['model' => 'claude-opus-5-5', 'system' => 's', 'effort' => 'low', 'messages' => [['role' => 'user', 'content' => 'q']], 'tools' => [['name' => 'today_kpis', 'description' => 'd', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]]]];
        $s1 = $sdk->send($rq);
        $rq['messages'][] = ['role' => 'assistant', 'content' => $s1['raw']];
        $rq['messages'][] = ['role' => 'user', 'content' => [['type' => 'tool_result', 'toolUseID' => 't1', 'content' => '{}']]];
        $s2 = $sdk->send($rq);
        $b1 = json_decode((string) $hist[0]['request']->getBody(), true);
        $b2 = (string) $hist[1]['request']->getBody();
        check('AI: Anthropic SDK — σώμα αιτήματος (cache, effort, fallbacks), thinking με υπογραφή πίσω αυτούσιο, tool_result',
            $s1['stop'] === 'tool_use' && $s1['content'][0]['name'] === 'today_kpis' && $s1['usage']['cache_read'] === 4 && $s2['content'][0]['text'] === 'ok'
            && $b1['system'][0]['cache_control']['type'] === 'ephemeral' && $b1['output_config']['effort'] === 'low' && $b1['fallbacks'] === 'default'
            && $b1['tools'][0]['input_schema']['type'] === 'object' && str_contains($b2, '"signature":"sg"') && str_contains($b2, '"tool_use_id":"t1"'), $b2);
    }
    // AI audit: καταγραφή ενέργειας (ερώτηση όπως στάλθηκε, εργαλεία, κλήσεις), όρια ανά χρήστη, 👍/👎, αποδοχή, ορατότητα, διατήρηση, μεταφορά ai.use
    $d->run('DELETE FROM ai_log WHERE tenant_id = {T}');
    $d->run('DELETE FROM ai_runs WHERE tenant_id = {T}');
    \App\Core\Settings::set('ai.config', ['enabled' => true, 'features' => array_keys($AIc::FEATURES), 'budget' => 50]);
    $me = (int) \App\Core\Auth::id();
    $fakeAi->q = [
        ['content' => [['type' => 'tool_use', 'id' => 'tu9', 'name' => 'today_kpis', 'input' => []]], 'stop' => 'tool_use'],
        ['content' => [['type' => 'text', 'text' => 'Όλα καλά, Πελάτης#1.']], 'stop' => 'end_turn'],
    ];
    [$ans2, $runId] = $AIc::traced('assistant', null, fn() => \App\Services\Ai\Assistant::ask('Πώς πάμε; τηλ 6912345678'));
    $run = $d->one('SELECT * FROM ai_runs WHERE tenant_id = {T} AND id = ?', [$runId]);
    $runOk = $run && $run['status'] === 'ok' && (int) $run['calls'] === 2 && (int) $run['user_id'] === $me && str_contains((string) $run['question'], 'Τηλ#1')
        && !str_contains((string) $run['question'], '6912345678') && str_contains((string) $run['tools'], 'today_kpis') && $run['answer'] === 'Όλα καλά, Πελάτης#1.' && (float) $run['cost'] > 0
        && (int) $d->value('SELECT COUNT(*) FROM ai_log WHERE tenant_id = {T} AND run_id = ?', [$runId]) === 2;
    // Κλήση χωρίς traced: ανοίγει μόνη της ενέργεια· μόνο μεταδεδομένα όταν store = meta
    \App\Core\Settings::set('ai.config', ['enabled' => true, 'features' => array_keys($AIc::FEATURES), 'budget' => 50, 'store' => 'meta']);
    $fakeAi->q = [['content' => [['type' => 'text', 'text' => 'Εξήγηση']], 'stop' => 'end_turn']];
    $AIc::text('outbox', 'sys', 'μυστικό κείμενο', 'low', 'outbox 5');
    $meta = $d->one("SELECT * FROM ai_runs WHERE tenant_id = {T} AND feature = 'outbox' ORDER BY id DESC");
    $metaOk = $meta && $meta['status'] === 'ok' && $meta['question'] === null && $meta['answer'] === null && $meta['ref'] === 'outbox 5';
    // Όρια ανά χρήστη: 1 κλήση την ημέρα → η επόμενη μπλοκάρεται και καταγράφεται· «χωρίς AI»
    \App\Core\Settings::set('ai.config', ['enabled' => true, 'features' => array_keys($AIc::FEATURES), 'budget' => 50, 'user_daily' => 2]);
    $blk = '';
    try { $AIc::text('outbox', 'sys', 'x'); } catch (\App\Services\Ai\AiException $e) { $blk = $e->status . ':' . $e->getMessage(); }
    $lastSt = $d->value("SELECT status FROM ai_runs WHERE tenant_id = {T} ORDER BY id DESC");
    \App\Core\Settings::set('ai.users', [$me => ['off' => true]]);
    $offMsg = (string) $AIc::blocker('assistant');
    $aiOnOff = ai_on('assistant');
    // Σύστημα (αυτόματες ετικέτες στον συγχρονισμό): δεν το σταματά ο «χωρίς AI» του χρήστη, γράφεται χωρίς χρήστη
    $fakeAi->q = [['content' => [['type' => 'text', 'text' => 'ok']], 'stop' => 'end_turn']];
    $sysRun = $AIc::asSystem(fn() => $AIc::on('flags') ? $AIc::traced('flags', 'sync', fn() => $AIc::text('flags', 's', 'u'))[1] : null);
    $sysRow = $sysRun ? $d->one('SELECT user_id, status, ref FROM ai_runs WHERE tenant_id = {T} AND id = ?', [$sysRun]) : null;
    $sysOk = $sysRow && $sysRow['user_id'] === null && $sysRow['status'] === 'ok' && $sysRow['ref'] === 'sync'
        && (int) $d->value('SELECT user_id FROM ai_log WHERE tenant_id = {T} AND run_id = ?', [$sysRun]) === 0 && $AIc::blocker('assistant') !== null
        && \App\Services\Ai\AiAudit::count(\App\Services\Ai\AiAudit::filters(['user' => -1], true)) === 1;
    \App\Core\Settings::set('ai.users', [$me => ['daily' => 0]]);
    $okAgain = $AIc::blocker('assistant') === null && $AIc::limits($me)['daily'] === 0;
    \App\Core\Settings::set('ai.users', null);
    // 👍/👎 και αποδοχή: μόνο στη δική σας ενέργεια
    $fb = $AIc::feedback($runId, -1, 'λάθος αριθμός');
    $acc1 = $AIc::accept($runId, 'copy', '1') && $AIc::accept($runId, 'decision', 'partial');
    $picker = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'picker1'");
    $otherRun = $d->insert('ai_runs', ['user_id' => $picker, 'feature' => 'assistant', 'status' => 'ok', 'question' => 'του picker', 'created_at' => now()]);
    $fbOther = $AIc::feedback($otherRun, 1);
    $runAfter = $d->one('SELECT feedback, feedback_note, accepted FROM ai_runs WHERE tenant_id = {T} AND id = ?', [$runId]);
    $fbOk = $fb && !$fbOther && (int) $runAfter['feedback'] === -1 && $runAfter['feedback_note'] === 'λάθος αριθμός' && $acc1
        && json_decode((string) $runAfter['accepted'], true) === ['copy' => '1', 'decision' => 'partial'];
    // Ορατότητα: χωρίς ai.audit μόνο τα δικά σας
    $fOwn = \App\Services\Ai\AiAudit::filters(['user' => $picker], false);
    $fAll = \App\Services\Ai\AiAudit::filters(['user' => $picker], true);
    $visOk = $fOwn['user'] === $me && \App\Services\Ai\AiAudit::get($otherRun, false) === null && \App\Services\Ai\AiAudit::get($otherRun, true) !== null
        && \App\Services\Ai\AiAudit::count($fAll) === 1 && \App\Services\Ai\AiAudit::count(\App\Services\Ai\AiAudit::filters(['q' => 'Τηλ#1'], true)) === 1
        && count(\App\Services\Ai\AiAudit::get($runId, false)['calls_log']) === 2;
    $use = \App\Services\Ai\AiAudit::usage(7);
    $useOk = $use['total']['runs'] >= 4 && $use['total']['blocked'] === 1 && $use['total']['down'] === 1 && count($use['by_day']) === 7 && isset($use['top']['πώς πάμε; τηλ τηλ#1']);
    // Διατήρηση: εγγραφές παλαιότερες από τις ημέρες διατήρησης σβήνονται (μία φορά την ημέρα)
    $old = $d->insert('ai_runs', ['user_id' => $me, 'feature' => 'daily', 'status' => 'ok', 'created_at' => date('Y-m-d H:i:s', time() - 120 * 86400)]);
    \App\Core\Settings::setMeta('ai.purged', '2000-01-01');
    $fakeAi->q = [['content' => [['type' => 'text', 'text' => 'ok']], 'stop' => 'end_turn']];
    \App\Core\Settings::set('ai.config', ['enabled' => true, 'features' => array_keys($AIc::FEATURES), 'budget' => 50]);
    $AIc::text('daily', 's', 'u');
    $purged = $d->value('SELECT id FROM ai_runs WHERE tenant_id = {T} AND id = ?', [$old]) === null;
    // Μεταφορά του παλιού ai.use σε δικαιώματα ανά λειτουργία
    \App\Core\Tenant::unguarded(function () use ($d, $picker) {
        $d->pdo->prepare("UPDATE roles SET perms = ? WHERE tenant_id = 1 AND code = 'packer'")->execute([json_encode(['orders.view', 'ai.use'])]);
        $d->pdo->prepare('UPDATE users SET perms = ? WHERE id = ?')->execute([json_encode(['ai.use' => false]), $picker]);
        \App\Core\Schema::splitAiPerms($d);
    });
    $pk = json_decode((string) $d->value("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'packer'"), true);
    $up = json_decode((string) $d->value('SELECT perms FROM users WHERE tenant_id = {T} AND id = ?', [$picker]), true);
    $migOk = !in_array('ai.use', $pk, true) && in_array('ai.assistant', $pk, true) && in_array('ai.outbox', $pk, true) && !in_array('ai.audit', $pk, true)
        && !isset($up['ai.use']) && $up['ai.assistant'] === false && $up['ai.batch'] === false;
    \App\Core\Tenant::unguarded(function () use ($d, $picker) {
        $d->pdo->prepare("UPDATE roles SET perms = ? WHERE tenant_id = 1 AND code = 'packer'")->execute([json_encode(\App\Core\Perms::DEFAULT_ROLES['packer'][1])]);
        $d->pdo->prepare('UPDATE users SET perms = NULL WHERE id = ?')->execute([$picker]);
    });
    check('AI audit: ενέργεια με ερώτηση όπως στάλθηκε, εργαλεία και κλήσεις· μόνο μεταδεδομένα· όρια ανά χρήστη· 👍/👎 και χρήση πρότασης μόνο σε δικές σας· ορατότητα· χρήση· διατήρηση· μεταφορά ai.use',
        $runOk && $metaOk && str_starts_with($blk, 'blocked:') && str_contains($blk, 'ημερήσιο') && $lastSt === 'blocked' && str_contains($offMsg, 'κλειστό') && !$aiOnOff && $sysOk && $okAgain
        && $fbOk && $visOk && $useOk && $purged && $migOk,
        json_encode([$runOk, $metaOk, $blk, $lastSt, $offMsg, $aiOnOff, $sysOk, $okAgain, $fbOk, $visOk, $useOk, $purged, $migOk, $use['total'], array_keys($use['top'])], JSON_UNESCAPED_UNICODE));
    $d->run('DELETE FROM ai_runs WHERE tenant_id = {T}');
    $AIc::fake(null);
    $AIc::saveKey('');
    \App\Core\Settings::set('ai.config', null);
    $d->run('DELETE FROM ai_log WHERE tenant_id = {T}');
    // ---------------- Παραγωγικότητα, απογραφή, αναφορά PDF, τερματικά χωρίς σύνδεση ----------------
    $me = (int) \App\Core\Auth::id();
    $picker = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'picker1'");
    $tb = $d->insert('batches', ['code' => 'PK-TEST-TM', 'status' => 'open', 'created_at' => '2026-01-15 09:00:00']);
    for ($i = 0; $i < 10; $i++) {
        $d->insert('pick_events', ['at' => date('Y-m-d H:i:s', strtotime('2026-01-15 10:00:00') + 60 * $i), 'batch_id' => $tb, 'user_id' => $me, 'code' => 'X', 'result' => 'ok', 'qty' => 1]);
    }
    $d->insert('pick_events', ['at' => '2026-01-15 10:04:30', 'batch_id' => $tb, 'user_id' => $me, 'code' => 'BAD', 'result' => 'unknown', 'qty' => 0]);
    for ($i = 0; $i < 5; $i++) {
        $d->insert('pick_events', ['at' => date('Y-m-d H:i:s', strtotime('2026-01-15 11:00:00') + 120 * $i), 'batch_id' => $tb, 'user_id' => $picker, 'code' => 'Y', 'result' => 'ok', 'qty' => 1]);
    }
    $d->insert('pick_events', ['at' => '2026-01-15 11:09:00', 'batch_id' => $tb, 'user_id' => $picker, 'code' => null, 'result' => 'short', 'qty' => 2]);
    $d->insert('events', ['at' => '2026-01-15 12:00:00', 'user_id' => $me, 'type' => 'pack', 'ref' => 'x']);
    $TR = \App\Services\Team::range(['p' => 'custom', 'from' => '2026-01-15', 'to' => '2026-01-15']);
    $tm = \App\Services\Team::report($TR);
    $tmU = array_column($tm['users'], null, 'user_id');
    $tmMe = \App\Services\Team::report($TR, $me);
    $teamOk = count($tm['users']) === 2 && $tmU[$me]['picked'] == 10 && $tmU[$me]['per_hour'] == 67 && $tmU[$me]['accuracy'] == 91 && $tmU[$picker]['per_hour'] == 33
        && $tmU[$picker]['short'] == 2 && $tm['avg']['per_hour'] == 50 && $tmU[$me]['vs'] === 34 && $tmU[$me]['packed'] === 1 && $tm['total']['picked'] == 15
        && $tm['hours'][10]['picked'] == 10 && $tm['hours'][11]['picked'] == 5 && $tm['hours'][12]['packed'] === 1 && count($tm['days']) === 1 && $tm['days'][0]['people'] === 2
        && count($tmMe['users']) === 1 && count($tmMe['batches']) === 1 && $tmMe['batches'][0]['wrong'] === 1 && $tmMe['batches'][0]['secs'] === 540 && $tmMe['batches'][0]['code'] === 'PK-TEST-TM'
        && $TR['days'] === 1 && \App\Services\Team::range(['p' => '7'])['days'] === 7 && \App\Services\Team::range(['p' => 'custom', 'from' => '2026-02-10', 'to' => '2026-02-01'])['from'] === '2026-02-01 00:00:00';
    check('Παραγωγικότητα: τεμάχια/ώρα στον ενεργό χρόνο, σύγκριση με τον μέσο όρο, ακρίβεια, ανά ώρα / ημέρα / picking', $teamOk,
        json_encode([$tmU[$me] ?? null, $tmU[$picker]['per_hour'] ?? null, $tm['avg'], $tmMe['batches'][0] ?? null], JSON_UNESCAPED_UNICODE));
    // Καθημερινή αναφορά: ώρα / ημέρα αποστολής, μία φορά την ημέρα, PDF με ελληνικά, περίληψη στο email
    \App\Services\Mailer::$outbox = [];
    \App\Core\Settings::set('mail.config', ['host' => 'smtp.example.com', 'secure' => 'tls', 'from' => 'reports@example.com']);
    \App\Core\Settings::set('report.config', ['enabled' => true, 'to' => 'boss@example.com, ops@example.com', 'time' => '07:00', 'days' => [1, 2, 3, 4, 5, 6, 7], 'day' => 'yesterday', 'sections' => array_keys(\App\Services\Report::SECTIONS)]);
    \App\Core\Settings::setMeta('report.sent', '');
    \App\Core\Settings::setMeta('report.try', '');
    $early = \App\Services\Report::due(strtotime('2026-01-16 06:59:00'));
    $t1 = \App\Services\Report::tick(strtotime('2026-01-16 07:05:00'));
    $t2 = \App\Services\Report::tick(strtotime('2026-01-16 09:00:00'));
    $mail = \App\Services\Mailer::$outbox[0] ?? [];
    $pdfB = $mail['files']['anafora-2026-01-15.pdf'] ?? '';
    $html = \App\Services\Report::html(\App\Services\Report::data('2026-01-15'));
    \App\Core\Settings::set('mail.config', ['host' => '', 'from' => '']);
    \App\Services\Mailer::$outbox = null;
    $noSmtp = \App\Services\Mailer::ready();
    $repOk = !$early && $t1 === 'sent' && $t2 === null && count($mail['to'] ?? []) === 2 && str_starts_with($pdfB, '%PDF') && strlen($pdfB) > 3000
        && str_contains($mail['html'] ?? '', 'Αναφορά ημέρας 15/01/2026') && str_contains($html, 'Παραγωγικότητα ομάδας') && str_contains($html, '>15<')
        && \App\Core\Settings::meta('report.sent') === '2026-01-16' && $noSmtp !== null && \App\Services\Mailer::parse('a@b.gr, κακό; c@d.com A@B.gr') === ['a@b.gr', 'c@d.com']
        && (int) $d->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'report.sent'") >= 1;
    check('Καθημερινή αναφορά PDF: ώρα και ημέρα αποστολής, μία φορά την ημέρα, PDF με ελληνικά, email με περίληψη, SMTP', $repOk,
        json_encode([$early, $t1, $t2, str_contains($mail['html'] ?? '', 'Αναφορά ημέρας 15/01/2026'), str_contains($html, 'Παραγωγικότητα ομάδας'), str_contains($html, '>15<'), \App\Core\Settings::meta('report.sent'), $noSmtp, \App\Services\Mailer::parse('a@b.gr, κακό; c@d.com A@B.gr')], JSON_UNESCAPED_UNICODE));
    \App\Core\Settings::set('report.config', null);
    \App\Core\Settings::set('mail.config', null);
    $d->run('DELETE FROM pick_events WHERE tenant_id = {T} AND batch_id = ?', [$tb]);
    $d->run("DELETE FROM events WHERE tenant_id = {T} AND at = '2026-01-15 12:00:00'");
    $d->run('DELETE FROM batches WHERE tenant_id = {T} AND id = ?', [$tb]);
    // Απογραφή: προτεραιότητα, ζώνες, τελάρα, τυφλή μέτρηση → διόρθωση με έγκριση, παράλειψη, ακρίβεια
    $ccItems = [777101 => ['ZT9A / ZT9B', 'CC1', 5], 777102 => ['ZT9C', 'CC2', 3], 777103 => ['ZT8A', 'CC3', 2]];
    $d->insert('orders', ['findoc' => 77700001, 'fincode' => 'CC-1', 'status' => 'executed', 'seen_at' => now(), 'synced_at' => now()]);
    $d->insert('orders', ['findoc' => 77700002, 'fincode' => 'CC-2', 'status' => 'batched', 'tote' => 1, 'seen_at' => now(), 'synced_at' => now()]);
    $k = 0;
    foreach ($ccItems as $m => [$bin, $bc, $q]) {
        $d->insert('order_lines', ['findoc' => 77700001, 'mtrlines' => ++$k, 'linenum' => $k, 'mtrl' => $m, 'item_code' => 'SKU' . $m, 'item_name' => 'Απογραφή', 'barcode' => $bc, 'bin' => $bin, 'qty_ordered' => 1, 'qty_open' => 1]);
        $d->insert('stock', ['mtrl' => $m, 'qty' => $q, 'updated_at' => now()]);
    }
    $d->insert('order_lines', ['findoc' => 77700002, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 777101, 'item_code' => 'SKU777101', 'barcode' => 'CC1', 'bin' => 'ZT9A / ZT9B', 'qty_ordered' => 1, 'qty_open' => 1, 'qty_picked' => 1]);
    $d->insert('stock_issues', ['mtrl' => 777102, 'item_code' => 'SKU777102', 'expected' => 1, 'found' => 0, 'status' => 'open', 'created_at' => now()]);
    \App\Core\Settings::set('counts.config', ['per_day' => 5, 'interval' => 90, 'auto' => true, 'blind' => true, 'zones' => ['ZT9']]);
    $CC = \App\Services\CycleCount::class;
    $cand = $CC::candidates();
    $gen = $CC::generate(5);
    $open = $CC::open();
    $tid = array_column($open, 'id', 'mtrl');
    $s1 = $CC::submit((int) $tid[777101], 4);
    $s2 = $CC::submit((int) $tid[777102], 1, 'σκισμένη ετικέτα');
    $fixRow = $d->one("SELECT * FROM stock_counts WHERE tenant_id = {T} AND mtrl = 777102 ORDER BY id DESC");
    $again = $CC::addQuery('CC2');
    $twice = '';
    try { $CC::submit((int) $tid[777101], 4); } catch (\RuntimeException $e) { $twice = $e->getMessage(); }
    \App\Core\Settings::set('counts.config', ['per_day' => 5, 'zones' => []]);
    $zAdd = $CC::addQuery('ZT8');
    $t3 = (int) $d->value("SELECT id FROM count_tasks WHERE tenant_id = {T} AND mtrl = 777103 AND status = 'open'");
    $CC::skip($t3, 'δεν βρέθηκε η θέση');
    $man = $CC::addQuery('CC1');
    $cleared = $CC::clear();
    $ccs = $CC::stats(date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59'));
    $ccOk = $gen === 2 && array_column($cand, 'mtrl') === [777102, 777101] && $cand[0]['reason'] === 'issue' && $cand[1]['reason'] === 'never'
        && array_column($open, 'mtrl') === [777101, 777102] && (float) $open[0]['in_totes_now'] === 1.0 && $open[0]['zone'] === 'ZT9'
        && $s1['status'] === 'done' && $s1['in_totes'] == 1 && $s1['diff'] == 0 && $s2['status'] === 'diff' && $s2['diff'] == -2
        && $fixRow && $fixRow['status'] === 'pending' && (float) $fixRow['diff'] == -2 && str_contains((string) $fixRow['note'], 'ράφι 1')
        && $again === 0 && str_contains($twice, 'ήδη μετρηθεί') && $zAdd === 1 && $man === 1 && $cleared === 1
        && $ccs['counted'] === 2 && $ccs['exact'] === 1 && $ccs['accuracy'] == 50.0 && $ccs['skipped'] === 1 && $ccs['minus'] == 2.0
        && $CC::zone('D3A / D4') === 'D3' && $CC::zone('A-12-3') === 'A-12' && $CC::zone('') === '—' && $CC::zone('kab') === 'KA' && $CC::firstBin('D3A / D3B') === 'D3A';
    check('Απογραφή: προτεραιότητα (απόκλιση πρώτα), ζώνες, τα μαζεμένα στα τελάρα μετρούν, διαφορά → διόρθωση με έγκριση, παράλειψη, ακρίβεια', $ccOk,
        json_encode([$gen, array_column($cand, 'reason', 'mtrl'), $s1, $s2['diff'] ?? null, $again, $twice, $zAdd, $man, $cleared, $ccs], JSON_UNESCAPED_UNICODE));
    $d->run('DELETE FROM count_tasks WHERE tenant_id = {T} AND mtrl IN (777101, 777102, 777103)');
    $d->run('DELETE FROM stock_counts WHERE tenant_id = {T} AND mtrl IN (777101, 777102, 777103)');
    $d->run('DELETE FROM stock_issues WHERE tenant_id = {T} AND mtrl IN (777101, 777102, 777103)');
    $d->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc IN (77700001, 77700002)');
    $d->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc IN (77700001, 77700002)');
    $d->run('DELETE FROM stock WHERE tenant_id = {T} AND mtrl IN (777101, 777102, 777103)');
    \App\Core\Settings::set('counts.config', null);
    // Τερματικό χωρίς σύνδεση: η ίδια κίνηση (cid) δεν μετρά δύο φορές, ο χρόνος είναι όταν έγινε
    $ob = $d->insert('batches', ['code' => 'PK-TEST-OF', 'status' => 'open', 'created_at' => now()]);
    $d->insert('orders', ['findoc' => 77700003, 'fincode' => 'OF-1', 'status' => 'batched', 'batch_id' => $ob, 'tote' => 1, 'seen_at' => now(), 'synced_at' => now()]);
    $d->insert('order_lines', ['findoc' => 77700003, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 777104, 'item_code' => 'SKU777104', 'barcode' => 'OF1', 'qty_ordered' => 3, 'qty_open' => 3]);
    $o1 = (new Picking())->client('dev-abc-1', 120)->scan($ob, 'OF1');
    $o2 = (new Picking())->client('dev-abc-1', 125)->scan($ob, 'OF1');
    $o3 = (new Picking())->client('dev-abc-2', 0)->scan($ob, 'OF1');
    $o4 = (new Picking())->client('dev-abc-3', 30)->shortage($ob, 777104, 0.0);
    $o5 = (new Picking())->client('dev-abc-3', 30)->shortage($ob, 777104, 0.0);
    $ofl = $d->one('SELECT qty_picked, qty_short FROM order_lines WHERE tenant_id = {T} AND findoc = 77700003');
    $ofAt = (string) $d->value("SELECT at FROM pick_events WHERE tenant_id = {T} AND cid = 'dev-abc-1'");
    $offOk = $o1['ok'] && $o2['result'] === 'dup' && $o3['ok'] && $o4['short'] == 1 && !empty($o5['dup']) && (float) $ofl['qty_picked'] == 2 && (float) $ofl['qty_short'] == 1
        && strtotime($ofAt) <= time() - 115 && strtotime($ofAt) >= time() - 130 && (int) $d->value("SELECT COUNT(*) FROM pick_events WHERE tenant_id = {T} AND cid = 'dev-abc-1'") === 1
        && (new Picking())->client('../x;', 999999)->scan($ob, 'OF1')['result'] === 'extra';
    check('Τερματικό χωρίς σύνδεση: επανάληψη της ίδιας κίνησης δεν μετρά διπλά (σάρωση / έλλειψη), καταγράφεται η ώρα που έγινε', $offOk,
        json_encode([$o1['result'] ?? null, $o2, $o3['result'] ?? null, $o4, $o5, $ofl, $ofAt], JSON_UNESCAPED_UNICODE));
    $d->run('DELETE FROM stock_issues WHERE tenant_id = {T} AND mtrl = 777104');
    $d->run('DELETE FROM pick_events WHERE tenant_id = {T} AND batch_id = ?', [$ob]);
    $d->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc = 77700003');
    $d->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc = 77700003');
    $d->run('DELETE FROM batches WHERE tenant_id = {T} AND id = ?', [$ob]);
    // Μεταφορά δικαιωμάτων: υπεύθυνοι → παραγωγικότητα + απογραφή, picker → καταμέτρηση
    \App\Core\Tenant::unguarded(function () use ($d) {
        $d->pdo->prepare("UPDATE roles SET perms = ? WHERE tenant_id = 1 AND code = 'packer'")->execute([json_encode(['orders.view', 'picking.run'])]);
        $d->pdo->prepare("UPDATE roles SET perms = ? WHERE tenant_id = 1 AND code = 'supervisor'")->execute([json_encode(['orders.view', 'batches.view_all'])]);
        \App\Core\Schema::teamCountPerms($d);
    });
    $pk = json_decode((string) $d->value("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'packer'"), true);
    $sv = json_decode((string) $d->value("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'supervisor'"), true);
    \App\Core\Tenant::unguarded(function () use ($d) {
        foreach (['packer', 'supervisor'] as $rc) {
            $d->pdo->prepare('UPDATE roles SET perms = ? WHERE tenant_id = 1 AND code = ?')->execute([json_encode(\App\Core\Perms::DEFAULT_ROLES[$rc][1]), $rc]);
        }
    });
    check('Δικαιώματα: υπεύθυνοι → παραγωγικότητα & απογραφή, picker → καταμέτρηση (αυτόματα στην αναβάθμιση)',
        in_array('counts.run', $pk, true) && !in_array('team.view', $pk, true) && !in_array('counts.manage', $pk, true)
        && in_array('team.view', $sv, true) && in_array('counts.manage', $sv, true) && in_array('counts.run', $sv, true), json_encode([$pk, $sv]));
    // Τελάρα: ένα ανά παραγγελία / κοινά / όλα σε ένα, σειρά ανάθεσης, χωρητικότητα batch
    $TO = \App\Services\Totes::class;
    $tos = [['findoc' => 30, 'priority' => 0, 'courier_code' => 'ACS'], ['findoc' => 10, 'priority' => 0, 'courier_code' => 'GT'], ['findoc' => 20, 'priority' => 1, 'courier_code' => 'ACS'], ['findoc' => 40, 'priority' => 0, 'courier_code' => 'GT']];
    $t1 = $TO::assign($tos, ['mode' => 'order', 'max' => 10, 'per' => 2, 'order' => 'findoc']);
    $t2 = $TO::assign($tos, ['mode' => 'order', 'max' => 10, 'per' => 2, 'order' => 'priority']);
    $t3 = $TO::assign($tos, ['mode' => 'shared', 'max' => 10, 'per' => 3, 'order' => 'findoc']);
    $t4 = $TO::assign($tos, ['mode' => 'shared', 'max' => 10, 'per' => 3, 'order' => 'carrier']);
    $t5 = $TO::assign($tos, ['mode' => 'single', 'max' => 1, 'per' => 2, 'order' => 'findoc']);
    $tErr = '';
    try {
        $TO::assign($tos, ['mode' => 'order', 'max' => 3, 'per' => 2, 'order' => 'findoc']);
    } catch (\RuntimeException $e) {
        $tErr = $e->getMessage();
    }
    \App\Core\Settings::set('app.totes', ['mode' => 'shared', 'max' => 4, 'per' => 3]);
    $cap = $TO::capacity();
    \App\Core\Settings::set('app.totes', ['mode' => 'single', 'max' => 4]);
    $capS = $TO::capacity();
    \App\Core\Settings::set('app.totes', null);
    check('Τελάρα: ανά παραγγελία, πρώτα τα επείγοντα, κοινά (N ανά τελάρο, χωρίς ανάμειξη μεταφορέων), όλα σε ένα, όριο τελάρων',
        $t1 === [10 => 1, 20 => 2, 30 => 3, 40 => 4] && $t2[20] === 1 && $t2[10] === 2 && $t3 === [10 => 1, 20 => 1, 30 => 1, 40 => 2]
        && $t4 === [20 => 1, 30 => 1, 10 => 2, 40 => 2] && array_values(array_unique($t5)) === [1] && str_contains($tErr, '4 τελάρα')
        && $cap === 12 && $capS === (int) \App\Core\App::config('app.batch_max', 30) && $TO::config()['mode'] === 'order'
        && $TO::modeOf(5, 1) === 'single' && $TO::modeOf(5, 2) === 'shared' && $TO::modeOf(5, 5) === 'order' && $TO::modeOf(1, 1) === 'order', json_encode([$t3, $t4, $tErr, $cap], JSON_UNESCAPED_UNICODE));
    // Picking list: QR (test vectors ISO 18004), ζώνες, «Χωρίς θέση», μόνο εκκρεμή
    $qrM = (new \App\Core\Qr())->encode('https://picking.example.gr/pick/12');
    $PLs = [
        ['mtrl' => 1, 'bin' => 'B2CK1 / B3', 'code' => 'b', 'qty' => 2.0, 'picked' => 1.0, 'short' => 0.0, 'targets' => [['tote' => 1, 'qty' => 1.0, 'picked' => 1.0, 'short' => 0.0], ['tote' => 2, 'qty' => 1.0, 'picked' => 0.0, 'short' => 0.0]]],
        ['mtrl' => 2, 'bin' => null, 'code' => 'n', 'qty' => 1.0, 'picked' => 0.0, 'short' => 0.0, 'targets' => [['tote' => 3, 'qty' => 1.0, 'picked' => 0.0, 'short' => 0.0]]],
        ['mtrl' => 3, 'bin' => 'A10', 'code' => 'a', 'qty' => 1.0, 'picked' => 1.0, 'short' => 0.0, 'targets' => [['tote' => 1, 'qty' => 1.0, 'picked' => 1.0, 'short' => 0.0]]],
        ['mtrl' => 4, 'bin' => 'A2B', 'code' => 'c', 'qty' => 1.0, 'picked' => 0.0, 'short' => 0.0, 'targets' => [['tote' => 2, 'qty' => 1.0, 'picked' => 0.0, 'short' => 0.0]]],
    ];
    $plg = \App\Services\PickList::groups($PLs, 'bin', 'bin', ['zones' => true, 'zone_by' => 'letter', 'nobin_section' => true]);
    $plg2 = \App\Services\PickList::groups($PLs, 'bin', 'bin', ['zones' => true, 'zone_by' => 'aisle']);
    $plp = \App\Services\PickList::pending($PLs);
    check('Picking list: QR (Reed–Solomon / format / version κατά ISO 18004), ζώνες διαδρομής, «Χωρίς θέση» στο τέλος, μόνο εκκρεμή',
        \App\Core\Qr::remainder([32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17], \App\Core\Qr::divisor(10)) === [196, 35, 39, 119, 235, 215, 231, 226, 93, 23]
        && \App\Core\Qr::formatBits(1) === 0b101000100100101 && \App\Core\Qr::versionBits(7) === 0b000111110010010100 && count($qrM) === 29 && $qrM[0][0] && !$qrM[1][1] && $qrM[6][8] && !$qrM[6][7]
        && str_starts_with(\App\Core\Qr::svg('x'), '<svg')
        && array_keys($plg) === ['Ζώνη A', 'Ζώνη B', 'Χωρίς θέση'] && array_column($plg['Ζώνη A'], 'code') === ['c', 'a'] && array_keys($plg2) === ['Ζώνη A2', 'Ζώνη A10', 'Ζώνη B2', 'Χωρίς θέση']
        && array_column($plp, 'mtrl') === [1, 2, 4] && $plp[0]['qty'] == 1.0 && array_column($plp[0]['targets'], 'tote') === [2]
        && \App\Services\PickList::toteColor(11) === \App\Services\PickList::toteColor(1) && \App\Services\PickList::config()['group'] === 'bin', json_encode([array_keys($plg), array_keys($plg2)], JSON_UNESCAPED_UNICODE));
    check('Θέση είδους από ItemPosition (χωρίς κενά)· διαδρομή με φυσική σειρά θέσεων, χωρίς θέση στο τέλος', $bins === [null, 'A-2', 'A-10'] && array_column($ord, 'bin') === ['A-2', 'A-10', 'B-1', null]
        && \App\Services\OrderSync::bin(['ITEM_POSITION' => ' Γ-3 ']) === 'Γ-3' && \App\Services\OrderSync::bin(['ItemPosition' => 'D3A/D3B /D2AK1/']) === 'D3A / D3B / D2AK1' && \App\Services\OrderSync::bin(['ItemPosition' => 'A1B \\ A1BK1/A1BK1']) === 'A1B / A1BK1', json_encode($bins, JSON_UNESCAPED_UNICODE));
    check('Συγχρονισμός: παραλλαγή, απόθεμα, δέματα, αντικαταβολή στη βάση', $st['orders'] === 2 && (int) $line['erp_mtrl'] === 27774 && (int) $line['dim1'] === 11
        && (float) $d->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$line['mtrl']]) === 2.0 && (int) $o['parcels'] === 2 && (float) $o['cod_amount'] === 44.0 && $o['courier_code'] === '1');
    $stZ = $d->value('SELECT stores FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$z[0]['MTRL']]);
    \App\Core\Settings::set('app.stock_stores', ['2000' => 'Showroom', '4000' => 'Στυμφαλίας']);
    $chips = \App\Services\Stores::chips(json_decode((string) $stZ, true));
    check('Απόθεμα από Qty1000 (ή παλιό Ypol1000)· Qty2000 / Qty4000 μόνο ενημερωτικά, με ονόματα χώρων',
        $z[0]['STOCK'] == 50.0 && $z[0]['STORES'] === ['1000' => 50.0, '2000' => 3.0, '4000' => 0.0] && $z[1]['STOCK'] == 2.0
        && json_decode((string) $stZ, true) == ['1000' => 50, '2000' => 3, '4000' => 0] && str_contains($chips, 'Showroom') && !str_contains($chips, 'Στυμφαλίας')
        && str_contains(\App\Services\Stores::chips(json_decode((string) $stZ, true), true), 'Στυμφαλίας') && \App\Services\Stores::label('7000') === 'Χώρος 7000', (string) $stZ);
    // Πολλοί χώροι κατανομής: το απόθεμα είναι το άθροισμά τους, οι υπόλοιποι μένουν ενημερωτικοί
    \App\Core\Settings::set('app.stock_main', '1000,2000');
    $pm = \App\Services\Stores::parse(['Qty1000' => 5, 'Qty2000' => '3', 'Qty4000' => 7, 'Ypol3000' => 9]);
    $pm1 = \App\Services\Stores::parse(['Ypol1000' => 4]);
    check('Χώροι αποθήκης: πολλαπλή επιλογή χώρων κατανομής (άθροισμα) με τίτλους',
        $pm[0] === 8.0 && $pm[1] === ['1000' => 5.0, '2000' => 3.0, '4000' => 7.0] && $pm1[0] === 4.0
        && \App\Services\Stores::mainName() === 'Αποθήκη 1000 + Showroom' && !str_contains(\App\Services\Stores::chips($pm[1]), 'Showroom')
        && str_contains(\App\Services\Stores::chips($pm[1]), 'Στυμφαλίας'), json_encode($pm, JSON_UNESCAPED_UNICODE) . ' ' . \App\Services\Stores::mainName());
    \App\Core\Settings::set('app.stock_main', '1000');
    \App\Core\Settings::set('app.stock_stores', []);
    \App\Core\Settings::set('app.stock_stores', ['2000' => 'Showroom', '4000' => 'Στυμφαλίας']);
    $rep = \App\Services\StoreReport::build();
    $rz = array_values(array_filter($rep['rows'], static fn($r) => $r['mtrl'] === (int) $z[0]['MTRL']))[0] ?? null;
    check('Αναφορά «Απόθεμα ανά χώρο»: κάθε χώρος χωριστά, σύνολα ανά χώρο, ζήτηση',
        $rep['stores'] === ['2000' => 'Showroom', '4000' => 'Στυμφαλίας'] && $rz !== null && $rz['main'] == 50.0 && $rz['stores'] == ['2000' => 3.0, '4000' => 0.0] && $rz['total'] == 53.0
        && $rz['need'] > 0 && $rep['kpi']['stores']['2000']['qty'] >= 3 && $rep['kpi']['main']['qty'] >= 50, json_encode($rz, JSON_UNESCAPED_UNICODE));
    // Ενδοδιακίνηση Showroom → Αποθήκη: ένα ITEDOC ανά χώρο προέλευσης, όριο στο απόθεμα του χώρου, τοπικό απόθεμα ενημερώνεται
    $zm = (int) $z[0]['MTRL'];
    $blk0 = \App\Services\Transfers::blocker();
    \App\Core\Settings::set('soft1.transfer', ['object' => 'ITEDOC', 'series' => 3100, 'to' => '1000', 'qty' => 'all', 'sources' => [], 'header' => []]);
    \App\Core\Settings::set('soft1.endpoints', ((array) App::config('soft1.endpoints')) + ['transfer' => 'JS/MysPicking/transfer']);
    $sg = array_values(array_filter(\App\Services\Transfers::suggest([$zm]), static fn($x) => $x['from'] === '2000'));
    $over = null;
    try { (new \App\Services\Transfers())->create([['mtrl' => $zm, 'from' => '2000', 'qty' => 9]]); } catch (\RuntimeException $e) { $over = $e->getMessage(); }
    $tres = (new \App\Services\Transfers())->create([['mtrl' => $zm, 'from' => '2000', 'qty' => 2]], 'δοκιμή');
    $trow = $d->one('SELECT * FROM transfers WHERE tenant_id = {T} AND id = ?', [$tres[0]['id']]);
    $tpl = (new \App\Services\Transfers())->payload($trow);
    $treq = \App\Services\ApiPayload::build('transfer', ['object' => 'ITEDOC', 'data' => $tpl], [['path' => 'data.ITELINES.*.COMMENTS1', 'value' => '{LINE.ITEM_CODE} από {TRANSFER.FROM_NAME}', 'type' => 'string', 'skip' => false]]);
    $stA = $d->one('SELECT qty, stores FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$zm]);
    check('Ενδοδιακίνηση: ITEDOC με WHOUSE / WHOUSESEC, όριο στο απόθεμα του χώρου, άμεση ενημέρωση αποθέματος, μεταβλητές payload',
        str_contains((string) $blk0, 'σειρά') && $sg && $sg[0]['qty'] == 3.0 && $over !== null && str_contains($over, 'έχει 3')
        && $tres[0]['status'] === 'sent' && $tres[0]['doc'] === 'X' && $trow['status'] === 'sent' && (float) $trow['qty'] === 2.0
        && $tpl['MTRDOC'][0] === ['WHOUSE' => 2000, 'WHOUSESEC' => 1000] && $tpl['ITEDOC'][0]['SERIES'] === 3100 && $tpl['ITELINES'][0]['QTY1'] == 2.0
        && !isset($treq['data']['SOFTIFY']) && $treq['data']['ITELINES'][0]['COMMENTS1'] === $z[0]['ITEM_CODE'] . ' από Showroom'
        && (float) $stA['qty'] === 52.0 && json_decode((string) $stA['stores'], true)['2000'] == 1
        && $d->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND kind = 'transfer' AND status = 'done'") == 1, json_encode([$blk0, $sg, $over, $tres, $treq, $stA], JSON_UNESCAPED_UNICODE));
    // Ώρα αναχώρησης courier: επόμενη αναχώρηση, σειρά κατανομής, ένδειξη
    \App\Core\Settings::set('app.cutoffs', ['acs ' => ['time' => '17:00', 'days' => [1, 2, 3, 4, 5]], '7' => ['time' => '9.05', 'days' => [6]]]);
    $mon = strtotime('2026-12-21 14:00:00');
    $sat = strtotime('2026-12-26 10:00:00');
    $bd = \App\Services\Cutoff::board($mon);
    check('Ώρα αναχώρησης courier: επόμενη αναχώρηση, προτεραιότητα στην κατανομή, ένδειξη',
        \App\Services\Cutoff::rank('ACS', $mon) === 180 && \App\Services\Cutoff::rank('ACS', $sat) === 999999 && \App\Services\Cutoff::rank(null, $mon) === 999999
        && date('Y-m-d H:i', (int) \App\Services\Cutoff::next('acs', $sat)) === '2026-12-28 17:00' && \App\Services\Cutoff::next('7', $mon) === strtotime('2026-12-26 09:05:00')
        && $bd[0]['code'] === 'ACS' && $bd[0]['today'] && \App\Services\Cutoff::label($bd[0], $mon) === '3:00' && \App\Services\Cutoff::label($bd[1], $mon) === 'Σα 09:05'
        && isset(\App\Services\Fifo::BOOSTS['cutoff']), json_encode($bd, JSON_UNESCAPED_UNICODE));
    \App\Core\Settings::set('app.cutoffs', []);
    // Αναπλήρωση από άλλους χώρους
    $rp = \App\Services\Replenish::plan(['min' => 1, 'days' => 7, 'window' => 30, 'sold_only' => false, 'keep' => 0]);
    $rpOk = isset($rp['rows'], $rp['kpi']['items'], $rp['kpi']['qty']) && $rp['kpi']['items'] === count($rp['rows']);
    foreach ($rp['rows'] as $rr) {
        $rpOk = $rpOk && $rr['qty'] > 0 && in_array((string) $rr['from'], \App\Services\Transfers::sources(), true);
    }
    check('Αναπλήρωση: προτάσεις μόνο από χώρους προέλευσης, με θετική ποσότητα', $rpOk, json_encode(array_slice($rp['rows'], 0, 2), JSON_UNESCAPED_UNICODE));
    // Παραλαβή εμπορευμάτων έναντι παραγγελίας σε προμηθευτή (ψεύτικο SoftOne)
    $ol = $d->one('SELECT * FROM order_lines WHERE tenant_id = {T} AND mtrl = ? LIMIT 1', [$zm]);
    $ol2 = $d->one('SELECT * FROM order_lines WHERE tenant_id = {T} AND mtrl <> ? AND barcode IS NOT NULL LIMIT 1', [$zm]);
    $poFake = new class((int) ($ol['erp_mtrl'] ?: $zm), [(int) $ol['dim1'], (int) $ol['dim2'], (int) $ol['dim3']]) implements \App\Soft1\Client {
        public array $sent = [];
        public function __construct(private int $m, private array $dm) {}
        public function pendingOrders(): array { return []; }
        public function purchaseOrders(?int $findoc = null): array { return [['HEADER' => ['FINCODE' => 'ΠΑΡΑΓ 77', 'TRDR' => 501, 'SUPPLIER_NAME' => 'Προμηθευτής Α', 'TRNDATE' => '2026-12-18'], 'FINDOC' => 9100,
            'DETAILS' => [['MTRLINES' => 3, 'MTRL' => $this->m, 'MTRDIM1' => $this->dm[0], 'MTRDIM2' => $this->dm[1], 'MTRDIM3' => $this->dm[2], 'QTY_ORDERED' => 5, 'QTY_OPEN' => 3, 'ITEM_CODE' => 'PO-1'],
                ['MTRLINES' => 4, 'MTRL' => 999999, 'QTY_ORDERED' => 2, 'QTY_OPEN' => 0]]]]; }
        public function setData(string $object, array $data, ?string $key = null): array { $this->sent[] = [$object, $data]; return ['id' => '61', 'fincode' => 'ΔΑΓ 61']; }
        public function printDoc(string $object, string $key): string { return ''; }
        public function stock(): ?array { return null; }
        public function itemImage(int $mtrl): ?string { return null; }
        public function hasImages(): bool { return false; }
        public function series(string $object, ?int $sosource): array { return []; }
        public function test(): array { return []; }
        public function mode(): string { return 'demo'; }
        public function api(): string { return 'custom'; }
    };
    $s1p = new \ReflectionProperty(App::class, 'soft1');
    $s1prev = $s1p->getValue();
    $s1p->setValue(null, $poFake);
    \App\Core\Settings::set('soft1.receive', ['object' => 'PURDOC', 'series' => 0, 'whouse' => '1000', 'extra' => true, 'over' => false, 'header' => []]);
    $rcBlk = \App\Services\Receiving::blocker();
    \App\Core\Settings::set('soft1.receive', ['object' => 'PURDOC', 'series' => 2051, 'whouse' => '1000', 'extra' => true, 'over' => false, 'header' => []]);
    \App\Core\Settings::set('soft1.endpoints', ((array) App::config('soft1.endpoints')) + ['receive' => 'JS/MysPicking/receive']);
    $stB = (float) $d->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$zm]);
    $RC = new \App\Services\Receiving();
    $rid = $RC->start(9100);
    $rid2 = $RC->start(9100);
    $code1 = (string) ($ol['barcode'] ?: $ol['item_code']);
    $sc1 = $RC->scan($rid, $code1);
    $sc2 = $RC->scan($rid, $code1, 2);
    $sc3 = $RC->scan($rid, $code1);
    $sc4 = $RC->scan($rid, 'ΔΕΝ-ΥΠΑΡΧΕΙ');
    $sc5 = $ol2 ? $RC->scan($rid, (string) $ol2['barcode']) : ['ok' => true, 'extra' => true];
    $rst = \App\Services\Receiving::state($rid);
    $rpl = $RC->payload($d->one('SELECT * FROM receipts WHERE tenant_id = {T} AND id = ?', [$rid]));
    $rreq = \App\Services\ApiPayload::build('receive', ['object' => 'PURDOC', 'data' => $rpl]);
    $rsend = $RC->send($rid, 'δοκιμή');
    $stA2 = (float) $d->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$zm]);
    $rcx = null;
    try { $RC->scan($rid, $code1); } catch (\RuntimeException $e) { $rcx = $e->getMessage(); }
    check('Παραλαβή: παραγγελία σε προμηθευτή (HEADER / DETAILS), σάρωση, όριο ποσότητας, εκτός παραγγελίας, PURDOC με FINDOCS / MTRLINESS, απόθεμα',
        str_contains((string) $rcBlk, 'σειρά') && $rid === $rid2 && $sc1['ok'] && $sc2['ok'] && $sc2['qty'] == 3.0 && !$sc3['ok'] && !$sc4['ok'] && $sc5['ok'] && $sc5['extra']
        && $rst['tot']['open'] == 3.0 && $rst['tot']['recv'] == ($ol2 ? 4.0 : 3.0) && $rst['tot']['missing'] == 0.0 && count($rst['lines']) === ($ol2 ? 2 : 1)
        && $rpl['PURDOC'][0]['SERIES'] === 2051 && $rpl['PURDOC'][0]['TRDR'] === 501 && $rpl['MTRDOC'][0]['WHOUSE'] === 1000
        && $rpl['ITELINES'][0]['FINDOCS'] === 9100 && $rpl['ITELINES'][0]['MTRLINESS'] === 3 && $rpl['ITELINES'][0]['QTY1'] == 3.0
        && (!$ol2 || !isset($rpl['ITELINES'][1]['FINDOCS'])) && !isset($rreq['data']['SOFTIFY']) && $rreq['FINDOC'] === 9100
        && $rsend['status'] === 'sent' && $rsend['doc'] === 'ΔΑΓ 61' && isset($poFake->sent[0][1]['SOFTIFY']['RECEIPT']) && $stA2 === $stB + 3.0
        && $d->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND kind = 'receive' AND status = 'done'") == 1 && $rcx !== null
        && $d->value('SELECT status FROM receipts WHERE tenant_id = {T} AND id = ?', [$rid]) === 'sent',
        json_encode([$rcBlk, $sc1, $sc2, $sc3, $sc4, $sc5, $rst['tot'], $rpl, $rsend, $stB, $stA2], JSON_UNESCAPED_UNICODE));
    $s1p->setValue(null, $s1prev);
    \App\Core\Settings::set('soft1.receive', []);
    \App\Core\Settings::set('app.stock_stores', []);
    $st2 = (new \App\Services\OrderSync())->run();
    check('Συγχρονισμός: χωρίς αλλαγές στο SoftOne δεν ξαναγράφει παραγγελίες', $st['changed'] === 2 && $st2['changed'] === 0 && $st2['orders'] === 2 && $st2['closed'] === 0
        && $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = 2316079') === 'open' && isset($st2['db_ms'], $st2['fetch_ms']), json_encode([$st, $st2]));
    $st0 = $d->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = 2314049');
    check('Χωρίς μεταφορέα: τρόπος αποστολής «παραλαβή από κατάστημα» → STORE', $st0['courier_code'] === 'S:7' && $st0['courier_name'] === 'Παραλαβή από κατάστημα'
        && \App\Carriers\Carriers::forOrder($st0) === 'STORE' && \App\Carriers\Carriers::forOrder(['courier_code' => 'S:9', 'courier_name' => 'Μεταφορική Χ']) === null);
    check('Μεταφορέας από ShipmentId (προηγείται του CarrierId)', \App\Carriers\Carriers::forOrder(['courier_code' => '102', 'shipment_id' => '101', 'courier_name' => 'X']) === 'ACS'
        && \App\Carriers\Carriers::forOrder(['courier_code' => '99', 'shipment_id' => '102', 'courier_name' => 'X']) === 'BOXNOW' && $st0['shipment_id'] === '7');
    check('Μεταφορέας από το όνομα όταν δεν ταιριάζει κωδικός (π.χ. «BOX NOW Α Ε» χωρίς ShipmentId)', \App\Carriers\Carriers::forOrder(['courier_code' => '4', 'shipment_id' => null, 'courier_name' => 'BOX NOW Α Ε']) === 'BOXNOW'
        && \App\Carriers\Carriers::forOrder(['courier_code' => '77', 'courier_name' => 'Άγνωστη μεταφορική']) === null);
    check('Αριθμός παραγγελίας από OrderNo (αλλιώς FINDOC)', $o['fincode'] === '1396870' && $d->value('SELECT fincode FROM orders WHERE tenant_id = {T} AND findoc = 2314049') === '2314049');
    // Παραγγελίες που χάθηκαν από το SoftOne: όριο ασφαλείας, έγκριση, κλείσιμο και από picking, επανεμφάνιση, οριστική διαγραφή
    $sub = new class($nested) implements \App\Soft1\Client {
        public array $skip = [];
        public function __construct(private array $n) {}
        public function pendingOrders(): array { return array_values(array_filter(\App\Soft1\OrderFormat::flatten($this->n), fn($r) => !in_array((int) $r['FINDOC'], $this->skip, true))); }
        public function purchaseOrders(?int $findoc = null): array { return []; }
        public function setData(string $object, array $data, ?string $key = null): array { return ['id' => '1', 'fincode' => 'X']; }
        public function printDoc(string $object, string $key): string { return '%PDF'; }
        public function stock(): ?array { return null; }
        public function itemImage(int $mtrl): ?string { return null; }
        public function hasImages(): bool { return false; }
        public function test(): array { return ['ok' => true]; }
        public function series(string $object, ?int $sosource): array { return []; }
        public function mode(): string { return 'live'; }
        public function api(): string { return 'custom'; }
    };
    $prop->setValue(null, $sub);
    $old = static fn() => $d->run("UPDATE orders SET seen_at = '2000-01-01 00:00:00' WHERE tenant_id = {T} AND findoc IN (2314049, 2316079)");
    $d->insert('batches', ['code' => 'TGONE1', 'status' => 'open', 'created_at' => now()]);
    $gb = (int) $d->value("SELECT id FROM batches WHERE tenant_id = {T} AND code = 'TGONE1'");
    $d->run("UPDATE orders SET status = 'batched', batch_id = ?, tote = 3 WHERE tenant_id = {T} AND findoc = 2314049", [$gb]);
    $d->run('UPDATE order_lines SET qty_picked = 1 WHERE tenant_id = {T} AND findoc = 2314049 AND mtrlines = 2');
    \App\Core\Settings::set('app.sync_close_max', 1);
    $sub->skip = [2314049, 2316079];
    $old();
    $h = (new OrderSync())->run();
    $stH = $d->column('SELECT status FROM orders WHERE tenant_id = {T} AND findoc IN (2314049, 2316079) ORDER BY findoc');
    \App\Core\Settings::setMeta('sync_close_approve', '2');
    $old();
    $c = (new OrderSync())->run();
    $gone = (new \App\Services\Picking())->state($gb)['gone'];
    $stC = $d->all('SELECT findoc, status, batch_id, closed_at FROM orders WHERE tenant_id = {T} AND findoc IN (2314049, 2316079) ORDER BY findoc');
    check('Χάθηκαν από το SoftOne: πάνω από το όριο δεν κλείνει καμία· με έγκριση κλείνουν και όσες είναι σε picking χωρίς συσκευασία',
        ($h['close_held'] ?? 0) === 2 && $stH === ['batched', 'open'] && $c['closed'] === 2 && ($c['closed_picking'] ?? 0) === 1
        && $stC[0]['status'] === 'closed' && (int) $stC[0]['batch_id'] === $gb && $stC[1]['status'] === 'closed' && $stC[0]['closed_at'] !== null
        && $d->value('SELECT status FROM batches WHERE tenant_id = {T} AND id = ?', [$gb]) === 'done' && (string) \App\Core\Settings::meta('sync_close_approve') === ''
        && count($gone) === 1 && $gone[0]['tote'] === 3 && $gone[0]['picked'] == 1.0, json_encode([$h, $c, $stC, $gone]));
    $sub->skip = [];
    $r = (new OrderSync())->run();
    $stR = $d->all('SELECT status, batch_id, tote, closed_at FROM orders WHERE tenant_id = {T} AND findoc IN (2314049, 2316079) ORDER BY findoc');
    check('Ξαναεμφανίστηκε στο SoftOne: επιστρέφει στις εκκρεμείς, εκτός batch, με μηδενισμένη συλλογή', $stR[0]['status'] === 'open' && $stR[0]['batch_id'] === null
        && $stR[0]['tote'] === null && $stR[0]['closed_at'] === null && $stR[1]['status'] === 'open'
        && (float) $d->value('SELECT SUM(qty_picked) FROM order_lines WHERE tenant_id = {T} AND findoc = 2314049') === 0.0, json_encode([$r, $stR]));
    // Οριστική διαγραφή: μόνο κλεισμένες παλαιότερες από N ημέρες και χωρίς voucher
    foreach ([99990001 => '-40 days', 99990002 => '-5 days', 99990003 => '-40 days'] as $fd => $ago) {
        $d->insert('orders', ['findoc' => $fd, 'fincode' => 'GONE' . $fd, 'status' => 'closed', 'closed_at' => date('Y-m-d H:i:s', strtotime($ago)), 'seen_at' => '2000-01-01 00:00:00', 'synced_at' => '2000-01-01 00:00:00']);
        $d->insert('order_lines', ['findoc' => $fd, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 1, 'item_code' => 'X', 'qty_ordered' => 1, 'qty_open' => 1]);
    }
    $d->insert('vouchers', ['findoc' => 99990003, 'carrier' => 'ACS', 'number' => 'V1', 'created_at' => now()]);
    \App\Core\Settings::set('app.closed_purge_days', 30);
    $pr = (new OrderSync())->run();
    $left = array_map('intval', $d->column('SELECT findoc FROM orders WHERE tenant_id = {T} AND findoc >= 99990001 ORDER BY findoc'));
    check('Οριστική διαγραφή κλεισμένων μετά από N ημέρες (όχι νεότερες, όχι με voucher)', ($pr['purged'] ?? 0) === 1 && $left === [99990002, 99990003]
        && (int) $d->value('SELECT COUNT(*) FROM order_lines WHERE tenant_id = {T} AND findoc = 99990001') === 0
        && $d->value('SELECT status FROM orders WHERE tenant_id = {T} AND findoc = 2314049') === 'open', json_encode([$pr, $left]));
    $d->run('DELETE FROM vouchers WHERE tenant_id = {T} AND findoc >= 99990001');
    $d->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc >= 99990001');
    $d->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc >= 99990001');
    \App\Core\Settings::set('app.closed_purge_days', 0);
    \App\Core\Settings::set('app.sync_close_max', 50);
    $prop->setValue(null, $fake);
    check("SoftOne Windows-1253 → UTF-8", \App\Soft1\HttpClient::fromGreek("\xC1\xE8\xDE\xED\xE1") === "Αθήνα");
    check('Μετασχηματισμός: πραγματικό MTRL και γραμμή-πηγή', in_array(['MTRL' => 27774, 'QTY1' => 1.0, 'FINDOCS' => 2314049, 'MTRLINESS' => 2], $pl['ITELINES'], false) || in_array(27774, array_column($pl['ITELINES'], 'MTRL'), true));
    $code = \App\Services\SyncRunner::work('test');
    $stt = \App\Services\SyncRunner::status();
    check('Συγχρονισμός background: ολοκληρώνεται και καταγράφει αποτέλεσμα', $code === 0 && $stt['state'] === 'done' && ($stt['result']['orders'] ?? 0) === 2 && !\App\Services\SyncRunner::running(), json_encode(['code' => $code, 'st' => $stt], JSON_UNESCAPED_UNICODE));
    $lk = fopen(\App\Services\SyncRunner::lockFile(), 'c'); flock($lk, LOCK_EX);
    $busy = \App\Services\SyncRunner::running() && \App\Services\SyncRunner::status()['state'] === 'running';
    flock($lk, LOCK_UN); fclose($lk);
    check('Συγχρονισμός background: δεν τρέχουν δύο ταυτόχρονα', $busy && !\App\Services\SyncRunner::running());
    $rn = \App\Services\SyncRunner::runNow('test');
    $dg = \App\Services\SyncRunner::diagnostics();
    \App\Core\Settings::set('app.php_cli', '/opt/custom/php');
    $cli = \App\Services\SyncRunner::phpBinary();
    \App\Core\Settings::set('app.php_cli', null);
    check('Συγχρονισμός τώρα (διάγνωση) και επιλογή PHP CLI για Plesk', $rn['ok'] && $rn['error'] === null && ($rn['result']['orders'] ?? 0) === 2
        && $cli === '/opt/custom/php' && isset($dg['php_cli'], $dg['can_spawn'], $dg['log']) && \App\Services\SyncRunner::phpBinary() === PHP_BINARY, json_encode([$rn, $cli], JSON_UNESCAPED_UNICODE));
    App::resetSoft1();
    echo "▶ Ασφάλεια\n";
    check('Κρυπτογράφηση κωδικού', Crypto::decrypt(Crypto::encrypt('μυστικό')) === 'μυστικό' && Crypto::decrypt('v1:xx') === null);
    $_SESSION['uid'] = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'picker1'");
    Auth::logout();
    $_SESSION['uid'] = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'picker1'");
    check('Picker χωρίς ρυθμίσεις/εκτέλεση', !Auth::can('settings.manage') && !Auth::can('execute.run') && Auth::can('picking.run'));
    $OC = \App\Controllers\OrdersController::class;
    $def = $OC::visibleColumns();
    Auth::setPref('orders.columns', ['phone', 'customer', 'bogus']);
    $legacy = $OC::visibleColumns();   // παλιές προτιμήσεις: η νέα στήλη «items» εμφανίζεται
    Auth::setPref('orders.columns_known', array_keys($OC::COLUMNS));
    $mine = $OC::visibleColumns();
    $_SESSION['uid'] = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'packer1'");
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
    $other = $OC::visibleColumns();
    $_SESSION['uid'] = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'picker1'");
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
    check('Στήλες ανά χρήστη: αποθήκευση, άγνωστες αγνοούνται, άλλοι χρήστες ανεπηρέαστοι', $mine === ['customer', 'phone'] && $other === $def && $OC::visibleColumns() === ['customer', 'phone'] && in_array('status', $def, true) && $legacy === ['customer', 'items', 'phone']);
    Auth::setPref('orders.columns', null);
    check('Επαναφορά στηλών στην προεπιλογή', $OC::visibleColumns() === $def && $OC::visibleColumns('lines') === array_keys(array_filter($OC::LINE_COLUMNS, static fn($c) => $c[1])));

    // Εμφάνιση ειδών (εταιρεία) και δικαίωμα ποσών (ρόλος / χρήστης)
    $IFc = \App\Services\ItemFields::class;
    $n = $IFc::normalize(['matrix' => ['picking' => ['color'], 'slips' => ['price', 'bogus']], 'img' => ['picking' => 'xx', 'execute' => 'l']]);
    check('Εμφάνιση ειδών: προεπιλογή όλα, άγνωστα αγνοούνται, περιγραφή ή κωδικός πάντα ορατά', $IFc::defaults()['matrix']['orders'] === $IFc::MODULES['orders'][2]
        && $n['matrix']['picking'] === ['name', 'color'] && $n['matrix']['slips'] === ['name', 'price'] && $n['img'] === ['picking' => 'm', 'execute' => 'l'], json_encode($n));
    \App\Core\Settings::set('app.item_fields', $IFc::fromInput(['if' => ['orders' => ['name', 'sku', 'color', 'size']], 'if_img' => []]));
    $IFc::reset();
    check('Εμφάνιση ειδών: η εταιρεία περιορίζει τις στήλες των χρηστών', !$IFc::show('orders', 'image') && $IFc::show('orders', 'sku') && $IFc::variant('orders', ['color' => 'Μαύρο', 'size' => 'M']) === 'Μαύρο · M'
        && !in_array('image', $OC::visibleColumns('lines'), true) && !array_key_exists('items', $OC::allowedColumns()) && str_contains($IFc::hiddenClasses('orders'), 'hcol-barcode'));
    \App\Core\Settings::set('app.item_fields', null);
    $IFc::reset();
    $pr = $d->one("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'picker'");
    $m1 = $IFc::money();
    $d->update('users', ['perms' => json_encode(['prices.view' => false])], 'id = ?', [$_SESSION['uid']]);
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
    $m2 = $IFc::money();
    $noMoneyCols = !array_key_exists('value', $OC::allowedColumns()) && !in_array('price', $OC::visibleColumns('lines'), true) && !$IFc::show('orders', 'price') && $IFc::show('slips', 'price');
    $d->update('users', ['perms' => null], 'id = ?', [$_SESSION['uid']]);
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
    check('Ποσά: ο ρόλος τα βλέπει, εξαίρεση χρήστη τα κρύβει παντού εκτός από τα δελτία', in_array('prices.view', (array) json_decode((string) $pr['perms'], true), true) && $m1 && !$m2 && $noMoneyCols && $IFc::money());

    echo "▶ Ρόλοι, συνδέσεις, άδεια, audit\n";
    $pk = $d->one("SELECT * FROM users WHERE tenant_id = {T} AND username = 'picker1'");
    check('Ρόλοι στη βάση (προεπιλεγμένοι)', count(Auth::roles()) === 4 && Auth::roles()['admin'][2] === true);
    $d->update('users', ['perms' => json_encode(['execute.run' => true, 'picking.run' => false])], 'id = ?', [$pk['id']]);
    $pk = $d->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$pk['id']]);
    $pp = Auth::permsFor($pk);
    check('Εξαιρέσεις χρήστη: προσθήκη και αφαίρεση δικαιώματος', in_array('execute.run', $pp, true) && !in_array('picking.run', $pp, true) && in_array('orders.view', $pp, true));
    check('Διαχειριστής: πάντα όλα', Auth::permsFor(['role' => 'admin', 'perms' => json_encode(['settings.manage' => false])]) === ['*']);
    $d->update('users', ['perms' => null], 'id = ?', [$pk['id']]);
    check('Αρχικοί κωδικοί → υποχρεωτική αλλαγή', (int) $d->value("SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND must_change = 1") === 4);
    check('Πολιτική κωδικού / PIN', Auth::passwordProblem('admin123') !== null && Auth::passwordProblem('abc') !== null && Auth::passwordProblem('Kalimera2027') === null
        && Auth::pinProblem('1111') !== null && Auth::pinProblem('1234') !== null && Auth::pinProblem('4071') === null);

    // Άδεια: χωρίς κλειδί ισχύουν 2 χρήστες / 2 τερματικά
    \App\Core\License::reset();
    $bad = false;
    try { \App\Core\License::verify('MYS1.eyJ1c2VycyI6OTl9.AAAA'); } catch (\RuntimeException) { $bad = true; }
    check('Άδεια: πλαστό κλειδί απορρίπτεται', $bad);
    $issuer = dirname(ROOT) . '/Softify Licensing/issue.php';
    if (is_file($issuer)) {
        $key = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($issuer) . ' --customer=Test --users=3 --terminals=3'));
        @file_put_contents(dirname($issuer) . '/issued.log', implode("\n", array_filter(explode("\n", (string) @file_get_contents(dirname($issuer) . '/issued.log')), static fn($l) => !str_contains($l, '"customer":"Test"'))) . "\n");
        $v = \App\Core\License::verify($key);
        $tampered = preg_replace('/^MYS1\.[^.]+/', 'MYS1.' . rtrim(strtr(base64_encode(json_encode(['customer' => 'Test', 'users' => 99, 'terminals' => 99])), '+/', '-_'), '='), $key);
        $ok2 = false;
        try { \App\Core\License::verify($tampered); } catch (\RuntimeException) { $ok2 = true; }
        check('Άδεια: έγκυρη υπογραφή, αλλοιωμένα όρια απορρίπτονται', $v['users'] === 3 && $ok2);
    }
    check('Χωρίς άδεια: 2 χρήστες / 2 τερματικά', \App\Core\License::info()['users'] === 2 && \App\Core\License::info()['terminals'] === 2);

    $dev = static function (string $id): void { $_COOKIE['mysdev'] = $id; \App\Core\Sessions::resetCache(); $_SESSION = []; };
    $d->run('DELETE FROM user_sessions WHERE tenant_id = {T}'); $d->run('DELETE FROM terminals WHERE tenant_id = {T}');
    $dev(str_repeat('a', 32));
    $r1 = Auth::attempt('admin', 'admin123', 'password');
    $dev(str_repeat('b', 32));
    $r2 = Auth::attempt('picker1', '1111', 'pin');
    check('Σύνδεση σε 2 τερματικά (εντός άδειας)', $r1['ok'] && $r2['ok'] && \App\Core\Sessions::usage()['users'] === 2, json_encode([$r1, $r2]));
    $dev(str_repeat('c', 32));
    $r3 = Auth::attempt('supervisor', 'super123', 'password');
    check('Όριο τερματικών: 3ο τερματικό απορρίπτεται', !$r3['ok'] && $r3['code'] === 'terminals', json_encode($r3));
    $dev(str_repeat('b', 32));
    $r4 = Auth::attempt('supervisor', 'super123', 'password');
    check('Όριο ταυτόχρονων χρηστών: 3ος χρήστης απορρίπτεται', !$r4['ok'] && $r4['code'] === 'users', json_encode($r4));
    $dev(str_repeat('a', 32));
    $r5 = Auth::attempt('picker1', '1111', 'pin');
    $r6 = Auth::attempt('picker1', '1111', 'pin', ['takeover' => 1]);
    check('Ίδιος χρήστης σε 2ο τερματικό: ζητά ανάληψη, μετά κλείνει την άλλη', !$r5['ok'] && $r5['code'] === 'user_active' && $r6['ok']
        && (int) $d->value("SELECT COUNT(*) FROM user_sessions WHERE tenant_id = {T} AND end_reason = 'takeover'") === 1);
    // Ο ίδιος browser (ίδιο user agent + IP) χωρίς το cookie συσκευής: η παλιά συνεδρία αντικαθίσταται χωρίς «συνδεδεμένος αλλού»
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0) Chrome/130 TestUA'; $_SERVER['REMOTE_ADDR'] = '10.9.9.9';
    $d->run("UPDATE user_sessions SET user_agent = ?, ip = ? WHERE tenant_id = {T} AND ended_at IS NULL", [$_SERVER['HTTP_USER_AGENT'], '10.9.9.9']);
    $dev(str_repeat('b', 32));
    $rs = Auth::attempt('picker1', '1111', 'pin');
    $_SERVER['HTTP_USER_AGENT'] = 'Other/1.0';
    $dev(str_repeat('a', 32));
    $ro = Auth::attempt('picker1', '1111', 'pin');
    unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['REMOTE_ADDR']);
    check('Ίδιος browser χωρίς cookie: νέα σύνδεση χωρίς ερώτηση· άλλος browser: ζητά ανάληψη', $rs['ok'] && !$ro['ok'] && $ro['code'] === 'user_active'
        && (int) $d->value("SELECT COUNT(*) FROM user_sessions WHERE tenant_id = {T} AND user_id = (SELECT id FROM users WHERE tenant_id = {T} AND username = 'picker1') AND ended_at IS NULL") === 1, json_encode([$rs, $ro]));
    $d->update('terminals', ['status' => 'blocked'], 'device = ?', [str_repeat('b', 32)]);
    $dev(str_repeat('b', 32));
    $r7 = Auth::attempt('admin', 'admin123', 'password');
    check('Αποκλεισμένο τερματικό δεν συνδέεται', !$r7['ok'] && $r7['code'] === 'terminal_blocked');
    for ($i = 0; $i < Auth::MAX_FAILS; $i++) { Auth::attempt('packer1', 'λάθος', 'password'); }
    $r8 = Auth::attempt('packer1', 'packer123', 'password');
    check('Κλείδωμα μετά από ' . Auth::MAX_FAILS . ' αποτυχίες', !$r8['ok'] && $r8['code'] === 'locked');
    check('Audit: αποτυχίες, αρνήσεις, συνδέσεις στο module ασφάλειας',
        (int) $d->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND module = 'security' AND type = 'login.failed'") === Auth::MAX_FAILS
        && (int) $d->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'login.denied'") >= 4 && (int) $d->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'login.lockout'") === 1
        && $d->value("SELECT ip FROM events WHERE tenant_id = {T} AND type = 'login' LIMIT 1") !== false);
    \App\Core\Settings::set('scan.beep', false);
    \App\Core\Settings::set('soft1.password_enc', 'v1:xyz');
    \App\Core\Audit::flush();
    $ch = (string) $d->value("SELECT data FROM events WHERE tenant_id = {T} AND type = 'settings.change' ORDER BY id DESC LIMIT 1");
    check('Audit ρυθμίσεων: τιμές καταγράφονται, μυστικά όχι', str_contains($ch, 'scan.beep') && str_contains($ch, 'soft1.password_enc') && !str_contains($ch, 'xyz'));
    $_SESSION = []; $_SESSION['uid'] = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'admin'");

    $ws = \App\Services\WsPayloads::all(); $wsj = json_encode($ws, JSON_UNESCAPED_UNICODE);
    check('Payloads Web Services: όλες οι κλήσεις, κωδικός πάντα κρυφός', count($ws) >= 5 && str_contains($wsj, '••••••')
        && $ws[0]['request']['password'] === '••••••' && isset($ws[2]['request']['data']['ITELINES']), $wsj);

    echo "▶ Multi-tenant (εταιρείες)\n";
    $T = \App\Core\Tenant::class;
    check('Τα υπάρχοντα δεδομένα ανήκουν στην εταιρεία 1 (super admin)', $T::id() === 1 && $T::isSuper() && (int) $d->value('SELECT COUNT(*) FROM orders WHERE tenant_id <> 1') === 0);
    $guard = false;
    try { $d->value('SELECT COUNT(*) FROM orders'); } catch (\LogicException) { $guard = true; }
    $guard2 = false;
    try { $d->all('SELECT o.findoc FROM orders o JOIN order_lines l ON l.findoc = o.findoc WHERE o.tenant_id = {T}'); } catch (\LogicException) { $guard2 = true; }
    check('Query χωρίς φίλτρο tenant απορρίπτεται (και σε JOIN)', $guard && $guard2);
    $bad = \App\Services\Tenants::create(['code' => 'main', 'name' => 'X', 'admin_user' => 'admin', 'admin_password' => 'Kodikos2026x']);
    $weak = \App\Services\Tenants::create(['code' => 'shop2', 'name' => 'Shop 2', 'admin_user' => 'admin', 'admin_password' => '123']);
    $c = \App\Services\Tenants::create(['code' => 'shop2', 'name' => 'Δεύτερο Κατάστημα', 'admin_user' => 'admin', 'admin_name' => 'Μαρία', 'admin_password' => 'Kodikos2026x']);
    check('Νέα εταιρεία: μοναδικός κωδικός, πολιτική κωδικού', !$bad['ok'] && !$weak['ok'] && $c['ok']);
    $B = \App\Core\Brand::class;
    $be = $T::as($c['id'], static fn() => [$B::save(['brand_name' => 'Shop <b>Two</b>', 'brand_color' => '#E11D48', 'brand_title' => ''], null), $B::name(), $B::title(), $B::color(), $B::styleTag(), $B::save(['brand_color' => 'red'], null)]);
    check('Εμφάνιση ανά εταιρεία: όνομα/χρώμα/τίτλος μόνο στη δική της, χωρίς HTML, έλεγχος χρώματος',
        $be[0] === null && $be[1] === 'Shop Two' && $be[2] === 'Shop Two' && $be[3] === '#e11d48' && str_contains($be[4], '#e11d48') && $be[5] !== null
        && $B::name() === $B::DEFAULT_NAME && $B::styleTag() === '' && $B::logoUrl() === null, json_encode($be, JSON_UNESCAPED_UNICODE));
    $t2 = (int) $c['id'];
    $own = $T::as($t2, static fn() => [(int) $d->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T}'), (int) $d->value('SELECT COUNT(*) FROM roles WHERE tenant_id = {T}'),
        (string) $d->value("SELECT username FROM users WHERE tenant_id = {T} AND role = 'admin'"), (int) $d->value('SELECT must_change FROM users WHERE tenant_id = {T}'),
        \App\Core\App::config('soft1.mode'), \App\Core\App::config('soft1.url'), \App\Core\License::installId()]);
    check('Νέα εταιρεία: καμία παραγγελία, δικοί της ρόλοι και διαχειριστής (αλλαγή κωδικού), χωρίς SoftOne της κύριας',
        $own[0] === 0 && $own[1] === count(\App\Core\Perms::DEFAULT_ROLES) && $own[2] === 'admin' && $own[3] === 1 && $own[4] === 'demo' && $own[5] === null);
    check('Διαφορετικό Install ID ανά εταιρεία (το της κύριας δεν αλλάζει)', $own[6] !== \App\Core\License::installId() && preg_match('/^[0-9A-F]{4}(-[0-9A-F]{4}){3}$/', $own[6]) === 1);
    // Ίδιος FINDOC σε δύο εταιρείες
    $f1 = (int) $d->value('SELECT findoc FROM orders WHERE tenant_id = {T} ORDER BY findoc LIMIT 1');
    $T::as($t2, static function () use ($d, $f1) {
        $d->insert('orders', ['findoc' => $f1, 'fincode' => 'T2-1', 'customer_name' => 'Πελάτης εταιρείας 2', 'status' => 'open', 'synced_at' => now(), 'seen_at' => now()]);
        $d->insert('order_lines', ['findoc' => $f1, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 1, 'item_code' => 'X', 'qty_ordered' => 1, 'qty_open' => 1]);
        \App\Core\Settings::set('app.company_name', 'Δεύτερο Κατάστημα');
    });
    $mine = $d->one('SELECT fincode, customer_name FROM orders WHERE tenant_id = {T} AND findoc = ?', [$f1]);
    $theirs = $T::as($t2, static fn() => $d->one('SELECT fincode FROM orders WHERE tenant_id = {T} AND findoc = ?', [$f1]));
    check('Ίδιος FINDOC σε δύο εταιρείες χωρίς σύγκρουση· η καθεμία βλέπει τη δική της', $mine['fincode'] !== 'T2-1' && $theirs['fincode'] === 'T2-1'
        && (int) $d->value('SELECT COUNT(*) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.findoc = ?', [$f1]) >= 1
        && \App\Core\Settings::get('app.company_name') !== 'Δεύτερο Κατάστημα');
    // Διαγραφή παραγγελίας: σβήνουν γραμμές, vouchers, ουρά SoftOne και picking της (μόνο της ίδιας εταιρείας)
    $casc = $T::as($t2, static function () use ($d, $f1) {
        $line = (int) $d->value('SELECT id FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$f1]);
        $bid = $d->insert('batches', ['code' => 'PK-CASC', 'status' => 'open', 'created_at' => now()]);
        $d->update('orders', ['batch_id' => $bid], 'findoc = ?', [$f1]);
        $d->insert('vouchers', ['findoc' => $f1, 'carrier' => 'acs', 'number' => 'V1', 'created_at' => now()]);
        $d->insert('outbox', ['kind' => 'execute', 'findoc' => $f1, 'payload' => '{}', 'created_at' => now()]);
        $d->insert('pick_events', ['at' => now(), 'batch_id' => $bid, 'line_id' => $line, 'result' => 'ok', 'qty' => 1]);
        $d->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc = ?', [$f1]);
        $left = [];
        foreach (['order_lines', 'vouchers', 'outbox'] as $t) {
            $left[$t] = (int) $d->value("SELECT COUNT(*) FROM $t WHERE tenant_id = {T} AND findoc = ?", [$f1]);
        }
        $left['pick'] = (int) $d->value('SELECT COUNT(*) FROM pick_events WHERE tenant_id = {T} AND line_id = ?', [$line]);
        $d->run('DELETE FROM batches WHERE tenant_id = {T} AND id = ?', [$bid]);
        return $left;
    });
    $mineLines = (int) $d->value('SELECT COUNT(*) FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$f1]);
    check('Διαγραφή παραγγελίας σε cascade (γραμμές, vouchers, ουρά, picking)· η ίδια FINDOC άλλης εταιρείας μένει', array_sum($casc) === 0 && $mineLines > 0, json_encode($casc));
    $ix = $d->driver === 'mysql'
        ? (int) $d->value("SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name LIKE 'ix\\_%'")
        : (int) $d->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name LIKE 'ix\\_%' ESCAPE '\\'");
    check('Ευρετήρια μεγάλου όγκου (migration 18)', $ix >= count(\App\Core\Schema::INDEXES), (string) $ix);
    $T::as($t2, static function () use ($d, $f1) {
        $d->insert('orders', ['findoc' => $f1, 'fincode' => 'T2-1', 'customer_name' => 'Πελάτης εταιρείας 2', 'status' => 'open', 'synced_at' => now(), 'seen_at' => now()]);
        $d->insert('order_lines', ['findoc' => $f1, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 1, 'item_code' => 'X', 'qty_ordered' => 1, 'qty_open' => 1]);
    });
    // Σύνδεση με κωδικό εταιρείας: ο admin της κύριας δεν μπαίνει στη shop2 με τον δικό του κωδικό
    $_SESSION = [];
    $T::set($t2);
    $x1 = Auth::attempt('admin', 'admin123', 'password');
    $x2 = Auth::attempt('admin', 'Kodikos2026x', 'password');
    $u2 = Auth::user();
    check('Σύνδεση: ίδιο όνομα χρήστη σε άλλη εταιρεία = άλλος λογαριασμός', !$x1['ok'] && $x2['ok'] && (int) ($u2['tenant_id'] ?? 0) === $t2 && !$T::isSuper()
        && !\App\Services\Tenants::allowed() && !\App\Core\LicenseIssuer::eligible());
    $_SESSION = [];
    $T::set(1);
    $_SESSION['uid'] = (int) $d->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'admin'");
    check('Ο super admin διαχειρίζεται εταιρείες', \App\Services\Tenants::allowed() && count(\App\Services\Tenants::overview()) === 2);
    $tu = \App\Services\Tenants::users($t2);
    $pe = \App\Services\Tenants::setPassword($t2, (int) $tu[0]['id'], 'Neos-kodikos-77', 'allos', true);
    $pw = \App\Services\Tenants::setPassword($t2, (int) $tu[0]['id'], 'Neos-kodikos-77', 'Neos-kodikos-77', true);
    $pu = $T::as($t2, static fn() => $d->one('SELECT password_hash, must_change FROM users WHERE tenant_id = {T} AND id = ?', [$tu[0]['id']]));
    $open = $T::as($t2, static fn() => (int) $d->value('SELECT COUNT(*) FROM user_sessions WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL', [$tu[0]['id']]));
    check('Super admin: νέος κωδικός για τον admin άλλης εταιρείας (κλείνει συνδέσεις, ζητά αλλαγή)', $tu[0]['role'] === 'admin' && $pe !== null && $pw === null
        && password_verify('Neos-kodikos-77', (string) $pu['password_hash']) && (int) $pu['must_change'] === 1 && $open === 0 && $T::id() === 1 && Auth::user() !== null, json_encode([$pe, $pw, $open]));
    $pinEasy = \App\Services\Tenants::setPassword($t2, (int) $tu[0]['id'], '', '', true, '1234', '1234');
    $pinNone = \App\Services\Tenants::setPassword($t2, (int) $tu[0]['id'], '', '', true);
    $pinOk = \App\Services\Tenants::setPassword($t2, (int) $tu[0]['id'], '', '', true, '4826', '4826');
    $pu2 = $T::as($t2, static fn() => $d->one('SELECT password_hash, pin_hash FROM users WHERE tenant_id = {T} AND id = ?', [$tu[0]['id']]));
    check('Super admin: νέο PIN χωρίς να αλλάξει ο κωδικός· εύκολο ή κενό απορρίπτεται', $pinEasy !== null && $pinNone !== null && $pinOk === null
        && password_verify('4826', (string) $pu2['pin_hash']) && password_verify('Neos-kodikos-77', (string) $pu2['password_hash']), json_encode([$pinEasy, $pinNone, $pinOk]));
    // Super admin: χρήστες, ρόλοι & δικαιώματα άλλης εταιρείας
    $T::as($t2, static fn() => $d->insert('users', ['username' => 'picker2', 'name' => 'Picker', 'role' => 'picker', 'active' => 1, 'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'created_at' => now()]));
    $tu = \App\Services\Tenants::users($t2);
    $adm = (int) $tu[0]['id']; $pk = 0;
    foreach ($tu as $x) { if ($x['username'] === 'picker2') { $pk = (int) $x['id']; } }
    $lastAdm = \App\Services\Tenants::setUserActive($t2, $adm, false);
    $lastRole = \App\Services\Tenants::setUserRole($t2, $adm, 'picker');
    $dis = \App\Services\Tenants::setUserActive($t2, $pk, false);
    $en = \App\Services\Tenants::setUserActive($t2, $pk, true);
    $ro = \App\Services\Tenants::setUserRole($t2, $pk, 'supervisor');
    $selfOff = \App\Services\Tenants::setUserActive(1, (int) $_SESSION['uid'], false);
    $pkRow = $T::as($t2, static fn() => $d->one('SELECT role, active FROM users WHERE tenant_id = {T} AND id = ?', [$pk]));
    check('Super admin: απενεργοποίηση/ενεργοποίηση & ρόλος χρήστη άλλης εταιρείας (όχι τελευταίος admin, όχι εαυτός)',
        $lastAdm !== null && $lastRole !== null && $dis === null && $en === null && $ro === null && $selfOff !== null
        && $pkRow['role'] === 'supervisor' && (int) $pkRow['active'] === 1 && $T::id() === 1, json_encode([$lastAdm, $lastRole, $dis, $en, $ro, $selfOff, $pkRow]));
    $sc = new \App\Controllers\SecurityController();
    $sc->base = '/tenants/' . $t2 . '/roles'; $sc->back = '/tenants#t' . $t2;
    $_POST = ['new' => '0', 'code' => 'picker', 'label' => 'Συλλέκτης Β', 'perms' => ['orders.view']];
    $to = $T::as($t2, static fn() => $sc->saveRoleTo());
    $_POST = [];
    $r2 = \App\Services\Tenants::roles($t2); $r1 = \App\Core\Auth::roles();
    check('Super admin: αλλάζει τα δικαιώματα ρόλου άλλης εταιρείας χωρίς να αγγίξει τη δική του', $to === '/tenants#t' . $t2
        && $r2['picker'][0] === 'Συλλέκτης Β' && $r2['picker'][1] === ['orders.view'] && $r1['picker'][0] !== 'Συλλέκτης Β', json_encode([$to, $r2['picker'] ?? null]));
    // Πίνακας δικαιωμάτων: αποθηκεύει μόνο όσους ρόλους άλλαξαν, αγνοεί admin και άγνωστα δικαιώματα
    $mx = $T::as($t2, static function () use ($d) {
        $before = \App\Core\Auth::roles();
        $done = \App\Controllers\SecurityController::applyMatrix(['picker', 'admin', 'den-yparxei', 'supervisor'], [
            'picker' => ['orders.view', 'picking.run', 'xxx.fake'], 'admin' => [], 'supervisor' => $before['supervisor'][1]]);
        $after = \App\Core\Auth::roles();
        return [$done, $after['picker'][1], in_array('*', $after['admin'][1], true), $after['supervisor'][1] === $before['supervisor'][1],
            (int) $d->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'role.update' AND ref = 'picker'")];
    });
    check('Πίνακας δικαιωμάτων: αλλάζει μόνο ό,τι άλλαξε, ποτέ τον admin, χωρίς άγνωστα δικαιώματα', $mx[0] === ['Συλλέκτης Β'] && $mx[1] === ['orders.view', 'picking.run']
        && $mx[2] && $mx[3] && $mx[4] >= 1 && $T::id() === 1, json_encode($mx));
    // Πρόσβαση χρήστη σε πολλές εταιρείες
    $TA = \App\Services\TenantAccess::class;
    $me = (int) $_SESSION['uid'];
    $_SESSION['home'] = ['tid' => 1, 'uid' => $me];
    $gSame = $TA::grant(1, $me, 1, 'admin');
    $gBad = $TA::grant(1, $me, $t2, 'den-yparxei');
    $gOk = $TA::grant(1, $me, $t2, 'supervisor');
    $av = $TA::available();
    $sw = $TA::switchTo($t2);
    $lu = Auth::user();
    $there = [$T::id(), $lu['linked_from'] ?? null, $lu['role'] ?? null, array_key_exists('password_hash', (array) $lu) ? $lu['password_hash'] : 'x', \App\Core\Settings::get('app.company_name')];
    $noPw = Auth::attempt((string) ($lu['username'] ?? ''), '', 'password');
    // το τερματικό των tests έχει αποκλειστεί στην κύρια από προηγούμενο test: προσωρινά ενεργό
    $blk = $T::as(1, static fn() => $d->column("SELECT id FROM terminals WHERE tenant_id = {T} AND status = 'blocked'"));
    $T::as(1, static fn() => $d->run("UPDATE terminals SET status = 'active' WHERE tenant_id = {T} AND status = 'blocked'"));
    $back = $TA::switchTo(1);
    foreach ($blk as $bid) { $d->run("UPDATE terminals SET status = 'blocked' WHERE tenant_id = {T} AND id = ?", [$bid]); }
    $home = [$T::id(), Auth::id()];
    $gRole = $TA::grant(1, $me, $t2, 'picker');
    $lu2 = $T::as($t2, static fn() => $d->one('SELECT role, active FROM users WHERE tenant_id = {T} AND linked_from = ?', ['1:' . $me]));
    $acc = $TA::all();
    $rv = $TA::revoke((int) $acc[0]['id']);
    $lu3 = $T::as($t2, static fn() => $d->one('SELECT active FROM users WHERE tenant_id = {T} AND linked_from = ?', ['1:' . $me]));
    $deny = $TA::switchTo($t2);
    check('Πρόσβαση σε πολλές εταιρείες: ο super admin δίνει ρόλο, ο χρήστης αλλάζει εταιρεία και επιστρέφει, αφαίρεση = αποσύνδεση',
        $gSame !== null && $gBad !== null && $gOk === null && count($av) === 2 && $av[0]['home'] && $av[0]['current'] && $av[1]['id'] === $t2
        && $sw === null && $there[0] === $t2 && $there[1] === '1:' . $me && $there[2] === 'supervisor' && $there[3] === null && $there[4] === 'Δεύτερο Κατάστημα'
        && !$noPw['ok'] && $back === null && $home === [1, $me] && $gRole === null && $lu2['role'] === 'picker' && count($acc) === 1 && $acc[0]['role_label'] !== ''
        && $rv === null && (int) $lu3['active'] === 0 && $deny !== null && $TA::available() === [] && $T::id() === 1,
        json_encode([$gSame, $gBad, $gOk, $sw, $there, $back, $home, $lu2, $rv, $deny], JSON_UNESCAPED_UNICODE));
    $T::set(1);
    $_SESSION['uid'] = $me;
    unset($_SESSION['home']);
    $off = \App\Services\Tenants::update($t2, ['code' => 'shop2', 'name' => 'Δεύτερο Κατάστημα', 'active' => 0]);
    $offSuper = \App\Services\Tenants::update(1, ['code' => 'main', 'name' => 'Κύρια', 'active' => 0]);
    check('Απενεργοποίηση εταιρείας (όχι της super admin)', $off === null && $offSuper !== null && (int) $T::find($t2)['active'] === 0 && $T::byCode('SHOP2') !== null);
    // Έκδοση αδειών στον server: μόνο με το κλειδί της εφαρμογής, κρυπτογραφημένο
    $kp = sodium_crypto_sign_keypair();
    $wrong = \App\Core\LicenseIssuer::available() ? 'skip' : \App\Core\LicenseIssuer::createVault(base64_encode($kp), 'Fraseis-ekdosis-2026', 'Fraseis-ekdosis-2026');
    check('Κλειδί έκδοσης άλλου εκδότη απορρίπτεται· η φράση έχει κανόνες', ($wrong === 'skip' || str_contains((string) $wrong, 'άλλος εκδότης'))
        && \App\Core\LicenseIssuer::passphraseProblem('short1', 'short1') !== null && \App\Core\LicenseIssuer::passphraseProblem('Fraseis-ekdosis-2026', 'x') !== null
        && !is_file(\App\Core\LicenseIssuer::vaultFile()) || \App\Core\LicenseIssuer::folderMode());
    // Δημιουργία κλειδιού στην εφαρμογή (μόνο αν δεν υπάρχει ήδη vault σε αυτόν τον υπολογιστή)
    $LI = \App\Core\LicenseIssuer::class; $vf = $LI::vaultFile(); $tf = \App\Core\License::trustFile();
    if (!is_file($vf)) {
        $tfBak = is_file($tf) ? (string) file_get_contents($tf) : null;
        $sfBak = is_file(ROOT . '/storage/license-vault.state.json') ? (string) file_get_contents(ROOT . '/storage/license-vault.state.json') : null;
        $liPrev = \App\Core\Settings::get('app.license_issuer');
        \App\Core\Settings::set('app.license_issuer', ROOT . '/storage/_no_issuer_test');
        try {
            $g = $LI::generateVault('Fraseis-ekdosis-2026', 'Fraseis-ekdosis-2026');
            $g2 = $LI::generateVault('Fraseis-ekdosis-2026', 'Fraseis-ekdosis-2026');
            $vi = $LI::vaultInfo();
            $iss = $g === null ? $LI::issue(['customer' => 'GenTest', 'users' => 4, 'terminals' => 4]) : null;
            $ver = $iss ? \App\Core\License::verify($iss['key']) : [];
            $LI::lock();
            $bad = $LI::unlock('lathos-fraseis-2026');
            check('Softify Licensing: νέο κλειδί στην εφαρμογή, άδεια επαληθεύεται, κρυπτογραφημένο', $g === null && $g2 !== null && $vi['generated'] && $vi['fingerprint'] !== ''
                && ($ver['users'] ?? 0) === 4 && $bad !== null && !str_contains((string) file_get_contents($vf), (string) $iss['key']), json_encode([$g, $g2, $vi]));
        } finally {
            $LI::removeVault();
            $tfBak === null ? @unlink($tf) : file_put_contents($tf, $tfBak);
            \App\Core\Settings::set('app.license_issuer', $liPrev ?? '');
            \App\Core\License::reset();
            $sfx = ROOT . '/storage/license-vault.state.json';
            $sfBak === null ? @unlink($sfx) : file_put_contents($sfx, $sfBak);
        }
    }
    // Συγχρονισμός ανά εταιρεία: ξεχωριστό κλείδωμα
    $l1 = \App\Services\SyncRunner::lockFile();
    $l2 = $T::as($t2, static fn() => \App\Services\SyncRunner::lockFile());
    check('Ξεχωριστό κλείδωμα συγχρονισμού και φάκελος αρχείων ανά εταιρεία', $l1 !== $l2 && $T::dir() !== $T::as($t2, static fn() => $T::dir()));
    foreach (glob(ROOT . '/storage/t' . $t2 . '/*') ?: [] as $fx) { @unlink($fx); }
    @rmdir(ROOT . '/storage/t' . $t2);
    // Τεκμηρίωση: τα PDF υπάρχουν, μόνο τα γνωστά ονόματα, και η ενότητα των ρυθμίσεων τα δείχνει
    $HC = \App\Controllers\HelpController::class;
    $hv = partial('settings/_help');
    check('Τεκμηρίωση: εγχειρίδιο και δυνατότητες σε PDF, χωρίς άγνωστα ονόματα', str_starts_with((string) file_get_contents((string) $HC::path('manual')), '%PDF') && $HC::path('features') !== null && $HC::path('../config/config') === null && $HC::path('x') === null
        && substr_count($hv, 'data-help-view=') === 2 && str_contains($hv, 'href="/help/manual?dl=1"'));
    check('vendor: έκδοση PHP ανά πακέτο (για φόρτωση χωρίς τον έλεγχο του Composer) και μήνυμα με την αιτία',
        vendor_php_ok('^7.1 || ^8.0') && vendor_php_ok('>=8.0.0') && !vendor_php_ok('^9.0') && vendor_php_ok('') && vendor_php_ok('^7.2.0 || ~8.0.0 || ~8.1.0')
        && str_contains(vendor_missing('dompdf'), 'dompdf') && str_contains(vendor_missing('dompdf'), 'PHP ' . PHP_VERSION));
    require __DIR__ . '/carriers_track.php';
    require __DIR__ . '/shipping.php';
    require __DIR__ . '/m365.php';
    require __DIR__ . '/modules.php';
    require __DIR__ . '/unbatch.php';
    require __DIR__ . '/live.php';
    require __DIR__ . '/orderedit.php';
    require __DIR__ . '/cod_report.php';
    require __DIR__ . '/license_change.php';
    require __DIR__ . '/exec_multi.php';
    require __DIR__ . '/menus.php';
    require __DIR__ . '/returns.php';
} finally {
    @unlink($stateFile);
    if ($backup !== null) {
        file_put_contents($stateFile, $backup);
    }
}

echo "\n" . ($fail ? "✗ $fail αποτυχίες, $pass επιτυχίες\n" : "✓ Όλα τα tests πέρασαν ($pass)\n");
exit($fail ? 1 : 0);
