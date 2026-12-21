<script>
/* Menu builder: δέντρο με drag & drop (ποντίκι, αφή από τη λαβή, πληκτρολόγιο), αναίρεση, ζωντανή προεπισκόπηση. */
(function () {
  'use strict';
  var B = window.MB, CAT = B.catalog, IC = B.icons;
  var tok = (document.querySelector('meta[name=csrf]') || {}).content || '';
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function ic(n) { return IC[n] || IC.box || ''; }
  function uid() { return 'n' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6); }
  function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  function reid(n) { n = clone(n); (function w(x) { x.id = uid(); if (x.t === 'group') { x.items.forEach(w); } })(n); return n; }

  var S = { name: B.name, side: B.side, foot: B.foot, opts: B.opts };
  var saved = JSON.stringify(S), hist = [], fut = [], lastKey = '', lastT = 0;
  var sel = null, tab = 'side', collapsed = {}, dragEnd = 0, D = null;
  function justDragged() { return Date.now() - dragEnd < 400; }
  var nameIn = $('[data-mb-name]'), root = $('[data-mb-root]'), wrap = $('[data-mb-treewrap]');

  // ------------------------------------------------------------ δομή
  function list() { return tab === 'side' ? S.side : (S.foot || []); }
  function find(id, arr, depth, parent) {
    arr = arr || list(); depth = depth || 0;
    for (var i = 0; i < arr.length; i++) {
      var n = arr[i];
      if (n.id === id) { return { node: n, arr: arr, i: i, depth: depth, parent: parent || null }; }
      if (n.t === 'group') { var r = find(id, n.items, depth + 1, n); if (r) { return r; } }
    }
    return null;
  }
  function walk(arr, fn) { arr.forEach(function (n) { fn(n); if (n.t === 'group') { walk(n.items, fn); } }); }
  function usedKeys(arr) { var o = {}; walk(arr || list(), function (n) { if (n.t === 'item' && !o[n.key]) { o[n.key] = n.id; } }); return o; }
  function groupDepth(n) { if (n.t !== 'group') { return 0; } var m = 0; n.items.forEach(function (c) { m = Math.max(m, groupDepth(c)); }); return 1 + m; }
  function contains(n, id) { return n.id === id || (n.t === 'group' && n.items.some(function (c) { return contains(c, id); })); }
  function countIn(n) { var c = 0; walk(n.items, function (x) { if (x.t === 'item' || x.t === 'link') { c++; } }); return c; }
  function stats(arr) { var s = { items: 0, groups: 0, links: 0 }; walk(arr, function (n) { if (n.t === 'item') { s.items++; } else if (n.t === 'group') { s.groups++; } else if (n.t === 'link') { s.links++; } }); return s; }
  function label(n) {
    if (n.t === 'item') { return n.label || (CAT[n.key] ? CAT[n.key].label : n.key); }
    if (n.t === 'group') { return n.label || 'Ομάδα'; }
    if (n.t === 'link') { return n.label || n.href; }
    return 'Διαχωριστικό';
  }
  function iconOf(n) {
    if (n.t === 'item') { return n.icon || (CAT[n.key] ? CAT[n.key].icon : 'box'); }
    if (n.t === 'link') { return n.icon || 'link'; }
    if (n.t === 'group') { return n.icon || 'menu'; }
    return 'columns';
  }
  function hrefOk(h) { h = String(h || '').trim(); return /^\/(?!\/)\S*$/.test(h) || /^https?:\/\/[^\/\s]+\S*$/i.test(h) || /^(mailto|tel):\S+$/i.test(h); }
  function shortUrl(h) { return String(h || '').replace(/^https?:\/\//i, '').slice(0, 28); }
  function makeNode(ref) {
    if (ref === 'new:group') { return { t: 'group', id: uid(), label: 'Νέα ομάδα', icon: null, closed: false, items: [] }; }
    if (ref === 'new:link') { return { t: 'link', id: uid(), label: 'Νέος σύνδεσμος', href: '', icon: 'link', blank: true }; }
    if (ref === 'new:sep') { return { t: 'sep', id: uid() }; }
    return { t: 'item', id: uid(), key: ref.slice(4), label: null, icon: null, count: true };
  }

  // ------------------------------------------------------------ ιστορικό (αναίρεση / επανάληψη)
  function commit(fn, key, keepInsp) {
    var now = Date.now();
    if (!(key && key === lastKey && now - lastT < 1500)) { hist.push(JSON.stringify(S)); if (hist.length > 200) { hist.shift(); } }
    lastKey = key || ''; lastT = now; fut = [];
    fn();
    render(keepInsp);
  }
  function undo() { if (!hist.length) { return; } fut.push(JSON.stringify(S)); S = JSON.parse(hist.pop()); lastKey = ''; afterLoad(); }
  function redo() { if (!fut.length) { return; } hist.push(JSON.stringify(S)); S = JSON.parse(fut.pop()); lastKey = ''; afterLoad(); }
  function afterLoad() { nameIn.value = S.name; if (sel && !find(sel)) { sel = null; } render(); }
  function ensureFoot() { if (S.foot === null) { S.foot = B.defaultFoot.slice(0, 4).map(reid); } }

  // ------------------------------------------------------------ απόδοση
  function nodeHtml(n, depth) {
    var g = n.t === 'group', col = !!collapsed[n.id], cat = n.t === 'item' ? CAT[n.key] : null, meta = '';
    if (n.t === 'item' && !cat) { meta += '<span class="mb-tag bad">δεν υπάρχει πια</span>'; }
    else if (cat && !cat.moduleOn) { meta += '<span class="mb-tag warn" title="Το module είναι ανενεργό: η σελίδα δεν εμφανίζεται">' + esc(cat.moduleName) + ' · ανενεργό</span>'; }
    if (n.t === 'item' && n.label && cat) { meta += '<span class="mb-tag" title="Αρχική ετικέτα: ' + esc(cat.label) + '">μετονομασία</span>'; }
    if (n.t === 'item' && n.count === false && cat && cat.count) { meta += '<span class="mb-tag" title="Χωρίς μετρητή">χωρίς #</span>'; }
    if (n.t === 'link') { meta += hrefOk(n.href) ? '<span class="mb-tag info">' + (n.blank ? '↗ ' : '') + esc(shortUrl(n.href)) + '</span>' : '<span class="mb-tag bad">χωρίς διεύθυνση</span>'; }
    if (g) { meta += '<span class="mb-tag">' + countIn(n) + '</span>' + (n.closed ? '<span class="mb-tag" title="Αρχικά κλειστή">κλειστή</span>' : ''); }
    var row = '<div class="mb-row' + (sel === n.id ? ' sel' : '') + (n.t === 'sep' ? ' mb-seprow' : '') + (g ? ' mb-grp d' + depth : '') + '" data-row="' + esc(n.id) + '" role="treeitem" tabindex="' + (sel === n.id ? '0' : '-1') + '" aria-selected="' + (sel === n.id) + '" aria-level="' + (depth + 1) + '"' + (g ? ' aria-expanded="' + !col + '"' : '') + '>'
      + '<span class="mb-h" data-drag title="Σύρετε για μετακίνηση" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>'
      + (g ? '<button type="button" class="mb-tog" data-tog tabindex="-1" aria-label="Ανάπτυξη / σύμπτυξη">' + ic('chevron') + '</button>' : '<span class="mb-tog-sp"></span>')
      + (n.t === 'sep' ? '<span class="mb-sepline"></span>' : '<span class="mb-ic">' + ic(iconOf(n)) + '</span><span class="mb-lbl">' + esc(label(n)) + '</span>')
      + '<span class="mb-meta">' + meta + '</span>'
      + '<span class="mb-acts">'
      + (g && depth + 1 < B.maxDepth ? '<button type="button" data-act="sub" title="Νέα υπο-ομάδα μέσα" tabindex="-1">' + ic('plus') + '</button>' : '')
      + '<button type="button" data-act="dup" title="Διπλότυπο (Ctrl+D)" tabindex="-1">' + ic('copy') + '</button>'
      + '<button type="button" data-act="del" title="Αφαίρεση (Delete)" tabindex="-1">' + ic('trash') + '</button></span></div>';
    if (!g) { return '<li class="mb-node" data-node="' + esc(n.id) + '" role="none">' + row + '</li>'; }
    return '<li class="mb-node is-g' + (col ? ' col' : '') + '" data-node="' + esc(n.id) + '" role="none">' + row
      + '<ul class="mb-tree" data-list="' + esc(n.id) + '" role="group">' + (n.items.length ? n.items.map(function (x) { return nodeHtml(x, depth + 1); }).join('') : '<li class="mb-empty sm" data-empty="' + esc(n.id) + '">Σύρετε εδώ σελίδες</li>') + '</ul></li>';
  }
  function renderTree() {
    if (tab === 'foot' && S.foot === null) { root.innerHTML = ''; return; }
    var L = list();
    root.innerHTML = L.length ? L.map(function (n) { return nodeHtml(n, 0); }).join('')
      : '<li class="mb-empty">' + (tab === 'side' ? ic('menu') + '<b>Το μενού είναι άδειο</b><span>Σύρετε σελίδες από αριστερά ή διαλέξτε «Από το μενού της εφαρμογής».</span>' : ic('phone') + '<b>Κενό footer</b><span>Σύρετε έως ' + B.maxFoot + ' σελίδες ή συνδέσμους.</span>') + '</li>';
  }
  function pal(ref, icn, lbl, sub, used, off) {
    return '<div class="mb-pal-item' + (used ? ' used' : '') + (off ? ' off' : '') + '" data-pal="' + esc(ref) + '" tabindex="0" role="button" title="' + (used ? 'Ήδη στο μενού: κλικ για να το βρείτε, σύρετε για μετακίνηση' : 'Κλικ ή σύρετε για προσθήκη') + '">'
      + '<span class="mb-h sm" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span><span class="mb-ic">' + ic(icn) + '</span><span class="mb-pal-t"><b>' + esc(lbl) + '</b><small>' + esc(sub || '') + '</small></span>'
      + (used ? '<span class="mb-used" title="Στο μενού">' + ic('check') + '</span>' : '<span class="mb-add">' + ic('plus') + '</span>') + '</div>';
  }
  function renderPal() {
    var q = norm($('[data-mb-search]').value), used = usedKeys(), foot = tab === 'foot', h = '';
    if (!q) {
      h += '<div class="mb-pal-sec"><h5>Δομή</h5>'
        + (foot ? '' : pal('new:group', 'menu', 'Ομάδα', 'Τίτλος με στοιχεία από κάτω· μπαίνει και μέσα σε άλλη'))
        + pal('new:link', 'link', 'Σύνδεσμος', 'Σελίδα με φίλτρα, εξωτερικό site, email')
        + (foot ? '' : pal('new:sep', 'columns', 'Διαχωριστικό', 'Γραμμή ανάμεσα σε στοιχεία')) + '</div>';
    }
    var areas = {}, order = [];
    Object.keys(CAT).forEach(function (k) {
      var c = CAT[k];
      if (q && norm(c.label + ' ' + c.area + ' ' + (c.moduleName || '') + ' ' + c.href + ' ' + k).indexOf(q) < 0) { return; }
      if (!areas[c.area]) { areas[c.area] = []; order.push(c.area); }
      areas[c.area].push(k);
    });
    order.forEach(function (a) {
      var n = areas[a].filter(function (k) { return used[k]; }).length;
      h += '<div class="mb-pal-sec"><h5>' + esc(a) + ' <span>' + n + '/' + areas[a].length + '</span></h5>' + areas[a].map(function (k) {
        var c = CAT[k], off = !!(c.moduleName && !c.moduleOn);
        return pal('key:' + k, c.icon, c.label, off ? c.moduleName + ' · ανενεργό module' : c.href, used[k], off);
      }).join('') + '</div>';
    });
    $('[data-mb-palette]').innerHTML = h || '<p class="muted mb-pad">Καμία σελίδα για «' + esc($('[data-mb-search]').value) + '».</p>';
  }
  function field(lbl, input, help, err) {
    return '<label class="f mb-f' + (err ? ' err' : '') + '"><span>' + lbl + '</span>' + input + (err ? '<small class="mb-err">' + esc(err) + '</small>' : (help ? '<small class="muted">' + esc(help) + '</small>' : '')) + '</label>';
  }
  function check(k, on, lbl, help) {
    return '<label class="mb-sw"><input type="checkbox" data-c="' + k + '"' + (on ? ' checked' : '') + '><span class="mb-sw-ui"></span><span><b>' + esc(lbl) + '</b>' + (help ? '<small class="muted">' + esc(help) + '</small>' : '') + '</span></label>';
  }
  function iconField(n, def) {
    var cur = n.icon || def;
    return '<div class="f mb-f"><span>Εικονίδιο</span><div class="mb-icf"><button type="button" class="btn sm" data-ins="icons">' + (cur ? ic(cur) : '') + ' ' + (n.icon ? esc(n.icon) : 'Προεπιλογή') + '</button>'
      + (n.icon ? '<button type="button" class="btn sm ghost" data-ins="icon-reset" title="Επαναφορά">' + ic('undo') + '</button>' : '') + '</div>'
      + '<div class="mb-icons" data-icons hidden><input class="input sm" type="search" placeholder="Αναζήτηση εικονιδίου…" data-icq><div class="mb-icgrid">'
      + Object.keys(IC).map(function (k) { return '<button type="button" data-icon="' + k + '" title="' + k + '"' + (k === n.icon ? ' class="on"' : '') + '>' + IC[k] + '</button>'; }).join('') + '</div></div></div>';
  }
  function typeName(n, depth) {
    if (n.t === 'group') { return depth ? 'Υπο-ομάδα' : 'Ομάδα'; }
    return { item: 'Σελίδα', link: 'Σύνδεσμος', sep: 'Διαχωριστικό' }[n.t];
  }
  function renderInsp() {
    var box = $('[data-mb-insp]'), f = sel ? find(sel) : null, h;
    if (!f) {
      var st = stats(S.side), missing = Object.keys(CAT).filter(function (k) { return !usedKeys(S.side)[k] && CAT[k].moduleOn; });
      h = '<div class="card-h">' + ic('sliders') + ' Ρυθμίσεις μενού</div><div class="mb-insp-b">'
        + '<div class="mb-stats"><span><b>' + st.items + '</b> σελίδες</span><span><b>' + st.groups + '</b> ομάδες</span><span><b>' + st.links + '</b> σύνδεσμοι</span><span><b>' + (S.foot === null ? 'αυτόματο' : S.foot.length) + '</b> footer</span></div>'
        + check('auto', S.opts.auto !== false, 'Νέες σελίδες αυτόματα', 'Σελίδες που θα έρθουν αργότερα (π.χ. νέο module) μπαίνουν στο τέλος της ομάδας της περιοχής τους. Όσες αφαιρέσατε εσείς δεν ξαναμπαίνουν.')
        + (missing.length ? '<div class="mb-missing"><span>' + ic('info') + ' Δεν είναι στο μενού (' + missing.length + '): ' + missing.slice(0, 8).map(function (k) { return esc(CAT[k].label); }).join(', ') + (missing.length > 8 ? '…' : '') + '</span><button type="button" class="btn sm" data-ins="addall">' + ic('plus') + ' Προσθήκη</button></div>' : '<p class="mb-ok">' + ic('check') + ' Όλες οι σελίδες είναι στο μενού.</p>')
        + '<p class="muted mb-small">Επιλέξτε ένα στοιχείο για να αλλάξετε ετικέτα, εικονίδιο και επιλογές. Διπλό κλικ για μετονομασία.</p></div>';
      box.innerHTML = h;
      return;
    }
    var n = f.node;
    h = '<div class="card-h"><span class="mb-ic">' + ic(iconOf(n)) + '</span> ' + typeName(n, f.depth) + '<div class="grow"></div><button type="button" class="btn sm ghost" data-ins="close" aria-label="Κλείσιμο" title="Κλείσιμο (Esc)">' + ic('x') + '</button></div><div class="mb-insp-b">';
    if (n.t === 'item') {
      var c = CAT[n.key] || { label: n.key, href: '?', icon: 'box', perm: '', count: false };
      h += field('Ετικέτα', '<input class="input" data-f="label" maxlength="60" value="' + esc(n.label || '') + '" placeholder="' + esc(c.label) + '">', 'Κενό = «' + c.label + '»');
      h += iconField(n, c.icon);
      if (c.count) { h += check('count', n.count !== false, 'Μετρητής', 'Ο αριθμός δίπλα στη σελίδα, π.χ. ανοιχτές παραγγελίες.'); }
      h += '<dl class="mb-dl"><dt>Σελίδα</dt><dd><code>' + esc(c.href) + '</code></dd><dt>Δικαίωμα</dt><dd>' + (c.perm ? '<code>' + esc(c.perm) + '</code>' : 'όλοι') + '</dd>'
        + (c.moduleName ? '<dt>Module</dt><dd>' + esc(c.moduleName) + (c.moduleOn ? '' : ' <span class="mb-tag warn">ανενεργό</span>') + '</dd>' : '') + '</dl>'
        + '<p class="muted mb-small">' + ic('shield') + ' Το μενού δεν δίνει δικαιώματα: όποιος δεν έχει το δικαίωμα δεν βλέπει τη σελίδα.</p>';
    } else if (n.t === 'group') {
      h += field('Τίτλος', '<input class="input" data-f="label" maxlength="60" value="' + esc(n.label) + '">', f.depth ? 'Υπο-ομάδα: φαίνεται σαν στοιχείο με βελάκι.' : 'Κύρια ομάδα: μικρός τίτλος με κεφαλαία.');
      h += iconField(n, f.depth ? 'menu' : null);
      h += check('closed', !!n.closed, 'Αρχικά κλειστή', 'Ο χρήστης την ανοίγει με κλικ και η εφαρμογή θυμάται την επιλογή του. Ανοίγει μόνη της όταν περιέχει τη σελίδα που είναι ανοιχτή.');
      h += '<div class="mb-insp-acts"><button type="button" class="btn sm" data-ins="ungroup" title="Τα στοιχεία της μένουν στη θέση της">' + ic('columns') + ' Κατάργηση ομάδας</button>'
        + (f.depth + 1 < B.maxDepth ? '<button type="button" class="btn sm" data-ins="sub">' + ic('plus') + ' Υπο-ομάδα</button>' : '') + '</div>';
    } else if (n.t === 'link') {
      h += field('Ετικέτα', '<input class="input" data-f="label" maxlength="60" value="' + esc(n.label) + '">');
      h += field('Διεύθυνση', '<input class="input" data-f="href" maxlength="500" value="' + esc(n.href) + '" placeholder="/orders?q=…  ή  https://…" spellcheck="false" autocomplete="off">', 'Σελίδα της εφαρμογής (με φίλτρα), https://, mailto: ή tel:', n.href && !hrefOk(n.href) ? 'Μη έγκυρη διεύθυνση' : '');
      h += iconField(n, 'link');
      h += check('blank', !!n.blank, 'Άνοιγμα σε νέα καρτέλα');
    } else {
      h += '<p class="muted">Γραμμή που χωρίζει τα στοιχεία. Κρύβεται μόνη της όταν δεν έχει κάτι ορατό από πάνω ή από κάτω.</p>';
    }
    h += '<div class="mb-insp-acts"><button type="button" class="btn sm" data-ins="dup">' + ic('copy') + ' Διπλότυπο</button><button type="button" class="btn sm danger" data-ins="del">' + ic('trash') + ' Αφαίρεση</button></div></div>';
    box.innerHTML = h;
  }
  function renderFootMode() {
    var box = $('[data-mb-footmode]');
    box.hidden = tab !== 'foot';
    if (tab !== 'foot') { return; }
    box.innerHTML = S.foot === null
      ? '<div class="mb-fm">' + ic('zap') + '<div><b>Αυτόματο footer</b><small class="muted">Η κάτω μπάρα στο κινητό / τερματικό δείχνει τις 3 πρώτες σελίδες που επιτρέπονται στον χρήστη από: Picking, Απογραφή, Ελλείψεις, Παραλαβή, Εκτέλεση, Παραγγελίες, Αρχική.</small></div><button type="button" class="btn primary sm" data-foot="custom">' + ic('edit') + ' Προσαρμογή</button></div>'
      : '<div class="mb-fm">' + ic('phone') + '<div><b>Δικό σας footer</b><small class="muted">Έως ' + B.maxFoot + ' στοιχεία. Στο κινητό / τερματικό η κάτω μπάρα δείχνει τα 4 πρώτα και «Άλλα».</small>'
        + '<label class="mb-chk"><input type="checkbox" data-c="foot_desktop"' + (S.opts.foot_desktop !== false ? ' checked' : '') + '> Και στον υπολογιστή, ως εικονίδια στο κάτω μέρος της πλαϊνής μπάρας</label></div>'
        + '<button type="button" class="btn sm" data-foot="auto">' + ic('undo') + ' Αυτόματο</button></div>';
  }
  function renderStatus() {
    var dirty = JSON.stringify(S) !== saved, st = $('[data-mb-status]');
    st.className = 'mb-status ' + (dirty ? 'warn' : 'ok');
    st.innerHTML = dirty ? ic('edit') + ' Μη αποθηκευμένες αλλαγές' : ic('check') + ' Αποθηκευμένο';
    $('[data-mb-undo]').disabled = !hist.length;
    $('[data-mb-redo]').disabled = !fut.length;
    $('[data-mb-cnt="side"]').textContent = stats(S.side).items + stats(S.side).links;
    $('[data-mb-cnt="foot"]').textContent = S.foot === null ? 'αυτόματο' : S.foot.length + '/' + B.maxFoot;
    $$('[data-mb-reset],[data-mb-addall],[data-mb-sort]').forEach(function (b) { b.hidden = tab === 'foot' && b.hasAttribute('data-mb-addall'); });
  }
  function render(keepInsp) {
    renderTree(); renderPal(); renderFootMode(); renderStatus();
    if (!keepInsp) { renderInsp(); }
    preview();
  }

  // ------------------------------------------------------------ επιλογή, ενέργειες
  function select(id, focus) {
    sel = id; renderTree(); renderInsp(); preview();
    var r = id && root.querySelector('[data-row="' + CSS.escape(id) + '"]');
    if (r) { if (focus !== false) { r.focus({ preventScroll: true }); } r.scrollIntoView({ block: 'nearest' }); }
  }
  function flashRow(id) { var r = root.querySelector('[data-row="' + CSS.escape(id) + '"]'); if (r) { r.classList.remove('flash'); void r.offsetWidth; r.classList.add('flash'); } }
  function focusLabel() { setTimeout(function () { var i = $('[data-mb-insp] [data-f="label"]'); if (i) { i.focus(); i.select(); } }, 0); }
  function insertNear(n) {
    var f = sel ? find(sel) : null;
    if (f && f.node.t === 'group' && f.depth + 1 + groupDepth(n) <= B.maxDepth) { f.node.items.push(n); collapsed[f.node.id] = false; return; }
    if (f && f.depth + groupDepth(n) <= B.maxDepth) { f.arr.splice(f.i + 1, 0, n); return; }
    list().push(n);
  }
  function addRef(ref) {
    if (ref.indexOf('key:') === 0) { var ex = usedKeys()[ref.slice(4)]; if (ex) { select(ex); flashRow(ex); return; } }
    if (tab === 'foot') {
      if (S.foot === null) { commit(ensureFoot); }
      if (S.foot.length >= B.maxFoot) { toast('Το footer έχει έως ' + B.maxFoot + ' στοιχεία.', 'warn'); return; }
    }
    var n = makeNode(ref);
    commit(function () { insertNear(n); });
    select(n.id); flashRow(n.id);
    if (n.t === 'link' || n.t === 'group') { focusLabel(); }
  }
  function remove(id) {
    var f = find(id); if (!f) { return; }
    var n = f.node;
    commit(function () { f.arr.splice(f.i, 1); });
    if (sel && !find(sel)) { sel = null; }
    render();
    toast('Αφαιρέθηκε «' + label(n) + '»' + (n.t === 'group' && n.items.length ? ' με ' + countIn(n) + ' στοιχεία' : ''), '', 'Αναίρεση', undo);
  }
  function dup(id) {
    var f = find(id); if (!f) { return; }
    var c = reid(f.node);
    if (c.t === 'group' || c.t === 'link') { c.label = label(f.node) + ' (αντίγραφο)'; }
    if (tab === 'foot' && S.foot.length >= B.maxFoot) { toast('Το footer έχει έως ' + B.maxFoot + ' στοιχεία.', 'warn'); return; }
    commit(function () { f.arr.splice(f.i + 1, 0, c); });
    select(c.id);
  }
  function addSub(id) {
    var f = find(id); if (!f || f.node.t !== 'group' || f.depth + 1 >= B.maxDepth) { return; }
    var g = makeNode('new:group'); g.label = 'Υπο-ομάδα'; g.icon = 'menu';
    commit(function () { f.node.items.push(g); collapsed[f.node.id] = false; });
    select(g.id); focusLabel();
  }
  function ungroup(id) {
    var f = find(id); if (!f || f.node.t !== 'group') { return; }
    var kids = f.node.items, d = f.depth, over = kids.some(function (k) { return d + groupDepth(k) > B.maxDepth; });
    if (over) { toast('Δεν χωράει: πολλά επίπεδα ομάδων.', 'warn'); return; }
    commit(function () { Array.prototype.splice.apply(f.arr, [f.i, 1].concat(kids)); });
    sel = kids[0] ? kids[0].id : null; render();
  }
  function move(id, dir) {   // dir: -1 πάνω, +1 κάτω
    var f = find(id); if (!f) { return; }
    commit(function () {
      var j = f.i + dir;
      if (j >= 0 && j < f.arr.length) { var t = f.arr[j]; f.arr[j] = f.node; f.arr[f.i] = t; return; }
      if (!f.parent) { return; }   // στην άκρη της ομάδας: βγαίνει πάνω / κάτω από την ομάδα
      var p = find(f.parent.id); f.arr.splice(f.i, 1); p.arr.splice(p.i + (dir > 0 ? 1 : 0), 0, f.node);
    });
    select(id);
  }
  function indent(id) {
    var f = find(id); if (!f || f.i === 0) { return; }
    var prev = f.arr[f.i - 1];
    if (prev.t !== 'group' || f.depth + 1 + groupDepth(f.node) > B.maxDepth) { toast(prev.t !== 'group' ? 'Από πάνω πρέπει να υπάρχει ομάδα.' : 'Έως ' + B.maxDepth + ' επίπεδα ομάδων.', 'warn'); return; }
    commit(function () { f.arr.splice(f.i, 1); prev.items.push(f.node); collapsed[prev.id] = false; });
    select(id);
  }
  function outdent(id) {
    var f = find(id); if (!f || !f.parent) { return; }
    commit(function () { var p = find(f.parent.id); f.arr.splice(f.i, 1); p.arr.splice(p.i + 1, 0, f.node); });
    select(id);
  }
  function addMissing() {
    var used = usedKeys(S.side), add = Object.keys(CAT).filter(function (k) { return !used[k] && CAT[k].moduleOn; });
    if (!add.length) { toast('Όλες οι σελίδες είναι ήδη στο μενού.'); return; }
    commit(function () {
      add.forEach(function (k) {
        var n = makeNode('key:' + k), a = CAT[k].area, g = null;
        S.side.forEach(function (x) { if (!g && x.t === 'group' && x.label === a) { g = x; } });
        (g ? g.items : S.side).push(n);
      });
    });
    toast('Προστέθηκαν ' + add.length + ' σελίδες.', '', 'Αναίρεση', undo);
  }
  function sortAlpha() {
    commit(function () {
      (function w(arr) {
        var i = 0;
        while (i < arr.length) {
          if (arr[i].t !== 'item' && arr[i].t !== 'link') { if (arr[i].t === 'group') { w(arr[i].items); } i++; continue; }
          var j = i; while (j < arr.length && (arr[j].t === 'item' || arr[j].t === 'link')) { j++; }
          var run = arr.slice(i, j).sort(function (a, b) { return label(a).localeCompare(label(b), 'el'); });
          Array.prototype.splice.apply(arr, [i, j - i].concat(run)); i = j;
        }
      })(list());
    });
  }

  // ------------------------------------------------------------ drag & drop
  var ind = document.createElement('div'); ind.className = 'mb-ind'; ind.hidden = true; document.body.appendChild(ind);
  function visRows() { return $$('.mb-row', root).filter(function (r) { return r.offsetParent !== null; }); }
  function dest(t) {
    if (t.root) { return { arr: list(), index: list().length, depth: 0, group: null }; }
    if (t.into) { var g = find(t.into); return { arr: g.node.items, index: g.node.items.length, depth: g.depth + 1, group: g.node }; }
    var f = find(t.id);
    if (t.pos === 'into') { return { arr: f.node.items, index: f.node.items.length, depth: f.depth + 1, group: f.node }; }
    if (t.pos === 'first') { return { arr: f.node.items, index: 0, depth: f.depth + 1, group: f.node }; }
    return { arr: f.arr, index: f.i + (t.pos === 'after' ? 1 : 0), depth: f.depth, group: f.parent };
  }
  function check_(t) {
    var n = D.node, dd = dest(t);
    if (D.id) {
      if (t.id === D.id || t.into === D.id) { return null; }
      if (dd.group && contains(n, dd.group.id)) { return { bad: true, el: t.el, why: 'Μια ομάδα δεν μπαίνει μέσα στον εαυτό της.' }; }
    }
    if (tab === 'foot' && (n.t === 'group' || n.t === 'sep')) { return { bad: true, el: t.el, why: 'Το footer έχει μόνο σελίδες και συνδέσμους.' }; }
    if (dd.depth + groupDepth(n) > B.maxDepth) { return { bad: true, el: t.el, why: 'Έως ' + B.maxDepth + ' επίπεδα ομάδων.' }; }
    if (tab === 'foot' && !D.id && S.foot && S.foot.length >= B.maxFoot) { return { bad: true, el: t.el, why: 'Το footer έχει έως ' + B.maxFoot + ' στοιχεία.' }; }
    return t;
  }
  function hitTest(x, y) {
    var el = document.elementFromPoint(x, y); if (!el) { return null; }
    if (el.closest('[data-mb-pal]')) { return D.id ? { del: true, el: $('[data-mb-pal]') } : null; }
    if (tab === 'foot' && S.foot === null) { return null; }
    var empty = el.closest('[data-empty]'); if (empty) { return check_({ into: empty.getAttribute('data-empty'), el: empty }); }
    var row = el.closest('.mb-row');
    if (row && root.contains(row)) {
      var id = row.getAttribute('data-row'), f = find(id), r = row.getBoundingClientRect(), k = (y - r.top) / r.height, pos;
      if (f.node.t === 'group') {
        var open = !collapsed[id] && f.node.items.length;
        pos = k < 0.3 ? 'before' : (k > 0.7 ? (open ? 'first' : (collapsed[id] ? 'after' : 'into')) : 'into');
      } else { pos = k < 0.5 ? 'before' : 'after'; }
      return check_({ id: id, pos: pos, el: row });
    }
    if (el.closest('[data-mb-treewrap]')) { return check_({ root: true, el: wrap }); }
    return null;
  }
  function showInd(t) {
    $$('.mb-into,.mb-bad').forEach(function (x) { x.classList.remove('mb-into', 'mb-bad'); });
    $('[data-mb-pal]').classList.toggle('mb-del', !!(t && t.del));
    ind.hidden = true;
    if (!t || t.del) { return; }
    if (t.bad) { t.el.classList.add('mb-bad'); return; }
    if (t.into || t.pos === 'into') { t.el.classList.add('mb-into'); return; }
    var r, top, left, width;
    if (t.root) {
      var last = root.lastElementChild; r = (last || wrap).getBoundingClientRect(); top = last ? r.bottom : r.top + 8; left = r.left; width = r.width;
    } else {
      r = t.el.getBoundingClientRect(); left = r.left + (t.pos === 'first' ? 28 : 0); width = r.width - (t.pos === 'first' ? 28 : 0);
      if (t.pos === 'before') { top = r.top; } else if (t.pos === 'first') { top = r.bottom; } else {
        var li = t.el.closest('.mb-node'); top = li.getBoundingClientRect().bottom;
      }
    }
    ind.style.cssText = 'top:' + (top - 1) + 'px;left:' + left + 'px;width:' + width + 'px';
    ind.hidden = false;
  }
  var scrollRaf = 0, lastPt = null;
  function autoScroll() {
    if (!D || !D.active || !lastPt) { scrollRaf = 0; return; }
    var r = wrap.getBoundingClientRect(), y = lastPt.y, dy = 0;
    if (y < r.top + 40 && y > r.top - 60) { dy = -Math.ceil((r.top + 40 - y) / 4); } else if (y > r.bottom - 40 && y < r.bottom + 60) { dy = Math.ceil((y - r.bottom + 40) / 4); }
    if (dy) { wrap.scrollTop += dy; D.target = hitTest(lastPt.x, lastPt.y); showInd(D.target); }
    if (y < 50) { window.scrollBy(0, -10); } else if (y > window.innerHeight - 50) { window.scrollBy(0, 10); }
    scrollRaf = requestAnimationFrame(autoScroll);
  }
  document.addEventListener('pointerdown', function (e) {
    if (e.button !== 0 || D) { return; }
    var p = e.target.closest('[data-pal]'), row = e.target.closest('.mb-row'), handle = e.target.closest('[data-drag]');
    if (row && !root.contains(row)) { row = null; }
    if (!p && !row) { return; }
    if (e.target.closest('button,input,select,a') && !handle) { return; }
    if (e.pointerType !== 'mouse' && !handle && !(p && e.target.closest('.mb-h'))) { return; }   // αφή: μόνο από τη λαβή (αλλιώς κύλιση)
    var src = p ? p.getAttribute('data-pal') : null, id = row ? row.getAttribute('data-row') : null;
    if (src && src.indexOf('key:') === 0 && usedKeys()[src.slice(4)]) { id = usedKeys()[src.slice(4)]; src = null; }   // ήδη στο μενού: μετακίνηση του υπάρχοντος
    if (src === 'new:group' && tab === 'foot') { return; }
    D = { src: src, id: id, x: e.clientX, y: e.clientY, active: false, from: p || row };
    if (handle || p) { e.preventDefault(); }
  });
  document.addEventListener('pointermove', function (e) {
    if (!D) { return; }
    if (!D.active) {
      if (Math.abs(e.clientX - D.x) + Math.abs(e.clientY - D.y) < 6) { return; }
      D.active = true;
      D.node = D.id ? find(D.id).node : makeNode(D.src);
      D.ghost = document.createElement('div'); D.ghost.className = 'mb-ghost';
      D.ghost.innerHTML = '<span class="mb-ic">' + ic(iconOf(D.node)) + '</span><span>' + esc(label(D.node)) + '</span>' + (D.node.t === 'group' ? '<small>' + countIn(D.node) + '</small>' : '');
      document.body.appendChild(D.ghost); document.body.classList.add('mb-dragging');
      var srcRow = D.id && root.querySelector('[data-node="' + CSS.escape(D.id) + '"]'); if (srcRow) { srcRow.classList.add('mb-src'); }
      if (!scrollRaf) { scrollRaf = requestAnimationFrame(autoScroll); }
    }
    e.preventDefault();
    lastPt = { x: e.clientX, y: e.clientY };
    D.ghost.style.transform = 'translate(' + (e.clientX + 14) + 'px,' + (e.clientY + 10) + 'px)';
    D.target = hitTest(e.clientX, e.clientY);
    showInd(D.target);
  }, { passive: false });
  function endDrag(ok) {
    var d = D; D = null; lastPt = null;
    if (!d || !d.active) { return; }
    dragEnd = Date.now();
    d.ghost.remove(); document.body.classList.remove('mb-dragging'); ind.hidden = true;
    $$('.mb-src,.mb-into,.mb-bad').forEach(function (x) { x.classList.remove('mb-src', 'mb-into', 'mb-bad'); });
    $('[data-mb-pal]').classList.remove('mb-del');
    var t = d.target;
    if (!ok || !t) { return; }
    if (t.bad) { if (t.why) { toast(t.why, 'warn'); } return; }
    if (t.del) { remove(d.id); return; }
    var dd = dest(t), mark = { t: '__m' };
    commit(function () {
      dd.arr.splice(dd.index, 0, mark);
      if (d.id) { var f = find(d.id); f.arr.splice(f.i, 1); }
      (function w(arr) { for (var i = 0; i < arr.length; i++) { if (arr[i] === mark) { arr[i] = d.node; return true; } if (arr[i].t === 'group' && w(arr[i].items)) { return true; } } return false; })(list());
      if (dd.group) { collapsed[dd.group.id] = false; }
    });
    select(d.node.id); flashRow(d.node.id);
    if (!d.id && (d.node.t === 'link' || d.node.t === 'group')) { focusLabel(); }
  }
  document.addEventListener('pointerup', function () { if (D) { endDrag(true); } });
  document.addEventListener('pointercancel', function () { if (D) { endDrag(false); } });

  // ------------------------------------------------------------ συμβάντα
  root.addEventListener('click', function (e) {
    if (justDragged()) { return; }
    var row = e.target.closest('.mb-row'); if (!row) { return; }
    var id = row.getAttribute('data-row'), act = e.target.closest('[data-act]');
    if (e.target.closest('[data-tog]')) { collapsed[id] = !collapsed[id]; renderTree(); return; }
    if (act) { ({ del: remove, dup: dup, sub: addSub })[act.getAttribute('data-act')](id); return; }
    select(id);
  });
  root.addEventListener('dblclick', function (e) { var row = e.target.closest('.mb-row'); if (row && !e.target.closest('button')) { select(row.getAttribute('data-row')); focusLabel(); } });
  $('[data-mb-palette]').addEventListener('click', function (e) { if (justDragged()) { return; } var p = e.target.closest('[data-pal]'); if (p) { addRef(p.getAttribute('data-pal')); } });
  $('[data-mb-palette]').addEventListener('keydown', function (e) { var p = e.target.closest('[data-pal]'); if (p && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); addRef(p.getAttribute('data-pal')); } });
  $('[data-mb-search]').addEventListener('input', renderPal);
  $('[data-mb-search]').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); var p = $('[data-mb-palette] [data-pal^="key:"]'); if (p) { addRef(p.getAttribute('data-pal')); } }
    if (e.key === 'Escape') { e.target.value = ''; renderPal(); }
  });
  $$('[data-mb-tab]').forEach(function (b) {
    b.addEventListener('click', function () {
      tab = b.getAttribute('data-mb-tab'); sel = null;
      $$('[data-mb-tab]').forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-selected', x === b ? 'true' : 'false'); });
      render();
    });
  });
  $('[data-mb-footmode]').addEventListener('click', function (e) {
    var b = e.target.closest('[data-foot]'); if (!b) { return; }
    if (b.getAttribute('data-foot') === 'custom') { commit(ensureFoot); } else { commit(function () { S.foot = null; }); sel = null; render(); }
  });
  $('[data-mb-footmode]').addEventListener('change', function (e) {
    if (e.target.matches('[data-c="foot_desktop"]')) { commit(function () { S.opts.foot_desktop = e.target.checked; }); }
  });
  var insp = $('[data-mb-insp]');
  insp.addEventListener('input', function (e) {
    var k = e.target.getAttribute('data-f');
    if (e.target.matches('[data-icq]')) { var q = e.target.value.trim().toLowerCase(); $$('[data-icon]', insp).forEach(function (b) { b.hidden = q !== '' && b.getAttribute('data-icon').indexOf(q) < 0; }); return; }
    if (!k || !sel) { return; }
    var f = find(sel); if (!f) { return; }
    var v = e.target.value;
    commit(function () { f.node[k] = k === 'label' && f.node.t === 'item' ? (v.trim() || null) : v; }, 'f:' + sel + k, true);
    if (k === 'href') { var lab = e.target.closest('.mb-f'), bad = v !== '' && !hrefOk(v); lab.classList.toggle('err', bad); }
  });
  insp.addEventListener('change', function (e) {
    var c = e.target.getAttribute('data-c'); if (!c) { return; }
    if (c === 'auto') { commit(function () { S.opts.auto = e.target.checked; }, '', true); return; }
    var f = sel && find(sel); if (!f) { return; }
    commit(function () { f.node[c] = e.target.checked; }, '', true);
  });
  insp.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ins],[data-icon]'); if (!b) { return; }
    if (b.hasAttribute('data-icon')) { var f0 = find(sel); commit(function () { f0.node.icon = b.getAttribute('data-icon'); }); return; }
    var a = b.getAttribute('data-ins');
    if (a === 'close') { select(null, false); return; }
    if (a === 'addall') { addMissing(); return; }
    if (a === 'icons') { var p = $('[data-icons]', insp); p.hidden = !p.hidden; if (!p.hidden) { $('[data-icq]', p).focus(); } return; }
    if (a === 'icon-reset') { var f1 = find(sel); commit(function () { f1.node.icon = null; }); return; }
    ({ del: remove, dup: dup, sub: addSub, ungroup: ungroup })[a](sel);
  });
  nameIn.addEventListener('input', function () { S.name = nameIn.value; renderStatus(); });
  $('[data-mb-undo]').addEventListener('click', undo);
  $('[data-mb-redo]').addEventListener('click', redo);
  $('[data-mb-save]').addEventListener('click', save);
  $('[data-mb-help]').addEventListener('click', function () { $('[data-mb-helpdlg]').showModal(); });
  $('[data-mb-expand]').addEventListener('click', function () {
    var groups = []; walk(list(), function (n) { if (n.t === 'group') { groups.push(n.id); } });
    var anyCol = groups.some(function (g) { return collapsed[g]; });
    groups.forEach(function (g) { collapsed[g] = !anyCol; }); renderTree();
  });
  function closeMore(b) { var d = b.closest('details'); if (d) { d.open = false; } }
  $('[data-mb-reset]').addEventListener('click', function (e) {
    closeMore(e.target);
    if (!confirm(tab === 'side' ? 'Αντικατάσταση του πλαϊνού μενού με το μενού της εφαρμογής;\n(Υπάρχει αναίρεση.)' : 'Επιστροφή στο αυτόματο footer;')) { return; }
    commit(function () { if (tab === 'side') { S.side = B.defaultSide.map(reid); } else { S.foot = null; } }); sel = null; render();
  });
  $('[data-mb-addall]').addEventListener('click', function (e) { closeMore(e.target); addMissing(); });
  $('[data-mb-sort]').addEventListener('click', function (e) { closeMore(e.target); sortAlpha(); });
  $('[data-mb-clear]').addEventListener('click', function (e) {
    closeMore(e.target);
    if (!confirm('Άδειασμα ' + (tab === 'side' ? 'του πλαϊνού μενού' : 'του footer') + ';\n(Υπάρχει αναίρεση.)')) { return; }
    commit(function () { if (tab === 'side') { S.side = []; } else { S.foot = []; } }); sel = null; render();
  });
  document.addEventListener('click', function (e) { $$('details.mb-more[open]').forEach(function (d) { if (!d.contains(e.target)) { d.open = false; } }); });

  // Πληκτρολόγιο
  document.addEventListener('keydown', function (e) {
    if (D && D.active && e.key === 'Escape') { e.preventDefault(); D.target = null; endDrag(false); return; }
    if (document.querySelector('dialog[open]')) { return; }
    var mod = e.ctrlKey || e.metaKey, k = e.key.toLowerCase();
    if (mod && k === 's') { e.preventDefault(); save(); return; }
    var inField = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName);
    if (inField) {
      if (e.key === 'Escape' && insp.contains(e.target) && sel) { e.preventDefault(); select(sel); }
      else if (e.key === 'Enter' && insp.contains(e.target) && e.target.matches('[data-f]') && sel) { e.preventDefault(); select(sel); }
      return;
    }
    if (mod && k === 'z' && !e.shiftKey) { e.preventDefault(); undo(); return; }
    if (mod && (k === 'y' || (k === 'z' && e.shiftKey))) { e.preventDefault(); redo(); return; }
    if (e.key === '/' && !mod) { e.preventDefault(); $('[data-mb-search]').focus(); return; }
    if (!root.contains(document.activeElement) && document.activeElement !== document.body) { return; }
    var rows = visRows(), cur = sel ? root.querySelector('[data-row="' + CSS.escape(sel) + '"]') : null, i = rows.indexOf(cur);
    if (e.key === 'ArrowDown' && !e.altKey) { e.preventDefault(); var nx = rows[Math.min(rows.length - 1, i + 1)]; if (nx) { select(nx.getAttribute('data-row')); } return; }
    if (e.key === 'ArrowUp' && !e.altKey) { e.preventDefault(); var pv = rows[Math.max(0, i - 1)]; if (pv) { select(pv.getAttribute('data-row')); } return; }
    if (!sel) { return; }
    var f = find(sel); if (!f) { return; }
    if (e.altKey && e.key === 'ArrowUp') { e.preventDefault(); move(sel, -1); }
    else if (e.altKey && e.key === 'ArrowDown') { e.preventDefault(); move(sel, 1); }
    else if (e.altKey && e.key === 'ArrowRight') { e.preventDefault(); indent(sel); }
    else if (e.altKey && e.key === 'ArrowLeft') { e.preventDefault(); outdent(sel); }
    else if (e.key === 'ArrowRight' && f.node.t === 'group') { e.preventDefault(); collapsed[sel] = false; select(sel); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); if (f.node.t === 'group' && !collapsed[sel]) { collapsed[sel] = true; select(sel); } else if (f.parent) { select(f.parent.id); } }
    else if (e.key === 'Delete' || e.key === 'Backspace') { e.preventDefault(); remove(sel); }
    else if (mod && k === 'd') { e.preventDefault(); dup(sel); }
    else if (e.key === 'Enter' || e.key === 'F2') { e.preventDefault(); focusLabel(); }
    else if (e.key === 'Escape') { select(null, false); }
  });
  window.addEventListener('beforeunload', function (e) { if (JSON.stringify(S) !== saved) { e.preventDefault(); e.returnValue = ''; } });

  // ------------------------------------------------------------ προεπισκόπηση
  var pvT = 0, pvSeq = 0, asSel = $('[data-mb-as]');
  function preview() { clearTimeout(pvT); pvT = setTimeout(runPreview, 250); }
  function post(url, data) {
    var body = new URLSearchParams(); Object.keys(data).forEach(function (k) { body.append(k, data[k]); }); body.append('_csrf', tok);
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'X-CSRF-Token': tok }, body: body })
      .then(function (r) { return r.json().then(function (j) { j._status = r.status; return j; }); });
  }
  function runPreview() {
    var seq = ++pvSeq, f = sel ? find(sel) : null;
    post('/m/menus/preview', { data: JSON.stringify(S), as: asSel.value, nav: f && f.node.t === 'item' && tab === 'side' ? f.node.key : '' }).then(function (j) {
      if (seq !== pvSeq || !j.ok) { return; }
      $('[data-mb-prevnav]').innerHTML = j.side || '<p class="mb-prev-empty">Δεν φαίνεται τίποτα.</p>';
      $('[data-mb-prevfoot]').innerHTML = j.foot.length ? j.foot.slice(0, 4).map(function (x) { return '<span class="mb-pf">' + x.icon + '<small>' + esc(x.label) + '</small>' + (x.count ? '<i>' + x.count + '</i>' : '') + '</span>'; }).join('') + '<span class="mb-pf">' + ic('menu') + '<small>Άλλα</small></span>' : '';
      var hid = (j.hidden || []).map(function (k) { return CAT[k] ? CAT[k].label : k; });
      $('[data-mb-prevnote]').textContent = hid.length ? j.label + ': δεν βλέπει ' + hid.join(', ') + ' (δικαιώματα ή ανενεργό module).' : '';
    }).catch(function () {});
  }
  asSel.addEventListener('change', runPreview);
  $('[data-menu-preview]').addEventListener('click', function (e) { var a = e.target.closest('a'); if (a) { e.preventDefault(); } });

  // ------------------------------------------------------------ αποθήκευση, ιστορικό
  function save() {
    var bad = null; walk(S.side.concat(S.foot || []), function (n) { if (!bad && n.t === 'link' && !hrefOk(n.href)) { bad = n; } });
    if (bad) { if (!find(bad.id)) { var other = tab === 'side' ? 'foot' : 'side'; $('[data-mb-tab="' + other + '"]').click(); } toast('Ο σύνδεσμος «' + label(bad) + '» χρειάζεται έγκυρη διεύθυνση.', 'bad'); if (find(bad.id)) { select(bad.id); } return; }
    if (!S.side.length) { toast('Το πλαϊνό μενού είναι άδειο: προσθέστε τουλάχιστον μία σελίδα.', 'bad'); return; }
    var btn = $('[data-mb-save]'); btn.disabled = true;
    S.name = nameIn.value.trim() || 'Νέο μενού';
    post('/m/menus/' + B.id, { data: JSON.stringify(S) }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { toast(j.error || 'Δεν αποθηκεύτηκε.', 'bad'); return; }
      S = { name: j.menu.name, side: j.menu.side, foot: j.menu.foot, opts: { auto: j.menu.opts.auto, foot_desktop: j.menu.opts.foot_desktop } };
      saved = JSON.stringify(S); nameIn.value = S.name; B.versions = j.versions || B.versions;
      if (sel && !find(sel)) { sel = null; }
      render(); toast('Αποθηκεύτηκε ' + j.at + '. Ισχύει για όσους το έχουν από την επόμενη σελίδα τους.', 'ok');
    }).catch(function () { btn.disabled = false; toast('Σφάλμα δικτύου: δεν αποθηκεύτηκε.', 'bad'); });
  }
  $('[data-mb-history]').addEventListener('click', function () {
    var d = $('[data-mb-histdlg]');
    $('[data-mb-vers]', d).innerHTML = B.versions.length ? B.versions.map(function (v, i) {
      var t = String(v.created_at || '').replace(/^(\d{4})-(\d\d)-(\d\d) (\d\d:\d\d).*$/, '$3/$2 $4');
      return '<div class="mb-ver"><span class="mb-ver-t"><b>' + esc(t) + '</b>' + (i === 0 ? ' <span class="mb-tag info">τρέχουσα</span>' : '') + '<small class="muted">' + esc(v.user_name || '—') + (v.note ? ' · ' + esc(v.note) : '') + '</small></span>'
        + (i === 0 ? '' : '<button type="button" class="btn sm" data-ver="' + v.id + '">' + ic('undo') + ' Φόρτωση</button>') + '</div>';
    }).join('') : '<p class="muted">Δεν υπάρχουν εκδόσεις.</p>';
    d.showModal();
  });
  $('[data-mb-vers]').addEventListener('click', function (e) {
    var b = e.target.closest('[data-ver]'); if (!b) { return; }
    fetch('/m/menus/' + B.id + '/version/' + b.getAttribute('data-ver'), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { return; }
      commit(function () { S = { name: j.menu.name, side: j.menu.side, foot: j.menu.foot, opts: { auto: j.menu.opts.auto, foot_desktop: j.menu.opts.foot_desktop } }; });
      nameIn.value = S.name; sel = null; render();
      $('[data-mb-histdlg]').close();
      toast('Φορτώθηκε παλαιότερη έκδοση. Πατήστε Αποθήκευση για να ισχύσει.', 'warn', 'Αναίρεση', undo);
    });
  });

  // ------------------------------------------------------------ μηνύματα
  var toastEl = document.createElement('div'); toastEl.className = 'mb-toast'; toastEl.setAttribute('role', 'status'); toastEl.hidden = true; document.body.appendChild(toastEl);
  var toastT = 0;
  function toast(msg, tone, actLabel, act) {
    toastEl.className = 'mb-toast ' + (tone || '');
    toastEl.innerHTML = '<span></span>' + (actLabel ? '<button type="button">' + esc(actLabel) + '</button>' : '');
    toastEl.firstChild.textContent = msg; toastEl.hidden = false;
    if (actLabel) { toastEl.querySelector('button').onclick = function () { toastEl.hidden = true; act(); }; }
    clearTimeout(toastT); toastT = setTimeout(function () { toastEl.hidden = true; }, actLabel ? 6000 : 3500);
  }

  render();
})();
</script>
