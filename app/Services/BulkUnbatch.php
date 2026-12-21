<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;

/**
 * Μαζική αποδέσμευση παραγγελιών από τα pickings: έλεγχος (τι θα γίνει) και εκτέλεση.
 * Κάθε παραγγελία αποδεσμεύεται ξεχωριστά (Batches::unbatch), ώστε ένα πρόβλημα να μη σταματά τις υπόλοιπες.
 */
final class BulkUnbatch
{
    public const MAX = 500;

    /** Αριθμοί από ελεύθερο κείμενο: κόμμα, κενό, ερωτηματικό ή νέα γραμμή (και στήλη από Excel). Χωρίς διπλούς. */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/u', $text) ?: [] as $t) {
            $t = trim($t, " \t\"'#");
            if ($t !== '' && !isset($out[mb_strtolower($t)])) {
                $out[mb_strtolower($t)] = $t;
            }
        }
        return array_slice(array_values($out), 0, self::MAX);
    }

    /**
     * Τι θα γίνει με κάθε αριθμό. Ταιριάζει πρώτα τον αριθμό παραγγελίας (fincode), μετά το FINDOC.
     * @return list<array{token:string, findoc:?int, fincode:?string, customer:?string, batch:?string, tote:?int, picked:float, ok:bool, reason:string}>
     */
    public static function check(array $tokens): array
    {
        if (!$tokens) {
            return [];
        }
        $db = App::db();
        $sel = 'SELECT o.findoc, o.fincode, o.customer_name, o.status, o.packed_at, o.tote, b.code AS batch_code,
                (SELECT COALESCE(SUM(l.qty_picked), 0) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS picked
            FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id WHERE o.tenant_id = {T} AND ';
        $byCode = [];
        foreach ($db->all($sel . 'o.fincode IN (' . Db::in($tokens) . ')', $tokens) as $o) {
            $byCode[mb_strtolower((string) $o['fincode'])] = $o;
        }
        $nums = array_values(array_filter($tokens, static fn($t) => ctype_digit($t) && !isset($byCode[mb_strtolower($t)])));
        $byId = [];
        if ($nums) {
            foreach ($db->all($sel . 'o.findoc IN (' . Db::in($nums) . ')', array_map('intval', $nums)) as $o) {
                $byId[(string) $o['findoc']] = $o;
            }
        }
        $rows = [];
        $seen = [];
        foreach ($tokens as $t) {
            $o = $byCode[mb_strtolower($t)] ?? $byId[$t] ?? null;
            $r = ['token' => $t, 'findoc' => null, 'fincode' => null, 'customer' => null, 'batch' => null, 'tote' => null, 'picked' => 0.0, 'ok' => false, 'reason' => 'Δεν βρέθηκε παραγγελία με αυτόν τον αριθμό.'];
            if ($o) {
                $r = ['token' => $t, 'findoc' => (int) $o['findoc'], 'fincode' => (string) $o['fincode'], 'customer' => $o['customer_name'], 'batch' => $o['batch_code'],
                    'tote' => $o['tote'] !== null ? (int) $o['tote'] : null, 'picked' => (float) $o['picked'], 'ok' => false, 'reason' => ''];
                if (isset($seen[$r['findoc']])) {
                    $r['reason'] = 'Υπάρχει ήδη στη λίστα (' . $seen[$r['findoc']] . ').';
                } elseif ($o['status'] !== 'batched') {
                    $r['reason'] = match ((string) $o['status']) {
                        'open' => 'Δεν είναι σε picking (εκκρεμεί).',
                        'executed' => 'Έχει ήδη εκτελεστεί.',
                        'closed' => 'Έκλεισε στο SoftOne.',
                        default => 'Δεν είναι σε picking (' . $o['status'] . ').',
                    };
                } elseif (!empty($o['packed_at'])) {
                    $r['reason'] = 'Έχει voucher· ακυρώστε πρώτα το voucher στην εκτέλεση.';
                } else {
                    $r['ok'] = true;
                }
                $seen[$r['findoc']] ??= $t;
            }
            $rows[] = $r;
        }
        return $rows;
    }

    /**
     * Αποδέσμευση όσων περνούν τον έλεγχο (ξανά, τη στιγμή της εκτέλεσης).
     * @return array{released: list<array>, failed: list<array>, returns: list<array>, reason: string, at: string}
     */
    public static function run(array $tokens, string $reason = ''): array
    {
        $reason = mb_substr(trim($reason), 0, 200);
        $released = $failed = $lines = [];
        $svc = new Batches();
        foreach (self::check($tokens) as $r) {
            if (!$r['ok']) {
                $failed[] = $r;
                continue;
            }
            // Τα συλλεγμένα είδη πριν μηδενιστούν: πρέπει να επιστρέψουν στο ράφι
            $picked = App::db()->all('SELECT item_code, item_name, color, size, bin, qty_picked FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND qty_picked > 0', [$r['findoc']]);
            try {
                $svc->unbatch($r['findoc'], array_filter(['bulk' => 1, 'batch' => $r['batch'], 'reason' => $reason]));
            } catch (\RuntimeException $e) {
                $failed[] = ['ok' => false, 'reason' => $e->getMessage()] + $r;
                continue;
            }
            $released[] = $r;
            foreach ($picked as $l) {
                $lines[] = $l + ['fincode' => $r['fincode'], 'tote' => $r['tote'], 'batch' => $r['batch']];
            }
        }
        if ($released) {
            event('unbatch.bulk', null, array_filter(['orders' => count($released), 'failed' => count($failed), 'reason' => $reason]));
        }
        return ['released' => $released, 'failed' => $failed, 'returns' => self::returns($lines), 'reason' => $reason, 'at' => now()];
    }

    /** Λίστα επιστροφής στο ράφι: ανά θέση και είδος, με τα τελάρα από όπου τα παίρνετε. */
    public static function returns(array $lines): array
    {
        $g = [];
        foreach ($lines as $l) {
            $k = ($l['bin'] ?? '') . "\x1f" . $l['item_code'];
            $g[$k] ??= ['bin' => (string) ($l['bin'] ?? ''), 'code' => (string) $l['item_code'], 'name' => (string) ($l['item_name'] ?? ''),
                'color' => (string) ($l['color'] ?? ''), 'size' => (string) ($l['size'] ?? ''), 'qty' => 0.0, 'from' => []];
            $g[$k]['qty'] += (float) $l['qty_picked'];
            $from = ($l['tote'] !== null ? 'T' . $l['tote'] . ' · ' : '') . $l['fincode'];
            $g[$k]['from'][$from] = $from;
        }
        $g = array_values($g);
        usort($g, static fn($a, $b) => [$a['bin'] === '', $a['bin'], $a['code']] <=> [$b['bin'] === '', $b['bin'], $b['code']]);
        return array_map(static fn($x) => ['from' => array_values($x['from'])] + $x, $g);
    }
}
