<?php
use App\Core\Auth;
use App\Core\Perms;
use App\Core\Sessions;

$now = time();
$me = (int) ($_SESSION['sess'] ?? 0);
$hue = crc32((string) $u['username']) % 360;
$ini = mb_strtoupper(mb_substr((string) $u['name'], 0, 1));
$dur = static function (int $sec): string {
    $m = max(0, intdiv($sec, 60));
    if ($m < 1) {
        return '<1′';
    }
    return $m >= 1440 ? intdiv($m, 1440) . 'ημ ' . intdiv($m % 1440, 60) . 'ω' : ($m >= 60 ? intdiv($m, 60) . 'ω ' . ($m % 60) . '′' : $m . '′');
};
$isMobile = static fn(?string $ua): bool => (bool) preg_match('/Android|iPhone|iPad|Mobile/i', (string) $ua);
$days = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];
$dayLabel = static function (string $ts) use ($days, $now): string {
    $d = date('Y-m-d', strtotime($ts));
    return match ($d) {
        date('Y-m-d', $now) => 'Σήμερα',
        date('Y-m-d', $now - 86400) => 'Χθες',
        default => $days[(int) date('w', strtotime($ts))] . ' ' . date('d/m', strtotime($ts)),
    };
};
$reasonTone = static fn(?string $r): string => match ($r) {
    'timeout' => 'warn', 'kicked', 'terminal_blocked', 'user_disabled', 'license' => 'bad', 'takeover', 'replaced', 'self', 'password' => 'brand', default => '',
};

$active = array_values(array_filter($sessions, static fn($s) => $s['ended_at'] === null));
$ended = array_values(array_filter($sessions, static fn($s) => $s['ended_at'] !== null));
$others = count(array_filter($active, static fn($s) => (int) $s['id'] !== $me));
$cur = null;
foreach ($active as $s) {
    if ((int) $s['id'] === $me) {
        $cur = $s;
    }
}

// Κατάσταση ασφαλείας
$pwAge = $u['password_changed_at'] ? intdiv($now - strtotime((string) $u['password_changed_at']), 86400) : null;
$checks = [
    ['ok' => !$forced, 'ic' => 'shield', 't' => $forced ? 'Απαιτείται αλλαγή στοιχείων' : 'Χωρίς αρχικό κωδικό ή PIN',
        's' => $forced ? 'Αλλάξτε κωδικό ή PIN για να συνεχίσετε' : 'Τα στοιχεία σύνδεσης είναι προσωπικά'],
    ['ok' => (bool) $u['password_hash'] && ($pwAge === null || $pwAge <= 365), 'ic' => 'lock',
        't' => !$u['password_hash'] ? 'Χωρίς κωδικό' : ($pwAge === null ? 'Κωδικός ορισμένος' : 'Κωδικός: αλλαγή ' . ($pwAge < 1 ? 'σήμερα' : 'πριν από ' . $pwAge . ($pwAge === 1 ? ' ημέρα' : ' ημέρες'))),
        's' => !$u['password_hash'] ? 'Συνδέεστε μόνο με PIN· ορίστε κωδικό για τον υπολογιστή' : ($pwAge !== null && $pwAge > 365 ? 'Πάνω από έναν χρόνο· καλό είναι να τον αλλάξετε' : 'Για σύνδεση από υπολογιστή')],
    ['ok' => (bool) $u['pin_hash'], 'ic' => 'key', 't' => $u['pin_hash'] ? 'PIN ορισμένο' : 'Χωρίς PIN',
        's' => $u['pin_hash'] ? 'Γρήγορη σύνδεση σε PDA και κινητό' : 'Ορίστε PIN για γρήγορη σύνδεση σε PDA / κινητό'],
    ['ok' => $others === 0, 'ic' => 'monitor', 't' => $others === 0 ? 'Συνδεδεμένοι μόνο εδώ' : 'Συνδεδεμένοι και σε ' . $others . ($others === 1 ? ' άλλο τερματικό' : ' άλλα τερματικά'),
        's' => $others === 0 ? 'Καμία άλλη ενεργή σύνδεση' : 'Αν δεν τα αναγνωρίζετε, αποσυνδεθείτε από αυτά'],
];
$score = count(array_filter($checks, static fn($c) => $c['ok']));

// Δικαιώματα ανά module
$all = in_array('*', $perms, true);
$mods = [];
foreach (Perms::catalog() as $mk => [$ml, $mp]) {
    $has = $all ? array_keys($mp) : array_values(array_intersect(array_keys($mp), $perms));
    $mods[] = ['k' => $mk, 'label' => $ml, 'has' => $has, 'perms' => $mp];
}
$nPerm = array_sum(array_map(static fn($m) => count($m['has']), $mods));
$nAll = count(Perms::all());
?>
<div class="topbar">
  <div><h1>Ο λογαριασμός μου</h1><div class="sub">Προφίλ, στοιχεία σύνδεσης, συνδέσεις και προτιμήσεις</div></div>
  <nav class="lic-nav ac-nav">
    <a href="#acc-pw"><?= icon('lock', 14) ?> Κωδικός & PIN</a>
    <a href="#acc-sessions"><?= icon('monitor', 14) ?> Συνδέσεις<?= $others ? ' <i class="ac-n">' . ($others + 1) . '</i>' : '' ?></a>
    <a href="#acc-prefs"><?= icon('sliders', 14) ?> Προτιμήσεις</a>
  </nav>
</div>
<div class="content ac">
  <?= partial('partials/flashes') ?>

  <?php if ($forced): ?>
    <div class="ac-forced"><span class="ac-forced-ic"><?= icon('lock', 20) ?></span>
      <div><b>Πρέπει να αλλάξετε τα στοιχεία σύνδεσης πριν συνεχίσετε</b>
        <span>Ο λογαριασμός σας έχει αρχικό κωδικό ή PIN, ή ο διαχειριστής ζήτησε αλλαγή. Οι υπόλοιπες σελίδες ανοίγουν μόλις αποθηκεύσετε.</span></div></div>
  <?php endif; ?>

  <!-- Προφίλ -->
  <section class="card ac-hero">
    <span class="avatar us-av ac-av" style="--h:<?= $hue ?>"><?= e($ini) ?><i class="us-dot"></i></span>
    <div class="ac-id">
      <h2><?= e($u['name']) ?></h2>
      <div class="ac-tags">
        <span class="mono ac-user"><?= icon('user', 13) ?><?= e($u['username']) ?></span>
        <span class="badge brand"><?= e(Auth::roleLabel($u['role'])) ?></span>
        <?php if ($company !== ''): ?><span class="badge"><?= icon('database', 12) ?> <?= e($company) ?></span><?php endif; ?>
        <?php if (can('tenants.manage')): ?><span class="badge warn"><?= icon('shield', 12) ?> Super admin</span><?php endif; ?>
      </div>
    </div>
    <dl class="ac-facts">
      <div><dt>Σε αυτή τη σύνδεση</dt><dd><?= $cur ? e(dt($cur['started_at'], 'H:i')) . ' · ' . ($cur['mode'] === 'pin' ? 'με PIN' : 'με κωδικό') : '—' ?></dd>
        <small><?= $cur ? e(($cur['terminal_name'] ?? '—')) : '' ?></small></div>
      <div><dt>Μέλος από</dt><dd><?= e(dt($u['created_at'], 'd/m/Y')) ?></dd><small><?= e(ago($u['created_at'])) ?></small></div>
      <div><dt>Σταθμός εργασίας</dt><dd><?= $ws ? e($ws['name']) : '<span class="muted">Αυτόματα</span>' ?></dd><small><?= $ws ? 'ορισμένος στον λογαριασμό' : 'από τον υπολογιστή' ?></small></div>
      <div class="ac-score <?= $score === count($checks) ? 'ok' : ($forced ? 'bad' : 'warn') ?>"><dt>Ασφάλεια</dt><dd><?= $score ?>/<?= count($checks) ?></dd>
        <small><?= $score === count($checks) ? 'όλα εντάξει' : 'δείτε παρακάτω' ?></small></div>
    </dl>
  </section>

  <div class="ac-grid">
    <!-- Κωδικός & PIN -->
    <form method="post" action="/account/password" class="card ac-pw" id="acc-pw" autocomplete="off" data-ac-form data-user="<?= e(mb_strtolower((string) $u['username'])) ?>">
      <?= csrf_field() ?>
      <div class="card-h"><span class="h-ic"><?= icon('lock', 16) ?></span><div class="h-t"><b>Αλλαγή κωδικού / PIN</b><small>Συμπληρώστε ό,τι θέλετε να αλλάξετε: κωδικό, PIN ή και τα δύο</small></div></div>
      <div class="ac-body">
        <label class="f ac-cur"><span>Τρέχων κωδικός ή PIN</span>
          <span class="ac-in"><input class="input" type="password" name="current" required autocomplete="current-password" data-ac-cur <?= $forced ? 'autofocus' : '' ?>>
            <button type="button" class="ac-eye" data-ac-eye title="Εμφάνιση" aria-label="Εμφάνιση"><?= icon('eye', 16) ?></button></span></label>

        <div class="ac-two">
          <fieldset class="ac-box" data-ac-box="pw">
            <legend><?= icon('lock', 14) ?> Νέος κωδικός <small>για υπολογιστή</small></legend>
            <label class="f"><span>Νέος κωδικός</span>
              <span class="ac-in"><input class="input" type="password" name="password" autocomplete="new-password" data-ac-pw>
                <button type="button" class="ac-eye" data-ac-eye title="Εμφάνιση" aria-label="Εμφάνιση"><?= icon('eye', 16) ?></button></span></label>
            <div class="ac-meter" data-ac-meter><i></i><i></i><i></i><i></i><span data-ac-meter-t></span></div>
            <label class="f"><span>Επιβεβαίωση</span>
              <span class="ac-in"><input class="input" type="password" name="password2" autocomplete="new-password" data-ac-pw2></span></label>
            <ul class="ac-rules">
              <li data-r="len">Τουλάχιστον 8 χαρακτήρες</li>
              <li data-r="mix">Γράμματα και αριθμοί</li>
              <li data-r="user">Χωρίς το όνομα χρήστη</li>
              <li data-r="match">Η επιβεβαίωση ταιριάζει</li>
            </ul>
          </fieldset>
          <fieldset class="ac-box" data-ac-box="pin">
            <legend><?= icon('key', 14) ?> Νέο PIN <small>για PDA / κινητό</small></legend>
            <label class="f"><span>Νέο PIN</span>
              <span class="ac-in"><input class="input mono ac-pin" type="password" name="pin" inputmode="numeric" maxlength="8" autocomplete="off" data-ac-pin>
                <button type="button" class="ac-eye" data-ac-eye title="Εμφάνιση" aria-label="Εμφάνιση"><?= icon('eye', 16) ?></button></span></label>
            <div class="ac-dots" data-ac-dots aria-hidden="true"><?= str_repeat('<i></i>', 8) ?></div>
            <ul class="ac-rules">
              <li data-r="digits">4–8 ψηφία</li>
              <li data-r="easy">Όχι ίδια ή διαδοχικά (1111, 1234)</li>
            </ul>
            <p class="ac-note"><?= $u['pin_hash'] ? 'Έχετε ήδη PIN· αφήστε το κενό αν δεν θέλετε να το αλλάξετε.' : 'Δεν έχετε PIN ακόμα.' ?></p>
          </fieldset>
        </div>
      </div>
      <div class="ac-foot">
        <span class="ac-warn"><?= icon('info', 14) ?> <span data-ac-msg>Με την αλλαγή <?= $others ? 'αποσυνδέεστε από <b>' . $others . ($others === 1 ? ' άλλο τερματικό' : ' άλλα τερματικά') . '</b>' : 'αποσυνδέεστε από τα άλλα τερματικά' ?>· αυτή η σύνδεση μένει.</span></span>
        <button class="btn primary lg" data-ac-go disabled><?= icon('check', 17) ?> <span data-ac-go-t>Αποθήκευση</span></button>
      </div>
    </form>

    <div class="ac-side">
      <!-- Ασφάλεια -->
      <section class="card">
        <div class="card-h"><span class="h-ic"><?= icon('shield', 16) ?></span><div class="h-t"><b>Ασφάλεια λογαριασμού</b><small><?= $score ?> από <?= count($checks) ?> εντάξει</small></div></div>
        <ul class="ac-checks">
          <?php foreach ($checks as $c): ?>
            <li class="<?= $c['ok'] ? 'ok' : 'warn' ?>"><span class="ac-ck"><?= icon($c['ok'] ? 'check' : 'alert', 14) ?></span>
              <span><b><?= e($c['t']) ?></b><small><?= e($c['s']) ?></small></span></li>
          <?php endforeach; ?>
        </ul>
      </section>

      <!-- Δικαιώματα -->
      <section class="card">
        <div class="card-h"><span class="h-ic"><?= icon('key', 16) ?></span><div class="h-t"><b>Τι μπορώ να κάνω</b><small><?= $all ? 'Πλήρης πρόσβαση (διαχειριστής)' : $nPerm . ' από ' . $nAll . ' δικαιώματα · ρόλος ' . e(Auth::roleLabel($u['role'])) ?></small></div></div>
        <ul class="ac-mods">
          <?php foreach ($mods as $m): $n = count($m['has']); $t = count($m['perms']); ?>
            <li class="<?= $n === 0 ? 'off' : ($n === $t ? 'full' : 'part') ?>" title="<?= e(implode("\n", array_map(static fn($p) => (in_array($p, $m['has'], true) ? '✓ ' : '✗ ') . $m['perms'][$p], array_keys($m['perms'])))) ?>">
              <span><?= e($m['label']) ?></span><i><?= $n ?>/<?= $t ?></i></li>
          <?php endforeach; ?>
        </ul>
        <p class="ac-note ac-pad">Για περισσότερα δικαιώματα απευθυνθείτε στον διαχειριστή.</p>
      </section>

      <?php if (count($tenants) > 1): ?>
        <section class="card">
          <div class="card-h"><span class="h-ic"><?= icon('link', 16) ?></span><div class="h-t"><b>Εταιρείες</b><small>Μπορείτε να ανοίξετε <?= count($tenants) ?></small></div></div>
          <ul class="ac-ten">
            <?php foreach ($tenants as $t): ?>
              <li class="<?= $t['current'] ? 'on' : '' ?>"><span><b><?= e($t['name']) ?></b><small><?= $t['home'] ? 'Κύρια' : e(Auth::roleLabel($t['role'])) ?></small></span>
                <?php if ($t['current']): ?><span class="badge ok">Εδώ</span>
                <?php else: ?><form method="post" action="/switch-tenant"><?= csrf_field() ?><input type="hidden" name="tenant" value="<?= (int) $t['id'] ?>"><button class="btn sm">Μετάβαση <?= icon('arrow-r', 13) ?></button></form><?php endif; ?></li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>
    </div>
  </div>

  <!-- Συνδέσεις -->
  <section class="card list-card ac-sec" id="acc-sessions">
    <div class="card-h"><span class="h-ic"><?= icon('monitor', 16) ?></span><div class="h-t"><b>Οι συνδέσεις μου</b><small><?= count($active) ?> ενεργ<?= count($active) === 1 ? 'ή' : 'ές' ?> · οι τελευταίες <?= count($sessions) ?> συνεδρίες</small></div>
      <?php if ($others && !$forced): ?>
        <form method="post" action="/account/sessions/others" data-confirm="Αποσύνδεση από <?= $others === 1 ? 'το άλλο τερματικό' : 'τα ' . $others . ' άλλα τερματικά' ?>; Ό,τι δεν έχει αποθηκευτεί εκεί θα χαθεί. Αυτή η σύνδεση μένει."><?= csrf_field() ?>
          <button class="btn sm ss-kick"><?= icon('logout', 14) ?> Αποσύνδεση από τα άλλα</button></form>
      <?php endif; ?></div>
    <?php if ($active): ?>
      <div class="ss-live">
        <?php foreach ($active as $s): $isMe = (int) $s['id'] === $me; $mob = $isMobile($s['user_agent']); ?>
          <div class="ss-c <?= $isMe ? 'ss-mine-c' : '' ?>">
            <div class="ss-c-top">
              <span class="ac-dev"><?= icon($mob ? 'scan' : 'monitor', 18) ?></span>
              <div class="cust"><b><?= e($s['terminal_name'] ?? 'Άγνωστο τερματικό') ?><?= $isMe ? ' <span class="badge ok">Αυτή η σύνδεση</span>' : '' ?></b>
                <small><?= e(Sessions::agent($s['user_agent'])) ?><?= $s['hostname'] ? ' · <span class="mono">' . e($s['hostname']) . '</span>' : '' ?></small></div>
            </div>
            <dl class="ss-dl">
              <dt><?= icon('link', 13) ?></dt><dd><span class="mono"><?= e((string) $s['ip']) ?></span></dd>
              <dt><?= icon($s['mode'] === 'pin' ? 'key' : 'lock', 13) ?></dt><dd>Με <?= $s['mode'] === 'pin' ? 'PIN' : 'κωδικό' ?> · από <?= e(dt($s['started_at'], 'H:i')) ?><?= date('Y-m-d', strtotime((string) $s['started_at'])) !== date('Y-m-d', $now) ? ' (' . e(dt($s['started_at'], 'd/m')) . ')' : '' ?> · <b><?= $dur($now - strtotime((string) $s['started_at'])) ?></b></dd>
              <dt><?= icon('activity', 13) ?></dt><dd>Τελευταία κίνηση <?= e(ago($s['last_seen'])) ?></dd>
            </dl>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($ended): ?>
      <div class="ss-hist ac-hist">
        <?php $lastDay = null; foreach ($ended as $i => $s): $hid = $i >= 8 ? ' hidden data-ac-more' : '';
            $d = $dayLabel((string) $s['ended_at']); $sec = max(0, strtotime((string) $s['ended_at']) - strtotime((string) $s['started_at']));
            if ($d !== $lastDay): $lastDay = $d; ?><div class="ss-day"<?= $hid ?>><?= e($d) ?></div><?php endif; ?>
          <div class="ss-h"<?= $hid ?>>
            <span class="ss-h-t mono"><?= e(dt($s['started_at'], 'H:i')) ?>–<?= e(dt($s['ended_at'], 'H:i')) ?></span>
            <span class="ac-dev sm"><?= icon($isMobile($s['user_agent']) ? 'scan' : 'monitor', 14) ?></span>
            <span class="ss-h-who"><b><?= e($s['terminal_name'] ?? '—') ?></b><small><?= e(Sessions::agent($s['user_agent'])) ?><span class="hide-m"> · <span class="mono"><?= e((string) $s['ip']) ?></span></span> · <?= $s['mode'] === 'pin' ? 'PIN' : 'κωδικός' ?></small></span>
            <span class="ss-h-d" title="Διάρκεια συνεδρίας"><?= $dur($sec) ?></span>
            <span class="badge <?= $reasonTone($s['end_reason']) ?>"><?= e(Sessions::endReasonText($s['end_reason'])) ?><?= $s['by_name'] && !in_array($s['end_reason'], ['logout', 'self', 'password'], true) && (int) $s['ended_by'] !== (int) $u['id'] ? ' · ' . e($s['by_name']) : '' ?></span>
          </div>
        <?php endforeach; ?>
        <?php if (count($ended) > 8): ?>
          <button type="button" class="btn sm ac-morebtn" onclick="this.parentNode.querySelectorAll('[data-ac-more]').forEach(function (x) { x.hidden = false; }); this.remove();"><?= icon('chevron', 14) ?> Όλες οι <?= count($ended) ?> συνεδρίες</button>
        <?php endif; ?>
      </div>
    <?php elseif (!$active): ?>
      <div class="empty-s"><?= icon('monitor', 26) ?><b>Καμία σύνδεση ακόμα</b></div>
    <?php endif; ?>
    <p class="ac-note ac-pad">Δεν αναγνωρίζετε κάποια σύνδεση; Αλλάξτε κωδικό και PIN· οι άλλες συνδέσεις κλείνουν αυτόματα.</p>
  </section>

  <!-- Προτιμήσεις -->
  <section class="card ac-sec" id="acc-prefs">
    <div class="card-h"><span class="h-ic"><?= icon('sliders', 16) ?></span><div class="h-t"><b>Προτιμήσεις</b><small>Εμφάνιση και αποθηκευμένες ρυθμίσεις λιστών</small></div></div>
    <div class="ac-prefs">
      <div class="ac-pref">
        <div><b>Θέμα</b><small>Ισχύει σε αυτόν τον browser</small></div>
        <div class="seg sm ac-theme" data-ac-theme>
          <label><input type="radio" name="ac-theme" value="auto"> Αυτόματο</label>
          <label><input type="radio" name="ac-theme" value="light"> Φωτεινό</label>
          <label><input type="radio" name="ac-theme" value="dark"> Σκούρο</label>
        </div>
      </div>
      <div class="ac-pref">
        <div><b>Σταθμός εργασίας & εκτυπωτές</b><small><?= $ws ? 'Ορισμένος: ' . e($ws['name']) : 'Αναγνωρίζεται αυτόματα από τον υπολογιστή' ?></small></div>
        <?php if (can('settings.manage')): ?><a class="btn sm" href="/settings#printing"><?= icon('printer', 14) ?> Ρυθμίσεις εκτυπώσεων</a>
        <?php else: ?><span class="muted ac-small">Αλλάζει από τον διαχειριστή</span><?php endif; ?>
      </div>
      <div class="ac-pref">
        <div><b>Στήλες λιστών</b><small><?= $prefCount ? 'Έχετε ' . $prefCount . ($prefCount === 1 ? ' αποθηκευμένη προτίμηση' : ' αποθηκευμένες προτιμήσεις') . ' (π.χ. ορατές στήλες παραγγελιών)' : 'Χρησιμοποιούνται οι προεπιλογές' ?></small></div>
        <?php if ($prefCount && !$forced): ?>
          <form method="post" action="/account/prefs/reset" data-confirm="Επαναφορά των ορατών στηλών και των άλλων προτιμήσεων λιστών στις προεπιλογές;"><?= csrf_field() ?>
            <button class="btn sm"><?= icon('undo', 14) ?> Επαναφορά</button></form>
        <?php else: ?><span class="badge">Προεπιλογές</span><?php endif; ?>
      </div>
    </div>
  </section>
</div>
<script>
(function () {
  var f = document.querySelector('[data-ac-form]'); if (!f) { return; }
  var user = f.getAttribute('data-user') || '',
      cur = f.querySelector('[data-ac-cur]'), pw = f.querySelector('[data-ac-pw]'), pw2 = f.querySelector('[data-ac-pw2]'), pin = f.querySelector('[data-ac-pin]'),
      go = f.querySelector('[data-ac-go]'), goT = f.querySelector('[data-ac-go-t]'), meter = f.querySelector('[data-ac-meter]'), meterT = f.querySelector('[data-ac-meter-t]'),
      dots = f.querySelectorAll('[data-ac-dots] i');
  function rule(box, r, st) { var li = f.querySelector('[data-ac-box="' + box + '"] [data-r="' + r + '"]'); if (li) { li.className = st; } }
  function check() {
    var p = pw.value, p2 = pw2.value, n = pin.value, pwOk = false, pinOk = false, pwBad = false, pinBad = false;
    // κωδικός
    if (p || p2) {
      var len = p.length >= 8, mix = /\p{L}/u.test(p) && /\d/.test(p), usr = !user || p.toLowerCase().indexOf(user) < 0, mt = p !== '' && p === p2;
      rule('pw', 'len', len ? 'ok' : 'bad'); rule('pw', 'mix', mix ? 'ok' : 'bad'); rule('pw', 'user', usr ? 'ok' : 'bad'); rule('pw', 'match', mt ? 'ok' : (p2 ? 'bad' : ''));
      pwOk = len && mix && usr && mt; pwBad = !pwOk;
    } else { ['len', 'mix', 'user', 'match'].forEach(function (r) { rule('pw', r, ''); }); }
    var s = 0;
    if (p) { s = (p.length >= 8) + (p.length >= 12) + (/[a-zα-ω]/.test(p) && /[A-ZΑ-Ω]/.test(p)) + (/[^\p{L}\d]/u.test(p)); if (!(/\p{L}/u.test(p) && /\d/.test(p))) { s = Math.min(s, 1); } }
    meter.dataset.s = p ? Math.max(1, s) : 0;
    meterT.textContent = p ? ['', 'Αδύναμος', 'Μέτριος', 'Καλός', 'Ισχυρός'][Math.max(1, s)] : '';
    // PIN
    if (n) {
      var dig = /^\d{4,8}$/.test(n), easy = !/^(\d)\1+$/.test(n) && '0123456789'.indexOf(n) < 0 && '9876543210'.indexOf(n) < 0;
      rule('pin', 'digits', dig ? 'ok' : 'bad'); rule('pin', 'easy', dig ? (easy ? 'ok' : 'bad') : '');
      pinOk = dig && easy; pinBad = !pinOk;
    } else { rule('pin', 'digits', ''); rule('pin', 'easy', ''); }
    for (var i = 0; i < dots.length; i++) { dots[i].className = i < n.length ? 'on' : (i < 4 ? 'need' : ''); }
    f.querySelector('[data-ac-box="pw"]').classList.toggle('filled', pwOk);
    f.querySelector('[data-ac-box="pin"]').classList.toggle('filled', pinOk);
    var any = (pwOk || pinOk) && !pwBad && !pinBad;
    go.disabled = !(any && cur.value !== '');
    goT.textContent = !any ? 'Αποθήκευση' : pwOk && pinOk ? 'Αλλαγή κωδικού και PIN' : pwOk ? 'Αλλαγή κωδικού' : pinOk ? 'Αλλαγή PIN' : 'Αποθήκευση';
    go.title = go.disabled ? (cur.value === '' && any ? 'Γράψτε τον τρέχοντα κωδικό ή PIN' : 'Συμπληρώστε νέο κωδικό ή PIN που πληροί τους κανόνες') : '';
  }
  pin.addEventListener('input', function () { var v = pin.value.replace(/\D/g, ''); if (v !== pin.value) { pin.value = v; } });
  f.addEventListener('input', check);
  f.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ac-eye]'); if (!b) { return; }
    var i = b.parentNode.querySelector('input'), show = i.type === 'password';
    i.type = show ? 'text' : 'password'; b.classList.toggle('on', show); b.title = show ? 'Απόκρυψη' : 'Εμφάνιση';
    if (i === pw) { pw2.type = i.type; }
    i.focus();
  });
  f.addEventListener('submit', function () { go.disabled = true; });
  check();

  // Θέμα
  var th = document.querySelector('[data-ac-theme]');
  if (th) {
    var cv = 'auto'; try { cv = localStorage.getItem('theme') || 'auto'; } catch (x) {}
    var r = th.querySelector('input[value="' + cv + '"]'); if (r) { r.checked = true; }
    th.addEventListener('change', function (e) {
      var v = e.target.value, d = document.documentElement;
      try { if (v === 'auto') { localStorage.removeItem('theme'); } else { localStorage.setItem('theme', v); } } catch (x) {}
      if (v === 'auto') { delete d.dataset.theme; } else { d.dataset.theme = v; }
    });
  }
})();
</script>
