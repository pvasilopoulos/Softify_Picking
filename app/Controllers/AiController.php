<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Services\Ai\Ai;
use App\Services\Ai\AiException;
use App\Services\Ai\AiAudit;
use App\Services\Ai\Assistant;
use App\Services\Ai\Insights;

/**
 * Endpoints του AI. Κάθε λειτουργία θέλει το δικαίωμα ai.<λειτουργία> και το δικαίωμα της περιοχής της·
 * κάθε ενέργεια καταγράφεται στο ιστορικό AI (και οι απόπειρες χωρίς δικαίωμα). Καμία δεν αλλάζει δεδομένα, εκτός από τις ετικέτες σημειώσεων.
 */
final class AiController
{
    /** Εκτέλεση λειτουργίας με έλεγχο δικαιωμάτων και καταγραφή· επιστρέφει και το id της ενέργειας (για 👍/👎 και αποδοχή). */
    private function run(string $feature, ?string $area, callable $fn, ?string $ref = null): never
    {
        foreach (array_filter([Ai::perm($feature), $area]) as $p) {
            if (!can($p)) {
                Ai::deny($feature, $ref, 'Χωρίς δικαίωμα ' . $p);
                json_out(['ok' => false, 'error' => 'Δεν έχετε δικαίωμα για αυτή τη λειτουργία AI.'], 403);
            }
        }
        try {
            [$res, $id] = Ai::traced($feature, $ref, $fn);
            json_out(['ok' => true, 'run' => $id] + $res);
        } catch (AiException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => 'Σφάλμα: ' . mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** Βοηθός: ερώτηση με ιστορικό συνομιλίας στη συνεδρία. */
    public function chat(): never
    {
        if (input('reset') === '1') {
            unset($_SESSION['ai_chat']);
            json_out(['ok' => true, 'answer' => '', 'reset' => true]);
        }
        $q = trim((string) input('q', ''));
        if ($q === '') {
            json_out(['ok' => false, 'error' => 'Γράψτε μια ερώτηση.']);
        }
        $this->run('assistant', null, function () use ($q) {
            $hist = (array) ($_SESSION['ai_chat'] ?? []);
            $r = Assistant::ask(mb_substr($q, 0, 2000), $hist, (string) input('page', ''));
            $hist[] = ['role' => 'user', 'text' => $q];
            $hist[] = ['role' => 'assistant', 'text' => $r['answer']];
            $_SESSION['ai_chat'] = array_slice($hist, -Assistant::HISTORY * 2);
            return ['answer' => $r['answer'], 'tools' => $r['tools']];
        });
    }

    public function history(): never
    {
        json_out(['ok' => true, 'items' => array_values((array) ($_SESSION['ai_chat'] ?? [])), 'blocker' => can('ai.assistant') ? Ai::blocker('assistant') : 'Χωρίς δικαίωμα για τον βοηθό.']);
    }

    public function flags(): never
    {
        $this->run('flags', 'orders.view', fn() => ['done' => Insights::flagPending(40)]);
    }

    public function address(string $findoc): never
    {
        $this->run('address', 'orders.view', fn() => Insights::address((int) $findoc) + [
            // Εφαρμογή της πρότασης μέσω του module «Επεξεργασία παραγγελιών» (προεπισκόπηση → επιβεβαίωση → βάση και SoftOne)
            'fix' => \App\Core\Modules::on('orderedit') && can('orderedit.use') ? '/orders/' . (int) $findoc . '/edit' : null,
        ], 'order ' . (int) $findoc);
    }

    public function batch(): never
    {
        $this->run('batch', 'batches.create', fn() => Insights::batch(((int) input('n', 0)) ?: null));
    }

    public function shortage(string $findoc): never
    {
        $this->run('shortage', 'stock.issues', fn() => Insights::shortage((int) $findoc), 'order ' . (int) $findoc);
    }

    public function stock(): never
    {
        $this->run('stock', 'orders.view', fn() => Insights::stock());
    }

    public function daily(): never
    {
        $day = (string) input('day', date('Y-m-d'));
        $this->run('daily', 'dashboard.view', fn() => Insights::daily($day), 'day ' . mb_substr($day, 0, 10));
    }

    public function payload(): never
    {
        $call = (string) input('call', '');
        $this->run('payload', 'settings.manage', fn() => Insights::payloadRules($call, (string) input('wish', '')), 'call ' . mb_substr($call, 0, 30));
    }

    public function outbox(string $id): never
    {
        $this->run('outbox', 'soft1.monitor', fn() => ['text' => Insights::outbox((int) $id)], 'outbox ' . (int) $id);
    }

    /** Δοκιμή σύνδεσης από τις Ρυθμίσεις (μία μικρή κλήση). */
    public function test(): never
    {
        if (!can('ai.admin')) {
            json_out(['ok' => false, 'error' => 'Δεν έχετε δικαίωμα για τις ρυθμίσεις AI.'], 403);
        }
        try {
            [$t] = Ai::traced('assistant', 'test', fn() => Ai::text('assistant', Ai::preamble(), 'Απάντησε μόνο με τη λέξη «ΟΚ».', 'low', 'test'));
            json_out(['ok' => true, 'text' => $t]);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** 👍/👎 σε μια δική σας απάντηση. */
    public function feedback(): never
    {
        json_out(['ok' => Ai::feedback((int) input('run', 0), (int) input('v', 0), (string) input('note', ''))]);
    }

    /** Τι κάνατε με μια πρόταση (επιλογή απόφασης, αντιγραφή μηνύματος, προσθήκη κανόνων, batch). */
    public function accept(): never
    {
        json_out(['ok' => Ai::accept((int) input('run', 0), (string) input('what', 'used'), (string) input('value', '1'))]);
    }

    /** Σελίδα AI: ιστορικό (δικό σας ή όλων με ai.audit) και χρήση. */
    public function index(): string
    {
        if (!ai_on() && !can('ai.audit') && !can('ai.admin')) {
            abort(403);
        }
        $all = can('ai.audit');
        $tab = input('tab') === 'usage' && $all ? 'usage' : 'log';
        $f = AiAudit::filters($_GET, $all);
        return view('ai/index', [
            'title' => 'AI', 'nav' => 'ai', 'tab' => $tab, 'all' => $all, 'f' => $f,
            'rows' => $tab === 'log' ? AiAudit::search($f, 100, max(0, (int) input('page', 0)) * 100) : [],
            'total' => $tab === 'log' ? AiAudit::count($f) : 0,
            'usage' => $tab === 'usage' ? AiAudit::usage(max(1, min(365, (int) input('days', 30)))) : null,
            'users' => $all ? App::db()->all('SELECT id, name FROM users WHERE tenant_id = {T} ORDER BY name') : [],
        ]);
    }

    /** Λεπτομέρειες μιας ενέργειας (JSON). */
    public function show(string $id): never
    {
        $r = AiAudit::get((int) $id, can('ai.audit'));
        $r === null ? json_out(['ok' => false, 'error' => 'Δεν βρέθηκε.'], 404) : json_out(['ok' => true, 'run' => $r]);
    }

    /** Εξαγωγή CSV με τα τρέχοντα φίλτρα. */
    public function export(): never
    {
        if (!ai_on() && !can('ai.audit')) {
            abort(403);
        }
        $all = can('ai.audit');
        $f = AiAudit::filters($_GET, $all);
        \App\Core\Audit::log('ai.export', null, ['filters' => array_filter($f)], 'Εξαγωγή ιστορικού AI (CSV)', 'info', 'ai');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ai-log-' . date('Ymd-Hi') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['id', 'ώρα', 'χρήστης', 'λειτουργία', 'αναφορά', 'κατάσταση', 'μοντέλο', 'κλήσεις', 'tokens in', 'tokens out', 'κόστος $', 'ms', 'αξιολόγηση', 'αποδοχή', 'σφάλμα', 'ερώτηση', 'απάντηση', 'εργαλεία'], ';');
        foreach (AiAudit::search($f, 50000, 0, true) as $r) {
            fputcsv($out, [$r['id'], $r['created_at'], $r['user_id'] ? $r['user_name'] : 'Σύστημα (αυτόματα)', $r['feature'], $r['ref'], $r['status'], $r['model'], $r['calls'], $r['tokens_in'], $r['tokens_out'],
                number_format((float) $r['cost'], 6, '.', ''), $r['ms'], $r['feedback'], $r['accepted'], $r['error'], $r['question'], $r['answer'], $r['tools']], ';');
        }
        fclose($out);
        exit;
    }
}
