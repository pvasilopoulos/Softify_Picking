<?php
declare(strict_types=1);

namespace App\Core;

/** Routes με παραμέτρους {id}, δικαίωμα ανά route και CSRF σε κάθε POST. */
final class Router
{
    private array $routes = [];

    public function get(string $path, callable|array $h, ?string $perm = null, bool $public = false): void
    {
        $this->routes[] = ['GET', $path, $h, $perm, $public];
    }

    public function post(string $path, callable|array $h, ?string $perm = null, bool $public = false): void
    {
        $this->routes[] = ['POST', $path, $h, $perm, $public];
    }

    public function dispatch(string $method, string $uri): string
    {
        $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') ?: '/';
        foreach ($this->routes as [$m, $pattern, $h, $perm, $public]) {
            $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
            if ($m !== $method || !preg_match($re, $path, $mm)) {
                continue;
            }
            if (!$public && !Auth::user()) {
                if (is_json_request()) {
                    abort(401, 'Η σύνδεση έληξε.');
                }
                $_SESSION['intended'] = $method === 'GET' ? $uri : null;
                redirect('/login');
            }
            if ($method === 'POST') {
                $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
                if (!hash_equals(csrf_token(), (string) $token)) {
                    abort(419);
                }
            }
            if ($perm !== null && !Auth::can($perm)) {
                abort(403);
            }
            $args = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
            if (is_array($h)) {
                $h = [new $h[0](), $h[1]];
            }
            return (string) $h(...$args);
        }
        abort(404);
    }
}
