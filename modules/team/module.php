<?php
declare(strict_types=1);

// Module «Παραγωγικότητα ομάδας» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Παραγωγικότητα ομάδας',
    'description' => 'Γραμμές, τεμάχια και ρυθμός ανά picker και packer, με κατάταξη και εξαγωγή.',
    'icon' => 'users',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'perms' => ['team.view'],
    'nav' => ['team'],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/team', [\App\Controllers\TeamController::class, 'index']);
        $r->get('/team/export', [\App\Controllers\TeamController::class, 'export']);
    },
];
