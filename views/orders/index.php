<?php
$q = static fn(array $over = []) => '/orders?' . http_build_query(array_filter($over + ['tab' => $tab] + $f, static fn($v) => $v !== '' && $v !== null));
$avMeta = ['full' => ['ok', 'Πλήρως', 'check'], 'partial' => ['warn', 'Μερικώς', 'alert'], 'none' => ['bad', 'Χωρίς απόθεμα', 'x']];
$canBatch = can('batches.create') && $tab === 'open';
$nFilters = count(array_filter($f, static fn($v) => $v !== ''));
?>
<div class="topbar">
  <div>
    <h1>Παραγγελίες</h1>
    <div class="sub">
      <?= $mode === 'live' ? 'SoftOne' : 'Δοκιμαστικά δεδομένα' ?> · <span data-sync-label data-last="<?= e((string) $lastSync) ?>"><?= in_array($sync['state'], ['running', 'queued'], true) ? '<span class="spin"></span> συγχρονισμός…' : 'ενημέρωση ' . e(ago($lastSync)) ?></span>
    </div>
  </div>
  <div class="grow"></div>
  <?php if (can('orders.sync')): ?><form method="post" action="/orders/sync" data-sync-form><?= csrf_field() ?><button class="btn" data-sync-btn <?= in_array($sync['state'], ['running', 'queued'], true) ? 'disabled' : '' ?>><?= icon('sync', 16) ?><span class="hide-m">Συγχρονισμός</span></button></form><?php endif; ?>
  <?php if (can('batches.create')): ?>
    <form method="post" action="/batches/next" class="hide-m" style="display:flex;gap:6px" title="Οι επόμενες κατά τον κανόνα διαθεσιμότητας, με τα φίλτρα της λίστας">
      <?= csrf_field() ?>
      <?php foreach ($f as $k => $v): if ($v !== ''): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endif; endforeach; ?>
      <select class="select" name="n" aria-label="Πλήθος"><?php foreach ([5, 10, 15, 20, 30] as $n): ?><option <?= $n === 10 ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select>
      <button class="btn primary"><?= icon('zap', 16) ?> Φέρε μου τις επόμενες<?= $nFilters ? ' (' . $nFilters . ' φίλτρα)' : '' ?></button>
    </form>
  <?php endif; ?>
</div>

<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="flash error" data-sync-error <?= $syncError ? '' : 'hidden' ?>><?= icon('alert', 17) ?><span>Αποτυχία συγχρονισμού με το SoftOne: <span data-sync-msg><?= e((string) $syncError) ?></span></span></div>
  <div class="flash info" data-sync-fresh hidden><?= icon('sync', 17) ?><span data-sync-fresh-msg></span> <a href="" class="btn sm" data-sync-reload>Ανανέωση λίστας</a></div>

  <div class="stats">
    <?php foreach (['full', 'partial', 'none'] as $k): [$tone, $label, $ic] = $avMeta[$k]; ?>
      <a class="card stat <?= $f['av'] === $k && $tab === 'open' ? 'on' : '' ?>" href="<?= e($q(['tab' => 'open', 'av' => $f['av'] === $k ? null : $k])) ?>">
        <span class="stat-ic" style="background:var(--<?= $tone ?>-soft);color:var(--<?= $tone ?>)"><?= icon($ic, 20) ?></span>
        <span><b class="num"><?= (int) ($av[$k] ?? 0) ?></b><small><?= $k === 'none' ? 'Δεν εξυπηρετούνται' : 'Εξυπηρετούνται ' . mb_strtolower($label) ?></small></span>
      </a>
    <?php endforeach; ?>
    <a class="card stat <?= $tab === 'batched' ? 'on' : '' ?>" href="/orders?tab=batched">
      <span class="stat-ic" style="background:var(--brand-soft);color:var(--brand)"><?= icon('batch', 20) ?></span>
      <span><b class="num"><?= $counts['batched'] ?></b><small>Σε picking · <?= count($myBatches) ?> batches</small></span>
    </a>
  </div>

  <div class="orders-wrap">
    <div class="card">
      <div class="tabs in-card">
        <?php foreach (\App\Controllers\OrdersController::TABS as $k => $l): ?>
          <a href="<?= e($q(['tab' => $k])) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= e($l) ?> <span class="cnt num"><?= $counts[$k] ?></span></a>
        <?php endforeach; ?>
      </div>
      <form class="toolbar" method="get" action="/orders">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <?php if ($f['av']): ?><input type="hidden" name="av" value="<?= e($f['av']) ?>"><?php endif; ?>
        <?php if ($f['courier'] !== ''): ?><input type="hidden" name="courier" value="<?= e($f['courier']) ?>"><?php endif; ?>
        <label class="search"><?= icon('search', 16) ?><input class="input" name="q" value="<?= e($f['q']) ?>" placeholder="Αριθμός, πελάτης, τηλέφωνο, κωδικός, περιγραφή ή barcode είδους" data-autofocus-key="/"></label>
        <div class="filters">
          <label class="fsel" title="Από ημερομηνία"><span>Από</span><input type="date" name="from" value="<?= e($f['from']) ?>" data-autosubmit></label>
          <label class="fsel" title="Έως ημερομηνία"><span>Έως</span><input type="date" name="to" value="<?= e($f['to']) ?>" data-autosubmit></label>
          <label class="fsel <?= $f['pay'] !== '' ? 'on' : '' ?>"><span>Πληρωμή</span><select name="pay" data-autosubmit><option value="">Όλες</option><?php foreach ($payments as $pm): ?><option <?= $f['pay'] === $pm ? 'selected' : '' ?>><?= e($pm) ?></option><?php endforeach; ?></select></label>
          <label class="fsel <?= $f['pcs'] !== '' ? 'on' : '' ?>"><span>Τεμάχια</span><select name="pcs" data-autosubmit><?php foreach (['' => 'Όλα', '1' => 'Μονοτεμάχιες', '2' => '2 τεμάχια', '3+' => '3 και πάνω'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['pcs'] === (string) $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
          <label class="fsel <?= $f['cat'] !== '' ? 'on' : '' ?>"><span>Κατηγορία</span><select name="cat" data-autosubmit><option value="">Όλες</option><?php foreach ($categories as $ct): ?><option <?= $f['cat'] === $ct ? 'selected' : '' ?>><?= e($ct) ?></option><?php endforeach; ?></select></label>
          <?php if ($nFilters): ?><a class="btn ghost sm" href="/orders?tab=<?= e($tab) ?>"><?= icon('x', 14) ?> Καθαρισμός</a><?php endif; ?>
        </div>
        <div class="chips carriers">
          <a class="chip <?= $f['courier'] === '' ? 'on' : '' ?>" href="<?= e($q(['courier' => null])) ?>">Όλοι οι μεταφορείς</a>
          <?php foreach ($couriers as $c): ?>
            <a class="chip <?= $f['courier'] === (string) $c['code'] ? 'on' : '' ?>" href="<?= e($q(['courier' => $c['code']])) ?>"><?= carrier_tag(['courier_code' => $c['code'], 'courier_name' => $c['name'], 'shipment_id' => $c['shipment_id'], 'carrier' => $c['carrier']]) ?> <span class="n num"><?= (int) $c['n'] ?></span></a>
          <?php endforeach; ?>
        </div>
      </form>
      <div class="tbl-wrap">
        <table class="tbl" id="ordersTable">
          <thead><tr>
            <?php if ($canBatch): ?><th class="cb"><input type="checkbox" data-check-all aria-label="Επιλογή όλων"></th><?php endif; ?>
            <th>Παραγγελία</th><th>Πελάτης</th><th class="hide-m">Μεταφορέας</th><th class="r hide-m">Τεμ.</th><th class="r hide-m">Αξία</th><th>Κατάσταση</th>
          </tr></thead>
          <tbody>
          <?php foreach ($orders as $o): [$tone, $label] = $avMeta[$o['availability'] ?? 'none'] ?? ['', '—']; ?>
            <tr data-findoc="<?= (int) $o['findoc'] ?>">
              <?php if ($canBatch): ?><td onclick="event.stopPropagation()"><input type="checkbox" name="ids[]" value="<?= (int) $o['findoc'] ?>" form="batchForm" aria-label="Επιλογή <?= e($o['fincode']) ?>"></td><?php endif; ?>
              <td class="ord"><b class="num"><?= e($o['fincode']) ?></b><?= $o['priority'] ? ' <span class="prio">● ΕΠΕΙΓΟΝ</span>' : '' ?><?= $o['fincode'] !== (string) $o['findoc'] ? '<small class="findoc">FINDOC ' . (int) $o['findoc'] . '</small>' : '' ?><small><?= e(dt($o['trndate'])) ?> · <?= e(ago($o['trndate'])) ?><?= $o['fifo_rank'] ? ' · FIFO #' . (int) $o['fifo_rank'] : '' ?></small></td>
              <td class="cust"><b><?= e($o['customer_name']) ?></b><small><?= e(implode(' · ', array_filter([$o['ship_city'], $o['payment_name']]))) ?></small></td>
              <td class="hide-m"><?= carrier_tag($o) ?></td>
              <td class="r num hide-m"><?= qty($o['pieces']) ?></td>
              <td class="r num hide-m"><?= money($o['total']) ?></td>
              <td>
                <?php if ($o['status'] === 'open'): ?><span class="badge <?= $tone ?>"><span class="dot"></span><?= e($label) ?></span>
                <?php elseif ($o['status'] === 'batched' && $o['packed_at']): ?><span class="badge info"><?= icon('check', 13) ?>Συσκευάστηκε · <?= e($o['batch_code']) ?></span>
                <?php elseif ($o['status'] === 'batched'): ?><span class="badge brand"><?= icon('batch', 13) ?><?= e($o['batch_code']) ?> · T<?= (int) $o['tote'] ?></span><?php if ($o['picker_name']): ?> <small class="muted"><?= e($o['picker_name']) ?></small><?php endif; ?>
                <?php else: ?><span class="badge ok"><?= icon('check', 13) ?><?= e($o['erp_doc']) ?></span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (!$orders): ?><div class="empty"><?= icon('orders', 34) ?><div>Δεν υπάρχουν παραγγελίες με αυτά τα κριτήρια.</div></div><?php endif; ?>
      </div>
    </div>

    <div class="drawer-bg" data-drawer-close hidden></div>
    <aside class="card panel drawer" id="panel" aria-label="Λεπτομέρειες παραγγελίας"></aside>
  </div>

  <?php if ($canBatch): ?>
    <form id="batchForm" method="post" action="/batches" class="selbar" hidden>
      <?= csrf_field() ?>
      <span><b data-sel-count>0</b> επιλεγμένες</span>
      <div class="grow"></div>
      <button type="button" class="btn sm" data-clear-sel>Καθαρισμός</button>
      <button class="btn primary"><?= icon('batch', 16) ?> Δημιουργία batch</button>
    </form>
  <?php endif; ?>
</div>
