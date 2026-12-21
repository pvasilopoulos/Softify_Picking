<?php
$M = \App\Services\ItemFields::money();
$st = ['open' => ['', 'Εκκρεμεί'], 'batched' => !empty($o['packed_at']) ? ['info', 'Συσκευάστηκε · αναμένει SoftOne'] : ['brand', 'Σε picking'], 'executed' => ['ok', 'Εκτελέστηκε'], 'closed' => ['', 'Έκλεισε στο SoftOne']][$o['status']] ?? ['', $o['status']];
$subtotal = array_sum(array_map(static fn($l) => (float) $l['lineval'], $lines));
// Τελικό ποσό από το SoftOne (περιλαμβάνει μεταφορικά / επιβάρυνση αντικαταβολής)· αλλιώς το άθροισμα των ειδών
$total = $o['total'] !== null && (float) $o['total'] > 0 ? (float) $o['total'] : $subtotal;
$extra = round($total - $subtotal, 2);
// Για γραμμές χωρίς κάλυψη: ποιες παραγγελίες με προτεραιότητα FIFO πήραν το διαθέσιμο απόθεμα
$takers = [];
$shortM = array_values(array_unique(array_map(static fn($l) => (int) $l['mtrl'], array_filter($lines, static fn($l) => (float) $l['qty_alloc'] < (float) $l['qty_open'] && (float) ($l['stock'] ?? 0) > 0))));
if ($shortM && $o['status'] === 'open') {
    foreach (\App\Core\App::db()->all('SELECT l.mtrl, o.fincode, o.findoc, l.qty_alloc FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
        WHERE l.tenant_id = {T} AND l.mtrl IN (' . \App\Core\Db::in($shortM) . ') AND l.qty_alloc > 0 AND l.findoc <> ? AND o.status IN (\'open\', \'batched\')
        ORDER BY o.status = \'open\', o.fifo_rank', [...$shortM, (int) $o['findoc']]) as $t) {
        $takers[(int) $t['mtrl']][] = '#' . ($t['fincode'] ?: $t['findoc']) . ' (' . qty($t['qty_alloc']) . ')';
    }
}
$opt = (array) (json_decode((string) ($o['carrier_opts'] ?? ''), true) ?: []);
$pcs = array_sum(array_map(static fn($l) => (float) $l['qty_open'], $lines));
$cod = (float) $o['cod_amount'];
$fincode = (string) ($o['fincode'] ?? '');
$hasNo = $fincode !== '' && $fincode !== (string) (int) $o['findoc'];
$avMeta = ['full' => ['ok', 'Πλήρως διαθέσιμη'], 'partial' => ['warn', 'Μερικώς διαθέσιμη'], 'none' => ['bad', 'Χωρίς απόθεμα']];
$av = $o['status'] === 'open' ? ($avMeta[$o['availability'] ?? ''] ?? null) : null;
$nShort = count(array_filter($lines, static fn($l) => (float) $l['qty_alloc'] < (float) $l['qty_open']));
$svg = static fn(string $d) => '<svg class="ic" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $d . '</svg>';
$icPhone = $svg('<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>');
$icMail = $svg('<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/>');
?>
<div class="od od-tabbed">
  <header class="od-head">
    <div class="od-head-top">
      <div class="od-no">
        <small>Παραγγελία</small>
        <b class="num"<?= cp_attr($hasNo ? $fincode : (string) $o['findoc'], 'Αριθμός παραγγελίας') ?>><?= $hasNo ? e($fincode) : (int) $o['findoc'] ?></b>
      </div>
      <?php if (\App\Core\Modules::on('orderedit') && can('orderedit.use')): $oeN = \Modules\Orderedit\Edits::openCount((int) $o['findoc']); ?><a class="btn sm od-edit" href="/orders/<?= (int) $o['findoc'] ?>/edit" data-oe-edit title="Αλλαγή στοιχείων της παραγγελίας και ενημέρωση SoftOne"><?= icon('edit', 14) ?> Επεξεργασία<?php if ($oeN): ?> <i class="pill" title="Αλλαγές σε εξέλιξη"><?= $oeN ?></i><?php endif; ?></a><?php endif; ?>
      <button type="button" class="icon-btn od-close" data-drawer-close aria-label="Κλείσιμο"><?= icon('x', 18) ?></button>
    </div>
    <div class="od-tags">
      <span class="badge <?= $st[0] ?>"><span class="dot"></span><?= e($st[1]) ?></span>
      <?php if ($av): ?><span class="badge <?= $av[0] ?>"><?= e($av[1]) ?></span><?php endif; ?>
      <?php if ($o['priority']): ?><span class="badge bad">● Επείγον</span><?php endif; ?>
      <?php if ($o['fifo_rank'] && $o['status'] === 'open'): ?><span class="od-chip" title="Σειρά κατανομής αποθέματος">FIFO <b class="num"><?= (int) $o['fifo_rank'] ?></b></span><?php endif; ?>
      <span class="od-chip" title="FINDOC SoftOne">FINDOC <b class="num"<?= cp_attr((string) $o['findoc'], 'FINDOC') ?>><?= (int) $o['findoc'] ?></b></span>
      <span class="od-chip" title="<?= e(dt($o['trndate'], 'd/m/Y H:i')) ?>"><?= icon('clock', 12) ?> <?= e(dt($o['trndate'], 'd/m H:i')) ?> · <?= e(ago($o['trndate'])) ?></span>
    </div>
    <div class="od-sub"><b<?= cp_attr($o['customer_name'], 'Πελάτης') ?>><?= e($o['customer_name'] ?: '—') ?></b><span class="sep">·</span><?= carrier_tag($o) ?><?php if ($o['ship_city']): ?><span class="sep">·</span><span class="muted"><?= e($o['ship_city']) ?></span><?php endif; ?></div>
  <div class="od-stats">
      <?php if ($M): ?><div><small>Τελικό ποσό</small><b class="num"><?= money($total) ?></b><?php if (abs($extra) >= 0.01): ?><em>είδη <?= money($subtotal) ?></em><?php endif; ?></div><?php endif; ?>
      <div><small>Τεμάχια</small><b class="num"><?= qty($pcs) ?></b><em><?= count($lines) ?> γραμμ<?= count($lines) === 1 ? 'ή' : 'ές' ?></em></div>
      <div class="<?= $cod > 0 ? 'od-cod' : '' ?>"><small>Αντικαταβολή</small><b class="num"><?= $cod > 0 ? ($M ? money($cod) : 'Ναι') : '—' ?></b><em><?= $cod > 0 ? 'είσπραξη από courier' : 'προπληρωμένη' ?></em></div>
    </div>
  <?php if ($nShort && $o['status'] === 'open'): ?>
      <div class="od-alert"><?= icon('alert', 15) ?> <span><b><?= $nShort ?></b> από <?= count($lines) ?> γραμμές δεν καλύπτονται πλήρως από το απόθεμα<?= $takers ? ' — υπάρχει απόθεμα, αλλά έχει δοθεί σε παραγγελίες που προηγούνται στη σειρά FIFO' : '' ?>.</span></div>
    <?php endif; ?>
  </header>

  <nav class="od-tabs" role="tablist">
    <button type="button" class="on" data-od-tab="items" role="tab"><?= icon('box', 14) ?> Είδη <span class="cnt num"><?= count($lines) ?></span></button>
    <button type="button" data-od-tab="customer" role="tab"><?= icon('user', 14) ?> Πελάτης &amp; αποστολή</button>
    <button type="button" data-od-tab="erp" role="tab"><?= icon('database', 14) ?> Πληρωμή &amp; SoftOne</button>
  </nav>
  <div class="od-pane on" data-od-pane="items">
  <?php $LC = \App\Controllers\OrdersController::LINE_COLUMNS; $LA = \App\Controllers\OrdersController::allowedColumns('lines'); $lc = \App\Controllers\OrdersController::visibleColumns('lines'); $showName = \App\Services\ItemFields::show('orders', 'name'); ?>
  <div class="lines-h od-lines-h"><b>Είδη</b><span class="muted num"><?= count($lines) ?> γραμμές · <?= qty($pcs) ?> τεμ.</span><div class="grow"></div><?= column_picker('lines', $LA, $lc, $showName ? ['Περιγραφή', 'Ποσότητα'] : ['Ποσότητα']) ?></div>
  <div class="lines od-lines <?= hidden_col_classes($LC, $lc) ?> <?= \App\Services\ItemFields::hiddenClasses('orders') ?>" data-cols-table="lines">
  <?php foreach ($lines as $l): $short = (float) $l['qty_alloc'] < (float) $l['qty_open']; $stock = (float) ($l['stock'] ?? 0); ?>
    <div class="line <?= $short && $o['status'] === 'open' ? 'is-short' : '' ?>">
      <span class="thumb c-image"><?php if ($iu = \App\Services\ItemImages::url($l)): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?><?= icon('box', 18) ?></span>
      <div class="line-main">
        <b<?= cp_attr($showName ? $l['item_name'] : $l['item_code'], $showName ? 'Περιγραφή' : 'SKU') ?>><?= e($showName ? $l['item_name'] : $l['item_code']) ?></b>
        <span class="line-meta">
          <?php if ($l['color']): ?><span class="c-color"><?= e($l['color']) ?></span><?php endif; ?>
          <?php if ($l['size']): ?><span class="c-size chip-s"><?= e($l['size']) ?></span><?php endif; ?>
          <?php if ($l['category']): ?><span class="c-category"><?= e($l['category']) ?></span><?php endif; ?>
          <?php if ($l['bin']): ?><span class="c-bin"><?= icon('pin', 12) ?><?= e($l['bin']) ?></span><?php endif; ?>
          <?= \App\Services\Stores::chips(json_decode((string) ($l['stores'] ?? ''), true) ?: null) ?>
        </span>
        <span class="od-codes">
          <span class="c-sku od-code"<?= cp_attr($l['item_code'], 'SKU') ?>><i>SKU</i><?= e($l['item_code']) ?></span>
          <?php if ($l['barcode']): ?><span class="c-barcode od-code"<?= cp_attr($l['barcode'], 'Barcode') ?>><i>EAN</i><?= e($l['barcode']) ?></span><?php endif; ?>
          <?php if ($l['model_code'] && $l['model_code'] !== $l['item_code']): ?><span class="c-model od-code"<?= cp_attr($l['model_code'], 'Κωδικός μοντέλου') ?>><i>Μοντ.</i><?= e($l['model_code']) ?></span><?php endif; ?>
        </span>
      </div>
      <div class="line-qty">
        <span class="od-qty num">×<?= qty($l['qty_open']) ?></span>
        <?php if ($M): ?><small class="c-price num"><?= money($l['price']) ?> / τεμ.</small>
        <small class="c-value num">αξία <b><?= money($l['lineval']) ?></b></small><?php endif; ?>
        <?php if ($o['status'] === 'open' && $short && $stock > 0):
            $tk = $takers[(int) $l['mtrl']] ?? [];
            $tip = 'Απόθεμα αποθήκης ' . qty($stock) . ' — ' . ($tk ? 'δεσμευμένο σε παραγγελίες που προηγούνται (FIFO / σε picking): ' . implode(', ', array_slice($tk, 0, 8)) . (count($tk) > 8 ? ' +' . (count($tk) - 8) : '') : 'δεν φτάνει για αυτή την παραγγελία') . '. Καλύπτονται ' . qty($l['qty_alloc']) . ' από ' . qty($l['qty_open']) . '.'; ?>
        <span class="c-stock od-stock warn" title="<?= e($tip) ?>"><i class="dot"></i>Απόθεμα <b class="num"><?= qty($stock) ?></b><em>· δεσμευμένο</em></span>
        <?php if ($tk): ?><small class="c-stock od-taken">→ <?= e(implode(', ', array_slice($tk, 0, 2))) ?><?= count($tk) > 2 ? ' +' . (count($tk) - 2) : '' ?></small><?php endif; ?>
        <?php else: ?>
        <span class="c-stock od-stock <?= $o['status'] === 'open' ? ($short ? 'bad' : 'ok') : '' ?>" title="<?= $o['status'] === 'open' && $short ? 'Δεν υπάρχει απόθεμα στην αποθήκη' : 'Απόθεμα αποθήκης' ?>"><i class="dot"></i>Απόθεμα <b class="num"><?= qty($stock) ?></b></span>
        <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
  </div>
  <div class="od-pane" data-od-pane="customer" hidden>
  <section class="od-card">
    <div class="od-cust">
      <span class="cav lg" style="--h:<?= crc32((string) $o['customer_name']) % 360 ?>"><?= e(mb_strtoupper(mb_substr(trim((string) $o['customer_name']), 0, 1)) ?: '?') ?></span>
      <div class="od-cust-t">
        <b<?= cp_attr($o['customer_name'], 'Πελάτης') ?>><?= e($o['customer_name'] ?: '—') ?></b>
        <?php if ($o['customer_code']): ?><small>Κωδ. πελάτη <span class="mono"<?= cp_attr($o['customer_code'], 'Κωδικός πελάτη') ?>><?= e($o['customer_code']) ?></span></small><?php endif; ?>
      </div>
    </div>
    <div class="od-contacts">
      <?php if ($o['phone']): ?>
        <div class="od-contact"><span class="od-ic"><?= $icPhone ?></span><span class="num"<?= cp_attr($o['phone'], 'Τηλέφωνο') ?>><?= e($o['phone']) ?></span>
          <a class="icon-btn sm" href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string) $o['phone'])) ?>" title="Κλήση"><?= $icPhone ?></a></div>
      <?php endif; ?>
      <?php if (!empty($o['email'])): ?>
        <div class="od-contact"><span class="od-ic"><?= $icMail ?></span><span<?= cp_attr($o['email'], 'Email') ?>><?= e($o['email']) ?></span>
          <a class="icon-btn sm" href="mailto:<?= e((string) $o['email']) ?>" title="Email"><?= $icMail ?></a></div>
      <?php endif; ?>
    </div>
  </section>

  <section class="od-card">
    <h4><?= icon('truck', 14) ?> Αποστολή</h4>
    <div class="od-ship">
      <div class="od-carrier"><?= carrier_tag($o) ?><?php if ($o['locker_id']): ?><span class="od-chip">Locker <b class="num"<?= cp_attr($o['locker_id'], 'Locker') ?>><?= e((string) $o['locker_id']) ?></b><?= !empty($opt['boxnow_size']) ? ' · θυρίδα ' . (int) $opt['boxnow_size'] : '' ?></span><?php endif; ?></div>
      <?php if ($o['ship_address'] || $o['ship_city']): ?>
        <address<?= cp_attr(trim($o['ship_address'] . ', ' . trim($o['ship_zip'] . ' ' . $o['ship_city']), ', '), 'Διεύθυνση') ?>>
          <?= e((string) $o['ship_address']) ?><br><b><?= e(trim($o['ship_zip'] . ' ' . $o['ship_city'])) ?></b>
        </address>
        <?php if (ai_on('address') && empty($o['voucher'])): ?><button type="button" class="btn ghost sm ai-btn" data-ai-run="/ai/orders/<?= (int) $o['findoc'] ?>/address" data-ai-kind="address" title="Το AI ελέγχει ΤΚ, οδό, αριθμό, όροφο πριν βγει voucher"><?= icon('sparkles', 14) ?> Έλεγχος διεύθυνσης</button><div data-ai-result hidden></div><?php endif; ?>
      <?php endif; ?>
      <?php if (!empty($o['voucher'])): ?><div class="od-kv"><span>Voucher</span><b class="mono"<?= cp_attr($o['voucher'], 'Voucher') ?>><?= e($o['voucher']) ?></b></div><?php endif; ?>
      <?php if (!empty($opt['acs_services'])): ?><div class="od-kv"><span>Υπηρεσίες ACS</span><b class="mono"><?= e((string) $opt['acs_services']) ?></b></div><?php endif; ?>
      <?php if ($cod > 0 && isset($opt['acs_cod_way']) && (int) $opt['acs_cod_way'] > 0): ?><div class="od-kv"><span>Αντικαταβολή</span><b>με επιταγή</b></div><?php endif; ?>
    </div>
  </section>
  </div>
  <div class="od-pane" data-od-pane="erp" hidden>
  <section class="od-card">
    <h4><?= icon('database', 14) ?> Πληρωμή &amp; SoftOne</h4>
    <div class="od-grid">
      <div class="od-kv"><span>Πληρωμή</span><b><?= e($o['payment_name'] ?: '—') ?></b></div>
      <?php if (!empty($o['series'])): ?><div class="od-kv"><span>Σειρά</span><b class="num"><?= (int) $o['series'] ?></b></div><?php endif; ?>
      <div class="od-kv"><span>Ημερομηνία</span><b class="num"><?= e(dt($o['trndate'], 'd/m/Y H:i')) ?></b></div>
      <?php if ($o['batch_code']): ?><div class="od-kv"><span>Batch</span><b><a href="/execute/batch/<?= (int) $o['batch_id'] ?>"><?= e($o['batch_code']) ?></a> · τελάρο T<?= (int) $o['tote'] ?></b>
        <?php if ($o['status'] === 'batched' && empty($o['packed_at']) && can('execute.run')): ?><button type="button" class="btn ghost sm" data-od-unbatch="<?= (int) $o['findoc'] ?>" data-fincode="<?= e($o['fincode']) ?>">↩ Αποδέσμευση</button><?php endif; ?></div><?php endif; ?>
      <?php if ($o['erp_doc']): ?><div class="od-kv"><span>Παραστατικό</span><b<?= cp_attr($o['erp_doc'], 'Παραστατικό') ?>><?= e($o['erp_doc']) ?></b><em><?= e(dt($o['executed_at'])) ?></em></div><?php endif; ?>
    </div>
    <?php if (\App\Core\Modules::on('orderedit')): foreach (\Modules\Orderedit\Fields::all() as $xf): if (!$xf['custom'] || !$xf['on'] || ($xv = \Modules\Orderedit\Fields::value($xf, $o)) === '') { continue; } ?><div class="od-kv"><span><?= e($xf['label']) ?></span><b><?= e(\Modules\Orderedit\Fields::show($xf, $xv)) ?></b></div><?php endforeach; endif; ?>
    <?php if ($o['comments']): ?><div class="od-note"><?= icon('info', 14) ?> <span><?= nl2br(e($o['comments'])) ?></span></div><?php endif; ?>
    <?php $AF = \App\Services\Ai\Insights::storedFlags($o['ai_flags'] ?? null); if ($AF['tags'] || $AF['note'] !== ''): ?><div class="ai-tags od-ai"><?= icon('sparkles', 13) ?><?php foreach ($AF['tags'] as $t): ?><span class="ai-tag t-<?= e($t['key']) ?>"><?= e($t['label']) ?></span><?php endforeach; ?><?php if ($AF['note'] !== ''): ?><small><?= e($AF['note']) ?></small><?php endif; ?></div><?php endif; ?>
  </section>
  </div>
  <?php if ($M): ?><footer class="od-total">
    <div class="odt-row"><span>Υποσύνολο ειδών <em class="num">(<?= qty($pcs) ?> τεμ.)</em></span><b class="num"><?= money($subtotal) ?></b></div>
    <?php if ($extra >= 0.01): ?><div class="odt-row" title="Διαφορά τελικού ποσού SoftOne από το άθροισμα των ειδών"><span>Μεταφορικά & επιβαρύνσεις<?= $cod > 0 ? ' (αντικαταβολή)' : '' ?></span><b class="num">+<?= money($extra) ?></b></div><?php endif; ?>
    <?php if ($extra <= -0.01): ?><div class="odt-row" title="Διαφορά τελικού ποσού SoftOne από το άθροισμα των ειδών"><span>Έκπτωση</span><b class="num">−<?= money(-$extra) ?></b></div><?php endif; ?>
    <div class="odt-row odt-final"><span>Τελικό ποσό</span><b class="num"><?= money($total) ?></b></div>
    <?php if ($cod > 0): ?><div class="odt-row odt-cod"><span><?= icon('truck', 13) ?> Είσπραξη αντικαταβολής</span><b class="num"><?= money($cod) ?></b></div><?php endif; ?>
  </footer><?php endif; ?>
</div>
