<?php
/** @var list<array> $items @var list<array> $done @var list<array> $week @var bool $hold @var list<array> $counts @var array $live @var array $fix */
use App\Controllers\IssuesController as IC;
use App\Services\StockFix as SF;

$ST = \App\Services\Stores::byMtrl(array_column($items, 'mtrl'));   // ενημερωτικό απόθεμα άλλων χώρων

$CST = ['pending' => ['warn', 'Αναμονή έγκρισης'], 'sending' => ['info', 'Αποστολή…'], 'failed' => ['bad', 'Απέτυχε'], 'uncertain' => ['bad', 'Προς έλεγχο'],
    'sent' => ['ok', 'Στάλθηκε'], 'nochange' => ['ok', 'Χωρίς διαφορά'], 'rejected' => ['', 'Απορρίφθηκε']];
$sgn = static fn(float $v) => ($v > 0 ? '+' : '') . SF::q($v);
$canFix = can('stock.adjust');
$noSeries = !$fix['series_minus'] || !$fix['series_plus'];

$IF = static fn(string $k) => \App\Services\ItemFields::show('stock', $k);
$q = static fn($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
$wk = ['n' => 0, 'q' => 0.0];
foreach ($week as $w) {
    $wk['n'] += (int) $w['n'];
    $wk['q'] += (float) $w['q'];
}
$waiting = array_sum(array_column($items, 'waiting'));
?>
<div class="topbar">
  <div><h1>Ελλείψεις &amp; αποκλίσεις</h1><div class="sub">Ό,τι δήλωσαν οι picker ότι λείπει στο ράφι · ελέγξτε τη θέση, διορθώστε το απόθεμα στο SoftOne και κλείστε την απόκλιση</div></div>
  <div class="grow"></div>
  <?php if (can('settings.manage')): ?><a class="btn" href="/settings#picking" title="Ρυθμίσεις"><?= icon('settings', 16) ?><span class="t-hide"> Ρυθμίσεις</span></a><?php endif; ?>
</div>
<div class="content iss">
  <div class="t-only t-sum"><span class="<?= $items ? 'bad-t' : '' ?>"><b><?= count($items) ?></b> είδη προς έλεγχο</span><span><b><?= (int) $waiting ?></b> παραγγελίες περιμένουν</span><span>διόρθωση <b><?= $fix['mode'] === 'auto' ? 'αυτόματα' : 'με έγκριση' ?></b></span></div>
  <div class="iss-kpi">
    <div class="card"><small>Είδη προς έλεγχο</small><b class="num <?= $items ? 'bad-t' : '' ?>"><?= count($items) ?></b></div>
    <div class="card"><small>Παραγγελίες που περιμένουν</small><b class="num"><?= (int) $waiting ?></b></div>
    <div class="card"><small>Δηλώσεις 7 ημερών</small><b class="num"><?= $wk['n'] ?></b><em><?= $q($wk['q']) ?> τεμ. έλειψαν</em></div>
    <div class="card"><small>Διόρθωση στο SoftOne</small><b class="iss-hold <?= $fix['series_minus'] ? 'on' : '' ?>"><?= $fix['mode'] === 'auto' ? 'Αυτόματα' : 'Με έγκριση' ?></b><em><?= e($fix['object']) ?> · <?= $fix['series_minus'] ? 'σειρά ' . $fix['series_minus'] . ($fix['series_plus'] ? ' / ' . $fix['series_plus'] : '') : 'χωρίς σειρά' ?></em></div>
    <div class="card"><small>Πάγωμα ειδών</small><b class="iss-hold <?= $hold ? 'on' : '' ?>"><?= $hold ? 'Ενεργό' : 'Ανενεργό' ?></b><em><?= $hold ? 'δεν δεσμεύονται σε νέες παραγγελίες' : 'δεσμεύονται κανονικά' ?></em></div>
  </div>

  <?= partial('stock/_short_board', ['board' => $board]) ?>

  <?php if ($noSeries && can('settings.manage')): ?>
    <div class="flash warning"><?= icon('alert', 17) ?><span>Δεν έχει οριστεί <?= !$fix['series_minus'] && !$fix['series_plus'] ? 'σειρά' : (!$fix['series_minus'] ? 'σειρά μείωσης' : 'σειρά αύξησης') ?> για τη διόρθωση αποθέματος στο SoftOne· οι μετρήσεις καταγράφονται αλλά δεν στέλνονται.</span> <a class="btn sm" href="/settings?pane=docs#stockfix">Ρυθμίσεις</a></div>
  <?php endif; ?>
  <?php if (!$items): ?>
    <div class="card iss-empty"><span><?= icon('check', 26) ?></span><b>Καμία ανοιχτή απόκλιση</b><small>Όταν ένας picker πατήσει «Λείπει» στο ράφι, το είδος εμφανίζεται εδώ για έλεγχο.</small></div>
  <?php else: ?>
  <div class="iss-list">
    <?php foreach ($items as $i): $iu = $IF('image') ? \App\Services\ItemImages::url($i) : null; ?>
    <section class="card iss-item">
      <div class="iss-h">
        <?php if ($IF('image')): ?><span class="mini-th iss-th"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><?php endif; ?>
        <div class="iss-t">
          <b><?= e($IF('name') ? ($i['name'] ?: $i['code']) : $i['code']) ?></b>
          <small class="muted"><?= e(\App\Services\ItemFields::variant('stock', $i)) ?></small>
          <span class="stk-ids"><?php if ($IF('sku')): ?><span class="sku-t">SKU <?= e($i['code']) ?></span><?php endif; ?><?php if ($IF('bin') && $i['bin']): ?><span class="stk-bin mono"><?= e($i['bin']) ?></span><?php endif; ?></span>
        </div>
        <div class="iss-nums">
          <div><small>Λείπουν</small><b class="num bad-t"><?= $q($i['missing']) ?></b></div>
          <div><small>Σύστημα</small><b class="num"><?= $i['stock'] === null ? '—' : $q($i['stock']) ?></b><?= \App\Services\Stores::chips($ST[$i['mtrl']] ?? null) ?></div>
          <div><small>Περιμένουν</small><b class="num"><?= (int) $i['waiting'] ?></b></div>
        </div>
      </div>
      <ul class="iss-reps">
        <?php foreach ($i['reports'] as $r): ?>
        <li>
          <span class="badge <?= $r['reason'] === 'missing' ? 'bad' : 'warn' ?>"><?= e(IC::reasonLabel($r['reason'])) ?></span>
          <span>Βρέθηκαν <b class="num"><?= $q($r['found']) ?></b> από <?= $q($r['expected']) ?><?= $r['stock_sys'] !== null ? ' · σύστημα τότε ' . $q($r['stock_sys']) : '' ?></span>
          <?php if ($r['note']): ?><em>«<?= e($r['note']) ?>»</em><?php endif; ?>
          <small class="muted"><?= e($r['user_name'] ?: '—') ?> · <?php if ($r['batch_id']): ?><a href="/pick/<?= (int) $r['batch_id'] ?>"><?= e($r['batch_code'] ?: '#' . $r['batch_id']) ?></a> · <?php endif; ?><span title="<?= e(dt($r['created_at'])) ?>"><?= e(ago($r['created_at'])) ?></span></small>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php if ($lc = $live[$i['mtrl']] ?? null): [$t, $lbl] = $CST[$lc['status']]; ?>
      <div class="iss-cnt">
        <div class="iss-cnt-i"><span class="badge <?= $t ?>"><?= e($lbl) ?></span>
          <span>Μετρήθηκαν <b class="num"><?= SF::q((float) $lc['counted']) ?></b> · σύστημα <?= SF::q((float) $lc['system_qty']) ?> · διόρθωση <b class="num <?= (float) $lc['diff'] < 0 ? 'bad-t' : 'ok-t' ?>"><?= $sgn((float) $lc['diff']) ?></b></span>
          <small class="muted"><?= e($lc['user_name'] ?: '—') ?> · <?= e(ago($lc['created_at'])) ?><?= $lc['note'] ? ' · «' . e($lc['note']) . '»' : '' ?><?= $lc['error'] ? ' · ' . e($lc['error']) : '' ?></small></div>
        <?php if ($canFix && in_array($lc['status'], ['pending', 'failed'], true)): ?>
        <div class="iss-cnt-a">
          <?php if (SF::ready((float) $lc['diff'])): ?>
          <form method="post" action="/issues/counts/<?= (int) $lc['id'] ?>/send"><?= csrf_field() ?><button class="btn primary sm"><?= icon('upload', 14) ?> Έγκριση &amp; αποστολή στο SoftOne</button></form>
          <?php else: ?><a class="btn sm" href="/settings?pane=docs#stockfix"><?= icon('settings', 14) ?> Ορισμός σειράς</a><?php endif; ?>
          <form method="post" action="/issues/counts/<?= (int) $lc['id'] ?>/reject"><?= csrf_field() ?><button class="btn ghost sm">Απόρριψη</button></form>
        </div>
        <?php elseif ($lc['status'] === 'uncertain'): ?><a class="btn sm" href="/soft1">Έλεγχος στην οθόνη SoftOne</a><?php endif; ?>
      </div>
      <?php else: ?>
      <form method="post" action="/issues/count" class="iss-res iss-count" data-count data-sys="<?= $i['stock'] === null ? '' : (float) $i['stock'] ?>"><?= csrf_field() ?>
        <input type="hidden" name="mtrl" value="<?= (int) $i['mtrl'] ?>">
        <label class="iss-cin"><span>Μετρήθηκαν στο ράφι</span><input class="input num" name="counted" inputmode="decimal" required placeholder="τεμ." autocomplete="off" data-count-in></label>
        <span class="iss-diff muted" data-count-diff>Γράψτε πόσα βρήκατε· η διαφορά από το σύστημα γίνεται διόρθωση στο SoftOne<?= $fix['mode'] === 'auto' ? ' αμέσως' : ' μετά από έγκριση' ?>.</span>
        <input class="input" name="note" maxlength="200" placeholder="Σημείωση (προαιρετικά)">
        <button class="btn primary"><?= icon('check', 15) ?> Καταχώριση μέτρησης</button>
      </form>
      <details class="iss-alt"><summary>Άλλη επίλυση χωρίς μέτρηση</summary>
        <form method="post" action="/issues/resolve" class="iss-res"><?= csrf_field() ?>
          <input type="hidden" name="mtrl" value="<?= (int) $i['mtrl'] ?>">
          <div class="iss-outs" role="radiogroup" aria-label="Τρόπος επίλυσης">
            <?php foreach (IC::OUTCOMES as $k => [$lbl, $hint]): ?>
            <label title="<?= e($hint) ?>"><input type="radio" name="outcome" value="<?= e($k) ?>" required><span><?= e($lbl) ?></span></label>
            <?php endforeach; ?>
          </div>
          <input class="input" name="note" maxlength="200" placeholder="Σημείωση (π.χ. διόρθωση ΑΠ-123)">
          <button class="btn"><?= icon('check', 15) ?> Κλείσιμο</button>
        </form>
      </details>
      <?php endif; ?>
    </section>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($counts): ?>
  <section class="card iss-done" id="counts">
    <div class="card-h"><?= icon('box', 16) ?> Καταμετρήσεις &amp; διορθώσεις (30 ημέρες) <span class="muted"><?= count($counts) ?></span></div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Είδος</th><th class="num">Μέτρηση</th><th class="num">Σύστημα</th><th class="num">Διόρθωση</th><th>Κατάσταση</th><th>Παραστατικό</th><th>Από</th><th>Πότε</th></tr></thead>
      <tbody>
      <?php foreach ($counts as $c): [$t, $lbl] = $CST[$c['status']] ?? ['', $c['status']]; ?>
        <tr><td><b class="mono"><?= e($c['item_code']) ?></b> <small class="muted"><?= e(trim($c['color'] . ' ' . $c['size'])) ?></small></td>
          <td class="num"><?= SF::q((float) $c['counted']) ?></td>
          <td class="num"><?= $c['system_qty'] === null ? '—' : SF::q((float) $c['system_qty']) ?></td>
          <td class="num <?= (float) $c['diff'] < 0 ? 'bad-t' : ((float) $c['diff'] > 0 ? 'ok-t' : '') ?>"><b><?= $sgn((float) $c['diff']) ?></b></td>
          <td><span class="badge <?= $t ?>" <?= $c['error'] ? 'title="' . e($c['error']) . '"' : '' ?>><?= e($lbl) ?></span></td>
          <td class="mono"><?= e($c['doc'] ?: '—') ?></td>
          <td><?= e($c['user_name'] ?: '—') ?><?= $c['decider_name'] && $c['decided_by'] !== $c['created_by'] ? ' <small class="muted">· ' . e($c['decider_name']) . '</small>' : '' ?></td>
          <td title="<?= e(dt($c['created_at'])) ?>"><?= e(ago($c['created_at'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <?php endif; ?>

  <?php if ($done): ?>
  <section class="card iss-done">
    <div class="card-h"><?= icon('clock', 16) ?> Κλεισμένες (30 ημέρες) <span class="muted"><?= count($done) ?></span></div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Είδος</th><th>Λόγος</th><th class="num">Βρέθηκαν</th><th>Επίλυση</th><th>Από</th><th>Πότε</th></tr></thead>
      <tbody>
      <?php foreach ($done as $d): ?>
        <tr><td><b class="mono"><?= e($d['item_code']) ?></b> <small class="muted"><?= e(trim($d['color'] . ' ' . $d['size'])) ?></small></td>
          <td><?= e(IC::reasonLabel($d['reason'])) ?></td>
          <td class="num"><?= $q($d['found']) ?>/<?= $q($d['expected']) ?></td>
          <td><span class="badge <?= $d['status'] === 'resolved' ? 'ok' : '' ?>"><?= e($d['resolution'] ?: $d['status']) ?></span></td>
          <td><?= e($d['resolver_name'] ?: '—') ?></td>
          <td title="<?= e(dt($d['resolved_at'])) ?>"><?= e(ago($d['resolved_at'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <?php endif; ?>
</div>
