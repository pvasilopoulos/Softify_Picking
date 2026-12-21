/*
 * Ζωντανή ενημέρωση σελίδων (/live).
 * - Ρωτά τον server κάθε N″ «τι άλλαξε μετά την έκδοση v»· μόνο μία καρτέλα του browser ρωτά, οι άλλες παίρνουν την απάντηση μέσω BroadcastChannel.
 * - Κρυφές καρτέλες δεν ρωτούν· μόλις φανούν, ενημερώνονται αμέσως.
 * - Μετρητές μενού: ενημερώνονται σε όλες τις σελίδες.
 * - Σελίδες λιστών (meta live.topics): ανανέωση με διατήρηση της θέσης, ή μπάρα «Υπάρχουν αλλαγές» αν ο χρήστης δουλεύει εκείνη τη στιγμή.
 * - Οθόνες με δική τους κατάσταση (εκτέλεση, picking) ακούν το 'live:change' και κάνουν preventDefault().
 */
(function () {
  'use strict';
  var meta = document.querySelector('meta[name=live]');
  if (!meta) { return; }
  var cfg; try { cfg = JSON.parse(meta.content); } catch (e) { return; }
  var v = cfg.v || 0, sec = (cfg.s || 0) * 1000, topics = cfg.topics || [], KEY = 'mys.live.' + cfg.t;
  var bc = null; try { bc = window.BroadcastChannel ? new BroadcastChannel('mys-live-' + cfg.t) : null; } catch (e) {}
  var inflight = false, dead = false, pending = null, lastCounts = Date.now(), netOk = true, bar = null;
  var dot = document.querySelector('[data-live-dot]');

  function ls(k, val) { try { if (val === undefined) { return localStorage.getItem(k); } localStorage.setItem(k, val); } catch (e) {} return null; }
  function ss(k, val) { try { if (val === undefined) { return sessionStorage.getItem(k); } if (val === null) { sessionStorage.removeItem(k); } else { sessionStorage.setItem(k, val); } } catch (e) {} return null; }

  function setNet(ok) {
    netOk = ok;
    if (dot) { dot.hidden = false; dot.classList.toggle('off', !ok); dot.title = ok ? 'Ζωντανή ενημέρωση' : 'Ζωντανή ενημέρωση: χωρίς σύνδεση με τον server'; }
  }

  // ---- Μετρητές μενού ------------------------------------------------------------------------
  function badges(c) {
    Object.keys(c).forEach(function (k) {
      document.querySelectorAll('[data-nav="' + k + '"]').forEach(function (a) {
        var inTbar = !!a.closest('.tbar'), pill = a.querySelector(inTbar ? 'i.num' : '.pill'), n = +c[k] || 0;
        if (!n) { if (pill) { pill.remove(); } return; }
        if (!pill) {
          pill = document.createElement(inTbar ? 'i' : 'span'); pill.className = inTbar ? 'num' : 'pill num';
          (inTbar ? (a.querySelector('.tb-ic') || a) : a).appendChild(pill);
        }
        var t = inTbar && n > 99 ? '99+' : String(n);
        if (pill.textContent !== t) { pill.textContent = t; pill.classList.remove('bump'); void pill.offsetWidth; pill.classList.add('bump'); }
      });
    });
    // Σύνολα ομάδων του μενού
    document.querySelectorAll('.nav-g').forEach(function (g) {
      var sum = 0; g.querySelectorAll('.nav-gi .pill').forEach(function (p) { sum += parseInt(p.textContent, 10) || 0; });
      var btn = g.querySelector(':scope > .nav-l, :scope > .nav-sl'), el = btn && btn.querySelector('.nav-sum');
      if (!btn) { return; }
      if (!sum) { if (el) { el.remove(); } return; }
      if (!el) { el = document.createElement('span'); el.className = 'nav-sum'; btn.insertBefore(el, btn.querySelector(':scope > .nav-chev') || btn.querySelector(':scope > svg:last-of-type')); }
      el.textContent = sum;
    });
  }

  // ---- Ο χρήστης δουλεύει; (τότε δεν αλλάζει η σελίδα κάτω από τα χέρια του) -----------------
  function busy() {
    var a = document.activeElement;
    if (a && (/^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && !a.readOnly && a.type !== 'checkbox' && a.type !== 'radio' && a.type !== 'button' && a.type !== 'submit')) { return true; }
    if (a && a.isContentEditable) { return true; }
    if (document.querySelector('dialog[open], .panel.open, .modal.open, .sheet.open, details[open].filters, details[open].colpick, .confirm-open')) { return true; }
    if (document.querySelector('main input[type=checkbox]:checked:not([data-live-ignore]), main input[type=radio][data-live-guard]:checked')) { return true; }
    var sel = window.getSelection && String(window.getSelection()); if (sel && sel.length > 1) { return true; }
    return false;
  }

  function showBar(msg) {
    if (!bar) {
      bar = document.createElement('div'); bar.className = 'live-bar';
      bar.innerHTML = '<span class="live-bar-t"></span><button type="button" class="btn sm primary">Ανανέωση</button><button type="button" class="live-bar-x" aria-label="Κλείσιμο">×</button>';
      bar.querySelector('.btn').addEventListener('click', function () { reloadKeep(''); });
      bar.querySelector('.live-bar-x').addEventListener('click', function () { bar.classList.remove('on'); });
      document.body.appendChild(bar);
    }
    bar.querySelector('.live-bar-t').textContent = 'Υπάρχουν αλλαγές' + (msg ? ' · ' + msg : '');
    bar.classList.add('on');
  }

  function reloadKeep(msg) {
    ss('mys.live.keep', JSON.stringify({ p: location.pathname + location.search, y: window.scrollY, m: msg || '' }));
    location.reload();
  }

  function summary(ch) {
    var t = ch.filter(function (c) { return !c.mine; }).map(function (c) { return c.text; });
    if (!t.length) { t = ch.map(function (c) { return c.text; }); }
    t = t.filter(function (x, i) { return t.indexOf(x) === i; });
    return t.length > 2 ? t.slice(0, 2).join(' · ') + ' · +' + (t.length - 2) : t.join(' · ');
  }

  /** Ανανέωση της σελίδας τώρα, ή μπάρα αν ο χρήστης δουλεύει (isBusy: δικός της έλεγχος της σελίδας, αντί του γενικού). */
  function reload(msg, extraBusy) {
    if (document.hidden) { pending = { msg: msg, extra: extraBusy }; return; }
    if (extraBusy ? extraBusy() : busy()) { showBar(msg); return; }
    reloadKeep(msg);
  }

  function dispatch(ch, reset) {
    var all = {}; ch.forEach(function (c) { (c.topics || []).forEach(function (t) { all[t] = 1; }); });
    var ev;
    try { ev = new CustomEvent('live:change', { cancelable: true, detail: { changes: ch, topics: Object.keys(all), reset: !!reset } }); } catch (e) { return; }
    document.dispatchEvent(ev);
    if (ev.defaultPrevented || !topics.length) { return; }
    if (!reset && !topics.some(function (t) { return all[t]; })) { return; }
    reload(reset ? 'πολλές αλλαγές' : summary(ch));
  }

  function receive(d, own) {
    if (!d || typeof d.v !== 'number') { return; }
    if (bc && own) { try { bc.postMessage(d); } catch (e) {} }
    if (d.counts) { badges(d.counts); }
    var ch = (d.changes || []).filter(function (c) { return c.id > v; });
    var reset = !!d.reset && d.v > v;
    if (d.v > v) { v = d.v; }
    if (ch.length || reset) { dispatch(ch, reset); }
  }

  function poll(force) {
    if (dead || inflight || document.hidden || !sec) { return; }
    var last = +ls(KEY + '.at') || 0;
    if (!force && Date.now() - last < sec - 250) { return; }   // άλλη καρτέλα ρώτησε μόλις τώρα· η απάντηση έρχεται μέσω BroadcastChannel
    inflight = true; ls(KEY + '.at', String(Date.now()));
    var wantCounts = Date.now() - lastCounts > 60000;
    var ctl = window.AbortController ? new AbortController() : null, to = ctl ? setTimeout(function () { ctl.abort(); }, 8000) : 0;
    origFetch.call(window, '/live?v=' + v + (wantCounts ? '&c=1' : ''), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' }, signal: ctl ? ctl.signal : undefined })
      .then(function (r) {
        clearTimeout(to);
        if (r.status === 401 || r.status === 403 || r.redirected) { dead = true; return null; }   // η συνεδρία έληξε· η επόμενη ενέργεια οδηγεί στη σύνδεση
        return r.ok ? r.json() : null;
      })
      .then(function (d) { inflight = false; setNet(true); if (d) { if (d.counts) { lastCounts = Date.now(); } receive(d, true); } })
      .catch(function () { clearTimeout(to); inflight = false; setNet(false); });
  }

  // Μετά από δική μας ενέργεια (POST) ρωτάμε αμέσως: οι άλλες καρτέλες του browser ενημερώνονται χωρίς αναμονή
  var origFetch = window.fetch;
  if (origFetch) {
    window.fetch = function (u, o) {
      var p = origFetch.apply(this, arguments), m = String((o && o.method) || 'GET').toUpperCase();
      if (m !== 'GET' && String(u).indexOf('/live') < 0) { p.then(function (r) { if (r && r.ok) { setTimeout(function () { poll(true); }, 400); } }, function () {}); }
      return p;
    };
  }

  if (bc) { bc.onmessage = function (e) { receive(e.data, false); }; }
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { return; }
    if (pending) { var p = pending; pending = null; reload(p.msg, p.extra); }
    poll(true);
  });

  // Μετά από ανανέωση: ίδια θέση στη σελίδα και σύντομο μήνυμα για το τι άλλαξε
  (function () {
    var k = ss('mys.live.keep'); if (!k) { return; }
    ss('mys.live.keep', null);
    try { k = JSON.parse(k); } catch (e) { return; }
    if (k.p !== location.pathname + location.search) { return; }
    if (k.y) { window.scrollTo(0, k.y); requestAnimationFrame(function () { window.scrollTo(0, k.y); }); }
    if (k.m) {
      var t = document.createElement('div'); t.className = 'live-toast'; t.textContent = '↻ ' + k.m; document.body.appendChild(t);
      setTimeout(function () { t.classList.add('out'); }, 3200); setTimeout(function () { t.remove(); }, 3700);
    }
  })();

  window.Live = { reload: reload, poll: function () { poll(true); }, busy: busy, version: function () { return v; }, me: cfg.u };
  if (!sec) { return; }
  setNet(true);
  setInterval(function () { poll(false); }, 1000);
  setTimeout(function () { poll(true); }, 800);   // μετά τη φόρτωση: ενημερώνει αμέσως και τις άλλες καρτέλες (π.χ. μετά από αποδέσμευση)
})();
