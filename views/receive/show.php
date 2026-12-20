<?php
/**
 * Παραλαβή: σάρωση έναντι της παραγγελίας σε προμηθευτή (φιλική για τερματικά).
 * @var array $S @var array $rc @var ?string $blocker @var array $cfg
 */
use App\Services\Receiving;

[$tone, $lbl] = Receiving::STATUS[$rc['status']] ?? ['', $rc['status']];
$canSend = can('receive.send');
?>
<div class="topbar">
  <a class="btn icon-only" href="/receive" title="Πίσω"><?= icon('undo', 16) ?></a>
  <div><h1 class="mono"><?= e((string) $rc['po_fincode']) ?></h1><div class="sub"><?= e((string) ($rc['supplier'] ?: 'Παραγγελία σε προμηθευτή')) ?> · <span class="badge <?= $tone ?>"><?= e($lbl) ?></span><?= $rc['doc'] ? ' · <span class="mono">' . e((string) $rc['doc']) . '</span>' : '' ?></div></div>
</div>
<div class="content rc rc-show">
  <?= partial('partials/flashes') ?>
  <?php if ($rc['error'] && in_array($rc['status'], ['failed', 'uncertain'], true)): ?>
    <div class="flash <?= $rc['status'] === 'uncertain' ? 'warn' : 'error' ?>"><?= icon('alert', 17) ?><span><?= e((string) $rc['error']) ?><?= $rc['status'] === 'uncertain' ? ' — ελέγξτε στο SoftOne αν δημιουργήθηκε· η επίλυση γίνεται από την οθόνη <a href="/soft1">SoftOne</a>.' : '' ?></span></div>
  <?php endif; ?>

  <div class="rc-sum" id="rcSum"></div>

  <?php if ($S['edit']): ?>
  <form class="rc-scan" id="rcScan" autocomplete="off">
    <?= icon('scan', 20) ?><input class="input" id="rcCode" inputmode="none" placeholder="Σαρώστε barcode ή κωδικό" autofocus>
    <input class="input rc-n" id="rcN" type="number" value="1" min="-999" max="999" title="Τεμάχια ανά σάρωση">
    <button class="btn primary"><?= icon('plus', 16) ?></button>
  </form>
  <?php endif; ?>

  <div class="flash error rc-msg" id="rcMsg" hidden></div>

  <div class="rc-chips" id="rcChips">
    <button type="button" class="chip on" data-f="all">Όλα <span class="n" data-c="all"></span></button>
    <button type="button" class="chip" data-f="left">Υπόλοιπα <span class="n" data-c="left"></span></button>
    <button type="button" class="chip" data-f="diff">Διαφορές <span class="n" data-c="diff"></span></button>
    <button type="button" class="chip" data-f="wait">Για παραγγελίες <span class="n" data-c="wait"></span></button>
    <button type="button" class="chip" data-f="done">Ολοκληρωμένα <span class="n" data-c="done"></span></button>
  </div>

  <div class="rc-lines" id="rcLines"></div>

  <?php if ($S['edit']): ?>
  <div class="rc-foot">
    <?php if ($canSend): ?>
      <form method="post" action="/receive/<?= (int) $rc['id'] ?>/send" class="rc-send" id="rcSend">
        <?= csrf_field() ?>
        <input class="input" name="note" maxlength="200" placeholder="Σημείωση (προαιρετική)" value="<?= e((string) ($rc['note'] ?? '')) ?>">
        <button class="btn primary" <?= $blocker ? 'disabled title="' . e($blocker) . '"' : '' ?>><?= icon('check', 16) ?> Καταχώριση στο SoftOne</button>
      </form>
    <?php else: ?>
      <div class="muted small">Η καταχώριση στο SoftOne γίνεται από υπεύθυνο με δικαίωμα «Παραλαβή: καταχώριση».</div>
    <?php endif; ?>
    <form method="post" action="/receive/<?= (int) $rc['id'] ?>/cancel" onsubmit="return confirm('Ακύρωση της παραλαβής; Δεν στέλνεται τίποτα στο SoftOne.')">
      <?= csrf_field() ?><button class="btn ghost sm"><?= icon('x', 14) ?><span class="t-hide"> Ακύρωση παραλαβής</span></button>
    </form>
  </div>
  <?php if ($blocker && $canSend): ?><div class="f-hint"><?= e($blocker) ?></div><?php endif; ?>
  <?php endif; ?>
  <div id="rcFlash" class="pk-flash err" hidden role="alert"></div>
</div>
<script>
(function () {
  var S = <?= json_encode($S, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  var F = 'all', last = 0, busy = false;
  var $ = function (s) { return document.querySelector(s); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var q = function (v) { v = Math.round(v * 1000) / 1000; return String(v).replace('.', ','); };
  function kind(l) { if (l.extra) { return 'extra'; } if (l.recv > l.open) { return 'over'; } if (l.recv >= l.open) { return 'done'; } return l.recv > 0 ? 'part' : 'none'; }
  function match(l) {
    var k = kind(l);
    return F === 'all' || (F === 'left' && (k === 'none' || k === 'part')) || (F === 'done' && k === 'done') || (F === 'diff' && k !== 'done') || (F === 'wait' && l.wait > 0);
  }
  function render() {
    var t = S.tot, c = { all: 0, left: 0, diff: 0, wait: 0, done: 0 };
    S.lines.forEach(function (l) { var k = kind(l); c.all++; if (k === 'none' || k === 'part') { c.left++; } if (k === 'done') { c.done++; } if (k !== 'done') { c.diff++; } if (l.wait > 0) { c.wait++; } });
    document.querySelectorAll('[data-c]').forEach(function (e) { e.textContent = c[e.dataset.c]; });
    var pct = t.open > 0 ? Math.min(100, Math.round(t.recv / t.open * 100)) : 0;
    $('#rcSum').innerHTML = '<div class="rc-bar"><i style="width:' + pct + '%"></i></div>' +
      '<span><b class="num">' + q(t.recv) + '</b> / ' + q(t.open) + ' τεμ.</span>' +
      (t.missing > 0 ? '<span class="warn-t">λείπουν <b>' + q(t.missing) + '</b></span>' : '<span class="ok-t">' + (t.open > 0 ? 'πλήρης' : '') + '</span>') +
      (t.over > 0 ? '<span class="bad-t">επιπλέον <b>' + q(t.over) + '</b></span>' : '') +
      (t.waiting > 0 ? '<span class="brand-t">⚡ ' + t.waiting + ' είδη για παραγγελίες</span>' : '');
    var html = '';
    S.lines.forEach(function (l) {
      if (!match(l)) { return; }
      var k = kind(l);
      html += '<div class="rc-l k-' + k + (l.id === last ? ' last' : '') + '" data-id="' + l.id + '">' +
        (l.img ? '<img class="rc-img" src="' + esc(l.img) + '" alt="" loading="lazy">' : '<div class="rc-img"></div>') +
        '<div class="rc-i"><div class="rc-c"><b class="mono">' + esc(l.code) + '</b>' + (l.bin ? ' <span class="badge mono">' + esc(l.bin) + '</span>' : '') +
        (l.extra ? ' <span class="badge bad">εκτός παραγγελίας</span>' : '') + (l.wait > 0 ? ' <span class="badge brand" title="Λείπουν ' + q(l.wait) + ' τεμ. για εκκρεμείς παραγγελίες">⚡ ' + (l.orders || '') + ' παρ.</span>' : '') + '</div>' +
        '<div class="rc-n2">' + esc(l.name) + (l.v ? ' · <span class="muted">' + esc(l.v) + '</span>' : '') + '</div></div>' +
        '<div class="rc-q">' + (S.edit ? '<button type="button" class="btn sm" data-d="-1">−</button>' : '') +
        '<button type="button" class="rc-num" ' + (S.edit ? 'data-e="1"' : 'disabled') + '><b>' + q(l.recv) + '</b><small>/' + q(l.open) + '</small></button>' +
        (S.edit ? '<button type="button" class="btn sm" data-d="1">+</button>' : '') + '</div></div>';
    });
    $('#rcLines').innerHTML = html || '<div class="empty">Καμία γραμμή σε αυτό το φίλτρο.</div>';
    var el = document.querySelector('.rc-l.last'); if (el && el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
  }
  function post(url, data) {
    var b = new URLSearchParams(data); b.append('_csrf', csrf);
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': csrf }, body: b })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok && !j.msg) { j.ok = false; j.msg = r.status === 419 ? "Η σελίδα έληξε — ανανεώστε τη σελίδα." : (j.error || "Σφάλμα " + r.status); } return j; }); });
  }
  function flash(ok, msg) {
    var f = $('#rcFlash');
    if (ok) { var b = document.body; b.classList.remove('rc-ok'); void b.offsetWidth; b.classList.add('rc-ok'); return; }
    if (navigator.vibrate) { navigator.vibrate([80, 40, 80]); }
    if (!document.documentElement.classList.contains("term")) { var m = $("#rcMsg"); m.textContent = msg; m.hidden = false; clearTimeout(flash.m); flash.m = setTimeout(function () { m.hidden = true; }, 4000); return; }
    f.textContent = msg; f.hidden = false; clearTimeout(flash.t); flash.t = setTimeout(function () { f.hidden = true; }, 2500);
  }
  function apply(r) { if (r.state) { S = r.state; } if (r.line) { last = r.line; } render(); }
  var form = $('#rcScan');
  if (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var code = $('#rcCode').value.trim(); if (!code || busy) { return; }
      busy = true; $('#rcCode').value = '';
      post('/receive/' + S.id + '/scan', { code: code, n: $('#rcN').value || 1 }).then(function (r) {
        apply(r); flash(r.ok, r.msg);
        if (r.ok && (r.over || r.extra)) { flash(false, (r.extra ? 'Εκτός παραγγελίας: ' : 'Πάνω από την παραγγελία: ') + r.msg); }
      }).catch(function () { flash(false, 'Χωρίς σύνδεση — η σάρωση δεν καταχωρίστηκε.'); })
        .then(function () { busy = false; $('#rcN').value = 1; $('#rcCode').focus(); });
    });
  }
  $('#rcLines').addEventListener('click', function (e) {
    var row = e.target.closest('.rc-l'); if (!row || !S.edit) { return; }
    var l = S.lines.filter(function (x) { return x.id === +row.dataset.id; })[0]; if (!l) { return; }
    var d = e.target.closest('[data-d]'), ed = e.target.closest('[data-e]'), v = null;
    if (d) { v = Math.max(0, l.recv + (+d.dataset.d)); }
    if (ed) { var a = prompt('Τεμάχια που παραλήφθηκαν (' + l.code + '):', q(l.recv)); if (a === null) { return; } v = parseFloat(a.replace(',', '.')); if (isNaN(v) || v < 0) { return; } }
    if (v === null) { return; }
    post('/receive/' + S.id + '/set', { line: l.id, qty: v }).then(function (r) { last = l.id; apply(r); if (!r.ok) { flash(false, r.msg); } });
  });
  $('#rcChips').addEventListener('click', function (e) {
    var b = e.target.closest('[data-f]'); if (!b) { return; }
    F = b.dataset.f; document.querySelectorAll('#rcChips .chip').forEach(function (x) { x.classList.toggle('on', x === b); }); render();
  });
  var send = $('#rcSend');
  if (send) {
    send.addEventListener('submit', function (e) {
      var t = S.tot, m = 'Καταχώριση στο SoftOne: ' + q(t.recv) + ' τεμ.';
      if (t.missing > 0) { m += '\n• λείπουν ' + q(t.missing) + ' τεμ. (μένουν ανοιχτά στην παραγγελία)'; }
      if (t.over > 0) { m += '\n• επιπλέον ' + q(t.over) + ' τεμ.'; }
      if (t.recv <= 0) { e.preventDefault(); flash(false, 'Δεν έχει σαρωθεί κανένα τεμάχιο.'); return; }
      if (!confirm(m + '\n\nΣυνέχεια;')) { e.preventDefault(); }
    });
  }
  $('#rcFlash').addEventListener('click', function () { this.hidden = true; var c = $('#rcCode'); if (c) { c.focus(); } });
  render();
})();
</script>
