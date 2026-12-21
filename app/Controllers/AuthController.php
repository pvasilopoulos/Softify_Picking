<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\License;
use App\Core\Sessions;
use App\Core\Tenant;

final class AuthController
{
    public function form(): string
    {
        if (Auth::user()) {
            redirect('/');
        }
        $opts = $_SESSION['login_opts'] ?? [];
        unset($_SESSION['login_opts']);
        return view('auth/login', ['title' => 'Σύνδεση', 'mode' => $_SESSION['login_mode'] ?? 'password', 'username' => $_SESSION['login_user'] ?? '',
            'options' => $opts, 'license' => License::info(),
            'multi' => Tenant::count() > 1, 'ms' => M365Controller::loginButton(), 'company' => $_SESSION['login_company'] ?? (string) ($_COOKIE['mys_co'] ?? '')], 'blank');
    }

    public function login(): never
    {
        $mode = input('mode') === 'pin' ? 'pin' : 'password';
        $username = trim((string) input('username', ''));
        $_SESSION['login_mode'] = $mode;
        $_SESSION['login_user'] = $username;
        // Εταιρεία (tenant): με μία μόνο εταιρεία ο κωδικός είναι προαιρετικός
        $code = trim((string) input('company', ''));
        $_SESSION['login_company'] = $code;
        $tenant = $code !== '' ? Tenant::byCode($code) : (Tenant::count() > 1 ? null : Tenant::find(1));
        if (!$tenant || !(int) $tenant['active']) {
            Audit::log('login.failed', null, ['company' => mb_substr($code, 0, 30), 'reason' => $tenant ? 'tenant_inactive' : 'unknown_tenant'], 'Αποτυχία σύνδεσης: εταιρεία «' . mb_substr($code, 0, 30) . '»', 'security', 'security');
            usleep(random_int(200000, 400000));
            flash('error', $code === '' ? 'Γράψτε τον κωδικό εταιρείας.' : ($tenant ? 'Η εταιρεία είναι απενεργοποιημένη.' : 'Λάθος κωδικός εταιρείας, όνομα χρήστη ή κωδικός.'));
            redirect('/login');
        }
        Tenant::set((int) $tenant['id']);
        $opt = array_intersect_key(array_filter((array) ($_POST['opt'] ?? [])), ['takeover' => 1, 'kick' => 1, 'replace' => 1]);
        $r = Auth::attempt($username, (string) input('secret', ''), $mode, $opt);
        if (!$r['ok']) {
            flash('error', $r['error']);
            $_SESSION['login_opts'] = $r['options'] ?? [];
            redirect('/login');
        }
        $_SESSION['tid'] = (int) $tenant['id'];
        $_SESSION['home'] = ['tid' => (int) $tenant['id'], 'uid' => (int) $_SESSION['uid']];
        // Η συσκευή θυμάται την εταιρεία (PDA / σταθμοί)
        setcookie('mys_co', (string) $tenant['code'], ['expires' => time() + 86400 * 365, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        $to = $_SESSION['intended'] ?? '/';
        unset($_SESSION['intended'], $_SESSION['login_opts'], $_SESSION['login_company']);
        redirect(!empty(Auth::user()['must_change']) ? '/account/password' : $to);
    }

    /** Αλλαγή εταιρείας για χρήστη με πρόσβαση σε πολλές (ορίζεται από τον super admin). */
    public function switchTenant(): never
    {
        $err = \App\Services\TenantAccess::switchTo((int) input('tenant', 0));
        if ($err !== null) {
            flash('error', $err);
            redirect($_SERVER['HTTP_REFERER'] ?? '/');
        }
        flash('success', 'Εργάζεστε τώρα στην εταιρεία «' . \App\Core\Tenant::name() . '».');
        redirect('/');
    }

    public function logout(): never
    {
        Auth::logout();
        redirect('/login');
    }

    /** Ο λογαριασμός μου: προφίλ, αλλαγή κωδικού / PIN (υποχρεωτική όταν must_change), συνδέσεις, προτιμήσεις. */
    public function account(): string
    {
        $u = Auth::user();
        $db = App::db();
        $sessions = $db->all('SELECT s.*, t.name AS terminal_name, t.hostname, b.name AS by_name FROM user_sessions s
                              LEFT JOIN terminals t ON t.tenant_id = {T} AND t.id = s.terminal_id
                              LEFT JOIN users b ON b.tenant_id = {T} AND b.id = s.ended_by
                              WHERE s.tenant_id = {T} AND s.user_id = ? ORDER BY s.id DESC LIMIT 30', [$u['id']]);
        $ws = !empty($u['workstation_id']) ? $db->one('SELECT id, name FROM workstations WHERE tenant_id = {T} AND id = ?', [(int) $u['workstation_id']]) : null;
        $prefs = json_decode((string) ($u['prefs'] ?? ''), true);
        $tenant = Tenant::find(Tenant::id());
        return view('auth/account', ['title' => 'Ο λογαριασμός μου', 'nav' => 'account', 'u' => $u, 'sessions' => $sessions, 'forced' => (bool) $u['must_change'],
            'perms' => Auth::permsFor($u), 'ws' => $ws, 'prefCount' => is_array($prefs) ? count($prefs) : 0,
            'tenants' => \App\Services\TenantAccess::available(), 'company' => (string) ($tenant['name'] ?? '')]);
    }

    /** Αποσύνδεση των υπόλοιπων συνεδριών μου (εκτός της τρέχουσας). */
    public function endOtherSessions(): never
    {
        $u = Auth::user();
        $n = 0;
        foreach (App::db()->column('SELECT id FROM user_sessions WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL AND id <> ?', [$u['id'], (int) ($_SESSION['sess'] ?? 0)]) as $sid) {
            Sessions::end((int) $sid, 'self', (int) $u['id']);
            $n++;
        }
        if ($n) {
            Audit::log('session.end_others', (string) $u['id'], ['count' => $n], 'Αποσύνδεση από ' . $n . ($n === 1 ? ' άλλο τερματικό' : ' άλλα τερματικά'), 'security', 'security');
        }
        flash($n ? 'success' : 'info', $n ? ($n === 1 ? 'Αποσυνδεθήκατε από 1 άλλο τερματικό.' : "Αποσυνδεθήκατε από {$n} άλλα τερματικά.") : 'Δεν υπήρχαν άλλες ενεργές συνδέσεις.');
        redirect('/account/password#acc-sessions');
    }

    /** Επαναφορά προτιμήσεων (ορατές στήλες λιστών κ.λπ.). */
    /** Μενού: ποιες ομάδες έκλεισε ο χρήστης (αποθηκεύεται στον λογαριασμό του, ισχύει σε κάθε συσκευή). */
    public function saveNav(): never
    {
        $clean = static fn(string $k): array => array_slice(array_values(array_unique(array_filter(array_map(static fn($x) => mb_substr(trim((string) $x), 0, 80), (array) input($k, []))))), 0, 60);
        $closed = $clean('closed');
        $open = $clean('open');   // ομάδες που είναι αρχικά κλειστές και τις άνοιξε ο χρήστης
        Auth::setPref('nav.closed', $closed ?: null);
        Auth::setPref('nav.open', $open ?: null);
        json_out(['ok' => true]);
    }

    public function resetPrefs(): never
    {
        $u = Auth::user();
        App::db()->update('users', ['prefs' => null], 'id = ?', [(int) $u['id']]);
        Audit::log('prefs.reset', (string) $u['id'], [], 'Επαναφορά προτιμήσεων λογαριασμού', 'info', 'users');
        flash('success', 'Οι προτιμήσεις επανήλθαν στις προεπιλογές.');
        redirect('/account/password#acc-prefs');
    }

    public function savePassword(): never
    {
        $u = Auth::user();
        $db = App::db();
        $cur = (string) input('current', '');
        $pw = (string) input('password', '');
        $pw2 = (string) input('password2', '');
        $pin = trim((string) input('pin', ''));
        $okCur = ($u['password_hash'] && password_verify($cur, (string) $u['password_hash'])) || ($u['pin_hash'] && password_verify($cur, (string) $u['pin_hash']));
        $err = [];
        if (!$okCur) {
            $err[] = 'Ο τρέχων κωδικός (ή PIN) δεν είναι σωστός.';
            Audit::log('password.failed', (string) $u['id'], [], 'Λάθος τρέχων κωδικός στην αλλαγή κωδικού', 'security', 'security');
        }
        if ($pw === '' && $pin === '') {
            $err[] = 'Γράψτε νέο κωδικό ή νέο PIN.';
        }
        if ($pw !== '') {
            if ($pw !== $pw2) {
                $err[] = 'Η επιβεβαίωση δεν ταιριάζει με τον νέο κωδικό.';
            } elseif ($p = Auth::passwordProblem($pw, (string) $u['username'])) {
                $err[] = $p;
            } elseif ($u['password_hash'] && password_verify($pw, (string) $u['password_hash'])) {
                $err[] = 'Ο νέος κωδικός είναι ίδιος με τον τρέχοντα.';
            }
        }
        if ($pin !== '' && ($p = Auth::pinProblem($pin))) {
            $err[] = $p;
        }
        $after = $u;
        if (!$err) {
            $data = [];
            if ($pw !== '') {
                $data['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
                $data['password_changed_at'] = now();
            }
            if ($pin !== '') {
                $data['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
            }
            $after = $data + $u;
            if (Auth::hasDefaultSecret($after)) {
                $err[] = $pw === '' ? 'Ο κωδικός σας είναι ακόμη ο αρχικός· αλλάξτε και τον κωδικό.' : 'Το PIN σας είναι ακόμη το αρχικό· αλλάξτε και το PIN.';
            } else {
                $data['must_change'] = 0;
                $db->update('users', $data, 'id = ?', [$u['id']]);
                // κλείνουν οι υπόλοιπες συνεδρίες του χρήστη
                foreach ($db->column('SELECT id FROM user_sessions WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL AND id <> ?', [$u['id'], (int) ($_SESSION['sess'] ?? 0)]) as $sid) {
                    Sessions::end((int) $sid, 'password', (int) $u['id']);
                }
                Audit::log('password.change', (string) $u['id'], ['password' => $pw !== '', 'pin' => $pin !== ''], 'Αλλαγή ' . implode(' και ', array_filter([$pw !== '' ? 'κωδικού' : null, $pin !== '' ? 'PIN' : null])), 'security', 'security');
                flash('success', 'Τα στοιχεία σύνδεσης άλλαξαν.');
                redirect('/');
            }
        }
        foreach ($err as $e) {
            flash('error', $e);
        }
        redirect('/account/password');
    }
}
