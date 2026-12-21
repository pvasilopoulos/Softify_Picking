<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Άδεια χρήσης: κλειδί υπογεγραμμένο με Ed25519 (το ιδιωτικό κλειδί μένει στον εκδότη, ΕΚΤΟΣ εφαρμογής).
 * Μορφή: MYS1.<base64url(json)>.<base64url(υπογραφή)>
 * Πεδία: customer, users (ταυτόχρονοι χρήστες), terminals (καταχωρημένα τερματικά), named (ενεργοί λογαριασμοί, 0 = απεριόριστοι),
 *        expires (YYYY-MM-DD ή null), install (Install ID ή null = οποιαδήποτε εγκατάσταση), issued,
 *        modules (προαιρετικό: λίστα κωδικών modules που επιτρέπονται· χωρίς αυτό επιτρέπονται όλα).
 */
final class License
{
    private const PUBLIC_KEY = 'kDzJFiL4UKzOXMtQ2rbrTzLxaNsxcCukmHdXINcdYkQ=';
    /** Χωρίς άδεια: λειτουργεί με μικρά όρια ώστε να γίνει η εγκατάσταση */
    public const UNLICENSED = ['customer' => null, 'users' => 2, 'terminals' => 2, 'named' => 0, 'expires' => null, 'install' => null, 'modules' => null];
    /** Μετά τη λήξη: ημέρες χάριτος πριν εφαρμοστούν τα όρια χωρίς άδεια */
    public const GRACE_DAYS = 7;

    private static ?array $cache = null;

    /** @return array{valid:bool, licensed:bool, error:?string, customer:?string, users:int, terminals:int, named:int, expires:?string, install:?string, grace:bool, days_left:?int} */
    public static function info(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $key = (string) (Settings::get('license.key') ?? '');
        $base = self::UNLICENSED + ['valid' => false, 'licensed' => false, 'error' => null, 'grace' => false, 'days_left' => null];
        if ($key === '') {
            return self::$cache = $base;
        }
        try {
            $d = self::verify($key);
        } catch (\RuntimeException $e) {
            return self::$cache = ['error' => $e->getMessage()] + $base;
        }
        $info = ['valid' => true, 'licensed' => true, 'error' => null, 'grace' => false, 'days_left' => null,
            'customer' => $d['customer'] ?? null, 'users' => max(1, (int) ($d['users'] ?? 1)), 'terminals' => max(1, (int) ($d['terminals'] ?? 1)),
            'named' => max(0, (int) ($d['named'] ?? 0)), 'expires' => $d['expires'] ?? null, 'install' => $d['install'] ?? null,
            // Modules που επιτρέπει η άδεια (λίστα κωδικών)· χωρίς το πεδίο (παλιές άδειες): όλα
            'modules' => isset($d['modules']) && is_array($d['modules']) ? array_values(array_filter(array_map('strval', $d['modules']), static fn($c) => (bool) preg_match(Modules::CODE_RE, $c))) : null];
        if ($info['install'] && !hash_equals(self::installId(), (string) $info['install'])) {
            return self::$cache = ['error' => 'Η άδεια έχει εκδοθεί για άλλη εγκατάσταση (Install ID ' . $info['install'] . ').'] + $base;
        }
        if ($info['expires']) {
            $left = (int) floor((strtotime($info['expires'] . ' 23:59:59') - time()) / 86400);
            $info['days_left'] = $left;
            if ($left < 0) {
                if ($left >= -self::GRACE_DAYS) {
                    $info['grace'] = true;
                } else {
                    return self::$cache = ['error' => 'Η άδεια έληξε στις ' . date('d/m/Y', strtotime($info['expires'])) . '.', 'customer' => $info['customer']] + $base;
                }
            }
        }
        return self::$cache = $info;
    }

    /** Δημόσιο κλειδί επαλήθευσης (bytes). */
    public static function publicKey(): string
    {
        return base64_decode(self::PUBLIC_KEY);
    }

    /** Αρχείο με δημόσια κλειδιά που δημιουργήθηκαν σε αυτόν τον server (κοινό για όλες τις εταιρείες). */
    public static function trustFile(): string
    {
        return ROOT . '/storage/license-trust.json';
    }

    /**
     * Έμπιστα δημόσια κλειδιά: το ενσωματωμένο και όσα δημιουργήθηκαν από τις Ρυθμίσεις αυτού του server.
     * @return list<string> bytes
     */
    public static function trustedKeys(): array
    {
        $keys = [self::publicKey()];
        foreach ((array) (json_decode((string) @file_get_contents(self::trustFile()), true)['keys'] ?? []) as $k) {
            $b = base64_decode((string) ($k['pub'] ?? ''), true);
            if (is_string($b) && strlen($b) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $keys[] = $b;
            }
        }
        return array_values(array_unique($keys));
    }

    /** Προσθήκη δημόσιου κλειδιού στα έμπιστα (τα παλιά μένουν, ώστε να ισχύουν όσες άδειες έχουν εκδοθεί). */
    public static function trust(string $pub, string $by = ''): void
    {
        $d = (array) json_decode((string) @file_get_contents(self::trustFile()), true);
        $d['keys'] = (array) ($d['keys'] ?? []);
        $d['keys'][] = ['pub' => base64_encode($pub), 'created' => date('c'), 'by' => $by];
        if (@file_put_contents(self::trustFile(), json_encode($d, JSON_PRETTY_PRINT), LOCK_EX) === false) {
            throw new \RuntimeException('Δεν ήταν δυνατή η εγγραφή στο storage/.');
        }
        self::$cache = null;
    }

    /** Σύντομο αποτύπωμα δημόσιου κλειδιού για εμφάνιση. */
    public static function fingerprint(string $pub): string
    {
        return strtoupper(implode('-', str_split(substr(hash('sha256', $pub), 0, 16), 4)));
    }

    /** Επαλήθευση κλειδιού· επιστρέφει τα δεδομένα ή πετά εξαίρεση. */
    public static function verify(string $key): array
    {
        $key = preg_replace('/\s+/', '', $key);
        $p = explode('.', (string) $key);
        if (count($p) !== 3 || $p[0] !== 'MYS1') {
            throw new \RuntimeException('Μη έγκυρη μορφή κλειδιού άδειας.');
        }
        $json = self::b64d($p[1]);
        $sig = self::b64d($p[2]);
        $valid = false;
        if ($json !== '' && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES) {
            foreach (self::trustedKeys() as $pub) {
                if (sodium_crypto_sign_verify_detached($sig, 'MYS1.' . $p[1], $pub)) {
                    $valid = true;
                    break;
                }
            }
        }
        if (!$valid) {
            throw new \RuntimeException('Η υπογραφή της άδειας δεν είναι έγκυρη.');
        }
        $d = json_decode($json, true);
        if (!is_array($d)) {
            throw new \RuntimeException('Κατεστραμμένα δεδομένα άδειας.');
        }
        return $d;
    }

    /** Σταθερό αναγνωριστικό εγκατάστασης (από το κλειδί της εφαρμογής), για δέσμευση της άδειας. */
    public static function installId(): string
    {
        $k = Crypto::keyMaterial();
        // Ο tenant 1 κρατά το αρχικό Install ID (υπάρχουσες άδειες)· οι υπόλοιποι έχουν δικό τους
        $t = Tenant::id();
        return strtoupper(implode('-', str_split(substr(hash('sha256', 'mys-install|' . $k . ($t > 1 ? '|tenant|' . $t : '')), 0, 16), 4)));
    }

    public static function reset(): void
    {
        self::$cache = null;
        Modules::flush();
    }

    private static function b64d(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }
}
