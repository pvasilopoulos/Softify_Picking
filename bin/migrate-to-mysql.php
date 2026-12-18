<?php
declare(strict_types=1);

/**
 * Μεταφορά όλων των δεδομένων από SQLite σε MySQL/MariaDB.
 *
 *   php -d extension=pdo_sqlite bin/migrate-to-mysql.php [--sqlite=storage/app.sqlite] [--force]
 *
 * Στόχος: η βάση 'mysql' του config/config.php (το 'driver' μπορεί να είναι ακόμη 'sqlite').
 * Δημιουργεί το σχήμα, αντιγράφει όλους τους πίνακες σε μία συναλλαγή και ελέγχει πλήθη και σύνολα.
 * Αν η MySQL έχει ήδη δεδομένα, σταματά (εκτός αν δοθεί --force, που τα αντικαθιστά). Η SQLite μένει ανέγγιχτη.
 * (Σε Plesk το ίδιο γίνεται και από τον οδηγό εγκατάστασης /setup.)
 */

use App\Core\Db;
use App\Services\DbMigrator;

require dirname(__DIR__) . '/app/bootstrap.php';

$opt = getopt('', ['sqlite::', 'force']);
$cfg = require ROOT . '/config/config.php';
$srcPath = $opt['sqlite'] ?? ($cfg['db']['sqlite'] ?? ROOT . '/storage/app.sqlite');
if (empty($cfg['db']['mysql']['database'])) {
    fwrite(STDERR, "Λείπουν τα στοιχεία 'db' => 'mysql' στο config/config.php\n");
    exit(1);
}
echo "Από: $srcPath\nΠρος: MySQL {$cfg['db']['mysql']['database']}\n";
$t0 = microtime(true);
try {
    DbMigrator::sqliteToMysql($srcPath, Db::connect(['driver' => 'mysql', 'mysql' => $cfg['db']['mysql']]), isset($opt['force']),
        static fn(string $t, int $n) => printf("  %-16s %7d\n", $t, $n));
} catch (\RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . (str_contains($e->getMessage(), 'ήδη') ? " Τρέξτε με --force για αντικατάσταση.\n" : "\n"));
    exit(2);
}
printf("Χρόνος: %.1fs\nOK: όλα τα δεδομένα μεταφέρθηκαν και ελέγχθηκαν. Αλλάξτε 'driver' => 'mysql' στο config/config.php.\n", microtime(true) - $t0);
