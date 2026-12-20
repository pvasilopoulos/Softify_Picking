<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\App;
use App\Core\Db;

/**
 * Βοηθός «Ρώτα το Softify»: απαντά σε ερωτήσεις διαβάζοντας τα δεδομένα της εφαρμογής μέσω εργαλείων ΜΟΝΟ ανάγνωσης.
 * Κάθε εργαλείο ελέγχει το δικαίωμα του χρήστη· τα προσωπικά δεδομένα γίνονται ψευδώνυμα πριν σταλούν.
 */
final class Assistant
{
    public const MAX_TURNS = 8;
    public const HISTORY = 12;

    /** @return list<array{name:string, description:string, input_schema:array, perm:string}> */
    public static function tools(): array
    {
        $obj = static fn(array $props, array $req = []) => ['type' => 'object', 'properties' => (object) $props, 'required' => $req, 'additionalProperties' => false];
        $all = [
            ['name' => 'today_kpis', 'perm' => 'orders.view', 'description' => 'Σημερινή εικόνα: εκκρεμείς / σε batch / εκτελεσμένες παραγγελίες, τεμάχια που μαζεύτηκαν, ελλείψεις, ενεργά picking, σφάλματα SoftOne. Χωρίς παραμέτρους.',
                'input_schema' => $obj([])],
            ['name' => 'search_orders', 'perm' => 'orders.view', 'description' => 'Αναζήτηση παραγγελιών. status: open (εκκρεμείς), batched (σε picking), closed. carrier: κωδικός ή όνομα μεταφορέα. older_than_days: παλαιότερες από Ν ημέρες. text: κωδικός παραγγελίας, πελάτης ή σημειώσεις. Έως 50 αποτελέσματα.',
                'input_schema' => $obj(['status' => ['type' => 'string', 'enum' => ['open', 'batched', 'closed', 'any']], 'carrier' => ['type' => 'string'], 'older_than_days' => ['type' => 'integer'],
                    'text' => ['type' => 'string'], 'only_short' => ['type' => 'boolean'], 'only_priority' => ['type' => 'boolean'], 'limit' => ['type' => 'integer']])],
            ['name' => 'get_order', 'perm' => 'orders.view', 'description' => 'Πλήρη στοιχεία μίας παραγγελίας με τις γραμμές της (είδος, θέση, ποσότητες, ελλείψεις) και τις αποφάσεις για ελλείψεις. order: κωδικός (fincode) ή αριθμός (findoc).',
                'input_schema' => $obj(['order' => ['type' => 'string']], ['order'])],
            ['name' => 'list_batches', 'perm' => 'orders.view', 'description' => 'Picking (batches): κωδικός, picker, παραγγελίες, τεμάχια, πρόοδος. status: open ή closed· days: πόσες ημέρες πίσω (προεπιλογή 2).',
                'input_schema' => $obj(['status' => ['type' => 'string', 'enum' => ['open', 'closed', 'any']], 'days' => ['type' => 'integer']])],
            ['name' => 'picker_stats', 'perm' => 'batches.view_all', 'description' => 'Παραγωγικότητα ανά picker για ημερομηνίες (YYYY-MM-DD): τεμάχια, σαρώσεις, λάθη σάρωσης, ελλείψεις, ώρες, τεμάχια/ώρα. Προεπιλογή: σήμερα.',
                'input_schema' => $obj(['from' => ['type' => 'string'], 'to' => ['type' => 'string']])],
            ['name' => 'stock_lookup', 'perm' => 'orders.view', 'description' => 'Απόθεμα είδους: κωδικός, barcode, μοντέλο ή περιγραφή. Δίνει απόθεμα κατανομής, άλλους χώρους, θέση και ανοιχτή ζήτηση.',
                'input_schema' => $obj(['query' => ['type' => 'string']], ['query'])],
            ['name' => 'shortages', 'perm' => 'orders.view', 'description' => 'Παραγγελίες με ελλείψεις και η απόφαση για καθεμία (μερική, αναμονή, ακύρωση, αντικατάσταση ή χωρίς απόφαση).',
                'input_schema' => $obj(['limit' => ['type' => 'integer']])],
            ['name' => 'soft1_errors', 'perm' => 'soft1.monitor', 'description' => 'Πρόσφατα σφάλματα επικοινωνίας με το SoftOne (εκκρεμότητες outbox και αποτυχημένες κλήσεις).',
                'input_schema' => $obj(['limit' => ['type' => 'integer']])],
        ];
        return array_values(array_filter($all, static fn($t) => can($t['perm'])));
    }

    /**
     * Ερώτηση του χρήστη → απάντηση (με εργαλεία). Το ιστορικό κρατά μόνο τα κείμενα των προηγούμενων γύρων.
     * @param list<array{role:string, text:string}> $history
     * @return array{answer:string, tools:list<string>, cost:float}
     */
    public static function ask(string $question, array $history = [], string $page = ''): array
    {
        $pii = Pii::make();
        $tools = self::tools();
        $messages = [];
        foreach (array_slice($history, -self::HISTORY) as $h) {
            $messages[] = ['role' => $h['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $pii->text($h['text'])];
        }
        $messages[] = ['role' => 'user', 'content' => $pii->text($question)];
        $system = Ai::preamble()
            . "Είσαι ο βοηθός μέσα στην εφαρμογή. Για ερωτήσεις για δεδομένα (παραγγελίες, picking, απόθεμα, ελλείψεις, ομάδα, SoftOne) χρησιμοποίησε τα εργαλεία· ποτέ μην απαντάς από μνήμης.\n"
            . "Τα εργαλεία μόνο διαβάζουν. Αν ο χρήστης ζητήσει ενέργεια (δημιουργία batch, απόφαση, αποστολή), εξήγησε πού γίνεται στην εφαρμογή.\n"
            . "Μορφή: σύντομες παράγραφοι ή λίστες με «- », **έντονα** για αριθμούς-κλειδιά. Αναφέρου στις παραγγελίες με τον κωδικό τους.\n"
            . 'Σήμερα: ' . date('Y-m-d H:i') . ($page !== '' ? ' · ο χρήστης βρίσκεται στη σελίδα ' . mb_substr($page, 0, 80) : '');
        $used = [];
        $cost = 0.0;
        for ($i = 0; $i < self::MAX_TURNS; $i++) {
            $r = Ai::call('assistant', ['system' => $system, 'messages' => $messages, 'tools' => $tools, 'effort' => 'medium', 'max_tokens' => 6000]);
            $cost += $r['cost'];
            $calls = array_values(array_filter($r['content'], static fn($b) => $b['type'] === 'tool_use'));
            if ($r['stop'] !== 'tool_use' || !$calls) {
                return ['answer' => $pii->restore(trim($r['text'])) ?: 'Δεν βρήκα απάντηση.', 'tools' => array_values(array_unique($used)), 'cost' => $cost];
            }
            $messages[] = ['role' => 'assistant', 'content' => $r['raw']];
            $results = [];
            foreach ($calls as $c) {
                $used[] = $c['name'];
                try {
                    $out = json_encode($pii->row(self::run($c['name'], (array) $c['input'])), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $c['id'], 'content' => mb_substr((string) $out, 0, 60000)];
                } catch (\Throwable $e) {
                    $results[] = ['type' => 'tool_result', 'toolUseID' => $c['id'], 'content' => 'Σφάλμα: ' . $e->getMessage(), 'isError' => true];
                }
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }
        return ['answer' => 'Η ερώτηση χρειάστηκε πολλά βήματα· δοκιμάστε πιο συγκεκριμένη διατύπωση.', 'tools' => array_values(array_unique($used)), 'cost' => $cost];
    }

    /** Εκτέλεση εργαλείου (μόνο ανάγνωση, με έλεγχο δικαιώματος). */
    public static function run(string $name, array $in): array
    {
        $tool = null;
        foreach (self::tools() as $t) {
            if ($t['name'] === $name) {
                $tool = $t;
            }
        }
        if ($tool === null) {
            throw new \RuntimeException('Το εργαλείο δεν είναι διαθέσιμο για αυτόν τον χρήστη.');
        }
        $db = App::db();
        $lim = static fn($v, int $def, int $max) => max(1, min($max, (int) ($v ?: $def)));
        $money = can('prices.view');
        switch ($name) {
            case 'today_kpis':
                $d = date('Y-m-d 00:00:00');
                return [
                    'open_orders' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
                    'open_full_stock' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full'"),
                    'in_picking' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched'"),
                    'executed_today' => (int) $db->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND executed_at >= ?', [$d]),
                    'new_today' => (int) $db->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND trndate >= ?', [$d]),
                    'pieces_picked_today' => (float) $db->value("SELECT COALESCE(SUM(qty), 0) FROM pick_events WHERE tenant_id = {T} AND at >= ? AND result = 'ok'", [$d]),
                    'open_batches' => (int) $db->value("SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND status = 'open'"),
                    'orders_with_shortage' => (int) $db->value("SELECT COUNT(DISTINCT o.findoc) FROM orders o JOIN order_lines l ON l.tenant_id = {T} AND l.findoc = o.findoc WHERE o.tenant_id = {T} AND o.status = 'batched' AND l.qty_short > 0"),
                    'oldest_open_order' => $db->value("SELECT MIN(trndate) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
                    'soft1_pending_errors' => (int) $db->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND status NOT IN ('done', 'cancelled') AND last_error IS NOT NULL"),
                ];
            case 'search_orders':
                $w = ['o.tenant_id = {T}'];
                $p = [];
                $st = (string) ($in['status'] ?? 'open');
                if ($st !== 'any') {
                    $w[] = 'o.status = ?';
                    $p[] = $st;
                }
                if (($c = trim((string) ($in['carrier'] ?? ''))) !== '') {
                    $w[] = '(o.courier_code LIKE ? OR o.courier_name LIKE ? OR o.carrier LIKE ?)';
                    array_push($p, "%$c%", "%$c%", "%$c%");
                }
                if (($n = (int) ($in['older_than_days'] ?? 0)) > 0) {
                    $w[] = 'o.trndate < ?';
                    $p[] = date('Y-m-d H:i:s', time() - $n * 86400);
                }
                if (($t = trim((string) ($in['text'] ?? ''))) !== '') {
                    $w[] = '(o.fincode LIKE ? OR o.customer_name LIKE ? OR o.comments LIKE ?)';
                    array_push($p, "%$t%", "%$t%", "%$t%");
                }
                if (!empty($in['only_priority'])) {
                    $w[] = 'o.priority > 0';
                }
                if (!empty($in['only_short'])) {
                    $w[] = 'EXISTS (SELECT 1 FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc AND l.qty_short > 0)';
                }
                $p[] = $lim($in['limit'] ?? 0, 25, 50);
                $rows = $db->all('SELECT o.findoc, o.fincode, o.trndate, o.customer_name, o.ship_city, o.courier_name, o.status, o.availability, o.priority, o.cod_amount, o.comments, o.short_decision, b.code AS batch,
                        (SELECT SUM(l.qty_open) FROM order_lines l WHERE l.tenant_id = {T} AND l.findoc = o.findoc) AS pieces
                    FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id WHERE ' . implode(' AND ', $w) . ' ORDER BY o.priority DESC, o.trndate LIMIT ?', $p);
                return ['count' => count($rows), 'orders' => array_map(static fn($r) => $money ? $r : array_diff_key($r, ['cod_amount' => 1]), $rows)];
            case 'get_order':
                $q = trim((string) ($in['order'] ?? ''));
                $o = $db->one('SELECT o.*, b.code AS batch FROM orders o LEFT JOIN batches b ON b.tenant_id = {T} AND b.id = o.batch_id WHERE o.tenant_id = {T} AND (o.fincode = ? OR o.findoc = ?) LIMIT 1',
                    [$q, ctype_digit($q) ? (int) $q : -1]);
                if (!$o) {
                    return ['error' => 'Δεν βρέθηκε παραγγελία ' . $q];
                }
                $keep = ['findoc', 'fincode', 'trndate', 'customer_name', 'phone', 'email', 'ship_city', 'ship_zip', 'courier_name', 'payment_name', 'priority', 'comments', 'status',
                    'availability', 'batch', 'tote', 'picked_at', 'packed_at', 'executed_at', 'voucher', 'short_decision', 'erp_doc', 'ai_flags'];
                if ($money) {
                    array_push($keep, 'cod_amount', 'total');
                }
                $lines = $db->all('SELECT item_code, item_name, color, size, bin, qty_open, qty_picked, qty_short, qty_checked' . ($money ? ', lineval' : '') . ' FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum', [(int) $o['findoc']]);
                $dec = $db->all('SELECT decision, auto, note, created_at, msg_via FROM short_decisions WHERE tenant_id = {T} AND findoc = ? ORDER BY id DESC LIMIT 5', [(int) $o['findoc']]);
                return ['order' => array_intersect_key($o, array_flip($keep)), 'lines' => $lines, 'shortage_decisions' => $dec];
            case 'list_batches':
                $st = (string) ($in['status'] ?? 'open');
                $p = [date('Y-m-d H:i:s', time() - $lim($in['days'] ?? 0, 2, 60) * 86400)];
                $w = 'b.tenant_id = {T} AND b.created_at >= ?' . ($st === 'any' ? '' : ' AND b.status = ?');
                if ($st !== 'any') {
                    $p[] = $st;
                }
                return ['batches' => $db->all("SELECT b.code, b.status, b.created_at, b.closed_at, u.name AS picker,
                        (SELECT COUNT(*) FROM orders o WHERE o.tenant_id = {T} AND o.batch_id = b.id) AS orders,
                        (SELECT COALESCE(SUM(l.qty_open), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = b.id) AS pieces,
                        (SELECT COALESCE(SUM(l.qty_picked + l.qty_short), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.batch_id = b.id) AS done
                    FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id WHERE $w ORDER BY b.id DESC LIMIT 40", $p)];
            case 'picker_stats':
                return self::pickerStats((string) ($in['from'] ?? date('Y-m-d')), (string) ($in['to'] ?? ''));
            case 'stock_lookup':
                $q = trim((string) ($in['query'] ?? ''));
                $rows = $db->all('SELECT l.mtrl, MAX(l.item_code) AS code, MAX(l.item_name) AS name, MAX(l.model_code) AS model, MAX(l.color) AS color, MAX(l.size) AS size, MAX(l.bin) AS bin,
                        MAX(s.qty) AS stock, MAX(s.stores) AS stores
                    FROM order_lines l LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl
                    WHERE l.tenant_id = {T} AND (l.item_code LIKE ? OR l.barcode = ? OR l.model_code LIKE ? OR l.item_name LIKE ?) GROUP BY l.mtrl ORDER BY MAX(l.item_code) LIMIT 30',
                    ["%$q%", $q, "$q%", "%$q%"]);
                foreach ($rows as &$r) {
                    $r['stores'] = json_decode((string) $r['stores'], true) ?: null;
                    $r['open_demand'] = (float) $db->value("SELECT COALESCE(SUM(l.qty_open - l.qty_picked - l.qty_short), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                        WHERE l.tenant_id = {T} AND l.mtrl = ? AND o.status IN ('open', 'batched')", [(int) $r['mtrl']]);
                }
                unset($r);
                return ['main_store' => \App\Services\Stores::mainName(), 'items' => $rows];
            case 'shortages':
                return ['orders' => $db->all("SELECT o.fincode, o.status, o.short_decision, o.short_at, o.batch_id, SUM(l.qty_short) AS short, SUM(l.qty_picked) AS picked
                    FROM orders o JOIN order_lines l ON l.tenant_id = {T} AND l.findoc = o.findoc
                    WHERE o.tenant_id = {T} AND (l.qty_short > 0 OR o.backorder = 1) AND o.status IN ('open', 'batched')
                    GROUP BY o.findoc, o.fincode, o.status, o.short_decision, o.short_at, o.batch_id ORDER BY o.short_at DESC LIMIT ?", [$lim($in['limit'] ?? 0, 30, 80)])];
            case 'soft1_errors':
                $n = $lim($in['limit'] ?? 0, 15, 40);
                return [
                    'outbox' => $db->all("SELECT id, kind, findoc, status, attempts, last_error, created_at FROM outbox WHERE tenant_id = {T} AND status NOT IN ('done', 'cancelled') ORDER BY id DESC LIMIT ?", [$n]),
                    'failed_calls' => $db->all('SELECT at, service, ms, error FROM soft1_log WHERE tenant_id = {T} AND ok = 0 ORDER BY id DESC LIMIT ?', [$n]),
                ];
        }
        throw new \RuntimeException('Άγνωστο εργαλείο.');
    }

    /** Παραγωγικότητα ανά picker (χρησιμοποιείται και από την ημερήσια σύνοψη). */
    public static function pickerStats(string $from, string $to = ''): array
    {
        $f = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : date('Y-m-d');
        $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : $f;
        $rows = App::db()->all("SELECT u.name AS picker, SUM(CASE WHEN e.result = 'ok' THEN e.qty ELSE 0 END) AS pieces, COUNT(*) AS scans,
                SUM(CASE WHEN e.result IN ('wrong', 'unknown', 'extra') THEN 1 ELSE 0 END) AS scan_errors, SUM(CASE WHEN e.result = 'short' THEN e.qty ELSE 0 END) AS shorts,
                MIN(e.at) AS first_at, MAX(e.at) AS last_at, COUNT(DISTINCT e.batch_id) AS batches
            FROM pick_events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
            WHERE e.tenant_id = {T} AND e.at >= ? AND e.at <= ? GROUP BY u.name ORDER BY pieces DESC", [$f . ' 00:00:00', $t . ' 23:59:59']);
        foreach ($rows as &$r) {
            $h = max(0.1, (strtotime((string) $r['last_at']) - strtotime((string) $r['first_at'])) / 3600);
            $r['hours'] = round($h, 1);
            $r['pieces_per_hour'] = round((float) $r['pieces'] / $h, 1);
        }
        unset($r);
        return ['from' => $f, 'to' => $t, 'pickers' => $rows];
    }
}
