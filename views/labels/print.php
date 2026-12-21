<?php
/**
 * Σελίδα εκτύπωσης ετικετών (θέσεις ή είδη). Μία ετικέτα ανά σελίδα στο θερμικό, πλέγμα σε A4.
 * @var string $tpl @var array $t [ετικέτα, τύπος, w, h, cols] @var list<array> $labels @var bool $qr
 */
use App\Core\Barcode;
use App\Core\Qr;

[$name, $kind, $w, $h, $cols] = $t;
$a4 = $cols > 0;
$small = $h <= 30;
?><!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<title>Ετικέτες · <?= e($name) ?></title>
<style>
<?php if ($a4): ?>
@page{size:A4;margin:<?= $kind === 'bin' ? '10mm 6mm' : '10.5mm 0' ?>}
.sheet{display:grid;grid-template-columns:repeat(<?= (int) $cols ?>,<?= $w ?>mm);grid-auto-rows:<?= $h ?>mm;justify-content:center}
<?php else: ?>
@page{size:<?= $w ?>mm <?= $h ?>mm;margin:0}
.sheet{display:block}.lab{page-break-after:always;break-after:page}
<?php endif; ?>
*{box-sizing:border-box}html,body{margin:0;padding:0;font-family:Arial,Helvetica,sans-serif;color:#000;background:#fff}
.lab{width:<?= $w ?>mm;height:<?= $h ?>mm;overflow:hidden;display:flex;flex-direction:column;justify-content:center;padding:<?= $small ? '1.2mm 2mm' : '2.5mm 3.5mm' ?>}
.bc{display:block;width:100%;height:100%}
/* Θέση ραφιού: μεγάλος κωδικός + barcode */
.bin{display:grid;grid-template-columns:1fr auto;grid-template-rows:auto 1fr;gap:1mm 3mm;height:100%}
.bin .code{font-weight:800;font-size:<?= $h >= 45 ? '17mm' : ($h >= 35 ? '12mm' : '9mm') ?>;line-height:.95;letter-spacing:-.02em;white-space:nowrap;overflow:hidden;text-overflow:clip;align-self:center}
.bin .bar{grid-column:1/-1;min-height:0}
.bin .qr{grid-row:1;grid-column:2;align-self:center}.bin .qr svg{width:<?= $h >= 45 ? '18mm' : '11mm' ?>;height:auto;display:block}
.bin.has-qr .bar{grid-column:1/-1}
/* Είδος */
.it{display:flex;flex-direction:column;height:100%;gap:.6mm}
.it .nm{font-size:<?= $small ? '2.3mm' : '2.8mm' ?>;font-weight:700;line-height:1.1;max-height:2.3em;overflow:hidden}
.it .vr{font-size:<?= $small ? '2.4mm' : '3mm' ?>;display:flex;justify-content:space-between;gap:2mm}.it .vr b{font-size:<?= $small ? '3mm' : '3.6mm' ?>}
.it .bar{flex:1;min-height:0}
.it .no{font-family:"Courier New",monospace;font-size:<?= $small ? '2.6mm' : '3mm' ?>;text-align:center;letter-spacing:.04em;display:flex;justify-content:space-between}
@media screen{body{background:#e5e7eb;padding:16px}.sheet{gap:8px;display:flex;flex-wrap:wrap}.lab{background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.2)}
.bar-top{position:sticky;top:0;background:#111827;color:#fff;padding:10px 14px;margin:-16px -16px 16px;display:flex;gap:12px;align-items:center;font-size:14px}
.bar-top button{background:#fff;border:0;border-radius:8px;padding:7px 14px;font-weight:700;cursor:pointer}}
@media print{.bar-top{display:none}}
</style>
</head>
<body>
<div class="bar-top"><b><?= count($labels) ?> ετικέτες</b><span><?= e($name) ?></span><span style="flex:1"></span><button onclick="window.print()">Εκτύπωση</button></div>
<div class="sheet">
<?php foreach ($labels as $l): ?>
  <?php if ($kind === 'bin'): ?>
  <div class="lab"><div class="bin <?= $qr ? 'has-qr' : '' ?>">
    <div class="code"><?= e($l['bin']) ?></div>
    <?php if ($qr): ?><div class="qr"><?= Qr::svg($l['bin'], 18) ?></div><?php endif; ?>
    <div class="bar"><?= Barcode::svg($l['bin'], 50) ?></div>
  </div></div>
  <?php else: ?>
  <div class="lab"><div class="it">
    <div class="nm"><?= e($l['name'] !== '' ? $l['name'] : $l['code']) ?></div>
    <div class="vr"><span><b><?= e($l['code']) ?></b></span><span><?= e(trim($l['color'] . ($l['size'] !== '' ? ' · ' : '') . $l['size'])) ?></span></div>
    <div class="bar"><?= Barcode::svg($l['barcode'], 50) ?></div>
    <div class="no"><span><?= e($l['barcode']) ?></span><span><?= e($l['bin']) ?></span></div>
  </div></div>
  <?php endif; ?>
<?php endforeach; ?>
</div>
<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 250); });</script>
</body>
</html>
