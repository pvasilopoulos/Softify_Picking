<?php
declare(strict_types=1);

/** Tests: εκτέλεση με πολλούς pickers (παλμός, κοινός έλεγχος, ζωντανή ενημέρωση αποφάσεων έλλειψης). */

use App\Core\App;
use App\Core\Auth;
use App\Services\ExecPresence;
use App\Services\Live;

echo "▶ Εκτέλεση με πολλούς pickers\n";
$xd = App::db();
$me = (int) Auth::id();
$other = (int) $xd->value('SELECT id FROM users WHERE tenant_id = {T} AND id <> ? ORDER BY id LIMIT 1', [$me]);
$ord = $xd->one('SELECT o.findoc, o.batch_id FROM orders o WHERE o.tenant_id = {T} AND EXISTS (SELECT 1 FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) ORDER BY o.findoc LIMIT 1');
$tb = (int) $xd->insert('batches', ['code' => 'PK-TEST-MULTI', 'user_id' => $me, 'status' => 'open', 'created_by' => $me, 'created_at' => now()]);
$xd->run('UPDATE orders SET batch_id = ? WHERE tenant_id = {T} AND findoc = ?', [$tb, $ord['findoc']]);
$line = $xd->one('SELECT id, qty_checked FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY id LIMIT 1', [$ord['findoc']]);
$xd->run('UPDATE order_lines SET qty_checked = 2 WHERE tenant_id = {T} AND id = ?', [$line['id']]);
// Ο άλλος picker έχει ανοιχτή την ίδια παραγγελία (πρόσφατος παλμός) και ένας τρίτος έχει φύγει (παλιός παλμός)
$xd->insert('exec_presence', ['user_id' => $other, 'batch_id' => $tb, 'findoc' => $ord['findoc'], 'seen_at' => now()]);
$xd->insert('exec_presence', ['user_id' => 987654, 'batch_id' => $tb, 'findoc' => $ord['findoc'], 'seen_at' => date('Y-m-d H:i:s', time() - 120)]);
$p = ExecPresence::pulse($tb, (int) $ord['findoc']);
$mine = (int) $xd->value('SELECT COUNT(*) FROM exec_presence WHERE tenant_id = {T} AND user_id = ?', [$me]);
ExecPresence::pulse($tb, null);
check('Παλμός: βλέπω ποιος άλλος έχει ανοιχτή την παραγγελία (όχι εμένα, όχι όσους έφυγαν) και τον κοινό έλεγχο με scan',
    count($p['viewers']) === ($other ? 1 : 0) && (!$other || $p['viewers'][0]['findoc'] === (int) $ord['findoc']) && $mine === 1
    && ($p['checks'][(string) $line['id']] ?? null) == 2.0, json_encode($p, JSON_UNESCAPED_UNICODE));
$xd->insert('exec_presence', ['user_id' => $other, 'batch_id' => $tb, 'findoc' => $ord['findoc'], 'seen_at' => now()]);
$ou = ExecPresence::pulseOrder((int) $ord['findoc']);
$seen = ExecPresence::state($tb, $other)['viewers'];
check('Επεξεργασία παραγγελίας: βλέπει ποιος την έχει ανοιχτή στην εκτέλεση, και η εκτέλεση βλέπει όποιον την επεξεργάζεται',
    (!$other || count($ou) === 1) && in_array((int) $ord['findoc'], array_column($seen, 'findoc'), true), json_encode([$ou, $seen], JSON_UNESCAPED_UNICODE));
ExecPresence::leave();
check('Έξοδος από την οθόνη: σβήνει η παρουσία μου', (int) $xd->value('SELECT COUNT(*) FROM exec_presence WHERE tenant_id = {T} AND user_id = ?', [$me]) === 0);
$xd->run('UPDATE order_lines SET qty_checked = ? WHERE tenant_id = {T} AND id = ?', [$line['qty_checked'], $line['id']]);
$xd->run('UPDATE orders SET batch_id = ? WHERE tenant_id = {T} AND findoc = ?', [$ord['batch_id'], $ord['findoc']]);
$xd->run('DELETE FROM exec_presence WHERE tenant_id = {T} AND batch_id = ?', [$tb]);
$xd->run('DELETE FROM batches WHERE tenant_id = {T} AND id = ?', [$tb]);

// Απόφαση έλλειψης (ref = κωδικός παραγγελίας): φτάνει στην οθόνη εκτέλεσης του batch
$tp = Live::topics('order.shortage', 'FC-1', ['findoc' => 4455, 'batch_id' => 77]);
$v0 = Live::version();
event('order.shortage', 'FC-1', ['findoc' => 4455, 'batch_id' => 77, 'decision' => 'partial']);
$ch = array_values(array_filter(Live::since($v0)['changes'], static fn($c) => $c['type'] === 'order.shortage'));
check('Ζωντανή ενημέρωση: η απόφαση έλλειψης ενημερώνει την εκτέλεση του batch (findoc και batch στο συμβάν)',
    in_array('order:4455', $tp, true) && in_array('batch:77', $tp, true) && ($ch[0]['findoc'] ?? null) === 4455, json_encode($ch, JSON_UNESCAPED_UNICODE));
