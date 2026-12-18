<?php
use App\Services\PickList;

$b = $s['batch'];
$stops = array_values($s['stops']);
$groups = PickList::groups($stops, $cfg['group'], $cfg['sort']);
$col = static fn(string $k) => in_array($k, $cfg['columns'], true);
$tcol = static fn(string $k) => in_array($k, $cfg['tote_columns'], true);
$grouped = in_array($cfg['group'], ['model', 'category'], true);
$tq = static fn(array $list) => array_sum(array_column($list, 'qty'));
$ncols = count($cfg['columns']);
$qtyIdx = array_search('qty', $cfg['columns'], true);
$fs = ['s' => '10.5px', 'm' => '12px', 'l' => '13.5px'][$cfg['font']];
$land = $cfg['orientation'] === 'landscape';
$q = static fn(array $p) => '?' . http_build_query(array_filter($p + ['group' => $cfg['group'], 'sort' => $cfg['sort']]));
?>
<style>
  body{font-size:<?= $fs ?>}
  .sheet{<?= $land ? 'width:297mm;min-height:210mm' : '' ?>}
  @media print{@page{size:A4 <?= $land ? 'landscape' : 'portrait' ?>;margin:9mm}}
  .pl-head{display:flex;justify-content:space-between;gap:14px;align-items:flex-start;border-bottom:2px solid #111;padding-bottom:8px}
  .pl-head h1{font-size:1.6em}
  .pl-co{font-size:.95em;color:#444;text-align:right}
  .pl-kpi{display:flex;gap:14px;margin-top:6px;flex-wrap:wrap}.pl-kpi b{font-size:1.15em}
  .pl-tools{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0 0}
  .thumb{width:44px;height:44px;object-fit:cover;border-radius:5px;border:1px solid #ddd;display:block;-webkit-print-color-adjust:exact;print-color-adjust:exact}
  td.im{width:46px;padding-top:3px;padding-bottom:3px}
  td.ck{font-size:1.25em;width:16px}
  .sig{display:grid;grid-template-columns:repeat(3,1fr);gap:18px;margin-top:22px}
  .sig div{border-top:1px solid #111;padding-top:4px;font-size:.9em;color:#444}
  .foot{margin-top:14px;font-size:.92em;color:#333;white-space:pre-line}
  .urgent{background:#111;color:#fff;border-radius:3px;padding:0 4px;font-weight:700;font-size:.85em}
</style>
<div class="sheet">
  <div class="pl-head">
    <div>
      <h1><?= e($cfg['title']) ?> · <span style="font-family:monospace"><?= e($b['code']) ?></span></h1>
      <?php if ($cfg['show_meta']): ?>
        <div class="pl-kpi muted"><span>Picker <b><?= e($b['user_name'] ?: '—') ?></b></span><span><b><?= count($orders) ?></b> παραγγελίες</span>
          <span><b><?= count($stops) ?></b> κωδικοί</span><span><b><?= qty($s['total']['qty']) ?></b> τεμάχια</span><span>Εκτύπωση <?= date('d/m/Y H:i') ?></span></div>
      <?php endif; ?>
    </div>
    <?php if ($cfg['show_company']): ?>
      <div class="pl-co"><b><?= e((string) \App\Core\App::config('app.company_name', '')) ?></b><br><?= e((string) \App\Core\App::config('app.company_address', '')) ?></div>
    <?php endif; ?>
  </div>
  <div class="noprint pl-tools">
    <div class="seg"><?php foreach (PickList::GROUPS as $k => $l): ?><a class="<?= $cfg['group'] === $k ? 'on' : '' ?>" href="<?= e($q(['group' => $k])) ?>"><?= e($l) ?></a><?php endforeach; ?></div>
    <?php if ($cfg['group'] !== 'bin'): ?><div class="seg"><?php foreach (PickList::SORTS as $k => $l): ?><a class="<?= $cfg['sort'] === $k ? 'on' : '' ?>" href="<?= e($q(['sort' => $k])) ?>"><?= e($l) ?></a><?php endforeach; ?></div><?php endif; ?>
  </div>

  <h3><?= e(PickList::GROUPS[$cfg['group']]) ?></h3>
  <table>
    <thead><tr>
      <?php foreach ($cfg['columns'] as $c): ?>
        <th class="<?= $c === 'qty' ? 'r' : '' ?>"><?= e(match ($c) { 'check' => '☐', 'image' => '', 'item' => $cfg['group'] === 'model' ? 'Χρώμα · μέγεθος' : 'Είδος', 'bin' => 'Θέση', 'barcode' => 'Barcode', 'code' => 'Κωδικός', 'model' => 'Μοντέλο', 'qty' => 'Ποσ.', 'totes' => 'Τελάρα', default => '' }) ?></th>
      <?php endforeach; ?>
    </tr></thead>
    <?php foreach ($groups as $key => $list): ?>
      <tbody class="grp">
      <?php if ($grouped): ?>
        <tr class="gh"><td colspan="<?= $cfg['group_totals'] && $qtyIdx !== false ? $qtyIdx : $ncols ?>"><b><?= e($cfg['group'] === 'model' ? $list[0]['name'] : $key) ?></b>
          <span class="muted"><?= $cfg['group'] === 'model' ? e($list[0]['model'] . ($list[0]['category'] ? ' · ' . $list[0]['category'] : '')) : count($list) . ' κωδικοί' ?></span></td>
          <?php if ($cfg['group_totals'] && $qtyIdx !== false): ?><td class="r"><b><?= qty($tq($list)) ?></b></td><?php if ($ncols - $qtyIdx - 1 > 0): ?><td colspan="<?= $ncols - $qtyIdx - 1 ?>"></td><?php endif; ?><?php endif; ?></tr>
      <?php endif; ?>
      <?php foreach ($list as $st): $var = trim($st['color'] . ' · ' . $st['size'], ' ·'); ?>
        <tr>
        <?php foreach ($cfg['columns'] as $c): ?>
          <?php switch ($c):
            case 'check': ?><td class="ck">☐</td><?php break;
            case 'image': ?><td class="im"><?php if ($st['image']): ?><img class="thumb" src="<?= e($st['image']) ?>" alt="" onerror="this.remove()"><?php endif; ?></td><?php break;
            case 'item': ?><td><?php if ($cfg['group'] === 'model'): ?><b><?= e($var ?: '—') ?></b><?php else: ?><?= e($st['name']) ?><div class="muted"><?= e($var) ?></div><?php endif; ?></td><?php break;
            case 'bin': ?><td><b><?= e($st['bin'] ?: '—') ?></b></td><?php break;
            case 'barcode': ?><td style="font-family:monospace"><?= e($st['barcode'] ?: '—') ?></td><?php break;
            case 'code': ?><td style="font-family:monospace"><?= e($st['code']) ?></td><?php break;
            case 'model': ?><td style="font-family:monospace"><?= e($st['model']) ?></td><?php break;
            case 'qty': ?><td class="r"><b><?= qty($st['qty']) ?></b></td><?php break;
            case 'totes': ?><td><?php foreach ($st['targets'] as $t): ?><span class="tag">T<?= $t['tote'] ?> ×<?= qty($t['qty']) ?></span><?php endforeach; ?></td><?php break;
          endswitch; ?>
        <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    <?php endforeach; ?>
    <?php if ($qtyIdx !== false): ?>
      <tfoot><tr><td colspan="<?= max(1, $qtyIdx) ?>" class="r"><b>Σύνολο</b></td><td class="r"><b><?= qty($s['total']['qty']) ?></b></td><?php if ($ncols - $qtyIdx - 1 > 0): ?><td colspan="<?= $ncols - $qtyIdx - 1 ?>"></td><?php endif; ?></tr></tfoot>
    <?php endif; ?>
  </table>

  <?php if ($cfg['totes_table']): ?>
  <h3>Τελάρα</h3>
  <table>
    <thead><tr><th>Τελάρο</th>
      <?php foreach ($cfg['tote_columns'] as $c): ?><th class="<?= in_array($c, ['pieces', 'cod'], true) ? 'r' : '' ?>"><?= e(PickList::TOTE_COLUMNS[$c][0]) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($orders as $o): ?>
      <tr><td><b>T<?= (int) $o['tote'] ?></b></td>
      <?php foreach ($cfg['tote_columns'] as $c): ?>
        <?php switch ($c):
          case 'order': ?><td><b><?= e($o['fincode']) ?></b><?= (string) $o['fincode'] !== (string) $o['findoc'] ? ' <span class="muted">' . (int) $o['findoc'] . '</span>' : '' ?></td><?php break;
          case 'customer': ?><td><?= e((string) $o['customer_name']) ?></td><?php break;
          case 'phone': ?><td><?= e((string) $o['phone']) ?></td><?php break;
          case 'carrier': ?><td><?= e((\App\Carriers\Carriers::forOrder($o) !== null ? \App\Carriers\Carriers::name(\App\Carriers\Carriers::forOrder($o)) : (string) $o['courier_name'])) ?></td><?php break;
          case 'payment': ?><td><?= e((string) $o['payment_name']) ?></td><?php break;
          case 'cod': ?><td class="r"><?= (float) $o['cod_amount'] > 0 ? money($o['cod_amount']) : '' ?></td><?php break;
          case 'pieces': ?><td class="r"><?= qty($o['pieces']) ?></td><?php break;
          case 'notes': ?><td><?= $o['priority'] ? '<span class="urgent">ΕΠΕΙΓΟΝ</span> ' : '' ?><?= e((string) $o['comments']) ?></td><?php break;
        endswitch; ?>
      <?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <?php if ($cfg['signatures']): ?>
    <div class="sig"><div>Συλλογή · υπογραφή / ώρα</div><div>Έλεγχος · υπογραφή / ώρα</div><div>Συσκευασία · υπογραφή / ώρα</div></div>
  <?php endif; ?>
  <?php if ($cfg['footer'] !== ''): ?><div class="foot"><?= e($cfg['footer']) ?></div><?php endif; ?>
</div>
