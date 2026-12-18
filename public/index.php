<?php
declare(strict_types=1);

// Ενσωματωμένος server PHP: τα στατικά αρχεία σερβίρονται απευθείας
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\HttpError;
use App\Core\Installer;
use App\Core\Router;

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
session_name('mys2');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();

// Οδηγός εγκατάστασης (π.χ. πρώτο άνοιγμα σε Plesk): όσο δεν υπάρχει config/config.php δεν αγγίζεται βάση
if (\App\Services\Setup::active()) {
    header('Cache-Control: no-store');
    if ((rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/') !== '/setup') {
        redirect('/setup');
    }
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!hash_equals(csrf_token(), (string) ($_POST['_csrf'] ?? ''))) {
                redirect('/setup');
            }
            echo (new \App\Controllers\SetupController())->post();
        } else {
            echo (new \App\Controllers\SetupController())->show();
        }
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        echo '<h1>Σφάλμα εγκατάστασης</h1><p>' . htmlspecialchars($e->getMessage()) . '</p>';
    }
    exit;
}

$t0 = microtime(true);
register_shutdown_function(static function () use ($t0) {
    try {
        App\Core\Audit::request($_SERVER['REQUEST_METHOD'] ?? 'GET', rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/', Router::$perm, http_response_code() ?: 200, (microtime(true) - $t0) * 1000);
    } catch (Throwable) {
    }
});
try {
    // Εταιρεία (tenant) της συνεδρίας· πριν τη σύνδεση: η εταιρεία που θυμάται η συσκευή (ή η κύρια)
    $tid = (int) ($_SESSION['tid'] ?? 0);
    if ($tid === 0 && !empty($_COOKIE['mys_co'])) {
        $tid = (int) (\App\Core\Tenant::byCode((string) $_COOKIE['mys_co'])['id'] ?? 0);
    }
    \App\Core\Tenant::set($tid ?: 1);
    $tr = \App\Core\Tenant::row();
    if (!$tr || !(int) $tr['active']) {
        // απενεργοποιημένη / διαγραμμένη εταιρεία: αποσύνδεση
        $_SESSION = [];
        \App\Core\Tenant::set(1);
    }
    Installer::ensure();
    $r = new Router();
    require ROOT . '/app/routes.php';
    echo $r->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
} catch (HttpError $e) {
    http_response_code($e->status);
    if (is_json_request()) {
        json_out(['ok' => false, 'error' => $e->getMessage()], $e->status);
    }
    echo view('error', ['title' => 'Σφάλμα', 'code' => $e->status, 'message' => $e->getMessage()], user() ? 'app' : 'blank');
} catch (Throwable $e) {
    error_log((string) $e);
    $msg = App::config('app.debug') ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')' : 'Παρουσιάστηκε σφάλμα.';
    http_response_code(500);
    if (is_json_request()) {
        json_out(['ok' => false, 'error' => $msg], 500);
    }
    echo view('error', ['title' => 'Σφάλμα', 'code' => 500, 'message' => $msg], 'blank');
}
