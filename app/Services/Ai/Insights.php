<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\App;
use App\Services\PickList;
use App\Services\Shortage;
use App\Services\Stores;
use App\Services\Totes;

/**
 * Προτάσεις AI ανά περιοχή της εφαρμογής. Όλες επιστρέφουν προτάσεις· καμία δεν αλλάζει παραγγελίες ή στέλνει κάτι.
 * Εξαίρεση: οι ετικέτες σημειώσεων αποθηκεύονται στην παραγγελία (ai_flags) ως ενημερωτικό στοιχείο.
 */
final class Insights
{
    public const FLAG_KEYS = [
        'gift' => '🎁 Δώρο', 'no_price' => 'Χωρίς τιμή στο δέμα', 'delivery_time' => '🕔 Ώρα παράδοσης', 'call_first' => '📞 Τηλέφωνο πριν', 'address' => '📍 Οδηγία διεύθυνσης',
        'size_change' => '↔ Αλλαγή μεγέθους/χρώματος', 'invoice' => '🧾 Τιμολόγιο', 'fragile' => 'Προσοχή στη συσκευασία', 'urgent' => '⚡ Βιάζεται', 'other' => 'Σημείωση',
    ];

    // ---------------------------------------------------------------- Παραγγελίες: ετικέτες από τις σημειώσεις

    /**
     * Ετικέτες για παραγγελίες με σημειώσεις που άλλαξαν από την τελευταία ανάλυση (έως $max, σε ομάδες των 20).
     * @return int πόσες αναλύθηκαν
     */
    public static function flagPending(int $max = 40): int
    {
        $db = App::db();
        $rows = $db->all("SELECT findoc, fincode, comments, ai_hash FROM orders WHERE tenant_id = {T} AND status IN ('open', 'batched') AND comments IS NOT NULL AND comments <> '' ORDER BY trndate DESC LIMIT 400");
        $todo = array_values(array_filter($rows, static fn($r) => $r['ai_hash'] !== md5((string) $r['comments'])));
        $todo = array_slice($todo, 0, max(1, $max));
        $done = 0;
        foreach (array_chunk($todo, 20) as $chunk) {
            foreach (self::flags($chunk) as $findoc => $f) {
                $src = current(array_filter($chunk, static fn($r) => (int) $r['findoc'] === $findoc));
                $db->update('orders', ['ai_flags' => json_encode($f, JSON_UNESCAPED_UNICODE), 'ai_hash' => md5((string) $src['comments'])], 'findoc = ?', [$findoc]);
                $done++;
            }
        }
        return $done;
    }

    /**
     * @param list<array{findoc:int|string, comments:?string}> $orders
     * @return array<int, array{tags:list<array{key:string,label:string}>, note:string}>
     */
    public static function flags(array $orders): array
    {
        $pii = Pii::make();
        $in = array_map(static fn($o) => ['id' => (int) $o['findoc'], 'comments' => $pii->text(mb_substr((string) $o['comments'], 0, 600))], $orders);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['items'], 'properties' => [
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'tags', 'note'], 'properties' => [
                'id' => ['type' => 'integer'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['key', 'label'], 'properties' => [
                    'key' => ['type' => 'string', 'enum' => array_keys(self::FLAG_KEYS)], 'label' => ['type' => 'string']]]],
                'note' => ['type' => 'string'],
            ]]],
        ]];
        $j = Ai::json('flags', Ai::preamble() . "Διαβάζεις σημειώσεις πελατών e-shop και βγάζεις ετικέτες για την αποθήκη (picking/συσκευασία/αποστολή).\n"
            . "Για κάθε παραγγελία: tags με key από τη λίστα και label έως 4 λέξεις (π.χ. «Παράδοση μετά τις 17:00»), και note: μία σύντομη πρόταση με ό,τι πρέπει να προσέξει η αποθήκη, ή κενό.\n"
            . 'Αγνόησε τυπικά κείμενα χωρίς οδηγία (π.χ. «ευχαριστώ»). Κλειδιά: ' . json_encode(self::FLAG_KEYS, JSON_UNESCAPED_UNICODE),
            json_encode($in, JSON_UNESCAPED_UNICODE), $schema, 'low', 'flags');
        $ids = array_column($in, 'id');
        $out = [];
        foreach ((array) ($j['items'] ?? []) as $it) {
            $id = (int) ($it['id'] ?? 0);
            if (!in_array($id, $ids, true)) {
                continue;
            }
            $tags = array_values(array_filter(array_map(static fn($t) => ['key' => (string) $t['key'], 'label' => mb_substr($pii->restore((string) $t['label']), 0, 40)], (array) $it['tags']),
                static fn($t) => isset(self::FLAG_KEYS[$t['key']])));
            $out[$id] = ['tags' => array_slice($tags, 0, 4), 'note' => mb_substr($pii->restore((string) ($it['note'] ?? '')), 0, 200)];
        }
        return $out;
    }

    /** Ετικέτες αποθηκευμένες στην παραγγελία. */
    public static function storedFlags(?string $json): array
    {
        $f = json_decode((string) $json, true);
        return is_array($f) ? ['tags' => (array) ($f['tags'] ?? []), 'note' => (string) ($f['note'] ?? '')] : ['tags' => [], 'note' => ''];
    }

    // ---------------------------------------------------------------- Έλεγχος διεύθυνσης

    /** @return array{ok:bool, issues:list<string>, suggestion:?array{address:string, city:string, zip:string}} */
    public static function address(int $findoc): array
    {
        $o = App::db()->one('SELECT findoc, ship_address, ship_city, ship_zip, courier_name, locker_id, comments FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
        if (!$o) {
            throw new AiException('Η παραγγελία δεν βρέθηκε.');
        }
        $pii = Pii::make();
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['ok', 'issues', 'suggestion'], 'properties' => [
            'ok' => ['type' => 'boolean'], 'issues' => ['type' => 'array', 'items' => ['type' => 'string']],
            'suggestion' => ['anyOf' => [['type' => 'null'], ['type' => 'object', 'additionalProperties' => false, 'required' => ['address', 'city', 'zip'],
                'properties' => ['address' => ['type' => 'string'], 'city' => ['type' => 'string'], 'zip' => ['type' => 'string']]]]],
        ]];
        $j = Ai::json('address', Ai::preamble() . "Ελέγχεις διεύθυνση αποστολής στην Ελλάδα πριν βγει voucher courier.\n"
            . "Έλεγξε: ΤΚ 5 ψηφίων που ταιριάζει με την πόλη/περιοχή, οδό με αριθμό, όροφο/κουδούνι όπου φαίνεται πολυκατοικία, ορθογραφία, λατινικά αντί ελληνικών.\n"
            . 'Αν η αποστολή είναι σε locker, η διεύθυνση δεν χρειάζεται όροφο. ok=true μόνο αν δεν βρήκες τίποτα. suggestion μόνο αν έχεις συγκεκριμένη διόρθωση, αλλιώς null. Μην επινοείς στοιχεία.',
            json_encode(['address' => $o['ship_address'], 'city' => $o['ship_city'], 'zip' => $o['ship_zip'], 'carrier' => $o['courier_name'], 'locker' => $o['locker_id'],
                'notes' => $pii->text((string) $o['comments'])], JSON_UNESCAPED_UNICODE), $schema, 'low', (string) $findoc);
        $s = is_array($j['suggestion'] ?? null) ? array_map(static fn($v) => mb_substr((string) $v, 0, 150), $j['suggestion']) : null;
        return ['ok' => (bool) ($j['ok'] ?? false), 'issues' => array_map(static fn($x) => mb_substr((string) $x, 0, 200), (array) ($j['issues'] ?? [])), 'suggestion' => $s];
    }

    // ---------------------------------------------------------------- Πρόταση batch

    /** @return array{findocs:list<int>, reason:string, capacity:int} */
    public static function batch(?int $n = null): array
    {
        $cap = Totes::capacity();
        $n = max(1, min($cap, $n ?? $cap));
        $db = App::db();
        $orders = $db->all("SELECT findoc, fincode, trndate, courier_code, courier_name, priority, cod_amount FROM orders
            WHERE tenant_id = {T} AND status = 'open' AND availability = 'full' AND batch_id IS NULL ORDER BY COALESCE(fifo_rank, 999999), findoc LIMIT 150");
        if (!$orders) {
            throw new AiException('Δεν υπάρχουν εκκρεμείς παραγγελίες με πλήρες απόθεμα.');
        }
        $by = PickList::config()['zone_by'];
        $lines = $db->all('SELECT findoc, bin, qty_open FROM order_lines WHERE tenant_id = {T} AND findoc IN (' . \App\Core\Db::in(array_column($orders, 'findoc')) . ')', array_column($orders, 'findoc'));
        $z = $pcs = [];
        foreach ($lines as $l) {
            $z[(int) $l['findoc']][PickList::zone($l['bin'], $by) ?? '—'] = true;
            $pcs[(int) $l['findoc']] = ($pcs[(int) $l['findoc']] ?? 0) + (float) $l['qty_open'];
        }
        $cand = array_map(static fn($o) => ['id' => (int) $o['findoc'], 'carrier' => (string) ($o['courier_name'] ?: $o['courier_code']), 'priority' => (int) $o['priority'],
            'age_days' => $o['trndate'] ? (int) floor((time() - strtotime((string) $o['trndate'])) / 86400) : null, 'pieces' => $pcs[(int) $o['findoc']] ?? 0,
            'zones' => array_keys($z[(int) $o['findoc']] ?? []), 'cod' => (float) $o['cod_amount'] > 0], $orders);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['ids', 'reason'], 'properties' => [
            'ids' => ['type' => 'array', 'items' => ['type' => 'integer']], 'reason' => ['type' => 'string']]];
        $j = Ai::json('batch', Ai::preamble() . "Διαλέγεις παραγγελίες για το επόμενο picking (batch) ώστε ο picker να περπατήσει λιγότερο και να φύγουν πρώτα όσα πρέπει.\n"
            . "Κανόνες με σειρά προτεραιότητας: 1) επείγουσες (priority>0) και οι πιο παλιές πρώτα, 2) λίγες κοινές ζώνες αποθήκης, 3) αν βολεύει, ίδιος μεταφορέας.\n"
            . "Διάλεξε έως $n παραγγελίες μόνο από τη λίστα (ids). reason: 2-3 σύντομες προτάσεις για το γιατί (ζώνες, μεταφορείς, πόσες επείγουσες/παλιές).",
            json_encode(['max_orders' => $n, 'candidates' => $cand], JSON_UNESCAPED_UNICODE), $schema, 'medium', 'batch');
        $valid = array_column($cand, 'id');
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) ($j['ids'] ?? [])), static fn($id) => in_array($id, $valid, true)))), 0, $n);
        if (!$ids) {
            throw new AiException('Το AI δεν πρότεινε έγκυρες παραγγελίες· δοκιμάστε ξανά.');
        }
        return ['findocs' => $ids, 'reason' => mb_substr((string) ($j['reason'] ?? ''), 0, 600), 'capacity' => $cap];
    }

    // ---------------------------------------------------------------- Ελλείψεις

    /** @return array{decision:string, reason:string, substitutes:list<array{code:string, why:string}>, message:array{subject:string, body:string}} */
    public static function shortage(int $findoc): array
    {
        $db = App::db();
        $o = $db->one('SELECT findoc, fincode, trndate, customer_code, customer_name, payment_name, cod_amount, total, priority, comments, status FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
        if (!$o) {
            throw new AiException('Η παραγγελία δεν βρέθηκε.');
        }
        $lines = Shortage::lines($findoc);
        $alts = Shortage::alternatives($lines);
        $stores = Stores::byMtrl(array_column($lines, 'mtrl'));
        $pii = Pii::make();
        $L = [];
        foreach ($lines as $l) {
            $L[] = ['code' => $l['item_code'], 'name' => $l['item_name'], 'color' => $l['color'], 'size' => $l['size'], 'qty' => (float) $l['qty_open'], 'picked' => (float) $l['qty_picked'],
                'short' => (float) $l['qty_short'], 'price' => (float) $l['price'],
                'other_stores' => array_filter(array_map('floatval', (array) ($stores[(int) $l['mtrl']] ?? []))),
                'same_model_in_stock' => array_map(static fn($a) => ['code' => $a['code'], 'color' => $a['color'], 'size' => $a['size'], 'stock' => $a['stock']], $alts[(int) $l['id']] ?? [])];
        }
        $prev = $o['customer_code'] ? (int) $db->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND customer_code = ? AND findoc <> ?', [$o['customer_code'], $findoc]) : 0;
        $allowed = Shortage::allowed($lines);
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['decision', 'reason', 'substitutes', 'subject', 'body'], 'properties' => [
            'decision' => ['type' => 'string', 'enum' => $allowed], 'reason' => ['type' => 'string'],
            'substitutes' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['code', 'why'], 'properties' => ['code' => ['type' => 'string'], 'why' => ['type' => 'string']]]],
            'subject' => ['type' => 'string'], 'body' => ['type' => 'string']]];
        $dec = array_map(static fn($d) => Shortage::DECISIONS[$d][0] . ': ' . Shortage::DECISIONS[$d][1], array_combine($allowed, $allowed));
        $j = Ai::json('shortage', Ai::preamble() . "Παραγγελία με έλλειψη στο picking. Πρότεινε απόφαση από τις επιτρεπτές: " . json_encode($dec, JSON_UNESCAPED_UNICODE) . "\n"
            . "Λάβε υπόψη: τι μαζεύτηκε και τι λείπει, απόθεμα σε άλλους χώρους (μπορεί να έρθει με ενδοδιακίνηση → αναμονή), ίδιο μοντέλο σε άλλο χρώμα/μέγεθος (→ αντικατάσταση), "
            . "αντικαταβολή (μερική αποστολή = δεύτερο κόστος courier), πιστό πελάτη (προηγούμενες παραγγελίες).\n"
            . "reason: 2-3 προτάσεις. substitutes: μόνο κωδικοί από same_model_in_stock. subject/body: μήνυμα προς τον πελάτη (email/SMS) στα ελληνικά, ευγενικό και σύντομο, "
            . "που εξηγεί την έλλειψη και την πρόταση· προσφώνηση με το ψευδώνυμο του πελάτη και υπογραφή «" . Shortage::shopName() . "». Μην υπόσχεσαι ημερομηνίες ή εκπτώσεις.",
            json_encode(['order' => $pii->row(['fincode' => $o['fincode'], 'date' => $o['trndate'], 'customer' => (string) $o['customer_name'], 'payment' => $o['payment_name'],
                'cod' => (float) $o['cod_amount'], 'total' => (float) $o['total'], 'priority' => (int) $o['priority'], 'comments' => (string) $o['comments'], 'previous_orders' => $prev]), 'lines' => $L],
                JSON_UNESCAPED_UNICODE), $schema, 'medium', (string) $findoc);
        $codes = [];
        foreach ($L as $l) {
            foreach ($l['same_model_in_stock'] as $a) {
                $codes[] = (string) $a['code'];
            }
        }
        $d = in_array($j['decision'] ?? '', $allowed, true) ? (string) $j['decision'] : ($allowed[0] ?? 'wait');
        return [
            'decision' => $d, 'label' => Shortage::DECISIONS[$d][0] ?? $d, 'reason' => $pii->restore(mb_substr((string) ($j['reason'] ?? ''), 0, 600)),
            'substitutes' => array_values(array_filter(array_map(static fn($s) => ['code' => (string) $s['code'], 'why' => mb_substr((string) $s['why'], 0, 150)], (array) ($j['substitutes'] ?? [])),
                static fn($s) => in_array($s['code'], $codes, true))),
            'message' => ['subject' => $pii->restore(mb_substr((string) ($j['subject'] ?? ''), 0, 150)), 'body' => $pii->restore(mb_substr((string) ($j['body'] ?? ''), 0, 3000))],
        ];
    }

    // ---------------------------------------------------------------- Απόθεμα

    /** Υπολογισμένα στοιχεία αποθέματος (χωρίς AI): κάλυψη ημερών και ανωμαλίες θέσεων. */
    public static function stockFacts(int $days = 14): array
    {
        $db = App::db();
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $rows = $db->all("SELECT l.mtrl, MAX(l.item_code) AS code, MAX(l.item_name) AS name, MAX(l.color) AS color, MAX(l.size) AS size, MAX(l.bin) AS bin,
                SUM(l.qty_ordered) AS sold, MAX(s.qty) AS stock, MAX(s.stores) AS stores
            FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = l.mtrl
            WHERE l.tenant_id = {T} AND o.trndate >= ? GROUP BY l.mtrl HAVING SUM(l.qty_ordered) >= 2 ORDER BY SUM(l.qty_ordered) DESC LIMIT 300", [$since]);
        $items = [];
        foreach ($rows as $r) {
            $rate = (float) $r['sold'] / $days;
            $stock = $r['stock'] === null ? null : (float) $r['stock'];
            $other = array_sum(array_map('floatval', array_filter((array) (json_decode((string) $r['stores'], true) ?: []), static fn($v, $k) => !Stores::isMain((string) $k), ARRAY_FILTER_USE_BOTH)));
            $cover = $stock === null || $rate <= 0 ? null : round($stock / $rate, 1);
            if ($cover !== null && $cover > 10) {
                continue;
            }
            $items[] = ['code' => $r['code'], 'name' => $r['name'], 'color' => $r['color'], 'size' => $r['size'], 'bin' => $r['bin'], 'sold_per_day' => round($rate, 2),
                'stock' => $stock, 'other_stores' => $other, 'days_cover' => $cover];
        }
        usort($items, static fn($a, $b) => ($a['days_cover'] ?? 99) <=> ($b['days_cover'] ?? 99));
        $bins = $db->all("SELECT bin, COUNT(*) AS n, COUNT(DISTINCT mtrl) AS items FROM stock_issues WHERE tenant_id = {T} AND created_at >= ? AND bin IS NOT NULL AND bin <> ''
            GROUP BY bin HAVING COUNT(*) >= 2 ORDER BY COUNT(*) DESC LIMIT 15", [date('Y-m-d H:i:s', time() - 30 * 86400)]);
        return ['days' => $days, 'low_cover' => array_slice($items, 0, 40), 'problem_bins' => $bins];
    }

    /** @return array{summary:string, items:list<array{code:string, action:string, qty:float, reason:string}>, facts:array} */
    public static function stock(): array
    {
        $facts = self::stockFacts();
        if (!$facts['low_cover'] && !$facts['problem_bins']) {
            return ['summary' => 'Δεν βρέθηκαν είδη με χαμηλή κάλυψη ή θέσεις με επαναλαμβανόμενες αποκλίσεις.', 'items' => [], 'facts' => $facts];
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['summary', 'items'], 'properties' => [
            'summary' => ['type' => 'string'],
            'items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['code', 'action', 'qty', 'reason'], 'properties' => [
                'code' => ['type' => 'string'], 'action' => ['type' => 'string', 'enum' => ['transfer', 'count', 'reorder', 'watch']], 'qty' => ['type' => 'number'], 'reason' => ['type' => 'string']]]]]];
        $j = Ai::json('stock', Ai::preamble() . "Αναλύεις απόθεμα αποθήκης e-shop. Τα στοιχεία: πωλήσεις/ημέρα των τελευταίων {$facts['days']} ημερών, απόθεμα κατανομής (" . Stores::mainName()
            . "), απόθεμα σε άλλους χώρους και ημέρες κάλυψης· και θέσεις με επαναλαμβανόμενες ελλείψεις στο ράφι (30 ημέρες).\n"
            . "Δώσε έως 15 ενέργειες με προτεραιότητα: transfer (ενδοδιακίνηση από άλλο χώρο· qty = τεμάχια για ~14 ημέρες, όχι πάνω από όσα έχει ο άλλος χώρος), "
            . "reorder (δεν υπάρχει αλλού· qty = πρόταση παραγγελίας), count (καταμέτρηση θέσης/είδους με αποκλίσεις· code = κωδικός είδους ή θέση), watch. summary: 2-3 προτάσεις.",
            json_encode($facts, JSON_UNESCAPED_UNICODE), $schema, 'medium', 'stock');
        return ['summary' => mb_substr((string) ($j['summary'] ?? ''), 0, 800), 'items' => array_slice(array_map(static fn($i) => ['code' => mb_substr((string) $i['code'], 0, 80),
            'action' => (string) $i['action'], 'qty' => (float) $i['qty'], 'reason' => mb_substr((string) $i['reason'], 0, 250)], (array) ($j['items'] ?? [])), 0, 15), 'facts' => $facts];
    }

    // ---------------------------------------------------------------- Ημερήσια σύνοψη

    public static function dayFacts(string $day): array
    {
        $db = App::db();
        $a = $day . ' 00:00:00';
        $b = $day . ' 23:59:59';
        $hours = [];
        foreach ($db->all("SELECT at, qty FROM pick_events WHERE tenant_id = {T} AND at BETWEEN ? AND ? AND result = 'ok'", [$a, $b]) as $e) {
            $h = (int) substr((string) $e['at'], 11, 2);
            $hours[$h] = ($hours[$h] ?? 0) + (float) $e['qty'];
        }
        ksort($hours);
        return [
            'date' => $day,
            'new_orders' => (int) $db->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND trndate BETWEEN ? AND ?', [$a, $b]),
            'executed_orders' => (int) $db->value('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND executed_at BETWEEN ? AND ?', [$a, $b]),
            'batches_created' => (int) $db->value('SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND created_at BETWEEN ? AND ?', [$a, $b]),
            'pieces_picked' => (float) $db->value("SELECT COALESCE(SUM(qty), 0) FROM pick_events WHERE tenant_id = {T} AND at BETWEEN ? AND ? AND result = 'ok'", [$a, $b]),
            'pieces_short' => (float) $db->value("SELECT COALESCE(SUM(qty), 0) FROM pick_events WHERE tenant_id = {T} AND at BETWEEN ? AND ? AND result = 'short'", [$a, $b]),
            'picked_by_hour' => $hours,
            'pickers' => Assistant::pickerStats($day)['pickers'],
            'top_short_items' => $db->all('SELECT item_code, MAX(item_name) AS name, COUNT(*) AS n FROM stock_issues WHERE tenant_id = {T} AND created_at BETWEEN ? AND ? GROUP BY item_code ORDER BY COUNT(*) DESC LIMIT 8', [$a, $b]),
            'still_open_orders' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
            'soft1_errors' => (int) $db->value('SELECT COUNT(*) FROM soft1_log WHERE tenant_id = {T} AND ok = 0 AND at BETWEEN ? AND ?', [$a, $b]),
        ];
    }

    /** Σύνοψη ημέρας σε κείμενο· αποθηκεύεται (ai_notes, kind 'daily'). */
    public static function daily(string $day): array
    {
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? $day : date('Y-m-d');
        $facts = self::dayFacts($day);
        $text = Ai::text('daily', Ai::preamble() . "Γράφεις τη σύνοψη της ημέρας για τον υπεύθυνο αποθήκης, από τα αριθμητικά στοιχεία.\n"
            . "Μορφή: 1 πρόταση γενική εικόνα, μετά 3-6 κουκκίδες «- » (ροή παραγγελιών, picking και ρυθμός ανά ώρα, ομάδα, ελλείψεις, SoftOne), και 1-2 προτάσεις για αύριο. "
            . 'Για την ομάδα: παρατηρήσεις και βοήθεια, όχι βαθμολογίες ή σύγκριση που προσβάλλει. Μόνο ό,τι προκύπτει από τα στοιχεία.',
            json_encode($facts, JSON_UNESCAPED_UNICODE), 'medium', $day);
        $db = App::db();
        $db->run("DELETE FROM ai_notes WHERE tenant_id = {T} AND kind = 'daily' AND ref = ?", [$day]);
        $db->insert('ai_notes', ['kind' => 'daily', 'ref' => $day, 'body' => $text, 'created_by' => \App\Core\Auth::id(), 'created_at' => now()]);
        return ['day' => $day, 'text' => $text, 'facts' => $facts];
    }

    public static function lastDaily(): ?array
    {
        return App::db()->one("SELECT ref, body, created_at FROM ai_notes WHERE tenant_id = {T} AND kind = 'daily' ORDER BY ref DESC, id DESC LIMIT 1");
    }

    // ---------------------------------------------------------------- Payloads: κανόνες από περιγραφή

    /** @return array{rules:list<array>, note:string} */
    public static function payloadRules(string $call, string $wish): array
    {
        if (!isset(\App\Services\ApiPayload::CALLS[$call])) {
            throw new AiException('Άγνωστη κλήση.');
        }
        $custom = App::config('soft1.api') !== 'standard';
        $ctx = ['call' => $call, 'label' => \App\Services\ApiPayload::CALLS[$call], 'request_sample' => \App\Services\ApiPayload::sample($call),
            'variables' => \App\Services\ApiPayload::vars($call), 'known_paths' => \App\Services\ApiPayload::paths($call, $custom)];
        $rule = ['type' => 'object', 'additionalProperties' => false, 'required' => ['path', 'value', 'type', 'skip', 'if_var', 'if_op', 'if_val'], 'properties' => [
            'path' => ['type' => 'string'], 'value' => ['type' => 'string'], 'type' => ['type' => 'string', 'enum' => array_keys(\App\Services\PayloadMap::TYPES)],
            'skip' => ['type' => 'boolean'], 'if_var' => ['type' => 'string'], 'if_op' => ['type' => 'string', 'enum' => array_merge([''], array_keys(\App\Services\ApiPayload::OPS))], 'if_val' => ['type' => 'string']]];
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['rules', 'note'], 'properties' => ['rules' => ['type' => 'array', 'items' => $rule], 'note' => ['type' => 'string']]];
        $j = Ai::json('payload', Ai::preamble() . "Γράφεις κανόνες για το payload JSON μιας κλήσης web service του SoftOne. Κάθε κανόνας: path (διαδρομή JSON με τελείες· «*» για κάθε στοιχείο πίνακα, π.χ. data.ITELINES.*.COMMENTS1), "
            . "value (σταθερά ή μεταβλητές σε άγκιστρα, π.χ. {ORDER.FINCODE}· μόνο από τη λίστα variables), type, skip (true = να μη γραφτεί αν η τιμή βγει κενή), "
            . "και προαιρετική συνθήκη if_var/if_op/if_val (κενά αν δεν χρειάζεται). Χρησιμοποίησε διαδρομές που ταιριάζουν με το request_sample ή τα known_paths. note: 1-2 προτάσεις τι κάνουν οι κανόνες και τι να ελεγχθεί.",
            json_encode($ctx + ['wish' => mb_substr($wish, 0, 1000)], JSON_UNESCAPED_UNICODE), $schema, 'medium', $call);
        $rules = [];
        foreach ((array) ($j['rules'] ?? []) as $r) {
            $clean = \App\Services\ApiPayload::clean(['path' => $r['path'] ?? '', 'value' => $r['value'] ?? '', 'type' => $r['type'] ?? 'auto', 'skip' => !empty($r['skip']) ? 1 : 0,
                'if_var' => $r['if_var'] ?? '', 'if_op' => $r['if_op'] ?? '', 'if_val' => $r['if_val'] ?? '']);
            if ($clean !== null) {
                $rules[] = $clean;
            }
        }
        return ['rules' => array_slice($rules, 0, 20), 'note' => mb_substr((string) ($j['note'] ?? ''), 0, 500)];
    }

    // ---------------------------------------------------------------- Σφάλματα SoftOne

    public static function outbox(int $id): string
    {
        $job = App::db()->one('SELECT id, kind, findoc, status, attempts, last_error, response, payload FROM outbox WHERE tenant_id = {T} AND id = ?', [$id]);
        if (!$job) {
            throw new AiException('Η εργασία δεν βρέθηκε.');
        }
        $pii = Pii::make();
        $payload = $pii->row((array) (json_decode((string) $job['payload'], true) ?: []));
        return $pii->restore(Ai::text('outbox', Ai::preamble() . "Εξηγείς σε απλά ελληνικά σφάλμα από κλήση web service του SoftOne ERP (π.χ. μετασχηματισμός παραστατικού, ενδοδιακίνηση, διόρθωση αποθέματος).\n"
            . "Μορφή: «Τι συνέβη» (1-2 προτάσεις), «Πιθανή αιτία», «Τι να κάνετε» (κουκκίδες· π.χ. ρύθμιση σειράς στις Ρυθμίσεις, πεδίο στο Payloads Web Services, έλεγχος στο SoftOne). "
            . 'Αν το σφάλμα είναι ασαφές, πες το και προτείνε τι να ελεγχθεί. Μην προτείνεις επαναποστολή αν υπάρχει κίνδυνος διπλού παραστατικού χωρίς έλεγχο στο SoftOne.',
            json_encode(['kind' => $job['kind'], 'status' => $job['status'], 'attempts' => (int) $job['attempts'], 'error' => mb_substr((string) $job['last_error'], 0, 2000),
                'response' => mb_substr((string) $job['response'], 0, 2000), 'payload' => mb_substr((string) json_encode($payload, JSON_UNESCAPED_UNICODE), 0, 6000)], JSON_UNESCAPED_UNICODE), 'low', 'outbox#' . $id));
    }
}
