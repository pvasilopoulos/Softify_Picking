<?php $paper = (string) \App\Core\App::config('app.label_paper', '100x150'); [$pw, $ph] = array_map('intval', explode('x', $paper)) + [100, 150]; ?><!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<title><?= e($title ?? '') ?></title>
<style>
  @page label{size:<?= $pw ?>mm <?= $ph ?>mm;margin:0}
  @page slip{size:A5;margin:0}
  *{box-sizing:border-box}
  body{margin:0;background:#e5e7eb;font:12px/1.35 Arial,Helvetica,sans-serif;color:#000}
  .bar{position:sticky;top:0;background:#111827;color:#fff;padding:10px 16px;display:flex;gap:10px;align-items:center;font-family:system-ui,sans-serif;z-index:2}
  .bar button{background:#4f46e5;color:#fff;border:0;border-radius:8px;padding:8px 14px;font:inherit;cursor:pointer}
  .label{page:label;width:<?= $pw ?>mm;height:<?= $ph ?>mm;background:#fff;margin:12px auto;padding:4mm;display:flex;flex-direction:column;gap:2.5mm;overflow:hidden;page-break-after:always;break-after:page;box-shadow:0 2px 10px rgba(0,0,0,.15)}
  .slip{page:slip;width:148mm;min-height:210mm;background:#fff;margin:12px auto;padding:9mm;page-break-after:always;break-after:page;box-shadow:0 2px 10px rgba(0,0,0,.15)}
  .row{display:flex;justify-content:space-between;align-items:flex-start;gap:3mm}
  .carrier{font-size:20px;font-weight:900;letter-spacing:-.02em}
  .box{border:2px solid #000;border-radius:3mm;padding:2.5mm 3mm}
  .lbl{font-size:8.5px;font-weight:700;letter-spacing:.08em}
  .to{font-size:16px;font-weight:800;line-height:1.2}
  .big{font-size:15px}
  .cod{background:#000;color:#fff;border-radius:3mm;padding:2.5mm;text-align:center;font-size:17px;font-weight:900}
  .bc{width:100%;height:24mm;display:block}
  .vno{text-align:center;font:700 15px/1 monospace;letter-spacing:2px}
  .small{font-size:9.5px;color:#333}
  .test{position:absolute;transform:rotate(-28deg);font-size:34px;font-weight:900;color:rgba(220,38,38,.18);margin:45mm 0 0 8mm;pointer-events:none}
  table{width:100%;border-collapse:collapse;margin-top:4mm}th,td{border-bottom:1px solid #ccc;padding:4px 3px;text-align:left;vertical-align:top}th{font-size:9px;text-transform:uppercase;color:#555}.r{text-align:right}
  h1{font-size:17px;margin:0}
  .note{max-width:640px;margin:14px auto;background:#fff;border-radius:10px;padding:12px 16px;font-family:system-ui,sans-serif;font-size:13.5px;box-shadow:0 2px 10px rgba(0,0,0,.1)}.note a{color:#4f46e5;font-weight:600;margin-right:12px}.note.err{border-left:4px solid #dc2626}
  @media print{body{background:#fff}.bar,.note{display:none}.label,.slip{margin:0;box-shadow:none}}
</style>
</head>
<body>
<div class="bar"><button onclick="window.print()">🖨️ Εκτύπωση</button><span><?= e($title ?? '') ?></span></div>
<?= $content ?>
<script>if (location.search.indexOf('auto=1') >= 0) { window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 150); }); }</script>
</body>
</html>
