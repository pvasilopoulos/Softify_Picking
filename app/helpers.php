<?php
declare(strict_types=1);

use App\Core\Auth;

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function input(string $key, mixed $default = null): mixed
{
    return $_POST[$key] ?? $_GET[$key] ?? $default;
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . csrf_token() . '">';
}

function abort(int $status, string $msg = ''): never
{
    throw new App\Core\HttpError($status, $msg);
}

function is_json_request(): bool
{
    return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Απόδοση view μέσα σε layout. */
function view(string $tpl, array $data = [], string $layout = 'app'): string
{
    $content = partial($tpl, $data);
    return partial('layouts/' . $layout, $data + ['content' => $content]);
}

function partial(string $tpl, array $data = []): string
{
    extract($data, EXTR_SKIP);
    ob_start();
    require \App\Core\Modules::view($tpl) ?? ROOT . '/views/' . $tpl . '.php';
    return (string) ob_get_clean();
}

function asset(string $path): string
{
    $file = ROOT . '/public/assets/' . $path;
    return '/assets/' . $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}

function can(string $perm): bool
{
    return Auth::can($perm);
}

function user(): ?array
{
    return Auth::user();
}

function money(mixed $v): string
{
    return number_format((float) $v, 2, ',', '.') . ' €';
}

function qty(mixed $v): string
{
    $f = (float) $v;
    return $f == (int) $f ? (string) (int) $f : number_format($f, 2, ',', '.');
}

function dt(?string $s, string $fmt = 'd/m H:i'): string
{
    return $s ? date($fmt, strtotime($s)) : '—';
}

/** «πριν από 5 λεπτά» */
function ago(?string $s): string
{
    if (!$s) {
        return '—';
    }
    $d = time() - strtotime($s);
    return match (true) {
        $d < 60 => 'μόλις τώρα',
        $d < 3600 => 'πριν ' . intdiv($d, 60) . '′',
        $d < 86400 => 'πριν ' . intdiv($d, 3600) . ' ώρ.',
        default => 'πριν ' . intdiv($d, 86400) . ' ημ.',
    };
}

/** Κουμπί επιστροφής στην αρχή της κεφαλίδας σελίδας (ίδια εμφάνιση παντού). */
function back_btn(string $href, string $label = 'Πίσω'): string
{
    return '<a class="btn back-btn" href="' . e($href) . '" title="' . e($label) . '">' . icon('arrow-l', 16) . '<span>' . e($label) . '</span></a>';
}

function icon(string $name, int $size = 18): string
{
    return App\Core\Icons::svg($name, $size);
}

function event(string $type, ?string $ref = null, array $data = []): void
{
    App\Core\Audit::log($type, $ref, $data);
}

/** Ετικέτα μεταφορέα: σύντομο όνομα + χρώμα του μεταφορέα (ή η περιγραφή του SoftOne αν δεν αντιστοιχίζεται). */
function carrier_tag(array $o): string
{
    static $cache = [];
    $key = ($o['carrier'] ?? '') . '|' . ($o['courier_code'] ?? '') . '|' . ($o['shipment_id'] ?? '') . '|' . ($o['courier_name'] ?? '');
    if (!isset($cache[$key])) {
        $code = \App\Carriers\Carriers::forOrder($o + ['courier_code' => null]);
        $raw = trim((string) ($o['courier_name'] ?? ''));
        if ($code !== null) {
            [$name, $color] = \App\Carriers\Carriers::all()[$code];
            // Σύντομα ονόματα μόνο αν δεν ορίσατε δικό σας
            if ($name === (\App\Carriers\Carriers::CATALOG[$code][0] ?? null)) {
                $name = ['STORE' => 'Κατάστημα', 'COURIERCENTER' => 'Courier Center', 'SKROUTZ' => 'Skroutz'][$code] ?? $name;
            }
            $cache[$key] = [$name, $color, $raw];
        } else {
            $cache[$key] = [$raw !== '' ? $raw : 'Χωρίς μεταφορέα', '', $raw];
        }
    }
    [$name, $color, $raw] = $cache[$key];
    return '<span class="ctag' . ($color ? '' : ' none') . '"' . ($raw !== '' && $raw !== $name ? ' title="' . e($raw) . '"' : '') . '>'
        . '<i' . ($color ? ' style="background:' . e($color) . '"' : '') . '></i><span>' . e($name) . '</span></span>';
}

/** Αριθμός παραγγελίας (OrderId) και FINDOC μαζί· αν το SoftOne δεν στείλει OrderId, φαίνεται «—». */
/** Γρήγορη αντιγραφή με κλικ: χαρακτηριστικά για στοιχείο με τιμή $v (ετικέτα για το μήνυμα). */
function cp_attr(?string $v, string $label = ''): string
{
    $v = trim((string) $v);
    return $v === '' ? '' : ' data-cp="' . e($v) . '" data-cp-label="' . e($label) . '" title="Κλικ για αντιγραφή' . ($label !== '' ? ': ' . e($label) : '') . '"';
}

function order_ids(array $o, bool $inline = false): string
{
    $findoc = (int) $o['findoc'];
    $no = (string) ($o['fincode'] ?? '');
    $hasNo = $no !== '' && $no !== (string) $findoc;
    return '<span class="oids' . ($inline ? ' inline' : '') . '">'
        . '<span class="oid"><i>Order</i><b class="num"' . ($hasNo ? cp_attr($no, 'Αριθμός παραγγελίας') : '') . '>' . ($hasNo ? e($no) : '—') . '</b></span>'
        . '<span class="fid"><i>FINDOC</i><b class="num"' . cp_attr((string) $findoc, 'FINDOC') . '>' . $findoc . '</b></span>'
        . '</span>';
}
/** Επιλογή στηλών (αποθηκεύεται ανά χρήστη): $which 'orders' ή 'lines', $all κλειδί → [ετικέτα, προεπιλογή]. */
/**
 * Μενού επιλογής στηλών (αποθήκευση ανά χρήστη).
 * @param array<string, array{0:string,1:bool}> $all
 * @param list<string> $locked ετικέτες στηλών που φαίνονται πάντα
 */
function column_picker(string $which, array $all, array $visible, array $locked = []): string
{
    $n = count(array_intersect(array_keys($all), $visible));
    $many = count($all) > 8;
    $h = '<details class="colpick" data-colpick="' . e($which) . '"><summary class="btn sm" title="Επιλογή στηλών">' . icon('columns', 15)
        . '<span>Στήλες</span><span class="colpick-n num" data-colpick-count>' . $n . '/' . count($all) . '</span></summary>'
        . '<div class="colpick-menu' . ($many ? ' wide' : '') . '" role="dialog" aria-label="Επιλογή στηλών">'
        . '<div class="colpick-top"><b>Στήλες</b><span class="grow"></span>'
        . '<button type="button" class="linkish" data-colpick-all="1">Όλες</button><span class="muted">·</span><button type="button" class="linkish" data-colpick-all="0">Καμία</button></div>';
    if ($many) {
        $h .= '<div class="colpick-search">' . icon('search', 14) . '<input type="search" placeholder="Αναζήτηση στήλης…" data-colpick-search aria-label="Αναζήτηση στήλης"></div>';
    }
    $h .= '<div class="colpick-list">';
    foreach ($locked as $label) {
        $h .= '<label class="locked" title="Εμφανίζεται πάντα"><span class="sw on"></span><span>' . e($label) . '</span>' . icon('lock', 13) . '</label>';
    }
    foreach ($all as $k => [$label]) {
        $h .= '<label data-label="' . e(mb_strtolower($label)) . '"><input type="checkbox" value="' . e($k) . '"' . (in_array($k, $visible, true) ? ' checked' : '')
            . '><span class="sw"></span><span>' . e($label) . '</span></label>';
    }
    return $h . '</div><div class="colpick-f"><button type="button" class="btn ghost sm" data-colpick-reset>' . icon('undo', 14) . ' Προεπιλογή</button>'
        . '<small class="colpick-status" data-colpick-status>Αποθηκεύεται στον λογαριασμό σας</small></div></div></details>';
}

/** Κλάσεις που κρύβουν τις μη ορατές στήλες ενός πίνακα. */
function hidden_col_classes(array $all, array $visible): string
{
    return implode(' ', array_map(static fn($k) => 'hcol-' . $k, array_diff(array_keys($all), $visible)));
}
/**
 * Εμφάνιση κουμπιών AI: AI ενεργό με κλειδί, η λειτουργία ανοιχτή, δικαίωμα ai.<λειτουργία> και ο χρήστης όχι αποκλεισμένος.
 * Χωρίς λειτουργία: αν ο χρήστης έχει έστω μία λειτουργία AI.
 */
function ai_on(?string $feature = null): bool
{
    if (!\App\Core\Modules::on('ai')) {
        return false;
    }
    static $c = null;
    $c ??= \App\Services\Ai\Ai::config() + ['key' => \App\Services\Ai\Ai::hasKey(), 'off' => \App\Services\Ai\Ai::limits((int) \App\Core\Auth::id())['off']];
    if (!$c['enabled'] || !$c['key'] || $c['off']) {
        return false;
    }
    if ($feature !== null) {
        return in_array($feature, $c['features'], true) && can('ai.' . $feature);
    }
    foreach ($c['features'] as $f) {
        if (can('ai.' . $f)) {
            return true;
        }
    }
    return false;
}

/** Φόρτωση των βιβλιοθηκών του vendor (dompdf, PHPMailer) μόνο όταν χρειάζονται· false αν λείπουν. */
function vendor_load(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    $GLOBALS['__vendor_error'] = null;
    if (!is_file(ROOT . '/vendor/autoload.php')) {
        $GLOBALS['__vendor_error'] = 'δεν υπάρχει ο φάκελος vendor στον server';
        return $ok = false;
    }
    try {
        require_once ROOT . '/vendor/autoload.php';
        return $ok = true;
    } catch (\Throwable $e) {
        $GLOBALS['__vendor_error'] = mb_substr($e->getMessage(), 0, 200);
    }
    // Ο έλεγχος του Composer απέτυχε (συνήθως παλιότερη PHP από όσο θέλει ένα πακέτο, π.χ. το open-telemetry του AI SDK):
    // φορτώνονται μόνο τα πακέτα που δουλεύουν στην τρέχουσα PHP (dompdf, PHPMailer κ.λπ.)
    try {
        return $ok = vendor_fallback();
    } catch (\Throwable $e) {
        $GLOBALS['__vendor_error'] .= ' · ' . mb_substr($e->getMessage(), 0, 150);
        return $ok = false;
    }
}

/** Γιατί δεν φορτώθηκε (ή φορτώθηκε μερικώς) ο φάκελος vendor· null = κανονικά. */
function vendor_error(): ?string
{
    return $GLOBALS['__vendor_error'] ?? null;
}

/** Μήνυμα για βιβλιοθήκη που λείπει, με την αιτία και την έκδοση PHP. */
function vendor_missing(string $lib): string
{
    vendor_load();
    $why = vendor_error();
    return 'Δεν φορτώθηκε η βιβλιοθήκη ' . $lib . ' (φάκελος vendor) στον server' . ($why ? ': ' . $why : '')
        . ' · PHP ' . PHP_VERSION . '. Ανεβάστε ολόκληρο το πακέτο Plesk ή ορίστε PHP 8.3 στο Plesk → PHP Settings.';
}

/** Autoloader χωρίς τον έλεγχο πλατφόρμας του Composer, μόνο για πακέτα συμβατά με την τρέχουσα PHP. */
function vendor_fallback(): bool
{
    $dir = ROOT . '/vendor';
    if (!is_file("$dir/composer/ClassLoader.php") || !is_file("$dir/composer/installed.json")) {
        return false;
    }
    $j = json_decode((string) file_get_contents("$dir/composer/installed.json"), true) ?: [];
    $skip = [];
    foreach ($j['packages'] ?? $j as $p) {
        if (!vendor_php_ok((string) ($p['require']['php'] ?? ''))) {
            $skip[] = "$dir/" . $p['name'] . '/';
        }
    }
    $bad = static function (string $path) use ($skip): bool {
        $path = str_replace('\\', '/', $path);
        foreach ($skip as $s) {
            if (str_starts_with($path, str_replace('\\', '/', $s))) {
                return true;
            }
        }
        return false;
    };
    require_once "$dir/composer/ClassLoader.php";
    $loader = new \Composer\Autoload\ClassLoader($dir);
    foreach ((array) (require "$dir/composer/autoload_psr4.php") as $ns => $paths) {
        $paths = array_values(array_filter((array) $paths, static fn($p) => !$bad($p)));
        if ($paths) {
            $loader->setPsr4($ns, $paths);
        }
    }
    foreach ((array) (require "$dir/composer/autoload_namespaces.php") as $ns => $paths) {
        $paths = array_values(array_filter((array) $paths, static fn($p) => !$bad($p)));
        if ($paths) {
            $loader->set($ns, $paths);
        }
    }
    $loader->addClassMap(array_filter((array) (require "$dir/composer/autoload_classmap.php"), static fn($p) => !$bad($p)));
    $loader->register(true);
    foreach ((array) (is_file("$dir/composer/autoload_files.php") ? require "$dir/composer/autoload_files.php" : []) as $file) {
        if (!$bad($file) && is_file($file)) {
            require_once $file;
        }
    }
    if ($skip) {
        $GLOBALS['__vendor_error'] .= ' (φορτώθηκαν τα υπόλοιπα πακέτα· εκτός: ' . implode(', ', array_map(static fn($s) => basename(dirname($s)) . '/' . basename($s), $skip)) . ')';
    }
    return true;
}

/** Ικανοποιεί η τρέχουσα PHP τον περιορισμό του πακέτου; (κατώτερο όριο οποιασδήποτε εναλλακτικής) */
function vendor_php_ok(string $constraint): bool
{
    if (trim($constraint) === '') {
        return true;
    }
    foreach (preg_split('/\s*\|\|?\s*/', $constraint) as $alt) {
        if (!preg_match('/(\d+)\.(\d+)(?:\.(\d+))?/', $alt, $m)) {
            return true;
        }
        $min = (int) $m[1] * 10000 + (int) $m[2] * 100 + (int) ($m[3] ?? 0);
        if (PHP_VERSION_ID >= $min) {
            return true;
        }
    }
    return false;
}
