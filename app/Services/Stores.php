<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Απόθεμα ανά χώρο (αποθήκη) από το SoftOne: πεδία Qty<κωδικός χώρου> στις γραμμές της υπηρεσίας παραγγελιών (π.χ. Qty1000, Qty2000).
 * Ο κύριος χώρος (προεπιλογή 1000) είναι το απόθεμα της εφαρμογής: κατανομή, εκτέλεση, ελλείψεις.
 * Οι υπόλοιποι είναι μόνο ενημερωτικοί (π.χ. Showroom, κατάστημα) και δεν μπαίνουν σε κανέναν υπολογισμό.
 */
final class Stores
{
    /** Κωδικός του κύριου χώρου (το απόθεμα της εφαρμογής). */
    public static function main(): string
    {
        $m = preg_replace('/\D/', '', (string) App::config('app.stock_main', '1000'));
        return $m !== '' ? $m : '1000';
    }

    /** Τίτλος του κύριου χώρου (Ρυθμίσεις → Χώροι αποθήκης). */
    public static function mainName(): string
    {
        $n = trim((string) App::config('app.stock_main_name', ''));
        return $n !== '' ? $n : 'Αποθήκη';
    }

    /** @return array<string,string> κωδικός χώρου => όνομα (μόνο οι ενημερωτικοί) */
    public static function names(): array
    {
        $out = [];
        foreach ((array) (App::config('app.stock_stores') ?? []) as $code => $name) {
            $code = preg_replace('/\D/', '', (string) $code);
            if ($code !== '' && $code !== self::main()) {
                $out[$code] = trim((string) $name);
            }
        }
        return $out;
    }

    public static function label(string $code): string
    {
        $n = self::names()[$code] ?? '';
        return $n !== '' ? $n : 'Χώρος ' . $code;
    }

    /**
     * Από μια γραμμή του SoftOne: [απόθεμα κύριου χώρου ή null, [κωδικός => ποσότητα] των υπόλοιπων].
     * Κύριος: Qty<main> (ή το παλιό Ypol<main>)· υπόλοιποι: κάθε άλλο Qty<αριθμός>.
     * @return array{0:?float, 1:array<string,float>}
     */
    public static function parse(array $d): array
    {
        $main = self::main();
        $stock = null;
        $others = [];
        foreach ($d as $k => $v) {
            if (!is_string($k) || !preg_match('/^(qty|ypol)(\d{2,})$/i', $k, $m) || !is_numeric($v)) {
                continue;
            }
            if ($m[2] === $main) {
                if (strtolower($m[1]) === 'qty' || $stock === null) {
                    $stock = (float) $v;
                }
            } elseif (strtolower($m[1]) === 'qty') {
                $others[$m[2]] = (float) $v;
            }
        }
        ksort($others, SORT_NATURAL);
        return [$stock, $others];
    }

    /** @return array<int, array<string,float>> mtrl => χώροι, για τα είδη που ζητήθηκαν */
    public static function byMtrl(array $mtrls): array
    {
        $mtrls = array_values(array_unique(array_filter(array_map('intval', $mtrls))));
        $out = [];
        foreach (array_chunk($mtrls, 500) as $ids) {
            foreach (App::db()->all('SELECT mtrl, stores FROM stock WHERE tenant_id = {T} AND stores IS NOT NULL AND mtrl IN (' . \App\Core\Db::in($ids) . ')', $ids) as $r) {
                $s = json_decode((string) $r['stores'], true);
                if (is_array($s) && $s) {
                    $out[(int) $r['mtrl']] = $s;
                }
            }
        }
        return $out;
    }

    /** Ενημερωτικά «chips» αποθέματος άλλων χώρων· κενό αν δεν υπάρχει τίποτα. $all = και οι χώροι με μηδέν. */
    public static function chips(?array $stores, bool $all = false): string
    {
        if (!$stores) {
            return '';
        }
        $h = '';
        foreach ($stores as $code => $q) {
            if (!$all && (float) $q <= 0) {
                continue;
            }
            $h .= '<span class="st-chip' . ((float) $q > 0 ? '' : ' zero') . '" title="Ενημερωτικό απόθεμα χώρου ' . e((string) $code) . ' — δεν μετρά στην κατανομή">'
                . e(self::label((string) $code)) . ' <b class="num">' . e(qty((float) $q)) . '</b></span>';
        }
        return $h !== '' ? '<span class="st-chips">' . $h . '</span>' : '';
    }

    /** Χώροι που έχουν εμφανιστεί στο απόθεμα (για τις ρυθμίσεις). @return list<string> */
    public static function seen(): array
    {
        $codes = [];
        foreach (App::db()->all('SELECT stores FROM stock WHERE tenant_id = {T} AND stores IS NOT NULL LIMIT 2000') as $r) {
            foreach (array_keys((array) json_decode((string) $r['stores'], true)) as $c) {
                $codes[(string) $c] = true;
            }
        }
        $codes = array_keys($codes + array_fill_keys(array_keys(self::names()), true));
        sort($codes, SORT_NATURAL);
        return array_map('strval', $codes);
    }
}
