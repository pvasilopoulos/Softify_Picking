<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Settings;

final class DashboardController
{
    /** Περίοδοι: κλειδί => [ετικέτα, ημέρες] (0 = σήμερα, -1 = χθες) */
    public const PERIODS = ['today' => ['Σήμερα', 0], 'yesterday' => ['Χθες', -1], '7d' => ['7 ημέρες', 7], '30d' => ['30 ημέρες', 30]];

    /** @return array{0:string,1:string,2:string,3:string} [από, έως, προηγ. από, προηγ. έως] */
    private static function range(string $p): array
    {
        $d0 = strtotime('today');
        [$from, $to] = match ($p) {
            'yesterday' => [$d0 - 86400, $d0],
            '7d'  => [$d0 - 6 * 86400, $d0 + 86400],
            '30d' => [$d0 - 29 * 86400, $d0 + 86400],
            default => [$d0, $d0 + 86400],
        };
        $len = $to - $from;
        // Σύγκριση: σήμερα έως τώρα ↔ χθες έως την ίδια ώρα
        $prevTo = $p === 'today' ? time() - 86400 : $from;
        $f = static fn(int $t) => date('Y-m-d H:i:s', $t);
        return [$f($from), $f($p === 'today' ? time() + 1 : $to), $f($from - $len), $f($prevTo)];
    }

    public function index(): string
    {
        $db = App::db();
        $p = array_key_exists((string) ($_GET['p'] ?? ''), self::PERIODS) ? (string) $_GET['p'] : 'today';
        [$from, $to, $pFrom, $pTo] = self::range($p);
        $lateBefore = OrdersController::lateBefore();

        $period = static function (string $a, string $b) use ($db): array {
            $r = $db->one("SELECT COUNT(*) AS n, COALESCE(SUM(total), 0) AS val FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ? AND executed_at < ?", [$a, $b]) ?? [];
            return [
                'executed' => (int) ($r['n'] ?? 0),
                'value' => (float) ($r['val'] ?? 0),
                'pieces' => (float) $db->value("SELECT COALESCE(SUM(CASE WHEN o.picked_at IS NOT NULL THEN l.qty_picked ELSE l.qty_open END), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                    WHERE l.tenant_id = {T} AND o.status = 'executed' AND o.executed_at >= ? AND o.executed_at < ?", [$a, $b]),
                'vouchers' => (int) $db->value("SELECT COUNT(*) FROM vouchers WHERE tenant_id = {T} AND created_at >= ? AND created_at < ? AND status <> 'cancelled'", [$a, $b]),
                'scans' => (int) $db->value("SELECT COUNT(*) FROM pick_events WHERE tenant_id = {T} AND at >= ? AND at < ? AND result = 'ok'", [$a, $b]),
                'scan_err' => (int) $db->value("SELECT COUNT(*) FROM pick_events WHERE tenant_id = {T} AND at >= ? AND at < ? AND result IN ('unknown', 'extra')", [$a, $b]),
                'batches' => (int) $db->value("SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND created_at >= ? AND created_at < ? AND deleted_at IS NULL", [$a, $b]),
            ];
        };
        $cur = $period($from, $to);
        $prev = $period($pFrom, $pTo);

        $pipe = [
            'none'     => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND COALESCE(availability, 'none') = 'none'"),
            'partial'  => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'partial'"),
            'full'     => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full'"),
            'batched'  => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched' AND packed_at IS NULL"),
            'packed'   => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched' AND packed_at IS NOT NULL"),
            'executed' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [date('Y-m-d 00:00:00')]),
        ];
        $kpi = [
            'open'      => $pipe['none'] + $pipe['partial'] + $pipe['full'],
            'late'      => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND trndate < ?", [$lateBefore]),
            'late_full' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full' AND trndate < ?", [$lateBefore]),
            'urgent'    => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND priority > 0"),
            'problems'  => (int) $db->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND status IN ('failed', 'uncertain')"),
            'oldest'    => $db->value("SELECT MIN(trndate) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
            'open_value' => (float) $db->value("SELECT COALESCE(SUM(total), 0) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full'"),
        ];

        // Γράφημα: ανά ώρα (μία ημέρα) ή ανά ημέρα (7/30), με την προηγούμενη περίοδο για σύγκριση
        $daily = in_array($p, ['7d', '30d'], true);
        $bucket = static fn(string $at) => $daily ? substr($at, 0, 10) : (int) date('G', strtotime($at));
        $series = $prevSeries = [];
        foreach ($db->column("SELECT executed_at FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ? AND executed_at < ?", [$from, $to]) as $at) {
            $k = $bucket((string) $at); $series[$k] = ($series[$k] ?? 0) + 1;
        }
        if (!$daily) {
            foreach ($db->column("SELECT executed_at FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ? AND executed_at < ?", [$pFrom, date('Y-m-d H:i:s', strtotime($pFrom) + 86400)]) as $at) {
                $k = $bucket((string) $at); $prevSeries[$k] = ($prevSeries[$k] ?? 0) + 1;
            }
        }
        $chart = [];
        if ($daily) {
            for ($t = strtotime(substr($from, 0, 10)), $end = strtotime($to); $t < $end; $t += 86400) {
                $k = date('Y-m-d', $t);
                $chart[] = ['label' => date($p === '30d' ? 'd' : 'D d', $t), 'full' => date('d/m', $t), 'n' => $series[$k] ?? 0, 'prev' => null, 'now' => $k === date('Y-m-d')];
            }
            $dayGr = ['Mon' => 'Δευ', 'Tue' => 'Τρι', 'Wed' => 'Τετ', 'Thu' => 'Πεμ', 'Fri' => 'Παρ', 'Sat' => 'Σάβ', 'Sun' => 'Κυρ'];
            foreach ($chart as &$c) { $c['label'] = strtr($c['label'], $dayGr); } unset($c);
        } else {
            $keys = array_merge(array_keys($series), array_keys($prevSeries));
            for ($h = min(7, $keys ? min($keys) : 7), $hTo = max(21, $keys ? max($keys) : 21); $h <= $hTo; $h++) {
                $chart[] = ['label' => sprintf('%02d', $h), 'full' => sprintf('%02d:00', $h), 'n' => $series[$h] ?? 0, 'prev' => $prevSeries[$h] ?? 0, 'now' => $p === 'today' && $h === (int) date('G')];
            }
        }

        $batches = $db->all("SELECT b.id, b.code, b.created_at, b.picked_at, u.name AS user_name,
                                    COUNT(o.findoc) AS n, SUM(CASE WHEN o.packed_at IS NOT NULL OR o.status = 'executed' THEN 1 ELSE 0 END) AS packed,
                                    SUM(CASE WHEN o.status = 'executed' THEN 1 ELSE 0 END) AS executed
                               FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id
                               LEFT JOIN orders o ON o.tenant_id = {T} AND o.batch_id = b.id
                              WHERE b.tenant_id = {T} AND b.status = 'open' AND b.deleted_at IS NULL
                              GROUP BY b.id, b.code, b.created_at, b.picked_at, u.name ORDER BY b.id DESC LIMIT 6");
        foreach ($batches as &$b) {
            $pk = $db->one("SELECT COALESCE(SUM(l.qty_open), 0) AS q, COALESCE(SUM(l.qty_picked + l.qty_short), 0) AS d FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                             WHERE l.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched'", [$b['id']]) ?? ['q' => 0, 'd' => 0];
            $b['pick_pct'] = (float) $pk['q'] > 0 ? (int) floor(100 * (float) $pk['d'] / (float) $pk['q']) : 100;
        }
        unset($b);

        $people = $db->all(
            "SELECT u.id, u.name,
                    (SELECT COUNT(*) FROM events e WHERE e.tenant_id = {T} AND e.user_id = u.id AND e.type = 'execute' AND e.at >= ? AND e.at < ?) AS executed,
                    (SELECT COUNT(*) FROM events e WHERE e.tenant_id = {T} AND e.user_id = u.id AND e.type = 'voucher' AND e.at >= ? AND e.at < ?) AS vouchers,
                    (SELECT COUNT(*) FROM pick_events p WHERE p.tenant_id = {T} AND p.user_id = u.id AND p.at >= ? AND p.at < ? AND p.result = 'ok') AS scans,
                    (SELECT COUNT(*) FROM pick_events p WHERE p.tenant_id = {T} AND p.user_id = u.id AND p.at >= ? AND p.at < ? AND p.result IN ('unknown','extra')) AS errors
               FROM users u WHERE u.tenant_id = {T} AND u.active = 1",
            [$from, $to, $from, $to, $from, $to, $from, $to],
        );
        $people = array_values(array_filter($people, static fn($x) => $x['executed'] || $x['scans'] || $x['vouchers']));
        usort($people, static fn($a, $b) => [$b['executed'], $b['scans']] <=> [$a['executed'], $a['scans']]);

        $couriers = $db->all("SELECT courier_code, MAX(courier_name) AS courier_name, MAX(shipment_id) AS shipment_id, MAX(carrier) AS carrier, COALESCE(MAX(courier_name), '—') AS name, COUNT(*) AS n,
                                     SUM(CASE WHEN availability = 'full' THEN 1 ELSE 0 END) AS ready, SUM(CASE WHEN trndate < ? THEN 1 ELSE 0 END) AS late
                                FROM orders WHERE tenant_id = {T} AND status = 'open' GROUP BY courier_code ORDER BY n DESC", [$lateBefore]);
        $activity = $db->all("SELECT e.*, u.name AS user_name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
                               WHERE e.tenant_id = {T} AND e.type IN ('execute','execute_failed','batch_create','pick_finish','voucher','voucher_error','voucher_cancel','unbatch') ORDER BY e.id DESC LIMIT 14");
        $itemSql = "SELECT l.mtrl, MAX(l.erp_mtrl) AS erp_mtrl, MAX(l.image_url) AS image_url, MAX(l.item_name) AS item_name, MAX(l.item_code) AS item_code,
                           MAX(l.color) AS color, MAX(l.size) AS size, SUM(l.qty_open) AS qty, SUM(l.qty_open - l.qty_alloc) AS short, COUNT(DISTINCT l.findoc) AS orders
                      FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                     WHERE l.tenant_id = {T} AND o.status = 'open' GROUP BY l.mtrl";
        $topItems = $db->all("$itemSql ORDER BY qty DESC, orders DESC LIMIT 8");
        $shortItems = $db->all("$itemSql HAVING SUM(l.qty_open - l.qty_alloc) > 0 ORDER BY short DESC, orders DESC LIMIT 8");
        $lastSync = Settings::meta('last_sync');
        $syncSec = (int) App::config('app.sync_seconds', 60);
        return view('dashboard/index', [
            'title' => 'Dashboard', 'nav' => 'dashboard', 'p' => $p, 'cur' => $cur, 'prev' => $prev, 'pipe' => $pipe, 'kpi' => $kpi, 'chart' => $chart, 'daily' => $daily,
            'batches' => $batches, 'people' => $people, 'couriers' => $couriers, 'activity' => $activity, 'topItems' => $topItems, 'shortItems' => $shortItems,
            'lastSync' => $lastSync, 'syncStale' => $lastSync && strtotime((string) $lastSync) < time() - max(300, 5 * $syncSec), 'mode' => App::soft1()->mode(),
        ]);
    }
}
