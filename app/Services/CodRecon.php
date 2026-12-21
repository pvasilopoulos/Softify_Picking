<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\Settings;

/**
 * Συμφωνία αντικαταβολών: το αρχείο απόδοσης του μεταφορέα (CSV / Excel) ταιριάζεται με τα voucher.
 * Κάθε γραμμή βγαίνει: ok (ίδιο ποσό) · diff (άλλο ποσό) · unknown (άγνωστο voucher) · dup (ήδη αποδόθηκε) · nocod (χωρίς αντικαταβολή).
 */
final class CodRecon
{
    public const RESULTS = [
        'ok' => ['Συμφωνεί', 'ok'], 'diff' => ['Διαφορά ποσού', 'bad'], 'unknown' => ['Άγνωστο voucher', 'warn'],
        'dup' => ['Ήδη αποδόθηκε', 'warn'], 'nocod' => ['Χωρίς αντικαταβολή', 'warn'], 'fixed' => ['Τακτοποιήθηκε', 'muted'],
    ];
    public const MAX_ROWS = 20000;

    public static function config(): array
    {
        $c = (array) (Settings::get('cod') ?: []);
        return ['days' => max(1, min(90, (int) ($c['days'] ?? 10)))];
    }

    // ---------- Ανάγνωση αρχείου ----------

    /** @return list<list<string>> γραμμές με κελιά κειμένου */
    public static function read(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $rows = match ($ext) {
            'xlsx' => self::readXlsx($path),
            'csv', 'txt', 'tsv' => self::readCsv((string) file_get_contents($path)),
            'xls' => throw new \RuntimeException('Τα παλιά αρχεία .xls δεν υποστηρίζονται: ανοίξτε το στο Excel και αποθηκεύστε ως .xlsx ή .csv.'),
            default => throw new \RuntimeException('Ανεβάστε αρχείο .csv ή .xlsx.'),
        };
        $rows = array_values(array_filter($rows, static fn($r) => implode('', array_map('trim', $r)) !== ''));
        if (!$rows) {
            throw new \RuntimeException('Το αρχείο είναι κενό.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new \RuntimeException('Το αρχείο έχει πάνω από ' . self::MAX_ROWS . ' γραμμές.');
        }
        return $rows;
    }

    public static function readCsv(string $s): array
    {
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        } elseif (str_starts_with($s, "\xFF\xFE")) {
            $s = (string) mb_convert_encoding(substr($s, 2), 'UTF-8', 'UTF-16LE');
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = (string) mb_convert_encoding($s, 'UTF-8', 'Windows-1253');   // Excel ελληνικά
        }
        $first = strtok($s, "\n") ?: '';
        $sep = ';';
        $best = -1;
        foreach (["\t", ';', ',', '|'] as $d) {
            $n = substr_count($first, $d);
            if ($n > $best) {
                [$sep, $best] = [$d, $n];
            }
        }
        $out = [];
        $h = fopen('php://memory', 'r+');
        fwrite($h, $s);
        rewind($h);
        while (($r = fgetcsv($h, 0, $sep, '"', '')) !== false) {
            $out[] = array_map(static fn($x) => trim((string) $x), $r);
        }
        fclose($h);
        return $out;
    }

    public static function readXlsx(string $path): array
    {
        $z = new \ZipArchive();
        if ($z->open($path) !== true) {
            throw new \RuntimeException('Το αρχείο Excel δεν ανοίγει.');
        }
        $shared = [];
        if (($ss = $z->getFromName('xl/sharedStrings.xml')) !== false) {
            $x = @simplexml_load_string($ss);
            foreach ($x ? $x->si : [] as $si) {
                $t = '';
                if (isset($si->t)) {
                    $t = (string) $si->t;
                }
                foreach ($si->r ?? [] as $run) {
                    $t .= (string) $run->t;
                }
                $shared[] = $t;
            }
        }
        // Πρώτο φύλλο του βιβλίου (μέσω workbook.xml.rels), αλλιώς sheet1
        $sheet = 'xl/worksheets/sheet1.xml';
        $wb = @simplexml_load_string((string) $z->getFromName('xl/workbook.xml'));
        $rels = @simplexml_load_string((string) $z->getFromName('xl/_rels/workbook.xml.rels'));
        if ($wb && $rels && isset($wb->sheets->sheet[0])) {
            $rid = (string) ($wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            foreach ($rels->Relationship as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $t = ltrim((string) $rel['Target'], '/');
                    $sheet = str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
                }
            }
        }
        $xml = $z->getFromName($sheet);
        $z->close();
        $x = $xml !== false ? @simplexml_load_string($xml) : false;
        if (!$x) {
            throw new \RuntimeException('Δεν βρέθηκε φύλλο στο αρχείο Excel.');
        }
        $out = [];
        foreach ($x->sheetData->row as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $col = self::colIndex(preg_replace('/\d+/', '', $ref) ?: 'A');
                $t = (string) $c['t'];
                $v = match ($t) {
                    's' => $shared[(int) $c->v] ?? '',
                    'inlineStr' => (string) ($c->is->t ?? ''),
                    default => (string) $c->v,
                };
                $cells[$col] = trim($v);
            }
            if ($cells) {
                $max = max(array_keys($cells));
                $out[] = array_map(static fn($i) => $cells[$i] ?? '', range(0, $max));
            }
        }
        return $out;
    }

    private static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    // ---------- Τιμές ----------

    /** «1.234,56» · «1234.56» · «€ 25,00» · «-3,5» → float ή null */
    public static function amount(string $s): ?float
    {
        $s = trim(str_replace(["\u{00A0}", ' ', '€', 'EUR', 'eur'], '', $s));
        if ($s === '' || !preg_match('/^-?[\d.,]+$/', $s)) {
            return null;
        }
        $lc = strrpos($s, ',');
        $ld = strrpos($s, '.');
        if ($lc !== false && $ld !== false) {
            $s = $lc > $ld ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
        } elseif ($lc !== false) {
            $s = substr_count($s, ',') === 1 && strlen($s) - $lc - 1 <= 2 ? str_replace(',', '.', $s) : str_replace(',', '', $s);
        } elseif ($ld !== false && substr_count($s, '.') > 1) {
            $s = str_replace('.', '', $s);
        }
        return is_numeric($s) ? round((float) $s, 2) : null;
    }

    /** Ημερομηνία κελιού (κείμενο ή αριθμός Excel) → Y-m-d */
    public static function date(string $s): ?string
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{5}(\.\d+)?$/', $s)) {
            return gmdate('Y-m-d', (int) round(((float) $s - 25569) * 86400));
        }
        $t = Tracking::time($s);
        return $t ? substr($t, 0, 10) : null;
    }

    public static function norm(string $n): string
    {
        return strtoupper(preg_replace('/[\s\-]/', '', trim($n)) ?? '');
    }

    // ---------- Αναγνώριση στηλών ----------

    /** Αριθμοί voucher της εταιρείας (κύριοι και δεμάτων) → id voucher. */
    private static function voucherIndex(): array
    {
        $idx = [];
        foreach (App::db()->all("SELECT id, number, parcel_numbers FROM vouchers WHERE tenant_id = {T} AND created_at >= ?", [date('Y-m-d', strtotime('-400 days'))]) as $v) {
            $idx[self::norm((string) $v['number'])] = (int) $v['id'];
            foreach ((array) (json_decode((string) $v['parcel_numbers'], true) ?: []) as $p) {
                $idx[self::norm((string) $p)] ??= (int) $v['id'];
            }
        }
        return $idx;
    }

    /**
     * Προτεινόμενη αντιστοίχιση: ποια στήλη έχει τα voucher (όσα ταιριάζουν με γνωστά), ποια το ποσό, ποια την ημερομηνία,
     * και αν η πρώτη γραμμή είναι επικεφαλίδες.
     * @return array{header:bool, number:?int, amount:?int, date:?int, cols:list<string>, matches:int}
     */
    public static function detect(array $rows): array
    {
        $idx = self::voucherIndex();
        $sample = array_slice($rows, 0, 300);
        $width = max(array_map('count', $sample));
        $hits = array_fill(0, $width, 0);
        $nums = array_fill(0, $width, 0);
        $dates = array_fill(0, $width, 0);
        foreach ($sample as $r) {
            foreach ($r as $i => $c) {
                if ($c === '') {
                    continue;
                }
                $hits[$i] += isset($idx[self::norm($c)]) ? 1 : 0;
                $nums[$i] += self::amount($c) !== null && preg_match('/[.,]\d{1,2}$|^\d{1,4}$/', $c) ? 1 : 0;
                $dates[$i] += preg_match('#^\d{1,2}[/.-]\d{1,2}[/.-]\d{2,4}|^\d{4}-\d{2}-\d{2}#', $c) ? 1 : 0;
            }
        }
        $head = $rows[0];
        $hdr = static fn(string $re) => (static function () use ($head, $re): ?int {
            foreach ($head as $i => $h) {
                if (preg_match($re, mb_strtolower($h))) {
                    return $i;
                }
            }
            return null;
        })();
        $isHeader = (bool) array_filter($head, static fn($h) => $h !== '' && self::amount($h) === null && !isset($idx[self::norm($h)]));
        $number = max($hits) > 0 ? array_search(max($hits), $hits, true) : $hdr('/voucher|αποστολ|αρ\.?\s*απ|tracking|awb|parcel|δέμα|δεμα|συστημ/u');
        $amount = $hdr('/αντικατ|cod|ποσ[οό]|amount|αξία|αξια|πληρωτ/u');
        if ($amount === null || $amount === $number) {
            $cand = $nums;
            if ($number !== null) {
                $cand[$number] = -1;
            }
            $amount = max($cand) > 0 ? array_search(max($cand), $cand, true) : null;
        }
        $date = $hdr('/ημερ|date|απόδοσ|αποδοσ|πληρωμ/u');
        if ($date === null && max($dates) > 0) {
            $date = array_search(max($dates), $dates, true);
        }
        $cols = [];
        for ($i = 0; $i < $width; $i++) {
            $cols[] = ($isHeader && ($head[$i] ?? '') !== '' ? $head[$i] : 'Στήλη ' . chr(65 + $i % 26)) . (isset($rows[1][$i]) && $rows[1][$i] !== '' ? ' — π.χ. ' . mb_substr($rows[1][$i], 0, 24) : '');
        }
        return ['header' => $isHeader, 'number' => $number === false ? null : $number, 'amount' => $amount === false ? null : $amount,
            'date' => $date === false ? null : $date, 'cols' => $cols, 'matches' => max($hits ?: [0])];
    }

    // ---------- Συμφωνία ----------

    /**
     * Ταίριασμα γραμμών χωρίς αποθήκευση (για προεπισκόπηση) ή με αποθήκευση ($save).
     * @return array{lines:list<array>, sum:array}
     */
    public static function match(array $rows, array $map, bool $save = false, array $meta = []): array
    {
        $db = App::db();
        $idx = self::voucherIndex();
        $nCol = (int) $map['number'];
        $aCol = (int) $map['amount'];
        $dCol = isset($map['date']) && $map['date'] !== '' && $map['date'] !== null ? (int) $map['date'] : null;
        $paidDefault = $meta['paid_on'] ?? null;
        $lines = [];
        $seen = [];
        foreach ($rows as $i => $r) {
            if ($i === 0 && !empty($map['header'])) {
                continue;
            }
            $num = trim((string) ($r[$nCol] ?? ''));
            $amt = self::amount((string) ($r[$aCol] ?? ''));
            if ($num === '' || $amt === null) {
                continue;   // σύνολα, κενές γραμμές, υποσέλιδα
            }
            $lines[] = ['row_no' => $i + 1, 'number' => $num, 'amount' => $amt, 'paid_on' => ($dCol !== null ? self::date((string) ($r[$dCol] ?? '')) : null) ?? $paidDefault,
                'voucher_id' => $idx[self::norm($num)] ?? null];
        }
        $ids = array_values(array_unique(array_filter(array_column($lines, 'voucher_id'))));
        $vs = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($db->all('SELECT v.id, v.findoc, v.number, v.cod, v.cod_paid, v.cod_import, v.carrier, o.fincode, o.customer_name FROM vouchers v
                    LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = v.findoc WHERE v.tenant_id = {T} AND v.id IN (' . implode(',', array_map('intval', $chunk)) . ')') as $v) {
                $vs[(int) $v['id']] = $v;
            }
        }
        $sum = ['lines' => 0, 'ok' => 0, 'diff' => 0, 'unknown' => 0, 'dup' => 0, 'nocod' => 0, 'total' => 0.0, 'expected' => 0.0, 'delta' => 0.0];
        foreach ($lines as &$l) {
            $v = $l['voucher_id'] ? ($vs[$l['voucher_id']] ?? null) : null;
            $l['expected'] = $v ? round((float) $v['cod'], 2) : null;
            $l['findoc'] = $v['findoc'] ?? null;
            $l['fincode'] = $v['fincode'] ?? null;
            $l['customer'] = $v['customer_name'] ?? null;
            $key = $l['voucher_id'] ?? 'n:' . self::norm($l['number']);
            $l['result'] = match (true) {
                $v === null => 'unknown',
                isset($seen[$key]) || ($v['cod_import'] !== null && (float) $v['cod_paid'] > 0) => 'dup',
                (float) $v['cod'] <= 0 => 'nocod',
                abs($l['amount'] - (float) $v['cod']) < 0.01 => 'ok',
                default => 'diff',
            };
            $seen[$key] = true;
            $sum['lines']++;
            $sum[$l['result']]++;
            $sum['total'] += $l['amount'];
            if ($l['result'] !== 'dup' && $l['expected'] !== null) {
                $sum['expected'] += $l['expected'];
                $sum['delta'] += $l['amount'] - $l['expected'];
            }
        }
        unset($l);
        $sum['total'] = round($sum['total'], 2);
        $sum['expected'] = round($sum['expected'], 2);
        $sum['delta'] = round($sum['delta'], 2);
        if (!$lines) {
            throw new \RuntimeException('Δεν βρέθηκε καμία γραμμή με αριθμό voucher και ποσό στις στήλες που επιλέξατε.');
        }
        if ($save) {
            $sum['import_id'] = $db->tx(function () use ($db, $lines, $sum, $meta) {
                $id = $db->insert('cod_imports', ['carrier' => $meta['carrier'] ?? null, 'filename' => mb_substr((string) ($meta['filename'] ?? ''), 0, 200),
                    'paid_on' => $meta['paid_on'] ?? null, 'n_lines' => $sum['lines'], 'n_ok' => $sum['ok'], 'total' => $sum['total'], 'diff' => $sum['delta'],
                    'note' => ($meta['note'] ?? '') !== '' ? mb_substr((string) $meta['note'], 0, 250) : null, 'created_by' => Auth::id(), 'created_at' => now()]);
                foreach ($lines as $l) {
                    $db->insert('cod_lines', ['import_id' => $id, 'row_no' => $l['row_no'], 'number' => mb_substr($l['number'], 0, 60), 'amount' => $l['amount'],
                        'paid_on' => $l['paid_on'], 'voucher_id' => $l['voucher_id'], 'findoc' => $l['findoc'], 'expected' => $l['expected'], 'result' => $l['result']]);
                    if ($l['voucher_id'] && $l['result'] !== 'dup') {
                        $db->pdo->prepare('UPDATE vouchers SET cod_paid = COALESCE(cod_paid, 0) + ?, cod_paid_on = ?, cod_import = ? WHERE tenant_id = ? AND id = ?')
                            ->execute([$l['amount'], $l['paid_on'] ?? date('Y-m-d'), $id, \App\Core\Tenant::id(), $l['voucher_id']]);
                    }
                }
                return $id;
            });
            \App\Core\Audit::log('cod.import', (string) $sum['import_id'], $sum + ['file' => $meta['filename'] ?? null],
                'Συμφωνία αντικαταβολών: ' . $sum['lines'] . ' γραμμές, ' . number_format($sum['total'], 2, ',', '.') . ' €, διαφορές ' . ($sum['diff'] + $sum['unknown'] + $sum['nocod']), 'info', 'shipping');
        }
        return ['lines' => $lines, 'sum' => $sum];
    }

    /** Τακτοποίηση γραμμής διαφοράς με σημείωση. */
    public static function fix(int $lineId, string $note): void
    {
        $note = trim($note);
        if ($note === '') {
            throw new \RuntimeException('Γράψτε τι έγινε (π.χ. «η ACS θα αποδώσει τη διαφορά στην επόμενη πληρωμή»).');
        }
        $db = App::db();
        $l = $db->one('SELECT * FROM cod_lines WHERE tenant_id = {T} AND id = ?', [$lineId]) ?? throw new \RuntimeException('Η γραμμή δεν βρέθηκε.');
        $db->update('cod_lines', ['result' => 'fixed', 'note' => mb_substr($note, 0, 250)], 'id = ?', [$lineId]);
        \App\Core\Audit::log('cod.fix', (string) $l['number'], ['from' => $l['result'], 'amount' => $l['amount'], 'expected' => $l['expected'], 'note' => $note],
            'Τακτοποίηση αντικαταβολής ' . $l['number'] . ': ' . $note, 'info', 'shipping');
    }

    // ---------- Οθόνη ----------

    /** Αντικαταβολές που δεν έχουν αποδοθεί ακόμη (ανά voucher). */
    public static function pending(?string $carrier = null, ?int $now = null): array
    {
        $now ??= time();
        $p = [];
        $sql = "SELECT v.id, v.findoc, v.number, v.carrier, v.cod, v.source, v.created_at, v.delivered_at, v.track_status, o.fincode, o.customer_name
                  FROM vouchers v LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = v.findoc
                 WHERE v.tenant_id = {T} AND v.status = 'active' AND v.cod > 0 AND v.cod_paid IS NULL
                   AND (v.track_status IS NULL OR v.track_status NOT IN ('returned', 'cancelled'))";
        if ($carrier) {
            $sql .= ' AND v.carrier = ?';
            $p[] = $carrier;
        }
        $rows = App::db()->all($sql . ' ORDER BY COALESCE(v.delivered_at, v.created_at) LIMIT 2000', $p);
        $limit = self::config()['days'];
        foreach ($rows as &$r) {
            $from = strtotime((string) ($r['delivered_at'] ?: $r['created_at'])) ?: $now;
            $r['age'] = max(0, (int) floor(($now - $from) / 86400));
            $r['late'] = $r['delivered_at'] !== null ? $r['age'] > $limit : $r['age'] > $limit + 5;
        }
        unset($r);
        return $rows;
    }

    /** Σύνοψη ανά μεταφορέα: εκκρεμή ποσά, καθυστερημένα, διαφορές. */
    public static function summary(?int $now = null): array
    {
        $out = [];
        foreach (self::pending(null, $now) as $r) {
            $c = $r['carrier'];
            $out[$c] ??= ['carrier' => $c, 'n' => 0, 'amount' => 0.0, 'late' => 0, 'late_amount' => 0.0, 'delivered' => 0];
            $out[$c]['n']++;
            $out[$c]['amount'] += (float) $r['cod'];
            $out[$c]['delivered'] += $r['delivered_at'] !== null ? 1 : 0;
            if ($r['late']) {
                $out[$c]['late']++;
                $out[$c]['late_amount'] += (float) $r['cod'];
            }
        }
        foreach (App::db()->all("SELECT i.carrier, COUNT(*) n, SUM(l.amount - COALESCE(l.expected, 0)) d FROM cod_lines l JOIN cod_imports i ON i.tenant_id = {T} AND i.id = l.import_id
                  WHERE l.tenant_id = {T} AND l.result IN ('diff', 'unknown', 'nocod') GROUP BY i.carrier") as $d) {
            $c = (string) ($d['carrier'] ?? '');
            $out[$c] ??= ['carrier' => $c, 'n' => 0, 'amount' => 0.0, 'late' => 0, 'late_amount' => 0.0, 'delivered' => 0];
            $out[$c]['diffs'] = (int) $d['n'];
        }
        uasort($out, static fn($a, $b) => $b['amount'] <=> $a['amount']);
        return array_values($out);
    }

    public static function openDiffs(): array
    {
        return App::db()->all("SELECT l.*, i.carrier, i.filename, i.created_at AS imported_at, o.fincode, o.customer_name FROM cod_lines l
              JOIN cod_imports i ON i.tenant_id = {T} AND i.id = l.import_id
              LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
             WHERE l.tenant_id = {T} AND l.result IN ('diff', 'unknown', 'nocod', 'dup') ORDER BY l.id DESC LIMIT 1000");
    }

    public static function imports(int $limit = 50): array
    {
        return App::db()->all('SELECT i.*, u.name AS user_name FROM cod_imports i LEFT JOIN users u ON u.tenant_id = {T} AND u.id = i.created_by
             WHERE i.tenant_id = {T} ORDER BY i.id DESC LIMIT ' . max(1, $limit));
    }
}
