<?php use App\Core\Auth; ?>
<div class="topbar"><div><h1>Χρήστες</h1><div class="sub"><?= count($users) ?> χρήστες · <?= count(array_filter($users, static fn($u) => $u['online'])) ?> συνδεδεμένοι<?= $license['named'] ? ' · άδεια έως ' . (int) $license['named'] . ' ενεργοί λογαριασμοί' : '' ?></div></div><div class="grow"></div>
  <?php if (can('sessions.manage')): ?><a class="btn" href="/sessions"><?= icon('monitor', 16) ?><span class="hide-m">Συνδέσεις</span></a><?php endif; ?>
  <a class="btn primary" href="/users/new"><?= icon('user', 16) ?> Νέος χρήστης</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php
  $nOn = count(array_filter($users, static fn($u) => $u['online']));
  $nAct = count(array_filter($users, static fn($u) => $u['active']));
  $nAttn = count(array_filter($users, static fn($u) => $u['active'] && ($u['must_change'] || ($u['locked_until'] && strtotime((string) $u['locked_until']) > time()))));
  ?>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('users', 18) ?></span><div><small>Ενεργοί λογαριασμοί</small><b class="num"><?= $nAct ?></b><?= $license['named'] ? ' <span class="muted num">/ ' . (int) $license['named'] . '</span>' : '' ?></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('monitor', 18) ?></span><div><small>Συνδεδεμένοι τώρα</small><b class="num"><?= $nOn ?></b> <span class="muted num">/ <?= (int) $license['users'] ?></span></div></div>
    <div class="kpi <?= $nAttn ? 'warn' : '' ?>"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Θέλουν προσοχή</small><b class="num"><?= $nAttn ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Εκτελέσεις σήμερα</small><b class="num"><?= array_sum(array_map(static fn($u) => (int) $u['today'], $users)) ?></b></div></div>
  </div>
  <div class="card list-card"><div class="card-h"><?= icon('user', 16) ?><div class="h-t"><b>Λογαριασμοί</b><small>Κλικ σε έναν χρήστη για στοιχεία, ρόλο και δικαιώματα</small></div></div><div class="tbl-wrap"><table class="tbl users-tbl">
    <thead><tr><th>Χρήστης</th><th>Ρόλος</th><th>Σύνδεση</th><th class="r hide-m">Εκτελέσεις σήμερα</th><th>Κατάσταση</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $locked = $u['locked_until'] && strtotime((string) $u['locked_until']) > time(); ?>
      <tr onclick="location.href='/users/<?= (int) $u['id'] ?>'">
        <td><div style="display:flex;gap:10px;align-items:center"><span class="avatar" style="width:32px;height:32px;font-size:12px"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span><div class="cust"><b><?= e($u['name']) ?></b><small class="mono"><?= e($u['username']) ?></small></div></div></td>
        <td><span class="badge <?= $u['role'] === 'admin' ? 'brand' : '' ?>"><?= e(Auth::roleLabel($u['role'])) ?></span><?= $u['perms'] ? ' <span class="badge warn" title="Έχει εξαιρέσεις δικαιωμάτων">+εξαιρέσεις</span>' : '' ?></td>
        <td><?= $u['online'] ? '<span class="badge ok"><span class="dot"></span> Συνδεδεμένος' . ($u['online_at'] ? ' · ' . e($u['online_at']) : '') . '</span>' : '<span class="muted">' . e(ago($u['last_login_at'])) . '</span>' ?><?= $u['pin_hash'] ? ' <small class="muted">· PIN</small>' : '' ?></td>
        <td class="r num hide-m"><?= (int) $u['today'] ?></td>
        <td><?= !$u['active'] ? '<span class="badge">Ανενεργός</span>' : ($locked ? '<span class="badge bad">Κλειδωμένος</span>' : ($u['must_change'] ? '<span class="badge warn">Αλλαγή κωδικού</span>' : '<span class="badge ok">Ενεργός</span>')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
</div>
