<div class="set-pane" id="pane-help">
  <h2>Τεκμηρίωση</h2>
  <p class="lead">Το εγχειρίδιο χρήσης και η παρουσίαση των δυνατοτήτων της εφαρμογής σε PDF. Οι σύνδεσμοι ανοίγουν για κάθε συνδεδεμένο χρήστη, οπότε μπορείτε να τους στείλετε στην ομάδα.</p>
  <?php foreach ([
      'manual' => ['Εγχειρίδιο χρήσης', 'Βήμα προς βήμα για κάθε οθόνη: picking, εκτέλεση, απόθεμα, απογραφή, παραλαβή, ρυθμίσεις, πλήκτρα, προβλήματα και δικαιώματα.'],
      'features' => ['Δυνατότητες της εφαρμογής', 'Παρουσίαση για πελάτες και συνεργάτες: τι κάνει η εφαρμογή, σύνδεση με SoftOne, μεταφορείς, AI, ασφάλεια.'],
  ] as $hd => [$ht, $hs]): $hp = \App\Controllers\HelpController::path($hd); ?>
  <section class="card">
    <div class="card-h"><?= icon('orders') ?><div class="h-t"><b><?= e($ht) ?></b><small><?= e($hs) ?></small></div><div class="grow"></div>
      <?php if ($hp): ?>
        <span class="muted hide-m" style="font-weight:500"><?= number_format(filesize($hp) / 1048576, 1, ',', '') ?> MB · <?= e(date('d/m/Y', filemtime($hp))) ?></span>
        <button type="button" class="btn sm" data-help-view="<?= $hd ?>"><?= icon('eye', 15) ?> Προβολή</button>
        <a class="btn sm" href="/help/<?= $hd ?>" target="_blank" rel="noopener"><span>Νέα καρτέλα</span></a>
        <a class="btn sm ghost" href="/help/<?= $hd ?>?dl=1"><?= icon('download', 15) ?><span class="hide-m"> Λήψη</span></a>
      <?php else: ?><span class="muted">Δεν υπάρχει σε αυτή την εγκατάσταση</span><?php endif; ?>
    </div>
    <div class="help-view" data-help-frame="<?= $hd ?>" hidden></div>
  </section>
  <?php endforeach; ?>
  <style>.help-view iframe{display:block;width:100%;height:78vh;border:0;border-top:1px solid var(--line, #e5e7eb)}</style>
  <script>
  document.querySelectorAll('[data-help-view]').forEach(function (b) {
    b.addEventListener('click', function () {
      var box = document.querySelector('[data-help-frame="' + b.dataset.helpView + '"]');
      if (!box.firstChild) { box.innerHTML = '<iframe title="PDF" src="/help/' + b.dataset.helpView + '"></iframe>'; }
      box.hidden = !box.hidden;
    });
  });
  </script>
</div>
