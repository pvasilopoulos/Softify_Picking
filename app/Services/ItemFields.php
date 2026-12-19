<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Εμφάνιση στοιχείων ειδών ανά σελίδα (ρύθμιση εταιρείας, Ρυθμίσεις → Εμφάνιση ειδών).
 * Τα ποσά (τιμές, αξίες, αντικαταβολές) ελέγχονται επιπλέον από το δικαίωμα prices.view ανά ρόλο / χρήστη.
 */
final class ItemFields
{
    public const FIELDS = [
        'image'   => 'Εικόνα',
        'name'    => 'Περιγραφή',
        'sku'     => 'Κωδικός (SKU)',
        'barcode' => 'Barcode',
        'model'   => 'Κωδ. μοντέλου',
        'color'   => 'Χρώμα',
        'size'    => 'Μέγεθος',
        'bin'     => 'Θέση αποθήκης',
        'price'   => 'Τιμή / αξία γραμμής',
    ];

    /** σελίδα => [ετικέτα, περιγραφή, διαθέσιμα στοιχεία] */
    public const MODULES = [
        'picking'   => ['Picking', 'Οθόνη σάρωσης', ['image', 'name', 'sku', 'barcode', 'model', 'color', 'size', 'bin']],
        'execute'   => ['Εκτέλεση', 'Έλεγχος & συσκευασία', ['image', 'name', 'sku', 'barcode', 'color', 'size', 'bin']],
        'orders'    => ['Παραγγελίες', 'Γραμμές ειδών', ['image', 'name', 'sku', 'barcode', 'model', 'color', 'size', 'bin', 'price']],
        'stock'     => ['Απόθεμα', 'Λίστα ειδών', ['image', 'name', 'sku', 'color', 'size', 'bin']],
        'dashboard' => ['Dashboard', 'Top είδη & ελλείψεις', ['image', 'name', 'sku', 'color', 'size']],
        'slips'     => ['Δελτία', 'Δελτίο συσκευασίας', ['name', 'sku', 'color', 'size', 'price']],
    ];

    /** Σελίδες με επιλογή μεγέθους εικόνας */
    public const IMG_SIZES = ['s' => 'Μικρή', 'm' => 'Μεσαία', 'l' => 'Μεγάλη'];
    public const IMG_MODULES = ['picking', 'execute'];

    private static ?array $cache = null;

    public static function reset(): void
    {
        self::$cache = null;
    }

    /** @return array{matrix: array<string, list<string>>, img: array<string, string>} */
    public static function config(): array
    {
        return self::$cache ??= self::normalize((array) (Settings::get('app.item_fields') ?: []));
    }

    public static function defaults(): array
    {
        return self::normalize([]);
    }

    public static function normalize(array $c): array
    {
        $m = [];
        foreach (self::MODULES as $mod => [, , $avail]) {
            $v = isset($c['matrix'][$mod]) && is_array($c['matrix'][$mod]) ? array_map('strval', $c['matrix'][$mod]) : $avail;
            $v = array_values(array_intersect($avail, $v));
            // κάτι πρέπει να αναγνωρίζει το είδος
            if (!in_array('name', $v, true) && !in_array('sku', $v, true)) {
                $v[] = in_array('name', $avail, true) ? 'name' : 'sku';
                $v = array_values(array_intersect($avail, $v));
            }
            $m[$mod] = $v;
        }
        $img = [];
        foreach (self::IMG_MODULES as $mod) {
            $s = (string) ($c['img'][$mod] ?? 'm');
            $img[$mod] = array_key_exists($s, self::IMG_SIZES) ? $s : 'm';
        }
        return ['matrix' => $m, 'img' => $img];
    }

    /** Από τη φόρμα ρυθμίσεων (if[mod][] = πεδίο, if_img[mod] = s|m|l). */
    public static function fromInput(array $post): array
    {
        $m = [];
        foreach (array_keys(self::MODULES) as $mod) {
            $m[$mod] = array_values(array_map('strval', (array) ($post['if'][$mod] ?? [])));
        }
        return self::normalize(['matrix' => $m, 'img' => (array) ($post['if_img'] ?? [])]);
    }

    public static function show(string $module, string $field): bool
    {
        $c = self::config();
        if (!isset(self::MODULES[$module]) || !in_array($field, self::MODULES[$module][2], true)) {
            return true;
        }
        // τα δελτία πάνε στον πελάτη: εκεί μετρά μόνο η ρύθμιση της εταιρείας
        if ($field === 'price' && $module !== 'slips' && !self::money()) {
            return false;
        }
        return in_array($field, $c['matrix'][$module], true);
    }

    /** Ποσά: δικαίωμα του χρήστη (ρόλος + εξαιρέσεις). */
    public static function money(): bool
    {
        return can('prices.view');
    }

    /** @return array<string, bool> για τα scripts των σελίδων */
    public static function forJs(string $module): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $f) {
            $out[$f] = self::show($module, $f);
        }
        $out['price'] = $out['price'] && ($module === 'slips' || self::money());
        $out['img_size'] = self::config()['img'][$module] ?? 'm';
        $out['money'] = self::money();
        return $out;
    }

    /** Κλάσεις hcol-* για όσα πεδία κρύβονται (το CSS τα αποκρύπτει). */
    public static function hiddenClasses(string $module): string
    {
        $h = [];
        foreach (self::MODULES[$module][2] ?? [] as $f) {
            if (!self::show($module, $f)) {
                $h[] = 'hcol-' . $f;
            }
        }
        return implode(' ', $h);
    }

    /** «Χρώμα · Μέγεθος» με ό,τι επιτρέπεται. */
    public static function variant(string $module, array $row): string
    {
        return trim(implode(' · ', array_filter([
            self::show($module, 'color') ? (string) ($row['color'] ?? '') : '',
            self::show($module, 'size') ? (string) ($row['size'] ?? '') : '',
        ], static fn($x) => $x !== '')));
    }

    /** Πόσα στοιχεία κρύβονται συνολικά (για ένδειξη στις ρυθμίσεις). */
    public static function hiddenCount(?array $c = null): int
    {
        $c ??= self::config();
        $n = 0;
        foreach (self::MODULES as $mod => [, , $avail]) {
            $n += count($avail) - count($c['matrix'][$mod]);
        }
        return $n;
    }
}
