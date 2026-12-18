<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;

final class UsersController
{
    public function index(): string
    {
        $users = App::db()->all(
            "SELECT u.*, (SELECT COUNT(*) FROM events e WHERE e.user_id = u.id AND e.type = 'execute' AND e.at >= ?) AS today
               FROM users u ORDER BY u.active DESC, u.name",
            [date('Y-m-d 00:00:00')],
        );
        return view('users/index', ['title' => 'Χρήστες', 'nav' => 'users', 'users' => $users]);
    }

    public function form(?string $id = null): string
    {
        $u = $id !== null ? (App::db()->one('SELECT * FROM users WHERE id = ?', [(int) $id]) ?? abort(404)) : null;
        return view('users/form', ['title' => $u ? $u['name'] : 'Νέος χρήστης', 'nav' => 'users', 'u' => $u]);
    }

    public function save(): never
    {
        $db = App::db();
        $id = (int) input('id', 0);
        $username = trim((string) input('username', ''));
        $name = trim((string) input('name', ''));
        $role = (string) input('role', 'picker');
        $pw = (string) input('password', '');
        $pin = trim((string) input('pin', ''));
        $back = $id ? "/users/$id" : '/users/new';
        $err = [];
        if (!preg_match('/^[a-z0-9._-]{3,40}$/i', $username)) {
            $err[] = 'Όνομα χρήστη: 3–40 λατινικοί χαρακτήρες, αριθμοί ή . _ -';
        }
        if ($name === '') {
            $err[] = 'Γράψτε ονοματεπώνυμο.';
        }
        if (!isset(Auth::ROLES[$role])) {
            $err[] = 'Άγνωστος ρόλος.';
        }
        if ($db->value('SELECT 1 FROM users WHERE username = ? AND id <> ?', [$username, $id])) {
            $err[] = 'Το όνομα χρήστη υπάρχει ήδη.';
        }
        if ($pw !== '' && mb_strlen($pw) < 8) {
            $err[] = 'Ο κωδικός πρέπει να έχει τουλάχιστον 8 χαρακτήρες.';
        }
        if ($pin !== '' && !preg_match('/^\d{4,8}$/', $pin)) {
            $err[] = 'Το PIN πρέπει να είναι 4–8 ψηφία.';
        }
        if (!$id && $pw === '' && $pin === '') {
            $err[] = 'Ορίστε κωδικό ή PIN.';
        }
        if ($id === Auth::id() && (!input('active') || $role !== 'admin')) {
            $err[] = 'Δεν μπορείτε να απενεργοποιήσετε ή να υποβιβάσετε τον εαυτό σας.';
        }
        if ($err) {
            foreach ($err as $e) {
                flash('error', $e);
            }
            redirect($back);
        }
        $data = ['username' => $username, 'name' => $name, 'role' => $role, 'active' => input('active') ? 1 : 0, 'workstation_id' => (int) input('workstation_id', 0) ?: null];
        if ($pw !== '') {
            $data['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
        }
        if ($pin !== '') {
            $data['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
        }
        if ($id) {
            $db->update('users', $data, 'id = ?', [$id]);
        } else {
            $id = $db->insert('users', $data + ['created_at' => now()]);
        }
        event('user_save', (string) $id, ['role' => $role, 'active' => $data['active']]);
        flash('success', 'Ο χρήστης αποθηκεύτηκε.');
        redirect('/users');
    }
}
