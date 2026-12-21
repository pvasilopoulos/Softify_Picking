<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;

/** Batches picking: μια παραγγελία ανήκει το πολύ σε ένα ενεργό batch. */
final class Batches
{
    /**
     * @param list<int> $findocs
     * @return array{id:int, code:string, taken:list<int>}  taken = όσες είχαν ήδη πάρει άλλοι
     */
    public function create(array $findocs, ?int $userId = null): array
    {
        $findocs = array_values(array_unique(array_map('intval', $findocs)));
        if (!$findocs) {
            throw new \RuntimeException('Δεν επιλέχθηκαν παραγγελίες.');
        }
        $tc = Totes::config();
        $max = Totes::capacity($tc);
        if (count($findocs) > $max) {
            throw new \RuntimeException("Το batch μπορεί να έχει μέχρι $max παραγγελίες" . ($tc['mode'] === 'single' ? '' : " ({$tc['max']} τελάρα" . ($tc['mode'] === 'shared' ? " × {$tc['per']} παραγγελίες" : '') . ')') . '.');
        }
        return App::db()->tx(function (Db $db) use ($findocs, $userId, $tc) {
            // Μέσα στη συναλλαγή: μόνο όσες είναι ακόμη ελεύθερες
            $freeRows = $db->all("SELECT findoc, priority, courier_code FROM orders WHERE tenant_id = {T} AND status = 'open' AND findoc IN (" . Db::in($findocs) . ') ORDER BY findoc', $findocs);
            $free = array_map('intval', array_column($freeRows, 'findoc'));
            if (!$free) {
                throw new \RuntimeException('Οι παραγγελίες έχουν ήδη μπει σε άλλο batch ή δεν είναι πια εκκρεμείς.');
            }
            $day = date('ymd');
            $n = 1 + (int) $db->value('SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND code LIKE ?', ["PK-$day-%"]);
            $code = sprintf('PK-%s-%03d', $day, $n);
            $id = $db->insert('batches', ['code' => $code, 'user_id' => $userId ?? Auth::id(), 'status' => 'open', 'created_by' => Auth::id(), 'created_at' => now()]);
            $totes = Totes::assign($freeRows, $tc);
            foreach ($totes as $f => $tote) {
                // Νέο picking: η προηγούμενη απόφαση για έλλειψη (π.χ. αναμονή) δεν ισχύει πια — μένει στο ιστορικό
                $db->run("UPDATE orders SET status = 'batched', batch_id = ?, tote = ?, short_decision = NULL, short_at = NULL, short_by = NULL, msg_at = NULL WHERE tenant_id = {T} AND findoc = ? AND status = 'open'", [$id, $tote, $f]);
            }
            return ['id' => $id, 'code' => $code, 'taken' => array_values(array_diff($findocs, array_map('intval', $free)))];
        });
    }

    /** Αυτόματη επιλογή: οι επόμενες N εξυπηρετήσιμες κατά FIFO, προαιρετικά ανά μεταφορέα. */
    public function next(int $n, ?string $courier = null, bool $onlyFull = true): array
    {
        $w = ["status = 'open'"];
        $p = [];
        if ($onlyFull) {
            $w[] = "availability = 'full'";
        }
        if ($courier) {
            $w[] = 'courier_code = ?';
            $p[] = $courier;
        }
        $p[] = max(1, $n);
        return array_map('intval', App::db()->column('SELECT findoc FROM orders WHERE tenant_id = {T} AND ' . implode(' AND ', $w) . ' ORDER BY COALESCE(fifo_rank, 999999), findoc LIMIT ?', $p));
    }

    /** Αποδέσμευση όσων δεν εκτελέστηκαν και κλείσιμο batch. */
    public function release(int $batchId): int
    {
        $n = App::db()->tx(function (Db $db) use ($batchId) {
            $db->run("UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0 WHERE tenant_id = {T} AND findoc IN (SELECT findoc FROM orders WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched' AND packed_at IS NULL)", [$batchId]);
            $n = $db->run("UPDATE orders SET status = 'open', batch_id = NULL, tote = NULL, picked_at = NULL WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched' AND packed_at IS NULL", [$batchId])->rowCount();
            // Όσες συσκευάστηκαν (voucher) μένουν στο batch μέχρι τον μετασχηματισμό
            if (!(int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched'", [$batchId])) {
                $this->closeIfDone($db, $batchId, true);
            }
            return $n;
        });
        event('batch.release', (string) $batchId, ['orders' => $n]);
        return $n;
    }

    /** Μία παραγγελία βγαίνει από το batch και επιστρέφει στις εκκρεμείς (π.χ. όλα σε έλλειψη). */
    /** @param array $meta επιπλέον στοιχεία για το Audit Log (π.χ. αιτία, μαζική αποδέσμευση) */
    public function unbatch(int $findoc, array $meta = []): void
    {
        $batchId = App::db()->tx(function (Db $db) use ($findoc) {
            $batch = (int) $db->value("SELECT batch_id FROM orders WHERE tenant_id = {T} AND findoc = ? AND status = 'batched'", [$findoc]);
            if (!$batch) {
                throw new \RuntimeException('Η παραγγελία δεν είναι σε batch.');
            }
            if ($db->value('SELECT packed_at FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc])) {
                throw new \RuntimeException('Η παραγγελία έχει συσκευαστεί (voucher) και περιμένει μετασχηματισμό· δεν επιστρέφει στις εκκρεμείς.');
            }
            $db->run("UPDATE orders SET status = 'open', batch_id = NULL, tote = NULL, picked_at = NULL WHERE tenant_id = {T} AND findoc = ?", [$findoc]);
            $db->run('UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0 WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
            $this->closeIfDone($db, $batch);
            return $batch;
        });
        event('unbatch', (string) $findoc, ['batch_id' => $batchId] + $meta);
    }

    /**
     * Διαγραφή picking: οι παραγγελίες επιστρέφουν στις εκκρεμείς και κρατιέται στιγμιότυπο για επαναφορά.
     * Δεν επιτρέπεται αν κάποια παραγγελία έχει ήδη συσκευαστεί (voucher).
     */
    public function delete(int $batchId): int
    {
        $n = App::db()->tx(function (Db $db) use ($batchId) {
            $b = $db->one('SELECT * FROM batches WHERE tenant_id = {T} AND id = ?', [$batchId]);
            if (!$b || $b['status'] !== 'open') {
                throw new \RuntimeException('Το picking δεν είναι ενεργό.');
            }
            if ((int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched' AND packed_at IS NOT NULL", [$batchId])) {
                throw new \RuntimeException('Υπάρχουν παραγγελίες με voucher σε αυτό το picking· ακυρώστε πρώτα τα vouchers ή ολοκληρώστε την εκτέλεση.');
            }
            $orders = $db->all("SELECT findoc, tote, picked_at FROM orders WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched'", [$batchId]);
            $lines = $orders ? $db->all('SELECT id, findoc, qty_picked, qty_short, qty_checked FROM order_lines WHERE tenant_id = {T} AND findoc IN (' . Db::in(array_column($orders, 'findoc')) . ')', array_column($orders, 'findoc')) : [];
            $db->run("UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0 WHERE tenant_id = {T} AND findoc IN (SELECT findoc FROM orders WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched')", [$batchId]);
            $db->run("UPDATE orders SET status = 'open', batch_id = NULL, tote = NULL, picked_at = NULL WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched'", [$batchId]);
            $db->update('batches', ['status' => 'deleted', 'deleted_at' => now(), 'deleted_by' => Auth::id(), 'closed_at' => now(),
                'snapshot' => json_encode(['orders' => $orders, 'lines' => $lines])], 'id = ?', [$batchId]);
            return count($orders);
        });
        event('batch.delete', (string) $batchId, ['orders' => $n]);
        return $n;
    }

    /**
     * Επαναφορά διαγραμμένου picking με τα τελάρα και ό,τι είχε συλλεχθεί.
     * Επανέρχονται μόνο όσες παραγγελίες είναι ακόμη εκκρεμείς και ελεύθερες.
     * @return array{restored:int, skipped:list<int>}
     */
    public function restore(int $batchId): array
    {
        $res = App::db()->tx(function (Db $db) use ($batchId) {
            $b = $db->one('SELECT * FROM batches WHERE tenant_id = {T} AND id = ?', [$batchId]);
            if (!$b || $b['status'] !== 'deleted') {
                throw new \RuntimeException('Το picking δεν είναι διαγραμμένο.');
            }
            $snap = (array) (json_decode((string) $b['snapshot'], true) ?: []);
            $ok = [];
            $skipped = [];
            foreach ((array) ($snap['orders'] ?? []) as $o) {
                $n = $db->run("UPDATE orders SET status = 'batched', batch_id = ?, tote = ?, picked_at = ? WHERE tenant_id = {T} AND findoc = ? AND status = 'open' AND batch_id IS NULL",
                    [$batchId, $o['tote'], $o['picked_at'], (int) $o['findoc']])->rowCount();
                $n ? $ok[(int) $o['findoc']] = true : $skipped[] = (int) $o['findoc'];
            }
            if (!$ok) {
                throw new \RuntimeException('Καμία παραγγελία δεν μπορεί να επανέλθει (έχουν μπει σε άλλο picking, εκτελέστηκαν ή δεν είναι πια εκκρεμείς).');
            }
            foreach ((array) ($snap['lines'] ?? []) as $l) {
                if (isset($ok[(int) $l['findoc']])) {
                    // Ποτέ πάνω από την τρέχουσα ανοιχτή ποσότητα (μπορεί να άλλαξε στο SoftOne)
                    $open = (float) $db->value('SELECT qty_open FROM order_lines WHERE tenant_id = {T} AND id = ? AND findoc = ?', [(int) $l['id'], (int) $l['findoc']]);
                    $picked = min((float) $l['qty_picked'], $open);
                    $short = min((float) $l['qty_short'], $open - $picked);
                    $db->update('order_lines', ['qty_picked' => $picked, 'qty_short' => $short, 'qty_checked' => min((float) $l['qty_checked'], $picked)],
                        'id = ? AND findoc = ?', [(int) $l['id'], (int) $l['findoc']]);
                }
            }
            $db->update('batches', ['status' => 'open', 'deleted_at' => null, 'deleted_by' => null, 'closed_at' => null, 'snapshot' => null], 'id = ?', [$batchId]);
            return ['restored' => count($ok), 'skipped' => $skipped];
        });
        event('batch.restore', (string) $batchId, $res);
        return $res;
    }

    public function closeIfDone(Db $db, int $batchId, bool $force = false): void
    {
        $left = (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched'", [$batchId]);
        if ($left === 0 || $force) {
            $db->run("UPDATE batches SET status = 'done', closed_at = ? WHERE tenant_id = {T} AND id = ? AND status = 'open'", [now(), $batchId]);
        }
    }
}
