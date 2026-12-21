<?php
/**
 * Menu builder: επεξεργασία ενός μενού με drag & drop.
 * Αριστερά παλέτα (σελίδες, ομάδα, σύνδεσμος, διαχωριστικό) · στη μέση το δέντρο (πλαϊνό / footer) · δεξιά ρυθμίσεις στοιχείου και ζωντανή προεπισκόπηση.
 * @var array $menu @var array $usage @var array $catalog @var list<string> $icons @var array $defaultSide @var array $defaultFoot
 * @var array $roles @var list<array> $users @var list<array> $versions
 */
use App\Core\Menu;

$iconSvg = [];
foreach ($icons as $n) {
    $iconSvg[$n] = icon($n, 16);
}
$boot = [
    'id' => $menu['id'], 'name' => $menu['name'], 'side' => $menu['side'], 'foot' => $menu['foot'], 'opts' => ['auto' => $menu['opts']['auto'], 'foot_desktop' => $menu['opts']['foot_desktop']],
    'catalog' => $catalog, 'icons' => $iconSvg, 'defaultSide' => $defaultSide, 'defaultFoot' => $defaultFoot,
    'maxDepth' => Menu::MAX_DEPTH, 'maxFoot' => Menu::MAX_FOOT,
    'versions' => $versions,
];
?>
<div class="topbar mb-top">
  <?= back_btn('/m/menus') ?>
  <div class="mb-title">
    <input class="mb-name" value="<?= e($menu['name']) ?>" maxlength="80" aria-label="Όνομα μενού" data-mb-name>
    <div class="sub"><span data-mb-status class="mb-status ok"><?= icon('check', 13) ?> Αποθηκευμένο</span>
      · <?= $usage['users'] ? (int) $usage['users'] . ($usage['users'] === 1 ? ' χρήστης το βλέπει' : ' χρήστες το βλέπουν') : 'δεν έχει ανατεθεί' ?> · <a href="/m/menus#assign">αναθέσεις</a></div>
  </div>
  <div class="grow"></div>
  <div class="mb-tb">
    <button type="button" class="btn sm" data-mb-undo title="Αναίρεση (Ctrl+Z)" aria-label="Αναίρεση" disabled><?= icon('undo', 15) ?></button>
    <button type="button" class="btn sm mb-redo" data-mb-redo title="Επανάληψη (Ctrl+Y)" aria-label="Επανάληψη" disabled><?= icon('undo', 15) ?></button>
    <button type="button" class="btn sm" data-mb-history title="Ιστορικό εκδόσεων"><?= icon('clock', 15) ?> Ιστορικό</button>
    <button type="button" class="btn sm" data-mb-help title="Συντομεύσεις πληκτρολογίου" aria-label="Συντομεύσεις">?</button>
    <button type="button" class="btn primary" data-mb-save title="Αποθήκευση (Ctrl+S)"><?= icon('check', 16) ?> Αποθήκευση</button>
  </div>
</div>
<div class="content mb-wrap">
  <?= partial('partials/flashes') ?>
  <div class="mb-grid">
    <!-- Παλέτα -->
    <aside class="card mb-pal" data-mb-pal aria-label="Στοιχεία για το μενού">
      <div class="mb-pal-h">
        <input class="input" type="search" placeholder="Αναζήτηση σελίδας…  ( / )" data-mb-search aria-label="Αναζήτηση σελίδας">
      </div>
      <div class="mb-pal-b" data-mb-palette></div>
      <div class="mb-pal-f muted"><?= icon('info', 13) ?> Σύρετε στο μενού ή κλικ για προσθήκη. Σύρετε ένα στοιχείο εδώ για να το αφαιρέσετε.</div>
    </aside>

    <!-- Δέντρο -->
    <section class="card mb-main">
      <div class="mb-main-h">
        <nav class="mb-tabs" role="tablist">
          <button type="button" role="tab" class="on" data-mb-tab="side"><?= icon('columns', 15) ?> Πλαϊνό μενού <span class="mb-cnt" data-mb-cnt="side"></span></button>
          <button type="button" role="tab" data-mb-tab="foot"><?= icon('phone', 15) ?> Footer <span class="mb-cnt" data-mb-cnt="foot"></span></button>
        </nav>
        <div class="grow"></div>
        <button type="button" class="btn sm ghost" data-mb-expand title="Ανάπτυξη / σύμπτυξη όλων"><?= icon('chevron', 14) ?> Όλα</button>
        <details class="mb-more">
          <summary class="btn sm ghost" aria-label="Περισσότερες ενέργειες"><?= icon('menu', 15) ?></summary>
          <div class="mb-more-m">
            <button type="button" class="mb-mi" data-mb-reset><?= icon('undo', 14) ?> Από το μενού της εφαρμογής</button>
            <button type="button" class="mb-mi" data-mb-addall><?= icon('plus', 14) ?> Πρόσθεσε όσες σελίδες λείπουν</button>
            <button type="button" class="mb-mi" data-mb-sort><?= icon('filter', 14) ?> Αλφαβητικά μέσα σε κάθε ομάδα</button>
            <button type="button" class="mb-mi danger" data-mb-clear><?= icon('trash', 14) ?> Άδειασμα</button>
          </div>
        </details>
      </div>
      <div class="mb-foot-mode" data-mb-footmode hidden></div>
      <div class="mb-tree-wrap" data-mb-treewrap tabindex="-1">
        <ul class="mb-tree" data-mb-root role="tree" aria-label="Δομή μενού"></ul>
      </div>
    </section>

    <!-- Ρυθμίσεις & προεπισκόπηση -->
    <aside class="mb-side">
      <div class="card mb-insp" data-mb-insp></div>
      <div class="card mb-prev">
        <div class="card-h"><?= icon('eye', 16) ?> Προεπισκόπηση
          <div class="grow"></div>
          <select class="select sm" data-mb-as aria-label="Προβολή ως">
            <option value="me">Ως εσείς</option>
            <option value="all">Όλα τα δικαιώματα</option>
            <optgroup label="Ρόλος"><?php foreach ($roles as $code => [$label]): ?><option value="role:<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?></optgroup>
            <optgroup label="Χρήστης"><?php foreach ($users as $u): if (!(int) $u['active']) continue; ?><option value="user:<?= (int) $u['id'] ?>"><?= e($u['name']) ?></option><?php endforeach; ?></optgroup>
          </select>
        </div>
        <div class="mb-prev-b">
          <div class="mb-prev-side" data-menu-preview><nav class="nav" data-mb-prevnav></nav></div>
          <div class="mb-prev-foot" data-mb-prevfoot></div>
          <p class="mb-prev-note muted" data-mb-prevnote></p>
        </div>
      </div>
    </aside>
  </div>
</div>

<dialog class="mb-dlg mb-dlg-w" data-mb-histdlg>
  <h3><?= icon('clock', 18) ?> Ιστορικό εκδόσεων</h3>
  <p class="muted">Κάθε αποθήκευση κρατιέται (οι τελευταίες 30). Η φόρτωση μιας έκδοσης αλλάζει τον editor· ισχύει όταν πατήσετε Αποθήκευση.</p>
  <div class="mb-vers" data-mb-vers></div>
  <div class="mb-dlg-f"><button type="button" class="btn" onclick="this.closest('dialog').close()">Κλείσιμο</button></div>
</dialog>

<dialog class="mb-dlg" data-mb-helpdlg>
  <h3><?= icon('key', 18) ?> Συντομεύσεις</h3>
  <table class="mb-keys">
    <tr><td><kbd>↑</kbd> <kbd>↓</kbd></td><td>Επιλογή προηγούμενου / επόμενου</td></tr>
    <tr><td><kbd>Alt</kbd>+<kbd>↑</kbd> <kbd>↓</kbd></td><td>Μετακίνηση πάνω / κάτω</td></tr>
    <tr><td><kbd>Alt</kbd>+<kbd>→</kbd></td><td>Μέσα στην ομάδα από πάνω</td></tr>
    <tr><td><kbd>Alt</kbd>+<kbd>←</kbd></td><td>Έξω από την ομάδα</td></tr>
    <tr><td><kbd>←</kbd> <kbd>→</kbd></td><td>Σύμπτυξη / ανάπτυξη ομάδας</td></tr>
    <tr><td><kbd>Enter</kbd> ή <kbd>F2</kbd></td><td>Μετονομασία</td></tr>
    <tr><td><kbd>Ctrl</kbd>+<kbd>D</kbd></td><td>Διπλότυπο</td></tr>
    <tr><td><kbd>Delete</kbd></td><td>Αφαίρεση</td></tr>
    <tr><td><kbd>Ctrl</kbd>+<kbd>Z</kbd> / <kbd>Ctrl</kbd>+<kbd>Y</kbd></td><td>Αναίρεση / επανάληψη</td></tr>
    <tr><td><kbd>Ctrl</kbd>+<kbd>S</kbd></td><td>Αποθήκευση</td></tr>
    <tr><td><kbd>/</kbd></td><td>Αναζήτηση σελίδας</td></tr>
    <tr><td><kbd>Esc</kbd></td><td>Ακύρωση μεταφοράς</td></tr>
  </table>
  <div class="mb-dlg-f"><button type="button" class="btn" onclick="this.closest('dialog').close()">Κλείσιμο</button></div>
</dialog>

<script>window.MB = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;</script>
<?= partial('@menus/_builder_js') ?>
