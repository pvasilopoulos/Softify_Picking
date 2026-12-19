<?php
/** @var array $t @var list<array> $lines */
use App\Services\Stores;

$st = ['sent' => 'Δημιουργήθηκε', 'sending' => 'Σε αποστολή', 'uncertain' => 'Προς έλεγχο', 'failed' => 'Απέτυχε', 'pending' => 'Σε αναμονή', 'cancelled' => 'Ακυρώθηκε'];
?>
<div class="sheet">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px">
    <div>
      <h1>Λίστα συλλογής · ενδοδιακίνηση T<?= (int) $t['id'] ?></h1>
      <div class="muted">Από <b><?= e(Stores::label((string) $t['from_store'])) ?></b> (<?= e($t['from_store']) ?>) προς <b><?= e(Stores::label((string) $t['to_store'])) ?></b> (<?= e($t['to_store']) ?>)</div>
      <div class="muted"><?= e(dt($t['created_at'], 'd/m/Y H:i')) ?><?= $t['user_name'] ? ' · ' . e($t['user_name']) : '' ?></div>
    </div>
    <div style="text-align:right">
      <div class="tag"><?= e($st[$t['status']] ?? $t['status']) ?></div>
      <?php if ($t['doc']): ?><div style="font-size:15px;font-weight:700;margin-top:4px"><?= e($t['doc']) ?></div><?php endif; ?>
      <div class="muted"><?= count($lines) ?> είδη · <b><?= qty((float) $t['qty']) ?></b> τεμ.</div>
    </div>
  </div>
  <?php if ($t['note']): ?><p><b>Σημείωση:</b> <?= e($t['note']) ?></p><?php endif; ?>
  <table>
    <thead><tr><th style="width:8mm">✓</th><th>Θέση</th><th>Είδος</th><th>Χρώμα / μέγεθος</th><th>SKU</th><th class="r">Ποσ.</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): ?>
      <tr>
        <td><span style="display:inline-block;width:4mm;height:4mm;border:1.5px solid #111;border-radius:2px"></span></td>
        <td><b><?= e((string) ($l['bin'] ?? '')) ?: '—' ?></b></td>
        <td><?= e((string) $l['name']) ?></td>
        <td><?= e(trim(($l['color'] ?? '') . ' · ' . ($l['size'] ?? ''), ' ·')) ?></td>
        <td style="font-family:monospace"><?= e((string) $l['code']) ?></td>
        <td class="r" style="font-size:14px"><b><?= qty((float) $l['qty']) ?></b></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div style="display:flex;gap:30mm;margin-top:16mm" class="muted">
    <div>Συλλογή: ____________________</div>
    <div>Παραλαβή: ____________________</div>
  </div>
</div>
