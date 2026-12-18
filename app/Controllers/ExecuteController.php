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
        $batches = App::db()->all(
            "SELECT b.*, u.name AS user_name,
                    (SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND o.batch_id = b.id) AS n_total,
                    (SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'executed') AS n_done
               FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id
              WHERE b.tenant_id = {T} AND (b.status = 'open' OR b.closed_at >= ?) ORDER BY b.status = 'open' DESC, b.id DESC LIMIT 40",
            [date('Y-m-d 00:00:00')],
        );
        return view('execute/index', ['title' => 'Εκτέλεση', 'nav' => 'execute', 'batches' => $batches,
            'acsLive' => (\App\Carriers\Carriers::config()['ACS']['mode'] ?? '') === 'live', 'genikiLive' => (\App\Carriers\Carriers::config()['GENIKI']['mode'] ?? '') === 'live', 'pickupLists' => CarriersController::todayPickupLists()]);
    }

    public function batch(string $id): string
    {
        $db = App::db();
        if (Execute::reserveMode() === 'strict') {
            (new \App\Services\Fifo())->run();   // τρέχουσα δέσμευση για την οθόνη
        }
        $b = $db->one('SELECT b.*, u.name AS user_name FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id WHERE b.tenant_id = {T} AND b.id = ?', [(int) $id]) ?? abort(404);
        $orders = $db->all('SELECT * FROM orders WHERE tenant_id = {T} AND batch_id = ? ORDER BY tote', [$b['id']]);
        $lines = [];
        foreach ($db->all('SELECT l.* FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = ? ORDER BY l.bin, l.item_code', [$b['id']]) as $l) {
            $lines[$l['findoc']][] = $l;
        }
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
        foreach ($db->all("SELECT * FROM vouchers WHERE tenant_id = {T} AND status = 'active' AND findoc IN (SELECT findoc FROM orders WHERE tenant_id = {T} AND batch_id = ?)", [$b['id']]) as $v) {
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

    public function release(string $id): never
    {
        $n = (new Batches())->release((int) $id);
        flash('success', $n ? "$n παραγγελίες επέστρεψαν στις εκκρεμείς." : 'Το batch έκλεισε.');
        redirect('/orders');
    }
}
