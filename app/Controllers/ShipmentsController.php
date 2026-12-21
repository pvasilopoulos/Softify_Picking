<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Carriers\Carriers;
use App\Core\App;
use App\Core\Settings;
use App\Services\Tracking;

/** Αποστολές: κατάσταση κάθε voucher από τον μεταφορέα, προβληματικές, χειροκίνητη σήμανση. */
final class ShipmentsController
{
    public const TABS = ['problems' => 'Θέλουν ενέργεια', 'active' => 'Σε εξέλιξη', 'delivered' => 'Παραδόθηκαν', 'all' => 'Όλες'];

    private function filters(): array
    {
        return ['carrier' => (string) input('carrier', ''), 'status' => (string) input('status', ''), 'q' => trim((string) input('q', ''))];
    }

    private function tab(): string
    {
        $t = (string) input('tab', 'problems');
        return isset(self::TABS[$t]) ? $t : 'problems';
    }

    public function index(): string
    {
        $tab = $this->tab();
        $f = $this->filters();
        $data = Tracking::list($tab, $f);
        $carriers = App::db()->column("SELECT DISTINCT carrier FROM vouchers WHERE tenant_id = {T} AND status = 'active' AND created_at >= ? ORDER BY carrier",
            [date('Y-m-d H:i:s', time() - Tracking::config()['days'] * 86400)]);
        return view('shipments/index', ['title' => 'Αποστολές', 'nav' => 'shipments', 'tab' => $tab, 'f' => $f, 'rows' => $data['rows'], 'kpi' => $data['kpi'],
            'carriers' => $carriers, 'cfg' => Tracking::config(), 'last' => json_decode((string) Settings::meta('tracking_last'), true) ?: null]);
    }

    private function voucher(int $id): array
    {
        return App::db()->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$id]) ?? abort(404, 'Το voucher δεν βρέθηκε.');
    }

    /** Ανανέωση ενός voucher· επιστρέφει και το ιστορικό του μεταφορέα. */
    public function track(string $id): never
    {
        $v = $this->voucher((int) $id);
        try {
            $r = Tracking::refresh($v);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        json_out(['ok' => true, 'status' => $r['status'], 'label' => Tracking::label($r['status']), 'tone' => Tracking::tone($r['status']), 'text' => $r['text'],
            'at' => $r['at'] ? dt($r['at'], 'd/m H:i') : null, 'events' => array_map(static fn($e) => ['at' => !empty($e['at']) ? dt(Tracking::time($e['at']), 'd/m H:i') : '',
                'text' => (string) ($e['text'] ?? ''), 'place' => (string) ($e['place'] ?? '')], $r['events'] ?? [])]);
    }

    /** Ανανέωση όλων όσων δεν έχουν τελική κατάσταση (έως 60 ανά κλήση). */
    public function refreshAll(): never
    {
        // Χειροκίνητα: όσα δεν ελέγχθηκαν τα τελευταία 5 λεπτά
        $r = Tracking::tick(60, null, 5);
        flash($r['errors'] ? 'warning' : 'success', 'Ελέγχθηκαν ' . $r['checked'] . ' αποστολές · ' . $r['changed'] . ' άλλαξαν κατάσταση' . ($r['errors'] ? ' · ' . $r['errors'] . ' σφάλματα (δείτε τη στήλη Κατάσταση)' : '') . '.');
        redirect('/shipments?' . http_build_query(['tab' => $this->tab()]));
    }

    public function manual(string $id): never
    {
        $v = $this->voucher((int) $id);
        try {
            Tracking::setManual((int) $v['id'], (string) input('status', ''), trim((string) input('note', '')));
        } catch (\RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
        json_out(['ok' => true]);
    }

    public function ack(string $id): never
    {
        $v = $this->voucher((int) $id);
        Tracking::ack((int) $v['id'], trim((string) input('note', '')));
        json_out(['ok' => true]);
    }

    public function export(): never
    {
        $tab = $this->tab();
        $rows = Tracking::list($tab, $this->filters(), 20000)['rows'];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="apostoles-' . $tab . '-' . date('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Voucher', 'Μεταφορέας', 'Παραγγελία', 'Πελάτης', 'Τηλέφωνο', 'Πόλη', 'Αντικαταβολή', 'Αποστολή', 'Κατάσταση', 'Τελευταίο γεγονός', 'Ώρα γεγονότος', 'Παραδόθηκε', 'Σημείωση'], ';');
        foreach ($rows as $r) {
            fputcsv($out, [$r['number'], Carriers::name($r['carrier']), $r['fincode'], $r['customer_name'], $r['phone'], $r['ship_city'], number_format((float) $r['cod'], 2, ',', ''),
                dt($r['created_at'], 'd/m/Y H:i'), Tracking::label($r['track_status']), $r['track_text'], $r['track_at'] ? dt($r['track_at'], 'd/m/Y H:i') : '',
                $r['delivered_at'] ? dt($r['delivered_at'], 'd/m/Y H:i') : '', $r['track_note']], ';');
        }
        exit;
    }
}
