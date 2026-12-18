<?php
use App\Core\Perms;

[$label, $perms, $system] = $role;
$all = in_array('*', $perms, true);
?>
<div class="topbar"><a class="btn ghost sm" href="/roles" aria-label="Πίσω">←</a><div><h1><?= $code ? e($label) : 'Νέος ρόλος' ?></h1><?php if ($code): ?><div class="sub mono"><?= e($code) ?></div><?php endif; ?></div><div class="grow"></div>
  <?php if ($code): ?><a class="btn" href="/roles/new?copy=<?= e(rawurlencode($code)) ?>">Αντιγραφή σε νέο ρόλο</a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <form method="post" action="/roles" class="settings" style="max-width:860px">
    <?= csrf_field() ?><input type="hidden" name="new" value="<?= $code ? '0' : '1' ?>">
    <?php if ($code): ?><input type="hidden" name="code" value="<?= e($code) ?>"><?php endif; ?>
    <section class="card">
      <div class="card-h"><?= icon('shield') ?> Ρόλος</div>
      <div class="fgrid">
        <label class="f"><span>Όνομα</span><input class="input" name="label" value="<?= e($label) ?>" required <?= $system ? 'disabled' : '' ?>></label>
        <?php if (!$code): ?><label class="f"><span>Κωδικός (λατινικά, π.χ. warehouse)</span><input class="input mono" name="code" required pattern="[A-Za-z0-9_]+" autocapitalize="none"></label><?php endif; ?>
      </div>
      <?php if ($system): ?><div class="f-hint">Ο ρόλος Διαχειριστή έχει πάντα όλα τα δικαιώματα και δεν τροποποιείται.</div><?php endif; ?>
    </section>
    <?php foreach (Perms::MODULES as $m => [$ml, $mp]): ?>
      <section class="card">
        <div class="card-h"><?= e($ml) ?> <?php if (!$system): ?><button type="button" class="btn ghost sm" style="margin-left:auto" data-mod-all="<?= e($m) ?>">Όλα</button><?php endif; ?></div>
        <div class="fgrid">
          <?php foreach ($mp as $p => $pl): ?>
            <label class="f toggle wide"><input type="checkbox" name="perms[]" value="<?= e($p) ?>" data-mod="<?= e($m) ?>" <?= $all || in_array($p, $perms, true) ? 'checked' : '' ?> <?= $system ? 'disabled' : '' ?>><span><b><?= e($pl) ?></b><small class="mono"><?= e($p) ?></small></span></label>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>
    <?php if (!$system): ?><div class="save-row"><button class="btn primary lg"><?= icon('check', 17) ?> Αποθήκευση</button></div><?php endif; ?>
  </form>
  <?php if ($code && !$system): ?>
    <form method="post" action="/roles/<?= e(rawurlencode($code)) ?>/delete" style="max-width:860px;margin-top:12px" onsubmit="return confirm('Διαγραφή του ρόλου «<?= e($label) ?>»;')">
      <?= csrf_field() ?><button class="btn ghost" style="color:var(--bad)"><?= icon('x', 16) ?> Διαγραφή ρόλου</button>
    </form>
  <?php endif; ?>
</div>
<script>
document.querySelectorAll('[data-mod-all]').forEach(function (b) {
  b.addEventListener('click', function () {
    var boxes = document.querySelectorAll('input[data-mod="' + b.dataset.modAll + '"]'), on = Array.prototype.some.call(boxes, function (x) { return !x.checked; });
    boxes.forEach(function (x) { x.checked = on; });
  });
});
</script>
