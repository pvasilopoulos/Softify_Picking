<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Τελάρα ανά batch (Ρυθμίσεις → Εκτέλεση → Picking):
 *  - order:  ένα τελάρο ανά παραγγελία (T1, T2…)
 *  - shared: έως N παραγγελίες στο ίδιο τελάρο (χωρίζονται στη συσκευασία)
 *  - single: όλα σε ένα τελάρο / καρότσι (συλλογή χύμα, διαλογή στη συσκευασία)
 */
final class Totes
{
    public const MODES = [
        'order'  => ['Ένα τελάρο ανά παραγγελία', 'Κάθε παραγγελία στο δικό της τελάρο· οι παραγγελίες βγαίνουν έτοιμες για συσκευασία.'],
        'shared' => ['Πολλές παραγγελίες ανά τελάρο', 'Έως N παραγγελίες μοιράζονται ένα τελάρο· χωρίζονται στη συσκευασία με scan.'],
        'single' => ['Όλα σε ένα τελάρο', 'Ο picker τα ρίχνει όλα μαζί (χύμα)· η διαλογή ανά παραγγελία γίνεται στη συσκευασία.'],
    ];
    public const ORDER = [
        'findoc'   => 'Σειρά παραστατικού',
        'priority' => 'Πρώτα τα επείγοντα',
        'carrier'  => 'Ανά μεταφορέα (μαζί οι ίδιου μεταφορέα)',
    ];

    /** @return array{mode:string, max:int, per:int, order:string} */
    public static function config(): array
    {
        $c = (array) (App::config('app.totes') ?: []);
        return [
            'mode' => array_key_exists((string) ($c['mode'] ?? ''), self::MODES) ? (string) $c['mode'] : 'order',
            'max' => max(1, min(200, (int) ($c['max'] ?? App::config('app.batch_max', 30)))),
            'per' => max(2, min(50, (int) ($c['per'] ?? 2))),
            'order' => array_key_exists((string) ($c['order'] ?? ''), self::ORDER) ? (string) $c['order'] : 'findoc',
        ];
    }

    public static function fromInput(array $in): array
    {
        return [
            'mode' => array_key_exists((string) ($in['tote_mode'] ?? ''), self::MODES) ? (string) $in['tote_mode'] : 'order',
            'max' => max(1, min(200, (int) ($in['tote_max'] ?? 30))),
            'per' => max(2, min(50, (int) ($in['tote_per'] ?? 2))),
            'order' => array_key_exists((string) ($in['tote_order'] ?? ''), self::ORDER) ? (string) $in['tote_order'] : 'findoc',
        ];
    }

    /** Πόσες παραγγελίες χωράει ένα batch: όριο παραγγελιών και χωρητικότητα τελάρων. */
    public static function capacity(?array $c = null): int
    {
        $c ??= self::config();
        $orders = max(1, (int) App::config('app.batch_max', 30));
        return match ($c['mode']) {
            'single' => $orders,
            'shared' => min($orders, $c['max'] * $c['per']),
            default => min($orders, $c['max']),
        };
    }

    /**
     * Αριθμός τελάρου ανά παραγγελία.
     * @param list<array{findoc:int|string, priority?:mixed, courier_code?:?string}> $orders
     * @return array<int,int> findoc → τελάρο
     */
    public static function assign(array $orders, ?array $c = null): array
    {
        $c ??= self::config();
        usort($orders, static function ($a, $b) use ($c) {
            $k = match ($c['order']) {
                'priority' => (int) !empty($b['priority']) <=> (int) !empty($a['priority']),
                'carrier' => strcmp((string) ($a['courier_code'] ?? ''), (string) ($b['courier_code'] ?? '')),
                default => 0,
            };
            return $k ?: (int) $a['findoc'] <=> (int) $b['findoc'];
        });
        $out = [];
        $tote = 0;
        $inTote = 0;
        $prevCarrier = null;
        foreach ($orders as $o) {
            $carrier = (string) ($o['courier_code'] ?? '');
            $new = match ($c['mode']) {
                'single' => $tote === 0,
                // Πολλές ανά τελάρο: γεμίζει έως N· στην ταξινόμηση ανά μεταφορέα δεν μπλέκονται μεταφορείς στο ίδιο τελάρο
                'shared' => $tote === 0 || $inTote >= $c['per'] || ($c['order'] === 'carrier' && $carrier !== $prevCarrier),
                default => true,
            };
            if ($new) {
                $tote++;
                $inTote = 0;
            }
            $inTote++;
            $prevCarrier = $carrier;
            $out[(int) $o['findoc']] = $tote;
        }
        if ($tote > $c['max'] && $c['mode'] !== 'single') {
            throw new \RuntimeException("Χρειάζονται $tote τελάρα αλλά το batch έχει το πολύ {$c['max']}. Επιλέξτε λιγότερες παραγγελίες.");
        }
        return $out;
    }

    /** Τρόπος ενός υπάρχοντος batch, από τα δεδομένα του (ανεξάρτητα από τυχόν αλλαγή ρυθμίσεων). */
    public static function modeOf(int $orders, int $totes): string
    {
        return $orders > 1 && $totes === 1 ? 'single' : ($totes < $orders ? 'shared' : 'order');
    }
}
