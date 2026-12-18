<?php use App\Core\Auth; ?>
<div class="topbar"><div><h1>Χρήστες</h1><div class="sub"><?= count($users) ?> χρήστες</div></div><div class="grow"></div><a class="btn primary" href="/users/new"><?= icon('user', 16) ?> Νέος χρήστης</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="card"><div class="tbl-wrap"><table class="tbl">
    <thead><tr><th>Χρήστης</th><th>Ρόλος</th><th class="hide-m">Σύνδεση</th><th class="r hide-m">Εκτελέσεις σήμερα</th><th>Κατάσταση</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr onclick="location.href='/users/<?= (int) $u['id'] ?>'">
        <td><div style="display:flex;gap:10px;align-items:center"><span class="avatar" style="width:32px;height:32px;font-size:12px"><?= e(mb_strtoupper(mb_substr($u['name'], 0, 1))) ?></span><div class="cust"><b><?= e($u['name']) ?></b><small class="mono"><?= e($u['username']) ?></small></div></div></td>
        <td><span class="badge <?= $u['role'] === 'admin' ? 'brand' : '' ?>"><?= e(Auth::roleLabel($u['role'])) ?></span></td>
        <td class="hide-m muted"><?= e(ago($u['last_login_at'])) ?><?= $u['pin_hash'] ? ' · PIN' : '' ?></td>
        <td class="r num hide-m"><?= (int) $u['today'] ?></td>
        <td><?= $u['active'] ? '<span class="badge ok">Ενεργός</span>' : '<span class="badge">Ανενεργός</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
</div>
