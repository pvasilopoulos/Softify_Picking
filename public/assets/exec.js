/* Οθόνη Εκτέλεσης batch: ουρά παραγγελιών, έλεγχος με scan, voucher, SoftOne, εκτυπώσεις. */
(function () {
  'use strict';
  var B = window.BATCH;
  if (!B) { return; }
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var money = function (n) { return (Math.round(n * 100) / 100).toFixed(2).replace('.', ',') + ' €'; };
  // Ορατά στοιχεία ειδών και ποσά (Ρυθμίσεις → Εμφάνιση ειδών)
  var IF = B.fields || {}, sh = function (k) { return IF[k] !== false; }, M = IF.money !== false;
  (function () { var c = document.querySelector('#current'), w = c && c.closest('.content'); if (w) { w.classList.add('ximg-' + (IF.img_size || 'm')); } })();
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  var post = function (url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, body: body || '' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); });
  };

  var orders = B.orders, cur = 0, busy = false, filter = 'all', batchMode = B.convertMode === 'batch';
  var viewers = {}, who = function (o) { return viewers[String(o.findoc)] || []; };   // ποιοι άλλοι έχουν ανοιχτή κάθε παραγγελία (παλμός)
  var q = $('#queue'), card = $('#current'), convBar = $('#convBar');
  var carriers = {}; (B.carriers || []).forEach(function (c) { carriers[c.code] = c; });

  // ---- κατάσταση παραγγελίας ------------------------------------------------------------
  var executed = function (o) { return o.status === 'executed'; };
  var away = function (o) { return o.status === 'open' || o.status === 'closed'; };   // εκτός batch: επέστρεψε στις εκκρεμείς ή έκλεισε στο SoftOne
  var isDone = function (o) { return executed(o) || (batchMode && o.packed); };
  var needsVoucher = function (o) { return !!o.carrier && o.carrier !== 'STORE' && o.carrierMode !== 'simple'; };
  var nothing = function (o) { return o.lines.every(function (l) { return l.qty <= 0; }); };
  var allChecked = function (o) { return o.lines.every(function (l) { return l.qty <= 0 || l.checked >= l.qty; }); };
  var pieces = function (o) { return o.lines.reduce(function (a, l) { return a + l.qty; }, 0); };
  var undecided = function (o) { return !!o.needsDecision && o.status === 'batched' && !o.packed; };
  var shortUrl = function (o) { return '/shortages/' + o.findoc + '?back=' + encodeURIComponent('/execute/batch/' + B.batchId); };
  var blocked = function (o) { return B.strict && !o.packed && o.status === 'batched' && o.lines.some(function (l) { return l.qty > 0 && l.alloc < l.qty; }); };
  var firstOpen = function (from) {
    for (var k = 0; k < orders.length; k++) { var i = ((from || 0) + k) % orders.length; if (orders[i].status === 'batched' && !(batchMode && orders[i].packed)) { return i; } }
    return -1;
  };
  var qtext = '', qcarrier = '', qsort = 'tote';
  try { qsort = localStorage.getItem('mys.exec.sort') || 'tote'; } catch (x) {}
  var norm = function (t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  var matches = function (o) {
    if (qcarrier && (o.carrier || '') !== qcarrier) { return false; }
    if (!qtext) { return true; }
    var hay = norm([o.fincode, o.findoc, o.customer, o.phone, o.voucher, o.doc, o.tote, 'T' + o.tote, '#' + o.seq].concat(o.lines.map(function (l) { return l.code + ' ' + l.barcode + ' ' + l.name; })).join(' '));
    return qtext.split(/\s+/).every(function (w) { return hay.indexOf(w) >= 0; });
  };
  var visible = function (o) {
    if (!matches(o)) { return false; }
    return filter === 'all' || (filter === 'todo' && !isDone(o) && !away(o)) || (filter === 'done' && isDone(o)) || (filter === 'err' && !!o.error);
  };

  // ---- εκτυπώσεις & μηνύματα -------------------------------------------------------------
  // Εκτύπωση με τον τρόπο του σταθμού εργασίας (app.js → window.mysPrint)
  var printFrame = function (url) { window.mysPrint(url); };
  var toast = function (msg, kind) {
    var f = document.createElement('div'); f.className = 'xtoast ' + (kind || 'ok'); f.textContent = msg;
    document.body.appendChild(f); setTimeout(function () { f.classList.add('out'); }, 2600); setTimeout(function () { f.remove(); }, 3000);
  };

  // Μικρογραφίες ειδών στην κάρτα της παραγγελίας (έως 4, +N)
  var qthumbs = function (o) {
    var seen = {}, imgs = [];
    if (!sh('image')) { return ''; }
    (o.lines || []).forEach(function (l) { if (l.img && !seen[l.img]) { seen[l.img] = 1; imgs.push(l); } });
    if (!imgs.length) { return ''; }
    var more = imgs.length - 4;
    return '<div class="qthumbs">' + imgs.slice(0, 4).map(function (l) {
      return '<span class="mini-th" title="' + esc(l.name + (l.var ? ' · ' + l.var : '')) + '"><img src="' + esc(l.img) + '" alt="" loading="lazy" onerror="this.remove()"></span>';
    }).join('') + (more > 0 ? '<span class="mini-more">+' + more + '</span>' : '') + '</div>';
  };
  // ---- ουρά ------------------------------------------------------------------------------
  var stateOf = function (o) { return away(o) ? 4 : o.error ? 0 : blocked(o) || undecided(o) ? 3 : isDone(o) ? 5 : o.packed ? 2 : 1; };
  var order = function () {
    var idx = orders.map(function (o, i) { return i; });
    var key = {
      tote: function (i) { return [orders[i].seq]; },
      status: function (i) { return [stateOf(orders[i]), orders[i].seq]; },
      carrier: function (i) { return [orders[i].carrierName || 'ω', orders[i].seq]; },
      pieces: function (i) { return [-pieces(orders[i]), orders[i].seq]; },
      value: function (i) { return [-(orders[i].total || 0), orders[i].seq]; },
      date: function (i) { return [orders[i].date || '', orders[i].seq]; }
    }[qsort] || function (i) { return [orders[i].seq]; };
    return idx.sort(function (a, b) { var x = key(a), y = key(b); for (var k = 0; k < x.length; k++) { if (x[k] < y[k]) { return -1; } if (x[k] > y[k]) { return 1; } } return a - b; });
  };
  var checkPct = function (o) { var t = 0, c = 0; o.lines.forEach(function (l) { if (l.qty > 0) { t += l.qty; c += Math.min(l.checked, l.qty); } }); return t ? Math.round(100 * c / t) : 0; };
  var counts = function () {
    var c = { all: 0, todo: 0, done: 0, err: 0 };
    orders.forEach(function (o) { if (!matches(o)) { return; } c.all++; if (!isDone(o) && !away(o)) { c.todo++; } if (isDone(o)) { c.done++; } if (o.error) { c.err++; } });
    $$('[data-qtabs] button').forEach(function (b) { var n = b.querySelector('i'); if (!n) { n = document.createElement('i'); b.appendChild(n); } n.textContent = c[b.dataset.f]; });
  };
  var renderQueue = function () {
    counts();
    q.innerHTML = order().map(function (i) {
      var o = orders[i];
      if (!visible(o)) { return ''; }
      var cls = (i === cur ? ' on' : '') + (isDone(o) ? ' done' : '') + (o.error ? ' err' : '') + (away(o) ? ' gone' : '') + (o.status === 'closed' ? ' erpgone' : '') + (blocked(o) || undecided(o) ? ' lock' : '');
      var c = o.carrier && carriers[o.carrier];
      var sub = o.error ? '<span class="e">⚠ ' + esc(o.error) + '</span>' : esc(o.customer);
      var pc = checkPct(o);
      return '<div class="qitem' + cls + '" data-i="' + i + '"><span class="tote" title="Α/Α ' + o.seq + ' · τελάρο T' + o.tote + '">' + (isDone(o) ? '✓' : o.seq) + (B.sharedTote && !isDone(o) ? '<small class="qtt">T' + o.tote + '</small>' : '') + '</span>' +
        '<div class="qi"><div class="qrow"><b><span data-cp="' + esc(o.fincode) + '" data-cp-label="Παραγγελία" title="Κλικ για αντιγραφή">' + esc(o.fincode) + '</span>' + (o.priority ? ' <span class="prio" title="Επείγουσα">●</span>' : '') + '</b><span class="qmeta">' + pieces(o) + ' τεμ.' + (M ? ' · ' + money(o.total || 0) : '') + '</span></div>' +
        '<small>' + sub + '</small>' +
        qthumbs(o) +
        (pc > 0 && pc < 100 && !isDone(o) ? '<div class="qprog" title="Έλεγχος με scan"><i style="width:' + pc + '%"></i></div>' : '') +
        '<div class="qchips">' + (who(o).length && !isDone(o) ? '<i class="qwho" title="Ανοιχτή σε άλλο τερματικό">👤 ' + esc(who(o).join(', ')) + '</i>' : '') + (c ? '<i style="--c:' + c.color + '">' + esc(c.name) + '</i>' : '') +
          (o.cod > 0 ? '<i class="warn" title="Αντικαταβολή">💶 ' + (M ? money(o.cod) : 'Αντικ.') + '</i>' : '') +
          (o.voucher ? '<i class="ok" title="' + esc(o.voucher) + '">🎫 ' + esc(String(o.voucher).slice(-6)) + '</i>' : '') + (executed(o) ? '<i class="ok">⇄ ' + esc(o.doc) + '</i>' : o.packed ? '<i class="info">📦</i>' : '') +
          (blocked(o) ? '<i class="bad">🔒</i>' : '') + (undecided(o) ? '<i class="bad" title="Έλλειψη: χρειάζεται απόφαση">⚠ −' + o.short + '</i>' : (o.decision && o.short > 0 && !executed(o) ? '<i class="warn" title="' + esc(o.decisionLabel || '') + '">½</i>' : '')) + '</div></div></div>';
    }).join('') || '<div class="qempty">Καμία παραγγελία σε αυτή την προβολή.</div>';
    var on = q.querySelector('.on'); if (on) { on.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
    var done = orders.filter(isDone).length;
    $('[data-done]').textContent = done;
    (function () {
      var tot = Math.max(1, orders.length), ex = 0, pk = 0, vo = 0, er = 0;
      orders.forEach(function (o) { if (o.error) { er++; } else if (executed(o)) { ex++; } else if (o.packed) { pk++; } else if (o.voucher) { vo++; } });
      var w = function (k) { return (100 * k / tot).toFixed(2) + '%'; };
      var seg = $('[data-seg]');
      if (seg) {
        seg.innerHTML = '<i class="s-ex" style="width:' + w(ex) + '" title="' + ex + ' στο SoftOne"></i><i class="s-pk" style="width:' + w(pk) + '" title="' + pk + ' συσκευασμένες"></i>' +
          '<i class="s-vo" style="width:' + w(vo) + '" title="' + vo + ' με voucher"></i><i class="s-er" style="width:' + w(er) + '" title="' + er + ' σφάλματα"></i>';
      }
      var pct = $('[data-pct]'); if (pct) { pct.textContent = Math.floor(100 * done / tot) + '%'; }
      // ρυθμός: ολοκληρώσεις σε αυτή τη σελίδα → εκτίμηση για τις υπόλοιπες
      window.__xr = window.__xr || { t0: Date.now(), d0: done, last: done };
      var xr = window.__xr, eta = $('[data-eta]');
      if (eta) {
        var mins = (Date.now() - xr.t0) / 60000, made = done - xr.d0, rest = orders.length - done;
        eta.textContent = !rest ? '✓ ολοκληρώθηκε' : (made >= 2 && mins > 0.2 ? '~' + Math.max(1, Math.round(rest / (made / mins))) + '′ για ' + rest + ' ακόμη · ' + (made / mins).toFixed(1).replace('.', ',') + '/λεπτό' : rest + ' απομένουν');
      }
    })();
    var n = function (f) { return orders.filter(f).length; };
    $('[data-kpis]').innerHTML =
      '<span><b>' + n(function (o) { return o.status === 'batched' && !o.packed; }) + '</b> εκκρεμούν</span>' +
      (batchMode ? '<span><b>' + n(function (o) { return o.packed && !executed(o); }) + '</b> συσκευασμένες</span>' : '') +
      '<span><b>' + n(function (o) { return !!o.voucher; }) + '</b> voucher</span>' +
      '<span><b>' + n(executed) + '</b> στο SoftOne</span>' +
      '<span><b>' + orders.reduce(function (a, o) { return a + pieces(o); }, 0) + '</b> τεμάχια</span>' +
      (n(function (o) { return !!o.error; }) ? '<span class="bad"><b>' + n(function (o) { return !!o.error; }) + '</b> σφάλματα</span>' : '');
    renderConv();
  };

  // ---- κάρτα παραγγελίας -------------------------------------------------------------------
  var stepsHtml = function (o) {
    var vNeed = needsVoucher(o);
    var st = [
      ['Έλεγχος', allChecked(o) && !nothing(o) ? 'done' : (B.requireCheck ? 'cur' : 'opt'), allChecked(o) ? 'όλα ✓' : (B.requireCheck ? 'υποχρεωτικός' : 'προαιρετικός')],
      ['Voucher', !vNeed ? 'skip' : o.voucher ? 'done' : 'cur', !vNeed ? 'δεν χρειάζεται' : o.voucher ? o.voucher : (B.auto.voucher ? 'αυτόματα' : 'χειροκίνητα')],
      [batchMode ? 'Συσκευασία' : 'SoftOne', executed(o) || o.packed ? 'done' : 'cur', executed(o) ? o.doc : o.packed ? 'έτοιμη' : (batchMode ? 'στο τέλος' : 'με την Εκτέλεση')],
    ];
    if (batchMode) { st.push(['SoftOne', executed(o) ? 'done' : 'cur', executed(o) ? o.doc : 'τέλος batch']); }
    st.push(['Εκτύπωση', o.printed ? 'done' : 'cur', o.printed ? 'τυπώθηκε' : [B.auto.label && 'ετικέτα', B.auto.slip && 'δελτίο', B.auto.doc && 'απόδειξη'].filter(Boolean).join(' · ') || 'χειροκίνητα']);
    var first = true;
    return '<div class="xsteps">' + st.map(function (s, i) {
      var cls = s[1]; if (cls === 'cur') { cls = first ? 'cur' : ''; first = false; }
      return '<div class="xstep ' + cls + '"><span>' + (s[1] === 'done' ? '✓' : s[1] === 'skip' ? '–' : i + 1) + '</span><div><b>' + s[0] + '</b><small>' + esc(s[2]) + '</small></div></div>';
    }).join('') + '</div>';
  };

  var linesHtml = function (o, locked) {
    return o.lines.map(function (l) {
      var short = l.alloc < l.qty;
      var chk = l.qty > 0 && !locked ? '<small class="chk' + (l.checked >= l.qty ? ' full' : '') + '">' + (l.checked >= l.qty ? '✓ ελέγχθηκε' : 'έλεγχος ' + l.checked + '/' + l.qty) + '</small>' : '';
      var warn = l.short > 0 ? '<small class="w">έλλειψη ' + l.short + '</small>' : (short && !locked ? '<small class="b">' + (B.strict ? '🔒 δεσμευμένο σε άλλη' : 'λείπει απόθεμα') + '</small>' : '');
      return '<div class="xline' + (l.qty > 0 && l.checked >= l.qty ? ' ok' : '') + (l.qty <= 0 ? ' zero' : '') + '">' +
        '<span class="thumb">' + esc(((sh('size') && l.size) || '•').slice(0, 3)) + (l.img && sh('image') ? '<img src="' + esc(l.img) + '" alt="" loading="lazy" onerror="this.remove()">' : '') + '</span>' +
        '<div class="xl"><b>' + esc(sh('name') ? l.name : (l.code || l.name)) + '</b><small>' +
          [esc([sh('color') ? l.color : '', sh('size') ? l.size : ''].filter(Boolean).join(' · ')),
           l.code && sh('sku') && sh('name') ? '<span class="sku-t">SKU ' + esc(l.code) + '</span>' : '',
           l.barcode && l.barcode !== l.code && sh('barcode') ? '<span class="mono">' + esc(l.barcode) + '</span>' : ''].filter(Boolean).join(' · ') + '</small>' +
          (l.bin && sh('bin') ? '<span class="bin">' + esc(l.bin) + '</span>' : '') + '</div>' +
        '<div class="xq"><b>×' + l.qty + '</b>' + chk + warn + '</div></div>';
    }).join('');
  };

  var shipHtml = function (o, locked) {
    var c = o.carrier && carriers[o.carrier];
    var ML = { test: 'API test', live: 'API live', manual: 'χειροκίνητο voucher', simple: 'χωρίς voucher' };
    var opts = '<option value="">↺ Όπως στο SoftOne — ' + esc(o.courier || 'κανένας') + '</option>' + (B.carriers || []).map(function (k) {
      return '<option value="' + k.code + '"' + (o.carrierOverride && o.carrier === k.code ? ' selected' : '') + '>' + esc(k.name) + (ML[k.mode] ? '  ·  ' + ML[k.mode] : '') + '</option>';
    }).join('');
    var h = '<section class="xbox"><h4>🚚 Αποστολή</h4>';
    var modeTxt = o.carrierMode ? { test: 'Test voucher', manual: 'Χειροκίνητο voucher', live: 'Live API', simple: 'Χωρίς voucher' }[o.carrierMode] || o.carrierMode : 'δεν εκδίδεται voucher';
    var lockC = o.voucher || executed(o);
    h += '<div class="xcarrier"><span class="clogo" style="background:' + (c ? c.color : '#94a3b8') + '">' + esc(c ? c.name.slice(0, 2) : '—') + '</span>' +
      '<div><b>' + esc(o.carrierName || 'Χωρίς μεταφορέα') + '</b><small><span class="cmode ' + esc(o.carrierMode || 'none') + '">' + esc(modeTxt) + '</span>' + (o.carrierOverride ? ' · <span class="cover">αλλαγή από «' + esc(o.courier) + '»</span>' : '') + '</small></div></div>' +
      '<label class="xcarrier-pick' + (lockC ? ' locked' : '') + '"><span>' + (lockC ? '🔒 Ο μεταφορέας κλείδωσε με το voucher' : 'Αλλαγή μεταφορέα') + '</span>' +
      '<select class="select" data-carrier' + (lockC ? ' disabled title="Ακυρώστε πρώτα το voucher για αλλαγή μεταφορέα"' : '') + ' aria-label="Αλλαγή μεταφορέα">' + opts + '</select></label>';
    var tags = [];
    if (o.cod > 0) { tags.push('<span class="badge warn">💶 Αντικαταβολή' + (M ? ' ' + money(o.cod) : '') + '</span>'); }
    if (o.locker) { tags.push('<span class="badge">📍 Locker ' + esc(o.locker) + '</span>'); }
    if (tags.length) { h += '<div class="xtags">' + tags.join('') + '</div>'; }
    if (o.voucher) {
      h += '<div class="xvoucher"><div><small>Voucher' + (o.vsrc === 'test' ? ' (TEST)' : '') + (o.vparcels > 1 ? ' · ' + o.vparcels + ' δέματα' : '') + '</small><b class="mono">' + esc(o.voucher) + '</b></div>' +
        '<button class="btn ghost sm" data-copy="' + esc(o.voucher) + '" title="Αντιγραφή">⧉</button></div>' +
        '<div class="xbtns"><button class="btn xb-print" data-act="label">🖨 Ετικέτα voucher ' + KB.kbd('label') + '</button>' +
        (executed(o) ? '' : '<button class="btn ghost danger-t" data-act="cancelv">✕ Ακύρωση voucher</button>') + '</div>';
    } else if (needsVoucher(o)) {
      h += '<div class="xinputs"><label>Δέματα<input class="input" type="number" min="1" max="20" value="' + (o.parcels || 1) + '" data-parcels></label>' +
        '<label>Κιλά<input class="input" inputmode="decimal" placeholder="—" data-weight></label>' +
        (o.carrierMode === 'manual' ? '<label class="w">Αριθμός voucher<input class="input mono" data-voucher placeholder="από το portal"></label>' : '') + '</div>' +
        '<div class="xbtns"><button class="btn xb-voucher" data-act="voucher"' + (locked && !executed(o) ? '' : '') + '>🎫 Έκδοση voucher ' + KB.kbd('voucher') + '</button></div>';
    } else {
      h += '<p class="muted xnote">Δεν χρειάζεται voucher' + (o.carrier === 'STORE' ? ' (παραλαβή από κατάστημα).' : '. Επιλέξτε μεταφορέα για έκδοση.') + '</p>';
    }
    return h + '</section>';
  };

  var softoneHtml = function (o) {
    var h = '<section class="xbox"><h4>⇄ SoftOne</h4>';
    if (executed(o)) {
      h += '<div class="xdoc ok"><small>Παραστατικό</small><b>' + esc(o.doc) + '</b></div>';
    } else {
      var j = o.job;
      h += '<div class="xdoc"><small>Παραστατικό</small><b>' + (o.packed ? 'Συσκευάστηκε — δεν έχει σταλεί' : 'Δεν έχει σταλεί') + '</b>' +
        (j && j.status !== 'done' ? '<small class="b">Τελευταία αποστολή: ' + esc(j.status === 'uncertain' ? 'χωρίς απάντηση — ελέγξτε στο SoftOne' : (j.last_error || j.status)) + '</small>' : '') + '</div>';
    }
    h += '<div class="xbtns">' +
      (executed(o) ? '' : '<button class="btn xb-soft" data-act="softone"' + (nothing(o) || blocked(o) ? ' disabled' : '') + '>⇄ Αποστολή στο SoftOne ' + KB.kbd('softone') + '</button>') +
      '<button class="btn xb-print" data-act="doc"' + (executed(o) ? '' : ' disabled title="Μετά τον μετασχηματισμό στο SoftOne"') + '>🧾 Απόδειξη SoftOne ' + KB.kbd('doc') + '</button>' +
      '<button class="btn" data-act="slip">📄 Δελτίο ' + KB.kbd('slip') + '</button></div>';
    return h + '</section>';
  };

  var custHtml = function (o) {
    return '<section class="xbox"><h4>👤 Πελάτης</h4><div class="xcust"><b>' + esc(o.customer) + '</b>' +
      '<span>' + esc(o.address || '') + '</span><span>' + esc(o.city) + '</span>' +
      (o.phone ? '<a href="tel:' + esc(o.phone) + '">📞 ' + esc(o.phone) + '</a>' : '') + (o.email ? '<a href="mailto:' + esc(o.email) + '">✉ ' + esc(o.email) + '</a>' : '') +
      '</div></section>';
  };

  var EV = { voucher: '🎫 Voucher', voucher_cancel: '✕ Ακύρωση voucher', voucher_error: '⚠ Σφάλμα voucher', execute: '⇄ SoftOne', execute_failed: '⚠ Σφάλμα SoftOne', pack: '📦 Συσκευασία',
    carrier_change: '🚚 Αλλαγή μεταφορέα', print_doc_error: '⚠ Σφάλμα απόδειξης', label_error: '⚠ Σφάλμα ετικέτας', unbatch: '↩ Επιστροφή', outbox_manual_done: '✓ Χειροκίνητη καταχώρηση' };
  var histHtml = function (o) {
    if (!o.history || !o.history.length) { return ''; }
    return '<details class="xhist"><summary>Ιστορικό (' + o.history.length + ')</summary><ul>' + o.history.map(function (e) {
      var d = e.data || {}, extra = d.number || d.doc || d.error || (d.to ? (d.from || '—') + ' → ' + d.to : '');
      return '<li><time>' + esc((e.at || '').slice(5, 16).replace('T', ' ')) + '</time><b>' + esc(EV[e.type] || e.type) + '</b><span>' + esc(extra || '') + '</span><em>' + esc(e.user || '') + '</em></li>';
    }).join('') + '</ul></details>';
  };

  var runLabel = function () {
    var p = [];
    if (B.auto.voucher) { p.push('voucher'); }
    p.push(batchMode ? 'συσκευασία' : 'SoftOne');
    if (B.auto.label || B.auto.slip || (B.auto.doc && !batchMode)) { p.push('εκτύπωση'); }
    return p.join(' + ');
  };

  var renderCard = function (res) {
    var o = orders[cur];
    if (!o) { card.innerHTML = '<div class="empty">Το batch είναι κενό.</div>'; return; }
    var locked = isDone(o) || away(o);
    var status = o.status === 'closed' ? ['bad', '✕ Έκλεισε στο SoftOne'] : o.status === 'open' ? ['', 'Επέστρεψε στις εκκρεμείς'] : executed(o) ? ['ok', '✓ Εκτελέστηκε'] : o.packed ? ['info', '📦 Συσκευάστηκε'] : blocked(o) ? ['bad', '🔒 Δεσμευμένο απόθεμα'] : undecided(o) ? ['bad', '⚠ Έλλειψη — χρειάζεται απόφαση'] : ['brand', 'Προς εκτέλεση'];
    var main;
    if (o.status === 'closed') { main = '<span class="t2 bad-t">Η παραγγελία δεν είναι πια εκκρεμής στο SoftOne (σβήστηκε, ακυρώθηκε ή εκτελέστηκε αλλού) και δεν εκτελείται.' + (o.picked > 0 ? ' Είχαν μαζευτεί <b>' + o.picked + '</b> τεμάχια στο τελάρο T' + o.tote + ': επιστρέψτε τα στο ράφι.' : '') + '</span>'; }
    else if (o.status === 'open') { main = '<span class="t2">Η παραγγελία επέστρεψε στις εκκρεμείς.</span>'; }
    else if (isDone(o) && executed(o)) { main = '<span class="t2">✓ Ολοκληρώθηκε' + (KB.key('run') && KB.rule('auto_next') ? ' — ' + KB.kbd('run') + ' για την επόμενη' : '') + '</span>'; }
    else if (o.packed && batchMode) { main = '<span class="t2">Συσκευάστηκε· ο μετασχηματισμός γίνεται στο τέλος του batch (ή «Αποστολή στο SoftOne»).</span>'; }
    else if (undecided(o)) {
      main = B.canDecide ? '<a class="btn primary xl" href="' + shortUrl(o) + '"><span>⚠ Λείπ' + (o.short === 1 ? 'ει 1 τεμ.' : 'ουν ' + o.short + ' τεμ.') + ' — απόφαση</span><small>μερική αποστολή · αναμονή · αντικατάσταση</small></a>'
        : '<span class="t2 bad-t">Λείπ' + (o.short === 1 ? 'ει 1 τεμάχιο' : 'ουν ' + o.short + ' τεμάχια') + ': η παραγγελία εκτελείται μόλις αποφασίσει ο υπεύθυνος στις «Ελλείψεις».</span>';
    }
    else if (nothing(o)) { main = '<button class="btn lg" data-unbatch>↩ Επιστροφή στις εκκρεμείς</button><span class="t2">Δεν μαζεύτηκε κανένα τεμάχιο.</span>'; }
    else {
      var dis = blocked(o) ? ' disabled title="Το απόθεμα κρατιέται για προηγούμενη παραγγελία"' : (B.requireCheck && !allChecked(o) ? ' disabled title="Ελέγξτε πρώτα όλα τα τεμάχια με scan"' : '');
      main = '<button class="btn primary xl" data-run' + dis + '><span>▶ Εκτέλεση</span><small>' + runLabel() + '</small>' + KB.kbd('run') + '</button>';
    }
    card.innerHTML =
      (who(o).length ? '<div class="xwho">👤 Την έχει ανοιχτή και <b>' + esc(who(o).join(', ')) + '</b> σε άλλο τερματικό · συνεννοηθείτε ποιος θα την εκτελέσει</div>' : '') +
      '<div class="xtop"><span class="big-tote" title="Α/Α ' + o.seq + ' · τελάρο T' + o.tote + '">' + o.seq + (B.sharedTote ? '<small>T' + o.tote + '</small>' : '') + '</span><div class="xtt"><h2><span data-cp="' + esc(o.fincode) + '" data-cp-label="Παραγγελία" title="Κλικ για αντιγραφή">' + esc(o.fincode) + '</span>' + (String(o.fincode) !== String(o.findoc) ? ' <small class="findoc" data-cp="' + o.findoc + '" data-cp-label="FINDOC" title="Κλικ για αντιγραφή">FINDOC ' + o.findoc + '</small>' : '') + (o.priority ? ' <span class="badge bad">Επείγον</span>' : '') + '</h2>' +
        '<div class="t2">' + esc(o.date || '') + ' · ' + esc(o.payment || '—') + (M ? ' · <b>' + money(o.total) + '</b>' : '') + ' · ' + pieces(o) + ' τεμ.</div>' +
        (o.comments ? '<div class="xcomment">📝 ' + esc(o.comments) + '</div>' : '') +
        (o.decision && o.short > 0 ? '<div class="xcomment">½ ' + esc(o.decisionLabel || '') + ' · λείπουν ' + o.short + ' τεμ.' + (B.canDecide ? ' · <a href="' + shortUrl(o) + '">ενημέρωση πελάτη / αλλαγή</a>' : '') + '</div>' : '') + '</div>' +
        '<div class="xst"><span class="xstatus ' + status[0] + '">' + status[1] + '</span>' +
        (!away(o) && !o.packed && !executed(o) ? '<button class="btn ghost sm xunb" data-unbatch title="Η παραγγελία βγαίνει από το batch και επιστρέφει στις εκκρεμείς">↩ Αποδέσμευση ' + KB.kbd('unbatch') + '</button>' : '') +
        (B.canEdit && !executed(o) ? '<a class="btn ghost sm xedit" href="/orders/' + o.findoc + '/edit?back=' + encodeURIComponent(location.pathname) + '" title="Αλλαγή στοιχείων της παραγγελίας (διεύθυνση, τηλέφωνο, σχόλια…) και ενημέρωση SoftOne">✎ Επεξεργασία</a>' : '') + '</div></div>' +
      stepsHtml(o) +
      (res ? '<div class="result ' + (res.ok ? 'ok' : 'err') + '">' + (res.ok ? '✓ ' + esc(res.msg || '') : '✕ ' + esc(res.error) + (res.uncertain ? ' — ελέγξτε στο SoftOne πριν ξαναστείλετε' : '')) + '</div>' : '') +
      '<div class="xgrid"><div class="xcol">' +
        '<section class="xbox"><h4>📦 Είδη <span class="muted">' + o.lines.length + ' γραμμές · ' + pieces(o) + ' τεμ.</span></h4>' + linesHtml(o, locked) +
        (locked ? '' : '<div class="check-bar"><label class="scan-in sm"><span>⌁</span><input data-check placeholder="' + (B.requireCheck ? 'Σκανάρετε κάθε τεμάχιο για έλεγχο' : 'Έλεγχος με scan (προαιρετικός)') + '" autocomplete="off"></label><span class="muted" data-check-msg></span></div>') +
        '</section>' + histHtml(o) +
      '</div><div class="xcol">' + shipHtml(o, locked) + softoneHtml(o) + custHtml(o) + '</div></div>' +
      '<div class="exec-actions">' + main + '<div class="grow"></div>' +
        '<span class="xa-pos muted">' + (cur + 1) + ' / ' + orders.length + '</span>' +
        '<button class="btn" data-prev ' + (cur === 0 ? 'disabled' : '') + ' title="Προηγούμενη">↑</button><button class="btn" data-next ' + (cur >= orders.length - 1 ? 'disabled' : '') + '>Επόμενη ↓</button></div>';
  };

  var select = function (i, res) { cur = Math.max(0, Math.min(orders.length - 1, i)); renderQueue(); renderCard(res); };
  var refresh = function (res) { renderQueue(); renderCard(res); };
  var fail = function (o, r) { o.error = r.error; refresh({ ok: false, error: r.error, uncertain: r.uncertain }); toast(r.error, 'err'); };
  var printAll = function (urls, o) { (urls || []).forEach(function (u) { printFrame(u); }); if (urls && urls.length) { o.printed = true; } };
  var shipBody = function () {
    var pv = card.querySelector('[data-parcels]'), wv = card.querySelector('[data-weight]'), vv = card.querySelector('[data-voucher]');
    return 'parcels=' + encodeURIComponent(pv ? pv.value : 1) + '&weight=' + encodeURIComponent(wv ? wv.value : '') + '&voucher=' + encodeURIComponent(vv ? vv.value : '');
  };
  var setBusy = function (sel, text) { busy = true; var b = card.querySelector(sel); if (b) { b.disabled = true; b.innerHTML = '<span class="spin"></span> ' + text; } };

  // ---- ενέργειες -----------------------------------------------------------------------------
  var run = function () {
    var o = orders[cur];
    if (!o || busy) { return; }
    if (isDone(o) || away(o)) { var nx0 = firstOpen(cur); if (nx0 >= 0) { select(nx0); } return; }
    if (undecided(o)) { if (B.canDecide) { window.location.href = shortUrl(o); } return; }
    if (nothing(o) || blocked(o) || (B.requireCheck && !allChecked(o))) { return; }
    setBusy('[data-run]', batchMode ? 'Συσκευασία…' : 'Αποστολή…');
    post('/execute/' + o.findoc, shipBody()).then(function (r) {
      busy = false;
      if (r.voucher) { o.voucher = r.voucher.number; o.vsrc = r.voucher.source; o.vparcels = +r.voucher.parcels; }
      if (r.ok) {
        o.packed = true; o.error = null; if (r.doc && !batchMode) { o.status = 'executed'; o.doc = r.doc; }
        printAll(r.print, o);
        toast('✓ ' + o.fincode + (batchMode ? ' συσκευάστηκε' : ' → ' + r.doc));
        if (r.warning) { toast('⚠ ' + r.warning, 'warn'); }
        var nx = firstOpen(cur);
        if (nx >= 0) { select(nx); } else { select(cur, { ok: true, msg: batchMode ? 'Όλες συσκευάστηκαν — μετασχηματισμός στο SoftOne από πάνω.' : 'Το batch ολοκληρώθηκε.' }); }
      } else { if (r.packed) { o.packed = true; } fail(o, r); }
    }).catch(function (e) { busy = false; fail(o, { error: String(e) }); });
  };
  var voucher = function () {
    var o = orders[cur]; if (!o || busy || o.voucher || !needsVoucher(o)) { return; }
    setBusy('[data-act="voucher"]', 'Έκδοση voucher…');
    post('/execute/' + o.findoc + '/voucher', shipBody()).then(function (r) {
      busy = false;
      if (!r.ok) { return fail(o, r); }
      o.voucher = r.voucher.number; o.vsrc = r.voucher.source; o.vparcels = +r.voucher.parcels; o.error = null; o.carrierOverride = false;
      printAll(r.print, o); toast('🎫 Voucher ' + o.voucher); refresh({ ok: true, msg: 'Εκδόθηκε voucher ' + o.voucher });
    }).catch(function (e) { busy = false; fail(o, { error: String(e) }); });
  };
  var cancelVoucher = function () {
    var o = orders[cur]; if (!o || busy || !o.voucher) { return; }
    if (!confirm('Ακύρωση του voucher ' + o.voucher + (o.vsrc === 'live' ? ' και στο σύστημα του μεταφορέα' : '') + ';')) { return; }
    busy = true;
    post('/vouchers/' + o.findoc + '/cancel').then(function (r) {
      busy = false;
      if (!r.ok) { return fail(o, r); }
      toast(r.note || 'Το voucher ακυρώθηκε', r.note ? 'err' : 'info'); o.voucher = null; o.vsrc = null; refresh({ ok: true, msg: r.note || 'Το voucher ακυρώθηκε. Μπορείτε να αλλάξετε μεταφορέα ή να εκδώσετε νέο.' });
    });
  };
  var changeCarrier = function (code) {
    var o = orders[cur]; if (!o || busy) { return; }
    busy = true;
    post('/execute/' + o.findoc + '/carrier', 'carrier=' + encodeURIComponent(code)).then(function (r) {
      busy = false;
      if (!r.ok) { fail(o, r); return; }
      o.carrier = r.carrier; o.carrierName = r.carrierName; o.carrierMode = r.carrierMode; o.carrierOverride = code !== '';
      toast('🚚 ' + (r.carrierName || 'Χωρίς μεταφορέα'), 'info'); refresh();
    });
  };
  var softone = function () {
    var o = orders[cur]; if (!o || busy || executed(o) || nothing(o) || blocked(o)) { return; }
    if (needsVoucher(o) && !o.voucher && !confirm('Η παραγγελία δεν έχει voucher. Αποστολή στο SoftOne χωρίς αριθμό voucher;')) { return; }
    setBusy('[data-act="softone"]', 'Αποστολή στο SoftOne…');
    post('/execute/' + o.findoc + '/softone').then(function (r) {
      busy = false;
      if (r.packed) { o.packed = true; }
      if (!r.ok) { return fail(o, r); }
      o.status = 'executed'; o.doc = r.doc; o.error = null;
      printAll((r.print || []).filter(function (u) { return u.indexOf('/print/doc/') === 0; }), o);
      toast('⇄ ' + o.fincode + ' → ' + r.doc); refresh({ ok: true, msg: 'Δημιουργήθηκε ' + r.doc + ' στο SoftOne' });
    }).catch(function (e) { busy = false; fail(o, { error: String(e) }); });
  };
  var printOne = function (what) {
    var o = orders[cur]; if (!o) { return; }
    if (what === 'label' && !o.voucher) { toast('Δεν υπάρχει voucher για εκτύπωση', 'err'); return; }
    if (what === 'doc' && !executed(o)) { toast('Η απόδειξη τυπώνεται μετά την αποστολή στο SoftOne', 'err'); return; }
    printFrame('/print/' + what + '/' + o.findoc); o.printed = true; toast('🖨 ' + { label: 'Ετικέτα', slip: 'Δελτίο', doc: 'Απόδειξη SoftOne' }[what], 'info');
  };

  // Μετασχηματισμός όσων συσκευάστηκαν (τέλος batch): μία-μία, με διακοπή σε αβέβαιη απάντηση
  var waiting = function () { return orders.filter(function (o) { return o.packed && o.status === 'batched'; }); };
  var renderConv = function () {
    if (!convBar) { return; }
    var w = waiting(), left = orders.filter(function (o) { return o.status === 'batched' && !o.packed; }).length;
    convBar.hidden = !w.length;
    if (!w.length || busy) { return; }
    convBar.innerHTML = '<b>📦 ' + w.length + ' συσκευασμένες περιμένουν SoftOne</b><span class="muted">' + (left ? left + ' ακόμη για συσκευασία' : 'όλες συσκευάστηκαν') + '</span><div class="grow"></div>' +
      '<button class="btn primary" data-convert>⇄ Μετασχηματισμός στο SoftOne (' + w.length + ')</button>';
  };
  var convertAll = function () {
    var list = waiting(); if (!list.length || busy) { return; }
    if (!confirm('Μετασχηματισμός ' + list.length + ' παραγγελιών στο SoftOne;')) { return; }
    busy = true; var i = 0, ok = 0, prints = [];
    var step = function () {
      if (i >= list.length) {
        busy = false; refresh();
        prints.forEach(printFrame);
        toast('✓ ' + ok + '/' + list.length + ' μετασχηματίστηκαν στο SoftOne', ok === list.length ? 'ok' : 'err');
        return;
      }
      var o = list[i++];
      convBar.innerHTML = '<b>⇄ SoftOne ' + i + '/' + list.length + '</b><span class="muted">' + esc(o.fincode) + '…</span><div class="progress"><i style="width:' + Math.round(100 * i / list.length) + '%"></i></div>';
      post('/execute/' + o.findoc + '/convert').then(function (r) {
        if (r.ok) { ok++; o.status = 'executed'; o.doc = r.doc; o.error = null; prints = prints.concat(r.print || []); renderQueue(); return step(); }
        o.error = r.error; renderQueue();
        if (r.uncertain) { busy = false; refresh(); alert('Το SoftOne δεν απάντησε για την ' + o.fincode + '. Η διαδικασία σταμάτησε: ελέγξτε στο SoftOne πριν συνεχίσετε.'); return; }
        step();
      }).catch(function (e) { o.error = String(e); step(); });
    };
    step();
  };

  // ---- συμβάντα --------------------------------------------------------------------------------
  card.addEventListener('keydown', function (e) {
    var inp = e.target.closest('[data-check]'); if (!inp || e.key !== 'Enter') { return; }
    e.preventDefault(); e.stopPropagation();
    var code = inp.value.trim(), o = orders[cur]; inp.value = ''; if (!code) { return; }
    post('/execute/' + o.findoc + '/check', 'code=' + encodeURIComponent(code)).then(function (r) {
      if (r.ok) {
        var done = false;
        o.lines.forEach(function (l) { if (!done && (l.barcode === code || l.code === code) && l.checked < l.qty) { l.checked++; done = true; } });
        renderCard(null); var ni = card.querySelector('[data-check]'); if (ni) { ni.focus(); }
        card.querySelector('[data-check-msg]').textContent = '✓ ' + r.message + (allChecked(o) ? ' · όλα ελέγχθηκαν — Enter για εκτέλεση' : '');
        if (allChecked(o)) { var rb = card.querySelector('[data-run]'); if (rb) { rb.disabled = false; rb.focus(); } }
      } else { var msg = card.querySelector('[data-check-msg]'); if (msg) { msg.textContent = '✕ ' + r.message; msg.style.color = 'var(--bad)'; } }
    });
  });
  card.addEventListener('change', function (e) { if (e.target.matches('[data-carrier]')) { changeCarrier(e.target.value); } });
  card.addEventListener('click', function (e) {
    var a = e.target.closest('[data-act]');
    if (a && !a.disabled) {
      var act = a.dataset.act;
      if (act === 'voucher') { voucher(); } else if (act === 'cancelv') { cancelVoucher(); } else if (act === 'softone') { softone(); } else { printOne(act); }
    }
    if (e.target.closest('[data-run]')) { run(); }
    var cp = e.target.closest('[data-copy]'); if (cp && navigator.clipboard) { navigator.clipboard.writeText(cp.dataset.copy); toast('Αντιγράφηκε ' + cp.dataset.copy, 'info'); }
    if (e.target.closest('[data-unbatch]') && confirm('Αποδέσμευση της παραγγελίας ' + orders[cur].fincode + ' από το batch;\nΕπιστρέφει στις εκκρεμείς και μηδενίζονται οι συλλεγμένες ποσότητες της.')) { var ob = orders[cur]; post('/execute/' + ob.findoc + '/unbatch').then(function (r) { if (r.ok) { ob.status = 'open'; toast('Η ' + ob.fincode + ' επέστρεψε στις εκκρεμείς.', 'ok'); var nx = firstOpen(cur); select(nx >= 0 ? nx : cur); } else { toast(r.error, 'err'); } }); }
    if (e.target.closest('[data-next]')) { select(cur + 1); }
    if (e.target.closest('[data-prev]')) { select(cur - 1); }
  });
  // Οριζόντια ουρά (στενή οθόνη): κύλιση με τη ροδέλα του ποντικιού και με σύρσιμο
  var qHoriz = function () { return q.scrollWidth > q.clientWidth + 2 && getComputedStyle(q).overflowX !== 'visible' && q.scrollHeight <= q.clientHeight + 2; };
  q.addEventListener('wheel', function (e) {
    if (!qHoriz() || e.ctrlKey || Math.abs(e.deltaX) > Math.abs(e.deltaY)) { return; }
    var max = q.scrollWidth - q.clientWidth;
    if ((e.deltaY < 0 && q.scrollLeft <= 0) || (e.deltaY > 0 && q.scrollLeft >= max - 1)) { return; }   // στην άκρη: κύλιση της σελίδας
    e.preventDefault();
    q.style.scrollSnapType = 'none';
    q.scrollLeft += e.deltaMode === 1 ? e.deltaY * 32 : e.deltaY;
    clearTimeout(q._snap); q._snap = setTimeout(function () { q.style.scrollSnapType = ''; }, 250);
  }, { passive: false });
  var drag = null, dragged = false;
  q.addEventListener('pointerdown', function (e) {
    if (e.pointerType !== 'mouse' || e.button !== 0 || !qHoriz()) { return; }
    drag = { x: e.clientX, left: q.scrollLeft, id: e.pointerId }; dragged = false;
  });
  q.addEventListener('pointermove', function (e) {
    if (!drag) { return; }
    var dx = e.clientX - drag.x;
    if (!dragged && Math.abs(dx) < 6) { return; }
    if (!dragged) { dragged = true; q.setPointerCapture(drag.id); q.classList.add('dragging'); q.style.scrollSnapType = 'none'; }
    q.scrollLeft = drag.left - dx;
  });
  var endDrag = function () { if (!drag) { return; } drag = null; q.classList.remove('dragging'); q.style.scrollSnapType = ''; };
  q.addEventListener('pointerup', endDrag); q.addEventListener('pointercancel', endDrag);
  // Μετά από σύρσιμο, το κλικ δεν επιλέγει/αντιγράφει (capture: πριν το data-cp)
  q.addEventListener('click', function (e) { if (dragged) { dragged = false; e.preventDefault(); e.stopPropagation(); } }, true);
  q.addEventListener('click', function (e) { var it = e.target.closest('[data-i]'); if (it) { select(+it.dataset.i); } });
  $('[data-qtabs]').addEventListener('click', function (e) {
    var b = e.target.closest('[data-f]'); if (!b) { return; }
    filter = b.dataset.f; $$('[data-qtabs] button').forEach(function (x) { x.classList.toggle('on', x === b); }); renderQueue();
  });
  if (convBar) { convBar.addEventListener('click', function (e) { if (e.target.closest('[data-convert]')) { convertAll(); } }); }
  // Συντομεύσεις από τις Ρυθμίσεις (KB): πλήκτρο ανά ενέργεια + κανόνες
  var clickIn = function (sel) { var b = card.querySelector(sel) || document.querySelector(sel); if (b && !b.disabled) { b.click(); return true; } return false; };
  var KEYACT = {
    run: function () {
      var o = orders[cur];
      if (o && isDone(o)) { if (KB.rule('auto_next')) { var nx = firstOpen(cur + 1); select(nx >= 0 ? nx : cur + 1); } return; }
      if (KB.rule('confirm_run') && !confirm('Εκτέλεση της παραγγελίας ' + (o ? o.fincode : '') + ';')) { return; }
      run();
    },
    next: function () { select(cur + 1); }, prev: function () { select(cur - 1); },
    voucher: voucher, cancelv: function () { clickIn('[data-act="cancelv"]'); },
    softone: function () { if (KB.rule('confirm_softone') && !confirm('Αποστολή της παραγγελίας ' + orders[cur].fincode + ' στο SoftOne;')) { return; } softone(); },
    label: function () { printOne('label'); }, slip: function () { printOne('slip'); }, doc: function () { printOne('doc'); },
    check: function () { var i = card.querySelector('[data-check]'); if (i) { i.focus(); i.select(); } },
    unbatch: function () { clickIn('[data-unbatch]'); },
    tab_todo: function () { clickIn('[data-qtabs] [data-f="todo"]'); }, tab_all: function () { clickIn('[data-qtabs] [data-f="all"]'); }
  };
  document.addEventListener('keydown', function (e) {
    if (document.querySelector('.kb-help')) { return; }
    var a = KB.action(e, Object.keys(KEYACT));
    if (a) { e.preventDefault(); KEYACT[a](); }
  });

  // Εργαλεία λίστας: αναζήτηση (αριθμός, πελάτης, SKU, barcode, voucher, τελάρο), μεταφορέας, σειρά
  (function () {
    var tools = $('[data-qtools]'); if (!tools) { return; }
    var qs = tools.querySelector('[data-qsearch]'), qc = tools.querySelector('[data-qcarrier]'), qo = tools.querySelector('[data-qsort]');
    var seen = {};
    orders.forEach(function (o) { if (o.carrier && !seen[o.carrier]) { seen[o.carrier] = o.carrierName || o.carrier; } });
    qc.innerHTML = '<option value="">Όλοι οι μεταφορείς</option>' + Object.keys(seen).map(function (k) {
      var n = orders.filter(function (o) { return o.carrier === k; }).length;
      return '<option value="' + esc(k) + '">' + esc(seen[k]) + ' (' + n + ')</option>';
    }).join('');
    qo.value = qsort;
    qs.addEventListener('input', function () { qtext = norm(qs.value.trim()); renderQueue(); });
    qs.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { qs.value = ''; qtext = ''; renderQueue(); qs.blur(); }
      if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); var first = q.querySelector('.qitem'); if (first) { select(+first.dataset.i); qs.blur(); } }
    });
    qc.addEventListener('change', function () { qcarrier = qc.value; renderQueue(); });
    qo.addEventListener('change', function () { qsort = qo.value; try { localStorage.setItem('mys.exec.sort', qsort); } catch (x) {} renderQueue(); });
  })();

  // ---- Πολλοί pickers: παλμός κάθε λίγα δευτερόλεπτα ---------------------------------------
  // Λέει στον server ποια παραγγελία βλέπω· παίρνει ποιοι άλλοι είναι στο batch (και πού) και την κοινή πρόοδο ελέγχου με scan.
  var pulseT = null;
  var pulse = function () {
    clearTimeout(pulseT); pulseT = setTimeout(pulse, (B.pulse || 5) * 1000);
    if (document.hidden) { return; }
    var o = orders[cur];
    post('/execute/batch/' + B.batchId + '/pulse', 'findoc=' + (o ? o.findoc : 0)).then(function (r) {
      if (!r || !r.ok) { return; }
      var nv = {};
      (r.viewers || []).forEach(function (v) { var k = String(v.findoc); (nv[k] = nv[k] || []).indexOf(v.user) < 0 && nv[k].push(v.user); });
      var vch = JSON.stringify(nv) !== JSON.stringify(viewers), anyCh = false, curCh = false;
      viewers = nv;
      orders.forEach(function (x, i) {
        x.lines.forEach(function (l) { var s = (r.checks || {})[String(l.id)]; if (s != null && s !== l.checked) { l.checked = s; anyCh = true; if (i === cur) { curCh = true; } } });
      });
      if (vch || anyCh) { renderQueue(); }
      if ((vch || curCh) && !busy && !document.querySelector('dialog[open], .sheet.open')) {
        var inp = card.querySelector('[data-check]'), val = inp ? inp.value : '', foc = inp && document.activeElement === inp;
        renderCard(null);
        var ni = card.querySelector('[data-check]'); if (ni) { ni.value = val; if (foc) { ni.focus(); } }
        if (curCh) { var m = card.querySelector('[data-check-msg]'); if (m) { m.textContent = '↻ ενημερώθηκε ο έλεγχος από άλλο τερματικό'; } }
      }
    }).catch(function () {});
  };
  var selectBase = select;
  select = function (i, res) { var prev = orders[cur]; selectBase(i, res); if (orders[cur] !== prev) { clearTimeout(pulseT); pulseT = setTimeout(pulse, 300); } };
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { pulse(); } });
  window.addEventListener('pagehide', function () {
    if (navigator.sendBeacon) { var fd = new FormData(); fd.append('_csrf', csrf); navigator.sendBeacon('/execute/batch/' + B.batchId + '/leave', fd); }
  });

  // ---- Ζωντανή ενημέρωση (live.js) -------------------------------------------------------
  // Αποδέσμευση από άλλη οθόνη/χρήστη: η παραγγελία βγαίνει από την ουρά επιτόπου (χωρίς ανανέωση).
  // Άλλες αλλαγές άλλου χρήστη σε παραγγελίες αυτού του batch: ανανέωση (ή μπάρα αν δουλεύετε), κρατώντας την ανοιχτή παραγγελία.
  var curKey = 'mys.exec.cur.' + B.batchId;
  document.addEventListener('live:change', function (e) {
    e.preventDefault();
    var d = e.detail, gone = [], other = false, curGone = false;
    var byId = {}; orders.forEach(function (o) { byId[String(o.findoc)] = o; });
    d.changes.forEach(function (c) {
      var o = c.findoc != null ? byId[String(c.findoc)] : null;
      if (c.type === 'unbatch' && o) {
        if (o.status === 'batched' && !o.packed) { o.status = 'open'; gone.push(o.fincode + (c.by && !c.mine ? ' (' + c.by + ')' : '')); if (orders[cur] === o) { curGone = true; } }
      } else if (!c.mine && (o || (c.topics || []).indexOf('batch:' + B.batchId) >= 0)) {
        other = true;
      }
    });
    if (gone.length) {
      toast((gone.length === 1 ? 'Η παραγγελία ' + gone[0] + ' αποδεσμεύτηκε' : 'Αποδεσμεύτηκαν: ' + gone.join(', ')) + ' · βγήκε από την ουρά', 'info');
      if (curGone && !busy) { var nx = firstOpen(cur); select(nx >= 0 ? nx : cur); } else { renderQueue(); if (curGone) { renderCard(); } }
    }
    if ((other || d.reset) && window.Live) {
      try { sessionStorage.setItem(curKey, String((orders[cur] || {}).findoc || '')); } catch (x) {}
      window.Live.reload(d.reset ? 'πολλές αλλαγές' : 'αλλαγές από άλλον χρήστη σε αυτό το batch', function () { var a = document.activeElement; return busy || !!document.querySelector('dialog[open], .sheet.open') || !!(a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && a.value !== '' && !a.hasAttribute('data-parcels')); });
    }
  });

  cur = Math.max(0, firstOpen(0));
  try {
    var keep = sessionStorage.getItem(curKey); sessionStorage.removeItem(curKey);
    if (keep) { orders.forEach(function (o, i) { if (String(o.findoc) === keep) { cur = i; } }); }
  } catch (x) {}
  select(cur);
  pulseT = setTimeout(pulse, 800);
})();
