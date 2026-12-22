<?php
declare(strict_types=1);

namespace Modules\Returns;

use App\Core\App;
use App\Core\Audit;
use App\Core\Crypto;
use App\Core\Settings;

/** Σελίδες του module «Επιστροφές & αλλαγές». Views: «@returns/…» → modules/returns/views/. */
final class Controller
{
    private static function any(string ...$perms): void
    {
        foreach ($perms ?: ['returns.run', 'returns.refund'] as $p) {
            if (can($p)) {
                return;
            }
        }
        abort(403, 'Δεν έχετε πρόσβαση στις επιστροφές.');
    }

    private static function load(string $id): array
    {
        return Returns::get((int) $id) ?? abort(404, 'Η επιστροφή δεν βρέθηκε.');
    }

    private static function back(int $id, string $hash = ''): never
    {
        redirect('/m/returns/' . $id . $hash);
    }

    // ------------------------------------------------------------------ λίστα

    public function index(): string
    {
        self::any();
        $f = ['tab' => (string) input('tab', 'active'), 'q' => (string) input('q', ''), 'method' => (string) input('method', ''), 'kind' => (string) input('kind', ''),
            'from' => (string) input('from', ''), 'to' => (string) input('to', ''), 'sort' => (string) input('sort', '')];
        return view('@returns/index', ['title' => 'Επιστροφές', 'nav' => 'returns', 'f' => $f, 'rows' => Returns::list($f), 'counts' => Returns::counts(),
            'methods' => Refunds::config()['methods'], 'gc' => can('returns.giftcards') ? GiftCards::stats() : null, 'bank' => can('returns.refund') ? count(Refunds::pendingTransfers()) : 0]);
    }

    public function export(): never
    {
        self::any();
        $f = ['tab' => (string) input('tab', 'all'), 'q' => (string) input('q', ''), 'method' => (string) input('method', ''), 'kind' => (string) input('kind', ''),
            'from' => (string) input('from', ''), 'to' => (string) input('to', '')];
        $rows = Returns::list($f, 20000);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="returns-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Κωδικός', 'Ημερομηνία', 'Είδος', 'Κατάσταση', 'Παραγγελία', 'Πελάτης', 'Τηλέφωνο', 'Τεμάχια', 'Αξία ειδών', 'Αλλαγή', 'Μεταφορικά', 'Κράτηση', 'Προς επιστροφή', 'Επιστράφηκαν', 'Τρόποι', 'SoftOne'], ';');
        foreach ($rows as $r) {
            fputcsv($out, [$r['code'], $r['created_at'], $r['kind'] === 'exchange' ? 'Αλλαγή' : 'Επιστροφή', Returns::STATUSES[$r['status']][0] ?? $r['status'], $r['fincode'], $r['customer_name'], $r['phone'],
                qty($r['pcs']), self::n($r['items_value']), self::n($r['exchange_value']), self::n($r['shipping_refund']), self::n($r['fee']), self::n($r['due']), self::n($r['refunded']),
                implode(', ', array_map([Refunds::class, 'label'], $r['methods'])), $r['erp_doc'] ?: ($r['erp_status'] ?? '')], ';');
        }
        fclose($out);
        exit;
    }

    private static function n(mixed $v): string
    {
        return number_format((float) $v, 2, ',', '');
    }

    // ------------------------------------------------------------------ νέα

    public function create(): string
    {
        $q = trim((string) input('q', ''));
        return view('@returns/new', ['title' => 'Νέα επιστροφή', 'nav' => 'returns', 'q' => $q, 'orders' => $q !== '' ? Returns::findOrders($q) : [], 'cfg' => Returns::config()]);
    }

    public function find(): never
    {
        $rows = Returns::findOrders((string) input('q', ''));
        json_out(['orders' => array_map(static fn($o) => ['findoc' => (int) $o['findoc'], 'fincode' => $o['fincode'], 'customer' => $o['customer_name'], 'phone' => $o['phone'],
            'date' => dt($o['trndate'], 'd/m/Y'), 'executed' => $o['executed_at'] ? dt($o['executed_at'], 'd/m/Y') : null, 'days' => $o['days'], 'late' => $o['late'],
            'payment' => $o['payment_name'], 'total' => $o['total'] !== null ? money($o['total']) : null, 'returns' => (int) $o['returns'], 'voucher' => $o['voucher']], $rows)]);
    }

    public function store(): never
    {
        try {
            $id = Returns::create(['findoc' => (int) input('findoc', 0), 'customer_name' => input('customer_name', ''), 'phone' => input('phone', ''), 'email' => input('email', ''),
                'kind' => input('kind', 'return'), 'tracking' => input('tracking', ''), 'channel' => input('channel', ''), 'note' => input('note', ''), 'received' => (bool) input('received', false)]);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/m/returns/new');
        }
        self::back($id, '#scan');
    }

    // ------------------------------------------------------------------ επιστροφή

    public function show(string $id): string
    {
        self::any();
        $r = self::load($id);
        $lines = Returns::lines((int) $r['id']);
        $variants = [];
        if (Returns::editable($r)) {
            foreach ($lines as $l) {
                $variants[(int) $l['id']] = Returns::variants($l);
            }
        }
        $order = $r['findoc'] ? App::db()->one('SELECT findoc, fincode, trndate, executed_at, payment_name, total, voucher, courier_name, erp_doc FROM orders WHERE tenant_id = {T} AND findoc = ?', [(int) $r['findoc']]) : null;
        $win = Returns::config()['window_days'];
        $days = $order && $order['executed_at'] ? (int) floor((strtotime((string) $r['created_at']) - strtotime((string) $order['executed_at'])) / 86400) : null;
        return view('@returns/show', ['title' => 'Επιστροφή ' . $r['code'], 'nav' => 'returns', 'r' => $r, 'lines' => $lines, 'variants' => $variants, 'order' => $order,
            'late' => $win > 0 && $days !== null && $days > $win, 'days' => $days, 'totals' => Returns::totals($r, $lines), 'refunds' => Refunds::forReturn((int) $r['id']),
            'remaining' => Refunds::remaining($r), 'methods' => Refunds::enabled(), 'suggest' => Refunds::suggest($r['payment_name']), 'txn' => Refunds::orderTxn($r['findoc'] ? (int) $r['findoc'] : null),
            'history' => Returns::history((int) $r['id']), 'cfg' => Returns::config(), 'rcfg' => Refunds::config(),
            'payments' => Payments::forReturn((int) $r['id']), 'owed' => Payments::owed($r), 'payMethods' => Payments::methods(),
            'others' => $r['findoc'] ? App::db()->all("SELECT id, code, status FROM rt_returns WHERE tenant_id = {T} AND findoc = ? AND id <> ? ORDER BY id", [(int) $r['findoc'], (int) $r['id']]) : []]);
    }

    public function scan(string $id): never
    {
        $r = self::load($id);
        try {
            $res = Returns::scan((int) $r['id'], (string) input('code', ''));
        } catch (\RuntimeException $e) {
            $res = ['ok' => false, 'msg' => $e->getMessage()];
        }
        if (is_json_request()) {
            json_out($res + ['lines' => self::linesJson((int) $r['id'])]);
        }
        flash($res['ok'] ? 'success' : 'error', $res['msg']);
        self::back((int) $r['id'], '#scan');
    }

    private static function linesJson(int $id): array
    {
        $r = Returns::get($id);
        $lines = Returns::lines($id);
        $t = Returns::totals($r, $lines);
        return ['qty' => array_map(static fn($l) => (float) $l['qty'], array_column($lines, null, 'id')), 'totals' => ['items' => money($t['items']), 'exchange' => money($t['exchange']),
            'due' => money(abs($t['due'])), 'owes' => $t['due'] < 0, 'pcs' => qty($t['pcs'])]];
    }

    public function saveLines(string $id): never
    {
        $r = self::load($id);
        $errors = Returns::saveLines((int) $r['id'], $_POST);
        if (is_json_request()) {
            json_out(['ok' => !$errors, 'errors' => $errors] + self::linesJson((int) $r['id']));
        }
        if ($errors) {
            flash('error', implode(' · ', $errors));
        } elseif (input('then') === 'inspect') {
            $this->inspect($id);
        } else {
            flash('success', 'Αποθηκεύτηκε.');
        }
        self::back((int) $r['id']);
    }

    public function receive(string $id): never
    {
        $r = self::load($id);
        Returns::receive((int) $r['id']);
        flash('success', 'Το δέμα παραλήφθηκε· κάντε scan τα είδη.');
        self::back((int) $r['id'], '#scan');
    }

    public function inspect(string $id): never
    {
        $r = self::load($id);
        $errors = Returns::inspect((int) $r['id']);
        if ($errors) {
            flash('error', implode(' · ', $errors));
            self::back((int) $r['id']);
        }
        $r = Returns::get((int) $r['id']);
        flash('success', $r['status'] === 'done' ? 'Ο έλεγχος ολοκληρώθηκε· δεν οφείλεται επιστροφή χρημάτων.' : 'Ο έλεγχος ολοκληρώθηκε· προς επιστροφή ' . money($r['due']) . '.');
        if ($r['erp_status'] === 'failed' || $r['erp_status'] === 'uncertain') {
            flash('error', 'SoftOne: ' . $r['erp_error']);
        }
        self::back((int) $r['id'], '#refund');
    }

    public function reopen(string $id): never
    {
        $r = self::load($id);
        $err = Returns::reopen((int) $r['id']);
        flash($err ? 'error' : 'success', $err ?? 'Η επιστροφή άνοιξε ξανά για έλεγχο.');
        self::back((int) $r['id']);
    }

    public function cancel(string $id): never
    {
        $r = self::load($id);
        $err = Returns::cancel((int) $r['id'], trim((string) input('why', '')));
        flash($err ? 'error' : 'success', $err ?? 'Η επιστροφή ακυρώθηκε.');
        self::back((int) $r['id']);
    }

    public function sendErp(string $id): never
    {
        $r = self::load($id);
        $res = Returns::sendErp((int) $r['id']);
        flash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Το πιστωτικό καταχωρήθηκε στο SoftOne.' : 'SoftOne: ' . $res['error']);
        self::back((int) $r['id']);
    }

    public function note(string $id): never
    {
        self::any();
        $r = self::load($id);
        $t = trim((string) input('text', ''));
        if ($t !== '') {
            Returns::log((int) $r['id'], 'note', mb_substr($t, 0, 500));
            Returns::touch((int) $r['id']);
        }
        self::back((int) $r['id'], '#history');
    }

    // ------------------------------------------------------------------ επιστροφή χρημάτων

    public function addRefund(string $id): never
    {
        $r = self::load($id);
        $keys = array_flip(['method', 'amount', 'now', 'reference', 'iban', 'beneficiary', 'bank', 'alias', 'code', 'register', 'email', 'txn', 'manual', 'note']);
        $clean = static fn($a) => array_map(static fn($v) => is_scalar($v) ? (string) $v : '', array_intersect_key((array) $a, $keys));
        // Πολλοί τρόποι: split[n][method, amount, …]· ένας τρόπος: τα πεδία στη ρίζα (API / παλιές φόρμες)
        $rows = isset($_POST['split']) && is_array($_POST['split']) ? array_values(array_map($clean, array_slice($_POST['split'], 0, 12))) : [$clean($_POST)];
        try {
            $res = Refunds::addMany((int) $r['id'], $rows);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        if (is_json_request()) {
            json_out($res);
        }
        if (!$res['ok'] && empty($res['results'])) {
            // Τίποτα δεν καταχωρήθηκε: η φόρμα ξαναγεμίζει όπως ήταν
            flash('error', $res['error']);
            $_SESSION['rt_refund_form'] = ['rows' => $rows, 'row' => $res['row'] ?? null];
            self::back((int) $r['id'], '#refund');
        }
        if (!$res['ok']) {
            flash('error', $res['error']);
        }
        $done = array_filter($res['results'], static fn($x) => $x['ok']);
        if ($done) {
            flash('success', count($res['results']) === 1 && $res['ok'] ? ($res['results'][0]['msg'] ?? (($res['results'][0]['status'] ?? '') === 'done' ? 'Η επιστροφή χρημάτων καταχωρήθηκε.' : 'Καταχωρήθηκε· σε αναμονή μέχρι να ολοκληρωθεί.'))
                : 'Καταχωρήθηκαν ' . count($done) . ' τρόποι: ' . implode(' · ', array_map(static fn($x) => $x['label'] . ' ' . (($x['status'] ?? '') === 'done' ? '✓' : '(σε αναμονή)'), $done)) . (($gc = implode(' · ', array_column(array_filter($done, static fn($x) => isset($x['giftcard'])), 'msg'))) !== '' ? ' · ' . $gc : ''));
        }
        self::back((int) $r['id'], '#refund');
    }
    public function refundAction(string $id, string $rid): never
    {
        $r = self::load($id);
        $f = Refunds::get((int) $rid);
        if (!$f || (int) $f['return_id'] !== (int) $r['id']) {
            abort(404, 'Η επιστροφή χρημάτων δεν βρέθηκε.');
        }
        $do = (string) input('do', '');
        try {
            switch ($do) {
                case 'complete':
                    Refunds::complete((int) $rid, (string) input('reference', ''));
                    flash('success', 'Σημειώθηκε ως ολοκληρωμένη.');
                    break;
                case 'approve':
                    $res = Refunds::approve((int) $rid);
                    flash($res['ok'] ? 'success' : 'error', $res['ok'] ? ($res['msg'] ?? 'Εγκρίθηκε.') : $res['error']);
                    break;
                case 'retry':
                    $res = Refunds::execute((int) $rid);
                    flash($res['ok'] ? 'success' : 'error', $res['ok'] ? ($res['msg'] ?? 'Έγινε.') : $res['error']);
                    break;
                case 'check':
                    $res = Refunds::poll((int) $rid);
                    flash($res['ok'] ? 'success' : 'error', $res['ok'] ? ($res['msg'] ?? 'Ενημερώθηκε.') : $res['error']);
                    break;
                case 'not_done':
                    Refunds::notDone((int) $rid);
                    flash('success', 'Σημειώθηκε ότι δεν έγινε· μπορείτε να τη στείλετε ξανά ή να την ακυρώσετε.');
                    break;
                case 'cancel':
                    $err = Refunds::cancel((int) $rid, trim((string) input('why', '')));
                    flash($err ? 'error' : 'success', $err ?? 'Ακυρώθηκε.');
                    break;
                default:
                    flash('error', 'Άγνωστη ενέργεια.');
            }
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        self::back((int) $r['id'], '#refund');
    }

    // ------------------------------------------------------------------ εισπράξεις

    public function payments(): string
    {
        $f = ['status' => (string) input('status', ''), 'method' => (string) input('method', ''), 'q' => trim((string) input('q', ''))];
        $w = Refunds::provider('wrapp');
        return view('@returns/payments', ['title' => 'Εισπράξεις', 'nav' => 'payments', 'list' => Payments::list($f), 'f' => $f, 'stats' => Payments::stats(),
            'methods' => Payments::methods(), 'devices' => $w['devices'] ?? [], 'new' => (int) input('new', 0)]);
    }

    /** Νέα είσπραξη (από τη σελίδα Εισπράξεις ή από επιστροφή με αλλαγή). */
    public function paymentStore(): never
    {
        $in = array_map(static fn($v) => is_scalar($v) ? (string) $v : '', array_intersect_key($_POST, array_flip(['method', 'amount', 'title', 'return_id', 'name', 'email', 'phone', 'device', 'reference', 'code', 'minutes'])));
        try {
            $res = Payments::create($in);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        if (is_json_request()) {
            json_out($res);
        }
        flash($res['ok'] ? 'success' : 'error', $res['ok'] ? ($res['msg'] ?? 'Καταχωρήθηκε.') : $res['error']);
        if (!$res['ok'] && empty($res['id'])) {
            $_SESSION['rt_pay_form'] = array_diff_key($in, ['code' => 1]);
        }
        $rid = (int) ($in['return_id'] ?? 0);
        redirect($rid ? '/m/returns/' . $rid . '#pay' : '/m/returns/payments' . (!empty($res['id']) ? '?new=' . (int) $res['id'] : ''));
    }

    public function paymentAction(string $pid): never
    {
        $p = Payments::get((int) $pid) ?? abort(404, 'Η είσπραξη δεν βρέθηκε.');
        $do = (string) input('do', '');
        try {
            $res = match ($do) {
                'check' => Payments::poll((int) $pid),
                'cancel' => ($e = Payments::cancel((int) $pid)) ? ['ok' => false, 'error' => $e] : ['ok' => true, 'msg' => 'Ακυρώθηκε.'],
                // Ο πελάτης πλήρωσε αλλά δεν ήρθε ειδοποίηση (π.χ. επιβεβαίωση από το site του παρόχου): χειροκίνητα
                'done' => $p['status'] === 'waiting' || $p['status'] === 'failed'
                    ? Payments::done((int) $pid, ['ref' => mb_substr(trim((string) input('reference', '')), 0, 120) ?: 'Χειροκίνητη επιβεβαίωση'])
                    : ['ok' => false, 'error' => 'Η είσπραξη δεν περιμένει πληρωμή.'],
                default => ['ok' => false, 'error' => 'Άγνωστη ενέργεια.'],
            };
        } catch (\RuntimeException $e) {
            $res = ['ok' => false, 'error' => $e->getMessage()];
        }
        if (is_json_request()) {
            json_out($res + ['status' => Payments::get((int) $pid)['status'] ?? null]);
        }
        flash($res['ok'] ? 'success' : 'error', $res['ok'] ? ($res['msg'] ?? 'Ενημερώθηκε.') : $res['error']);
        redirect($p['return_id'] ? '/m/returns/' . (int) $p['return_id'] . '#pay' : '/m/returns/payments');
    }

    /** Ρυθμίσεις: τερματικά από το Wrapp. */
    public function wrappDevices(): never
    {
        $p = Refunds::provider('wrapp');
        if (!$p) {
            flash('error', 'Συμπληρώστε και αποθηκεύστε πρώτα το API key, τον χρήστη και το περιβάλλον του Wrapp.');
            redirect('/m/returns/setup#providers');
        }
        try {
            $list = Wrapp::devices($p);
        } catch (ProviderException $e) {
            flash('error', $e->getMessage());
            redirect('/m/returns/setup#providers');
        }
        $c = (array) (Settings::get('returns') ?? []);
        $c['refunds']['providers']['wrapp']['devices'] = $list;
        Settings::set('returns', $c);
        Returns::reset();
        Refunds::reset();
        flash('success', count($list) ? 'Βρέθηκαν ' . count($list) . ' τερματικά.' : 'Δεν υπάρχουν τερματικά στο Wrapp· προσθέστε τα στον λογαριασμό Wrapp.');
        redirect('/m/returns/setup#providers');
    }

    // ------------------------------------------------------------------ δημόσιες διευθύνσεις παρόχων

    /** Viva: επαλήθευση webhook (GET) με το κλειδί του λογαριασμού. */
    public function vivaVerify(string $key): never
    {
        if (!Payments::auth($key) || !($p = Refunds::provider('viva'))) {
            abort(404);
        }
        try {
            json_out(['Key' => Providers::vivaHookKey($p)]);
        } catch (ProviderException) {
            abort(502);
        }
    }

    public function vivaHook(string $key): never
    {
        if (!Payments::auth($key)) {
            abort(404);
        }
        $j = json_decode((string) file_get_contents('php://input'), true);
        json_out(['ok' => true, 'result' => is_array($j) ? Payments::vivaHook($j) : 'ignored']);
    }

    /** Wrapp: issued-invoice / pos-payment, με υπογραφή X-Webhook-Secret (HMAC-SHA256 του σώματος με το API key). */
    public function wrappHook(string $key): never
    {
        if (!Payments::auth($key) || !($p = Refunds::provider('wrapp'))) {
            abort(404);
        }
        $raw = (string) file_get_contents('php://input');
        if (!Wrapp::verify($p, $raw, (string) ($_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? ''))) {
            Audit::log('returns.hook_denied', 'wrapp', [], 'Webhook Wrapp με λάθος υπογραφή', 'security', 'returns');
            abort(401);
        }
        $j = json_decode($raw, true);
        json_out(['ok' => true, 'result' => is_array($j) ? Payments::wrappHook((string) ($_SERVER['HTTP_EVENT_TYPE'] ?? ''), $j) : 'ignored']);
    }

    /** PayPal: ο πελάτης επιστρέφει μετά την έγκριση → ολοκλήρωση πληρωμής (capture) και απλή σελίδα αποτελέσματος. */
    public function paypalReturn(string $key, string $token): never
    {
        if (!Payments::auth($key) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            abort(404);
        }
        $id = (int) App::db()->value("SELECT id FROM rt_payments WHERE tenant_id = {T} AND method = 'paypal' AND token = ?", [$token]);
        if (!$id) {
            abort(404);
        }
        $status = Payments::get($id)['status'];
        if (!input('cancel') && $status === 'waiting') {
            $status = (string) (Payments::poll($id)['status'] ?? 'waiting');
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        [$t, $m] = match (true) {
            $status === 'done' => ['Ευχαριστούμε!', 'Η πληρωμή ολοκληρώθηκε.'],
            (bool) input('cancel') => ['Η πληρωμή ακυρώθηκε', 'Δεν χρεωθήκατε. Μπορείτε να ανοίξετε ξανά τον σύνδεσμο που λάβατε.'],
            $status === 'failed' => ['Η πληρωμή δεν ολοκληρώθηκε', 'Επικοινωνήστε με το κατάστημα.'],
            default => ['Η πληρωμή είναι σε επεξεργασία', 'Θα ενημερωθείτε μόλις ολοκληρωθεί.'],
        };
        echo '<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($t) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;background:#f5f6f8;color:#1d2433}main{background:#fff;padding:32px 28px;border-radius:16px;max-width:420px;text-align:center;box-shadow:0 6px 24px rgba(0,0,0,.08)}h1{font-size:22px;margin:0 0 8px}</style>'
            . '</head><body><main><h1>' . e($t) . '</h1><p>' . e($m) . '</p></main></body></html>';
        exit;
    }

    public function bankCsv(): never
    {
        $rows = Refunds::pendingTransfers();
        Audit::log('returns.bank_export', null, ['n' => count($rows)], 'Εξαγωγή εκκρεμών μεταφορών επιστροφών (' . count($rows) . ')', 'info', 'returns');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="refund-transfers-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Επιστροφή', 'Τρόπος', 'Δικαιούχος', 'IBAN / IRIS', 'Τράπεζα', 'Ποσό', 'Αιτιολογία', 'Παραγγελία', 'Πελάτης', 'Ημερομηνία'], ';');
        foreach ($rows as $x) {
            fputcsv($out, [$x['code'], Refunds::label($x['method']), $x['d']['beneficiary'] ?? '', $x['method'] === 'bank' ? Refunds::ibanFormat((string) ($x['d']['iban'] ?? '')) : ($x['d']['alias'] ?? ''),
                $x['d']['bank'] ?? '', self::n($x['amount']), 'Επιστροφή ' . $x['code'] . ($x['fincode'] ? ' παρ. ' . $x['fincode'] : ''), $x['fincode'], $x['customer_name'], dt($x['created_at'], 'd/m/Y')], ';');
        }
        fclose($out);
        exit;
    }

    // ------------------------------------------------------------------ κλείσιμο ταμείου

    private static function closeDay(): string
    {
        $d = (string) input('day', '');
        return Closing::valid($d) && $d <= date('Y-m-d') ? $d : date('Y-m-d');
    }

    public function cashClose(): string
    {
        $day = self::closeDay();
        $d = Closing::day($day);
        $c = Closing::get($day);
        $form = $_SESSION['rt_close_form'] ?? [];
        unset($_SESSION['rt_close_form']);
        return view('@returns/close', ['title' => 'Κλείσιμο ταμείου', 'nav' => 'cashclose', 'day' => $day, 'd' => $d, 'c' => $c,
            'opening' => $c ? (float) $c['opening'] : Closing::opening($day), 'drift' => $c ? Closing::drift($c, $d) : null, 'recent' => Closing::recent(), 'form' => $form]);
    }

    public function cashCloseStore(): never
    {
        $day = self::closeDay();
        if (input('do') === 'reopen') {
            if (!can('returns.manage')) {
                abort(403);
            }
            $res = Closing::reopen($day, (string) input('why', ''));
            flash($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Η ημέρα άνοιξε ξανά.' : $res['error']);
            redirect('/m/returns/close?day=' . $day);
        }
        $in = ['opening' => input('opening'), 'counted' => input('counted'), 'deposit' => input('deposit'), 'note' => (string) input('note', ''),
            'devices' => array_map(static fn($v) => is_scalar($v) ? (string) $v : '', (array) ($_POST['devices'] ?? []))];
        $res = Closing::close($day, $in);
        if (!$res['ok']) {
            $_SESSION['rt_close_form'] = $in;
            flash('error', $res['error']);
        } else {
            flash('success', 'Το ταμείο της ' . date('d/m/Y', (int) strtotime($day)) . ' έκλεισε.');
        }
        redirect('/m/returns/close?day=' . $day);
    }

    public function cashCloseCsv(): never
    {
        $day = self::closeDay();
        $d = Closing::day($day);
        $c = Closing::get($day);
        Audit::log('returns.cash_export', $day, ['n' => $d['totals']['n']], 'Εξαγωγή κινήσεων ταμείου ' . date('d/m/Y', (int) strtotime($day)), 'info', 'returns');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="cash-' . $day . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Ώρα', 'Κίνηση', 'Κωδικός', 'Τρόπος', 'Ομάδα', 'Είσπραξη', 'Επιστροφή', 'Χρήστης', 'Τερματικό', 'Κάρτα', 'ΜΑΡΚ', 'Αναφορά', 'Επιστροφή #', 'Πελάτης / αιτιολογία'], ';');
        foreach ($d['moves'] as $m) {
            fputcsv($out, [dt($m['at'], 'H:i'), $m['dir'] === 'in' ? 'Είσπραξη' : 'Επιστροφή χρημάτων', $m['code'], $m['label'], Closing::CHANNELS[$m['channel']][0],
                $m['dir'] === 'in' ? self::n($m['amount']) : '', $m['dir'] === 'out' ? self::n($m['amount']) : '', $m['user'], $m['device'], $m['card'], $m['mark'], $m['ref'], $m['return'], $m['who']], ';');
        }
        fputcsv($out, [], ';');
        foreach ($d['channels'] as $ch) {
            if ($ch['n']) {
                fputcsv($out, ['', 'Σύνολο', '', $ch['label'], '', self::n($ch['in']), self::n($ch['out'])], ';');
            }
        }
        fputcsv($out, ['', 'Σύνολο ημέρας', '', '', '', self::n($d['totals']['in']), self::n($d['totals']['out'])], ';');
        if ($c && $c['status'] === 'closed') {
            fputcsv($out, [], ';');
            foreach (['Μετρητά αρχής' => 'opening', 'Αναμενόμενα μετρητά' => 'cash_expected', 'Καταμετρήθηκαν' => 'cash_counted', 'Διαφορά' => 'cash_diff', 'Κατάθεση' => 'deposit', 'Μένουν στο ταμείο' => 'carry'] as $l => $k) {
                fputcsv($out, ['', $l, '', '', '', self::n($c[$k])], ';');
            }
        }
        fclose($out);
        exit;
    }

    // ------------------------------------------------------------------ αναφορές
    public function reports(): string
    {
        self::any();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) input('to', '')) ? (string) input('to') : date('Y-m-d');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) input('from', '')) ? (string) input('from') : date('Y-m-d', strtotime($to . ' -29 days'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        return view('@returns/reports', ['title' => 'Αναφορές επιστροφών', 'nav' => 'returns', 'from' => $from, 'to' => $to, 'rep' => Returns::report($from, $to), 'cfg' => Returns::config()]);
    }

    // ------------------------------------------------------------------ gift cards

    public function giftcards(): string
    {
        $f = ['q' => (string) input('q', ''), 'state' => (string) input('state', 'active')];
        return view('@returns/giftcards', ['title' => 'Gift cards', 'nav' => 'giftcards', 'f' => $f, 'rows' => GiftCards::list($f), 'stats' => GiftCards::stats(), 'gcfg' => Refunds::config()['giftcard']]);
    }

    public function giftcardIssue(): never
    {
        try {
            $c = GiftCards::issue(round((float) str_replace(',', '.', (string) input('amount', '0')), 2), ['customer_name' => input('customer_name', ''), 'email' => input('email', ''),
                'phone' => input('phone', ''), 'note' => input('note', ''), 'source' => 'manual', 'months' => input('months', '') !== '' ? (int) input('months') : null]);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect('/m/returns/giftcards');
        }
        flash('success', 'Εκδόθηκε η gift card ' . $c['code'] . ' · ' . money($c['balance']) . '.');
        redirect('/m/returns/giftcards/' . (int) $c['id']);
    }

    public function giftcardLookup(): never
    {
        self::any('returns.giftcards', 'returns.refund');
        $c = GiftCards::find((string) input('code', ''));
        json_out($c ? ['found' => true, 'code' => $c['code'], 'balance' => money($c['balance']), 'state' => $c['state'], 'customer' => $c['customer_name'],
            'expires' => $c['expires_at'] ? dt($c['expires_at'], 'd/m/Y') : null] : ['found' => false]);
    }

    public function giftcard(string $id): string
    {
        $c = GiftCards::get((int) $id) ?? abort(404, 'Η gift card δεν βρέθηκε.');
        $refunds = App::db()->all('SELECT f.amount, f.bonus, f.done_at, r.id, r.code FROM rt_refunds f JOIN rt_returns r ON r.tenant_id = {T} AND r.id = f.return_id
            WHERE f.tenant_id = {T} AND f.giftcard_id = ? ORDER BY f.id DESC', [(int) $c['id']]);
        return view('@returns/giftcard', ['title' => 'Gift card ' . $c['code'], 'nav' => 'giftcards', 'c' => $c, 'moves' => GiftCards::moves((int) $c['id']), 'refunds' => $refunds]);
    }

    public function giftcardMove(string $id): never
    {
        $c = GiftCards::get((int) $id) ?? abort(404, 'Η gift card δεν βρέθηκε.');
        $do = (string) input('do', '');
        try {
            if ($do === 'block' || $do === 'unblock') {
                GiftCards::setStatus((int) $c['id'], $do === 'block');
                flash('success', $do === 'block' ? 'Η κάρτα μπλοκαρίστηκε.' : 'Η κάρτα ενεργοποιήθηκε.');
            } else {
                $amount = round((float) str_replace(',', '.', (string) input('amount', '0')), 2);
                if ($do === 'adjust' && input('sign') === '-') {
                    $amount = -$amount;
                }
                $n = GiftCards::move((int) $c['id'], $do, $amount, trim((string) input('ref', '')) ?: null, trim((string) input('note', '')) ?: null);
                flash('success', GiftCards::MOVES[$do] . ' · νέο υπόλοιπο ' . money($n['balance']) . '.');
            }
        } catch (\Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('/m/returns/giftcards/' . (int) $c['id']);
    }

    // ------------------------------------------------------------------ ρυθμίσεις

    public function setup(): string
    {
        $raw = (array) (Settings::get('returns') ?? []);
        return view('@returns/setup', ['title' => 'Ρυθμίσεις επιστροφών', 'nav' => 'settings', 'cfg' => Returns::config(), 'rcfg' => Refunds::config(), 'raw' => $raw]);
    }

    public function saveSetup(): never
    {
        self::storeSetup($_POST);
        flash('success', 'Οι ρυθμίσεις επιστροφών αποθηκεύτηκαν.');
        redirect('/m/returns/setup' . (($t = (string) ($_POST['tab'] ?? '')) !== '' && preg_match('/^[a-z]+$/', $t) ? '#' . $t : ''));
    }

    /** Αποθήκευση ρυθμίσεων από τη φόρμα· τα μυστικά κρυπτογραφούνται, κενό = κρατά το υπάρχον, δεν γράφονται στο audit. */
    public static function storeSetup(array $p): void
    {
        $old = (array) (Settings::get('returns') ?? []);
        $oldRef = (array) ($old['refunds'] ?? []);
        $num = static fn($k, $def = 0) => round(max(0.0, (float) str_replace(',', '.', (string) ($p[$k] ?? $def))), 2);
        $reasons = [];
        foreach ((array) ($p['reasons'] ?? []) as $r) {
            $label = trim((string) ($r['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $code = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($r['code'] ?? ''))) ?: 'r' . substr(md5($label), 0, 6);
            $reasons[] = ['code' => $code, 'label' => mb_substr($label, 0, 60), 'fault' => ($r['fault'] ?? '') === 'shop' ? 'shop' : 'customer'];
        }
        $on = [];
        $labels = [];
        foreach ((array) ($p['m'] ?? []) as $k => $m) {
            $k = (string) $k;
            $on[$k] = !empty($m['on']);
            if (($l = trim((string) ($m['label'] ?? ''))) !== '' && isset(Refunds::METHODS[$k]) && $l !== Refunds::METHODS[$k][0]) {
                $labels[$k] = mb_substr($l, 0, 40);
            }
        }
        $custom = [];
        foreach ((array) ($p['custom'] ?? []) as $m) {
            $label = trim((string) ($m['label'] ?? ''));
            if ($label !== '') {
                $custom[] = ['code' => preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($m['code'] ?? ''))) ?: (substr(trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_'), 0, 20) ?: substr(md5($label), 0, 6)), 'label' => mb_substr($label, 0, 40),
                    'desc' => mb_substr(trim((string) ($m['desc'] ?? '')), 0, 120), 'transfer' => !empty($m['transfer'])];
            }
        }
        $map = [];
        foreach ((array) ($p['map'] ?? []) as $m) {
            if (trim((string) ($m['match'] ?? '')) !== '' && (string) ($m['method'] ?? '') !== '') {
                $map[] = ['match' => mb_substr(trim((string) $m['match']), 0, 60), 'method' => (string) $m['method']];
            }
        }
        $providers = [];
        foreach (Refunds::PROVIDERS as $k => [$label, $fields]) {
            $in = (array) (((array) ($p['prov'] ?? []))[$k] ?? []);
            $prev = (array) (((array) ($oldRef['providers'] ?? []))[$k] ?? []);
            $providers[$k] = ['mode' => in_array($in['mode'] ?? '', ['off', 'sandbox', 'live'], true) ? $in['mode'] : 'off'];
            foreach (array_keys($fields) as $f) {
                $v = trim((string) ($in[$f] ?? ''));
                if (in_array($f, Refunds::SECRETS, true)) {
                    // Μυστικό: κενό = κρατά το υπάρχον · «διαγραφή» = σβήνει
                    $providers[$k][$f] = !empty($in['clear_' . $f]) ? '' : ($v !== '' ? Crypto::encrypt(mb_substr($v, 0, 300)) : (string) ($prev[$f] ?? ''));
                } else {
                    $providers[$k][$f] = mb_substr($v, 0, 120);
                }
            }
            if ($k === 'wrapp') {
                $providers[$k]['devices'] = (array) ($prev['devices'] ?? []);
            }
        }
        $order = array_values(array_filter(explode(',', (string) ($p['order'] ?? '')), static fn($x) => preg_match('/^[a-z0-9_]+$/', $x)));
        $pub = rtrim(trim((string) ($p['public_url'] ?? '')), '/');
        $new = [
            'hooks' => (string) ($old['hooks'] ?? ''),
            'public_url' => preg_match('#^https?://[^\s/]+(/[^\s]*)?$#', $pub) ? mb_substr($pub, 0, 200) : '',
            'window_days' => max(0, min(365, (int) ($p['window_days'] ?? 30))),
            'reasons' => $reasons ?: Returns::DEFAULT_REASONS,
            'fee' => $num('fee'), 'shipping' => $num('shipping'), 'approve_over' => $num('approve_over'), 'cash_max' => $num('cash_max', 500),
            'erp' => ['mode' => in_array($p['erp_mode'] ?? '', ['off', 'manual', 'auto'], true) ? $p['erp_mode'] : 'manual', 'object' => strtoupper(trim((string) ($p['erp_object'] ?? 'SALDOC'))),
                'series' => trim((string) ($p['erp_series'] ?? '')), 'whouse' => trim((string) ($p['erp_whouse'] ?? '')), 'damaged_whouse' => trim((string) ($p['erp_damaged'] ?? ''))],
            'refunds' => ['on' => $on, 'labels' => $labels, 'custom' => $custom, 'order' => $order, 'map' => $map, 'txn_field' => trim((string) ($p['txn_field'] ?? '')),
                'giftcard' => ['prefix' => strtoupper(trim((string) ($p['gc_prefix'] ?? 'GC'))), 'months' => (int) ($p['gc_months'] ?? 24), 'bonus' => (float) str_replace(',', '.', (string) ($p['gc_bonus'] ?? 0))],
                'providers' => $providers],
        ];
        Settings::set('returns', $new);
        Returns::reset();
        $safe = static function (array $c): array {
            foreach ((array) ($c['refunds']['providers'] ?? []) as $k => $pv) {
                foreach (Refunds::SECRETS as $s) {
                    if (isset($pv[$s])) {
                        $c['refunds']['providers'][$k][$s] = $pv[$s] !== '' ? '••••' : '';
                    }
                }
            }
            return $c;
        };
        Audit::settingChanged('returns', $safe($old), $safe($new));
    }

    public function testProvider(): never
    {
        $k = (string) input('provider', '');
        $p = Refunds::provider($k);
        json_out($p ? Providers::test($k, $p) : ['ok' => false, 'message' => 'Συμπληρώστε και αποθηκεύστε πρώτα τα στοιχεία και το περιβάλλον (sandbox / live).']);
    }
}
