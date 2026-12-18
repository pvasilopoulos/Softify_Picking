<?php
$st = ['open' => ['', 'Εκκρεμεί'], 'batched' => !empty($o['packed_at']) ? ['info', 'Συσκευάστηκε · αναμένει SoftOne'] : ['brand', 'Σε picking'], 'executed' => ['ok', 'Εκτελέστηκε'], 'closed' => ['', 'Έκλεισε στο SoftOne']][$o['status']] ?? ['', $o['status']];
$total = array_sum(array_map(static fn($l) => (float) $l['lineval'], $lines));
?>
<div class="card-h"><?= order_ids($o, true) ?><span class="badge <?= $st[0] ?>"><?= e($st[1]) ?></span><div class="grow"></div><button type="button" class="icon-btn" data-drawer-close aria-label="Κλείσιμο"><?= icon('x', 18) ?></button></div>
<?php $opt = (array) (json_decode((string) ($o['carrier_opts'] ?? ''), true) ?: []); $pcs = array_sum(array_map(static fn($l) => (float) $l['qty_open'], $lines)); ?>
<div class="dw-sum">
  <div><small>Αξία</small><b class="num"><?= money($total) ?></b></div>
  <div><small>Τεμάχια</small><b class="num"><?= qty($pcs) ?></b></div>
  <div><small>Αντικαταβολή</small><b class="num"><?= (float) $o['cod_amount'] > 0 ? money($o['cod_amount']) : '—' ?></b></div>
  <div><small>Ημερομηνία</small><b class="num"><?= e(dt($o['trndate'], 'd/m H:i')) ?></b></div>
</div>
<div class="dw-cust">
  <span class="cav lg" style="--h:<?= crc32((string) $o['customer_name']) % 360 ?>"><?= e(mb_strtoupper(mb_substr(trim((string) $o['customer_name']), 0, 1)) ?: '?') ?></span>
  <div class="h-t"><b<?= cp_attr($o['customer_name'], 'Πελάτης') ?>><?= e($o['customer_name']) ?></b><small><?php if ($o['customer_code']): ?><span<?= cp_attr($o['customer_code'], 'Κωδικός πελάτη') ?>>κωδ. <?= e($o['customer_code']) ?></span><?php endif; ?><?php if ($o['customer_code'] && $o['phone']): ?> · <?php endif; ?><?php if ($o['phone']): ?><span<?= cp_attr($o['phone'], 'Τηλέφωνο') ?>><?= e($o['phone']) ?></span><?php endif; ?><?php if (!empty($o['email'])): ?> · <span<?= cp_attr($o['email'], 'Email') ?>><?= e($o['email']) ?></span><?php endif; ?></small></div>
  <div class="dw-act">
    <?php if ($o['phone']): ?><a class="icon-btn" href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string) $o['phone'])) ?>" title="Κλήση"><svg class="ic" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg></a><?php endif; ?>
    <?php if (!empty($o['email'])): ?><a class="icon-btn" href="mailto:<?= e((string) $o['email']) ?>" title="<?= e((string) $o['email']) ?>"><svg class="ic" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg></a><?php endif; ?>
  </div>
</div>
<div class="dw-sec"><?= icon('truck', 14) ?> Αποστολή</div>
<dl class="kv">
  <?php if ($o['ship_address'] || $o['ship_city']): ?><dt>Διεύθυνση</dt><dd<?= cp_attr(trim($o['ship_address'] . ', ' . trim($o['ship_zip'] . ' ' . $o['ship_city']), ', '), 'Διεύθυνση') ?>><?= e((string) $o['ship_address']) ?><br><?= e(trim($o['ship_zip'] . ' ' . $o['ship_city'])) ?></dd><?php endif; ?>
  <dt>Μεταφορέας</dt><dd><?= carrier_tag($o) ?></dd>
  <?php if ($o['locker_id']): ?><dt>Locker</dt><dd class="num"><span<?= cp_attr($o['locker_id'], 'Locker') ?>><?= e((string) $o['locker_id']) ?></span><?= !empty($opt['boxnow_size']) ? ' · θυρίδα ' . (int) $opt['boxnow_size'] : '' ?></dd><?php endif; ?>
  <dt>Αντικαταβολή</dt><dd><?= (float) $o['cod_amount'] > 0 ? '<b class="num">' . money($o['cod_amount']) . '</b>' . (isset($opt['acs_cod_way']) && (int) $opt['acs_cod_way'] > 0 ? ' · επιταγή' : '') : '<span class="muted">Όχι (προπληρωμένη)</span>' ?></dd>
  <?php if (!empty($opt['acs_services'])): ?><dt>Υπηρεσίες ACS</dt><dd class="mono"><?= e((string) $opt['acs_services']) ?></dd><?php endif; ?>
</dl>
<div class="dw-sec"><?= icon('database', 14) ?> Πληρωμή & SoftOne</div>
<dl class="kv">
  <dt>Πληρωμή</dt><dd><?= e($o['payment_name'] ?: '—') ?></dd>
  <?php if (!empty($o['series'])): ?><dt>Σειρά</dt><dd class="num"><?= (int) $o['series'] ?></dd><?php endif; ?>
  <dt>Ημερομηνία</dt><dd><?= e(dt($o['trndate'], 'd/m/Y H:i')) ?></dd>
  <?php if ($o['batch_code']): ?><dt>Batch</dt><dd><a href="/execute/batch/<?= (int) $o['batch_id'] ?>"><?= e($o['batch_code']) ?> · τελάρο T<?= (int) $o['tote'] ?></a></dd><?php endif; ?>
  <?php if ($o['erp_doc']): ?><dt>Παραστατικό</dt><dd><b<?= cp_attr($o['erp_doc'], 'Παραστατικό') ?>><?= e($o['erp_doc']) ?></b> · <?= e(dt($o['executed_at'])) ?></dd><?php endif; ?>
  <?php if ($o['comments']): ?><dt>Σχόλια</dt><dd><?= e($o['comments']) ?></dd><?php endif; ?>
</dl>
<?php $LC = \App\Controllers\OrdersController::LINE_COLUMNS; $lc = \App\Controllers\OrdersController::visibleColumns('lines'); ?>
<div class="lines-h"><b>Είδη</b><span class="muted num"><?= count($lines) ?> γραμμές · <?= qty(array_sum(array_map(static fn($l) => (float) $l['qty_open'], $lines))) ?> τεμ.</span><div class="grow"></div><?= column_picker('lines', $LC, $lc, ['Περιγραφή', 'Ποσότητα']) ?></div>
<div class="lines <?= hidden_col_classes($LC, $lc) ?>" data-cols-table="lines">
<?php foreach ($lines as $l): $short = (float) $l['qty_alloc'] < (float) $l['qty_open']; ?>
  <div class="line">
    <span class="thumb c-image"><?php if ($l['image_url']): ?><img src="<?= e($l['image_url']) ?>" alt=""><?php else: ?><?= icon('box', 18) ?><?php endif; ?></span>
    <div class="line-main">
      <b<?= cp_attr($l['item_name'], 'Περιγραφή') ?>><?= e($l['item_name']) ?></b>
      <span class="line-meta">
        <?php if ($l['color']): ?><span class="c-color"><?= e($l['color']) ?></span><?php endif; ?>
        <?php if ($l['size']): ?><span class="c-size chip-s"><?= e($l['size']) ?></span><?php endif; ?>
        <span class="c-sku mono"<?= cp_attr($l['item_code'], 'SKU') ?>><?= e($l['item_code']) ?></span>
        <?php if ($l['barcode']): ?><span class="c-barcode mono"<?= cp_attr($l['barcode'], 'Barcode') ?>>▥ <?= e($l['barcode']) ?></span><?php endif; ?>
        <?php if ($l['model_code'] && $l['model_code'] !== $l['item_code']): ?><span class="c-model mono"<?= cp_attr($l['model_code'], 'Κωδικός μοντέλου') ?>>μοντ. <?= e($l['model_code']) ?></span><?php endif; ?>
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
