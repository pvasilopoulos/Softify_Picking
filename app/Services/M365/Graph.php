<?php
declare(strict_types=1);

namespace App\Services\M365;

use App\Carriers\Http;
use App\Core\Crypto;
use App\Core\Settings;

/**
 * Σύνδεση με το Microsoft 365 (Microsoft Graph) για μία εταιρεία.
 * Μία καταχώριση εφαρμογής (app registration) στο Microsoft Entra: Directory (tenant) ID, Application (client) ID, client secret.
 * Το secret αποθηκεύεται κρυπτογραφημένο και δεν εμφανίζεται ποτέ· το token της εφαρμογής κρατιέται επίσης κρυπτογραφημένο.
 */
final class Graph
{
    public const API = 'https://graph.microsoft.com/v1.0';
    public const LOGIN = 'https://login.microsoftonline.com';

    /** Δικαιώματα εφαρμογής (Application permissions) που χρειάζεται κάθε λειτουργία. */
    public const PERMS = [
        'sso' => ['User.Read (delegated)', 'User.Read.All', 'GroupMember.Read.All'],
        'mail' => ['Mail.Send'],
        'files' => ['Sites.ReadWrite.All'],
        'inbox' => ['Mail.ReadWrite'],
        'calendar' => ['Calendars.ReadWrite'],
    ];

    /** Πλήρεις ρυθμίσεις με προεπιλογές. */
    public static function config(): array
    {
        $c = (array) (Settings::get('m365') ?: []);
        $roles = (array) ($c['sso_groups'] ?? []);
        // Module Microsoft 365 ανενεργό: καμία λειτουργία (σύνδεση, email, Teams, αρχεία, ημερολόγιο)· οι ρυθμίσεις μένουν
        if (!\App\Core\Modules::on('m365')) {
            $c = array_diff_key($c, array_flip(['sso', 'sso_only', 'mail', 'teams', 'files', 'cod_folder', 'cod_mailbox', 'calendar']));
        } elseif (!\App\Core\Modules::on('shipments')) {
            $c = array_diff_key($c, array_flip(['cod_folder', 'cod_mailbox']));   // αντικαταβολές: ανήκουν στο module Αποστολές
        }
        return [
            'tenant' => trim((string) ($c['tenant'] ?? '')),
            'client_id' => trim((string) ($c['client_id'] ?? '')),
            'has_secret' => !empty($c['secret_enc']),
            'secret_hint' => (string) ($c['secret_hint'] ?? ''),
            'secret_expires' => (string) ($c['secret_expires'] ?? ''),
            'public_url' => rtrim(trim((string) ($c['public_url'] ?? '')), '/'),
            // Σύνδεση με Microsoft
            'sso' => (bool) ($c['sso'] ?? false),
            'sso_create' => (bool) ($c['sso_create'] ?? true),
            'sso_only' => (bool) ($c['sso_only'] ?? false),
            'sso_groups' => array_filter($roles, static fn($r, $g) => is_string($g) && $g !== '' && is_string($r) && $r !== '', ARRAY_FILTER_USE_BOTH),
            'sso_default' => (string) ($c['sso_default'] ?? ''),
            'sso_disable' => (bool) ($c['sso_disable'] ?? true),
            // Email μέσω Outlook
            'mail' => (bool) ($c['mail'] ?? false),
            'mail_from' => trim((string) ($c['mail_from'] ?? '')),
            'mail_save' => (bool) ($c['mail_save'] ?? true),
            // Teams
            'teams' => (bool) ($c['teams'] ?? false),
            'has_webhook' => !empty($c['webhook_enc']),
            'teams_events' => array_values(array_intersect(array_keys(Teams::EVENTS), (array) ($c['teams_events'] ?? array_keys(Teams::EVENTS)))),
            'teams_cutoff_min' => max(5, min(180, (int) ($c['teams_cutoff_min'] ?? 30))),
            // SharePoint / OneDrive
            'files' => (bool) ($c['files'] ?? false),
            'site' => trim((string) ($c['site'] ?? '')),
            'folder' => trim((string) ($c['folder'] ?? 'Softify Picking'), " /"),
            'files_what' => array_values(array_intersect(array_keys(Files::WHAT), (array) ($c['files_what'] ?? array_keys(Files::WHAT)))),
            'cod_folder' => (bool) ($c['cod_folder'] ?? false),
            'cod_mailbox' => trim((string) ($c['cod_mailbox'] ?? '')),
            'cod_mail_folder' => trim((string) ($c['cod_mail_folder'] ?? 'Αντικαταβολές')),
            // Ημερολόγιο
            'calendar' => (bool) ($c['calendar'] ?? false),
            'cal_mailbox' => trim((string) ($c['cal_mailbox'] ?? '')),
            'cal_what' => array_values(array_intersect(array_keys(Calendar::WHAT), (array) ($c['cal_what'] ?? array_keys(Calendar::WHAT)))),
        ];
    }

    /** Αποθήκευση τμήματος ρυθμίσεων (μόνο τα κλειδιά που δίνονται). Τα μυστικά μόνο με τις setSecret/setWebhook. */
    public static function update(array $changes): void
    {
        $c = (array) (Settings::get('m365') ?: []);
        foreach ($changes as $k => $v) {
            if (!in_array($k, ['secret_enc', 'webhook_enc'], true)) {
                $c[$k] = $v;
            }
        }
        Settings::set('m365', $c);
    }

    public static function setSecret(?string $secret, string $expires = ''): void
    {
        $c = (array) (Settings::get('m365') ?: []);
        $c['secret_enc'] = $secret !== null && $secret !== '' ? Crypto::encrypt($secret) : null;
        $c['secret_hint'] = $secret ? '••••' . mb_substr($secret, -4) : '';
        $c['secret_expires'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires) ? $expires : '';
        Settings::set('m365', $c);
        Settings::setMeta('m365_token', '');
    }

    public static function setWebhook(?string $url): void
    {
        $c = (array) (Settings::get('m365') ?: []);
        $c['webhook_enc'] = $url ? Crypto::encrypt($url) : null;
        Settings::set('m365', $c);
    }

    public static function webhook(): ?string
    {
        return Crypto::decrypt(((array) (Settings::get('m365') ?: []))['webhook_enc'] ?? null) ?: null;
    }

    private static function secret(): ?string
    {
        return Crypto::decrypt(((array) (Settings::get('m365') ?: []))['secret_enc'] ?? null) ?: null;
    }

    /** Έχουν δοθεί τα στοιχεία της καταχώρισης εφαρμογής; */
    public static function ready(): bool
    {
        $c = self::config();
        return self::guid($c['tenant']) && self::guid($c['client_id']) && $c['has_secret'];
    }

    public static function guid(string $s): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s);
    }

    /** Η διεύθυνση της εφαρμογής (για redirect URI και συνδέσμους σε μηνύματα). */
    public static function baseUrl(): string
    {
        $c = self::config();
        if ($c['public_url'] !== '') {
            return $c['public_url'];
        }
        if (!isset($_SERVER['HTTP_HOST'])) {
            return '';
        }
        $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        return ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
    }

    public static function redirectUri(): string
    {
        return self::baseUrl() . '/auth/microsoft/callback';
    }

    /** POST στο token endpoint του tenant (κοινό για την εφαρμογή και το SSO). */
    public static function tokenRequest(array $form): array
    {
        $c = self::config();
        if (!self::ready()) {
            throw new GraphException('Δεν έχουν οριστεί τα στοιχεία σύνδεσης Microsoft 365 (Directory ID, Application ID, secret).');
        }
        $r = Http::send('POST', self::LOGIN . '/' . rawurlencode($c['tenant']) . '/oauth2/v2.0/token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query($form + ['client_id' => $c['client_id'], 'client_secret' => (string) self::secret()]), 20);
        $j = json_decode($r['body'], true) ?: [];
        if ($r['status'] !== 200 || empty($j['access_token'])) {
            throw new GraphException(self::authError($j, $r['status']));
        }
        return $j;
    }

    /** Μήνυμα σφάλματος σύνδεσης στα ελληνικά, με τον κωδικό AADSTS όπου υπάρχει. */
    public static function authError(array $j, int $status): string
    {
        $d = (string) ($j['error_description'] ?? '');
        $code = preg_match('/AADSTS(\d+)/', $d, $m) ? (int) $m[1] : 0;
        $known = [
            7000215 => 'Λάθος client secret (δώστε την τιμή «Value», όχι το «Secret ID»).',
            7000222 => 'Το client secret έληξε. Δημιουργήστε νέο στο Entra και αποθηκεύστε το εδώ.',
            700016 => 'Δεν βρέθηκε εφαρμογή με αυτό το Application (client) ID στον tenant.',
            90002 => 'Δεν βρέθηκε ο tenant (Directory ID).',
            50011 => 'Το redirect URI δεν έχει δηλωθεί στην εφαρμογή του Entra.',
            65001 => 'Δεν έχει δοθεί η συγκατάθεση διαχειριστή (Grant admin consent) για τα δικαιώματα.',
            50105 => 'Ο χρήστης δεν έχει ανατεθεί στην εφαρμογή στο Entra.',
            53003 => 'Η πρόσβαση μπλοκαρίστηκε από πολιτική Conditional Access.',
        ];
        return $known[$code] ?? ('Microsoft: ' . ($code ? "AADSTS$code · " : '') . mb_substr(strtok($d, "\r\n") ?: (string) ($j['error'] ?? "HTTP $status"), 0, 200));
    }

    /** Token της εφαρμογής (client credentials), κρυπτογραφημένο στην cache μέχρι 5′ πριν λήξει. */
    public static function token(): string
    {
        $cached = json_decode((string) Crypto::decrypt((string) (Settings::meta('m365_token') ?: '')), true);
        if (is_array($cached) && ($cached['exp'] ?? 0) > time() + 300 && !empty($cached['t'])) {
            return (string) $cached['t'];
        }
        $j = self::tokenRequest(['grant_type' => 'client_credentials', 'scope' => 'https://graph.microsoft.com/.default']);
        Settings::setMeta('m365_token', Crypto::encrypt((string) json_encode(['t' => $j['access_token'], 'exp' => time() + (int) ($j['expires_in'] ?? 3599)])));
        return (string) $j['access_token'];
    }

    /**
     * Κλήση στο Graph. $path σχετικό (/users/...) ή πλήρες URL (π.χ. @odata.nextLink, upload session).
     * @return array<mixed> το JSON της απάντησης ([] για 202/204)
     */
    public static function call(string $method, string $path, ?array $json = null, array $headers = [], ?string $raw = null): array
    {
        $url = str_starts_with($path, 'https://') ? $path : self::API . $path;
        $h = array_merge(['Authorization: Bearer ' . self::token(), 'Accept: application/json'], $headers);
        if ($json !== null) {
            $h[] = 'Content-Type: application/json';
            $raw = (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $r = Http::send($method, $url, $h, $raw, 45);
        if ($r['status'] === 401 || $r['status'] === 403) {
            Settings::setMeta('m365_token', '');   // ανακλήθηκε ή δόθηκε νέο δικαίωμα μετά την έκδοσή του: την επόμενη φορά νέο token
        }
        if ($r['status'] >= 400) {
            $j = json_decode($r['body'], true) ?: [];
            throw new GraphException(self::graphError($j, $r['status']), $r['status']);
        }
        return $r['body'] === '' ? [] : (json_decode($r['body'], true) ?: ['_raw' => $r['body']]);
    }

    /** Τα δικαιώματα εφαρμογής (claim «roles») που περιέχει ένα access token. */
    public static function roles(string $token): array
    {
        $p = explode('.', $token);
        $j = count($p) === 3 ? json_decode((string) base64_decode(strtr($p[1], '-_', '+/'), true), true) : null;
        $r = array_values(array_map('strval', (array) ($j['roles'] ?? [])));
        sort($r);
        return $r;
    }

    /**
     * Ποια δικαιώματα λείπουν για τις ενεργές λειτουργίες (με τα ισοδύναμα ευρύτερα δικαιώματα).
     * @return list<string>
     */
    public static function missing(array $roles, ?array $c = null): array
    {
        $c ??= self::config();
        $need = [];
        if ($c['sso']) {
            $need['User.Read.All'] = ['User.Read.All', 'User.ReadWrite.All', 'Directory.Read.All', 'Directory.ReadWrite.All'];
            $need['GroupMember.Read.All'] = ['GroupMember.Read.All', 'Group.Read.All', 'Group.ReadWrite.All', 'Directory.Read.All', 'Directory.ReadWrite.All'];
        }
        if ($c['mail']) {
            $need['Mail.Send'] = ['Mail.Send'];
        }
        if ($c['cod_mailbox'] !== '') {
            $need['Mail.ReadWrite'] = ['Mail.ReadWrite'];
        }
        if ($c['files']) {
            $need['Sites.ReadWrite.All'] = ['Sites.ReadWrite.All', 'Sites.Selected', 'Sites.FullControl.All', 'Sites.Manage.All'];
        }
        if ($c['calendar']) {
            $need['Calendars.ReadWrite'] = ['Calendars.ReadWrite'];
        }
        return array_keys(array_filter($need, static fn($alt) => !array_intersect($alt, $roles)));
    }
    /** Λήψη αρχείου από προ-εξουσιοδοτημένο σύνδεσμο (@microsoft.graph.downloadUrl του SharePoint). */
    public static function download(string $url): string
    {
        $r = Http::send('GET', $url, [], null, 60);
        if ($r['status'] >= 400) {
            throw new GraphException('Αποτυχία λήψης αρχείου από το SharePoint (HTTP ' . $r['status'] . ').', $r['status']);
        }
        return $r['body'];
    }
    public static function graphError(array $j, int $status): string
    {
        $code = (string) ($j['error']['code'] ?? '');
        $msg = (string) ($j['error']['message'] ?? '');
        $known = [
            'Authorization_RequestDenied' => 'Λείπει δικαίωμα στην εφαρμογή του Entra ή δεν δόθηκε συγκατάθεση διαχειριστή.',
            'ErrorAccessDenied' => 'Δεν επιτρέπεται η πρόσβαση στο γραμματοκιβώτιο (δικαίωμα ή Application Access Policy).',
            'MailboxNotEnabledForRESTAPI' => 'Το γραμματοκιβώτιο δεν υπάρχει ή δεν είναι στο Exchange Online.',
            'ErrorInvalidUser' => 'Δεν βρέθηκε το γραμματοκιβώτιο.',
            'Request_ResourceNotFound' => 'Δεν βρέθηκε (χρήστης, ομάδα ή αντικείμενο).',
            'itemNotFound' => 'Δεν βρέθηκε (site, φάκελος ή αρχείο).',
            'accessDenied' => 'Δεν επιτρέπεται η πρόσβαση στο SharePoint (δικαίωμα Sites.ReadWrite.All).',
        ];
        if ($status === 403 && $code === '') {
            return 'Microsoft Graph: δεν επιτρέπεται (403). Ελέγξτε τα δικαιώματα της εφαρμογής και τη συγκατάθεση διαχειριστή.';
        }
        if (isset($known[$code])) {
            return $known[$code] . ' [' . $code . ' · HTTP ' . $status . ']';
        }
        return 'Microsoft Graph: ' . ($code !== '' ? "$code · " : '') . mb_substr($msg !== '' ? $msg : "HTTP $status", 0, 200) . ($msg !== '' ? " (HTTP $status)" : '');
    }

    /**
     * Έλεγχος σύνδεσης: token και, για κάθε ενεργή λειτουργία, μια κλήση ανάγνωσης.
     * @return list<array{0:string,1:bool,2:string}> [λειτουργία, ok, μήνυμα]
     */
    public static function test(): array
    {
        $c = self::config();
        $out = [];
        try {
            Settings::setMeta('m365_token', '');   // πάντα νέο token: δείχνει τα δικαιώματα όπως είναι τώρα στο Entra
            $roles = self::roles(self::token());
            $out[] = ['Σύνδεση εφαρμογής', true, 'Token από το Microsoft Entra · δικαιώματα: ' . ($roles ? implode(', ', $roles) : 'κανένα')];
        } catch (\Throwable $e) {
            return [['Σύνδεση εφαρμογής', false, $e->getMessage()]];
        }
        $missing = self::missing($roles, $c);
        if ($missing) {
            $out[] = ['Δικαιώματα', false, 'Λείπουν (Application, με «Grant admin consent»): ' . implode(', ', $missing)];
        }
        $try = static function (string $label, callable $fn) use (&$out): void {
            try {
                $out[] = [$label, true, (string) $fn()];
            } catch (\Throwable $e) {
                $out[] = [$label, false, $e->getMessage()];
            }
        };
        if ($c['sso']) {
            $try('Σύνδεση χρηστών', static function () use ($c) {
                foreach (array_keys($c['sso_groups']) as $g) {
                    self::call('GET', '/groups/' . rawurlencode($g) . '?$select=id');
                }
                return count($c['sso_groups']) . ' ομάδες Entra → ρόλοι · redirect URI ' . self::redirectUri();
            });
            // Η ίδια ανάγνωση ομάδων με τη σύνδεση: για τον συνδεδεμένο χρήστη ή για τον πρώτο χρήστη με λογαριασμό Microsoft
            $oid = (string) (user()['ms_oid'] ?? '') ?: (string) (\App\Core\App::db()->value('SELECT ms_oid FROM users WHERE tenant_id = {T} AND ms_oid IS NOT NULL ORDER BY id LIMIT 1') ?? '');
            if ($oid !== '') {
                $g = Sso::groups($oid);
                $out[] = ['Ομάδες χρήστη', $g !== null, $g !== null ? count($g) . ' ομάδες στο Entra' : (string) Sso::$groupsError];
            }
        }
        if ($c['mail']) {
            $try('Email (Outlook)', static fn() => self::mailbox($c['mail_from']));
        }
        if ($c['files']) {
            $try('SharePoint', static fn() => 'Βιβλιοθήκη «' . (Files::drive()['name'] ?? '') . '»');
        }
        if ($c['cod_mailbox'] !== '') {
            $try('Γραμματοκιβώτιο αντικαταβολών', static fn() => self::mailbox($c['cod_mailbox']) . ' · φάκελος «' . (Files::mailFolder()['displayName'] ?? '') . '»');
        }
        if ($c['calendar']) {
            $try('Ημερολόγιο', static fn() => 'Ημερολόγιο «' . (self::call('GET', '/users/' . rawurlencode($c['cal_mailbox']) . '/calendar?$select=name')['name'] ?? '') . '»');
        }
        if ($c['teams']) {
            $out[] = ['Teams', (bool) self::webhook(), self::webhook() ? 'Webhook καναλιού αποθηκευμένο (δοκιμάστε με «Δοκιμαστικό μήνυμα»)' : 'Λείπει το webhook του καναλιού'];
        }
        return $out;
    }

    private static function mailbox(string $upn): string
    {
        if (!filter_var($upn, FILTER_VALIDATE_EMAIL)) {
            throw new GraphException('Γράψτε τη διεύθυνση του γραμματοκιβωτίου.');
        }
        $u = self::call('GET', '/users/' . rawurlencode($upn) . '?$select=displayName,mail');
        return ($u['displayName'] ?? $upn) . ' <' . ($u['mail'] ?? $upn) . '>';
    }
}
