<?php
/**
 * Παραγωγικότητα ομάδας (ή μόνο η δική σας χωρίς team.view).
 * @var array $r @var bool $all @var ?int $user @var array $users @var array $rep @var ?array $team
 */
use App\Services\Team;

$T = $rep['total'];
$n = static fn(float $v) => rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');
$base = ['p' => $r['key']] + ($r['key'] === 'custom' ? ['from' => substr($r['from'], 0, 10), 'to' => substr($r['to'], 0, 10)] : []);
$qs = static fn(array $over = []) => '/team?' . http_build_query(array_filter($over + $base + ['user' => $all ? $user : null], static fn($v) => $v !== null && $v !== ''));
$me = $user !== null ? ($rep['users'][0] ?? null) : null;
$name = $user !== null ? ($me['name'] ?? (array_column($users, 'name', 'id')[$user] ?? 'Χρήστης')) : null;
$maxH = max(1.0, ...array_map(static fn($x) => (float) $x['picked'], $rep['hours']));
$maxO = max(1, ...array_map(static fn($x) => (int) $x['orders'], $rep['hours']));
$maxD = max(1.0, ...array_map(static fn($x) => (float) $x['picked'], $rep['days']));
$vs = static fn(?int $v) => $v === null ? '<span class="muted">—</span>' : '<span class="tm-vs ' . ($v >= 0 ? 'up' : 'down') . '">' . ($v >= 0 ? '+' : '') . $v . '%</span>';
?>
<div class="topbar"><div><h1>Παραγωγικότητα<?= $name !== null && $all ? ' · ' . e($name) : '' ?></h1>
    <div class="sub"><?= e($r['label']) ?> · <?= $all ? 'όλη η ομάδα' : 'η δική σας απόδοση' ?> · ενεργός χρόνος = σαρώσεις χωρίς κενά άνω των 10′</div></div>
  <a class="btn" href="<?= e(str_replace('/team?', '/team/export?', $qs())) ?>"><?= icon('download', 16) ?><span class="hide-m">CSV</span></a>
  <?php if (can('settings.manage')): ?><a class="btn" href="/reports/daily.pdf?date=<?= e(substr($r['to'], 0, 10)) ?>" target="_blank" title="Η καθημερινή αναφορά PDF της ημέρας"><?= icon('printer', 16) ?><span class="hide-m">Αναφορά PDF</span></a><?php endif; ?>
</div>
<div class="content">
  <form class="card tm-filt" method="get" action="/team">
    <div class="tm-chips"><?php foreach (Team::PRESETS as $k => $l): if ($k === 'custom') { continue; } ?><a class="pchip <?= $r['key'] === $k ? 'on' : '' ?>" href="<?= e('/team?' . http_build_query(array_filter(['p' => $k, 'user' => $all ? $user : null]))) ?>"><?= e($l) ?></a><?php endforeach; ?></div>
    <input type="hidden" name="p" value="custom">
    <label class="f"><span>Από</span><input class="input" type="date" name="from" value="<?= e(substr($r['from'], 0, 10)) ?>"></label>
    <label class="f"><span>Έως</span><input class="input" type="date" name="to" value="<?= e(substr($r['to'], 0, 10)) ?>"></label>
    <?php if ($all): ?><label class="f"><span>Χρήστης</span><select class="select" name="user"><option value="">Όλη η ομάδα</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= $user === (int) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <button class="btn primary"><?= icon('search', 16) ?> Εφαρμογή</button>
  </form>

  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('box', 18) ?></span><div><small>Τεμάχια μαζεύτηκαν</small><b class="num"><?= $n($T['picked']) ?></b><small class="al-kpi-sub"><?= $T['scans'] ?> σαρώσεις · <?= $T['batches'] ?> picking</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Τεμάχια / ώρα</small><b class="num"><?= $T['per_hour'] ?? '—' ?></b><small class="al-kpi-sub"><?= $n(round($T['pick_secs'] / 3600, 1)) ?> ενεργές ώρες<?= $team && $team['total']['per_hour'] ? ' · ομάδα ' . $team['total']['per_hour'] : '' ?></small></div></div>
    <div class="kpi <?= $T['accuracy'] !== null && $T['accuracy'] < 97 ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Ακρίβεια σάρωσης</small><b class="num"><?= $T['accuracy'] === null ? '—' : $n($T['accuracy']) . '%' ?></b><small class="al-kpi-sub"><?= $T['wrong'] ?> λάθος σαρώσεις</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Ελλείψεις</small><b class="num"><?= $n($T['short']) ?></b><small class="al-kpi-sub">τεμάχια που δεν βρέθηκαν</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('play', 18) ?></span><div><small>Συσκευασίες / εκτελέσεις</small><b class="num"><?= $T['packed'] ?> / <?= $T['executed'] ?></b><small class="al-kpi-sub"><?= $T['vouchers'] ?> vouchers</small></div></div>
  </div>

  <?php if ($user === null): ?>
  <section class="card">
    <div class="card-h"><?= icon('users', 16) ?> Ανά χρήστη <span class="muted" style="font-weight:500">· σύγκριση με τον μέσο όρο (<?= $rep['avg']['per_hour'] ?? '—' ?> τεμ./ώρα) · κλικ για λεπτομέρειες</span></div>
    <?php if (!$rep['users']): ?><div class="empty">Καμία δραστηριότητα στο διάστημα.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl compact tm-users">
      <thead><tr><th>Χρήστης</th><th class="r">Τεμάχια</th><th class="r">Τεμ./ώρα</th><th>vs μ.ό.</th><th class="r">Ακρίβεια</th><th class="r">Ελλείψεις</th><th class="r">Picking</th><th class="r">Συσκευασίες</th><th class="r">Εκτελέσεις</th><th class="r">Ώρες</th><th>Πρώτη – τελευταία</th></tr></thead>
      <tbody><?php foreach ($rep['users'] as $u): $w = $rep['avg']['per_hour'] && $u['per_hour'] ? min(100, (int) round(50 * $u['per_hour'] / $rep['avg']['per_hour'])) : 0; ?>
        <tr><td><?= $all ? '<a href="' . e($qs(['user' => $u['user_id']])) . '"><b>' . e($u['name']) . '</b></a>' : '<b>' . e($u['name']) . '</b>' ?></td>
          <td class="r num"><?= $n($u['picked']) ?></td>
          <td class="r num"><b><?= $u['per_hour'] ?? '—' ?></b></td>
          <td class="tm-vsc"><i class="tm-meter"><i style="width:<?= $w ?>%"></i><em></em></i><?= $vs($u['vs']) ?></td>
          <td class="r num <?= $u['accuracy'] !== null && $u['accuracy'] < 97 ? 'bad-t' : '' ?>"><?= $u['accuracy'] === null ? '—' : $u['accuracy'] . '%' ?></td>
          <td class="r num"><?= $u['short'] > 0 ? $n($u['short']) . ' <small class="muted">(' . $n($u['short_rate']) . '%)</small>' : '—' ?></td>
          <td class="r num"><?= $u['batches'] ?: '—' ?></td><td class="r num"><?= $u['packed'] ?: '—' ?></td><td class="r num"><?= $u['executed'] ?: '—' ?></td>
          <td class="r num"><?= $u['hours'] > 0 ? $n($u['hours']) : '—' ?></td>
          <td class="nowrap muted"><?= $u['first'] ? e(dt($u['first'], $r['days'] > 1 ? 'd/m H:i' : 'H:i')) . ' – ' . e(dt($u['last'], $r['days'] > 1 ? 'd/m H:i' : 'H:i')) : '' ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <div class="ai-two">
    <section class="card">
      <div class="card-h"><?= icon('clock', 16) ?> Ανά ώρα της ημέρας <span class="muted" style="font-weight:500">· τεμάχια που μαζεύτηκαν<?= $user === null ? ' · γραμμή: παραγγελίες που ήρθαν' : '' ?></span></div>
      <div class="ai-bars tm-hours">
        <?php for ($i = 6; $i <= 23; $i++): $x = $rep['hours'][$i]; ?>
          <div class="ai-bar" title="<?= sprintf('%02d:00–%02d:59', $i, $i) ?>: <?= $n($x['picked']) ?> τεμ. · <?= $x['packed'] ?> συσκευασίες<?= $user === null ? ' · ' . $x['orders'] . ' νέες παραγγελίες' : '' ?>"><i style="height:<?= $x['picked'] > 0 ? max(3, (int) round(100 * $x['picked'] / $maxH)) : 0 ?>%"></i><?php if ($user === null && $x['orders'] > 0): ?><b class="tm-ord" style="bottom:calc(<?= (int) round(100 * $x['orders'] / $maxO) ?>% + 14px)"></b><?php endif; ?><small><?= sprintf('%02d', $i) ?></small></div>
        <?php endfor; ?>
      </div>
    </section>
    <section class="card">
      <div class="card-h"><?= icon('columns', 16) ?> Ανά ημέρα <span class="muted" style="font-weight:500">· τεμάχια</span></div>
      <?php if (count($rep['days']) < 2): $d = $rep['days'][0] ?? null; ?>
        <div class="empty sm"><?= $d ? $n($d['picked']) . ' τεμάχια · ' . $d['packed'] . ' συσκευασίες · ' . $d['executed'] . ' εκτελέσεις · ' . $d['people'] . ' άτομα' : '' ?><br><small>Επιλέξτε 7 ή 30 ημέρες για την εξέλιξη.</small></div>
      <?php else: ?>
      <div class="ai-bars">
        <?php foreach ($rep['days'] as $d): ?>
          <div class="ai-bar <?= $d['short'] > 0 ? '' : '' ?>" title="<?= e(dt($d['day'] . ' 00:00:00', 'd/m')) ?>: <?= $n($d['picked']) ?> τεμ. · <?= $d['people'] ?> άτομα · <?= $d['packed'] ?> συσκευασίες<?= $d['short'] > 0 ? ' · ' . $n($d['short']) . ' ελλείψεις' : '' ?>"><i style="height:<?= $d['picked'] > 0 ? max(3, (int) round(100 * $d['picked'] / $maxD)) : 0 ?>%"></i><?php if (count($rep['days']) <= 31): ?><small><?= e(date('d', strtotime($d['day']))) ?></small><?php endif; ?></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </section>
  </div>

  <?php if ($user !== null): ?>
  <section class="card">
    <div class="card-h"><?= icon('scan', 16) ?> Picking <span class="muted" style="font-weight:500">· <?= count($rep['batches']) ?> στο διάστημα</span></div>
    <?php if (!$rep['batches']): ?><div class="empty">Δεν μάζεψε picking στο διάστημα.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl compact">
      <thead><tr><th>Picking</th><th>Έναρξη</th><th>Λήξη</th><th class="r">Ενεργός χρόνος</th><th class="r">Τεμάχια</th><th class="r">Τεμ./ώρα</th><th class="r">Λάθη</th><th class="r">Ελλείψεις</th></tr></thead>
      <tbody><?php foreach ($rep['batches'] as $b): ?>
        <tr><td class="nowrap"><a href="/pick/<?= (int) $b['id'] ?>" class="mono"><?= e($b['code'] ?: '#' . $b['id']) ?></a></td>
          <td class="nowrap num"><?= e(dt($b['first'], 'd/m H:i')) ?></td><td class="nowrap num"><?= e(dt($b['last'], 'H:i')) ?></td>
          <td class="r num"><?= $b['secs'] >= 60 ? (int) floor($b['secs'] / 60) . '′' : '<1′' ?></td>
          <td class="r num"><?= $n($b['picked']) ?></td><td class="r num"><b><?= $b['per_hour'] ?? '—' ?></b></td>
          <td class="r num <?= $b['wrong'] ? 'bad-t' : '' ?>"><?= $b['wrong'] ?: '—' ?></td><td class="r num"><?= $b['short'] > 0 ? $n($b['short']) : '—' ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </section>
  <?php if ($all): ?><p><a class="btn ghost sm" href="<?= e('/team?' . http_build_query($base)) ?>">← Όλη η ομάδα</a></p><?php endif; ?>
  <?php endif; ?>
</div>
