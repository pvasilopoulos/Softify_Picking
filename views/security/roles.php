<?php
use App\Core\Perms;

$allP = Perms::all();
$nP = count($allP);
$nUsers = array_sum($counts);
$custom = count(array_diff(array_keys($roles), array_keys(Perms::DEFAULT_ROLES)));
$unused = count(array_filter(array_keys($roles), static fn($c) => empty($counts[$c])));
$has = static fn(array $rp, string $p): bool => in_array('*', $rp, true) || in_array($p, $rp, true);
$sensitive = ['users.manage', 'roles.manage', 'settings.manage', 'sessions.manage', 'license.manage', 'license.issue', 'tenants.manage', 'batches.delete'];
$hue = static fn(string $s): int => crc32($s) % 360;
?>
<div class="topbar"><div><h1>Ρόλοι & δικαιώματα</h1><div class="sub"><?= count($roles) ?> ρόλοι · <?= $nP ?> δικαιώματα σε <?= count(Perms::MODULES) ?> ενότητες</div></div><div class="grow"></div>
  <?php if (can('users.manage')): ?><a class="btn" href="/users"><?= icon('users', 16) ?><span class="hide-m">Χρήστες</span></a><?php endif; ?>
  <a class="btn primary" href="/roles/new"><?= icon('plus', 16) ?> Νέος ρόλος</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>

  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('shield', 18) ?></span><div><small>Ρόλοι</small><b class="num"><?= count($roles) ?></b><?php if ($custom): ?> <span class="muted">· <?= $custom ?> δικοί σας</span><?php endif; ?></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('users', 18) ?></span><div><small>Χρήστες με ρόλο</small><b class="num"><?= $nUsers ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('key', 18) ?></span><div><small>Δικαιώματα</small><b class="num"><?= $nP ?></b> <span class="muted">· <?= count($sensitive) ?> ευαίσθητα</span></div></div>
    <div class="kpi <?= $unused ? 'warn' : '' ?>"><span class="kpi-ic"><?= icon('info', 18) ?></span><div><small>Ρόλοι χωρίς χρήστες</small><b class="num"><?= $unused ?></b></div></div>
  </div>

  <div class="rl-cards">
    <?php foreach ($roles as $code => [$label, $rp, $sys]): $all = in_array('*', $rp, true); $np = $all ? $nP : count(array_intersect($rp, array_keys($allP))); $mem = $members[$code] ?? []; ?>
      <a class="card rl-card<?= $sys ? ' sys' : '' ?>" href="/roles/<?= e(rawurlencode($code)) ?>" style="--h:<?= $hue((string) $code) ?>">
        <div class="rl-top">
          <span class="rl-ic"><?= icon($all ? 'key' : 'shield', 18) ?></span>
          <div class="rl-t"><b><?= e($label) ?></b><small class="mono"><?= e($code) ?></small></div>
          <?php if ($sys): ?><span class="badge brand" title="Ρόλος συστήματος, δεν αλλάζει"><?= icon('lock', 11) ?> Σύστημα</span><?php endif; ?>
        </div>
        <div class="rl-meter"><span><b class="num"><?= $np ?></b>/<?= $nP ?> δικαιώματα</span><i><em style="width:<?= round(100 * $np / max(1, $nP)) ?>%"></em></i></div>
        <div class="rl-mods">
          <?php foreach (Perms::MODULES as $m => [$ml, $mp]): $k = count(array_filter(array_keys($mp), static fn($p) => $has($rp, $p))); ?>
            <span class="<?= $k === count($mp) ? 'full' : ($k ? 'part' : '') ?>" title="<?= e($ml) ?>: <?= $k ?>/<?= count($mp) ?>"><?= e($ml) ?></span>
          <?php endforeach; ?>
        </div>
        <div class="rl-foot">
          <span class="rl-stack">
            <?php foreach (array_slice($mem, 0, 4) as $u): ?><i style="--h:<?= $hue((string) $u['username']) ?>" title="<?= e($u['name']) ?>" class="<?= $u['active'] ? '' : 'off' ?>"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></i><?php endforeach; ?>
            <?php if (count($mem) > 4): ?><i class="more">+<?= count($mem) - 4 ?></i><?php endif; ?>
          </span>
          <span class="muted"><?= $mem ? count($mem) . (count($mem) === 1 ? ' χρήστης' : ' χρήστες') : 'κανένας χρήστης' ?></span>
          <span class="rl-go"><?= icon('arrow-r', 15) ?></span>
        </div>
      </a>
    <?php endforeach; ?>
    <a class="card rl-card rl-new" href="/roles/new"><span class="rl-ic"><?= icon('plus', 20) ?></span><b>Νέος ρόλος</b><small class="muted">Ξεκινήστε από το μηδέν ή αντιγράψτε έναν υπάρχοντα</small></a>
  </div>

  <div class="card list-card rl-mx-card">
    <div class="card-h"><?= icon('columns', 16) ?><div class="h-t"><b>Πίνακας δικαιωμάτων</b><small>Τι επιτρέπει κάθε ρόλος· κλικ σε στήλη για αλλαγές</small></div></div>
    <div class="us-tools">
      <div class="s1-f" data-mx-f>
        <button type="button" data-f="all" class="on">Όλα <i><?= $nP ?></i></button>
        <button type="button" data-f="diff" title="Δικαιώματα που δεν έχουν όλοι οι ρόλοι">Διαφορές</button>
        <button type="button" data-f="sens">Ευαίσθητα <i><?= count($sensitive) ?></i></button>
      </div>
      <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Αναζήτηση δικαιώματος…" data-mx-q><kbd>/</kbd></label>
    </div>
    <div class="tbl-wrap rl-mx-wrap"><table class="tbl rl-mx">
      <thead><tr><th>Δικαίωμα</th><?php $ci = 0; foreach ($roles as $code => [$label]): $ci++; ?><th class="c" data-col="<?= $ci ?>"><a href="/roles/<?= e(rawurlencode($code)) ?>"><?= e($label) ?></a><small><?= (int) ($counts[$code] ?? 0) ?> χρ.</small></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach (Perms::MODULES as $m => [$ml, $perms]): ?>
        <tr class="rl-mod" data-mod="<?= e($m) ?>"><td><b><?= e($ml) ?></b></td>
          <?php foreach ($roles as [, $rp]): $k = count(array_filter(array_keys($perms), static fn($p) => $has($rp, $p))); ?><td class="c"><span class="rl-frac <?= $k === count($perms) ? 'full' : ($k ? 'part' : '') ?>"><?= $k ?>/<?= count($perms) ?></span></td><?php endforeach; ?>
        </tr>
        <?php foreach ($perms as $p => $pl):
            $vals = array_map(static fn($r) => $has($r[1], $p), $roles); $diff = count(array_unique($vals)) > 1; $sens = in_array($p, $sensitive, true); ?>
          <tr class="rl-p" data-mod-of="<?= e($m) ?>" data-diff="<?= $diff ? 1 : 0 ?>" data-sens="<?= $sens ? 1 : 0 ?>" data-q="<?= e(mb_strtolower($pl . ' ' . $p . ' ' . $ml)) ?>">
            <td><span class="rl-pl"><?= e($pl) ?><?php if ($sens): ?> <span class="rl-sens" title="Ευαίσθητο δικαίωμα: δίνει έλεγχο σε χρήστες, ρυθμίσεις ή ασφάλεια"><?= icon('alert', 11) ?></span><?php endif; ?></span><small class="mono muted"><?= e($p) ?></small></td>
            <?php $ci = 0; foreach ($roles as [, $rp]): $ci++; ?><td class="c" data-col="<?= $ci ?>"><?= $has($rp, $p) ? '<span class="pm-yes">' . icon('check', 13) . '</span>' : '<span class="pm-no"></span>' ?></td><?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
        <tr class="rl-empty" hidden><td colspan="<?= count($roles) + 1 ?>" class="c muted">Κανένα δικαίωμα με αυτά τα κριτήρια.</td></tr>
      </tbody>
    </table></div>
    <div class="rl-legend muted"><span><span class="pm-yes"><?= icon('check', 11) ?></span> επιτρέπεται</span><span><span class="pm-no"></span> δεν επιτρέπεται</span><span><span class="rl-sens"><?= icon('alert', 11) ?></span> ευαίσθητο</span><span class="grow"></span><span>Εξαιρέσεις για έναν χρήστη: Χρήστες → χρήστης → «Δικαιώματα χρήστη». Όλες οι αλλαγές καταγράφονται στο audit.</span></div>
  </div>
</div>
<script>
(function () {
  var $$ = function (s) { return Array.prototype.slice.call(document.querySelectorAll(s)); };
  var f = 'all', q = '', qi = document.querySelector('[data-mx-q]');
  function apply() {
    var mods = {}, n = 0;
    $$('.rl-p').forEach(function (tr) {
      var ok = (f === 'all' || (f === 'diff' ? tr.dataset.diff === '1' : tr.dataset.sens === '1')) && (!q || tr.dataset.q.indexOf(q) >= 0);
      tr.hidden = !ok; if (ok) { n++; mods[tr.dataset.modOf] = 1; }
    });
    $$('.rl-mod').forEach(function (tr) { tr.hidden = !mods[tr.dataset.mod]; });
    document.querySelector('.rl-empty').hidden = n > 0;
    $$('[data-mx-f] button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === f); });
  }
  $$('[data-mx-f] button').forEach(function (b) { b.addEventListener('click', function () { f = b.dataset.f; apply(); }); });
  qi.addEventListener('input', function () { q = qi.value.trim().toLowerCase(); apply(); });
  qi.addEventListener('keydown', function (e) { if (e.key === 'Escape') { qi.value = ''; q = ''; apply(); qi.blur(); } });
  document.addEventListener('keydown', function (e) { var t = e.target; if (e.key === '/' && !(t.matches && t.matches('input,select,textarea'))) { e.preventDefault(); qi.focus(); } });
  // Επισήμανση στήλης ρόλου στο hover
  var tbl = document.querySelector('.rl-mx');
  tbl.addEventListener('mouseover', function (e) {
    var c = e.target.closest('[data-col]'); var col = c ? c.dataset.col : null;
    $$('.rl-mx [data-col]').forEach(function (x) { x.classList.toggle('col-hi', x.dataset.col === col); });
  });
  tbl.addEventListener('mouseleave', function () { $$('.rl-mx .col-hi').forEach(function (x) { x.classList.remove('col-hi'); }); });
})();
</script>
