<?php use App\Core\Sessions; ?>
<div class="topbar"><div><h1>Ο λογαριασμός μου</h1><div class="sub"><?= e($u['name']) ?> · <span class="mono"><?= e($u['username']) ?></span></div></div></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if ($forced): ?>
    <div class="flash warning"><?= icon('lock', 17) ?><span><b>Πρέπει να αλλάξετε τα στοιχεία σύνδεσης πριν συνεχίσετε.</b> Ο λογαριασμός σας έχει αρχικό κωδικό ή PIN, ή ο διαχειριστής ζήτησε αλλαγή.</span></div>
  <?php endif; ?>
  <form method="post" action="/account/password" class="settings" autocomplete="off" style="max-width:760px">
    <?= csrf_field() ?>
    <section class="card">
      <div class="card-h"><?= icon('lock') ?> Αλλαγή κωδικού / PIN</div>
      <div class="fgrid">
        <label class="f wide"><span>Τρέχων κωδικός ή PIN</span><input class="input" type="password" name="current" required autocomplete="current-password" autofocus></label>
        <label class="f"><span>Νέος κωδικός</span><input class="input" type="password" name="password" autocomplete="new-password" minlength="8"></label>
        <label class="f"><span>Επιβεβαίωση νέου κωδικού</span><input class="input" type="password" name="password2" autocomplete="new-password"></label>
        <label class="f"><span>Νέο PIN (PDA / κινητό)</span><input class="input" type="password" name="pin" inputmode="numeric" pattern="\d{4,8}" autocomplete="off"></label>
      </div>
      <div class="f-hint">Κωδικός: τουλάχιστον 8 χαρακτήρες με γράμματα και αριθμούς. PIN: 4–8 ψηφία, όχι επαναλαμβανόμενα ή διαδοχικά (π.χ. 1111, 1234). Με την αλλαγή αποσυνδέεστε από τα άλλα τερματικά.</div>
    </section>
    <div class="save-row"><button class="btn primary lg"><?= icon('check', 17) ?> Αποθήκευση</button></div>
  </form>

  <section class="card" style="max-width:760px;margin-top:18px">
    <div class="card-h"><?= icon('monitor') ?> Πρόσφατες συνδέσεις μου</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Έναρξη</th><th>Τερματικό</th><th class="hide-m">IP</th><th>Κατάσταση</th></tr></thead>
      <tbody>
      <?php foreach ($sessions as $s): ?>
        <tr><td><?= e(dt($s['started_at'])) ?></td><td><?= e($s['terminal_name'] ?? '—') ?></td><td class="hide-m mono"><?= e($s['ip']) ?></td>
          <td><?= $s['ended_at'] === null ? ((int) $s['id'] === (int) ($_SESSION['sess'] ?? 0) ? '<span class="badge ok">Αυτή η σύνδεση</span>' : '<span class="badge brand">Ενεργή</span>') : '<span class="muted">' . e(Sessions::endReasonText($s['end_reason'])) . ' · ' . e(dt($s['ended_at'])) . '</span>' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
</div>
