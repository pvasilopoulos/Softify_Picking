<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\Settings;

/**
 * Αποστολή email μέσω SMTP (PHPMailer, στο vendor). Ρυθμίσεις ανά εταιρεία στις Ρυθμίσεις → Αναφορές & email·
 * ο κωδικός SMTP αποθηκεύεται κρυπτογραφημένος και δεν εμφανίζεται ποτέ.
 */
final class Mailer
{
    public const SECURE = ['tls' => 'STARTTLS (θύρα 587)', 'ssl' => 'SSL/TLS (θύρα 465)', 'none' => 'Χωρίς κρυπτογράφηση (θύρα 25)'];

    /** Για tests: αντί για αποστολή, τα μηνύματα μαζεύονται εδώ. */
    public static ?array $outbox = null;

    /** @return array{host:string, port:int, secure:string, user:string, from:string, from_name:string, has_pass:bool} */
    public static function config(): array
    {
        $c = (array) (Settings::get('mail.config') ?? []);
        $secure = isset(self::SECURE[$c['secure'] ?? '']) ? (string) $c['secure'] : 'tls';
        return [
            'host' => trim((string) ($c['host'] ?? '')),
            'port' => (int) ($c['port'] ?? 0) ?: ['tls' => 587, 'ssl' => 465, 'none' => 25][$secure],
            'secure' => $secure,
            'user' => trim((string) ($c['user'] ?? '')),
            'from' => trim((string) ($c['from'] ?? '')),
            'from_name' => trim((string) ($c['from_name'] ?? '')) ?: \App\Core\Brand::title(),
            'has_pass' => !empty($c['pass_enc']),
        ];
    }

    /** Αποθήκευση από τη φόρμα· κενός κωδικός = κρατά τον υπάρχοντα, «mail_pass_clear» = διαγραφή. */
    public static function save(array $in): array
    {
        $old = (array) (Settings::get('mail.config') ?? []);
        $c = [
            'host' => mb_substr(trim((string) ($in['mail_host'] ?? '')), 0, 150),
            'port' => max(0, min(65535, (int) ($in['mail_port'] ?? 0))),
            'secure' => isset(self::SECURE[$in['mail_secure'] ?? '']) ? (string) $in['mail_secure'] : 'tls',
            'user' => mb_substr(trim((string) ($in['mail_user'] ?? '')), 0, 150),
            'from' => mb_substr(trim((string) ($in['mail_from'] ?? '')), 0, 150),
            'from_name' => mb_substr(trim((string) ($in['mail_from_name'] ?? '')), 0, 100),
            'pass_enc' => $old['pass_enc'] ?? null,
        ];
        if (!empty($in['mail_pass_clear'])) {
            $c['pass_enc'] = null;
        } elseif (($p = (string) ($in['mail_pass'] ?? '')) !== '') {
            $c['pass_enc'] = Crypto::encrypt($p);
        }
        Settings::set('mail.config', $c);
        return $c;
    }

    public static function ready(): ?string
    {
        if (\App\Services\M365\Graph::config()['mail']) {
            return \App\Services\M365\Outlook::problem();   // email μέσω Microsoft 365 αντί για SMTP
        }
        $c = self::config();
        if ($c['host'] === '') {
            return 'Δεν έχει οριστεί SMTP server (Ρυθμίσεις → Αναφορές & email).';
        }
        if (!filter_var($c['from'] ?: $c['user'], FILTER_VALIDATE_EMAIL)) {
            return 'Ορίστε διεύθυνση αποστολέα (From).';
        }
        if (self::$outbox === null && !class_exists(\PHPMailer\PHPMailer\PHPMailer::class) && (!vendor_load() || !class_exists(\PHPMailer\PHPMailer\PHPMailer::class))) {
            return 'Λείπει η βιβλιοθήκη PHPMailer (φάκελος vendor) στον server — ανεβάστε το πλήρες πακέτο.';
        }
        return null;
    }

    /** @return list<string> έγκυρες διευθύνσεις από κείμενο (κόμμα, ερωτηματικό, νέα γραμμή) */
    public static function parse(string $list): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $a) {
            if (filter_var($a, FILTER_VALIDATE_EMAIL)) {
                $out[strtolower($a)] ??= $a;
            }
        }
        return array_values($out);
    }

    /**
     * @param list<string> $to
     * @param array<string,string> $files όνομα αρχείου → περιεχόμενο
     */
    public static function send(array $to, string $subject, string $html, array $files = []): void
    {
        if ($why = self::ready()) {
            throw new \RuntimeException($why);
        }
        if (!$to) {
            throw new \RuntimeException('Δεν υπάρχουν παραλήπτες.');
        }
        if (self::$outbox !== null) {
            self::$outbox[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'files' => $files];
            return;
        }
        if (\App\Services\M365\Graph::config()['mail']) {
            \App\Services\M365\Outlook::send($to, $subject, $html, $files);
            return;
        }
        $c = self::config();
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class) && (!vendor_load() || !class_exists(\PHPMailer\PHPMailer\PHPMailer::class))) {
            throw new \RuntimeException('Λείπει η βιβλιοθήκη PHPMailer (φάκελος vendor) στον server — ανεβάστε το πλήρες πακέτο.');
        }
        $m = new \PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host = $c['host'];
            $m->Port = $c['port'];
            $m->Timeout = 20;
            $m->CharSet = 'UTF-8';
            if ($c['secure'] === 'ssl') {
                $m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($c['secure'] === 'tls') {
                $m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $m->SMTPAutoTLS = false;
            }
            if ($c['user'] !== '') {
                $m->SMTPAuth = true;
                $m->Username = $c['user'];
                $raw = (array) (Settings::get('mail.config') ?? []);
                $m->Password = (string) (Crypto::decrypt($raw['pass_enc'] ?? null) ?? '');
            }
            $m->setFrom($c['from'] ?: $c['user'], $c['from_name']);
            foreach ($to as $a) {
                $m->addAddress($a);
            }
            $m->Subject = $subject;
            $m->isHTML(true);
            $m->Body = $html;
            $m->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</p>', '</tr>', '</h2>', '</h3>'], "\n", $html)), ENT_QUOTES, 'UTF-8'));
            foreach ($files as $name => $bytes) {
                $m->addStringAttachment($bytes, $name);
            }
            $m->send();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            throw new \RuntimeException(self::why($m->ErrorInfo ?: $e->getMessage()));
        }
    }

    /** Ελληνική εξήγηση για τα συνηθισμένα σφάλματα SMTP. */
    public static function why(string $err): string
    {
        $e = strtolower($err);
        return match (true) {
            str_contains($e, 'authenticate') || str_contains($e, '535') => 'Ο server απέρριψε το όνομα χρήστη / κωδικό SMTP.',
            str_contains($e, 'connect') || str_contains($e, 'timed out') => 'Δεν έγινε σύνδεση στον SMTP server (ελέγξτε server, θύρα και κρυπτογράφηση).',
            str_contains($e, 'certificate') || str_contains($e, 'ssl') => 'Πρόβλημα πιστοποιητικού / κρυπτογράφησης με τον SMTP server.',
            str_contains($e, 'recipient') || str_contains($e, '550') => 'Ο server απέρριψε κάποιον παραλήπτη ή τον αποστολέα.',
            default => 'Σφάλμα αποστολής email: ' . mb_substr($err, 0, 200),
        };
    }
}
