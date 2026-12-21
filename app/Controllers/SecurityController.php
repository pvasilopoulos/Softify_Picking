<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\License;
use App\Core\LicenseIssuer;
use App\Core\Perms;
use App\Core\Sessions;
use App\Core\Settings;

/** Ρόλοι, ενεργές συνδέσεις & τερματικά, audit log, άδεια χρήσης. */
final class SecurityController
{
    /* ---------------- Ρόλοι ---------------- */

    public function roles(): string
    {
        $counts = [];
        $members = [];
        $overrides = [];
        foreach (App::db()->all('SELECT id, name, username, role, active, perms FROM users WHERE tenant_id = {T} ORDER BY active DESC, name') as $u) {
            $counts[$u['role']] = ($counts[$u['role']] ?? 0) + 1;
            $u['ov'] = self::overrideCount($u['perms'] ?? null);
            unset($u['perms']);
            $members[$u['role']][] = $u;
            if ($u['ov']) {
                $overrides[$u['role']] = ($overrides[$u['role']] ?? 0) + 1;
            }
        }
        return view('security/roles', ['title' => 'Ρόλοι & δικαιώματα', 'nav' => 'roles', 'roles' => Auth::roles(), 'counts' => $counts, 'members' => $members, 'overrides' => $overrides]);
    }

    /** Πόσες προσωπικές εξαιρέσεις δικαιωμάτων έχει ένας χρήστης (users.perms). */
    public static function overrideCount(?string $json): int
    {
        $p = $json ? json_decode($json, true) : null;
        return is_array($p) ? count($p) : 0;
    }

    /** Αποθήκευση αλλαγών από τον πίνακα δικαιωμάτων: μόνο οι ρόλοι που άλλαξαν, ένα audit ανά ρόλο. */
    public function saveMatrix(): never
    {
        $done = self::applyMatrix((array) ($_POST['roles'] ?? []), (array) ($_POST['m'] ?? []));
        flash($done ? 'success' : 'warning', $done ? 'Αποθηκεύτηκαν: ' . implode(', ', $done) . '.' : 'Δεν υπήρχαν αλλαγές για αποθήκευση.');
        redirect('/roles');
    }

    /** @return list<string> ονόματα ρόλων που άλλαξαν */
    public static function applyMatrix(array $changed, array $sent): array
    {
        $roles = Auth::roles();
        $valid = array_keys(Perms::all());
        $done = [];
        foreach (array_unique(array_map('strval', $changed)) as $code) {
            if (!isset($roles[$code]) || $roles[$code][2] || in_array('*', $roles[$code][1], true)) {
                continue;
            }
            $old = $roles[$code][1];
            $perms = Perms::keepHidden($old, array_values(array_intersect($valid, (array) ($sent[$code] ?? []))));
            $add = array_values(array_diff($perms, $old));
            $rem = array_values(array_diff(array_intersect($old, $valid), $perms));
            if (!$add && !$rem) {
                continue;
            }
            App::db()->update('roles', ['perms' => json_encode($perms)], 'code = ?', [$code]);
            Audit::log('role.update', $code, ['label' => $roles[$code][0], 'added' => $add, 'removed' => $rem],
                'Αλλαγή ρόλου ' . $roles[$code][0] . ' (πίνακας δικαιωμάτων)', 'security', 'users');
            $done[] = $roles[$code][0];
        }
        Auth::resetRoles();
        return $done;
    }

    /** Διαδρομές για επεξεργασία ρόλων άλλης εταιρείας από τον super admin (Εταιρείες). */
    public string $base = '/roles';
    public string $back = '/roles';

    public function role(?string $code = null): string
    {
        return view('security/role', $this->roleData($code) + ['nav' => 'roles']);
    }

    /** Δεδομένα της σελίδας ρόλου για την τρέχουσα εταιρεία. */
    public function roleData(?string $code = null): array
    {
        $roles = Auth::roles();
        if ($code !== null && !isset($roles[$code])) {
            abort(404);
        }
        $copy = (string) input('copy', '');
        $members = $code !== null
            ? App::db()->all('SELECT id, name, username, active, last_login_at, perms FROM users WHERE tenant_id = {T} AND role = ? ORDER BY active DESC, name', [$code])
            : [];
        return ['title' => $code ? $roles[$code][0] : 'Νέος ρόλος', 'code' => $code,
            'role' => $code ? $roles[$code] : ['', $roles[$copy][1] ?? [], false], 'roles' => $roles, 'members' => $members,
            'copyFrom' => isset($roles[$copy]) ? $copy : null];
    }

    public function saveRole(): never
    {
        redirect($this->saveRoleTo());
    }

    /** Αποθήκευση ρόλου στην τρέχουσα εταιρεία· επιστρέφει πού να γυρίσει. */
    public function saveRoleTo(): string
    {
        $db = App::db();
        $code = (string) input('code', '');
        $isNew = input('new') === '1';
        $label = trim((string) input('label', ''));
        $roles = Auth::roles();
        if ($isNew) {
            $code = strtolower(trim((string) preg_replace('/[^a-z0-9_]+/i', '_', $code), '_'));
        }
        $back = $isNew ? $this->base . '/new' : $this->base . '/' . rawurlencode($code);
        if ($label === '' || ($isNew && ($code === '' || isset($roles[$code])))) {
            flash('error', $label === '' ? 'Γράψτε όνομα ρόλου.' : 'Ο κωδικός ρόλου είναι κενός ή υπάρχει ήδη.');
            return $back;
        }
        if (!$isNew && !isset($roles[$code])) {
            abort(404);
        }
        if (!$isNew && $roles[$code][2]) {
            flash('error', 'Ο ρόλος Διαχειριστή έχει πάντα όλα τα δικαιώματα και δεν αλλάζει.');
            return $this->back;
        }
        $old = $isNew ? [] : $roles[$code][1];
        $perms = Perms::keepHidden($old, array_values(array_intersect(array_keys(Perms::all()), (array) ($_POST['perms'] ?? []))));
        if ($isNew) {
            $db->insert('roles', ['code' => $code, 'label' => $label, 'perms' => json_encode($perms), 'system' => 0, 'created_at' => now()]);
        } else {
            $db->update('roles', ['label' => $label, 'perms' => json_encode($perms)], 'code = ?', [$code]);
        }
        Auth::resetRoles();
        Audit::log($isNew ? 'role.create' : 'role.update', $code, ['label' => $label, 'added' => array_values(array_diff($perms, $old)), 'removed' => array_values(array_diff($old, $perms))],
            ($isNew ? 'Νέος ρόλος ' : 'Αλλαγή ρόλου ') . $label, 'security', 'users');
        flash('success', 'Ο ρόλος αποθηκεύτηκε.');
        return $this->back;
    }

    public function deleteRole(string $code): never
    {
        redirect($this->deleteRoleTo($code));
    }

    public function deleteRoleTo(string $code): string
    {
        $roles = Auth::roles();
        if (!isset($roles[$code]) || $roles[$code][2]) {
            abort(404);
        }
        $n = (int) App::db()->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND role = ?', [$code]);
        if ($n) {
            flash('error', "Ο ρόλος χρησιμοποιείται από $n χρήστες· αλλάξτε τους ρόλο πρώτα.");
            return $this->base . '/' . rawurlencode($code);
        }
        App::db()->run('DELETE FROM roles WHERE tenant_id = {T} AND code = ?', [$code]);
        Auth::resetRoles();
        Audit::log('role.delete', $code, ['label' => $roles[$code][0], 'perms' => $roles[$code][1]], 'Διαγραφή ρόλου ' . $roles[$code][0], 'security', 'users');
        flash('success', 'Ο ρόλος διαγράφηκε.');
        return $this->back;
    }

    /* ---------------- Συνδέσεις & τερματικά ---------------- */

    public function sessions(): string
    {
        $db = App::db();
        $active = Sessions::active();
        $since30 = date('Y-m-d H:i:s', strtotime('-30 days'));
        $terminals = $db->all(
            'SELECT t.*, w.name AS ws_name, u.name AS user_name, u.username AS user_username,
                    (SELECT COUNT(*) FROM user_sessions s WHERE s.tenant_id = {T} AND s.terminal_id = t.id AND s.ended_at IS NULL) AS online,
                    (SELECT COUNT(*) FROM user_sessions s WHERE s.tenant_id = {T} AND s.terminal_id = t.id AND s.started_at >= ?) AS uses30
               FROM terminals t LEFT JOIN workstations w ON w.tenant_id = {T} AND w.id = t.workstation_id LEFT JOIN users u ON u.tenant_id = {T} AND u.id = t.last_user
              WHERE t.tenant_id = {T} ORDER BY t.status, t.last_seen DESC',
            [$since30],
        );
        $recent = $db->all('SELECT s.*, u.name AS user_name, u.username, t.name AS terminal_name, b.name AS by_name FROM user_sessions s JOIN users u ON u.tenant_id = {T} AND u.id = s.user_id
                             LEFT JOIN terminals t ON t.tenant_id = {T} AND t.id = s.terminal_id LEFT JOIN users b ON b.tenant_id = {T} AND b.id = s.ended_by
                             WHERE s.tenant_id = {T} AND s.ended_at IS NOT NULL ORDER BY s.ended_at DESC LIMIT 60');
        $day = $db->one("SELECT COUNT(*) AS n, SUM(CASE WHEN end_reason = 'timeout' THEN 1 ELSE 0 END) AS idle,
                                SUM(CASE WHEN end_reason IN ('kicked', 'terminal_blocked', 'user_disabled', 'license') THEN 1 ELSE 0 END) AS forced
                           FROM user_sessions WHERE tenant_id = {T} AND ended_at >= ?", [date('Y-m-d H:i:s', strtotime('-24 hours'))]) ?? [];
        return view('security/sessions', ['title' => 'Συνδέσεις & τερματικά', 'nav' => 'sessions', 'active' => $active, 'terminals' => $terminals,
            'recent' => $recent, 'day' => $day, 'usage' => Sessions::usage(), 'license' => License::info(), 'me' => (int) ($_SESSION['sess'] ?? 0),
            'myTerminal' => Sessions::terminalIdQuiet(), 'workstations' => \App\Services\Workstations::all()]);
    }

    public function kick(string $id): never
    {
        $s = App::db()->one('SELECT s.*, u.name FROM user_sessions s JOIN users u ON u.tenant_id = {T} AND u.id = s.user_id WHERE s.tenant_id = {T} AND s.id = ?', [(int) $id]) ?? abort(404);
        if ((int) $id === (int) ($_SESSION['sess'] ?? 0)) {
            flash('error', 'Για τη δική σας σύνδεση χρησιμοποιήστε την Αποσύνδεση.');
            redirect('/sessions');
        }
        Sessions::end((int) $id, 'kicked', Auth::id());
        Audit::log('session.kick', (string) $id, ['user' => $s['user_id'], 'terminal' => $s['terminal_id']], 'Αποσύνδεση του χρήστη ' . $s['name'], 'security', 'security');
        flash('success', 'Ο χρήστης ' . $s['name'] . ' αποσυνδέθηκε.');
        redirect('/sessions');
    }

    public function terminal(string $id): never
    {
        $db = App::db();
        $t = $db->one('SELECT * FROM terminals WHERE tenant_id = {T} AND id = ?', [(int) $id]) ?? abort(404);
        $act = (string) input('action', 'save');
        $mine = (int) $t['id'] === Sessions::terminalIdQuiet();
        if ($act === 'delete' || $act === 'block') {
            if ($mine) {
                flash('error', 'Δεν μπορείτε να αφαιρέσετε ή να αποκλείσετε το τερματικό από το οποίο είστε συνδεδεμένοι.');
                redirect('/sessions');
            }
            foreach ($db->column('SELECT id FROM user_sessions WHERE tenant_id = {T} AND terminal_id = ? AND ended_at IS NULL', [$t['id']]) as $sid) {
                Sessions::end((int) $sid, 'terminal_blocked', Auth::id());
            }
        }
        if ($act === 'delete') {
            $db->run('DELETE FROM terminals WHERE tenant_id = {T} AND id = ?', [$t['id']]);
            Audit::log('terminal.remove', (string) $t['id'], ['name' => $t['name']], 'Αφαίρεση τερματικού «' . $t['name'] . '»', 'security', 'security');
            flash('success', 'Το τερματικό αφαιρέθηκε· ελευθερώθηκε μία θέση της άδειας.');
        } elseif ($act === 'block' || $act === 'unblock') {
            if ($act === 'unblock' && Sessions::usage(null, (int) $t['id'])['terminals'] >= License::info()['terminals']) {
                flash('error', 'Η άδεια δεν έχει ελεύθερη θέση τερματικού για επανενεργοποίηση.');
                redirect('/sessions');
            }
            $db->update('terminals', ['status' => $act === 'block' ? 'blocked' : 'active'], 'id = ?', [$t['id']]);
            Audit::log('terminal.' . $act, (string) $t['id'], ['name' => $t['name']], ($act === 'block' ? 'Αποκλεισμός' : 'Επανενεργοποίηση') . ' τερματικού «' . $t['name'] . '»', 'security', 'security');
            flash('success', $act === 'block' ? 'Το τερματικό αποκλείστηκε.' : 'Το τερματικό ενεργοποιήθηκε.');
        } else {
            $name = mb_substr(trim((string) input('name', '')), 0, 80) ?: $t['name'];
            $ws = (int) input('workstation_id', 0) ?: null;
            $db->update('terminals', ['name' => $name, 'workstation_id' => $ws], 'id = ?', [$t['id']]);
            Audit::log('terminal.update', (string) $t['id'], ['name' => ['from' => $t['name'], 'to' => $name], 'workstation' => ['from' => $t['workstation_id'], 'to' => $ws]], 'Μετονομασία τερματικού σε «' . $name . '»', 'info', 'security');
            flash('success', 'Το τερματικό αποθηκεύτηκε.');
        }
        redirect('/sessions');
    }

    /** Ζωντανή κατάσταση για αυτόματη ανανέωση της σελίδας συνδέσεων. */
    public function sessionsLive(): never
    {
        $rows = array_map(static fn($s) => ['id' => (int) $s['id'], 'last_seen' => $s['last_seen']], Sessions::active());
        json_out(['usage' => Sessions::usage(), 'sessions' => $rows, 'now' => date('Y-m-d H:i:s')]);
    }

    /* ---------------- Audit ---------------- */

    private static function auditFilters(): array
    {
        return [
            'module' => (string) input('module', ''), 'user' => (string) input('user', ''), 'terminal' => (string) input('terminal', ''),
            'level' => (string) input('level', ''), 'from' => (string) input('from', date('Y-m-d', strtotime('-7 days'))), 'to' => (string) input('to', date('Y-m-d')),
            'q' => trim((string) input('q', '')), 'type' => (string) input('type', ''), 'routine' => (string) input('routine', ''),
        ];
    }

    private static function auditQuery(array $f): array
    {
        $w = ['e.at >= ?', 'e.at <= ?'];
        $p = [($f['from'] ?: '2000-01-01') . ' 00:00:00', ($f['to'] ?: '2999-12-31') . ' 23:59:59'];
        if ($f['module'] !== '') {
            $w[] = 'e.module = ?';
            $p[] = $f['module'];
        }
        if ($f['user'] !== '') {
            $w[] = 'e.user_id = ?';
            $p[] = (int) $f['user'];
        }
        if ($f['terminal'] !== '') {
            $w[] = 'e.terminal_id = ?';
            $p[] = (int) $f['terminal'];
        }
        if ($f['level'] !== '') {
            $w[] = 'e.level = ?';
            $p[] = $f['level'];
        }
        if ($f['type'] !== '') {
            $w[] = 'e.type = ?';
            $p[] = $f['type'];
        }
        // Ρουτίνα (αυτόματος συγχρονισμός, προβολές σελίδων): κρυφή εκτός αν ζητηθεί ή φιλτράρεται ο τύπος
        if ($f['routine'] !== '1' && $f['type'] === '') {
            $w[] = "e.type NOT IN ('sync', 'page')";
        }
        if ($f['q'] !== '') {
            $w[] = '(e.summary LIKE ? OR e.ref LIKE ? OR e.data LIKE ? OR e.ip LIKE ?)';
            array_push($p, ...array_fill(0, 4, '%' . $f['q'] . '%'));
        }
        return [implode(' AND ', $w), $p];
    }

    public function audit(): string
    {
        $db = App::db();
        $f = self::auditFilters();
        [$w, $p] = self::auditQuery($f);
        $page = max(1, (int) input('page', 1));
        $per = 100;
        $total = (int) $db->value("SELECT COUNT(*) FROM events e WHERE e.tenant_id = {T} AND $w", $p);
        $rows = $db->all("SELECT e.*, u.name AS user_name, t.name AS terminal_name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
                          LEFT JOIN terminals t ON t.tenant_id = {T} AND t.id = e.terminal_id WHERE e.tenant_id = {T} AND $w ORDER BY e.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        // Μετρήσεις στο ίδιο διάστημα και φίλτρα, χωρίς το φίλτρο module (για τα chips)
        [$wm, $pm] = self::auditQuery(['module' => ''] + $f);
        $byModule = [];
        foreach ($db->all("SELECT COALESCE(e.module, 'system') m, COUNT(*) n FROM events e WHERE e.tenant_id = {T} AND $wm GROUP BY COALESCE(e.module, 'system')", $pm) as $r) {
            $byModule[$r['m']] = (int) $r['n'];
        }
        $days = $db->all("SELECT SUBSTR(e.at, 1, 10) AS d, COUNT(*) AS n, SUM(CASE WHEN e.level = 'security' THEN 1 ELSE 0 END) AS sec,
                                  SUM(CASE WHEN e.level = 'warn' THEN 1 ELSE 0 END) AS warn
                             FROM events e WHERE e.tenant_id = {T} AND $w GROUP BY SUBSTR(e.at, 1, 10) ORDER BY d", $p);
        $sum = $db->one("SELECT SUM(CASE WHEN e.level = 'security' THEN 1 ELSE 0 END) AS sec, COUNT(DISTINCT e.user_id) AS people,
                                 SUM(CASE WHEN e.type LIKE '%.change' OR e.type LIKE '%.update' OR e.type IN ('settings_save', 'role.create', 'role.delete', 'user.create', 'user.update') THEN 1 ELSE 0 END) AS changes
                            FROM events e WHERE e.tenant_id = {T} AND $w", $p) ?? [];
        [$wr, $pr] = self::auditQuery(['routine' => '1'] + $f);
        $routine = $f['routine'] === '1' || $f['type'] !== '' ? 0 : (int) $db->value("SELECT COUNT(*) FROM events e WHERE e.tenant_id = {T} AND $wr AND e.type IN ('sync', 'page')", $pr);
        return view('security/audit', ['title' => 'Audit log', 'nav' => 'audit', 'rows' => $rows, 'f' => $f, 'total' => $total, 'page' => $page, 'per' => $per,
            'users' => $db->all('SELECT id, name FROM users WHERE tenant_id = {T} ORDER BY name'), 'terminals' => $db->all('SELECT id, name FROM terminals WHERE tenant_id = {T} ORDER BY name'),
            'types' => $db->column('SELECT DISTINCT type FROM events WHERE tenant_id = {T} ORDER BY type'), 'byModule' => $byModule, 'days' => $days, 'sum' => $sum, 'routine' => $routine,
            'security24' => (int) $db->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND level = 'security' AND type IN ('login.failed','access.denied','login.lockout','login.denied') AND at >= ?", [date('Y-m-d H:i:s', time() - 86400)])]);
    }

    public function auditCsv(): never
    {
        $f = self::auditFilters();
        [$w, $p] = self::auditQuery($f);
        $rows = App::db()->all("SELECT e.*, u.username, t.name AS terminal_name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
                                LEFT JOIN terminals t ON t.tenant_id = {T} AND t.id = e.terminal_id WHERE e.tenant_id = {T} AND $w ORDER BY e.id DESC LIMIT 50000", $p);
        Audit::log('audit.export', null, ['filters' => array_filter($f), 'rows' => count($rows)], 'Εξαγωγή audit log (' . count($rows) . ' εγγραφές)', 'security', 'security');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="audit-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['id', 'at', 'module', 'level', 'type', 'user', 'terminal', 'ip', 'ref', 'summary', 'data'], ';');
        foreach ($rows as $r) {
            fputcsv($out, [$r['id'], $r['at'], $r['module'], $r['level'], $r['type'], $r['username'], $r['terminal_name'], $r['ip'], $r['ref'], $r['summary'], $r['data']], ';');
        }
        exit;
    }

    /* ---------------- Άδεια χρήσης & πολιτική ---------------- */

    public function license(): string
    {
        if (!Auth::can('license.manage') && !LicenseIssuer::eligible()) {
            abort(403);
        }
        $db = App::db();
        // Όγκος καταγραφής ανά ενότητα (μέσος όρος ημέρας, 7 ημέρες) — βοηθά στην επιλογή επιπέδου
        $vol = [];
        foreach ($db->all("SELECT COALESCE(module, 'system') m, COUNT(*) n FROM events WHERE tenant_id = {T} AND at >= ? GROUP BY COALESCE(module, 'system')", [date('Y-m-d H:i:s', strtotime('-7 days'))]) as $r) {
            $vol[$r['m']] = (int) round($r['n'] / 7);
        }
        $u = $db->one("SELECT SUM(CASE WHEN password_hash IS NULL AND pin_hash IS NULL THEN 1 ELSE 0 END) nosecret, SUM(CASE WHEN must_change = 1 THEN 1 ELSE 0 END) mustc,
                               SUM(CASE WHEN role = 'admin' THEN 1 ELSE 0 END) admins, SUM(CASE WHEN locked_until > ? THEN 1 ELSE 0 END) locked FROM users WHERE tenant_id = {T} AND active = 1", [now()]) ?? [];
        $checks = [
            'idle' => Sessions::idleMinutes(), 'single' => Sessions::singleSession(), 'nosecret' => (int) ($u['nosecret'] ?? 0), 'mustc' => (int) ($u['mustc'] ?? 0),
            'admins' => (int) ($u['admins'] ?? 0), 'locked' => (int) ($u['locked'] ?? 0),
            'failed24' => (int) $db->value("SELECT COUNT(*) FROM events WHERE tenant_id = {T} AND type IN ('login.failed', 'login.lockout', 'login.denied') AND at >= ?", [date('Y-m-d H:i:s', time() - 86400)]),
        ];
        return view('security/license', ['title' => 'Άδεια χρήσης & ασφάλεια', 'nav' => 'license', 'license' => License::info(), 'usage' => Sessions::usage(),
            'vol' => $vol, 'checks' => $checks, 'installedAt' => $db->value("SELECT MAX(at) FROM events WHERE tenant_id = {T} AND type = 'license.install'"),
            'named' => (int) App::db()->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND active = 1'), 'installId' => License::installId(),
            'idle' => Sessions::idleMinutes(), 'single' => Sessions::singleSession(), 'auditDays' => (int) (Settings::get('audit.days') ?? 365),
            'levels' => array_combine(array_keys(Perms::moduleLabels()), array_map([Audit::class, 'level'], array_keys(Perms::moduleLabels()))),
            'issuer' => LicenseIssuer::eligible() ? self::issuerBase() + [
                'available' => LicenseIssuer::available(), 'vault' => LicenseIssuer::vaultInfo(), 'mode' => LicenseIssuer::folderMode() ? 'folder' : 'server',
                'password' => LicenseIssuer::hasPassword(), 'unlocked' => LicenseIssuer::unlocked(), 'minutes' => LicenseIssuer::minutesLeft(),
                'history' => LicenseIssuer::unlocked() ? LicenseIssuer::history() : [], 'issued' => LicenseIssuer::unlocked() ? ($_SESSION['lic_issued'] ?? null) : null,
                'verify' => $_SESSION['lic_verify'] ?? null, 'old' => $_SESSION['lic_old'] ?? [],
            ] : null]);
    }

    /** Αλλαγή υπάρχουσας άδειας πελάτη (από το ιστορικό): βάση σύγκρισης και προεπισκόπηση «Τι αλλάζει». */
    private static function issuerBase(): array
    {
        $prev = $_SESSION['lic_preview'] ?? null;
        unset($_SESSION['lic_preview']);
        $ref = (string) ($_GET['base'] ?? '');
        $base = $ref !== '' && LicenseIssuer::unlocked() ? \App\Services\LicenseChange::find($ref) : null;
        $old = [];
        if ($prev && $base && $prev['base'] === $ref) {
            $old = $prev['vals'];
        } elseif ($base && empty($_SESSION['lic_old'])) {
            $old = \App\Services\LicenseChange::formValues(\App\Services\LicenseChange::asData($base)) + ['customer' => (string) $base['customer'], 'install' => (string) ($base['install'] ?? '')];
        }
        return ['base' => $base, 'preview' => $base && $prev && $prev['base'] === $ref ? $prev : null] + ($old ? ['old' => $old] : []);
    }

    /** Πακέτα modules: αποθήκευση / διαγραφή (από τις φόρμες έκδοσης). */
    public function issuerPlans(): never
    {
        if (!LicenseIssuer::eligible()) {
            abort(403);
        }
        $back = (string) input('plan_back', '/license');
        $back = str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : '/license';
        if (input('plan_delete') !== null) {
            \App\Services\LicenseChange::deletePlan((string) input('plan_delete'));
            flash('success', 'Το πακέτο διαγράφηκε.');
        } else {
            $err = \App\Services\LicenseChange::savePlan((string) input('plan_name', ''), (array) ($_POST['modules'] ?? []));
            flash($err ? 'error' : 'success', $err ?? 'Το πακέτο αποθηκεύτηκε.');
        }
        redirect($back);
    }

    /* ---------------- Έκδοση αδειών (super admin, μόνο στον υπολογιστή του εκδότη) ---------------- */

    private static function issuerGuard(bool $needUnlock = true): void
    {
        if (!LicenseIssuer::allowed()) {
            abort(403, 'Η έκδοση αδειών επιτρέπεται μόνο στην εταιρεία super admin, με το δικαίωμα «Έκδοση αδειών».');
        }
        if ($needUnlock && !LicenseIssuer::unlocked()) {
            flash('error', 'Η έκδοση αδειών κλείδωσε· δώστε ξανά τον κωδικό super admin.');
            redirect('/license#issuer');
        }
    }

    public function issuerAuth(): never
    {
        self::issuerGuard(false);
        unset($_SESSION['lic_issued'], $_SESSION['lic_verify']);
        $err = LicenseIssuer::hasPassword()
            ? LicenseIssuer::unlock((string) input('password', ''))
            : LicenseIssuer::setup((string) input('password', ''), (string) input('password2', ''));
        if ($err) {
            flash('error', $err);
        }
        redirect('/license#issuer');
    }

    /** Ενεργοποίηση έκδοσης αδειών στον server: private.key κρυπτογραφημένο με φράση έκδοσης. */
    public function issuerVault(): never
    {
        if (!LicenseIssuer::eligible()) {
            abort(403);
        }
        $err = LicenseIssuer::createVault((string) input('private_key', ''), (string) input('passphrase', ''), (string) input('passphrase2', ''));
        flash($err ? 'error' : 'success', $err ?? 'Η έκδοση αδειών ενεργοποιήθηκε σε αυτόν τον server. Το κλειδί αποθηκεύτηκε κρυπτογραφημένο· φυλάξτε τη φράση έκδοσης.');
        redirect('/license#issuer');
    }

    public function issuerGenerate(): never
    {
        if (!LicenseIssuer::eligible()) {
            abort(403);
        }
        $err = LicenseIssuer::generateVault((string) input('passphrase', ''), (string) input('passphrase2', ''));
        flash($err ? 'error' : 'success', $err ?? 'Δημιουργήθηκε νέο κλειδί έκδοσης αδειών και η έκδοση είναι ξεκλείδωτη. Φυλάξτε τη φράση έκδοσης: χωρίς αυτήν δεν βγαίνουν νέες άδειες.');
        redirect('/license#issuer');
    }

    public function issuerVaultRemove(): never
    {
        if (!LicenseIssuer::eligible() || !LicenseIssuer::vaultMode()) {
            abort(403);
        }
        if (LicenseIssuer::unlock((string) input('passphrase', '')) !== null) {
            flash('error', 'Για αφαίρεση χρειάζεται η σωστή φράση έκδοσης.');
            redirect('/license#issuer');
        }
        LicenseIssuer::removeVault();
        flash('success', 'Το κλειδί έκδοσης αφαιρέθηκε από τον server.');
        redirect('/license#issuer');
    }

    public function issuerLock(): never
    {
        LicenseIssuer::lock();
        unset($_SESSION['lic_issued'], $_SESSION['lic_verify']);
        redirect('/license#issuer');
    }

    public function issuerIssue(): never
    {
        self::issuerGuard();
        $in = array_map(static fn($v) => is_string($v) ? trim($v) : $v, array_intersect_key($_POST, array_flip(['customer', 'users', 'terminals', 'named', 'expires', 'install', 'note', 'modules_limit', 'modules', 'base', 'step'])));
        if ($err = LicenseIssuer::validate($in)) {
            foreach ($err as $e) {
                flash('error', $e);
            }
            $_SESSION['lic_old'] = $in;
            redirect('/license' . (!empty($in['base']) ? '?base=' . rawurlencode((string) $in['base']) : '') . '#issuer');
        }
        unset($_SESSION['lic_old']);
        // Αλλαγή υπάρχουσας άδειας (από το ιστορικό): πρώτα «Τι αλλάζει», μετά έκδοση
        $ref = (string) input('base', '');
        $base = $ref !== '' ? \App\Services\LicenseChange::find($ref) : null;
        $baseData = $base ? \App\Services\LicenseChange::asData($base) : false;
        if ($base && input('step') !== 'issue') {
            $new = \App\Services\LicenseChange::fromInput($in);
            $cmp = \App\Services\LicenseChange::compare($baseData, $new);
            $vals = $in;
            $vals['modules'] = LicenseIssuer::moduleList((array) ($in['modules'] ?? []));
            $_SESSION['lic_preview'] = ['base' => $ref, 'vals' => $vals, 'cmp' => $cmp, 'warnings' => \App\Services\LicenseChange::warnings(null, $baseData, $new, $cmp)];
            redirect('/license?base=' . rawurlencode($ref) . '#issuer-preview');
        }
        $r = LicenseIssuer::issue($in, null, $baseData);
        $_SESSION['lic_issued'] = $r;
        // Προαιρετικά: εγκατάσταση αμέσως σε αυτή την εγκατάσταση
        if (input('install_here') && Auth::can('license.manage') && (empty($r['data']['install']) || $r['data']['install'] === License::installId())) {
            Settings::set('license.key', $r['key']);
            License::reset();
            Audit::log('license.install', null, ['customer' => $r['data']['customer'], 'users' => $r['data']['users'], 'terminals' => $r['data']['terminals'], 'expires' => $r['data']['expires']], 'Εγκατάσταση άδειας: ' . $r['data']['customer'], 'security', 'security');
            flash('success', 'Η άδεια εκδόθηκε και εγκαταστάθηκε σε αυτή την εγκατάσταση.');
        } else {
            flash('success', 'Η άδεια εκδόθηκε. Αντιγράψτε το κλειδί και επικολλήστε το στη σελίδα «Άδεια χρήσης» του πελάτη.');
        }
        redirect('/license#issuer');
    }

    public function issuerVerify(): never
    {
        self::issuerGuard();
        $key = (string) input('key', '');
        $_SESSION['lic_verify'] = ['key' => $key, 'result' => LicenseIssuer::verify($key)];
        redirect('/license#issuer-verify');
    }

    public function saveLicense(): never
    {
        $key = trim((string) input('key', ''));
        if (input('remove')) {
            Settings::forget('license.key');
            License::reset();
            Audit::log('license.remove', null, [], 'Αφαίρεση άδειας χρήσης', 'security', 'security');
            flash('success', 'Η άδεια αφαιρέθηκε· ισχύουν τα όρια χωρίς άδεια.');
            redirect('/license');
        }
        try {
            $d = License::verify($key);
        } catch (\RuntimeException $e) {
            Audit::log('license.invalid', null, ['error' => $e->getMessage()], 'Απόρριψη κλειδιού άδειας', 'security', 'security');
            flash('error', $e->getMessage());
            redirect('/license');
        }
        if (!empty($d['install']) && $d['install'] !== License::installId()) {
            flash('error', 'Η άδεια έχει εκδοθεί για άλλη εγκατάσταση (Install ID ' . $d['install'] . ').');
            redirect('/license');
        }
        Settings::set('license.key', preg_replace('/\s+/', '', $key));
        License::reset();
        Audit::log('license.install', null, ['customer' => $d['customer'] ?? null, 'users' => $d['users'] ?? null, 'terminals' => $d['terminals'] ?? null, 'expires' => $d['expires'] ?? null], 'Εγκατάσταση άδειας: ' . ($d['customer'] ?? ''), 'security', 'security');
        flash('success', 'Η άδεια εγκαταστάθηκε.');
        redirect('/license');
    }

    public function savePolicy(): never
    {
        Settings::set('security.idle_minutes', max(5, min(1440, (int) input('idle_minutes', 30))));
        Settings::set('security.single_session', (bool) input('single_session'));
        Settings::set('audit.days', max(0, min(3650, (int) input('audit_days', 365))));
        $lv = [];
        foreach (array_keys(Perms::moduleLabels()) as $m) {
            $v = (string) ($_POST['level'][$m] ?? 'basic');
            $lv[$m] = isset(Audit::LEVELS[$v]) ? $v : 'basic';
        }
        Settings::set('audit.modules', $lv);
        flash('success', 'Η πολιτική ασφαλείας αποθηκεύτηκε.');
        redirect('/license#policy');
    }
}
