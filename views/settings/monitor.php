<?php
$st = ['done' => ['ok', 'Ολοκληρώθηκε'], 'failed' => ['bad', 'Απέτυχε'], 'uncertain' => ['warn', 'Προς έλεγχο'], 'sending' => ['info', 'Αποστολή…'], 'cancelled' => ['', 'Ακυρώθηκε'], 'pending' => ['info', 'Σε αναμονή']];
$open = array_filter($jobs, static fn($j) => in_array($j['status'], ['failed', 'uncertain'], true));
$doneN = count(array_filter($jobs, static fn($j) => $j['status'] === 'done'));
$pendN = count(array_filter($jobs, static fn($j) => in_array($j['status'], ['pending', 'sending'], true)));
$okLog = count(array_filter($log, static fn($l) => $l['ok']));
$avgMs = $log ? (int) round(array_sum(array_map(static fn($l) => (int) $l['ms'], $log)) / count($log)) : 0;
?>
<div class="topbar"><div><h1>SoftOne</h1><div class="sub"><?= $mode === 'live' ? 'Live σύνδεση' : 'Δοκιμαστικά δεδομένα' ?> · τελευταίος συγχρονισμός <?= e(ago($lastSync)) ?></div></div><div class="grow"></div>
  <?php if (can('settings.manage')): ?><a class="btn" href="/settings"><?= icon('settings', 16) ?> Ρυθμίσεις</a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if ($open): ?>
    <div class="flash warning"><?= icon('alert', 17) ?><span><b><?= count($open) ?> κινήσεις θέλουν έλεγχο.</b> «Προς έλεγχο» σημαίνει ότι το SoftOne δεν απάντησε: ελέγξτε αν δημιουργήθηκε το παραστατικό πριν την ξαναστείλετε.</span></div>
  <?php endif; ?>
  <div class="kpis kpis-ic">
    <div class="kpi ok"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Ολοκληρωμένες κινήσεις</small><b class="num"><?= $doneN ?></b></div></div>
    <div class="kpi <?= $open ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Θέλουν έλεγχο</small><b class="num"><?= count($open) ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('clock', 18) ?></span><div><small>Σε αναμονή</small><b class="num"><?= $pendN ?></b></div></div>
    <div class="kpi <?= $log && $okLog < count($log) ? 'warn' : '' ?>"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Επιτυχείς κλήσεις · μέσος χρόνος</small><b class="num"><?= $log ? round(100 * $okLog / count($log)) . '%' : '—' ?></b> <span class="muted num"><?= $avgMs ?> ms</span></div></div>
  </div>
  <?php
  $D = $diag; $sst = (array) ($D['state'] ?? []); $m = (array) ($D['method'] ?? []);
  $stOk = ($sst['state'] ?? '') === 'done'; $stErr = ($sst['state'] ?? '') === 'error';
  $cronOk = $D['last_cron'] && time() - strtotime((string) $D['last_cron']) < 900;
  $row = static fn(string $k, string $v, string $tone = '') => '<div class="dg-row"><span>' . e($k) . '</span><b class="' . $tone . '">' . $v . '</b></div>';
  ?>
  <section class="card" id="sync-diag" style="margin-bottom:16px">
    <div class="card-h"><?= icon('sync', 16) ?><div class="h-t"><b>Διάγνωση συγχρονισμού παραγγελιών</b><small>Πώς ξεκινά ο συγχρονισμός σε αυτόν τον server και ποιο ήταν το τελευταίο αποτέλεσμα</small></div>
      <div class="grow"></div>
      <?php if (can('orders.sync')): ?><form method="post" action="/soft1/sync-now" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').lastChild.textContent=' Συγχρονισμός…'"><?= csrf_field() ?><button class="btn primary sm"><?= icon('sync', 14) ?> Συγχρονισμός τώρα</button></form><?php endif; ?>
    </div>
    <?php if ($stErr): ?><div class="err-clamp dg-err"><?= icon('alert', 14) ?><span><b>Τελευταίο σφάλμα (<?= e(dt((string) ($sst['at'] ?? ''), 'd/m H:i:s')) ?>):</b> <?= e((string) ($sst['error'] ?? '')) ?></span></div><?php endif; ?>
    <div class="dg">
      <div>
        <?= $row('Τελευταίος επιτυχής', $D['last_sync'] ? e(dt((string) $D['last_sync'], 'd/m H:i:s')) . ' · ' . e(ago((string) $D['last_sync'])) : '—', $D['last_sync'] ? '' : 'bad') ?>
        <?= $row('Κατάσταση', e($D['running'] ? 'τρέχει τώρα' : (string) ($sst['state'] ?? '—')) . (!empty($sst['by']) ? ' <small class="muted">(' . e((string) $sst['by']) . ')</small>' : ''), $stErr ? 'bad' : ($stOk ? 'ok' : '')) ?>
        <?= $row('Τρόπος εκκίνησης', ($m['method'] ?? '') === 'inline' ? 'μέσα στο αίτημα' . (!empty($m['why']) ? ' <small class="muted">— ' . e((string) $m['why']) . '</small>' : '') : (($m['method'] ?? '') === 'background' ? 'διεργασία background' : '—')) ?>
        <?= $row('Cron (Scheduled Task)', $D['last_cron'] ? e(ago((string) $D['last_cron'])) : 'δεν έχει τρέξει ποτέ', $cronOk ? 'ok' : 'warn') ?>
      </div>
      <div>
        <?= $row('PHP web', e((string) $D['sapi']) . ' · ' . e((string) $D['php_version'])) ?>
        <?= $row('PHP CLI', '<span class="mono">' . e((string) $D['php_cli']) . '</span>') ?>
        <?= $row('Εκκίνηση διεργασιών (exec)', $D['can_spawn'] ? 'επιτρέπεται' : 'απενεργοποιημένη', $D['can_spawn'] ? 'ok' : 'warn') ?>
        <?= $row('open_basedir', $D['open_basedir'] !== '' ? 'ενεργό' : 'όχι', '') ?>
      </div>
    </div>
    <?php if (!$cronOk): ?>
      <p class="note dg-note"><?= icon('info', 15) ?><span>Για σταθερό συγχρονισμό σε Plesk, ορίστε <b>Websites &amp; Domains → Scheduled Tasks → Run a command</b> κάθε 2 λεπτά:<br><code class="mono"><?= e((string) $D['php_cli']) ?> <?= e(ROOT) ?>/bin/sync.php cron</code><?= $D['bg_failed'] ? '<br>Η διεργασία background απέτυχε (' . e(ago((string) $D['bg_failed'])) . ')· αν το PHP CLI δεν είναι σωστό, ορίστε <code>app.php_cli</code> στο config/config.php.' : '' ?></span></p>
    <?php endif; ?>
    <?php if ($D['log']): ?><details class="dg-log"><summary>Μηνύματα διεργασίας (storage/sync-launch.log)</summary><pre class="test-out"><?= e(implode("\n", $D['log'])) ?></pre></details><?php endif; ?>
  </section>

  <div class="card" style="margin-bottom:16px">
    <div class="card-h"><?= icon('zap', 16) ?><div class="h-t"><b>Κινήσεις εκτέλεσης</b><small>Μετασχηματισμοί παραγγελιών σε παραστατικά</small></div></div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>#</th><th>Παραγγελία</th><th>Κατάσταση</th><th class="hide-m">Χρόνος</th><th>Λεπτομέρειες</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($jobs as $j): [$tone, $label] = $st[$j['status']] ?? ['', $j['status']]; $resp = json_decode((string) $j['response'], true) ?: []; ?>
        <tr style="cursor:default">
          <td class="muted num"><?= (int) $j['id'] ?></td>
          <td><b><?= e($j['fincode'] ?: $j['findoc']) ?></b></td>
          <td><span class="badge <?= $tone ?>"><?= e($label) ?></span></td>
          <td class="hide-m muted"><?= e(dt($j['sent_at'] ?: $j['created_at'])) ?></td>
          <td class="job-det"><?= $j['status'] === 'done' ? '<b class="mono">' . e((string) ($resp['fincode'] ?? $resp['manual'] ?? $resp['id'] ?? '')) . '</b>' : '<span class="err-clamp" title="' . e((string) $j['last_error']) . '">' . icon('alert', 14) . '<span>' . e((string) $j['last_error']) . '</span></span>' ?></td>
          <td class="job-act-cell">
            <?php if (in_array($j['status'], ['failed', 'uncertain'], true) && can('execute.run')): ?>
              <form method="post" action="/soft1/jobs/<?= (int) $j['id'] ?>" class="job-act" onsubmit="return this.elements.do.value!=='resend'||confirm('Βεβαιωθήκατε στο SoftOne ότι ΔΕΝ δημιουργήθηκε παραστατικό; Αλλιώς θα γίνει διπλό.')">
                <?= csrf_field() ?><input type="hidden" name="do" value="">
                <input class="input" name="doc" placeholder="Αρ. παραστατικού">
                <button class="btn sm" onclick="this.form.elements.do.value='done'">✓ Υπάρχει ήδη</button>
                <button class="btn sm" onclick="this.form.elements.do.value='resend'">↻ Αποστολή ξανά</button>
                <button class="btn sm ghost" onclick="this.form.elements.do.value='cancel'">Ακύρωση</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if (!$jobs): ?><div class="empty">Δεν έχουν σταλεί ακόμη κινήσεις.</div><?php endif; ?>
  </div>
  <div class="card">
    <div class="card-h"><?= icon('database', 16) ?><div class="h-t"><b>Log κλήσεων</b><small>Κλικ σε μια γραμμή για αίτημα / απάντηση</small></div></div>
    <div class="tbl-wrap"><table class="tbl" id="logTable">
      <thead><tr><th>Ώρα</th><th>Service</th><th>Αποτέλεσμα</th><th class="r">ms</th></tr></thead>
      <tbody>
      <?php foreach ($log as $l): ?>
        <tr data-log="<?= (int) $l['id'] ?>"><td class="muted num"><?= e(dt($l['at'], 'd/m H:i:s')) ?></td><td class="mono"><?= e($l['service']) ?></td>
          <td><?= $l['ok'] ? '<span class="badge ok">OK</span>' : '<span class="badge bad">' . e(mb_strimwidth((string) $l['error'], 0, 80, '…')) . '</span>' ?></td><td class="r num"><?= (int) $l['ms'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <pre class="test-out" id="logOut" hidden></pre>
  </div>
</div>
<script>
document.getElementById('logTable').addEventListener('click', function (e) {
  var tr = e.target.closest('[data-log]'); if (!tr) { return; }
  fetch('/soft1/log/' + tr.dataset.log, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' } }).then(function (r) { return r.json(); }).then(function (j) {
    var o = document.getElementById('logOut'), f = function (s) { try { return JSON.stringify(JSON.parse(s), null, 2); } catch (x) { return s || ''; } };
    o.hidden = false; o.textContent = 'ΑΙΤΗΜΑ\n' + f(j.request) + '\n\nΑΠΑΝΤΗΣΗ\n' + f(j.response) + (j.error ? '\n\nΣΦΑΛΜΑ\n' + j.error : '');
    o.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  });
});
</script>
