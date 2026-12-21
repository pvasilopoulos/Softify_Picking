<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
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
        $tFetch = (int) round((microtime(true) - $t0) * 1000);   // λήψη από SoftOne: εκτός βάσης, δεν μπλοκάρει την εφαρμογή
        $now = now();
        $stats = ['orders' => 0, 'lines' => 0, 'new' => 0, 'closed' => 0];

        $byOrder = [];
        $stock = $stores = [];
        foreach ($rows as $r) {
            $byOrder[(int) $r['FINDOC']][] = $r;
            if (isset($r['STOCK'])) {
                $stock[(int) $r['MTRL']] = (float) $r['STOCK'];
            }
            if (!empty($r['STORES']) && is_array($r['STORES'])) {
                $stores[(int) $r['MTRL']] = $r['STORES'];   // ενημερωτικά· δεν μπαίνουν στην κατανομή
            }
        }

        if ($extStock !== null) {
            $stock = $extStock + array_map(static fn() => 0.0, $stock);
            $stores = \App\Soft1\HttpClient::$stores + $stores;   // άλλοι χώροι από την υπηρεσία αποθέματος, αν τους στέλνει
        }
        $db = App::db();
        // Τι υπάρχει ήδη: αποτύπωμα και κατάσταση ανά παραγγελία (χωρίς κλείδωμα)
        $known = [];
        foreach ($db->all('SELECT findoc, sync_hash, status FROM orders WHERE tenant_id = {T}') as $k) {
            $known[(int) $k['findoc']] = [(string) $k['sync_hash'], (string) $k['status']];
        }
        $same = $changed = [];
        foreach ($byOrder as $findoc => $lines) {
            $hash = self::hash($lines);
            $stats['orders']++;
            $stats['lines'] += count($lines);
            if (isset($known[$findoc]) && $known[$findoc][0] === $hash && $known[$findoc][1] !== 'closed') {
                $same[] = $findoc;   // δεν άλλαξε τίποτα στο SoftOne: μόνο «το είδαμε»
            } else {
                $changed[$findoc] = [$lines, $hash];
            }
        }
        $stats['changed'] = count($changed);
        // Μικρές συναλλαγές: οι υπόλοιπες ενέργειες της εφαρμογής δεν περιμένουν όλο τον συγχρονισμό
        foreach (array_chunk($same, 500) as $ids) {
            $db->run('UPDATE orders SET seen_at = ?, synced_at = ? WHERE tenant_id = {T} AND findoc IN (' . Db::in($ids) . ')', [$now, $now, ...$ids]);
        }
        foreach (array_chunk($changed, 50, true) as $chunk) {
            $db->tx(function (Db $db) use ($chunk, $known, $now, &$stats) {
                foreach ($chunk as $findoc => [$lines, $hash]) {
                    self::write($db, (int) $findoc, $lines, $hash, $now, isset($known[$findoc]), $stats);
                }
            });
        }
        // Ό,τι δεν είναι πια εκκρεμές στο SoftOne (σβήστηκε / εκτελέστηκε αλλού / ακυρώθηκε) κλείνει
        self::closeGone($db, $now, $stats);
        Shortage::afterSync($db, $now);
        self::purgeClosed($db, $stats);
        // Απόθεμα: μόνο οι διαφορές
        $cur = [];
        $curSt = [];
        foreach ($db->all('SELECT mtrl, qty, stores FROM stock WHERE tenant_id = {T}') as $r) {
            $cur[(int) $r['mtrl']] = (float) $r['qty'];
            $curSt[(int) $r['mtrl']] = $r['stores'];
        }
        $db->tx(function (Db $db) use ($stock, $stores, $cur, $curSt, $now) {
            foreach ($stock as $mtrl => $q) {
                $sj = isset($stores[$mtrl]) ? json_encode($stores[$mtrl]) : null;
                if (!array_key_exists($mtrl, $cur)) {
                    $db->insert('stock', ['mtrl' => $mtrl, 'qty' => $q, 'stores' => $sj, 'updated_at' => $now]);
                } elseif (abs($cur[$mtrl] - $q) > 0.0005 || $curSt[$mtrl] !== $sj) {
                    $db->update('stock', ['qty' => $q, 'stores' => $sj, 'updated_at' => $now], 'mtrl = ?', [$mtrl]);
                }
            }
            $gone = array_keys(array_diff_key($cur, $stock));
            foreach (array_chunk($gone, 500) as $ids) {
                $db->run('DELETE FROM stock WHERE tenant_id = {T} AND mtrl IN (' . Db::in($ids) . ')', $ids);
            }
        });
        (new Fifo())->run();
        // AI: ετικέτες για νέες / αλλαγμένες σημειώσεις (μόνο αν είναι ενεργό στις Ρυθμίσεις → AI)
        // ως «Σύστημα»: δεν χρεώνεται σε όποιον χρήστη έτυχε να ξεκινήσει τον συγχρονισμό, μετρά μόνο στο όριο της εταιρείας
        if (\App\Services\Ai\Ai::config()['auto_flags']) {
            try {
                $n = \App\Services\Ai\Ai::asSystem(static fn() => \App\Services\Ai\Ai::on('flags')
                    ? \App\Services\Ai\Ai::traced('flags', 'sync', static fn() => \App\Services\Ai\Insights::flagPending(40))[0] : null);
                if ($n !== null) {
                    $stats['ai_flags'] = $n;
                }
            } catch (\Throwable) {
                // το AI δεν σταματά τον συγχρονισμό
            }
        }
        Settings::setMeta('last_sync', $now);
        $stats['ms'] = (int) round((microtime(true) - $t0) * 1000);
        $stats['fetch_ms'] = $tFetch;
        $stats['db_ms'] = $stats['ms'] - $tFetch;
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

    /** Αποτύπωμα των γραμμών SoftOne μιας παραγγελίας (χωρίς το απόθεμα, που αλλάζει συνεχώς). */
    /** Όριο ασφαλείας: πόσες παραγγελίες μπορούν να κλείσουν σε έναν συγχρονισμό (0 = χωρίς όριο). */
    public static function closeMax(): int
    {
        return max(0, (int) App::config('app.sync_close_max', 50));
    }

    /** Οριστική διαγραφή κλεισμένων μετά από τόσες ημέρες (0 = ποτέ). */
    public static function purgeDays(): int
    {
        return max(0, (int) App::config('app.closed_purge_days', 0));
    }

    /**
     * Κλείνουν όσες δεν ήρθαν στη λίστα εκκρεμών: οι εκκρεμείς και όσες είναι σε picking χωρίς συσκευασία
     * (μένουν δεμένες στο batch τους, για να φαίνονται με κόκκινη ένδειξη σε Picking και Εκτέλεση).
     * Όσες έχουν συσκευαστεί ή εκτελεστεί δεν αγγίζονται. Πάνω από το όριο δεν κλείνει καμία, εκτός αν εγκριθεί.
     */
    private static function closeGone(Db $db, string $now, array &$stats): void
    {
        $where = "tenant_id = {T} AND seen_at < ? AND (status = 'open' OR (status = 'batched' AND packed_at IS NULL))";
        $gone = $db->all("SELECT findoc, fincode, status, batch_id FROM orders WHERE $where", [$now]);
        if (!$gone) {
            return;
        }
        $max = self::closeMax();
        $approved = (int) Settings::meta('sync_close_approve');
        if ($max > 0 && count($gone) > $max && $approved < count($gone)) {
            $stats['close_held'] = count($gone);
            $stats['close_max'] = $max;
            Audit::log('sync.close_held', null, ['orders' => count($gone), 'max' => $max],
                'Ο συγχρονισμός θα έκλεινε ' . count($gone) . ' παραγγελίες (όριο ' . $max . '): δεν έκλεισε καμία', 'warn', 'orders');
            return;
        }
        if ($approved) {
            Settings::setMeta('sync_close_approve', '');
        }
        $ids = array_map(static fn($o) => (int) $o['findoc'], $gone);
        foreach (array_chunk($ids, 500) as $chunk) {
            $db->run("UPDATE orders SET status = 'closed', closed_at = ? WHERE $where AND findoc IN (" . Db::in($chunk) . ')', [$now, $now, ...$chunk]);
        }
        $stats['closed'] = count($gone);
        $inPick = array_values(array_filter($gone, static fn($o) => $o['status'] === 'batched'));
        if ($inPick) {
            $stats['closed_picking'] = count($inPick);
            $bt = new Batches();
            foreach (array_unique(array_map(static fn($o) => (int) $o['batch_id'], $inPick)) as $bid) {
                $bt->closeIfDone($db, $bid);
            }
            Audit::log('sync.closed_picking', null, ['orders' => array_column($inPick, 'fincode'), 'batches' => array_values(array_unique(array_column($inPick, 'batch_id')))],
                count($inPick) . ' παραγγελίες σε picking έκλεισαν στο SoftOne: ' . implode(', ', array_slice(array_column($inPick, 'fincode'), 0, 10)), 'warn', 'orders');
        }
    }

    /** Οριστική διαγραφή κλεισμένων παλαιότερων από N ημέρες (χωρίς vouchers ή εκκρεμείς αποστολές), έως 1000 ανά φορά. */
    private static function purgeClosed(Db $db, array &$stats): void
    {
        $days = self::purgeDays();
        if ($days <= 0) {
            return;
        }
        $ids = array_map('intval', $db->column(
            "SELECT o.findoc FROM orders o WHERE o.tenant_id = {T} AND o.status = 'closed' AND COALESCE(o.closed_at, o.seen_at) < ?
               AND NOT EXISTS (SELECT 1 FROM vouchers v WHERE v.tenant_id = {T} AND v.findoc = o.findoc)
               AND NOT EXISTS (SELECT 1 FROM outbox x WHERE x.tenant_id = {T} AND x.findoc = o.findoc AND x.status <> 'done')
             ORDER BY o.findoc LIMIT 1000",
            [date('Y-m-d H:i:s', strtotime("-$days days"))],
        ));
        if (!$ids) {
            return;
        }
        $db->tx(static function (Db $db) use ($ids) {
            $in = Db::in($ids);
            $db->run("DELETE FROM order_lines WHERE tenant_id = {T} AND findoc IN ($in)", $ids);
            $db->run("DELETE FROM outbox WHERE tenant_id = {T} AND findoc IN ($in)", $ids);
            $db->run("DELETE FROM orders WHERE tenant_id = {T} AND status = 'closed' AND findoc IN ($in)", $ids);
        });
        $stats['purged'] = count($ids);
        Audit::log('sync.purged', null, ['orders' => count($ids), 'days' => $days], 'Οριστική διαγραφή ' . count($ids) . ' κλεισμένων παραγγελιών (πάνω από ' . $days . ' ημέρες)', 'info', 'orders');
    }

    /** Πρόσθετα κλειδιά κεφαλίδας που κρατιούνται στη στήλη orders.extra (π.χ. CCCDELIVERY). @return list<string> */
    public static function extraKeys(): array
    {
        $k = Settings::get('sync.extra_keys');
        return is_array($k) ? array_values(array_filter(array_map('strval', $k), static fn($v) => preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,59}$/', $v))) : [];
    }

    /** Οι τιμές των πρόσθετων κλειδιών από μια κεφαλίδα ή γραμμή (null αν δεν υπάρχει κανένα). */
    public static function extra(array $h): ?array
    {
        $out = [];
        foreach (self::extraKeys() as $k) {
            if (array_key_exists($k, $h) && (is_scalar($h[$k]) || $h[$k] === null)) {
                $out[$k] = $h[$k] === null ? null : (string) $h[$k];
            }
        }
        return $out ?: null;
    }

    private static function hash(array $lines): string
    {
        return sha1('v3|' . json_encode(array_map(static function ($l) { unset($l['STOCK'], $l['STORES']); ksort($l); return $l; }, $lines), JSON_UNESCAPED_UNICODE));
    }

    /**
     * Θέση είδους: BIN ή ItemPosition / ITEM_POSITION (σε επίπεδες γραμμές SqlData).
     * Πολλές θέσεις χωρισμένες με «/», «\», «,» ή «;» (π.χ. «D3A/D3B/D2AK1») γράφονται «D3A / D3B / D2AK1» ώστε να αναδιπλώνονται· η διαδρομή ακολουθεί την πρώτη.
     */
    public static function bin(array $l): ?string
    {
        foreach (['BIN', 'ITEM_POSITION', 'ItemPosition', 'ITEMPOSITION'] as $k) {
            if (isset($l[$k]) && ($v = trim((string) $l[$k])) !== '') {
                $v = implode(' / ', array_values(array_unique(array_filter(array_map('trim', preg_split('#[/\\\\,;|]+#', $v)), static fn($x) => $x !== ''))));
                return $v !== '' ? mb_substr($v, 0, 160) : null;
            }
        }
        return null;
    }

    /** Εγγραφή μιας παραγγελίας που άλλαξε (ή είναι νέα) με τις γραμμές της. */
    private static function write(Db $db, int $findoc, array $lines, string $hash, string $now, bool $exists, array &$stats): void
    {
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
            'synced_at' => $now, 'seen_at' => $now, 'sync_hash' => $hash,
        ];
        if (self::extraKeys()) {
            // Ένθετη μορφή: EXTRA από την κεφαλίδα· επίπεδες γραμμές (SqlData): οι ίδιες στήλες στη γραμμή
            $x = isset($h['EXTRA']) && is_array($h['EXTRA']) ? $h['EXTRA'] : self::extra($h);
            $data['extra'] = $x ? json_encode($x, JSON_UNESCAPED_UNICODE) : null;
        }
        $prev = null;
        $prevMtrl = [];
        if ($exists) {
            $prev = $db->one('SELECT status, short_decision, fincode, erp_doc FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
            if ($prev && $prev['short_decision']) {
                $prevMtrl = array_map('intval', $db->column('SELECT mtrl FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$findoc]));
            }
            // Τοπική κατάσταση (batch, τελάρο, εκτέλεση) δεν αλλάζει από τον συγχρονισμό
            $db->update('orders', $data, 'findoc = ?', [$findoc]);
            // Ξαναεμφανίστηκε στο SoftOne: επιστρέφει στις εκκρεμείς, εκτός batch, με μηδενισμένη συλλογή
            if ($db->run("UPDATE orders SET status = 'open', closed_at = NULL, batch_id = NULL, tote = NULL, picked_at = NULL WHERE tenant_id = {T} AND findoc = ? AND status = 'closed'", [$findoc])->rowCount()) {
                $db->run('UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0 WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
            }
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
                'size_sort' => (int) ($l['SIZE_SORT'] ?? 0), 'category' => isset($l['CATEGORY_NAME']) && trim((string) $l['CATEGORY_NAME']) !== '' ? trim((string) $l['CATEGORY_NAME']) : null, 'bin' => self::bin($l), 'image_url' => $l['IMAGE_URL'] ?? null,
                'qty_ordered' => (float) $l['QTY_ORDERED'], 'qty_open' => (float) $l['QTY_OPEN'],
                'price' => (float) ($l['PRICE'] ?? 0), 'lineval' => (float) ($l['LINEVAL'] ?? 0),
                'erp_mtrl' => isset($l['ERP_MTRL']) ? (int) $l['ERP_MTRL'] : null, 'dim1' => isset($l['DIM1']) ? (int) $l['DIM1'] : null,
                'dim2' => isset($l['DIM2']) ? (int) $l['DIM2'] : null, 'dim3' => isset($l['DIM3']) ? (int) $l['DIM3'] : null,
            ], ['findoc', 'mtrlines']);
        }
        $db->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrlines NOT IN (' . Db::in($ids) . ')', [$findoc, ...$ids]);
        // Υπόλοιπο μετά από μερική αποστολή / απάντηση σε πρόταση αντικατάστασης
        Shortage::onSync($db, $prev, $findoc, $prevMtrl, $now);
        // Αλλαγές παραγγελιών που ισχύουν μόνο τοπικά (ρύθμιση του module) δεν χάνονται στον συγχρονισμό
        if ($exists && \App\Core\Modules::on('orderedit')) {
            \Modules\Orderedit\Edits::onSync($db, $findoc);
        }
    }
}
