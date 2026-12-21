<?php
/**
 * Οθόνη αποθήκης (TV): πλήρης σελίδα, σκούρο θέμα, ανανέωση κάθε 30″ χωρίς επαναφόρτωση.
 * @var string $key @var string $title @var string $color @var array $d
 */
?><!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> · Οθόνη αποθήκης</title>
<style>
:root{--brand:<?= e($color) ?>;--bg:#0b1020;--card:#141b2e;--line:#243049;--text:#eef2ff;--muted:#8b97b5;--ok:#22c55e;--warn:#f59e0b;--bad:#ef4444;--info:#38bdf8}
*{box-sizing:border-box}html,body{margin:0;height:100%;background:var(--bg);color:var(--text);font-family:Inter,"Segoe UI",system-ui,sans-serif;overflow:hidden}
body{display:grid;grid-template-rows:auto auto 1fr;gap:1.4vh;padding:2vh 2vw}
.hd{display:flex;align-items:center;gap:1.5vw}.hd h1{margin:0;font-size:3.2vh;font-weight:800;letter-spacing:-.01em}
.hd .grow{flex:1}.clock{font-size:5vh;font-weight:800;font-variant-numeric:tabular-nums;letter-spacing:-.02em}.date{color:var(--muted);font-size:2vh;text-align:right}
.live{display:inline-flex;align-items:center;gap:.6vw;font-size:1.8vh;color:var(--muted)}.live i{width:1.2vh;height:1.2vh;border-radius:50%;background:var(--ok);box-shadow:0 0 0 .4vh rgba(34,197,94,.2)}
.live.off i{background:var(--bad);box-shadow:0 0 0 .4vh rgba(239,68,68,.2)}
.flow{display:grid;grid-template-columns:repeat(5,1fr);gap:1vw}
.k{background:var(--card);border:1px solid var(--line);border-radius:1.6vh;padding:1.6vh 1.4vw;position:relative;overflow:hidden}
.k small{display:block;color:var(--muted);font-size:1.9vh;font-weight:600}.k b{display:block;font-size:7.5vh;line-height:1.05;font-weight:800;font-variant-numeric:tabular-nums;letter-spacing:-.03em}
.k em{font-style:normal;color:var(--muted);font-size:1.7vh}.k:before{content:"";position:absolute;left:0;top:0;bottom:0;width:.6vh;background:var(--c,var(--brand))}
.main{display:grid;grid-template-columns:1.25fr 1fr;gap:1vw;min-height:0}
.col{display:grid;gap:1.4vh;min-height:0;grid-auto-rows:min-content}
.card{background:var(--card);border:1px solid var(--line);border-radius:1.6vh;padding:1.6vh 1.4vw;min-height:0}
.card h2{margin:0 0 1.2vh;font-size:2.1vh;color:var(--muted);font-weight:700;text-transform:uppercase;letter-spacing:.06em}
.cut{display:grid;grid-template-columns:1fr auto;align-items:center;gap:.4vh 1vw;padding:1.1vh 0;border-top:1px solid var(--line)}.cut:first-of-type{border-top:0}
.cut .n{font-size:2.6vh;font-weight:700}.cut .t{font-size:4.2vh;font-weight:800;font-variant-numeric:tabular-nums;text-align:right}
.cut .s{grid-column:1/-1;display:flex;gap:1.6vw;color:var(--muted);font-size:1.9vh}.cut .s b{color:var(--text);font-variant-numeric:tabular-nums}
.cut.bad .t{color:var(--bad)}.cut.warn .t{color:var(--warn)}.cut.ok .t{color:var(--ok)}.cut.idle .t{color:var(--muted);font-size:3vh}
.bars{display:flex;align-items:flex-end;gap:.35vw;height:16vh}.bars div{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;gap:.6vh}
.bars i{display:block;width:100%;border-radius:.6vh .6vh 0 0;background:color-mix(in srgb,var(--brand) 55%,transparent);min-height:2px}.bars .now i{background:var(--brand)}
.bars span{font-size:1.4vh;color:var(--muted);font-variant-numeric:tabular-nums}
.big{display:grid;grid-template-columns:repeat(3,1fr);gap:1vw;margin-bottom:1.4vh}.big div small{color:var(--muted);font-size:1.8vh;display:block}.big div b{font-size:4.6vh;font-weight:800;font-variant-numeric:tabular-nums}
.ppl{display:grid;gap:.8vh}.p{display:grid;grid-template-columns:3.4vh 1fr auto auto;align-items:center;gap:1vw;font-size:2.4vh}
.p .r{width:3.4vh;height:3.4vh;border-radius:50%;display:grid;place-items:center;background:var(--line);font-weight:800;font-size:1.8vh}.p:first-child .r{background:var(--brand)}
.p b{font-variant-numeric:tabular-nums;font-size:2.8vh}.p em{font-style:normal;color:var(--muted);font-size:1.8vh;min-width:9vw;text-align:right}
.alert{display:flex;align-items:center;gap:1vw;font-size:2.4vh;font-weight:700}.alert b{font-size:4.4vh}.alert.bad{color:var(--bad)}.alert.ok{color:var(--ok)}
.empty{color:var(--muted);font-size:2.2vh;padding:1vh 0}
</style>
</head>
<body>
<div class="hd">
  <h1><?= e($title) ?></h1><span class="live" id="live"><i></i><span>ζωντανά</span></span>
  <div class="grow"></div>
  <div><div class="clock" id="clock"><?= e($d['at']) ?></div><div class="date" id="date"><?= e($d['date']) ?></div></div>
</div>
<div class="flow" id="flow"></div>
<div class="main">
  <div class="col"><div class="card"><h2>Αναχωρήσεις courier</h2><div id="cut"></div></div>
    <div class="card"><h2>Τεμάχια ανά ώρα σήμερα</h2><div class="bars" id="bars"></div></div></div>
  <div class="col"><div class="card"><h2>Σήμερα</h2><div class="big" id="big"></div><div class="ppl" id="ppl"></div></div>
    <div class="card"><h2>Αποστολές</h2><div id="ship"></div></div></div>
</div>
<script>
(function () {
  var KEY = <?= json_encode($key) ?>, D = <?= json_encode($d, JSON_UNESCAPED_UNICODE) ?>, fails = 0;
  // Ζωντανή ενημέρωση: γρήγορος έλεγχος έκδοσης κάθε λίγα δευτερόλεπτα, πλήρη στοιχεία όταν κάτι άλλαξε ή κάθε 30″ (τεμάχια picking)
  var LIVE = <?= (int) \App\Services\Live::seconds() ?> * 1000, V = <?= (int) \App\Services\Live::version() ?>, lastFull = Date.now();
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function n(v) { return v == null ? '—' : Number(v).toLocaleString('el-GR'); }
  function $(id) { return document.getElementById(id); }
  function render(d) {
    var f = d.flow;
    $('flow').innerHTML = [['Έτοιμες για picking', f.ready, 'μερικώς διαθέσιμες ' + n(f.partial), 'var(--info)'], ['Σε picking', f.picking, 'σε καρότσια', 'var(--brand)'],
      ['Για συσκευασία', f.packed, 'περιμένουν εκτέλεση', 'var(--warn)'], ['Έφυγαν σήμερα', f.sent, n(d.total.vouchers) + ' vouchers', 'var(--ok)'],
      ['Τεμάχια σήμερα', d.total.picked, (d.total.per_hour ? n(d.total.per_hour) + ' / ώρα' : '') + (d.total.accuracy != null ? (d.total.per_hour ? ' · ' : '') + 'ακρίβεια ' + String(d.total.accuracy).replace('.', ',') + '%' : ''), 'var(--brand)']]
      .map(function (k) { return '<div class="k" style="--c:' + k[3] + '"><small>' + k[0] + '</small><b>' + n(k[1]) + '</b><em>' + esc(k[2]) + '</em></div>'; }).join('');
    $('cut').innerHTML = d.cutoffs.length ? d.cutoffs.map(function (c) {
      return '<div class="cut ' + c.tone + '"><span class="n">' + esc(c.name) + ' <span style="color:var(--muted);font-weight:500">' + esc(c.time) + '</span></span><span class="t">' + esc(c.left) + '</span>'
        + '<span class="s"><span>να μαζευτούν <b>' + n(c.todo + c.picking) + '</b></span><span>για εκτέλεση <b>' + n(c.packed) + '</b></span><span>έφυγαν <b>' + n(c.sent) + '</b></span></span></div>';
    }).join('') : '<div class="empty">Δεν έχουν οριστεί ώρες αναχώρησης (Ρυθμίσεις → Απόθεμα & κανόνας).</div>';
    var from = 7, to = Math.max(20, d.hour + 1), max = 1;
    for (var h = from; h <= to; h++) { max = Math.max(max, d.hours[h] || 0); }
    var bars = '';
    for (h = from; h <= to; h++) { var v = d.hours[h] || 0; bars += '<div class="' + (h === d.hour ? 'now' : '') + '"><span>' + (v || '') + '</span><i style="height:' + Math.round(100 * v / max) + '%"></i><span>' + h + '</span></div>'; }
    $('bars').innerHTML = bars;
    $('big').innerHTML = '<div><small>Άτομα</small><b>' + n(d.total.people) + '</b></div><div><small>Τεμ. / ώρα</small><b>' + n(d.total.per_hour) + '</b></div><div><small>Vouchers</small><b>' + n(d.total.vouchers) + '</b></div>';
    $('ppl').innerHTML = d.people.length ? d.people.map(function (p, i) {
      return '<div class="p"><span class="r">' + (i + 1) + '</span><span>' + esc(p.name) + '</span><b>' + n(p.picked) + '</b><em>' + (p.per_hour ? n(p.per_hour) + ' / ώρα' : (p.executed ? n(p.executed) + ' εκτελέσεις' : '')) + '</em></div>';
    }).join('') : '<div class="empty">Καμία κίνηση ακόμη σήμερα.</div>';
    $('ship').innerHTML = (d.ship.problems ? '<div class="alert bad"><b>' + n(d.ship.problems) + '</b> αποστολές θέλουν ενέργεια</div>' : '<div class="alert ok">Καμία προβληματική αποστολή</div>')
      + '<div class="empty">Παραδόθηκαν σήμερα: <b style="color:var(--text)">' + n(d.ship.delivered) + '</b></div>';
    $('date').textContent = d.date;
  }
  function tick() { var t = new Date(); $('clock').textContent = String(t.getHours()).padStart(2, '0') + ':' + String(t.getMinutes()).padStart(2, '0'); }
  function load() {
    var full = Date.now() - lastFull >= 30000;
    fetch('/tv/' + KEY + '/data' + (full ? '' : '?v=' + V), { cache: 'no-store', headers: { 'Accept': 'application/json' } }).then(function (r) { if (!r.ok) { throw r; } return r.json(); })
      .then(function (d) { fails = 0; if (d.v) { V = d.v; } if (!d.same) { lastFull = Date.now(); render(d); } $('live').className = 'live'; $('live').lastChild.textContent = 'ζωντανά'; })
      .catch(function () { fails++; $('live').className = 'live off'; $('live').lastChild.textContent = 'χωρίς σύνδεση — δείχνει τα τελευταία στοιχεία'; });
  }
  render(D); tick();
  setInterval(tick, 5000); setInterval(load, LIVE || 30000);
  // Μία φορά τη νύχτα πλήρης επαναφόρτωση (νέα έκδοση εφαρμογής, καθαρή μνήμη)
  setTimeout(function () { location.reload(); }, (24 * 60 - new Date().getHours() * 60 - new Date().getMinutes() + 180) * 60000);
})();
</script>
</body>
</html>
