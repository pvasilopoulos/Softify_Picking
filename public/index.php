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

try {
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
