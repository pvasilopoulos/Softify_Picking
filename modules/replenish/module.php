<?php
declare(strict_types=1);

// Module «Αναπλήρωση θέσεων» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Αναπλήρωση θέσεων',
    'description' => 'Προτάσεις μεταφοράς αποθέματος από αποθήκη σε θέσεις picking, με ενδοδιακίνηση.',
    'icon' => 'download',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'nav' => ['replenish'],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/stock/replenish', [\App\Controllers\StockController::class, 'replenish'], 'orders.view');
        $r->post('/stock/replenish/settings', [\App\Controllers\StockController::class, 'replenishSettings'], 'settings.manage');
    },
];
