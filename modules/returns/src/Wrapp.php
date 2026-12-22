<?php
declare(strict_types=1);

namespace Modules\Returns;

/**
 * Τερματικά POS (Cardlink, Nexi, Worldline, myPOS, Viva, epay…) μέσω Wrapp, πιστοποιημένου παρόχου ηλεκτρονικής τιμολόγησης.
 *
 * Στην Ελλάδα η χρέωση / επιστροφή στο POS ξεκινά από το σύστημα που εκδίδει το παραστατικό και συνδέεται με αυτό
 * (ν. 5104/2024, Α.1155/2023). Γι' αυτό κάθε κίνηση στο τερματικό είναι παραστατικό του Wrapp:
 *  - είσπραξη: Απόδειξη λιανικής 11.1 με payment_method_type 3 (κάρτα) και pos_device_id → το ποσό πάει στο τερματικό
 *  - επιστροφή: Πιστωτικό λιανικής 11.4 με aade_preloaded → «προφορτωμένη» επιστροφή στο τερματικό
 *    (refund_invoice_id όταν η αρχική πληρωμή έγινε από εδώ)
 * Το αποτέλεσμα του τερματικού έρχεται με webhook (issued-invoice / pos-payment, υπογραφή HMAC-SHA256 με το API key)
 * ή με έλεγχο GET /invoices/{id}: επιτυχία = card_type / transaction_id στο παραστατικό.
 *
 * API: https://wrapp.ai/api/documentation · prod https://wrapp.ai/api/v1 · staging https://staging.wrapp.ai/api/v1
 */
final class Wrapp
{
    private static array $jwt = [];

    public static function base(string $mode): string
    {
        return $mode === 'live' ? 'https://wrapp.ai/api/v1' : 'https://staging.wrapp.ai/api/v1';
    }

    /** Σύνδεση: JWT 24 ωρών (κρατιέται για το αίτημα). @throws ProviderException */
    public static function token(array $p): string
    {
        $k = $p['mode'] . '|' . $p['user'];
        if (isset(self::$jwt[$k])) {
            return self::$jwt[$k];
        }
        $user = trim((string) $p['user']);
        $body = ['api_key' => Refunds::secret($p['api_key'])] + (str_contains($user, '@') ? ['email' => $user] : ['wrapp_user_id' => $user]);
        [$st, $resp] = Providers::http('POST', self::base($p['mode']) . '/login', ['Content-Type: application/json', 'Accept: application/json'], json_encode($body));
        $j = json_decode($resp, true) ?: [];
        $jwt = (string) ($j['data']['attributes']['jwt'] ?? '');
        if ($st === 200 && $jwt !== '') {
            return self::$jwt[$k] = $jwt;
        }
        throw new ProviderException('Wrapp: ' . ($st === 403 && !self::code($j) ? 'λάθος API key ή χρήστης' : self::error($j, $st)));
    }

    /** @return list<array{id:string, name:string, terminal_id:string}> */
    public static function devices(array $p): array
    {
        $j = self::call($p, 'GET', '/pos_devices');
        $out = [];
        foreach ((array) ($j['data'] ?? $j) as $d) {
            if (is_array($d) && !empty($d['id'])) {
                $out[] = ['id' => (string) $d['id'], 'name' => (string) ($d['name'] ?? ''), 'terminal_id' => (string) ($d['terminal_id'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * Χρέωση στο τερματικό: Απόδειξη λιανικής 11.1 πληρωμένη με κάρτα.
     * @return array{invoice:string, status:string, card?:string, mark?:string} status: done (το τερματικό απάντησε) · waiting
     */
    public static function charge(array $p, string $device, float $amount, string $title, string $externalId, array $o = []): array
    {
        $body = ['invoice_type_code' => '11.1', 'billing_book_id' => $p['book_sale'], 'payment_method_type' => 3, 'pos_device_id' => $device,
            'external_id' => $externalId] + self::totals($p, $amount, $title) + self::extra($o);
        return self::result(self::call($p, 'POST', '/invoices', $body));
    }

    /**
     * Επιστροφή στο τερματικό: Πιστωτικό λιανικής 11.4 με «προφορτωμένη» συναλλαγή (aade_preloaded).
     * @return array{invoice:string, status:string}
     */
    public static function refund(array $p, string $device, float $amount, string $title, string $externalId, ?string $original = null, array $o = []): array
    {
        $body = ['invoice_type_code' => '11.4', 'billing_book_id' => $p['book_credit'], 'payment_method_type' => 3, 'pos_device_id' => $device,
            'aade_preloaded' => true, 'external_id' => $externalId] + ($original ? ['refund_invoice_id' => $original] : []) + self::totals($p, $amount, $title) + self::extra($o);
        return self::result(self::call($p, 'POST', '/invoices', $body));
    }

    /** Κατάσταση παραστατικού / συναλλαγής τερματικού. @return array{invoice:string, status:string, card?:string, mark?:string} */
    public static function status(array $p, string $invoice): array
    {
        return self::result(self::call($p, 'GET', '/invoices/' . rawurlencode($invoice)));
    }

    /** Ακύρωση συναλλαγής που περιμένει στο τερματικό (μόνο Viva POS, κατά το Wrapp). */
    public static function abort(array $p, string $invoice): string
    {
        $j = self::call($p, 'POST', '/pos_sessions/' . rawurlencode($invoice) . '/abort_session', []);
        return (string) ($j['message'] ?? 'Η συναλλαγή ακυρώθηκε.');
    }

    /** Υπογραφή webhook: X-Webhook-Secret = HMAC-SHA256(raw body, API key). */
    public static function verify(array $p, string $raw, string $sig): bool
    {
        $key = Refunds::secret($p['api_key']);
        return $key !== '' && $sig !== '' && hash_equals(hash_hmac('sha256', $raw, $key), strtolower(trim($sig)));
    }

    /**
     * Παραστατικό → κατάσταση συναλλαγής. Επιτυχία όταν το τερματικό έδωσε κάρτα / αριθμό συναλλαγής.
     * @return array{invoice:string, status:string, card?:string, mark?:string, url?:string}
     */
    public static function result(array $j): array
    {
        $inv = (string) ($j['id'] ?? $j['invoice_id'] ?? '');
        $card = trim((string) ($j['card_type'] ?? '') . ' ' . (string) ($j['card_number'] ?? ''));
        $paid = $card !== '' || trim((string) ($j['transaction_id'] ?? '')) !== '';
        $out = ['invoice' => $inv, 'status' => $paid ? 'done' : 'waiting'];
        if ($card !== '') {
            $out['card'] = $card;
        }
        foreach (['my_data_mark' => 'mark', 'wrapp_invoice_url' => 'url', 'transaction_id' => 'txn'] as $k => $as) {
            if (!empty($j[$k])) {
                $out[$as] = (string) $j[$k];
            }
        }
        if (!empty($j['cancelled_by_mark'])) {
            $out['status'] = 'cancelled';
        }
        return $out;
    }

    /** Γραμμή και σύνολα με τον ΦΠΑ των ρυθμίσεων (το Wrapp δεν υπολογίζει σύνολα). */
    private static function totals(array $p, float $amount, string $title): array
    {
        $rate = (int) ($p['vat'] !== '' ? $p['vat'] : 24);
        $net = round($amount / (1 + $rate / 100), 2);
        $vat = round($amount - $net, 2);
        return [
            'net_total_amount' => $net, 'vat_total_amount' => $vat, 'total_amount' => round($amount, 2), 'payable_total_amount' => round($amount, 2),
            'invoice_lines' => [[
                'line_number' => 1, 'name' => mb_substr($title, 0, 200), 'quantity' => 1, 'quantity_type' => 1, 'unit_price' => $net, 'net_total_price' => $net,
                'vat_rate' => $rate, 'vat_total' => $vat, 'subtotal' => round($amount, 2),
                'classification_category' => $p['class_cat'] !== '' ? $p['class_cat'] : 'category1_1',
                'classification_type' => $p['class_type'] !== '' ? $p['class_type'] : 'E3_561_003',
            ] + ($rate === 0 ? ['vat_exemption_code' => 1] : [])],
        ];
    }

    private static function extra(array $o): array
    {
        $x = [];
        if (!empty($o['name'])) {
            $x['counterpart'] = ['name' => mb_substr((string) $o['name'], 0, 100)];
        }
        if (!empty($o['email']) && filter_var($o['email'], FILTER_VALIDATE_EMAIL)) {
            $x['customer_emails'] = [(string) $o['email']];
        }
        return $x;
    }

    /** @throws ProviderException */
    private static function call(array $p, string $method, string $path, ?array $body = null): array
    {
        $h = ['Authorization: Bearer ' . self::token($p), 'Accept: application/json'];
        if ($body !== null) {
            $h[] = 'Content-Type: application/json';
        }
        [$st, $resp] = Providers::http($method, self::base($p['mode']) . $path, $h, $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null);
        $j = json_decode($resp, true) ?: [];
        if ($st >= 200 && $st < 300) {
            return $j;
        }
        throw new ProviderException('Wrapp: ' . self::error($j, $st));
    }

    private static function code(array $j): string
    {
        return (string) ($j['errors'][0]['code'] ?? '');
    }

    private static function error(array $j, int $st): string
    {
        $code = self::code($j);
        $known = [
            'plan_without_pos' => 'το πακέτο Wrapp δεν περιλαμβάνει POS',
            'subscription_inactive' => 'η συνδρομή Wrapp έχει λήξει',
            'too_many_failed_logins' => 'πολλές αποτυχημένες συνδέσεις· δοκιμάστε σε 15 λεπτά',
            'billing_book_type_mismatch' => 'το βιβλίο σειράς δεν ταιριάζει με το είδος παραστατικού (11.1 / 11.4)',
            'my_data_credentials_required' => 'λείπουν τα στοιχεία myDATA της εταιρείας στο Wrapp',
            'provider_required' => 'ο πάροχος Wrapp δεν είναι ενεργός στον λογαριασμό',
            'external_id_taken' => 'η κίνηση έχει ήδη σταλεί (ίδιος κωδικός)',
            'pos_device_not_found' => 'δεν βρέθηκε το τερματικό',
        ];
        if (isset($known[$code])) {
            return $known[$code];
        }
        $msgs = [];
        foreach ((array) ($j['errors'] ?? []) as $e) {
            $msgs[] = is_array($e) ? trim((string) ($e['title'] ?? $e['message'] ?? '') . (!empty($e['field']) ? ' (' . $e['field'] . ')' : '')) : (string) $e;
        }
        $msg = trim(implode(' · ', array_filter($msgs)) ?: (string) ($j['error'] ?? $j['message'] ?? ''));
        if ($msg !== '') {
            return mb_substr($msg, 0, 300);
        }
        return match (true) {
            $st === 401 => 'έληξε ή λείπει η σύνδεση (HTTP 401)',
            $st === 429 => 'πολλά αιτήματα· δοκιμάστε ξανά σε λίγο',
            $st >= 500 => 'σφάλμα του Wrapp (HTTP ' . $st . ')',
            default => 'απορρίφθηκε (HTTP ' . $st . ')',
        };
    }
}
