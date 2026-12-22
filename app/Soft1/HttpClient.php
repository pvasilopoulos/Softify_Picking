<?php
declare(strict_types=1);

namespace App\Soft1;

use App\Core\App;
use App\Core\Settings;

/**
 * Πραγματική σύνδεση SoftOne Web Services (/s1services, JSON).
 * Ροή: login → authenticate → clientID (κρατιέται και ανανεώνεται αυτόματα όταν λήξει).
 * Οι απαντήσεις του SoftOne είναι συχνά σε Windows-1253: μετατρέπονται σε UTF-8.
 */
final class HttpClient implements Client
{
    /** @param callable(string):mixed $cfg */
    public function __construct(private $cfg)
    {
    }

    public function mode(): string
    {
        return 'live';
    }

    private function c(string $k): mixed
    {
        return ($this->cfg)($k);
    }

    /** Τρόπος επικοινωνίας: custom (Login + custom υπηρεσίες) ή standard (SqlData / setData). */
    public function api(): string
    {
        return $this->c('api') === 'standard' ? 'standard' : 'custom';
    }

    /** Διαδρομή custom υπηρεσίας (π.χ. «JS/MysPicking/pendingOrders»). */
    public function endpoint(string $key): string
    {
        $e = (array) $this->c('endpoints');
        if ($key === 'print' && empty($e['print'])) {
            $e['print'] = ((array) $this->c('print'))['endpoint'] ?? '';   // παλιά ρύθμιση
        }
        return trim((string) ($e[$key] ?? ''), " /");
    }

    public function pendingOrders(): array
    {
        if ($this->api() === 'custom') {
            $r = $this->custom('orders', \App\Services\ApiPayload::build('orders'));
            $rows = $r['rows'] ?? $r['data'] ?? $r['orders'] ?? [];
            $rows = is_array($rows) ? array_values($rows) : [];
            // Μορφή [{FINDOC, HEADER, DETAILS}] → γραμμές
            return OrderFormat::isNested($rows) ? OrderFormat::flatten($rows) : $rows;
        }
        $r = $this->call(\App\Services\ApiPayload::build('orders'));
        return $r['rows'] ?? [];
    }

    public function purchaseOrders(?int $findoc = null): array
    {
        $req = \App\Services\ApiPayload::build('purchases', ['findoc' => (int) $findoc]);
        if ($this->api() === 'custom') {
            $r = $this->custom('purchases', $req);
            $rows = $r['rows'] ?? $r['data'] ?? $r['orders'] ?? [];
            return is_array($rows) ? array_values($rows) : [];
        }
        if (trim((string) $this->c('purchase_sql')) === '') {
            throw new Soft1Exception('Δεν έχει οριστεί το Custom SQL των παραγγελιών σε προμηθευτή (Ρυθμίσεις → Σύνδεση SoftOne).');
        }
        return self::table($this->call($req));
    }

    /** Για το τυπικό setData: χωρίς την ενότητα SOFTIFY και, στις γραμμές, μόνο τα πεδία του SoftOne (άγνωστα πεδία το SoftOne τα απορρίπτει). */
    public static function standardData(array $data): array
    {
        return \App\Services\PayloadMap::shape($data, true);
    }

    public function setData(string $object, array $data, ?string $key = null): array
    {
        // Διόρθωση αποθέματος (μπλοκ SOFTIFY.COUNT) ή μετασχηματισμός· το αίτημα συντίθεται από τους κανόνες της κλήσης
        $call = isset($data['SOFTIFY']['COUNT']) ? 'stockfix' : (isset($data['SOFTIFY']['TRANSFER']) ? 'transfer' : (isset($data['SOFTIFY']['RECEIPT']) ? 'receive' : (isset($data['SOFTIFY']['EDIT']) ? 'orderedit' : (isset($data['SOFTIFY']['RETURN']) ? 'returns' : 'convert'))));
        $req = \App\Services\ApiPayload::build($call, ['object' => $object, 'data' => $data, 'custom' => $this->api() === 'custom']);
        if ($this->api() === 'custom') {
            // Η custom υπηρεσία μετασχηματισμού παίρνει την παραγγελία-πηγή και τις γραμμές/ποσότητες
            unset($req['service']);
            $r = $this->custom(in_array($call, ['transfer', 'receive', 'orderedit', 'returns'], true) ? $call : 'convert', $req, true);
            return ['id' => (string) ($r['id'] ?? $r['FINDOC'] ?? ''), 'fincode' => (string) ($r['fincode'] ?? $r['FINCODE'] ?? $r['data']['FINCODE'] ?? '')];
        }
        $req['service'] = 'setData';
        if ($key !== null) {
            $req['KEY'] = $key;
        }
        $r = $this->call($req, write: true);
        return ['id' => (string) ($r['id'] ?? ''), 'fincode' => (string) ($r['data']['FINCODE'] ?? '')];
    }

    /**
     * PDF παραστατικού. Τα Web Services του SoftOne δεν έχουν τεκμηριωμένη υπηρεσία εκτύπωσης, οπότε καλείται
     * custom υπηρεσία (script Web Service στο SoftOne, π.χ. «JS/MysPicking/printDoc») που τυπώνει τη φόρμα σε PDF
     * (PRINTDOCURL / PRINTFORM) και επιστρέφει { success, url } ή { success, pdf: base64 }.
     */
    public function printDoc(string $object, string $key): string
    {
        $p = (array) $this->c('print');
        $r = $this->custom('print', \App\Services\ApiPayload::build('print', ['object' => $object, 'key' => $key]));
        foreach (['pdf', 'data', 'file', 'base64'] as $k) {
            if (is_string($r[$k] ?? null) && str_starts_with(ltrim($r[$k]), 'JVBER')) {
                return (string) base64_decode($r[$k]);
            }
        }
        $link = (string) ($r['url'] ?? $r['URL'] ?? $r['filename'] ?? $r['result'] ?? '');
        if ($link === '') {
            throw new Soft1Exception('SoftOne: η υπηρεσία εκτύπωσης δεν επέστρεψε PDF ή διεύθυνση αρχείου.');
        }
        if (!preg_match('#^https?://#i', $link)) {
            $base = parse_url((string) $this->c('url'));
            $link = ($base['scheme'] ?? 'https') . '://' . ($base['host'] ?? '') . (isset($base['port']) ? ':' . $base['port'] : '') . '/' . ltrim($link, '/');
        }
        $ch = curl_init($link);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_ENCODING => '', CURLOPT_TIMEOUT => max(5, (int) $this->c('timeout'))]);
        if (defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        $pdf = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($pdf) || !str_starts_with($pdf, '%PDF')) {
            throw new Soft1Exception("SoftOne: το αρχείο εκτύπωσης δεν κατέβηκε (HTTP $code).");
        }
        return $pdf;
    }

    public function hasImages(): bool
    {
        return $this->api() === 'custom' && $this->endpoint('image') !== '';
    }

    public function itemImage(int $mtrl): ?string
    {
        if (!$this->hasImages()) {
            return null;
        }
        $r = $this->custom('image', \App\Services\ApiPayload::build('image', ['mtrl' => $mtrl]));
        return self::decodeImage($r);
    }

    /**
     * Εικόνα από απάντηση SoftOne: base64 (ή data: URI ή hex 0x…) σε πεδίο image/data/base64/SODATA/…,
     * στο πρώτο επίπεδο ή στην πρώτη γραμμή (rows/data). @return string|null bytes
     */
    public static function decodeImage(array $r): ?string
    {
        $cands = [$r];
        foreach (['rows', 'data', 'result'] as $k) {
            if (isset($r[$k]) && is_array($r[$k])) {
                $cands[] = $r[$k];
                if (isset($r[$k][0]) && is_array($r[$k][0])) {
                    $cands[] = $r[$k][0];
                }
            }
        }
        foreach ($cands as $c) {
            foreach ($c as $k => $v) {
                if (!is_string($v) || strlen($v) < 40 || !preg_match('/^(image|img|data|base64|file|sodata|picture|photo|imagedata|content)$/i', (string) $k)) {
                    continue;
                }
                $v = trim($v);
                if (preg_match('#^data:[^;,]*;base64,#i', $v, $m)) {
                    $v = substr($v, strlen($m[0]));
                }
                if (preg_match('/^0x[0-9a-f]+$/i', $v)) {
                    $bin = hex2bin(substr($v, 2));
                } else {
                    $bin = base64_decode(preg_replace('/\s+/', '', $v), true);
                }
                if (is_string($bin) && $bin !== '') {
                    return $bin;
                }
            }
        }
        return null;
    }

    /** Ενημερωτικοί χώροι (Qty2000…) από την τελευταία κλήση της υπηρεσίας αποθέματος: sku => [χώρος => ποσότητα]. */
    public static array $stores = [];

    public function stock(): ?array
    {
        if ($this->api() !== 'custom' || $this->endpoint('stock') === '') {
            return null;
        }
        $r = $this->custom('stock', \App\Services\ApiPayload::build('stock'));
        $out = [];
        self::$stores = [];
        foreach ((array) ($r['rows'] ?? $r['data'] ?? []) as $row) {
            if (isset($row['MTRL'])) {
                if ($others = \App\Services\Stores::parse($row)[1]) {
                    self::$stores[OrderFormat::sku((int) $row['MTRL'], (int) ($row['MtrDim1'] ?? $row['DIM1'] ?? 0), (int) ($row['MtrDim2'] ?? $row['DIM2'] ?? 0), (int) ($row['MtrDim3'] ?? $row['DIM3'] ?? 0))] = $others;
                }
                $sku = OrderFormat::sku((int) $row['MTRL'], (int) ($row['MtrDim1'] ?? $row['DIM1'] ?? 0), (int) ($row['MtrDim2'] ?? $row['DIM2'] ?? 0), (int) ($row['MtrDim3'] ?? $row['DIM3'] ?? 0));
                $out[$sku] = (float) ($row['STOCK'] ?? \App\Services\Stores::parse($row)[0] ?? $row['QTY'] ?? 0);
            }
        }
        return $out;
    }

    public function series(string $object, ?int $sosource): array
    {
        if ($this->api() === 'custom' && $this->endpoint('series') !== '') {
            $r = $this->custom('series', \App\Services\ApiPayload::build('series', ['object' => $object, 'sosource' => $sosource, 'custom' => true]));
            return array_values((array) ($r['rows'] ?? $r['data'] ?? []));
        }
        // Τυπική υπηρεσία: λίστα επιλογής του πίνακα SERIES, φιλτραρισμένη στο είδος παραστατικού
        $r = $this->call(\App\Services\ApiPayload::build('series', ['object' => $object, 'sosource' => $sosource]));
        return self::table($r);
    }

    /** Απάντηση {model:[[{name}…]], data:[[…]]} ή {rows:[…]} → γραμμές με ονόματα πεδίων. */
    public static function table(array $r): array
    {
        $data = $r['data'] ?? $r['rows'] ?? [];
        // model: [{name,type}…] ή [[{name,type}…]] (ανάλογα με την έκδοση του SoftOne)
        $model = $r['model'] ?? $r['fields'] ?? null;
        if (is_array($model) && isset($model[0]) && is_array($model[0]) && array_is_list($model[0])) {
            $model = $model[0];
        }
        if (!is_array($data)) {
            return [];
        }
        if (!is_array($model)) {
            return array_values(array_filter($data, 'is_array'));
        }
        $names = [];
        foreach ($model as $i => $m) {
            $n = is_array($m) ? (string) ($m['name'] ?? $m['NAME'] ?? '') : (string) $m;
            $names[$i] = strtoupper((string) preg_replace('/^.*\./', '', $n));   // «SERIES.NAME» → NAME
        }
        $out = [];
        foreach ($data as $row) {
            if (is_array($row) && array_is_list($row)) {
                $o = [];
                foreach ($row as $i => $v) {
                    $o[$names[$i] ?? (string) $i] = $v;
                }
                $out[] = $o;
            } elseif (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }

    public function test(): array
    {
        try {
            $l = $this->login();
            $id = $this->clientId(true);
            return ['ok' => true, 'message' => 'Σύνδεση OK', 'companies' => $l['objs'] ?? [], 'clientID' => $id,
                'clientType' => $this->c('auth') === 'authenticate' ? 'Login + Authenticate' : 'Login',
                'ordersUrl' => $this->endpoint('orders') !== '' ? rtrim((string) $this->c('url'), '/') . '/' . $this->endpoint('orders') : '',
                'ordersBody' => ['COMPANY' => (string) $this->c('company'), 'BRANCH' => (string) $this->c('branch'), 'clientID' => $id, 'appId' => (string) $this->c('appId')]];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------

    private function login(): array
    {
        return $this->post([
            'service' => 'login', 'username' => (string) $this->c('username'), 'password' => (string) $this->c('password'),
            'appId' => (string) $this->c('appId'),
        ], 'login');
    }

    private const ENDPOINT_NAMES = ['orders' => 'λήψης παραγγελιών', 'convert' => 'μετασχηματισμού', 'print' => 'εκτύπωσης παραστατικού', 'stock' => 'αποθέματος', 'image' => 'εικόνων ειδών', 'purchases' => 'παραγγελιών σε προμηθευτή', 'receive' => 'παραλαβής εμπορευμάτων', 'transfer' => 'ενδοδιακίνησης', 'orderedit' => 'αλλαγής παραγγελίας', 'returns' => 'επιστροφών'];

    /**
     * Κλήση custom υπηρεσίας: POST {URL}/{διαδρομή} με clientID + appId και τις παραμέτρους.
     * Σε λήξη session: νέο Login και μία επανάληψη — ποτέ για εγγραφές με αβέβαιη έκβαση.
     */
    private function custom(string $key, array $params, bool $write = false): array
    {
        $endpoint = $this->endpoint($key);
        if ($endpoint === '') {
            throw new Soft1Exception('Δεν έχει οριστεί η custom υπηρεσία ' . (self::ENDPOINT_NAMES[$key] ?? $key) . ' (Ρυθμίσεις → Σύνδεση SoftOne).');
        }
        $url = rtrim((string) $this->c('url'), '/') . '/' . $endpoint;
        $service = 'custom:' . $key;
        // Σύνδεση custom υπηρεσιών: client = με clientID (Login/Authenticate) · none = ανοιχτή υπηρεσία χωρίς clientID ·
        // auto = με clientID και, αν το SoftOne το απορρίψει, χωρίς (και το θυμάται ανά υπηρεσία)
        $mode = (string) ($this->c('custom_session') ?: 'auto');
        $memo = 'soft1_open_' . sha1($url);
        // Σε ανοιχτή κλήση δεν στέλνονται COMPANY / BRANCH κ.λπ.: το SoftOne τα θεωρεί στοιχεία σύνδεσης και επιχειρεί authenticate
        $open = array_diff_key($params, array_flip(['COMPANY', 'BRANCH', 'MODULE', 'REFID', 'clientID', 'appId', 'username', 'password']));
        if ($mode === 'none' || ($mode === 'auto' && Settings::meta($memo) === '1')) {
            return $this->post($open, $service, $url);
        }
        $req = $params + ['clientID' => $this->clientId(), 'appId' => (string) $this->c('appId')];
        try {
            return $this->post($req, $service, $url);
        } catch (Soft1Exception $e) {
            $msg = $e->getMessage();
            if ($e->uncertain) {
                throw $e;
            }
            // «Λανθασμένα στοιχεία εισόδου» με έγκυρη σύνοδο: η υπηρεσία είναι ανοιχτή (χωρίς login) ή δεν βρέθηκε
            if ($mode === 'auto' && str_contains($msg, 'Λανθασμένα στοιχεία εισόδου')) {
                try {
                    $r = $this->post($open, $service, $url);
                    Settings::setMeta($memo, '1');
                    return $r;
                } catch (Soft1Exception) {
                    throw new Soft1Exception('SoftOne: η υπηρεσία «' . $endpoint . '» δεν βρέθηκε ή δεν επιτρέπεται (το Login / Authenticate πέτυχαν). Ελέγξτε το όνομα script και συνάρτησης και ότι το script είναι ενεργό για Web Services στο appId ' . $this->c('appId') . '.');
                }
            }
            if (!preg_match('/session|clientid|login|expired|authenticate/i', $msg)) {
                throw $e;
            }
            $req['clientID'] = $this->clientId(true);
            return $this->post($req, $service, $url);
        }
    }
    private function clientId(bool $fresh = false): string
    {
        $cached = Settings::meta('soft1_client');
        if (!$fresh && $cached) {
            return $cached;
        }
        $l = $this->login();
        // Μόνο Login: το clientID του login χρησιμοποιείται απευθείας από τις custom υπηρεσίες
        if ($this->c('auth') !== 'authenticate') {
            $id = (string) ($l['clientID'] ?? '');
            if ($id === '') {
                throw new Soft1Exception('SoftOne: το Login δεν επέστρεψε clientID.');
            }
            Settings::setMeta('soft1_client', $id);
            return $id;
        }
        $a = $this->post([
            'service' => 'authenticate', 'clientID' => $l['clientID'] ?? '',
            'COMPANY' => (string) $this->c('company'), 'BRANCH' => (string) $this->c('branch'),
            'MODULE' => (string) $this->c('module'), 'REFID' => (string) $this->c('refid'),
        ], 'authenticate');
        $id = (string) ($a['clientID'] ?? '');
        Settings::setMeta('soft1_client', $id);
        return $id;
    }

    /** Κλήση με clientID· σε λήξη session γίνεται μία νέα σύνδεση και επανάληψη (μόνο για αναγνώσεις). */
    private function call(array $req, bool $write = false): array
    {
        $req['clientID'] = $this->clientId();
        $req['appId'] = (string) $this->c('appId');
        try {
            return $this->post($req, $req['service']);
        } catch (Soft1Exception $e) {
            if (!$e->uncertain && preg_match('/session|clientid|login|expired|authenticate/i', $e->getMessage())) {
                $req['clientID'] = $this->clientId(true);
                return $this->post($req, $req['service']);
            }
            throw $e;
        }
    }

    private function post(array $body, string $service, ?string $url = null): array
    {
        $url ??= rtrim((string) $this->c('url'), '/');
        if ($url === '' || str_contains($url, 'XXXX')) {
            throw new Soft1Exception('Δεν έχει οριστεί το URL του SoftOne.');
        }
        $t0 = microtime(true);
        // Ίδια σύνδεση για όλες τις κλήσεις της αίτησης (π.χ. Login → μετασχηματισμός), χωρίς αναμονή 100-continue
        $ch = \App\Core\Curl::handle($url);
        \App\Core\Curl::apply($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => max(5, (int) $this->c('timeout')),
            CURLOPT_ENCODING => '',   // αποσυμπίεση gzip / deflate (το SoftOne στέλνει συχνά συμπιεσμένες απαντήσεις)
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_UNICODE),   // κενό σώμα = {} (όχι [])
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        \App\Core\Curl::record($ch, $t0);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms = (int) round((microtime(true) - $t0) * 1000);

        if ($raw === false) {
            // Timeout μετά την αποστολή: δεν ξέρουμε αν δημιουργήθηκε το παραστατικό
            $uncertain = $errno === CURLE_OPERATION_TIMEDOUT && in_array($service, ['setData', 'custom:convert'], true);
            $this->log($service, false, $ms, $body, null, "cURL: $err");
            throw new Soft1Exception("SoftOne: $err", $uncertain);
        }
        if (str_starts_with($raw, "\x1f\x8b") && ($z = @gzdecode($raw)) !== false) {
            $raw = $z;   // gzip χωρίς Content-Encoding
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = self::fromGreek($raw);
        }
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            $this->log($service, false, $ms, $body, mb_substr($raw, 0, 2000), "HTTP $code");
            throw new Soft1Exception("SoftOne: μη έγκυρη απάντηση (HTTP $code)");
        }
        // Custom υπηρεσία που επιστρέφει σκέτη λίστα (π.χ. εκκρεμείς παραγγελίες) = επιτυχία
        if (array_is_list($j)) {
            $this->log($service, true, $ms, $body, ['rows' => $j]);
            return ['success' => true, 'rows' => $j];
        }
        if (empty($j['success'])) {
            $msg = (string) ($j['error'] ?? $j['message'] ?? 'Άγνωστο σφάλμα');
            $this->log($service, false, $ms, $body, $j, $msg);
            throw new Soft1Exception('SoftOne: ' . $msg);
        }
        $this->log($service, true, $ms, $body, $j);
        return $j;
    }

    /** Windows-1253 → UTF-8. Το mbstring δεν έχει CP1253: iconv, αλλιώς ISO-8859-7 (ίδια ελληνικά γράμματα, διαφέρουν μόνο λίγα σύμβολα). */
    public static function fromGreek(string $raw): string
    {
        if (function_exists('iconv')) {
            $u = @iconv('CP1253', 'UTF-8//IGNORE', $raw);
            if ($u !== false) {
                return $u;
            }
        }
        return mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-7');
    }

    /** Καταγραφή χωρίς κωδικό και clientID. */
    private function log(string $service, bool $ok, int $ms, array $req, mixed $res, ?string $err = null): void
    {
        unset($req['password'], $req['clientID']);
        if (is_array($res)) {
            unset($res['clientID']);
            // Μεγάλα κείμενα (π.χ. εικόνες base64) δεν μπαίνουν ολόκληρα στο log
            array_walk_recursive($res, static function (&$v) {
                if (is_string($v) && strlen($v) > 2000) {
                    $v = '[' . strlen($v) . ' χαρακτήρες· παραλείφθηκαν]';
                }
            });
            if (isset($res['rows']) && count($res['rows']) > 20) {
                $res['rows'] = array_slice($res['rows'], 0, 20);
                $res['_truncated'] = true;
            }
        }
        App::db()->insert('soft1_log', [
            'at' => now(), 'service' => $service, 'ok' => $ok ? 1 : 0, 'ms' => $ms,
            'request' => json_encode($req, JSON_UNESCAPED_UNICODE), 'response' => is_string($res) ? $res : json_encode($res, JSON_UNESCAPED_UNICODE), 'error' => $err,
        ]);
    }
}
