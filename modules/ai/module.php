<?php
declare(strict_types=1);

// Module «AI βοηθός» — βλ. App\Core\Modules για τα πεδία.
return [
    'name' => 'AI βοηθός',
    'description' => 'Βοηθός «Ρώτα το Softify», ετικέτες σημειώσεων, έλεγχος διεύθυνσης, προτάσεις batch, ελλείψεων και αποθέματος, σύνοψη ημέρας, ιστορικό AI. Χρειάζεται κλειδί Anthropic.',
    'icon' => 'sparkles',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => true,   // υπήρχε πριν γίνει module: ενεργό σε όσες εταιρείες δεν το έχουν αλλάξει
    'perms' => ['ai.assistant', 'ai.flags', 'ai.address', 'ai.batch', 'ai.shortage', 'ai.stock', 'ai.daily', 'ai.payload', 'ai.outbox', 'ai.audit', 'ai.admin'],
    'nav' => ['ai'],
    'panes' => ['ai'],
    'routes' => static function (App\Core\Router $r): void {
        $r->post('/ai/chat', [\App\Controllers\AiController::class, 'chat']);
        $r->post('/ai/history', [\App\Controllers\AiController::class, 'history']);
        $r->post('/ai/flags', [\App\Controllers\AiController::class, 'flags']);
        $r->post('/ai/orders/{findoc}/address', [\App\Controllers\AiController::class, 'address']);
        $r->post('/ai/batch', [\App\Controllers\AiController::class, 'batch']);
        $r->post('/ai/shortage/{findoc}', [\App\Controllers\AiController::class, 'shortage']);
        $r->post('/ai/stock', [\App\Controllers\AiController::class, 'stock']);
        $r->post('/ai/daily', [\App\Controllers\AiController::class, 'daily']);
        $r->post('/ai/payload', [\App\Controllers\AiController::class, 'payload']);
        $r->post('/ai/outbox/{id}', [\App\Controllers\AiController::class, 'outbox']);
        $r->post('/ai/test', [\App\Controllers\AiController::class, 'test']);
        $r->post('/ai/feedback', [\App\Controllers\AiController::class, 'feedback']);
        $r->post('/ai/accept', [\App\Controllers\AiController::class, 'accept']);
        $r->get('/ai', [\App\Controllers\AiController::class, 'index']);
        $r->get('/ai/runs/{id}', [\App\Controllers\AiController::class, 'show']);
        $r->get('/ai/export', [\App\Controllers\AiController::class, 'export']);
    },
];
