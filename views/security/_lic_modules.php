<?php
/**
 * Πεδίο «Modules» στην έκδοση άδειας: ρητή λίστα modules (προεπιλογή) ή «όλα και τα μελλοντικά».
 * $limit  = ρητή λίστα (true, προεπιλογή) ή «όλα και τα μελλοντικά» (false)
 * $sel    = επιλεγμένα modules (προεπιλογή: όλα)
 * $active = modules της τρέχουσας άδειας του πελάτη: λίστα, 'all' (χωρίς περιορισμό) ή false (δεν υπάρχει τρέχουσα)
 */
use App\Core\Modules;
use App\Services\LicenseChange;

$all = Modules::all();
$lim = (bool) ($limit ?? true);
$sel = isset($sel) && is_array($sel) ? $sel : array_keys($all);
$active = $active ?? false;
$plans = LicenseChange::plans();
$saved = LicenseChange::savedPlans();
$uid = 'lm' . substr(md5(uniqid('', true)), 0, 6);
?>
<?php if ($all): ?>
<div class="f wide lic-mods" data-lic-mods>
  <span class="lic-mods-t"><?= icon('box', 14) ?> Modules της άδειας</span>
  <div class="lic-mode">
    <label><input type="radio" name="modules_limit" value="1" <?= $lim ? 'checked' : '' ?> data-lic-mods-on><span><b>Επιλεγμένα modules</b><small>Μόνο όσα τσεκάρετε· νέα modules χρειάζονται νέα άδεια.</small></span></label>
    <label><input type="radio" name="modules_limit" value="" <?= $lim ? '' : 'checked' ?>><span><b>Όλα, και όσα προστεθούν</b><small>Χωρίς περιορισμό, και για μελλοντικά modules.</small></span></label>
  </div>
  <div class="lic-mods-l" <?= $lim ? '' : 'hidden' ?> data-lic-mods-l>
    <div class="lic-plans">
      <span class="muted">Πακέτα:</span>
      <?php foreach ($plans as $pn => $pm): ?>
        <span class="lic-plan"><button type="button" class="chip" data-plan="<?= e(json_encode($pm)) ?>"><?= e($pn) ?> <small><?= count($pm) ?></small></button><?php if (in_array($pn, $saved, true)): ?><button class="lic-plan-x" formaction="/license/plans" formnovalidate name="plan_delete" value="<?= e($pn) ?>" title="Διαγραφή πακέτου" onclick="return confirm('Διαγραφή του πακέτου «<?= e($pn) ?>»;')">×</button><?php endif; ?></span>
      <?php endforeach; ?>
      <?php if ($active !== false): ?><button type="button" class="chip ghost" data-plan="<?= e(json_encode(is_array($active) ? $active : array_keys($all))) ?>"><?= icon('undo', 12) ?> Όπως η τρέχουσα</button><?php endif; ?>
    </div>
    <div class="lic-mods-g">
      <?php foreach ($all as $c => $m): $was = is_array($active) ? in_array($c, $active, true) : ($active === 'all' ? true : null); $on = in_array($c, $sel, true); ?>
        <label class="lic-mod" data-was="<?= $was === null ? '' : ($was ? '1' : '0') ?>"><input type="checkbox" name="modules[]" value="<?= e($c) ?>" <?= $on ? 'checked' : '' ?>>
          <span class="lic-mod-i"><?= icon($m['icon'], 16) ?></span><span class="lic-mod-b"><b><?= e($m['name']) ?></b><small><?= e(mb_strimwidth($m['description'], 0, 80, '…')) ?></small></span><em class="lic-mod-d"></em></label>
      <?php endforeach; ?>
    </div>
    <div class="lic-mods-f"><span data-lic-count></span><div class="grow"></div>
      <details class="lic-plan-save"><summary><?= icon('plus', 13) ?> Αποθήκευση ως πακέτο</summary>
        <span><input class="input sm" name="plan_name" maxlength="40" placeholder="Όνομα πακέτου" id="<?= $uid ?>"><button class="btn sm" formaction="/license/plans" formnovalidate name="plan_save" value="1">Αποθήκευση</button></span></details>
    </div>
    <input type="hidden" name="plan_back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '/license')) ?>">
  </div>
</div>
<script>
document.querySelectorAll('[data-lic-mods]').forEach(function (w) {
  if (w.dataset.ready) { return; } w.dataset.ready = 1;
  var l = w.querySelector('[data-lic-mods-l]'), boxes = w.querySelectorAll('.lic-mod input'), cnt = w.querySelector('[data-lic-count]');
  function upd() {
    var n = 0, add = 0, rem = 0;
    boxes.forEach(function (b) {
      var lab = b.closest('.lic-mod'), was = lab.dataset.was, d = lab.querySelector('.lic-mod-d');
      if (b.checked) { n++; }
      lab.classList.toggle('add', was === '0' && b.checked); lab.classList.toggle('rem', was === '1' && !b.checked);
      d.textContent = was === '0' && b.checked ? '+ νέο' : (was === '1' && !b.checked ? '− αφαιρείται' : '');
      if (was === '0' && b.checked) { add++; } if (was === '1' && !b.checked) { rem++; }
    });
    cnt.textContent = n + ' από ' + boxes.length + ' modules' + (add ? ' · +' + add : '') + (rem ? ' · −' + rem : '');
  }
  w.querySelectorAll('input[name="modules_limit"]').forEach(function (r) { r.addEventListener('change', function () { l.hidden = !w.querySelector('[data-lic-mods-on]').checked; }); });
  w.querySelectorAll('[data-plan]').forEach(function (b) {
    b.addEventListener('click', function () { var p = JSON.parse(b.dataset.plan); boxes.forEach(function (x) { x.checked = p.indexOf(x.value) >= 0; }); upd(); });
  });
  boxes.forEach(function (b) { b.addEventListener('change', upd); });
  upd();
});
</script>
<?php endif; ?>
