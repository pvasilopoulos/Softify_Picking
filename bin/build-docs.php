<?php
declare(strict_types=1);

/**
 * Έγγραφα της εφαρμογής σε PDF: docs/src/*.html → dist/docs/*.pdf (μέσω Edge / Chrome headless).
 * Κάθε πηγή έχει πρώτη γραμμή σχόλιο με JSON: {"title":"…","subtitle":"…","file":"…"}.
 * Το περιεχόμενο (πίνακας περιεχομένων) χτίζεται από τα <h2> / <h3>.
 *   php bin/build-docs.php            όλα τα έγγραφα
 *   php bin/build-docs.php manual     μόνο ένα
 */

$root = dirname(__DIR__);
$out = $root . '/dist/docs';
is_dir($out) || mkdir($out, 0775, true);
$only = $argv[1] ?? null;

$browsers = [
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
];
$browser = null;
foreach ($browsers as $b) {
    if (is_file($b)) {
        $browser = $b;
        break;
    }
}

$css = (string) file_get_contents(__DIR__ . '/docs.css');
$version = trim((string) @shell_exec('git -C ' . escapeshellarg($root) . ' log -1 --format=%cs 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'))) ?: date('Y-m-d');

foreach (glob($root . '/docs/src/*.html') ?: [] as $src) {
    $name = basename($src, '.html');
    if ($only !== null && $only !== $name) {
        continue;
    }
    $html = (string) file_get_contents($src);
    if (!preg_match('/^<!--\s*(\{.*?\})\s*-->/s', $html, $m)) {
        fwrite(STDERR, "$name: λείπει η κεφαλίδα JSON\n");
        continue;
    }
    $meta = json_decode($m[1], true) ?: [];
    $body = substr($html, strlen($m[0]));

    // Αρίθμηση κεφαλαίων και anchors για το περιεχόμενο
    $toc = [];
    $c2 = 0;
    $c3 = 0;
    $body = preg_replace_callback('/<h([23])([^>]*)>(.*?)<\/h\1>/s', static function ($x) use (&$toc, &$c2, &$c3) {
        $lvl = (int) $x[1];
        $text = trim(html_entity_decode(strip_tags($x[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($lvl === 2) {
            $c2++;
            $c3 = 0;
            $num = (string) $c2;
        } else {
            $c3++;
            $num = $c2 . '.' . $c3;
        }
        $id = 's' . str_replace('.', '-', $num);
        $toc[] = [$lvl, $num, $text, $id];
        return '<h' . $lvl . $x[2] . ' id="' . $id . '"><span class="num">' . $num . '</span> ' . $x[3] . '</h' . $lvl . '>';
    }, $body);

    $tocHtml = '<nav class="toc"><h1 class="toc-h">Περιεχόμενα</h1><ol>';
    foreach ($toc as [$lvl, $num, $text, $id]) {
        $tocHtml .= '<li class="l' . $lvl . '"><a href="#' . $id . '"><span class="n">' . $num . '</span><span class="t">' . htmlspecialchars($text) . '</span></a></li>';
    }
    $tocHtml .= '</ol></nav>';

    $title = htmlspecialchars((string) ($meta['title'] ?? $name));
    $sub = htmlspecialchars((string) ($meta['subtitle'] ?? ''));
    $kicker = htmlspecialchars((string) ($meta['kicker'] ?? 'Softify Picking'));
    $cover = <<<HTML
<section class="cover">
  <div class="cv-top"><div class="cv-logo">SP</div><div class="cv-brand">Softify Picking<small>Picking · Εκτέλεση · Απόθεμα για SoftOne ERP</small></div></div>
  <div class="cv-mid"><div class="cv-kicker">{$kicker}</div><h1 class="cv-title">{$title}</h1><p class="cv-sub">{$sub}</p></div>
  <div class="cv-bot"><span>Έκδοση εγγράφου: {$version}</span><span>softify.gr</span></div>
</section>
HTML;

    $doc = '<!DOCTYPE html><html lang="el"><head><meta charset="utf-8"><title>' . $title . '</title><style>' . $css . '</style></head><body>'
        . $cover . (($meta['toc'] ?? true) ? $tocHtml : '') . '<main>' . $body . '</main></body></html>';
    $file = (string) ($meta['file'] ?? $name);
    $htmlOut = $out . '/' . $file . '.html';
    file_put_contents($htmlOut, $doc);
    echo "$name → dist/docs/$file.html (" . count($toc) . " ενότητες)\n";

    if ($browser === null) {
        echo "  Δεν βρέθηκε Edge / Chrome: ανοίξτε το HTML και εκτυπώστε σε PDF.\n";
        continue;
    }
    $pdf = $out . '/' . $file . '.pdf';
    @unlink($pdf);
    $url = 'file:///' . str_replace('\\', '/', ltrim(realpath($htmlOut), '/'));
    $profile = sys_get_temp_dir() . '/softify-docs-' . getmypid();
    $cmd = escapeshellarg($browser) . ' --headless=new --disable-gpu --no-first-run --no-pdf-header-footer --run-all-compositor-stages-before-draw'
        . ' --virtual-time-budget=4000 --user-data-dir=' . escapeshellarg($profile) . ' --print-to-pdf=' . escapeshellarg($pdf) . ' ' . escapeshellarg($url);
    exec($cmd . ' 2>&1', $o, $rc);
    // Ο Edge μπορεί να γράψει το PDF λίγο αφού επιστρέψει: αναμονή έως 90″ μέχρι να σταθεροποιηθεί το μέγεθος
    for ($t = 0, $last = -1; $t < 180; $t++) {
        clearstatcache();
        $sz = is_file($pdf) ? filesize($pdf) : -1;
        if ($sz > 0 && $sz === $last) {
            break;
        }
        $last = $sz;
        usleep(500000);
    }
    clearstatcache();
    echo is_file($pdf) ? '  PDF: dist/docs/' . $file . '.pdf (' . round(filesize($pdf) / 1024) . " KB)\n" : "  Αποτυχία PDF ($rc): " . implode(' ', array_slice($o, -3)) . "\n";
    if (is_file($pdf)) {   // αντίγραφο στο docs/pdf: μπαίνει στο git και στο πακέτο, ανοίγει από Ρυθμίσεις → Τεκμηρίωση
        is_dir($root . '/docs/pdf') || mkdir($root . '/docs/pdf', 0775, true);
        copy($pdf, $root . '/docs/pdf/' . $name . '.pdf');
        echo "  Αντίγραφο: docs/pdf/$name.pdf\n";
    }
}
