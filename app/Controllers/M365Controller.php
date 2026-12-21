<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Tenant;
use App\Services\M365\Graph;
use App\Services\M365\GraphException;
use App\Services\M365\Sso;
use App\Services\M365\Teams;

/** Microsoft 365: σύνδεση με λογαριασμό Microsoft, ρυθμίσεις, έλεγχος σύνδεσης. */
final class M365Controller
{
    /** Hosts που δέχονται webhook για κανάλι Teams (Workflows / Power Automate και τα παλιά connectors). */
    public const WEBHOOK_HOSTS = ['.logic.azure.com', '.powerplatform.com', '.webhook.office.com', '.azure-api.net'];

    // ---------- Σύνδεση με Microsoft ----------

    public function start(): never
    {
        $code = trim((string) input('company', '')) ?: (string) ($_COOKIE['mys_co'] ?? '');
        $tenant = $code !== '' ? Tenant::byCode($code) : (Tenant::count() > 1 ? null : Tenant::find(1));
        if (!$tenant && Tenant::count() <= 1) {
            $tenant = Tenant::find(1);
        }
        if (!$tenant || !(int) $tenant['active']) {
            flash('error', Tenant::count() > 1 ? 'Γράψτε πρώτα τον κωδικό εταιρείας και πατήστε «Σύνδεση με Microsoft».' : 'Η εταιρεία δεν είναι ενεργή.');
            redirect('/login');
        }
        Tenant::set((int) $tenant['id']);
        $_SESSION['login_company'] = $code;
        try {
            header('Location: ' . Sso::start((int) $tenant['id']), true, 302);
            exit;
        } catch (GraphException $e) {
            flash('error', $e->getMessage());
            redirect('/login');
        }
    }

    public function callback(): never
    {
        try {
            $p = Sso::pending((string) input('state', ''));
            Tenant::set((int) $p['tid']);
            if (input('error') !== null) {
                $desc = (string) input('error_description', '');
                throw new GraphException(input('error') === 'access_denied' ? 'Η σύνδεση με Microsoft ακυρώθηκε.' : Graph::authError(['error' => (string) input('error'), 'error_description' => $desc], 400));
            }
            $cl = Sso::exchange((string) input('code', ''), $p);
            $u = Sso::resolve($cl, Sso::groups($cl['oid']), Sso::enabled($cl['oid']));
        } catch (GraphException $e) {
            Audit::log('login.failed', null, ['mode' => 'microsoft', 'reason' => mb_substr($e->getMessage(), 0, 150)], 'Αποτυχία σύνδεσης με Microsoft: ' . mb_substr($e->getMessage(), 0, 150), 'security', 'security');
            flash('error', $e->getMessage());
            redirect('/login');
        }
        // Ο χρήστης ταυτοποιήθηκε στο Microsoft (με MFA όπου ισχύει): η άλλη συνεδρία του κλείνει χωρίς ερώτηση
        $r = Auth::open($u, 'microsoft', ['takeover' => 1]);
        if (!$r['ok']) {
            flash('error', $r['error']);
            redirect('/login');
        }
        $tenant = Tenant::row();
        $_SESSION['tid'] = Tenant::id();
        $_SESSION['home'] = ['tid' => Tenant::id(), 'uid' => (int) $_SESSION['uid']];
        setcookie('mys_co', (string) ($tenant['code'] ?? ''), ['expires' => time() + 86400 * 365, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        $to = $_SESSION['intended'] ?? '/';
        unset($_SESSION['intended'], $_SESSION['login_opts'], $_SESSION['login_company']);
        redirect($to);
    }

    /** Εμφανίζεται το κουμπί στη σελίδα σύνδεσης; (κάποια εταιρεία έχει ενεργό SSO) */
    public static function loginButton(): bool
    {
        try {
            foreach (Tenant::all(true) as $t) {
                if (Tenant::as((int) $t['id'], static fn() => Graph::config()['sso'] && Graph::ready())) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }

    // ---------- Ρυθμίσεις ----------

    /** Από τη φόρμα των Ρυθμίσεων (marker m365_form). Επιστρέφει μήνυμα προειδοποίησης ή null. */
    public static function saveFrom(array $in): ?string
    {
        $before = Graph::config();
        $warn = [];
        $guid = static function (string $k, string $label) use ($in, &$warn): string {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '' && !Graph::guid($v)) {
                $warn[] = $label . ': μη έγκυρο (μορφή xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx).';
                return '';
            }
            return strtolower($v);
        };
        $mail = static function (string $k) use ($in, &$warn): string {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $warn[] = 'Μη έγκυρη διεύθυνση γραμματοκιβωτίου: ' . $v;
                return '';
            }
            return strtolower($v);
        };
        $groups = [];
        foreach ((array) ($in['m365_group_id'] ?? []) as $i => $gid) {
            $gid = strtolower(trim((string) $gid));
            $role = (string) ($in['m365_group_role'][$i] ?? '');
            if ($gid === '') {
                continue;
            }
            if (!Graph::guid($gid) || !isset(Auth::roles()[$role])) {
                $warn[] = 'Ομάδα Entra «' . mb_substr($gid, 0, 40) . '»: χρειάζεται Object ID ομάδας και ρόλος.';
                continue;
            }
            $groups[$gid] = $role;
        }
        $url = rtrim(trim((string) ($in['m365_public_url'] ?? '')), '/');
        if ($url !== '' && !preg_match('#^https://[^/\s]+$#i', $url)) {
            $warn[] = 'Η διεύθυνση της εφαρμογής πρέπει να είναι https://… χωρίς διαδρομή.';
            $url = $before['public_url'];
        }
        $site = trim((string) ($in['m365_site'] ?? ''));
        $pick = static fn(string $k, array $allowed) => array_values(array_intersect(array_map('strval', (array) ($in[$k] ?? [])), $allowed));
        Graph::update([
            'tenant' => $guid('m365_tenant', 'Directory (tenant) ID'), 'client_id' => $guid('m365_client', 'Application (client) ID'), 'public_url' => $url,
            'sso' => !empty($in['m365_sso']), 'sso_create' => !empty($in['m365_sso_create']), 'sso_only' => !empty($in['m365_sso_only']), 'sso_disable' => !empty($in['m365_sso_disable']),
            'sso_groups' => $groups, 'sso_default' => isset(Auth::roles()[(string) ($in['m365_sso_default'] ?? '')]) ? (string) $in['m365_sso_default'] : '',
            'mail' => !empty($in['m365_mail']), 'mail_from' => $mail('m365_mail_from'), 'mail_save' => !empty($in['m365_mail_save']),
            'teams' => !empty($in['m365_teams']), 'teams_events' => $pick('m365_teams_events', array_keys(Teams::EVENTS)), 'teams_cutoff_min' => max(5, min(180, (int) ($in['m365_teams_cutoff_min'] ?? 30))),
            'files' => !empty($in['m365_files']), 'site' => mb_substr($site, 0, 300), 'folder' => mb_substr(trim(\App\Services\M365\Files::safe(str_replace('/', ' ', (string) ($in['m365_folder'] ?? 'Softify Picking')))), 0, 80),
            'files_what' => $pick('m365_files_what', array_keys(\App\Services\M365\Files::WHAT)), 'cod_folder' => !empty($in['m365_cod_folder']),
            'cod_mailbox' => $mail('m365_cod_mailbox'), 'cod_mail_folder' => mb_substr(trim((string) ($in['m365_cod_mail_folder'] ?? '')) ?: 'Αντικαταβολές', 0, 80),
            'calendar' => !empty($in['m365_calendar']), 'cal_mailbox' => $mail('m365_cal_mailbox'), 'cal_what' => $pick('m365_cal_what', array_keys(\App\Services\M365\Calendar::WHAT)),
        ]);
        if ($site !== $before['site']) {
            \App\Core\Settings::setMeta('m365_drive', '');
        }
        $secretChanged = false;
        if (!empty($in['m365_secret_clear'])) {
            Graph::setSecret(null);
            $secretChanged = true;
        } elseif (($sec = trim((string) ($in['m365_secret'] ?? ''))) !== '') {
            Graph::setSecret($sec, (string) ($in['m365_secret_expires'] ?? ''));
            $secretChanged = true;
        } elseif (($in['m365_secret_expires'] ?? null) !== null && $before['has_secret']) {
            Graph::update(['secret_expires' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $in['m365_secret_expires']) ? (string) $in['m365_secret_expires'] : '']);
        }
        if ($before['tenant'] !== Graph::config()['tenant'] || $before['client_id'] !== Graph::config()['client_id']) {
            \App\Core\Settings::setMeta('m365_token', '');
        }
        $hook = trim((string) ($in['m365_webhook'] ?? ''));
        if (!empty($in['m365_webhook_clear'])) {
            Graph::setWebhook(null);
        } elseif ($hook !== '') {
            $host = strtolower((string) parse_url($hook, PHP_URL_HOST));
            if (!str_starts_with($hook, 'https://') || !array_filter(self::WEBHOOK_HOSTS, static fn($h) => str_ends_with($host, $h))) {
                $warn[] = 'Το webhook του Teams πρέπει να είναι διεύθυνση https από Workflows / Power Automate (…logic.azure.com ή …powerplatform.com).';
            } else {
                Graph::setWebhook($hook);
            }
        }
        $after = Graph::config();
        $changed = [];
        foreach ($after as $k => $v) {
            if (($before[$k] ?? null) !== $v && !in_array($k, ['secret_hint', 'has_webhook'], true)) {
                $changed[$k] = ['from' => $before[$k] ?? null, 'to' => $v];
            }
        }
        if ($changed || $secretChanged) {
            Audit::log('m365.settings', null, $changed + ($secretChanged ? ['secret' => 'changed'] : []), 'Ρυθμίσεις Microsoft 365: ' . implode(', ', array_keys($changed + ($secretChanged ? ['secret' => 1] : []))), 'security', 'settings');
        }
        if ($after['mail'] && ($why = \App\Services\M365\Outlook::problem())) {
            $warn[] = 'Email μέσω Outlook: ' . $why;
        }
        return $warn ? implode(' ', $warn) : null;
    }

    public function test(): never
    {
        json_out(['ok' => true, 'results' => array_map(static fn($r) => ['label' => $r[0], 'ok' => $r[1], 'text' => $r[2]], Graph::test())]);
    }

    public function teamsTest(): never
    {
        try {
            Teams::post(Teams::card('Δοκιμαστικό μήνυμα', 'Οι ειδοποιήσεις από το ' . \App\Core\Brand::title() . ' φτάνουν σε αυτό το κανάλι.', ['Από' => (string) (user()['name'] ?? '')], '/dashboard', 'ok'));
            Audit::log('m365.teams_test', null, [], 'Δοκιμαστικό μήνυμα στο Teams', 'info', 'settings');
            json_out(['ok' => true]);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /** «Συγχρονισμός τώρα»: εκτελεί αμέσως τον κύκλο του Microsoft 365. */
    public function syncNow(): never
    {
        \App\Core\Settings::setMeta('m365_cod_at', '');
        $r = \App\Services\M365\Sync::tick();
        Audit::log('m365.sync', null, $r, 'Συγχρονισμός Microsoft 365 με το χέρι', 'info', 'settings');
        json_out(['ok' => true, 'results' => $r]);
    }
}
