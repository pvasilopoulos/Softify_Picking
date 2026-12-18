<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Schema;

/** Μεταφορά όλων των δεδομένων από SQLite σε MySQL/MariaDB (CLI και οδηγός εγκατάστασης). */
final class DbMigrator
{
    /** Εγγραφές στη MySQL εκτός από τις ρυθμίσεις (0 = άδεια βάση). */
    public static function rowsIn(Db $dst): int
    {
        $n = 0;
        foreach ($dst->column('SHOW TABLES') as $t) {
            if ($t !== 'settings') {
                $n += (int) $dst->value("SELECT COUNT(*) FROM `$t`");
            }
        }
        return $n;
    }

    /**
     * Dump MySQL σε SQL (για Plesk → Databases → Import Dump), χωρίς εξάρτηση από mysqldump.
     * @param resource $out
     * @return array<string, int> πίνακας → εγγραφές
     */
    public static function dumpSql(Db $db, $out): array
    {
        if ($db->driver !== 'mysql') {
            throw new \RuntimeException('Το dump γίνεται από MySQL / MariaDB.');
        }
        fwrite($out, "-- Softify Picking dump " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");
        $counts = [];
        foreach ($db->column('SHOW TABLES') as $t) {
            $create = (string) ($db->one("SHOW CREATE TABLE `$t`")['Create Table'] ?? '');
            // Συμβατότητα με MySQL 8 / MariaDB 10.x: χωρίς collation νεότερων εκδόσεων
            $create = (string) preg_replace('/COLLATE[= ]utf8mb4_uca1400_ai_ci/', 'COLLATE=utf8mb4_unicode_ci', $create);
            fwrite($out, "DROP TABLE IF EXISTS `$t`;\n$create;\n");
            $n = 0;
            $rows = [];
            $st = $db->pdo->query("SELECT * FROM `$t`");
            while ($r = $st->fetch(\PDO::FETCH_NUM)) {
                $rows[] = '(' . implode(',', array_map(static fn($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $db->pdo->quote((string) $v)), $r)) . ')';
                if (++$n % 200 === 0) {
                    fwrite($out, "INSERT INTO `$t` VALUES " . implode(",\n", $rows) . ";\n");
                    $rows = [];
                }
            }
            if ($rows) {
                fwrite($out, "INSERT INTO `$t` VALUES " . implode(",\n", $rows) . ";\n");
            }
            fwrite($out, "\n");
            $counts[$t] = $n;
        }
        fwrite($out, "SET FOREIGN_KEY_CHECKS=1;\n");
        return $counts;
    }

    /**
     * @param callable(string, int):void|null $progress ανά πίνακα
     * @return array<string, int> πίνακας → εγγραφές
     */
    public static function sqliteToMysql(string $sqlitePath, Db $dst, bool $force = false, ?callable $progress = null): array
    {
        if (!is_file($sqlitePath)) {
            throw new \RuntimeException("Δεν βρέθηκε το αρχείο SQLite: $sqlitePath");
        }
        if (!extension_loaded('pdo_sqlite')) {
            throw new \RuntimeException('Για την εισαγωγή από SQLite χρειάζεται η επέκταση pdo_sqlite της PHP.');
        }
        $src = Db::connect(['driver' => 'sqlite', 'sqlite' => $sqlitePath]);
        Schema::migrate($src);   // η πηγή στην τελευταία έκδοση σχήματος, ώστε οι στήλες να ταιριάζουν
        Schema::migrate($dst);
        $tables = $src->column("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        if (!$force && ($has = self::rowsIn($dst)) > 0) {
            throw new \RuntimeException("Η βάση MySQL έχει ήδη $has εγγραφές· η εισαγωγή θα τις αντικαθιστούσε.");
        }
        $counts = [];
        $dst->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $dst->tx(function (Db $dst) use ($src, $tables, &$counts, $progress) {
                foreach ($tables as $t) {
                    $dstCols = array_column($dst->all("SHOW COLUMNS FROM `$t`"), 'Field');
                    if (!$dstCols) {
                        continue;
                    }
                    $cols = array_values(array_intersect(array_column($src->all("PRAGMA table_info(`$t`)"), 'name'), $dstCols));
                    $dst->pdo->exec("DELETE FROM `$t`");
                    $list = implode(',', array_map(static fn($c) => "`$c`", $cols));
                    $row = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
                    $batch = [];
                    $n = 0;
                    $flush = static function () use (&$batch, $dst, $t, $list, $row) {
                        if ($batch) {
                            $dst->run("INSERT INTO `$t` ($list) VALUES " . implode(',', array_fill(0, count($batch), $row)), array_merge(...$batch));
                            $batch = [];
                        }
                    };
                    $st = $src->pdo->query("SELECT $list FROM `$t`");
                    while ($r = $st->fetch(\PDO::FETCH_NUM)) {
                        $batch[] = $r;
                        if (++$n % 500 === 0) {
                            $flush();
                        }
                    }
                    $flush();
                    $counts[$t] = $n;
                    if ($progress) {
                        $progress($t, $n);
                    }
                }
            });
        } finally {
            $dst->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        // Έλεγχος: ίδια πλήθη και ίδια σύνολα σε βασικές στήλες
        $bad = [];
        foreach ($counts as $t => $n) {
            if ((int) $dst->value("SELECT COUNT(*) FROM `$t`") !== $n) {
                $bad[] = $t;
            }
        }
        $sum = static fn(Db $d) => [
            (string) $d->value('SELECT ROUND(SUM(qty_alloc), 3) FROM order_lines'),
            (string) $d->value('SELECT ROUND(SUM(lineval), 2) FROM order_lines'),
            (int) $d->value("SELECT COUNT(*) FROM orders WHERE status = 'open'"),
        ];
        // σύνολα όλης της βάσης (όλες οι εταιρείες)
        if (\App\Core\Tenant::unguarded(static fn() => $sum($src) != $sum($dst))) {
            $bad[] = 'σύνολα παραγγελιών';
        }
        if ($bad) {
            throw new \RuntimeException('Απόκλιση μετά τη μεταφορά σε: ' . implode(', ', $bad));
        }
        return $counts;
    }
}
