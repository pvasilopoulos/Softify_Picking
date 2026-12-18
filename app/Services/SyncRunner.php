<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Συγχρονισμός παραγγελιών σε ξεχωριστή διεργασία (bin/sync.php), ώστε ο browser να μη περιμένει το SoftOne.
 * Ένα κλείδωμα αρχείου εξασφαλίζει ότι τρέχει μόνο ένας συγχρονισμός· απελευθερώνεται αυτόματα αν η διεργασία πεθάνει.
 */
final class SyncRunner
{
    /** Αν ο συγχρονισμός «κολλήσει» περισσότερο από αυτό, θεωρείται αποτυχημένος στην εμφάνιση (το κλείδωμα μένει όσο ζει η διεργασία). */
    private const SLOW_SEC = 180;
    /** Σε πόσα δευτερόλεπτα πρέπει να έχει ξεκινήσει η διεργασία background. */
    private const LAUNCH_SEC = 6;

    public static function lockFile(): string
    {
        // Ένα κλείδωμα ανά βάση: δύο εγκαταστάσεις / τα tests στον ίδιο φάκελο δεν μπλοκάρουν η μία την άλλη
        $db = (array) App::config('db', []);
        $id = ($db['driver'] ?? '') === 'mysql' ? 'mysql:' . ($db['mysql']['host'] ?? '') . ':' . ($db['mysql']['port'] ?? '') . '/' . ($db['mysql']['database'] ?? '') : 'sqlite:' . ($db['sqlite'] ?? '');
        // …και ανά tenant: κάθε εταιρεία συγχρονίζεται ανεξάρτητα
        return ROOT . '/storage/sync-' . substr(sha1($id), 0, 10) . '-t' . Tenant::id() . '.lock';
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
        // Αν η εκκίνηση διεργασίας απέτυχε πρόσφατα (π.χ. Plesk χωρίς exec ή χωρίς σωστό CLI), τρέχει απευθείας
        $failed = (string) Settings::meta('sync_bg_failed');
        if (!self::canSpawn()) {
            return self::inline($by, 'η εκκίνηση διεργασιών (exec) δεν επιτρέπεται στον server');
        }
        if ($failed !== '' && time() - strtotime($failed) < 3600) {
            return self::inline($by, 'η διεργασία background απέτυχε πρόσφατα');
        }
        $php = self::phpBinary();
        $script = ROOT . '/bin/sync.php';
        if (PHP_OS_FAMILY === 'Windows') {
            $ext = '';
            foreach (['pdo_sqlite', 'pdo_mysql', 'curl', 'mbstring', 'openssl'] as $x) {
                if (extension_loaded($x)) {
                    $ext .= ' -d extension=' . $x;   // όπως στη διεργασία του server (το «ήδη φορτωμένο» προειδοποιεί μόνο)
                }
            }
            $cmd = 'start "" /B "' . $php . '"' . $ext . ' -d display_errors=0 "' . $script . '" ' . escapeshellarg($by) . ' --tenant=' . Tenant::id() . ' > NUL 2>&1';
            $p = @popen($cmd, 'r');
            if ($p === false) {
                return self::inline($by, 'popen απέτυχε');
            }
            pclose($p);
        } else {
            // Τα μηνύματα της διεργασίας κρατούνται στο storage/sync-launch.log για τη διάγνωση
            $log = self::launchLog();
            if (is_file($log) && filesize($log) > 200000) {
                @unlink($log);
            }
            @file_put_contents($log, '[' . now() . "] $php bin/sync.php $by --tenant=" . Tenant::id() . "\n", FILE_APPEND);
            $cmd = escapeshellarg($php) . ' -d display_errors=stderr ' . escapeshellarg($script) . ' ' . escapeshellarg($by) . ' --tenant=' . Tenant::id()
                . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
            $out = [];
            $rc = 0;
            @exec($cmd, $out, $rc);
            if ($rc !== 0) {
                Settings::setMeta('sync_bg_failed', now());
                return self::inline($by, "exec επέστρεψε κωδικό $rc");
            }
        }
        Settings::setMeta('sync_method', json_encode(['method' => 'background', 'php' => $php, 'at' => now()]));
        // Χωρίς αναμονή: η σελίδα απαντά αμέσως. Αν η διεργασία δεν ξεκινήσει, το εντοπίζει το status()
        // (που ρωτά ο browser κάθε λίγα δευτερόλεπτα) και ο συγχρονισμός τρέχει απευθείας μετά την απάντηση.
        return true;
    }
    public static function launchLog(): string
    {
        return ROOT . '/storage/sync-launch.log';
    }

    /** Επιτρέπεται εκκίνηση διεργασίας από τον web server; */
    public static function canSpawn(): bool
    {
        $off = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $fn = PHP_OS_FAMILY === 'Windows' ? 'popen' : 'exec';
        return function_exists($fn) && !in_array($fn, $off, true);
    }

    /** Πληροφορίες για τη διάγνωση. @return array<string, mixed> */
    public static function diagnostics(): array
    {
        $log = self::launchLog();
        return [
            'sapi' => PHP_SAPI, 'php_binary' => PHP_BINARY, 'php_cli' => self::phpBinary(), 'php_version' => PHP_VERSION, 'can_spawn' => self::canSpawn(),
            'open_basedir' => (string) ini_get('open_basedir'), 'max_exec' => (int) ini_get('max_execution_time'),
            'method' => json_decode((string) Settings::meta('sync_method'), true) ?: [],
            'bg_failed' => Settings::meta('sync_bg_failed') ?: null, 'last_cron' => Settings::meta('last_cron'),
            'last_sync' => Settings::meta('last_sync'), 'state' => self::state(), 'running' => self::running(),
            'log' => is_file($log) ? array_slice(file($log, FILE_IGNORE_NEW_LINES) ?: [], -15) : [],
        ];
    }

    /** Συγχρονισμός μέσα στο ίδιο αίτημα (κουμπί διάγνωσης). @return array{ok:bool, ms:int, result:mixed, error:?string} */
    public static function runNow(string $by = 'manual'): array
    {
        @set_time_limit(300);
        $t = microtime(true);
        $code = self::work($by);
        $st = self::state();
        $busy = $code === 0 && ($st['state'] ?? '') !== 'done';
        return ['ok' => $code === 0 && !$busy, 'ms' => (int) round((microtime(true) - $t) * 1000), 'result' => $st['result'] ?? null,
            'error' => $busy ? 'Τρέχει ήδη άλλος συγχρονισμός.' : ($code !== 0 ? (string) ($st['error'] ?? 'Άγνωστο σφάλμα') : null)];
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
        if (PHP_SAPI === 'cli' && Settings::meta('sync_bg_failed')) {
            Settings::setMeta('sync_bg_failed', '');   // η διεργασία background δουλεύει ξανά
        }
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
        // Η διεργασία background δεν ξεκίνησε μέσα σε λίγα δευτερόλεπτα: συγχρονισμός απευθείας (μετά την απάντηση)
        if (!$running && ($st['state'] ?? '') === 'queued' && isset($st['at']) && time() - strtotime((string) $st['at']) >= self::LAUNCH_SEC
            && ((json_decode((string) Settings::meta('sync_method'), true) ?: [])['method'] ?? '') === 'background') {
            Settings::setMeta('sync_bg_failed', now());
            Settings::setMeta('sync_state', json_encode(['state' => 'queued', 'by' => $st['by'] ?? 'auto', 'at' => now()]));
            self::inline((string) ($st['by'] ?? 'auto'), 'η διεργασία background δεν ξεκίνησε με ' . self::phpBinary());
            $st = self::state();
        }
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
            'last_sync' => $last = Settings::meta('last_sync'),
            'result' => $st['result'] ?? null,
            // Για την ένδειξη «τελευταίος / επόμενος συγχρονισμός»
            'now' => now(),
            'interval' => $iv = max(10, (int) App::config('app.sync_seconds', 60)),
            'next_sync' => $last ? date('Y-m-d H:i:s', strtotime((string) $last) + $iv) : null,
            'started' => $st['started'] ?? null,
            'finished' => in_array($st['state'] ?? '', ['done', 'error'], true) ? ($st['at'] ?? null) : null,
            'by' => $st['by'] ?? null,
            'error' => $state === 'error' ? ($st['error'] ?? null) : null,
        ];
    }

    /** Το εκτελέσιμο PHP CLI (σε php-fpm / Plesk το PHP_BINARY είναι το php-fpm, όχι το CLI). */
    public static function phpBinary(): string
    {
        $conf = (string) (App::config('app.php_cli') ?: '');
        if ($conf !== '') {
            return $conf;
        }
        $b = PHP_BINARY;
        if (PHP_SAPI === 'cli' || !preg_match('/(fpm|cgi)[^\\\\\/]*$/i', $b)) {
            return $b;
        }
        $v = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
        $cands = array_unique([
            PHP_BINDIR . '/php' . $exe,                                        // Plesk: /opt/plesk/php/8.3/bin/php
            dirname($b, 2) . '/bin/php' . $exe,                                // …/sbin/php-fpm → …/bin/php
            (string) preg_replace('/php-(fpm|cgi)([^\\\\\/]*)$/i', 'php$2', $b),
            "/opt/plesk/php/$v/bin/php", "/usr/bin/php$v", '/usr/local/bin/php', '/usr/bin/php',
        ]);
        foreach ($cands as $c) {
            if (@is_file($c) && @is_executable($c)) {
                return $c;
            }
        }
        // Το open_basedir μπορεί να κρύβει τα αρχεία: το PHP_BINDIR είναι η πιο πιθανή σωστή διαδρομή
        return PHP_OS_FAMILY === 'Windows' ? 'php' : PHP_BINDIR . '/php';
    }

    /** Όταν δεν ξεκινά διεργασία: ο συγχρονισμός τρέχει μετά την αποστολή της απάντησης στον browser. */
    private static function inline(string $by, string $why = ''): bool
    {
        Settings::setMeta('sync_method', json_encode(['method' => 'inline', 'why' => $why, 'at' => now()]));
        register_shutdown_function(static function () use ($by) {
            ignore_user_abort(true);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            self::work($by);
        });
        return true;
    }
}
