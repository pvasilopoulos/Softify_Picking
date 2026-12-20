<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Settings;

/**
 * Απογραφή κατά τμήματα (cycle counting): κάθε ημέρα μια μικρή λίστα ειδών προς καταμέτρηση, ομαδοποιημένη ανά ζώνη ραφιών.
 * Προτεραιότητα: ανοιχτές αποκλίσεις, ελλείψεις στο picking, είδη με μεγάλη κίνηση, είδη που δεν μετρήθηκαν για καιρό.
 * Η μέτρηση γίνεται διόρθωση αποθέματος μέσω του StockFix (με έγκριση ή αυτόματα, όπως ορίζεται στα Παραστατικά).
 */
final class CycleCount
{
    public const REASONS = [
        'issue' => 'Ανοιχτή απόκλιση',
        'short' => 'Έλλειψη στο picking',
        'fast' => 'Μεγάλη κίνηση',
        'stale' => 'Δεν μετρήθηκε πρόσφατα',
        'never' => 'Δεν έχει μετρηθεί',
        'manual' => 'Προστέθηκε χειροκίνητα',
        'zone' => 'Καταμέτρηση ζώνης',
    ];

    public const STATUS = ['open' => ['Προς μέτρηση', ''], 'done' => ['Σωστό', 'ok'], 'diff' => ['Με διαφορά', 'warn'], 'skipped' => ['Παραλείφθηκε', '']];

    /** @return array{per_day:int, interval:int, auto:bool, blind:bool, zones:list<string>} */
    public static function config(): array
    {
        $c = (array) (Settings::get('counts.config') ?? []);
        return [
            'per_day' => max(1, min(500, (int) ($c['per_day'] ?? 20))),
            'interval' => max(7, min(730, (int) ($c['interval'] ?? 90))),
            'auto' => (bool) ($c['auto'] ?? true),
            'blind' => (bool) ($c['blind'] ?? true),
            'zones' => array_values(array_filter(array_map('trim', (array) ($c['zones'] ?? [])))),
        ];
    }

    public static function fromInput(array $in): array
    {
        $z = preg_split('/[\s,;]+/u', (string) ($in['cc_zones'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return [
            'per_day' => max(1, min(500, (int) ($in['cc_per_day'] ?? 20))),
            'interval' => max(7, min(730, (int) ($in['cc_interval'] ?? 90))),
            'auto' => !empty($in['cc_auto']),
            'blind' => !empty($in['cc_blind']),
            'zones' => array_values(array_unique(array_map(static fn($x) => mb_strtoupper(mb_substr($x, 0, 30)), $z))),
        ];
    }

    /** Πρώτη θέση ενός είδους («D3A / D3B» → D3A). */
    public static function firstBin(?string $bin): string
    {
        $b = preg_split('#[/\\\\,;|]+#u', (string) $bin) ?: [];
        return trim((string) ($b[0] ?? ''));
    }

    /** Ζώνη μιας θέσης: γράμματα + αριθμός διαδρόμου («D3A» → D3, «A-12-3» → A-12)· χωρίς θέση → «—». */
    public static function zone(?string $bin): string
    {
        $b = mb_strtoupper(self::firstBin($bin));
        if ($b === '') {
            return '—';
        }
        return preg_match('/^[^\d]*\d+/u', $b, $m) ? rtrim($m[0], '-_. ') : mb_substr($b, 0, 2);
    }

    /** Ποσότητα που είναι μαζεμένη σε τελάρα αλλά δεν έχει εκτελεστεί (άρα δεν έχει φύγει ακόμη από το απόθεμα του SoftOne). */
    public static function inTotes(int $mtrl): float
    {
        return (float) App::db()->value("SELECT COALESCE(SUM(l.qty_picked), 0) FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                                          WHERE l.tenant_id = {T} AND l.mtrl = ? AND o.status = 'batched'", [$mtrl]);
    }

    /** Γνωστά είδη (από τις γραμμές παραγγελιών) με τα στοιχεία της πιο πρόσφατης γραμμής. */
    private static function items(?array $mtrls = null): array
    {
        $db = App::db();
        $w = $mtrls !== null ? ' AND mtrl IN (' . \App\Core\Db::in($mtrls) . ')' : '';
        $out = [];
        foreach ($db->all("SELECT l.mtrl, l.item_code, l.item_name, l.color, l.size, l.barcode, l.bin FROM order_lines l
                             JOIN (SELECT mtrl, MAX(id) mid FROM order_lines WHERE tenant_id = {T}$w GROUP BY mtrl) x ON x.mid = l.id
                            WHERE l.tenant_id = {T}", $mtrls ?? []) as $r) {
            $out[(int) $r['mtrl']] = $r;
        }
        return $out;
    }

    /** Είδη που ήδη είναι σε ανοιχτή λίστα ή σε μέτρηση που περιμένει έγκριση. */
    private static function busy(): array
    {
        $db = App::db();
        $b = array_map('intval', array_column($db->all("SELECT DISTINCT mtrl FROM count_tasks WHERE tenant_id = {T} AND status = 'open'"), 'mtrl'));
        foreach ($db->all("SELECT DISTINCT mtrl FROM stock_counts WHERE tenant_id = {T} AND status IN ('pending', 'sending', 'uncertain')") as $r) {
            $b[] = (int) $r['mtrl'];
        }
        return array_flip($b);
    }

    /**
     * Υποψήφια είδη με βαθμολογία προτεραιότητας.
     * @return list<array{mtrl:int, score:float, reason:string}>
     */
    public static function candidates(): array
    {
        $db = App::db();
        $c = self::config();
        $busy = self::busy();
        $since = date('Y-m-d H:i:s', strtotime('-30 days'));
        $last = [];
        foreach ($db->all('SELECT mtrl, MAX(created_at) at FROM stock_counts WHERE tenant_id = {T} GROUP BY mtrl') as $r) {
            $last[(int) $r['mtrl']] = (string) $r['at'];
        }
        foreach ($db->all("SELECT mtrl, MAX(done_at) at FROM count_tasks WHERE tenant_id = {T} AND status IN ('done', 'diff') GROUP BY mtrl") as $r) {
            $last[(int) $r['mtrl']] = max($last[(int) $r['mtrl']] ?? '', (string) $r['at']);
        }
        $issues = [];
        foreach ($db->all("SELECT mtrl, COUNT(*) n FROM stock_issues WHERE tenant_id = {T} AND status = 'open' GROUP BY mtrl") as $r) {
            $issues[(int) $r['mtrl']] = (int) $r['n'];
        }
        $short = $moved = [];
        foreach ($db->all("SELECT l.mtrl, e.result, COALESCE(SUM(e.qty), 0) q FROM pick_events e JOIN order_lines l ON l.tenant_id = {T} AND l.id = e.line_id
                            WHERE e.tenant_id = {T} AND e.at >= ? AND e.result IN ('ok', 'short') GROUP BY l.mtrl, e.result", [$since]) as $r) {
            if ($r['result'] === 'short') {
                $short[(int) $r['mtrl']] = (float) $r['q'];
            } else {
                $moved[(int) $r['mtrl']] = (float) $r['q'];
            }
        }
        $maxMoved = $moved ? max($moved) : 0.0;
        $zones = $c['zones'];
        $out = [];
        foreach (self::items() as $m => $it) {
            if (isset($busy[$m])) {
                continue;
            }
            if ($zones && !in_array(self::zone($it['bin']), $zones, true)) {
                continue;
            }
            $age = isset($last[$m]) ? (time() - strtotime($last[$m])) / 86400 : null;
            $score = 0.0;
            $reason = 'stale';
            if (isset($issues[$m])) {
                $score += 100;
                $reason = 'issue';
            }
            if (isset($short[$m])) {
                $score += 50;
                $reason = $reason === 'issue' ? $reason : 'short';
            }
            // Μετρήθηκε πρόσφατα και δεν έχει πρόβλημα: δεν χρειάζεται ξανά πριν το διάστημα επανάληψης
            if ($score === 0.0 && $age !== null && $age < $c['interval']) {
                continue;
            }
            if ($maxMoved > 0 && isset($moved[$m])) {
                $f = 30 * $moved[$m] / $maxMoved;
                $score += $f;
                if ($reason === 'stale' && $f >= 15) {
                    $reason = 'fast';
                }
            }
            if ($age === null) {
                $score += 40;
                $reason = $reason === 'stale' ? 'never' : $reason;
            } else {
                $score += min(40, 40 * $age / $c['interval']);
            }
            $out[] = ['mtrl' => $m, 'score' => round($score, 2), 'reason' => $reason, 'bin' => (string) $it['bin']];
        }
        usort($out, static fn($a, $b) => [$b['score'], $a['bin']] <=> [$a['score'], $b['bin']]);
        return $out;
    }

    /** Λίστα της ημέρας: τα $n πιο σημαντικά είδη (προστίθενται σε όσα είναι ήδη ανοιχτά). @return int πόσα προστέθηκαν */
    public static function generate(?int $n = null, bool $auto = false): int
    {
        $n ??= self::config()['per_day'];
        $pick = array_slice(self::candidates(), 0, max(0, $n));
        $added = self::add(array_column($pick, 'reason', 'mtrl'));
        Settings::setMeta('counts.generated', date('Y-m-d'));
        if ($added > 0) {
            Audit::log('counts.generate', date('Y-m-d'), ['items' => $added, 'auto' => $auto], 'Λίστα απογραφής: ' . $added . ' είδη' . ($auto ? ' (αυτόματα)' : ''), 'info', 'picking');
        }
        return $added;
    }

    /** Αυτόματη λίστα μία φορά την ημέρα (όταν ανοίγει η σελίδα της απογραφής). */
    public static function daily(): int
    {
        $c = self::config();
        if (!$c['auto'] || Settings::meta('counts.generated') === date('Y-m-d')) {
            return 0;
        }
        return self::generate($c['per_day'], true);
    }

    /**
     * Χειροκίνητη προσθήκη: κωδικός / barcode είδους, ή ζώνη / αρχή θέσης (όλα τα είδη της).
     * @return int πόσα προστέθηκαν
     */
    public static function addQuery(string $q): int
    {
        $q = trim($q);
        if ($q === '') {
            return 0;
        }
        $db = App::db();
        $m = $db->all('SELECT DISTINCT mtrl FROM order_lines WHERE tenant_id = {T} AND (item_code = ? OR barcode = ?)', [$q, $q]);
        if ($m) {
            return self::add(array_fill_keys(array_map(static fn($r) => (int) $r['mtrl'], $m), 'manual'));
        }
        $Q = mb_strtoupper($q);
        $busy = self::busy();
        $set = [];
        foreach (self::items() as $mt => $it) {
            if (!isset($busy[$mt]) && (self::zone($it['bin']) === $Q || str_starts_with(mb_strtoupper(self::firstBin($it['bin'])), $Q))) {
                $set[$mt] = 'zone';
            }
        }
        return self::add(array_slice($set, 0, 500, true));
    }

    /** @param array<int,string> $reasons mtrl → αιτία */
    private static function add(array $reasons): int
    {
        if (!$reasons) {
            return 0;
        }
        $db = App::db();
        $busy = self::busy();
        $items = self::items(array_keys($reasons));
        $n = 0;
        foreach ($reasons as $m => $why) {
            if (isset($busy[$m]) || !isset($items[$m])) {
                continue;
            }
            $it = $items[$m];
            $db->insert('count_tasks', ['mtrl' => $m, 'item_code' => $it['item_code'], 'item_name' => $it['item_name'], 'color' => $it['color'], 'size' => $it['size'],
                'barcode' => $it['barcode'], 'bin' => $it['bin'], 'zone' => self::zone($it['bin']), 'reason' => isset(self::REASONS[$why]) ? $why : 'manual',
                'due' => date('Y-m-d'), 'status' => 'open', 'created_by' => Auth::id(), 'created_at' => now()]);
            $n++;
        }
        return $n;
    }

    /** Ανοιχτές εργασίες, ταξινομημένες ανά ζώνη και θέση (διαδρομή στο ράφι). */
    public static function open(): array
    {
        $rows = App::db()->all("SELECT t.*, s.qty AS stock_qty FROM count_tasks t LEFT JOIN stock s ON s.tenant_id = {T} AND s.mtrl = t.mtrl
                                 WHERE t.tenant_id = {T} AND t.status = 'open' ORDER BY t.zone, t.bin, t.item_code, t.id");
        foreach ($rows as &$r) {
            $r['in_totes_now'] = self::inTotes((int) $r['mtrl']);
        }
        unset($r);
        return $rows;
    }

    /**
     * Καταχώριση μέτρησης: $shelf = όσα βρέθηκαν στο ράφι. Τα μαζεμένα (σε τελάρα, όχι εκτελεσμένα) προστίθενται αυτόματα,
     * γιατί για το SoftOne είναι ακόμη στην αποθήκη.
     * @return array{status:string, diff:float, shelf:float, in_totes:float, system:?float, count:?array}
     */
    public static function submit(int $id, float $shelf, string $note = ''): array
    {
        $db = App::db();
        $t = $db->one("SELECT * FROM count_tasks WHERE tenant_id = {T} AND id = ?", [$id]) ?? throw new \RuntimeException('Η εργασία δεν βρέθηκε.');
        if ($t['status'] !== 'open') {
            throw new \RuntimeException('Το είδος έχει ήδη μετρηθεί.');
        }
        $shelf = max(0.0, round($shelf, 3));
        $mtrl = (int) $t['mtrl'];
        $totes = self::inTotes($mtrl);
        $sys = $db->value('SELECT qty FROM stock WHERE tenant_id = {T} AND mtrl = ?', [$mtrl]);
        $txt = 'Απογραφή ' . ($t['zone'] ?: '') . ': ράφι ' . StockFix::q($shelf) . ($totes > 0 ? ' + τελάρα ' . StockFix::q($totes) : '') . (trim($note) !== '' ? ' · ' . trim($note) : '');
        $r = (new StockFix())->count($mtrl, $shelf + $totes, $txt);
        $status = $r['status'] === 'nochange' ? 'done' : 'diff';
        $db->update('count_tasks', ['status' => $status, 'shelf' => $shelf, 'in_totes' => $totes, 'system_qty' => $sys, 'diff' => $r['diff'], 'count_id' => $r['id'],
            'note' => mb_substr(trim($note), 0, 255) ?: null, 'done_by' => Auth::id(), 'done_at' => now()], 'id = ?', [$id]);
        return ['status' => $status, 'diff' => (float) $r['diff'], 'shelf' => $shelf, 'in_totes' => $totes, 'system' => $sys === null ? null : (float) $sys, 'count' => $r];
    }

    public static function skip(int $id, string $why = ''): void
    {
        App::db()->run("UPDATE count_tasks SET status = 'skipped', note = ?, done_by = ?, done_at = ? WHERE tenant_id = {T} AND id = ? AND status = 'open'",
            [mb_substr(trim($why), 0, 255) ?: null, Auth::id(), now(), $id]);
    }

    /** Αφαίρεση ανοιχτών εργασιών (π.χ. λάθος ζώνη). */
    public static function clear(?string $zone = null): int
    {
        $p = [];
        $w = '';
        if ($zone !== null && $zone !== '') {
            $w = ' AND zone = ?';
            $p[] = $zone;
        }
        return App::db()->run("DELETE FROM count_tasks WHERE tenant_id = {T} AND status = 'open'$w", $p)->rowCount();
    }

    /** Ιστορικό και ακρίβεια αποθέματος για μια περίοδο. */
    public static function history(string $from, string $to, int $limit = 300): array
    {
        $db = App::db();
        $rows = $db->all("SELECT t.*, u.name AS user_name, c.status AS fix_status, c.doc AS fix_doc FROM count_tasks t
                            LEFT JOIN users u ON u.tenant_id = {T} AND u.id = t.done_by LEFT JOIN stock_counts c ON c.tenant_id = {T} AND c.id = t.count_id
                           WHERE t.tenant_id = {T} AND t.status <> 'open' AND t.done_at >= ? AND t.done_at <= ? ORDER BY t.done_at DESC LIMIT " . max(1, $limit), [$from, $to]);
        return $rows;
    }

    /** @return array{counted:int, exact:int, diff:int, skipped:int, accuracy:?float, abs:float, plus:float, minus:float, zones:array, open:int} */
    public static function stats(string $from, string $to): array
    {
        $db = App::db();
        $s = ['counted' => 0, 'exact' => 0, 'diff' => 0, 'skipped' => 0, 'abs' => 0.0, 'plus' => 0.0, 'minus' => 0.0, 'zones' => []];
        foreach ($db->all("SELECT zone, status, diff FROM count_tasks WHERE tenant_id = {T} AND status <> 'open' AND done_at >= ? AND done_at <= ?", [$from, $to]) as $r) {
            $z = (string) ($r['zone'] ?: '—');
            $s['zones'][$z] ??= ['zone' => $z, 'counted' => 0, 'exact' => 0, 'abs' => 0.0];
            if ($r['status'] === 'skipped') {
                $s['skipped']++;
                continue;
            }
            $d = (float) $r['diff'];
            $s['counted']++;
            $s['zones'][$z]['counted']++;
            if ($r['status'] === 'done') {
                $s['exact']++;
                $s['zones'][$z]['exact']++;
            } else {
                $s['diff']++;
            }
            $s['abs'] += abs($d);
            $s['zones'][$z]['abs'] += abs($d);
            $d > 0 ? $s['plus'] += $d : $s['minus'] += -$d;
        }
        $s['accuracy'] = $s['counted'] ? round(100 * $s['exact'] / $s['counted'], 1) : null;
        foreach ($s['zones'] as &$z) {
            $z['accuracy'] = $z['counted'] ? round(100 * $z['exact'] / $z['counted'], 1) : null;
        }
        unset($z);
        ksort($s['zones']);
        $s['zones'] = array_values($s['zones']);
        $s['open'] = (int) $db->value("SELECT COUNT(*) FROM count_tasks WHERE tenant_id = {T} AND status = 'open'");
        return $s;
    }
}
