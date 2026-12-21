<?php
declare(strict_types=1);

// Module «Αποστολές & αντικαταβολές» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Αποστολές & αντικαταβολές',
    'description' => 'Παρακολούθηση των voucher από τους μεταφορείς (παραδόθηκε, κόλλησε, επιστροφή) και συμφωνία αντικαταβολών με το αρχείο απόδοσης.',
    'icon' => 'truck',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'perms' => ['shipments.view', 'cod.manage'],
    'nav' => ['shipments', 'cod'],
    'panes' => ['ship'],
    // Συγχρονισμός (cron): κατάσταση αποστολών από τους μεταφορείς
    'tick' => static fn() => \App\Services\Tracking::tick(),
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/shipments', [\App\Controllers\ShipmentsController::class, 'index'], 'shipments.view');
        $r->get('/shipments/export', [\App\Controllers\ShipmentsController::class, 'export'], 'shipments.view');
        $r->post('/shipments/refresh', [\App\Controllers\ShipmentsController::class, 'refreshAll'], 'shipments.view');
        $r->post('/shipments/{id}/track', [\App\Controllers\ShipmentsController::class, 'track'], 'shipments.view');
        $r->post('/shipments/{id}/manual', [\App\Controllers\ShipmentsController::class, 'manual'], 'shipments.view');
        $r->post('/shipments/{id}/ack', [\App\Controllers\ShipmentsController::class, 'ack'], 'shipments.view');
        $r->get('/cod', [\App\Controllers\CodController::class, 'index'], 'cod.manage');
        $r->get('/cod/export', [\App\Controllers\CodController::class, 'export'], 'cod.manage');
        $r->post('/cod/upload', [\App\Controllers\CodController::class, 'upload'], 'cod.manage');
        $r->get('/cod/map/{token}', [\App\Controllers\CodController::class, 'map'], 'cod.manage');
        $r->post('/cod/import/{token}', [\App\Controllers\CodController::class, 'import'], 'cod.manage');
        $r->get('/cod/imports/{id}', [\App\Controllers\CodController::class, 'show'], 'cod.manage');
        $r->post('/cod/lines/{id}/fix', [\App\Controllers\CodController::class, 'fix'], 'cod.manage');
    },
];
