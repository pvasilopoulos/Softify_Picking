<?php
declare(strict_types=1);

/** Tests: ζωντανή ενημέρωση σελίδων (/live). Φορτώνεται από το tests/run.php, μετά το unbatch.php. */

use App\Core\App;
use App\Core\Auth;
use App\Core\Sessions;
use App\Services\Batches;
use App\Services\Live;

echo "▶ Ζωντανή ενημέρωση\n";
$ld = App::db();
$_SESSION = ['uid' => (int) $ld->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'admin'")];
Auth::reset();

check('Θέματα: αποδέσμευση → παραγγελίες, batches, ελλείψεις, η παραγγελία και το batch',
    Live::topics('unbatch', '123', ['batch_id' => 7]) === ['orders', 'batches', 'issues', 'order:123', 'batch:7']);
check('Θέματα: συγχρονισμός χωρίς αλλαγές → τίποτα', Live::topics('sync', null, ['new' => 0, 'closed' => 0, 'changed' => 0]) === []);
check('Θέματα: συγχρονισμός με νέες παραγγελίες → παραγγελίες', in_array('orders', Live::topics('sync', null, ['new' => 2]), true));
check('Θέματα: σύνδεση / ρυθμίσεις → τίποτα', Live::topics('login', null, []) === [] && Live::topics('settings_save', null, []) === []);
check('Σελίδες: λίστα Picking ναι, οθόνη picking όχι (χειρίζεται μόνη της)', Live::pageTopics('/pick') === ['batches'] && Live::pageTopics('/pick/12') === [] && Live::pageTopics('/execute/') === ['batches']);

// Αποδέσμευση → εμφανίζεται στις αλλαγές με αριθμό παραγγελίας, batch, χρήστη
$ld->insert('orders', ['findoc' => 881001, 'fincode' => 'LV-1', 'customer_name' => 'Live', 'status' => 'open', 'synced_at' => now(), 'seen_at' => now()]);
$ld->insert('order_lines', ['findoc' => 881001, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 991001, 'item_code' => 'LVSKU', 'qty_ordered' => 1, 'qty_open' => 1]);
$ld->insert('orders', ['findoc' => 881002, 'fincode' => 'LV-2', 'customer_name' => 'Live', 'status' => 'open', 'synced_at' => now(), 'seen_at' => now()]);
$ld->insert('order_lines', ['findoc' => 881002, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 991002, 'item_code' => 'LVSKU2', 'qty_ordered' => 1, 'qty_open' => 1]);
$lb = (new Batches())->create([881001, 881002]);
$v0 = Live::version();
check('Έκδοση: ο αριθμός του τελευταίου συμβάντος', $v0 > 0 && $v0 === (int) $ld->value('SELECT MAX(id) FROM events WHERE tenant_id = {T}'));
(new Batches())->unbatch(881001);
$r = Live::since($v0);
$c = $r['changes'][0] ?? [];
check('Αλλαγές: η αποδέσμευση με batch, αριθμό παραγγελίας και κείμενο', $r['v'] > $v0 && ($c['type'] ?? '') === 'unbatch' && ($c['findoc'] ?? 0) === 881001
    && ($c['fincode'] ?? '') === 'LV-1' && in_array('batch:' . $lb['id'], $c['topics'] ?? [], true) && str_contains($c['text'] ?? '', 'LV-1') && ($c['mine'] ?? false) === true);
check('Αλλαγές: τίποτα μετά την τελευταία έκδοση', Live::since($r['v'])['changes'] === []);
$ld->insert('events', ['at' => now(), 'type' => 'login', 'ref' => null, 'data' => null]);
$r2 = Live::since($r['v']);
check('Αλλαγές: συμβάντα χωρίς θέμα αγνοούνται αλλά η έκδοση προχωρά', $r2['changes'] === [] && $r2['v'] > $r['v']);
$vr = Live::version();
$n = (new Batches())->release($lb['id']);
$rr = Live::since($vr)['changes'];
check('Αποδέσμευση batch: συμβάν με το batch', $n === 1 && ($rr[0]['type'] ?? '') === 'batch.release' && in_array('batch:' . $lb['id'], $rr[0]['topics'] ?? [], true));

// Πολλές αλλαγές μαζί → reset
$vx = Live::version();
for ($i = 0; $i <= Live::LIMIT; $i++) {
    $ld->insert('events', ['at' => now(), 'type' => 'pack', 'ref' => '1', 'data' => null]);
}
$rx = Live::since($vx);
check('Πάνω από ' . Live::LIMIT . ' αλλαγές: «πολλές αλλαγές» (reset) με την τρέχουσα έκδοση', !empty($rx['reset']) && $rx['v'] === Live::version() && $rx['changes'] === []);
$ld->run("DELETE FROM events WHERE tenant_id = {T} AND id > ? AND type = 'pack' AND ref = '1'", [$vx]);

$cn = Live::counts();
check('Μετρητές μενού: παραγγελίες, εκτέλεση, ελλείψεις', isset($cn['orders'], $cn['execute'], $cn['issues']) && $cn['orders'] === (int) $ld->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"));
$m = Live::meta('/execute');
check('Ρυθμίσεις σελίδας: έκδοση, συχνότητα, θέματα', $m['v'] === Live::version() && $m['s'] === 5 && $m['topics'] === ['batches']);
\App\Core\Settings::set('app.live_seconds', 0);
check('Ρύθμιση: κλειστή ζωντανή ενημέρωση', Live::seconds() === 0);
\App\Core\Settings::set('app.live_seconds', 99);
check('Ρύθμιση: άγνωστη τιμή → 5″', Live::seconds() === 5);
\App\Core\Settings::set('app.live_seconds', null);

// Το /live δεν μετρά ως δραστηριότητα (η αποσύνδεση λόγω αδράνειας συνεχίζει να ισχύει)
$cookie = $_COOKIE['mysdev'] ?? null;
unset($_COOKIE['mysdev']);   // χωρίς τερματικό από προηγούμενα tests
Sessions::resetCache();
$sid = Sessions::start($_SESSION['uid'], 'password', null);
$old = date('Y-m-d H:i:s', time() - 600);
$ld->run('UPDATE user_sessions SET last_seen = ? WHERE tenant_id = {T} AND id = ?', [$old, $sid]);
$_SESSION['sess_touch'] = 0;
$uri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = '/live?v=5';
$why = Sessions::validate();
$seenLive = (string) $ld->value('SELECT last_seen FROM user_sessions WHERE tenant_id = {T} AND id = ?', [$sid]);
$_SERVER['REQUEST_URI'] = '/orders';
Sessions::validate();
$seenPage = (string) $ld->value('SELECT last_seen FROM user_sessions WHERE tenant_id = {T} AND id = ?', [$sid]);
check('/live δεν ανανεώνει την τελευταία δραστηριότητα· μια σελίδα ναι', $why === null && $seenLive === $old && $seenPage !== $old, json_encode([$why, $seenLive, $old, $seenPage, Sessions::idleMinutes()]));
Sessions::end($sid, 'logout');
if ($cookie !== null) {
    $_COOKIE['mysdev'] = $cookie;
}
Sessions::resetCache();
$_SERVER['REQUEST_URI'] = $uri;

// Η σελίδα έχει τις ρυθμίσεις ζωντανής ενημέρωσης και τα κλειδιά του μενού
$_SERVER['REQUEST_URI'] = '/execute';
$html = view('unbatch/index', ['title' => 'x', 'nav' => 'unbatch', 'text' => '', 'reason' => '', 'rows' => null, 'last' => null, 'max' => 10]);
$_SERVER['REQUEST_URI'] = $uri;
check('Layout: meta live, ένδειξη, live.js και data-nav στο μενού', str_contains($html, 'name="live"') && str_contains($html, '&quot;topics&quot;:[&quot;batches&quot;]')
    && str_contains($html, 'data-live-dot') && str_contains($html, '/assets/live.js') && str_contains($html, 'data-nav="execute"'));

$ld->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc IN (881001, 881002)');
$ld->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc IN (881001, 881002)');
$_SESSION = [];
Auth::reset();
