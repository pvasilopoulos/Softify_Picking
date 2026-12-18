<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Settings;

/**
 * Συγχρονισμός παραγγελιών σε ξεχωριστή διεργασία (bin/sync.php), ώστε ο browser να μη περιμένει το SoftOne.
 * Ένα κλείδωμα αρχείου εξασφαλίζει ότι τρέχει μόνο ένας συγχρονισμός· απελευθερώνεται αυτόματα αν η διεργασία πεθάνει.
 */
final class SyncRunner
{
    /** Αν ο συγχρονισμός «κολλήσει» περισσότερο από αυτό, θεωρείται αποτυχημένος στην εμφάνιση (το κλείδωμα μένει όσο ζει η διεργασία). */
    private const SLOW_SEC = 180;

    public static function lockFile(): string
    {
        // Ένα κλείδωμα ανά βάση: δύο εγκαταστάσεις / τα tests στον ίδιο φάκελο δεν μπλοκάρουν η μία την άλλη
        $db = (array) App::config('db', []);
        $id = ($db['driver'] ?? '') === 'mysql' ? 'mysql:' . ($db['mysql']['host'] ?? '') . ':' . ($db['mysql']['port'] ?? '') . '/' . ($db['mysql']['database'] ?? '') : 'sqlite:' . ($db['sqlite'] ?? '');
        return ROOT . '/storage/sync-' . substr(sha1($id), 0, 10) . '.lock';
    }

    /** Τρέχει τώρα συγχρονισμός; (δοκιμή κλειδώματος χωρίς αναμονή) */
    public static function running(): bool
    {
        $h = @fopen(self::lockFile(), 'c');
        if (!$h) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($h, LOCK_UN);
        }
        fclose($h);
        return !$free;
    }

    /** Ξεκινά συγχρονισμό στο background αν δεν τρέχει ήδη. Επιστρέφει true αν ξεκίνησε (ή τρέχει ήδη). */
    public static function start(string $by = 'manual'): bool
    {
        if (self::running()) {
            return true;
        }
        Settings::setMeta('sync_state', json_encode(['state' => 'queued', 'by' => $by, 'at' => now()]));
        $php = self::phpBinary();
        $script = ROOT . '/bin/sync.php';
        $ext = '';
        foreach (['pdo_sqlite', 'pdo_mysql', 'curl', 'mbstring', 'openssl'] as $x) {
            if (extension_loaded($x)) {
                $ext .= ' -d extension=' . $x;   // όπως στη διεργασία του server (το «ήδη φορτωμένο» προειδοποιεί μόνο)
            }
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = 'start "" /B "' . $php . '"' . $ext . ' -d display_errors=0 "' . $script . '" ' . escapeshellarg($by) . ' > NUL 2>&1';
            $p = @popen($cmd, 'r');
            if ($p === false) {
                return self::inline($by);
            }
            pclose($p);
        } else {
            $cmd = escapeshellarg($php) . $ext . ' -d display_errors=0 ' . escapeshellarg($script) . ' ' . escapeshellarg($by) . ' > /dev/null 2>&1 &';
            if (!function_exists('exec')) {
                return self::inline($by);
            }
            exec($cmd);
        }
        return true;
    }

    /** Ξεκινά αν πέρασαν > $sec από τον τελευταίο (για αυτόματη ανανέωση χωρίς cron). */
    public static function startIfStale(int $sec): bool
    {
        $last = Settings::meta('last_sync');
        if ($last && time() - strtotime($last) < $sec) {
            return false;
        }
        $st = self::state();
        // μετά από αποτυχία, ξαναδοκιμάζει το πολύ κάθε $sec
        if (($st['state'] ?? '') === 'error' && isset($st['at']) && time() - strtotime($st['at']) < $sec) {
            return false;
        }
        if (($st['state'] ?? '') === 'queued' && isset($st['at']) && time() - strtotime($st['at']) < 20) {
            return false;   // μόλις ζητήθηκε, η διεργασία ξεκινά
        }
        return self::start('auto');
    }

    /** Εκτέλεση από τη διεργασία background (bin/sync.php). */
    public static function work(string $by = 'manual'): int
    {
        $h = fopen(self::lockFile(), 'c');
        if (!$h || !flock($h, LOCK_EX | LOCK_NB)) {
            return 0;   // τρέχει ήδη άλλος
        }
        @set_time_limit(0);
        $t = now();
        Settings::setMeta('sync_state', json_encode(['state' => 'running', 'by' => $by, 'at' => $t, 'pid' => getmypid()]));
        try {
            $s = (new OrderSync())->run();
            Settings::setMeta('sync_state', json_encode(['state' => 'done', 'by' => $by, 'at' => now(), 'started' => $t, 'result' => $s]));
            $code = 0;
        } catch (\Throwable $e) {
            Settings::setMeta('sync_state', json_encode(['state' => 'error', 'by' => $by, 'at' => now(), 'started' => $t, 'error' => $e->getMessage()]));
            $code = 1;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return $code;
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        return json_decode((string) Settings::meta('sync_state'), true) ?: [];
    }

    /** Κατάσταση για τον browser. */
    public static function status(): array
    {
        $st = self::state();
        $running = self::running();
        $state = $running ? 'running' : ($st['state'] ?? 'idle');
        if (!$running && in_array($state, ['running', 'queued'], true)) {
            // η διεργασία δεν κρατά κλείδωμα: είτε δεν ξεκίνησε ακόμη είτε τερματίστηκε απότομα
            $state = isset($st['at']) && time() - strtotime($st['at']) < 20 ? 'queued' : 'error';
            if ($state === 'error') {
                $st['error'] = 'Ο συγχρονισμός τερματίστηκε απρόσμενα.';
            }
        }
        $since = isset($st['at']) ? time() - strtotime($st['at']) : null;
        return [
            'state' => $state,
            'slow' => $running && $since !== null && $since > self::SLOW_SEC,
            'since' => $since,
            'last_sync' => Settings::meta('last_sync'),
            'result' => $st['result'] ?? null,
            'error' => $state === 'error' ? ($st['error'] ?? null) : null,
        ];
    }

    private static function phpBinary(): string
    {
        $b = PHP_BINARY;
        // Σε php-fpm / php-cgi το PHP_BINARY δεν είναι το CLI
        if (preg_match('/(fpm|cgi)[^\\\\\/]*$/i', $b)) {
            $cli = preg_replace('/php-(fpm|cgi)([^\\\\\/]*)$/i', 'php$2', $b);
            if (is_file((string) $cli)) {
                return (string) $cli;
            }
            return (string) (App::config('app.php_cli') ?: 'php');
        }
        return $b;
    }

    /** Όταν δεν επιτρέπεται εκκίνηση διεργασίας: τρέχει μετά την αποστολή της απάντησης. */
    private static function inline(string $by): bool
    {
        register_shutdown_function(static function () use ($by) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            self::work($by);
        });
        return true;
    }
}
