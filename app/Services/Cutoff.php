<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Ώρα αναχώρησης courier: για κάθε μεταφορέα (κωδικός τρόπου αποστολής του SoftOne) η ώρα που περνά να παραλάβει
 * και οι ημέρες που περνά. Η εφαρμογή δείχνει αντίστροφη μέτρηση και πόσες παραγγελίες του μεταφορέα
 * δεν είναι ακόμη έτοιμες, και (αν ενεργοποιηθεί ο κανόνας) τις βάζει πρώτες στην κατανομή και στα batch.
 *
 * Ρύθμιση app.cutoffs: [κωδικός => ['time' => 'HH:MM', 'days' => [1..7]]] (1 = Δευτέρα, ISO)·
 * app.cutoff_buffer: λεπτά πριν την ώρα που πρέπει να είναι όλα έτοιμα (προειδοποίηση νωρίτερα).
 */
final class Cutoff
{
    public const DAYS = [1 => 'Δε', 2 => 'Τρ', 3 => 'Τε', 4 => 'Πε', 5 => 'Πα', 6 => 'Σα', 7 => 'Κυ'];

    /** @return array<string, array{time:string, days:list<int>}> */
    public static function config(): array
    {
        $out = [];
        foreach ((array) (App::config('app.cutoffs', []) ?: []) as $code => $c) {
            $code = self::code((string) $code);
            $t = self::time((string) ($c['time'] ?? ''));
            if ($code === '' || $t === null) {
                continue;
            }
            $days = array_values(array_unique(array_filter(array_map('intval', (array) ($c['days'] ?? [1, 2, 3, 4, 5])), static fn($d) => $d >= 1 && $d <= 7)));
            sort($days);
            $out[$code] = ['time' => $t, 'days' => $days ?: [1, 2, 3, 4, 5]];
        }
        return $out;
    }

    public static function buffer(): int
    {
        return max(0, min(240, (int) App::config('app.cutoff_buffer', 30)));
    }

    public static function code(string $c): string
    {
        return mb_strtoupper(trim($c));
    }

    /** «9:5» / «0905» / «09:05» → «09:05»· άκυρη → null */
    public static function time(string $t): ?string
    {
        $t = trim($t);
        if (!preg_match('/^(\d{1,2})[:.]?(\d{2})$/', $t, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** Επόμενη αναχώρηση του μεταφορέα από τη στιγμή $now (σήμερα αν δεν πέρασε, αλλιώς η επόμενη ημέρα που περνά). */
    public static function next(string $code, ?int $now = null): ?int
    {
        $c = self::config()[self::code($code)] ?? null;
        if (!$c) {
            return null;
        }
        $now ??= time();
        for ($i = 0; $i <= 7; $i++) {
            $day = strtotime(date('Y-m-d', $now) . " +$i day " . $c['time']);
            if ($day !== false && $day > $now && in_array((int) date('N', $day), $c['days'], true)) {
                return $day;
            }
        }
        return null;
    }

    /** Αναχώρηση σήμερα που δεν έχει περάσει ακόμη (αλλιώς null). */
    public static function today(string $code, ?int $now = null): ?int
    {
        $now ??= time();
        $n = self::next($code, $now);
        return $n !== null && date('Y-m-d', $n) === date('Y-m-d', $now) ? $n : null;
    }

    /**
     * Κλειδί ταξινόμησης για την κατανομή: όσες προλαβαίνουν σημερινή αναχώρηση πρώτες, η πιο κοντινή πρώτη.
     * @return int λεπτά μέχρι την αναχώρηση· μεγάλος αριθμός αν δεν υπάρχει σημερινή
     */
    public static function rank(?string $code, ?int $now = null): int
    {
        if ($code === null || $code === '') {
            return 999999;
        }
        $t = self::today($code, $now);
        return $t === null ? 999999 : (int) ceil(($t - ($now ?? time())) / 60);
    }

    /** Μεταφορείς που εμφανίζονται στις παραγγελίες (για τη ρύθμιση). @return list<array{code:string, name:string, n:int}> */
    public static function couriers(): array
    {
        $out = [];
        foreach (App::db()->all("SELECT courier_code AS code, MAX(courier_name) AS name, COUNT(*) AS n FROM orders
                                  WHERE tenant_id = {T} AND courier_code IS NOT NULL AND courier_code <> '' GROUP BY courier_code ORDER BY n DESC") as $r) {
            $out[self::code((string) $r['code'])] = ['code' => self::code((string) $r['code']), 'name' => (string) $r['name'], 'n' => (int) $r['n']];
        }
        foreach (array_map('strval', array_keys(self::config())) as $c) {
            $out[$c] ??= ['code' => $c, 'name' => '', 'n' => 0];
        }
        return array_values($out);
    }

    /**
     * Πίνακας αναχωρήσεων: για κάθε μεταφορέα με ώρα, η επόμενη αναχώρηση και η κατάσταση των παραγγελιών του.
     * todo = έτοιμες για picking (πλήρως διαθέσιμες, όχι σε batch) · picking = σε batch, όχι συσκευασμένες ·
     * packed = συσκευασμένες, περιμένουν εκτέλεση · sent = εκτελέστηκαν σήμερα.
     * @return list<array>
     */
    public static function board(?int $now = null): array
    {
        $cfg = self::config();
        if (!$cfg) {
            return [];
        }
        $now ??= time();
        $db = App::db();
        $cnt = [];
        $today = date('Y-m-d 00:00:00', $now);
        foreach ($db->all("SELECT UPPER(courier_code) AS c, MAX(courier_name) AS name,
                                  SUM(CASE WHEN status = 'open' AND availability = 'full' THEN 1 ELSE 0 END) AS todo,
                                  SUM(CASE WHEN status = 'batched' AND packed_at IS NULL THEN 1 ELSE 0 END) AS picking,
                                  SUM(CASE WHEN status = 'batched' AND packed_at IS NOT NULL THEN 1 ELSE 0 END) AS packed,
                                  SUM(CASE WHEN status = 'executed' AND executed_at >= ? THEN 1 ELSE 0 END) AS sent
                             FROM orders WHERE tenant_id = {T} AND courier_code IS NOT NULL AND courier_code <> ''
                              AND (status IN ('open', 'batched') OR (status = 'executed' AND executed_at >= ?))
                            GROUP BY UPPER(courier_code)", [$today, $today]) as $r) {
            $cnt[(string) $r['c']] = $r;
        }
        $names = [];
        foreach (self::couriers() as $c) {
            $names[$c['code']] = $c['name'];
        }
        $buf = self::buffer();
        $out = [];
        foreach ($cfg as $code => $c) {
            $code = (string) $code;
            $r = $cnt[$code] ?? [];
            $at = self::next($code, $now);
            $isToday = $at !== null && date('Y-m-d', $at) === date('Y-m-d', $now);
            $left = $at === null ? null : $at - $now;
            $pending = (int) ($r['todo'] ?? 0) + (int) ($r['picking'] ?? 0);
            $tone = !$isToday ? 'idle' : ($left <= $buf * 60 ? ($pending > 0 ? 'bad' : 'ok') : ($left <= ($buf + 60) * 60 && $pending > 0 ? 'warn' : 'ok'));
            $out[] = [
                'code' => $code, 'name' => (string) ($names[$code] ?? '') ?: $code, 'time' => $c['time'], 'at' => $at, 'today' => $isToday, 'left' => $left,
                'todo' => (int) ($r['todo'] ?? 0), 'picking' => (int) ($r['picking'] ?? 0), 'packed' => (int) ($r['packed'] ?? 0), 'sent' => (int) ($r['sent'] ?? 0),
                'pending' => $pending, 'tone' => $tone,
            ];
        }
        // Σημερινές πρώτες, η πιο κοντινή πρώτη
        usort($out, static fn($a, $b) => [$a['today'] ? 0 : 1, $a['at'] ?? PHP_INT_MAX] <=> [$b['today'] ? 0 : 1, $b['at'] ?? PHP_INT_MAX]);
        return $out;
    }

    /** «1:42» / «25′» / «αύριο 17:00» για την οθόνη. */
    public static function label(array $b, ?int $now = null): string
    {
        if ($b['at'] === null) {
            return '—';
        }
        if (!$b['today']) {
            $now ??= time();
            $d = (int) round((strtotime(date('Y-m-d', $b['at'])) - strtotime(date('Y-m-d', $now))) / 86400);
            return ($d === 1 ? 'αύριο' : self::DAYS[(int) date('N', $b['at'])]) . ' ' . $b['time'];
        }
        $m = (int) ceil($b['left'] / 60);
        return $m >= 60 ? intdiv($m, 60) . ':' . sprintf('%02d', $m % 60) : $m . '′';
    }
}
