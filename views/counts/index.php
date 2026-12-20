<?php
/**
 * Απογραφή κατά τμήματα.
 * @var string $tab @var array $cfg @var int $auto @var int $days @var array $tasks @var array $today @var ?array $stats @var array $rows @var array $fix
 */
use App\Services\CycleCount;
use App\Services\StockFix;

$q = static fn($v) => StockFix::q((float) $v);
$manage = can('counts.manage');
$zones = [];
foreach ($tasks as $t) {
    $zones[$t['zone'] ?: '—'][] = $t;
}
// Είδη χωρίς θέση στο τέλος της διαδρομής
if (isset($zones['—'])) {
    $nb = $zones['—'];
    unset($zones['—']);
    $zones['—'] = $nb;
}
?>
<div class="topbar"><div><h1>Απογραφή</h1>
    <div class="sub">Λίγα είδη κάθε ημέρα, ανά ζώνη · η διαφορά γίνεται διόρθωση αποθέματος <?= $fix['mode'] === 'auto' ? 'αυτόματα' : 'με έγκριση' ?> στο SoftOne</div></div>
  <?php if ($manage): ?><nav class="tabs" style="margin:0"><a class="<?= $tab === 'today' ? 'on' : '' ?>" href="/counts"><?= icon('scan', 16) ?> Σήμερα</a><a class="<?= $tab === 'history' ? 'on' : '' ?>" href="/counts?tab=history"><?= icon('activity', 16) ?> Ιστορικό<span class="t-hide"> &amp; ακρίβεια</span></a></nav><?php endif; ?>
</div>
<div class="content">
<?php if ($tab === 'today'): ?>
  <?php if ($auto): ?><div class="flash info">Δημιουργήθηκε η λίστα της ημέρας: <?= $auto ?> είδη.</div><?php endif; ?>
  <div class="t-only t-sum"><span><b data-cc-left><?= count($tasks) ?></b> προς μέτρηση</span><span><b data-cc-done><?= $today['counted'] ?></b> μετρήθηκαν</span><?php if ($today['accuracy'] !== null): ?><span>ακρίβεια <b><?= $today['accuracy'] ?>%</b></span><?php endif; ?></div>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('scan', 18) ?></span><div><small>Προς μέτρηση</small><b class="num" data-cc-left><?= count($tasks) ?></b><small class="al-kpi-sub"><?= count($zones) ?> ζώνες</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Μετρήθηκαν σήμερα</small><b class="num" data-cc-done><?= $today['counted'] ?></b><small class="al-kpi-sub"><?= $today['exact'] ?> σωστά · <?= $today['diff'] ?> με διαφορά</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Ακρίβεια σήμερα</small><b class="num"><?= $today['accuracy'] === null ? '—' : $today['accuracy'] . '%' ?></b></div></div>
  </div>

  <?php if ($tasks): ?>
  <div class="card cc-scan">
    <label class="scan-in"><?= icon('scan', 22) ?><input id="ccScan" autocomplete="off" inputmode="none" placeholder="Σκανάρετε κάθε τεμάχιο (ή γράψτε SKU + Enter) — μετρά στο είδος του" autofocus><span class="pk-scan-state" data-cc-state>έτοιμο</span></label>
    <small class="muted t-hide">Κάθε σάρωση προσθέτει 1 στο είδος. Μπορείτε και να γράψετε την ποσότητα. Τα μαζεμένα σε τελάρα (όχι ακόμη εκτελεσμένα) <b>δεν</b> τα μετράτε· προστίθενται αυτόματα.<?= $cfg['blind'] ? ' Το απόθεμα του συστήματος δεν εμφανίζεται, για αμερόληπτη μέτρηση.' : '' ?></small>
  </div>
  <?php foreach ($zones as $z => $list): ?>
  <section class="card cc-zone">
    <div class="card-h"><?= icon('pin', 16) ?> <?= $z === '—' ? 'Χωρίς θέση' : 'Ζώνη <b class="mono">' . e($z) . '</b>' ?> <span class="muted" style="font-weight:500">· <?= count($list) ?> είδη</span>
      <?php if ($manage): ?><div class="grow"></div><form method="post" action="/counts/clear" onsubmit="return confirm('Αφαίρεση των ειδών της ζώνης <?= e($z) ?> από τη λίστα;')"><?= csrf_field() ?><input type="hidden" name="zone" value="<?= e($z === '—' ? '' : $z) ?>"><button class="btn ghost sm" title="Αφαίρεση της ζώνης από τη λίστα"><?= icon('trash', 14) ?></button></form><?php endif; ?></div>
    <div class="cc-list">
    <?php foreach ($list as $t): ?>
      <div class="cc-row" data-cc="<?= (int) $t['id'] ?>" data-codes="<?= e(implode('|', array_filter([(string) $t['barcode'], (string) $t['item_code']]))) ?>">
        <span class="rbin mono cc-bin"><?= e(CycleCount::firstBin($t['bin']) ?: '—') ?><?= substr_count((string) $t['bin'], '/') ? '<small>+' . substr_count((string) $t['bin'], '/') . '</small>' : '' ?></span>
        <div class="cc-info"><b><?= e($t['item_name'] ?: $t['item_code']) ?></b>
          <small><?= e(trim($t['color'] . ' · ' . $t['size'], ' ·')) ?> · <span class="mono"><?= e($t['item_code']) ?></span><?= $t['barcode'] ? ' · <span class="mono">' . e($t['barcode']) . '</span>' : '' ?></small>
          <small><span class="badge <?= $t['reason'] === 'issue' || $t['reason'] === 'short' ? 'warn' : '' ?>"><?= e(CycleCount::REASONS[$t['reason']] ?? $t['reason']) ?></span>
            <?= (float) $t['in_totes_now'] > 0 ? '<span class="badge info">+' . $q($t['in_totes_now']) . ' σε τελάρα</span>' : '' ?>
            <?= !$cfg['blind'] && $t['stock_qty'] !== null ? '<span class="muted">σύστημα ' . $q($t['stock_qty']) . '</span>' : '' ?></small></div>
        <div class="cc-act">
          <div class="cc-qty"><button type="button" class="btn sm" data-cc-minus aria-label="−1">−</button><input class="input num" data-cc-in inputmode="decimal" placeholder="0" aria-label="Τεμάχια στο ράφι"><button type="button" class="btn sm" data-cc-plus aria-label="+1">+</button></div>
          <button type="button" class="btn primary sm" data-cc-ok>✓ Καταχώριση</button>
          <button type="button" class="btn ghost sm" data-cc-skip title="Παράλειψη (π.χ. δεν βρέθηκε η θέση)">Παράλειψη</button>
        </div>
        <div class="cc-res" data-cc-res hidden></div>
      </div>
    <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
  <?php else: ?>
    <div class="card"><div class="empty">Δεν υπάρχουν είδη για μέτρηση σήμερα.<?= $manage ? ' Δημιουργήστε λίστα ή προσθέστε ζώνη παρακάτω.' : '' ?></div></div>
  <?php endif; ?>

  <?php if ($manage): ?>
  <div class="ai-two">
    <section class="card">
      <div class="card-h"><?= icon('plus', 16) ?> Προσθήκη στη λίστα</div>
      <div class="ai-pad cc-forms">
        <form method="post" action="/counts/generate" class="cc-inline"><?= csrf_field() ?>
          <label class="f"><span>Τα πιο σημαντικά είδη</span><input class="input num" type="number" name="n" min="1" max="500" value="<?= (int) $cfg['per_day'] ?>"></label>
          <button class="btn"><?= icon('sparkles', 15) ?> Πρόταση λίστας</button></form>
        <small class="muted">Προτεραιότητα: ανοιχτές αποκλίσεις → ελλείψεις στο picking (30 ημ.) → μεγάλη κίνηση → όσα δεν μετρήθηκαν για <?= (int) $cfg['interval'] ?> ημέρες.</small>
        <form method="post" action="/counts/add" class="cc-inline"><?= csrf_field() ?>
          <label class="f grow"><span>Είδος, ζώνη ή θέση</span><input class="input" name="q" placeholder="SKU / barcode, ή ζώνη π.χ. D3, ή θέση π.χ. D3A"></label>
          <button class="btn"><?= icon('plus', 15) ?> Προσθήκη</button></form>
        <?php if ($tasks): ?><form method="post" action="/counts/clear" onsubmit="return confirm('Αφαίρεση όλων των ειδών που δεν μετρήθηκαν από τη λίστα;')"><?= csrf_field() ?><button class="btn ghost sm"><?= icon('trash', 14) ?> Άδειασμα λίστας</button></form><?php endif; ?>
      </div>
    </section>
    <section class="card t-hide">
      <div class="card-h"><?= icon('settings', 16) ?> Ρυθμίσεις απογραφής</div>
      <form method="post" action="/counts/settings" class="ai-pad cc-forms"><?= csrf_field() ?>
        <div class="cc-inline">
          <label class="f"><span>Είδη ανά ημέρα</span><input class="input num" type="number" name="cc_per_day" min="1" max="500" value="<?= (int) $cfg['per_day'] ?>"></label>
          <label class="f"><span>Επανάληψη κάθε (ημέρες)</span><input class="input num" type="number" name="cc_interval" min="7" max="730" value="<?= (int) $cfg['interval'] ?>"></label>
        </div>
        <label class="f"><span>Μόνο αυτές οι ζώνες (κενό = όλες)</span><input class="input" name="cc_zones" value="<?= e(implode(', ', $cfg['zones'])) ?>" placeholder="π.χ. D1, D2, D3"></label>
        <label class="f toggle"><input type="checkbox" name="cc_auto" value="1" <?= $cfg['auto'] ? 'checked' : '' ?>><span><b>Αυτόματη λίστα κάθε ημέρα</b><small>Δημιουργείται με το πρώτο άνοιγμα της σελίδας της ημέρας.</small></span></label>
        <label class="f toggle"><input type="checkbox" name="cc_blind" value="1" <?= $cfg['blind'] ? 'checked' : '' ?>><span><b>Τυφλή μέτρηση</b><small>Ο χρήστης δεν βλέπει το απόθεμα του συστήματος.</small></span></label>
        <div><button class="btn primary">Αποθήκευση</button></div>
      </form>
    </section>
  </div>
  <?php endif; ?>

  <div id="ccFlash" class="pk-flash err" hidden role="alert"></div>
  <script>
  (function () {
    'use strict';
    var TERM = document.documentElement.classList.contains('term');
    var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
    var scan = document.getElementById('ccScan'), state = document.querySelector('[data-cc-state]');
    function rows() { return Array.prototype.slice.call(document.querySelectorAll('.cc-row:not(.done)')); }
    function val(r) { var v = parseFloat(String(r.querySelector('[data-cc-in]').value || '0').replace(',', '.')); return isNaN(v) ? 0 : v; }
    function set(r, v) { r.querySelector('[data-cc-in]').value = Math.max(0, v); }
    function st(t, c) { if (state) { state.textContent = t; state.className = 'pk-scan-state ' + (c || ''); } }
    function beep(ok) { try { var a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(), g = a.createGain(); o.connect(g); g.connect(a.destination); o.frequency.value = ok ? 880 : 220; g.gain.value = .07; o.start(); o.stop(a.currentTime + (ok ? .08 : .3)); } catch (e) {} }
    function focus(r, quiet) { document.querySelectorAll('.cc-row.on').forEach(function (x) { x.classList.remove('on'); }); r.classList.add('on'); if (!quiet) { r.scrollIntoView({ block: TERM ? 'center' : 'nearest' }); } }
    function next(r) { var all = rows(); return all.filter(function (x) { return r.compareDocumentPosition(x) & Node.DOCUMENT_POSITION_FOLLOWING; })[0] || all[0]; }
    function flash(big, small) {
      var el = document.getElementById('ccFlash'); if (!TERM || !el) { return; }
      el.innerHTML = '<span class="pf-ic">✕</span><small>Δεν είναι στη λίστα</small><b></b><span class="pf-sub"></span>';
      el.querySelector('b').textContent = big; el.querySelector('.pf-sub').textContent = small || '';
      el.hidden = false; clearTimeout(flash.t); flash.t = setTimeout(function () { el.hidden = true; }, 1700);
    }
    var fl = document.getElementById('ccFlash'); if (fl) { fl.addEventListener('click', function () { fl.hidden = true; if (scan) { scan.focus(); } }); }
    function bump(sel, d) { document.querySelectorAll(sel).forEach(function (n) { n.textContent = Math.max(0, (parseInt(n.textContent, 10) || 0) + d); }); }
    function post(url, data) {
      var b = new URLSearchParams(data || {}); b.append('_csrf', csrf);
      return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch' }, body: b }).then(function (r) { return r.json(); });
    }
    function done(r, ok, msg, cls) {
      var res = r.querySelector('[data-cc-res]'); res.hidden = false; res.className = 'cc-res ' + (cls || ''); res.textContent = msg;
      if (ok) { r.classList.remove('on'); r.classList.add('done'); bump('[data-cc-left]', -1); var nx = next(r); if (nx) { focus(nx, !TERM); } }
    }
    if (scan) {
      scan.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') { return; }
        e.preventDefault(); var c = scan.value.trim(); scan.value = ''; if (!c) { return; }
        var r = rows().filter(function (x) { return x.dataset.codes.split('|').indexOf(c) >= 0; })[0];
        if (!r) { beep(false); st('✕ ' + c + ' δεν είναι στη λίστα', 'err'); flash(c, 'Σαρώστε είδος της λίστας ή γράψτε την ποσότητα με το χέρι.'); return; }
        set(r, val(r) + 1); focus(r); beep(true); st('✓ ' + val(r) + ' τεμ.', 'ok');
      });
    }
    document.addEventListener('click', function (e) {
      var r = e.target.closest('.cc-row'); if (!r || r.classList.contains('done')) { return; }
      if (e.target.closest('[data-cc-plus]')) { set(r, val(r) + 1); focus(r); }
      else if (e.target.closest('[data-cc-minus]')) { set(r, val(r) - 1); focus(r); }
      else if (e.target.closest('[data-cc-ok]')) {
        var raw = r.querySelector('[data-cc-in]').value.trim();
        if (raw === '' && !confirm('Δεν γράψατε ποσότητα. Καταχώριση με 0 τεμάχια στο ράφι;')) { return; }
        var b = e.target.closest('[data-cc-ok]'); b.disabled = true;
        post('/counts/' + r.dataset.cc, { shelf: raw === '' ? '0' : raw }).then(function (x) {
          b.disabled = false;
          if (x.ok) { done(r, true, x.message, x.status === 'done' ? 'ok' : 'warn'); beep(x.status === 'done'); bump('[data-cc-done]', 1); }
          else { done(r, false, x.message, 'err'); beep(false); }
          if (scan) { scan.focus(); }
        }).catch(function () { b.disabled = false; done(r, false, 'Χωρίς σύνδεση — δοκιμάστε ξανά.', 'err'); });
      } else if (e.target.closest('[data-cc-skip]')) {
        var why = prompt('Γιατί παραλείπεται; (προαιρετικό)', ''); if (why === null) { return; }
        post('/counts/' + r.dataset.cc + '/skip', { why: why }).then(function () { done(r, true, 'Παραλείφθηκε', ''); });
      } else { focus(r); }
    });
    // Το πεδίο σάρωσης κρατά το focus, εκτός αν ο χρήστης γράφει σε ποσότητα
    document.addEventListener('keydown', function (e) { if (scan && document.activeElement === document.body && e.key.length === 1) { scan.focus(); } });
    // Τερματικό: το πρώτο είδος ανοιχτό από την αρχή
    if (TERM && !document.querySelector('.cc-row.on') && rows()[0]) { focus(rows()[0], true); }
  })();
  </script>

<?php else: $S = $stats; ?>
  <div class="ai-days"><?php foreach ([7, 30, 90] as $d): ?><a class="pchip <?= $days === $d ? 'on' : '' ?>" href="/counts?tab=history&days=<?= $d ?>"><?= $d ?> ημέρες</a><?php endforeach; ?></div>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('scan', 18) ?></span><div><small>Είδη μετρήθηκαν</small><b class="num"><?= $S['counted'] ?></b><small class="al-kpi-sub"><?= $S['skipped'] ?> παραλείφθηκαν · <?= $S['open'] ?> στη λίστα</small></div></div>
    <div class="kpi <?= $S['accuracy'] !== null && $S['accuracy'] < 95 ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Ακρίβεια αποθέματος</small><b class="num"><?= $S['accuracy'] === null ? '—' : $S['accuracy'] . '%' ?></b><small class="al-kpi-sub"><?= $S['exact'] ?> σωστά · <?= $S['diff'] ?> με διαφορά</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Διαφορές (τεμάχια)</small><b class="num">+<?= $q($S['plus']) ?> / −<?= $q($S['minus']) ?></b></div></div>
  </div>
  <div class="ai-two">
    <section class="card">
      <div class="card-h"><?= icon('pin', 16) ?> Ακρίβεια ανά ζώνη</div>
      <?php if (!$S['zones']): ?><div class="empty sm">Καμία μέτρηση.</div><?php else: ?>
      <table class="tbl compact"><thead><tr><th>Ζώνη</th><th class="r">Μετρήθηκαν</th><th class="r">Σωστά</th><th class="r">Ακρίβεια</th><th class="r">|Διαφορά|</th></tr></thead><tbody>
      <?php foreach ($S['zones'] as $z): ?><tr><td class="mono"><b><?= e($z['zone']) ?></b></td><td class="r num"><?= $z['counted'] ?></td><td class="r num"><?= $z['exact'] ?></td>
        <td class="r num <?= $z['accuracy'] !== null && $z['accuracy'] < 95 ? 'bad-t' : '' ?>"><?= $z['accuracy'] === null ? '—' : $z['accuracy'] . '%' ?></td><td class="r num"><?= $q($z['abs']) ?></td></tr><?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </section>
    <section class="card"><div class="card-h"><?= icon('info', 16) ?> Πώς διαβάζεται</div>
      <div class="ai-pad muted" style="font-size:13px;line-height:1.55">
        <p><b>Ακρίβεια</b> = ποσοστό ειδών όπου η μέτρηση (ράφι + τελάρα) ήταν ίδια με το απόθεμα του SoftOne.</p>
        <p>Οι διαφορές γίνονται διορθώσεις αποθέματος· όσες περιμένουν έγκριση φαίνονται στις <a href="/issues">Ελλείψεις</a>.</p>
        <p>Ζώνες με χαμηλή ακρίβεια αξίζει να μετρηθούν ολόκληρες: γράψτε τη ζώνη στο «Προσθήκη στη λίστα».</p></div></section>
  </div>
  <section class="card">
    <div class="card-h"><?= icon('activity', 16) ?> Μετρήσεις <span class="muted" style="font-weight:500">· <?= count($rows) ?></span></div>
    <?php if (!$rows): ?><div class="empty">Καμία μέτρηση στο διάστημα.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl compact">
      <thead><tr><th>Ώρα</th><th>Χρήστης</th><th>Ζώνη / θέση</th><th>Είδος</th><th class="r">Ράφι</th><th class="r">Τελάρα</th><th class="r">Σύστημα</th><th class="r">Διαφορά</th><th>Αποτέλεσμα</th></tr></thead>
      <tbody><?php foreach ($rows as $r): $st = CycleCount::STATUS[$r['status']] ?? [$r['status'], '']; ?>
        <tr><td class="nowrap num"><?= e(dt($r['done_at'], 'd/m H:i')) ?></td><td class="nowrap"><?= e((string) $r['user_name']) ?></td>
          <td class="mono nowrap"><?= e(($r['zone'] ?: '—') . ' · ' . CycleCount::firstBin($r['bin'])) ?></td>
          <td><?= e($r['item_name'] ?: $r['item_code']) ?> <small class="muted"><?= e(trim($r['color'] . ' · ' . $r['size'], ' ·')) ?> · <?= e($r['item_code']) ?></small></td>
          <td class="r num"><?= $r['shelf'] === null ? '—' : $q($r['shelf']) ?></td><td class="r num"><?= (float) $r['in_totes'] > 0 ? $q($r['in_totes']) : '—' ?></td>
          <td class="r num"><?= $r['system_qty'] === null ? '—' : $q($r['system_qty']) ?></td>
          <td class="r num <?= (float) $r['diff'] < 0 ? 'bad-t' : '' ?>"><?= $r['diff'] === null || (float) $r['diff'] == 0.0 ? '—' : ((float) $r['diff'] > 0 ? '+' : '') . $q($r['diff']) ?></td>
          <td class="nowrap"><span class="badge <?= $st[1] ?>"><?= e($st[0]) ?></span><?= $r['fix_doc'] ? ' <small class="mono">' . e($r['fix_doc']) . '</small>' : ($r['status'] === 'diff' && $r['fix_status'] ? ' <small class="muted">' . e(['pending' => 'αναμονή έγκρισης', 'failed' => 'απέτυχε', 'rejected' => 'απορρίφθηκε', 'sending' => 'αποστέλλεται', 'uncertain' => 'αβέβαιο'][$r['fix_status']] ?? $r['fix_status']) . '</small>' : '') ?><?= $r['note'] ? '<small class="muted"> · ' . e($r['note']) . '</small>' : '' ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
  </section>
<?php endif; ?>
</div>
