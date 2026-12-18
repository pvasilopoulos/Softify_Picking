<div class="topbar"><div><h1>Picking</h1><div class="sub">Batches προς συλλογή με scanner</div></div></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="card">
    <?php if (!$batches): ?><div class="empty"><?= icon('scan', 34) ?><div>Δεν υπάρχουν batches για picking.</div><?php if (can('batches.create')): ?><a class="btn primary" style="margin-top:12px" href="/orders">Νέο batch από τις Παραγγελίες</a><?php endif; ?></div><?php endif; ?>
    <?php foreach ($batches as $b): $pct = $b['qty'] > 0 ? round(100 * $b['done'] / $b['qty']) : 0; ?>
      <a class="batch-head" href="/pick/<?= (int) $b['id'] ?>" style="color:inherit;border-bottom:1px solid var(--line-2)">
        <span class="stat-ic" style="background:var(--brand-soft);color:var(--brand)"><?= icon('scan', 20) ?></span>
        <div style="min-width:170px"><b class="mono"><?= e($b['code']) ?></b><div class="muted" style="font-size:12.5px"><?= e($b['user_name'] ?: '—') ?> · <?= (int) $b['n_orders'] ?> παραγγελίες · <?= qty($b['qty']) ?> τεμ.</div></div>
        <div class="progress"><i style="width:<?= $pct ?>%"></i></div>
        <span class="num" style="min-width:48px;text-align:right"><b><?= $pct ?>%</b></span>
        <span class="btn primary sm"><?= $b['done'] > 0 ? 'Συνέχεια' : 'Έναρξη' ?> →</span>
      </a>
    <?php endforeach; ?>
  </div>
</div>
