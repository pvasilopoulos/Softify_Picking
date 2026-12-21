<div class="topbar"><div><h1>Picking</h1><div class="sub">Batches προς συλλογή με scanner</div></div><div class="grow"></div>
  <?php if (can('batches.create')): ?><a class="btn primary" href="/orders"><?= icon('batch', 16) ?> Νέο batch</a><?php endif; ?></div>
<?php
$tQty = array_sum(array_map(static fn($b) => (float) $b['qty'], $batches));
$tDone = array_sum(array_map(static fn($b) => (float) $b['done'], $batches));
$tOrd = array_sum(array_map(static fn($b) => (int) $b['n_orders'], $batches));
$tShort = array_sum(array_map(static fn($b) => (float) $b['shorts'], $batches));
$pickers = array_unique(array_filter(array_map(static fn($b) => (string) $b['user_name'], $batches)));
sort($pickers);
?>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?= partial('partials/cutoffs') ?>
  <?php if ($batches): ?>
  <?php /* Τερματικό: σάρωση του batch από το picking list και σύνοψη σε μία γραμμή (στο γραφείο δεν εμφανίζονται) */ ?>
  <label class="scan-in t-only bl-scan"><?= icon('scan', 22) ?><input data-bscan autocomplete="off" inputmode="none" placeholder="Σκανάρετε batch ή παραγγελία" aria-label="Σάρωση batch ή παραγγελίας" autofocus><span class="pk-scan-state" data-bscan-state>έτοιμο</span></label>
  <div class="t-only t-sum"><span><b class="num"><?= count($batches) ?></b> batches</span><span><b class="num"><?= $tOrd ?></b> παρ.</span><span><b class="num"><?= qty($tDone) ?>/<?= qty($tQty) ?></b> τεμ.</span><?php if ($tShort > 0): ?><span class="bad-t"><b class="num"><?= qty($tShort) ?></b> ελλείψεις</span><?php endif; ?></div>
  <div class="kpis kpis-ic kpis-5">
    <div class="kpi"><span class="kpi-ic"><?= icon('scan', 18) ?></span><div><small>Ανοιχτά batches</small><b class="num"><?= count($batches) ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('orders', 18) ?></span><div><small>Παραγγελίες σε picking</small><b class="num"><?= $tOrd ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('box', 18) ?></span><div><small>Τεμάχια συλλεγμένα</small><b class="num"><?= qty($tDone) ?></b> <span class="muted num">/ <?= qty($tQty) ?></span></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Συνολική πρόοδος</small><b class="num"><?= $tQty > 0 ? round(100 * $tDone / $tQty) : 0 ?>%</b></div></div>
    <div class="kpi <?= $tShort > 0 ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Ελλείψεις</small><b class="num"><?= qty($tShort) ?></b> <span class="muted num">τεμ.</span></div></div>
  </div>
  <?php endif; ?>
  <?php
  // Κατάσταση batch: νέο / σε εξέλιξη / έτοιμο για εκτέλεση
  $stOf = static fn(array $b): string => $b['qty'] > 0 && $b['done'] >= $b['qty'] ? 'ready' : ((float) $b['done'] > 0 ? 'progress' : 'new');
  $stMeta = ['new' => ['Νέο', 'brand'], 'progress' => ['Σε εξέλιξη', 'warn'], 'ready' => ['Έτοιμο για εκτέλεση', 'ok']];
  $me = (int) \App\Core\Auth::id();
  $cnt = ['all' => count($batches), 'mine' => 0, 'new' => 0, 'progress' => 0, 'ready' => 0];
  foreach ($batches as $b) { $cnt[$stOf($b)]++; if ((int) ($b['user_id'] ?? 0) === $me) { $cnt['mine']++; } }
  ?>
  <div class="card list-card" data-blist="pick">
    <?php if ($batches): ?>
      <div class="card-h"><?= icon('batch', 16) ?><div class="h-t"><b>Batches προς συλλογή</b><small>Πατήστε ένα batch για να ξεκινήσετε με τον scanner</small></div></div>
      <div class="bl-tools">
        <div class="chips" role="tablist">
          <?php foreach (['mine' => 'Δικά μου', 'all' => 'Όλα', 'new' => 'Νέα', 'progress' => 'Σε εξέλιξη', 'ready' => 'Έτοιμα'] as $k => $l): if ($k === 'mine' && !$cnt['mine']) { continue; } ?>
            <button type="button" class="chip <?= $k === 'all' ? 'on' : '' ?><?= $k === 'mine' ? ' t-only' : '' ?>" data-bfilter="<?= $k ?>" <?= $cnt[$k] || $k === 'all' ? '' : 'disabled' ?>><?= $l ?> <span class="n num"><?= $cnt[$k] ?></span></button>
          <?php endforeach; ?>
        </div>
        <div class="grow"></div>
        <label class="search sm"><?= icon('search', 15) ?><input class="input" data-bsearch placeholder="Batch, παραγγελία, πελάτης…  ( / )"></label>
        <?php if (count($pickers) > 1 || ($pickers && count($batches) > count(array_filter($batches, static fn($b) => $b['user_name'])))): ?><label class="fsel"><span>Picker</span><select data-bby="user"><option value="">Όλοι</option><?php foreach ($pickers as $pn): ?><option value="<?= e(mb_strtolower($pn)) ?>"><?= e($pn) ?></option><?php endforeach; ?><option value="-">Χωρίς picker</option></select></label><?php endif; ?>
        <label class="fsel"><span>Ταξινόμηση</span><select data-bsort>
          <option value="-bid">Νεότερα πρώτα</option><option value="bid">Παλαιότερα πρώτα</option>
          <option value="-pct">Πρόοδος ↓</option><option value="pct">Πρόοδος ↑</option><option value="-qty">Περισσότερα τεμάχια</option><option value="-left">Περισσότερα που απομένουν</option>
        </select></label>
      </div>
    <?php endif; ?>
    <?php if (!$batches): ?><div class="empty"><?= icon('scan', 34) ?><div>Δεν υπάρχουν batches για picking.</div><?php if (can('batches.create')): ?><a class="btn primary" style="margin-top:12px" href="/orders">Νέο batch από τις Παραγγελίες</a><?php endif; ?></div><?php endif; ?>
    <div class="bl-rows">
    <?php foreach ($batches as $b): $pct = $b['qty'] > 0 ? (int) floor(100 * $b['done'] / $b['qty']) : 0; $sh = (float) $b['shorts']; $okPct = $b['qty'] > 0 ? 100 * ($b['done'] - $sh) / $b['qty'] : 0; $shPct = $b['qty'] > 0 ? 100 * $sh / $b['qty'] : 0;
      $bs = $stOf($b); [$bl, $bt] = $stMeta[$bs]; ?>
      <div class="batch-row st-<?= $bs ?>" data-bstate="<?= $bs ?>" data-bid="<?= (int) $b['id'] ?>" data-mine="<?= (int) ($b['user_id'] ?? 0) === $me ? 1 : 0 ?>" data-code="<?= e(mb_strtolower($b['code'])) ?>" data-pct="<?= $pct ?>" data-qty="<?= (float) $b['qty'] ?>" data-left="<?= (float) $b['qty'] - (float) $b['done'] ?>" data-user="<?= e($b['user_name'] ? mb_strtolower($b['user_name']) : '-') ?>" data-text="<?= e(mb_strtolower($b['code'] . ' ' . ($b['user_name'] ?? '') . ' ' . ($b['text'] ?? ''))) ?>">
        <a class="batch-head" href="/pick/<?= (int) $b['id'] ?>">
          <span class="ring" style="--p:<?= $pct ?>;--c:var(--<?= $bt ?>)"><b class="num"><?= $pct ?>%</b></span>
          <div class="batch-meta">
            <div class="bm-top"><b class="mono" data-cp="<?= e($b['code']) ?>" data-cp-label="Batch" title="Κλικ για αντιγραφή"><?= e($b['code']) ?></b><span class="badge <?= $bt ?>"><span class="dot"></span><?= $bl ?></span><?php if ($sh > 0): ?><span class="badge bad" title="Τεμάχια σε έλλειψη"><?= icon('alert', 12) ?> <?= qty($sh) ?> έλλειψη</span><?php endif; ?><?php if ($bs !== 'ready' && strtotime((string) $b['created_at']) < time() - 86400): ?><span class="badge warn" title="Ανοιχτό πάνω από 24 ώρες"><?= icon('clock', 12) ?> παλιό</span><?php endif; ?><span class="bm-match" hidden></span></div>
            <div class="bm-facts">
              <span><?= icon('user', 13) ?> <?= e($b['user_name'] ?: 'Χωρίς picker') ?></span>
              <span><?= icon('orders', 13) ?> <?= (int) $b['n_orders'] ?> παραγγ.</span>
              <span><?= icon('box', 13) ?> <?= qty($b['done']) ?>/<?= qty($b['qty']) ?> τεμ.</span>
              <span><?= icon('pin', 13) ?> <?= (int) $b['n_items'] ?> είδη</span>
              <span title="<?= e(date('d/m/Y H:i', strtotime((string) $b['created_at']))) ?>"><?= icon('clock', 13) ?> <?= e(ago($b['created_at'])) ?></span>
            </div>
            <div class="bar2" title="<?= qty($b['done'] - $sh) ?> συλλέχθηκαν · <?= qty($sh) ?> σε έλλειψη"><i class="ok" style="width:<?= round($okPct, 1) ?>%"></i><i class="bad" style="width:<?= round($shPct, 1) ?>%"></i></div>
          </div>
          <span class="btn <?= $bs === 'ready' ? 'ok-btn' : 'primary' ?> sm bl-go"><?= $bs === 'ready' ? icon('check', 14) . ' Ολοκλήρωση' : ($bs === 'progress' ? 'Συνέχεια' : 'Έναρξη') ?> →</span>
        </a>
        <div class="batch-actions">
          <button type="button" class="btn ghost sm bl-more t-only" data-bmore aria-label="Περισσότερες ενέργειες" aria-expanded="false">⋯</button>
          <?php if ($bs === 'ready' && can('execute.run')): ?><a class="btn ghost sm" href="/execute/batch/<?= (int) $b['id'] ?>" title="Εκτέλεση batch"><?= icon('play', 15) ?></a><?php endif; ?>
          <a class="btn ghost sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank" title="Picking list"><?= icon('printer', 15) ?></a>
          <?php if (can('batches.delete')): ?>
            <form method="post" action="/pick/<?= (int) $b['id'] ?>/delete" onsubmit="return confirm('Διαγραφή του picking <?= e($b['code']) ?>; Οι <?= (int) $b['n_orders'] ?> παραγγελίες επιστρέφουν στις εκκρεμείς.<?= can('batches.restore') ? ' Μπορεί να επανέλθει αργότερα.' : '' ?>')"><?= csrf_field() ?>
              <button class="btn ghost sm danger-text" title="Διαγραφή picking"><?= icon('trash', 15) ?></button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
    <div class="empty" data-bnone hidden><?= icon('search', 30) ?><div>Κανένα batch με αυτά τα κριτήρια.</div></div>
  </div>
  <?php if (can('batches.view_all')): ?><div style="margin-top:16px"><?= partial('partials/user_stats', ['ustats' => $ustats, 'days' => $days, 'base' => '/pick']) ?></div><?php endif; ?>
  <?php if ($deleted): ?>
  <div class="card" style="margin-top:16px">
    <div class="card-h"><?= icon('trash', 16) ?> Διαγραμμένα <span class="muted" style="font-weight:400">· τελευταίες 30 ημέρες</span></div>
    <table class="tbl">
      <thead><tr><th>Picking</th><th>Χρήστης</th><th class="r">Παραγγελίες</th><th class="r">Συλλεγμένα</th><th>Διαγραφή</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($deleted as $d): ?>
        <tr><td class="mono"><b><?= e($d['code']) ?></b></td><td><?= e($d['user_name'] ?: '—') ?></td>
          <td class="r num"><?= (int) $d['n_orders'] ?></td><td class="r num"><?= qty($d['picked']) ?></td>
          <td><?= e(date('d/m H:i', strtotime((string) $d['deleted_at']))) ?> <span class="muted">· <?= e($d['deleted_name'] ?: '—') ?></span></td>
          <td class="r"><form method="post" action="/pick/<?= (int) $d['id'] ?>/restore" onsubmit="return confirm('Επαναφορά του picking <?= e($d['code']) ?>; Επανέρχονται όσες παραγγελίες είναι ακόμη εκκρεμείς.')"><?= csrf_field() ?>
            <button class="btn sm"><?= icon('undo', 15) ?> Επαναφορά</button></form></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
