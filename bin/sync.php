<?php
declare(strict_types=1);

// Συγχρονισμός παραγγελιών από το SoftOne (τρέχει στο background· μπορεί να μπει και σε cron / Task Scheduler).
// Χρήση: php bin/sync.php [manual|auto|cron] [--tenant=ID]
// Χωρίς --tenant συγχρονίζονται όλες οι ενεργές εταιρείες (tenants) με τη σειρά — αυτό χρειάζεται στο cron.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Settings;
use App\Core\Tenant;
use App\Services\SyncRunner;

$by = 'cron';
$tenant = null;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--tenant=(\d+)$/', $a, $m)) {
        $tenant = (int) $m[1];
    } elseif ($a !== '' && $a[0] !== '-') {
        $by = $a;
    }
}
$ids = $tenant !== null ? [$tenant] : array_map(static fn($t) => (int) $t['id'], Tenant::all(true));
$code = 0;
foreach ($ids as $id) {
    $t = Tenant::find($id);
    if (!$t || !(int) $t['active']) {
        continue;
    }
    Tenant::set($id);
    if ($by === 'cron') {
        Settings::setMeta('last_cron', date('Y-m-d H:i:s'));
    }
    // Καθημερινή αναφορά PDF στο email (όταν περάσει η ώρα αποστολής· μία φορά την ημέρα)
    \App\Services\Report::tick();
    // Παρακολούθηση αποστολών: ενημέρωση κατάστασης από τους μεταφορείς (όσα δεν ελέγχθηκαν πρόσφατα)
    try {
        \App\Services\Tracking::tick();
    } catch (\Throwable $e) {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [' . $t['code'] . '] Παρακολούθηση αποστολών: ' . $e->getMessage() . "\n");
    }
    // Microsoft 365: χρήστες, αρχεία SharePoint, αντικαταβολές από φάκελο/email, ημερολόγιο, ειδοποιήσεις Teams
    try {
        foreach (\App\Services\M365\Sync::tick() as $part => $res) {
            if (str_starts_with($res, 'σφάλμα')) {
                fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [' . $t['code'] . '] Microsoft 365 · ' . $part . ': ' . $res . "\n");
            }
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [' . $t['code'] . '] Microsoft 365: ' . $e->getMessage() . "\n");
    }
    // Εταιρεία χωρίς ρυθμισμένο SoftOne: τίποτα για συγχρονισμό από το cron
    if ($by === 'cron' && $tenant === null && $id !== 1 && !Settings::get('soft1.url')) {
        continue;
    }
    $rc = SyncRunner::work($by);
    if ($rc !== 0) {
        $code = $rc;
        // Καταγράφεται και στο storage/sync-launch.log όταν ξεκινά από τον web server
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [' . $t['code'] . '] Σφάλμα συγχρονισμού: ' . (SyncRunner::state()['error'] ?? '?') . "\n");
    }
}
exit($code);
