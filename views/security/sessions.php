<?php
use App\Core\Auth;
use App\Core\Sessions;

$now = time();
$idleMin = Sessions::idleMinutes();
$hue = static fn(string $s): int => crc32($s) % 360;
$dur = static function (int $sec): string {
    $m = max(0, intdiv($sec, 60));
    if ($m < 1) {
        return '<1′';
    }
    return $m >= 1440 ? intdiv($m, 1440) . 'ημ ' . intdiv($m % 1440, 60) . 'ω' : ($m >= 60 ? intdiv($m, 60) . 'ω ' . ($m % 60) . '′' : $m . '′');
};
$isMobile = static fn(?string $ua): bool => (bool) preg_match('/Android|iPhone|iPad|Mobile/i', (string) $ua);
$meter = static function (int $used, int $max): array {
    $pct = $max > 0 ? min(100, (int) round($used * 100 / $max)) : 0;
    return [$pct, $pct >= 100 ? 'full' : ($pct >= 80 ? 'near' : '')];
};
[$uPct, $uTone] = $meter((int) $usage['users'], (int) $license['users']);
[$tPct, $tTone] = $meter((int) $usage['terminals'], (int) $license['terminals']);

// Τερματικά: ομάδες για τα φίλτρα
$tGroup = static function (array $t) use ($now): string {
    if ($t['status'] === 'blocked') {
        return 'blocked';
    }
    if ($t['online']) {
        return 'on';
    }
    return $now - strtotime((string) $t['last_seen']) > 30 * 86400 ? 'stale' : 'idle';
};
$tc = ['on' => 0, 'idle' => 0, 'stale' => 0, 'blocked' => 0];
foreach ($terminals as $t) {
    $tc[$tGroup($t)]++;
}

// Ιστορικό: τόνος ανά λόγο
$reasonTone = static fn(?string $r): string => match ($r) {
    'timeout' => 'warn', 'kicked', 'terminal_blocked', 'user_disabled', 'license' => 'bad', 'takeover', 'replaced' => 'brand', default => '',
};
$reasonGroup = static fn(?string $r): string => match ($r) {
    'timeout' => 'idle', 'kicked', 'terminal_blocked', 'user_disabled', 'license' => 'forced', 'logout' => 'logout', default => 'other',
};
$rc = ['idle' => 0, 'forced' => 0, 'logout' => 0, 'other' => 0];
foreach ($recent as $s) {
    $rc[$reasonGroup($s['end_reason'])]++;
}
$dayLabel = static function (string $at) use ($now): string {
    $d = date('Y-m-d', strtotime($at));
    return $d === date('Y-m-d', $now) ? 'Σήμερα' : ($d === date('Y-m-d', $now - 86400) ? 'Χθες' : dt($at, 'd/m/Y'));
};
?>
<div class="topbar"><div><h1>Συνδέσεις & τερματικά</h1>
    <div class="sub">Αποσύνδεση μετά από <?= $idleMin ?>′ αδράνειας · <?= Sessions::singleSession() ? 'μία σύνδεση ανά χρήστη' : 'επιτρέπονται πολλές συνδέσεις ανά χρήστη' ?> · <?= $license['licensed'] ? 'Άδεια: ' . e((string) $license['customer']) : 'Χωρίς άδεια χρήσης' ?></div></div><div class="grow"></div>
  <?php if (can('users.manage')): ?><a class="btn" href="/users"><?= icon('users', 16) ?><span class="hide-m">Χρήστες</span></a><?php endif; ?>
  <?php if (can('license.manage')): ?><a class="btn" href="/license"><?= icon('key', 16) ?><span class="hide-m">Άδεια & πολιτική</span></a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>

  <div class="kpis kpis-ic ss-kpis">
    <a class="kpi" href="#ss-live"><span class="kpi-ic"><?= icon('user', 18) ?></span>
      <div class="us-kpi-b"><small>Ταυτόχρονοι χρήστες</small><b class="num" data-ss-users><?= (int) $usage['users'] ?><span class="us-of"> / <?= (int) $license['users'] ?></span></b>
        <span class="us-lic <?= $uTone ?>" title="Χρήση άδειας: <?= $uPct ?>%"><i style="width:<?= $uPct ?>%"></i></span></div></a>
    <a class="kpi" href="#ss-terms"><span class="kpi-ic"><?= icon('monitor', 18) ?></span>
      <div class="us-kpi-b"><small>Θέσεις τερματικών</small><b class="num"><?= (int) $usage['terminals'] ?><span class="us-of"> / <?= (int) $license['terminals'] ?></span></b>
        <span class="us-lic <?= $tTone ?>" title="Χρήση άδειας: <?= $tPct ?>%"><i style="width:<?= $tPct ?>%"></i></span></div></a>
    <div class="kpi ok"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Ενεργές συνεδρίες</small><b class="num" data-ss-count><?= (int) $usage['sessions'] ?></b></div></div>
    <a class="kpi <?= (int) ($day['forced'] ?? 0) ? 'warn' : '' ?>" href="#ss-hist"><span class="kpi-ic"><?= icon('clock', 18) ?></span>
      <div><small>Αποσυνδέσεις 24ώρου</small><b class="num"><?= (int) ($day['n'] ?? 0) ?></b>
        <small class="ss-kpi-sub"><?= (int) ($day['idle'] ?? 0) ?> από αδράνεια · <?= (int) ($day['forced'] ?? 0) ?> αναγκαστικές</small></div></a>
  </div>

  <?php if ($tPct >= 100 || $tc['stale']): ?>
    <div class="ss-note <?= $tPct >= 100 ? 'bad' : '' ?>"><?= icon('info', 16) ?>
      <span><?= $tPct >= 100 ? '<b>Οι θέσεις τερματικών της άδειας είναι γεμάτες</b> — νέες συσκευές δεν θα μπορούν να συνδεθούν. ' : '' ?>
        <?= $tc['stale'] ? $tc['stale'] . ($tc['stale'] === 1 ? ' τερματικό δεν έχει' : ' τερματικά δεν έχουν') . ' χρησιμοποιηθεί πάνω από 30 ημέρες· αφαιρέστε τα για να ελευθερωθούν θέσεις.' : '' ?></span>
      <?php if ($tc['stale']): ?><button type="button" class="btn sm" data-ss-show="stale">Δείτε τα</button><?php endif; ?></div>
  <?php endif; ?>

  <nav class="ss-nav" aria-label="Ενότητες">
    <a href="#ss-live" class="on"><span class="dot ok"></span>Συνδεδεμένοι τώρα <i><?= count($active) ?></i></a>
    <a href="#ss-terms"><?= icon('monitor', 14) ?>Τερματικά <i><?= count($terminals) ?></i></a>
    <a href="#ss-hist"><?= icon('clock', 14) ?>Αποσυνδέσεις <i><?= count($recent) ?></i></a>
  </nav>

  <!-- Συνδεδεμένοι τώρα -->
  <section class="card ss-sec" id="ss-live">
    <div class="card-h"><span class="h-ic"><?= icon('user', 16) ?></span><div class="h-t"><b>Συνδεδεμένοι τώρα</b><small>Η σελίδα ανανεώνεται μόνη της κάθε 15″</small></div>
      <span class="ss-pulse" data-live-note><span class="dot"></span> ζωντανά</span></div>
    <?php if (!$active): ?>
      <div class="empty-s"><?= icon('user', 26) ?><b>Κανείς συνδεδεμένος</b><span>Οι χρήστες εμφανίζονται εδώ μόλις συνδεθούν.</span></div>
    <?php else: ?>
      <div class="ss-live">
      <?php foreach ($active as $s):
          $isMe = (int) $s['id'] === $me; $idle = max(0, $now - strtotime((string) $s['last_seen']));
          $ip = min(100, (int) round($idle * 100 / max(60, $idleMin * 60))); $mob = $isMobile($s['user_agent']); ?>
        <div class="ss-c <?= $isMe ? 'ss-mine-c' : '' ?>" data-sid="<?= (int) $s['id'] ?>" data-seen="<?= e((string) $s['last_seen']) ?>">
          <div class="ss-c-top">
            <span class="avatar us-av" style="--h:<?= $hue((string) $s['username']) ?>"><?= e(mb_strtoupper(mb_substr((string) $s['user_name'], 0, 1))) ?><i class="us-dot"></i></span>
            <div class="cust"><b><?= e($s['user_name']) ?><?= $isMe ? ' <span class="badge ok">Εσείς</span>' : '' ?></b><small><?= e(Auth::roleLabel($s['role'])) ?> · <span class="mono"><?= e($s['username']) ?></span></small></div>
            <?php if (!$isMe): ?>
              <form method="post" action="/sessions/<?= (int) $s['id'] ?>/kick" data-confirm="Αποσύνδεση του χρήστη <?= e($s['user_name']) ?>; Ό,τι δεν έχει αποθηκεύσει θα χαθεί."><?= csrf_field() ?>
                <button class="btn sm ss-kick" title="Αποσύνδεση χρήστη"><?= icon('logout', 14) ?><span class="hide-m">Αποσύνδεση</span></button></form>
            <?php endif; ?>
          </div>
          <dl class="ss-dl">
            <dt><?= icon($mob ? 'scan' : 'monitor', 13) ?></dt><dd><b><?= e($s['terminal_name'] ?? '—') ?></b><?= $s['hostname'] ? ' <small class="mono">' . e($s['hostname']) . '</small>' : '' ?></dd>
            <dt><?= icon('link', 13) ?></dt><dd><span class="mono"><?= e((string) $s['ip']) ?></span> · <?= e(Sessions::agent($s['user_agent'])) ?></dd>
            <dt><?= icon($s['mode'] === 'pin' ? 'key' : 'lock', 13) ?></dt><dd>Με <?= $s['mode'] === 'pin' ? 'PIN' : 'κωδικό' ?> · από <?= e(dt($s['started_at'], 'H:i')) ?><?= date('Y-m-d', strtotime((string) $s['started_at'])) !== date('Y-m-d', $now) ? ' (' . e(dt($s['started_at'], 'd/m')) . ')' : '' ?> · <b><?= $dur($now - strtotime((string) $s['started_at'])) ?></b></dd>
          </dl>
          <div class="ss-idle <?= $ip >= 80 ? 'near' : '' ?>" title="Αποσυνδέεται αυτόματα μετά από <?= $idleMin ?>′ χωρίς κίνηση">
            <span>Τελευταία κίνηση <b data-ago><?= e(ago($s['last_seen'])) ?></b></span><span class="ss-bar"><i style="width:<?= $ip ?>%"></i></span>
          </div>
        </div>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- Τερματικά -->
  <section class="card list-card ss-sec" id="ss-terms">
    <div class="card-h"><span class="h-ic"><?= icon('monitor', 16) ?></span><div class="h-t"><b>Τερματικά</b><small>Κάθε browser / συσκευή καταχωρείται στην πρώτη σύνδεση και πιάνει μία θέση της άδειας</small></div></div>
    <div class="us-tools">
      <div class="s1-f" data-t-filter>
        <button type="button" data-f="all" class="on">Όλα <i><?= count($terminals) ?></i></button>
        <button type="button" data-f="on">Σε χρήση <i><?= $tc['on'] ?></i></button>
        <button type="button" data-f="idle">Αδρανή <i><?= $tc['idle'] ?></i></button>
        <button type="button" data-f="stale" class="<?= $tc['stale'] ? 'b' : '' ?>">Πάνω από 30 ημ. <i><?= $tc['stale'] ?></i></button>
        <button type="button" data-f="blocked">Αποκλεισμένα <i><?= $tc['blocked'] ?></i></button>
      </div>
      <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Όνομα, IP, browser, χρήστης…" data-t-q><kbd>/</kbd></label>
    </div>
    <div class="tbl-wrap"><table class="tbl ss-tt">
      <thead><tr><th>Τερματικό</th><th>Σταθμός εργασίας</th><th>Τελευταία χρήση</th><th class="hide-m r">Συνδέσεις 30 ημ.</th><th>Κατάσταση</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($terminals as $t):
          $mine = (int) $t['id'] === (int) $myTerminal; $g = $tGroup($t); $mob = $isMobile($t['user_agent']); $fid = 'tf' . (int) $t['id']; ?>
        <tr class="ss-t st-<?= $g ?>" data-g="<?= $g ?>" data-q="<?= e(mb_strtolower($t['name'] . ' ' . $t['ip'] . ' ' . $t['hostname'] . ' ' . Sessions::agent($t['user_agent']) . ' ' . $t['user_name'] . ' ' . $t['ws_name'])) ?>">
          <td class="c-name">
            <form method="post" action="/terminals/<?= (int) $t['id'] ?>" id="<?= $fid ?>" class="ss-tf"><?= csrf_field() ?><input type="hidden" name="action" value="save"></form>
            <div class="ss-tn">
              <span class="ss-dev <?= $g ?>" title="<?= $mob ? 'Κινητό / PDA' : 'Υπολογιστής' ?>"><?= icon($mob ? 'scan' : 'monitor', 16) ?></span>
              <div class="ss-tn-b">
                <input class="ss-name" form="<?= $fid ?>" name="name" value="<?= e((string) $t['name']) ?>" maxlength="80" aria-label="Όνομα τερματικού" title="Κάντε κλικ για μετονομασία">
                <small><?= $mine ? '<span class="ss-mine">Αυτό το τερματικό</span> · ' : '' ?><?= e(Sessions::agent($t['user_agent'])) ?> · <span class="mono"><?= e((string) $t['ip']) ?></span><?= $t['hostname'] ? ' · <span class="mono">' . e($t['hostname']) . '</span>' : '' ?> · από <?= e(dt($t['first_seen'], 'd/m/Y')) ?></small>
              </div>
              <button class="btn primary sm ss-save" form="<?= $fid ?>" title="Αποθήκευση (Enter)"><?= icon('check', 14) ?><span class="hide-m">Αποθήκευση</span></button>
            </div>
          </td>
          <td class="c-ws"><select class="select sm ss-ws" form="<?= $fid ?>" name="workstation_id" aria-label="Σταθμός εργασίας"><option value="">— κανένας —</option><?php foreach ($workstations as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (int) $t['workstation_id'] === (int) $w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?></select></td>
          <td class="c-last"><span title="<?= e(dt($t['last_seen'], 'd/m/Y H:i')) ?>"><?= e(ago($t['last_seen'])) ?></span><?= $t['user_name'] ? '<small class="muted ss-lu">' . e($t['user_name']) . '</small>' : '' ?></td>
          <td class="r num c-uses"><span class="us-mlbl">συνδέσεις 30 ημ. </span><?= (int) $t['uses30'] ?: '<span class="muted">—</span>' ?></td>
          <td class="c-st"><?= match ($g) {
              'blocked' => '<span class="badge bad">Αποκλεισμένο</span>', 'on' => '<span class="badge ok">Σε χρήση</span>',
              'stale' => '<span class="badge warn">Ανενεργό 30+ ημ.</span>', default => '<span class="badge">Αδρανές</span>' } ?></td>
          <td class="r ss-act"><?php if ($mine): ?><span class="muted ss-lockn" title="Δεν αφαιρείται το τερματικό από το οποίο είστε συνδεδεμένοι"><?= icon('lock', 14) ?></span><?php else: ?>
            <form method="post" action="/terminals/<?= (int) $t['id'] ?>" <?= $t['status'] === 'blocked' ? '' : 'data-confirm="Αποκλεισμός του τερματικού «' . e((string) $t['name']) . '»;' . ($t['online'] ? ' Όσοι είναι συνδεδεμένοι από αυτό θα αποσυνδεθούν.' : '') . '"' ?>><?= csrf_field() ?>
              <input type="hidden" name="action" value="<?= $t['status'] === 'blocked' ? 'unblock' : 'block' ?>">
              <button class="btn sm" title="<?= $t['status'] === 'blocked' ? 'Ενεργοποίηση τερματικού' : 'Αποκλεισμός τερματικού' ?>"><?= $t['status'] === 'blocked' ? icon('undo', 14) . '<span class="ss-bl">Ενεργοποίηση</span>' : icon('x', 14) . '<span class="ss-bl">Αποκλεισμός</span>' ?></button></form>
            <form method="post" action="/terminals/<?= (int) $t['id'] ?>" data-confirm="Αφαίρεση του τερματικού «<?= e((string) $t['name']) ?>»; Ελευθερώνεται μία θέση της άδειας· αν ξανασυνδεθεί θα πιάσει νέα θέση."><?= csrf_field() ?>
              <input type="hidden" name="action" value="delete"><button class="btn ghost sm ss-del" title="Αφαίρεση τερματικού"><?= icon('trash', 14) ?></button></form>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <tr class="us-empty" hidden><td colspan="6"><div class="empty-s"><?= icon('search', 22) ?><b>Κανένα τερματικό</b><span>Δεν βρέθηκε τερματικό με αυτά τα κριτήρια.</span><button type="button" class="btn sm" data-t-reset>Καθαρισμός φίλτρων</button></div></td></tr>
      </tbody>
    </table></div>
  </section>

  <!-- Ιστορικό -->
  <section class="card list-card ss-sec" id="ss-hist">
    <div class="card-h"><span class="h-ic"><?= icon('clock', 16) ?></span><div class="h-t"><b>Πρόσφατες αποσυνδέσεις</b><small>Οι τελευταίες <?= count($recent) ?> συνεδρίες που έκλεισαν</small></div>
      <?php if (can('audit.view')): ?><a class="btn sm" href="/audit?module=security"><?= icon('activity', 14) ?> Ιστορικό ενεργειών</a><?php endif; ?></div>
    <?php if (!$recent): ?>
      <div class="empty-s"><?= icon('clock', 26) ?><b>Καμία αποσύνδεση ακόμα</b></div>
    <?php else: ?>
      <div class="us-tools">
        <div class="s1-f" data-h-filter>
          <button type="button" data-f="all" class="on">Όλες <i><?= count($recent) ?></i></button>
          <button type="button" data-f="logout">Αποσύνδεση χρήστη <i><?= $rc['logout'] ?></i></button>
          <button type="button" data-f="idle">Αδράνεια <i><?= $rc['idle'] ?></i></button>
          <button type="button" data-f="forced" class="<?= $rc['forced'] ? 'b' : '' ?>">Αναγκαστικές <i><?= $rc['forced'] ?></i></button>
          <button type="button" data-f="other">Άλλο τερματικό <i><?= $rc['other'] ?></i></button>
        </div>
        <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Χρήστης, τερματικό, IP…" data-h-q></label>
      </div>
      <div class="ss-hist">
      <?php $lastDay = null; foreach ($recent as $s):
          $d = $dayLabel((string) $s['ended_at']); $sec = max(0, strtotime((string) $s['ended_at']) - strtotime((string) $s['started_at'])); $rg = $reasonGroup($s['end_reason']);
          if ($d !== $lastDay): $lastDay = $d; ?><div class="ss-day" data-day><?= e($d) ?></div><?php endif; ?>
        <div class="ss-h" data-g="<?= $rg ?>" data-q="<?= e(mb_strtolower($s['user_name'] . ' ' . $s['username'] . ' ' . ($s['terminal_name'] ?? '') . ' ' . $s['ip'] . ' ' . Sessions::endReasonText($s['end_reason']))) ?>">
          <span class="ss-h-t mono"><?= e(dt($s['started_at'], 'H:i')) ?>–<?= e(dt($s['ended_at'], 'H:i')) ?></span>
          <span class="avatar us-av sm" style="--h:<?= $hue((string) $s['username']) ?>"><?= e(mb_strtoupper(mb_substr((string) $s['user_name'], 0, 1))) ?></span>
          <span class="ss-h-who"><b><?= e($s['user_name']) ?></b><small><?= e($s['terminal_name'] ?? '—') ?><span class="hide-m"> · <span class="mono"><?= e((string) $s['ip']) ?></span></span> · <?= $s['mode'] === 'pin' ? 'PIN' : 'κωδικός' ?></small></span>
          <span class="ss-h-d" title="Διάρκεια συνεδρίας"><?= icon('clock', 12) ?><?= $dur($sec) ?></span>
          <span class="badge <?= $reasonTone($s['end_reason']) ?>"><?= e(Sessions::endReasonText($s['end_reason'])) ?><?= $s['by_name'] && $s['end_reason'] !== 'logout' ? ' · ' . e($s['by_name']) : '' ?></span>
        </div>
      <?php endforeach; ?>
        <div class="empty-s" data-h-empty hidden><b>Καμία αποσύνδεση αυτού του τύπου</b></div>
      </div>
    <?php endif; ?>
  </section>
</div>
<script>
(function () {
  var csrf = document.querySelector('meta[name=csrf]').content, sig = null, idleMs = <?= $idleMin ?> * 60000;

  // Επιβεβαίωση ενεργειών
  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirm)) { e.preventDefault(); } });
  });

  // Μετονομασία τερματικού: το κουμπί εμφανίζεται μόνο όταν υπάρχει αλλαγή
  document.querySelectorAll('.ss-t').forEach(function (tr) {
    var fields = tr.querySelectorAll('.ss-name, .ss-ws'), init = [];
    fields.forEach(function (el, i) { init[i] = el.value; });
    function check() {
      var d = false; fields.forEach(function (el, i) { if (el.value !== init[i]) { d = true; } });
      tr.classList.toggle('dirty', d);
    }
    fields.forEach(function (el, i) {
      el.addEventListener('input', check); el.addEventListener('change', check);
      el.addEventListener('keydown', function (e) { if (e.key === 'Escape') { el.value = init[i]; check(); el.blur(); } });
    });
  });
  window.addEventListener('beforeunload', function (e) { if (document.querySelector('.ss-t.dirty')) { e.preventDefault(); e.returnValue = ''; } });
  document.querySelectorAll('.ss-tf').forEach(function (f) { f.addEventListener('submit', function () { var tr = f.closest('.ss-t'); if (tr) { tr.classList.remove('dirty'); } }); });

  // Φίλτρα τερματικών
  var tf = document.querySelector('[data-t-filter]'), tq = document.querySelector('[data-t-q]'), rows = document.querySelectorAll('.ss-t'), tEmpty = document.querySelector('#ss-terms .us-empty'), tg = 'all';
  function applyT() {
    var q = (tq.value || '').trim().toLowerCase(), n = 0;
    rows.forEach(function (r) { var ok = (tg === 'all' || r.dataset.g === tg) && (!q || r.dataset.q.indexOf(q) >= 0); r.hidden = !ok; if (ok) { n++; } });
    tEmpty.hidden = n > 0;
  }
  function setT(g) { tg = g; tf.querySelectorAll('button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === g); }); applyT(); }
  tf.addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) { setT(b.dataset.f); } });
  tq.addEventListener('input', applyT);
  document.querySelectorAll('[data-t-reset]').forEach(function (b) { b.addEventListener('click', function () { tq.value = ''; setT('all'); }); });
  document.querySelectorAll('[data-ss-show]').forEach(function (b) { b.addEventListener('click', function () { setT(b.dataset.ssShow); document.getElementById('ss-terms').scrollIntoView({ behavior: 'smooth' }); }); });

  // Φίλτρα ιστορικού (κρύβονται και οι ημερομηνίες χωρίς γραμμές)
  var hf = document.querySelector('[data-h-filter]'), hq = document.querySelector('[data-h-q]'), hg = 'all';
  function applyH() {
    var q = (hq.value || '').trim().toLowerCase(), n = 0, day = null, dayN = 0;
    document.querySelectorAll('.ss-hist > *').forEach(function (el) {
      if (el.hasAttribute('data-day')) { if (day) { day.hidden = !dayN; } day = el; dayN = 0; return; }
      if (!el.classList.contains('ss-h')) { return; }
      var ok = (hg === 'all' || el.dataset.g === hg) && (!q || el.dataset.q.indexOf(q) >= 0); el.hidden = !ok; if (ok) { n++; dayN++; }
    });
    if (day) { day.hidden = !dayN; }
    document.querySelector('[data-h-empty]').hidden = n > 0;
  }
  if (hf) {
    hf.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) { return; }
      hg = b.dataset.f; hf.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); }); applyH();
    });
    hq.addEventListener('input', applyH);
  }

  // Πλοήγηση ενοτήτων: ενεργή ενότητα κατά την κύλιση
  var tbar = document.querySelector('.topbar');
  function topH() { if (tbar && getComputedStyle(tbar).position === 'sticky') { document.documentElement.style.setProperty('--top-h', tbar.offsetHeight + 'px'); } }
  topH(); window.addEventListener('resize', topH);
  var navA = Array.prototype.slice.call(document.querySelectorAll('.ss-nav a'));
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (es) { es.forEach(function (en) { if (en.isIntersecting) { navA.forEach(function (a) { a.classList.toggle('on', a.getAttribute('href') === '#' + en.target.id); }); } }); }, { rootMargin: '-35% 0px -55% 0px' });
    navA.forEach(function (a) { var t = document.querySelector(a.getAttribute('href')); if (t) { io.observe(t); } });
  }

  // Πληκτρολόγιο: / για αναζήτηση
  document.addEventListener('keydown', function (e) {
    var t = e.target, typing = !!(t.matches && t.matches('input, select, textarea'));
    if (e.key === '/' && !typing) { e.preventDefault(); tq.focus(); }
    else if (e.key === 'Escape' && t === tq) { tq.value = ''; applyT(); tq.blur(); }
    else if (e.key === 'Escape' && hq && t === hq) { hq.value = ''; applyH(); hq.blur(); }
  });

  // Ζωντανή ενημέρωση: «τελευταία κίνηση» και μπάρα αδράνειας χωρίς ανανέωση· ανανέωση μόνο όταν αλλάξουν οι συνδεδεμένοι
  function agoTxt(ms) { var m = Math.floor(ms / 60000); return m < 1 ? 'μόλις τώρα' : m < 60 ? 'πριν ' + m + '′' : 'πριν ' + Math.floor(m / 60) + 'ω ' + (m % 60) + '′'; }
  function paint(seen, now) {
    document.querySelectorAll('.ss-c[data-sid]').forEach(function (c) {
      var ls = seen[c.dataset.sid] || c.dataset.seen; c.dataset.seen = ls;
      var ms = Math.max(0, now - Date.parse(ls.replace(' ', 'T'))), p = Math.min(100, Math.round(ms * 100 / idleMs));
      c.querySelector('[data-ago]').textContent = agoTxt(ms);
      c.querySelector('.ss-bar i').style.width = p + '%';
      c.querySelector('.ss-idle').classList.toggle('near', p >= 80);
    });
  }
  setInterval(function () {
    if (document.hidden || document.querySelector('.ss-t.dirty') || document.activeElement && /INPUT|SELECT/.test(document.activeElement.tagName)) { return; }
    fetch('/sessions/live', { method: 'POST', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json', 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json(); }).then(function (j) {
        var s = JSON.stringify(j.sessions.map(function (x) { return x.id; })), seen = {};
        if (sig !== null && s !== sig) { location.reload(); return; }
        sig = s;
        j.sessions.forEach(function (x) { seen[x.id] = x.last_seen; });
        paint(seen, Date.parse(String(j.now).replace(' ', 'T')));
        var cnt = document.querySelector('[data-ss-count]'); if (cnt) { cnt.textContent = j.usage.sessions; }
      }).catch(function () {});
  }, 15000);
})();
</script>
