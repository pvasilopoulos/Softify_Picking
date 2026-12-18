<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Κοινές ρυθμίσεις cURL για ταχύτητα:
 * - ένα handle ανά host μέσα στην ίδια αίτηση: ξαναχρησιμοποιεί τη σύνδεση (χωρίς νέο DNS / TCP / TLS handshake),
 *   π.χ. login → δημιουργία voucher → ετικέτα ή Login → μετασχηματισμός στο SoftOne
 * - χωρίς «Expect: 100-continue»: αλλιώς το cURL περιμένει έως 1″ πριν στείλει κάθε σώμα > 1KB
 * - HTTP/2 όπου υποστηρίζεται, TCP keep-alive, αποσυμπίεση gzip
 * Καταγράφει διάρκεια ανά κλήση (για διάγνωση ταχύτητας).
 */
final class Curl
{
    /** @var array<string, \CurlHandle> */
    private static array $handles = [];
    /** @var list<array{host:string, ms:int, status:int}> */
    public static array $stats = [];

    /** Handle για το URL (ίδιος host → ίδιο handle, καθαρές ρυθμίσεις, ζωντανή σύνδεση). */
    public static function handle(string $url): \CurlHandle
    {
        $p = parse_url($url) ?: [];
        $key = strtolower(($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '') . ':' . ($p['port'] ?? ''));
        $ch = self::$handles[$key] ?? null;
        if ($ch) {
            curl_reset($ch);   // καθαρίζει τις επιλογές· η σύνδεση, το DNS και η TLS συνεδρία μένουν
        } else {
            $ch = curl_init();
            if (count(self::$handles) > 16) {
                self::$handles = array_slice(self::$handles, -8, null, true);
            }
            self::$handles[$key] = $ch;
        }
        curl_setopt($ch, CURLOPT_URL, $url);
        return $ch;
    }

    /** Επιλογές ταχύτητας και ασφάλειας· οι κεφαλίδες παίρνουν «Expect:» (απενεργοποίηση 100-continue). */
    public static function apply(\CurlHandle $ch, array $opts): void
    {
        $opts[CURLOPT_HTTPHEADER] = array_merge((array) ($opts[CURLOPT_HTTPHEADER] ?? []), ['Expect:']);
        $opts += [CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_ENCODING => '', CURLOPT_CONNECTTIMEOUT => 10];
        if (defined('CURL_HTTP_VERSION_2TLS') && (curl_version()['features'] & CURL_VERSION_HTTP2)) {
            $opts += [CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS];
        }
        if (!ini_get('curl.cainfo') && defined('CURLSSLOPT_NATIVE_CA')) {
            $opts += [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA];   // πιστοποιητικά των Windows
        }
        curl_setopt_array($ch, $opts);
    }

    public static function record(\CurlHandle $ch, float $t0): void
    {
        $host = (string) parse_url((string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL), PHP_URL_HOST);
        self::$stats[] = ['host' => $host, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE)];
        if (count(self::$stats) > 50) {
            array_shift(self::$stats);
        }
    }

    /** Κλείσιμο όλων (π.χ. στα tests). */
    public static function reset(): void
    {
        self::$handles = [];
        self::$stats = [];
    }
}
