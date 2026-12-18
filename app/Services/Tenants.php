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
            "SELECT id, username, name, role, active, must_change FROM users WHERE tenant_id = {T} ORDER BY CASE WHEN role = 'admin' THEN 0 ELSE 1 END, active DESC, username",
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
    public static function license(int $id, array $in): array
    {
        $t = Tenant::find($id);
        if (!$t) {
            return ['ok' => false, 'error' => 'Δεν βρέθηκε η εταιρεία.'];
        }
        if (!LicenseIssuer::unlocked()) {
            return ['ok' => false, 'error' => 'Ξεκλειδώστε πρώτα την έκδοση αδειών (σελίδα «Άδεια χρήσης»).'];
        }
        $data = ['customer' => (string) $t['name'], 'users' => (int) ($in['users'] ?? 0), 'terminals' => (int) ($in['terminals'] ?? 0),
            'named' => (int) ($in['named'] ?? 0), 'expires' => trim((string) ($in['expires'] ?? '')), 'note' => 'tenant ' . $t['code'] . (trim((string) ($in['note'] ?? '')) !== '' ? ' · ' . trim((string) $in['note']) : ''),
            'install' => Tenant::as($id, static fn() => License::installId())];
        if ($err = LicenseIssuer::validate($data)) {
            return ['ok' => false, 'error' => implode(' ', $err)];
        }
        $r = LicenseIssuer::issue($data, $id);
        Tenant::as($id, static function () use ($r) {
            Settings::set('license.key', $r['key']);
            License::reset();
            Audit::log('license.install', null, ['users' => $r['data']['users'], 'terminals' => $r['data']['terminals'], 'expires' => $r['data']['expires'], 'by' => 'super admin'],
                'Εγκατάσταση άδειας από τον super admin', 'security', 'security');
        });
        return ['ok' => true, 'key' => $r['key']];
    }
}
