<?php
declare(strict_types=1);

// Module «Παραλαβή εμπορευμάτων» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'Παραλαβή εμπορευμάτων',
    'description' => 'Σάρωση παραλαβής έναντι παραγγελίας σε προμηθευτή και καταχώριση του παραστατικού στο SoftOne.',
    'icon' => 'truck',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'perms' => ['receive.run', 'receive.send'],
    'nav' => ['receive'],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/receive', [\App\Controllers\ReceiveController::class, 'index'], 'receive.run');
        $r->post('/receive/start', [\App\Controllers\ReceiveController::class, 'start'], 'receive.run');
        $r->get('/receive/{id}', [\App\Controllers\ReceiveController::class, 'show'], 'receive.run');
        $r->post('/receive/{id}/scan', [\App\Controllers\ReceiveController::class, 'scan'], 'receive.run');
        $r->post('/receive/{id}/set', [\App\Controllers\ReceiveController::class, 'set'], 'receive.run');
        $r->post('/receive/{id}/send', [\App\Controllers\ReceiveController::class, 'send'], 'receive.send');
        $r->post('/receive/{id}/cancel', [\App\Controllers\ReceiveController::class, 'cancel'], 'receive.run');
    },
];
