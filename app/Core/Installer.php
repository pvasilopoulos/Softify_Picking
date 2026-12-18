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
        if ((int) $db->value('SELECT COUNT(*) FROM users') > 0) {
            return;
        }
        foreach (self::DEMO_USERS as [$u, $n, $r, $pw, $pin]) {
            $db->insert('users', ['username' => $u, 'name' => $n, 'role' => $r, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                'pin_hash' => password_hash($pin, PASSWORD_DEFAULT), 'active' => 1, 'created_at' => now()]);
        }
        try {
            (new \App\Services\OrderSync())->run();
        } catch (\Throwable $e) {
            error_log('Αρχικός συγχρονισμός: ' . $e->getMessage());
        }
    }
}
