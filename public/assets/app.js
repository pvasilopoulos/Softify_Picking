/* ---------- Συντομεύσεις πληκτρολογίου (Ρυθμίσεις → Συντομεύσεις) ---------- */
window.KB = (function () {
  var C = window.KEYS || { keys: {}, rules: { enabled: true, hints: true }, labels: {} };
  var NAMED = { Enter: 1, Escape: 1, Tab: 1, Backspace: 1, Delete: 1, Insert: 1, Home: 1, End: 1, PageUp: 1, PageDown: 1, ArrowUp: 1, ArrowDown: 1, ArrowLeft: 1, ArrowRight: 1 };
  var last = 0, burst = false;
  // Πλήκτρο από το συμβάν: γράμματα/ψηφία από τη φυσική θέση (δουλεύει και με ελληνικά), σημεία στίξης όπως πληκτρολογούνται
  var combo = function (e) {
    var k = e.code || '', key;
    if (/^Key[A-Z]$/.test(k)) { key = k.slice(3); }
    else if (/^Digit\d$/.test(k)) { key = k.slice(5); }
    else if (/^Numpad\d$/.test(k)) { key = k.slice(6); }
    else if (/^F\d{1,2}$/.test(e.key)) { key = e.key; }
    else if (e.key === ' ' || k === 'Space') { key = 'Space'; }
    else if (NAMED[e.key]) { key = e.key; }
    else if (e.key === 'NumpadEnter' || k === 'NumpadEnter') { key = 'Enter'; }
    else if (e.key && e.key.length === 1) { key = e.key.toUpperCase(); return (e.ctrlKey ? 'Ctrl+' : '') + (e.altKey ? 'Alt+' : '') + key; }   // στίξη: το Shift είναι μέρος του χαρακτήρα
    else { return ''; }
    return (e.ctrlKey ? 'Ctrl+' : '') + (e.altKey ? 'Alt+' : '') + (e.shiftKey ? 'Shift+' : '') + key;
  };
  var typing = function () {
    var a = document.activeElement;
    return a && (/INPUT|TEXTAREA|SELECT/.test(a.tagName) || a.isContentEditable);
  };
  // Ριπή barcode scanner: πλήκτρα με απόσταση < 35ms
  document.addEventListener('keydown', function (e) {
    var t = e.timeStamp || Date.now(); burst = t - last < 35; last = t;
  }, true);
  var pretty = function (k) {
    return String(k || '').replace('ArrowDown', '↓').replace('ArrowUp', '↑').replace('ArrowLeft', '←').replace('ArrowRight', '→').replace('Space', 'Κενό');
  };
  var api = {
    cfg: C,
    combo: combo,
    pretty: pretty,
    key: function (a) { return C.keys[a] || ''; },
    /** <kbd> για κουμπιά (κενό αν δεν υπάρχει πλήκτρο ή οι ενδείξεις είναι κλειστές) */
    kbd: function (a) { var k = C.keys[a]; return k && C.rules.hints !== false && C.rules.enabled !== false ? '<kbd>' + pretty(k).replace(/</g, '&lt;') + '</kbd>' : ''; },
    /** Ποια ενέργεια (από τη λίστα) αντιστοιχεί στο συμβάν, με τους κανόνες */
    action: function (e, list) {
      if (C.rules.enabled === false || e.repeat && !/Arrow/.test(e.key)) { return null; }
      var c = combo(e); if (!c) { return null; }
      var fkey = /(^|\+)F\d{1,2}$/.test(c);
      if (typing() && !(fkey && C.rules.fkeys_in_input !== false)) { return null; }
      if (C.rules.scanner_guard !== false && burst && !typing()) { return null; }
      for (var i = 0; i < list.length; i++) { if (C.keys[list[i]] && C.keys[list[i]] === c) { return list[i]; } }
      return null;
    },
    is: function (e, a) { return api.action(e, [a]) === a; },
    rule: function (r) { return C.rules[r] !== false && !!C.rules[r]; }
  };
  // Γενικές ενέργειες: μετάβαση σε σελίδες, λίστα συντομεύσεων
  var GO = { go_dashboard: '/dashboard', go_orders: '/orders', go_picking: '/picking', go_execute: '/execute' };
  var help = function () {
    var old = document.querySelector('.kb-help'); if (old) { old.remove(); return; }
    var rows = Object.keys(C.labels).filter(function (a) { return C.keys[a]; }).map(function (a) {
      return '<tr><td>' + C.labels[a] + '</td><td class="r"><kbd>' + pretty(C.keys[a]).replace(/</g, '&lt;') + '</kbd></td></tr>';
    }).join('');
    var d = document.createElement('div'); d.className = 'kb-help';
    d.innerHTML = '<div class="kb-box"><div class="kb-h"><b>⌨ Συντομεύσεις πληκτρολογίου</b><button type="button" class="icon-btn" data-kb-close>✕</button></div>' +
      '<table class="tbl">' + rows + '</table><div class="kb-f muted">Αλλάζουν στις Ρυθμίσεις → Συντομεύσεις · <kbd>Esc</kbd> κλείσιμο</div></div>';
    document.body.appendChild(d);
    d.addEventListener('click', function (e) { if (e.target === d || e.target.closest('[data-kb-close]')) { d.remove(); } });
  };
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { var h = document.querySelector('.kb-help'); if (h) { h.remove(); return; } }
    var a = api.action(e, ['help', 'go_dashboard', 'go_orders', 'go_picking', 'go_execute']);
    if (!a) { return; }
    e.preventDefault();
    if (a === 'help') { help(); } else { location.href = GO[a]; }
  });
  api.help = help;
  return api;
})();

/* Softify Picking v2 — client */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var csrf = ($('meta[name=csrf]') || {}).content || '';
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function post(url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: body || '' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); });
  }

  /* Θέμα & μενού κινητού */
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-theme-toggle]')) {
      var d = document.documentElement, dark = d.dataset.theme ? d.dataset.theme !== 'dark' : !matchMedia('(prefers-color-scheme: dark)').matches;
      d.dataset.theme = dark ? 'dark' : 'light';
      try { localStorage.setItem('theme', d.dataset.theme); } catch (x) {}
    }
    if (e.target.closest('[data-side-toggle]')) { $('#side').classList.toggle('open'); }
  });
  document.addEventListener('keydown', function (e) {
    if (KB.is(e, 'search')) {
      var s = $('[data-autofocus-key="/"]'); if (s) { e.preventDefault(); s.focus(); s.select(); }
    }
  });

  /* ---------- Παραγγελίες: πάνελ & επιλογή ---------- */
  var table = $('#ordersTable');
  if (table) {
    var panel = $('#panel'), form = $('#batchForm');
    table.addEventListener('click', function (e) {
      var tr = e.target.closest('tr[data-findoc]'); if (!tr) { return; }
      $$('tr.sel', table).forEach(function (x) { x.classList.remove('sel'); });
      tr.classList.add('sel');
      if (e.target.closest('input,a,button,label')) { return; }
      openDrawer('<div class="panel-load"><span class="spin"></span></div>');
      fetch('/orders/' + tr.dataset.findoc, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (h) { panel.innerHTML = h; });
    });
    var bg = $('.drawer-bg');
    var openDrawer = function (h) { panel.innerHTML = h; panel.classList.add('open'); if (bg) { bg.hidden = false; } document.body.classList.add('drawer-on'); };
    var closeDrawer = function () { panel.classList.remove('open'); if (bg) { bg.hidden = true; } document.body.classList.remove('drawer-on'); $$('tr.sel', table).forEach(function (x) { x.classList.remove('sel'); }); };
    document.addEventListener('click', function (e) { if (e.target.closest('[data-drawer-close]')) { closeDrawer(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && panel.classList.contains('open')) { closeDrawer(); } });
    var fmtN = function (v, d) { return (+v).toLocaleString('el-GR', { minimumFractionDigits: d || 0, maximumFractionDigits: d || 0 }); };
    var sync = function () {
      if (!form) { return; }
      var boxes = $$('input[name="ids[]"]:checked'), n = boxes.length, pcs = 0, val = 0, cod = 0, nc = 0;
      var noM = false;
      boxes.forEach(function (c) { var tr = c.closest('tr'); pcs += +tr.dataset.pcs || 0; if (tr.dataset.val === '') { noM = true; } val += +tr.dataset.val || 0; var k = tr.dataset.cod === 'x' ? 1 : (+tr.dataset.cod || 0); cod += k; if (k > 0) { nc++; } });
      form.hidden = n === 0; $('[data-sel-count]', form).textContent = n;
      var sm = $('[data-sel-sum]', form);
      if (sm) { sm.textContent = n ? '· ' + fmtN(pcs) + ' τεμ.' + (noM ? '' : ' · ' + fmtN(val, 2) + ' €') + (nc ? ' · ' + nc + ' αντικ.' + (noM ? '' : ' ' + fmtN(cod, 2) + ' €') : '') : ''; }
    };
    // «Πρώτες N»: τσεκάρει τις πρώτες N ορατές παραγγελίες της λίστας (ξανά κλικ = καθαρισμός)
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-sel-first]'); if (!b) { return; }
      var n = +b.dataset.selFirst || 0, boxes = $$('input[name="ids[]"]').filter(function (c) { var tr = c.closest('tr'); return !tr.hidden && tr.offsetParent !== null; });
      var first = boxes.slice(0, n), already = first.length > 0 && boxes.every(function (c, i) { return c.checked === (i < n); });
      boxes.forEach(function (c, i) { c.checked = !already && i < n; });
      b.classList.toggle('on', !already);
      sync();
      if (window.toast) { toast(already ? 'Η επιλογή καθαρίστηκε.' : 'Επιλέχθηκαν οι πρώτες ' + first.length + ' παραγγελίες.', 'ok'); }
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('[data-sel-full]')) { return; }
      $$('input[name="ids[]"]').forEach(function (c) { c.checked = c.closest('tr').dataset.av === 'full'; });
      sync();
    });
    // Συμπαγής προβολή γραμμών (θυμάται την επιλογή)
    var dens = $('[data-density]');
    var setDens = function (on) { table.classList.toggle('dense', on); if (dens) { dens.classList.toggle('on', on); $('[data-density-l]', dens).textContent = on ? 'Άνετη' : 'Συμπαγής'; } };
    try { setDens(localStorage.getItem('mys.orders.dense') === '1'); } catch (e2) {}
    if (dens) { dens.addEventListener('click', function () { var on = !table.classList.contains('dense'); setDens(on); try { localStorage.setItem('mys.orders.dense', on ? '1' : '0'); } catch (e3) {} }); }
    document.addEventListener('change', function (e) {
      if (e.target.matches('[data-check-all]')) { $$('input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; }); }
      sync();
    });
    if (form) { $('[data-clear-sel]', form).addEventListener('click', function () { $$('input[name="ids[]"], [data-check-all]').forEach(function (c) { c.checked = false; }); sync(); }); }
    // Πλοήγηση με πληκτρολόγιο (Ρυθμίσεις → Συντομεύσεις → Λίστα παραγγελιών)
    var cur = -1;
    var rowsAll = function () { return $$('tr[data-findoc]', table).filter(function (r) { return r.offsetParent !== null; }); };
    var focusRow = function (i) {
      var rows = rowsAll(); if (!rows.length) { return; }
      cur = Math.max(0, Math.min(rows.length - 1, i));
      rows.forEach(function (r) { r.classList.toggle('kfocus', r === rows[cur]); });
      rows[cur].scrollIntoView({ block: 'nearest' });
    };
    document.addEventListener('keydown', function (e) {
      if (!window.KB) { return; }
      var a = KB.action(e, ['ord_next', 'ord_prev', 'ord_open', 'ord_select', 'ord_full', 'ord_batch']);
      if (!a) { return; }
      e.preventDefault();
      var vis = rowsAll();
      // Χωρίς επιλεγμένη γραμμή (π.χ. μία μόνο παραγγελία μετά από αναζήτηση): ανοίγει / επιλέγει την πρώτη
      if ((a === 'ord_open' || a === 'ord_select') && (cur < 0 || !vis[cur]) && vis.length) { focusRow(0); }
      var r = vis[cur];
      if (a === 'ord_next') { focusRow(cur + 1); }
      else if (a === 'ord_prev') { focusRow(cur < 0 ? 0 : cur - 1); }
      else if (a === 'ord_open' && r) { r.click(); }
      else if (a === 'ord_select' && r) { var cb = $('input[name="ids[]"]', r); if (cb) { cb.checked = !cb.checked; sync(); warnSel(); } }
      else if (a === 'ord_full') { var b = $('[data-sel-full]'); if (b) { b.click(); } }
      else if (a === 'ord_batch' && form && !form.hidden) { form.requestSubmit(); }
    });
    // Μία μόνο παραγγελία: εστίαση σε αυτή· αν προέκυψε από αναζήτηση, ανοίγει αμέσως
    (function () {
      var vis = rowsAll(); if (vis.length !== 1) { return; }
      focusRow(0);
      if (new URLSearchParams(location.search).get('q')) { vis[0].click(); }
    })();
    // Προειδοποίηση: επιλεγμένες χωρίς πλήρη διαθεσιμότητα
    var warnSel = function () {
      var w = form && $('[data-sel-warn]', form); if (!w) { return; }
      var bad = $$('input[name="ids[]"]:checked').filter(function (c) { return c.closest('tr').dataset.av !== 'full'; }).length;
      w.hidden = !bad; w.textContent = bad ? '⚠ ' + bad + (bad === 1 ? ' δεν είναι πλήρως διαθέσιμη' : ' δεν είναι πλήρως διαθέσιμες') : '';
    };
    document.addEventListener('change', warnSel);
    document.addEventListener('click', function (e) { if (e.target.closest('[data-sel-full],[data-clear-sel]')) { setTimeout(warnSel, 0); } });
    // Προσωπικές προβολές (αποθηκεύονται στη συσκευή)
    var mine = $('[data-ov-mine]');
    if (mine) {
      var loadV = function () { try { return JSON.parse(localStorage.getItem('mys.orders.views') || '[]'); } catch (e4) { return []; } };
      var saveV = function (v) { try { localStorage.setItem('mys.orders.views', JSON.stringify(v)); } catch (e5) {} };
      var esc2 = function (t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
      var drawV = function () {
        mine.innerHTML = loadV().map(function (v, i) {
          return '<a class="ov mine' + (v.q === location.search ? ' on' : '') + '" href="/orders' + esc2(v.q) + '">★ ' + esc2(v.name) + '<i data-ov-del="' + i + '" title="Διαγραφή προβολής">×</i></a>';
        }).join('');
      };
      document.addEventListener('click', function (e) {
        var d = e.target.closest('[data-ov-del]');
        if (d) { e.preventDefault(); var v = loadV(); v.splice(+d.dataset.ovDel, 1); saveV(v); drawV(); return; }
        if (e.target.closest('[data-ov-save]')) {
          if (!location.search || location.search === '?tab=open') { alert('Εφαρμόστε πρώτα φίλτρα, αναζήτηση ή ταξινόμηση και μετά αποθηκεύστε την προβολή.'); return; }
          var name = prompt('Όνομα προβολής (π.χ. «ACS έτοιμες»):');
          if (name && name.trim()) { var v2 = loadV().filter(function (x) { return x.q !== location.search; }); v2.push({ name: name.trim().slice(0, 40), q: location.search }); saveV(v2.slice(-8)); drawV(); }
        }
      });
      drawV();
    }
    if (window.KB) { $$('[data-kbd]').forEach(function (el) { el.innerHTML = KB.kbd(el.dataset.kbd); }); }
  }

  /* ---------- Εκτέλεση batch ---------- */
  // Η οθόνη Εκτέλεσης batch βρίσκεται στο exec.js
})();

/* ---------- Picking με scan ---------- */
(function () {
  'use strict';
  if (!window.PICK) { return; }
  var TERM = document.documentElement.classList.contains('term');
  var P = window.PICK, st = P.state, sel = null, busy = false, hist = [], t0 = Date.now();
  var LS = function (k, d) { try { var v = localStorage.getItem('mys.pick.' + k); return v === null ? d : v; } catch (e) { return d; } };
  var LSset = function (k, v) { try { localStorage.setItem('mys.pick.' + k, v); } catch (e) {} };
  var rfilter = LS('rf', 'todo'), rtext = '', sound = LS('sound', '1') === '1', big = LS('big', '0') === '1', tab = LS('tab', 'route');
  var picks = [];   // χρόνοι επιτυχημένων σαρώσεων (ρυθμός / εκτίμηση)
  var $ = function (s) { return document.querySelector(s); };
  var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };
  var csrf = ($('meta[name=csrf]') || {}).content || '';
  var input = $('#scanInput');
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function q(n) { return (Math.round(n * 100) / 100).toString().replace('.', ','); }
  function norm(t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  // Ορατά στοιχεία ειδών (Ρυθμίσεις → Εμφάνιση ειδών)
  var IF = P.fields || {};
  function sh(k) { return IF[k] !== false; }
  function vr(x) { return [sh('color') ? x.color : '', sh('size') ? x.size : ''].filter(Boolean).join(' · '); }
  function nm(x) { return sh('name') ? x.name : (x.code || x.name); }
  function skuT(x) { return x.code && sh('sku') && sh('name') ? '<span class="sku-t">SKU ' + esc(x.code) + '</span>' : ''; }
  function sub(x) { return [esc(vr(x)), skuT(x)].filter(Boolean).join(' · '); }
  // Ενημερωτικό απόθεμα άλλων χώρων (δεν αφορά τη συλλογή από την αποθήκη)
  function stores(x, cls) {
    if (!x.stores || !x.stores.length) { return ''; }
    return '<div class="st-chips ' + (cls || 'pk-stores') + '" title="Ενημερωτικό απόθεμα άλλων χώρων"><small>Αλλού:</small>' + x.stores.map(function (t) { return '<span class="st-chip">' + esc(t.name) + ' <b class="num">' + q(t.qty) + '</b></span>'; }).join('') + '</div>';
  }
  // Θέσεις: ένα είδος μπορεί να έχει πολλές («D3A / D3B / …»)· στη λίστα στάσεων η πρώτη και «+N»
  function bins(b) { return String(b || '').split(/[\/\\,;|]+/).map(function (x) { return x.trim(); }).filter(Boolean); }
  function binS(x) { var b = bins(x.bin); return sh('bin') ? '<span class="rbin mono"' + (b.length > 1 ? ' title="' + esc(b.join(' / ')) + '"' : '') + '>' + esc(b[0] || '—') + (b.length > 1 ? '<small>+' + (b.length - 1) + '</small>' : '') + '</span>' : ''; }
  function binBig(x) { var b = bins(x.bin); return b.length ? b.map(function (v) { return '<b class="mono">' + esc(v) + '</b>'; }).join('') : '<b class="mono">—</b>'; }
  function left(x) { return Math.max(0, x.qty - x.picked - x.short); }
  var ctx = null;
  (function () { var pk = document.querySelector('.content.pick'); if (pk) { pk.classList.add('img-' + (IF.img_size || 'm')); if (!sh('bin')) { pk.classList.add('no-bin'); } } })();
  function beep(ok) {
    if (!sound) { if (!ok && navigator.vibrate) { navigator.vibrate([80, 40, 80]); } return; }
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      var o = ctx.createOscillator(), g = ctx.createGain(); o.connect(g); g.connect(ctx.destination);
      o.frequency.value = ok ? 880 : 220; o.type = ok ? 'sine' : 'square'; g.gain.value = .08;
      o.start(); o.stop(ctx.currentTime + (ok ? .09 : .3));
      if (!ok && navigator.vibrate) { navigator.vibrate([80, 40, 80]); }
    } catch (e) {}
  }
  function post(url, data) {
    var b = new URLSearchParams(data || {}); b.append('_csrf', csrf);
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': csrf }, body: b }).then(function (r) { return r.json(); });
  }
  /* ---- Χωρίς σύνδεση: οι κινήσεις μπαίνουν σε ουρά στη συσκευή και στέλνονται με τη σειρά μόλις επανέλθει το δίκτυο ---- */
  var QK = 'mys.pick.q.' + P.id + '.' + P.me, queue = [], conflicts = [], flushing = false, authLost = false, netDown = false;
  try { queue = JSON.parse(localStorage.getItem(QK) || '[]') || []; } catch (e) { queue = []; }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  var SK = 'mys.pick.s.' + P.id + '.' + P.me;
  function srvNow() { return (P.ts || 0) + (Date.now() - t0) / 1000; }
  try { var snap = JSON.parse(localStorage.getItem(SK) || 'null'); if (snap && snap.state && snap.at > (P.ts || 0)) { st = snap.state; } } catch (e) {}
  var base = clone(st);
  function keep(s) { base = s; try { localStorage.setItem(SK, JSON.stringify({ at: srvNow(), state: s })); } catch (e) {} }
  function uid() { return Date.now().toString(36) + Math.random().toString(36).slice(2, 10); }
  function saveQ() { try { if (queue.length) { localStorage.setItem(QK, JSON.stringify(queue)); } else { localStorage.removeItem(QK); } } catch (e) {} renderNet(); }
  function stopLeft(x) { return Math.max(0, x.qty - x.picked - x.short); }
  function bump(S, s, t, dp, ds) { t.picked += dp; t.short += ds; s.picked += dp; s.short += ds; S.total.picked += dp; S.total.short += ds; s.done = s.picked + s.short >= s.qty; }
  function locScan(S, code) {
    var c = S.stops.filter(function (s) { return s.barcode === code || s.code === code; });
    if (!c.length) { return { ok: false, result: 'unknown', message: 'Το είδος δεν ανήκει σε αυτό το batch.' }; }
    var s = c.filter(function (x) { return stopLeft(x) > 0; })[0];
    if (!s) { return { ok: false, result: 'extra', message: 'Αυτό το είδος έχει ήδη μαζευτεί σε όλη την ποσότητα.' }; }
    var t = s.targets.slice().sort(function (a, b) { return a.tote - b.tote; }).filter(function (x) { return x.picked + x.short < x.qty; })[0];
    bump(S, s, t, Math.min(1, t.qty - t.picked - t.short), 0);
    return { ok: true, result: 'ok', tote: t.tote, fincode: t.fincode, item: [s.name, s.color, s.size].filter(Boolean).join(' · ') };
  }
  function locShort(S, mtrl, found) {
    var s = S.stops.filter(function (x) { return x.mtrl === mtrl; })[0];
    if (!s) { return { ok: false, put: [], short: 0 }; }
    var rest = {};
    S.stops.forEach(function (x) { x.targets.forEach(function (t) { rest[t.tote] = (rest[t.tote] || 0) + Math.max(0, t.qty - t.picked - t.short); }); });
    var rows = s.targets.filter(function (t) { return t.picked + t.short < t.qty; }).map(function (t) { var m = t.qty - t.picked - t.short; return { t: t, miss: m, rest: rest[t.tote] - m }; })
      .sort(function (a, b) { var da = a.rest <= 0 ? 0 : 1, db = b.rest <= 0 ? 0 : 1; return da - db || (da === 0 ? a.miss - b.miss : 0) || a.t.tote - b.t.tote; });
    var av = found, put = [], sh = 0;
    rows.forEach(function (r) { var tk = Math.min(r.miss, av); av -= tk; if (tk > 0) { put.push({ tote: r.t.tote, fincode: r.t.fincode, qty: tk }); } sh += r.miss - tk; bump(S, s, r.t, tk, r.miss - tk); });
    return { ok: true, put: put, short: sh };
  }
  var LOC = {
    scan: function (S, d) { return locScan(S, d.code); },
    all: function (S, d) { var r = locShort(S, +d.mtrl, 1e9); r.ok = r.put.length > 0; return r; },
    shortage: function (S, d) { return locShort(S, +d.mtrl, +d.found || 0); }
  };
  function rebuild() { var S = clone(base); queue.forEach(function (it) { LOC[it.kind](S, it.data); }); st = S; }
  function send(kind, data, it) {
    var b = new URLSearchParams(data || {}); b.append('_csrf', csrf);
    if (it) { b.append('cid', it.cid); b.append('ago', String(Math.max(0, Math.round((Date.now() - it.t) / 1000)))); }
    // Το WiFi μπορεί να είναι «συνδεδεμένο» χωρίς να φτάνει στον server: μετά από 6″ η κίνηση θεωρείται χωρίς σύνδεση
    var ctl = window.AbortController ? new AbortController() : null, tm = ctl ? setTimeout(function () { ctl.abort(); }, 6000) : 0;
    return fetch('/pick/' + P.id + '/' + kind, { method: 'POST', credentials: 'same-origin', signal: ctl ? ctl.signal : undefined, headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': csrf }, body: b })
      .then(function (r) {
        clearTimeout(tm); netDown = false;
        if ((r.headers.get('content-type') || '').indexOf('json') >= 0) { return r.json(); }
        // Έληξε η σύνδεση (401 / CSRF 419 / ανακατεύθυνση στο login) ή σφάλμα του server
        var e = new Error('http'); if (r.status === 401 || r.status === 403 || r.status === 419 || r.redirected) { e.auth = true; } else { e.server = r.status; } throw e;
      }, function () { clearTimeout(tm); netDown = true; var e = new Error('net'); e.net = true; throw e; });
  }
  function enqueue(kind, data) {
    var r = LOC[kind](st, data);
    queue.push({ cid: uid(), kind: kind, data: data, t: Date.now(), bad: !r.ok });
    saveQ(); r.offline = true;
    return r;
  }
  // Κάθε ενέργεια: με σύνδεση στέλνεται αμέσως· χωρίς σύνδεση (ή με κινήσεις σε αναμονή, για να κρατηθεί η σειρά) μπαίνει στην ουρά
  function act(kind, data) {
    if (queue.length || navigator.onLine === false || authLost || netDown) { var r = enqueue(kind, data); flush(); return Promise.resolve(r); }
    return send(kind, data).catch(function (e) { if (e.server) { throw e; } if (e.auth) { authLost = true; } return enqueue(kind, data); });
  }
  function flush() {
    if (flushing || !queue.length || navigator.onLine === false) { renderNet(); return; }
    if (netDown && Date.now() - (flush.last || 0) < 3000) { renderNet(); return; }
    flush.last = Date.now();
    flushing = true; renderNet();
    var it = queue[0];
    send(it.kind, it.data, it).then(function (r) {
      queue.shift(); authLost = false; flushing = false;
      if (!r.ok && r.result !== 'dup' && !it.bad) { conflicts.push({ it: it, msg: r.message || r.result }); }
      if (r.state) { keep(r.state); }
      saveQ();
      if (queue.length) { flush(); return; }
      st = clone(base); render();
      toast(!conflicts.length, '✓ Live ξανά · συγχρονίστηκε', conflicts.length ? conflicts.length + ' κινήσεις δεν καταχωρήθηκαν — δείτε επάνω' : 'Όλες οι κινήσεις στάλθηκαν');
    }, function (e) {
      flushing = false;
      // Σφάλμα του server σε μία κίνηση: δεν μπλοκάρει την ουρά (φαίνεται στη λίστα) — η επόμενη συνεχίζει
      if (e.server) { queue.shift(); conflicts.push({ it: it, msg: 'σφάλμα server (' + e.server + ')' }); saveQ(); if (queue.length) { flush(); } else { rebuild(); render(); lastPoll = 0; } return; }
      if (e.auth) { authLost = true; } renderNet();
    });
  }
  function renderNet() {
    var el = document.getElementById('pkNet');
    if (!el) { el = document.createElement('div'); el.id = 'pkNet'; el.className = 'pk-net'; el.setAttribute('role', 'status'); var tt = $('#toast'); tt.parentNode.insertBefore(el, tt); }
    var off = navigator.onLine === false || netDown, n = queue.length, h = '';
    if (authLost && n) { h = '<span class="pk-net-ic">🔒</span><div><b>Η σύνδεσή σας έληξε</b><small>' + n + ' κινήσεις κρατούνται σε αυτή τη συσκευή. Συνδεθείτε ξανά (ίδιος χρήστης) και ανοίξτε αυτό το picking· θα σταλούν αυτόματα.</small></div><button type="button" class="btn sm" data-net-login>Σύνδεση</button>'; }
    else if (off) { h = '<span class="pk-net-ic">📴</span><div><b>' + (navigator.onLine === false ? 'Χωρίς σύνδεση' : 'Ο server δεν απαντά') + ' — συνεχίστε κανονικά</b><small>' + (n ? n + ' κινήσεις θα σταλούν μόλις επανέλθει το δίκτυο.' : 'Οι σαρώσεις κρατούνται στη συσκευή μέχρι να επανέλθει το δίκτυο.') + '</small></div>'; }
    else if (n) { h = '<span class="pk-net-ic">⟳</span><div><b>Αποστολή ' + n + ' κινήσεων…</b><small>Έγιναν χωρίς σύνδεση· στέλνονται με τη σειρά.</small></div>'; }
    if (conflicts.length) {
      h += '<div class="pk-net-c"><b>⚠ ' + conflicts.length + ' κινήσεις δεν καταχωρήθηκαν</b> (άλλαξε κάτι όσο ήσασταν εκτός σύνδεσης — ελέγξτε τα τελάρα):<ul>' + conflicts.map(function (c) {
        return '<li>' + esc(c.it.kind === 'scan' ? c.it.data.code : c.it.kind === 'all' ? 'Όλα' : 'Έλλειψη') + ' · ' + esc(c.msg) + '</li>'; }).join('') + '</ul><button type="button" class="btn sm" data-net-ok>Εντάξει</button></div>';
    }
    el.hidden = !h; el.className = 'pk-net' + (off ? ' off' : '') + (authLost && n ? ' auth' : '') + (conflicts.length ? ' conf' : ''); el.innerHTML = h;
    var pk = document.querySelector('.content.pick'); if (pk) { pk.classList.toggle('offline', off); }
    // Ένδειξη στην κορυφή: Live / Offline / Αποστολή / Σύνδεση έληξε
    var lv = document.querySelector('[data-live]');
    if (lv) {
      var mode = authLost && n ? 'auth' : off ? 'off' : n ? 'sync' : 'live';
      var txt = { live: 'Live', off: 'Offline', sync: '⟳ ' + n, auth: 'Σύνδεση' }[mode];
      var tip = { live: 'Συνδεδεμένο: οι σαρώσεις καταχωρούνται αμέσως', off: (navigator.onLine === false ? 'Χωρίς WiFi' : 'Ο server δεν απαντά') + (n ? ' · ' + n + ' κινήσεις στη συσκευή' : ' · οι σαρώσεις κρατούνται στη συσκευή'), sync: 'Στέλνονται ' + n + ' κινήσεις που έγιναν χωρίς σύνδεση', auth: 'Η σύνδεση έληξε · ' + n + ' κινήσεις στη συσκευή' }[mode];
      lv.className = 'pk-live ' + mode; lv.querySelector('b').textContent = txt; lv.title = tip; lv.setAttribute('aria-label', tip);
      var was = renderNet.mode;
      if (was && was !== mode) {
        if (mode === 'off' && (was === 'live' || was === 'sync')) { toast(false, '📴 Χάθηκε η σύνδεση', 'Συνεχίστε κανονικά· οι σαρώσεις κρατούνται στη συσκευή'); }
        else if (mode === 'live' && (was === 'off' || was === 'auth')) { toast(true, '✓ Live ξανά', 'Η σύνδεση επανήλθε'); }
      }
      renderNet.mode = mode;
    }
  }
  window.addEventListener('online', function () { renderNet(); flush(); });
  window.addEventListener('offline', renderNet);
  setInterval(function () { if (queue.length) { flush(); } }, 5000);
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-net-ok]')) { conflicts = []; renderNet(); }
    if (e.target.closest('[data-net-login]')) { window.location.reload(); }
  });
  // Η σελίδα και τα αρχεία της αποθηκεύονται στη συσκευή αμέσως (όχι μόνο στο επόμενο άνοιγμα), ώστε ανανέωση χωρίς δίκτυο να μη χάνει τη σελίδα
  // Ένδειξη «Διαθέσιμο offline»: ✓ όταν η σελίδα είναι αποθηκευμένη σε αυτή τη συσκευή
  function offState(mode, tip) {
    var b = document.querySelector('[data-offline]'); if (!b) { return; }
    var txt = { ok: 'Διαθέσιμο offline', saving: 'Αποθήκευση…', no: 'Όχι offline' }[mode];
    b.hidden = false; b.className = 'pk-off ' + mode; b.querySelector('b').textContent = txt; b.title = tip; b.setAttribute('aria-label', tip);
  }
  var canCache = 'caches' in window && 'serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost');
  if (!canCache) {
    offState('no', location.protocol !== 'https:' ? 'Δεν αποθηκεύεται για χρήση χωρίς δίκτυο: η εφαρμογή πρέπει να ανοίγει με https://' : 'Ο browser αυτής της συσκευής δεν υποστηρίζει χρήση χωρίς δίκτυο');
  } else {
    var okTip = 'Διαθέσιμο offline: αυτό το picking είναι αποθηκευμένο στη συσκευή· αν πέσει το WiFi, ανοίγει και συνεχίζετε κανονικά';
    var own = [].slice.call(document.querySelectorAll('link[rel=stylesheet][href^="/"], script[src^="/"]')).map(function (n) { return n.getAttribute('href') || n.getAttribute('src'); });
    caches.open('mys-pick-v2').then(function (c) {
      return c.match(location.pathname).then(function (had) {
        if (navigator.onLine === false) { if (had) { offState('ok', okTip); } else { offState('no', 'Η σελίδα δεν έχει αποθηκευτεί ακόμη· ανοίξτε την μία φορά με σύνδεση'); } return; }
        offState(had ? 'ok' : 'saving', had ? okTip : 'Αποθήκευση στη συσκευή για χρήση χωρίς δίκτυο…');
        return fetch(location.pathname, { credentials: 'same-origin' }).then(function (res) {
          if (!res.ok || res.redirected) { throw new Error('http'); }
          return c.put(location.pathname, res);
        }).then(function () { return c.addAll(own); }).then(function () { offState('ok', okTip); }, function () {
          if (!had) { offState('no', 'Δεν αποθηκεύτηκε για χρήση χωρίς δίκτυο· θα ξαναδοκιμάσει στο επόμενο άνοιγμα'); }
        });
      });
    }).catch(function () { offState('no', 'Ο browser δεν επέτρεψε αποθήκευση (π.χ. ιδιωτική περιήγηση ή γεμάτος χώρος)'); });
  }
  function toast(ok, bigTxt, small, tote) {
    var t = $('#toast'); t.hidden = false; t.className = 'pick-toast ' + (ok ? 'ok' : 'err');
    t.innerHTML = (tote ? '<span class="pt-tote">T' + esc(tote) + '</span>' : '') + '<div><b>' + esc(bigTxt) + '</b><span>' + esc(small || '') + '</span></div>';
    clearTimeout(toast.t); toast.t = setTimeout(function () { t.hidden = true; }, ok ? 2200 : 3500);
  }
  function scanState(txt, cls) { var s = $('[data-scan-state]'); s.textContent = txt; s.className = 'pk-scan-state ' + (cls || ''); }
  function current() {
    if (sel !== null && st.stops[sel] && !st.stops[sel].done) { return sel; }
    for (var i = 0; i < st.stops.length; i++) { if (!st.stops[i].done) { return i; } }
    return -1;
  }
  function upcoming(c, n) {
    var out = [];
    for (var i = 1; i < st.stops.length && out.length < n; i++) { var j = (c + i) % st.stops.length; if (!st.stops[j].done && j !== c) { out.push(j); } }
    return out;
  }
  function one() { return st.totes === 'single'; }
  function totes() {
    var m = {};
    st.stops.forEach(function (s) {
      s.targets.forEach(function (t) {
        var k = t.tote; m[k] = m[k] || { tote: t.tote, fincode: t.fincode, orders: [], qty: 0, picked: 0, short: 0, items: 0 };
        if (m[k].orders.indexOf(t.fincode) < 0) { m[k].orders.push(t.fincode); m[k].fincode = m[k].orders.length > 1 ? m[k].orders.length + ' παραγγελίες' : t.fincode; }
        m[k].qty += t.qty; m[k].picked += t.picked; m[k].short += t.short; m[k].items++;
      });
    });
    return Object.keys(m).map(function (k) { return m[k]; }).sort(function (a, b) { return a.tote - b.tote; });
  }
  function rateInfo() {
    var now = Date.now(), recent = picks.filter(function (t) { return now - t < 15 * 60000; });
    if (recent.length < 3) { return null; }
    var mins = Math.max(0.5, (now - recent[0]) / 60000), r = recent.length / mins;
    var rem = st.total.qty - st.total.picked - st.total.short;
    return { rate: r, eta: rem > 0 ? rem / r : 0 };
  }
  function img(x, cls) { if (!sh('image')) { return ''; } return '<span class="mini-th ' + (cls || '') + '" title="' + esc(x.name) + '">' + (x.image ? '<img src="' + esc(x.image) + '" alt="" loading="lazy" onerror="this.remove()">' : '') + '</span>'; }
  function kb(a) { return window.KB ? KB.kbd(a) : ''; }

  function renderGone() {
    var g = st.gone || [], el = document.getElementById('pkGone'); if (!el) { return; }
    el.hidden = !g.length; if (!g.length) { el.innerHTML = ''; return; }
    var back = g.filter(function (x) { return x.picked > 0; });
    el.innerHTML = '<span class="pk-gone-ic">!</span><div><b>' + (g.length === 1 ? 'Μία παραγγελία έκλεισε' : g.length + ' παραγγελίες έκλεισαν') + ' στο SoftOne και βγήκαν από τη διαδρομή</b>' +
      '<div class="pk-gone-l">' + g.map(function (x) { return '<span><b>T' + x.tote + '</b> ' + esc(x.fincode) + (x.picked > 0 ? ' · <em>' + x.picked + ' τεμ. στο τελάρο</em>' : '') + '</span>'; }).join('') + '</div>' +
      (back.length ? '<small>Επιστρέψτε στο ράφι τα είδη που είχαν μπει στ' + (back.length === 1 ? 'ο τελάρο' : 'α τελάρα') + ' ' + back.map(function (x) { return 'T' + x.tote; }).join(', ') + '.</small>' : '<small>Δεν είχε μαζευτεί κανένα είδος τους.</small>') + '</div>';
  }
  function renderLock() {
    var el = document.getElementById('pkLock'), pk = document.querySelector('.content.pick'), lk = st.lock;
    if (pk) { pk.classList.toggle('locked', !!lk); }
    if (el) {
      el.hidden = !lk;
      el.innerHTML = lk ? '<span class="pk-gone-ic">🔒</span><div><b>Το picking το μαζεύει ο/η ' + esc(lk.name) + '</b><small>Τελευταία κίνηση ' + esc(lk.seen.slice(11, 16)) + ' · ελευθερώνεται αυτόματα μετά από ' + P.lockMin + '′ αδράνειας</small></div>' +
        '<form method="post" action="/pick/' + P.id + '/take" data-take="' + esc(lk.name) + '"><input type="hidden" name="_csrf" value="' + esc(csrf) + '"><button class="btn sm">Ανάληψη</button></form>' : '';
    }
    var w = document.querySelector('[data-pickers]');
    if (w) {
      var others = (st.pickers || []).filter(function (p) { return p.id !== P.me; });
      w.hidden = !st.multi || !others.length;
      w.innerHTML = 'Μαζεύουν επίσης: ' + others.map(function (p) { return '<i>' + esc(p.name) + '</i>'; }).join('');
    }
  }
  function render() {
    renderGone(); renderLock();
    var c = current(), s = st.stops[c];
    var done = st.total.picked + st.total.short, pct = st.total.qty ? Math.floor(100 * done / st.total.qty) : 0;
    $('[data-picked]').textContent = q(done);
    $('[data-total]').textContent = q(st.total.qty);
    $('[data-pct]').textContent = pct + '%';
    $('[data-ring]').style.setProperty('--p', pct);
    var nLeft = st.stops.filter(function (x) { return !x.done; }).length;
    $('[data-stops-left]').textContent = nLeft + ' / ' + st.stops.length;
    $('[data-short-total]').textContent = q(st.total.short);
    var tb = $('[data-tbar]'); if (tb) { tb.style.width = pct + '%'; $('[data-tq]').textContent = q(done) + ' / ' + q(st.total.qty) + ' τεμ.'; $('[data-ts]').textContent = 'στάση ' + Math.min(st.stops.length, st.stops.length - nLeft + 1) + ' / ' + st.stops.length; }
    var ri = rateInfo();
    $('[data-rate]').textContent = ri ? q(Math.round(ri.rate * 10) / 10) + ' τεμ./λ' : '—';
    $('[data-eta]').textContent = !ri ? '—' : ri.eta < 1 ? '< 1′' : ri.eta < 60 ? '~' + Math.round(ri.eta) + '′' : '~' + Math.floor(ri.eta / 60) + 'ω ' + Math.round(ri.eta % 60) + '′';
    $('[data-left-n]').textContent = nLeft;
    var T = totes();
    $('[data-totes-n]').textContent = T.filter(function (t) { return t.picked + t.short >= t.qty; }).length + '/' + T.length;
    $('[data-log-n]').textContent = hist.length || '';

    // Διαδρομή
    var words = rtext ? rtext.split(/\s+/) : [];
    $('#route').innerHTML = st.stops.map(function (x, i) {
      if (rfilter === 'todo' && x.done && i !== c) { return ''; }
      if (rfilter === 'short' && !(x.short > 0)) { return ''; }
      if (words.length) {
        var hay = norm([x.name, x.code, x.barcode, x.model, x.bin, x.color, x.size].concat(x.targets.map(function (t) { return 'T' + t.tote + ' ' + t.fincode; })).join(' '));
        if (!words.every(function (w) { return hay.indexOf(w) >= 0; })) { return ''; }
      }
      var p = x.qty ? Math.round(100 * (x.picked + x.short) / x.qty) : 0;
      return '<div class="rstop' + (i === c ? ' on' : '') + (x.done ? ' done' : '') + (x.short > 0 ? ' has-short' : '') + '" data-i="' + i + '">' + binS(x) +
        img(x, 'rthumb') +
        '<div class="rinfo"><b>' + esc(nm(x)) + '</b><small>' + sub(x) + '</small>' +
          '<div class="rtotes">' + x.targets.map(function (t) { return '<span class="' + (t.picked + t.short >= t.qty ? 'ok' : '') + '">T' + t.tote + (t.qty > 1 ? '×' + q(t.qty) : '') + '</span>'; }).join('') + '</div></div>' +
        '<span class="rq">' + (x.done ? (x.short > 0 ? '<span class="badge warn">−' + q(x.short) + '</span>' : '<span class="rok">✓</span>') : '<b class="num">' + q(x.picked) + '/' + q(x.qty) + '</b><i class="rbar"><i style="width:' + p + '%"></i></i>') + '</span></div>';
    }).join('') || '<div class="muted slog-empty">Καμία στάση σε αυτή την προβολή.</div>';
    $$('[data-rf]').forEach(function (b) { b.classList.toggle('on', b.dataset.rf === rfilter); });

    // Τελάρα
    $('#toteGrid').innerHTML = T.map(function (t) {
      var full = t.picked + t.short >= t.qty, p = t.qty ? Math.round(100 * (t.picked + t.short) / t.qty) : 0;
      var here = s && s.targets.some(function (x) { return x.tote === t.tote && x.picked + x.short < x.qty; });
      return '<div class="tg' + (full ? ' full' : '') + (here ? ' here' : '') + (t.short > 0 ? ' short' : '') + '" title="' + esc(t.orders.join(', ')) + '"><b>T' + t.tote + '</b><small>' + esc(t.fincode) + '</small>' +
        '<span class="num">' + q(t.picked) + '/' + q(t.qty) + (t.short > 0 ? ' · <em>−' + q(t.short) + '</em>' : '') + '</span><i class="rbar"><i style="width:' + p + '%"></i></i></div>';
    }).join('');

    // Τρέχουσα στάση
    if (!s) {
      $('#currentStop').innerHTML = '<div class="pk-done"><div class="pk-done-ic">✅</div><b>Όλα τα είδη μαζεύτηκαν</b>' +
        (st.total.short > 0 ? '<div class="muted">Με ' + q(st.total.short) + ' τεμ. σε έλλειψη</div>' : '<div class="muted">Χωρίς ελλείψεις</div>') +
        '<button class="btn primary lg" onclick="document.getElementById(\'finishForm\').requestSubmit()">Ολοκλήρωση → Εκτέλεση</button></div>';
      $('#upNext').innerHTML = '';
      scanState('ολοκληρώθηκε', 'ok');
    } else {
      var need = left(s), pos = st.stops.filter(function (x, i) { return x.done || i === c; }).length;
      $('#currentStop').innerHTML =
        '<div class="pk-stop-h"><span>Στάση <b>' + pos + '</b> από ' + st.stops.length + '</span>' + (sel !== null && sel === c ? '<span class="badge info">επιλεγμένη</span>' : '') + '<div class="grow"></div>' +
          '<span class="muted">' + s.targets.length + ' παραγγελ' + (s.targets.length === 1 ? 'ία' : 'ίες') + '</span></div>' +
        '<div class="stop-top">' + (sh('bin') ? '<div class="stop-bin' + (bins(s.bin).length > 1 ? ' multi' : '') + '"><small>' + (bins(s.bin).length > 1 ? bins(s.bin).length + ' ΘΕΣΕΙΣ' : 'ΘΕΣΗ') + '</small>' + binBig(s) + '</div>' : '') +
        (s.image && sh('image') ? '<img class="stop-img" src="' + esc(s.image) + '" alt="" loading="lazy" onerror="this.remove()">' : '') +
        '<div class="stop-info"><h2>' + esc(nm(s)) + '</h2><div class="t2">' + esc(vr(s)) + '</div>' +
        '<div class="stop-ids">' + (s.code && sh('sku') && sh('name') ? '<span class="sku-pill" data-copy-sku="' + esc(s.code) + '" title="Κλικ για αντιγραφή"><small>SKU</small><b class="mono">' + esc(s.code) + '</b></span>' : '') +
          (s.model && s.model !== s.code && sh('model') ? '<span class="sku-pill alt"><small>Μοντέλο</small><b class="mono">' + esc(s.model) + '</b></span>' : '') +
          (s.barcode && sh('barcode') ? '<span class="sku-pill alt"><small>Barcode</small><b class="mono">' + esc(s.barcode) + '</b></span>' : '') + '</div>' + stores(s) + '</div>' +
        '<div class="stop-qty"><b class="num">' + q(need) + '</b><small>τεμ. ακόμη</small>' + (s.picked > 0 ? '<em>' + q(s.picked) + ' μαζεύτηκαν</em>' : '') + '</div></div>' +
        '<div class="pk-put"><small>' + (one() ? 'ΟΛΑ ΣΤΟ ΙΔΙΟ ΤΕΛΑΡΟ · ΓΙΑ ΤΙΣ ΠΑΡΑΓΓΕΛΙΕΣ' : 'ΒΑΛΤΕ ΣΤΟ ΤΕΛΑΡΟ') + '</small><div class="totes">' + s.targets.map(function (t, k) {
          var full = t.picked + t.short >= t.qty, first = !full && s.targets.slice(0, k).every(function (x) { return x.picked + x.short >= x.qty; });
          return '<div class="tote-chip' + (full ? ' full' : '') + (first ? ' next' : '') + '">' + (one() ? '' : '<b>T' + t.tote + '</b>') + '<span class="num">' + q(t.picked) + '/' + q(t.qty) + '</span><small>' + esc(t.fincode) + '</small></div>';
        }).join('') + '</div></div>' +
        '<div class="exec-actions pk-actions">' +
          (P.manual ? '<button class="btn" data-manual title="+1 χωρίς scan">' + (TERM ? '+1' : '+1 χωρίς scan ' + kb('pick_manual')) + '</button>' + (need > 1 ? '<button class="btn" data-all title="Όλα τα τεμάχια στα τελάρα τους, χωρίς scan">Όλα (' + q(need) + ')</button>' : '') : '') +
          '<button class="btn danger" data-short title="Δεν υπάρχει (ή δεν φτάνει) στο ράφι">' + (s.picked > 0 ? 'Λείπουν ' + q(need) : 'Λείπει') + ' ' + kb('pick_short') + '</button><div class="grow"></div>' +
          '<button class="btn" data-skip>' + (TERM ? 'Παράλειψη' : 'Παράλειψη → ' + kb('pick_skip')) + '</button></div>';
      var up = upcoming(c, TERM ? 10 : 4);
      $('#upNext').innerHTML = up.length ? up.map(function (j, k) {
        var n = st.stops[j];
        return '<div class="un-row" data-i="' + j + '"><span class="un-n">' + (k + 1) + '</span>' + binS(n) + img(n, 'rthumb') +
          '<div class="rinfo"><b>' + esc(nm(n)) + '</b><small>' + sub(n) + '</small></div><span class="num">' + q(left(n)) + ' τεμ.</span></div>';
      }).join('') : '<div class="muted slog-empty">Αυτή είναι η τελευταία στάση.</div>';
    }
    $('#scanLog').innerHTML = hist.length ? hist.map(function (h) {
      return '<div class="slog ' + (h.ok ? 'ok' : 'err') + '"><span class="slog-ic">' + (h.ok ? '✓' : '✕') + '</span><div><b>' + esc(h.big) + '</b><small>' + esc(h.small || '') + '</small></div><span class="muted num">' + h.at + '</span></div>';
    }).join('') : '<div class="muted slog-empty">Οι σαρώσεις εμφανίζονται εδώ.</div>';
    $('#finishForm').hidden = !(st.total.qty > 0 && done >= st.total.qty);
    $('[data-short-note]').textContent = st.total.short > 0 ? '· ' + q(st.total.short) + ' τεμ. σε έλλειψη' : '';
    var on = $('#route .rstop.on'); if (on && tab === 'route') { on.scrollIntoView({ block: 'nearest' }); }
    fitNext();
  }
  function fitNext() {
    if (!TERM) { return; }
    var acts = document.querySelector('#currentStop .pk-actions'), rows = [].slice.call(document.querySelectorAll('#upNext .un-row'));
    rows.forEach(function (r) { r.hidden = false; });
    if (!acts || !rows.length) { return; }
    var limit = acts.getBoundingClientRect().top + window.scrollY - 8, shown = 0;
    rows.forEach(function (r) { var b = r.getBoundingClientRect().bottom + window.scrollY; if (shown >= 1 && b > limit) { r.hidden = true; } else { shown++; } });
  }
  window.addEventListener('resize', function () { fitNext(); });
  function log(ok, bigTxt, small) {
    var d = new Date(); hist.unshift({ ok: ok, big: bigTxt, small: small, at: ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2) + ':' + ('0' + d.getSeconds()).slice(-2) });
    hist = hist.slice(0, 30);
  }
  function flash(ok) { var el = $('#currentStop'); el.classList.remove('flash-ok', 'flash-err'); void el.offsetWidth; el.classList.add(ok ? 'flash-ok' : 'flash-err'); }
  setInterval(function () {
    var m = Math.floor((Date.now() - t0) / 60000), el = $('[data-elapsed]'); if (el) { el.textContent = m < 60 ? m + '′' : Math.floor(m / 60) + 'ω ' + (m % 60) + '′'; }
  }, 15000);
  function apply(r) { if (r && r.state && !queue.length) { keep(r.state); st = clone(base); } render(); }
  // Ζωντανή ενημέρωση: κινήσεις άλλων picker, κλείδωμα, παραγγελίες που έκλεισαν στο SoftOne (κάθε 8″ με πολλούς picker, αλλιώς 20″)
  var lastPoll = 0;
  // Ζωντανή ενημέρωση (live.js): αλλαγή σε αυτό το picking (π.χ. αποδέσμευση παραγγελίας) → νέα κατάσταση αμέσως, χωρίς ανανέωση σελίδας
  document.addEventListener('live:change', function (e) {
    e.preventDefault();
    var d = e.detail, mine = d.changes.filter(function (c) { return (c.topics || []).indexOf('batch:' + P.id) >= 0; });
    if (d.reset || mine.length) { lastPoll = 0; }
    var un = mine.filter(function (c) { return c.type === 'unbatch'; }).map(function (c) { return c.fincode || c.ref; });
    if (un.length) { toast(true, un.length === 1 ? 'Αποδεσμεύτηκε η ' + un[0] : 'Αποδεσμεύτηκαν ' + un.length + ' παραγγελίες', 'Βγήκαν από τη διαδρομή· όσα μαζέψατε γι\' αυτές επιστρέφουν στο ράφι'); }
  });
  setInterval(function () {
    // Χωρίς σύνδεση με τον server: έλεγχος κάθε 4″ ώστε η ένδειξη να γυρίσει σε Live μόλις επανέλθει
    if (busy || sheet || document.hidden || queue.length || navigator.onLine === false || Date.now() - lastPoll < (netDown ? 4000 : st.multi ? 8000 : 15000)) { return; }
    lastPoll = Date.now();
    var pc = window.AbortController ? new AbortController() : null, pt = pc ? setTimeout(function () { pc.abort(); }, 6000) : 0;
    fetch('/pick/' + P.id + '/state', { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: pc ? pc.signal : undefined }).then(function (r) {
      clearTimeout(pt); if (netDown) { netDown = false; renderNet(); }
      return r.ok ? r.json() : null;
    }, function (e) { clearTimeout(pt); if (!netDown) { netDown = true; renderNet(); } throw e; }).then(function (s) {
      if (!s || !s.stops || busy || sheet || queue.length) { return; }
      keep(s);
      var changed = s.sig !== st.sig || JSON.stringify(s.gone || []) !== JSON.stringify(st.gone || []) || JSON.stringify(s.lock) !== JSON.stringify(st.lock) || JSON.stringify(s.pickers) !== JSON.stringify(st.pickers);
      if (changed) { st = s; render(); }
    }).catch(function () {});
  }, 4000);
  function scan(code) {
    if (!code || busy || sheet) { return; }
    busy = true; scanState('έλεγχος…', 'busy');
    act('scan', { code: code }).then(function (r) {
      busy = false; beep(r.ok);
      var ofl = r.offline ? ' · εκτός σύνδεσης' : '';
      if (r.ok) { bigFlash(true, one() ? 'Στο τελάρο' : 'Βάλτε στο τελάρο', one() ? '✓' : 'T' + r.tote, r.item + ' · ' + r.fincode + ofl); }
      else { bigFlash(false, r.result === 'locked' ? 'Κλειδωμένο' : r.result === 'extra' ? 'Ήδη μαζεμένο' : 'Λάθος είδος', r.result === 'extra' ? 'Ήδη μαζεμένο' : r.result === 'locked' ? 'Κλειδωμένο' : 'Λάθος είδος', r.message || code); }
      if (r.ok && one()) { picks.push(Date.now()); toast(true, '✓ Στο τελάρο', r.item + ' · ' + r.fincode + ofl); log(true, r.item, r.fincode + ofl); sel = null; scanState('✓' + (r.offline ? ' 📴' : ''), 'ok'); }
      else if (r.ok) { picks.push(Date.now()); toast(true, 'Τελάρο ' + r.tote, r.item + ' · ' + r.fincode + ofl, r.tote); log(true, 'T' + r.tote + ' · ' + r.item, r.fincode + ofl); sel = null; scanState('✓ T' + r.tote + (r.offline ? ' 📴' : ''), 'ok'); }
      else if (r.result === 'locked') { toast(false, 'Κλειδωμένο', r.message); scanState('κλειδωμένο', 'err'); }
      else { toast(false, r.result === 'extra' ? 'Ήδη μαζεμένο' : 'Λάθος είδος', r.message); log(false, (r.result === 'extra' ? 'Ήδη μαζεμένο: ' : 'Λάθος είδος: ') + code, r.message); scanState('✕ ' + code, 'err'); }
      flash(r.ok);
      apply(r);
    }).catch(function () { busy = false; beep(false); toast(false, 'Σφάλμα σύνδεσης', 'Δοκιμάστε ξανά'); scanState('χωρίς σύνδεση', 'err'); });
  }
  function bigFlash(ok, label, big, small) {
    if (!document.documentElement.classList.contains('term')) { return; }
    var el = $('#pkFlash'); if (!el) { return; }
    el.className = 'pk-flash ' + (ok ? 'ok' : 'err'); el.hidden = false;
    el.innerHTML = '<span class="pf-ic">' + (ok ? '✓' : '✕') + '</span><small>' + esc(label) + '</small><b>' + esc(big) + '</b><span class="pf-sub">' + esc(small || '') + '</span>';
    clearTimeout(bigFlash.t); bigFlash.t = setTimeout(function () { el.hidden = true; }, ok ? 900 : 1700);
  }
  function skip() { var c = current(); for (var i = 1; i <= st.stops.length; i++) { var j = (c + i) % st.stops.length; if (!st.stops[j].done) { sel = j; break; } } render(); }
  var sheet = null;
  var REASONS = [['missing', 'Δεν υπάρχει στη θέση'], ['damaged', 'Χαλασμένο'], ['wrong', 'Άλλο είδος στη θέση'], ['other', 'Άλλο']];
  // Ίδιος κανόνας με τον server: πρώτα όσες ολοκληρώνονται με αυτό το είδος (μικρότερη ανάγκη πρώτα), μετά κατά τελάρο
  function allocPreview(s, found) {
    var T = {}; totes().forEach(function (t) { T[t.tote] = t.qty - t.picked - t.short; });
    var rows = s.targets.map(function (t) { var miss = Math.max(0, t.qty - t.picked - t.short); return { tote: t.tote, fincode: t.fincode, miss: miss, rest: (T[t.tote] || 0) - miss }; })
      .filter(function (r) { return r.miss > 0; }).sort(function (a, b) { var da = a.rest <= 0 ? 0 : 1, db = b.rest <= 0 ? 0 : 1; return da - db || (da === 0 ? a.miss - b.miss : 0) || a.tote - b.tote; });
    var av = found;
    rows.forEach(function (r) { r.take = Math.min(r.miss, av); av -= r.take; });
    return rows;
  }
  function short() {
    var s2 = st.stops[current()]; if (!s2 || sheet) { return; }
    var need = left(s2), found = 0, reason = 'missing';
    sheet = document.createElement('div'); sheet.className = 'pk-sheet-bg';
    sheet.innerHTML = '<div class="pk-sheet" role="dialog" aria-modal="true" aria-labelledby="shT"><h3 id="shT">Λείπει: ' + esc(nm(s2)) + '</h3>' +
      '<div class="sh-sub">' + esc([vr(s2), s2.code ? 'SKU ' + s2.code : '', s2.bin ? 'θέση ' + s2.bin : ''].filter(Boolean).join(' · ')) + ' · χρειάζονται <b>' + q(need) + '</b> τεμ.</div>' + stores(s2, 'sh-stores') +
      '<span class="sh-lbl">Πόσα βρήκατε στο ράφι;</span>' +
      '<div class="sh-found"><button type="button" data-sh="-" aria-label="Λιγότερα">−</button><output data-sh-n></output><button type="button" data-sh="+" aria-label="Περισσότερα">+</button></div>' +
      '<div class="sh-quick">' + [0, 1, 2, 3].filter(function (n) { return n < need; }).map(function (n) { return '<button type="button" class="chip" data-sh-set="' + n + '">' + (n === 0 ? 'Κανένα' : n) + '</button>'; }).join('') + '</div>' +
      '<span class="sh-lbl">Γιατί;</span><div class="sh-reasons">' + REASONS.map(function (r) { return '<button type="button" data-sh-r="' + r[0] + '">' + r[1] + '</button>'; }).join('') + '</div>' +
      '<input class="input" data-sh-note maxlength="200" placeholder="Σημείωση (προαιρετικά)" style="margin-top:10px;width:100%">' +
      '<div class="sh-alloc" data-sh-alloc></div>' +
      '<div class="sh-acts"><button type="button" class="btn" data-sh-x>Άκυρο</button><button type="button" class="btn danger" data-sh-ok>Καταχώριση</button></div></div>';
    document.body.appendChild(sheet);
    function upd() {
      sheet.querySelector('[data-sh-n]').innerHTML = q(found) + ' <small>/ ' + q(need) + '</small>';
      sheet.querySelectorAll('[data-sh-r]').forEach(function (b) { b.classList.toggle('on', b.dataset.shR === reason); });
      sheet.querySelectorAll('[data-sh-set]').forEach(function (b) { b.classList.toggle('on', +b.dataset.shSet === found); });
      var rows = allocPreview(s2, found);
      sheet.querySelector('[data-sh-alloc]').innerHTML = rows.map(function (r) {
        return '<div><span><b>T' + r.tote + '</b> ' + esc(r.fincode) + '</span>' + (r.take >= r.miss ? '<span class="ok">' + q(r.take) + ' ✓' + (r.rest <= 0 ? ' ολοκληρώνεται' : '') + '</span>' : '<span class="bad">' + (r.take > 0 ? q(r.take) + ' · ' : '') + 'λείπ' + (r.miss - r.take === 1 ? 'ει' : 'ουν') + ' ' + q(r.miss - r.take) + '</span>') + '</div>';
      }).join('');
      sheet.querySelector('[data-sh-ok]').textContent = found > 0 ? 'Βάζω ' + q(found) + ' · λείπουν ' + q(need - found) : 'Λείπουν όλα (' + q(need) + ')';
    }
    sheet.addEventListener('click', function (e) {
      var t;
      if (e.target === sheet || e.target.closest('[data-sh-x]')) { closeSheet(); return; }
      if ((t = e.target.closest('[data-sh]'))) { found = Math.max(0, Math.min(need - 1, found + (t.dataset.sh === '+' ? 1 : -1))); upd(); }
      if ((t = e.target.closest('[data-sh-set]'))) { found = +t.dataset.shSet; upd(); }
      if ((t = e.target.closest('[data-sh-r]'))) { reason = t.dataset.shR; upd(); if (reason === 'other') { sheet.querySelector('[data-sh-note]').focus(); } }
      if (e.target.closest('[data-sh-ok]')) {
        var note = sheet.querySelector('[data-sh-note]').value; closeSheet(); busy = true;
        act('shortage', { mtrl: s2.mtrl, found: found, reason: reason, note: note }).then(function (r) {
          busy = false; sel = null; beep(false);
          if (r.result === 'locked') { toast(false, 'Κλειδωμένο', r.message); apply(r); return; }
          var put = (r.put || []).map(function (p) { return 'T' + p.tote + (p.qty > 1 ? '×' + q(p.qty) : ''); }).join(', ');
          toast(false, 'Λείπ' + (r.short === 1 ? 'ει ' : 'ουν ') + q(r.short) + ' · ' + nm(s2), put ? 'Βάλτε: ' + put + ' · ο υπεύθυνος ειδοποιήθηκε' : 'Ο υπεύθυνος ειδοποιήθηκε');
          log(false, 'Λείπ' + (r.short === 1 ? 'ει ' : 'ουν ') + q(r.short) + ': ' + nm(s2), (put ? 'Μπήκαν ' + put + ' · ' : '') + (s2.code || ''));
          apply(r);
        }).catch(function () { busy = false; toast(false, 'Σφάλμα σύνδεσης', 'Δοκιμάστε ξανά'); });
      }
    });
    upd();
    setTimeout(function () { var b = sheet && sheet.querySelector('[data-sh-ok]'); if (b) { b.focus(); } }, 30);
  }
  function closeSheet() { if (sheet) { sheet.remove(); sheet = null; input.focus(); } }
  function takeAll() {
    var s2 = st.stops[current()]; if (!s2 || busy) { return; }
    busy = true;
    act('all', { mtrl: s2.mtrl }).then(function (r) {
      busy = false; beep(r.ok);
      if (r.result === 'locked') { toast(false, 'Κλειδωμένο', r.message); apply(r); return; }
      var put = (r.put || []).map(function (p) { return 'T' + p.tote + (p.qty > 1 ? '×' + q(p.qty) : ''); }).join(', ');
      if (r.ok) { (r.put || []).forEach(function (p) { for (var k = 0; k < p.qty; k++) { picks.push(Date.now()); } }); sel = null; toast(true, put, nm(s2)); log(true, 'Όλα · ' + nm(s2), put); }
      flash(r.ok); apply(r);
    }).catch(function () { busy = false; toast(false, 'Σφάλμα σύνδεσης', 'Δοκιμάστε ξανά'); });
  }
  function manual() { var s = st.stops[current()]; if (s) { scan(s.barcode || s.code); } }
  function undo() {
    // Κίνηση που δεν έχει σταλεί ακόμη: αναιρείται μόνο στη συσκευή
    if (queue.length && !flushing) { var it = queue.pop(); saveQ(); rebuild(); picks.pop(); toast(true, 'Αναίρεση', 'Η κίνηση δεν είχε σταλεί· αφαιρέθηκε από τη συσκευή'); log(true, '↶ Αναίρεση (εκτός σύνδεσης)', it.kind === 'scan' ? it.data.code : ''); render(); return; }
    if (queue.length || navigator.onLine === false) { toast(false, 'Χωρίς σύνδεση', 'Η αναίρεση θα είναι διαθέσιμη μόλις σταλούν οι κινήσεις'); return; }
    post('/pick/' + P.id + '/undo').then(function (r) { toast(r.ok, r.ok ? 'Αναίρεση' : 'Τίποτα για αναίρεση', r.message); if (r.ok) { picks.pop(); log(true, '↶ Αναίρεση', r.message); } else if (r.result === 'locked') { toast(false, 'Κλειδωμένο', r.message); } apply(r); }); }
  function setTab(t) {
    tab = t; LSset('tab', t);
    $$('[data-ptab]').forEach(function (b) { b.classList.toggle('on', b.dataset.ptab === t); });
    $$('[data-ppane]').forEach(function (p) { p.hidden = p.dataset.ppane !== t; });
  }
  function applyPrefs() {
    var sb = $('[data-sound]'); if (sb) { sb.textContent = sound ? '🔊' : '🔇'; sb.classList.toggle('on', sound); }
    document.body.classList.toggle('pick-big', big); var bb = $('[data-big]'); if (bb) { bb.classList.toggle('on', big); }
  }
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); var v = input.value.trim(); input.value = ''; scan(v); } });
  // Συντομεύσεις (Ρυθμίσεις → Συντομεύσεις): λειτουργούν και με το focus στο πεδίο scan όταν είναι F-πλήκτρα
  document.addEventListener('keydown', function (e) {
    if (!window.KB) { return; }
    if (sheet) { if (e.key === 'Escape') { closeSheet(); } return; }
    var a = KB.action(e, ['pick_skip', 'pick_short', 'pick_manual', 'pick_undo']);
    if (!a) { return; }
    e.preventDefault();
    ({ pick_skip: skip, pick_short: short, pick_manual: function () { if (P.manual) { manual(); } }, pick_undo: undo })[a]();
  });
  var rs = $('[data-rsearch]');
  rs.addEventListener('input', function () { rtext = norm(rs.value.trim()); render(); });
  rs.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { rs.value = ''; rtext = ''; render(); input.focus(); }
    if (e.key === 'Enter') { e.preventDefault(); var f = $('#route .rstop'); if (f) { sel = +f.dataset.i; render(); input.focus(); } }
  });
  document.addEventListener('click', function (e) {
    var t;
    if ((t = e.target.closest('.rstop, .un-row'))) { sel = +t.dataset.i; render(); }
    if ((t = e.target.closest('[data-copy-sku]')) && navigator.clipboard) { navigator.clipboard.writeText(t.dataset.copySku); t.classList.add('copied'); setTimeout(function () { t.classList.remove('copied'); }, 900); }
    if ((t = e.target.closest('[data-rf]'))) { rfilter = t.dataset.rf; LSset('rf', rfilter); render(); }
    if ((t = e.target.closest('[data-ptab]'))) { setTab(t.dataset.ptab); render(); }
    if (e.target.closest('[data-skip]')) { skip(); }
    if (e.target.closest('[data-manual]')) { manual(); }
    if (e.target.closest('[data-short]')) { short(); }
    if (e.target.closest('[data-all]')) { takeAll(); }
    if (sheet) { return; }
    if (e.target.closest('[data-undo]')) { undo(); }
    if (e.target.closest('[data-sound]')) { sound = !sound; LSset('sound', sound ? '1' : '0'); applyPrefs(); }
    if (e.target.closest('[data-big]')) { big = !big; LSset('big', big ? '1' : '0'); applyPrefs(); }
    if (e.target.closest('[data-fullscreen]')) { if (document.fullscreenElement) { document.exitFullscreen(); } else if (document.documentElement.requestFullscreen) { document.documentElement.requestFullscreen(); } }
    // Το πεδίο scan κρατά πάντα το focus (scanner σαν πληκτρολόγιο)
    if (!e.target.closest('input,select,textarea,a,form,[data-rsearch]')) { setTimeout(function () { input.focus(); }, 0); }
  });
  document.addEventListener('submit', function (e) {
    if (e.target.id === 'finishForm' && (queue.length || navigator.onLine === false)) { e.preventDefault(); toast(false, 'Περιμένετε', queue.length ? 'Στέλνονται ακόμη ' + queue.length + ' κινήσεις' : 'Χωρίς σύνδεση· η ολοκλήρωση θέλει δίκτυο'); return; }
    var f = e.target.closest('[data-take]');
    if (f && !confirm('Ανάληψη του picking από ' + f.dataset.take + '; Οι σαρώσεις του/της μέχρι τώρα μένουν.')) { e.preventDefault(); }
  });
  $$('[data-kbd]').forEach(function (el) { el.innerHTML = kb(el.dataset.kbd); });
  applyPrefs(); setTab(tab);
  // Κινήσεις που έμειναν στη συσκευή από προηγούμενο άνοιγμα (π.χ. έκλεισε η σελίδα χωρίς σύνδεση): εμφανίζονται και στέλνονται
  if (queue.length) { rebuild(); flush(); }
  render(); renderNet();
})();

/* Ρυθμίσεις → Μεταφορείς: έλεγχος σύνδεσης με τα αποθηκευμένα στοιχεία */
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-carrier-test]'); if (!b) { return; }
  var msg = b.parentNode.querySelector('[data-carrier-msg]'), csrf = document.querySelector('meta[name=csrf]').content;
  b.disabled = true; msg.className = 'muted'; msg.textContent = 'Σύνδεση…';
  fetch('/settings/carriers/' + b.getAttribute('data-carrier-test') + '/test', { method: 'POST', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json' } })
    .then(function (r) { return r.json(); })
    .then(function (j) { msg.className = j.ok ? 'ok' : 'err'; msg.textContent = j.message; })
    .catch(function () { msg.className = 'err'; msg.textContent = 'Αποτυχία αιτήματος.'; })
    .then(function () { b.disabled = false; });
});
// Φίλτρα που εφαρμόζονται αμέσως όταν αλλάξουν
document.addEventListener('change', function (e) {
  if (e.target.matches && e.target.matches('[data-autosubmit]') && e.target.form) { e.target.form.submit(); }
  // Ταξινόμηση από τη λίστα: κάθε επιλογή είναι έτοιμο URL (κενή = προεπιλογή)
  if (e.target.matches && e.target.matches('[data-sort-select]')) {
    var u = e.target.value;
    if (!u) { var x = new URL(location.href); x.searchParams.delete('sort'); x.searchParams.delete('dir'); u = x.pathname + x.search; }
    location.href = u;
  }
});

/* ---------- Εκτύπωση ανά σταθμό εργασίας (παράθυρο / kiosk / QZ Tray) ---------- */
(function () {
  'use strict';
  var P = window.PRINT || { method: 'dialog', printers: {} };
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  var queue = [], busy = false, qzReady = null;

  var kindOf = function (url) { var m = /\/print\/(label|slip|doc)\//.exec(url); return m ? m[1] : (/\/pick\/\d+\/print/.test(url) ? 'list' : 'doc'); };
  var note = function (msg, err) {
    var f = document.createElement('div'); f.className = 'xtoast ' + (err ? 'err' : 'info'); f.textContent = msg;
    document.body.appendChild(f); setTimeout(function () { f.classList.add('out'); }, 3200); setTimeout(function () { f.remove(); }, 3600);
  };

  // Παράθυρο browser ή kiosk printing: iframe· με --kiosk-printing το print() τυπώνει χωρίς παράθυρο
  var viaFrame = function (url) {
    return new Promise(function (done) {
      var f = document.getElementById('printFrame'); if (f) { f.remove(); }
      f = document.createElement('iframe'); f.id = 'printFrame'; f.style.cssText = 'position:fixed;width:0;height:0;border:0;right:0;bottom:0';
      document.body.appendChild(f);
      f.onload = function () {
        try { var d = f.contentDocument; if (d && d.contentType === 'application/pdf') { setTimeout(function () { f.contentWindow.focus(); f.contentWindow.print(); }, 300); } } catch (e) { window.open(url, '_blank'); }
        setTimeout(done, 2500);
      };
      f.src = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'auto=1';
    });
  };

  // QZ Tray: φόρτωση βιβλιοθήκης, υπογραφή αιτημάτων από τον server, σύνδεση
  var loadQz = function () {
    if (qzReady) { return qzReady; }
    qzReady = new Promise(function (ok, fail) {
      var go = function () {
        var qz = window.qz;
        qz.security.setCertificatePromise(function (res, rej) { fetch('/print/qz/cert', { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(res, rej); });
        qz.security.setSignatureAlgorithm('SHA512');
        qz.security.setSignaturePromise(function (toSign) {
          return function (res, rej) {
            fetch('/print/qz/sign', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch' }, body: 'request=' + encodeURIComponent(toSign) })
              .then(function (r) { return r.text(); }).then(res, rej);
          };
        });
        (qz.websocket.isActive() ? Promise.resolve() : qz.websocket.connect({ retries: 1, delay: 1 })).then(function () { ok(qz); }, fail);
      };
      if (window.qz) { return go(); }
      var s = document.createElement('script'); s.src = P.qzLib; s.onload = go; s.onerror = function () { fail(new Error('Δεν φορτώθηκε η βιβλιοθήκη QZ Tray')); };
      document.head.appendChild(s);
    });
    qzReady.catch(function () { qzReady = null; });
    return qzReady;
  };
  var viaQz = function (url, kind) {
    return loadQz().then(function (qz) {
      return fetch(url, { credentials: 'same-origin' }).then(function (r) {
        var type = r.headers.get('content-type') || '';
        var printer = (P.printers || {})[kind] || null;
        var opts = { units: 'mm', scaleContent: true };
        if (kind === 'label') { var sz = (P.labelPaper || '100x150').split('x'); opts.size = { width: +sz[0], height: +sz[1] }; }
        var conf = function () { return printer ? Promise.resolve(qz.configs.create(printer, opts)) : qz.printers.getDefault().then(function (d) { return qz.configs.create(d, opts); }); };
        if (type.indexOf('application/pdf') >= 0) {
          return r.arrayBuffer().then(function (buf) {
            var bin = '', b = new Uint8Array(buf); for (var i = 0; i < b.length; i++) { bin += String.fromCharCode(b[i]); }
            return conf().then(function (c) { return qz.print(c, [{ type: 'pixel', format: 'pdf', flavor: 'base64', data: btoa(bin) }]); });
          });
        }
        return r.text().then(function (html) {
          html = html.replace('<head>', '<head><base href="' + location.origin + '/">');
          return conf().then(function (c) { return qz.print(c, [{ type: 'pixel', format: 'html', flavor: 'plain', data: html }]); });
        });
      });
    });
  };

  var next = function () {
    var job = queue.shift(); if (!job) { busy = false; return; }
    busy = true;
    var p = P.method === 'qz' ? viaQz(job.url, job.kind).catch(function (e) {
      note('QZ Tray: ' + (e && e.message ? e.message : e) + ' — εκτύπωση με παράθυρο', true);
      return viaFrame(job.url);
    }) : viaFrame(job.url);
    p.then(next, next);
  };

  /** Εκτύπωση εγγράφου της εφαρμογής με τον τρόπο του σταθμού εργασίας. */
  window.mysPrint = function (url, kind) { queue.push({ url: url, kind: kind || kindOf(url) }); if (!busy) { next(); } };
  // Αυτόματη εκτύπωση picking list μετά τη δημιουργία batch (Ρυθμίσεις → Picking list)
  var ap = document.querySelector('meta[name="autoprint"]');
  if (ap && /^\/pick\/\d+\/print$/.test(ap.content)) { setTimeout(function () { window.mysPrint(ap.content, 'list'); }, 400); }
  window.mysQzPrinters = function () { return loadQz().then(function (qz) { return qz.printers.find(); }); };

  var post = function (url, data) {
    var body = Object.keys(data).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(data[k] == null ? '' : data[k]); }).join('&');
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, body: body })
      .then(function (r) { return r.json(); });
  };
  var applyPrint = function (np) {
    if (!np) { return; }
    var changed = JSON.stringify(np.ws) !== JSON.stringify(P.ws);
    Object.keys(np).forEach(function (k) { P[k] = np[k]; });
    var pill = document.querySelector('.ws-pill span');
    if (pill) { pill.textContent = np.ws ? np.ws.name : 'Χωρίς σταθμό'; }
    return changed;
  };

  // Όνομα υπολογιστή από το QZ Tray (μόνο τοπική κίνηση: ελέγχει τη σύνδεση προς αυτόν τον server)
  var qzHost = function () {
    return loadQz().then(function (qz) {
      var port = +(location.port || (location.protocol === 'https:' ? 443 : 80));
      // Το QZ βρίσκει την κάρτα δικτύου συνδεόμενο σε έναν server: πρώτα σε αυτόν τον server, μετά IPv4 localhost, τέλος η προεπιλογή του
      var tries = [[location.hostname, port]];
      if (location.hostname === 'localhost') { tries.push(['127.0.0.1', port]); }
      tries.push([undefined, undefined]);
      var attempt = function (i) {
        return qz.networking.device(tries[i][0], tries[i][1]).then(function (d) {
          return qz.networking.hostname(tries[i][0], tries[i][1]).then(function (h) { return { hostname: h, ip: d && d.ip }; }, function () { return { hostname: d && d.hostname, ip: d && d.ip }; });
        }, function (err) { if (i + 1 < tries.length) { return attempt(i + 1); } throw err; });
      };
      return attempt(0);
    });
  };
  window.mysQzHost = qzHost;
  var hostEl = document.querySelector('[data-ws-host]');
  if (hostEl && localStorage.getItem('mys.host')) { hostEl.textContent = localStorage.getItem('mys.host'); }

  // Αυτόματη αναγνώριση σταθμού: μία φορά ανά συνεδρία browser, αν το QZ Tray τρέχει σε αυτόν τον υπολογιστή
  if (P.detect && !sessionStorage.getItem('mys.wsdet')) {
    sessionStorage.setItem('mys.wsdet', '1');
    setTimeout(function () {
      qzHost().then(function (h) {
        if (!h || !h.hostname) { return; }
        localStorage.setItem('mys.host', h.hostname);
        return post('/ws/detect', { hostname: h.hostname, ip: h.ip || '' }).then(function (r) {
          if (r && applyPrint(r.print)) { note((r.created ? 'Νέος σταθμός εργασίας: ' : 'Σταθμός εργασίας: ') + (r.print.ws ? r.print.ws.name : '—') + ' (' + h.hostname + ')'); }
        });
      }).catch(function () { /* χωρίς QZ Tray: ισχύει η IP ή ο σταθμός του χρήστη */ });
    }, 400);
  }

  // Χειροκίνητη επιλογή σταθμού για αυτόν τον υπολογιστή (δένει και το όνομα υπολογιστή, αν είναι γνωστό)
  document.addEventListener('change', function (e) {
    if (!e.target.matches || !e.target.matches('[data-ws-pick]')) { return; }
    post('/ws/pick', { id: e.target.value || 0, hostname: localStorage.getItem('mys.host') || '' }).then(function () { location.reload(); });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-ws-detect]'); if (!b) { return; }
    var out = document.querySelector('[data-ws-detect-out]'); if (out) { out.textContent = 'Σύνδεση με QZ Tray…'; }
    qzHost().then(function (h) {
      localStorage.setItem('mys.host', h.hostname || '');
      return post('/ws/detect', { hostname: h.hostname || '', ip: h.ip || '' }).then(function (r) {
        if (out) { out.textContent = 'Υπολογιστής: ' + h.hostname + ' · IP ' + (h.ip || r.ip) + ' → σταθμός ' + (r.print.ws ? r.print.ws.name : '—'); }
        setTimeout(function () { location.reload(); }, 900);
      });
    }).catch(function (err) { if (out) { out.textContent = 'QZ Tray: ' + (err && err.message ? err.message : err) + ' — είναι εγκατεστημένο και ανοιχτό σε αυτόν τον υπολογιστή;'; } });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-qz-find]'); if (!b) { return; }
    var out = document.querySelector('[data-qz-out]'); out.textContent = 'Σύνδεση με QZ Tray…';
    window.mysQzPrinters().then(function (list) { out.textContent = 'Εκτυπωτές: ' + (list || []).join(' · '); }, function (err) { out.textContent = 'QZ Tray: ' + (err && err.message ? err.message : err); });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-test-print]'); if (!b) { return; }
    window.mysPrint(b.dataset.testPrint, b.dataset.kind);
  });
})();

/* ---------- Ένδειξη συγχρονισμού: τελευταίος, επόμενος (αντίστροφη μέτρηση), αποτέλεσμα ---------- */
(function () {
  'use strict';
  var bar = document.querySelector('[data-syncbar]');
  if (!bar) { return; }
  var st = {};
  try { st = JSON.parse(bar.getAttribute('data-status') || '{}'); } catch (e) {}
  var skew = 0;   // διαφορά ρολογιού server - browser
  function T(ts) { return ts ? new Date(String(ts).replace(' ', 'T')).getTime() : null; }
  function hms(ms) { var d = new Date(ms); return [d.getHours(), d.getMinutes(), d.getSeconds()].map(function (n) { return (n < 10 ? '0' : '') + n; }).join(':'); }
  function dur(sec) {
    sec = Math.max(0, Math.round(sec));
    if (sec < 60) { return sec + '″'; }
    var m = Math.floor(sec / 60), r = sec % 60;
    return m < 60 ? m + '′ ' + (r < 10 ? '0' : '') + r + '″' : Math.floor(m / 60) + ' ώρ. ' + (m % 60) + '′';
  }
  var BY = { auto: 'αυτόματος', manual: 'χειροκίνητος', cron: 'cron' };
  var $ = function (sel) { return bar.querySelector(sel); };
  function paint() {
    var now = Date.now() + skew;
    var running = st.state === 'running' || st.state === 'queued';
    var err = st.state === 'error';
    bar.className = 'syncbar ' + (running ? 'is-run' : err ? 'is-err' : 'is-ok');
    var last = T(st.last_sync);
    var lab = $('[data-sync-label]'), ago = $('[data-sb-ago]'), next = $('[data-sb-next]'), inn = $('[data-sb-in]'), res = $('[data-sb-res]'), ring = $('[data-sb-ring]');
    lab.textContent = last ? hms(last) : '—';
    ago.textContent = last ? 'πριν ' + dur((now - last) / 1000) : 'ποτέ';
    var iv = (st.interval || 60) * 1000, frac = 0;
    if (running) {
      next.innerHTML = '<span class="spin"></span>τώρα';
      inn.textContent = st.state === 'queued' ? 'ξεκινά…' : 'σε εξέλιξη ' + dur(st.since || 0);
      frac = 1;
    } else if (last) {
      var nx = last + iv, left = nx - now;
      next.textContent = hms(nx);
      inn.textContent = left > 0 ? 'σε ' + dur(left / 1000) : 'ξεκινά…';
      frac = Math.min(1, Math.max(0, 1 - left / iv));
    } else {
      next.textContent = '—'; inn.textContent = '';
    }
    if (ring) { ring.style.strokeDashoffset = String(94.25 * (1 - frac)); }
    var r = st.result || {}, parts = [];
    if (err) {
      parts.push('<span class="sb-bad">Αποτυχία</span>');
    } else if (st.result) {
      parts.push('<b>' + (r.orders || 0) + '</b> εκκρεμείς');
      if (r.new) { parts.push('<span class="sb-good">+' + r.new + ' νέες</span>'); }
      if (r.closed) { parts.push(r.closed + ' έκλεισαν'); }
    }
    var d = T(st.finished) && T(st.started) ? (T(st.finished) - T(st.started)) / 1000 : null;
    if (d !== null && !running) { parts.push('διάρκεια ' + dur(d)); }
    if (st.by && BY[st.by]) { parts.push(BY[st.by]); }
    res.innerHTML = parts.join('<i>·</i>');
    bar.title = 'Αυτόματος συγχρονισμός με το SoftOne κάθε ' + dur(iv / 1000) + (last ? '. Τελευταίος: ' + new Date(last).toLocaleString('el-GR') : '');
  }
  window.syncBar = function (s) {
    for (var k in s) { if (Object.prototype.hasOwnProperty.call(s, k)) { st[k] = s[k]; } }
    if (s.now) { skew = T(s.now) - Date.now(); }
    paint();
  };
  if (st.now) { skew = T(st.now) - Date.now(); }
  paint();
  setInterval(paint, 1000);
})();

/* ---------- Συγχρονισμός παραγγελιών στο background ---------- */
(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  if (!csrf || !document.body.hasAttribute('data-sync-auto')) { return; }   // μόνο για χρήστες με πρόσβαση στις παραγγελίες
  var label = document.querySelector('[data-sync-label]');
  var btn = document.querySelector('[data-sync-btn]');
  var pageLast = label ? label.dataset.last : null;
  var timer = null, stopped = false;

  function post(url, body) {
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: body || '' })
      .then(function (r) { if (r.status === 401 || r.status === 403) { stopped = true; throw new Error('forbidden'); } return r.json(); });
  }
  function ago(ts) {
    if (!ts) { return 'ποτέ'; }
    var s = Math.max(0, Math.round((Date.now() - new Date(ts.replace(' ', 'T')).getTime()) / 1000));
    return s < 60 ? 'μόλις τώρα' : s < 3600 ? 'πριν ' + Math.round(s / 60) + ' λεπτά' : 'πριν ' + Math.round(s / 3600) + ' ώρες';
  }
  function busyUi() {
    var table = document.getElementById('ordersTable');
    var checked = table && table.querySelector('input[type=checkbox]:checked');
    var a = document.activeElement;
    var typing = a && /INPUT|TEXTAREA|SELECT/.test(a.tagName);
    var panel = document.querySelector('.panel.open, dialog[open], details[open].filters, details[open].colpick');
    return !!(checked || typing || panel);
  }
  function show(s) {
    var running = s.state === 'running' || s.state === 'queued';
    if (window.syncBar) { window.syncBar(s); }
    else if (label) {
      label.innerHTML = running ? '<span class="spin"></span> συγχρονισμός' + (s.since > 5 ? ' (' + s.since + '″)' : '') + '…' : 'ενημέρωση ' + ago(s.last_sync);
    }
    if (btn) { btn.disabled = running; }
    var err = document.querySelector('[data-sync-error]');
    if (err) { err.hidden = !s.error; var m = err.querySelector('[data-sync-msg]'); if (m) { m.textContent = s.error || ''; } }
    if (!running && s.state === 'done' && label && s.last_sync && s.last_sync !== pageLast) {
      var r = s.result || {};
      if (!busyUi()) { location.reload(); return; }
      var f = document.querySelector('[data-sync-fresh]');
      if (f) {
        f.hidden = false;
        f.querySelector('[data-sync-fresh-msg]').textContent = 'Νέα δεδομένα από το SoftOne: ' + (r.orders || 0) + ' εκκρεμείς' + (r.new ? ', ' + r.new + ' νέες' : '') + (r.closed ? ', ' + r.closed + ' έκλεισαν' : '') + '.';
      }
      pageLast = s.last_sync;
    }
    return running;
  }
  function tick(kick) {
    if (stopped) { return; }
    clearTimeout(timer);
    if (document.hidden && !kick) { timer = setTimeout(function () { tick(true); }, 30000); return; }
    post('/orders/sync/status', kick ? 'kick=1' : '').then(function (s) {
      var running = show(s);
      // Επόμενος έλεγχος: στη λήξη του διαστήματος (για να ξεκινά ο συγχρονισμός στην ώρα του), το πολύ σε 30″
      var wait = 30000;
      if (!running && s.next_sync && s.now) {
        var left = (new Date(s.next_sync.replace(' ', 'T')) - new Date(s.now.replace(' ', 'T'))) + 1000;
        wait = Math.max(1500, Math.min(30000, left));
      }
      timer = setTimeout(function () { tick(!running); }, running ? 2000 : wait);
    }).catch(function () { if (!stopped) { timer = setTimeout(function () { tick(true); }, 60000); } });
  }
  var form = document.querySelector('[data-sync-form]');
  if (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (btn) { btn.disabled = true; }
      if (window.syncBar) { window.syncBar({ state: 'queued', since: 0 }); } else if (label) { label.innerHTML = '<span class="spin"></span> συγχρονισμός…'; }
      post('/orders/sync').then(function (s) { show(s); clearTimeout(timer); timer = setTimeout(function () { tick(false); }, 1500); })
        .catch(function () { form.submit(); });
    });
  }
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { tick(true); } });
  tick(true);
})();

/* Έκδοση αδειών: αντιγραφή κλειδιού, γρήγορη λήξη, Install ID αυτής της εγκατάστασης */
(function () {
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-copy],[data-exp],[data-install]');
    if (!b) return;
    if (b.hasAttribute('data-copy')) {
      var t = document.querySelector(b.getAttribute('data-copy'));
      if (!t) return;
      var txt = t.value || t.textContent, done = function () { var o = b.innerHTML; b.classList.add('copied'); b.textContent = '✓ Αντιγράφηκε'; setTimeout(function () { b.innerHTML = o; b.classList.remove('copied'); }, 1500); };
      if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(txt).then(done);
      else { t.select(); document.execCommand('copy'); done(); }
    } else if (b.hasAttribute('data-exp')) {
      var inp = document.getElementById('licExp'), k = b.getAttribute('data-exp'), d = new Date();
      if (!inp) return;
      if (!k) { inp.value = ''; return; }
      if (k === '1m') d.setMonth(d.getMonth() + 1); else d.setFullYear(d.getFullYear() + parseInt(k, 10));
      inp.value = d.toISOString().slice(0, 10);
    } else {
      var f = b.closest('form'); if (f && f.install) f.install.value = b.getAttribute('data-install');
    }
  });
})();

/* Επιλογή στηλών: αλλάζει αμέσως και αποθηκεύεται στον λογαριασμό του χρήστη */
(function () {
  var csrf = function () { var i = document.querySelector('input[name="_csrf"]'); return i ? i.value : ''; };
  var apply = function (pick) {
    var which = pick.getAttribute('data-colpick');
    var target = document.querySelector('[data-cols-table="' + which + '"]');
    pick.querySelectorAll('input[type=checkbox]').forEach(function (c) { if (target) { target.classList.toggle('hcol-' + c.value, !c.checked); } });
  };
  var save = function (pick, reset) {
    var body = new URLSearchParams(); body.append('_csrf', csrf()); body.append('which', pick.getAttribute('data-colpick'));
    if (reset) { body.append('reset', '1'); }
    pick.querySelectorAll('input[type=checkbox]:checked').forEach(function (c) { body.append('cols[]', c.value); });
    pick.classList.add('saving');
    return fetch('/orders/columns', { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body: body })
      .then(function (r) { return r.json(); })
      .then(function (j) { pick.classList.remove('saving'); return j; });
  };
  var count = function (pick) {
    var all = pick.querySelectorAll('input[type=checkbox]'), on = pick.querySelectorAll('input[type=checkbox]:checked');
    var n = pick.querySelector('[data-colpick-count]'); if (n) { n.textContent = on.length + '/' + all.length; }
  };
  var status = function (pick, text, cls) {
    var s = pick.querySelector('[data-colpick-status]'); if (!s) { return; }
    s.textContent = text; s.className = 'colpick-status ' + (cls || '');
    clearTimeout(s._t); if (cls === 'ok') { s._t = setTimeout(function () { s.textContent = 'Αποθηκεύεται στον λογαριασμό σας'; s.className = 'colpick-status'; }, 1800); }
  };
  var timer = null;
  var commit = function (pick, reset) {
    apply(pick); count(pick); status(pick, 'Αποθήκευση…');
    clearTimeout(timer);
    timer = setTimeout(function () {
      save(pick, reset).then(function (j) {
        if (reset) { pick.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = (j.columns || []).indexOf(c.value) >= 0; }); apply(pick); count(pick); }
        status(pick, j && j.ok ? '✓ Αποθηκεύτηκε' : 'Δεν αποθηκεύτηκε', j && j.ok ? 'ok' : 'bad');
      }).catch(function () { pick.classList.remove('saving'); status(pick, 'Δεν αποθηκεύτηκε', 'bad'); });
    }, reset ? 0 : 250);
  };
  document.addEventListener('change', function (e) {
    var pick = e.target.closest('[data-colpick]'); if (!pick || e.target.type !== 'checkbox') { return; }
    commit(pick, false);
  });
  document.addEventListener('input', function (e) {
    if (!e.target.matches('[data-colpick-search]')) { return; }
    var q = e.target.value.trim().toLowerCase(), pick = e.target.closest('[data-colpick]');
    pick.querySelectorAll('.colpick-list label[data-label]').forEach(function (l) { l.hidden = q !== '' && l.getAttribute('data-label').indexOf(q) < 0; });
  });
  document.addEventListener('toggle', function (e) {
    var d = e.target; if (!d.matches || !d.matches('details.colpick') || !d.open) { return; }
    var s = d.querySelector('[data-colpick-search]'); if (s && window.matchMedia('(pointer:fine)').matches) { s.focus(); }
  }, true);
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-colpick-reset]');
    if (b) { commit(b.closest('[data-colpick]'), true); return; }
    var a = e.target.closest('[data-colpick-all]');
    if (a) {
      var p = a.closest('[data-colpick]'), on = a.getAttribute('data-colpick-all') === '1';
      p.querySelectorAll('.colpick-list input[type=checkbox]').forEach(function (c) { if (!c.closest('label').hidden) { c.checked = on; } });
      commit(p, false); return;
    }
    // Κλείσιμο του μενού με κλικ έξω
    document.querySelectorAll('details.colpick[open]').forEach(function (d) { if (!d.contains(e.target)) { d.open = false; } });
  });
})();

/* ---------- Λίστες batches (Picking / Εκτέλεση): κατάσταση, αναζήτηση (και παραγγελίας), φίλτρα, ταξινόμηση ---------- */
(function () {
  var list = document.querySelector('[data-blist]'); if (!list) { return; }
  var rowsBox = list.querySelector('.bl-rows'), none = list.querySelector('[data-bnone]');
  var search = list.querySelector('[data-bsearch]'), sortSel = list.querySelector('[data-bsort]');
  var bys = [].slice.call(list.querySelectorAll('[data-bby]'));
  var skey = 'mys.blist.' + (list.getAttribute('data-blist') || 'pick');
  var saved = {}; try { saved = JSON.parse(localStorage.getItem(skey) || '{}'); } catch (e) {}
  var state = { f: saved.f || 'all', s: saved.s || '-bid', by: saved.by || {} };
  if (sortSel && !sortSel.querySelector('option[value="' + state.s + '"]')) { state.s = sortSel.options[0].value; }
  bys.forEach(function (s) { var v = state.by[s.dataset.bby]; if (v && s.querySelector('option[value="' + v.replace(/"/g, '') + '"]')) { s.value = v; } });
  // Έξυπνη αναζήτηση: λέξεις σε οποιαδήποτε σειρά, χωρίς τόνους/παύλες/κενά, ελληνικό πληκτρολόγιο και greeklish
  var GL = { 'α':'a','β':'v','γ':'g','δ':'d','ε':'e','ζ':'z','η':'i','θ':'th','ι':'i','κ':'k','λ':'l','μ':'m','ν':'n','ξ':'x','ο':'o','π':'p','ρ':'r','σ':'s','ς':'s','τ':'t','υ':'y','φ':'f','χ':'ch','ψ':'ps','ω':'o' };
  function norm(x) { return String(x || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function loose(x) {
    return norm(x).replace(/ου/g, 'ou').replace(/[α-ως]/g, function (c) { return GL[c] || c; })
      .replace(/[\s\-_.\/#]+/g, '').replace(/y/g, 'i').replace(/ks|ch/g, 'x').replace(/mp/g, 'b').replace(/[eo]i/g, 'i').replace(/ai/g, 'e');
  }
  function index(r) { if (!r._ix) { var t = r.dataset.text || ''; r._ix = { t: norm(t), l: loose(t), c: loose((r.querySelector('.bm-top b') || {}).textContent || '') }; } return r._ix; }
  function tokens(q) { return norm(q).split(/\s+/).filter(Boolean).map(function (w) { return { w: w, l: loose(w) }; }); }
  function has(ix, k) { return ix.t.indexOf(k.w) >= 0 || (k.l !== '' && ix.l.indexOf(k.l) >= 0); }
  function match(r, toks) { var ix = index(r); return toks.every(function (k) { return has(ix, k); }); }
  function codeMatch(r, toks) { var ix = index(r); return toks.every(function (k) { return k.l !== '' && ix.c.indexOf(k.l) >= 0; }); }
  function apply() {
    var q = (search && search.value || '').trim().toLowerCase(), toks = tokens(q);
    var rows = [].slice.call(rowsBox.querySelectorAll('.batch-row')), shown = 0;
    var desc = state.s.charAt(0) === '-', attr = state.s.replace(/^-/, '');
    rows.sort(function (a, b) { var x = +a.dataset[attr] || 0, y = +b.dataset[attr] || 0; return desc ? y - x : x - y; });
    rows.forEach(function (r) {
      var ok = (state.f === 'all' || (state.f === 'mine' ? r.dataset.mine === '1' : r.dataset.bstate === state.f)) && (!toks.length || match(r, toks));
      bys.forEach(function (s) { if (ok && s.value) { ok = (' ' + (r.dataset[s.dataset.bby] || '') + ' ').indexOf(' ' + s.value + ' ') >= 0; } });
      r.hidden = !ok; if (ok) { shown++; } rowsBox.appendChild(r);
      // Ποια παραγγελία / πελάτης ταίριαξε (όταν η αναζήτηση δεν είναι ο κωδικός του batch)
      var m = r.querySelector('.bm-match');
      if (m) {
        var hit = '';
        if (ok && q.length >= 3 && !codeMatch(r, toks)) { hit = q; }
        m.hidden = !hit; m.textContent = hit ? '🔎 περιέχει «' + hit + '»' : '';
      }
    });
    none.hidden = shown > 0 || !rows.length;
    list.querySelectorAll('[data-bfilter]').forEach(function (c) { c.classList.toggle('on', c.dataset.bfilter === state.f); });
    bys.forEach(function (s) { s.closest('.fsel').classList.toggle('on', !!s.value); state.by[s.dataset.bby] = s.value; });
    if (sortSel) { sortSel.value = state.s; }
    try { localStorage.setItem(skey, JSON.stringify(state)); } catch (e) {}
  }
  list.addEventListener('click', function (e) { var c = e.target.closest('[data-bfilter]'); if (c && !c.disabled) { state.f = c.dataset.bfilter; apply(); } });
  if (search) {
    search.addEventListener('input', apply);
    search.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { search.value = ''; apply(); search.blur(); }
      if (e.key === 'Enter') { var first = rowsBox.querySelector('.batch-row:not([hidden]) .batch-head'); if (first) { location.href = first.href; } }
    });
    document.addEventListener('keydown', function (e) {
      if (KB.is(e, 'search')) { e.preventDefault(); search.focus(); search.select(); }
    });
  }
  bys.forEach(function (s) { s.addEventListener('change', apply); });
  if (sortSel) { sortSel.addEventListener('change', function () { state.s = sortSel.value; apply(); }); }
  // «Δικά μου» μόνο στο τερματικό: εκεί είναι η προεπιλογή όταν υπάρχουν, στο γραφείο δεν εφαρμόζεται
  var term = document.documentElement.classList.contains('term');
  if (term && !saved.f && list.querySelector('[data-bfilter="mine"]')) { state.f = 'mine'; }
  if (!term && state.f === 'mine') { state.f = 'all'; }
  if (!list.querySelector('[data-bfilter="' + state.f + '"]:not([disabled])')) { state.f = 'all'; }
  apply();
  // Τερματικό: σάρωση του barcode του batch (ή μιας παραγγελίας του) ανοίγει κατευθείαν το picking
  var bscan = document.querySelector('[data-bscan]'), bst = document.querySelector('[data-bscan-state]');
  if (bscan) {
    if (!term) { bscan.removeAttribute('autofocus'); }
    else { setTimeout(function () { if (!document.activeElement || document.activeElement === document.body) { bscan.focus(); } }, 50); }
    bscan.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') { return; }
      e.preventDefault();
      var v = bscan.value.trim().toLowerCase(); bscan.value = ''; if (!v) { return; }
      var rows = [].slice.call(rowsBox.querySelectorAll('.batch-row'));
      var hit = rows.filter(function (r) { return r.dataset.code === v; })[0] || rows.filter(function (r) { return r.dataset.text.indexOf(v) >= 0; })[0];
      if (hit) { bst.textContent = 'άνοιγμα…'; bst.className = 'pk-scan-state ok'; location.href = hit.querySelector('.batch-head').href; }
      else { bst.textContent = '✕ ' + v; bst.className = 'pk-scan-state err'; if (navigator.vibrate) { navigator.vibrate([80, 40, 80]); } }
    });
  }
  // Τερματικό: οι δευτερεύουσες ενέργειες (εκτύπωση, εκτέλεση, διαγραφή) κάτω από το «⋯»
  list.addEventListener('click', function (e) {
    var m = e.target.closest('[data-bmore]');
    list.querySelectorAll('.batch-row.more-open').forEach(function (r) { if (!m || r !== m.closest('.batch-row')) { r.classList.remove('more-open'); var b = r.querySelector('[data-bmore]'); if (b) { b.setAttribute('aria-expanded', 'false'); } } });
    if (m) { var row = m.closest('.batch-row'), open = row.classList.toggle('more-open'); m.setAttribute('aria-expanded', open ? 'true' : 'false'); }
  });
})();
/* Εμφάνιση εταιρείας: ζωντανή προεπισκόπηση + επιλογέας χρώματος */
document.addEventListener('input', function (e) {
  var t = e.target, box = t.closest('.brand-form'); if (!box) { return; }
  var prev = box.querySelector('[data-brand-prev]');
  if (t.matches('[data-color-pick]')) { var tx = document.getElementById(t.getAttribute('data-color-pick')); tx.value = t.value; prev.style.setProperty('--bp', t.value); }
  if (t.name === 'brand_color' && /^#[0-9a-f]{6}$/i.test(t.value)) { prev.style.setProperty('--bp', t.value); var cp = box.querySelector('[data-color-pick]'); if (cp) { cp.value = t.value; } }
  if (t.getAttribute('data-bp') === 'name') { prev.querySelector('[data-bp-name]').textContent = t.value || t.placeholder; }
  if (t.getAttribute('data-bp') === 'sub') { prev.querySelector('[data-bp-sub]').textContent = t.value || t.placeholder; }
});
document.addEventListener('change', function (e) {
  var t = e.target; if (t.name !== 'brand_logo' || !t.files || !t.files[0]) { return; }
  var m = t.closest('.brand-form').querySelector('.bp-mark'), r = new FileReader();
  r.onload = function () { m.innerHTML = ''; var i = new Image(); i.src = r.result; m.appendChild(i); }; r.readAsDataURL(t.files[0]);
});

/* Εταιρείες: ο επεξεργαστής (καρτέλες) βρίσκεται στο views/tenants/index.php */

/* Πρόταση ισχυρού κωδικού / φράσης: φτιάχνεται τοπικά στον browser (crypto), δεν στέλνεται πουθενά πριν την υποβολή */
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-gen-secret]'); if (!b) { return; }
  var form = b.closest('form'), fields = form.querySelectorAll(b.getAttribute('data-gen-secret'));
  var L = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ', D = '23456789', A = L + D;
  function pick(set) { var r = new Uint32Array(1); crypto.getRandomValues(r); return set[r[0] % set.length]; }
  function group(n) { var s = ''; for (var i = 0; i < n; i++) { s += pick(A); } return s; }
  var v;
  do {
    v = b.hasAttribute('data-gen-words') ? [group(5), group(5), group(5), group(5)].join('-') : group(4) + '-' + group(4) + '-' + group(4);
  } while (!/[a-zA-Z]/.test(v) || !/\d/.test(v));
  fields.forEach(function (f) { f.type = 'text'; f.value = v; f.classList.add('mono'); });
  var note = form.querySelector('.gen-note');
  if (!note) { note = document.createElement('div'); note.className = 'gen-note'; b.closest('.save-row').insertAdjacentElement('beforebegin', note); }
  note.innerHTML = '<b>Φυλάξτε την πριν την αποθήκευση</b> (π.χ. σε password manager)· δεν εμφανίζεται ξανά. <button type="button" class="btn ghost sm">Αντιγραφή</button>';
  note.querySelector('button').onclick = function () {
    var btn = this;
    (navigator.clipboard && window.isSecureContext ? navigator.clipboard.writeText(v) : Promise.reject()).then(function () { btn.textContent = '✓ Αντιγράφηκε'; }, function () { fields[0].select(); document.execCommand('copy'); btn.textContent = '✓ Αντιγράφηκε'; });
  };
});

/* Παραγγελίες: ζωντανή αναζήτηση (χωρίς Enter) — ανανεώνει λίστα, καρτέλες και μεταφορείς χωρίς φόρτωμα σελίδας */
(function () {
  var input = document.querySelector('.orders-wrap form.toolbar input[name="q"]');
  if (!input) { return; }
  var form = input.form, timer = null, ctl = null, last = input.value.trim();
  var parts = ['.orders-wrap .tabs', '.orders-wrap .tbl-wrap', '.orders-wrap .chips.carriers', '.orders-wrap [data-clear-filters]', 'form[data-next-form]'];
  var x = form.querySelector('[data-search-clear]');
  function syncX() { if (x) { x.hidden = input.value === ''; } }
  if (x) { x.addEventListener('click', function () { input.value = ''; syncX(); input.focus(); clearTimeout(timer); run(); }); }
  function run() {
    var q = input.value.trim();
    if (q === last) { return; }
    last = q;
    var ps = new URLSearchParams(); new FormData(form).forEach(function (v, k) { if (v !== '') { ps.append(k, v); } });
    var url = form.getAttribute('action') + (ps.toString() ? '?' + ps.toString() : '');
    if (ctl) { ctl.abort(); }
    ctl = window.AbortController ? new AbortController() : null;
    form.classList.add('busy');
    fetch(url, { credentials: 'same-origin', signal: ctl ? ctl.signal : undefined, headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        parts.forEach(function (sel) {
          var now = document.querySelector(sel), nu = doc.querySelector(sel);
          if (now && nu) { now.replaceWith(document.importNode(nu, true)); }
        });
        history.replaceState(null, '', url);
        form.classList.remove('busy');
      })
      .catch(function (e) { if (!e || e.name !== 'AbortError') { form.classList.remove('busy'); form.submit(); } });
  }
  input.addEventListener('input', function () { syncX(); clearTimeout(timer); timer = setTimeout(run, 350); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Escape' && input.value !== '') { e.preventDefault(); input.value = ''; syncX(); clearTimeout(timer); run(); } });
  form.addEventListener('submit', function (e) {
    if (document.activeElement === input) { e.preventDefault(); clearTimeout(timer); last = null; run(); }
  });
})();

/* Γρήγορη αντιγραφή: κλικ σε στοιχείο με data-cp (αριθμός παραγγελίας, SKU, barcode, πελάτης, τηλέφωνο…) */
(function () {
  var toast;
  function show(msg) {
    if (!toast) { toast = document.createElement('div'); toast.className = 'cp-toast'; document.body.appendChild(toast); }
    toast.textContent = msg; toast.classList.add('on');
    clearTimeout(toast._t); toast._t = setTimeout(function () { toast.classList.remove('on'); }, 1400);
  }
  function copy(text) {
    if (navigator.clipboard && window.isSecureContext) { return navigator.clipboard.writeText(text); }
    return new Promise(function (ok, fail) {
      var t = document.createElement('textarea'); t.value = text; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select();
      try { document.execCommand('copy') ? ok() : fail(); } catch (e) { fail(e); } finally { t.remove(); }
    });
  }
  // capture: πριν ανοίξει η παραγγελία από το κλικ στη γραμμή
  document.addEventListener('click', function (e) {
    var el = e.target.closest('[data-cp]'); if (!el) { return; }
    if (window.getSelection && String(window.getSelection()).length > 0) { return; } // ο χρήστης επιλέγει κείμενο
    e.preventDefault(); e.stopPropagation();
    var v = el.getAttribute('data-cp'), label = el.getAttribute('data-cp-label');
    copy(v).then(function () {
      el.classList.add('cp-done'); setTimeout(function () { el.classList.remove('cp-done'); }, 900);
      show('✓ Αντιγράφηκε' + (label ? ' ' + label.toLowerCase() : '') + ': ' + (v.length > 40 ? v.slice(0, 40) + '…' : v));
    }, function () { show('Η αντιγραφή δεν επιτράπηκε από τον browser'); });
  }, true);
})();

/* Παραγγελίες: πάνελ φίλτρων (ανοιχτό/κλειστό, θυμάται την επιλογή) */
(function () {
  var btn = document.querySelector('[data-ftoggle]'), panel = document.querySelector('[data-fpanel]');
  if (!btn || !panel) { return; }
  function set(open) {
    panel.hidden = !open; btn.setAttribute('aria-expanded', open ? 'true' : 'false'); btn.classList.toggle('open', open);
    try { localStorage.setItem('orders.fpanel', open ? '1' : '0'); } catch (e) {}
  }
  var saved = null;
  try { saved = localStorage.getItem('orders.fpanel'); } catch (e) {}
  set(saved === '1');
  btn.addEventListener('click', function () { set(panel.hidden); });
})();

/* Λεπτομέρειες παραγγελίας: tabs (θυμάται το τελευταίο) */
(function () {
  function pick(root, name) {
    var ok = root.querySelector('[data-od-pane="' + name + '"]');
    if (!ok) { return; }
    root.querySelectorAll('[data-od-tab]').forEach(function (b) { var on = b.getAttribute('data-od-tab') === name; b.classList.toggle('on', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    root.querySelectorAll('[data-od-pane]').forEach(function (p) { var on = p.getAttribute('data-od-pane') === name; p.hidden = !on; p.classList.toggle('on', on); });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-od-tab]'); if (!b) { return; }
    var name = b.getAttribute('data-od-tab');
    pick(b.closest('.od'), name);
    try { sessionStorage.setItem('od.tab', name); } catch (x) {}
  });
  // Νέα παραγγελία στο drawer: εφαρμογή της τελευταίας καρτέλας
  new MutationObserver(function () {
    var od = document.querySelector('#panel .od-tabbed:not([data-od-init])'); if (!od) { return; }
    od.setAttribute('data-od-init', '1');
    var t = null; try { t = sessionStorage.getItem('od.tab'); } catch (x) {}
    if (t) { pick(od, t); }
  }).observe(document.body, { childList: true, subtree: true });
})();

// Η εικόνα μιας μικρογραφίας (το click/hover μπορεί να πέσει στο εικονίδιο ή στο πλαίσιο)
function thumbImg(t) {
  if (!t || !t.closest) { return null; }
  if (t.matches && t.matches('img.stop-img')) { return t; }
  var th = t.closest('.thumb, .mini-th');
  var img = th && th.querySelector('img');
  return img && img.naturalWidth ? img : null;
}

// Mini preview εικόνας είδους: click στη μικρογραφία → μεγάλη εικόνα (κλείνει με click, Esc ή ×)
(function () {
  var box = null;
  function close() {
    if (box) { box.remove(); box = null; }
  }
  function open(img) {
    close();
    var mt = img.closest('.mini-th');
    var line = img.closest('.line, .stop, li, tr');
    var name = mt ? mt.title : (line ? (line.querySelector('.od-name, .name, b, strong') || {}).textContent || '' : '');
    box = document.createElement('div');
    box.className = 'imgpv';
    box.setAttribute('role', 'dialog');
    box.innerHTML = '<figure><button type="button" class="imgpv-x" aria-label="Κλείσιμο">×</button>' +
      '<img alt=""><figcaption></figcaption></figure>';
    box.querySelector('img').src = img.currentSrc || img.src;
    box.querySelector('figcaption').textContent = name.trim();
    box.addEventListener('click', close);
    document.body.appendChild(box);
  }
  document.addEventListener('click', function (e) {
    var img = thumbImg(e.target);
    if (!img || !img.naturalWidth || img.closest('.rstop, .qitem')) { return; }
    e.preventDefault();
    e.stopPropagation();
    open(img);
  }, true);
  document.addEventListener('keydown', function (e) {
    if (box && e.key === 'Escape') { e.stopPropagation(); close(); }
  }, true);
})();

// Preview με το ποντίκι: όσο ο δείκτης είναι πάνω στη μικρογραφία εμφανίζεται μεγάλη εικόνα δίπλα της
(function () {
  if (!window.matchMedia || !matchMedia('(hover: hover) and (pointer: fine)').matches) { return; }
  var tip = null, timer = null, cur = null;
  function hide() {
    clearTimeout(timer); timer = null; cur = null;
    if (tip) { tip.remove(); tip = null; }
  }
  function show(img) {
    hide();
    cur = img;
    tip = document.createElement('div');
    tip.className = 'imghv';
    var big = new Image();
    big.alt = '';
    big.src = img.currentSrc || img.src;
    tip.appendChild(big);
    document.body.appendChild(tip);
    var r = img.getBoundingClientRect(), W = 300, H = 360, gap = 12;
    var left = r.left - W - gap;                      // προτίμηση: αριστερά (το drawer είναι δεξιά)
    if (left < 8) { left = Math.min(r.right + gap, innerWidth - W - 8); }
    var top = Math.max(8, Math.min(r.top + r.height / 2 - H / 2, innerHeight - H - 8));
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  }
  document.addEventListener('mouseover', function (e) {
    var img = thumbImg(e.target);
    if (!img || img === cur || !img.naturalWidth || document.querySelector('.imgpv')) { return; }
    clearTimeout(timer);
    timer = setTimeout(function () { show(img); }, 180);
  });
  document.addEventListener('mouseout', function (e) {
    var img = thumbImg(e.target);
    var box = img && (img.closest('.thumb, .mini-th') || img);
    if (box && !box.contains(e.relatedTarget)) { hide(); }
  });
  document.addEventListener('click', hide, true);
  addEventListener('scroll', hide, true);
  // η μικρογραφία ξαναζωγραφίστηκε (π.χ. μετά από scan): κλείσιμο
  setInterval(function () { if (cur && !cur.isConnected) { hide(); } }, 400);
})();

// Επεξεργασία παραγγελίας (module orderedit): επιστροφή στη λίστα με τα ίδια φίλτρα
document.addEventListener('click', function (e) {
  var a = e.target.closest('a[data-oe-edit]'); if (!a) { return; }
  a.href = a.getAttribute('href').split('?')[0] + '?back=' + encodeURIComponent(location.pathname + location.search);
}, true);

// Αποδέσμευση μίας παραγγελίας από το batch (πάνελ παραγγελίας)
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-od-unbatch]'); if (!b) { return; }
  if (!confirm('Αποδέσμευση της παραγγελίας ' + b.dataset.fincode + ' από το batch;\nΕπιστρέφει στις εκκρεμείς και μηδενίζονται οι συλλεγμένες ποσότητες της.')) { return; }
  b.disabled = true;
  var body = new URLSearchParams({ _csrf: (document.querySelector('meta[name=csrf]') || {}).content || '' });
  fetch('/execute/' + b.dataset.odUnbatch + '/unbatch', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF-Token': body.get('_csrf') } })
    .then(function (r) { return r.json(); }).then(function (j) {
      if (j.ok) { location.reload(); } else { b.disabled = false; alert(j.error || 'Σφάλμα'); }
    }).catch(function (err) { b.disabled = false; alert(err); });
});
/* Αλλαγή εταιρείας: αναδυόμενη λίστα με αναζήτηση και πλοήγηση με πλήκτρα */
(function () {
  var form = document.querySelector('[data-tsw]'); if (!form) { return; }
  var btn = form.querySelector('[data-tsw-btn]'), pop = form.querySelector('[data-tsw-pop]'), q = form.querySelector('[data-tsw-q]');
  var items = Array.prototype.slice.call(form.querySelectorAll('[data-tsw-list] li')), act = -1;
  var norm = function (s) { return (s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ς/g, 'σ'); };
  var esc = function (s) { return s.replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  items.forEach(function (li) {
    ['[data-tsw-name]', '[data-tsw-code]'].forEach(function (s) { var el = li.querySelector(s); el.dataset.raw = el.textContent; });
    li.dataset.n = norm(li.dataset.q);
  });
  function mark(el, v) {
    var raw = el.dataset.raw, i = v ? norm(raw).indexOf(v) : -1;   // η κανονικοποίηση κρατά το μήκος στα ελληνικά/λατινικά
    el.innerHTML = i < 0 ? esc(raw) : esc(raw.slice(0, i)) + '<mark>' + esc(raw.slice(i, i + v.length)) + '</mark>' + esc(raw.slice(i + v.length));
  }
  function visible() { return items.filter(function (li) { return !li.hidden; }); }
  function setAct(i) {
    var v = visible(); if (!v.length) { act = -1; return; }
    act = (i + v.length) % v.length;
    items.forEach(function (li) { li.classList.remove('act'); });
    v[act].classList.add('act'); v[act].scrollIntoView({ block: 'nearest' });
  }
  function filter() {
    var v = norm(q.value.trim()), n = 0;
    items.forEach(function (li) {
      var ok = !v || li.dataset.n.indexOf(v) >= 0; li.hidden = !ok; if (ok) { n++; }
      li.querySelectorAll('[data-raw]').forEach(function (el) { mark(el, v); });
    });
    form.querySelector('[data-tsw-empty]').hidden = n > 0;
    setAct(v ? 0 : Math.max(0, visible().findIndex(function (li) { return li.classList.contains('cur'); })));
  }
  function open() {
    pop.hidden = false; btn.setAttribute('aria-expanded', 'true'); form.classList.add('open');
    q.value = ''; filter(); setTimeout(function () { q.focus(); }, 0);
  }
  function close(focusBtn) { pop.hidden = true; btn.setAttribute('aria-expanded', 'false'); form.classList.remove('open'); if (focusBtn) { btn.focus(); } }
  function choose(li) {
    if (!li) { return; }
    if (li.classList.contains('cur')) { close(true); return; }
    li.classList.add('busy'); form.classList.add('busy');
    form.querySelector('[data-tsw-val]').value = li.dataset.id; form.submit();
  }
  btn.addEventListener('click', function () { pop.hidden ? open() : close(); });
  q.addEventListener('input', filter);
  pop.addEventListener('mousemove', function (e) { var li = e.target.closest('li'); if (li && !li.classList.contains('act')) { setAct(visible().indexOf(li)); } });
  pop.addEventListener('click', function (e) { var li = e.target.closest('li[data-id]'); if (li) { choose(li); } });
  pop.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); setAct(act + (e.key === 'ArrowDown' ? 1 : -1)); }
    else if (e.key === 'Enter') { e.preventDefault(); choose(visible()[act]); }
    else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
    else if (e.key === 'Tab') { close(); }
  });
  document.addEventListener('mousedown', function (e) { if (!pop.hidden && !form.contains(e.target)) { close(); } });
  document.addEventListener('keydown', function (e) {
    if (e.altKey && !e.ctrlKey && (e.code === 'KeyE')) { e.preventDefault(); var side = document.getElementById('side'); if (side && window.innerWidth <= 860) { side.classList.add('open'); } pop.hidden ? open() : close(true); }
  });
})();

/* Ελλείψεις: διαφορά μέτρησης από το απόθεμα του συστήματος, ζωντανά */
document.addEventListener('input', function (e) {
  var inp = e.target.closest('[data-count-in]'); if (!inp) { return; }
  var f = inp.closest('[data-count]'), out = f.querySelector('[data-count-diff]'), sys = f.dataset.sys === '' ? null : parseFloat(f.dataset.sys);
  var v = parseFloat(inp.value.replace(',', '.'));
  if (!out.dataset.t) { out.dataset.t = out.innerHTML; }
  if (isNaN(v) || v < 0) { out.innerHTML = out.dataset.t; out.className = 'iss-diff muted'; return; }
  var d = Math.round((v - (sys || 0)) * 1000) / 1000, q = function (x) { return String(x).replace('.', ','); };
  out.className = 'iss-diff';
  out.innerHTML = sys === null ? 'Το είδος δεν έχει απόθεμα στο σύστημα· διόρθωση <b class="ok-t">+' + q(v) + '</b>'
    : d === 0 ? '<b class="ok-t">Σωστό απόθεμα</b> · η απόκλιση κλείνει χωρίς παραστατικό'
    : 'Σύστημα ' + q(sys) + ' → διόρθωση <b class="' + (d < 0 ? 'bad-t' : 'ok-t') + '">' + (d > 0 ? '+' : '') + q(d) + '</b> (' + (d < 0 ? 'μείωση' : 'αύξηση') + ' αποθέματος στο SoftOne)';
});

// Παραγγελία με έλλειψη: εναλλακτικές για «αντικατάσταση» και ενημέρωση πελάτη (email / SMS / Viber / αντιγραφή)
(function () {
  var form = document.querySelector('[data-sh-form]');
  if (form) {
    var alts = form.querySelector('[data-sh-alts]');
    var sync = function () { var c = form.querySelector('[data-sh-opt]:checked'); alts.hidden = !c || c.value !== 'replace'; };
    form.addEventListener('change', sync); sync();
  }
  var box = document.querySelector('[data-sh-msg]');
  if (!box) { return; }
  var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  box.addEventListener('click', function (e) {
    var b = e.target.closest('[data-sh-via]'); if (!b) { return; }
    e.preventDefault();
    var via = b.dataset.shVia, subj = box.querySelector('[data-sh-subj]').value, body = box.querySelector('[data-sh-body]').value;
    if (via === 'email') { window.location.href = 'mailto:' + encodeURIComponent(b.dataset.to) + '?subject=' + encodeURIComponent(subj) + '&body=' + encodeURIComponent(body); }
    else if (via === 'sms') { window.location.href = 'sms:' + b.dataset.to + '?&body=' + encodeURIComponent(body); }
    else if (via === 'viber') { window.location.href = 'viber://forward?text=' + encodeURIComponent(body); }
    else if (via === 'copy') { navigator.clipboard.writeText(subj + '\n\n' + body); b.textContent = '✓ Αντιγράφηκε'; }
    var p = new URLSearchParams({ via: via, _csrf: csrf });
    fetch('/shortages/' + box.dataset.shMsg + '/sent', { method: 'POST', body: p, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': csrf } })
      .then(function (r) { return r.json(); }).then(function (j) {
        var st = box.querySelector('[data-sh-st]');
        if (j.ok) { st.className = 'badge ok'; st.textContent = 'Ενημερώθηκε ' + j.at + ' · ' + b.textContent.replace('✓ ', '').trim(); }
      });
  });
})();

/* Μενού: η τρέχουσα σελίδα να φαίνεται όταν η λίστα κυλάει */
(function () {
  var a = document.querySelector('.side .nav a.on');
  var nv = a && a.closest('.nav'); if (nv && nv.scrollHeight > nv.clientHeight) { a.scrollIntoView({ block: 'nearest' }); }
})();

/* Service worker: σελίδες picking διαθέσιμες χωρίς δίκτυο, αντί για τη σελίδα σφάλματος του browser */
if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost')) { navigator.serviceWorker.register('/sw.js').catch(function () {}); }

/* Μενού: ομάδες που ανοιγοκλείνουν· η επιλογή αποθηκεύεται στον λογαριασμό του χρήστη */
document.addEventListener('click', function (e) {
  var b = e.target.closest && e.target.closest('[data-nav-toggle]'); if (!b) { return; }
  var g = b.closest('.nav-g'), closed = g.classList.toggle('closed'), nav = g.closest('.nav') || document;
  b.setAttribute('aria-expanded', closed ? 'false' : 'true');
  // Υπο-ομάδες: ένα στοιχείο μπαίνει στη σειρά του Tab μόνο αν όλες οι ομάδες γύρω του είναι ανοιχτές
  nav.querySelectorAll('.nav-gi a, .nav-gi [data-nav-toggle]').forEach(function (a) {
    var own = a.matches('[data-nav-toggle]') ? a.parentElement.parentElement : a;
    if (own && own.closest('.nav-g.closed')) { a.setAttribute('tabindex', '-1'); } else { a.removeAttribute('tabindex'); }
  });
  if (b.closest('[data-menu-preview]')) { return; }   // προεπισκόπηση του Menu builder: δεν αποθηκεύεται
  var body = new URLSearchParams(), tok = (document.querySelector('meta[name=csrf]') || {}).content || '';
  document.querySelectorAll('.side .nav-g.closed[data-nav-g]').forEach(function (x) { body.append('closed[]', x.getAttribute('data-nav-g')); });
  document.querySelectorAll('.side .nav-g[data-def-closed]:not(.closed)').forEach(function (x) { body.append('open[]', x.getAttribute('data-nav-g')); });
  body.append('_csrf', tok);
  fetch('/account/nav', { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': tok }, body: body }).catch(function () {});
});

/* Προβολή ανά συσκευή (Αυτόματη / Τερματικό / Γραφείο) και μενού-συρτάρι στο τερματικό */
(function () {
  var sel = document.querySelector('[data-layout]');
  if (sel) {
    try { sel.value = localStorage.getItem('mys.layout') || 'auto'; } catch (e) {}
    sel.addEventListener('change', function () { try { localStorage.setItem('mys.layout', sel.value); } catch (e) {} location.reload(); });
  }
  var side = document.getElementById('side'), scrim = document.querySelector('.side-scrim');
  function sync() { if (scrim && side) { scrim.hidden = !side.classList.contains('open'); } }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-side-close]') && side) { side.classList.remove('open'); }
    if (e.target.closest('[data-side-toggle]') || e.target.closest('[data-side-close]')) { setTimeout(sync, 0); }
    var h = e.target.closest('[data-sheet]');
    if (h) { var sh = document.getElementById('pkSheet'), open = sh.classList.toggle('sheet-open'); h.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    var f = e.target.closest('#pkFlash'); if (f) { f.hidden = true; }
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && side && side.classList.contains('open')) { side.classList.remove('open'); sync(); } });
})();if (document.querySelector('.content.pick')) { document.documentElement.classList.add('term-pick'); }

// Αναχωρήσεις courier: αντίστροφη μέτρηση χωρίς ανανέωση της σελίδας (με την ώρα του server)
(function () {
  var board = document.querySelector('[data-co-board]'); if (!board) { return; }
  var skew = parseInt(board.dataset.now, 10) * 1000 - Date.now(), buf = parseInt(board.dataset.buf, 10) || 0;
  function tick() {
    var now = (Date.now() + skew) / 1000;
    board.querySelectorAll('[data-co-at]').forEach(function (c) {
      var at = parseInt(c.dataset.coAt, 10); if (!at) { return; }
      var left = at - now, el = c.querySelector('[data-co-left]'), pend = parseInt(c.dataset.coPending, 10) || 0;
      if (left <= 0) { el.textContent = 'έφυγε'; c.className = 'co-c idle'; return; }
      var m = Math.ceil(left / 60);
      el.textContent = m >= 60 ? Math.floor(m / 60) + ':' + ('0' + (m % 60)).slice(-2) : m + '′';
      c.className = 'co-c ' + (left <= buf * 60 ? (pend ? 'bad' : 'ok') : (left <= (buf + 60) * 60 && pend ? 'warn' : 'ok'));
    });
  }
  tick(); setInterval(tick, 30000);
})();

// «Την έχει ανοιχτή και…» (εκτέλεση, επεξεργασία παραγγελίας): η μπάρα μένει στη θέση της ώστε να μην καλύπτει «Πίσω» και κουμπιά.
// Όταν η μπάρα φύγει από την οθόνη, εμφανίζεται μικρό chip κάτω από την κορυφή της σελίδας· με κλικ γυρίζει στη μπάρα.
(function () {
  var chip = null, raf = 0;
  var check = function () {
    raf = 0;
    var bar = Array.prototype.find.call(document.querySelectorAll('.xwho'), function (b) { return !b.hidden && b.offsetParent !== null; });
    var top = document.querySelector('.topbar');
    // Η κορυφή (με το «Πίσω») μπορεί να μένει σταθερή: το chip μπαίνει πάντα από κάτω της, ποτέ πάνω της
    var limit = top ? Math.max(0, top.getBoundingClientRect().bottom) : 0;
    var show = !!bar && bar.getBoundingClientRect().bottom < limit;
    if (show && !chip) {
      chip = document.createElement('div'); chip.id = 'xwhoFloat'; chip.setAttribute('role', 'status');
      chip.addEventListener('click', function () { var b = document.querySelector('.xwho:not([hidden])'); if (b) { b.scrollIntoView({ behavior: 'smooth', block: 'center' }); } });
      document.body.appendChild(chip);
    }
    if (!chip) { return; }
    if (show) {
      var who = bar.querySelector('b'), c = (document.querySelector('.content') || document.body).getBoundingClientRect();
      chip.innerHTML = '👤 <span>Ανοιχτή και από</span> <b></b>';
      chip.querySelector('b').textContent = who ? who.textContent : '';
      chip.title = bar.textContent.trim();
      chip.style.left = Math.round(c.left + c.width / 2) + 'px';
      chip.style.top = Math.round(limit + 8) + 'px';
    }
    chip.classList.toggle('on', show);
  };
  var later = function () { if (!raf) { raf = requestAnimationFrame(check); } };
  window.addEventListener('scroll', later, { passive: true });
  window.addEventListener('resize', later);
  setInterval(later, 1500);   // η μπάρα εμφανίζεται/αλλάζει από τον παλμό
})();
