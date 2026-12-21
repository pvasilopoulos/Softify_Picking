<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Σύνδεση με κωδικό ή PIN, ρόλοι (επεξεργάσιμοι, στη βάση), εξαιρέσεις δικαιωμάτων ανά χρήστη,
 * κλείδωμα μετά από αποτυχίες και έλεγχος άδειας (ταυτόχρονοι χρήστες / τερματικά) στη σύνδεση.
 */
final class Auth
{
    /** @deprecated χρησιμοποιήστε roles() — μένει για συμβατότητα */
    public const ROLES = Perms::DEFAULT_ROLES;
    public const MAX_FAILS = 5;
    public const LOCK_MIN = 10;

    private static ?array $user = null;
    private static bool $checked = false;
    private static ?array $roles = null;
    /** Λόγος που έληξε η συνεδρία σε αυτό το αίτημα (για μήνυμα στη σελίδα σύνδεσης) */
    public static ?string $endedReason = null;

    public static function user(): ?array
    {
        if (self::$user === null && !empty($_SESSION['uid'])) {
            $u = App::db()->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ? AND active = 1', [(int) $_SESSION['uid']]);
            if ($u && !self::$checked && PHP_SAPI !== 'cli') {
                self::$checked = true;
                $why = Sessions::validate();
                if ($why !== null) {
                    self::$endedReason = $why;
                    $u = null;
                }
            }
            if (!$u) {
                $reason = self::$endedReason;
                self::clear();
                self::$endedReason = $reason;
                return null;
            }
            self::$user = $u;
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return isset(self::user()['id']) ? (int) self::user()['id'] : null;
    }

    /** Χωρίς έλεγχο συνεδρίας (για audit μέσα σε άλλους ελέγχους). */
    public static function idQuiet(): ?int
    {
        return self::$user['id'] ?? (!empty($_SESSION['uid']) ? (int) $_SESSION['uid'] : null);
    }

    /**
     * Απόπειρα σύνδεσης.
     * $opt: takeover = κλείσε την άλλη συνεδρία του ίδιου χρήστη · kick = κλείσε την πιο αδρανή συνεδρία (όριο άδειας)
     *       replace = αντικατέστησε το πιο παλιό αδρανές τερματικό (όριο τερματικών). kick/replace μόνο με sessions.manage.
     * @return array{ok:bool, error?:string, code?:string, options?:array<string,string>}
     */
    public static function attempt(string $username, string $secret, string $mode, array $opt = []): array
    {
        $db = App::db();
        $u = $db->one('SELECT * FROM users WHERE tenant_id = {T} AND username = ?', [trim($username)]);
        if ($u && $u['locked_until'] && strtotime((string) $u['locked_until']) > time()) {
            Audit::log('login.locked', (string) $u['id'], ['username' => $username], 'Απόπειρα σε κλειδωμένο λογαριασμό', 'security', 'security', (int) $u['id']);
            return ['ok' => false, 'code' => 'locked', 'error' => 'Ο λογαριασμός κλειδώθηκε προσωρινά λόγω αποτυχημένων προσπαθειών. Δοκιμάστε ξανά μετά τις ' . date('H:i', strtotime((string) $u['locked_until'])) . '.'];
        }
        $hash = $u ? ($mode === 'pin' ? $u['pin_hash'] : $u['password_hash']) : null;
        if (!$u || !$u['active'] || !$hash || !password_verify($secret, $hash)) {
            if ($u) {
                $fails = (int) $u['failed_logins'] + 1;
                $lock = $fails >= self::MAX_FAILS ? date('Y-m-d H:i:s', time() + self::LOCK_MIN * 60) : null;
                $db->update('users', ['failed_logins' => $lock ? 0 : $fails, 'locked_until' => $lock], 'id = ?', [$u['id']]);
                if ($lock) {
                    Audit::log('login.lockout', (string) $u['id'], ['minutes' => self::LOCK_MIN], 'Κλείδωμα λογαριασμού μετά από ' . self::MAX_FAILS . ' αποτυχίες', 'security', 'security', (int) $u['id']);
                }
            }
            Audit::log('login.failed', $u ? (string) $u['id'] : null, ['username' => mb_substr($username, 0, 60), 'mode' => $mode, 'reason' => !$u ? 'unknown_user' : (!$u['active'] ? 'inactive' : 'bad_secret')], 'Αποτυχία σύνδεσης: ' . mb_substr($username, 0, 60), 'security', 'security', $u ? (int) $u['id'] : null);
            usleep(random_int(200000, 400000));   // επιβράδυνση brute force
            return ['ok' => false, 'code' => 'bad', 'error' => $mode === 'pin' ? 'Λάθος χρήστης ή PIN.' : 'Λάθος όνομα χρήστη ή κωδικός.'];
        }
        if ($mode === 'password' && !empty($u['ms_oid'])) {
            $m = \App\Services\M365\Graph::config();
            if ($m['sso'] && $m['sso_only']) {
                Audit::log('login.denied', (string) $u['id'], ['reason' => 'sso_only'], 'Σύνδεση με κωδικό ενώ απαιτείται λογαριασμός Microsoft', 'security', 'security', (int) $u['id']);
                return ['ok' => false, 'code' => 'sso_only', 'error' => 'Συνδεθείτε με το κουμπί «Σύνδεση με Microsoft» (ή με PIN στο τερματικό).'];
            }
        }
        return self::open($u, $mode, $opt);
    }

    /**
     * Άνοιγμα συνεδρίας για χρήστη που ταυτοποιήθηκε (κωδικός/PIN ή αλλαγή εταιρείας):
     * έλεγχοι τερματικού, μίας συνεδρίας ανά χρήστη και ορίων άδειας του τρέχοντος tenant.
     * @return array{ok:bool, error?:string, code?:string, options?:array<string,string>}
     */
    public static function open(array $u, string $mode, array $opt = []): array
    {
        $db = App::db();
        $uid = (int) $u['id'];
        $isManager = self::permsAllow(self::permsFor($u), 'sessions.manage');

        // --- Τερματικό ---
        $lic = License::info();
        $term = Sessions::terminal();
        if ($term && $term['status'] === 'blocked') {
            Audit::log('login.denied', (string) $uid, ['reason' => 'terminal_blocked', 'terminal' => $term['id']], 'Σύνδεση από αποκλεισμένο τερματικό', 'security', 'security', $uid);
            return ['ok' => false, 'code' => 'terminal_blocked', 'error' => 'Αυτό το τερματικό έχει αποκλειστεί από τον διαχειριστή.'];
        }
        Sessions::expire();
        if (!$term) {
            $usedT = Sessions::usage()['terminals'];
            if ($usedT >= $lic['terminals']) {
                if (!empty($opt['replace']) && $isManager && self::replaceTerminal($uid)) {
                    // ελευθερώθηκε θέση
                } else {
                    Audit::log('login.denied', (string) $uid, ['reason' => 'terminals', 'limit' => $lic['terminals']], 'Όριο τερματικών άδειας (' . $lic['terminals'] . ')', 'security', 'security', $uid);
                    return ['ok' => false, 'code' => 'terminals', 'error' => 'Η άδεια επιτρέπει ' . $lic['terminals'] . ' τερματικά και έχουν καταχωρηθεί όλα. Ζητήστε από τον διαχειριστή να αφαιρέσει ένα τερματικό που δεν χρησιμοποιείται.',
                        'options' => $isManager ? ['replace' => 'Αντικατάσταση του πιο παλιού αδρανούς τερματικού'] : []];
                }
            }
        }

        // --- Χρήστης: μία συνεδρία ανά χρήστη ---
        $mine = $db->all('SELECT * FROM user_sessions WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL', [$uid]);
        // Ίδιο τερματικό = ίδια συσκευή (cookie) ή, αν χάθηκε το cookie, ίδιος browser από την ίδια IP:
        // τότε η παλιά συνεδρία απλώς αντικαθίσταται, χωρίς μήνυμα «συνδεδεμένος αλλού».
        $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $sameBrowser = static fn($s) => $ua !== '' && (string) $s['user_agent'] === $ua && (string) $s['ip'] === (string) Audit::ip();
        $elsewhere = array_filter($mine, static fn($s) => (!$term || (int) $s['terminal_id'] !== (int) $term['id']) && !$sameBrowser($s));
        if ($elsewhere && Sessions::singleSession() && empty($opt['takeover'])) {
            $s = reset($elsewhere);
            $where = $s['terminal_id'] ? (string) $db->value('SELECT name FROM terminals WHERE tenant_id = {T} AND id = ?', [$s['terminal_id']]) : (string) $s['ip'];
            Audit::log('login.denied', (string) $uid, ['reason' => 'user_active', 'session' => $s['id']], 'Ο χρήστης είναι ήδη συνδεδεμένος αλλού', 'security', 'security', $uid);
            return ['ok' => false, 'code' => 'user_active', 'error' => 'Ο χρήστης είναι ήδη συνδεδεμένος σε άλλο τερματικό (' . $where . ', τελευταία δραστηριότητα ' . date('H:i', strtotime((string) $s['last_seen'])) . ').',
                'options' => ['takeover' => 'Σύνδεση εδώ και αποσύνδεση από το άλλο τερματικό']];
        }

        // --- Άδεια: ταυτόχρονοι χρήστες ---
        $usedU = Sessions::usage($uid)['users'];
        if ($usedU >= $lic['users']) {
            if (!empty($opt['kick']) && $isManager && self::kickIdlest($uid)) {
                // ελευθερώθηκε θέση
            } else {
                Audit::log('login.denied', (string) $uid, ['reason' => 'users', 'limit' => $lic['users']], 'Όριο ταυτόχρονων χρηστών άδειας (' . $lic['users'] . ')', 'security', 'security', $uid);
                return ['ok' => false, 'code' => 'users', 'error' => 'Η άδεια επιτρέπει ' . $lic['users'] . ' ταυτόχρονους χρήστες και είναι όλοι συνδεδεμένοι. Δοκιμάστε όταν αποσυνδεθεί κάποιος.',
                    'options' => $isManager ? ['kick' => 'Αποσύνδεση του πιο αδρανούς χρήστη και είσοδος'] : []];
            }
        }

        // --- Επιτυχία ---
        foreach ($mine as $s) {
            Sessions::end((int) $s['id'], in_array($s, $elsewhere, true) ? 'takeover' : 'replaced', $uid);
        }
        $term = Sessions::registerTerminal($uid);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['uid'] = $uid;
        $sid = Sessions::start($uid, $mode, isset($term['id']) ? (int) $term['id'] : null);
        self::$user = null;
        self::$checked = true;
        $db->update('users', ['last_login_at' => now(), 'failed_logins' => 0, 'locked_until' => null], 'id = ?', [$uid]);
        Audit::log('login', (string) $uid, ['mode' => $mode, 'session' => $sid, 'terminal' => $term['id'] ?? null, 'takeover' => (bool) $elsewhere], 'Σύνδεση (' . ($mode === 'pin' ? 'PIN' : ($mode === 'switch' ? 'αλλαγή εταιρείας' : ($mode === 'microsoft' ? 'Microsoft' : 'κωδικός'))) . ')', 'security', 'security', $uid);
        return ['ok' => true];
    }

    public static function logout(string $reason = 'logout'): void
    {
        if (!empty($_SESSION['sess'])) {
            Sessions::end((int) $_SESSION['sess'], $reason, self::idQuiet());
            if ($reason === 'logout') {
                Audit::log('logout', (string) self::idQuiet(), [], 'Αποσύνδεση', 'security', 'security');
            }
        }
        self::clear();
    }

    private static function clear(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        self::$user = null;
        self::$checked = false;
        self::$endedReason = null;
    }

    /** Ρόλοι από τη βάση (δημιουργούνται οι προεπιλεγμένοι αν λείπουν). @return array<string, array{0:string,1:list<string>,2:bool}> */
    public static function roles(): array
    {
        if (self::$roles !== null) {
            return self::$roles;
        }
        $db = App::db();
        $rows = $db->all('SELECT * FROM roles WHERE tenant_id = {T} ORDER BY system DESC, label');
        if (!$rows) {
            foreach (Perms::DEFAULT_ROLES as $code => [$label, $perms]) {
                $db->insert('roles', ['code' => $code, 'label' => $label, 'perms' => json_encode($perms), 'system' => $code === 'admin' ? 1 : 0, 'created_at' => now()]);
            }
            $rows = $db->all('SELECT * FROM roles WHERE tenant_id = {T} ORDER BY system DESC, label');
        }
        self::$roles = [];
        foreach ($rows as $r) {
            self::$roles[$r['code']] = [$r['label'], (array) json_decode((string) $r['perms'], true), (bool) $r['system']];
        }
        return self::$roles;
    }

    /** Νέο tenant: καθαρισμός cache χρήστη/ρόλων. */
    public static function reset(): void
    {
        self::$user = null;
        self::$checked = false;
        self::$roles = null;
    }

    public static function resetRoles(): void
    {
        self::$roles = null;
    }

    /** Τελικά δικαιώματα χρήστη: ρόλος + εξαιρέσεις (perms JSON: {"δικαίωμα": true|false}). */
    public static function permsFor(array $u): array
    {
        $role = self::roles()[$u['role']][1] ?? [];
        if (in_array('*', $role, true)) {
            return ['*'];   // ο Διαχειριστής έχει πάντα τα πάντα
        }
        $set = array_fill_keys($role, true);
        foreach ((array) json_decode((string) ($u['perms'] ?? ''), true) as $p => $allow) {
            if ($allow) {
                $set[$p] = true;
            } else {
                unset($set[$p]);
            }
        }
        return array_keys($set);
    }

    private static function permsAllow(array $perms, string $perm): bool
    {
        return in_array('*', $perms, true) || in_array($perm, $perms, true);
    }

    public static function can(string $perm): bool
    {
        $u = self::user();
        return $u !== null && self::permsAllow(self::permsFor($u), $perm) && Modules::permAllowed($perm);
    }

    /** Προτίμηση του τρέχοντος χρήστη (αποθηκεύεται στον λογαριασμό του). */
    public static function pref(string $key, mixed $default = null): mixed
    {
        $u = self::user();
        $p = $u ? json_decode((string) ($u['prefs'] ?? ''), true) : null;
        return is_array($p) && array_key_exists($key, $p) ? $p[$key] : $default;
    }

    public static function setPref(string $key, mixed $value): void
    {
        $u = self::user();
        if (!$u) {
            return;
        }
        $p = json_decode((string) ($u['prefs'] ?? ''), true);
        $p = is_array($p) ? $p : [];
        if ($value === null) {
            unset($p[$key]);
        } else {
            $p[$key] = $value;
        }
        $json = $p ? json_encode($p, JSON_UNESCAPED_UNICODE) : null;
        App::db()->update('users', ['prefs' => $json], 'id = ?', [(int) $u['id']]);
        self::$user['prefs'] = $json;
    }

    public static function roleLabel(string $role): string
    {
        return self::roles()[$role][0] ?? $role;
    }

    /** Γνωστοί αρχικοί κωδικοί/PIN — όποιος τους έχει πρέπει να τους αλλάξει. */
    public static function hasDefaultSecret(array $u): bool
    {
        foreach (Installer::DEMO_USERS as [, , , $pw, $pin]) {
            if (($u['password_hash'] && password_verify($pw, (string) $u['password_hash'])) || ($u['pin_hash'] && password_verify($pin, (string) $u['pin_hash']))) {
                return true;
            }
        }
        return false;
    }

    /** Πολιτική κωδικού: τουλάχιστον 8 χαρακτήρες, γράμμα και αριθμός, όχι ίδιος με το όνομα χρήστη. */
    public static function passwordProblem(string $pw, string $username = ''): ?string
    {
        if (mb_strlen($pw) < 8) {
            return 'Ο κωδικός πρέπει να έχει τουλάχιστον 8 χαρακτήρες.';
        }
        if (!preg_match('/\pL/u', $pw) || !preg_match('/\d/', $pw)) {
            return 'Ο κωδικός πρέπει να περιέχει γράμματα και αριθμούς.';
        }
        if ($username !== '' && mb_stripos($pw, $username) !== false) {
            return 'Ο κωδικός δεν πρέπει να περιέχει το όνομα χρήστη.';
        }
        foreach (Installer::DEMO_USERS as [, , , $def]) {
            if ($pw === $def) {
                return 'Αυτός είναι αρχικός κωδικός· διαλέξτε άλλον.';
            }
        }
        return null;
    }

    public static function pinProblem(string $pin): ?string
    {
        if (!preg_match('/^\d{4,8}$/', $pin)) {
            return 'Το PIN πρέπει να είναι 4–8 ψηφία.';
        }
        if (preg_match('/^(\d)\1+$/', $pin) || str_contains('0123456789', $pin) || str_contains('9876543210', $pin)) {
            return 'Το PIN είναι πολύ εύκολο (επαναλαμβανόμενα ή διαδοχικά ψηφία).';
        }
        return null;
    }

    private static function kickIdlest(int $except): bool
    {
        $s = App::db()->one('SELECT * FROM user_sessions WHERE tenant_id = {T} AND ended_at IS NULL AND user_id <> ? ORDER BY last_seen LIMIT 1', [$except]);
        if (!$s) {
            return false;
        }
        Sessions::end((int) $s['id'], 'license', $except);
        Audit::log('session.kick', (string) $s['id'], ['user' => $s['user_id'], 'reason' => 'license'], 'Αποσύνδεση αδρανούς χρήστη για ελευθέρωση θέσης άδειας', 'security', 'security', $except);
        return true;
    }

    private static function replaceTerminal(int $by): bool
    {
        $db = App::db();
        $t = $db->one("SELECT * FROM terminals t WHERE t.tenant_id = {T} AND status = 'active' AND NOT EXISTS (SELECT 1 FROM user_sessions s WHERE s.tenant_id = {T} AND s.terminal_id = t.id AND s.ended_at IS NULL) ORDER BY last_seen LIMIT 1");
        if (!$t) {
            return false;
        }
        $db->run('DELETE FROM terminals WHERE tenant_id = {T} AND id = ?', [$t['id']]);
        Audit::log('terminal.remove', (string) $t['id'], ['name' => $t['name'], 'reason' => 'replace'], 'Αντικατάσταση τερματικού «' . $t['name'] . '»', 'security', 'security', $by);
        return true;
    }
}
