<?php
declare(strict_types=1);

/**
 * Μεταφορά όλων των δεδομένων από SQLite σε MySQL/MariaDB.
 *
 *   php -d extension=pdo_sqlite bin/migrate-to-mysql.php [--sqlite=storage/app.sqlite] [--force]
 *
 * Στόχος: η βάση 'mysql' του config/config.php (το 'driver' μπορεί να είναι ακόμη 'sqlite').
 * Δημιουργεί το σχήμα, αντιγράφει όλους τους πίνακες σε μία συναλλαγή και ελέγχει τα πλήθη.
 * Αν η MySQL έχει ήδη δεδομένα, σταματά (εκτός αν δοθεί --force, που τα αντικαθιστά).
 * Η SQLite μένει ανέγγιχτη.
 */

use App\Core\Db;
use App\Core\Schema;

require dirname(__DIR__) . '/app/bootstrap.php';

$opt = getopt('', ['sqlite::', 'force']);
$cfg = require ROOT . '/config/config.php';
date_default_timezone_set($cfg['app']['timezone'] ?? 'Europe/Athens');
$srcPath = $opt['sqlite'] ?? ($cfg['db']['sqlite'] ?? ROOT . '/storage/app.sqlite');
if (!is_file($srcPath)) {
    fwrite(STDERR, "Δεν βρέθηκε η SQLite: $srcPath\n");
    exit(1);
}
if (empty($cfg['db']['mysql']['database'])) {
    fwrite(STDERR, "Λείπουν τα στοιχεία 'db' => 'mysql' στο config/config.php\n");
    exit(1);
}

$src = Db::connect(['driver' => 'sqlite', 'sqlite' => $srcPath]);
$dst = Db::connect(['driver' => 'mysql', 'mysql' => $cfg['db']['mysql']]);

$srcSchema = (int) $src->value("SELECT v FROM settings WHERE k = '_schema'");
Schema::migrate($src);   // η πηγή στην τελευταία έκδοση σχήματος, ώστε οι στήλες να ταιριάζουν
Schema::migrate($dst);

$tables = $src->column("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
$has = 0;
foreach ($tables as $t) {
    if ($t !== 'settings') {
        $has += (int) $dst->value("SELECT COUNT(*) FROM `$t`");
    }
}
if ($has > 0 && !isset($opt['force'])) {
    fwrite(STDERR, "Η MySQL έχει ήδη $has εγγραφές. Τρέξτε με --force για αντικατάσταση.\n");
    exit(2);
}

echo "Από: $srcPath (σχήμα $srcSchema)\nΠρος: MySQL {$cfg['db']['mysql']['database']}\n";
$t0 = microtime(true);
$counts = [];
$dst->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$dst->tx(function (Db $dst) use ($src, $tables, &$counts) {
    foreach ($tables as $t) {
        $dstCols = array_column($dst->all("SHOW COLUMNS FROM `$t`"), 'Field');
        $srcCols = array_column($src->all("PRAGMA table_info(`$t`)"), 'name');
        $cols = array_values(array_intersect($srcCols, $dstCols));
        $dst->pdo->exec("DELETE FROM `$t`");
        $list = implode(',', array_map(static fn($c) => "`$c`", $cols));
        $n = 0;
        $batch = [];
        $flush = static function () use (&$batch, $dst, $t, $list, $cols) {
            if (!$batch) {
                return;
            }
            $row = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
            $dst->run("INSERT INTO `$t` ($list) VALUES " . implode(',', array_fill(0, count($batch), $row)), array_merge(...$batch));
            $batch = [];
        };
        $st = $src->pdo->query("SELECT $list FROM `$t`");
        while ($r = $st->fetch(PDO::FETCH_NUM)) {
            $batch[] = $r;
            $n++;
            if (count($batch) >= 500) {
                $flush();
            }
        }
        $flush();
        $counts[$t] = $n;
        printf("  %-16s %7d\n", $t, $n);
    }
});
$dst->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

// Έλεγχος: ίδια πλήθη και ίδια σύνολα σε βασικές στήλες
$bad = [];
foreach ($counts as $t => $n) {
    if ((int) $dst->value("SELECT COUNT(*) FROM `$t`") !== $n) {
        $bad[] = $t;
    }
}
$sum = static fn(Db $d) => [
    (string) $d->value("SELECT ROUND(SUM(qty_alloc), 3) FROM order_lines"),
    (string) $d->value("SELECT ROUND(SUM(lineval), 2) FROM order_lines"),
    (int) $d->value("SELECT COUNT(*) FROM orders WHERE status = 'open'"),
];
if ($sum($src) != $sum($dst)) {
    $bad[] = 'σύνολα order_lines/orders';
}
printf("Χρόνος: %.1fs\n", microtime(true) - $t0);
if ($bad) {
    fwrite(STDERR, 'ΑΠΟΚΛΙΣΗ σε: ' . implode(', ', $bad) . "\n");
    exit(3);
}
echo "OK: όλα τα δεδομένα μεταφέρθηκαν και ελέγχθηκαν. Αλλάξτε 'driver' => 'mysql' στο config/config.php.\n";
