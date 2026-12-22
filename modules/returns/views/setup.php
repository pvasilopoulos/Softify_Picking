<?php
/**
 * Ρυθμίσεις επιστροφών: γενικά, λόγοι, τρόποι επιστροφής χρημάτων, αντιστοίχιση πληρωμών, gift cards, πάροχοι API, SoftOne.
 * @var array $cfg @var array $rcfg @var array $raw
 */
use Modules\Returns\Payments;
use Modules\Returns\Refunds;

$tabs = ['general' => ['sliders', 'Γενικά'], 'methods' => ['wallet', 'Τρόποι επιστροφής'], 'providers' => ['card', 'Πάροχοι πληρωμών'], 'erp' => ['database', 'SoftOne']];
$n2 = static fn($v) => e(number_format((float) $v, 2, ',', ''));
$kinds = ['instant' => 'Άμεσα', 'giftcard' => 'Gift card', 'transfer' => 'Μεταφορά', 'api' => 'API παρόχου'];
$rawProv = (array) ((((array) ($raw['refunds'] ?? []))['providers']) ?? []);
$provIcons = ['paypal' => 'wallet', 'viva' => 'card', 'stripe' => 'card', 'wrapp' => 'printer'];
$hooks = ['viva' => ['Webhook (Viva → Settings → API Access → Webhooks): «Transaction Payment Created» και «Transaction Failed»', Payments::publicUrl('viva')],
    'wrapp' => ['Webhook endpoint (Wrapp → Ρυθμίσεις λογαριασμού)', Payments::publicUrl('wrapp')]];
?>
<div class="topbar">
  <?= back_btn(can('settings.manage') ? '/settings#returns' : '/m/returns') ?>
  <div><h1>Ρυθμίσεις επιστροφών</h1><div class="sub">Περιθώριο, λόγοι, τρόποι επιστροφής χρημάτων, πάροχοι πληρωμών και πιστωτικό στο SoftOne</div></div>
</div>
<div class="content rt rt-setup">
  <?= partial('partials/flashes') ?>
  <form method="post" action="/m/returns/setup" data-rt-setup>
    <?= csrf_field() ?>
    <input type="hidden" name="tab" value="general" data-tab-in>
    <input type="hidden" name="order" value="<?= e(implode(',', array_keys($rcfg['methods']))) ?>" data-order>
    <nav class="tabs rt-stabs"><?php foreach ($tabs as $k => [$ic, $l]): ?><a href="#<?= $k ?>" data-tab="<?= $k ?>"><?= icon($ic, 15) ?> <?= e($l) ?></a><?php endforeach; ?></nav>

    <section class="card" data-pane="general">
      <div class="card-b">
        <div class="fgrid2">
          <label class="f"><span>Περιθώριο επιστροφής (ημέρες από την αποστολή)</span><input class="input num" type="number" min="0" max="365" name="window_days" value="<?= (int) $cfg['window_days'] ?>"><small class="muted">0 = χωρίς όριο. Εκτός περιθωρίου εμφανίζεται προειδοποίηση, όχι μπλοκάρισμα.</small></label>
          <label class="f"><span>Κράτηση εξόδων επιστροφής (προεπιλογή)</span><input class="input num" name="fee" value="<?= $n2($cfg['fee']) ?>" inputmode="decimal"><small class="muted">Προτείνεται όταν ο λόγος είναι ευθύνη του πελάτη.</small></label>
          <label class="f"><span>Μεταφορικά που επιστρέφονται (προεπιλογή)</span><input class="input num" name="shipping" value="<?= $n2($cfg['shipping']) ?>" inputmode="decimal"><small class="muted">Προτείνεται όταν φταίει το κατάστημα (ελαττωματικό, λάθος είδος).</small></label>
          <label class="f"><span>Έγκριση πάνω από</span><input class="input num" name="approve_over" value="<?= $n2($cfg['approve_over']) ?>" inputmode="decimal"><small class="muted">Επιστροφές χρημάτων πάνω από το ποσό χρειάζονται έγκριση από άλλον χρήστη με το δικαίωμα «Έγκριση». 0 = ποτέ.</small></label>
          <label class="f"><span>Όριο μετρητών ανά συναλλαγή</span><input class="input num" name="cash_max" value="<?= $n2($cfg['cash_max']) ?>" inputmode="decimal"><small class="muted">Το νόμιμο όριο συναλλαγών με μετρητά είναι 500 €.</small></label>
        </div>
        <h3 class="rt-h3"><?= icon('info', 15) ?> Λόγοι επιστροφής</h3>
        <div class="rt-reasons" data-reasons>
          <?php $i = 0; foreach ($cfg['reasons'] as $code => $rs): ?>
          <div class="rt-rsn"><span class="rt-grip" aria-hidden="true">⋮⋮</span><input type="hidden" name="reasons[<?= $i ?>][code]" value="<?= e($code) ?>"><input class="input" name="reasons[<?= $i ?>][label]" value="<?= e($rs['label']) ?>" maxlength="60">
            <select class="input" name="reasons[<?= $i ?>][fault]"><option value="customer" <?= $rs['fault'] !== 'shop' ? 'selected' : '' ?>>Ευθύνη πελάτη</option><option value="shop" <?= $rs['fault'] === 'shop' ? 'selected' : '' ?>>Ευθύνη καταστήματος</option></select>
            <button type="button" class="btn ghost sm" data-del title="Αφαίρεση"><?= icon('x', 14) ?></button></div>
          <?php $i++; endforeach; ?>
        </div>
        <button type="button" class="btn sm" data-add-reason><?= icon('plus', 14) ?> Λόγος</button>
      </div>
    </section>

    <section class="card" data-pane="methods" hidden>
      <div class="card-b">
        <p class="muted">Ενεργοποιήστε τους τρόπους που χρησιμοποιείτε και σύρετε για τη σειρά εμφάνισης. Μπορείτε να αλλάξετε την ετικέτα ή να προσθέσετε δικό σας τρόπο (π.χ. «Πιστωτικό σημείωμα», «Revolut»).</p>
        <div class="rt-mlist" data-mlist>
          <?php foreach ($rcfg['methods'] as $k => $m): ?>
          <div class="rt-mrow" draggable="true" data-code="<?= e($k) ?>">
            <span class="rt-grip" title="Σύρετε για σειρά">⋮⋮</span>
            <input class="rt-on" type="checkbox" name="m[<?= e($k) ?>][on]" value="1" <?= $m['on'] ? 'checked' : '' ?> title="Ενεργός">
            <span class="rt-mic"><?= icon($m['icon'], 18) ?></span>
            <?php if ($m['custom']): ?>
              <span class="rt-mn"><b><?= e($m['label']) ?></b><small class="muted"><?= e($m['desc'] ?: 'Δικός σας τρόπος') ?></small></span>
              <input type="hidden" name="m[<?= e($k) ?>][label]" value="">
            <?php else: ?>
              <input class="input rt-ml" name="m[<?= e($k) ?>][label]" value="<?= e($m['label']) ?>" placeholder="<?= e(Refunds::METHODS[$k][0]) ?>" maxlength="40" title="<?= e($m['desc']) ?>">
              <small class="muted rt-md"><?= e($m['desc']) ?></small>
            <?php endif; ?>
            <span class="badge sm"><?= e($kinds[$m['kind']] ?? $m['kind']) ?></span>
          </div>
          <?php endforeach; ?>
        </div>

        <h3 class="rt-h3"><?= icon('plus', 15) ?> Δικοί σας τρόποι</h3>
        <div class="rt-custom" data-custom>
          <?php $i = 0; foreach ($rcfg['methods'] as $k => $m): if (!$m['custom']) continue; ?>
          <div class="rt-crow"><input type="hidden" name="custom[<?= $i ?>][code]" value="<?= e(substr($k, 2)) ?>"><input class="input" name="custom[<?= $i ?>][label]" value="<?= e($m['label']) ?>" placeholder="Όνομα" maxlength="40">
            <input class="input" name="custom[<?= $i ?>][desc]" value="<?= e($m['desc']) ?>" placeholder="Περιγραφή (προαιρετικά)" maxlength="120">
            <label class="rt-chk"><input type="checkbox" name="custom[<?= $i ?>][transfer]" value="1" <?= $m['kind'] === 'transfer' ? 'checked' : '' ?>> Μένει σε αναμονή μέχρι «Πληρώθηκε»</label>
            <button type="button" class="btn ghost sm" data-del><?= icon('x', 14) ?></button></div>
          <?php $i++; endforeach; ?>
        </div>
        <button type="button" class="btn sm" data-add-custom><?= icon('plus', 14) ?> Τρόπος</button>

        <h3 class="rt-h3"><?= icon('sync', 15) ?> «Όπως πληρώθηκε»</h3>
        <p class="muted">Ο τρόπος που προτείνεται για κάθε τρόπο πληρωμής της παραγγελίας (το κείμενο αναζητείται μέσα στο όνομα του τρόπου πληρωμής· πρώτη αντιστοίχιση κερδίζει).</p>
        <div class="rt-map" data-map>
          <?php foreach ($rcfg['map'] as $i => $mp): ?>
          <div class="rt-maprow"><input class="input" name="map[<?= $i ?>][match]" value="<?= e($mp['match']) ?>" placeholder="π.χ. Viva" maxlength="60"><span class="muted">→</span>
            <select class="input" name="map[<?= $i ?>][method]"><?php foreach ($rcfg['methods'] as $k => $m): ?><option value="<?= e($k) ?>" <?= $mp['method'] === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option><?php endforeach; ?></select>
            <button type="button" class="btn ghost sm" data-del><?= icon('x', 14) ?></button></div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="btn sm" data-add-map><?= icon('plus', 14) ?> Αντιστοίχιση</button>
        <template data-map-tpl><div class="rt-maprow"><input class="input" name="map[__][match]" placeholder="π.χ. Viva" maxlength="60"><span class="muted">→</span><select class="input" name="map[__][method]"><?php foreach ($rcfg['methods'] as $k => $m): ?><option value="<?= e($k) ?>"><?= e($m['label']) ?></option><?php endforeach; ?></select><button type="button" class="btn ghost sm" data-del><?= icon('x', 14) ?></button></div></template>

        <h3 class="rt-h3"><?= icon('gift', 15) ?> Gift cards</h3>
        <div class="fgrid2">
          <label class="f"><span>Πρόθεμα κωδικού</span><input class="input mono" name="gc_prefix" value="<?= e($rcfg['giftcard']['prefix']) ?>" maxlength="6"><small class="muted">π.χ. GC → GC-7KQ2-M9XA-4HTP</small></label>
          <label class="f"><span>Λήξη (μήνες)</span><input class="input num" type="number" min="0" max="120" name="gc_months" value="<?= (int) $rcfg['giftcard']['months'] ?>"><small class="muted">0 = χωρίς λήξη</small></label>
          <label class="f"><span>Μπόνους gift card (%)</span><input class="input num" name="gc_bonus" value="<?= e(rtrim(rtrim(number_format($rcfg['giftcard']['bonus'], 2, ',', ''), '0'), ',')) ?>" inputmode="decimal"><small class="muted">Επιπλέον αξία όταν ο πελάτης διαλέγει gift card αντί για χρήματα (π.χ. 10%).</small></label>
          <label class="f"><span>ID συναλλαγής από την παραγγελία</span><input class="input mono" name="txn_field" value="<?= e($rcfg['txn_field']) ?>" maxlength="60" placeholder="π.χ. transaction_id"><small class="muted">Κλειδί στα επιπλέον στοιχεία της παραγγελίας· συμπληρώνει αυτόματα το ID για PayPal / Viva / Stripe.</small></label>
        </div>
      </div>
    </section>

    <section class="card" data-pane="providers" hidden>
      <div class="card-b">
        <p class="muted">Με ρυθμισμένο πάροχο, η επιστροφή στέλνεται κατευθείαν στη συναλλαγή του πελάτη (μερική ή ολική) και οι εισπράξεις γίνονται στο τερματικό ή με σύνδεσμο πληρωμής. Χωρίς ρύθμιση, ο τρόπος λειτουργεί χειροκίνητα (καταγραφή). Τα μυστικά κλειδιά αποθηκεύονται κρυπτογραφημένα και δεν εμφανίζονται ξανά. Ξεκινήστε με <b>sandbox</b> (στο Wrapp: staging).</p>
        <label class="f"><span>Δημόσια διεύθυνση εφαρμογής</span><input class="input mono" name="public_url" value="<?= e((string) ($raw['public_url'] ?? '')) ?>" placeholder="https://picking.example.gr" autocomplete="off">
          <small class="muted">Για τα webhooks και την επιστροφή του πελάτη από το PayPal. Κενό = η διεύθυνση από την οποία ανοίγετε την εφαρμογή.</small></label>
        <?php foreach (Refunds::PROVIDERS as $k => [$label, $fields, $help, $optional]): $p = $rcfg['providers'][$k]; $rp = (array) ($rawProv[$k] ?? []); ?>
        <div class="rt-prov">
          <div class="rt-prov-h"><span class="rt-mic"><?= icon($provIcons[$k] ?? 'card', 18) ?></span><b><?= e($label) ?></b>
            <span class="badge sm <?= $p['mode'] === 'live' ? 'ok' : ($p['mode'] === 'sandbox' ? 'warn' : '') ?>"><?= ['off' => 'Ανενεργό', 'sandbox' => 'Sandbox', 'live' => 'Live'][$p['mode']] ?></span>
            <span class="grow"></span>
            <select class="input" name="prov[<?= $k ?>][mode]"><option value="off" <?= $p['mode'] === 'off' ? 'selected' : '' ?>>Ανενεργό (χειροκίνητα)</option><option value="sandbox" <?= $p['mode'] === 'sandbox' ? 'selected' : '' ?>>Sandbox (δοκιμές)</option><option value="live" <?= $p['mode'] === 'live' ? 'selected' : '' ?>>Live</option></select>
            <button type="button" class="btn sm" data-test="<?= $k ?>" title="Δοκιμή σύνδεσης με τα αποθηκευμένα στοιχεία"><?= icon('activity', 14) ?> Δοκιμή</button>
          </div>
          <div class="fgrid2">
            <?php foreach ($fields as $f => $fl): $secret = in_array($f, Refunds::SECRETS, true); $has = $secret && (string) ($rp[$f] ?? '') !== ''; ?>
            <label class="f"><span><?= e($fl) ?><?= in_array($f, $optional, true) ? ' <i class="muted">· προαιρετικό</i>' : '' ?></span>
              <?php if ($secret): ?>
                <input class="input mono" type="password" name="prov[<?= $k ?>][<?= $f ?>]" value="" autocomplete="new-password" placeholder="<?= $has ? '•••••••• (αποθηκευμένο · κενό = χωρίς αλλαγή)' : '' ?>">
                <?php if ($has): ?><span class="rt-chk"><input type="checkbox" name="prov[<?= $k ?>][clear_<?= $f ?>]" value="1"> Διαγραφή αποθηκευμένου</span><?php endif; ?>
              <?php else: ?>
                <input class="input mono" name="prov[<?= $k ?>][<?= $f ?>]" value="<?= e($p[$f]) ?>" autocomplete="off">
              <?php endif; ?></label>
            <?php endforeach; ?>
          </div>
          <?php if ($k === 'wrapp'): ?>
          <div class="rt-devs"><b>Τερματικά</b>
            <?php if ($p['devices']): foreach ($p['devices'] as $d): ?><span class="badge"><?= icon('card', 12) ?> <?= e($d['name'] ?: $d['id']) ?><?= $d['terminal_id'] !== '' ? ' · TID ' . e($d['terminal_id']) : '' ?></span><?php endforeach; else: ?><span class="muted">Κανένα ακόμη.</span><?php endif; ?>
            <button class="btn sm" formaction="/m/returns/setup/devices" formnovalidate title="Φέρνει τα τερματικά του λογαριασμού Wrapp (αποθηκεύστε πρώτα τα στοιχεία)"><?= icon('sync', 13) ?> Ενημέρωση από το Wrapp</button></div>
          <?php endif; ?>
          <?php if (isset($hooks[$k])): ?><div class="rt-hook"><small class="muted"><?= e($hooks[$k][0]) ?></small><span class="rt-link"><input class="input mono" value="<?= e($hooks[$k][1]) ?>" readonly onclick="this.select()"><button type="button" class="btn sm ghost" data-copy="<?= e($hooks[$k][1]) ?>"><?= icon('copy', 13) ?></button></span></div><?php endif; ?>
          <small class="muted"><?= icon('info', 12) ?> <?= e($help) ?></small>
          <small class="rt-test-msg" data-test-msg="<?= $k ?>"></small>
        </div>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="card" data-pane="erp" hidden>
      <div class="card-b">
        <div class="rt-seg" role="radiogroup">
          <?php foreach (['off' => ['Κλειστό', 'Χωρίς πιστωτικό στο SoftOne'], 'manual' => ['Με κουμπί', 'Μετά τον έλεγχο, «Πιστωτικό στο SoftOne»'], 'auto' => ['Αυτόματα', 'Με την ολοκλήρωση του ελέγχου']] as $k => [$l, $s]): ?>
          <label><input type="radio" name="erp_mode" value="<?= $k ?>" <?= $cfg['erp']['mode'] === $k ? 'checked' : '' ?>><span><b><?= e($l) ?></b><small><?= e($s) ?></small></span></label>
          <?php endforeach; ?>
        </div>
        <div class="fgrid2">
          <label class="f"><span>Αντικείμενο</span><input class="input mono" name="erp_object" value="<?= e($cfg['erp']['object']) ?>" maxlength="30"></label>
          <label class="f"><span>Σειρά πιστωτικού</span><input class="input mono" name="erp_series" value="<?= e($cfg['erp']['series']) ?>" maxlength="20" placeholder="π.χ. 7061"></label>
          <label class="f"><span>Α.Χ. επιστροφής (μεταπωλήσιμα)</span><input class="input mono" name="erp_whouse" value="<?= e($cfg['erp']['whouse']) ?>" maxlength="20"></label>
          <label class="f"><span>Α.Χ. ελαττωματικών</span><input class="input mono" name="erp_damaged" value="<?= e($cfg['erp']['damaged_whouse']) ?>" maxlength="20"><small class="muted">Στέλνεται στο SOFTIFY.RETURN.DAMAGED_WHOUSE για τα είδη που δεν πάνε στο ράφι.</small></label>
        </div>
        <p class="muted"><?= icon('info', 13) ?> Το πιστωτικό στέλνεται με το endpoint «επιστροφών» του Softify Connector, αν έχει οριστεί στις ρυθμίσεις SoftOne, αλλιώς με το setData. Το JSON ρυθμίζεται στις <a href="/settings#payloads">Ρυθμίσεις → Payloads Web Services</a> → Επιστροφή.</p>
      </div>
    </section>

    <div class="rt-save"><button class="btn primary lg"><?= icon('check', 16) ?> Αποθήκευση</button></div>
  </form>
</div>
<script>
(function () {
  var f = document.querySelector('[data-rt-setup]'), tok = (document.querySelector('meta[name=csrf]') || {}).content || '';
  function show(t) {
    if (!f.querySelector('[data-pane="' + t + '"]')) t = 'general';
    f.querySelectorAll('[data-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== t; });
    f.querySelectorAll('[data-tab]').forEach(function (a) { a.classList.toggle('on', a.getAttribute('data-tab') === t); });
    f.querySelector('[data-tab-in]').value = t;
  }
  f.addEventListener('click', function (e) { var c = e.target.closest('[data-copy]'); if (c) { navigator.clipboard && navigator.clipboard.writeText(c.getAttribute('data-copy')); c.classList.add('ok'); setTimeout(function () { c.classList.remove('ok'); }, 1200); } });
  f.querySelectorAll('[data-tab]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); show(a.getAttribute('data-tab')); history.replaceState(null, '', '#' + a.getAttribute('data-tab')); }); });
  show(location.hash.slice(1) || 'general');
  f.addEventListener('click', function (e) { var d = e.target.closest('[data-del]'); if (d) d.parentNode.remove(); });
  var n = 1000;
  function add(sel, html) { var w = document.createElement('div'); w.innerHTML = html.replace(/__/g, String(n++)); f.querySelector(sel).appendChild(w.firstElementChild); }
  f.querySelector('[data-add-reason]').onclick = function () { add('[data-reasons]', '<div class="rt-rsn"><span class="rt-grip">⋮⋮</span><input type="hidden" name="reasons[__][code]" value=""><input class="input" name="reasons[__][label]" maxlength="60" placeholder="Νέος λόγος"><select class="input" name="reasons[__][fault]"><option value="customer">Ευθύνη πελάτη</option><option value="shop">Ευθύνη καταστήματος</option></select><button type="button" class="btn ghost sm" data-del>×</button></div>'); };
  f.querySelector('[data-add-custom]').onclick = function () { add('[data-custom]', '<div class="rt-crow"><input type="hidden" name="custom[__][code]" value=""><input class="input" name="custom[__][label]" placeholder="Όνομα" maxlength="40"><input class="input" name="custom[__][desc]" placeholder="Περιγραφή (προαιρετικά)" maxlength="120"><label class="rt-chk"><input type="checkbox" name="custom[__][transfer]" value="1"> Μένει σε αναμονή μέχρι «Πληρώθηκε»</label><button type="button" class="btn ghost sm" data-del>×</button></div>'); };
  f.querySelector('[data-add-map]').onclick = function () { add('[data-map]', f.querySelector('[data-map-tpl]').innerHTML); };
  // Σειρά τρόπων με drag & drop
  var list = f.querySelector('[data-mlist]'), drag = null;
  function order() { f.querySelector('[data-order]').value = [].map.call(list.querySelectorAll('[data-code]'), function (r) { return r.getAttribute('data-code'); }).join(','); }
  list.addEventListener('dragstart', function (e) { drag = e.target.closest('[data-code]'); if (drag) { drag.classList.add('drag'); e.dataTransfer.effectAllowed = 'move'; } });
  list.addEventListener('dragend', function () { if (drag) drag.classList.remove('drag'); drag = null; order(); });
  list.addEventListener('dragover', function (e) { if (!drag) return; e.preventDefault(); var t = e.target.closest('[data-code]'); if (!t || t === drag) return; var r = t.getBoundingClientRect(); list.insertBefore(drag, e.clientY < r.top + r.height / 2 ? t : t.nextSibling); });
  // Δοκιμή παρόχου
  f.querySelectorAll('[data-test]').forEach(function (b) {
    b.addEventListener('click', function () {
      var k = b.getAttribute('data-test'), m = f.querySelector('[data-test-msg="' + k + '"]'), body = new URLSearchParams(); body.append('provider', k); body.append('_csrf', tok);
      m.className = 'rt-test-msg muted'; m.textContent = 'Δοκιμή…'; b.disabled = true;
      fetch('/m/returns/setup/test', { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json', 'X-CSRF-Token': tok }, body: body })
        .then(function (r) { return r.json(); }).then(function (j) { m.className = 'rt-test-msg ' + (j.ok ? 'ok' : 'bad'); m.textContent = (j.ok ? '✓ ' : '✗ ') + j.message; })
        .catch(function () { m.className = 'rt-test-msg bad'; m.textContent = 'Σφάλμα σύνδεσης'; }).finally(function () { b.disabled = false; });
    });
  });
})();
</script>
