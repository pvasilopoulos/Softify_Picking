<div class="topbar"><div><h1>Εκτέλεση</h1><div class="sub">Batches σε εξέλιξη και σημερινά</div></div><div class="grow"></div><?php if ($acsLive ?? false): ?><?php foreach ($pickupLists as $pl): ?><a class="btn" target="_blank" href="/carriers/acs/pickup-list/<?= e($pl) ?>"><?= icon('printer', 16) ?> Λίστα ACS <?= e($pl) ?></a><?php endforeach; ?><form method="post" action="/carriers/acs/pickup-list" target="_blank" onsubmit="return confirm('Έκδοση λίστας παραλαβής ACS για σήμερα; Μετά από αυτό τα voucher της ημέρας δεν διαγράφονται.')"><?= csrf_field() ?><button class="btn"><?= icon('truck', 16) ?> Λίστα παραλαβής ACS</button></form><?php endif; ?><?php if ($genikiLive ?? false): ?><form method="post" action="/carriers/geniki/close" onsubmit="return confirm('Κλείσιμο των σημερινών αποστολών στη Γενική Ταχυδρομική; Μετά δεν ακυρώνονται.')"><?= csrf_field() ?><button class="btn"><?= icon('truck', 16) ?> Κλείσιμο ημέρας Γενικής</button></form><?php endif; ?><a class="btn primary" href="/orders"><?= icon('batch', 16) ?> Νέο batch</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="card">
    <?php if (!$batches): ?><div class="empty"><?= icon('batch', 34) ?><div>Δεν υπάρχουν batches. Δημιουργήστε ένα από τις Παραγγελίες.</div></div><?php endif; ?>
    <?php foreach ($batches as $b): $pct = $b['n_total'] ? round(100 * $b['n_done'] / $b['n_total']) : 0; ?>
      <a class="batch-head" href="/execute/batch/<?= (int) $b['id'] ?>" style="color:inherit;border-bottom:1px solid var(--line-2)">
        <span class="stat-ic" style="background:var(--<?= $b['status'] === 'open' ? 'brand' : 'ok' ?>-soft);color:var(--<?= $b['status'] === 'open' ? 'brand' : 'ok' ?>)"><?= icon($b['status'] === 'open' ? 'batch' : 'check', 20) ?></span>
        <div style="min-width:180px"><b class="mono"><?= e($b['code']) ?></b><div class="muted" style="font-size:12.5px"><?= e($b['user_name'] ?: '—') ?> · <?= e(dt($b['created_at'])) ?></div></div>
        <div class="progress"><i style="width:<?= $pct ?>%"></i></div>
        <span class="num" style="min-width:70px;text-align:right"><b><?= (int) $b['n_done'] ?></b><span class="muted">/<?= (int) $b['n_total'] ?></span></span>
        <span class="badge <?= $b['status'] === 'open' ? 'brand' : 'ok' ?>"><?= $b['status'] === 'open' ? 'Σε εξέλιξη' : 'Ολοκληρώθηκε' ?></span>
      </a>
    <?php endforeach; ?>
  </div>
</div>
