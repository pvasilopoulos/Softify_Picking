<?php
declare(strict_types=1);

// Module «Επιστροφές & αλλαγές» — βλ. App\Core\Modules για τα πεδία.
use Modules\Returns\Controller;

return [
    'name' => 'Επιστροφές & αλλαγές',
    'description' => 'Παραλαβή επιστροφών με scan, λόγοι και κατάσταση ειδών, αλλαγές μεγέθους / χρώματος, επιστροφή χρημάτων και εισπράξεις με πολλούς τρόπους (μετρητά, κάρτα στο POS μέσω Wrapp, gift card, τράπεζα, IRIS, PayPal, Viva, Stripe), πιστωτικό στο SoftOne και αναφορές.',
    'icon' => 'undo',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => false,
    'perm_groups' => [
        'returns' => ['Επιστροφές & αλλαγές', [
            'returns.run' => 'Επιστροφές: καταχώριση, παραλαβή με scan, έλεγχος ειδών',
            'returns.refund' => 'Επιστροφή χρημάτων στον πελάτη (όλοι οι τρόποι)',
            'returns.approve' => 'Έγκριση επιστροφών χρημάτων πάνω από το όριο',
            'returns.giftcards' => 'Gift cards: έκδοση, επαναφόρτιση, χρέωση, μπλοκάρισμα',
            'returns.collect' => 'Εισπράξεις: χρέωση στο POS, σύνδεσμοι πληρωμής Viva / IRIS / PayPal',
            'returns.close' => 'Κλείσιμο ταμείου: ημερήσια σύνοψη, καταμέτρηση μετρητών, σύνολα τερματικών',
            'returns.manage' => 'Ρυθμίσεις επιστροφών: λόγοι, τρόποι επιστροφής χρημάτων, PayPal / Viva / Stripe / Wrapp, SoftOne',
        ]],
    ],
    'menu' => [
        ['returns', '/m/returns', 'undo', 'Επιστροφές', ['returns.run', 'returns.refund'], 'Ροή εργασίας', static fn(): ?int => \Modules\Returns\Returns::attention() ?: null],
        ['giftcards', '/m/returns/giftcards', 'gift', 'Gift cards', 'returns.giftcards', 'Ροή εργασίας', null],
        ['payments', '/m/returns/payments', 'wallet', 'Εισπράξεις', 'returns.collect', 'Ροή εργασίας', static fn(): ?int => \Modules\Returns\Payments::stats()['waiting'] ?: null],
        ['cashclose', '/m/returns/close', 'euro', 'Κλείσιμο ταμείου', 'returns.close', 'Ροή εργασίας', null],
    ],
    'settings' => [
        ['returns', 'undo', 'Επιστροφές', 'Λόγοι · τρόποι επιστροφής χρημάτων · SoftOne', '@returns/settings', 'flow'],
    ],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/m/returns', [Controller::class, 'index']);   // returns.run ή returns.refund (έλεγχος στον controller)
        $r->get('/m/returns/new', [Controller::class, 'create'], 'returns.run');
        $r->post('/m/returns/new', [Controller::class, 'store'], 'returns.run');
        $r->get('/m/returns/find', [Controller::class, 'find'], 'returns.run');
        $r->get('/m/returns/reports', [Controller::class, 'reports']);   // returns.run ή returns.refund (έλεγχος στον controller)
        $r->get('/m/returns/export', [Controller::class, 'export']);   // returns.run ή returns.refund (έλεγχος στον controller)
        $r->get('/m/returns/bank.csv', [Controller::class, 'bankCsv'], 'returns.refund');
        $r->get('/m/returns/setup', [Controller::class, 'setup'], 'returns.manage');
        $r->post('/m/returns/setup', [Controller::class, 'saveSetup'], 'returns.manage');
        $r->post('/m/returns/setup/test', [Controller::class, 'testProvider'], 'returns.manage');
        $r->get('/m/returns/giftcards', [Controller::class, 'giftcards'], 'returns.giftcards');
        $r->post('/m/returns/giftcards', [Controller::class, 'giftcardIssue'], 'returns.giftcards');
        $r->get('/m/returns/giftcards/lookup', [Controller::class, 'giftcardLookup']);   // returns.giftcards ή returns.refund
        $r->get('/m/returns/giftcards/{id}', [Controller::class, 'giftcard'], 'returns.giftcards');
        $r->post('/m/returns/giftcards/{id}', [Controller::class, 'giftcardMove'], 'returns.giftcards');
        $r->get('/m/returns/payments', [Controller::class, 'payments'], 'returns.collect');
        $r->post('/m/returns/payments', [Controller::class, 'paymentStore'], 'returns.collect');
        $r->post('/m/returns/payments/{pid}', [Controller::class, 'paymentAction'], 'returns.collect');
        $r->post('/m/returns/setup/devices', [Controller::class, 'wrappDevices'], 'returns.manage');
        $r->get('/m/returns/close', [Controller::class, 'cashClose'], 'returns.close');
        $r->post('/m/returns/close', [Controller::class, 'cashCloseStore'], 'returns.close');
        $r->get('/m/returns/close.csv', [Controller::class, 'cashCloseCsv'], 'returns.close');
        // Δημόσιες διευθύνσεις παρόχων: κλειδί {εταιρεία}.{token}, ελέγχεται στον controller
        $r->get('/hooks/returns/{key}/viva', [Controller::class, 'vivaVerify'], null, true);
        $r->hook('/hooks/returns/{key}/viva', [Controller::class, 'vivaHook']);
        $r->hook('/hooks/returns/{key}/wrapp', [Controller::class, 'wrappHook']);
        $r->get('/hooks/returns/{key}/paypal/{token}', [Controller::class, 'paypalReturn'], null, true);
        $r->get('/m/returns/{id}', [Controller::class, 'show']);   // returns.run ή returns.refund (έλεγχος στον controller)
        $r->post('/m/returns/{id}/scan', [Controller::class, 'scan'], 'returns.run');
        $r->post('/m/returns/{id}/lines', [Controller::class, 'saveLines'], 'returns.run');
        $r->post('/m/returns/{id}/receive', [Controller::class, 'receive'], 'returns.run');
        $r->post('/m/returns/{id}/inspect', [Controller::class, 'inspect'], 'returns.run');
        $r->post('/m/returns/{id}/reopen', [Controller::class, 'reopen'], 'returns.run');
        $r->post('/m/returns/{id}/cancel', [Controller::class, 'cancel'], 'returns.run');
        $r->post('/m/returns/{id}/erp', [Controller::class, 'sendErp'], 'returns.run');
        $r->post('/m/returns/{id}/refund', [Controller::class, 'addRefund'], 'returns.refund');
        $r->post('/m/returns/{id}/refund/{rid}', [Controller::class, 'refundAction'], 'returns.refund');
        $r->post('/m/returns/{id}/note', [Controller::class, 'note']);   // returns.run ή returns.refund (έλεγχος στον controller)
    },
    'migrations' => [
        1 => [
            static function (App\Core\Db $db): void {
                $pk = $db->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
                $tail = $db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
                $txt = $db->driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
                // Μία επιστροφή (ή αλλαγή) ανά δέμα / αίτημα πελάτη
                $db->pdo->exec("CREATE TABLE rt_returns (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, code VARCHAR(20) NOT NULL,
                    findoc BIGINT NULL, fincode VARCHAR(40) NULL, customer_name VARCHAR(200) NULL, phone VARCHAR(40) NULL, email VARCHAR(160) NULL,
                    payment_name VARCHAR(100) NULL, kind VARCHAR(10) NOT NULL DEFAULT 'return', status VARCHAR(12) NOT NULL DEFAULT 'requested',
                    tracking VARCHAR(60) NULL, channel VARCHAR(20) NULL, note $txt NULL,
                    items_value DECIMAL(12,2) NOT NULL DEFAULT 0, exchange_value DECIMAL(12,2) NOT NULL DEFAULT 0, shipping_refund DECIMAL(12,2) NOT NULL DEFAULT 0,
                    fee DECIMAL(12,2) NOT NULL DEFAULT 0, due DECIMAL(12,2) NOT NULL DEFAULT 0, refunded DECIMAL(12,2) NOT NULL DEFAULT 0,
                    erp_status VARCHAR(12) NULL, erp_doc VARCHAR(60) NULL, erp_findoc VARCHAR(40) NULL, erp_error $txt NULL, outbox_id INTEGER NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL, received_at DATETIME NULL, received_by INTEGER NULL,
                    inspected_at DATETIME NULL, inspected_by INTEGER NULL, closed_at DATETIME NULL, updated_at DATETIME NULL)" . $tail);
                $db->pdo->exec('CREATE UNIQUE INDEX ux_rt_returns_code ON rt_returns (tenant_id, code)');
                $db->pdo->exec('CREATE INDEX ix_rt_returns_s ON rt_returns (tenant_id, status)');
                $db->pdo->exec('CREATE INDEX ix_rt_returns_o ON rt_returns (tenant_id, findoc)');
                // Είδη της επιστροφής: λόγος, κατάσταση, επιστροφή στο ράφι, αλλαγή με άλλο μέγεθος / χρώμα
                $db->pdo->exec("CREATE TABLE rt_lines (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, return_id INTEGER NOT NULL, mtrlines BIGINT NULL,
                    mtrl BIGINT NULL, erp_mtrl BIGINT NULL, dim1 VARCHAR(20) NULL, dim2 VARCHAR(20) NULL, dim3 VARCHAR(20) NULL,
                    item_code VARCHAR(60) NULL, item_name VARCHAR(255) NULL, barcode VARCHAR(60) NULL, model_code VARCHAR(60) NULL,
                    color VARCHAR(60) NULL, size VARCHAR(30) NULL, image_url VARCHAR(500) NULL, bin VARCHAR(160) NULL,
                    qty_sold DECIMAL(12,3) NOT NULL DEFAULT 0, qty DECIMAL(12,3) NOT NULL DEFAULT 0, qty_scanned DECIMAL(12,3) NOT NULL DEFAULT 0,
                    price DECIMAL(12,4) NOT NULL DEFAULT 0, reason VARCHAR(30) NULL, cond VARCHAR(12) NULL, restock INTEGER NOT NULL DEFAULT 1,
                    exchange_mtrl BIGINT NULL, exchange_label VARCHAR(160) NULL, exchange_price DECIMAL(12,4) NULL, note VARCHAR(250) NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_rt_lines_r ON rt_lines (tenant_id, return_id)');
                // Επιστροφές χρημάτων: μία ή περισσότερες ανά επιστροφή (π.χ. μέρος σε gift card, μέρος σε μετρητά)
                $db->pdo->exec("CREATE TABLE rt_refunds (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, return_id INTEGER NOT NULL, method VARCHAR(30) NOT NULL,
                    amount DECIMAL(12,2) NOT NULL, bonus DECIMAL(12,2) NOT NULL DEFAULT 0, status VARCHAR(12) NOT NULL, reference VARCHAR(120) NULL, details $txt NULL,
                    provider_ref VARCHAR(120) NULL, giftcard_id INTEGER NULL, error $txt NULL, needs_approval INTEGER NOT NULL DEFAULT 0,
                    approved_by INTEGER NULL, approved_at DATETIME NULL, created_by INTEGER NULL, created_at DATETIME NOT NULL, done_by INTEGER NULL, done_at DATETIME NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_rt_refunds_r ON rt_refunds (tenant_id, return_id)');
                $db->pdo->exec('CREATE INDEX ix_rt_refunds_s ON rt_refunds (tenant_id, status, method)');
                // Gift cards και κινήσεις υπολοίπου
                $db->pdo->exec("CREATE TABLE rt_giftcards (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, code VARCHAR(40) NOT NULL, balance DECIMAL(12,2) NOT NULL DEFAULT 0,
                    initial DECIMAL(12,2) NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'active', customer_name VARCHAR(200) NULL, email VARCHAR(160) NULL,
                    phone VARCHAR(40) NULL, expires_at DATE NULL, source VARCHAR(12) NULL, external INTEGER NOT NULL DEFAULT 0, note VARCHAR(250) NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL)" . $tail);
                $db->pdo->exec('CREATE UNIQUE INDEX ux_rt_giftcards ON rt_giftcards (tenant_id, code)');
                $db->pdo->exec("CREATE TABLE rt_gc_moves (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, card_id INTEGER NOT NULL, at DATETIME NOT NULL, type VARCHAR(12) NOT NULL,
                    amount DECIMAL(12,2) NOT NULL, balance_after DECIMAL(12,2) NOT NULL, ref VARCHAR(60) NULL, user_id INTEGER NULL, note VARCHAR(250) NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_rt_gc_moves ON rt_gc_moves (tenant_id, card_id)');
                // Χρονολόγιο κάθε επιστροφής
                $db->pdo->exec("CREATE TABLE rt_log (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, return_id INTEGER NOT NULL, at DATETIME NOT NULL, user_id INTEGER NULL,
                    type VARCHAR(30) NOT NULL, text VARCHAR(500) NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_rt_log ON rt_log (tenant_id, return_id)');
            },
        ],
        // Η θέση έρχεται από τη γραμμή παραγγελίας, όπου ένα είδος μπορεί να έχει πολλές θέσεις («D3A / D3B / D2AK1…», έως 160)
        2 => [
            static function (App\Core\Db $db): void {
                if ($db->driver === 'mysql') {
                    $db->pdo->exec('ALTER TABLE rt_lines MODIFY bin VARCHAR(160) NULL');
                }
            },
        ],
        // Εισπράξεις: POS (Wrapp), συνδέσμοι Viva / IRIS / PayPal, επιτόπου
        3 => [
            static function (App\Core\Db $db): void {
                $pk = $db->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
                $tail = $db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
                $txt = $db->driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
                $db->pdo->exec("CREATE TABLE rt_payments (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, return_id INTEGER NULL, findoc BIGINT NULL, method VARCHAR(20) NOT NULL,
                    amount DECIMAL(12,2) NOT NULL, title VARCHAR(200) NULL, status VARCHAR(12) NOT NULL DEFAULT 'waiting', token VARCHAR(32) NOT NULL,
                    provider_ref VARCHAR(120) NULL, txn VARCHAR(120) NULL, url VARCHAR(500) NULL, reference VARCHAR(120) NULL,
                    customer_name VARCHAR(100) NULL, email VARCHAR(160) NULL, phone VARCHAR(40) NULL, details $txt NULL, error VARCHAR(500) NULL,
                    created_by INTEGER NULL, created_at DATETIME NOT NULL, done_by INTEGER NULL, done_at DATETIME NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_rt_payments_ret ON rt_payments (tenant_id, return_id)');
                $db->pdo->exec('CREATE INDEX ix_rt_payments_ref ON rt_payments (tenant_id, provider_ref)');
                $db->pdo->exec('CREATE INDEX ix_rt_payments_st ON rt_payments (tenant_id, status)');
            },
        ],
        // Ημερήσιο κλείσιμο ταμείου
        4 => [
            static function (App\Core\Db $db): void {
                $pk = $db->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
                $tail = $db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
                $txt = $db->driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
                $db->pdo->exec("CREATE TABLE rt_closes (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, day VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'closed',
                    opening DECIMAL(12,2) NOT NULL DEFAULT 0, cash_in DECIMAL(12,2) NOT NULL DEFAULT 0, cash_out DECIMAL(12,2) NOT NULL DEFAULT 0,
                    cash_expected DECIMAL(12,2) NOT NULL DEFAULT 0, cash_counted DECIMAL(12,2) NOT NULL DEFAULT 0, cash_diff DECIMAL(12,2) NOT NULL DEFAULT 0,
                    deposit DECIMAL(12,2) NOT NULL DEFAULT 0, carry DECIMAL(12,2) NOT NULL DEFAULT 0, pos_diff DECIMAL(12,2) NOT NULL DEFAULT 0,
                    total_in DECIMAL(12,2) NOT NULL DEFAULT 0, total_out DECIMAL(12,2) NOT NULL DEFAULT 0, moves INTEGER NOT NULL DEFAULT 0, data $txt NULL, note $txt NULL,
                    closed_by INTEGER NULL, closed_at DATETIME NULL, reopened_by INTEGER NULL, reopened_at DATETIME NULL)" . $tail);
                $db->pdo->exec('CREATE UNIQUE INDEX ux_rt_closes_day ON rt_closes (tenant_id, day)');
                $db->pdo->exec('CREATE INDEX ix_rt_payments_done ON rt_payments (tenant_id, status, done_at)');
                $db->pdo->exec('CREATE INDEX ix_rt_refunds_done ON rt_refunds (tenant_id, status, done_at)');
            },
        ],
    ],
    'tables' => ['rt_returns', 'rt_lines', 'rt_refunds', 'rt_giftcards', 'rt_gc_moves', 'rt_log', 'rt_payments', 'rt_closes'],
];
