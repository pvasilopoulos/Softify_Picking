<?php
declare(strict_types=1);

namespace App\Core;

/** Ρυθμίσεις που αλλάζουν από την εφαρμογή (υπερισχύουν του config.php). Τιμές JSON. */
final class Settings
{
    private static ?array $cache = null;

    public static function get(string $key): mixed
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (App::db()->all("SELECT k, v FROM settings WHERE tenant_id = {T} AND k NOT LIKE '!_%' ESCAPE '!'") as $r) {
                self::$cache[$r['k']] = json_decode((string) $r['v'], true);
            }
        }
        return self::$cache[$key] ?? null;
    }

    public static function set(string $key, mixed $value): void
    {
        Audit::settingChanged($key, self::get($key), json_decode((string) json_encode($value, JSON_UNESCAPED_UNICODE), true));
        App::db()->upsert('settings', ['k' => $key, 'v' => json_encode($value, JSON_UNESCAPED_UNICODE)], ['k']);
        self::$cache = null;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    public static function forget(string $key): void
    {
        App::db()->run('DELETE FROM settings WHERE tenant_id = {T} AND k = ?', [$key]);
        self::$cache = null;
    }

    public static function meta(string $key): ?string
    {
        $v = App::db()->value('SELECT v FROM settings WHERE tenant_id = {T} AND k = ?', ['_' . $key]);
        return $v === null ? null : (string) $v;
    }

    public static function setMeta(string $key, string $value): void
    {
        App::db()->upsert('settings', ['k' => '_' . $key, 'v' => $value], ['k']);
    }
}
