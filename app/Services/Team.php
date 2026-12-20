<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Παραγωγικότητα ομάδας: σύνολα, ανά χρήστη (σε σχέση με τον μέσο όρο), ανά ώρα της ημέρας, ανά ημέρα και ανά picking.
 * Πηγές: pick_events (σαρώσεις / ελλείψεις) και events (ολοκλήρωση picking, συσκευασία, εκτέλεση, voucher).
 */
final class Team
{
    public const PRESETS = ['today' => 'Σήμερα', 'yesterday' => 'Χθες', '7' => '7 ημέρες', '30' => '30 ημέρες', 'month' => 'Αυτός ο μήνας', 'custom' => 'Από – έως'];

    /** Ενεργός χρόνος: κενά μεταξύ διαδοχικών σαρώσεων μικρότερα από αυτό μετρούν ως εργασία. */
    public const GAP = 600;

    /** @return array{key:string, from:string, to:string, label:string, days:int} */
    public static function range(array $in): array
    {
        $key = array_key_exists((string) ($in['p'] ?? ''), self::PRESETS) ? (string) $in['p'] : 'today';
        $d = static fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : null;
        [$a, $b] = match ($key) {
            'yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
            '7' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
            '30' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
            'month' => [date('Y-m-01'), date('Y-m-d')],
            'custom' => [$d($in['from'] ?? '') ?? date('Y-m-d', strtotime('-6 days')), $d($in['to'] ?? '') ?? date('Y-m-d')],
            default => [date('Y-m-d'), date('Y-m-d')],
        };
        if ($a > $b) {
            [$a, $b] = [$b, $a];
        }
        // Έως 366 ημέρες ανά προβολή
        if ((strtotime($b) - strtotime($a)) / 86400 > 366) {
            $a = date('Y-m-d', strtotime($b . ' -366 days'));
        }
        $days = (int) round((strtotime($b) - strtotime($a)) / 86400) + 1;
        $label = $key === 'custom' || $key === '7' || $key === '30' || $key === 'month'
            ? self::d($a) . ($a !== $b ? ' – ' . self::d($b) : '') : self::PRESETS[$key] . ' ' . self::d($a);
        return ['key' => $key, 'from' => $a . ' 00:00:00', 'to' => $b . ' 23:59:59', 'label' => $label, 'days' => $days];
    }

    private static function d(string $ymd): string
    {
        return date('d/m/Y', strtotime($ymd));
    }

    /**
     * Όλη η εικόνα μιας περιόδου.
     * @return array{users:list<array>, total:array, avg:array, hours:array, days:list<array>, batches:list<array>}
     */
    public static function report(array $r, ?int $user = null): array
    {
        $users = array_values(array_filter(UserStats::between($r['from'], $r['to'], $user), static fn($u) => $u['user_id'] > 0));
        $total = ['picked' => 0.0, 'short' => 0.0, 'scans' => 0, 'wrong' => 0, 'batches' => 0, 'packed' => 0, 'executed' => 0, 'vouchers' => 0, 'pick_secs' => 0, 'people' => 0];
        foreach ($users as $u) {
            foreach ($total as $k => $_) {
                $total[$k] += $k === 'people' ? 1 : $u[$k];
            }
        }
        $total['per_hour'] = $total['pick_secs'] >= 300 ? round($total['picked'] / ($total['pick_secs'] / 3600)) : null;
        $total['accuracy'] = $total['scans'] + $total['wrong'] > 0 ? round(100 * $total['scans'] / ($total['scans'] + $total['wrong']), 1) : null;
        // Μέσος όρος όσων μάζεψαν (για σύγκριση ανά χρήστη)
        $pickers = array_filter($users, static fn($u) => $u['per_hour'] !== null);
        $avg = [
            'per_hour' => $pickers ? round(array_sum(array_column($pickers, 'per_hour')) / count($pickers)) : null,
            'accuracy' => ($acc = array_filter(array_column($users, 'accuracy'), static fn($v) => $v !== null)) ? round(array_sum($acc) / count($acc), 1) : null,
        ];
        foreach ($users as &$u) {
            $u['vs'] = $u['per_hour'] !== null && $avg['per_hour'] ? (int) round(100 * $u['per_hour'] / $avg['per_hour']) - 100 : null;
            $u['hours'] = round($u['pick_secs'] / 3600, 1);
            $u['short_rate'] = $u['picked'] + $u['short'] > 0 ? round(100 * $u['short'] / ($u['picked'] + $u['short']), 1) : null;
        }
        unset($u);
        return ['users' => $users, 'total' => $total, 'avg' => $avg, 'hours' => self::hours($r, $user), 'days' => self::days($r, $user),
            'batches' => $user !== null ? self::batches($r, $user) : []];
    }

    /** Ανά ώρα της ημέρας (0–23): τεμάχια που μαζεύτηκαν, συσκευασίες, παραγγελίες που ήρθαν. */
    public static function hours(array $r, ?int $user = null): array
    {
        $db = App::db();
        $h = array_fill(0, 24, ['picked' => 0.0, 'packed' => 0, 'orders' => 0]);
        $uw = $user !== null ? ' AND user_id = ' . (int) $user : '';
        foreach ($db->all("SELECT at, qty FROM pick_events WHERE tenant_id = {T} AND at >= ? AND at <= ? AND result = 'ok'$uw", [$r['from'], $r['to']]) as $e) {
            $h[(int) substr((string) $e['at'], 11, 2)]['picked'] += (float) $e['qty'];
        }
        foreach ($db->all("SELECT at FROM events WHERE tenant_id = {T} AND at >= ? AND at <= ? AND type = 'pack'$uw", [$r['from'], $r['to']]) as $e) {
            $h[(int) substr((string) $e['at'], 11, 2)]['packed']++;
        }
        if ($user === null) {
            foreach ($db->all('SELECT trndate FROM orders WHERE tenant_id = {T} AND trndate >= ? AND trndate <= ?', [$r['from'], $r['to']]) as $o) {
                $t = (string) $o['trndate'];
                if (strlen($t) >= 13 && substr($t, 11, 8) !== '00:00:00') {
                    $h[(int) substr($t, 11, 2)]['orders']++;
                }
            }
        }
        return $h;
    }

    /** Ανά ημέρα: τεμάχια, ελλείψεις, συσκευασίες, εκτελέσεις, άτομα που δούλεψαν. */
    public static function days(array $r, ?int $user = null): array
    {
        $db = App::db();
        $out = [];
        for ($t = strtotime(substr($r['from'], 0, 10)); $t <= strtotime(substr($r['to'], 0, 10)); $t += 86400) {
            $out[date('Y-m-d', $t)] = ['day' => date('Y-m-d', $t), 'picked' => 0.0, 'short' => 0.0, 'packed' => 0, 'executed' => 0, 'people' => []];
        }
        $uw = $user !== null ? ' AND user_id = ' . (int) $user : '';
        foreach ($db->all("SELECT at, user_id, result, qty FROM pick_events WHERE tenant_id = {T} AND at >= ? AND at <= ? AND result IN ('ok','short')$uw", [$r['from'], $r['to']]) as $e) {
            $k = substr((string) $e['at'], 0, 10);
            if (isset($out[$k])) {
                $out[$k][$e['result'] === 'ok' ? 'picked' : 'short'] += (float) $e['qty'];
                $out[$k]['people'][(int) $e['user_id']] = true;
            }
        }
        foreach ($db->all("SELECT at, type FROM events WHERE tenant_id = {T} AND at >= ? AND at <= ? AND type IN ('pack','execute')$uw", [$r['from'], $r['to']]) as $e) {
            $k = substr((string) $e['at'], 0, 10);
            if (isset($out[$k])) {
                $out[$k][$e['type'] === 'pack' ? 'packed' : 'executed']++;
            }
        }
        return array_values(array_map(static fn($d) => ['people' => count($d['people'])] + $d, $out));
    }

    /** Τα picking ενός χρήστη: διάρκεια (ενεργός χρόνος), τεμάχια, ρυθμός, λάθη, ελλείψεις. */
    public static function batches(array $r, int $user): array
    {
        $db = App::db();
        $b = [];
        $prev = [];
        foreach ($db->all('SELECT batch_id, at, result, qty FROM pick_events WHERE tenant_id = {T} AND user_id = ? AND at >= ? AND at <= ? ORDER BY batch_id, at, id', [$user, $r['from'], $r['to']]) as $e) {
            $k = (int) $e['batch_id'];
            $b[$k] ??= ['id' => $k, 'code' => '', 'first' => $e['at'], 'last' => $e['at'], 'picked' => 0.0, 'short' => 0.0, 'wrong' => 0, 'secs' => 0];
            $x = &$b[$k];
            $x['last'] = $e['at'];
            match ((string) $e['result']) {
                'ok' => $x['picked'] += (float) $e['qty'],
                'short' => $x['short'] += (float) $e['qty'],
                'extra', 'unknown' => $x['wrong']++,
                default => null,
            };
            $t = strtotime((string) $e['at']);
            if (isset($prev[$k]) && $t - $prev[$k] < self::GAP) {
                $x['secs'] += $t - $prev[$k];
            }
            $prev[$k] = $t;
            unset($x);
        }
        if ($b) {
            foreach ($db->all('SELECT id, code FROM batches WHERE tenant_id = {T} AND id IN (' . \App\Core\Db::in(array_keys($b)) . ')', array_keys($b)) as $x) {
                $b[(int) $x['id']]['code'] = (string) $x['code'];
            }
        }
        foreach ($b as &$x) {
            $x['per_hour'] = $x['secs'] >= 120 ? (int) round($x['picked'] / ($x['secs'] / 3600)) : null;
        }
        unset($x);
        $b = array_values($b);
        usort($b, static fn($a, $c) => strcmp((string) $c['first'], (string) $a['first']));
        return $b;
    }
}
