<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\License;
use App\Core\Sessions;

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
            'options' => $opts, 'license' => License::info()], 'blank');
    }

    public function login(): never
    {
        $mode = input('mode') === 'pin' ? 'pin' : 'password';
        $username = trim((string) input('username', ''));
        $_SESSION['login_mode'] = $mode;
        $_SESSION['login_user'] = $username;
        $opt = array_intersect_key(array_filter((array) ($_POST['opt'] ?? [])), ['takeover' => 1, 'kick' => 1, 'replace' => 1]);
        $r = Auth::attempt($username, (string) input('secret', ''), $mode, $opt);
        if (!$r['ok']) {
            flash('error', $r['error']);
            $_SESSION['login_opts'] = $r['options'] ?? [];
            redirect('/login');
        }
        $to = $_SESSION['intended'] ?? '/';
        unset($_SESSION['intended'], $_SESSION['login_opts']);
        redirect(!empty(Auth::user()['must_change']) ? '/account/password' : $to);
    }

    public function logout(): never
    {
        Auth::logout();
        redirect('/login');
    }

    /** Ο λογαριασμός μου: αλλαγή κωδικού / PIN (υποχρεωτική όταν must_change). */
    public function account(): string
    {
        $u = Auth::user();
        $sessions = App::db()->all('SELECT s.*, t.name AS terminal_name FROM user_sessions s LEFT JOIN terminals t ON t.id = s.terminal_id WHERE s.user_id = ? ORDER BY s.id DESC LIMIT 10', [$u['id']]);
        return view('auth/account', ['title' => 'Ο λογαριασμός μου', 'nav' => 'account', 'u' => $u, 'sessions' => $sessions, 'forced' => (bool) $u['must_change']]);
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
                foreach ($db->column('SELECT id FROM user_sessions WHERE user_id = ? AND ended_at IS NULL AND id <> ?', [$u['id'], (int) ($_SESSION['sess'] ?? 0)]) as $sid) {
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
