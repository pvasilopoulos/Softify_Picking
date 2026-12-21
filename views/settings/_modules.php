<?php
/** Ρυθμίσεις → Modules: ποιες λειτουργίες είναι ενεργές στην εταιρεία (μέσα στη φόρμα των ρυθμίσεων· marker modules_form). */
use App\Core\License;
use App\Core\Modules;

$mods = Modules::all();
$lic = License::info();
$licMods = $lic['modules'] ?? null;
?>
<div class="set-pane" id="pane-modules">
  <h2>Modules</h2>
  <p class="lead">Προαιρετικές λειτουργίες της εφαρμογής. Ένα ανενεργό module δεν εμφανίζεται στο μενού, οι σελίδες του δεν ανοίγουν, τα δικαιώματά του δεν ισχύουν και ο συγχρονισμός δεν το τρέχει. <b>Τα δεδομένα του μένουν</b> και ξαναεμφανίζονται όταν το ενεργοποιήσετε.</p>
  <input type="hidden" name="modules_form" value="1">

  <div class="mod-lic">
    <?= icon('key', 16) ?>
    <?php if (is_array($licMods)): ?>
      <span>Η άδεια χρήσης περιλαμβάνει <b><?= count(array_intersect($licMods, array_keys($mods))) ?></b> από τα <?= count($mods) ?> modules. Για τα υπόλοιπα χρειάζεται νέα άδεια.</span>
    <?php else: ?>
      <span>Η άδεια χρήσης δεν περιορίζει τα modules: μπορείτε να ενεργοποιήσετε όποιο θέλετε.</span>
    <?php endif; ?>
  </div>

  <?php if (!$mods): ?>
    <div class="empty">Δεν υπάρχουν modules στον φάκελο <code>modules/</code>.</div>
  <?php else: ?>
  <div class="mod-grid">
    <?php foreach ($mods as $c => $m):
        $licensed = Modules::licensed($c);
        $on = Modules::on($c);
        $sw = Modules::switched($c);
        $why = Modules::why($c);
        $deps = array_map(static fn($d) => Modules::get($d)['name'] ?? $d, $m['depends']);
        $users = array_map(static fn($d) => Modules::get($d)['name'] ?? $d, Modules::dependents($c)); ?>
      <label class="mod-card<?= $on ? ' on' : '' ?><?= $licensed ? '' : ' locked' ?>" data-mod="<?= e($c) ?>" data-deps="<?= e(implode(',', $m['depends'])) ?>">
        <span class="mod-ic"><?= icon($m['icon'], 20) ?></span>
        <span class="mod-t">
          <b><?= e($m['name']) ?> <small class="muted">v<?= e($m['version']) ?></small></b>
          <small><?= e($m['description']) ?></small>
          <?php if ($deps): ?><small class="mod-dep">Χρειάζεται: <?= e(implode(', ', $deps)) ?></small><?php endif; ?>
          <?php if ($users): ?><small class="mod-dep">Το χρειάζεται: <?= e(implode(', ', $users)) ?></small><?php endif; ?>
          <?php if (!$licensed): ?><small class="mod-why"><?= icon('lock', 12) ?> Δεν περιλαμβάνεται στην άδεια χρήσης</small>
          <?php elseif ($sw && $why): ?><small class="mod-why"><?= e($why) ?></small><?php endif; ?>
        </span>
        <?php if ($licensed): ?>
          <input type="checkbox" class="mod-sw" name="mod[<?= e($c) ?>]" value="1" <?= $sw ? 'checked' : '' ?> aria-label="<?= e($m['name']) ?>">
        <?php endif; ?>
      </label>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <div class="f-hint">Νέο module: <code>php bin/make-module.php κωδικός "Όνομα"</code> δημιουργεί τον φάκελο <code>modules/κωδικός/</code> με περιγραφή, σελίδα, δικαίωμα και ενότητα ρυθμίσεων. Ανεβάστε τον φάκελο στον server και ενεργοποιήστε το εδώ. Αλλαγές στη βάση του module γίνονται αυτόματα μία φορά.</div>
  <script>
  // Ενεργοποίηση module: ενεργοποιούνται και όσα χρειάζεται· απενεργοποίηση: και όσα το χρειάζονται
  (function () {
    var cards = Array.prototype.slice.call(document.querySelectorAll('#pane-modules [data-mod]'));
    function box(c) { var k = cards.filter(function (x) { return x.dataset.mod === c; })[0]; return k ? k.querySelector('.mod-sw') : null; }
    cards.forEach(function (k) {
      var sw = k.querySelector('.mod-sw');
      if (!sw) { return; }
      sw.addEventListener('change', function () {
        if (sw.checked) {
          (k.dataset.deps || '').split(',').filter(Boolean).forEach(function (d) { var b = box(d); if (b && !b.checked) { b.checked = true; b.dispatchEvent(new Event('change', {bubbles: true})); } });
        } else {
          cards.forEach(function (o) { if ((o.dataset.deps || '').split(',').indexOf(k.dataset.mod) >= 0) { var b = o.querySelector('.mod-sw'); if (b && b.checked) { b.checked = false; b.dispatchEvent(new Event('change', {bubbles: true})); } } });
        }
        k.classList.toggle('on', sw.checked);
      });
    });
  })();
  </script>
</div>
