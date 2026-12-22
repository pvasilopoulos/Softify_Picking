<?php
$st = ['done' => ['ok', 'Ολοκληρώθηκε'], 'failed' => ['bad', 'Απέτυχε'], 'uncertain' => ['warn', 'Προς έλεγχο'], 'sending' => ['info', 'Αποστολή…'], 'cancelled' => ['', 'Ακυρώθηκε'], 'pending' => ['info', 'Σε αναμονή']];
$grp = static fn(string $s) => in_array($s, ['failed', 'uncertain'], true) ? 'open' : (in_array($s, ['pending', 'sending'], true) ? 'pend' : ($s === 'done' ? 'done' : 'other'));
$open = array_filter($jobs, static fn($j) => $grp($j['status']) === 'open');
$doneN = count(array_filter($jobs, static fn($j) => $j['status'] === 'done'));
$pendN = count(array_filter($jobs, static fn($j) => $grp($j['status']) === 'pend'));
$errLog = count(array_filter($log, static fn($l) => !$l['ok']));

// 24ωρο: κλήσεις ανά ώρα (επιτυχείς / σφάλματα)
$n24 = count($calls24);
$ok24 = count(array_filter($calls24, static fn($c) => (int) $c['ok']));
$hours = [];
for ($i = 23; $i >= 0; $i--) {
    $hours[date('Y-m-d H', time() - $i * 3600)] = [0, 0];
}
foreach ($calls24 as $c) {
    $h = substr((string) $c['at'], 0, 13);
    if (isset($hours[$h])) {
        $hours[$h][(int) $c['ok'] ? 0 : 1]++;
    }
}
$hMax = max(1, ...array_map(static fn($v) => $v[0] + $v[1], array_values($hours)));
$avg24 = $services ? (int) round(array_sum(array_map(static fn($s) => (float) $s['avg_ms'] * (int) $s['n'], $services)) / max(1, $n24)) : 0;

// Συγχρονισμός
$D = $diag; $sst = (array) ($D['state'] ?? []); $m = (array) ($D['method'] ?? []);
$res = (array) ($sst['result'] ?? []);
$stErr = ($sst['state'] ?? '') === 'error';
$cronOk = $D['last_cron'] && time() - strtotime((string) $D['last_cron']) < 900;
$row = static fn(string $k, string $v, string $tone = '') => '<div class="dg-row"><span>' . e($k) . '</span><b class="' . $tone . '">' . $v . '</b></div>';
$live = $mode === 'live';
$health = $stErr || $open ? 'bad' : (!$live || ($n24 && $ok24 < $n24) || !$cronOk ? 'warn' : 'ok');
$secs = static fn($ms) => $ms === null ? '—' : ((int) $ms >= 1000 ? number_format((int) $ms / 1000, 1, ',', '') . '″' : (int) $ms . ' ms');
?>
<div class="topbar"><div><h1>SoftOne</h1><div class="sub">Σύνδεση, συγχρονισμός παραγγελιών, κινήσεις εκτέλεσης και κλήσεις Web Services</div></div><div class="grow"></div>
  <?php if (can('orders.sync')): ?><form method="post" action="/soft1/sync-now" onsubmit="var b=this.querySelector('button');b.disabled=true;b.lastChild.textContent=' Συγχρονισμός…'"><?= csrf_field() ?><button class="btn primary" title="Συγχρονισμός μέσα στο αίτημα: δείχνει το πραγματικό σφάλμα αν αποτύχει"><?= icon('sync', 16) ?> Συγχρονισμός τώρα</button></form><?php endif; ?>
  <?php if (can('settings.manage')): ?><a class="btn" href="/settings#soft1"><?= icon('settings', 16) ?><span class="hide-m"> Ρυθμίσεις σύνδεσης</span></a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>

  <section class="card s1-hero tone-<?= $health ?>">
    <div class="s1-conn">
      <span class="s1-logo"><?= icon('link', 22) ?><i class="s1-pulse"></i></span>
      <div>
        <small>Σύνδεση</small>
        <b><?= $live ? 'Live' : 'Δοκιμαστικά δεδομένα' ?></b>
        <span class="muted mono"><?= e($host ?: ($live ? 'χωρίς URL' : 'demo')) ?></span>
        <span class="s1-health <?= $health ?>"><?= ['ok' => '✓ Όλα λειτουργούν', 'warn' => '⚠ Θέλει προσοχή', 'bad' => '✕ Υπάρχουν σφάλματα'][$health] ?></span>
      </div>
    </div>
    <div class="s1-sync">
      <small>Τελευταίος συγχρονισμός</small>
      <b><?= $D['last_sync'] ? e(ago((string) $D['last_sync'])) : 'ποτέ' ?><?php if ($D['running']): ?> <span class="badge info">τρέχει τώρα</span><?php endif; ?></b>
      <?php if ($res): ?>
        <div class="s1-chips">
          <span><b class="num"><?= (int) ($res['orders'] ?? 0) ?></b> παραγγελίες</span>
          <span><b class="num"><?= (int) ($res['lines'] ?? 0) ?></b> γραμμές</span>
          <?php if (isset($res['changed'])): ?><span title="Παραγγελίες που άλλαξαν στο SoftOne και γράφτηκαν"><b class="num"><?= (int) $res['changed'] ?></b> αλλαγές</span><?php endif; ?>
          <?php if (!empty($res['new'])): ?><span class="ok"><b class="num">+<?= (int) $res['new'] ?></b> νέες</span><?php endif; ?>
          <?php if (!empty($res['closed'])): ?><span><b class="num"><?= (int) $res['closed'] ?></b> έκλεισαν</span><?php endif; ?>
          <?php if (!empty($res['closed_picking'])): ?><span class="warn" title="Ήταν σε picking χωρίς συσκευασία"><b class="num"><?= (int) $res['closed_picking'] ?></b> από picking</span><?php endif; ?>
          <?php if (!empty($res['close_held'])): ?><span class="warn" title="Πάνω από το όριο ασφαλείας: δεν έκλεισε καμία, περιμένει έγκριση στις Παραγγελίες"><b class="num"><?= (int) $res['close_held'] ?></b> σε αναμονή έγκρισης</span><?php endif; ?>
          <?php if (!empty($res['purged'])): ?><span title="Οριστική διαγραφή κλεισμένων"><b class="num"><?= (int) $res['purged'] ?></b> σβήστηκαν</span><?php endif; ?>
        </div>
        <?php if (isset($res['fetch_ms'], $res['db_ms'])): $tot = max(1, (int) $res['fetch_ms'] + (int) $res['db_ms']); ?>
          <div class="s1-split" title="Χρόνος λήψης από SoftOne και εγγραφής στη βάση">
            <i style="width:<?= round(100 * $res['fetch_ms'] / $tot, 1) ?>%"></i><i class="db" style="width:<?= max(1.5, round(100 * $res['db_ms'] / $tot, 1)) ?>%"></i>
          </div>
          <div class="s1-split-l"><span><i></i>SoftOne <?= $secs($res['fetch_ms']) ?></span><span><i class="db"></i>βάση <?= $secs($res['db_ms']) ?></span></div>
        <?php elseif (isset($res['ms'])): ?><span class="muted">Διάρκεια <?= $secs($res['ms']) ?></span><?php endif; ?>
      <?php elseif ($D['running']): ?><span class="muted s1-run"><span class="spin"></span> Λήψη από SoftOne σε εξέλιξη· τα αποτελέσματα εμφανίζονται μόλις τελειώσει.</span>
      <?php elseif ($stErr): ?><span class="bad-t"><?= e(mb_strimwidth((string) ($sst['error'] ?? ''), 0, 140, '…')) ?></span><?php endif; ?>
    </div>
    <div class="s1-act">
      <div class="s1-act-h"><small>Κλήσεις 24ώρου</small><span class="num"><b><?= $n24 ?></b> · <?= $n24 ? round(100 * $ok24 / $n24, 1) . '%' : '—' ?> επιτυχία · μ.ό. <?= $secs($avg24) ?></span></div>
      <div class="s1-bars" aria-label="Κλήσεις ανά ώρα, τελευταίες 24 ώρες">
        <?php foreach ($hours as $h => [$ok, $bad]): ?>
          <span title="<?= e(substr($h, 11)) ?>:00 · <?= $ok ?> επιτυχείς<?= $bad ? ', ' . $bad . ' σφάλματα' : '' ?>"><i style="height:<?= round(100 * ($ok + $bad) / $hMax) ?>%"><?php if ($bad): ?><em style="height:<?= round(100 * $bad / ($ok + $bad)) ?>%"></em><?php endif; ?></i></span>
        <?php endforeach; ?>
      </div>
      <div class="s1-bars-x"><span>−24 ώρ.</span><span>−12</span><span>τώρα</span></div>
    </div>
  </section>

  <?php if ($open): ?>
    <div class="flash warning"><?= icon('alert', 17) ?><span><b><?= count($open) ?> κινήσεις θέλουν έλεγχο.</b> «Προς έλεγχο» σημαίνει ότι το SoftOne δεν απάντησε: ελέγξτε αν δημιουργήθηκε το παραστατικό πριν την ξαναστείλετε.</span> <a href="#jobs" class="btn sm" data-s1-go="jobs" data-s1-f="open">Προβολή</a></div>
  <?php endif; ?>

  <div class="kpis kpis-ic s1-kpis">
    <a class="kpi ok" href="#jobs" data-s1-go="jobs" data-s1-f="done"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Ολοκληρωμένες κινήσεις</small><b class="num"><?= $doneN ?></b></div></a>
    <a class="kpi <?= $open ? 'bad' : '' ?>" href="#jobs" data-s1-go="jobs" data-s1-f="open"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Θέλουν έλεγχο</small><b class="num"><?= count($open) ?></b></div></a>
    <a class="kpi" href="#jobs" data-s1-go="jobs" data-s1-f="pend"><span class="kpi-ic"><?= icon('clock', 18) ?></span><div><small>Σε αναμονή</small><b class="num"><?= $pendN ?></b></div></a>
    <a class="kpi <?= $errLog ? 'warn' : '' ?>" href="#log" data-s1-go="log" data-s1-f="err"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Σφάλματα κλήσεων (τελευταίες <?= count($log) ?>)</small><b class="num"><?= $errLog ?></b></div></a>
  </div>

  <div class="card s1-main">
    <div class="stk-tabs" role="tablist">
      <button type="button" data-s1tab="jobs"><?= icon('zap', 15) ?> Κινήσεις εκτέλεσης <i class="<?= $open ? 'b' : '' ?>"><?= count($jobs) ?></i></button>
      <button type="button" data-s1tab="services"><?= icon('database', 15) ?> Υπηρεσίες <i><?= count($services) ?></i></button>
      <button type="button" data-s1tab="log"><?= icon('activity', 15) ?> Log κλήσεων <i class="<?= $errLog ? 'b' : '' ?>"><?= count($log) ?></i></button>
      <button type="button" data-s1tab="diag"><?= icon('sync', 15) ?> Διάγνωση συγχρονισμού<?php if ($stErr || !$cronOk): ?> <i class="b">!</i><?php endif; ?></button>
    </div>

    <!-- Κινήσεις -->
    <div class="s1-pane" data-s1pane="jobs">
      <div class="s1-tools">
        <div class="s1-f" data-s1-filter="jobs">
          <button type="button" data-f="all" class="on">Όλες <i><?= count($jobs) ?></i></button>
          <button type="button" data-f="open" class="<?= $open ? 'b' : '' ?>">Θέλουν έλεγχο <i><?= count($open) ?></i></button>
          <button type="button" data-f="pend">Σε αναμονή <i><?= $pendN ?></i></button>
          <button type="button" data-f="done">Ολοκληρωμένες <i><?= $doneN ?></i></button>
        </div>
        <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Παραγγελία, παραστατικό, σφάλμα…" data-s1-q="jobs"></label>
      </div>
      <div class="tbl-wrap"><table class="tbl s1-tbl">
        <thead><tr><th>#</th><th>Παραγγελία</th><th>Κατάσταση</th><th class="hide-m">Χρόνος</th><th>Αποτέλεσμα</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($jobs as $j): [$tone, $label] = $st[$j['status']] ?? ['', $j['status']]; $resp = json_decode((string) $j['response'], true) ?: []; $doc = (string) ($resp['fincode'] ?? $resp['manual'] ?? $resp['id'] ?? ''); $no = (string) ($j['fincode'] ?: $j['findoc']);
          $fix = $j['kind'] === 'stockfix'; $tra = $j['kind'] === 'transfer'; if ($j['kind'] === 'orderedit') { $no = 'Αλλαγή · ' . $no; } $rt = $j['kind'] === 'returns'; $rtId = 0;
          if ($rt) { $pl = json_decode((string) $j['payload'], true) ?: []; $rtId = (int) ($pl['return'] ?? 0); $no = 'Επιστροφή · ' . (string) (($pl['data']['SOFTIFY']['RETURN']['CODE'] ?? '') ?: $rtId); }
          if ($tra) { $pl = json_decode((string) $j['payload'], true) ?: []; $no = 'Ενδοδιακίνηση · T' . (int) ($pl['transfer'] ?? 0); }
          if ($fix) { $pl = json_decode((string) $j['payload'], true) ?: []; $no = 'Απόθεμα · ' . preg_replace('/^.*καταμέτρηση (\S+).*$/u', '$1', (string) (($pl['data'][$pl['object'] ?? ''][0]['COMMENTS'] ?? '') ?: '—')); } ?>
          <tr data-f="<?= $grp($j['status']) ?>" data-q="<?= e(mb_strtolower($no . ' ' . $doc . ' ' . $j['last_error'] . ' ' . $label)) ?>" class="<?= $grp($j['status']) === 'open' ? 's1-open' : '' ?>">
            <td class="muted num"><?= (int) $j['id'] ?></td>
            <td><a class="s1-ord" href="<?= $rt ? '/m/returns/' . $rtId : ($tra ? '/stock/stores#transfers' : ($fix ? '/issues#counts' : ($j['kind'] === 'orderedit' ? '/orders/' . (int) $j['findoc'] . '/edit?back=%2Fsoft1' : '/orders?q=' . urlencode($no) . '&tab=all'))) ?>"><b class="num"><?= e($no) ?></b></a><?php if ((int) $j['attempts'] > 1): ?> <small class="muted"><?= (int) $j['attempts'] ?> προσπάθειες</small><?php endif; ?></td>
            <td><span class="badge <?= $tone ?>"><?= e($label) ?></span></td>
            <td class="hide-m muted num" title="<?= e(dt($j['sent_at'] ?: $j['created_at'], 'd/m/Y H:i:s')) ?>"><?= e(dt($j['sent_at'] ?: $j['created_at'], 'd/m H:i')) ?></td>
            <td class="job-det"><?= $j['status'] === 'done' ? '<span class="s1-doc">' . icon('check', 13) . '<b class="mono">' . e($doc) . '</b>' . (isset($resp['manual']) ? ' <small class="muted">χειροκίνητα</small>' : '') . '</span>' : ($j['last_error'] ? '<span class="err-clamp" title="' . e((string) $j['last_error']) . '">' . icon('alert', 14) . '<span>' . e((string) $j['last_error']) . '</span></span>' : '<span class="muted">—</span>') ?></td>
            <td class="job-act-cell">
              <?php if ($j['last_error'] && $grp($j['status']) === 'open' && ai_on('outbox')): ?><button type="button" class="btn ghost sm ai-btn" data-ai-run="/ai/outbox/<?= (int) $j['id'] ?>" data-ai-out="#aiJob<?= (int) $j['id'] ?>" title="Το AI εξηγεί το σφάλμα σε απλά ελληνικά και προτείνει τι να ελέγξετε"><?= icon('sparkles', 14) ?> Εξήγηση</button><div class="ai-result ai-pop" id="aiJob<?= (int) $j['id'] ?>" hidden></div><?php endif; ?>
              <?php $oe = $j['kind'] === 'orderedit'; if ($grp($j['status']) === 'open' && ($rt ? can('returns.run') : ($oe ? can('orderedit.approve') || can('orderedit.manage') : ($tra ? can('stock.transfer') : ($fix ? can('stock.adjust') : can('execute.run')))))): ?>
                <details class="xmore s1-fix"><summary class="btn sm primary">Επίλυση</summary>
                  <div class="xmore-m">
                    <form method="post" action="/soft1/jobs/<?= (int) $j['id'] ?>" class="s1-fix-f">
                      <?= csrf_field() ?>
                      <?php if ($rt): ?>
                      <p class="muted">Ελέγξτε στο SoftOne αν δημιουργήθηκε το πιστωτικό της <b><?= e(substr($no, strlen('Επιστροφή · '))) ?></b>.</p>
                      <button class="xm-item" name="do" value="done"><?= icon('check', 16) ?><span><b>Δημιουργήθηκε στο SoftOne</b><small>Η επιστροφή σημειώνεται ως καταχωρημένη</small></span></button>
                      <button class="xm-item bad" name="do" value="cancel"><?= icon('x', 16) ?><span><b>Δεν δημιουργήθηκε</b><small>Η επιστροφή μπορεί να σταλεί ξανά από τη σελίδα της</small></span></button>
                      <?php elseif ($oe): ?>
                      <p class="muted">Ελέγξτε στο SoftOne αν πέρασε η αλλαγή στην παραγγελία <b><?= e(substr($no, strlen('Αλλαγή · '))) ?></b>.</p>
                      <button class="xm-item" name="do" value="done"><?= icon('check', 16) ?><span><b>Πέρασε στο SoftOne</b><small>Η αλλαγή εφαρμόζεται και στην εφαρμογή</small></span></button>
                      <button class="xm-item" name="do" value="resend" onclick="return confirm('Ξανά αποστολή της αλλαγής στο SoftOne;')"><?= icon('sync', 16) ?><span><b>Αποστολή ξανά</b><small>Η αλλαγή ξαναστέλνεται (ίδιες τιμές)</small></span></button>
                      <button class="xm-item bad" name="do" value="cancel"><?= icon('x', 16) ?><span><b>Ακύρωση αλλαγής</b><small>Η παραγγελία μένει όπως ήταν</small></span></button>
                      <?php else: ?>
                      <p class="muted">Ελέγξτε πρώτα στο SoftOne αν δημιουργήθηκε παραστατικό για την <b><?= e($no) ?></b>.</p>
                      <label class="f"><span>Δημιουργήθηκε — αριθμός παραστατικού</span><span class="s1-fix-row"><input class="input" name="doc" placeholder="π.χ. ΔΑ-Τ 1234"><button class="btn sm" name="do" value="done">✓ Καταχώριση</button></span></label>
                      <div class="s1-fix-or"><span>ή</span></div>
                      <button class="xm-item" name="do" value="resend" onclick="return confirm('Βεβαιωθήκατε στο SoftOne ότι ΔΕΝ δημιουργήθηκε παραστατικό; Αλλιώς θα γίνει διπλό.')"><?= icon('sync', 16) ?><span><b>Αποστολή ξανά</b><small>Μόνο αν ΔΕΝ δημιουργήθηκε στο SoftOne</small></span></button>
                      <button class="xm-item bad" name="do" value="cancel"><?= icon('x', 16) ?><span><b>Ακύρωση κίνησης</b><small><?= $fix ? 'Η απόκλιση μένει ανοιχτή για νέα μέτρηση' : 'Η παραγγελία μένει εκκρεμής' ?></small></span></button>
                      <?php endif; ?>
                    </form>
                  </div>
                </details>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="empty" data-s1-empty="jobs" <?= $jobs ? 'hidden' : '' ?>><?= $jobs ? 'Καμία κίνηση δεν ταιριάζει.' : 'Δεν έχουν σταλεί ακόμη κινήσεις.' ?></div>
    </div>

    <!-- Υπηρεσίες -->
    <div class="s1-pane" data-s1pane="services" hidden>
      <p class="s1-lead muted">Κλήσεις ανά υπηρεσία το τελευταίο 24ωρο. Κλικ σε μια υπηρεσία για τις κλήσεις της στο log.</p>
      <div class="s1-svcs">
        <?php foreach ($services as $sv): $n = (int) $sv['n']; $okp = $n ? 100 * (int) $sv['ok'] / $n : 0; $tone = $okp >= 99.5 ? 'ok' : ($okp >= 90 ? 'warn' : 'bad'); ?>
          <a class="s1-svc" href="#log" data-s1-go="log" data-s1-svc="<?= e($sv['service']) ?>">
            <div class="s1-svc-h"><b class="mono"><?= e($sv['service']) ?></b><span class="badge <?= $tone ?>"><?= number_format($okp, $okp >= 99.95 || $okp == 0 ? 0 : 1, ',', '') ?>%</span></div>
            <div class="s1-svc-bar"><i class="<?= $tone ?>" style="width:<?= round($okp, 1) ?>%"></i></div>
            <div class="s1-svc-m">
              <span><small>Κλήσεις</small><b class="num"><?= $n ?></b></span>
              <span><small>Σφάλματα</small><b class="num <?= $n - (int) $sv['ok'] ? 'bad-t' : '' ?>"><?= $n - (int) $sv['ok'] ?></b></span>
              <span><small>Μέσος χρόνος</small><b class="num"><?= $secs((int) round((float) $sv['avg_ms'])) ?></b></span>
              <span><small>Μέγιστος</small><b class="num"><?= $secs((int) $sv['max_ms']) ?></b></span>
            </div>
            <small class="muted">τελευταία κλήση <?= e(ago((string) $sv['last_at'])) ?></small>
          </a>
        <?php endforeach; ?>
      </div>
      <?php if (!$services): ?><div class="empty">Καμία κλήση το τελευταίο 24ωρο.</div><?php endif; ?>
    </div>

    <!-- Log κλήσεων -->
    <div class="s1-pane" data-s1pane="log" hidden>
      <div class="s1-tools">
        <div class="s1-f" data-s1-filter="log">
          <button type="button" data-f="all" class="on">Όλες <i><?= count($log) ?></i></button>
          <button type="button" data-f="err" class="<?= $errLog ? 'b' : '' ?>">Σφάλματα <i><?= $errLog ?></i></button>
          <button type="button" data-f="slow">Αργές &gt; 5″</button>
        </div>
        <select class="input s1-svc-sel" data-s1-svc-sel><option value="">Όλες οι υπηρεσίες</option><?php foreach (array_unique(array_column($log, 'service')) as $sv): ?><option value="<?= e($sv) ?>"><?= e($sv) ?></option><?php endforeach; ?></select>
        <label class="s1-q"><?= icon('search', 14) ?><input type="search" placeholder="Υπηρεσία, σφάλμα…" data-s1-q="log"></label>
      </div>
      <div class="tbl-wrap"><table class="tbl s1-tbl" id="logTable">
        <thead><tr><th>Ώρα</th><th>Υπηρεσία</th><th>Αποτέλεσμα</th><th class="r">Χρόνος</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($log as $l): ?>
          <tr data-log="<?= (int) $l['id'] ?>" data-f="<?= $l['ok'] ? 'ok' : 'err' ?>" data-ms="<?= (int) $l['ms'] ?>" data-svc="<?= e($l['service']) ?>" data-q="<?= e(mb_strtolower($l['service'] . ' ' . $l['error'])) ?>">
            <td class="muted num" title="<?= e(dt($l['at'], 'd/m/Y H:i:s')) ?>"><?= e(dt($l['at'], 'd/m H:i:s')) ?></td><td class="mono"><?= e($l['service']) ?></td>
            <td><?= $l['ok'] ? '<span class="badge ok">OK</span>' : '<span class="err-clamp" title="' . e((string) $l['error']) . '">' . icon('alert', 14) . '<span>' . e(mb_strimwidth((string) $l['error'], 0, 120, '…')) . '</span></span>' ?></td>
            <td class="r num"><span class="s1-ms <?= (int) $l['ms'] > 5000 ? 'slow' : ((int) $l['ms'] > 2000 ? 'mid' : '') ?>"><?= $secs((int) $l['ms']) ?></span></td>
            <td class="r"><span class="s1-open-l">Λεπτομέρειες →</span></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <div class="empty" data-s1-empty="log" <?= $log ? 'hidden' : '' ?>><?= $log ? 'Καμία κλήση δεν ταιριάζει.' : 'Δεν υπάρχουν κλήσεις.' ?></div>
    </div>

    <!-- Διάγνωση -->
    <div class="s1-pane" data-s1pane="diag" id="sync-diag" hidden>
      <p class="s1-lead muted">Πώς ξεκινά ο συγχρονισμός σε αυτόν τον server και ποιο ήταν το τελευταίο αποτέλεσμα.</p>
      <?php if ($stErr): ?><div class="err-clamp dg-err"><?= icon('alert', 14) ?><span><b>Τελευταίο σφάλμα (<?= e(dt((string) ($sst['at'] ?? ''), 'd/m H:i:s')) ?>):</b> <?= e((string) ($sst['error'] ?? '')) ?></span></div><?php endif; ?>
      <div class="dg">
        <div>
          <?= $row('Τελευταίος επιτυχής', $D['last_sync'] ? e(dt((string) $D['last_sync'], 'd/m H:i:s')) . ' · ' . e(ago((string) $D['last_sync'])) : '—', $D['last_sync'] ? '' : 'bad') ?>
          <?= $row('Κατάσταση', e($D['running'] ? 'τρέχει τώρα' : (string) ($sst['state'] ?? '—')) . (!empty($sst['by']) ? ' <small class="muted">(' . e((string) $sst['by']) . ')</small>' : ''), $stErr ? 'bad' : (($sst['state'] ?? '') === 'done' ? 'ok' : '')) ?>
          <?= $row('Τρόπος εκκίνησης', ($m['method'] ?? '') === 'inline' ? 'μετά την απάντηση του αιτήματος' . (!empty($m['why']) ? ' <small class="muted">— ' . e((string) $m['why']) . '</small>' : '') : (($m['method'] ?? '') === 'background' ? 'διεργασία background' : '—')) ?>
          <?= $row('Cron (Scheduled Task)', $D['last_cron'] ? e(ago((string) $D['last_cron'])) : 'δεν έχει τρέξει ποτέ', $cronOk ? 'ok' : 'warn') ?>
          <?php if (isset($res['fetch_ms'])): ?><?= $row('Χρόνος λήψης / εγγραφής', $secs($res['fetch_ms']) . ' / ' . $secs($res['db_ms'] ?? null)) ?><?php endif; ?>
        </div>
        <div>
          <?= $row('PHP web', e((string) $D['sapi']) . ' · ' . e((string) $D['php_version'])) ?>
          <?= $row('PHP CLI', '<span class="mono">' . e((string) $D['php_cli']) . '</span>') ?>
          <?= $row('Εκκίνηση διεργασιών (exec)', $D['can_spawn'] ? 'επιτρέπεται' : 'απενεργοποιημένη', $D['can_spawn'] ? 'ok' : 'warn') ?>
          <?= $row('open_basedir', $D['open_basedir'] !== '' ? 'ενεργό' : 'όχι', '') ?>
          <?= $row('max_execution_time', (int) $D['max_exec'] ? (int) $D['max_exec'] . '″' : 'χωρίς όριο') ?>
        </div>
      </div>
      <?php if (!$cronOk): ?>
        <p class="note dg-note"><?= icon('info', 15) ?><span>Για σταθερό συγχρονισμό σε Plesk, ορίστε <b>Websites &amp; Domains → Scheduled Tasks → Run a command</b> κάθε 2 λεπτά:<br><code class="mono" data-cp="<?= e((string) $D['php_cli'] . ' ' . ROOT . '/bin/sync.php cron') ?>" data-cp-label="Εντολή cron"><?= e((string) $D['php_cli']) ?> <?= e(ROOT) ?>/bin/sync.php cron</code><?= $D['bg_failed'] ? '<br>Η διεργασία background απέτυχε (' . e(ago((string) $D['bg_failed'])) . ')· αν το PHP CLI δεν είναι σωστό, ορίστε <code>app.php_cli</code> στο config/config.php.' : '' ?></span></p>
      <?php endif; ?>
      <?php if ($D['log']): ?><details class="dg-log"><summary>Μηνύματα διεργασίας (storage/sync-launch.log)</summary><pre class="test-out"><?= e(implode("\n", $D['log'])) ?></pre></details><?php endif; ?>
    </div>
  </div>
</div>

<dialog class="s1-dlg" data-s1-dlg>
  <div class="s1-dlg-h"><div><small data-dl-when></small><b class="mono" data-dl-svc></b></div><span data-dl-badge></span><div class="grow"></div>
    <button type="button" class="btn sm ghost" data-dl-prev title="Προηγούμενη (↑)">↑</button><button type="button" class="btn sm ghost" data-dl-next title="Επόμενη (↓)">↓</button>
    <button type="button" class="btn sm ghost" data-dl-close aria-label="Κλείσιμο"><?= icon('x', 16) ?></button></div>
  <div class="s1-dlg-err" data-dl-err hidden></div>
  <div class="s1-dlg-b">
    <section><div class="s1-dlg-t"><b>Αίτημα</b><button type="button" class="btn sm ghost" data-dl-copy="req"><?= icon('copy', 13) ?> Αντιγραφή</button></div><pre data-dl-req></pre></section>
    <section><div class="s1-dlg-t"><b>Απάντηση</b><button type="button" class="btn sm ghost" data-dl-copy="res"><?= icon('copy', 13) ?> Αντιγραφή</button></div><pre data-dl-res></pre></section>
  </div>
</dialog>

<script>
(function () {
  var $ = function (s, r) { return (r || document).querySelector(s); }, $$ = function (s, r) { return [].slice.call((r || document).querySelectorAll(s)); };
  // Καρτέλες (θυμούνται τη θέση στο #hash)
  var show = function (k) {
    if (k === 'sync-diag') { k = 'diag'; }
    if (!$('[data-s1pane="' + k + '"]')) { k = 'jobs'; }
    $$('[data-s1tab]').forEach(function (b) { b.classList.toggle('on', b.dataset.s1tab === k); });
    $$('[data-s1pane]').forEach(function (p) { p.hidden = p.dataset.s1pane !== k; });
    history.replaceState(null, '', '#' + k);
  };
  $$('[data-s1tab]').forEach(function (b) { b.addEventListener('click', function () { show(b.dataset.s1tab); }); });
  show((location.hash || '#jobs').slice(1));

  // Φίλτρα + αναζήτηση
  var state = { jobs: { f: 'all', q: '' }, log: { f: 'all', q: '', svc: '' } };
  var apply = function (k) {
    var s = state[k], pane = $('[data-s1pane="' + k + '"]'), n = 0;
    $$('tbody tr', pane).forEach(function (tr) {
      var ok = (s.f === 'all' || (s.f === 'slow' ? +tr.dataset.ms > 5000 : tr.dataset.f === s.f)) && (!s.q || tr.dataset.q.indexOf(s.q) >= 0) && (!s.svc || tr.dataset.svc === s.svc);
      tr.hidden = !ok; if (ok) { n++; }
    });
    var em = $('[data-s1-empty="' + k + '"]'); if (em && $$('tbody tr', pane).length) { em.hidden = n > 0; }
  };
  var setF = function (k, f) { state[k].f = f; $$('[data-s1-filter="' + k + '"] button').forEach(function (b) { b.classList.toggle('on', b.dataset.f === f); }); apply(k); };
  $$('[data-s1-filter]').forEach(function (g) { g.addEventListener('click', function (e) { var b = e.target.closest('button[data-f]'); if (b) { setF(g.dataset.s1Filter, b.dataset.f); } }); });
  $$('[data-s1-q]').forEach(function (i) { i.addEventListener('input', function () { state[i.dataset.s1Q].q = i.value.trim().toLowerCase(); apply(i.dataset.s1Q); }); });
  var svcSel = $('[data-s1-svc-sel]');
  if (svcSel) { svcSel.addEventListener('change', function () { state.log.svc = svcSel.value; apply('log'); }); }
  // Μετάβαση από KPI / υπηρεσίες / ειδοποίηση με φίλτρο
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-s1-go]'); if (!a) { return; }
    e.preventDefault(); show(a.dataset.s1Go);
    if (a.dataset.s1F) { setF(a.dataset.s1Go, a.dataset.s1F); }
    if (a.dataset.s1Svc !== undefined && svcSel) { svcSel.value = a.dataset.s1Svc; state.log.svc = a.dataset.s1Svc; setF('log', 'all'); }
    $('.s1-main').scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  // Ένα ανοιχτό μενού «Επίλυση» τη φορά
  document.addEventListener('click', function (e) { $$('details.s1-fix[open]').forEach(function (d) { if (!d.contains(e.target)) { d.open = false; } }); });

  // Προβολή κλήσης: αίτημα / απάντηση, αντιγραφή, ↑ ↓ για τις διπλανές
  var dlg = $('[data-s1-dlg]'), cur = null, data = {};
  var pretty = function (s) { if (!s) { return '—'; } try { return JSON.stringify(JSON.parse(s), null, 2); } catch (x) { return s; } };
  var open = function (tr) {
    if (!tr) { return; }
    $$('#logTable tr.sel').forEach(function (x) { x.classList.remove('sel'); }); tr.classList.add('sel'); cur = tr;
    $('[data-dl-svc]', dlg).textContent = tr.dataset.svc; $('[data-dl-when]', dlg).textContent = tr.cells[0].title + ' · ' + tr.cells[3].textContent.trim();
    $('[data-dl-badge]', dlg).innerHTML = tr.dataset.f === 'ok' ? '<span class="badge ok">OK</span>' : '<span class="badge bad">Σφάλμα</span>';
    $('[data-dl-req]', dlg).textContent = $('[data-dl-res]', dlg).textContent = 'Φόρτωση…'; $('[data-dl-err]', dlg).hidden = true;
    if (!dlg.open) { dlg.showModal(); }
    fetch('/soft1/log/' + tr.dataset.log, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' } }).then(function (r) { return r.json(); }).then(function (j) {
      if (cur !== tr) { return; }
      data = { req: pretty(j.request), res: pretty(j.response) };
      $('[data-dl-req]', dlg).textContent = data.req; $('[data-dl-res]', dlg).textContent = data.res;
      var er = $('[data-dl-err]', dlg); er.hidden = !j.error; er.textContent = j.error || '';
    });
  };
  var step = function (d) {
    if (!cur) { return; }
    var rows = $$('#logTable tbody tr').filter(function (r) { return !r.hidden; }), i = rows.indexOf(cur) + d;
    if (rows[i]) { open(rows[i]); rows[i].scrollIntoView({ block: 'nearest' }); }
  };
  $('#logTable').addEventListener('click', function (e) { open(e.target.closest('[data-log]')); });
  dlg.addEventListener('click', function (e) {
    if (e.target === dlg || e.target.closest('[data-dl-close]')) { dlg.close(); }
    if (e.target.closest('[data-dl-prev]')) { step(-1); }
    if (e.target.closest('[data-dl-next]')) { step(1); }
    var c = e.target.closest('[data-dl-copy]');
    if (c && navigator.clipboard) { navigator.clipboard.writeText(data[c.dataset.dlCopy] || ''); var t = c.lastChild.textContent; c.lastChild.textContent = ' ✓ Αντιγράφηκε'; setTimeout(function () { c.lastChild.textContent = t; }, 1400); }
  });
  dlg.addEventListener('keydown', function (e) { if (e.key === 'ArrowDown') { e.preventDefault(); step(1); } if (e.key === 'ArrowUp') { e.preventDefault(); step(-1); } });
})();
</script>
