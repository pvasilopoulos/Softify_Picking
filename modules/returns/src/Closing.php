<?php
declare(strict_types=1);

namespace Modules\Returns;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;

/**
 * Ημερήσιο κλείσιμο ταμείου: εισπράξεις και επιστροφές χρημάτων της ημέρας ανά τρόπο, χρήστη και τερματικό,
 * καταμέτρηση μετρητών (αρχή + εισπράξεις − επιστροφές = αναμενόμενα), σύνολα τερματικών από το batch του POS,
 * κατάθεση και ποσό που μένει για την επόμενη ημέρα. Το κλείσιμο κρατά στιγμιότυπο των συνόλων.
 * Ημέρα = done_at της κίνησης (πότε πληρώθηκε / έγινε η επιστροφή).
 */
final class Closing
{
    /** Ομάδες ταμείου: πού «κάθεται» κάθε τρόπος. */
    public const CHANNELS = [
        'cash' => ['Μετρητά', 'cash'],
        'pos' => ['Κάρτα στο POS (Wrapp)', 'card'],
        'card' => ['Κάρτα σε POS χωρίς σύνδεση', 'card'],
        'online' => ['Viva · IRIS · PayPal · Stripe', 'link'],
        'bank' => ['Τράπεζα (μεταφορά / IRIS)', 'bank'],
        'giftcard' => ['Gift cards', 'gift'],
        'other' => ['Άλλοι τρόποι', 'wallet'],
    ];

    public static function valid(string $day): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) && strtotime($day) !== false && date('Y-m-d', (int) strtotime($day)) === $day;
    }

    /** Σε ποια ομάδα ταμείου πάει ένας τρόπος (in = είσπραξη, out = επιστροφή). */
    public static function channel(string $dir, string $method): string
    {
        if ($dir === 'in') {
            return match ($method) {
                'cash' => 'cash', 'pos' => 'pos', 'card' => 'card', 'giftcard' => 'giftcard',
                'viva', 'iris', 'paypal' => 'online', default => 'other',
            };
        }
        $kind = Refunds::config()['methods'][$method]['kind'] ?? (Refunds::METHODS[$method][2] ?? '');
        return match (true) {
            $method === 'cash' => 'cash',
            $method === 'pos' => 'pos',
            $method === 'card' => 'card',
            $method === 'bank' => 'bank',
            $method === 'iris' => 'bank',
            $kind === 'giftcard' => 'giftcard',
            $kind === 'api' => 'online',
            default => 'other',
        };
    }

    /**
     * Όλα τα στοιχεία της ημέρας.
     * @return array{day:string, moves:list<array>, channels:array, users:array, devices:array, gift:array, pending:array, totals:array}
     */
    public static function day(string $day): array
    {
        $db = App::db();
        $from = $day . ' 00:00:00';
        $to = date('Y-m-d', (int) strtotime($day . ' +1 day')) . ' 00:00:00';
        $moves = [];
        foreach ($db->all("SELECT p.id, p.method, p.amount, p.details, p.reference, p.txn, p.title, p.customer_name, p.done_at, p.done_by, p.created_by, r.code AS return_code, p.return_id,
                COALESCE(ud.name, uc.name) AS user_name
            FROM rt_payments p LEFT JOIN rt_returns r ON r.tenant_id = {T} AND r.id = p.return_id
            LEFT JOIN users ud ON ud.tenant_id = {T} AND ud.id = p.done_by LEFT JOIN users uc ON uc.tenant_id = {T} AND uc.id = p.created_by
            WHERE p.tenant_id = {T} AND p.status = 'done' AND p.done_at >= ? AND p.done_at < ? ORDER BY p.done_at", [$from, $to]) as $p) {
            $d = json_decode((string) $p['details'], true) ?: [];
            $moves[] = ['dir' => 'in', 'id' => (int) $p['id'], 'code' => Payments::code((int) $p['id']), 'method' => $p['method'], 'label' => Payments::label($p['method']),
                'channel' => self::channel('in', $p['method']), 'amount' => (float) $p['amount'], 'at' => $p['done_at'], 'user' => (string) ($p['user_name'] ?? ''),
                'device' => (string) ($d['device_name'] ?? ''), 'card' => (string) ($d['card'] ?? ''), 'mark' => (string) ($d['mark'] ?? ''),
                'ref' => (string) ($p['txn'] ?: $p['reference']), 'return_id' => $p['return_id'] ? (int) $p['return_id'] : null, 'return' => (string) ($p['return_code'] ?? ''),
                'who' => (string) ($p['customer_name'] ?: $p['title'])];
        }
        foreach ($db->all("SELECT f.id, f.method, f.amount, f.details, f.reference, f.provider_ref, f.done_at, r.code AS return_code, r.id AS return_id, r.customer_name,
                COALESCE(ud.name, uc.name) AS user_name
            FROM rt_refunds f JOIN rt_returns r ON r.tenant_id = {T} AND r.id = f.return_id
            LEFT JOIN users ud ON ud.tenant_id = {T} AND ud.id = f.done_by LEFT JOIN users uc ON uc.tenant_id = {T} AND uc.id = f.created_by
            WHERE f.tenant_id = {T} AND f.status = 'done' AND f.done_at >= ? AND f.done_at < ? ORDER BY f.done_at", [$from, $to]) as $f) {
            $d = json_decode((string) $f['details'], true) ?: [];
            $moves[] = ['dir' => 'out', 'id' => (int) $f['id'], 'code' => $f['return_code'], 'method' => $f['method'], 'label' => Refunds::label($f['method']),
                'channel' => self::channel('out', $f['method']), 'amount' => (float) $f['amount'], 'at' => $f['done_at'], 'user' => (string) ($f['user_name'] ?? ''),
                'device' => (string) ($d['device_name'] ?? ''), 'card' => '', 'mark' => (string) ($d['mark'] ?? ''),
                'ref' => (string) ($f['reference'] ?: ($d['txn'] ?? $f['provider_ref'] ?? '')), 'return_id' => (int) $f['return_id'], 'return' => (string) $f['return_code'],
                'who' => (string) $f['customer_name']];
        }
        usort($moves, static fn($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        $channels = [];
        foreach (self::CHANNELS as $k => [$l, $ic]) {
            $channels[$k] = ['label' => $l, 'icon' => $ic, 'in' => 0.0, 'out' => 0.0, 'n' => 0, 'methods' => []];
        }
        $users = [];
        $devices = [];
        $tot = ['in' => 0.0, 'out' => 0.0, 'n' => 0];
        foreach ($moves as $m) {
            $c = &$channels[$m['channel']];
            $c[$m['dir']] += $m['amount'];
            $c['n']++;
            $mk = $m['dir'] . ':' . $m['method'];
            $c['methods'][$mk] ??= ['label' => $m['label'], 'dir' => $m['dir'], 'amount' => 0.0, 'n' => 0];
            $c['methods'][$mk]['amount'] += $m['amount'];
            $c['methods'][$mk]['n']++;
            unset($c);
            $u = $m['user'] !== '' ? $m['user'] : '—';
            $users[$u] ??= ['in' => 0.0, 'out' => 0.0, 'cash' => 0.0, 'n' => 0];
            $users[$u][$m['dir']] += $m['amount'];
            $users[$u]['n']++;
            if ($m['channel'] === 'cash') {
                $users[$u]['cash'] += $m['dir'] === 'in' ? $m['amount'] : -$m['amount'];
            }
            if ($m['channel'] === 'pos') {
                $dv = $m['device'] !== '' ? $m['device'] : '—';
                $devices[$dv] ??= ['in' => 0.0, 'out' => 0.0, 'n' => 0];
                $devices[$dv][$m['dir']] += $m['amount'];
                $devices[$dv]['n']++;
            }
            $tot[$m['dir']] += $m['amount'];
            $tot['n']++;
        }
        $round = static function (array &$a): void {
            foreach ($a as &$x) {
                foreach (['in', 'out', 'cash', 'amount'] as $f) {
                    if (isset($x[$f])) {
                        $x[$f] = round($x[$f], 2);
                    }
                }
                if (isset($x['methods'])) {
                    foreach ($x['methods'] as &$mm) {
                        $mm['amount'] = round($mm['amount'], 2);
                    }
                    unset($mm);
                }
            }
        };
        $round($channels);
        $round($users);
        $round($devices);
        ksort($devices);
        $gift = [];
        foreach ($db->all("SELECT type, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS amount FROM rt_gc_moves WHERE tenant_id = {T} AND at >= ? AND at < ? GROUP BY type", [$from, $to]) as $g) {
            $gift[$g['type']] = ['label' => GiftCards::MOVES[$g['type']] ?? $g['type'], 'n' => (int) $g['n'], 'amount' => round((float) $g['amount'], 2)];
        }
        // Εκκρεμότητες μέχρι το τέλος της ημέρας: δεν μετρούν στο ταμείο, αλλά πρέπει να ελεγχθούν
        $pending = [
            'payments' => $db->all("SELECT id, method, amount, status, created_at, customer_name, title FROM rt_payments WHERE tenant_id = {T} AND status = 'waiting' AND created_at < ? ORDER BY id", [$to]),
            'refunds' => $db->all("SELECT f.id, f.method, f.amount, f.status, f.created_at, r.code, r.id AS return_id FROM rt_refunds f JOIN rt_returns r ON r.tenant_id = {T} AND r.id = f.return_id
                WHERE f.tenant_id = {T} AND f.status IN ('sending', 'uncertain') AND f.created_at < ? ORDER BY f.id", [$to]),
        ];
        return ['day' => $day, 'moves' => $moves, 'channels' => $channels, 'users' => $users, 'devices' => $devices, 'gift' => $gift, 'pending' => $pending,
            'totals' => ['in' => round($tot['in'], 2), 'out' => round($tot['out'], 2), 'net' => round($tot['in'] - $tot['out'], 2), 'n' => $tot['n'],
                'cash_in' => $channels['cash']['in'], 'cash_out' => $channels['cash']['out']]];
    }

    /** «1.234,50», «1234,5», «1234.50», «12» → float· κενό → null· άκυρο → NAN */
    public static function num(mixed $v): ?float
    {
        $s = str_replace([' ', '€', "\u{00A0}"], '', trim((string) $v));
        if ($s === '') {
            return null;
        }
        if (str_contains($s, ',')) {
            $s = str_replace(',', '.', str_replace('.', '', $s));
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
            $s = str_replace('.', '', $s);
        }
        return is_numeric($s) ? round((float) $s, 2) : NAN;
    }

    public static function get(string $day): ?array
    {
        $c = App::db()->one('SELECT c.*, u.name AS closed_name, o.name AS reopened_name FROM rt_closes c LEFT JOIN users u ON u.tenant_id = {T} AND u.id = c.closed_by
            LEFT JOIN users o ON o.tenant_id = {T} AND o.id = c.reopened_by WHERE c.tenant_id = {T} AND c.day = ?', [$day]);
        if ($c) {
            $c['data'] = json_decode((string) $c['data'], true) ?: [];
        }
        return $c ?: null;
    }

    /** Μετρητά αρχής: ό,τι έμεινε στο ταμείο στο τελευταίο κλείσιμο πριν από την ημέρα. */
    public static function opening(string $day): float
    {
        return round((float) (App::db()->value("SELECT carry FROM rt_closes WHERE tenant_id = {T} AND day < ? AND status = 'closed' ORDER BY day DESC LIMIT 1", [$day]) ?? 0), 2);
    }

    /** @return list<array> τελευταία κλεισίματα */
    public static function recent(int $n = 14): array
    {
        return App::db()->all('SELECT c.day, c.status, c.cash_expected, c.cash_counted, c.cash_diff, c.pos_diff, c.total_in, c.total_out, u.name AS closed_name
            FROM rt_closes c LEFT JOIN users u ON u.tenant_id = {T} AND u.id = c.closed_by WHERE c.tenant_id = {T} ORDER BY c.day DESC LIMIT ' . max(1, $n));
    }

    /**
     * Κλείσιμο ημέρας με την καταμέτρηση.
     * @param array{opening?:mixed, counted?:mixed, deposit?:mixed, devices?:array, note?:string} $in
     * @return array{ok:bool, error?:string}
     */
    public static function close(string $day, array $in): array
    {
        if (!self::valid($day) || $day > date('Y-m-d')) {
            return ['ok' => false, 'error' => 'Μη έγκυρη ημέρα.'];
        }
        $old = self::get($day);
        if ($old && $old['status'] === 'closed') {
            return ['ok' => false, 'error' => 'Η ημέρα έχει ήδη κλείσει. Για αλλαγή, πρώτα «Άνοιγμα ξανά».'];
        }
        $num = [self::class, 'num'];
        $opening = $num($in['opening'] ?? null) ?? self::opening($day);
        $counted = $num($in['counted'] ?? null);
        $deposit = $num($in['deposit'] ?? null) ?? 0.0;
        if ($counted === null) {
            return ['ok' => false, 'error' => 'Γράψτε τα μετρητά που μετρήσατε στο ταμείο.'];
        }
        foreach ([$opening, $counted, $deposit] as $v) {
            if (is_nan($v) || $v < 0) {
                return ['ok' => false, 'error' => 'Τα ποσά πρέπει να είναι αριθμοί ≥ 0.'];
            }
        }
        if ($deposit > $counted + 0.004) {
            return ['ok' => false, 'error' => 'Η κατάθεση δεν μπορεί να είναι μεγαλύτερη από τα μετρητά.'];
        }
        $d = self::day($day);
        $expected = round($opening + $d['totals']['cash_in'] - $d['totals']['cash_out'], 2);
        $devs = [];
        $posDiff = 0.0;
        foreach ($d['devices'] as $name => $v) {
            $batch = $num(((array) ($in['devices'] ?? []))[md5((string) $name)] ?? null);
            if ($batch !== null && is_nan($batch)) {
                return ['ok' => false, 'error' => 'Μη έγκυρο σύνολο τερματικού «' . $name . '».'];
            }
            $net = round($v['in'] - $v['out'], 2);
            $devs[$name] = ['app' => $net, 'batch' => $batch, 'diff' => $batch === null ? null : round($batch - $net, 2)];
            $posDiff += $batch === null ? 0 : $batch - $net;
        }
        $note = mb_substr(trim((string) ($in['note'] ?? '')), 0, 500);
        $diff = round($counted - $expected, 2);
        if (abs($diff) > 0.004 && $note === '') {
            return ['ok' => false, 'error' => 'Υπάρχει διαφορά ' . money($diff) . ' στα μετρητά: γράψτε αιτιολογία.'];
        }
        $row = ['day' => $day, 'status' => 'closed', 'opening' => $opening, 'cash_in' => $d['totals']['cash_in'], 'cash_out' => $d['totals']['cash_out'],
            'cash_expected' => $expected, 'cash_counted' => $counted, 'cash_diff' => $diff, 'deposit' => $deposit, 'carry' => round($counted - $deposit, 2),
            'pos_diff' => round($posDiff, 2), 'total_in' => $d['totals']['in'], 'total_out' => $d['totals']['out'], 'moves' => $d['totals']['n'],
            'data' => json_encode(['channels' => array_map(static fn($c) => ['in' => $c['in'], 'out' => $c['out'], 'n' => $c['n']], $d['channels']), 'users' => $d['users'], 'devices' => $devs,
                'pending' => count($d['pending']['payments']) + count($d['pending']['refunds'])], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'note' => mb_substr(trim(trim((string) ($old['note'] ?? '')) . "\n" . $note), 0, 1500), 'closed_by' => Auth::id(), 'closed_at' => now(), 'reopened_by' => null, 'reopened_at' => null];
        $db = App::db();
        if ($old) {
            $db->update('rt_closes', $row, 'id = ?', [(int) $old['id']]);
        } else {
            $db->insert('rt_closes', $row);
        }
        Audit::log('returns.cash_close', $day, ['expected' => $expected, 'counted' => $counted, 'diff' => $diff, 'deposit' => $deposit, 'pos_diff' => $row['pos_diff']],
            'Κλείσιμο ταμείου ' . date('d/m/Y', (int) strtotime($day)) . ': μετρητά ' . money($counted) . (abs($diff) > 0.004 ? ' (διαφορά ' . money($diff) . ')' : ''), abs($diff) > 0.004 ? 'warning' : 'info', 'returns');
        return ['ok' => true];
    }

    public static function reopen(string $day, string $why): array
    {
        $c = self::get($day);
        if (!$c || $c['status'] !== 'closed') {
            return ['ok' => false, 'error' => 'Η ημέρα δεν είναι κλειστή.'];
        }
        $why = mb_substr(trim($why), 0, 300);
        if ($why === '') {
            return ['ok' => false, 'error' => 'Γράψτε γιατί ανοίγει ξανά.'];
        }
        App::db()->update('rt_closes', ['status' => 'open', 'reopened_by' => Auth::id(), 'reopened_at' => now(), 'note' => mb_substr(trim($c['note'] . "\nΆνοιγμα ξανά: " . $why), 0, 1000)], 'id = ?', [(int) $c['id']]);
        Audit::log('returns.cash_reopen', $day, ['why' => $why, 'counted' => (float) $c['cash_counted']], 'Άνοιγμα ξανά ταμείου ' . date('d/m/Y', (int) strtotime($day)) . ': ' . $why, 'warning', 'returns');
        return ['ok' => true];
    }

    /** Άλλαξαν οι κινήσεις μετά το κλείσιμο; (π.χ. είσπραξη σημειώθηκε πληρωμένη με ημερομηνία της ημέρας) */
    public static function drift(array $close, array $d): ?string
    {
        if ($close['status'] !== 'closed') {
            return null;
        }
        if (abs((float) $close['total_in'] - $d['totals']['in']) > 0.004 || abs((float) $close['total_out'] - $d['totals']['out']) > 0.004 || (int) $close['moves'] !== $d['totals']['n']) {
            return 'Οι κινήσεις της ημέρας άλλαξαν μετά το κλείσιμο: τότε ' . money($close['total_in']) . ' εισπράξεις / ' . money($close['total_out']) . ' επιστροφές, τώρα '
                . money($d['totals']['in']) . ' / ' . money($d['totals']['out']) . '.';
        }
        return null;
    }
}
