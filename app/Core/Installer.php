<?php
declare(strict_types=1);

namespace App\Core;

/** Πρώτη εκκίνηση: αρχικοί χρήστες (βλ. README) και πρώτος συγχρονισμός. */
final class Installer
{
    public const DEMO_USERS = [
        // username, όνομα, ρόλος, κωδικός, PIN
        ['admin', 'Διαχειριστής', 'admin', 'admin123', '0000'],
        ['supervisor', 'Υπεύθυνος βάρδιας', 'supervisor', 'super123', '9999'],
        ['picker1', 'Νίκος (picker)', 'picker', 'picker123', '1111'],
        ['packer1', 'Μαρία (εκτέλεση)', 'packer', 'packer123', '2222'],
    ];

    public static function ensure(): void
    {
        $db = App::db();
        if ((int) $db->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T}') > 0) {
            self::secureDefaults($db);
            return;
        }
        foreach (self::DEMO_USERS as [$u, $n, $r, $pw, $pin]) {
            $db->insert('users', ['username' => $u, 'name' => $n, 'role' => $r, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                'pin_hash' => password_hash($pin, PASSWORD_DEFAULT), 'active' => 1, 'created_at' => now()]);
        }
        self::secureDefaults($db);
        try {
            (new \App\Services\OrderSync())->run();
        } catch (\Throwable $e) {
            error_log('Αρχικός συγχρονισμός: ' . $e->getMessage());
        }
    }
    /** Μία φορά: όσοι έχουν ακόμη αρχικό κωδικό/PIN υποχρεώνονται να τον αλλάξουν στην επόμενη σύνδεση. Καθημερινά: εκκαθάριση audit. */
    private static function secureDefaults(Db $db): void
    {
        Auth::roles();
        if (Settings::meta('defaults_checked') !== '1') {
            foreach ($db->all('SELECT * FROM users WHERE tenant_id = {T}') as $u) {
                if (Auth::hasDefaultSecret($u)) {
                    $db->update('users', ['must_change' => 1], 'id = ?', [$u['id']]);
                }
            }
            Settings::setMeta('defaults_checked', '1');
        }
        if (Settings::meta('perms_batches_delete') !== '1') {
            $role = $db->one("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'supervisor'");
            if ($role) {
                $p = (array) (json_decode((string) $role['perms'], true) ?: []);
                if (!in_array('*', $p, true)) {
                    $p = array_values(array_unique([...$p, 'batches.delete', 'batches.restore']));
                    $db->update('roles', ['perms' => json_encode($p)], "code = 'supervisor'");
                }
            }
            Settings::setMeta('perms_batches_delete', '1');
        }
        Audit::prune();
    }
}
