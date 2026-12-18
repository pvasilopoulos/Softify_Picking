<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;

final class AuthController
{
    public function form(): string
    {
        if (Auth::user()) {
            redirect('/');
        }
        return view('auth/login', ['title' => 'Σύνδεση', 'mode' => $_SESSION['login_mode'] ?? 'password', 'username' => $_SESSION['login_user'] ?? ''], 'blank');
    }

    public function login(): never
    {
        $mode = input('mode') === 'pin' ? 'pin' : 'password';
        $username = trim((string) input('username', ''));
        $_SESSION['login_mode'] = $mode;
        $_SESSION['login_user'] = $username;
        if (!Auth::attempt($username, (string) input('secret', ''), $mode)) {
            flash('error', $mode === 'pin' ? 'Λάθος χρήστης ή PIN.' : 'Λάθος όνομα χρήστη ή κωδικός.');
            redirect('/login');
        }
        $to = $_SESSION['intended'] ?? '/';
        unset($_SESSION['intended']);
        redirect($to);
    }

    public function logout(): never
    {
        Auth::logout();
        redirect('/login');
    }
}
