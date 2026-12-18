<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Έκδοση αδειών μέσα από τη σελίδα «Άδεια χρήσης» — ΜΟΝΟ στον υπολογιστή του εκδότη.
 * Χρησιμοποιεί τον φάκελο «MYS Licensing» (ιδιωτικό κλειδί + lib.php), που ΔΕΝ είναι μέρος της εφαρμογής:
 * σε server πελάτη δεν υπάρχει, άρα η ενότητα δεν εμφανίζεται καν.
 * Πρόσβαση: ρόλος Διαχειριστή + κωδικός super admin (κοινός με τη σελίδα start-web.cmd), ξεκλείδωμα για 15′.
 */
final class LicenseIssuer
{
    private const UNLOCK_SEC = 900;
    private const MAX_FAILS = 5;
    private const LOCK_SEC = 900;

    public static function dir(): string
    {
        return rtrim((string) (App::config('app.license_issuer') ?: dirname(ROOT) . '/MYS Licensing'), '/\\');
    }

    /** Υπάρχει εκδότης σε αυτόν τον υπολογιστή; */
    public static function available(): bool
    {
        return is_file(self::dir() . '/private.key') && is_file(self::dir() . '/lib.php');
    }

    /** Μόνο Διαχειριστής (όλα τα δικαιώματα) σε υπολογιστή με εκδότη. */
    public static function allowed(): bool
    {
        $u = Auth::user();
        return $u !== null && self::available() && in_array('*', Auth::permsFor($u), true);
    }

    public static function hasPassword(): bool
    {
        return is_file(self::dir() . '/admin.json');
    }

    public static function unlocked(): bool
    {
        return self::allowed() && time() - (int) ($_SESSION['lic_unlock'] ?? 0) < self::UNLOCK_SEC;
    }

    public static function minutesLeft(): int
    {
        return max(0, (int) ceil((self::UNLOCK_SEC - (time() - (int) ($_SESSION['lic_unlock'] ?? 0))) / 60));
    }

    /** Πρώτος ορισμός κωδικού super admin (αν δεν έχει οριστεί ούτε από τη σελίδα start-web.cmd). */
    public static function setup(string $pw, string $pw2): ?string
    {
        if (self::hasPassword()) {
            return 'Ο κωδικός super admin έχει ήδη οριστεί.';
        }
        if (mb_strlen($pw) < 12 || !preg_match('/\pL/u', $pw) || !preg_match('/\d/', $pw)) {
            return 'Ο κωδικός super admin πρέπει να έχει τουλάχιστον 12 χαρακτήρες με γράμματα και αριθμούς.';
        }
        if ($pw !== $pw2) {
            return 'Η επιβεβαίωση δεν ταιριάζει.';
        }
        file_put_contents(self::dir() . '/admin.json', json_encode(['hash' => password_hash($pw, PASSWORD_DEFAULT), 'created' => date('c')]), LOCK_EX);
        $_SESSION['lic_unlock'] = time();
        Audit::log('license.issuer_setup', null, [], 'Ορισμός κωδικού super admin για έκδοση αδειών', 'security', 'security');
        return null;
    }

    public static function unlock(string $pw): ?string
    {
        $stateFile = self::dir() . '/state.json';
        $st = is_file($stateFile) ? (array) json_decode((string) file_get_contents($stateFile), true) : [];
        if (($st['locked_until'] ?? 0) > time()) {
            return 'Πολλές λάθος προσπάθειες. Δοκιμάστε μετά τις ' . date('H:i', (int) $st['locked_until']) . '.';
        }
        $admin = (array) json_decode((string) @file_get_contents(self::dir() . '/admin.json'), true);
        if (!empty($admin['hash']) && password_verify($pw, (string) $admin['hash'])) {
            file_put_contents($stateFile, json_encode(['fails' => 0]), LOCK_EX);
            $_SESSION['lic_unlock'] = time();
            Audit::log('license.issuer_unlock', null, [], 'Ξεκλείδωμα έκδοσης αδειών (super admin)', 'security', 'security');
            return null;
        }
        $fails = (int) ($st['fails'] ?? 0) + 1;
        file_put_contents($stateFile, json_encode($fails >= self::MAX_FAILS ? ['fails' => 0, 'locked_until' => time() + self::LOCK_SEC] : ['fails' => $fails]), LOCK_EX);
        Audit::log('license.issuer_failed', null, ['fails' => $fails], 'Λάθος κωδικός super admin', 'security', 'security');
        usleep(random_int(300000, 600000));
        return 'Λάθος κωδικός super admin.';
    }

    public static function lock(): void
    {
        unset($_SESSION['lic_unlock']);
    }

    private static function lib(): void
    {
        if (!function_exists('lic_issue')) {
            require_once self::dir() . '/lib.php';
        }
    }

    /** @return array{key:string, data:array} */
    public static function issue(array $in): array
    {
        self::lib();
        $u = Auth::user();
        $r = \lic_issue($in, 'app:' . ($u['username'] ?? '?'), (string) ($in['note'] ?? ''));
        Audit::log('license.issue', $r['data']['customer'], $r['data'], 'Έκδοση άδειας: ' . $r['data']['customer'] . ' (' . $r['data']['users'] . ' χρήστες / ' . $r['data']['terminals'] . ' τερματικά)', 'security', 'security');
        return $r;
    }

    public static function validate(array $in): array
    {
        self::lib();
        return \lic_validate($in);
    }

    public static function history(): array
    {
        self::lib();
        return \lic_history();
    }

    public static function verify(string $key): array
    {
        self::lib();
        return \lic_verify($key);
    }
}
