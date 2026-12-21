<?php
declare(strict_types=1);

namespace Modules\Orderedit;

use App\Core\App;
use App\Core\Auth;
use App\Core\Settings;

/**
 * Κατάλογος πεδίων που επεξεργάζονται, δικαιώματα ανά πεδίο (ρόλος × πεδίο, με εξαιρέσεις ανά χρήστη),
 * κανόνες κατάστασης παραγγελίας και έλεγχος τιμών. Ρυθμίσεις στο settings «orderedit».
 *
 * Επίπεδα: none (δεν φαίνεται) · view (φαίνεται κλειδωμένο) · approve (αλλάζει με έγκριση) · edit (αλλάζει αμέσως).
 * Καταστάσεις: open (εκκρεμεί) · batched (σε picking) · packed (συσκευάστηκε ή έχει voucher). Εκτελεσμένες / κλειστές: ποτέ.
 */
final class Fields
{
    public const LEVELS = ['none' => '—', 'view' => 'Προβολή', 'approve' => 'Με έγκριση', 'edit' => 'Αλλαγή'];
    public const STATES = ['open' => 'Εκκρεμεί', 'batched' => 'Σε picking', 'packed' => 'Συσκευάστηκε / voucher'];
    public const TYPES = ['text' => 'Κείμενο', 'textarea' => 'Κείμενο πολλών γραμμών', 'number' => 'Αριθμός', 'money' => 'Ποσό',
        'date' => 'Ημερομηνία', 'select' => 'Λίστα επιλογών', 'bool' => 'Ναι / Όχι', 'phone' => 'Τηλέφωνο', 'email' => 'Email', 'zip' => 'ΤΚ'];
    /** Πεδία γραμμών: ειδική επεξεργασία, όχι τιμή κεφαλίδας */
    public const LINE = ['line_qty', 'line_variant'];

    /**
     * Ενσωματωμένα πεδία: ετικέτα, ομάδα, τύπος, στήλη orders, προεπιλεγμένο πεδίο SoftOne (τυπικό setData), όριο, υποχρεωτικό,
     * καταστάσεις όπου επιτρέπεται εξ ορισμού.
     */
    public const BUILTIN = [
        'customer_name' => ['label' => 'Επωνυμία πελάτη', 'group' => 'Πελάτης', 'type' => 'text', 'col' => 'customer_name', 'path' => '', 'max' => 200, 'req' => true, 'states' => ['open', 'batched']],
        'phone' => ['label' => 'Τηλέφωνο', 'group' => 'Πελάτης', 'type' => 'phone', 'col' => 'phone', 'path' => '', 'max' => 40, 'states' => ['open', 'batched', 'packed']],
        'email' => ['label' => 'Email', 'group' => 'Πελάτης', 'type' => 'email', 'col' => 'email', 'path' => '', 'max' => 150, 'states' => ['open', 'batched', 'packed']],
        'ship_address' => ['label' => 'Διεύθυνση αποστολής', 'group' => 'Αποστολή', 'type' => 'text', 'col' => 'ship_address', 'path' => 'MTRDOC.SHIPPINGADDR', 'max' => 200, 'req' => true, 'states' => ['open', 'batched']],
        'ship_zip' => ['label' => 'ΤΚ', 'group' => 'Αποστολή', 'type' => 'zip', 'col' => 'ship_zip', 'path' => 'MTRDOC.SHPZIP', 'max' => 10, 'states' => ['open', 'batched']],
        'ship_city' => ['label' => 'Πόλη', 'group' => 'Αποστολή', 'type' => 'text', 'col' => 'ship_city', 'path' => 'MTRDOC.SHPCITY', 'max' => 80, 'states' => ['open', 'batched']],
        'courier' => ['label' => 'Μεταφορέας / τρόπος αποστολής', 'group' => 'Αποστολή', 'type' => 'carrier', 'col' => 'courier_code', 'path' => 'SALDOC.SHIPMENT', 'max' => 30, 'states' => ['open', 'batched']],
        'locker_id' => ['label' => 'Locker', 'group' => 'Αποστολή', 'type' => 'text', 'col' => 'locker_id', 'path' => '', 'max' => 40, 'states' => ['open', 'batched']],
        'cod_amount' => ['label' => 'Ποσό αντικαταβολής', 'group' => 'Πληρωμή', 'type' => 'money', 'col' => 'cod_amount', 'path' => '', 'max' => 20, 'reason' => true, 'states' => ['open', 'batched']],
        'comments' => ['label' => 'Σχόλια', 'group' => 'Σχόλια', 'type' => 'textarea', 'col' => 'comments', 'path' => 'SALDOC.COMMENTS', 'max' => 1000, 'states' => ['open', 'batched', 'packed']],
        'line_qty' => ['label' => 'Ποσότητα γραμμής (μείωση / αφαίρεση)', 'group' => 'Είδη', 'type' => 'line', 'col' => null, 'path' => 'ITELINES.QTY1', 'states' => ['open']],
        'line_variant' => ['label' => 'Μέγεθος / χρώμα γραμμής', 'group' => 'Είδη', 'type' => 'line', 'col' => null, 'path' => 'ITELINES.MTRL', 'states' => ['open']],
    ];

    /** Προεπιλεγμένος πίνακας ανά ρόλο (ο Διαχειριστής αλλάζει πάντα όλα). */
    public const DEFAULT_ROLES = [
        'supervisor' => ['*' => 'edit'],
        'packer' => ['phone' => 'edit', 'email' => 'edit', 'comments' => 'edit', 'ship_address' => 'approve', 'ship_zip' => 'approve', 'ship_city' => 'approve',
            'courier' => 'view', 'locker_id' => 'view', 'customer_name' => 'view', 'cod_amount' => 'view', 'line_qty' => 'view', 'line_variant' => 'view'],
        'picker' => ['*' => 'view'],
    ];

    private static ?array $cfg = null;

    public static function config(): array
    {
        if (self::$cfg === null) {
            $c = Settings::get('orderedit');
            self::$cfg = (is_array($c) ? $c : []) + ['fields' => [], 'custom' => [], 'roles' => null, 'users' => [], 'object' => 'SALDOC', 'self_approve' => false, 'local' => 'erp'];
        }
        return self::$cfg;
    }

    public static function reset(): void
    {
        self::$cfg = null;
    }

    public static function save(array $cfg): void
    {
        Settings::set('orderedit', $cfg);
        // Τα custom πεδία που έρχονται από τον συγχρονισμό κρατιούνται στη στήλη orders.extra
        $keys = [];
        foreach ((array) ($cfg['custom'] ?? []) as $f) {
            if (($f['sync'] ?? '') !== '') {
                $keys[] = (string) $f['sync'];
            }
        }
        $old = Settings::get('sync.extra_keys');
        if (array_values(array_unique($keys)) !== (is_array($old) ? $old : [])) {
            Settings::set('sync.extra_keys', array_values(array_unique($keys)));
        }
        self::reset();
    }

    /** Πότε αλλάζουν τα τοπικά δεδομένα της εφαρμογής. */
    public const LOCAL = [
        'erp' => ['Μόνο όταν περάσει στο SoftOne', 'Η εφαρμογή αλλάζει μόνο αφού το SoftOne δεχτεί την αλλαγή (προεπιλογή).'],
        'fallback' => ['Και τοπικά, αν αποτύχει το SoftOne', 'Στέλνεται στο SoftOne· αν δεν περάσει, η εφαρμογή ενημερώνεται τοπικά και η αποστολή μένει για επίλυση.'],
        'local' => ['Μόνο τοπικά (χωρίς SoftOne)', 'Δεν στέλνεται τίποτα στο SoftOne· αλλάζει μόνο η εφαρμογή.'],
    ];

    public static function localMode(): string
    {
        $m = (string) (self::config()['local'] ?? 'erp');
        return isset(self::LOCAL[$m]) ? $m : 'erp';
    }

    /** Αντικείμενο SoftOne της παραγγελίας (SALDOC). */
    public static function object(): string
    {
        $o = strtoupper(trim((string) (self::config()['object'] ?? 'SALDOC')));
        return preg_match('/^[A-Z][A-Z0-9_]{1,30}$/', $o) ? $o : 'SALDOC';
    }

    public static function custom(): bool
    {
        return App::config('soft1.api') !== 'standard';
    }

    /**
     * Όλα τα πεδία με τις ρυθμίσεις τους (ενσωματωμένα + custom).
     * @return array<string, array{key:string,label:string,group:string,type:string,col:?string,path:string,max:int,req:bool,reason:bool,on:bool,states:list<string>,options:list<string>,sync:string,pattern:string,hint:string,min:?float,maxv:?float,custom:bool,line:bool}>
     */
    public static function all(): array
    {
        $cfg = self::config();
        $out = [];
        foreach (self::BUILTIN as $k => $d) {
            $s = (array) ($cfg['fields'][$k] ?? []);
            $out[$k] = self::norm($k, $s + $d + ['custom' => false]);
        }
        foreach ((array) $cfg['custom'] as $k => $d) {
            if (preg_match('/^x_[a-z0-9_]{1,30}$/', (string) $k)) {
                $out[$k] = self::norm((string) $k, (array) $d + ['group' => 'Πρόσθετα', 'col' => null, 'custom' => true]);
            }
        }
        return $out;
    }

    private static function norm(string $k, array $d): array
    {
        $type = (string) ($d['type'] ?? 'text');
        $opts = $d['options'] ?? [];
        if (is_string($opts)) {
            $opts = preg_split('/\R|;/u', $opts) ?: [];
        }
        return [
            'key' => $k, 'label' => trim((string) ($d['label'] ?? $k)) ?: $k, 'group' => (string) ($d['group'] ?? 'Πρόσθετα'), 'type' => $type,
            'col' => $d['col'] ?? null, 'path' => strtoupper(trim((string) ($d['path'] ?? ''))), 'max' => max(1, min(4000, (int) ($d['max'] ?? 200))),
            'req' => (bool) ($d['req'] ?? false), 'reason' => (bool) ($d['reason'] ?? false), 'on' => (bool) ($d['on'] ?? true),
            'states' => array_values(array_intersect(array_keys(self::STATES), (array) ($d['states'] ?? ['open', 'batched']))),
            'options' => array_values(array_filter(array_map(static fn($v) => trim((string) $v), (array) $opts), static fn($v) => $v !== '')),
            'sync' => trim((string) ($d['sync'] ?? '')), 'pattern' => (string) ($d['pattern'] ?? ''), 'hint' => (string) ($d['hint'] ?? ''),
            'min' => isset($d['min']) && $d['min'] !== '' ? (float) $d['min'] : null, 'maxv' => isset($d['maxv']) && $d['maxv'] !== '' ? (float) $d['maxv'] : null,
            'custom' => (bool) ($d['custom'] ?? false), 'line' => $type === 'line',
        ];
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** Μπορεί να σταλεί στο SoftOne; Στο τυπικό setData χρειάζεται πεδίο SoftOne· η custom υπηρεσία παίρνει το κλειδί του πεδίου. */
    public static function sendable(array $f): bool
    {
        return self::custom() || $f['line'] || preg_match('/^[A-Z][A-Z0-9_]*\.[A-Z][A-Z0-9_]*$/', $f['path']);
    }

    // ---------------------------------------------------------------- δικαιώματα

    /** Πίνακας ρόλων: ρόλος → πεδίο → επίπεδο (αποθηκευμένος ή ο προεπιλεγμένος). */
    public static function roleMatrix(): array
    {
        $saved = self::config()['roles'];
        $out = [];
        foreach (App::db()->all('SELECT code FROM roles WHERE tenant_id = {T} ORDER BY code') as $r) {
            $role = (string) $r['code'];
            foreach (self::all() as $k => $f) {
                $out[$role][$k] = $role === 'admin' ? 'edit' : self::lvl(is_array($saved) ? ($saved[$role][$k] ?? 'none') : (self::DEFAULT_ROLES[$role][$k] ?? self::DEFAULT_ROLES[$role]['*'] ?? 'none'));
            }
        }
        return $out;
    }

    private static function lvl(mixed $v): string
    {
        return isset(self::LEVELS[$v]) ? (string) $v : 'none';
    }

    /** Επίπεδο του χρήστη σε ένα πεδίο: εξαίρεση χρήστη > ρόλος. Χωρίς δικαίωμα orderedit.use: το πολύ προβολή. */
    public static function level(string $field, ?array $user = null): string
    {
        $user ??= Auth::user();
        if (!$user) {
            return 'none';
        }
        $f = self::get($field);
        if (!$f || !$f['on']) {
            return 'none';
        }
        $role = (string) ($user['role'] ?? '');
        $u = (array) (self::config()['users'][(string) $user['id']] ?? []);
        $l = isset($u[$field]) && isset(self::LEVELS[$u[$field]]) ? (string) $u[$field] : (self::roleMatrix()[$role][$field] ?? 'none');
        if ($role === 'admin') {
            $l = 'edit';
        }
        $isMe = (int) $user['id'] === (int) Auth::id();
        if (in_array($l, ['edit', 'approve'], true) && $isMe && !can('orderedit.use')) {
            $l = 'view';
        }
        return $l;
    }

    /** Τρέχουσα κατάσταση για τους κανόνες: open / batched / packed — null όταν δεν αλλάζει πια (εκτελέστηκε, έκλεισε). */
    public static function state(array $o): ?string
    {
        return match (true) {
            in_array($o['status'], ['executed', 'closed'], true) => null,
            !empty($o['packed_at']) || !empty($o['voucher']) => 'packed',
            $o['status'] === 'batched' => 'batched',
            default => 'open',
        };
    }

    /**
     * Τι μπορεί να κάνει ο χρήστης σε κάθε πεδίο της παραγγελίας.
     * @return array<string, array{level:string, can:bool, why:?string}>
     */
    public static function access(array $o, ?array $user = null): array
    {
        $st = self::state($o);
        $out = [];
        foreach (self::all() as $k => $f) {
            $l = self::level($k, $user);
            $why = null;
            if (in_array($l, ['edit', 'approve'], true)) {
                if ($st === null) {
                    $why = $o['status'] === 'executed' ? 'Η παραγγελία έχει εκτελεστεί' : 'Η παραγγελία έκλεισε στο SoftOne';
                } elseif (!in_array($st, $f['states'], true)) {
                    $why = match ($st) {
                        'packed' => !empty($o['voucher']) ? 'Υπάρχει voucher · ακυρώστε το πρώτα' : 'Η παραγγελία έχει συσκευαστεί',
                        'batched' => 'Η παραγγελία είναι σε picking',
                        default => 'Δεν επιτρέπεται σε αυτή την κατάσταση',
                    };
                } elseif (!self::sendable($f)) {
                    $why = 'Δεν έχει οριστεί πεδίο SoftOne';
                }
            }
            $out[$k] = ['level' => $l, 'can' => in_array($l, ['edit', 'approve'], true) && $why === null, 'why' => $why];
        }
        return $out;
    }

    // ---------------------------------------------------------------- τιμές

    /** Τρέχουσα τιμή ενός πεδίου κεφαλίδας (ως κείμενο). */
    public static function value(array $f, array $o): string
    {
        if ($f['col']) {
            $v = $o[$f['col']] ?? null;
            return $v === null ? '' : ($f['type'] === 'money' ? number_format((float) $v, 2, '.', '') : (string) $v);
        }
        $x = json_decode((string) ($o['extra'] ?? ''), true);
        $key = $f['sync'] !== '' ? $f['sync'] : $f['key'];
        return is_array($x) && isset($x[$key]) ? (string) $x[$key] : '';
    }

    /** Επιλογές μεταφορέα: κωδικός → όνομα (όσοι εμφανίζονται στις παραγγελίες). */
    public static function carriers(): array
    {
        $out = [];
        foreach (App::db()->all("SELECT courier_code, MAX(courier_name) AS n FROM orders WHERE tenant_id = {T} AND courier_code IS NOT NULL AND courier_code <> '' GROUP BY courier_code ORDER BY MAX(courier_name)") as $r) {
            $out[(string) $r['courier_code']] = trim((string) $r['n']) !== '' ? (string) $r['n'] : (string) $r['courier_code'];
        }
        return $out;
    }

    /** Καθαρή τιμή (trim, μορφή ποσού / ΤΚ). */
    public static function clean(array $f, mixed $v): string
    {
        $v = trim(str_replace("\r\n", "\n", (string) $v));
        return match ($f['type']) {
            'money', 'number' => $v === '' ? '' : (is_numeric($n = str_replace(',', '.', $v)) ? ($f['type'] === 'money' ? number_format((float) $n, 2, '.', '') : (string) (0 + $n)) : $v),
            'zip' => preg_replace('/\s+/', '', $v) ?? $v,
            'bool' => in_array(mb_strtolower($v), ['1', 'on', 'yes', 'ναι', 'true'], true) ? '1' : '0',
            'phone' => preg_replace('/\s+/', ' ', $v) ?? $v,
            'textarea' => $v,
            default => preg_replace('/\s+/u', ' ', $v) ?? $v,
        };
    }

    /** Έλεγχος τιμής: null = εντάξει, αλλιώς το μήνυμα. */
    public static function validate(array $f, string $v): ?string
    {
        if ($v === '') {
            return $f['req'] ? 'Υποχρεωτικό πεδίο' : null;
        }
        if (mb_strlen($v) > $f['max']) {
            return 'Έως ' . $f['max'] . ' χαρακτήρες';
        }
        $err = match ($f['type']) {
            'phone' => preg_match('/^\+?[0-9][0-9 ()\-]{6,19}$/', $v) ? null : 'Μη έγκυρο τηλέφωνο',
            'email' => filter_var($v, FILTER_VALIDATE_EMAIL) ? null : 'Μη έγκυρο email',
            'zip' => preg_match('/^\d{5}$/', $v) ? null : 'Ο ΤΚ έχει 5 ψηφία',
            'money', 'number' => !is_numeric($v) ? 'Γράψτε αριθμό' : ($f['type'] === 'money' && (float) $v < 0 ? 'Δεν μπορεί να είναι αρνητικό' : null),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? null : 'Μη έγκυρη ημερομηνία',
            'select' => in_array($v, $f['options'], true) ? null : 'Διαλέξτε από τη λίστα',
            'carrier' => isset(self::carriers()[$v]) ? null : 'Άγνωστος μεταφορέας',
            default => null,
        };
        if ($err === null && in_array($f['type'], ['money', 'number'], true)) {
            if ($f['min'] !== null && (float) $v < $f['min']) {
                $err = 'Ελάχιστο ' . $f['min'];
            } elseif ($f['maxv'] !== null && (float) $v > $f['maxv']) {
                $err = 'Μέγιστο ' . $f['maxv'];
            }
        }
        if ($err === null && $f['pattern'] !== '' && @preg_match('~' . str_replace('~', '\~', $f['pattern']) . '~u', '') !== false
            && !preg_match('~' . str_replace('~', '\~', $f['pattern']) . '~u', $v)) {
            $err = $f['hint'] !== '' ? $f['hint'] : 'Μη έγκυρη μορφή';
        }
        return $err;
    }

    /** Εμφάνιση τιμής (ναι/όχι, μεταφορέας με όνομα, ποσό). */
    public static function show(array $f, ?string $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        return match ($f['type']) {
            'bool' => $v === '1' ? 'Ναι' : 'Όχι',
            'carrier' => self::carriers()[$v] ?? $v,
            'money' => money($v),
            default => $v,
        };
    }
}
