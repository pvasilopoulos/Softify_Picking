<?php use App\Core\Barcode; ?>
<?= $note ?? '' ?>
<?php foreach ($orders as $o): $v = $o['v']; $parcels = $v ? $v['parcel_list'] : [null]; $n = count($parcels); ?>
  <?php foreach ($parcels as $i => $no): ?>
    <div class="label" style="position:relative">
      <?php if ($v && $v['test']): ?><div class="test">TEST VOUCHER</div><?php endif; ?>
      <div class="row">
        <div class="carrier"><?= e($o['carrier_name']) ?></div>
        <div style="text-align:right"><b class="big">Δέμα <?= $i + 1 ?>/<?= $n ?></b><div class="small"><?= e(dt($v['created_at'] ?? now(), 'd/m/Y H:i')) ?><?= $v && $v['weight'] ? ' · ' . qty($v['weight']) . ' kg' : '' ?></div></div>
      </div>
      <?php if ($no): ?><div><?= Barcode::svg((string) $no, 80) ?></div><div class="vno"><?= e($no) ?></div>
      <?php else: ?><div class="box" style="text-align:center;font-weight:700">Χωρίς voucher</div><?php endif; ?>
      <div class="box">
        <div class="lbl">ΠΑΡΑΛΗΠΤΗΣ</div>
        <div class="to"><?= e(mb_strtoupper((string) $o['customer_name'])) ?></div>
        <div class="big"><?= e($o['ship_address']) ?></div>
        <div class="big"><b><?= e($o['ship_zip']) ?></b> <?= e(mb_strtoupper((string) $o['ship_city'])) ?></div>
        <div><?= e($o['phone']) ?></div>
        <?php if ($o['locker_id']): ?><div style="margin-top:1.5mm"><b>Locker: <?= e($o['locker_id']) ?></b></div><?php endif; ?>
      </div>
      <?php if ((float) $o['cod_amount'] > 0): ?><div class="cod">ΑΝΤΙΚΑΤΑΒΟΛΗ <?= money($o['cod_amount']) ?></div><?php endif; ?>
      <div class="row small" style="margin-top:auto">
        <div>Αποστολέας: <b><?= e($company['name']) ?></b><?= $company['address'] ? '<br>' . e($company['address']) : '' ?><?= $company['phone'] ? ' · ' . e($company['phone']) : '' ?></div>
        <div style="text-align:right">Παρ. <b><?= e($o['fincode']) ?></b><?= $o['erp_doc'] ? '<br>' . e($o['erp_doc']) : '' ?></div>
      </div>
    </div>
  <?php endforeach; ?>
<?php endforeach; ?>
<?php if (!$orders): ?><div class="label" style="justify-content:center;align-items:center">Δεν υπάρχουν voucher για εκτύπωση.</div><?php endif; ?>
