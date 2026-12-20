<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Settings;
use App\Services\Execute;
use App\Services\Fifo;

/** Ανάλυση αποθέματος: πώς υπολογίστηκε η διαθεσιμότητα κάθε παραγγελίας, βήμα-βήμα και ανά είδος, και τι αξίζει να αναπληρωθεί. */
final class StockController
{
    /** @return array{plan:array,items:list<array>,orders:list<array>,restock:list<array>} */
    public static function analyse(): array
    {
        $plan = (new Fifo())->plan();
        $items = [];
        foreach (App::db()->all("SELECT l.mtrl, MAX(l.item_code) code, MAX(l.item_name) name, MAX(l.color) color, MAX(l.size) size, MAX(l.bin) bin, MAX(l.erp_mtrl) erp_mtrl,
                                        MAX(l.image_url) image_url, MAX(l.model_code) model, MAX(l.barcode) barcode
                                   FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc WHERE l.tenant_id = {T} AND o.status IN ('open','batched') GROUP BY l.mtrl") as $i) {
            $m = (int) $i['mtrl'];
            $t = $plan['trace'][$m] ?? [];
            $need = array_sum(array_column($t, 'need'));
            $got = array_sum(array_column($t, 'got'));
            $i += ['stock' => $plan['stock'][$m]['qty'] ?? 0.0, 'start' => $plan['stock'][$m]['start'] ?? 0.0, 'need' => $need, 'got' => $got, 'trace' => $t, 'known' => isset($plan['stock'][$m])];
            $i['short'] = max(0.0, $need - $i['start']);
            $i['blocked'] = count(array_filter($t, static fn($x) => $x['got'] < $x['need']));
            $i['unlock'] = 0;
            $i['unlock_val'] = 0.0;
            $items[$m] = $i;
        }
        // Ποιες παραγγελίες «κολλάνε» σε ένα μόνο είδος: αν αναπληρωθεί αυτό, γίνονται πλήρεις
        $shortBy = [];
        foreach ($plan['trace'] as $m => $rows) {
            foreach ($rows as $x) {
                if ($x['got'] < $x['need']) {
                    $shortBy[$x['findoc']][$m] = ($shortBy[$x['findoc']][$m] ?? 0) + $x['need'] - $x['got'];
                }
            }
        }
        $orders = [];
        foreach ($plan['orders'] as $o) {
            $o['short_items'] = count($shortBy[$o['findoc']] ?? []);
            if ($o['short_items'] === 1 && $o['status'] === 'open') {
                $m = (int) array_key_first($shortBy[$o['findoc']]);
                if (isset($items[$m])) {
                    $items[$m]['unlock']++;
                    $items[$m]['unlock_val'] += (float) $o['val'];
                }
            }
            $orders[] = $o;
        }
        $items = array_values($items);
        usort($items, static fn($a, $b) => [$b['short'] > 0, $b['blocked'], $b['need']] <=> [$a['short'] > 0, $a['blocked'], $a['need']]);
        $restock = array_values(array_filter($items, static fn($x) => $x['short'] > 0));
        usort($restock, static fn($a, $b) => [$b['unlock'], $b['unlock_val'], $b['blocked'], $b['short']] <=> [$a['unlock'], $a['unlock_val'], $a['blocked'], $a['short']]);
        return ['plan' => $plan, 'items' => $items, 'orders' => $orders, 'restock' => $restock];
    }

    public function index(): string
    {
        $a = self::analyse();
        $plan = $a['plan'];
        $o = array_values(array_filter($a['orders'], static fn($x) => $x['status'] === 'open'));
        $sum = Fifo::summary($plan);
        $items = $a['items'];
        return view('stock/index', [
            'title' => 'Ανάλυση αποθέματος', 'nav' => 'stock', 'plan' => $plan, 'items' => $items, 'orders' => $a['orders'], 'restock' => $a['restock'],
            'q' => trim((string) input('q', '')), 'tab' => in_array(input('tab'), ['items', 'orders', 'restock', 'rule'], true) ? (string) input('tab') : 'items',
            'reserveMode' => Execute::reserveMode(), 'convertMode' => Execute::convertMode(), 'sum' => $sum, 'lastSync' => Settings::meta('last_sync'),
            'kpi' => [
                'orders' => count($o), 'full' => $sum['full'], 'partial' => $sum['partial'], 'none' => $sum['none'],
                'batched' => count($a['orders']) - count($o),
                'items' => count($items), 'short' => count($a['restock']),
                'short_qty' => array_sum(array_column($a['restock'], 'short')),
                'need' => array_sum(array_column($items, 'need')), 'got' => array_sum(array_column($items, 'got')),
                'unlock' => array_sum(array_column($a['restock'], 'unlock')),
                'zero' => count(array_filter($items, static fn($x) => $x['stock'] <= 0)),
            ],
        ]);
    }

    /** Αναφορά: απόθεμα ανά χώρο (κύριος + ενημερωτικοί), ζήτηση και ελλείψεις που καλύπτονται από άλλον χώρο. */
    public function stores(): string
    {
        $r = \App\Services\StoreReport::build();
        $tr = can('stock.transfer') ? ['sources' => \App\Services\Transfers::sources(), 'fly' => \App\Services\Transfers::inflight(), 'cfg' => \App\Services\Transfers::config(), 'blocker' => \App\Services\Transfers::blocker()] : null;
        return view('stock/stores', ['title' => 'Απόθεμα ανά χώρο', 'nav' => 'stores', 'lastSync' => Settings::meta('last_sync'), 'tr' => $tr,
            'trRecent' => \App\Services\Transfers::recent(), 'trByMtrl' => \App\Services\Transfers::recentByMtrl()] + $r);
    }

    /** Αναπλήρωση της αποθήκης από άλλους χώρους. */
    public function replenish(): string
    {
        $p = \App\Services\Replenish::plan();
        $tr = can('stock.transfer') ? ['blocker' => \App\Services\Transfers::blocker()] : null;
        return view('stock/replenish', ['title' => 'Αναπλήρωση', 'nav' => 'replenish', 'lastSync' => Settings::meta('last_sync'), 'tr' => $tr,
            'trRecent' => \App\Services\Transfers::recent(8)] + $p);
    }

    public function replenishSettings(): never
    {
        Settings::set('app.repl_min', max(0, min(1000, (int) input('repl_min', 1))));
        Settings::set('app.repl_days', max(1, min(90, (int) input('repl_days', 7))));
        Settings::set('app.repl_window', max(7, min(180, (int) input('repl_window', 30))));
        Settings::set('app.repl_keep', max(0, min(100, (int) input('repl_keep', 1))));
        Settings::set('app.repl_sold_only', (bool) input('repl_sold_only'));
        \App\Core\Audit::log('settings.change', 'Κανόνας αναπλήρωσης');
        flash('success', 'Ο κανόνας αναπλήρωσης αποθηκεύτηκε.');
        redirect('/stock/replenish');
    }

    /** Δημιουργία ενδοδιακινήσεων από την αναφορά: ένα ITEDOC ανά χώρο προέλευσης. */
    public function transfer(): never
    {
        $back = (string) input('back', '') === '/stock/replenish' ? '/stock/replenish' : '/stock/stores#transfers';
        $lines = [];
        foreach ((array) ($_POST['tl'] ?? []) as $l) {
            if (is_array($l) && !empty($l['on'])) {
                $lines[] = ['mtrl' => $l['mtrl'] ?? 0, 'from' => $l['from'] ?? '', 'qty' => $l['qty'] ?? 0];
            }
        }
        try {
            $res = (new \App\Services\Transfers())->create($lines, (string) input('note', ''));
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect($back);
        }
        $ok = array_filter($res, static fn($r) => $r['status'] === 'sent');
        $msg = [];
        foreach ($res as $r) {
            $msg[] = \App\Services\Stores::label($r['from']) . ': ' . ($r['status'] === 'sent' ? $r['doc'] . ' (' . qty($r['qty']) . ' τεμ.)' : ($r['status'] === 'uncertain' ? 'προς έλεγχο — ' : 'αποτυχία — ') . $r['error']);
        }
        flash(count($ok) === count($res) ? 'success' : 'error', (count($ok) === count($res) ? 'Δημιουργήθηκαν ' . count($ok) . ' ενδοδιακινήσεις: ' : 'Ενδοδιακινήσεις: ') . implode(' · ', $msg));
        redirect($back);
    }

    public function transferResend(string $id): never
    {
        try {
            $r = (new \App\Services\Transfers())->send((int) $id);
            flash($r['status'] === 'sent' ? 'success' : 'error', $r['status'] === 'sent' ? 'Στάλθηκε: ' . $r['doc'] : 'Αποτυχία: ' . $r['error']);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/stock/stores#transfers');
    }

    public function transferCancel(string $id): never
    {
        try {
            (new \App\Services\Transfers())->cancel((int) $id, 'Ακύρωση από τον χρήστη');
            flash('success', 'Η ενδοδιακίνηση ακυρώθηκε.');
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/stock/stores#transfers');
    }

    /** Λίστα συλλογής για το προσωπικό του χώρου προέλευσης. */
    public function transferPrint(string $id): string
    {
        $t = App::db()->one('SELECT t.*, u.name AS user_name FROM transfers t LEFT JOIN users u ON u.tenant_id = t.tenant_id AND u.id = t.created_by WHERE t.tenant_id = {T} AND t.id = ?', [(int) $id]) ?? abort(404);
        $lines = (array) json_decode((string) $t['items'], true);
        usort($lines, static fn($a, $b) => strnatcasecmp((string) $a['bin'], (string) $b['bin']) ?: strnatcasecmp((string) $a['code'], (string) $b['code']));
        return view('stock/transfer_print', ['title' => 'Ενδοδιακίνηση T' . $t['id'], 't' => $t, 'lines' => $lines], 'print');
    }

    public function storesExport(): never
    {
        $r = \App\Services\StoreReport::build();
        event('stock_stores_export', null, ['rows' => count($r['rows'])]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="apothema-xoroi-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $num = static fn($v) => str_replace('.', ',', (string) round((float) $v, 2));
        $safe = static fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
        fputcsv($out, array_merge(['SKU', 'Μοντέλο', 'Είδος', 'Χρώμα', 'Μέγεθος', 'Θέση', 'Barcode', (count($r['mains']) > 1 ? 'Σύνολο κατανομής' : \App\Services\Stores::mainName())], array_values($r['stores']),
            ['Σύνολο', 'Ζήτηση εκκρεμών', 'Παραγγελίες', 'Έλλειψη αποθήκης', 'Υπάρχει σε άλλο χώρο']), ';');
        foreach ($r['rows'] as $i) {
            fputcsv($out, array_map($safe, array_merge([$i['code'], $i['model'], $i['name'], $i['color'], $i['size'], $i['bin'], $i['barcode'], $num($i['main'])],
                array_map($num, array_values($i['stores'])), [$num($i['total']), $num($i['need']), $i['orders'], $num($i['short']), $num($i['transfer'])])), ';');
        }
        fclose($out);
        exit;
    }

    /** Εξαγωγή CSV: είδη με απόθεμα, ζήτηση, έλλειψη και παραγγελίες που ξεκλειδώνει η αναπλήρωση. */
    public function export(): never
    {
        $a = self::analyse();
        event('stock_export', null, ['rows' => count($a['items'])]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="apothema-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $num = static fn($v) => str_replace('.', ',', (string) round((float) $v, 2));
        $safe = static fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
        fputcsv($out, ['SKU', 'Είδος', 'Χρώμα', 'Μέγεθος', 'Θέση', 'Barcode', 'Απόθεμα', 'Διαθέσιμο', 'Ζήτηση', 'Κατανεμήθηκαν', 'Έλλειψη', 'Παραγγελίες που περιμένουν', 'Ξεκλειδώνει παραγγελίες', 'Αξία που ξεκλειδώνει'], ';');
        foreach ($a['items'] as $i) {
            fputcsv($out, array_map($safe, [$i['code'], $i['name'], $i['color'], $i['size'], $i['bin'], $i['barcode'], $num($i['stock']), $num($i['start']), $num($i['need']),
                $num($i['got']), $num($i['short']), $i['blocked'], $i['unlock'], $num($i['unlock_val'])]), ';');
        }
        fclose($out);
        exit;
    }
}
