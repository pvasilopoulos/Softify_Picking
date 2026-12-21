<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Brand;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\Cutoff;
use App\Services\Team;
use App\Services\Tracking;

/**
 * Οθόνη αποθήκης (TV): μεγάλη οθόνη στον τοίχο, χωρίς σύνδεση χρήστη, με μυστικό σύνδεσμο.
 * Ο σύνδεσμος είναι /tv/{εταιρεία}.{token}· ακυρώνεται από τις Ρυθμίσεις → Αποστολές & οθόνη.
 */
final class TvController
{
    public static function config(): array
    {
        $c = (array) (Settings::get('tv') ?: []);
        // Module «Οθόνη αποθήκης» ανενεργό: ο σύνδεσμος δεν ανοίγει (404)
        return ['token' => \App\Core\Modules::on('tv') ? (string) ($c['token'] ?? '') : '', 'names' => (bool) ($c['names'] ?? true), 'title' => (string) ($c['title'] ?? '')];
    }

    public static function url(): ?string
    {
        $c = self::config();
        return $c['token'] !== '' ? '/tv/' . Tenant::id() . '.' . $c['token'] : null;
    }

    /** Νέος σύνδεσμος (ο παλιός σταματά να δουλεύει) ή απενεργοποίηση. */
    public static function setToken(bool $on): void
    {
        Settings::set('tv', ['token' => $on ? bin2hex(random_bytes(16)) : ''] + self::config());
        \App\Core\Audit::log('tv.link', $on ? 'new' : 'off', [], $on ? 'Νέος σύνδεσμος οθόνης αποθήκης' : 'Απενεργοποίηση οθόνης αποθήκης', 'security', 'settings');
    }

    /** Έλεγχος κλειδιού και επιλογή εταιρείας· 404 χωρίς λεπτομέρειες αν δεν ταιριάζει. */
    private function auth(string $key): void
    {
        if (!preg_match('/^(\d{1,9})\.([a-f0-9]{32})$/', $key, $m) || !($t = Tenant::find((int) $m[1])) || !(int) $t['active']) {
            abort(404);
        }
        Tenant::set((int) $m[1]);
        $tok = self::config()['token'];
        if ($tok === '' || !hash_equals($tok, $m[2])) {
            abort(404);
        }
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
    }

    public function show(string $key): never
    {
        $this->auth($key);
        $c = self::config();
        header('Content-Type: text/html; charset=utf-8');
        echo partial('tv/show', ['key' => $key, 'title' => $c['title'] !== '' ? $c['title'] : Brand::title(), 'color' => Brand::color(), 'd' => self::snapshot()]);
        exit;
    }

    public function data(string $key): never
    {
        $this->auth($key);
        header('Cache-Control: no-store');
        // Γρήγορος έλεγχος: αν δεν άλλαξε τίποτα από την έκδοση v, μόνο η έκδοση (η οθόνη ρωτά συχνά)
        $v = \App\Services\Live::version();
        if (input('v') !== null && (int) input('v') === $v) {
            json_out(['same' => true, 'v' => $v]);
        }
        json_out(['v' => $v] + self::snapshot());
    }

    /** Όλα τα νούμερα της οθόνης. */
    public static function snapshot(?int $now = null): array
    {
        $now ??= time();
        $db = App::db();
        $today = date('Y-m-d 00:00:00', $now);
        $one = static fn(string $sql, array $p = []) => (int) ($db->value($sql, $p) ?? 0);
        $flow = [
            'ready' => $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'full'"),
            'partial' => $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open' AND availability = 'partial'"),
            'picking' => $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched' AND packed_at IS NULL"),
            'packed' => $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'batched' AND packed_at IS NOT NULL"),
            'sent' => $one("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'executed' AND executed_at >= ?", [$today]),
        ];
        $r = ['from' => $today, 'to' => date('Y-m-d 23:59:59', $now)];
        $team = Team::report($r);
        $hours = array_map(static fn($h) => (int) round($h['picked']), Team::hours($r));
        $cut = array_map(static fn($b) => ['name' => $b['name'], 'time' => $b['time'], 'today' => $b['today'], 'left' => Cutoff::label($b, $now), 'tone' => $b['tone'],
            'todo' => $b['todo'], 'picking' => $b['picking'], 'packed' => $b['packed'], 'sent' => $b['sent']], array_slice(Cutoff::board($now), 0, 6));
        $names = self::config()['names'];
        $people = array_slice(array_values(array_filter($team['users'], static fn($u) => $u['picked'] > 0 || $u['executed'] > 0)), 0, 6);
        usort($people, static fn($a, $b) => $b['picked'] <=> $a['picked']);
        $ship = ['problems' => 0, 'delivered' => 0];
        try {
            $ship['problems'] = Tracking::problemCount();
            $ship['delivered'] = $one('SELECT COUNT(*) FROM vouchers WHERE tenant_id = {T} AND delivered_at >= ?', [$today]);
        } catch (\Throwable) {
        }
        return [
            'at' => date('H:i', $now), 'date' => date('d/m/Y', $now), 'flow' => $flow, 'cutoffs' => $cut, 'hours' => $hours, 'hour' => (int) date('G', $now),
            'total' => ['picked' => (int) round($team['total']['picked']), 'per_hour' => $team['total']['per_hour'], 'accuracy' => $team['total']['accuracy'],
                'people' => $team['total']['people'], 'vouchers' => $team['total']['vouchers']],
            'people' => array_map(static fn($u, $i) => ['name' => $names ? (string) $u['name'] : 'Picker ' . ($i + 1), 'picked' => (int) round($u['picked']),
                'per_hour' => $u['per_hour'], 'executed' => (int) $u['executed']], $people, array_keys($people)),
            'ship' => $ship,
        ];
    }
}
