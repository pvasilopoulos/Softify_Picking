<?php
declare(strict_types=1);

namespace App\Core;

use App\Soft1\Client;
use App\Soft1\DemoClient;
use App\Soft1\HttpClient;

/** Κεντρικό σημείο πρόσβασης: ρυθμίσεις, βάση, SoftOne. */
final class App
{
    private static array $config = [];
    private static ?Db $db = null;
    private static ?Client $soft1 = null;
    /** Ρυθμίσεις του config.php που ισχύουν για όλα τα tenants */
    private const SHARED = ['soft1.timeout', 'soft1.module', 'soft1.refid', 'soft1.api', 'soft1.auth'];

    public static function boot(array $config): void
    {
        self::$config = $config;
        date_default_timezone_set($config['app']['timezone'] ?? 'Europe/Athens');
        mb_internal_encoding('UTF-8');
    }

    /** Τιμή ρύθμισης με διαδρομή «a.b.c». Οι ρυθμίσεις της βάσης (settings) υπερισχύουν του αρχείου. */
    public static function config(string $key, mixed $default = null): mixed
    {
        if (str_starts_with($key, 'soft1.') || str_starts_with($key, 'app.')) {
            $override = Settings::get($key);
            if ($override !== null) {
                return $override;
            }
            // Άλλες εταιρείες (tenants) δεν κληρονομούν σύνδεση SoftOne / στοιχεία εταιρείας από το config.php της κύριας
            if (Tenant::id() > 1 && !in_array($key, self::SHARED, true)
                && (str_starts_with($key, 'soft1.') || str_starts_with($key, 'app.company_'))) {
                return $key === 'soft1.mode' ? 'demo' : $default;
            }
        }
        $v = self::$config;
        foreach (explode('.', $key) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return $default;
            }
            $v = $v[$k];
        }
        return $v;
    }

    public static function db(): Db
    {
        if (self::$db === null) {
            self::$db = Db::connect(self::$config['db']);
            Schema::migrate(self::$db);
            Tenant::unguarded(static fn() => Modules::migrate(self::$db));
        }
        return self::$db;
    }

    public static function soft1(): Client
    {
        return self::$soft1 ??= self::config('soft1.mode') === 'live'
            ? new HttpClient(fn(string $k) => $k === 'password'
                ? (Crypto::decrypt(Settings::get('soft1.password_enc')) ?? self::config('soft1.password'))
                : self::config('soft1.' . $k))
            : new DemoClient();
    }

    /** Νέες ρυθμίσεις (π.χ. μετά τον οδηγό εγκατάστασης): νέα σύνδεση στη βάση. */
    public static function reboot(array $config): void
    {
        self::boot($config);
        self::$db = null;
        self::$soft1 = null;
    }

    public static function resetSoft1(): void
    {
        self::$soft1 = null;
    }
}
