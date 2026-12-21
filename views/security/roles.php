<?php
use App\Core\Perms;

$allP = Perms::all();
$nP = count($allP);
$nUsers = array_sum($counts);
$overrides = $overrides ?? [];
$nOv = array_sum($overrides);
$custom = count(array_diff(array_keys($roles), array_keys(Perms::DEFAULT_ROLES)));
$unused = array_values(array_filter(array_keys($roles), static fn($c) => empty($counts[$c])));
$has = static fn(array $rp, string $p): bool => in_array('*', $rp, true) || in_array($p, $rp, true);
$sensitive = ['users.manage', 'roles.manage', 'settings.manage', 'sessions.manage', 'license.manage', 'license.issue', 'tenants.manage', 'batches.delete'];
$hue = static fn(string $s): int => crc32($s) % 360;
$locked = static fn(array $r): bool => $r[2] || in_array('*', $r[1], true);
?>
<div class="topbar"><div><h1>Ρόλοι & δικαιώματα</h1><div class="sub"><?= count($roles) ?> ρόλοι<?= $custom ? ' (' . $custom . ' δικοί σας)' : '' ?> · <?= $nUsers ?> χρήστες · <?= $nP ?> δικαιώματα σε <?= count(Perms::catalog()) ?> ενότητες</div></div><div class="grow"></div>
  <?php if (can('users.manage')): ?><a class="btn" href="/users"><?= icon('users', 16) ?><span class="hide-m">Χρήστες</span></a><?php endif; ?>
  <a class="btn primary" href="/roles/new"><?= icon('plus', 16) ?> Νέος ρόλος</a></div>
<div class="content rl-page">
  <?= partial('partials/flashes') ?>

  <?php if ($unused || $nOv): ?>
    <div class="rl-hints">
      <?php if ($unused): ?><span class="rl-hint"><?= icon('info', 14) ?> <?= count($unused) === 1 ? 'Ο ρόλος' : 'Οι ρόλοι' ?> <b><?= e(implode(', ', array_map(static fn($c) => $roles[$c][0], $unused))) ?></b> δεν <?= count($unused) === 1 ? 'έχει' : 'έχουν' ?> χρήστες.</span><?php endif; ?>
      <?php if ($nOv): ?><span class="rl-hint warn"><?= icon('user', 14) ?> <?= $nOv === 1 ? '1 χρήστης έχει' : $nOv . ' χρήστες έχουν' ?> προσωπικές εξαιρέσεις, που υπερισχύουν του ρόλου.</span><?php endif; ?>
    </div>
  <?php endif; ?>

  <div class="rl-cards">
    <?php foreach ($roles as $code => [$label, $rp, $sys]): $all = in_array('*', $rp, true); $np = $all ? $nP : count(array_intersect($rp, array_keys($allP)));
        $mem = $members[$code] ?? []; $ns = count(array_filter($sensitive, static fn($p) => isset($allP[$p]) && $has($rp, $p))); $ov = $overrides[$code] ?? 0; ?>
      <a class="card rl-card<?= $sys ? ' sys' : '' ?><?= $mem ? '' : ' empty' ?>" href="/roles/<?= e(rawurlencode($code)) ?>" style="--h:<?= $hue((string) $code) ?>">
        <div class="rl-top">
          <span class="rl-ic"><?= icon($all ? 'key' : 'shield', 18) ?></span>
          <div class="rl-t"><b><?= e($label) ?></b><small class="mono"><?= e($code) ?></small></div>
          <?php if ($sys): ?><span class="badge brand" title="Ρόλος συστήματος: έχει πάντα όλα τα δικαιώματα"><?= icon('lock', 11) ?> Σύστημα</span><?php endif; ?>
        </div>
        <div class="rl-big"><b class="num"><?= $np ?></b><span>/ <?= $nP ?> δικαιώματα</span>
          <?php if ($ns): ?><span class="rl-chip sens" title="Ευαίσθητα: χρήστες, ρόλοι, ρυθμίσεις, ασφάλεια"><?= icon('alert', 11) ?> <?= $ns ?> ευαίσθητα</span><?php endif; ?></div>
        <div class="rl-seg" aria-label="Κάλυψη ανά ενότητα">
          <?php foreach (Perms::catalog() as $m => [$ml, $mp]): $k = count(array_filter(array_keys($mp), static fn($p) => $has($rp, $p))); ?>
            <span style="flex:<?= count($mp) ?>" title="<?= e($ml) ?>: <?= $k ?>/<?= count($mp) ?>"><i style="width:<?= round(100 * $k / max(1, count($mp))) ?>%"></i></span>
          <?php endforeach; ?>
        </div>
        <div class="rl-mods2">
          <?php $full = []; $part = [];
          foreach (Perms::catalog() as $m => [$ml, $mp]) { $k = count(array_filter(array_keys($mp), static fn($p) => $has($rp, $p))); if ($k === count($mp)) { $full[] = $ml; } elseif ($k) { $part[] = $ml; } } ?>
          <?php if ($all): ?><span class="muted">Όλες οι ενότητες</span>
          <?php elseif (!$full && !$part): ?><span class="muted">Καμία πρόσβαση</span>
          <?php else: ?>
            <?php foreach ($full as $x): ?><span class="full"><?= e($x) ?></span><?php endforeach; ?>
            <?php foreach ($part as $x): ?><span class="part" title="Μερικώς"><?= e($x) ?></span><?php endforeach; ?>
          <?php endif; ?>
        </div>
        <div class="rl-foot">
          <span class="rl-stack">
            <?php foreach (array_slice($mem, 0, 4) as $u): ?><i style="--h:<?= $hue((string) $u['username']) ?>" title="<?= e($u['name']) ?><?= $u['ov'] ? ' · με εξαιρέσεις' : '' ?>" class="<?= $u['active'] ? '' : 'off' ?>"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></i><?php endforeach; ?>
            <?php if (count($mem) > 4): ?><i class="more">+<?= count($mem) - 4 ?></i><?php endif; ?>
          </span>
          <span class="rl-who"><?= $mem ? count($mem) . (count($mem) === 1 ? ' χρήστης' : ' χρήστες') : 'Κανένας χρήστης' ?><?php if ($ov): ?><em title="Χρήστες με προσωπικές εξαιρέσεις"> · <?= $ov ?> με εξαίρεση</em><?php endif; ?></span>
          <span class="rl-go"><?= icon('arrow-r', 15) ?></span>
        </div>
      </a>
    <?php endforeach; ?>
  </div>

  <form method="post" action="/roles/matrix" class="card list-card rl-mx-card" id="mxForm">
    <?= csrf_field() ?>
    <div class="card-h"><span class="h-ic"><?= icon('columns', 16) ?></span><div class="h-t"><b>Πίνακας δικαιωμάτων</b><small data-mx-sub>Τι επιτρέπει κάθε ρόλος</small></div>
      <button type="button" class="btn sm rl-edit-btn" data-mx-edit aria-pressed="false"><?= icon('sliders', 14) ?> <span>Επεξεργασία</span></button></div>
    <div class="us-tools">
      <div class="s1-f" data-mx-f>
        <button type="button" data-f="all" class="on">Όλα <i><?= $nP ?></i></button>
        <button type="button" data-f="diff" title="Δικαιώματα που δεν έχουν όλοι οι ρόλοι">Διαφορές</button>
        <button type="button" data-f="sens">Ευαίσθητα <i><?= count($sensitive) ?></i></button>
        <button type="button" data-f="chg" data-mx-fchg hidden>Αλλαγμένα <i data-mx-nchg>0</i></button>
      </div>
      <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Αναζήτηση δικαιώματος…" data-mx-q><kbd>/</kbd></label>
    </div>
    <div class="rl-mx-wrap"><table class="rl-mx" data-mx>
      <thead><tr><th class="rl-c0">Δικαίωμα</th>
        <?php $ci = 0; foreach ($roles as $code => $r): $ci++; ?>
          <th class="c" data-col="<?= $ci ?>" data-role="<?= e($code) ?>" style="--h:<?= $hue((string) $code) ?>">
            <a href="/roles/<?= e(rawurlencode($code)) ?>" class="rl-colh"><span class="rl-dot"></span><b><?= e($r[0]) ?></b></a>
            <small><?php if ($locked($r)): ?><?= icon('lock', 10) ?> όλα<?php else: ?><span class="num" data-mx-cnt="<?= e($code) ?>"></span><?php endif; ?></small>
          </th>
        <?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach (Perms::catalog() as $m => [$ml, $perms]): ?>
        <tr class="rl-mod" data-mod="<?= e($m) ?>"><th class="rl-c0"><b><?= e($ml) ?></b><small><?= count($perms) ?></small></th>
          <?php $ci = 0; foreach ($roles as $code => $r): $ci++; ?><td class="c" data-col="<?= $ci ?>">
            <?php if ($locked($r)): ?><span class="rl-frac full"><?= count($perms) ?>/<?= count($perms) ?></span>
            <?php else: ?><button type="button" class="rl-frac" data-mx-mod="<?= e($m) ?>" data-role="<?= e($code) ?>" title="<?= e($ml) ?> · <?= e($r[0]) ?>: όλα / κανένα" tabindex="-1"></button><?php endif; ?>
          </td><?php endforeach; ?>
        </tr>
        <?php foreach ($perms as $p => $pl):
            $vals = array_map(static fn($r) => $has($r[1], $p), $roles); $diff = count(array_unique($vals)) > 1; $sens = in_array($p, $sensitive, true); ?>
          <tr class="rl-p" data-mod-of="<?= e($m) ?>" data-diff="<?= $diff ? 1 : 0 ?>" data-sens="<?= $sens ? 1 : 0 ?>" data-q="<?= e(mb_strtolower($pl . ' ' . $p . ' ' . $ml)) ?>">
            <th class="rl-c0"><span class="rl-pl"><?= e($pl) ?><?php if ($sens): ?> <span class="rl-sens" title="Ευαίσθητο δικαίωμα: δίνει έλεγχο σε χρήστες, ρυθμίσεις ή ασφάλεια"><?= icon('alert', 11) ?></span><?php endif; ?></span><small class="mono"><?= e($p) ?></small></th>
            <?php $ci = 0; foreach ($roles as $code => $r): $ci++; ?><td class="c" data-col="<?= $ci ?>">
              <?php if ($locked($r)): ?><span class="pm-yes lock" title="Ο διαχειριστής έχει πάντα όλα τα δικαιώματα"><?= icon('check', 13) ?></span>
              <?php else: ?><label class="rl-cell" title="<?= e($pl) ?> · <?= e($r[0]) ?>"><input type="checkbox" name="m[<?= e($code) ?>][]" value="<?= e($p) ?>" data-role="<?= e($code) ?>" data-mod="<?= e($m) ?>" <?= $has($r[1], $p) ? 'checked' : '' ?> disabled><span><?= icon('check', 13) ?></span></label><?php endif; ?>
            </td><?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
        <tr class="rl-empty" hidden><td colspan="<?= count($roles) + 1 ?>" class="c muted">Κανένα δικαίωμα με αυτά τα κριτήρια.</td></tr>
      </tbody>
    </table></div>
    <div class="rl-legend muted"><span><span class="pm-yes"><?= icon('check', 11) ?></span> επιτρέπεται</span><span><span class="pm-no"></span> όχι</span><span><span class="rl-sens"><?= icon('alert', 11) ?></span> ευαίσθητο</span><span class="grow"></span><span>Εξαιρέσεις για έναν χρήστη: Χρήστες → χρήστης → «Δικαιώματα χρήστη». Όλες οι αλλαγές καταγράφονται στο audit.</span></div>

    <div class="rl-savebar" data-mx-bar hidden>
      <span class="rl-sb-t"><b data-mx-sum></b><small data-mx-who></small></span>
      <button type="button" class="btn ghost" data-mx-undo><?= icon('undo', 15) ?> Αναίρεση</button>
      <button class="btn primary"><?= icon('check', 16) ?> Αποθήκευση <kbd>Ctrl S</kbd></button>
    </div>
  </form>
</div>
<script>
(function () {
  var $ = function (s, r) { return (r || document).querySelector(s); }, $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var form = $('#mxForm'), tbl = $('[data-mx]'), editing = false, f = 'all', q = '', qi = $('[data-mx-q]');
  var boxes = $$('input[type=checkbox]', tbl), init = boxes.map(function (b) { return b.checked; });
  var LABEL = {}; $$('thead [data-role]', tbl).forEach(function (th) { LABEL[th.dataset.role] = th.querySelector('b').textContent; });

  function changed() { return boxes.filter(function (b, i) { return b.checked !== init[i]; }); }
  function refresh() {
    var ch = changed(), roles = {};
    boxes.forEach(function (b, i) { b.closest('td').classList.toggle('chg', b.checked !== init[i]); });
    ch.forEach(function (b) { roles[b.dataset.role] = 1; });
    Object.keys(LABEL).forEach(function (r) {
      var mine = boxes.filter(function (b) { return b.dataset.role === r; }); if (!mine.length) { return; }
      $('[data-mx-cnt="' + r + '"]').textContent = mine.filter(function (b) { return b.checked; }).length + '/' + mine.length;
      $('thead [data-role="' + r + '"]', tbl).classList.toggle('chg', !!roles[r]);
    });
    $$('[data-mx-mod]', tbl).forEach(function (btn) {
      var l = boxes.filter(function (b) { return b.dataset.role === btn.dataset.role && b.dataset.mod === btn.dataset.mxMod; }), k = l.filter(function (b) { return b.checked; }).length;
      btn.textContent = k + '/' + l.length; btn.className = 'rl-frac ' + (k === l.length ? 'full' : k ? 'part' : '');
    });
    var n = ch.length, rn = Object.keys(roles);
    $('[data-mx-bar]').hidden = !n;
    $('[data-mx-sum]').textContent = n + (n === 1 ? ' αλλαγή' : ' αλλαγές') + ' σε ' + rn.length + (rn.length === 1 ? ' ρόλο' : ' ρόλους');
    $('[data-mx-who]').textContent = rn.map(function (r) { return LABEL[r]; }).join(', ');
    $('[data-mx-fchg]').hidden = !n; $('[data-mx-nchg]').textContent = n;
    if (!n && f === 'chg') { f = 'all'; }
    form.dataset.dirty = n ? 1 : '';
    apply();
  }
  function apply() {
    var mods = {}, k = 0;
    $$('.rl-p', tbl).forEach(function (tr) {
      var ok = f === 'all' || (f === 'diff' ? tr.dataset.diff === '1' : f === 'sens' ? tr.dataset.sens === '1' : !!tr.querySelector('td.chg'));
      ok = ok && (!q || tr.dataset.q.indexOf(q) >= 0);
      tr.hidden = !ok; if (ok) { k++; mods[tr.dataset.modOf] = 1; }
    });
    $$('.rl-mod', tbl).forEach(function (tr) { tr.hidden = !mods[tr.dataset.mod]; });
    $('.rl-empty', tbl).hidden = k > 0;
    $$('[data-mx-f] button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === f); });
  }
  function setEdit(on) {
    editing = on; tbl.classList.toggle('edit', on); form.classList.toggle('editing', on);
    boxes.forEach(function (b) { b.disabled = !on; });
    $$('[data-mx-mod]', tbl).forEach(function (b) { b.tabIndex = on ? 0 : -1; });
    var eb = $('[data-mx-edit]'); eb.setAttribute('aria-pressed', on); eb.classList.toggle('on', on);
    eb.querySelector('span').textContent = on ? 'Τέλος επεξεργασίας' : 'Επεξεργασία';
    $('[data-mx-sub]').textContent = on ? 'Κλικ σε κελί για αλλαγή · κλικ στο κλάσμα ενότητας για όλα / κανένα' : 'Τι επιτρέπει κάθε ρόλος';
  }
  $('[data-mx-edit]').addEventListener('click', function () { setEdit(!editing); });
  tbl.addEventListener('change', refresh);
  tbl.addEventListener('click', function (e) {
    var b = e.target.closest('[data-mx-mod]'); if (!b) { return; }
    if (!editing) { setEdit(true); }
    var l = boxes.filter(function (x) { return x.dataset.role === b.dataset.role && x.dataset.mod === b.dataset.mxMod; });
    var on = !l.every(function (x) { return x.checked; }); l.forEach(function (x) { x.checked = on; }); refresh();
  });
  // Κλικ σε κελί ενώ δεν είναι σε επεξεργασία: ανοίγει την επεξεργασία
  tbl.addEventListener('mousedown', function (e) { if (!editing && e.target.closest('.rl-cell')) { setEdit(true); } });
  $('[data-mx-undo]').addEventListener('click', function () { boxes.forEach(function (b, i) { b.checked = init[i]; }); refresh(); });
  $$('[data-mx-f] button').forEach(function (b) { b.addEventListener('click', function () { f = b.dataset.f; apply(); }); });
  qi.addEventListener('input', function () { q = qi.value.trim().toLowerCase(); apply(); });
  qi.addEventListener('keydown', function (e) { if (e.key === 'Escape') { qi.value = ''; q = ''; apply(); qi.blur(); } });
  var submitting = false;
  form.addEventListener('submit', function () {
    submitting = true; boxes.forEach(function (b) { b.disabled = false; });
    $$('input[name="roles[]"]', form).forEach(function (h) { h.remove(); });
    var roles = {}; changed().forEach(function (b) { roles[b.dataset.role] = 1; });
    Object.keys(roles).forEach(function (r) { var h = document.createElement('input'); h.type = 'hidden'; h.name = 'roles[]'; h.value = r; form.appendChild(h); });
  });
  window.addEventListener('beforeunload', function (e) { if (form.dataset.dirty && !submitting) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('keydown', function (e) {
    var t = e.target;
    if (e.key === '/' && !(t.matches && t.matches('input,select,textarea'))) { e.preventDefault(); qi.focus(); }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's' && form.dataset.dirty) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.submit(); }
  });
  // Επισήμανση στήλης ρόλου στο hover
  tbl.addEventListener('mouseover', function (e) {
    var c = e.target.closest('[data-col]'), col = c ? c.dataset.col : null;
    $$('[data-col]', tbl).forEach(function (x) { x.classList.toggle('col-hi', x.dataset.col === col); });
  });
  tbl.addEventListener('mouseleave', function () { $$('.col-hi', tbl).forEach(function (x) { x.classList.remove('col-hi'); }); });
  refresh();
})();
</script>
