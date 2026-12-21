<?php
/**
 * Μία εισαγωγή αρχείου αντικαταβολών με όλες τις γραμμές της.
 * @var array $imp @var list<array> $lines
 */
use App\Carriers\Carriers;
use App\Services\CodRecon;

$cnt = array_count_values(array_column($lines, 'result'));
?>
<div class="topbar">
  <div><h1>Εισαγωγή #<?= (int) $imp['id'] ?><?= $imp['carrier'] ? ' · ' . e(Carriers::name($imp['carrier'])) : '' ?></h1>
    <div class="sub"><?= e($imp['filename']) ?> · <?= e(dt($imp['created_at'], 'd/m/Y H:i')) ?><?= $imp['user_name'] ? ' · ' . e($imp['user_name']) : '' ?><?= $imp['paid_on'] ? ' · πληρωμή ' . e(dt($imp['paid_on'], 'd/m/Y')) : '' ?><?= $imp['note'] ? ' · ' . e($imp['note']) : '' ?></div></div>
  <div class="grow"></div><a class="btn" href="/cod?tab=imports">← Εισαγωγές</a>
</div>
<div class="content cod">
  <?= partial('partials/flashes') ?>
  <div class="cod-sum card">
    <div><small>Γραμμές</small><b class="num"><?= (int) $imp['n_lines'] ?></b></div>
    <div><small>Σύνολο</small><b class="num"><?= money($imp['total']) ?></b></div>
    <div><small>Συμφωνούν</small><b class="num"><?= (int) $imp['n_ok'] ?></b></div>
    <div class="<?= abs((float) $imp['diff']) >= 0.01 ? 'bad-t' : '' ?>"><small>Διαφορά</small><b class="num"><?= money($imp['diff']) ?></b></div>
  </div>
  <section class="card">
    <div class="card-h"><?= icon('orders', 16) ?> Γραμμές <span class="chips"><?php foreach (CodRecon::RESULTS as $k => [$l, $t]): if (empty($cnt[$k])) { continue; } ?><span class="badge <?= $t ?>"><?= e($l) ?>: <?= (int) $cnt[$k] ?></span><?php endforeach; ?></span></div>
    <div class="tbl-wrap"><table class="tbl compact">
      <thead><tr><th>Γρ.</th><th>Voucher</th><th>Παραγγελία</th><th>Αποτέλεσμα</th><th class="r">Ποσό</th><th class="r">Αναμενόταν</th><th>Πληρωμή</th><th>Σημείωση</th><th></th></tr></thead>
      <tbody><?php foreach ($lines as $l): [$rl, $rt] = CodRecon::RESULTS[$l['result']]; ?>
        <tr data-l="<?= (int) $l['id'] ?>"><td class="muted"><?= (int) $l['row_no'] ?></td><td class="mono"><?= e($l['number']) ?></td>
          <td><?= $l['fincode'] ? '<b>' . e($l['fincode']) . '</b> · ' . e($l['customer_name']) : '<span class="muted">—</span>' ?></td>
          <td><span class="badge <?= $rt ?>"><?= e($rl) ?></span></td><td class="r num"><?= money($l['amount']) ?></td>
          <td class="r num"><?= $l['expected'] !== null ? money($l['expected']) : '—' ?></td><td class="nowrap muted"><?= $l['paid_on'] ? e(dt($l['paid_on'], 'd/m/Y')) : '' ?></td>
          <td class="muted"><?= e((string) $l['note']) ?></td>
          <td class="r"><?php if (in_array($l['result'], ['diff', 'unknown', 'nocod', 'dup'], true) && can('cod.manage')): ?><button type="button" class="btn sm" data-cod-fix><?= icon('check', 15) ?> Τακτοποίηση</button><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
  </section>
</div>
<?= partial('cod/_fix') ?>
