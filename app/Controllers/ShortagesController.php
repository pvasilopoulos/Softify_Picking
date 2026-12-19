<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Shortage;
use App\Services\StockFix;

/** Παραγγελία με έλλειψη: απόφαση (μερική / ακύρωση υπολοίπου / αναμονή / αντικατάσταση) και ενημέρωση πελάτη. */
final class ShortagesController
{
    public function show(string $findoc): string
    {
        $db = App::db();
        $o = $db->one('SELECT o.*, b.code AS batch_code FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id WHERE o.tenant_id = {T} AND o.findoc = ?', [(int) $findoc]);
        if (!$o) {
            abort(404, 'Η παραγγελία δεν βρέθηκε.');
        }
        $lines = Shortage::lines((int) $findoc);
        $t = Shortage::totals($lines);
        $history = $db->all('SELECT d.*, u.name AS user_name, m.name AS msg_user FROM short_decisions d
            LEFT JOIN users u ON u.tenant_id = {T} AND u.id = d.user_id LEFT JOIN users m ON m.tenant_id = {T} AND m.id = d.msg_by
            WHERE d.tenant_id = {T} AND d.findoc = ? ORDER BY d.id DESC', [(int) $findoc]);
        $canDecide = $o['status'] === 'batched' && empty($o['packed_at']) && $t['short'] > 0;
        // Εκτός picking (αναμονή / αντικατάσταση / εκτελέστηκε): τα είδη όπως ήταν τη στιγμή της απόφασης
        $asDecided = false;
        if (!$canDecide && $history && $o['status'] !== 'batched') {
            $snap = json_decode((string) $history[0]['snapshot'], true) ?: [];
            if ($snap) {
                $lines = array_map(static fn($s) => ['id' => $s['id'], 'mtrl' => $s['mtrl'], 'item_code' => $s['code'], 'item_name' => $s['name'], 'color' => $s['color'], 'size' => $s['size'],
                    'bin' => null, 'image_url' => null, 'qty_open' => $s['open'], 'qty_picked' => $s['picked'], 'qty_short' => $s['short']], $snap);
                $t = Shortage::totals($lines);
                $asDecided = true;
            }
        }
        $back = (string) input('back', '');
        return view('stock/shortage', [
            'title' => 'Έλλειψη · ' . $o['fincode'], 'nav' => 'issues', 'o' => $o, 'lines' => $lines, 't' => $t,
            'allowed' => $canDecide ? Shortage::allowed($lines) : [], 'canDecide' => $canDecide,
            'alts' => $canDecide ? Shortage::alternatives($lines) : [], 'history' => $history, 'asDecided' => $asDecided,
            'msg' => $history ? Shortage::message((int) $findoc) : null,
            'back' => str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : '/issues#orders',
        ]);
    }

    public function decide(string $findoc): never
    {
        $back = (string) input('back', '');
        $self = '/shortages/' . (int) $findoc . ($back !== '' ? '?back=' . rawurlencode($back) : '');
        try {
            $r = Shortage::decide((int) $findoc, (string) input('decision', ''), (string) input('note', ''), array_map('intval', (array) ($_POST['alts'] ?? [])));
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect($self);
        }
        $label = Shortage::DECISIONS[$r['decision']][0];
        flash('success', $label . ': καταχωρήθηκε.' . ($r['back'] > 0 ? ' Επιστρέψτε ' . StockFix::q($r['back']) . ' τεμ. από το τελάρο στο ράφι.' : '') . ' Ενημερώστε τον πελάτη παρακάτω.');
        redirect($self . '#msg');
    }

    public function sent(string $findoc): never
    {
        try {
            Shortage::markSent((int) $findoc, (string) input('via', 'other'));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        }
        json_out(['ok' => true, 'at' => dt(now())]);
    }
}
