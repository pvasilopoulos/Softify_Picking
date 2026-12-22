<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;

/**
 * Ζωντανή ενημέρωση σελίδων. Πηγή αλλαγών είναι το ιστορικό (events): ο αριθμός της τελευταίας εγγραφής
 * είναι η «έκδοση» των δεδομένων. Οι σελίδες ρωτούν /live?v=N και παίρνουν ό,τι άλλαξε μετά το N,
 * με θέματα (topics) ώστε κάθε σελίδα να αντιδρά μόνο σε ό,τι την αφορά.
 */
final class Live
{
    /** Συχνότητα ελέγχου (δευτ.) · 0 = κλειστό. */
    public const STEPS = [3 => '3″', 5 => '5″', 10 => '10″', 0 => 'Κλειστό'];
    /** Πάνω από τόσες αλλαγές μαζί: «άλλαξαν πολλά», οι σελίδες ανανεώνονται χωρίς λεπτομέρειες. */
    public const LIMIT = 150;

    /** Ποιες σελίδες ανανεώνονται και με ποια θέματα (ακριβής διαδρομή· οι οθόνες picking / εκτέλεσης χειρίζονται μόνες τους). */
    public const PAGES = [
        '/dashboard' => ['orders', 'batches', 'issues', 'ship'],
        '/orders' => ['orders'],
        '/pick' => ['batches'],
        '/execute' => ['batches'],
        '/issues' => ['issues'],
        '/shipments' => ['ship'],
        '/cod' => ['ship'],
        '/receive' => ['receive'],
        '/counts' => ['counts'],
        '/stock/replenish' => ['stock'],
        '/team' => ['batches'],
        '/m/orderedit' => ['orderedit'],
        '/m/returns' => ['returns'],
    ];

    public static function seconds(): int
    {
        $s = (int) App::config('app.live_seconds', 5);
        return array_key_exists($s, self::STEPS) ? $s : 5;
    }

    public static function version(): int
    {
        return (int) App::db()->value('SELECT MAX(id) FROM events WHERE tenant_id = {T}');
    }

    /** Τα θέματα της σελίδας (κενό = η σελίδα δεν ανανεώνεται αυτόματα, μόνο οι μετρητές του μενού). */
    public static function pageTopics(string $path): array
    {
        return self::PAGES[rtrim($path, '/') ?: '/'] ?? [];
    }

    /** Ρυθμίσεις για τη σελίδα (meta name=live). */
    public static function meta(string $path): array
    {
        return ['v' => self::version(), 's' => self::seconds(), 't' => \App\Core\Tenant::id(), 'u' => (int) Auth::id(), 'topics' => self::pageTopics($path)];
    }

    /** Θέματα ενός συμβάντος. Κενό = δεν αφορά καμία οθόνη (σύνδεση, ρυθμίσεις, εξαγωγές…). */
    public static function topics(string $type, ?string $ref, array $data): array
    {
        $o = $ref !== null && $ref !== '' ? ['order:' . $ref] : [];
        // Συμβάντα με κωδικό παραγγελίας ως ref (π.χ. αποφάσεις έλλειψης) φέρνουν το findoc / batch στα δεδομένα
        if (isset($data['findoc']) && is_numeric($data['findoc'])) {
            $o[] = 'order:' . (int) $data['findoc'];
        }
        $b = static fn($id) => $id ? ['batch:' . $id] : [];
        return match (true) {
            $type === 'unbatch' => array_merge(['orders', 'batches', 'issues'], $o, $b($data['batch_id'] ?? null)),
            in_array($type, ['batch.delete', 'batch.restore', 'batch.release'], true) => array_merge(['orders', 'batches', 'issues'], $b($ref)),
            $type === 'batch_create' => ['orders', 'batches'],
            in_array($type, ['pick_finish', 'pick.take'], true) => array_merge(['batches', 'issues'], $b($ref)),
            in_array($type, ['execute', 'execute_failed', 'pack'], true) => array_merge(['orders', 'batches', 'ship'], $o),
            in_array($type, ['voucher', 'voucher_cancel', 'voucher_error', 'carrier_change'], true) => array_merge(['batches', 'ship'], $o),
            str_starts_with($type, 'order.') => array_merge(['orders', 'batches', 'issues'], $o, $b($data['batch_id'] ?? null)),
            $type === 'orderedit' || $type === 'orderedit.manual_done' => array_merge(['orders', 'batches', 'ship', 'orderedit'], $o, $b($data['batch_id'] ?? null)),
            str_starts_with($type, 'orderedit.') => array_merge(['orderedit'], $o),
            str_starts_with($type, 'returns.') => ['returns'],
            $type === 'sync' => ($data['new'] ?? 0) || ($data['closed'] ?? 0) || ($data['changed'] ?? 0) ? ['orders', 'batches', 'issues', 'stock'] : [],
            str_starts_with($type, 'sync.') => ['orders', 'batches'],
            str_starts_with($type, 'stock.issue') || str_starts_with($type, 'stock.fix') => ['issues', 'stock'],
            str_starts_with($type, 'stock.transfer') => ['stock'],
            $type === 'stock.count' || str_starts_with($type, 'counts.') => ['counts', 'stock'],
            str_starts_with($type, 'receive.') => ['receive', 'stock'],
            str_starts_with($type, 'shipment.') || str_starts_with($type, 'cod.') || in_array($type, ['track', 'geniki_close', 'acs_pickup_list'], true) => ['ship'],
            default => [],
        };
    }

    /**
     * Αλλαγές μετά την έκδοση $v.
     * @return array{v:int, changes:list<array>, reset?:bool}
     */
    public static function since(int $v): array
    {
        $db = App::db();
        $rows = $db->all('SELECT e.id, e.type, e.ref, e.data, e.user_id, u.name AS user_name FROM events e LEFT JOIN users u ON u.tenant_id = {T} AND u.id = e.user_id
            WHERE e.tenant_id = {T} AND e.id > ? ORDER BY e.id LIMIT ' . (self::LIMIT + 1), [$v]);
        if (count($rows) > self::LIMIT) {
            return ['v' => self::version(), 'changes' => [], 'reset' => true];
        }
        $out = [];
        $findocs = [];
        foreach ($rows as $r) {
            $v = max($v, (int) $r['id']);
            $data = json_decode((string) $r['data'], true) ?: [];
            $topics = self::topics((string) $r['type'], $r['ref'], $data);
            if (!$topics) {
                continue;
            }
            $c = ['id' => (int) $r['id'], 'type' => (string) $r['type'], 'ref' => $r['ref'], 'topics' => $topics,
                'by' => $r['user_name'] ?: null, 'mine' => $r['user_id'] !== null && (int) $r['user_id'] === (int) Auth::id()];
            if (isset($data['findoc']) && is_numeric($data['findoc'])) {
                $c['findoc'] = (int) $data['findoc'];
                $findocs[] = $c['findoc'];
            } elseif (in_array('order:' . $r['ref'], $topics, true) && ctype_digit((string) $r['ref'])) {
                $c['findoc'] = (int) $r['ref'];
                $findocs[] = (int) $r['ref'];
            }
            $out[] = $c;
        }
        if ($findocs) {
            $fc = [];
            foreach ($db->all('SELECT findoc, fincode FROM orders WHERE tenant_id = {T} AND findoc IN (' . Db::in($findocs) . ')', array_values(array_unique($findocs))) as $o) {
                $fc[(int) $o['findoc']] = (string) $o['fincode'];
            }
            foreach ($out as &$c) {
                if (isset($c['findoc'])) {
                    $c['fincode'] = $fc[$c['findoc']] ?? (string) $c['findoc'];
                }
            }
            unset($c);
        }
        foreach ($out as &$c) {
            $c['text'] = self::text($c);
        }
        unset($c);
        return ['v' => $v, 'changes' => $out];
    }

    /** Σύντομη περιγραφή για ειδοποίηση. */
    public static function text(array $c): string
    {
        $o = $c['fincode'] ?? $c['ref'] ?? '';
        $by = $c['by'] ? ' (' . $c['by'] . ')' : '';
        return match (true) {
            $c['type'] === 'unbatch' => "Η παραγγελία $o αποδεσμεύτηκε$by",
            $c['type'] === 'batch_create' => "Νέο batch $o$by",
            $c['type'] === 'batch.delete' => "Διαγράφηκε picking$by",
            $c['type'] === 'batch.release' => "Αποδεσμεύτηκε batch$by",
            $c['type'] === 'execute' => "Εκτελέστηκε η $o$by",
            $c['type'] === 'pack' => "Συσκευάστηκε η $o$by",
            str_starts_with($c['type'], 'voucher') => "Voucher για την $o$by",
            str_starts_with($c['type'], 'order.') => "Απόφαση έλλειψης για την $o$by",
            $c['type'] === 'orderedit' || $c['type'] === 'orderedit.manual_done' => "Άλλαξαν στοιχεία της $o$by",
            $c['type'] === 'orderedit.request' => "Αλλαγή της $o προς έγκριση$by",
            str_starts_with($c['type'], 'orderedit.') => "Αλλαγή της $o$by",
            str_starts_with($c['type'], 'sync') => 'Νέα δεδομένα από το SoftOne',
            in_array($c['type'], ['pick_finish', 'pick.take'], true) => "Αλλαγή σε picking$by",
            default => 'Νέες αλλαγές' . $by,
        };
    }

    /** Μετρητές του μενού (κλειδί → πλήθος) για τον τρέχοντα χρήστη. */
    public static function counts(): array
    {
        $db = App::db();
        $c = [
            'orders' => (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'"),
            'execute' => (int) $db->value("SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND status = 'open'"),
            'issues' => can('stock.issues') ? (int) $db->value("SELECT COUNT(DISTINCT mtrl) FROM stock_issues WHERE tenant_id = {T} AND status = 'open'") + Shortage::attention() : 0,
            'counts' => 0, 'receive' => 0, 'shipments' => 0,
            'soft1' => (int) $db->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND status IN ('failed','uncertain')"),
        ];
        try {
            $c['counts'] = can('counts.run') ? (int) $db->value("SELECT COUNT(*) FROM count_tasks WHERE tenant_id = {T} AND status = 'open'") : 0;
        } catch (\Throwable) {
        }
        try {
            $c['receive'] = can('receive.run') ? \App\Controllers\ReceiveController::openCount() : 0;
        } catch (\Throwable) {
        }
        try {
            $c['shipments'] = can('shipments.view') ? Tracking::problemCount() : 0;
        } catch (\Throwable) {
        }
        foreach (['Ροή εργασίας', 'Σύστημα', 'Ασφάλεια'] as $g) {
            foreach (\App\Core\Modules::menu($g) as $it) {
                $c[$it[0]] = (int) ($it[5] ?? 0);
            }
        }
        return $c;
    }
}
