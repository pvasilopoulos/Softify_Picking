<?php
use App\Core\Audit;
use App\Core\License;
use App\Core\Perms;

$L = $license;
$state = $L['licensed'] ? ($L['grace'] ? 'warn' : 'ok') : 'bad';
$stateText = $L['licensed'] ? ($L['grace'] ? 'Έληξε — περίοδος χάριτος' : 'Ενεργή άδεια') : ($L['error'] ? 'Μη έγκυρη άδεια' : 'Χωρίς άδεια');
$left = $L['days_left'];
/** Μετρητής χρήσης: τιμή / όριο με μπάρα */
$meter = static function (string $label, string $ic, int $used, int $max, string $hint = '', string $href = '') {
    $pct = $max > 0 ? min(100, (int) round($used * 100 / $max)) : 0;
    $cls = $max === 0 ? 'inf' : ($pct >= 100 ? 'bad' : ($pct >= 80 ? 'warn' : 'ok'));
    return '<div class="meter ' . $cls . '"><div class="meter-top"><span class="meter-ic">' . icon($ic, 16) . '</span><span>' . e($label) . '</span></div>'
        . '<div class="meter-val num"><b>' . $used . '</b><span>/ ' . ($max > 0 ? $max : '∞') . '</span></div>'
        . '<div class="meter-bar"><i style="width:' . ($max > 0 ? max(2, $pct) : 100) . '%"></i></div>'
        . '<div class="meter-foot"><small>' . e($hint) . ($max > 0 ? ' · <b class="meter-free">' . ($max - $used > 0 ? ($max - $used) . ' ελεύθερ' . ($max - $used === 1 ? 'η' : 'ες') : 'καμία ελεύθερη') . '</b>' : '') . '</small>'
        . ($href !== '' ? '<a href="' . e($href) . '" class="meter-go">Διαχείριση ' . icon('arrow-r', 12) . '</a>' : '') . '</div></div>';
};
// Χρονογραμμή ισχύος: από την εγκατάσταση του κλειδιού έως τη λήξη
$tl = null;
if ($L['licensed'] && $L['expires'] && $installedAt) {
    $t0 = strtotime(substr((string) $installedAt, 0, 10)); $t1 = strtotime((string) $L['expires']);
    if ($t1 > $t0) {
        $tl = ['from' => $t0, 'to' => $t1, 'pct' => max(0, min(100, (int) round((time() - $t0) * 100 / ($t1 - $t0))))];
    }
}
// Έλεγχος ασφαλείας: [τόνος, εικονίδιο, τίτλος, λεπτομέρεια, σύνδεσμος, κείμενο συνδέσμου]
$C = $checks;
$chk = [];
$chk[] = $C['idle'] <= 60 ? ['ok', 'clock', 'Αποσύνδεση μετά από ' . $C['idle'] . '′ αδράνειας', 'Οι ξεχασμένες συνδέσεις κλείνουν γρήγορα.', '', '']
    : ($C['idle'] <= 240 ? ['info', 'clock', 'Αποσύνδεση μετά από ' . ($C['idle'] >= 120 ? round($C['idle'] / 60, 1) . ' ώρες' : $C['idle'] . '′'), 'Λογικό για βάρδιες· πιο σύντομο όριο ελευθερώνει θέσεις άδειας νωρίτερα.', '#policy', 'Αλλαγή']
    : ['warn', 'clock', 'Μεγάλο όριο αδράνειας (' . round($C['idle'] / 60, 1) . ' ώρες)', 'Ανοιχτές συνδέσεις κρατούν θέσεις άδειας και μένουν εκτεθειμένες.', '#policy', 'Αλλαγή']);
$chk[] = $C['single'] ? ['ok', 'lock', 'Μία σύνδεση ανά χρήστη', 'Ο ίδιος λογαριασμός δεν χρησιμοποιείται ταυτόχρονα από δύο συσκευές.', '', '']
    : ['info', 'lock', 'Επιτρέπονται πολλές συνδέσεις ανά χρήστη', 'Κοινόχρηστοι λογαριασμοί δεν εντοπίζονται εύκολα.', '#policy', 'Αλλαγή'];
$chk[] = $C['failed24'] ? ['warn', 'shield', $C['failed24'] . ' αποτυχημένες συνδέσεις το 24ωρο', 'Ελέγξτε αν πρόκειται για ξεχασμένο κωδικό ή απόπειρα πρόσβασης.', can('audit.view') ? '/audit?level=security' : '', 'Audit log']
    : ['ok', 'shield', 'Καμία αποτυχημένη σύνδεση το 24ωρο', '', '', ''];
if ($C['locked']) {
    $chk[] = ['warn', 'lock', $C['locked'] . ($C['locked'] === 1 ? ' κλειδωμένος λογαριασμός' : ' κλειδωμένοι λογαριασμοί'), 'Ξεκλειδώνουν αυτόματα ή από τη σελίδα του χρήστη.', can('users.manage') ? '/users' : '', 'Χρήστες'];
}
if ($C['nosecret']) {
    $chk[] = ['warn', 'key', $C['nosecret'] . ($C['nosecret'] === 1 ? ' χρήστης' : ' χρήστες') . ' χωρίς κωδικό ή PIN', 'Δεν μπορούν να συνδεθούν μέχρι να οριστεί κωδικός ή PIN.', can('users.manage') ? '/users' : '', 'Χρήστες'];
}
if ($C['mustc']) {
    $chk[] = ['info', 'key', $C['mustc'] . ($C['mustc'] === 1 ? ' χρήστης θα αλλάξει' : ' χρήστες θα αλλάξουν') . ' κωδικό', 'Ζητείται νέος κωδικός στην επόμενη σύνδεση.', '', ''];
}
$chk[] = $C['admins'] <= 3 ? ['ok', 'users', $C['admins'] . ($C['admins'] === 1 ? ' διαχειριστής' : ' διαχειριστές'), 'Λίγοι λογαριασμοί με πλήρη δικαιώματα.', '', '']
    : ['warn', 'users', $C['admins'] . ' διαχειριστές', 'Κρατήστε λίγους λογαριασμούς με πλήρη δικαιώματα· οι υπόλοιποι με πιο περιορισμένο ρόλο.', can('users.manage') ? '/users' : '', 'Χρήστες'];
$chk[] = $auditDays === 0 ? ['info', 'activity', 'Το audit log κρατιέται για πάντα', 'Η βάση μεγαλώνει συνεχώς· 1–2 έτη αρκούν συνήθως.', '#policy', 'Αλλαγή']
    : ($auditDays < 90 ? ['warn', 'activity', 'Σύντομη διατήρηση audit log (' . $auditDays . ' ημέρες)', 'Παλαιότερα συμβάντα δεν θα μπορούν να ελεγχθούν.', '#policy', 'Αλλαγή']
    : ['ok', 'activity', 'Διατήρηση audit log ' . ($auditDays >= 365 && $auditDays % 365 === 0 ? ($auditDays / 365) . ($auditDays === 365 ? ' έτος' : ' έτη') : $auditDays . ' ημέρες'), '', '', '']);
$nOk = count(array_filter($chk, static fn($c) => $c[0] === 'ok'));
$nWarn = count(array_filter($chk, static fn($c) => $c[0] === 'warn'));
?>
<div class="topbar"><div><h1>Άδεια χρήσης & ασφάλεια</h1><div class="sub"><?= $L['licensed'] ? 'Αδειοδοτημένο σε ' . e((string) $L['customer']) : 'Χωρίς έγκυρη άδεια' ?></div></div><div class="grow"></div>
  <nav class="lic-nav hide-m"><?php if (can('license.manage')): ?><a href="#lic"><?= icon('shield', 14) ?> Άδεια</a><a href="#policy"><?= icon('sliders', 14) ?> Πολιτική</a><?php endif; ?><?php if ($issuer): ?><a href="#issuer"><?= icon('key', 14) ?> Έκδοση αδειών</a><?php endif; ?></nav></div>
<div class="content lic-page">
  <?= partial('partials/flashes') ?>
  <?php if (can('license.manage')): ?>

  <section class="card lic-hero <?= $state ?>" id="lic">
    <div class="lic-main">
      <div class="lic-seal"><?= icon($state === 'ok' ? 'shield' : 'alert', 26) ?></div>
      <div class="lic-id">
        <span class="badge <?= $state ?>"><span class="dot"></span><?= e($stateText) ?></span>
        <h2><?= e((string) ($L['customer'] ?? 'Χωρίς άδεια')) ?></h2>
        <div class="lic-sub">
          <?php if ($L['expires']): ?>
            Λήξη <b><?= e(date('d/m/Y', strtotime((string) $L['expires']))) ?></b>
            <?php if ($left !== null): ?><span class="lic-left <?= $left < 0 ? 'bad' : ($left <= 30 ? 'warn' : '') ?>"><?= $left >= 0 ? 'σε ' . $left . ' ημέρες' : 'πριν ' . abs($left) . ' ημέρες' ?></span><?php endif; ?>
          <?php elseif ($L['licensed']): ?>Χωρίς ημερομηνία λήξης<?php else: ?>Ισχύουν τα όρια χωρίς άδεια<?php endif; ?>
        </div>
      </div>
      <?php if ($tl): ?>
        <div class="lic-tl" title="Πέρασε το <?= $tl['pct'] ?>% της περιόδου ισχύος">
          <div class="lic-tl-bar <?= $left !== null && $left <= 30 ? 'warn' : '' ?>"><i style="width:<?= $tl['pct'] ?>%"></i><b style="left:<?= $tl['pct'] ?>%"></b></div>
          <div class="lic-tl-ax"><span>Εγκατάσταση <?= e(date('d/m/Y', $tl['from'])) ?></span><?php if ($tl['pct'] >= 15 && $tl['pct'] <= 85): ?><span class="lic-tl-now" style="left:<?= $tl['pct'] ?>%">Σήμερα</span><?php endif; ?><span>Λήξη <?= e(date('d/m/Y', $tl['to'])) ?></span></div>
        </div>
      <?php endif; ?>
      <div class="lic-install">
        <small><?= icon('id', 14) ?> Install ID</small>
        <div class="copy-chip"><code id="instId"><?= e($installId) ?></code><button type="button" class="btn ghost sm" data-copy="#instId" title="Αντιγραφή"><?= icon('copy', 14) ?> Αντιγραφή</button></div>
        <small class="muted">Στείλτε το στον προμηθευτή για νέα ή μεγαλύτερη άδεια.</small>
      </div>
    </div>
    <?php if ($L['licensed'] && $left !== null && $left <= 30): ?>
      <div class="lic-alert <?= $left < 0 ? 'bad' : 'warn' ?>"><?= icon($left < 0 ? 'alert' : 'clock', 16) ?>
        <span><?php if ($left < 0): ?><b>Η άδεια έληξε.</b> Η εφαρμογή λειτουργεί κανονικά για ακόμα <?= License::GRACE_DAYS + $left ?> ημέρ<?= License::GRACE_DAYS + $left === 1 ? 'α' : 'ες' ?> (περίοδος χάριτος) και μετά ισχύουν τα όρια χωρίς άδεια (<?= License::UNLICENSED['users'] ?> χρήστες / <?= License::UNLICENSED['terminals'] ?> τερματικά).
          <?php else: ?><b>Η άδεια λήγει σε <?= $left ?> ημέρ<?= $left === 1 ? 'α' : 'ες' ?>.</b> Ζητήστε ανανέωση από τον προμηθευτή στέλνοντας το Install ID.<?php endif; ?></span>
        <button type="button" class="btn sm" data-copy="#instId"><?= icon('copy', 14) ?> Αντιγραφή Install ID</button></div>
    <?php endif; ?>
    <?php if ($L['error']): ?><div class="flash error lic-err"><?= icon('alert', 16) ?><span><?= e($L['error']) ?></span></div><?php endif; ?>
    <div class="meters">
      <?= $meter('Ταυτόχρονοι χρήστες', 'users', (int) $usage['users'], (int) $L['users'], 'συνδεδεμένοι τώρα', can('sessions.manage') ? '/sessions#ss-live' : '') ?>
      <?= $meter('Τερματικά', 'monitor', (int) $usage['terminals'], (int) $L['terminals'], 'καταχωρημένες συσκευές', can('sessions.manage') ? '/sessions#ss-terms' : '') ?>
      <?= $meter('Ενεργοί λογαριασμοί', 'user', (int) $named, (int) $L['named'], $L['named'] ? 'λογαριασμοί χρηστών' : 'χωρίς όριο λογαριασμών', can('users.manage') ? '/users' : '') ?>
    </div>
    <?php if (\App\Core\Modules::all()): ?><div class="mod-lic"><?= icon("columns", 16) ?><span>Modules: <b><?= e(\App\Core\LicenseIssuer::modulesText($L["modules"] ?? null)) ?></b><?= can("settings.manage") ? " · <a href=\"/settings?pane=modules#modules\">ενεργοποίηση στις Ρυθμίσεις</a>" : "" ?></span></div><?php endif; ?>
    <details class="lic-key" <?= $L['licensed'] ? '' : 'open' ?>>
      <summary><?= icon('key', 16) ?><span><?= $L['licensed'] ? 'Αλλαγή κλειδιού άδειας' : 'Εγκατάσταση κλειδιού άδειας' ?></span><?= icon('chevron', 16) ?></summary>
      <form method="post" action="/license" class="lic-key-form">
        <?= csrf_field() ?>
        <div class="lic-paste"><textarea class="input mono" name="key" rows="3" placeholder="Επικολλήστε εδώ το κλειδί (MYS1.…)" required spellcheck="false" data-lic-key></textarea>
          <button type="button" class="btn ghost sm" data-lic-pastebtn hidden><?= icon('copy', 14) ?> Επικόλληση</button></div>
        <div class="lic-preview" data-lic-preview hidden></div>
        <div class="lic-key-actions">
          <span class="muted">Ψηφιακά υπογεγραμμένο κλειδί. Χωρίς άδεια ισχύουν <?= License::UNLICENSED['users'] ?> χρήστες / <?= License::UNLICENSED['terminals'] ?> τερματικά.</span>
          <?php if ($L['licensed'] || $L['error']): ?><button class="btn sm danger-o" form="licRemove"><?= icon('trash', 14) ?> Αφαίρεση</button><?php endif; ?>
          <button class="btn primary" data-lic-install><?= icon('check', 16) ?> Εγκατάσταση</button>
        </div>
      </form>
      <?php if ($L['licensed'] || $L['error']): ?>
        <form method="post" action="/license" id="licRemove" hidden onsubmit="return confirm('Αφαίρεση της άδειας; Θα ισχύσουν τα όρια χωρίς άδεια.')"><?= csrf_field() ?><input type="hidden" name="remove" value="1"></form>
      <?php endif; ?>
    </details>
  </section>

  <form method="post" action="/license/policy" class="lic-policy" id="policy">
    <?= csrf_field() ?>
    <div class="lic-col">
    <section class="card">
      <div class="card-h"><span class="h-ic"><?= icon('lock', 16) ?></span><div class="h-t"><b>Συνδέσεις</b><small>Αδράνεια και ταυτόχρονες συνδέσεις</small></div></div>
      <div class="card-b">
        <div class="fgrid2">
          <label class="f"><span>Αποσύνδεση σε αδράνεια</span><div class="input-unit"><input class="input" type="number" name="idle_minutes" min="5" max="1440" value="<?= (int) $idle ?>"><em>λεπτά</em></div>
            <small class="lic-pre" data-pre="idle_minutes"><?php foreach ([15 => '15′', 30 => '30′', 60 => '1 ώρα', 120 => '2 ώρες', 480 => 'βάρδια 8ω'] as $k => $l): ?><button type="button" data-v="<?= $k ?>"><?= $l ?></button><?php endforeach; ?></small></label>
          <label class="f"><span>Διατήρηση audit log</span><div class="input-unit"><input class="input" type="number" name="audit_days" min="0" max="3650" value="<?= (int) $auditDays ?>"><em>ημέρες</em></div>
            <small class="lic-pre" data-pre="audit_days"><?php foreach ([90 => '3 μήνες', 365 => '1 έτος', 730 => '2 έτη', 1825 => '5 έτη', 0 => 'για πάντα'] as $k => $l): ?><button type="button" data-v="<?= $k ?>"><?= $l ?></button><?php endforeach; ?></small></label>
        </div>
        <label class="switch-row"><input type="checkbox" name="single_session" value="1" <?= $single ? 'checked' : '' ?>><i class="sw"></i><span><b>Μία σύνδεση ανά χρήστη</b><small>Ο ίδιος χρήστης δεν συνδέεται ταυτόχρονα από δεύτερο τερματικό· μπορεί να «πάρει» τη σύνδεση, κλείνοντας την άλλη.</small></span></label>
        <p class="note"><?= icon('info', 15) ?><span>Ένα ανοιχτό παράθυρο της εφαρμογής κρατά τη σύνδεση ενεργή· όταν κλείσει, η θέση ελευθερώνεται μετά το όριο αδράνειας.</span></p>
      </div>
    </section>

    <section class="card lic-chk" id="checks">
      <div class="card-h"><span class="h-ic"><?= icon('shield', 16) ?></span><div class="h-t"><b>Έλεγχος ασφαλείας</b><small>Γρήγορη εικόνα της τρέχουσας πολιτικής και των λογαριασμών</small></div>
        <span class="lic-score <?= $nWarn ? 'warn' : 'ok' ?>"><?= $nOk ?>/<?= count($chk) ?> εντάξει</span></div>
      <ul class="chk-list">
        <?php foreach ($chk as [$tone, $ic, $t, $d, $href, $hl]): ?>
          <li class="chk <?= $tone ?>"><span class="chk-ic"><?= icon($tone === 'ok' ? 'check' : ($tone === 'warn' ? 'alert' : $ic), 14) ?></span>
            <span class="chk-b"><b><?= e($t) ?></b><?= $d !== '' ? '<small>' . e($d) . '</small>' : '' ?></span>
            <?php if ($href !== ''): ?><a class="chk-go" href="<?= e($href) ?>"><?= e($hl) ?> <?= icon('arrow-r', 12) ?></a><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </section>
    </div>

    <section class="card">
      <div class="card-h"><span class="h-ic"><?= icon('activity', 16) ?></span><div class="h-t"><b>Καταγραφή ανά ενότητα</b><small>Τα συμβάντα ασφαλείας καταγράφονται πάντα</small></div>
        <div class="lic-all"><span class="muted">Όλες:</span><?php foreach (Audit::LEVELS as $k => $kl): ?><button type="button" class="chip-b" data-lvl-all="<?= $k ?>"><?= e($kl) ?></button><?php endforeach; ?></div></div>
      <div class="lvl-list">
        <?php foreach (Perms::moduleLabels() as $m => $l): $cur = $levels[$m] ?? 'basic'; ?>
          <div class="lvl-row"><span><?= e($l) ?><?php $vn = $vol[$m] ?? 0; ?><small class="lvl-vol" title="Μέσος όρος εγγραφών ημέρας, τελευταίες 7 ημέρες"><?= $vn ? '~' . number_format($vn, 0, ',', '.') . ' / ημέρα' : 'καμία εγγραφή' ?></small><em class="lvl-was" hidden></em></span>
            <div class="seg sm lvl"><?php foreach (Audit::LEVELS as $k => $kl): ?><label><input type="radio" name="level[<?= e($m) ?>]" value="<?= $k ?>" <?= $cur === $k ? 'checked' : '' ?>><?= e($kl) ?></label><?php endforeach; ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="lvl-legend">
        <span><b>Μόνο ασφάλεια</b>συνδέσεις, αρνήσεις, αλλαγές δικαιωμάτων</span>
        <span><b>Βασικό</b>+ συγχρονισμός, picking, εκτέλεση, vouchers</span>
        <span><b>Αναλυτικό</b>+ κάθε σελίδα / ενέργεια με διάρκεια</span>
      </div>
    </section>
    <div class="lic-save" data-pol-bar><span class="muted" data-pol-state>Οι αλλαγές ισχύουν αμέσως για νέες συνδέσεις.</span>
      <span class="lic-save-b"><button type="button" class="btn ghost sm" data-pol-undo hidden><?= icon('undo', 14) ?> Αναίρεση</button><button class="btn primary" data-pol-save><?= icon('check', 16) ?> Αποθήκευση πολιτικής</button></span></div>
  </form>
  <?php endif; ?>
<?php if ($issuer): ?>
  <?= partial('security/_issuer', ['I' => $issuer, 'installId' => $installId]) ?>
<?php endif; ?>
</div>
<script>
(function () {
  var inst = <?= json_encode($installId) ?>;
  // Προεπισκόπηση κλειδιού (η υπογραφή ελέγχεται στον server κατά την εγκατάσταση)
  var ta = document.querySelector('[data-lic-key]'), pv = document.querySelector('[data-lic-preview]'), btn = document.querySelector('[data-lic-install]'), pb = document.querySelector('[data-lic-pastebtn]');
  function b64(s) { s = s.replace(/-/g, '+').replace(/_/g, '/'); while (s.length % 4) { s += '='; } return decodeURIComponent(escape(atob(s))); }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fmt(d) { var p = String(d).split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : d; }
  function check() {
    var v = ta.value.replace(/\s+/g, ''), p = v.split('.');
    if (!v) { pv.hidden = true; btn.disabled = false; return; }
    var d = null;
    if (p.length === 3 && p[0] === 'MYS1') { try { d = JSON.parse(b64(p[1])); } catch (e) { d = null; } }
    pv.hidden = false;
    if (!d) { pv.className = 'lic-preview bad'; pv.innerHTML = '✕ Δεν μοιάζει με κλειδί άδειας. Πρέπει να ξεκινά με <code>MYS1.</code> και να έχει τρία μέρη χωρισμένα με τελεία.'; btn.disabled = true; return; }
    var bad = d.install && String(d.install).replace(/-/g, '').toUpperCase() !== String(inst).replace(/-/g, '').toUpperCase();
    var exp = d.expires ? new Date(d.expires + 'T23:59:59') : null, past = exp && exp < new Date();
    pv.className = 'lic-preview ' + (bad || past ? 'bad' : 'ok');
    pv.innerHTML = '<b>' + esc(d.customer || '—') + '</b>'
      + '<span>' + (d.users | 0) + ' χρήστες</span><span>' + (d.terminals | 0) + ' τερματικά</span>'
      + '<span>' + (d.named ? (d.named | 0) + ' λογαριασμοί' : 'απεριόριστοι λογαριασμοί') + '</span>'
      + '<span class="' + (past ? 'x' : '') + '">' + (d.expires ? (past ? 'έληξε ' : 'λήξη ') + fmt(d.expires) : 'χωρίς λήξη') + '</span>'
      + '<span class="' + (bad ? 'x' : '') + '">' + (d.install ? (bad ? 'για άλλη εγκατάσταση (' + esc(d.install) + ')' : 'για αυτή την εγκατάσταση') : 'οποιαδήποτε εγκατάσταση') + '</span>'
      + '<small>Η ψηφιακή υπογραφή ελέγχεται κατά την εγκατάσταση.</small>';
    btn.disabled = !!bad;
  }
  if (ta) {
    ta.addEventListener('input', check);
    if (navigator.clipboard && navigator.clipboard.readText) {
      pb.hidden = false;
      pb.addEventListener('click', function () { navigator.clipboard.readText().then(function (t) { ta.value = t.trim(); check(); }).catch(function () {}); });
    }
  }

  // Πολιτική: προτεινόμενες τιμές, όλα τα επίπεδα μαζί, παρακολούθηση αλλαγών
  var pol = document.getElementById('policy');
  if (!pol) { return; }
  var init = {};
  function snap() { var o = {}; Array.prototype.forEach.call(pol.elements, function (el) { if (!el.name || el.type === 'hidden') { return; } if (el.type === 'radio') { if (el.checked) { o[el.name] = el.value; } } else if (el.type === 'checkbox') { o[el.name] = el.checked ? '1' : ''; } else { o[el.name] = el.value; } }); return o; }
  init = snap();
  var state = pol.querySelector('[data-pol-state]'), undo = pol.querySelector('[data-pol-undo]'), bar = pol.querySelector('[data-pol-bar]'), base = state.textContent;
  var lvlText = <?= json_encode(Audit::LEVELS, JSON_UNESCAPED_UNICODE) ?>;
  function refresh() {
    var cur = snap(), n = 0;
    Object.keys(init).forEach(function (k) { if (cur[k] !== init[k]) { n++; } });
    pol.querySelectorAll('.lvl-row').forEach(function (r) {
      var i = r.querySelector('input:checked'), w = r.querySelector('.lvl-was'), ch = i && init[i.name] !== i.value;
      r.classList.toggle('chg', !!ch); w.hidden = !ch; if (ch) { w.textContent = 'ήταν: ' + lvlText[init[i.name]]; }
    });
    pol.querySelectorAll('.lic-pre').forEach(function (p) {
      var v = pol.elements[p.dataset.pre].value;
      p.querySelectorAll('button').forEach(function (b) { b.classList.toggle('on', b.dataset.v === v); });
      pol.elements[p.dataset.pre].closest('.f').classList.toggle('chg', v !== init[p.dataset.pre]);
    });
    var sw = pol.elements.single_session; if (sw) { sw.closest('.switch-row').classList.toggle('chg', (sw.checked ? '1' : '') !== init.single_session); }
    pol.querySelectorAll('[data-lvl-all]').forEach(function (b) {
      var all = true; pol.querySelectorAll('.lvl-row').forEach(function (r) { var i = r.querySelector('input:checked'); if (!i || i.value !== b.dataset.lvlAll) { all = false; } });
      b.classList.toggle('on', all);
    });
    state.innerHTML = n ? '<b>' + n + (n === 1 ? ' αλλαγή' : ' αλλαγές') + '</b> δεν έχ' + (n === 1 ? 'ει' : 'ουν') + ' αποθηκευτεί · Ctrl+S' : base;
    undo.hidden = !n; bar.classList.toggle('dirty', n > 0); pol.dataset.dirty = n ? '1' : '';
  }
  pol.addEventListener('input', refresh); pol.addEventListener('change', refresh);
  pol.querySelectorAll('.lic-pre button').forEach(function (b) { b.addEventListener('click', function () { var inp = pol.elements[b.parentNode.dataset.pre]; inp.value = b.dataset.v; refresh(); }); });
  pol.querySelectorAll('[data-lvl-all]').forEach(function (b) { b.addEventListener('click', function () { pol.querySelectorAll('.lvl-row input[value="' + b.dataset.lvlAll + '"]').forEach(function (i) { i.checked = true; }); refresh(); }); });
  undo.addEventListener('click', function () {
    Array.prototype.forEach.call(pol.elements, function (el) { if (!el.name || !(el.name in init)) { return; } if (el.type === 'radio') { el.checked = init[el.name] === el.value; } else if (el.type === 'checkbox') { el.checked = init[el.name] === '1'; } else { el.value = init[el.name]; } });
    refresh();
  });
  pol.addEventListener('submit', function () { pol.dataset.dirty = ''; });
  window.addEventListener('beforeunload', function (e) { if (pol.dataset.dirty) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's' && pol.dataset.dirty) { e.preventDefault(); pol.requestSubmit ? pol.requestSubmit() : pol.submit(); } });
  refresh();
})();
</script>