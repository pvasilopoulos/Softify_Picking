<?php
$b = $s['batch'];
$modes = \App\Controllers\PickingController::GROUPS;
$stops = array_values($s['stops']);
// Ομαδοποίηση: ανά είδος (μοντέλο, με χρώματα/μεγέθη από κάτω), ανά κατηγορία ή ανά θέση ραφιού (διαδρομή)
$groups = [];
foreach ($stops as $st) {
    $key = match ($group) {
        'model'    => $st['model'] . '|' . $st['name'],
        'category' => (string) ($st['category'] ?: 'Χωρίς κατηγορία'),
        default    => '',
    };
    $groups[$key][] = $st;
}
if ($group !== 'bin') {
    ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($groups as &$g) {
        usort($g, static fn($a, $c) => [$a['name'], $a['color'], $a['size_sort'], $a['size']] <=> [$c['name'], $c['color'], $c['size_sort'], $c['size']]);
    }
    unset($g);
}
$tq = static fn(array $list) => array_sum(array_column($list, 'qty'));
?>
<div class="sheet">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px">
    <div><h1>Picking list · <?= e($b['code']) ?></h1>
      <div class="muted"><?= e($b['user_name'] ?: '—') ?> · <?= count($orders) ?> παραγγελίες · <?= count($stops) ?> κωδικοί · <?= qty($s['total']['qty']) ?> τεμάχια · εκτύπωση <?= date('d/m/Y H:i') ?></div></div>
    <div class="noprint seg">
      <?php foreach ($modes as $k => $l): ?><a class="<?= $group === $k ? 'on' : '' ?>" href="?group=<?= $k ?>"><?= e($l) ?></a><?php endforeach; ?>
    </div>
  </div>

  <h3><?= e($modes[$group]) ?></h3>
  <table>
    <thead><tr><th>☐</th><?php if ($group === 'model'): ?><th>Χρώμα · μέγεθος</th><?php else: ?><th>Είδος</th><?php endif; ?><th>Θέση</th><th>Barcode / κωδικός</th><th class="r">Ποσ.</th><th>Τελάρα</th></tr></thead>
    <?php foreach ($groups as $key => $list): ?>
      <tbody class="grp">
      <?php if ($group !== 'bin'): ?>
        <tr class="gh"><td colspan="4"><b><?= e($group === 'model' ? $list[0]['name'] : $key) ?></b><?= $group === 'model' ? ' <span class="muted">' . e($list[0]['model']) . ($list[0]['category'] ? ' · ' . e($list[0]['category']) : '') . '</span>' : ' <span class="muted">' . count($list) . ' κωδικοί</span>' ?></td>
          <td class="r"><b><?= qty($tq($list)) ?></b></td><td></td></tr>
      <?php endif; ?>
      <?php foreach ($list as $st): $var = trim($st['color'] . ' · ' . $st['size'], ' ·'); ?>
        <tr><td>☐</td>
          <td><?php if ($group === 'model'): ?><b><?= e($var ?: '—') ?></b><?php else: ?><?= e($st['name']) ?><div class="muted"><?= e($var) ?></div><?php endif; ?></td>
          <td><b><?= e($st['bin'] ?: '—') ?></b></td>
          <td><?= e($st['barcode'] ?: $st['code']) ?><div class="muted"><?= e($st['code']) ?></div></td>
          <td class="r"><b><?= qty($st['qty']) ?></b></td>
          <td><?php foreach ($st['targets'] as $t): ?><span class="tag">T<?= $t['tote'] ?> ×<?= qty($t['qty']) ?></span><?php endforeach; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    <?php endforeach; ?>
  </table>

  <h3>Τελάρα</h3>
  <table>
    <thead><tr><th>Τελάρο</th><th>Παραγγελία</th><th>Πελάτης</th><th>Μεταφορέας</th><th class="r">Τεμ.</th><th>Σημειώσεις</th></tr></thead>
    <tbody>
    <?php foreach ($orders as $o): ?>
      <tr><td><b>T<?= (int) $o['tote'] ?></b></td><td><?= e($o['fincode']) ?></td><td><?= e($o['customer_name']) ?></td><td><?= e($o['courier_name']) ?></td><td class="r"><?= qty($o['pieces']) ?></td>
        <td><?= $o['priority'] ? '<span class="tag">ΕΠΕΙΓΟΝ</span>' : '' ?><?= e((string) $o['comments']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
