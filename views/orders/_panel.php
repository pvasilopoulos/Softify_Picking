<?php
$st = ['open' => ['', 'Εκκρεμεί'], 'batched' => !empty($o['packed_at']) ? ['info', 'Συσκευάστηκε · αναμένει SoftOne'] : ['brand', 'Σε picking'], 'executed' => ['ok', 'Εκτελέστηκε'], 'closed' => ['', 'Έκλεισε στο SoftOne']][$o['status']] ?? ['', $o['status']];
$total = array_sum(array_map(static fn($l) => (float) $l['lineval'], $lines));
?>
<div class="card-h"><?= order_ids($o, true) ?><span class="badge <?= $st[0] ?>"><?= e($st[1]) ?></span><div class="grow"></div><button type="button" class="icon-btn" data-drawer-close aria-label="Κλείσιμο"><?= icon('x', 18) ?></button></div>
<dl class="kv">
  <dt>Πελάτης</dt><dd><b><?= e($o['customer_name']) ?></b><br><span class="muted"><?= e(implode(' · ', array_filter([$o['customer_code'], $o['phone']]))) ?></span></dd>
  <?php if ($o['ship_address'] || $o['ship_city']): ?><dt>Αποστολή</dt><dd><?= e((string) $o['ship_address']) ?><br><?= e(trim($o['ship_zip'] . ' ' . $o['ship_city'])) ?></dd><?php endif; ?>
  <dt>Μεταφορέας</dt><dd><?= carrier_tag($o) ?></dd>
  <?php $opt = (array) (json_decode((string) ($o['carrier_opts'] ?? ''), true) ?: []); ?>
  <?php if ($o['locker_id']): ?><dt>Locker</dt><dd class="num"><?= e((string) $o['locker_id']) ?><?= !empty($opt['boxnow_size']) ? ' · θυρίδα ' . (int) $opt['boxnow_size'] : '' ?></dd><?php endif; ?>
  <dt>Αντικαταβολή</dt><dd><?= (float) $o['cod_amount'] > 0 ? '<b class="num">' . money($o['cod_amount']) . '</b>' . (isset($opt['acs_cod_way']) && (int) $opt['acs_cod_way'] > 0 ? ' · επιταγή' : '') : '<span class="muted">Όχι (προπληρωμένη)</span>' ?></dd>
  <?php if (!empty($opt['acs_services'])): ?><dt>Υπηρεσίες ACS</dt><dd class="mono"><?= e((string) $opt['acs_services']) ?></dd><?php endif; ?>
  <?php if (!empty($o['series'])): ?><dt>Σειρά</dt><dd class="num"><?= (int) $o['series'] ?></dd><?php endif; ?>
  <dt>Πληρωμή</dt><dd><?= e($o['payment_name'] ?: '—') ?></dd>
  <dt>Ημερομηνία</dt><dd><?= e(dt($o['trndate'], 'd/m/Y H:i')) ?></dd>
  <?php if ($o['batch_code']): ?><dt>Batch</dt><dd><a href="/execute/batch/<?= (int) $o['batch_id'] ?>"><?= e($o['batch_code']) ?> · τελάρο T<?= (int) $o['tote'] ?></a></dd><?php endif; ?>
  <?php if ($o['erp_doc']): ?><dt>Παραστατικό</dt><dd><b><?= e($o['erp_doc']) ?></b> · <?= e(dt($o['executed_at'])) ?></dd><?php endif; ?>
  <?php if ($o['comments']): ?><dt>Σχόλια</dt><dd><?= e($o['comments']) ?></dd><?php endif; ?>
</dl>
<?php $LC = \App\Controllers\OrdersController::LINE_COLUMNS; $lc = \App\Controllers\OrdersController::visibleColumns('lines'); ?>
<div class="lines-h"><b>Είδη</b><span class="muted num"><?= count($lines) ?> γραμμές · <?= qty(array_sum(array_map(static fn($l) => (float) $l['qty_open'], $lines))) ?> τεμ.</span><div class="grow"></div><?= column_picker('lines', $LC, $lc, ['Περιγραφή', 'Ποσότητα']) ?></div>
<div class="lines <?= hidden_col_classes($LC, $lc) ?>" data-cols-table="lines">
<?php foreach ($lines as $l): $short = (float) $l['qty_alloc'] < (float) $l['qty_open']; ?>
  <div class="line">
    <span class="thumb c-image"><?php if ($l['image_url']): ?><img src="<?= e($l['image_url']) ?>" alt=""><?php else: ?><?= icon('box', 18) ?><?php endif; ?></span>
    <div class="line-main">
      <b><?= e($l['item_name']) ?></b>
      <span class="line-meta">
        <?php if ($l['color']): ?><span class="c-color"><?= e($l['color']) ?></span><?php endif; ?>
        <?php if ($l['size']): ?><span class="c-size chip-s"><?= e($l['size']) ?></span><?php endif; ?>
        <span class="c-sku mono"><?= e($l['item_code']) ?></span>
        <?php if ($l['model_code'] && $l['model_code'] !== $l['item_code']): ?><span class="c-model mono">μοντ. <?= e($l['model_code']) ?></span><?php endif; ?>
        <?php if ($l['category']): ?><span class="c-category"><?= e($l['category']) ?></span><?php endif; ?>
        <?php if ($l['bin']): ?><span class="c-bin"><?= icon('pin', 12) ?><?= e($l['bin']) ?></span><?php endif; ?>
      </span>
    </div>
    <div class="line-qty">
      <b class="num">×<?= qty($l['qty_open']) ?></b>
      <small class="c-price num">τιμή <?= money($l['price']) ?></small>
      <small class="c-value num">αξία <?= money($l['lineval']) ?></small>
      <small class="c-stock num <?= $short && $o['status'] === 'open' ? 'bad' : '' ?>">απόθ. <?= qty($l['stock'] ?? 0) ?></small>
    </div>
  </div>
<?php endforeach; ?>
</div>
<div class="line" style="grid-template-columns:1fr auto"><span class="muted">Σύνολο</span><b class="num"><?= money($total) ?></b></div>
