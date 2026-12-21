<?php
declare(strict_types=1);

namespace App\Services;

use App\Carriers\CarrierException;
use App\Carriers\Carriers;
use App\Carriers\TestCarrier;
use App\Carriers\Tracks;
use App\Core\App;
use App\Core\Auth;
use App\Core\Settings;

/**
 * Παρακολούθηση αποστολών: η τελευταία κατάσταση κάθε voucher από το API του μεταφορέα.
 * Ανανεώνεται από το cron (bin/sync.php) και χειροκίνητα από την οθόνη Αποστολές.
 */
final class Tracking
{
    /** κατάσταση → [ετικέτα, τόνος] */
    public const STATUSES = [
        'created'   => ['Καταχωρήθηκε', 'info'],
        'transit'   => ['Σε μεταφορά', 'info'],
        'out'       => ['Σε διανομή', 'brand'],
        'locker'    => ['Σε locker / σημείο', 'brand'],
        'failed'    => ['Ανεπιτυχής παράδοση', 'bad'],
        'returning' => ['Επιστρέφει', 'warn'],
        'returned'  => ['Επεστράφη', 'bad'],
        'delivered' => ['Παραδόθηκε', 'ok'],
        'cancelled' => ['Ακυρώθηκε', 'muted'],
        'unknown'   => ['Άγνωστη', 'muted'],
    ];
    /** Τελικές: δεν ξαναρωτάμε τον μεταφορέα. */
    public const FINAL = ['delivered', 'returned', 'cancelled'];
    /** Θέλουν ενέργεια (τηλέφωνο στον πελάτη, παραλαβή επιστροφής). */
    public const PROBLEM = ['failed', 'returning', 'returned'];
    /** Χειροκίνητη σήμανση από τον χρήστη (π.χ. χειροκίνητα voucher χωρίς API). */
    public const MANUAL = ['delivered', 'failed', 'returning', 'returned', 'transit'];

    public static function config(): array
    {
        $c = (array) (Settings::get('tracking') ?: []);
        return [
            'enabled' => (bool) ($c['enabled'] ?? true),
            'minutes' => max(30, min(1440, (int) ($c['minutes'] ?? 120))),
            'stuck_days' => max(1, min(30, (int) ($c['stuck_days'] ?? 3))),
            'days' => max(7, min(90, (int) ($c['days'] ?? 30))),
        ];
    }

    public static function label(?string $s): string
    {
        return self::STATUSES[$s ?? '']['0'] ?? ($s === null ? 'Χωρίς ενημέρωση' : $s);
    }

    public static function tone(?string $s): string
    {
        return self::STATUSES[$s ?? '']['1'] ?? 'muted';
    }

    /** Ο μεταφορέας του voucher δίνει κατάσταση μέσω API (ή είναι δοκιμαστικό voucher). */
    public static function tracker(array $v): ?Tracks
    {
        if (($v['source'] ?? '') === 'test') {
            return new TestCarrier((string) $v['carrier'], '');
        }
        if (($v['source'] ?? '') !== 'live' || !in_array($v['carrier'], Carriers::LIVE, true)) {
            return null;
        }
        try {
            $c = Carriers::live((string) $v['carrier']);
        } catch (\Throwable) {
            return null;
        }
        return $c instanceof Tracks ? $c : null;
    }

    public static function canTrack(array $v): bool
    {
        return self::tracker($v) !== null;
    }

    /**
     * Ρωτά τον μεταφορέα και αποθηκεύει την κατάσταση. Επιστρέφει την απάντηση (με events) ή ρίχνει σφάλμα.
     * @return array{status:string, text:string, at:?string, events?:list<array>}
     */
    public static function refresh(array $v): array
    {
        $t = self::tracker($v) ?? throw new \RuntimeException(Carriers::name($v['carrier']) . ': δεν υπάρχει παρακολούθηση μέσω API για αυτό το voucher.');
        $db = App::db();
        $v['parcel_list'] = json_decode((string) ($v['parcel_numbers'] ?? ''), true) ?: [$v['number']];
        try {
            $r = $t->track($v);
        } catch (CarrierException | \RuntimeException $e) {
            $db->update('vouchers', ['tracked_at' => now(), 'track_error' => mb_substr($e->getMessage(), 0, 250)], 'id = ?', [$v['id']]);
            throw $e;
        }
        $st = isset(self::STATUSES[$r['status'] ?? '']) ? $r['status'] : 'unknown';
        $at = self::time($r['at'] ?? null);
        $upd = ['track_status' => $st, 'track_text' => mb_substr(trim((string) ($r['text'] ?? '')), 0, 250) ?: null, 'track_at' => $at, 'tracked_at' => now(), 'track_error' => null];
        if ($st === 'delivered' && empty($v['delivered_at'])) {
            $upd['delivered_at'] = $at ?? now();
        }
        $db->update('vouchers', $upd, 'id = ?', [$v['id']]);
        if ($st !== ($v['track_status'] ?? null)) {
            event('track', (string) $v['findoc'], ['carrier' => $v['carrier'], 'number' => $v['number'], 'from' => $v['track_status'] ?? null, 'to' => $st, 'text' => $upd['track_text']]);
        }
        return ['status' => $st, 'text' => (string) $upd['track_text'], 'at' => $at, 'events' => array_slice((array) ($r['events'] ?? []), 0, 30)];
    }

    /** «2026-12-20T14:05:00+02:00» / «20/12/2026 14:05» → 'Y-m-d H:i:s' (ώρα Ελλάδας) ή null. */
    public static function time(mixed $s): ?string
    {
        $s = trim((string) $s);
        if ($s === '') {
            return null;
        }
        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?#', $s, $m)) {
            return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[3], $m[2], $m[1], $m[4] ?? 0, $m[5] ?? 0, $m[6] ?? 0);
        }
        $ts = strtotime($s);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    /**
     * Ανανέωση από το cron: τα ενεργά voucher που δεν έχουν τελική κατάσταση και δεν ελέγχθηκαν πρόσφατα.
     * @return array{checked:int, changed:int, errors:int}
     */
    public static function tick(int $limit = 60, ?int $now = null, ?int $minutes = null): array
    {
        $cfg = self::config();
        $out = ['checked' => 0, 'changed' => 0, 'errors' => 0];
        if (!$cfg['enabled']) {
            return $out;
        }
        $now ??= time();
        $rows = App::db()->all("SELECT * FROM vouchers WHERE tenant_id = {T} AND status = 'active' AND source IN ('live', 'test')
            AND created_at >= ? AND (track_status IS NULL OR track_status NOT IN ('delivered', 'returned', 'cancelled'))
            AND (tracked_at IS NULL OR tracked_at < ?) ORDER BY COALESCE(tracked_at, '1900-01-01'), id LIMIT " . max(1, $limit),
            [date('Y-m-d H:i:s', $now - $cfg['days'] * 86400), date('Y-m-d H:i:s', $now - ($minutes ?? $cfg['minutes']) * 60)]);
        $t0 = microtime(true);
        foreach ($rows as $v) {
            if (!self::canTrack($v)) {
                continue;
            }
            $out['checked']++;
            try {
                $r = self::refresh($v);
                $out['changed'] += $r['status'] !== $v['track_status'] ? 1 : 0;
            } catch (\Throwable) {
                $out['errors']++;
            }
            if (microtime(true) - $t0 > 90) {
                break;   // ο συγχρονισμός παραγγελιών δεν περιμένει: τα υπόλοιπα στον επόμενο κύκλο
            }
        }
        if ($out['checked']) {
            Settings::setMeta('tracking_last', json_encode($out + ['at' => date('Y-m-d H:i:s', $now)]));
        }
        return $out;
    }

    /** Χειροκίνητη κατάσταση (χωρίς API ή διόρθωση). */
    public static function setManual(int $id, string $status, string $note = ''): void
    {
        if (!in_array($status, self::MANUAL, true)) {
            throw new \RuntimeException('Μη έγκυρη κατάσταση.');
        }
        $db = App::db();
        $v = $db->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Το voucher δεν βρέθηκε.');
        $by = (string) (Auth::user()['name'] ?? '');
        $upd = ['track_status' => $status, 'track_text' => 'Χειροκίνητα' . ($by !== '' ? ' από ' . $by : '') . ($note !== '' ? ': ' . $note : ''), 'track_at' => now(), 'tracked_at' => now(), 'track_error' => null];
        if ($status === 'delivered' && empty($v['delivered_at'])) {
            $upd['delivered_at'] = now();
        }
        $db->update('vouchers', $upd, 'id = ?', [$id]);
        \App\Core\Audit::log('shipment.status', (string) $v['number'], ['from' => $v['track_status'], 'to' => $status, 'note' => $note],
            'Κατάσταση αποστολής ' . $v['number'] . ': ' . self::label($status), 'info', 'shipping');
    }

    /** «Τακτοποιήθηκε»: η προβληματική αποστολή φεύγει από τη λίστα μέχρι να αλλάξει ξανά κατάσταση. */
    public static function ack(int $id, string $note = ''): void
    {
        $db = App::db();
        $v = $db->one('SELECT * FROM vouchers WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Το voucher δεν βρέθηκε.');
        $db->update('vouchers', ['track_ack' => now(), 'track_note' => $note !== '' ? mb_substr($note, 0, 250) : $v['track_note']], 'id = ?', [$id]);
        \App\Core\Audit::log('shipment.ack', (string) $v['number'], ['status' => $v['track_status'], 'note' => $note],
            'Τακτοποιήθηκε η αποστολή ' . $v['number'] . ($note !== '' ? ': ' . $note : ''), 'info', 'shipping');
    }

    /** SQL: η αποστολή θέλει ενέργεια (πρόβλημα ή κόλλησε χωρίς κίνηση) και δεν έχει τακτοποιηθεί. */
    public static function problemSql(string $a = 'v', ?int $now = null): string
    {
        $stuck = date('Y-m-d H:i:s', ($now ?? time()) - self::config()['stuck_days'] * 86400);
        return "(($a.track_status IN ('failed', 'returning', 'returned'))
                 OR ($a.track_status IN ('created', 'transit', 'out', 'locker', 'unknown') AND COALESCE($a.track_at, $a.created_at) < '$stuck'))
                AND ($a.track_ack IS NULL OR $a.track_ack < COALESCE($a.track_at, $a.created_at))";
    }

    /**
     * Λίστα αποστολών για την οθόνη. $tab: problems | active | delivered | all
     * @return array{rows:list<array>, kpi:array}
     */
    public static function list(string $tab, array $f = [], int $limit = 300, ?int $now = null): array
    {
        $db = App::db();
        $now ??= time();
        $cfg = self::config();
        $since = date('Y-m-d H:i:s', $now - $cfg['days'] * 86400);
        $where = ["v.tenant_id = {T}", "v.status = 'active'", 'v.created_at >= ?'];
        $p = [$since];
        $where[] = match ($tab) {
            'problems' => self::problemSql('v', $now),
            'active' => "(v.track_status IS NULL OR v.track_status NOT IN ('delivered', 'returned', 'cancelled'))",
            'delivered' => "v.track_status = 'delivered'",
            default => '1 = 1',
        };
        if (!empty($f['carrier'])) {
            $where[] = 'v.carrier = ?';
            $p[] = (string) $f['carrier'];
        }
        if (!empty($f['status'])) {
            $where[] = $f['status'] === 'none' ? 'v.track_status IS NULL' : 'v.track_status = ?';
            if ($f['status'] !== 'none') {
                $p[] = (string) $f['status'];
            }
        }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $where[] = '(v.number LIKE ? OR o.fincode LIKE ? OR o.customer_name LIKE ? OR o.phone LIKE ?)';
            array_push($p, "%$q%", "%$q%", "%$q%", "%$q%");
        }
        $rows = $db->all('SELECT v.*, o.fincode, o.customer_name, o.phone, o.ship_city, o.ship_zip, o.executed_at
            FROM vouchers v LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = v.findoc
            WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . ($tab === 'delivered' ? 'v.delivered_at DESC' : 'COALESCE(v.track_at, v.created_at) ASC') . ' LIMIT ' . max(1, $limit), $p);
        $today = date('Y-m-d 00:00:00', $now);
        $k = $db->one("SELECT
                SUM(CASE WHEN v.track_status IS NULL OR v.track_status IN ('created', 'transit', 'locker', 'unknown') THEN 1 ELSE 0 END) AS moving,
                SUM(CASE WHEN v.track_status = 'out' THEN 1 ELSE 0 END) AS out_today,
                SUM(CASE WHEN v.delivered_at >= ? THEN 1 ELSE 0 END) AS delivered_today,
                SUM(CASE WHEN " . self::problemSql('v', $now) . " THEN 1 ELSE 0 END) AS problems,
                SUM(CASE WHEN v.track_status = 'delivered' THEN 1 ELSE 0 END) AS delivered
              FROM vouchers v WHERE v.tenant_id = {T} AND v.status = 'active' AND v.created_at >= ?", [$today, $since]) ?? [];
        $days = $db->value("SELECT AVG(" . ($db->driver === 'mysql' ? 'TIMESTAMPDIFF(SECOND, v.created_at, v.delivered_at)' : "(julianday(v.delivered_at) - julianday(v.created_at)) * 86400") . ")
              FROM vouchers v WHERE v.tenant_id = {T} AND v.status = 'active' AND v.delivered_at IS NOT NULL AND v.created_at >= ?", [$since]);
        $kpi = array_map('intval', $k) + ['avg_days' => $days !== null ? round((float) $days / 86400, 1) : null, 'since_days' => $cfg['days']];
        return ['rows' => $rows, 'kpi' => $kpi];
    }

    /** Πόσες θέλουν ενέργεια (σήμα στο μενού). */
    public static function problemCount(): int
    {
        $since = date('Y-m-d H:i:s', time() - self::config()['days'] * 86400);
        return (int) App::db()->value("SELECT COUNT(*) FROM vouchers v WHERE v.tenant_id = {T} AND v.status = 'active' AND v.created_at >= ? AND " . self::problemSql('v'), [$since]);
    }
}
