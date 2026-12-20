<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Settings;

/**
 * Καθημερινή αναφορά PDF στο email των υπευθύνων: παραγγελίες, picking, συσκευασία, εκτέλεση, ελλείψεις, ομάδα, απογραφή.
 * Στέλνεται από τον συγχρονισμό (bin/sync.php — cron ή background) όταν περάσει η ώρα αποστολής, μία φορά την ημέρα ανά εταιρεία.
 */
final class Report
{
    public const SECTIONS = ['flow' => 'Ροή ημέρας (παραγγελίες, picking, συσκευασία, εκτέλεση)', 'team' => 'Παραγωγικότητα ομάδας', 'short' => 'Ελλείψεις & αποκλίσεις',
        'counts' => 'Απογραφή', 'hours' => 'Φόρτος ανά ώρα', 'ai' => 'Κόστος AI'];
    public const DAY = ['today' => 'Η ημέρα της αποστολής (π.χ. στις 20:00 για το σήμερα)', 'yesterday' => 'Η προηγούμενη ημέρα (π.χ. στις 07:00 για το χθες)'];
    public const WEEKDAYS = [1 => 'Δε', 2 => 'Τρ', 3 => 'Τε', 4 => 'Πε', 5 => 'Πα', 6 => 'Σα', 7 => 'Κυ'];

    /** @return array{enabled:bool, to:string, time:string, days:list<int>, day:string, sections:list<string>} */
    public static function config(): array
    {
        $c = (array) (Settings::get('report.config') ?? []);
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($c['time'] ?? '')) ? (string) $c['time'] : '20:00';
        return [
            'enabled' => (bool) ($c['enabled'] ?? false),
            'to' => (string) ($c['to'] ?? ''),
            'time' => $time,
            'days' => array_values(array_intersect(array_map('intval', (array) ($c['days'] ?? [1, 2, 3, 4, 5, 6])), array_keys(self::WEEKDAYS))),
            'day' => isset(self::DAY[$c['day'] ?? '']) ? (string) $c['day'] : 'today',
            'sections' => array_values(array_intersect((array) ($c['sections'] ?? array_keys(self::SECTIONS)), array_keys(self::SECTIONS))),
        ];
    }

    public static function fromInput(array $in): array
    {
        $time = (string) ($in['rep_time'] ?? '');
        return [
            'enabled' => !empty($in['rep_enabled']),
            'to' => implode(', ', Mailer::parse((string) ($in['rep_to'] ?? ''))),
            'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '20:00',
            'days' => array_values(array_intersect(array_map('intval', (array) ($in['rep_days'] ?? [])), array_keys(self::WEEKDAYS))),
            'day' => isset(self::DAY[$in['rep_day'] ?? '']) ? (string) $in['rep_day'] : 'today',
            'sections' => array_values(array_intersect((array) ($in['rep_sections'] ?? []), array_keys(self::SECTIONS))),
        ];
    }

    /** Ποια ημέρα καλύπτει η αποστολή της στιγμής $now. */
    public static function dayFor(?int $now = null): string
    {
        $now ??= time();
        return self::config()['day'] === 'yesterday' ? date('Y-m-d', $now - 86400) : date('Y-m-d', $now);
    }

    /** Πρέπει να σταλεί τώρα; (ενεργή, με παραλήπτες, σωστή ημέρα, πέρασε η ώρα, δεν στάλθηκε σήμερα, όχι νέα απόπειρα μέσα σε 30′) */
    public static function due(?int $now = null): bool
    {
        $now ??= time();
        $c = self::config();
        if (!$c['enabled'] || !Mailer::parse($c['to']) || !in_array((int) date('N', $now), $c['days'], true) || date('H:i', $now) < $c['time']) {
            return false;
        }
        if (Settings::meta('report.sent') === date('Y-m-d', $now)) {
            return false;
        }
        $try = (string) (Settings::meta('report.try') ?? '');
        return $try === '' || $now - (int) strtotime($try) >= 1800;
    }

    /** Από τον συγχρονισμό: στέλνει αν είναι η ώρα. Δεν πετά ποτέ εξαίρεση (δεν σταματά τον συγχρονισμό). */
    public static function tick(?int $now = null): ?string
    {
        try {
            if (!self::due($now)) {
                return null;
            }
            Settings::setMeta('report.try', date('Y-m-d H:i:s', $now ?? time()));
            self::send(self::dayFor($now), null, true);
            Settings::setMeta('report.sent', date('Y-m-d', $now ?? time()));
            return 'sent';
        } catch (\Throwable $e) {
            Settings::setMeta('report.error', date('Y-m-d H:i') . ' · ' . mb_substr($e->getMessage(), 0, 200));
            Audit::log('report.error', date('Y-m-d'), ['error' => mb_substr($e->getMessage(), 0, 200)], 'Η καθημερινή αναφορά δεν στάλθηκε: ' . mb_substr($e->getMessage(), 0, 150), 'warning', 'settings');
            return 'error';
        }
    }

    /** Αποστολή της αναφοράς μιας ημέρας (σε $to ή στους παραλήπτες των ρυθμίσεων). */
    public static function send(string $day, ?array $to = null, bool $auto = false): array
    {
        $to ??= Mailer::parse(self::config()['to']);
        $d = self::data($day);
        $name = 'anafora-' . $day . '.pdf';
        Mailer::send($to, 'Αναφορά ημέρας ' . date('d/m/Y', strtotime($day)) . ' · ' . \App\Core\Brand::title(), self::email($d), [$name => self::pdf($d)]);
        Settings::setMeta('report.error', '');
        Audit::log('report.sent', $day, ['to' => $to, 'auto' => $auto], 'Αναφορά ημέρας ' . date('d/m/Y', strtotime($day)) . ' → ' . implode(', ', $to) . ($auto ? ' (αυτόματα)' : ''), 'info', 'settings');
        return $to;
    }

    /** Όλα τα στοιχεία μιας ημέρας. */
    public static function data(string $day): array
    {
        $db = App::db();
        $a = $day . ' 00:00:00';
        $b = $day . ' 23:59:59';
        $one = static fn(string $sql, array $p = []) => (float) ($db->value($sql, $p) ?? 0);
        $flow = [
            'new' => (int) $one('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND trndate >= ? AND trndate <= ?', [$a, $b]),
            'batches' => (int) $one('SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND created_at >= ? AND created_at <= ?', [$a, $b]),
            'picked' => $one("SELECT COALESCE(SUM(qty), 0) FROM pick_events WHERE tenant_id = {T} AND result = 'ok' AND at >= ? AND at <= ?", [$a, $b]),
            'short' => $one("SELECT COALESCE(SUM(qty), 0) FROM pick_events WHERE tenant_id = {T} AND result = 'short' AND at >= ? AND at <= ?", [$a, $b]),
            'packed' => (int) $one('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND packed_at >= ? AND packed_at <= ?', [$a, $b]),
            'executed' => (int) $one('SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND executed_at >= ? AND executed_at <= ?', [$a, $b]),
            'vouchers' => (int) $one("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'voucher' AND at >= ? AND at <= ?", [$a, $b]),
            'open' => (int) $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
            'in_batch' => (int) $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched'"),
            'decisions' => (int) $one('SELECT COUNT(*) FROM short_decisions WHERE tenant_id = {T} AND created_at >= ? AND created_at <= ?', [$a, $b]),
        ];
        $shortItems = $db->all("SELECT MAX(l.item_code) code, MAX(l.item_name) name, MAX(l.color) color, MAX(l.size) size, MAX(l.bin) bin, SUM(e.qty) q
                                  FROM pick_events e JOIN order_lines l ON l.tenant_id = {T} AND l.id = e.line_id
                                 WHERE e.tenant_id = {T} AND e.result = 'short' AND e.at >= ? AND e.at <= ? GROUP BY l.mtrl ORDER BY q DESC LIMIT 10", [$a, $b]);
        $issues = (int) $one("SELECT COUNT(DISTINCT mtrl) FROM stock_issues WHERE tenant_id = {T} AND status = 'open'");
        $fixes = (int) $one("SELECT COUNT(*) FROM stock_counts WHERE tenant_id = {T} AND status = 'pending'");
        $range = ['from' => $a, 'to' => $b];
        $team = Team::report($range);
        $ai = 0.0;
        try {
            $ai = $one('SELECT COALESCE(SUM(cost), 0) FROM ai_runs WHERE tenant_id = {T} AND created_at >= ? AND created_at <= ?', [$a, $b]);
        } catch (\Throwable) {
        }
        return ['day' => $day, 'flow' => $flow, 'short_items' => $shortItems, 'issues' => $issues, 'fixes' => $fixes, 'team' => $team,
            'counts' => CycleCount::stats($a, $b), 'ai' => $ai, 'sections' => self::config()['sections'], 'brand' => \App\Core\Brand::title(), 'color' => \App\Core\Brand::color(),
            'at' => date('d/m/Y H:i')];
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');
    }

    /** Η αναφορά σε HTML (για PDF). */
    public static function html(array $d): string
    {
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $n = self::n(...);
        $S = array_flip($d['sections']);
        $f = $d['flow'];
        $c = $e($d['color']);
        $kpi = static fn(string $l, string $v, string $sub = '') => '<td class="k"><small>' . $l . '</small><b>' . $v . '</b>' . ($sub !== '' ? '<i>' . $sub . '</i>' : '') . '</td>';
        $h = '<!doctype html><html><head><meta charset="utf-8"><style>
            @page{margin:26px 30px}body{font-family:"DejaVu Sans",sans-serif;font-size:10px;color:#1d2433}
            h1{font-size:18px;margin:0}h2{font-size:12.5px;margin:18px 0 6px;padding-bottom:3px;border-bottom:2px solid ' . $c . ';color:#1d2433}
            .top{width:100%;border-collapse:collapse}.top td{vertical-align:bottom}.muted{color:#6b7385}
            table.kp{width:100%;border-collapse:separate;border-spacing:5px 0;margin:0 -5px}
            td.k{background:#f3f4f8;border-radius:6px;padding:7px 9px;width:20%}td.k small{display:block;color:#6b7385;font-size:8.5px}td.k b{display:block;font-size:16px;margin-top:2px}td.k i{display:block;font-style:normal;color:#6b7385;font-size:8.5px}
            table.t{width:100%;border-collapse:collapse}table.t th{text-align:left;font-size:8.5px;color:#6b7385;text-transform:uppercase;border-bottom:1px solid #d9dce5;padding:4px 5px}
            table.t td{padding:4px 5px;border-bottom:1px solid #eceef3}.r{text-align:right}.bad{color:#c2410c}.ok{color:#15803d}
            .bar{height:7px;background:' . $c . ';border-radius:2px}.bars td{vertical-align:bottom;text-align:center;font-size:7.5px;color:#6b7385;padding:0 1px}
            .foot{margin-top:18px;font-size:8px;color:#8a91a1}
        </style></head><body>';
        $h .= '<table class="top"><tr><td><h1>Αναφορά ημέρας ' . $e(date('d/m/Y', strtotime($d['day']))) . '</h1><div class="muted">' . $e($d['brand']) . ' · ' . $e(['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'][(int) date('w', strtotime($d['day']))]) . '</div></td>'
            . '<td class="r muted">Δημιουργήθηκε ' . $e($d['at']) . '</td></tr></table>';
        if (isset($S['flow'])) {
            $h .= '<h2>Ροή ημέρας</h2><table class="kp"><tr>' . $kpi('Νέες παραγγελίες', (string) $f['new']) . $kpi('Picking (batches)', (string) $f['batches'])
                . $kpi('Τεμάχια μαζεύτηκαν', $n($f['picked']), $f['short'] > 0 ? $n($f['short']) . ' σε έλλειψη' : 'χωρίς ελλείψεις')
                . $kpi('Συσκευάστηκαν', (string) $f['packed']) . $kpi('Εκτελέστηκαν', (string) $f['executed'], $f['vouchers'] . ' vouchers') . '</tr></table>'
                . '<p class="muted" style="margin:6px 0 0">Τώρα σε αναμονή: <b>' . $f['open'] . '</b> παραγγελίες προς picking · <b>' . $f['in_batch'] . '</b> σε picking / συσκευασία'
                . ($f['decisions'] ? ' · ' . $f['decisions'] . ' αποφάσεις για ελλείψεις' : '') . '.</p>';
        }
        if (isset($S['team'])) {
            $t = $d['team'];
            $h .= '<h2>Παραγωγικότητα ομάδας</h2>';
            if (!$t['users']) {
                $h .= '<p class="muted">Δεν υπάρχει δραστηριότητα.</p>';
            } else {
                $h .= '<table class="t"><tr><th>Χρήστης</th><th class="r">Τεμάχια</th><th class="r">Τεμ./ώρα</th><th class="r">vs μ.ό.</th><th class="r">Ακρίβεια</th><th class="r">Ελλείψεις</th><th class="r">Picking</th><th class="r">Συσκευασίες</th><th class="r">Εκτελέσεις</th><th class="r">Ώρες</th></tr>';
                foreach ($t['users'] as $u) {
                    $vs = $u['vs'] === null ? '—' : ($u['vs'] >= 0 ? '+' : '') . $u['vs'] . '%';
                    $h .= '<tr><td>' . $e($u['name']) . '</td><td class="r">' . $n($u['picked']) . '</td><td class="r">' . ($u['per_hour'] ?? '—') . '</td><td class="r ' . ($u['vs'] === null ? '' : ($u['vs'] >= 0 ? 'ok' : 'bad')) . '">' . $vs . '</td>'
                        . '<td class="r">' . ($u['accuracy'] === null ? '—' : $u['accuracy'] . '%') . '</td><td class="r">' . ($u['short'] > 0 ? $n($u['short']) : '—') . '</td><td class="r">' . $u['batches'] . '</td>'
                        . '<td class="r">' . $u['packed'] . '</td><td class="r">' . $u['executed'] . '</td><td class="r">' . $n($u['hours']) . '</td></tr>';
                }
                $T = $t['total'];
                $h .= '<tr><td><b>Σύνολο (' . $T['people'] . ')</b></td><td class="r"><b>' . $n($T['picked']) . '</b></td><td class="r"><b>' . ($T['per_hour'] ?? '—') . '</b></td><td></td><td class="r"><b>' . ($T['accuracy'] === null ? '—' : $T['accuracy'] . '%') . '</b></td>'
                    . '<td class="r">' . ($T['short'] > 0 ? $n($T['short']) : '—') . '</td><td class="r">' . $T['batches'] . '</td><td class="r">' . $T['packed'] . '</td><td class="r">' . $T['executed'] . '</td><td class="r">' . $n(round($T['pick_secs'] / 3600, 1)) . '</td></tr></table>'
                    . '<p class="muted" style="margin:4px 0 0">Τεμ./ώρα: στον ενεργό χρόνο picking (διαλείμματα άνω των 10′ δεν μετρούν). Ακρίβεια: σωστές σαρώσεις προς όλες.</p>';
            }
        }
        if (isset($S['hours'])) {
            $hrs = $d['team']['hours'];
            $max = max(1.0, ...array_map(static fn($x) => (float) $x['picked'], $hrs));
            $from = 24;
            $to = -1;
            foreach ($hrs as $i => $x) {
                if ($x['picked'] > 0 || $x['packed'] > 0 || $x['orders'] > 0) {
                    $from = min($from, $i);
                    $to = max($to, $i);
                }
            }
            if ($to >= 0) {
                $h .= '<h2>Φόρτος ανά ώρα <span class="muted" style="font-weight:normal">· τεμάχια που μαζεύτηκαν</span></h2><table class="bars" style="width:100%;border-collapse:collapse"><tr style="height:70px">';
                for ($i = $from; $i <= $to; $i++) {
                    $hh = (int) round(64 * $hrs[$i]['picked'] / $max);
                    $h .= '<td>' . ($hrs[$i]['picked'] > 0 ? $n($hrs[$i]['picked']) . '<div class="bar" style="height:' . max(2, $hh) . 'px"></div>' : '') . '</td>';
                }
                $h .= '</tr><tr>';
                for ($i = $from; $i <= $to; $i++) {
                    $h .= '<td>' . sprintf('%02d', $i) . '</td>';
                }
                $h .= '</tr></table>';
            }
        }
        if (isset($S['short'])) {
            $h .= '<h2>Ελλείψεις &amp; αποκλίσεις</h2><p style="margin:0 0 5px">Ανοιχτές αποκλίσεις αποθέματος: <b>' . $d['issues'] . '</b> είδη · διορθώσεις που περιμένουν έγκριση: <b>' . $d['fixes'] . '</b></p>';
            if ($d['short_items']) {
                $h .= '<table class="t"><tr><th>Είδος</th><th>Χρώμα / μέγεθος</th><th>Θέση</th><th class="r">Έλλειψη</th></tr>';
                foreach ($d['short_items'] as $s) {
                    $h .= '<tr><td>' . $e($s['name'] ?: $s['code']) . ' <span class="muted">' . $e($s['code']) . '</span></td><td>' . $e(trim($s['color'] . ' · ' . $s['size'], ' ·')) . '</td><td>' . $e($s['bin']) . '</td><td class="r bad">' . $n((float) $s['q']) . '</td></tr>';
                }
                $h .= '</table>';
            } else {
                $h .= '<p class="muted">Καμία έλλειψη στο picking της ημέρας.</p>';
            }
        }
        if (isset($S['counts'])) {
            $cs = $d['counts'];
            $h .= '<h2>Απογραφή</h2>';
            if (!$cs['counted'] && !$cs['skipped']) {
                $h .= '<p class="muted">Δεν έγιναν καταμετρήσεις' . ($cs['open'] ? ' · ' . $cs['open'] . ' είδη περιμένουν στη λίστα' : '') . '.</p>';
            } else {
                $h .= '<table class="kp"><tr>' . $kpi('Είδη μετρήθηκαν', (string) $cs['counted'], $cs['skipped'] ? $cs['skipped'] . ' παραλείφθηκαν' : '') . $kpi('Ακρίβεια αποθέματος', $cs['accuracy'] === null ? '—' : $cs['accuracy'] . '%', $cs['exact'] . ' σωστά')
                    . $kpi('Με διαφορά', (string) $cs['diff'], '+' . $n($cs['plus']) . ' / −' . $n($cs['minus']) . ' τεμ.') . $kpi('Περιμένουν', (string) $cs['open'], 'στη λίστα') . '</tr></table>';
            }
        }
        if (isset($S['ai']) && $d['ai'] > 0) {
            $h .= '<h2>AI</h2><p>Κόστος ημέρας: <b>$' . number_format($d['ai'], 2) . '</b></p>';
        }
        return $h . '<div class="foot">' . $e($d['brand']) . ' · αυτόματη αναφορά · οι ρυθμίσεις της είναι στις Ρυθμίσεις → Αναφορές &amp; email</div></body></html>';
    }

    /** Σύντομο σώμα email (η πλήρης αναφορά είναι στο συνημμένο PDF). */
    public static function email(array $d): string
    {
        $f = $d['flow'];
        $t = $d['team']['total'];
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $row = static fn(string $l, string $v) => '<tr><td style="padding:3px 14px 3px 0;color:#6b7385">' . $l . '</td><td style="padding:3px 0"><b>' . $v . '</b></td></tr>';
        return '<div style="font-family:Arial,sans-serif;font-size:14px;color:#1d2433"><h2 style="margin:0 0 4px">Αναφορά ημέρας ' . $e(date('d/m/Y', strtotime($d['day']))) . '</h2>'
            . '<div style="color:#6b7385;margin-bottom:12px">' . $e($d['brand']) . '</div><table>'
            . $row('Νέες παραγγελίες', (string) $f['new']) . $row('Τεμάχια μαζεύτηκαν', self::n($f['picked']) . ($f['short'] > 0 ? ' (' . self::n($f['short']) . ' σε έλλειψη)' : ''))
            . $row('Συσκευάστηκαν / εκτελέστηκαν', $f['packed'] . ' / ' . $f['executed']) . $row('Τεμ./ώρα ομάδας', (string) ($t['per_hour'] ?? '—'))
            . $row('Σε αναμονή τώρα', $f['open'] . ' προς picking · ' . $f['in_batch'] . ' σε picking') . '</table>'
            . '<p style="color:#6b7385;margin-top:14px">Η πλήρης αναφορά είναι στο συνημμένο PDF.</p></div>';
    }

    /** PDF (dompdf, γραμματοσειρά DejaVu για ελληνικά). */
    public static function pdf(array $d): string
    {
        if (!class_exists(\Dompdf\Dompdf::class) && (!vendor_load() || !class_exists(\Dompdf\Dompdf::class))) {
            throw new \RuntimeException('Λείπει η βιβλιοθήκη dompdf (φάκελος vendor) στον server — ανεβάστε το πλήρες πακέτο.');
        }
        $cache = ROOT . '/storage/dompdf';
        if (!is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }
        $o = new \Dompdf\Options();
        $o->setIsRemoteEnabled(false);
        $o->setIsPhpEnabled(false);
        $o->setDefaultFont('DejaVu Sans');
        $o->setFontCache($cache);
        $o->setTempDir($cache);
        $pdf = new \Dompdf\Dompdf($o);
        $pdf->loadHtml(self::html($d), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        return (string) $pdf->output();
    }
}
