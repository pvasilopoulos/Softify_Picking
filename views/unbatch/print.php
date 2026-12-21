<?php
/** Λίστα επιστροφής στο ράφι μετά από αποδέσμευση. @var array $r */
$tot = array_sum(array_column($r['returns'], 'qty'));
?>
<div class="sheet">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px">
    <div>
      <h1>Επιστροφή στο ράφι · αποδέσμευση παραγγελιών</h1>
      <div class="muted"><?= e(dt($r['at'], 'd/m/Y H:i')) ?><?= $r['reason'] !== '' ? ' · αιτία: ' . e($r['reason']) : '' ?></div>
      <div class="muted">Παραγγελίες: <?= e(implode(', ', array_map(static fn($o) => $o['fincode'] . ($o['tote'] !== null ? ' (T' . $o['tote'] . ')' : ''), $r['released']))) ?></div>
    </div>
    <div style="text-align:right" class="muted"><?= count($r['returns']) ?> είδη · <b><?= qty($tot) ?></b> τεμ.</div>
  </div>
  <?php if (!$r['returns']): ?>
    <p>Δεν υπάρχουν συλλεγμένα τεμάχια για επιστροφή.</p>
  <?php else: ?>
  <table>
    <thead><tr><th style="width:8mm">✓</th><th>Θέση</th><th>Είδος</th><th>Χρώμα / μέγεθος</th><th>SKU</th><th>Από τελάρο · παραγγελία</th><th class="r">Ποσ.</th></tr></thead>
    <tbody>
    <?php foreach ($r['returns'] as $l): ?>
      <tr>
        <td><span style="display:inline-block;width:4mm;height:4mm;border:1.5px solid #111;border-radius:2px"></span></td>
        <td><b><?= $l['bin'] !== '' ? e($l['bin']) : '—' ?></b></td>
        <td><?= e($l['name'] ?: $l['code']) ?></td>
        <td><?= e(trim($l['color'] . ' · ' . $l['size'], ' ·')) ?></td>
        <td style="font-family:monospace"><?= e($l['code']) ?></td>
        <td><?= e(implode(', ', $l['from'])) ?></td>
        <td class="r"><b><?= qty($l['qty']) ?></b></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
