<?php
declare(strict_types=1);

namespace App\Services\M365;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Sessions;
use App\Core\Settings;

/**
 * Σύνδεση με λογαριασμό Microsoft (OpenID Connect, authorization code + PKCE, εμπιστευτικός client).
 * Ο χρήστης βρίσκεται από το Entra object ID (ή, την πρώτη φορά, από το όνομα χρήστη / email = UPN και συνδέεται).
 * Ρόλος από τις ομάδες του Entra· νέος χρήστης δημιουργείται αν επιτρέπεται. Όσοι απενεργοποιούνται στο Entra
 * απενεργοποιούνται και εδώ (έλεγχος σε κάθε σύνδεση και κάθε ώρα από τον συγχρονισμό).
 */
final class Sso
{
    /** Διεύθυνση σύνδεσης στο Microsoft· τα στοιχεία της απόπειρας κρατιούνται στη συνεδρία. */
    public static function start(int $tenantId): string
    {
        $c = Graph::config();
        if (!$c['sso'] || !Graph::ready()) {
            throw new GraphException('Η σύνδεση με Microsoft δεν είναι ενεργή για αυτή την εταιρεία.');
        }
        $verifier = self::b64(random_bytes(48));
        $_SESSION['ms_sso'] = ['state' => bin2hex(random_bytes(16)), 'nonce' => bin2hex(random_bytes(16)), 'verifier' => $verifier, 'tid' => $tenantId, 'at' => time()];
        return Graph::LOGIN . '/' . rawurlencode($c['tenant']) . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id' => $c['client_id'], 'response_type' => 'code', 'redirect_uri' => Graph::redirectUri(), 'response_mode' => 'query',
            'scope' => 'openid profile email', 'state' => $_SESSION['ms_sso']['state'], 'nonce' => $_SESSION['ms_sso']['nonce'],
            'code_challenge' => self::b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'prompt' => 'select_account',
        ]);
    }

    /** Η απόπειρα που ξεκίνησε (έλεγχος state, λήξη 10′). */
    public static function pending(string $state): array
    {
        $p = $_SESSION['ms_sso'] ?? null;
        unset($_SESSION['ms_sso']);
        if (!is_array($p) || !hash_equals((string) $p['state'], $state) || time() - (int) $p['at'] > 600) {
            throw new GraphException('Η σύνδεση με Microsoft έληξε ή δεν ξεκίνησε από εδώ. Δοκιμάστε ξανά.');
        }
        return $p;
    }

    /**
     * Ανταλλαγή του code με id_token και έλεγχος των claims.
     * @return array{oid:string, upn:string, email:string, name:string}
     */
    public static function exchange(string $code, array $pending): array
    {
        $c = Graph::config();
        $j = Graph::tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => Graph::redirectUri(),
            'code_verifier' => (string) $pending['verifier'], 'scope' => 'openid profile email']);
        return self::claims((string) ($j['id_token'] ?? ''), (string) $pending['nonce'], $c['tenant'], $c['client_id']);
    }

    /**
     * Έλεγχος id_token. Το token ήρθε απευθείας από το token endpoint μέσω TLS με το client secret (OIDC §3.1.3.7),
     * οπότε ελέγχονται εκδότης, παραλήπτης, tenant, λήξη και nonce.
     */
    public static function claims(string $idToken, string $nonce, string $tenant, string $clientId, ?int $now = null): array
    {
        $parts = explode('.', $idToken);
        $p = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        $now ??= time();
        $bad = match (true) {
            !is_array($p) => 'άκυρο id_token',
            ($p['aud'] ?? '') !== $clientId => 'άλλη εφαρμογή (aud)',
            strcasecmp((string) ($p['tid'] ?? ''), $tenant) !== 0 => 'λογαριασμός άλλου οργανισμού',
            ($p['iss'] ?? '') !== Graph::LOGIN . '/' . ($p['tid'] ?? '') . '/v2.0' => 'άλλος εκδότης (iss)',
            (int) ($p['exp'] ?? 0) < $now - 60 || (int) ($p['nbf'] ?? 0) > $now + 300 => 'έληξε',
            !hash_equals($nonce, (string) ($p['nonce'] ?? '')) => 'άλλο nonce',
            empty($p['oid']) => 'χωρίς object ID',
            default => null,
        };
        if ($bad !== null) {
            throw new GraphException('Η απάντηση του Microsoft απορρίφθηκε: ' . $bad . '.');
        }
        $upn = mb_strtolower(trim((string) ($p['preferred_username'] ?? $p['upn'] ?? '')));
        return ['oid' => (string) $p['oid'], 'upn' => $upn, 'email' => mb_strtolower(trim((string) ($p['email'] ?? $upn))), 'name' => trim((string) ($p['name'] ?? '')) ?: $upn];
    }

    /** Η απάντηση του Microsoft όταν η τελευταία groups() επέστρεψε null (για το μήνυμα και το audit). */
    public static ?string $groupsError = null;

    /**
     * Ομάδες του χρήστη στο Entra (και εμφωλευμένες). null = δεν ήταν δυνατό να διαβαστούν (η αιτία στο $groupsError).
     * Πρώτα με OData cast (μόνο ομάδες)· αν απορριφθεί, χωρίς cast με φιλτράρισμα του τύπου στην εφαρμογή.
     */
    public static function groups(string $oid): ?array
    {
        self::$groupsError = null;
        $base = '/users/' . rawurlencode($oid) . '/transitiveMemberOf';
        try {
            try {
                return self::page($base . '/microsoft.graph.group?$select=id&$top=999', false);
            } catch (GraphException $e) {
                if ($e->getCode() !== 400 && $e->getCode() !== 404) {
                    throw $e;
                }
                return self::page($base . '?$select=id&$top=999', true);
            }
        } catch (GraphException $e) {
            $first = $e;
        }
        // Η ανάγνωση από τον χρήστη θέλει και User.Read.All· με μόνο GroupMember.Read.All ελέγχονται οι δηλωμένες ομάδες μία-μία
        $mapped = array_keys(Graph::config()['sso_groups']);
        if ($first->getCode() === 403 && $mapped) {
            try {
                return self::memberOf($oid, $mapped);
            } catch (GraphException $e) {
                self::$groupsError = $first->getMessage() . ' · ' . $e->getMessage();
                return null;
            }
        }
        self::$groupsError = $first->getMessage();
        return null;
    }

    /**
     * Σε ποιες από τις δηλωμένες ομάδες ανήκει (και εμφωλευμένα) ο χρήστης, ελέγχοντας από την πλευρά της ομάδας.
     * Αρκεί το GroupMember.Read.All. Ομάδα που δεν υπάρχει πια (404) αγνοείται.
     */
    public static function memberOf(string $oid, array $groupIds): array
    {
        $in = [];
        $filter = rawurlencode("id eq '" . str_replace("'", "''", $oid) . "'");
        foreach ($groupIds as $gid) {
            try {
                $r = Graph::call('GET', '/groups/' . rawurlencode((string) $gid) . '/transitiveMembers/microsoft.graph.user?$filter=' . $filter . '&$count=true&$select=id', null, ['ConsistencyLevel: eventual']);
            } catch (GraphException $e) {
                if ($e->getCode() === 404) {
                    continue;
                }
                throw $e;
            }
            if (!empty($r['value'])) {
                $in[] = mb_strtolower((string) $gid);
            }
        }
        return $in;
    }

    /** Όλες οι σελίδες ενός αποτελέσματος (έως 10). */
    private static function page(string $next, bool $onlyGroups): array
    {
        $ids = [];
        for ($i = 0; $next && $i < 10; $i++) {
            $r = Graph::call('GET', $next);
            foreach ((array) ($r['value'] ?? []) as $g) {
                if (!$onlyGroups || ($g['@odata.type'] ?? '') === '#microsoft.graph.group') {
                    $ids[] = mb_strtolower((string) $g['id']);
                }
            }
            $next = $r['@odata.nextLink'] ?? null;
        }
        return $ids;
    }

    /** Ρόλος από τις ομάδες (η πρώτη αντιστοίχιση που ταιριάζει) ή ο προεπιλεγμένος· null = καμία πρόσβαση. */
    public static function roleFor(?array $groups): ?string
    {
        $c = Graph::config();
        $roles = Auth::roles();
        foreach ($c['sso_groups'] as $gid => $role) {
            if ($groups !== null && in_array(mb_strtolower($gid), $groups, true) && isset($roles[$role])) {
                return $role;
            }
        }
        return $c['sso_default'] !== '' && isset($roles[$c['sso_default']]) ? $c['sso_default'] : null;
    }

    /**
     * Ο χρήστης της εφαρμογής για τον λογαριασμό Microsoft: εύρεση, σύνδεση λογαριασμού, ρόλος από ομάδες ή δημιουργία.
     * @param ?array $groups null = άγνωστες (δεν αλλάζει ο ρόλος υπάρχοντος χρήστη)
     */
    public static function resolve(array $cl, ?array $groups, ?bool $enabled = true): array
    {
        $db = App::db();
        $c = Graph::config();
        if ($enabled === false) {
            throw new GraphException('Ο λογαριασμός Microsoft είναι απενεργοποιημένος.');
        }
        $u = $db->one('SELECT * FROM users WHERE tenant_id = {T} AND ms_oid = ?', [$cl['oid']]);
        if (!$u && $cl['upn'] !== '') {
            // Πρώτη σύνδεση: υπάρχων χρήστης με ίδιο όνομα χρήστη ή email (UPN), που δεν έχει συνδεθεί με άλλον λογαριασμό
            $local = strstr($cl['upn'], '@', true) ?: $cl['upn'];
            $u = $db->one('SELECT * FROM users WHERE tenant_id = {T} AND ms_oid IS NULL AND (LOWER(username) = ? OR LOWER(email) = ? OR LOWER(email) = ?) ORDER BY CASE WHEN LOWER(username) = ? THEN 0 ELSE 1 END',
                [$cl['upn'], $cl['upn'], $cl['email'], $cl['upn']]) ?? $db->one('SELECT * FROM users WHERE tenant_id = {T} AND ms_oid IS NULL AND LOWER(username) = ? AND (email IS NULL OR email = \'\')', [$local]);
            if ($u) {
                $db->update('users', ['ms_oid' => $cl['oid'], 'ms_upn' => $cl['upn'], 'email' => $u['email'] ?: $cl['email']], 'id = ?', [$u['id']]);
                Audit::log('m365.link', (string) $u['id'], ['upn' => $cl['upn']], 'Ο χρήστης «' . $u['username'] . '» συνδέθηκε με τον λογαριασμό Microsoft ' . $cl['upn'], 'security', 'security', (int) $u['id']);
                $u = $db->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$u['id']]);
            }
        }
        $role = $c['sso_groups'] || $c['sso_default'] !== '' ? self::roleFor($groups) : null;
        if (!$u) {
            if (!$c['sso_create']) {
                throw new GraphException('Δεν υπάρχει χρήστης για τον λογαριασμό ' . $cl['upn'] . '. Ο διαχειριστής μπορεί να τον γράψει στο «Λογαριασμός Microsoft» του χρήστη σας (Χρήστες → επεξεργασία).');
            }
            if ($role === null) {
                throw new GraphException(self::noRole($cl, $groups));
            }
            $id = $db->insert('users', ['username' => self::username($cl['upn']), 'name' => mb_substr($cl['name'], 0, 120), 'role' => $role, 'active' => 1, 'created_at' => now(),
                'ms_oid' => $cl['oid'], 'ms_upn' => $cl['upn'], 'email' => $cl['email'] ?: null]);
            Audit::log('m365.user_created', (string) $id, ['upn' => $cl['upn'], 'role' => $role], 'Νέος χρήστης από Microsoft 365: ' . $cl['name'] . ' (' . $cl['upn'] . ') · ρόλος ' . Auth::roleLabel($role), 'security', 'security', $id);
            return $db->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$id]);
        }
        if (!(int) $u['active']) {
            throw new GraphException('Ο χρήστης «' . $u['username'] . '» είναι απενεργοποιημένος στην εφαρμογή.');
        }
        $upd = ['ms_upn' => $cl['upn'], 'name' => $cl['name'] !== '' ? mb_substr($cl['name'], 0, 120) : $u['name']];
        if ($groups !== null && ($c['sso_groups'] || $c['sso_default'] !== '')) {
            if ($role === null) {
                throw new GraphException('Ο λογαριασμός ' . $cl['upn'] . ' δεν ανήκει πλέον σε ομάδα με πρόσβαση στην εφαρμογή.');
            }
            $lastAdmin = $u['role'] === 'admin' && (int) $db->value("SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND role = 'admin' AND active = 1") <= 1;
            if ($role !== $u['role'] && !$lastAdmin) {
                $upd['role'] = $role;
                Audit::log('m365.role', (string) $u['id'], ['from' => $u['role'], 'to' => $role], 'Ρόλος από ομάδα Entra: ' . Auth::roleLabel($u['role']) . ' → ' . Auth::roleLabel($role), 'security', 'security', (int) $u['id']);
            }
        }
        $db->update('users', $upd, 'id = ?', [$u['id']]);
        return $db->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$u['id']]);
    }

    /**
     * Γιατί δεν δόθηκε ρόλος: ομάδες που δεν διαβάστηκαν, καμία αντιστοίχιση στις Ρυθμίσεις ή ομάδα χωρίς πρόσβαση.
     * Οι ομάδες του λογαριασμού γράφονται στο audit log, ώστε ο διαχειριστής να βρει το Object ID που χρειάζεται.
     */
    private static function noRole(array $cl, ?array $groups): string
    {
        $c = Graph::config();
        Audit::log('m365.denied', null, ['upn' => $cl['upn'], 'groups' => $groups === null ? null : array_slice($groups, 0, 50), 'error' => $groups === null ? self::$groupsError : null],
            'Σύνδεση με Microsoft χωρίς ρόλο: ' . $cl['upn'] . ($groups === null ? ' (οι ομάδες δεν διαβάστηκαν)' : ' · ομάδες: ' . count($groups)), 'security', 'security');
        $link = ' Αν έχετε ήδη χρήστη στην εφαρμογή, ο διαχειριστής μπορεί να γράψει το ' . $cl['upn'] . ' στο «Λογαριασμός Microsoft» του χρήστη σας.';
        if ($groups === null) {
            return 'Δεν ήταν δυνατό να διαβαστούν οι ομάδες του λογαριασμού ' . $cl['upn'] . ' στο Entra. Απάντηση Microsoft: ' . (self::$groupsError ?? 'άγνωστη') . ' · Χρειάζονται τα δικαιώματα User.Read.All και GroupMember.Read.All (Application) με «Grant admin consent»· η «Δοκιμή σύνδεσης» στις Ρυθμίσεις δείχνει ποια δικαιώματα βλέπει η εφαρμογή.' . $link;
        }
        if (!$c['sso_groups'] && $c['sso_default'] === '') {
            return 'Δεν έχουν οριστεί ομάδες Entra με πρόσβαση (Ρυθμίσεις → Microsoft 365 → Ομάδες Entra → ρόλοι).' . $link;
        }
        return 'Ο λογαριασμός ' . $cl['upn'] . ' δεν ανήκει σε ομάδα με πρόσβαση στην εφαρμογή (' . count($groups) . ' ομάδες στο Entra, καμία από τις δηλωμένες· οι ομάδες του φαίνονται στο Audit log).' . $link;
    }
    /** Μοναδικό όνομα χρήστη από το UPN (π.χ. maria@… → maria, maria2…). */
    private static function username(string $upn): string
    {
        $base = mb_substr(preg_replace('/[^a-z0-9._-]/', '', strtolower(strstr($upn, '@', true) ?: $upn)) ?: 'user', 0, 50);
        $name = $base;
        for ($i = 2; App::db()->value('SELECT id FROM users WHERE tenant_id = {T} AND username = ?', [$name]); $i++) {
            $name = $base . $i;
        }
        return $name;
    }

    /** Είναι ενεργός ο λογαριασμός στο Entra; null = άγνωστο (π.χ. χωρίς δικαίωμα User.Read.All). */
    public static function enabled(string $oid): ?bool
    {
        try {
            return (bool) (Graph::call('GET', '/users/' . rawurlencode($oid) . '?$select=accountEnabled')['accountEnabled'] ?? true);
        } catch (GraphException $e) {
            return $e->getCode() === 404 ? false : null;
        }
    }

    /**
     * Από τον συγχρονισμό, κάθε ώρα: όσοι απενεργοποιήθηκαν ή διαγράφηκαν στο Entra απενεργοποιούνται εδώ και αποσυνδέονται.
     * @return array{checked:int, disabled:int}
     */
    public static function tick(?int $now = null): array
    {
        $now ??= time();
        $c = Graph::config();
        $out = ['checked' => 0, 'disabled' => 0];
        if (!$c['sso'] || !$c['sso_disable'] || !Graph::ready() || (int) strtotime((string) (Settings::meta('m365_users_at') ?: '2000-01-01')) > $now - 3600) {
            return $out;
        }
        Settings::setMeta('m365_users_at', date('Y-m-d H:i:s', $now));
        $db = App::db();
        foreach ($db->all('SELECT id, username, ms_oid, role FROM users WHERE tenant_id = {T} AND active = 1 AND ms_oid IS NOT NULL LIMIT 300') as $u) {
            $out['checked']++;
            if (self::enabled((string) $u['ms_oid']) !== false) {
                continue;
            }
            if ($u['role'] === 'admin' && (int) $db->value("SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND role = 'admin' AND active = 1") <= 1) {
                continue;   // ποτέ ο τελευταίος διαχειριστής
            }
            $db->update('users', ['active' => 0], 'id = ?', [$u['id']]);
            foreach ($db->column('SELECT id FROM user_sessions WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL', [$u['id']]) as $sid) {
                Sessions::end((int) $sid, 'user_disabled');
            }
            $out['disabled']++;
            Audit::log('m365.user_disabled', (string) $u['id'], ['oid' => $u['ms_oid']], 'Ο χρήστης «' . $u['username'] . '» απενεργοποιήθηκε: ο λογαριασμός Microsoft είναι ανενεργός ή διαγράφηκε', 'security', 'security', (int) $u['id']);
        }
        return $out;
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
