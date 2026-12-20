<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Αναπλήρωση της αποθήκης (χώροι κατανομής) από άλλους χώρους (Showroom, κατάστημα κ.λπ.).
 *
 * Για κάθε είδος: στόχος = max(ελάχιστο, πωλήσεις ημέρας × ημέρες κάλυψης).
 * Ελεύθερο απόθεμα = απόθεμα αποθήκης − ό,τι χρειάζονται οι εκκρεμείς παραγγελίες + ό,τι είναι ήδη σε μεταφορά.
 * Αν το ελεύθερο είναι κάτω από το ελάχιστο, προτείνεται μεταφορά ως τον στόχο, από όποιον χώρο έχει περισσότερα.
 * Οι μεταφορές γίνονται με τις υπάρχουσες ενδοδιακινήσεις (Transfers).
 */
final class Replenish
{
    /** @return array{min:int, days:int, window:int, sold_only:bool, keep:int} */
    public static function config(): array
    {
        return [
            'min' => max(0, min(1000, (int) App::config('app.repl_min', 1))),
            'days' => max(1, min(90, (int) App::config('app.repl_days', 7))),
            'window' => max(7, min(180, (int) App::config('app.repl_window', 30))),
            'sold_only' => (bool) App::config('app.repl_sold_only', true),
            'keep' => max(0, min(100, (int) App::config('app.repl_keep', 1))),
        ];
    }

    /** Πωλήσεις (τεμάχια παραγγελιών) ανά είδος στις τελευταίες $days ημέρες. @return array<int,float> */
    public static function sales(int $days): array
    {
        $out = [];
        $since = date('Y-m-d 00:00:00', strtotime('-' . $days . ' days'));
        foreach (App::db()->all("SELECT l.mtrl, SUM(l.qty_ordered) AS q FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                                  WHERE l.tenant_id = {T} AND o.trndate >= ? GROUP BY l.mtrl", [$since]) as $r) {
            $out[(int) $r['mtrl']] = (float) $r['q'];
        }
        return $out;
    }

    /**
     * Προτάσεις αναπλήρωσης, η πιο επείγουσα πρώτη (πρώτα όσα λείπουν για παραγγελίες, μετά όσα πέφτουν κάτω από το ελάχιστο).
     * @return array{rows:list<array>, kpi:array, cfg:array}
     */
    public static function plan(?array $cfg = null): array
    {
        $cfg ??= self::config();
        $src = Transfers::sources();
        $fly = Transfers::inflight();
        $sales = self::sales($cfg['window']);
        $rows = [];
        $kpi = ['items' => 0, 'qty' => 0.0, 'orders' => 0, 'low' => 0, 'stores' => []];
        foreach (StoreReport::build()['rows'] as $r) {
            $avail = [];
            foreach ($src as $c) {
                // Στον χώρο προέλευσης μένει τουλάχιστον «keep» τεμάχιο (π.χ. για βιτρίνα), εκτός αν λείπει για παραγγελία
                if (($q = (float) ($r['stores'][$c] ?? 0)) > 0) {
                    $avail[$c] = $q;
                }
            }
            if (!$avail) {
                continue;
            }
            $sold = (float) ($sales[$r['mtrl']] ?? 0);
            if ($cfg['sold_only'] && $sold <= 0 && $r['short'] <= 0) {
                continue;
            }
            $perDay = $sold / $cfg['window'];
            $target = max((float) $cfg['min'], ceil($perDay * $cfg['days']));
            $moving = (float) ($fly[$r['mtrl']] ?? 0);
            $free = max(0.0, $r['main']) - $r['need'] + $moving;
            if ($free >= $cfg['min'] && $r['short'] - $moving <= 0) {
                continue;
            }
            $want = max(0.0, $target - $free);
            $forOrders = max(0.0, $r['short'] - $moving);
            if ($want <= 0) {
                continue;
            }
            arsort($avail);
            $plan = [];
            $left = $want;
            foreach ($avail as $c => $q) {
                if ($left <= 0) {
                    break;
                }
                // Για παραγγελίες παίρνουμε ό,τι υπάρχει· για απλή αναπλήρωση αφήνουμε «keep» τεμάχια στον χώρο
                $can = $forOrders > 0 ? $q : max(0.0, $q - $cfg['keep']);
                $take = min($can, $left);
                if ($take <= 0) {
                    continue;
                }
                $left -= $take;
                $forOrders = max(0.0, $forOrders - $take);
                $plan[] = ['from' => (string) $c, 'qty' => $take, 'have' => $q];
            }
            if (!$plan) {
                continue;
            }
            $qty = array_sum(array_column($plan, 'qty'));
            $why = $r['short'] - $moving > 0 ? 'orders' : 'low';
            $rows[] = $r + ['sold' => $sold, 'per_day' => $perDay, 'target' => $target, 'free' => $free, 'moving' => $moving, 'plan' => $plan, 'qty' => $qty, 'why' => $why];
            $kpi['items']++;
            $kpi['qty'] += $qty;
            $kpi[$why === 'orders' ? 'orders' : 'low']++;
            foreach ($plan as $p) {
                $kpi['stores'][$p['from']] = ($kpi['stores'][$p['from']] ?? 0.0) + $p['qty'];
            }
        }
        usort($rows, static fn($a, $b) => [$a['why'] === 'orders' ? 0 : 1, -$a['short'], -$a['per_day'], $a['bin'] ?? '~', $a['code']]
            <=> [$b['why'] === 'orders' ? 0 : 1, -$b['short'], -$b['per_day'], $b['bin'] ?? '~', $b['code']]);
        return ['rows' => $rows, 'kpi' => $kpi, 'cfg' => $cfg];
    }

    /** Πόσα είδη χρειάζονται αναπλήρωση (για την ένδειξη στο μενού). */
    public static function count(): int
    {
        return self::plan()['kpi']['items'];
    }
}
