<?php
declare(strict_types=1);

/** Tests: μενού εφαρμογής (υπο-ομάδες, δικαιώματα, footer) και module «Menu builder» (μενού, αναθέσεις, ιστορικό, εισαγωγή). */

use App\Core\App;
use App\Core\Auth;
use App\Core\Menu;
use App\Core\Modules;
use App\Core\Settings;
use Modules\Menus\Store;

echo "▶ Μενού & Menu builder\n";
$md = App::db();
$mnUser = static function (string $username) use ($md): array {
    $_SESSION['uid'] = (int) $md->value('SELECT id FROM users WHERE tenant_id = {T} AND username = ?', [$username]);
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
    Menu::reset();
    return Auth::user() ?? [];
};
$admin = $mnUser('admin');
$modsBefore = Settings::get('modules');

// ---- Προεπιλογή: υπο-ομάδες στη Ροή εργασίας
$def = Menu::clean(Menu::defaultSide());
$flow = array_values(array_filter($def, static fn($x) => $x['t'] === 'group' && $x['label'] === 'Ροή εργασίας'))[0] ?? null;
$subs = $flow ? array_column(array_filter($flow['items'], static fn($x) => $x['t'] === 'group'), 'label') : [];
$all = Menu::keys($def);
check('Προεπιλογή: η Ροή εργασίας έχει υπο-ομάδες (Αποθήκη, Αποστολές, Εργαλεία) και κάθε σελίδα μπαίνει μία φορά',
    $subs === ['Αποθήκη', 'Αποστολές & ετικέτες', 'Εργαλεία'] && count($all) === count(array_unique($all)) && in_array('stock', $all, true) && in_array('tenants', $all, true), json_encode($subs, JSON_UNESCAPED_UNICODE));
$h = Menu::renderSide($def, 'orders');
$h2 = Menu::renderSide($def, 'stock');
check('Απόδοση: υπο-ομάδα κλειστή αρχικά, ανοίγει μόνη της όταν περιέχει την ανοιχτή σελίδα· μετρητής ομάδας',
    str_contains($h, 'nav-g nav-sub closed') && str_contains($h, 'data-def-closed="1"') && str_contains($h, 'data-nav="orders" class="on"')
    && preg_match('/class="nav-g nav-sub has-on" data-nav-g="Ροή εργασίας\/Αποθήκη"/u', $h2) === 1 && str_contains($h2, 'data-nav="stock" class="on"'));

// ---- Έλεγχος δέντρου
$dirty = [
    ['t' => 'link', 'label' => 'Κακό', 'href' => 'javascript:alert(1)'],
    ['t' => 'link', 'label' => 'Ok', 'href' => '/orders?q=1'],
    ['t' => 'link', 'label' => 'Ext', 'href' => 'https://example.com/x', 'blank' => 1],
    ['t' => 'link', 'label' => 'Rel', 'href' => '//evil.com'],
    ['t' => 'weird'],
    ['t' => 'item', 'key' => 'orders', 'icon' => 'not-an-icon'],
    ['t' => 'group', 'label' => 'Α', 'items' => [['t' => 'group', 'label' => 'Β', 'items' => [['t' => 'group', 'label' => 'Γ', 'items' => [['t' => 'group', 'label' => 'Δ', 'items' => [['t' => 'item', 'key' => 'stock']]]]]]]]],
];
$c = Menu::clean($dirty);
$hrefs = array_column(array_filter($c, static fn($x) => $x['t'] === 'link'), 'href');
$deep = $c[array_key_last($c)];
check('Καθαρισμός: μόνο ασφαλείς διευθύνσεις, γνωστοί τύποι, έγκυρα εικονίδια, έως 3 επίπεδα ομάδων',
    $hrefs === ['/orders?q=1', 'https://example.com/x'] && $c[2]['t'] === 'item' && $c[2]['icon'] === null
    && $deep['items'][0]['items'][0]['items'] === [], json_encode($c, JSON_UNESCAPED_UNICODE));

// ---- Δικαιώματα: ως picker
$pickerPerms = Auth::roles()['picker'][1] ?? [];
$tree = Menu::clean([
    ['t' => 'group', 'id' => 'g1', 'label' => 'Ασφάλεια', 'items' => [['t' => 'item', 'key' => 'users'], ['t' => 'item', 'key' => 'roles']]],
    ['t' => 'sep'],
    ['t' => 'item', 'key' => 'picking'],
    ['t' => 'sep'],
]);
$vis = Menu::visible($tree, [], $pickerPerms);
check('Ορατό μενού: ο picker δεν βλέπει σελίδες χωρίς δικαίωμα· κρύβονται άδειες ομάδες και περιττά διαχωριστικά',
    count($vis) === 1 && $vis[0]['key'] === 'picking' && !Menu::allowed('users', $pickerPerms) && Menu::allowed('users'), json_encode($vis, JSON_UNESCAPED_UNICODE));
$auto = Menu::visible(Menu::clean([['t' => 'group', 'id' => 'f', 'label' => 'Ροή εργασίας', 'items' => [['t' => 'item', 'key' => 'orders']]]]), ['auto' => true, 'known' => array_values(array_diff(array_keys(Menu::catalog()), ['labels']))]);
check('Νέες σελίδες: όσες δεν υπήρχαν στην αποθήκευση μπαίνουν στην ομάδα της περιοχής τους· όσες αφαιρέθηκαν όχι',
    in_array('labels', Menu::keys($auto), true) && !in_array('stock', Menu::keys($auto), true) && in_array('labels', Menu::keys($auto[0]['items']), true));
$fd = Menu::footItems(null);
$fc = Menu::footItems(Menu::cleanFoot([['t' => 'item', 'key' => 'orders'], ['t' => 'link', 'id' => 'x', 'label' => 'Site', 'href' => 'https://example.com', 'blank' => true], ['t' => 'group', 'label' => 'όχι', 'items' => []]]));
check('Footer: αυτόματο = 3 πρώτα επιτρεπτά· δικό σας = σελίδες και σύνδεσμοι (όχι ομάδες)',
    count($fd) === 3 && $fd[0][0] === 'picking' && count($fc) === 2 && $fc[1][1] === 'https://example.com' && $fc[1][5] === true, json_encode($fc, JSON_UNESCAPED_UNICODE));

// ---- Module
Modules::saveFrom(['mod' => array_fill_keys(array_keys(Modules::all()), 1)]);
Modules::flush();
Store::reset();
check('Module Menu builder: ενεργό, πίνακες με φίλτρο εταιρείας, δικαίωμα menus.manage', Modules::on('menus') && in_array('mn_menus', Modules::tables(), true) && can('menus.manage'));
$idPick = Store::create('Test picker', ...Store::template('picker'));
$idAll = Store::create('Test όλα', ...Store::template('default'));
$mp = Store::find($idPick);
check('Πρότυπο: μενού picker με footer 4 σελίδων· ιστορικό από τη δημιουργία', $mp && $mp['foot'] && count($mp['foot']) === 4 && count(Store::versions($idPick)) === 1
    && in_array('labels', $mp['opts']['known'], true));
$pick = $md->one("SELECT * FROM users WHERE tenant_id = {T} AND role = 'picker' AND active = 1 ORDER BY id LIMIT 1");
$a0 = Store::assignments();
Store::setAssignments($idAll, ['picker' => $idPick, 'nope' => $idPick], []);
$r1 = $pick ? Store::resolve($pick) : [null, ''];
$r2 = Store::resolve($admin);
Store::setAssignments($idAll, ['picker' => $idPick], $pick ? [(int) $pick['id'] => $idAll, 999999 => $idPick] : []);
$r3 = $pick ? Store::resolve($pick) : [null, ''];
check('Αναθέσεις: χρήστης → ρόλος → εταιρεία· άγνωστοι ρόλοι / χρήστες αγνοούνται',
    (!$pick || $r1 === [$idPick, 'role']) && $r2 === [$idAll, 'tenant'] && (!$pick || $r3 === [$idAll, 'user'])
    && !isset(Store::assignments()['role']['nope']) && !isset(Store::assignments()['user'][999999]), json_encode([$r1, $r2, $r3]));
$cur = Menu::current();
check('Τρέχον μενού: ο menu_provider δίνει το μενού της ανάθεσης', ($cur['name'] ?? null) === 'Test όλα', json_encode($cur['name'] ?? null));
$side = $mp['side'];
$side[] = ['t' => 'link', 'id' => 'l1', 'label' => 'Βοήθεια', 'href' => 'https://example.com/help', 'blank' => true];
Store::save($idPick, 'Test picker 2', $side, null, ['auto' => false], 'δεύτερη');
$vers = Store::versions($idPick);
$old = Store::version($idPick, (int) $vers[1]['id']);
$now = Store::find($idPick);
check('Αποθήκευση: νέα έκδοση στο ιστορικό, footer αυτόματο (null), επιλογές· η παλιά έκδοση φορτώνεται',
    count($vers) === 2 && $vers[0]['note'] === 'δεύτερη' && $now['name'] === 'Test picker 2' && $now['foot'] === null && $now['opts']['auto'] === false
    && $old && count($old['foot']) === 4 && count(Menu::keys($old['side'])) === count(Menu::keys($now['side'])));
$exp = Store::export($idPick);
$imp = Store::import((string) json_encode($exp, JSON_UNESCAPED_UNICODE));
$bad = Store::import('{"x":1}');
check('Εξαγωγή / εισαγωγή: ίδιο μενού με νέο όνομα· άγνωστο αρχείο απορρίπτεται',
    is_int($imp) && Store::find($imp)['side'] == $now['side'] && Store::find($imp)['name'] !== $now['name'] && is_string($bad));
$u = Store::usage();
Store::delete($idAll);
check('Διαγραφή: φεύγουν και οι αναθέσεις του· ο χρήστης πέφτει στο επόμενο (ρόλος ή προεπιλογή)',
    ($u[$idAll]['tenant'] ?? false) === true && Store::assignments()['tenant'] === null && Store::resolve($admin) === [null, 'default']
    && (!$pick || Store::resolve($pick) === [$idPick, 'role']));
$pv = Menu::renderSide(Store::find($idPick)['side'], 'picking', [], $pickerPerms);
check('Προεπισκόπηση ως ρόλος: ίδιο HTML με την πλαϊνή μπάρα, με τα δικαιώματα του ρόλου', str_contains($pv, 'data-nav="picking" class="on"') && str_contains($pv, 'target="_blank"') && !str_contains($pv, 'data-nav="users"'));

// Προτιμήσεις: ανοιχτές ομάδες που είναι αρχικά κλειστές
Auth::setPref('nav.open', ['Ροή εργασίας/Αποθήκη']);
Menu::reset();
$ho = Menu::renderSide($def, 'orders');
Auth::setPref('nav.open', null);
check('Ο χρήστης άνοιξε υπο-ομάδα που είναι αρχικά κλειστή: μένει ανοιχτή', preg_match('/class="nav-g nav-sub" data-nav-g="Ροή εργασίας\/Αποθήκη"/u', $ho) === 1);

// καθάρισμα
foreach ([$idPick, $imp] as $x) {
    if (is_int($x)) {
        Store::delete($x);
    }
}
Store::setAssignments($a0['tenant'], $a0['role'], $a0['user']);
Settings::set('modules', $modsBefore);
Modules::flush();
Menu::reset();
Store::reset();
