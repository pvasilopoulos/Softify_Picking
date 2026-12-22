<?php
declare(strict_types=1);

namespace Modules\Returns;

/**
 * Επιστροφή χρημάτων μέσω API παρόχου πληρωμών.
 *
 *  PayPal  POST /v1/oauth2/token (client credentials) → POST /v2/payments/captures/{capture}/refund (PayPal-Request-Id = κλειδί μοναδικότητας)
 *  Viva    DELETE /api/transactions/{transaction}?amount={λεπτά} (Basic: Merchant ID / API Key)
 *  Stripe  POST /v1/refunds payment_intent|charge, amount σε λεπτά (Idempotency-Key)
 * Sandbox / demo περιβάλλοντα για δοκιμές. Σε timeout → ProviderException(uncertain): η επιστροφή μένει «προς έλεγχο».
 *
 * Εισπράξεις με σύνδεσμο πληρωμής:
 *  Viva    POST /connect/token (Smart Checkout client) → POST /checkout/v2/orders (ποσό σε λεπτά) → /web2?ref={orderCode}[&paymentMethod=29 για IRIS]
 *          κατάσταση: GET /api/transactions?ordercode= (Basic) · webhook 1796 «Transaction Payment Created»
 *  PayPal  POST /v2/checkout/orders (intent CAPTURE) → σύνδεσμος approve → επιστροφή στην εφαρμογή → POST /v2/checkout/orders/{id}/capture
 */
final class Providers
{
    /** @var null|callable Στα tests: fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string} */
    public static $fake = null;

    public static function base(string $provider, string $mode): string
    {
        $live = $mode === 'live';
        return match ($provider) {
            'paypal' => $live ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com',
            'viva' => $live ? 'https://www.vivapayments.com' : 'https://demo.vivapayments.com',
            'stripe' => 'https://api.stripe.com',
            default => throw new ProviderException('Άγνωστος πάροχος.'),
        };
    }

    /**
     * @return array{id:string, status:string} status: done · pending
     * @throws ProviderException
     */
    public static function refund(string $provider, array $p, string $txn, float $amount, string $key, string $note): array
    {
        $txn = trim($txn);
        if ($txn === '' || !preg_match('/^[A-Za-z0-9_\-]{4,80}$/', $txn)) {
            throw new ProviderException('Μη έγκυρο ID συναλλαγής.');
        }
        $cents = (int) round($amount * 100);
        $base = self::base($provider, $p['mode']);
        switch ($provider) {
            case 'paypal':
                $token = self::paypalToken($p);
                $body = json_encode(['amount' => ['value' => number_format($amount, 2, '.', ''), 'currency_code' => $p['currency'] ?? 'EUR'], 'note_to_payer' => mb_substr($note, 0, 255)]);
                [$st, $resp] = self::http('POST', $base . '/v2/payments/captures/' . rawurlencode($txn) . '/refund',
                    ['Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . $key, 'Prefer: return=representation'], $body);
                $j = json_decode($resp, true) ?: [];
                if ($st >= 200 && $st < 300 && !empty($j['id'])) {
                    return ['id' => (string) $j['id'], 'status' => strtoupper((string) ($j['status'] ?? '')) === 'COMPLETED' ? 'done' : 'pending'];
                }
                throw new ProviderException('PayPal: ' . self::paypalError($j, $st));
            case 'viva':
                $auth = base64_encode($p['merchant_id'] . ':' . Refunds::secret($p['api_key']));
                [$st, $resp] = self::http('DELETE', $base . '/api/transactions/' . rawurlencode($txn) . '?amount=' . $cents, ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
                $j = json_decode($resp, true) ?: [];
                if ($st >= 200 && $st < 300 && !empty($j['Success']) && !empty($j['TransactionId'])) {
                    return ['id' => (string) $j['TransactionId'], 'status' => 'done'];
                }
                throw new ProviderException('Viva: ' . (trim((string) ($j['ErrorText'] ?? '')) ?: self::httpError($st)) . (isset($j['ErrorCode']) && $j['ErrorCode'] ? ' (κωδ. ' . $j['ErrorCode'] . ')' : ''));
            case 'stripe':
                $field = str_starts_with($txn, 'ch_') ? 'charge' : 'payment_intent';
                $body = http_build_query([$field => $txn, 'amount' => $cents, 'metadata' => ['softify' => mb_substr($note, 0, 200)]]);
                [$st, $resp] = self::http('POST', $base . '/v1/refunds', ['Authorization: Bearer ' . Refunds::secret($p['secret']), 'Content-Type: application/x-www-form-urlencoded', 'Idempotency-Key: ' . $key], $body);
                $j = json_decode($resp, true) ?: [];
                if ($st >= 200 && $st < 300 && !empty($j['id'])) {
                    $s = (string) ($j['status'] ?? '');
                    if (in_array($s, ['failed', 'canceled'], true)) {
                        throw new ProviderException('Stripe: η επιστροφή ' . $s . '.');
                    }
                    return ['id' => (string) $j['id'], 'status' => $s === 'succeeded' ? 'done' : 'pending'];
                }
                throw new ProviderException('Stripe: ' . (trim((string) ($j['error']['message'] ?? '')) ?: self::httpError($st)));
        }
        throw new ProviderException('Άγνωστος πάροχος.');
    }

    /** Έλεγχος σύνδεσης (χωρίς κίνηση χρημάτων). @return array{ok:bool, message:string} */
    public static function test(string $provider, array $p): array
    {
        try {
            if ($provider === 'wrapp') {
                $d = Wrapp::devices($p);
                return ['ok' => true, 'message' => 'Wrapp: σύνδεση επιτυχής (' . ($p['mode'] === 'live' ? 'live' : 'staging') . ') · ' . count($d) . ' τερματικά.'
                    . ($p['book_sale'] === '' || $p['book_credit'] === '' ? ' Συμπληρώστε τα βιβλία 11.1 / 11.4.' : '')];
            }
            $base = self::base($provider, $p['mode']);
            switch ($provider) {
                case 'paypal':
                    self::paypalToken($p);
                    return ['ok' => true, 'message' => 'PayPal: σύνδεση επιτυχής (' . ($p['mode'] === 'live' ? 'live' : 'sandbox') . ').'];
                case 'viva':
                    $auth = base64_encode($p['merchant_id'] . ':' . Refunds::secret($p['api_key']));
                    [$st] = self::http('GET', $base . '/api/sources', ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
                    return $st === 401 || $st === 403 ? ['ok' => false, 'message' => 'Viva: λάθος Merchant ID ή API Key.']
                        : ['ok' => $st < 500, 'message' => $st < 500 ? 'Viva: σύνδεση επιτυχής (' . ($p['mode'] === 'live' ? 'live' : 'demo') . ').' : 'Viva: ' . self::httpError($st)];
                case 'stripe':
                    [$st, $resp] = self::http('GET', $base . '/v1/balance', ['Authorization: Bearer ' . Refunds::secret($p['secret'])], null);
                    $j = json_decode($resp, true) ?: [];
                    if ($st === 200) {
                        $live = !empty($j['livemode']);
                        return ['ok' => true, 'message' => 'Stripe: σύνδεση επιτυχής (' . ($live ? 'live' : 'test') . ' κλειδί).' . ($live !== ($p['mode'] === 'live') ? ' Προσοχή: το κλειδί δεν ταιριάζει με το περιβάλλον που επιλέξατε.' : '')];
                    }
                    return ['ok' => false, 'message' => 'Stripe: ' . (trim((string) ($j['error']['message'] ?? '')) ?: self::httpError($st))];
            }
        } catch (ProviderException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        return ['ok' => false, 'message' => 'Άγνωστος πάροχος.'];
    }

    // ------------------------------------------------------------------ εισπράξεις με σύνδεσμο

    /**
     * Viva Smart Checkout: παραγγελία πληρωμής και σύνδεσμος (κάρτα ή IRIS).
     * @return array{id:string, url:string}
     * @throws ProviderException
     */
    public static function vivaOrder(array $p, float $amount, string $title, string $ref, array $c = [], bool $iris = false, int $minutes = 0): array
    {
        if ($p['client_id'] === '' || $p['client_secret'] === '') {
            throw new ProviderException('Viva: συμπληρώστε τα στοιχεία Smart Checkout (Client ID / Client Secret) στις ρυθμίσεις.');
        }
        $live = $p['mode'] === 'live';
        [$st, $resp] = self::http('POST', ($live ? 'https://accounts.vivapayments.com' : 'https://demo-accounts.vivapayments.com') . '/connect/token',
            ['Authorization: Basic ' . base64_encode($p['client_id'] . ':' . Refunds::secret($p['client_secret'])), 'Content-Type: application/x-www-form-urlencoded'], 'grant_type=client_credentials');
        $tok = (string) ((json_decode($resp, true) ?: [])['access_token'] ?? '');
        if ($st !== 200 || $tok === '') {
            throw new ProviderException('Viva: ' . ($st === 400 || $st === 401 ? 'λάθος Client ID ή Client Secret (Smart Checkout)' : self::httpError($st)) . '.');
        }
        $body = ['amount' => (int) round($amount * 100), 'customerTrns' => mb_substr($title, 0, 255), 'merchantTrns' => mb_substr($ref, 0, 50),
            'customer' => array_filter(['email' => $c['email'] ?? null, 'fullName' => $c['name'] ?? null, 'phone' => $c['phone'] ?? null, 'countryCode' => 'GR', 'requestLang' => 'el-GR']),
            'paymentTimeout' => max(300, min(65535 * 60, ($minutes ?: 4320) * 60)), 'tags' => ['softify']]
            + ($p['source_code'] !== '' ? ['sourceCode' => $p['source_code']] : []);
        [$st, $resp] = self::http('POST', ($live ? 'https://api.vivapayments.com' : 'https://demo-api.vivapayments.com') . '/checkout/v2/orders',
            ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
        $j = json_decode($resp, true) ?: [];
        $code = (string) ($j['orderCode'] ?? $j['OrderCode'] ?? '');
        if ($st >= 200 && $st < 300 && $code !== '') {
            return ['id' => $code, 'url' => self::base('viva', $p['mode']) . '/web2?ref=' . $code . ($iris ? '&paymentMethod=29' : '')];
        }
        throw new ProviderException('Viva: ' . (trim((string) ($j['message'] ?? $j['ErrorText'] ?? '')) ?: self::httpError($st)));
    }

    /**
     * Viva: πληρωμή της παραγγελίας (αν έγινε). @return array{status:string, txn?:string, amount?:float, method?:string}
     * status: done · waiting · failed
     */
    public static function vivaPaid(array $p, string $orderCode): array
    {
        $auth = base64_encode($p['merchant_id'] . ':' . Refunds::secret($p['api_key']));
        [$st, $resp] = self::http('GET', self::base('viva', $p['mode']) . '/api/transactions?ordercode=' . rawurlencode($orderCode), ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
        $j = json_decode($resp, true) ?: [];
        if ($st === 404) {
            return ['status' => 'waiting'];
        }
        if ($st < 200 || $st >= 300) {
            throw new ProviderException('Viva: ' . (trim((string) ($j['ErrorText'] ?? '')) ?: self::httpError($st)));
        }
        $failed = false;
        foreach ((array) ($j['Transactions'] ?? []) as $t) {
            $s = (string) ($t['StatusId'] ?? '');
            if ($s === 'F' || $s === 'R') {
                return ['status' => 'done', 'txn' => (string) ($t['TransactionId'] ?? ''), 'amount' => (float) ($t['Amount'] ?? 0),
                    'method' => in_array((int) ($t['TransactionTypeId'] ?? 0), [60, 61], true) ? 'IRIS' : trim((string) ($t['CreditCard']['CardType']['Name'] ?? ''))];
            }
            $failed = $failed || $s === 'E';
        }
        return ['status' => $failed ? 'failed' : 'waiting'];
    }

    /** Κλειδί επαλήθευσης webhook της Viva (GET /api/messages/config/token). */
    public static function vivaHookKey(array $p): string
    {
        $auth = base64_encode($p['merchant_id'] . ':' . Refunds::secret($p['api_key']));
        [$st, $resp] = self::http('GET', self::base('viva', $p['mode']) . '/api/messages/config/token', ['Authorization: Basic ' . $auth, 'Accept: application/json'], null);
        $k = (string) ((json_decode($resp, true) ?: [])['Key'] ?? '');
        if ($st !== 200 || $k === '') {
            throw new ProviderException('Viva: ' . self::httpError($st));
        }
        return $k;
    }

    /**
     * PayPal: παραγγελία με σύνδεσμο έγκρισης. Μετά την έγκριση ο πελάτης γυρίζει στο $return και η πληρωμή ολοκληρώνεται (capture).
     * @return array{id:string, url:string}
     */
    public static function paypalOrder(array $p, float $amount, string $title, string $ref, string $return, string $cancel, string $key): array
    {
        $token = self::paypalToken($p);
        $body = ['intent' => 'CAPTURE',
            'purchase_units' => [['reference_id' => mb_substr($ref, 0, 120), 'custom_id' => mb_substr($ref, 0, 120), 'description' => mb_substr($title, 0, 127),
                'amount' => ['currency_code' => $p['currency'] ?? 'EUR', 'value' => number_format($amount, 2, '.', '')]]],
            'payment_source' => ['paypal' => ['experience_context' => ['return_url' => $return, 'cancel_url' => $cancel, 'user_action' => 'PAY_NOW', 'shipping_preference' => 'NO_SHIPPING', 'locale' => 'el-GR']]]];
        [$st, $resp] = self::http('POST', self::base('paypal', $p['mode']) . '/v2/checkout/orders',
            ['Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . $key, 'Prefer: return=representation'], json_encode($body, JSON_UNESCAPED_UNICODE));
        $j = json_decode($resp, true) ?: [];
        foreach ((array) ($j['links'] ?? []) as $l) {
            if (in_array($l['rel'] ?? '', ['payer-action', 'approve'], true) && !empty($j['id'])) {
                return ['id' => (string) $j['id'], 'url' => (string) $l['href']];
            }
        }
        throw new ProviderException('PayPal: ' . self::paypalError($j, $st));
    }

    /**
     * PayPal: κατάσταση παραγγελίας· αν ο πελάτης την ενέκρινε, ολοκληρώνεται εδώ (capture).
     * @return array{status:string, txn?:string} status: done · waiting · failed
     */
    public static function paypalPaid(array $p, string $orderId, string $key): array
    {
        $token = self::paypalToken($p);
        $base = self::base('paypal', $p['mode']) . '/v2/checkout/orders/' . rawurlencode($orderId);
        [$st, $resp] = self::http('GET', $base, ['Authorization: Bearer ' . $token, 'Accept: application/json'], null);
        $j = json_decode($resp, true) ?: [];
        if ($st < 200 || $st >= 300) {
            throw new ProviderException('PayPal: ' . self::paypalError($j, $st));
        }
        $status = strtoupper((string) ($j['status'] ?? ''));
        if ($status === 'APPROVED') {
            [$st, $resp] = self::http('POST', $base . '/capture', ['Content-Type: application/json', 'Authorization: Bearer ' . $token, 'PayPal-Request-Id: ' . $key . '-capture', 'Prefer: return=representation'], '{}');
            $j = json_decode($resp, true) ?: [];
            if ($st < 200 || $st >= 300) {
                throw new ProviderException('PayPal: ' . self::paypalError($j, $st), $st >= 500);
            }
            $status = strtoupper((string) ($j['status'] ?? ''));
        }
        $cap = $j['purchase_units'][0]['payments']['captures'][0] ?? null;
        if ($status === 'COMPLETED' && $cap) {
            $cs = strtoupper((string) ($cap['status'] ?? ''));
            return ['status' => in_array($cs, ['COMPLETED', 'PENDING'], true) ? 'done' : 'failed', 'txn' => (string) ($cap['id'] ?? '')];
        }
        return ['status' => $status === 'VOIDED' ? 'failed' : 'waiting'];
    }

    private static function paypalToken(array $p): string
    {
        [$st, $resp] = self::http('POST', self::base('paypal', $p['mode']) . '/v1/oauth2/token',
            ['Authorization: Basic ' . base64_encode($p['client_id'] . ':' . Refunds::secret($p['secret'])), 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], 'grant_type=client_credentials');
        $j = json_decode($resp, true) ?: [];
        if ($st === 200 && !empty($j['access_token'])) {
            return (string) $j['access_token'];
        }
        throw new ProviderException('PayPal: ' . ($st === 401 ? 'λάθος Client ID ή Secret' : (trim((string) ($j['error_description'] ?? '')) ?: self::httpError($st))) . '.');
    }

    private static function paypalError(array $j, int $st): string
    {
        $d = $j['details'][0] ?? [];
        $issue = (string) ($d['issue'] ?? '');
        return match ($issue) {
            'CAPTURE_FULLY_REFUNDED' => 'η πληρωμή έχει ήδη επιστραφεί ολόκληρη',
            'REFUND_AMOUNT_EXCEEDED' => 'το ποσό ξεπερνά όσα μένουν στην πληρωμή',
            'REFUND_TIME_LIMIT_EXCEEDED' => 'έληξε το χρονικό περιθώριο επιστροφής του PayPal',
            'INVALID_RESOURCE_ID' => 'δεν βρέθηκε η συναλλαγή (capture ID)',
            default => trim((string) ($d['description'] ?? $j['message'] ?? '')) ?: self::httpError($st),
        };
    }

    private static function httpError(int $st): string
    {
        return match (true) {
            $st === 401, $st === 403 => 'μη έγκυρα στοιχεία σύνδεσης (HTTP ' . $st . ')',
            $st === 404 => 'δεν βρέθηκε η συναλλαγή (HTTP 404)',
            $st >= 500 => 'σφάλμα του παρόχου (HTTP ' . $st . ')',
            default => 'απορρίφθηκε (HTTP ' . $st . ')',
        };
    }

    /** @return array{0:int, 1:string} */
    public static function http(string $method, string $url, array $headers, ?string $body): array
    {
        if (self::$fake) {
            return (self::$fake)($method, $url, $headers, $body) + [200, ''];
        }
        $ch = \App\Core\Curl::handle($url);
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 40, CURLOPT_FOLLOWLOCATION => false];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        } elseif ($method === 'GET') {
            $opts[CURLOPT_HTTPGET] = true;
        }
        \App\Core\Curl::apply($ch, $opts);
        $t0 = microtime(true);
        $resp = curl_exec($ch);
        \App\Core\Curl::record($ch, $t0);
        if ($resp === false) {
            $timeout = curl_errno($ch) === CURLE_OPERATION_TIMEDOUT;
            // Το αίτημα μπορεί να έφτασε: «προς έλεγχο» (όχι νέα αποστολή) εκτός αν η σύνδεση δεν έγινε καθόλου
            $connect = in_array(curl_errno($ch), [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST], true);
            throw new ProviderException(($timeout ? 'Ο πάροχος δεν απάντησε εγκαίρως' : 'Αποτυχία σύνδεσης') . ': ' . curl_error($ch) . ($connect ? '' : ' · ελέγξτε στον πάροχο αν έγινε η επιστροφή'), !$connect);
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $resp];
    }
}
