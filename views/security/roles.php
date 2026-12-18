<?php use App\Core\Perms; ?>
<div class="topbar"><div><h1>Ρόλοι & δικαιώματα</h1><div class="sub"><?= count($roles) ?> ρόλοι · <?= count(Perms::all()) ?> δικαιώματα σε <?= count(Perms::MODULES) ?> modules</div></div><div class="grow"></div>
  <a class="btn primary" href="/roles/new"><?= icon('shield', 16) ?> Νέος ρόλος</a></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="card"><div class="tbl-wrap"><table class="tbl perm-matrix">
    <thead><tr><th>Δικαίωμα</th><?php foreach ($roles as $code => [$label]): ?><th class="c"><a href="/roles/<?= e(rawurlencode($code)) ?>"><?= e($label) ?></a><br><small class="muted"><?= (int) ($counts[$code] ?? 0) ?> χρήστες</small></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach (Perms::MODULES as $m => [$ml, $perms]): ?>
      <tr class="perm-mod"><td colspan="<?= count($roles) + 1 ?>"><b><?= e($ml) ?></b></td></tr>
      <?php foreach ($perms as $p => $pl): ?>
        <tr><td><?= e($pl) ?></td>
          <?php foreach ($roles as [, $rp]): ?><td class="c"><?= in_array('*', $rp, true) || in_array($p, $rp, true) ? '<span class="badge ok">✓</span>' : '<span class="muted">—</span>' ?></td><?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
  <div class="f-hint" style="margin-top:10px">Πατήστε το όνομα ενός ρόλου για αλλαγές. Για εξαιρέσεις σε έναν μόνο χρήστη, ανοίξτε τον χρήστη → «Δικαιώματα χρήστη». Όλες οι αλλαγές καταγράφονται στο audit.</div>
</div>
