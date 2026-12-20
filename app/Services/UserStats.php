<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Απόδοση ανά χρήστη (picker / συσκευαστής) για μια περίοδο:
 * σκαναρίσματα picking, τεμάχια, ελλείψεις, λάθη, batches, συσκευασίες, εκτελέσεις, vouchers, ρυθμός ανά ώρα.
 */
final class UserStats
{
    public const PERIODS = [1 => 'Σήμερα', 7 => '7 ημέρες', 30 => '30 ημέρες'];

    public static function days(mixed $v): int
    {
        return isset(self::PERIODS[(int) $v]) ? (int) $v : 1;
    }

    public static function since(int $days): string
    {
        return date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
    }

    /** @return list<array<string,mixed>> ταξινομημένοι κατά δραστηριότητα */
    public static function period(int $days): array
    {
        return self::between(self::since($days), date('Y-m-d 23:59:59'));
    }

    /**
     * Απόδοση ανά χρήστη μεταξύ δύο χρονικών στιγμών (συμπεριλαμβάνονται και οι δύο).
     * @return list<array<string,mixed>> ταξινομημένοι κατά δραστηριότητα
     */
    public static function between(string $from, string $to, ?int $only = null): array
    {
        $db = App::db();
        $u = [];
        $uw = $only !== null ? ' AND user_id = ' . (int) $only : '';
        $row = static function (?int $id) use (&$u): void {
            $k = (int) $id;
            $u[$k] ??= ['user_id' => $k, 'name' => '', 'picked' => 0.0, 'short' => 0.0, 'scans' => 0, 'wrong' => 0, 'batches' => 0,
                'packed' => 0, 'executed' => 0, 'vouchers' => 0, 'first' => null, 'last' => null, 'pick_secs' => 0];
        };
        foreach ($db->all("SELECT user_id, result, COUNT(*) n, COALESCE(SUM(qty), 0) q, MIN(at) a, MAX(at) z FROM pick_events
                            WHERE tenant_id = {T} AND at >= ? AND at <= ?$uw GROUP BY user_id, result", [$from, $to]) as $r) {
            $row($r['user_id'] !== null ? (int) $r['user_id'] : null);
            $x = &$u[(int) $r['user_id']];
            match ($r['result']) {
                'ok' => [$x['picked'] += (float) $r['q'], $x['scans'] += (int) $r['n']],
                'short' => $x['short'] += (float) $r['q'],
                'extra', 'unknown' => $x['wrong'] += (int) $r['n'],
                default => null,
            };
            $x['first'] = min(array_filter([$x['first'], $r['a']])) ?: null;
            $x['last'] = max(array_filter([$x['last'], $r['z']])) ?: null;
            unset($x);
        }
        // Ενεργός χρόνος picking: άθροισμα κενών < 10′ μεταξύ διαδοχικών σκαναρισμάτων (χωρίς διαλείμματα)
        $prev = [];
        foreach ($db->all("SELECT user_id, at FROM pick_events WHERE tenant_id = {T} AND at >= ? AND at <= ? AND result IN ('ok','short')$uw ORDER BY user_id, at, id", [$from, $to]) as $r) {
            $k = (int) $r['user_id'];
            $t = strtotime((string) $r['at']);
            if (isset($prev[$k]) && $t - $prev[$k] < 600) {
                $u[$k]['pick_secs'] += $t - $prev[$k];
            }
            $prev[$k] = $t;
        }
        foreach ($db->all("SELECT user_id, type, COUNT(*) n, MIN(at) a, MAX(at) z FROM events WHERE tenant_id = {T} AND at >= ? AND at <= ?$uw
                            AND type IN ('pick_finish','pack','execute','voucher') GROUP BY user_id, type", [$from, $to]) as $r) {
            $row($r['user_id'] !== null ? (int) $r['user_id'] : null);
            $x = &$u[(int) $r['user_id']];
            $x[['pick_finish' => 'batches', 'pack' => 'packed', 'execute' => 'executed', 'voucher' => 'vouchers'][$r['type']]] += (int) $r['n'];
            $x['first'] = min(array_filter([$x['first'], $r['a']])) ?: null;
            $x['last'] = max(array_filter([$x['last'], $r['z']])) ?: null;
            unset($x);
        }
        if (!$u) {
            return [];
        }
        $ids = array_values(array_filter(array_keys($u)));
        $names = [];
        if ($ids) {
            foreach ($db->all('SELECT id, name FROM users WHERE tenant_id = {T} AND id IN (' . \App\Core\Db::in($ids) . ')', $ids) as $n) {
                $names[(int) $n['id']] = (string) $n['name'];
            }
        }
        foreach ($u as $k => &$x) {
            $x['name'] = $k ? ($names[$k] ?? 'Χρήστης #' . $k) : 'Σύστημα / χωρίς χρήστη';
            $x['per_hour'] = $x['pick_secs'] >= 300 ? round($x['picked'] / ($x['pick_secs'] / 3600)) : null;
            $x['accuracy'] = $x['scans'] + $x['wrong'] > 0 ? round(100 * $x['scans'] / ($x['scans'] + $x['wrong'])) : null;
            $x['score'] = $x['picked'] + 3 * ($x['packed'] + $x['executed']);
        }
        unset($x);
        $u = array_values($u);
        usort($u, static fn($a, $b) => $b['score'] <=> $a['score']);
        return $u;
    }
}
