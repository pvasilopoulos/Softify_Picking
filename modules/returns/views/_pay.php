<?php
/**
 * Είσπραξη από τον πελάτη: λίστα εισπράξεων και φόρμα νέας (κάρτα στο POS, σύνδεσμος Viva / IRIS / PayPal, μετρητά, gift card).
 * Στην επιστροφή ($r): διαφορά αλλαγής. Στη σελίδα Εισπράξεις ($r = null): ελεύθερο ποσό.
 * @var ?array $r @var list<array> $payments @var float $owed @var array $payMethods
 */
use Modules\Returns\Payments;
use Modules\Returns\Refunds;

$r ??= null;
$payments ??= [];
$owed ??= 0.0;
$form = $_SESSION['rt_pay_form'] ?? [];
unset($_SESSION['rt_pay_form']);
$canPay = can('returns.collect') && (!$r || $owed > 0.004);
$devs = Refunds::provider('wrapp')['devices'] ?? [];
$tones = ['waiting' => 'warn', 'done' => 'ok', 'failed' => 'bad', 'cancelled' => ''];
$amt = $form['amount'] ?? ($r ? number_format($owed, 2, ',', '') : '');
$pick = $form['method'] ?? (string) (array_key_first(array_filter($payMethods, static fn($m) => $m['ready'])) ?? 'cash');
?>
<section class="card rt-pay-c" id="pay" data-rt-paybox>
  <?php if ($r): ?>
  <div class="card-h"><h3><?= icon('wallet', 16) ?> Είσπραξη από τον πελάτη</h3><span class="grow"></span>
    <?php if ((float) $r['due'] < 0): ?><span class="rt-left <?= $owed > 0.004 ? '' : 'ok' ?>"><?= $owed > 0.004 ? 'Χρωστά <b class="num">' . money($owed) . '</b> από ' . money(-(float) $r['due']) : icon('check', 14) . ' Καλύφθηκε η διαφορά' ?></span><?php endif; ?></div>
  <?php if ((float) $r['due'] < 0 && $owed > 0.004): ?><div class="rt-owes"><?= icon('info', 15) ?> Αλλαγή με ακριβότερο είδος: ο πελάτης πληρώνει τη διαφορά.</div><?php endif; ?>
  <?php endif; ?>

  <?php if ($payments): ?>
  <div class="rt-refs">
    <?php foreach ($payments as $p): $d = json_decode((string) $p['details'], true) ?: []; $m = $payMethods[$p['method']] ?? ['label' => $p['method'], 'icon' => 'wallet']; ?>
    <div class="rt-ref <?= e($p['status']) ?>" <?= $p['status'] === 'waiting' && in_array($p['method'], ['pos', 'viva', 'iris', 'paypal'], true) ? 'data-pay-wait="' . (int) $p['id'] . '" data-pay-m="' . e($p['method']) . '"' : '' ?>>
      <span class="rt-ref-ic"><?= icon($m['icon'], 18) ?></span>
      <div class="rt-ref-d">
        <b><?= e($m['label']) ?> · <span class="num"><?= money($p['amount']) ?></span></b>
        <?php
          $parts = [e(Payments::code((int) $p['id']))];
          if (!empty($d['device_name'])) { $parts[] = 'τερματικό ' . e($d['device_name']); }
          if (!empty($d['card'])) { $parts[] = '<span class="mono">' . e($d['card']) . '</span>'; }
          if ($p['reference'] && empty($d['card'])) { $parts[] = '<span class="mono">' . e($p['reference']) . '</span>'; }
          if (!empty($d['mark'])) { $parts[] = 'ΜΑΡΚ <span class="mono">' . e($d['mark']) . '</span>'; }
          $parts[] = e(trim(($p['created_name'] ?? '') . ' ' . dt($p['created_at'], 'd/m H:i')));
          if ($p['done_at']) { $parts[] = 'πληρώθηκε ' . e(dt($p['done_at'], 'd/m H:i')); }
        ?>
        <small class="muted"><?= implode(' · ', $parts) ?></small>
        <?php if ($p['error']): ?><small class="<?= $p['status'] === 'done' ? 'warn' : 'bad' ?>"><?= icon('alert', 12) ?> <?= e($p['error']) ?></small><?php endif; ?>
        <?php if ($p['url'] && $p['status'] === 'waiting'): $subj = 'Πληρωμή ' . money($p['amount']); $msg = $subj . ': ' . $p['url']; ?>
        <div class="rt-link">
          <input class="input mono" value="<?= e($p['url']) ?>" readonly onclick="this.select()">
          <button type="button" class="btn sm" data-copy="<?= e($p['url']) ?>" title="Αντιγραφή"><?= icon('copy', 13) ?></button>
          <a class="btn sm ghost" href="<?= e($p['url']) ?>" target="_blank" rel="noopener" title="Άνοιγμα"><?= icon('link', 13) ?></a>
          <?php if ($p['email']): ?><a class="btn sm ghost" href="mailto:<?= e($p['email']) ?>?subject=<?= rawurlencode($subj) ?>&body=<?= rawurlencode($msg) ?>" title="Email στον πελάτη">Email</a><?php endif; ?>
          <?php if ($p['phone']): ?><a class="btn sm ghost" href="sms:<?= e(preg_replace('/[^0-9+]/', '', (string) $p['phone'])) ?>?body=<?= rawurlencode($msg) ?>" title="SMS στον πελάτη">SMS</a><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if (!empty($d['receipt'])): ?><a class="rt-gc-l" href="<?= e($d['receipt']) ?>" target="_blank" rel="noopener"><?= icon('printer', 12) ?> Απόδειξη Wrapp</a><?php endif; ?>
      </div>
      <div class="rt-ref-s">
        <span class="badge <?= $tones[$p['status']] ?? '' ?>"><?= e(Payments::STATUSES[$p['status']] ?? $p['status']) ?></span>
        <?php if (can('returns.collect') && in_array($p['status'], ['waiting', 'failed'], true)): ?>
        <details class="xmore rt-ref-act"><summary class="btn sm">Ενέργειες</summary>
          <div class="xmore-m">
            <form method="post" action="/m/returns/payments/<?= (int) $p['id'] ?>"><?= csrf_field() ?>
              <?php if ($p['status'] === 'waiting' && in_array($p['method'], ['pos', 'viva', 'iris', 'paypal'], true)): ?>
              <button class="xm-item" name="do" value="check"><?= icon('sync', 16) ?><span><b>Έλεγχος</b><small>Ρωτά τον πάροχο αν πληρώθηκε</small></span></button>
              <?php endif; ?>
              <label class="f"><span>Αριθμός αναφοράς</span><input class="input mono" name="reference" maxlength="120" placeholder="Προαιρετικό"></label>
              <button class="xm-item" name="do" value="done" onclick="return confirm('Σημείωση ως πληρωμένη χωρίς επιβεβαίωση από τον πάροχο;')"><?= icon('check', 16) ?><span><b>Πληρώθηκε</b><small>Επιβεβαιώσατε στον πάροχο</small></span></button>
              <button class="xm-item bad" name="do" value="cancel"><?= icon('x', 16) ?><span><b>Ακύρωση</b><small><?= $p['method'] === 'pos' ? 'Και ακύρωση στο τερματικό, όπου γίνεται' : 'Ο σύνδεσμος δεν θα λογίζεται' ?></small></span></button>
            </form>
          </div>
        </details>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($canPay): ?>
  <form method="post" action="/m/returns/payments" class="rt-pay rt-payf" data-rt-payf>
    <?= csrf_field() ?>
    <?php if ($r): ?><input type="hidden" name="return_id" value="<?= (int) $r['id'] ?>"><?php endif; ?>
    <div class="rt-methods" role="radiogroup" aria-label="Τρόπος είσπραξης">
      <?php foreach ($payMethods as $k => $m): ?>
      <label class="rt-m <?= $m['ready'] ? '' : 'off' ?>" title="<?= e($m['ready'] ? $m['desc'] : 'Δεν έχει ρυθμιστεί ο πάροχος (Ρυθμίσεις επιστροφών → Πάροχοι πληρωμών)') ?>">
        <input type="radio" name="method" value="<?= e($k) ?>" <?= $pick === $k ? 'checked' : '' ?> <?= $m['ready'] ? '' : 'disabled' ?>>
        <span><?= icon($m['icon'], 18) ?><b><?= e($m['label']) ?></b><?php if (!$m['ready']): ?><small>χωρίς ρύθμιση</small><?php elseif ($m['provider']): ?><small><?= e(['wrapp' => 'Wrapp', 'viva' => 'Viva', 'paypal' => 'PayPal'][$m['provider']]) ?></small><?php endif; ?></span></label>
      <?php endforeach; ?>
    </div>
    <div class="rt-payf-f">
      <label class="f rt-amt"><span>Ποσό</span><span class="rt-amt-in"><input class="input num" name="amount" value="<?= e((string) $amt) ?>" inputmode="decimal" required placeholder="0,00"><span class="muted">€</span></span></label>
      <?php if (!$r): ?><label class="f"><span>Αιτιολογία</span><input class="input" name="title" value="<?= e((string) ($form['title'] ?? '')) ?>" maxlength="200" placeholder="π.χ. Αγορά gift card, διαφορά αλλαγής"></label><?php endif; ?>
      <div data-pf="pos" hidden><label class="f"><span>Τερματικό</span><select class="input" name="device" data-device><?php foreach ($devs as $d): ?><option value="<?= e($d['id']) ?>" <?= ($form['device'] ?? '') === $d['id'] ? 'selected' : '' ?>><?= e($d['name'] ?: $d['id']) ?><?= $d['terminal_id'] !== '' ? ' · ' . e($d['terminal_id']) : '' ?></option><?php endforeach; ?></select>
        <small class="muted">Εκδίδεται απόδειξη από το Wrapp και το ποσό πάει στο τερματικό.</small></label></div>
      <div data-pf="card" hidden><label class="f"><span>Αρ. έγκρισης POS</span><input class="input mono" name="reference" maxlength="120" placeholder="Προαιρετικό"></label></div>
      <div data-pf="giftcard" hidden><label class="f"><span>Κωδικός gift card</span><input class="input mono" name="code" maxlength="40" autocomplete="off"></label></div>
      <div data-pf="link" hidden class="fgrid2">
        <?php if (!$r): ?><label class="f"><span>Όνομα πελάτη</span><input class="input" name="name" value="<?= e((string) ($form['name'] ?? '')) ?>" maxlength="100"></label><?php endif; ?>
        <label class="f"><span>Email</span><input class="input" type="email" name="email" value="<?= e((string) ($form['email'] ?? ($r['email'] ?? ''))) ?>" maxlength="160"></label>
        <label class="f"><span>Κινητό</span><input class="input" name="phone" value="<?= e((string) ($form['phone'] ?? ($r['phone'] ?? ''))) ?>" maxlength="40"></label>
        <label class="f" data-pf-viva><span>Ισχύς συνδέσμου</span><select class="input" name="minutes"><option value="60">1 ώρα</option><option value="1440">1 ημέρα</option><option value="4320" selected>3 ημέρες</option><option value="10080">7 ημέρες</option></select></label>
      </div>
      <button class="btn primary lg" data-payf-go><?= icon('check', 16) ?> <span data-payf-l>Είσπραξη</span></button>
    </div>
  </form>
  <?php endif; ?>
</section>
<script>
(function () {
  var box = document.currentScript.previousElementSibling;
  box.addEventListener('click', function (e) { var c = e.target.closest('[data-copy]'); if (c) { navigator.clipboard && navigator.clipboard.writeText(c.getAttribute('data-copy')); c.classList.add('ok'); setTimeout(function () { c.classList.remove('ok'); }, 1200); } });
  var f = box.querySelector('[data-rt-payf]');
  if (f) {
    var upd = function () {
      var m = (f.querySelector('input[name=method]:checked') || {}).value || '', link = ['viva', 'iris', 'paypal'].indexOf(m) >= 0;
      f.querySelectorAll('[data-pf]').forEach(function (d) { var k = d.getAttribute('data-pf'); d.hidden = !(k === m || (k === 'link' && link)); });
      var v = f.querySelector('[data-pf-viva]'); if (v) v.hidden = m === 'paypal';
      var a = f.querySelector('input[name=amount]').value;
      f.querySelector('[data-payf-l]').textContent = (m === 'pos' ? 'Χρέωση στο τερματικό' : (link ? 'Δημιουργία συνδέσμου' : 'Είσπραξη')) + (a ? ' ' + a + ' €' : '');
    };
    f.addEventListener('change', upd); f.addEventListener('input', upd); upd();
    var dev = f.querySelector('[data-device]');
    if (dev) { try { var last = localStorage.getItem('rt_pos_device'); if (last && dev.querySelector('option[value="' + last + '"]')) dev.value = last; } catch (_) {} dev.addEventListener('change', function () { try { localStorage.setItem('rt_pos_device', dev.value); } catch (_) {} }); }
    f.addEventListener('submit', function (e) {
      var m = (f.querySelector('input[name=method]:checked') || {}).value;
      if (m === 'pos' && !confirm('Χρέωση ' + f.querySelector('input[name=amount]').value + ' € στο τερματικό;\nΕκδίδεται απόδειξη από το Wrapp.')) { e.preventDefault(); return; }
      f.querySelector('[data-payf-go]').disabled = true;
    });
  }
  // Αυτόματος έλεγχος όσων περιμένουν: τερματικό κάθε 4", σύνδεσμοι κάθε 20", για 15'
  var wait = box.querySelectorAll('[data-pay-wait]'), tok = (box.querySelector('input[name=_csrf]') || document.querySelector('meta[name=csrf-token]') || {});
  tok = tok.value || (tok.getAttribute && tok.getAttribute('content')) || '';
  wait.forEach(function (row) {
    var id = row.getAttribute('data-pay-wait'), pos = row.getAttribute('data-pay-m') === 'pos', n = 0, max = pos ? 225 : 45;
    var tick = function () {
      if (++n > max || document.hidden) { if (n <= max) setTimeout(tick, pos ? 4000 : 20000); return; }
      var b = new URLSearchParams(); b.append('do', 'check'); b.append('_csrf', tok);
      fetch('/m/returns/payments/' + id, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-CSRF-Token': tok }, body: b })
        .then(function (r) { return r.json(); }).then(function (j) { if (j.status && j.status !== 'waiting') location.reload(); else setTimeout(tick, pos ? 4000 : 20000); })
        .catch(function () { setTimeout(tick, 20000); });
    };
    setTimeout(tick, pos ? 4000 : 20000);
  });
})();
</script>
