<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;
use App\Soft1\Soft1Exception;

/**
 * Εκτέλεση παραγγελίας σε δύο βήματα:
 *  1. pack():    έλεγχος, voucher, εκτυπώσεις (ετικέτα / δελτίο) — η παραγγελία σημειώνεται «συσκευάστηκε»
 *  2. convert(): μετασχηματισμός στο SoftOne (setData νέου παραστατικού που «διαβάζει» την παραγγελία μέσω FINDOCS / MTRLINESS)
 * Ρυθμίσεις → «Μετασχηματισμός στο SoftOne»: αμέσως ανά παραγγελία (run = pack + convert) ή στο τέλος του batch.
 * Κάθε αποστολή στο SoftOne γράφεται πρώτα στο outbox: σε timeout σημειώνεται «προς έλεγχο» και ΔΕΝ ξαναστέλνεται
 * αυτόματα, για να μη δημιουργηθεί διπλό παραστατικό.
 */
final class Execute
{
    /** Δέσμευση αποθέματος στην Εκτέλεση (Ρυθμίσεις). */
    public const RESERVE = [
        'none'   => 'Επιτρέπεται πάντα — το απόθεμα είναι ενδεικτικό',
        'lines'  => 'Εκτελούνται μόνο τα είδη που καλύπτει το απόθεμα',
        'strict' => 'Αυστηρή: δεν εκτελείται παραγγελία αν το απόθεμα είναι δεσμευμένο σε προηγούμενη',
    ];

    public static function reserveMode(): string
    {
        $m = App::config('app.reserve_mode');
        if (is_string($m) && array_key_exists($m, self::RESERVE)) {
            return $m;
        }
        return App::config('app.exec_qty', 'open') === 'alloc' ? 'lines' : 'none';   // παλιά ρύθμιση
    }
    public static function convertMode(): string
    {
        return App::config('app.convert_mode', 'immediate') === 'batch' ? 'batch' : 'immediate';
    }

    /**
     * Σενάριο μετασχηματισμού για την παραγγελία: κανόνας ανά σειρά παραγγελίας, αλλιώς η προεπιλογή.
     * @return array{object:string, series:int, header:array, rule:?int} rule = θέση του κανόνα που ταίριαξε
     */
    public static function target(array $o): array
    {
        $cfg = (array) App::config('soft1.execute');
        $t = ['object' => (string) ($cfg['object'] ?? 'SALDOC') ?: 'SALDOC', 'series' => (int) ($cfg['series'] ?? 0), 'header' => (array) ($cfg['header'] ?? []), 'rule' => null];
        $from = (int) ($o['series'] ?? 0);
        foreach ((array) ($cfg['rules'] ?? []) as $i => $r) {
            if ($from > 0 && (int) ($r['from'] ?? 0) === $from) {
                return ['object' => trim((string) ($r['object'] ?? '')) ?: $t['object'], 'series' => (int) ($r['series'] ?? 0) ?: $t['series'],
                    'header' => array_merge($t['header'], (array) ($r['header'] ?? [])), 'rule' => (int) $i];
            }
        }
        return $t;
    }

    public static function requireCheck(): bool
    {
        return (bool) App::config('app.require_check', false);
    }

    /**
     * Ποσότητα που εκτελείται ανά γραμμή (Ρυθμίσεις → Κανόνας εκτέλεσης):
     * συλλεγμένη με scan / ήδη συσκευασμένη, αλλιώς όλη η εκκρεμής ή μόνο όση καλύπτει το απόθεμα (κατανομή).
     */
    public static function qty(array $o, array $l): float
    {
        if (!empty($o['picked_at'])) {
            return (float) $l['qty_picked'];
        }
        return self::reserveMode() === 'lines' ? (float) $l['qty_alloc'] : (float) $l['qty_open'];
    }

    public function payload(array $o, array $lines, ?array $voucher = null, bool $raw = false): array
    {
        $cfg = (array) App::config('soft1.execute');
        $tg = self::target($o);
        $items = [];
        $tot = ['LINES' => 0, 'QTY' => 0.0, 'VALUE' => 0.0, 'ORDERED' => 0.0, 'SHORT' => 0.0];
        foreach ($lines as $l) {
            $q = self::qty($o, $l);
            if ($q <= 0) {
                continue;
            }
            $price = round((float) ($l['price'] ?? 0), 4);
            $val = round($price * $q, 2);
            $short = max(0.0, (float) ($l['qty_open'] ?? 0) - $q);
            $tot['LINES']++;
            $tot['QTY'] += $q;
            $tot['VALUE'] += $val;
            $tot['ORDERED'] += (float) ($l['qty_ordered'] ?? $l['qty_open'] ?? 0);
            $tot['SHORT'] += $short;
            $img = $l['image_url'] ?? null;
            // Πεδία SoftOne (MTRL, QTY1, FINDOCS, MTRLINESS) και πλήρη στοιχεία της γραμμής για το custom web service
            $items[] = [
                'MTRL'       => (int) ($l['erp_mtrl'] ?? 0 ?: $l['mtrl']),
                'QTY1'       => $q,
                'FINDOCS'    => (int) $o['findoc'],
                'MTRLINESS'  => (int) $l['mtrlines'],
                'LINENUM'    => (int) ($l['linenum'] ?? 0),
                'PRICE'      => $price,
                'LINEVAL'    => $val,
                'SKU'        => (string) ($l['item_code'] ?? ''),
                'BARCODE'    => (string) ($l['barcode'] ?? ''),
                'CODE'       => (string) (($l['model_code'] ?? '') ?: ($l['item_code'] ?? '')),
                'NAME'       => (string) ($l['item_name'] ?? ''),
                'COLOR'      => (string) ($l['color'] ?? ''),
                'SIZE'       => (string) ($l['size'] ?? ''),
                'CATEGORY'   => (string) ($l['category'] ?? ''),
                'BIN'        => (string) ($l['bin'] ?? ''),
                'MTRDIM1'    => (int) ($l['dim1'] ?? 0),
                'MTRDIM2'    => (int) ($l['dim2'] ?? 0),
                'MTRDIM3'    => (int) ($l['dim3'] ?? 0),
                'QTY_ORDERED' => (float) ($l['qty_ordered'] ?? 0),
                'QTY_OPEN'   => (float) ($l['qty_open'] ?? 0),
                'QTY_PICKED' => (float) ($l['qty_picked'] ?? 0),
                'QTY_CHECKED' => (float) ($l['qty_checked'] ?? 0),
                'QTY_SHORT'  => $short,
                'IMAGE_URL'  => is_string($img) && $img !== '' ? $img : null,
            ];
        }
        $batch = !empty($o['batch_id'])
            ? App::db()->one('SELECT b.code, u.name AS picker FROM batches b LEFT JOIN users u ON u.tenant_id = {T} AND u.id = b.user_id WHERE b.tenant_id = {T} AND b.id = ?', [(int) $o['batch_id']])
            : null;
        $user = Auth::user();
        $data = [
            // Κεφαλίδα με το όνομα του object (SALDOC, RETAILDOC, …)
            $tg['object'] => [array_merge(['SERIES' => $tg['series'], 'TRDR' => (int) $o['trdr'], 'COMMENTS' => 'Softify Picking · ' . $o['fincode']], $tg['header'])],
            'ITELINES' => $items,
            // Πλήρη στοιχεία παραγγελίας / αποστολής / picking (για το custom web service· δεν στέλνονται στο τυπικό setData)
            'SOFTIFY'  => [
                'ORDER'    => [
                    'FINDOC' => (int) $o['findoc'], 'FINCODE' => (string) $o['fincode'], 'SERIES' => (int) ($o['series'] ?? 0),
                    'TRNDATE' => (string) ($o['trndate'] ?? ''), 'PRIORITY' => (bool) ($o['priority'] ?? false),
                    'PAYMENT' => (string) ($o['payment_name'] ?? ''), 'COMMENTS' => (string) ($o['comments'] ?? ''),
                    'TOTAL' => round((float) ($o['total'] ?? 0), 2),
                ],
                'CUSTOMER' => [
                    'TRDR' => (int) $o['trdr'], 'CODE' => (string) ($o['customer_code'] ?? ''), 'NAME' => (string) ($o['customer_name'] ?? ''),
                    'PHONE' => (string) ($o['phone'] ?? ''), 'EMAIL' => (string) ($o['email'] ?? ''),
                ],
                'SHIPPING' => [
                    'ADDRESS' => (string) ($o['ship_address'] ?? ''), 'CITY' => (string) ($o['ship_city'] ?? ''), 'ZIP' => (string) ($o['ship_zip'] ?? ''),
                    'CARRIER' => (string) (($o['carrier'] ?? '') ?: ($voucher['carrier'] ?? '')), 'COURIER_CODE' => (string) ($o['courier_code'] ?? ''),
                    'COURIER_NAME' => (string) ($o['courier_name'] ?? ''), 'SHIPMENT_ID' => (string) ($o['shipment_id'] ?? ''),
                    'LOCKER_ID' => (string) ($o['locker_id'] ?? ''), 'COD_AMOUNT' => round((float) ($o['cod_amount'] ?? 0), 2),
                    'PARCELS' => (int) ($voucher['parcels'] ?? $o['parcels'] ?? 1),
                    'WEIGHT' => isset($voucher['weight']) ? (float) $voucher['weight'] : null,
                    'VOUCHER' => (string) (($voucher['number'] ?? '') ?: ($o['voucher'] ?? '')),
                    'VOUCHERS' => array_values((array) ($voucher['parcel_list'] ?? [])),
                ],
                'PICKING'  => [
                    'BATCH' => (string) ($batch['code'] ?? ''), 'TOTE' => isset($o['tote']) ? (int) $o['tote'] : null,
                    'PICKER' => (string) ($batch['picker'] ?? ''), 'PICKED_AT' => $o['picked_at'] ?? null, 'PACKED_AT' => $o['packed_at'] ?? null,
                    'EXECUTED_BY' => (string) ($user['name'] ?? ''), 'EXECUTED_AT' => now(),
                ],
                'TOTALS'   => ['LINES' => $tot['LINES'], 'QTY' => $tot['QTY'], 'VALUE' => round($tot['VALUE'], 2), 'QTY_ORDERED' => $tot['ORDERED'], 'QTY_SHORT' => $tot['SHORT']],
                'SOURCE'   => 'Softify Picking',
            ],
        ];
        // Αριθμός voucher στο παραστατικό: πεδίο «ΠΙΝΑΚΑΣ.ΠΕΔΙΟ» ή «ΠΕΔΙΟ» (κεφαλίδα), π.χ. MTRDOC.CCCVOUCHER
        $field = trim((string) ($cfg['voucher_field'] ?? ''));
        if ($voucher && $field !== '') {
            [$table, $col] = str_contains($field, '.') ? explode('.', $field, 2) : [array_key_first($data), $field];
            $data[$table][0][$col] = $voucher['number'];
        }
        // Σύνθεση payload από τις Ρυθμίσεις (πεδία, σταθερές, μεταβλητές)
        return $raw ? $data + ['_order' => $o] : PayloadMap::apply($data, $o);
    }

    /** Έλεγχος (packing) με scan: +1 στη γραμμή της παραγγελίας που ταιριάζει. */
    public function check(int $findoc, string $code): array
    {
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        $code = trim($code);
        $belongs = false;
        foreach ($db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND (barcode = ? OR item_code = ?) ORDER BY linenum', [$findoc, $code, $code]) as $l) {
            if ((float) $l['qty_checked'] < self::qty($o, $l)) {
                $db->run('UPDATE order_lines SET qty_checked = qty_checked + 1 WHERE tenant_id = {T} AND id = ?', [$l['id']]);
                return ['ok' => true, 'line' => (int) $l['id'], 'message' => trim($l['item_name'] . ' · ' . $l['color'] . ' · ' . $l['size'], ' ·')];
            }
            $belongs = true;
        }
        return ['ok' => false, 'message' => $belongs ? 'Έχει ήδη ελεγχθεί όλη η ποσότητα αυτού του είδους.' : 'Το είδος δεν ανήκει σε αυτή την παραγγελία.'];
    }

    /**
     * Εκτέλεση από την οθόνη: συσκευασία και, αν ο μετασχηματισμός είναι «αμέσως», παραστατικό στο SoftOne.
     * @param array{parcels?:int, weight?:float|null, voucher?:string|null} $opts
     */
    public function run(int $findoc, array $opts = []): array
    {
        $p = $this->pack($findoc, $opts);
        if (self::convertMode() === 'batch') {
            return $p;
        }
        $c = $this->convert($findoc) + ['packed' => true];
        $c['voucher'] ??= $p['voucher'] ?? null;
        $c['warning'] ??= $p['warning'] ?? null;
        $c['print'] = array_values(array_unique(array_merge($p['print'] ?? [], $c['print'] ?? [])));
        return $c;
    }

    /** Βήμα 1: έλεγχοι, voucher, εκτυπώσεις. */
    public function pack(int $findoc, array $opts = []): array
    {
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        if ($o['status'] === 'executed' || !empty($o['packed_at'])) {
            // Ήδη συσκευασμένη (π.χ. απέτυχε ο μετασχηματισμός ή ακυρώθηκε το voucher): εκδίδεται τώρα το voucher που λείπει
            $v = (new Vouchers())->active($findoc);
            if (!$v && $o['status'] !== 'executed' && (bool) App::config('app.voucher_on_execute', true) && empty($opts['skip_voucher'])) {
                $v = (new Vouchers())->issue($findoc, (int) ($opts['parcels'] ?? 1), isset($opts['weight']) ? (float) $opts['weight'] : null, $opts['voucher'] ?? null);
            }
            return ['ok' => true, 'packed' => true, 'doc' => $o['erp_doc'], 'voucher' => $v, 'print' => self::printUrls($findoc, false)];
        }
        if (!in_array($o['status'], ['open', 'batched'], true)) {
            throw new \RuntimeException('Η παραγγελία δεν είναι εκκρεμής.');
        }
        if (self::reserveMode() === 'strict') {
            $this->assertReserved($o);
        }
        if (Shortage::blocks($o)) {
            throw new \RuntimeException('Η παραγγελία έχει έλλειψη και περιμένει απόφαση (μερική αποστολή, αναμονή ή αντικατάσταση) στις «Ελλείψεις».');
        }
        $lines = $db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum', [$findoc]);
        if (self::requireCheck()) {
            foreach ($lines as $l) {
                if ((float) $l['qty_checked'] < self::qty($o, $l)) {
                    throw new \RuntimeException('Δεν έχουν ελεγχθεί με scan όλα τα τεμάχια.');
                }
            }
        }
        if (!array_filter($lines, static fn($l) => self::qty($o, $l) > 0)) {
            throw new \RuntimeException(self::reserveMode() === 'lines' && empty($o['picked_at'])
                ? 'Δεν υπάρχει διαθέσιμο απόθεμα για κανένα είδος της παραγγελίας (κανόνας: μόνο τα διαθέσιμα).'
                : 'Δεν υπάρχουν ποσότητες για εκτέλεση.');
        }
        // Πρώτα το voucher: αν αποτύχει, δεν προχωράει τίποτα
        $voucher = null;
        if ((bool) App::config('app.voucher_on_execute', true) && empty($opts['skip_voucher'])) {
            $voucher = (new Vouchers())->issue($findoc, (int) ($opts['parcels'] ?? 1), isset($opts['weight']) ? (float) $opts['weight'] : null, $opts['voucher'] ?? null);
        }
        $db->tx(function (Db $db) use ($o, $lines, $findoc) {
            // «Παγώνουν» οι ποσότητες που θα εκτελεστούν, ώστε να μην αλλάξουν με νέο συγχρονισμό αποθέματος
            if (empty($o['picked_at'])) {
                foreach ($lines as $l) {
                    $db->update('order_lines', ['qty_picked' => self::qty($o, $l)], 'id = ?', [$l['id']]);
                }
            }
            $db->update('orders', ['packed_at' => now(), 'picked_at' => $o['picked_at'] ?: now()], 'findoc = ?', [$findoc]);
        });
        event('pack', (string) $findoc, ['voucher' => $voucher['number'] ?? null]);
        $warn = null;
        if (!$voucher && (bool) App::config('app.voucher_on_execute', true) && empty($opts['skip_voucher']) && \App\Carriers\Carriers::forOrder($o) === null
            && trim((string) ($o['courier_code'] ?? '') . ($o['courier_name'] ?? '')) !== '') {
            $warn = 'Δεν εκδόθηκε voucher: ο μεταφορέας «' . trim((string) ($o['courier_name'] ?: $o['courier_code'])) . '» δεν αντιστοιχεί σε ενεργό μεταφορέα (Ρυθμίσεις → Μεταφορείς → κωδικοί SoftOne).';
        }
        return ['ok' => true, 'packed' => true, 'voucher' => $voucher, 'warning' => $warn, 'print' => self::printUrls($findoc, false)];
    }

    /** «Αποστολή στο SoftOne» από την οθόνη: μετασχηματισμός τώρα, ανεξάρτητα από τη ρύθμιση· voucher μόνο αν έχει ήδη εκδοθεί. */
    public function sendNow(int $findoc): array
    {
        $p = $this->pack($findoc, ['skip_voucher' => true]);
        $c = $this->convert($findoc) + ['packed' => true];
        $c['voucher'] ??= $p['voucher'] ?? null;
        $c['warning'] ??= $p['warning'] ?? null;
        return $c;
    }

    /** Αλλαγή μεταφορέα (μόνο χωρίς ενεργό voucher). Κενό = όπως ορίζει ο τρόπος αποστολής του SoftOne. */
    public function setCarrier(int $findoc, string $code): ?string
    {
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        if ((new Vouchers())->active($findoc)) {
            throw new \RuntimeException('Υπάρχει ενεργό voucher: ακυρώστε το πρώτα για να αλλάξετε μεταφορέα.');
        }
        $enabled = array_column(\App\Carriers\Carriers::enabled(), 'code');
        if ($code !== '' && !in_array($code, $enabled, true)) {
            throw new \RuntimeException('Ο μεταφορέας δεν είναι ενεργός (Ρυθμίσεις → Μεταφορείς).');
        }
        $db->update('orders', ['carrier' => $code === '' ? null : $code], 'findoc = ?', [$findoc]);
        event('carrier_change', (string) $findoc, ['from' => \App\Carriers\Carriers::forOrder($o), 'to' => $code ?: 'SoftOne']);
        return \App\Carriers\Carriers::forOrder(['carrier' => $code ?: null] + $o);
    }

    /**
     * Αυστηρή δέσμευση: νέα κατανομή με την τρέχουσα κατάσταση και έλεγχος ότι κάθε είδος της παραγγελίας
     * έχει δεσμευμένο απόθεμα· αλλιώς αναφέρει ποιες προηγούμενες παραγγελίες το κρατούν.
     */
    private function assertReserved(array $o): void
    {
        (new Fifo())->run();
        $db = App::db();
        $short = [];
        foreach ($db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum', [$o['findoc']]) as $l) {
            $need = self::qty($o, $l);
            if ($need > 0 && (float) $l['qty_alloc'] + 0.0001 < $need) {
                $by = $db->column("SELECT DISTINCT o.fincode FROM order_lines x JOIN orders o ON o.tenant_id = {T} AND o.findoc = x.findoc
                                    WHERE x.tenant_id = {T} AND x.mtrl = ? AND x.qty_alloc > 0 AND o.findoc <> ? AND o.status IN ('open', 'batched') ORDER BY o.fifo_rank LIMIT 3", [$l['mtrl'], $o['findoc']]);
                $short[] = trim($l['item_name'] . ' ' . trim(($l['color'] ?? '') . ' ' . ($l['size'] ?? ''))) . ($by ? ' (δεσμευμένο: ' . implode(', ', $by) . ')' : ' (χωρίς απόθεμα)');
            }
        }
        if ($short) {
            throw new \RuntimeException('Αυστηρή δέσμευση — δεν εκτελείται: ' . implode(' · ', $short) . '.');
        }
    }

    /** Βήμα 2: μετασχηματισμός στο SoftOne. */
    public function convert(int $findoc): array
    {
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        if ($o['status'] === 'executed') {
            return ['ok' => true, 'doc' => (string) $o['erp_doc'], 'voucher' => (new Vouchers())->active($findoc), 'print' => self::printUrls($findoc, true)];
        }
        if (empty($o['packed_at'])) {
            throw new \RuntimeException('Η παραγγελία δεν έχει συσκευαστεί.');
        }
        if ($db->value("SELECT 1 FROM outbox WHERE tenant_id = {T} AND findoc = ? AND kind = 'execute' AND status IN ('sending', 'uncertain')", [$findoc])) {
            throw new \RuntimeException('Υπάρχει αποστολή σε εξέλιξη ή προς έλεγχο για αυτή την παραγγελία (οθόνη SoftOne).');
        }
        $lines = $db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum', [$findoc]);
        $voucher = (new Vouchers())->active($findoc);
        $payload = $this->payload($o, $lines, $voucher);
        if (!$payload['ITELINES']) {
            throw new \RuntimeException('Δεν υπάρχουν ποσότητες για εκτέλεση.');
        }
        $object = self::target($o)['object'];
        $job = $db->insert('outbox', ['kind' => 'execute', 'findoc' => $findoc, 'payload' => json_encode(['object' => $object, 'data' => $payload], JSON_UNESCAPED_UNICODE),
            'status' => 'sending', 'attempts' => 1, 'created_at' => now()]);
        try {
            $r = App::soft1()->setData($object, $payload);
        } catch (Soft1Exception $e) {
            $db->update('outbox', ['status' => $e->uncertain ? 'uncertain' : 'failed', 'last_error' => $e->getMessage()], 'id = ?', [$job]);
            event('execute_failed', (string) $findoc, ['error' => $e->getMessage(), 'uncertain' => $e->uncertain]);
            return ['ok' => false, 'error' => $e->getMessage(), 'uncertain' => $e->uncertain];
        }
        $doc = $r['fincode'] ?: $r['id'];
        $db->tx(function (Db $db) use ($job, $r, $findoc, $doc, $o) {
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode($r, JSON_UNESCAPED_UNICODE)], 'id = ?', [$job]);
            $db->update('orders', ['status' => 'executed', 'executed_at' => now(), 'erp_doc' => $doc, 'erp_findoc' => ctype_digit((string) $r['id']) ? (int) $r['id'] : null], 'findoc = ?', [$findoc]);
            if ($o['batch_id']) {
                (new Batches())->closeIfDone($db, (int) $o['batch_id']);
            }
        });
        event('execute', (string) $findoc, ['doc' => $doc, 'voucher' => $voucher['number'] ?? null]);
        return ['ok' => true, 'doc' => $doc, 'voucher' => $voucher, 'print' => self::printUrls($findoc, true)];
    }

    /**
     * Τι τυπώνεται (Ρυθμίσεις → Εκτυπώσεις): στη συσκευασία ετικέτα / δελτίο, μετά τον μετασχηματισμό το παραστατικό του SoftOne.
     * Με μετασχηματισμό «αμέσως» τυπώνονται όλα μαζί.
     */
    public static function printUrls(int $findoc, bool $converted): array
    {
        $urls = [];
        if (!$converted || self::convertMode() === 'immediate') {
            $what = (string) App::config('app.print_after', 'label');
            if (in_array($what, ['label', 'both'], true)) {
                $urls[] = '/print/label/' . $findoc;
            }
            if (in_array($what, ['slip', 'both'], true)) {
                $urls[] = '/print/slip/' . $findoc;
            }
        }
        if ($converted && (bool) App::config('app.print_doc', false)) {
            $urls[] = '/print/doc/' . $findoc;
        }
        return $urls;
    }
}
