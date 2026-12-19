<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Δυναμική σύνθεση του payload μετασχηματισμού (Ρυθμίσεις → Παραστατικά → Σύνθεση payload).
 *
 * Κανόνες: «πίνακας.πεδίο = τιμή». Η τιμή είναι σταθερά ή πρότυπο με μεταβλητές {ΟΜΑΔΑ.ΠΕΔΙΟ}:
 *   {ORDER.FINCODE}, {CUSTOMER.NAME}, {SHIPPING.VOUCHER}, {PICKING.BATCH}, {TOTALS.QTY}, {LINE.SKU} (μόνο σε ITELINES),
 *   {DB.<στήλη παραγγελίας>} για οποιαδήποτε στήλη του πίνακα orders, {NOW}, {TODAY}.
 * Αν η τιμή είναι μόνο μία μεταβλητή, κρατά τον τύπο της (αριθμός / κείμενο)· αλλιώς γίνεται κείμενο.
 * Τύπος: auto / string / int / float / bool / remove (αφαιρεί το πεδίο). «Μόνο αν δεν είναι κενό»: παραλείπεται όταν βγει κενό.
 */
final class PayloadMap
{
    public const TYPES = ['auto' => 'Αυτόματο', 'string' => 'Κείμενο', 'int' => 'Ακέραιος', 'float' => 'Δεκαδικός', 'bool' => 'Ναι/Όχι (1/0)', 'remove' => 'Αφαίρεση πεδίου'];
    public const LINE_BASE = ['MTRL', 'QTY1', 'FINDOCS', 'MTRLINESS'];
    public const LINE_ALL = ['MTRL', 'QTY1', 'FINDOCS', 'MTRLINESS', 'LINENUM', 'PRICE', 'LINEVAL', 'SKU', 'BARCODE', 'CODE', 'NAME', 'COLOR', 'SIZE', 'CATEGORY', 'BIN',
        'MTRDIM1', 'MTRDIM2', 'MTRDIM3', 'QTY_ORDERED', 'QTY_OPEN', 'QTY_PICKED', 'QTY_CHECKED', 'QTY_SHORT', 'IMAGE_URL'];

    /** Μεταβλητές για τη βοήθεια / παλέτα της οθόνης. */
    public const VARS = [
        'Παραγγελία' => ['ORDER.FINDOC', 'ORDER.FINCODE', 'ORDER.SERIES', 'ORDER.TRNDATE', 'ORDER.PAYMENT', 'ORDER.COMMENTS', 'ORDER.TOTAL', 'ORDER.PRIORITY'],
        'Πελάτης'    => ['CUSTOMER.TRDR', 'CUSTOMER.CODE', 'CUSTOMER.NAME', 'CUSTOMER.PHONE', 'CUSTOMER.EMAIL'],
        'Αποστολή'   => ['SHIPPING.CARRIER', 'SHIPPING.COURIER_CODE', 'SHIPPING.COURIER_NAME', 'SHIPPING.SHIPMENT_ID', 'SHIPPING.VOUCHER', 'SHIPPING.PARCELS', 'SHIPPING.WEIGHT', 'SHIPPING.COD_AMOUNT', 'SHIPPING.ADDRESS', 'SHIPPING.CITY', 'SHIPPING.ZIP', 'SHIPPING.LOCKER_ID'],
        'Picking'    => ['PICKING.BATCH', 'PICKING.TOTE', 'PICKING.PICKER', 'PICKING.EXECUTED_BY', 'PICKING.EXECUTED_AT'],
        'Σύνολα'     => ['TOTALS.LINES', 'TOTALS.QTY', 'TOTALS.VALUE', 'TOTALS.QTY_SHORT'],
        'Γραμμή'     => ['LINE.MTRL', 'LINE.QTY1', 'LINE.SKU', 'LINE.BARCODE', 'LINE.NAME', 'LINE.COLOR', 'LINE.SIZE', 'LINE.BIN', 'LINE.PRICE', 'LINE.LINEVAL', 'LINE.QTY_SHORT'],
        'Άλλα'       => ['NOW', 'TODAY', 'DB.<στήλη>'],
    ];

    /** @return array{rules:list<array>, lines:string, line_fields:list<string>, softify:bool} */
    public static function config(): array
    {
        $c = (array) (App::config('soft1.payload') ?? []);
        $lines = in_array($c['lines'] ?? '', ['standard', 'all', 'custom'], true) ? $c['lines'] : 'standard';
        return [
            'rules' => array_values(array_filter((array) ($c['rules'] ?? []), static fn($r) => is_array($r) && ($r['field'] ?? '') !== '')),
            'lines' => $lines,
            'line_fields' => array_values(array_intersect(self::LINE_ALL, (array) ($c['line_fields'] ?? []))),
            'softify' => (bool) ($c['softify'] ?? true),
        ];
    }

    /** Από τη φόρμα: pm[rules][i][sec|field|value|type|skip], pm[lines], pm[line_fields][], pm[softify]. */
    public static function fromInput(array $in): array
    {
        $rules = [];
        foreach ((array) ($in['rules'] ?? []) as $r) {
            $field = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($r['field'] ?? '')));
            $sec = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($r['sec'] ?? 'SALDOC'))) ?: 'SALDOC';
            if ($field === '' || !empty($r['delete'])) {
                continue;
            }
            $rules[] = ['sec' => $sec, 'field' => $field, 'value' => mb_substr((string) ($r['value'] ?? ''), 0, 300),
                'type' => array_key_exists((string) ($r['type'] ?? ''), self::TYPES) ? (string) $r['type'] : 'auto', 'skip' => !empty($r['skip'])];
        }
        $lines = in_array($in['lines'] ?? '', ['standard', 'all', 'custom'], true) ? (string) $in['lines'] : 'standard';
        return ['rules' => array_slice($rules, 0, 60), 'lines' => $lines,
            'line_fields' => array_values(array_intersect(self::LINE_ALL, (array) ($in['line_fields'] ?? []))), 'softify' => !empty($in['softify'])];
    }

    /** Εφαρμογή των κανόνων στο payload που έφτιαξε το Execute::payload(). */
    public static function apply(array $data, array $o, ?array $cfg = null): array
    {
        if ($cfg === null && is_array(App::config('soft1.api_payloads'))) {
            return $data;   // οι κανόνες έχουν μεταφερθεί στη σύνθεση ανά κλήση (ApiPayload)
        }
        $cfg = $cfg ?? self::config();
        $ctx = self::context($data, $o);
        foreach ($cfg['rules'] as $r) {
            if ($r['sec'] === 'ITELINES') {
                foreach ($data['ITELINES'] as $i => $line) {
                    $data['ITELINES'][$i] = self::set($line, $r, $ctx + self::flat(['LINE' => $line]));
                }
            } elseif ($r['sec'] !== 'SOFTIFY') {
                // «SALDOC» = η κεφαλίδα του παραστατικού, όποιο κι αν είναι το object (π.χ. RETAILDOC από κανόνα σειράς)
                $sec = $r['sec'] === 'SALDOC' && !isset($data['SALDOC']) ? (string) (array_key_first(array_diff_key($data, ['ITELINES' => 1, 'SOFTIFY' => 1])) ?? 'SALDOC') : $r['sec'];
                $row = (array) ($data[$sec][0] ?? []);
                $row = self::set($row, $r, $ctx);
                if ($row) {
                    $data[$sec] = [$row];
                } else {
                    unset($data[$sec]);
                }
            }
        }
        return $data;
    }

    /**
     * Τελικό σχήμα: πεδία γραμμών και μπλοκ SOFTIFY σύμφωνα με τη ρύθμιση.
     * $standard = τυπικό setData (χωρίς SOFTIFY· γραμμές βάσης + ό,τι ορίστηκε) ή custom web service.
     */
    public static function shape(array $data, bool $standard, ?array $cfg = null): array
    {
        $cfg = $cfg ?? self::config();
        $ruleLine = array_column(array_filter($cfg['rules'], static fn($r) => $r['sec'] === 'ITELINES' && $r['type'] !== 'remove'), 'field');
        $keep = match (true) {
            $standard && $cfg['lines'] !== 'custom' => self::LINE_BASE,
            $cfg['lines'] === 'custom' => array_merge(self::LINE_BASE, $cfg['line_fields']),
            $cfg['lines'] === 'standard' => self::LINE_BASE,
            default => null,   // all
        };
        if ($keep !== null && isset($data['ITELINES'])) {
            $keep = array_flip(array_merge($keep, $ruleLine));
            $data['ITELINES'] = array_map(static fn($l) => array_intersect_key((array) $l, $keep), $data['ITELINES']);
        }
        if ($standard || !$cfg['softify']) {
            unset($data['SOFTIFY']);
        }
        return $data;
    }

    private static function set(array $row, array $r, array $ctx): array
    {
        if ($r['type'] === 'remove') {
            unset($row[$r['field']]);
            return $row;
        }
        $v = self::render($r['value'], $ctx);
        if ($r['skip'] && ($v === null || $v === '')) {
            return $row;
        }
        $row[$r['field']] = match ($r['type']) {
            'string' => (string) $v,
            'int'    => (int) (is_string($v) ? str_replace(',', '.', $v) : $v),
            'float'  => (float) (is_string($v) ? str_replace(',', '.', $v) : $v),
            'bool'   => in_array(is_string($v) ? mb_strtolower(trim($v)) : $v, [1, true, '1', 'true', 'ναι', 'yes'], true) ? 1 : 0,
            default  => $v,
        };
        return $row;
    }

    /** Αντικατάσταση μεταβλητών· μόνη μεταβλητή → κρατά τον τύπο της. */
    public static function render(string $tpl, array $ctx): mixed
    {
        if (preg_match('/^\{([A-Z_]+(?:\.[A-Za-z0-9_]+)?)\}$/', trim($tpl), $m)) {
            return $ctx[$m[1]] ?? (str_starts_with($m[1], 'DB.') ? ($ctx['DB.' . strtolower(substr($m[1], 3))] ?? null) : null);
        }
        return preg_replace_callback('/\{([A-Z_]+(?:\.[A-Za-z0-9_]+)?)\}/', static function ($m) use ($ctx) {
            $v = $ctx[$m[1]] ?? (str_starts_with($m[1], 'DB.') ? ($ctx['DB.' . strtolower(substr($m[1], 3))] ?? '') : '');
            return is_bool($v) ? ($v ? '1' : '0') : (is_scalar($v) ? (string) $v : '');
        }, $tpl);
    }

    private static function context(array $data, array $o): array
    {
        $ctx = self::flat((array) ($data['SOFTIFY'] ?? []));
        foreach ($o as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $ctx['DB.' . strtolower((string) $k)] = $v;
            }
        }
        $ctx['NOW'] = date('Y-m-d H:i:s');
        $ctx['TODAY'] = date('Y-m-d');
        return $ctx;
    }

    private static function flat(array $a, string $p = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $key = $p === '' ? (string) $k : $p . '.' . $k;
            if (is_array($v) && !array_is_list($v)) {
                $out += self::flat($v, $key);
            } elseif (!is_array($v)) {
                $out[$key] = $v;
            }
        }
        return $out;
    }
}
