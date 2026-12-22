<?php
declare(strict_types=1);

namespace Modules\Returns;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Settings;

/**
 * Επιστροφή χρημάτων στον πελάτη, με έναν ή περισσότερους τρόπους ανά επιστροφή (π.χ. μέρος σε gift card και μέρος σε μετρητά).
 *
 * Είδη τρόπων:
 *  - instant   γίνεται επιτόπου (μετρητά, κάρτα στο POS, πίστωση πελάτη, δικοί σας): «Έγινε» αμέσως ή αργότερα
 *  - transfer  μεταφορά που εκτελείται έξω από την εφαρμογή (τράπεζα, IRIS): μένει «σε αναμονή» μέχρι «Πληρώθηκε»
 *  - giftcard  νέα gift card ή επαναφόρτιση (με προαιρετικό μπόνους)
 *  - api       PayPal / Viva / Stripe: επιστροφή στη συναλλαγή της πληρωμής μέσω API (ή χειροκίνητα, αν δεν έχει ρυθμιστεί)·
 *              κάρτα στο POS μέσω Wrapp (πιστωτικό 11.4 με επιστροφή στο τερματικό)· IRIS μέσω Viva όταν υπάρχει η συναλλαγή IRIS
 * Πάνω από το όριο έγκρισης, ο χρήστης χωρίς returns.approve δημιουργεί αίτημα που εκτελείται με την έγκριση.
 * Σε timeout του API η επιστροφή μένει «προς έλεγχο» και δεν ξαναστέλνεται μόνη της (κίνδυνος διπλής επιστροφής).
 */
final class Refunds
{
    /** code => [ετικέτα, εικονίδιο, είδος, περιγραφή] */
    public const METHODS = [
        'cash' => ['Μετρητά', 'cash', 'instant', 'Στο ταμείο ή στο κατάστημα.'],
        'card' => ['Κάρτα (POS)', 'card', 'instant', 'Επιστροφή στην κάρτα από το τερματικό POS.'],
        'pos' => ['Κάρτα στο POS (Wrapp)', 'card', 'api', 'Πιστωτικό λιανικής από το Wrapp και επιστροφή στο τερματικό (Cardlink, Nexi, Worldline, myPOS, Viva…).'],
        'giftcard_new' => ['Νέα gift card', 'gift', 'giftcard', 'Εκδίδεται κωδικός με το ποσό (και μπόνους, αν έχει οριστεί).'],
        'giftcard_recharge' => ['Επαναφόρτιση gift card', 'gift', 'giftcard', 'Το ποσό προστίθεται σε υπάρχουσα gift card του πελάτη.'],
        'bank' => ['Τραπεζική μεταφορά', 'bank', 'transfer', 'Σε IBAN του πελάτη· μένει σε αναμονή μέχρι να γίνει η μεταφορά.'],
        'iris' => ['IRIS', 'phone', 'transfer', 'Άμεση πληρωμή IRIS σε κινητό / ΑΦΜ / IBAN του πελάτη.'],
        'paypal' => ['PayPal', 'wallet', 'api', 'Επιστροφή στη συναλλαγή PayPal (capture ID).'],
        'viva' => ['Viva Wallet', 'card', 'api', 'Επιστροφή στη συναλλαγή Viva (transaction ID).'],
        'stripe' => ['Stripe', 'card', 'api', 'Επιστροφή στην πληρωμή Stripe (payment intent / charge).'],
        'credit' => ['Πίστωση λογαριασμού πελάτη', 'user', 'instant', 'Υπόλοιπο στην καρτέλα του πελάτη (SoftOne / e-shop).'],
    ];

    /** code => [όνομα, πεδία, οδηγία, προαιρετικά πεδία] */
    public const PROVIDERS = [
        'paypal' => ['PayPal', ['client_id' => 'Client ID', 'secret' => 'Secret'], 'Developer Dashboard → Apps & Credentials (REST API app). Για εισπράξεις χρειάζεται και το «Accept payments».', []],
        'viva' => ['Viva Wallet', ['merchant_id' => 'Merchant ID', 'api_key' => 'API Key', 'client_id' => 'Smart Checkout Client ID', 'client_secret' => 'Smart Checkout Client Secret', 'source_code' => 'Πηγή πληρωμών (4 ψηφία)'],
            'Viva → Settings → API Access: Merchant ID / API Key για επιστροφές (με «Allow refunds»)· Smart Checkout credentials και πηγή πληρωμών για συνδέσμους πληρωμής με κάρτα ή IRIS.', ['client_id', 'client_secret', 'source_code']],
        'stripe' => ['Stripe', ['secret' => 'Secret key (sk_…) ή restricted key με δικαίωμα Refunds'], 'Dashboard → Developers → API keys.', []],
        'wrapp' => ['Wrapp · τερματικά POS', ['api_key' => 'API key', 'user' => 'Email ή Wrapp user ID', 'book_sale' => 'Βιβλίο αποδείξεων 11.1 (ID)', 'book_credit' => 'Βιβλίο πιστωτικών 11.4 (ID)',
            'vat' => 'ΦΠΑ % (προεπιλογή 24)', 'class_cat' => 'Κατηγορία χαρακτηρισμού (category1_1)', 'class_type' => 'Τύπος χαρακτηρισμού (E3_561_003)'],
            'Wrapp → Ρυθμίσεις → API. Τα τερματικά (Cardlink, Nexi, Worldline, myPOS, Viva…) προστίθενται στο Wrapp. Webhook endpoint: η διεύθυνση που φαίνεται εδώ.', ['book_sale', 'book_credit', 'vat', 'class_cat', 'class_type']],
    ];

    /** Τρόπος → πάροχος API, όταν διαφέρουν. */
    public const PROVIDER_OF = ['pos' => 'wrapp'];

    /** Μυστικά πεδία παρόχων (κρυπτογραφούνται, δεν εμφανίζονται ποτέ). */
    public const SECRETS = ['secret', 'api_key', 'client_secret'];

    public const STATUSES = [
        'pending' => 'Σε αναμονή', 'sending' => 'Αποστέλλεται', 'done' => 'Έγινε', 'failed' => 'Απέτυχε',
        'uncertain' => 'Προς έλεγχο', 'cancelled' => 'Ακυρώθηκε',
    ];

    private static ?array $cfg = null;

    public static function reset(): void
    {
        self::$cfg = null;
    }

    // ------------------------------------------------------------------ ρυθμίσεις

    /**
     * Τρόποι: ενεργοί, σειρά, δική σας ετικέτα· δικοί σας τρόποι (instant)· αντιστοίχιση τρόπου πληρωμής → τρόπος επιστροφής·
     * gift cards· πάροχοι API.
     */
    public static function config(): array
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $c = (array) (((array) (Settings::get('returns') ?? []))['refunds'] ?? []);
        $on = (array) ($c['on'] ?? []);
        $labels = (array) ($c['labels'] ?? []);
        $methods = [];
        foreach (self::METHODS as $k => [$label, $icon, $kind, $desc]) {
            $methods[$k] = ['code' => $k, 'label' => trim((string) ($labels[$k] ?? '')) ?: $label, 'icon' => $icon, 'kind' => $kind, 'desc' => $desc,
                'on' => array_key_exists($k, $on) ? (bool) $on[$k] : in_array($k, ['cash', 'card', 'giftcard_new', 'giftcard_recharge', 'bank', 'iris', 'paypal', 'viva'], true), 'custom' => false];
        }
        foreach ((array) ($c['custom'] ?? []) as $m) {
            $code = 'x_' . preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($m['code'] ?? '')));
            $label = trim((string) ($m['label'] ?? ''));
            if ($code !== 'x_' && $label !== '' && !isset($methods[$code])) {
                $methods[$code] = ['code' => $code, 'label' => mb_substr($label, 0, 40), 'icon' => 'wallet', 'kind' => !empty($m['transfer']) ? 'transfer' : 'instant',
                    'desc' => mb_substr(trim((string) ($m['desc'] ?? '')), 0, 120), 'on' => !array_key_exists($code, $on) || (bool) $on[$code], 'custom' => true];
            }
        }
        $order = array_values(array_filter((array) ($c['order'] ?? []), static fn($k) => is_string($k) && isset($methods[$k])));
        $sorted = [];
        foreach (array_merge($order, array_keys($methods)) as $k) {
            $sorted[$k] ??= $methods[$k];
        }
        $prov = [];
        foreach (self::PROVIDERS as $k => [$label, $fields]) {
            $p = (array) (((array) ($c['providers'] ?? []))[$k] ?? []);
            $prov[$k] = ['mode' => in_array($p['mode'] ?? '', ['off', 'sandbox', 'live'], true) ? $p['mode'] : 'off', 'currency' => 'EUR'];
            foreach (array_keys($fields) as $f) {
                $prov[$k][$f] = (string) ($p[$f] ?? '');
            }
            if ($k === 'wrapp') {
                // Τερματικά από το Wrapp (Ενημέρωση στις ρυθμίσεις): id, όνομα, TID
                $prov[$k]['devices'] = array_values(array_filter((array) ($p['devices'] ?? []), static fn($d) => is_array($d) && !empty($d['id'])));
            }
        }
        $gc = (array) ($c['giftcard'] ?? []);
        return self::$cfg = [
            'methods' => $sorted,
            'map' => array_values(array_filter(array_map(static fn($m) => is_array($m) && trim((string) ($m['match'] ?? '')) !== '' && isset($sorted[$m['method'] ?? ''])
                ? ['match' => mb_substr(trim((string) $m['match']), 0, 60), 'method' => (string) $m['method']] : null, (array) ($c['map'] ?? [
                    ['match' => 'Viva', 'method' => 'viva'], ['match' => 'PayPal', 'method' => 'paypal'], ['match' => 'Iris', 'method' => 'iris'],
                    ['match' => 'Αντικαταβολή', 'method' => 'bank'], ['match' => 'Giftcard', 'method' => 'giftcard_recharge'],
                ])))),
            'giftcard' => [
                'prefix' => preg_match('/^[A-Z0-9]{0,6}$/', strtoupper((string) ($gc['prefix'] ?? 'GC'))) ? strtoupper((string) ($gc['prefix'] ?? 'GC')) : 'GC',
                'months' => max(0, min(120, (int) ($gc['months'] ?? 24))),
                'bonus' => max(0.0, min(50.0, (float) ($gc['bonus'] ?? 0))),     // % μπόνους όταν ο πελάτης διαλέγει gift card αντί για χρήματα
            ],
            'txn_field' => preg_replace('/[^A-Za-z0-9_.]/', '', (string) ($c['txn_field'] ?? '')),   // κλειδί στο extra της παραγγελίας με το ID συναλλαγής
            'providers' => $prov,
        ];
    }

    public static function label(string $code): string
    {
        return self::config()['methods'][$code]['label'] ?? (self::METHODS[$code][0] ?? $code);
    }

    public static function method(string $code): ?array
    {
        return self::config()['methods'][$code] ?? null;
    }

    /** @return array<string, array> ενεργοί τρόποι */
    public static function enabled(): array
    {
        return array_filter(self::config()['methods'], static fn($m) => $m['on']);
    }

    /** Προτεινόμενος τρόπος «όπως πληρώθηκε» από τον τρόπο πληρωμής της παραγγελίας. */
    public static function suggest(?string $payment): ?string
    {
        $payment = mb_strtolower((string) $payment);
        if ($payment === '') {
            return null;
        }
        $on = self::enabled();
        foreach (self::config()['map'] as $m) {
            if (str_contains($payment, mb_strtolower($m['match'])) && isset($on[$m['method']])) {
                return $m['method'];
            }
        }
        return null;
    }

    /** ID συναλλαγής της πληρωμής από τα επιπλέον πεδία της παραγγελίας (αν έχει οριστεί πεδίο). */
    public static function orderTxn(?int $findoc): string
    {
        $k = self::config()['txn_field'];
        if (!$findoc || $k === '') {
            return '';
        }
        $extra = json_decode((string) App::db()->value('SELECT extra FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]), true);
        return is_array($extra) ? mb_substr(trim((string) ($extra[$k] ?? '')), 0, 120) : '';
    }

    /** Ρυθμισμένος πάροχος API για τον τρόπο (null = χειροκίνητα). */
    public static function provider(string $method): ?array
    {
        $method = self::PROVIDER_OF[$method] ?? $method;
        $p = self::config()['providers'][$method] ?? null;
        if (!$p || $p['mode'] === 'off') {
            return null;
        }
        foreach (array_diff(array_keys(self::PROVIDERS[$method][1]), self::PROVIDERS[$method][3]) as $f) {
            if ($p[$f] === '') {
                return null;
            }
        }
        return $p;
    }

    public static function secret(string $enc): string
    {
        return (string) (Crypto::decrypt($enc) ?? '');
    }

    // ------------------------------------------------------------------ επικύρωση

    /** IBAN: μορφή, μήκος ανά χώρα (GR 27) και έλεγχος mod 97. */
    public static function ibanValid(string $iban): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban));
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) {
            return false;
        }
        $len = ['GR' => 27, 'CY' => 28, 'DE' => 22, 'IT' => 27, 'FR' => 27, 'ES' => 24, 'NL' => 18, 'BE' => 16, 'AT' => 20, 'BG' => 22, 'RO' => 24, 'PT' => 25, 'IE' => 22, 'LU' => 20, 'LT' => 20];
        if (isset($len[substr($iban, 0, 2)]) && strlen($iban) !== $len[substr($iban, 0, 2)]) {
            return false;
        }
        $num = '';
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $ch) {
            $num .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }
        $mod = 0;
        foreach (str_split($num, 7) as $part) {
            $mod = (int) (($mod . $part) % 97);
        }
        return $mod === 1;
    }

    public static function ibanFormat(string $iban): string
    {
        return trim(chunk_split(strtoupper(preg_replace('/\s+/', '', $iban)), 4, ' '));
    }

    /** IBAN με απόκρυψη για λίστες / audit: GR16 •••• •••• 1234 */
    public static function ibanMask(string $iban): string
    {
        $i = strtoupper(preg_replace('/\s+/', '', $iban));
        return strlen($i) > 8 ? substr($i, 0, 4) . ' •••• ' . substr($i, -4) : $i;
    }

    /** Υπόλοιπο που μένει να επιστραφεί (χωρίς όσα έγιναν ή περιμένουν). */
    public static function remaining(array $r): float
    {
        $busy = (float) App::db()->value("SELECT COALESCE(SUM(amount), 0) FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND status IN ('done', 'pending', 'sending', 'uncertain', 'failed')", [(int) $r['id']]);
        return round(max(0.0, (float) $r['due'] - $busy), 2);
    }

    /** @return list<array> */
    public static function forReturn(int $id): array
    {
        return App::db()->all('SELECT f.*, u.name AS created_name, d.name AS done_name, a.name AS approved_name FROM rt_refunds f
            LEFT JOIN users u ON u.tenant_id = {T} AND u.id = f.created_by LEFT JOIN users d ON d.tenant_id = {T} AND d.id = f.done_by LEFT JOIN users a ON a.tenant_id = {T} AND a.id = f.approved_by
            WHERE f.tenant_id = {T} AND f.return_id = ? ORDER BY f.id', [$id]);
    }

    public static function get(int $rid): ?array
    {
        return App::db()->one('SELECT * FROM rt_refunds WHERE tenant_id = {T} AND id = ?', [$rid]);
    }

    // ------------------------------------------------------------------ νέα επιστροφή χρημάτων

    /**
     * Νέα επιστροφή χρημάτων. $in: method, amount, now (έγινε τώρα), reference, iban, beneficiary, alias, code (gift card), email, txn, note.
     * @return array{ok:bool, error?:string, id?:int, status?:string, msg?:string}
     */
    public static function add(int $returnId, array $in, bool $dry = false): array
    {
        $r = Returns::get($returnId) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        if ($r['status'] !== 'refund') {
            return ['ok' => false, 'error' => $r['status'] === 'done' ? 'Έχουν επιστραφεί ήδη όλα τα χρήματα.' : 'Ολοκληρώστε πρώτα τον έλεγχο των ειδών.'];
        }
        $code = (string) ($in['method'] ?? '');
        $m = self::enabled()[$code] ?? null;
        if (!$m) {
            return ['ok' => false, 'error' => 'Επιλέξτε τρόπο επιστροφής χρημάτων.'];
        }
        $amount = round((float) str_replace(',', '.', (string) ($in['amount'] ?? 0)), 2);
        $left = self::remaining($r);
        if ($amount <= 0) {
            return ['ok' => false, 'error' => 'Το ποσό πρέπει να είναι μεγαλύτερο από 0.'];
        }
        if ($amount > $left + 0.001) {
            return ['ok' => false, 'error' => 'Μένουν ' . money($left) . ' για επιστροφή.'];
        }
        $cfg = Returns::config();
        $s = static fn(string $k, int $n = 120) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $n);
        $details = [];
        $reference = $s('reference');
        $bonus = 0.0;
        $gcId = null;
        switch ($code) {
            case 'cash':
                $paidCash = (float) App::db()->value("SELECT COALESCE(SUM(amount), 0) FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND method = 'cash' AND status <> 'cancelled'", [$returnId]);
                if ($cfg['cash_max'] > 0 && $paidCash + $amount > $cfg['cash_max'] + 0.001) {
                    return ['ok' => false, 'error' => 'Το όριο μετρητών είναι ' . money($cfg['cash_max']) . ' ανά συναλλαγή· το υπόλοιπο με άλλον τρόπο.'];
                }
                break;
            case 'bank':
                $iban = strtoupper(preg_replace('/\s+/', '', $s('iban', 40)));
                if (!self::ibanValid($iban)) {
                    return ['ok' => false, 'error' => 'Μη έγκυρο IBAN· ελέγξτε τα ψηφία.'];
                }
                if ($s('beneficiary') === '') {
                    return ['ok' => false, 'error' => 'Συμπληρώστε τον δικαιούχο του λογαριασμού.'];
                }
                $details = ['iban' => $iban, 'beneficiary' => $s('beneficiary', 100), 'bank' => $s('bank', 60)];
                break;
            case 'iris':
                // Πληρωμή IRIS μέσω Viva: επιστροφή στην ίδια συναλλαγή με το API· αλλιώς μεταφορά IRIS εκτός εφαρμογής
                if ($s('txn') !== '' && self::provider('viva')) {
                    $details = ['txn' => $s('txn'), 'via' => 'viva'];
                    break;
                }
                if ($s('alias', 40) === '') {
                    return ['ok' => false, 'error' => 'Συμπληρώστε κινητό, ΑΦΜ ή IBAN για το IRIS (ή το ID της συναλλαγής IRIS στη Viva).'];
                }
                $details = ['alias' => $s('alias', 40), 'beneficiary' => $s('beneficiary', 100)];
                break;
            case 'pos':
                $p = self::provider('pos');
                if (!$p) {
                    return ['ok' => false, 'error' => 'Το Wrapp δεν έχει ρυθμιστεί (Ρυθμίσεις επιστροφών → Πάροχοι).'];
                }
                if ($p['book_credit'] === '') {
                    return ['ok' => false, 'error' => 'Wrapp: ορίστε το βιβλίο πιστωτικών 11.4 στις ρυθμίσεις.'];
                }
                $dev = $s('device', 60);
                if ($dev === '' || !in_array($dev, array_column($p['devices'], 'id'), true)) {
                    return ['ok' => false, 'error' => 'Επιλέξτε τερματικό POS.'];
                }
                $details = ['device' => $dev, 'device_name' => (string) (array_column($p['devices'], 'name', 'id')[$dev] ?? ''),
                    'original' => Payments::posInvoiceFor($r)];
                break;
            case 'giftcard_recharge':
                $card = GiftCards::find($s('code', 40));
                if (!$card && empty($in['register'])) {
                    return ['ok' => false, 'error' => 'Η gift card δεν βρέθηκε· ελέγξτε τον κωδικό ή επιλέξτε «Καταχώριση υπάρχουσας κάρτας».', 'unknown_card' => true];
                }
                if ($card && $card['status'] === 'blocked') {
                    return ['ok' => false, 'error' => 'Η gift card είναι μπλοκαρισμένη.'];
                }
                $details = ['code' => GiftCards::normalize($s('code', 40)), 'register' => !$card];
                // no break
            case 'giftcard_new':
                $bonus = round($amount * self::config()['giftcard']['bonus'] / 100, 2);
                $details += ['email' => $s('email', 160)];
                break;
            case 'paypal':
            case 'viva':
            case 'stripe':
                $details = ['txn' => $s('txn')];
                if (self::provider($code) && empty($in['manual']) && $details['txn'] === '') {
                    return ['ok' => false, 'error' => 'Συμπληρώστε το ID της συναλλαγής (ή επιλέξτε «Χειροκίνητα»).'];
                }
                $details['manual'] = !self::provider($code) || !empty($in['manual']);
                break;
        }
        if ($s('note', 250) !== '') {
            $details['note'] = $s('note', 250);
        }
        $needs = $cfg['approve_over'] > 0 && $amount > $cfg['approve_over'] && !can('returns.approve');
        if ($dry) {
            return ['ok' => true, 'amount' => $amount, 'bonus' => $bonus, 'needs' => $needs, 'label' => $m['label']];
        }
        $id = App::db()->insert('rt_refunds', ['return_id' => $returnId, 'method' => $code, 'amount' => $amount, 'bonus' => $bonus, 'status' => 'pending',
            'reference' => $reference !== '' ? $reference : null, 'details' => json_encode($details, JSON_UNESCAPED_UNICODE), 'giftcard_id' => $gcId,
            'needs_approval' => $needs ? 1 : 0, 'created_by' => Auth::id(), 'created_at' => now()]);
        Returns::log($returnId, 'refund.added', $m['label'] . ' ' . money($amount) . ($needs ? ' · χρειάζεται έγκριση' : ''));
        Audit::log('returns.refund', (string) $r['code'], ['method' => $code, 'amount' => $amount, 'approval' => $needs] + self::auditDetails($code, $details),
            'Επιστροφή χρημάτων ' . $r['code'] . ': ' . $m['label'] . ' ' . money($amount), 'info', 'returns');
        if ($needs) {
            Returns::touch($returnId);
            return ['ok' => true, 'id' => $id, 'status' => 'pending', 'msg' => 'Το ποσό είναι πάνω από ' . money($cfg['approve_over']) . '· περιμένει έγκριση.'];
        }
        return self::execute($id, !empty($in['now']));
    }

    /**
     * Πολλοί τρόποι μαζί (π.χ. 30 € σε gift card + 20 € μετρητά + υπόλοιπο στην κάρτα): ελέγχονται όλοι πριν καταχωριστεί
     * οποιοσδήποτε· αν ένας έχει λάθος, δεν γίνεται τίποτα. Μετά εκτελούνται με τη σειρά (gift cards πρώτα, API τελευταία).
     * @param list<array> $rows όπως στο add()
     * @return array{ok:bool, error?:string, row?:int, results?:list<array>, msg?:string}
     */
    public static function addMany(int $returnId, array $rows): array
    {
        $r = Returns::get($returnId) ?? throw new \RuntimeException('Η επιστροφή δεν βρέθηκε.');
        $rows = array_values(array_filter($rows, static fn($x) => is_array($x) && (string) ($x['method'] ?? '') !== ''
            && round((float) str_replace(',', '.', (string) ($x['amount'] ?? 0)), 2) > 0));
        if (!$rows) {
            return ['ok' => false, 'error' => 'Προσθέστε τουλάχιστον έναν τρόπο με ποσό.'];
        }
        $cfg = Returns::config();
        $sum = 0.0;
        $cash = (float) App::db()->value("SELECT COALESCE(SUM(amount), 0) FROM rt_refunds WHERE tenant_id = {T} AND return_id = ? AND method = 'cash' AND status <> 'cancelled'", [$returnId]);
        foreach ($rows as $i => $x) {
            $chk = self::add($returnId, $x, true);
            if (!$chk['ok']) {
                return ['ok' => false, 'row' => $i, 'error' => (count($rows) > 1 ? self::label((string) $x['method']) . ': ' : '') . $chk['error']] + array_intersect_key($chk, ['unknown_card' => 1]);
            }
            $sum += $chk['amount'];
            if ($x['method'] === 'cash') {
                $cash += $chk['amount'];
            }
        }
        $left = self::remaining($r);
        if ($sum > $left + 0.001) {
            return ['ok' => false, 'error' => 'Το σύνολο ' . money($sum) . ' ξεπερνά όσα μένουν (' . money($left) . ').'];
        }
        if ($cfg['cash_max'] > 0 && $cash > $cfg['cash_max'] + 0.001) {
            return ['ok' => false, 'error' => 'Το όριο μετρητών είναι ' . money($cfg['cash_max']) . ' ανά συναλλαγή· το υπόλοιπο με άλλον τρόπο.'];
        }
        // Πρώτα όσα δεν κινούν χρήματα εκτός εφαρμογής, τελευταία τα API: αν αποτύχει πάροχος, τα υπόλοιπα έχουν ήδη καταγραφεί σωστά
        $rank = static fn($x) => ['giftcard' => 0, 'instant' => 1, 'transfer' => 2, 'api' => 3][self::method((string) $x['method'])['kind'] ?? 'instant'] ?? 1;
        usort($rows, static fn($a, $b) => $rank($a) <=> $rank($b));
        $results = [];
        foreach ($rows as $x) {
            $res = self::add($returnId, $x);
            $results[] = $res + ['method' => (string) $x['method'], 'label' => self::label((string) $x['method'])];
        }
        $bad = array_filter($results, static fn($x) => !$x['ok']);
        $msgs = array_map(static fn($x) => $x['label'] . ': ' . ($x['ok'] ? ($x['msg'] ?? (($x['status'] ?? '') === 'done' ? 'έγινε' : 'σε αναμονή')) : $x['error']), $results);
        return ['ok' => !$bad, 'results' => $results, 'msg' => implode(' · ', $msgs), 'error' => $bad ? implode(' · ', array_map(static fn($x) => $x['label'] . ': ' . $x['error'], $bad)) : null];
    }

    /** Στοιχεία για το audit χωρίς ολόκληρο IBAN. */
    private static function auditDetails(string $code, array $d): array
    {
        if (isset($d['iban'])) {
            $d['iban'] = self::ibanMask($d['iban']);
        }
        return array_intersect_key($d, array_flip(['iban', 'beneficiary', 'alias', 'code', 'txn', 'manual']));
    }

    /**
     * Εκτέλεση: gift card (αμέσως), API (PayPal / Viva / Stripe), ή «έγινε» για τρόπους επιτόπου όταν $now.
     * @return array{ok:bool, error?:string, id:int, status:string, msg?:string}
     */
    public static function execute(int $rid, bool $now = false): array
    {
        $db = App::db();
        $f = self::get($rid) ?? throw new \RuntimeException('Η επιστροφή χρημάτων δεν βρέθηκε.');
        $r = Returns::get((int) $f['return_id']);
        $m = self::method($f['method']) ?? ['kind' => 'instant', 'label' => $f['method']];
        $d = json_decode((string) $f['details'], true) ?: [];
        if (!in_array($f['status'], ['pending', 'failed'], true)) {
            return ['ok' => false, 'id' => $rid, 'status' => $f['status'], 'error' => 'Η επιστροφή χρημάτων είναι ήδη «' . self::STATUSES[$f['status']] . '».'];
        }
        if ($f['needs_approval'] && !$f['approved_by']) {
            return ['ok' => false, 'id' => $rid, 'status' => 'pending', 'error' => 'Περιμένει έγκριση.'];
        }
        $res = ['ok' => true, 'id' => $rid, 'status' => 'pending'];
        if ($m['kind'] === 'giftcard') {
            $total = round((float) $f['amount'] + (float) $f['bonus'], 2);
            $ref = (string) $r['code'];
            if ($f['method'] === 'giftcard_new') {
                $card = GiftCards::issue($total, ['customer_name' => $r['customer_name'], 'email' => $d['email'] ?: $r['email'], 'phone' => $r['phone'], 'source' => 'return', 'ref' => $ref,
                    'note' => 'Επιστροφή ' . $ref . ((float) $f['bonus'] > 0 ? ' (μπόνους ' . money($f['bonus']) . ')' : '')]);
            } else {
                $card = GiftCards::find((string) ($d['code'] ?? '')) ?? (!empty($d['register']) ? GiftCards::register((string) $d['code'], ['customer_name' => $r['customer_name'], 'email' => $r['email'], 'phone' => $r['phone']]) : null);
                if (!$card) {
                    return self::fail($rid, 'Η gift card δεν βρέθηκε.', false);
                }
                $card = GiftCards::move((int) $card['id'], 'recharge', $total, $ref, 'Επιστροφή ' . $ref);
            }
            $db->update('rt_refunds', ['status' => 'done', 'giftcard_id' => (int) $card['id'], 'reference' => $card['code'], 'done_by' => Auth::id(), 'done_at' => now(), 'error' => null], 'id = ?', [$rid]);
            Returns::log((int) $f['return_id'], 'refund.done', $m['label'] . ' ' . $card['code'] . ' · ' . money($total));
            $res = ['ok' => true, 'id' => $rid, 'status' => 'done', 'msg' => 'Gift card ' . $card['code'] . ' · υπόλοιπο ' . money($card['balance']), 'giftcard' => $card['code']];
        } elseif (($m['kind'] === 'api' && empty($d['manual'])) || ($f['method'] === 'iris' && ($d['via'] ?? '') === 'viva')) {
            $res = self::sendApi($f, $r, $d);
        } elseif ($now) {
            self::complete($rid, (string) ($f['reference'] ?? ''));
            $res = ['ok' => true, 'id' => $rid, 'status' => 'done'];
        }
        Returns::touch((int) $f['return_id']);
        return $res;
    }

    /** Αποστολή στον πάροχο. */
    private static function sendApi(array $f, array $r, array $d): array
    {
        $db = App::db();
        $rid = (int) $f['id'];
        $prov = $f['method'] === 'iris' ? 'viva' : (self::PROVIDER_OF[$f['method']] ?? $f['method']);
        $p = self::provider($prov);
        if (!$p) {
            return self::fail($rid, 'Ο πάροχος ' . self::PROVIDERS[$prov][0] . ' δεν έχει ρυθμιστεί (Ρυθμίσεις → Επιστροφές).', false);
        }
        $db->update('rt_refunds', ['status' => 'sending', 'error' => null], 'id = ?', [$rid]);
        $key = 'softify-' . \App\Core\Tenant::id() . '-refund-' . $rid;
        if ($prov === 'wrapp') {
            // Πιστωτικό στο Wrapp και επιστροφή στο τερματικό: ολοκληρώνεται όταν ο πελάτης βάλει την κάρτα (webhook ή «Έλεγχος»)
            try {
                $out = Wrapp::refund($p, (string) $d['device'], (float) $f['amount'], 'Επιστροφή ' . $r['code'], $key, ($d['original'] ?? null) ?: null, ['name' => $r['customer_name'], 'email' => $r['email']]);
            } catch (ProviderException $e) {
                return self::fail($rid, $e->getMessage(), $e->uncertain);
            }
            $db->update('rt_refunds', ['provider_ref' => mb_substr($out['invoice'], 0, 120), 'error' => 'Στο τερματικό ' . ($d['device_name'] ?? '') . ': ο πελάτης βάζει την κάρτα'], 'id = ?', [$rid]);
            Returns::log((int) $f['return_id'], 'refund.sent', self::label($f['method']) . ' ' . money($f['amount']) . ' · στάλθηκε στο τερματικό');
            return $out['status'] === 'done' ? self::posDone($rid, $out) : ['ok' => true, 'id' => $rid, 'status' => 'sending', 'msg' => 'Στάλθηκε στο τερματικό ' . ($d['device_name'] ?? '') . '· ο πελάτης βάζει την κάρτα.'];
        }
        try {
            $out = Providers::refund($prov, $p, (string) ($d['txn'] ?? ''), (float) $f['amount'], $key, 'Επιστροφή ' . $r['code']);
        } catch (ProviderException $e) {
            return self::fail($rid, $e->getMessage(), $e->uncertain);
        }
        if ($out['status'] === 'pending') {
            // Ο πάροχος δέχτηκε την επιστροφή αλλά δεν την ολοκλήρωσε ακόμη (π.χ. PayPal PENDING): μετρά ως επιστροφή, με σημείωση
            $out['note'] = 'Σε επεξεργασία από τον πάροχο';
        }
        $db->update('rt_refunds', ['status' => 'done', 'provider_ref' => mb_substr((string) $out['id'], 0, 120), 'reference' => $f['reference'] ?: mb_substr((string) $out['id'], 0, 120),
            'done_by' => Auth::id(), 'done_at' => now(), 'error' => $out['note'] ?? null], 'id = ?', [$rid]);
        Returns::log((int) $f['return_id'], 'refund.done', self::label($f['method']) . ' ' . money($f['amount']) . ' · ' . $out['id']);
        return ['ok' => true, 'id' => $rid, 'status' => 'done', 'msg' => self::label($f['method']) . ': η επιστροφή έγινε (' . $out['id'] . ').'];
    }

    /** Επιστροφή στο τερματικό ολοκληρώθηκε (webhook / έλεγχος). */
    public static function posDone(int $rid, array $out): array
    {
        $f = self::get($rid);
        if (!$f || $f['status'] === 'done') {
            return ['ok' => true, 'id' => $rid, 'status' => 'done'];
        }
        App::db()->update('rt_refunds', ['status' => 'done', 'reference' => mb_substr(trim(($out['card'] ?? '') . ' ' . ($out['mark'] ?? '')) ?: (string) $f['provider_ref'], 0, 120),
            'done_at' => now(), 'error' => null], 'id = ?', [$rid]);
        Returns::log((int) $f['return_id'], 'refund.done', self::label($f['method']) . ' ' . money($f['amount']) . (!empty($out['card']) ? ' · ' . $out['card'] : ''));
        Audit::log('returns.refund_done', Returns::code((int) $f['return_id']), ['refund' => $rid, 'method' => $f['method'], 'amount' => (float) $f['amount']],
            'Επιστράφηκαν ' . money($f['amount']) . ' στο τερματικό POS', 'info', 'returns');
        Returns::touch((int) $f['return_id']);
        return ['ok' => true, 'id' => $rid, 'status' => 'done', 'msg' => 'Η επιστροφή στην κάρτα ολοκληρώθηκε' . (!empty($out['card']) ? ' (' . $out['card'] . ')' : '') . '.'];
    }

    /** Επιστροφή στο τερματικό: έλεγχος στο Wrapp. */
    public static function poll(int $rid): array
    {
        $f = self::get($rid) ?? throw new \RuntimeException('Η επιστροφή χρημάτων δεν βρέθηκε.');
        if ($f['method'] !== 'pos' || $f['status'] !== 'sending' || !$f['provider_ref'] || !($p = self::provider('pos'))) {
            return ['ok' => false, 'error' => 'Δεν υπάρχει συναλλαγή τερματικού σε εξέλιξη.'];
        }
        try {
            $out = Wrapp::status($p, (string) $f['provider_ref']);
        } catch (ProviderException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if ($out['status'] === 'done') {
            return self::posDone($rid, $out);
        }
        return $out['status'] === 'cancelled' ? self::fail($rid, 'Το πιστωτικό ακυρώθηκε στο Wrapp.', false) : ['ok' => true, 'status' => 'sending', 'msg' => 'Περιμένει ακόμη την κάρτα στο τερματικό.'];
    }

    /** Αποτυχία στο τερματικό (webhook pos-payment): ξανά διαθέσιμο για νέα αποστολή ή άλλον τρόπο. */
    public static function posFailed(int $rid, string $error): void
    {
        $f = self::get($rid);
        if ($f && in_array($f['status'], ['sending', 'pending'], true)) {
            self::fail($rid, 'Τερματικό: ' . $error, false);
        }
    }

    private static function fail(int $rid, string $error, bool $uncertain): array
    {
        $f = self::get($rid);
        App::db()->update('rt_refunds', ['status' => $uncertain ? 'uncertain' : 'failed', 'error' => mb_substr($error, 0, 1000)], 'id = ?', [$rid]);
        Returns::log((int) $f['return_id'], 'refund.failed', self::label((string) $f['method']) . ': ' . $error);
        event('returns.refund_failed', (string) $f['return_id'], ['refund' => $rid, 'error' => $error, 'uncertain' => $uncertain]);
        Returns::touch((int) $f['return_id']);
        return ['ok' => false, 'id' => $rid, 'status' => $uncertain ? 'uncertain' : 'failed', 'error' => $error];
    }

    /** «Έγινε» / «Πληρώθηκε»: χειροκίνητη ολοκλήρωση με αριθμό αναφοράς. */
    public static function complete(int $rid, string $reference = ''): void
    {
        $f = self::get($rid) ?? throw new \RuntimeException('Η επιστροφή χρημάτων δεν βρέθηκε.');
        if (!in_array($f['status'], ['pending', 'failed', 'uncertain'], true)) {
            return;
        }
        if ($f['needs_approval'] && !$f['approved_by']) {
            throw new \RuntimeException('Περιμένει έγκριση.');
        }
        $reference = mb_substr(trim($reference), 0, 120);
        App::db()->update('rt_refunds', ['status' => 'done', 'reference' => $reference !== '' ? $reference : $f['reference'], 'done_by' => Auth::id(), 'done_at' => now(), 'error' => null], 'id = ?', [$rid]);
        Returns::log((int) $f['return_id'], 'refund.done', self::label($f['method']) . ' ' . money($f['amount']) . ($reference !== '' ? ' · ' . $reference : '') . ($f['status'] === 'uncertain' ? ' (επιβεβαιώθηκε χειροκίνητα)' : ''));
        Audit::log('returns.refund_done', Returns::code((int) $f['return_id']), ['refund' => $rid, 'method' => $f['method'], 'amount' => (float) $f['amount']],
            'Επιστράφηκαν ' . money($f['amount']) . ' (' . self::label($f['method']) . ')', 'info', 'returns');
        Returns::touch((int) $f['return_id']);
    }

    public static function approve(int $rid): array
    {
        $f = self::get($rid) ?? throw new \RuntimeException('Η επιστροφή χρημάτων δεν βρέθηκε.');
        if (!can('returns.approve')) {
            return ['ok' => false, 'error' => 'Χρειάζεται το δικαίωμα έγκρισης επιστροφών χρημάτων.'];
        }
        if ((int) $f['created_by'] === (int) Auth::id() && !in_array('*', \App\Core\Auth::permsFor(Auth::user() ?? []), true)) {
            return ['ok' => false, 'error' => 'Την έγκριση την κάνει άλλος χρήστης από αυτόν που ζήτησε την επιστροφή.'];
        }
        App::db()->update('rt_refunds', ['approved_by' => Auth::id(), 'approved_at' => now()], 'id = ?', [$rid]);
        Returns::log((int) $f['return_id'], 'refund.approved', 'Εγκρίθηκε: ' . self::label($f['method']) . ' ' . money($f['amount']));
        Audit::log('returns.refund_approved', Returns::code((int) $f['return_id']), ['refund' => $rid, 'amount' => (float) $f['amount']], 'Έγκριση επιστροφής χρημάτων ' . money($f['amount']), 'info', 'returns');
        return self::execute($rid);
    }

    public static function cancel(int $rid, string $why = ''): ?string
    {
        $f = self::get($rid) ?? throw new \RuntimeException('Η επιστροφή χρημάτων δεν βρέθηκε.');
        if ($f['method'] === 'pos' && $f['status'] === 'sending') {
            // Στο τερματικό, χωρίς κάρτα ακόμη: ακύρωση της συναλλαγής όπου γίνεται (το πιστωτικό του Wrapp μένει· ακυρώστε το στο Wrapp αν χρειάζεται)
            if ($f['provider_ref'] && ($w = self::provider('pos'))) {
                try {
                    Wrapp::abort($w, (string) $f['provider_ref']);
                } catch (ProviderException) {
                }
            }
            $f['status'] = 'failed';
        }
        if (!in_array($f['status'], ['pending', 'failed'], true)) {
            return $f['status'] === 'uncertain' ? 'Ελέγξτε πρώτα στον πάροχο αν έγινε η επιστροφή.' : 'Δεν ακυρώνεται: η επιστροφή χρημάτων έχει γίνει.';
        }
        App::db()->update('rt_refunds', ['status' => 'cancelled', 'error' => $why !== '' ? mb_substr($why, 0, 250) : $f['error']], 'id = ?', [$rid]);
        Returns::log((int) $f['return_id'], 'refund.cancelled', 'Ακυρώθηκε: ' . self::label($f['method']) . ' ' . money($f['amount']));
        Returns::touch((int) $f['return_id']);
        return null;
    }

    /** Προς έλεγχο: ο χρήστης έλεγξε στον πάροχο ότι ΔΕΝ έγινε → ξανά σε αναμονή για νέα αποστολή. */
    public static function notDone(int $rid): void
    {
        $f = self::get($rid) ?? throw new \RuntimeException('Η επιστροφή χρημάτων δεν βρέθηκε.');
        if ($f['status'] === 'uncertain') {
            App::db()->update('rt_refunds', ['status' => 'failed', 'error' => 'Δεν έγινε (έλεγχος στον πάροχο)'], 'id = ?', [$rid]);
            Returns::log((int) $f['return_id'], 'refund.checked', self::label($f['method']) . ': ελέγχθηκε ότι δεν έγινε');
        }
    }

    /** Τραπεζικές μεταφορές / IRIS σε αναμονή (για τη μαζική πληρωμή). @return list<array> */
    public static function pendingTransfers(): array
    {
        $rows = App::db()->all("SELECT f.*, r.code, r.customer_name, r.fincode FROM rt_refunds f JOIN rt_returns r ON r.tenant_id = {T} AND r.id = f.return_id
            WHERE f.tenant_id = {T} AND f.status = 'pending' AND f.method IN ('bank', 'iris') AND (f.needs_approval = 0 OR f.approved_by IS NOT NULL) ORDER BY f.id");
        foreach ($rows as &$x) {
            $x['d'] = json_decode((string) $x['details'], true) ?: [];
        }
        return $rows;
    }
}
