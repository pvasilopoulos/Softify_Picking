<?php
use App\Core\Auth;
use App\Core\Sessions;

$meter = static function (int $used, int $max, string $label, string $ic): string {
    $pct = $max > 0 ? min(100, (int) round($used * 100 / $max)) : 0;
    $tone = $pct >= 100 ? 'bad' : ($pct >= 80 ? 'warn' : 'ok');
    return '<div class="card stat"><span class="stat-ic" style="background:var(--' . $tone . '-soft);color:var(--' . $tone . ')">' . icon($ic, 20) . '</span>'
        . '<span style="flex:1"><b class="num">' . $used . ' / ' . $max . '</b><small>' . e($label) . '</small>'
        . '<span class="lic-bar"><i style="width:' . $pct . '%;background:var(--' . $tone . ')"></i></span></span></div>';
};
?>
<div class="topbar"><div><h1>Συνδέσεις & τερματικά</h1><div class="sub">Όριο αδράνειας <?= Sessions::idleMinutes() ?>′ · <?= $license['licensed'] ? 'Άδεια: ' . e((string) $license['customer']) : 'Χωρίς άδεια χρήσης' ?></div></div><div class="grow"></div>
  <?php if (can('license.manage')): ?><a class="btn" href="/license"><?= icon('key', 16) ?><span class="hide-m">Άδεια & πολιτική</span></a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="stats">
    <?= $meter($usage['users'], (int) $license['users'], 'Ταυτόχρονοι χρήστες (άδεια)', 'user') ?>
    <?= $meter($usage['terminals'], (int) $license['terminals'], 'Καταχωρημένα τερματικά (άδεια)', 'monitor') ?>
    <div class="card stat"><span class="stat-ic" style="background:var(--brand-soft);color:var(--brand)"><?= icon('activity', 20) ?></span><span><b class="num"><?= $usage['sessions'] ?></b><small>Ενεργές συνεδρίες</small></span></div>
  </div>

  <section class="card" style="margin-top:18px">
    <div class="card-h"><?= icon('user') ?> Συνδεδεμένοι τώρα <small class="muted" style="margin-left:auto;font-weight:500" data-live-note>ανανεώνεται αυτόματα</small></div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Χρήστης</th><th>Τερματικό</th><th class="hide-m">IP / browser</th><th>Από</th><th>Τελευταία κίνηση</th><th></th></tr></thead>
      <tbody>
      <?php if (!$active): ?><tr><td colspan="6" class="muted">Κανείς συνδεδεμένος.</td></tr><?php endif; ?>
      <?php foreach ($active as $s): $isMe = (int) $s['id'] === $me; ?>
        <tr>
          <td><div class="cust"><b><?= e($s['user_name']) ?></b><small><?= e(Auth::roleLabel($s['role'])) ?> · <span class="mono"><?= e($s['username']) ?></span></small></div></td>
          <td><?= e($s['terminal_name'] ?? '—') ?><?= $s['hostname'] ? '<br><small class="muted mono">' . e($s['hostname']) . '</small>' : '' ?></td>
          <td class="hide-m"><span class="mono"><?= e($s['ip']) ?></span><br><small class="muted"><?= e(Sessions::agent($s['user_agent'])) ?> · <?= $s['mode'] === 'pin' ? 'PIN' : 'κωδικός' ?></small></td>
          <td><?= e(dt($s['started_at'])) ?></td>
          <td><?= e(ago($s['last_seen'])) ?></td>
          <td class="r"><?php if ($isMe): ?><span class="badge ok">Εσείς</span><?php else: ?>
            <form method="post" action="/sessions/<?= (int) $s['id'] ?>/kick" onsubmit="return confirm('Αποσύνδεση του χρήστη <?= e($s['user_name']) ?>;')"><?= csrf_field() ?><button class="btn sm"><?= icon('logout', 14) ?> Αποσύνδεση</button></form>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <section class="card" style="margin-top:18px">
    <div class="card-h"><?= icon('monitor') ?> Τερματικά</div>
    <div class="f-hint" style="margin:0 0 10px">Κάθε browser/συσκευή καταχωρείται στην πρώτη σύνδεση και πιάνει μία θέση της άδειας. Αφαιρέστε όσα δεν χρησιμοποιούνται πια για να ελευθερωθεί θέση· αποκλείστε όσα δεν πρέπει να συνδέονται.</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Όνομα</th><th class="hide-m">Σταθμός</th><th class="hide-m">IP / browser</th><th>Τελευταία χρήση</th><th>Κατάσταση</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($terminals as $t): $mine = (int) $t['id'] === (int) $myTerminal; ?>
        <tr>
          <td colspan="2">
            <form method="post" action="/terminals/<?= (int) $t['id'] ?>" class="term-row"><?= csrf_field() ?><input type="hidden" name="action" value="save">
              <input class="input sm" name="name" value="<?= e((string) $t['name']) ?>" aria-label="Όνομα τερματικού">
              <select class="select sm hide-m" name="workstation_id" aria-label="Σταθμός εργασίας"><option value="">— σταθμός —</option><?php foreach ($workstations as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (int) $t['workstation_id'] === (int) $w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?></select>
              <button class="btn ghost sm" title="Αποθήκευση"><?= icon('check', 14) ?></button>
            </form>
            <?= $mine ? '<small class="badge ok">Αυτό το τερματικό</small>' : '' ?>
          </td>
          <td class="hide-m"><span class="mono"><?= e((string) $t['ip']) ?></span><br><small class="muted"><?= e(Sessions::agent($t['user_agent'])) ?><?= $t['user_name'] ? ' · ' . e($t['user_name']) : '' ?></small></td>
          <td><?= e(ago($t['last_seen'])) ?><br><small class="muted">από <?= e(dt($t['first_seen'], 'd/m/Y')) ?></small></td>
          <td><?= $t['status'] === 'blocked' ? '<span class="badge bad">Αποκλεισμένο</span>' : ($t['online'] ? '<span class="badge ok">Σε χρήση</span>' : '<span class="badge">Αδρανές</span>') ?></td>
          <td class="r" style="white-space:nowrap"><?php if (!$mine): ?>
            <form method="post" action="/terminals/<?= (int) $t['id'] ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $t['status'] === 'blocked' ? 'unblock' : 'block' ?>"><button class="btn sm"><?= $t['status'] === 'blocked' ? 'Ενεργοποίηση' : 'Αποκλεισμός' ?></button></form>
            <form method="post" action="/terminals/<?= (int) $t['id'] ?>" style="display:inline" onsubmit="return confirm('Αφαίρεση του τερματικού; Θα χρειαστεί νέα θέση άδειας για να ξανασυνδεθεί.')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn ghost sm" style="color:var(--bad)" title="Αφαίρεση"><?= icon('x', 14) ?></button></form>
          <?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>

  <section class="card" style="margin-top:18px">
    <div class="card-h"><?= icon('clock') ?> Πρόσφατες αποσυνδέσεις</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Χρήστης</th><th>Τερματικό</th><th class="hide-m">IP</th><th>Διάρκεια</th><th>Λόγος</th></tr></thead>
      <tbody>
      <?php foreach ($recent as $s): $min = max(0, (int) round((strtotime((string) $s['ended_at']) - strtotime((string) $s['started_at'])) / 60)); ?>
        <tr><td><?= e($s['user_name']) ?></td><td><?= e($s['terminal_name'] ?? '—') ?></td><td class="hide-m mono"><?= e($s['ip']) ?></td>
          <td><?= e(dt($s['started_at'])) ?> · <?= $min >= 60 ? intdiv($min, 60) . 'ω ' . ($min % 60) . '′' : $min . '′' ?></td><td><?= e(Sessions::endReasonText($s['end_reason'])) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
</div>
<script>
(function () {
  var csrf = document.querySelector('meta[name=csrf]').content, sig = null;
  setInterval(function () {
    if (document.hidden || document.activeElement && /INPUT|SELECT/.test(document.activeElement.tagName)) { return; }
    fetch('/sessions/live', { method: 'POST', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json', 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json(); }).then(function (j) {
        var s = JSON.stringify(j.sessions.map(function (x) { return x.id; }));
        if (sig !== null && s !== sig) { location.reload(); }
        sig = s;
      }).catch(function () {});
  }, 15000);
})();
</script>
