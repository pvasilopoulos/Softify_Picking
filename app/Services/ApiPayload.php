<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Settings;

/**
 * Σύνθεση payload για κάθε κλήση API προς το SoftOne (Ρυθμίσεις → Payloads Web Services).
 *
 * Η εφαρμογή φτιάχνει το βασικό αίτημα κάθε κλήσης· οι κανόνες της κλήσης το αλλάζουν πριν σταλεί:
 *  - διαδρομή JSON με τελείες: «COMPANY», «data.SALDOC.WHOUSE», «data.ITELINES.*.COMMENTS1» (* = κάθε γραμμή)·
 *    λίστα με μία εγγραφή (π.χ. SALDOC: [{…}]) διασχίζεται αυτόματα στην πρώτη εγγραφή
 *  - τιμή: σταθερά ή πρότυπο με μεταβλητές {ΟΜΑΔΑ.ΠΕΔΙΟ}· μόνη μεταβλητή → κρατά τον τύπο της
 *  - τύπος: auto / string / int / float / bool / json / remove
 *  - συνθήκη: «μόνο όταν {μεταβλητή} = / ≠ / κενό / όχι κενό / περιέχει …»
 * Το clientID και τα στοιχεία σύνδεσης προστίθενται μετά και δεν αλλάζουν από κανόνες.
 */
final class ApiPayload
{
    /** Κλήσεις που συντίθενται: τίτλος, πότε γίνεται. */
    public const CALLS = [
        'orders'   => ['Λήψη παραγγελιών', 'Σε κάθε συγχρονισμό'],
        'stock'    => ['Απόθεμα', 'Σε κάθε συγχρονισμό (αν έχει οριστεί υπηρεσία)'],
        'convert'  => ['Μετασχηματισμός παραγγελίας', 'Στην εκτέλεση παραγγελίας'],
        'print'    => ['Εκτύπωση παραστατικού', 'Μετά τον μετασχηματισμό, αν είναι ενεργή η εκτύπωση'],
        'stockfix' => ['Διόρθωση αποθέματος', 'Στην έγκριση καταμέτρησης (Ελλείψεις)'],
        'transfer' => ['Ενδοδιακίνηση', 'Από την αναφορά «Απόθεμα ανά χώρο»'],
        'image'    => ['Εικόνα είδους', 'Μία φορά για κάθε είδος χωρίς εικόνα'],
        'series'   => ['Σειρές παραστατικών', 'Με «Σειρές από SoftOne» στις ρυθμίσεις'],
        'purchases' => ['Παραγγελίες σε προμηθευτή', 'Στην οθόνη «Παραλαβή»'],
        'receive'  => ['Παραλαβή εμπορευμάτων', 'Στην καταχώριση παραλαβής'],
        'orderedit' => ['Αλλαγή παραγγελίας', 'Στην αποθήκευση ή έγκριση αλλαγής (module «Επεξεργασία παραγγελιών»)'],
        'returns' => ['Επιστροφή (πιστωτικό)', 'Στον έλεγχο επιστροφής ή με «Αποστολή στο SoftOne» (module «Επιστροφές & αλλαγές»)'],
    ];

    public const TYPES = ['auto' => 'Αυτόματο', 'string' => 'Κείμενο', 'int' => 'Ακέραιος', 'float' => 'Δεκαδικός', 'bool' => 'Ναι/Όχι (1/0)',
        'json' => 'JSON (αντικείμενο / λίστα)', 'remove' => 'Αφαίρεση πεδίου'];

    public const OPS = ['eq' => '=', 'ne' => '≠', 'in' => 'ένα από (a,b,c)', 'has' => 'περιέχει', 'empty' => 'κενό', 'filled' => 'όχι κενό'];

    /** Κλειδιά που δεν αλλάζουν ποτέ από κανόνες (σύνδεση). */
    private const LOCKED = ['clientID', 'appId', 'username', 'password', 'service'];

    private const COMMON = ['CFG.COMPANY', 'CFG.BRANCH', 'CFG.APPID', 'CFG.MODULE', 'CFG.REFID', 'NOW', 'TODAY', 'COMPANY_NAME'];

    /** Μεταβλητές ανά κλήση (για την παλέτα). */
    public static function vars(string $call): array
    {
        $v = ['Σύνδεση / γενικά' => self::COMMON];
        return match ($call) {
            'orders'   => $v + ['Συγχρονισμός' => ['SYNC.LAST', 'SYNC.LAST_DATE']],
            'image'    => $v + ['Είδος' => ['ITEM.MTRL']],
            'series'   => $v + ['Αίτημα' => ['OBJECT', 'SOSOURCE']],
            'print'    => $v + ['Παραστατικό' => ['DOC.OBJECT', 'DOC.KEY', 'DOC.FINCODE', 'DOC.ORDER']],
            'stockfix' => $v + ['Καταμέτρηση' => ['COUNT.ID', 'COUNT.MTRL', 'COUNT.ITEM_CODE', 'COUNT.ITEM_NAME', 'COUNT.COLOR', 'COUNT.SIZE', 'COUNT.BIN',
                'COUNT.COUNTED', 'COUNT.SYSTEM', 'COUNT.DIFF', 'COUNT.QTY', 'COUNT.DIRECTION', 'COUNT.NOTE', 'COUNT.USER_ID']],
            'convert'  => $v + PayloadMap::VARS + ['Σενάριο' => ['TARGET.OBJECT', 'TARGET.SERIES']],
            'transfer' => $v + ['Ενδοδιακίνηση' => ['TRANSFER.ID', 'TRANSFER.FROM', 'TRANSFER.TO', 'TRANSFER.FROM_NAME', 'TRANSFER.TO_NAME', 'TRANSFER.QTY', 'TRANSFER.LINES', 'TRANSFER.NOTE', 'TRANSFER.USER_ID'],
                'Γραμμή (σε διαδρομές με *)' => ['LINE.MTRL', 'LINE.QTY1', 'LINE.ITEM_CODE', 'LINE.ITEM_NAME', 'LINE.COLOR', 'LINE.SIZE', 'LINE.BIN', 'LINE.FROM_QTY']],
            'purchases' => $v + ['Αίτημα' => ['PO.FINDOC']],
            'receive'  => $v + ['Παραλαβή' => ['RECEIPT.ID', 'RECEIPT.PO_FINDOC', 'RECEIPT.PO_FINCODE', 'RECEIPT.SUPPLIER_ID', 'RECEIPT.SUPPLIER', 'RECEIPT.QTY', 'RECEIPT.LINES', 'RECEIPT.NOTE', 'RECEIPT.USER_ID'],
                'Γραμμή (σε διαδρομές με *)' => ['LINE.MTRL', 'LINE.QTY1', 'LINE.FINDOCS', 'LINE.MTRLINESS', 'LINE.ITEM_CODE', 'LINE.ITEM_NAME', 'LINE.COLOR', 'LINE.SIZE', 'LINE.BIN', 'LINE.ORDERED', 'LINE.EXTRA']],
            'orderedit' => $v + ['Αλλαγή' => ['EDIT.REQUEST', 'EDIT.FINDOC', 'EDIT.FINCODE', 'EDIT.USER', 'EDIT.USER_ID', 'EDIT.REASON', 'EDIT.FIELDS', 'EDIT.LINES'],
                'Παραγγελία (τρέχουσες τιμές)' => ['DB.fincode', 'DB.customer_name', 'DB.ship_address', 'DB.ship_zip', 'DB.ship_city', 'DB.phone', 'DB.email', 'DB.courier_code', 'DB.status']],
            'returns' => $v + ['Επιστροφή' => ['RETURN.ID', 'RETURN.CODE', 'RETURN.KIND', 'RETURN.FINDOC', 'RETURN.FINCODE', 'RETURN.ORIGINAL_FINDOC', 'RETURN.ORIGINAL_DOC', 'RETURN.CUSTOMER',
                'RETURN.ITEMS_VALUE', 'RETURN.EXCHANGE_VALUE', 'RETURN.SHIPPING', 'RETURN.FEE', 'RETURN.DUE', 'RETURN.USER', 'RETURN.DAMAGED_WHOUSE'],
                'Γραμμή (σε διαδρομές με *)' => ['LINE.MTRL', 'LINE.QTY1', 'LINE.PRICE', 'LINE.COMMENTS1']],
            default    => $v,
        };
    }

    /** Γνωστές διαδρομές ανά κλήση (για αυτόματη συμπλήρωση). */
    public static function paths(string $call, bool $custom): array
    {
        return match ($call) {
            'orders'   => $custom ? ['COMPANY', 'BRANCH'] : ['SqlName', 'param1', 'param2'],
            'stock'    => ['COMPANY'],
            'image'    => ['MTRL', 'COMPANY'],
            'series'   => $custom ? ['OBJECT', 'SOSOURCE', 'COMPANY'] : ['EDITOR', 'VALUE'],
            'print'    => ['OBJECT', 'KEY', 'FORM', 'TEMPLATE'],
            'transfer' => ['OBJECT', 'data.ITEDOC.SERIES', 'data.ITEDOC.COMMENTS', 'data.ITEDOC.TRNDATE', 'data.MTRDOC.WHOUSE', 'data.MTRDOC.WHOUSESEC', 'data.ITELINES.*.QTY1', 'data.ITELINES.*.COMMENTS1'],
            'purchases' => $custom ? ['COMPANY', 'BRANCH', 'FINDOC'] : ['SqlName', 'param1', 'param2'],
            'receive'  => ['OBJECT', 'FINDOC', 'data.PURDOC.SERIES', 'data.PURDOC.TRDR', 'data.PURDOC.COMMENTS', 'data.PURDOC.TRNDATE', 'data.MTRDOC.WHOUSE', 'data.ITELINES.*.QTY1', 'data.ITELINES.*.FINDOCS', 'data.ITELINES.*.MTRLINESS', 'data.ITELINES.*.COMMENTS1'],
            'stockfix' => ['OBJECT', 'data.ITEDOC.SERIES', 'data.ITEDOC.COMMENTS', 'data.ITEDOC.WHOUSE', 'data.ITEDOC.TRNDATE', 'data.MTRDOC.WHOUSE', 'data.ITELINES.*.QTY1', 'data.ITELINES.*.COMMENTS1'],
            'convert'  => array_merge($custom ? ['OBJECT', 'FINDOC'] : ['OBJECT'], ['data.SALDOC.SERIES', 'data.SALDOC.TRDR', 'data.SALDOC.COMMENTS', 'data.SALDOC.WHOUSE',
                'data.SALDOC.TRNDATE', 'data.SALDOC.SHIPMENT', 'data.SALDOC.PAYMENT', 'data.MTRDOC.WHOUSE', 'data.MTRDOC.CCCVOUCHER', 'data.ITELINES.*.QTY1', 'data.ITELINES.*.COMMENTS1',
                'data.ITELINES.*.PRICE'], $custom ? ['data.SOFTIFY.SOURCE'] : []),
            'orderedit' => array_merge($custom ? ['OBJECT', 'FINDOC', 'COMPANY', 'CHANGES', 'USER', 'REASON'] : ['OBJECT', 'KEY'], ['data.SALDOC.COMMENTS', 'data.SALDOC.REMARKS', 'data.SALDOC.SHIPMENT',
                'data.MTRDOC.SHIPPINGADDR', 'data.MTRDOC.SHPZIP', 'data.MTRDOC.SHPCITY', 'data.ITELINES.*.MTRLINES', 'data.ITELINES.*.MTRL', 'data.ITELINES.*.QTY1']),
            'returns' => array_merge($custom ? ['OBJECT', 'COMPANY', 'RETURN'] : ['OBJECT'], ['data.SALDOC.SERIES', 'data.SALDOC.TRDR', 'data.SALDOC.COMMENTS', 'data.SALDOC.TRNDATE',
                'data.MTRDOC.WHOUSE', 'data.ITELINES.*.MTRL', 'data.ITELINES.*.QTY1', 'data.ITELINES.*.PRICE', 'data.ITELINES.*.COMMENTS1']),
            default    => [],
        };
    }

    // ------------------------------------------------------------------ ρυθμίσεις

    /** Κανόνες που εφαρμόζονται στις κλήσεις (μόνο αποθηκευμένοι· οι παλιοί κανόνες εφαρμόζονται ακόμη από το PayloadMap). */
    public static function active(string $call): array
    {
        return is_array(App::config('soft1.api_payloads')) ? (self::config()[$call] ?? []) : [];
    }

    /** @return array<string, list<array>> κανόνες ανά κλήση (για την οθόνη: αν δεν έχει αποθηκευτεί ακόμη, οι παλιοί κανόνες του μετασχηματισμού) */
    public static function config(): array
    {
        $c = App::config('soft1.api_payloads');
        if (!is_array($c)) {
            $c = ['convert' => self::legacy()];   // παλιοί κανόνες «Σύνθεση payload» του μετασχηματισμού
        }
        $out = [];
        foreach (array_keys(self::CALLS) as $k) {
            $out[$k] = array_values(array_filter(array_map([self::class, 'clean'], (array) ($c[$k] ?? [])), static fn($r) => $r !== null));
        }
        return $out;
    }

    /** Κανόνες της παλιάς οθόνης (πίνακας.πεδίο) → διαδρομές στο data του αιτήματος. */
    public static function legacy(): array
    {
        $out = [];
        foreach ((array) (((array) (App::config('soft1.payload') ?? []))['rules'] ?? []) as $r) {
            if (!is_array($r) || ($r['field'] ?? '') === '') {
                continue;
            }
            $sec = (string) ($r['sec'] ?? 'SALDOC');
            if ($sec === 'SOFTIFY') {
                continue;
            }
            $out[] = ['path' => 'data.' . $sec . ($sec === 'ITELINES' ? '.*' : '') . '.' . $r['field'], 'value' => (string) ($r['value'] ?? ''),
                'type' => (string) ($r['type'] ?? 'auto'), 'skip' => !empty($r['skip'])];
        }
        return $out;
    }

    public static function clean(mixed $r): ?array
    {
        if (!is_array($r)) {
            return null;
        }
        $path = trim(preg_replace('/[^A-Za-z0-9_.*]/', '', (string) ($r['path'] ?? '')), '.');
        if ($path === '' || !empty($r['delete'])) {
            return null;
        }
        $type = array_key_exists((string) ($r['type'] ?? ''), self::TYPES) ? (string) $r['type'] : 'auto';
        $op = array_key_exists((string) ($r['if_op'] ?? ''), self::OPS) ? (string) $r['if_op'] : 'eq';
        return ['path' => mb_substr($path, 0, 120), 'value' => mb_substr((string) ($r['value'] ?? ''), 0, 2000), 'type' => $type, 'skip' => !empty($r['skip']),
            'if_var' => trim(preg_replace('/[^A-Za-z0-9_.]/', '', (string) ($r['if_var'] ?? ''))), 'if_op' => $op,
            'if_val' => mb_substr((string) ($r['if_val'] ?? ''), 0, 200), 'off' => !empty($r['off']), 'note' => mb_substr(trim((string) ($r['note'] ?? '')), 0, 120)];
    }

    /** Από τη φόρμα: apl[κλήση][i][path|value|type|skip|if_var|if_op|if_val|on|note] (on = ενεργός κανόνας). */
    public static function fromInput(array $in): array
    {
        $out = [];
        foreach (array_keys(self::CALLS) as $k) {
            $rows = array_map(static fn($r) => is_array($r) ? ['off' => empty($r['on'])] + $r : $r, (array) ($in[$k] ?? []));
            $rules = array_values(array_filter(array_map([self::class, 'clean'], $rows), static fn($r) => $r !== null));
            $out[$k] = array_slice($rules, 0, 80);
        }
        return $out;
    }

    /** Έλεγχος κανόνων (π.χ. JSON τιμές). @return list<string> σφάλματα */
    public static function validate(array $cfg): array
    {
        $err = [];
        foreach ($cfg as $call => $rules) {
            foreach ($rules as $r) {
                if ($r['type'] === 'json' && !preg_match('/\{[A-Z_]/', $r['value']) && json_decode($r['value']) === null && trim($r['value']) !== 'null') {
                    $err[] = (self::CALLS[$call][0] ?? $call) . ' · ' . $r['path'] . ': η τιμή δεν είναι έγκυρο JSON.';
                }
                if (in_array(explode('.', $r['path'])[0], self::LOCKED, true)) {
                    $err[] = (self::CALLS[$call][0] ?? $call) . ' · ' . $r['path'] . ': το πεδίο σύνδεσης δεν αλλάζει από κανόνα.';
                }
            }
        }
        return $err;
    }

    // ------------------------------------------------------------------ εφαρμογή

    /**
     * Εφαρμογή των κανόνων της κλήσης στο αίτημα.
     * @param array $ctx μεταβλητές (ΟΜΑΔΑ.ΠΕΔΙΟ => τιμή)· '@lines' => αρχικές γραμμές για τις μεταβλητές LINE.* σε διαδρομές με *
     * @param list<string> $changed διαδρομές που άλλαξαν (για την προεπισκόπηση)
     */
    public static function apply(string $call, array $req, array $ctx = [], ?array $rules = null, array &$changed = []): array
    {
        $rules ??= self::active($call);
        if (!$rules) {
            return $req;
        }
        $ctx += self::common();
        foreach ($rules as $r) {
            if (!empty($r['off']) || in_array(explode('.', $r['path'])[0], self::LOCKED, true) || !self::when($r, $ctx)) {
                continue;
            }
            $seg = explode('.', $r['path']);
            // «SALDOC» = η κεφαλίδα του παραστατικού, όποιο κι αν είναι το object (κανόνας σειράς → RETAILDOC κ.λπ.)
            if (($seg[0] ?? '') === 'data' && ($seg[1] ?? '') === 'SALDOC' && !isset($req['data']['SALDOC']) && isset($ctx['@header'])) {
                $seg[1] = (string) $ctx['@header'];
            }
            $req = self::walk($req, $seg, $r, $ctx, '', $changed);
        }
        return $req;
    }

    private static function walk(mixed $node, array $seg, array $r, array $ctx, string $at, array &$changed): mixed
    {
        $node = is_array($node) ? $node : [];
        $k = array_shift($seg);
        if ($k === '*') {
            foreach ($node as $i => $child) {
                $lc = $ctx;
                $src = $ctx['@lines'][$i] ?? $child;
                if (is_array($src)) {
                    $lc += self::flat(['LINE' => $src]);
                }
                if (!self::when($r, $lc)) {
                    continue;
                }
                $node[$i] = $seg ? self::walk($child, $seg, $r, $lc, $at . '.' . $i, $changed) : $node[$i];
            }
            return $node;
        }
        // Λίστα εγγραφών (π.χ. SALDOC: [{…}]) και όνομα πεδίου: η πρώτη εγγραφή
        if ($node !== [] && array_is_list($node) && !ctype_digit((string) $k)) {
            $node[0] = self::walk($node[0] ?? [], array_merge([$k], $seg), $r, $ctx, $at . '.0', $changed);
            return $node;
        }
        $path = ltrim($at . '.' . $k, '.');
        if ($r['type'] === 'remove' && !array_key_exists($k, $node)) {
            return $node;   // τίποτα να αφαιρεθεί
        }
        if (!$seg) {
            if ($r['type'] === 'remove') {
                if (array_key_exists($k, $node)) {
                    unset($node[$k]);
                    $changed[] = $path;
                }
                return $node;
            }
            $v = self::value($r, $ctx);
            if ($v === self::SKIP) {
                return $node;
            }
            $node[$k] = $v;
            $changed[] = $path;
            return $node;
        }
        // Νέος πίνακας κεφαλίδας (π.χ. data.MTRDOC.WHOUSE) → [{…}] όπως θέλει το SoftOne· αλλιώς αντικείμενο
        $isTable = !isset($node[$k]) && $at === 'data' && preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $k) && !ctype_digit((string) $seg[0]) && $seg[0] !== '*';
        $child = $node[$k] ?? ($isTable ? [[]] : []);
        $new = self::walk($child, $seg, $r, $ctx, $path, $changed);
        if (!isset($node[$k]) && ($new === [] || $new === [[]])) {
            return $node;   // παραλείφθηκε (κενή τιμή): δεν προστίθεται άδειος πίνακας
        }
        $node[$k] = $new;
        return $node;
    }

    private const SKIP = "\0skip";

    private static function value(array $r, array $ctx): mixed
    {
        $v = PayloadMap::render($r['value'], $ctx);
        if ($r['skip'] && ($v === null || $v === '')) {
            return self::SKIP;
        }
        return match ($r['type']) {
            'string' => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE),
            'int'    => (int) (is_string($v) ? str_replace(',', '.', $v) : $v),
            'float'  => (float) (is_string($v) ? str_replace(',', '.', $v) : $v),
            'bool'   => in_array(is_string($v) ? mb_strtolower(trim($v)) : $v, [1, true, '1', 'true', 'ναι', 'yes'], true) ? 1 : 0,
            'json'   => is_string($v) ? (json_decode($v, true) ?? $v) : $v,
            default  => $v,
        };
    }

    /** Συνθήκη του κανόνα («μόνο όταν»). */
    public static function when(array $r, array $ctx): bool
    {
        $var = (string) ($r['if_var'] ?? '');
        if ($var === '') {
            return true;
        }
        if (str_starts_with($var, 'LINE.') && !array_key_exists($var, $ctx)) {
            return true;   // συνθήκη γραμμής: ελέγχεται ανά γραμμή, στη διάσχιση του «*»
        }
        $v = $ctx[$var] ?? (str_starts_with($var, 'DB.') ? ($ctx['DB.' . strtolower(substr($var, 3))] ?? null) : null);
        $s = is_bool($v) ? ($v ? '1' : '0') : (is_scalar($v) ? trim((string) $v) : '');
        $want = trim((string) ($r['if_val'] ?? ''));
        return match ($r['if_op'] ?? 'eq') {
            'ne'     => $s !== $want,
            'in'     => in_array($s, array_map('trim', explode(',', $want)), true),
            'has'    => $want !== '' && mb_stripos($s, $want) !== false,
            'empty'  => $s === '',
            'filled' => $s !== '',
            default  => $s === $want,
        };
    }

    /** Μεταβλητές που υπάρχουν σε κάθε κλήση. */
    public static function common(): array
    {
        $c = static fn(string $k) => (string) (App::config('soft1.' . $k) ?? '');
        return ['CFG.COMPANY' => $c('company'), 'CFG.BRANCH' => $c('branch'), 'CFG.APPID' => $c('appId'), 'CFG.MODULE' => $c('module'), 'CFG.REFID' => $c('refid'),
            'NOW' => date('Y-m-d H:i:s'), 'TODAY' => date('Y-m-d'), 'COMPANY_NAME' => (string) App::config('app.company_name', '')];
    }

    // ------------------------------------------------------------------ πλαίσια μεταβλητών

    public static function syncCtx(): array
    {
        $last = (string) (Settings::meta('last_sync') ?? '');
        return ['SYNC.LAST' => $last, 'SYNC.LAST_DATE' => $last !== '' ? substr($last, 0, 10) : ''];
    }

    /** Μετασχηματισμός: το μπλοκ SOFTIFY, οι στήλες της παραγγελίας (DB.*) και οι αρχικές γραμμές. */
    public static function convertCtx(array $data, string $object): array
    {
        $ctx = self::flat((array) ($data['SOFTIFY'] ?? []));
        $findoc = (int) ($data['SOFTIFY']['ORDER']['FINDOC'] ?? $data['ITELINES'][0]['FINDOCS'] ?? 0);
        if ($findoc && ($o = App::db()->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]))) {
            foreach ($o as $k => $v) {
                if (is_scalar($v) || $v === null) {
                    $ctx['DB.' . strtolower((string) $k)] = $v;
                }
            }
        }
        $head = (string) (array_key_first(array_diff_key($data, ['ITELINES' => 1, 'SOFTIFY' => 1])) ?? 'SALDOC');
        $ctx['TARGET.OBJECT'] = $object;
        $ctx['TARGET.SERIES'] = $data[$head][0]['SERIES'] ?? null;
        $ctx['@header'] = $head;
        $ctx['@lines'] = array_values((array) ($data['ITELINES'] ?? []));
        return $ctx;
    }

    public static function stockfixCtx(array $data, string $object): array
    {
        $ctx = self::flat(['COUNT' => (array) ($data['SOFTIFY']['COUNT'] ?? [])]);
        $ctx['@header'] = $object;
        $ctx['@lines'] = array_values((array) ($data['ITELINES'] ?? []));
        return $ctx;
    }

    public static function transferCtx(array $data, string $object): array
    {
        $ctx = self::flat(['TRANSFER' => (array) ($data['SOFTIFY']['TRANSFER'] ?? [])]);
        $ctx['@header'] = $object;
        $ctx['@lines'] = array_values((array) ($data['SOFTIFY']['@lines'] ?? $data['ITELINES'] ?? []));
        return $ctx;
    }

    public static function receiveCtx(array $data, string $object): array
    {
        $ctx = self::flat(['RECEIPT' => (array) ($data['SOFTIFY']['RECEIPT'] ?? [])]);
        $ctx['@header'] = $object;
        $ctx['@lines'] = array_values((array) ($data['SOFTIFY']['@lines'] ?? $data['ITELINES'] ?? []));
        return $ctx;
    }

    public static function flat(array $a, string $p = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $key = $p === '' ? (string) $k : $p . '.' . $k;
            if (is_array($v) && !array_is_list($v)) {
                $out += self::flat($v, $key);
            } elseif (!is_array($v)) {
                $out[$key] = $v;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ βασικά αιτήματα (ίδια για την πραγματική κλήση και την προεπισκόπηση)

    /** @return array{0:array, 1:array} [αίτημα χωρίς στοιχεία σύνδεσης, μεταβλητές] */
    public static function base(string $call, array $a = []): array
    {
        $c = static fn(string $k) => App::config('soft1.' . $k);
        $custom = $c('api') !== 'standard';
        $company = (string) $c('company');
        switch ($call) {
            case 'orders':
                return [$custom ? ['COMPANY' => $company, 'BRANCH' => (string) $c('branch')] : ['service' => 'SqlData', 'SqlName' => (string) $c('pending_sql'), 'param1' => $company], self::syncCtx()];
            case 'stock':
                return [['COMPANY' => $company], []];
            case 'image':
                return [['MTRL' => (int) ($a['mtrl'] ?? 0), 'COMPANY' => $company], ['ITEM.MTRL' => (int) ($a['mtrl'] ?? 0)]];
            case 'series':
                $obj = (string) ($a['object'] ?? 'SALDOC');
                $so = $a['sosource'] ?? null;
                $ctx = ['OBJECT' => $obj, 'SOSOURCE' => $so];
                return [!empty($a['custom']) ? ['OBJECT' => $obj, 'SOSOURCE' => (string) ($so ?? ''), 'COMPANY' => $company]
                    : ['service' => 'getSelectorData', 'EDITOR' => '1|SERIES|SERIES|' . ($so ? 'SOSOURCE=' . $so : '') . '|', 'VALUE' => ''], $ctx];
            case 'print':
                $p = (array) $c('print');
                return [['OBJECT' => (string) ($a['object'] ?? 'SALDOC'), 'KEY' => (string) ($a['key'] ?? ''), 'FORM' => (string) ($p['form'] ?? ''), 'TEMPLATE' => (string) ($p['template'] ?? '')],
                    ['DOC.OBJECT' => (string) ($a['object'] ?? 'SALDOC'), 'DOC.KEY' => (string) ($a['key'] ?? ''), 'DOC.FINCODE' => (string) ($a['fincode'] ?? ''), 'DOC.ORDER' => (string) ($a['order'] ?? '')]];
            case 'convert':
                $data = (array) ($a['data'] ?? []);
                $obj = (string) ($a['object'] ?? 'SALDOC');
                $ctx = self::convertCtx($data, $obj);
                $src = (int) ($data['ITELINES'][0]['FINDOCS'] ?? 0);
                $pm = isset($a['pm']) ? (array) $a['pm'] : null;
                return [$custom ? ['OBJECT' => $obj, 'FINDOC' => $src, 'data' => PayloadMap::shape($data, false, $pm)]
                    : ['service' => 'setData', 'OBJECT' => $obj, 'data' => PayloadMap::shape($data, true, $pm)], $ctx];
            case 'stockfix':
                $data = (array) ($a['data'] ?? []);
                $obj = (string) ($a['object'] ?? 'ITEDOC');
                $ctx = self::stockfixCtx($data, $obj);
                unset($data['SOFTIFY']);
                return [$custom ? ['OBJECT' => $obj, 'FINDOC' => 0, 'data' => $data] : ['service' => 'setData', 'OBJECT' => $obj, 'data' => $data], $ctx];
            case 'transfer':
                $data = (array) ($a['data'] ?? []);
                $obj = (string) ($a['object'] ?? 'ITEDOC');
                $ctx = self::transferCtx($data, $obj);
                unset($data['SOFTIFY']);
                return [$custom ? ['OBJECT' => $obj, 'COMPANY' => $company, 'data' => $data] : ['service' => 'setData', 'OBJECT' => $obj, 'data' => $data], $ctx];
            case 'purchases':
                $f = (int) ($a['findoc'] ?? 0);
                return [$custom ? array_filter(['COMPANY' => $company, 'BRANCH' => (string) $c('branch'), 'FINDOC' => $f ?: null], static fn($v) => $v !== null)
                    : ['service' => 'SqlData', 'SqlName' => (string) $c('purchase_sql'), 'param1' => $company, 'param2' => (string) ($f ?: '')], ['PO.FINDOC' => $f]];
            case 'receive':
                $data = (array) ($a['data'] ?? []);
                $obj = (string) ($a['object'] ?? 'PURDOC');
                $ctx = self::receiveCtx($data, $obj);
                $po = (int) ($data['SOFTIFY']['RECEIPT']['PO_FINDOC'] ?? $data['ITELINES'][0]['FINDOCS'] ?? 0);
                unset($data['SOFTIFY']);
                return [$custom ? ['OBJECT' => $obj, 'FINDOC' => $po, 'COMPANY' => $company, 'data' => $data] : ['service' => 'setData', 'OBJECT' => $obj, 'data' => $data], $ctx];
            case 'orderedit':
                // Αλλαγή πεδίων της ίδιας παραγγελίας (module «Επεξεργασία παραγγελιών»): μόνο ό,τι άλλαξε
                $data = (array) ($a['data'] ?? []);
                $obj = (string) ($a['object'] ?? 'SALDOC');
                $ed = (array) ($data['SOFTIFY']['EDIT'] ?? []);
                $ctx = self::flat(['EDIT' => array_diff_key($ed, ['CHANGES' => 1])]);
                $f = (int) ($ed['FINDOC'] ?? 0);
                if ($f && ($o = App::db()->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$f]))) {
                    foreach ($o as $k => $v) {
                        if (is_scalar($v) || $v === null) {
                            $ctx['DB.' . strtolower((string) $k)] = $v;
                        }
                    }
                }
                $ctx['@header'] = $obj;
                $ctx['@lines'] = array_values((array) ($data['ITELINES'] ?? []));
                unset($data['SOFTIFY']);
                return [$custom ? ['OBJECT' => $obj, 'FINDOC' => $f, 'COMPANY' => $company, 'CHANGES' => array_values((array) ($ed['CHANGES'] ?? [])),
                    'USER' => (string) ($ed['USER'] ?? ''), 'REASON' => (string) ($ed['REASON'] ?? ''), 'data' => $data]
                    : ['service' => 'setData', 'OBJECT' => $obj, 'KEY' => (string) $f, 'data' => $data], $ctx];
            case 'returns':
                // Πιστωτικό / δελτίο επιστροφής (module «Επιστροφές & αλλαγές»)
                $data = (array) ($a['data'] ?? []);
                $obj = (string) ($a['object'] ?? 'SALDOC');
                $rt = (array) ($data['SOFTIFY']['RETURN'] ?? []);
                $ctx = self::flat(['RETURN' => array_diff_key($rt, ['LINES' => 1, 'EXCHANGE' => 1, 'REFUNDS' => 1])]);
                $ctx['@header'] = $obj;
                $ctx['@lines'] = array_values((array) ($data['ITELINES'] ?? []));
                unset($data['SOFTIFY']);
                return [$custom ? ['OBJECT' => $obj, 'COMPANY' => $company, 'RETURN' => $rt, 'data' => $data] : ['service' => 'setData', 'OBJECT' => $obj, 'data' => $data], $ctx];
        }
        return [[], []];
    }

    /** Βασικό αίτημα + κανόνες. */
    public static function build(string $call, array $a = [], ?array $rules = null, array &$changed = []): array
    {
        [$req, $ctx] = self::base($call, $a);
        return self::apply($call, $req, $ctx, $rules, $changed);
    }

    // ------------------------------------------------------------------ προεπισκόπηση

    /** Δείγμα παραμέτρων για την προεπισκόπηση κάθε κλήσης (από πραγματικά δεδομένα όπου υπάρχουν). @return array{args:array, note:string} */
    public static function sample(string $call): array
    {
        $db = App::db();
        switch ($call) {
            case 'convert':
                $s = WsPayloads::sampleOrder(true);
                $data = $s['data'];
                $o = (array) ($data['_order'] ?? []);
                unset($data['_order']);
                return ['args' => ['data' => $data, 'object' => $o ? Execute::target($o)['object'] : (string) (((array) App::config('soft1.execute'))['object'] ?? 'SALDOC')],
                    'note' => $s['real'] ? 'Από την παραγγελία ' . $s['fincode'] . ' (σειρά ' . ($o['series'] ?? '—') . ')' : 'Ενδεικτική παραγγελία'];
            case 'image':
                $m = (int) ($db->value('SELECT mtrl FROM order_lines WHERE tenant_id = {T} ORDER BY id DESC LIMIT 1') ?? 9001);
                return ['args' => ['mtrl' => $m], 'note' => 'Είδος ' . $m];
            case 'series':
                $custom = App::config('soft1.api') !== 'standard' && trim((string) (((array) App::config('soft1.endpoints'))['series'] ?? '')) !== '';
                return ['args' => ['object' => 'SALDOC', 'sosource' => Series::SOSOURCE['SALDOC'] ?? 1351, 'custom' => $custom], 'note' => 'Σειρές SALDOC' . ($custom ? ' · custom υπηρεσία' : ' · getSelectorData')];
            case 'print':
                $o = $db->one("SELECT findoc, fincode, series, erp_findoc, erp_doc FROM orders WHERE tenant_id = {T} AND erp_findoc IS NOT NULL ORDER BY executed_at DESC LIMIT 1");
                return ['args' => ['object' => $o ? Execute::target($o)['object'] : 'SALDOC', 'key' => (string) ($o['erp_findoc'] ?? '67890'), 'fincode' => (string) ($o['erp_doc'] ?? 'ΤΔΑ0001'), 'order' => (string) ($o['fincode'] ?? 'ΠΑΡ0001')],
                    'note' => $o ? 'Παραστατικό ' . $o['erp_doc'] : 'Ενδεικτικό παραστατικό'];
            case 'stockfix':
                $c = $db->one('SELECT * FROM stock_counts WHERE tenant_id = {T} AND diff <> 0 ORDER BY id DESC LIMIT 1')
                    ?? ['id' => 0, 'mtrl' => 9001, 'erp_mtrl' => null, 'dim1' => null, 'dim2' => null, 'dim3' => null, 'item_code' => 'SKU-1', 'item_name' => 'Δείγμα', 'color' => '', 'size' => '',
                        'bin' => 'A-01', 'counted' => 2, 'system_qty' => 3, 'diff' => -1, 'note' => '', 'created_by' => null];
                return ['args' => ['object' => StockFix::config()['object'], 'data' => (new StockFix())->payload($c)], 'note' => !empty($c['id']) ? 'Από την καταμέτρηση ' . $c['item_code'] : 'Ενδεικτική καταμέτρηση'];
            case 'transfer':
                $t = $db->one('SELECT * FROM transfers WHERE tenant_id = {T} ORDER BY id DESC LIMIT 1');
                if (!$t) {
                    $s = Transfers::suggest()[0] ?? ['mtrl' => 9001, 'from' => Transfers::sources()[0] ?? '2000', 'qty' => 1.0, 'code' => 'SKU-1', 'name' => 'Δείγμα', 'color' => '', 'size' => '', 'bin' => 'A-01', 'max' => 3.0];
                    $t = ['id' => 0, 'from_store' => $s['from'], 'to_store' => Transfers::config()['to'], 'qty' => $s['qty'], 'note' => '', 'created_by' => null,
                        'items' => json_encode([['mtrl' => $s['mtrl'], 'erp_mtrl' => null, 'dim1' => null, 'dim2' => null, 'dim3' => null, 'code' => $s['code'], 'name' => $s['name'],
                            'color' => $s['color'], 'size' => $s['size'], 'bin' => $s['bin'], 'qty' => $s['qty'], 'have' => $s['max']]])];
                }
                return ['args' => ['object' => Transfers::config()['object'], 'data' => (new Transfers())->payload($t)],
                    'note' => !empty($t['id']) ? 'Από την ενδοδιακίνηση T' . $t['id'] : 'Ενδεικτική ενδοδιακίνηση (από τις προτάσεις της αναφοράς)'];
            case 'purchases':
                return ['args' => ['findoc' => 0], 'note' => 'Όλες οι ανοιχτές παραγγελίες σε προμηθευτή'];
            case 'receive':
                $rc = $db->one('SELECT * FROM receipts WHERE tenant_id = {T} ORDER BY id DESC LIMIT 1');
                return $rc ? ['args' => ['object' => Receiving::config()['object'], 'data' => (new Receiving())->payload($rc)], 'note' => 'Από την παραλαβή R' . $rc['id']]
                    : ['args' => ['object' => Receiving::config()['object'], 'data' => Receiving::samplePayload()], 'note' => 'Ενδεικτική παραλαβή'];
            case 'returns':
                return class_exists(\Modules\Returns\Returns::class) && \App\Core\Modules::on('returns') ? \Modules\Returns\Returns::sample() : ['args' => [], 'note' => 'Το module «Επιστροφές & αλλαγές» δεν είναι ενεργό'];
            case 'orderedit':
                return class_exists(\Modules\Orderedit\Edits::class) ? \Modules\Orderedit\Edits::sample() : ['args' => [], 'note' => 'Το module «Επεξεργασία παραγγελιών» δεν υπάρχει'];
        }
        return ['args' => [], 'note' => ''];
    }

    /** Προεπισκόπηση: βασικό και τελικό αίτημα, με τις γραμμές που άλλαξαν. */
    public static function preview(string $call, ?array $rules = null, ?array $pm = null): array
    {
        $s = self::sample($call);
        if ($pm !== null) {
            $s['args']['pm'] = $pm;
        }
        $rules ??= self::config()[$call] ?? [];
        [$base, $ctx] = self::base($call, $s['args']);
        $changed = [];
        $final = self::apply($call, $base, $ctx, $rules, $changed);
        $vals = [];
        foreach ($ctx + self::common() as $k => $v) {
            if ($k[0] !== '@' && (is_scalar($v) || $v === null)) {
                $vals[$k] = $v;
            }
        }
        return ['note' => $s['note'], 'base' => self::pretty($base), 'final' => self::pretty($final), 'changed' => array_values(array_unique($changed)),
            'lines' => self::lines($final, array_flip($changed)), 'vars' => $vals];
    }

    public static function pretty(array $v): string
    {
        return (string) json_encode($v === [] ? new \stdClass() : $v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** JSON γραμμή-γραμμή με τη διαδρομή κάθε πεδίου, για επισήμανση όσων άλλαξαν. @return list<array{t:string, c:bool}> */
    public static function lines(mixed $v, array $changed, string $path = '', int $ind = 0, ?string $key = null, bool $last = true): array
    {
        $pad = str_repeat('    ', $ind);
        $pre = $pad . ($key !== null ? json_encode($key, JSON_UNESCAPED_UNICODE) . ': ' : '');
        $comma = $last ? '' : ',';
        $hit = $path !== '' && isset($changed[$path]);
        if (is_array($v) && $v !== []) {
            $list = array_is_list($v);
            $out = [['t' => $pre . ($list ? '[' : '{'), 'c' => $hit]];
            $keys = array_keys($v);
            foreach ($keys as $i => $k) {
                $p = ltrim($path . '.' . $k, '.');
                foreach (self::lines($v[$k], $changed, $p, $ind + 1, $list ? null : (string) $k, $i === count($keys) - 1) as $l) {
                    $out[] = $hit ? ['t' => $l['t'], 'c' => true] : $l;
                }
            }
            $out[] = ['t' => $pad . ($list ? ']' : '}') . $comma, 'c' => $hit];
            return $out;
        }
        $txt = is_array($v) ? '{}' : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return [['t' => $pre . $txt . $comma, 'c' => $hit]];
    }
}
