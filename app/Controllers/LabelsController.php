<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;

/** Ετικέτες ραφιών (θέσεις) και ετικέτες ειδών με barcode, για εκτύπωση σε θερμικό ή σε φύλλο A4. */
final class LabelsController
{
    /** πρότυπο → [ετικέτα, τύπος, πλάτος mm, ύψος mm, στήλες σε A4 (0 = ρολό θερμικού)] */
    public const TEMPLATES = [
        'bin-100x50' => ['Θέση ραφιού 100 × 50 mm (θερμικός)', 'bin', 100, 50, 0],
        'bin-100x30' => ['Θέση ραφιού 100 × 30 mm (λωρίδα ραφιού)', 'bin', 100, 30, 0],
        'bin-a4'     => ['Θέσεις ραφιού σε A4 (2 × 7, 99 × 38 mm)', 'bin', 99, 38, 2],
        'item-50x30' => ['Είδος 50 × 30 mm (θερμικός)', 'item', 50, 30, 0],
        'item-40x25' => ['Είδος 40 × 25 mm (θερμικός)', 'item', 40, 25, 0],
        'item-a4'    => ['Είδη σε A4 (3 × 8, 70 × 37 mm)', 'item', 70, 37, 3],
    ];
    public const MAX = 2000;

    public function index(): string
    {
        $receipts = [];
        try {
            $receipts = App::db()->all("SELECT id, po_fincode, supplier, status, created_at FROM receipts WHERE tenant_id = {T} ORDER BY id DESC LIMIT 15");
        } catch (\Throwable) {
        }
        return view('labels/index', ['title' => 'Ετικέτες', 'nav' => 'labels', 'receipts' => $receipts, 'zones' => self::zones()]);
    }

    /** Ζώνες (πρώτο γράμμα / πρόθεμα θέσης) από τις γνωστές θέσεις. */
    private static function zones(): array
    {
        $z = [];
        foreach (self::knownBins() as $b) {
            $k = \App\Services\CycleCount::zone($b);
            if ($k !== '') {
                $z[$k] = ($z[$k] ?? 0) + 1;
            }
        }
        ksort($z, SORT_NATURAL);
        return $z;
    }

    /** Όλες οι θέσεις που εμφανίζονται στα είδη (παραγγελίες, παραλαβές, απογραφή). */
    public static function knownBins(): array
    {
        $db = App::db();
        $raw = $db->column("SELECT DISTINCT bin FROM order_lines WHERE tenant_id = {T} AND bin IS NOT NULL AND bin <> ''");
        foreach (['receipt_lines', 'count_tasks'] as $t) {
            try {
                $raw = array_merge($raw, $db->column("SELECT DISTINCT bin FROM $t WHERE tenant_id = {T} AND bin IS NOT NULL AND bin <> ''"));
            } catch (\Throwable) {
            }
        }
        $out = [];
        foreach ($raw as $r) {
            foreach (preg_split('#[/\\\\,;|]+#u', (string) $r) ?: [] as $b) {
                $b = trim($b);
                if ($b !== '' && mb_strlen($b) <= 40) {
                    $out[mb_strtoupper($b)] = true;
                }
            }
        }
        $out = array_keys($out);
        natsort($out);
        return array_values($out);
    }

    /**
     * Ανάλυση λίστας θέσεων: μία ανά γραμμή, με περιοχές «A01-A20» ή «D3A-D3F».
     * @return list<string>
     */
    public static function expandBins(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n,;]+/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Περιοχή αριθμών: ίδιο πρόθεμα, αριθμός από–έως, ίδιο επίθεμα (π.χ. A01-A20, D1A-D9A)
            if (preg_match('/^(.*?)(\d+)(\D*)\s*[-–]\s*\1(\d+)\3$/u', $line, $m) && (int) $m[4] >= (int) $m[2] && (int) $m[4] - (int) $m[2] < self::MAX) {
                $w = strlen($m[2]);
                for ($i = (int) $m[2]; $i <= (int) $m[4]; $i++) {
                    $out[] = $m[1] . str_pad((string) $i, $w, '0', STR_PAD_LEFT) . $m[3];
                }
                continue;
            }
            // Περιοχή γραμμάτων στο τέλος: D3A-D3F
            if (preg_match('/^(.*?)([A-Za-z])\s*[-–]\s*\1([A-Za-z])$/u', $line, $m) && ord(strtoupper($m[3])) >= ord(strtoupper($m[2]))) {
                foreach (range(strtoupper($m[2]), strtoupper($m[3])) as $ch) {
                    $out[] = $m[1] . $ch;
                }
                continue;
            }
            $out[] = $line;
        }
        return array_slice(array_values(array_unique(array_map(static fn($b) => mb_strtoupper(mb_substr($b, 0, 40)), $out))), 0, self::MAX);
    }

    /** Αναζήτηση ειδών (SKU, barcode, περιγραφή) στα είδη που γνωρίζει η εφαρμογή. */
    public function items(): never
    {
        $q = trim((string) input('q', ''));
        if (mb_strlen($q) < 2) {
            json_out(['items' => []]);
        }
        $db = App::db();
        $like = '%' . $q . '%';
        $rows = $db->all("SELECT mtrl, MAX(item_code) code, MAX(item_name) name, MAX(color) color, MAX(size) size, MAX(barcode) barcode, MAX(bin) bin
            FROM order_lines WHERE tenant_id = {T} AND (item_code LIKE ? OR barcode = ? OR item_name LIKE ?) GROUP BY mtrl ORDER BY MAX(item_code) LIMIT 40", [$like, $q, $like]);
        try {
            $rows = array_merge($rows, $db->all("SELECT mtrl, MAX(item_code) code, MAX(item_name) name, MAX(color) color, MAX(size) size, MAX(barcode) barcode, MAX(bin) bin
                FROM receipt_lines WHERE tenant_id = {T} AND (item_code LIKE ? OR barcode = ? OR item_name LIKE ?) GROUP BY mtrl LIMIT 40", [$like, $q, $like]));
        } catch (\Throwable) {
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['mtrl']] ??= self::item($r);
        }
        json_out(['items' => array_values(array_slice($out, 0, 40))]);
    }

    /** Τα είδη μιας παραλαβής, με ποσότητα = όσα παραλήφθηκαν (μία ετικέτα ανά τεμάχιο). */
    public function receipt(string $id): never
    {
        $rows = App::db()->all('SELECT mtrl, item_code code, item_name name, color, size, barcode, bin, qty_recv FROM receipt_lines WHERE tenant_id = {T} AND receipt_id = ? AND qty_recv > 0 ORDER BY id', [(int) $id]);
        json_out(['items' => array_map(static fn($r) => self::item($r) + ['qty' => max(1, (int) ceil((float) $r['qty_recv']))], $rows)]);
    }

    private static function item(array $r): array
    {
        return ['code' => (string) $r['code'], 'name' => (string) $r['name'], 'color' => (string) ($r['color'] ?? ''), 'size' => (string) ($r['size'] ?? ''),
            'barcode' => (string) ($r['barcode'] ?? ''), 'bin' => (string) ($r['bin'] ?? '')];
    }

    /** Σελίδα εκτύπωσης (ανοίγει σε νέα καρτέλα και τυπώνει αμέσως). */
    public function print(): never
    {
        $tpl = (string) input('tpl', 'bin-100x50');
        $t = self::TEMPLATES[$tpl] ?? self::TEMPLATES['bin-100x50'];
        $labels = [];
        if ($t[1] === 'bin') {
            $bins = input('source') === 'zones'
                ? array_values(array_filter(self::knownBins(), static fn($b) => in_array(\App\Services\CycleCount::zone($b), (array) ($_POST['zones'] ?? []), true)))
                : self::expandBins((string) input('bins', ''));
            $copies = max(1, min(10, (int) input('copies', 1)));
            foreach ($bins as $b) {
                for ($i = 0; $i < $copies; $i++) {
                    $labels[] = ['bin' => $b];
                }
            }
        } else {
            $items = json_decode((string) input('items', '[]'), true) ?: [];
            foreach ($items as $it) {
                $code = trim((string) ($it['code'] ?? ''));
                $bc = trim((string) ($it['barcode'] ?? '')) ?: $code;
                if ($bc === '') {
                    continue;
                }
                for ($i = 0, $n = max(1, min(500, (int) ($it['qty'] ?? 1))); $i < $n; $i++) {
                    $labels[] = ['code' => $code, 'barcode' => $bc, 'name' => (string) ($it['name'] ?? ''), 'color' => (string) ($it['color'] ?? ''), 'size' => (string) ($it['size'] ?? ''),
                        'bin' => input('show_bin') ? (string) ($it['bin'] ?? '') : ''];
                }
            }
        }
        $labels = array_slice($labels, 0, self::MAX);
        if (!$labels) {
            flash('warning', $t[1] === 'bin' ? 'Δεν δόθηκε καμία θέση ραφιού.' : 'Προσθέστε τουλάχιστον ένα είδος.');
            redirect('/labels' . ($t[1] === 'item' ? '#items' : ''));
        }
        \App\Core\Audit::log('labels.print', $tpl, ['count' => count($labels)], 'Εκτύπωση ' . count($labels) . ' ετικετών (' . $t[0] . ')', 'info', 'shipping');
        header('Content-Type: text/html; charset=utf-8');
        echo partial('labels/print', ['tpl' => $tpl, 't' => $t, 'labels' => $labels, 'qr' => (bool) input('qr')]);
        exit;
    }
}
