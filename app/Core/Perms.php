<?php
declare(strict_types=1);

namespace App\Core;

/** Κατάλογος δικαιωμάτων ανά module (για ρόλους, εξαιρέσεις χρηστών και audit). */
final class Perms
{
    /** module → [ετικέτα, [δικαίωμα → ετικέτα]] */
    public const MODULES = [
        'dashboard' => ['Dashboard', ['dashboard.view' => 'Προβολή dashboard']],
        'orders'    => ['Παραγγελίες', [
            'orders.view'      => 'Προβολή παραγγελιών και αποθέματος',
            'prices.view'      => 'Προβολή ποσών (τιμές, αξίες, αντικαταβολές)',
            'orders.sync'      => 'Χειροκίνητος συγχρονισμός με SoftOne',
            'batches.create'   => 'Δημιουργία picking (batches)',
            'batches.view_all' => 'Προβολή picking όλων των χρηστών',
            'batches.delete'   => 'Διαγραφή picking (οι παραγγελίες επιστρέφουν στις εκκρεμείς)',
            'batches.restore'  => 'Επαναφορά διαγραμμένου picking',
        ]],
        'picking'   => ['Picking', [
            'picking.run'  => 'Συλλογή με scanner',
            'stock.issues' => 'Ελλείψεις & αποκλίσεις αποθέματος (έλεγχος, καταμέτρηση, επίλυση)',
            'stock.adjust' => 'Έγκριση διόρθωσης αποθέματος στο SoftOne',
            'stock.transfer' => 'Ενδοδιακίνηση αποθέματος μεταξύ χώρων (ITEDOC στο SoftOne)',
            'counts.run'     => 'Απογραφή: καταμέτρηση της λίστας της ημέρας',
            'counts.manage'  => 'Απογραφή: δημιουργία λιστών, ζώνες, ρυθμίσεις, ιστορικό',
            'team.view'      => 'Παραγωγικότητα όλης της ομάδας (ο καθένας βλέπει πάντα τη δική του)',
            'receive.run'    => 'Παραλαβή εμπορευμάτων: σάρωση έναντι παραγγελίας σε προμηθευτή',
            'receive.send'   => 'Παραλαβή εμπορευμάτων: καταχώριση του παραστατικού στο SoftOne',
        ]],
        'execute'   => ['Εκτέλεση', ['execute.run' => 'Εκτέλεση, παραστατικά, vouchers, εκτυπώσεις']],
        'shipping'  => ['Αποστολές', [
            'shipments.view' => 'Παρακολούθηση αποστολών (κατάσταση από τον μεταφορέα, προβληματικές)',
            'cod.manage'     => 'Συμφωνία αντικαταβολών (αρχείο απόδοσης μεταφορέα)',
            'labels.print'   => 'Ετικέτες ραφιών και barcode ειδών',
        ]],
        'ai'        => ['AI', [
            'ai.assistant' => 'AI · Βοηθός «Ρώτα το Softify»',
            'ai.flags'     => 'AI · Ετικέτες από τις σημειώσεις παραγγελιών',
            'ai.address'   => 'AI · Έλεγχος διεύθυνσης πριν το voucher',
            'ai.batch'     => 'AI · Πρόταση batch',
            'ai.shortage'  => 'AI · Ελλείψεις: απόφαση, υποκατάστατα, μήνυμα πελάτη',
            'ai.stock'     => 'AI · Προτάσεις αποθέματος',
            'ai.daily'     => 'AI · Σύνοψη ημέρας',
            'ai.payload'   => 'AI · Κανόνες payload από περιγραφή',
            'ai.outbox'    => 'AI · Εξήγηση σφαλμάτων SoftOne',
            'ai.audit'     => 'AI · Ιστορικό και χρήση όλων των χρηστών',
            'ai.admin'     => 'AI · Ρυθμίσεις (κλειδί, μοντέλα, όρια, χρήστες)',
        ]],
        'soft1'     => ['SoftOne', ['soft1.monitor' => 'Παρακολούθηση κλήσεων και εκκρεμοτήτων']],
        'settings'  => ['Ρυθμίσεις', ['settings.manage' => 'Αλλαγή ρυθμίσεων (SoftOne, μεταφορείς, εκτυπωτές)']],
        'users'     => ['Χρήστες & ρόλοι', [
            'users.manage' => 'Διαχείριση χρηστών',
            'roles.manage' => 'Διαχείριση ρόλων και δικαιωμάτων',
        ]],
        'security'  => ['Ασφάλεια', [
            'sessions.manage' => 'Ενεργές συνδέσεις και τερματικά (αποσύνδεση, αποκλεισμός)',
            'audit.view'      => 'Προβολή audit log',
            'license.manage'  => 'Άδεια χρήσης',
            'license.issue'   => 'Έκδοση αδειών πελατών (μόνο εταιρεία super admin, με φράση/κωδικό έκδοσης)',
            'tenants.manage'  => 'Διαχείριση εταιρειών (tenants) — μόνο εταιρεία super admin',
        ]],
    ];

    /** Προεπιλεγμένοι ρόλοι (δημιουργούνται στην πρώτη εκκίνηση· εκτός του admin, επεξεργάσιμοι). */
    public const DEFAULT_ROLES = [
        'admin'      => ['Διαχειριστής', ['*']],
        'supervisor' => ['Υπεύθυνος', ['dashboard.view', 'orders.view', 'prices.view', 'orders.sync', 'batches.create', 'batches.view_all', 'batches.delete', 'batches.restore', 'picking.run', 'stock.issues', 'counts.run', 'counts.manage', 'team.view', 'execute.run', 'shipments.view', 'labels.print', 'soft1.monitor', 'sessions.manage', 'audit.view', 'ai.assistant', 'ai.flags', 'ai.address', 'ai.batch', 'ai.shortage', 'ai.stock', 'ai.daily', 'ai.outbox']],
        'picker'     => ['Picker', ['orders.view', 'prices.view', 'batches.create', 'picking.run', 'counts.run']],
        'packer'     => ['Packer / εκτέλεση', ['orders.view', 'prices.view', 'picking.run', 'execute.run', 'shipments.view']],
    ];

    /**
     * Κατάλογος για τις οθόνες ρόλων/χρηστών: οι ομάδες της εφαρμογής και των modules,
     * χωρίς τα δικαιώματα των modules που δεν είναι ενεργά στην εταιρεία ($active = false: όλα).
     * @return array<string, array{0:string, 1:array<string,string>}>
     */
    public static function catalog(bool $active = true): array
    {
        $out = self::MODULES;
        foreach (Modules::all() as $m) {
            foreach ($m['perm_groups'] as $g => [$label, $perms]) {
                $out[$g] = [$label, ($out[$g][1] ?? []) + (array) $perms];
            }
        }
        if ($active) {
            foreach ($out as $g => [$label, $perms]) {
                $perms = array_filter($perms, static fn($p) => Modules::permAllowed((string) $p), ARRAY_FILTER_USE_KEY);
                if ($perms) {
                    $out[$g] = [$label, $perms];
                } else {
                    unset($out[$g]);
                }
            }
        }
        return $out;
    }

    /**
     * Δικαιώματα ανενεργών modules δεν εμφανίζονται στις φόρμες· όταν αποθηκεύεται ρόλος ή χρήστης κρατιούνται όπως ήταν,
     * ώστε να ισχύουν ξανά αν ενεργοποιηθεί το module.
     * @param list<string> $old @param list<string> $new @return list<string>
     */
    public static function keepHidden(array $old, array $new): array
    {
        $visible = [];
        foreach (self::catalog() as [, $perms]) {
            $visible += $perms;
        }
        $hidden = array_filter($old, static fn($p) => isset(self::all()[$p]) && !isset($visible[$p]));
        return array_values(array_unique(array_merge($new, $hidden)));
    }

    /** @return array<string, string> δικαίωμα → ετικέτα */
    public static function all(): array
    {
        $out = [];
        foreach (self::catalog(false) as [, $perms]) {
            $out += $perms;
        }
        return $out;
    }

    public static function label(string $perm): string
    {
        return self::all()[$perm] ?? $perm;
    }

    /** Module ενός δικαιώματος ή τύπου συμβάντος (π.χ. 'execute.run' → execute, 'user_save' → users). */
    public static function module(string $key): string
    {
        foreach (self::catalog(false) as $m => [, $perms]) {
            if (isset($perms[$key])) {
                return $m;
            }
        }
        $p = strtolower((string) preg_split('/[._]/', $key)[0]);
        return match ($p) {
            'login', 'logout', 'session', 'terminal', 'license', 'access', 'password', 'audit' => 'security',
            'user', 'role', 'users', 'roles' => 'users',
            'batch', 'batches', 'sync', 'order', 'orders' => 'orders',
            'pick', 'picking', 'scan', 'shortage' => 'picking',
            'execute', 'voucher', 'vouchers', 'convert', 'print', 'carrier', 'carriers' => 'execute',
            'setting', 'settings', 'ws', 'qz' => 'settings',
            'soft1', 'outbox' => 'soft1',
            default => array_key_exists($p, self::MODULES) ? $p : 'system',
        };
    }

    /** Ετικέτες module για φίλτρα audit (+ «Σύστημα»). */
    public static function moduleLabels(): array
    {
        return array_map(static fn($m) => $m[0], self::catalog(false)) + ['system' => 'Σύστημα'];
    }
}
