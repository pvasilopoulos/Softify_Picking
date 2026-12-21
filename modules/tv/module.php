<?php
declare(strict_types=1);

// Module «Οθόνη αποθήκης» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Οθόνη αποθήκης',
    'description' => 'Τηλεόραση στον τοίχο με μυστικό σύνδεσμο: αναχωρήσεις courier, εκκρεμότητες, ρυθμός ημέρας.',
    'icon' => 'tv',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'panes' => ['ship'],
    'routes' => static function (App\Core\Router $r): void {
        $r->post('/settings/tv', [\App\Controllers\SettingsController::class, 'tv'], 'settings.manage');
        $r->get('/tv/{key}', [\App\Controllers\TvController::class, 'show'], public: true);   // οθόνη αποθήκης: μυστικός σύνδεσμος, χωρίς χρήστη
        $r->get('/tv/{key}/data', [\App\Controllers\TvController::class, 'data'], public: true);
    },
];
