<?php
/**
 * Gift card: υπόλοιπο, κινήσεις, επαναφόρτιση / χρέωση / διόρθωση, μπλοκάρισμα.
 * @var array $c @var list<array> $moves @var list<array> $refunds
 */
use Modules\Returns\GiftCards;

$tone = ['active' => 'ok', 'empty' => '', 'expired' => 'warn', 'blocked' => 'bad'];
$label = ['active' => 'Ενεργή', 'empty' => 'Χωρίς υπόλοιπο', 'expired' => 'Έληξε', 'blocked' => 'Μπλοκαρισμένη'];
$id = (int) $c['id'];
?>
<div class="topbar">
  <?= back_btn('/m/returns/giftcards') ?>
  <div><h1>Gift card</h1><div class="sub"><?= e($c['customer_name'] ?: 'Χωρίς στοιχεία πελάτη') ?> · <?= e(dt($c['created_at'], 'd/m/Y')) ?></div></div>
  <div class="grow"></div>
  <form method="post" action="/m/returns/giftcards/<?= $id ?>" onsubmit="return confirm('<?= $c['status'] === 'blocked' ? 'Ενεργοποίηση' : 'Μπλοκάρισμα' ?> της κάρτας;')"><?= csrf_field() ?>
    <button class="btn <?= $c['status'] === 'blocked' ? '' : 'danger-o' ?>" name="do" value="<?= $c['status'] === 'blocked' ? 'unblock' : 'block' ?>"><?= icon($c['status'] === 'blocked' ? 'check' : 'lock', 15) ?> <?= $c['status'] === 'blocked' ? 'Ενεργοποίηση' : 'Μπλοκάρισμα' ?></button></form>
</div>
<div class="content rt rt-gc">
  <?= partial('partials/flashes') ?>
  <div class="rt-gc-grid">
    <div>
      <div class="rt-gc-card <?= e($c['state']) ?>">
        <div class="rt-gc-top"><?= icon('gift', 20) ?><span class="badge <?= $tone[$c['state']] ?>"><?= e($label[$c['state']]) ?></span></div>
        <button type="button" class="rt-gc-code mono" title="Αντιγραφή" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?= e($c['code']) ?>');this.classList.add('copied');setTimeout(()=>this.classList.remove('copied'),1200)"><?= e($c['code']) ?> <?= icon('copy', 14) ?></button>
        <div class="rt-gc-bal"><small>Υπόλοιπο</small><b class="num"><?= money($c['balance']) ?></b></div>
        <div class="rt-gc-meta"><span>Αρχικό <?= money($c['initial']) ?></span><span><?= $c['expires_at'] ? 'Λήγει ' . e(dt($c['expires_at'], 'd/m/Y')) : 'Χωρίς λήξη' ?></span><?php if ($c['external']): ?><span>Κάρτα e-shop</span><?php endif; ?></div>
      </div>
      <section class="card rt-info">
        <div class="card-b">
          <?php if ($c['email']): ?><div class="rt-kv"><span>Email</span><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></div><?php endif; ?>
          <?php if ($c['phone']): ?><div class="rt-kv"><span>Τηλέφωνο</span><b><?= e($c['phone']) ?></b></div><?php endif; ?>
          <?php if ($c['note']): ?><div class="rt-kv"><span>Σημείωση</span><b><?= e($c['note']) ?></b></div><?php endif; ?>
          <?php foreach ($refunds as $x): ?><div class="rt-kv"><span>Από επιστροφή</span><a href="/m/returns/<?= (int) $x['id'] ?>"><?= e($x['code']) ?> · <?= money((float) $x['amount'] + (float) $x['bonus']) ?></a></div><?php endforeach; ?>
        </div>
      </section>
    </div>
    <section class="card">
      <div class="card-h"><h3><?= icon('sliders', 15) ?> Κίνηση υπολοίπου</h3></div>
      <form method="post" action="/m/returns/giftcards/<?= $id ?>" class="card-b rt-gc-move" data-gc-move>
        <?= csrf_field() ?>
        <div class="rt-seg sm" role="radiogroup">
          <label><input type="radio" name="do" value="redeem" checked><span><b>Χρέωση</b><small>Αγορά με την κάρτα</small></span></label>
          <label><input type="radio" name="do" value="recharge"><span><b>Επαναφόρτιση</b><small>Προσθήκη ποσού</small></span></label>
          <label><input type="radio" name="do" value="adjust"><span><b>Διόρθωση</b><small>± με αιτιολογία</small></span></label>
          <label><input type="radio" name="do" value="cancel"><span><b>Μηδενισμός</b><small>Ακύρωση υπολοίπου</small></span></label>
        </div>
        <div class="fgrid2">
          <label class="f" data-amt><span>Ποσό</span><span class="rt-amt-in"><select class="input" name="sign" data-sign hidden><option value="+">+</option><option value="-">−</option></select><input class="input num" name="amount" inputmode="decimal" placeholder="0,00"></span></label>
          <label class="f"><span>Αναφορά</span><input class="input" name="ref" maxlength="60" placeholder="π.χ. αρ. παραγγελίας / απόδειξης"></label>
        </div>
        <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="250"></label>
        <button class="btn primary"><?= icon('check', 15) ?> Καταχώριση</button>
      </form>
    </section>
  </div>
  <section class="card">
    <div class="card-h"><h3><?= icon('clock', 15) ?> Κινήσεις</h3></div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Ημερομηνία</th><th>Κίνηση</th><th class="r">Ποσό</th><th class="r">Υπόλοιπο</th><th class="hide-m">Αναφορά</th><th class="hide-m">Χρήστης</th></tr></thead>
      <tbody><?php foreach ($moves as $m): ?>
        <tr><td class="num"><?= e(dt($m['at'], 'd/m/Y H:i')) ?></td><td><?= e(GiftCards::MOVES[$m['type']] ?? $m['type']) ?><?= $m['note'] ? '<small class="muted">' . e($m['note']) . '</small>' : '' ?></td>
          <td class="r num <?= (float) $m['amount'] < 0 ? 'bad' : 'ok' ?>"><?= (float) $m['amount'] > 0 ? '+' : '' ?><?= money($m['amount']) ?></td><td class="r num"><?= money($m['balance_after']) ?></td>
          <td class="hide-m mono"><?= e((string) $m['ref']) ?></td><td class="hide-m muted"><?= e((string) $m['user_name']) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
</div>
<script>
(function () {
  var f = document.querySelector('[data-gc-move]');
  function u() { var v = f.querySelector('[name=do]:checked').value; f.querySelector('[data-sign]').hidden = v !== 'adjust'; f.querySelector('[data-amt]').hidden = v === 'cancel'; }
  f.addEventListener('change', u); u();
  f.addEventListener('submit', function (e) { var v = f.querySelector('[name=do]:checked').value; if (v === 'cancel' && !confirm('Μηδενισμός του υπολοίπου της κάρτας;')) e.preventDefault(); });
})();
</script>
