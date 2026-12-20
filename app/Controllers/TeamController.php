<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Services\Team;

/** Παραγωγικότητα: όλη η ομάδα (team.view) ή μόνο η δική σας. */
final class TeamController
{
    /** @return array{0:array, 1:bool, 2:?int} [περίοδος, όλοι, χρήστης] */
    private function scope(): array
    {
        $all = can('team.view');
        $user = $all ? ((int) input('user', 0) ?: null) : (int) Auth::id();
        return [Team::range($_GET), $all, $user];
    }

    public function index(): string
    {
        [$r, $all, $user] = $this->scope();
        $users = $all ? App::db()->all('SELECT id, name FROM users WHERE tenant_id = {T} AND active = 1 ORDER BY name') : [];
        return view('team/index', ['title' => 'Παραγωγικότητα', 'nav' => 'team', 'r' => $r, 'all' => $all, 'user' => $user, 'users' => $users,
            'rep' => Team::report($r, $user), 'team' => $all && $user !== null ? Team::report($r) : null]);
    }

    public function export(): never
    {
        [$r, $all, $user] = $this->scope();
        $rep = Team::report($r, $user);
        \App\Core\Audit::log('team.export', $r['label'], ['user' => $user], 'Εξαγωγή παραγωγικότητας ' . $r['label'], 'info', 'picking');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="paragogikotita-' . substr($r['from'], 0, 10) . '_' . substr($r['to'], 0, 10) . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Χρήστης', 'Τεμάχια', 'Σαρώσεις', 'Λάθη σάρωσης', 'Ακρίβεια %', 'Ελλείψεις', 'Picking', 'Συσκευασίες', 'Εκτελέσεις', 'Vouchers', 'Ενεργές ώρες', 'Τεμ./ώρα', 'vs μ.ό. %', 'Πρώτη κίνηση', 'Τελευταία κίνηση'], ';');
        foreach ($rep['users'] as $u) {
            fputcsv($out, [$u['name'], $u['picked'], $u['scans'], $u['wrong'], $u['accuracy'], $u['short'], $u['batches'], $u['packed'], $u['executed'], $u['vouchers'],
                str_replace('.', ',', (string) $u['hours']), $u['per_hour'], $u['vs'], $u['first'], $u['last']], ';');
        }
        fclose($out);
        exit;
    }
}
