<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Μενού της εφαρμογής: κατάλογος σελίδων, προεπιλεγμένο δέντρο, απόδοση πλαϊνής μπάρας και footer.
 *
 * Δέντρο (JSON, ίδιο για την προεπιλογή και για τα μενού του Menu builder):
 *   ['t' => 'group', 'id' => …, 'label' => …, 'icon' => ?string, 'closed' => bool (αρχικά κλειστή), 'items' => [...]]
 *   ['t' => 'item',  'id' => …, 'key' => κλειδί καταλόγου, 'label' => ?δική ετικέτα, 'icon' => ?δικό εικονίδιο, 'count' => bool]
 *   ['t' => 'link',  'id' => …, 'label' => …, 'href' => /διαδρομή ή https://…, 'icon' => …, 'blank' => bool]
 *   ['t' => 'sep',   'id' => …]
 * Ομάδες έως 3 επίπεδα. Ό,τι δεν επιτρέπεται στον χρήστη (δικαίωμα, ανενεργό module) δεν εμφανίζεται· άδειες ομάδες κρύβονται.
 * Footer: λίστα από item / link (κάτω μπάρα στο τερματικό, εικονίδια στο κάτω μέρος της πλαϊνής μπάρας στο γραφείο).
 *
 * Ένα module με «menu_provider» (π.χ. Menu builder) μπορεί να δώσει δικό του μενού ανά χρήστη· αλλιώς ισχύει η προεπιλογή.
 */
final class Menu
{
    public const MAX_DEPTH = 3;
    public const MAX_NODES = 300;
    public const MAX_FOOT = 6;

    private static ?array $cat = null;
    private static ?array $counts = null;
    private static ?array $cur = null;

    public static function reset(): void
    {
        self::$cat = self::$counts = self::$cur = null;
    }

    /**
     * Όλες οι σελίδες που μπορούν να μπουν σε μενού.
     * @return array<string, array{href:string, icon:string, label:string, area:string, perm:mixed, module:?string, count:mixed}>
     */
    public static function catalog(): array
    {
        if (self::$cat !== null) {
            return self::$cat;
        }
        $F = 'Ροή εργασίας';
        $S = 'Σύστημα';
        $A = 'Ασφάλεια';
        $base = [
            'dashboard' => ['/dashboard', 'home', 'Dashboard', '', 'dashboard.view', null],
            'orders' => ['/orders', 'orders', 'Παραγγελίες', $F, 'orders.view', 'orders'],
            'picking' => ['/pick', 'scan', 'Picking', $F, 'picking.run', null],
            'execute' => ['/execute', 'play', 'Εκτέλεση', $F, 'execute.run', 'execute'],
            'unbatch' => ['/unbatch', 'undo', 'Αποδέσμευση παραγγελιών', $F, 'execute.run', null],
            'issues' => ['/issues', 'alert', 'Ελλείψεις', $F, 'stock.issues', 'issues'],
            'stock' => ['/stock', 'box', 'Απόθεμα', $F, 'orders.view', null],
            'stores' => ['/stock/stores', 'database', 'Απόθεμα ανά χώρο', $F, 'orders.view', null],
            'replenish' => ['/stock/replenish', 'download', 'Αναπλήρωση', $F, 'orders.view', null],
            'receive' => ['/receive', 'truck', 'Παραλαβή', $F, 'receive.run', 'receive'],
            'counts' => ['/counts', 'check', 'Απογραφή', $F, 'counts.run', 'counts'],
            'shipments' => ['/shipments', 'truck', 'Αποστολές', $F, 'shipments.view', 'shipments'],
            'cod' => ['/cod', 'euro', 'Αντικαταβολές', $F, 'cod.manage', null],
            'labels' => ['/labels', 'tag', 'Ετικέτες', $F, 'labels.print', null],
            'team' => ['/team', 'users', 'Παραγωγικότητα', $F, ['team.view', 'picking.run', 'execute.run'], null],
            'soft1' => ['/soft1', 'link', 'SoftOne', $S, 'soft1.monitor', 'soft1'],
            'ai' => ['/ai', 'sparkles', 'AI', $S, static fn(?array $p = null): bool => ai_on() || self::has('ai.audit', $p), null],
            'settings' => ['/settings', 'settings', 'Ρυθμίσεις', $S, 'settings.manage', null],
            'users' => ['/users', 'user', 'Χρήστες', $A, 'users.manage', null],
            'roles' => ['/roles', 'shield', 'Ρόλοι & δικαιώματα', $A, 'roles.manage', null],
            'sessions' => ['/sessions', 'monitor', 'Συνδέσεις', $A, 'sessions.manage', static fn(): ?int => can('sessions.manage') ? (Sessions::usage()['users'] ?: null) : null],
            'audit' => ['/audit', 'activity', 'Audit log', $A, 'audit.view', null],
            'license' => ['/license', 'key', 'Άδεια χρήσης', $A, static fn(?array $p = null): bool => self::has('license.manage', $p) || (Tenant::isSuper() && self::has('license.issue', $p)), null],
            'tenants' => ['/tenants', 'users', 'Εταιρείες', $A, static fn(?array $p = null): bool => Tenant::isSuper() && self::has('tenants.manage', $p), null],
        ];
        $owner = [];
        foreach (Modules::all() as $c => $m) {
            foreach ($m['nav'] as $k) {
                $owner[$k] ??= $c;
            }
        }
        $out = [];
        foreach ($base as $k => [$href, $ic, $label, $area, $perm, $cnt]) {
            $out[$k] = ['href' => $href, 'icon' => $ic, 'label' => $label, 'area' => $area, 'perm' => $perm, 'module' => $owner[$k] ?? null, 'count' => $cnt];
        }
        foreach (Modules::all() as $c => $m) {
            foreach ($m['menu'] as $it) {
                [$key, $href, $icon, $label] = array_values($it) + [null, null, 'box', ''];
                if (!is_string($key) || $key === '' || isset($out[$key])) {
                    continue;
                }
                $out[$key] = ['href' => (string) $href, 'icon' => (string) $icon, 'label' => (string) $label, 'area' => (string) ($it[5] ?? 'Ροή εργασίας'),
                    'perm' => $it[4] ?? null, 'module' => $c, 'count' => isset($it[6]) && is_callable($it[6]) ? $it[6] : null];
            }
        }
        return self::$cat = $out;
    }

    /** Η σελίδα επιτρέπεται; Με $perms (προεπισκόπηση ως ρόλος / χρήστης) ελέγχονται αυτά τα δικαιώματα αντί του συνδεδεμένου χρήστη. */
    public static function allowed(string $key, ?array $perms = null): bool
    {
        $e = self::catalog()[$key] ?? null;
        if ($e === null || ($e['module'] !== null && !Modules::on($e['module'])) || !Modules::navAllowed($key)) {
            return false;
        }
        $p = $e['perm'];
        if ($p === null) {
            return true;
        }
        if ($p instanceof \Closure || (is_callable($p) && !is_string($p))) {
            return (bool) $p($perms);   // ειδικός έλεγχος: παίρνει τα δικαιώματα της προεπισκόπησης (null = συνδεδεμένος χρήστης)
        }
        foreach ((array) $p as $one) {
            if (self::has((string) $one, $perms)) {
                return true;
            }
        }
        return false;
    }

    /** Δικαίωμα: του συνδεδεμένου χρήστη ή (προεπισκόπηση) της λίστας $perms. */
    public static function has(string $perm, ?array $perms = null): bool
    {
        return $perms === null ? can($perm) : ((in_array('*', $perms, true) || in_array($perm, $perms, true)) && Modules::permAllowed($perm));
    }

    /** Μετρητής σελίδας (ίδιος με τη ζωντανή ενημέρωση). */
    public static function count(string $key): ?int
    {
        $e = self::catalog()[$key] ?? null;
        if ($e === null || $e['count'] === null) {
            return null;
        }
        try {
            if (is_callable($e['count']) && !is_string($e['count'])) {
                return ($e['count'])() ?: null;
            }
            self::$counts ??= \App\Services\Live::counts();
            return (int) (self::$counts[$e['count']] ?? 0) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------ προεπιλογή

    /** Προεπιλεγμένο πλαϊνό μενού: η «Ροή εργασίας» με υπο-ομάδες για τα λιγότερο συχνά. */
    public static function defaultSide(): array
    {
        $it = static fn(string $k): array => ['t' => 'item', 'id' => 'd:' . $k, 'key' => $k];
        $mods = static function (string $area): array {
            $out = [];
            foreach (Menu::catalog() as $k => $e) {
                if ($e['module'] !== null && $e['area'] === $area && !in_array($k, self::BASE_KEYS, true)) {
                    $out[] = ['t' => 'item', 'id' => 'd:' . $k, 'key' => $k];
                }
            }
            return $out;
        };
        $F = 'Ροή εργασίας';
        return [
            $it('dashboard'),
            ['t' => 'group', 'id' => $F, 'label' => $F, 'items' => array_merge(
                [$it('orders'), $it('picking'), $it('execute'), $it('issues')],
                [
                    ['t' => 'group', 'id' => $F . '/Αποθήκη', 'label' => 'Αποθήκη', 'icon' => 'box', 'closed' => true,
                        'items' => [$it('stock'), $it('stores'), $it('replenish'), $it('receive'), $it('counts')]],
                    ['t' => 'group', 'id' => $F . '/Αποστολές', 'label' => 'Αποστολές & ετικέτες', 'icon' => 'truck', 'closed' => true,
                        'items' => [$it('shipments'), $it('cod'), $it('labels')]],
                    ['t' => 'group', 'id' => $F . '/Εργαλεία', 'label' => 'Εργαλεία', 'icon' => 'sliders', 'closed' => true,
                        'items' => [$it('unbatch'), $it('team')]],
                ],
                $mods($F),
            )],
            ['t' => 'group', 'id' => 'Σύστημα', 'label' => 'Σύστημα', 'items' => array_merge([$it('soft1'), $it('ai'), $it('settings')], $mods('Σύστημα'))],
            ['t' => 'group', 'id' => 'Ασφάλεια', 'label' => 'Ασφάλεια', 'items' => array_merge(
                [$it('users'), $it('roles'), $it('sessions'), $it('audit'), $it('license'), $it('tenants')], $mods('Ασφάλεια'))],
        ];
    }

    private const BASE_KEYS = ['dashboard', 'orders', 'picking', 'execute', 'unbatch', 'issues', 'stock', 'stores', 'replenish', 'receive', 'counts', 'shipments',
        'cod', 'labels', 'team', 'soft1', 'ai', 'settings', 'users', 'roles', 'sessions', 'audit', 'license', 'tenants'];

    /** Προεπιλεγμένο footer (κάτω μπάρα τερματικού): τα πρώτα 3 που επιτρέπονται. */
    public static function defaultFoot(): array
    {
        return array_map(static fn($k) => ['t' => 'item', 'id' => 'f:' . $k, 'key' => $k], ['picking', 'counts', 'issues', 'receive', 'execute', 'orders', 'dashboard']);
    }

    // ------------------------------------------------------------ τρέχον μενού

    /** Το μενού του συνδεδεμένου χρήστη: από module (π.χ. Menu builder) ή η προεπιλογή. */
    public static function current(): array
    {
        if (self::$cur !== null) {
            return self::$cur;
        }
        $u = Auth::user();
        if ($u) {
            foreach (Modules::all() as $c => $m) {
                if (!$m['menu_provider'] || !Modules::on($c)) {
                    continue;
                }
                try {
                    $r = ($m['menu_provider'])($u);
                } catch (\Throwable $e) {
                    error_log('menu_provider ' . $c . ': ' . $e->getMessage());
                    $r = null;
                }
                if (is_array($r) && isset($r['side']) && is_array($r['side'])) {
                    return self::$cur = [
                        'side' => self::clean($r['side']),
                        'foot' => isset($r['foot']) && is_array($r['foot']) ? self::cleanFoot($r['foot']) : null,
                        'opts' => (array) ($r['opts'] ?? []),
                        'name' => $r['name'] ?? null,
                    ];
                }
            }
        }
        return self::$cur = ['side' => self::defaultSide(), 'foot' => null, 'opts' => [], 'name' => null];
    }

    // ------------------------------------------------------------ έλεγχος δέντρου

    /** Καθαρισμός δέντρου από χρήστη / βάση: γνωστοί τύποι, όρια, ασφαλή href. */
    public static function clean(array $nodes, int $depth = 0, ?int &$n = null): array
    {
        $n ??= 0;
        $out = [];
        foreach ($nodes as $x) {
            if (!is_array($x) || ++$n > self::MAX_NODES) {
                continue;
            }
            $t = (string) ($x['t'] ?? '');
            $id = self::cleanId($x['id'] ?? null) ?? ('n' . $n);
            $label = isset($x['label']) ? mb_substr(trim((string) $x['label']), 0, 60) : null;
            $icon = isset($x['icon']) && is_string($x['icon']) && Icons::has($x['icon']) ? $x['icon'] : null;
            if ($t === 'group') {
                if ($depth >= self::MAX_DEPTH) {
                    continue;
                }
                $out[] = ['t' => 'group', 'id' => $id, 'label' => $label ?? '', 'icon' => $icon, 'closed' => !empty($x['closed']),
                    'items' => self::clean((array) ($x['items'] ?? []), $depth + 1, $n)];
            } elseif ($t === 'item') {
                $key = (string) ($x['key'] ?? '');
                if ($key === '' || !preg_match('/^[a-z0-9_.-]{1,40}$/', $key)) {
                    continue;
                }
                $out[] = ['t' => 'item', 'id' => $id, 'key' => $key, 'label' => $label !== '' ? $label : null, 'icon' => $icon, 'count' => !array_key_exists('count', $x) || !empty($x['count'])];
            } elseif ($t === 'link') {
                $href = self::cleanHref((string) ($x['href'] ?? ''));
                if ($href === null) {
                    continue;
                }
                $out[] = ['t' => 'link', 'id' => $id, 'label' => $label !== null && $label !== '' ? $label : $href, 'href' => $href, 'icon' => $icon ?? 'link', 'blank' => !empty($x['blank'])];
            } elseif ($t === 'sep') {
                $out[] = ['t' => 'sep', 'id' => $id];
            }
        }
        return $out;
    }

    /** Footer: μόνο σελίδες και σύνδεσμοι, έως MAX_FOOT. */
    public static function cleanFoot(array $nodes): array
    {
        $flat = array_values(array_filter(self::clean($nodes, self::MAX_DEPTH), static fn($x) => $x['t'] === 'item' || $x['t'] === 'link'));
        return array_slice($flat, 0, self::MAX_FOOT);
    }

    public static function cleanHref(string $h): ?string
    {
        $h = trim($h);
        if ($h === '' || mb_strlen($h) > 500 || preg_match('/[\x00-\x1f\s<>"\\\\]/', $h)) {
            return null;
        }
        if (preg_match('#^/(?!/)#', $h) || preg_match('#^https?://[^/\s]+#i', $h) || preg_match('#^(mailto|tel):[^\s]+$#i', $h)) {
            return $h;
        }
        return null;
    }

    private static function cleanId(mixed $id): ?string
    {
        if (!is_string($id) && !is_int($id)) {
            return null;
        }
        $id = trim((string) $id);
        return $id === '' ? null : mb_substr($id, 0, 80);
    }

    /** Κλειδιά καταλόγου που χρησιμοποιούνται στο δέντρο. @return list<string> */
    public static function keys(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $x) {
            if (($x['t'] ?? '') === 'item') {
                $out[] = (string) $x['key'];
            } elseif (($x['t'] ?? '') === 'group') {
                array_push($out, ...self::keys((array) ($x['items'] ?? [])));
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ ορατό δέντρο

    /**
     * Το δέντρο όπως θα το δει ο χρήστης: χωρίς ό,τι δεν επιτρέπεται, χωρίς άδειες ομάδες και περιττά διαχωριστικά,
     * με τις νέες σελίδες (που δεν υπήρχαν όταν φτιάχτηκε το μενού) στο τέλος, αν το ζητά το μενού.
     */
    public static function visible(array $side, array $opts = [], ?array $perms = null): array
    {
        $side = self::clean($side);
        $tree = self::filter($side, $perms);
        if (!empty($opts['auto']) && isset($opts['known']) && is_array($opts['known'])) {
            $used = array_flip(self::keys($side));
            $known = array_flip(array_map('strval', $opts['known']));
            foreach (self::catalog() as $k => $e) {
                if (isset($used[$k]) || isset($known[$k]) || !self::allowed($k, $perms)) {
                    continue;
                }
                $node = ['t' => 'item', 'id' => 'auto:' . $k, 'key' => $k, 'label' => null, 'icon' => null, 'count' => true];
                $placed = false;
                foreach ($tree as $i => $g) {
                    if ($g['t'] === 'group' && $e['area'] !== '' && ($g['label'] === $e['area'] || $g['id'] === $e['area'])) {
                        $tree[$i]['items'][] = $node;
                        $placed = true;
                        break;
                    }
                }
                if (!$placed) {
                    $tree[] = $node;
                }
            }
        }
        return $tree;
    }

    private static function filter(array $nodes, ?array $perms): array
    {
        $out = [];
        foreach ($nodes as $x) {
            if ($x['t'] === 'item' && !self::allowed($x['key'], $perms)) {
                continue;
            }
            if ($x['t'] === 'group') {
                $x['items'] = self::filter($x['items'], $perms);
                if (!array_filter($x['items'], static fn($c) => $c['t'] !== 'sep')) {
                    continue;
                }
            }
            if ($x['t'] === 'sep' && (!$out || end($out)['t'] === 'sep')) {
                continue;
            }
            $out[] = $x;
        }
        while ($out && end($out)['t'] === 'sep') {
            array_pop($out);
        }
        return $out;
    }

    // ------------------------------------------------------------ απόδοση

    /**
     * HTML της πλαϊνής μπάρας (μέσα στο <nav class="nav">).
     * @param ?array $perms προεπισκόπηση με αυτά τα δικαιώματα (χωρίς προτιμήσεις χρήστη)
     */
    public static function renderSide(array $side, string $nav, array $opts = [], ?array $perms = null, string $path = ''): string
    {
        $tree = self::visible($side, $opts, $perms);
        $preview = $perms !== null;
        $closedPref = $preview ? [] : (array) Auth::pref('nav.closed', []);
        $openPref = $preview ? [] : (array) Auth::pref('nav.open', []);
        // στοιχεία πρώτου επιπέδου χωρίς ομάδα: σε ομάδα χωρίς τίτλο, για ίδια εμφάνιση με τις υπόλοιπες
        $blocks = [];
        foreach ($tree as $x) {
            if ($x['t'] === 'group') {
                $blocks[] = $x;
            } elseif ($blocks && end($blocks)['id'] === '__loose' . count($blocks)) {
                $blocks[count($blocks) - 1]['items'][] = $x;
            } else {
                $blocks[] = ['t' => 'group', 'id' => '__loose' . (count($blocks) + 1), 'label' => '', 'icon' => null, 'closed' => false, 'items' => [$x]];
            }
        }
        $h = '';
        foreach ($blocks as $g) {
            $h .= self::group($g, 0, $nav, $path, $closedPref, $openPref, $preview);
        }
        return $h;
    }

    private static function group(array $g, int $depth, string $nav, string $path, array $closedPref, array $openPref, bool $preview): string
    {
        $inner = '';
        foreach ($g['items'] as $x) {
            $inner .= match ($x['t']) {
                'group' => self::group($x, $depth + 1, $nav, $path, $closedPref, $openPref, $preview),
                'sep' => '<hr class="nav-sep">',
                default => self::link($x, $nav, $path, $preview),
            };
        }
        $titled = $g['label'] !== '';
        $hasOn = str_contains($inner, ' class="on"');
        $closed = $titled && !$hasOn && (in_array($g['id'], $closedPref, true) || (!empty($g['closed']) && !in_array($g['id'], $openPref, true)));
        $sum = $titled ? self::sum($g, $preview) : 0;
        if ($closed) {
            $inner = str_replace('<a href=', '<a tabindex="-1" href=', $inner);
        }
        $attrs = $titled ? ' data-nav-g="' . e($g['id']) . '"' . (!empty($g['closed']) ? ' data-def-closed="1"' : '') : '';
        $cls = 'nav-g' . ($depth > 0 ? ' nav-sub' : '') . ($closed ? ' closed' : '') . ($hasOn ? ' has-on' : '');
        $head = '';
        if ($titled) {
            $sumH = $sum ? '<span class="nav-sum">' . $sum . '</span>' : '';
            $head = $depth > 0
                ? '<button type="button" class="nav-sl" data-nav-toggle aria-expanded="' . ($closed ? 'false' : 'true') . '">' . icon($g['icon'] ?? 'menu') . '<span>' . e($g['label']) . '</span>' . $sumH . '<i class="nav-chev">' . icon('chevron', 14) . '</i></button>'
                : '<button type="button" class="nav-l" data-nav-toggle aria-expanded="' . ($closed ? 'false' : 'true') . '">' . ($g['icon'] ? '<i class="nav-gic">' . icon($g['icon'], 13) . '</i>' : '') . '<span>' . e($g['label']) . '</span>' . $sumH . icon('chevron', 14) . '</button>';
        }
        return '<div class="' . $cls . '"' . $attrs . '>' . $head . '<div class="nav-gi"><div' . ($depth > 0 ? ' class="nav-sub-in"' : '') . '>' . $inner . '</div></div></div>';
    }

    private static function sum(array $g, bool $preview): int
    {
        $s = 0;
        foreach ($g['items'] as $x) {
            if ($x['t'] === 'group') {
                $s += self::sum($x, $preview);
            } elseif ($x['t'] === 'item' && $x['count']) {
                $s += (int) self::count($x['key']);
            }
        }
        return $s;
    }

    private static function link(array $x, string $nav, string $path, bool $preview): string
    {
        if ($x['t'] === 'link') {
            $on = $path !== '' && $x['href'] === $path;
            $ext = $x['blank'] ? ' target="_blank" rel="noopener"' : '';
            return '<a href="' . e($x['href']) . '" data-nav="lnk-' . e($x['id']) . '"' . ($on ? ' class="on"' : ' class=""') . $ext . '>' . icon($x['icon'] ?? 'link') . '<span>' . e($x['label']) . '</span>'
                . ($x['blank'] ? '<i class="nav-ext">' . icon('arrow-r', 12) . '</i>' : '') . '</a>';
        }
        $e = self::catalog()[$x['key']];
        $cnt = $x['count'] ? self::count($x['key']) : null;
        return '<a href="' . e($e['href']) . '" data-nav="' . e($x['key']) . '" class="' . ($nav === $x['key'] ? 'on' : '') . '">' . icon($x['icon'] ?? $e['icon']) . '<span>' . e($x['label'] ?? $e['label']) . '</span>'
            . ($cnt ? '<span class="pill num">' . $cnt . '</span>' : '') . '</a>';
    }

    /**
     * Footer για απόδοση: [κλειδί, href, icon, ετικέτα, μετρητής, νέα καρτέλα].
     * @return list<array{0:string,1:string,2:string,3:string,4:?int,5:bool}>
     */
    public static function footItems(?array $foot, ?array $perms = null): array
    {
        $custom = $foot !== null;
        $out = [];
        foreach (self::clean($foot ?? self::defaultFoot(), self::MAX_DEPTH) as $x) {
            if ($x['t'] === 'link') {
                $out[] = ['lnk-' . $x['id'], (string) $x['href'], (string) ($x['icon'] ?? 'link'), (string) $x['label'], null, (bool) $x['blank']];
            } elseif ($x['t'] === 'item' && self::allowed($x['key'], $perms)) {
                $e = self::catalog()[$x['key']];
                $label = $x['label'] ?? ($x['key'] === 'dashboard' && !$custom ? 'Αρχική' : $e['label']);
                $out[] = [$x['key'], $e['href'], (string) ($x['icon'] ?? $e['icon']), (string) $label, ($x['count'] ?? true) ? self::count($x['key']) : null, false];
            }
        }
        return array_slice($out, 0, $custom ? self::MAX_FOOT : 3);
    }

    /** Για τον Menu builder: ο κατάλογος χωρίς closures. */
    public static function catalogClient(): array
    {
        $mods = Modules::all();
        $out = [];
        foreach (self::catalog() as $k => $e) {
            $perm = $e['perm'];
            $out[$k] = [
                'label' => $e['label'], 'icon' => $e['icon'], 'href' => $e['href'], 'area' => $e['area'] !== '' ? $e['area'] : 'Γενικά',
                'module' => $e['module'], 'moduleName' => $e['module'] ? ($mods[$e['module']]['name'] ?? $e['module']) : null,
                'moduleOn' => $e['module'] === null || Modules::on($e['module']),
                'perm' => is_string($perm) ? $perm : (is_array($perm) ? implode(' ή ', $perm) : ($perm === null ? '' : 'ειδικός έλεγχος')),
                'count' => $e['count'] !== null,
            ];
        }
        return $out;
    }
}
