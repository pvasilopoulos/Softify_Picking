<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Τα αιτήματα (payloads) που στέλνει η εφαρμογή στα Web Services του SoftOne, φτιαγμένα από τις τρέχουσες
 * ρυθμίσεις της εταιρείας, μαζί με την αναμενόμενη απάντηση και την τελευταία πραγματική κλήση (soft1_log).
 * Κωδικός και clientID δεν εμφανίζονται ποτέ.
 */
final class WsPayloads
{
    private const PW = '••••••';
    private const CID = '‹clientID από το Login›';

    /** @return list<array{key:string,title:string,when:string,method:string,url:string,request:array,response:array,note:string,configured:bool,log:?array}> */
    public static function all(): array
    {
        $c = static fn(string $k, mixed $d = '') => App::config('soft1.' . $k, $d);
        $url = rtrim((string) $c('url'), '/');
        $base = $url !== '' ? $url : 'https://‹εταιρεία›.oncloud.gr/s1services';
        $appId = (string) $c('appId');
        $company = (string) $c('company');
        $branch = (string) $c('branch');
        $custom = $c('api') !== 'standard';
        $auth = $c('auth') === 'authenticate';
        $ep = static function (string $k) use ($c): string {
            $e = (array) $c('endpoints', []);
            if ($k === 'print' && empty($e['print'])) {
                $e['print'] = ((array) $c('print', []))['endpoint'] ?? '';
            }
            return trim((string) ($e[$k] ?? ''), ' /');
        };
        $epUrl = static fn(string $k) => $base . '/' . ($ep($k) !== '' ? $ep($k) : '‹διαδρομή υπηρεσίας›');
        $sess = ['clientID' => self::CID, 'appId' => $appId];
        $out = [];

        $out[] = ['key' => 'login', 'title' => 'Login', 'when' => 'Πρώτη κλήση και όταν λήξει η σύνδεση', 'method' => 'POST', 'url' => $base,
            'request' => ['service' => 'login', 'username' => (string) $c('username'), 'password' => self::PW, 'appId' => $appId],
            'response' => ['success' => true, 'clientID' => '…', 'objs' => [['COMPANY' => $company ?: '1000', 'BRANCH' => $branch ?: '1000', 'MODULE' => '0', 'REFID' => '1']]],
            'note' => 'Ο κωδικός δεν εμφανίζεται εδώ· στέλνεται κρυπτογραφημένα μέσω HTTPS.', 'configured' => $url !== '' && $c('username') !== ''];

        if ($auth) {
            $out[] = ['key' => 'authenticate', 'title' => 'Authenticate', 'when' => 'Αμέσως μετά το Login', 'method' => 'POST', 'url' => $base,
                'request' => ['service' => 'authenticate', 'clientID' => self::CID, 'COMPANY' => $company, 'BRANCH' => $branch, 'MODULE' => (string) $c('module'), 'REFID' => (string) $c('refid')],
                'response' => ['success' => true, 'clientID' => '…'], 'note' => '', 'configured' => true];
        }

        $sample = self::sampleOrder();
        if ($custom) {
            $out[] = ['key' => 'custom:orders', 'title' => 'Λήψη παραγγελιών', 'when' => 'Σε κάθε συγχρονισμό', 'method' => 'POST', 'url' => $epUrl('orders'),
                'request' => ['COMPANY' => $company, 'BRANCH' => $branch] + $sess,
                'response' => ['success' => true, 'rows' => [['FINDOC' => 12345, 'HEADER' => ['FINCODE' => 'ΠΑΡ0001', 'TRDR' => 501, 'TRNDATE' => date('Y-m-d'), '…' => '…'],
                    'DETAILS' => [['MTRLINES' => 1, 'MTRL' => 9001, 'CODE' => '10471', 'QTY1' => 1, '…' => '…']]]]],
                'note' => 'Γίνεται δεκτή και επίπεδη μορφή γραμμών (rows / data / orders).', 'configured' => $ep('orders') !== ''];
            $out[] = ['key' => 'custom:convert', 'title' => 'Μετασχηματισμός (εκτέλεση)', 'when' => 'Στην εκτέλεση παραγγελίας', 'method' => 'POST', 'url' => $epUrl('convert'),
                'request' => ['OBJECT' => (string) (((array) $c('execute', []))['object'] ?? 'SALDOC'), 'FINDOC' => $sample['findoc'], 'data' => PayloadMap::shape($sample['data'], false)] + $sess,
                'response' => ['success' => true, 'id' => 67890, 'fincode' => 'ΤΔΑ0001'],
                'note' => $sample['real'] ? 'Παράδειγμα από την ανοιχτή παραγγελία ' . $sample['fincode'] . ' με τις τρέχουσες ρυθμίσεις εκτέλεσης.' : 'Ενδεικτικό παράδειγμα (δεν υπάρχει ανοιχτή παραγγελία).',
                'configured' => $ep('convert') !== ''];
            $p = (array) $c('print', []);
            $out[] = ['key' => 'custom:print', 'title' => 'Εκτύπωση παραστατικού', 'when' => 'Μετά την εκτέλεση, αν είναι ενεργή η εκτύπωση', 'method' => 'POST', 'url' => $epUrl('print'),
                'request' => ['OBJECT' => 'SALDOC', 'KEY' => '67890', 'FORM' => (string) ($p['form'] ?? ''), 'TEMPLATE' => (string) ($p['template'] ?? '')] + $sess,
                'response' => ['success' => true, 'url' => '/s1services/getFile?…'], 'note' => 'Εναλλακτικά { success, pdf: base64 }.', 'configured' => $ep('print') !== ''];
            $out[] = ['key' => 'custom:stock', 'title' => 'Απόθεμα', 'when' => 'Σε κάθε συγχρονισμό (προαιρετικό)', 'method' => 'POST', 'url' => $epUrl('stock'),
                'request' => ['COMPANY' => $company] + $sess,
                'response' => ['success' => true, 'rows' => [['MTRL' => 9001, 'MtrDim1' => 0, 'MtrDim2' => 0, 'STOCK' => 12]]], 'note' => '', 'configured' => $ep('stock') !== ''];
        } else {
            $out[] = ['key' => 'SqlData', 'title' => 'Λήψη παραγγελιών (SqlData)', 'when' => 'Σε κάθε συγχρονισμό', 'method' => 'POST', 'url' => $base,
                'request' => ['service' => 'SqlData', 'SqlName' => (string) $c('pending_sql'), 'param1' => $company] + $sess,
                'response' => ['success' => true, 'rows' => [['FINDOC' => 12345, 'FINCODE' => 'ΠΑΡ0001', '…' => '…']]], 'note' => '', 'configured' => $c('pending_sql') !== ''];
            $out[] = ['key' => 'setData', 'title' => 'Μετασχηματισμός (setData)', 'when' => 'Στην εκτέλεση παραγγελίας', 'method' => 'POST', 'url' => $base,
                'request' => ['service' => 'setData', 'OBJECT' => (string) (((array) $c('execute', []))['object'] ?? 'SALDOC'), 'data' => \App\Soft1\HttpClient::standardData($sample['data'])] + $sess,
                'response' => ['success' => true, 'id' => 67890, 'data' => ['FINCODE' => 'ΤΔΑ0001']], 'note' => $sample['real'] ? 'Από την παραγγελία ' . $sample['fincode'] . '.' : 'Ενδεικτικό παράδειγμα.', 'configured' => true];
        }

        // Κλήσεις χωρίς κάρτα παραπάνω: διόρθωση αποθέματος, εικόνες, σειρές
        $fixObj = (string) (((array) $c('stockfix', []))['object'] ?? 'ITEDOC') ?: 'ITEDOC';
        $out[] = ['key' => $custom ? 'custom:convert' : 'setData', 'call' => 'stockfix', 'title' => 'Διόρθωση αποθέματος', 'when' => 'Στην έγκριση καταμέτρησης (Ελλείψεις)', 'method' => 'POST',
            'url' => $custom ? $epUrl('convert') : $base, 'request' => [], 'response' => ['success' => true, 'id' => 67891] + ($custom ? ['fincode' => 'ΔΑΠ0001'] : ['data' => ['FINCODE' => 'ΔΑΠ0001']]),
            'note' => 'Παραστατικό ' . $fixObj . ' με τη σειρά μείωσης ή αύξησης· στέλνεται από την ίδια υπηρεσία με τον μετασχηματισμό.', 'configured' => true];
        $out[] = ['key' => $custom ? 'custom:transfer' : 'setData', 'call' => 'transfer', 'title' => 'Ενδοδιακίνηση', 'when' => 'Από την αναφορά «Απόθεμα ανά χώρο»', 'method' => 'POST',
            'url' => $custom ? $epUrl('transfer') : $base, 'request' => [], 'response' => ['success' => true, 'id' => 67892] + ($custom ? ['fincode' => 'ΕΝΔ0001'] : ['data' => ['FINCODE' => 'ΕΝΔ0001']]),
            'note' => 'Ένα ITEDOC ανά χώρο προέλευσης: MTRDOC.WHOUSE = προέλευση, MTRDOC.WHOUSESEC = προορισμός, γραμμές MTRL / QTY1.', 'configured' => !$custom || $ep('transfer') !== ''];
        if ($custom) {
            $out[] = ['key' => 'custom:image', 'call' => 'image', 'title' => 'Εικόνα είδους', 'when' => 'Μία φορά για κάθε είδος χωρίς εικόνα', 'method' => 'POST', 'url' => $epUrl('image'),
                'request' => [], 'response' => ['success' => true, 'image' => '‹base64›'], 'note' => 'Γίνεται δεκτό και data: URI ή hex (0x…).', 'configured' => $ep('image') !== ''];
        }
        if (\App\Core\Modules::on('orderedit')) {
            $out[] = ['key' => $custom ? 'custom:orderedit' : 'setData', 'call' => 'orderedit', 'title' => 'Αλλαγή παραγγελίας', 'when' => 'Στην αποθήκευση ή έγκριση αλλαγής (Επεξεργασία παραγγελιών)', 'method' => 'POST',
                'url' => $custom ? $epUrl('orderedit') : $base, 'request' => [], 'response' => ['success' => true, 'id' => 12345],
                'note' => $custom ? 'Η υπηρεσία παίρνει τη λίστα CHANGES (FIELD, PATH, OLD, NEW) και το data με τα πεδία του παραστατικού· ενημερώνει το ίδιο παραστατικό (FINDOC).'
                    : 'setData με KEY = FINDOC: μόνο τα πεδία που άλλαξαν. Σε αλλαγή γραμμών στέλνονται όλες οι γραμμές με το MTRLINES τους· όσες λείπουν διαγράφονται.',
                'configured' => !$custom || $ep('orderedit') !== ''];
        }
        $serCustom = $custom && $ep('series') !== '';
        $out[] = ['key' => $serCustom ? 'custom:series' : 'getSelectorData', 'call' => 'series', 'title' => 'Σειρές παραστατικών', 'when' => 'Με «Σειρές από SoftOne» στις ρυθμίσεις', 'method' => 'POST',
            'url' => $serCustom ? $epUrl('series') : $base, 'request' => [],
            'response' => $serCustom ? ['success' => true, 'rows' => [['SERIES' => 7021, 'CODE' => 'ΤΔΑ', 'NAME' => 'Τιμολόγιο-Δελτίο Αποστολής']]] : ['success' => true, 'model' => [['name' => 'SERIES'], ['name' => 'NAME']], 'data' => [[7021, 'Τιμολόγιο-Δελτίο Αποστολής']]],
            'note' => '', 'configured' => true];
        $map = ['custom:orders' => 'orders', 'SqlData' => 'orders', 'custom:convert' => 'convert', 'setData' => 'convert', 'custom:print' => 'print', 'custom:stock' => 'stock'];
        foreach ($out as &$o) {
            $o['call'] ??= $map[$o['key']] ?? null;
            $o['log'] = self::last($o['key']);
        }
        unset($o);
        return $out;
    }

    /** @return array{findoc:int, fincode:string, data:array, real:bool} */
    /** Δείγμα από πραγματική εκκρεμή παραγγελία· $raw = πριν τους κανόνες σύνθεσης (με '_order'). */
    public static function sampleOrder(bool $raw = false): array
    {
        $db = App::db();
        $o = $db->one("SELECT * FROM orders WHERE tenant_id = {T} AND status IN ('open','batched') ORDER BY findoc LIMIT 1");
        if ($o) {
            $lines = $db->all('SELECT * FROM order_lines WHERE tenant_id = {T} AND findoc = ? ORDER BY linenum LIMIT 5', [$o['findoc']]);
            // Για το παράδειγμα: ολόκληρη η ποσότητα κάθε γραμμής θεωρείται συλλεγμένη
            foreach ($lines as &$l) {
                $l['qty_picked'] = $l['qty_checked'] = $l['qty_open'];
                $l['qty_short'] = 0; $l['qty_alloc'] = $l['qty_open'];
            }
            unset($l);
            $data = (new Execute())->payload($o, $lines, null, $raw);
            if ($data['ITELINES']) {
                return ['findoc' => (int) $o['findoc'], 'fincode' => (string) $o['fincode'], 'data' => $data, 'real' => true];
            }
        }
        $cfg = (array) App::config('soft1.execute');
        return ['findoc' => 12345, 'fincode' => '', 'real' => false, 'data' => [
            'SALDOC' => [array_merge(['SERIES' => (int) ($cfg['series'] ?? 0), 'TRDR' => 501, 'COMMENTS' => 'Softify Picking · ΠΑΡ0001'], (array) ($cfg['header'] ?? []))],
            'ITELINES' => [['MTRL' => 9001, 'QTY1' => 1, 'FINDOCS' => 12345, 'MTRLINESS' => 1]]]];
    }

    /** Τελευταία πραγματική κλήση της υπηρεσίας (χωρίς κωδικό / clientID, όπως καταγράφεται). */
    private static function last(string $service): ?array
    {
        $r = App::db()->one('SELECT at, ok, ms, request, response, error FROM soft1_log WHERE tenant_id = {T} AND service = ? ORDER BY id DESC LIMIT 1', [$service]);
        if (!$r) {
            return null;
        }
        $dec = static function ($v) {
            $j = json_decode((string) $v, true);
            return is_array($j) ? json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $v;
        };
        return ['at' => $r['at'], 'ok' => (bool) $r['ok'], 'ms' => (int) $r['ms'], 'request' => $dec($r['request']), 'response' => $dec($r['response']), 'error' => (string) $r['error']];
    }

    public static function json(array $v): string
    {
        return (string) json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
