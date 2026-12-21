<?php
/**
 * Αλλαγές παραγγελιών: προς έγκριση, θέλουν προσοχή, ιστορικό.
 * @var string $tab @var string $q @var list<array> $rows @var array $counts @var bool $mine
 */
$tabs = ['pending' => ['check', 'Προς έγκριση', $counts['pending']], 'attention' => ['alert', 'Θέλουν προσοχή', $counts['attention']], 'all' => ['activity', 'Ιστορικό', null]];
if (!can('orderedit.approve') && !can('orderedit.manage')) {
    unset($tabs['pending'], $tabs['attention']);
}
?>
<div class="topbar">
  <div><h1>Αλλαγές παραγγελιών</h1><div class="sub">Αλλαγές πεδίων παραγγελιών από την εφαρμογή προς το SoftOne · έγκριση, αποτυχίες, ιστορικό<?= $mine ? ' · οι δικές σας αλλαγές' : '' ?></div></div>
  <div class="grow"></div>
  <?php if (can('settings.manage')): ?><a class="btn ghost" href="/settings#orderedit"><?= icon('arrow-r', 15) ?> Ρυθμίσεις</a><?php endif; ?>
  <?php if (can('orderedit.bulk')): ?><a class="btn" href="/m/orderedit/bulk"><?= icon('columns', 15) ?> Μαζική αλλαγή</a><?php endif; ?>
  <?php if (can('orderedit.manage')): ?><a class="btn" href="/m/orderedit/setup"><?= icon('settings', 15) ?> Πεδία & δικαιώματα</a><?php endif; ?>
</div>
<div class="content oe">
  <?= partial('partials/flashes') ?>
  <section class="card">
    <div class="oe-bar">
      <nav class="tabs" style="margin:0"><?php foreach ($tabs as $k => [$ic, $label, $n]): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="/m/orderedit?tab=<?= $k ?>"><?= icon($ic, 15) ?> <?= e($label) ?><?php if ($n): ?> <i class="pill<?= $k === 'attention' ? ' bad' : '' ?>"><?= (int) $n ?></i><?php endif; ?></a><?php endforeach; ?></nav>
      <span class="grow"></span>
      <form method="get" action="/m/orderedit" class="oe-search"><input type="hidden" name="tab" value="<?= e($tab) ?>">
        <label class="s1-q"><?= icon('search', 14) ?><input type="search" name="q" value="<?= e($q) ?>" placeholder="Παραγγελία, πελάτης, χρήστης…"></label></form>
    </div>
    <?php if (!$rows): ?>
      <p class="oe-p muted"><?= match ($tab) { 'pending' => 'Καμία αλλαγή δεν περιμένει έγκριση.', 'attention' => 'Καμία αλλαγή δεν απέτυχε.', default => 'Δεν υπάρχουν αλλαγές' . ($q !== '' ? ' για «' . e($q) . '»' : '') . '.' } ?></p>
      <?php if ($tab === 'all' && $q === ''): ?><p class="oe-p muted">Η επεξεργασία γίνεται από την καρτέλα της παραγγελίας (Παραγγελίες → παραγγελία → <?= icon('edit', 13) ?> Επεξεργασία) ή από την οθόνη Εκτέλεσης.</p><?php endif; ?>
    <?php else: ?>
      <?= partial('@orderedit/_requests', ['rows' => $rows, 'showOrder' => true, 'back' => '/m/orderedit?tab=' . $tab]) ?>
    <?php endif; ?>
  </section>
</div>
