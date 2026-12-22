<?php
/**
 * Ημερήσιο κλείσιμο ταμείου.
 * @var string $day @var array $d @var ?array $c @var float $opening @var ?string $drift @var list<array> $recent @var array $form
 */
use Modules\Returns\Closing;

$closed = $c && $c['status'] === 'closed';
$prev = date('Y-m-d', (int) strtotime($day . ' -1 day'));
$next = date('Y-m-d', (int) strtotime($day . ' +1 day'));
$today = date('Y-m-d');
$t = $d['totals'];
$expected = round($opening + $t['cash_in'] - $t['cash_out'], 2);
$n2 = static fn($v) => number_format((float) $v, 2, ',', '');
$sgn = static fn(float $v) => abs($v) < 0.005 ? 'ok' : ($v < 0 ? 'bad' : 'warn');
$pendN = count($d['pending']['payments']) + count($d['pending']['refunds']);
$devData = $closed ? (array) ($c['data']['devices'] ?? []) : [];
$wd = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'][(int) date('w', (int) strtotime($day))];
?>
<div class="topbar">
  <?= back_btn('/m/returns') ?>
  <div><h1>Κλείσιμο ταμείου</h1><div class="sub">Εισπράξεις και επιστροφές χρημάτων της ημέρας, καταμέτρηση μετρητών, σύνολα τερματικών</div></div>
  <div class="grow"></div>
  <div class="rt-day no-print">
    <a class="btn sm ghost" href="/m/returns/close?day=<?= $prev ?>" title="Προηγούμενη ημέρα"><?= icon('arrow-l', 15) ?></a>
    <form method="get"><input class="input" type="date" name="day" value="<?= e($day) ?>" max="<?= $today ?>" onchange="this.form.submit()"></form>
    <?php if ($day < $today): ?><a class="btn sm ghost" href="/m/returns/close?day=<?= $next ?>" title="Επόμενη ημέρα"><?= icon('arrow-r', 15) ?></a><a class="btn sm" href="/m/returns/close">Σήμερα</a><?php endif; ?>
    <a class="btn sm" href="/m/returns/close.csv?day=<?= $day ?>"><?= icon('download', 14) ?> CSV</a>
    <button class="btn sm" type="button" onclick="window.print()"><?= icon('printer', 14) ?> Εκτύπωση</button>
  </div>
</div>
<div class="content rt rt-close">
  <?= partial('partials/flashes') ?>
  <div class="rt-close-h">
    <h2><?= e($wd) ?> <?= e(date('d/m/Y', (int) strtotime($day))) ?></h2>
    <?php if ($closed): ?><span class="badge ok"><?= icon('lock', 12) ?> Κλειστή · <?= e((string) $c['closed_name']) ?> <?= e(dt($c['closed_at'], 'd/m H:i')) ?></span>
    <?php elseif ($c && $c['reopened_at']): ?><span class="badge warn">Άνοιξε ξανά · <?= e((string) $c['reopened_name']) ?> <?= e(dt($c['reopened_at'], 'd/m H:i')) ?></span>
    <?php else: ?><span class="badge">Ανοιχτή</span><?php endif; ?>
  </div>
  <?php if ($drift): ?><div class="rt-owes"><?= icon('alert', 15) ?> <?= e($drift) ?></div><?php endif; ?>
  <?php if ($pendN): ?><div class="note no-print"><?= icon('clock', 14) ?> <span><b><?= $pendN ?></b> κινήσεις σε εκκρεμότητα (δεν μετρούν στο ταμείο μέχρι να ολοκληρωθούν):
    <?php foreach ($d['pending']['payments'] as $p): ?><a href="/m/returns/payments?status=waiting"><?= e(\Modules\Returns\Payments::code((int) $p['id'])) ?></a> <?= money($p['amount']) ?> · <?php endforeach; ?>
    <?php foreach ($d['pending']['refunds'] as $p): ?><a href="/m/returns/<?= (int) $p['return_id'] ?>#refund"><?= e($p['code']) ?></a> <?= money($p['amount']) ?> (<?= e(\Modules\Returns\Refunds::STATUSES[$p['status']] ?? $p['status']) ?>) · <?php endforeach; ?></span></div><?php endif; ?>

  <div class="rt-kpis">
    <div class="rt-kpi"><span class="rt-kpi-ic ok"><?= icon('arrow-r', 18) ?></span><span><b class="num"><?= money($t['in']) ?></b><small>εισπράξεις</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic warn"><?= icon('undo', 18) ?></span><span><b class="num"><?= money($t['out']) ?></b><small>επιστροφές χρημάτων</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic brand"><?= icon('euro', 18) ?></span><span><b class="num"><?= money($t['net']) ?></b><small>καθαρό · <?= (int) $t['n'] ?> κινήσεις</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic info"><?= icon('cash', 18) ?></span><span><b class="num"><?= money($closed ? $c['cash_expected'] : $expected) ?></b><small>αναμενόμενα μετρητά στο ταμείο</small></span></div>
  </div>

  <div class="rt-grid">
    <div class="rt-main">
      <section class="card">
        <div class="card-h"><h3><?= icon('wallet', 16) ?> Ανά τρόπο</h3></div>
        <div class="tbl-wrap"><table class="tbl rt-ctbl">
          <thead><tr><th>Τρόπος</th><th class="r">Εισπράξεις</th><th class="r">Επιστροφές</th><th class="r">Καθαρό</th></tr></thead>
          <tbody>
          <?php $any = false; foreach ($d['channels'] as $k => $ch): if (!$ch['n']) { continue; } $any = true; ?>
            <tr class="rt-ch"><td><?= icon($ch['icon'], 14) ?> <b><?= e($ch['label']) ?></b> <small class="muted"><?= (int) $ch['n'] ?></small></td>
              <td class="r num"><?= $ch['in'] ? money($ch['in']) : '—' ?></td><td class="r num"><?= $ch['out'] ? '−' . money($ch['out']) : '—' ?></td><td class="r num"><b><?= money($ch['in'] - $ch['out']) ?></b></td></tr>
            <?php foreach ($ch['methods'] as $m): ?>
            <tr class="rt-sub"><td><?= e($m['label']) ?> <small class="muted"><?= $m['dir'] === 'in' ? 'είσπραξη' : 'επιστροφή' ?> · <?= (int) $m['n'] ?></small></td>
              <td class="r num muted"><?= $m['dir'] === 'in' ? money($m['amount']) : '' ?></td><td class="r num muted"><?= $m['dir'] === 'out' ? '−' . money($m['amount']) : '' ?></td><td></td></tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
          <?php if (!$any): ?><tr><td colspan="4" class="muted">Καμία κίνηση την ημέρα αυτή.</td></tr><?php endif; ?>
          </tbody>
          <?php if ($any): ?><tfoot><tr><th>Σύνολο</th><th class="r num"><?= money($t['in']) ?></th><th class="r num">−<?= money($t['out']) ?></th><th class="r num"><?= money($t['net']) ?></th></tr></tfoot><?php endif; ?>
        </table></div>
      </section>

      <?php if ($d['users'] || $d['devices']): ?>
      <div class="rt-c2">
        <?php if ($d['users']): ?>
        <section class="card">
          <div class="card-h"><h3><?= icon('users', 16) ?> Ανά χρήστη</h3></div>
          <div class="tbl-wrap"><table class="tbl">
            <thead><tr><th>Χρήστης</th><th class="r">Εισπρ.</th><th class="r">Επιστρ.</th><th class="r">Μετρητά</th></tr></thead>
            <tbody><?php foreach ($d['users'] as $u => $x): ?><tr><td><?= e($u) ?> <small class="muted"><?= (int) $x['n'] ?></small></td><td class="r num"><?= money($x['in']) ?></td><td class="r num"><?= $x['out'] ? '−' . money($x['out']) : '—' ?></td><td class="r num"><?= money($x['cash']) ?></td></tr><?php endforeach; ?></tbody>
          </table></div>
        </section>
        <?php endif; ?>
        <?php if ($d['devices']): ?>
        <section class="card">
          <div class="card-h"><h3><?= icon('card', 16) ?> Τερματικά POS (Wrapp)</h3></div>
          <div class="tbl-wrap"><table class="tbl">
            <thead><tr><th>Τερματικό</th><th class="r">Χρεώσεις</th><th class="r">Επιστροφές</th><th class="r">Καθαρό</th><?php if ($closed): ?><th class="r">Batch POS</th><th class="r">Διαφορά</th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($d['devices'] as $dv => $x): $bd = $devData[$dv] ?? null; ?><tr><td><?= e($dv) ?> <small class="muted"><?= (int) $x['n'] ?></small></td><td class="r num"><?= money($x['in']) ?></td><td class="r num"><?= $x['out'] ? '−' . money($x['out']) : '—' ?></td><td class="r num"><b><?= money($x['in'] - $x['out']) ?></b></td>
              <?php if ($closed): ?><td class="r num"><?= $bd && $bd['batch'] !== null ? money($bd['batch']) : '—' ?></td><td class="r num <?= $bd && $bd['diff'] !== null ? $sgn((float) $bd['diff']) : '' ?>"><?= $bd && $bd['diff'] !== null ? money($bd['diff']) : '' ?></td><?php endif; ?></tr><?php endforeach; ?></tbody>
          </table></div>
        </section>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($d['gift']): ?>
      <section class="card">
        <div class="card-h"><h3><?= icon('gift', 16) ?> Gift cards της ημέρας</h3><span class="muted">για ενημέρωση· η αξία τους δεν είναι μετρητά</span></div>
        <div class="rt-gchips"><?php foreach ($d['gift'] as $g): ?><span class="badge"><?= e($g['label']) ?> · <?= (int) $g['n'] ?> · <b class="num"><?= money(abs($g['amount'])) ?></b></span><?php endforeach; ?></div>
      </section>
      <?php endif; ?>

      <section class="card">
        <div class="card-h"><h3><?= icon('activity', 16) ?> Κινήσεις</h3><span class="muted"><?= (int) $t['n'] ?></span></div>
        <?php if (!$d['moves']): ?><div class="empty sm"><?= icon('euro', 22) ?><p>Καμία είσπραξη ή επιστροφή χρημάτων.</p></div><?php else: ?>
        <div class="tbl-wrap"><table class="tbl">
          <thead><tr><th>Ώρα</th><th>Κίνηση</th><th>Τρόπος</th><th class="hide-m">Χρήστης</th><th class="hide-m">Λεπτομέρειες</th><th class="r">Ποσό</th></tr></thead>
          <tbody><?php foreach ($d['moves'] as $m): ?>
            <tr><td class="num"><?= e(dt($m['at'], 'H:i')) ?></td>
              <td><?php if ($m['return_id']): ?><a href="/m/returns/<?= (int) $m['return_id'] ?>"><?= e($m['dir'] === 'in' ? $m['code'] : $m['return']) ?></a><?php else: ?><span class="mono"><?= e($m['code']) ?></span><?php endif; ?><small class="muted"><?= e($m['who']) ?></small></td>
              <td><?= e($m['label']) ?></td><td class="hide-m"><?= e($m['user']) ?></td>
              <td class="hide-m muted"><?= e(implode(' · ', array_filter([$m['device'], $m['card'], $m['mark'] !== '' ? 'ΜΑΡΚ ' . $m['mark'] : '', $m['ref']]))) ?></td>
              <td class="r num <?= $m['dir'] === 'out' ? 'bad' : '' ?>"><b><?= $m['dir'] === 'out' ? '−' : '' ?><?= money($m['amount']) ?></b></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
      </section>
    </div>

    <aside class="rt-side">
      <section class="card rt-count">
        <div class="card-h"><h3><?= icon('cash', 16) ?> Μετρητά</h3></div>
        <?php if ($closed): ?>
        <dl class="rt-dl">
          <dt>Αρχή ημέρας</dt><dd class="num"><?= money($c['opening']) ?></dd>
          <dt>+ Εισπράξεις μετρητών</dt><dd class="num"><?= money($c['cash_in']) ?></dd>
          <dt>− Επιστροφές μετρητών</dt><dd class="num"><?= money($c['cash_out']) ?></dd>
          <dt><b>Αναμενόμενα</b></dt><dd class="num"><b><?= money($c['cash_expected']) ?></b></dd>
          <dt>Καταμετρήθηκαν</dt><dd class="num"><b><?= money($c['cash_counted']) ?></b></dd>
          <dt>Διαφορά</dt><dd class="num <?= $sgn((float) $c['cash_diff']) ?>"><b><?= money($c['cash_diff']) ?></b></dd>
          <dt>Κατάθεση</dt><dd class="num"><?= money($c['deposit']) ?></dd>
          <dt>Μένουν στο ταμείο</dt><dd class="num"><b><?= money($c['carry']) ?></b></dd>
          <?php if ((float) $c['pos_diff'] !== 0.0): ?><dt>Διαφορά τερματικών</dt><dd class="num <?= $sgn((float) $c['pos_diff']) ?>"><?= money($c['pos_diff']) ?></dd><?php endif; ?>
        </dl>
        <?php if (trim((string) $c['note']) !== ''): ?><p class="rt-p muted"><?= nl2br(e((string) $c['note'])) ?></p><?php endif; ?>
        <?php if (can('returns.manage')): ?>
        <details class="rt-reopen no-print"><summary class="btn sm ghost"><?= icon('undo', 13) ?> Άνοιγμα ξανά</summary>
          <form method="post" action="/m/returns/close?day=<?= $day ?>"><?= csrf_field() ?><input type="hidden" name="do" value="reopen">
            <label class="f"><span>Αιτιολογία</span><input class="input" name="why" maxlength="300" required></label>
            <button class="btn sm"><?= icon('undo', 13) ?> Άνοιγμα</button></form>
        </details>
        <?php endif; ?>
        <?php else: ?>
        <form method="post" action="/m/returns/close?day=<?= $day ?>" class="rt-cform" data-rt-close data-in="<?= $n2($t['cash_in']) ?>" data-out="<?= $n2($t['cash_out']) ?>">
          <?= csrf_field() ?>
          <label class="f"><span>Μετρητά αρχής ημέρας</span><input class="input num" name="opening" value="<?= e((string) ($form['opening'] ?? $n2($opening))) ?>" inputmode="decimal" data-c="opening">
            <small class="muted">Από το προηγούμενο κλείσιμο (ό,τι έμεινε μετά την κατάθεση).</small></label>
          <dl class="rt-dl">
            <dt>+ Εισπράξεις μετρητών</dt><dd class="num"><?= money($t['cash_in']) ?></dd>
            <dt>− Επιστροφές μετρητών</dt><dd class="num"><?= money($t['cash_out']) ?></dd>
            <dt><b>Αναμενόμενα</b></dt><dd class="num"><b data-c-exp><?= money($expected) ?></b></dd>
          </dl>
          <label class="f"><span>Μετρήθηκαν στο ταμείο</span><input class="input num lg" name="counted" value="<?= e((string) ($form['counted'] ?? '')) ?>" inputmode="decimal" required placeholder="0,00" data-c="counted"></label>
          <div class="rt-cdiff" data-c-diff hidden></div>
          <label class="f"><span>Κατάθεση στην τράπεζα</span><input class="input num" name="deposit" value="<?= e((string) ($form['deposit'] ?? '')) ?>" inputmode="decimal" placeholder="0,00" data-c="deposit">
            <small class="muted" data-c-carry></small></label>
          <?php if ($d['devices']): ?>
          <div class="rt-cdev"><b>Σύνολα τερματικών (batch του POS)</b><small class="muted">Προαιρετικά: το καθαρό σύνολο της αναφοράς κλεισίματος κάθε POS.</small>
            <?php foreach ($d['devices'] as $dv => $x): $k = md5((string) $dv); ?>
            <label class="f"><span><?= e($dv) ?> <small class="muted">εφαρμογή <?= money($x['in'] - $x['out']) ?></small></span><input class="input num" name="devices[<?= $k ?>]" value="<?= e((string) (($form['devices'] ?? [])[$k] ?? '')) ?>" inputmode="decimal" placeholder="<?= $n2($x['in'] - $x['out']) ?>"></label>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
          <label class="f"><span>Σημείωση <small class="muted" data-c-need hidden>· υποχρεωτική όταν υπάρχει διαφορά</small></span><textarea class="input" name="note" rows="2" maxlength="500"><?= e((string) ($form['note'] ?? '')) ?></textarea></label>
          <button class="btn primary lg" onclick="return confirm('Κλείσιμο ταμείου <?= e(date('d/m/Y', (int) strtotime($day))) ?>;')"><?= icon('lock', 15) ?> Κλείσιμο ημέρας</button>
        </form>
        <?php endif; ?>
      </section>

      <?php if ($recent): ?>
      <section class="card no-print">
        <div class="card-h"><h3><?= icon('clock', 15) ?> Τελευταία κλεισίματα</h3></div>
        <div class="tbl-wrap"><table class="tbl rt-recent">
          <tbody><?php foreach ($recent as $x): ?>
            <tr class="<?= $x['day'] === $day ? 'on' : '' ?>" onclick="location.href='/m/returns/close?day=<?= e($x['day']) ?>'"><td><a href="/m/returns/close?day=<?= e($x['day']) ?>"><?= e(date('d/m', (int) strtotime($x['day']))) ?></a><?php if ($x['status'] !== 'closed'): ?> <span class="badge sm warn">ανοιχτή</span><?php endif; ?></td>
              <td class="r num"><?= money($x['cash_counted']) ?></td><td class="r num <?= $sgn((float) $x['cash_diff']) ?>"><?= abs((float) $x['cash_diff']) < 0.005 ? icon('check', 13) : money($x['cash_diff']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      </section>
      <?php endif; ?>
    </aside>
  </div>
</div>
<script>
(function () {
  var f = document.querySelector('[data-rt-close]');
  if (!f) return;
  var p = function (v) { v = String(v || '').replace(/[\s€]/g, ''); if (v === '') return null; if (v.indexOf(',') >= 0) v = v.replace(/\./g, '').replace(',', '.'); else if (/^\d{1,3}(\.\d{3})+$/.test(v)) v = v.replace(/\./g, ''); var n = parseFloat(v); return isNaN(n) ? null : n; };
  var m = function (n) { return n.toLocaleString('el-GR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €'; };
  var cin = p(f.getAttribute('data-in')) || 0, cout = p(f.getAttribute('data-out')) || 0;
  var upd = function () {
    var o = p(f.querySelector('[data-c=opening]').value) || 0, c = p(f.querySelector('[data-c=counted]').value), dep = p(f.querySelector('[data-c=deposit]').value) || 0;
    var exp = Math.round((o + cin - cout) * 100) / 100;
    f.querySelector('[data-c-exp]').textContent = m(exp);
    var box = f.querySelector('[data-c-diff]'), need = f.querySelector('[data-c-need]'), carry = f.querySelector('[data-c-carry]');
    if (c === null) { box.hidden = true; need.hidden = true; carry.textContent = ''; return; }
    var d = Math.round((c - exp) * 100) / 100;
    box.hidden = false;
    box.className = 'rt-cdiff ' + (Math.abs(d) < 0.005 ? 'ok' : (d < 0 ? 'bad' : 'warn'));
    box.textContent = Math.abs(d) < 0.005 ? '✓ Συμφωνεί με τα αναμενόμενα' : (d < 0 ? 'Λείπουν ' + m(-d) : 'Περισσεύουν ' + m(d));
    need.hidden = Math.abs(d) < 0.005;
    carry.textContent = 'Μένουν στο ταμείο για αύριο: ' + m(Math.max(0, c - dep));
  };
  f.addEventListener('input', upd); upd();
})();
</script>
