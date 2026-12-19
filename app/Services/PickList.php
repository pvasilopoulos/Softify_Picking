<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Settings;

/** Ρυθμίσεις της αναφοράς Picking list (Ρυθμίσεις → Εκτέλεση → Picking list). */
final class PickList
{
    public const GROUPS = ['model' => 'Ανά είδος (χρώματα / μεγέθη)', 'category' => 'Ανά κατηγορία', 'bin' => 'Ανά θέση ραφιού (διαδρομή)', 'none' => 'Χωρίς ομαδοποίηση'];
    public const SORTS = ['bin' => 'Θέση ραφιού', 'name' => 'Περιγραφή', 'code' => 'Κωδικός', 'qty' => 'Ποσότητα (φθίνουσα)'];

    /** Στήλες πίνακα ειδών: κλειδί → [ετικέτα, προεπιλογή] */
    public const COLUMNS = [
        'check'   => ['Κουτάκι ☐', true],
        'image'   => ['Εικόνα', true],
        'item'    => ['Είδος / χρώμα · μέγεθος', true],
        'bin'     => ['Θέση', true],
        'barcode' => ['Barcode', true],
        'code'    => ['Κωδικός (SKU)', true],
        'model'   => ['Κωδικός μοντέλου', false],
        'qty'     => ['Ποσότητα', true],
        'totes'   => ['Τελάρα', true],
    ];

    /** Στήλες πίνακα τελάρων */
    public const TOTE_COLUMNS = [
        'order'    => ['Παραγγελία', true],
        'customer' => ['Πελάτης', true],
        'phone'    => ['Τηλέφωνο', false],
        'carrier'  => ['Μεταφορέας', true],
        'payment'  => ['Πληρωμή', false],
        'cod'      => ['Αντικαταβολή', false],
        'pieces'   => ['Τεμάχια', true],
        'notes'    => ['Σημειώσεις', true],
    ];

    public static function defaults(): array
    {
        return [
            'title' => 'Picking list', 'group' => 'bin', 'sort' => 'bin',
            'columns' => array_keys(array_filter(self::COLUMNS, static fn($c) => $c[1])),
            'tote_columns' => array_keys(array_filter(self::TOTE_COLUMNS, static fn($c) => $c[1])),
            'show_company' => true, 'show_meta' => true, 'group_totals' => true, 'totes_table' => true,
            'signatures' => false, 'orientation' => 'portrait', 'font' => 'm', 'footer' => '',
        ];
    }

    /** Τρέχουσες ρυθμίσεις (με συμβατότητα για την παλιά «app.picklist_group»). */
    public static function config(): array
    {
        $c = (array) (Settings::get('app.picklist') ?: []);
        // Η στήλη «Εικόνα» έγινε προεπιλογή: προστίθεται μία φορά και σε ήδη αποθηκευμένες ρυθμίσεις
        if (isset($c['columns']) && empty($c['image_added']) && !in_array('image', (array) $c['columns'], true)) {
            $cols = array_values((array) $c['columns']);
            $at = array_search('check', $cols, true);
            array_splice($cols, $at === false ? 0 : $at + 1, 0, ['image']);
            $c['columns'] = $cols;
        }
        if (!isset($c['group']) && ($g = App::config('app.picklist_group'))) {
            $c['group'] = $g;
        }
        return self::normalize($c + self::defaults());
    }

    public static function normalize(array $c): array
    {
        $d = self::defaults();
        $pick = static fn(array $allowed, $v) => array_values(array_intersect(array_keys($allowed), array_map('strval', (array) $v)));
        return [
            'title' => mb_substr(trim((string) ($c['title'] ?? '')), 0, 80) ?: $d['title'],
            'group' => array_key_exists((string) ($c['group'] ?? ''), self::GROUPS) ? (string) $c['group'] : $d['group'],
            'sort' => array_key_exists((string) ($c['sort'] ?? ''), self::SORTS) ? (string) $c['sort'] : $d['sort'],
            'columns' => $pick(self::COLUMNS, $c['columns'] ?? $d['columns']) ?: ['item', 'qty'],
            'tote_columns' => $pick(self::TOTE_COLUMNS, $c['tote_columns'] ?? $d['tote_columns']) ?: ['order'],
            'show_company' => (bool) ($c['show_company'] ?? true), 'show_meta' => (bool) ($c['show_meta'] ?? true),
            'group_totals' => (bool) ($c['group_totals'] ?? true), 'totes_table' => (bool) ($c['totes_table'] ?? true),
            'signatures' => (bool) ($c['signatures'] ?? false),
            'orientation' => ($c['orientation'] ?? '') === 'landscape' ? 'landscape' : 'portrait',
            'font' => in_array($c['font'] ?? '', ['s', 'm', 'l'], true) ? $c['font'] : 'm',
            'footer' => mb_substr(trim((string) ($c['footer'] ?? '')), 0, 300),
            'image_added' => true,
        ];
    }

    /** Από τη φόρμα ρυθμίσεων. */
    public static function fromInput(array $in): array
    {
        return self::normalize([
            'title' => $in['pl_title'] ?? '', 'group' => $in['pl_group'] ?? '', 'sort' => $in['pl_sort'] ?? '',
            'columns' => (array) ($in['pl_columns'] ?? []), 'tote_columns' => (array) ($in['pl_tote_columns'] ?? []),
            'show_company' => !empty($in['pl_show_company']), 'show_meta' => !empty($in['pl_show_meta']),
            'group_totals' => !empty($in['pl_group_totals']), 'totes_table' => !empty($in['pl_totes_table']),
            'signatures' => !empty($in['pl_signatures']), 'orientation' => $in['pl_orientation'] ?? '',
            'font' => $in['pl_font'] ?? '', 'footer' => $in['pl_footer'] ?? '',
        ]);
    }

    /**
     * Ομάδες γραμμών για την εκτύπωση.
     * @param list<array> $stops από Picking::state()
     * @return array<string, list<array>>
     */
    /** Σύγκριση θέσεων με φυσική σειρά (A-2 πριν από A-10)· χωρίς θέση στο τέλος. */
    public static function binCmp(?string $a, ?string $b): int
    {
        $a = trim((string) $a);
        $b = trim((string) $b);
        return ($a === '') <=> ($b === '') ?: strnatcasecmp($a, $b);
    }

    public static function groups(array $stops, string $group, string $sort): array
    {
        if ($group === 'bin') {
            $sort = 'bin';   // διαδρομή: πάντα με σειρά ραφιού
        }
        $cmp = match ($sort) {
            'name' => static fn($a, $b) => [$a['name'], $a['color'], $a['size_sort'], $a['size']] <=> [$b['name'], $b['color'], $b['size_sort'], $b['size']],
            'code' => static fn($a, $b) => strnatcasecmp((string) $a['code'], (string) $b['code']),
            'qty' => static fn($a, $b) => $b['qty'] <=> $a['qty'] ?: self::binCmp($a['bin'], $b['bin']),
            default => static fn($a, $b) => self::binCmp($a['bin'], $b['bin']) ?: strnatcasecmp((string) $a['code'], (string) $b['code']),
        };
        $groups = [];
        foreach ($stops as $st) {
            $key = match ($group) {
                'model' => $st['model'] . '|' . $st['name'],
                'category' => (string) ($st['category'] ?: 'Χωρίς κατηγορία'),
                default => '',
            };
            $groups[$key][] = $st;
        }
        if ($group === 'category') {
            ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        } elseif ($group === 'model') {
            // Ομάδες είδους με τη σειρά της διαδρομής (πρώτη θέση της ομάδας) όταν η σειρά είναι «θέση»· αλλιώς αλφαβητικά
            if ($sort === 'bin') {
                $first = [];
                foreach ($groups as $k => $g) {
                    usort($g, $cmp);
                    $first[$k] = $g[0]['bin'] ?? null;
                }
                uksort($groups, static fn($a, $b) => self::binCmp($first[$a], $first[$b]) ?: strnatcasecmp((string) $a, (string) $b));
            } else {
                ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
            }
        }
        foreach ($groups as &$g) {
            // Μέσα στο μοντέλο: χρώμα → μέγεθος, εκτός αν ζητήθηκε άλλη σειρά
            usort($g, $group === 'model' && $sort === 'name'
                ? static fn($a, $b) => [$a['color'], $a['size_sort'], $a['size']] <=> [$b['color'], $b['size_sort'], $b['size']]
                : $cmp);
        }
        unset($g);
        return $groups;
    }
}
