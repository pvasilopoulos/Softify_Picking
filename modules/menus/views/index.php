<?php
/**
 * Menu builder: λίστα μενού, νέο από πρότυπο, εισαγωγή, αναθέσεις σε εταιρεία / ρόλους / χρήστες.
 * @var list<array> $menus @var array $usage @var array $assign @var array $roles @var list<array> $users @var list<array> $tenants
 */
use App\Core\Menu;
use Modules\Menus\Store;

$count = static function (array $nodes) use (&$count): array {
    $r = ['items' => 0, 'groups' => 0, 'links' => 0];
    foreach ($nodes as $x) {
        if ($x['t'] === 'group') {
            $r['groups']++;
            foreach ($count($x['items']) as $k => $v) {
                $r[$k] += $v;
            }
        } elseif ($x['t'] === 'item') {
            $r['items']++;
        } elseif ($x['t'] === 'link') {
            $r['links']++;
        }
    }
    return $r;
};
$byId = array_column($menus, null, 'id');
$menuOpts = static function (?int $cur, string $none) use ($menus): string {
    $h = '<option value="0">' . e($none) . '</option>';
    foreach ($menus as $m) {
        $h .= '<option value="' . $m['id'] . '"' . ($cur === $m['id'] ? ' selected' : '') . '>' . e($m['name']) . '</option>';
    }
    return $h;
};
$roleCount = [];
foreach ($users as $u) {
    if ((int) $u['active']) {
        $roleCount[$u['role']] = ($roleCount[$u['role']] ?? 0) + 1;
    }
}
?>
<div class="topbar">
  <?= back_btn('/settings') ?>
  <div><h1>Menu builder</h1><div class="sub">Δικά σας μενού για την πλαϊνή μπάρα και το footer · ανάθεση σε εταιρεία, ρόλους, χρήστες</div></div>
  <div class="grow"></div>
  <button type="button" class="btn" onclick="document.getElementById('mbImport').showModal()"><?= icon('upload', 16) ?> Εισαγωγή</button>
  <a class="btn primary" href="#new"><?= icon('plus', 16) ?> Νέο μενού</a>
</div>
<div class="content mb-index">
  <?= partial('partials/flashes') ?>

  <div class="mb-prio" aria-label="Ποιο μενού βλέπει κάθε χρήστης">
    <span class="mb-prio-h"><?= icon('info', 15) ?> Ποιο μενού βλέπει κάθε χρήστης</span>
    <span class="mb-step"><?= icon('user', 14) ?> Χρήστης</span><i>→</i><span class="mb-step"><?= icon('shield', 14) ?> Ρόλος</span><i>→</i><span class="mb-step"><?= icon('users', 14) ?> Όλη η εταιρεία</span><i>→</i><span class="mb-step muted"><?= icon('menu', 14) ?> Μενού εφαρμογής</span>
    <small class="muted">Ισχύει η πρώτη ανάθεση που βρεθεί. Τα μενού δείχνουν μόνο όσες σελίδες επιτρέπουν τα δικαιώματα του χρήστη.</small>
  </div>

  <?php if ($menus): ?>
  <div class="mb-cards">
    <?php foreach ($menus as $m):
        $c = $count($m['side']);
        $us = $usage[$m['id']] ?? ['users' => 0, 'roles' => [], 'tenant' => false]; ?>
      <div class="card mb-card">
        <a class="mb-card-main" href="/m/menus/<?= $m['id'] ?>">
          <span class="mb-card-ic"><?= icon('menu', 20) ?></span>
          <span class="mb-card-t"><b><?= e($m['name']) ?></b>
            <small class="muted"><?= $c['items'] ?> σελίδες · <?= $c['groups'] ?> ομάδες<?= $c['links'] ? ' · ' . $c['links'] . ' σύνδεσμοι' : '' ?> · footer: <?= $m['foot'] === null ? 'αυτόματο' : count($m['foot']) ?></small></span>
        </a>
        <div class="mb-card-use">
          <?php if ($us['tenant']): ?><span class="badge mb-b-ten"><?= icon('users', 12) ?> Όλη η εταιρεία</span><?php endif; ?>
          <?php foreach ($us['roles'] as $rc): ?><span class="badge mb-b-role"><?= icon('shield', 12) ?> <?= e($roles[$rc][0] ?? $rc) ?></span><?php endforeach; ?>
          <span class="badge<?= $us['users'] ? ' mb-b-on' : '' ?>"><?= icon('user', 12) ?> <?= $us['users'] ? $us['users'] . ($us['users'] === 1 ? ' χρήστης το βλέπει' : ' χρήστες το βλέπουν') : 'Δεν το βλέπει κανείς' ?></span>
        </div>
        <div class="mb-card-f">
          <small class="muted"><?= $m['updated_at'] ? 'Αλλαγή ' . e(date('d/m H:i', strtotime((string) $m['updated_at']))) : '' ?></small>
          <div class="grow"></div>
          <a class="btn sm primary" href="/m/menus/<?= $m['id'] ?>"><?= icon('edit', 14) ?> Επεξεργασία</a>
          <details class="mb-more">
            <summary class="btn sm" aria-label="Περισσότερα"><?= icon('menu', 14) ?></summary>
            <div class="mb-more-m">
              <form method="post" action="/m/menus/<?= $m['id'] ?>/duplicate"><?= csrf_field() ?><button class="mb-mi"><?= icon('copy', 14) ?> Αντίγραφο</button></form>
              <a class="mb-mi" href="/m/menus/<?= $m['id'] ?>/export"><?= icon('download', 14) ?> Εξαγωγή (JSON)</a>
              <?php if ($tenants): ?><button type="button" class="mb-mi" data-mb-copy="<?= $m['id'] ?>" data-name="<?= e($m['name']) ?>"><?= icon('link', 14) ?> Αντιγραφή σε εταιρείες…</button><?php endif; ?>
              <form method="post" action="/m/menus/<?= $m['id'] ?>/delete" onsubmit="return confirm('Διαγραφή του μενού «<?= e(addslashes($m['name'])) ?>»;\nΌσοι το έχουν θα δουν το επόμενο που τους αντιστοιχεί (ρόλος, εταιρεία ή μενού εφαρμογής).')"><?= csrf_field() ?><button class="mb-mi danger"><?= icon('trash', 14) ?> Διαγραφή</button></form>
            </div>
          </details>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="card" id="new">
    <div class="card-h"><?= icon('plus', 16) ?> <?= $menus ? 'Νέο μενού από πρότυπο' : 'Φτιάξτε το πρώτο σας μενού' ?> <span class="muted">· μετά το αλλάζετε όπως θέλετε με drag &amp; drop</span></div>
    <div class="mb-tpls">
      <?php foreach (Store::TEMPLATES as $k => [$name, $desc, $ic]): ?>
        <form method="post" action="/m/menus/new" class="mb-tpl">
          <?= csrf_field() ?><input type="hidden" name="template" value="<?= e($k) ?>">
          <button><span class="mb-tpl-ic"><?= icon($ic, 20) ?></span><b><?= e($name) ?></b><small class="muted"><?= e($desc) ?></small></button>
        </form>
      <?php endforeach; ?>
    </div>
  </div>

  <form method="post" action="/m/menus/assign" class="card mb-assign" id="assign" data-mb-assign>
    <?= csrf_field() ?>
    <div class="card-h"><?= icon('users', 16) ?> Αναθέσεις <span class="muted">· ποιος βλέπει ποιο μενού</span><div class="grow"></div>
      <button class="btn primary sm"><?= icon('check', 14) ?> Αποθήκευση αναθέσεων</button></div>
    <?php if (!$menus): ?>
      <p class="muted mb-pad">Φτιάξτε πρώτα ένα μενού. Μέχρι τότε όλοι βλέπουν το μενού της εφαρμογής.</p>
    <?php else: ?>
    <div class="mb-assign-grid">
      <div>
        <h4><?= icon('users', 15) ?> Όλη η εταιρεία</h4>
        <label class="f"><span>Μενού για όσους δεν έχουν ανάθεση σε ρόλο ή χρήστη</span>
          <select class="select" name="tenant" data-mb-tenant><?= $menuOpts($assign['tenant'], 'Μενού εφαρμογής (προεπιλογή)') ?></select></label>
        <h4 class="mb-mt"><?= icon('shield', 15) ?> Ρόλοι</h4>
        <table class="tbl mb-tbl">
          <tbody>
          <?php foreach ($roles as $code => [$label]): ?>
            <tr><td><b><?= e($label) ?></b><br><small class="muted"><?= (int) ($roleCount[$code] ?? 0) ?> ενεργοί χρήστες</small></td>
              <td><select class="select sm" name="role[<?= e($code) ?>]" data-mb-role="<?= e($code) ?>"><?= $menuOpts($assign['role'][$code] ?? null, '— από εταιρεία —') ?></select></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div>
        <h4><?= icon('user', 15) ?> Χρήστες <small class="muted">· εξαίρεση για συγκεκριμένους χρήστες</small></h4>
        <input class="input mb-usearch" type="search" placeholder="Αναζήτηση χρήστη…" data-mb-usearch>
        <div class="mb-users">
        <table class="tbl mb-tbl">
          <thead><tr><th>Χρήστης</th><th>Μενού</th><th>Βλέπει</th></tr></thead>
          <tbody>
          <?php foreach ($users as $u): ?>
            <tr data-mb-user data-role="<?= e($u['role']) ?>" data-q="<?= e(mb_strtolower($u['name'] . ' ' . $u['username'] . ' ' . ($roles[$u['role']][0] ?? ''))) ?>"<?= (int) $u['active'] ? '' : ' class="mb-off"' ?>>
              <td><b><?= e($u['name']) ?></b><br><small class="muted"><?= e($u['username']) ?> · <?= e($roles[$u['role']][0] ?? $u['role']) ?><?= (int) $u['active'] ? '' : ' · ανενεργός' ?></small></td>
              <td><select class="select sm" name="user[<?= (int) $u['id'] ?>]"><?= $menuOpts($assign['user'][(int) $u['id']] ?? null, '— από ρόλο —') ?></select></td>
              <td class="mb-eff" data-mb-eff></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
    </div>
    <?php endif; ?>
  </form>
</div>

<dialog id="mbImport" class="mb-dlg">
  <form method="post" action="/m/menus/import" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <h3><?= icon('upload', 18) ?> Εισαγωγή μενού</h3>
    <p class="muted">Αρχείο JSON από την «Εξαγωγή» του Menu builder, από αυτή ή άλλη εγκατάσταση.</p>
    <input type="file" name="file" accept=".json,application/json" class="input">
    <details><summary class="muted">ή επικόλληση JSON</summary><textarea class="input" name="json" rows="6" style="width:100%;height:auto;padding:10px"></textarea></details>
    <div class="mb-dlg-f"><button type="button" class="btn" onclick="this.closest('dialog').close()">Άκυρο</button><button class="btn primary"><?= icon('upload', 15) ?> Εισαγωγή</button></div>
  </form>
</dialog>

<?php if ($tenants): ?>
<dialog id="mbCopy" class="mb-dlg">
  <form method="post" action="">
    <?= csrf_field() ?>
    <h3><?= icon('link', 18) ?> Αντιγραφή «<span data-mb-copy-name></span>» σε εταιρείες</h3>
    <p class="muted">Δημιουργείται αντίγραφο του μενού σε κάθε εταιρεία που επιλέγετε. Οι σελίδες που δεν έχει μια εταιρεία (ανενεργά modules, δικαιώματα) απλώς δεν εμφανίζονται.</p>
    <div class="mb-tenants">
      <?php foreach ($tenants as $t): ?><label class="mb-chk"><input type="checkbox" name="tenants[]" value="<?= (int) $t['id'] ?>"> <?= e($t['name']) ?></label><?php endforeach; ?>
    </div>
    <label class="mb-chk"><input type="checkbox" name="as_default" value="1"> Και ως μενού όλης της εταιρείας</label>
    <div class="mb-dlg-f"><button type="button" class="btn" onclick="this.closest('dialog').close()">Άκυρο</button><button class="btn primary"><?= icon('copy', 15) ?> Αντιγραφή</button></div>
  </form>
</dialog>
<?php endif; ?>

<script>
(function () {
  var names = <?= json_encode(array_map(static fn($m) => $m['name'], $byId), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  // «Βλέπει»: ποιο μενού ισχύει για κάθε χρήστη με τις τρέχουσες επιλογές (χρήστης → ρόλος → εταιρεία → εφαρμογή)
  var f = document.querySelector('[data-mb-assign]');
  function eff() {
    if (!f) { return; }
    var ten = +(f.querySelector('[data-mb-tenant]') || {}).value || 0;
    f.querySelectorAll('[data-mb-user]').forEach(function (tr) {
      var own = +tr.querySelector('select').value || 0, rs = f.querySelector('[data-mb-role="' + tr.dataset.role + '"]'), role = rs ? +rs.value || 0 : 0;
      var id = own || role || ten, via = own ? 'δικό του' : (role ? 'από ρόλο' : (ten ? 'από εταιρεία' : ''));
      var c = tr.querySelector('[data-mb-eff]');
      c.innerHTML = id ? '<b></b><small class="muted"></small>' : '<span class="muted">Μενού εφαρμογής</span>';
      if (id) { c.querySelector('b').textContent = names[id] || '?'; c.querySelector('small').textContent = ' · ' + via; }
    });
  }
  if (f) { f.addEventListener('change', eff); eff(); }
  var s = document.querySelector('[data-mb-usearch]');
  if (s) {
    s.addEventListener('input', function () {
      var q = s.value.trim().toLowerCase();
      document.querySelectorAll('[data-mb-user]').forEach(function (tr) { tr.hidden = q !== '' && tr.dataset.q.indexOf(q) < 0; });
    });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-mb-copy]'); if (!b) { return; }
    var d = document.getElementById('mbCopy'); if (!d) { return; }
    d.querySelector('form').action = '/m/menus/' + b.dataset.mbCopy + '/copy';
    d.querySelector('[data-mb-copy-name]').textContent = b.dataset.name;
    d.showModal();
  });
  document.addEventListener('click', function (e) {   // κλείσιμο του μενού «⋯» με κλικ έξω
    document.querySelectorAll('details.mb-more[open]').forEach(function (d) { if (!d.contains(e.target)) { d.open = false; } });
  });
})();
</script>
