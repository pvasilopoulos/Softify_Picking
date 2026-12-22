<?php
declare(strict_types=1);

namespace App\Core;

/** Routes με παραμέτρους {id}, δικαίωμα ανά route και CSRF σε κάθε POST. */
final class Router
{
    private array $routes = [];
    /** Module που δηλώνει routes αυτή τη στιγμή (null = εφαρμογή) */
    private ?string $module = null;
    /** Δικαίωμα του route που εξυπηρετήθηκε (για το audit) */
    public static ?string $perm = null;
    /** Σελίδες που επιτρέπονται όσο ο χρήστης πρέπει να αλλάξει κωδικό */
    private const MUST_CHANGE_OK = ['/account/password', '/logout'];

    public function get(string $path, callable|array $h, ?string $perm = null, bool $public = false): void
    {
        $this->routes[] = ['GET', $path, $h, $perm, $public, $this->module];
    }

    public function post(string $path, callable|array $h, ?string $perm = null, bool $public = false): void
    {
        $this->routes[] = ['POST', $path, $h, $perm, $public, $this->module];
    }

    /**
     * Webhook παρόχου (PayPal / Viva / Wrapp…): δημόσιο POST χωρίς CSRF. Ο handler ελέγχει μόνος του το κλειδί της διεύθυνσης
     * και την υπογραφή του αιτήματος, και ορίζει την εταιρεία.
     */
    public function hook(string $path, callable|array $h): void
    {
        $this->routes[] = ['POST', $path, $h, null, true, $this->module, true];
    }

    /** Routes ενός module: δίνουν 404 όσο το module δεν είναι ενεργό στην εταιρεία. */
    public function module(string $code, callable $register): void
    {
        $prev = $this->module;
        $this->module = $code;
        try {
            $register($this);
        } finally {
            $this->module = $prev;
        }
    }

    public function dispatch(string $method, string $uri): string
    {
        $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/') ?: '/';
        foreach ($this->routes as $route) {
            [$m, $pattern, $h, $perm, $public, $module] = $route;
            $hook = !empty($route[6]);
            $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
            if ($m !== $method || !preg_match($re, $path, $mm)) {
                continue;
            }
            self::$perm = $perm;
            // Module ανενεργό: σαν να μην υπάρχει η σελίδα (οι δημόσιες σελίδες ελέγχουν μόνες τους, αφού ορίσουν την εταιρεία)
            if ($module !== null && !$public && !Modules::on($module)) {
                abort(404);
            }
            if (!$public && !Auth::user()) {
                if (Auth::$endedReason !== null && Auth::$endedReason !== 'missing') {
                    flash('error', 'Η σύνδεσή σας έκλεισε: ' . Sessions::endReasonText(Auth::$endedReason) . '.');
                }
                if (is_json_request()) {
                    abort(401, 'Η σύνδεση έληξε.');
                }
                $_SESSION['intended'] = $method === 'GET' ? $uri : null;
                redirect('/login');
            }
            if ($method === 'POST' && !$hook) {
                $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
                if (!hash_equals(csrf_token(), (string) $token)) {
                    abort(419);
                }
            }
            if (!$public && Auth::user() && (int) Auth::user()['must_change'] === 1 && !in_array($path, self::MUST_CHANGE_OK, true)) {
                if (is_json_request()) {
                    abort(403, 'Πρέπει πρώτα να αλλάξετε τον κωδικό σας.');
                }
                redirect('/account/password');
            }
            if ($perm !== null && !Auth::can($perm)) {
                Audit::log('access.denied', mb_substr($path, 0, 60), ['method' => $method, 'perm' => $perm], 'Άρνηση πρόσβασης: ' . Perms::label($perm), 'security', Perms::module($perm));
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
