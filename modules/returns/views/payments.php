<?php
/**
 * Εισπράξεις: χρέωση στο τερματικό POS (Wrapp), σύνδεσμοι πληρωμής Viva / IRIS / PayPal, μετρητά, gift card.
 * @var array $f @var list<array> $list @var array $stats @var array $methods @var int $new
 */
use Modules\Returns\Payments;

$tones = ['waiting' => 'warn', 'done' => 'ok', 'failed' => 'bad', 'cancelled' => ''];
$newRow = $new ? Payments::get($new) : null;
$ready = array_filter($methods, static fn($m) => $m['ready'] && $m['provider']);
?>
<div class="topbar">
  <?= back_btn('/m/returns') ?>
  <div><h1>Εισπράξεις</h1><div class="sub">Κάρτα στο τερματικό POS, σύνδεσμοι πληρωμής Viva · IRIS · PayPal, μετρητά, gift card</div></div>
</div>
<div class="content rt">
  <?= partial('partials/flashes') ?>
  <div class="rt-kpis">
    <a class="rt-kpi<?= $stats['waiting'] ? ' hot' : '' ?>" href="/m/returns/payments?status=waiting"><span class="rt-kpi-ic warn"><?= icon('clock', 18) ?></span><span><b class="num"><?= (int) $stats['waiting'] ?></b><small>περιμένουν πληρωμή</small></span></a>
    <div class="rt-kpi"><span class="rt-kpi-ic ok"><?= icon('check', 18) ?></span><span><b class="num"><?= money($stats['today']) ?></b><small>εισπράχθηκαν σήμερα</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic brand"><?= icon('euro', 18) ?></span><span><b class="num"><?= money($stats['month']) ?></b><small>αυτόν τον μήνα</small></span></div>
  </div>
  <?php if (!$ready && can('returns.manage')): ?>
  <div class="note"><?= icon('info', 14) ?> Για χρέωση στο τερματικό ή σύνδεσμο πληρωμής, ρυθμίστε το Wrapp, τη Viva ή το PayPal στις <a href="/m/returns/setup#providers">Ρυθμίσεις επιστροφών → Πάροχοι πληρωμών</a>.</div>
  <?php endif; ?>

  <div class="rt-pay-grid">
    <div>
      <?php if ($newRow): ?><?= partial('@returns/_pay', ['r' => null, 'payments' => [$newRow + ['created_name' => '']], 'owed' => 0.0, 'payMethods' => $methods]) ?>
      <?php else: ?><?= partial('@returns/_pay', ['r' => null, 'payments' => [], 'owed' => 0.0, 'payMethods' => $methods]) ?><?php endif; ?>
    </div>
    <section class="card">
      <div class="rt-bar">
        <nav class="tabs" style="margin:0"><?php foreach (['' => 'Όλες'] + Payments::STATUSES as $k => $l): ?><a class="<?= $f['status'] === $k ? 'on' : '' ?>" href="/m/returns/payments?<?= e(http_build_query(['status' => $k, 'q' => $f['q']])) ?>"><?= e($l) ?></a><?php endforeach; ?></nav>
        <span class="grow"></span>
        <form method="get" class="rt-gc-q"><input type="hidden" name="status" value="<?= e($f['status']) ?>"><label class="s1-q"><?= icon('search', 14) ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Πελάτης, email, τηλέφωνο, επιστροφή, κωδικός παρόχου"></label></form>
      </div>
      <?php if (!$list): ?><div class="empty sm"><?= icon('wallet', 22) ?><p>Καμία είσπραξη.</p></div><?php else: ?>
      <div class="tbl-wrap"><table class="tbl">
        <thead><tr><th>Είσπραξη</th><th>Τρόπος</th><th>Πελάτης</th><th class="r">Ποσό</th><th class="hide-m">Ημ/νία</th><th>Κατάσταση</th><th></th></tr></thead>
        <tbody><?php foreach ($list as $p): $d = json_decode((string) $p['details'], true) ?: []; ?>
          <tr>
            <td><b class="mono"><?= e(Payments::code((int) $p['id'])) ?></b><small class="muted"><?= e((string) $p['title']) ?><?php if ($p['return_code']): ?> · <a href="/m/returns/<?= (int) $p['return_id'] ?>#pay"><?= e($p['return_code']) ?></a><?php endif; ?></small></td>
            <td><?= e($methods[$p['method']]['label'] ?? $p['method']) ?><small class="muted"><?= e($d['card'] ?? ($d['device_name'] ?? '')) ?></small></td>
            <td><?= e($p['customer_name'] ?: '—') ?><small class="muted"><?= e($p['email'] ?: ($p['phone'] ?: '')) ?></small></td>
            <td class="r num"><b><?= money($p['amount']) ?></b></td>
            <td class="hide-m muted"><?= e(dt($p['created_at'], 'd/m H:i')) ?><small><?= e((string) ($p['created_name'] ?? '')) ?></small></td>
            <td><span class="badge <?= $tones[$p['status']] ?? '' ?>"><?= e(Payments::STATUSES[$p['status']] ?? $p['status']) ?></span><?php if ($p['error']): ?><small class="<?= $p['status'] === 'done' ? 'warn' : 'bad' ?>" title="<?= e($p['error']) ?>"><?= e(mb_strimwidth($p['error'], 0, 40, '…')) ?></small><?php endif; ?></td>
            <td class="r">
              <?php if ($p['status'] === 'waiting'): ?>
              <form method="post" action="/m/returns/payments/<?= (int) $p['id'] ?>" class="inline"><?= csrf_field() ?>
                <?php if ($p['url']): ?><button type="button" class="btn sm ghost" data-copy="<?= e($p['url']) ?>" title="Αντιγραφή συνδέσμου"><?= icon('copy', 13) ?></button><?php endif; ?>
                <?php if ($p['provider_ref']): ?><button class="btn sm" name="do" value="check" title="Έλεγχος στον πάροχο"><?= icon('sync', 13) ?></button><?php endif; ?>
                <button class="btn sm ghost" name="do" value="cancel" title="Ακύρωση" onclick="return confirm('Ακύρωση της είσπραξης;')"><?= icon('x', 13) ?></button>
              </form>
              <?php endif; ?>
            </td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?php endif; ?>
    </section>
  </div>
</div>
<script>
document.addEventListener('click', function (e) { var c = e.target.closest('.tbl [data-copy]'); if (c) { navigator.clipboard && navigator.clipboard.writeText(c.getAttribute('data-copy')); c.classList.add('ok'); setTimeout(function () { c.classList.remove('ok'); }, 1200); } });
</script>
