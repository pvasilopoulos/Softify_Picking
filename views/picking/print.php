<?php
/**
 * Picking list: διαδρομή ανά ζώνη / θέση, αριθμοί στάσεων ίδιοι με το τερματικό, barcode γραμμής, QR του batch,
 * «βάλε στο τελάρο» με χρώματα, απόθεμα άλλων χώρων / οριακό, πρότυπα Αναλυτικό · Συμπαγές · Θερμικό 80mm,
 * φύλλα ανά ζώνη (picker), μόνο εκκρεμή, αρίθμηση σελίδων.
 * @var array $s @var list<array> $stops @var list<array> $orders @var array $cfg @var array $extras @var bool $pending @var bool $preview @var string $url
 */
use App\Core\Barcode;
use App\Core\Qr;
use App\Services\PickList;

$b = $s['batch'];
$tpl = $cfg['template'];
$thermal = $tpl === 'thermal';
$compact = $tpl === 'compact';
$opt = ['zones' => $cfg['zones'], 'zone_by' => $cfg['zone_by'], 'nobin_section' => $cfg['nobin_section']];
$groups = PickList::groups($stops, $cfg['group'], $cfg['sort'], $opt);
$byBin = $cfg['group'] === 'bin';
// Τελάρα του batch: ένα ανά παραγγελία, κοινά, ή όλα σε ένα (τότε η στήλη «Βάλε στο τελάρο» δεν χρειάζεται)
$tmode = \App\Services\Totes::modeOf(count($orders), count(array_unique(array_map('intval', array_column($orders, 'tote')))));
$cols = array_values(array_filter($cfg['columns'], static fn($c) => !(($compact || $thermal) && $c === 'image') && !($tmode === 'single' && $c === 'totes')));
// Ίδιο τελάρο για πολλές παραγγελίες: μία ετικέτα με το άθροισμα
$byTote = static function (array $targets): array {
    $m = [];
    foreach ($targets as $t) {
        $m[(int) $t['tote']] = ($m[(int) $t['tote']] ?? 0.0) + (float) $t['qty'];
    }
    ksort($m);
    return $m;
};
$col = static fn(string $k) => in_array($k, $cols, true);
$seqMap = \App\Services\PickList::seqMap($orders);
$ncols = count($cols);
$qtyIdx = array_search('qty', $cols, true);
$tq = static fn(array $list) => array_sum(array_column($list, 'qty'));
$fs = $compact ? '10.5px' : ['s' => '10.5px', 'm' => '12px', 'l' => '13.5px'][$cfg['font']];
$land = $cfg['orientation'] === 'landscape' && !$thermal;
$q = static fn(array $p) => '?' . http_build_query(array_filter($p + ['group' => $cfg['group'], 'sort' => $cfg['sort'], 'tpl' => $tpl, 'pending' => $pending ? '1' : '', 'split' => $cfg['split'] ? '1' : '0'], static fn($v) => $v !== '' && $v !== null));
// Φύλλα: ένα ανά ζώνη (για παράλληλη συλλογή από πολλούς pickers) ή ένα για όλα
$split = $cfg['split'] && $byBin && count($groups) > 1;
$sheets = $split ? array_map(static fn($k, $g) => [$k => $g], array_keys($groups), array_values($groups)) : [$groups];
$nSheets = count($sheets);
$tc = static fn(int $t) => $cfg['tote_colors'] ? PickList::toteColor($t) : '#111';
$tote = static fn(int $t, float $qn) => '<span class="tt" style="--c:' . $tc($t) . '"><i></i>T' . $t . ' <b>×' . qty($qn) . '</b>' . '</span>';
$binHtml = static function (?string $bin) use ($thermal): string {
    $bs = PickList::bins($bin);
    if (!$bs) {
        return '<span class="nobin">—</span>';
    }
    return '<span class="bin1">' . e($bs[0]) . '</span>' . (count($bs) > 1 ? '<span class="bin2">ή ' . e(implode(', ', array_slice($bs, 1))) . '</span>' : '');
};
$storesHtml = static function (array $st) use ($extras): string {
    $x = $extras[(int) $st['mtrl']] ?? null;
    $h = '';
    if ($x && $x['low']) {
        $h .= '<span class="low" title="Απόθεμα κατανομής ' . qty((float) $x['stock']) . ' για ζήτηση ' . qty($x['need']) . ' (όλες οι εκκρεμείς)">⚠ οριακό ' . qty((float) $x['stock']) . '/' . qty($x['need']) . '</span>';
    }
    foreach ((array) ($st['stores'] ?? []) as $o) {
        $h .= '<span class="stc">' . e($o['name']) . ' <b>' . qty($o['qty']) . '</b></span>';
    }
    return $h;
};
$label = static fn(string $c) => match ($c) {
    'stop' => '#', 'check' => '☐', 'image' => '', 'item' => $cfg['group'] === 'model' ? 'Χρώμα · μέγεθος' : 'Είδος', 'bin' => 'Θέση', 'barcode' => 'Barcode', 'code' => 'Κωδικός',
    'model' => 'Μοντέλο', 'qty' => 'Ποσ.', 'totes' => 'Βάλε στο τελάρο', 'orders' => 'Παραγγελίες', 'seq' => 'Α/Α εκτ.', 'stores' => 'Άλλοι χώροι', 'linebc' => 'Scan', default => '',
};
$carrier = static fn(array $o) => \App\Carriers\Carriers::forOrder($o) !== null ? \App\Carriers\Carriers::name(\App\Carriers\Carriers::forOrder($o)) : (string) $o['courier_name'];
$printed = date('d/m/Y H:i');
?>
<style>
  body{font-size:<?= $fs ?>}
  <?php if ($preview): ?>.bar{display:none}<?php endif; ?>
  .sheet{<?= $land ? 'width:297mm;min-height:210mm' : '' ?>}
  .sheet + .sheet{break-before:page}
  @media print{
    @page{size:<?= $thermal ? '80mm auto' : 'A4 ' . ($land ? 'landscape' : 'portrait') ?>;margin:<?= $thermal ? '2mm' : '9mm 9mm 12mm' ?>;
      <?php if ($cfg['page_numbers'] && !$thermal): ?>@bottom-right{content:"Σελίδα " counter(page) " / " counter(pages);font:9px Arial,sans-serif;color:#555}
      @bottom-left{content:"<?= e($b['code']) ?> · εκτύπωση <?= $printed ?>";font:9px Arial,sans-serif;color:#555}<?php endif; ?>}
  }
  *{-webkit-print-color-adjust:exact;print-color-adjust:exact}
  .pl-head{display:flex;justify-content:space-between;gap:14px;align-items:flex-start;border-bottom:2px solid #111;padding-bottom:8px}
  .pl-head h1{font-size:1.6em;line-height:1.15}
  .pl-sub{margin-top:3px;font-size:1.05em}.pl-sub b{background:#111;color:#fff;border-radius:4px;padding:1px 7px}
  .pl-pend{display:inline-block;margin-left:6px;background:#d97706;color:#fff;border-radius:4px;padding:1px 7px;font-weight:700;font-size:.8em;vertical-align:middle}
  .pl-right{display:flex;gap:10px;align-items:flex-start;text-align:right}
  .pl-co{font-size:.95em;color:#444}
  .pl-qr svg{display:block}.pl-qr small{display:block;text-align:center;font-size:8px;color:#666}
  .pl-kpi{display:flex;gap:14px;margin-top:6px;flex-wrap:wrap}.pl-kpi b{font-size:1.15em}
  .pl-tools{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0 0;align-items:center}
  .pl-tools .tg{display:inline-flex;align-items:center;gap:6px;border:1px solid #ccc;border-radius:8px;padding:6px 10px;color:#333;text-decoration:none;font-size:11.5px}
  .pl-tools .tg.on{background:#4f46e5;border-color:#4f46e5;color:#fff}
  .thumb{width:<?= $compact ? 30 : 44 ?>px;height:<?= $compact ? 30 : 44 ?>px;object-fit:cover;border-radius:5px;border:1px solid #ddd;display:block}
  td.im{width:46px;padding-top:3px;padding-bottom:3px}
  td.ck{font-size:1.3em;width:16px}
  td.no{width:22px;font-weight:700;color:#555;text-align:right}
  td.bn{white-space:nowrap}
  td.ords{font-family:monospace;font-size:.92em;max-width:220px;word-break:break-word}
  td.seqs{white-space:normal;max-width:90px}
  .th-ord{font-family:monospace;font-size:.95em;margin-top:2px}
  .bin1{font:700 1.3em/1.1 ui-monospace,Consolas,monospace;letter-spacing:.02em}
  .bin2{display:block;font-size:.82em;color:#555;white-space:normal;max-width:34mm}
  .nobin{color:#999}
  td.qt{font-size:1.35em}
  .tt{display:inline-flex;align-items:center;gap:3px;border:1.5px solid var(--c);color:var(--c);border-radius:5px;padding:0 5px 0 3px;margin:1px 3px 1px 0;font-weight:700;font-size:.95em;white-space:nowrap}
  .tt i{width:9px;height:9px;border-radius:2px;background:var(--c);display:inline-block}
  .tt b{color:#111}
  .low{display:inline-block;background:#fef3c7;border:1px solid #d97706;color:#92400e;border-radius:4px;padding:0 4px;font-weight:700;font-size:.85em;margin:1px 3px 1px 0;white-space:nowrap}
  .stc{display:inline-block;border:1px solid #bae6fd;background:#f0f9ff;color:#0369a1;border-radius:4px;padding:0 4px;font-size:.85em;margin:1px 3px 1px 0;white-space:nowrap}
  td.lbc svg{display:block;max-width:44mm;height:9mm}
  tr.zh td{background:#111;color:#fff;font-size:1.05em;border:0;padding:6px 8px}
  tr.zh td .muted{color:#cbd5e1}
  tr.zh.nb td{background:#6b7280}
  tbody.zbreak{break-before:page}
  <?php if ($compact): ?>th,td{padding:2px 4px}.bin1{font-size:1.15em}td.qt{font-size:1.15em}<?php endif; ?>
  .sig{display:grid;grid-template-columns:repeat(3,1fr);gap:18px;margin-top:22px}
  .sig div{border-top:1px solid #111;padding-top:4px;font-size:.9em;color:#444}
  .foot{margin-top:14px;font-size:.92em;color:#333;white-space:pre-line}
  .urgent{background:#dc2626;color:#fff;border-radius:3px;padding:0 5px;font-weight:700;font-size:.85em}
  .codbox{background:#fef3c7;border:1px solid #d97706;border-radius:4px;padding:0 4px;font-weight:700}
  .note{display:block;border-left:3px solid #111;padding-left:5px;margin-top:2px;font-weight:600}
  td.tc{white-space:nowrap}
  <?php if ($thermal): ?>
  .sheet{width:76mm;min-height:0;padding:3mm;margin:10px auto;font-size:11.5px}
  .pl-head{flex-direction:column;gap:4px}.pl-head h1{font-size:15px}.pl-right{justify-content:space-between;width:100%}
  .th-z{background:#111;color:#fff;font-weight:700;padding:3px 5px;margin:8px 0 2px;font-size:12.5px}
  .th-z.nb{background:#6b7280}
  .th-s{border-bottom:1px dashed #555;padding:5px 0;break-inside:avoid}
  .th-r1{display:flex;gap:6px;align-items:baseline}
  .th-r1 .no{font-weight:700;color:#555;min-width:18px}
  .th-r1 .q{margin-left:auto;font-size:17px;font-weight:800}
  .th-n{font-weight:700;margin-top:1px}
  .th-tot{margin-top:2px}
  .th-tl{width:100%;font-size:11px}
  <?php endif; ?>
</style>
<?php foreach ($sheets as $si => $sheet): $sheetStops = array_merge(...array_values($sheet) ?: [[]]); $zoneName = $split ? (string) array_key_first($sheet) : ''; ?>
<div class="sheet">
  <div class="pl-head">
    <div>
      <h1><?= e($cfg['title']) ?> · <span style="font-family:monospace"><?= e($b['code']) ?></span><?php if ($pending): ?><span class="pl-pend">ΜΟΝΟ ΕΚΚΡΕΜΗ</span><?php endif; ?></h1>
      <?php if ($split): ?><div class="pl-sub"><b>Φύλλο <?= $si + 1 ?> / <?= $nSheets ?></b> · <?= e($zoneName) ?> · <?= count($sheetStops) ?> στάσεις · <?= qty($tq($sheetStops)) ?> τεμ.</div><?php endif; ?>
      <?php if ($cfg['show_meta']): ?>
        <div class="pl-kpi muted"><span>Picker <b><?= e($b['user_name'] ?: '—') ?></b></span><span><b><?= count($orders) ?></b> παραγγελίες</span>
          <span><b><?= count($stops) ?></b> στάσεις</span><span><b><?= qty($tq($stops)) ?></b> τεμάχια</span><span>Εκτύπωση <?= $printed ?></span></div>
      <?php endif; ?>
    </div>
    <div class="pl-right">
      <?php if ($cfg['show_company'] && !$thermal): ?>
        <div class="pl-co"><b><?= e((string) \App\Core\App::config('app.company_name', '')) ?></b><br><?= e((string) \App\Core\App::config('app.company_address', '')) ?></div>
      <?php endif; ?>
      <?php if ($cfg['qr']): ?><div class="pl-qr" title="Σκανάρετε για να ανοίξει το picking στο κινητό"><?= Qr::svg($url, $thermal ? 18 : 22) ?><small>άνοιγμα στο κινητό</small></div><?php endif; ?>
    </div>
  </div>

  <?php if ($si === 0 && !$preview): ?>
  <div class="noprint pl-tools">
    <div class="seg"><?php foreach (PickList::GROUPS as $k => $l): ?><a class="<?= $cfg['group'] === $k ? 'on' : '' ?>" href="<?= e($q(['group' => $k])) ?>"><?= e($l) ?></a><?php endforeach; ?></div>
    <?php if (!$byBin): ?><div class="seg"><?php foreach (PickList::SORTS as $k => $l): ?><a class="<?= $cfg['sort'] === $k ? 'on' : '' ?>" href="<?= e($q(['sort' => $k])) ?>"><?= e($l) ?></a><?php endforeach; ?></div><?php endif; ?>
    <div class="seg"><?php foreach (PickList::TEMPLATES as $k => $l): ?><a class="<?= $tpl === $k ? 'on' : '' ?>" href="<?= e($q(['tpl' => $k])) ?>"><?= e(explode(' (', $l)[0]) ?></a><?php endforeach; ?></div>
    <a class="tg <?= $pending ? 'on' : '' ?>" href="<?= e($q(['pending' => $pending ? '' : '1'])) ?>" title="Επανεκτύπωση μόνο όσων δεν έχουν μαζευτεί ακόμη">⏳ Μόνο εκκρεμή</a>
    <?php if ($byBin && $cfg['zones']): ?><a class="tg <?= $cfg['split'] ? 'on' : '' ?>" href="<?= e($q(['split' => $cfg['split'] ? '0' : '1'])) ?>" title="Ένα φύλλο ανά ζώνη, για παράλληλη συλλογή από πολλούς pickers">👥 Φύλλο ανά ζώνη</a><?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if (!$sheetStops): ?>
    <p style="margin-top:14px"><b><?= $pending ? 'Όλα τα είδη έχουν μαζευτεί.' : 'Δεν υπάρχουν είδη.' ?></b></p>
  <?php elseif ($thermal): ?>
    <?php foreach ($sheet as $key => $list): $nb = $key === 'Χωρίς θέση'; ?>
      <?php if ($key !== ''): ?><div class="th-z<?= $nb ? ' nb' : '' ?>"><?= e($cfg['group'] === 'model' ? $list[0]['name'] : $key) ?> · <?= qty($tq($list)) ?> τεμ.</div><?php endif; ?>
      <?php foreach ($list as $st): $var = trim($st['color'] . ' · ' . $st['size'], ' ·'); ?>
        <div class="th-s">
          <div class="th-r1"><?php if ($col('stop')): ?><span class="no">#<?= (int) $st['no'] ?></span><?php endif; ?><?php if ($col('bin')): ?><span><?= $binHtml($st['bin']) ?></span><?php endif; ?><span class="q">×<?= qty($st['qty']) ?></span></div>
          <div class="th-n"><?= $col('check') ? '☐ ' : '' ?><?= e($st['name']) ?></div>
          <div class="muted"><?= e($var) ?><?= $col('code') ? ' · ' . e($st['code']) : '' ?><?= $col('barcode') && $st['barcode'] ? ' · ' . e($st['barcode']) : '' ?></div>
          <?php if ($col('totes')): ?><div class="th-tot"><?php foreach ($byTote($st['targets']) as $tn => $tqn): ?><?= $tote($tn, $tqn) ?><?php endforeach; ?></div><?php endif; ?>
          <?php if ($col('orders') || $col('seq')): $or = \App\Services\PickList::orderRefs($st['targets'], $seqMap); ?><div class="th-ord"><?php if ($col('orders')): ?><?= e(implode(', ', array_column($or, 'fincode'))) ?><?php endif; ?><?php if ($col('seq')): ?><?= $col('orders') ? ' · ' : '' ?>α/α <b><?= e(implode(', ', array_column($or, 'seq'))) ?></b><?php endif; ?></div><?php endif; ?>
          <?php if ($col('stores') && ($sh = $storesHtml($st)) !== ''): ?><div><?= $sh ?></div><?php endif; ?>
          <?php if ($col('linebc') && ($st['barcode'] || $st['code'])): ?><div class="lbc"><?= Barcode::svg((string) ($st['barcode'] ?: $st['code']), 30) ?></div><?php endif; ?>
        </div>
      <?php endforeach; ?>
    <?php endforeach; ?>
  <?php else: ?>
  <table>
    <thead><tr><?php foreach ($cols as $c): ?><th class="<?= $c === 'qty' ? 'r' : '' ?>"><?= e($label($c)) ?></th><?php endforeach; ?></tr></thead>
    <?php $gi = 0; foreach ($sheet as $key => $list): $nb = $key === 'Χωρίς θέση'; ?>
      <tbody class="grp<?= $byBin && $cfg['zone_break'] && !$split && $gi++ > 0 ? ' zbreak' : '' ?>">
      <?php if ($key !== ''): ?>
        <?php if ($byBin): ?>
          <tr class="zh<?= $nb ? ' nb' : '' ?>"><td colspan="<?= $ncols ?>"><b><?= e($key) ?></b> <span class="muted">· <?= count($list) ?> στάσεις · <?= qty($tq($list)) ?> τεμ.<?= $nb ? ' · συμπληρώστε τη θέση στο SoftOne' : '' ?></span></td></tr>
        <?php else: ?>
          <tr class="gh"><td colspan="<?= $cfg['group_totals'] && $qtyIdx !== false ? $qtyIdx : $ncols ?>"><b><?= e($cfg['group'] === 'model' ? $list[0]['name'] : $key) ?></b>
            <span class="muted"><?= $cfg['group'] === 'model' ? e($list[0]['model'] . ($list[0]['category'] ? ' · ' . $list[0]['category'] : '')) : count($list) . ' κωδικοί' ?></span></td>
            <?php if ($cfg['group_totals'] && $qtyIdx !== false): ?><td class="r"><b><?= qty($tq($list)) ?></b></td><?php if ($ncols - $qtyIdx - 1 > 0): ?><td colspan="<?= $ncols - $qtyIdx - 1 ?>"></td><?php endif; ?><?php endif; ?></tr>
        <?php endif; ?>
      <?php endif; ?>
      <?php foreach ($list as $st): $var = trim($st['color'] . ' · ' . $st['size'], ' ·'); ?>
        <tr>
        <?php foreach ($cols as $c): ?>
          <?php switch ($c):
            case 'stop': ?><td class="no"><?= (int) $st['no'] ?></td><?php break;
            case 'check': ?><td class="ck">☐</td><?php break;
            case 'image': ?><td class="im"><?php if ($st['image']): ?><img class="thumb" src="<?= e($st['image']) ?>" alt="" onerror="this.remove()"><?php endif; ?></td><?php break;
            case 'item': ?><td><?php if ($cfg['group'] === 'model'): ?><b><?= e($var ?: '—') ?></b><?php else: ?><?= e($st['name']) ?><div class="muted"><?= e($var) ?></div><?php endif; ?></td><?php break;
            case 'bin': ?><td class="bn"><?= $binHtml($st['bin']) ?></td><?php break;
            case 'barcode': ?><td style="font-family:monospace"><?= e($st['barcode'] ?: '—') ?></td><?php break;
            case 'code': ?><td style="font-family:monospace"><?= e($st['code']) ?></td><?php break;
            case 'model': ?><td style="font-family:monospace"><?= e($st['model']) ?></td><?php break;
            case 'qty': ?><td class="r qt"><b><?= qty($st['qty']) ?></b></td><?php break;
            case 'totes': ?><td><?php foreach ($byTote($st['targets']) as $tn => $tqn): ?><?= $tote($tn, $tqn) ?><?php endforeach; ?></td><?php break;
            case 'orders': ?><td class="ords"><?= e(implode(', ', array_column(\App\Services\PickList::orderRefs($st['targets'], $seqMap), 'fincode'))) ?></td><?php break;
            case 'seq': ?><td class="seqs"><b><?= e(implode(', ', array_column(\App\Services\PickList::orderRefs($st['targets'], $seqMap), 'seq'))) ?></b></td><?php break;
            case 'stores': ?><td><?= $storesHtml($st) ?></td><?php break;
            case 'linebc': ?><td class="lbc"><?= $st['barcode'] || $st['code'] ? Barcode::svg((string) ($st['barcode'] ?: $st['code']), 34) : '' ?></td><?php break;
          endswitch; ?>
        <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    <?php endforeach; ?>
    <?php if ($qtyIdx !== false): ?>
      <tfoot><tr><td colspan="<?= max(1, $qtyIdx) ?>" class="r"><b><?= $split ? 'Σύνολο φύλλου' : 'Σύνολο' ?></b></td><td class="r"><b><?= qty($tq($sheetStops)) ?></b></td><?php if ($ncols - $qtyIdx - 1 > 0): ?><td colspan="<?= $ncols - $qtyIdx - 1 ?>"></td><?php endif; ?></tr></tfoot>
    <?php endif; ?>
  </table>
  <?php endif; ?>

  <?php if ($si === $nSheets - 1): ?>
    <?php if ($cfg['totes_table'] && $orders): ?>
    <h3><?= $tmode === 'single' ? 'Παραγγελίες · όλες στο ίδιο τελάρο, διαλογή στη συσκευασία' : ($tmode === 'shared' ? 'Τελάρα · κοινά, οι παραγγελίες χωρίζονται στη συσκευασία' : 'Τελάρα') ?></h3>
    <?php if ($thermal): ?>
      <table class="th-tl"><tbody>
      <?php foreach ($orders as $o): ?>
        <tr><td><?= $tote((int) $o['tote'], (float) $o['pieces']) ?></td><td><b><?= e($o['fincode']) ?></b><?= $o['priority'] ? ' <span class="urgent">ΕΠΕΙΓΟΝ</span>' : '' ?><br><span class="muted"><?= e($carrier($o)) ?><?= (float) $o['cod_amount'] > 0 ? ' · <span class="codbox">ΑΝΤ. ' . money($o['cod_amount']) . '</span>' : '' ?></span><?= $o['comments'] ? '<span class="note">' . e((string) $o['comments']) . '</span>' : '' ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php else: ?>
    <table>
      <thead><tr><th>Τελάρο</th>
        <?php foreach ($cfg['tote_columns'] as $c): ?><th class="<?= in_array($c, ['pieces', 'cod'], true) ? 'r' : '' ?>"><?= e(PickList::TOTE_COLUMNS[$c][0]) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($orders as $o): ?>
        <tr><td class="tc"><?= $tote((int) $o['tote'], (float) $o['pieces']) ?></td>
        <?php foreach ($cfg['tote_columns'] as $c): ?>
          <?php switch ($c):
            case 'order': ?><td><b><?= e($o['fincode']) ?></b><?= (string) $o['fincode'] !== (string) $o['findoc'] ? ' <span class="muted">' . (int) $o['findoc'] . '</span>' : '' ?><?= $o['priority'] ? ' <span class="urgent">ΕΠΕΙΓΟΝ</span>' : '' ?></td><?php break;
            case 'customer': ?><td><?= e((string) $o['customer_name']) ?></td><?php break;
            case 'phone': ?><td><?= e((string) $o['phone']) ?></td><?php break;
            case 'carrier': ?><td><?= e($carrier($o)) ?></td><?php break;
            case 'payment': ?><td><?= e((string) $o['payment_name']) ?></td><?php break;
            case 'cod': ?><td class="r"><?= (float) $o['cod_amount'] > 0 ? '<span class="codbox">' . money($o['cod_amount']) . '</span>' : '' ?></td><?php break;
            case 'pieces': ?><td class="r"><b><?= qty($o['pieces']) ?></b></td><?php break;
            case 'notes': ?><td><?= $o['comments'] ? '<span class="note">' . e((string) $o['comments']) . '</span>' : '' ?></td><?php break;
          endswitch; ?>
        <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($cfg['signatures']): ?>
      <div class="sig"><div>Συλλογή · υπογραφή / ώρα</div><div>Έλεγχος · υπογραφή / ώρα</div><div>Συσκευασία · υπογραφή / ώρα</div></div>
    <?php endif; ?>
    <?php if ($cfg['footer'] !== ''): ?><div class="foot"><?= e($cfg['footer']) ?></div><?php endif; ?>
  <?php elseif ($cfg['signatures']): ?>
    <div class="sig"><div>Συλλογή <?= e($zoneName) ?> · υπογραφή / ώρα</div><div></div><div></div></div>
  <?php endif; ?>
</div>
<?php endforeach; ?>
