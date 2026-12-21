<div class="auth">
  <div class="auth-art">
    <div class="brand" style="padding:0"><?= \App\Core\Brand::markHtml() ?><span><?= e(\App\Core\Brand::name()) ?><small><?= e(\App\Core\Brand::tagline()) ?></small></span></div>
    <div>
      <h2>Από την παραγγελία στο δέμα, χωρίς χαμένα βήματα.</h2>
      <p>Συνδεδεμένο απευθείας με το SoftOne: παραγγελίες σε πραγματικό χρόνο, FIFO στο απόθεμα, picking με scanner και εκτέλεση με ένα κλικ.</p>
      <div style="margin-top:24px">
        <div class="feat"><i><?= icon('sync', 15) ?></i> Συγχρονισμός με SoftOne Web Services</div>
        <div class="feat"><i><?= icon('scan', 15) ?></i> Scan σε PC, κινητό και PDA</div>
        <div class="feat"><i><?= icon('zap', 15) ?></i> Εκτέλεση → παραστατικό → voucher → εκτύπωση</div>
      </div>
    </div>
    <small style="color:#6b74a6">© <?= date('Y') ?> Softify</small>
  </div>
  <div class="auth-form">
    <form class="auth-box" method="post" action="/login" autocomplete="off">
      <?= csrf_field() ?>
      <h1>Καλώς ήρθατε</h1>
      <div class="muted">Συνδεθείτε για να συνεχίσετε</div>
      <?php foreach (flashes() as [$t, $m]): ?><div class="flash <?= e($t) ?>" style="margin-top:16px"><?= icon($t === 'error' ? 'alert' : 'check', 16) ?><?= e($m) ?></div><?php endforeach; ?>
      <div class="seg" role="tablist">
        <label><input type="radio" name="mode" value="password" <?= $mode !== 'pin' ? 'checked' : '' ?>>Κωδικός</label>
        <label><input type="radio" name="mode" value="pin" <?= $mode === 'pin' ? 'checked' : '' ?>>PIN</label>
      </div>
      <?php if (!empty($multi)): ?>
        <label class="field"><span>Κωδικός εταιρείας</span><input class="input" name="company" value="<?= e((string) ($company ?? '')) ?>" required autocapitalize="none" spellcheck="false" <?= ($company ?? '') === '' ? 'autofocus' : '' ?>></label>
      <?php endif; ?>
      <label class="field"><span>Όνομα χρήστη</span><input class="input" name="username" value="<?= e($username) ?>" required <?= empty($multi) || ($company ?? '') !== '' ? 'autofocus' : '' ?> autocapitalize="none"></label>
      <label class="field"><span id="secretLabel"><?= $mode === 'pin' ? 'PIN' : 'Κωδικός' ?></span><input class="input" type="password" name="secret" required <?= $mode === 'pin' ? 'inputmode="numeric"' : '' ?>></label>
      <?php foreach ($options as $k => $label): ?>
        <label class="field" style="display:flex;gap:8px;align-items:flex-start;font-weight:600"><input type="checkbox" name="opt[<?= e($k) ?>]" value="1" checked style="margin-top:3px"><span><?= e($label) ?></span></label>
      <?php endforeach; ?>
      <button class="btn primary lg" style="width:100%;margin-top:6px">Σύνδεση <?= icon('arrow-r', 17) ?></button>
      <?php if (!empty($ms)): ?>
        <div class="auth-or"><span>ή</span></div>
        <a class="btn lg ms-btn" href="/auth/microsoft" data-ms-login><svg width="18" height="18" viewBox="0 0 21 21" aria-hidden="true"><rect x="1" y="1" width="9" height="9" fill="#f25022"/><rect x="11" y="1" width="9" height="9" fill="#7fba00"/><rect x="1" y="11" width="9" height="9" fill="#00a4ef"/><rect x="11" y="11" width="9" height="9" fill="#ffb900"/></svg>Σύνδεση με Microsoft</a>
      <?php endif; ?>
      <?php if (!$license['licensed']): ?><div class="muted" style="margin-top:14px;font-size:12px">Χωρίς άδεια χρήσης: έως <?= (int) $license['users'] ?> ταυτόχρονοι χρήστες.</div>
      <?php elseif ($license['customer']): ?><div class="muted" style="margin-top:14px;font-size:12px">Άδεια: <?= e($license['customer']) ?></div><?php endif; ?>
    </form>
  </div>
</div>
<script>
// Αποσύνδεση: οι σελίδες picking που κρατήθηκαν για χρήση χωρίς σύνδεση σβήνονται (οι σαρώσεις σε αναμονή μένουν και στέλνονται μετά τη σύνδεση)
if (navigator.onLine !== false && 'caches' in window) { caches.keys().then(function (ks) { ks.forEach(function (k) { if (k.indexOf('mys-pick') === 0) { caches.delete(k); } }); }).catch(function () {}); }
document.querySelectorAll('input[name=mode]').forEach(function (r) {
  r.addEventListener('change', function () {
    var pin = r.value === 'pin', s = document.querySelector('input[name=secret]');
    document.getElementById('secretLabel').textContent = pin ? 'PIN' : 'Κωδικός';
    if (pin) { s.setAttribute('inputmode', 'numeric'); } else { s.removeAttribute('inputmode'); }
    s.value = ''; s.focus();
  });
});
// Σύνδεση με Microsoft: ο κωδικός εταιρείας (αν υπάρχει πεδίο) πάει μαζί
var msb = document.querySelector('[data-ms-login]');
if (msb) {
  msb.addEventListener('click', function (e) {
    var co = document.querySelector('input[name=company]');
    if (co) { e.preventDefault(); if (!co.value.trim()) { co.focus(); co.reportValidity && co.setCustomValidity('Γράψτε πρώτα τον κωδικό εταιρείας'); co.reportValidity && co.reportValidity(); co.setCustomValidity(''); return; } location.href = '/auth/microsoft?company=' + encodeURIComponent(co.value.trim()); }
  });
}
</script>