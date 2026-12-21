<?php
declare(strict_types=1);

// Module «Επεξεργασία παραγγελιών» — βλ. App\Core\Modules για τα πεδία.
use Modules\Orderedit\Controller;

return [
    'name' => 'Επεξεργασία παραγγελιών',
    'description' => 'Αλλαγή πεδίων παραγγελίας (στοιχεία πελάτη, αποστολή, σχόλια, γραμμές ειδών) με ενημέρωση του SoftOne, δικαιώματα ανά πεδίο, έγκριση και ιστορικό.',
    'icon' => 'edit',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => false,
    'perm_groups' => [
        'orderedit' => ['Επεξεργασία παραγγελιών', [
            'orderedit.use' => 'Επεξεργασία παραγγελιών (τα πεδία που επιτρέπονται ορίζονται στον πίνακα του module)',
            'orderedit.approve' => 'Έγκριση ή απόρριψη αλλαγών άλλων χρηστών',
            'orderedit.bulk' => 'Μαζική αλλαγή ενός πεδίου σε πολλές παραγγελίες',
            'orderedit.manage' => 'Ρυθμίσεις: πεδία, δικαιώματα ανά πεδίο, κανόνες',
        ]],
    ],
    // Χωρίς στοιχείο μενού: είσοδος από Ρυθμίσεις → Αλλαγές παραγγελιών και από το κουμπί «Επεξεργασία» της παραγγελίας
    'settings' => [
        ['orderedit', 'edit', 'Αλλαγές παραγγελιών', 'Έγκριση · πεδία · δικαιώματα', '@orderedit/settings', 'flow'],   // 6ο: ομάδα στο μενού των Ρυθμίσεων
    ],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/m/orderedit', [Controller::class, 'index']);
        $r->get('/m/orderedit/setup', [Controller::class, 'setup'], 'orderedit.manage');
        $r->post('/m/orderedit/setup', [Controller::class, 'saveSetup'], 'orderedit.manage');
        $r->get('/m/orderedit/bulk', [Controller::class, 'bulk'], 'orderedit.bulk');
        $r->post('/m/orderedit/bulk', [Controller::class, 'bulkRun'], 'orderedit.bulk');
        $r->post('/m/orderedit/{id}/approve', [Controller::class, 'approve'], 'orderedit.approve');
        $r->post('/m/orderedit/{id}/reject', [Controller::class, 'reject'], 'orderedit.approve');
        $r->post('/m/orderedit/{id}/cancel', [Controller::class, 'cancel'], 'orderedit.use');
        $r->get('/orders/{findoc}/edit', [Controller::class, 'edit'], 'orderedit.use');
        $r->post('/orders/{findoc}/edit', [Controller::class, 'save'], 'orderedit.use');
        $r->post('/orders/{findoc}/presence', [Controller::class, 'presence'], 'orderedit.use');
    },
    // Συγκρούσεις: αλλαγές προς έγκριση των οποίων η αρχική τιμή άλλαξε στο μεταξύ (π.χ. από το SoftOne)
    'tick' => static fn() => \Modules\Orderedit\Edits::checkConflicts(),
    'migrations' => [
        1 => [
            static function (App\Core\Db $db): void {
                $pk = $db->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
                $tail = $db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
                // Ένα αίτημα = μία αποθήκευση (ή μία παραγγελία της μαζικής αλλαγής)
                $db->pdo->exec("CREATE TABLE oe_requests (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, findoc BIGINT NOT NULL, user_id INTEGER NULL,
                    reason VARCHAR(250) NULL, status VARCHAR(12) NOT NULL, bulk VARCHAR(20) NULL, created_at DATETIME NOT NULL,
                    decided_by INTEGER NULL, decided_at DATETIME NULL, decision_note VARCHAR(250) NULL,
                    sent_at DATETIME NULL, outbox_id INTEGER NULL, error TEXT NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_oe_requests_t ON oe_requests (tenant_id, status)');
                $db->pdo->exec('CREATE INDEX ix_oe_requests_o ON oe_requests (tenant_id, findoc)');
                // Τα πεδία κάθε αιτήματος: παλιά (όπως τα είδε ο χρήστης) και νέα τιμή
                $db->pdo->exec("CREATE TABLE oe_items (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, request_id INTEGER NOT NULL, field VARCHAR(40) NOT NULL,
                    mtrlines BIGINT NULL, old_value TEXT NULL, new_value TEXT NULL, approval INTEGER NOT NULL DEFAULT 0)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_oe_items_r ON oe_items (tenant_id, request_id)');
            },
        ],
        // Αλλαγή που εφαρμόστηκε στην εφαρμογή χωρίς (ή πριν από) το SoftOne
        2 => ['ALTER TABLE oe_requests ADD COLUMN local_at DATETIME NULL'],
    ],
    'tables' => ['oe_requests', 'oe_items'],
];
