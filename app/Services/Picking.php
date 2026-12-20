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
        // Διαδρομή: θέσεις με φυσική σειρά (A-2 πριν από A-10), χωρίς θέση στο τέλος
        uasort($stops, static fn($a, $b) => PickList::binCmp($a['bin'], $b['bin']) ?: strnatcasecmp((string) $a['code'], (string) $b['code']));
        // Ενημερωτικό απόθεμα άλλων χώρων (Showroom, κατάστημα…): μόνο όσοι έχουν απόθεμα
        $ST = Stores::byMtrl(array_column($stops, 'mtrl'));
        foreach ($stops as &$s) {
            $s['done'] = $s['picked'] + $s['short'] >= $s['qty'];
            $s['stores'] = [];
            foreach ($ST[$s['mtrl']] ?? [] as $code => $q) {
                if ((float) $q > 0) {
                    $s['stores'][] = ['name' => Stores::label((string) $code), 'qty' => (float) $q];
                }
            }
        }
        unset($s);
        // Παραγγελίες του batch που έκλεισαν στο SoftOne: εκτός διαδρομής, με όσα είχαν ήδη μαζευτεί
        $gone = array_map(static fn($g) => ['fincode' => $g['fincode'], 'tote' => (int) $g['tote'], 'picked' => (float) $g['picked']], $db->all(
            "SELECT o.fincode, o.tote, COALESCE(SUM(l.qty_picked), 0) AS picked FROM orders o LEFT JOIN order_lines l ON l.tenant_id = {T} AND l.findoc = o.findoc
              WHERE o.tenant_id = {T} AND o.batch_id = ? AND o.status = 'closed' GROUP BY o.findoc, o.fincode, o.tote ORDER BY o.tote",
            [$batchId],
        ));
        $pickers = $db->all('SELECT DISTINCT u.id, u.name FROM pick_events e JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id WHERE e.tenant_id = {T} AND e.batch_id = ? AND e.at >= ?',
            [$batchId, date('Y-m-d H:i:s', time() - 300)]);
        return ['batch' => $b, 'stops' => array_values($stops), 'total' => $tot, 'complete' => $tot['qty'] > 0 && $tot['picked'] + $tot['short'] >= $tot['qty'], 'gone' => $gone,
            'totes' => Totes::modeOf((int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND batch_id = ?", [$batchId]),
                (int) $db->value("SELECT COUNT(DISTINCT tote) FROM orders WHERE tenant_id = {T} AND batch_id = ?", [$batchId])),
            'multi' => self::multi(), 'lock' => $this->lockInfo($b), 'pickers' => array_map(static fn($p) => ['id' => (int) $p['id'], 'name' => $p['name']], $pickers),
            'sig' => md5(json_encode([$tot, count($gone)]))];
    }

    /** Κίνηση από τερματικό που ήταν χωρίς σύνδεση: μοναδικό id της συσκευής και πριν από πόσα δευτερόλεπτα έγινε. */
    private ?string $cid = null;
    private ?string $at = null;

    public function client(?string $cid, int $ago = 0): self
    {
        $cid = $cid !== null ? preg_replace('/[^A-Za-z0-9_-]/', '', $cid) : null;
        $this->cid = $cid !== null && $cid !== '' ? substr($cid, 0, 40) : null;
        // Έως 24 ώρες πίσω (μετρά ο χρόνος του server, όχι το ρολόι της συσκευής)
        $this->at = $ago > 0 ? date('Y-m-d H:i:s', time() - min($ago, 86400)) : null;
        return $this;
    }

    /** Έχει ήδη καταχωριστεί αυτή η κίνηση της συσκευής; (επανάληψη μετά από διακοπή σύνδεσης) */
    private function seen(Db $db): bool
    {
        return $this->cid !== null && (bool) $db->value('SELECT 1 FROM pick_events WHERE tenant_id = {T} AND cid = ?', [$this->cid]);
    }

    /** Scan barcode/κωδικού → +1 στο πρώτο τελάρο που το χρειάζεται. */
    public function scan(int $batchId, string $code, float $qty = 1.0): array
    {
        $code = trim($code);
        return App::db()->tx(function (Db $db) use ($batchId, $code, $qty) {
            if ($this->seen($db)) {
                return ['ok' => true, 'result' => 'dup', 'message' => 'Η σάρωση είχε ήδη καταχωριστεί.'];
            }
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

    public const REASONS = ['missing' => 'Δεν υπάρχει στη θέση', 'damaged' => 'Χαλασμένο / ελαττωματικό', 'wrong' => 'Άλλο είδος στη θέση', 'other' => 'Άλλος λόγος'];

    /**
     * «Λείπει» στο ράφι: βρέθηκαν $found από όσα χρειάζονται ακόμη για το είδος.
     * Όσα βρέθηκαν μπαίνουν πρώτα στις παραγγελίες που ολοκληρώνονται με αυτά (λιγότερα υπόλοιπα), μετά στις παλαιότερες·
     * τα υπόλοιπα γίνονται έλλειψη και ανοίγει απόκλιση αποθέματος για έλεγχο από τον υπεύθυνο.
     * @return array{put:list<array{tote:int,fincode:string,qty:float}>, short:float, issue:?int}
     */
    public function shortage(int $batchId, int $mtrl, ?float $found = null, string $reason = 'missing', string $note = ''): array
    {
        $reason = array_key_exists($reason, self::REASONS) ? $reason : 'other';
        return App::db()->tx(function (Db $db) use ($batchId, $mtrl, $found, $reason, $note) {
            if ($this->seen($db)) {
                return ['put' => [], 'short' => 0.0, 'issue' => null, 'dup' => true];
            }
            $this->touch($db, $batchId);
            $rows = $db->all(
                "SELECT l.*, o.tote, o.fincode, o.trndate,
                        (SELECT COALESCE(SUM(x.qty_open - x.qty_picked - x.qty_short), 0) FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = l.findoc AND x.id <> l.id) AS rest
                   FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                  WHERE l.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched' AND o.packed_at IS NULL AND l.mtrl = ? AND l.qty_picked + l.qty_short < l.qty_open",
                [$batchId, $mtrl],
            );
            if (!$rows) {
                return ['put' => [], 'short' => 0.0, 'issue' => null];
            }
            $need = array_sum(array_map(static fn($r) => (float) $r['qty_open'] - (float) $r['qty_picked'] - (float) $r['qty_short'], $rows));
            $avail = max(0.0, min($need, $found ?? 0.0));
            // Προτεραιότητα: όσες ολοκληρώνονται με αυτό το είδος (όσο το δυνατόν περισσότερες: μικρότερη ανάγκη πρώτα), μετά οι παλαιότερες, μετά το τελάρο
            $key = static function (array $r): array {
                $done = (float) $r['rest'] <= 0;
                return [$done ? 0 : 1, $done ? (float) $r['qty_open'] - (float) $r['qty_picked'] - (float) $r['qty_short'] : 0, (string) $r['trndate'], (int) $r['tote']];
            };
            usort($rows, static fn($a, $b) => $key($a) <=> $key($b));
            $grp = bin2hex(random_bytes(6));
            $put = [];
            $short = 0.0;
            foreach ($rows as $r) {
                $miss = (float) $r['qty_open'] - (float) $r['qty_picked'] - (float) $r['qty_short'];
                $take = min($miss, $avail);
                if ($take > 0) {
                    $db->run('UPDATE order_lines SET qty_picked = qty_picked + ? WHERE tenant_id = {T} AND id = ?', [$take, $r['id']]);
                    $this->log($db, $batchId, (int) $r['id'], $r['barcode'] ?: $r['item_code'], 'ok', $take, $grp);
                    $put[] = ['tote' => (int) $r['tote'], 'fincode' => (string) $r['fincode'], 'qty' => $take];
                    $avail -= $take;
                }
                if ($miss - $take > 0) {
                    $db->run('UPDATE order_lines SET qty_short = qty_short + ? WHERE tenant_id = {T} AND id = ?', [$miss - $take, $r['id']]);
                    $this->log($db, $batchId, (int) $r['id'], null, 'short', $miss - $take, $grp);
                    $short += $miss - $take;
                }
            }
            if ($short <= 0) {
                return ['put' => $put, 'short' => 0.0, 'issue' => null];
            }
            $l = $rows[0];
            $issue = $db->insert('stock_issues', ['mtrl' => $mtrl, 'item_code' => $l['item_code'], 'item_name' => $l['item_name'], 'color' => $l['color'], 'size' => $l['size'],
                'bin' => $l['bin'], 'batch_id' => $batchId, 'user_id' => Auth::id(), 'expected' => $need, 'found' => min($need, $found ?? 0.0),
                'stock_sys' => $db->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$mtrl]), 'reason' => $reason,
                'note' => mb_substr(trim($note), 0, 255) ?: null, 'grp' => $grp, 'status' => 'open', 'created_at' => now()]);
            return ['put' => $put, 'short' => $short, 'issue' => $issue];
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
            $evs = $e['grp'] ? $db->all("SELECT * FROM pick_events WHERE tenant_id = {T} AND batch_id = ? AND grp = ? AND result IN ('ok','short')", [$batchId, $e['grp']]) : [$e];
            foreach ($evs as $ev) {
                if (!$ev['line_id']) {
                    continue;
                }
                $col = $ev['result'] === 'ok' ? 'qty_picked' : 'qty_short';
                $db->run("UPDATE order_lines SET $col = CASE WHEN $col > ? THEN $col - ? ELSE 0 END WHERE tenant_id = {T} AND id = ?", [(float) $ev['qty'], (float) $ev['qty'], $ev['line_id']]);
                $db->run("UPDATE pick_events SET result = 'undone' WHERE tenant_id = {T} AND id = ?", [$ev['id']]);
            }
            if ($e['grp']) {
                $db->run("UPDATE stock_issues SET status = 'cancelled', resolved_at = ?, resolved_by = ?, resolution = 'Αναίρεση από τον picker' WHERE tenant_id = {T} AND grp = ? AND status = 'open'", [now(), Auth::id(), $e['grp']]);
            }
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
        // Παραγγελίες με έλλειψη: αυτόματη μερική αποστολή ή αναμονή, αν το ορίζουν οι ρυθμίσεις
        if (Shortage::policy() !== 'ask') {
            Shortage::applyPolicy($batchId);
        }
    }

    private function touch(Db $db, int $batchId): void
    {
        $db->run('UPDATE batches SET started_at = COALESCE(started_at, ?), picker_id = COALESCE(picker_id, ?), picker_seen = ? WHERE tenant_id = {T} AND id = ?', [now(), Auth::id(), now(), $batchId]);
    }

    /** Ρύθμιση: πολλοί picker ταυτόχρονα στο ίδιο batch (προεπιλογή: όχι). */
    public static function multi(): bool
    {
        return (bool) App::config('app.pick_multi', false);
    }

    /** Πόσα λεπτά χωρίς κίνηση ελευθερώνουν το batch για άλλον picker. */
    public const LOCK_MINUTES = 10;

    /** Ποιος κρατά το batch (μόνο όταν δεν επιτρέπονται πολλοί picker και ο κάτοχος είναι ενεργός). */
    public function lockInfo(array $b): ?array
    {
        if (self::multi() || !$b['picker_id'] || (int) $b['picker_id'] === Auth::id() || !$b['picker_seen'] || strtotime((string) $b['picker_seen']) < time() - self::LOCK_MINUTES * 60) {
            return null;
        }
        $name = App::db()->value('SELECT name FROM users WHERE tenant_id = {T} AND id = ?', [$b['picker_id']]);
        return ['user' => (int) $b['picker_id'], 'name' => (string) ($name ?? '#' . $b['picker_id']), 'seen' => $b['picker_seen']];
    }

    /** Το batch μαζεύεται από άλλον; (null = ελεύθερο ή δικό μου) */
    public function lockedBy(int $batchId): ?array
    {
        $b = App::db()->one('SELECT picker_id, picker_seen FROM batches WHERE tenant_id = {T} AND id = ?', [$batchId]);
        return $b ? $this->lockInfo($b) : null;
    }

    /** Ανάληψη batch: γίνεται picker ο τρέχων χρήστης. */
    public function take(int $batchId): void
    {
        $prev = $this->lockedBy($batchId);
        App::db()->run('UPDATE batches SET picker_id = ?, picker_seen = ? WHERE tenant_id = {T} AND id = ?', [Auth::id(), now(), $batchId]);
        if ($prev) {
            \App\Core\Audit::log('pick.take', (string) $batchId, ['from' => $prev['user']], 'Ανάληψη picking από ' . $prev['name'], 'warn', 'picking');
        }
    }

    /** Σήμα ζωής του picker όσο η οθόνη είναι ανοιχτή. */
    public function heartbeat(int $batchId): void
    {
        App::db()->run('UPDATE batches SET picker_seen = ? WHERE tenant_id = {T} AND id = ? AND picker_id = ?', [now(), $batchId, Auth::id()]);
    }

    private function log(Db $db, int $batchId, ?int $line, ?string $code, string $result, float $qty, ?string $grp = null): void
    {
        $db->insert('pick_events', ['at' => $this->at ?? now(), 'batch_id' => $batchId, 'user_id' => Auth::id(), 'line_id' => $line, 'code' => $code, 'result' => $result, 'qty' => $qty, 'grp' => $grp, 'cid' => $this->cid]);
    }
}
