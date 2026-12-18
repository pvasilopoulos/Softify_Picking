<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\ItemImages;

/** Εικόνα είδους από το binary του SoftOne (με cache στο storage). */
final class ItemImageController
{
    public function show(string $mtrl): never
    {
        // Δεν κρατάμε κλειδωμένη τη συνεδρία όσο φορτώνουν πολλές εικόνες μαζί
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $img = null;
        try {
            $img = ItemImages::get((int) $mtrl);
        } catch (\Throwable) {
            // SoftOne μη διαθέσιμο: απλώς δεν εμφανίζεται εικόνα
        }
        if (!$img) {
            http_response_code(404);
            header('Cache-Control: private, max-age=600');
            exit;
        }
        [$file, $mime] = $img;
        $etag = '"' . filemtime($file) . '-' . filesize($file) . '"';
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=604800');
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }
}
