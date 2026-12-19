<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Settings;

/**
 * Σειρές παραστατικών από το SoftOne, για επιλογή από λίστα στις ρυθμίσεις (αντί για πληκτρολόγηση αριθμού).
 * Η λίστα αποθηκεύεται ανά object και ανανεώνεται με «Ανανέωση από SoftOne».
 */
final class Series
{
    /** SOSOURCE ανά object (φίλτρο του πίνακα SERIES). */
    public const SOSOURCE = ['ITEDOC' => 1151, 'PURDOC' => 1251, 'SALDOC' => 1351, 'RETAILDOC' => 1351, 'CUSTDOC' => 1381, 'SUPDOC' => 1281];

    /** @return array{list: list<array{code:int,name:string}>, at: ?string} */
    public static function cached(string $object): array
    {
        $all = json_decode((string) Settings::meta('series_cache'), true);
        $c = is_array($all) ? ($all[strtoupper($object)] ?? null) : null;
        return is_array($c) ? ['list' => (array) ($c['list'] ?? []), 'at' => $c['at'] ?? null] : ['list' => [], 'at' => null];
    }

    /** Φέρνει τις σειρές του object από το SoftOne και τις αποθηκεύει. @return list<array{code:int,name:string}> */
    public static function refresh(string $object): array
    {
        $object = strtoupper(trim($object));
        $list = self::normalize(App::soft1()->series($object, self::SOSOURCE[$object] ?? null));
        $all = json_decode((string) Settings::meta('series_cache'), true);
        $all = is_array($all) ? $all : [];
        $all[$object] = ['list' => $list, 'at' => now()];
        Settings::setMeta('series_cache', json_encode($all, JSON_UNESCAPED_UNICODE));
        return $list;
    }

    /** Ενιαία μορφή από τις διάφορες απαντήσεις του SoftOne (γραμμές ή model + data). @return list<array{code:int,name:string}> */
    public static function normalize(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $u = array_change_key_case($r, CASE_UPPER);
            $code = (int) ($u['SERIES'] ?? $u['CODE'] ?? 0);
            if ($code <= 0 || isset($out[$code])) {
                continue;
            }
            if (isset($u['ISACTIVE']) && (string) $u['ISACTIVE'] === '0') {
                continue;
            }
            $name = trim((string) ($u['NAME'] ?? $u['DESCR'] ?? ''));
            $abbr = isset($u['SERIES']) ? trim((string) ($u['CODE'] ?? '')) : '';   // σύντομος κωδικός σειράς (π.χ. «ΔΙΟ»)
            $out[$code] = ['code' => $code, 'name' => $abbr !== '' && $abbr !== $name ? $abbr . ' · ' . $name : $name];
        }
        ksort($out);
        return array_values($out);
    }

    /** Τιμή σειράς από φόρμα: επιλογή λίστας ή «Άλλη» με χειροκίνητο αριθμό. */
    public static function input(string $name): int
    {
        $v = (string) input($name, '');
        return max(0, (int) ($v === '__other' ? input($name . '_other', 0) : $v));
    }
}
