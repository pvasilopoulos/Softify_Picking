<?php
/**
 * Αναπλήρωση της αποθήκης από άλλους χώρους.
 * @var list<array> $rows @var array $kpi @var array $cfg @var ?array $tr @var list<array> $trRecent @var ?string $lastSync
 */
use App\Services\Stores;

$vr = static fn($i) => \App\Services\ItemFields::variant('stock', $i);
$q = static fn($v) => qty((float) $v);
$canTr = $tr !== null && $tr['blocker'] === null;
$trSt = ['sent' => ['ok', 'Δημιουργήθηκε'], 'sending' => ['warn', 'Σε αποστολή'], 'uncertain' => ['warn', 'Προς έλεγχο'], 'failed' => ['bad', 'Απέτυχε'], 'pending' => ['', 'Σε αναμονή'], 'cancelled' => ['', 'Ακυρώθηκε']];
$n = 0;
?>
<div class="topbar">
  <div><h1>Αναπλήρωση</h1><div class="sub">Είδη που λείπουν ή τελειώνουν στην <?= e(Stores::mainName()) ?> και υπάρχουν σε άλλον χώρο · από SoftOne, ενημέρωση <?= e(ago($lastSync)) ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="/stock/stores"><?= icon('database', 16) ?><span class="t-hide"> Απόθεμα ανά χώρο</span></a>
</div>
<div class="content rp">
  <?= partial('partials/flashes') ?>
  <div class="t-sum rp-sum">
    <span><b class="num"><?= $kpi['items'] ?></b> είδη</span>
    <span><b class="num"><?= $q($kpi['qty']) ?></b> τεμ. προς μεταφορά</span>
    <?php if ($kpi['orders']): ?><span class="bad-t"><b class="num"><?= $kpi['orders'] ?></b> λείπουν για παραγγελίες</span><?php endif; ?>
    <?php if ($kpi['low']): ?><span><b class="num"><?= $kpi['low'] ?></b> κάτω από το ελάχιστο</span><?php endif; ?>
    <?php foreach ($kpi['stores'] as $sc => $sq): ?><span class="muted">από <?= e(Stores::label((string) $sc)) ?>: <b><?= $q($sq) ?></b></span><?php endforeach; ?>
  </div>

  <?php if ($tr === null): ?>
    <div class="flash info"><?= icon('info', 17) ?><span>Βλέπετε τις προτάσεις· για να δημιουργήσετε ενδοδιακίνηση χρειάζεται το δικαίωμα «Ενδοδιακίνηση αποθέματος».</span></div>
  <?php elseif ($tr['blocker']): ?>
    <div class="flash warning"><?= icon('alert', 17) ?><span><?= e($tr['blocker']) ?></span><?php if (can('settings.manage')): ?> <a class="btn sm" href="/settings?pane=docs">Ρυθμίσεις</a><?php endif; ?></div>
  <?php endif; ?>

  <?php if (!$rows): ?>
    <div class="card iss-empty"><span><?= icon('check', 26) ?></span><b>Δεν χρειάζεται αναπλήρωση</b><small>Όλα τα είδη έχουν αρκετό απόθεμα στην <?= e(Stores::mainName()) ?>, ή δεν υπάρχουν σε άλλον χώρο.</small></div>
  <?php else: ?>
  <form method="post" action="/stock/transfers" class="card rp-card" data-rp>
    <?= csrf_field() ?><input type="hidden" name="back" value="/stock/replenish">
    <div class="card-h rp-h">
      <?php if ($canTr): ?><label class="rp-all"><input type="checkbox" data-rp-all checked aria-label="Επιλογή όλων"></label><?php endif; ?>
      <nav class="pchips rp-f">
        <button type="button" class="pchip on" data-rp-f="all">Όλα <b><?= count($rows) ?></b></button>
        <?php if ($kpi['orders']): ?><button type="button" class="pchip" data-rp-f="orders">Για παραγγελίες <b><?= $kpi['orders'] ?></b></button><?php endif; ?>
        <?php if ($kpi['low']): ?><button type="button" class="pchip" data-rp-f="low">Κάτω από ελάχιστο <b><?= $kpi['low'] ?></b></button><?php endif; ?>
        <?php foreach (array_keys($kpi['stores']) as $sc): ?><button type="button" class="pchip" data-rp-f="s<?= e((string) $sc) ?>">Από <?= e(Stores::label((string) $sc)) ?></button><?php endforeach; ?>
      </nav>
    </div>
    <div class="rp-list">
      <?php foreach ($rows as $r): foreach ($r['plan'] as $p): $i = $n++; ?>
      <div class="rp-row" data-rp-row data-why="<?= e($r['why']) ?>" data-from="s<?= e($p['from']) ?>">
        <?php if ($canTr): ?><label class="rp-chk"><input type="checkbox" name="tl[<?= $i ?>][on]" value="1" checked data-rp-on></label><?php endif; ?>
        <input type="hidden" name="tl[<?= $i ?>][mtrl]" value="<?= (int) $r['mtrl'] ?>"><input type="hidden" name="tl[<?= $i ?>][from]" value="<?= e($p['from']) ?>">
        <span class="rbin mono"><?= e($r['bin'] ?: '—') ?></span>
        <div class="rp-i"><b><?= e($r['name'] ?: $r['code']) ?></b>
          <small><?= e($vr($r)) ?> · <span class="mono"><?= e($r['code']) ?></span></small>
          <small class="rp-why"><?php if ($r['why'] === 'orders'): ?><span class="badge bad">λείπουν <?= $q($r['short'] - $r['moving']) ?> για παραγγελίες</span><?php else: ?><span class="badge warn">κάτω από το ελάχιστο</span><?php endif; ?>
            <span class="muted">αποθήκη <?= $q($r['main']) ?> · ζήτηση <?= $q($r['need']) ?> · <?= $q($r['sold']) ?> πωλήσεις / <?= (int) $cfg['window'] ?> ημ.</span>
            <?php if ($r['moving'] > 0): ?><span class="badge info"><?= $q($r['moving']) ?> ήδη σε μεταφορά</span><?php endif; ?></small>
        </div>
        <div class="rp-from"><small>από</small><b><?= e(Stores::label($p['from'])) ?></b><small class="muted">έχει <?= $q($p['have']) ?></small></div>
        <label class="rp-q"><input class="input num" name="tl[<?= $i ?>][qty]" value="<?= $q($p['qty']) ?>" inputmode="decimal" <?= $canTr ? '' : 'readonly' ?> aria-label="Τεμάχια προς μεταφορά"><small>τεμ.</small></label>
      </div>
      <?php endforeach; endforeach; ?>
    </div>
    <?php if ($canTr): ?>
    <div class="rp-foot">
      <input class="input" name="note" maxlength="200" placeholder="Σημείωση (προαιρετικά)">
      <span class="muted" data-rp-sel></span>
      <button class="btn primary" data-rp-go onclick="return confirm('Δημιουργία ενδοδιακινήσεων στο SoftOne για τα επιλεγμένα είδη; Ένα παραστατικό ανά χώρο προέλευσης.')"><?= icon('truck', 16) ?> Δημιουργία ενδοδιακινήσεων</button>
    </div>
    <?php endif; ?>
  </form>
  <?php endif; ?>

  <div class="ai-two">
    <?php if ($trRecent): ?>
    <section class="card">
      <div class="card-h"><?= icon('truck', 16) ?> Τελευταίες ενδοδιακινήσεις</div>
      <div class="tbl-wrap"><table class="tbl compact"><tbody>
        <?php foreach (array_slice($trRecent, 0, 8) as $t): $s = $trSt[$t['status']] ?? ['', $t['status']]; ?>
        <tr><td class="nowrap"><?= e(ago($t['created_at'])) ?></td><td><?= e(Stores::label((string) $t['from_store'])) ?> → <?= e(Stores::label((string) $t['to_store'])) ?></td>
          <td class="r num"><?= $q($t['qty']) ?> τεμ.</td><td><span class="badge <?= $s[0] ?>"><?= e($s[1]) ?></span> <span class="mono"><?= e((string) $t['doc']) ?></span></td>
          <td class="r"><a class="btn ghost sm" href="/stock/transfers/<?= (int) $t['id'] ?>/print" target="_blank" title="Λίστα συλλογής για τον χώρο προέλευσης"><?= icon('printer', 14) ?></a></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
    </section>
    <?php endif; ?>
    <?php if (can('settings.manage')): ?>
    <section class="card t-hide">
      <div class="card-h"><?= icon('sliders', 16) ?> Κανόνας αναπλήρωσης</div>
      <form method="post" action="/stock/replenish/settings" class="ai-pad cc-forms"><?= csrf_field() ?>
        <div class="cc-inline">
          <label class="f"><span>Ελάχιστο στην αποθήκη</span><span class="unit-in"><input class="input num" type="number" name="repl_min" min="0" max="1000" value="<?= (int) $cfg['min'] ?>"><em>τεμ.</em></span></label>
          <label class="f"><span>Κάλυψη πωλήσεων</span><span class="unit-in"><input class="input num" type="number" name="repl_days" min="1" max="90" value="<?= (int) $cfg['days'] ?>"><em>ημέρες</em></span></label>
        </div>
        <div class="cc-inline">
          <label class="f"><span>Πωλήσεις από τις τελευταίες</span><span class="unit-in"><input class="input num" type="number" name="repl_window" min="7" max="180" value="<?= (int) $cfg['window'] ?>"><em>ημέρες</em></span></label>
          <label class="f"><span>Να μένουν στον χώρο προέλευσης</span><span class="unit-in"><input class="input num" type="number" name="repl_keep" min="0" max="100" value="<?= (int) $cfg['keep'] ?>"><em>τεμ.</em></span></label>
        </div>
        <label class="f toggle"><input type="checkbox" name="repl_sold_only" value="1" <?= $cfg['sold_only'] ? 'checked' : '' ?>><span><b>Μόνο είδη που πουλήθηκαν</b><small>Είδη χωρίς πωλήσεις στο διάστημα προτείνονται μόνο αν λείπουν για παραγγελία.</small></span></label>
        <small class="muted">Στόχος = το μεγαλύτερο από το ελάχιστο και τις πωλήσεις ημέρας × ημέρες κάλυψης. Όταν το ελεύθερο απόθεμα της αποθήκης (μετά τις εκκρεμείς παραγγελίες) πέφτει κάτω από το ελάχιστο, προτείνεται μεταφορά ως τον στόχο. Για βιτρίνα μένουν τα τεμάχια που ορίζετε, εκτός αν λείπουν για παραγγελία. Οι χώροι προέλευσης και η σειρά του παραστατικού ορίζονται στις Ρυθμίσεις → Παραστατικά.</small>
        <div><button class="btn primary">Αποθήκευση</button></div>
      </form>
    </section>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  var f = document.querySelector('[data-rp]'); if (!f) { return; }
  var rows = [].slice.call(f.querySelectorAll('[data-rp-row]')), all = f.querySelector('[data-rp-all]'), sel = f.querySelector('[data-rp-sel]'), go = f.querySelector('[data-rp-go]');
  function vis(r) { return !r.hidden; }
  function count() {
    var n = 0, q = 0;
    rows.forEach(function (r) { var c = r.querySelector('[data-rp-on]'); if (c && c.checked && vis(r)) { n++; q += parseFloat(String(r.querySelector('.rp-q input').value).replace(',', '.')) || 0; } });
    if (sel) { sel.textContent = n + ' γραμμές · ' + q + ' τεμ.'; }
    if (go) { go.disabled = n === 0; }
  }
  f.addEventListener('click', function (e) {
    var b = e.target.closest('[data-rp-f]'); if (!b) { return; }
    f.querySelectorAll('[data-rp-f]').forEach(function (x) { x.classList.toggle('on', x === b); });
    var k = b.dataset.rpF;
    rows.forEach(function (r) { r.hidden = !(k === 'all' || r.dataset.why === k || r.dataset.from === k); });
    count();
  });
  f.addEventListener('change', function (e) {
    if (e.target === all) { rows.forEach(function (r) { if (vis(r)) { var c = r.querySelector('[data-rp-on]'); if (c) { c.checked = all.checked; } } }); }
    count();
  });
  f.addEventListener('input', count);
  // Κρυμμένες γραμμές (φίλτρο) δεν στέλνονται
  f.addEventListener('submit', function () { rows.forEach(function (r) { if (!vis(r)) { var c = r.querySelector('[data-rp-on]'); if (c) { c.checked = false; } } }); });
  count();
})();
</script>
