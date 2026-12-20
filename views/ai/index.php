<?php
/**
 * AI: ιστορικό ενεργειών (δικό σας ή όλων με ai.audit) και χρήση.
 * @var string $tab @var bool $all @var array $f @var array $rows @var int $total @var ?array $usage @var array $users
 */
use App\Services\Ai\Ai;

$qs = static fn(array $over = []) => '/ai?' . http_build_query(array_filter($over + $f + ['tab' => $tab], static fn($v) => $v !== '' && $v !== null && $v !== 0));
$page = max(0, (int) input('page', 0));
$pages = max(1, (int) ceil($total / 100));
$money = static fn(float $v) => '$' . number_format($v, $v > 0 && $v < 0.1 ? 4 : 2);
$stat = static fn(string $s) => '<span class="badge ' . (Ai::STATUS[$s][1] ?? '') . '"><span class="dot"></span>' . e(Ai::STATUS[$s][0] ?? $s) . '</span>';
$feat = static fn(string $k) => e(explode(':', Ai::FEATURES[$k][0] ?? $k)[0]);
?>
<div class="topbar"><div><h1>AI</h1>
    <div class="sub"><?= $all ? 'Ιστορικό και χρήση όλων των χρηστών' : 'Οι δικές σας ερωτήσεις και προτάσεις' ?> · διατήρηση <?= Ai::config()['retention'] ?> ημέρες · οι εγγραφές δεν αλλάζουν</div></div>
  <?php if ($tab === 'log'): ?><a class="btn" href="<?= e(str_replace('/ai?', '/ai/export?', $qs(['page' => null, 'tab' => null]))) ?>"><?= icon('download', 16) ?><span class="hide-m">Εξαγωγή CSV</span></a><?php endif; ?>
  <?php if (can('ai.admin')): ?><a class="btn" href="/settings#ai"><?= icon('settings', 16) ?><span class="hide-m">Ρυθμίσεις AI</span></a><?php endif; ?>
</div>
<div class="content">
  <?php if ($all): ?>
    <nav class="tabs"><a class="<?= $tab === 'log' ? 'on' : '' ?>" href="/ai"><?= icon('activity', 16) ?> Ιστορικό</a><a class="<?= $tab === 'usage' ? 'on' : '' ?>" href="/ai?tab=usage"><?= icon('columns', 16) ?> Χρήση</a></nav>
  <?php endif; ?>

<?php if ($tab === 'log'): ?>
  <form class="card ai-filt" method="get" action="/ai">
    <?php if ($all): ?><label class="f"><span>Χρήστης</span><select class="select" name="user"><option value="">Όλοι</option><option value="-1" <?= $f['user'] === -1 ? 'selected' : '' ?>>Σύστημα (αυτόματα)</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= $f['user'] === (int) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <label class="f"><span>Λειτουργία</span><select class="select" name="feature"><option value="">Όλες</option><?php foreach (Ai::FEATURES as $k => [$l]): ?><option value="<?= $k ?>" <?= $f['feature'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f"><span>Κατάσταση</span><select class="select" name="status"><option value="">Όλες</option><?php foreach (Ai::STATUS as $k => [$l]): ?><option value="<?= $k ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label class="f"><span>Αξιολόγηση</span><select class="select" name="fb"><option value="">Όλες</option><option value="up" <?= $f['fb'] === 'up' ? 'selected' : '' ?>>👍</option><option value="down" <?= $f['fb'] === 'down' ? 'selected' : '' ?>>👎</option><option value="none" <?= $f['fb'] === 'none' ? 'selected' : '' ?>>Χωρίς</option></select></label>
    <label class="f"><span>Από</span><input class="input" type="date" name="from" value="<?= e($f['from']) ?>"></label>
    <label class="f"><span>Έως</span><input class="input" type="date" name="to" value="<?= e($f['to']) ?>"></label>
    <label class="f grow"><span>Αναζήτηση</span><input class="input" name="q" value="<?= e($f['q']) ?>" placeholder="ερώτηση, απάντηση, παραγγελία, σφάλμα"></label>
    <button class="btn primary"><?= icon('search', 16) ?> Εφαρμογή</button>
  </form>

  <div class="card">
    <div class="card-h"><b class="num"><?= number_format($total, 0, ',', '.') ?></b> ενέργειες<span class="muted" style="font-weight:500">· κλικ σε γραμμή για ερώτηση, απάντηση, εργαλεία και κλήσεις</span></div>
    <?php if (!$rows): ?><div class="empty">Καμία ενέργεια AI με αυτά τα φίλτρα.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl ai-runs">
      <thead><tr><th>Ώρα</th><?php if ($all): ?><th>Χρήστης</th><?php endif; ?><th>Λειτουργία</th><th>Ερώτηση / αναφορά</th><th>Κατάσταση</th><th class="r">Κλήσεις</th><th class="r">Tokens</th><th class="r">Κόστος</th><th class="r">Χρόνος</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $acc = $r['accepted'] ? (json_decode((string) $r['accepted'], true) ?: []) : []; ?>
        <tr data-ai-row="<?= (int) $r['id'] ?>" tabindex="0">
          <td class="nowrap num" title="<?= e(dt($r['created_at'], 'd/m/Y H:i:s')) ?>"><?= e(dt($r['created_at'], 'd/m H:i')) ?></td>
          <?php if ($all): ?><td class="nowrap"><?= $r['user_id'] ? e((string) $r['user_name']) : '<span class="muted">Σύστημα (αυτόματα)</span>' ?></td><?php endif; ?>
          <td class="nowrap"><?= $feat($r['feature']) ?></td>
          <td class="ai-q"><?= $r['question'] !== null && $r['question'] !== '' && $r['feature'] === 'assistant' ? e(mb_substr((string) $r['question'], 0, 120)) : '<span class="muted">' . e((string) ($r['ref'] ?? '—')) . '</span>' ?>
            <?php if ($r['error']): ?><small class="ai-err"><?= e(mb_substr((string) $r['error'], 0, 120)) ?></small><?php endif; ?></td>
          <td class="nowrap"><?= $stat((string) $r['status']) ?></td>
          <td class="r num"><?= (int) $r['calls'] ?></td>
          <td class="r num"><?= number_format((int) $r['tokens_in'] + (int) $r['tokens_out'], 0, ',', '.') ?></td>
          <td class="r num"><?= $money((float) $r['cost']) ?></td>
          <td class="r num"><?= $r['ms'] ? number_format($r['ms'] / 1000, 1, ',', '') . '″' : '' ?></td>
          <td class="nowrap"><?= $r['feedback'] === null ? '' : ((int) $r['feedback'] > 0 ? '👍' : '👎') ?><?= $acc ? ' <span class="ai-acc" title="' . e(implode(', ', array_map(static fn($k, $v) => $k . ': ' . $v, array_keys($acc), $acc))) . '">✓ χρήση</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php if ($pages > 1): ?><div class="pager">
      <?php if ($page > 0): ?><a class="btn sm" href="<?= e($qs(['page' => $page - 1])) ?>">← Νεότερες</a><?php endif; ?>
      <span class="muted">Σελίδα <?= $page + 1 ?> από <?= $pages ?></span>
      <?php if ($page + 1 < $pages): ?><a class="btn sm" href="<?= e($qs(['page' => $page + 1])) ?>">Παλαιότερες →</a><?php endif; ?>
    </div><?php endif; ?>
    <?php endif; ?>
  </div>

  <aside class="ai-drawer ai-run" data-ai-run-panel hidden aria-label="Λεπτομέρειες ενέργειας AI">
    <div class="ai-dh"><?= icon('sparkles', 18) ?><b data-ai-run-title>Ενέργεια AI</b><div class="grow"></div><button type="button" class="btn ghost sm" data-ai-run-close aria-label="Κλείσιμο"><?= icon('x', 14) ?></button></div>
    <div class="ai-log" data-ai-run-body></div>
  </aside>
  <script>
  (function () {
    var panel = document.querySelector('[data-ai-run-panel]'), body = panel.querySelector('[data-ai-run-body]'), esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
    var ST = <?= json_encode(array_map(static fn($s) => $s[0], Ai::STATUS), JSON_UNESCAPED_UNICODE) ?>;
    var open = function (id) {
      panel.hidden = false; body.innerHTML = '<p class="muted">Φόρτωση…</p>';
      document.querySelectorAll('[data-ai-row].on').forEach(function (t) { t.classList.remove('on'); });
      var tr = document.querySelector('[data-ai-row="' + id + '"]'); if (tr) { tr.classList.add('on'); }
      fetch('/ai/runs/' + id, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (r) {
        if (!r.ok) { body.innerHTML = '<p class="ai-errt">' + esc(r.error) + '</p>'; return; }
        var x = r.run, md = window.AI ? window.AI.md : esc, h = '';
        panel.querySelector('[data-ai-run-title]').textContent = '#' + x.id + ' · ' + x.label;
        h += '<dl class="ai-kv"><dt>Ώρα</dt><dd>' + esc(x.created_at) + '</dd><dt>Χρήστης</dt><dd>' + esc(x.user_name || 'Σύστημα (αυτόματα)') + '</dd><dt>Κατάσταση</dt><dd>' + esc(ST[x.status] || x.status) + (x.error ? ' · <span class="ai-errt">' + esc(x.error) + '</span>' : '') + '</dd>'
          + (x.ref ? '<dt>Αναφορά</dt><dd class="mono">' + esc(x.ref) + '</dd>' : '') + '<dt>Μοντέλο</dt><dd>' + esc(x.model || '—') + '</dd>'
          + '<dt>Κόστος</dt><dd>$' + Number(x.cost).toFixed(4) + ' · ' + x.calls + ' κλήσεις · ' + (Number(x.tokens_in) + Number(x.tokens_out)).toLocaleString('el-GR') + ' tokens · ' + (x.ms / 1000).toFixed(1) + '″</dd>'
          + (x.feedback ? '<dt>Αξιολόγηση</dt><dd>' + (x.feedback > 0 ? '👍' : '👎') + (x.feedback_note ? ' ' + esc(x.feedback_note) : '') + '</dd>' : '')
          + (Object.keys(x.accepted).length ? '<dt>Χρήση πρότασης</dt><dd>' + Object.keys(x.accepted).map(function (k) { return esc(k) + ': ' + esc(x.accepted[k]); }).join(' · ') + '</dd>' : '') + '</dl>';
        if (x.question) { h += '<h4>Τι στάλθηκε στο AI</h4><pre class="ai-pre">' + esc(x.question) + '</pre>'; }
        if (x.tools.length) { h += '<h4>Εργαλεία που χρησιμοποίησε (' + x.tools.length + ')</h4><ol class="ai-tools">' + x.tools.map(function (t) { return '<li><b class="mono">' + esc(t.name) + '</b> <code>' + esc(JSON.stringify(t.input)) + '</code></li>'; }).join('') + '</ol>'; }
        if (x.answer) { h += '<h4>Απάντηση AI</h4><div class="ai-msg bot">' + md(x.answer) + '</div>'; }
        if (!x.question && !x.answer && x.status === 'ok') { h += '<p class="muted">Το περιεχόμενο δεν αποθηκεύεται (Ρυθμίσεις → AI → Ιστορικό: μόνο μεταδεδομένα).</p>'; }
        if (x.calls_log.length) { h += '<h4>Κλήσεις στο API</h4><table class="tbl compact"><tbody>' + x.calls_log.map(function (c) { return '<tr><td class="num">' + esc(c.created_at.slice(11)) + '</td><td>' + esc(c.model) + '</td><td class="r num">' + c.tokens_in + ' / ' + c.tokens_out + '</td><td class="r num">$' + Number(c.cost).toFixed(4) + '</td><td>' + (c.ok == 1 ? '✓' : '<span class="ai-errt">' + esc(c.error || '✕') + '</span>') + '</td></tr>'; }).join('') + '</tbody></table>'; }
        h += '<small class="muted">Όπως στάλθηκε: τα «Πελάτης#1», «Τηλ#1» είναι ψευδώνυμα — τα πραγματικά στοιχεία δεν φεύγουν από την εφαρμογή.</small>';
        body.innerHTML = h;
      });
    };
    document.addEventListener('click', function (e) {
      var tr = e.target.closest('[data-ai-row]'); if (tr) { open(tr.dataset.aiRow); }
      if (e.target.closest('[data-ai-run-close]')) { panel.hidden = true; }
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { panel.hidden = true; }
      if (e.key === 'Enter' && e.target.matches && e.target.matches('[data-ai-row]')) { open(e.target.dataset.aiRow); }
    });
  })();
  </script>

<?php else: $U = $usage; $T = $U['total']; $maxC = max(0.0001, ...array_map(static fn($d) => $d['cost'], array_values($U['by_day']))); ?>
  <div class="ai-days">
    <?php foreach ([7, 30, 90] as $d): ?><a class="pchip <?= $U['days'] === $d ? 'on' : '' ?>" href="/ai?tab=usage&days=<?= $d ?>"><?= $d ?> ημέρες</a><?php endforeach; ?>
  </div>
  <div class="kpis kpis-ic">
    <div class="kpi"><span class="kpi-ic"><?= icon('sparkles', 18) ?></span><div><small>Ενέργειες</small><b class="num"><?= number_format($T['runs'], 0, ',', '.') ?></b><small class="al-kpi-sub"><?= number_format($T['tokens'], 0, ',', '.') ?> tokens</small></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Κόστος</small><b class="num"><?= $money($T['cost']) ?></b><small class="al-kpi-sub">μήνας: <?= $money($U['month']) ?><?= $U['budget'] > 0 ? ' από $' . number_format($U['budget'], 2) : '' ?></small></div></div>
    <div class="kpi <?= $T['errors'] + $T['refusals'] ? 'bad' : '' ?>"><span class="kpi-ic"><?= icon('alert', 18) ?></span><div><small>Σφάλματα / αρνήσεις / μπλοκ.</small><b class="num"><?= $T['errors'] ?> / <?= $T['refusals'] ?> / <?= $T['blocked'] ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('check', 18) ?></span><div><small>Χρήση προτάσεων</small><b class="num"><?= $T['acc_rate'] === null ? '—' : $T['acc_rate'] . '%' ?></b><small class="al-kpi-sub">👍 <?= $T['up'] ?> · 👎 <?= $T['down'] ?></small></div></div>
  </div>

  <section class="card">
    <div class="card-h"><?= icon('columns', 16) ?> Κόστος ανά ημέρα <span class="muted" style="font-weight:500">· σε κόκκινο οι ημέρες με σφάλματα</span></div>
    <div class="ai-bars">
      <?php foreach ($U['by_day'] as $d => $x): ?>
        <div class="ai-bar <?= $x['bad'] ? 'bad' : '' ?>" title="<?= e(dt($d . ' 00:00:00', 'd/m')) ?>: <?= $x['runs'] ?> ενέργειες · <?= $money($x['cost']) ?><?= $x['bad'] ? ' · ' . $x['bad'] . ' σφάλματα' : '' ?>"><i style="height:<?= $x['cost'] > 0 ? max(3, (int) round(100 * $x['cost'] / $maxC)) : 0 ?>%"></i><?php if ($U['days'] <= 31): ?><small><?= e(date('d', strtotime($d))) ?></small><?php endif; ?></div>
      <?php endforeach; ?>
    </div>
  </section>

  <div class="ai-two">
    <section class="card">
      <div class="card-h"><?= icon('users', 16) ?> Ανά χρήστη</div>
      <?php if (!$U['users']): ?><div class="empty sm">Καμία χρήση.</div><?php else: ?>
      <table class="tbl compact"><thead><tr><th>Χρήστης</th><th class="r">Ενέργειες</th><th class="r">Κόστος</th><th class="r">Μήνας / όριο</th><th class="r">Σφάλμ.</th><th class="r">Χρήση</th><th class="r">👍/👎</th></tr></thead><tbody>
      <?php foreach ($U['users'] as $u): $L = $u['limits']; ?>
        <tr><td><?= $u['user_id'] ? '<a href="/ai?user=' . (int) $u['user_id'] . '">' . e((string) $u['name']) . '</a>' : '<a href="/ai?user=-1" class="muted">Σύστημα (αυτόματα)</a>' ?><?= $L && $L['off'] ? ' <span class="badge warn">χωρίς AI</span>' : '' ?></td>
          <td class="r num"><?= $u['runs'] ?></td><td class="r num"><?= $money($u['cost']) ?></td>
          <td class="r num"><?= $L ? $money($u['month']) . ($L['budget'] > 0 ? ' / $' . number_format($L['budget'], 2) : '') : '' ?></td>
          <td class="r num"><?= $u['errors'] + $u['refusals'] ?: '' ?></td><td class="r num"><?= $u['acc_rate'] === null ? '—' : $u['acc_rate'] . '%' ?></td><td class="r num"><?= $u['up'] ?>/<?= $u['down'] ?></td></tr>
      <?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </section>
    <section class="card">
      <div class="card-h"><?= icon('sliders', 16) ?> Ανά λειτουργία</div>
      <?php if (!$U['features']): ?><div class="empty sm">Καμία χρήση.</div><?php else: ?>
      <table class="tbl compact"><thead><tr><th>Λειτουργία</th><th class="r">Ενέργειες</th><th class="r">Κόστος</th><th class="r">Σφάλμ.</th><th class="r">Χρήση</th><th class="r">👍/👎</th></tr></thead><tbody>
      <?php foreach ($U['features'] as $x): ?>
        <tr><td><a href="/ai?feature=<?= e($x['feature']) ?>"><?= $feat($x['feature']) ?></a></td><td class="r num"><?= $x['runs'] ?></td><td class="r num"><?= $money($x['cost']) ?></td>
          <td class="r num"><?= $x['errors'] + $x['refusals'] ?: '' ?></td><td class="r num"><?= $x['acc_rate'] === null ? '—' : $x['acc_rate'] . '%' ?></td><td class="r num"><?= $x['up'] ?>/<?= $x['down'] ?></td></tr>
      <?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </section>
  </div>

  <section class="card">
    <div class="card-h"><?= icon('search', 16) ?> Συχνές ερωτήσεις στον βοηθό <span class="muted" style="font-weight:500">· ό,τι ρωτιέται συχνά μπορεί να γίνει μόνιμη αναφορά</span></div>
    <?php if (!$U['top']): ?><div class="empty sm">Δεν υπάρχουν ερωτήσεις στο διάστημα (ή το ιστορικό κρατά μόνο μεταδεδομένα).</div><?php else: ?>
    <ol class="ai-top"><?php foreach ($U['top'] as $q => $n): ?><li><a href="/ai?feature=assistant&q=<?= e(rawurlencode(mb_substr($q, 0, 100))) ?>"><?= e($q) ?></a><b class="num"><?= $n ?>×</b></li><?php endforeach; ?></ol>
    <?php endif; ?>
  </section>
  <p class="muted" style="font-size:12px">«Χρήση» = ποσοστό των επιτυχημένων ενεργειών όπου ο χρήστης χρησιμοποίησε την πρόταση (επέλεξε την απόφαση, αντέγραψε το μήνυμα, πρόσθεσε τους κανόνες, κράτησε τις προτεινόμενες παραγγελίες).</p>
<?php endif; ?>
</div>
