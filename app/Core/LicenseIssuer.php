<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Έκδοση αδειών — μόνο ο Διαχειριστής του super admin tenant (δικαίωμα license.issue).
 *
 * Το ιδιωτικό κλειδί υπογραφής βρίσκεται σε ένα από τα δύο:
 *  1. Φάκελος «Softify Licensing» (private.key) στον υπολογιστή του εκδότη, με κωδικό super admin στο admin.json.
 *  2. Θησαυροφυλάκιο στον server (storage/license-vault.json): το κλειδί ΚΡΥΠΤΟΓΡΑΦΗΜΕΝΟ με κλειδί που παράγεται
 *     (Argon2id) από τη φράση έκδοσης. Χωρίς τη φράση, το αρχείο δεν αρκεί για να βγει άδεια· η φράση δεν αποθηκεύεται.
 *     Κατά το ξεκλείδωμα κρατιέται στη συνεδρία μόνο το παραγόμενο κλειδί, για 15′.
 */
final class LicenseIssuer
{
    private const UNLOCK_SEC = 900;
    private const MAX_FAILS = 5;
    private const LOCK_SEC = 900;

    public static function dir(): string
    {
        $cfg = (string) App::config('app.license_issuer');
        if ($cfg === '') {
            // Νέο όνομα φακέλου· το παλιό «MYS Licensing» αναγνωρίζεται ακόμη
            $cfg = dirname(ROOT) . '/Softify Licensing';
            if (!is_dir($cfg) && is_dir(dirname(ROOT) . '/MYS Licensing')) {
                $cfg = dirname(ROOT) . '/MYS Licensing';
            }
        }
        return rtrim($cfg, '/\\');
    }

    public static function vaultFile(): string
    {
        return ROOT . '/storage/license-vault.json';
    }

    /** Φάκελος εκδότη (υπολογιστής εκδότη). */
    public static function folderMode(): bool
    {
        return is_file(self::dir() . '/private.key');
    }

    public static function vaultMode(): bool
    {
        return !self::folderMode() && is_file(self::vaultFile());
    }

    /** Υπάρχει κλειδί υπογραφής σε αυτή την εγκατάσταση; */
    public static function available(): bool
    {
        return self::folderMode() || is_file(self::vaultFile());
    }

    /** Ο τρέχων χρήστης μπορεί να διαχειριστεί την έκδοση (super admin tenant + δικαίωμα). */
    public static function eligible(): bool
    {
        return Tenant::isSuper() && Auth::can('license.issue');
    }

    /** Δικαίωμα «Έκδοση αδειών» με διαθέσιμο κλειδί. */
    public static function allowed(): bool
    {
        return self::available() && self::eligible();
    }

    public static function hasPassword(): bool
    {
        return self::vaultMode() || is_file(self::dir() . '/admin.json');
    }

    public static function unlocked(): bool
    {
        if (!self::allowed() || time() - (int) ($_SESSION['lic_unlock'] ?? 0) >= self::UNLOCK_SEC) {
            return false;
        }
        return !self::vaultMode() || !empty($_SESSION['lic_vk']);
    }

    public static function minutesLeft(): int
    {
        return max(0, (int) ceil((self::UNLOCK_SEC - (time() - (int) ($_SESSION['lic_unlock'] ?? 0))) / 60));
    }

    /* ---------------- Θησαυροφυλάκιο στον server ---------------- */

    /** Πρόβλημα στη φράση έκδοσης (null = εντάξει). */
    public static function passphraseProblem(string $pw, string $pw2): ?string
    {
        if (mb_strlen($pw) < 14 || !preg_match('/\pL/u', $pw) || !preg_match('/\d/', $pw)) {
            return 'Η φράση έκδοσης πρέπει να έχει τουλάχιστον 14 χαρακτήρες με γράμματα και αριθμούς.';
        }
        if ($pw !== $pw2) {
            return 'Η επιβεβαίωση της φράσης δεν ταιριάζει.';
        }
        return null;
    }

    /**
     * Ενεργοποίηση έκδοσης αδειών στον server: το περιεχόμενο του private.key κρυπτογραφείται με τη φράση έκδοσης.
     * Δεν αποθηκεύεται τίποτα σε καθαρή μορφή.
     */
    public static function createVault(string $privateKey, string $pw, string $pw2): ?string
    {
        if (!self::eligible()) {
            return 'Μόνο ο Διαχειριστής της εταιρείας super admin.';
        }
        if (self::available()) {
            return 'Η έκδοση αδειών είναι ήδη ενεργή σε αυτόν τον server.';
        }
        $kp = base64_decode(trim($privateKey), true);
        if ($kp === false || strlen($kp) !== SODIUM_CRYPTO_SIGN_KEYPAIRBYTES) {
            return 'Το κλειδί δεν έχει τη μορφή του αρχείου private.key (ανοίξτε το με Σημειωματάριο και επικολλήστε όλο το περιεχόμενο).';
        }
        if (!in_array(sodium_crypto_sign_publickey($kp), License::trustedKeys(), true)) {
            sodium_memzero($kp);
            return 'Το κλειδί δεν αντιστοιχεί στο δημόσιο κλειδί της εφαρμογής (άλλος εκδότης).';
        }
        if ($e = self::passphraseProblem($pw, $pw2)) {
            sodium_memzero($kp);
            return $e;
        }
        return self::writeVault($kp, $pw, false);
    }

    /**
     * Δημιουργία νέου ζεύγους κλειδιών υπογραφής μέσα στην εφαρμογή: το ιδιωτικό μπαίνει κατευθείαν
     * κρυπτογραφημένο στο θησαυροφυλάκιο και το δημόσιο στα έμπιστα κλειδιά αυτού του server.
     */
    public static function generateVault(string $pw, string $pw2): ?string
    {
        if (!self::eligible()) {
            return 'Μόνο ο Διαχειριστής της εταιρείας super admin.';
        }
        if (self::available()) {
            return 'Υπάρχει ήδη κλειδί έκδοσης σε αυτόν τον server· αφαιρέστε το πρώτα για να δημιουργήσετε νέο.';
        }
        if ($e = self::passphraseProblem($pw, $pw2)) {
            return $e;
        }
        $kp = sodium_crypto_sign_keypair();
        try {
            License::trust(sodium_crypto_sign_publickey($kp), (string) (Auth::user()['username'] ?? ''));
        } catch (\RuntimeException $e) {
            sodium_memzero($kp);
            return $e->getMessage();
        }
        return self::writeVault($kp, $pw, true);
    }

    /** Αποτύπωμα του κλειδιού του θησαυροφυλακίου και αν δημιουργήθηκε εδώ. */
    public static function vaultInfo(): ?array
    {
        if (!self::vaultMode()) {
            return null;
        }
        $v = self::vault();
        $pub = base64_decode((string) ($v['pub'] ?? ''), true);
        return ['generated' => !empty($v['generated']), 'created' => (string) ($v['created'] ?? ''),
            'fingerprint' => is_string($pub) && $pub !== '' ? License::fingerprint($pub) : ''];
    }

    private static function writeVault(string $kp, string $pw, bool $generated): ?string
    {
        $pub = sodium_crypto_sign_publickey($kp);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
        $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE * 2;
        $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pw, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($kp, $nonce, $k);
        sodium_memzero($kp);
        $json = json_encode(['v' => 1, 'alg' => 'argon2id+xsalsa20poly1305', 'ops' => $ops, 'mem' => $mem, 'salt' => base64_encode($salt),
            'nonce' => base64_encode($nonce), 'box' => base64_encode($box), 'created' => date('c'), 'by' => Auth::user()['username'] ?? null,
            'pub' => base64_encode($pub), 'generated' => $generated]);
        if (@file_put_contents(self::vaultFile(), $json, LOCK_EX) === false) {
            return 'Δεν ήταν δυνατή η εγγραφή στο storage/.';
        }
        @chmod(self::vaultFile(), 0600);
        $_SESSION['lic_vk'] = base64_encode($k);
        $_SESSION['lic_unlock'] = time();
        Audit::log($generated ? 'license.keys_generate' : 'license.vault_create', null, ['fingerprint' => License::fingerprint($pub)],
            $generated ? 'Δημιουργία νέου κλειδιού έκδοσης αδειών στον server' : 'Ενεργοποίηση έκδοσης αδειών στον server (κρυπτογραφημένο κλειδί)', 'security', 'security');
        return null;
    }

    /** Αφαίρεση του κλειδιού από τον server. */
    public static function removeVault(): void
    {
        if (is_file(self::vaultFile())) {
            $len = (int) filesize(self::vaultFile());
            @file_put_contents(self::vaultFile(), str_repeat("\0", max(1, $len)));
            @unlink(self::vaultFile());
        }
        self::lock();
        Audit::log('license.vault_remove', null, [], 'Αφαίρεση κλειδιού έκδοσης αδειών από τον server', 'security', 'security');
    }

    private static function vault(): array
    {
        return (array) json_decode((string) @file_get_contents(self::vaultFile()), true);
    }

    private static function openVault(string $k): ?string
    {
        if (strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return null;
        }
        $v = self::vault();
        $kp = sodium_crypto_secretbox_open((string) base64_decode((string) ($v['box'] ?? '')), (string) base64_decode((string) ($v['nonce'] ?? '')), $k);
        return $kp === false ? null : $kp;
    }

    /* ---------------- Ξεκλείδωμα ---------------- */

    /** Πρώτος ορισμός κωδικού super admin στον φάκελο εκδότη. */
    public static function setup(string $pw, string $pw2): ?string
    {
        if (!self::folderMode()) {
            return 'Δεν υπάρχει φάκελος εκδότη.';
        }
        if (self::hasPassword()) {
            return 'Ο κωδικός super admin έχει ήδη οριστεί.';
        }
        if (mb_strlen($pw) < 12 || !preg_match('/\pL/u', $pw) || !preg_match('/\d/', $pw)) {
            return 'Ο κωδικός super admin πρέπει να έχει τουλάχιστον 12 χαρακτήρες με γράμματα και αριθμούς.';
        }
        if ($pw !== $pw2) {
            return 'Η επιβεβαίωση δεν ταιριάζει.';
        }
        file_put_contents(self::dir() . '/admin.json', json_encode(['hash' => password_hash($pw, PASSWORD_DEFAULT), 'created' => date('c')]), LOCK_EX);
        $_SESSION['lic_unlock'] = time();
        Audit::log('license.issuer_setup', null, [], 'Ορισμός κωδικού super admin για έκδοση αδειών', 'security', 'security');
        return null;
    }

    private static function stateFile(): string
    {
        return self::folderMode() ? self::dir() . '/state.json' : ROOT . '/storage/license-vault.state.json';
    }

    public static function unlock(string $pw): ?string
    {
        $stateFile = self::stateFile();
        $st = is_file($stateFile) ? (array) json_decode((string) file_get_contents($stateFile), true) : [];
        if (($st['locked_until'] ?? 0) > time()) {
            return 'Πολλές λάθος προσπάθειες. Δοκιμάστε μετά τις ' . date('H:i', (int) $st['locked_until']) . '.';
        }
        $ok = false;
        if (self::vaultMode()) {
            $v = self::vault();
            $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pw, (string) base64_decode((string) ($v['salt'] ?? '')),
                (int) ($v['ops'] ?? SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE), (int) ($v['mem'] ?? SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE), SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $kp = self::openVault($k);
            if ($kp !== null) {
                sodium_memzero($kp);
                $_SESSION['lic_vk'] = base64_encode($k);
                $ok = true;
            }
        } else {
            $admin = (array) json_decode((string) @file_get_contents(self::dir() . '/admin.json'), true);
            $ok = !empty($admin['hash']) && password_verify($pw, (string) $admin['hash']);
        }
        if ($ok) {
            file_put_contents($stateFile, json_encode(['fails' => 0]), LOCK_EX);
            $_SESSION['lic_unlock'] = time();
            Audit::log('license.issuer_unlock', null, ['mode' => self::vaultMode() ? 'server' : 'folder'], 'Ξεκλείδωμα έκδοσης αδειών (super admin)', 'security', 'security');
            return null;
        }
        $fails = (int) ($st['fails'] ?? 0) + 1;
        file_put_contents($stateFile, json_encode($fails >= self::MAX_FAILS ? ['fails' => 0, 'locked_until' => time() + self::LOCK_SEC] : ['fails' => $fails]), LOCK_EX);
        Audit::log('license.issuer_failed', null, ['fails' => $fails], 'Λάθος κωδικός έκδοσης αδειών', 'security', 'security');
        usleep(random_int(300000, 600000));
        return self::vaultMode() ? 'Λάθος φράση έκδοσης.' : 'Λάθος κωδικός super admin.';
    }

    public static function lock(): void
    {
        unset($_SESSION['lic_unlock'], $_SESSION['lic_vk']);
    }

    /* ---------------- Υπογραφή ---------------- */

    private static function keypair(): string
    {
        if (!self::unlocked()) {
            throw new \RuntimeException('Η έκδοση αδειών είναι κλειδωμένη.');
        }
        if (self::folderMode()) {
            $kp = base64_decode(trim((string) file_get_contents(self::dir() . '/private.key')), true);
        } else {
            $kp = self::openVault((string) base64_decode((string) $_SESSION['lic_vk']));
        }
        if (!is_string($kp) || strlen($kp) !== SODIUM_CRYPTO_SIGN_KEYPAIRBYTES) {
            throw new \RuntimeException('Το κλειδί υπογραφής δεν διαβάζεται.');
        }
        return $kp;
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Έλεγχος πεδίων· επιστρέφει λίστα σφαλμάτων. */
    public static function validate(array $d): array
    {
        $err = [];
        if (trim((string) ($d['customer'] ?? '')) === '') {
            $err[] = 'Γράψτε επωνυμία πελάτη.';
        }
        foreach (['users' => 'Ταυτόχρονοι χρήστες', 'terminals' => 'Τερματικά'] as $k => $l) {
            if ((int) ($d[$k] ?? 0) < 1 || (int) $d[$k] > 999) {
                $err[] = "$l: 1–999.";
            }
        }
        if ((int) ($d['named'] ?? 0) < 0 || (int) ($d['named'] ?? 0) > 9999) {
            $err[] = 'Ενεργοί λογαριασμοί: 0 (απεριόριστοι) ή έως 9999.';
        }
        $exp = (string) ($d['expires'] ?? '');
        if ($exp !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) || !strtotime($exp))) {
            $err[] = 'Ημερομηνία λήξης σε μορφή YYYY-MM-DD.';
        }
        $inst = strtoupper(trim((string) ($d['install'] ?? '')));
        if ($inst !== '' && !preg_match('/^[0-9A-F]{4}(-[0-9A-F]{4}){3}$/', $inst)) {
            $err[] = 'Το Install ID έχει μορφή XXXX-XXXX-XXXX-XXXX (από τη σελίδα «Άδεια χρήσης» του πελάτη).';
        }
        return $err;
    }

    /** Κωδικοί modules από τη φόρμα (έγκυρη μορφή, χωρίς διπλά, ταξινομημένοι). @return list<string> */
    public static function moduleList(array $codes): array
    {
        $out = array_values(array_unique(array_filter(array_map(static fn($c) => strtolower(trim((string) $c)), $codes), static fn($c) => (bool) preg_match(Modules::CODE_RE, $c))));
        sort($out);
        return $out;
    }

    /** Κείμενο για τα modules μιας άδειας. */
    public static function modulesText(?array $mods): string
    {
        if ($mods === null) {
            return 'όλα τα modules';
        }
        return $mods ? 'modules: ' . implode(', ', array_map(static fn($c) => Modules::get($c)['name'] ?? $c, $mods)) : 'χωρίς προαιρετικά modules';
    }

    /** @return array{key:string, data:array} */
    /** @param array|null|false $base τρέχουσα άδεια για σύγκριση (null = χωρίς άδεια, false = άγνωστη· τότε «νέα») */
    public static function issue(array $in, ?int $forTenant = null, array|null|false $base = false): array
    {
        if ($err = self::validate($in)) {
            throw new \InvalidArgumentException(implode(' ', $err));
        }
        $data = [
            'customer' => trim((string) $in['customer']), 'users' => (int) $in['users'], 'terminals' => (int) $in['terminals'],
            'named' => (int) ($in['named'] ?? 0), 'expires' => ($in['expires'] ?? '') !== '' ? (string) $in['expires'] : null,
            'install' => trim((string) ($in['install'] ?? '')) !== '' ? strtoupper(trim((string) $in['install'])) : null,
            'issued' => date('Y-m-d'),
        ];
        // Προαιρετικά: μόνο συγκεκριμένα modules (modules_limit + modules[]). Χωρίς περιορισμό το πεδίο δεν γράφεται (όλα επιτρέπονται).
        if (!empty($in['modules_limit'])) {
            $data['modules'] = self::moduleList((array) ($in['modules'] ?? []));
        }
        $cmp = \App\Services\LicenseChange::compare($base ?: null, $data + ['modules' => null]);
        $kp = self::keypair();
        $body = 'MYS1.' . self::b64((string) json_encode($data, JSON_UNESCAPED_UNICODE));
        $key = $body . '.' . self::b64(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($kp)));
        sodium_memzero($kp);
        $u = Auth::user();
        $by = 'app:' . ($u['username'] ?? '?');
        $note = mb_substr((string) ($in['note'] ?? ''), 0, 200);
        Tenant::unguarded(static fn() => App::db()->insert('license_log', ['at' => now(), 'by_user' => $by, 'for_tenant' => $forTenant, 'customer' => $data['customer'],
            'users' => $data['users'], 'terminals' => $data['terminals'], 'named' => $data['named'], 'expires' => $data['expires'], 'install' => $data['install'],
            'note' => $note, 'lic_key' => $key, 'kind' => $cmp['kind'], 'changes' => json_encode($cmp['text'], JSON_UNESCAPED_UNICODE)]));
        if (self::folderMode()) {
            // συνέχεια του ιστορικού του φακέλου εκδότη
            @file_put_contents(self::dir() . '/issued.log', date('c') . ' ' . json_encode($data + ['by' => $by, 'note' => $note, 'kind' => $cmp['kind'], 'changes' => $cmp['text'], 'key' => $key], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        }
        Audit::log('license.issue', $data['customer'], $data + ['tenant' => $forTenant, 'kind' => $cmp['kind'], 'changes' => $cmp['text']], (\App\Services\LicenseChange::KINDS[$cmp['kind']][0] ?? 'Έκδοση') . ' άδειας: ' . $data['customer'] . ' (' . $data['users'] . ' χρήστες / ' . $data['terminals'] . ' τερματικά)', 'security', 'security');
        return ['key' => $key, 'data' => $data, 'kind' => $cmp['kind'], 'changes' => $cmp['text']];
    }

    /** Ιστορικό εκδόσεων (νεότερες πρώτα): φάκελος εκδότη ή όσες βγήκαν από την εφαρμογή στον server. */
    public static function history(): array
    {
        $out = [];
        if (self::folderMode() && is_file(self::dir() . '/issued.log')) {
            foreach (file(self::dir() . '/issued.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $sp = strpos($line, ' ');
                $d = $sp ? json_decode(substr($line, $sp + 1), true) : null;
                if (is_array($d)) {
                    $out[] = ['at' => substr($line, 0, (int) $sp), 'ref' => \App\Services\LicenseChange::ref((string) ($d['key'] ?? ''))] + $d + ['kind' => null, 'changes' => [], 'modules' => null, 'for_tenant' => null];
                }
            }
            return array_reverse($out);
        }
        foreach (App::db()->all('SELECT * FROM license_log ORDER BY id DESC LIMIT 200') as $r) {
            $out[] = \App\Services\LicenseChange::row($r);
        }
        return $out;
    }

    /** @return array{valid:bool, data:?array, error:?string} */
    public static function verify(string $key): array
    {
        try {
            return ['valid' => true, 'data' => License::verify($key), 'error' => null];
        } catch (\RuntimeException $e) {
            return ['valid' => false, 'data' => null, 'error' => $e->getMessage()];
        }
    }
}
