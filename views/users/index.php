<?php
use App\Core\Auth;

$now = time();
$isLocked = static fn(array $u): bool => $u['locked_until'] && strtotime((string) $u['locked_until']) > $now;
$grp = static function (array $u) use ($isLocked): string {
    if (!$u['active']) {
        return 'off';
    }
    return ($isLocked($u) || $u['must_change'] || (!$u['password_hash'] && !$u['pin_hash'])) ? 'attn' : 'ok';
};
$why = static function (array $u) use ($isLocked): string {
    if (!$u['active']) {
        return '';
    }
    if ($isLocked($u)) {
        return 'κλειδωμένος έως ' . dt($u['locked_until'], 'H:i') . ' · ' . (int) $u['failed_logins'] . ' αποτυχίες';
    }
    if (!$u['password_hash'] && !$u['pin_hash']) {
        return 'δεν μπορεί να συνδεθεί: χωρίς κωδικό ή PIN';
    }
    return $u['must_change'] ? 'θα ζητηθεί νέος κωδικός στη σύνδεση' : '';
};
$nOn = count(array_filter($users, static fn($u) => $u['online']));
$nAct = count(array_filter($users, static fn($u) => $u['active']));
$nOff = count($users) - $nAct;
$nAttn = count(array_filter($users, static fn($u) => $grp($u) === 'attn'));
$today = array_sum(array_map(static fn($u) => (int) $u['today'], $users));
$named = (int) $license['named'];
$hue = static fn(string $s): int => crc32($s) % 360;
$actMax = 1;
foreach ($act as $d) {
    $actMax = max($actMax, ...array_values($d));
}
$usedRoles = array_unique(array_column($users, 'role'));
?>
<div class="topbar"><div><h1>Χρήστες</h1><div class="sub"><?= count($users) ?> λογαριασμοί · <?= $nOn ?> συνδεδεμένοι τώρα</div></div><div class="grow"></div>
  <?php if (can('roles.manage')): ?><a class="btn" href="/roles"><?= icon('shield', 16) ?><span class="hide-m">Ρόλοι</span></a><?php endif; ?>
  <?php if (can('sessions.manage')): ?><a class="btn" href="/sessions"><?= icon('monitor', 16) ?><span class="hide-m">Συνδέσεις</span></a><?php endif; ?>
  <a class="btn primary" href="/users/new"><?= icon('plus', 16) ?> Νέος χρήστης</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>

  <div class="kpis kpis-ic us-kpis">
    <a class="kpi" href="#" data-u-go="ok">
      <span class="kpi-ic"><?= icon('users', 18) ?></span>
      <div class="us-kpi-b"><small>Ενεργοί λογαριασμοί</small><b class="num"><?= $nAct ?><?= $named ? '<span class="us-of"> / ' . $named . '</span>' : '' ?></b>
        <?php if ($named): $pct = min(100, round(100 * $nAct / $named)); ?><span class="us-lic <?= $pct >= 100 ? 'full' : ($pct >= 80 ? 'near' : '') ?>" title="Χρήση άδειας: <?= $pct ?>%"><i style="width:<?= $pct ?>%"></i></span><?php endif; ?>
      </div></a>
    <a class="kpi ok" href="#" data-u-go="on"><span class="kpi-ic"><?= icon('monitor', 18) ?></span><div><small>Συνδεδεμένοι τώρα</small><b class="num"><?= $nOn ?><span class="us-of"> / <?= (int) $license['users'] ?></span></b></div></a>
    <a class="kpi <?= $nAttn ? 'warn' : '' ?>" href="#" data-u-go="attn"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Θέλουν προσοχή</small><b class="num"><?= $nAttn ?></b></div></a>
    <div class="kpi"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Εκτελέσεις σήμερα</small><b class="num"><?= $today ?></b></div></div>
  </div>

  <div class="card list-card us-card">
    <div class="us-tools">
      <div class="s1-f" data-u-filter>
        <button type="button" data-f="all" class="on">Όλοι <i><?= count($users) ?></i></button>
        <button type="button" data-f="on">Συνδεδεμένοι <i><?= $nOn ?></i></button>
        <button type="button" data-f="attn" class="<?= $nAttn ? 'b' : '' ?>">Θέλουν προσοχή <i><?= $nAttn ?></i></button>
        <button type="button" data-f="off">Ανενεργοί <i><?= $nOff ?></i></button>
      </div>
      <?php if (count($usedRoles) > 1): ?>
        <select class="select us-role" data-u-role aria-label="Ρόλος"><option value="">Όλοι οι ρόλοι</option>
          <?php foreach ($roles as $k => [$l]): if (in_array($k, $usedRoles, true)): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endif; endforeach; ?>
        </select>
      <?php endif; ?>
      <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Όνομα, όνομα χρήστη, τερματικό…" data-u-q><kbd>/</kbd></label>
      <select class="select us-role us-sort" data-u-sort aria-label="Ταξινόμηση">
        <option value="">Ταξινόμηση: κατάσταση</option><option value="name">Όνομα</option><option value="last">Τελευταία σύνδεση</option><option value="act">Δραστηριότητα 14 ημ.</option><option value="today">Εκτελέσεις σήμερα</option>
      </select>
    </div>
    <div class="tbl-wrap"><table class="tbl users-tbl">
      <thead><tr><th>Χρήστης</th><th>Ρόλος</th><th>Σύνδεση</th><th class="hide-m">Ασφάλεια</th><th class="hide-m">Εκτελέσεις 14 ημ.</th><th class="r">Σήμερα</th><th>Κατάσταση</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($users as $u):
          $g = $grp($u); $locked = $isLocked($u); $ua = $act[(int) $u['id']] ?? []; $sum14 = array_sum($ua);
          $pwAge = $u['password_changed_at'] ? (int) floor(($now - strtotime((string) $u['password_changed_at'])) / 86400) : null; ?>
        <tr class="us-row us-<?= $g ?>" data-href="/users/<?= (int) $u['id'] ?>" data-g="<?= $g ?>" data-on="<?= $u['online'] ? 1 : 0 ?>" data-role="<?= e($u['role']) ?>" data-name="<?= e(mb_strtolower($u['name'])) ?>"
            data-last="<?= $u['online'] ? PHP_INT_MAX : ($u['last_login_at'] ? strtotime((string) $u['last_login_at']) : 0) ?>" data-act="<?= $sum14 ?>" data-today="<?= (int) $u['today'] ?>"
            data-q="<?= e(mb_strtolower($u['name'] . ' ' . $u['username'] . ' ' . Auth::roleLabel($u['role']) . ' ' . ($u['online_at'] ?? ''))) ?>" tabindex="-1">
          <td class="c-who"><div class="us-who">
            <span class="avatar us-av" style="--h:<?= $hue((string) $u['username']) ?>"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?><?php if ($u['online']): ?><i class="us-dot" title="Συνδεδεμένος"></i><?php endif; ?></span>
            <div class="cust"><a href="/users/<?= (int) $u['id'] ?>" class="us-name"><b><?= e($u['name']) ?></b></a><small class="mono"><?= e($u['username']) ?><?= (int) $u['id'] === Auth::id() ? ' · <span class="us-me">εσείς</span>' : '' ?></small></div>
          </div></td>
          <td class="c-role"><span class="badge <?= $u['role'] === 'admin' ? 'brand' : '' ?>"><?= e(Auth::roleLabel($u['role'])) ?></span><?= $u['perms'] ? ' <span class="us-exc" title="Έχει εξαιρέσεις δικαιωμάτων από τον ρόλο">+' . count((array) json_decode((string) $u['perms'], true)) . '</span>' : '' ?></td>
          <td class="c-login"><?php if ($u['online']): ?><span class="us-live"><span class="dot"></span> Τώρα<?= $u['online_at'] ? '<small> · ' . e($u['online_at']) . '</small>' : '' ?></span>
            <?php elseif ($u['last_login_at']): ?><span class="muted" title="<?= e(dt($u['last_login_at'], 'd/m/Y H:i')) ?>"><?= e(ago($u['last_login_at'])) ?></span>
            <?php else: ?><span class="muted">ποτέ</span><?php endif; ?></td>
          <td class="hide-m"><div class="us-sec">
            <span class="us-k <?= $u['password_hash'] ? 'on' : '' ?>" title="<?= $u['password_hash'] ? 'Κωδικός ορισμένος' . ($pwAge !== null ? ' · αλλαγή πριν ' . $pwAge . ' ημ.' : '') : 'Χωρίς κωδικό' ?>"><?= icon('lock', 12) ?></span>
            <span class="us-k <?= $u['pin_hash'] ? 'on' : '' ?>" title="<?= $u['pin_hash'] ? 'PIN ορισμένο (PDA / κινητό)' : 'Χωρίς PIN' ?>">PIN</span>
            <?php if ($u['workstation_id']): ?><span class="us-k on" title="Έχει προεπιλεγμένο σταθμό εργασίας"><?= icon('printer', 12) ?></span><?php endif; ?>
            <?php if ($pwAge !== null && $pwAge > 180): ?><small class="us-old" title="Ο κωδικός άλλαξε πριν <?= $pwAge ?> ημέρες">παλιός κωδικός</small><?php endif; ?>
          </div></td>
          <td class="hide-m"><div class="us-spark" title="<?= $sum14 ?> εκτελέσεις τις τελευταίες 14 ημέρες">
            <?php foreach ($days as $d): $n = $ua[$d] ?? 0; ?><i style="height:<?= $n ? max(12, round(100 * $n / $actMax)) : 4 ?>%" class="<?= $n ? '' : 'z' ?>" title="<?= e(dt($d . ' 00:00:00', 'd/m')) ?> · <?= $n ?>"></i><?php endforeach; ?>
            <b class="num"><?= $sum14 ?: '' ?></b>
          </div></td>
          <td class="r num c-today"><span class="us-mlbl">σήμερα </span><?= (int) $u['today'] ?: '<span class="muted">—</span>' ?></td>
          <td class="c-st"><?= !$u['active'] ? '<span class="badge">Ανενεργός</span>' : ($locked ? '<span class="badge bad">' . icon('lock', 11) . ' Κλειδωμένος</span>' : ($u['must_change'] ? '<span class="badge warn">Αλλαγή κωδικού</span>' : (!$u['password_hash'] && !$u['pin_hash'] ? '<span class="badge warn">Χωρίς κωδικό</span>' : '<span class="badge ok">Ενεργός</span>'))) ?><?php if ($w = $why($u)): ?><small class="us-why"><?= e($w) ?></small><?php endif; ?></td>
          <td class="us-go c-go"><?= icon('chevron', 15) ?></td>
        </tr>
      <?php endforeach; ?>
        <tr class="us-empty" hidden><td colspan="8"><div class="empty-s"><?= icon('search', 20) ?><b>Κανένας χρήστης</b><span class="muted">Δεν βρέθηκαν χρήστες με αυτά τα κριτήρια.</span> <button type="button" class="btn sm" data-u-reset>Καθαρισμός φίλτρων</button></div></td></tr>
      </tbody>
    </table></div>
    <div class="us-foot muted"><span><kbd>/</kbd> αναζήτηση</span><span><kbd>↑</kbd><kbd>↓</kbd> επιλογή</span><span><kbd>Enter</kbd> άνοιγμα</span></div>
  </div>
</div>
<script>
(function () {
  var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };
  var rows = $$('.us-row'), q = document.querySelector('[data-u-q]'), role = document.querySelector('[data-u-role]');
  var st = { f: 'all', q: '', role: '' }, cur = -1, sortSel = document.querySelector('[data-u-sort]'), orig = rows.slice();
  function sort() {
    var k = sortSel.value, tb = rows[0] ? rows[0].parentNode : null; if (!tb) { return; }
    rows = orig.slice();
    if (k) { rows.sort(function (a, b) { return k === 'name' ? a.dataset.name.localeCompare(b.dataset.name, 'el') : (+b.dataset[k] - +a.dataset[k]) || a.dataset.name.localeCompare(b.dataset.name, 'el'); }); }
    var empty = tb.querySelector('.us-empty'); rows.forEach(function (r) { tb.insertBefore(r, empty); });
    focus(-1);
  }
  sortSel.addEventListener('change', sort);
  function vis() { return rows.filter(function (r) { return !r.hidden; }); }
  function apply() {
    var n = 0;
    rows.forEach(function (r) {
      var ok = (st.f === 'all' || (st.f === 'on' ? r.dataset.on === '1' : r.dataset.g === st.f))
        && (!st.role || r.dataset.role === st.role) && (!st.q || r.dataset.q.indexOf(st.q) >= 0);
      r.hidden = !ok; if (ok) { n++; }
    });
    document.querySelector('.us-empty').hidden = n > 0;
    $$('[data-u-filter] button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === st.f); });
    focus(-1);
  }
  function focus(i) {
    var v = vis(); rows.forEach(function (r) { r.classList.remove('sel'); });
    cur = Math.max(-1, Math.min(i, v.length - 1));
    if (cur >= 0) { v[cur].classList.add('sel'); v[cur].scrollIntoView({ block: 'nearest' }); }
  }
  $$('[data-u-filter] button').forEach(function (b) { b.addEventListener('click', function () { st.f = b.dataset.f; apply(); }); });
  $$('[data-u-go]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); st.f = a.dataset.uGo; apply(); document.querySelector('.us-card').scrollIntoView({ behavior: 'smooth', block: 'start' }); }); });
  if (role) { role.addEventListener('change', function () { st.role = role.value; apply(); }); }
  q.addEventListener('input', function () { st.q = q.value.trim().toLowerCase(); apply(); });
  document.querySelector('[data-u-reset]').addEventListener('click', function () { st = { f: 'all', q: '', role: '' }; q.value = ''; sortSel.value = ''; sort(); if (role) { role.value = ''; } apply(); });
  rows.forEach(function (r) { r.addEventListener('click', function (e) { if (!e.target.closest('a')) { location.href = r.dataset.href; } }); });
  document.addEventListener('keydown', function (e) {
    var t = e.target, typing = !!(t.matches && t.matches('input,select,textarea'));
    if (e.key === '/' && !typing) { e.preventDefault(); q.focus(); q.select(); return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { if (typing && t !== q) { return; } e.preventDefault(); focus(cur + (e.key === 'ArrowDown' ? 1 : -1)); return; }
    if (e.key === 'Enter' && (!typing || t === q)) {
      var v = vis(); var r = cur >= 0 ? v[cur] : (v.length === 1 ? v[0] : null);
      if (r) { e.preventDefault(); location.href = r.dataset.href; }
    }
    if (e.key === 'Escape' && t === q) { q.value = ''; st.q = ''; apply(); q.blur(); }
  });
})();
</script>
