<?php
declare(strict_types=1);

namespace Modules\Menus;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Icons;
use App\Core\Menu;

/** Σελίδες του Menu builder. Views: «@menus/…» → modules/menus/views/. */
final class Controller
{
    public function index(): string
    {
        return view('@menus/index', [
            'title' => 'Menu builder', 'nav' => 'settings',
            'menus' => Store::all(), 'usage' => Store::usage(), 'assign' => Store::assignments(),
            'roles' => Auth::roles(), 'users' => self::users(),
            'tenants' => \App\Services\Tenants::allowed() ? array_values(array_filter(\App\Core\Tenant::all(true), static fn($t) => (int) $t['id'] !== \App\Core\Tenant::id())) : [],
        ]);
    }

    /** Νέο μενού από πρότυπο (ή αντίγραφο υπάρχοντος). */
    public function create(): never
    {
        $tpl = (string) input('template', 'default');
        if (!isset(Store::TEMPLATES[$tpl])) {
            $tpl = 'default';
        }
        [$side, $foot] = Store::template($tpl);
        $name = trim((string) input('name', '')) ?: Store::TEMPLATES[$tpl][0];
        $id = Store::create(Store::freeName($name), $side, $foot, [], 'Δημιουργία από «' . Store::TEMPLATES[$tpl][0] . '»');
        Audit::log('menus.create', (string) $id, ['template' => $tpl], 'Νέο μενού «' . $name . '»', 'info', 'menus');
        redirect('/m/menus/' . $id);
    }

    public function edit(string $id): string
    {
        $m = Store::find((int) $id) ?? abort(404, 'Το μενού δεν βρέθηκε.');
        $usage = Store::usage()[$m['id']] ?? ['users' => 0, 'roles' => [], 'tenant' => false];
        return view('@menus/builder', [
            'title' => 'Μενού · ' . $m['name'], 'nav' => 'settings', 'menu' => $m, 'usage' => $usage,
            'catalog' => Menu::catalogClient(), 'icons' => Icons::names(), 'defaultSide' => Menu::clean(Menu::defaultSide()),
            'defaultFoot' => Menu::cleanFoot(Menu::defaultFoot()), 'roles' => Auth::roles(), 'users' => self::users(),
            'versions' => Store::versions($m['id']),
        ]);
    }

    /** Αποθήκευση από τον builder (fetch): data = JSON {name, side, foot, opts}. */
    public function save(string $id): never
    {
        $m = Store::find((int) $id) ?? json_out(['ok' => false, 'error' => 'Το μενού δεν βρέθηκε.'], 404);
        $d = json_decode((string) input('data', ''), true);
        if (!is_array($d) || !isset($d['side']) || !is_array($d['side'])) {
            json_out(['ok' => false, 'error' => 'Μη έγκυρα δεδομένα μενού.'], 422);
        }
        $side = Menu::clean($d['side']);
        if (!$side) {
            json_out(['ok' => false, 'error' => 'Το πλαϊνό μενού δεν μπορεί να είναι άδειο: προσθέστε τουλάχιστον μία σελίδα.'], 422);
        }
        $foot = array_key_exists('foot', $d) && is_array($d['foot']) ? $d['foot'] : null;
        $saved = Store::save($m['id'], (string) ($d['name'] ?? $m['name']), $side, $foot, (array) ($d['opts'] ?? []), mb_substr(trim((string) ($d['note'] ?? '')), 0, 120));
        Audit::log('menus.save', (string) $m['id'], ['nodes' => count(Menu::keys($side))], 'Αποθήκευση μενού «' . $saved['name'] . '»', 'info', 'menus');
        json_out(['ok' => true, 'menu' => ['name' => $saved['name'], 'side' => $saved['side'], 'foot' => $saved['foot'], 'opts' => $saved['opts']],
            'versions' => array_slice(Store::versions($m['id']), 0, Store::KEEP_VERSIONS), 'at' => date('H:i')]);
    }

    public function delete(string $id): never
    {
        $m = Store::find((int) $id) ?? abort(404);
        Store::delete($m['id']);
        Audit::log('menus.delete', (string) $m['id'], [], 'Διαγραφή μενού «' . $m['name'] . '»', 'warning', 'menus');
        flash('success', 'Το μενού «' . $m['name'] . '» διαγράφηκε. Όσοι το είχαν βλέπουν πλέον το επόμενο που τους αντιστοιχεί.');
        redirect('/m/menus');
    }

    public function duplicate(string $id): never
    {
        $new = Store::duplicate((int) $id) ?? abort(404);
        flash('success', 'Δημιουργήθηκε αντίγραφο.');
        redirect('/m/menus/' . $new);
    }

    public function export(string $id): never
    {
        $d = Store::export((int) $id) ?? abort(404);
        $slug = (string) (int) $id . '-' . date('Ymd');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="menu-' . $slug . '.json"');
        echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public function import(): never
    {
        $json = '';
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name']) && (int) $_FILES['file']['size'] < 512 * 1024) {
            $json = (string) file_get_contents($_FILES['file']['tmp_name']);
        }
        $json = $json !== '' ? $json : (string) input('json', '');
        $r = Store::import($json);
        if (is_string($r)) {
            flash('error', $r);
            redirect('/m/menus');
        }
        flash('success', 'Το μενού εισήχθη.');
        redirect('/m/menus/' . $r);
    }

    /** Αναθέσεις: εταιρεία, ρόλοι, χρήστες. */
    public function assign(): never
    {
        $n = Store::setAssignments((int) input('tenant', 0) ?: null, (array) input('role', []), (array) input('user', []));
        Audit::log('menus.assign', null, ['count' => $n], 'Αναθέσεις μενού: ' . $n, 'info', 'menus');
        flash('success', $n ? 'Οι αναθέσεις αποθηκεύτηκαν (' . $n . '). Ισχύουν από την επόμενη σελίδα που θα ανοίξει κάθε χρήστης.' : 'Καμία ανάθεση: όλοι βλέπουν το μενού της εφαρμογής.');
        redirect('/m/menus#assign');
    }

    /** Αντιγραφή σε άλλες εταιρείες (πάροχος). */
    public function copy(string $id): never
    {
        if (!\App\Services\Tenants::allowed()) {
            abort(403);
        }
        $m = Store::find((int) $id) ?? abort(404);
        $res = Store::copyToTenants($m['id'], (array) input('tenants', []), (bool) input('as_default'));
        if (!$res) {
            flash('info', 'Δεν επιλέχθηκε εταιρεία.');
        } else {
            $ok = array_filter($res, static fn($r) => $r[1]);
            Audit::log('menus.copy', (string) $m['id'], ['tenants' => array_column($res, 0)], 'Αντιγραφή μενού «' . $m['name'] . '» σε ' . count($ok) . ' εταιρείες', 'info', 'menus');
            flash(count($ok) === count($res) ? 'success' : 'warning', implode(' · ', array_map(static fn($r) => $r[0] . ': ' . $r[2], $res)));
        }
        redirect('/m/menus');
    }

    /** Ζωντανή προεπισκόπηση: το ίδιο HTML με την πλαϊνή μπάρα, ως ρόλος / χρήστης. */
    public function preview(): never
    {
        $d = json_decode((string) input('data', ''), true);
        if (!is_array($d)) {
            json_out(['ok' => false], 422);
        }
        $as = (string) input('as', 'me');
        $perms = ['*'];
        $label = 'Όλα τα δικαιώματα';
        if ($as === 'me') {
            $perms = Auth::permsFor(user());
            $label = 'Εσείς';
        } elseif (str_starts_with($as, 'role:') && isset(Auth::roles()[substr($as, 5)])) {
            $perms = Auth::roles()[substr($as, 5)][1];
            $label = 'Ρόλος ' . Auth::roles()[substr($as, 5)][0];
        } elseif (str_starts_with($as, 'user:')) {
            $u = App::db()->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [(int) substr($as, 5)]);
            if ($u) {
                $perms = Auth::permsFor($u);
                $label = $u['name'];
            }
        }
        $opts = Store::opts((array) ($d['opts'] ?? []));
        $opts['known'] = array_keys(Menu::catalog());
        $side = Menu::clean((array) ($d['side'] ?? []));
        $foot = array_key_exists('foot', $d) && is_array($d['foot']) ? Menu::cleanFoot($d['foot']) : null;
        $hidden = array_values(array_unique(array_filter(Menu::keys($side), static fn($k) => !Menu::allowed($k, $perms))));
        json_out([
            'ok' => true, 'label' => $label,
            'side' => Menu::renderSide($side, (string) input('nav', ''), $opts, $perms),
            'foot' => array_map(static fn($f) => ['icon' => icon($f[2], 19), 'label' => $f[3], 'count' => $f[4]], Menu::footItems($foot, $perms)),
            'hidden' => $hidden,
        ]);
    }

    public function version(string $id, string $vid): never
    {
        $v = Store::version((int) $id, (int) $vid) ?? json_out(['ok' => false], 404);
        json_out(['ok' => true, 'menu' => ['name' => $v['name'], 'side' => $v['side'], 'foot' => $v['foot'], 'opts' => $v['opts']]]);
    }

    /** @return list<array{id:int,name:string,username:string,role:string,active:int}> */
    private static function users(): array
    {
        return App::db()->all('SELECT id, name, username, role, active FROM users WHERE tenant_id = {T} ORDER BY active DESC, name');
    }
}
