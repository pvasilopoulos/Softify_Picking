<?php
declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\ExecuteController;
use App\Controllers\OrdersController;
use App\Controllers\PickingController;
use App\Controllers\SettingsController;
use App\Controllers\UsersController;

/** @var App\Core\Router $r */
$r->get('/brand/logo', static fn() => \App\Core\Brand::serveLogo(), public: true);
$r->get('/login', [AuthController::class, 'form'], public: true);
$r->post('/login', [AuthController::class, 'login'], public: true);
$r->post('/logout', [AuthController::class, 'logout']);
$r->post('/switch-tenant', [AuthController::class, 'switchTenant']);
$r->get('/', static fn() => redirect(can('dashboard.view') ? '/dashboard' : (can('orders.view') ? '/orders' : '/pick')));
$r->get('/dashboard', [App\Controllers\DashboardController::class, 'index'], 'dashboard.view');
$r->get('/live', [App\Controllers\LiveController::class, 'poll']);   // ζωντανή ενημέρωση (κάθε συνδεδεμένος χρήστης)

$r->get('/orders', [OrdersController::class, 'index'], 'orders.view');
$r->get('/orders/export', [OrdersController::class, 'export'], 'orders.view');
$r->get('/orders/{findoc}', [OrdersController::class, 'show'], 'orders.view');
$r->get('/img/item/{mtrl}', [App\Controllers\ItemImageController::class, 'show']);
$r->post('/orders/sync', [OrdersController::class, 'sync'], 'orders.sync');
$r->post('/orders/sync/status', [OrdersController::class, 'syncStatus'], 'orders.view');
$r->post('/orders/sync/approve-close', [OrdersController::class, 'approveClose'], 'orders.sync');
$r->post('/orders/columns', [OrdersController::class, 'saveColumns'], 'orders.view');
$r->post('/batches', [OrdersController::class, 'createBatch'], 'batches.create');
$r->post('/batches/next', [OrdersController::class, 'nextBatch'], 'batches.create');

$r->get('/execute', [ExecuteController::class, 'index'], 'execute.run');
$r->get('/execute/batch/{id}', [ExecuteController::class, 'batch'], 'execute.run');
$r->post('/execute/{findoc}', [ExecuteController::class, 'run'], 'execute.run');
$r->post('/execute/batch/{id}/pulse', [ExecuteController::class, 'pulse'], 'execute.run');
$r->post('/execute/batch/{id}/leave', [ExecuteController::class, 'leave'], 'execute.run');
$r->post('/execute/batch/{id}/release', [ExecuteController::class, 'release'], 'execute.run');

$r->get('/pick', [PickingController::class, 'index'], 'picking.run');
$r->get('/pick/{id}', [PickingController::class, 'show'], 'picking.run');
$r->get('/pick/{id}/print', [PickingController::class, 'printList'], 'picking.run');
$r->get('/pick/{id}/state', [PickingController::class, 'state'], 'picking.run');
$r->post('/pick/{id}/scan', [PickingController::class, 'scan'], 'picking.run');
$r->post('/pick/{id}/shortage', [PickingController::class, 'shortage'], 'picking.run');
$r->post('/pick/{id}/undo', [PickingController::class, 'undo'], 'picking.run');
$r->post('/pick/{id}/all', [PickingController::class, 'all'], 'picking.run');
$r->post('/pick/{id}/take', [PickingController::class, 'take'], 'picking.run');
$r->post('/pick/{id}/finish', [PickingController::class, 'finish'], 'picking.run');
$r->post('/pick/{id}/delete', [PickingController::class, 'delete'], 'batches.delete');
$r->post('/pick/{id}/restore', [PickingController::class, 'restore'], 'batches.restore');
$r->post('/execute/{findoc}/unbatch', [ExecuteController::class, 'unbatch'], 'execute.run');
$r->get('/unbatch', [App\Controllers\UnbatchController::class, 'index'], 'execute.run');
$r->post('/unbatch/check', [App\Controllers\UnbatchController::class, 'check'], 'execute.run');
$r->post('/unbatch', [App\Controllers\UnbatchController::class, 'run'], 'execute.run');
$r->get('/unbatch/print', [App\Controllers\UnbatchController::class, 'printList'], 'execute.run');
$r->post('/execute/{findoc}/check', [ExecuteController::class, 'check'], 'execute.run');
$r->get('/reports/daily.pdf', [App\Controllers\ReportController::class, 'pdf'], 'settings.manage');
$r->post('/reports/send', [App\Controllers\ReportController::class, 'send'], 'settings.manage');
$r->post('/settings/mail-test', [App\Controllers\ReportController::class, 'mailTest'], 'settings.manage');
$r->get('/settings', [SettingsController::class, 'index'], 'settings.manage');
$r->post('/settings', [SettingsController::class, 'save'], 'settings.manage');
$r->post('/settings/test', [SettingsController::class, 'test'], 'settings.manage');
$r->post('/settings/series', [SettingsController::class, 'series'], 'settings.manage');
$r->get('/shortages/{findoc}', [App\Controllers\ShortagesController::class, 'show'], 'stock.issues');
$r->post('/shortages/{findoc}', [App\Controllers\ShortagesController::class, 'decide'], 'stock.issues');
$r->post('/shortages/{findoc}/sent', [App\Controllers\ShortagesController::class, 'sent'], 'stock.issues');
$r->get('/settings/export', [SettingsController::class, 'export'], 'settings.manage');
$r->post('/settings/rule-preview', [SettingsController::class, 'rulePreview'], 'settings.manage');
$r->post('/settings/api-preview', [SettingsController::class, 'apiPreview'], 'settings.manage');
$r->get('/soft1', [SettingsController::class, 'monitor'], 'soft1.monitor');
$r->get('/soft1/log/{id}', [SettingsController::class, 'logEntry'], 'soft1.monitor');
$r->post('/soft1/jobs/{id}', [SettingsController::class, 'resolve'], 'execute.run');
$r->post('/soft1/sync-now', [SettingsController::class, 'syncNow'], 'orders.sync');

$r->get('/users', [UsersController::class, 'index'], 'users.manage');
$r->get('/users/new', [UsersController::class, 'form'], 'users.manage');
$r->get('/users/{id}', [UsersController::class, 'form'], 'users.manage');
$r->post('/users', [UsersController::class, 'save'], 'users.manage');
$r->get('/print/label/{findoc}', [App\Controllers\PrintController::class, 'label'], 'execute.run');
$r->get('/print/slip/{findoc}', [App\Controllers\PrintController::class, 'slip'], 'execute.run');
$r->get('/print/batch/{id}/labels', [App\Controllers\PrintController::class, 'batchLabels'], 'execute.run');
$r->post('/settings/carriers/{code}/test', [App\Controllers\CarriersController::class, 'test'], 'settings.manage');
$r->post('/carriers/geniki/close', [App\Controllers\CarriersController::class, 'genikiClose'], 'execute.run');
$r->post('/carriers/acs/pickup-list', [App\Controllers\CarriersController::class, 'acsPickup'], 'execute.run');
$r->get('/carriers/acs/pickup-list/{no}', [App\Controllers\CarriersController::class, 'acsPickupFile'], 'execute.run');
$r->post('/vouchers/{findoc}/cancel', [App\Controllers\ExecuteController::class, 'cancelVoucher'], 'execute.run');
$r->get('/print/doc/{findoc}', [App\Controllers\PrintController::class, 'doc'], 'execute.run');
$r->post('/execute/{findoc}/convert', [ExecuteController::class, 'convert'], 'execute.run');
$r->post('/execute/{findoc}/voucher', [ExecuteController::class, 'voucher'], 'execute.run');
$r->post('/execute/{findoc}/carrier', [ExecuteController::class, 'carrier'], 'execute.run');
$r->post('/execute/{findoc}/softone', [ExecuteController::class, 'softone'], 'execute.run');
$r->get('/help/{doc}', [App\Controllers\HelpController::class, 'show']);   // κάθε συνδεδεμένος χρήστης
$r->get('/print/qz/cert', [App\Controllers\PrintController::class, 'qzCert']);
$r->post('/print/qz/sign', [App\Controllers\PrintController::class, 'qzSign']);
$r->post('/settings/qz-cert', [SettingsController::class, 'qzCert'], 'settings.manage');
$r->get('/settings/qz-cert/download', [SettingsController::class, 'qzCertDownload'], 'settings.manage');
$r->get('/stock', [App\Controllers\StockController::class, 'index'], 'orders.view');
$r->get('/issues', [App\Controllers\IssuesController::class, 'index'], 'stock.issues');
$r->post('/issues/resolve', [App\Controllers\IssuesController::class, 'resolve'], 'stock.issues');
$r->post('/issues/count', [App\Controllers\IssuesController::class, 'count'], 'stock.issues');
$r->post('/issues/counts/{id}/send', [App\Controllers\IssuesController::class, 'approve'], 'stock.adjust');
$r->post('/issues/counts/{id}/reject', [App\Controllers\IssuesController::class, 'reject'], 'stock.adjust');
$r->get('/stock/export', [App\Controllers\StockController::class, 'export'], 'orders.view');
$r->get('/stock/stores', [App\Controllers\StockController::class, 'stores'], 'orders.view');
$r->get('/stock/stores/export', [App\Controllers\StockController::class, 'storesExport'], 'orders.view');
$r->post('/stock/transfers', [App\Controllers\StockController::class, 'transfer'], 'stock.transfer');
$r->get('/stock/transfers/{id}/print', [App\Controllers\StockController::class, 'transferPrint'], 'orders.view');
$r->post('/stock/transfers/{id}/resend', [App\Controllers\StockController::class, 'transferResend'], 'stock.transfer');
$r->post('/stock/transfers/{id}/cancel', [App\Controllers\StockController::class, 'transferCancel'], 'stock.transfer');
$r->get('/print/test/{kind}', [App\Controllers\PrintController::class, 'test']);

// Σταθμοί εργασίας: αυτόματη αναγνώριση (QZ Tray / IP) και εγκατάσταση QZ Tray
$r->post('/ws/detect', [App\Controllers\WorkstationController::class, 'detect']);
$r->post('/ws/pick', [App\Controllers\WorkstationController::class, 'pick']);
$r->get('/settings/qz/setup', [App\Controllers\WorkstationController::class, 'setupCmd'], 'settings.manage');
$r->get('/qz/setup/{token}.ps1', [App\Controllers\WorkstationController::class, 'setupScript'], public: true);

// Λογαριασμός, ρόλοι, συνδέσεις & τερματικά, audit, άδεια χρήσης
use App\Controllers\SecurityController;

$r->get('/account/password', [AuthController::class, 'account']);
$r->post('/account/password', [AuthController::class, 'savePassword']);
$r->post('/account/sessions/others', [AuthController::class, 'endOtherSessions']);
$r->post('/account/prefs/reset', [AuthController::class, 'resetPrefs']);
$r->post('/account/nav', [AuthController::class, 'saveNav']);
$r->get('/roles', [SecurityController::class, 'roles'], 'roles.manage');
$r->get('/roles/new', [SecurityController::class, 'role'], 'roles.manage');
$r->get('/roles/{code}', [SecurityController::class, 'role'], 'roles.manage');
$r->post('/roles', [SecurityController::class, 'saveRole'], 'roles.manage');
$r->post('/roles/matrix', [SecurityController::class, 'saveMatrix'], 'roles.manage');
$r->post('/roles/{code}/delete', [SecurityController::class, 'deleteRole'], 'roles.manage');
$r->get('/sessions', [SecurityController::class, 'sessions'], 'sessions.manage');
$r->post('/sessions/live', [SecurityController::class, 'sessionsLive'], 'sessions.manage');
$r->post('/sessions/{id}/kick', [SecurityController::class, 'kick'], 'sessions.manage');
$r->post('/terminals/{id}', [SecurityController::class, 'terminal'], 'sessions.manage');
$r->get('/audit', [SecurityController::class, 'audit'], 'audit.view');
$r->get('/audit/export', [SecurityController::class, 'auditCsv'], 'audit.view');
$r->get('/tenants', [App\Controllers\TenantsController::class, 'index'], 'tenants.manage');
$r->post('/tenants', [App\Controllers\TenantsController::class, 'create'], 'tenants.manage');
$r->post('/tenants/access', [App\Controllers\TenantsController::class, 'accessSave'], 'tenants.manage');
$r->post('/tenants/access/{id}/delete', [App\Controllers\TenantsController::class, 'accessDelete'], 'tenants.manage');
$r->post('/tenants/{id}', [App\Controllers\TenantsController::class, 'update'], 'tenants.manage');
$r->get('/tenants/{id}/license', [App\Controllers\TenantsController::class, 'licensePage'], 'tenants.manage');
$r->post('/tenants/{id}/license', [App\Controllers\TenantsController::class, 'license'], 'tenants.manage');
$r->get('/tenants/{id}/roles/new', [App\Controllers\TenantsController::class, 'roleNew'], 'tenants.manage');
$r->get('/tenants/{id}/roles/{code}', [App\Controllers\TenantsController::class, 'role'], 'tenants.manage');
$r->post('/tenants/{id}/roles', [App\Controllers\TenantsController::class, 'roleSave'], 'tenants.manage');
$r->post('/tenants/{id}/roles/{code}/delete', [App\Controllers\TenantsController::class, 'roleDelete'], 'tenants.manage');
$r->post('/tenants/{id}/users/{user}/role', [App\Controllers\TenantsController::class, 'userRole'], 'tenants.manage');
$r->post('/tenants/{id}/users/{user}/active', [App\Controllers\TenantsController::class, 'userActive'], 'tenants.manage');
$r->post('/tenants/{id}/password', [App\Controllers\TenantsController::class, 'password'], 'tenants.manage');
$r->post('/tenants/{id}/brand', [App\Controllers\TenantsController::class, 'brand'], 'tenants.manage');
$r->get('/tenants/{id}/logo', [App\Controllers\TenantsController::class, 'logo'], 'tenants.manage');
$r->post('/license/issuer/vault', [SecurityController::class, 'issuerVault'], 'license.issue');
$r->post('/license/issuer/generate', [SecurityController::class, 'issuerGenerate'], 'license.issue');
$r->post('/license/issuer/vault/remove', [SecurityController::class, 'issuerVaultRemove'], 'license.issue');
$r->get('/license', [SecurityController::class, 'license']);   // license.manage ή license.issue (έλεγχος στον controller)
$r->post('/license', [SecurityController::class, 'saveLicense'], 'license.manage');
$r->post('/license/policy', [SecurityController::class, 'savePolicy'], 'license.manage');
$r->post('/license/issuer/auth', [SecurityController::class, 'issuerAuth'], 'license.issue');
$r->post('/license/issuer/lock', [SecurityController::class, 'issuerLock'], 'license.issue');
$r->post('/license/issuer/issue', [SecurityController::class, 'issuerIssue'], 'license.issue');
$r->post('/license/plans', [SecurityController::class, 'issuerPlans'], 'license.issue');
$r->post('/license/issuer/verify', [SecurityController::class, 'issuerVerify'], 'license.issue');


// Modules (modules/<κωδικός>/module.php): τα routes τους δίνουν 404 όσο το module δεν είναι ενεργό
App\Core\Modules::routes($r);
