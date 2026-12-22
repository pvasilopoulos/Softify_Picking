<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Crypto;
use App\Core\Settings;
use App\Soft1\HttpClient;

/** Ρυθμίσεις: σύνδεση SoftOne, εκτέλεση, λειτουργία. Οι τιμές αποθηκεύονται στη βάση και υπερισχύουν του config.php. */
final class SettingsController
{
    private const SOFT1 = ['url', 'username', 'appId', 'company', 'branch', 'module', 'refid', 'timeout', 'pending_sql', 'purchase_sql', 'api', 'auth'];
    /** Επιλογές οριστικής διαγραφής κλεισμένων παραγγελιών (ημέρες· 0 = ποτέ). */
    public const PURGE_DAYS = [0, 7, 14, 30, 60, 90, 180, 365];

    /** Πόσες κλεισμένες παραγγελίες υπάρχουν σήμερα και πόσες θα σβήνονταν με κάθε επιλογή. @return array<int,int> */
    private static function closedAges(): array
    {
        $out = [0 => (int) App::db()->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'closed'")];
        foreach (array_slice(self::PURGE_DAYS, 1) as $d) {
            $out[$d] = $out[0] ? (int) App::db()->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'closed' AND COALESCE(closed_at, seen_at) < ?", [date('Y-m-d H:i:s', strtotime("-$d days"))]) : 0;
        }
        return $out;
    }

    private const PANES = ['soft1', 'payloads', 'docs', 'stock', 'exec', 'carriers', 'ship', 'm365', 'printing', 'keys', 'items', 'reports', 'general'];

    /** Υπάρχουσα ενότητα: της εφαρμογής, «modules» ή ενότητα ενεργού module. */
    private static function paneOk(string $p): bool
    {
        return in_array($p, self::PANES, true) ? \App\Core\Modules::paneAllowed($p) : ($p === 'modules' || in_array($p, array_column(\App\Core\Modules::panes(), 0), true));
    }

    public function index(): string
    {
        $v = [];
        foreach (self::SOFT1 as $k) {
            $v[$k] = App::config('soft1.' . $k);
        }
        $v['endpoints'] = (array) App::config('soft1.endpoints', []) + ['orders' => '', 'convert' => '', 'print' => '', 'stock' => '', 'image' => '', 'transfer' => '', 'purchases' => '', 'receive' => '', 'orderedit' => '', 'returns' => ''];
        $plan = (new \App\Services\Fifo())->plan()['orders'];
        $cnt = static fn(string $av) => count(array_filter($plan, static fn($o) => $o['av'] === $av));
        $user = user();
        return view('settings/index', [
            'title' => 'Ρυθμίσεις', 'nav' => 'settings', 'v' => $v,
            'ai' => \App\Services\Ai\Ai::config() + ['key_hint' => \App\Services\Ai\Ai::keyHint(), 'spent' => \App\Services\Ai\Ai::spent(), 'usage' => \App\Services\Ai\Ai::usage(),
                'sdk' => \App\Services\Ai\SdkTransport::available(), 'sdk_why' => \App\Services\Ai\SdkTransport::problem(),
                'people' => can('ai.admin') ? self::aiPeople() : []],
            'mode' => App::config('soft1.mode'), 'hasPassword' => (bool) (Settings::get('soft1.password_enc') ?: App::config('soft1.password')),
            'exec' => (array) App::config('soft1.execute'), 'app' => [
                'batch_max' => (int) App::config('app.batch_max', 30), 'totes' => \App\Services\Totes::config(), 'quick_select' => (int) App::config('app.quick_select', 0), 'require_check' => (bool) App::config('app.require_check', false),
                'pick_multi' => (bool) App::config('app.pick_multi', false), 'stock_hold' => (bool) App::config('app.stock_hold', true),
                'sync_seconds' => (int) App::config('app.sync_seconds', 60),
                'live_seconds' => \App\Services\Live::seconds(),
                'late_days' => \App\Controllers\OrdersController::lateDays(),
                'close_max' => \App\Services\OrderSync::closeMax(), 'purge_days' => \App\Services\OrderSync::purgeDays(),
                'closed_ages' => self::closedAges(),
                'voucher_on_execute' => (bool) App::config('app.voucher_on_execute', true), 'print_after' => (string) App::config('app.print_after', 'label'),
                'label_paper' => (string) App::config('app.label_paper', '100x150'), 'ws_detect' => (bool) App::config('app.ws_detect', true), 'ws_autocreate' => (bool) App::config('app.ws_autocreate', true), 'company_name' => (string) App::config('app.company_name', 'MYS'),
                'company_address' => (string) App::config('app.company_address', ''), 'company_phone' => (string) App::config('app.company_phone', ''),
                'convert_mode' => \App\Services\Execute::convertMode(), 'reserve_mode' => \App\Services\Execute::reserveMode(),
                'picklist_group' => (string) App::config('app.picklist_group', 'model'),
                'picklist' => \App\Services\PickList::config(),
                'picklist_preview' => (int) App::db()->value("SELECT MAX(id) FROM batches WHERE tenant_id = {T} AND status = 'open'"),
                'print_doc' => (bool) App::config('app.print_doc', false),
            ],
            'rule' => \App\Services\Fifo::rule(), 'print' => (array) App::config('soft1.print', []),
            'carriers' => \App\Carriers\Carriers::config(),
            'pane' => self::paneOk((string) ($_GET['pane'] ?? '')) ? $_GET['pane'] : 'soft1',
            'stockKpi' => ['orders' => count($plan), 'full' => $cnt('full'), 'partial' => $cnt('partial'), 'none' => $cnt('none')],
            'workstations' => \App\Services\Workstations::all(), 'currentWs' => \App\Services\Workstations::current(),
            'userWs' => !empty($user['workstation_id']) ? App::db()->one('SELECT * FROM workstations WHERE tenant_id = {T} AND id = ?', [(int) $user['workstation_id']]) : null,
            'hasCert' => \App\Services\Workstations::hasCert(),
            'lastSave' => App::db()->one("SELECT e.at, u.name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
                                          WHERE e.tenant_id = {T} AND e.type IN ('settings_save', 'settings.change') ORDER BY e.id DESC LIMIT 1"),
            'lastSync' => Settings::meta('last_sync'),
            'itemFields' => \App\Services\ItemFields::config(), 'money' => self::moneyAccess(),
        ]);
    }

    /** Νέοι κανόνες κατανομής από τη φόρμα (κοινό για αποθήκευση και προσομοίωση). */
    private static function ruleInput(): array
    {
        return [
            'app.alloc_boosts' => array_values(array_intersect(array_keys(\App\Services\Fifo::BOOSTS), array_map('strval', (array) input('alloc_boosts', [])))),
            'app.alloc_carriers' => mb_substr(trim((string) input('alloc_carriers', '')), 0, 200),
            'app.stock_reserve_pct' => max(0, min(90, (int) input('stock_reserve_pct', 0))),
            'app.alloc_min_cover' => max(0, min(100, (int) input('alloc_min_cover', 0))),
            'app.alloc_min_partial_value' => max(0, min(100000, round((float) str_replace(',', '.', (string) input('alloc_min_partial_value', 0)), 2))),
        ];
    }

    /** Προεπισκόπηση του αιτήματος μιας κλήσης API με τους (μη αποθηκευμένους) κανόνες σύνθεσης — χωρίς αποστολή. */
    public function apiPreview(): never
    {
        $call = (string) input('call', '');
        if (!isset(\App\Services\ApiPayload::CALLS[$call])) {
            json_out(['ok' => false, 'error' => 'Άγνωστη κλήση.']);
        }
        $rules = \App\Services\ApiPayload::fromInput((array) ($_POST['apl'] ?? []))[$call];
        $pm = isset($_POST['pm']) ? \App\Services\PayloadMap::fromInput((array) $_POST['pm']) : null;
        try {
            $p = \App\Services\ApiPayload::preview($call, $rules, $pm);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        }
        json_out(['ok' => true, 'errors' => \App\Services\ApiPayload::validate([$call => $rules])] + $p);
    }

    /** Σειρές ενός object από το SoftOne (για τα dropdown σειρών). */
    public function series(): never
    {
        $object = strtoupper(trim((string) input('object', '')));
        if (!preg_match('/^[A-Z0-9_]{2,30}$/', $object)) {
            json_out(['ok' => false, 'error' => 'Μη έγκυρο object.']);
        }
        try {
            $list = \App\Services\Series::refresh($object);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        }
        json_out(['ok' => true, 'object' => $object, 'list' => $list, 'at' => dt(now())]);
    }

    /** Προσομοίωση κανόνα: αποτέλεσμα τρέχοντος και προτεινόμενου, χωρίς αποθήκευση. */
    public function rulePreview(): never
    {
        $fifo = new \App\Services\Fifo();
        $cur = \App\Services\Fifo::rule();
        $in = self::ruleInput();
        $order = (string) input('alloc_order', 'fifo');
        $aon = (bool) input('alloc_all_or_nothing');
        $new = [
            'order' => array_key_exists($order, \App\Services\Fifo::ORDERS) ? $order : 'fifo',
            'boosts' => $in['app.alloc_boosts'],
            'boost_carriers' => array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', mb_strtoupper($in['app.alloc_carriers']))))),
            'reserve' => max(0, min(1000, (int) input('stock_reserve', 0))),
            'reserve_pct' => $in['app.stock_reserve_pct'],
            'min_cover' => $aon ? 100 : $in['app.alloc_min_cover'],
            'min_partial_value' => (float) $in['app.alloc_min_partial_value'],
            'all_or_nothing' => $aon,
            'strict' => (string) input('reserve_mode') === 'strict',
        ];
        json_out(['ok' => true, 'current' => \App\Services\Fifo::summary($fifo->plan($cur)), 'proposed' => \App\Services\Fifo::summary($fifo->plan($new)),
            'describe' => \App\Services\Fifo::describe($new)]);
    }

    /** Αντίγραφο ρυθμίσεων (JSON) χωρίς κωδικούς, κλειδιά και tokens — για τεκμηρίωση ή σύγκριση. */
    public function export(): never
    {
        $out = [];
        foreach (App::db()->all("SELECT k, v FROM settings WHERE tenant_id = {T} AND k NOT LIKE '!_%' ESCAPE '!' ORDER BY k") as $r) {
            $out[$r['k']] = self::redact($r['k'], json_decode((string) $r['v'], true));
        }
        event('settings_export');
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="softify-picking-settings-' . date('Ymd-Hi') . '.json"');
        echo json_encode(['app' => 'Softify Picking', 'exported_at' => date('c'), 'note' => 'Χωρίς κωδικούς, κλειδιά και tokens.', 'settings' => $out],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private static function redact(string $key, mixed $v): mixed
    {
        if (preg_match('/pass|secret|token|(^|[._])key$|api_key|app_key|_enc$|license/i', $key)) {
            return $v === null || $v === '' ? $v : '•••';
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::redact((string) $k, $x);
            }
        }
        return $v;
    }

    public function save(): never
    {
        foreach (self::SOFT1 as $k) {
            $val = trim((string) input($k, ''));
            Settings::set('soft1.' . $k, in_array($k, ['company', 'branch', 'module', 'refid', 'timeout'], true) ? (int) $val : $val);
        }
        Settings::set('soft1.api', input('api') === 'standard' ? 'standard' : 'custom');
        Settings::set('soft1.custom_session', in_array(input('custom_session'), ['auto', 'client', 'none'], true) ? input('custom_session') : 'auto');
        Settings::set('soft1.auth', input('auth') === 'authenticate' ? 'authenticate' : 'login');
        $ep = [];
        foreach (['orders', 'convert', 'print', 'stock', 'image', 'series', 'transfer', 'purchases', 'receive', 'orderedit', 'returns'] as $k) {
            $ep[$k] = mb_substr(trim((string) input('ep_' . $k, ''), " /"), 0, 150);
        }
        Settings::set('soft1.endpoints', $ep);
        $this->saveWorkstations();
        $pane = self::paneOk((string) input('_pane')) ? (string) input('_pane') : 'soft1';
        Settings::set('soft1.mode', input('mode') === 'live' ? 'live' : 'demo');
        if (($pw = (string) input('password', '')) !== '') {
            Settings::set('soft1.password_enc', Crypto::encrypt($pw));
        }
        $header = trim((string) input('exec_header', ''));
        if ($header !== '' && !is_array(json_decode($header, true))) {
            flash('error', 'Τα επιπλέον πεδία παραστατικού πρέπει να είναι έγκυρο JSON, π.χ. {"WHOUSE": 1000}.');
            redirect('/settings?pane=docs#docs');
        }
        // Σενάρια ανά σειρά παραγγελίας
        $rules = [];
        foreach ((array) ($_POST['exec_rules'] ?? []) as $r) {
            $r = (array) $r;
            $pick = static fn(string $k) => max(0, (int) ((string) ($r[$k] ?? '') === '__other' ? ($r[$k . '_other'] ?? 0) : ($r[$k] ?? 0)));
            $from = $pick('from');
            if ($from <= 0) {
                continue;
            }
            $rh = trim((string) ($r['header'] ?? ''));
            if ($rh !== '' && !is_array(json_decode($rh, true))) {
                flash('error', 'Κανόνας σειράς ' . $from . ': τα επιπλέον πεδία πρέπει να είναι έγκυρο JSON, π.χ. {"WHOUSE": 1000}.');
                redirect('/settings?pane=docs#docs');
            }
            if (isset($rules[$from])) {
                flash('error', 'Η σειρά παραγγελίας ' . $from . ' υπάρχει σε δύο κανόνες.');
                redirect('/settings?pane=docs#docs');
            }
            $rules[$from] = ['from' => $from, 'object' => strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($r['object'] ?? '')), 0, 30)),
                'series' => $pick('series'), 'header' => $rh === '' ? [] : json_decode($rh, true)];
        }
        Settings::set('soft1.execute', ['object' => trim((string) input('exec_object', 'SALDOC')) ?: 'SALDOC', 'series' => \App\Services\Series::input('exec_series'),
            'header' => $header === '' ? [] : json_decode($header, true), 'voucher_field' => mb_substr(trim((string) input('voucher_field', '')), 0, 60),
            'rules' => array_values($rules)]);
        $fh = trim((string) input('fix_header', ''));
        if ($fh !== '' && !is_array(json_decode($fh, true))) {
            flash('error', 'Τα επιπλέον πεδία της διόρθωσης αποθέματος πρέπει να είναι έγκυρο JSON, π.χ. {"WHOUSE": 1000}.');
            redirect('/settings?pane=docs#stockfix');
        }
        Settings::set('soft1.stockfix', ['object' => mb_substr(trim((string) input('fix_object', 'ITEDOC')), 0, 30) ?: 'ITEDOC',
            'series_minus' => \App\Services\Series::input('fix_series_minus'), 'series_plus' => \App\Services\Series::input('fix_series_plus'),
            'header' => $fh === '' ? [] : json_decode($fh, true), 'mode' => isset(\App\Services\StockFix::MODES[(string) input('fix_mode')]) ? (string) input('fix_mode') : 'approval']);
        $th = trim((string) input('tr_header', ''));
        if ($th !== '' && !is_array(json_decode($th, true))) {
            flash('error', 'Τα επιπλέον πεδία της ενδοδιακίνησης πρέπει να είναι έγκυρο JSON, π.χ. {"BRANCH": 1000}.');
            redirect('/settings?pane=docs#transfer');
        }
        $rh = trim((string) input('rc_header', ''));
        if ($rh !== '' && !is_array(json_decode($rh, true))) {
            flash('error', 'Τα επιπλέον πεδία της παραλαβής πρέπει να είναι έγκυρο JSON, π.χ. {"BRANCH": 1000}.');
            redirect('/settings?pane=docs#receive');
        }
        if (isset($_POST['rc_object'])) {
            Settings::set('soft1.receive', ['object' => mb_substr(trim((string) input('rc_object', 'PURDOC')), 0, 30) ?: 'PURDOC',
                'series' => \App\Services\Series::input('rc_series'), 'whouse' => preg_replace('/\D/', '', (string) input('rc_whouse', '')),
                'extra' => (bool) input('rc_extra'), 'over' => (bool) input('rc_over'), 'header' => $rh === '' ? [] : json_decode($rh, true)]);
        }
        if (isset($_POST['tr_object'])) {
            Settings::set('soft1.transfer', ['object' => mb_substr(trim((string) input('tr_object', 'ITEDOC')), 0, 30) ?: 'ITEDOC',
                'series' => \App\Services\Series::input('tr_series'), 'to' => preg_replace('/\D/', '', (string) input('tr_to', '')),
                'qty' => isset(\App\Services\Transfers::QTY[(string) input('tr_qty')]) ? (string) input('tr_qty') : 'short',
                'sources' => array_values(array_filter(array_map(static fn($v) => preg_replace('/\D/', '', (string) $v), (array) ($_POST['tr_sources'] ?? [])))),
                'header' => $th === '' ? [] : json_decode($th, true)]);
        }
        if (isset($_POST['kb'])) {
            Settings::set('app.shortcuts', \App\Services\Shortcuts::fromInput((array) $_POST['kb']));
        }
        if (isset($_POST['apl'])) {
            // Σύνθεση payload ανά κλήση· οι παλιοί κανόνες του μετασχηματισμού έχουν μεταφερθεί εδώ (εμφανίζονται στη φόρμα)
            $apl = \App\Services\ApiPayload::fromInput((array) $_POST['apl']);
            if ($err = \App\Services\ApiPayload::validate($apl)) {
                flash('error', implode(' ', array_slice($err, 0, 3)));
                redirect('/settings?pane=payloads#payloads');
            }
            Settings::set('soft1.api_payloads', $apl);
            Settings::set('soft1.payload', ['rules' => []] + \App\Services\PayloadMap::fromInput((array) ($_POST['pm'] ?? [])));
        } elseif (isset($_POST['pm'])) {
            Settings::set('soft1.payload', \App\Services\PayloadMap::fromInput((array) $_POST['pm']));
        }
        Settings::set('app.voucher_on_execute', (bool) input('voucher_on_execute'));
        $pl = (bool) input('print_label');
        $ps = (bool) input('print_slip');
        Settings::set('app.print_after', $pl && $ps ? 'both' : ($pl ? 'label' : ($ps ? 'slip' : 'none')));
        $pl = \App\Services\PickList::fromInput($_POST);
        Settings::set('app.picklist', $pl);
        Settings::set('app.picklist_group', $pl['group']);
        Settings::set('app.label_paper', in_array(input('label_paper'), ['100x150', '100x100', '105x148'], true) ? input('label_paper') : '100x150');
        foreach (['company_name', 'company_address', 'company_phone'] as $k) {
            Settings::set('app.' . $k, mb_substr(trim((string) input($k, '')), 0, 150));
        }
        $carriers = \App\Carriers\Carriers::config();
        $color = static fn($v, string $def) => preg_match('/^#[0-9a-f]{6}$/i', (string) $v) ? strtolower((string) $v) : $def;
        foreach (\App\Carriers\Carriers::all() as $code => [, , $fields]) {
            $in = (array) ($_POST['carrier'][$code] ?? []);
            $custom = \App\Carriers\Carriers::isCustom($code);
            if ($custom && !empty($in['delete'])) {
                unset($carriers[$code]);
                continue;
            }
            // Επιτρεπτές λειτουργίες: δικοί σας και «κατάστημα» χωρίς API· live μόνο όπου υπάρχει σύνδεση
            $allowed = array_keys(\App\Carriers\Carriers::MODES);
            if ($custom || $code === 'STORE') {
                $allowed = ['off', 'simple', 'manual'];
            } elseif (!in_array($code, \App\Carriers\Carriers::LIVE, true)) {
                $allowed = array_diff($allowed, ['live']);
            }
            $carriers[$code]['mode'] = in_array($in['mode'] ?? '', $allowed, true) ? $in['mode'] : 'off';
            $carriers[$code]['erp_codes'] = mb_substr(trim((string) ($in['erp_codes'] ?? '')), 0, 100);
            $base = \App\Carriers\Carriers::CATALOG[$code] ?? [$code, '#64748b'];
            $nm = mb_substr(trim((string) ($in['name'] ?? '')), 0, 40);
            $carriers[$code]['name'] = $custom ? ($nm !== '' ? $nm : (string) ($carriers[$code]['name'] ?? $code)) : ($nm === $base[0] ? '' : $nm);
            $carriers[$code]['color'] = $color($in['color'] ?? '', $custom ? (string) ($carriers[$code]['color'] ?? '#64748b') : '');
            if (!$custom && $carriers[$code]['color'] === strtolower($base[1])) {
                $carriers[$code]['color'] = '';
            }
            if ($custom) {
                $carriers[$code]['custom'] = true;
            }
            foreach ($fields as [$k, , $secret]) {
                $val = trim((string) ($in['creds'][$k] ?? ''));
                if ($secret) {
                    if ($val !== '') {
                        $carriers[$code]['creds'][$k] = Crypto::encrypt($val);
                    }
                } else {
                    $carriers[$code]['creds'][$k] = $val;
                }
            }
        }
        // Νέος δικός σας μεταφορέας (χωρίς API)
        $nw = (array) ($_POST['new_carrier'] ?? []);
        $nwName = mb_substr(trim((string) ($nw['name'] ?? '')), 0, 40);
        if ($nwName !== '') {
            $code = \App\Carriers\Carriers::newCode($nwName, $carriers);
            $carriers[$code] = ['custom' => true, 'name' => $nwName, 'color' => $color($nw['color'] ?? '', '#64748b'),
                'mode' => in_array($nw['mode'] ?? '', ['simple', 'manual'], true) ? $nw['mode'] : 'simple',
                'erp_codes' => mb_substr(trim((string) ($nw['erp_codes'] ?? '')), 0, 100), 'creds' => []];
        }
        \App\Carriers\Carriers::save($carriers);
        Settings::set('app.batch_max', max(1, min(200, (int) input('batch_max', 30))));
        Settings::set('app.quick_select', max(0, min(500, (int) input('quick_select', 0))));
        Settings::set('app.totes', \App\Services\Totes::fromInput($_POST));
        if (isset($_POST['ai_model']) && can('ai.admin')) {
            self::saveAi();
        }
        Settings::set('app.require_check', (bool) input('require_check'));
        Settings::set('app.pick_multi', (bool) input('pick_multi'));
        Settings::set('app.stock_hold', (bool) input('stock_hold'));
        if (isset($_POST['stock_main'])) {
            // Χώροι κατανομής: ένας ή περισσότεροι (το απόθεμά τους αθροίζεται)
            $mains = [];
            foreach ((array) $_POST['stock_main'] as $m) {
                $m = mb_substr(preg_replace('/\D/', '', (string) $m), 0, 8);
                if ($m !== '' && !in_array($m, $mains, true)) {
                    $mains[] = $m;
                }
            }
            // Τίτλοι όλων των χώρων (και των χώρων κατανομής)
            $names = [];
            foreach ((array) ($_POST['stock_names'] ?? $_POST['stock_stores'] ?? []) as $code => $name) {
                $code = preg_replace('/\D/', '', (string) $code);
                if ($code !== '') {
                    $names[$code] = mb_substr(trim((string) $name), 0, 40);
                }
            }
            Settings::set('app.stock_main', implode(',', $mains ?: ['1000']));
            Settings::set('app.stock_main_name', null);
            Settings::set('app.stock_stores', $names);
        }
        if (isset($_POST['short_policy'])) {
            $sp = (string) input('short_policy');
            Settings::set('app.short_policy', isset(\App\Services\Shortage::POLICIES[$sp]) ? $sp : 'ask');
            Settings::set('app.short_shop', mb_substr(trim((string) input('short_shop', '')), 0, 80));
            $def = \App\Services\Shortage::defaults();
            $tpl = [];
            foreach (array_keys(\App\Services\Shortage::DECISIONS) as $k) {
                $m = (array) ($_POST['short_msg'][$k] ?? []);
                $s = mb_substr(trim((string) ($m['subject'] ?? '')), 0, 200);
                $b = mb_substr(str_replace("\r\n", "\n", trim((string) ($m['body'] ?? ''))), 0, 3000);
                // Ίδιο με το προεπιλεγμένο = δεν αποθηκεύεται (ακολουθεί μελλοντικές βελτιώσεις του κειμένου)
                $tpl[$k] = ['subject' => $s === $def[$k]['subject'] ? '' : $s, 'body' => $b === $def[$k]['body'] ? '' : $b];
            }
            Settings::set('app.short_msg', $tpl);
        }
        Settings::set('app.ws_detect', (bool) input('ws_detect'));
        Settings::set('app.ws_autocreate', (bool) input('ws_autocreate'));
        Settings::set('app.sync_seconds', max(15, min(3600, (int) input('sync_seconds', 60))));
        if (input('live_seconds') !== null) {
            Settings::set('app.live_seconds', array_key_exists((int) input('live_seconds'), \App\Services\Live::STEPS) ? (int) input('live_seconds') : 5);
        }
        if (input('ship_form') !== null && input('trk_minutes') !== null) {
            Settings::set('tracking', ['enabled' => (bool) input('trk_enabled'), 'minutes' => max(30, min(1440, (int) input('trk_minutes', 120))),
                'stuck_days' => max(1, min(30, (int) input('trk_stuck', 3))), 'days' => max(7, min(90, (int) input('trk_days', 30)))]);
            Settings::set('cod', ['days' => max(1, min(90, (int) input('cod_days', 10)))]);
        }
        if (input('ship_form') !== null) {
            if (input('tv_title') !== null) {
                Settings::set('tv', ['title' => mb_substr(trim((string) input('tv_title', '')), 0, 60), 'names' => (bool) input('tv_names')] + \App\Controllers\TvController::config());
            }
        }
        if (input('cutoff_form') !== null) {
            $co = [];
            foreach ((array) ($_POST['cutoff_time'] ?? []) as $code => $t) {
                $code = \App\Services\Cutoff::code((string) $code);
                $t = \App\Services\Cutoff::time((string) $t);
                if ($code !== '' && mb_strlen($code) <= 20 && $t !== null) {
                    $days = array_values(array_intersect(array_keys(\App\Services\Cutoff::DAYS), array_map('intval', (array) ($_POST['cutoff_days'][$code] ?? $_POST['cutoff_days'][(string) $code] ?? []))));
                    $co[$code] = ['time' => $t, 'days' => $days ?: [1, 2, 3, 4, 5]];
                }
            }
            Settings::set('app.cutoffs', $co);
            Settings::set('app.cutoff_buffer', max(0, min(240, (int) input('cutoff_buffer', 30))));
        }
        if (input('late_days') !== null) {
            Settings::set('app.late_days', max(1, min(60, (int) input('late_days', 2))));
        }
        if (input('sync_close_max') !== null) {
            Settings::set('app.sync_close_max', max(0, min(100000, (int) input('sync_close_max', 50))));
        }
        if (input('closed_purge_days') !== null) {
            $pd = (int) input('closed_purge_days', 0);
            Settings::set('app.closed_purge_days', in_array($pd, self::PURGE_DAYS, true) ? $pd : 0);
        }
        // Ροή εκτέλεσης και κανόνας διαθεσιμότητας
        Settings::set('app.convert_mode', input('convert_mode') === 'batch' ? 'batch' : 'immediate');
        $ruleBefore = \App\Services\Fifo::rule();
        Settings::set('app.reserve_mode', array_key_exists((string) input('reserve_mode'), \App\Services\Execute::RESERVE) ? (string) input('reserve_mode') : 'none');
        Settings::set('app.alloc_order', array_key_exists((string) input('alloc_order'), \App\Services\Fifo::ORDERS) ? (string) input('alloc_order') : 'fifo');
        Settings::set('app.stock_reserve', max(0, min(1000, (int) input('stock_reserve', 0))));
        Settings::set('app.alloc_all_or_nothing', (bool) input('alloc_all_or_nothing'));
        foreach (self::ruleInput() as $k => $v) {
            Settings::set($k, $v);
        }
        Settings::set('app.print_doc', (bool) input('print_doc'));
        if (isset($_POST['if_present'])) {
            Settings::set('app.item_fields', \App\Services\ItemFields::fromInput($_POST));
            \App\Services\ItemFields::reset();
        }
        if (isset($_POST['money_present']) && can('roles.manage')) {
            self::saveMoneyAccess();
        }
        Settings::set('soft1.print', ['endpoint' => $ep['print'],
            'form' => mb_substr(trim((string) input('print_form', '')), 0, 60), 'template' => mb_substr(trim((string) input('print_template', '')), 0, 30)]);
        if ($ruleBefore !== \App\Services\Fifo::rule()) {
            (new \App\Services\Fifo())->run();   // νέα κατανομή με τον νέο κανόνα
        }
        Settings::setMeta('soft1_client', '');   // νέα σύνδεση με τα νέα στοιχεία
        App::resetSoft1();
        event('settings_save');
        if ($berr = \App\Core\Brand::save($_POST, $_FILES['brand_logo'] ?? null)) {
            flash('error', $berr);
        }
        if (input('m365_form') !== null && \App\Core\Modules::on('m365') && ($mw = \App\Controllers\M365Controller::saveFrom($_POST))) {
            flash('warning', $mw);
        }
        // Ενότητες ρυθμίσεων των modules (πριν αλλάξει η κατάστασή τους) και μετά η ενότητα «Modules»
        foreach (\App\Core\Modules::save($_POST) as $w) {
            flash('warning', $w);
        }
        if (input('modules_form') !== null && ($mw = \App\Core\Modules::saveFrom($_POST))) {
            flash('warning', $mw);
        }
        flash('success', 'Οι ρυθμίσεις αποθηκεύτηκαν.');
        self::saveReports();
        redirect('/settings?pane=' . $pane . '#' . $pane);
    }

    /** Ποιοι βλέπουν ποσά: δικαίωμα prices.view στους ρόλους (money_roles[]) και εξαιρέσεις χρηστών (money_users[id] = ''|1|0). */
    private static function saveMoneyAccess(): void
    {
        $db = App::db();
        $want = array_map('strval', (array) ($_POST['money_roles'] ?? []));
        foreach (\App\Core\Auth::roles() as $code => [$label, $perms, $system]) {
            if ($system || in_array('*', $perms, true)) {
                continue;
            }
            $has = in_array('prices.view', $perms, true);
            $on = in_array((string) $code, $want, true);
            if ($has === $on) {
                continue;
            }
            $perms = $on ? array_values(array_merge($perms, ['prices.view'])) : array_values(array_diff($perms, ['prices.view']));
            $db->update('roles', ['perms' => json_encode($perms)], 'code = ?', [$code]);
            \App\Core\Audit::log('role.update', (string) $code, ['prices.view' => ['from' => $has, 'to' => $on]],
                ($on ? 'Ο ρόλος «' . $label . '» βλέπει ποσά' : 'Ο ρόλος «' . $label . '» δεν βλέπει ποσά'), 'security', 'users');
        }
        \App\Core\Auth::resetRoles();
        $in = (array) ($_POST['money_users'] ?? []);
        foreach ($db->all('SELECT id, name, perms FROM users WHERE tenant_id = {T}') as $u) {
            if (!array_key_exists((string) $u['id'], $in) && !array_key_exists((int) $u['id'], $in)) {
                continue;
            }
            $v = (string) $in[$u['id']];
            $p = json_decode((string) ($u['perms'] ?? ''), true);
            $p = is_array($p) ? $p : [];
            $before = array_key_exists('prices.view', $p) ? ($p['prices.view'] ? '1' : '0') : '';
            if ($v === $before || !in_array($v, ['', '1', '0'], true)) {
                continue;
            }
            if ($v === '') {
                unset($p['prices.view']);
            } else {
                $p['prices.view'] = $v === '1';
            }
            $db->update('users', ['perms' => $p ? json_encode($p) : null], 'id = ?', [(int) $u['id']]);
            $txt = ['' => 'όπως ο ρόλος', '1' => 'βλέπει ποσά', '0' => 'δεν βλέπει ποσά'];
            \App\Core\Audit::log('user.update', (string) $u['id'], ['prices.view' => ['from' => $txt[$before], 'to' => $txt[$v]]],
                'Ποσά για τον χρήστη «' . $u['name'] . '»: ' . $txt[$v], 'security', 'users');
        }
    }

    /** Δεδομένα για την ενότητα «Εμφάνιση ειδών». */
    private static function moneyAccess(): array
    {
        $roles = [];
        foreach (\App\Core\Auth::roles() as $code => [$label, $perms, $system]) {
            $all = $system || in_array('*', $perms, true);
            $roles[$code] = ['label' => $label, 'all' => $all, 'on' => $all || in_array('prices.view', $perms, true)];
        }
        $users = [];
        foreach (App::db()->all('SELECT id, username, name, role, perms, active FROM users WHERE tenant_id = {T} ORDER BY active DESC, name') as $u) {
            $p = json_decode((string) ($u['perms'] ?? ''), true);
            $ov = is_array($p) && array_key_exists('prices.view', $p) ? ($p['prices.view'] ? '1' : '0') : '';
            $users[] = $u + ['ov' => $ov, 'all' => $roles[$u['role']]['all'] ?? false, 'role_on' => $roles[$u['role']]['on'] ?? false];
        }
        return ['roles' => $roles, 'users' => $users];
    }

    private function saveWorkstations(): void
    {
        $db = App::db();
        foreach ((array) ($_POST['ws'] ?? []) as $id => $w) {
            $name = mb_substr(trim((string) ($w['name'] ?? '')), 0, 80);
            if ($id !== 'new' && !empty($w['delete'])) {
                $db->update('users', ['workstation_id' => null], 'workstation_id = ?', [(int) $id]);
                $db->run('DELETE FROM workstations WHERE tenant_id = {T} AND id = ?', [(int) $id]);
                continue;
            }
            if ($name === '') {
                continue;
            }
            $data = ['name' => $name, 'method' => array_key_exists($w['method'] ?? '', \App\Services\Workstations::METHODS) ? $w['method'] : 'dialog'];
            foreach (array_keys(\App\Services\Workstations::DOCS) as $d) {
                $data['printer_' . $d] = mb_substr(trim((string) ($w['printer_' . $d] ?? '')), 0, 120) ?: null;
            }
            $data['hostname'] = mb_substr(trim((string) ($w['hostname'] ?? '')), 0, 120) ?: null;
            $data['ip'] = filter_var(trim((string) ($w['ip'] ?? '')), FILTER_VALIDATE_IP) ?: null;
            if ($id === 'new') {
                $db->insert('workstations', $data + ['active' => 1, 'created_at' => now()]);
            } else {
                $db->update('workstations', $data, 'id = ?', [(int) $id]);
            }
        }
    }

    /** QZ Tray: δημιουργία πιστοποιητικού εφαρμογής (αποθηκεύονται και οι υπόλοιπες αλλαγές της φόρμας). */
    /** Οθόνη αποθήκης: νέος μυστικός σύνδεσμος ή απενεργοποίηση. */
    public function tv(): never
    {
        \App\Controllers\TvController::setToken(input('tv_do') === 'new');
        flash('success', input('tv_do') === 'new' ? 'Δημιουργήθηκε νέος σύνδεσμος για την οθόνη αποθήκης.' : 'Η οθόνη αποθήκης απενεργοποιήθηκε.');
        redirect('/settings?pane=ship#ship');
    }

    public function qzCert(): never
    {
        try {
            \App\Services\Workstations::makeCert((string) App::config('app.company_name', 'MYS'));
            event('qz_cert');
            flash('success', 'Δημιουργήθηκε πιστοποιητικό για το QZ Tray. Κατεβάστε το και περάστε το σε κάθε σταθμό.');
        } catch (\Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('/settings?pane=printing#printing');
    }

    public function qzCertDownload(): never
    {
        header('Content-Type: application/x-x509-ca-cert');
        header('Content-Disposition: attachment; filename="softify-picking-qz.crt"');
        echo \App\Services\Workstations::cert();
        exit;
    }

    /** Δοκιμή σύνδεσης ή λήψης με τις αποθηκευμένες ρυθμίσεις (πάντα πραγματικό SoftOne). */
    public function test(): never
    {
        $client = new HttpClient(fn(string $k) => $k === 'password'
            ? (Crypto::decrypt(Settings::get('soft1.password_enc')) ?? App::config('soft1.password'))
            : App::config('soft1.' . $k));
        $what = (string) input('what', 'login');
        if ($what === 'login') {
            Settings::setMeta('soft1_client', '');
            json_out($client->test());
        }
        try {
            $t0 = microtime(true);
            $rows = $client->pendingOrders();
            $need = ['FINDOC', 'FINCODE', 'TRDR', 'MTRLINES', 'MTRL', 'ITEM_CODE', 'QTY_OPEN', 'PHONE', 'SHIP_ADDRESS', 'SHIP_CITY', 'SHIP_ZIP'];   // τα 4 τελευταία χρειάζονται για voucher
            $cols = $rows ? array_keys($rows[0]) : [];
            json_out(['ok' => true, 'rows' => count($rows), 'orders' => count(array_unique(array_column($rows, 'FINDOC'))),
                'ms' => (int) round((microtime(true) - $t0) * 1000), 'columns' => $cols,
                'missing' => $rows ? array_values(array_diff($need, $cols)) : [], 'sample' => $rows[0] ?? null]);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    /** Παρακολούθηση SoftOne: κινήσεις εκτέλεσης και log κλήσεων. */
    public function monitor(): string
    {
        $db = App::db();
        return view('settings/monitor', [
            'title' => 'SoftOne', 'nav' => 'soft1',
            'jobs' => $db->all("SELECT x.*, o.fincode FROM outbox x LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = x.findoc WHERE x.tenant_id = {T} ORDER BY CASE x.status WHEN 'uncertain' THEN 0 WHEN 'failed' THEN 1 ELSE 2 END, x.id DESC LIMIT 100"),
            'log' => $db->all('SELECT id, at, service, ok, ms, error FROM soft1_log WHERE tenant_id = {T} ORDER BY id DESC LIMIT 300'),
            // Τελευταίο 24ωρο: ανά υπηρεσία και ανά ώρα
            'services' => $db->all('SELECT service, COUNT(*) AS n, SUM(ok) AS ok, AVG(ms) AS avg_ms, MAX(ms) AS max_ms, MAX(at) AS last_at FROM soft1_log
                WHERE tenant_id = {T} AND at >= ? GROUP BY service ORDER BY COUNT(*) DESC', [$since = date('Y-m-d H:i:s', time() - 86400)]),
            'calls24' => $db->all('SELECT at, ok FROM soft1_log WHERE tenant_id = {T} AND at >= ?', [$since]),
            'host' => (string) parse_url((string) Settings::get('soft1.url'), PHP_URL_HOST),
            'lastSync' => Settings::meta('last_sync'),
            'mode' => App::soft1()->mode(),
            'diag' => \App\Services\SyncRunner::diagnostics(),
        ]);
    }

    /** Συγχρονισμός μέσα στο αίτημα, για διάγνωση (δείχνει το πραγματικό σφάλμα). */
    public function syncNow(): never
    {
        $r = \App\Services\SyncRunner::runNow('manual');
        if ($r['ok']) {
            $res = (array) ($r['result'] ?? []);
            flash('success', 'Ο συγχρονισμός ολοκληρώθηκε σε ' . round($r['ms'] / 1000, 1) . '″' . ($res ? ' · ' . implode(' · ', array_map(static fn($k, $v) => $k . ': ' . (is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)), array_keys($res), $res)) : ''));
        } else {
            flash('error', 'Ο συγχρονισμός απέτυχε: ' . $r['error']);
        }
        redirect('/soft1#sync-diag');
    }

    public function logEntry(string $id): never
    {
        json_out(App::db()->one('SELECT * FROM soft1_log WHERE tenant_id = {T} AND id = ?', [(int) $id]) ?? []);
    }

    /**
     * Επίλυση κίνησης που απέτυχε ή είναι «προς έλεγχο»:
     *  - resend: ξανά αποστολή (μόνο αφού ελέγξει ο χρήστης στο SoftOne ότι δεν δημιουργήθηκε)
     *  - done:   δημιουργήθηκε ήδη στο SoftOne — καταχωρείται ο αριθμός του
     *  - cancel: ακύρωση (η παραγγελία μένει εκκρεμής)
     */
    public function resolve(string $id): never
    {
        $db = App::db();
        $j = $db->one('SELECT * FROM outbox WHERE tenant_id = {T} AND id = ?', [(int) $id]) ?? abort(404);
        $action = (string) input('do');
        if (!in_array($j['status'], ['failed', 'uncertain'], true)) {
            flash('error', 'Η κίνηση δεν είναι σε κατάσταση προς επίλυση.');
            redirect('/soft1');
        }
        if ($j['kind'] === 'receive') {
            if (!can('receive.send')) {
                abort(403, 'Χρειάζεται δικαίωμα καταχώρισης παραλαβής.');
            }
            $doc = trim((string) input('doc', ''));
            if ($action === 'done' && $doc === '') {
                flash('error', 'Γράψτε τον αριθμό του παραστατικού όπως φαίνεται στο SoftOne.');
                redirect('/soft1');
            }
            try {
                flash('success', (new \App\Services\Receiving())->resolveJob($j, in_array($action, ['done', 'resend'], true) ? $action : 'cancel', $doc));
            } catch (\RuntimeException $e) {
                flash('error', $e->getMessage());
            }
            redirect('/soft1');
        }
        if ($j['kind'] === 'transfer') {
            if (!can('stock.transfer')) {
                abort(403, 'Χρειάζεται δικαίωμα ενδοδιακίνησης.');
            }
            $doc = trim((string) input('doc', ''));
            if ($action === 'done' && $doc === '') {
                flash('error', 'Γράψτε τον αριθμό του παραστατικού όπως φαίνεται στο SoftOne.');
                redirect('/soft1');
            }
            flash('success', (new \App\Services\Transfers())->resolveJob($j, in_array($action, ['done', 'resend'], true) ? $action : 'cancel', $doc));
            redirect('/soft1');
        }
        if ($j['kind'] === 'orderedit') {
            if (!can('orderedit.approve') && !can('orderedit.manage')) {
                abort(403, 'Χρειάζεται δικαίωμα έγκρισης αλλαγών παραγγελιών.');
            }
            flash('success', \Modules\Orderedit\Edits::resolveJob($j, in_array($action, ['done', 'resend'], true) ? $action : 'cancel'));
            redirect('/soft1');
        }
        if ($j['kind'] === 'returns') {
            if (!can('returns.run')) {
                abort(403, 'Χρειάζεται δικαίωμα επιστροφών.');
            }
            flash('success', \Modules\Returns\Returns::resolveJob($j, $action === 'done' ? 'done' : 'cancel'));
            redirect('/soft1');
        }
        if ($j['kind'] === 'stockfix' && !can('stock.adjust')) {
            abort(403, 'Χρειάζεται δικαίωμα έγκρισης διόρθωσης αποθέματος.');
        }
        if ($j['kind'] === 'stockfix' && $action !== 'done') {
            flash('success', (new \App\Services\StockFix())->resolveJob($j, $action === 'resend' ? 'resend' : 'cancel'));
            redirect('/soft1');
        }
        if ($action === 'done') {
            $doc = trim((string) input('doc', ''));
            if ($doc === '') {
                flash('error', 'Γράψτε τον αριθμό του παραστατικού όπως φαίνεται στο SoftOne.');
                redirect('/soft1');
            }
            if ($j['kind'] === 'stockfix') {
                flash('success', (new \App\Services\StockFix())->resolveJob($j, 'done', $doc));
                redirect('/soft1');
            }
            $db->update('outbox', ['status' => 'done', 'sent_at' => now(), 'response' => json_encode(['manual' => $doc], JSON_UNESCAPED_UNICODE)], 'id = ?', [$j['id']]);
            $db->update('orders', ['status' => 'executed', 'executed_at' => now(), 'erp_doc' => $doc], 'findoc = ?', [$j['findoc']]);
            if ($bid = (int) $db->value('SELECT batch_id FROM orders WHERE tenant_id = {T} AND findoc = ?', [$j['findoc']])) {
                (new \App\Services\Batches())->closeIfDone($db, $bid);
            }
            event('outbox_manual_done', (string) $j['findoc'], ['doc' => $doc]);
            flash('success', 'Καταχωρήθηκε ως εκτελεσμένη.');
        } elseif ($action === 'resend') {
            $db->update('outbox', ['status' => 'cancelled', 'last_error' => trim($j['last_error'] . ' · ξαναστάλθηκε')], 'id = ?', [$j['id']]);
            $r = (new \App\Services\Execute())->convert((int) $j['findoc']);
            flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Στάλθηκε: ' . $r['doc'] : 'Αποτυχία: ' . $r['error']);
        } else {
            $db->update('outbox', ['status' => 'cancelled'], 'id = ?', [$j['id']]);
            flash('success', 'Η κίνηση ακυρώθηκε. Η παραγγελία μένει εκκρεμής.');
        }
        redirect('/soft1');
    }

    /** Ρυθμίσεις AI: αποθήκευση και καταγραφή κάθε αλλαγής στο Audit log (ποιος, τι άλλαξε· ποτέ το κλειδί). */
    /** Αναφορές & email: SMTP (ο κωδικός ποτέ στο Audit log) και καθημερινή αναφορά. */
    private static function saveReports(): void
    {
        if (!array_key_exists('mail_host', $_POST)) {
            return;
        }
        $beforeM = \App\Services\Mailer::config();
        $beforeR = \App\Services\Report::config();
        \App\Services\Mailer::save($_POST);
        Settings::set('report.config', \App\Services\Report::fromInput($_POST));
        $diff = [];
        foreach (['mail' => [$beforeM, \App\Services\Mailer::config()], 'report' => [$beforeR, \App\Services\Report::config()]] as $k => [$a, $b]) {
            foreach ($b as $f => $val) {
                if (($a[$f] ?? null) !== $val) {
                    $diff[$k . '.' . $f] = ['from' => $a[$f] ?? null, 'to' => $val];
                }
            }
        }
        if (!empty($_POST['mail_pass']) || !empty($_POST['mail_pass_clear'])) {
            $diff['mail.pass'] = ['from' => '•••', 'to' => !empty($_POST['mail_pass_clear']) ? 'διαγράφηκε' : 'άλλαξε'];
        }
        if ($diff) {
            \App\Core\Audit::log('settings.reports', 'reports', $diff, 'Αναφορές & email: ' . implode(', ', array_keys($diff)), 'info', 'settings');
        }
    }

    private static function saveAi(): void
    {
        $AI = \App\Services\Ai\Ai::class;
        $old = $AI::config();
        $oldUsers = $AI::users();
        $new = $AI::fromInput($_POST);
        Settings::set('ai.config', $new);
        $new = $AI::config();
        $users = [];
        foreach ((array) ($_POST['ai_u'] ?? []) as $id => $u) {
            $row = ['off' => !empty($u['off']),
                'budget' => trim((string) ($u['budget'] ?? '')) === '' ? null : max(0.0, (float) str_replace(',', '.', (string) $u['budget'])),
                'daily' => trim((string) ($u['daily'] ?? '')) === '' ? null : max(0, (int) $u['daily'])];
            if ($row['off'] || $row['budget'] !== null || $row['daily'] !== null) {
                $users[(int) $id] = $row;
            }
        }
        if (isset($_POST['ai_u_present'])) {
            Settings::set('ai.users', $users ?: null);
        } else {
            $users = $oldUsers;
        }
        $diff = [];
        foreach ($new as $k => $v) {
            if (($old[$k] ?? null) !== $v) {
                $diff[$k] = ['από' => $old[$k] ?? null, 'σε' => $v];
            }
        }
        if (input('ai_key_remove') === '1') {
            $AI::saveKey('');
            $diff['key'] = 'διαγράφηκε';
        } elseif (trim((string) input('ai_key', '')) !== '') {
            $AI::saveKey((string) input('ai_key'));   // κρυπτογραφημένο· δεν εμφανίζεται ούτε καταγράφεται
            $diff['key'] = 'αλλαγή κλειδιού (' . $AI::keyHint() . ')';
        }
        $norm = static fn(array $a) => array_map(static fn($r) => [(bool) $r['off'], $r['budget'], $r['daily']], $a);
        if ($norm($users) != $norm($oldUsers)) {
            $diff['users'] = ['από' => $oldUsers, 'σε' => $users];
        }
        if ($diff) {
            $what = implode(', ', array_map(static fn($k) => match ($k) {
                'enabled' => $new['enabled'] ? 'ενεργοποίηση' : 'απενεργοποίηση', 'key' => 'κλειδί', 'features' => 'λειτουργίες', 'budget' => 'όριο κόστους',
                'users' => 'όρια χρηστών', 'model', 'bulk_model' => 'μοντέλο', 'retention' => 'διατήρηση ιστορικού', 'store' => 'περιεχόμενο ιστορικού', default => $k,
            }, array_keys($diff)));
            \App\Core\Audit::log('ai.settings', null, $diff, 'Ρυθμίσεις AI: ' . implode(', ', array_unique(explode(', ', $what))), 'info', 'ai');
        }
    }

    /** Χρήστες με έστω μία λειτουργία AI: όρια και κατανάλωση. */
    private static function aiPeople(): array
    {
        $AI = \App\Services\Ai\Ai::class;
        $out = [];
        foreach (\App\Core\App::db()->all('SELECT * FROM users WHERE tenant_id = {T} AND active = 1 ORDER BY name') as $u) {
            $perms = \App\Core\Auth::permsFor($u);
            $feats = in_array('*', $perms, true) ? array_keys($AI::FEATURES) : array_values(array_filter(array_keys($AI::FEATURES), static fn($f) => in_array('ai.' . $f, $perms, true)));
            if (!$feats) {
                continue;
            }
            $out[] = ['id' => (int) $u['id'], 'name' => $u['name'], 'role' => \App\Core\Auth::roles()[$u['role']][0] ?? $u['role'], 'feats' => count($feats),
                'set' => $AI::users()[(int) $u['id']] ?? ['off' => false, 'budget' => null, 'daily' => null], 'use' => $AI::userUsage((int) $u['id'])];
        }
        return $out;
    }
}
