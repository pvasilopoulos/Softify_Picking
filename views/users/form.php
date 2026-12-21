<?php
use App\Core\Auth;
use App\Core\Perms;
use App\Core\Sessions;

$roles = Auth::roles();
$curRole = $u['role'] ?? 'picker';
$canRoles = can('roles.manage');
$locked = $u && $u['locked_until'] && strtotime((string) $u['locked_until']) > time();
$nPerms = count(Perms::all());
$nOver = count($overrides);
$hue = $u ? crc32((string) $u['username']) % 360 : 210;
$isMe = $u && (int) $u['id'] === Auth::id();
$pwAge = $u && $u['password_changed_at'] ? (int) floor((time() - strtotime((string) $u['password_changed_at'])) / 86400) : null;
$pwTxt = $pwAge === null ? "ορισμένος" : ($pwAge === 0 ? "σήμερα" : ($pwAge === 1 ? "χθες" : "πριν " . $pwAge . " ημ."));
if (!$u) {
    $state = ['', 'Νέος λογαριασμός'];
} elseif (!$u['active']) {
    $state = ['', 'Ανενεργός'];
} elseif ($locked) {
    $state = ['bad', 'Κλειδωμένος'];
} elseif ($u['must_change']) {
    $state = ['warn', 'Αλλαγή κωδικού'];
} else {
    $state = ['ok', 'Ενεργός'];
}
?>
<div class="topbar"><a class="btn ghost sm rl-back" href="/users" aria-label="Πίσω στους χρήστες" title="Πίσω στους χρήστες"><?= icon('arrow-r', 16) ?></a>
  <div><h1><?= $u ? e($u['name']) : 'Νέος χρήστης' ?></h1><div class="sub"><?= $u ? '<span class="mono">' . e($u['username']) . '</span> · ' . e(Auth::roleLabel($u['role'])) : 'Δημιουργία λογαριασμού για την ομάδα' ?></div></div>
  <div class="grow"></div>
  <?php if ($u && can('audit.view')): ?><a class="btn" href="/audit?user=<?= (int) $u['id'] ?>&from=<?= date('Y-m-d', strtotime('-30 days')) ?>"><?= icon('activity', 16) ?><span class="hide-m">Ενέργειες</span></a><?php endif; ?>
</div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="uf-grid">
  <form method="post" action="/users" class="settings uf-form" autocomplete="off" id="userForm">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($u['id'] ?? 0) ?>">

    <?php if ($locked): ?><div class="flash warning"><?= icon('lock', 17) ?><span><b>Ο λογαριασμός είναι κλειδωμένος έως <?= e(dt($u['locked_until'], 'H:i')) ?></b> μετά από <?= (int) $u['failed_logins'] ?> αποτυχημένες προσπάθειες. Με την αποθήκευση ξεκλειδώνει (επιλογή «Ξεκλείδωμα» παρακάτω).</span></div><?php endif; ?>

    <section class="card" id="uf-info">
      <div class="card-h"><?= icon('id') ?><div class="h-t"><b>Στοιχεία</b><small>Πώς εμφανίζεται και πώς συνδέεται ο χρήστης</small></div></div>
      <div class="fgrid uf-2">
        <label class="f"><span>Ονοματεπώνυμο</span><input class="input" name="name" value="<?= e($u['name'] ?? '') ?>" required data-uf-name <?= $u ? '' : 'autofocus' ?>></label>
        <label class="f"><span>Όνομα χρήστη</span><input class="input mono" name="username" value="<?= e($u['username'] ?? '') ?>" required autocapitalize="none" spellcheck="false" pattern="[A-Za-z0-9._\-]{3,40}" data-uf-user>
          <small class="uf-hint" data-uf-user-hint>3–40 λατινικοί χαρακτήρες, αριθμοί ή . _ -</small></label>
        <label class="f"><span>Λογαριασμός Microsoft <em class="muted">email / UPN</em></span>
          <input class="input mono" type="email" name="email" value="<?= e($u['email'] ?? '') ?>" placeholder="onoma@εταιρεία.gr" autocapitalize="none" spellcheck="false">
          <small class="uf-hint"><?php if (!empty($u['ms_oid'])): ?>Συνδεδεμένος με <?= e((string) $u['ms_upn']) ?> · <label style="display:inline-flex;gap:5px;align-items:center;cursor:pointer"><input type="checkbox" name="ms_unlink" value="1"> αποσύνδεση</label><?php else: ?>Για «Σύνδεση με Microsoft»: συνδέεται αυτόματα στην πρώτη είσοδο.<?php endif; ?></small></label>
      </div>
    </section>

    <section class="card" id="uf-role">
      <div class="card-h"><?= icon('shield') ?><div class="h-t"><b>Ρόλος</b><small>Ο ρόλος καθορίζει τι βλέπει και τι κάνει ο χρήστης</small></div><?php if ($canRoles): ?><a class="btn sm ghost" href="/roles">Διαχείριση ρόλων →</a><?php endif; ?></div>
      <div class="role-pick uf-roles">
        <?php foreach ($roles as $k => [$l, $perms]): $cnt = $perms === ['*'] ? $nPerms : count($perms); ?>
          <label><input type="radio" name="role" value="<?= e($k) ?>" data-perms="<?= e(json_encode($perms)) ?>" <?= $curRole === $k ? 'checked' : '' ?>>
            <span class="uf-role-b"><b><?= e($l) ?></b><small><?= $perms === ['*'] ? 'Όλα τα δικαιώματα' : $cnt . ' από ' . $nPerms . ' δικαιώματα' ?></small>
              <span class="uf-meter"><i style="width:<?= round(100 * $cnt / max(1, $nPerms)) ?>%"></i></span></span></label>
        <?php endforeach; ?>
      </div>
    </section>

    <section class="card" id="uf-perms">
      <div class="card-h"><?= icon('key') ?><div class="h-t"><b>Δικαιώματα χρήστη</b><small>Εξαιρέσεις από τον ρόλο, μόνο για αυτόν τον χρήστη</small></div>
        <span class="uf-eff" data-uf-eff></span></div>
      <div class="uf-admin-note" data-uf-admin hidden><?= icon('info', 16) ?><span>Ο ρόλος Διαχειριστή έχει πάντα όλα τα δικαιώματα· οι εξαιρέσεις δεν εφαρμόζονται.</span></div>
      <div class="uf-perm-body" data-uf-permbody>
        <?php if (!$canRoles): ?><div class="uf-note"><?= icon('lock', 14) ?> Εξαιρέσεις δικαιωμάτων αλλάζουν μόνο χρήστες με δικαίωμα «Διαχείριση ρόλων».</div><?php endif; ?>
        <div class="s1-tools uf-ptools">
          <div class="s1-f" data-uf-pf>
            <button type="button" data-f="all" class="on">Όλα</button>
            <button type="button" data-f="has">Ενεργά</button>
            <button type="button" data-f="exc">Εξαιρέσεις <i data-uf-nexc><?= $nOver ?></i></button>
          </div>
          <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Αναζήτηση δικαιώματος…" data-uf-pq></label>
          <?php if ($canRoles): ?><button type="button" class="btn sm ghost" data-uf-pclear <?= $nOver ? '' : 'disabled' ?>><?= icon('undo', 14) ?> Όλα όπως ο ρόλος</button><?php endif; ?>
        </div>
        <div class="tbl-wrap"><table class="tbl perm-tbl uf-ptbl">
          <thead><tr><th>Δικαίωμα</th><th class="c">Ρόλος</th><th>Για αυτόν τον χρήστη</th><th class="c">Τελικό</th></tr></thead>
          <tbody>
          <?php foreach (Perms::catalog() as $m => [$ml, $perms]): ?>
            <tr class="perm-mod" data-mod="<?= e($m) ?>"><td colspan="4"><b><?= e($ml) ?></b> <small class="muted" data-mod-n></small></td></tr>
            <?php foreach ($perms as $p => $pl): $ov = array_key_exists($p, $overrides) ? ($overrides[$p] ? 'allow' : 'deny') : ''; ?>
              <tr class="uf-p" data-p="<?= e($p) ?>" data-mod-of="<?= e($m) ?>" data-q="<?= e(mb_strtolower($pl . ' ' . $p . ' ' . $ml)) ?>">
                <td><?= e($pl) ?> <small class="muted mono"><?= e($p) ?></small></td>
                <td class="c" data-role-has="<?= e($p) ?>">—</td>
                <td><div class="seg sm uf-seg" role="radiogroup" aria-label="<?= e($pl) ?>">
                  <?php foreach (["" => ["Ρόλος", "Όπως ο ρόλος"], "allow" => ["✓ Ναι", "Επιτρέπεται πάντα για αυτόν τον χρήστη"], "deny" => ["✕ Όχι", "Απαγορεύεται πάντα για αυτόν τον χρήστη"]] as $v => [$sl, $st]): ?>
                    <label class="sg-<?= $v ?: 'role' ?>" title="<?= e($st) ?>"><input type="radio" class="uf-ov" name="perm[<?= e($p) ?>]" value="<?= $v ?>" <?= $ov === $v ? 'checked' : '' ?> <?= $canRoles ? '' : 'disabled' ?>><span><?= $sl ?><?= $v === '' ? ' <i data-rv></i>' : '' ?></span></label>
                  <?php endforeach; ?>
                </div></td>
                <td class="c" data-eff>—</td>
              </tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
            <tr class="uf-pempty" hidden><td colspan="4" class="muted c">Κανένα δικαίωμα με αυτά τα κριτήρια.</td></tr>
          </tbody>
        </table></div>
      </div>
    </section>

    <section class="card" id="uf-sec">
      <div class="card-h"><?= icon('lock') ?><div class="h-t"><b>Σύνδεση & ασφάλεια</b><small>Κωδικός για υπολογιστή, PIN για PDA / κινητό</small></div></div>
      <div class="fgrid uf-2">
        <label class="f"><span>Κωδικός <?= $u ? '<em class="muted">' . ($u['password_hash'] ? 'ορισμένος' . ($pwAge !== null ? ' · ' . $pwTxt : '') . ' · κενό = χωρίς αλλαγή' : 'δεν έχει οριστεί') . '</em>' : '' ?></span>
          <span class="uf-pw"><input class="input" type="password" name="password" autocomplete="new-password" minlength="8" data-uf-pw><button type="button" class="uf-eye" data-uf-eye aria-label="Εμφάνιση"><?= icon('eye', 15) ?></button></span>
          <span class="uf-rules" data-uf-rules hidden><i data-r="len">≥ 8 χαρακτήρες</i><i data-r="let">γράμματα</i><i data-r="num">αριθμοί</i><i data-r="usr">χωρίς το όνομα χρήστη</i></span></label>
        <label class="f"><span>PIN για PDA / κινητό <?= $u ? '<em class="muted">' . ($u['pin_hash'] ? 'ορισμένο · κενό = χωρίς αλλαγή' : 'δεν έχει οριστεί') . '</em>' : '' ?></span>
          <span class="uf-pw"><input class="input mono" type="password" name="pin" inputmode="numeric" pattern="\d{4,8}" maxlength="8" autocomplete="off" data-uf-pin><button type="button" class="uf-eye" data-uf-eye aria-label="Εμφάνιση"><?= icon('eye', 15) ?></button></span>
          <span class="uf-rules" data-uf-pinrules hidden><i data-r="len">4–8 ψηφία</i><i data-r="easy">όχι εύκολο (1111, 1234)</i></span></label>
        <label class="f"><span>Προεπιλεγμένος σταθμός εργασίας <em class="muted">εκτυπωτές</em></span><select class="select" name="workstation_id"><option value="">— Κανένας —</option><?php foreach (\App\Services\Workstations::all() as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (int) ($u['workstation_id'] ?? 0) === (int) $w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?></select></label>
      </div>
      <div class="uf-toggles">
        <label class="f toggle"><input type="checkbox" name="active" value="1" <?= !$u || $u['active'] ? 'checked' : '' ?> <?= $isMe ? 'data-uf-self' : '' ?>><span><b>Ενεργός</b><small>Οι ανενεργοί χρήστες δεν μπορούν να συνδεθούν· με την απενεργοποίηση αποσυνδέονται αμέσως.</small></span></label>
        <label class="f toggle"><input type="checkbox" name="must_change" value="1" <?= !$u || $u['must_change'] ? 'checked' : '' ?>><span><b>Αλλαγή κωδικού στην επόμενη σύνδεση</b><small>Ο χρήστης ορίζει δικό του κωδικό/PIN πριν δουλέψει.</small></span></label>
        <?php if ($u): ?>
          <label class="f toggle"><input type="checkbox" name="logout_all" value="1"><span><b>Αποσύνδεση από όλα τα τερματικά</b><small>Κλείνει όλες τις ενεργές συνδέσεις του χρήστη με την αποθήκευση<?= $stats['online'] ? ' (τώρα: ' . $stats['online'] . ')' : '' ?>.</small></span></label>
          <?php if ($locked): ?><label class="f toggle uf-unlock"><input type="checkbox" name="unlock" value="1" checked><span><b>Ξεκλείδωμα λογαριασμού</b><small>Κλειδώθηκε μετά από αποτυχημένες προσπάθειες, έως <?= e(dt($u['locked_until'], 'H:i')) ?>.</small></span></label><?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="f-hint">Μετά από <?= Auth::MAX_FAILS ?> λάθος προσπάθειες ο λογαριασμός κλειδώνει για <?= Auth::LOCK_MIN ?> λεπτά. Αλλαγή κωδικού ή PIN αποσυνδέει τον χρήστη από τα τερματικά του.</div>
    </section>

    <div class="save-row uf-save">
      <span class="save-state" data-uf-state><?= $u ? 'Καμία αλλαγή' : 'Συμπληρώστε τα στοιχεία' ?></span>
      <button type="button" class="btn ghost" data-uf-undo hidden><?= icon('undo', 15) ?> Αναίρεση</button>
      <button class="btn primary lg" data-uf-submit><?= icon('check', 17) ?> <?= $u ? 'Αποθήκευση' : 'Δημιουργία χρήστη' ?> <kbd>Ctrl S</kbd></button>
    </div>
  </form>

  <aside class="uf-side">
    <section class="card uf-prof">
      <span class="avatar uf-av" style="--h:<?= $hue ?>" data-uf-av><?= e($u ? mb_strtoupper(mb_substr($u['name'], 0, 1)) : '?') ?><?php if ($stats['online']): ?><i class="us-dot"></i><?php endif; ?></span>
      <b class="uf-pn" data-uf-pn><?= e($u['name'] ?? 'Νέος χρήστης') ?></b>
      <span class="mono muted" data-uf-pu><?= e($u['username'] ?? '—') ?></span>
      <div class="uf-badges"><span class="badge <?= $state[0] ?>"><?= e($state[1]) ?></span><span class="badge brand" data-uf-prole><?= e(Auth::roleLabel($curRole)) ?></span><?= $isMe ? '<span class="badge">εσείς</span>' : '' ?></div>
      <?php if ($u): ?>
        <div class="uf-stats">
          <div><b class="num"><?= $stats['today'] ?></b><small>σήμερα</small></div>
          <div><b class="num"><?= $stats['d7'] ?></b><small>7 ημέρες</small></div>
          <div><b class="num"><?= $stats['d30'] ?></b><small>30 ημέρες</small></div>
        </div>
        <small class="muted uf-stats-l">Εκτελέσεις παραγγελιών<?= $stats['picks30'] ? ' · ' . $stats['picks30'] . ' ολοκληρωμένα picking (30 ημ.)' : '' ?></small>
        <dl class="uf-dl">
          <dt>Σύνδεση</dt><dd><?= $stats['online'] ? '<span class="us-live"><span class="dot"></span> Συνδεδεμένος' . ($stats['online'] > 1 ? ' σε ' . $stats['online'] . ' τερματικά' : '') . '</span>' : e($u['last_login_at'] ? ago($u['last_login_at']) : 'ποτέ') ?></dd>
          <dt>Τελευταία ενέργεια</dt><dd><?= e($stats['last_at'] ? ago($stats['last_at']) : '—') ?></dd>
          <dt>Κωδικός</dt><dd><?= $u['password_hash'] ? $pwTxt : '<span class="muted">—</span>' ?><?= $pwAge !== null && $pwAge > 180 ? ' <span class="badge warn">παλιός</span>' : '' ?></dd>
          <dt>PIN</dt><dd><?= $u['pin_hash'] ? 'ορισμένο' : '<span class="muted">—</span>' ?></dd>
          <dt>Εξαιρέσεις</dt><dd data-uf-pexc><?= $nOver ?: '—' ?></dd>
          <dt>Δημιουργήθηκε</dt><dd><?= e(dt($u['created_at'], 'd/m/Y')) ?></dd>
        </dl>
      <?php else: ?>
        <ol class="uf-steps" data-uf-steps>
          <li data-s="name">Ονοματεπώνυμο</li>
          <li data-s="user">Όνομα χρήστη</li>
          <li data-s="role">Ρόλος</li>
          <li data-s="secret">Κωδικός ή PIN</li>
        </ol>
        <small class="muted">Το όνομα χρήστη προτείνεται αυτόματα από το ονοματεπώνυμο· μπορείτε να το αλλάξετε.</small>
      <?php endif; ?>
    </section>

    <nav class="card uf-toc">
      <a href="#uf-info"><?= icon('id', 14) ?> Στοιχεία</a>
      <a href="#uf-role"><?= icon('shield', 14) ?> Ρόλος</a>
      <a href="#uf-perms"><?= icon('key', 14) ?> Δικαιώματα <i data-uf-tocexc><?= $nOver ?: '' ?></i></a>
      <a href="#uf-sec"><?= icon('lock', 14) ?> Σύνδεση & ασφάλεια</a>
      <?php if ($sessions): ?><a href="#uf-sess"><?= icon('monitor', 14) ?> Συνδέσεις</a><?php endif; ?>
      <?php if ($recent): ?><a href="#uf-act"><?= icon('activity', 14) ?> Πρόσφατες ενέργειες</a><?php endif; ?>
    </nav>
  </aside>
  </div>

  <?php if ($sessions || $recent): ?>
  <div class="uf-below">
    <?php if ($sessions): ?>
    <section class="card" id="uf-sess">
      <div class="card-h"><?= icon('monitor') ?><div class="h-t"><b>Πρόσφατες συνδέσεις</b><small>Τελευταίες <?= count($sessions) ?></small></div><?php if (can('sessions.manage')): ?><a class="btn sm ghost" href="/sessions">Όλες →</a><?php endif; ?></div>
      <ul class="uf-tl">
        <?php foreach ($sessions as $s): $on = $s['ended_at'] === null; ?>
          <li class="<?= $on ? 'on' : '' ?>"><i></i><div>
            <b><?= e($s['terminal_name'] ?? 'Άγνωστο τερματικό') ?></b> <?= $on ? '<span class="badge ok">Ενεργή · ' . e(ago($s['last_seen'])) . '</span>' : '' ?>
            <small class="muted"><?= e(dt($s['started_at'], 'd/m H:i')) ?><?= !$on ? ' → ' . e(dt($s['ended_at'], 'H:i')) . ' · ' . e(Sessions::endReasonText($s['end_reason'])) : '' ?><?= $s['ip'] ? ' · <span class="mono">' . e($s['ip']) . '</span>' : '' ?></small>
          </div></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
    <?php if ($recent): ?>
    <section class="card" id="uf-act">
      <div class="card-h"><?= icon('activity') ?><div class="h-t"><b>Πρόσφατες ενέργειες</b><small>Από το audit log</small></div><a class="btn sm ghost" href="/audit?user=<?= (int) $u['id'] ?>&from=<?= date('Y-m-d', strtotime('-30 days')) ?>">Όλες →</a></div>
      <ul class="uf-tl">
        <?php foreach ($recent as $r): $lv = (string) ($r['level'] ?? 'info'); ?>
          <li class="lv-<?= e($lv) ?>"><i></i><div>
            <b><?= e($r['summary'] ?: $r['type']) ?></b>
            <small class="muted"><?= e(dt($r['at'], 'd/m H:i')) ?> · <span class="mono"><?= e($r['type']) ?><?= $r['ref'] !== null ? ' · ' . e($r['ref']) : '' ?></span></small>
          </div></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<script>
(function () {
  var form = document.getElementById('userForm'), isNew = <?= $u ? 'false' : 'true' ?>;
  var $ = function (s, r) { return (r || document).querySelector(s); }, $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var ICON_OK = '<span class="uf-yes">✓</span>', ICON_NO = '<span class="uf-no">—</span>';
  var nameI = $('[data-uf-name]'), userI = $('[data-uf-user]'), pwI = $('[data-uf-pw]'), pinI = $('[data-uf-pin]');

  // ---- Δικαιώματα: ρόλος → τελικό αποτέλεσμα ----
  var pf = 'all', pq = '';
  function role() { return $('input[name=role]:checked'); }
  function ovOf(tr) { var c = $('.uf-ov:checked', tr); return c ? c.value : ''; }
  function perms() {
    var r = role(); if (!r) { return; }
    var list = JSON.parse(r.dataset.perms || '[]'), all = list.indexOf('*') >= 0, eff = 0, tot = 0, exc = 0;
    $('[data-uf-admin]').hidden = !all; $('[data-uf-permbody]').hidden = all;
    $('[data-uf-prole]').textContent = r.parentNode.querySelector('b').textContent;
    $$('.uf-p').forEach(function (tr) {
      var p = tr.dataset.p, has = all || list.indexOf(p) >= 0, ov = ovOf(tr), fin = ov === 'allow' ? true : ov === 'deny' ? false : has;
      if (all) { fin = true; }
      tot++; if (fin) { eff++; } if (ov) { exc++; }
      $('[data-role-has]', tr).innerHTML = has ? ICON_OK : ICON_NO;
      var rv = $('[data-rv]', tr); rv.textContent = has ? '✓' : '✕'; rv.className = has ? 'y' : 'n';
      var e = $('[data-eff]', tr); e.innerHTML = fin ? '<span class="badge ok">✓</span>' : '<span class="badge">✕</span>';
      tr.classList.toggle('ov-allow', ov === 'allow'); tr.classList.toggle('ov-deny', ov === 'deny');
      tr.classList.toggle('ov-moot', !!ov && (ov === 'allow') === has);
      tr.dataset.fin = fin ? 1 : 0;
    });
    $('[data-uf-eff]').innerHTML = all ? '<b>Όλα</b> τα δικαιώματα' : '<b class="num">' + eff + '</b> από ' + tot + ' δικαιώματα' + (exc ? ' · <b class="num">' + exc + '</b> εξαιρ.' : '');
    $('[data-uf-nexc]').textContent = exc;
    var toc = $('[data-uf-tocexc]'); if (toc) { toc.textContent = exc || ''; }
    var pe = $('[data-uf-pexc]'); if (pe) { pe.textContent = exc || '—'; }
    var cl = $('[data-uf-pclear]'); if (cl) { cl.disabled = !exc; }
    pfilter();
  }
  function pfilter() {
    var shown = 0, mods = {};
    $$('.uf-p').forEach(function (tr) {
      var ov = ovOf(tr);
      var ok = (pf === 'all' || (pf === 'has' ? tr.dataset.fin === '1' : !!ov)) && (!pq || tr.dataset.q.indexOf(pq) >= 0);
      tr.hidden = !ok; if (ok) { shown++; }
      var m = mods[tr.dataset.modOf] = mods[tr.dataset.modOf] || { n: 0, on: 0, t: 0 };
      m.t++; if (tr.dataset.fin === '1') { m.on++; } if (ok) { m.n++; }
    });
    $$('.perm-mod').forEach(function (tr) { var m = mods[tr.dataset.mod] || { n: 0, on: 0, t: 0 }; tr.hidden = !m.n; $('[data-mod-n]', tr).textContent = m.on + '/' + m.t; });
    $('.uf-pempty').hidden = shown > 0;
    $$('[data-uf-pf] button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === pf); });
  }
  $$('input[name=role]').forEach(function (r) { r.addEventListener('change', perms); });
  $$('.uf-ov').forEach(function (s) { s.addEventListener('change', perms); });
  $$('[data-uf-pf] button').forEach(function (b) { b.addEventListener('click', function () { pf = b.dataset.f; pfilter(); }); });
  $('[data-uf-pq]').addEventListener('input', function (e) { pq = e.target.value.trim().toLowerCase(); pfilter(); });
  var clr = $('[data-uf-pclear]'); if (clr) { clr.addEventListener('click', function () { $$('.uf-ov[value=""]').forEach(function (s) { s.checked = true; }); perms(); scan(); }); }

  // ---- Όνομα χρήστη: πρόταση από ονοματεπώνυμο (νέος χρήστης) ----
  var GR = { 'α':'a','ά':'a','β':'v','γ':'g','δ':'d','ε':'e','έ':'e','ζ':'z','η':'i','ή':'i','θ':'th','ι':'i','ί':'i','ϊ':'i','ΐ':'i','κ':'k','λ':'l','μ':'m','ν':'n','ξ':'x','ο':'o','ό':'o','π':'p','ρ':'r','σ':'s','ς':'s','τ':'t','υ':'y','ύ':'y','ϋ':'y','ΰ':'y','φ':'f','χ':'ch','ψ':'ps','ω':'o','ώ':'o' };
  var userTouched = !isNew || userI.value !== '';
  function suggest(n) {
    var parts = n.toLowerCase().trim().split(/\s+/).filter(Boolean).map(function (w) { return w.replace(/ο[υύ]/g, 'ou').replace(/[αά][υύ]/g, 'av').replace(/[εέ][υύ]/g, 'ev').split('').map(function (c) { return GR[c] !== undefined ? GR[c] : c; }).join('').replace(/[^a-z0-9]/g, ''); }).filter(Boolean);
    if (!parts.length) { return ''; }
    return parts.length > 1 ? parts[0].charAt(0) + '.' + parts[parts.length - 1] : parts[0];
  }
  nameI.addEventListener('input', function () {
    if (!userTouched) { userI.value = suggest(nameI.value).slice(0, 40); userCheck(); }
    $('[data-uf-pn]').textContent = nameI.value || 'Νέος χρήστης';
    var av = $('[data-uf-av]'); if (av && av.firstChild && av.firstChild.nodeType === 3) { av.firstChild.nodeValue = (nameI.value.trim().charAt(0) || '?').toUpperCase(); }
  });
  function userCheck() {
    var v = userI.value, h = $('[data-uf-user-hint]'), ok = /^[a-z0-9._-]{3,40}$/i.test(v);
    h.classList.toggle('bad', v !== '' && !ok); h.classList.toggle('ok', ok);
    h.textContent = v === '' ? '3–40 λατινικοί χαρακτήρες, αριθμοί ή . _ -' : ok ? '✓ Έγκυρο όνομα χρήστη' : 'Μόνο λατινικοί χαρακτήρες, αριθμοί ή . _ - (3–40)';
    $('[data-uf-pu]').textContent = v || '—';
  }
  userI.addEventListener('input', function () { userTouched = true; userCheck(); });

  // ---- Κωδικός / PIN: έλεγχος κανόνων και εμφάνιση ----
  function rules(box, map) { box.hidden = false; Object.keys(map).forEach(function (k) { var i = $('[data-r="' + k + '"]', box); i.className = map[k] ? 'ok' : 'bad'; }); }
  pwI.addEventListener('input', function () {
    var v = pwI.value, b = $('[data-uf-rules]');
    if (!v) { b.hidden = true; return; }
    rules(b, { len: v.length >= 8, let: /\p{L}/u.test(v), num: /\d/.test(v), usr: !userI.value || v.toLowerCase().indexOf(userI.value.toLowerCase()) < 0 });
  });
  pinI.addEventListener('input', function () {
    pinI.value = pinI.value.replace(/\D/g, '');
    var v = pinI.value, b = $('[data-uf-pinrules]');
    if (!v) { b.hidden = true; return; }
    rules(b, { len: /^\d{4,8}$/.test(v), easy: !/^(\d)\1+$/.test(v) && '0123456789'.indexOf(v) < 0 && '9876543210'.indexOf(v) < 0 });
  });
  $$('[data-uf-eye]').forEach(function (b) { b.addEventListener('click', function () { var i = b.previousElementSibling; i.type = i.type === 'password' ? 'text' : 'password'; b.classList.toggle('on', i.type === 'text'); }); });

  // ---- Βήματα (νέος χρήστης) ----
  function steps() {
    var s = $('[data-uf-steps]'); if (!s) { return; }
    var done = { name: nameI.value.trim() !== '', user: /^[a-z0-9._-]{3,40}$/i.test(userI.value), role: !!role(), secret: pwI.value !== '' || pinI.value !== '' };
    $$('li', s).forEach(function (li) { li.classList.toggle('ok', done[li.dataset.s]); });
  }

  // ---- Παρακολούθηση αλλαγών ----
  var init = {};
  function key(el) { return el.type === 'radio' ? el.name + '=' + el.value : el.name; }
  function val(el) { return el.type === 'checkbox' || el.type === 'radio' ? el.checked : el.value; }
  var fields = $$('input[name],select[name]', form).filter(function (el) { return el.type !== 'hidden'; });
  fields.forEach(function (el) { init[key(el)] = val(el); });
  var undo = $('[data-uf-undo]'), state = $('[data-uf-state]'), n = 0;
  function scan() {
    var boxes = {}; n = 0;
    fields.forEach(function (el) {
      if (el.name === 'unlock') { return; }
      var ch = val(el) !== init[key(el)];
      var box = el.closest('label') || el.closest('td');
      if (el.type === 'radio') { if (el.checked && ch) { n++; } box.classList.toggle('chg', el.checked && ch && !isNew); return; }
      if (ch) { n++; } if (box) { box.classList.toggle('chg', ch && !isNew); }
    });
    if (isNew) { state.textContent = 'Νέος λογαριασμός'; } else { state.textContent = n ? n + (n === 1 ? ' αλλαγή' : ' αλλαγές') + ' χωρίς αποθήκευση' : 'Καμία αλλαγή'; }
    state.classList.toggle('dirty', n > 0); undo.hidden = !n || isNew;
    var self = $('[data-uf-self]'); if (self && !self.checked) { state.textContent = 'Δεν μπορείτε να απενεργοποιήσετε τον εαυτό σας'; state.classList.add('bad'); } else { state.classList.remove('bad'); }
    steps();
  }
  form.addEventListener('input', scan); form.addEventListener('change', scan);
  undo.addEventListener('click', function () { location.reload(); });
  var submitting = false;
  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) { if (n && !submitting && !isNew) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); if (form.reportValidity()) { submitting = true; form.requestSubmit ? form.requestSubmit() : form.submit(); } } });

  // ---- Πλοήγηση ενοτήτων ----
  var toc = $$('.uf-toc a');
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (es) { es.forEach(function (en) { if (en.isIntersecting) { toc.forEach(function (a) { a.classList.toggle('on', a.getAttribute('href') === '#' + en.target.id); }); } }); }, { rootMargin: '-30% 0px -60% 0px' });
    toc.forEach(function (a) { var t = document.querySelector(a.getAttribute('href')); if (t) { io.observe(t); } });
  }

  perms(); userCheck(); scan();
})();
</script>
