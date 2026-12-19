<?php
/** @var array<string,string> $stores @var string $main @var list<array> $rows @var array $kpi @var ?string $lastSync */
$IF = static fn(string $k) => \App\Services\ItemFields::show('stock', $k);
$vr = static fn($i) => \App\Services\ItemFields::variant('stock', $i);
$pc = static fn($a, $b) => $b > 0 ? round(100 * $a / $b, 1) : 0;
$mains = $mains ?? [$main];
$multi = count($mains) > 1;   // πολλοί χώροι κατανομής: στήλη ο καθένας + «m» = το άθροισμά τους
$all = ['m' => [$multi ? 'Σύνολο κατανομής' : \App\Services\Stores::mainName(), $main, $kpi['main']]];
foreach ($stores as $c => $label) {
    $all['s' . $c] = [$label, $c, $kpi['stores'][$c]];
}
$parts = $multi ? array_diff_key($all, ['m' => 1]) : $all;   // για μπάρα κατανομής / ποσοστά χωρίς διπλομέτρημα
$tone = static function (string $k) use ($all): int {
    return array_search($k, array_keys($all), true) % 5;
};
$totQ = max(0.0001, array_sum(array_map(static fn($x) => $x[2]['qty'], $parts)));
?>
<div class="topbar">
  <div><h1>Απόθεμα ανά χώρο</h1><div class="sub">Κάθε χώρος χωριστά, με τη ζήτηση των εκκρεμών παραγγελιών · από SoftOne, ενημέρωση <?= e(ago($lastSync)) ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="/stock"><?= icon('box', 16) ?> Ανάλυση αποθέματος</a>
  <a class="btn" href="/stock/stores/export"><?= icon('download', 16) ?> CSV</a>
  <?php if (can('settings.manage')): ?><a class="btn" href="/settings#stores"><?= icon('settings', 16) ?> Χώροι</a><?php endif; ?>
</div>
<div class="content sr">
  <?php if (!$stores): ?>
    <div class="notice info"><?= icon('info', 16) ?> Δεν έχουν έρθει ακόμη άλλοι χώροι από το SoftOne. Προσθέστε στα DETAILS της υπηρεσίας παραγγελιών πεδία <code>Qty&lt;χώρος&gt;</code> (π.χ. <code>Qty2000</code>) και θα εμφανιστούν μετά τον επόμενο συγχρονισμό.</div>
  <?php endif; ?>

  <div class="sr-kpis">
    <?php foreach ($all as $k => [$label, $code, $s]): ?>
      <button type="button" class="sr-kpi card t<?= $tone($k) ?>" data-sr-store="<?= e($k) ?>" title="Μόνο είδη με απόθεμα σε αυτόν τον χώρο">
        <span class="sr-kpi-h"><i></i><b><?= e($label) ?></b><small class="mono"><?= $k === 'm' ? (($multi ? 'Qty ' : 'Qty') . e($code) . ' · κατανομή') : 'Qty' . e($code) . (in_array((string) $code, $mains, true) ? ' · κατανομή' : ' · ενημερωτικό') ?></small></span>
        <span class="sr-kpi-n num"><?= qty($s['qty']) ?><small>τεμ.</small></span>
        <span class="sr-kpi-f"><span class="num"><?= (int) $s['items'] ?></span> είδη με απόθεμα · <span class="num"><?= $pc($s['qty'], $totQ) ?>%</span> του συνόλου</span>
      </button>
    <?php endforeach; ?>
    <button type="button" class="sr-kpi card hot" data-sr-filter-go="transfer" title="Εκκρεμή είδη που λείπουν από την αποθήκη αλλά υπάρχουν σε άλλον χώρο">
      <span class="sr-kpi-h"><?= icon('truck', 15) ?><b>Καλύπτονται από άλλον χώρο</b></span>
      <span class="sr-kpi-n num"><?= (int) $kpi['cover'] ?><small>είδη</small></span>
      <span class="sr-kpi-f"><span class="num"><?= qty($kpi['cover_qty']) ?></span> από <span class="num"><?= qty($kpi['short']) ?></span> τεμ. έλλειψης θα κάλυπτε μια μεταφορά</span>
    </button>
  </div>

  <div class="card sr-dist">
    <div class="sr-dist-h"><b>Κατανομή αποθέματος</b><span class="muted num"><?= qty($kpi['total']) ?> τεμ. σε <?= (int) $kpi['items'] ?> παραλλαγές</span><div class="grow"></div>
      <span class="muted">Ζήτηση εκκρεμών: <b class="num"><?= qty($kpi['need']) ?></b> τεμ. · έλλειψη αποθήκης <b class="num bad-t"><?= qty($kpi['short']) ?></b></span></div>
    <div class="sr-bar">
      <?php foreach ($parts as $k => [$label, $code, $s]): if ($s['qty'] <= 0) { continue; } ?><span class="t<?= $tone($k) ?>" style="flex:<?= $s['qty'] ?>" title="<?= e($label) ?>: <?= qty($s['qty']) ?> τεμ."></span><?php endforeach; ?>
    </div>
    <div class="sr-leg"><?php foreach ($parts as $k => [$label, $code, $s]): ?><span><i class="t<?= $tone($k) ?>"></i><?= e($label) ?> <b class="num"><?= qty($s['qty']) ?></b></span><?php endforeach; ?></div>
  </div>

  <div class="card sr-card">
    <div class="sr-tools">
      <label class="qsearch"><span>⌕</span><input type="search" data-sr-q placeholder="SKU, είδος, χρώμα, μέγεθος, θέση, barcode…" autocomplete="off" aria-label="Αναζήτηση" data-autofocus-key="/"></label>
      <div class="stk-f" data-sr-filter role="group" aria-label="Φίλτρο">
        <button type="button" class="chip on" data-f="all">Όλα</button>
        <button type="button" class="chip" data-f="transfer">Έλλειψη που υπάρχει αλλού <span class="n num"><?= (int) $kpi['cover'] ?></span></button>
        <button type="button" class="chip" data-f="only">Μόνο εκτός αποθήκης <span class="n num"><?= (int) $kpi['only'] ?></span></button>
        <button type="button" class="chip" data-f="need">Με ζήτηση</button>
        <?php if ($kpi['neg']): ?><button type="button" class="chip" data-f="neg">Αρνητικό <span class="n num"><?= (int) $kpi['neg'] ?></span></button><?php endif; ?>
      </div>
      <div class="grow"></div>
      <span class="muted num" data-sr-count></span>
    </div>
    <div class="tbl-wrap"><table class="tbl sr-tbl">
      <thead><tr>
        <th data-sort="code">Είδος</th>
        <?php foreach ($all as $k => [$label, $code]): ?><th class="r" data-sort="<?= e($k) ?>"><span class="sr-th"><i class="t<?= $tone($k) ?>"></i><?= e($label) ?></span></th><?php endforeach; ?>
        <th class="r" data-sort="total">Σύνολο</th>
        <th class="r" data-sort="need">Ζήτηση</th>
        <th class="r" data-sort="short">Έλλειψη</th>
        <th>Από άλλο χώρο</th>
      </tr></thead>
      <tbody data-sr-body>
      <?php foreach ($rows as $i): $iu = $IF('image') ? \App\Services\ItemImages::url($i) : null;
        $txt = mb_strtolower(implode(' ', [$i['code'], $i['name'], $i['color'], $i['size'], $i['bin'], $i['barcode'], $i['model']]));
        $from = array_filter($i['stores'], static fn($q) => $q > 0); arsort($from); ?>
        <tr class="<?= $i['transfer'] > 0 ? 'sr-hot' : '' ?>" data-t="<?= e($txt) ?>" data-code="<?= e($i['code']) ?>" data-m="<?= $i['main'] ?>"
            <?php foreach ($i['stores'] as $c => $q): ?>data-s<?= e((string) $c) ?>="<?= $q ?>" <?php endforeach; ?>data-total="<?= $i['total'] ?>" data-need="<?= $i['need'] ?>" data-short="<?= $i['short'] ?>" data-transfer="<?= $i['transfer'] ?>" data-other="<?= $i['other'] ?>">
          <td><div class="stk-item">
            <?php if ($IF('image')): ?><span class="mini-th"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><?php endif; ?>
            <div><b><?= e($IF('name') && $i['name'] !== '' ? $i['name'] : $i['code']) ?></b><small class="muted"><?= e($vr($i)) ?></small>
              <span class="stk-ids"><span class="sku-t">SKU <?= e($i['code']) ?></span><?php if ($i['bin']): ?><span class="stk-bin mono"><?= e($i['bin']) ?></span><?php endif; ?></span></div></div></td>
          <td class="r num sr-q<?= $i['main'] <= 0 ? ($i['main'] < 0 ? ' neg' : ' z') : '' ?>"><?= qty($i['main']) ?></td>
          <?php foreach ($i['stores'] as $c => $q): ?><td class="r num sr-q<?= $q <= 0 ? ' z' : '' ?>"><?= qty($q) ?></td><?php endforeach; ?>
          <td class="r num"><b><?= qty($i['total']) ?></b>
            <?php if ($i['total'] > 0): ?><span class="sr-mini"><?php foreach ($parts as $k => $x): $v = $k === 'm' ? max(0, $i['main']) : ($i['stores'][substr($k, 1)] ?? 0); if ($v <= 0) { continue; } ?><span class="t<?= $tone($k) ?>" style="flex:<?= $v ?>"></span><?php endforeach; ?></span><?php endif; ?></td>
          <td class="r num"><?= $i['need'] > 0 ? '<b>' . qty($i['need']) . '</b><small class="muted">' . $i['orders'] . ' παρ.</small>' : '<span class="muted">—</span>' ?></td>
          <td class="r num"><?= $i['short'] > 0 ? '<b class="bad-t">−' . qty($i['short']) . '</b>' : ($i['need'] > 0 ? '<span class="ok-t">✓</span>' : '<span class="muted">—</span>') ?></td>
          <td><?php if ($i['transfer'] > 0): ?><span class="sr-move"><?= icon('truck', 13) ?> <b class="num"><?= qty($i['transfer']) ?></b> τεμ. από <?= e(implode(', ', array_map(static fn($c) => \App\Services\Stores::label((string) $c) . ' (' . qty($from[$c]) . ')', array_keys($from)))) ?></span>
            <?php elseif ($i['main'] <= 0 && $i['other'] > 0): ?><span class="muted">μόνο εκτός αποθήκης</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="empty sm" data-sr-empty hidden>Κανένα είδος δεν ταιριάζει.</div>
    <div class="sr-more" data-sr-more hidden><button type="button" class="btn sm">Εμφάνιση περισσότερων</button></div>
    <div class="f-hint sr-hint">Ο χώρος <b><?= e(\App\Services\Stores::mainName()) ?></b> (Qty<?= e($main) ?>) είναι το απόθεμα της κατανομής και της εκτέλεσης. Οι άλλοι χώροι είναι ενημερωτικοί: η στήλη «Από άλλο χώρο» δείχνει πόσα τεμάχια μιας έλλειψης θα κάλυπτε μια μεταφορά. Τα είδη είναι όσα εμφανίζονται στις παραγγελίες που συγχρονίζονται<?= ((array) \App\Core\App::config('soft1.endpoints'))['stock'] ?? '' ? ' και στην υπηρεσία αποθέματος' : '' ?>.</div>
  </div>
</div>
<script>
(function () {
  var body = document.querySelector('[data-sr-body]'); if (!body) { return; }
  var rows = Array.prototype.slice.call(body.rows), q = document.querySelector('[data-sr-q]'), cnt = document.querySelector('[data-sr-count]'),
    empty = document.querySelector('[data-sr-empty]'), more = document.querySelector('[data-sr-more]'), f = 'all', store = null, limit = 200, sortK = null, dir = -1;
  var norm = function (s) { return (s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  rows.forEach(function (r) { r._t = norm(r.dataset.t); });
  var num = function (r, k) { return +(r.dataset[k] || 0); };
  var test = function (r) {
    if (f === 'transfer' && !(num(r, 'transfer') > 0)) { return false; }
    if (f === 'only' && !(num(r, 'm') <= 0 && num(r, 'other') > 0)) { return false; }
    if (f === 'need' && !(num(r, 'need') > 0)) { return false; }
    if (f === 'neg' && !(num(r, 'm') < 0)) { return false; }
    if (store && !(num(r, store) > 0)) { return false; }
    var w = norm(q.value).trim().split(/\s+/).filter(Boolean);
    return w.every(function (x) { return r._t.indexOf(x) >= 0; });
  };
  var apply = function () {
    var hit = rows.filter(test), shown = 0;
    if (sortK) {
      hit.sort(function (a, b) { return sortK === 'code' ? dir * a.dataset.code.localeCompare(b.dataset.code, 'el', { numeric: true }) : dir * (num(a, sortK) - num(b, sortK)); });
      hit.forEach(function (r) { body.appendChild(r); });
    }
    rows.forEach(function (r) { r.hidden = true; });
    hit.forEach(function (r) { if (shown < limit) { r.hidden = false; shown++; } });
    cnt.textContent = hit.length + ' / ' + rows.length + ' είδη';
    empty.hidden = hit.length > 0; more.hidden = hit.length <= limit;
  };
  q.addEventListener('input', function () { limit = 200; apply(); });
  var setF = function (v) {
    f = v; limit = 200;
    document.querySelectorAll('[data-sr-filter] [data-f]').forEach(function (b) { b.classList.toggle('on', b.dataset.f === v); });
    apply();
  };
  document.querySelectorAll('[data-sr-filter] [data-f]').forEach(function (b) { b.addEventListener('click', function () { setF(b.dataset.f); }); });
  document.querySelectorAll('[data-sr-filter-go]').forEach(function (b) { b.addEventListener('click', function () { setF(b.dataset.srFilterGo); document.querySelector('.sr-card').scrollIntoView({ behavior: 'smooth' }); }); });
  document.querySelectorAll('[data-sr-store]').forEach(function (b) {
    b.addEventListener('click', function () {
      var k = b.dataset.srStore === 'm' ? 'm' : b.dataset.srStore; store = store === k ? null : k; limit = 200;
      document.querySelectorAll('[data-sr-store]').forEach(function (x) { x.classList.toggle('on', store !== null && (x.dataset.srStore === 'm' ? 'm' : x.dataset.srStore) === store); });
      apply();
    });
  });
  document.querySelectorAll('.sr-tbl th[data-sort]').forEach(function (th) {
    th.addEventListener('click', function () {
      var k = th.dataset.sort; dir = sortK === k ? -dir : (k === 'code' ? 1 : -1); sortK = k;
      document.querySelectorAll('.sr-tbl th[data-sort]').forEach(function (x) { x.classList.toggle('asc', x === th && dir > 0); x.classList.toggle('desc', x === th && dir < 0); });
      apply();
    });
  });
  more.querySelector('button').addEventListener('click', function () { limit += 300; apply(); });
  apply();
})();
</script>
