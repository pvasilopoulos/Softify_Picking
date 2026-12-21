<?php
declare(strict_types=1);

namespace App\Services\M365;

use App\Carriers\Http;
use App\Core\App;
use App\Core\Audit;
use App\Core\Settings;
use App\Core\Tenant;
use App\Services\CodRecon;

/**
 * Αρχεία στο SharePoint / OneDrive (βιβλιοθήκη εγγράφων ενός site) και αυτόματη εισαγωγή αρχείων απόδοσης αντικαταβολών
 * από φάκελο του SharePoint ή από φάκελο γραμματοκιβωτίου του Outlook.
 *
 * Δομή φακέλων (κάτω από τον βασικό φάκελο, π.χ. «Softify Picking»):
 *   Αναφορές/2026/anafora-2026-12-21.pdf · Αποστολές/2026/apostoles-2026-12-21.csv
 *   Αντικαταβολές/Εισερχόμενα → Καταχωρήθηκαν | Προς έλεγχο
 */
final class Files
{
    public const WHAT = [
        'reports' => 'Καθημερινή αναφορά PDF',
        'vouchers' => 'Αποστολές ημέρας (CSV)',
        'cod' => 'Αρχεία απόδοσης αντικαταβολών',
    ];
    public const COD_IN = 'Αντικαταβολές/Εισερχόμενα';
    public const COD_DONE = 'Αντικαταβολές/Καταχωρήθηκαν';
    public const COD_CHECK = 'Αντικαταβολές/Προς έλεγχο';
    public const EXT = ['csv', 'txt', 'tsv', 'xlsx'];
    /** Απλή μεταφόρτωση έως 4 MB· πάνω από αυτό upload session σε κομμάτια. */
    public const SIMPLE_MAX = 4 * 1024 * 1024;
    public const CHUNK = 3276800;   // πολλαπλάσιο των 320 KiB

    public static function active(string $what): bool
    {
        $c = Graph::config();
        return $c['files'] && Graph::ready() && $c['site'] !== '' && in_array($what, $c['files_what'], true);
    }

    /** Το site και η βιβλιοθήκη του από το URL (π.χ. https://contoso.sharepoint.com/sites/Apothiki), με cache. */
    public static function drive(): array
    {
        $c = Graph::config();
        $cache = (array) (json_decode((string) (Settings::meta('m365_drive') ?: ''), true) ?: []);
        if (($cache['site'] ?? '') === $c['site'] && !empty($cache['id'])) {
            return $cache;
        }
        $u = parse_url($c['site']);
        if (empty($u['host']) || !str_ends_with(strtolower($u['host']), '.sharepoint.com')) {
            throw new GraphException('Γράψτε τη διεύθυνση του site SharePoint, π.χ. https://εταιρεία.sharepoint.com/sites/Αποθήκη');
        }
        $path = rtrim((string) ($u['path'] ?? ''), '/');
        $site = Graph::call('GET', '/sites/' . $u['host'] . ($path !== '' ? ':' . self::enc($path) . ':' : ''));
        $d = Graph::call('GET', '/sites/' . rawurlencode((string) $site['id']) . '/drive?$select=id,name,webUrl');
        $out = ['site' => $c['site'], 'id' => (string) $d['id'], 'name' => (string) ($d['name'] ?? ''), 'url' => (string) ($d['webUrl'] ?? '')];
        Settings::setMeta('m365_drive', (string) json_encode($out));
        return $out;
    }

    /** Κωδικοποίηση διαδρομής ανά τμήμα (ελληνικά, κενά), χωρίς να πειράζονται οι κάθετοι. */
    public static function enc(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** Πλήρης διαδρομή κάτω από τον βασικό φάκελο. */
    public static function path(string $rel): string
    {
        $base = Graph::config()['folder'];
        return trim(($base !== '' ? $base . '/' : '') . trim($rel, '/'), '/');
    }

    /** Μεταφόρτωση (αντικαθιστά αρχείο με το ίδιο όνομα). @return array το driveItem */
    public static function upload(string $rel, string $data): array
    {
        $d = self::drive();
        $p = self::enc(self::path($rel));
        if (strlen($data) <= self::SIMPLE_MAX) {
            return Graph::call('PUT', '/drives/' . $d['id'] . '/root:/' . $p . ':/content', null, ['Content-Type: application/octet-stream'], $data);
        }
        $s = Graph::call('POST', '/drives/' . $d['id'] . '/root:/' . $p . ':/createUploadSession', ['item' => ['@microsoft.graph.conflictBehavior' => 'replace']]);
        $total = strlen($data);
        $item = [];
        for ($o = 0; $o < $total; $o += self::CHUNK) {
            $part = substr($data, $o, self::CHUNK);
            $r = Http::send('PUT', (string) $s['uploadUrl'], ['Content-Length: ' . strlen($part), 'Content-Range: bytes ' . $o . '-' . ($o + strlen($part) - 1) . '/' . $total], $part, 120);
            if ($r['status'] >= 400) {
                throw new GraphException('Αποτυχία μεταφόρτωσης στο SharePoint (HTTP ' . $r['status'] . ').');
            }
            $item = json_decode($r['body'], true) ?: $item;
        }
        return $item;
    }

    /** Ο φάκελος κάτω από τον βασικό (δημιουργείται αν λείπει, μαζί με τους γονικούς). @return string το id */
    public static function folder(string $rel): string
    {
        return self::folderAbs(self::path($rel));
    }

    private static function folderAbs(string $abs): string
    {
        $d = self::drive();
        try {
            return (string) Graph::call('GET', '/drives/' . $d['id'] . '/root:/' . self::enc($abs) . '?$select=id')['id'];
        } catch (GraphException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
        $parts = explode('/', $abs);
        $name = array_pop($parts);
        $parent = $parts ? '/items/' . rawurlencode(self::folderAbs(implode('/', $parts))) : '/root';
        return (string) Graph::call('POST', '/drives/' . $d['id'] . $parent . '/children', ['name' => $name, 'folder' => new \stdClass(), '@microsoft.graph.conflictBehavior' => 'replace'])['id'];
    }
    /** Αρχειοθέτηση αρχείου απόδοσης που καταχωρήθηκε από την εφαρμογή (δεν πετά εξαίρεση). */
    public static function archiveCod(string $name, string $data): void
    {
        if (!self::active('cod')) {
            return;
        }
        try {
            self::upload(self::COD_DONE . '/' . date('Y-m-d_His') . ' ' . self::safe($name), $data);
        } catch (\Throwable $e) {
            self::log('Αρχειοθέτηση ' . $name, false, $e->getMessage());
        }
    }

    public static function safe(string $name): string
    {
        return trim(preg_replace('/["*:<>?\/\\\\|#%]+/u', '_', $name) ?? 'arxeio', ' .') ?: 'arxeio';
    }

    // ---------- Αυτόματη εισαγωγή αντικαταβολών ----------

    /**
     * Καταχώριση ενός αρχείου απόδοσης χωρίς χρήστη: μόνο αν βρεθούν οι στήλες με σιγουριά (γνωστά voucher).
     * @return array{ok:bool, text:string, import_id?:int}
     */
    public static function importCod(string $name, string $data, string $source): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::EXT, true)) {
            return ['ok' => false, 'text' => 'Μη υποστηριζόμενος τύπος αρχείου (.' . $ext . ').'];
        }
        $dir = Tenant::dir() . '/cod';
        is_dir($dir) || mkdir($dir, 0775, true);
        $tmp = $dir . '/tmp-auto-' . bin2hex(random_bytes(6)) . '.bin';
        file_put_contents($tmp, $data);
        try {
            $rows = CodRecon::read($tmp, $name);
            $det = CodRecon::detect($rows);
            if ($det['number'] === null || $det['amount'] === null || $det['matches'] < 1) {
                return ['ok' => false, 'text' => 'Δεν βρέθηκαν με σιγουριά οι στήλες voucher και ποσού· καταχωρήστε το από τη σελίδα Αντικαταβολές.'];
            }
            $pre = CodRecon::match($rows, $det);
            if ($pre['sum']['dup'] === $pre['sum']['lines']) {
                return ['ok' => true, 'text' => 'Είχε ήδη καταχωρηθεί (' . $pre['sum']['lines'] . ' γραμμές).'];
            }
            $r = CodRecon::match($rows, $det, true, ['carrier' => self::carrierOf($pre['lines']), 'filename' => $name, 'paid_on' => date('Y-m-d'), 'note' => 'Αυτόματα από ' . $source]);
            $s = $r['sum'];
            return ['ok' => true, 'import_id' => (int) $s['import_id'], 'text' => $s['lines'] . ' γραμμές · ' . money($s['total']) . ' · ' . $s['ok'] . ' συμφωνούν'
                . (($bad = $s['diff'] + $s['unknown'] + $s['nocod']) ? ', ' . $bad . ' θέλουν έλεγχο' : '')];
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'text' => $e->getMessage()];
        } finally {
            @unlink($tmp);
        }
    }

    /** Ο μεταφορέας με τα περισσότερα voucher στο αρχείο. */
    private static function carrierOf(array $lines): ?string
    {
        $ids = array_values(array_filter(array_column($lines, 'voucher_id')));
        if (!$ids) {
            return null;
        }
        $c = App::db()->column('SELECT carrier FROM vouchers WHERE tenant_id = {T} AND id IN (' . implode(',', array_map('intval', array_slice($ids, 0, 500))) . ')');
        $n = array_count_values($c);
        arsort($n);
        return $n ? (string) array_key_first($n) : null;
    }

    /** Φάκελος SharePoint «Εισερχόμενα»: καταχώριση και μετακίνηση κάθε αρχείου. */
    public static function scanFolder(): int
    {
        $c = Graph::config();
        if (!$c['files'] || !$c['cod_folder'] || !Graph::ready() || $c['site'] === '') {
            return 0;
        }
        $d = self::drive();
        self::folder(self::COD_IN);
        $items = Graph::call('GET', '/drives/' . $d['id'] . '/root:/' . self::enc(self::path(self::COD_IN)) . ':/children?$top=20&$select=id,name,size,file,@microsoft.graph.downloadUrl');
        $n = 0;
        foreach ((array) ($items['value'] ?? []) as $it) {
            if (empty($it['file'])) {
                continue;
            }
            $data = ($it['size'] ?? 0) > 10 * 1024 * 1024 ? '' : Graph::download((string) ($it['@microsoft.graph.downloadUrl'] ?? ''));
            $r = $data === '' ? ['ok' => false, 'text' => 'Πάνω από 10 MB.'] : self::importCod((string) $it['name'], $data, 'SharePoint');
            $to = self::folder($r['ok'] ? self::COD_DONE : self::COD_CHECK);
            Graph::call('PATCH', '/drives/' . $d['id'] . '/items/' . rawurlencode((string) $it['id']),
                ['parentReference' => ['id' => $to], 'name' => date('Y-m-d_His') . ' ' . $it['name'], '@microsoft.graph.conflictBehavior' => 'rename']);
            self::log((string) $it['name'] . ' (SharePoint)', $r['ok'], $r['text'], $r['import_id'] ?? null);
            $n++;
        }
        return $n;
    }

    /** Ο φάκελος του γραμματοκιβωτίου (κορυφαίος ή μέσα στα Εισερχόμενα). */
    public static function mailFolder(): array
    {
        $c = Graph::config();
        $mb = '/users/' . rawurlencode($c['cod_mailbox']);
        $name = str_replace("'", "''", $c['cod_mail_folder']);
        foreach ([$mb . '/mailFolders', $mb . '/mailFolders/inbox/childFolders'] as $base) {
            $r = Graph::call('GET', $base . '?$filter=' . rawurlencode("displayName eq '$name'") . '&$select=id,displayName');
            if (!empty($r['value'][0])) {
                return $r['value'][0];
            }
        }
        throw new GraphException('Δεν βρέθηκε ο φάκελος «' . $c['cod_mail_folder'] . '» στο γραμματοκιβώτιο ' . $c['cod_mailbox'] . '.');
    }

    /** Αδιάβαστα μηνύματα του φακέλου: τα συνημμένα .xlsx/.csv καταχωρούνται και το μήνυμα σημειώνεται ως αναγνωσμένο. */
    public static function scanMailbox(): int
    {
        $c = Graph::config();
        if ($c['cod_mailbox'] === '' || !Graph::ready()) {
            return 0;
        }
        $mb = '/users/' . rawurlencode($c['cod_mailbox']);
        $f = self::mailFolder();
        $msgs = Graph::call('GET', $mb . '/mailFolders/' . rawurlencode((string) $f['id']) . '/messages?$filter=' . rawurlencode('isRead eq false and hasAttachments eq true') . '&$top=10&$select=id,subject,from');
        $n = 0;
        foreach ((array) ($msgs['value'] ?? []) as $m) {
            $att = Graph::call('GET', $mb . '/messages/' . rawurlencode((string) $m['id']) . '/attachments');
            foreach ((array) ($att['value'] ?? []) as $a) {
                $name = (string) ($a['name'] ?? '');
                if (($a['@odata.type'] ?? '') !== '#microsoft.graph.fileAttachment' || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXT, true)) {
                    continue;
                }
                $data = (string) base64_decode((string) ($a['contentBytes'] ?? ''), true);
                $r = self::importCod($name, $data, 'email «' . mb_substr((string) ($m['subject'] ?? ''), 0, 60) . '»');
                if (self::active('cod')) {
                    try {
                        self::upload(($r['ok'] ? self::COD_DONE : self::COD_CHECK) . '/' . date('Y-m-d_His') . ' ' . self::safe($name), $data);
                    } catch (\Throwable) {
                    }
                }
                self::log($name . ' (email)', $r['ok'], $r['text'], $r['import_id'] ?? null);
                $n++;
            }
            Graph::call('PATCH', $mb . '/messages/' . rawurlencode((string) $m['id']), ['isRead' => true]);
        }
        return $n;
    }

    /** Ημερήσια αρχεία (αναφορά PDF, αποστολές CSV) στην ώρα της καθημερινής αναφοράς, μία φορά την ημέρα. */
    public static function daily(?int $now = null): int
    {
        $now ??= time();
        $rc = \App\Services\Report::config();
        $day = date('Y-m-d', $now);
        if ((!self::active('reports') && !self::active('vouchers')) || Settings::meta('m365_files_day') === $day || date('H:i', $now) < $rc['time']) {
            return 0;
        }
        Settings::setMeta('m365_files_day', $day);
        $n = 0;
        $y = date('Y', $now);
        if (self::active('reports')) {
            self::upload('Αναφορές/' . $y . '/anafora-' . $day . '.pdf', \App\Services\Report::pdf(\App\Services\Report::data($day)));
            $n++;
        }
        if (self::active('vouchers')) {
            self::upload('Αποστολές/' . $y . '/apostoles-' . $day . '.csv', self::vouchersCsv($day));
            $n++;
        }
        self::log('Αρχεία ημέρας ' . date('d/m', $now), true, $n . ' αρχεία στο SharePoint');
        return $n;
    }

    public static function vouchersCsv(string $day): string
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Voucher', 'Μεταφορέας', 'Παραγγελία', 'Πελάτης', 'Πόλη', 'Αντικαταβολή', 'Δέματα', 'Ώρα', 'Δοκιμαστικό'], ';');
        foreach (App::db()->all("SELECT v.*, o.fincode, o.customer_name, o.ship_city FROM vouchers v LEFT JOIN orders o ON o.tenant_id = {T} AND o.findoc = v.findoc
                                  WHERE v.tenant_id = {T} AND v.status = 'active' AND v.created_at >= ? AND v.created_at <= ? ORDER BY v.created_at", [$day . ' 00:00:00', $day . ' 23:59:59']) as $v) {
            fputcsv($out, [$v['number'], \App\Carriers\Carriers::name((string) $v['carrier']), $v['fincode'], $v['customer_name'], $v['ship_city'],
                number_format((float) $v['cod'], 2, ',', ''), $v['parcels'], substr((string) $v['created_at'], 11, 5), ($v['source'] ?? '') === 'test' ? 'ναι' : ''], ';');
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }

    /** Ιστορικό των τελευταίων ενεργειών (για τις Ρυθμίσεις). */
    public static function log(string $what, bool $ok, string $text, ?int $importId = null): void
    {
        $l = (array) (json_decode((string) (Settings::meta('m365_files_log') ?: ''), true) ?: []);
        array_unshift($l, ['at' => now(), 'what' => mb_substr($what, 0, 120), 'ok' => $ok, 'text' => mb_substr($text, 0, 200), 'import' => $importId]);
        Settings::setMeta('m365_files_log', (string) json_encode(array_slice($l, 0, 20), JSON_UNESCAPED_UNICODE));
        if (!$ok) {
            Audit::log('m365.files', null, ['what' => $what, 'error' => $text], 'Microsoft 365 · ' . $what . ': ' . mb_substr($text, 0, 150), 'warning', 'settings');
        }
    }

    public static function history(): array
    {
        return (array) (json_decode((string) (Settings::meta('m365_files_log') ?: ''), true) ?: []);
    }
}
