<?php
/**
 * Ιστορικό παραγγελίας: χρονολόγιο με φίλτρα (κατηγορία, κατάσταση, χρήστης, πεδίο), αναζήτηση, ταξινόμηση, ομάδες ανά ημέρα.
 * @var list<array> $items (Timeline::build) @var string $back @var array $byMl @var string $fincode
 */
use Modules\Orderedit\Edits;
use Modules\Orderedit\Timeline;

$cats = array_count_values(array_column($items, 'cat'));
$edits = array_values(array_filter($items, static fn($i) => $i['kind'] === 'edit'));
$stCount = array_count_values(array_column($edits, 'status'));
$local = count(array_filter($edits, static fn($i) => !empty($i['req']['local_at'])));
$act = count(array_filter($items, static fn($i) => $i['act']));
$users = array_values(array_unique(array_filter(array_column($items, 'user'))));
sort($users);
$fieldsAll = [];
foreach ($edits as $i) {
    foreach ($i['fields'] as $f) {
        $fieldsAll[$f] = ($fieldsAll[$f] ?? 0) + 1;
    }
}
ksort($fieldsAll);
$today = date('Y-m-d');
$yday = date('Y-m-d', strtotime('-1 day'));
$dayLabel = static function (string $d) use ($today, $yday): string {
    $days = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];
    return $d === $today ? 'Σήμερα' : ($d === $yday ? 'Χθες' : $days[(int) date('w', strtotime($d))] . ' ' . date('d/m/Y', strtotime($d)));
};
?>
<section class="card oe-tl" data-oe-tl data-fincode="<?= e($fincode) ?>">
  <div class="card-h oe-tl-h">
    <?= icon('activity', 16) ?> Ιστορικό παραγγελίας <span class="muted" data-tl-count><?= count($items) ?></span>
    <span class="grow"></span>
    <?php if ($items): ?>
      <button type="button" class="btn sm ghost" data-tl-expand title="Ανάπτυξη / σύμπτυξη όλων"><?= icon('columns', 14) ?> <span>Σύμπτυξη</span></button>
      <button type="button" class="btn sm ghost" data-tl-csv title="Εξαγωγή όσων φαίνονται σε CSV"><?= icon('download', 14) ?> CSV</button>
    <?php endif; ?>
  </div>
  <?php if (!$items): ?>
    <div class="oe-tl-empty">
      <span class="oe-tl-empty-ic"><?= icon('clock', 22) ?></span>
      <b>Δεν υπάρχει ιστορικό ακόμη</b>
      <p class="muted">Εδώ θα εμφανίζονται οι αλλαγές από τη φόρμα (με παλιά → νέα τιμή και έγκριση), η εκτέλεση στο SoftOne, τα voucher, οι αλλαγές μεταφορέα και οι αποφάσεις έλλειψης.</p>
    </div>
  <?php else: ?>
    <div class="oe-tl-stats">
      <span class="oe-st"><b><?= count($edits) ?></b> αλλαγές</span>
      <?php if ($n = ($stCount['done'] ?? 0)): ?><span class="oe-st ok"><b><?= $n ?></b> στο SoftOne</span><?php endif; ?>
      <?php if ($n = ($stCount['approval'] ?? 0) + ($stCount['conflict'] ?? 0)): ?><span class="oe-st warn"><b><?= $n ?></b> προς έγκριση</span><?php endif; ?>
      <?php if ($n = ($stCount['failed'] ?? 0) + ($stCount['uncertain'] ?? 0)): ?><span class="oe-st bad"><b><?= $n ?></b> απέτυχαν / προς έλεγχο</span><?php endif; ?>
      <?php if ($local): ?><span class="oe-st info"><b><?= $local ?></b> ισχύουν τοπικά</span><?php endif; ?>
      <span class="oe-st"><b><?= count($items) - count($edits) ?></b> συμβάντα</span>
      <?php if ($items): ?><span class="oe-st muted">από <?= e(dt(end($items)['at'], 'd/m/Y')) ?></span><?php endif; ?>
    </div>

    <div class="oe-tl-bar">
      <div class="oe-tl-cats" role="tablist">
        <button type="button" class="on" data-tl-cat="">Όλα <i><?= count($items) ?></i></button>
        <?php foreach (Timeline::CATS as $k => [$lb, $ic]): if (empty($cats[$k])) { continue; } ?>
          <button type="button" data-tl-cat="<?= $k ?>"><?= icon($ic, 13) ?> <?= e($lb) ?> <i><?= $cats[$k] ?></i></button>
        <?php endforeach; ?>
      </div>
      <div class="oe-tl-tools">
        <label class="oe-tl-q"><?= icon('search', 14) ?><input class="input sm" type="search" data-tl-q placeholder="Αναζήτηση: πεδίο, τιμή, χρήστης, voucher… ( / )"></label>
        <select class="input sm" data-tl-status title="Κατάσταση αλλαγής">
          <option value="">Κάθε κατάσταση</option>
          <?php foreach (Edits::STATUS as $k => [, $lb]): if (empty($stCount[$k])) { continue; } ?><option value="<?= $k ?>"><?= e($lb) ?> (<?= $stCount[$k] ?>)</option><?php endforeach; ?>
          <?php if ($local): ?><option value="@local">Ισχύουν τοπικά (<?= $local ?>)</option><?php endif; ?>
        </select>
        <?php if (count($users) > 1): ?><select class="input sm" data-tl-user title="Χρήστης"><option value="">Όλοι οι χρήστες</option><?php foreach ($users as $u): ?><option><?= e($u) ?></option><?php endforeach; ?></select><?php endif; ?>
        <?php if (count($fieldsAll) > 1): ?><select class="input sm" data-tl-field title="Πεδίο"><option value="">Όλα τα πεδία</option><?php foreach ($fieldsAll as $f => $n): ?><option value="<?= e($f) ?>"><?= e($f) ?> (<?= $n ?>)</option><?php endforeach; ?></select><?php endif; ?>
        <select class="input sm" data-tl-period title="Περίοδος"><option value="">Όλη η περίοδος</option><option value="1">Σήμερα</option><option value="7">7 ημέρες</option><option value="30">30 ημέρες</option></select>
        <select class="input sm" data-tl-sort title="Ταξινόμηση"><option value="desc">Νεότερα πρώτα</option><option value="asc">Παλαιότερα πρώτα</option><option value="cat">Ανά κατηγορία</option></select>
        <label class="oe-tl-act"><input type="checkbox" data-tl-act> Θέλουν ενέργεια<?= $act ? ' <i>' . $act . '</i>' : '' ?></label>
        <button type="button" class="btn sm ghost" data-tl-reset hidden><?= icon('x', 13) ?> Καθαρισμός</button>
      </div>
    </div>

    <ol class="oe-tl-list" data-tl-list>
      <?php $lastDay = null; foreach ($items as $n => $i):
        $day = substr($i['at'], 0, 10);
        $q = mb_strtolower($i['title'] . ' ' . $i['detail'] . ' ' . $i['user'] . ' ' . (Edits::STATUS[$i['status']][1] ?? '') . ' ' . Timeline::CATS[$i['cat']][0]);
        if ($i['req']) {
            foreach ($i['req']['items'] as $it) {
                $q .= ' ' . mb_strtolower(implode(' ', Edits::describe($it, $byMl)));
            }
            $q .= ' ' . mb_strtolower((string) ($i['req']['error'] ?? '') . ' ' . ($i['req']['decided_name'] ?? '') . ' ' . ($i['req']['decision_note'] ?? ''));
        }
        if ($day !== $lastDay): $lastDay = $day; ?>
        <li class="oe-tl-day" data-day="<?= e($day) ?>"><span><?= e($dayLabel($day)) ?></span></li>
      <?php endif; ?>
        <li class="oe-tl-it k-<?= $i['kind'] ?> c-<?= $i['cat'] ?> tn-<?= e($i['tone'] ?: 'none') ?><?= $i['act'] ? ' act' : '' ?>" data-i="<?= $n ?>" data-at="<?= e($i['at']) ?>" data-cat="<?= $i['cat'] ?>"
            data-status="<?= e($i['status']) ?>" data-local="<?= !empty($i['req']['local_at']) ? 1 : 0 ?>" data-user="<?= e($i['user']) ?>" data-fields="<?= e(implode('|', $i['fields'])) ?>" data-q="<?= e($q) ?>">
          <span class="oe-tl-dot"><?= icon(Timeline::CATS[$i['cat']][1], 13) ?></span>
          <div class="oe-tl-body">
            <div class="oe-tl-row">
              <time title="<?= e(dt($i['at'], 'd/m/Y H:i:s')) ?>"><?= $i['kind'] === 'mile' && strlen($i['at']) <= 10 ? '' : e(substr($i['at'], 11, 5)) ?></time>
              <b class="oe-tl-t"><?= e($i['kind'] === 'edit' ? 'Αλλαγή: ' . $i['title'] : $i['title']) ?></b>
              <?php if ($i['kind'] === 'edit'): [$tone, $lb] = Edits::STATUS[$i['status']] ?? ['', $i['status']]; ?><span class="badge sm <?= $tone ?>"><?= e($lb) ?></span><?php endif; ?>
              <?php if (!empty($i['req']['local_at']) && $i['status'] !== 'local'): ?><span class="badge sm info">ισχύει τοπικά</span><?php endif; ?>
              <?php if ($i['kind'] === 'mile'): ?><span class="badge sm">ορόσημο</span><?php endif; ?>
              <span class="grow"></span>
              <?php if ($i['user']): ?><span class="oe-tl-u"><?= icon('user', 12) ?> <?= e($i['user']) ?></span><?php endif; ?>
              <?php if ($i['req']): ?><button type="button" class="oe-tl-tog" data-tl-tog aria-expanded="<?= $i['act'] || $n < 3 ? 'true' : 'false' ?>" title="Λεπτομέρειες"><?= icon('chevron', 14) ?></button><?php endif; ?>
            </div>
            <?php if ($i['detail'] !== '' && $i['kind'] !== 'edit'): ?><p class="oe-tl-d"><?= e($i['detail']) ?></p><?php endif; ?>
            <?php if ($i['req']): ?>
              <div class="oe-tl-req"<?= $i['act'] || $n < 3 ? '' : ' hidden' ?>><?= partial('@orderedit/_requests', ['rows' => [$i['req']], 'showOrder' => false, 'back' => $back, 'byMl' => $byMl]) ?></div>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ol>
    <p class="oe-tl-none muted" data-tl-none hidden><?= icon('filter', 14) ?> Κανένα αποτέλεσμα με αυτά τα φίλτρα. <button type="button" class="linkish" data-tl-reset>Καθαρισμός φίλτρων</button></p>
  <?php endif; ?>
</section>
<?php if ($items): ?>
<script>
// Ιστορικό: φίλτρα / αναζήτηση / ταξινόμηση / ανάπτυξη / CSV — όλα στη σελίδα· οι επιλογές θυμούνται ανά χρήστη/browser
(function () {
  var root = document.querySelector('[data-oe-tl]'); if (!root) return;
  var list = root.querySelector('[data-tl-list]'), its = [].slice.call(list.querySelectorAll('.oe-tl-it')), days = [].slice.call(list.querySelectorAll('.oe-tl-day'));
  var $ = function (s) { return root.querySelector(s); }, KEY = 'oe.tl.v1';
  var st = { cat: '', q: '', status: '', user: '', field: '', period: '', sort: 'desc', act: false };
  try { var sv = JSON.parse(localStorage.getItem(KEY) || '{}'); ['cat', 'status', 'period', 'sort', 'act'].forEach(function (k) { if (sv[k] != null) st[k] = sv[k]; }); } catch (e) {}
  var ctl = { q: $('[data-tl-q]'), status: $('[data-tl-status]'), user: $('[data-tl-user]'), field: $('[data-tl-field]'), period: $('[data-tl-period]'), sort: $('[data-tl-sort]'), act: $('[data-tl-act]') };
  var setCtl = function () {
    Object.keys(ctl).forEach(function (k) { var c = ctl[k]; if (!c) return; if (k === 'act') { c.checked = !!st.act; } else if ([].some.call(c.options || [], function (o) { return o.value === st[k]; }) || k === 'q') { c.value = st[k]; } else { st[k] = ''; } });
    root.querySelectorAll('[data-tl-cat]').forEach(function (b) { b.classList.toggle('on', b.dataset.tlCat === st.cat); });
  };
  var catOrder = ['edit', 'erp', 'ship', 'pick', 'short', 'other'];
  var apply = function () {
    var q = st.q.trim().toLowerCase(), words = q ? q.split(/\s+/) : [], since = st.period ? new Date(Date.now() - (parseInt(st.period, 10) - (st.period === '1' ? 1 : 0)) * 864e5) : null, shown = 0;
    if (since && st.period === '1') { since.setHours(0, 0, 0, 0); }
    its.forEach(function (li) {
      var d = li.dataset, ok = (!st.cat || d.cat === st.cat)
        && (!st.status || (st.status === '@local' ? d.local === '1' : d.status === st.status))
        && (!st.user || d.user === st.user) && (!st.field || ('|' + d.fields + '|').indexOf('|' + st.field + '|') >= 0)
        && (!st.act || li.classList.contains('act'))
        && (!since || new Date(d.at.replace(' ', 'T')) >= since)
        && words.every(function (w) { return d.q.indexOf(w) >= 0; });
      li.hidden = !ok; if (ok) shown++;
    });
    // Ταξινόμηση: νεότερα / παλαιότερα (με ομάδες ημέρας) ή ανά κατηγορία
    var sorted = its.slice().sort(function (a, b) {
      if (st.sort === 'cat') { return catOrder.indexOf(a.dataset.cat) - catOrder.indexOf(b.dataset.cat) || (a.dataset.at < b.dataset.at ? 1 : -1); }
      var c = a.dataset.at < b.dataset.at ? -1 : (a.dataset.at > b.dataset.at ? 1 : (a.dataset.i - b.dataset.i));
      return st.sort === 'asc' ? c : -c;
    });
    var dayMap = {}; days.forEach(function (d) { dayMap[d.dataset.day] = d; d.hidden = true; });
    var last = null;
    sorted.forEach(function (li) {
      var day = st.sort === 'cat' ? null : li.dataset.at.slice(0, 10);
      if (day && day !== last && dayMap[day]) { last = day; list.appendChild(dayMap[day]); }
      list.appendChild(li);
      if (!li.hidden && day && dayMap[day]) { dayMap[day].hidden = false; }
    });
    root.querySelector('[data-tl-count]').textContent = shown === its.length ? its.length : shown + ' / ' + its.length;
    root.querySelector('[data-tl-none]').hidden = shown > 0;
    var dirty = st.cat || st.q || st.status || st.user || st.field || st.period || st.act || st.sort !== 'desc';
    root.querySelectorAll('.oe-tl-tools [data-tl-reset]').forEach(function (b) { b.hidden = !dirty; });
    try { localStorage.setItem(KEY, JSON.stringify({ cat: st.cat, status: st.status, period: st.period, sort: st.sort, act: st.act })); } catch (e) {}
  };
  root.addEventListener('click', function (e) {
    var b = e.target.closest('[data-tl-cat]'); if (b) { st.cat = b.dataset.tlCat; setCtl(); apply(); return; }
    if (e.target.closest('[data-tl-reset]')) { st = { cat: '', q: '', status: '', user: '', field: '', period: '', sort: 'desc', act: false }; setCtl(); apply(); return; }
    var t = e.target.closest('[data-tl-tog]');
    if (t) { var r = t.closest('.oe-tl-it').querySelector('.oe-tl-req'), open = r.hidden; r.hidden = !open; t.setAttribute('aria-expanded', open ? 'true' : 'false'); return; }
    if (e.target.closest('.oe-tl-row') && !e.target.closest('a,button,form')) { var tg = e.target.closest('.oe-tl-it').querySelector('[data-tl-tog]'); if (tg) tg.click(); return; }
    if (e.target.closest('[data-tl-expand]')) {
      var btn = e.target.closest('[data-tl-expand]'), anyOpen = !!root.querySelector('.oe-tl-req:not([hidden])');
      root.querySelectorAll('.oe-tl-req').forEach(function (r) { r.hidden = anyOpen; });
      root.querySelectorAll('[data-tl-tog]').forEach(function (t) { t.setAttribute('aria-expanded', anyOpen ? 'false' : 'true'); });
      btn.querySelector('span').textContent = anyOpen ? 'Ανάπτυξη' : 'Σύμπτυξη'; return;
    }
    if (e.target.closest('[data-tl-csv]')) {
      var esc = function (v) { v = String(v == null ? '' : v).replace(/\s+/g, ' ').trim(); return /[";\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
      var rows = [['Ημερομηνία', 'Κατηγορία', 'Τίτλος', 'Κατάσταση', 'Λεπτομέρειες', 'Χρήστης']];
      list.querySelectorAll('.oe-tl-it:not([hidden])').forEach(function (li) {
        var b = li.querySelector('.oe-tl-t'), s = li.querySelector('.oe-tl-row .badge'), d = li.querySelector('.oe-tl-d'), req = li.querySelector('.oe-items');
        var cat = root.querySelector('[data-tl-cat="' + li.dataset.cat + '"]');
        rows.push([li.dataset.at, cat ? cat.childNodes[1].textContent.trim() : li.dataset.cat, b ? b.textContent : '', s ? s.textContent : '',
          d ? d.textContent : (req ? [].map.call(req.querySelectorAll('tr'), function (tr) { return [].map.call(tr.children, function (c) { return c.textContent.trim(); }).join(' '); }).join(' | ') : ''), li.dataset.user]);
      });
      var blob = new Blob(['\ufeff' + rows.map(function (r) { return r.map(esc).join(';'); }).join('\r\n')], { type: 'text/csv;charset=utf-8' });
      var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'istoriko-' + (root.dataset.fincode || 'order').replace(/[^\w-]+/g, '_') + '.csv';
      document.body.appendChild(a); a.click(); setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
    }
  });
  var tmr; ctl.q.addEventListener('input', function () { clearTimeout(tmr); tmr = setTimeout(function () { st.q = ctl.q.value; apply(); }, 120); });
  ['status', 'user', 'field', 'period', 'sort'].forEach(function (k) { if (ctl[k]) ctl[k].addEventListener('change', function () { st[k] = ctl[k].value; apply(); }); });
  ctl.act.addEventListener('change', function () { st.act = ctl.act.checked; apply(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test((document.activeElement || {}).tagName || '')) { e.preventDefault(); ctl.q.focus(); ctl.q.select(); }
  });
  setCtl(); apply();
})();
</script>
<?php endif; ?>
