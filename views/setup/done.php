<div class="setup">
  <aside class="setup-side">
    <div class="brand" style="padding:0 0 26px"><span class="brand-mark"><?= icon('box', 18) ?></span><span>Softify Picking<small>Εγκατάσταση</small></span></div>
    <ol class="setup-steps"><?php foreach (\App\Controllers\SetupController::STEPS as $k => $l): if ($k === 'admin' && $mode !== 'new') { continue; } ?><li class="done"><i><?= icon('check', 13) ?></i><span><?= e($l) ?></span></li><?php endforeach; ?></ol>
  </aside>
  <main class="setup-main">
    <div class="setup-card">
      <div class="done-badge"><?= icon('check', 28) ?></div>
      <h1>Η εγκατάσταση ολοκληρώθηκε</h1>
      <?php if ($r['imported']): ?><p class="lead">Μεταφέρθηκαν και ελέγχθηκαν <?= array_sum($r['imported']) ?> εγγραφές σε <?= count($r['imported']) ?> πίνακες.</p><?php endif; ?>

      <h2>1. Συγχρονισμός (Scheduled Task)</h2>
      <p class="muted">Plesk → <b>Websites &amp; Domains → Scheduled Tasks → Add Task</b> → <b>Run a command</b>, κάθε 2 λεπτά (<span class="mono">*/2 * * * *</span>):</p>
      <div class="copy-row"><code class="mono" id="cronCmd"><?= e($r['cron']) ?></code><button type="button" class="btn sm" data-copy="#cronCmd"><?= icon('copy', 14) ?> Αντιγραφή</button></div>

      <h2>2. Άδεια χρήσης</h2>
      <p class="muted">Αναγνωριστικό εγκατάστασης<?= $mode === 'new' ? '' : ' (ίδιο με πριν αν μεταφέρατε το storage/app.key)' ?>:</p>
      <div class="copy-row"><code class="mono" id="instId"><?= e($r['installId']) ?></code><button type="button" class="btn sm" data-copy="#instId"><?= icon('copy', 14) ?> Αντιγραφή</button></div>

      <h2>3. Επόμενα βήματα</h2>
      <ul class="next">
        <li>Συνδεθείτε<?= $r['admin'] ? ' ως <b>' . e($r['admin']) . '</b>' : ' με τους υπάρχοντες λογαριασμούς' ?>.</li>
        <li><b>Ρυθμίσεις → SoftOne</b>: στοιχεία σύνδεσης και «Δοκιμή σύνδεσης».</li>
        <li><b>Ρυθμίσεις → Μεταφορείς</b> και <b>Εκτυπώσεις</b> (QZ Tray ανά σταθμό).</li>
        <li>Κρατήστε αντίγραφο του <span class="mono">storage/app.key</span> — χωρίς αυτό δεν ανακτώνται οι αποθηκευμένοι κωδικοί.</li>
      </ul>
      <a class="btn primary lg" href="/login">Σύνδεση <?= icon('arrow-r', 17) ?></a>
    </div>
  </main>
</div>
<script>
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-copy]'); if (!b) { return; }
  var t = document.querySelector(b.getAttribute('data-copy')).textContent;
  (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () { b.lastChild.textContent = ' Αντιγράφηκε'; }, function () {
    var r = document.createRange(); r.selectNodeContents(document.querySelector(b.getAttribute('data-copy'))); getSelection().removeAllRanges(); getSelection().addRange(r);
  });
});
</script>
