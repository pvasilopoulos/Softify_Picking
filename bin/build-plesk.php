<?php
declare(strict_types=1);

/**
 * Πακέτο εγκατάστασης για Plesk.
 *
 *   php bin/build-plesk.php              → dist/softify-picking-plesk-<ημερομηνία>.zip (μόνο κώδικας, χωρίς κωδικούς/δεδομένα)
 *   php bin/build-plesk.php --with-data  → και dist/softify-picking-data-<ημερομηνία>.zip:
 *                                            mys_picking.sql (για Plesk → Databases → Import Dump) + storage/app.key (+ storage/qz)
 *
 * Το πακέτο δεδομένων περιέχει στοιχεία πελατών και το κλειδί κρυπτογράφησης: μεταφέρετέ το μόνο στον δικό σας server
 * και σβήστε το μετά. Το private.key των αδειών δεν μπαίνει ποτέ σε πακέτο.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Χρειάζεται η επέκταση zip της PHP.\n");
    exit(1);
}
$opt = getopt('', ['with-data', 'out::']);
$dist = $opt['out'] ?? ROOT . '/dist';
is_dir($dist) || mkdir($dist, 0775, true);
$stamp = date('Ymd-Hi');

// Αρχεία: όσα παρακολουθεί το git (αν υπάρχει), αλλιώς όλος ο φάκελος με εξαιρέσεις
$files = [];
$git = @shell_exec('git -C ' . escapeshellarg(ROOT) . ' ls-files --cached --others --exclude-standard 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
if (is_string($git) && trim($git) !== '') {
    $files = array_filter(array_map('trim', explode("\n", $git)));
} else {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $files[] = str_replace('\\', '/', substr($f->getPathname(), strlen(ROOT) + 1));
    }
}
$skip = '#^(\.git/|\.claude/|tests/|dist/|config/config\.php$|storage/(?!\.gitkeep$|\.htaccess$))#';
$files = array_values(array_filter($files, static fn($f) => !preg_match($skip, $f) && is_file(ROOT . '/' . $f)));
foreach (['storage/.gitkeep', 'storage/.htaccess'] as $must) {
    if (is_file(ROOT . '/' . $must) && !in_array($must, $files, true)) {
        $files[] = $must;
    }
}
// Composer (Anthropic SDK για το AI): δεν είναι στο git, μπαίνει αυτούσιο στο πακέτο αν υπάρχει
if (is_dir(ROOT . '/vendor')) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . '/vendor', FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $files[] = str_replace('\\', '/', substr($f->getPathname(), strlen(ROOT) + 1));
    }
}
sort($files);

$zipPath = "$dist/softify-picking-plesk-$stamp.zip";
$z = new ZipArchive();
if ($z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Δεν δημιουργήθηκε το $zipPath\n");
    exit(1);
}
foreach ($files as $f) {
    $z->addFile(ROOT . '/' . $f, $f);
}
$rev = trim((string) @shell_exec('git -C ' . escapeshellarg(ROOT) . ' rev-parse --short HEAD 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
$z->addFromString('VERSION', "Softify Picking\nbuild $stamp" . ($rev !== '' ? " ($rev)" : '') . "\n");
$z->close();
printf("Κώδικας: %s (%d αρχεία, %.1f MB)\n", $zipPath, count($files) + 1, filesize($zipPath) / 1048576);

if (isset($opt['with-data'])) {
    $db = App\Core\App::db();
    $dataPath = "$dist/softify-picking-data-$stamp.zip";
    $sqlTmp = tempnam(sys_get_temp_dir(), 'mys');
    $fh = fopen($sqlTmp, 'w');
    $counts = App\Services\DbMigrator::dumpSql($db, $fh);
    fclose($fh);
    $z = new ZipArchive();
    $z->open($dataPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFile($sqlTmp, 'mys_picking.sql');
    if (is_file(ROOT . '/storage/app.key')) {
        $z->addFile(ROOT . '/storage/app.key', 'storage/app.key');
    }
    foreach (glob(ROOT . '/storage/qz/*') ?: [] as $q) {
        $z->addFile($q, 'storage/qz/' . basename($q));
    }
    $z->addFromString('README.txt', "1. Plesk → Databases → <βάση> → Import Dump → mys_picking.sql\n"
        . "2. Plesk → Files → ανεβάστε το storage/ αυτού του πακέτου μέσα στο httpdocs/storage/\n"
        . "3. Ανοίξτε το site → οδηγός εγκατάστασης → «Υπάρχοντα δεδομένα».\n"
        . "Περιέχει στοιχεία πελατών και το κλειδί κρυπτογράφησης: σβήστε το πακέτο μετά τη μεταφορά.\n");
    $z->close();
    unlink($sqlTmp);
    printf("Δεδομένα: %s (%d πίνακες, %d εγγραφές, %.1f MB) — περιέχει προσωπικά δεδομένα και κλειδί\n", $dataPath, count($counts), array_sum($counts), filesize($dataPath) / 1048576);
}
