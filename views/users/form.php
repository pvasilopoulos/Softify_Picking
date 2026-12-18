<?php
use App\Core\Auth;
use App\Core\Perms;
use App\Core\Sessions;

$roles = Auth::roles();
$curRole = $u['role'] ?? 'picker';
$canRoles = can('roles.manage');
$locked = $u && $u['locked_until'] && strtotime((string) $u['locked_until']) > time();
?>
<div class="topbar"><a class="btn ghost sm" href="/users" aria-label="Πίσω">←</a><div><h1><?= $u ? e($u['name']) : 'Νέος χρήστης' ?></h1><?php if ($u): ?><div class="sub mono"><?= e($u['username']) ?></div><?php endif; ?></div></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <form method="post" action="/users" class="settings" autocomplete="off" style="max-width:860px">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($u['id'] ?? 0) ?>">
    <section class="card">
      <div class="card-h"><?= icon('user') ?> Στοιχεία</div>
      <div class="fgrid">
        <label class="f"><span>Ονοματεπώνυμο</span><input class="input" name="name" value="<?= e($u['name'] ?? '') ?>" required></label>
        <label class="f"><span>Όνομα χρήστη</span><input class="input" name="username" value="<?= e($u['username'] ?? '') ?>" required autocapitalize="none"></label>
        <label class="f wide"><span>Ρόλος</span>
          <div class="role-pick">
            <?php foreach ($roles as $k => [$l, $perms]): ?>
              <label><input type="radio" name="role" value="<?= e($k) ?>" data-perms="<?= e(json_encode($perms)) ?>" <?= $curRole === $k ? 'checked' : '' ?>><span><b><?= e($l) ?></b><small><?= $perms === ['*'] ? 'Όλα τα δικαιώματα' : count($perms) . ' δικαιώματα' ?></small></span></label>
            <?php endforeach; ?>
          </div>
          <?php if ($canRoles): ?><small class="f-hint"><a href="/roles">Διαχείριση ρόλων →</a></small><?php endif; ?>
        </label>
      </div>
    </section>

    <section class="card">
      <div class="card-h"><?= icon('shield') ?> Δικαιώματα χρήστη <small class="muted" style="font-weight:500;margin-left:6px">εξαιρέσεις από τον ρόλο</small></div>
      <?php if (!$canRoles): ?><div class="f-hint">Εξαιρέσεις δικαιωμάτων αλλάζουν μόνο χρήστες με δικαίωμα «Διαχείριση ρόλων».</div><?php endif; ?>
      <div class="tbl-wrap"><table class="tbl perm-tbl">
        <thead><tr><th>Δικαίωμα</th><th class="c">Από ρόλο</th><th>Για αυτόν τον χρήστη</th></tr></thead>
        <tbody>
        <?php foreach (Perms::MODULES as $m => [$ml, $perms]): ?>
          <tr class="perm-mod"><td colspan="3"><b><?= e($ml) ?></b></td></tr>
          <?php foreach ($perms as $p => $pl): $ov = array_key_exists($p, $overrides) ? ($overrides[$p] ? 'allow' : 'deny') : ''; ?>
            <tr>
              <td><?= e($pl) ?> <small class="muted mono"><?= e($p) ?></small></td>
              <td class="c" data-role-has="<?= e($p) ?>">—</td>
              <td><select class="select sm" name="perm[<?= e($p) ?>]" <?= $canRoles ? '' : 'disabled' ?>>
                <option value="" <?= $ov === '' ? 'selected' : '' ?>>Όπως ο ρόλος</option>
                <option value="allow" <?= $ov === 'allow' ? 'selected' : '' ?>>✓ Επιτρέπεται</option>
                <option value="deny" <?= $ov === 'deny' ? 'selected' : '' ?>>✕ Απαγορεύεται</option>
              </select></td>
            </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="f-hint">Ο ρόλος Διαχειριστή έχει πάντα όλα τα δικαιώματα· οι εξαιρέσεις δεν εφαρμόζονται σε αυτόν.</div>
    </section>

    <section class="card">
      <div class="card-h"><?= icon('lock') ?> Σύνδεση & ασφάλεια</div>
      <div class="fgrid">
        <label class="f"><span>Κωδικός <?= $u ? '(κενό = χωρίς αλλαγή)' : '' ?></span><input class="input" type="password" name="password" autocomplete="new-password" minlength="8"></label>
        <label class="f"><span>PIN για PDA / κινητό <?= $u && $u['pin_hash'] ? '(ορισμένο)' : '' ?></span><input class="input" type="password" name="pin" inputmode="numeric" pattern="\d{4,8}" autocomplete="off"></label>
        <label class="f"><span>Προεπιλεγμένος σταθμός εργασίας (εκτυπωτές)</span><select class="select" name="workstation_id"><option value="">— Κανένας —</option><?php foreach (\App\Services\Workstations::all() as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (int) ($u['workstation_id'] ?? 0) === (int) $w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?></select></label>
        <div class="f"></div>
        <label class="f toggle wide"><input type="checkbox" name="active" value="1" <?= !$u || $u['active'] ? 'checked' : '' ?>><span><b>Ενεργός</b><small>Οι ανενεργοί χρήστες δεν μπορούν να συνδεθούν· με την απενεργοποίηση αποσυνδέονται αμέσως.</small></span></label>
        <label class="f toggle wide"><input type="checkbox" name="must_change" value="1" <?= !$u || $u['must_change'] ? 'checked' : '' ?>><span><b>Αλλαγή κωδικού στην επόμενη σύνδεση</b><small>Ο χρήστης ορίζει δικό του κωδικό/PIN πριν δουλέψει.</small></span></label>
        <?php if ($u): ?>
          <label class="f toggle wide"><input type="checkbox" name="logout_all" value="1"><span><b>Αποσύνδεση από όλα τα τερματικά</b><small>Κλείνει όλες τις ενεργές συνδέσεις του χρήστη με την αποθήκευση.</small></span></label>
          <?php if ($locked): ?><label class="f toggle wide"><input type="checkbox" name="unlock" value="1" checked><span><b>Ξεκλείδωμα λογαριασμού</b><small>Κλειδώθηκε μετά από αποτυχημένες προσπάθειες, έως <?= e(dt($u['locked_until'], 'H:i')) ?>.</small></span></label><?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="f-hint">Κωδικός: ≥ 8 χαρακτήρες με γράμματα και αριθμούς. Μετά από <?= Auth::MAX_FAILS ?> λάθος προσπάθειες ο λογαριασμός κλειδώνει για <?= Auth::LOCK_MIN ?> λεπτά.</div>
    </section>
    <div class="save-row"><button class="btn primary lg"><?= icon('check', 17) ?> Αποθήκευση</button></div>
  </form>

  <?php if ($sessions): ?>
  <section class="card" style="max-width:860px;margin-top:18px">
    <div class="card-h"><?= icon('monitor') ?> Πρόσφατες συνδέσεις</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Έναρξη</th><th>Τερματικό</th><th class="hide-m">IP</th><th>Κατάσταση</th></tr></thead>
      <tbody>
      <?php foreach ($sessions as $s): ?>
        <tr><td><?= e(dt($s['started_at'])) ?></td><td><?= e($s['terminal_name'] ?? '—') ?></td><td class="hide-m mono"><?= e($s['ip']) ?></td>
          <td><?= $s['ended_at'] === null ? '<span class="badge ok">Ενεργή · ' . e(ago($s['last_seen'])) . '</span>' : '<span class="muted">' . e(Sessions::endReasonText($s['end_reason'])) . ' · ' . e(dt($s['ended_at'])) . '</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if (can('audit.view')): ?><div class="f-hint"><a href="/audit?user=<?= (int) $u['id'] ?>&from=<?= date('Y-m-d', strtotime('-30 days')) ?>">Όλες οι ενέργειες του χρήστη στο audit →</a></div><?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<script>
(function () {
  function sync() {
    var r = document.querySelector('input[name=role]:checked'); if (!r) { return; }
    var perms = JSON.parse(r.dataset.perms || '[]'), all = perms.indexOf('*') >= 0;
    document.querySelectorAll('[data-role-has]').forEach(function (td) {
      var has = all || perms.indexOf(td.dataset.roleHas) >= 0;
      td.innerHTML = has ? '<span class="badge ok">✓</span>' : '<span class="muted">—</span>';
    });
  }
  document.querySelectorAll('input[name=role]').forEach(function (r) { r.addEventListener('change', sync); });
  sync();
})();
</script>
