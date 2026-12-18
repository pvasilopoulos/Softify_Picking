<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;
use App\Core\License;
use App\Core\Schema;
use App\Core\Settings;

/**
 * Οδηγός εγκατάστασης (π.χ. σε Plesk): ενεργός μόνο όσο δεν υπάρχει config/config.php.
 * Προστασία: κωδικός μίας χρήσης στο storage/setup-token.txt (ανοίγει μόνο όποιος έχει πρόσβαση στα αρχεία).
 */
final class Setup
{
    public static function configFile(): string
    {
        return ROOT . '/config/config.php';
    }

    public static function active(): bool
    {
        return !is_file(self::configFile());
    }

    public static function tokenFile(): string
    {
        return ROOT . '/storage/setup-token.txt';
    }

    /** Δημιουργεί (μία φορά) τον κωδικό εγκατάστασης. null αν το storage δεν είναι εγγράψιμο. */
    public static function ensureToken(): ?string
    {
        $f = self::tokenFile();
        if (!is_file($f)) {
            $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $t = '';
            for ($i = 0; $i < 16; $i++) {
                $t .= $alpha[random_int(0, strlen($alpha) - 1)] . ($i % 4 === 3 && $i < 15 ? '-' : '');
            }
            if (@file_put_contents($f, $t . "\n", LOCK_EX) === false) {
                return null;
            }
            // Αναγνώσιμο και από τον File Manager του Plesk (το storage/ δεν σερβίρεται στο web)
            @chmod($f, 0644);
        }
        return trim((string) file_get_contents($f));
    }

    /** Η διαδρομή του αρχείου σε μορφή που φαίνεται στο Plesk Files (από τον φάκελο του site). */
    public static function tokenHint(): array
    {
        $root = str_replace('\\', '/', ROOT);
        $site = preg_match('#/(httpdocs|public_html|www)(/.*)?$#', $root, $m) ? $m[1] . ($m[2] ?? '') : basename($root);
        return ['full' => $root . '/storage/setup-token.txt', 'plesk' => $site . '/storage/setup-token.txt'];
    }

    public static function checkToken(string $given): bool
    {
        $t = self::ensureToken();
        $norm = static fn(string $s) => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
        return $t !== null && $given !== '' && strlen($norm($t)) >= 16 && hash_equals($norm($t), $norm($given));
    }

    /** @return list<array{label:string, ok:bool, required:bool, detail:string}> */
    public static function requirements(): array
    {
        $ext = static fn(string $e) => extension_loaded($e);
        $writable = static fn(string $d) => is_dir($d) && is_writable($d);
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $bg = function_exists('popen') && !in_array('popen', $disabled, true) || function_exists('exec') && !in_array('exec', $disabled, true);
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        return [
            ['label' => 'PHP 8.1 ή νεότερη', 'ok' => PHP_VERSION_ID >= 80100, 'required' => true, 'detail' => 'Τρέχουσα: ' . PHP_VERSION],
            ['label' => 'Επέκταση pdo_mysql', 'ok' => $ext('pdo_mysql'), 'required' => true, 'detail' => 'Σύνδεση με MySQL / MariaDB'],
            ['label' => 'Επέκταση curl', 'ok' => $ext('curl'), 'required' => true, 'detail' => 'SoftOne και μεταφορείς'],
            ['label' => 'Επέκταση mbstring', 'ok' => $ext('mbstring'), 'required' => true, 'detail' => 'Ελληνικά'],
            ['label' => 'Επέκταση openssl', 'ok' => $ext('openssl'), 'required' => true, 'detail' => 'Κρυπτογράφηση κωδικών'],
            ['label' => 'Επέκταση sodium', 'ok' => $ext('sodium'), 'required' => true, 'detail' => 'Έλεγχος άδειας χρήσης'],
            ['label' => 'Φάκελος storage/ εγγράψιμος', 'ok' => $writable(ROOT . '/storage'), 'required' => true, 'detail' => 'Κλειδί, ετικέτες, κλειδώματα'],
            ['label' => 'Φάκελος config/ εγγράψιμος', 'ok' => $writable(ROOT . '/config'), 'required' => true, 'detail' => 'Για το config.php (μπορεί να κλειδωθεί μετά)'],
            ['label' => 'Επέκταση soap', 'ok' => $ext('soap'), 'required' => false, 'detail' => 'Μόνο για ΕΛΤΑ, Γενική, Speedex'],
            ['label' => 'Επέκταση pdo_sqlite', 'ok' => $ext('pdo_sqlite'), 'required' => false, 'detail' => 'Μόνο για εισαγωγή από SQLite'],
            ['label' => 'HTTPS', 'ok' => $https, 'required' => false, 'detail' => $https ? 'Ενεργό' : 'Ενεργοποιήστε SSL (Let\'s Encrypt) στο Plesk πριν τη χρήση'],
            ['label' => 'Συγχρονισμός στο παρασκήνιο', 'ok' => $bg, 'required' => false, 'detail' => $bg ? 'Επιτρέπεται· προτείνεται και cron' : 'Το popen/exec είναι απενεργοποιημένο: ορίστε το cron του βήματος 5'],
        ];
    }

    public static function requirementsOk(): bool
    {
        foreach (self::requirements() as $r) {
            if ($r['required'] && !$r['ok']) {
                return false;
            }
        }
        return true;
    }

    /** @return array{ok:bool, error?:string, version?:string, tables?:int, rows?:int, users?:int, schema?:int} */
    public static function testDb(array $m): array
    {
        try {
            $db = Db::connect(['driver' => 'mysql', 'mysql' => $m]);
            $tables = $db->column('SHOW TABLES');
            $mys = in_array('orders', $tables, true) && in_array('users', $tables, true);
            return ['ok' => true, 'version' => (string) $db->value('SELECT VERSION()'), 'tables' => count($tables),
                'rows' => $mys ? DbMigrator::rowsIn($db) : 0, 'users' => $mys ? (int) \App\Core\Tenant::unguarded(static fn() => $db->value('SELECT COUNT(*) FROM users')) : 0,
                'schema' => $mys ? (int) \App\Core\Tenant::unguarded(static fn() => $db->value("SELECT v FROM settings WHERE k = '_schema'")) : 0, 'foreign' => $tables && !$mys];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::dbError($e)];
        }
    }

    private static function dbError(\Throwable $e): string
    {
        $m = $e->getMessage();
        return match (true) {
            str_contains($m, '1045') => 'Λάθος χρήστης ή κωδικός βάσης.',
            str_contains($m, '1049') => 'Η βάση δεν υπάρχει· δημιουργήστε τη στο Plesk (Databases → Add Database).',
            str_contains($m, '1044') => 'Ο χρήστης δεν έχει δικαίωμα σε αυτή τη βάση.',
            str_contains($m, '2002') || str_contains($m, 'getaddrinfo') => 'Δεν βρέθηκε ο server της βάσης (host / port).',
            default => mb_substr($m, 0, 300),
        };
    }

    /** SQLite αρχεία στο storage/ για εισαγωγή. @return list<array{name:string, size:int, at:string}> */
    public static function sqliteFiles(): array
    {
        $out = [];
        foreach (glob(ROOT . '/storage/*.sqlite') ?: [] as $f) {
            if (!str_contains(basename($f), 'test')) {
                $out[] = ['name' => basename($f), 'size' => (int) filesize($f), 'at' => date('d/m/Y H:i', (int) filemtime($f))];
            }
        }
        return $out;
    }

    public static function hasAppKey(): bool
    {
        return is_file(ROOT . '/storage/app.key');
    }

    /** Περιεχόμενο του config/config.php. */
    public static function configPhp(array $db, array $app): string
    {
        $cfg = require ROOT . '/config/config.example.php';
        $cfg['app']['name'] = 'Softify Picking';
        $cfg['app']['timezone'] = $app['timezone'] ?? 'Europe/Athens';
        $cfg['app']['debug'] = false;
        if (!empty($app['php_cli'])) {
            $cfg['app']['php_cli'] = $app['php_cli'];
        }
        $cfg['db'] = ['driver' => 'mysql', 'mysql' => [
            'host' => (string) $db['host'], 'port' => (int) $db['port'], 'database' => (string) $db['database'],
            'username' => (string) $db['username'], 'password' => (string) $db['password'],
        ]];
        return "<?php\n// Δημιουργήθηκε από τον οδηγό εγκατάστασης στις " . date('Y-m-d H:i') . ". Περιέχει κωδικούς: μην το ανεβάσετε σε git.\n"
            . "// Οι ρυθμίσεις SoftOne, μεταφορέων και εκτυπώσεων γίνονται μέσα από την εφαρμογή (Ρυθμίσεις).\nreturn "
            . self::export($cfg) . ";\n";
    }

    private static function export(mixed $v, int $ind = 0): string
    {
        if (!is_array($v)) {
            return var_export($v, true);
        }
        $pad = str_repeat('    ', $ind + 1);
        $list = array_is_list($v);
        $out = [];
        foreach ($v as $k => $x) {
            $out[] = $pad . ($list ? '' : var_export($k, true) . ' => ') . self::export($x, $ind + 1);
        }
        return $out ? "[\n" . implode(",\n", $out) . ",\n" . str_repeat('    ', $ind) . ']' : '[]';
    }

    /** Πιθανή διαδρομή του PHP CLI για το cron (Plesk: /opt/plesk/php/X.Y/bin/php). */
    public static function phpCli(): string
    {
        if (PHP_SAPI !== 'cli') {
            return SyncRunner::phpBinary();
        }
        $v = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        foreach (["/opt/plesk/php/$v/bin/php", '/usr/bin/php' . $v, '/usr/bin/php'] as $p) {
            if (@is_file($p)) {
                return $p;
            }
        }
        return PHP_OS_FAMILY === 'Windows' ? 'php' : "/opt/plesk/php/$v/bin/php";
    }

    /**
     * Ολοκλήρωση: config, σχήμα, δεδομένα, διαχειριστής.
     * @param array{db:array, mode:string, sqlite?:string, admin?:array, company?:string, timezone?:string} $s
     * @return array{installId:string, cron:string, imported:array<string,int>, admin:?string}
     */
    public static function install(array $s): array
    {
        if (!self::active()) {
            throw new \RuntimeException('Η εφαρμογή είναι ήδη εγκατεστημένη.');
        }
        $db = Db::connect(['driver' => 'mysql', 'mysql' => $s['db']]);
        $imported = [];
        if ($s['mode'] === 'sqlite') {
            $file = ROOT . '/storage/' . basename((string) ($s['sqlite'] ?? ''));
            $imported = DbMigrator::sqliteToMysql($file, $db, false);
        } else {
            Schema::migrate($db);
        }
        $users = (int) \App\Core\Tenant::unguarded(static fn() => $db->value('SELECT COUNT(*) FROM users'));
        if ($s['mode'] === 'new' && $users > 0) {
            throw new \RuntimeException('Η βάση έχει ήδη χρήστες· επιλέξτε «Υπάρχοντα δεδομένα».');
        }
        if ($s['mode'] !== 'new' && $users === 0) {
            throw new \RuntimeException('Δεν βρέθηκαν χρήστες στα δεδομένα· επιλέξτε «Νέα εγκατάσταση».');
        }

        // Το config γράφεται τελευταίο: αν κάτι αποτύχει, ο οδηγός μένει διαθέσιμος
        $php = self::configPhp($s['db'], ['timezone' => $s['timezone'] ?? 'Europe/Athens']);
        $tmp = self::configFile() . '.tmp';
        if (@file_put_contents($tmp, $php, LOCK_EX) === false || !@rename($tmp, self::configFile())) {
            @unlink($tmp);
            throw new \RuntimeException('Δεν γράφτηκε το config/config.php (δικαιώματα φακέλου config/).');
        }
        @chmod(self::configFile(), 0640);
        App::reboot(require self::configFile());
        Settings::reset();
        $admin = null;
        if ($s['mode'] === 'new') {
            $a = $s['admin'];
            App::db()->insert('users', ['username' => $a['username'], 'name' => $a['name'], 'role' => 'admin',
                'password_hash' => password_hash($a['password'], PASSWORD_DEFAULT), 'pin_hash' => $a['pin'] !== '' ? password_hash($a['pin'], PASSWORD_DEFAULT) : null,
                'active' => 1, 'created_at' => now(), 'password_changed_at' => now()]);
            Settings::setMeta('defaults_checked', '1');
            if (!empty($s['company'])) {
                Settings::set('app.company_name', mb_substr((string) $s['company'], 0, 150));
            }
            $admin = $a['username'];
        }
        \App\Core\Installer::ensure();   // ρόλοι, προεπιλογές ασφαλείας (δεν δημιουργεί demo χρήστες αφού υπάρχουν χρήστες)
        @unlink(self::tokenFile());
        event('setup.done', null, ['mode' => $s['mode'], 'tables' => count($imported)]);
        return ['installId' => License::installId(), 'cron' => self::phpCli() . ' ' . ROOT . '/bin/sync.php cron', 'imported' => $imported, 'admin' => $admin];
    }
}
