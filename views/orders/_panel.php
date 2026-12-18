<?php
$st = ['open' => ['', 'Εκκρεμεί'], 'batched' => !empty($o['packed_at']) ? ['info', 'Συσκευάστηκε · αναμένει SoftOne'] : ['brand', 'Σε picking'], 'executed' => ['ok', 'Εκτελέστηκε'], 'closed' => ['', 'Έκλεισε στο SoftOne']][$o['status']] ?? ['', $o['status']];
$total = array_sum(array_map(static fn($l) => (float) $l['lineval'], $lines));
?>
<div class="card-h"><?= order_ids($o, true) ?><span class="badge <?= $st[0] ?>"><?= e($st[1]) ?></span><div class="grow"></div><button type="button" class="icon-btn" data-drawer-close aria-label="Κλείσιμο"><?= icon('x', 18) ?></button></div>
<dl class="kv">
  <dt>Πελάτης</dt><dd><b><?= e($o['customer_name']) ?></b><br><span class="muted"><?= e(implode(' · ', array_filter([$o['customer_code'], $o['phone']]))) ?></span></dd>
  <?php if ($o['ship_address'] || $o['ship_city']): ?><dt>Αποστολή</dt><dd><?= e((string) $o['ship_address']) ?><br><?= e(trim($o['ship_zip'] . ' ' . $o['ship_city'])) ?></dd><?php endif; ?>
  <dt>Μεταφορέας</dt><dd><?= carrier_tag($o) ?></dd>
  <?php if (!empty($o['series'])): ?><dt>Σειρά</dt><dd class="num"><?= (int) $o['series'] ?></dd><?php endif; ?>
  <dt>Πληρωμή</dt><dd><?= e($o['payment_name'] ?: '—') ?></dd>
  <dt>Ημερομηνία</dt><dd><?= e(dt($o['trndate'], 'd/m/Y H:i')) ?></dd>
  <?php if ($o['batch_code']): ?><dt>Batch</dt><dd><a href="/execute/batch/<?= (int) $o['batch_id'] ?>"><?= e($o['batch_code']) ?> · τελάρο T<?= (int) $o['tote'] ?></a></dd><?php endif; ?>
  <?php if ($o['erp_doc']): ?><dt>Παραστατικό</dt><dd><b><?= e($o['erp_doc']) ?></b> · <?= e(dt($o['executed_at'])) ?></dd><?php endif; ?>
  <?php if ($o['comments']): ?><dt>Σχόλια</dt><dd><?= e($o['comments']) ?></dd><?php endif; ?>
</dl>
<?php foreach ($lines as $l): $short = (float) $l['qty_alloc'] < (float) $l['qty_open']; ?>
  <div class="line">
    <span class="thumb"><?php if ($l['image_url']): ?><img src="<?= e($l['image_url']) ?>" alt=""><?php else: ?><?= e(mb_substr((string) $l['size'] ?: '•', 0, 3)) ?><?php endif; ?></span>
    <div style="min-width:0"><b><?= e($l['item_name']) ?></b><small><?= e(trim(($l['color'] ?? '') . ' · ' . ($l['size'] ?? ''), ' ·')) ?> · <span class="mono"><?= e($l['item_code']) ?></span><?= $l['bin'] ? ' · ' . e($l['bin']) : '' ?></small></div>
    <div style="text-align:right"><b class="num">×<?= qty($l['qty_open']) ?></b><small class="num" style="color:var(--<?= $short && $o['status'] === 'open' ? 'bad' : 'muted' ?>)">απόθ. <?= qty($l['stock'] ?? 0) ?></small></div>
  </div>
<?php endforeach; ?>
<div class="line" style="grid-template-columns:1fr auto"><span class="muted">Σύνολο</span><b class="num"><?= money($total) ?></b></div>
