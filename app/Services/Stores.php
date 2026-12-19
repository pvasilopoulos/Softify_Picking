<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Απόθεμα ανά χώρο (αποθήκη) από το SoftOne: πεδία Qty<κωδικός χώρου> στις γραμμές της υπηρεσίας παραγγελιών (π.χ. Qty1000, Qty2000).
 * Οι χώροι «κατανομής» (ένας ή περισσότεροι, προεπιλογή 1000) αθροίζονται στο απόθεμα της εφαρμογής: κατανομή, εκτέλεση, ελλείψεις.
 * Οι υπόλοιποι είναι μόνο ενημερωτικοί (π.χ. Showroom, κατάστημα) και δεν μπαίνουν σε κανέναν υπολογισμό.
 * Στη βάση (stock.stores) κρατιέται το απόθεμα κάθε χώρου χωριστά.
 */
final class Stores
{
    /** @return list<string> κωδικοί των χώρων κατανομής (αθροίζονται στο απόθεμα της εφαρμογής) */
    public static function mains(): array
    {
        $raw = App::config('app.stock_main', '1000');
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $out = [];
        foreach ($list as $c) {
            $c = preg_replace('/\D/', '', (string) $c);
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        return $out ?: ['1000'];
    }

    public static function isMain(string $code): bool
    {
        return in_array($code, self::mains(), true);
    }

    /** Κωδικοί κατανομής για εμφάνιση, π.χ. «1000 + 3000». */
    public static function main(): string
    {
        return implode(' + ', self::mains());
    }

    /** Τίτλος του αποθέματος κατανομής: οι τίτλοι των χώρων του, π.χ. «Αποθήκη» ή «Αποθήκη + Κέντρο». */
    public static function mainName(): string
    {
        return implode(' + ', array_map([self::class, 'label'], self::mains()));
    }

    /** @return array<string,string> κωδικός χώρου => τίτλος (όλοι οι χώροι) */
    public static function names(): array
    {
        $out = [];
        foreach ((array) (App::config('app.stock_stores') ?? []) as $code => $name) {
            $code = preg_replace('/\D/', '', (string) $code);
            if ($code !== '') {
                $out[$code] = trim((string) $name);
            }
        }
        // Παλιά ρύθμιση: τίτλος του (ενός) κύριου χώρου
        $first = self::mains()[0];
        if (($out[$first] ?? '') === '' && ($legacy = trim((string) App::config('app.stock_main_name', ''))) !== '') {
            $out[$first] = $legacy;
        }
        return $out;
    }

    public static function label(string $code): string
    {
        $n = self::names()[$code] ?? '';
        return $n !== '' ? $n : (self::isMain($code) ? 'Αποθήκη' . (count(self::mains()) > 1 ? ' ' . $code : '') : 'Χώρος ' . $code);
    }

    /**
     * Από μια γραμμή του SoftOne: [απόθεμα κατανομής ή null, [κωδικός => ποσότητα] όλων των χώρων].
     * Απόθεμα κατανομής = άθροισμα των Qty<χώρος κατανομής> (ή του παλιού Ypol<χώρος> όπου λείπει το Qty).
     * @return array{0:?float, 1:array<string,float>}
     */
    public static function parse(array $d): array
    {
        $mains = self::mains();
        $qty = $ypol = [];
        foreach ($d as $k => $v) {
            if (!is_string($k) || !preg_match('/^(qty|ypol)(\d{2,})$/i', $k, $m) || !is_numeric($v)) {
                continue;
            }
            if (strtolower($m[1]) === 'qty') {
                $qty[$m[2]] = (float) $v;
            } else {
                $ypol[$m[2]] = (float) $v;
            }
        }
        $stock = null;
        foreach ($mains as $c) {
            $v = $qty[$c] ?? $ypol[$c] ?? null;
            if ($v !== null) {
                $stock = ($stock ?? 0.0) + $v;
                $qty[$c] = $v;
            }
        }
        ksort($qty, SORT_NATURAL);
        return [$stock, array_combine(array_map('strval', array_keys($qty)), array_values($qty)) ?: []];
    }

    /** @return array<int, array<string,float>> mtrl => χώροι (μόνο οι ενημερωτικοί, εκτός αν $all) */
    public static function byMtrl(array $mtrls, bool $all = false): array
    {
        $mtrls = array_values(array_unique(array_filter(array_map('intval', $mtrls))));
        $mains = self::mains();
        $out = [];
        foreach (array_chunk($mtrls, 500) as $ids) {
            foreach (App::db()->all('SELECT mtrl, stores FROM stock WHERE tenant_id = {T} AND stores IS NOT NULL AND mtrl IN (' . \App\Core\Db::in($ids) . ')', $ids) as $r) {
                $s = json_decode((string) $r['stores'], true);
                if (!is_array($s)) {
                    continue;
                }
                if (!$all) {
                    $s = array_diff_key($s, array_flip($mains));
                }
                if ($s) {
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
            if (self::isMain((string) $code) || (!$all && (float) $q <= 0)) {
                continue;
            }
            $h .= '<span class="st-chip' . ((float) $q > 0 ? '' : ' zero') . '" title="Ενημερωτικό απόθεμα χώρου ' . e((string) $code) . ' — δεν μετρά στην κατανομή">'
                . e(self::label((string) $code)) . ' <b class="num">' . e(qty((float) $q)) . '</b></span>';
        }
        return $h !== '' ? '<span class="st-chips">' . $h . '</span>' : '';
    }

    /** Όλοι οι γνωστοί χώροι: κατανομής πρώτα, μετά όσοι έχουν έρθει από το SoftOne ή έχουν τίτλο. @return list<string> */
    public static function seen(): array
    {
        $codes = [];
        foreach (App::db()->all('SELECT stores FROM stock WHERE tenant_id = {T} AND stores IS NOT NULL LIMIT 2000') as $r) {
            foreach (array_keys((array) json_decode((string) $r['stores'], true)) as $c) {
                $codes[(string) $c] = true;
            }
        }
        $codes = array_map('strval', array_keys($codes + array_fill_keys(array_keys(self::names()), true)));
        sort($codes, SORT_NATURAL);
        return array_values(array_unique(array_merge(self::mains(), $codes)));
    }
}
