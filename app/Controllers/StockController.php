<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Execute;
use App\Services\Fifo;

/** Ανάλυση αποθέματος: πώς υπολογίστηκε η διαθεσιμότητα κάθε παραγγελίας, βήμα-βήμα και ανά είδος. */
final class StockController
{
    public function index(): string
    {
        $plan = (new Fifo())->plan();
        $q = trim((string) input('q', ''));
        $items = [];
        foreach (App::db()->all("SELECT l.mtrl, MAX(l.item_code) code, MAX(l.item_name) name, MAX(l.color) color, MAX(l.size) size, MAX(l.bin) bin, MAX(l.erp_mtrl) erp_mtrl, MAX(l.image_url) image_url
                                   FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status IN ('open','batched') GROUP BY l.mtrl") as $i) {
            $m = (int) $i['mtrl'];
            $t = $plan['trace'][$m] ?? [];
            $need = array_sum(array_column($t, 'need'));
            $got = array_sum(array_column($t, 'got'));
            $i += ['stock' => $plan['stock'][$m]['qty'] ?? 0.0, 'start' => $plan['stock'][$m]['start'] ?? 0.0, 'need' => $need, 'got' => $got, 'trace' => $t];
            $i['short'] = max(0.0, $need - $i['start']);
            if ($q !== '' && !str_contains(mb_strtolower($i['code'] . ' ' . $i['name']), mb_strtolower($q))) {
                continue;
            }
            $items[] = $i;
        }
        usort($items, static fn($a, $b) => [$b['short'] > 0, $b['need']] <=> [$a['short'] > 0, $a['need']]);
        $o = $plan['orders'];
        return view('stock/index', [
            'title' => 'Ανάλυση αποθέματος', 'nav' => 'stock', 'plan' => $plan, 'items' => $items, 'q' => $q,
            'reserveMode' => Execute::reserveMode(), 'convertMode' => Execute::convertMode(),
            'kpi' => [
                'orders' => count($o), 'full' => count(array_filter($o, static fn($x) => $x['av'] === 'full')),
                'partial' => count(array_filter($o, static fn($x) => $x['av'] === 'partial')), 'none' => count(array_filter($o, static fn($x) => $x['av'] === 'none')),
                'items' => count($items), 'short' => count(array_filter($items, static fn($x) => $x['short'] > 0)),
            ],
        ]);
    }
}
