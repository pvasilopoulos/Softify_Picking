<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;
use App\Core\Settings;

/** Λήψη εκκρεμών παραγγελιών από το SoftOne στη βάση της εφαρμογής + FIFO. */
final class OrderSync
{
    /** @return array{orders:int, lines:int, new:int, closed:int, ms:int} */
    public function run(): array
    {
        $t0 = microtime(true);
        $rows = App::soft1()->pendingOrders();
        $extStock = App::soft1()->stock();   // ξεχωριστή υπηρεσία αποθέματος, αν υπάρχει
        $now = now();
        $stats = ['orders' => 0, 'lines' => 0, 'new' => 0, 'closed' => 0];

        $byOrder = [];
        $stock = [];
        foreach ($rows as $r) {
            $byOrder[(int) $r['FINDOC']][] = $r;
            if (isset($r['STOCK'])) {
                $stock[(int) $r['MTRL']] = (float) $r['STOCK'];
            }
        }

        if ($extStock !== null) {
            $stock = $extStock + array_map(static fn() => 0.0, $stock);
        }
        App::db()->tx(function (Db $db) use ($byOrder, $stock, $now, &$stats) {
            $known = array_flip($db->column('SELECT findoc FROM orders WHERE tenant_id = {T}'));
            foreach ($byOrder as $findoc => $lines) {
                $h = $lines[0];
                $data = [
                    'findoc' => $findoc, 'fincode' => (string) $h['FINCODE'], 'series' => (int) ($h['SERIES'] ?? 0) ?: null,
                    'trndate' => $h['TRNDATE'] ?? null, 'trdr' => isset($h['TRDR']) ? (int) $h['TRDR'] : null,
                    'customer_code' => $h['CUST_CODE'] ?? null, 'customer_name' => $h['CUST_NAME'] ?? null, 'phone' => $h['PHONE'] ?? null, 'email' => isset($h['EMAIL']) && trim((string) $h['EMAIL']) !== '' ? trim((string) $h['EMAIL']) : null,
                    'ship_address' => $h['SHIP_ADDRESS'] ?? null, 'ship_city' => $h['SHIP_CITY'] ?? null, 'ship_zip' => $h['SHIP_ZIP'] ?? null,
                    'courier_code' => isset($h['COURIER_CODE']) ? (string) $h['COURIER_CODE'] : null, 'courier_name' => $h['COURIER_NAME'] ?? null, 'shipment_id' => isset($h['SHIPMENT_ID']) ? (string) $h['SHIPMENT_ID'] : null,
                    'payment_name' => $h['PAYMENT_NAME'] ?? null, 'priority' => (int) ($h['PRIORITY'] ?? 0), 'comments' => $h['COMMENTS'] ?? null,
                    // Αντικαταβολή: από στήλη COD_AMOUNT ή, αν λείπει, όλη η αξία όταν ο τρόπος πληρωμής είναι αντικαταβολή
                    'cod_amount' => isset($h['COD_AMOUNT']) ? (float) $h['COD_AMOUNT'] : (preg_match('/αντικαταβολ|cod/iu', (string) ($h['PAYMENT_NAME'] ?? '')) ? round(array_sum(array_map(static fn($l) => (float) ($l['LINEVAL'] ?? 0), $lines)), 2) : 0.0),
                    'locker_id' => $h['LOCKER_ID'] ?? null,
                    'carrier_opts' => !empty($h['CARRIER_OPTS']) ? json_encode($h['CARRIER_OPTS']) : null,
                    'parcels' => isset($h['PARCELS']) ? (int) $h['PARCELS'] : null, 'total' => isset($h['TOTAL']) ? (float) $h['TOTAL'] : null,
                    'synced_at' => $now, 'seen_at' => $now,
                ];
                if (isset($known[$findoc])) {
                    // Τοπική κατάσταση (batch, τελάρο, εκτέλεση) δεν αλλάζει από τον συγχρονισμό
                    $db->update('orders', $data, 'findoc = ?', [$findoc]);
                    $db->run("UPDATE orders SET status = 'open' WHERE tenant_id = {T} AND findoc = ? AND status = 'closed'", [$findoc]);
                } else {
                    $db->insert('orders', $data + ['status' => 'open']);
                    $stats['new']++;
                }
                $ids = [];
                foreach ($lines as $l) {
                    $ids[] = (int) $l['MTRLINES'];
                    $db->upsert('order_lines', [
                        'findoc' => $findoc, 'mtrlines' => (int) $l['MTRLINES'], 'linenum' => (int) ($l['LINENUM'] ?? 0), 'mtrl' => (int) $l['MTRL'],
                        'item_code' => (string) $l['ITEM_CODE'], 'item_name' => $l['ITEM_NAME'] ?? null, 'barcode' => $l['BARCODE'] ?? null,
                        'model_code' => $l['MODEL_CODE'] ?? null, 'color' => $l['COLOR_NAME'] ?? null, 'size' => $l['SIZE_NAME'] ?? null,
                        'size_sort' => (int) ($l['SIZE_SORT'] ?? 0), 'category' => isset($l['CATEGORY_NAME']) && trim((string) $l['CATEGORY_NAME']) !== '' ? trim((string) $l['CATEGORY_NAME']) : null, 'bin' => $l['BIN'] ?? null, 'image_url' => $l['IMAGE_URL'] ?? null,
                        'qty_ordered' => (float) $l['QTY_ORDERED'], 'qty_open' => (float) $l['QTY_OPEN'],
                        'price' => (float) ($l['PRICE'] ?? 0), 'lineval' => (float) ($l['LINEVAL'] ?? 0),
                        'erp_mtrl' => isset($l['ERP_MTRL']) ? (int) $l['ERP_MTRL'] : null, 'dim1' => isset($l['DIM1']) ? (int) $l['DIM1'] : null,
                        'dim2' => isset($l['DIM2']) ? (int) $l['DIM2'] : null, 'dim3' => isset($l['DIM3']) ? (int) $l['DIM3'] : null,
                    ], ['findoc', 'mtrlines']);
                }
                $db->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrlines NOT IN (' . Db::in($ids) . ')', [$findoc, ...$ids]);
                $stats['orders']++;
                $stats['lines'] += count($lines);
            }
            // Ό,τι δεν είναι πια εκκρεμές στο SoftOne (εκτελέστηκε αλλού / ακυρώθηκε) κλείνει — εκτός αν δουλεύεται τώρα
            $stats['closed'] = $db->run("UPDATE orders SET status = 'closed' WHERE tenant_id = {T} AND seen_at < ? AND status = 'open'", [$now])->rowCount();

            $db->run('DELETE FROM stock WHERE tenant_id = {T}');
            foreach ($stock as $mtrl => $q) {
                $db->insert('stock', ['mtrl' => $mtrl, 'qty' => $q, 'updated_at' => $now]);
            }
        });

        (new Fifo())->run();
        Settings::setMeta('last_sync', $now);
        $stats['ms'] = (int) round((microtime(true) - $t0) * 1000);
        event('sync', null, $stats);
        return $stats;
    }

    /** Συγχρονισμός αν πέρασαν > $sec δευτερόλεπτα (για αυτόματη ανανέωση χωρίς cron). */
    public function runIfStale(int $sec = 60): ?array
    {
        $last = Settings::meta('last_sync');
        if ($last && time() - strtotime($last) < $sec) {
            return null;
        }
        return $this->run();
    }
}
