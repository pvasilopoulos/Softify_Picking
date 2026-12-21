<?php
/** Έκδοση αδειών — μόνο Διαχειριστής της εταιρείας super admin: φάκελος «Softify Licensing» ή κρυπτογραφημένο κλειδί στον server. */
$server = ($I['mode'] ?? '') === 'server';
$old = (array) ($I['old'] ?? []);
$v = static fn(string $k, string $d = '') => e((string) ($old[$k] ?? $d));
$B = $I['base'] ?? null;
$PV = $I['preview'] ?? null;
$K = \App\Services\LicenseChange::KINDS;
$kb = static fn(?string $k) => $k && isset($K[$k]) ? '<span class="badge ' . $K[$k][1] . '">' . e($K[$k][0]) . '</span>' : '';
?>
<section class="card issuer" id="issuer">
  <div class="card-h"><?= icon('key') ?> Έκδοση αδειών <span class="badge">super admin</span>
    <div class="grow"></div>
    <?php if ($I['unlocked']): ?>
      <span class="muted sm-t">ξεκλείδωτο για <?= (int) $I['minutes'] ?>′</span>
      <form method="post" action="/license/issuer/lock" class="inline"><?= csrf_field() ?><button class="btn ghost sm"><?= icon('lock', 14) ?> Κλείδωμα</button></form>
    <?php endif; ?>
  </div>

  <?php if (empty($I['available'])): ?>
    <form method="post" action="/license/issuer/generate" class="card-b vault-setup" autocomplete="off">
      <?= csrf_field() ?>
      <div class="note"><?= icon('key', 16) ?><div><b>Softify Licensing σε αυτόν τον server.</b> Δημιουργήστε νέο κλειδί υπογραφής αδειών με ένα κλικ, χωρίς αρχεία.
        Το ιδιωτικό κλειδί φτιάχνεται εδώ και αποθηκεύεται <b>μόνο κρυπτογραφημένο</b> με τη φράση έκδοσης (Argon2id)· η φράση δεν αποθηκεύεται πουθενά.
        Οι άδειες που εκδίδονται με αυτό ισχύουν για τις εταιρείες <b>αυτού του server</b>· όσες έχουν ήδη εκδοθεί συνεχίζουν να ισχύουν.</div></div>
      <div class="fgrid2">
        <label class="f"><span>Φράση έκδοσης (≥ 14, γράμματα και αριθμοί)</span><input class="input" type="password" name="passphrase" data-pp required minlength="14" autocomplete="new-password"></label>
        <label class="f"><span>Επιβεβαίωση φράσης</span><input class="input" type="password" name="passphrase2" data-pp required minlength="14" autocomplete="new-password"></label>
      </div>
      <div class="save-row"><button type="button" class="btn ghost sm" data-gen-secret="[data-pp]" data-gen-words="1"><?= icon('key', 14) ?> Πρόταση φράσης</button><div class="grow"></div><button class="btn primary"><?= icon('key', 16) ?> Δημιουργία κλειδιού &amp; ενεργοποίηση</button></div>
    </form>
    <details class="vault-remove vault-paste"><summary>Έχω ήδη private.key από τον φάκελο «Softify Licensing»</summary>
    <form method="post" action="/license/issuer/vault" class="card-b vault-setup" autocomplete="off">
      <?= csrf_field() ?>
      <div class="f-hint">Επικολλήστε το περιεχόμενο του <code>private.key</code> (άνοιγμα με Σημειωματάριο). Με αυτό οι άδειες ισχύουν σε κάθε εγκατάσταση Softify Picking.</div>
      <label class="f"><span>Περιεχόμενο private.key</span><textarea class="input mono" name="private_key" rows="3" required spellcheck="false" autocomplete="off" placeholder="128 χαρακτήρες base64"></textarea></label>
      <div class="fgrid2">
        <label class="f"><span>Φράση έκδοσης (≥ 14, γράμματα και αριθμοί)</span><input class="input" type="password" name="passphrase" data-pp required minlength="14" autocomplete="new-password"></label>
        <label class="f"><span>Επιβεβαίωση φράσης</span><input class="input" type="password" name="passphrase2" data-pp required minlength="14" autocomplete="new-password"></label>
      </div>
      <div class="save-row"><button type="button" class="btn ghost sm" data-gen-secret="[data-pp]" data-gen-words="1"><?= icon('key', 14) ?> Πρόταση φράσης</button><div class="grow"></div><button class="btn"><?= icon('lock', 16) ?> Κρυπτογράφηση &amp; ενεργοποίηση</button></div>
    </form></details>
  <?php elseif (!$I['unlocked']): ?>
    <form method="post" action="/license/issuer/auth" class="issuer-auth" autocomplete="off">
      <?= csrf_field() ?>
      <?php if ($I['password']): ?>
        <label class="f"><span><?= $server ? 'Φράση έκδοσης' : 'Κωδικός super admin' ?></span><input class="input" type="password" name="password" required autocomplete="current-password" data-issuer-pw></label>
        <button class="btn primary"><?= icon('lock', 16) ?> Ξεκλείδωμα</button>
      <?php else: ?>
        <div class="f-hint">Πρώτη χρήση: ορίστε κωδικό super admin (τουλάχιστον 12 χαρακτήρες με γράμματα και αριθμούς). Ο ίδιος κωδικός ισχύει και στη σελίδα <code>start-web.cmd</code>.</div>
        <label class="f"><span>Νέος κωδικός super admin</span><input class="input" type="password" name="password" required minlength="12" autocomplete="new-password"></label>
        <label class="f"><span>Επιβεβαίωση</span><input class="input" type="password" name="password2" required minlength="12" autocomplete="new-password"></label>
        <button class="btn primary"><?= icon('check', 16) ?> Ορισμός κωδικού</button>
      <?php endif; ?>
    </form>
    <?php if ($server): ?>
      <div class="f-hint">Το κλειδί υπογραφής είναι αποθηκευμένο κρυπτογραφημένο σε αυτόν τον server και ανοίγει μόνο με τη φράση έκδοσης, για 15′.<?php if (!empty($I['vault']['fingerprint'])): ?> Αποτύπωμα <span class="mono"><?= e($I['vault']['fingerprint']) ?></span><?= $I['vault']['generated'] ? ' · δημιουργήθηκε εδώ' : '' ?>.<?php endif; ?></div>
      <details class="vault-remove"><summary>Αφαίρεση κλειδιού από τον server</summary>
        <form method="post" action="/license/issuer/vault/remove" class="issuer-auth" onsubmit="return confirm('Αφαίρεση του κλειδιού έκδοσης από τον server; Οι άδειες που έχουν εκδοθεί συνεχίζουν να ισχύουν.')">
          <?= csrf_field() ?>
          <label class="f"><span>Φράση έκδοσης</span><input class="input" type="password" name="passphrase" required autocomplete="current-password"></label>
          <button class="btn danger-o"><?= icon('trash', 15) ?> Αφαίρεση</button>
        </form></details>
    <?php else: ?>
      <div class="f-hint">Το ιδιωτικό κλειδί βρίσκεται στον φάκελο «Softify Licensing» αυτού του υπολογιστή.</div>
    <?php endif; ?>
  <?php else: ?>

    <?php if (!empty($I['issued'])): $d = $I['issued']['data']; ?>
      <div class="issued">
        <div><b>✓ Νέα άδεια: <?= e($d['customer']) ?></b> · <?= (int) $d['users'] ?> χρήστες · <?= (int) $d['terminals'] ?> τερματικά · <?= $d['expires'] ? 'λήξη ' . e(date('d/m/Y', strtotime($d['expires']))) : 'χωρίς λήξη' ?> · <?= $d['install'] ? 'Install ID <span class="mono">' . e($d['install']) . '</span>' : 'οποιαδήποτε εγκατάσταση' ?> · <?= e(\App\Core\LicenseIssuer::modulesText($d['modules'] ?? null)) ?></div>
        <textarea class="input mono key-out" id="issuedKey" rows="3" readonly><?= e($I['issued']['key']) ?></textarea>
        <button type="button" class="btn sm" data-copy="#issuedKey"><?= icon('check', 14) ?> Αντιγραφή κλειδιού</button>
      </div>
    <?php endif; ?>

    <?php if ($PV): $C = $PV['cmp']; $allM = \App\Core\Modules::all(); ?>
      <div class="tl-prev" id="issuer-preview">
        <div class="tl-prev-h"><?= icon('eye', 16) ?> <b>Τι αλλάζει για «<?= e((string) $B['customer']) ?>»</b> <?= $kb($C['kind']) ?></div>
        <?php if ($C['rows']): ?><table class="tbl compact tl-diff"><tbody><?php foreach ($C['rows'] as $r): ?><tr class="<?= $r['dir'] > 0 ? 'up' : 'down' ?>"><td><?= e($r['label']) ?></td><td class="muted"><?= e($r['from']) ?></td><td><?= icon('arrow-r', 13) ?></td><td><b><?= e($r['to']) ?></b></td><td><?= $r['dir'] > 0 ? '▲' : '▼' ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
        <div class="tl-mchg"><?php foreach ($C['added'] as $c): ?><span class="tl-mod add">+ <?= e($allM[$c]['name'] ?? $c) ?></span><?php endforeach; ?><?php foreach ($C['removed'] as $c): ?><span class="tl-mod rem">− <?= e($allM[$c]['name'] ?? $c) ?></span><?php endforeach; ?></div>
        <?php foreach ($PV['warnings'] as $w): ?><div class="note warn"><?= icon('alert', 15) ?> <?= e($w) ?></div><?php endforeach; ?>
        <form method="post" action="/license/issuer/issue" class="tl-confirm">
          <?= csrf_field() ?><input type="hidden" name="step" value="issue"><input type="hidden" name="base" value="<?= e((string) $B['ref']) ?>">
          <?php foreach (['customer', 'users', 'terminals', 'named', 'expires', 'install', 'note', 'modules_limit'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= e((string) ($PV['vals'][$k] ?? '')) ?>"><?php endforeach; ?>
          <?php foreach ((array) ($PV['vals']['modules'] ?? []) as $c): ?><input type="hidden" name="modules[]" value="<?= e((string) $c) ?>"><?php endforeach; ?>
          <a class="btn ghost" href="#issuer-form"><?= icon('edit', 15) ?> Διόρθωση</a>
          <button class="btn <?= in_array($C['kind'], ['downgrade', 'change'], true) ? 'danger-o' : 'primary' ?>"><?= icon('key', 15) ?> <?= e($K[$C['kind']][0]) ?>: έκδοση νέου κλειδιού</button>
        </form>
      </div>
    <?php endif; ?>

    <form method="post" action="/license/issuer/issue" class="settings" autocomplete="off" id="issuer-form">
      <?php if ($B): ?><div class="note info"><?= icon('edit', 15) ?><div>Αλλαγή της άδειας του <b><?= e((string) $B['customer']) ?></b> (έκδοση <?= e(date('d/m/Y', strtotime((string) $B['at']))) ?>). Πρώτα βλέπετε τι αλλάζει. <a href="/license#issuer">Νέα άδεια αντί γι' αυτό</a></div></div><input type="hidden" name="base" value="<?= e((string) $B['ref']) ?>"><?php endif; ?>
      <?= csrf_field() ?>
      <div class="fgrid">
        <label class="f wide"><span>Επωνυμία πελάτη</span><input class="input" name="customer" required maxlength="120" value="<?= $v('customer') ?>"></label>
        <label class="f"><span>Ταυτόχρονοι χρήστες</span><input class="input" type="number" name="users" min="1" max="999" required value="<?= $v('users', '5') ?>"></label>
        <label class="f"><span>Τερματικά</span><input class="input" type="number" name="terminals" min="1" max="999" required value="<?= $v('terminals', '6') ?>"></label>
        <label class="f"><span>Ενεργοί λογαριασμοί (0 = απεριόριστοι)</span><input class="input" type="number" name="named" min="0" max="9999" value="<?= $v('named', '0') ?>"></label>
        <label class="f"><span>Λήξη (κενό = χωρίς λήξη)</span><input class="input" type="date" name="expires" id="licExp" value="<?= $v('expires') ?>">
          <small class="exp-presets"><button type="button" class="chip" data-exp="">Χωρίς</button><button type="button" class="chip" data-exp="1m">1 μήνας</button><button type="button" class="chip" data-exp="1y">1 έτος</button><button type="button" class="chip" data-exp="2y">2 έτη</button></small></label>
        <label class="f wide"><span>Install ID πελάτη (κενό = οποιαδήποτε εγκατάσταση)</span><input class="input mono" name="install" placeholder="XXXX-XXXX-XXXX-XXXX" pattern="[0-9A-Fa-f]{4}(-?[0-9A-Fa-f]{4}){3}" value="<?= $v('install') ?>">
          <small><button type="button" class="chip" data-install="<?= e($installId) ?>">Αυτή η εγκατάσταση (<?= e($installId) ?>)</button></small></label>
        <?= partial('security/_lic_modules', ['limit' => $old ? !empty($old['modules_limit']) : true, 'sel' => $old && !empty($old['modules_limit']) ? (array) ($old['modules'] ?? []) : null,
            'active' => $B ? (is_array($B['modules'] ?? null) ? $B['modules'] : 'all') : false]) ?>
        <label class="f wide"><span>Σημείωση (μόνο για εσάς)</span><input class="input" name="note" maxlength="200" placeholder="π.χ. τιμολόγιο 123, ανανέωση" value="<?= $v('note') ?>"></label>
        <?php if (can('license.manage')): ?><label class="f toggle wide"><input type="checkbox" name="install_here" value="1"><span><b>Εγκατάσταση και σε αυτή την εφαρμογή</b><small>Μόνο αν το Install ID είναι κενό ή αυτής της εγκατάστασης.</small></span></label><?php endif; ?>
      </div>
      <div class="save-row"><button class="btn primary"><?= icon($B ? 'eye' : 'key', 16) ?> <?= $B ? 'Τι αλλάζει →' : 'Έκδοση άδειας' ?></button></div>
    </form>

    <h3 class="issuer-h" id="issuer-verify">Έλεγχος κλειδιού</h3>
    <form method="post" action="/license/issuer/verify">
      <?= csrf_field() ?>
      <textarea class="input mono key-out" name="key" rows="3" placeholder="MYS1.…" required><?= e((string) ($I['verify']['key'] ?? '')) ?></textarea>
      <div class="save-row"><button class="btn"><?= icon('shield', 16) ?> Έλεγχος</button></div>
    </form>
    <?php if (!empty($I['verify'])): $r = $I['verify']['result']; $vd = (array) ($r['data'] ?? []); ?>
      <div class="verify-res <?= !empty($r['valid']) ? 'ok' : 'bad' ?>">
        <b><?= !empty($r['valid']) ? '✓ Έγκυρη υπογραφή' : '✕ Μη έγκυρο' ?></b><?= !empty($r['error']) ? ' — ' . e((string) $r['error']) : '' ?>
        <?php if ($vd): ?><div class="muted"><?= e((string) ($vd['customer'] ?? '—')) ?> · <?= (int) ($vd['users'] ?? 0) ?> χρήστες · <?= (int) ($vd['terminals'] ?? 0) ?> τερματικά · <?= !empty($vd['expires']) ? 'λήξη ' . e(date('d/m/Y', strtotime((string) $vd['expires']))) : 'χωρίς λήξη' ?> · <?= !empty($vd['install']) ? 'Install ID ' . e((string) $vd['install']) : 'οποιαδήποτε εγκατάσταση' ?> · <?= e(\App\Core\LicenseIssuer::modulesText(isset($vd['modules']) && is_array($vd['modules']) ? $vd['modules'] : null)) ?></div><?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="issuer-hh"><h3 class="issuer-h">Ιστορικό εκδόσεων (<?= count($I['history']) ?>)</h3><?php if (count($I['history']) > 5): ?><label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Πελάτης, Install ID, σημείωση…" data-ih-q></label><?php endif; ?></div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Έκδοση</th><th>Πελάτης</th><th>Όρια</th><th>Λήξη</th><th>Install ID</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($I['history'] as $i => $h): $exp = $h['expires'] ?? null; $expired = $exp && strtotime($exp . ' 23:59:59') < time(); ?>
        <tr data-ih="<?= e(mb_strtolower((string) $h['customer'] . ' ' . ($h['install'] ?? '') . ' ' . ($h['note'] ?? '') . ' ' . ($h['by'] ?? ''))) ?>">
          <td><?= e(date('d/m/Y H:i', strtotime((string) $h['at']))) ?><small class="muted block"><?= e((string) ($h['by'] ?? '')) ?><?= !empty($h['note']) ? ' · ' . e((string) $h['note']) : '' ?></small></td>
          <td><b><?= e((string) $h['customer']) ?></b> <?= $kb($h['kind'] ?? null) ?><small class="muted block"><?= e(\App\Core\LicenseIssuer::modulesText($h['modules'] ?? null)) ?></small><?php if (!empty($h['changes']) && ($h['kind'] ?? '') !== 'new'): ?><small class="block tl-chg-s"><?= e(implode(' · ', (array) $h['changes'])) ?></small><?php endif; ?></td>
          <td class="num"><?= (int) $h['users'] ?> χρήστες · <?= (int) $h['terminals'] ?> τερματικά</td>
          <td><?= $exp ? e(date('d/m/Y', strtotime($exp))) . ' <span class="badge ' . ($expired ? 'bad">έληξε' : 'ok">ενεργή') . '</span>' : '<span class="badge ok">Χωρίς λήξη</span>' ?></td>
          <td class="mono"><?= e((string) ($h['install'] ?? '') ?: 'οποιαδήποτε') ?></td>
          <td><?php if (!empty($h['key'])): ?><textarea class="sr-key" id="hk<?= $i ?>" readonly><?= e((string) $h['key']) ?></textarea><button type="button" class="btn ghost sm" data-copy="#hk<?= $i ?>">Αντιγραφή</button><?php if (!empty($h['ref'])): ?> <a class="btn ghost sm" href="<?= !empty($h['for_tenant']) ? '/tenants/' . (int) $h['for_tenant'] . '/license' : '/license?base=' . e($h['ref']) . '#issuer-form' ?>" title="Αναβάθμιση, υποβάθμιση ή ανανέωση με βάση αυτή την έκδοση"><?= icon('edit', 13) ?> Αλλαγή</a><?php endif; ?><?php else: ?><small class="muted">χωρίς αποθηκευμένο κλειδί</small><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$I['history']): ?><tr><td colspan="6" class="muted">Δεν έχουν εκδοθεί άδειες.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<script>(function () { var q = document.querySelector('[data-ih-q]'); if (q) { q.addEventListener('input', function () { var v = q.value.trim().toLowerCase(); document.querySelectorAll('[data-ih]').forEach(function (r) { r.hidden = v !== '' && r.dataset.ih.indexOf(v) < 0; }); }); } })();
if (location.hash === '#issuer') { var p = document.querySelector('[data-issuer-pw]'); if (p) { p.focus(); } }</script>
