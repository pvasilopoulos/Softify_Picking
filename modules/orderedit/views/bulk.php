<?php
/**
 * Μαζική αλλαγή ενός πεδίου σε πολλές παραγγελίες.
 * @var array $fields @var array $carriers @var string $field @var string $value @var string $text @var string $reason @var ?list<array> $rows @var ?array $last @var int $max
 */
use Modules\Orderedit\Edits;
use Modules\Orderedit\Fields;

$okRows = $rows ? array_values(array_filter($rows, static fn($r) => $r['ok'])) : [];
$f = $fields[$field] ?? null;
$table = static function (array $rows, ?array $f): string {
    ob_start(); ?>
    <div class="tbl-wrap"><table class="tbl compact">
      <thead><tr><th>Παραγγελία</th><th>Πελάτης</th><th>Τώρα</th><th>Νέα τιμή</th><th>Αποτέλεσμα</th></tr></thead>
      <tbody><?php foreach ($rows as $r): ?>
        <tr class="<?= $r['ok'] ? '' : 'muted' ?>">
          <td><?= $r['findoc'] ? '<a href="/orders/' . (int) $r['findoc'] . '/edit?back=' . rawurlencode('/m/orderedit/bulk') . '"><b class="num">' . e((string) ($r['fincode'] ?: $r['findoc'])) . '</b></a>' : '<span class="mono">' . e($r['token']) . '</span>' ?></td>
          <td><?= e((string) $r['customer']) ?></td>
          <td><?= $f ? e(Fields::show($f, $r['old'])) : e($r['old']) ?></td>
          <td><b><?= $f ? e(Fields::show($f, $r['new'])) : e($r['new']) ?></b></td>
          <td><?php if ($r['ok']): ?>
              <?php $s = $r['status'] ?? ($r['approval'] ? 'approval' : null); ?>
              <?php if ($s): [$tone, $label] = Edits::STATUS[$s] ?? ['ok', $s]; ?><span class="badge <?= $tone ?>"><?= e($label) ?></span>
              <?php else: ?><span class="badge ok">θα αλλάξει</span><?php endif; ?>
            <?php else: ?><span class="badge bad">όχι</span> <small><?= e($r['reason']) ?></small><?php endif; ?></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php return (string) ob_get_clean();
};
?>
<div class="topbar">
  <div><h1>Μαζική αλλαγή παραγγελιών</h1><div class="sub">Ένα πεδίο, ίδια τιμή, σε πολλές παραγγελίες · κάθε παραγγελία στέλνεται χωριστά στο SoftOne</div></div>
  <div class="grow"></div>
  <a class="btn" href="/m/orderedit"><?= icon('arrow-r', 15) ?> Αλλαγές παραγγελιών</a>
</div>
<div class="content oe">
  <?= partial('partials/flashes') ?>

  <?php if ($last): $lf = Fields::get((string) $last['field']); ?>
    <section class="card">
      <div class="card-h"><?= icon('check', 16) ?> Αποτέλεσμα <span class="muted"><?= e((string) $last['label']) ?> → <?= e($lf ? Fields::show($lf, (string) $last['value']) : (string) $last['value']) ?> · <?= e(dt($last['at'])) ?></span>
        <span class="grow"></span><span class="badge ok"><?= count(array_filter($last['rows'], static fn($r) => $r['ok'])) ?> εντάξει</span>
        <?php if ($n = count(array_filter($last['rows'], static fn($r) => !$r['ok']))): ?><span class="badge bad"><?= $n ?> όχι</span><?php endif; ?></div>
      <?= $table($last['rows'], $lf) ?>
    </section>
  <?php endif; ?>

  <?php if (!$fields): ?>
    <section class="card"><p class="oe-p muted">Δεν έχετε δικαίωμα αλλαγής σε κανένα πεδίο κεφαλίδας (Αλλαγές παραγγελιών → Ρυθμίσεις → Δικαιώματα).</p></section>
  <?php else: $f = $fields[$field] ?? null; ?>
  <section class="card">
    <div class="card-h"><?= icon('columns', 16) ?> Αλλαγή</div>
    <form method="post" action="/m/orderedit/bulk" class="oe-bulk">
      <?= csrf_field() ?><input type="hidden" name="step" value="check">
      <div class="oe-grid">
        <label class="oe-f"><span class="oe-l">Πεδίο</span>
          <select class="input" name="field" required data-oe-field>
            <option value="">— διαλέξτε —</option>
            <?php foreach ($fields as $k => $x): ?><option value="<?= e($k) ?>" data-type="<?= e($x['type']) ?>"<?= $k === $field ? ' selected' : '' ?>><?= e($x['label']) ?><?= Fields::level($k) === 'approve' ? ' (με έγκριση)' : '' ?></option><?php endforeach; ?>
          </select></label>
        <label class="oe-f"><span class="oe-l">Νέα τιμή</span>
          <input class="input" name="value" value="<?= e($value) ?>" data-oe-value<?= $f && in_array($f['type'], ['carrier', 'select', 'bool'], true) ? ' hidden disabled' : '' ?>>
          <select class="input" name="value" data-oe-carrier<?= $f && $f['type'] === 'carrier' ? '' : ' hidden disabled' ?>>
            <?php foreach ($carriers as $ck => $cn): ?><option value="<?= e((string) $ck) ?>"<?= (string) $ck === $value ? ' selected' : '' ?>><?= e($cn) ?></option><?php endforeach; ?>
          </select>
          <?php foreach ($fields as $k => $x): if (!in_array($x['type'], ['select', 'bool'], true)) { continue; } $opts = $x['type'] === 'bool' ? ['0' => 'Όχι', '1' => 'Ναι'] : array_combine($x['options'], $x['options']); ?>
            <select class="input" name="value" data-oe-opts="<?= e($k) ?>"<?= $k === $field ? '' : ' hidden disabled' ?>><?php foreach ($opts as $ov => $ol): ?><option value="<?= e((string) $ov) ?>"<?= (string) $ov === $value ? ' selected' : '' ?>><?= e((string) $ol) ?></option><?php endforeach; ?></select>
          <?php endforeach; ?>
        </label>
        <label class="oe-f wide"><span class="oe-l">Αριθμοί παραγγελίας ή FINDOC</span>
          <textarea class="input mono" name="codes" rows="4" required placeholder="π.χ. 1394085, 1411293"><?= e($text) ?></textarea>
          <small class="muted">Χωρίστε με κόμμα, κενό ή νέα γραμμή · έως <?= (int) $max ?> τη φορά.</small></label>
        <label class="oe-f wide"><span class="oe-l">Αιτία</span><input class="input" name="reason" maxlength="250" value="<?= e($reason) ?>" placeholder="π.χ. αλλαγή μεταφορέα λόγω απεργίας"></label>
      </div>
      <div class="oe-actions"><button class="btn primary"><?= icon('eye', 15) ?> Έλεγχος</button></div>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($rows !== null): ?>
    <section class="card">
      <div class="card-h"><?= icon('eye', 16) ?> Τι θα γίνει <span class="muted"><?= count($okRows) ?> από <?= count($rows) ?> παραγγελίες</span></div>
      <?= $table($rows, $f) ?>
      <?php if ($okRows): ?>
        <form method="post" action="/m/orderedit/bulk" class="oe-confirm" onsubmit="return confirm('Αλλαγή σε <?= count($okRows) ?> παραγγελίες;')">
          <?= csrf_field() ?><input type="hidden" name="step" value="run"><input type="hidden" name="field" value="<?= e($field) ?>"><input type="hidden" name="value" value="<?= e($value) ?>">
          <input type="hidden" name="reason" value="<?= e($reason) ?>"><input type="hidden" name="codes" value="<?= e(implode("\n", array_column($okRows, 'token'))) ?>">
          <button class="btn primary"><?= icon('check', 15) ?> Αλλαγή σε <?= count($okRows) ?> παραγγελίες</button>
          <span class="muted">Κάθε παραγγελία στέλνεται χωριστά στο SoftOne<?= array_filter($okRows, static fn($r) => $r['approval']) ? '· όσες θέλουν έγκριση περνούν στις «Προς έγκριση»' : '' ?>.</span>
        </form>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
<script>
(function () {
  var sel = document.querySelector('[data-oe-field]'); if (!sel) { return; }
  sel.addEventListener('change', function () {
    var o = sel.options[sel.selectedIndex], t = o ? o.dataset.type : '';
    document.querySelectorAll('[name=value]').forEach(function (el) { el.hidden = true; el.disabled = true; });
    var show = t === 'carrier' ? document.querySelector('[data-oe-carrier]') : (t === 'select' || t === 'bool') ? document.querySelector('[data-oe-opts="' + sel.value + '"]') : document.querySelector('[data-oe-value]');
    if (show) { show.hidden = false; show.disabled = false; }
  });
})();
</script>
