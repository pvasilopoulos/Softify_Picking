<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;

/**
 * Κατανομή αποθέματος στις εκκρεμείς παραγγελίες (Ρυθμίσεις → Κανόνας διαθεσιμότητας).
 *  - Σειρά προτεραιότητας: fifo (ημερομηνία παραγγελίας), priority (πρώτα οι επείγουσες, μετά FIFO),
 *    small_first (πρώτα οι μικρές παραγγελίες, ώστε να ολοκληρώνονται περισσότερες).
 *  - Απόθεμα ασφαλείας: τόσα τεμάχια ανά είδος δεν δίνονται σε παραγγελίες (π.χ. για το κατάστημα).
 *  - all_or_nothing: απόθεμα δεσμεύεται μόνο από παραγγελίες που καλύπτονται πλήρως· οι μερικές δεν «τρώνε»
 *    απόθεμα από τις επόμενες.
 * Οι παραγγελίες που ήδη δουλεύονται (σε batch) δεσμεύουν πρώτες το απόθεμά τους.
 * availability: full = εξυπηρετείται πλήρως, partial = μερικώς, none = καθόλου.
 */
final class Fifo
{
    public const ORDERS = [
        'fifo'        => 'Σειρά παραγγελίας (FIFO)',
        'priority'    => 'Πρώτα οι επείγουσες, μετά FIFO',
        'small_first' => 'Πρώτα οι μικρές παραγγελίες, μετά FIFO',
    ];

    public static function rule(): array
    {
        $order = (string) App::config('app.alloc_order', 'fifo');
        return [
            'order'   => array_key_exists($order, self::ORDERS) ? $order : 'fifo',
            'reserve' => max(0, (int) App::config('app.stock_reserve', 0)),
            'all_or_nothing' => (bool) App::config('app.alloc_all_or_nothing', false),
            'strict' => Execute::reserveMode() === 'strict',
        ];
    }

    public function run(): void
    {
        $plan = $this->plan();
        App::db()->tx(function (Db $db) use ($plan) {
            foreach ($plan['orders'] as $o) {
                foreach ($o['alloc'] as $id => $a) {
                    $db->update('order_lines', ['qty_alloc' => $a], 'id = ?', [$id]);
                }
                $db->update('orders', ['availability' => $o['av'], 'fifo_rank' => $o['rank']], 'findoc = ?', [$o['findoc']]);
            }
        });
    }

    /**
     * Ο υπολογισμός χωρίς εγγραφή: σειρά παραγγελιών, κατανομή ανά γραμμή και ίχνος ανά είδος
     * (ποια παραγγελία πήρε πόσα, πόσα έμειναν) — χρησιμοποιείται και από την «Ανάλυση αποθέματος».
     * @return array{rule:array, stock:array<int,array{qty:float,start:float}>, orders:list<array>, trace:array<int,list<array>>}
     */
    public function plan(): array
    {
        $rule = self::rule();
        $db = App::db();
        $left = $stock = [];
        foreach ($db->all('SELECT mtrl, qty FROM stock WHERE tenant_id = {T}') as $s) {
            $start = max(0.0, (float) $s['qty'] - $rule['reserve']);
            $stock[(int) $s['mtrl']] = ['qty' => (float) $s['qty'], 'start' => $start];
            $left[(int) $s['mtrl']] = $start;
        }
        // Πρώτες δεσμεύουν όσες ήδη δουλεύονται (σε batch). Με αυστηρή δέσμευση μόνο όσες έχουν συσκευαστεί:
        // μια μεταγενέστερη παραγγελία δεν «κλέβει» το απόθεμα της προηγούμενης επειδή μπήκε πρώτη σε batch.
        $first = $rule['strict'] ? 'CASE WHEN o.packed_at IS NOT NULL THEN 0 ELSE 1 END' : "CASE o.status WHEN 'batched' THEN 0 ELSE 1 END";
        $sort = match ($rule['order']) {
            'priority'    => 'o.priority DESC, ',
            'small_first' => 'pcs ASC, ',
            default       => '',
        };
        $orders = $db->all("SELECT o.findoc, o.fincode, o.status, o.packed_at, o.priority, o.trndate, o.customer_name,
                                   (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS pcs
                              FROM orders o WHERE o.tenant_id = {T} AND o.status IN ('open', 'batched')
                             ORDER BY $first, $sort COALESCE(o.trndate, ''), o.findoc");
        $lines = [];
        foreach ($db->all("SELECT l.id, l.findoc, l.mtrl, l.qty_open FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                            WHERE l.tenant_id = {T} AND o.status IN ('open', 'batched') ORDER BY l.findoc, l.linenum") as $l) {
            $lines[$l['findoc']][] = $l;
        }
        $rank = $step = 0;
        $out = $trace = [];
        foreach ($orders as $o) {
            $need = $got = 0.0;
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
            }
            $full = $need > 0 && $got >= $need;
            // Όλα ή τίποτα: μια μερική (ανοιχτή) παραγγελία δεν δεσμεύει απόθεμα
            $released = $rule['all_or_nothing'] && !$full && $o['status'] === 'open';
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
            $av = $need <= 0 ? 'none' : ($full ? 'full' : ($got > 0 ? 'partial' : 'none'));
            $out[] = $o + ['step' => $step, 'need' => $need, 'got' => $released ? 0.0 : $got, 'released' => $released, 'av' => $av,
                'alloc' => $alloc, 'rank' => $o['status'] === 'open' ? ++$rank : null];
        }
        return ['rule' => $rule, 'stock' => $stock, 'orders' => $out, 'trace' => $trace];
    }
}
