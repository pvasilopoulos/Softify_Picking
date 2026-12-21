<?php
declare(strict_types=1);

namespace Modules\Menus;

use App\Core\App;
use App\Core\Auth;
use App\Core\Menu;
use App\Core\Tenant;

/**
 * Μενού του Menu builder: αποθήκευση, αναθέσεις, ιστορικό, πρότυπα.
 * Ποιο μενού βλέπει ένας χρήστης: ανάθεση στον χρήστη → στον ρόλο του → σε όλη την εταιρεία → προεπιλογή εφαρμογής.
 */
final class Store
{
    public const KEEP_VERSIONS = 30;
    public const SCOPES = ['user' => 'Χρήστης', 'role' => 'Ρόλος', 'tenant' => 'Όλη η εταιρεία'];

    private static ?array $assign = null;
    private static array $rows = [];

    public static function reset(): void
    {
        self::$assign = null;
        self::$rows = [];
    }

    // ------------------------------------------------------------ ανάγνωση

    /** @return list<array> */
    public static function all(): array
    {
        return array_map([self::class, 'decode'], App::db()->all('SELECT * FROM mn_menus WHERE tenant_id = {T} ORDER BY name'));
    }

    public static function find(int $id): ?array
    {
        if (!array_key_exists($id, self::$rows)) {
            $r = App::db()->one('SELECT * FROM mn_menus WHERE tenant_id = {T} AND id = ?', [$id]);
            self::$rows[$id] = $r ? self::decode($r) : null;
        }
        return self::$rows[$id];
    }

    public static function decode(array $r): array
    {
        $foot = $r['foot'] !== null && $r['foot'] !== '' ? json_decode((string) $r['foot'], true) : null;
        return [
            'id' => (int) $r['id'], 'name' => (string) $r['name'],
            'side' => Menu::clean((array) json_decode((string) $r['side'], true)),
            'foot' => is_array($foot) ? Menu::cleanFoot($foot) : null,
            'opts' => self::opts((array) json_decode((string) ($r['opts'] ?? ''), true)),
            'updated_at' => $r['updated_at'] ?? null, 'updated_by' => isset($r['updated_by']) ? (int) $r['updated_by'] : null,
        ];
    }

    /** Επιλογές μενού: auto = νέες σελίδες στο τέλος, foot_desktop = footer και στο γραφείο, known = σελίδες που υπήρχαν στην αποθήκευση. */
    public static function opts(array $o): array
    {
        return [
            'auto' => !array_key_exists('auto', $o) || !empty($o['auto']),
            'foot_desktop' => !array_key_exists('foot_desktop', $o) || !empty($o['foot_desktop']),
            'known' => array_values(array_filter(array_map('strval', (array) ($o['known'] ?? [])), static fn($k) => preg_match('/^[a-z0-9_.-]{1,40}$/', $k))),
        ];
    }

    // ------------------------------------------------------------ εγγραφή

    public static function create(string $name, array $side, ?array $foot, array $opts = [], string $note = 'Δημιουργία'): int
    {
        $db = App::db();
        $now = now();
        $id = $db->insert('mn_menus', ['name' => self::name($name), 'side' => '[]', 'foot' => null, 'opts' => null, 'created_at' => $now, 'updated_at' => $now, 'updated_by' => Auth::id()]);
        self::save($id, $name, $side, $foot, $opts, $note);
        return $id;
    }

    public static function save(int $id, string $name, array $side, ?array $foot, array $opts, string $note = ''): array
    {
        $side = Menu::clean($side);
        $foot = $foot === null ? null : Menu::cleanFoot($foot);
        $opts = self::opts($opts);
        $opts['known'] = array_keys(Menu::catalog());   // ό,τι υπάρχει τώρα· όσες σελίδες προστεθούν αργότερα μπαίνουν αυτόματα (αν auto)
        $row = ['name' => self::name($name), 'side' => self::json($side), 'foot' => $foot === null ? null : self::json($foot), 'opts' => self::json($opts),
            'updated_at' => now(), 'updated_by' => Auth::id()];
        $db = App::db();
        $db->tx(function () use ($db, $id, $row, $note): void {
            $db->update('mn_menus', $row, 'id = ?', [$id]);
            $db->insert('mn_versions', ['menu_id' => $id, 'name' => $row['name'], 'side' => $row['side'], 'foot' => $row['foot'], 'opts' => $row['opts'],
                'created_at' => $row['updated_at'], 'user_id' => $row['updated_by'], 'note' => mb_substr($note, 0, 120) ?: null]);
            $old = $db->all('SELECT id FROM mn_versions WHERE tenant_id = {T} AND menu_id = ? ORDER BY id DESC', [$id]);
            $drop = array_column(array_slice($old, self::KEEP_VERSIONS), 'id');
            if ($drop) {
                $db->run('DELETE FROM mn_versions WHERE tenant_id = {T} AND id IN (' . \App\Core\Db::in($drop) . ')', array_map('intval', $drop));
            }
        });
        unset(self::$rows[$id]);
        return self::find($id) ?? [];
    }

    public static function delete(int $id): void
    {
        $db = App::db();
        $db->tx(function () use ($db, $id): void {
            $db->run('DELETE FROM mn_assign WHERE tenant_id = {T} AND menu_id = ?', [$id]);
            $db->run('DELETE FROM mn_versions WHERE tenant_id = {T} AND menu_id = ?', [$id]);
            $db->run('DELETE FROM mn_menus WHERE tenant_id = {T} AND id = ?', [$id]);
        });
        self::reset();
    }

    public static function duplicate(int $id): ?int
    {
        $m = self::find($id);
        return $m ? self::create(self::freeName($m['name'] . ' (αντίγραφο)'), $m['side'], $m['foot'], $m['opts'], 'Αντίγραφο του «' . $m['name'] . '»') : null;
    }

    private static function name(string $n): string
    {
        $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '');
        return mb_substr($n !== '' ? $n : 'Νέο μενού', 0, 80);
    }

    public static function freeName(string $n): string
    {
        $names = array_column(App::db()->all('SELECT name FROM mn_menus WHERE tenant_id = {T}'), 'name');
        $base = self::name($n);
        $out = $base;
        for ($i = 2; in_array($out, $names, true) && $i < 100; $i++) {
            $out = mb_substr($base, 0, 74) . ' ' . $i;
        }
        return $out;
    }

    private static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ------------------------------------------------------------ αναθέσεις

    /** @return array{tenant:?int, role:array<string,int>, user:array<int,int>} */
    public static function assignments(): array
    {
        if (self::$assign !== null) {
            return self::$assign;
        }
        $out = ['tenant' => null, 'role' => [], 'user' => []];
        foreach (App::db()->all('SELECT scope, ref, menu_id FROM mn_assign WHERE tenant_id = {T}') as $r) {
            $mid = (int) $r['menu_id'];
            match ($r['scope']) {
                'tenant' => $out['tenant'] = $mid,
                'role' => $out['role'][(string) $r['ref']] = $mid,
                'user' => $out['user'][(int) $r['ref']] = $mid,
                default => null,
            };
        }
        return self::$assign = $out;
    }

    /**
     * Αποθήκευση όλων των αναθέσεων (0 / κενό = καμία). Μενού που δεν υπάρχουν αγνοούνται.
     * @return int πόσες αναθέσεις ισχύουν
     */
    public static function setAssignments(?int $tenant, array $roles, array $users): int
    {
        $valid = array_flip(array_column(App::db()->all('SELECT id FROM mn_menus WHERE tenant_id = {T}'), 'id'));
        $rows = [];
        if ($tenant && isset($valid[$tenant])) {
            $rows[] = ['tenant', '*', $tenant];
        }
        $roleCodes = array_keys(Auth::roles());
        foreach ($roles as $code => $mid) {
            if ((int) $mid && isset($valid[(int) $mid]) && in_array((string) $code, $roleCodes, true)) {
                $rows[] = ['role', (string) $code, (int) $mid];
            }
        }
        $userIds = array_flip(array_map('intval', array_column(App::db()->all('SELECT id FROM users WHERE tenant_id = {T}'), 'id')));
        foreach ($users as $uid => $mid) {
            if ((int) $mid && isset($valid[(int) $mid]) && isset($userIds[(int) $uid])) {
                $rows[] = ['user', (string) (int) $uid, (int) $mid];
            }
        }
        $db = App::db();
        $db->tx(function () use ($db, $rows): void {
            $db->run('DELETE FROM mn_assign WHERE tenant_id = {T}');
            foreach ($rows as [$scope, $ref, $mid]) {
                $db->insert('mn_assign', ['scope' => $scope, 'ref' => $ref, 'menu_id' => $mid]);
            }
        });
        self::reset();
        return count($rows);
    }

    /** Ποιο μενού ισχύει για τον χρήστη και από πού: [id ή null, 'user' | 'role' | 'tenant' | 'default']. */
    public static function resolve(array $u): array
    {
        $a = self::assignments();
        foreach ([['user', $a['user'][(int) $u['id']] ?? null], ['role', $a['role'][(string) $u['role']] ?? null], ['tenant', $a['tenant']]] as [$via, $mid]) {
            if ($mid && self::find($mid)) {
                return [$mid, $via];
            }
        }
        return [null, 'default'];
    }

    /** Για τον menu_provider: το μενού του χρήστη ή null (προεπιλογή εφαρμογής). */
    public static function forUser(array $u): ?array
    {
        [$mid] = self::resolve($u);
        $m = $mid ? self::find($mid) : null;
        return $m ? ['side' => $m['side'], 'foot' => $m['foot'], 'opts' => $m['opts'], 'name' => $m['name'], 'id' => $m['id']] : null;
    }

    /** Πόσοι χρήστες / ρόλοι βλέπουν κάθε μενού. @return array<int, array{users:int, roles:list<string>, tenant:bool}> */
    public static function usage(): array
    {
        $a = self::assignments();
        $out = [];
        foreach (App::db()->all('SELECT id, role FROM users WHERE tenant_id = {T} AND active = 1') as $u) {
            [$mid] = self::resolve($u);
            if ($mid) {
                $out[$mid]['users'] = ($out[$mid]['users'] ?? 0) + 1;
            }
        }
        foreach ($a['role'] as $code => $mid) {
            $out[$mid]['roles'][] = $code;
        }
        if ($a['tenant']) {
            $out[$a['tenant']]['tenant'] = true;
        }
        foreach ($out as $k => $v) {
            $out[$k] = ['users' => (int) ($v['users'] ?? 0), 'roles' => $v['roles'] ?? [], 'tenant' => !empty($v['tenant'])];
        }
        return $out;
    }

    // ------------------------------------------------------------ ιστορικό

    public static function versions(int $id): array
    {
        return App::db()->all('SELECT v.id, v.name, v.created_at, v.note, u.name AS user_name FROM mn_versions v LEFT JOIN users u ON u.id = v.user_id AND u.tenant_id = {T}
            WHERE v.tenant_id = {T} AND v.menu_id = ? ORDER BY v.id DESC', [$id]);
    }

    public static function version(int $id, int $vid): ?array
    {
        $r = App::db()->one('SELECT * FROM mn_versions WHERE tenant_id = {T} AND menu_id = ? AND id = ?', [$id, $vid]);
        if (!$r) {
            return null;
        }
        $r['id'] = $id;
        return self::decode($r);
    }

    // ------------------------------------------------------------ πρότυπα

    /** @return array<string, array{0:string, 1:string, 2:string}> κλειδί → [όνομα, περιγραφή, icon] */
    public const TEMPLATES = [
        'default' => ['Προεπιλογή εφαρμογής', 'Το μενού της εφαρμογής, με υπο-ομάδες στη Ροή εργασίας. Καλή αφετηρία για αλλαγές.', 'menu'],
        'picker' => ['Picker', 'Συλλογή, ελλείψεις, απογραφή, παραλαβή. Κάτω μπάρα με τα 4 πιο συχνά.', 'scan'],
        'packer' => ['Συσκευασία & αποστολή', 'Εκτέλεση, αποδέσμευση, αποστολές, ετικέτες, αντικαταβολές.', 'truck'],
        'manager' => ['Υπεύθυνος', 'Όλα, με την καθημερινή δουλειά πρώτη και τα υπόλοιπα σε ομάδες.', 'activity'],
        'flat' => ['Χωρίς ομάδες', 'Όλες οι σελίδες σε μία λίστα, με διαχωριστικά ανά περιοχή.', 'columns'],
        'blank' => ['Κενό', 'Μόνο το Dashboard. Χτίστε το από την αρχή.', 'plus'],
    ];

    /** @return array{0:array,1:?array} [πλαϊνό, footer] */
    public static function template(string $key): array
    {
        $n = 0;
        $it = static function (string $k) use (&$n): array {
            return ['t' => 'item', 'id' => 'n' . (++$n) . '_' . $k, 'key' => $k];
        };
        $g = static function (string $label, array $items, ?string $icon = null, bool $closed = false) use (&$n): array {
            return ['t' => 'group', 'id' => 'g' . (++$n), 'label' => $label, 'icon' => $icon, 'closed' => $closed, 'items' => $items];
        };
        $list = static fn(array $keys): array => array_map($it, $keys);
        return match ($key) {
            'picker' => [[
                $it('dashboard'),
                $g('Συλλογή', $list(['picking', 'issues', 'counts', 'receive'])),
                $g('Αποθήκη', $list(['stock', 'stores', 'replenish']), null, true),
                $g('Εγώ', $list(['team'])),
            ], $list(['picking', 'issues', 'counts', 'receive'])],
            'packer' => [[
                $it('dashboard'),
                $g('Αποστολή', $list(['execute', 'unbatch', 'shipments', 'labels', 'cod'])),
                $g('Παραγγελίες', $list(['orders', 'issues', 'stock'])),
                $g('Εγώ', $list(['team'])),
            ], $list(['execute', 'orders', 'shipments', 'labels'])],
            'manager' => [[
                $it('dashboard'),
                $g('Σήμερα', $list(['orders', 'picking', 'execute', 'issues'])),
                $g('Αποθήκη', [...$list(['stock', 'stores', 'replenish', 'receive', 'counts']), ['t' => 'sep', 'id' => 's' . (++$n)], ...$list(['labels'])], null, true),
                $g('Αποστολές', $list(['shipments', 'cod']), null, true),
                $g('Ομάδα', $list(['team', 'unbatch']), null, true),
                $g('Σύστημα', $list(['soft1', 'ai', 'settings'])),
                $g('Ασφάλεια', $list(['users', 'roles', 'sessions', 'audit', 'license', 'tenants']), null, true),
            ], $list(['dashboard', 'orders', 'execute', 'issues'])],
            'flat' => (static function () use ($it, &$n): array {
                $out = [];
                $area = null;
                foreach (Menu::catalog() as $k => $e) {
                    if ($area !== null && $e['area'] !== $area) {
                        $out[] = ['t' => 'sep', 'id' => 's' . (++$n)];
                    }
                    $area = $e['area'];
                    $out[] = $it($k);
                }
                return [$out, null];
            })(),
            'blank' => [[$it('dashboard')], null],
            default => [Menu::defaultSide(), null],
        };
    }

    // ------------------------------------------------------------ εισαγωγή / εξαγωγή / εταιρείες

    public static function export(int $id): ?array
    {
        $m = self::find($id);
        return $m ? ['format' => 'softify-menu', 'version' => 1, 'name' => $m['name'], 'side' => $m['side'], 'foot' => $m['foot'],
            'opts' => ['auto' => $m['opts']['auto'], 'foot_desktop' => $m['opts']['foot_desktop']]] : null;
    }

    /** @return int|string id νέου μενού ή μήνυμα σφάλματος */
    public static function import(string $json): int|string
    {
        $d = json_decode($json, true);
        if (!is_array($d) || ($d['format'] ?? '') !== 'softify-menu' || !isset($d['side']) || !is_array($d['side'])) {
            return 'Το αρχείο δεν είναι μενού του Menu builder (λείπει το «format»: «softify-menu»).';
        }
        $side = Menu::clean($d['side']);
        if (!$side) {
            return 'Το μενού του αρχείου είναι άδειο.';
        }
        return self::create(self::freeName((string) ($d['name'] ?? 'Εισαγωγή')), $side, isset($d['foot']) && is_array($d['foot']) ? $d['foot'] : null, (array) ($d['opts'] ?? []), 'Εισαγωγή από αρχείο');
    }

    /**
     * Αντιγραφή μενού σε άλλες εταιρείες (πάροχος). Με $asDefault γίνεται και μενού όλης της εταιρείας.
     * @return list<array{0:string,1:bool,2:string}> [εταιρεία, ok, μήνυμα]
     */
    public static function copyToTenants(int $id, array $tenantIds, bool $asDefault): array
    {
        $data = self::export($id);
        if (!$data) {
            return [];
        }
        $out = [];
        $here = Tenant::id();
        foreach (array_unique(array_map('intval', $tenantIds)) as $tid) {
            $t = Tenant::find($tid);
            if (!$t || $tid === $here) {
                continue;
            }
            try {
                $msg = Tenant::as($tid, static function () use ($data, $asDefault): string {
                    self::reset();
                    $new = self::create(self::freeName($data['name']), $data['side'], $data['foot'], $data['opts'], 'Αντιγραφή από άλλη εταιρεία');
                    if ($asDefault) {
                        $a = self::assignments();
                        self::setAssignments($new, $a['role'], $a['user']);
                    }
                    return $asDefault ? 'αντιγράφηκε, μενού όλης της εταιρείας' : 'αντιγράφηκε';
                });
                $out[] = [(string) $t['name'], true, $msg];
            } catch (\Throwable $e) {
                $out[] = [(string) $t['name'], false, $e->getMessage()];
            } finally {
                self::reset();
            }
        }
        return $out;
    }
}
