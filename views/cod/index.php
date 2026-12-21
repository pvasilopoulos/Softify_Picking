<?php
/**
 * Αντικαταβολές: εκκρεμή ποσά ανά μεταφορέα, διαφορές, εισαγωγές αρχείων απόδοσης.
 * @var array $f @var array $aging @var list<array> $paid @var list<array> $paidBy @var array $paidDays @var list<array> $diffRows @var array $allCarriers
 * @var string $tab @var ?string $carrier @var list<array> $summary @var list<array> $pending @var list<array> $diffs @var list<array> $imports @var array $cfg @var array $carriers
 */
use App\Carriers\Carriers;
use App\Controllers\CodController;
use App\Services\CodRecon;
use App\Services\CodReport;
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

  <?php
  $qs = static fn(array $over = []) => '/cod?' . CodReport::query($f, $over);
  // Ταξινόμηση με κλικ στον τίτλο της στήλης (δεύτερο κλικ: αντίστροφα)
  $th = static function (string $key, string $label, string $cls = '') use ($f, $qs): string {
      $on = $f['sort'] === $key;
      $next = $on && $f['dir'] === 'desc' ? $key : '-' . $key;
      return '<th class="' . $cls . ' srt' . ($on ? ' on' : '') . '"><a href="' . e($qs(['sort' => $next])) . '">' . e($label) . ($on ? ($f['dir'] === 'desc' ? ' ↓' : ' ↑') : '') . '</a></th>';
  };
  $nAct = CodReport::active($f);
  ?>
  <section class="card cod-rep">
    <div class="tabs in-card">
      <?php foreach (CodController::TABS as $k => $l): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="/cod?tab=<?= $k ?>"><?= e($l) ?><?php if ($k === 'diffs' && $diffs): ?><span class="cnt"><?= count($diffs) ?></span><?php endif; ?></a><?php endforeach; ?>
      <span class="grow"></span>
      <a class="btn sm" href="/cod/export?<?= e(CodReport::query($f)) ?>" title="Εξαγωγή όσων φαίνονται, με τα ίδια φίλτρα"><?= icon('download', 15) ?> CSV</a>
    </div>

    <!-- Φίλτρα: ισχύουν για την καρτέλα, μένουν στη διεύθυνση της σελίδας (μπορείτε να τη στείλετε) -->
    <form class="cod-filt" method="get" action="/cod">
      <input type="hidden" name="tab" value="<?= e($tab) ?>">
      <?php if ($f['sort']): ?><input type="hidden" name="sort" value="<?= e(($f['dir'] === 'desc' ? '-' : '') . $f['sort']) ?>"><?php endif; ?>
      <div class="cod-chips">
        <span class="cod-fl"><?= $tab === 'paid' ? 'Απόδοση' : ($tab === 'pending' ? 'Αποστολή' : 'Εισαγωγή') ?></span>
        <?php foreach (CodReport::PRESETS as $k => $l): ?><a class="pchip <?= $f['p'] === (string) $k ? 'on' : '' ?>" href="<?= e($qs(['p' => $k, 'from' => null, 'to' => null])) ?>"><?= e($l) ?></a><?php endforeach; ?>
      </div>
      <div class="cod-fields">
        <label class="f cod-q"><span>Αναζήτηση</span><input class="input" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="<?= $tab === 'imports' ? 'όνομα αρχείου' : 'voucher, παραγγελία, πελάτης' ?>"></label>
        <label class="f"><span>Μεταφορέας</span><select class="select" name="carrier"><option value="">Όλοι</option><?php foreach ($allCarriers as $c => $n): ?><option value="<?= e($c) ?>" <?= $f['carrier'] === $c ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></label>
        <label class="f cod-d"><span>Από</span><input class="input" type="date" name="from" value="<?= e((string) $f['from']) ?>"></label>
        <label class="f cod-d"><span>Έως</span><input class="input" type="date" name="to" value="<?= e((string) $f['to']) ?>"></label>
        <label class="f cod-n"><span>Ποσό από</span><input class="input num" name="min" inputmode="decimal" value="<?= $f['min'] !== null ? e(number_format($f['min'], 2, ',', '')) : '' ?>" placeholder="0,00"></label>
        <label class="f cod-n"><span>έως</span><input class="input num" name="max" inputmode="decimal" value="<?= $f['max'] !== null ? e(number_format($f['max'], 2, ',', '')) : '' ?>" placeholder="∞"></label>
        <?php if (isset(CodReport::STATES[$tab])): ?>
        <label class="f"><span>Κατάσταση</span><select class="select" name="state"><?php foreach (CodReport::STATES[$tab] as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['state'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <?php endif; ?>
        <?php if ($tab === 'diffs'): ?>
        <label class="f"><span>Αποτέλεσμα</span><select class="select" name="result"><option value="">Όλα</option><?php foreach (CodRecon::RESULTS as $k => [$l]): if (in_array($k, ['ok', 'fixed'], true)) { continue; } ?><option value="<?= e($k) ?>" <?= $f['result'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <?php endif; ?>
        <?php if ($f['age']): ?><input type="hidden" name="age" value="<?= e($f['age']) ?>"><?php endif; ?>
        <div class="cod-fbtn"><button class="btn primary"><?= icon('search', 15) ?> Εφαρμογή</button>
          <?php if ($nAct): ?><a class="btn ghost" href="/cod?tab=<?= e($tab) ?>">Καθαρισμός <span class="cnt"><?= $nAct ?></span></a><?php endif; ?></div>
      </div>
    </form>

    <?php if ($tab === 'pending'): ?>
      <?php $agTot = array_sum(array_column($aging, 'amount')); ?>
      <?php if ($agTot > 0): ?>
      <div class="cod-aging">
        <div class="cod-ag-h"><b>Ηλικία οφειλών</b> <span class="muted">από την παράδοση (ή την αποστολή) · κλικ για φίλτρο</span><?php if ($f['age']): ?> <a class="chip on" href="<?= e($qs(['age' => null])) ?>"><?= e(CodReport::AGES[$f['age']][2]) ?> ✕</a><?php endif; ?></div>
        <div class="cod-ag-bar"><?php $i = 0; foreach ($aging as $k => $a): $i++; if ($a['amount'] <= 0) { continue; } ?><a class="ag<?= $i ?><?= $f['age'] === $k ? ' on' : '' ?>" style="flex:<?= round($a['amount'] / $agTot * 1000) ?>" href="<?= e($qs(['age' => $f['age'] === $k ? null : $k])) ?>" title="<?= e($a['label'] . ': ' . money($a['amount']) . ' · ' . $a['n'] . ' αποστολές') ?>"></a><?php endforeach; ?></div>
        <div class="cod-ag-leg"><?php $i = 0; foreach ($aging as $k => $a): $i++; ?><a class="<?= $f['age'] === $k ? 'on' : '' ?>" href="<?= e($qs(['age' => $f['age'] === $k ? null : $k])) ?>"><i class="ag<?= $i ?>"></i><span><?= e($a['label']) ?></span><b class="num"><?= money($a['amount']) ?></b><small><?= (int) $a['n'] ?></small></a><?php endforeach; ?></div>
      </div>
      <?php endif; ?>
      <?php if (!$pending): ?><div class="empty"><?= $nAct ? 'Καμία εκκρεμής αντικαταβολή με αυτά τα φίλτρα.' : 'Όλες οι αντικαταβολές έχουν αποδοθεί. 👍' ?></div><?php else: ?>
      <?php $sum = array_sum(array_map(static fn($r) => (float) $r['cod'], $pending)); $late = array_filter($pending, static fn($r) => $r['late']); ?>
      <div class="cod-sum"><span><b class="num"><?= count($pending) ?></b> αποστολές</span><span>σύνολο <b class="num"><?= money($sum) ?></b></span>
        <span>μέσος όρος <b class="num"><?= money($sum / count($pending)) ?></b></span><?php if ($late): ?><span class="bad-t"><b class="num"><?= count($late) ?></b> σε καθυστέρηση · <b class="num"><?= money(array_sum(array_map(static fn($r) => (float) $r['cod'], $late))) ?></b></span><?php endif; ?></div>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Voucher</th><th>Παραγγελία · πελάτης</th><?= $th('carrier', 'Μεταφορέας') ?><?= $th('cod', 'Ποσό', 'r') ?><?= $th('created', 'Αποστολή') ?><?= $th('delivered', 'Παράδοση') ?><?= $th('age', 'Ημέρες', 'r') ?></tr></thead>
        <tbody><?php foreach ($pending as $r): ?>
          <tr class="<?= $r['late'] ? 'cod-late' : '' ?>"><td class="nowrap"><b class="mono"<?= cp_attr($r['number'], 'Voucher') ?>><?= e($r['number']) ?></b><?= $r['source'] === 'test' ? ' <span class="badge">test</span>' : '' ?></td>
            <td><b><?= e($r['fincode']) ?></b> · <?= e($r['customer_name']) ?></td>
            <td class="nowrap"><span class="sh-car" style="--c:<?= e(Carriers::color($r['carrier'])) ?>"></span><?= e(Carriers::name($r['carrier'])) ?></td>
            <td class="r num"><b><?= money($r['cod']) ?></b></td>
            <td class="nowrap muted"><?= e(dt($r['created_at'], 'd/m/Y')) ?></td>
            <td class="nowrap"><?= $r['delivered_at'] ? e(dt($r['delivered_at'], 'd/m/Y')) : '<span class="badge ' . (Tracking::tone($r['track_status']) === 'muted' ? '' : Tracking::tone($r['track_status'])) . '">' . e(Tracking::label($r['track_status'])) . '</span>' ?></td>
            <td class="r num"><?= (int) $r['age'] ?><?= $r['late'] ? ' <span class="badge bad">καθυστέρηση</span>' : '' ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><td colspan="3"><b><?= count($pending) ?></b> αποστολές</td><td class="r num"><b><?= money($sum) ?></b></td><td colspan="3"></td></tr></tfoot></table></div>
      <?php endif; ?>

    <?php elseif ($tab === 'paid'): ?>
      <?php if (!$paid): ?><div class="empty"><?= $nAct ? 'Καμία απόδοση με αυτά τα φίλτρα.' : 'Καμία απόδοση στο διάστημα.' ?></div><?php else: ?>
      <?php
        $sCod = array_sum(array_map(static fn($r) => (float) $r['cod'], $paid));
        $sPaid = array_sum(array_map(static fn($r) => (float) $r['cod_paid'], $paid));
        $days = array_values(array_filter(array_column($paid, 'days'), static fn($d) => $d !== null));
        $nDiff = count(array_filter($paid, static fn($r) => abs($r['delta']) >= 0.01));
        $mx = $paidDays ? max($paidDays) : 0;
      ?>
      <div class="kpis kpis-ic cod-pk">
        <div class="kpi"><span class="kpi-ic"><?= icon('euro', 18) ?></span><div><small>Αποδόθηκαν</small><b class="num"><?= money($sPaid) ?></b><small class="al-kpi-sub"><?= count($paid) ?> αποστολές</small></div></div>
        <div class="kpi <?= abs($sPaid - $sCod) >= 0.01 ? 'warn' : '' ?>"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Διαφορά από τα αναμενόμενα</small><b class="num"><?= ($sPaid - $sCod > 0 ? '+' : '') . money($sPaid - $sCod) ?></b><small class="al-kpi-sub"><?= $nDiff ?> αποστολές με διαφορά</small></div></div>
        <div class="kpi"><span class="kpi-ic"><?= icon('clock', 18) ?></span><div><small>Μέσος χρόνος πληρωμής</small><b class="num"><?= $days ? number_format(array_sum($days) / count($days), 1, ',', '') . ' ημ.' : '—' ?></b><small class="al-kpi-sub">από την παράδοση · μέγιστο <?= $days ? max($days) : '—' ?> ημ.</small></div></div>
      </div>
      <?php if (count($paidDays) > 1): $every = max(1, (int) ceil(count($paidDays) / 15)); $ci = 0; ?>
      <div class="cod-sec"><?= icon('activity', 14) ?> Αποδόσεις ανά ημέρα <span class="muted">· κλικ σε μια ημέρα για φίλτρο</span></div>
      <div class="cod-chart">
        <?php foreach ($paidDays as $d => $v): $ci++; ?><a class="cod-col<?= $v > 0 ? '' : ' zero' ?>" href="<?= e($qs(['from' => $d, 'to' => $d, 'p' => null])) ?>" title="<?= e(dt($d, 'd/m/Y') . ': ' . money($v)) ?>"><i style="height:<?= $mx > 0 && $v > 0 ? max(3, round($v / $mx * 100)) : 0 ?>%"></i><small><?= ($ci - 1) % $every === 0 ? e(dt($d, 'd/m')) : '&nbsp;' ?></small></a><?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="cod-sec"><?= icon('truck', 14) ?> Ανά μεταφορέα</div>
      <div class="tbl-wrap"><table class="tbl compact cod-by">
        <thead><tr><th>Μεταφορέας</th><th class="r">Αποστολές</th><th class="r">Αναμένονταν</th><th class="r">Αποδόθηκαν</th><th class="r">Διαφορά</th><th class="r">Μέσος χρόνος</th><th class="r">Μέγιστος</th></tr></thead>
        <tbody><?php foreach ($paidBy as $c): ?>
          <tr><td><a href="<?= e($qs(['carrier' => $c['carrier']])) ?>"><span class="sh-car" style="--c:<?= e(Carriers::color($c['carrier'])) ?>"></span><b><?= e(Carriers::name($c['carrier'])) ?></b></a></td>
            <td class="r num"><?= (int) $c['n'] ?></td><td class="r num"><?= money($c['cod']) ?></td><td class="r num"><b><?= money($c['paid']) ?></b></td>
            <td class="r num <?= $c['delta'] < -0.005 ? 'bad-t' : '' ?>"><?= abs($c['delta']) >= 0.01 ? ($c['delta'] > 0 ? '+' : '') . money($c['delta']) . ' <small>(' . (int) $c['diffs'] . ')</small>' : '—' ?></td>
            <td class="r num"><?= $c['avg_days'] !== null ? number_format($c['avg_days'], 1, ',', '') . ' ημ.' : '—' ?></td><td class="r num"><?= $c['max_days'] !== null ? (int) $c['max_days'] . ' ημ.' : '—' ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <div class="cod-sec"><?= icon('orders', 14) ?> Αποστολές <span class="muted">· κλικ στους τίτλους για ταξινόμηση</span></div>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Voucher</th><th>Παραγγελία · πελάτης</th><?= $th('carrier', 'Μεταφορέας') ?><?= $th('cod', 'Αντικαταβολή', 'r') ?><th class="r">Αποδόθηκαν</th><?= $th('delta', 'Διαφορά', 'r') ?><th>Παράδοση</th><?= $th('paid_on', 'Απόδοση') ?><?= $th('days', 'Ημέρες', 'r') ?></tr></thead>
        <tbody><?php foreach ($paid as $r): ?>
          <tr><td class="nowrap"><b class="mono"<?= cp_attr($r['number'], 'Voucher') ?>><?= e($r['number']) ?></b></td>
            <td><b><?= e($r['fincode']) ?></b> · <?= e($r['customer_name']) ?></td>
            <td class="nowrap"><span class="sh-car" style="--c:<?= e(Carriers::color($r['carrier'])) ?>"></span><?= e(Carriers::name($r['carrier'])) ?></td>
            <td class="r num"><?= money($r['cod']) ?></td><td class="r num"><b><?= money($r['cod_paid']) ?></b></td>
            <td class="r num <?= $r['delta'] < -0.005 ? 'bad-t' : '' ?>"><?= abs($r['delta']) >= 0.01 ? ($r['delta'] > 0 ? '+' : '') . money($r['delta']) : '—' ?></td>
            <td class="nowrap muted"><?= $r['delivered_at'] ? e(dt($r['delivered_at'], 'd/m/Y')) : '—' ?></td>
            <td class="nowrap"><?= $r['cod_paid_on'] ? e(dt($r['cod_paid_on'], 'd/m/Y')) : '—' ?><?= $r['cod_import'] ? ' <a class="muted" href="/cod/imports/' . (int) $r['cod_import'] . '">#' . (int) $r['cod_import'] . '</a>' : '' ?></td>
            <td class="r num"><?= $r['days'] ?? '—' ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><td colspan="3"><b><?= count($paid) ?></b> αποστολές</td><td class="r num"><?= money($sCod) ?></td><td class="r num"><b><?= money($sPaid) ?></b></td><td class="r num"><?= abs($sPaid - $sCod) >= 0.01 ? money($sPaid - $sCod) : '—' ?></td><td colspan="3"></td></tr></tfoot></table></div>
      <?php endif; ?>

    <?php elseif ($tab === 'diffs'): ?>
      <?php if (!$diffRows): ?><div class="empty"><?= $nAct ? 'Καμία διαφορά με αυτά τα φίλτρα.' : 'Καμία διαφορά προς έλεγχο.' ?></div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Voucher</th><th>Παραγγελία</th><th>Αποτέλεσμα</th><th class="r">Αποδόθηκαν</th><th class="r">Αναμένονταν</th><th class="r">Διαφορά</th><th>Αρχείο</th><th></th></tr></thead>
        <tbody><?php foreach ($diffRows as $d): [$rl, $rt] = CodRecon::RESULTS[$d['result']]; $delta = $d['delta']; ?>
          <tr data-l="<?= (int) $d['id'] ?>"><td class="nowrap"><b class="mono"<?= cp_attr($d['number'], 'Voucher') ?>><?= e($d['number']) ?></b></td>
            <td><?= $d['fincode'] ? '<b>' . e($d['fincode']) . '</b> · ' . e($d['customer_name']) : '<span class="muted">—</span>' ?></td>
            <td><span class="badge <?= $rt ?>"><?= e($rl) ?></span></td>
            <td class="r num"><?= money($d['amount']) ?></td><td class="r num"><?= $d['expected'] !== null ? money($d['expected']) : '—' ?></td>
            <td class="r num <?= $delta < 0 ? 'bad-t' : '' ?>"><?= $d['result'] === 'dup' ? '—' : ($delta > 0 ? '+' : '') . money($delta) ?></td>
            <td class="muted"><a href="/cod/imports/<?= (int) $d['import_id'] ?>"><?= e($d['carrier'] ? Carriers::name($d['carrier']) : '') ?> · <?= e(dt($d['imported_at'], 'd/m')) ?></a></td>
            <td class="r"><button type="button" class="btn sm" data-cod-fix><?= icon('check', 15) ?> Τακτοποίηση</button></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><td colspan="3"><b><?= count($diffRows) ?></b> γραμμές</td><td class="r num"><?= money(array_sum(array_map(static fn($d) => (float) $d['amount'], $diffRows))) ?></td><td></td>
          <td class="r num"><b><?= money(array_sum(array_column($diffRows, 'delta'))) ?></b></td><td colspan="2"></td></tr></tfoot></table></div>
      <?php endif; ?>

    <?php else: ?>
      <?php if (!$imports): ?><div class="empty"><?= $nAct ? 'Καμία εισαγωγή με αυτά τα φίλτρα.' : 'Δεν έχει γίνει καμία εισαγωγή.' ?></div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>#</th><th>Ημερομηνία</th><th>Μεταφορέας</th><th>Αρχείο</th><th class="r">Γραμμές</th><th class="r">Συμφωνούν</th><th class="r">Σύνολο</th><th class="r">Διαφορά</th><th>Από</th></tr></thead>
        <tbody><?php foreach ($imports as $i): ?>
          <tr><td><a href="/cod/imports/<?= (int) $i['id'] ?>"><b>#<?= (int) $i['id'] ?></b></a></td><td class="nowrap"><?= e(dt($i['created_at'], 'd/m/Y H:i')) ?></td>
            <td><?= e($i['carrier'] ? Carriers::name($i['carrier']) : '—') ?></td><td class="muted"><?= e($i['filename']) ?></td>
            <td class="r num"><?= (int) $i['n_lines'] ?></td><td class="r num"><?= (int) $i['n_ok'] ?></td><td class="r num"><b><?= money($i['total']) ?></b></td>
            <td class="r num <?= (float) $i['diff'] < 0 ? 'bad-t' : '' ?>"><?= abs((float) $i['diff']) >= 0.01 ? money($i['diff']) : '—' ?></td><td class="muted"><?= e($i['user_name']) ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><td colspan="4"><b><?= count($imports) ?></b> εισαγωγές</td><td class="r num"><?= array_sum(array_map('intval', array_column($imports, 'n_lines'))) ?></td><td class="r num"><?= array_sum(array_map('intval', array_column($imports, 'n_ok'))) ?></td>
          <td class="r num"><b><?= money(array_sum(array_map('floatval', array_column($imports, 'total')))) ?></b></td><td class="r num"><?= money(array_sum(array_map('floatval', array_column($imports, 'diff')))) ?></td><td></td></tr></tfoot></table></div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?= partial('cod/_fix') ?>
