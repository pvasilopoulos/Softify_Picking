<?php
declare(strict_types=1);

// Συγχρονισμός παραγγελιών από το SoftOne (τρέχει στο background· μπορεί να μπει και σε cron / Task Scheduler).
// Χρήση: php bin/sync.php [manual|auto|cron]
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

exit(App\Services\SyncRunner::work($argv[1] ?? 'cron'));
