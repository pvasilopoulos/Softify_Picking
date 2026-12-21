<?php
declare(strict_types=1);

/**
 * Νέο module: φτιάχνει τον φάκελο modules/<κωδικός>/ με έτοιμα όλα τα κομμάτια.
 *
 *   php bin/make-module.php <κωδικός> "<Όνομα>" [--icon=box] [--table]
 *
 *   κωδικός  μικρά λατινικά γράμματα/αριθμοί (2–31), π.χ. returns
 *   --table  και πίνακας βάσης <κωδικός>_items με migration και φίλτρο εταιρείας
 *
 * Δημιουργούνται: module.php (περιγραφή, δικαίωμα, μενού, routes, ρυθμίσεις, tick), src/Controller.php,
 * views/index.php και views/settings.php. Ενεργοποιείται από Ρυθμίσεις → Modules.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('ROOT', dirname(__DIR__));

$args = array_values(array_filter(array_slice($argv, 1), static fn($a) => !str_starts_with($a, '--')));
// Επιλογές σε οποιαδήποτε θέση (το getopt σταματά στο πρώτο όρισμα χωρίς --)
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/s', $a, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}
$code = strtolower(trim((string) ($args[0] ?? '')));
$name = trim((string) ($args[1] ?? ''));
if (!preg_match('/^[a-z][a-z0-9]{1,30}$/', $code) || $name === '') {
    fwrite(STDERR, "Χρήση: php bin/make-module.php <κωδικός> \"<Όνομα>\" [--icon=box] [--table]\n  κωδικός: μικρά λατινικά γράμματα και αριθμοί, π.χ. returns\n");
    exit(1);
}
$dir = rtrim(is_string($opts['dir'] ?? null) && $opts['dir'] !== '' ? $opts['dir'] : ROOT . '/modules', '/\\') . '/' . $code;   // --dir: άλλος φάκελος (για τα tests)
if (file_exists($dir)) {
    fwrite(STDERR, "Υπάρχει ήδη το modules/$code.\n");
    exit(1);
}
$icon = is_string($opts['icon'] ?? null) && preg_match('/^[a-z-]{2,20}$/', $opts['icon']) ? $opts['icon'] : 'box';
$table = isset($opts['table']);
$ns = 'Modules\\' . ucfirst($code);
$q = static fn(string $s): string => var_export($s, true);

$migr = $table ? <<<PHP

    // Αλλαγές βάσης: τρέχουν αυτόματα μία φορά (αριθμός → εντολές). Νέα αλλαγή = νέος αριθμός, ποτέ αλλαγή παλιού.
    'migrations' => [
        1 => [
            static function (App\Core\Db \$db): void {
                \$pk = \$db->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
                \$sql = "CREATE TABLE {$code}_items (id \$pk, tenant_id INTEGER NOT NULL DEFAULT 1, title VARCHAR(200) NOT NULL, created_at DATETIME NOT NULL)";
                \$db->pdo->exec(\$sql . (\$db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : ''));
                \$db->pdo->exec('CREATE INDEX ix_{$code}_items_t ON {$code}_items (tenant_id)');
            },
        ],
    ],
    'tables' => ['{$code}_items'],   // φίλτρο εταιρείας ({T}) όπως στους πίνακες της εφαρμογής

PHP : "\n";

$module = <<<PHP
<?php
declare(strict_types=1);

// Module «{$name}» — βλ. App\\Core\\Modules για όλα τα πεδία.
return [
    'name' => {$q($name)},
    'description' => 'Περιγραφή του module σε μία πρόταση.',
    'icon' => '{$icon}',
    'version' => '1.0',
    'author' => '',
    'default' => false,          // νέο module: ενεργοποιείται από Ρυθμίσεις → Modules
    'depends' => [],             // κωδικοί modules που χρειάζεται, π.χ. ['shipments']

    // Δικαιώματα: εμφανίζονται στους ρόλους· ο Διαχειριστής τα έχει όλα
    'perm_groups' => [
        '{$code}' => [{$q($name)}, [
            '{$code}.view' => {$q($name . ': προβολή')},
            '{$code}.manage' => {$q($name . ': ρυθμίσεις και αλλαγές')},
        ]],
    ],

    // Μενού: [κλειδί, διαδρομή, εικονίδιο, ετικέτα, δικαίωμα, ομάδα («Ροή εργασίας», «Σύστημα», «Ασφάλεια»), μετρητής]
    'menu' => [
        ['{$code}', '/m/{$code}', '{$icon}', {$q($name)}, '{$code}.view', 'Ροή εργασίας'],
    ],

    // Σελίδες: δίνουν 404 όσο το module δεν είναι ενεργό
    'routes' => static function (App\\Core\\Router \$r): void {
        \$r->get('/m/{$code}', [\\{$ns}\\Controller::class, 'index'], '{$code}.view');
    },

    // Ενότητα στις Ρυθμίσεις (μέσα στη φόρμα): [κλειδί, εικονίδιο, τίτλος, υπότιτλος, view]
    'settings' => [
        ['{$code}', '{$icon}', {$q($name)}, 'Ρυθμίσεις module', '@{$code}/settings'],
    ],
    // Αποθήκευση της ενότητας (μόνο όταν το module είναι ενεργό)· επιστρέφει προειδοποίηση ή null
    'save' => static function (array \$post): ?string {
        if (!isset(\$post['{$code}_form'])) {
            return null;
        }
        App\\Core\\Settings::set('{$code}', ['note' => mb_substr(trim((string) (\$post['{$code}_note'] ?? '')), 0, 200)]);
        return null;
    },

    // Σε κάθε κύκλο του cron (bin/sync.php), ανά εταιρεία
    'tick' => null,
{$migr}];

PHP;

$controller = <<<PHP
<?php
declare(strict_types=1);

namespace {$ns};

/** Σελίδες του module «{$name}». Views: «@{$code}/όνομα» → modules/{$code}/views/όνομα.php */
final class Controller
{
    public function index(): string
    {
        \$cfg = (array) (\\App\\Core\\Settings::get('{$code}') ?: []);
        return view('@{$code}/index', ['title' => {$q($name)}, 'nav' => '{$code}', 'cfg' => \$cfg]);
    }
}

PHP;

$index = <<<PHP
<?php /** Module «{$name}»: κεντρική σελίδα. */ ?>
<div class="topbar"><div><h1><?= e(\$title) ?></h1><div class="sub">Module {$code}</div></div></div>
<section class="card">
  <div class="card-h"><?= icon('{$icon}') ?> <?= e(\$title) ?></div>
  <div style="padding:18px">
    <p>Η σελίδα του module. Σημείωση από τις ρυθμίσεις: <b><?= e((string) (\$cfg['note'] ?? '—')) ?></b></p>
    <?php if (can('{$code}.manage')): ?><p><a class="btn sm" href="/settings?pane={$code}#{$code}"><?= icon('settings', 15) ?> Ρυθμίσεις</a></p><?php endif; ?>
  </div>
</section>

PHP;

$settings = <<<PHP
<?php /** Ρυθμίσεις → {$name} (μέσα στη φόρμα των ρυθμίσεων). */ \$cfg = (array) (\\App\\Core\\Settings::get('{$code}') ?: []); ?>
<h2>{$name}</h2>
<p class="lead">Ρυθμίσεις του module.</p>
<input type="hidden" name="{$code}_form" value="1">
<section class="card">
  <div class="card-h"><?= icon('{$icon}') ?> Γενικά</div>
  <div class="fgrid">
    <label class="f"><span>Σημείωση</span><input class="input" name="{$code}_note" maxlength="200" value="<?= e((string) (\$cfg['note'] ?? '')) ?>"></label>
  </div>
</section>

PHP;

mkdir($dir . '/src', 0775, true);
mkdir($dir . '/views', 0775, true);
file_put_contents($dir . '/module.php', $module);
file_put_contents($dir . '/src/Controller.php', $controller);
file_put_contents($dir . '/views/index.php', $index);
file_put_contents($dir . '/views/settings.php', $settings);
echo "Δημιουργήθηκε το modules/$code/\n"
    . "  module.php          περιγραφή, δικαιώματα, μενού, routes, ρυθμίσεις" . ($table ? ', πίνακας' : '') . "\n"
    . "  src/Controller.php  κλάση {$ns}\\Controller\n"
    . "  views/              index.php, settings.php\n"
    . "Ενεργοποίηση: Ρυθμίσεις → Modules. Σελίδα: /m/$code\n";
