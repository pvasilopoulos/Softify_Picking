<?php
/** Ρυθμίσεις → Αλλαγές παραγγελιών: είσοδος στις σελίδες του module (μέσα στη φόρμα των ρυθμίσεων· μόνο σύνδεσμοι, όχι πεδία). */
use Modules\Orderedit\Edits;
use Modules\Orderedit\Fields;

$pending = Edits::pendingCount();
$attention = (int) App\Core\App::db()->value("SELECT COUNT(*) FROM oe_requests WHERE tenant_id = {T} AND status IN ('conflict', 'failed', 'uncertain')");
$fieldsOn = count(array_filter(Fields::all(), static fn($f) => !empty($f['on'])));
$links = [
    ['/m/orderedit', 'edit', 'Αλλαγές παραγγελιών', $pending ? $pending . ' προς έγκριση' : 'Καμία προς έγκριση', $pending ? 'warn' : 'ok', can('orderedit.use') || can('orderedit.approve') || can('orderedit.manage')],
    ['/m/orderedit?tab=attention', 'alert', 'Θέλουν προσοχή', $attention ? $attention . ' με σύγκρουση ή σφάλμα SoftOne' : 'Καμία', $attention ? 'bad' : 'ok', can('orderedit.approve') || can('orderedit.manage')],
    ['/m/orderedit/setup', 'settings', 'Πεδία & δικαιώματα', $fieldsOn . ' ενεργά πεδία · ρόλοι · εξαιρέσεις χρηστών', 'ok', can('orderedit.manage')],
    ['/m/orderedit/bulk', 'columns', 'Μαζική αλλαγή', 'Ένα πεδίο σε πολλές παραγγελίες', 'ok', can('orderedit.bulk')],
];
?>
<h2>Αλλαγές παραγγελιών</h2>
<p class="lead">Επεξεργασία στοιχείων παραγγελίας με ενημέρωση του SoftOne. Η αλλαγή μιας παραγγελίας γίνεται από το κουμπί <b>Επεξεργασία</b> στην καρτέλα της ή στην Εκτέλεση.</p>
<div class="oe-set-links">
  <?php foreach ($links as [$href, $ic, $label, $sub, $tone, $ok]): if (!$ok) continue; ?>
  <a class="oe-set-link" href="<?= e($href) ?>"><span class="oe-set-ic"><?= icon($ic, 18) ?></span><span><b><?= e($label) ?></b><small class="<?= $tone === 'ok' ? 'muted' : $tone ?>"><?= e($sub) ?></small></span><?= icon('arrow-r', 15) ?></a>
  <?php endforeach; ?>
</div>
