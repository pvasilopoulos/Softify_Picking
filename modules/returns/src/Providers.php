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
    private static function http(string $method, string $url, array $headers, ?string $body): array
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
