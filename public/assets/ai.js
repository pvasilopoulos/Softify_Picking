/* ---------- AI module: βοηθός «Ρώτα το Softify» και κουμπιά προτάσεων ---------- */
(function () {
  var csrf = (document.querySelector('meta[name="csrf"]') || {}).content || '';
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
  var post = function (url, data) {
    var b = new URLSearchParams(data || {});
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch', 'Accept': 'application/json' }, body: b })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); })
      .catch(function () { return { ok: false, error: 'Σφάλμα δικτύου' }; });
  };
  // Ασφαλές «markdown»: πρώτα escape, μετά **έντονα**, λίστες «- », αλλαγές γραμμής
  var md = function (t) {
    var out = [], list = false;
    String(t || '').split(/\n/).forEach(function (line) {
      var l = esc(line).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
      var m = l.match(/^\s*(?:[-•*]|\d+\.)\s+(.*)$/);
      if (m) { if (!list) { out.push('<ul>'); list = true; } out.push('<li>' + m[1] + '</li>'); return; }
      if (list) { out.push('</ul>'); list = false; }
      var h = l.match(/^#{1,4}\s+(.*)$/);
      out.push(h ? '<p><b>' + h[1] + '</b></p>' : (l.trim() ? '<p>' + l + '</p>' : ''));
    });
    if (list) { out.push('</ul>'); }
    return out.join('');
  };
  window.AI = { post: post, md: md, esc: esc };
  window.apAddRules = function (call, rules) {
    var card = document.querySelector('[data-call="' + call + '"]');
    if (card && card._abAdd) { rules.forEach(function (r) { card._abAdd(r); }); }
  };
  document.querySelectorAll('[data-ai-md]').forEach(function (el) { el.innerHTML = md(el.textContent); });

  /* ---------- 👍/👎 και χρήση προτάσεων (καταγράφονται στο ιστορικό AI) ---------- */
  var fbBar = function (run) {
    return run ? '<div class="ai-fb" data-ai-fb="' + (+run) + '"><span class="muted">Χρήσιμο;</span><button type="button" class="btn ghost sm" data-v="1" title="Χρήσιμη απάντηση">👍</button><button type="button" class="btn ghost sm" data-v="-1" title="Δεν βοήθησε">👎</button></div>' : '';
  };
  var accept = function (run, what, value) { if (run) { post('/ai/accept', { run: run, what: what, value: value == null ? '1' : String(value) }); } };
  var runOf = function (el) { var x = el && el.closest('[data-ai-run-id]'); return x ? +x.dataset.aiRunId : 0; };
  window.AI.accept = accept;
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ai-fb] [data-v]');
    if (!b) { return; }
    var bar = b.closest('[data-ai-fb]'), v = +b.dataset.v, note = '';
    if (v < 0) { note = prompt('Τι δεν πήγε καλά; (προαιρετικό — βοηθά να βελτιωθεί το AI)') || ''; }
    post('/ai/feedback', { run: bar.dataset.aiFb, v: v, note: note }).then(function (r) {
      bar.innerHTML = r.ok ? '<span class="muted">' + (v > 0 ? '👍 Ευχαριστούμε!' : '👎 Καταγράφηκε, ευχαριστούμε.') + '</span>' : '<span class="ai-errt">Δεν καταγράφηκε.</span>';
    });
  });
  // Batch: όταν δημιουργηθεί το picking, πόσες από τις προτεινόμενες παραγγελίες κρατήθηκαν
  document.addEventListener('submit', function (e) {
    var s = window.AI.batchRun; if (!s || !e.target || e.target.id !== 'batchForm') { return; }
    var kept = 0, total = 0;
    document.querySelectorAll('input[type=checkbox][name="ids[]"]:checked').forEach(function (c) { total++; if (s.findocs.indexOf(+c.value) >= 0) { kept++; } });
    var b = new URLSearchParams({ run: s.run, what: 'kept', value: kept + '/' + s.findocs.length + ' (σύνολο ' + total + ')', _csrf: csrf });
    if (navigator.sendBeacon) { navigator.sendBeacon('/ai/accept', b); } else { post('/ai/accept', { run: s.run, what: 'kept', value: kept + '/' + s.findocs.length }); }
    window.AI.batchRun = null;
  }, true);

  /* ---------- Βοηθός ---------- */
  var drawer = document.querySelector('[data-ai-drawer]');
  if (drawer) {
    var log = drawer.querySelector('[data-ai-log]'), q = drawer.querySelector('[data-ai-q]'), form = drawer.querySelector('[data-ai-form]'), busy = false, loaded = false;
    var add = function (role, html) {
      var d = document.createElement('div'); d.className = 'ai-msg ' + role; d.innerHTML = html; log.appendChild(d); log.scrollTop = log.scrollHeight; return d;
    };
    var open = function () {
      drawer.hidden = false; document.body.classList.add('ai-open'); setTimeout(function () { q.focus(); }, 30);
      if (!loaded) {
        loaded = true;
        post('/ai/history').then(function (r) {
          if (r.blocker) { add('err', esc(r.blocker)); }
          (r.items || []).forEach(function (m) { add(m.role === 'assistant' ? 'bot' : 'me', m.role === 'assistant' ? md(m.text) : esc(m.text)); });
        });
      }
    };
    var close = function () { drawer.hidden = true; document.body.classList.remove('ai-open'); };
    var ask = function (text) {
      text = (text || '').trim(); if (!text || busy) { return; }
      busy = true; q.value = ''; add('me', esc(text));
      var w = add('bot wait', '<span class="ai-dots"><i></i><i></i><i></i></span> Ψάχνω στα δεδομένα…');
      post('/ai/chat', { q: text, page: location.pathname }).then(function (r) {
        w.classList.remove('wait');
        w.innerHTML = r.ok ? md(r.answer) + fbBar(r.run) : '<span class="ai-errt">' + esc(r.error) + '</span>';
        if (!r.ok) { w.classList.add('err'); }
        busy = false; log.scrollTop = log.scrollHeight; q.focus();
      });
    };
    document.addEventListener('click', function (e) {
      if (e.target.closest('[data-ai-open]')) { drawer.hidden ? open() : close(); }
      if (e.target.closest('[data-ai-close]')) { close(); }
      var ex = e.target.closest('[data-ai-ex]'); if (ex) { ask(ex.textContent); }
      if (e.target.closest('[data-ai-reset]')) { post('/ai/chat', { reset: '1' }); log.querySelectorAll('.ai-msg').forEach(function (m) { m.remove(); }); q.focus(); }
    });
    form.addEventListener('submit', function (e) { e.preventDefault(); ask(q.value); });
    q.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(q.value); } e.stopPropagation(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !drawer.hidden) { close(); } });
  }

  /* ---------- Κουμπιά προτάσεων: data-ai-run="/ai/…" data-ai-out="#στόχος" data-ai-kind="…" ---------- */
  var R = {
    text: function (r) { return md(r.text); },
    address: function (r) {
      if (r.ok && !r.issues.length) { return '<p class="ai-ok">✓ Η διεύθυνση φαίνεται σωστή.</p>'; }
      return '<ul>' + r.issues.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul>' +
        (r.suggestion ? '<p><b>Πρόταση:</b> ' + esc(r.suggestion.address) + ', ' + esc(r.suggestion.zip) + ' ' + esc(r.suggestion.city) + '</p>' +
          (r.fix ? '<a class="btn sm primary" href="' + esc(r.fix + '?' + new URLSearchParams({ 'fix[ship_address]': r.suggestion.address || '', 'fix[ship_zip]': r.suggestion.zip || '', 'fix[ship_city]': r.suggestion.city || '', back: location.pathname + location.search })) + '">Διόρθωση στην εφαρμογή και στο SoftOne →</a> <small class="muted">Πρώτα βλέπετε τι θα αλλάξει.</small>'
            : '<small class="muted">Η διόρθωση γίνεται στο SoftOne / στο e-shop.</small>') : '');
    },
    shortage: function (r, btn) {
      var h = '<p><span class="ai-dec">' + esc(r.label) + '</span></p>' + md(r.reason);
      if (r.substitutes.length) { h += '<p><b>Υποκατάστατα:</b></p><ul>' + r.substitutes.map(function (s) { return '<li><b class="mono">' + esc(s.code) + '</b> · ' + esc(s.why) + '</li>'; }).join('') + '</ul>'; }
      h += '<div class="ai-msgbox"><b>' + esc(r.message.subject) + '</b><pre>' + esc(r.message.body) + '</pre>' +
        '<button type="button" class="btn sm" data-ai-copy>' + 'Αντιγραφή μηνύματος</button>' +
        (document.querySelector('[data-ai-decision]') ? ' <button type="button" class="btn sm primary" data-ai-pick="' + esc(r.decision) + '">Επιλογή «' + esc(r.label) + '»</button>' : '') + '</div>';
      return h;
    },
    stock: function (r) {
      var A = { transfer: '⇄ Ενδοδιακίνηση', count: '☐ Καταμέτρηση', reorder: '🛒 Παραγγελία', watch: '👁 Παρακολούθηση' };
      return md(r.summary) + (r.items.length ? '<table class="tbl compact ai-tbl"><thead><tr><th>Ενέργεια</th><th>Είδος / θέση</th><th class="r">Ποσ.</th><th>Γιατί</th></tr></thead><tbody>' +
        r.items.map(function (i) { return '<tr><td class="nw">' + (A[i.action] || esc(i.action)) + '</td><td class="mono">' + esc(i.code) + '</td><td class="r">' + (i.qty ? esc(i.qty) : '—') + '</td><td>' + esc(i.reason) + '</td></tr>'; }).join('') +
        '</tbody></table>' : '');
    },
    daily: function (r) { return md(r.text) + '<small class="muted">Σύνοψη ' + esc(r.day) + ' · αποθηκεύτηκε</small>'; },
    flags: function (r) { setTimeout(function () { location.reload(); }, 900); return '<p class="ai-ok">✓ Αναλύθηκαν ' + r.done + ' παραγγελίες· ανανέωση…</p>'; },
    batch: function (r) {
      window.AI.batchRun = { run: r.run, findocs: r.findocs.slice() };
      var n = 0, boxes = document.querySelectorAll('input[type=checkbox][data-findoc], input[type=checkbox][name="findocs[]"], input[type=checkbox][name="ids[]"]');
      boxes.forEach(function (b) { var v = +(b.dataset.findoc || b.value); var on = r.findocs.indexOf(v) >= 0; if (b.checked !== on) { b.checked = on; b.dispatchEvent(new Event('change', { bubbles: true })); } if (on) { n++; } });
      return md(r.reason) + '<p><b>' + n + '</b> από ' + r.findocs.length + ' προτεινόμενες τσεκαρίστηκαν στη λίστα' + (n < r.findocs.length ? ' (οι υπόλοιπες δεν φαίνονται με τα τρέχοντα φίλτρα)' : '') + '. Ελέγξτε και πατήστε «Δημιουργία picking».</p>';
    },
    payload: function (r, btn) {
      var h = md(r.note) + (r.rules.length ? '<table class="tbl compact ai-tbl"><thead><tr><th>Διαδρομή</th><th>Τιμή</th><th>Συνθήκη</th></tr></thead><tbody>' +
        r.rules.map(function (x) { return '<tr><td class="mono">' + esc(x.path) + '</td><td class="mono">' + esc(x.value) + '</td><td class="mono">' + (x.if_var ? esc(x.if_var + ' ' + x.if_op + ' ' + x.if_val) : '—') + '</td></tr>'; }).join('') + '</tbody></table>' : '');
      if (r.rules.length) { h += '<button type="button" class="btn sm primary" data-ai-apply-rules>Προσθήκη ' + r.rules.length + ' κανόνων στη λίστα</button> <small class="muted">Δεν αποθηκεύονται μέχρι να πατήσετε Αποθήκευση.</small>'; }
      if (btn) { btn._rules = r.rules; }
      return h;
    },
  };
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ai-run]');
    if (b) {
      e.preventDefault();
      if (b.dataset.aiConfirm && !confirm(b.dataset.aiConfirm)) { return; }
      var out = (b.dataset.aiOut ? document.querySelector(b.dataset.aiOut) : null) || b.parentNode.querySelector('[data-ai-result]'), kind = b.dataset.aiKind || 'text';
      var data = {};
      (b.dataset.aiFields || '').split(',').filter(Boolean).forEach(function (sel) { var el = document.querySelector(sel); if (el) { data[el.name || el.dataset.name] = el.value; } });
      Object.keys(b.dataset).forEach(function (k) { if (k.indexOf('aiParam') === 0) { data[k.slice(7).toLowerCase()] = b.dataset[k]; } });
      if (out) { out.hidden = false; out.className = 'ai-result'; out.innerHTML = '<span class="ai-dots"><i></i><i></i><i></i></span> Το AI σκέφτεται…'; }
      b.disabled = true;
      post(b.dataset.aiRun, data).then(function (r) {
        b.disabled = false;
        if (!out) { if (!r.ok) { alert(r.error); } return; }
        out.innerHTML = r.ok ? R[kind](r, b) + (kind === 'flags' ? '' : fbBar(r.run)) : '<span class="ai-errt">' + esc(r.error) + '</span>';
        out.classList.toggle('err', !r.ok); out._src = b;
        if (r.ok && r.run) { out.dataset.aiRunId = r.run; } else { delete out.dataset.aiRunId; }
      });
      return;
    }
    var c = e.target.closest('[data-ai-copy]');
    if (c) { var pre = c.parentNode.querySelector('pre'), s = c.parentNode.querySelector('b'); navigator.clipboard && navigator.clipboard.writeText((s ? s.textContent + '\n\n' : '') + pre.textContent); c.textContent = '✓ Αντιγράφηκε'; accept(runOf(c), 'copy'); }
    var p = e.target.closest('[data-ai-pick]');
    if (p) { var r = document.querySelector('[data-ai-decision][value="' + p.dataset.aiPick + '"]'); if (r) { r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); r.scrollIntoView({ block: 'center' }); accept(runOf(p), 'decision', p.dataset.aiPick); } }
    var a = e.target.closest('[data-ai-apply-rules]');
    if (a) {
      var res = a.closest('.ai-result'), src = res && res._src;
      if (src && src._rules && window.apAddRules) { window.apAddRules(src.dataset.aiParamCall, src._rules); a.textContent = '✓ Προστέθηκαν'; a.disabled = true; accept(runOf(a), 'apply', src._rules.length); }
    }
  });
})();
