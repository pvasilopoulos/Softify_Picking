<?php
declare(strict_types=1);

namespace App\Services;

use App\Carriers\Carriers;
use App\Core\App;

/**
 * Αναφορές αντικαταβολών: φίλτρα (περίοδος, μεταφορέας, αναζήτηση, ποσά, κατάσταση, ηλικία), ταξινόμηση,
 * ηλικία οφειλών, αποδόσεις με χρόνο πληρωμής ανά μεταφορέα, εξαγωγή CSV του ίδιου αποτελέσματος.
 */
final class CodReport
{
    public const PRESETS = ['7' => '7 ημέρες', '30' => '30 ημέρες', '90' => '90 ημέρες', 'month' => 'Αυτός ο μήνας', 'prev' => 'Προηγ. μήνας', 'year' => 'Φέτος', 'all' => 'Όλα'];
    /** Ηλικία οφειλής σε ημέρες από την παράδοση (ή την αποστολή αν δεν παραδόθηκε). */
    public const AGES = ['0-7' => [0, 7, '0–7 ημ.'], '8-14' => [8, 14, '8–14 ημ.'], '15-30' => [15, 30, '15–30 ημ.'], '31+' => [31, null, '31+ ημ.']];
    public const STATES = [
        'pending' => ['' => 'Όλες', 'delivered' => 'Παραδόθηκαν', 'transit' => 'Σε μεταφορά', 'late' => 'Σε καθυστέρηση', 'ontime' => 'Εντός προθεσμίας'],
        'paid' => ['' => 'Όλες', 'diff' => 'Με διαφορά ποσού', 'exact' => 'Ακριβές ποσό'],
    ];
    public const SORTS = [
        'pending' => ['age' => 'Ημέρες', 'cod' => 'Ποσό', 'created' => 'Αποστολή', 'delivered' => 'Παράδοση', 'carrier' => 'Μεταφορέας'],
        'paid' => ['paid_on' => 'Απόδοση', 'cod' => 'Ποσό', 'delta' => 'Διαφορά', 'days' => 'Ημέρες πληρωμής', 'carrier' => 'Μεταφορέας'],
    ];
    public const LIMIT = 5000;

    /** Καθαρά φίλτρα από τα δεδομένα της φόρμας (GET). */
    public static function filters(array $in, string $tab, ?int $now = null): array
    {
        $s = static fn(string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $date = static fn(string $v): ?string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
        $num = static function (string $v): ?float {
            $v = str_replace([' ', '€'], '', $v);
            $v = str_contains($v, ',') ? str_replace(['.', ','], ['', '.'], $v) : $v;
            return is_numeric($v) ? round((float) $v, 2) : null;
        };
        $p = $s('p');
        $from = $date($s('from'));
        $to = $date($s('to'));
        if ($from === null && $to === null) {
            $p = isset(self::PRESETS[$p]) ? $p : ($tab === 'pending' ? 'all' : '30');
            [$from, $to] = self::range($p, $now);
        } else {
            $p = 'custom';
            if ($from && $to && $from > $to) {
                [$from, $to] = [$to, $from];
            }
        }
        $sort = ltrim($s('sort'), '-');
        $sorts = self::SORTS[$tab] ?? [];
        return [
            'tab' => $tab, 'p' => $p, 'from' => $from, 'to' => $to,
            'carrier' => preg_match('/^[\w:.\-]{1,20}$/u', $s('carrier')) ? $s('carrier') : null,
            'q' => mb_substr($s('q'), 0, 60),
            'min' => $num($s('min')), 'max' => $num($s('max')),
            'state' => isset(self::STATES[$tab][$s('state')]) ? $s('state') : '',
            'age' => isset(self::AGES[$s('age')]) ? $s('age') : '',
            'result' => isset(CodRecon::RESULTS[$s('result')]) ? $s('result') : '',
            'sort' => isset($sorts[$sort]) ? $sort : (string) array_key_first($sorts ?: ['' => '']),
            'dir' => str_starts_with($s('sort'), '-') || ($s('sort') === '' && $tab === 'pending') || ($s('sort') === '' && $tab === 'paid') ? 'desc' : 'asc',
        ];
    }

    /** Ημερομηνίες έτοιμης περιόδου. @return array{0:?string,1:?string} */
    public static function range(string $p, ?int $now = null): array
    {
        $now ??= time();
        $d = static fn(int $t): string => date('Y-m-d', $t);
        return match ($p) {
            '7' => [$d(strtotime('-6 days', $now)), $d($now)],
            '30' => [$d(strtotime('-29 days', $now)), $d($now)],
            '90' => [$d(strtotime('-89 days', $now)), $d($now)],
            'month' => [date('Y-m-01', $now), $d($now)],
            'prev' => [date('Y-m-01', strtotime('first day of last month', $now)), date('Y-m-t', strtotime('first day of last month', $now))],
            'year' => [date('Y-01-01', $now), $d($now)],
            default => [null, null],
        };
    }

    /** Παράμετροι URL των φίλτρων (για συνδέσμους, ταξινόμηση, εξαγωγή). */
    public static function query(array $f, array $over = []): string
    {
        $q = [
            'tab' => $f['tab'], 'p' => $f['p'] === 'custom' ? null : $f['p'], 'from' => $f['p'] === 'custom' ? $f['from'] : null, 'to' => $f['p'] === 'custom' ? $f['to'] : null,
            'carrier' => $f['carrier'], 'q' => $f['q'], 'min' => $f['min'], 'max' => $f['max'], 'state' => $f['state'], 'age' => $f['age'], 'result' => $f['result'],
            'sort' => $f['sort'] ? ($f['dir'] === 'desc' ? '-' : '') . $f['sort'] : null,
        ];
        $q = array_merge($q, $over);
        return http_build_query(array_filter($q, static fn($v) => $v !== null && $v !== ''));
    }

    /** Πόσα φίλτρα (πέρα από την καρτέλα και την ταξινόμηση) είναι ενεργά. */
    public static function active(array $f): int
    {
        $def = $f['tab'] === 'pending' ? 'all' : '30';
        return (int) ($f['p'] !== $def) + (int) (bool) $f['carrier'] + (int) ($f['q'] !== '') + (int) ($f['min'] !== null) + (int) ($f['max'] !== null)
            + (int) ($f['state'] !== '') + (int) ($f['age'] !== '') + (int) ($f['result'] !== '');
    }

    private static function inRange(?string $value, array $f): bool
    {
        $day = $value ? substr($value, 0, 10) : null;
        return !(($f['from'] && (!$day || $day < $f['from'])) || ($f['to'] && (!$day || $day > $f['to'])));
    }

    private static function hit(array $r, string $q): bool
    {
        if ($q === '') {
            return true;
        }
        $n = mb_strtolower($q);
        foreach (['number', 'fincode', 'customer_name', 'findoc'] as $k) {
            if (isset($r[$k]) && str_contains(mb_strtolower((string) $r[$k]), $n)) {
                return true;
            }
        }
        return false;
    }

    private static function amountOk(float $v, array $f): bool
    {
        return !(($f['min'] !== null && $v < $f['min']) || ($f['max'] !== null && $v > $f['max']));
    }

    private static function sort(array $rows, array $f, array $keys): array
    {
        $k = $keys[$f['sort']] ?? null;
        if ($k === null) {
            return $rows;
        }
        usort($rows, static function ($a, $b) use ($k, $f) {
            $c = is_numeric($a[$k] ?? null) && is_numeric($b[$k] ?? null) ? (float) $a[$k] <=> (float) $b[$k] : strcmp((string) ($a[$k] ?? ''), (string) ($b[$k] ?? ''));
            return $f['dir'] === 'desc' ? -$c : $c;
        });
        return $rows;
    }

    public static function ageKey(int $days): string
    {
        foreach (self::AGES as $k => [$lo, $hi]) {
            if ($days >= $lo && ($hi === null || $days <= $hi)) {
                return $k;
            }
        }
        return '31+';
    }

    // ---------------------------------------------------------------- Εκκρεμούν

    /** Εκκρεμείς αντικαταβολές με τα φίλτρα· η περίοδος αφορά την ημερομηνία αποστολής. */
    public static function pending(array $f, ?int $now = null): array
    {
        $out = [];
        foreach (CodRecon::pending($f['carrier'], $now) as $r) {
            $r['age_key'] = self::ageKey((int) $r['age']);
            $ok = self::inRange($r['created_at'], $f) && self::hit($r, $f['q']) && self::amountOk((float) $r['cod'], $f)
                && ($f['age'] === '' || $r['age_key'] === $f['age'])
                && match ($f['state']) {
                    'delivered' => $r['delivered_at'] !== null,
                    'transit' => $r['delivered_at'] === null,
                    'late' => (bool) $r['late'],
                    'ontime' => !$r['late'],
                    default => true,
                };
            if ($ok) {
                $out[] = $r;
            }
        }
        return self::sort($out, $f, ['age' => 'age', 'cod' => 'cod', 'created' => 'created_at', 'delivered' => 'delivered_at', 'carrier' => 'carrier']);
    }

    /** Ηλικία οφειλών: πλήθος και ποσό ανά διάστημα (για τη μπάρα, χωρίς το φίλτρο ηλικίας). */
    public static function aging(array $f, ?int $now = null): array
    {
        $out = array_map(static fn($a) => ['label' => $a[2], 'n' => 0, 'amount' => 0.0], self::AGES);
        foreach (self::pending(['age' => ''] + $f, $now) as $r) {
            $out[$r['age_key']]['n']++;
            $out[$r['age_key']]['amount'] += (float) $r['cod'];
        }
        return $out;
    }

    // ---------------------------------------------------------------- Αποδόθηκαν

    /** Αντικαταβολές που αποδόθηκαν· η περίοδος αφορά την ημερομηνία απόδοσης. */
    public static function paid(array $f): array
    {
        $p = [];
        $sql = "SELECT v.id, v.findoc, v.number, v.carrier, v.cod, v.cod_paid, v.cod_paid_on, v.cod_import, v.created_at, v.delivered_at, o.fincode, o.customer_name
                  FROM vouchers v LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = v.findoc
                 WHERE v.tenant_id = {T} AND v.cod > 0 AND v.cod_paid IS NOT NULL";
        if ($f['carrier']) {
            $sql .= ' AND v.carrier = ?';
            $p[] = $f['carrier'];
        }
        if ($f['from']) {
            $sql .= ' AND v.cod_paid_on >= ?';
            $p[] = $f['from'];
        }
        if ($f['to']) {
            $sql .= ' AND v.cod_paid_on <= ?';
            $p[] = $f['to'];
        }
        $out = [];
        foreach (App::db()->all($sql . ' ORDER BY v.cod_paid_on DESC, v.id DESC LIMIT ' . self::LIMIT, $p) as $r) {
            $r['delta'] = round((float) $r['cod_paid'] - (float) $r['cod'], 2);
            $base = strtotime((string) ($r['delivered_at'] ?: $r['created_at']));
            $paid = $r['cod_paid_on'] ? strtotime((string) $r['cod_paid_on']) : false;
            $r['days'] = $base && $paid ? max(0, (int) round(($paid - strtotime(date('Y-m-d', $base))) / 86400)) : null;
            $ok = self::hit($r, $f['q']) && self::amountOk((float) $r['cod'], $f)
                && match ($f['state']) { 'diff' => abs($r['delta']) >= 0.01, 'exact' => abs($r['delta']) < 0.01, default => true };
            if ($ok) {
                $out[] = $r;
            }
        }
        return self::sort($out, $f, ['paid_on' => 'cod_paid_on', 'cod' => 'cod', 'delta' => 'delta', 'days' => 'days', 'carrier' => 'carrier']);
    }

    /** Αποδόσεις ανά μεταφορέα: πλήθος, ποσά, διαφορά, μέσος και μέγιστος χρόνος πληρωμής από την παράδοση. */
    public static function paidByCarrier(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $c = (string) $r['carrier'];
            $out[$c] ??= ['carrier' => $c, 'n' => 0, 'cod' => 0.0, 'paid' => 0.0, 'delta' => 0.0, 'days' => [], 'diffs' => 0];
            $out[$c]['n']++;
            $out[$c]['cod'] += (float) $r['cod'];
            $out[$c]['paid'] += (float) $r['cod_paid'];
            $out[$c]['delta'] += $r['delta'];
            $out[$c]['diffs'] += abs($r['delta']) >= 0.01 ? 1 : 0;
            if ($r['days'] !== null) {
                $out[$c]['days'][] = $r['days'];
            }
        }
        foreach ($out as &$o) {
            $o['avg_days'] = $o['days'] ? round(array_sum($o['days']) / count($o['days']), 1) : null;
            $o['max_days'] = $o['days'] ? max($o['days']) : null;
            unset($o['days']);
        }
        unset($o);
        uasort($out, static fn($a, $b) => $b['paid'] <=> $a['paid']);
        return array_values($out);
    }

    /** Αποδόσεις ανά ημέρα (για το διάγραμμα της περιόδου). */
    public static function paidByDay(array $rows, ?string $from = null, ?string $to = null): array
    {
        $out = [];
        // Συνεχής άξονας ημερών για περιόδους έως 3 μηνών (οι ημέρες χωρίς απόδοση με μηδέν)
        if ($from && $to && (strtotime($to) - strtotime($from)) / 86400 <= 92) {
            for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
                $out[date('Y-m-d', $t)] = 0.0;
            }
        }
        foreach ($rows as $r) {
            $d = (string) $r['cod_paid_on'];
            $out[$d] = ($out[$d] ?? 0.0) + (float) $r['cod_paid'];
        }
        ksort($out);
        return $out;
    }

    // ---------------------------------------------------------------- Διαφορές, εισαγωγές

    public static function diffs(array $f): array
    {
        $out = array_values(array_filter(CodRecon::openDiffs(), static fn($d) => (!$f['carrier'] || $d['carrier'] === $f['carrier'])
            && ($f['result'] === '' || $d['result'] === $f['result']) && self::inRange($d['imported_at'], $f) && self::hit($d, $f['q'])
            && self::amountOk((float) $d['amount'], $f)));
        foreach ($out as &$d) {
            $d['delta'] = $d['result'] === 'dup' ? 0.0 : round((float) $d['amount'] - (float) ($d['expected'] ?? 0), 2);
        }
        return $out;
    }

    public static function imports(array $f): array
    {
        $p = [];
        $sql = 'SELECT i.*, u.name AS user_name FROM cod_imports i LEFT JOIN users u ON u.tenant_id = {T} AND u.id = i.created_by WHERE i.tenant_id = {T}';
        if ($f['carrier']) {
            $sql .= ' AND i.carrier = ?';
            $p[] = $f['carrier'];
        }
        if ($f['from']) {
            $sql .= ' AND i.created_at >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to']) {
            $sql .= ' AND i.created_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        $rows = App::db()->all($sql . ' ORDER BY i.id DESC LIMIT 500', $p);
        return array_values(array_filter($rows, static fn($i) => ($f['q'] === '' || str_contains(mb_strtolower((string) $i['filename']), mb_strtolower($f['q']))) && self::amountOk((float) $i['total'], $f)));
    }

    /** Μεταφορείς που εμφανίζονται στις αντικαταβολές (για το φίλτρο). */
    public static function carriers(): array
    {
        $out = [];
        foreach (App::db()->column('SELECT DISTINCT carrier FROM vouchers WHERE tenant_id = {T} AND cod > 0 ORDER BY carrier') as $c) {
            $out[(string) $c] = Carriers::name((string) $c);
        }
        asort($out);
        return $out;
    }

    // ---------------------------------------------------------------- Εξαγωγή

    /** Γραμμές CSV της καρτέλας με τα ίδια φίλτρα. @return array{0:string,1:list<string>,2:list<list<string>>} όνομα αρχείου, κεφαλίδες, γραμμές */
    public static function export(array $f): array
    {
        $m = static fn($v) => number_format((float) $v, 2, ',', '');
        $d = static fn($v) => $v ? date('d/m/Y', strtotime((string) $v)) : '';
        return match ($f['tab']) {
            'paid' => ['apodoseis', ['Voucher', 'Μεταφορέας', 'Παραγγελία', 'Πελάτης', 'Αντικαταβολή', 'Αποδόθηκαν', 'Διαφορά', 'Αποστολή', 'Παράδοση', 'Απόδοση', 'Ημέρες πληρωμής'],
                array_map(static fn($r) => [$r['number'], Carriers::name((string) $r['carrier']), $r['fincode'], $r['customer_name'], $m($r['cod']), $m($r['cod_paid']), $m($r['delta']),
                    $d($r['created_at']), $d($r['delivered_at']), $d($r['cod_paid_on']), (string) ($r['days'] ?? '')], self::paid($f))],
            'diffs' => ['diafores', ['Voucher', 'Παραγγελία', 'Πελάτης', 'Αποτέλεσμα', 'Αποδόθηκαν', 'Αναμένονταν', 'Διαφορά', 'Μεταφορέας', 'Αρχείο', 'Εισαγωγή'],
                array_map(static fn($r) => [$r['number'], $r['fincode'], $r['customer_name'], CodRecon::RESULTS[$r['result']][0] ?? $r['result'], $m($r['amount']),
                    $r['expected'] !== null ? $m($r['expected']) : '', $m($r['delta']), Carriers::name((string) $r['carrier']), $r['filename'], $d($r['imported_at'])], self::diffs($f))],
            'imports' => ['eisagoges', ['#', 'Ημερομηνία', 'Μεταφορέας', 'Αρχείο', 'Γραμμές', 'Συμφωνούν', 'Σύνολο', 'Διαφορά', 'Από'],
                array_map(static fn($r) => [(string) $r['id'], $d($r['created_at']), $r['carrier'] ? Carriers::name((string) $r['carrier']) : '', $r['filename'], (string) $r['n_lines'],
                    (string) $r['n_ok'], $m($r['total']), $m($r['diff']), $r['user_name']], self::imports($f))],
            default => ['ekkremeis', ['Voucher', 'Μεταφορέας', 'Παραγγελία', 'Πελάτης', 'Ποσό', 'Αποστολή', 'Παράδοση', 'Ημέρες', 'Ηλικία', 'Καθυστέρηση'],
                array_map(static fn($r) => [$r['number'], Carriers::name((string) $r['carrier']), $r['fincode'], $r['customer_name'], $m($r['cod']), $d($r['created_at']),
                    $d($r['delivered_at']), (string) $r['age'], self::AGES[$r['age_key']][2], $r['late'] ? 'ναι' : ''], self::pending($f))],
        };
    }
}
