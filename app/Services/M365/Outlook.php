<?php
declare(strict_types=1);

namespace App\Services\M365;

/**
 * Email μέσω Outlook (Microsoft Graph sendMail) από ένα γραμματοκιβώτιο της εταιρείας (π.χ. κοινόχρηστο αποθήκη@…).
 * Χρειάζεται το δικαίωμα εφαρμογής Mail.Send· προτείνεται Application Access Policy στο Exchange ώστε η εφαρμογή
 * να στέλνει μόνο από αυτό το γραμματοκιβώτιο.
 */
final class Outlook
{
    /** Όριο μεγέθους συνημμένων σε ένα αίτημα sendMail (το Graph δέχεται έως ~4 MB συνολικά). */
    public const MAX_ATTACH = 3 * 1024 * 1024;

    public static function active(): bool
    {
        $c = Graph::config();
        return $c['mail'] && Graph::ready() && filter_var($c['mail_from'], FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function problem(): ?string
    {
        $c = Graph::config();
        if (!Graph::ready()) {
            return 'Ολοκληρώστε τη σύνδεση Microsoft 365 (Ρυθμίσεις → Microsoft 365).';
        }
        return filter_var($c['mail_from'], FILTER_VALIDATE_EMAIL) ? null : 'Ορίστε το γραμματοκιβώτιο αποστολής (Ρυθμίσεις → Microsoft 365 → Email).';
    }

    /**
     * @param list<string> $to
     * @param array<string,string> $files όνομα → περιεχόμενο
     */
    public static function send(array $to, string $subject, string $html, array $files = []): void
    {
        if ($why = self::problem()) {
            throw new GraphException($why);
        }
        $size = array_sum(array_map('strlen', $files));
        if ($size > self::MAX_ATTACH) {
            throw new GraphException('Τα συνημμένα (' . number_format($size / 1048576, 1, ',', '') . ' MB) ξεπερνούν το όριο των 3 MB για αποστολή μέσω Outlook.');
        }
        $c = Graph::config();
        $att = [];
        foreach ($files as $name => $data) {
            $att[] = ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => (string) $name, 'contentType' => self::mime((string) $name), 'contentBytes' => base64_encode($data)];
        }
        $msg = ['subject' => $subject, 'body' => ['contentType' => 'HTML', 'content' => $html],
            'toRecipients' => array_map(static fn($a) => ['emailAddress' => ['address' => $a]], array_values($to))];
        if ($att) {
            $msg['attachments'] = $att;
        }
        Graph::call('POST', '/users/' . rawurlencode($c['mail_from']) . '/sendMail', ['message' => $msg, 'saveToSentItems' => $c['mail_save']]);
    }

    private static function mime(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'csv' => 'text/csv',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }
}
