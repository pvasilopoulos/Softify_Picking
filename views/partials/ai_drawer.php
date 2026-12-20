<?php /** Βοηθός «Ρώτα το Softify»: κουμπί ✨ και πλαϊνό chat (κλείνει με Esc). @var bool $assistant */ ?>
<?php if ($assistant): ?>
<button type="button" class="ai-fab" data-ai-open title="Ρώτα το Softify (AI)" aria-label="Ρώτα το Softify"><?= icon('sparkles', 22) ?></button>
<aside class="ai-drawer" data-ai-drawer hidden aria-label="Βοηθός AI">
  <div class="ai-dh"><?= icon('sparkles', 18) ?><b>Ρώτα το Softify</b><span class="muted">AI · μόνο ανάγνωση</span><div class="grow"></div>
    <button type="button" class="btn ghost sm" data-ai-reset title="Νέα συζήτηση"><?= icon('undo', 14) ?></button>
    <button type="button" class="btn ghost sm" data-ai-close aria-label="Κλείσιμο"><?= icon('x', 14) ?></button></div>
  <div class="ai-log" data-ai-log>
    <div class="ai-hello">
      <p>Ρωτήστε για παραγγελίες, picking, απόθεμα, ελλείψεις, ομάδα ή SoftOne. Για παράδειγμα:</p>
      <?php foreach (['Πώς πάμε σήμερα;', 'Ποιες παραγγελίες ACS καθυστερούν πάνω από 2 μέρες;', 'Ποιες παραγγελίες έχουν έλλειψη χωρίς απόφαση;', 'Πόσα τεμάχια μάζεψε κάθε picker σήμερα;', 'Υπάρχουν σφάλματα με το SoftOne;'] as $ex): ?>
        <button type="button" class="ai-ex" data-ai-ex><?= e($ex) ?></button>
      <?php endforeach; ?>
    </div>
  </div>
  <form class="ai-in" data-ai-form>
    <textarea class="input" rows="2" maxlength="2000" placeholder="Γράψτε μια ερώτηση… (Enter για αποστολή)" data-ai-q></textarea>
    <button class="btn primary" data-ai-send aria-label="Αποστολή"><?= icon('arrow-r', 16) ?></button>
  </form>
  <small class="ai-foot muted">Οι απαντήσεις του AI μπορεί να έχουν λάθη· ελέγξτε τα κρίσιμα στοιχεία.</small>
</aside>
<?php endif; ?>
