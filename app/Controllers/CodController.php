<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Carriers\Carriers;
use App\Core\App;
use App\Core\Tenant;
use App\Services\CodRecon;
use App\Services\CodReport;

/** Συμφωνία αντικαταβολών: εκκρεμή ποσά ανά μεταφορέα, εισαγωγή αρχείου απόδοσης, διαφορές. */
final class CodController
{
    public const TABS = ['pending' => 'Εκκρεμούν', 'paid' => 'Αποδόθηκαν', 'diffs' => 'Διαφορές', 'imports' => 'Εισαγωγές'];

    public function index(): string
    {
        $tab = (string) input('tab', 'pending');
        $tab = isset(self::TABS[$tab]) ? $tab : 'pending';
        $f = CodReport::filters($_GET, $tab);
        $diffs = CodRecon::openDiffs();
        $paid = $tab === 'paid' ? CodReport::paid($f) : [];
        return view('cod/index', ['title' => 'Αντικαταβολές', 'nav' => 'cod', 'tab' => $tab, 'f' => $f, 'carrier' => $f['carrier'], 'summary' => CodRecon::summary(),
            'pending' => $tab === 'pending' ? CodReport::pending($f) : [], 'aging' => $tab === 'pending' ? CodReport::aging($f) : [],
            'paid' => $paid, 'paidBy' => CodReport::paidByCarrier($paid), 'paidDays' => CodReport::paidByDay($paid, $f['from'], $f['to']),
            'diffs' => $diffs, 'diffRows' => $tab === 'diffs' ? CodReport::diffs($f) : [], 'imports' => $tab === 'imports' ? CodReport::imports($f) : [],
            'cfg' => CodRecon::config(), 'carriers' => self::carriers(), 'allCarriers' => CodReport::carriers()]);
    }

    /** Μεταφορείς με αντικαταβολές (για την επιλογή στην εισαγωγή). */
    private static function carriers(): array
    {
        $out = [];
        foreach (App::db()->column("SELECT DISTINCT carrier FROM vouchers WHERE tenant_id = {T} AND cod > 0 ORDER BY carrier") as $c) {
            $out[$c] = Carriers::name($c);
        }
        return $out;
    }

    private static function dir(): string
    {
        $d = Tenant::dir() . '/cod';
        is_dir($d) || mkdir($d, 0775, true);
        // Παλιά προσωρινά αρχεία (εισαγωγές που δεν ολοκληρώθηκαν)
        foreach (glob($d . '/tmp-*') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
        return $d;
    }

    private static function tmp(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
            abort(404);
        }
        $meta = json_decode((string) @file_get_contents(self::dir() . "/tmp-$token.json"), true);
        $path = self::dir() . "/tmp-$token.bin";
        if (!$meta || !is_file($path)) {
            flash('error', 'Το αρχείο δεν βρέθηκε ή έληξε. Ανεβάστε το ξανά.');
            redirect('/cod');
        }
        return [$meta, $path];
    }

    public function upload(): never
    {
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            flash('error', 'Επιλέξτε αρχείο .csv ή .xlsx.');
            redirect('/cod');
        }
        if ($f['size'] > 10 * 1024 * 1024) {
            flash('error', 'Το αρχείο είναι πάνω από 10 MB.');
            redirect('/cod');
        }
        $name = basename((string) $f['name']);
        try {
            CodRecon::read($f['tmp_name'], $name);   // έλεγχος ότι διαβάζεται
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/cod');
        }
        $token = bin2hex(random_bytes(12));
        move_uploaded_file($f['tmp_name'], self::dir() . "/tmp-$token.bin");
        file_put_contents(self::dir() . "/tmp-$token.json", json_encode(['name' => $name, 'carrier' => (string) input('carrier', ''), 'at' => now()]));
        redirect('/cod/map/' . $token);
    }

    /** Βήμα 2: αντιστοίχιση στηλών και προεπισκόπηση της συμφωνίας. */
    public function map(string $token): string
    {
        [$meta, $path] = self::tmp($token);
        $rows = CodRecon::read($path, $meta['name']);
        $det = CodRecon::detect($rows);
        $map = [
            'header' => input('header') !== null ? (bool) input('header') : $det['header'],
            'number' => input('number') !== null ? (int) input('number') : $det['number'],
            'amount' => input('amount') !== null ? (int) input('amount') : $det['amount'],
            'date' => input('date') !== null ? (input('date') === '' ? null : (int) input('date')) : $det['date'],
        ];
        $carrier = (string) input('carrier', $meta['carrier'] ?? '');
        $paidOn = (string) input('paid_on', date('Y-m-d'));
        $res = null;
        $err = null;
        if ($map['number'] !== null && $map['amount'] !== null) {
            try {
                $res = CodRecon::match($rows, $map, false, ['paid_on' => $paidOn]);
            } catch (\RuntimeException $e) {
                $err = $e->getMessage();
            }
        } else {
            $err = 'Επιλέξτε τη στήλη με τον αριθμό voucher και τη στήλη με το ποσό.';
        }
        return view('cod/map', ['title' => 'Εισαγωγή αρχείου αντικαταβολών', 'nav' => 'cod', 'token' => $token, 'meta' => $meta, 'rows' => array_slice($rows, 0, 6),
            'det' => $det, 'map' => $map, 'res' => $res, 'err' => $err, 'carrier' => $carrier, 'paidOn' => $paidOn, 'carriers' => self::carriers()]);
    }

    public function import(string $token): never
    {
        [$meta, $path] = self::tmp($token);
        $rows = CodRecon::read($path, $meta['name']);
        $map = ['header' => (bool) input('header'), 'number' => (int) input('number'), 'amount' => (int) input('amount'), 'date' => input('date', '') === '' ? null : (int) input('date')];
        $paidOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) input('paid_on', '')) ? (string) input('paid_on') : date('Y-m-d');
        try {
            $r = CodRecon::match($rows, $map, true, ['carrier' => (string) input('carrier', '') ?: null, 'filename' => $meta['name'], 'paid_on' => $paidOn, 'note' => trim((string) input('note', ''))]);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/cod/map/' . $token);
        }
        \App\Services\M365\Files::archiveCod((string) $meta['name'], (string) file_get_contents($path));   // αντίγραφο στο SharePoint, αν είναι ενεργό
        @unlink($path);
        @unlink(self::dir() . "/tmp-$token.json");
        $s = $r['sum'];
        $bad = $s['diff'] + $s['unknown'] + $s['nocod'];
        flash($bad ? 'warning' : 'success', 'Καταχωρήθηκαν ' . $s['lines'] . ' γραμμές (' . money($s['total']) . '): ' . $s['ok'] . ' συμφωνούν' . ($bad ? ', ' . $bad . ' θέλουν έλεγχο' : '') . ($s['dup'] ? ', ' . $s['dup'] . ' είχαν ήδη αποδοθεί' : '') . '.');
        redirect('/cod/imports/' . $s['import_id']);
    }

    public function show(string $id): string
    {
        $db = App::db();
        $imp = $db->one('SELECT i.*, u.name AS user_name FROM cod_imports i LEFT JOIN users u ON u.tenant_id = {T} AND u.id = i.created_by WHERE i.tenant_id = {T} AND i.id = ?', [(int) $id]) ?? abort(404);
        $lines = $db->all('SELECT l.*, o.fincode, o.customer_name FROM cod_lines l LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
            WHERE l.tenant_id = {T} AND l.import_id = ? ORDER BY CASE l.result WHEN \'ok\' THEN 1 WHEN \'fixed\' THEN 2 ELSE 0 END, l.row_no', [(int) $id]);
        return view('cod/show', ['title' => 'Εισαγωγή αντικαταβολών #' . (int) $id, 'nav' => 'cod', 'imp' => $imp, 'lines' => $lines]);
    }

    public function fix(string $id): never
    {
        try {
            CodRecon::fix((int) $id, (string) input('note', ''));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        json_out(['ok' => true]);
    }

    public function export(): never
    {
        // Η εξαγωγή παίρνει την καρτέλα και τα φίλτρα της οθόνης
        $tab = (string) input('tab', 'pending');
        $tab = isset(self::TABS[$tab]) ? $tab : 'pending';
        [$name, $head, $rows] = CodReport::export(CodReport::filters($_GET, $tab));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="antikatavoles-' . $name . '-' . date('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $head, ';');
        foreach ($rows as $r) {
            fputcsv($out, array_map(static fn($v) => preg_match('/^[=+\-@]/', (string) $v) && !is_numeric(str_replace(',', '.', (string) $v)) ? "'" . $v : (string) $v, $r), ';');
        }
        exit;
    }
}
