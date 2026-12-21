<?php
declare(strict_types=1);

// Module «Απογραφή κατά τμήματα» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Απογραφή κατά τμήματα',
    'description' => 'Καθημερινή λίστα καταμέτρησης ανά ζώνη, με έγκριση διορθώσεων προς το SoftOne.',
    'icon' => 'check',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'perms' => ['counts.run', 'counts.manage'],
    'nav' => ['counts'],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/counts', [\App\Controllers\CountsController::class, 'index'], 'counts.run');
        $r->post('/counts/generate', [\App\Controllers\CountsController::class, 'generate'], 'counts.manage');
        $r->post('/counts/add', [\App\Controllers\CountsController::class, 'add'], 'counts.manage');
        $r->post('/counts/clear', [\App\Controllers\CountsController::class, 'clear'], 'counts.manage');
        $r->post('/counts/settings', [\App\Controllers\CountsController::class, 'settings'], 'counts.manage');
        $r->post('/counts/{id}', [\App\Controllers\CountsController::class, 'submit'], 'counts.run');
        $r->post('/counts/{id}/skip', [\App\Controllers\CountsController::class, 'skip'], 'counts.run');
    },
];
