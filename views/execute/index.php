<?php
use App\Carriers\Carriers;

$stMeta = ['ready' => ['Έτοιμο για εκτέλεση', 'brand'], 'picking' => ['Σε συλλογή', 'warn'], 'error' => ['Σφάλμα SoftOne', 'bad'], 'done' => ['Ολοκληρώθηκε', 'ok']];
$cnt = ['all' => count($batches), 'ready' => 0, 'picking' => 0, 'error' => 0, 'done' => 0];
$users = $carrierSet = [];
foreach ($batches as $b) {
    $cnt[$b['state']]++;
    if ($b['user_name']) { $users[$b['user_name']] = true; }
    foreach ($b['carriers'] as $c => $n) { if ($c !== '') { $carrierSet[$c] = true; } }
}
ksort($users);
$open = array_filter($batches, static fn($b) => $b['state'] !== 'done');
$left = array_sum(array_map(static fn($b) => $b['n_total'] - $b['n_done'], $open));
$errs = array_sum(array_map(static fn($b) => $b['n_err'], $batches));
$ctag = static fn(string $c): string => $c === '' ? '<span class="ctag none"><i></i><span>Χωρίς μεταφορέα</span></span>'
    : '<span class="ctag"><i style="background:' . e(Carriers::color($c)) . '"></i><span>' . e(Carriers::name($c)) . '</span></span>';
?>
<div class="topbar"><div><h1>Εκτέλεση</h1><div class="sub">Συσκευασία, voucher, παραστατικό SoftOne και εκτύπωση ανά batch</div></div><div class="grow"></div>
  <?php if ($acsLive ?? false): ?><?php foreach ($pickupLists as $pl): ?><a class="btn" target="_blank" href="/carriers/acs/pickup-list/<?= e($pl) ?>"><?= icon('printer', 16) ?> Λίστα ACS <?= e($pl) ?></a><?php endforeach; ?><form method="post" action="/carriers/acs/pickup-list" target="_blank" onsubmit="return confirm('Έκδοση λίστας παραλαβής ACS για σήμερα; Μετά από αυτό τα voucher της ημέρας δεν διαγράφονται.')"><?= csrf_field() ?><button class="btn"><?= icon('truck', 16) ?> Λίστα παραλαβής ACS</button></form><?php endif; ?>
  <?php if ($genikiLive ?? false): ?><form method="post" action="/carriers/geniki/close" onsubmit="return confirm('Κλείσιμο των σημερινών αποστολών στη Γενική Ταχυδρομική; Μετά δεν ακυρώνονται.')"><?= csrf_field() ?><button class="btn"><?= icon('truck', 16) ?> Κλείσιμο ημέρας Γενικής</button></form><?php endif; ?>
  <a class="btn primary" href="/orders"><?= icon('batch', 16) ?> Νέο batch</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?= partial('partials/cutoffs') ?>
  <div class="kpis kpis-ic kpis-5">
    <div class="kpi"><span class="kpi-ic"><?= icon('play', 18) ?></span><div><small>Έτοιμα για εκτέλεση</small><b class="num"><?= $cnt['ready'] ?></b> <span class="muted num">/ <?= count($open) ?> batches</span></div></div>
    <div class="kpi <?= $left ? 'warn' : 'ok' ?>"><span class="kpi-ic"><?= icon('clock', 18) ?></span><div><small>Παραγγελίες που απομένουν</small><b class="num"><?= $left ?></b></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Εκτελέστηκαν σήμερα</small><b class="num"><?= (int) $stats['executed'] ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('truck', 18) ?></span><div><small>Vouchers σήμερα</small><b class="num"><?= (int) $stats['vouchers'] ?></b></div></div>
    <div class="kpi <?= $errs ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Σφάλματα SoftOne</small><b class="num"><?= $errs ?></b></div></div>
  </div>

  <?php
    $dTot = (int) $stats['executed'] + $left;
    $dPct = $dTot ? (int) floor(100 * $stats['executed'] / $dTot) : 0;
    $hrs = $day['first'] ? max(0.25, (time() - strtotime((string) $day['first'])) / 3600) : 0;
    $rate = $hrs && $stats['executed'] >= 2 ? $stats['executed'] / $hrs : 0;
    $ob = $day['outbox'];
  ?>
  <div class="card xday">
    <div class="xday-ring">
      <div class="pk-ring" style="--p:<?= $dPct ?>"><b class="num"><?= $dPct ?>%</b><small>της ημέρας</small></div>
      <div class="xday-t">
        <b>Σήμερα</b>
        <span><b class="num"><?= (int) $stats['executed'] ?></b> εκτελέστηκαν · <b class="num"><?= $left ?></b> απομένουν σε batches</span>
        <span class="muted"><?= qty($day['pieces']) ?> τεμάχια<?= $rate ? ' · ' . number_format($rate, 1, ',', '') . ' παραγγελίες/ώρα' . ($left ? ' · ~' . (int) ceil(60 * $left / $rate) . '′ για τις υπόλοιπες' : '') : '' ?></span>
      </div>
    </div>
    <div class="xday-col">
      <small>Vouchers ανά μεταφορέα</small>
      <div class="xday-carriers">
        <?php foreach ($day['carriers'] as $c): ?>
          <span class="xdc"><?= $ctag((string) $c['carrier']) ?><b class="num"><?= (int) $c['n'] ?></b><?php if ((int) $c['test']): ?><em title="Δοκιμαστικά vouchers">test <?= (int) $c['test'] ?></em><?php endif; ?><?php if ((float) $c['cod'] > 0 && \App\Services\ItemFields::money()): ?><em title="Αντικαταβολές"><?= money($c['cod']) ?></em><?php endif; ?></span>
        <?php endforeach; ?>
        <?php if (!$day['carriers']): ?><span class="muted">Κανένα voucher ακόμη σήμερα.</span><?php endif; ?>
      </div>
    </div>
    <div class="xday-col xday-checks">
      <small>Πριν το κλείσιμο της ημέρας</small>
      <a class="xchk <?= $day['packed_nov'] ? 'warn' : 'ok' ?>" href="#" data-bfilter-go="ready"><?= $day['packed_nov'] ? '⚠' : '✓' ?> <span><?= $day['packed_nov'] ? $day['packed_nov'] . ' συσκευασμένες χωρίς voucher' : 'Όλες οι συσκευασμένες έχουν voucher' ?></span></a>
      <a class="xchk <?= ($ob['failed'] ?? 0) + ($ob['uncertain'] ?? 0) ? 'bad' : (($ob['pending'] ?? 0) ? 'warn' : 'ok') ?>" href="/soft1"><?= ($ob['failed'] ?? 0) + ($ob['uncertain'] ?? 0) ? '✕' : (($ob['pending'] ?? 0) ? '⏳' : '✓') ?> <span><?= ($ob['failed'] ?? 0) + ($ob['uncertain'] ?? 0) ? (($ob['failed'] ?? 0) + ($ob['uncertain'] ?? 0)) . ' κινήσεις SoftOne με σφάλμα' : (($ob['pending'] ?? 0) ? (int) $ob['pending'] . ' κινήσεις SoftOne σε αναμονή' : 'Ουρά SoftOne καθαρή') ?></span></a>
      <a class="xchk <?= $errs ? 'bad' : 'ok' ?>" href="#" data-bfilter-go="error"><?= $errs ? '✕' : '✓' ?> <span><?= $errs ? $errs . ' παραγγελίες με σφάλμα σε batches' : 'Κανένα σφάλμα σε batches' ?></span></a>
    </div>
  </div>
  <script>
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-bfilter-go]'); if (!a) { return; }
    e.preventDefault();
    var b = document.querySelector('[data-bfilter="' + a.dataset.bfilterGo + '"]');
    if (b && !b.disabled) { b.click(); b.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
  });
  </script>
  <div class="card list-card" data-blist="exec">
    <div class="card-h"><?= icon('play', 16) ?><div class="h-t"><b>Batches</b><small>Πατήστε ένα batch για έλεγχο, voucher, παραστατικό και εκτύπωση</small></div><div class="grow"></div>
      <label class="fsel"><span>Σειρά</span><select data-bsort>
        <option value="-bid">Νεότερα πρώτα</option><option value="bid">Παλαιότερα πρώτα</option>
        <option value="left">Λιγότερα που απομένουν</option><option value="-left">Περισσότερα που απομένουν</option><option value="-pct">Πρόοδος ↓</option><option value="pct">Πρόοδος ↑</option>
      </select></label>
      <form method="get" class="fsel"><span>Περίοδος</span><select name="days" onchange="this.form.submit()">
        <?php foreach (\App\Services\UserStats::PERIODS as $d => $l): ?><option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>>Ανοιχτά + <?= mb_strtolower($l) ?></option><?php endforeach; ?>
      </select></form>
    </div>
    <?php if ($batches): ?>
    <div class="bl-tools">
      <div class="chips" role="tablist">
        <?php foreach (['all' => 'Όλα', 'ready' => 'Έτοιμα', 'picking' => 'Σε συλλογή', 'error' => 'Σφάλματα', 'done' => 'Ολοκληρωμένα'] as $k => $l): ?>
          <button type="button" class="chip <?= $k === 'error' && $cnt[$k] ? 'chip-bad' : '' ?>" data-bfilter="<?= $k ?>" <?= $cnt[$k] || $k === 'all' ? '' : 'disabled' ?>><?= $l ?> <span class="n num"><?= $cnt[$k] ?></span></button>
        <?php endforeach; ?>
      </div>
      <div class="grow"></div>
      <label class="search sm"><?= icon('search', 15) ?><input class="input" data-bsearch placeholder="Batch, παραγγελία, πελάτης…  ( / )"></label>
      <?php if (count($users) > 1): ?><label class="fsel"><span>Χρήστης</span><select data-bby="user"><option value="">Όλοι</option><?php foreach (array_keys($users) as $n): ?><option value="<?= e(mb_strtolower($n)) ?>"><?= e($n) ?></option><?php endforeach; ?></select></label><?php endif; ?>
      <?php if (count($carrierSet) > 1): ?><label class="fsel"><span>Μεταφορέας</span><select data-bby="carriers"><option value="">Όλοι</option><?php foreach (array_keys($carrierSet) as $c): ?><option value="<?= e(mb_strtolower($c)) ?>"><?= e(Carriers::name($c)) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!$batches): ?><div class="empty"><?= icon('batch', 34) ?><div>Δεν υπάρχουν batches. Δημιουργήστε ένα από τις Παραγγελίες.</div><a class="btn primary" style="margin-top:12px" href="/orders">Νέο batch από τις Παραγγελίες</a></div><?php endif; ?>
    <div class="bl-rows">
    <?php foreach ($batches as $b):
      $tot = max(1, (int) $b['n_total']); $pct = (int) floor(100 * $b['n_done'] / $tot);
      [$bl, $bt] = $stMeta[$b['state']]; $pickPct = $b['qty'] > 0 ? (int) floor(100 * $b['picked'] / $b['qty']) : 100;
      $leftN = $b['n_total'] - $b['n_done']; ?>
      <div class="batch-row st-<?= $b['state'] ?>" data-bstate="<?= $b['state'] ?>" data-bid="<?= (int) $b['id'] ?>" data-pct="<?= $pct ?>" data-left="<?= $leftN ?>"
           data-user="<?= e(mb_strtolower((string) $b['user_name'])) ?>" data-carriers="<?= e(mb_strtolower(implode(' ', array_keys($b['carriers'])))) ?>"
           data-text="<?= e(mb_strtolower($b['code'] . ' ' . $b['user_name'] . ' ' . $b['text'])) ?>">
        <a class="batch-head" href="/execute/batch/<?= (int) $b['id'] ?>">
          <span class="ring" style="--p:<?= $pct ?>;--c:var(--<?= $bt ?>)"><b class="num"><?= (int) $b['n_done'] ?>/<?= (int) $b['n_total'] ?></b></span>
          <div class="batch-meta">
            <div class="bm-top"><b class="mono" data-cp="<?= e($b['code']) ?>" data-cp-label="Batch" title="Κλικ για αντιγραφή"><?= e($b['code']) ?></b><span class="badge <?= $bt ?>"><span class="dot"></span><?= $bl ?></span>
              <?php if ($b['n_err']): ?><span class="badge bad"><?= icon('alert', 12) ?> <?= (int) $b['n_err'] ?> σφάλμα</span><?php endif; ?>
              <?php if ($b['state'] === 'picking'): ?><span class="badge warn" title="Πρόοδος συλλογής"><?= icon('scan', 12) ?> picking <?= $pickPct ?>%</span><?php endif; ?>
              <span class="bm-match" hidden></span>
            </div>
            <div class="bm-facts">
              <span><?= icon('user', 13) ?> <?= e($b['user_name'] ?: 'Χωρίς χρήστη') ?></span>
              <span><?= icon('orders', 13) ?> <?= (int) $b['n_total'] ?> παραγγ.</span>
              <span title="Συσκευασμένες, περιμένουν SoftOne"><?= icon('box', 13) ?> <?= (int) $b['n_packed'] ?> συσκευασμένες</span>
              <span><?= icon('truck', 13) ?> <?= (int) $b['n_voucher'] ?> vouchers</span>
              <span title="<?= e(date('d/m/Y H:i', strtotime((string) $b['created_at']))) ?>"><?= icon('clock', 13) ?> <?= e(ago($b['created_at'])) ?></span>
            </div>
            <div class="bm-carriers"><?php foreach ($b['carriers'] as $c => $n): ?><span class="cpill"><?= $ctag((string) $c) ?><b class="num"><?= $n ?></b></span><?php endforeach; ?></div>
            <div class="bar2" title="<?= (int) $b['n_done'] ?> εκτελεσμένες · <?= (int) $b['n_packed'] ?> συσκευασμένες · <?= $leftN - (int) $b['n_packed'] ?> απομένουν">
              <i class="ok" style="width:<?= round(100 * $b['n_done'] / $tot, 1) ?>%"></i><i class="br" style="width:<?= round(100 * max(0, $b['n_packed'] - $b['n_err']) / $tot, 1) ?>%"></i><?php if ($b['n_err']): ?><i class="bad" style="width:<?= round(100 * $b['n_err'] / $tot, 1) ?>%"></i><?php endif; ?></div>
          </div>
          <span class="btn <?= $b['state'] === 'done' ? 'ghost' : ($b['state'] === 'error' ? 'danger' : 'primary') ?> sm bl-go"><?= ['ready' => icon('play', 14) . ' Εκτέλεση', 'picking' => 'Άνοιγμα', 'error' => icon('alert', 14) . ' Διόρθωση', 'done' => 'Προβολή'][$b['state']] ?> →</span>
        </a>
        <div class="batch-actions">
          <a class="btn ghost sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank" title="Picking list"><?= icon('printer', 15) ?></a>
          <?php if ($b['state'] === 'picking' && can('picking.run')): ?><a class="btn ghost sm" href="/pick/<?= (int) $b['id'] ?>" title="Συνέχεια picking"><?= icon('scan', 15) ?></a><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
    <div class="empty" data-bnone hidden><?= icon('search', 30) ?><div>Κανένα batch με αυτά τα κριτήρια.</div></div>
  </div>

  <?php if (can('batches.view_all')): ?>
    <div style="margin-top:16px"><?= partial('partials/user_stats', ['ustats' => $ustats, 'days' => $days, 'base' => '/execute']) ?></div>
  <?php endif; ?>
</div>
