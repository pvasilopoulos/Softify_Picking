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
// Ενδοδιακίνηση: διαθέσιμο ανά χώρο προέλευσης και έλλειψη (μείον ό,τι είναι ήδη σε μεταφορά) για κάθε είδος
$tr = $tr ?? null; $trByMtrl = $trByMtrl ?? []; $trRecent = $trRecent ?? [];
$TRD = [];
if ($tr) {
    foreach ($rows as $i) {
        $av = [];
        foreach ($tr['sources'] as $c) {
            if (($q = (float) ($i['stores'][$c] ?? 0)) > 0) { $av[$c] = $q; }
        }
        if ($av) {
            arsort($av);
            $TRD[$i['mtrl']] = ['c' => $i['code'], 'n' => $i['name'], 'v' => $vr($i), 'b' => (string) $i['bin'], 'short' => max(0.0, $i['short'] - ($tr['fly'][$i['mtrl']] ?? 0.0)), 'av' => $av];
        }
    }
}
$trOk = static fn(int $m) => isset($TRD[$m]) && ($tr['cfg']['qty'] === 'all' || $TRD[$m]['short'] > 0);
$trSt = ['sent' => ['ok', 'Δημιουργήθηκε'], 'sending' => ['warn', 'Σε αποστολή'], 'uncertain' => ['warn', 'Προς έλεγχο'], 'failed' => ['bad', 'Απέτυχε'], 'pending' => ['', 'Σε αναμονή'], 'cancelled' => ['', 'Ακυρώθηκε']];
$totQ = max(0.0001, array_sum(array_map(static fn($x) => $x[2]['qty'], $parts)));
?>
<div class="topbar">
  <div><h1>Απόθεμα ανά χώρο</h1><div class="sub">Κάθε χώρος χωριστά, με τη ζήτηση των εκκρεμών παραγγελιών · από SoftOne, ενημέρωση <?= e(ago($lastSync)) ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="/stock"><?= icon('box', 16) ?> Ανάλυση αποθέματος</a>
  <?php if ($tr): ?><button type="button" class="btn primary" data-tr-open="all" <?= $TRD ? '' : 'disabled' ?> title="Ενδοδιακίνηση για όλα τα είδη με έλλειψη που υπάρχουν σε άλλον χώρο"><?= icon('truck', 16) ?> Ενδοδιακίνηση</button><?php endif; ?>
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
    <?php if ($tr): ?><div class="tr-selbar" data-tr-bar hidden><b class="num" data-tr-n>0</b> επιλεγμένα είδη<div class="grow"></div>
      <button type="button" class="btn sm ghost" data-tr-clear>Καθαρισμός</button><button type="button" class="btn sm primary" data-tr-open="sel"><?= icon('truck', 14) ?> Ενδοδιακίνηση επιλεγμένων</button></div><?php endif; ?>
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
          <td><div class="tr-cell"><?php if ($tr && $trOk($i['mtrl'])): ?><input type="checkbox" class="tr-pick" data-tr-pick value="<?= (int) $i['mtrl'] ?>" aria-label="Επιλογή για ενδοδιακίνηση"><?php endif; ?><div>
            <?php if ($i['transfer'] > 0): ?><span class="sr-move"><?= icon('truck', 13) ?> <b class="num"><?= qty($i['transfer']) ?></b> τεμ. από <?= e(implode(', ', array_map(static fn($c) => \App\Services\Stores::label((string) $c) . ' (' . qty($from[$c]) . ')', array_keys($from)))) ?></span>
            <?php elseif ($i['main'] <= 0 && $i['other'] > 0): ?><span class="muted">μόνο εκτός αποθήκης</span><?php endif; ?>
            <?php foreach ($trByMtrl[$i['mtrl']] ?? [] as $x): [$tn, $tl] = $trSt[$x['status']] ?? ['', $x['status']]; ?><a class="tr-badge " href="#transfers"><span class="badge <?= $tn ?>"><?= e($tl) ?></span> <?= $x['doc'] ? '<b class="mono">' . e($x['doc']) . '</b> · ' : 'T' . $x['id'] . ' · ' ?><?= qty($x['qty']) ?> τεμ. από <?= e(\App\Services\Stores::label($x['from'])) ?></a><?php endforeach; ?>
            </div><?php if ($tr && $trOk($i['mtrl'])): ?><button type="button" class="btn sm ghost tr-one" data-tr-open="<?= (int) $i['mtrl'] ?>" title="Ενδοδιακίνηση για αυτό το είδος"><?= icon('truck', 14) ?></button><?php endif; ?></div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="empty sm" data-sr-empty hidden>Κανένα είδος δεν ταιριάζει.</div>
    <div class="sr-more" data-sr-more hidden><button type="button" class="btn sm">Εμφάνιση περισσότερων</button></div>
    <div class="f-hint sr-hint">Ο χώρος <b><?= e(\App\Services\Stores::mainName()) ?></b> (Qty<?= e($main) ?>) είναι το απόθεμα της κατανομής και της εκτέλεσης. Οι άλλοι χώροι είναι ενημερωτικοί: η στήλη «Από άλλο χώρο» δείχνει πόσα τεμάχια μιας έλλειψης θα κάλυπτε μια μεταφορά. Τα είδη είναι όσα εμφανίζονται στις παραγγελίες που συγχρονίζονται<?= ((array) \App\Core\App::config('soft1.endpoints'))['stock'] ?? '' ? ' και στην υπηρεσία αποθέματος' : '' ?>.</div>
  </div>

  <?php if (ai_on('stock')): ?>
  <div class="card sr-card ai-card">
    <div class="card-h"><?= icon('sparkles') ?> Προτάσεις AI για το απόθεμα <span class="muted" style="font-weight:500">· κάλυψη ημερών, ενδοδιακινήσεις, καταμετρήσεις θέσεων</span><div class="grow"></div>
      <button type="button" class="btn sm" data-ai-run="/ai/stock" data-ai-kind="stock" data-ai-out="#aiStockOut"><?= icon('sparkles', 14) ?> Ανάλυση</button></div>
    <div class="ai-result" id="aiStockOut" hidden></div>
  </div>
  <?php endif; ?>
  <?php if ($trRecent || $tr): ?>
  <div class="card sr-card" id="transfers">
    <div class="card-h"><?= icon('truck') ?> Ενδοδιακινήσεις <span class="muted" style="font-weight:500">· τελευταίες</span><div class="grow"></div>
      <?php if (can('settings.manage')): ?><a class="btn sm ghost" href="/settings?pane=docs#transfer"><?= icon('settings', 14) ?> Ρυθμίσεις</a><?php endif; ?></div>
    <?php if ($tr && $tr['blocker']): ?><div class="notice warn" style="margin:12px 18px 0"><?= icon('alert', 16) ?> <?= e($tr['blocker']) ?></div><?php endif; ?>
    <?php if ($trRecent): ?>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>#</th><th>Διαδρομή</th><th class="r">Τεμ.</th><th>Κατάσταση</th><th>Παραστατικό</th><th class="hide-m">Από</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($trRecent as $t): [$tn, $tl] = $trSt[$t['status']] ?? ['', $t['status']]; $nl = count((array) json_decode((string) $t['items'], true)); ?>
        <tr>
          <td class="muted num">T<?= (int) $t['id'] ?></td>
          <td><b><?= e(\App\Services\Stores::label((string) $t['from_store'])) ?></b> → <?= e(\App\Services\Stores::label((string) $t['to_store'])) ?><small class="muted" style="display:block"><?= $nl ?> είδη<?= $t['note'] ? ' · ' . e($t['note']) : '' ?></small></td>
          <td class="r num"><b><?= qty((float) $t['qty']) ?></b></td>
          <td><span class="badge <?= $tn ?>"><?= e($tl) ?></span><?php if ($t['error'] && $t['status'] !== 'sent'): ?><small class="err-clamp" title="<?= e($t['error']) ?>"><span><?= e($t['error']) ?></span></small><?php endif; ?></td>
          <td class="mono"><?= e((string) ($t['doc'] ?? '—')) ?></td>
          <td class="hide-m muted"><?= e((string) ($t['user_name'] ?? '')) ?><small style="display:block"><?= e(dt($t['created_at'], 'd/m H:i')) ?></small></td>
          <td class="r tr-act">
            <a class="btn sm ghost" href="/stock/transfers/<?= (int) $t['id'] ?>/print" target="_blank" title="Λίστα συλλογής για το προσωπικό του χώρου"><?= icon('printer', 14) ?> Λίστα</a>
            <?php if ($tr && $t['status'] === 'failed'): ?>
              <form method="post" action="/stock/transfers/<?= (int) $t['id'] ?>/resend" style="display:inline"><?= csrf_field() ?><button class="btn sm"><?= icon('sync', 14) ?> Ξανά</button></form>
              <form method="post" action="/stock/transfers/<?= (int) $t['id'] ?>/cancel" style="display:inline" onsubmit="return confirm('Ακύρωση της ενδοδιακίνησης T<?= (int) $t['id'] ?>;')"><?= csrf_field() ?><button class="btn sm ghost"><?= icon('x', 14) ?></button></form>
            <?php elseif ($t['status'] === 'uncertain'): ?><a class="btn sm" href="/soft1" title="Ελέγξτε στο SoftOne αν δημιουργήθηκε">Επίλυση</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><div class="empty sm">Δεν έχουν γίνει ακόμη ενδοδιακινήσεις. Επιλέξτε είδη με έλλειψη στον πίνακα και πατήστε «Ενδοδιακίνηση».</div><?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<?php if ($tr): ?>
<dialog class="s1-dlg tr-dlg" data-tr-dlg>
  <form method="post" action="/stock/transfers" data-tr-form>
    <?= csrf_field() ?>
    <div class="s1-dlg-h"><div><small>Προεπισκόπηση πριν σταλεί στο SoftOne</small><b>Ενδοδιακίνηση προς <?= e(\App\Services\Stores::label($tr['cfg']['to'])) ?></b></div><div class="grow"></div>
      <div class="tr-mode" role="group" aria-label="Ποσότητα"><button type="button" data-tr-mode="short">Μόνο την έλλειψη</button><button type="button" data-tr-mode="all">Όλο το απόθεμα</button></div>
      <button type="button" class="btn sm ghost" data-tr-close aria-label="Κλείσιμο"><?= icon('x', 16) ?></button></div>
    <div class="tr-dlg-b" data-tr-body></div>
    <div class="tr-dlg-f">
      <input class="input" name="note" maxlength="120" placeholder="Σημείωση (προαιρετικά) — μπαίνει στα σχόλια του παραστατικού">
      <span class="muted" data-tr-sum></span>
      <button type="button" class="btn" data-tr-close>Άκυρο</button>
      <button class="btn primary" data-tr-go <?= $tr['blocker'] ? 'disabled title="' . e($tr['blocker']) . '"' : '' ?>><?= icon('truck', 15) ?> <span data-tr-go-t>Δημιουργία</span></button>
    </div>
    <?php if ($tr['blocker']): ?><div class="notice warn" style="margin:0 16px 14px"><?= icon('alert', 16) ?> <?= e($tr['blocker']) ?></div><?php endif; ?>
  </form>
</dialog>
<script type="application/json" data-tr-data><?= json_encode(['items' => $TRD, 'mode' => $tr['cfg']['qty'], 'names' => array_combine($tr['sources'], array_map([\App\Services\Stores::class, 'label'], $tr['sources'])) ?: new stdClass()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script>
(function () {
  var D = JSON.parse(document.querySelector('[data-tr-data]').textContent), dlg = document.querySelector('[data-tr-dlg]'), body = dlg.querySelector('[data-tr-body]'),
    sum = dlg.querySelector('[data-tr-sum]'), go = dlg.querySelector('[data-tr-go]'), goT = dlg.querySelector('[data-tr-go-t]'), bar = document.querySelector('[data-tr-bar]'),
    mode = D.mode, picked = [];
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var fmt = function (n) { return (Math.round(n * 1000) / 1000).toLocaleString('el-GR'); };
  var picks = function () { return [].slice.call(document.querySelectorAll('[data-tr-pick]:checked')).map(function (c) { return c.value; }); };
  var syncBar = function () { var n = picks().length; bar.hidden = !n; bar.querySelector('[data-tr-n]').textContent = n; };
  document.addEventListener('change', function (e) { if (e.target.matches('[data-tr-pick]')) { syncBar(); } });
  bar.querySelector('[data-tr-clear]').addEventListener('click', function () { document.querySelectorAll('[data-tr-pick]').forEach(function (c) { c.checked = false; }); syncBar(); });
  // Γραμμές ανά χώρο προέλευσης: με «μόνο την έλλειψη» πρώτα από όποιον χώρο έχει περισσότερα
  var render = function () {
    dlg.querySelectorAll('[data-tr-mode]').forEach(function (b) { b.classList.toggle('on', b.dataset.trMode === mode); });
    var groups = {}, i = 0;
    picked.forEach(function (m) {
      var it = D.items[m]; if (!it) { return; }
      var left = mode === 'all' ? Infinity : it.short;
      Object.keys(it.av).sort(function (a, b) { return it.av[b] - it.av[a]; }).forEach(function (c) {
        if (left <= 0) { return; }
        var q = Math.min(it.av[c], left); left -= q;
        (groups[c] = groups[c] || []).push({ m: m, it: it, q: q, max: it.av[c] });
      });
    });
    var h = '';
    Object.keys(groups).forEach(function (c) {
      h += '<section class="tr-grp"><div class="tr-grp-h"><b>' + esc(D.names[c] || ('Χώρος ' + c)) + '</b> <span class="mono muted">' + esc(c) + '</span> → <b>' + <?= json_encode(\App\Services\Stores::label($tr['cfg']['to']), JSON_UNESCAPED_UNICODE) ?> + '</b><span class="muted" data-g-sum></span></div>'
        + '<table class="tbl tr-tbl"><thead><tr><th></th><th>Είδος</th><th>Θέση</th><th class="r">Έλλειψη</th><th class="r">Στον χώρο</th><th class="r">Μεταφορά</th></tr></thead><tbody>';
      groups[c].forEach(function (x) {
        var n = 'tl[' + (i++) + ']';
        h += '<tr data-g="' + esc(c) + '"><td><input type="checkbox" name="' + n + '[on]" value="1" checked data-tr-on></td>'
          + '<td><b>' + esc(x.it.n || x.it.c) + '</b><small class="muted" style="display:block">' + esc(x.it.v) + ' · <span class="mono">' + esc(x.it.c) + '</span></small>'
          + '<input type="hidden" name="' + n + '[mtrl]" value="' + esc(x.m) + '"><input type="hidden" name="' + n + '[from]" value="' + esc(c) + '"></td>'
          + '<td class="mono">' + esc(x.it.b || '—') + '</td><td class="r num">' + (x.it.short > 0 ? '<b class="bad-t">−' + fmt(x.it.short) + '</b>' : '<span class="muted">—</span>') + '</td>'
          + '<td class="r num">' + fmt(x.max) + '</td>'
          + '<td class="r"><input class="input sm num tr-q" type="number" name="' + n + '[qty]" min="0" max="' + x.max + '" step="1" value="' + x.q + '" data-tr-q></td></tr>';
      });
      h += '</tbody></table></section>';
    });
    body.innerHTML = h || '<div class="empty sm">Δεν υπάρχει ποσότητα για μεταφορά' + (mode === 'short' ? ' — η έλλειψη είναι ήδη σε μεταφορά ή δεν υπάρχει. Δοκιμάστε «Όλο το απόθεμα».' : '.') + '</div>';
    total();
  };
  var total = function () {
    var docs = {}, q = 0, n = 0;
    body.querySelectorAll('tr[data-g]').forEach(function (r) {
      var on = r.querySelector('[data-tr-on]').checked, inp = r.querySelector('[data-tr-q]'), v = Math.max(0, Math.min(+inp.value || 0, +inp.max));
      r.classList.toggle('off', !on || !v);
      if (on && v > 0) { docs[r.dataset.g] = (docs[r.dataset.g] || 0) + v; q += v; n++; }
    });
    body.querySelectorAll('.tr-grp').forEach(function (g) { var c = g.querySelector('tr[data-g]').dataset.g; g.querySelector('[data-g-sum]').textContent = docs[c] ? ' · ' + fmt(docs[c]) + ' τεμ.' : ' · δεν θα σταλεί'; });
    var k = Object.keys(docs).length;
    sum.textContent = n ? n + ' γραμμές · ' + fmt(q) + ' τεμ.' : 'Τίποτα για αποστολή';
    goT.textContent = k ? 'Δημιουργία ' + k + (k === 1 ? ' παραστατικού' : ' παραστατικών') : 'Δημιουργία';
    if (!go.hasAttribute('title')) { go.disabled = !k; }
  };
  body.addEventListener('input', total); body.addEventListener('change', total);
  dlg.querySelectorAll('[data-tr-mode]').forEach(function (b) { b.addEventListener('click', function () { mode = b.dataset.trMode; render(); }); });
  dlg.querySelectorAll('[data-tr-close]').forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
  document.querySelectorAll('[data-tr-open]').forEach(function (b) {
    b.addEventListener('click', function () {
      var w = b.dataset.trOpen;
      picked = w === 'sel' ? picks() : (w === 'all' ? [].slice.call(document.querySelectorAll('[data-tr-pick]')).map(function (c) { return c.value; }) : [w]);
      mode = D.mode; render(); dlg.showModal();
    });
  });
  dlg.querySelector('[data-tr-form]').addEventListener('submit', function (e) {
    var k = body.querySelectorAll('tr[data-g]:not(.off)').length;
    if (!k || !confirm(goT.textContent + ' στο SoftOne;')) { e.preventDefault(); return; }
    go.disabled = true; goT.textContent = 'Αποστολή…';
  });
})();
</script>
<?php endif; ?>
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
