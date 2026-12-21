<?php
/**
 * Αντικαταβολές: εκκρεμή ποσά ανά μεταφορέα, διαφορές, εισαγωγές αρχείων απόδοσης.
 * @var string $tab @var ?string $carrier @var list<array> $summary @var list<array> $pending @var list<array> $diffs @var list<array> $imports @var array $cfg @var array $carriers
 */
use App\Carriers\Carriers;
use App\Controllers\CodController;
use App\Services\CodRecon;
use App\Services\Tracking;

$tot = ['n' => 0, 'amount' => 0.0, 'late' => 0, 'late_amount' => 0.0];
foreach ($summary as $s) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $s[$k];
    }
}
$diffAmt = array_sum(array_map(static fn($d) => (float) $d['amount'] - (float) ($d['expected'] ?? 0), array_filter($diffs, static fn($d) => $d['result'] !== 'dup')));
?>
<div class="topbar">
  <div><h1>Αντικαταβολές</h1><div class="sub">Τι οφείλουν οι μεταφορείς και τι απέδωσαν · καθυστέρηση μετά από <?= (int) $cfg['days'] ?> ημέρες από την παράδοση</div></div>
  <div class="grow"></div>
  <a class="btn" href="/cod/export<?= $carrier ? '?carrier=' . e(rawurlencode($carrier)) : '' ?>"><?= icon('download', 16) ?><span class="hide-m"> Εκκρεμείς CSV</span></a>
</div>
<div class="content cod">
  <?= partial('partials/flashes') ?>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('euro', 18) ?></span><div><small>Δεν έχουν αποδοθεί</small><b class="num"><?= money($tot['amount']) ?></b><small class="al-kpi-sub"><?= (int) $tot['n'] ?> αποστολές</small></div></div>
    <div class="kpi <?= $tot['late'] ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('clock', 18) ?></span><div><small>Σε καθυστέρηση</small><b class="num"><?= money($tot['late_amount']) ?></b><small class="al-kpi-sub"><?= (int) $tot['late'] ?> αποστολές</small></div></div>
    <a class="kpi <?= $diffs ? 'warn' : '' ?>" href="/cod?tab=diffs"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Διαφορές προς έλεγχο</small><b class="num"><?= count($diffs) ?></b><small class="al-kpi-sub"><?= $diffs ? 'καθαρή διαφορά ' . money($diffAmt) : 'καμία' ?></small></div></a>
  </div>

  <div class="cod-top">
    <section class="card">
      <div class="card-h"><?= icon('upload', 16) ?> Εισαγωγή αρχείου απόδοσης</div>
      <form class="cod-up" method="post" action="/cod/upload" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <label class="f"><span>Μεταφορέας</span><select class="select" name="carrier"><option value="">— επιλέξτε —</option><?php foreach ($carriers as $c => $n): ?><option value="<?= e($c) ?>"><?= e($n) ?></option><?php endforeach; ?></select></label>
        <label class="f"><span>Αρχείο (.xlsx ή .csv)</span><input class="input" type="file" name="file" accept=".csv,.txt,.xlsx" required></label>
        <button class="btn primary"><?= icon('arrow-r', 16) ?> Συνέχεια</button>
      </form>
      <p class="muted cod-hint">Το αρχείο που στέλνει ο μεταφορέας με την πληρωμή. Η εφαρμογή βρίσκει μόνη της τις στήλες με τον αριθμό voucher και το ποσό, και σας δείχνει το αποτέλεσμα πριν καταχωρηθεί.</p>
    </section>
    <section class="card">
      <div class="card-h"><?= icon('truck', 16) ?> Ανά μεταφορέα</div>
      <?php if (!$summary): ?><div class="empty">Δεν υπάρχουν εκκρεμείς αντικαταβολές.</div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Μεταφορέας</th><th class="r">Εκκρεμούν</th><th class="r">Ποσό</th><th class="r">Καθυστέρηση</th><th class="r">Διαφορές</th></tr></thead>
        <tbody><?php foreach ($summary as $s): ?>
          <tr><td><a href="/cod?carrier=<?= e(rawurlencode((string) $s['carrier'])) ?>"><span class="sh-car" style="--c:<?= e(Carriers::color($s['carrier'])) ?>"></span><b><?= e($s['carrier'] ? Carriers::name($s['carrier']) : 'Χωρίς μεταφορέα') ?></b></a></td>
            <td class="r num"><?= (int) $s['n'] ?: '—' ?></td><td class="r num"><b><?= $s['amount'] > 0 ? money($s['amount']) : '—' ?></b></td>
            <td class="r num <?= $s['late'] ? 'bad-t' : '' ?>"><?= $s['late'] ? money($s['late_amount']) . ' <small>(' . (int) $s['late'] . ')</small>' : '—' ?></td>
            <td class="r num"><?= !empty($s['diffs']) ? '<a href="/cod?tab=diffs">' . (int) $s['diffs'] . '</a>' : '—' ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
    </section>
  </div>

  <section class="card">
    <div class="tabs in-card">
      <?php foreach (CodController::TABS as $k => $l): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="/cod?tab=<?= $k ?>"><?= e($l) ?><?php if ($k === 'diffs' && $diffs): ?><span class="cnt"><?= count($diffs) ?></span><?php endif; ?></a><?php endforeach; ?>
      <?php if ($carrier && $tab === 'pending'): ?><span class="grow"></span><a class="chip on" href="/cod"><?= e(Carriers::name($carrier)) ?> ✕</a><?php endif; ?>
    </div>

    <?php if ($tab === 'pending'): ?>
      <?php if (!$pending): ?><div class="empty">Όλες οι αντικαταβολές έχουν αποδοθεί. 👍</div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Voucher</th><th>Παραγγελία · πελάτης</th><th>Μεταφορέας</th><th class="r">Ποσό</th><th>Αποστολή</th><th>Παράδοση</th><th class="r">Ημέρες</th></tr></thead>
        <tbody><?php foreach ($pending as $r): ?>
          <tr class="<?= $r['late'] ? 'cod-late' : '' ?>"><td class="nowrap"><b class="mono"><?= e($r['number']) ?></b><?= $r['source'] === 'test' ? ' <span class="badge">test</span>' : '' ?></td>
            <td><b><?= e($r['fincode']) ?></b> · <?= e($r['customer_name']) ?></td>
            <td class="nowrap"><?= e(Carriers::name($r['carrier'])) ?></td>
            <td class="r num"><b><?= money($r['cod']) ?></b></td>
            <td class="nowrap muted"><?= e(dt($r['created_at'], 'd/m/Y')) ?></td>
            <td class="nowrap"><?= $r['delivered_at'] ? e(dt($r['delivered_at'], 'd/m/Y')) : '<span class="badge ' . (Tracking::tone($r['track_status']) === 'muted' ? '' : Tracking::tone($r['track_status'])) . '">' . e(Tracking::label($r['track_status'])) . '</span>' ?></td>
            <td class="r num"><?= (int) $r['age'] ?><?= $r['late'] ? ' <span class="badge bad">καθυστέρηση</span>' : '' ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>

    <?php elseif ($tab === 'diffs'): ?>
      <?php if (!$diffs): ?><div class="empty">Καμία διαφορά προς έλεγχο.</div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Voucher</th><th>Παραγγελία</th><th>Αποτέλεσμα</th><th class="r">Αποδόθηκαν</th><th class="r">Αναμένονταν</th><th class="r">Διαφορά</th><th>Αρχείο</th><th></th></tr></thead>
        <tbody><?php foreach ($diffs as $d): [$rl, $rt] = CodRecon::RESULTS[$d['result']]; $delta = (float) $d['amount'] - (float) ($d['expected'] ?? 0); ?>
          <tr data-l="<?= (int) $d['id'] ?>"><td class="nowrap"><b class="mono"><?= e($d['number']) ?></b></td>
            <td><?= $d['fincode'] ? '<b>' . e($d['fincode']) . '</b> · ' . e($d['customer_name']) : '<span class="muted">—</span>' ?></td>
            <td><span class="badge <?= $rt ?>"><?= e($rl) ?></span></td>
            <td class="r num"><?= money($d['amount']) ?></td><td class="r num"><?= $d['expected'] !== null ? money($d['expected']) : '—' ?></td>
            <td class="r num <?= $delta < 0 ? 'bad-t' : '' ?>"><?= $d['result'] === 'dup' ? '—' : ($delta > 0 ? '+' : '') . money($delta) ?></td>
            <td class="muted"><a href="/cod/imports/<?= (int) $d['import_id'] ?>"><?= e($d['carrier'] ? Carriers::name($d['carrier']) : '') ?> · <?= e(dt($d['imported_at'], 'd/m')) ?></a></td>
            <td class="r"><button type="button" class="btn sm" data-cod-fix><?= icon('check', 15) ?> Τακτοποίηση</button></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>

    <?php else: ?>
      <?php if (!$imports): ?><div class="empty">Δεν έχει γίνει καμία εισαγωγή.</div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>#</th><th>Ημερομηνία</th><th>Μεταφορέας</th><th>Αρχείο</th><th class="r">Γραμμές</th><th class="r">Συμφωνούν</th><th class="r">Σύνολο</th><th class="r">Διαφορά</th><th>Από</th></tr></thead>
        <tbody><?php foreach ($imports as $i): ?>
          <tr><td><a href="/cod/imports/<?= (int) $i['id'] ?>"><b>#<?= (int) $i['id'] ?></b></a></td><td class="nowrap"><?= e(dt($i['created_at'], 'd/m/Y H:i')) ?></td>
            <td><?= e($i['carrier'] ? Carriers::name($i['carrier']) : '—') ?></td><td class="muted"><?= e($i['filename']) ?></td>
            <td class="r num"><?= (int) $i['n_lines'] ?></td><td class="r num"><?= (int) $i['n_ok'] ?></td><td class="r num"><b><?= money($i['total']) ?></b></td>
            <td class="r num <?= (float) $i['diff'] < 0 ? 'bad-t' : '' ?>"><?= abs((float) $i['diff']) >= 0.01 ? money($i['diff']) : '—' ?></td><td class="muted"><?= e($i['user_name']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?= partial('cod/_fix') ?>
