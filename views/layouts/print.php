<!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<title><?= e($title ?? '') ?></title>
<style>
  body{font:12px/1.4 Arial,Helvetica,sans-serif;color:#111;margin:0;background:#f3f4f6}
  .bar{position:sticky;top:0;background:#111827;color:#fff;padding:10px 16px;display:flex;gap:10px;align-items:center}
  .bar button{background:#4f46e5;color:#fff;border:0;border-radius:8px;padding:8px 14px;font:inherit;cursor:pointer}
  .sheet{background:#fff;width:210mm;min-height:297mm;margin:16px auto;padding:12mm;box-sizing:border-box;box-shadow:0 2px 10px rgba(0,0,0,.1)}
  h1{font-size:18px;margin:0}.muted{color:#666}
  table{width:100%;border-collapse:collapse;margin-top:8px}th,td{border-bottom:1px solid #ddd;padding:5px 4px;text-align:left;vertical-align:top}
  th{font-size:10px;text-transform:uppercase;color:#555}.r{text-align:right}
  .tag{display:inline-block;border:1px solid #111;border-radius:4px;padding:0 5px;margin:1px 3px 1px 0;font-weight:700;font-size:11px}
  h3{margin:16px 0 4px;font-size:13px}
  tr.gh td{background:#f3f4f6;border-top:2px solid #111;border-bottom:1px solid #999;font-size:12.5px}
  tbody.grp{break-inside:avoid}
  .seg{display:flex;border:1px solid #ccc;border-radius:8px;overflow:hidden;font-size:11.5px;flex-wrap:wrap;max-width:330px}
  .seg a{padding:6px 10px;color:#333;text-decoration:none;border-left:1px solid #ccc}.seg a:first-child{border-left:0}.seg a.on{background:#4f46e5;color:#fff}
  @media print{body{background:#fff}.bar,.noprint{display:none}.sheet{margin:0;box-shadow:none;width:auto;min-height:0}@page{size:A4;margin:10mm}}
</style>
</head>
<body>
<div class="bar"><button onclick="window.print()">🖨️ Εκτύπωση</button><span><?= e($title ?? '') ?></span></div>
<?= $content ?>
<script>if (location.search.indexOf('auto=1') >= 0) { addEventListener('load', function () { window.print(); }); }   // μετά τη φόρτωση των εικόνων</script>
</body>
</html>
