<?php
$st = ['done' => ['ok', 'Ολοκληρώθηκε'], 'failed' => ['bad', 'Απέτυχε'], 'uncertain' => ['warn', 'Προς έλεγχο'], 'sending' => ['info', 'Αποστολή…'], 'cancelled' => ['', 'Ακυρώθηκε'], 'pending' => ['info', 'Σε αναμονή']];
$open = array_filter($jobs, static fn($j) => in_array($j['status'], ['failed', 'uncertain'], true));
?>
<div class="topbar"><div><h1>SoftOne</h1><div class="sub"><?= $mode === 'live' ? 'Live σύνδεση' : 'Δοκιμαστικά δεδομένα' ?> · τελευταίος συγχρονισμός <?= e(ago($lastSync)) ?></div></div><div class="grow"></div>
  <?php if (can('settings.manage')): ?><a class="btn" href="/settings"><?= icon('settings', 16) ?> Ρυθμίσεις</a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <?php if ($open): ?>
    <div class="flash warning"><?= icon('alert', 17) ?><span><b><?= count($open) ?> κινήσεις θέλουν έλεγχο.</b> «Προς έλεγχο» σημαίνει ότι το SoftOne δεν απάντησε: ελέγξτε αν δημιουργήθηκε το παραστατικό πριν την ξαναστείλετε.</span></div>
  <?php endif; ?>
  <div class="card" style="margin-bottom:16px">
    <div class="card-h">Κινήσεις εκτέλεσης</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>#</th><th>Παραγγελία</th><th>Κατάσταση</th><th class="hide-m">Χρόνος</th><th>Λεπτομέρειες</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($jobs as $j): [$tone, $label] = $st[$j['status']] ?? ['', $j['status']]; $resp = json_decode((string) $j['response'], true) ?: []; ?>
        <tr style="cursor:default">
          <td class="muted num"><?= (int) $j['id'] ?></td>
          <td><b><?= e($j['fincode'] ?: $j['findoc']) ?></b></td>
          <td><span class="badge <?= $tone ?>"><?= e($label) ?></span></td>
          <td class="hide-m muted"><?= e(dt($j['sent_at'] ?: $j['created_at'])) ?></td>
          <td style="max-width:420px"><?= $j['status'] === 'done' ? e($resp['fincode'] ?? $resp['manual'] ?? $resp['id'] ?? '') : '<span style="color:var(--bad)">' . e((string) $j['last_error']) . '</span>' ?></td>
          <td style="white-space:nowrap">
            <?php if (in_array($j['status'], ['failed', 'uncertain'], true) && can('execute.run')): ?>
              <form method="post" action="/soft1/jobs/<?= (int) $j['id'] ?>" style="display:inline-flex;gap:6px" onsubmit="return this.elements.do.value!=='resend'||confirm('Βεβαιωθήκατε στο SoftOne ότι ΔΕΝ δημιουργήθηκε παραστατικό; Αλλιώς θα γίνει διπλό.')">
                <?= csrf_field() ?><input type="hidden" name="do" value="">
                <input class="input" name="doc" placeholder="Αρ. παραστατικού" style="width:150px;height:32px">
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
    <div class="card-h">Log κλήσεων <span class="muted" style="font-weight:500">κλικ για αίτημα/απάντηση</span></div>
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
