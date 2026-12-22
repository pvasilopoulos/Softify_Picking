<?php
/**
 * Νέα επιστροφή: εύρεση παραγγελίας (αριθμός, voucher, τηλέφωνο, email, όνομα) ή χωρίς παραγγελία.
 * @var string $q @var list<array> $orders @var array $cfg
 */
?>
<div class="topbar">
  <?= back_btn('/m/returns') ?>
  <div><h1>Νέα επιστροφή</h1><div class="sub">Βρείτε την παραγγελία με scan του voucher ή αναζήτηση· τα είδη συμπληρώνονται με scan μόλις ανοίξει το δέμα</div></div>
</div>
<div class="content rt rt-new">
  <?= partial('partials/flashes') ?>
  <form method="post" action="/m/returns/new" class="rt-new-grid" data-rt-new>
    <?= csrf_field() ?>
    <input type="hidden" name="findoc" value="" data-rt-findoc>
    <section class="card rt-find">
      <div class="card-h"><h3><?= icon('search', 16) ?> Παραγγελία</h3></div>
      <div class="card-b">
        <label class="rt-big-q"><?= icon('scan', 18) ?><input type="search" value="<?= e($q) ?>" placeholder="Αριθμός παραγγελίας, voucher, τηλέφωνο, email ή όνομα" autocomplete="off" autofocus data-rt-q></label>
        <p class="muted rt-hint">Η αναζήτηση γίνεται καθώς γράφετε. Με scan του voucher επιστροφής ή αποστολής βρίσκεται κατευθείαν.</p>
        <div class="rt-orders" data-rt-orders>
          <?php foreach ($orders as $o): ?>
            <button type="button" class="rt-order" data-pick="<?= (int) $o['findoc'] ?>"><b><?= e($o['fincode']) ?></b> <span><?= e($o['customer_name']) ?></span><small class="muted"><?= e(dt($o['trndate'], 'd/m/Y')) ?> · <?= e($o['payment_name']) ?></small></button>
          <?php endforeach; ?>
        </div>
        <div class="rt-picked" data-rt-picked hidden></div>
        <details class="rt-noorder" data-rt-noorder>
          <summary><?= icon('user', 15) ?> Χωρίς παραγγελία (π.χ. αγορά από κατάστημα)</summary>
          <div class="fgrid2">
            <label class="f"><span>Ονοματεπώνυμο</span><input class="input" name="customer_name" maxlength="200"></label>
            <label class="f"><span>Τηλέφωνο</span><input class="input" name="phone" maxlength="40" inputmode="tel"></label>
            <label class="f"><span>Email</span><input class="input" name="email" maxlength="160" type="email"></label>
          </div>
          <p class="muted">Τα είδη προστίθενται με scan barcode από τον κατάλογο.</p>
        </details>
      </div>
    </section>
    <section class="card rt-opts">
      <div class="card-h"><h3><?= icon('sliders', 16) ?> Στοιχεία</h3></div>
      <div class="card-b">
        <div class="rt-seg" role="radiogroup">
          <label><input type="radio" name="kind" value="return" checked><span><?= icon('undo', 16) ?><b>Επιστροφή</b><small>Επιστροφή χρημάτων</small></span></label>
          <label><input type="radio" name="kind" value="exchange"><span><?= icon('sync', 16) ?><b>Αλλαγή</b><small>Άλλο μέγεθος / χρώμα</small></span></label>
        </div>
        <label class="f toggle rt-recv"><input type="checkbox" name="received" value="1" checked><span><b>Το δέμα είναι εδώ</b><small class="muted">Ξετσεκάρετε όταν ο πελάτης απλώς ζήτησε επιστροφή και το δέμα δεν έχει έρθει</small></span></label>
        <label class="f"><span>Voucher επιστροφής</span><input class="input mono" name="tracking" maxlength="60" placeholder="Προαιρετικό"></label>
        <label class="f"><span>Κανάλι</span><select class="input" name="channel"><option value="">—</option><option value="courier">Courier</option><option value="store">Κατάστημα</option><option value="locker">Locker</option><option value="eshop">Αίτημα e-shop</option></select></label>
        <label class="f"><span>Σημείωση</span><textarea class="input" name="note" rows="2" maxlength="2000"></textarea></label>
        <?php if ($cfg['window_days'] > 0): ?><p class="muted rt-hint"><?= icon('info', 13) ?> Περιθώριο επιστροφής: <?= (int) $cfg['window_days'] ?> ημέρες από την αποστολή.</p><?php endif; ?>
        <button class="btn primary lg rt-go" data-rt-go disabled><?= icon('arrow-r', 16) ?> Συνέχεια στο scan</button>
      </div>
    </section>
  </form>
</div>
<script>
(function () {
  var q = document.querySelector('[data-rt-q]'), list = document.querySelector('[data-rt-orders]'), picked = document.querySelector('[data-rt-picked]'),
      fd = document.querySelector('[data-rt-findoc]'), go = document.querySelector('[data-rt-go]'), no = document.querySelector('[data-rt-noorder]'), t = null, seq = 0, last = [];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function state() { go.disabled = !(fd.value || (no.open && no.querySelector('[name=customer_name]').value.trim())); }
  function pick(o) {
    fd.value = o.findoc; list.hidden = true; picked.hidden = false; no.open = false;
    picked.innerHTML = '<div class="rt-pk"><div><b>' + esc(o.fincode) + '</b> · ' + esc(o.customer) + '<small class="muted">' + esc(o.date) + (o.payment ? ' · ' + esc(o.payment) : '') + (o.total ? ' · ' + esc(o.total) : '') + '</small>'
      + (o.executed ? '<small>Εστάλη ' + esc(o.executed) + ' · πριν ' + o.days + ' ημέρες</small>' : '<small class="warn">Δεν έχει εκτελεστεί ακόμη</small>')
      + (o.late ? '<span class="badge warn">Εκτός περιθωρίου επιστροφής</span>' : '') + (o.returns ? '<span class="badge info">' + o.returns + ' προηγούμενη επιστροφή</span>' : '')
      + '</div><button type="button" class="btn ghost sm" data-unpick>Αλλαγή</button></div>';
    picked.querySelector('[data-unpick]').onclick = function () { fd.value = ''; picked.hidden = true; list.hidden = false; q.focus(); state(); };
    state(); go.focus();
  }
  function render(rows) {
    last = rows;
    list.innerHTML = rows.length ? rows.map(function (o, i) {
      return '<button type="button" class="rt-order" data-i="' + i + '"><b>' + esc(o.fincode) + '</b> <span>' + esc(o.customer) + '</span><small class="muted">' + esc(o.date) + (o.payment ? ' · ' + esc(o.payment) : '')
        + (o.voucher ? ' · ' + esc(o.voucher) : '') + '</small>' + (o.late ? '<span class="badge sm warn">εκτός περιθωρίου</span>' : '') + (o.returns ? '<span class="badge sm info">επιστροφή ×' + o.returns + '</span>' : '') + '</button>';
    }).join('') : (q.value.trim().length > 1 ? '<p class="muted">Δεν βρέθηκε παραγγελία.</p>' : '');
  }
  list.addEventListener('click', function (e) { var b = e.target.closest('[data-i]'); if (b) pick(last[+b.getAttribute('data-i')]); });
  function search(enter) {
    var v = q.value.trim(), my = ++seq;
    if (v.length < 2) { render([]); return; }
    fetch('/m/returns/find?q=' + encodeURIComponent(v), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
      if (my !== seq) return;
      render(j.orders || []);
      if (enter && j.orders && j.orders.length === 1) pick(j.orders[0]);
    });
  }
  q.addEventListener('input', function () { clearTimeout(t); t = setTimeout(search, 220); });
  q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(t); search(true); } });
  no.addEventListener('toggle', function () { if (no.open) { fd.value = ''; picked.hidden = true; list.hidden = false; no.querySelector('input').focus(); } state(); });
  no.addEventListener('input', state);
  if (q.value.trim()) search(true);
  document.querySelector('[data-rt-new]').addEventListener('submit', function () { go.disabled = true; });
})();
</script>
