<?php
use App\Services\ItemFields as IF_;

$F = IF_::FIELDS;
$M = IF_::MODULES;
$cfg = $itemFields;
$canRoles = can('roles.manage');
$moneyOn = array_filter($money['roles'], static fn($r) => $r['on']);
$ovN = count(array_filter($money['users'], static fn($u) => $u['ov'] !== '' && !$u['all']));
$ic = ['image' => 'eye', 'name' => 'orders', 'sku' => 'id', 'barcode' => 'scan', 'model' => 'columns', 'color' => 'sliders', 'size' => 'box', 'bin' => 'pin', 'price' => 'zap'];
?>
<div class="set-pane" id="pane-items">
  <h2>Εμφάνιση ειδών</h2>
  <p class="lead">Ποια στοιχεία κάθε είδους φαίνονται σε κάθε σελίδα, για όλους τους χρήστες της εταιρείας. Τα <b>ποσά</b> (τιμές, αξίες, αντικαταβολές) φαίνονται επιπλέον μόνο σε όσους ρόλους ή χρήστες επιλέξετε παρακάτω.</p>

  <section class="card if-card">
    <input type="hidden" name="if_present" value="1">
    <div class="card-h"><span class="h-ic"><?= icon('columns', 16) ?></span><div class="h-t"><b>Στοιχεία ανά σελίδα</b><small>Κλικ σε κελί για εμφάνιση / απόκρυψη · κλικ στον τίτλο για όλη τη γραμμή ή στήλη</small></div>
      <div class="if-pre">
        <button type="button" class="btn sm" data-if-pre="all">Όλα</button>
        <button type="button" class="btn sm" data-if-pre="min" title="Κωδικός, χρώμα, μέγεθος, θέση">Ελάχιστα</button>
      </div></div>
    <div class="if-wrap">
      <table class="if-mx" data-if-mx>
        <thead><tr><th></th>
          <?php foreach ($M as $mk => [$ml, $md]): ?>
            <th><button type="button" class="if-col" data-if-col="<?= $mk ?>" title="Όλα / κανένα σε «<?= e($ml) ?>»"><b><?= e($ml) ?></b><small><?= e($md) ?></small></button></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($F as $fk => $fl): ?>
          <tr data-if-row="<?= $fk ?>">
            <th><button type="button" class="if-row" data-if-rowbtn="<?= $fk ?>" title="Όλες οι σελίδες"><?= icon($ic[$fk], 14) ?><?= e($fl) ?><?php if ($fk === 'price'): ?> <i class="if-money" title="Μόνο για όσους βλέπουν ποσά"><?= icon('lock', 11) ?></i><?php endif; ?></button></th>
            <?php foreach ($M as $mk => [, , $avail]): ?>
              <td><?php if (in_array($fk, $avail, true)): ?>
                <label class="if-cell" title="<?= e($fl) ?> · <?= e($M[$mk][0]) ?>"><input type="checkbox" name="if[<?= $mk ?>][]" value="<?= $fk ?>" data-m="<?= $mk ?>" data-f="<?= $fk ?>" <?= in_array($fk, $cfg['matrix'][$mk], true) ? 'checked' : '' ?>><span><?= icon('check', 13) ?></span></label>
              <?php else: ?><span class="if-na" title="Δεν υπάρχει σε αυτή τη σελίδα">—</span><?php endif; ?></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="if-foot">
      <span class="if-warn" data-if-warn hidden><?= icon('alert', 14) ?> <span></span></span>
      <span class="muted">Περιγραφή ή κωδικός μένει πάντα ορατό σε κάθε σελίδα. Το barcode σκανάρεται κανονικά και όταν δεν φαίνεται.
        Η εκτύπωση <b>λίστας picking</b> έχει δικές της στήλες: <a href="#picklist" data-pane="exec">Εκτέλεση → Picking list</a>.</span>
    </div>
  </section>

  <div class="if-two">
    <section class="card">
      <div class="card-h"><span class="h-ic"><?= icon('eye', 16) ?></span><div class="h-t"><b>Προεπισκόπηση</b><small>Μια γραμμή είδους όπως θα φαίνεται</small></div>
        <select class="input sm if-pvsel" data-if-pv-mod aria-label="Σελίδα"><?php foreach ($M as $mk => [$ml]): ?><option value="<?= $mk ?>"><?= e($ml) ?></option><?php endforeach; ?></select></div>
      <div class="if-pv" data-if-pv>
        <span class="if-pv-img" data-pf="image"><?= icon('box', 22) ?></span>
        <div class="if-pv-main">
          <b data-pf="name">Φόρεμα midi λινό</b>
          <small><span data-pf="color">Μαύρο</span><span data-pf="size">M</span></small>
          <span class="if-pv-ids"><span class="sku-t" data-pf="sku">SKU 2401-BLK-M</span><span class="mono" data-pf="barcode">5201234567890</span><span class="mono" data-pf="model">Μοντ. 2401</span></span>
        </div>
        <span class="if-pv-bin mono" data-pf="bin"><?= icon('pin', 12) ?>A-12-3</span>
        <span class="if-pv-price num" data-pf="price">49,90 €</span>
        <span class="if-pv-q num">×1</span>
      </div>
      <div class="if-imgs">
        <?php foreach (IF_::IMG_MODULES as $mk): ?>
          <div class="if-img"><span>Μέγεθος εικόνας · <b><?= e($M[$mk][0]) ?></b></span>
            <div class="seg sm"><?php foreach (IF_::IMG_SIZES as $sk => $sl): ?><label><input type="radio" name="if_img[<?= $mk ?>]" value="<?= $sk ?>" <?= $cfg['img'][$mk] === $sk ? 'checked' : '' ?>> <?= e($sl) ?></label><?php endforeach; ?></div></div>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="card if-moneycard" id="money">
      <div class="card-h"><span class="h-ic"><?= icon('lock', 16) ?></span><div class="h-t"><b>Ποιοι βλέπουν ποσά</b><small>Τιμές, αξίες, σύνολα και αντικαταβολές σε όλες τις σελίδες</small></div></div>
      <?php if (!$canRoles): ?>
        <p class="ac-note ac-pad" style="padding-top:12px">Μόνο όποιος διαχειρίζεται ρόλους μπορεί να το αλλάξει. Βλέπουν ποσά: <b><?= e(implode(', ', array_column($moneyOn, 'label'))) ?: '—' ?></b>.</p>
      <?php else: ?>
        <input type="hidden" name="money_present" value="1">
        <div class="if-roles">
          <?php foreach ($money['roles'] as $rc => $r): ?>
            <label class="if-role <?= $r['all'] ? 'lock' : '' ?>" title="<?= $r['all'] ? 'Ο διαχειριστής βλέπει πάντα τα πάντα' : '' ?>">
              <input type="checkbox" name="money_roles[]" value="<?= e($rc) ?>" <?= $r['on'] ? 'checked' : '' ?> <?= $r['all'] ? 'disabled' : '' ?> data-money-role="<?= e($rc) ?>">
              <span><?= icon('check', 12) ?></span><?= e($r['label']) ?></label>
          <?php endforeach; ?>
        </div>
        <details class="if-users" <?= $ovN ? 'open' : '' ?>>
          <summary><?= icon('users', 14) ?> Εξαιρέσεις χρηστών <i data-money-ovn><?= $ovN ?: '' ?></i><small>για κάποιον που πρέπει να βλέπει (ή όχι) διαφορετικά από τον ρόλο του</small></summary>
          <div class="if-ulist">
            <?php foreach ($money['users'] as $u): ?>
              <div class="if-u <?= $u['active'] ? '' : 'off' ?>" data-money-user data-role="<?= e($u['role']) ?>">
                <span class="avatar us-av" style="--h:<?= crc32((string) $u['username']) % 360 ?>"><?= e(mb_strtoupper(mb_substr((string) $u['name'], 0, 1))) ?></span>
                <span class="if-u-n"><b><?= e($u['name']) ?></b><small><?= e(\App\Core\Auth::roleLabel($u['role'])) ?><?= $u['active'] ? '' : ' · ανενεργός' ?></small></span>
                <?php if ($u['all']): ?><span class="badge ok">Πάντα</span>
                <?php else: ?>
                  <select class="input sm" name="money_users[<?= (int) $u['id'] ?>]" data-money-ov>
                    <option value="" <?= $u['ov'] === '' ? 'selected' : '' ?> data-def>Όπως ο ρόλος</option>
                    <option value="1" <?= $u['ov'] === '1' ? 'selected' : '' ?>>Βλέπει</option>
                    <option value="0" <?= $u['ov'] === '0' ? 'selected' : '' ?>>Δεν βλέπει</option>
                  </select>
                  <span class="if-eff" data-money-eff></span>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </details>
        <p class="ac-note ac-pad">Ίδια ρύθμιση με το δικαίωμα «Προβολή ποσών» στους <a href="/roles">Ρόλους</a> και στους <a href="/users">Χρήστες</a>. Οι εκτυπώσεις δελτίων και ετικετών για τον πελάτη / μεταφορέα δεν επηρεάζονται.</p>
      <?php endif; ?>
    </section>
  </div>
</div>
<script>
(function () {
  var mx = document.querySelector('[data-if-mx]'); if (!mx) { return; }
  var boxes = function (sel) { return Array.prototype.slice.call(mx.querySelectorAll(sel)); };
  var fire = function (b) { b.dispatchEvent(new Event('change', { bubbles: true })); };
  var warn = document.querySelector('[data-if-warn]');
  function guard(mod) {
    var n = mx.querySelector('input[data-m="' + mod + '"][data-f="name"]'), s = mx.querySelector('input[data-m="' + mod + '"][data-f="sku"]');
    if ((!n || !n.checked) && (!s || !s.checked)) {
      var x = n || s; x.checked = true; fire(x);
      warn.hidden = false; warn.querySelector('span').textContent = 'Σε κάθε σελίδα μένει ορατή η περιγραφή ή ο κωδικός.';
      clearTimeout(guard.t); guard.t = setTimeout(function () { warn.hidden = true; }, 3500);
    }
  }
  function setAll(list, on) { list.forEach(function (b) { if (b.checked !== on) { b.checked = on; fire(b); } }); }
  mx.addEventListener('change', function (e) { if (e.target.dataset.m) { guard(e.target.dataset.m); pv(); } });
  mx.addEventListener('click', function (e) {
    var c = e.target.closest('[data-if-col]'), r = e.target.closest('[data-if-rowbtn]'), list;
    if (c) { list = boxes('input[data-m="' + c.dataset.ifCol + '"]'); }
    else if (r) { list = boxes('input[data-f="' + r.dataset.ifRowbtn + '"]'); }
    if (!list) { return; }
    setAll(list, !list.every(function (b) { return b.checked; }));
    boxes('input').map(function (b) { return b.dataset.m; }).filter(function (m, i, a) { return a.indexOf(m) === i; }).forEach(guard);
    pv();
  });
  document.querySelectorAll('[data-if-pre]').forEach(function (b) {
    b.addEventListener('click', function () {
      var min = ['sku', 'color', 'size', 'bin'];
      boxes('input').forEach(function (x) { var on = b.dataset.ifPre === 'all' || min.indexOf(x.dataset.f) >= 0; if (x.checked !== on) { x.checked = on; fire(x); } });
      pv();
    });
  });
  // Προεπισκόπηση
  var sel = document.querySelector('[data-if-pv-mod]'), box = document.querySelector('[data-if-pv]');
  function pv() {
    var mod = sel.value;
    box.querySelectorAll('[data-pf]').forEach(function (el) {
      var cb = mx.querySelector('input[data-m="' + mod + '"][data-f="' + el.dataset.pf + '"]');
      el.hidden = !cb || !cb.checked;
    });
    var sz = document.querySelector('input[name="if_img[' + mod + ']"]:checked');
    box.dataset.img = sz ? sz.value : 'm';
  }
  sel.addEventListener('change', pv);
  document.addEventListener('change', function (e) { if (e.target.name && e.target.name.indexOf('if_img[') === 0) { sel.value = e.target.name.slice(7, -1); pv(); } });
  pv();
  // Ποσά: πραγματική κατάσταση κάθε χρήστη
  function eff() {
    var on = {}, n = 0;
    document.querySelectorAll('[data-money-role]').forEach(function (r) { on[r.dataset.moneyRole] = r.checked; });
    document.querySelectorAll('[data-money-user]').forEach(function (u) {
      var s = u.querySelector('[data-money-ov]'), out = u.querySelector('[data-money-eff]'); if (!s) { return; }
      var v = s.value === '' ? !!on[u.dataset.role] : s.value === '1';
      if (s.value !== '') { n++; }
      out.textContent = v ? 'βλέπει' : 'δεν βλέπει'; out.className = 'if-eff ' + (v ? 'ok' : 'no');
    });
    var c = document.querySelector('[data-money-ovn]'); if (c) { c.textContent = n || ''; }
  }
  document.addEventListener('change', function (e) { if (e.target.closest('.if-moneycard')) { eff(); } });
  eff();
})();
</script>
