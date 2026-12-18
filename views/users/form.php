<?php use App\Core\Auth; ?>
<div class="topbar"><a class="btn ghost sm" href="/users" aria-label="Πίσω">←</a><div><h1><?= $u ? e($u['name']) : 'Νέος χρήστης' ?></h1></div></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <form method="post" action="/users" class="settings" autocomplete="off" style="max-width:760px">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($u['id'] ?? 0) ?>">
    <section class="card">
      <div class="card-h"><?= icon('user') ?> Στοιχεία</div>
      <div class="fgrid">
        <label class="f"><span>Ονοματεπώνυμο</span><input class="input" name="name" value="<?= e($u['name'] ?? '') ?>" required></label>
        <label class="f"><span>Όνομα χρήστη</span><input class="input" name="username" value="<?= e($u['username'] ?? '') ?>" required autocapitalize="none"></label>
        <label class="f wide"><span>Ρόλος</span>
          <div class="role-pick">
            <?php foreach (Auth::ROLES as $k => [$l, $perms]): ?>
              <label><input type="radio" name="role" value="<?= $k ?>" <?= ($u['role'] ?? 'picker') === $k ? 'checked' : '' ?>><span><b><?= e($l) ?></b><small><?= $perms === ['*'] ? 'Όλα τα δικαιώματα' : e(implode(' · ', array_map(static fn($p) => ['orders.view' => 'Παραγγελίες', 'orders.sync' => 'Συγχρονισμός', 'batches.create' => 'Batches', 'batches.assign' => 'Ανάθεση', 'batches.view_all' => 'Όλα τα batches', 'picking.run' => 'Picking', 'execute.run' => 'Εκτέλεση', 'soft1.monitor' => 'SoftOne'][$p] ?? $p, $perms))) ?></small></span></label>
            <?php endforeach; ?>
          </div>
        </label>
      </div>
    </section>
    <section class="card">
      <div class="card-h"><?= icon('link') ?> Σύνδεση</div>
      <div class="fgrid">
        <label class="f"><span>Κωδικός <?= $u ? '(κενό = χωρίς αλλαγή)' : '' ?></span><input class="input" type="password" name="password" autocomplete="new-password" minlength="8"></label>
        <label class="f"><span>PIN για PDA / κινητό <?= $u && $u['pin_hash'] ? '(ορισμένο)' : '' ?></span><input class="input" type="password" name="pin" inputmode="numeric" pattern="\d{4,8}" autocomplete="off"></label>
        <label class="f"><span>Προεπιλεγμένος σταθμός εργασίας (εκτυπωτές)</span><select class="select" name="workstation_id"><option value="">— Κανένας —</option><?php foreach (\App\Services\Workstations::all() as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (int) ($u['workstation_id'] ?? 0) === (int) $w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?></select></label>
        <label class="f toggle wide"><input type="checkbox" name="active" value="1" <?= !$u || $u['active'] ? 'checked' : '' ?>><span><b>Ενεργός</b><small>Οι ανενεργοί χρήστες δεν μπορούν να συνδεθούν.</small></span></label>
      </div>
    </section>
    <div class="save-row"><button class="btn primary lg"><?= icon('check', 17) ?> Αποθήκευση</button></div>
  </form>
</div>
