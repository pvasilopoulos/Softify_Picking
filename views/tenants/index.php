<?php
/** Εταιρείες (tenants) — super admin. */
$v = static fn(string $k, string $d = '') => e((string) ($old[$k] ?? $d));
$nActive = count(array_filter($tenants, static fn($t) => (int) $t['active']));
$nLic = count(array_filter($tenants, static fn($t) => $t['license']['licensed']));
$nOnline = array_sum(array_map(static fn($t) => (int) $t['online'], $tenants));
// Κατάσταση άδειας ανά εταιρεία: ok / soon (≤30 ημ. ή χάρη) / none
$licG = static function (array $L): string {
    if (!$L['licensed']) {
        return 'none';
    }
    return $L['grace'] || ($L['days_left'] !== null && $L['days_left'] <= 30) ? 'soon' : 'ok';
};
$nSoon = count(array_filter($tenants, static fn($t) => $licG($t['license']) === 'soon'));
$nNone = count(array_filter($tenants, static fn($t) => $licG($t['license']) === 'none'));
$codes = array_map(static fn($t) => mb_strtolower((string) $t['code']), $tenants);
$tabs = ['info' => ['Στοιχεία', 'id'], 'users' => ['Χρήστες', 'users'], 'roles' => ['Ρόλοι', 'shield'], 'pw' => ['Κωδικός & PIN', 'lock'], 'brand' => ['Εμφάνιση', 'eye'], 'license' => ['Άδεια', 'key']];
?>
<div class="topbar">
  <div>
    <h1>Εταιρείες</h1>
    <div class="sub">Multi-tenant · κάθε εταιρεία έχει δικά της δεδομένα, χρήστες, SoftOne, μεταφορείς και άδεια</div>
  </div>
  <div class="grow"></div>
  <?php if (count($tenants) > 1): ?><a class="btn" href="#access"><?= icon('link', 16) ?><span class="hide-m">Πρόσβαση σε πολλές</span></a><?php endif; ?>
  <a class="btn primary" href="#new" data-tn-new><?= icon('plus', 16) ?> Νέα εταιρεία</a>
</div>

<div class="content">
  <?= partial('partials/flashes') ?>

  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('users', 18) ?></span><div><small>Εταιρείες</small><b class="num"><?= count($tenants) ?></b></div></div>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('monitor', 18) ?></span><div><small>Συνδεδεμένοι τώρα</small><b class="num"><?= $nOnline ?></b><small class="tn-kpi-sub">σε <?= $nActive ?> ενεργές εταιρείες</small></div></div>
    <a class="kpi <?= $nSoon || $nNone ? 'warn' : '' ?>" href="#" data-tn-go="<?= $nSoon ? 'soon' : 'none' ?>"><span class="kpi-ic"><?= icon('key', 18) ?></span><div><small>Με άδεια</small><b class="num"><?= $nLic ?><span class="us-of"> / <?= count($tenants) ?></span></b><small class="tn-kpi-sub"><?= $nSoon ? $nSoon . ' λήγ' . ($nSoon === 1 ? 'ει' : 'ουν') . ' σύντομα · ' : '' ?><?= $nNone ?> χωρίς άδεια</small></div></a>
    <div class="kpi <?= $issuer['unlocked'] ? 'ok' : 'warn' ?>"><span class="kpi-ic"><?= icon('lock', 18) ?></span><div><small>Έκδοση αδειών<?= $issuer['unlocked'] ? ' · ' . (int) $issuer['minutes'] . '′' : '' ?> · <a href="/license#issuer">ρυθμίσεις</a></small><b class="kpi-txt"><?= $issuer['available'] ? ($issuer['unlocked'] ? 'Ξεκλείδωτη' : 'Κλειδωμένη') : 'Ανενεργή' ?></b></div></div>
  </div>

  <?php if (count($tenants) > 1): ?>
  <div class="tn-tools">
    <div class="s1-f" data-tn-filter>
      <button type="button" data-f="all" class="on">Όλες <i><?= count($tenants) ?></i></button>
      <button type="button" data-f="on">Ενεργές <i><?= $nActive ?></i></button>
      <button type="button" data-f="off">Ανενεργές <i><?= count($tenants) - $nActive ?></i></button>
      <button type="button" data-f="soon" class="<?= $nSoon ? 'b' : '' ?>">Λήγουν σύντομα <i><?= $nSoon ?></i></button>
      <button type="button" data-f="none">Χωρίς άδεια <i><?= $nNone ?></i></button>
    </div>
    <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Επωνυμία, κωδικός, SoftOne, Install ID…" data-tn-q><kbd>/</kbd></label>
  </div>
  <?php endif; ?>
  <div class="tenants">
    <?php foreach ($tenants as $t): $L = $t['license']; $id = (int) $t['id']; ?>
      <?php $lg = $licG($L); ?>
      <section class="card tenant <?= (int) $t['active'] ? '' : 'off' ?>" id="t<?= $id ?>" data-tn="<?= $id ?>" data-active="<?= (int) $t['active'] ?>" data-lic="<?= $lg ?>"
        data-q="<?= e(mb_strtolower($t['name'] . ' ' . $t['code'] . ' ' . $t['note'] . ' ' . $t['soft1'] . ' ' . $t['install_id'] . ' ' . ($L['customer'] ?? ''))) ?>">
        <div class="tn-head">
          <span class="cav" style="--h:<?= crc32((string) $t['code']) % 360 ?>"><?= e(mb_strtoupper(mb_substr((string) $t['name'], 0, 1))) ?></span>
          <div class="tn-t">
            <b><?= e($t['name']) ?></b>
            <small>κωδικός εταιρείας <span class="mono chip-code"><?= e($t['code']) ?></span><?php if ((int) $t['is_super']): ?> · <span class="badge brand">super admin</span><?php endif; ?><?php if (!(int) $t['active']): ?> · <span class="badge bad">ανενεργή</span><?php endif; ?><?= $id === \App\Core\Tenant::id() ? ' · <span class="badge ok">είστε εδώ</span>' : '' ?></small>
          </div>
          <div class="grow"></div>
          <?php if ((int) $t['online']): ?><span class="tn-live hide-m"><span class="dot"></span><?= (int) $t['online'] ?> online</span><?php endif; ?>
          <button type="button" class="btn sm primary" data-tn-edit="<?= $id ?>" aria-expanded="false"><?= icon('settings', 14) ?> <span data-tn-edit-l>Επεξεργασία</span></button>
          <?php if (!(int) $t['is_super']): ?>
            <form method="post" action="/tenants/<?= $id ?>" class="inline" onsubmit="return confirm(<?= e(json_encode((int) $t['active'] ? 'Απενεργοποίηση της εταιρείας; Οι χρήστες της θα αποσυνδεθούν.' : 'Ενεργοποίηση της εταιρείας;')) ?>)">
              <?= csrf_field() ?><input type="hidden" name="toggle" value="<?= (int) $t['active'] ? 0 : 1 ?>">
              <button class="btn sm <?= (int) $t['active'] ? 'danger-o' : '' ?>"><?= icon((int) $t['active'] ? 'x' : 'check', 14) ?> <?= (int) $t['active'] ? 'Απενεργοποίηση' : 'Ενεργοποίηση' ?></button>
            </form>
          <?php endif; ?>
        </div>

        <div class="tn-stats">
          <button type="button" data-tn-open="users"><small><?= icon('users', 12) ?> Χρήστες</small><b class="num"><?= (int) $t['n_users'] ?></b><span class="muted"><?= (int) $t['online'] ?> συνδεδεμένοι τώρα</span></button>
          <div><small><?= icon('orders', 12) ?> Εκκρεμείς</small><b class="num"><?= number_format((int) $t['n_open'], 0, ',', '.') ?></b><span class="muted">συγχρονισμός <?= e($t['last_sync'] ? ago($t['last_sync']) : 'ποτέ') ?></span></div>
          <div><small><?= icon('link', 12) ?> SoftOne</small><b class="tn-s1"><?= $t['soft1'] !== '' ? e(parse_url($t['soft1'], PHP_URL_HOST) ?: $t['soft1']) : 'δοκιμαστικά' ?></b><span class="tn-mode <?= $t['soft1'] !== '' ? 'live' : '' ?>"><?= $t['soft1'] !== '' ? '● live' : '○ demo' ?></span></div>
          <button type="button" data-tn-open="license" data-lg="<?= $lg ?>"><small><?= icon('key', 12) ?> Άδεια</small>
            <?php if ($L['licensed']): ?><b><?= (int) $L['users'] ?> χρ. · <?= (int) $L['terminals'] ?> τερμ.</b><span class="<?= $lg === 'soon' ? 'warn-t' : 'muted' ?>"><?= $L['expires'] ? 'λήξη ' . e(date('d/m/Y', strtotime($L['expires']))) . ($L['days_left'] !== null && $L['days_left'] <= 30 ? ($L['days_left'] >= 0 ? ' · σε ' . $L['days_left'] . ' ημ.' : ' · έληξε') : '') : 'χωρίς λήξη' ?></span>
            <?php else: ?><b class="bad-t">Χωρίς άδεια</b><span class="muted"><?= e($L['error'] ?? 'όρια δοκιμής') ?></span><?php endif; ?>
          </button>
        </div>

        <?php if (($issued['id'] ?? 0) === $id): ?>
          <div class="issued"><b>✓ Νέο κλειδί άδειας (εγκαταστάθηκε)</b>
            <textarea class="input mono key-out" id="tkey<?= $id ?>" rows="2" readonly><?= e($issued['key']) ?></textarea>
            <button type="button" class="btn sm" data-copy="#tkey<?= $id ?>"><?= icon('check', 14) ?> Αντιγραφή</button></div>
        <?php endif; ?>

        <div class="tn-ed" id="tn-edit-<?= $id ?>" hidden>
          <nav class="tn-tabs" role="tablist">
            <?php foreach ($tabs as $tk => [$tl, $ti]): ?><button type="button" role="tab" data-tab="<?= $tk ?>" class="<?= $tk === 'info' ? 'on' : '' ?>"><?= icon($ti, 14) ?><?= $tl ?></button><?php endforeach; ?>
          </nav>
          <div class="tn-grid">
            <form method="post" action="/tenants/<?= $id ?>" class="tn-form" data-panel="info">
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

            <div class="tn-form tn-wide tn-users" data-panel="users" hidden>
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
                    <button type="button" class="btn sm ghost" data-tn-pw="<?= (int) $x['id'] ?>" title="Νέος κωδικός ή PIN"><?= icon('lock', 13) ?><span class="hide-m"> Κωδικός</span></button>
                    <form method="post" action="/tenants/<?= $id ?>/users/<?= (int) $x['id'] ?>/active" class="inline" <?= $on ? 'onsubmit="return confirm(' . e(json_encode('Απενεργοποίηση του χρήστη ' . $x['username'] . '; Θα αποσυνδεθεί αμέσως.')) . ')"' : '' ?>>
                      <?= csrf_field() ?><input type="hidden" name="active" value="<?= $on ? 0 : 1 ?>">
                      <button class="btn sm <?= $on ? 'danger-o' : '' ?>"><?= icon($on ? 'x' : 'check', 13) ?> <?= $on ? 'Απενεργοποίηση' : 'Ενεργοποίηση' ?></button>
                    </form>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>

            <div class="tn-form tn-wide" data-panel="roles" hidden>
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

            <form method="post" action="/tenants/<?= $id ?>/password" class="tn-form tn-wide tn-narrow" autocomplete="off" data-panel="pw" hidden>
              <?= csrf_field() ?>
              <h4>Κωδικός &amp; PIN χρήστη</h4>
              
              <label class="f"><span>Χρήστης</span><select class="input" name="user_id" required data-tn-pwuser>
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

            <form method="post" action="/tenants/<?= $id ?>/brand" class="tn-form tn-wide" enctype="multipart/form-data" data-panel="brand" hidden>
              <?= csrf_field() ?>
              <h4>Εμφάνιση εφαρμογής</h4>
              <?= partial('partials/brand_form', \App\Core\Tenant::as($id, static fn() => ['bv' => \App\Core\Brand::values(), 'logoSrc' => \App\Core\Brand::logoFile() ? '/tenants/' . $id . '/logo?v=' . substr(basename((string) \App\Core\Brand::logoFile()), 5, 8) : null, 'soft1Sub' => \App\Core\App::soft1()->mode() === 'live' ? 'SoftOne · live' : 'SoftOne · δοκιμαστικά δεδομένα'])) ?>
              <div class="save-row"><button class="btn"><?= icon('check', 15) ?> Αποθήκευση εμφάνισης</button></div>
            </form>

            <form method="post" action="/tenants/<?= $id ?>/license" class="tn-form tn-wide tn-narrow" data-panel="license" hidden>
              <?= csrf_field() ?>
              <h4>Έκδοση άδειας</h4>
              <div class="tn-curlic <?= $lg ?>"><?= icon($lg === 'ok' ? 'shield' : 'alert', 15) ?><span>Τρέχουσα: <?= $L['licensed'] ? '<b>' . (int) $L['users'] . ' χρήστες · ' . (int) $L['terminals'] . ' τερματικά</b> · ' . ($L['expires'] ? 'λήξη ' . e(date('d/m/Y', strtotime($L['expires']))) : 'χωρίς λήξη') : '<b>χωρίς άδεια</b> · ' . e($L['error'] ?? 'ισχύουν τα όρια δοκιμής') ?></span></div>
              <?php if (!$issuer['unlocked']): ?>
                <div class="note"><?= icon('lock', 15) ?> <?= $issuer['available'] ? 'Ξεκλειδώστε την έκδοση αδειών στη σελίδα <a href="/license#issuer">Άδεια χρήσης</a>.' : 'Ενεργοποιήστε πρώτα την έκδοση αδειών στη σελίδα <a href="/license#issuer">Άδεια χρήσης</a>.' ?></div>
              <?php else: ?>
                <div class="fgrid2">
                  <label class="f"><span>Ταυτόχρονοι χρήστες</span><input class="input" type="number" name="users" min="1" max="999" required value="<?= (int) ($L['licensed'] ? $L['users'] : 5) ?>"></label>
                  <label class="f"><span>Τερματικά</span><input class="input" type="number" name="terminals" min="1" max="999" required value="<?= (int) ($L['licensed'] ? $L['terminals'] : 6) ?>"></label>
                  <label class="f"><span>Λογαριασμοί (0 = ∞)</span><input class="input" type="number" name="named" min="0" max="9999" value="<?= (int) ($L['licensed'] ? $L['named'] : 0) ?>"></label>
                  <label class="f"><span>Λήξη (κενό = χωρίς)</span><input class="input" type="date" name="expires" value="<?= e((string) ($L['expires'] && strtotime((string) $L['expires']) > time() ? date('Y-m-d', strtotime($L['expires'] . ' +1 year')) : date('Y-m-d', strtotime('+1 year')))) ?>" data-tn-exp>
                    <small class="lic-pre"><?php foreach (['' => 'χωρίς', '+1 month' => '1 μήνας', '+1 year' => '1 έτος', '+2 years' => '2 έτη'] as $k => $l): ?><button type="button" data-v="<?= $k === '' ? '' : date('Y-m-d', strtotime($k)) ?>"><?= $l ?></button><?php endforeach; ?></small></label>
                </div>
                <?= partial('security/_lic_modules', ['cur' => $L['licensed'] ? ($L['modules'] ?? null) : null]) ?>
                <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="150" placeholder="π.χ. τιμολόγιο 123"></label>
                <div class="muted sm-t">Δεσμεύεται στο Install ID της εταιρείας και εγκαθίσταται αμέσως.</div>
                <div class="save-row"><button class="btn primary"><?= icon('key', 15) ?> Έκδοση &amp; εγκατάσταση</button></div>
              <?php endif; ?>
            </form>
          </div>
        </div>
      </section>
    <?php endforeach; ?>
    <div class="empty-s card" data-tn-empty hidden><?= icon('search', 22) ?><b>Καμία εταιρεία</b><span>Δεν βρέθηκε εταιρεία με αυτά τα κριτήρια.</span><button type="button" class="btn sm" data-tn-reset>Καθαρισμός φίλτρων</button></div>
  </div>

  <section class="card" id="access">
    <div class="card-h"><span class="h-ic"><?= icon('link', 17) ?></span><span class="h-t"><b>Πρόσβαση σε πολλές εταιρείες</b><small>Ένας χρήστης συνδέεται με τα στοιχεία της εταιρείας του και αλλάζει εταιρεία από το μενού του, με τον ρόλο που ορίζετε εδώ</small></span>
      <div class="grow"></div><span class="badge"><?= count($access) ?></span></div>
    <?php if (count($tenants) < 2): ?>
      <div class="ta-empty"><span class="ta-empty-ic"><?= icon('link', 20) ?></span>
        <span><b>Χρειάζονται τουλάχιστον δύο εταιρείες</b><small>Μόλις δημιουργήσετε δεύτερη εταιρεία, εδώ δίνετε σε χρήστες πρόσβαση και στις δύο, με διαφορετικό ρόλο σε καθεμία.</small></span>
        <a class="btn sm primary" href="#new" data-tn-new><?= icon('plus', 14) ?> Νέα εταιρεία</a></div>
    <?php else: ?>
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
    <?php endif; ?>
    <?php if (count($tenants) >= 2): ?><div class="f-hint">Στην εταιρεία-στόχο δημιουργείται αυτόματα χρήστης «όνομα@εταιρεία» χωρίς δικό του κωδικό· μετρά στα όρια άδειας εκείνης της εταιρείας μόνο όσο είναι συνδεδεμένος εκεί. Για αλλαγή ρόλου, δώστε ξανά πρόσβαση με τον νέο ρόλο.</div><?php endif; ?>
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
  <?php $ntOpen = $old || count($tenants) < 2; ?>
  <section class="card tn-new <?= $ntOpen ? 'open' : '' ?>" id="new">
    <button type="button" class="card-h tn-new-h" data-nt-toggle aria-expanded="<?= $ntOpen ? 'true' : 'false' ?>"><span class="h-ic"><?= icon('plus', 17) ?></span><span class="h-t"><b>Νέα εταιρεία</b><small>Δημιουργείται με τους προεπιλεγμένους ρόλους και έναν διαχειριστή</small></span><span class="tn-new-chev"><?= icon('chevron', 16) ?></span></button>
    <div class="tn-new-b" data-nt-body <?= $ntOpen ? '' : 'hidden' ?>>
    <ol class="tn-steps">
      <li><b>Δημιουργία</b><small>Επωνυμία, κωδικός σύνδεσης και πρώτος διαχειριστής.</small></li>
      <li><b>Σύνδεση SoftOne</b><small>Ο διαχειριστής της συνδέεται και ορίζει SoftOne στις Ρυθμίσεις.</small></li>
      <li><b>Μεταφορείς &amp; εκτυπωτές</b><small>Στοιχεία courier και σταθμοί εργασίας.</small></li>
      <li><b>Άδεια</b><small>Από την καρτέλα «Άδεια» της εταιρείας, με το Install ID της.</small></li>
    </ol>
    <form method="post" action="/tenants" class="card-b" autocomplete="off">
      <?= csrf_field() ?>
      <div class="fgrid">
        <label class="f"><span>Επωνυμία</span><input class="input" name="name" required maxlength="150" value="<?= $v('name') ?>" placeholder="π.χ. Fashion Shop ΑΕ" data-nt-name></label>
        <label class="f"><span>Κωδικός εταιρείας</span><input class="input mono" name="code" required pattern="[A-Za-z0-9][A-Za-z0-9_\-]{1,29}" value="<?= $v('code') ?>" placeholder="π.χ. fashionshop" data-nt-code><small class="muted" data-nt-hint>Τον γράφουν οι χρήστες στη σύνδεση.</small></label>
        <label class="f"><span>Όνομα χρήστη διαχειριστή</span><input class="input" name="admin_user" required value="<?= $v('admin_user', 'admin') ?>" autocomplete="off"></label>
        <label class="f"><span>Ονοματεπώνυμο διαχειριστή</span><input class="input" name="admin_name" value="<?= $v('admin_name') ?>"></label>
        <label class="f"><span>Αρχικός κωδικός διαχειριστή</span><input class="input" type="password" name="admin_password" required minlength="8" autocomplete="new-password" data-nt-pw><small class="muted">Θα ζητηθεί αλλαγή στην πρώτη σύνδεση.</small></label>
        <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="255" value="<?= $v('note') ?>"></label>
      </div>
      <div class="save-row"><button type="button" class="btn ghost sm" data-gen-secret="[data-nt-pw]"><?= icon('key', 14) ?> Πρόταση κωδικού</button><div class="grow"></div><button class="btn primary" data-nt-go><?= icon('plus', 16) ?> Δημιουργία εταιρείας</button></div>
    </form>
    </div>
  </section>
</div>
<script>
(function () {
  var KEY = 'tn-tab';
  function ed(id) { return document.getElementById('tn-edit-' + id); }
  function tab(id, name) {
    var d = ed(id); if (!d) { return; }
    if (!d.querySelector('[data-panel="' + name + '"]')) { name = 'info'; }
    d.querySelectorAll('.tn-tabs [data-tab]').forEach(function (b) { b.classList.toggle('on', b.dataset.tab === name); b.setAttribute('aria-selected', b.dataset.tab === name ? 'true' : 'false'); });
    d.querySelectorAll('[data-panel]').forEach(function (p) { p.hidden = p.dataset.panel !== name; });
  }
  function open(id, name, scroll) {
    var d = ed(id), card = document.getElementById('t' + id); if (!d) { return; }
    d.hidden = false; card.classList.add('editing');
    var b = card.querySelector('[data-tn-edit]'); b.setAttribute('aria-expanded', 'true'); b.querySelector('[data-tn-edit-l]').textContent = 'Κλείσιμο';
    tab(id, name || 'info');
    if (scroll) { card.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
  }
  function close(id) {
    var d = ed(id), card = document.getElementById('t' + id); if (!d) { return; }
    d.hidden = true; card.classList.remove('editing');
    var b = card.querySelector('[data-tn-edit]'); b.setAttribute('aria-expanded', 'false'); b.querySelector('[data-tn-edit-l]').textContent = 'Επεξεργασία';
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-tn-edit]');
    if (b) { var id = b.dataset.tnEdit; if (ed(id).hidden) { open(id, 'info', true); } else { close(id); } return; }
    var o = e.target.closest('[data-tn-open]');
    if (o) { open(o.closest('[data-tn]').dataset.tn, o.dataset.tnOpen, true); return; }
    var t = e.target.closest('.tn-tabs [data-tab]');
    if (t) { tab(t.closest('[data-tn]').dataset.tn, t.dataset.tab); return; }
    var p = e.target.closest('[data-tn-pw]');
    if (p) { var id2 = p.closest('[data-tn]').dataset.tn; tab(id2, 'pw'); var s = ed(id2).querySelector('[data-tn-pwuser]'); s.value = p.dataset.tnPw; var pw = ed(id2).querySelector('[data-pw-new]'); if (pw) { pw.focus(); } return; }
    var x = e.target.closest('.tn-ed .lic-pre button');
    if (x) { x.closest('label').querySelector('[data-tn-exp]').value = x.dataset.v; return; }
  });
  // Μετά την αποθήκευση επιστρέφει στην ίδια εταιρεία και καρτέλα
  document.querySelectorAll('.tn-ed form').forEach(function (f) {
    f.addEventListener('submit', function () { var p = f.closest('[data-panel]') || f; try { sessionStorage.setItem(KEY, f.closest('[data-tn]').dataset.tn + ':' + (p.dataset.panel || 'info')); } catch (e) {} });
  });
  document.querySelectorAll('.tn-users select[name=role]').forEach(function (s) { s.addEventListener('change', function () { try { sessionStorage.setItem(KEY, s.closest('[data-tn]').dataset.tn + ':users'); } catch (e) {} }); });
  var m = /^#t(\d+)$/.exec(location.hash);
  if (m) {
    var st = ''; try { st = sessionStorage.getItem(KEY) || ''; sessionStorage.removeItem(KEY); } catch (e) {}
    var sp = st.split(':'); open(m[1], sp[0] === m[1] ? sp[1] : 'info', false);
  }

  // Φίλτρα και αναζήτηση
  var tf = document.querySelector('[data-tn-filter]'), tq = document.querySelector('[data-tn-q]'), cards = document.querySelectorAll('[data-tn]'), empty = document.querySelector('[data-tn-empty]'), g = 'all';
  function apply() {
    var q = tq ? tq.value.trim().toLowerCase() : '', n = 0;
    cards.forEach(function (c) {
      var ok = g === 'all' || (g === 'on' && c.dataset.active === '1') || (g === 'off' && c.dataset.active === '0') || c.dataset.lic === g;
      ok = ok && (!q || c.dataset.q.indexOf(q) >= 0); c.hidden = !ok; if (ok) { n++; }
    });
    if (empty) { empty.hidden = n > 0; }
  }
  function setF(v) { g = v; if (tf) { tf.querySelectorAll('button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === v); }); } apply(); }
  if (tf) { tf.addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { setF(b.dataset.f); } }); }
  if (tq) { tq.addEventListener('input', apply); }
  document.querySelectorAll('[data-tn-reset]').forEach(function (b) { b.addEventListener('click', function () { if (tq) { tq.value = ''; } setF('all'); }); });
  document.querySelectorAll('[data-tn-go]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); if (tf) { setF(a.dataset.tnGo); tf.scrollIntoView({ behavior: 'smooth', block: 'center' }); } }); });
  document.addEventListener('keydown', function (e) {
    var t = e.target, typing = !!(t.matches && t.matches('input, select, textarea'));
    if (e.key === '/' && !typing && tq) { e.preventDefault(); tq.focus(); }
    else if (e.key === 'Escape' && t === tq) { tq.value = ''; apply(); tq.blur(); }
  });

  // Νέα εταιρεία: πρόταση κωδικού από την επωνυμία και έλεγχος ότι δεν υπάρχει ήδη
  var codes = <?= json_encode(array_values($codes)) ?>;
  var nn = document.querySelector('[data-nt-name]'), nc = document.querySelector('[data-nt-code]'), nh = document.querySelector('[data-nt-hint]'), go = document.querySelector('[data-nt-go]'), touched = !!(nc && nc.value);
  var gr = { 'α': 'a', 'β': 'v', 'γ': 'g', 'δ': 'd', 'ε': 'e', 'ζ': 'z', 'η': 'i', 'θ': 'th', 'ι': 'i', 'κ': 'k', 'λ': 'l', 'μ': 'm', 'ν': 'n', 'ξ': 'x', 'ο': 'o', 'π': 'p', 'ρ': 'r', 'σ': 's', 'ς': 's', 'τ': 't', 'υ': 'y', 'φ': 'f', 'χ': 'ch', 'ψ': 'ps', 'ω': 'o' };
  function slug(s) {
    s = s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ου/g, 'ou').replace(/αυ/g, 'av').replace(/ευ/g, 'ev');
    s = s.replace(/[α-ως]/g, function (ch) { return gr[ch] || ''; });
    s = s.replace(/\b(ae|ike|epe|oe|ee|ltd|sa|ike)\b/g, '').replace(/[^a-z0-9]+/g, '');
    return s.slice(0, 30);
  }
  function hint() {
    if (!nc) { return; }
    var v = nc.value.trim().toLowerCase(), dup = codes.indexOf(v) >= 0, bad = v !== '' && !/^[a-z0-9][a-z0-9_\-]{1,29}$/.test(v);
    nh.className = dup || bad ? 'bad-t' : 'muted';
    nh.textContent = dup ? 'Ο κωδικός «' + v + '» χρησιμοποιείται ήδη.' : bad ? '2–30 λατινικοί χαρακτήρες, αριθμοί, - ή _.' : (v ? 'Οι χρήστες συνδέονται με κωδικό εταιρείας «' + v + '».' : 'Τον γράφουν οι χρήστες στη σύνδεση.');
    go.disabled = dup;
  }
  if (nn && nc) {
    nn.addEventListener('input', function () { if (!touched) { nc.value = slug(nn.value); hint(); } });
    nc.addEventListener('input', function () { touched = nc.value !== ''; hint(); });
    hint();
  }
  var ntSec = document.getElementById('new'), ntBody = document.querySelector('[data-nt-body]'), ntTog = document.querySelector('[data-nt-toggle]');
  function ntSet(o) { ntBody.hidden = !o; ntSec.classList.toggle('open', o); ntTog.setAttribute('aria-expanded', o ? 'true' : 'false'); }
  ntTog.addEventListener('click', function () { ntSet(ntBody.hidden); });
  if (location.hash === '#new') { ntSet(true); }
  document.querySelectorAll('[data-tn-new]').forEach(function (a) { a.addEventListener('click', function () { ntSet(true); setTimeout(function () { if (nn) { nn.focus(); } }, 300); }); });
})();
</script>