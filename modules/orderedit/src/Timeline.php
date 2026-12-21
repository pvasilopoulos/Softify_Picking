<?php
declare(strict_types=1);

namespace Modules\Orderedit;

use App\Core\App;
use App\Services\Shortage;

/**
 * Ιστορικό παραγγελίας: ενιαίο χρονολόγιο με τις αλλαγές από την εφαρμογή (αιτήματα) και τα συμβάντα της
 * (SoftOne, αποστολή, picking, ελλείψεις), για φίλτρα / αναζήτηση / ταξινόμηση στη σελίδα επεξεργασίας.
 */
final class Timeline
{
    /** Κατηγορίες: [ετικέτα, εικονίδιο] */
    public const CATS = [
        'edit' => ['Αλλαγές', 'edit'], 'erp' => ['SoftOne', 'database'], 'ship' => ['Αποστολή', 'truck'],
        'pick' => ['Picking', 'box'], 'short' => ['Ελλείψεις', 'alert'], 'other' => ['Άλλα', 'activity'],
    ];

    /** Συμβάντα: τύπος → [κατηγορία, τίτλος, τόνος] */
    private const EVENTS = [
        'execute' => ['erp', 'Εκτέλεση στο SoftOne', 'ok'], 'execute_failed' => ['erp', 'Αποτυχία εκτέλεσης', 'bad'],
        'outbox_manual_done' => ['erp', 'Χειροκίνητη καταχώρηση στο SoftOne', 'info'],
        'voucher' => ['ship', 'Έκδοση voucher', 'ok'], 'voucher_cancel' => ['ship', 'Ακύρωση voucher', 'warn'], 'voucher_error' => ['ship', 'Σφάλμα voucher', 'bad'],
        'carrier_change' => ['ship', 'Αλλαγή μεταφορέα', 'info'], 'pack' => ['ship', 'Συσκευασία', 'ok'], 'track' => ['ship', 'Ενημέρωση αποστολής', 'info'],
        'label_error' => ['ship', 'Σφάλμα ετικέτας', 'bad'], 'print_doc_error' => ['ship', 'Σφάλμα εκτύπωσης παραστατικού', 'bad'],
        'unbatch' => ['pick', 'Αφαίρεση από picking', 'warn'],
        'order.shortage' => ['short', 'Απόφαση έλλειψης', 'warn'], 'order.shortage_msg' => ['short', 'Ενημέρωση πελάτη για έλλειψη', 'info'],
        'order.backorder' => ['short', 'Υπόλοιπο σε νέα παραγγελία', 'info'], 'order.replaced' => ['short', 'Αντικατάσταση παραγγελίας στο SoftOne', 'info'],
    ];

    /**
     * @return list<array{key:string, kind:string, cat:string, at:string, user:string, title:string, detail:string, tone:string, status:string, fields:list<string>, req:?array, act:bool}>
     */
    public static function build(array $o, array $byMl = [], int $limit = 300): array
    {
        $db = App::db();
        $findoc = (int) $o['findoc'];
        $out = [];
        foreach (Edits::list(['findoc' => $findoc], $limit) as $r) {
            $fields = array_values(array_unique(array_map(static fn($i) => Edits::describe($i, $byMl)[0], $r['items'])));
            $out[] = [
                'key' => 'r' . $r['id'], 'kind' => 'edit', 'cat' => 'edit', 'at' => (string) $r['created_at'], 'user' => (string) ($r['user_name'] ?? ''),
                'title' => implode(', ', $fields), 'detail' => (string) ($r['reason'] ?? ''), 'tone' => Edits::STATUS[$r['status']][0] ?? '',
                'status' => (string) $r['status'], 'fields' => $fields, 'req' => $r,
                'act' => in_array($r['status'], ['approval', 'conflict', 'failed', 'uncertain'], true),
            ];
        }
        $refs = array_values(array_unique(array_filter([(string) $findoc, (string) ($o['fincode'] ?? '')], static fn($v) => $v !== '')));
        $rows = $db->all('SELECT e.id, e.at, e.type, e.data, e.summary, u.name AS user_name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
            WHERE e.tenant_id = {T} AND e.ref IN (' . \App\Core\Db::in($refs) . ") AND e.type NOT LIKE 'orderedit%' AND e.type NOT IN ('page', 'sync') ORDER BY e.id DESC LIMIT " . (int) $limit, $refs);
        foreach ($rows as $e) {
            $d = json_decode((string) $e['data'], true) ?: [];
            // Συμβάντα με κωδικό παραγγελίας ως ref που ανήκουν σε άλλη παραγγελία (ίδιος κωδικός) δεν μετρούν
            if (isset($d['findoc']) && (int) $d['findoc'] !== $findoc) {
                continue;
            }
            [$cat, $title, $tone] = self::EVENTS[$e['type']] ?? ['other', (string) ($e['summary'] ?: $e['type']), ''];
            $out[] = ['key' => 'e' . $e['id'], 'kind' => 'event', 'cat' => $cat, 'at' => (string) $e['at'], 'user' => (string) ($e['user_name'] ?? ''),
                'title' => $title, 'detail' => self::detail((string) $e['type'], $d, (string) ($e['summary'] ?? '')), 'tone' => $tone,
                'status' => $tone === 'bad' ? 'failed' : '', 'fields' => [], 'req' => null, 'act' => false];
        }
        // Ορόσημα από την ίδια την παραγγελία
        foreach ([['trndate', 'erp', 'Καταχώρηση στο SoftOne', ''], ['picked_at', 'pick', 'Ολοκληρώθηκε η συλλογή', 'ok'],
                  ['closed_at', 'erp', 'Έκλεισε στο SoftOne', ''], ['reopened_at', 'erp', 'Ξανάνοιξε στο SoftOne', 'warn']] as [$col, $cat, $title, $tone]) {
            if (!empty($o[$col])) {
                $out[] = ['key' => 'm' . $col, 'kind' => 'mile', 'cat' => $cat, 'at' => (string) $o[$col], 'user' => '', 'title' => $title, 'detail' => '',
                    'tone' => $tone, 'status' => '', 'fields' => [], 'req' => null, 'act' => false];
            }
        }
        usort($out, static fn($a, $b) => strcmp($b['at'], $a['at']) ?: strcmp($b['key'], $a['key']));
        return $out;
    }

    /** Σύντομη περιγραφή συμβάντος από τα δεδομένα του. */
    private static function detail(string $type, array $d, string $summary): string
    {
        $arrow = static fn($a, $b) => ($a !== null && $a !== '' ? $a : '—') . ' → ' . ($b !== null && $b !== '' ? $b : '—');
        $p = match ($type) {
            'execute' => [isset($d['doc']) ? 'Παραστατικό ' . $d['doc'] : null, !empty($d['voucher']) ? 'voucher ' . $d['voucher'] : null],
            'execute_failed', 'voucher_error', 'label_error', 'print_doc_error' => [$d['error'] ?? null],
            'outbox_manual_done' => [isset($d['doc']) ? 'Παραστατικό ' . $d['doc'] : null],
            'voucher' => [$d['carrier'] ?? null, $d['number'] ?? null, isset($d['parcels']) ? $d['parcels'] . ((int) $d['parcels'] === 1 ? ' δέμα' : ' δέματα') : null],
            'voucher_cancel', 'pack' => [$d['number'] ?? $d['voucher'] ?? null],
            'carrier_change' => [isset($d['to']) ? $arrow($d['from'] ?? null, $d['to']) : null],
            'track' => [isset($d['to']) ? $arrow($d['from'] ?? null, $d['to']) : null, $d['text'] ?? null],
            'unbatch' => [$d['reason'] ?? null, $d['code'] ?? null],
            'order.shortage' => [Shortage::DECISIONS[$d['decision'] ?? '']['0'] ?? ($d['decision'] ?? null),
                isset($d['short']) ? 'λείπουν ' . (0 + (float) $d['short']) : null, isset($d['picked']) ? 'βρέθηκαν ' . (0 + (float) $d['picked']) : null, !empty($d['auto']) ? 'αυτόματα' : null],
            'order.shortage_msg' => [isset($d['via']) ? 'μέσω ' . $d['via'] : null],
            'order.backorder' => [isset($d['rest']) ? 'υπόλοιπο ' . (is_scalar($d['rest']) ? $d['rest'] : count((array) $d['rest']) . ' γραμμές') : null],
            default => [$summary !== '' ? $summary : null],
        };
        return implode(' · ', array_map('strval', array_filter($p, static fn($v) => $v !== null && $v !== '')));
    }
}
