<?php
use App\Core\Audit;
use App\Core\Perms;

$L = $license;
$row = static fn(string $k, string $v) => '<div class="kv"><span>' . e($k) . '</span><b>' . $v . '</b></div>';
?>
<div class="topbar"><div><h1>Άδεια χρήσης & ασφάλεια</h1><div class="sub"><?= $L['licensed'] ? 'Αδειοδοτημένο: ' . e((string) $L['customer']) : 'Χωρίς έγκυρη άδεια' ?></div></div></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if (can('license.manage')): ?>
  <div class="split" style="align-items:start">
    <section class="card">
      <div class="card-h"><?= icon('key') ?> Άδεια χρήσης</div>
      <?php if ($L['error']): ?><div class="flash error" style="margin:0 0 12px"><?= icon('alert', 16) ?><span><?= e($L['error']) ?></span></div><?php endif; ?>
      <?= $row('Κατάσταση', $L['licensed'] ? ($L['grace'] ? '<span class="badge warn">Έληξε — περίοδος χάριτος</span>' : '<span class="badge ok">Έγκυρη</span>') : '<span class="badge bad">Χωρίς άδεια</span>') ?>
      <?= $row('Πελάτης', e((string) ($L['customer'] ?? '—'))) ?>
      <?= $row('Ταυτόχρονοι χρήστες', $usage['users'] . ' / ' . (int) $L['users']) ?>
      <?= $row('Τερματικά', $usage['terminals'] . ' / ' . (int) $L['terminals']) ?>
      <?= $row('Ενεργοί λογαριασμοί', $named . ' / ' . ($L['named'] ? (int) $L['named'] : 'απεριόριστοι')) ?>
      <?= $row('Λήξη', $L['expires'] ? e(date('d/m/Y', strtotime((string) $L['expires']))) . ($L['days_left'] !== null && $L['days_left'] >= 0 ? ' <small class="muted">(σε ' . (int) $L['days_left'] . ' ημέρες)</small>' : '') : 'Χωρίς λήξη') ?>
      <?= $row('Install ID', '<span class="mono">' . e($installId) . '</span>') ?>
      <form method="post" action="/license" style="margin-top:14px">
        <?= csrf_field() ?>
        <label class="f"><span>Κλειδί άδειας</span><textarea class="input mono" name="key" rows="4" placeholder="MYS1.…" required style="font-size:12px"></textarea></label>
        <div style="display:flex;gap:8px;margin-top:10px"><button class="btn primary"><?= icon('check', 16) ?> Εγκατάσταση άδειας</button></div>
      </form>
      <?php if ($L['licensed'] || $L['error']): ?>
        <form method="post" action="/license" style="margin-top:8px" onsubmit="return confirm('Αφαίρεση της άδειας; Θα ισχύσουν τα όρια χωρίς άδεια.')"><?= csrf_field() ?><input type="hidden" name="remove" value="1"><button class="btn ghost sm" style="color:var(--bad)">Αφαίρεση άδειας</button></form>
      <?php endif; ?>
      <div class="f-hint">Η άδεια είναι ψηφιακά υπογεγραμμένη και δεν αλλάζει χειροκίνητα. Για νέα ή μεγαλύτερη άδεια στείλτε στον προμηθευτή το Install ID. Χωρίς άδεια ισχύουν <?= \App\Core\License::UNLICENSED['users'] ?> χρήστες / <?= \App\Core\License::UNLICENSED['terminals'] ?> τερματικά.</div>
    </section>

    <section class="card" id="policy">
      <div class="card-h"><?= icon('shield') ?> Πολιτική συνδέσεων & audit</div>
      <form method="post" action="/license/policy" class="settings">
        <?= csrf_field() ?>
        <div class="fgrid">
          <label class="f"><span>Αποσύνδεση μετά από αδράνεια (λεπτά)</span><input class="input" type="number" name="idle_minutes" min="5" max="1440" value="<?= (int) $idle ?>"></label>
          <label class="f"><span>Διατήρηση audit (ημέρες, 0 = για πάντα)</span><input class="input" type="number" name="audit_days" min="0" max="3650" value="<?= (int) $auditDays ?>"></label>
          <label class="f toggle wide"><input type="checkbox" name="single_session" value="1" <?= $single ? 'checked' : '' ?>><span><b>Μία σύνδεση ανά χρήστη</b><small>Ο ίδιος χρήστης δεν συνδέεται ταυτόχρονα από δεύτερο τερματικό (μπορεί να «πάρει» τη σύνδεση, κλείνοντας την άλλη).</small></span></label>
        </div>
        <div class="f-hint" style="margin-top:6px">Ένα ανοιχτό παράθυρο της εφαρμογής κρατά τη σύνδεση ενεργή· όταν κλείσει, η θέση ελευθερώνεται μετά το όριο αδράνειας.</div>
        <div class="tbl-wrap" style="margin-top:12px"><table class="tbl">
          <thead><tr><th>Module</th><th>Επίπεδο καταγραφής</th></tr></thead>
          <tbody>
          <?php foreach (Perms::moduleLabels() as $m => $l): ?>
            <tr><td><?= e($l) ?></td><td><select class="select sm" name="level[<?= e($m) ?>]"><?php foreach (Audit::LEVELS as $k => $kl): ?><option value="<?= $k ?>" <?= ($levels[$m] ?? 'basic') === $k ? 'selected' : '' ?>><?= e($kl) ?></option><?php endforeach; ?></select></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <div class="f-hint"><b>Μόνο ασφάλεια:</b> συνδέσεις, αποτυχίες, αρνήσεις πρόσβασης, αλλαγές δικαιωμάτων. <b>Βασικό:</b> και οι επιχειρησιακές ενέργειες (συγχρονισμός, picking, εκτέλεση, vouchers). <b>Αναλυτικό:</b> και κάθε σελίδα/ενέργεια με διάρκεια. Τα συμβάντα ασφαλείας καταγράφονται πάντα.</div>
        <div class="save-row"><button class="btn primary"><?= icon('check', 16) ?> Αποθήκευση πολιτικής</button></div>
      </form>
    </section>
  </div>
  <?php endif; ?>
<?php if ($issuer): ?>
  <?= partial('security/_issuer', ['I' => $issuer, 'installId' => $installId]) ?>
<?php endif; ?>
</div>
