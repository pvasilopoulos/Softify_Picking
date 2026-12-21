<?php
declare(strict_types=1);

use Modules\Menus\Controller;

// Module «Menu builder» — βλ. App\Core\Modules για τα πεδία και App\Core\Menu για τη μορφή του μενού.
return [
    'name' => 'Menu builder',
    'description' => 'Δικά σας μενού με drag & drop: ομάδες, υπο-ομάδες, σύνδεσμοι, footer. Ανάθεση σε όλη την εταιρεία, σε ρόλους ή σε χρήστες, με προεπισκόπηση και ιστορικό.',
    'icon' => 'menu',
    'version' => '1.0',
    'author' => 'Softify',
    'default' => false,
    'perm_groups' => [
        'menus' => ['Menu builder', [
            'menus.manage' => 'Menu builder: δημιουργία μενού και ανάθεση σε εταιρεία, ρόλους, χρήστες',
        ]],
    ],
    'settings' => [
        ['menus', 'menu', 'Μενού', 'Menu builder · αναθέσεις', '@menus/settings', 'station'],
    ],
    'routes' => static function (App\Core\Router $r): void {
        $r->get('/m/menus', [Controller::class, 'index'], 'menus.manage');
        $r->post('/m/menus/new', [Controller::class, 'create'], 'menus.manage');
        $r->post('/m/menus/import', [Controller::class, 'import'], 'menus.manage');
        $r->post('/m/menus/assign', [Controller::class, 'assign'], 'menus.manage');
        $r->post('/m/menus/preview', [Controller::class, 'preview'], 'menus.manage');
        $r->get('/m/menus/{id}', [Controller::class, 'edit'], 'menus.manage');
        $r->post('/m/menus/{id}', [Controller::class, 'save'], 'menus.manage');
        $r->post('/m/menus/{id}/delete', [Controller::class, 'delete'], 'menus.manage');
        $r->post('/m/menus/{id}/duplicate', [Controller::class, 'duplicate'], 'menus.manage');
        $r->post('/m/menus/{id}/copy', [Controller::class, 'copy'], 'menus.manage');
        $r->get('/m/menus/{id}/export', [Controller::class, 'export'], 'menus.manage');
        $r->get('/m/menus/{id}/version/{vid}', [Controller::class, 'version'], 'menus.manage');
    },
    // Το μενού του χρήστη: χρήστης → ρόλος → εταιρεία → προεπιλογή εφαρμογής
    'menu_provider' => static fn(array $u): ?array => \Modules\Menus\Store::forUser($u),
    'migrations' => [
        1 => [
            static function (App\Core\Db $db): void {
                $pk = $db->driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
                $tail = $db->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
                $db->pdo->exec("CREATE TABLE mn_menus (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, name VARCHAR(80) NOT NULL,
                    side TEXT NOT NULL, foot TEXT NULL, opts TEXT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, updated_by INTEGER NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_mn_menus_t ON mn_menus (tenant_id)');
                // Ανάθεση: scope tenant (ref = '*'), role (ref = κωδικός ρόλου), user (ref = id χρήστη)
                $db->pdo->exec("CREATE TABLE mn_assign (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, scope VARCHAR(8) NOT NULL, ref VARCHAR(60) NOT NULL, menu_id INTEGER NOT NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_mn_assign_t ON mn_assign (tenant_id, scope, ref)');
                // Ιστορικό εκδόσεων κάθε μενού (επαναφορά από τον builder)
                $db->pdo->exec("CREATE TABLE mn_versions (id $pk, tenant_id INTEGER NOT NULL DEFAULT 1, menu_id INTEGER NOT NULL, name VARCHAR(80) NOT NULL,
                    side TEXT NOT NULL, foot TEXT NULL, opts TEXT NULL, created_at DATETIME NOT NULL, user_id INTEGER NULL, note VARCHAR(120) NULL)" . $tail);
                $db->pdo->exec('CREATE INDEX ix_mn_versions_m ON mn_versions (tenant_id, menu_id)');
            },
        ],
    ],
    'tables' => ['mn_menus', 'mn_assign', 'mn_versions'],
];
