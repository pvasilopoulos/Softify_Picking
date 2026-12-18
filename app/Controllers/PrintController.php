<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Carriers\Carriers;
use App\Core\App;
use App\Services\Vouchers;

/** Εκτυπώσεις: ετικέτα αποστολής (μία ανά δέμα), δελτίο συσκευασίας, ετικέτες όλου του batch. */
final class PrintController
{
    private function order(int $findoc): array
    {
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? abort(404);
        $o['lines'] = $db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum', [$findoc]);
        $o['v'] = (new Vouchers())->active($findoc);
        $o['carrier_name'] = $o['v'] ? Carriers::name($o['v']['carrier']) : ($o['courier_name'] ?: '—');
        return $o;
    }

    public function label(string $findoc): string
    {
        $o = $this->order((int) $findoc);
        $note = '';
        if ($o['v'] && ($o['v']['source'] ?? '') === 'live' && !isset($_GET['own'])) {
            // Live voucher: τυπώνεται η επίσημη ετικέτα του μεταφορέα (PDF)
            try {
                $pdfs = Carriers::labelPdfs($o['v']);
                $part = (int) ($_GET['part'] ?? -1);
                if (count($pdfs) === 1 || isset($pdfs[$part])) {
                    return $this->pdf($pdfs[max(0, $part)], $o['carrier_name'] . '-' . $o['v']['number']);
                }
                $links = '';
                foreach ($pdfs as $i => $_) {
                    $links .= '<a target="_blank" href="/print/label/' . (int) $findoc . '?part=' . $i . '">Ετικέτα ' . ($i + 1) . '</a>';
                }
                return view('print/labels', ['title' => 'Ετικέτες', 'orders' => [], 'company' => $this->company(),
                    'note' => '<div class="note">Ο μεταφορέας επέστρεψε ' . count($pdfs) . ' αρχεία ετικετών: ' . $links . '</div>'], 'print_label');
            } catch (\Throwable $e) {
                $note = '<div class="note err"><b>Η ετικέτα του μεταφορέα δεν κατέβηκε:</b> ' . e($e->getMessage()) . '<br><a href="/print/label/' . (int) $findoc . '">Ξαναδοκιμή</a> Παρακάτω η ετικέτα της εφαρμογής (μόνο για αναγνώριση, όχι για αποστολή).</div>';
            }
        }
        return view('print/labels', ['title' => 'Ετικέτα', 'orders' => [$o], 'company' => $this->company(), 'note' => $note], 'print_label');
    }

    private function pdf(string $bytes, string $name): string
    {
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . preg_replace('/[^\w\-]/', '_', $name) . '.pdf"');
        header('Cache-Control: private, max-age=0');
        return $bytes;
    }

    public function slip(string $findoc): string
    {
        return view('print/slips', ['title' => 'Δελτίο συσκευασίας', 'orders' => [$this->order((int) $findoc)], 'company' => $this->company()], 'print_label');
    }

    public function batchLabels(string $id): string
    {
        $ids = App::db()->column("SELECT findoc FROM orders WHERE tenant_id = {T} AND batch_id = ? AND voucher IS NOT NULL ORDER BY tote", [(int) $id]);
        $orders = array_map(fn($f) => $this->order((int) $f), $ids);
        // Live voucher: ετικέτα του μεταφορέα (PDF) ανά παραγγελία· οι υπόλοιπες τυπώνονται εδώ μαζί
        $live = array_filter($orders, static fn($o) => ($o['v']['source'] ?? '') === 'live');
        $note = '';
        if ($live) {
            $links = implode('', array_map(static fn($o) => '<a target="_blank" href="/print/label/' . (int) $o['findoc'] . '">' . e($o['fincode']) . ' · ' . e($o['carrier_name']) . '</a>', $live));
            $note = '<div class="note"><b>' . count($live) . ' ετικέτες μεταφορέα (PDF)</b> — ανοίγουν ξεχωριστά: ' . $links . '</div>';
        }
        $own = array_values(array_filter($orders, static fn($o) => ($o['v']['source'] ?? '') !== 'live'));
        return view('print/labels', ['title' => 'Ετικέτες batch', 'orders' => $own, 'company' => $this->company(), 'note' => $note], 'print_label');
    }

    /** Παραστατικό SoftOne (απόδειξη / τιμολόγιο) σε PDF· κρατιέται τοπικά μετά την πρώτη λήψη. */
    public function doc(string $findoc): string
    {
        $o = App::db()->one('SELECT findoc, fincode, status, erp_doc, erp_findoc FROM orders WHERE tenant_id = {T} AND findoc = ?', [(int) $findoc]) ?? abort(404);
        if ($o['status'] !== 'executed' || !$o['erp_findoc']) {
            return $this->docError($o, $o['status'] !== 'executed' ? 'Η παραγγελία δεν έχει μετασχηματιστεί ακόμη στο SoftOne.' : 'Δεν είναι γνωστό το id του παραστατικού στο SoftOne.');
        }
        $file = \App\Core\Tenant::dir() . '/docs/' . (int) $o['erp_findoc'] . '.pdf';
        if (!is_file($file) || isset($_GET['fresh'])) {
            try {
                $object = (string) (((array) App::config('soft1.execute'))['object'] ?? 'SALDOC') ?: 'SALDOC';
                $pdf = App::soft1()->printDoc($object, (string) $o['erp_findoc']);
                if (!str_starts_with($pdf, '%PDF')) {
                    throw new \RuntimeException('Το SoftOne δεν επέστρεψε PDF.');
                }
                @mkdir(dirname($file), 0775, true);
                file_put_contents($file, $pdf, LOCK_EX);
            } catch (\Throwable $e) {
                event('print_doc_error', (string) $o['findoc'], ['error' => $e->getMessage()]);
                return $this->docError($o, $e->getMessage());
            }
        }
        return $this->pdf((string) file_get_contents($file), (string) ($o['erp_doc'] ?: $o['fincode']));
    }

    private function docError(array $o, string $msg): string
    {
        return view('print/labels', ['title' => 'Παραστατικό', 'orders' => [], 'company' => $this->company(),
            'note' => '<div class="note err"><b>Το παραστατικό ' . e((string) ($o['erp_doc'] ?: $o['fincode'])) . ' δεν τυπώθηκε:</b> ' . e($msg)
                . '<br><a href="/print/doc/' . (int) $o['findoc'] . '?fresh=1">Ξαναδοκιμή</a></div>'], 'print_label');
    }

    /** Δοκιμαστική σελίδα για τον εκτυπωτή του σταθμού. */
    public function test(string $kind): string
    {
        $label = $kind === 'label';
        [$w, $h] = array_map('intval', explode('x', (string) App::config('app.label_paper', '100x150')));
        $ws = \App\Services\Workstations::current();
        $size = $label ? "{$w}mm {$h}mm" : 'A4';
        return '<!doctype html><html lang="el"><head><meta charset="utf-8"><title>Δοκιμή εκτύπωσης</title><style>@page{size:' . $size . ';margin:6mm}body{font:14px Arial,sans-serif;margin:0}div{border:3px solid #000;padding:8mm;' . ($label ? 'height:' . ($h - 30) . 'mm' : '') . '}h1{margin:0 0 4mm;font-size:22px}</style></head><body><div>'
            . '<h1>Softify Picking — δοκιμή ' . ($label ? 'ετικέτας' : 'δελτίου') . '</h1><p>Σταθμός: <b>' . e($ws['name'] ?? '—') . '</b></p><p>Χαρτί: ' . e($size) . '</p><p>' . e(date('d/m/Y H:i:s')) . '</p></div>'
            . "<script>if (location.search.indexOf('auto=1') >= 0) { window.print(); }</script></body></html>";
    }

    /** QZ Tray: δημόσιο πιστοποιητικό και υπογραφή αιτημάτων (ώστε να μη ζητά «Allow» σε κάθε εκτύπωση). */
    public function qzCert(): string
    {
        header('Content-Type: text/plain; charset=utf-8');
        return \App\Services\Workstations::cert();
    }

    public function qzSign(): string
    {
        header('Content-Type: text/plain; charset=utf-8');
        return \App\Services\Workstations::sign((string) input('request', ''));
    }

    private function company(): array
    {
        return ['name' => (string) App::config('app.company_name', 'MYS'), 'address' => (string) App::config('app.company_address', ''), 'phone' => (string) App::config('app.company_phone', '')];
    }
}
