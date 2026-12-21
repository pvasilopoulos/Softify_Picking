<?php
/** Πεδίο «Modules» στην έκδοση άδειας: χωρίς περιορισμό (όλα) ή μόνο όσα επιλεγούν. $cur = modules της τρέχουσας άδειας ή null. */
$all = \App\Core\Modules::all();
$cur = $cur ?? null;
$lim = is_array($cur);
?>
<?php if ($all): ?>
<div class="f wide lic-mods" data-lic-mods>
  <label class="f toggle"><input type="checkbox" name="modules_limit" value="1" <?= $lim ? 'checked' : '' ?> data-lic-mods-on><span><b>Μόνο συγκεκριμένα modules</b><small>Αλλιώς η άδεια επιτρέπει όλα τα modules (και όσα προστεθούν αργότερα).</small></span></label>
  <div class="lic-mods-l" <?= $lim ? '' : 'hidden' ?> data-lic-mods-l>
    <?php foreach ($all as $c => $m): ?>
      <label class="chip-check"><input type="checkbox" name="modules[]" value="<?= e($c) ?>" <?= !$lim || in_array($c, $cur, true) ? 'checked' : '' ?>><span><?= icon($m['icon'], 14) ?> <?= e($m['name']) ?></span></label>
    <?php endforeach; ?>
  </div>
</div>
<script>
document.querySelectorAll('[data-lic-mods]').forEach(function (w) {
  if (w.dataset.ready) { return; } w.dataset.ready = 1;
  var on = w.querySelector('[data-lic-mods-on]'), l = w.querySelector('[data-lic-mods-l]');
  on.addEventListener('change', function () { l.hidden = !on.checked; });
});
</script>
<?php endif; ?>
