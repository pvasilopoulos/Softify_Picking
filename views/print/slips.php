<?php use App\Core\Barcode; ?>
<?php foreach ($orders as $o): $sum = 0.0; ?>
  <div class="slip">
    <div class="row">
      <div><h1>Δελτίο συσκευασίας</h1><div class="small"><?= e($company['name']) ?> · Παραγγελία <b><?= e($o['fincode']) ?></b> · <?= e(dt($o['trndate'], 'd/m/Y')) ?><?= $o['erp_doc'] ? ' · ' . e($o['erp_doc']) : '' ?></div></div>
      <div style="width:45mm"><?= Barcode::svg((string) $o['findoc'], 40) ?></div>
    </div>
    <div class="box" style="margin-top:4mm"><b><?= e($o['customer_name']) ?></b><br><?= e($o['ship_address']) ?>, <?= e(trim($o['ship_zip'] . ' ' . $o['ship_city'])) ?><br><?= e($o['phone']) ?></div>
    <table>
      <thead><tr><th>Είδος</th><th>Κωδικός</th><th class="r">Ποσ.</th><th class="r">Αξία</th></tr></thead>
      <tbody>
      <?php foreach ($o['lines'] as $l): $q = $o['picked_at'] ? (float) $l['qty_picked'] : (float) $l['qty_open']; if ($q <= 0) continue; $val = $q * (float) $l['price']; $sum += $val; ?>
        <tr><td><?= e($l['item_name']) ?><div class="small"><?= e(trim($l['color'] . ' · ' . $l['size'], ' ·')) ?></div></td><td class="small"><?= e($l['item_code']) ?></td><td class="r"><b><?= qty($q) ?></b></td><td class="r"><?= money($val) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div style="text-align:right;margin-top:3mm;font-weight:700;font-size:14px">Σύνολο <?= money($sum) ?></div>
    <?php if ($o['comments']): ?><div class="small" style="margin-top:3mm">Σημείωση: <?= e($o['comments']) ?></div><?php endif; ?>
    <div class="small" style="margin-top:6mm"><?= $o['v'] ? 'Αποστολή: ' . e($o['carrier_name']) . ' · ' . e($o['v']['number']) : '' ?></div>
    <p class="small" style="margin-top:10mm">Ευχαριστούμε για την προτίμηση!</p>
  </div>
<?php endforeach; ?>
