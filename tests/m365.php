<?php
declare(strict_types=1);

/**
 * Tests: Microsoft 365 (σύνδεση εφαρμογής, Σύνδεση με Microsoft, Outlook, Teams, SharePoint, ημερολόγιο).
 * Καμία πραγματική κλήση: το Http::$fake απαντά σαν το Entra / Graph. Φορτώνεται από το tests/run.php.
 */

use App\Carriers\Http;
use App\Core\App;
use App\Core\Auth;
use App\Core\Settings;
use App\Services\M365\Calendar;
use App\Services\M365\Files;
use App\Services\M365\Graph;
use App\Services\M365\GraphException;
use App\Services\M365\Outlook;
use App\Services\M365\Sso;
use App\Services\M365\Sync;
use App\Services\M365\Teams;

$md = App::db();
$TEN = '11111111-2222-3333-4444-555555555555';
$CLI = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
$GA = '0a0a0a0a-0000-0000-0000-00000000000a';   // ομάδα → admin
$GP = '0b0b0b0b-0000-0000-0000-00000000000b';   // ομάδα → picker
$roles = array_keys(Auth::roles());
$pickRole = in_array('picker', $roles, true) ? 'picker' : $roles[count($roles) - 1];

// ---------- Ρυθμίσεις & token ----------
check('M365: χωρίς ρυθμίσεις δεν είναι έτοιμο και το email μένει στο SMTP', !Graph::ready() && Graph::config()['mail'] === false && !Outlook::active());
Graph::update(['tenant' => $TEN, 'client_id' => $CLI]);
Graph::setSecret('S3cr3t~value.for-tests', '2027-06-30');
$rawCfg = (string) json_encode(Settings::get('m365'));
check('M365: το secret αποθηκεύεται κρυπτογραφημένο, μόνο με ένδειξη', Graph::ready() && !str_contains($rawCfg, 'S3cr3t') && Graph::config()['has_secret'] && Graph::config()['secret_expires'] === '2027-06-30'
    && !str_contains((string) Graph::config()['secret_hint'], 'S3cr3t'));
check('M365: έλεγχος μορφής GUID', Graph::guid($TEN) && !Graph::guid('abc') && !Graph::guid($TEN . 'x'));

$calls = [];
$graph = [];   // "METHOD path" (χωρίς query) => callable|array απάντησης
Http::$fake = static function (string $m, string $url, array $h, ?string $body) use (&$calls, &$graph, $TEN) {
    $calls[] = [$m, $url, $h, $body];
    if (str_contains($url, '/oauth2/v2.0/token')) {
        parse_str((string) $body, $f);
        if (($f['client_secret'] ?? '') !== 'S3cr3t~value.for-tests') {
            return [401, json_encode(['error' => 'invalid_client', 'error_description' => "AADSTS7000215: Invalid client secret provided.\r\nTrace ID: x"])];
        }
        if (($f['grant_type'] ?? '') === 'authorization_code') {
            return [200, json_encode(['access_token' => 'user-at', 'id_token' => $GLOBALS['m365_idt'] ?? ''])];
        }
        return [200, json_encode(['access_token' => 'app-token-' . count($calls), 'expires_in' => 3599])];
    }
    $path = preg_replace('#^https://graph\.microsoft\.com/v1\.0#', '', strtok($url, '?'));
    $key = $m . ' ' . rawurldecode($path);
    foreach ($graph as $k => $resp) {
        if ($k === $key || (str_ends_with($k, '*') && str_starts_with($key, substr($k, 0, -1)))) {
            $r = is_callable($resp) ? $resp($url, $body) : $resp;
            return [$r[0], is_string($r[1]) ? $r[1] : json_encode($r[1]), 'application/json'];
        }
    }
    return [404, json_encode(['error' => ['code' => 'itemNotFound', 'message' => 'not found: ' . $key]])];
};
Settings::setMeta('m365_token', '');
$t1 = Graph::token();
$t2 = Graph::token();
$tokCalls = count(array_filter($calls, static fn($c) => str_contains($c[1], '/oauth2/')));
$tokBody = [];
parse_str((string) ($calls[0][3] ?? ''), $tokBody);
check('M365: token εφαρμογής (client credentials) με cache κρυπτογραφημένη', $t1 === $t2 && $tokCalls === 1 && ($tokBody['grant_type'] ?? '') === 'client_credentials'
    && ($tokBody['scope'] ?? '') === 'https://graph.microsoft.com/.default' && str_contains($calls[0][1], '/' . $TEN . '/oauth2/v2.0/token')
    && !str_contains((string) Settings::meta('m365_token'), 'app-token'));
check('M365: τα σφάλματα του Entra εξηγούνται στα ελληνικά', str_contains(Graph::authError(['error_description' => 'AADSTS7000215: Invalid client secret'], 401), 'Value')
    && str_contains(Graph::authError(['error_description' => 'AADSTS65001: consent'], 400), 'admin consent') && str_contains(Graph::authError(['error' => 'weird'], 400), 'weird'));
$graph['GET /users/x'] = [403, ['error' => ['code' => 'Authorization_RequestDenied', 'message' => 'Insufficient privileges']]];
try {
    Graph::call('GET', '/users/x');
    $gErr = null;
} catch (GraphException $e) {
    $gErr = $e;
}
check('M365: σφάλμα Graph → GraphException με HTTP κωδικό και κείμενο', $gErr !== null && $gErr->getCode() === 403 && $gErr->getMessage() !== '');
$calls = [];
$graph['GET /users/y'] = [401, ['error' => ['code' => 'InvalidAuthenticationToken', 'message' => 'expired']]];
try {
    Graph::call('GET', '/users/y');
} catch (GraphException) {
}
check('M365: 401 από το Graph σβήνει την cache του token', (string) Settings::meta('m365_token') === '');
Graph::token();
$graph['GET /users/z'] = [403, ['error' => ['code' => 'Authorization_RequestDenied', 'message' => 'Insufficient privileges']]];
try {
    Graph::call('GET', '/users/z');
} catch (GraphException) {
}
$b64 = static fn($x) => rtrim(strtr(base64_encode((string) json_encode($x)), '+/', '-_'), '=');
$tokR = Graph::roles($b64(['alg' => 'RS256']) . '.' . $b64(['roles' => ['User.Read.All', 'Mail.Send']]) . '.sig');
$cfgAll = ['sso' => true, 'mail' => true, 'cod_mailbox' => '', 'files' => true, 'calendar' => false];
check('M365: 403 σβήνει την cache του token (νέο δικαίωμα ισχύει αμέσως)· η δοκιμή δείχνει τι δικαιώματα λείπουν',
    (string) Settings::meta('m365_token') === '' && $tokR === ['Mail.Send', 'User.Read.All'] && Graph::roles('not-a-jwt') === []
    && Graph::missing($tokR, $cfgAll) === ['GroupMember.Read.All', 'Sites.ReadWrite.All'] && Graph::missing(['Directory.Read.All', 'Sites.Selected', 'Mail.Send'], $cfgAll) === []);

// ---------- Σύνδεση με Microsoft: id_token ----------
$jwt = static function (array $p): string {
    $b = static fn($x) => rtrim(strtr(base64_encode((string) json_encode($x)), '+/', '-_'), '=');
    return $b(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $b($p) . '.sig';
};
$now = time();
$good = ['aud' => $CLI, 'tid' => $TEN, 'iss' => Graph::LOGIN . '/' . $TEN . '/v2.0', 'exp' => $now + 3600, 'nbf' => $now - 10, 'nonce' => 'n-123', 'oid' => 'oid-maria',
    'preferred_username' => 'Maria@Contoso.gr', 'name' => 'Μαρία Π.'];
$cl = Sso::claims($jwt($good), 'n-123', $TEN, $CLI, $now);
$rej = static function (array $p) use ($jwt, $TEN, $CLI, $now): bool {
    try {
        Sso::claims($jwt($p), 'n-123', $TEN, $CLI, $now);
        return false;
    } catch (GraphException) {
        return true;
    }
};
check('M365 SSO: id_token δεκτό, UPN σε πεζά', $cl['oid'] === 'oid-maria' && $cl['upn'] === 'maria@contoso.gr' && $cl['name'] === 'Μαρία Π.');
check('M365 SSO: απορρίπτεται άλλη εφαρμογή, άλλος tenant, άλλος εκδότης, ληγμένο, άλλο nonce, χωρίς oid',
    $rej(['aud' => 'other'] + $good) && $rej(['tid' => '99999999-2222-3333-4444-555555555555'] + $good) && $rej(['iss' => 'https://evil/v2.0'] + $good)
    && $rej(['exp' => $now - 3600] + $good) && $rej(['nonce' => 'x'] + $good) && $rej(array_diff_key($good, ['oid' => 1])));

$_SESSION = [];
Graph::update(["sso" => true]);
$authUrl = Sso::start(1);
parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $q);
$pend = Sso::pending((string) $q['state']);
check('M365 SSO: αίτημα σύνδεσης με PKCE (S256), state και nonce', str_starts_with($authUrl, Graph::LOGIN . '/' . $TEN . '/oauth2/v2.0/authorize?') && $q['client_id'] === $CLI
    && $q['code_challenge_method'] === 'S256' && strlen((string) $q['code_challenge']) >= 43 && $q['response_type'] === 'code' && str_contains((string) $q['scope'], 'openid')
    && $q['redirect_uri'] === Graph::redirectUri() && !empty($pend['nonce']) && !empty($pend['verifier']));
$badState = false;
try {
    Sso::pending('wrong');
} catch (GraphException) {
    $badState = true;
}
$GLOBALS['m365_idt'] = $jwt(['nonce' => $pend['nonce']] + $good);
$calls = [];
$ex = Sso::exchange('the-code', $pend);
$xb = [];
foreach ($calls as $c) {
    if (str_contains($c[1], '/oauth2/')) {
        parse_str((string) $c[3], $xb);
    }
}
check('M365 SSO: άγνωστο state απορρίπτεται· ο κωδικός ανταλλάσσεται με code_verifier', $badState && $ex['oid'] === 'oid-maria' && ($xb['grant_type'] ?? '') === 'authorization_code'
    && ($xb['code'] ?? '') === 'the-code' && ($xb['code_verifier'] ?? '') === $pend['verifier']);

// Ομάδες: με cast, και αν απορριφθεί χωρίς cast (μόνο τα #microsoft.graph.group)· η απάντηση του Microsoft κρατιέται
$graph['GET /users/oid-g1/transitiveMemberOf/microsoft.graph.group'] = [200, ['value' => [['id' => 'AAAA-1'], ['id' => 'bbbb-2']]]];
$graph['GET /users/oid-g2/transitiveMemberOf/microsoft.graph.group'] = [400, ['error' => ['code' => 'Request_UnsupportedQuery', 'message' => 'Unsupported query.']]];
$graph['GET /users/oid-g2/transitiveMemberOf'] = [200, ['value' => [['@odata.type' => '#microsoft.graph.group', 'id' => 'cccc-3'], ['@odata.type' => '#microsoft.graph.directoryRole', 'id' => 'role-1']]]];
$graph['GET /users/oid-g3/transitiveMemberOf/microsoft.graph.group'] = [403, ['error' => ['code' => 'Authorization_RequestDenied', 'message' => 'Insufficient privileges to complete the operation.']]];
$g1 = Sso::groups('oid-g1');
$g2 = Sso::groups('oid-g2');
$g3 = Sso::groups('oid-g3');
check('M365 SSO: ομάδες με cast ή χωρίς (μόνο ομάδες)· σε άρνηση null με την ακριβή απάντηση του Microsoft',
    $g1 === ['aaaa-1', 'bbbb-2'] && $g2 === ['cccc-3'] && $g3 === null && str_contains((string) Sso::$groupsError, 'Authorization_RequestDenied') && str_contains((string) Sso::$groupsError, '403'),
    json_encode([$g1, $g2, $g3, Sso::$groupsError]));
// Χωρίς User.Read.All (403 από τον χρήστη): έλεγχος από την πλευρά των δηλωμένων ομάδων, με μόνο GroupMember.Read.All
$hdrs = [];
$graph['GET /users/oid-g4/transitiveMemberOf/microsoft.graph.group'] = [403, ['error' => ['code' => 'Authorization_RequestDenied', 'message' => 'Insufficient privileges']]];
$graph['GET /groups/0a0a0a0a-0000-0000-0000-00000000000a/transitiveMembers/microsoft.graph.user'] = static function ($url) use (&$hdrs) {
    return [200, ['value' => str_contains(rawurldecode($url), "id eq 'oid-g4'") ? [['id' => 'oid-g4']] : []]];
};
$graph['GET /groups/0b0b0b0b-0000-0000-0000-00000000000b/transitiveMembers/microsoft.graph.user'] = [200, ['value' => []]];
$graph['GET /groups/0c0c0c0c-0000-0000-0000-00000000000c/transitiveMembers/microsoft.graph.user'] = [404, ['error' => ['code' => 'Request_ResourceNotFound', 'message' => 'gone']]];
Graph::update(['sso_groups' => [$GA => 'admin', $GP => $pickRole, '0c0c0c0c-0000-0000-0000-00000000000c' => 'admin']]);
$calls = [];
$g4 = Sso::groups('oid-g4');
$cl4 = array_values(array_filter($calls, static fn($c) => str_contains($c[1], '/groups/0a0a')));
$g5 = Sso::groups('oid-g3');
Graph::update(['sso_groups' => []]);
$g6 = Sso::groups('oid-g4');
check('M365 SSO: με μόνο GroupMember.Read.All ελέγχονται οι δηλωμένες ομάδες μία-μία (ConsistencyLevel)· χωρίς δηλωμένες, null με αιτία',
    $g4 === [$GA] && in_array('ConsistencyLevel: eventual', $cl4[0][2] ?? [], true) && str_contains(rawurldecode((string) ($cl4[0][1] ?? '')), '$count=true')
    && $g5 === [] && $g6 === null && str_contains((string) Sso::$groupsError, 'Authorization_RequestDenied'), json_encode([$g4, $g5, $g6, Sso::$groupsError]));
// ---------- Χρήστες: σύνδεση λογαριασμού, δημιουργία, ρόλοι ----------
Graph::update(['sso' => true, 'sso_create' => false, 'sso_groups' => [$GA => 'admin', $GP => $pickRole], 'sso_default' => '']);
$md->insert('users', ['username' => 'maria', 'name' => 'Maria', 'role' => 'admin', 'active' => 1, 'created_at' => now(), 'password_hash' => password_hash('pw-maria-1', PASSWORD_DEFAULT)]);
$md->insert('users', ['username' => 'nikos@contoso.gr', 'name' => 'Nikos', 'role' => $pickRole, 'active' => 1, 'created_at' => now()]);
$u = Sso::resolve($cl, [$GA], true);
check('M365 SSO: υπάρχων χρήστης συνδέεται με τον λογαριασμό (όνομα = τοπικό μέρος του UPN)', $u['username'] === 'maria' && $u['ms_oid'] === 'oid-maria' && $u['ms_upn'] === 'maria@contoso.gr' && $u['name'] === 'Μαρία Π.');
$u2 = Sso::resolve(['oid' => 'oid-nikos', 'upn' => 'nikos@contoso.gr', 'email' => 'nikos@contoso.gr', 'name' => 'Νίκος'], [$GA], true);
check('M365 SSO: ρόλος από ομάδα Entra ενημερώνεται στη σύνδεση', $u2['username'] === 'nikos@contoso.gr' && $u2['role'] === 'admin');
$u2 = Sso::resolve(['oid' => 'oid-nikos', 'upn' => 'nikos@contoso.gr', 'email' => 'nikos@contoso.gr', 'name' => 'Νίκος'], [$GP], true);
$md->run("UPDATE users SET active = 0 WHERE tenant_id = {T} AND role = 'admin' AND username <> 'maria'");
$um = Sso::resolve($cl, [$GP], true);
check('M365 SSO: ο τελευταίος ενεργός διαχειριστής δεν υποβιβάζεται', $u2['role'] === $pickRole && $um['role'] === 'admin');
$md->run("UPDATE users SET active = 1 WHERE tenant_id = {T} AND role = 'admin'");
$deny = static function (callable $fn): string {
    try {
        $fn();
        return '';
    } catch (GraphException $e) {
        return $e->getMessage();
    }
};
$newCl = ['oid' => 'oid-eleni', 'upn' => 'eleni@contoso.gr', 'email' => 'eleni@contoso.gr', 'name' => 'Ελένη'];
$e1 = $deny(static fn() => Sso::resolve($newCl, [$GP], true));
Graph::update(['sso_create' => true]);
$e2 = $deny(static fn() => Sso::resolve($newCl, ['ffffffff-0000-0000-0000-000000000000'], true));
$e3 = $deny(static fn() => Sso::resolve($newCl, [$GP], false));
$ue = Sso::resolve($newCl, [$GP], true);
$ue2 = Sso::resolve(['oid' => 'oid-eleni2', 'upn' => 'eleni@fabrikam.gr', 'email' => 'eleni@fabrikam.gr', 'name' => 'Ελένη Β.'], [$GP], true);
check('M365 SSO: νέος χρήστης μόνο με «Νέοι χρήστες αυτόματα» και ομάδα με πρόσβαση', $e1 !== '' && $e2 !== '' && $e3 !== '' && $ue['username'] === 'eleni' && $ue['role'] === $pickRole
    && $ue['ms_oid'] === 'oid-eleni' && $ue2['username'] === 'eleni2' && (int) $md->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type = 'm365.user_created'") >= 2,
    json_encode([$e1, $e2, $e3, $ue['username'] ?? null, $ue2['username'] ?? null]));
$md->run("UPDATE users SET active = 0 WHERE tenant_id = {T} AND ms_oid = 'oid-eleni2'");
check('M365 SSO: απενεργοποιημένος χρήστης της εφαρμογής δεν μπαίνει', $deny(static fn() => Sso::resolve(['oid' => 'oid-eleni2', 'upn' => 'eleni@fabrikam.gr', 'email' => '', 'name' => 'x'], [$GP], true)) !== '');

// Γιατί δεν δόθηκε πρόσβαση: σαφές μήνυμα ανά αιτία· ομάδες στο audit log
$pv = ['oid' => 'oid-pv', 'upn' => 'p.test@contoso.gr', 'email' => 'p.test@contoso.gr', 'name' => 'Π. Τ.'];
$m1 = $deny(static fn() => Sso::resolve($pv, null, true));
$m2 = $deny(static fn() => Sso::resolve($pv, ['12121212-0000-0000-0000-000000000000'], true));
$savedGroups = Graph::config()['sso_groups'];
Graph::update(['sso_groups' => []]);
$m3 = $deny(static fn() => Sso::resolve($pv, [], true));
Graph::update(['sso_groups' => $savedGroups]);
$dLog = json_decode((string) $md->value("SELECT data FROM events WHERE tenant_id = {T} AND type = 'm365.denied' ORDER BY id DESC LIMIT 1 OFFSET 1"), true);
check('M365 SSO: το μήνυμα εξηγεί την αιτία (ομάδες που δεν διαβάστηκαν, καμία αντιστοίχιση, άλλη ομάδα) και οι ομάδες γράφονται στο audit',
    str_contains($m1, 'GroupMember.Read.All') && str_contains($m2, 'Audit log') && str_contains($m3, 'Δεν έχουν οριστεί') && str_contains($m2, '«Λογαριασμός Microsoft»')
    && ($dLog['groups'] ?? null) === ['12121212-0000-0000-0000-000000000000'], json_encode([$m1, $m2, $m3, $dLog]));
// Υπάρχων χρήστης με άλλο όνομα: σύνδεση μέσω του πεδίου «Λογαριασμός Microsoft» (email)
$adm2 = $md->insert('users', ['username' => 'proistamenos', 'name' => 'Π', 'role' => 'admin', 'active' => 1, 'created_at' => now(), 'email' => 'p.test@contoso.gr']);
$up = Sso::resolve($pv, ['12121212-0000-0000-0000-000000000000', $GA], true);
check('M365 SSO: υπάρχων χρήστης συνδέεται μέσω του πεδίου «Λογαριασμός Microsoft»', (int) $up['id'] === $adm2 && $up['ms_oid'] === 'oid-pv');
// «Μόνο με Microsoft»: ο κωδικός δεν αρκεί για συνδεδεμένους χρήστες
Graph::update(['sso_only' => true]);
$r = Auth::attempt('maria', 'pw-maria-1', 'password');
check('M365 SSO: «Μόνο με Microsoft» μπλοκάρει τον κωδικό για συνδεδεμένους χρήστες', !$r['ok'] && ($r['code'] ?? '') === 'sso_only');
Graph::update(['sso_only' => false]);

// Απενεργοποίηση μαζί με το Entra (κάθε ώρα)
Graph::update(['sso_disable' => true]);
Settings::setMeta('m365_users_at', '');
$graph['GET /users/oid-nikos'] = [200, ['accountEnabled' => false]];
$graph['GET /users/oid-eleni'] = [404, ['error' => ['code' => 'Request_ResourceNotFound', 'message' => 'gone']]];
$graph['GET /users/oid-pv'] = [200, ['accountEnabled' => true]];
$graph['GET /users/oid-maria'] = [503, ['error' => ['code' => 'serviceNotAvailable', 'message' => 'x']]];
$sid = $md->insert('user_sessions', ['user_id' => (int) $u2['id'], 'started_at' => now(), 'last_seen' => now(), 'mode' => 'microsoft', 'sid' => bin2hex(random_bytes(16))]);
$tk = Sso::tick();
$tk2 = Sso::tick();
check('M365 SSO: όσοι κλειδώθηκαν ή διαγράφηκαν στο Entra απενεργοποιούνται και αποσυνδέονται (άγνωστο = καμία αλλαγή)',
    $tk['disabled'] === 2 && (int) $md->value('SELECT active FROM users WHERE tenant_id = {T} AND id = ?', [$u2['id']]) === 0
    && (int) $md->value('SELECT active FROM users WHERE tenant_id = {T} AND id = ?', [$ue['id']]) === 0 && (int) $md->value("SELECT active FROM users WHERE tenant_id = {T} AND username = 'maria'") === 1
    && $md->value('SELECT ended_at FROM user_sessions WHERE tenant_id = {T} AND id = ?', [$sid]) !== null && $tk2['checked'] === 0, json_encode($tk));

// ---------- Email μέσω Outlook ----------
Graph::update(['mail' => true, 'mail_from' => '']);
$pr1 = Outlook::problem();
Graph::update(['mail_from' => 'apothiki@contoso.gr', 'mail_save' => true]);
$sent = null;
$graph['POST /users/apothiki@contoso.gr/sendMail'] = static function ($url, $body) use (&$sent) {
    $sent = json_decode((string) $body, true);
    return [202, ''];
};
Outlook::send(['a@x.gr', 'b@y.gr'], 'Αναφορά', '<p>Γεια</p>', ['anafora.pdf' => '%PDF-1.4 test']);
$msg = $sent['message'] ?? [];
check('M365 Outlook: sendMail με παραλήπτες, HTML και συνημμένο base64', $pr1 !== null && Outlook::problem() === null && Outlook::active()
    && count($msg['toRecipients'] ?? []) === 2 && $msg['subject'] === 'Αναφορά' && ($msg['body']['contentType'] ?? '') === 'HTML'
    && ($msg['attachments'][0]['@odata.type'] ?? '') === '#microsoft.graph.fileAttachment' && base64_decode((string) $msg['attachments'][0]['contentBytes']) === '%PDF-1.4 test'
    && ($msg['attachments'][0]['contentType'] ?? '') === 'application/pdf' && ($sent['saveToSentItems'] ?? null) === true, json_encode($sent));
$big = $deny(static fn() => Outlook::send(['a@x.gr'], 's', 'h', ['big.pdf' => str_repeat('x', Outlook::MAX_ATTACH + 10)]));
check('M365 Outlook: συνημμένα πάνω από 3 MB απορρίπτονται με εξήγηση', $big !== '');
Graph::update(['mail' => false]);

// ---------- Teams ----------
Teams::$sent = [];
$card = Teams::card('Τίτλος', 'Κείμενο', ['Α' => '1'], '/shipments', 'bad');
$c0 = $card['attachments'][0] ?? [];
check('M365 Teams: Adaptive Card (1.4) με γεγονότα', ($card['type'] ?? '') === 'message' && ($c0['contentType'] ?? '') === 'application/vnd.microsoft.card.adaptive'
    && ($c0['content']['type'] ?? '') === 'AdaptiveCard' && ($c0['content']['body'][0]['color'] ?? '') === 'Attention' && ($c0['content']['body'][2]['facts'][0]['title'] ?? '') === 'Α');
Graph::update(['teams' => true, 'teams_events' => ['shipments', 'soft1', 'cod'], 'teams_cutoff_min' => 30]);
Settings::setMeta('m365_teams', '');
$n0 = Teams::tick();
$md->insert('events', ['type' => 'track', 'ref' => '99970001', 'data' => json_encode(['to' => 'failed', 'number' => 'TSTF1', 'carrier' => 'ACS', 'text' => 'Απουσία παραλήπτη']), 'at' => now()]);
$md->insert('events', ['type' => 'track', 'ref' => '99970002', 'data' => json_encode(['to' => 'delivered', 'number' => 'TSTF2']), 'at' => now()]);
$md->insert('outbox', ['kind' => 'execute', 'findoc' => null, 'payload' => '{}', 'status' => 'failed', 'last_error' => 'SoftOne: κλειστή χρήση', 'created_at' => now()]);
$n1 = Teams::tick();
$n2 = Teams::tick();
$titles = array_map(static fn($c) => (string) ($c['attachments'][0]['content']['body'][0]['text'] ?? ''), Teams::$sent);
check('M365 Teams: η πρώτη φορά δεν στέλνει ιστορικό· μετά μόνο τα νέα προβλήματα, μία φορά', $n0 === 0 && $n1 === 2 && $n2 === 0 && count(Teams::$sent) === 2
    && str_contains($titles[0], 'TSTF1') && str_contains($titles[1], 'SoftOne'), json_encode([$n0, $n1, $n2, $titles]));
Graph::update(['teams_events' => ['soft1']]);
$md->insert('events', ['type' => 'track', 'ref' => '99970001', 'data' => json_encode(['to' => 'returning', 'number' => 'TSTF3']), 'at' => now()]);
check('M365 Teams: γεγονότα που δεν επιλέχθηκαν δεν στέλνονται', Teams::tick() === 0);
Teams::$sent = null;
Settings::setMeta('m365_teams_error', '');
Graph::update(['teams_events' => ['shipments', 'soft1', 'shortages', 'cutoff', 'cod', 'report']]);
$hooked = null;
Graph::setWebhook('https://prod-01.westeurope.logic.azure.com/workflows/abc/triggers/manual/paths/invoke?sig=x');
$prevFake = Http::$fake;
Http::$fake = static function ($m, $url, $h, $body) use (&$hooked) {
    $hooked = [$m, $url, $body];
    return [202, ''];
};
$okPost = Teams::notify('soft1', 'Δοκιμή', 'x');
Http::$fake = $prevFake;
check('M365 Teams: αποστολή στο webhook (αποθηκευμένο κρυπτογραφημένο)', $okPost && $hooked[0] === 'POST' && str_contains((string) $hooked[1], 'logic.azure.com')
    && str_contains((string) $hooked[2], 'AdaptiveCard') && !str_contains((string) json_encode(Settings::get('m365')), 'logic.azure.com'));
Graph::update(['teams' => false]);

// ---------- SharePoint ----------
$graph['GET /sites/contoso.sharepoint.com:/sites/Αποθήκη:'] = [200, ['id' => 'contoso.sharepoint.com,site-1,web-1']];
$graph['GET /sites/contoso.sharepoint.com,site-1,web-1/drive'] = [200, ['id' => 'drv1', 'name' => 'Documents', 'webUrl' => 'https://contoso.sharepoint.com/sites/x/Shared']];
Graph::update(['files' => true, 'site' => 'https://contoso.sharepoint.com/sites/Αποθήκη', 'folder' => 'Softify Picking', 'files_what' => ['reports', 'vouchers', 'cod']]);
Settings::setMeta('m365_drive', '');
$d = Files::drive();
$uploads = [];
$graph['PUT /drives/drv1/root:*'] = static function ($url, $body) use (&$uploads) {
    $uploads[rawurldecode((string) parse_url($url, PHP_URL_PATH))] = $body;
    return [201, ['id' => 'item-' . count($uploads), 'name' => 'f']];
};
Files::upload('Αναφορές/2026/test #1.pdf', 'PDFDATA');
$upPath = array_key_first($uploads);
check('M365 SharePoint: site από το URL, βιβλιοθήκη και μεταφόρτωση με σωστή διαδρομή', $d['id'] === 'drv1' && $d['name'] === 'Documents'
    && $upPath === '/v1.0/drives/drv1/root:/Softify Picking/Αναφορές/2026/test #1.pdf:/content' && $uploads[$upPath] === 'PDFDATA', json_encode([$d, array_keys($uploads)]));
$badSite = $deny(static function () {
    Graph::update(['site' => 'https://example.com/sites/x']);
    Settings::setMeta('m365_drive', '');
    Files::drive();
});
Graph::update(['site' => 'https://contoso.sharepoint.com/sites/Αποθήκη']);
Settings::setMeta('m365_drive', '');
check('M365 SharePoint: μη έγκυρο site → εξήγηση', $badSite !== '' && Files::drive()['id'] === 'drv1');

// Αυτόματη εισαγωγή αρχείου απόδοσης
foreach ([99970101, 99970102, 99970103, 99970104] as $fd) {
    $md->insert('orders', ['findoc' => $fd, 'fincode' => 'MS-' . $fd, 'trndate' => now(), 'customer_name' => 'Πελάτης M365', 'status' => 'executed', 'executed_at' => now(), 'seen_at' => now(), 'synced_at' => now()]);
}
$va = $md->insert('vouchers', ['findoc' => 99970101, 'carrier' => 'ELTA', 'number' => 'MSA9001', 'cod' => 21.4, 'status' => 'active', 'source' => 'test', 'created_at' => now()]);
$vb = $md->insert('vouchers', ['findoc' => 99970102, 'carrier' => 'ELTA', 'number' => 'MSA9002', 'cod' => 18, 'status' => 'active', 'source' => 'test', 'created_at' => now()]);
$csv = "Αποστολή;Ποσό\nMSA9001;21,40\nMSA9002;17,00\n";
$imp = Files::importCod('apodosi elta.csv', $csv, 'δοκιμή');
$again = Files::importCod('apodosi elta.csv', $csv, 'δοκιμή');
$junk = Files::importCod('random.csv', "a;b\nx;y\n", 'δοκιμή');
$pdf = Files::importCod('x.pdf', '%PDF', 'δοκιμή');
check('M365 αντικαταβολές: αυτόματη καταχώριση μόνο με σιγουριά, μεταφορέας από τα voucher, χωρίς διπλή καταχώριση',
    $imp['ok'] && !empty($imp['import_id']) && $md->value('SELECT carrier FROM cod_imports WHERE tenant_id = {T} AND id = ?', [$imp['import_id']]) === 'ELTA'
    && $again['ok'] && empty($again['import_id']) && !$junk['ok'] && !$pdf['ok'], json_encode([$imp, $again, $junk['text'], $pdf['text']]));

// Φάκελος SharePoint «Εισερχόμενα»
$moved = [];
$graph['GET /drives/drv1/root:/Softify Picking/Αντικαταβολές/Εισερχόμενα'] = [200, ['id' => 'fold-in']];
$graph['GET /drives/drv1/root:/Softify Picking/Αντικαταβολές/Καταχωρήθηκαν'] = [200, ['id' => 'fold-done']];
$graph['GET /drives/drv1/root:/Softify Picking/Αντικαταβολές/Προς έλεγχο'] = [404, ['error' => ['code' => 'itemNotFound', 'message' => 'x']]];
$graph['GET /drives/drv1/root:/Softify Picking/Αντικαταβολές'] = [200, ['id' => 'fold-cod']];
$graph['POST /drives/drv1/items/fold-cod/children'] = static fn($url, $body) => [201, ['id' => 'fold-check', 'name' => json_decode((string) $body, true)['name']]];
$graph['GET /drives/drv1/root:/Softify Picking/Αντικαταβολές/Εισερχόμενα:/children'] = [200, ['value' => [
    ['id' => 'f1', 'name' => 'apodosi2.csv', 'size' => 40, 'file' => ['mimeType' => 'text/csv'], '@microsoft.graph.downloadUrl' => 'https://contoso.sharepoint.com/dl/f1'],
    ['id' => 'f2', 'name' => 'sxolia.csv', 'size' => 10, 'file' => ['mimeType' => 'text/csv'], '@microsoft.graph.downloadUrl' => 'https://contoso.sharepoint.com/dl/f2'],
    ['id' => 'sub', 'name' => 'Παλιά', 'folder' => ['childCount' => 2]],
]]];
$graph['PATCH /drives/drv1/items/*'] = static function ($url, $body) use (&$moved) {
    $moved[basename((string) parse_url($url, PHP_URL_PATH))] = json_decode((string) $body, true)['parentReference']['id'] ?? '';
    return [200, ['id' => 'x']];
};
$vc = $md->insert('vouchers', ['findoc' => 99970103, 'carrier' => 'ACS', 'number' => 'MSA9003', 'cod' => 12, 'status' => 'active', 'source' => 'test', 'created_at' => now()]);
$prevFake = Http::$fake;
Http::$fake = static function ($m, $url, $h, $body) use ($prevFake) {
    if (str_contains($url, '/dl/f1')) {
        return [200, "Voucher,Amount\nMSA9003,12.00\n", 'text/csv'];
    }
    if (str_contains($url, '/dl/f2')) {
        return [200, "hello\n", 'text/csv'];
    }
    return $prevFake($m, $url, $h, $body);
};
Graph::update(['cod_folder' => true]);
$nf = Files::scanFolder();
Http::$fake = $prevFake;
$hist = Files::history();
check('M365 αντικαταβολές: από φάκελο SharePoint → καταχώριση και μετακίνηση σε «Καταχωρήθηκαν» / «Προς έλεγχο»', $nf === 2 && ($moved['f1'] ?? '') === 'fold-done'
    && ($moved['f2'] ?? '') === 'fold-check' && (int) $md->value('SELECT COUNT(*) FROM cod_lines WHERE tenant_id = {T} AND voucher_id = ?', [$vc]) === 1
    && $hist[0]['ok'] === false && $hist[1]['ok'] === true, json_encode([$nf, $moved, array_slice($hist, 0, 2)]));

// Γραμματοκιβώτιο αντικαταβολών
Graph::update(['cod_mailbox' => 'logistirio@contoso.gr', 'cod_mail_folder' => 'Αντικαταβολές']);
$graph['GET /users/logistirio@contoso.gr/mailFolders'] = [200, ['value' => []]];
$graph['GET /users/logistirio@contoso.gr/mailFolders/inbox/childFolders'] = [200, ['value' => [['id' => 'mf1', 'displayName' => 'Αντικαταβολές']]]];
$graph['GET /users/logistirio@contoso.gr/mailFolders/mf1/messages'] = [200, ['value' => [['id' => 'm1', 'subject' => 'Απόδοση ACS']]]];
$vd = $md->insert('vouchers', ['findoc' => 99970104, 'carrier' => 'ACS', 'number' => 'MSA9004', 'cod' => 9.5, 'status' => 'active', 'source' => 'test', 'created_at' => now()]);
$graph['GET /users/logistirio@contoso.gr/messages/m1/attachments'] = [200, ['value' => [
    ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => 'apodosi.csv', 'contentBytes' => base64_encode("Voucher;Ποσό\nMSA9004;9,50\n")],
    ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => 'logo.png', 'contentBytes' => base64_encode('PNG')],
]]];
$read = null;
$graph['PATCH /users/logistirio@contoso.gr/messages/m1'] = static function ($url, $body) use (&$read) {
    $read = json_decode((string) $body, true);
    return [200, ['id' => 'm1']];
};
$uploads = [];
$nm = Files::scanMailbox();
check('M365 αντικαταβολές: από email → καταχώριση συνημμένου, αντίγραφο στο SharePoint, μήνυμα αναγνωσμένο', $nm === 1 && ($read['isRead'] ?? null) === true
    && (int) $md->value('SELECT COUNT(*) FROM cod_lines WHERE tenant_id = {T} AND voucher_id = ?', [$vd]) === 1
    && count(array_filter(array_keys($uploads), static fn($p) => str_contains($p, 'Καταχωρήθηκαν') && str_ends_with($p, 'apodosi.csv:/content'))) === 1, json_encode([$nm, $read, array_keys($uploads)]));

// Ημερήσια αρχεία
Settings::setMeta('m365_files_day', '');
$uploads = [];
$late = strtotime(date('Y-m-d') . ' 23:58:00');
$early = strtotime(date('Y-m-d') . ' 00:01:00');
$ne = Files::daily($early);
$nd = Files::daily($late);
$nd2 = Files::daily($late);
$csvUp = (string) (array_values(array_filter($uploads, static fn($k) => str_ends_with($k, '.csv:/content'), ARRAY_FILTER_USE_KEY))[0] ?? '');
check('M365 SharePoint: αναφορά PDF και αποστολές CSV μία φορά την ημέρα, μετά την ώρα της αναφοράς', $ne === 0 && $nd === 2 && $nd2 === 0
    && count(array_filter(array_keys($uploads), static fn($k) => str_contains($k, '/Αναφορές/' . date('Y') . '/anafora-' . date('Y-m-d') . '.pdf'))) === 1
    && str_contains($csvUp, 'MSA9001') && str_starts_with($csvUp, "\xEF\xBB\xBF"), json_encode(array_keys($uploads)));
Graph::update(['files' => false, 'cod_folder' => false, 'cod_mailbox' => '']);

// ---------- Ημερολόγιο ----------
Settings::set('app.cutoffs', ['ACS' => ['time' => '16:30', 'days' => [1, 2, 3, 4, 5]]]);
Graph::update(['calendar' => true, 'cal_mailbox' => 'apothiki@contoso.gr', 'cal_what' => ['cutoffs', 'counts']]);
Settings::setMeta('m365_cal', '');
$ev = [];
$graph['POST /users/apothiki@contoso.gr/events'] = static function ($url, $body) use (&$ev) {
    $ev[] = ['POST', json_decode((string) $body, true)];
    return [201, ['id' => 'ev' . count($ev)]];
};
$graph['PATCH /users/apothiki@contoso.gr/events/*'] = static function ($url, $body) use (&$ev) {
    $ev[] = ['PATCH', json_decode((string) $body, true), basename((string) parse_url($url, PHP_URL_PATH))];
    return [200, ['id' => 'x']];
};
$graph['DELETE /users/apothiki@contoso.gr/events/*'] = static function ($url) use (&$ev) {
    $ev[] = ['DELETE', null, basename((string) parse_url($url, PHP_URL_PATH))];
    return [204, ''];
};
$s1 = Calendar::syncCutoffs();
$s2 = Calendar::syncCutoffs();
$first = $ev[0][1] ?? [];
Settings::set('app.cutoffs', ['ACS' => ['time' => '17:00', 'days' => [1, 2, 3, 4, 5]], 'ELTA' => ['time' => '12:00', 'days' => [6]]]);
$s3 = Calendar::syncCutoffs();
Graph::update(['calendar' => false]);
$s4 = Calendar::syncCutoffs();
check('M365 ημερολόγιο: αναχωρήσεις ως εβδομαδιαία γεγονότα, ενημέρωση στις αλλαγές, διαγραφή όταν απενεργοποιηθεί',
    $s1['created'] === 1 && array_sum($s2) === 0 && $s3 === ['created' => 1, 'updated' => 1, 'deleted' => 0] && $s4['deleted'] === 2
    && ($first['recurrence']['pattern']['type'] ?? '') === 'weekly' && ($first['recurrence']['pattern']['daysOfWeek'] ?? []) === ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']
    && str_ends_with((string) ($first['start']['dateTime'] ?? ''), 'T16:30:00') && ($first['start']['timeZone'] ?? '') === 'Europe/Athens', json_encode([$s1, $s2, $s3, $s4]));
Settings::set('app.cutoffs', []);

// ---------- Συγχρονισμός: κάθε κομμάτι ανεξάρτητο ----------
Graph::update(['sso' => true, 'sso_disable' => true, 'teams' => true, 'calendar' => true, 'cal_what' => ['cutoffs']]);
Teams::$sent = [];
Settings::setMeta('m365_users_at', '');
$graph['GET /users/oid-maria'] = [500, 'not json'];
$graph['POST /users/apothiki@contoso.gr/events'] = [403, ['error' => ['code' => 'ErrorAccessDenied', 'message' => 'Access is denied']]];
Settings::set('app.cutoffs', ['ACS' => ['time' => '16:30', 'days' => [1, 2, 3, 4, 5]]]);
$sy = Sync::tick();
$st = Sync::status();
check('M365 συγχρονισμός: σφάλμα σε ένα κομμάτι δεν σταματά τα άλλα, η κατάσταση φαίνεται στις Ρυθμίσεις', str_starts_with((string) ($sy['calendar'] ?? ''), 'σφάλμα')
    && isset($sy['users']) && ($st['calendar']['ok'] ?? null) === false && ($st['users']['ok'] ?? null) === true, json_encode($sy));
Settings::set('app.cutoffs', []);
Teams::$sent = null;

// ---------- Ρυθμίσεις: έλεγχοι στη φόρμα ----------
$w = \App\Controllers\M365Controller::saveFrom(['m365_tenant' => 'not-a-guid', 'm365_client' => $CLI, 'm365_webhook' => 'https://evil.example.com/hook', 'm365_public_url' => 'http://x.gr/path',
    'm365_group_id' => [$GA, 'bad'], 'm365_group_role' => ['admin', 'admin'], 'm365_mail' => '1', 'm365_mail_from' => 'όχι-email']);
$cfg = Graph::config();
check('M365 ρυθμίσεις: μη έγκυρα στοιχεία απορρίπτονται με εξήγηση, τα σωστά κρατιούνται', is_string($w) && str_contains($w, 'Directory') && str_contains($w, 'Teams')
    && str_contains($w, 'https') && $cfg['tenant'] === '' && $cfg['client_id'] === $CLI && $cfg['sso_groups'] === [$GA => 'admin'] && $cfg['mail_from'] === ''
    && Graph::webhook() !== null && str_contains((string) Graph::webhook(), 'logic.azure.com'));
\App\Controllers\M365Controller::saveFrom(['m365_tenant' => $TEN, 'm365_client' => $CLI, 'm365_secret_clear' => '1', 'm365_webhook_clear' => '1']);
check('M365 ρυθμίσεις: διαγραφή secret και webhook', !Graph::ready() && Graph::webhook() === null && !Graph::config()['has_secret']);

// καθαρισμός
Settings::set('m365', []);
foreach (['m365_token', 'm365_drive', 'm365_teams', 'm365_cal', 'm365_status', 'm365_files_log', 'm365_files_day', 'm365_users_at', 'm365_cod_at'] as $k) {
    Settings::setMeta($k, '');
}
Http::$fake = null;
$_SESSION = [];
unset($GLOBALS['m365_idt']);
