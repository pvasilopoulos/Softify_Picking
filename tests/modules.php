<?php
declare(strict_types=1);

/**
 * Tests: modules (ενεργοποίηση ανά εταιρεία, άδεια, εξαρτήσεις, δικαιώματα, μενού, routes, ρυθμίσεις, cron, βάση, νέο module).
 * Τα modules της εφαρμογής ελέγχονται όπως είναι· τα δοκιμαστικά φτιάχνονται σε προσωρινό φάκελο. Φορτώνεται από το tests/run.php.
 */

use App\Core\App;
use App\Core\Auth;
use App\Core\HttpError;
use App\Core\License;
use App\Core\Modules;
use App\Core\Perms;
use App\Core\Router;
use App\Core\Settings;
use App\Core\Tenant;

$mdb = App::db();
$_SESSION = ['uid' => (int) $mdb->value("SELECT id FROM users WHERE tenant_id = {T} AND username = 'admin'")];
Auth::reset();
$modPrev = Settings::get('modules');
$route404 = static function (Router $r, string $method, string $path): ?int {
    try {
        $r->dispatch($method, $path);
        return 200;
    } catch (HttpError $e) {
        return $e->status;
    }
};

// ---------- Τα modules της εφαρμογής ----------
Modules::reset();
Settings::set('modules', null);
Modules::flush();
$codes = array_keys(Modules::all());
$want = ['ai', 'counts', 'labels', 'm365', 'menus', 'orderedit', 'receive', 'replenish', 'returns', 'shipments', 'team', 'tv'];
sort($codes);
check('Modules: οι προαιρετικές λειτουργίες είναι modules, ενεργές από προεπιλογή όσες υπήρχαν πριν· τα νέα κλειστά', $codes === $want
    && !array_filter(array_diff($want, ['orderedit', 'menus', 'returns']), static fn($c) => !Modules::on($c)) && !Modules::on('orderedit') && !Modules::on('menus') && !Modules::on('returns'), json_encode($codes));
check('Modules: τα δικαιώματα ανήκουν στο module τους· της εφαρμογής σε κανένα', Modules::permOwner('counts.run') === 'counts' && Modules::permOwner('ai.flags') === 'ai'
    && Modules::permOwner('cod.manage') === 'shipments' && Modules::permOwner('picking.run') === null && Modules::permOwner('execute.run') === null);

// Απενεργοποίηση: δικαίωμα, μενού, ενότητα ρυθμίσεων, σελίδα, AI
Modules::saveFrom(['mod' => array_fill_keys(array_diff($want, ['counts', 'ai', 'tv']), 1)]);
$catalog = Perms::catalog();
$flat = [];
foreach ($catalog as [, $p]) { $flat += $p; }
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$rt = new Router();
Modules::routes($rt);
check('Modules: ανενεργό → κανένας (ούτε ο Διαχειριστής) δεν έχει τα δικαιώματά του και δεν εμφανίζονται στους ρόλους', !Modules::on('counts') && !Auth::can('counts.run') && !Auth::can('counts.manage')
    && Auth::can('picking.run') && !isset($flat['counts.run']) && !isset($flat['ai.assistant']) && isset($flat['labels.print']) && isset(Perms::all()['counts.run']));
check('Modules: ανενεργό → οι σελίδες του δίνουν 404 (όχι 403), του ενεργού ανοίγουν κανονικά', $route404($rt, 'GET', '/counts') === 404 && $route404($rt, 'POST', '/counts/generate') === 404
    && !Modules::navAllowed('counts') && Modules::navAllowed('labels') && Modules::navAllowed('orders') && !ai_on());
check('Modules: η ενότητα ρυθμίσεων κρύβεται μόνο όταν είναι ανενεργά όλα τα modules της (Αποστολές & οθόνη)', !Modules::paneAllowed('ai') && Modules::paneAllowed('ship') && Modules::paneAllowed('soft1'));
Modules::saveFrom(['mod' => array_fill_keys(array_diff($want, ['shipments', 'tv', 'm365']), 1)]);
check('Modules: χωρίς Αποστολές και Οθόνη κρύβεται και η κοινή ενότητα· το Microsoft 365 σβήνει όλες του τις λειτουργίες', !Modules::paneAllowed('ship')
    && \App\Services\M365\Graph::config()['sso'] === false && \App\Services\M365\Graph::config()['mail'] === false && \App\Controllers\TvController::config()['token'] === '');
$ev = $mdb->one("SELECT * FROM events WHERE tenant_id = {T} AND type = 'modules.save' ORDER BY id DESC LIMIT 1");
check('Modules: κάθε αλλαγή γράφεται στο audit με το τι άλλαξε', $ev !== null && str_contains((string) $ev['data'], 'shipments'), json_encode($ev));

// Ρόλος: η αποθήκευση από τη φόρμα (χωρίς τα κρυμμένα δικαιώματα) δεν σβήνει τα δικαιώματα ανενεργών modules
check('Modules: αποθήκευση ρόλου κρατά τα δικαιώματα των ανενεργών modules (ισχύουν ξανά όταν ενεργοποιηθεί)',
    Perms::keepHidden(['picking.run', 'cod.manage', 'shipments.view', 'ghost.perm'], ['picking.run', 'labels.print']) === ['picking.run', 'labels.print', 'cod.manage', 'shipments.view']);
Settings::set('modules', null);
Modules::flush();
check('Modules: επανενεργοποίηση → όλα όπως πριν, τα δεδομένα έμειναν', Modules::on('counts') && Auth::can('counts.run') && $route404($rt, 'GET', '/nothing-here') === 404 && ai_on() === ai_on());

// ---------- Άδεια χρήσης με πεδίο modules (δοκιμαστικό κλειδί, μόνο για το test) ----------
$tf = License::trustFile();
$tfBak = is_file($tf) ? (string) file_get_contents($tf) : null;
$keyPrev = Settings::get('license.key');
try {
    $kp = sodium_crypto_sign_keypair();
    License::trust(sodium_crypto_sign_publickey($kp), 'test');
    $sign = static function (array $d) use ($kp): string {
        $b = 'MYS1.' . rtrim(strtr(base64_encode((string) json_encode($d)), '+/', '-_'), '=');
        return $b . '.' . rtrim(strtr(base64_encode(sodium_crypto_sign_detached($b, sodium_crypto_sign_secretkey($kp))), '+/', '-_'), '=');
    };
    Settings::set('license.key', $sign(['customer' => 'ModTest', 'users' => 5, 'terminals' => 5, 'modules' => ['counts', 'labels', 'BAD code']]));
    License::reset();
    $li = License::info();
    $why = Modules::why('ai');
    // η φόρμα δεν μπορεί να ενεργοποιήσει module εκτός άδειας
    Modules::saveFrom(['mod' => ['ai' => 1, 'counts' => 1, 'labels' => 1]]);
    check('Άδεια με modules: μόνο τα αναφερόμενα επιτρέπονται, τα άλλα είναι ανενεργά με εξήγηση', $li['valid'] && $li['modules'] === ['counts', 'labels']
        && Modules::on('counts') && Modules::on('labels') && !Modules::on('ai') && !Modules::on('shipments') && str_contains((string) $why, 'άδεια') && !Auth::can('shipments.view'), json_encode($li));
    Settings::set('license.key', $sign(['customer' => 'ModTest', 'users' => 5, 'terminals' => 5]));
    License::reset();
    check('Άδεια χωρίς πεδίο modules (όλες οι παλιές άδειες): επιτρέπονται όλα', License::info()['modules'] === null && Modules::licensed('ai') && Modules::licensed('anything'));
    check('Έκδοση άδειας: λίστα modules μόνο όταν ζητηθεί περιορισμός, καθαρή και ταξινομημένη', \App\Core\LicenseIssuer::moduleList(['tv', 'AI', 'tv', '../x', '']) === ['ai', 'tv']
        && \App\Core\LicenseIssuer::modulesText(null) === 'όλα τα modules' && str_contains(\App\Core\LicenseIssuer::modulesText(['counts']), 'Απογραφή'));
} finally {
    $tfBak === null ? @unlink($tf) : file_put_contents($tf, $tfBak);
    Settings::set('license.key', $keyPrev);
    License::reset();
}

// ---------- Δοκιμαστικά modules σε προσωρινό φάκελο ----------
$tmp = ROOT . '/storage/_modtest';
$rm = static function (string $d) use (&$rm): void {
    foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true)) { continue; }
        is_dir($f) ? $rm($f) : @unlink($f);
    }
    @rmdir($d);
};
$rm($tmp);
@mkdir($tmp . '/alpha', 0775, true);
@mkdir($tmp . '/beta', 0775, true);
@mkdir($tmp . '/Bad-Name', 0775, true);
file_put_contents($tmp . '/Bad-Name/module.php', "<?php return ['name' => 'x'];");
file_put_contents($tmp . '/alpha/module.php', <<<'PHP'
<?php
return [
    'name' => 'Alpha', 'default' => true, 'icon' => 'box',
    'perm_groups' => ['alpha' => ['Alpha', ['alpha.view' => 'Alpha: προβολή']]],
    'menu' => [['alpha', '/alpha', 'box', 'Alpha', 'alpha.view', 'Σύστημα', static fn() => 7], ['alpha2', '/alpha2', 'box', 'Alpha 2', static fn() => false]],
    'routes' => static function (App\Core\Router $r): void { $r->get('/alpha', static fn() => 'alpha-ok', 'alpha.view'); },
    'settings' => [['alpha', 'box', 'Alpha', 'δοκιμή', null]],
    'save' => static function (array $p): ?string { App\Core\Settings::set('alpha_saved', $p['alpha_v'] ?? null); return isset($p['alpha_warn']) ? 'προσοχή' : null; },
    'tick' => static function (): array { $GLOBALS['alpha_ticks'] = ($GLOBALS['alpha_ticks'] ?? 0) + 1; return ['part' => 'σφάλμα x']; },
    'migrations' => [1 => [static function (App\Core\Db $db): void { $db->pdo->exec('CREATE TABLE alpha_items (id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, title VARCHAR(50) NOT NULL)'); }],
        2 => ['ALTER TABLE alpha_items ADD COLUMN note VARCHAR(50) NULL']],
    'tables' => ['alpha_items'],
];
PHP);
file_put_contents($tmp . '/beta/module.php', <<<'PHP'
<?php
return ['name' => 'Beta', 'default' => false, 'depends' => ['alpha'], 'perms' => [],
    'tick' => static function (): void { throw new RuntimeException('beta έσκασε'); }];
PHP);
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT . '/bin/make-module.php') . ' gamma "Γάμμα δοκιμή" --icon=tag --table --dir=' . escapeshellarg($tmp) . ' 2>&1');
$dup = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT . '/bin/make-module.php') . ' gamma "Ξανά" --dir=' . escapeshellarg($tmp) . ' 2>&1');
$badc = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT . '/bin/make-module.php') . ' "../x" "Κακό" --dir=' . escapeshellarg($tmp) . ' 2>&1');
check('Νέο module: bin/make-module.php φτιάχνει περιγραφή, κλάση, σελίδες· δεν πατά υπάρχον, δεν δέχεται κακό κωδικό',
    is_file($tmp . '/gamma/module.php') && is_file($tmp . '/gamma/src/Controller.php') && is_file($tmp . '/gamma/views/index.php') && is_file($tmp . '/gamma/views/settings.php')
    && str_contains((string) $dup, 'Υπάρχει ήδη') && str_contains((string) $badc, 'Χρήση') && !is_dir($tmp . '/x') && !is_dir(ROOT . '/modules/gamma'), (string) $out);

Modules::$dir = $tmp;
Modules::reset();
$acceptPrev = $_SERVER['HTTP_ACCEPT'] ?? null;
$_SERVER['HTTP_ACCEPT'] = 'application/json';   // ανακατευθύνσεις του Router γίνονται σφάλματα (όχι exit) στα tests
try {
    Settings::set('modules', null);
    Modules::flush();
    check('Modules: ανάγνωση φακέλου (λάθος όνομα φακέλου αγνοείται), προεπιλογές και εξαρτήσεις', array_keys(Modules::all()) === ['alpha', 'beta', 'gamma'], json_encode(array_keys(Modules::all())));
    check('Modules: νέο module ανενεργό μέχρι να ενεργοποιηθεί· το Alpha ενεργό από προεπιλογή', Modules::on('alpha') && !Modules::on('beta') && !Modules::on('gamma'));
    // Βάση: migrations μία φορά, με έκδοση ανά module, και πίνακας με φίλτρο εταιρείας
    Tenant::unguarded(static fn() => Modules::migrate($mdb));
    Tenant::unguarded(static fn() => Modules::migrate($mdb));
    $mdb->insert('alpha_items', ['id' => 1, 'title' => 'α', 'note' => 'ν']);
    $ver = Tenant::unguarded(static fn() => (string) $mdb->pdo->query("SELECT v FROM settings WHERE tenant_id = 0 AND k = '_schema.mod.alpha'")->fetchColumn());
    $guard = false;
    try { $mdb->all('SELECT * FROM alpha_items'); } catch (\LogicException) { $guard = true; }
    check('Modules: αλλαγές βάσης του module μία φορά (έκδοση 2), νέα εγγραφή παίρνει την εταιρεία, query χωρίς φίλτρο εταιρείας μπλοκάρεται',
        $ver === '2' && (int) $mdb->value('SELECT tenant_id FROM alpha_items WHERE tenant_id = {T} AND id = 1') === Tenant::id() && $guard
        && Tenant::unguarded(static fn() => (int) $mdb->pdo->query("SELECT COUNT(*) FROM settings WHERE tenant_id = 0 AND k = '_schema.mod.gamma'")->fetchColumn()) === 1);
    // Μενού, δικαιώματα, ρυθμίσεις
    $menu = Modules::menu('Σύστημα');
    check('Modules: στοιχεία μενού στην ομάδα που δηλώνουν, με δικαίωμα ή συνάρτηση και μετρητή', count($menu) === 1 && $menu[0][0] === 'alpha' && $menu[0][4] === true && $menu[0][5] === 7
        && count(Modules::menu('Ροή εργασίας')) === 1 && Modules::menu('Ροή εργασίας')[0][4] === false && isset(Perms::catalog()['alpha']) && Auth::can('alpha.view'));
    $warn = Modules::save(['alpha_v' => 'v1', 'alpha_warn' => 1]);
    check('Modules: ενότητα ρυθμίσεων και αποθήκευση από τη φόρμα των Ρυθμίσεων', Modules::panes()[0][0] === 'alpha' && Settings::get('alpha_saved') === 'v1' && $warn === ['Alpha: προσοχή']);
    // Εξαρτήσεις: το Beta χωρίς Alpha μένει ανενεργό, με εξήγηση
    $w = Modules::saveFrom(['mod' => ['beta' => 1]]);
    check('Modules: module που χρειάζεται άλλο ανενεργό μένει ανενεργό με εξήγηση', !Modules::on('beta') && !Modules::on('alpha') && str_contains((string) $w, 'Alpha'), (string) $w);
    Modules::saveFrom(['mod' => ['alpha' => 1, 'beta' => 1, 'gamma' => 1]]);
    check('Modules: με το Alpha ενεργό ενεργοποιείται και το Beta· το Alpha δείχνει ποιος το χρειάζεται', Modules::on('beta') && Modules::dependents('alpha') === ['beta'] && Modules::why('beta') === null);
    // Cron: tick μόνο των ενεργών, σφάλμα σε ένα δεν σταματά τα άλλα
    $GLOBALS['alpha_ticks'] = 0;
    $te = Modules::tick();
    check('Modules: στο cron τρέχει το tick κάθε ενεργού module, ανεξάρτητα, με τα σφάλματά του', $GLOBALS['alpha_ticks'] === 1 && ($te['beta'] ?? '') === 'beta έσκασε' && ($te['alpha'] ?? '') === 'part: σφάλμα x', json_encode($te));
    Modules::saveFrom(['mod' => ['beta' => 1, 'gamma' => 1]]);
    $GLOBALS['alpha_ticks'] = 0;
    $te2 = Modules::tick();
    check('Modules: ανενεργό module (και όσα το χρειάζονται) δεν τρέχει στο cron', $GLOBALS['alpha_ticks'] === 0 && $te2 === [] && !Modules::on('beta'));
    // Routes: ανενεργό → 404, ενεργό → η σελίδα· autoload κλάσεων και views του module (ο admin των tests πρέπει να αλλάξει κωδικό: όχι για λίγο)
    $mc = (int) $mdb->value('SELECT must_change FROM users WHERE tenant_id = {T} AND id = ?', [$_SESSION['uid']]);
    $mdb->update('users', ['must_change' => 0], 'id = ?', [$_SESSION['uid']]);
    Auth::reset();
    $r2 = new Router();
    Modules::routes($r2);
    $off = $route404($r2, 'GET', '/alpha');
    Modules::saveFrom(['mod' => ['alpha' => 1, 'gamma' => 1]]);
    $ok = '';
    try { $ok = $r2->dispatch('GET', '/alpha'); } catch (HttpError) {}
    $page = '';
    try { $page = (string) $r2->dispatch('GET', '/m/gamma'); } catch (\Throwable $e) { $page = 'ERR ' . $e->getMessage(); }
    $mdb->update('users', ['must_change' => $mc], 'id = ?', [$_SESSION['uid']]);
    Auth::reset();
    check('Modules: routes του module με 404 όταν είναι ανενεργό· νέο module ανοίγει τη σελίδα του (κλάση και view από τον φάκελό του)', $off === 404 && $ok === 'alpha-ok'
        && str_contains($page, 'Γάμμα δοκιμή') && class_exists('Modules\\Gamma\\Controller', false) && Modules::view('@gamma/../../x') === null && Modules::view('plain/view') === null, mb_substr($page, 0, 300));
} finally {
    $_SERVER['HTTP_ACCEPT'] = $acceptPrev;
    Modules::$dir = '';
    Modules::reset();
    Settings::set('modules', $modPrev);
    Settings::set('alpha_saved', null);
    Modules::flush();
    Tenant::unguarded(static function () use ($mdb): void {
        foreach (['alpha_items', 'gamma_items'] as $t) {
            try { $mdb->pdo->exec('DROP TABLE ' . $t); } catch (\PDOException) {}
        }
        $mdb->pdo->exec("DELETE FROM settings WHERE tenant_id = 0 AND k IN ('_schema.mod.alpha', '_schema.mod.gamma')");
    });
    $rm($tmp);
}
