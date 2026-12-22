<?php
/** Ρυθμίσεις → Επιστροφές: είσοδος στις σελίδες του module (μέσα στη φόρμα των ρυθμίσεων· μόνο σύνδεσμοι, όχι πεδία). */
use Modules\Returns\Refunds;
use Modules\Returns\Returns;

$c = Returns::counts();
$on = count(Refunds::enabled());
$api = count(array_filter(array_keys(Refunds::PROVIDERS), static fn($k) => Refunds::provider($k) !== null));
$links = [
    ['/m/returns', 'undo', 'Επιστροφές', ((int) ($c['received'] ?? 0)) . ' σε έλεγχο · ' . ((int) ($c['refund'] ?? 0)) . ' προς επιστροφή χρημάτων', ($c['refund'] ?? 0) ? 'warn' : 'ok', can('returns.run') || can('returns.refund')],
    ['/m/returns/giftcards', 'gift', 'Gift cards', 'Έκδοση, επαναφόρτιση, χρέωση, κινήσεις', 'ok', can('returns.giftcards')],
    ['/m/returns/setup', 'settings', 'Ρυθμίσεις επιστροφών', $on . ' τρόποι επιστροφής χρημάτων · ' . ($api ? $api . ' με API' : 'χωρίς API πληρωμών'), 'ok', can('returns.manage')],
    ['/m/returns/reports', 'activity', 'Αναφορές', 'Λόγοι, είδη, μεγέθη, τρόποι επιστροφής', 'ok', can('returns.run') || can('returns.refund')],
];
?>
<h2>Επιστροφές</h2>
<p class="lead">Παραλαβή επιστροφών και αλλαγών με scan, επιστροφή χρημάτων με πολλούς τρόπους (μετρητά, κάρτα, gift card, τράπεζα, IRIS, PayPal, Viva, Stripe) και πιστωτικό στο SoftOne.</p>
<div class="oe-set-links">
  <?php foreach ($links as [$href, $ic, $label, $sub, $tone, $ok]): if (!$ok) continue; ?>
  <a class="oe-set-link" href="<?= e($href) ?>"><span class="oe-set-ic"><?= icon($ic, 18) ?></span><span><b><?= e($label) ?></b><small class="<?= $tone === 'ok' ? 'muted' : $tone ?>"><?= e($sub) ?></small></span><?= icon('arrow-r', 15) ?></a>
  <?php endforeach; ?>
</div>
