<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Receiving;

/** Παραλαβή εμπορευμάτων έναντι παραγγελίας σε προμηθευτή. */
final class ReceiveController
{
    public function index(): string
    {
        $po = Receiving::orders(isset($_GET['refresh']));
        $recent = Receiving::recent(25);
        // Παραγγελίες αγοράς που έχουν ήδη ανοιχτή παραλαβή
        $busy = [];
        foreach ($recent as $r) {
            if (in_array($r['status'], ['open', 'failed', 'uncertain', 'sending'], true)) {
                $busy[(int) $r['po_findoc']] = (int) $r['id'];
            }
        }
        return view('receive/index', ['title' => 'Παραλαβή', 'nav' => 'receive', 'po' => $po, 'recent' => $recent, 'busy' => $busy,
            'blocker' => Receiving::blocker()]);
    }

    public function start(): never
    {
        $f = (int) input('po', 0);
        try {
            $id = (new Receiving())->start($f);
        } catch (\Throwable $e) {
            flash('error', $e->getMessage());
            redirect('/receive');
        }
        redirect('/receive/' . $id);
    }

    public function show(string $id): string
    {
        try {
            $s = Receiving::state((int) $id);
        } catch (\RuntimeException) {
            abort(404);
        }
        return view('receive/show', ['title' => 'Παραλαβή ' . $s['receipt']['po_fincode'], 'nav' => 'receive', 'S' => self::js($s), 'rc' => $s['receipt'],
            'blocker' => Receiving::blocker(), 'cfg' => Receiving::config()]);
    }

    /** Κατάσταση για τη σελίδα (JSON). */
    private static function js(array $s): array
    {
        $vr = static fn($l) => \App\Services\ItemFields::variant('stock', $l);
        $lines = [];
        foreach ($s['lines'] as $l) {
            $lines[] = ['id' => (int) $l['id'], 'code' => (string) $l['item_code'], 'barcode' => (string) $l['barcode'], 'name' => (string) ($l['item_name'] ?: $l['item_code']),
                'v' => $vr($l), 'bin' => (string) $l['bin'], 'img' => $l['image_url'] ? \App\Services\ItemImages::url($l) : null,
                'open' => (float) $l['qty_open'], 'recv' => (float) $l['qty_recv'], 'extra' => (bool) (int) $l['extra'],
                'wait' => (float) $l['wait']['short'], 'orders' => (int) $l['wait']['orders']];
        }
        $rc = $s['receipt'];
        return ['id' => (int) $rc['id'], 'status' => (string) $rc['status'], 'lines' => $lines, 'tot' => $s['tot'],
            'edit' => in_array($rc['status'], ['open', 'failed'], true)];
    }

    public function scan(string $id): never
    {
        try {
            $r = (new Receiving())->scan((int) $id, (string) input('code', ''), max(-1000.0, min(1000.0, (float) input('n', 1)) ?: 1.0));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'msg' => $e->getMessage()]);
        }
        json_out($r + ['state' => self::js(Receiving::state((int) $id))]);
    }

    public function set(string $id): never
    {
        try {
            (new Receiving())->set((int) $id, (int) input('line', 0), (float) str_replace(',', '.', (string) input('qty', '0')));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'msg' => $e->getMessage(), 'state' => self::js(Receiving::state((int) $id))]);
        }
        json_out(['ok' => true, 'state' => self::js(Receiving::state((int) $id))]);
    }

    public function send(string $id): never
    {
        try {
            $r = (new Receiving())->send((int) $id, (string) input('note', ''));
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/receive/' . (int) $id);
        }
        if ($r['status'] === 'sent') {
            flash('success', 'Η παραλαβή καταχωρίστηκε στο SoftOne: ' . $r['doc'] . ($r['ready'] ? ' · ' . $r['ready'] . ' παραγγελίες πελατών έγιναν έτοιμες για picking.' : '.'));
            redirect('/receive');
        }
        flash('error', ($r['status'] === 'uncertain' ? 'Δεν ήρθε απάντηση από το SoftOne· ελέγξτε αν δημιουργήθηκε το παραστατικό (οθόνη SoftOne) πριν ξαναστείλετε. ' : 'Αποτυχία: ') . $r['error']);
        redirect('/receive/' . (int) $id);
    }

    public function cancel(string $id): never
    {
        try {
            (new Receiving())->cancel((int) $id);
            flash('success', 'Η παραλαβή ακυρώθηκε· δεν στάλθηκε τίποτα στο SoftOne.');
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/receive');
    }

    /** Ανοιχτές παραλαβές (για την ένδειξη στο μενού). */
    public static function openCount(): int
    {
        return (int) App::db()->value("SELECT COUNT(*) FROM receipts WHERE tenant_id = {T} AND status IN ('open', 'failed', 'uncertain')");
    }
}
