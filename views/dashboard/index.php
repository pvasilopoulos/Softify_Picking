<?php
use App\Controllers\DashboardController;

$M = \App\Services\ItemFields::money();
$IF = static fn(string $k) => \App\Services\ItemFields::show('dashboard', $k);

$hr = (int) date('G');
$greet = $hr < 12 ? 'Καλημέρα' : ($hr < 18 ? 'Καλό απόγευμα' : 'Καλησπέρα');
$first = explode(' ', trim((string) (user()['name'] ?? '')))[0] ?? '';
$plabel = DashboardController::PERIODS[$p][0];
$cmp = $p === 'today' ? 'χθες ίδια ώρα' : ($p === 'yesterday' ? 'προχθές' : 'προηγ. ' . $plabel);
$delta = static function (float $a, float $b): string {
    if ($b <= 0) { return $a > 0 ? '<span class="dl up">νέο</span>' : '<span class="dl">—</span>'; }
    $d = (int) round(100 * ($a - $b) / $b);
    return '<span class="dl ' . ($d > 0 ? 'up' : ($d < 0 ? 'down' : '')) . '">' . ($d > 0 ? '▲ ' : ($d < 0 ? '▼ ' : '')) . abs($d) . '%</span>';
};
$max = max(1, ...array_map(static fn($c) => max($c['n'], (int) $c['prev']), $chart));
$totalC = array_sum(array_column($chart, 'n'));
$peak = $totalC ? array_reduce($chart, static fn($m, $c) => $m === null || $c['n'] > $m['n'] ? $c : $m) : null;
$labels = ['execute' => ['ok', 'check', 'Εκτέλεση'], 'execute_failed' => ['bad', 'alert', 'Αποτυχία εκτέλεσης'], 'batch_create' => ['brand', 'batch', 'Νέο batch'], 'pick_finish' => ['info', 'scan', 'Τέλος picking'],
    'sync' => ['', 'sync', 'Συγχρονισμός'], 'voucher' => ['ok', 'truck', 'Voucher'], 'voucher_error' => ['bad', 'alert', 'Σφάλμα voucher'], 'unbatch' => ['warn', 'batch', 'Αποδέσμευση'], 'voucher_cancel' => ['warn', 'truck', 'Ακύρωση voucher']];
$pipeTot = max(1, array_sum($pipe));
$alerts = [];
if ($kpi['problems']) { $alerts[] = ['bad', 'alert', $kpi['problems'] . ' κινήσεις προς SoftOne θέλουν έλεγχο', '/soft1', 'Έλεγχος']; }
if ($syncStale) { $alerts[] = ['warn', 'sync', 'Ο συγχρονισμός δεν έχει τρέξει από ' . ago($lastSync), '/orders', 'Παραγγελίες']; }
if ($kpi['late_full']) { $alerts[] = ['warn', 'clock', $kpi['late_full'] . ' καθυστερημένες παραγγελίες είναι πλήρως διαθέσιμες', '/orders?late=1&av=full', 'Δείτε τις']; }
if ($kpi['urgent']) { $alerts[] = ['info', 'zap', $kpi['urgent'] . ' επείγουσες εκκρεμούν', '/orders?prio=1', 'Δείτε τις']; }
?>
<div class="topbar dash-top">
  <div><h1><?= e($greet) ?><?= $first !== '' ? ', ' . e($first) : '' ?> 👋</h1>
    <div class="sub"><?= e(strtr(date('l d/m/Y'), ['Monday' => 'Δευτέρα', 'Tuesday' => 'Τρίτη', 'Wednesday' => 'Τετάρτη', 'Thursday' => 'Πέμπτη', 'Friday' => 'Παρασκευή', 'Saturday' => 'Σάββατο', 'Sunday' => 'Κυριακή'])) ?> ·
      <span class="sync-dot <?= $syncStale ? 'warn' : 'ok' ?>"></span><?= $mode === 'live' ? 'SoftOne live' : 'δοκιμαστικά δεδομένα' ?> · ενημέρωση <?= e(ago($lastSync)) ?></div></div>
  <div class="grow"></div>
  <div class="seg dash-period" role="tablist" aria-label="Περίοδος">
    <?php foreach (DashboardController::PERIODS as $k => [$l]): ?><a href="/dashboard<?= $k === 'today' ? '' : '?p=' . $k ?>" class="<?= $p === $k ? 'on' : '' ?>"><?= e($l) ?></a><?php endforeach; ?>
  </div>
  <button type="button" class="btn ghost sm" data-dash-auto title="Αυτόματη ανανέωση κάθε 60″">⟳ <span>Αυτόματα</span></button>
</div>
<div class="content dash2">
  <?= partial('partials/flashes') ?>
  <?= partial('partials/cutoffs') ?>

  <div class="dq-actions">
    <a class="dq" href="/orders?av=full"><span class="dq-ic tone-brand"><?= icon('batch', 18) ?></span><span><b>Νέο picking</b><small><?= $pipe['full'] ?> έτοιμες παραγγελίες</small></span></a>
    <a class="dq" href="/pick"><span class="dq-ic tone-info"><?= icon('scan', 18) ?></span><span><b>Picking</b><small><?= count($batches) ?> ενεργά batches</small></span></a>
    <a class="dq" href="/execute"><span class="dq-ic tone-ok"><?= icon('play', 18) ?></span><span><b>Εκτέλεση</b><small><?= $pipe['batched'] + $pipe['packed'] ?> σε εξέλιξη</small></span></a>
    <a class="dq" href="/stock"><span class="dq-ic tone-warn"><?= icon('box', 18) ?></span><span><b>Απόθεμα</b><small><?= count($shortItems) ? count($shortItems) . '+ είδη σε έλλειψη' : 'χωρίς ελλείψεις' ?></small></span></a>
  </div>

  <?php if ($alerts): ?>
  <div class="dash-alerts">
    <?php foreach ($alerts as [$tone, $ic, $txt, $href, $cta]): ?>
      <a class="dalert tone-<?= $tone ?>" href="<?= e($href) ?>"><?= icon($ic, 16) ?><span><?= e($txt) ?></span><b><?= e($cta) ?> →</b></a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="dk">
    <div class="dkc"><small>Εκτελέσεις</small><b class="num"><?= $cur['executed'] ?></b><span><?= $delta($cur['executed'], $prev['executed']) ?> <em>vs <?= e($cmp) ?> (<?= $prev['executed'] ?>)</em></span></div>
    <div class="dkc"><small>Τεμάχια</small><b class="num"><?= qty($cur['pieces']) ?></b><span><?= $delta($cur['pieces'], $prev['pieces']) ?> <em><?= $cur['executed'] ? qty(round($cur['pieces'] / $cur['executed'], 1)) . ' / παραγγελία' : '' ?></em></span></div>
    <?php if ($M): ?><div class="dkc"><small>Αξία εκτελέσεων</small><b class="num"><?= money($cur['value']) ?></b><span><?= $delta($cur['value'], $prev['value']) ?> <em><?= $cur['executed'] ? 'μ.ό. ' . money($cur['value'] / $cur['executed']) : '' ?></em></span></div><?php endif; ?>
    <div class="dkc"><small>Vouchers</small><b class="num"><?= $cur['vouchers'] ?></b><span><?= $delta($cur['vouchers'], $prev['vouchers']) ?> <em><?= $cur['batches'] ?> νέα batches</em></span></div>
    <div class="dkc"><small>Scans picking</small><b class="num"><?= $cur['scans'] ?></b><span><?php $acc = $cur['scans'] + $cur['scan_err'] ? round(100 * $cur['scans'] / ($cur['scans'] + $cur['scan_err'])) : null; ?><span class="dl <?= $acc !== null && $acc < 95 ? 'down' : 'up' ?>"><?= $acc !== null ? $acc . '% σωστά' : '—' ?></span> <em><?= $cur['scan_err'] ?> λάθη</em></span></div>
    <a class="dkc link" href="/orders?late=1"><small>Καθυστερημένες</small><b class="num <?= $kpi['late'] ? 'bad-t' : '' ?>"><?= $kpi['late'] ?></b><span><em>παλαιότερη <?= e(ago($kpi['oldest'])) ?></em></span></a>
  </div>

  <?php if (ai_on('daily')): $AD = \App\Services\Ai\Insights::lastDaily(); ?>
  <section class="card ai-card">
    <div class="card-h"><?= icon('sparkles', 16) ?><div class="h-t"><b>Σύνοψη ημέρας</b><small><?= $AD ? 'AI · ' . e($AD['ref']) . ' · ' . e(ago($AD['created_at'])) : 'AI · ροή, picking, ομάδα, ελλείψεις, SoftOne' ?></small></div><div class="grow"></div>
      <input class="input sm" type="date" name="day" id="aiDay" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" aria-label="Ημέρα">
      <button type="button" class="btn sm" data-ai-run="/ai/daily" data-ai-kind="daily" data-ai-out="#aiDailyOut" data-ai-fields="#aiDay"><?= icon('sparkles', 14) ?> <?= $AD ? 'Νέα σύνοψη' : 'Σύνοψη' ?></button></div>
    <div class="ai-result" id="aiDailyOut"<?= $AD ? '' : ' hidden' ?>><?php if ($AD): ?><div data-ai-md><?= e($AD['body']) ?></div><?php endif; ?></div>
  </section>
  <?php endif; ?>
  <section class="card dpipe">
    <div class="card-h"><?= icon('activity', 16) ?><div class="h-t"><b>Ροή παραγγελιών</b><small>Πού βρίσκεται τώρα κάθε παραγγελία</small></div><div class="grow"></div><?php if ($M): ?><span class="muted">αξία έτοιμων: <b><?= money($kpi['open_value']) ?></b></span><?php endif; ?></div>
    <div class="pipe-bar">
      <?php foreach ([['none', 'bad', 'Χωρίς απόθεμα', '/orders?av=none'], ['partial', 'warn', 'Μερικώς', '/orders?av=partial'], ['full', 'info', 'Έτοιμες', '/orders?av=full'], ['batched', 'brand', 'Σε picking', '/orders?tab=batched'], ['packed', 'violet', 'Συσκευασμένες', '/execute'], ['executed', 'ok', 'Εκτελέστηκαν σήμερα', '/orders?tab=executed']] as [$k, $tone, $l, $href]): if (!$pipe[$k]) { continue; } ?>
        <a class="pseg tone-<?= $tone ?>" href="<?= $href ?>" style="flex:<?= max(1, $pipe[$k]) ?>" title="<?= e($l) ?>: <?= $pipe[$k] ?>"></a>
      <?php endforeach; ?>
    </div>
    <div class="pipe-steps">
      <?php foreach ([['none', 'bad', 'Χωρίς απόθεμα', '/orders?av=none'], ['partial', 'warn', 'Μερικώς', '/orders?av=partial'], ['full', 'info', 'Έτοιμες για picking', '/orders?av=full'], ['batched', 'brand', 'Σε picking', '/orders?tab=batched'], ['packed', 'violet', 'Συσκευασμένες', '/execute'], ['executed', 'ok', 'Εκτελέστηκαν σήμερα', '/orders?tab=executed']] as $i => [$k, $tone, $l, $href]): ?>
        <a class="pstep" href="<?= $href ?>"><i class="tone-<?= $tone ?>"></i><span><b class="num"><?= $pipe[$k] ?></b><small><?= e($l) ?></small></span><em><?= round(100 * $pipe[$k] / $pipeTot) ?>%</em></a>
      <?php endforeach; ?>
    </div>
  </section>

  <div class="dash">
    <div class="card">
      <div class="card-h"><?= icon('activity', 16) ?><div class="h-t"><b>Εκτελέσεις <?= $daily ? 'ανά ημέρα' : 'ανά ώρα' ?></b>
        <small><?= $totalC ? $totalC . ' · ' . e($plabel) . ($peak ? ' · αιχμή ' . e($peak['full']) . ' (' . $peak['n'] . ')' : '') : 'Καμία εκτέλεση στην περίοδο' ?></small></div>
        <?php if (!$daily): ?><div class="grow"></div><span class="chart-leg"><i class="cur"></i><?= e($plabel) ?> <i class="prv"></i><?= $p === 'today' ? 'χθες' : 'προχθές' ?></span><?php endif; ?></div>
      <div class="bars dbars<?= $totalC ? '' : ' is-empty' ?><?= count($chart) > 20 ? ' dense' : '' ?>">
        <?php foreach ($chart as $c): ?><div class="bar-col<?= $c['now'] ? ' now' : '' ?>" title="<?= e($c['full']) ?> · <?= $c['n'] ?><?= $c['prev'] !== null ? ' (πριν: ' . $c['prev'] . ')' : '' ?>">
          <span class="num"><?= $c['n'] ?: '' ?></span>
          <div class="bar-stack"><?php if ($c['prev'] !== null): ?><i class="ghost" style="height:<?= round(150 * $c['prev'] / $max) ?>px"></i><?php endif; ?><i style="height:<?= max(3, round(150 * $c['n'] / $max)) ?>px" class="<?= $c['n'] ? '' : 'z' ?>"></i></div>
          <small><?= e($c['label']) ?></small></div><?php endforeach; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('batch', 16) ?><div class="h-t"><b>Ενεργά batches</b><small>Πρόοδος picking και εκτέλεσης</small></div><div class="grow"></div><a class="btn sm" href="/execute">Όλα →</a></div>
      <?php foreach ($batches as $b): $ex = (int) $b['n'] ? round(100 * $b['packed'] / $b['n']) : 0; ?>
        <a class="dbatch" href="/execute/batch/<?= (int) $b['id'] ?>">
          <span class="dbatch-h"><b class="mono"><?= e($b['code']) ?></b><small class="muted"><?= e($b['user_name'] ?: '—') ?> · <?= e(ago($b['created_at'])) ?> · <?= (int) $b['n'] ?> παρ.</small></span>
          <span class="dbatch-p"><small>Picking</small><i class="rbar"><i style="width:<?= (int) $b['pick_pct'] ?>%"></i></i><em><?= (int) $b['pick_pct'] ?>%</em></span>
          <span class="dbatch-p"><small>Εκτέλεση</small><i class="rbar b"><i style="width:<?= $ex ?>%"></i></i><em><?= (int) $b['packed'] ?>/<?= (int) $b['n'] ?></em></span>
        </a>
      <?php endforeach; ?>
      <?php if (!$batches): ?><div class="empty sm"><?= icon('batch', 26) ?><div>Κανένα ενεργό batch.</div><a class="btn sm primary" href="/orders?av=full">Δημιουργία από έτοιμες →</a></div><?php endif; ?>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('truck', 16) ?><div class="h-t"><b>Εκκρεμείς ανά μεταφορέα</b><small>Έτοιμες / σύνολο · καθυστερημένες</small></div></div>
      <?php foreach ($couriers as $c): $pct = $c['n'] ? round(100 * $c['ready'] / $c['n']) : 0; ?>
        <a class="crow" href="/orders?q=<?= rawurlencode((string) ($c['courier_name'] ?? '')) ?>"><span style="flex:1;min-width:0"><b><?= carrier_tag($c) ?></b><small class="muted"><?= (int) $c['ready'] ?> έτοιμες από <?= (int) $c['n'] ?><?= (int) $c['late'] ? ' · <span class="bad-t">' . (int) $c['late'] . ' καθυστερ.</span>' : '' ?></small></span>
          <span class="cbar"><i class="rbar"><i style="width:<?= $pct ?>%"></i></i><em><?= $pct ?>%</em></span></a>
      <?php endforeach; ?>
      <?php if (!$couriers): ?><div class="empty">Καμία εκκρεμής παραγγελία 🎉</div><?php endif; ?>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('users', 16) ?><div class="h-t"><b>Ομάδα · <?= e($plabel) ?></b><small>Εκτελέσεις, vouchers, scans και ακρίβεια</small></div></div>
      <?php $mx = max(1, ...array_map(static fn($x) => (int) $x['executed'] + (int) $x['scans'], $people ?: [['executed' => 0, 'scans' => 0]])); ?>
      <?php foreach ($people as $i => $u): $acc = $u['scans'] + $u['errors'] ? round(100 * $u['scans'] / ($u['scans'] + $u['errors'])) : null; ?>
        <div class="dperson">
          <span class="avatar sm"><?= e(mb_strtoupper(mb_substr((string) $u['name'], 0, 1))) ?></span>
          <span class="dp-main"><b><?= $i === 0 ? '🏆 ' : '' ?><?= e($u['name']) ?></b>
            <span class="dp-bar"><i class="ex" style="width:<?= round(100 * $u['executed'] / $mx) ?>%"></i><i class="sc" style="width:<?= round(100 * $u['scans'] / $mx) ?>%"></i></span></span>
          <span class="dp-n"><b class="num"><?= (int) $u['executed'] ?></b><small>εκτελ.</small></span>
          <span class="dp-n"><b class="num"><?= (int) $u['vouchers'] ?></b><small>voucher</small></span>
          <span class="dp-n"><b class="num"><?= (int) $u['scans'] ?></b><small>scans</small></span>
          <span class="dp-n"><b class="num <?= $acc !== null && $acc < 95 ? 'bad-t' : '' ?>"><?= $acc !== null ? $acc . '%' : '—' ?></b><small>ακρίβεια</small></span>
        </div>
      <?php endforeach; ?>
      <?php if (!$people): ?><div class="empty sm"><?= icon('users', 26) ?><div>Καμία δραστηριότητα ομάδας στην περίοδο.</div></div><?php endif; ?>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('box', 16) ?><div class="h-t"><b>Πιο ζητημένα είδη</b><small>Τεμάχια σε εκκρεμείς παραγγελίες</small></div><div class="grow"></div><a class="btn sm" href="/stock">Απόθεμα →</a></div>
      <div class="ditems">
      <?php foreach ($topItems as $it): $iu = \App\Services\ItemImages::url($it); $q = rawurlencode((string) $it['item_code']); ?>
        <a class="ditem" href="/orders?q=<?= $q ?>" title="Παραγγελίες με το είδος <?= e($it['item_code']) ?>">
          <?php if ($IF('image')): ?><span class="mini-th"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><?php endif; ?>
          <span class="di-main"><b><?= e($IF('name') ? $it['item_name'] : $it['item_code']) ?></b><small class="muted"><?= implode(' · ', array_filter([e(\App\Services\ItemFields::variant('dashboard', $it)), $IF('sku') && $IF('name') ? '<span class="sku-t">SKU ' . e($it['item_code']) . '</span>' : ''])) ?></small></span>
          <span class="di-q"><span class="di-n num"><?= qty($it['qty']) ?></span><small class="muted">τεμ. · <?= (int) $it['orders'] ?> παρ.</small></span>
        </a>
      <?php endforeach; ?>
      <?php if (!$topItems): ?><div class="empty sm">Καμία εκκρεμής παραγγελία</div><?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-h"><?= icon('alert', 16) ?><div class="h-t"><b>Ελλείψεις αποθέματος</b><small>Τεμάχια που δεν καλύπτει το απόθεμα</small></div><div class="grow"></div><a class="btn sm" href="/stock">Ανάλυση →</a></div>
      <div class="ditems">
      <?php foreach ($shortItems as $it): $iu = \App\Services\ItemImages::url($it); $q = rawurlencode((string) $it['item_code']); $sp = (float) $it['qty'] > 0 ? round(100 * (float) $it['short'] / (float) $it['qty']) : 0; ?>
        <a class="ditem" href="/orders?q=<?= $q ?>" title="Παραγγελίες με το είδος <?= e($it['item_code']) ?>">
          <?php if ($IF('image')): ?><span class="mini-th"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><?php endif; ?>
          <span class="di-main"><b><?= e($IF('name') ? $it['item_name'] : $it['item_code']) ?></b><small class="muted"><?= implode(' · ', array_filter([e(\App\Services\ItemFields::variant('dashboard', $it)), $IF('sku') && $IF('name') ? '<span class="sku-t">SKU ' . e($it['item_code']) . '</span>' : ''])) ?></small>
            <i class="rbar short"><i style="width:<?= $sp ?>%"></i></i></span>
          <span class="di-q"><span class="di-n bad-t num">−<?= qty($it['short']) ?></span><small class="muted">από <?= qty($it['qty']) ?> · <?= (int) $it['orders'] ?> παρ.</small></span>
        </a>
      <?php endforeach; ?>
      <?php if (!$shortItems): ?><div class="empty sm">Καμία έλλειψη 🎉</div><?php endif; ?>
      </div>
    </div>
    <div class="card dash-wide">
      <div class="card-h"><?= icon('clock', 16) ?><div class="h-t"><b>Πρόσφατη δραστηριότητα</b><small>Τελευταία συμβάντα</small></div><div class="grow"></div><?php if (can('audit.view')): ?><a class="btn sm" href="/audit">Audit log →</a><?php endif; ?></div>
      <div class="dact">
      <?php foreach ($activity as $a): [$tone, $ic, $l] = $labels[$a['type']] ?? ['', 'box', $a['type']]; $d = json_decode((string) $a['data'], true) ?: []; ?>
        <div class="dact-row"><span class="dact-ic tone-<?= $tone ?: 'none' ?>"><?= icon($ic, 14) ?></span>
          <span class="dact-t"><b><?= e($l) ?></b> <span class="muted"><?= e($a['ref'] ?? '') ?><?= isset($d['doc']) ? ' → ' . e($d['doc']) : '' ?><?= isset($d['number']) ? ' · ' . e($d['number']) : '' ?><?= isset($d['orders']) ? ' · ' . (int) $d['orders'] . ' παραγγελίες' : '' ?></span>
          <?php if (!empty($d['error'])): ?><small class="bad-t"><?= e(mb_substr((string) $d['error'], 0, 120)) ?></small><?php endif; ?></span>
          <span class="dact-m"><?= e($a['user_name'] ?: 'σύστημα') ?><small><?= e(ago($a['at'])) ?></small></span></div>
      <?php endforeach; ?>
      <?php if (!$activity): ?><div class="empty sm">Καμία δραστηριότητα ακόμη.</div><?php endif; ?>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  var b = document.querySelector('[data-dash-auto]'); if (!b) { return; }
  var on = false, t = null;
  try { on = localStorage.getItem('mys.dash.auto') === '1'; } catch (e) {}
  var set = function () { b.classList.toggle('on', on); b.querySelector('span').textContent = on ? 'Ανανέωση 60″' : 'Αυτόματα'; clearTimeout(t); if (on) { t = setTimeout(function () { location.reload(); }, 60000); } };
  b.addEventListener('click', function () { on = !on; try { localStorage.setItem('mys.dash.auto', on ? '1' : '0'); } catch (e) {} set(); });
  set();
})();
</script>
