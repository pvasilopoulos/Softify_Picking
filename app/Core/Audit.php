<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Audit log ανά module.
 * Επίπεδα ανά module (Ρυθμίσεις → Ασφάλεια): off = μόνο συμβάντα ασφαλείας · basic = επιχειρησιακά συμβάντα · full = και κάθε ενέργεια/σελίδα.
 * Τα συμβάντα ασφαλείας (αποτυχίες σύνδεσης, άρνηση πρόσβασης, αλλαγές δικαιωμάτων) καταγράφονται πάντα.
 */
final class Audit
{
    public const LEVELS = ['off' => 'Μόνο ασφάλεια', 'basic' => 'Βασικό', 'full' => 'Αναλυτικό'];
    private const DEFAULT_LEVEL = ['security' => 'full', 'users' => 'full', 'settings' => 'full'];
    /** Κλειδιά ρυθμίσεων που δεν καταγράφονται ποτέ ως τιμή */
    private const SECRET = '/pass|secret|token|key|_enc|pin|credential|apikey/i';

    private static array $settingChanges = [];
    private static bool $hooked = false;

    public static function level(string $module): string
    {
        $cfg = (array) (Settings::get('audit.modules') ?? []);
        $l = $cfg[$module] ?? self::DEFAULT_LEVEL[$module] ?? 'basic';
        return isset(self::LEVELS[$l]) ? $l : 'basic';
    }

    /**
     * @param string $level info | warn | security | debug (debug = αναλυτικό, μόνο με επίπεδο full)
     */
    public static function log(string $type, ?string $ref = null, array $data = [], ?string $summary = null, string $level = 'info', ?string $module = null, ?int $userId = null): void
    {
        $module ??= Perms::module($type);
        $ml = self::level($module);
        if ($level !== 'security' && $level !== 'warn' && ($ml === 'off' || ($level === 'debug' && $ml !== 'full'))) {
            return;
        }
        try {
            App::db()->insert('events', [
                'at' => now(), 'user_id' => $userId ?? Auth::idQuiet(), 'type' => mb_substr($type, 0, 40), 'ref' => $ref !== null ? mb_substr($ref, 0, 60) : null,
                'data' => $data ? json_encode(self::mask($data), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
                'module' => $module, 'level' => $level, 'ip' => self::ip(), 'terminal_id' => Sessions::terminalIdQuiet(), 'session_id' => $_SESSION['sess'] ?? null,
                'summary' => $summary !== null ? mb_substr($summary, 0, 255) : null,
            ]);
        } catch (\Throwable $e) {
            error_log('audit: ' . $e->getMessage());
        }
    }

    /** Καταγραφή αλλαγής ρύθμισης (συγκεντρώνονται και γράφονται ως ένα συμβάν στο τέλος του αιτήματος). */
    public static function settingChanged(string $key, mixed $old, mixed $new): void
    {
        if ($old === $new || str_starts_with($key, '_')) {
            return;
        }
        self::$settingChanges[$key] = preg_match(self::SECRET, $key) ? ['changed' => true] : ['from' => $old, 'to' => $new];
        if (!self::$hooked) {
            self::$hooked = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    public static function flush(): void
    {
        if (!self::$settingChanges) {
            return;
        }
        $keys = array_keys(self::$settingChanges);
        $mods = array_unique(array_map(static fn($k) => explode('.', $k)[0], $keys));
        self::log('settings.change', implode(',', $mods), self::$settingChanges, 'Αλλαγή ' . count($keys) . ' ρυθμίσεων: ' . mb_substr(implode(', ', $keys), 0, 200), 'info', 'settings');
        self::$settingChanges = [];
    }

    /** Αναλυτική καταγραφή αιτήματος (μόνο όταν το module είναι σε «Αναλυτικό»). */
    public static function request(string $method, string $path, ?string $perm, int $status, float $ms): void
    {
        if (preg_match('#^/(orders/sync/status|print/qz/|ws/detect|assets/|favicon)#', $path) || ($method === 'GET' && is_json_request())) {
            return;
        }
        $module = $perm ? Perms::module($perm) : Perms::module(explode('/', trim($path, '/'))[0] ?: 'system');
        if (self::level($module) !== 'full' || !Auth::idQuiet()) {
            return;
        }
        $data = ['method' => $method, 'status' => $status, 'ms' => (int) round($ms)];
        if ($method === 'POST') {
            $data['fields'] = array_values(array_diff(array_keys($_POST), ['_csrf']));
        }
        self::log($method === 'GET' ? 'page.view' : 'action', mb_substr($path, 0, 60), $data, $method . ' ' . $path, 'debug', $module);
    }

    /** Διαγραφή παλιών εγγραφών (κρατά τις τελευταίες N ημέρες· 0 = για πάντα). */
    public static function prune(): void
    {
        $days = (int) (Settings::get('audit.days') ?? 365);
        if ($days <= 0 || Settings::meta('audit_pruned') === date('Y-m-d')) {
            return;
        }
        Settings::setMeta('audit_pruned', date('Y-m-d'));
        $db = App::db();
        $cut = date('Y-m-d H:i:s', strtotime("-$days days"));
        // Σε κομμάτια, ώστε σε εκατομμύρια εγγραφές να μην κλειδώνει ο πίνακας
        $db->deleteChunked('events', 'tenant_id = {T} AND at < ?', [$cut]);
        $db->deleteChunked('user_sessions', 'tenant_id = {T} AND ended_at IS NOT NULL AND ended_at < ?', [$cut]);
        // Log κλήσεων SoftOne (μεγάλα request/response): κρατά λιγότερες ημέρες
        $s1 = (int) (Settings::get('soft1.log_days') ?? 30);
        if ($s1 > 0) {
            $db->deleteChunked('soft1_log', 'tenant_id = {T} AND at < ?', [date('Y-m-d H:i:s', strtotime("-$s1 days"))]);
        }
    }

    public static function ip(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        return $ip === '::1' ? '127.0.0.1' : $ip;
    }

    private static function mask(array $d): array
    {
        foreach ($d as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET, $k) && !in_array($k, ['changed'], true) && !is_array($v)) {
                $d[$k] = '••••';
            } elseif (is_array($v)) {
                $d[$k] = self::mask($v);
            }
        }
        return $d;
    }
}
