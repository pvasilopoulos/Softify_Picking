<?php
declare(strict_types=1);

namespace App\Core;

/** Κρυπτογράφηση μυστικών (AES-256-GCM) με κλειδί στο storage/app.key — κρατήστε αντίγραφο του αρχείου. */
final class Crypto
{
    /** Υλικό κλειδιού για παράγωγα (π.χ. Install ID) — ποτέ το ίδιο το κλειδί. */
    public static function keyMaterial(): string
    {
        return hash_hmac('sha256', 'derive', self::key());
    }

    private static function key(): string
    {
        $f = ROOT . '/storage/app.key';
        if (!is_file($f)) {
            file_put_contents($f, base64_encode(random_bytes(32)), LOCK_EX);
            @chmod($f, 0600);
        }
        return base64_decode(trim((string) file_get_contents($f)));
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $enc): ?string
    {
        if (!$enc || !str_starts_with($enc, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($enc, 3));
        $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $p === false ? null : $p;
    }
}
