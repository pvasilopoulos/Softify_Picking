<?php
/**
 * Αναφορές επιστροφών: σύνοψη, λόγοι, κατάσταση ειδών, τρόποι επιστροφής χρημάτων, είδη και μεγέθη με ποσοστό επιστροφών.
 * @var string $from @var string $to @var array $rep @var array $cfg
 */
use Modules\Returns\Refunds;
use Modules\Returns\Returns;

$s = $rep['sum'];
$maxR = max(1, ...array_map(static fn($x) => (float) $x['q'], $rep['reasons'] ?: [['q' => 1]]));
$maxM = max(1, ...array_map(static fn($x) => (float) $x['amount'], $rep['methods'] ?: [['amount' => 1]]));
$maxD = max(1, ...array_map(static fn($x) => (int) $x['n'], $rep['daily'] ?: [['n' => 1]]));
$totalMethods = array_sum(array_map(static fn($x) => (float) $x['amount'], $rep['methods']));
$preset = static fn(int $d) => '/m/returns/reports?from=' . date('Y-m-d', strtotime('-' . ($d - 1) . ' days')) . '&to=' . date('Y-m-d');
?>
<div class="topbar">
  <?= back_btn('/m/returns') ?>
  <div><h1>Αναφορές επιστροφών</h1><div class="sub"><?= e(dt($from, 'd/m/Y')) ?> – <?= e(dt($to, 'd/m/Y')) ?></div></div>
  <div class="grow"></div>
  <form method="get" class="rt-period">
    <a class="btn sm ghost" href="<?= e($preset(7)) ?>">7 ημ.</a><a class="btn sm ghost" href="<?= e($preset(30)) ?>">30 ημ.</a><a class="btn sm ghost" href="<?= e($preset(90)) ?>">90 ημ.</a>
    <input class="input" type="date" name="from" value="<?= e($from) ?>"><span class="muted">–</span><input class="input" type="date" name="to" value="<?= e($to) ?>">
    <button class="btn sm"><?= icon('filter', 14) ?> Εφαρμογή</button>
    <a class="btn sm" href="/m/returns/export?tab=all&from=<?= e($from) ?>&to=<?= e($to) ?>"><?= icon('download', 14) ?> CSV</a>
  </form>
</div>
<div class="content rt rt-rep">
  <div class="rt-kpis">
    <div class="rt-kpi"><span class="rt-kpi-ic brand"><?= icon('undo', 18) ?></span><span><b class="num"><?= (int) ($s['n'] ?? 0) ?></b><small>επιστροφές · <?= (int) ($s['exchanges'] ?? 0) ?> αλλαγές</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic"><?= icon('box', 18) ?></span><span><b class="num"><?= qty($s['pcs']) ?></b><small>τεμάχια<?= $s['rate'] !== null ? ' · <b>' . e(number_format($s['rate'], 1, ',', '')) . '%</b> των πωλήσεων' : '' ?></small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic warn"><?= icon('tag', 18) ?></span><span><b class="num"><?= money($s['value'] ?? 0) ?></b><small>αξία ειδών που επιστράφηκαν</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic ok"><?= icon('euro', 18) ?></span><span><b class="num"><?= money($s['refunded'] ?? 0) ?></b><small>επιστράφηκαν σε χρήματα / gift cards</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic info"><?= icon('clock', 18) ?></span><span><b class="num"><?= $s['days'] !== null ? e(number_format($s['days'], 1, ',', '')) : '—' ?></b><small>ημέρες μέχρι την ολοκλήρωση (μ.ό.)</small></span></div>
  </div>

  <?php if ($rep['daily']): ?>
  <section class="card"><div class="card-h"><h3><?= icon('activity', 15) ?> Επιστροφές ανά ημέρα</h3></div>
    <div class="rt-days"><?php foreach ($rep['daily'] as $d): ?><span title="<?= e(dt($d['d'], 'd/m')) ?>: <?= (int) $d['n'] ?> · <?= money($d['v']) ?>"><i style="height:<?= max(4, round(100 * (int) $d['n'] / $maxD)) ?>%"></i><small><?= e(dt($d['d'], 'd/m')) ?></small></span><?php endforeach; ?></div>
  </section>
  <?php endif; ?>

  <div class="rt-rep-grid">
    <section class="card"><div class="card-h"><h3><?= icon('info', 15) ?> Λόγοι επιστροφής</h3></div>
      <div class="card-b">
        <?php if (!$rep['reasons']): ?><p class="muted">Χωρίς δεδομένα.</p><?php endif; ?>
        <?php foreach ($rep['reasons'] as $x): $fault = $cfg['reasons'][$x['reason'] ?? '']['fault'] ?? 'customer'; ?>
          <div class="rt-bar-row"><span><?= e(Returns::reasonLabel($x['reason']) ?: 'Χωρίς λόγο') ?><?php if ($fault === 'shop'): ?> <small class="badge sm warn">κατάστημα</small><?php endif; ?></span>
            <i class="rt-bar"><i class="<?= $fault === 'shop' ? 'warn' : '' ?>" style="width:<?= round(100 * (float) $x['q'] / $maxR) ?>%"></i></i><b class="num"><?= qty($x['q']) ?></b><small class="muted num"><?= money($x['v']) ?></small></div>
        <?php endforeach; ?>
        <?php if ($rep['conds']): ?><div class="rt-chips"><?php foreach ($rep['conds'] as $x): ?><span class="badge <?= ($x['cond'] ?: 'resell') === 'resell' ? 'ok' : 'warn' ?>"><?= e(Returns::CONDITIONS[$x['cond'] ?: 'resell'][0] ?? $x['cond']) ?> · <?= qty($x['q']) ?></span><?php endforeach; ?></div><?php endif; ?>
      </div>
    </section>

    <section class="card"><div class="card-h"><h3><?= icon('wallet', 15) ?> Τρόποι επιστροφής χρημάτων</h3></div>
      <div class="card-b">
        <?php if (!$rep['methods']): ?><p class="muted">Καμία επιστροφή χρημάτων στην περίοδο.</p><?php endif; ?>
        <?php foreach ($rep['methods'] as $x): $m = Refunds::method($x['method']); ?>
          <div class="rt-bar-row"><span><?= icon($m['icon'] ?? 'wallet', 14) ?> <?= e(Refunds::label($x['method'])) ?> <small class="muted">×<?= (int) $x['n'] ?></small></span>
            <i class="rt-bar"><i class="ok" style="width:<?= round(100 * (float) $x['amount'] / $maxM) ?>%"></i></i><b class="num"><?= money($x['amount']) ?></b>
            <small class="muted num"><?= $totalMethods > 0 ? round(100 * (float) $x['amount'] / $totalMethods) . '%' : '' ?><?= (float) $x['bonus'] > 0 ? ' · μπόνους ' . money($x['bonus']) : '' ?></small></div>
        <?php endforeach; ?>
      </div>
    </section>
  </div>

  <section class="card"><div class="card-h"><h3><?= icon('tag', 15) ?> Είδη με τις περισσότερες επιστροφές</h3><span class="muted">ποσοστό σε σχέση με όσα στάλθηκαν στην ίδια περίοδο</span></div>
    <?php if (!$rep['models']): ?><div class="empty sm"><p>Χωρίς επιστροφές στην περίοδο.</p></div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th></th><th>Είδος</th><th class="r">Επιστροφές</th><th class="r hide-m">Στάλθηκαν</th><th class="r">Ποσοστό</th><th class="hide-m">Μέγεθος</th><th class="r hide-m">Αξία</th></tr></thead>
      <tbody><?php foreach ($rep['models'] as $m): ?>
        <tr><td class="rt-thumb"><?php if ($m['img']): ?><img src="<?= e($m['img']) ?>" alt="" loading="lazy"><?php endif; ?></td>
          <td><b class="mono"><?= e($m['model']) ?></b><small class="muted"><?= e((string) $m['name']) ?></small></td>
          <td class="r num"><?= qty($m['q']) ?></td><td class="r num hide-m"><?= $m['sold'] > 0 ? qty($m['sold']) : '—' ?></td>
          <td class="r"><?php if ($m['rate'] !== null): ?><span class="badge <?= $m['rate'] >= 30 ? 'bad' : ($m['rate'] >= 15 ? 'warn' : '') ?>"><?= e(number_format($m['rate'], 1, ',', '')) ?>%</span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
          <td class="hide-m"><?= $m['fit'] === 'small' ? '<span class="badge warn">Βγαίνει μικρό</span>' : ($m['fit'] === 'large' ? '<span class="badge warn">Βγαίνει μεγάλο</span>' : '') ?></td>
          <td class="r num hide-m"><?= money($m['v']) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </section>

  <?php if ($rep['sizes']): ?>
  <section class="card"><div class="card-h"><h3><?= icon('columns', 15) ?> Επιστροφές ανά μέγεθος</h3></div>
    <div class="rt-sizes"><?php $maxS = max(1, ...array_map(static fn($x) => (float) ($x['rate'] ?? 0), $rep['sizes'])); foreach ($rep['sizes'] as $z): ?>
      <span title="<?= e($z['size']) ?>: <?= qty($z['q']) ?> από <?= qty($z['sold']) ?>"><i style="height:<?= $z['rate'] !== null ? max(4, round(100 * $z['rate'] / $maxS)) : 4 ?>%"></i><b><?= $z['rate'] !== null ? e(number_format($z['rate'], 0)) . '%' : qty($z['q']) ?></b><small><?= e($z['size']) ?></small></span>
    <?php endforeach; ?></div>
  </section>
  <?php endif; ?>
</div>
