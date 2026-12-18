<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Tenant;

/**
 * Εικόνες ειδών αποθηκευμένες ως binary στο SoftOne: ζητούνται μία φορά ανά MTRL από την custom υπηρεσία «image»,
 * μετατρέπονται σε αρχείο (JPEG/PNG/WEBP/GIF), μικραίνουν αν είναι πολύ μεγάλες και κρατιούνται στο storage της εταιρείας.
 */
final class ItemImages
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    public const MAX_SIDE = 800;          // μέγιστη διάσταση αποθηκευμένης εικόνας (px)
    private const MISS_TTL = 6 * 3600;    // «δεν υπάρχει εικόνα»: ξαναρωτά μετά από 6 ώρες
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/bmp' => 'bmp', 'image/x-ms-bmp' => 'bmp'];

    public static function dir(): string
    {
        return Tenant::dir() . '/item-images';
    }

    /** URL για τις οθόνες: το ImageURL του SoftOne αν υπάρχει, αλλιώς η εικόνα από το binary (αν έχει οριστεί η υπηρεσία). */
    public static function url(array $line): ?string
    {
        if (!empty($line['image_url'])) {
            return (string) $line['image_url'];
        }
        $mtrl = (int) ($line['erp_mtrl'] ?? 0) ?: (int) ($line['mtrl'] ?? 0);
        if ($mtrl <= 0 || !self::enabled()) {
            return null;
        }
        $f = self::cached($mtrl);
        return '/img/item/' . $mtrl . ($f ? '?v=' . filemtime($f) : '');
    }

    public static function enabled(): bool
    {
        static $on = [];
        try {
            $c = App::soft1();
        } catch (\Throwable) {
            return false;
        }
        $k = spl_object_id($c);
        return $on[$k] ??= $c->hasImages();
    }

    private static function cached(int $mtrl): ?string
    {
        foreach (array_unique(self::TYPES) as $ext) {
            $f = self::dir() . "/$mtrl.$ext";
            if (is_file($f)) {
                return $f;
            }
        }
        return null;
    }

    /** @return array{0:string,1:string}|null [διαδρομή αρχείου, mime] */
    public static function get(int $mtrl, bool $refresh = false): ?array
    {
        if ($mtrl <= 0) {
            return null;
        }
        $dir = self::dir();
        $miss = "$dir/$mtrl.none";
        if (!$refresh) {
            if ($f = self::cached($mtrl)) {
                return [$f, self::mime($f)];
            }
            if (is_file($miss) && filemtime($miss) > time() - self::MISS_TTL) {
                return null;
            }
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $bin = App::soft1()->itemImage($mtrl);
        $saved = $bin !== null ? self::store($mtrl, $bin) : null;
        if ($saved === null) {
            @touch($miss);
            return null;
        }
        @unlink($miss);
        return [$saved, self::mime($saved)];
    }

    /** Αποθήκευση bytes ως αρχείο εικόνας (έλεγχος τύπου, σμίκρυνση, BMP → PNG). @return string|null διαδρομή */
    public static function store(int $mtrl, string $bin): ?string
    {
        if ($bin === '' || strlen($bin) > self::MAX_BYTES) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bin) ?: '';
        if (!isset(self::TYPES[$mime])) {
            return null;
        }
        $ext = self::TYPES[$mime];
        // Σμίκρυνση μεγάλων εικόνων και μετατροπή BMP (αν υπάρχει GD)
        if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin)) !== false) {
            [$w, $h] = [imagesx($im), imagesy($im)];
            $scale = min(1, self::MAX_SIDE / max($w, $h, 1));
            if ($scale < 1 || $ext === 'bmp') {
                $nw = max(1, (int) round($w * $scale));
                $nh = max(1, (int) round($h * $scale));
                $dst = imagecreatetruecolor($nw, $nh);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
                ob_start();
                $ext === 'png' || $ext === 'bmp' || $ext === 'gif' ? imagepng($dst, null, 6) : imagejpeg($dst, null, 85);
                $bin = (string) ob_get_clean();
                $ext = $ext === 'png' || $ext === 'bmp' || $ext === 'gif' ? 'png' : 'jpg';
                imagedestroy($dst);
            }
            imagedestroy($im);
        } elseif ($ext === 'bmp') {
            // χωρίς GD: το BMP εμφανίζεται κανονικά στους browsers
        }
        foreach (array_unique(self::TYPES) as $old) {
            @unlink(self::dir() . "/$mtrl.$old");
        }
        if (!is_dir(self::dir())) {
            @mkdir(self::dir(), 0775, true);
        }
        $f = self::dir() . "/$mtrl.$ext";
        return file_put_contents($f, $bin) !== false ? $f : null;
    }

    private static function mime(string $f): string
    {
        return array_search(pathinfo($f, PATHINFO_EXTENSION), ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/bmp' => 'bmp'], true) ?: 'application/octet-stream';
    }

    /** Διαγραφή όλων των αποθηκευμένων εικόνων (π.χ. αφού άλλαξαν στο SoftOne). @return int αρχεία */
    public static function clear(): int
    {
        $n = 0;
        foreach (glob(self::dir() . '/*') ?: [] as $f) {
            $n += @unlink($f) ? 1 : 0;
        }
        return $n;
    }
}
