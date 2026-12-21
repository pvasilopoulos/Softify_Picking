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
        'stop'    => ['Αριθμός στάσης (όπως στο τερματικό)', true],
        'check'   => ['Κουτάκι ☐', true],
        'bin'     => ['Θέση', true],
        'image'   => ['Εικόνα', true],
        'item'    => ['Είδος / χρώμα · μέγεθος', true],
        'barcode' => ['Barcode', true],
        'code'    => ['Κωδικός (SKU)', true],
        'model'   => ['Κωδικός μοντέλου', false],
        'qty'     => ['Ποσότητα', true],
        'totes'   => ['Βάλε στο τελάρο', true],
        'orders'  => ['Παραγγελίες του είδους (κωδικοί, με κόμμα)', true],
        'seq'     => ['Α/Α στην εκτέλεση (1, 2, 3… με κόμμα, ίδια σειρά)', true],
        'stores'  => ['Άλλοι χώροι · ⚠ οριακό απόθεμα', true],
        'linebc'  => ['Barcode γραμμής για scan', false],
    ];

    public const TEMPLATES = ['detailed' => 'Αναλυτικό (A4)', 'compact' => 'Συμπαγές (A4, πυκνό, χωρίς εικόνες)', 'thermal' => 'Θερμικό 80mm'];
    public const ZONE_BY = ['letter' => 'Γράμμα θέσης (A, B, C…)', 'aisle' => 'Διάδρομος (A1, A2, B1…)'];

    /** Χρώματα τελάρων (T1, T2…) για γρήγορη αντιστοίχιση χαρτιού και τελάρου. */
    public const TOTE_COLORS = ['#2563eb', '#dc2626', '#16a34a', '#d97706', '#7c3aed', '#0891b2', '#db2777', '#65a30d', '#ea580c', '#475569'];

    public static function toteColor(int $tote): string
    {
        return self::TOTE_COLORS[(max(1, $tote) - 1) % count(self::TOTE_COLORS)];
    }

    /** Θέσεις ενός είδους (πολλές χωρίζονται με «/»). @return list<string> */
    public static function bins(?string $bin): array
    {
        return array_values(array_filter(array_map('trim', preg_split('#[/\\\\,;|]+#', (string) $bin) ?: []), static fn($x) => $x !== ''));
    }

    /** Ζώνη από την (πρώτη) θέση: «A» ή «A1»· null χωρίς θέση. */
    public static function zone(?string $bin, string $by = 'aisle'): ?string
    {
        $b = self::bins($bin)[0] ?? '';
        if ($b === '') {
            return null;
        }
        $re = $by === 'letter' ? '/^\p{L}+/u' : '/^\p{L}+\d*/u';
        return preg_match($re, $b, $m) ? mb_strtoupper($m[0]) : mb_strtoupper(mb_substr($b, 0, 1));
    }

    /**
     * Ενημερωτικά ανά είδος: απόθεμα κατανομής, ζήτηση όλων των εκκρεμών και «οριακό» όταν δεν φτάνει.
     * @return array<int, array{stock:?float, need:float, low:bool}>
     */
    public static function extras(array $stops): array
    {
        $ids = array_values(array_unique(array_map(static fn($s) => (int) $s['mtrl'], $stops)));
        if (!$ids) {
            return [];
        }
        $db = App::db();
        $in = \App\Core\Db::in($ids);
        $stock = [];
        foreach ($db->all('SELECT mtrl, qty FROM stock WHERE tenant_id = {T} AND mtrl IN (' . $in . ')', $ids) as $r) {
            $stock[(int) $r['mtrl']] = (float) $r['qty'];
        }
        $need = [];
        foreach ($db->all("SELECT l.mtrl, SUM(l.qty_open - l.qty_picked - l.qty_short) AS q FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                WHERE l.tenant_id = {T} AND o.status IN ('open', 'batched') AND l.mtrl IN (" . $in . ') GROUP BY l.mtrl', $ids) as $r) {
            $need[(int) $r['mtrl']] = max(0.0, (float) $r['q']);
        }
        $out = [];
        foreach ($ids as $m) {
            $st = $stock[$m] ?? null;
            $out[$m] = ['stock' => $st, 'need' => $need[$m] ?? 0.0, 'low' => $st !== null && $st < ($need[$m] ?? 0.0)];
        }
        return $out;
    }

    /**
     * Αύξων αριθμός κάθε παραγγελίας του batch (1, 2, 3…), με τη σειρά της Εκτέλεσης: τελάρο, μετά παραγγελία.
     * Ίδιος στην ουρά της Εκτέλεσης και στο picking list, και όταν όλες μοιράζονται ένα τελάρο.
     * @param list<array> $orders γραμμές orders (tote, findoc, fincode) @return array<string, int> fincode → α/α
     */
    public static function seqMap(array $orders): array
    {
        usort($orders, static fn($a, $b) => [(int) $a['tote'], (int) $a['findoc']] <=> [(int) $b['tote'], (int) $b['findoc']]);
        $out = [];
        foreach ($orders as $i => $o) {
            $out[(string) $o['fincode']] = $i + 1;
        }
        return $out;
    }

    /**
     * Παραγγελίες ενός είδους με τον α/α τους στην εκτέλεση (από το seqMap· χωρίς αυτό: αριθμός τελάρου),
     * μία φορά η καθεμία, με τη σειρά της εκτέλεσης. @return list<array{fincode:string, seq:int}>
     */
    public static function orderRefs(array $targets, array $seq = []): array
    {
        $m = [];
        foreach ($targets as $t) {
            $k = (string) $t['fincode'];
            $m[$k] = ['fincode' => $k, 'seq' => (int) ($seq[$k] ?? $t['tote'])];
        }
        usort($m, static fn($a, $b) => [$a['seq'], $a['fincode']] <=> [$b['seq'], $b['fincode']]);
        return $m;
    }

    /** Μόνο ό,τι δεν έχει μαζευτεί ακόμη: ποσότητες = υπόλοιπο, τελάρα με υπόλοιπο. */
    public static function pending(array $stops): array
    {
        $out = [];
        foreach ($stops as $s) {
            $left = (float) $s['qty'] - (float) $s['picked'] - (float) $s['short'];
            if ($left <= 0) {
                continue;
            }
            $s['qty'] = $left;
            $s['targets'] = array_values(array_filter(array_map(static function ($t) {
                $t['qty'] = (float) $t['qty'] - (float) $t['picked'] - (float) $t['short'];
                return $t;
            }, $s['targets']), static fn($t) => $t['qty'] > 0));
            $out[] = $s;
        }
        return $out;
    }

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
            'title' => 'Picking list', 'group' => 'bin', 'sort' => 'bin', 'template' => 'detailed',
            'zones' => true, 'zone_by' => 'aisle', 'zone_break' => false, 'nobin_section' => true, 'split' => false,
            'qr' => true, 'tote_colors' => true, 'page_numbers' => true, 'autoprint' => false,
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
        // Νέες στήλες (αριθμός στάσης, άλλοι χώροι): προστίθενται μία φορά και σε ήδη αποθηκευμένες ρυθμίσεις
        if (isset($c['columns']) && empty($c['v2_added'])) {
            $c['columns'] = array_values(array_unique(array_merge(['stop'], (array) $c['columns'], ['stores'])));
        }
        // Παραγγελίες ανά είδος και α/α εκτέλεσης: προστίθενται μία φορά, μετά το «Βάλε στο τελάρο»
        if (isset($c['columns']) && empty($c['v3_added'])) {
            $cols = array_values(array_diff((array) $c['columns'], ['orders', 'seq']));
            $at = array_search('totes', $cols, true);
            $at = $at === false ? array_search('qty', $cols, true) : $at;
            array_splice($cols, $at === false ? count($cols) : $at + 1, 0, ['orders', 'seq']);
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
            'template' => array_key_exists((string) ($c['template'] ?? ''), self::TEMPLATES) ? (string) $c['template'] : $d['template'],
            'zones' => (bool) ($c['zones'] ?? $d['zones']), 'zone_by' => array_key_exists((string) ($c['zone_by'] ?? ''), self::ZONE_BY) ? (string) $c['zone_by'] : $d['zone_by'],
            'zone_break' => (bool) ($c['zone_break'] ?? false), 'nobin_section' => (bool) ($c['nobin_section'] ?? $d['nobin_section']), 'split' => (bool) ($c['split'] ?? false),
            'qr' => (bool) ($c['qr'] ?? $d['qr']), 'tote_colors' => (bool) ($c['tote_colors'] ?? $d['tote_colors']),
            'page_numbers' => (bool) ($c['page_numbers'] ?? $d['page_numbers']), 'autoprint' => (bool) ($c['autoprint'] ?? false),
            'image_added' => true, 'v2_added' => true, 'v3_added' => true,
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
            'template' => $in['pl_template'] ?? '', 'zone_by' => $in['pl_zone_by'] ?? '',
            'zones' => !empty($in['pl_zones']), 'zone_break' => !empty($in['pl_zone_break']), 'nobin_section' => !empty($in['pl_nobin_section']), 'split' => !empty($in['pl_split']),
            'qr' => !empty($in['pl_qr']), 'tote_colors' => !empty($in['pl_tote_colors']), 'page_numbers' => !empty($in['pl_page_numbers']), 'autoprint' => !empty($in['pl_autoprint']),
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

    public static function groups(array $stops, string $group, string $sort, array $opt = []): array
    {
        if ($group === 'bin') {
            $sort = 'bin';   // διαδρομή: πάντα με σειρά ραφιού
        }
        $zones = !empty($opt['zones']);
        $nobin = !empty($opt['nobin_section']);
        $by = (string) ($opt['zone_by'] ?? 'aisle');
        $cmp = match ($sort) {
            'name' => static fn($a, $b) => [$a['name'], $a['color'], $a['size_sort'], $a['size']] <=> [$b['name'], $b['color'], $b['size_sort'], $b['size']],
            'code' => static fn($a, $b) => strnatcasecmp((string) $a['code'], (string) $b['code']),
            'qty' => static fn($a, $b) => $b['qty'] <=> $a['qty'] ?: self::binCmp($a['bin'], $b['bin']),
            default => static fn($a, $b) => self::binCmp($a['bin'], $b['bin']) ?: strnatcasecmp((string) $a['code'], (string) $b['code']),
        };
        if ($group === 'bin') {
            usort($stops, $cmp);   // ομάδες ζώνης με τη σειρά της διαδρομής, «Χωρίς θέση» στο τέλος
        }
        $groups = [];
        foreach ($stops as $st) {
            $key = match ($group) {
                'model' => $st['model'] . '|' . $st['name'],
                'category' => (string) ($st['category'] ?: 'Χωρίς κατηγορία'),
                'bin' => ($z = self::zone($st['bin'], $by)) === null ? ($nobin || $zones ? 'Χωρίς θέση' : '') : ($zones ? 'Ζώνη ' . $z : ''),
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
