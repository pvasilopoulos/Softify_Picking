<?php
declare(strict_types=1);

// Συγχρονισμός παραγγελιών από το SoftOne (τρέχει στο background· μπορεί να μπει και σε cron / Task Scheduler).
// Χρήση: php bin/sync.php [manual|auto|cron]
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$by = $argv[1] ?? 'cron';
if ($by === 'cron') {
    App\Core\Settings::setMeta('last_cron', date('Y-m-d H:i:s'));
}
$code = App\Services\SyncRunner::work($by);
if ($code !== 0) {
    // Καταγράφεται και στο storage/sync-launch.log όταν ξεκινά από τον web server
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Σφάλμα συγχρονισμού: ' . (App\Services\SyncRunner::state()['error'] ?? '?') . "\n");
}
exit($code);
