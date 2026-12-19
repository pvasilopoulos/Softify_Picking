<?php
$ST = \App\Services\Stores::byMtrl(array_merge(array_column($items, 'mtrl'), array_column($restock, 'mtrl')));   // ενημερωτικό απόθεμα άλλων χώρων
/** @var array $plan @var array $items @var array $orders @var array $restock @var array $kpi @var array $sum */
$rule = $plan['rule'];
$orderLabel = \App\Services\Fifo::ORDERS[$rule['order']];
$avLabel = ['full' => ['ok', 'Πλήρης'], 'partial' => ['warn', 'Μερική'], 'none' => ['bad', 'Καμία']];
$pc = static fn($a, $b) => $b > 0 ? (int) round(100 * $a / $b) : 0;
$vr = static fn($i) => \App\Services\ItemFields::variant('stock', $i);
$IF = static fn(string $k) => \App\Services\ItemFields::show('stock', $k);
$M = \App\Services\ItemFields::money();
// Κελί είδους σύμφωνα με τις Ρυθμίσεις → Εμφάνιση ειδών
$itemCell = static function (array $i, string $extra = '') use ($IF, $vr): string {
    $iu = $IF('image') ? \App\Services\ItemImages::url($i) : null;
    $ids = ($IF('sku') && $IF('name') ? '<span class="sku-t">SKU ' . e($i['code']) . '</span>' : '') . ($IF('bin') && $i['bin'] ? '<span class="stk-bin mono">' . e($i['bin']) . '</span>' : '') . $extra;
    return '<div class="stk-item">' . ($IF('image') ? '<span class="mini-th">' . ($iu ? '<img src="' . e($iu) . '" alt="" loading="lazy" onerror="this.remove()">' : '') . '</span>' : '')
        . '<div><b>' . e($IF('name') ? $i['name'] : $i['code']) . '</b><small class="muted">' . e($vr($i)) . '</small>' . ($ids !== '' ? '<span class="stk-ids">' . $ids . '</span>' : '') . '</div></div>';
};
$cov = $pc($kpi['got'], $kpi['need']);
$tot = max(1, $kpi['orders']);
?>
<div class="topbar">
  <div><h1>Ανάλυση αποθέματος</h1><div class="sub">Ποιες παραγγελίες καλύπτονται, τι λείπει και τι αξίζει να αναπληρωθεί · απόθεμα από SoftOne, ενημέρωση <?= e(ago($lastSync)) ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="/stock/stores"><?= icon('database', 16) ?> Απόθεμα ανά χώρο</a>
  <a class="btn" href="/stock/export"><?= icon('download', 16) ?> CSV</a>
  <?php if (can('settings.manage')): ?><a class="btn" href="/settings#stock"><?= icon('settings', 16) ?> Κανόνας</a><?php endif; ?>
</div>
<div class="content stk2">
  <div class="stk-hero card">
    <div class="pk-ring" style="--p:<?= $cov ?>"><b class="num"><?= $cov ?>%</b><small>κάλυψη τεμαχίων</small></div>
    <div class="stk-hero-main">
      <div class="stk-cover">
        <div class="pipe-bar">
          <?php foreach (['full' => 'ok', 'partial' => 'warn', 'none' => 'bad'] as $k => $tone): if (!$kpi[$k]) { continue; } ?><a class="pseg tone-<?= $tone ?>" href="/orders?av=<?= $k ?>" style="flex:<?= $kpi[$k] ?>" title="<?= $avLabel[$k][1] ?>: <?= $kpi[$k] ?>"></a><?php endforeach; ?>
        </div>
        <div class="stk-leg">
          <a href="/orders?av=full"><i class="tone-ok"></i><b class="num"><?= $kpi['full'] ?></b> πλήρεις <em><?= $pc($kpi['full'], $tot) ?>%</em></a>
          <a href="/orders?av=partial"><i class="tone-warn"></i><b class="num"><?= $kpi['partial'] ?></b> μερικές <em><?= $pc($kpi['partial'], $tot) ?>%</em></a>
          <a href="/orders?av=none"><i class="tone-bad"></i><b class="num"><?= $kpi['none'] ?></b> χωρίς απόθεμα <em><?= $pc($kpi['none'], $tot) ?>%</em></a>
          <span class="muted">από <?= $kpi['orders'] ?> εκκρεμείς<?= $kpi['batched'] ? ' · + ' . $kpi['batched'] . ' σε picking' : '' ?></span>
        </div>
      </div>
      <div class="stk-kpis">
        <div><small>Έτοιμα για αποστολή</small><b class="num"><?= $M ? money($sum['value_full']) : qty($sum['pcs_full']) ?></b><span><?= $M ? qty($sum['pcs_full']) . ' τεμ.' : 'τεμάχια' ?></span></div>
        <div><small>Είδη σε ζήτηση</small><b class="num"><?= $kpi['items'] ?></b><span><?= qty($kpi['need']) ?> τεμ. ζήτηση</span></div>
        <div class="bad"><small>Είδη με έλλειψη</small><b class="num"><?= $kpi['short'] ?></b><span><?= qty($kpi['short_qty']) ?> τεμ. λείπουν</span></div>
        <div><small>Χωρίς απόθεμα</small><b class="num"><?= $kpi['zero'] ?></b><span>είδη με 0 στο SoftOne</span></div>
        <div class="ok"><small>Ξεκλειδώνονται</small><b class="num"><?= $kpi['unlock'] ?></b><span>παραγγελίες με 1 είδος αναπλήρωσης</span></div>
      </div>
    </div>
  </div>

  <div class="card stk-main">
    <div class="stk-tabs" role="tablist">
      <button type="button" data-stab="items" class="<?= $tab === 'items' ? 'on' : '' ?>"><?= icon('box', 15) ?> Είδη <i><?= $kpi['items'] ?></i></button>
      <button type="button" data-stab="restock" class="<?= $tab === 'restock' ? 'on' : '' ?>"><?= icon('zap', 15) ?> Αναπλήρωση <i class="<?= $kpi['short'] ? 'b' : '' ?>"><?= $kpi['short'] ?></i></button>
      <button type="button" data-stab="orders" class="<?= $tab === 'orders' ? 'on' : '' ?>"><?= icon('orders', 15) ?> Σειρά κατανομής <i><?= count($orders) ?></i></button>
      <button type="button" data-stab="rule" class="<?= $tab === 'rule' ? 'on' : '' ?>"><?= icon('settings', 15) ?> Κανόνας</button>
    </div>

    <!-- Είδη -->
    <div data-spane="items" <?= $tab === 'items' ? '' : 'hidden' ?>>
      <div class="stk-tools">
        <label class="qsearch"><span>⌕</span><input type="search" data-sq placeholder="SKU, είδος, χρώμα, μέγεθος, θέση, παραγγελία…" value="<?= e($q) ?>" autocomplete="off" data-autofocus-key="/"></label>
        <div class="stk-f">
          <button type="button" class="chip on" data-sf="all">Όλα</button>
          <button type="button" class="chip" data-sf="short">Με έλλειψη</button>
          <button type="button" class="chip" data-sf="ok">Καλύπτονται</button>
          <button type="button" class="chip" data-sf="zero">Μηδενικό απόθεμα</button>
        </div>
        <div class="grow"></div>
        <select class="input sm" data-ssort aria-label="Ταξινόμηση">
          <option value="smart">Προτεραιότητα</option><option value="short">Μεγαλύτερη έλλειψη</option><option value="need">Μεγαλύτερη ζήτηση</option>
          <option value="blocked">Περισσότερες παραγγελίες σε αναμονή</option><option value="stock">Μεγαλύτερο απόθεμα</option><option value="code">SKU</option><option value="bin">Θέση</option>
        </select>
        <span class="muted stk-count" data-scount></span>
      </div>
      <div class="tbl-wrap"><table class="tbl stock-tbl">
        <thead><tr><th>Είδος</th><th class="r">Απόθεμα</th><th class="r">Διαθέσιμο</th><th class="r">Ζήτηση</th><th>Κάλυψη</th><th class="r">Έλλειψη</th><th>Κατανομή με τη σειρά</th></tr></thead>
        <tbody data-sbody>
        <?php foreach ($items as $k => $i): $cp = $i['need'] > 0 ? min(100, $pc($i['got'], $i['need'])) : 100;
          $txt = mb_strtolower(implode(' ', [$i['code'], $i['name'], $i['color'], $i['size'], $i['bin'], $i['barcode'], $i['model'], implode(' ', array_column($i['trace'], 'fincode'))])); ?>
          <tr class="<?= $i['short'] > 0 ? 'short' : '' ?>" data-k="<?= $k ?>" data-t="<?= e($txt) ?>" data-short="<?= (float) $i['short'] ?>" data-need="<?= (float) $i['need'] ?>" data-stock="<?= (float) $i['stock'] ?>"
              data-blocked="<?= (int) $i['blocked'] ?>" data-code="<?= e($i['code']) ?>" data-bin="<?= e((string) $i['bin']) ?>">
            <td><?= $itemCell($i, !$i['known'] ? '<span class="badge warn">χωρίς εγγραφή αποθέματος</span>' : '') ?></td>
            <td class="r num"><?= qty($i['stock']) ?><?= \App\Services\Stores::chips($ST[(int) ($i['mtrl'] ?? 0)] ?? null) ?></td>
            <td class="r num"><?= qty($i['start']) ?><?= $i['start'] < $i['stock'] ? '<small class="muted">−' . qty($i['stock'] - $i['start']) . ' ασφ.</small>' : '' ?></td>
            <td class="r num"><b><?= qty($i['need']) ?></b><small class="muted"><?= count($i['trace']) ?> παρ.</small></td>
            <td class="stk-cov"><i class="rbar <?= $cp >= 100 ? '' : ($cp > 0 ? 'w' : 'z') ?>"><i style="width:<?= $cp ?>%"></i></i><small class="num"><?= qty($i['got']) ?>/<?= qty($i['need']) ?></small></td>
            <td class="r num"><?= $i['short'] > 0 ? '<b class="bad-t">−' . qty($i['short']) . '</b>' . ($i['unlock'] ? '<small class="ok-t">ξεκλειδώνει ' . $i['unlock'] . '</small>' : '') : '<span class="ok-t">✓</span>' ?></td>
            <td><div class="flow<?= count($i['trace']) > 6 ? ' clip' : '' ?>">
              <?php foreach ($i['trace'] as $t): $cls = $t['got'] >= $t['need'] ? 'ok' : ($t['got'] > 0 ? 'warn' : 'bad'); ?>
                <a class="fl <?= $cls ?>" href="/orders?q=<?= rawurlencode((string) $t['fincode']) ?>" title="#<?= $t['step'] ?> · πριν: <?= qty($t['before']) ?> διαθέσιμα"><b><?= e($t['fincode']) ?></b><?= $t['packed'] ? ' 📦' : ($t['status'] === 'batched' ? ' ▣' : '') ?> <?= qty($t['got']) ?>/<?= qty($t['need']) ?><?= $t['released'] ? ' ↩' : '' ?></a>
              <?php endforeach; ?>
              <?php if (count($i['trace']) > 6): ?><button type="button" class="fl more" data-more>+<?= count($i['trace']) - 6 ?></button><?php endif; ?>
            </div></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="empty sm" data-sempty hidden>Κανένα είδος δεν ταιριάζει στην αναζήτηση.</div>
      <?php if (!$items): ?><div class="empty sm">Δεν υπάρχουν εκκρεμείς γραμμές.</div><?php endif; ?>
      <div class="f-hint">Οι παραγγελίες κάθε είδους φαίνονται με τη σειρά που πήραν απόθεμα (<b>πήρε/ζητούσε</b>). 📦 = συσκευάστηκε, ▣ = σε batch, ↩ = επέστρεψε το απόθεμα. Περάστε το ποντίκι για το διαθέσιμο πριν από κάθε παραγγελία.</div>
    </div>

    <!-- Αναπλήρωση -->
    <div data-spane="restock" <?= $tab === 'restock' ? '' : 'hidden' ?>>
      <div class="stk-intro"><?= icon('zap', 16) ?><span>Τα είδη που λείπουν, ταξινομημένα κατά <b>όφελος</b>: πόσες παραγγελίες γίνονται αμέσως πλήρεις αν έρθει μόνο αυτό το είδος, και πόση αξία αποδεσμεύεται.</span></div>
      <div class="tbl-wrap"><table class="tbl stock-tbl">
        <thead><tr><th>#</th><th>Είδος</th><th class="r">Απόθεμα</th><th class="r">Ζήτηση</th><th class="r">Χρειάζονται</th><th class="r">Περιμένουν</th><th class="r">Ξεκλειδώνει</th><?php if ($M): ?><th class="r">Αξία</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($restock as $n => $i): ?>
          <tr class="<?= $i['unlock'] ? 'hot' : '' ?>">
            <td class="muted num"><?= $n + 1 ?></td>
            <td><?= $itemCell($i) ?></td>
            <td class="r num"><?= qty($i['stock']) ?><?= \App\Services\Stores::chips($ST[$i['mtrl'] ?? 0] ?? null) ?></td>
            <td class="r num"><?= qty($i['need']) ?></td>
            <td class="r num"><b class="bad-t">+<?= qty($i['short']) ?></b></td>
            <td class="r num"><a href="/orders?q=<?= rawurlencode((string) $i['code']) ?>"><?= (int) $i['blocked'] ?> παρ.</a></td>
            <td class="r num"><?= $i['unlock'] ? '<span class="badge ok">' . $i['unlock'] . ' πλήρεις</span>' : '<span class="muted">—</span>' ?></td>
            <?php if ($M): ?><td class="r num"><?= $i['unlock_val'] > 0 ? money($i['unlock_val']) : '<span class="muted">—</span>' ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if (!$restock): ?><div class="empty sm">Δεν λείπει κανένα είδος 🎉</div><?php endif; ?>
    </div>

    <!-- Σειρά κατανομής -->
    <div data-spane="orders" <?= $tab === 'orders' ? '' : 'hidden' ?>>
      <div class="stk-tools">
        <label class="qsearch"><span>⌕</span><input type="search" data-oq placeholder="Παραγγελία ή πελάτης…" autocomplete="off"></label>
        <div class="stk-f">
          <button type="button" class="chip on" data-of="all">Όλες</button>
          <button type="button" class="chip" data-of="full">Πλήρεις</button>
          <button type="button" class="chip" data-of="partial">Μερικές</button>
          <button type="button" class="chip" data-of="none">Καμία</button>
          <button type="button" class="chip" data-of="batched">Σε picking</button>
        </div>
      </div>
      <div class="tbl-wrap"><table class="tbl stock-tbl">
        <thead><tr><th>#</th><th>Παραγγελία</th><th>Κατάσταση</th><th>Ημερομηνία</th><th>Πελάτης</th><?php if ($M): ?><th class="r">Αξία</th><?php endif; ?><th>Κάλυψη</th><th>Διαθεσιμότητα</th></tr></thead>
        <tbody data-obody>
        <?php foreach ($orders as $o): [$c, $l] = $avLabel[$o['av']]; $cp = $o['need'] > 0 ? min(100, $pc($o['got'], $o['need'])) : 0; ?>
          <tr data-av="<?= e($o['av']) ?>" data-st="<?= e($o['status']) ?>" data-t="<?= e(mb_strtolower($o['fincode'] . ' ' . $o['customer_name'])) ?>">
            <td class="muted num"><?= $o['step'] ?></td>
            <td><a href="/orders?q=<?= rawurlencode((string) $o['fincode']) ?>"><b><?= e($o['fincode']) ?></b></a><?= $o['priority'] ? ' <span class="badge bad">Επείγον</span>' : '' ?><?= (float) $o['cod_amount'] > 0 ? ' <span class="badge">ΑΤ</span>' : '' ?></td>
            <td><?= $o['packed_at'] ? '<span class="badge info">Συσκευάστηκε</span>' : ($o['status'] === 'batched' ? '<span class="badge">Σε batch</span>' : '<span class="muted">Εκκρεμής</span>') ?></td>
            <td class="muted"><?= e(dt($o['trndate'])) ?></td><td><?= e($o['customer_name']) ?></td>
            <?php if ($M): ?><td class="r num"><?= money((float) $o['val']) ?></td><?php endif; ?>
            <td class="stk-cov"><i class="rbar <?= $cp >= 100 ? '' : ($cp > 0 ? 'w' : 'z') ?>"><i style="width:<?= $cp ?>%"></i></i><small class="num"><?= qty($o['got']) ?>/<?= qty($o['need']) ?></small></td>
            <td><span class="badge <?= $c ?>"><?= $l ?></span><?= $o['short_items'] ? ' <small class="muted">λείπ' . ($o['short_items'] === 1 ? 'ει 1 είδος' : 'ουν ' . $o['short_items'] . ' είδη') . '</small>' : '' ?><?= $o['released'] ? ' <small class="muted">↩ επέστρεψε το απόθεμα</small>' : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>

    <!-- Κανόνας -->
    <div data-spane="rule" <?= $tab === 'rule' ? '' : 'hidden' ?>>
      <div class="rule-chips">
        <span><small>Σειρά κατανομής</small><b><?= e($orderLabel) ?></b></span>
        <span><small>Προτεραιότητες</small><b><?= $rule['boosts'] ? e(implode(', ', array_map(static fn($b) => \App\Services\Fifo::BOOSTS[$b][0] ?? $b, $rule['boosts']))) : '—' ?></b></span>
        <span><small>Απόθεμα ασφαλείας</small><b><?= (int) $rule['reserve'] ?> τεμ.<?= $rule['reserve_pct'] ? ' + ' . (int) $rule['reserve_pct'] . '%' : '' ?> / είδος</b></span>
        <span><small>Ελάχιστη κάλυψη</small><b><?= $rule['all_or_nothing'] ? 'Όλα ή τίποτα' : ($rule['min_cover'] ? (int) $rule['min_cover'] . '%' : '—') ?></b></span>
        <?php if ($rule['min_partial_value'] > 0): ?><span><small>Ελάχ. αξία μερικής</small><b><?= money($rule['min_partial_value']) ?></b></span><?php endif; ?>
        <span><small>Δέσμευση στην Εκτέλεση</small><b><?= e(\App\Services\Execute::RESERVE[$reserveMode]) ?></b></span>
        <span><small>Μετασχηματισμός</small><b><?= $convertMode === 'batch' ? 'Στο τέλος του batch' : 'Αμέσως' ?></b></span>
      </div>
      <ol class="algo">
        <li><b>Διαθέσιμο είδους</b> = απόθεμα SoftOne (τελευταίος συγχρονισμός) − απόθεμα ασφαλείας. Ό,τι εκτελέστηκε ήδη στο SoftOne έχει αφαιρεθεί από το απόθεμα του SoftOne.</li>
        <li><b>Σειρά παραγγελιών:</b> πρώτα <?= $rule['strict'] ? 'όσες έχουν ήδη <b>συσκευαστεί</b>' : 'όσες είναι ήδη <b>σε batch</b>' ?>, μετά οι προτεραιότητες, μετά «<?= e($orderLabel) ?>» και ημερομηνία παραγγελίας.</li>
        <li><b>Κατανομή:</b> για κάθε παραγγελία με τη σειρά, κάθε γραμμή παίρνει min(ζητούμενα, ό,τι έχει μείνει)· το υπόλοιπο μειώνεται για τις επόμενες.</li>
        <li><b>Αποτέλεσμα:</b> Πλήρης = όλες οι γραμμές καλύπτονται · Μερική = κάποιες · Καμία = καμία.<?= $rule['min_cover'] > 0 ? ' Μια ανοιχτή παραγγελία κάτω από την ελάχιστη κάλυψη <b>επιστρέφει</b> ό,τι πήρε, ώστε να το πάρουν οι επόμενες.' : '' ?></li>
        <li><b>Στην Εκτέλεση:</b> <?= ['none' => 'εκτελείται η ποσότητα που μαζεύτηκε, ανεξάρτητα από το απόθεμα.', 'lines' => 'εκτελούνται μόνο οι ποσότητες που κατανεμήθηκαν· τα υπόλοιπα μένουν ανοιχτά στην παραγγελία του SoftOne.', 'strict' => 'μια παραγγελία με είδος που δεν της κατανεμήθηκε πλήρως <b>δεν εκτελείται</b>.'][$reserveMode] ?></li>
        <li>Ο υπολογισμός ξαναγίνεται σε κάθε συγχρονισμό, όταν δημιουργείται/αποδεσμεύεται batch και όταν αλλάζει ο κανόνας.</li>
      </ol>
    </div>
  </div>
</div>
<script>
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); }, $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var norm = function (t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  // καρτέλες (με μνήμη στο URL)
  $$('[data-stab]').forEach(function (b) {
    b.addEventListener('click', function () {
      $$('[data-stab]').forEach(function (x) { x.classList.toggle('on', x === b); });
      $$('[data-spane]').forEach(function (p) { p.hidden = p.dataset.spane !== b.dataset.stab; });
      var u = new URL(location.href); u.searchParams.set('tab', b.dataset.stab); history.replaceState(null, '', u);
    });
  });
  // είδη: αναζήτηση, φίλτρα, ταξινόμηση
  var body = $('[data-sbody]'), rows = $$('tr', body), sq = $('[data-sq]'), sf = 'all';
  rows.forEach(function (r) { r._t = norm(r.dataset.t); });
  function applyItems() {
    var w = norm(sq.value.trim()).split(/\s+/).filter(Boolean), n = 0;
    rows.forEach(function (r) {
      var s = +r.dataset.short, ok = (sf === 'all' || (sf === 'short' && s > 0) || (sf === 'ok' && s <= 0) || (sf === 'zero' && +r.dataset.stock <= 0))
        && w.every(function (x) { return r._t.indexOf(x) >= 0; });
      r.hidden = !ok; if (ok) { n++; }
    });
    $('[data-scount]').textContent = n + ' / ' + rows.length + ' είδη';
    $('[data-sempty]').hidden = n > 0 || !rows.length;
  }
  function sortItems(k) {
    var num = function (r, a) { return +r.dataset[a]; };
    var f = {
      smart: function (a, b) { return +a.dataset.k - +b.dataset.k; },
      short: function (a, b) { return num(b, 'short') - num(a, 'short'); },
      need: function (a, b) { return num(b, 'need') - num(a, 'need'); },
      blocked: function (a, b) { return num(b, 'blocked') - num(a, 'blocked') || num(b, 'short') - num(a, 'short'); },
      stock: function (a, b) { return num(b, 'stock') - num(a, 'stock'); },
      code: function (a, b) { return a.dataset.code.localeCompare(b.dataset.code, 'el', { numeric: true }); },
      bin: function (a, b) { return (a.dataset.bin || '~').localeCompare(b.dataset.bin || '~', 'el', { numeric: true }); }
    }[k];
    rows.slice().sort(f).forEach(function (r) { body.appendChild(r); });
  }
  if (sq) {
    sq.addEventListener('input', applyItems);
    sq.addEventListener('keydown', function (e) { if (e.key === 'Escape') { sq.value = ''; applyItems(); } });
    $$('[data-sf]').forEach(function (b) { b.addEventListener('click', function () { sf = b.dataset.sf; $$('[data-sf]').forEach(function (x) { x.classList.toggle('on', x === b); }); applyItems(); }); });
    $('[data-ssort]').addEventListener('change', function (e) { sortItems(e.target.value); });
    applyItems();
  }
  document.addEventListener('click', function (e) { var m = e.target.closest('[data-more]'); if (m) { m.parentNode.classList.remove('clip'); m.remove(); } });
  // σειρά κατανομής: αναζήτηση & φίλτρα
  var orows = $$('[data-obody] tr'), oq = $('[data-oq]'), of = 'all';
  orows.forEach(function (r) { r._t = norm(r.dataset.t); });
  function applyOrders() {
    var w = norm(oq.value.trim());
    orows.forEach(function (r) {
      r.hidden = !((of === 'all' || (of === 'batched' ? r.dataset.st === 'batched' : r.dataset.av === of && r.dataset.st === 'open')) && (!w || r._t.indexOf(w) >= 0));
    });
  }
  if (oq) {
    oq.addEventListener('input', applyOrders);
    $$('[data-of]').forEach(function (b) { b.addEventListener('click', function () { of = b.dataset.of; $$('[data-of]').forEach(function (x) { x.classList.toggle('on', x === b); }); applyOrders(); }); });
  }
})();
</script>
