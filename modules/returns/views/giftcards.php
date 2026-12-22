<?php
/**
 * Gift cards: σύνοψη, έκδοση, αναζήτηση, λίστα.
 * @var array $f @var list<array> $rows @var array $stats @var array $gcfg
 */
$states = ['active' => 'Ενεργές', 'empty' => 'Χωρίς υπόλοιπο', 'expired' => 'Έληξαν', 'blocked' => 'Μπλοκαρισμένες', 'all' => 'Όλες'];
$tone = ['active' => 'ok', 'empty' => '', 'expired' => 'warn', 'blocked' => 'bad'];
$label = ['active' => 'Ενεργή', 'empty' => 'Χωρίς υπόλοιπο', 'expired' => 'Έληξε', 'blocked' => 'Μπλοκαρισμένη'];
?>
<div class="topbar">
  <?= back_btn('/m/returns') ?>
  <div><h1>Gift cards</h1><div class="sub">Κωδικοί με υπόλοιπο από επιστροφές ή έκδοση · επαναφόρτιση, χρέωση, ιστορικό κινήσεων</div></div>
  <div class="grow"></div>
  <button class="btn primary" type="button" onclick="document.getElementById('gcNew').showModal()"><?= icon('plus', 15) ?> Νέα gift card</button>
</div>
<div class="content rt">
  <?= partial('partials/flashes') ?>
  <div class="rt-kpis">
    <div class="rt-kpi"><span class="rt-kpi-ic ok"><?= icon('gift', 18) ?></span><span><b class="num"><?= money($stats['balance'] ?? 0) ?></b><small>ενεργό υπόλοιπο · <?= (int) ($stats['n'] ?? 0) ?> κάρτες</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic brand"><?= icon('plus', 18) ?></span><span><b class="num"><?= money($stats['issued30'] ?? 0) ?></b><small>εκδόσεις / επαναφορτίσεις 30 ημ.</small></span></div>
    <div class="rt-kpi"><span class="rt-kpi-ic info"><?= icon('check', 18) ?></span><span><b class="num"><?= money($stats['redeemed30'] ?? 0) ?></b><small>χρεώσεις 30 ημ.</small></span></div>
    <a class="rt-kpi<?= ($stats['expiring'] ?? 0) ? ' hot' : '' ?>" href="/m/returns/giftcards?state=active"><span class="rt-kpi-ic warn"><?= icon('clock', 18) ?></span><span><b class="num"><?= (int) ($stats['expiring'] ?? 0) ?></b><small>λήγουν σε 30 ημέρες</small></span></a>
  </div>
  <section class="card">
    <div class="rt-bar">
      <nav class="tabs" style="margin:0"><?php foreach ($states as $k => $l): ?><a class="<?= $f['state'] === $k ? 'on' : '' ?>" href="/m/returns/giftcards?<?= e(http_build_query(['state' => $k, 'q' => $f['q']])) ?>"><?= e($l) ?></a><?php endforeach; ?></nav>
      <span class="grow"></span>
      <form method="get" class="rt-gc-q"><input type="hidden" name="state" value="<?= e($f['state']) ?>"><label class="s1-q"><?= icon('search', 14) ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Κωδικός (ή scan), πελάτης, email, τηλέφωνο" autofocus></label></form>
    </div>
    <?php if (!$rows): ?><div class="empty sm"><?= icon('gift', 22) ?><p>Καμία gift card<?= $f['q'] !== '' ? ' για «' . e($f['q']) . '»' : '' ?>.</p></div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Κωδικός</th><th>Πελάτης</th><th class="r">Υπόλοιπο</th><th class="r hide-m">Αρχικό</th><th class="hide-m">Λήξη</th><th class="hide-m">Προέλευση</th><th>Κατάσταση</th></tr></thead>
      <tbody><?php foreach ($rows as $c): ?>
        <tr class="rt-row" onclick="location.href='/m/returns/giftcards/<?= (int) $c['id'] ?>'">
          <td><a href="/m/returns/giftcards/<?= (int) $c['id'] ?>"><b class="mono"><?= e($c['code']) ?></b></a></td>
          <td><?= e($c['customer_name'] ?: '—') ?><small class="muted"><?= e($c['email'] ?: ($c['phone'] ?: '')) ?></small></td>
          <td class="r num"><b><?= money($c['balance']) ?></b></td><td class="r num hide-m muted"><?= money($c['initial']) ?></td>
          <td class="hide-m"><?= $c['expires_at'] ? e(dt($c['expires_at'], 'd/m/Y')) : '<span class="muted">—</span>' ?></td>
          <td class="hide-m muted"><?= e(['return' => 'Επιστροφή', 'manual' => 'Έκδοση', 'external' => 'e-shop'][$c['source']] ?? (string) $c['source']) ?></td>
          <td><span class="badge <?= $tone[$c['state']] ?>"><?= e($label[$c['state']]) ?></span></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
  </section>
</div>
<dialog id="gcNew" class="rt-dlg">
  <form method="post" action="/m/returns/giftcards">
    <?= csrf_field() ?>
    <h3><?= icon('gift', 18) ?> Νέα gift card</h3>
    <div class="fgrid2">
      <label class="f"><span>Ποσό</span><input class="input num" name="amount" inputmode="decimal" required placeholder="0,00"></label>
      <label class="f"><span>Λήξη (μήνες)</span><input class="input num" name="months" type="number" min="0" max="120" value="<?= (int) $gcfg['months'] ?>"><small class="muted">0 = χωρίς λήξη</small></label>
      <label class="f"><span>Πελάτης</span><input class="input" name="customer_name" maxlength="200"></label>
      <label class="f"><span>Email</span><input class="input" type="email" name="email" maxlength="160"></label>
      <label class="f"><span>Τηλέφωνο</span><input class="input" name="phone" maxlength="40"></label>
      <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="250" placeholder="π.χ. δώρο, αποζημίωση"></label>
    </div>
    <div class="rt-dlg-a"><button type="button" class="btn ghost" onclick="this.closest('dialog').close()">Άκυρο</button><button class="btn primary"><?= icon('check', 15) ?> Έκδοση</button></div>
  </form>
</dialog>
