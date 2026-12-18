<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Sessions;
use App\Core\Tenant;

/**
 * Πρόσβαση ενός χρήστη σε πολλές εταιρείες (tenants).
 * Ο super admin ορίζει: χρήστης της εταιρείας Α μπορεί να ανοίγει και την εταιρεία Β με ρόλο Χ.
 * Στη Β δημιουργείται «συνδεδεμένος» χρήστης (χωρίς κωδικό, users.linked_from = "Α:id") που παίρνει τον ρόλο της πρόσβασης·
 * η σύνδεση γίνεται πάντα με τα στοιχεία της αρχικής εταιρείας και η αλλαγή από το μενού του χρήστη.
 * Τα όρια άδειας (ταυτόχρονοι χρήστες / τερματικά) ισχύουν κανονικά σε κάθε εταιρεία.
 */
final class TenantAccess
{
    /** Η «αρχική» ταυτότητα της συνεδρίας: εταιρεία και χρήστης με τον οποίο έγινε η σύνδεση. @return array{tid:int,uid:int}|null */
    public static function home(): ?array
    {
        if (!empty($_SESSION['home']['tid']) && !empty($_SESSION['home']['uid'])) {
            return ['tid' => (int) $_SESSION['home']['tid'], 'uid' => (int) $_SESSION['home']['uid']];
        }
        $u = Auth::user();
        if (!$u) {
            return null;
        }
        if (!empty($u['linked_from']) && preg_match('/^(\d+):(\d+)$/', (string) $u['linked_from'], $m)) {
            return ['tid' => (int) $m[1], 'uid' => (int) $m[2]];
        }
        return ['tid' => Tenant::id(), 'uid' => (int) $u['id']];
    }

    /** Ενεργός χρήστης μιας εταιρείας. */
    private static function user(int $tid, int $uid): ?array
    {
        return Tenant::as($tid, static fn() => App::db()->one('SELECT id, username, name, role, active FROM users WHERE tenant_id = {T} AND id = ?', [$uid]));
    }

    /**
     * Εταιρείες που μπορεί να ανοίξει ο συνδεδεμένος χρήστης (η αρχική πρώτη).
     * @return list<array{id:int, code:string, name:string, role:string, current:bool, home:bool}>
     */
    public static function available(): array
    {
        $h = self::home();
        if ($h === null) {
            return [];
        }
        $db = App::db();
        try {
            $rows = $db->all('SELECT a.target_tenant, a.role, t.code, t.name FROM tenant_access a JOIN tenants t ON t.id = a.target_tenant
                               WHERE a.home_tenant = ? AND a.home_user = ? AND t.active = 1 ORDER BY t.name', [$h['tid'], $h['uid']]);
        } catch (\PDOException) {
            return [];   // πριν το migration 19
        }
        if (!$rows) {
            return [];
        }
        $home = Tenant::find($h['tid']);
        $out = [['id' => $h['tid'], 'code' => (string) ($home['code'] ?? ''), 'name' => (string) ($home['name'] ?? ''), 'role' => '', 'current' => Tenant::id() === $h['tid'], 'home' => true]];
        foreach ($rows as $r) {
            if ((int) $r['target_tenant'] === $h['tid']) {
                continue;
            }
            $out[] = ['id' => (int) $r['target_tenant'], 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'role' => (string) $r['role'],
                'current' => Tenant::id() === (int) $r['target_tenant'], 'home' => false];
        }
        return $out;
    }

    /** Όλες οι προσβάσεις (για τον super admin), με ονόματα. @return list<array<string,mixed>> */
    public static function all(): array
    {
        try {
            $rows = App::db()->all('SELECT * FROM tenant_access ORDER BY home_tenant, home_user, target_tenant');
        } catch (\PDOException) {
            return [];
        }
        $tn = [];
        foreach (Tenant::all() as $t) {
            $tn[(int) $t['id']] = $t;
        }
        foreach ($rows as &$r) {
            $u = self::user((int) $r['home_tenant'], (int) $r['home_user']);
            $roles = isset($tn[(int) $r['target_tenant']]) ? Tenants::roles((int) $r['target_tenant']) : [];
            $r += [
                'user_name' => $u['name'] ?? '(διαγράφηκε)', 'username' => $u['username'] ?? '', 'user_active' => (int) ($u['active'] ?? 0) === 1,
                'home_name' => $tn[(int) $r['home_tenant']]['name'] ?? '—', 'home_code' => $tn[(int) $r['home_tenant']]['code'] ?? '',
                'target_name' => $tn[(int) $r['target_tenant']]['name'] ?? '—', 'target_code' => $tn[(int) $r['target_tenant']]['code'] ?? '',
                'target_active' => (int) ($tn[(int) $r['target_tenant']]['active'] ?? 0) === 1,
                'role_label' => $roles[$r['role']][0] ?? $r['role'],
            ];
        }
        unset($r);
        return $rows;
    }

    /** Νέα πρόσβαση ή αλλαγή ρόλου. @return string|null σφάλμα */
    public static function grant(int $homeTid, int $homeUid, int $targetTid, string $role): ?string
    {
        $home = Tenant::find($homeTid);
        $target = Tenant::find($targetTid);
        if (!$home || !$target) {
            return 'Δεν βρέθηκε η εταιρεία.';
        }
        if ($homeTid === $targetTid) {
            return 'Ο χρήστης ανήκει ήδη σε αυτή την εταιρεία.';
        }
        $u = self::user($homeTid, $homeUid);
        if (!$u) {
            return 'Δεν βρέθηκε ο χρήστης.';
        }
        $roles = Tenants::roles($targetTid);
        if (!isset($roles[$role])) {
            return 'Ο ρόλος δεν υπάρχει στην εταιρεία «' . $target['name'] . '».';
        }
        $db = App::db();
        $ex = $db->one('SELECT id FROM tenant_access WHERE home_tenant = ? AND home_user = ? AND target_tenant = ?', [$homeTid, $homeUid, $targetTid]);
        if ($ex) {
            $db->update('tenant_access', ['role' => $role], 'id = ?', [$ex['id']]);
        } else {
            $db->insert('tenant_access', ['home_tenant' => $homeTid, 'home_user' => $homeUid, 'target_tenant' => $targetTid, 'role' => $role,
                'created_at' => now(), 'created_by' => (string) (Auth::user()['username'] ?? '')]);
        }
        // Αν υπάρχει ήδη συνδεδεμένος χρήστης, παίρνει αμέσως τον νέο ρόλο και ενεργοποιείται
        Tenant::as($targetTid, static fn() => $db->run('UPDATE users SET role = ?, active = 1 WHERE tenant_id = {T} AND linked_from = ?', [$role, $homeTid . ':' . $homeUid]));
        Audit::log('tenant_access.grant', (string) $homeUid, ['home' => $home['code'], 'target' => $target['code'], 'role' => $role],
            'Πρόσβαση του ' . $u['username'] . ' (' . $home['code'] . ') στην εταιρεία ' . $target['code'] . ' ως ' . $roles[$role][0], 'security', 'security');
        return null;
    }

    /** Αφαίρεση πρόσβασης: ο συνδεδεμένος χρήστης απενεργοποιείται και αποσυνδέεται. @return string|null σφάλμα */
    public static function revoke(int $id): ?string
    {
        $db = App::db();
        $a = $db->one('SELECT * FROM tenant_access WHERE id = ?', [$id]);
        if (!$a) {
            return 'Δεν βρέθηκε η πρόσβαση.';
        }
        $db->run('DELETE FROM tenant_access WHERE id = ?', [$id]);
        $link = $a['home_tenant'] . ':' . $a['home_user'];
        Tenant::as((int) $a['target_tenant'], static function () use ($db, $link) {
            foreach ($db->all('SELECT id FROM users WHERE tenant_id = {T} AND linked_from = ?', [$link]) as $u) {
                $db->run('UPDATE users SET active = 0 WHERE tenant_id = {T} AND id = ?', [$u['id']]);
                $db->run("UPDATE user_sessions SET ended_at = ?, end_reason = 'access_revoked' WHERE tenant_id = {T} AND user_id = ? AND ended_at IS NULL", [now(), $u['id']]);
            }
        });
        Audit::log('tenant_access.revoke', (string) $a['home_user'], ['home' => (int) $a['home_tenant'], 'target' => (int) $a['target_tenant']], 'Αφαίρεση πρόσβασης σε εταιρεία', 'security', 'security');
        return null;
    }

    /** Ο συνδεδεμένος χρήστης στην εταιρεία-στόχο (δημιουργείται την πρώτη φορά, χωρίς κωδικό). */
    private static function linkedUser(array $h, array $homeUser, string $role): array
    {
        $db = App::db();
        $link = $h['tid'] . ':' . $h['uid'];
        $u = $db->one('SELECT * FROM users WHERE tenant_id = {T} AND linked_from = ?', [$link]);
        if ($u) {
            if ($u['role'] !== $role || (int) $u['active'] !== 1 || $u['name'] !== $homeUser['name']) {
                $db->update('users', ['role' => $role, 'active' => 1, 'name' => $homeUser['name']], 'id = ?', [$u['id']]);
                $u = $db->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$u['id']]);
            }
            return $u;
        }
        $homeCode = (string) (Tenant::find($h['tid'])['code'] ?? $h['tid']);
        $base = mb_substr((string) $homeUser['username'], 0, 58 - mb_strlen($homeCode)) . '@' . $homeCode;
        $name = $base;
        for ($i = 2; $db->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND username = ?', [$name]); $i++) {
            $name = mb_substr($base, 0, 56) . '~' . $i;
        }
        $id = $db->insert('users', ['username' => $name, 'name' => $homeUser['name'], 'password_hash' => null, 'pin_hash' => null, 'role' => $role,
            'active' => 1, 'created_at' => now(), 'linked_from' => $link, 'must_change' => 0]);
        return $db->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ?', [$id]);
    }

    /** Αλλαγή της συνεδρίας σε άλλη εταιρεία. @return string|null σφάλμα */
    public static function switchTo(int $target): ?string
    {
        $h = self::home();
        if ($h === null) {
            return 'Δεν είστε συνδεδεμένοι.';
        }
        $from = Tenant::id();
        if ($target === $from) {
            return null;
        }
        $t = Tenant::find($target);
        if (!$t || !(int) $t['active']) {
            return 'Η εταιρεία δεν είναι διαθέσιμη.';
        }
        $homeUser = self::user($h['tid'], $h['uid']);
        if (!$homeUser || (int) $homeUser['active'] !== 1) {
            return 'Ο λογαριασμός σας δεν είναι ενεργός.';
        }
        $role = null;
        if ($target !== $h['tid']) {
            $role = App::db()->value('SELECT role FROM tenant_access WHERE home_tenant = ? AND home_user = ? AND target_tenant = ?', [$h['tid'], $h['uid'], $target]);
            if ($role === null || $role === false) {
                Audit::log('tenant_access.denied', (string) $h['uid'], ['target' => $target], 'Απόπειρα αλλαγής σε εταιρεία χωρίς πρόσβαση', 'security', 'security');
                return 'Δεν έχετε πρόσβαση σε αυτή την εταιρεία.';
            }
        }
        $oldSess = (int) ($_SESSION['sess'] ?? 0);
        $oldUid = Auth::idQuiet();
        Tenant::set($target);
        $u = $role === null
            ? App::db()->one('SELECT * FROM users WHERE tenant_id = {T} AND id = ? AND active = 1', [$h['uid']])
            : self::linkedUser($h, $homeUser, (string) $role);
        $r = $u ? Auth::open($u, 'switch', ['takeover' => 1]) : ['ok' => false, 'error' => 'Ο λογαριασμός σας δεν είναι ενεργός.'];
        if (!$r['ok']) {
            Tenant::set($from, false);
            return $r['error'] ?? 'Η αλλαγή εταιρείας δεν έγινε.';
        }
        $_SESSION['tid'] = $target;
        $_SESSION['home'] = $h;
        if ($oldSess) {
            Tenant::as($from, static fn() => Sessions::end($oldSess, 'switch', $oldUid));
        }
        if ($role !== null) {
            App::db()->run('UPDATE tenant_access SET last_used_at = ? WHERE home_tenant = ? AND home_user = ? AND target_tenant = ?', [now(), $h['tid'], $h['uid'], $target]);
        }
        Audit::log('tenant_access.switch', (string) $h['uid'], ['from' => $from, 'to' => $target], 'Αλλαγή εταιρείας → ' . $t['code'], 'security', 'security');
        return null;
    }
}
