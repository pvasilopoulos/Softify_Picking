<?php
/**
 * Αποστολές: κατάσταση των voucher από τους μεταφορείς.
 * @var string $tab @var array $f @var list<array> $rows @var array $kpi @var list<string> $carriers @var array $cfg @var ?array $last
 */
use App\Carriers\Carriers;
use App\Controllers\ShipmentsController;
use App\Services\Tracking;

$qs = static fn(array $over = []) => '/shipments?' . http_build_query(array_filter($over + ['tab' => $tab] + $f, static fn($v) => $v !== null && $v !== ''));
$prices = can('prices.view');
$stuck = date('Y-m-d H:i:s', time() - $cfg['stuck_days'] * 86400);
?>
<div class="topbar">
  <div><h1>Αποστολές</h1><div class="sub">Κατάσταση από τους μεταφορείς · τελευταίες <?= (int) $cfg['days'] ?> ημέρες<?php if ($last): ?> · αυτόματος έλεγχος <?= e(ago((string) $last['at'])) ?><?php endif; ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="<?= e(str_replace('/shipments?', '/shipments/export?', $qs())) ?>"><?= icon('download', 16) ?><span class="hide-m"> CSV</span></a>
  <form method="post" action="/shipments/refresh?tab=<?= e($tab) ?>"><?= csrf_field() ?><button class="btn primary" title="Ρωτά τους μεταφορείς για όσες δεν έχουν τελική κατάσταση"><?= icon('sync', 16) ?><span class="hide-m"> Ανανέωση τώρα</span></button></form>
</div>
<div class="content sh">
  <?= partial('partials/flashes') ?>
  <div class="kpis kpis-ic">
    <a class="kpi <?= $kpi['problems'] ? 'bad' : '' ?>" href="/shipments?tab=problems"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Θέλουν ενέργεια</small><b class="num"><?= (int) $kpi['problems'] ?></b><small class="al-kpi-sub">ανεπιτυχείς, επιστροφές, χωρίς κίνηση <?= (int) $cfg['stuck_days'] ?>+ ημ.</small></div></a>
    <a class="kpi" href="/shipments?tab=active"><span class="kpi-ic"><?= icon('truck', 18) ?></span><div><small>Σε μεταφορά</small><b class="num"><?= (int) $kpi['moving'] ?></b><small class="al-kpi-sub">καταχωρήθηκαν ή καθ' οδόν</small></div></a>
    <a class="kpi" href="/shipments?tab=active&amp;status=out"><span class="kpi-ic"><?= icon('play', 18) ?></span><div><small>Σε διανομή</small><b class="num"><?= (int) $kpi['out_today'] ?></b><small class="al-kpi-sub">βγήκαν για παράδοση</small></div></a>
    <a class="kpi" href="/shipments?tab=delivered"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Παραδόθηκαν σήμερα</small><b class="num"><?= (int) $kpi['delivered_today'] ?></b><small class="al-kpi-sub"><?= $kpi['avg_days'] !== null ? 'μέσος χρόνος ' . number_format((float) $kpi['avg_days'], 1, ',', '') . ' ημ.' : 'μέσος χρόνος —' ?></small></div></a>
  </div>

  <section class="card">
    <div class="tabs in-card">
      <?php foreach (ShipmentsController::TABS as $k => $l): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= e('/shipments?' . http_build_query(array_filter(['tab' => $k] + $f))) ?>"><?= e($l) ?><?php if ($k === 'problems' && $kpi['problems']): ?><span class="cnt"><?= (int) $kpi['problems'] ?></span><?php endif; ?></a><?php endforeach; ?>
    </div>
    <form class="toolbar" method="get" action="/shipments">
      <input type="hidden" name="tab" value="<?= e($tab) ?>">
      <label class="search"><?= icon('search', 16) ?><input class="input" name="q" value="<?= e($f['q']) ?>" placeholder="Voucher, παραγγελία, πελάτης, τηλέφωνο"></label>
      <select class="select" name="carrier" onchange="this.form.submit()"><option value="">Όλοι οι μεταφορείς</option><?php foreach ($carriers as $c): ?><option value="<?= e($c) ?>" <?= $f['carrier'] === $c ? 'selected' : '' ?>><?= e(Carriers::name($c)) ?></option><?php endforeach; ?></select>
      <select class="select" name="status" onchange="this.form.submit()"><option value="">Κάθε κατάσταση</option><option value="none" <?= $f['status'] === 'none' ? 'selected' : '' ?>>Χωρίς ενημέρωση</option><?php foreach (Tracking::STATUSES as $k => [$l]): ?><option value="<?= $k ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
      <button class="btn"><?= icon('search', 16) ?> Αναζήτηση</button>
    </form>
    <?php if (!$rows): ?>
      <div class="empty"><?= $tab === 'problems' ? 'Καμία αποστολή δεν θέλει ενέργεια. 👍' : 'Καμία αποστολή με αυτά τα κριτήρια.' ?></div>
    <?php else: ?>
    <div class="tbl-wrap"><table class="tbl compact sh-tbl">
      <thead><tr><th>Voucher</th><th>Παραγγελία · πελάτης</th><th>Μεταφορέας</th><?php if ($prices): ?><th class="r">Αντικ/λή</th><?php endif; ?><th>Κατάσταση</th><th>Τελευταίο γεγονός</th><th class="r">Ημέρες</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
          $url = Carriers::trackingUrl((string) $r['carrier'], (string) $r['number']);
          $days = (int) floor((time() - (strtotime((string) $r['created_at']) ?: time())) / 86400);
          $isStuck = !in_array($r['track_status'], Tracking::FINAL, true) && !in_array($r['track_status'], Tracking::PROBLEM, true) && (($r['track_at'] ?? $r['created_at']) < $stuck);
          $canApi = Tracking::canTrack($r);
      ?>
        <tr data-v="<?= (int) $r['id'] ?>">
          <td class="nowrap"><b class="mono"><?= $url ? '<a href="' . e($url) . '" target="_blank" rel="noopener" title="Σελίδα παρακολούθησης του μεταφορέα">' . e($r['number']) . '</a>' : e($r['number']) ?></b>
            <?php if ($r['source'] === 'test'): ?><span class="badge">test</span><?php elseif ($r['source'] === 'manual'): ?><span class="badge" title="Χειροκίνητο voucher: χωρίς API, η κατάσταση ορίζεται με το χέρι">χειρ.</span><?php endif; ?></td>
          <td><a href="/orders?q=<?= e(rawurlencode((string) $r['fincode'])) ?>"><b><?= e($r['fincode']) ?></b></a> · <?= e($r['customer_name']) ?>
            <div class="muted sh-sub"><?php if ($r['phone']): ?><a href="tel:<?= e(preg_replace('/[^\d+]/', '', (string) $r['phone'])) ?>"><?= icon('phone', 12) ?> <?= e($r['phone']) ?></a> · <?php endif; ?><?= e(trim($r['ship_city'] . ' ' . $r['ship_zip'])) ?></div></td>
          <td class="nowrap"><span class="sh-car" style="--c:<?= e(Carriers::color($r['carrier'])) ?>"></span><?= e(Carriers::name($r['carrier'])) ?></td>
          <?php if ($prices): ?><td class="r num"><?= (float) $r['cod'] > 0 ? money($r['cod']) : '<span class="muted">—</span>' ?></td><?php endif; ?>
          <td class="nowrap" data-st><span class="badge <?= Tracking::tone($r['track_status']) === 'muted' ? '' : Tracking::tone($r['track_status']) ?>"><?= e(Tracking::label($r['track_status'])) ?></span>
            <?php if ($isStuck): ?><span class="badge warn" title="Καμία κίνηση εδώ και <?= (int) $cfg['stuck_days'] ?>+ ημέρες">κόλλησε</span><?php endif; ?>
            <?php if ($r['track_error']): ?><div class="sh-err" title="<?= e($r['track_error']) ?>"><?= icon('alert', 12) ?> σφάλμα ελέγχου</div><?php endif; ?></td>
          <td data-tx><span><?= e($r['track_text'] ?? '') ?: '<span class="muted">' . ($canApi ? 'δεν ελέγχθηκε ακόμη' : 'χωρίς API — σημειώστε χειροκίνητα') . '</span>' ?></span>
            <?php if ($r['track_at']): ?><div class="muted sh-sub"><?= e(dt($r['track_at'], 'd/m H:i')) ?></div><?php endif; ?>
            <?php if ($r['track_note']): ?><div class="sh-note"><?= icon('check', 12) ?> <?= e($r['track_note']) ?></div><?php endif; ?></td>
          <td class="r num"><?= $r['delivered_at'] ? '<span title="Παραδόθηκε ' . e(dt($r['delivered_at'], 'd/m H:i')) . '">' . max(0, (int) floor(((strtotime((string) $r['delivered_at']) ?: 0) - (strtotime((string) $r['created_at']) ?: 0)) / 86400)) . '</span>' : $days ?></td>
          <td class="nowrap r">
            <?php if ($canApi): ?><button type="button" class="btn sm ghost" data-sh-hist title="Ιστορικό από τον μεταφορέα (και ανανέωση)"><?= icon('activity', 15) ?></button><?php endif; ?>
            <button type="button" class="btn sm ghost" data-sh-manual title="Χειροκίνητη κατάσταση"><?= icon('edit', 15) ?></button>
            <?php if ($tab === 'problems'): ?><button type="button" class="btn sm" data-sh-ack title="Τακτοποιήθηκε: φεύγει από τη λίστα μέχρι να αλλάξει ξανά κατάσταση"><?= icon('check', 15) ?><span class="hide-m"> Τακτοποιήθηκε</span></button><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </section>
</div>

<dialog class="modal sh-dlg" id="shDlg">
  <form method="dialog" class="sh-dlg-b">
    <div class="sh-dlg-h"><b data-dlg-title></b><button class="btn sm ghost" value="x" aria-label="Κλείσιμο">✕</button></div>
    <div data-dlg-body></div>
  </form>
</dialog>
<script>
(function () {
  var csrf = document.querySelector('meta[name=csrf]').content, dlg = document.getElementById('shDlg');
  var STATUSES = <?= json_encode(array_intersect_key(array_map(static fn($s) => $s[0], Tracking::STATUSES), array_flip(Tracking::MANUAL)), JSON_UNESCAPED_UNICODE) ?>;
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function post(url, data) {
    var b = new URLSearchParams(data || {});
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: b.toString() })
      .then(function (r) { return r.json(); });
  }
  function open(title, html) { dlg.querySelector('[data-dlg-title]').textContent = title; dlg.querySelector('[data-dlg-body]').innerHTML = html; dlg.showModal(); }
  document.addEventListener('click', function (e) {
    var tr = e.target.closest('tr[data-v]'); if (!tr) { return; }
    var id = tr.dataset.v, num = tr.querySelector('.mono').textContent.trim();
    if (e.target.closest('[data-sh-hist]')) {
      open('Voucher ' + num, '<div class="muted">Ερώτηση στον μεταφορέα…</div>');
      post('/shipments/' + id + '/track').then(function (r) {
        if (!r.ok) { dlg.querySelector('[data-dlg-body]').innerHTML = '<div class="flash error">' + esc(r.error) + '</div>'; return; }
        tr.querySelector('[data-st]').innerHTML = '<span class="badge ' + (r.tone === 'muted' ? '' : r.tone) + '">' + esc(r.label) + '</span>';
        tr.querySelector('[data-tx]').innerHTML = '<span>' + esc(r.text) + '</span>' + (r.at ? '<div class="muted sh-sub">' + esc(r.at) + '</div>' : '');
        dlg.querySelector('[data-dlg-body]').innerHTML = '<p><span class="badge ' + (r.tone === 'muted' ? '' : r.tone) + '">' + esc(r.label) + '</span></p>'
          + (r.events.length ? '<ol class="sh-ev">' + r.events.map(function (ev) { return '<li><time>' + esc(ev.at) + '</time><span>' + esc(ev.text) + (ev.place ? ' <small class="muted">· ' + esc(ev.place) + '</small>' : '') + '</span></li>'; }).join('') + '</ol>' : '<div class="muted">Ο μεταφορέας δεν έδωσε αναλυτικό ιστορικό.</div>');
      }).catch(function () { dlg.querySelector('[data-dlg-body]').innerHTML = '<div class="flash error">Αποτυχία σύνδεσης.</div>'; });
    } else if (e.target.closest('[data-sh-manual]')) {
      open('Κατάσταση · ' + num, '<label class="f"><span>Νέα κατάσταση</span><select class="select" data-m-st>' + Object.keys(STATUSES).map(function (k) { return '<option value="' + k + '">' + esc(STATUSES[k]) + '</option>'; }).join('') + '</select></label>'
        + '<label class="f"><span>Σημείωση (προαιρετικά)</span><input class="input" data-m-note maxlength="200" placeholder="π.χ. επιβεβαίωσε τηλεφωνικά ο πελάτης"></label>'
        + '<div class="sh-dlg-f"><button type="button" class="btn primary" data-m-save>Αποθήκευση</button></div>');
    } else if (e.target.closest('[data-sh-ack]')) {
      var note = prompt('Τι έγινε; (π.χ. «νέα επίδοση αύριο», «ο πελάτης θα παραλάβει από το κατάστημα»)', '');
      if (note === null) { return; }
      post('/shipments/' + id + '/ack', { note: note }).then(function (r) { if (r.ok) { tr.remove(); } });
    }
  });
  // Αποθήκευση χειροκίνητης κατάστασης: το id του τελευταίου ανοιγμένου
  var lastId = null;
  document.addEventListener('click', function (e) { var tr = e.target.closest('tr[data-v]'); if (tr && e.target.closest('[data-sh-manual]')) { lastId = tr.dataset.v; } }, true);
  dlg.addEventListener('click', function (e) {
    if (!e.target.closest('[data-m-save]') || !lastId) { return; }
    post('/shipments/' + lastId + '/manual', { status: dlg.querySelector('[data-m-st]').value, note: dlg.querySelector('[data-m-note]').value })
      .then(function (r) { if (r.ok) { location.reload(); } else { alert(r.error); } });
  });
})();
</script>
