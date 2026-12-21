<?php
use App\Core\Perms;

[$label, $perms, $system] = $role;
$base = $base ?? '/roles';      // ή /tenants/{id}/roles όταν τον επεξεργάζεται ο super admin
$back = $back ?? '/roles';
$roles = $roles ?? [];
$members = $members ?? [];
$all = in_array('*', $perms, true);
$allP = Perms::all();
$nP = count($allP);
$sensitive = ['users.manage', 'roles.manage', 'settings.manage', 'sessions.manage', 'license.manage', 'license.issue', 'tenants.manage', 'batches.delete'];
// Δικαιώματα που χρειάζονται άλλο για να έχουν νόημα
$needs = ['orders.sync' => 'orders.view', 'batches.create' => 'orders.view', 'batches.view_all' => 'orders.view', 'batches.delete' => 'orders.view',
    'batches.restore' => 'batches.delete', 'roles.manage' => 'users.manage', 'license.issue' => 'license.manage'];
$localUsers = empty($tenantName);
// Μενού της εφαρμογής και τι χρειάζεται το καθένα (όπως στο layouts/app.php)
$navMap = [['home', 'Dashboard', ['dashboard.view']], ['orders', 'Παραγγελίες', ['orders.view']], ['scan', 'Picking', ['picking.run']],
    ['play', 'Εκτέλεση', ['execute.run']], ['box', 'Απόθεμα', ['orders.view']], ['link', 'SoftOne', ['soft1.monitor']],
    ['settings', 'Ρυθμίσεις', ['settings.manage']], ['user', 'Χρήστες', ['users.manage']], ['shield', 'Ρόλοι & δικαιώματα', ['roles.manage']],
    ['monitor', 'Συνδέσεις', ['sessions.manage']], ['activity', 'Audit log', ['audit.view']], ['key', 'Άδεια χρήσης', ['license.manage', 'license.issue']]];
$navMap = array_values(array_filter($navMap, static fn($n) => (bool) array_intersect($n[2], array_keys($allP))));
$ovUsers = array_values(array_filter($members, static fn($u) => \App\Controllers\SecurityController::overrideCount($u['perms'] ?? null) > 0));
$hue = static fn(string $s): int => crc32($s) % 360;
?>
<div class="topbar"><a class="btn ghost sm rl-back" href="<?= e($back) ?>" aria-label="Πίσω στους ρόλους" title="Πίσω στους ρόλους"><?= icon('arrow-r', 16) ?></a>
  <div><h1><?= $code ? e($label) : 'Νέος ρόλος' ?></h1><div class="sub"><?php if (!empty($tenantName)): ?><span class="badge brand">Εταιρεία: <?= e($tenantName) ?></span> <?php endif; ?><?= $code ? '<span class="mono">' . e($code) . '</span> · ' . count($members) . (count($members) === 1 ? ' χρήστης' : ' χρήστες') : 'Ορίστε τι μπορούν να κάνουν οι χρήστες του' ?></div></div>
  <div class="grow"></div>
  <?php if ($code): ?><a class="btn" href="<?= e($base) ?>/new?copy=<?= e(rawurlencode($code)) ?>"><?= icon('copy', 16) ?><span class="hide-m">Αντιγραφή σε νέο</span></a><?php endif; ?>
</div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="uf-grid">
  <form method="post" action="<?= e($base) ?>" class="settings uf-form rl-form" id="roleForm">
    <?= csrf_field() ?><input type="hidden" name="new" value="<?= $code ? '0' : '1' ?>">
    <?php if ($code): ?><input type="hidden" name="code" value="<?= e($code) ?>"><?php endif; ?>

    <section class="card">
      <div class="card-h"><?= icon('shield') ?><div class="h-t"><b>Ρόλος</b><small><?= $system ? 'Ρόλος συστήματος' : 'Όνομα που βλέπουν οι διαχειριστές στη λίστα χρηστών' ?></small></div></div>
      <?php if ($system): ?>
        <div class="uf-admin-note"><?= icon('lock', 16) ?><span>Ο ρόλος <b><?= e($label) ?></b> έχει πάντα όλα τα δικαιώματα και δεν τροποποιείται ούτε διαγράφεται.</span></div>
      <?php else: ?>
        <div class="fgrid uf-2">
          <label class="f"><span>Όνομα</span><input class="input" name="label" value="<?= e($label) ?>" required maxlength="60" data-rl-label <?= $code ? '' : 'autofocus' ?>></label>
          <?php if (!$code): ?><label class="f"><span>Κωδικός <em class="muted">λατινικά, δεν αλλάζει μετά</em></span><input class="input mono" name="code" required pattern="[A-Za-z0-9_]+" autocapitalize="none" spellcheck="false" data-rl-code><small class="uf-hint">Προτείνεται από το όνομα, π.χ. «Αποθήκη» → <span class="mono">apothiki</span></small></label><?php endif; ?>
        </div>
        <?php if (count($roles) > 1): ?>
          <div class="rl-start">
            <span class="muted"><?= $code ? 'Αντιγραφή δικαιωμάτων από:' : 'Ξεκινήστε από:' ?></span>
            <button type="button" class="chip-b" data-rl-preset="">Κανένα</button>
            <?php foreach ($roles as $rc => [$rl, $rp, $rs]): if ($rc === $code) { continue; } ?>
              <button type="button" class="chip-b <?= ($copyFrom ?? null) === $rc ? 'on' : '' ?>" data-rl-preset="<?= e(json_encode(in_array('*', $rp, true) ? array_keys($allP) : array_values($rp))) ?>"><?= e($rl) ?></button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-h"><?= icon('key') ?><div class="h-t"><b>Δικαιώματα</b><small>Ενεργοποιήστε ό,τι χρειάζεται ο ρόλος· ενότητες με κλικ στον τίτλο</small></div><span class="uf-eff" data-rl-count></span></div>
      <?php if (!$system): ?>
      <div class="s1-tools uf-ptools">
        <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Αναζήτηση δικαιώματος…" data-rl-q></label>
        <button type="button" class="btn sm ghost" data-rl-bulk="1"><?= icon('check', 14) ?> Όλα</button>
        <button type="button" class="btn sm ghost" data-rl-bulk="0"><?= icon('x', 14) ?> Κανένα</button>
      </div>
      <?php endif; ?>
      <div class="rl-modlist">
      <?php foreach (Perms::catalog() as $m => [$ml, $mp]): ?>
        <div class="rl-modbox" data-mod="<?= e($m) ?>">
          <label class="rl-modh">
            <?php if (!$system): ?><input type="checkbox" data-mod-all="<?= e($m) ?>"><?php endif; ?>
            <b><?= e($ml) ?></b><span class="rl-frac" data-mod-n></span>
          </label>
          <div class="rl-perms">
            <?php foreach ($mp as $p => $pl): $sens = in_array($p, $sensitive, true); ?>
              <label class="rl-perm" data-q="<?= e(mb_strtolower($pl . ' ' . $p . ' ' . $ml)) ?>">
                <input type="checkbox" name="perms[]" value="<?= e($p) ?>" data-mod="<?= e($m) ?>" <?= $all || in_array($p, $perms, true) ? 'checked' : '' ?> <?= $system ? 'disabled' : '' ?>>
                <span class="rl-sw"></span>
                <span class="rl-pt"><b><?= e($pl) ?><?php if ($sens): ?> <span class="rl-sens" title="Ευαίσθητο δικαίωμα"><?= icon('alert', 11) ?> ευαίσθητο</span><?php endif; ?></b>
                  <small class="mono muted"><?= e($p) ?></small>
                  <?php if (isset($needs[$p])): ?><small class="rl-need" data-need="<?= e($needs[$p]) ?>" hidden><?= icon('info', 12) ?> Χρειάζεται και «<?= e($allP[$needs[$p]] ?? $needs[$p]) ?>» <button type="button" class="linkb" data-rl-add="<?= e($needs[$p]) ?>">προσθήκη</button></small><?php endif; ?>
                </span>
                <span class="rl-delta" data-delta></span>
              </label>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
        <div class="rl-empty-s muted" hidden>Κανένα δικαίωμα με αυτά τα κριτήρια.</div>
      </div>
    </section>

    <?php if (!$system): ?>
    <div class="save-row uf-save">
      <span class="save-state" data-rl-state><?= $code ? 'Καμία αλλαγή' : 'Νέος ρόλος' ?></span>
      <button type="button" class="btn ghost" data-rl-undo hidden><?= icon('undo', 15) ?> Αναίρεση</button>
      <button class="btn primary lg"><?= icon('check', 17) ?> <?= $code ? 'Αποθήκευση' : 'Δημιουργία ρόλου' ?> <kbd>Ctrl S</kbd></button>
    </div>
    <?php endif; ?>
  </form>

  <aside class="uf-side">
    <section class="card uf-prof rl-prof">
      <span class="rl-ic big" style="--h:<?= $hue((string) ($code ?: 'new')) ?>"><?= icon($all ? 'key' : 'shield', 26) ?></span>
      <b class="uf-pn" data-rl-pn><?= e($label ?: 'Νέος ρόλος') ?></b>
      <?php if ($code): ?><span class="mono muted"><?= e($code) ?></span><?php endif; ?>
      <div class="rl-ring" data-rl-ring style="--p:0"><b class="num" data-rl-pct>0</b><small>από <?= $nP ?></small></div>
      <div class="rl-diff" data-rl-diff hidden><span class="add" data-rl-add-n></span><span class="rem" data-rl-rem-n></span></div>
      <div class="rl-sum" data-rl-sum></div>
    </section>

    <section class="card rl-nav">
      <div class="card-h"><?= icon('menu') ?><div class="h-t"><b>Τι θα βλέπει στο μενού</b><small data-rl-navn></small></div></div>
      <ul>
        <?php foreach ($navMap as [$ni, $nl, $np]): ?>
          <li data-nav-needs="<?= e(implode(',', $np)) ?>"><?= icon($ni, 15) ?><span><?= e($nl) ?></span><i class="rl-nav-st"></i></li>
        <?php endforeach; ?>
      </ul>
      <p class="muted rl-nav-note"><?= icon('info', 13) ?><span>Ο λογαριασμός μου είναι πάντα διαθέσιμος. Ό,τι δεν φαίνεται εδώ, δεν ανοίγει ούτε με απευθείας σύνδεσμο.</span></p>
    </section>

    <?php if ($code): ?>
    <section class="card rl-members">
      <div class="card-h"><?= icon('users') ?><div class="h-t"><b>Χρήστες με τον ρόλο</b><small><?= count($members) ?: 'Κανένας' ?></small></div></div>
      <?php if ($members): ?>
        <ul>
          <?php foreach ($members as $u): ?>
            <li class="<?= $u['active'] ? '' : 'off' ?>"><span class="avatar us-av" style="--h:<?= $hue((string) $u['username']) ?>"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span>
              <div><?= $localUsers && can('users.manage') ? '<a href="/users/' . (int) $u['id'] . '">' . e($u['name']) . '</a>' : '<b>' . e($u['name']) . '</b>' ?><small class="muted"><?= e($u['username']) ?><?= $u['active'] ? '' : ' · ανενεργός' ?></small></div>
              <?php if ($n = \App\Controllers\SecurityController::overrideCount($u['perms'] ?? null)): ?><span class="rl-ovb" title="Έχει <?= $n ?> προσωπικ<?= $n === 1 ? 'ή εξαίρεση' : 'ές εξαιρέσεις' ?> που υπερισχύουν του ρόλου"><?= icon('user', 11) ?> <?= $n ?> εξαίρ.</span><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
        <?php if (!$system): ?><p class="rl-warn muted"><?= icon('info', 13) ?> Οι αλλαγές ισχύουν αμέσως για <?= count($members) === 1 ? 'τον χρήστη' : 'όλους τους ' . count($members) . ' χρήστες' ?><?= $ovUsers ? ', εκτός από όσα ορίζουν οι προσωπικές εξαιρέσεις' : '' ?>.</p><?php endif; ?>
      <?php else: ?><p class="muted rl-none">Δεν έχει δοθεί σε κανέναν χρήστη ακόμα.</p><?php endif; ?>
    </section>

    <?php if (!$system): ?>
    <section class="card rl-danger">
      <div class="card-h"><?= icon('trash') ?><div class="h-t"><b>Διαγραφή ρόλου</b><small><?= $members ? 'Αλλάξτε πρώτα τον ρόλο των χρηστών του' : 'Δεν μπορεί να αναιρεθεί' ?></small></div></div>
      <form method="post" action="<?= e($base) ?>/<?= e(rawurlencode($code)) ?>/delete" onsubmit="return confirm('Διαγραφή του ρόλου «<?= e($label) ?>»; Δεν μπορεί να αναιρεθεί.')">
        <?= csrf_field() ?><button class="btn ghost rl-del" <?= $members ? 'disabled title="Ο ρόλος χρησιμοποιείται από ' . count($members) . ' χρήστες"' : '' ?>><?= icon('trash', 15) ?> Διαγραφή</button>
      </form>
    </section>
    <?php endif; ?>
    <?php endif; ?>
  </aside>
  </div>
</div>
<script>
(function () {
  var form = document.getElementById('roleForm'), sys = <?= $system ? 'true' : 'false' ?>, isNew = <?= $code ? 'false' : 'true' ?>, total = <?= $nP ?>;
  var $ = function (s, r) { return (r || document).querySelector(s); }, $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var boxes = $$('input[name="perms[]"]'), init = {};
  boxes.forEach(function (b) { init[b.value] = b.checked; });
  var labelI = $('[data-rl-label]'), codeI = $('[data-rl-code]'), labelInit = labelI ? labelI.value : '';
  var MODS = <?= json_encode(array_map(static fn($x) => $x[0], Perms::catalog()), JSON_UNESCAPED_UNICODE) ?>;

  function update() {
    var on = 0, add = 0, rem = 0, mods = {};
    boxes.forEach(function (b) {
      var lab = b.closest('.rl-perm'), m = b.dataset.mod, ch = b.checked !== init[b.value];
      mods[m] = mods[m] || { on: 0, t: 0 }; mods[m].t++;
      if (b.checked) { on++; mods[m].on++; }
      if (ch && !isNew) { b.checked ? add++ : rem++; }
      lab.classList.toggle('on', b.checked);
      var d = $('[data-delta]', lab); d.textContent = ch && !isNew ? (b.checked ? '+ νέο' : '− αφαιρείται') : ''; d.className = 'rl-delta ' + (ch && !isNew ? (b.checked ? 'add' : 'rem') : '');
    });
    $$('.rl-modbox').forEach(function (mb) {
      var s = mods[mb.dataset.mod]; $('[data-mod-n]', mb).textContent = s.on + '/' + s.t;
      $('[data-mod-n]', mb).className = 'rl-frac ' + (s.on === s.t ? 'full' : s.on ? 'part' : '');
      var all = $('[data-mod-all]', mb); if (all) { all.checked = s.on === s.t; all.indeterminate = s.on > 0 && s.on < s.t; }
    });
    // Εξαρτήσεις
    $$('[data-need]').forEach(function (n) {
      var own = n.closest('.rl-perm').querySelector('input'), dep = boxes.filter(function (b) { return b.value === n.dataset.need; })[0];
      n.hidden = sys || !own.checked || !dep || dep.checked;
    });
    $('[data-rl-count]').innerHTML = '<b class="num">' + on + '</b> από ' + total + ' ενεργά';
    var onSet = {}, navOn = 0, navLis = $$('[data-nav-needs]');
    boxes.forEach(function (b) { if (b.checked) { onSet[b.value] = 1; } });
    navLis.forEach(function (li) {
      var ok = li.dataset.navNeeds.split(',').some(function (p) { return onSet[p]; });
      li.classList.toggle('on', ok); if (ok) { navOn++; }
      li.querySelector('.rl-nav-st').textContent = ok ? 'βλέπει' : '—';
    });
    $('[data-rl-navn]').textContent = navOn ? navOn + ' από ' + navLis.length + ' σελίδες' : 'Καμία σελίδα· ο χρήστης βλέπει μόνο τον λογαριασμό του';
    var ring = $('[data-rl-ring]'); ring.style.setProperty('--p', Math.round(100 * on / total)); $('[data-rl-pct]').textContent = on;
    $('[data-rl-sum]').innerHTML = Object.keys(MODS).map(function (k) { var s = mods[k] || { on: 0, t: 0 }; return '<span class="' + (s.on === s.t ? 'full' : s.on ? 'part' : '') + '">' + MODS[k] + ' <b>' + s.on + '/' + s.t + '</b></span>'; }).join('');
    var diff = $('[data-rl-diff]'); diff.hidden = !(add || rem); $('[data-rl-add-n]').textContent = add ? '+' + add + ' νέα' : ''; $('[data-rl-rem-n]').textContent = rem ? '−' + rem + ' αφαιρούνται' : '';
    var st = $('[data-rl-state]');
    if (st) {
      var n = add + rem + (labelI && labelI.value !== labelInit && !isNew ? 1 : 0);
      st.textContent = isNew ? 'Νέος ρόλος · ' + on + ' δικαιώματα' : n ? n + (n === 1 ? ' αλλαγή' : ' αλλαγές') + ' χωρίς αποθήκευση' : 'Καμία αλλαγή';
      st.classList.toggle('dirty', !isNew && n > 0); $('[data-rl-undo]').hidden = isNew || !n; form.dataset.dirty = !isNew && n ? 1 : '';
    }
  }
  if (!sys) {
    form.addEventListener('change', update);
    $$('[data-mod-all]').forEach(function (a) {
      a.addEventListener('change', function () { boxes.forEach(function (b) { if (b.dataset.mod === a.dataset.modAll) { b.checked = a.checked; } }); update(); });
    });
    $$('[data-rl-bulk]').forEach(function (b) { b.addEventListener('click', function () { boxes.forEach(function (x) { if (!x.closest('.rl-perm').hidden) { x.checked = b.dataset.rlBulk === '1'; } }); update(); }); });
    $$('[data-rl-preset]').forEach(function (b) {
      b.addEventListener('click', function () {
        var list = b.dataset.rlPreset ? JSON.parse(b.dataset.rlPreset) : [];
        boxes.forEach(function (x) { x.checked = list.indexOf(x.value) >= 0; });
        $$('[data-rl-preset]').forEach(function (o) { o.classList.toggle('on', o === b); }); update();
      });
    });
    document.addEventListener('click', function (e) {
      var a = e.target.closest('[data-rl-add]'); if (!a) { return; }
      e.preventDefault(); boxes.forEach(function (x) { if (x.value === a.dataset.rlAdd) { x.checked = true; } }); update();
    });
    var q = $('[data-rl-q]');
    q.addEventListener('input', function () {
      var v = q.value.trim().toLowerCase(), shown = 0;
      $$('.rl-modbox').forEach(function (mb) {
        var n = 0; $$('.rl-perm', mb).forEach(function (l) { var ok = !v || l.dataset.q.indexOf(v) >= 0; l.hidden = !ok; if (ok) { n++; } });
        mb.hidden = !n; shown += n;
      });
      $('.rl-empty-s').hidden = shown > 0;
    });
    if (labelI) {
      var GR = { 'α':'a','ά':'a','β':'v','γ':'g','δ':'d','ε':'e','έ':'e','ζ':'z','η':'i','ή':'i','θ':'th','ι':'i','ί':'i','ϊ':'i','ΐ':'i','κ':'k','λ':'l','μ':'m','ν':'n','ξ':'x','ο':'o','ό':'o','π':'p','ρ':'r','σ':'s','ς':'s','τ':'t','υ':'y','ύ':'y','ϋ':'y','φ':'f','χ':'ch','ψ':'ps','ω':'o','ώ':'o' };
      var codeTouched = false;
      if (codeI) { codeI.addEventListener('input', function () { codeTouched = true; }); }
      labelI.addEventListener('input', function () {
        $('[data-rl-pn]').textContent = labelI.value || 'Νέος ρόλος';
        if (codeI && !codeTouched) {
          codeI.value = labelI.value.toLowerCase().replace(/ο[υύ]/g, 'ou').split('').map(function (c) { return GR[c] !== undefined ? GR[c] : c; }).join('').replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 30);
        }
        update();
      });
    }
    $('[data-rl-undo]') && $('[data-rl-undo]').addEventListener('click', function () { location.reload(); });
    var submitting = false;
    form.addEventListener('submit', function () { submitting = true; });
    window.addEventListener('beforeunload', function (e) { if (form.dataset.dirty && !submitting) { e.preventDefault(); e.returnValue = ''; } });
    document.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); if (form.reportValidity()) { submitting = true; form.requestSubmit ? form.requestSubmit() : form.submit(); } } });
  }
  update();
})();
</script>
