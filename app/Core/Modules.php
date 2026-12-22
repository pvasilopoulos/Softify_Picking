<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Modules: προαιρετικές λειτουργίες σε φακέλους modules/<κωδικός>/ με ένα module.php που επιστρέφει την περιγραφή τους.
 *
 * Ένα module είναι ενεργό σε μια εταιρεία όταν:
 *   1. υπάρχει ο φάκελός του,
 *   2. το επιτρέπει η άδεια χρήσης (πεδίο «modules» της άδειας· χωρίς το πεδίο επιτρέπονται όλα),
 *   3. είναι ενεργοποιημένο στο Ρυθμίσεις → Modules (ή ενεργό από προεπιλογή),
 *   4. είναι ενεργά και τα modules από τα οποία εξαρτάται.
 *
 * Όταν δεν είναι ενεργό: οι σελίδες του δίνουν 404, τα δικαιώματά του είναι «όχι» για όλους (άρα κρύβονται μενού και κουμπιά),
 * η ενότητα ρυθμίσεών του δεν εμφανίζεται και ο συγχρονισμός δεν το τρέχει. Τα δεδομένα του μένουν.
 *
 * Περιγραφή (module.php):
 *   code, name, description, icon, version, author
 *   default      ενεργό αρχικά (true για όσα υπήρχαν πριν γίνουν modules)
 *   depends      κωδικοί modules που χρειάζεται
 *   perms        δικαιώματα που ανήκουν στο module (υπάρχοντα του Perms)
 *   perm_groups  νέες ομάδες δικαιωμάτων: [ομάδα => [ετικέτα, [δικαίωμα => ετικέτα]]]
 *   routes       fn(Router $r): void
 *   nav          κλειδιά μενού που ανήκουν στο module (υπάρχοντα στοιχεία της πλαϊνής μπάρας)
 *   menu         νέα στοιχεία μενού: [[κλειδί, href, icon, ετικέτα, δικαίωμα|callable|null, ομάδα μενού, fn(): ?int μετρητής]]
 *   panes        κλειδιά ενοτήτων ρυθμίσεων που ανήκουν στο module (υπάρχουσες)
 *   settings     νέες ενότητες ρυθμίσεων: [[κλειδί, icon, τίτλος, υπότιτλος, partial]]
 *   save         fn(array $post): ?string — αποθήκευση από τη φόρμα των Ρυθμίσεων (επιστρέφει προειδοποίηση)
 *   menu_provider fn(array $user): ?array — δικό του μενού για τον χρήστη: ['side' => δέντρο, 'foot' => ?λίστα, 'opts' => []] (βλ. App\Core\Menu)
 *   tick         fn(): mixed — σε κάθε κύκλο του συγχρονισμού (cron), ανά εταιρεία
 *   migrations   [αριθμός => [SQL | [Class, 'method']]] — αλλαγές βάσης του module (μία φορά, κοινές για όλες τις εταιρείες)
 *   tables       πίνακες του module με στήλη tenant_id (φίλτρο εταιρείας όπως στους πίνακες της εφαρμογής)
 */
final class Modules
{
    public const CODE_RE = '/^[a-z][a-z0-9]{1,30}$/';
    /** Ομάδες της πλαϊνής μπάρας όπου μπορεί να μπει νέο στοιχείο μενού */
    public const MENU_GROUPS = ['Ροή εργασίας', 'Σύστημα', 'Ασφάλεια'];

    /** @var array<string, array>|null */
    private static ?array $all = null;
    /** Φάκελος των modules (αλλάζει μόνο στα tests) */
    public static string $dir = '';
    /** Κατάσταση ανά εταιρεία: tenant → κωδικός → bool */
    private static array $on = [];

    /** Όλα τα modules που υπάρχουν στον φάκελο, ταξινομημένα κατά όνομα. @return array<string, array> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $dir = self::$dir !== '' ? self::$dir : ROOT . '/modules';
        $out = [];
        foreach (glob($dir . '/*/module.php') ?: [] as $file) {
            $code = basename(dirname($file));
            if (!preg_match(self::CODE_RE, $code)) {
                continue;
            }
            try {
                $m = require $file;
            } catch (\Throwable $e) {
                error_log('Module ' . $code . ': ' . $e->getMessage());
                continue;
            }
            if (!is_array($m)) {
                continue;
            }
            $out[$code] = self::normalize($code, $m, dirname($file));
        }
        uasort($out, static fn($a, $b) => strcmp($a['name'], $b['name']));
        return self::$all = $out;
    }

    private static function normalize(string $code, array $m, string $dir): array
    {
        return [
            'code' => $code, 'dir' => $dir,
            'name' => (string) ($m['name'] ?? $code), 'description' => (string) ($m['description'] ?? ''),
            'icon' => (string) ($m['icon'] ?? 'box'), 'version' => (string) ($m['version'] ?? '1.0'), 'author' => (string) ($m['author'] ?? ''),
            'default' => (bool) ($m['default'] ?? false), 'depends' => array_values(array_map('strval', (array) ($m['depends'] ?? []))),
            'perms' => array_values(array_map('strval', (array) ($m['perms'] ?? []))), 'perm_groups' => (array) ($m['perm_groups'] ?? []),
            'routes' => $m['routes'] ?? null, 'nav' => array_values((array) ($m['nav'] ?? [])), 'menu' => (array) ($m['menu'] ?? []),
            'panes' => array_values((array) ($m['panes'] ?? [])), 'settings' => (array) ($m['settings'] ?? []), 'save' => $m['save'] ?? null,
            'menu_provider' => $m['menu_provider'] ?? null,
            'tick' => $m['tick'] ?? null, 'migrations' => (array) ($m['migrations'] ?? []), 'tables' => array_values((array) ($m['tables'] ?? [])),
        ];
    }

    public static function get(string $code): ?array
    {
        return self::all()[$code] ?? null;
    }

    /** Για τα tests: ξαναδιάβασμα του φακέλου και καθαρισμός της κατάστασης. */
    public static function reset(): void
    {
        self::$all = null;
        self::$on = [];
        self::$permOwner = null;
        self::$tables = null;
    }

    /** Ξεχνά την κατάσταση (αλλαγή εταιρείας, άδειας ή ρυθμίσεων). */
    public static function flush(): void
    {
        self::$on = [];
    }

    // ---------- Κατάσταση ----------

    /** Επιτρέπει η άδεια το module; (χωρίς πεδίο «modules» στην άδεια: όλα) */
    public static function licensed(string $code): bool
    {
        $l = License::info()['modules'] ?? null;
        return !is_array($l) || in_array($code, $l, true);
    }

    /** Η ρύθμιση της εταιρείας (ή η προεπιλογή του module). */
    public static function switched(string $code): bool
    {
        $m = self::get($code);
        if (!$m) {
            return false;
        }
        $s = (array) (Settings::get('modules') ?? []);
        return array_key_exists($code, $s) ? (bool) $s[$code] : $m['default'];
    }

    /** Ενεργό στην τρέχουσα εταιρεία; */
    public static function on(string $code): bool
    {
        $t = Tenant::id();
        if (isset(self::$on[$t][$code])) {
            return self::$on[$t][$code];
        }
        self::$on[$t][$code] = false;   // προστασία από κυκλικές εξαρτήσεις
        $m = self::get($code);
        $ok = $m !== null && self::licensed($code) && self::switched($code);
        foreach ($ok ? $m['depends'] : [] as $d) {
            if (!self::on($d)) {
                $ok = false;
                break;
            }
        }
        return self::$on[$t][$code] = $ok;
    }

    /** Γιατί δεν είναι ενεργό (για τις Ρυθμίσεις)· null = ενεργό. */
    public static function why(string $code): ?string
    {
        $m = self::get($code);
        if (!$m) {
            return 'Δεν υπάρχει στην εγκατάσταση.';
        }
        if (!self::licensed($code)) {
            return 'Δεν περιλαμβάνεται στην άδεια χρήσης.';
        }
        if (!self::switched($code)) {
            return 'Απενεργοποιημένο.';
        }
        foreach ($m['depends'] as $d) {
            if (!self::on($d)) {
                return 'Χρειάζεται το module «' . (self::get($d)['name'] ?? $d) . '».';
            }
        }
        return null;
    }

    /** Ενεργά modules που εξαρτώνται από αυτό. @return list<string> */
    public static function dependents(string $code): array
    {
        return array_keys(array_filter(self::all(), static fn($m) => in_array($code, $m['depends'], true) && self::on($m['code'])));
    }

    // ---------- Δικαιώματα, μενού, ρυθμίσεις ----------

    private static ?array $permOwner = null;

    /** Το module στο οποίο ανήκει ένα δικαίωμα (null = εφαρμογή). */
    public static function permOwner(string $perm): ?string
    {
        if (self::$permOwner === null) {
            self::$permOwner = [];
            foreach (self::all() as $c => $m) {
                foreach ($m['perms'] as $p) {
                    self::$permOwner[$p] = $c;
                }
                foreach ($m['perm_groups'] as [, $perms]) {
                    foreach (array_keys((array) $perms) as $p) {
                        self::$permOwner[$p] = $c;
                    }
                }
            }
        }
        return self::$permOwner[$perm] ?? null;
    }

    /** Επιτρέπεται το δικαίωμα από την κατάσταση των modules; */
    public static function permAllowed(string $perm): bool
    {
        $o = self::permOwner($perm);
        return $o === null || self::on($o);
    }

    /** Κλειδί μενού ή ενότητας ρυθμίσεων: ορατό; (ανήκει σε ενεργό module ή στην εφαρμογή) */
    public static function navAllowed(string $key): bool
    {
        $owners = array_keys(array_filter(self::all(), static fn($m) => in_array($key, $m['nav'], true)));
        return !$owners || (bool) array_filter($owners, [self::class, 'on']);
    }

    public static function paneAllowed(string $key): bool
    {
        $owners = array_keys(array_filter(self::all(), static fn($m) => in_array($key, $m['panes'], true) || in_array($key, array_column($m['settings'], 0), true)));
        return !$owners || (bool) array_filter($owners, [self::class, 'on']);
    }

    /** Νέα στοιχεία μενού των ενεργών modules για μια ομάδα της πλαϊνής μπάρας. */
    public static function menu(string $group): array
    {
        $out = [];
        foreach (self::all() as $c => $m) {
            if (!self::on($c)) {
                continue;
            }
            foreach ($m['menu'] as $it) {
                [$key, $href, $icon, $label] = $it + [null, null, 'box', ''];
                $perm = $it[4] ?? null;
                if (($it[5] ?? 'Ροή εργασίας') !== $group) {
                    continue;
                }
                $allowed = $perm === null ? true : ($perm instanceof \Closure ? (bool) $perm()
                    : (bool) array_filter((array) $perm, static fn($p) => can((string) $p)));   // λίστα = αρκεί ένα από τα δικαιώματα
                $cnt = null;
                if ($allowed && isset($it[6]) && is_callable($it[6])) {
                    try {
                        $cnt = $it[6]() ?: null;
                    } catch (\Throwable) {
                    }
                }
                $out[] = [(string) $key, (string) $href, (string) $icon, (string) $label, $allowed, $cnt];
            }
        }
        return $out;
    }

    /** Νέες ενότητες ρυθμίσεων των ενεργών modules: [κλειδί, icon, τίτλος, υπότιτλος, partial, ομάδα μενού (softone · flow · ship · station · integr · system)]. */
    public static function panes(): array
    {
        $out = [];
        foreach (self::all() as $c => $m) {
            foreach (self::on($c) ? $m['settings'] : [] as $p) {
                $out[] = array_values($p) + [null, 'box', $m['name'], '', null];
            }
        }
        return $out;
    }

    /** Αποθήκευση των ενοτήτων ρυθμίσεων των ενεργών modules. @return list<string> προειδοποιήσεις */
    public static function save(array $post): array
    {
        $warn = [];
        foreach (self::all() as $c => $m) {
            if (self::on($c) && is_callable($m['save'])) {
                try {
                    if ($w = ($m['save'])($post)) {
                        $warn[] = $m['name'] . ': ' . $w;
                    }
                } catch (\Throwable $e) {
                    $warn[] = $m['name'] . ': ' . $e->getMessage();
                }
            }
        }
        return $warn;
    }

    // ---------- Routes, συγχρονισμός, βάση ----------

    /** Τα routes όλων των modules (ο Router ελέγχει σε κάθε αίτημα αν το module είναι ενεργό). */
    public static function routes(Router $r): void
    {
        foreach (self::all() as $c => $m) {
            if (is_callable($m['routes'])) {
                $r->module($c, $m['routes']);
            }
        }
    }

    /**
     * Κύκλος συγχρονισμού για την τρέχουσα εταιρεία: το tick κάθε ενεργού module, το καθένα ανεξάρτητα.
     * @return array<string, string> σφάλματα ανά module
     */
    public static function tick(): array
    {
        $err = [];
        foreach (self::all() as $c => $m) {
            if (!is_callable($m['tick']) || !self::on($c)) {
                continue;
            }
            try {
                // ένα tick μπορεί να επιστρέψει σφάλματα ανά τμήμα (τμήμα → μήνυμα) χωρίς να διακόψει τα υπόλοιπα
                $res = ($m['tick'])();
                if (is_array($res) && $res && array_is_list($res) === false) {
                    $err[$c] = implode(' · ', array_map(static fn($k, $v) => $k . ': ' . $v, array_keys($res), $res));
                }
            } catch (\Throwable $e) {
                $err[$c] = $e->getMessage();
            }
        }
        return $err;
    }

    /** Πίνακες των modules με φίλτρο εταιρείας. @return list<string> */
    public static function tables(): array
    {
        if (self::$tables === null) {
            self::$tables = [];
            foreach (self::all() as $m) {
                array_push(self::$tables, ...$m['tables']);
            }
        }
        return self::$tables;
    }

    private static ?array $tables = null;

    /** Αλλαγές βάσης των modules (όλων όσων υπάρχουν, ενεργών ή όχι): η έκδοση κάθε module κρατιέται στο settings. */
    public static function migrate(Db $db): void
    {
        foreach (self::all() as $c => $m) {
            if (!$m['migrations']) {
                continue;
            }
            $key = '_schema.mod.' . $c;
            $current = (int) $db->pdo->query("SELECT v FROM settings WHERE tenant_id = 0 AND k = " . $db->pdo->quote($key))->fetchColumn();
            ksort($m['migrations']);
            foreach ($m['migrations'] as $n => $statements) {
                if ((int) $n <= $current) {
                    continue;
                }
                $db->tx(function (Db $db) use ($statements, $n, $key) {
                    foreach ((array) $statements as $sql) {
                        if (is_array($sql) || $sql instanceof \Closure) {
                            $sql($db);
                            continue;
                        }
                        if ($db->driver === 'mysql' && preg_match('/^\s*CREATE TABLE/i', $sql)) {
                            $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
                        }
                        $db->pdo->exec($sql);
                    }
                    $db->pdo->prepare('DELETE FROM settings WHERE tenant_id = 0 AND k = ?')->execute([$key]);
                    $db->pdo->prepare('INSERT INTO settings (tenant_id, k, v) VALUES (0, ?, ?)')->execute([$key, (string) $n]);
                });
            }
        }
    }

    // ---------- Ρυθμίσεις → Modules ----------

    /**
     * Από τη φόρμα των Ρυθμίσεων (marker modules_form): mod[κωδικός] = 1 για ενεργό.
     * Δεν απενεργοποιείται module που χρειάζεται άλλο ενεργό· δεν ενεργοποιείται χωρίς τα modules που χρειάζεται ή εκτός άδειας.
     * @return ?string προειδοποίηση
     */
    public static function saveFrom(array $in): ?string
    {
        $want = (array) ($in['mod'] ?? []);
        $before = [];
        foreach (self::all() as $c => $m) {
            $before[$c] = self::switched($c);
        }
        $new = [];
        foreach (self::all() as $c => $m) {
            // εκτός άδειας: η επιλογή δεν φαίνεται στη φόρμα και μένει όπως ήταν
            $new[$c] = self::licensed($c) ? !empty($want[$c]) : $before[$c];
        }
        $warn = [];
        // Εξαρτήσεις: ενεργό που χρειάζεται ανενεργό → μένει ανενεργό, με εξήγηση
        do {
            $changed = false;
            foreach (self::all() as $c => $m) {
                foreach ($new[$c] ? $m['depends'] : [] as $d) {
                    if (empty($new[$d])) {
                        $new[$c] = false;
                        $changed = true;
                        $warn[] = '«' . $m['name'] . '» χρειάζεται το «' . (self::get($d)['name'] ?? $d) . '» και έμεινε ανενεργό.';
                        break;
                    }
                }
            }
        } while ($changed);
        Settings::set('modules', $new);
        self::$on = [];
        self::$permOwner = null;
        $diff = [];
        foreach ($new as $c => $v) {
            if ($before[$c] !== $v) {
                $diff[$c] = ['from' => $before[$c], 'to' => $v];
            }
        }
        if ($diff) {
            Audit::log('modules.save', null, $diff, 'Modules: ' . implode(', ', array_map(static fn($c, $d) => (self::get($c)['name'] ?? $c) . ($d['to'] ? ' ενεργό' : ' ανενεργό'), array_keys($diff), $diff)), 'security', 'settings');
        }
        return $warn ? implode(' ', array_unique($warn)) : null;
    }

    // ---------- Κλάσεις και views των modules ----------

    /** Autoload: Modules\<Κωδικός>\X → modules/<κωδικός>/src/X.php */
    public static function autoload(string $class): void
    {
        if (!str_starts_with($class, 'Modules\\')) {
            return;
        }
        $parts = explode('\\', substr($class, 8));
        $code = strtolower(array_shift($parts));
        if (!preg_match(self::CODE_RE, $code) || !$parts) {
            return;
        }
        $file = (self::$dir !== '' ? self::$dir : ROOT . '/modules') . '/' . $code . '/src/' . implode('/', $parts) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }

    /** Διαδρομή view: «@κωδικός/όνομα» → modules/<κωδικός>/views/όνομα.php */
    public static function view(string $tpl): ?string
    {
        if (!str_starts_with($tpl, '@') || !preg_match('#^@([a-z][a-z0-9]{1,30})/([A-Za-z0-9_/-]+)$#', $tpl, $m) || str_contains($m[2], '..')) {
            return null;
        }
        return (self::$dir !== '' ? self::$dir : ROOT . '/modules') . '/' . $m[1] . '/views/' . $m[2] . '.php';
    }
}
