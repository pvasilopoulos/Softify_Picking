<div class="topbar"><div><h1>Picking</h1><div class="sub">Batches προς συλλογή με scanner</div></div><div class="grow"></div>
  <?php if (can('batches.create')): ?><a class="btn primary" href="/orders"><?= icon('batch', 16) ?> Νέο batch</a><?php endif; ?></div>
<?php
$tQty = array_sum(array_map(static fn($b) => (float) $b['qty'], $batches));
$tDone = array_sum(array_map(static fn($b) => (float) $b['done'], $batches));
$tOrd = array_sum(array_map(static fn($b) => (int) $b['n_orders'], $batches));
?>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if ($batches): ?>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('scan', 18) ?></span><div><small>Ανοιχτά batches</small><b class="num"><?= count($batches) ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('orders', 18) ?></span><div><small>Παραγγελίες σε picking</small><b class="num"><?= $tOrd ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('box', 18) ?></span><div><small>Τεμάχια συλλεγμένα</small><b class="num"><?= qty($tDone) ?></b> <span class="muted num">/ <?= qty($tQty) ?></span></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Συνολική πρόοδος</small><b class="num"><?= $tQty > 0 ? round(100 * $tDone / $tQty) : 0 ?>%</b></div></div>
  </div>
  <?php endif; ?>
  <div class="card list-card">
    <?php if ($batches): ?><div class="card-h"><?= icon('batch', 16) ?><div class="h-t"><b>Batches προς συλλογή</b><small>Πατήστε ένα batch για να ξεκινήσετε με τον scanner</small></div></div><?php endif; ?>
    <?php if (!$batches): ?><div class="empty"><?= icon('scan', 34) ?><div>Δεν υπάρχουν batches για picking.</div><?php if (can('batches.create')): ?><a class="btn primary" style="margin-top:12px" href="/orders">Νέο batch από τις Παραγγελίες</a><?php endif; ?></div><?php endif; ?>
    <?php foreach ($batches as $b): $pct = $b['qty'] > 0 ? round(100 * $b['done'] / $b['qty']) : 0; ?>
      <div class="batch-row">
        <a class="batch-head" href="/pick/<?= (int) $b['id'] ?>">
          <span class="stat-ic" style="background:var(--brand-soft);color:var(--brand)"><?= icon('scan', 20) ?></span>
          <div class="batch-meta"><b class="mono"><?= e($b['code']) ?></b><div class="muted"><?= e($b['user_name'] ?: '—') ?> · <?= (int) $b['n_orders'] ?> παραγγελίες · <?= qty($b['qty']) ?> τεμ. · <?= e(date('d/m H:i', strtotime((string) $b['created_at']))) ?></div></div>
          <div class="progress"><i style="width:<?= $pct ?>%"></i></div>
          <span class="num batch-pct"><b><?= $pct ?>%</b></span>
          <span class="btn primary sm"><?= $b['done'] > 0 ? 'Συνέχεια' : 'Έναρξη' ?> →</span>
        </a>
        <div class="batch-actions">
          <a class="btn ghost sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank" title="Picking list"><?= icon('printer', 15) ?></a>
          <?php if (can('batches.delete')): ?>
            <form method="post" action="/pick/<?= (int) $b['id'] ?>/delete" onsubmit="return confirm('Διαγραφή του picking <?= e($b['code']) ?>; Οι <?= (int) $b['n_orders'] ?> παραγγελίες επιστρέφουν στις εκκρεμείς.<?= can('batches.restore') ? ' Μπορεί να επανέλθει αργότερα.' : '' ?>')"><?= csrf_field() ?>
              <button class="btn ghost sm danger-text" title="Διαγραφή picking"><?= icon('trash', 15) ?></button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($deleted): ?>
  <div class="card" style="margin-top:16px">
    <div class="card-h"><?= icon('trash', 16) ?> Διαγραμμένα <span class="muted" style="font-weight:400">· τελευταίες 30 ημέρες</span></div>
    <table class="tbl">
      <thead><tr><th>Picking</th><th>Χρήστης</th><th class="r">Παραγγελίες</th><th class="r">Συλλεγμένα</th><th>Διαγραφή</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($deleted as $d): ?>
        <tr><td class="mono"><b><?= e($d['code']) ?></b></td><td><?= e($d['user_name'] ?: '—') ?></td>
          <td class="r num"><?= (int) $d['n_orders'] ?></td><td class="r num"><?= qty($d['picked']) ?></td>
          <td><?= e(date('d/m H:i', strtotime((string) $d['deleted_at']))) ?> <span class="muted">· <?= e($d['deleted_name'] ?: '—') ?></span></td>
          <td class="r"><form method="post" action="/pick/<?= (int) $d['id'] ?>/restore" onsubmit="return confirm('Επαναφορά του picking <?= e($d['code']) ?>; Επανέρχονται όσες παραγγελίες είναι ακόμη εκκρεμείς.')"><?= csrf_field() ?>
            <button class="btn sm"><?= icon('undo', 15) ?> Επαναφορά</button></form></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
