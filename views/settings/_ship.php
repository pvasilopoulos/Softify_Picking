<?php
/** Ρυθμίσεις → Αποστολές & οθόνη: παρακολούθηση, αντικαταβολές, οθόνη αποθήκης (μέσα στη φόρμα των ρυθμίσεων). */
use App\Controllers\TvController;
use App\Core\Settings;
use App\Services\CodRecon;
use App\Services\Tracking;

$trk = Tracking::config();
$cod = CodRecon::config();
$tv = TvController::config();
$tvUrl = TvController::url();
$last = Settings::meta('tracking_last');
$base = (isset($_SERVER['HTTP_HOST']) ? ((($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] : '');
?>
<div class="set-pane" id="pane-ship">
  <h2>Αποστολές & οθόνη</h2>
  <p class="lead">Παρακολούθηση των voucher από τους μεταφορείς, συμφωνία αντικαταβολών και η οθόνη της αποθήκης για τηλεόραση.</p>
  <input type="hidden" name="ship_form" value="1">

  <?php if (\App\Core\Modules::on('shipments')): ?>
  <section class="card">
    <div class="card-h"><?= icon('truck') ?><div class="h-t"><b>Παρακολούθηση αποστολών</b><small><?= $last ? 'Τελευταίος αυτόματος έλεγχος ' . e(ago((string) ($last['at'] ?? ''))) : 'Δεν έχει γίνει ακόμη αυτόματος έλεγχος' ?></small></div></div>
    <div class="fgrid">
      <label class="f toggle"><input type="checkbox" name="trk_enabled" value="1" <?= $trk['enabled'] ? 'checked' : '' ?>><span><b>Αυτόματος έλεγχος</b><small>Ο συγχρονισμός ρωτά τους μεταφορείς με live API (και τα δοκιμαστικά voucher).</small></span></label>
      <label class="f"><span>Κάθε πόσο ελέγχεται κάθε voucher</span><span class="unit-in"><input class="input" type="number" min="30" max="1440" step="10" name="trk_minutes" value="<?= (int) $trk['minutes'] ?>"><em>λεπτά</em></span></label>
      <label class="f"><span>«Κόλλησε» αν δεν κουνηθεί για</span><span class="unit-in"><input class="input" type="number" min="1" max="30" name="trk_stuck" value="<?= (int) $trk['stuck_days'] ?>"><em>ημέρες</em></span></label>
      <label class="f"><span>Παρακολούθηση για (από την έκδοση)</span><span class="unit-in"><input class="input" type="number" min="7" max="90" name="trk_days" value="<?= (int) $trk['days'] ?>"><em>ημέρες</em></span></label>
    </div>
    <div class="f-hint">Η κατάσταση φαίνεται στην οθόνη <a href="/shipments">Αποστολές</a>. Μεταφορείς χωρίς API ή χειροκίνητα voucher σημειώνονται με το χέρι. Η κατάσταση <b>δεν γράφεται στο SoftOne</b>.</div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('euro') ?><div class="h-t"><b>Αντικαταβολές</b><small>Συμφωνία με το αρχείο απόδοσης του μεταφορέα</small></div></div>
    <div class="fgrid">
      <label class="f"><span>Καθυστέρηση απόδοσης μετά την παράδοση</span><span class="unit-in"><input class="input" type="number" min="1" max="90" name="cod_days" value="<?= (int) $cod['days'] ?>"><em>ημέρες</em></span></label>
    </div>
    <div class="f-hint">Αντικαταβολές που παραδόθηκαν (ή στάλθηκαν, αν δεν υπάρχει παρακολούθηση) πριν από τόσες ημέρες και δεν βρέθηκαν σε αρχείο απόδοσης εμφανίζονται ως «σε καθυστέρηση» στις <a href="/cod">Αντικαταβολές</a>.</div>
  </section>

  <?php endif; ?>
  <?php if (\App\Core\Modules::on('tv')): ?>
  <section class="card">
    <div class="card-h"><?= icon('tv') ?><div class="h-t"><b>Οθόνη αποθήκης</b><small>Τηλεόραση στον τοίχο: αναχωρήσεις courier, εκκρεμότητες, ρυθμός ημέρας · ανανέωση κάθε 30″</small></div></div>
    <?php if ($tvUrl): ?>
      <div class="tv-link"><input class="input mono" readonly value="<?= e($base . $tvUrl) ?>" onclick="this.select()" data-no-dirty>
        <button type="button" class="btn sm" data-copy-tv><?= icon('copy', 15) ?> Αντιγραφή</button>
        <a class="btn sm" href="<?= e($tvUrl) ?>" target="_blank" rel="noopener"><?= icon('eye', 15) ?> Άνοιγμα</a></div>
      <div class="f-hint">Ανοίξτε τον σύνδεσμο στον browser της τηλεόρασης (ή σε mini PC / Chromecast) σε πλήρη οθόνη. <b>Δεν χρειάζεται σύνδεση χρήστη</b>: όποιος έχει τον σύνδεσμο βλέπει την οθόνη, γι' αυτό μην τον δημοσιεύετε. Δεν εμφανίζονται πελάτες ή ποσά.</div>
      <div class="fgrid">
        <label class="f"><span>Τίτλος στην οθόνη</span><input class="input" name="tv_title" maxlength="60" value="<?= e($tv['title']) ?>" placeholder="<?= e(\App\Core\Brand::title()) ?>"></label>
        <label class="f toggle"><input type="checkbox" name="tv_names" value="1" <?= $tv['names'] ? 'checked' : '' ?>><span><b>Ονόματα στην κατάταξη</b><small>Αλλιώς «Picker 1, 2…».</small></span></label>
      </div>
      <div class="tv-acts">
        <button class="btn sm" formaction="/settings/tv" name="tv_do" value="new" onclick="return confirm('Νέος σύνδεσμος; Ο τωρινός θα σταματήσει να δουλεύει.')"><?= icon('sync', 15) ?> Νέος σύνδεσμος</button>
        <button class="btn sm ghost" formaction="/settings/tv" name="tv_do" value="off" onclick="return confirm('Απενεργοποίηση της οθόνης αποθήκης;')"><?= icon('x', 15) ?> Απενεργοποίηση</button>
      </div>
    <?php else: ?>
      <div class="f-hint">Δημιουργήστε έναν μυστικό σύνδεσμο και ανοίξτε τον στην τηλεόραση της αποθήκης. Μπορείτε να τον αλλάξετε ή να τον ακυρώσετε οποτεδήποτε.</div>
      <button class="btn primary sm" formaction="/settings/tv" name="tv_do" value="new"><?= icon('tv', 15) ?> Δημιουργία συνδέσμου</button>
    <?php endif; ?>
  </section>
  <?php endif; ?>
  <script>
  document.querySelectorAll('[data-copy-tv]').forEach(function (b) {
    b.addEventListener('click', function () { var i = b.parentNode.querySelector('input'); i.select(); (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.reject()).catch(function () { document.execCommand('copy'); }); b.lastChild.textContent = ' Αντιγράφηκε'; });
  });
  </script>
</div>
