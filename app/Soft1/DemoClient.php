<?php
declare(strict_types=1);

namespace App\Soft1;

use App\Core\App;

/**
 * Δοκιμαστικό «SoftOne»: επιστρέφει γραμμές στην ίδια μορφή με το πραγματικό Custom SQL.
 * Τα παραστατικά που εκτελούνται αφαιρούνται από τις εκκρεμείς, όπως θα γινόταν στο SoftOne.
 */
final class DemoClient implements Client
{
    private const PRODUCTS = [
        // model, περιγραφή, χρώματα, μεγέθη, τιμή
        ['10900', 'Σατέν halter maxi φόρεμα', ['Σοκολατί', 'Μαύρο', 'Navy'], ['S', 'M', 'L'], 70.00],
        ['11500', 'Τζιν wide leg', ['Denim', 'Μαύρο'], ['26', '28', '30'], 39.00],
        ['10870', 'Πλεκτό crop top', ['Μπλε', 'Εκρού'], ['S', 'M', 'L'], 22.00],
        ['10710', 'Λινό πουκάμισο', ['Μπεζ', 'Λευκό'], ['S', 'M', 'L'], 59.00],
        ['12040', 'Mini φούστα λινή', ['Λευκό', 'Μαύρο'], ['S', 'M'], 44.95],
        ['40110', 'Σανδάλια flat', ['Nude', 'Μαύρο'], ['37', '38', '39'], 36.00],
        ['15500', 'Oversized blazer', ['Μαύρο', 'Μπεζ'], ['S', 'M', 'L'], 89.00],
        ['16600', 'Βαμβακερό t-shirt basic', ['Λευκό', 'Μαύρο', 'Γκρι'], ['XS', 'S', 'M', 'L'], 15.00],
    ];
    private const CATEGORIES = ['10900' => 'Φορέματα', '11500' => 'Παντελόνια', '10870' => 'Μπλούζες', '10710' => 'Πουκάμισα', '12040' => 'Φούστες', '40110' => 'Παπούτσια', '15500' => 'Σακάκια', '16600' => 'Μπλούζες'];
    private const COURIERS = [['101', 'ACS Courier'], ['102', 'BOX NOW'], ['103', 'ΕΛΤΑ Courier'], ['104', 'Παραλαβή από κατάστημα']];
    private const PAY = ['Κάρτα', 'Αντικαταβολή', 'PayPal', 'Τραπεζική κατάθεση'];
    private const NAMES = ['Κατερίνα Παπαδοπούλου', 'Μαρία Γεωργίου', 'Ελένη Νικολάου', 'Σοφία Αλεξίου', 'Δήμητρα Ιωάννου', 'Άννα Κωνσταντίνου', 'Χριστίνα Μαυρίδου', 'Γεωργία Πετρίδου', 'Νίκη Βλάχου', 'Ιωάννα Δημητρίου'];
    private const CITIES = [['Αθήνα', '10558'], ['Θεσσαλονίκη', '54623'], ['Χαλάνδρι', '15231'], ['Γλυφάδα', '16675'], ['Πάτρα', '26221'], ['Ηράκλειο', '71202'], ['Λάρισα', '41222']];
    private const SIZE_ORDER = ['XS' => 1, 'S' => 2, 'M' => 3, 'L' => 4, '26' => 11, '28' => 12, '30' => 13, '37' => 21, '38' => 22, '39' => 23];

    public function mode(): string
    {
        return 'demo';
    }

    public function api(): string
    {
        return \App\Core\App::config('soft1.api') === 'standard' ? 'standard' : 'custom';
    }

    private function stateFile(): string
    {
        return \App\Core\Tenant::dir() . '/demo-soft1.json';
    }

    private function state(): array
    {
        $s = is_file($this->stateFile()) ? json_decode((string) file_get_contents($this->stateFile()), true) : null;
        return is_array($s) ? $s : ['done' => [], 'next' => 45870];
    }

    private function save(array $s): void
    {
        is_dir(dirname($this->stateFile())) || @mkdir(dirname($this->stateFile()), 0775, true);
        file_put_contents($this->stateFile(), json_encode($s), LOCK_EX);
    }

    public function pendingOrders(): array
    {
        $t0 = microtime(true);
        mt_srand(20261217);
        $done = array_flip($this->state()['done']);
        $rows = [];
        $mtrlLine = 1;
        // Σταθερό απόθεμα ανά είδος (ορισμένα λίγα/μηδενικά για να φαίνεται το FIFO)
        $stock = [];
        $mtrl = 55000;
        $items = [];
        foreach (self::PRODUCTS as [$model, $name, $colors, $sizes, $price]) {
            foreach ($colors as $ci => $color) {
                foreach ($sizes as $si => $size) {
                    $code = $model . '-' . ($ci + 1) . ($si + 1);
                    $r = mt_rand(1, 100);
                    $stock[$mtrl] = $r <= 15 ? 0 : ($r <= 40 ? 1 : ($r <= 70 ? 2 : mt_rand(3, 8)));
                    $items[] = ['MTRL' => $mtrl++, 'ITEM_CODE' => $code, 'ITEM_NAME' => $name, 'BARCODE' => '520' . str_pad((string) $mtrl, 10, '0', STR_PAD_LEFT),
                        'MODEL_CODE' => $model, 'COLOR_NAME' => $color, 'SIZE_NAME' => $size, 'SIZE_SORT' => self::SIZE_ORDER[$size] ?? 0, 'CATEGORY_NAME' => self::CATEGORIES[$model] ?? null,
                        'BIN' => chr(65 + crc32($code) % 4) . (1 + intdiv(crc32($code), 4) % 6) . '-' . str_pad((string) (1 + intdiv(crc32($code), 24) % 12), 2, '0', STR_PAD_LEFT),
                        'PRICE' => $price];
                }
            }
        }
        $findoc = 987600;
        $now = time();
        for ($i = 0; $i < 46; $i++) {
            $findoc += mt_rand(1, 4);
            [$cc, $cn] = self::COURIERS[mt_rand(0, 9) < 5 ? 0 : (mt_rand(0, 3) ? 1 : mt_rand(2, 3))];
            [$city, $zip] = self::CITIES[mt_rand(0, count(self::CITIES) - 1)];
            $name = self::NAMES[mt_rand(0, count(self::NAMES) - 1)];
            $head = [
                'FINDOC' => $findoc, 'FINCODE' => 'ΠΑΡ-ESH ' . (1131200 + $i), 'SERIES' => 7001,
                'TRNDATE' => date('Y-m-d H:i:s', $now - (46 - $i) * 3700 - mt_rand(0, 3000)),
                'TRDR' => 30000 + $i, 'CUST_CODE' => 'C' . (15000 + $i), 'CUST_NAME' => $name, 'PHONE' => '69' . mt_rand(10000000, 99999999), 'EMAIL' => 'pelatis' . (100 + $i) . '@example.com',
                'SHIP_ADDRESS' => ['Ερμού', 'Πατησίων', 'Τσιμισκή', 'Κηφισίας', 'Αγίου Δημητρίου'][mt_rand(0, 4)] . ' ' . mt_rand(1, 120),
                'SHIP_CITY' => $city, 'SHIP_ZIP' => $zip, 'COURIER_CODE' => $cc, 'COURIER_NAME' => $cn,
                'PAYMENT_NAME' => $cc === '102' ? 'Κάρτα' : self::PAY[mt_rand(0, 3)], 'LOCKER_ID' => $cc === '102' ? 'BN-' . mt_rand(1000, 9999) : null, 'PRIORITY' => mt_rand(1, 10) === 1 ? 1 : 0,
                'COMMENTS' => mt_rand(1, 6) === 1 ? ['Συσκευασία δώρου', 'Παράδοση μετά τις 17:00', 'Τηλεφωνήστε πριν'][mt_rand(0, 2)] : null,
            ];
            $n = mt_rand(1, 3);
            for ($l = 1; $l <= $n; $l++) {
                $it = $items[mt_rand(0, count($items) - 1)];
                $q = mt_rand(1, 6) === 1 ? 2 : 1;
                $line = $head + $it + [
                    'MTRLINES' => $mtrlLine++, 'LINENUM' => $l, 'IMAGE_URL' => null,
                    'QTY_ORDERED' => $q, 'QTY_OPEN' => $q, 'LINEVAL' => round($q * $it['PRICE'], 2), 'STOCK' => $stock[$it['MTRL']],
                ];
                if (!isset($done[$findoc])) {
                    $rows[] = $line;
                }
            }
        }
        $this->log('SqlData', $t0, count($rows));
        return $rows;
    }

    /** Δείγμα: δύο ανοιχτές παραγγελίες σε προμηθευτή με είδη των demo παραγγελιών (για δοκιμή της παραλαβής). */
    public function purchaseOrders(?int $findoc = null): array
    {
        $t0 = microtime(true);
        $s = $this->state();
        $done = array_flip((array) ($s['po_done'] ?? []));
        $items = [];
        foreach ($this->pendingOrders() as $r) {
            $items[(int) $r['MTRL']] ??= $r;
        }
        $items = array_values($items);
        $rows = [];
        $line = 1;
        foreach ([[880001, 'ΠΑΡ-ΑΓΟ 000412', 'Fashion Supplier Α.Ε.', 70001, 0], [880002, 'ΠΑΡ-ΑΓΟ 000413', 'Denim Wholesale Ο.Ε.', 70002, 7]] as [$f, $code, $sup, $trdr, $off]) {
            if (isset($done[$f]) || ($findoc && $findoc !== $f)) {
                continue;
            }
            foreach (array_slice($items, $off, 7) as $i => $it) {
                $q = [6, 4, 3, 2, 5, 2, 4][$i] ?? 2;
                $rows[] = ['FINDOC' => $f, 'FINCODE' => $code, 'TRNDATE' => date('Y-m-d', time() - 86400 * (3 + $off)), 'TRDR' => $trdr, 'SUPPLIER_NAME' => $sup,
                    'MTRLINES' => $line++, 'MTRL' => $it['MTRL'], 'ITEM_CODE' => $it['ITEM_CODE'], 'ITEM_NAME' => $it['ITEM_NAME'], 'BARCODE' => $it['BARCODE'],
                    'COLOR_NAME' => $it['COLOR_NAME'], 'SIZE_NAME' => $it['SIZE_NAME'], 'BIN' => $it['BIN'], 'QTY_ORDERED' => $q, 'QTY_OPEN' => $q];
            }
        }
        $this->log('purchaseOrders', $t0, count($rows));
        return $rows;
    }

    public function setData(string $object, array $data, ?string $key = null): array
    {
        $t0 = microtime(true);
        $s = $this->state();
        $no = $s['next']++;
        if (isset($data['SOFTIFY']['EDIT'])) {
            // Αλλαγή παραγγελίας: ίδιο παραστατικό, χωρίς νέο αριθμό
            $this->save($s);
            $this->log('setData', $t0, 1);
            return ['id' => (string) (int) ($data['SOFTIFY']['EDIT']['FINDOC'] ?? 0), 'fincode' => ''];
        }
        if (isset($data['SOFTIFY']['RECEIPT'])) {
            $s['po_done'][] = (int) $data['SOFTIFY']['RECEIPT']['PO_FINDOC'];
            $this->save($s);
            $this->log('setData', $t0, 1);
            return ['id' => (string) (3000000 + $no), 'fincode' => 'ΔΠΑ ' . $no];
        }
        foreach ($data['ITELINES'] ?? [] as $l) {
            if (!empty($l['FINDOCS'])) {
                $s['done'][] = (int) $l['FINDOCS'];
            }
        }
        $s['done'] = array_values(array_unique($s['done']));
        $this->save($s);
        $this->log('setData', $t0, 1);
        return ['id' => (string) (2000000 + $no), 'fincode' => 'ΔΑ-ESH ' . $no];
    }

    /** Δοκιμαστικό PDF στη θέση της φόρμας εκτύπωσης του SoftOne. */
    public function printDoc(string $object, string $key): string
    {
        $t0 = microtime(true);
        $no = (int) $key - 2000000;
        $lines = ['DEMO - SoftOne ' . $object, 'Document id ' . $key . '  (no ' . $no . ')', date('d/m/Y H:i'),
            'Here the real SoftOne print form (receipt / invoice) will appear.'];
        $text = 'BT /F1 11 Tf 40 380 Td 16 TL';
        foreach ($lines as $i => $l) {
            $text .= ($i ? ' T*' : '') . ' (' . addcslashes($l, '()\\') . ') Tj';
        }
        $text .= ' ET';
        $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 440] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            "<< /Length " . strlen($text) . " >>\nstream\n$text\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $pdf = "%PDF-1.4\n";
        $off = [];
        foreach ($objs as $i => $o) {
            $off[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n";
        }
        $x = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($off as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= 'trailer << /Size ' . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
        $this->log('printDoc', $t0, 1);
        return $pdf;
    }

    public function stock(): ?array
    {
        return null;
    }

    public function itemImage(int $mtrl): ?string
    {
        return null;
    }

    public function hasImages(): bool
    {
        return false;
    }

    public function series(string $object, ?int $sosource): array
    {
        $t0 = microtime(true);
        $demo = [
            'ITEDOC' => [[3101, 'Διόρθωση αποθέματος (μείωση)'], [3102, 'Διόρθωση αποθέματος (αύξηση)'], [3150, 'Απογραφή'], [3190, 'Ενδοδιακίνηση']],
            'SALDOC' => [[7021, 'Δελτίο αποστολής e-shop'], [7061, 'Απόδειξη λιανικής e-shop'], [7071, 'Τιμολόγιο πώλησης e-shop']],
        ];
        $rows = array_map(static fn($s) => ['SERIES' => $s[0], 'NAME' => $s[1]], $demo[strtoupper($object)] ?? []);
        $this->log('getSelectorData', $t0, count($rows));
        return $rows;
    }

    public function test(): array
    {
        return ['ok' => true, 'message' => 'Δοκιμαστική λειτουργία: δεν γίνεται σύνδεση σε SoftOne.'];
    }

    private function log(string $service, float $t0, int $n): void
    {
        App::db()->insert('soft1_log', ['at' => now(), 'service' => $service, 'ok' => 1, 'ms' => (int) round((microtime(true) - $t0) * 1000),
            'request' => json_encode(['mode' => 'demo']), 'response' => json_encode(['rows' => $n]), 'error' => null]);
    }
}
