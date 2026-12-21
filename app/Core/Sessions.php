<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Ενεργές συνεδρίες και τερματικά.
 * Τερματικό = browser/συσκευή, αναγνωρίζεται από μόνιμο cookie (mysdev). Καταχωρείται στην πρώτη επιτυχημένη σύνδεση.
 * Συνεδρία = σύνδεση χρήστη σε τερματικό· θεωρείται ενεργή όσο υπάρχει δραστηριότητα μέσα στο όριο αδράνειας.
 */
final class Sessions
{
    private const COOKIE = 'mysdev';
    private const TOUCH_SEC = 30;

    private static ?array $terminal = null;
    private static bool $terminalLoaded = false;

    /** Νέο tenant: το τερματικό ξαναδιαβάζεται (τα τερματικά είναι ανά εταιρεία). */
    public static function reset(): void
    {
        self::$terminal = null;
        self::$terminalLoaded = false;
    }

    public static function idleMinutes(): int
    {
        return max(5, (int) (Settings::get('security.idle_minutes') ?? 30));
    }

    public static function singleSession(): bool
    {
        return (bool) (Settings::get('security.single_session') ?? true);
    }

    /** Μόνιμο αναγνωριστικό συσκευής (δημιουργείται αν λείπει). */
    public static function deviceId(bool $create = true): ?string
    {
        $d = (string) ($_COOKIE[self::COOKIE] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $d)) {
            return $d;
        }
        if (!$create) {
            return null;
        }
        $d = bin2hex(random_bytes(16));
        $_COOKIE[self::COOKIE] = $d;
        if (!headers_sent() && PHP_SAPI !== 'cli') {
            setcookie(self::COOKIE, $d, ['expires' => time() + 86400 * 3650, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        }
        return $d;
    }

    /** Το τερματικό αυτού του browser (αν έχει καταχωρηθεί). */
    public static function terminal(): ?array
    {
        if (!self::$terminalLoaded) {
            self::$terminalLoaded = true;
            $d = self::deviceId(false);
            self::$terminal = $d ? App::db()->one('SELECT * FROM terminals WHERE tenant_id = {T} AND device = ?', [$d]) : null;
        }
        return self::$terminal;
    }

    public static function terminalIdQuiet(): ?int
    {
        try {
            return isset(self::terminal()['id']) ? (int) self::terminal()['id'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Καταχώρηση του τρέχοντος τερματικού (καλείται μόνο μετά από επιτυχή έλεγχο άδειας). */
    public static function registerTerminal(?int $userId): array
    {
        $db = App::db();
        $dev = (string) self::deviceId(true);
        $now = now();
        $t = $db->one('SELECT * FROM terminals WHERE tenant_id = {T} AND device = ?', [$dev]);
        $data = ['ip' => Audit::ip(), 'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), 'last_seen' => $now, 'last_user' => $userId];
        if ($t) {
            $db->update('terminals', $data, 'id = ?', [$t['id']]);
        } else {
            $id = $db->insert('terminals', $data + ['device' => $dev, 'status' => 'active', 'first_seen' => $now, 'name' => self::guessName()]);
            Audit::log('terminal.register', (string) $id, ['ip' => $data['ip'], 'agent' => self::agent($data['user_agent'])], 'Νέο τερματικό: ' . self::guessName(), 'security', 'security', $userId);
        }
        self::$terminalLoaded = false;
        return (array) self::terminal();
    }

    /** Συνεδρίες που μετρούν ως ενεργές (χωρίς λήξη και με πρόσφατη δραστηριότητα). */
    public static function active(): array
    {
        self::expire();
        return App::db()->all(
            'SELECT s.*, u.name AS user_name, u.username, u.role, t.name AS terminal_name, t.hostname, t.device
               FROM user_sessions s JOIN users u ON u.tenant_id = {T} AND u.id = s.user_id LEFT JOIN terminals t ON t.tenant_id = {T} AND t.id = s.terminal_id
              WHERE s.tenant_id = {T} AND s.ended_at IS NULL ORDER BY s.last_seen DESC',
        );
    }

    /** Λήξη συνεδριών που ξεπέρασαν το όριο αδράνειας. */
    public static function expire(): void
    {
        $limit = date('Y-m-d H:i:s', time() - self::idleMinutes() * 60);
        App::db()->run("UPDATE user_sessions SET ended_at = last_seen, end_reason = 'timeout' WHERE tenant_id = {T} AND ended_at IS NULL AND last_seen < ?", [$limit]);
    }

    /** @return array{users:int, terminals:int, sessions:int} */
    public static function usage(?int $exceptUser = null, ?int $exceptTerminal = null): array
    {
        $rows = self::active();
        $users = $terms = [];
        foreach ($rows as $r) {
            if ((int) $r['user_id'] !== $exceptUser) {
                $users[$r['user_id']] = true;
            }
        }
        foreach (App::db()->column("SELECT id FROM terminals WHERE tenant_id = {T} AND status = 'active'") as $t) {
            if ((int) $t !== $exceptTerminal) {
                $terms[$t] = true;
            }
        }
        return ['users' => count($users), 'terminals' => count($terms), 'sessions' => count($rows)];
    }

    public static function start(int $userId, string $mode, ?int $terminalId): int
    {
        $tok = bin2hex(random_bytes(16));
        $id = App::db()->insert('user_sessions', [
            'sid' => $tok, 'user_id' => $userId, 'terminal_id' => $terminalId, 'ip' => Audit::ip(),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), 'mode' => $mode,
            'started_at' => now(), 'last_seen' => now(),
        ]);
        $_SESSION['sess'] = $id;
        $_SESSION['sess_tok'] = $tok;
        $_SESSION['sess_touch'] = time();
        return $id;
    }

    public static function end(int $id, string $reason, ?int $by = null): void
    {
        App::db()->run('UPDATE user_sessions SET ended_at = ?, end_reason = ?, ended_by = ? WHERE tenant_id = {T} AND id = ? AND ended_at IS NULL', [now(), $reason, $by, $id]);
    }

    /** Έλεγχος της συνεδρίας του αιτήματος· επιστρέφει λόγο λήξης ή null αν είναι έγκυρη. */
    public static function validate(): ?string
    {
        $id = (int) ($_SESSION['sess'] ?? 0);
        if (!$id) {
            return 'missing';
        }
        $s = App::db()->one('SELECT * FROM user_sessions WHERE tenant_id = {T} AND id = ?', [$id]);
        if (!$s || !hash_equals((string) $s['sid'], (string) ($_SESSION['sess_tok'] ?? ''))) {
            return 'missing';
        }
        if ($s['ended_at'] !== null) {
            return (string) $s['end_reason'];
        }
        if (strtotime((string) $s['last_seen']) < time() - self::idleMinutes() * 60) {
            self::end($id, 'timeout');
            return 'timeout';
        }
        $t = self::terminal();
        if ($t && $t['status'] === 'blocked') {
            self::end($id, 'terminal_blocked');
            return 'terminal_blocked';
        }
        // Η ζωντανή ενημέρωση (/live) δεν είναι δραστηριότητα του χρήστη: δεν ανανεώνει το «τελευταία δραστηριότητα»
        $passive = strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') === '/live';
        if (!$passive && time() - (int) ($_SESSION['sess_touch'] ?? 0) >= self::TOUCH_SEC) {
            $_SESSION['sess_touch'] = time();
            App::db()->run('UPDATE user_sessions SET last_seen = ?, ip = ? WHERE tenant_id = {T} AND id = ?', [now(), Audit::ip(), $id]);
            if ($t) {
                App::db()->run('UPDATE terminals SET last_seen = ?, ip = ? WHERE tenant_id = {T} AND id = ?', [now(), Audit::ip(), $t['id']]);
            }
        }
        return null;
    }

    public static function endReasonText(?string $r): string
    {
        return match ($r) {
            'logout' => 'Αποσύνδεση',
            'timeout' => 'Αδράνεια',
            'kicked' => 'Αποσύνδεση από διαχειριστή',
            'takeover' => 'Σύνδεση από άλλο τερματικό',
            'replaced' => 'Νέα σύνδεση στο ίδιο τερματικό',
            'license' => 'Όριο άδειας',
            'terminal_blocked' => 'Αποκλεισμός τερματικού',
            'user_disabled' => 'Απενεργοποίηση χρήστη',
            'password' => 'Αλλαγή κωδικού',
            'self' => 'Από άλλο τερματικό σας',
            default => (string) $r,
        };
    }

    /** Σύντομη περιγραφή browser / λειτουργικού από το User-Agent. */
    public static function agent(?string $ua): string
    {
        $ua = (string) $ua;
        $b = match (true) {
            str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Firefox/') => 'Firefox', str_contains($ua, 'Safari/') => 'Safari', default => 'Browser',
        };
        $o = match (true) {
            str_contains($ua, 'Android') => 'Android', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Mac OS') => 'macOS', str_contains($ua, 'Linux') => 'Linux', default => '',
        };
        return trim($b . ($o ? ' · ' . $o : ''));
    }

    private static function guessName(): string
    {
        return self::agent($_SERVER['HTTP_USER_AGENT'] ?? '') . ' (' . (Audit::ip() ?? '?') . ')';
    }

    public static function resetCache(): void
    {
        self::$terminal = null;
        self::$terminalLoaded = false;
    }
}
