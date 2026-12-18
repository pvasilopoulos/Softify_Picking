<?php
/** @var array $plan @var array $items @var array $kpi */
$rule = $plan['rule'];
$orderLabel = \App\Services\Fifo::ORDERS[$rule['order']];
$avLabel = ['full' => ['ok', 'Πλήρης'], 'partial' => ['warn', 'Μερική'], 'none' => ['bad', 'Καμία']];
?>
<div class="topbar"><div><h1>Ανάλυση αποθέματος</h1><div class="sub">Πώς υπολογίστηκε ποιες παραγγελίες εκτελούνται — με τον τρέχοντα κανόνα</div></div>
  <div class="grow"></div><?php if (can('settings.manage')): ?><a class="btn" href="/settings#stock"><?= icon('settings', 16) ?> Κανόνας</a><?php endif; ?></div>
<div class="content">
  <section class="card">
    <div class="card-h"><?= icon('zap') ?> Ο κανόνας που ισχύει τώρα</div>
    <div class="rule-chips">
      <span><small>Σειρά κατανομής</small><b><?= e($orderLabel) ?></b></span>
      <span><small>Απόθεμα ασφαλείας</small><b><?= (int) $rule['reserve'] ?> τεμ. / είδος</b></span>
      <span><small>Όλα ή τίποτα</small><b><?= $rule['all_or_nothing'] ? 'Ναι' : 'Όχι' ?></b></span>
      <span><small>Δέσμευση στην Εκτέλεση</small><b><?= e(\App\Services\Execute::RESERVE[$reserveMode]) ?></b></span>
      <span><small>Μετασχηματισμός</small><b><?= $convertMode === 'batch' ? 'Στο τέλος του batch' : 'Αμέσως' ?></b></span>
    </div>
    <ol class="algo">
      <li><b>Διαθέσιμο είδους</b> = απόθεμα SoftOne (τελευταίος συγχρονισμός) − απόθεμα ασφαλείας (<?= (int) $rule['reserve'] ?>). Ό,τι εκτελέστηκε ήδη στο SoftOne έχει αφαιρεθεί από το απόθεμα του SoftOne.</li>
      <li><b>Σειρά παραγγελιών:</b> πρώτα <?= $rule['strict'] ? 'όσες έχουν ήδη <b>συσκευαστεί</b> (αυστηρή δέσμευση — μια παραγγελία δεν προηγείται επειδή μπήκε σε batch)' : 'όσες είναι ήδη <b>σε batch</b>' ?>, μετά οι υπόλοιπες κατά «<?= e($orderLabel) ?>» και ημερομηνία παραγγελίας.</li>
      <li><b>Κατανομή:</b> για κάθε παραγγελία με τη σειρά, κάθε γραμμή παίρνει min(ζητούμενα, ό,τι έχει μείνει από το είδος)· το υπόλοιπο μειώνεται για τις επόμενες.</li>
      <li><b>Αποτέλεσμα:</b> Πλήρης = όλες οι γραμμές καλύπτονται · Μερική = κάποιες · Καμία = καμία.<?= $rule['all_or_nothing'] ? ' <b>Όλα ή τίποτα:</b> μια ανοιχτή παραγγελία που δεν καλύπτεται πλήρως <b>επιστρέφει</b> ό,τι πήρε, ώστε να το πάρουν οι επόμενες.' : '' ?></li>
      <li><b>Στην Εκτέλεση:</b> <?= ['none' => 'εκτελείται η ποσότητα που μαζεύτηκε, ανεξάρτητα από το απόθεμα.', 'lines' => 'εκτελούνται μόνο οι ποσότητες που κατανεμήθηκαν (στήλη «Πήρε»)· τα υπόλοιπα μένουν ανοιχτά στην παραγγελία του SoftOne.', 'strict' => 'μια παραγγελία με είδος που δεν της κατανεμήθηκε πλήρως <b>δεν εκτελείται</b> — η δέσμευση μένει στην προηγούμενη παραγγελία.'][$reserveMode] ?></li>
      <li>Ο υπολογισμός ξαναγίνεται σε κάθε συγχρονισμό, όταν δημιουργείται/αποδεσμεύεται batch και όταν αλλάζει ο κανόνας.</li>
    </ol>
  </section>

  <div class="kpis">
    <div class="kpi"><small>Παραγγελίες</small><b><?= $kpi['orders'] ?></b></div>
    <div class="kpi ok"><small>Πλήρης κάλυψη</small><b><?= $kpi['full'] ?></b></div>
    <div class="kpi warn"><small>Μερική</small><b><?= $kpi['partial'] ?></b></div>
    <div class="kpi bad"><small>Καμία</small><b><?= $kpi['none'] ?></b></div>
    <div class="kpi"><small>Είδη σε ζήτηση</small><b><?= $kpi['items'] ?></b></div>
    <div class="kpi bad"><small>Είδη με έλλειψη</small><b><?= $kpi['short'] ?></b></div>
  </div>

  <section class="card">
    <div class="card-h"><?= icon('orders') ?> Σειρά κατανομής παραγγελιών</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>#</th><th>Παραγγελία</th><th>Κατάσταση</th><th>Ημερομηνία</th><th>Πελάτης</th><th class="r">Ζητά</th><th class="r">Πήρε</th><th>Διαθεσιμότητα</th></tr></thead>
      <tbody>
      <?php foreach ($plan['orders'] as $o): [$c, $l] = $avLabel[$o['av']]; ?>
        <tr><td class="muted"><?= $o['step'] ?></td><td><b><?= e($o['fincode']) ?></b><?= $o['priority'] ? ' <span class="badge bad">Επείγον</span>' : '' ?></td>
          <td><?= $o['packed_at'] ? '<span class="badge info">Συσκευάστηκε</span>' : ($o['status'] === 'batched' ? '<span class="badge">Σε batch</span>' : '<span class="muted">Εκκρεμής</span>') ?></td>
          <td class="muted"><?= e(dt($o['trndate'])) ?></td><td><?= e($o['customer_name']) ?></td>
          <td class="r"><?= qty($o['need']) ?></td><td class="r"><b><?= qty($o['got']) ?></b></td>
          <td><span class="badge <?= $c ?>"><?= $l ?></span><?= $o['released'] ? ' <small class="muted">επέστρεψε το απόθεμα (όλα ή τίποτα)</small>' : '' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('box') ?> Ανά είδος — ποια παραγγελία πήρε τι
      <div class="grow"></div>
      <form method="get" class="inline-search"><input class="input sm" name="q" value="<?= e($q) ?>" placeholder="Κωδικός ή περιγραφή"></form></div>
    <div class="tbl-wrap"><table class="tbl stock-tbl">
      <thead><tr><th>Είδος</th><th class="r">Απόθεμα</th><th class="r">Διαθέσιμο</th><th class="r">Ζήτηση</th><th class="r">Κατανεμήθηκαν</th><th class="r">Έλλειψη</th><th>Κατανομή με τη σειρά</th></tr></thead>
      <tbody>
      <?php foreach ($items as $i): ?>
        <tr class="<?= $i['short'] > 0 ? 'short' : '' ?>">
          <td><div class="stk-item"><?php $iu = \App\Services\ItemImages::url($i); ?><span class="mini-th" title="<?= e($i['name']) ?>"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><div><b><?= e($i['name']) ?></b><small class="muted mono"><?= e($i['code']) ?><?= $i['bin'] ? ' · ' . e($i['bin']) : '' ?></small></div></div></td>
          <td class="r"><?= qty($i['stock']) ?></td><td class="r"><?= qty($i['start']) ?></td><td class="r"><?= qty($i['need']) ?></td>
          <td class="r"><b><?= qty($i['got']) ?></b></td><td class="r"><?= $i['short'] > 0 ? '<b class="bad-t">' . qty($i['short']) . '</b>' : '—' ?></td>
          <td><div class="flow">
            <?php foreach ($i['trace'] as $t): $cls = $t['got'] >= $t['need'] ? 'ok' : ($t['got'] > 0 ? 'warn' : 'bad'); ?>
              <span class="fl <?= $cls ?>" title="Πριν: <?= qty($t['before']) ?> διαθέσιμα"><b><?= e($t['fincode']) ?></b><?= $t['packed'] ? ' 📦' : ($t['status'] === 'batched' ? ' ▣' : '') ?> <?= qty($t['got']) ?>/<?= qty($t['need']) ?><?= $t['released'] ? ' ↩' : '' ?></span>
            <?php endforeach; ?>
          </div></td></tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="7" class="muted">Δεν υπάρχουν εκκρεμείς γραμμές.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <div class="f-hint">Σε κάθε είδος οι παραγγελίες εμφανίζονται με τη σειρά που πήραν απόθεμα: <b>πήρε/ζητούσε</b>. 📦 = συσκευάστηκε, ▣ = σε batch, ↩ = επέστρεψε το απόθεμα (όλα ή τίποτα). Περάστε το ποντίκι για το διαθέσιμο πριν από κάθε παραγγελία.</div>
  </section>
</div>
