<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Settings;

final class DashboardController
{
    public function index(): string
    {
        $db = App::db();
        $today = date('Y-m-d 00:00:00');
        $kpi = [
            'open'      => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
            'full'      => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full'"),
            'batched'   => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched'"),
            'executed'  => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [$today]),
            'pieces'    => (float) $db->value("SELECT COALESCE(SUM(CASE WHEN o.picked_at IS NOT NULL THEN l.qty_picked ELSE l.qty_open END), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status = 'executed' AND o.executed_at >= ?", [$today]),
            'problems'  => (int) $db->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND status IN ('failed', 'uncertain')"),
            'oldest'    => $db->value("SELECT MIN(trndate) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
        ];
        $byHour = [];
        foreach ($db->column("SELECT executed_at FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [$today]) as $at) {
            $h = (int) date('G', strtotime((string) $at));
            $byHour[$h] = ($byHour[$h] ?? 0) + 1;
        }
        // Ωράριο 07–21, που επεκτείνεται αν υπάρχουν εκτελέσεις εκτός ωραρίου
        $hours = [];
        for ($h = min(7, $byHour ? min(array_keys($byHour)) : 7), $to = max(21, $byHour ? max(array_keys($byHour)) : 21); $h <= $to; $h++) {
            $hours[$h] = $byHour[$h] ?? 0;
        }
        $people = $db->all(
            "SELECT u.name,
                    SUM(CASE WHEN e.type = 'execute' THEN 1 ELSE 0 END) AS executed,
                    (SELECT COUNT(*) FROM pick_events p WHERE p.tenant_id = {T} AND p.user_id = u.id AND p.at >= ? AND p.result = 'ok') AS scans,
                    (SELECT COUNT(*) FROM pick_events p WHERE p.tenant_id = {T} AND p.user_id = u.id AND p.at >= ? AND p.result IN ('unknown','extra')) AS errors
               FROM users u LEFT JOIN events e ON e.tenant_id = {T} AND e.user_id = u.id AND e.at >= ?
              WHERE u.tenant_id = {T} AND u.active = 1 GROUP BY u.id, u.name ORDER BY executed DESC, scans DESC",
            [$today, $today, $today],
        );
        $couriers = $db->all("SELECT courier_code, MAX(courier_name) AS courier_name, MAX(shipment_id) AS shipment_id, COALESCE(MAX(courier_name), '—') AS name, COUNT(*) AS n, SUM(CASE WHEN availability = 'full' THEN 1 ELSE 0 END) AS ready
                                FROM orders WHERE tenant_id = {T} AND status = 'open' GROUP BY courier_code ORDER BY n DESC");
        $activity = $db->all("SELECT e.*, u.name AS user_name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
                               WHERE e.tenant_id = {T} AND e.type IN ('execute','execute_failed','batch_create','pick_finish','sync') ORDER BY e.id DESC LIMIT 12");
        // Είδη σε εκκρεμείς παραγγελίες (ανά παραλλαγή): τα πιο ζητημένα και όσα δεν καλύπτονται από το απόθεμα
        $itemSql = "SELECT l.mtrl, MAX(l.erp_mtrl) AS erp_mtrl, MAX(l.image_url) AS image_url, MAX(l.item_name) AS item_name, MAX(l.item_code) AS item_code,
                           MAX(l.color) AS color, MAX(l.size) AS size, SUM(l.qty_open) AS qty, SUM(l.qty_open - l.qty_alloc) AS short, COUNT(DISTINCT l.findoc) AS orders
                      FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                     WHERE l.tenant_id = {T} AND o.status = 'open' GROUP BY l.mtrl";
        $topItems = $db->all("$itemSql ORDER BY qty DESC, orders DESC LIMIT 8");
        $shortItems = $db->all("$itemSql HAVING SUM(l.qty_open - l.qty_alloc) > 0 ORDER BY short DESC, orders DESC LIMIT 8");
        return view('dashboard/index', [
            'title' => 'Dashboard', 'nav' => 'dashboard', 'kpi' => $kpi, 'hours' => $hours, 'people' => $people, 'couriers' => $couriers,
            'activity' => $activity, 'topItems' => $topItems, 'shortItems' => $shortItems, 'lastSync' => Settings::meta('last_sync'), 'mode' => App::soft1()->mode(),
        ]);
    }
}
