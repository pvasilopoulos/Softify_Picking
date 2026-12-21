<?php
/**
 * Επεξεργασία παραγγελίας.
 * @var array $o @var list<array> $lines @var array $acc @var array $fields @var array $locked @var ?string $busy @var list<array> $history
 * @var array $variants @var array $carriers @var string $back @var ?array $in @var array $errors @var list<array> $conflicts @var ?list<array> $preview @var string $reason
 */
use Modules\Orderedit\Edits;
use Modules\Orderedit\Fields;

$no = $o['fincode'] ?: (string) $o['findoc'];
$st = Fields::state($o);
$stLabel = $st ? Fields::STATES[$st] : ($o['status'] === 'executed' ? 'Εκτελέστηκε' : 'Έκλεισε στο SoftOne');
$conflictKeys = array_flip(array_column($conflicts, 'field'));
$byMl = array_column($lines, null, 'mtrlines');
$self = '/orders/' . (int) $o['findoc'] . '/edit';
$backQ = '?back=' . rawurlencode($back);
$hdr = array_filter($fields, static fn($f) => !$f['line'] && $acc[$f['key']]['level'] !== 'none');
$groups = [];
foreach ($hdr as $k => $f) {
    $groups[$f['group']][$k] = $f;
}
$lineQ = $acc['line_qty']['level'] ?? 'none';
$lineV = $acc['line_variant']['level'] ?? 'none';
$anyEdit = (bool) array_filter($acc, static fn($a) => $a['can']);
$needApproval = (bool) array_filter($acc, static fn($a) => $a['can'] && $a['level'] === 'approve');
$approvalAll = $preview && !array_filter($preview, static fn($i) => !$i['approval']);
$approvalSome = $preview && array_filter($preview, static fn($i) => $i['approval']);
$hidden = static function (array $in, string $reason): string {
    $h = '';
    foreach (['f', 'base', 'q', 'qbase', 'v', 'vbase'] as $g) {
        foreach ((array) ($in[$g] ?? []) as $k => $v) {
            $h .= '<input type="hidden" name="' . $g . '[' . e((string) $k) . ']" value="' . e((string) $v) . '">';
        }
    }
    return $h . '<input type="hidden" name="reason" value="' . e($reason) . '">';
};
?>
<div class="topbar">
  <?= back_btn($back) ?>
  <div><h1>Επεξεργασία παραγγελίας <span class="num"<?= cp_attr($no, 'Παραγγελία') ?>><?= e($no) ?></span></h1>
    <div class="sub"><?= e($o['customer_name'] ?: '—') ?> · <span class="badge <?= $st === null ? '' : ($st === 'open' ? '' : 'info') ?>"><?= e($stLabel) ?></span>
      <?php if ($o['batch_code']): ?> · <?= e($o['batch_code']) ?> · τελάρο T<?= (int) $o['tote'] ?><?php endif; ?>
      <?php if (!empty($o['voucher'])): ?> · voucher <span class="mono"><?= e($o['voucher']) ?></span><?php endif; ?></div></div>
  <div class="grow"></div>
</div>
<div class="content oe">
  <?= partial('partials/flashes') ?>
  <?php $who = \App\Services\ExecPresence::forOrder((int) $o['findoc'], (int) \App\Core\Auth::id()); ?>
  <div class="xwho" data-oe-who data-findoc="<?= (int) $o['findoc'] ?>"<?= $who ? '' : ' hidden' ?>>👤 Την έχει ανοιχτή και <b><?= e(implode(', ', $who)) ?></b> σε άλλο τερματικό · συνεννοηθείτε ποιος θα την εκτελέσει</div>

  <?php if ($busy): ?><div class="oe-alert bad"><?= icon('alert', 16) ?> <span><?= e($busy) ?> <a href="/soft1#jobs">Οθόνη SoftOne</a></span></div><?php endif; ?>
  <?php if ($st === null): ?><div class="oe-alert"><?= icon('lock', 16) ?> <span>Η παραγγελία <?= $o['status'] === 'executed' ? 'έχει εκτελεστεί' : 'έκλεισε στο SoftOne' ?>· δεν αλλάζει πια από εδώ.</span></div><?php endif; ?>

  <?php if ($conflicts): ?>
    <section class="card oe-conflict">
      <div class="card-h"><?= icon('alert', 16) ?> Οι τιμές άλλαξαν ενώ επεξεργαζόσασταν <span class="muted">· δεν αποθηκεύτηκε τίποτα</span></div>
      <p class="oe-p">Κάποιος άλλος χρήστης ή ο συγχρονισμός με το SoftOne άλλαξε τα πεδία αυτά στο μεταξύ. Η φόρμα δείχνει τώρα τις <b>τρέχουσες</b> τιμές ως βάση και κρατά τις δικές σας· ελέγξτε τις και ξαναστείλτε.</p>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Πεδίο</th><th>Είχατε δει</th><th>Τώρα</th><th>Η δική σας</th></tr></thead>
        <tbody><?php foreach ($conflicts as $c): ?>
          <tr><td><b><?= e($c['label']) ?></b></td><td class="muted"><s><?= e($c['base'] !== '' ? $c['base'] : '—') ?></s></td><td><b><?= e($c['current'] !== '' ? $c['current'] : '—') ?></b></td><td><?= e($c['new'] !== '' ? $c['new'] : '—') ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    </section>
  <?php endif; ?>

  <?php if ($preview): ?>
    <section class="card oe-preview">
      <div class="card-h"><?= icon('eye', 16) ?> Τι θα αλλάξει <span class="muted"><?= count($preview) ?> αλλαγ<?= count($preview) === 1 ? 'ή' : 'ές' ?></span></div>
      <?php if (!empty($fromAi)): ?><p class="oe-p oe-ai-note"><?= icon('sparkles', 14) ?> Πρόταση του ελέγχου διεύθυνσης AI· ελέγξτε την πριν την επιβεβαιώσετε.</p><?php endif; ?>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Πεδίο</th><th>Τώρα</th><th></th><th>Νέα τιμή</th><th></th></tr></thead>
        <tbody><?php foreach ($preview as $i): [$label, $old, $new] = Edits::describe($i, $byMl); ?>
          <tr><td><b><?= e($label) ?></b></td><td class="muted oe-old"><?= nl2br(e($old)) ?></td><td class="muted">→</td><td class="oe-new"><b><?= nl2br(e($new)) ?></b></td>
            <td><?= $i['approval'] ? '<span class="badge warn">με έγκριση</span>' : '' ?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?php if ($reason !== ''): ?><p class="oe-p muted">Αιτία: <?= e($reason) ?></p><?php endif; ?>
      <form method="post" action="<?= e($self . $backQ) ?>" class="oe-confirm">
        <?= csrf_field() ?><?= $hidden($in ?? [], $reason) ?><input type="hidden" name="step" value="confirm">
        <button class="btn primary"><?= icon('check', 15) ?> <?= $approvalAll ? 'Αποστολή για έγκριση' : ($approvalSome ? 'Αποστολή για έγκριση (όλες μαζί)' : 'Αποθήκευση και ενημέρωση SoftOne') ?></button>
        <span class="muted"><?= $approvalSome ? 'Κάποια πεδία θέλουν έγκριση· η αλλαγή περνά στο SoftOne όταν εγκριθεί.' : 'Η αλλαγή στέλνεται τώρα στο SoftOne· αν δεν τη δεχτεί, η παραγγελία μένει όπως ήταν.' ?></span>
      </form>
    </section>
  <?php endif; ?>

  <form method="post" action="<?= e($self . $backQ) ?>" class="oe-form" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="step" value="preview">
    <?php if ($anyEdit && !$busy): ?>
      <div class="oe-actions oe-actions-top">
        <button class="btn primary"><?= icon('eye', 15) ?> Έλεγχος αλλαγών</button>
        <a class="btn ghost" href="<?= e($self . $backQ) ?>">Καθαρισμός</a>
        <span class="muted" data-oe-count>Καμία αλλαγή ακόμη</span>
      </div>
    <?php endif; ?>
    <?php foreach ($groups as $g => $fs): ?>
      <section class="card">
        <div class="card-h"><?= icon(match ($g) { 'Πελάτης' => 'user', 'Αποστολή' => 'truck', 'Πληρωμή' => 'euro', 'Σχόλια' => 'info', default => 'sliders' }, 16) ?> <?= e($g) ?></div>
        <div class="oe-grid">
        <?php foreach ($fs as $k => $f):
            $a = $acc[$k];
            $cur = Fields::value($f, $o);
            $val = $in !== null && array_key_exists($k, $in['f']) ? $in['f'][$k] : $cur;
            $base = $in === null || isset($conflictKeys[$k]) ? $cur : ($in['base'][$k] ?? $cur);
            $lock = $locked[$k] ?? null;
            $can = $a['can'] && !$lock && !$busy;
            $err = $errors[$k] ?? null;
            $dis = $can ? '' : ' disabled';
            $nm = 'f[' . e($k) . ']'; ?>
          <label class="oe-f<?= $f['type'] === 'textarea' ? ' wide' : '' ?><?= $err ? ' has-err' : '' ?><?= $val !== $base ? ' changed' : '' ?>">
            <span class="oe-l"><?= e($f['label']) ?>
              <?php if ($a['level'] === 'approve' && $can): ?><em class="badge warn">με έγκριση</em><?php endif; ?>
              <?php if (!$can): ?><em class="oe-lock" title="<?= e($lock ? 'Αλλαγή σε εξέλιξη: ' . Edits::STATUS[$lock['status']][1] : ($a['level'] === 'view' ? 'Μόνο προβολή' : (string) $a['why'])) ?>"><?= icon('lock', 12) ?> <?= e($lock ? Edits::STATUS[$lock['status']][1] : ($a['level'] === 'view' ? 'προβολή' : (string) $a['why'])) ?></em><?php endif; ?>
            </span>
            <?php if ($can): ?><input type="hidden" name="base[<?= e($k) ?>]" value="<?= e($base) ?>"><?php endif; ?>
            <?php if ($f['type'] === 'textarea'): ?>
              <textarea class="input" name="<?= $nm ?>" rows="3" maxlength="<?= (int) $f['max'] ?>"<?= $dis ?> data-oe-base="<?= e($base) ?>"><?= e($val) ?></textarea>
            <?php elseif ($f['type'] === 'carrier' || $f['type'] === 'select'): $opts = $f['type'] === 'carrier' ? $carriers : array_combine($f['options'], $f['options']); ?>
              <select class="input" name="<?= $nm ?>"<?= $dis ?> data-oe-base="<?= e($base) ?>">
                <?php if ($val === '' || !isset($opts[$val])): ?><option value="<?= e($val) ?>"><?= e($val !== '' ? $val : '—') ?></option><?php endif; ?>
                <?php foreach ($opts as $ov => $ol): ?><option value="<?= e((string) $ov) ?>"<?= (string) $ov === $val ? ' selected' : '' ?>><?= e((string) $ol) ?></option><?php endforeach; ?>
              </select>
            <?php elseif ($f['type'] === 'bool'): ?>
              <select class="input" name="<?= $nm ?>"<?= $dis ?> data-oe-base="<?= e($base) ?>"><option value="0"<?= $val !== '1' ? ' selected' : '' ?>>Όχι</option><option value="1"<?= $val === '1' ? ' selected' : '' ?>>Ναι</option></select>
            <?php else: $type = match ($f['type']) { 'email' => 'email', 'date' => 'date', 'phone' => 'tel', 'money', 'number' => 'text', default => 'text' }; ?>
              <input class="input<?= in_array($f['type'], ['money', 'number', 'zip', 'phone'], true) ? ' num' : '' ?>" type="<?= $type ?>" name="<?= $nm ?>" value="<?= e($val) ?>" maxlength="<?= (int) $f['max'] ?>"<?= $dis ?>
                <?= in_array($f['type'], ['money', 'number'], true) ? ' inputmode="decimal"' : ($f['type'] === 'zip' ? ' inputmode="numeric"' : '') ?> data-oe-base="<?= e($base) ?>">
            <?php endif; ?>
            <?php if ($err): ?><small class="oe-err"><?= e($err) ?></small><?php elseif ($val !== $base && $can): ?><small class="muted">ήταν: <?= e(Fields::show($f, $base)) ?></small><?php endif; ?>
          </label>
        <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>

    <?php if ($lineQ !== 'none' || $lineV !== 'none'):
        $canQ = $acc['line_qty']['can'] && !$busy; $canV = $acc['line_variant']['can'] && !$busy; ?>
      <section class="card">
        <div class="card-h"><?= icon('box', 16) ?> Είδη <span class="muted"><?= count($lines) ?> γραμμές</span>
          <?php if (!$canQ && !$canV): ?><span class="grow"></span><em class="oe-lock"><?= icon('lock', 12) ?> <?= e(($acc['line_qty']['why'] ?? null) ?: ($lineQ === 'view' && $lineV === 'view' ? 'μόνο προβολή' : 'κλειδωμένα')) ?></em><?php endif; ?>
          <?php if ($canQ && $acc['line_qty']['level'] === 'approve' || $canV && $acc['line_variant']['level'] === 'approve'): ?><span class="grow"></span><em class="badge warn">με έγκριση</em><?php endif; ?></div>
        <div class="tbl-wrap"><table class="tbl compact oe-lines">
          <thead><tr><th>Είδος</th><th>Χρώμα · μέγεθος</th><th class="r">Ποσότητα</th><th class="r">Μαζεύτηκαν</th></tr></thead>
          <tbody>
          <?php foreach ($lines as $l): $ml = (int) $l['mtrlines'];
              $qv = $in !== null && isset($in['q'][$ml]) ? $in['q'][$ml] : qty($l['qty_open']);
              $qb = $in === null || isset($conflictKeys['line_qty:' . $ml]) ? (string) (0 + (float) $l['qty_open']) : ($in['qbase'][$ml] ?? (string) (0 + (float) $l['qty_open']));
              $vv = $in !== null && isset($in['v'][$ml]) ? (int) $in['v'][$ml] : (int) $l['mtrl'];
              $vb = $in === null || isset($conflictKeys['line_variant:' . $ml]) ? (int) $l['mtrl'] : (int) ($in['vbase'][$ml] ?? $l['mtrl']);
              $lq = $locked['line_qty:' . $ml] ?? null; $lv = $locked['line_variant:' . $ml] ?? null;
              $vs = $variants[$ml] ?? [];
              $eq = $errors['line_qty:' . $ml] ?? null; $ev = $errors['line_variant:' . $ml] ?? null; ?>
            <tr class="<?= (float) str_replace(',', '.', (string) $qv) == 0.0 ? 'oe-removed' : '' ?>">
              <td><b<?= cp_attr($l['item_code'], 'SKU') ?>><?= e($l['item_code']) ?></b><br><small class="muted"><?= e((string) $l['item_name']) ?></small></td>
              <td>
                <?php if ($canV && !$lv && $vs && (float) $l['qty_picked'] == 0.0): ?>
                  <input type="hidden" name="vbase[<?= $ml ?>]" value="<?= $vb ?>">
                  <select class="input sm" name="v[<?= $ml ?>]" data-oe-base="<?= $vb ?>">
                    <option value="<?= (int) $l['mtrl'] ?>"<?= $vv === (int) $l['mtrl'] ? ' selected' : '' ?>><?= e(trim($l['color'] . ' · ' . $l['size'], ' ·') ?: $l['item_code']) ?> (τρέχον)</option>
                    <?php foreach ($vs as $v): ?><option value="<?= (int) $v['mtrl'] ?>"<?= $vv === (int) $v['mtrl'] ? ' selected' : '' ?>><?= e(trim($v['color'] . ' · ' . $v['size'], ' ·') ?: $v['item_code']) ?> — απόθεμα <?= qty($v['stock'] ?? 0) ?></option><?php endforeach; ?>
                  </select>
                <?php else: ?>
                  <?= e(trim($l['color'] . ' · ' . $l['size'], ' ·') ?: '—') ?>
                  <?php if ($lv): ?><em class="oe-lock"><?= icon('lock', 12) ?> <?= e(Edits::STATUS[$lv['status']][1]) ?></em><?php elseif ($canV && !$vs): ?><small class="muted">· δεν υπάρχουν άλλα μεγέθη/χρώματα</small><?php endif; ?>
                <?php endif; ?>
                <?php if ($ev): ?><small class="oe-err"><?= e($ev) ?></small><?php endif; ?>
              </td>
              <td class="r">
                <?php if ($canQ && !$lq): ?>
                  <input type="hidden" name="qbase[<?= $ml ?>]" value="<?= e($qb) ?>">
                  <span class="oe-qty"><input class="input sm num" name="q[<?= $ml ?>]" value="<?= e((string) $qv) ?>" inputmode="decimal" size="4" data-oe-base="<?= e(qty($qb)) ?>">
                  <button type="button" class="btn ghost sm" data-oe-zero title="Αφαίρεση της γραμμής (ποσότητα 0)"><?= icon('trash', 14) ?></button></span>
                <?php else: ?>
                  <b class="num"><?= qty($l['qty_open']) ?></b><?php if ($lq): ?> <em class="oe-lock"><?= icon('lock', 12) ?></em><?php endif; ?>
                <?php endif; ?>
                <?php if ($eq): ?><small class="oe-err"><?= e($eq) ?></small><?php endif; ?>
              </td>
              <td class="r num"><?= (float) $l['qty_picked'] > 0 ? qty($l['qty_picked']) : '—' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php if ($canQ || $canV): ?><p class="oe-p muted">Η ποσότητα μόνο μειώνεται· 0 αφαιρεί τη γραμμή. Μετά την αλλαγή το απόθεμα ξαναμοιράζεται (FIFO).</p><?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($anyEdit && !$busy): ?>
      <section class="card oe-submit">
        <label class="oe-f wide<?= isset($errors['_reason']) ? ' has-err' : '' ?>"><span class="oe-l">Αιτία <span class="muted">(γράφεται στο ιστορικό και στέλνεται στο SoftOne)</span></span>
          <input class="input" name="reason" maxlength="250" value="<?= e($reason) ?>" placeholder="π.χ. ο πελάτης άλλαξε διεύθυνση τηλεφωνικά">
          <?php if (isset($errors['_reason'])): ?><small class="oe-err"><?= e($errors['_reason']) ?></small><?php endif; ?></label>
        <div class="oe-actions">
          <button class="btn primary"><?= icon('eye', 15) ?> Έλεγχος αλλαγών</button>
          <a class="btn ghost" href="<?= e($self . $backQ) ?>">Καθαρισμός</a>
          <?php if ($needApproval): ?><span class="muted">Τα πεδία «με έγκριση» περνούν στο SoftOne όταν τα εγκρίνει υπεύθυνος.</span><?php endif; ?>
        </div>
      </section>
    <?php endif; ?>
  </form>

  <section class="card">
    <div class="card-h"><?= icon('activity', 16) ?> Ιστορικό αλλαγών <span class="muted"><?= count($history) ?></span></div>
    <?php if (!$history): ?><p class="oe-p muted">Καμία αλλαγή από την εφαρμογή ακόμη.</p>
    <?php else: ?><?= partial('@orderedit/_requests', ['rows' => $history, 'showOrder' => false, 'back' => $self . $backQ, 'byMl' => $byMl]) ?><?php endif; ?>
  </section>
</div>
<script>
// Πολλά τερματικά: ποιος άλλος έχει ανοιχτή την παραγγελία (εκτέλεση ή επεξεργασία) — παλμός κάθε 5″
(function () {
  var box = document.querySelector('[data-oe-who]'); if (!box || !window.fetch) return;
  var url = '/orders/' + box.dataset.findoc + '/presence', csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
  var send = function (body) { return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch', 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: body || '' }); };
  var tick = function () {
    if (document.hidden) return;
    send().then(function (r) { return r.json(); }).then(function (r) {
      var u = (r && r.users) || []; box.hidden = !u.length;
      if (u.length) { box.querySelector('b').textContent = u.join(', '); }
    }).catch(function () {});
  };
  tick(); setInterval(tick, 5000);
  document.addEventListener('visibilitychange', tick);
  window.addEventListener('pagehide', function () { if (navigator.sendBeacon) { var fd = new FormData(); fd.append('_csrf', csrf); fd.append('leave', '1'); navigator.sendBeacon(url, fd); } });
})();
// Αλλαγμένα πεδία: επισήμανση· κουμπί αφαίρεσης γραμμής
document.querySelectorAll('.oe-form [data-oe-base]').forEach(function (el) {
  var f = function () { var w = el.closest('.oe-f') || el.closest('tr'); if (w) { w.classList.toggle('changed', String(el.value).trim() !== String(el.dataset.oeBase)); } };
  el.addEventListener('input', f); el.addEventListener('change', f);
});
// Πλήθος αλλαγμένων πεδίων στο πάνω μέρος
(function () {
  var c = document.querySelector('[data-oe-count]'); if (!c) return;
  var upd = function () { var n = document.querySelectorAll('.oe-form .changed').length; c.textContent = n ? n + (n === 1 ? ' αλλαγή' : ' αλλαγές') + ' · ο έλεγχος δείχνει τι θα σταλεί' : 'Καμία αλλαγή ακόμη'; c.classList.toggle('muted', !n); };
  document.querySelector('.oe-form').addEventListener('input', function () { setTimeout(upd, 0); });
  document.querySelector('.oe-form').addEventListener('change', function () { setTimeout(upd, 0); });
  document.querySelector('.oe-form').addEventListener('click', function () { setTimeout(upd, 0); });
  upd();
})();
document.querySelectorAll('[data-oe-zero]').forEach(function (b) {
  b.addEventListener('click', function () { var i = b.parentNode.querySelector('input'); i.value = i.value === '0' ? i.dataset.oeBase : '0'; i.dispatchEvent(new Event('input')); b.closest('tr').classList.toggle('oe-removed', i.value === '0'); });
});
</script>
