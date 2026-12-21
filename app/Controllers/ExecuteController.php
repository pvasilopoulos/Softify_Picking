<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Batches;
use App\Services\Execute;

final class ExecuteController
{
    public function index(): string
    {
        $db = App::db();
        $days = \App\Services\UserStats::days(input('days', 1));
        $batches = $db->all(
            "SELECT b.*, u.name AS user_name FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id
              WHERE b.tenant_id = {T} AND (b.status = 'open' OR (b.status = 'done' AND b.closed_at >= ?))
              ORDER BY b.status = 'open' DESC, b.id DESC LIMIT 200",
            [date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'))],
        );
        $byId = [];
        foreach ($batches as $i => $b) {
            $byId[(int) $b['id']] = $i;
            $batches[$i] += ['n_total' => 0, 'n_done' => 0, 'n_packed' => 0, 'n_err' => 0, 'n_voucher' => 0, 'qty' => 0.0, 'picked' => 0.0, 'carriers' => [], 'text' => ''];
        }
        if ($byId) {
            $ids = array_keys($byId);
            $orders = $db->all('SELECT * FROM orders WHERE tenant_id = {T} AND batch_id IN (' . \App\Core\Db::in($ids) . ')', $ids);
            $fd = array_map(static fn($o) => (int) $o['findoc'], $orders);
            $qty = $err = [];
            if ($fd) {
                foreach ($db->all('SELECT findoc, SUM(qty_open) q, SUM(qty_picked + qty_short) p FROM order_lines WHERE tenant_id = {T} AND findoc IN (' . \App\Core\Db::in($fd) . ') GROUP BY findoc', $fd) as $r) {
                    $qty[(int) $r['findoc']] = [(float) $r['q'], (float) $r['p']];
                }
                // Τελευταία αποστολή στο SoftOne ανά παραγγελία: αποτυχία ή αβέβαιη = σφάλμα
                foreach ($db->all("SELECT findoc, status FROM outbox WHERE tenant_id = {T} AND kind = 'execute' AND findoc IN (" . \App\Core\Db::in($fd) . ') ORDER BY id', $fd) as $j) {
                    $err[(int) $j['findoc']] = in_array($j['status'], ['failed', 'uncertain'], true);
                }
            }
            foreach ($orders as $o) {
                $b = &$batches[$byId[(int) $o['batch_id']]];
                $f = (int) $o['findoc'];
                $b['n_total']++;
                $ex = $o['status'] === 'executed';
                $b['n_done'] += $ex ? 1 : 0;
                $b['n_packed'] += !$ex && !empty($o['packed_at']) ? 1 : 0;
                $b['n_err'] += !$ex && !empty($err[$f]) ? 1 : 0;
                $b['n_voucher'] += !empty($o['voucher']) ? 1 : 0;
                if (!$ex) {
                    $b['qty'] += $qty[$f][0] ?? 0;
                    $b['picked'] += $qty[$f][1] ?? 0;
                }
                $c = \App\Carriers\Carriers::forOrder($o) ?? '';
                $b['carriers'][$c] = ($b['carriers'][$c] ?? 0) + 1;
                $b['text'] .= ' ' . $o['fincode'] . ' ' . ($o['customer_name'] ?? '');
                unset($b);
            }
        }
        foreach ($batches as &$b) {
            arsort($b['carriers']);
            $b['state'] = match (true) {
                $b['status'] !== 'open' || ($b['n_total'] > 0 && $b['n_done'] >= $b['n_total']) => 'done',
                $b['n_err'] > 0 => 'error',
                $b['qty'] > 0 && $b['picked'] < $b['qty'] => 'picking',
                default => 'ready',
            };
        }
        unset($b);
        $today = date('Y-m-d 00:00:00');
        $stats = [
            'executed' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [$today]),
            'vouchers' => (int) $db->value("SELECT COUNT(*) FROM vouchers WHERE tenant_id = {T} AND status = 'active' AND created_at >= ?", [$today]),
        ];
        $day = [
            'carriers' => $db->all("SELECT carrier, COUNT(*) AS n, SUM(CASE WHEN test = 1 THEN 1 ELSE 0 END) AS test, COALESCE(SUM(cod), 0) AS cod FROM vouchers WHERE tenant_id = {T} AND status = 'active' AND created_at >= ? GROUP BY carrier ORDER BY n DESC", [$today]),
            'packed_nov' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched' AND packed_at IS NOT NULL AND (voucher IS NULL OR voucher = '')"),
            'outbox' => array_column($db->all("SELECT status, COUNT(*) AS n FROM outbox WHERE tenant_id = {T} AND status IN ('pending', 'failed', 'uncertain') GROUP BY status"), 'n', 'status'),
            'pieces' => (float) $db->value("SELECT COALESCE(SUM(l.qty_picked), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status = 'executed' AND o.executed_at >= ?", [$today]),
            'first' => $db->value("SELECT MIN(executed_at) FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [$today]),
        ];
        $cfg = \App\Carriers\Carriers::config();
        return view('execute/index', ['day' => $day, 'title' => 'Εκτέλεση', 'nav' => 'execute', 'batches' => $batches, 'days' => $days, 'stats' => $stats, 'ustats' => can('batches.view_all') ? \App\Services\UserStats::period($days) : [],
            'acsLive' => ($cfg['ACS']['mode'] ?? '') === 'live', 'genikiLive' => ($cfg['GENIKI']['mode'] ?? '') === 'live', 'pickupLists' => CarriersController::todayPickupLists()]);
    }

    public function batch(string $id): string
    {
        $db = App::db();
        if (Execute::reserveMode() === 'strict') {
            (new \App\Services\Fifo())->run();   // τρέχουσα δέσμευση για την οθόνη
        }
        $b = $db->one('SELECT b.*, u.name AS user_name FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id WHERE b.tenant_id = {T} AND b.id = ?', [(int) $id]) ?? abort(404);
        $orders = $db->all('SELECT * FROM orders WHERE tenant_id = {T} AND batch_id = ? ORDER BY tote, findoc', [$b['id']]);
        $lines = [];
        foreach ($db->all('SELECT l.* FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = ? ORDER BY l.bin, l.item_code', [$b['id']]) as $l) {
            $lines[$l['findoc']][] = $l;
        }
        foreach ($lines as &$ls) {
            usort($ls, static fn($a, $b) => \App\Services\PickList::binCmp($a['bin'], $b['bin']) ?: strnatcasecmp((string) $a['item_code'], (string) $b['item_code']));
        }
        unset($ls);
        $jobs = [];
        foreach ($db->all("SELECT findoc, status, last_error FROM outbox WHERE tenant_id = {T} AND kind = 'execute' AND findoc IN (SELECT findoc FROM orders WHERE tenant_id = {T} AND batch_id = ?) ORDER BY id", [$b['id']]) as $j) {
            $jobs[$j['findoc']] = $j;
        }
        // Ιστορικό ανά παραγγελία (voucher, εκτέλεση, σφάλματα, αλλαγές μεταφορέα)
        $history = [];
        $refs = array_map(static fn($o) => (string) $o['findoc'], $orders);
        if ($refs) {
            foreach ($db->all('SELECT e.at, e.type, e.ref, e.data, u.name AS user FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
                                WHERE e.tenant_id = {T} AND e.ref IN (' . \App\Core\Db::in($refs) . ') ORDER BY e.id DESC', $refs) as $e) {
                if (count($history[$e['ref']] ?? []) < 12) {
                    $history[$e['ref']][] = ['at' => $e['at'], 'type' => $e['type'], 'user' => $e['user'], 'data' => json_decode((string) $e['data'], true) ?: []];
                }
            }
        }
        $vouchers = [];
        foreach ($db->all("SELECT v.* FROM vouchers v JOIN orders o ON o.tenant_id = {T} AND o.findoc = v.findoc
                               WHERE v.tenant_id = {T} AND v.status = 'active' AND o.batch_id = ? AND v.created_at >= COALESCE(o.reopened_at, '1900-01-01') ORDER BY v.id", [$b['id']]) as $v) {
            $vouchers[$v['findoc']] = $v;
        }
        return view('execute/batch', ['title' => 'Batch ' . $b['code'], 'nav' => 'execute', 'b' => $b, 'orders' => $orders, 'lines' => $lines, 'jobs' => $jobs,
            'history' => $history, 'vouchers' => $vouchers]);
    }

    public function run(string $findoc): never
    {
        try {
            json_out((new Execute())->run((int) $findoc, [
                'parcels' => (int) input('parcels', 1), 'weight' => input('weight') !== null && input('weight') !== '' ? (float) str_replace(',', '.', (string) input('weight')) : null,
                'voucher' => input('voucher'),
            ]));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /** Έκδοση voucher χωρίς εκτέλεση. */
    public function voucher(string $findoc): never
    {
        try {
            $v = (new \App\Services\Vouchers())->issue((int) $findoc, (int) input('parcels', 1),
                input('weight') !== null && input('weight') !== '' ? (float) str_replace(',', '.', (string) input('weight')) : null, input('voucher'));
            if (!$v) {
                throw new \RuntimeException('Η παραγγελία δεν χρειάζεται voucher (χωρίς μεταφορέα ή παραλαβή από κατάστημα).');
            }
            $print = in_array((string) App::config('app.print_after', 'label'), ['label', 'both'], true) ? ['/print/label/' . (int) $findoc] : [];
            json_out(['ok' => true, 'voucher' => $v, 'print' => $print]);
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function carrier(string $findoc): never
    {
        try {
            $c = (new Execute())->setCarrier((int) $findoc, (string) input('carrier', ''));
            $cfg = \App\Carriers\Carriers::config();
            json_out(['ok' => true, 'carrier' => $c, 'carrierName' => $c ? \App\Carriers\Carriers::name($c) : null, 'carrierMode' => $c ? $cfg[$c]['mode'] : null]);
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /** Αποστολή στο SoftOne τώρα (ανεξάρτητα από τη ρύθμιση μετασχηματισμού). */
    public function softone(string $findoc): never
    {
        try {
            json_out((new Execute())->sendNow((int) $findoc));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /** Μετασχηματισμός στο SoftOne μιας συσκευασμένης παραγγελίας (τέλος batch). */
    public function convert(string $findoc): never
    {
        try {
            json_out((new Execute())->convert((int) $findoc));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function check(string $findoc): never
    {
        try {
            json_out((new Execute())->check((int) $findoc, (string) input('code', '')));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function unbatch(string $findoc): never
    {
        try {
            (new Batches())->unbatch((int) $findoc);
            json_out(['ok' => true]);
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function cancelVoucher(string $findoc): never
    {
        try {
            (new \App\Services\Vouchers())->cancel((int) $findoc);
            json_out(['ok' => true]);
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /** Παλμός της οθόνης εκτέλεσης: τι βλέπω τώρα → ποιοι άλλοι είναι στο batch και πρόοδος ελέγχου. */
    public function pulse(string $id): never
    {
        $f = (int) input('findoc', 0);
        json_out(['ok' => true] + \App\Services\ExecPresence::pulse((int) $id, $f > 0 ? $f : null));
    }

    public function leave(string $id): never
    {
        \App\Services\ExecPresence::leave();
        json_out(['ok' => true]);
    }

    public function release(string $id): never
    {
        $n = (new Batches())->release((int) $id);
        flash('success', $n ? "$n παραγγελίες επέστρεψαν στις εκκρεμείς." : 'Το batch έκλεισε.');
        redirect('/orders');
    }
}
