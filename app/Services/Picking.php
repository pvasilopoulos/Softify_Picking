<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;

/**
 * Picking batch με scan: διαδρομή ανά θέση ραφιού, κάθε τεμάχιο πηγαίνει στο τελάρο της παραγγελίας του.
 * Η σειρά γέμισης για το ίδιο είδος ακολουθεί το τελάρο (μικρότερο πρώτα).
 */
final class Picking
{
    /** Κατάσταση batch: στάσεις (ένα είδος ανά στάση) και πρόοδος. */
    public function state(int $batchId): array
    {
        $db = App::db();
        $b = $db->one('SELECT b.*, u.name AS user_name FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id WHERE b.tenant_id = {T} AND b.id = ?', [$batchId]) ?? abort(404);
        $lines = $db->all(
            "SELECT l.*, o.tote, o.fincode FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
              WHERE l.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched' AND o.packed_at IS NULL ORDER BY COALESCE(l.bin, 'ZZZ'), l.item_code, o.tote",
            [$batchId],
        );
        $stops = [];
        $tot = ['qty' => 0.0, 'picked' => 0.0, 'short' => 0.0];
        foreach ($lines as $l) {
            $k = (string) $l['mtrl'];
            $stops[$k] ??= ['mtrl' => (int) $l['mtrl'], 'bin' => $l['bin'], 'code' => $l['item_code'], 'model' => (string) ($l['model_code'] ?? ''), 'barcode' => $l['barcode'], 'name' => $l['item_name'],
                'color' => $l['color'], 'size' => $l['size'], 'size_sort' => (int) $l['size_sort'], 'model' => $l['model_code'] ?: $l['item_code'], 'category' => $l['category'], 'image' => ItemImages::url($l), 'qty' => 0.0, 'picked' => 0.0, 'short' => 0.0, 'targets' => []];
            $s = &$stops[$k];
            $s['qty'] += (float) $l['qty_open'];
            $s['picked'] += (float) $l['qty_picked'];
            $s['short'] += (float) $l['qty_short'];
            $s['targets'][] = ['line' => (int) $l['id'], 'tote' => (int) $l['tote'], 'fincode' => $l['fincode'], 'qty' => (float) $l['qty_open'], 'picked' => (float) $l['qty_picked'], 'short' => (float) $l['qty_short']];
            unset($s);
            $tot['qty'] += (float) $l['qty_open'];
            $tot['picked'] += (float) $l['qty_picked'];
            $tot['short'] += (float) $l['qty_short'];
        }
        foreach ($stops as &$s) {
            $s['done'] = $s['picked'] + $s['short'] >= $s['qty'];
        }
        unset($s);
        // Παραγγελίες του batch που έκλεισαν στο SoftOne: εκτός διαδρομής, με όσα είχαν ήδη μαζευτεί
        $gone = array_map(static fn($g) => ['fincode' => $g['fincode'], 'tote' => (int) $g['tote'], 'picked' => (float) $g['picked']], $db->all(
            "SELECT o.fincode, o.tote, COALESCE(SUM(l.qty_picked), 0) AS picked FROM orders o LEFT JOIN order_lines l ON l.tenant_id = {T} AND l.findoc = o.findoc
              WHERE o.tenant_id = {T} AND o.batch_id = ? AND o.status = 'closed' GROUP BY o.findoc, o.fincode, o.tote ORDER BY o.tote",
            [$batchId],
        ));
        return ['batch' => $b, 'stops' => array_values($stops), 'total' => $tot, 'complete' => $tot['qty'] > 0 && $tot['picked'] + $tot['short'] >= $tot['qty'], 'gone' => $gone];
    }

    /** Scan barcode/κωδικού → +1 στο πρώτο τελάρο που το χρειάζεται. */
    public function scan(int $batchId, string $code, float $qty = 1.0): array
    {
        $code = trim($code);
        return App::db()->tx(function (Db $db) use ($batchId, $code, $qty) {
            $this->touch($db, $batchId);
            $line = $db->one(
                "SELECT l.id, l.qty_open, l.qty_picked, l.qty_short, l.item_name, l.color, l.size, o.tote, o.fincode
                   FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                  WHERE l.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched' AND o.packed_at IS NULL AND (l.barcode = ? OR l.item_code = ?)
                    AND l.qty_picked + l.qty_short < l.qty_open
                  ORDER BY o.tote LIMIT 1",
                [$batchId, $code, $code],
            );
            if (!$line) {
                $inBatch = $db->value("SELECT 1 FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = ? AND (l.barcode = ? OR l.item_code = ?)", [$batchId, $code, $code]);
                $this->log($db, $batchId, null, $code, $inBatch ? 'extra' : 'unknown', 0);
                return ['ok' => false, 'result' => $inBatch ? 'extra' : 'unknown',
                    'message' => $inBatch ? 'Αυτό το είδος έχει ήδη μαζευτεί σε όλη την ποσότητα.' : 'Το είδος δεν ανήκει σε αυτό το batch.'];
            }
            $add = min($qty, (float) $line['qty_open'] - (float) $line['qty_picked'] - (float) $line['qty_short']);
            $db->run('UPDATE order_lines SET qty_picked = qty_picked + ? WHERE tenant_id = {T} AND id = ?', [$add, $line['id']]);
            $this->log($db, $batchId, (int) $line['id'], $code, 'ok', $add);
            return ['ok' => true, 'result' => 'ok', 'tote' => (int) $line['tote'], 'fincode' => $line['fincode'],
                'message' => 'Βάλε στο τελάρο ' . $line['tote'], 'item' => trim($line['item_name'] . ' · ' . $line['color'] . ' · ' . $line['size'], ' ·')];
        });
    }

    /** Δήλωση έλλειψης για ό,τι λείπει από ένα είδος. */
    public function shortage(int $batchId, int $mtrl): int
    {
        return App::db()->tx(function (Db $db) use ($batchId, $mtrl) {
            $rows = $db->all("SELECT l.id, l.qty_open, l.qty_picked, l.qty_short FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                               WHERE l.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched' AND o.packed_at IS NULL AND l.mtrl = ?", [$batchId, $mtrl]);
            $n = 0;
            foreach ($rows as $r) {
                $miss = (float) $r['qty_open'] - (float) $r['qty_picked'] - (float) $r['qty_short'];
                if ($miss > 0) {
                    $db->run('UPDATE order_lines SET qty_short = qty_short + ? WHERE tenant_id = {T} AND id = ?', [$miss, $r['id']]);
                    $this->log($db, $batchId, (int) $r['id'], null, 'short', $miss);
                    $n++;
                }
            }
            return $n;
        });
    }

    /** Αναίρεση του τελευταίου scan του χρήστη σε αυτό το batch. */
    public function undo(int $batchId): bool
    {
        return App::db()->tx(function (Db $db) use ($batchId) {
            $e = $db->one("SELECT * FROM pick_events WHERE tenant_id = {T} AND batch_id = ? AND (user_id = ? OR (user_id IS NULL AND ? IS NULL)) AND result IN ('ok','short') ORDER BY id DESC LIMIT 1", [$batchId, Auth::id(), Auth::id()]);
            if (!$e || !$e['line_id']) {
                return false;
            }
            $col = $e['result'] === 'ok' ? 'qty_picked' : 'qty_short';
            $db->run("UPDATE order_lines SET $col = CASE WHEN $col > ? THEN $col - ? ELSE 0 END WHERE tenant_id = {T} AND id = ?", [(float) $e['qty'], (float) $e['qty'], $e['line_id']]);
            $db->run("UPDATE pick_events SET result = 'undone' WHERE tenant_id = {T} AND id = ?", [$e['id']]);
            return true;
        });
    }

    /** Τέλος picking: οι παραγγελίες σημειώνονται «συλλέχθηκαν» και η Εκτέλεση στέλνει τις συλλεγμένες ποσότητες. */
    public function finish(int $batchId): void
    {
        App::db()->tx(function (Db $db) use ($batchId) {
            $db->run("UPDATE orders SET picked_at = ? WHERE tenant_id = {T} AND batch_id = ? AND status = 'batched' AND packed_at IS NULL AND picked_at IS NULL", [now(), $batchId]);
            $db->run('UPDATE batches SET picked_at = ? WHERE tenant_id = {T} AND id = ?', [now(), $batchId]);
        });
        event('pick_finish', (string) $batchId);
    }

    private function touch(Db $db, int $batchId): void
    {
        $db->run('UPDATE batches SET started_at = COALESCE(started_at, ?) WHERE tenant_id = {T} AND id = ?', [now(), $batchId]);
    }

    private function log(Db $db, int $batchId, ?int $line, ?string $code, string $result, float $qty): void
    {
        $db->insert('pick_events', ['at' => now(), 'batch_id' => $batchId, 'user_id' => Auth::id(), 'line_id' => $line, 'code' => $code, 'result' => $result, 'qty' => $qty]);
    }
}
