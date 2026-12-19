<?php
use App\Services\ItemFields as IF_;

$F = IF_::FIELDS;
$M = IF_::MODULES;
$cfg = $itemFields;
$canRoles = can('roles.manage');
$ic = ['image' => 'eye', 'name' => 'orders', 'sku' => 'id', 'barcode' => 'scan', 'model' => 'columns', 'color' => 'sliders', 'size' => 'box', 'bin' => 'pin', 'price' => 'zap'];
$short = ['picking' => 'Picking', 'execute' => 'Εκτέλ.', 'orders' => 'Παραγγ.', 'stock' => 'Απόθ.', 'dashboard' => 'Dash.', 'slips' => 'Δελτία'];
$mic = ['picking' => 'scan', 'execute' => 'play', 'orders' => 'orders', 'stock' => 'box', 'dashboard' => 'home', 'slips' => 'printer'];
$byRole = [];
foreach ($money['users'] as $u) {
    $byRole[$u['role']] = ($byRole[$u['role']] ?? 0) + 1;
}
$nUsers = count(array_filter($money['users'], static fn($u) => !$u['all']));
?>
<div class="set-pane" id="pane-items">
  <h2>Εμφάνιση ειδών</h2>
  <p class="lead">Τι φαίνεται από κάθε είδος σε κάθε σελίδα, για όλους τους χρήστες της εταιρείας, και ποιοι βλέπουν <b>ποσά</b> (τιμές, αξίες, αντικαταβολές).</p>

  <div class="if-sum" data-if-sum>
    <a href="#if-fields" class="if-s"><span class="if-s-ic"><?= icon('columns', 16) ?></span><span><small>Στοιχεία ειδών</small><b data-sum-fields>—</b></span></a>
    <a href="#money" class="if-s"><span class="if-s-ic warn"><?= icon('lock', 16) ?></span><span><small>Βλέπουν ποσά</small><b data-sum-money>—</b></span></a>
    <a href="#if-fields" class="if-s" data-sum-imgs-go><span class="if-s-ic"><?= icon('eye', 16) ?></span><span><small>Εικόνες</small><b data-sum-imgs>—</b></span></a>
  </div>

  <!-- Στοιχεία ανά σελίδα -->
  <section class="card if-card" id="if-fields">
    <input type="hidden" name="if_present" value="1">
    <div class="card-h"><span class="h-ic"><?= icon('columns', 16) ?></span><div class="h-t"><b>Στοιχεία ανά σελίδα</b><small>Κλικ σε κελί · κλικ σε τίτλο για όλη τη γραμμή ή στήλη</small></div>
      <div class="if-pre" role="group" aria-label="Γρήγορες επιλογές">
        <button type="button" data-if-pre="all" title="Όλα τα στοιχεία σε όλες τις σελίδες">Όλα</button>
        <button type="button" data-if-pre="min" title="Κωδικός, χρώμα, μέγεθος, θέση">Ελάχιστα</button>
        <button type="button" data-if-pre="saved" title="Όπως είναι αποθηκευμένα" hidden><?= icon('undo', 13) ?> Αρχικά</button>
      </div></div>
    <div class="if-wrap">
      <table class="if-mx" data-if-mx>
        <colgroup><col class="if-c0"><?php foreach ($M as $mk => $_): ?><col data-col="<?= $mk ?>"><?php endforeach; ?></colgroup>
        <thead><tr><th class="if-corner"><span>Στοιχείο</span><span>Σελίδα →</span></th>
          <?php foreach ($M as $mk => [$ml, $md, $avail]): ?>
            <th data-c="<?= $mk ?>"><button type="button" class="if-col" data-if-col="<?= $mk ?>" title="<?= e($ml . ' · ' . $md) ?> — κλικ για όλα / κανένα">
              <span class="if-col-ic"><?= icon($mic[$mk], 15) ?></span><b class="l"><?= e($ml) ?></b><b class="s"><?= e($short[$mk]) ?></b><i class="num" data-if-n="<?= $mk ?>"><?= count($cfg['matrix'][$mk]) ?>/<?= count($avail) ?></i></button></th>
          <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($F as $fk => $fl): ?>
          <tr data-if-row="<?= $fk ?>">
            <th><button type="button" class="if-row" data-if-rowbtn="<?= $fk ?>" title="Σε όλες τις σελίδες"><span class="if-row-ic"><?= icon($ic[$fk], 13) ?></span><span class="if-row-l"><?= e($fl) ?></span><?php if ($fk === 'price'): ?><i class="if-money" title="Μόνο για όσους βλέπουν ποσά (εκτός δελτίων)"><?= icon('lock', 11) ?></i><?php endif; ?></button></th>
            <?php foreach ($M as $mk => [, , $avail]): ?>
              <td data-c="<?= $mk ?>"><?php if (in_array($fk, $avail, true)): ?>
                <label class="if-cell" title="<?= e($fl) ?> · <?= e($M[$mk][0]) ?>"><input type="checkbox" name="if[<?= $mk ?>][]" value="<?= $fk ?>" data-m="<?= $mk ?>" data-f="<?= $fk ?>" <?= in_array($fk, $cfg['matrix'][$mk], true) ? 'checked' : '' ?>><span><?= icon('check', 13) ?></span></label>
              <?php else: ?><span class="if-na" title="Δεν υπάρχει σε αυτή τη σελίδα"></span><?php endif; ?></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="if-warn" data-if-warn hidden><?= icon('alert', 14) ?> <span></span></div>

    <!-- Προεπισκόπηση της σελίδας που επιλέγετε -->
    <div class="if-pvbox">
      <div class="if-pvh">
        <b><?= icon('eye', 14) ?> Προεπισκόπηση</b>
        <div class="if-tabs" role="tablist" data-if-pvtabs>
          <?php foreach ($M as $mk => [$ml]): ?><button type="button" role="tab" data-pv="<?= $mk ?>" class="<?= $mk === 'picking' ? 'on' : '' ?>"><?= e($ml) ?></button><?php endforeach; ?>
        </div>
      </div>
      <div class="if-pv" data-if-pv>
        <span class="if-pv-img" data-pf="image"><?= icon('box', 22) ?></span>
        <div class="if-pv-main">
          <b><span data-pf="name">Φόρεμα midi λινό</span><span class="if-pv-alt mono">2401-BLK-M</span></b>
          <small class="if-pv-var"><span data-pf="color">Μαύρο</span><span data-pf="size">M</span></small>
          <span class="if-pv-ids"><span class="sku-t" data-pf="sku">SKU 2401-BLK-M</span><span class="mono" data-pf="barcode">EAN 5201234567890</span><span class="mono" data-pf="model">Μοντ. 2401</span></span>
        </div>
        <span class="if-pv-bin mono" data-pf="bin"><?= icon('pin', 12) ?>A-12-3</span>
        <span class="if-pv-end"><b class="num">×1</b><span class="num" data-pf="price">49,90 €</span></span>
      </div>
      <?php foreach (IF_::IMG_MODULES as $mk): ?>
        <div class="if-img" data-img-for="<?= $mk ?>" <?= $mk === 'picking' ? '' : 'hidden' ?>>
          <span>Μέγεθος εικόνας στο <b><?= e($M[$mk][0]) ?></b></span>
          <div class="seg sm"><?php foreach (IF_::IMG_SIZES as $sk => $sl): ?><label><input type="radio" name="if_img[<?= $mk ?>]" value="<?= $sk ?>" <?= $cfg['img'][$mk] === $sk ? 'checked' : '' ?>> <?= e($sl) ?></label><?php endforeach; ?></div>
        </div>
      <?php endforeach; ?>
    </div>

    <ul class="if-notes">
      <li><?= icon('info', 13) ?><span>Σε κάθε σελίδα μένει πάντα ορατή η περιγραφή ή ο κωδικός· αν κρύψετε την περιγραφή, τίτλος γίνεται ο κωδικός.</span></li>
      <li><?= icon('scan', 13) ?><span>Το barcode σκανάρεται κανονικά και όταν δεν φαίνεται.</span></li>
      <li><?= icon('printer', 13) ?><span>Η εκτύπωση λίστας picking έχει δικές της στήλες: <a href="#picklist" data-pane="exec">Εκτέλεση → Picking list</a>.</span></li>
    </ul>
  </section>

  <!-- Ποσά -->
  <section class="card if-moneycard" id="money">
    <div class="card-h"><span class="h-ic"><?= icon('lock', 16) ?></span><div class="h-t"><b>Ποιοι βλέπουν ποσά</b><small>Τιμές, αξίες, σύνολα και αντικαταβολές σε όλες τις σελίδες</small></div></div>
    <?php if (!$canRoles): ?>
      <p class="if-ro"><?= icon('lock', 14) ?><span>Μόνο όποιος διαχειρίζεται ρόλους μπορεί να το αλλάξει. Βλέπουν ποσά: <b><?= e(implode(', ', array_column(array_filter($money['roles'], static fn($r) => $r['on']), 'label'))) ?: '—' ?></b>.</span></p>
    <?php else: ?>
      <input type="hidden" name="money_present" value="1">
      <div class="if-sub"><b>Ανά ρόλο</b></div>
      <div class="if-roles">
        <?php foreach ($money['roles'] as $rc => $r): $nu = $byRole[$rc] ?? 0; ?>
          <label class="if-role <?= $r['all'] ? 'lock' : '' ?>">
            <span class="if-role-t"><b><?= e($r['label']) ?></b><small><?= $nu ?> χρήστ<?= $nu === 1 ? 'ης' : 'ες' ?></small></span>
            <?php if ($r['all']): ?><span class="badge ok" title="Ο διαχειριστής βλέπει πάντα τα πάντα"><?= icon('lock', 11) ?> Πάντα</span>
            <?php else: ?><input type="checkbox" class="if-sw" name="money_roles[]" value="<?= e($rc) ?>" <?= $r['on'] ? 'checked' : '' ?> data-money-role="<?= e($rc) ?>" aria-label="Ο ρόλος <?= e($r['label']) ?> βλέπει ποσά"><?php endif; ?>
          </label>
        <?php endforeach; ?>
      </div>

      <div class="if-sub"><b>Εξαιρέσεις χρηστών</b><small>για κάποιον που πρέπει να βλέπει (ή όχι) διαφορετικά από τον ρόλο του</small>
        <?php if ($nUsers > 6): ?><label class="if-usearch"><?= icon('search', 13) ?><input type="search" placeholder="Αναζήτηση χρήστη…" data-money-q aria-label="Αναζήτηση χρήστη"></label><?php endif; ?>
        <button type="button" class="chip" data-money-onlyov>Μόνο εξαιρέσεις <i data-money-ovn></i></button></div>
      <div class="if-ulist" data-money-list>
        <?php foreach ($money['users'] as $u): $uid = (int) $u['id']; ?>
          <div class="if-u <?= $u['active'] ? '' : 'off' ?> <?= $u['all'] ? 'all' : '' ?>" data-money-user data-role="<?= e($u['role']) ?>" data-q="<?= e(mb_strtolower($u['name'] . ' ' . $u['username'])) ?>">
            <span class="avatar us-av" style="--h:<?= crc32((string) $u['username']) % 360 ?>"><?= e(mb_strtoupper(mb_substr((string) $u['name'], 0, 1))) ?></span>
            <span class="if-u-n"><b><?= e($u['name']) ?></b><small><?= e(\App\Core\Auth::roleLabel($u['role'])) ?><?= $u['active'] ? '' : ' · ανενεργός' ?></small></span>
            <?php if ($u['all']): ?><span class="if-eff ok"><?= icon('check', 12) ?> Βλέπει πάντα</span>
            <?php else: ?>
              <div class="if-tri" role="radiogroup" aria-label="Ποσά για <?= e($u['name']) ?>">
                <label title="Όπως ορίζει ο ρόλος"><input type="radio" name="money_users[<?= $uid ?>]" value="" <?= $u['ov'] === '' ? 'checked' : '' ?>><span>Ρόλος</span></label>
                <label title="Βλέπει ποσά"><input type="radio" name="money_users[<?= $uid ?>]" value="1" <?= $u['ov'] === '1' ? 'checked' : '' ?>><span>Ναι</span></label>
                <label title="Δεν βλέπει ποσά"><input type="radio" name="money_users[<?= $uid ?>]" value="0" <?= $u['ov'] === '0' ? 'checked' : '' ?>><span>Όχι</span></label>
              </div>
              <span class="if-eff" data-money-eff></span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
        <div class="if-uempty" data-money-empty hidden>Κανένας χρήστης δεν ταιριάζει.</div>
      </div>
      <p class="if-foot-note"><?= icon('info', 13) ?><span>Ίδια ρύθμιση με το δικαίωμα «Προβολή ποσών» στους <a href="/roles">Ρόλους</a> και στους <a href="/users">Χρήστες</a>. Δελτία και ετικέτες για πελάτη / μεταφορέα δεν επηρεάζονται.</span></p>
    <?php endif; ?>
  </section>
</div>
<script>
(function () {
  var mx = document.querySelector('[data-if-mx]'); if (!mx) { return; }
  var arr = function (l) { return Array.prototype.slice.call(l); };
  var boxes = function (sel) { return arr(mx.querySelectorAll(sel)); };
  var fire = function (b) { b.dispatchEvent(new Event('change', { bubbles: true })); };
  var mods = arr(mx.querySelectorAll('[data-if-col]')).map(function (b) { return b.dataset.ifCol; });
  var labels = {}; arr(mx.querySelectorAll('[data-if-col]')).forEach(function (b) { labels[b.dataset.ifCol] = b.querySelector('b.l').textContent; });
  var saved = boxes('input').map(function (b) { return b.checked; });
  var warn = document.querySelector('[data-if-warn]'), cur = 'picking';

  function guard(mod) {
    var n = mx.querySelector('input[data-m="' + mod + '"][data-f="name"]'), s = mx.querySelector('input[data-m="' + mod + '"][data-f="sku"]');
    if ((!n || !n.checked) && (!s || !s.checked)) {
      var x = n || s; x.checked = true; fire(x);
      warn.hidden = false; warn.querySelector('span').textContent = '«' + labels[mod] + '»: μένει ορατή η ' + (n ? 'περιγραφή' : 'κωδικός') + ', ώστε να αναγνωρίζεται το είδος.';
      clearTimeout(guard.t); guard.t = setTimeout(function () { warn.hidden = true; }, 4000);
    }
  }
  function setAll(list, on) { list.forEach(function (b) { if (b.checked !== on) { b.checked = on; fire(b); } }); }
  function refresh() {
    var hidden = 0, pages = 0;
    mods.forEach(function (m) {
      var all = boxes('input[data-m="' + m + '"]'), on = all.filter(function (b) { return b.checked; }).length;
      var el = mx.querySelector('[data-if-n="' + m + '"]'); el.textContent = on + '/' + all.length; el.classList.toggle('part', on < all.length);
      hidden += all.length - on; if (on < all.length) { pages++; }
    });
    boxes('input').forEach(function (b, i) { b.closest('td').classList.toggle('if-chg', b.checked !== saved[i]); });
    var dirty = boxes('input').some(function (b, i) { return b.checked !== saved[i]; });
    document.querySelector('[data-if-pre="saved"]').hidden = !dirty;
    document.querySelector('[data-sum-fields]').textContent = hidden ? hidden + ' κρυμμένα σε ' + pages + (pages === 1 ? ' σελίδα' : ' σελίδες') : 'Όλα ορατά';
    var imgs = arr(document.querySelectorAll('[data-img-for]')).map(function (d) { var r = d.querySelector('input:checked'); return labels[d.dataset.imgFor] + ' ' + (r ? r.parentNode.textContent.trim().toLowerCase() : ''); });
    document.querySelector('[data-sum-imgs]').textContent = imgs.join(' · ');
    pv();
  }
  mx.addEventListener('change', function (e) { if (e.target.dataset.m) { guard(e.target.dataset.m); refresh(); } });
  mx.addEventListener('click', function (e) {
    var c = e.target.closest('[data-if-col]'), r = e.target.closest('[data-if-rowbtn]'), list;
    if (c) { list = boxes('input[data-m="' + c.dataset.ifCol + '"]'); show(c.dataset.ifCol); }
    else if (r) { list = boxes('input[data-f="' + r.dataset.ifRowbtn + '"]'); }
    if (!list) { return; }
    setAll(list, !list.every(function (b) { return b.checked; }));
    mods.forEach(guard); refresh();
  });
  // Επισήμανση στήλης στο πέρασμα του ποντικιού
  mx.addEventListener('mouseover', function (e) { var t = e.target.closest('[data-c]'); mx.dataset.hl = t ? t.dataset.c : ''; hl(); });
  mx.addEventListener('mouseleave', function () { mx.dataset.hl = ''; hl(); });
  function hl() { arr(mx.querySelectorAll('[data-c]')).forEach(function (x) { x.classList.toggle('hl', x.dataset.c === mx.dataset.hl); x.classList.toggle('pvc', x.dataset.c === cur); }); }
  document.querySelectorAll('[data-if-pre]').forEach(function (b) {
    b.addEventListener('click', function () {
      var p = b.dataset.ifPre, min = ['sku', 'color', 'size', 'bin'];
      boxes('input').forEach(function (x, i) { var on = p === 'all' ? true : p === 'saved' ? saved[i] : min.indexOf(x.dataset.f) >= 0; if (x.checked !== on) { x.checked = on; fire(x); } });
      refresh();
    });
  });
  // Προεπισκόπηση
  var box = document.querySelector('[data-if-pv]'), tabs = document.querySelector('[data-if-pvtabs]');
  function show(m) { cur = m; arr(tabs.children).forEach(function (t) { t.classList.toggle('on', t.dataset.pv === m); }); pv(); hl(); }
  function pv() {
    var on = function (f) { var cb = mx.querySelector('input[data-m="' + cur + '"][data-f="' + f + '"]'); return !!(cb && cb.checked); };
    box.querySelectorAll('[data-pf]').forEach(function (el) { el.hidden = !on(el.dataset.pf); });
    box.querySelector('.if-pv-alt').hidden = on('name');
    arr(document.querySelectorAll('[data-img-for]')).forEach(function (d) { d.hidden = d.dataset.imgFor !== cur; });
    var sz = document.querySelector('input[name="if_img[' + cur + ']"]:checked');
    box.dataset.img = sz ? sz.value : 'm';
  }
  tabs.addEventListener('click', function (e) { var t = e.target.closest('[data-pv]'); if (t) { show(t.dataset.pv); } });
  document.addEventListener('change', function (e) { if (e.target.name && e.target.name.indexOf('if_img[') === 0) { refresh(); } });
  document.querySelector('[data-sum-imgs-go]').addEventListener('click', function () { show('picking'); });
  refresh(); hl();

  // Ποσά: πραγματική κατάσταση κάθε χρήστη, σύνοψη, αναζήτηση
  var list = document.querySelector('[data-money-list]'), onlyOv = false, q = '';
  function eff() {
    var on = {}, roles = arr(document.querySelectorAll('[data-money-role]')), n = 0;
    roles.forEach(function (r) { on[r.dataset.moneyRole] = r.checked; });
    var nOn = roles.filter(function (r) { return r.checked; }).length + document.querySelectorAll('.if-role.lock').length;
    arr(document.querySelectorAll('[data-money-user]')).forEach(function (u) {
      var r = u.querySelector('input[type=radio]:checked'), out = u.querySelector('[data-money-eff]');
      var isOv = !!(r && r.value !== '');
      if (r) {
        var v = r.value === '' ? !!on[u.dataset.role] : r.value === '1';
        if (isOv) { n++; }
        out.textContent = v ? 'βλέπει' : 'δεν βλέπει'; out.className = 'if-eff ' + (v ? 'ok' : 'no');
      }
      u.classList.toggle('ov', isOv);
      u.hidden = (onlyOv && !isOv) || (q !== '' && u.dataset.q.indexOf(q) < 0);
    });
    var c = document.querySelector('[data-money-ovn]'); if (c) { c.textContent = n || ''; }
    var em = document.querySelector('[data-money-empty]'); if (em) { em.hidden = arr(list.querySelectorAll('[data-money-user]')).some(function (u) { return !u.hidden; }); }
    var allR = document.querySelectorAll('.if-role').length;
    var s = document.querySelector('[data-sum-money]');
    if (s && allR) { s.textContent = nOn + ' από ' + allR + ' ρόλους' + (n ? ' · ' + n + (n === 1 ? ' εξαίρεση' : ' εξαιρέσεις') : ''); }
  }
  if (list) {
    document.querySelector('.if-moneycard').addEventListener('change', eff);
    var ob = document.querySelector('[data-money-onlyov]'); ob.addEventListener('click', function () { onlyOv = !onlyOv; ob.classList.toggle('on', onlyOv); eff(); });
    var qi = document.querySelector('[data-money-q]'); if (qi) { qi.addEventListener('input', function () { q = qi.value.trim().toLowerCase(); eff(); }); }
    eff();
  } else {
    var s0 = document.querySelector('[data-sum-money]'); if (s0) { s0.textContent = 'Δείτε παρακάτω'; }
  }
})();
</script>
