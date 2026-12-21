<?php
/**
 * Ετικέτες: θέσεις ραφιών και είδη με barcode.
 * @var list<array> $receipts @var array<string,int> $zones
 */
use App\Controllers\LabelsController;

$tpls = static fn(string $kind) => array_filter(LabelsController::TEMPLATES, static fn($t) => $t[1] === $kind);
?>
<div class="topbar">
  <div><h1>Ετικέτες</h1><div class="sub">Θέσεις ραφιών και είδη χωρίς barcode · εκτύπωση σε θερμικό ή σε φύλλο A4</div></div>
</div>
<div class="content lb">
  <?= partial('partials/flashes') ?>
  <div class="lb-grid">
    <section class="card" id="bins">
      <div class="card-h"><?= icon('pin', 16) ?> Θέσεις ραφιών</div>
      <form method="post" action="/labels/print" target="_blank" class="lb-f">
        <?= csrf_field() ?>
        <div class="chips lb-src">
          <label class="chip on"><input type="radio" name="source" value="list" checked hidden> Λίστα ή περιοχές</label>
          <?php if ($zones): ?><label class="chip"><input type="radio" name="source" value="zones" hidden> Από ζώνες</label><?php endif; ?>
        </div>
        <div data-src="list">
          <label class="f"><span>Μία θέση ανά γραμμή · περιοχές με παύλα</span>
            <textarea class="input mono" name="bins" rows="7" placeholder="A01-A20&#10;B1A-B1F&#10;ΑΠΟΘΗΚΗ-2"></textarea></label>
          <p class="muted lb-hint">«A01-A20» γίνεται 20 ετικέτες (A01, A02 … A20). «B1A-B1F» γίνεται B1A … B1F.</p>
        </div>
        <?php if ($zones): ?>
        <div data-src="zones" hidden>
          <div class="lb-zones"><?php foreach ($zones as $z => $n): ?><label class="chip"><input type="checkbox" name="zones[]" value="<?= e($z) ?>"> <?= e($z) ?> <span class="n"><?= (int) $n ?></span></label><?php endforeach; ?></div>
          <p class="muted lb-hint">Όλες οι θέσεις των ειδών που έχει δει η εφαρμογή (παραγγελίες, παραλαβές, απογραφή) στις ζώνες που επιλέγετε.</p>
        </div>
        <?php endif; ?>
        <div class="lb-row">
          <label class="f grow"><span>Μέγεθος</span><select class="select" name="tpl"><?php foreach ($tpls('bin') as $k => $t): ?><option value="<?= $k ?>"><?= e($t[0]) ?></option><?php endforeach; ?></select></label>
          <label class="f"><span>Αντίτυπα</span><input class="input" type="number" name="copies" value="1" min="1" max="10"></label>
        </div>
        <label class="f toggle"><input type="checkbox" name="qr" value="1"><span><b>Και QR code</b><small>Για σάρωση από κάμερα κινητού</small></span></label>
        <button class="btn primary"><?= icon('printer', 16) ?> Εκτύπωση</button>
      </form>
    </section>

    <section class="card" id="items">
      <div class="card-h"><?= icon('tag', 16) ?> Είδη</div>
      <form method="post" action="/labels/print" target="_blank" class="lb-f" id="lbItems">
        <?= csrf_field() ?><input type="hidden" name="items" value="[]">
        <label class="search"><?= icon('search', 16) ?><input class="input" id="lbQ" placeholder="SKU, barcode ή περιγραφή" autocomplete="off"></label>
        <div class="lb-res" id="lbRes"></div>
        <?php if ($receipts): ?>
        <label class="f"><span>ή όλα τα είδη μιας παραλαβής (μία ετικέτα ανά τεμάχιο)</span>
          <select class="select" id="lbRc"><option value="">— επιλέξτε παραλαβή —</option><?php foreach ($receipts as $r): ?><option value="<?= (int) $r['id'] ?>"><?= e($r['po_fincode'] . ' · ' . $r['supplier'] . ' · ' . dt($r['created_at'], 'd/m')) ?></option><?php endforeach; ?></select></label>
        <?php endif; ?>
        <div class="tbl-wrap"><table class="tbl compact lb-sel"><thead><tr><th>Είδος</th><th>Barcode</th><th class="r">Τεμ.</th><th></th></tr></thead><tbody id="lbSel"><tr class="lb-empty"><td colspan="4" class="muted">Δεν έχουν επιλεγεί είδη.</td></tr></tbody></table></div>
        <div class="lb-row">
          <label class="f grow"><span>Μέγεθος</span><select class="select" name="tpl"><?php foreach ($tpls('item') as $k => $t): ?><option value="<?= $k ?>"><?= e($t[0]) ?></option><?php endforeach; ?></select></label>
        </div>
        <label class="f toggle"><input type="checkbox" name="show_bin" value="1" checked><span><b>Με τη θέση ραφιού</b><small>Τυπώνεται μικρά κάτω από το barcode</small></span></label>
        <p class="muted lb-hint">Όπου το είδος δεν έχει barcode, τυπώνεται ο κωδικός (SKU) ως Code128· σαρώνεται κανονικά στο picking.</p>
        <button class="btn primary"><?= icon('printer', 16) ?> Εκτύπωση <span id="lbN"></span></button>
      </form>
    </section>
  </div>
</div>
<script>
(function () {
  // Θέσεις: εναλλαγή πηγής
  document.querySelectorAll('.lb-src input').forEach(function (r) {
    r.addEventListener('change', function () {
      document.querySelectorAll('.lb-src .chip').forEach(function (c) { c.classList.toggle('on', c.querySelector('input').checked); });
      document.querySelectorAll('[data-src]').forEach(function (d) { d.hidden = d.dataset.src !== r.value; });
    });
  });
  document.querySelectorAll('.lb-zones input').forEach(function (c) { c.addEventListener('change', function () { c.parentNode.classList.toggle('on', c.checked); }); });

  // Είδη: αναζήτηση και επιλογή
  var sel = [], form = document.getElementById('lbItems'), res = document.getElementById('lbRes'), q = document.getElementById('lbQ'), t = null;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function desc(it) { return [it.color, it.size].filter(Boolean).join(' · '); }
  function draw() {
    var tb = document.getElementById('lbSel'), n = 0;
    tb.innerHTML = sel.length ? sel.map(function (it, i) {
      n += +it.qty || 0;
      return '<tr><td><b class="mono">' + esc(it.code) + '</b> ' + esc(it.name) + ' <span class="muted">' + esc(desc(it)) + '</span></td><td class="mono">' + (it.barcode ? esc(it.barcode) : '<span class="badge warn" title="Θα τυπωθεί ο κωδικός">χωρίς</span>') + '</td>'
        + '<td class="r"><input class="input lb-qty" type="number" min="1" max="500" value="' + (+it.qty || 1) + '" data-i="' + i + '"></td><td class="r"><button type="button" class="btn sm ghost" data-rm="' + i + '">✕</button></td></tr>';
    }).join('') : '<tr class="lb-empty"><td colspan="4" class="muted">Δεν έχουν επιλεγεί είδη.</td></tr>';
    form.items.value = JSON.stringify(sel);
    document.getElementById('lbN').textContent = n ? '(' + n + ')' : '';
  }
  function add(it, qty) {
    var ex = sel.find(function (s) { return s.code === it.code && s.barcode === it.barcode; });
    if (ex) { ex.qty = (+ex.qty || 0) + (qty || 1); } else { it.qty = qty || 1; sel.push(it); }
    draw();
  }
  q.addEventListener('input', function () {
    clearTimeout(t);
    t = setTimeout(function () {
      if (q.value.trim().length < 2) { res.innerHTML = ''; return; }
      fetch('/labels/items?q=' + encodeURIComponent(q.value.trim()), { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
        res.innerHTML = d.items.length ? d.items.map(function (it, i) { return '<button type="button" class="lb-hit" data-h="' + i + '"><b class="mono">' + esc(it.code) + '</b> ' + esc(it.name) + ' <span class="muted">' + esc(desc(it)) + (it.barcode ? ' · ' + esc(it.barcode) : ' · χωρίς barcode') + '</span></button>'; }).join('') : '<div class="muted lb-hint">Δεν βρέθηκε είδος.</div>';
        res._items = d.items;
      });
    }, 250);
  });
  q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); var b = res.querySelector('.lb-hit'); if (b) { b.click(); } } });
  res.addEventListener('click', function (e) { var b = e.target.closest('[data-h]'); if (b) { add(Object.assign({}, res._items[+b.dataset.h])); q.value = ''; res.innerHTML = ''; q.focus(); } });
  form.addEventListener('click', function (e) { var b = e.target.closest('[data-rm]'); if (b) { sel.splice(+b.dataset.rm, 1); draw(); } });
  form.addEventListener('input', function (e) { if (e.target.matches('.lb-qty')) { sel[+e.target.dataset.i].qty = Math.max(1, Math.min(500, +e.target.value || 1)); form.items.value = JSON.stringify(sel); } });
  var rc = document.getElementById('lbRc');
  if (rc) {
    rc.addEventListener('change', function () {
      if (!rc.value) { return; }
      fetch('/labels/receipt/' + rc.value, { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) { d.items.forEach(function (it) { add(it, it.qty); }); rc.value = ''; });
    });
  }
  form.addEventListener('submit', function (e) { if (!sel.length) { e.preventDefault(); q.focus(); } });
})();
</script>
