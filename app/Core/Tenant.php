<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Multi-tenant σε κοινή βάση: κάθε πίνακας πελάτη έχει στήλη tenant_id.
 * Τα queries γράφουν {T} όπου χρειάζεται το τρέχον tenant (π.χ. "WHERE o.tenant_id = {T}")·
 * το Db αντικαθιστά το {T} και αρνείται query σε πίνακα πελάτη χωρίς φίλτρο tenant_id.
 */
final class Tenant
{
    /** Πίνακες με δεδομένα πελάτη (όλοι εκτός από tenants). */
    public const SCOPED = ['settings', 'users', 'orders', 'order_lines', 'stock', 'batches', 'outbox', 'events', 'soft1_log',
        'pick_events', 'vouchers', 'workstations', 'roles', 'terminals', 'user_sessions', 'stock_issues', 'stock_counts', 'short_decisions', 'transfers', 'ai_log', 'ai_notes', 'ai_runs', 'count_tasks', 'receipts', 'receipt_lines', 'cod_imports', 'cod_lines', 'exec_presence'];

    /** Πίνακες με φίλτρο εταιρείας: της εφαρμογής και των modules. */
    public static function scoped(): array
    {
        return array_merge(self::SCOPED, Modules::tables());
    }

    /** Κωδικός εταιρείας: γράμματα/αριθμοί/παύλα. */
    public const CODE_RE = '/^[A-Za-z0-9][A-Za-z0-9_-]{1,29}$/';

    private static int $id = 1;
    private static int $unguarded = 0;
    private static ?array $row = null;

    public static function id(): int
    {
        return self::$id;
    }

    /** Αλλαγή τρέχοντος tenant (σύνδεση χρήστη, βρόχος συγχρονισμού για όλους). */
    public static function set(int $id, bool $resetUser = true): void
    {
        if ($id === self::$id && self::$row !== null) {
            return;
        }
        self::$id = $id;
        self::$row = null;
        Settings::reset();
        App::resetSoft1();
        License::reset();
        Modules::flush();
        Auth::resetRoles();
        Sessions::reset();
        \App\Services\ItemFields::reset();
        if ($resetUser) {
            Auth::reset();
        }
    }

    /** Εγγραφή του τρέχοντος tenant. */
    public static function row(): ?array
    {
        if (self::$row === null) {
            self::$row = self::find(self::$id) ?? [];
        }
        return self::$row ?: null;
    }

    public static function find(int $id): ?array
    {
        try {
            return App::db()->one('SELECT * FROM tenants WHERE id = ?', [$id]);
        } catch (\PDOException) {
            return null;   // πριν το migration 16
        }
    }

    public static function byCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        return App::db()->one('SELECT * FROM tenants WHERE LOWER(code) = LOWER(?)', [$code]);
    }

    /** @return list<array<string, mixed>> */
    public static function all(bool $activeOnly = false): array
    {
        return App::db()->all('SELECT * FROM tenants' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY is_super DESC, name');
    }

    /** Πόσα ενεργά tenants υπάρχουν (με ένα μόνο, ο κωδικός εταιρείας στο login είναι προαιρετικός). */
    public static function count(): int
    {
        try {
            return (int) App::db()->value('SELECT COUNT(*) FROM tenants WHERE active = 1');
        } catch (\PDOException) {
            return 1;
        }
    }

    /** Ο τρέχων tenant είναι ο super admin (διαχείριση tenants, έκδοση αδειών). */
    public static function isSuper(): bool
    {
        return (int) (self::row()['is_super'] ?? 0) === 1;
    }

    public static function name(): string
    {
        return (string) (self::row()['name'] ?? '');
    }

    /** Φάκελος αρχείων του tenant (ετικέτες, PDF): ο tenant 1 κρατά το storage/ όπως πριν, οι υπόλοιποι storage/t<id>/. */
    public static function dir(): string
    {
        return \ROOT . '/storage' . (self::$id > 1 ? '/t' . self::$id : '');
    }

    /** Εκτέλεση χωρίς έλεγχο tenant (migrations, εισαγωγή δεδομένων, διαχείριση tenants). */
    public static function unguarded(callable $fn): mixed
    {
        self::$unguarded++;
        try {
            return $fn();
        } finally {
            self::$unguarded--;
        }
    }

    public static function guarded(): bool
    {
        return self::$unguarded === 0;
    }

    /** Εκτέλεση για άλλο tenant και επιστροφή στο τρέχον. */
    public static function as(int $id, callable $fn): mixed
    {
        // Ο συνδεδεμένος χρήστης (του τρέχοντος tenant) μένει ίδιος· φορτώνεται πριν την αλλαγή
        if (PHP_SAPI !== 'cli' || !empty($_SESSION['uid'])) {
            Auth::user();
        }
        $prev = self::$id;
        self::set($id, false);
        try {
            return $fn();
        } finally {
            self::set($prev, false);
        }
    }
}
