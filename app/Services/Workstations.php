<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;

/**
 * Σταθμοί εργασίας: κάθε υπολογιστής / PDA διαλέγει σταθμό (cookie «ws»), αλλιώς ισχύει ο προεπιλεγμένος σταθμός του χρήστη.
 * Τρόποι εκτύπωσης:
 *  - dialog: παράθυρο εκτύπωσης του browser (όπως πάντα)
 *  - kiosk:  Chrome/Edge με --kiosk-printing → τυπώνει χωρίς παράθυρο στον προεπιλεγμένο εκτυπωτή των Windows
 *  - qz:     QZ Tray (τοπική εφαρμογή) → χωρίς παράθυρο, σε συγκεκριμένο εκτυπωτή ανά έγγραφο
 */
final class Workstations
{
    public const METHODS = [
        'dialog' => 'Παράθυρο εκτύπωσης του browser',
        'kiosk'  => 'Αθόρυβα — Chrome/Edge σε kiosk printing (προεπιλεγμένος εκτυπωτής)',
        'qz'     => 'Αθόρυβα — QZ Tray (εκτυπωτής ανά έγγραφο)',
    ];
    public const DOCS = ['label' => 'Ετικέτα voucher', 'slip' => 'Δελτίο συσκευασίας', 'doc' => 'Απόδειξη SoftOne', 'list' => 'Picking list'];

    public static function all(): array
    {
        return App::db()->all('SELECT * FROM workstations WHERE tenant_id = {T} ORDER BY name');
    }

    private static ?array $cur = null;
    private static string $curKey = '';

    /**
     * Ο σταθμός αυτού του υπολογιστή, με σειρά:
     * 1. cookie «ws» (από την αυτόματη αναγνώριση μέσω QZ Tray ή από χειροκίνητη επιλογή)
     * 2. IP του υπολογιστή, αν είναι δηλωμένη σε κάποιον σταθμό
     * 3. ο προεπιλεγμένος σταθμός του χρήστη
     */
    public static function current(): ?array
    {
        $key = ($_COOKIE['ws'] ?? '') . '|' . (Auth::user()['id'] ?? '') . '|' . self::clientIp();
        if (self::$cur !== null && self::$curKey === $key) {
            return self::$cur ?: null;
        }
        $db = App::db();
        $w = null;
        if ($id = (int) ($_COOKIE['ws'] ?? 0)) {
            $w = $db->one('SELECT * FROM workstations WHERE tenant_id = {T} AND id = ? AND active = 1', [$id]);
        }
        if (!$w && self::detectOn() && ($ip = self::clientIp()) !== '') {
            $w = $db->one('SELECT * FROM workstations WHERE tenant_id = {T} AND ip = ? AND active = 1 ORDER BY id LIMIT 1', [$ip]);
            $w && self::remember((int) $w['id']);
        }
        if (!$w && ($u = Auth::user()) && !empty($u['workstation_id'])) {
            $w = $db->one('SELECT * FROM workstations WHERE tenant_id = {T} AND id = ? AND active = 1', [(int) $u['workstation_id']]);
        }
        self::$cur = $w ?: [];
        self::$curKey = ($_COOKIE['ws'] ?? '') . '|' . (Auth::user()['id'] ?? '') . '|' . self::clientIp();
        return $w ?: null;
    }

    public static function detectOn(): bool
    {
        return (bool) App::config('app.ws_detect', true);
    }

    /** IP του υπολογιστή όπως τη βλέπει ο server (σε τοπικό δίκτυο η IP του σταθμού). */
    public static function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return $ip === '::1' ? '127.0.0.1' : $ip;
    }

    private static function remember(int $id): void
    {
        $_COOKIE['ws'] = (string) $id;
        if (!headers_sent()) {
            setcookie('ws', (string) $id, ['expires' => time() + 157680000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => false]);
        }
        self::$cur = null;
    }

    /**
     * Αναγνώριση από το QZ Tray του υπολογιστή: όνομα υπολογιστή → σταθμός.
     * Άγνωστο όνομα: νέος σταθμός με το όνομα του υπολογιστή (αν επιτρέπεται), αλλιώς null.
     * @return array{ws:?array, created:bool}
     */
    public static function detect(string $hostname, string $ip = ''): array
    {
        $db = App::db();
        $host = mb_substr(trim($hostname), 0, 120);
        $ip = $ip !== '' ? $ip : self::clientIp();
        if ($host === '') {
            return ['ws' => self::current(), 'created' => false];
        }
        $w = $db->one('SELECT * FROM workstations WHERE tenant_id = {T} AND LOWER(hostname) = LOWER(?) AND active = 1 ORDER BY id LIMIT 1', [$host]);
        $created = false;
        if (!$w && (bool) App::config('app.ws_autocreate', true)) {
            $id = $db->insert('workstations', ['name' => $host, 'method' => 'qz', 'hostname' => $host, 'ip' => $ip ?: null, 'active' => 1, 'created_at' => now()]);
            $w = $db->one('SELECT * FROM workstations WHERE tenant_id = {T} AND id = ?', [$id]);
            $created = true;
            event('workstation_auto', (string) $id, ['hostname' => $host, 'ip' => $ip]);
        }
        if (!$w) {
            return ['ws' => self::current(), 'created' => false];
        }
        $db->update('workstations', ['last_seen' => now(), 'last_user' => Auth::user()['username'] ?? null, 'ip' => $ip ?: $w['ip']], 'id = ?', [(int) $w['id']]);
        self::remember((int) $w['id']);
        return ['ws' => self::current(), 'created' => $created];
    }

    /** Χειροκίνητη επιλογή σταθμού για αυτόν τον υπολογιστή· αν το όνομα υπολογιστή είναι γνωστό, δένεται στον σταθμό. */
    public static function pick(int $id, string $hostname = ''): ?array
    {
        $db = App::db();
        if ($id <= 0) {
            if (!headers_sent()) {
                setcookie('ws', '', ['expires' => 1, 'path' => '/']);
            }
            unset($_COOKIE['ws']);
            self::$cur = null;
            return null;
        }
        if (!$db->one('SELECT id FROM workstations WHERE tenant_id = {T} AND id = ?', [$id])) {
            return null;
        }
        $host = mb_substr(trim($hostname), 0, 120);
        if ($host !== '') {
            $db->run('UPDATE workstations SET hostname = NULL WHERE tenant_id = {T} AND LOWER(hostname) = LOWER(?) AND id <> ?', [$host, $id]);
            $db->update('workstations', ['hostname' => $host], 'id = ?', [$id]);
        }
        $db->update('workstations', ['ip' => self::clientIp() ?: null, 'last_seen' => now(), 'last_user' => Auth::user()['username'] ?? null], 'id = ?', [$id]);
        self::remember($id);
        return self::current();
    }

    /** Ρυθμίσεις εκτύπωσης για τη σελίδα (window.PRINT). */
    public static function client(): array
    {
        $w = self::current();
        return [
            'ws' => $w ? ['id' => (int) $w['id'], 'name' => $w['name']] : null,
            'method' => $w['method'] ?? 'dialog',
            'printers' => ['label' => $w['printer_label'] ?? '', 'slip' => $w['printer_slip'] ?? '', 'doc' => $w['printer_doc'] ?? '', 'list' => $w['printer_list'] ?? ''],
            'qzLib' => asset('vendor/qz-tray.js'),
            'labelPaper' => (string) App::config('app.label_paper', '100x150'),
            'detect' => self::detectOn() && Auth::user() !== null,
        ];
    }

    // ---- Εγκατάσταση QZ Tray σε σταθμό: σενάριο PowerShell με προσωρινό σύνδεσμο (χωρίς login) ----

    public static function setupToken(int $days = 14): string
    {
        $exp = time() + $days * 86400;
        return $exp . '.' . substr(hash_hmac('sha256', 'qz-setup|' . $exp, self::secret()), 0, 32);
    }

    public static function setupTokenValid(string $t): bool
    {
        [$exp, $sig] = array_pad(explode('.', $t, 2), 2, '');
        return ctype_digit($exp) && (int) $exp > time() && hash_equals(substr(hash_hmac('sha256', 'qz-setup|' . $exp, self::secret()), 0, 32), $sig);
    }

    private static function secret(): string
    {
        return hash('sha256', (string) @file_get_contents(\ROOT . '/storage/app.key') . '|qz', true);
    }

    /** .cmd που ζητά δικαιώματα διαχειριστή και τρέχει το σενάριο εγκατάστασης από τον server. */
    public static function setupCmd(string $base): string
    {
        $url = rtrim($base, '/') . '/qz/setup/' . self::setupToken() . '.ps1';
        return "@echo off\r\n"
            . "rem Softify Picking - εγκατάσταση QZ Tray και πιστοποιητικού σε αυτόν τον υπολογιστή\r\n"
            . "chcp 65001 >nul\r\n"
            . "net session >nul 2>&1 || (powershell -NoProfile -Command \"Start-Process -FilePath '%~f0' -Verb RunAs\" & exit /b)\r\n"
            . "powershell -NoProfile -ExecutionPolicy Bypass -Command \"[Net.ServicePointManager]::SecurityProtocol='Tls12'; iex ((New-Object Net.WebClient).DownloadString('{$url}'))\"\r\n"
            . "pause\r\n";
    }

    /** Σενάριο PowerShell: λήψη QZ Tray (επίσημο GitHub, έλεγχος ψηφιακής υπογραφής), αθόρυβη εγκατάσταση, εμπιστοσύνη στο πιστοποιητικό της εφαρμογής. */
    public static function setupScript(string $base): string
    {
        $cert = str_replace("'", '', self::cert());
        $app = rtrim($base, '/');
        return <<<PS
\$ErrorActionPreference = 'Stop'
\$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = 'Tls12'
Write-Host '== Softify Picking: εγκατάσταση QZ Tray ==' -ForegroundColor Cyan
\$dir = Join-Path \$env:ProgramFiles 'QZ Tray'
if (-not (Test-Path (Join-Path \$dir 'qz-tray.exe'))) {
    \$rel = Invoke-RestMethod 'https://api.github.com/repos/qzind/tray/releases/latest' -Headers @{ 'User-Agent' = 'Softify-Picking' }
    \$asset = \$rel.assets | Where-Object { \$_.name -like '*x86_64.exe' } | Select-Object -First 1
    if (-not \$asset) { throw 'Δεν βρέθηκε πρόγραμμα εγκατάστασης QZ Tray για Windows x64.' }
    \$tmp = Join-Path \$env:TEMP ('mys-qz-' + [guid]::NewGuid())
    New-Item -ItemType Directory \$tmp | Out-Null
    \$exe = Join-Path \$tmp 'qz-tray-setup.exe'
    Write-Host ('Λήψη ' + \$asset.name + ' (' + [math]::Round(\$asset.size / 1MB) + ' MB)...')
    Invoke-WebRequest \$asset.browser_download_url -OutFile \$exe -UseBasicParsing
    \$sig = Get-AuthenticodeSignature \$exe
    if (\$sig.Status -ne 'Valid' -or \$sig.SignerCertificate.Subject -notlike '*QZ Industries*') { throw 'Η ψηφιακή υπογραφή του προγράμματος δεν είναι έγκυρη - η εγκατάσταση σταμάτησε.' }
    Write-Host 'Εγκατάσταση...'
    Start-Process \$exe -ArgumentList '/S' -Wait
    Remove-Item \$tmp -Recurse -Force
} else { Write-Host 'Το QZ Tray είναι ήδη εγκατεστημένο.' }
Write-Host 'Πιστοποιητικό εφαρμογής (χωρίς «Allow» σε κάθε εκτύπωση)...'
\$crt = @'
{$cert}
'@
Set-Content -Path (Join-Path \$dir 'override.crt') -Value \$crt.Trim() -Encoding ascii
Get-Process javaw, qz-tray -ErrorAction SilentlyContinue | Where-Object { \$_.Path -like "\$dir*" } | Stop-Process -Force
Start-Sleep 2
# Μόνιμη άδεια για το πιστοποιητικό (απευθείας Java: το qz-tray-console αφήνει ανοιχτό παράθυρο cmd)
\$java = Join-Path \$dir 'runtime\bin\java.exe'
\$allow = Start-Process \$java -ArgumentList @('-jar', ('"' + (Join-Path \$dir 'qz-tray.jar') + '"'), '--allow', ('"' + (Join-Path \$dir 'override.crt') + '"')) -WindowStyle Hidden -PassThru
if (-not \$allow.WaitForExit(30000)) { \$allow.Kill() }
# Εκκίνηση ως ο συνδεδεμένος χρήστης (όχι ως διαχειριστής), όπως στην αυτόματη εκκίνηση των Windows
explorer.exe (Join-Path \$dir 'qz-tray.exe')
Write-Host ''
Write-Host 'Έτοιμο. Ανοίξτε την εφαρμογή σε αυτόν τον υπολογιστή:' -ForegroundColor Green
Write-Host '  {$app}'
Write-Host 'Ο σταθμός εργασίας αναγνωρίζεται αυτόματα από το όνομα του υπολογιστή (' \$env:COMPUTERNAME ').'
PS;
    }

    // ---- QZ Tray: πιστοποιητικό και υπογραφή αιτημάτων (χωρίς «Allow» σε κάθε εκτύπωση) ----

    private static function dir(): string
    {
        return \ROOT . '/storage/qz';
    }

    public static function hasCert(): bool
    {
        return is_file(self::dir() . '/cert.pem') && is_file(self::dir() . '/key.pem');
    }

    /** Αυτο-υπογεγραμμένο πιστοποιητικό για το QZ Tray (μία φορά). */
    public static function makeCert(string $org): void
    {
        @mkdir(self::dir(), 0700, true);
        // Στα Windows η PHP δεν βρίσκει πάντα openssl.cnf: χρησιμοποιείται ένα ελάχιστο δικό μας
        $cnf = self::dir() . '/openssl.cnf';
        if (!is_file($cnf)) {
            file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n[v3]\nbasicConstraints = CA:FALSE\n");
        }
        $o = ['config' => $cnf, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'x509_extensions' => 'v3'];
        $key = openssl_pkey_new($o);
        if (!$key) {
            throw new \RuntimeException('Δεν δημιουργήθηκε κλειδί (OpenSSL): ' . (string) openssl_error_string());
        }
        $csr = openssl_csr_new(['commonName' => 'Softify Picking', 'organizationName' => $org ?: 'Softify Picking', 'countryName' => 'GR'], $key, $o);
        $cert = openssl_csr_sign($csr, null, $key, 3650, $o);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem, null, $o);
        file_put_contents(self::dir() . '/cert.pem', $certPem);
        file_put_contents(self::dir() . '/key.pem', $keyPem);
        @chmod(self::dir() . '/key.pem', 0600);
    }

    public static function cert(): string
    {
        return self::hasCert() ? (string) file_get_contents(self::dir() . '/cert.pem') : '';
    }

    /** Υπογραφή SHA512 του αιτήματος του QZ Tray (base64). */
    public static function sign(string $request): string
    {
        if (!self::hasCert()) {
            return '';
        }
        $key = openssl_pkey_get_private((string) file_get_contents(self::dir() . '/key.pem'));
        openssl_sign($request, $sig, $key, OPENSSL_ALGO_SHA512);
        return base64_encode($sig);
    }
}
