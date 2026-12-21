<?php
declare(strict_types=1);

/** Tests: αλλαγή αδειών (σύγκριση, τύπος, προειδοποιήσεις, πακέτα, ιστορικό, σελίδες). Φορτώνεται από το tests/run.php. */

use App\Core\App;
use App\Core\License;
use App\Core\Modules;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\LicenseChange;

echo "▶ Αλλαγή αδειών\n";
$codes = array_keys(Modules::all());
$base = ['users' => 5, 'terminals' => 6, 'named' => 0, 'expires' => '2027-06-30', 'modules' => ['counts', 'labels']];

$up = LicenseChange::compare($base, array_merge($base, ['users' => 10, 'modules' => ['ai', 'counts', 'labels']]));
check('Σύγκριση: περισσότεροι χρήστες + νέο module = αναβάθμιση', $up['kind'] === 'upgrade' && $up['added'] === ['ai'] && !$up['removed']
    && $up['rows'][0]['from'] === '5' && $up['rows'][0]['to'] === '10' && in_array('+ ' . Modules::get('ai')['name'], $up['text'], true), json_encode($up, JSON_UNESCAPED_UNICODE));
$down = LicenseChange::compare($base, array_merge($base, ['terminals' => 3, 'named' => 10, 'modules' => ['counts']]));
check('Σύγκριση: λιγότερα τερματικά, όριο λογαριασμών (από ∞), αφαίρεση module = υποβάθμιση', $down['kind'] === 'downgrade' && $down['removed'] === ['labels']
    && $down['rows'][1]['from'] === 'απεριόριστοι' && $down['rows'][1]['dir'] === -1);
check('Σύγκριση: μόνο νέα λήξη = ανανέωση· ίδια στοιχεία = επανέκδοση· ανάμεικτα = αλλαγή· χωρίς άδεια = νέα',
    LicenseChange::compare($base, array_merge($base, ['expires' => '2028-06-30']))['kind'] === 'renew'
    && LicenseChange::compare($base, array_merge($base, ['expires' => null]))['kind'] === 'renew'
    && LicenseChange::compare($base, $base)['kind'] === 'reissue'
    && LicenseChange::compare($base, array_merge($base, ['users' => 9, 'expires' => '2027-01-01']))['kind'] === 'change'
    && LicenseChange::compare(null, $base)['kind'] === 'new');
$fut = LicenseChange::compare(array_merge($base, ['modules' => null]), $base);
check('Σύγκριση: από «όλα και τα μελλοντικά» σε ρητή λίστα = υποβάθμιση με αφαιρέσεις', $fut['kind'] === 'downgrade' && $fut['future'] === -1
    && count($fut['removed']) === count($codes) - 2);
$in = LicenseChange::fromInput(['users' => '7', 'terminals' => '8', 'named' => '', 'expires' => '', 'modules_limit' => '1', 'modules' => ['tv', 'AI', 'tv']]);
check('Φόρμα: modules μόνο με περιορισμό, καθαρά', $in['modules'] === ['ai', 'tv'] && $in['expires'] === null && $in['named'] === 0
    && LicenseChange::fromInput(['users' => 1, 'terminals' => 1])['modules'] === null);

// Προειδοποιήσεις για την εταιρεία (ενεργό module που θα κλείσει, λογαριασμοί πάνω από το όριο, λήξη στο παρελθόν)
$tid = Tenant::id();
$onMod = null;
foreach ($codes as $c) {
    if (Modules::on($c)) {
        $onMod = $c;
        break;
    }
}
$nUsers = (int) App::db()->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND active = 1');
$new = array_merge($base, ['named' => 1, 'expires' => '2020-01-01', 'modules' => array_values(array_diff($codes, [$onMod]))]);
$w = LicenseChange::warnings($tid, array_merge($base, ['modules' => null]), $new, LicenseChange::compare(array_merge($base, ['modules' => null]), $new));
check('Προειδοποιήσεις: ενεργό module που κλείνει, λογαριασμοί πάνω από το όριο, παρελθοντική λήξη', ($onMod === null || str_contains(implode(' ', $w), (string) Modules::get($onMod)['name']))
    && ($nUsers <= 1 || str_contains(implode(' ', $w), 'ενεργούς λογαριασμούς')) && str_contains(implode(' ', $w), 'έχει ήδη περάσει'), json_encode($w, JSON_UNESCAPED_UNICODE));

// Πακέτα
$plPrev = Settings::get('license.plans');
$e1 = LicenseChange::savePlan('Βασικό', []);
$e2 = LicenseChange::savePlan('  Αποθήκη  plus ', ['counts', 'receive', 'nope']);
$pl = LicenseChange::plans();
check('Πακέτα: ενσωματωμένα Βασικό/Πλήρες, αποθήκευση με καθαρό όνομα, άγνωστα modules αγνοούνται', $e1 !== null && $e2 === null && $pl['Βασικό'] === [] && $pl['Πλήρες'] === $codes
    && ($pl['Αποθήκη plus'] ?? null) === array_values(array_intersect(['counts', 'receive'], $codes)) && in_array('Αποθήκη plus', LicenseChange::savedPlans(), true));
LicenseChange::deletePlan('Αποθήκη plus');
check('Πακέτα: διαγραφή', !isset(LicenseChange::plans()['Αποθήκη plus']));
Settings::set('license.plans', $plPrev);

// Ιστορικό: τύπος, αλλαγές και modules από το κλειδί
$fakeKey = 'MYS1.' . rtrim(strtr(base64_encode((string) json_encode(['customer' => 'LcTest', 'users' => 3, 'terminals' => 3, 'modules' => ['tv']])), '+/', '-_'), '=') . '.sig';
$lid = Tenant::unguarded(static fn() => App::db()->insert('license_log', ['at' => '2026-12-01 10:00:00', 'by_user' => 'app:test', 'for_tenant' => 987654, 'customer' => 'LcTest',
    'users' => 3, 'terminals' => 3, 'named' => 0, 'expires' => null, 'install' => null, 'note' => 'x', 'lic_key' => $fakeKey, 'kind' => 'upgrade', 'changes' => json_encode(['Τερματικά: 2 → 3'])]));
$th = LicenseChange::tenantHistory(987654);
check('Ιστορικό εταιρείας: τύπος, αλλαγές, modules από το κλειδί, αναγνωριστικό', count($th) === 1 && $th[0]['kind'] === 'upgrade' && $th[0]['modules'] === ['tv']
    && $th[0]['changes'] === ['Τερματικά: 2 → 3'] && $th[0]['ref'] === LicenseChange::ref($fakeKey) && LicenseChange::asData($th[0])['modules'] === ['tv']
    && LicenseChange::formValues(LicenseChange::asData($th[0]))['modules_limit'] === '1');
Tenant::unguarded(static fn() => App::db()->run('DELETE FROM license_log WHERE id = ?', [$lid]));

// Συνολική εικόνα και σελίδες (χωρίς έκδοση: η έκδοση είναι κλειδωμένη στα tests)
$mx = LicenseChange::matrix([$tid]);
check('Πίνακας modules ανά εταιρεία: on / off / nolic για κάθε module', count($mx[$tid]) === count($codes) && !array_diff($mx[$tid], ['on', 'off', 'nolic'])
    && ($onMod === null || $mx[$tid][$onMod] === 'on'));
if (\App\Services\Tenants::allowed()) {
    $pv = \App\Services\Tenants::licensePreview($tid, ['users' => 3, 'terminals' => 2, 'named' => 0, 'expires' => '', 'modules_limit' => '1', 'modules' => ['counts']]);
    check('Προεπισκόπηση αλλαγής εταιρείας: σύγκριση χωρίς υπογραφή', $pv['ok'] && isset($pv['cmp']['kind']) && $pv['vals']['modules'] === ['counts'], json_encode($pv, JSON_UNESCAPED_UNICODE));
    $_SESSION['tenant_lic_preview'] = $pv + ['id' => $tid];
    $html = (new \App\Controllers\TenantsController())->licensePage((string) $tid);
    $idx = (new \App\Controllers\TenantsController())->index();
    check('Σελίδες: «Άδεια εταιρείας» με «Τι αλλάζει» και ιστορικό· Εταιρείες με πίνακα modules', str_contains($html, 'Τι αλλάζει') && str_contains($html, 'Ιστορικό αδειών')
        && str_contains($html, 'name="step" value="issue"') && str_contains($idx, 'Modules ανά εταιρεία') && str_contains($idx, '/tenants/' . $tid . '/license'));
}
