<?php
/** Γραμμές ελέγχου / αποτελέσματος αποδέσμευσης. @var list<array> $rows @var bool $done */
?>
<div class="tbl-wrap"><table class="tbl compact ub-tbl">
  <thead><tr><th>Παραγγελία</th><th>Πελάτης</th><th>Picking</th><th>Τελάρο</th><th class="r">Συλλεγμένα</th><th>Αποτέλεσμα</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr class="<?= $r['ok'] ? '' : 'ub-no' ?>">
      <td><?php if ($r['findoc']): ?><b class="mono" data-cp="<?= e($r['fincode']) ?>" data-cp-label="Παραγγελία"><?= e($r['fincode']) ?></b><?= $r['token'] !== $r['fincode'] ? ' <small class="muted">(' . e($r['token']) . ')</small>' : '' ?><?php else: ?><b class="mono"><?= e($r['token']) ?></b><?php endif; ?></td>
      <td><?= e((string) ($r['customer'] ?? '')) ?: '<span class="muted">—</span>' ?></td>
      <td class="mono"><?= e((string) ($r['batch'] ?? '')) ?: '<span class="muted">—</span>' ?></td>
      <td><?= $r['tote'] !== null ? 'T' . (int) $r['tote'] : '<span class="muted">—</span>' ?></td>
      <td class="r"><?= $r['picked'] > 0 ? '<b class="num">' . qty($r['picked']) . '</b> τεμ.' : '<span class="muted">0</span>' ?></td>
      <td><?php if ($r['ok']): ?><span class="badge ok">✓ <?= $done ? 'Αποδεσμεύτηκε' : 'Θα αποδεσμευτεί' ?></span><?php else: ?><span class="badge bad">✕</span> <?= e($r['reason']) ?><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
