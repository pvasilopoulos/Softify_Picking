<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Services\Picking;
use App\Services\StockFix;

/** Ελλείψεις & αποκλίσεις: ό,τι δήλωσαν οι picker ότι λείπει στο ράφι, για έλεγχο και επίλυση από τον υπεύθυνο. */
final class IssuesController
{
    /** Τρόποι επίλυσης → [ετικέτα, εξήγηση] */
    public const OUTCOMES = [
        'corrected' => ['Διορθώθηκε στο SoftOne', 'Έγινε καταμέτρηση και διόρθωση αποθέματος στο ERP'],
        'found'     => ['Βρέθηκε', 'Το είδος ήταν σε άλλη θέση· το απόθεμα είναι σωστό'],
        'dismiss'   => ['Χωρίς ενέργεια', 'Κλείνει χωρίς αλλαγή (π.χ. λάθος δήλωση)'],
    ];

    public function index(): string
    {
        $db = App::db();
        $open = $db->all(
            "SELECT i.*, u.name AS user_name, b.code AS batch_code, s.qty AS stock_now,
                    (SELECT MAX(l.image_url) FROM order_lines l WHERE l.tenant_id = {T} AND l.mtrl = i.mtrl) AS image_url,
                    (SELECT MAX(l.erp_mtrl) FROM order_lines l WHERE l.tenant_id = {T} AND l.mtrl = i.mtrl) AS erp_mtrl,
                    (SELECT COUNT(DISTINCT o.findoc) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                      WHERE l.tenant_id = {T} AND l.mtrl = i.mtrl AND o.status IN ('open','batched') AND l.qty_picked < l.qty_open) AS waiting
               FROM stock_issues i
               LEFT JOIN users u ON u.tenant_id = {T} AND u.id = i.user_id
               LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = i.batch_id
               LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = i.mtrl
              WHERE i.tenant_id = {T} AND i.status = 'open' ORDER BY i.created_at DESC",
        );
        // Ομαδοποίηση ανά είδος: πολλές δηλώσεις για το ίδιο είδος = ένα θέμα προς έλεγχο
        $items = [];
        foreach ($open as $r) {
            $m = (int) $r['mtrl'];
            $items[$m] ??= ['mtrl' => $m, 'code' => $r['item_code'], 'name' => $r['item_name'], 'color' => $r['color'], 'size' => $r['size'], 'bin' => $r['bin'],
                'image_url' => $r['image_url'], 'erp_mtrl' => $r['erp_mtrl'], 'stock' => $r['stock_now'], 'waiting' => (int) $r['waiting'], 'missing' => 0.0, 'reports' => [], 'first' => $r['created_at']];
            $items[$m]['missing'] += (float) $r['expected'] - (float) $r['found'];
            $items[$m]['reports'][] = $r;
            $items[$m]['first'] = min($items[$m]['first'], $r['created_at']);
        }
        $items = array_values($items);
        usort($items, static fn($a, $b) => [$b['waiting'], $a['first']] <=> [$a['waiting'], $b['first']]);
        $done = $db->all(
            "SELECT i.*, u.name AS user_name, r.name AS resolver_name FROM stock_issues i
               LEFT JOIN users u ON u.tenant_id = {T} AND u.id = i.user_id LEFT JOIN users r ON r.tenant_id = {T} AND r.id = i.resolved_by
              WHERE i.tenant_id = {T} AND i.status <> 'open' AND i.resolved_at >= ? ORDER BY i.resolved_at DESC LIMIT 100",
            [date('Y-m-d H:i:s', strtotime('-30 days'))],
        );
        $week = $db->all("SELECT reason, COUNT(*) n, COALESCE(SUM(expected - found), 0) q FROM stock_issues WHERE tenant_id = {T} AND created_at >= ? GROUP BY reason",
            [date('Y-m-d H:i:s', strtotime('-7 days'))]);
        // Καταμετρήσεις: σε εξέλιξη ανά είδος και ιστορικό 30 ημερών
        $counts = $db->all("SELECT c.*, u.name AS user_name, d.name AS decider_name FROM stock_counts c
                LEFT JOIN users u ON u.tenant_id = {T} AND u.id = c.created_by LEFT JOIN users d ON d.tenant_id = {T} AND d.id = c.decided_by
               WHERE c.tenant_id = {T} AND (c.status IN ('pending', 'sending', 'failed', 'uncertain') OR c.created_at >= ?) ORDER BY c.id DESC LIMIT 200",
            [date('Y-m-d H:i:s', strtotime('-30 days'))]);
        $live = [];
        foreach ($counts as $c) {
            if (in_array($c['status'], ['pending', 'sending', 'failed', 'uncertain'], true)) {
                $live[(int) $c['mtrl']] ??= $c;
            }
        }
        return view('stock/issues', ['title' => 'Ελλείψεις & αποκλίσεις', 'nav' => 'issues', 'items' => $items, 'done' => $done, 'week' => $week,
            'hold' => (bool) App::config('app.stock_hold', true), 'counts' => $counts, 'live' => $live, 'fix' => StockFix::config(),
            'board' => \App\Services\Shortage::board()]);
    }

    /** Καταμέτρηση στο ράφι: η διαφορά από το απόθεμα του SoftOne γίνεται διόρθωση (με έγκριση ή αυτόματα). */
    public function count(): never
    {
        $raw = str_replace(',', '.', trim((string) input('counted', '')));
        if ($raw === '' || !is_numeric($raw) || (float) $raw < 0) {
            flash('error', 'Γράψτε πόσα τεμάχια μετρήσατε στο ράφι (0 ή περισσότερα).');
            redirect('/issues');
        }
        try {
            $r = (new StockFix())->count((int) input('mtrl', 0), (float) $raw, (string) input('note', ''));
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/issues');
        }
        $d = ($r['diff'] > 0 ? '+' : '') . StockFix::q($r['diff']);
        match ($r['status']) {
            'nochange' => flash('success', 'Το απόθεμα του SoftOne είναι σωστό· η απόκλιση έκλεισε και το είδος είναι ξανά διαθέσιμο.'),
            'sent' => flash('success', "Διόρθωση $d στάλθηκε στο SoftOne: {$r['doc']}. Η απόκλιση έκλεισε."),
            'pending' => flash('warning', "Η μέτρηση καταχωρήθηκε (διαφορά $d)." . (StockFix::ready($r['diff']) ? ' Η διόρθωση περιμένει έγκριση.' : ' Ορίστε σειρά διόρθωσης στις Ρυθμίσεις → Παραστατικά για να σταλεί.')),
            default => flash('error', 'Η διόρθωση δεν στάλθηκε: ' . $r['error'] . ($r['status'] === 'uncertain' ? ' — ελέγξτε στην οθόνη SoftOne αν δημιουργήθηκε.' : '')),
        };
        redirect('/issues');
    }

    /** Έγκριση και αποστολή διόρθωσης στο SoftOne. */
    public function approve(string $id): never
    {
        try {
            $r = (new StockFix())->send((int) $id);
            $r['status'] === 'sent' ? flash('success', 'Η διόρθωση στάλθηκε στο SoftOne: ' . $r['doc'] . '. Η απόκλιση έκλεισε.')
                : flash('error', 'Η διόρθωση δεν στάλθηκε: ' . $r['error'] . ($r['status'] === 'uncertain' ? ' — ελέγξτε στην οθόνη SoftOne αν δημιουργήθηκε.' : ''));
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/issues');
    }

    public function reject(string $id): never
    {
        try {
            (new StockFix())->reject((int) $id, (string) input('why', ''));
            flash('success', 'Η μέτρηση απορρίφθηκε· η απόκλιση μένει ανοιχτή για νέα μέτρηση.');
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/issues');
    }

    /** Κλείνει όλες τις ανοιχτές δηλώσεις ενός είδους (ή μία συγκεκριμένη). */
    public function resolve(): never
    {
        $out = (string) input('outcome', '');
        if (!isset(self::OUTCOMES[$out])) {
            flash('error', 'Επιλέξτε τρόπο επίλυσης.');
            redirect('/issues');
        }
        $mtrl = (int) input('mtrl', 0);
        $id = (int) input('id', 0);
        $note = mb_substr(trim((string) input('note', '')), 0, 200);
        $text = self::OUTCOMES[$out][0] . ($note !== '' ? ' · ' . $note : '');
        [$where, $p] = $id ? ['id = ?', [$id]] : ['mtrl = ?', [$mtrl]];
        $rows = App::db()->all("SELECT id, item_code, expected, found FROM stock_issues WHERE tenant_id = {T} AND status = 'open' AND $where", $p);
        if (!$rows) {
            flash('warning', 'Δεν υπάρχει ανοιχτή απόκλιση για αυτό το είδος.');
            redirect('/issues');
        }
        $ids = array_map(static fn($r) => (int) $r['id'], $rows);
        App::db()->run("UPDATE stock_issues SET status = ?, resolved_at = ?, resolved_by = ?, resolution = ? WHERE tenant_id = {T} AND id IN (" . Db::in($ids) . ')',
            array_merge([$out === 'dismiss' ? 'dismissed' : 'resolved', now(), Auth::id(), $text], $ids));
        Audit::log('stock.issue_resolve', (string) $rows[0]['item_code'], ['outcome' => $out, 'note' => $note, 'issues' => $ids],
            'Απόκλιση ' . $rows[0]['item_code'] . ': ' . $text, 'info', 'picking');
        flash('success', 'Η απόκλιση για ' . $rows[0]['item_code'] . ' έκλεισε (' . self::OUTCOMES[$out][0] . ').' . (App::config('app.stock_hold', true) ? ' Το είδος είναι ξανά διαθέσιμο για νέες παραγγελίες.' : ''));
        redirect('/issues');
    }

    public static function reasonLabel(string $r): string
    {
        return Picking::REASONS[$r] ?? $r;
    }
}
