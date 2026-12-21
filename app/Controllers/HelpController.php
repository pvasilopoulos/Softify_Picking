<?php
declare(strict_types=1);

namespace App\Controllers;

/** Τεκμηρίωση της εφαρμογής: τα PDF του docs/pdf (φτιάχνονται με bin/build-docs.php). */
final class HelpController
{
    /** Όνομα στο URL → [αρχείο στο docs/pdf, όνομα λήψης] */
    public const DOCS = [
        'manual' => ['manual.pdf', 'Softify-Picking-Egxeiridio.pdf'],
        'features' => ['features.pdf', 'Softify-Picking-Dynatotites.pdf'],
    ];

    public static function path(string $doc): ?string
    {
        $p = isset(self::DOCS[$doc]) ? dirname(__DIR__, 2) . '/docs/pdf/' . self::DOCS[$doc][0] : null;
        return $p !== null && is_file($p) ? $p : null;
    }

    public function show(string $doc): never
    {
        $p = self::path($doc) ?? abort(404, 'Το έγγραφο δεν υπάρχει σε αυτή την εγκατάσταση.');
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($p));
        header('Cache-Control: private, max-age=3600');
        header('Content-Disposition: ' . (input('dl') ? 'attachment' : 'inline') . '; filename="' . self::DOCS[$doc][1] . '"');
        readfile($p);
        exit;
    }
}
