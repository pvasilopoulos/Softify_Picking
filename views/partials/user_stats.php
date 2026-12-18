<?php
/** @var list<array<string,mixed>> $ustats  @var int $days  @var string $base */
$maxPick = max(1, ...array_map(static fn($u) => (float) $u['picked'], $ustats ?: [['picked' => 1]]));
?>
<div class="card us-card">
  <div class="card-h"><?= icon('users', 16) ?><div class="h-t"><b>Απόδοση χρηστών</b><small>Picking, συσκευασία, εκτέλεση και vouchers ανά χρήστη</small></div>
    <div class="grow"></div>
    <div class="pseg">
      <?php foreach (\App\Services\UserStats::PERIODS as $d => $l): ?><a class="<?= $d === $days ? 'on' : '' ?>" href="<?= e($base) ?>?days=<?= $d ?>"><?= e($l) ?></a><?php endforeach; ?>
    </div>
  </div>
  <?php if (!$ustats): ?>
    <div class="empty sm"><?= icon('users', 26) ?><div>Καμία δραστηριότητα <?= $days === 1 ? 'σήμερα' : 'την περίοδο' ?>.</div></div>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl us-tbl">
    <thead><tr><th>Χρήστης</th><th>Τεμάχια picking</th><th class="r" title="Τεμάχια ανά ώρα ενεργού picking (χωρίς διαλείμματα άνω των 10′)">Τεμ./ώρα</th>
      <th class="r" title="Σωστά σκαναρίσματα / όλα">Ακρίβεια</th><th class="r">Ελλείψεις</th><th class="r">Batches</th><th class="r">Συσκευασίες</th><th class="r">Εκτελέσεις</th><th class="r">Vouchers</th><th>Δραστηριότητα</th></tr></thead>
    <tbody>
    <?php foreach ($ustats as $i => $u): $ini = mb_strtoupper(mb_substr(trim((string) $u['name']), 0, 1)); ?>
      <tr>
        <td><span class="us-who"><span class="us-av" style="--h:<?= (crc32((string) $u['name']) % 360) ?>"><?= e($ini) ?></span><b><?= e($u['name']) ?></b><?php if ($i === 0 && $u['picked'] > 0): ?><span class="badge ok" title="Περισσότερη δουλειά την περίοδο">★ Top</span><?php endif; ?></span></td>
        <td><div class="us-bar"><i style="width:<?= round(100 * $u['picked'] / $maxPick) ?>%"></i><b class="num"><?= qty($u['picked']) ?></b></div></td>
        <td class="r num"><?= $u['per_hour'] !== null ? (int) $u['per_hour'] : '<span class="muted">—</span>' ?></td>
        <td class="r num"><?php if ($u['accuracy'] === null): ?><span class="muted">—</span><?php else: ?><span class="badge <?= $u['accuracy'] >= 98 ? 'ok' : ($u['accuracy'] >= 90 ? 'warn' : 'bad') ?>"><?= (int) $u['accuracy'] ?>%</span><?php endif; ?></td>
        <td class="r num"><?= $u['short'] > 0 ? '<span class="t-bad">' . qty($u['short']) . '</span>' : '<span class="muted">0</span>' ?></td>
        <td class="r num"><?= (int) $u['batches'] ?></td>
        <td class="r num"><?= (int) $u['packed'] ?></td>
        <td class="r num"><b><?= (int) $u['executed'] ?></b></td>
        <td class="r num"><?= (int) $u['vouchers'] ?></td>
        <td class="muted nowrap"><?= $u['last'] ? e(dt($u['first'], $days === 1 ? 'H:i' : 'd/m H:i')) . ' – ' . e(dt($u['last'], $days === 1 ? 'H:i' : 'd/m H:i')) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
