<?php
$max = max(1, max($hours));
$totalH = array_sum($hours);
$peak = $totalH ? array_search(max($hours), $hours, true) : null;
$hr = (int) date('G');
$greet = $hr < 12 ? 'Καλημέρα' : ($hr < 18 ? 'Καλό απόγευμα' : 'Καλησπέρα');
$first = explode(' ', trim((string) (user()['name'] ?? '')))[0] ?? '';
$labels = ['execute' => ['ok', 'check', 'Εκτέλεση'], 'execute_failed' => ['bad', 'alert', 'Αποτυχία εκτέλεσης'], 'batch_create' => ['brand', 'batch', 'Νέο batch'], 'pick_finish' => ['info', 'scan', 'Τέλος picking'], 'sync' => ['', 'sync', 'Συγχρονισμός']];
?>
<div class="topbar"><div><h1><?= e($greet) ?><?= $first !== '' ? ', ' . e($first) : '' ?></h1><div class="sub">Dashboard · <?= date('d/m/Y') ?> · <?= $mode === 'live' ? 'SoftOne live' : 'δοκιμαστικά δεδομένα' ?> · ενημέρωση <?= e(ago($lastSync)) ?></div></div>
  <div class="grow"></div><a class="btn primary" href="/orders"><?= icon('orders', 16) ?> Παραγγελίες</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if ($kpi['problems']): ?><a class="flash warning" href="/soft1"><?= icon('alert', 17) ?><span><b><?= $kpi['problems'] ?> κινήσεις προς SoftOne θέλουν έλεγχο</b> — δείτε την οθόνη SoftOne.</span></a><?php endif; ?>
  <div class="stats">
    <div class="card stat" style="cursor:default"><span class="stat-ic" style="background:var(--ok-soft);color:var(--ok)"><?= icon('check', 20) ?></span><span><b class="num"><?= $kpi['executed'] ?></b><small>Εκτελέστηκαν σήμερα · <?= qty($kpi['pieces']) ?> τεμ.</small></span></div>
    <a class="card stat" href="/orders?av=full"><span class="stat-ic" style="background:var(--info-soft);color:var(--info)"><?= icon('zap', 20) ?></span><span><b class="num"><?= $kpi['full'] ?></b><small>Έτοιμες για picking από <?= $kpi['open'] ?></small></span></a>
    <a class="card stat" href="/orders?tab=batched"><span class="stat-ic" style="background:var(--brand-soft);color:var(--brand)"><?= icon('batch', 20) ?></span><span><b class="num"><?= $kpi['batched'] ?></b><small>Σε picking</small></span></a>
    <div class="card stat" style="cursor:default"><span class="stat-ic" style="background:var(--warn-soft);color:var(--warn)"><?= icon('clock', 20) ?></span><span><b class="num"><?= e(ago($kpi['oldest'])) ?></b><small>Η παλαιότερη εκκρεμής</small></span></div>
  </div>
  <div class="dash">
    <div class="card">
      <div class="card-h"><?= icon('activity', 16) ?><div class="h-t"><b>Εκτελέσεις ανά ώρα</b><small><?= $totalH ? $totalH . ' σήμερα · αιχμή ' . sprintf('%02d:00', $peak) : 'Καμία εκτέλεση ακόμη σήμερα' ?></small></div></div>
      <div class="bars<?= $totalH ? '' : ' is-empty' ?>">
        <?php foreach ($hours as $h => $n): ?><div class="bar-col" title="<?= $h ?>:00 · <?= $n ?>"><span class="num"><?= $n ?: '' ?></span><i style="height:<?= max(3, round(130 * $n / $max)) ?>px" class="<?= $n ? '' : 'z' ?>"></i><small><?= sprintf('%02d', $h) ?></small></div><?php endforeach; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('truck', 16) ?><div class="h-t"><b>Εκκρεμείς ανά μεταφορέα</b><small>Έτοιμες για picking / σύνολο</small></div></div>
      <?php foreach ($couriers as $c): $pct = $c['n'] ? round(100 * $c['ready'] / $c['n']) : 0; ?>
        <div class="crow"><span style="flex:1;min-width:0"><b><?= carrier_tag($c) ?></b><small class="muted"><?= (int) $c['ready'] ?> έτοιμες από <?= (int) $c['n'] ?></small></span><div class="progress" style="max-width:140px"><i style="width:<?= $pct ?>%"></i></div></div>
      <?php endforeach; ?>
      <?php if (!$couriers): ?><div class="empty">Καμία εκκρεμής παραγγελία 🎉</div><?php endif; ?>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('box', 16) ?><div class="h-t"><b>Πιο ζητημένα είδη</b><small>Τεμάχια σε εκκρεμείς παραγγελίες</small></div><div class="grow"></div><a class="btn sm" href="/stock">Απόθεμα →</a></div>
      <div class="ditems">
      <?php foreach ($topItems as $it): $iu = \App\Services\ItemImages::url($it); $q = rawurlencode((string) $it['item_code']); ?>
        <a class="ditem" href="/orders?q=<?= $q ?>" title="Παραγγελίες με το είδος <?= e($it['item_code']) ?>">
          <span class="mini-th" title="<?= e(trim($it['item_name'] . ' · ' . $it['color'] . ' · ' . $it['size'], ' ·')) ?>"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span>
          <span class="di-main"><b><?= e($it['item_name']) ?></b><small class="muted"><?= e(trim($it['color'] . ' · ' . $it['size'], ' ·')) ?> · <span class="mono"><?= e($it['item_code']) ?></span></small></span>
          <span class="di-q"><span class="di-n num"><?= qty($it['qty']) ?></span><small class="muted">τεμ.</small><small class="muted"><?= (int) $it['orders'] ?> παρ.</small></span>
        </a>
      <?php endforeach; ?>
      <?php if (!$topItems): ?><div class="empty sm">Καμία εκκρεμής παραγγελία</div><?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('alert', 16) ?><div class="h-t"><b>Ελλείψεις αποθέματος</b><small>Τεμάχια που δεν καλύπτει το απόθεμα</small></div><div class="grow"></div><a class="btn sm" href="/stock">Απόθεμα →</a></div>
      <div class="ditems">
      <?php foreach ($shortItems as $it): $iu = \App\Services\ItemImages::url($it); $q = rawurlencode((string) $it['item_code']); ?>
        <a class="ditem" href="/orders?q=<?= $q ?>" title="Παραγγελίες με το είδος <?= e($it['item_code']) ?>">
          <span class="mini-th" title="<?= e(trim($it['item_name'] . ' · ' . $it['color'] . ' · ' . $it['size'], ' ·')) ?>"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span>
          <span class="di-main"><b><?= e($it['item_name']) ?></b><small class="muted"><?= e(trim($it['color'] . ' · ' . $it['size'], ' ·')) ?> · <span class="mono"><?= e($it['item_code']) ?></span></small></span>
          <span class="di-q"><span class="di-n bad-t num">−<?= qty($it['short']) ?></span><small class="muted">από <?= qty($it['qty']) ?></small><small class="muted"><?= (int) $it['orders'] ?> παρ.</small></span>
        </a>
      <?php endforeach; ?>
      <?php if (!$shortItems): ?><div class="empty sm">Καμία έλλειψη 🎉</div><?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('users', 16) ?><div class="h-t"><b>Ομάδα σήμερα</b><small>Εκτελέσεις και scans ανά χρήστη</small></div></div>
      <div class="tbl-wrap"><table class="tbl"><thead><tr><th>Χρήστης</th><th class="r">Εκτελέσεις</th><th class="r">Scans</th><th class="r">Λάθη scan</th></tr></thead><tbody>
        <?php foreach ($people as $p): if (!$p['executed'] && !$p['scans']) continue; ?>
          <tr style="cursor:default"><td><b><?= e($p['name']) ?></b></td><td class="r num"><?= (int) $p['executed'] ?></td><td class="r num"><?= (int) $p['scans'] ?></td><td class="r num"><?= (int) $p['errors'] ? '<span class="badge bad">' . (int) $p['errors'] . '</span>' : '0' ?></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
      <?php if (!array_filter($people, static fn($p) => $p['executed'] || $p['scans'])): ?><div class="empty sm"><?= icon('users', 28) ?><div>Καμία δραστηριότητα ομάδας ακόμη σήμερα.</div></div><?php endif; ?>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('clock', 16) ?><div class="h-t"><b>Πρόσφατη δραστηριότητα</b><small>Τελευταία συμβάντα</small></div></div>
      <?php foreach ($activity as $a): [$tone, $ic, $l] = $labels[$a['type']] ?? ['', 'box', $a['type']]; $d = json_decode((string) $a['data'], true) ?: []; ?>
        <div class="crow"><span class="stat-ic" style="width:30px;height:30px;border-radius:9px;background:var(--<?= $tone ?: 'line-2' ?>-soft, var(--surface-2));color:var(--<?= $tone ?: 'muted' ?>)"><?= icon($ic, 15) ?></span>
          <span style="flex:1;min-width:0"><b><?= e($l) ?></b> <span class="muted"><?= e($a['ref'] ?? '') ?><?= isset($d['doc']) ? ' → ' . e($d['doc']) : '' ?><?= isset($d['orders']) ? ' · ' . (int) $d['orders'] . ' παραγγελίες' : '' ?></span><small class="muted" style="display:block"><?= e($a['user_name'] ?: 'σύστημα') ?> · <?= e(ago($a['at'])) ?></small></span></div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
