<?php use App\Core\Auth; ?>
<div class="topbar"><div><h1>Χρήστες</h1><div class="sub"><?= count($users) ?> χρήστες · <?= count(array_filter($users, static fn($u) => $u['online'])) ?> συνδεδεμένοι<?= $license['named'] ? ' · άδεια έως ' . (int) $license['named'] . ' ενεργοί λογαριασμοί' : '' ?></div></div><div class="grow"></div>
  <?php if (can('sessions.manage')): ?><a class="btn" href="/sessions"><?= icon('monitor', 16) ?><span class="hide-m">Συνδέσεις</span></a><?php endif; ?>
  <a class="btn primary" href="/users/new"><?= icon('user', 16) ?> Νέος χρήστης</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="card"><div class="tbl-wrap"><table class="tbl">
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
