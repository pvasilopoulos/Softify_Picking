<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Settings;
use App\Services\CycleCount;
use App\Services\StockFix;

/** Απογραφή κατά τμήματα: λίστα της ημέρας, καταμέτρηση με scanner, ιστορικό και ακρίβεια. */
final class CountsController
{
    public function index(): string
    {
        $tab = input('tab') === 'history' && can('counts.manage') ? 'history' : 'today';
        $auto = $tab === 'today' ? CycleCount::daily() : 0;
        $days = in_array((int) input('days', 30), [7, 30, 90], true) ? (int) input('days', 30) : 30;
        $from = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $to = date('Y-m-d 23:59:59');
        return view('counts/index', ['title' => 'Απογραφή', 'nav' => 'counts', 'tab' => $tab, 'cfg' => CycleCount::config(), 'auto' => $auto, 'days' => $days,
            'tasks' => $tab === 'today' ? CycleCount::open() : [], 'today' => CycleCount::stats(date('Y-m-d 00:00:00'), $to),
            'stats' => $tab === 'history' ? CycleCount::stats($from, $to) : null, 'rows' => $tab === 'history' ? CycleCount::history($from, $to) : [],
            'fix' => StockFix::config()]);
    }

    /** Μέτρηση ενός είδους (AJAX ή φόρμα). */
    public function submit(string $id): never
    {
        $raw = str_replace(',', '.', trim((string) input('shelf', '')));
        $ajax = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json');
        if ($raw === '' || !is_numeric($raw) || (float) $raw < 0) {
            $ajax ? json_out(['ok' => false, 'message' => 'Γράψτε πόσα τεμάχια βρήκατε στο ράφι (0 ή περισσότερα).']) : null;
            flash('error', 'Γράψτε πόσα τεμάχια βρήκατε στο ράφι (0 ή περισσότερα).');
            redirect('/counts');
        }
        try {
            $r = CycleCount::submit((int) $id, (float) $raw, (string) input('note', ''));
        } catch (\RuntimeException $e) {
            $ajax ? json_out(['ok' => false, 'message' => $e->getMessage()]) : null;
            flash('error', $e->getMessage());
            redirect('/counts');
        }
        $d = ($r['diff'] > 0 ? '+' : '') . StockFix::q($r['diff']);
        $c = $r['count'];
        $msg = match (true) {
            $r['status'] === 'done' => 'Σωστό απόθεμα ✓',
            $c['status'] === 'sent' => "Διαφορά $d · η διόρθωση στάλθηκε στο SoftOne ({$c['doc']})",
            $c['status'] === 'pending' => "Διαφορά $d · η διόρθωση περιμένει έγκριση (Ελλείψεις)",
            default => "Διαφορά $d · η διόρθωση δεν στάλθηκε: " . (string) ($c['error'] ?? ''),
        };
        $ajax ? json_out(['ok' => true, 'status' => $r['status'], 'diff' => $r['diff'], 'message' => $msg]) : null;
        flash($r['status'] === 'done' ? 'success' : 'warning', $msg);
        redirect('/counts');
    }

    public function skip(string $id): never
    {
        CycleCount::skip((int) $id, (string) input('why', ''));
        str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') ? json_out(['ok' => true]) : null;
        redirect('/counts');
    }

    public function generate(): never
    {
        $n = CycleCount::generate(max(1, min(500, (int) input('n', CycleCount::config()['per_day']))));
        flash($n ? 'success' : 'info', $n ? "Προστέθηκαν $n είδη στη λίστα." : 'Δεν βρέθηκαν είδη που χρειάζονται μέτρηση τώρα.');
        redirect('/counts');
    }

    public function add(): never
    {
        $q = (string) input('q', '');
        $n = CycleCount::addQuery($q);
        flash($n ? 'success' : 'error', $n ? "Προστέθηκαν $n είδη." : 'Δεν βρέθηκε είδος, ζώνη ή θέση «' . $q . '» (ή είναι ήδη στη λίστα).');
        redirect('/counts');
    }

    public function clear(): never
    {
        $n = CycleCount::clear((string) input('zone', '') ?: null);
        flash('success', "Αφαιρέθηκαν $n είδη από τη λίστα.");
        redirect('/counts');
    }

    public function settings(): never
    {
        $before = CycleCount::config();
        $c = CycleCount::fromInput($_POST);
        Settings::set('counts.config', $c);
        \App\Core\Audit::log('counts.settings', 'config', ['from' => $before, 'to' => $c], 'Ρυθμίσεις απογραφής', 'info', 'settings');
        flash('success', 'Οι ρυθμίσεις απογραφής αποθηκεύτηκαν.');
        redirect('/counts');
    }
}
