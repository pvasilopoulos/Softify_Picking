<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Tenant;
use App\Services\BulkUnbatch;

/** Μαζική αποδέσμευση παραγγελιών από τα pickings: αριθμοί → έλεγχος → αποδέσμευση → λίστα επιστροφής στο ράφι. */
final class UnbatchController
{
    public function index(): string
    {
        return $this->page((string) input('codes', ''), '', null, $this->last());
    }

    public function check(): string
    {
        $text = (string) input('codes', '');
        $tokens = BulkUnbatch::parse($text);
        if (!$tokens) {
            flash('error', 'Γράψτε τουλάχιστον έναν αριθμό παραγγελίας.');
            return $this->page($text, (string) input('reason', ''), null, null);
        }
        return $this->page($text, (string) input('reason', ''), BulkUnbatch::check($tokens), null);
    }

    public function run(): never
    {
        $tokens = BulkUnbatch::parse((string) input('codes', ''));
        if (!$tokens) {
            flash('error', 'Γράψτε τουλάχιστον έναν αριθμό παραγγελίας.');
            redirect('/unbatch');
        }
        $res = BulkUnbatch::run($tokens, (string) input('reason', ''));
        $_SESSION['unbatch_last'] = ['tenant' => Tenant::id()] + $res;
        $n = count($res['released']);
        if ($n) {
            flash('success', $n === 1 ? 'Αποδεσμεύτηκε 1 παραγγελία.' : "Αποδεσμεύτηκαν $n παραγγελίες.");
        }
        if ($res['failed']) {
            flash('error', count($res['failed']) . ' δεν αποδεσμεύτηκαν· δείτε την αιτία παρακάτω.');
        }
        redirect('/unbatch?done=1');
    }

    public function printList(): string
    {
        $last = $this->last();
        if (!$last) {
            abort(404, 'Δεν υπάρχει πρόσφατη αποδέσμευση.');
        }
        return view('unbatch/print', ['title' => 'Επιστροφή στο ράφι', 'r' => $last], 'print');
    }

    /** Η τελευταία αποδέσμευση αυτού του χρήστη (στην τρέχουσα εταιρεία). */
    private function last(): ?array
    {
        $l = $_SESSION['unbatch_last'] ?? null;
        return is_array($l) && ($l['tenant'] ?? null) === Tenant::id() ? $l : null;
    }

    private function page(string $text, string $reason, ?array $rows, ?array $last): string
    {
        return view('unbatch/index', [
            'title' => 'Αποδέσμευση παραγγελιών', 'nav' => 'unbatch',
            'text' => $text, 'reason' => $reason, 'rows' => $rows, 'last' => input('done') ? $last : null, 'max' => BulkUnbatch::MAX,
        ]);
    }
}
