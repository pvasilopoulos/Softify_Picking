<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Εμφάνιση ανά εταιρεία (tenant): όνομα εφαρμογής, υπότιτλος, τίτλος καρτέλας,
 * λογότυπο και κύριο χρώμα. Αποθηκεύονται στα settings της εταιρείας (brand.*),
 * το λογότυπο στο Tenant::dir()/brand/.
 */
final class Brand
{
    public const DEFAULT_NAME = 'Softify Picking';
    public const DEFAULT_COLOR = '#4f46e5';
    private const LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/svg+xml' => 'svg', 'image/gif' => 'gif'];
    private const MAX_LOGO = 1024 * 1024;

    public static function name(): string
    {
        return self::str('brand.name') ?: self::DEFAULT_NAME;
    }

    /** Υπότιτλος κάτω από το όνομα· κενό = κατάσταση SoftOne (live / δοκιμαστικά). */
    public static function subtitle(): string
    {
        return self::str('brand.subtitle');
    }

    /** Κείμενο στον τίτλο της καρτέλας του browser. */
    public static function title(): string
    {
        return self::str('brand.title') ?: self::name();
    }

    public static function tagline(): string
    {
        return self::str('brand.tagline') ?: 'Διεκπεραίωση παραγγελιών';
    }

    public static function color(): string
    {
        $c = self::str('brand.color');
        return preg_match('/^#[0-9a-f]{6}$/i', $c) ? strtolower($c) : self::DEFAULT_COLOR;
    }

    public static function customColor(): bool
    {
        return self::color() !== self::DEFAULT_COLOR;
    }

    /** Αρχείο λογοτύπου της τρέχουσας εταιρείας ή null. */
    public static function logoFile(): ?string
    {
        $f = self::str('brand.logo');
        if ($f === '' || !preg_match('/^logo-[a-f0-9]{8}\.(png|jpg|webp|svg|gif)$/', $f)) {
            return null;
        }
        $p = Tenant::dir() . '/brand/' . $f;
        return is_file($p) ? $p : null;
    }

    /** URL του λογοτύπου (με έκδοση για cache) ή null. */
    public static function logoUrl(): ?string
    {
        $f = self::logoFile();
        return $f ? '/brand/logo?v=' . substr(basename($f), 5, 8) : null;
    }

    /** HTML για το εικονίδιο/λογότυπο της πλαϊνής μπάρας και της σύνδεσης. */
    public static function markHtml(): string
    {
        $u = self::logoUrl();
        return $u ? '<span class="brand-mark has-logo"><img src="' . e($u) . '" alt=""></span>' : '<span class="brand-mark">' . icon('box', 18) . '</span>';
    }

    /** CSS για το κύριο χρώμα της εταιρείας (κενό αν είναι το προεπιλεγμένο). */
    public static function styleTag(): string
    {
        if (!self::customColor()) {
            return '';
        }
        $c = self::color();
        $mix = static fn(string $hex, string $to, float $p): string => self::mix($hex, $to, $p);
        $light = '--brand:' . $c . ';--brand-2:' . $mix($c, '#ffffff', .12) . ';--brand-soft:' . $mix($c, '#ffffff', .9) . ';--brand-ink:' . $mix($c, '#000000', .35);
        $dark = '--brand:' . $mix($c, '#ffffff', .35) . ';--brand-2:' . $c . ';--brand-soft:' . $mix($c, '#0f172a', .78) . ';--brand-ink:' . $mix($c, '#ffffff', .65);
        // Ισχυρότεροι selectors από του app.css ώστε να υπερισχύουν σε φωτεινό και σκούρο θέμα
        return '<style>:root:root{' . $light . '}@media (prefers-color-scheme:dark){:root:root:not([data-theme=light]){' . $dark . '}}:root:root[data-theme=dark]{' . $dark . '}'
            . '.btn.primary,.btn.primary:hover{background:linear-gradient(180deg,' . $mix($c, '#ffffff', .12) . ',' . $c . ');border-color:' . $c . ';box-shadow:0 1px 0 rgba(255,255,255,.18) inset,0 4px 12px -2px ' . $c . '59}'
            . '.nav a.on{background:linear-gradient(90deg,' . $c . '38,' . $c . '10);box-shadow:inset 2px 0 0 ' . $mix($c, '#ffffff', .35) . '}'
            . '.avatar,.big-tote{background:linear-gradient(135deg,' . $mix($c, '#ffffff', .25) . ',' . $c . ')}.big-tote{box-shadow:0 8px 20px ' . $c . '59}'
            . '.bar-col i{background:linear-gradient(180deg,' . $mix($c, '#ffffff', .35) . ',' . $c . ')}.qitem.on{border-color:' . $c . '40}'
            . '.brand-mark:not(.has-logo){background:linear-gradient(135deg,' . $c . ',' . $mix($c, '#ffffff', .3) . ');box-shadow:0 6px 16px ' . $c . '66}</style>';
    }

    /** @return array<string,string> τρέχουσες τιμές για φόρμες */
    public static function values(): array
    {
        return ['name' => self::str('brand.name'), 'subtitle' => self::str('brand.subtitle'), 'title' => self::str('brand.title'),
            'tagline' => self::str('brand.tagline'), 'color' => self::color(), 'logo' => (string) self::logoUrl()];
    }

    /**
     * Αποθήκευση από φόρμα (στην τρέχουσα εταιρεία).
     * @param array<string,mixed> $in  brand_name, brand_subtitle, brand_title, brand_tagline, brand_color, brand_logo_remove
     * @param array<string,mixed>|null $file  $_FILES['brand_logo']
     * @return string|null σφάλμα
     */
    public static function save(array $in, ?array $file): ?string
    {
        foreach (['name' => 40, 'subtitle' => 60, 'title' => 60, 'tagline' => 80] as $k => $max) {
            if (array_key_exists('brand_' . $k, $in)) {
                Settings::set('brand.' . $k, mb_substr(trim(strip_tags((string) $in['brand_' . $k])), 0, $max));
            }
        }
        if (array_key_exists('brand_color', $in)) {
            $c = trim((string) $in['brand_color']);
            if ($c !== '' && !preg_match('/^#[0-9a-f]{6}$/i', $c)) {
                return 'Μη έγκυρο χρώμα (π.χ. #4f46e5).';
            }
            Settings::set('brand.color', strtolower($c));
        }
        if (!empty($in['brand_logo_remove'])) {
            self::removeLogo();
        }
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            return self::storeLogo($file);
        }
        return null;
    }

    private static function storeLogo(array $file): ?string
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            return 'Το λογότυπο δεν ανέβηκε.';
        }
        if ((int) $file['size'] > self::MAX_LOGO) {
            return 'Το λογότυπο πρέπει να είναι έως 1 MB.';
        }
        $tmp = (string) $file['tmp_name'];
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($mime === 'text/xml' || $mime === 'text/plain') {
            $mime = str_contains((string) file_get_contents($tmp, false, null, 0, 2048), '<svg') ? 'image/svg+xml' : $mime;
        }
        $ext = self::LOGO_TYPES[$mime] ?? null;
        if (!$ext) {
            return 'Το λογότυπο πρέπει να είναι PNG, JPG, WEBP, GIF ή SVG.';
        }
        $data = (string) file_get_contents($tmp);
        if ($ext === 'svg' && preg_match('/<script|on[a-z]+\s*=|javascript:|<foreignObject/i', $data)) {
            return 'Το SVG περιέχει ενεργό περιεχόμενο και απορρίφθηκε.';
        }
        $dir = Tenant::dir() . '/brand';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        self::removeLogo();
        $name = 'logo-' . substr(hash('sha256', $data), 0, 8) . '.' . $ext;
        file_put_contents($dir . '/' . $name, $data);
        Settings::set('brand.logo', $name);
        return null;
    }

    public static function removeLogo(): void
    {
        $f = self::logoFile();
        if ($f) {
            @unlink($f);
        }
        Settings::set('brand.logo', '');
    }

    /** Αποστολή του λογοτύπου στον browser. */
    public static function serveLogo(): never
    {
        $f = self::logoFile();
        if (!$f) {
            http_response_code(404);
            exit;
        }
        $types = array_flip(self::LOGO_TYPES);
        header('Content-Type: ' . $types[pathinfo($f, PATHINFO_EXTENSION)]);
        header('Content-Length: ' . filesize($f));
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
        readfile($f);
        exit;
    }

    private static function str(string $k): string
    {
        try {
            return trim((string) (Settings::get($k) ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function mix(string $hex, string $to, float $p): string
    {
        $a = sscanf($hex, '#%02x%02x%02x');
        $b = sscanf($to, '#%02x%02x%02x');
        return sprintf('#%02x%02x%02x', ...array_map(static fn($i) => (int) round($a[$i] + ($b[$i] - $a[$i]) * $p), [0, 1, 2]));
    }
}
