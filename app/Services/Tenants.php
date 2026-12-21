<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\License;
use App\Core\LicenseIssuer;
use App\Core\Settings;
use App\Core\Tenant;

/** Διαχείριση εταιρειών (tenants) από τον super admin: δημιουργία, στοιχεία, ενεργοποίηση, άδεια χρήσης. */
final class Tenants
{
    /** Ο τρέχων χρήστης διαχειρίζεται εταιρείες; */
    public static function allowed(): bool
    {
        return Tenant::isSuper() && Auth::can('tenants.manage');
    }

    /** Λίστα με σύνοψη ανά εταιρεία. @return list<array<string, mixed>> */
    public static function overview(): array
    {
        $db = App::db();
        $out = [];
        foreach (Tenant::all() as $t) {
            $id = (int) $t['id'];
            $t += Tenant::as($id, static fn() => [
                'n_users' => (int) $db->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND active = 1'),
                'n_open' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
                'online' => (int) $db->value('SELECT COUNT(*) FROM user_sessions WHERE tenant_id = {T} AND ended_at IS NULL'),
                'last_sync' => Settings::meta('last_sync'),
                'soft1' => App::config('soft1.mode') === 'live' ? (string) App::config('soft1.url') : '',
                'license' => License::info(),
                'install_id' => License::installId(),
                'company' => (string) (Settings::get('app.company_name') ?? ''),
            ]);
            $out[] = $t;
        }
        return $out;
    }

    /** @return string|null σφάλμα */
    private static function codeProblem(string $code, ?int $except = null): ?string
    {
        if (!preg_match(Tenant::CODE_RE, $code)) {
            return 'Ο κωδικός εταιρείας: 2–30 λατινικοί χαρακτήρες, αριθμοί, - ή _ (π.χ. «eshop1»).';
        }
        $other = Tenant::byCode($code);
        if ($other && (int) $other['id'] !== $except) {
            return 'Ο κωδικός «' . $code . '» χρησιμοποιείται ήδη.';
        }
        return null;
    }

    /**
     * Νέα εταιρεία με τον πρώτο διαχειριστή της (αλλάζει κωδικό στην πρώτη σύνδεση).
     * @return array{ok:bool, error?:string, id?:int}
     */
    public static function create(array $in): array
    {
        $code = trim((string) ($in['code'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        $user = trim((string) ($in['admin_user'] ?? ''));
        $pw = (string) ($in['admin_password'] ?? '');
        if ($e = self::codeProblem($code)) {
            return ['ok' => false, 'error' => $e];
        }
        if ($name === '' || mb_strlen($name) > 150) {
            return ['ok' => false, 'error' => 'Γράψτε την επωνυμία της εταιρείας.'];
        }
        if (!preg_match('/^[\p{L}\p{N}._-]{3,60}$/u', $user)) {
            return ['ok' => false, 'error' => 'Όνομα χρήστη διαχειριστή: 3–60 χαρακτήρες χωρίς κενά.'];
        }
        if ($e = Auth::passwordProblem($pw, $user)) {
            return ['ok' => false, 'error' => 'Κωδικός διαχειριστή: ' . $e];
        }
        $db = App::db();
        $id = $db->insert('tenants', ['code' => $code, 'name' => $name, 'active' => 1, 'is_super' => 0, 'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 255) ?: null,
            'created_at' => now(), 'created_by' => Auth::user()['username'] ?? null]);
        Tenant::as($id, static function () use ($db, $user, $name, $in, $pw) {
            Auth::roles();   // προεπιλεγμένοι ρόλοι της νέας εταιρείας
            $db->insert('users', ['username' => $user, 'name' => trim((string) ($in['admin_name'] ?? '')) ?: 'Διαχειριστής', 'role' => 'admin',
                'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'active' => 1, 'must_change' => 1, 'created_at' => now()]);
            Settings::setMeta('defaults_checked', '1');
            Settings::setMeta('perms_batches_delete', '1');
            Settings::set('app.company_name', $name);
            Audit::log('tenant.created', null, ['by_tenant' => 1], 'Δημιουργία εταιρείας από τον super admin', 'security', 'security');
        });
        Audit::log('tenant.create', (string) $id, ['code' => $code, 'name' => $name, 'admin' => $user], 'Νέα εταιρεία «' . $name . '» (' . $code . ')', 'security', 'security');
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Χρήστες της εταιρείας για αλλαγή κωδικού (πρώτα οι διαχειριστές).
     * @return list<array{id:int, username:string, name:string, role:string, active:int, must_change:int}>
     */
    public static function users(int $id): array
    {
        return Tenant::as($id, static fn() => App::db()->all(
            "SELECT u.id, u.username, u.name, u.role, u.active, u.must_change, u.linked_from, COALESCE(r.label, u.role) AS role_label FROM users u LEFT JOIN roles r ON r.tenant_id = {T} AND r.code = u.role
              WHERE u.tenant_id = {T} ORDER BY CASE WHEN u.role = 'admin' THEN 0 ELSE 1 END, u.active DESC, u.username",
        ));
    }

    /**
     * Νέος κωδικός για χρήστη άλλης (ή της ίδιας) εταιρείας από τον super admin. Ξεκλειδώνει τον λογαριασμό
     * και κλείνει τις συνδέσεις του (εκτός από την τρέχουσα, αν αλλάζει τον δικό του).
     * @return string|null σφάλμα
     */
    public static function setPassword(int $id, int $userId, string $pw, string $pw2, bool $mustChange, string $pin = '', string $pin2 = ''): ?string
    {
        $t = Tenant::find($id);
        if (!$t) {
            return 'Δεν βρέθηκε η εταιρεία.';
        }
        $me = Auth::id();
        $mySess = (int) ($_SESSION['sess'] ?? 0);
        $self = Tenant::id() === $id;
        $err = Tenant::as($id, static function () use ($userId, $pw, $pw2, $mustChange, $pin, $pin2, $me, $mySess, $self): ?string {
            $db = App::db();
            $u = $db->one('SELECT id, username, name FROM users WHERE tenant_id = {T} AND id = ?', [$userId]);
            if (!$u) {
                return 'Επιλέξτε χρήστη της εταιρείας.';
            }
            $pin = trim($pin);
            if ($pw === '' && $pin === '') {
                return 'Γράψτε νέο κωδικό ή νέο PIN (ή και τα δύο).';
            }
            $data = ['failed_logins' => 0, 'locked_until' => null];
            if ($pw !== '') {
                if ($pw !== $pw2) {
                    return 'Η επιβεβαίωση του κωδικού δεν ταιριάζει.';
                }
                if ($e = Auth::passwordProblem($pw, (string) $u['username'])) {
                    return $e;
                }
                $data['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            }
            if ($pin !== '') {
                if ($pin !== trim($pin2)) {
                    return 'Η επιβεβαίωση του PIN δεν ταιριάζει.';
                }
                if ($e = Auth::pinProblem($pin)) {
                    return $e;
                }
                $data['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
            }
            $own = $self && (int) $u['id'] === $me;
            $data['must_change'] = $mustChange && !$own ? 1 : 0;
            $db->update('users', $data, 'id = ?', [$u['id']]);
            $db->run("UPDATE user_sessions SET ended_at = ?, end_reason = 'password' WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL AND id <> ?",
                [now(), $u['id'], $own ? $mySess : 0]);
            $what = implode(' και ', array_filter([isset($data['password_hash']) ? 'κωδικός' : null, isset($data['pin_hash']) ? 'PIN' : null]));
            Audit::log('user.password_reset', (string) $u['id'], ['by_tenant' => 1, 'must_change' => $mustChange, 'password' => isset($data['password_hash']), 'pin' => isset($data['pin_hash'])],
                'Νέος ' . $what . ' από τον super admin για «' . $u['username'] . '»', 'security', 'security');
            return null;
        });
        if ($err === null) {
            Audit::log('tenant.password_reset', (string) $id, ['user' => $userId], 'Αλλαγή κωδικού χρήστη στην εταιρεία «' . $t['name'] . '»', 'security', 'security');
        }
        return $err;
    }

    /**
     * Ενεργοποίηση / απενεργοποίηση χρήστη εταιρείας από τον super admin.
     * Όχι ο εαυτός σας, όχι ο τελευταίος ενεργός διαχειριστής· η ενεργοποίηση τηρεί το όριο λογαριασμών της άδειας.
     * @return string|null σφάλμα
     */
    public static function setUserActive(int $id, int $userId, bool $active): ?string
    {
        $t = Tenant::find($id);
        if (!$t) {
            return 'Δεν βρέθηκε η εταιρεία.';
        }
        $me = Auth::id();
        $self = Tenant::id() === $id;
        $err = Tenant::as($id, static function () use ($userId, $active, $me, $self): ?string {
            $db = App::db();
            $u = $db->one('SELECT id, username, role, active FROM users WHERE tenant_id = {T} AND id = ?', [$userId]);
            if (!$u) {
                return 'Ο χρήστης δεν βρέθηκε.';
            }
            if ((bool) (int) $u['active'] === $active) {
                return null;
            }
            if (!$active) {
                if ($self && (int) $u['id'] === $me) {
                    return 'Δεν μπορείτε να απενεργοποιήσετε τον δικό σας λογαριασμό.';
                }
                if ($u['role'] === 'admin' && (int) $db->value("SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND role = 'admin' AND active = 1 AND id <> ?", [$u['id']]) === 0) {
                    return 'Είναι ο τελευταίος ενεργός διαχειριστής της εταιρείας· ενεργοποιήστε πρώτα άλλον διαχειριστή.';
                }
            } else {
                $lic = License::info();
                if ($lic['named'] > 0 && (int) $db->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND active = 1') >= $lic['named']) {
                    return 'Η άδεια της εταιρείας επιτρέπει ' . $lic['named'] . ' ενεργούς λογαριασμούς· απενεργοποιήστε πρώτα κάποιον.';
                }
            }
            $db->update('users', ['active' => $active ? 1 : 0] + ($active ? ['failed_logins' => 0, 'locked_until' => null] : []), 'id = ?', [$u['id']]);
            if (!$active) {
                $db->run("UPDATE user_sessions SET ended_at = ?, end_reason = 'user_disabled' WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL", [now(), $u['id']]);
            }
            Audit::log($active ? 'user.enable' : 'user.disable', (string) $u['id'], ['by_tenant' => 1],
                ($active ? 'Ενεργοποίηση' : 'Απενεργοποίηση') . ' χρήστη «' . $u['username'] . '» από τον super admin', 'security', 'security');
            return null;
        });
        if ($err === null) {
            Audit::log('tenant.user_active', (string) $id, ['user' => $userId, 'active' => $active], ($active ? 'Ενεργοποίηση' : 'Απενεργοποίηση') . ' χρήστη στην εταιρεία «' . $t['name'] . '»', 'security', 'security');
        }
        return $err;
    }

    /** Ρόλοι εταιρείας με πλήθος χρηστών: [code => [label, perms, system, users]] */
    public static function roles(int $id): array
    {
        return Tenant::as($id, static function (): array {
            $n = [];
            foreach (App::db()->all('SELECT role, COUNT(*) c FROM users WHERE tenant_id = {T} GROUP BY role') as $r) {
                $n[$r['role']] = (int) $r['c'];
            }
            $out = [];
            foreach (Auth::roles() as $code => $r) {
                $out[$code] = [$r[0], $r[1], $r[2], $n[$code] ?? 0];
            }
            return $out;
        });
    }

    /** Αλλαγή ρόλου χρήστη εταιρείας. @return string|null σφάλμα */
    public static function setUserRole(int $id, int $userId, string $role): ?string
    {
        if (!Tenant::find($id)) {
            return 'Δεν βρέθηκε η εταιρεία.';
        }
        $me = Auth::id();
        $self = Tenant::id() === $id;
        return Tenant::as($id, static function () use ($userId, $role, $me, $self): ?string {
            $db = App::db();
            $u = $db->one('SELECT id, username, role, active FROM users WHERE tenant_id = {T} AND id = ?', [$userId]);
            $roles = Auth::roles();
            if (!$u || !isset($roles[$role])) {
                return 'Ο χρήστης ή ο ρόλος δεν βρέθηκε.';
            }
            if ($u['role'] === $role) {
                return null;
            }
            if ($self && (int) $u['id'] === $me) {
                return 'Δεν αλλάζετε τον ρόλο του δικού σας λογαριασμού.';
            }
            if ($u['role'] === 'admin' && (int) $u['active']
                && (int) $db->value("SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND role = 'admin' AND active = 1 AND id <> ?", [$u['id']]) === 0) {
                return 'Είναι ο τελευταίος ενεργός διαχειριστής της εταιρείας· ορίστε πρώτα άλλον διαχειριστή.';
            }
            $db->update('users', ['role' => $role], 'id = ?', [$u['id']]);
            Audit::log('user.role', (string) $u['id'], ['from' => $u['role'], 'to' => $role, 'by_tenant' => 1],
                'Ρόλος «' . $u['username'] . '»: ' . ($roles[$u['role']][0] ?? $u['role']) . ' → ' . $roles[$role][0] . ' (super admin)', 'security', 'users');
            return null;
        });
    }

    /** @return string|null σφάλμα */
    public static function update(int $id, array $in): ?string
    {
        $t = Tenant::find($id);
        if (!$t) {
            return 'Δεν βρέθηκε η εταιρεία.';
        }
        $code = trim((string) ($in['code'] ?? $t['code']));
        $name = trim((string) ($in['name'] ?? $t['name']));
        if ($e = self::codeProblem($code, $id)) {
            return $e;
        }
        if ($name === '') {
            return 'Γράψτε την επωνυμία της εταιρείας.';
        }
        $active = array_key_exists('active', $in) ? ((int) $in['active'] ? 1 : 0) : (int) $t['active'];
        if ((int) $t['is_super'] && !$active) {
            return 'Η εταιρεία super admin δεν απενεργοποιείται.';
        }
        App::db()->update('tenants', ['code' => $code, 'name' => $name, 'active' => $active, 'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 255) ?: null], 'id = ?', [$id]);
        if (!$active && (int) $t['active']) {
            // αποσύνδεση όλων των χρηστών της
            Tenant::as($id, static fn() => App::db()->run("UPDATE user_sessions SET ended_at = ?, end_reason = 'tenant_off' WHERE tenant_id = {T} AND ended_at IS NULL", [now()]));
        }
        Audit::log('tenant.update', (string) $id, ['code' => $code, 'name' => $name, 'active' => $active, 'was' => ['code' => $t['code'], 'name' => $t['name'], 'active' => (int) $t['active']]],
            'Εταιρεία «' . $name . '»: ' . ($active !== (int) $t['active'] ? ($active ? 'ενεργοποίηση' : 'απενεργοποίηση') : 'αλλαγή στοιχείων'), 'security', 'security');
        return null;
    }

    /**
     * Έκδοση και εγκατάσταση άδειας σε εταιρεία (δεσμευμένη στο Install ID της).
     * @return array{ok:bool, error?:string, key?:string}
     */
    /** Τα στοιχεία της φόρμας άδειας (με το όνομα της εταιρείας ως πελάτη). */
    private static function licenseInput(array $t, array $in): array
    {
        $note = trim((string) ($in['note'] ?? ''));
        if ($rid = (int) ($in['restore'] ?? 0)) {
            $at = Tenant::unguarded(static fn() => App::db()->value('SELECT at FROM license_log WHERE id = ? AND for_tenant = ?', [$rid, (int) $t['id']]));
            $note = $at ? trim('επαναφορά έκδοσης ' . date('d/m/Y H:i', strtotime((string) $at)) . ($note !== '' ? ' · ' . $note : '')) : $note;
        }
        return ['customer' => (string) $t['name'], 'users' => (int) ($in['users'] ?? 0), 'terminals' => (int) ($in['terminals'] ?? 0),
            'named' => (int) ($in['named'] ?? 0), 'expires' => trim((string) ($in['expires'] ?? '')), 'note' => 'tenant ' . $t['code'] . ($note !== '' ? ' · ' . mb_substr($note, 0, 150) : ''),
            'install' => Tenant::as((int) $t['id'], static fn() => License::installId()),
            'modules_limit' => !empty($in['modules_limit']), 'modules' => (array) ($in['modules'] ?? [])];
    }

    /**
     * «Τι αλλάζει» πριν την έκδοση: σύγκριση με την τρέχουσα άδεια της εταιρείας και προειδοποιήσεις. Δεν υπογράφει τίποτα.
     * @return array{ok:bool, error?:string, vals:array, cmp?:array, warnings?:list<string>, new?:array}
     */
    public static function licensePreview(int $id, array $in): array
    {
        $vals = array_intersect_key($in, array_flip(['users', 'terminals', 'named', 'expires', 'note', 'modules_limit', 'modules', 'restore']));
        $vals['modules'] = LicenseIssuer::moduleList((array) ($vals['modules'] ?? []));
        $t = Tenant::find($id);
        if (!$t) {
            return ['ok' => false, 'error' => 'Δεν βρέθηκε η εταιρεία.', 'vals' => $vals];
        }
        $data = self::licenseInput($t, $in);
        if ($err = LicenseIssuer::validate($data)) {
            return ['ok' => false, 'error' => implode(' ', $err), 'vals' => $vals];
        }
        $cur = \App\Services\LicenseChange::current(Tenant::as($id, static fn() => License::info()));
        $new = \App\Services\LicenseChange::fromInput($in);
        $cmp = \App\Services\LicenseChange::compare($cur, $new);
        return ['ok' => true, 'vals' => $vals, 'new' => $new, 'cmp' => $cmp, 'warnings' => \App\Services\LicenseChange::warnings($id, $cur, $new, $cmp)];
    }

    public static function license(int $id, array $in): array
    {
        $t = Tenant::find($id);
        if (!$t) {
            return ['ok' => false, 'error' => 'Δεν βρέθηκε η εταιρεία.'];
        }
        if (!LicenseIssuer::unlocked()) {
            return ['ok' => false, 'error' => 'Ξεκλειδώστε πρώτα την έκδοση αδειών (σελίδα «Άδεια χρήσης»).'];
        }
        $data = self::licenseInput($t, $in);
        if ($err = LicenseIssuer::validate($data)) {
            return ['ok' => false, 'error' => implode(' ', $err)];
        }
        $r = LicenseIssuer::issue($data, $id, \App\Services\LicenseChange::current(Tenant::as($id, static fn() => License::info())));
        Tenant::as($id, static function () use ($r) {
            Settings::set('license.key', $r['key']);
            License::reset();
            Audit::log('license.install', null, ['users' => $r['data']['users'], 'terminals' => $r['data']['terminals'], 'expires' => $r['data']['expires'], 'by' => 'super admin'],
                'Εγκατάσταση άδειας από τον super admin', 'security', 'security');
        });
        return ['ok' => true, 'key' => $r['key'], 'kind' => $r['kind'], 'changes' => $r['changes']];
    }
}
