<?php
declare(strict_types=1);

namespace Modules\Returns;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Εισπράξεις από τον πελάτη: διαφορά σε αλλαγή, αγορά gift card, ή οποιοδήποτε ποσό.
 *
 * Τρόποι:
 *  - pos       Κάρτα στο τερματικό POS μέσω Wrapp (απόδειξη 11.1 + χρέωση στο τερματικό)
 *  - viva      Σύνδεσμος πληρωμής Viva με κάρτα
 *  - iris      Σύνδεσμος πληρωμής Viva με IRIS προεπιλεγμένο (η επιβεβαίωση μπορεί να αργήσει έως 20')
 *  - paypal    Σύνδεσμος PayPal· ο πελάτης γυρίζει στην εφαρμογή και η πληρωμή ολοκληρώνεται (capture)
 *  - cash / card / giftcard   επιτόπου: μετρητά, κάρτα σε POS χωρίς σύνδεση, χρέωση gift card
 * Καταστάσεις: waiting (σύνδεσμος / τερματικό) → done · failed · cancelled. Ενημέρωση με webhook ή «Έλεγχος».
 */
final class Payments
{
    /** code => [ετικέτα, εικονίδιο, πάροχος (null = επιτόπου), περιγραφή] */
    public const METHODS = [
        'pos' => ['Κάρτα στο POS', 'card', 'wrapp', 'Το ποσό πάει στο τερματικό και ο πελάτης βάζει την κάρτα. Η απόδειξη εκδίδεται από το Wrapp.'],
        'viva' => ['Σύνδεσμος Viva', 'link', 'viva', 'Ο πελάτης πληρώνει με κάρτα, Apple / Google Pay από το κινητό του.'],
        'iris' => ['IRIS', 'phone', 'viva', 'Σύνδεσμος Viva με IRIS: ο πελάτης εγκρίνει από την τράπεζά του.'],
        'paypal' => ['PayPal', 'wallet', 'paypal', 'Σύνδεσμος πληρωμής PayPal.'],
        'cash' => ['Μετρητά', 'cash', null, 'Στο ταμείο.'],
        'card' => ['Κάρτα (χωρίς σύνδεση)', 'card', null, 'Χρέωση σε POS που δεν συνδέεται με την εφαρμογή· με αριθμό έγκρισης.'],
        'giftcard' => ['Gift card', 'gift', null, 'Χρέωση σε gift card του πελάτη.'],
    ];

    public const STATUSES = ['waiting' => 'Αναμονή πληρωμής', 'done' => 'Πληρώθηκε', 'failed' => 'Απέτυχε', 'cancelled' => 'Ακυρώθηκε'];

    /** @return array<string, array{code:string,label:string,icon:string,provider:?string,desc:string,ready:bool}> */
    public static function methods(): array
    {
        $out = [];
        foreach (self::METHODS as $k => [$label, $icon, $prov, $desc]) {
            $p = $prov ? Refunds::provider($prov) : null;
            $ready = !$prov || ($p && match ($k) {
                'pos' => $p['book_sale'] !== '' && $p['devices'],
                'viva', 'iris' => $p['client_id'] !== '' && $p['client_secret'] !== '',
                default => true,
            });
            $out[$k] = ['code' => $k, 'label' => $label, 'icon' => $icon, 'provider' => $prov, 'desc' => $desc, 'ready' => (bool) $ready];
        }
        return $out;
    }

    public static function label(string $m): string
    {
        return self::METHODS[$m][0] ?? $m;
    }

    public static function get(int $id): ?array
    {
        return App::db()->one('SELECT * FROM rt_payments WHERE tenant_id = {T} AND id = ?', [$id]);
    }

    public static function code(int $id): string
    {
        return 'ΕΙΣ-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    /** @return list<array> */
    public static function forReturn(int $returnId): array
    {
        return App::db()->all('SELECT p.*, u.name AS created_name FROM rt_payments p LEFT JOIN users u ON u.tenant_id = {T} AND u.id = p.created_by
            WHERE p.tenant_id = {T} AND p.return_id = ? ORDER BY p.id', [$returnId]);
    }

    /** @return list<array> */
    public static function list(array $f, int $limit = 300): array
    {
        $w = ['p.tenant_id = {T}'];
        $a = [];
        if (!empty($f['status']) && isset(self::STATUSES[$f['status']])) {
            $w[] = 'p.status = ?';
            $a[] = $f['status'];
        }
        if (!empty($f['method']) && isset(self::METHODS[$f['method']])) {
            $w[] = 'p.method = ?';
            $a[] = $f['method'];
        }
        if (trim((string) ($f['q'] ?? '')) !== '') {
            $q = '%' . trim((string) $f['q']) . '%';
            $w[] = '(p.title LIKE ? OR p.customer_name LIKE ? OR p.email LIKE ? OR p.phone LIKE ? OR p.provider_ref LIKE ? OR r.code LIKE ?)';
            array_push($a, $q, $q, $q, $q, $q, $q);
        }
        return App::db()->all('SELECT p.*, r.code AS return_code, u.name AS created_name FROM rt_payments p
            LEFT JOIN rt_returns r ON r.tenant_id = {T} AND r.id = p.return_id LEFT JOIN users u ON u.tenant_id = {T} AND u.id = p.created_by
            WHERE ' . implode(' AND ', $w) . ' ORDER BY p.id DESC LIMIT ' . $limit, $a);
    }

    /** @return array{waiting:int, today:float, month:float} */
    public static function stats(): array
    {
        $db = App::db();
        return [
            'waiting' => (int) $db->value("SELECT COUNT(*) FROM rt_payments WHERE tenant_id = {T} AND status = 'waiting'"),
            'today' => (float) $db->value("SELECT COALESCE(SUM(amount), 0) FROM rt_payments WHERE tenant_id = {T} AND status = 'done' AND done_at >= ?", [date('Y-m-d 00:00:00')]),
            'month' => (float) $db->value("SELECT COALESCE(SUM(amount), 0) FROM rt_payments WHERE tenant_id = {T} AND status = 'done' AND done_at >= ?", [date('Y-m-01 00:00:00')]),
        ];
    }

    /** Τι χρωστά ο πελάτης σε επιστροφή με αλλαγή (αρνητικό υπόλοιπο), χωρίς όσα πληρώθηκαν ή περιμένουν. */
    public static function owed(array $r): float
    {
        if ((float) $r['due'] >= 0 || $r['status'] === 'cancelled' || in_array($r['status'], ['requested', 'received'], true)) {
            return 0.0;
        }
        $busy = (float) App::db()->value("SELECT COALESCE(SUM(amount), 0) FROM rt_payments WHERE tenant_id = {T} AND return_id = ? AND status IN ('waiting', 'done')", [(int) $r['id']]);
        return round(max(0.0, -(float) $r['due'] - $busy), 2);
    }

    /** Αρχική πληρωμή στο τερματικό για την παραγγελία της επιστροφής (για σύνδεση του πιστωτικού με την απόδειξη του Wrapp). */
    public static function posInvoiceFor(array $r): ?string
    {
        if (empty($r['findoc'])) {
            return null;
        }
        $v = App::db()->value("SELECT provider_ref FROM rt_payments WHERE tenant_id = {T} AND findoc = ? AND method = 'pos' AND status = 'done' ORDER BY id DESC LIMIT 1", [(int) $r['findoc']]);
        return $v ? (string) $v : null;
    }

    // ------------------------------------------------------------------ νέα είσπραξη

    /**
     * $in: method, amount, title, return_id, findoc, name, email, phone, device, reference, code (gift card), minutes (λήξη συνδέσμου)
     * @return array{ok:bool, error?:string, id?:int, status?:string, url?:string, msg?:string}
     */
    public static function create(array $in): array
    {
        $method = (string) ($in['method'] ?? '');
        $m = self::methods()[$method] ?? null;
        if (!$m) {
            return ['ok' => false, 'error' => 'Επιλέξτε τρόπο είσπραξης.'];
        }
        if (!$m['ready']) {
            return ['ok' => false, 'error' => $m['label'] . ': δεν έχει ρυθμιστεί ο πάροχος (Ρυθμίσεις επιστροφών → Πάροχοι).'];
        }
        $amount = round((float) str_replace(',', '.', (string) ($in['amount'] ?? 0)), 2);
        if ($amount <= 0) {
            return ['ok' => false, 'error' => 'Το ποσό πρέπει να είναι μεγαλύτερο από 0.'];
        }
        $s = static fn(string $k, int $n = 120) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $n);
        $r = !empty($in['return_id']) ? Returns::get((int) $in['return_id']) : null;
        if (!empty($in['return_id']) && !$r) {
            return ['ok' => false, 'error' => 'Η επιστροφή δεν βρέθηκε.'];
        }
        if ($r) {
            $owed = self::owed($r);
            if ($amount > $owed + 0.001) {
                return ['ok' => false, 'error' => $owed > 0 ? 'Ο πελάτης χρωστά ' . money($owed) . '.' : 'Ο πελάτης δεν χρωστά τίποτα σε αυτή την επιστροφή.'];
            }
        }
        $title = $s('title', 200) ?: ($r ? 'Διαφορά αλλαγής ' . $r['code'] : 'Είσπραξη');
        $email = $s('email', 160) ?: (string) ($r['email'] ?? '');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Μη έγκυρο email.'];
        }
        $details = [];
        if ($method === 'pos') {
            $p = Refunds::provider('wrapp');
            $dev = $s('device', 60);
            if ($dev === '' || !in_array($dev, array_column($p['devices'], 'id'), true)) {
                return ['ok' => false, 'error' => 'Επιλέξτε τερματικό POS.'];
            }
            $details = ['device' => $dev, 'device_name' => (string) (array_column($p['devices'], 'name', 'id')[$dev] ?? '')];
        }
        $card = null;
        if ($method === 'giftcard') {
            $card = GiftCards::find($s('code', 40));
            if (!$card) {
                return ['ok' => false, 'error' => 'Η gift card δεν βρέθηκε.'];
            }
            if ($card['status'] === 'blocked') {
                return ['ok' => false, 'error' => 'Η gift card είναι μπλοκαρισμένη.'];
            }
            if ((float) $card['balance'] + 0.001 < $amount) {
                return ['ok' => false, 'error' => 'Το υπόλοιπο της gift card είναι ' . money($card['balance']) . '.'];
            }
        }
        $db = App::db();
        $id = $db->insert('rt_payments', ['return_id' => $r['id'] ?? null, 'findoc' => $r['findoc'] ?? (!empty($in['findoc']) ? (int) $in['findoc'] : null), 'method' => $method,
            'amount' => $amount, 'title' => $title, 'status' => 'waiting', 'token' => bin2hex(random_bytes(16)),
            'customer_name' => $s('name', 100) ?: ($r['customer_name'] ?? null), 'email' => $email ?: null, 'phone' => $s('phone', 40) ?: ($r['phone'] ?? null),
            'reference' => $s('reference') ?: null, 'details' => json_encode($details, JSON_UNESCAPED_UNICODE), 'created_by' => Auth::id(), 'created_at' => now()]);
        $code = self::code($id);
        if ($r) {
            Returns::log((int) $r['id'], 'payment.added', 'Είσπραξη ' . $m['label'] . ' ' . money($amount));
        }
        Audit::log('returns.payment', $code, ['method' => $method, 'amount' => $amount, 'return' => $r['code'] ?? null], 'Είσπραξη ' . $code . ': ' . $m['label'] . ' ' . money($amount), 'info', 'returns');
        $key = 'softify-' . Tenant::id() . '-pay-' . $id;
        $c = ['name' => $s('name', 100) ?: ($r['customer_name'] ?? ''), 'email' => $email, 'phone' => $s('phone', 40) ?: ($r['phone'] ?? '')];
        try {
            switch ($method) {
                case 'cash':
                case 'card':
                    return self::done($id, ['ref' => $s('reference')]) + ['id' => $id];
                case 'giftcard':
                    $card = GiftCards::move((int) $card['id'], 'redeem', $amount, $code, $title);
                    return self::done($id, ['ref' => $card['code'] . ' · υπόλοιπο ' . money($card['balance'])]) + ['id' => $id];
                case 'pos':
                    $out = Wrapp::charge(Refunds::provider('wrapp'), $details['device'], $amount, $title, $key, $c);
                    $db->update('rt_payments', ['provider_ref' => $out['invoice']], 'id = ?', [$id]);
                    return $out['status'] === 'done' ? self::done($id, $out) + ['id' => $id]
                        : ['ok' => true, 'id' => $id, 'status' => 'waiting', 'msg' => 'Στάλθηκε στο τερματικό ' . $details['device_name'] . '· ο πελάτης βάζει την κάρτα.'];
                case 'viva':
                case 'iris':
                    $out = Providers::vivaOrder(Refunds::provider('viva'), $amount, $title, $code, $c, $method === 'iris', max(0, (int) ($in['minutes'] ?? 0)));
                    break;
                case 'paypal':
                    $tok = (string) $db->value('SELECT token FROM rt_payments WHERE tenant_id = {T} AND id = ?', [$id]);
                    $out = Providers::paypalOrder(Refunds::provider('paypal'), $amount, $title, $code, self::publicUrl('paypal/' . $tok), self::publicUrl('paypal/' . $tok . '?cancel=1'), $key);
                    break;
                default:
                    throw new ProviderException('Άγνωστος τρόπος.');
            }
        } catch (ProviderException | \RuntimeException $e) {
            self::fail($id, $e->getMessage());
            return ['ok' => false, 'id' => $id, 'error' => $e->getMessage()];
        }
        $db->update('rt_payments', ['provider_ref' => $out['id'], 'url' => $out['url']], 'id = ?', [$id]);
        return ['ok' => true, 'id' => $id, 'status' => 'waiting', 'url' => $out['url'], 'msg' => 'Ο σύνδεσμος πληρωμής είναι έτοιμος· στείλτε τον στον πελάτη.'];
    }

    // ------------------------------------------------------------------ αποτέλεσμα

    /** Πληρώθηκε. $out: card / mark / txn / ref */
    public static function done(int $id, array $out = []): array
    {
        $p = self::get($id);
        if (!$p) {
            return ['ok' => false, 'error' => 'Η είσπραξη δεν βρέθηκε.'];
        }
        if ($p['status'] === 'done') {
            return ['ok' => true, 'status' => 'done'];
        }
        $d = json_decode((string) $p['details'], true) ?: [];
        foreach (['card', 'mark', 'url', 'method'] as $k) {
            if (!empty($out[$k])) {
                $d[$k === 'url' ? 'receipt' : $k] = (string) $out[$k];
            }
        }
        $ref = trim((string) ($out['ref'] ?? '')) ?: trim((string) ($out['card'] ?? '') . ' ' . (string) ($out['mark'] ?? ''));
        App::db()->update('rt_payments', ['status' => 'done', 'txn' => isset($out['txn']) && $out['txn'] !== '' ? mb_substr((string) $out['txn'], 0, 120) : $p['txn'],
            'reference' => $ref !== '' ? mb_substr($ref, 0, 120) : $p['reference'], 'details' => json_encode($d, JSON_UNESCAPED_UNICODE),
            'done_at' => now(), 'done_by' => Auth::id(), 'error' => null], 'id = ?', [$id]);
        $label = self::label($p['method']);
        if ($p['return_id']) {
            Returns::log((int) $p['return_id'], 'payment.done', 'Πληρώθηκε: ' . $label . ' ' . money($p['amount']) . ($ref !== '' ? ' · ' . $ref : ''));
            Returns::touch((int) $p['return_id']);
        }
        Audit::log('returns.payment_done', self::code($id), ['method' => $p['method'], 'amount' => (float) $p['amount']], 'Πληρώθηκε ' . money($p['amount']) . ' (' . $label . ')', 'info', 'returns');
        event('returns.payment', self::code($id), ['id' => $id, 'status' => 'done']);
        return ['ok' => true, 'status' => 'done', 'msg' => 'Πληρώθηκε ' . money($p['amount']) . ' (' . $label . ').'];
    }

    public static function fail(int $id, string $error): void
    {
        $p = self::get($id);
        if (!$p || $p['status'] !== 'waiting') {
            return;
        }
        App::db()->update('rt_payments', ['status' => 'failed', 'error' => mb_substr($error, 0, 500)], 'id = ?', [$id]);
        if ($p['return_id']) {
            Returns::log((int) $p['return_id'], 'payment.failed', self::label($p['method']) . ': ' . $error);
        }
        event('returns.payment', self::code($id), ['id' => $id, 'status' => 'failed']);
    }

    /** Έλεγχος στον πάροχο (κουμπί «Έλεγχος», σελίδα επιστροφής PayPal, webhook). */
    public static function poll(int $id): array
    {
        $p = self::get($id) ?? throw new \RuntimeException('Η είσπραξη δεν βρέθηκε.');
        if ($p['status'] !== 'waiting' || !$p['provider_ref']) {
            return ['ok' => true, 'status' => $p['status']];
        }
        try {
            switch ($p['method']) {
                case 'pos':
                    $out = Wrapp::status(Refunds::provider('wrapp') ?? throw new ProviderException('Το Wrapp δεν έχει ρυθμιστεί.'), (string) $p['provider_ref']);
                    if ($out['status'] === 'cancelled') {
                        self::fail($id, 'Η απόδειξη ακυρώθηκε στο Wrapp.');
                        return ['ok' => false, 'status' => 'failed', 'error' => 'Η απόδειξη ακυρώθηκε στο Wrapp.'];
                    }
                    break;
                case 'viva':
                case 'iris':
                    $out = Providers::vivaPaid(Refunds::provider('viva') ?? throw new ProviderException('Η Viva δεν έχει ρυθμιστεί.'), (string) $p['provider_ref']);
                    break;
                case 'paypal':
                    $out = Providers::paypalPaid(Refunds::provider('paypal') ?? throw new ProviderException('Το PayPal δεν έχει ρυθμιστεί.'), (string) $p['provider_ref'], 'softify-' . Tenant::id() . '-pay-' . $id);
                    break;
                default:
                    return ['ok' => true, 'status' => $p['status']];
            }
        } catch (ProviderException $e) {
            return ['ok' => false, 'status' => 'waiting', 'error' => $e->getMessage()];
        }
        if ($out['status'] === 'done') {
            if (isset($out['amount']) && $out['amount'] > 0 && abs($out['amount'] - (float) $p['amount']) > 0.01 && abs($out['amount'] / 100 - (float) $p['amount']) > 0.01) {
                App::db()->update('rt_payments', ['error' => 'Προσοχή: ο πάροχος δείχνει ποσό ' . money($out['amount'])], 'id = ?', [$id]);
            }
            return self::done($id, $out);
        }
        if ($out['status'] === 'failed') {
            self::fail($id, 'Η πληρωμή απέτυχε στον πάροχο.');
            return ['ok' => false, 'status' => 'failed', 'error' => 'Η πληρωμή απέτυχε.'];
        }
        return ['ok' => true, 'status' => 'waiting', 'msg' => 'Δεν έχει πληρωθεί ακόμη.'];
    }

    /** Ακύρωση είσπραξης που περιμένει (στο τερματικό: ακύρωση της συναλλαγής, όπου το επιτρέπει ο πάροχος). */
    public static function cancel(int $id): ?string
    {
        $p = self::get($id) ?? throw new \RuntimeException('Η είσπραξη δεν βρέθηκε.');
        if (!in_array($p['status'], ['waiting', 'failed'], true)) {
            return 'Δεν ακυρώνεται: η είσπραξη έχει ολοκληρωθεί.';
        }
        $note = null;
        if ($p['method'] === 'pos' && $p['status'] === 'waiting' && $p['provider_ref'] && ($w = Refunds::provider('wrapp'))) {
            try {
                Wrapp::abort($w, (string) $p['provider_ref']);
            } catch (ProviderException $e) {
                $note = 'Το τερματικό: ' . $e->getMessage();
            }
        }
        App::db()->update('rt_payments', ['status' => 'cancelled', 'error' => $note], 'id = ?', [$id]);
        if ($p['return_id']) {
            Returns::log((int) $p['return_id'], 'payment.cancelled', 'Ακυρώθηκε είσπραξη ' . self::label($p['method']) . ' ' . money($p['amount']));
        }
        Audit::log('returns.payment_cancelled', self::code($id), ['amount' => (float) $p['amount']], 'Ακύρωση είσπραξης ' . self::code($id), 'info', 'returns');
        return null;
    }

    // ------------------------------------------------------------------ webhooks / δημόσιες διευθύνσεις

    /** Κλειδί δημόσιων διευθύνσεων της εταιρείας (webhooks, επιστροφή από PayPal): {εταιρεία}.{token} */
    public static function hookKey(): string
    {
        $c = (array) (Settings::get('returns') ?? []);
        $tok = (string) ($c['hooks'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $tok)) {
            $tok = bin2hex(random_bytes(16));
            Settings::set('returns', ['hooks' => $tok] + $c);
            Returns::reset();
            Refunds::reset();
        }
        return Tenant::id() . '.' . $tok;
    }

    /** Έλεγχος κλειδιού και επιλογή εταιρείας. */
    public static function auth(string $key): bool
    {
        if (!preg_match('/^(\d{1,9})\.([a-f0-9]{32})$/', $key, $m) || !($t = Tenant::find((int) $m[1])) || !(int) $t['active']) {
            return false;
        }
        Tenant::set((int) $m[1]);
        Returns::reset();
        Refunds::reset();
        $tok = (string) (((array) (Settings::get('returns') ?? []))['hooks'] ?? '');
        return $tok !== '' && hash_equals($tok, $m[2]) && \App\Core\Modules::on('returns');
    }

    public static function publicUrl(string $path): string
    {
        // Δημόσια διεύθυνση της εφαρμογής (ρυθμίσεις) ή του τρέχοντος αιτήματος
        $base = rtrim((string) (((array) (Settings::get('returns') ?? []))['public_url'] ?? ''), '/');
        if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
            $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
            $base = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
        }
        return $base . '/hooks/returns/' . self::hookKey() . '/' . $path;
    }

    /** Viva: «Transaction Payment Created» (1796) / «Transaction Failed» (1798). Χωρίς υπογραφή: επιβεβαίωση με το API. */
    public static function vivaHook(array $j): string
    {
        $type = (int) ($j['EventTypeId'] ?? 0);
        $order = (string) ($j['EventData']['OrderCode'] ?? '');
        if ($order === '' || !in_array($type, [1796, 1798], true)) {
            return 'ignored';
        }
        $id = (int) App::db()->value("SELECT id FROM rt_payments WHERE tenant_id = {T} AND method IN ('viva', 'iris') AND provider_ref = ? AND status = 'waiting'", [$order]);
        if (!$id) {
            return 'unknown';
        }
        return (string) (self::poll($id)['status'] ?? 'waiting');
    }

    /** Wrapp: issued-invoice (το τερματικό πληρώθηκε) / pos-payment (απέτυχε). */
    public static function wrappHook(string $event, array $j): string
    {
        $inv = (string) ($j['id'] ?? $j['invoice_id'] ?? '');
        if ($inv === '') {
            return 'ignored';
        }
        $db = App::db();
        $pay = (int) $db->value("SELECT id FROM rt_payments WHERE tenant_id = {T} AND method = 'pos' AND provider_ref = ?", [$inv]);
        $ref = (int) $db->value("SELECT id FROM rt_refunds WHERE tenant_id = {T} AND method = 'pos' AND provider_ref = ?", [$inv]);
        if (!$pay && !$ref) {
            return 'unknown';
        }
        if ($event === 'pos-payment') {
            $err = is_array($j['errors'] ?? null) ? implode(' · ', array_map('strval', $j['errors'])) : (string) ($j['errors'] ?? 'Η συναλλαγή δεν ολοκληρώθηκε.');
            $pay ? self::fail($pay, 'Τερματικό: ' . $err) : Refunds::posFailed($ref, $err);
            return 'failed';
        }
        $out = Wrapp::result($j);
        if ($out['status'] !== 'done') {
            return 'waiting';
        }
        $pay ? self::done($pay, $out) : Refunds::posDone($ref, $out);
        return 'done';
    }
}
