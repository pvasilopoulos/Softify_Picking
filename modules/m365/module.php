<?php
declare(strict_types=1);

// Module «Microsoft 365» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Microsoft 365',
    'description' => 'Σύνδεση με λογαριασμό Microsoft, email μέσω Outlook, ειδοποιήσεις Teams, αρχεία στο SharePoint/OneDrive, αντικαταβολές από φάκελο ή email, ημερολόγιο.',
    'icon' => 'users',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'panes' => ['m365'],
    // Συγχρονισμός (cron): χρήστες, αρχεία, αντικαταβολές, ημερολόγιο, Teams — κάθε τμήμα ανεξάρτητα
    'tick' => static fn() => array_filter(\App\Services\M365\Sync::tick(), static fn($r) => str_starts_with((string) $r, 'σφάλμα')),
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/auth/microsoft', [\App\Controllers\M365Controller::class, 'start'], public: true);            // σύνδεση με λογαριασμό Microsoft
        $r->get('/auth/microsoft/callback', [\App\Controllers\M365Controller::class, 'callback'], public: true);
        $r->post('/settings/m365/test', [\App\Controllers\M365Controller::class, 'test'], 'settings.manage');
        $r->post('/settings/m365/teams-test', [\App\Controllers\M365Controller::class, 'teamsTest'], 'settings.manage');
        $r->post('/settings/m365/sync', [\App\Controllers\M365Controller::class, 'syncNow'], 'settings.manage');
    },
];
