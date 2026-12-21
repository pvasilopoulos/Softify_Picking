<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/** Λεπτό wrapper πάνω στο PDO (SQLite για τοπικά, MySQL για παραγωγή). */
final class Db
{
    private function __construct(public readonly PDO $pdo, public readonly string $driver)
    {
    }

    public static function connect(array $c): self
    {
        if (($c['driver'] ?? 'sqlite') === 'mysql') {
            $m = $c['mysql'];
            if (!extension_loaded('pdo_mysql')) {
                throw new \RuntimeException('Λείπει η επέκταση pdo_mysql της PHP.');
            }
            $dsn = !empty($m['socket'])
                ? "mysql:unix_socket={$m['socket']};dbname={$m['database']};charset=utf8mb4"
                : 'mysql:host=' . ($m['host'] ?? '127.0.0.1') . ';port=' . (int) ($m['port'] ?? 3306) . ";dbname={$m['database']};charset=utf8mb4";
            // Ζώνη ώρας της εφαρμογής (όχι του server), αυστηρή λειτουργία, utf8mb4
            $tz = (new \DateTime('now', new \DateTimeZone(date_default_timezone_get())))->format('P');
            $pdo = new PDO($dsn, $m['username'], $m['password'], [
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => (bool) ($m['persistent'] ?? false),
                PDO::ATTR_TIMEOUT => (int) ($m['timeout'] ?? 5),
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '$tz', "
                    . "sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
            ]);
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $driver = 'mysql';
        } else {
            if (!extension_loaded('pdo_sqlite')) {
                throw new \RuntimeException('Λείπει η επέκταση pdo_sqlite (php -d extension=pdo_sqlite …).');
            }
            $path = $c['sqlite'];
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0775, true);
            }
            $pdo = new PDO('sqlite:' . $path);
            $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000;');
            $driver = 'sqlite';
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        return new self($pdo, $driver);
    }

    public function run(string $sql, array $p = []): \PDOStatement
    {
        $sql = self::scope($sql);
        $st = $this->pdo->prepare($sql);
        $st->execute(array_values($p) === $p ? $p : $p);
        return $st;
    }

    public function all(string $sql, array $p = []): array
    {
        return $this->run($sql, $p)->fetchAll();
    }

    public function one(string $sql, array $p = []): ?array
    {
        $r = $this->run($sql, $p)->fetch();
        return $r === false ? null : $r;
    }

    public function value(string $sql, array $p = []): mixed
    {
        $v = $this->run($sql, $p)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function column(string $sql, array $p = []): array
    {
        return $this->run($sql, $p)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function insert(string $table, array $data): int
    {
        $data = self::withTenant($table, $data);
        $cols = array_keys($data);
        $this->run('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($data));
        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $p = []): int
    {
        $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($data)));
        if (in_array($table, Tenant::scoped(), true)) {
            $where = "($where) AND tenant_id = {T}";
        }
        return $this->run("UPDATE $table SET $set WHERE $where", [...array_values($data), ...$p])->rowCount();
    }

    /** INSERT ή UPDATE με βάση το πρωτεύον κλειδί. */
    public function upsert(string $table, array $data, array $keys): void
    {
        $data = self::withTenant($table, $data);
        if (in_array($table, Tenant::scoped(), true) && !in_array('tenant_id', $keys, true)) {
            array_unshift($keys, 'tenant_id');
        }
        $cols = array_keys($data);
        $ph = implode(',', array_fill(0, count($cols), '?'));
        $upd = array_diff($cols, $keys);
        if ($this->driver === 'mysql') {
            $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph) ON DUPLICATE KEY UPDATE "
                . implode(', ', array_map(static fn($c) => "$c = VALUES($c)", $upd));
        } else {
            $sql = "INSERT INTO $table (" . implode(',', $cols) . ") VALUES ($ph) ON CONFLICT(" . implode(',', $keys) . ') DO UPDATE SET '
                . implode(', ', array_map(static fn($c) => "$c = excluded.$c", $upd));
        }
        $this->run($sql, array_values($data));
    }

    /** Συναλλαγή· στο SQLite με εγγυημένο κλείδωμα εγγραφής από την αρχή. */
    public function tx(callable $fn): mixed
    {
        // Κλείδωμα ανά εταιρεία: οι εγγραφές μιας εταιρείας δεν περιμένουν τις άλλες
        $lock = 'mys_picking_write_' . Tenant::id();
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('BEGIN IMMEDIATE');
        } else {
            // Όπως το BEGIN IMMEDIATE: μία συναλλαγή εγγραφής τη φορά (κατανομή αποθέματος, batches, picking)
            if ((int) $this->value("SELECT GET_LOCK(?, 15)", [$lock]) !== 1) {
                throw new \RuntimeException('Η βάση είναι απασχολημένη, δοκιμάστε ξανά.');
            }
            $this->pdo->beginTransaction();
        }
        try {
            $r = $fn($this);
            if ($this->driver === 'sqlite') {
                $this->pdo->exec('COMMIT');
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            return $r;
        } catch (\Throwable $e) {
            if ($this->driver === 'sqlite') {
                $this->pdo->exec('ROLLBACK');
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            if ($this->driver === 'mysql') {
                $this->value('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    /**
     * Διαγραφή σε κομμάτια (για πίνακες εκατομμυρίων γραμμών): δεν κρατά κλειδώματα για πολύ και δεν γεμίζει το undo log.
     * Το $where πρέπει να περιέχει φίλτρο tenant ({T}). @return int γραμμές που διαγράφηκαν
     */
    public function deleteChunked(string $table, string $where, array $p = [], int $chunk = 5000, int $maxChunks = 200): int
    {
        $total = 0;
        for ($i = 0; $i < $maxChunks; $i++) {
            $ids = $this->column("SELECT id FROM $table WHERE $where ORDER BY id LIMIT $chunk", $p);
            if (!$ids) {
                break;
            }
            $total += $this->run("DELETE FROM $table WHERE tenant_id = {T} AND id IN (" . self::in($ids) . ')', $ids)->rowCount();
            if (count($ids) < $chunk) {
                break;
            }
        }
        return $total;
    }

    /**
     * Tenant: το {T} γίνεται το τρέχον tenant id. Query σε πίνακα πελάτη χωρίς αναφορά σε tenant_id απορρίπτεται,
     * ώστε ένα ξεχασμένο φίλτρο να μη δείξει ποτέ δεδομένα άλλου πελάτη.
     */
    public static function scope(string $sql): string
    {
        if (str_contains($sql, '{T}')) {
            $sql = str_replace('{T}', (string) Tenant::id(), $sql);
        }
        if (Tenant::guarded() && preg_match_all('/\\b(?:FROM|JOIN|INTO|UPDATE)\\s+([a-z_]+)/i', $sql, $m)) {
            $refs = count(array_filter($m[1], static fn($t) => in_array(strtolower($t), Tenant::scoped(), true)));
            if ($refs > 0 && substr_count(strtolower($sql), 'tenant_id') < $refs) {
                throw new \LogicException('Query χωρίς φίλτρο tenant: ' . preg_replace('/\\s+/', ' ', mb_substr($sql, 0, 300)));
            }
        }
        return $sql;
    }

    /** Νέα εγγραφή σε πίνακα πελάτη: προστίθεται το τρέχον tenant (αν δεν δόθηκε ρητά). */
    private static function withTenant(string $table, array $data): array
    {
        if (in_array($table, Tenant::scoped(), true) && !array_key_exists('tenant_id', $data)) {
            $data = ['tenant_id' => Tenant::id()] + $data;
        }
        return $data;
    }

    public static function in(array $values): string
    {
        return $values ? implode(',', array_fill(0, count($values), '?')) : 'NULL';
    }
}
