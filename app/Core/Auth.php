<?php
declare(strict_types=1);

namespace App\Core;

/** Σύνδεση με κωδικό ή PIN, ρόλοι και δικαιώματα. */
final class Auth
{
    /** ρόλος → [ετικέτα, δικαιώματα] ('*' = όλα) */
    public const ROLES = [
        'admin'      => ['Διαχειριστής', ['*']],
        'supervisor' => ['Υπεύθυνος', ['dashboard.view', 'orders.view', 'orders.sync', 'batches.create', 'batches.assign', 'batches.view_all', 'picking.run', 'execute.run', 'soft1.monitor']],
        'picker'     => ['Picker', ['orders.view', 'batches.create', 'picking.run']],
        'packer'     => ['Packer / εκτέλεση', ['orders.view', 'picking.run', 'execute.run']],
    ];

    private static ?array $user = null;

    public static function user(): ?array
    {
        if (self::$user === null && !empty($_SESSION['uid'])) {
            self::$user = App::db()->one('SELECT * FROM users WHERE id = ? AND active = 1', [(int) $_SESSION['uid']]);
            if (!self::$user) {
                unset($_SESSION['uid']);
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return isset(self::user()['id']) ? (int) self::user()['id'] : null;
    }

    public static function attempt(string $username, string $secret, string $mode): bool
    {
        $u = App::db()->one('SELECT * FROM users WHERE username = ? AND active = 1', [trim($username)]);
        $hash = $u ? ($mode === 'pin' ? $u['pin_hash'] : $u['password_hash']) : null;
        if (!$u || !$hash || !password_verify($secret, $hash)) {
            usleep(random_int(200000, 400000));   // επιβράδυνση brute force
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        self::$user = null;
        App::db()->update('users', ['last_login_at' => now()], 'id = ?', [$u['id']]);
        event('login', (string) $u['id'], ['mode' => $mode]);
        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        self::$user = null;
    }

    public static function can(string $perm): bool
    {
        $u = self::user();
        if (!$u) {
            return false;
        }
        $perms = self::ROLES[$u['role']][1] ?? [];
        return in_array('*', $perms, true) || in_array($perm, $perms, true);
    }

    public static function roleLabel(string $role): string
    {
        return self::ROLES[$role][0] ?? $role;
    }
}
