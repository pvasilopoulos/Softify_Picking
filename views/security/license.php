<?php
use App\Core\Audit;
use App\Core\License;
use App\Core\Perms;

$L = $license;
$state = $L['licensed'] ? ($L['grace'] ? 'warn' : 'ok') : 'bad';
$stateText = $L['licensed'] ? ($L['grace'] ? 'Έληξε — περίοδος χάριτος' : 'Ενεργή άδεια') : ($L['error'] ? 'Μη έγκυρη άδεια' : 'Χωρίς άδεια');
$left = $L['days_left'];
/** Μετρητής χρήσης: τιμή / όριο με μπάρα */
$meter = static function (string $label, string $ic, int $used, int $max, string $hint = '') {
    $pct = $max > 0 ? min(100, (int) round($used * 100 / $max)) : 0;
    $cls = $max === 0 ? 'inf' : ($pct >= 100 ? 'bad' : ($pct >= 80 ? 'warn' : 'ok'));
    return '<div class="meter ' . $cls . '"><div class="meter-top"><span class="meter-ic">' . icon($ic, 16) . '</span><span>' . e($label) . '</span></div>'
        . '<div class="meter-val num"><b>' . $used . '</b><span>/ ' . ($max > 0 ? $max : '∞') . '</span></div>'
        . '<div class="meter-bar"><i style="width:' . ($max > 0 ? max(2, $pct) : 100) . '%"></i></div>'
        . ($hint !== '' ? '<small>' . e($hint) . '</small>' : '') . '</div>';
};
?>
<div class="topbar"><div><h1>Άδεια χρήσης & ασφάλεια</h1><div class="sub"><?= $L['licensed'] ? 'Αδειοδοτημένο σε ' . e((string) $L['customer']) : 'Χωρίς έγκυρη άδεια' ?></div></div></div>
<div class="content lic-page">
  <?= partial('partials/flashes') ?>
  <?php if (can('license.manage')): ?>

  <section class="card lic-hero <?= $state ?>">
    <div class="lic-main">
      <div class="lic-seal"><?= icon($state === 'ok' ? 'shield' : 'alert', 26) ?></div>
      <div class="lic-id">
        <span class="badge <?= $state ?>"><span class="dot"></span><?= e($stateText) ?></span>
        <h2><?= e((string) ($L['customer'] ?? 'Χωρίς άδεια')) ?></h2>
        <div class="lic-sub">
          <?php if ($L['expires']): ?>
            Λήξη <b><?= e(date('d/m/Y', strtotime((string) $L['expires']))) ?></b>
            <?php if ($left !== null): ?><span class="lic-left <?= $left < 0 ? 'bad' : ($left <= 30 ? 'warn' : '') ?>"><?= $left >= 0 ? 'σε ' . $left . ' ημέρες' : 'πριν ' . abs($left) . ' ημέρες' ?></span><?php endif; ?>
          <?php elseif ($L['licensed']): ?>Χωρίς ημερομηνία λήξης<?php else: ?>Ισχύουν τα όρια χωρίς άδεια<?php endif; ?>
        </div>
      </div>
      <div class="lic-install">
        <small><?= icon('id', 14) ?> Install ID</small>
        <div class="copy-chip"><code id="instId"><?= e($installId) ?></code><button type="button" class="btn ghost sm" data-copy="#instId" title="Αντιγραφή"><?= icon('copy', 14) ?> Αντιγραφή</button></div>
        <small class="muted">Στείλτε το στον προμηθευτή για νέα ή μεγαλύτερη άδεια.</small>
      </div>
    </div>
    <?php if ($L['error']): ?><div class="flash error lic-err"><?= icon('alert', 16) ?><span><?= e($L['error']) ?></span></div><?php endif; ?>
    <div class="meters">
      <?= $meter('Ταυτόχρονοι χρήστες', 'users', (int) $usage['users'], (int) $L['users'], 'συνδεδεμένοι τώρα') ?>
      <?= $meter('Τερματικά', 'monitor', (int) $usage['terminals'], (int) $L['terminals'], 'ενεργοί σταθμοί εργασίας') ?>
      <?= $meter('Ενεργοί λογαριασμοί', 'user', (int) $named, (int) $L['named'], $L['named'] ? 'λογαριασμοί χρηστών' : 'χωρίς όριο λογαριασμών') ?>
    </div>
    <details class="lic-key" <?= $L['licensed'] ? '' : 'open' ?>>
      <summary><?= icon('key', 16) ?><span><?= $L['licensed'] ? 'Αλλαγή κλειδιού άδειας' : 'Εγκατάσταση κλειδιού άδειας' ?></span><?= icon('chevron', 16) ?></summary>
      <form method="post" action="/license" class="lic-key-form">
        <?= csrf_field() ?>
        <textarea class="input mono" name="key" rows="3" placeholder="Επικολλήστε εδώ το κλειδί (MYS1.…)" required spellcheck="false"></textarea>
        <div class="lic-key-actions">
          <span class="muted">Ψηφιακά υπογεγραμμένο κλειδί. Χωρίς άδεια ισχύουν <?= License::UNLICENSED['users'] ?> χρήστες / <?= License::UNLICENSED['terminals'] ?> τερματικά.</span>
          <?php if ($L['licensed'] || $L['error']): ?><button class="btn sm danger-o" form="licRemove"><?= icon('trash', 14) ?> Αφαίρεση</button><?php endif; ?>
          <button class="btn primary"><?= icon('check', 16) ?> Εγκατάσταση</button>
        </div>
      </form>
      <?php if ($L['licensed'] || $L['error']): ?>
        <form method="post" action="/license" id="licRemove" hidden onsubmit="return confirm('Αφαίρεση της άδειας; Θα ισχύσουν τα όρια χωρίς άδεια.')"><?= csrf_field() ?><input type="hidden" name="remove" value="1"></form>
      <?php endif; ?>
    </details>
  </section>

  <form method="post" action="/license/policy" class="lic-policy" id="policy">
    <?= csrf_field() ?>
    <section class="card">
      <div class="card-h"><span class="h-ic"><?= icon('lock', 16) ?></span><div class="h-t"><b>Συνδέσεις</b><small>Αδράνεια και ταυτόχρονες συνδέσεις</small></div></div>
      <div class="card-b">
        <div class="fgrid2">
          <label class="f"><span>Αποσύνδεση σε αδράνεια</span><div class="input-unit"><input class="input" type="number" name="idle_minutes" min="5" max="1440" value="<?= (int) $idle ?>"><em>λεπτά</em></div></label>
          <label class="f"><span>Διατήρηση audit log</span><div class="input-unit"><input class="input" type="number" name="audit_days" min="0" max="3650" value="<?= (int) $auditDays ?>"><em>ημέρες</em></div><small class="muted">0 = για πάντα</small></label>
        </div>
        <label class="switch-row"><input type="checkbox" name="single_session" value="1" <?= $single ? 'checked' : '' ?>><i class="sw"></i><span><b>Μία σύνδεση ανά χρήστη</b><small>Ο ίδιος χρήστης δεν συνδέεται ταυτόχρονα από δεύτερο τερματικό· μπορεί να «πάρει» τη σύνδεση, κλείνοντας την άλλη.</small></span></label>
        <p class="note"><?= icon('info', 15) ?><span>Ένα ανοιχτό παράθυρο της εφαρμογής κρατά τη σύνδεση ενεργή· όταν κλείσει, η θέση ελευθερώνεται μετά το όριο αδράνειας.</span></p>
      </div>
    </section>

    <section class="card">
      <div class="card-h"><span class="h-ic"><?= icon('activity', 16) ?></span><div class="h-t"><b>Καταγραφή ανά ενότητα</b><small>Τα συμβάντα ασφαλείας καταγράφονται πάντα</small></div></div>
      <div class="lvl-list">
        <?php foreach (Perms::moduleLabels() as $m => $l): $cur = $levels[$m] ?? 'basic'; ?>
          <div class="lvl-row"><span><?= e($l) ?></span>
            <div class="seg sm lvl"><?php foreach (Audit::LEVELS as $k => $kl): ?><label><input type="radio" name="level[<?= e($m) ?>]" value="<?= $k ?>" <?= $cur === $k ? 'checked' : '' ?>><?= e($kl) ?></label><?php endforeach; ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="lvl-legend">
        <span><b>Μόνο ασφάλεια</b>συνδέσεις, αρνήσεις, αλλαγές δικαιωμάτων</span>
        <span><b>Βασικό</b>+ συγχρονισμός, picking, εκτέλεση, vouchers</span>
        <span><b>Αναλυτικό</b>+ κάθε σελίδα / ενέργεια με διάρκεια</span>
      </div>
    </section>
    <div class="lic-save"><span class="muted">Οι αλλαγές ισχύουν αμέσως για νέες συνδέσεις.</span><button class="btn primary"><?= icon('check', 16) ?> Αποθήκευση πολιτικής</button></div>
  </form>
  <?php endif; ?>
<?php if ($issuer): ?>
  <?= partial('security/_issuer', ['I' => $issuer, 'installId' => $installId]) ?>
<?php endif; ?>
</div>
