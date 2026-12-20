<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Picking;

final class PickingController
{
    public const GROUPS = \App\Services\PickList::GROUPS;

    public function index(): string
    {
        $mine = can('batches.view_all') ? '' : ' AND (b.user_id = ? OR b.user_id IS NULL)';
        $p = can('batches.view_all') ? [] : [\App\Core\Auth::id()];
        $batches = App::db()->all(
            "SELECT b.*, u.name AS user_name,
                    (SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'batched') AS n_orders,
                    (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'batched') AS qty,
                    (SELECT COALESCE(SUM(l.qty_picked + l.qty_short), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'batched') AS done,
                    (SELECT COALESCE(SUM(l.qty_short), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'batched') AS shorts,
                    (SELECT COUNT(DISTINCT l.mtrl) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = b.id AND o.status = 'batched') AS n_items
               FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id WHERE b.tenant_id = {T} AND b.status = 'open'$mine ORDER BY b.id DESC",
            $p,
        );
        $deleted = can('batches.restore') ? App::db()->all(
            "SELECT b.id, b.code, b.created_at, b.deleted_at, b.snapshot, u.name AS user_name, d.name AS deleted_name
               FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id LEFT JOIN users d ON d.tenant_id = {T} AND d.id = b.deleted_by
              WHERE b.tenant_id = {T} AND b.status = 'deleted' AND b.deleted_at >= ? ORDER BY b.deleted_at DESC",
            [date('Y-m-d H:i:s', strtotime('-30 days'))],
        ) : [];
        foreach ($deleted as &$d) {
            $snap = (array) (json_decode((string) $d['snapshot'], true) ?: []);
            $d['n_orders'] = count((array) ($snap['orders'] ?? []));
            $d['picked'] = array_sum(array_map(static fn($l) => (float) $l['qty_picked'], (array) ($snap['lines'] ?? [])));
            unset($d['snapshot']);
        }
        unset($d);
        // Αναζήτηση και με αριθμό παραγγελίας / πελάτη: κείμενο ανά batch
        if ($batches) {
            $ids = array_map(static fn($b) => (int) $b['id'], $batches);
            $txt = [];
            foreach (App::db()->all("SELECT batch_id, fincode, customer_name FROM orders WHERE tenant_id = {T} AND status = 'batched' AND batch_id IN (" . \App\Core\Db::in($ids) . ')', $ids) as $o) {
                $txt[(int) $o['batch_id']] = ($txt[(int) $o['batch_id']] ?? '') . ' ' . $o['fincode'] . ' ' . $o['customer_name'];
            }
            foreach ($batches as &$b) {
                $b['text'] = $txt[(int) $b['id']] ?? '';
            }
            unset($b);
        }
        $days = \App\Services\UserStats::days(input('days', 1));
        return view('picking/index', ['title' => 'Picking', 'nav' => 'picking', 'batches' => $batches, 'deleted' => $deleted, 'days' => $days,
            'ustats' => can('batches.view_all') ? \App\Services\UserStats::period($days) : []]);
    }

    public function delete(string $id): never
    {
        $this->guard((int) $id);
        try {
            $n = (new \App\Services\Batches())->delete((int) $id);
            flash('success', "Το picking διαγράφηκε· $n παραγγελίες επέστρεψαν στις εκκρεμείς." . (can('batches.restore') ? ' Μπορείτε να το επαναφέρετε από την ενότητα «Διαγραμμένα».' : ''));
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/pick');
    }

    public function restore(string $id): never
    {
        try {
            $r = (new \App\Services\Batches())->restore((int) $id);
            flash('success', "Το picking επανήλθε με {$r['restored']} παραγγελίες." . ($r['skipped'] ? ' ' . count($r['skipped']) . ' δεν επανήλθαν (έχουν πάρει άλλο δρόμο): ' . implode(', ', $r['skipped']) . '.' : ''));
            redirect('/pick/' . (int) $id);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/pick');
        }
    }

    /** Χωρίς «προβολή όλων» ο χρήστης χειρίζεται μόνο τα δικά του picking. */
    private function guard(int $id): void
    {
        $owner = App::db()->value('SELECT user_id FROM batches WHERE tenant_id = {T} AND id = ?', [$id]);
        if (!can('batches.view_all') && $owner !== null && (int) $owner !== \App\Core\Auth::id()) {
            abort(403, 'Το picking ανήκει σε άλλο χρήστη.');
        }
    }

    public function show(string $id): string
    {
        $s = (new Picking())->state((int) $id);
        return view('picking/show', ['title' => 'Picking ' . $s['batch']['code'], 'nav' => 'picking', 's' => $s]);
    }

    public function state(string $id): never
    {
        $p = new Picking();
        $p->heartbeat((int) $id);
        json_out($p->state((int) $id));
    }

    /** Picking με τα στοιχεία της συσκευής (cid / ago) όταν η κίνηση στέλνεται μετά από διακοπή σύνδεσης. */
    private function picking(): Picking
    {
        $cid = input('cid');
        return (new Picking())->client($cid === null ? null : (string) $cid, max(0, (int) input('ago', 0)));
    }

    /** Όταν το batch το μαζεύει άλλος (και δεν επιτρέπονται πολλοί picker), οι ενέργειες απορρίπτονται. */
    private function unlocked(int $id): void
    {
        $p = new Picking();
        if ($lock = $p->lockedBy($id)) {
            json_out(['ok' => false, 'result' => 'locked', 'message' => 'Το picking το μαζεύει ο/η ' . $lock['name'] . '.', 'state' => $p->state($id)]);
        }
    }

    /** Ανάληψη batch που μαζεύει άλλος (π.χ. έφυγε από τη βάρδια). */
    public function take(string $id): never
    {
        $this->guard((int) $id);
        (new Picking())->take((int) $id);
        flash('success', 'Αναλάβατε το picking.');
        redirect('/pick/' . (int) $id);
    }

    public function scan(string $id): never
    {
        $this->unlocked((int) $id);
        $r = $this->picking()->scan((int) $id, (string) input('code', ''), 1.0);
        json_out($r + ['state' => (new Picking())->state((int) $id)]);
    }

    public function shortage(string $id): never
    {
        $this->unlocked((int) $id);
        $found = input('found');
        $r = $this->picking()->shortage((int) $id, (int) input('mtrl', 0), $found === null || $found === '' ? 0.0 : max(0.0, (float) $found), (string) input('reason', 'missing'), (string) input('note', ''));
        json_out(['ok' => $r['issue'] !== null || !empty($r['dup'])] + $r + ['state' => (new Picking())->state((int) $id)]);
    }

    /** «Όλα» χωρίς scanner: όλη η ποσότητα του είδους στα τελάρα του (μία κίνηση, αναιρείται μαζί). */
    public function all(string $id): never
    {
        $this->unlocked((int) $id);
        $r = $this->picking()->shortage((int) $id, (int) input('mtrl', 0), PHP_FLOAT_MAX);
        json_out(['ok' => (bool) $r['put'] || !empty($r['dup'])] + $r + ['state' => (new Picking())->state((int) $id)]);
    }

    public function undo(string $id): never
    {
        $this->unlocked((int) $id);
        $ok = (new Picking())->undo((int) $id);
        json_out(['ok' => $ok, 'message' => $ok ? 'Αναιρέθηκε το τελευταίο scan.' : 'Δεν υπάρχει scan για αναίρεση.', 'state' => (new Picking())->state((int) $id)]);
    }

    public function finish(string $id): never
    {
        (new Picking())->finish((int) $id);
        flash('success', 'Το picking ολοκληρώθηκε. Συνεχίστε με την Εκτέλεση.');
        redirect('/execute/batch/' . (int) $id);
    }

    /** Εκτύπωση picking list (διαδρομή ανά ράφι με ανάλυση ανά τελάρο). */
    public function printList(string $id): string
    {
        $s = (new Picking())->state((int) $id);
        $orders = App::db()->all("SELECT o.tote, o.fincode, o.findoc, o.customer_name, o.phone, o.payment_name, o.cod_amount, o.courier_code, o.courier_name, o.shipment_id, o.carrier, o.priority, o.comments,
                                         (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS pieces
                                    FROM orders o WHERE o.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched' AND o.packed_at IS NULL ORDER BY o.tote", [(int) $id]);
        $PL = \App\Services\PickList::class;
        // Ζωντανή προεπισκόπηση από τις Ρυθμίσεις (?pv=1&pl_…): οι ρυθμίσεις της φόρμας χωρίς αποθήκευση
        $preview = input('pv') === '1' && can('settings.manage');
        $cfg = $preview ? $PL::fromInput($_GET) : $PL::config();
        // Προσωρινή αλλαγή από την ίδια τη σελίδα (?group= / ?sort= / ?tpl= / ?split= / ?pending=) χωρίς αλλαγή ρυθμίσεων
        $group = (string) (input('group') ?: $cfg['group']);
        $cfg['group'] = array_key_exists($group, self::GROUPS) ? $group : $cfg['group'];
        $sort = (string) input('sort', '');
        $cfg['sort'] = array_key_exists($sort, $PL::SORTS) ? $sort : $cfg['sort'];
        $tpl = (string) input('tpl', '');
        $cfg['template'] = array_key_exists($tpl, $PL::TEMPLATES) ? $tpl : $cfg['template'];
        if (in_array(input('split'), ['0', '1'], true)) {
            $cfg['split'] = input('split') === '1';
        }
        $pending = input('pending') === '1';
        // Αριθμός στάσης = σειρά στη διαδρομή του τερματικού (πριν από φίλτρα / ομαδοποίηση)
        $all = array_values($s['stops']);
        foreach ($all as $i => &$st) {
            $st['no'] = $i + 1;
        }
        unset($st);
        $stops = $pending ? $PL::pending($all) : $all;
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $url = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/pick/' . (int) $id;
        return view('picking/print', ['title' => $cfg['title'] . ' ' . $s['batch']['code'], 's' => $s, 'stops' => $stops, 'orders' => $orders, 'group' => $cfg['group'], 'cfg' => $cfg,
            'pending' => $pending, 'preview' => $preview, 'extras' => $PL::extras($stops), 'url' => $url], 'print');
    }
}
