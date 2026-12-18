<?php
/** Εταιρείες (tenants) — super admin. */
$v = static fn(string $k, string $d = '') => e((string) ($old[$k] ?? $d));
$nActive = count(array_filter($tenants, static fn($t) => (int) $t['active']));
$nLic = count(array_filter($tenants, static fn($t) => $t['license']['licensed']));
?>
<div class="topbar">
  <div>
    <h1>Εταιρείες</h1>
    <div class="sub">Multi-tenant · κάθε εταιρεία έχει δικά της δεδομένα, χρήστες, SoftOne, μεταφορείς και άδεια</div>
  </div>
  <div class="grow"></div>
  <a class="btn primary" href="#new"><?= icon('plus', 16) ?> Νέα εταιρεία</a>
</div>

<div class="content">
  <?= partial('partials/flashes') ?>

  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('users', 18) ?></span><div><small>Εταιρείες</small><b class="num"><?= count($tenants) ?></b></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Ενεργές</small><b class="num"><?= $nActive ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('key', 18) ?></span><div><small>Με άδεια</small><b class="num"><?= $nLic ?></b></div></div>
    <div class="kpi <?= $issuer['unlocked'] ? 'ok' : 'warn' ?>"><span class="kpi-ic"><?= icon('lock', 18) ?></span><div><small>Έκδοση αδειών<?= $issuer['unlocked'] ? ' · ' . (int) $issuer['minutes'] . '′' : '' ?> · <a href="/license#issuer">ρυθμίσεις</a></small><b class="kpi-txt"><?= $issuer['available'] ? ($issuer['unlocked'] ? 'Ξεκλείδωτη' : 'Κλειδωμένη') : 'Ανενεργή' ?></b></div></div>
  </div>

  <div class="tenants">
    <?php foreach ($tenants as $t): $L = $t['license']; $id = (int) $t['id']; ?>
      <section class="card tenant <?= (int) $t['active'] ? '' : 'off' ?>" id="t<?= $id ?>">
        <div class="tn-head">
          <span class="cav" style="--h:<?= crc32((string) $t['code']) % 360 ?>"><?= e(mb_strtoupper(mb_substr((string) $t['name'], 0, 1))) ?></span>
          <div class="tn-t">
            <b><?= e($t['name']) ?></b>
            <small>κωδικός εταιρείας <span class="mono chip-code"><?= e($t['code']) ?></span><?php if ((int) $t['is_super']): ?> · <span class="badge brand">super admin</span><?php endif; ?><?php if (!(int) $t['active']): ?> · <span class="badge bad">ανενεργή</span><?php endif; ?></small>
          </div>
          <div class="grow"></div>
          <button type="button" class="btn sm primary" data-tn-edit="<?= $id ?>"><?= icon('settings', 14) ?> Επεξεργασία</button>
          <?php if (!(int) $t['is_super']): ?>
            <form method="post" action="/tenants/<?= $id ?>" class="inline" onsubmit="return confirm(<?= e(json_encode((int) $t['active'] ? 'Απενεργοποίηση της εταιρείας; Οι χρήστες της θα αποσυνδεθούν.' : 'Ενεργοποίηση της εταιρείας;')) ?>)">
              <?= csrf_field() ?><input type="hidden" name="toggle" value="<?= (int) $t['active'] ? 0 : 1 ?>">
              <button class="btn sm <?= (int) $t['active'] ? 'danger-o' : '' ?>"><?= icon((int) $t['active'] ? 'x' : 'check', 14) ?> <?= (int) $t['active'] ? 'Απενεργοποίηση' : 'Ενεργοποίηση' ?></button>
            </form>
          <?php endif; ?>
        </div>

        <div class="tn-stats">
          <div><small>Χρήστες</small><b class="num"><?= (int) $t['n_users'] ?></b><span class="muted"><?= (int) $t['online'] ?> online</span></div>
          <div><small>Εκκρεμείς</small><b class="num"><?= (int) $t['n_open'] ?></b><span class="muted">συγχρ. <?= e($t['last_sync'] ? ago($t['last_sync']) : '—') ?></span></div>
          <div><small>SoftOne</small><b class="tn-s1"><?= $t['soft1'] !== '' ? e(parse_url($t['soft1'], PHP_URL_HOST) ?: $t['soft1']) : 'δοκιμαστικά' ?></b><span class="muted"><?= $t['soft1'] !== '' ? 'live' : 'demo' ?></span></div>
          <div><small>Άδεια</small>
            <?php if ($L['licensed']): ?><b><?= (int) $L['users'] ?> χρ. · <?= (int) $L['terminals'] ?> τερμ.</b><span class="<?= $L['grace'] ? 'warn-t' : 'muted' ?>"><?= $L['expires'] ? 'λήξη ' . e(date('d/m/Y', strtotime($L['expires']))) : 'χωρίς λήξη' ?></span>
            <?php else: ?><b class="bad-t">Χωρίς άδεια</b><span class="muted"><?= e($L['error'] ?? 'όρια δοκιμής') ?></span><?php endif; ?>
          </div>
        </div>

        <?php if (($issued['id'] ?? 0) === $id): ?>
          <div class="issued"><b>✓ Νέο κλειδί άδειας (εγκαταστάθηκε)</b>
            <textarea class="input mono key-out" id="tkey<?= $id ?>" rows="2" readonly><?= e($issued['key']) ?></textarea>
            <button type="button" class="btn sm" data-copy="#tkey<?= $id ?>"><?= icon('check', 14) ?> Αντιγραφή</button></div>
        <?php endif; ?>

        <details class="tn-more" id="tn-edit-<?= $id ?>">
          <summary><?= icon('chevron', 14) ?> Επεξεργασία: στοιχεία, εμφάνιση &amp; άδεια</summary>
          <div class="tn-grid">
            <form method="post" action="/tenants/<?= $id ?>" class="tn-form">
              <?= csrf_field() ?>
              <h4>Στοιχεία</h4>
              <label class="f"><span>Επωνυμία</span><input class="input" name="name" required maxlength="150" value="<?= e($t['name']) ?>"></label>
              <label class="f"><span>Κωδικός εταιρείας (στη σύνδεση)</span><input class="input mono" name="code" required pattern="[A-Za-z0-9][A-Za-z0-9_\-]{1,29}" value="<?= e($t['code']) ?>"></label>
              <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="255" value="<?= e((string) $t['note']) ?>"></label>
              <?php if ((int) $t['is_super']): ?><input type="hidden" name="active" value="1"><?php else: ?>
              <label class="f toggle"><input type="checkbox" name="active" value="1" <?= (int) $t['active'] ? 'checked' : '' ?>><span><b>Ενεργή</b><small>Ανενεργή = κανείς δεν συνδέεται, ο συγχρονισμός σταματά.</small></span></label><?php endif; ?>
              <div class="muted sm-t">Install ID <span class="mono"><?= e($t['install_id']) ?></span> · δημιουργήθηκε <?= e(dt($t['created_at'], 'd/m/Y')) ?></div>
              <div class="save-row"><button class="btn"><?= icon('check', 15) ?> Αποθήκευση</button></div>
            </form>

            <div class="tn-form tn-wide tn-users">
              <?php $tu = \App\Services\Tenants::users($id); $troles = \App\Services\Tenants::roles($id); ?>
              <h4>Χρήστες εταιρείας <span class="muted" style="font-weight:500"><?= count($tu) ?></span></h4>
              <div class="tn-ulist">
                <?php foreach ($tu as $x): $on = (int) $x['active'] === 1; $isMe = $id === \App\Core\Tenant::id() && (int) $x['id'] === \App\Core\Auth::id(); ?>
                  <div class="tn-u <?= $on ? '' : 'off' ?>">
                    <span class="cav sm" style="--h:<?= crc32((string) $x['username']) % 360 ?>"><?= e(mb_strtoupper(mb_substr((string) $x['name'], 0, 1))) ?></span>
                    <div class="tn-u-t"><b><?= e($x['name']) ?></b><small class="mono"><?= e($x['username']) ?></small></div><?php if (!empty($x['linked_from'])): ?><span class="badge info" title="Συνδέεται από άλλη εταιρεία (Πρόσβαση σε πολλές εταιρείες)">από άλλη εταιρεία</span><?php endif; ?>
                    <?php if ($isMe): ?><span class="badge brand"><?= e($x['role_label']) ?></span><?php else: ?>
                    <form method="post" action="/tenants/<?= $id ?>/users/<?= (int) $x['id'] ?>/role" class="inline" title="Ρόλος (δικαιώματα)">
                      <?= csrf_field() ?><select class="input sm" name="role" onchange="this.form.submit()" aria-label="Ρόλος του <?= e($x['username']) ?>">
                        <?php foreach ($troles as $rc => $rr): ?><option value="<?= e($rc) ?>" <?= $rc === $x['role'] ? 'selected' : '' ?>><?= e($rr[0]) ?></option><?php endforeach; ?>
                      </select>
                    </form><?php endif; ?>
                    <span class="badge <?= $on ? 'ok' : 'bad' ?>"><span class="dot"></span><?= $on ? 'Ενεργός' : 'Ανενεργός' ?></span>
                    <?php if ((int) $x['must_change']): ?><span class="badge warn" title="Θα αλλάξει στοιχεία στην επόμενη σύνδεση">αλλαγή κωδικού</span><?php endif; ?>
                    <div class="grow"></div>
                    <?php if ($isMe): ?><span class="muted sm-t">εσείς</span><?php else: ?>
                    <form method="post" action="/tenants/<?= $id ?>/users/<?= (int) $x['id'] ?>/active" class="inline" <?= $on ? 'onsubmit="return confirm(' . e(json_encode('Απενεργοποίηση του χρήστη ' . $x['username'] . '; Θα αποσυνδεθεί αμέσως.')) . ')"' : '' ?>>
                      <?= csrf_field() ?><input type="hidden" name="active" value="<?= $on ? 0 : 1 ?>">
                      <button class="btn sm <?= $on ? 'danger-o' : '' ?>"><?= icon($on ? 'x' : 'check', 13) ?> <?= $on ? 'Απενεργοποίηση' : 'Ενεργοποίηση' ?></button>
                    </form>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>

            <div class="tn-form tn-wide">
              <h4>Ρόλοι &amp; δικαιώματα</h4>
              <div class="tn-roles">
                <?php foreach ($troles as $rc => [$rl, $rp, $rs, $rn]): ?>
                  <a class="tn-role" href="/tenants/<?= $id ?>/roles/<?= e(rawurlencode($rc)) ?>">
                    <b><?= e($rl) ?></b>
                    <small><?= $rs ? 'όλα τα δικαιώματα' : count($rp) . ' δικαιώματα' ?> · <?= $rn ?> χρήστ<?= $rn === 1 ? 'ης' : 'ες' ?></small>
                    <span class="tn-role-go"><?= $rs ? icon('lock', 13) : icon('sliders', 13) ?></span>
                  </a>
                <?php endforeach; ?>
                <a class="tn-role add" href="/tenants/<?= $id ?>/roles/new"><b>+ Νέος ρόλος</b><small>με δικά του δικαιώματα</small></a>
              </div>
            </div>

            <form method="post" action="/tenants/<?= $id ?>/password" class="tn-form" autocomplete="off">
              <?= csrf_field() ?>
              <h4>Κωδικός &amp; PIN χρήστη</h4>
              
              <label class="f"><span>Χρήστης</span><select class="input" name="user_id" required>
                <?php foreach ($tu as $x): ?><option value="<?= (int) $x['id'] ?>"><?= e($x['username'] . ' · ' . $x['name'] . ($x['role'] === 'admin' ? ' (διαχειριστής)' : '') . ((int) $x['active'] ? '' : ' · ανενεργός')) ?></option><?php endforeach; ?>
              </select></label>
              <div class="fgrid2">
                <label class="f"><span>Νέος κωδικός</span><input class="input" type="password" name="password" minlength="8" autocomplete="new-password" data-pw-new></label>
                <label class="f"><span>Επιβεβαίωση κωδικού</span><input class="input" type="password" name="password2" minlength="8" autocomplete="new-password" data-pw-new></label>
                <label class="f"><span>Νέο PIN (PDA / κινητό)</span><input class="input mono" type="password" name="pin" inputmode="numeric" pattern="\d{4,8}" maxlength="8" autocomplete="new-password" placeholder="4–8 ψηφία"></label>
                <label class="f"><span>Επιβεβαίωση PIN</span><input class="input mono" type="password" name="pin2" inputmode="numeric" pattern="\d{4,8}" maxlength="8" autocomplete="new-password"></label>
              </div>
              <div class="muted sm-t">Συμπληρώστε κωδικό, PIN ή και τα δύο· ό,τι μείνει κενό δεν αλλάζει. PIN όχι επαναλαμβανόμενα ή διαδοχικά ψηφία (π.χ. 1111, 1234).</div>
              <label class="f toggle"><input type="checkbox" name="must_change" value="1" checked><span><b>Αλλαγή στην επόμενη σύνδεση</b><small>Ο χρήστης ορίζει δικό του κωδικό μόλις συνδεθεί.</small></span></label>
              <div class="muted sm-t">Ξεκλειδώνει τον λογαριασμό και κλείνει τις ανοιχτές συνδέσεις του.</div>
              <div class="save-row"><button type="button" class="btn ghost sm" data-gen-secret="[data-pw-new]"><?= icon('key', 14) ?> Πρόταση κωδικού</button><div class="grow"></div><button class="btn"><?= icon('lock', 15) ?> Αποθήκευση</button></div>
            </form>

            <form method="post" action="/tenants/<?= $id ?>/brand" class="tn-form tn-wide" enctype="multipart/form-data">
              <?= csrf_field() ?>
              <h4>Εμφάνιση εφαρμογής</h4>
              <?= partial('partials/brand_form', \App\Core\Tenant::as($id, static fn() => ['bv' => \App\Core\Brand::values(), 'logoSrc' => \App\Core\Brand::logoFile() ? '/tenants/' . $id . '/logo?v=' . substr(basename((string) \App\Core\Brand::logoFile()), 5, 8) : null, 'soft1Sub' => \App\Core\App::soft1()->mode() === 'live' ? 'SoftOne · live' : 'SoftOne · δοκιμαστικά δεδομένα'])) ?>
              <div class="save-row"><button class="btn"><?= icon('check', 15) ?> Αποθήκευση εμφάνισης</button></div>
            </form>

            <form method="post" action="/tenants/<?= $id ?>/license" class="tn-form">
              <?= csrf_field() ?>
              <h4>Έκδοση άδειας</h4>
              <?php if (!$issuer['unlocked']): ?>
                <div class="note"><?= icon('lock', 15) ?> <?= $issuer['available'] ? 'Ξεκλειδώστε την έκδοση αδειών στη σελίδα <a href="/license#issuer">Άδεια χρήσης</a>.' : 'Ενεργοποιήστε πρώτα την έκδοση αδειών στη σελίδα <a href="/license#issuer">Άδεια χρήσης</a>.' ?></div>
              <?php else: ?>
                <div class="fgrid2">
                  <label class="f"><span>Ταυτόχρονοι χρήστες</span><input class="input" type="number" name="users" min="1" max="999" required value="<?= (int) ($L['licensed'] ? $L['users'] : 5) ?>"></label>
                  <label class="f"><span>Τερματικά</span><input class="input" type="number" name="terminals" min="1" max="999" required value="<?= (int) ($L['licensed'] ? $L['terminals'] : 6) ?>"></label>
                  <label class="f"><span>Λογαριασμοί (0 = ∞)</span><input class="input" type="number" name="named" min="0" max="9999" value="<?= (int) ($L['licensed'] ? $L['named'] : 0) ?>"></label>
                  <label class="f"><span>Λήξη (κενό = χωρίς)</span><input class="input" type="date" name="expires" value="<?= e((string) ($L['expires'] ?? date('Y-m-d', strtotime('+1 year')))) ?>"></label>
                </div>
                <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="150" placeholder="π.χ. τιμολόγιο 123"></label>
                <div class="muted sm-t">Δεσμεύεται στο Install ID της εταιρείας και εγκαθίσταται αμέσως.</div>
                <div class="save-row"><button class="btn primary"><?= icon('key', 15) ?> Έκδοση &amp; εγκατάσταση</button></div>
              <?php endif; ?>
            </form>
          </div>
        </details>
      </section>
    <?php endforeach; ?>
  </div>

  <section class="card" id="access">
    <div class="card-h"><span class="h-ic"><?= icon('link', 17) ?></span><span class="h-t"><b>Πρόσβαση σε πολλές εταιρείες</b><small>Ένας χρήστης συνδέεται με τα στοιχεία της εταιρείας του και αλλάζει εταιρεία από το μενού του, με τον ρόλο που ορίζετε εδώ</small></span>
      <div class="grow"></div><span class="badge"><?= count($access) ?></span></div>
    <?php if (count($tenants) < 2): ?><div class="flash info" style="margin:14px 18px 0">
      <?= icon('info', 16) ?><span>Χρειάζονται τουλάχιστον δύο εταιρείες· δημιουργήστε πρώτα μια <a href="#new">νέα εταιρεία</a>.</span></div><?php endif; ?>
    <form method="post" action="/tenants/access" class="card-b ta-form" data-ta-form>
      <?= csrf_field() ?>
      <label class="f"><span>Χρήστης</span>
        <select class="input" name="user" required data-ta-user>
          <option value="">— Επιλέξτε χρήστη —</option>
          <?php foreach ($tenants as $t): $tu = array_filter(\App\Services\Tenants::users((int) $t['id']), static fn($x) => (int) $x['active'] === 1); if (!$tu) { continue; } ?>
            <optgroup label="<?= e($t['name'] . ' (' . $t['code'] . ')') ?>">
              <?php foreach ($tu as $x): if (!empty($x['linked_from'])) { continue; } ?><option value="<?= (int) $t['id'] ?>:<?= (int) $x['id'] ?>" data-tid="<?= (int) $t['id'] ?>"><?= e($x['name'] . ' · ' . $x['username']) ?></option><?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        </select></label>
      <label class="f"><span>Να ανοίγει και την εταιρεία</span>
        <select class="input" name="target" required data-ta-target>
          <option value="">— Εταιρεία —</option>
          <?php foreach ($tenants as $t): ?><option value="<?= (int) $t['id'] ?>"<?= (int) $t['active'] ? '' : ' disabled' ?>><?= e($t['name'] . ' (' . $t['code'] . ')') ?><?= (int) $t['active'] ? '' : ' — ανενεργή' ?></option><?php endforeach; ?>
        </select></label>
      <label class="f"><span>Με ρόλο</span>
        <select class="input" name="role" required data-ta-role>
          <option value="">— Επιλέξτε πρώτα εταιρεία —</option>
          <?php foreach ($tenants as $t): foreach (\App\Services\Tenants::roles((int) $t['id']) as $rc => $rr): ?><option value="<?= e($rc) ?>" data-tid="<?= (int) $t['id'] ?>" hidden><?= e($rr[0]) ?></option><?php endforeach; endforeach; ?>
        </select></label>
      <div class="ta-go"><button class="btn primary"><?= icon('plus', 16) ?> Δώσε πρόσβαση</button></div>
    </form>
    <?php if ($access): ?>
    <div class="tbl-wrap"><table class="tbl ta-tbl">
      <thead><tr><th>Χρήστης</th><th>Εταιρεία χρήστη</th><th></th><th>Ανοίγει την εταιρεία</th><th>Ρόλος</th><th>Τελευταία χρήση</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($access as $a): ?>
        <tr class="<?= $a['user_active'] && $a['target_active'] ? '' : 'off' ?>">
          <td><b><?= e($a['user_name']) ?></b><small class="muted mono" style="display:block"><?= e($a['username']) ?></small></td>
          <td><span class="badge"><?= e($a['home_code']) ?></span> <?= e($a['home_name']) ?></td>
          <td class="muted">→</td>
          <td><span class="badge brand"><?= e($a['target_code']) ?></span> <?= e($a['target_name']) ?><?= $a['target_active'] ? '' : ' <span class="badge bad">ανενεργή</span>' ?></td>
          <td><?= e($a['role_label']) ?></td>
          <td class="muted"><?= $a['last_used_at'] ? e(ago($a['last_used_at'])) : 'ποτέ' ?></td>
          <td class="r"><form method="post" action="/tenants/access/<?= (int) $a['id'] ?>/delete" class="inline" onsubmit="return confirm(<?= e(json_encode('Αφαίρεση της πρόσβασης του ' . $a['username'] . ' στην εταιρεία ' . $a['target_code'] . '; Αν είναι συνδεδεμένος εκεί, θα αποσυνδεθεί.')) ?>)">
            <?= csrf_field() ?><button class="btn sm danger-o"><?= icon('x', 13) ?> Αφαίρεση</button></form></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php else: ?><div class="empty sm">Κανένας χρήστης δεν έχει πρόσβαση σε άλλη εταιρεία.</div><?php endif; ?>
    <div class="f-hint">Στην εταιρεία-στόχο δημιουργείται αυτόματα χρήστης «όνομα@εταιρεία» χωρίς δικό του κωδικό· μετρά στα όρια άδειας εκείνης της εταιρείας μόνο όσο είναι συνδεδεμένος εκεί. Για αλλαγή ρόλου, δώστε ξανά πρόσβαση με τον νέο ρόλο.</div>
  </section>
  <script>
  (function () {
    var f = document.querySelector('[data-ta-form]'); if (!f) { return; }
    var u = f.querySelector('[data-ta-user]'), t = f.querySelector('[data-ta-target]'), r = f.querySelector('[data-ta-role]');
    function sync() {
      var home = (u.selectedOptions[0] || {}).dataset ? u.selectedOptions[0].dataset.tid : '';
      Array.prototype.forEach.call(t.options, function (o) { if (o.value) { o.hidden = o.value === home; } });
      if (t.value && t.value === home) { t.value = ''; }
      var any = false;
      Array.prototype.forEach.call(r.options, function (o) { if (o.dataset.tid) { o.hidden = o.dataset.tid !== t.value; any = any || !o.hidden; } });
      if (r.selectedOptions[0] && r.selectedOptions[0].hidden) { r.value = ''; }
      r.options[0].textContent = t.value ? (any ? '— Ρόλος —' : 'Η εταιρεία δεν έχει ρόλους') : '— Επιλέξτε πρώτα εταιρεία —';
    }
    u.addEventListener('change', sync); t.addEventListener('change', sync); sync();
  })();
  </script>
  <section class="card" id="new">
    <div class="card-h"><span class="h-ic"><?= icon('plus', 17) ?></span><span class="h-t"><b>Νέα εταιρεία</b><small>Δημιουργείται με τους προεπιλεγμένους ρόλους και έναν διαχειριστή</small></span></div>
    <form method="post" action="/tenants" class="card-b" autocomplete="off">
      <?= csrf_field() ?>
      <div class="fgrid">
        <label class="f"><span>Επωνυμία</span><input class="input" name="name" required maxlength="150" value="<?= $v('name') ?>" placeholder="π.χ. Fashion Shop ΑΕ"></label>
        <label class="f"><span>Κωδικός εταιρείας</span><input class="input mono" name="code" required pattern="[A-Za-z0-9][A-Za-z0-9_\-]{1,29}" value="<?= $v('code') ?>" placeholder="π.χ. fashionshop"><small class="muted">Τον γράφουν οι χρήστες στη σύνδεση.</small></label>
        <label class="f"><span>Όνομα χρήστη διαχειριστή</span><input class="input" name="admin_user" required value="<?= $v('admin_user', 'admin') ?>" autocomplete="off"></label>
        <label class="f"><span>Ονοματεπώνυμο διαχειριστή</span><input class="input" name="admin_name" value="<?= $v('admin_name') ?>"></label>
        <label class="f"><span>Αρχικός κωδικός διαχειριστή</span><input class="input" type="password" name="admin_password" required minlength="8" autocomplete="new-password"><small class="muted">Θα ζητηθεί αλλαγή στην πρώτη σύνδεση.</small></label>
        <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="255" value="<?= $v('note') ?>"></label>
      </div>
      <div class="save-row"><button class="btn primary"><?= icon('plus', 16) ?> Δημιουργία εταιρείας</button></div>
    </form>
  </section>
</div>
