<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Workstations;

/** Αυτόματη αναγνώριση σταθμού εργασίας και εγκατάσταση QZ Tray στους σταθμούς. */
final class WorkstationController
{
    /** Ο browser στέλνει το όνομα υπολογιστή που δίνει το QZ Tray· επιστρέφει τις ρυθμίσεις εκτύπωσης του σταθμού. */
    public function detect(): never
    {
        $r = Workstations::detect((string) input('hostname', ''), mb_substr((string) input('ip', ''), 0, 60));
        // Το τερματικό παίρνει το όνομα υπολογιστή και τον σταθμό που αναγνωρίστηκε
        if ($t = \App\Core\Sessions::terminal()) {
            $h = mb_substr(trim((string) input('hostname', '')), 0, 100) ?: null;
            \App\Core\App::db()->update('terminals', ['hostname' => $h, 'workstation_id' => $r['ws']['id'] ?? $t['workstation_id']], 'id = ?', [$t['id']]);
        }
        json_out(['ok' => (bool) $r['ws'], 'created' => $r['created'], 'print' => Workstations::client(), 'ip' => Workstations::clientIp()]);
    }

    /** Χειροκίνητη επιλογή σταθμού για αυτόν τον υπολογιστή. */
    public function pick(): never
    {
        Workstations::pick((int) input('id', 0), (string) input('hostname', ''));
        json_out(['ok' => true, 'print' => Workstations::client()]);
    }

    /** Αρχείο .cmd για τον υπολογιστή του σταθμού: εγκαθιστά QZ Tray και το πιστοποιητικό. */
    public function setupCmd(): never
    {
        if (!Workstations::hasCert()) {
            Workstations::makeCert((string) App::config('app.company_name', 'MYS'));
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="Softify-QZ-Setup.cmd"');
        echo Workstations::setupCmd(self::base());
        exit;
    }

    /** Σενάριο PowerShell (δημόσιο, με προσωρινό κλειδί στο URL). */
    public function setupScript(string $token): never
    {
        if (!Workstations::setupTokenValid($token) || !Workstations::hasCert()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Write-Host 'Ο σύνδεσμος εγκατάστασης έληξε. Κατεβάστε νέο από τις Ρυθμίσεις → Εκτυπωτές.' -ForegroundColor Red";
            exit;
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo "\xEF\xBB\xBF" . Workstations::setupScript(self::base());
        exit;
    }

    private static function base(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
}
