<?php
declare(strict_types=1);

// Module «Ετικέτες ραφιών & barcode» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Ετικέτες ραφιών & barcode',
    'description' => 'Εκτύπωση ετικετών θέσεων ραφιού και barcode ειδών, και από παραλαβή εμπορευμάτων.',
    'icon' => 'tag',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'perms' => ['labels.print'],
    'nav' => ['labels'],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/labels', [\App\Controllers\LabelsController::class, 'index'], 'labels.print');
        $r->get('/labels/items', [\App\Controllers\LabelsController::class, 'items'], 'labels.print');
        $r->get('/labels/receipt/{id}', [\App\Controllers\LabelsController::class, 'receipt'], 'labels.print');
        $r->post('/labels/print', [\App\Controllers\LabelsController::class, 'print'], 'labels.print');
    },
];
