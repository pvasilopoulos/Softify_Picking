<div class="topbar"><div><h1>Εκτέλεση</h1><div class="sub">Batches σε εξέλιξη και σημερινά</div></div><div class="grow"></div><?php if ($acsLive ?? false): ?><?php foreach ($pickupLists as $pl): ?><a class="btn" target="_blank" href="/carriers/acs/pickup-list/<?= e($pl) ?>"><?= icon('printer', 16) ?> Λίστα ACS <?= e($pl) ?></a><?php endforeach; ?><form method="post" action="/carriers/acs/pickup-list" target="_blank" onsubmit="return confirm('Έκδοση λίστας παραλαβής ACS για σήμερα; Μετά από αυτό τα voucher της ημέρας δεν διαγράφονται.')"><?= csrf_field() ?><button class="btn"><?= icon('truck', 16) ?> Λίστα παραλαβής ACS</button></form><?php endif; ?><?php if ($genikiLive ?? false): ?><form method="post" action="/carriers/geniki/close" onsubmit="return confirm('Κλείσιμο των σημερινών αποστολών στη Γενική Ταχυδρομική; Μετά δεν ακυρώνονται.')"><?= csrf_field() ?><button class="btn"><?= icon('truck', 16) ?> Κλείσιμο ημέρας Γενικής</button></form><?php endif; ?><a class="btn primary" href="/orders"><?= icon('batch', 16) ?> Νέο batch</a></div>
<?php
$tAll = array_sum(array_map(static fn($b) => (int) $b['n_total'], $batches));
$tEx = array_sum(array_map(static fn($b) => (int) $b['n_done'], $batches));
$nOpen = count(array_filter($batches, static fn($b) => $b['status'] === 'open'));
?>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if ($batches): ?>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('batch', 18) ?></span><div><small>Σε εξέλιξη</small><b class="num"><?= $nOpen ?></b></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Ολοκληρωμένα batches</small><b class="num"><?= count($batches) - $nOpen ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('orders', 18) ?></span><div><small>Παραγγελίες εκτελεσμένες</small><b class="num"><?= $tEx ?></b> <span class="muted num">/ <?= $tAll ?></span></div></div>
    <div class="kpi <?= $tAll - $tEx ? 'warn' : 'ok' ?>"><span class="kpi-ic"><?= icon('clock', 18) ?></span><div><small>Απομένουν</small><b class="num"><?= $tAll - $tEx ?></b></div></div>
  </div>
  <?php endif; ?>
  <div class="card list-card">
    <?php if ($batches): ?><div class="card-h"><?= icon('play', 16) ?><div class="h-t"><b>Batches</b><small>Έλεγχος, παραστατικό SoftOne, voucher και εκτύπωση ανά παραγγελία</small></div></div><?php endif; ?>
    <?php if (!$batches): ?><div class="empty"><?= icon('batch', 34) ?><div>Δεν υπάρχουν batches. Δημιουργήστε ένα από τις Παραγγελίες.</div></div><?php endif; ?>
    <?php foreach ($batches as $b): $pct = $b['n_total'] ? round(100 * $b['n_done'] / $b['n_total']) : 0; ?>
      <a class="batch-head ex-row" href="/execute/batch/<?= (int) $b['id'] ?>">
        <span class="stat-ic" style="background:var(--<?= $b['status'] === 'open' ? 'brand' : 'ok' ?>-soft);color:var(--<?= $b['status'] === 'open' ? 'brand' : 'ok' ?>)"><?= icon($b['status'] === 'open' ? 'batch' : 'check', 20) ?></span>
        <div style="min-width:180px"><b class="mono"><?= e($b['code']) ?></b><div class="muted" style="font-size:12.5px"><?= e($b['user_name'] ?: '—') ?> · <?= e(dt($b['created_at'])) ?></div></div>
        <div class="progress"><i style="width:<?= $pct ?>%"></i></div>
        <span class="num" style="min-width:70px;text-align:right"><b><?= (int) $b['n_done'] ?></b><span class="muted">/<?= (int) $b['n_total'] ?></span></span>
        <span class="badge <?= $b['status'] === 'open' ? 'brand' : 'ok' ?>"><?= $b['status'] === 'open' ? 'Σε εξέλιξη' : 'Ολοκληρώθηκε' ?></span>
        <span class="row-go"><?= icon('arrow-r', 16) ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</div>
