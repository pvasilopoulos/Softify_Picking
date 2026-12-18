<?php
$q = static fn(array $over = []) => '/orders?' . http_build_query(array_filter($over + ['tab' => $tab] + $f, static fn($v) => $v !== '' && $v !== null));
$avMeta = ['full' => ['ok', 'Πλήρως', 'check'], 'partial' => ['warn', 'Μερικώς', 'alert'], 'none' => ['bad', 'Χωρίς απόθεμα', 'x']];
$canBatch = can('batches.create') && $tab === 'open';
$nFilters = \App\Controllers\OrdersController::activeFilters($f);
// Κεφαλίδα με ταξινόμηση: 1ο κλικ αύξουσα (φθίνουσα για ποσά/ημερομηνίες), 2ο αντίστροφα, 3ο επιστροφή στην προεπιλογή
$th = static function (string $key, string $label, string $cls = '') use ($q, $f): string {
    $on = $f['sort'] === $key;
    $first = in_array($key, ['date', 'cod', 'pieces', 'value'], true) ? 'desc' : 'asc';
    $next = !$on ? ['sort' => $key, 'dir' => $first] : ($f['dir'] === $first ? ['sort' => $key, 'dir' => $first === 'asc' ? 'desc' : 'asc'] : ['sort' => null, 'dir' => null]);
    $arrow = $on ? ($f['dir'] === 'desc' ? '↓' : '↑') : '↕';
    return '<th class="' . e(trim($cls . ' sortable' . ($on ? ' sorted' : ''))) . '"' . ($on ? ' aria-sort="' . ($f['dir'] === 'desc' ? 'descending' : 'ascending') . '"' : '') . '><a href="' . e($q($next)) . '" title="Ταξινόμηση κατά «' . e($label) . '»">' . e($label) . '<span class="sort-ar">' . $arrow . '</span></a></th>';
};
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
    <form method="post" action="/batches/next" data-next-form class="hide-m" style="display:flex;gap:6px" title="Οι επόμενες κατά τον κανόνα διαθεσιμότητας, με τα φίλτρα της λίστας">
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
      <a class="card stat <?= $f['av'] === $k && $tab === 'open' ? 'on' : '' ?>" style="--tone:var(--<?= $tone ?>)" href="<?= e($q(['tab' => 'open', 'av' => $f['av'] === $k ? null : $k])) ?>">
        <span class="stat-ic" style="background:var(--<?= $tone ?>-soft);color:var(--<?= $tone ?>)"><?= icon($ic, 20) ?></span>
        <span><b class="num"><?= (int) ($av[$k] ?? 0) ?></b><small><?= $k === 'none' ? 'Δεν εξυπηρετούνται' : 'Εξυπηρετούνται ' . mb_strtolower($label) ?></small></span>
      </a>
    <?php endforeach; ?>
    <a class="card stat <?= $tab === 'batched' ? 'on' : '' ?>" style="--tone:var(--brand)" href="/orders?tab=batched">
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
        <?php if ($f['sort'] !== ''): ?><input type="hidden" name="sort" value="<?= e($f['sort']) ?>"><input type="hidden" name="dir" value="<?= e($f['dir']) ?>"><?php endif; ?>
        <label class="search"><?= icon('search', 16) ?><input class="input" name="q" value="<?= e($f['q']) ?>" placeholder="Αναζήτηση: αριθμός, πελάτης, τηλέφωνο, κωδικός, περιγραφή ή barcode είδους" data-autofocus-key="/"><button type="button" class="search-x" data-search-clear title="Καθαρισμός αναζήτησης" aria-label="Καθαρισμός αναζήτησης" <?= $f['q'] === '' ? 'hidden' : '' ?>>×</button><kbd class="kbd">/</kbd></label>
        <div class="filters">
          <label class="fsel <?= $f['from'] !== '' ? 'on' : '' ?>" title="Από ημερομηνία"><span>Από</span><input type="date" name="from" value="<?= e($f['from']) ?>" data-autosubmit></label>
          <label class="fsel <?= $f['to'] !== '' ? 'on' : '' ?>" title="Έως ημερομηνία"><span>Έως</span><input type="date" name="to" value="<?= e($f['to']) ?>" data-autosubmit></label>
          <label class="fsel <?= $f['pay'] !== '' ? 'on' : '' ?>"><span>Πληρωμή</span><select name="pay" data-autosubmit><option value="">Όλες</option><?php foreach ($payments as $pm): ?><option <?= $f['pay'] === $pm ? 'selected' : '' ?>><?= e($pm) ?></option><?php endforeach; ?></select></label>
          <label class="fsel <?= $f['pcs'] !== '' ? 'on' : '' ?>"><span>Τεμάχια</span><select name="pcs" data-autosubmit><?php foreach (['' => 'Όλα', '1' => 'Μονοτεμάχιες', '2' => '2 τεμάχια', '3+' => '3 και πάνω'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['pcs'] === (string) $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
          <label class="fsel <?= $f['cat'] !== '' ? 'on' : '' ?>"><span>Κατηγορία</span><select name="cat" data-autosubmit><option value="">Όλες</option><?php foreach ($categories as $ct): ?><option <?= $f['cat'] === $ct ? 'selected' : '' ?>><?= e($ct) ?></option><?php endforeach; ?></select></label>
          <?php if ($tab === 'open'): ?><label class="fsel <?= $f['av'] !== '' ? 'on' : '' ?>"><span>Διαθεσιμότητα</span><select name="av" data-autosubmit><?php foreach (['' => 'Όλες', 'full' => 'Πλήρως', 'partial' => 'Μερικώς', 'none' => 'Χωρίς απόθεμα'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['av'] === (string) $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label><?php endif; ?>
          <label class="fsel <?= $f['cod'] !== '' ? 'on' : '' ?>"><span>Αντικαταβολή</span><select name="cod" data-autosubmit><?php foreach (['' => 'Όλες', 'yes' => 'Με αντικαταβολή', 'no' => 'Χωρίς'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['cod'] === (string) $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
          <label class="fsel <?= $f['city'] !== '' ? 'on' : '' ?>"><span>Πόλη / Τ.Κ.</span><input name="city" value="<?= e($f['city']) ?>" placeholder="π.χ. Αθήνα ή 151" size="12" data-autosubmit></label>
          <label class="fsel check <?= $f['prio'] !== '' ? 'on' : '' ?>"><input type="checkbox" name="prio" value="1" <?= $f['prio'] !== '' ? 'checked' : '' ?> data-autosubmit><span>Μόνο επείγουσες</span></label>
          <label class="fsel <?= $f['sort'] !== '' ? 'on' : '' ?>"><span>Ταξινόμηση</span><select data-sort-select><option value="">Προεπιλογή (<?= $tab === 'open' ? 'FIFO' : 'νεότερες' ?>)</option><?php foreach (\App\Controllers\OrdersController::SORTS as $k => [$l]): foreach (['asc' => '↑', 'desc' => '↓'] as $d => $ar): ?><option value="<?= e($q(['sort' => $k, 'dir' => $d])) ?>" <?= $f['sort'] === $k && $f['dir'] === $d ? 'selected' : '' ?>><?= e($l) ?> <?= $ar ?></option><?php endforeach; endforeach; ?></select></label>
          <span class="clear-wrap" data-clear-filters><a class="btn sm clear-f <?= $nFilters || $f['sort'] !== '' ? 'on' : '' ?>" href="/orders?tab=<?= e($tab) ?>" title="Καθαρισμός όλων των φίλτρων, της αναζήτησης και της ταξινόμησης" <?= $nFilters || $f['sort'] !== '' ? '' : 'aria-disabled="true"' ?>><?= icon('x', 14) ?> Καθαρισμός φίλτρων<?= $nFilters ? ' <span class="cnt num">' . $nFilters . '</span>' : '' ?></a></span>
          <?= column_picker('orders', \App\Controllers\OrdersController::COLUMNS, $cols, ['Παραγγελία']) ?>
        </div>
        <div class="chips carriers">
          <a class="chip <?= $f['courier'] === '' ? 'on' : '' ?>" href="<?= e($q(['courier' => null])) ?>">Όλοι οι μεταφορείς</a>
          <?php foreach ($couriers as $c): ?>
            <a class="chip <?= $f['courier'] === (string) $c['code'] ? 'on' : '' ?>" href="<?= e($q(['courier' => $c['code']])) ?>"><?= carrier_tag(['courier_code' => $c['code'], 'courier_name' => $c['name'], 'shipment_id' => $c['shipment_id'], 'carrier' => $c['carrier']]) ?> <span class="n num"><?= (int) $c['n'] ?></span></a>
          <?php endforeach; ?>
        </div>
      </form>
      <div class="tbl-wrap">
        <?php $C = \App\Controllers\OrdersController::COLUMNS; ?>
        <table class="tbl <?= hidden_col_classes($C, $cols) ?>" id="ordersTable" data-cols-table="orders">
          <thead><tr>
            <?php if ($canBatch): ?><th class="cb"><input type="checkbox" data-check-all aria-label="Επιλογή όλων"></th><?php endif; ?>
            <th class="sortable<?= in_array($f['sort'], ['order', 'date', 'fifo'], true) ? ' sorted' : '' ?>"><span class="th-multi"><?= str_replace(['<th class="sortable', '</th>'], ['<span class="', '</span>'], $th('order', 'Παραγγελία') . $th('date', 'Ημ/νία') . $th('fifo', 'FIFO')) ?></span></th>
            <?= $th('customer', 'Πελάτης', 'c-customer') ?>
            <th class="c-phone">Τηλέφωνο</th>
            <th class="c-email">Email</th>
            <th class="c-address">Διεύθυνση</th>
            <?= $th('city', 'Πόλη', 'c-city') ?>
            <?= $th('zip', 'Τ.Κ.', 'c-zip') ?>
            <?= $th('payment', 'Πληρωμή', 'c-payment') ?>
            <?= $th('carrier', 'Μεταφορέας', 'c-carrier hide-m') ?>
            <th class="c-locker">Locker</th>
            <?= $th('cod', 'Αντικαταβολή', 'c-cod r') ?>
            <?= $th('series', 'Σειρά', 'c-series r') ?>
            <?= $th('pieces', 'Τεμ.', 'c-pieces r hide-m') ?>
            <?= $th('value', 'Αξία', 'c-value r hide-m') ?>
            <?= $th('status', 'Κατάσταση', 'c-status') ?>
          </tr></thead>
          <tbody>
          <?php foreach ($orders as $o): [$tone, $label] = $avMeta[$o['availability'] ?? 'none'] ?? ['', '—']; ?>
            <tr data-findoc="<?= (int) $o['findoc'] ?>">
              <?php if ($canBatch): ?><td onclick="event.stopPropagation()"><input type="checkbox" name="ids[]" value="<?= (int) $o['findoc'] ?>" form="batchForm" aria-label="Επιλογή <?= e($o['fincode']) ?>"></td><?php endif; ?>
              <?php $hasNo = (string) $o['fincode'] !== '' && (string) $o['fincode'] !== (string) $o['findoc']; ?>
              <td class="ord"><div class="ord-top"><b class="ord-no num"<?= cp_attr($hasNo ? $o['fincode'] : (string) $o['findoc'], 'Αριθμός παραγγελίας') ?>><?= $hasNo ? e($o['fincode']) : (int) $o['findoc'] ?></b><?php if ($hasNo): ?><span class="fid-chip num" title="FINDOC SoftOne">FINDOC <?= (int) $o['findoc'] ?></span><?php endif; ?><?= $o['priority'] ? '<span class="prio">● Επείγον</span>' : '' ?></div>
                <div class="ord-meta"><span title="<?= e(dt($o['trndate'], 'd/m/Y H:i')) ?>"><?= e(dt($o['trndate'])) ?> · <?= e(ago($o['trndate'])) ?></span><?= $o['fifo_rank'] ? '<span class="fifo" title="Σειρά κατανομής αποθέματος">FIFO ' . (int) $o['fifo_rank'] . '</span>' : '' ?></div></td>
              <td class="c-customer"><div class="cust-cell"><span class="cav" style="--h:<?= crc32((string) $o['customer_name']) % 360 ?>"><?= e(mb_strtoupper(mb_substr(trim((string) $o['customer_name']), 0, 1)) ?: '?') ?></span><div class="cust"><b<?= cp_attr($o['customer_name'], 'Πελάτης') ?>><?= e($o['customer_name']) ?></b><small><?= e(implode(' · ', array_filter([in_array('city', $cols, true) ? null : $o['ship_city'], in_array('payment', $cols, true) ? null : $o['payment_name']]))) ?></small></div></div></td>
              <td class="c-phone num nowrap"><span<?= cp_attr($o['phone'], 'Τηλέφωνο') ?>><?= e((string) $o['phone']) ?></span></td>
              <td class="c-email muted"><span<?= cp_attr($o['email'], 'Email') ?>><?= e((string) $o['email']) ?></span></td>
              <td class="c-address"><?= e((string) $o['ship_address']) ?></td>
              <td class="c-city"><?= e((string) $o['ship_city']) ?></td>
              <td class="c-zip num"><?= e((string) $o['ship_zip']) ?></td>
              <td class="c-payment"><?= e((string) $o['payment_name']) ?></td>
              <td class="c-carrier hide-m"><?= carrier_tag($o) ?></td>
              <td class="c-locker num"><?= e((string) $o['locker_id']) ?></td>
              <td class="c-cod r num"><?= (float) $o['cod_amount'] > 0 ? money($o['cod_amount']) : '' ?></td>
              <td class="c-series r num"><?= $o['series'] ? (int) $o['series'] : '' ?></td>
              <td class="c-pieces r num hide-m"><?= qty($o['pieces']) ?></td>
              <td class="c-value r num hide-m"><?= money($o['total']) ?></td>
              <td class="c-status">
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
