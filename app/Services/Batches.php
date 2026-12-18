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
        $max = (int) (App::config('app.batch_max', 30));
        if (count($findocs) > $max) {
            throw new \RuntimeException("Το batch μπορεί να έχει μέχρι $max παραγγελίες.");
        }
        return App::db()->tx(function (Db $db) use ($findocs, $userId) {
            // Μέσα στη συναλλαγή: μόνο όσες είναι ακόμη ελεύθερες
            $free = $db->column("SELECT findoc FROM orders WHERE status = 'open' AND findoc IN (" . Db::in($findocs) . ') ORDER BY findoc', $findocs);
            if (!$free) {
                throw new \RuntimeException('Οι παραγγελίες έχουν ήδη μπει σε άλλο batch ή δεν είναι πια εκκρεμείς.');
            }
            $day = date('ymd');
            $n = 1 + (int) $db->value('SELECT COUNT(*) FROM batches WHERE code LIKE ?', ["PK-$day-%"]);
            $code = sprintf('PK-%s-%03d', $day, $n);
            $id = $db->insert('batches', ['code' => $code, 'user_id' => $userId ?? Auth::id(), 'status' => 'open', 'created_by' => Auth::id(), 'created_at' => now()]);
            foreach (array_values($free) as $i => $f) {
                $db->run("UPDATE orders SET status = 'batched', batch_id = ?, tote = ? WHERE findoc = ? AND status = 'open'", [$id, $i + 1, $f]);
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
        return array_map('intval', App::db()->column('SELECT findoc FROM orders WHERE ' . implode(' AND ', $w) . ' ORDER BY COALESCE(fifo_rank, 999999), findoc LIMIT ?', $p));
    }

    /** Αποδέσμευση όσων δεν εκτελέστηκαν και κλείσιμο batch. */
    public function release(int $batchId): int
    {
        return App::db()->tx(function (Db $db) use ($batchId) {
            $db->run("UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0 WHERE findoc IN (SELECT findoc FROM orders WHERE batch_id = ? AND status = 'batched' AND packed_at IS NULL)", [$batchId]);
            $n = $db->run("UPDATE orders SET status = 'open', batch_id = NULL, tote = NULL, picked_at = NULL WHERE batch_id = ? AND status = 'batched' AND packed_at IS NULL", [$batchId])->rowCount();
            // Όσες συσκευάστηκαν (voucher) μένουν στο batch μέχρι τον μετασχηματισμό
            if (!(int) $db->value("SELECT COUNT(*) FROM orders WHERE batch_id = ? AND status = 'batched'", [$batchId])) {
                $this->closeIfDone($db, $batchId, true);
            }
            return $n;
        });
    }

    /** Μία παραγγελία βγαίνει από το batch και επιστρέφει στις εκκρεμείς (π.χ. όλα σε έλλειψη). */
    public function unbatch(int $findoc): void
    {
        App::db()->tx(function (Db $db) use ($findoc) {
            $batch = (int) $db->value("SELECT batch_id FROM orders WHERE findoc = ? AND status = 'batched'", [$findoc]);
            if (!$batch) {
                throw new \RuntimeException('Η παραγγελία δεν είναι σε batch.');
            }
            if ($db->value('SELECT packed_at FROM orders WHERE findoc = ?', [$findoc])) {
                throw new \RuntimeException('Η παραγγελία έχει συσκευαστεί (voucher) και περιμένει μετασχηματισμό· δεν επιστρέφει στις εκκρεμείς.');
            }
            $db->run("UPDATE orders SET status = 'open', batch_id = NULL, tote = NULL, picked_at = NULL WHERE findoc = ?", [$findoc]);
            $db->run('UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0 WHERE findoc = ?', [$findoc]);
            $this->closeIfDone($db, $batch);
        });
        event('unbatch', (string) $findoc);
    }

    public function closeIfDone(Db $db, int $batchId, bool $force = false): void
    {
        $left = (int) $db->value("SELECT COUNT(*) FROM orders WHERE batch_id = ? AND status = 'batched'", [$batchId]);
        if ($left === 0 || $force) {
            $db->run("UPDATE batches SET status = 'done', closed_at = ? WHERE id = ? AND status = 'open'", [now(), $batchId]);
        }
    }
}
