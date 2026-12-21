<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Settings;

/**
 * Παραγγελίες με έλλειψη μετά το picking: απόφαση ανά παραγγελία και ενημέρωση πελάτη.
 *  - partial: φεύγει ό,τι βρέθηκε· το υπόλοιπο, όταν το SoftOne το ξαναδώσει ως εκκρεμές, επιστρέφει στις εκκρεμείς (backorder)
 *  - cancel:  φεύγει ό,τι βρέθηκε· το υπόλοιπο δεν στέλνεται (σημειώνεται «προς κλείσιμο στο SoftOne»)
 *  - wait:    η παραγγελία βγαίνει από το batch και φεύγει ολόκληρη όταν έρθει απόθεμα
 *  - replace: βγαίνει από το batch και περιμένει απάντηση του πελάτη για εναλλακτικό είδος (η αλλαγή γίνεται στο SoftOne)
 */
final class Shortage
{
    public const POLICIES = [
        'ask'     => 'Αποφασίζει ο υπεύθυνος — η Εκτέλεση περιμένει την απόφαση',
        'partial' => 'Μερική αποστολή αυτόματα — το υπόλοιπο επιστρέφει στις εκκρεμείς',
        'wait'    => 'Αναμονή αυτόματα — η παραγγελία φεύγει ολόκληρη όταν έρθει απόθεμα',
    ];

    /** @var array<string, array{0:string, 1:string, 2:string}> τίτλος, περιγραφή, εικονίδιο */
    public const DECISIONS = [
        'partial' => ['Μερική αποστολή', 'Φεύγει ό,τι βρέθηκε. Το υπόλοιπο επιστρέφει στις εκκρεμείς και στέλνεται όταν έρθει απόθεμα.', 'truck'],
        'cancel'  => ['Μερική αποστολή, ακύρωση υπολοίπου', 'Φεύγει ό,τι βρέθηκε. Όσα λείπουν δεν στέλνονται: κλείστε τις γραμμές στο SoftOne.', 'x'],
        'wait'    => ['Αναμονή ολόκληρης', 'Η παραγγελία βγαίνει από το batch, τα τεμάχια επιστρέφουν στο ράφι και φεύγει ολόκληρη όταν έρθει απόθεμα.', 'clock'],
        'replace' => ['Πρόταση αντικατάστασης', 'Βγαίνει από το batch και περιμένει απάντηση του πελάτη για άλλο μέγεθος ή χρώμα. Την αλλαγή την κάνετε στο SoftOne.', 'sync'],
    ];

    public const VIA = ['email' => 'Email', 'sms' => 'SMS', 'viber' => 'Viber', 'copy' => 'Αντιγραφή', 'other' => 'Τηλέφωνο / άλλο'];

    public const PLACEHOLDERS = [
        '{customer}' => 'Ονοματεπώνυμο πελάτη', '{order}' => 'Αριθμός παραγγελίας', '{missing}' => 'Είδη σε έλλειψη (λίστα)',
        '{sent}' => 'Είδη που αποστέλλονται (λίστα)', '{alternatives}' => 'Εναλλακτικές (λίστα)', '{shop}' => 'Όνομα καταστήματος',
    ];

    public static function policy(): string
    {
        $p = (string) App::config('app.short_policy', 'ask');
        return isset(self::POLICIES[$p]) ? $p : 'ask';
    }

    /** Προεπιλεγμένα πρότυπα μηνυμάτων ανά απόφαση. */
    public static function defaults(): array
    {
        $hi = "Αγαπητέ/ή {customer},\n\nσας ευχαριστούμε για την παραγγελία σας {order}.\n";
        $bye = "\n\nΓια οποιαδήποτε απορία είμαστε στη διάθεσή σας.\n{shop}";
        return [
            'partial' => ['subject' => 'Η παραγγελία σας {order} αποστέλλεται τμηματικά',
                'body' => $hi . "Τα παρακάτω είδη αποστέλλονται σήμερα:\n{sent}\n\nΤα παρακάτω δεν είναι διαθέσιμα αυτή τη στιγμή και θα σας τα στείλουμε μόλις έρθουν, χωρίς επιπλέον χρέωση:\n{missing}" . $bye],
            'cancel'  => ['subject' => 'Ενημέρωση για την παραγγελία σας {order}',
                'body' => $hi . "Τα παρακάτω είδη αποστέλλονται σήμερα:\n{sent}\n\nΔυστυχώς τα παρακάτω εξαντλήθηκαν και αφαιρέθηκαν από την παραγγελία σας (δεν θα χρεωθείτε γι' αυτά):\n{missing}" . $bye],
            'wait'    => ['subject' => 'Καθυστέρηση στην παραγγελία σας {order}',
                'body' => $hi . "Κάποια είδη της παραγγελίας σας δεν είναι διαθέσιμα αυτή τη στιγμή:\n{missing}\n\nΘα σας στείλουμε ολόκληρη την παραγγελία μόλις ολοκληρωθεί. Αν προτιμάτε να σας στείλουμε άμεσα όσα είναι διαθέσιμα, απαντήστε μας σε αυτό το μήνυμα." . $bye],
            'replace' => ['subject' => 'Πρόταση για την παραγγελία σας {order}',
                'body' => $hi . "Δυστυχώς τα παρακάτω είδη δεν είναι διαθέσιμα:\n{missing}\n\nΜπορούμε να σας στείλουμε στη θέση τους:\n{alternatives}\n\nΑπαντήστε μας ποιο προτιμάτε ή αν θέλετε να αφαιρεθεί το είδος από την παραγγελία." . $bye],
        ];
    }

    public static function templates(): array
    {
        $t = (array) (App::config('app.short_msg') ?: []);
        $out = [];
        foreach (self::defaults() as $k => $d) {
            $out[$k] = ['subject' => trim((string) ($t[$k]['subject'] ?? '')) ?: $d['subject'], 'body' => trim((string) ($t[$k]['body'] ?? '')) ?: $d['body']];
        }
        return $out;
    }

    public static function shopName(): string
    {
        return trim((string) App::config('app.short_shop', '')) ?: (string) App::config('app.company_name', '');
    }

    /** Γραμμές της παραγγελίας με συλλογή / έλλειψη. */
    public static function lines(int $findoc): array
    {
        return App::db()->all('SELECT id, mtrl, item_code, item_name, model_code, color, size, size_sort, bin, image_url, qty_ordered, qty_open, qty_picked, qty_short, price
            FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum, id', [$findoc]);
    }

    public static function totals(array $lines): array
    {
        $t = ['open' => 0.0, 'picked' => 0.0, 'short' => 0.0];
        foreach ($lines as $l) {
            $t['open'] += (float) $l['qty_open'];
            $t['picked'] += (float) $l['qty_picked'];
            $t['short'] += (float) $l['qty_short'];
        }
        return $t;
    }

    /** Η παραγγελία είναι σε batch, δεν έχει συσκευαστεί, έχει έλλειψη και δεν έχει απόφαση. */
    public static function undecided(array $o, ?float $short = null): bool
    {
        if (($o['status'] ?? '') !== 'batched' || !empty($o['packed_at']) || !empty($o['short_decision'])) {
            return false;
        }
        $short ??= (float) App::db()->value('SELECT COALESCE(SUM(qty_short), 0) FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [(int) $o['findoc']]);
        return $short > 0;
    }

    /** Η Εκτέλεση περιμένει απόφαση (πολιτική «αποφασίζει ο υπεύθυνος»). */
    public static function blocks(array $o, ?float $short = null): bool
    {
        return self::policy() === 'ask' && self::undecided($o, $short);
    }

    /** Επιτρεπτές αποφάσεις: μερική αποστολή μόνο αν μαζεύτηκε κάτι. */
    public static function allowed(array $lines): array
    {
        $t = self::totals($lines);
        return array_values(array_filter(array_keys(self::DECISIONS), static fn($d) => $t['picked'] > 0 || !in_array($d, ['partial', 'cancel'], true)));
    }

    /**
     * Εναλλακτικά είδη (ίδιο μοντέλο, άλλο χρώμα/μέγεθος) με απόθεμα και χωρίς ανοιχτή απόκλιση.
     * @return array<int, list<array{mtrl:int, code:string, color:?string, size:?string, stock:float}>> ανά id γραμμής
     */
    public static function alternatives(array $lines): array
    {
        $db = App::db();
        $out = [];
        foreach ($lines as $l) {
            if ((float) $l['qty_short'] <= 0 || trim((string) $l['model_code']) === '') {
                continue;
            }
            $rows = $db->all("SELECT l.mtrl, MAX(l.item_code) AS code, MAX(l.item_name) AS name, MAX(l.color) AS color, MAX(l.size) AS size, MAX(l.size_sort) AS ss, MAX(s.qty) AS stock
                FROM order_lines l JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl
                WHERE l.tenant_id = {T} AND l.model_code = ? AND l.mtrl <> ? AND s.qty > 0
                  AND NOT EXISTS (SELECT 1 FROM stock_issues i WHERE i.tenant_id = {T} AND i.mtrl = l.mtrl AND i.status = 'open')
                GROUP BY l.mtrl ORDER BY MAX(l.color), MAX(l.size_sort), MAX(l.size) LIMIT 12", [(string) $l['model_code'], (int) $l['mtrl']]);
            foreach ($rows as $r) {
                $out[(int) $l['id']][] = ['mtrl' => (int) $r['mtrl'], 'code' => (string) $r['code'], 'name' => $r['name'], 'color' => $r['color'], 'size' => $r['size'], 'stock' => (float) $r['stock']];
            }
        }
        return $out;
    }

    /**
     * Απόφαση για παραγγελία με έλλειψη.
     * @param list<int> $alts mtrl εναλλακτικών που προτείνονται στον πελάτη (για «replace»)
     * @return array{decision:string, back:float} back = τεμάχια που επιστρέφουν στο ράφι
     */
    public static function decide(int $findoc, string $decision, string $note = '', array $alts = [], bool $auto = false): array
    {
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        if (!isset(self::DECISIONS[$decision])) {
            throw new \RuntimeException('Άγνωστη απόφαση.');
        }
        $lines = self::lines($findoc);
        $t = self::totals($lines);
        if ($o['status'] !== 'batched' || !empty($o['packed_at'])) {
            throw new \RuntimeException('Η παραγγελία δεν είναι σε picking προς εκτέλεση (ίσως συσκευάστηκε ή επέστρεψε στις εκκρεμείς).');
        }
        if ($t['short'] <= 0) {
            throw new \RuntimeException('Η παραγγελία δεν έχει έλλειψη.');
        }
        if (!in_array($decision, self::allowed($lines), true)) {
            throw new \RuntimeException('Δεν μαζεύτηκε κανένα τεμάχιο: μερική αποστολή δεν γίνεται.');
        }
        // Στιγμιότυπο για το μήνυμα και το ιστορικό (η αναμονή μηδενίζει τη συλλογή)
        $snap = array_map(static fn($l) => ['id' => (int) $l['id'], 'mtrl' => (int) $l['mtrl'], 'code' => $l['item_code'], 'name' => $l['item_name'],
            'color' => $l['color'], 'size' => $l['size'], 'open' => (float) $l['qty_open'], 'picked' => (float) $l['qty_picked'], 'short' => (float) $l['qty_short']], $lines);
        $alt = [];
        if ($decision === 'replace' && $alts) {
            $all = self::alternatives($lines);
            foreach ($all as $lineId => $list) {
                foreach ($list as $a) {
                    if (in_array($a['mtrl'], array_map('intval', $alts), true)) {
                        $alt[] = $a + ['for' => $lineId];
                    }
                }
            }
        }
        $back = 0.0;
        if (in_array($decision, ['wait', 'replace'], true)) {
            $back = $t['picked'];
            (new Batches())->unbatch($findoc);
        }
        $db->tx(function (Db $db) use ($findoc, $o, $decision, $snap, $alt, $note, $auto) {
            $db->update('orders', ['short_decision' => $decision, 'short_at' => now(), 'short_by' => $auto ? null : Auth::id(), 'msg_at' => null], 'findoc = ?', [$findoc]);
            $db->insert('short_decisions', ['findoc' => $findoc, 'fincode' => $o['fincode'], 'decision' => $decision, 'auto' => $auto ? 1 : 0,
                'snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE), 'alts' => $alt ? json_encode($alt, JSON_UNESCAPED_UNICODE) : null,
                'note' => mb_substr(trim($note), 0, 255) ?: null, 'user_id' => $auto ? null : Auth::id(), 'created_at' => now()]);
        });
        Audit::log('order.shortage', (string) $o['fincode'], ['findoc' => (int) $findoc, 'batch_id' => $o['batch_id'] ? (int) $o['batch_id'] : null, 'decision' => $decision, 'auto' => $auto, 'short' => $t['short'], 'picked' => $t['picked'], 'alts' => count($alt)],
            'Έλλειψη ' . $o['fincode'] . ': ' . self::DECISIONS[$decision][0] . ($auto ? ' (αυτόματα)' : ''), 'info', 'picking');
        return ['decision' => $decision, 'back' => $back];
    }

    /** Τέλος picking: εφαρμογή αυτόματης πολιτικής στις παραγγελίες με έλλειψη. @return int πόσες */
    public static function applyPolicy(int $batchId): int
    {
        $p = self::policy();
        $rows = App::db()->all("SELECT o.findoc, SUM(l.qty_picked) AS picked FROM orders o JOIN order_lines l ON l.tenant_id = {T} AND l.findoc = o.findoc
            WHERE o.tenant_id = {T} AND o.batch_id = ? AND o.status = 'batched' AND o.packed_at IS NULL AND o.short_decision IS NULL
            GROUP BY o.findoc HAVING SUM(l.qty_short) > 0", [$batchId]);
        $n = 0;
        foreach ($rows as $r) {
            // Τίποτα δεν μαζεύτηκε: δεν υπάρχει τι να σταλεί, άρα αναμονή
            $d = $p === 'wait' || ($p === 'partial' && (float) $r['picked'] <= 0) ? 'wait' : ($p === 'partial' ? 'partial' : null);
            if ($d) {
                try {
                    self::decide((int) $r['findoc'], $d, '', [], true);
                    $n++;
                } catch (\RuntimeException) {
                    // π.χ. συσκευάστηκε στο μεταξύ
                }
            }
        }
        return $n;
    }

    /** Τελευταία απόφαση της παραγγελίας (για το μήνυμα). */
    public static function last(int $findoc): ?array
    {
        $d = App::db()->one('SELECT * FROM short_decisions WHERE tenant_id = {T} AND findoc = ? ORDER BY id DESC LIMIT 1', [$findoc]);
        if ($d) {
            $d['snapshot'] = json_decode((string) $d['snapshot'], true) ?: [];
            $d['alts'] = json_decode((string) $d['alts'], true) ?: [];
        }
        return $d;
    }

    private static function item(array $l, ?float $q = null): string
    {
        $var = trim(implode(' · ', array_filter([$l['color'] ?? null, $l['size'] ?? null], static fn($v) => trim((string) $v) !== '')));
        $q ??= (float) ($l['short'] ?? 0);
        return '• ' . trim((string) ($l['name'] ?? '') ?: (string) ($l['code'] ?? '')) . ($var !== '' ? ' (' . $var . ')' : '') . ($q != 1.0 ? ' × ' . StockFix::q($q) : '');
    }

    /** Κείμενο μηνύματος από το πρότυπο της απόφασης. @return array{subject:string, body:string, email:?string, phone:?string}|null */
    public static function message(int $findoc): ?array
    {
        $o = App::db()->one('SELECT findoc, fincode, customer_name, email, phone FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
        $d = self::last($findoc);
        if (!$o || !$d) {
            return null;
        }
        $tpl = self::templates()[$d['decision']] ?? null;
        if (!$tpl) {
            return null;
        }
        $missing = $sent = $alts = [];
        foreach ($d['snapshot'] as $l) {
            if ($l['short'] > 0) {
                $missing[] = self::item($l, $l['short']);
            }
            if ($l['picked'] > 0) {
                $sent[] = self::item($l, $l['picked']);
            }
        }
        foreach ($d['alts'] as $a) {
            $alts[] = self::item($a + ['name' => $a['code'] ?? ''], 1.0);
        }
        $vars = ['{customer}' => trim((string) $o['customer_name']) ?: 'πελάτη', '{order}' => (string) $o['fincode'],
            '{missing}' => implode("\n", $missing) ?: '—', '{sent}' => implode("\n", $sent) ?: '—',
            '{alternatives}' => implode("\n", $alts) ?: '(θα σας προτείνουμε εναλλακτικές τηλεφωνικά)', '{shop}' => self::shopName()];
        return ['subject' => strtr($tpl['subject'], $vars), 'body' => rtrim(strtr($tpl['body'], $vars)), 'email' => $o['email'] ?: null, 'phone' => $o['phone'] ?: null];
    }

    public static function markSent(int $findoc, string $via): void
    {
        $via = isset(self::VIA[$via]) ? $via : 'other';
        $db = App::db();
        $d = $db->one('SELECT id, fincode FROM short_decisions WHERE tenant_id = {T} AND findoc = ? ORDER BY id DESC LIMIT 1', [$findoc]) ?? throw new \RuntimeException('Δεν υπάρχει απόφαση για την παραγγελία.');
        $db->update('short_decisions', ['msg_at' => now(), 'msg_via' => $via, 'msg_by' => Auth::id()], 'id = ?', [(int) $d['id']]);
        $db->update('orders', ['msg_at' => now()], 'findoc = ?', [$findoc]);
        Audit::log('order.shortage_msg', (string) $d['fincode'], ['findoc' => (int) $findoc, 'via' => $via], 'Ενημέρωση πελάτη ' . $d['fincode'] . ' (' . self::VIA[$via] . ')', 'info', 'picking');
    }

    /**
     * Συγχρονισμός: παραγγελία που άλλαξε στο SoftOne.
     *  - εκτελέστηκε με μερική αποστολή και το SoftOne δίνει ακόμη υπόλοιπο → ξανά εκκρεμής (backorder)
     *  - εκτελέστηκε με ακύρωση υπολοίπου → «προς κλείσιμο στο SoftOne»
     *  - περίμενε απάντηση για αντικατάσταση και άλλαξαν τα είδη → η πρόταση ολοκληρώθηκε
     * @param array{status:string, short_decision:?string, fincode:string, erp_doc:?string}|null $prev
     * @param list<int> $prevMtrl
     */
    public static function onSync(Db $db, ?array $prev, int $findoc, array $prevMtrl, string $now): void
    {
        if (!$prev || !$prev['short_decision']) {
            return;
        }
        if ($prev['status'] === 'executed') {
            $rest = (float) $db->value('SELECT COALESCE(SUM(qty_open), 0) FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
            if ($rest <= 0) {
                return;
            }
            if ($prev['short_decision'] === 'cancel') {
                $db->run("UPDATE orders SET remainder = 'close' WHERE tenant_id = {T} AND findoc = ?", [$findoc]);
                return;
            }
            if ($prev['short_decision'] === 'partial') {
                $db->run("UPDATE orders SET status = 'open', batch_id = NULL, tote = NULL, picked_at = NULL, packed_at = NULL, executed_at = NULL, voucher = NULL,
                    erp_doc = NULL, erp_findoc = NULL, short_decision = NULL, short_at = NULL, short_by = NULL, msg_at = NULL, remainder = NULL,
                    backorder = backorder + 1, reopened_at = ? WHERE tenant_id = {T} AND findoc = ? AND status = 'executed'", [$now, $findoc]);
                $db->run('UPDATE order_lines SET qty_picked = 0, qty_short = 0, qty_checked = 0, qty_alloc = 0 WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
                Audit::log('order.backorder', (string) $prev['fincode'], ['findoc' => $findoc, 'rest' => $rest, 'doc' => $prev['erp_doc']],
                    'Υπόλοιπο παραγγελίας ' . $prev['fincode'] . ' (' . StockFix::q($rest) . ' τεμ.) επέστρεψε στις εκκρεμείς', 'info', 'picking');
            }
            return;
        }
        if ($prev['status'] === 'open' && $prev['short_decision'] === 'replace') {
            $now2 = array_map('intval', $db->column('SELECT mtrl FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY mtrl', [$findoc]));
            sort($prevMtrl);
            if ($now2 !== $prevMtrl) {
                $db->run('UPDATE orders SET short_decision = NULL WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
                Audit::log('order.replaced', (string) $prev['fincode'], ['findoc' => $findoc], 'Η παραγγελία ' . $prev['fincode'] . ' άλλαξε στο SoftOne μετά την πρόταση αντικατάστασης', 'info', 'picking');
            }
        }
    }

    /** Μετά τον συγχρονισμό: όσες δεν είναι πια εκκρεμείς στο SoftOne δεν έχουν υπόλοιπο προς κλείσιμο. */
    public static function afterSync(Db $db, string $now): void
    {
        $db->run("UPDATE orders SET remainder = NULL WHERE tenant_id = {T} AND remainder = 'close' AND seen_at < ?", [$now]);
    }

    /** Πίνακας για τις «Ελλείψεις»: παραγγελίες ανά κατάσταση. */
    public static function board(): array
    {
        $db = App::db();
        $cols = 'o.findoc, o.fincode, o.customer_name, o.email, o.phone, o.trndate, o.status, o.batch_id, o.tote, o.short_decision, o.short_at, o.msg_at, o.backorder, o.availability, b.code AS batch';
        $join = 'LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id';
        $sum = '(SELECT COALESCE(SUM(qty_short), 0) FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = o.findoc) AS short,
                (SELECT COALESCE(SUM(qty_picked), 0) FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = o.findoc) AS picked,
                (SELECT COALESCE(SUM(qty_open), 0) FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = o.findoc) AS qty';
        return [
            'decide'  => $db->all("SELECT $cols, $sum FROM orders o $join WHERE o.tenant_id = {T} AND o.status = 'batched' AND o.packed_at IS NULL AND o.short_decision IS NULL
                                    AND EXISTS (SELECT 1 FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = o.findoc AND x.qty_short > 0) ORDER BY o.trndate"),
            'ship'    => $db->all("SELECT $cols, $sum FROM orders o $join WHERE o.tenant_id = {T} AND o.status = 'batched' AND o.short_decision IN ('partial', 'cancel') ORDER BY o.short_at DESC"),
            'wait'    => $db->all("SELECT $cols, $sum FROM orders o $join WHERE o.tenant_id = {T} AND o.status = 'open' AND o.short_decision = 'wait' ORDER BY o.trndate"),
            'reply'   => $db->all("SELECT $cols, $sum FROM orders o $join WHERE o.tenant_id = {T} AND o.status = 'open' AND o.short_decision = 'replace' ORDER BY o.short_at"),
            'back'    => $db->all("SELECT $cols, $sum FROM orders o $join WHERE o.tenant_id = {T} AND o.status IN ('open', 'batched') AND o.backorder > 0 AND o.short_decision IS NULL ORDER BY o.reopened_at"),
            'close'   => $db->all("SELECT $cols, $sum FROM orders o $join WHERE o.tenant_id = {T} AND o.remainder = 'close' ORDER BY o.executed_at"),
        ];
    }

    /** Πόσες περιμένουν ενέργεια (για το σήμα στο μενού). */
    public static function attention(): int
    {
        return (int) App::db()->value("SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND ((o.status = 'batched' AND o.packed_at IS NULL AND o.short_decision IS NULL
            AND EXISTS (SELECT 1 FROM order_lines x WHERE x.tenant_id = {T} AND x.findoc = o.findoc AND x.qty_short > 0)) OR o.remainder = 'close')");
    }
}
