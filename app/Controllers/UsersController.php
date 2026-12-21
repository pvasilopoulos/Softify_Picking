<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\License;
use App\Core\Perms;
use App\Core\Sessions;

final class UsersController
{
    public function index(): string
    {
        Sessions::expire();
        $users = App::db()->all(
            "SELECT u.*, (SELECT COUNT(*) FROM events e WHERE e.tenant_id = {T} AND e.user_id = u.id AND e.type = 'execute' AND e.at >= ?) AS today,
                    (SELECT COUNT(*) FROM user_sessions s WHERE s.tenant_id = {T} AND s.user_id = u.id AND s.ended_at IS NULL) AS online,
                    (SELECT t.name FROM user_sessions s JOIN terminals t ON t.tenant_id = {T} AND t.id = s.terminal_id WHERE s.tenant_id = {T} AND s.user_id = u.id AND s.ended_at IS NULL ORDER BY s.last_seen DESC LIMIT 1) AS online_at
               FROM users u WHERE u.tenant_id = {T} ORDER BY u.active DESC, u.name",
            [date('Y-m-d 00:00:00')],
        );
        // Εκτελέσεις ανά χρήστη και ημέρα, τελευταίες 14 ημέρες
        $days = [];
        for ($i = 13; $i >= 0; $i--) {
            $days[] = date('Y-m-d', strtotime("-$i days"));
        }
        $act = [];
        foreach (App::db()->all(
            "SELECT user_id, SUBSTR(at, 1, 10) AS d, COUNT(*) AS n FROM events
              WHERE tenant_id = {T} AND type = 'execute' AND user_id IS NOT NULL AND at >= ?
              GROUP BY user_id, SUBSTR(at, 1, 10)",
            [$days[0] . ' 00:00:00'],
        ) as $r) {
            $act[(int) $r['user_id']][(string) $r['d']] = (int) $r['n'];
        }
        return view('users/index', ['title' => 'Χρήστες', 'nav' => 'users', 'users' => $users, 'license' => License::info(),
            'act' => $act, 'days' => $days, 'roles' => Auth::roles()]);
    }

    public function form(?string $id = null): string
    {
        $u = $id !== null ? (App::db()->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [(int) $id]) ?? abort(404)) : null;
        $sessions = $u ? App::db()->all('SELECT s.*, t.name AS terminal_name FROM user_sessions s LEFT JOIN terminals t ON t.tenant_id = {T} AND t.id = s.terminal_id WHERE s.tenant_id = {T} AND s.user_id = ? ORDER BY s.id DESC LIMIT 8', [$u['id']]) : [];
        $stats = ['today' => 0, 'd7' => 0, 'd30' => 0, 'picks30' => 0, 'online' => 0, 'last_at' => null];
        $recent = [];
        if ($u) {
            $db = App::db();
            $r = $db->one(
                "SELECT SUM(CASE WHEN type = 'execute' AND at >= ? THEN 1 ELSE 0 END) AS today,
                        SUM(CASE WHEN type = 'execute' AND at >= ? THEN 1 ELSE 0 END) AS d7,
                        SUM(CASE WHEN type = 'execute' THEN 1 ELSE 0 END) AS d30,
                        SUM(CASE WHEN type = 'pick_finish' THEN 1 ELSE 0 END) AS picks30,
                        MAX(at) AS last_at
                   FROM events WHERE tenant_id = {T} AND user_id = ? AND at >= ?",
                [date('Y-m-d 00:00:00'), date('Y-m-d 00:00:00', strtotime('-6 days')), $u['id'], date('Y-m-d 00:00:00', strtotime('-29 days'))],
            ) ?? [];
            foreach (['today', 'd7', 'd30', 'picks30'] as $k) {
                $stats[$k] = (int) ($r[$k] ?? 0);
            }
            $stats['last_at'] = $r['last_at'] ?? null;
            $stats['online'] = count(array_filter($sessions, static fn($s) => $s['ended_at'] === null));
            if (can('audit.view')) {
                $recent = $db->all("SELECT at, type, ref, summary, level FROM events WHERE tenant_id = {T} AND user_id = ? AND type NOT IN ('page', 'sync') ORDER BY id DESC LIMIT 8", [$u['id']]);
            }
        }
        return view('users/form', ['title' => $u ? $u['name'] : 'Νέος χρήστης', 'nav' => 'users', 'u' => $u, 'sessions' => $sessions, 'stats' => $stats, 'recent' => $recent,
            'overrides' => $u ? (array) json_decode((string) ($u['perms'] ?? ''), true) : []]);
    }

    public function save(): never
    {
        $db = App::db();
        $id = (int) input('id', 0);
        $old = $id ? $db->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$id]) : null;
        if ($id && !$old) {
            abort(404);
        }
        $username = trim((string) input('username', ''));
        $name = trim((string) input('name', ''));
        $role = (string) input('role', 'picker');
        $pw = (string) input('password', '');
        $pin = trim((string) input('pin', ''));
        $active = input('active') ? 1 : 0;
        $back = $id ? "/users/$id" : '/users/new';
        $roles = Auth::roles();
        $err = [];
        if (!preg_match('/^[a-z0-9._-]{3,40}$/i', $username)) {
            $err[] = 'Όνομα χρήστη: 3–40 λατινικοί χαρακτήρες, αριθμοί ή . _ -';
        }
        if ($name === '') {
            $err[] = 'Γράψτε ονοματεπώνυμο.';
        }
        if (!isset($roles[$role])) {
            $err[] = 'Άγνωστος ρόλος.';
        }
        // Μόνο ο Διαχειριστής δίνει ή αφαιρεί τον ρόλο Διαχειριστή
        $iAmAdmin = in_array('*', Auth::permsFor(Auth::user()), true);
        if (!$iAmAdmin && ($role === 'admin' || ($old['role'] ?? '') === 'admin') && $role !== ($old['role'] ?? '')) {
            $err[] = 'Μόνο Διαχειριστής μπορεί να δώσει ή να αφαιρέσει τον ρόλο Διαχειριστή.';
        }
        if (!$iAmAdmin && ($old['role'] ?? '') === 'admin') {
            $err[] = 'Μόνο Διαχειριστής μπορεί να αλλάξει λογαριασμό Διαχειριστή.';
        }
        if ($db->value('SELECT 1 FROM users WHERE tenant_id = {T} AND username = ? AND id <> ?', [$username, $id])) {
            $err[] = 'Το όνομα χρήστη υπάρχει ήδη.';
        }
        $email = mb_strtolower(trim((string) input('email', '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err[] = 'Ο λογαριασμός Microsoft πρέπει να είναι διεύθυνση email (UPN).';
        } elseif ($email !== '' && $db->value('SELECT 1 FROM users WHERE tenant_id = {T} AND (LOWER(email) = ? OR LOWER(ms_upn) = ?) AND id <> ?', [$email, $email, $id])) {
            $err[] = 'Ο λογαριασμός Microsoft ' . $email . ' ανήκει ήδη σε άλλον χρήστη.';
        }
        if ($pw !== '' && ($p = Auth::passwordProblem($pw, $username))) {
            $err[] = $p;
        }
        if ($pin !== '' && ($p = Auth::pinProblem($pin))) {
            $err[] = $p;
        }
        if (!$id && $pw === '' && $pin === '') {
            $err[] = 'Ορίστε κωδικό ή PIN.';
        }
        if ($id === Auth::id() && (!$active || ($old['role'] === 'admin' && $role !== 'admin'))) {
            $err[] = 'Δεν μπορείτε να απενεργοποιήσετε ή να υποβιβάσετε τον εαυτό σας.';
        }
        if ($old && $old['role'] === 'admin' && ($role !== 'admin' || !$active)
            && (int) $db->value("SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND role = 'admin' AND active = 1 AND id <> ?", [$id]) === 0) {
            $err[] = 'Πρέπει να μείνει τουλάχιστον ένας ενεργός Διαχειριστής.';
        }
        $lic = License::info();
        if ($active && $lic['named'] > 0 && (!$old || !$old['active'])
            && (int) $db->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND active = 1 AND id <> ?', [$id]) >= $lic['named']) {
            $err[] = 'Η άδεια επιτρέπει ' . $lic['named'] . ' ενεργούς λογαριασμούς χρηστών. Απενεργοποιήστε κάποιον πρώτα.';
        }
        // Εξαιρέσεις δικαιωμάτων: allow / deny / (κενό = όπως ο ρόλος) — μόνο με δικαίωμα ρόλων
        $over = (array) json_decode((string) ($old['perms'] ?? ''), true);
        if (Auth::can('roles.manage') && isset($_POST['perm'])) {
            // εξαιρέσεις σε δικαιώματα ανενεργών modules (δεν εμφανίζονται στη φόρμα) μένουν όπως ήταν
            $over = array_intersect_key($over, array_flip(\App\Core\Perms::keepHidden(array_keys($over), [])));
            foreach ((array) $_POST['perm'] as $p => $v) {
                if (isset(Perms::all()[$p]) && in_array($v, ['allow', 'deny'], true)) {
                    $over[$p] = $v === 'allow';
                }
            }
        }
        if ($err) {
            foreach ($err as $e) {
                flash('error', $e);
            }
            redirect($back);
        }
        $data = ['username' => $username, 'name' => $name, 'role' => $role, 'active' => $active,
            'workstation_id' => (int) input('workstation_id', 0) ?: null, 'perms' => $over ? json_encode($over) : null,
            'must_change' => input('must_change') ? 1 : 0, 'email' => $email !== '' ? $email : null];
        // Άλλος λογαριασμός ή αποσύνδεση: η σύνδεση με το Entra γίνεται ξανά στην επόμενη «Σύνδεση με Microsoft»
        if (input('ms_unlink') || (!empty($old['ms_oid']) && $email !== mb_strtolower((string) ($old['ms_upn'] ?? '')) && $email !== mb_strtolower((string) ($old['email'] ?? '')))) {
            $data['ms_oid'] = null;
            $data['ms_upn'] = null;
        }
        if ($pw !== '') {
            $data['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            $data['password_changed_at'] = now();
        }
        if ($pin !== '') {
            $data['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
        }
        if (input('unlock')) {
            $data['failed_logins'] = 0;
            $data['locked_until'] = null;
        }
        if ($id) {
            $db->update('users', $data, 'id = ?', [$id]);
        } else {
            $id = $db->insert('users', $data + ['created_at' => now()]);
        }
        // Αλλαγές (χωρίς κωδικούς) για το audit
        $diff = [];
        foreach (['username', 'name', 'email', 'role', 'active', 'workstation_id', 'perms', 'must_change'] as $k) {
            if ((string) ($old[$k] ?? '') !== (string) ($data[$k] ?? '')) {
                $diff[$k] = ['from' => $old[$k] ?? null, 'to' => $data[$k] ?? null];
            }
        }
        if ($pw !== '') {
            $diff['password'] = ['changed' => true];
        }
        if ($pin !== '') {
            $diff['pin'] = ['changed' => true];
        }
        if (array_key_exists('ms_oid', $data) && !empty($old['ms_oid'])) {
            $diff['ms_upn'] = ['from' => $old['ms_upn'], 'to' => null];
        }
        $sensitive = isset($diff['role']) || isset($diff['perms']) || isset($diff['active']) || isset($diff['email']) || isset($diff['ms_upn']) || $pw !== '' || $pin !== '';
        Audit::log($old ? 'user.update' : 'user.create', (string) $id, $diff, ($old ? 'Αλλαγή χρήστη ' : 'Νέος χρήστης ') . $username . ($diff ? ': ' . implode(', ', array_keys($diff)) : ''), $sensitive ? 'security' : 'info', 'users');
        // Απενεργοποίηση ή αλλαγή κωδικού από διαχειριστή: κλείνουν οι συνεδρίες του
        if ($old && (!$active || $pw !== '' || $pin !== '' || input('logout_all'))) {
            foreach ($db->column('SELECT id FROM user_sessions WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL', [$id]) as $sid) {
                if ((int) $sid !== (int) ($_SESSION['sess'] ?? 0)) {
                    Sessions::end((int) $sid, !$active ? 'user_disabled' : 'kicked', Auth::id());
                }
            }
        }
        flash('success', 'Ο χρήστης αποθηκεύτηκε.');
        redirect('/users');
    }
}
