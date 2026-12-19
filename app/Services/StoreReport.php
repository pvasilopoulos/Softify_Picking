<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Αναφορά «Απόθεμα ανά χώρο»: για κάθε παραλλαγή είδους το απόθεμα του κύριου χώρου και κάθε ενημερωτικού χώρου χωριστά,
 * μαζί με τη ζήτηση των εκκρεμών παραγγελιών. Δείχνει και πού μια έλλειψη της αποθήκης καλύπτεται από άλλον χώρο.
 */
final class StoreReport
{
    /** @return array{stores:array<string,string>, main:string, rows:list<array>, kpi:array} */
    public static function build(): array
    {
        $db = App::db();
        $main = Stores::main();
        $mains = Stores::mains();
        // Στήλες: οι ενημερωτικοί χώροι· με πολλούς χώρους κατανομής και καθένας από αυτούς χωριστά
        $codes = array_values(array_filter(Stores::seen(), static fn($c) => count($mains) > 1 || !in_array($c, $mains, true)));
        $stores = [];
        foreach ($codes as $c) {
            $stores[$c] = Stores::label($c);
        }
        $meta = [];
        foreach ($db->all("SELECT l.mtrl, MAX(l.item_code) AS code, MAX(l.item_name) AS name, MAX(l.color) AS color, MAX(l.size) AS size, MAX(l.size_sort) AS size_sort,
                MAX(l.bin) AS bin, MAX(l.image_url) AS image_url, MAX(l.model_code) AS model, MAX(l.barcode) AS barcode, MAX(l.erp_mtrl) AS erp_mtrl, MAX(l.category) AS category,
                SUM(CASE WHEN o.status IN ('open','batched') THEN l.qty_open - l.qty_picked - l.qty_short ELSE 0 END) AS need,
                COUNT(DISTINCT CASE WHEN o.status IN ('open','batched') THEN o.findoc END) AS orders
              FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} GROUP BY l.mtrl") as $m) {
            $meta[(int) $m['mtrl']] = $m;
        }
        $rows = [];
        $kpi = ['items' => 0, 'main' => ['qty' => 0.0, 'items' => 0], 'stores' => array_fill_keys($codes, ['qty' => 0.0, 'items' => 0]), 'total' => 0.0,
            'need' => 0.0, 'short' => 0.0, 'cover' => 0, 'cover_qty' => 0.0, 'only' => 0, 'neg' => 0];
        foreach ($db->all('SELECT mtrl, qty, stores, updated_at FROM stock WHERE tenant_id = {T}') as $s) {
            $mtrl = (int) $s['mtrl'];
            $m = $meta[$mtrl] ?? [];
            $per = [];
            $other = 0.0;
            $st = (array) (json_decode((string) $s['stores'], true) ?: []);
            foreach ($codes as $c) {
                $per[$c] = (float) ($st[$c] ?? 0);
                if (!in_array($c, $mains, true)) {
                    $other += max(0.0, $per[$c]);   // μόνο οι ενημερωτικοί: «υπάρχει αλλού»
                }
            }
            $q = (float) $s['qty'];
            $need = max(0.0, (float) ($m['need'] ?? 0));
            $short = max(0.0, $need - max(0.0, $q));
            $row = [
                'mtrl' => $mtrl, 'code' => (string) ($m['code'] ?? $mtrl), 'name' => (string) ($m['name'] ?? ''), 'color' => $m['color'] ?? null, 'size' => $m['size'] ?? null,
                'size_sort' => (int) ($m['size_sort'] ?? 0), 'bin' => $m['bin'] ?? null, 'image_url' => $m['image_url'] ?? null, 'model' => (string) ($m['model'] ?? ''),
                'barcode' => $m['barcode'] ?? null, 'erp_mtrl' => $m['erp_mtrl'] ?? null, 'category' => $m['category'] ?? null,
                'main' => $q, 'stores' => $per, 'other' => $other, 'total' => max(0.0, $q) + $other,
                'need' => $need, 'orders' => (int) ($m['orders'] ?? 0), 'short' => $short,
                // Έλλειψη αποθήκης που υπάρχει σε άλλον χώρο: πόσα τεμάχια θα μπορούσαν να μεταφερθούν
                'transfer' => min($short, $other),
            ];
            $rows[] = $row;
            $kpi['items']++;
            $kpi['main']['qty'] += max(0.0, $q);
            $kpi['main']['items'] += $q > 0 ? 1 : 0;
            $kpi['neg'] += $q < 0 ? 1 : 0;
            foreach ($codes as $c) {
                $kpi['stores'][$c]['qty'] += max(0.0, $per[$c]);
                $kpi['stores'][$c]['items'] += $per[$c] > 0 ? 1 : 0;
            }
            $kpi['total'] += $row['total'];
            $kpi['need'] += $need;
            $kpi['short'] += $short;
            if ($row['transfer'] > 0) {
                $kpi['cover']++;
                $kpi['cover_qty'] += $row['transfer'];
            }
            $kpi['only'] += $q <= 0 && $other > 0 ? 1 : 0;
        }
        usort($rows, static fn($a, $b) => [$b['transfer'] > 0, $b['short'], $a['model'], $a['code'], $a['size_sort']] <=> [$a['transfer'] > 0, $a['short'], $b['model'], $b['code'], $b['size_sort']]);
        return ['stores' => $stores, 'main' => $main, 'mains' => $mains, 'rows' => $rows, 'kpi' => $kpi];
    }
}
