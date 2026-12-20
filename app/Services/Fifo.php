<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;

/**
 * Κατανομή αποθέματος στις εκκρεμείς παραγγελίες (Ρυθμίσεις → Απόθεμα & κανόνας).
 *
 * Σειρά παραγγελιών (από πάνω προς τα κάτω):
 *  1. Όσες ήδη δουλεύονται (σε batch· με αυστηρή δέσμευση μόνο όσες έχουν συσκευαστεί).
 *  2. Κανόνες προτεραιότητας (συνδυάζονται, με τη σειρά τους): επείγουσες, καθυστερημένες,
 *     προπληρωμένες πριν τις αντικαταβολές, συγκεκριμένοι μεταφορείς, μονοτεμάχιες.
 *  3. Βασική σειρά: FIFO, μικρές πρώτα, μεγαλύτερη αξία πρώτα, παλαιότερες με λιγότερες γραμμές κ.λπ.
 *  4. Ισοπαλίες: ημερομηνία και αριθμός παραγγελίας.
 *
 * Περιορισμοί:
 *  - Απόθεμα ασφαλείας ανά είδος: σταθερά τεμάχια και/ή ποσοστό, που δεν δίνονται σε παραγγελίες.
 *  - Ελάχιστη κάλυψη: μια ανοιχτή παραγγελία που καλύπτεται κάτω από το όριο δεν δεσμεύει απόθεμα
 *    (100% = «όλα ή τίποτα»), ώστε να ολοκληρωθούν οι επόμενες.
 *  - Ελάχιστη αξία για μερική: μερική κάλυψη με αξία κάτω από το όριο λογίζεται «καμία» (δεν αξίζει αποστολή).
 * availability: full = εξυπηρετείται πλήρως, partial = μερικώς, none = καθόλου.
 */
final class Fifo
{
    public const ORDERS = [
        'fifo'        => 'Σειρά παραγγελίας (FIFO)',
        'priority'    => 'Πρώτα οι επείγουσες, μετά FIFO',
        'small_first' => 'Πρώτα οι μικρές παραγγελίες (λιγότερα τεμάχια)',
        'value_desc'  => 'Πρώτα οι μεγαλύτερες σε αξία',
        'value_asc'   => 'Πρώτα οι μικρότερες σε αξία',
        'lines_asc'   => 'Πρώτα όσες έχουν λιγότερα διαφορετικά είδη',
        'lifo'        => 'Νεότερες πρώτα (LIFO)',
    ];

    /** Κανόνες προτεραιότητας που μπαίνουν πριν από τη βασική σειρά (με αυτή τη σειρά). */
    public const BOOSTS = [
        'urgent'   => ['Επείγουσες πρώτα', 'Παραγγελίες με προτεραιότητα από το SoftOne.'],
        'cutoff'   => ['Όσες προλαβαίνουν το σημερινό courier πρώτα', 'Με τις ώρες αναχώρησης courier (παρακάτω)· η πιο κοντινή αναχώρηση πρώτη.'],
        'late'     => ['Καθυστερημένες πρώτα', 'Όσες περιμένουν περισσότερο από το όριο καθυστέρησης (Γενικά).'],
        'prepaid'  => ['Προπληρωμένες πριν τις αντικαταβολές', 'Ο πελάτης έχει ήδη πληρώσει (κάρτα, τραπεζική κ.λπ.).'],
        'carriers' => ['Συγκεκριμένοι μεταφορείς πρώτα', 'π.χ. αυθημερόν παραλαβή ή express — κωδικοί SoftOne παρακάτω.'],
        'single'   => ['Μονοτεμάχιες πρώτα', 'Γρήγορες στη συλλογή και τη συσκευασία.'],
    ];

    public static function rule(): array
    {
        $order = (string) App::config('app.alloc_order', 'fifo');
        $boosts = array_values(array_intersect(array_keys(self::BOOSTS), (array) (App::config('app.alloc_boosts', []) ?: [])));
        if ($order === 'priority' && !in_array('urgent', $boosts, true)) {
            array_unshift($boosts, 'urgent');   // συμβατότητα: «Πρώτα οι επείγουσες» = κανόνας + FIFO
        }
        $aon = (bool) App::config('app.alloc_all_or_nothing', false);
        return [
            'order'   => array_key_exists($order, self::ORDERS) ? $order : 'fifo',
            'boosts'  => $boosts,
            'boost_carriers' => array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', mb_strtoupper((string) App::config('app.alloc_carriers', '')))))),
            'reserve' => max(0, (int) App::config('app.stock_reserve', 0)),
            'reserve_pct' => max(0, min(90, (int) App::config('app.stock_reserve_pct', 0))),
            'min_cover' => $aon ? 100 : max(0, min(100, (int) App::config('app.alloc_min_cover', 0))),
            'min_partial_value' => max(0.0, (float) App::config('app.alloc_min_partial_value', 0)),
            'all_or_nothing' => $aon,
            'strict' => Execute::reserveMode() === 'strict',
        ];
    }

    /** Σύντομη περιγραφή του κανόνα (για οθόνες και αναφορές). */
    public static function describe(?array $rule = null): string
    {
        $r = $rule ?? self::rule();
        $parts = array_map(static fn($b) => self::BOOSTS[$b][0], array_filter($r['boosts'], static fn($b) => !($b === 'urgent' && $r['order'] === 'priority')));
        $parts[] = self::ORDERS[$r['order']];
        return implode(' → ', $parts);
    }

    public function run(): void
    {
        $plan = $this->plan();
        $db = App::db();
        // Γράφονται μόνο όσα άλλαξαν, σε μικρές συναλλαγές (οι υπόλοιπες ενέργειες δεν περιμένουν)
        $curL = [];
        foreach ($db->all('SELECT id, qty_alloc FROM order_lines WHERE tenant_id = {T}') as $r) {
            $curL[(int) $r['id']] = (float) $r['qty_alloc'];
        }
        $curO = [];
        foreach ($db->all('SELECT findoc, availability, fifo_rank FROM orders WHERE tenant_id = {T}') as $r) {
            $curO[(int) $r['findoc']] = [(string) $r['availability'], $r['fifo_rank'] === null ? null : (int) $r['fifo_rank']];
        }
        $ops = [];
        foreach ($plan['orders'] as $o) {
            foreach ($o['alloc'] as $id => $a) {
                if (!array_key_exists((int) $id, $curL) || abs($curL[(int) $id] - (float) $a) > 0.0005) {
                    $ops[] = ['order_lines', ['qty_alloc' => $a], 'id = ?', [$id]];
                }
            }
            $c = $curO[(int) $o['findoc']] ?? null;
            if ($c === null || $c[0] !== (string) $o['av'] || $c[1] !== ($o['rank'] === null ? null : (int) $o['rank'])) {
                $ops[] = ['orders', ['availability' => $o['av'], 'fifo_rank' => $o['rank']], 'findoc = ?', [$o['findoc']]];
            }
        }
        foreach (array_chunk($ops, 200) as $chunk) {
            $db->tx(function (Db $db) use ($chunk) {
                foreach ($chunk as [$t, $data, $where, $args]) {
                    $db->update($t, $data, $where, $args);
                }
            });
        }
    }

    /**
     * Ο υπολογισμός χωρίς εγγραφή: σειρά παραγγελιών, κατανομή ανά γραμμή και ίχνος ανά είδος
     * (ποια παραγγελία πήρε πόσα, πόσα έμειναν) — χρησιμοποιείται και από την «Ανάλυση αποθέματος»
     * και από την προσομοίωση κανόνα πριν την αποθήκευση ($rule).
     * @return array{rule:array, stock:array<int,array{qty:float,start:float}>, orders:list<array>, trace:array<int,list<array>>}
     */
    /**
     * Είδη «παγωμένα» λόγω ανοιχτής απόκλισης αποθέματος → πόσα τεμάχια είναι ήδη μαζεμένα σε τελάρα.
     * @return array<int, float>
     */
    public static function held(): array
    {
        if (!App::config('app.stock_hold', true)) {
            return [];
        }
        $db = App::db();
        $m = array_map('intval', $db->column("SELECT DISTINCT mtrl FROM stock_issues WHERE tenant_id = {T} AND status = 'open'"));
        if (!$m) {
            return [];
        }
        $out = array_fill_keys($m, 0.0);
        foreach ($db->all("SELECT l.mtrl, COALESCE(SUM(l.qty_picked), 0) AS q FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                             WHERE l.tenant_id = {T} AND o.status = 'batched' AND l.mtrl IN (" . Db::in($m) . ') GROUP BY l.mtrl', $m) as $r) {
            $out[(int) $r['mtrl']] = (float) $r['q'];
        }
        return $out;
    }

    public function plan(?array $rule = null): array
    {
        $rule = $rule ?? self::rule();
        $db = App::db();
        $left = $stock = [];
        foreach ($db->all('SELECT mtrl, qty FROM stock WHERE tenant_id = {T}') as $s) {
            $q = (float) $s['qty'];
            $start = max(0.0, $q - $rule['reserve'] - ($rule['reserve_pct'] > 0 ? ceil($q * $rule['reserve_pct'] / 100) : 0));
            $stock[(int) $s['mtrl']] = ['qty' => $q, 'start' => $start];
            $left[(int) $s['mtrl']] = $start;
        }
        // Είδη με ανοιχτή απόκλιση (δεν βρέθηκαν στο ράφι): διαθέσιμα μόνο όσα είναι ήδη στα τελάρα, μέχρι τον έλεγχο
        foreach (self::held() as $m => $inTotes) {
            if (isset($left[$m])) {
                $left[$m] = min($left[$m], $inTotes);
                $stock[$m]['start'] = $left[$m];
                $stock[$m]['held'] = true;
            }
        }
        $orders = $db->all("SELECT o.findoc, o.fincode, o.status, o.packed_at, o.priority, o.trndate, o.customer_name, o.cod_amount, o.courier_code, o.shipment_id,
                                   (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS pcs,
                                   (SELECT COALESCE(SUM(l.lineval), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS val,
                                   (SELECT COUNT(DISTINCT l.mtrl) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS n_items
                              FROM orders o WHERE o.tenant_id = {T} AND o.status IN ('open', 'batched')");
        $lateBefore = \App\Controllers\OrdersController::lateBefore();
        $cut = [];   // λεπτά μέχρι τη σημερινή αναχώρηση ανά μεταφορέα
        $now = time();
        $key = function (array $o) use ($rule, $lateBefore, &$cut, $now): array {
            // Όσες ήδη δουλεύονται δεσμεύουν πρώτες· με αυστηρή δέσμευση μόνο όσες έχουν συσκευαστεί
            $k = [$rule['strict'] ? ($o['packed_at'] !== null ? 0 : 1) : ($o['status'] === 'batched' ? 0 : 1)];
            foreach ($rule['boosts'] as $b) {
                $k[] = match ($b) {
                    'urgent'   => (int) $o['priority'] > 0 ? 0 : 1,
                    'cutoff'   => $cut[$cc = \App\Services\Cutoff::code((string) $o['courier_code'])] ??= \App\Services\Cutoff::rank($cc, $now),
                    'late'     => (string) $o['trndate'] !== '' && (string) $o['trndate'] < $lateBefore ? 0 : 1,
                    'prepaid'  => (float) $o['cod_amount'] > 0 ? 1 : 0,
                    'carriers' => $rule['boost_carriers'] && (in_array(mb_strtoupper((string) $o['courier_code']), $rule['boost_carriers'], true)
                        || in_array((string) $o['shipment_id'], $rule['boost_carriers'], true) || in_array('S:' . $o['shipment_id'], $rule['boost_carriers'], true)) ? 0 : 1,
                    'single'   => (float) $o['pcs'] <= 1 ? 0 : 1,
                    default    => 0,
                };
            }
            $t = strtotime((string) ($o['trndate'] ?: '2000-01-01')) ?: 0;
            $k[] = match ($rule['order']) {
                'small_first' => (float) $o['pcs'],
                'value_desc'  => -(float) $o['val'],
                'value_asc'   => (float) $o['val'],
                'lines_asc'   => (int) $o['n_items'],
                'lifo'        => -$t,
                default       => 0,
            };
            $k[] = $rule['order'] === 'lifo' ? -$t : $t;
            $k[] = $rule['order'] === 'lifo' ? -(int) $o['findoc'] : (int) $o['findoc'];
            return $k;
        };
        $keys = [];
        foreach ($orders as $i => $o) {
            $keys[$i] = $key($o);
        }
        uksort($orders, static fn($a, $b) => $keys[$a] <=> $keys[$b]);
        $lines = [];
        foreach ($db->all("SELECT l.id, l.findoc, l.mtrl, l.qty_open, l.lineval FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                            WHERE l.tenant_id = {T} AND o.status IN ('open', 'batched') ORDER BY l.findoc, l.linenum") as $l) {
            $lines[$l['findoc']][] = $l;
        }
        $rank = $step = 0;
        $out = $trace = [];
        foreach ($orders as $o) {
            $need = $got = $gotVal = 0.0;
            $alloc = $steps = [];
            $try = $left;
            foreach ($lines[$o['findoc']] ?? [] as $l) {
                $m = (int) $l['mtrl'];
                $q = (float) $l['qty_open'];
                $before = max(0.0, $try[$m] ?? 0.0);
                $a = min($q, $before);
                $try[$m] = ($try[$m] ?? 0.0) - $a;
                $alloc[$l['id']] = $a;
                $steps[] = [$m, $q, $before, $a];
                $need += $q;
                $got += $a;
                $gotVal += $q > 0 ? (float) $l['lineval'] * $a / $q : 0;
            }
            $full = $need > 0 && $got >= $need;
            $cover = $need > 0 ? 100 * $got / $need : 0;
            // Ελάχιστη κάλυψη (100% = όλα ή τίποτα): μια ανοιχτή παραγγελία κάτω από το όριο δεν δεσμεύει απόθεμα
            $lowValue = !$full && $got > 0 && $rule['min_partial_value'] > 0 && $gotVal < $rule['min_partial_value'];
            $released = !$full && $o['status'] === 'open' && $got > 0 && ($rule['min_cover'] > 0 && $cover < $rule['min_cover'] || $lowValue);
            if ($released) {
                $alloc = array_map(static fn() => 0.0, $alloc);
            } else {
                $left = $try;
            }
            $step++;
            foreach ($steps as [$m, $q, $before, $a]) {
                $trace[$m][] = ['step' => $step, 'findoc' => (int) $o['findoc'], 'fincode' => $o['fincode'], 'status' => $o['status'],
                    'packed' => $o['packed_at'] !== null, 'need' => $q, 'before' => $before, 'got' => $released ? 0.0 : $a, 'released' => $released && $a > 0];
            }
            // Μερική που δεν δεσμεύει (κάτω από την ελάχιστη κάλυψη) φαίνεται «μερική»· κάτω από την ελάχιστη αξία «καμία»
            $av = $need <= 0 ? 'none' : ($full ? 'full' : ($got > 0 && !$lowValue ? 'partial' : 'none'));
            $out[] = $o + ['step' => $step, 'need' => $need, 'got' => $released ? 0.0 : $got, 'released' => $released, 'av' => $av,
                'alloc' => $alloc, 'rank' => $o['status'] === 'open' ? ++$rank : null];
        }
        return ['rule' => $rule, 'stock' => $stock, 'orders' => $out, 'trace' => $trace];
    }

    /** Σύνοψη αποτελέσματος για σύγκριση κανόνων. */
    public static function summary(array $plan): array
    {
        $s = ['orders' => 0, 'full' => 0, 'partial' => 0, 'none' => 0, 'pcs_full' => 0.0, 'value_full' => 0.0, 'late_full' => 0, 'cod_full' => 0];
        $lateBefore = \App\Controllers\OrdersController::lateBefore();
        foreach ($plan['orders'] as $o) {
            if ($o['status'] !== 'open') {
                continue;
            }
            $s['orders']++;
            $s[$o['av']]++;
            if ($o['av'] === 'full') {
                $s['pcs_full'] += (float) $o['pcs'];
                $s['value_full'] += (float) $o['val'];
                $s['late_full'] += (string) $o['trndate'] < $lateBefore ? 1 : 0;
                $s['cod_full'] += (float) $o['cod_amount'] > 0 ? 1 : 0;
            }
        }
        return $s;
    }
}
