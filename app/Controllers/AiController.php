<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Ai\Ai;
use App\Services\Ai\AiException;
use App\Services\Ai\Assistant;
use App\Services\Ai\Insights;

/** Endpoints του AI (JSON). Όλα απαιτούν ai.use + το δικαίωμα της περιοχής· κανένα δεν αλλάζει δεδομένα, εκτός από τις ετικέτες σημειώσεων. */
final class AiController
{
    private function run(callable $fn): never
    {
        try {
            json_out(['ok' => true] + $fn());
        } catch (AiException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'error' => 'Σφάλμα: ' . mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    private function need(string $perm): void
    {
        if (!can($perm)) {
            json_out(['ok' => false, 'error' => 'Δεν έχετε δικαίωμα για αυτή την ενέργεια.'], 403);
        }
    }

    /** Βοηθός: ερώτηση με ιστορικό συνομιλίας στη συνεδρία. */
    public function chat(): never
    {
        $this->run(function () {
            $q = trim((string) input('q', ''));
            if (input('reset') === '1') {
                unset($_SESSION['ai_chat']);
                return ['answer' => '', 'reset' => true];
            }
            if ($q === '') {
                throw new AiException('Γράψτε μια ερώτηση.');
            }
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
        json_out(['ok' => true, 'items' => array_values((array) ($_SESSION['ai_chat'] ?? [])), 'blocker' => Ai::blocker('assistant')]);
    }

    public function flags(): never
    {
        $this->need('orders.view');
        $this->run(fn() => ['done' => Insights::flagPending(40)]);
    }

    public function address(string $findoc): never
    {
        $this->need('orders.view');
        $this->run(fn() => Insights::address((int) $findoc));
    }

    public function batch(): never
    {
        $this->need('batches.create');
        $this->run(fn() => Insights::batch(((int) input('n', 0)) ?: null));
    }

    public function shortage(string $findoc): never
    {
        $this->need('stock.issues');
        $this->run(fn() => Insights::shortage((int) $findoc));
    }

    public function stock(): never
    {
        $this->need('orders.view');
        $this->run(fn() => Insights::stock());
    }

    public function daily(): never
    {
        $this->need('dashboard.view');
        $this->run(fn() => Insights::daily((string) input('day', date('Y-m-d'))));
    }

    public function payload(): never
    {
        $this->need('settings.manage');
        $this->run(fn() => Insights::payloadRules((string) input('call', ''), (string) input('wish', '')));
    }

    public function outbox(string $id): never
    {
        $this->need('soft1.monitor');
        $this->run(fn() => ['text' => Insights::outbox((int) $id)]);
    }

    /** Δοκιμή σύνδεσης από τις Ρυθμίσεις (μία μικρή κλήση). */
    public function test(): never
    {
        $this->need('settings.manage');
        $this->run(fn() => ['text' => Ai::text('assistant', Ai::preamble(), 'Απάντησε μόνο με τη λέξη «ΟΚ».', 'low', 'test')]);
    }
}
