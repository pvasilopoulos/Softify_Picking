<?php
/**
 * Επιστροφή: scan, είδη (λόγος, κατάσταση, ράφι, αλλαγή), ποσά, επιστροφή χρημάτων, SoftOne, χρονολόγιο.
 * @var array $r @var list<array> $lines @var array $variants @var ?array $order @var bool $late @var ?int $days @var array $totals
 * @var list<array> $refunds @var float $remaining @var array $methods @var ?string $suggest @var string $txn @var list<array> $history
 * @var array $cfg @var array $rcfg @var list<array> $others
 */
use Modules\Returns\Refunds;
use Modules\Returns\Returns;

$edit = Returns::editable($r) && can('returns.run');
$st = Returns::STATUSES[$r['status']] ?? [$r['status'], 'info'];
$tones = ['requested' => 'info', 'received' => 'warn', 'refund' => 'brand', 'done' => 'ok', 'cancelled' => ''];
$steps = ['requested' => 'Αναμένεται', 'received' => 'Έλεγχος ειδών', 'refund' => 'Επιστροφή χρημάτων', 'done' => 'Ολοκληρώθηκε'];
$idx = array_search($r['status'], array_keys($steps), true);
$due = $edit ? $totals['due'] : (float) $r['due'];
$canRefund = $r['status'] === 'refund' && can('returns.refund') && $remaining > 0.004;
$form = $_SESSION['rt_refund_form'] ?? [];
unset($_SESSION['rt_refund_form']);
$gcBonus = (float) $rcfg['giftcard']['bonus'];
$rtTones = ['pending' => 'warn', 'sending' => 'info', 'done' => 'ok', 'failed' => 'bad', 'uncertain' => 'bad', 'cancelled' => ''];
$wh = $cfg['erp'];
$logIc = ['created' => 'plus', 'received' => 'box', 'inspected' => 'check', 'reopened' => 'undo', 'cancelled' => 'x', 'done' => 'check', 'note' => 'edit',
    'erp.done' => 'database', 'erp.failed' => 'alert', 'refund.added' => 'euro', 'refund.done' => 'check', 'refund.failed' => 'alert', 'refund.approved' => 'shield', 'refund.cancelled' => 'x', 'refund.checked' => 'eye'];
?>
<div class="topbar">
  <?= back_btn('/m/returns') ?>
  <div><h1><span class="mono"><?= e($r['code']) ?></span> <span class="badge <?= $tones[$r['status']] ?? '' ?>"><?= icon($st[1], 13) ?> <?= e($st[0]) ?></span><?php if ($r['kind'] === 'exchange'): ?> <span class="badge info">Αλλαγή</span><?php endif; ?></h1>
    <div class="sub"><?= e($r['customer_name'] ?: 'Χωρίς στοιχεία πελάτη') ?><?= $r['fincode'] ? ' · παραγγελία ' . e($r['fincode']) : '' ?> · <?= e(dt($r['created_at'], 'd/m/Y H:i')) ?></div></div>
  <div class="grow"></div>
  <?php if ($r['status'] === 'requested' && can('returns.run')): ?>
    <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/receive"><?= csrf_field() ?><button class="btn primary"><?= icon('box', 15) ?> Παραλήφθηκε το δέμα</button></form>
  <?php endif; ?>
  <?php if (in_array($r['status'], ['refund', 'done'], true) && can('returns.run') && (float) $r['refunded'] == 0.0 && !in_array($r['erp_status'], ['done', 'sending', 'uncertain'], true)): ?>
    <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/reopen"><?= csrf_field() ?><button class="btn"><?= icon('undo', 15) ?> Ξανά σε έλεγχο</button></form>
  <?php endif; ?>
  <?php if ($r['status'] !== 'cancelled' && $r['status'] !== 'done' && can('returns.run')): ?>
    <details class="xmore"><summary class="btn ghost" title="Περισσότερα"><?= icon('menu', 15) ?></summary>
      <div class="xmore-m">
        <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/cancel" onsubmit="return confirm('Ακύρωση της επιστροφής <?= e($r['code']) ?>;')"><?= csrf_field() ?>
          <label class="f"><span>Αιτία ακύρωσης</span><input class="input" name="why" maxlength="200" placeholder="π.χ. ο πελάτης την κράτησε"></label>
          <button class="xm-item bad"><?= icon('x', 16) ?><span><b>Ακύρωση επιστροφής</b><small>Μόνο αν δεν έχουν επιστραφεί χρήματα</small></span></button></form>
      </div></details>
  <?php endif; ?>
</div>
<div class="content rt rt-show" data-rt="<?= (int) $r['id'] ?>">
  <?= partial('partials/flashes') ?>

  <?php if ($r['status'] !== 'cancelled'): ?>
  <ol class="rt-steps">
    <?php $i = 0; foreach ($steps as $k => $label): $cls = $i < $idx ? 'done' : ($i === $idx ? 'on' : ''); ?>
      <li class="<?= $cls ?>"><i><?= $i < $idx || $r['status'] === 'done' ? icon('check', 12) : $i + 1 ?></i><span><?= e($label) ?></span></li>
    <?php $i++; endforeach; ?>
  </ol>
  <?php endif; ?>

  <div class="rt-grid">
    <div class="rt-main">
      <?php if ($edit): ?>
      <section class="card rt-scan" id="scan">
        <form class="rt-scan-f" data-rt-scan>
          <span class="rt-scan-ic"><?= icon('scan', 20) ?></span>
          <input class="input" name="code" placeholder="Scan barcode είδους (ή κωδικός + Enter)" autocomplete="off" autofocus data-rt-code>
          <span class="rt-scan-msg" data-rt-msg aria-live="polite"></span>
        </form>
        <?php if ($r['status'] === 'requested'): ?><p class="muted rt-hint"><?= icon('info', 13) ?> Με το πρώτο scan σημειώστε και «Παραλήφθηκε το δέμα».</p><?php endif; ?>
      </section>
      <?php endif; ?>

      <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/lines" class="card rt-lines" data-rt-lines>
        <?= csrf_field() ?>
        <div class="card-h"><h3><?= icon('box', 16) ?> Είδη</h3><span class="muted" data-rt-pcs><?= qty($totals['pcs']) ?> τεμ.</span>
          <?php if ($edit && $r['findoc']): ?><span class="grow"></span><label class="rt-only"><input type="checkbox" data-rt-only <?= array_filter($lines, static fn($l) => (float) $l['qty'] > 0) ? 'checked' : '' ?>> Μόνο όσα επιστρέφονται</label><?php endif; ?></div>
        <?php if (!$lines): ?>
          <div class="empty sm"><?= icon('scan', 22) ?><p><?= $edit ? 'Κάντε scan τα είδη του δέματος.' : 'Χωρίς είδη.' ?></p></div>
        <?php else: ?>
        <div class="rt-items">
          <?php foreach ($lines as $l): $lid = (int) $l['id']; $q = (float) $l['qty']; $vs = $variants[$lid] ?? []; $reason = (string) $l['reason']; ?>
          <div class="rt-it<?= $q > 0 ? ' on' : '' ?><?= $l['cond'] === 'missing' ? ' miss' : '' ?>" data-line="<?= $lid ?>">
            <div class="rt-it-img"><?php if ($l['image_url']): ?><img src="<?= e($l['image_url']) ?>" alt="" loading="lazy"><?php else: ?><?= icon('tag', 18) ?><?php endif; ?></div>
            <div class="rt-it-d">
              <b><?= e($l['item_code']) ?></b> <span class="rt-var"><?= e(trim($l['color'] . ' · ' . $l['size'], ' ·')) ?></span>
              <small class="muted"><?= e($l['item_name']) ?></small>
              <small class="muted num"><?= money($l['price']) ?><?= $l['mtrlines'] ? ' · πουλήθηκαν ' . qty($l['qty_sold']) : ' · χωρίς παραγγελία' ?><?= $l['bin'] ? ' · ράφι ' . e($l['bin']) : '' ?></small>
            </div>
            <?php if ($edit): ?>
            <div class="rt-qty"><button type="button" data-q="-1" aria-label="Λιγότερα">−</button><input class="input num" name="l[<?= $lid ?>][qty]" value="<?= e(qty($q)) ?>" inputmode="decimal" data-qty><button type="button" data-q="1" aria-label="Περισσότερα">+</button></div>
            <div class="rt-it-f">
              <select class="input" name="l[<?= $lid ?>][reason]" data-reason><option value="">Λόγος…</option><?php foreach ($cfg['reasons'] as $k => $rs): ?><option value="<?= e($k) ?>" <?= $reason === $k ? 'selected' : '' ?>><?= e($rs['label']) ?></option><?php endforeach; ?></select>
              <select class="input" name="l[<?= $lid ?>][cond]" data-cond><?php foreach (Returns::CONDITIONS as $k => [$cl]): ?><option value="<?= e($k) ?>" <?= ($l['cond'] ?: 'resell') === $k ? 'selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?></select>
              <?php if ($vs || $l['exchange_mtrl']): ?>
              <select class="input rt-ex" name="l[<?= $lid ?>][exchange]" title="Αλλαγή με άλλο μέγεθος / χρώμα"><option value="">Χωρίς αλλαγή</option>
                <?php if ($l['exchange_mtrl'] && !in_array((int) $l['exchange_mtrl'], array_column($vs, 'mtrl'), true)): ?><option value="<?= (int) $l['exchange_mtrl'] ?>" selected><?= e($l['exchange_label']) ?></option><?php endif; ?>
                <?php foreach ($vs as $v): ?><option value="<?= (int) $v['mtrl'] ?>" <?= (int) $l['exchange_mtrl'] === (int) $v['mtrl'] ? 'selected' : '' ?> <?= $v['stock'] <= 0 ? 'class="muted"' : '' ?>>⇄ <?= e(trim($v['color'] . ' ' . $v['size'])) ?> · <?= $v['stock'] > 0 ? qty($v['stock']) . ' σε απόθεμα' : 'χωρίς απόθεμα' ?><?= abs((float) $v['price'] - (float) $l['price']) > 0.005 ? ' · ' . money($v['price']) : '' ?></option><?php endforeach; ?>
              </select>
              <?php endif; ?>
              <label class="rt-rs" title="Επιστρέφει στο ράφι για πώληση"><input type="checkbox" name="l[<?= $lid ?>][restock]" value="1" <?= (int) $l['restock'] ? 'checked' : '' ?> data-restock> Στο ράφι</label>
              <input class="input rt-bin" name="l[<?= $lid ?>][bin]" value="<?= e((string) $l['bin']) ?>" placeholder="Θέση" maxlength="160" title="Θέση ραφιού για την τοποθέτηση">
              <input class="input rt-note" name="l[<?= $lid ?>][note]" value="<?= e((string) $l['note']) ?>" placeholder="Σημείωση (π.χ. λεκές στο μανίκι)" maxlength="250">
              <?php if (!$l['mtrlines']): ?><label class="rt-rm"><input type="checkbox" name="l[<?= $lid ?>][remove]" value="1"> Αφαίρεση</label><?php endif; ?>
            </div>
            <?php else: ?>
            <div class="rt-it-ro">
              <b class="num"><?= qty($q) ?> τεμ.</b>
              <span><?= e(Returns::reasonLabel($reason)) ?></span>
              <span class="badge sm <?= $l['cond'] === 'resell' || !$l['cond'] ? 'ok' : 'warn' ?>"><?= e(Returns::CONDITIONS[$l['cond'] ?: 'resell'][0]) ?></span>
              <?php if ((int) $l['restock']): ?><small class="muted"><?= icon('box', 12) ?> στο ράφι<?= $l['bin'] ? ' ' . e($l['bin']) : '' ?></small><?php endif; ?>
              <?php if ($l['exchange_label']): ?><small class="rt-exl">⇄ <?= e($l['exchange_label']) ?></small><?php endif; ?>
              <?php if ($l['note']): ?><small class="muted">«<?= e($l['note']) ?>»</small><?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($edit): ?>
        <div class="rt-lines-f">
          <div class="rt-hdr">
            <label class="f"><span>Μεταφορικά που επιστρέφονται</span><input class="input num" name="h[shipping_refund]" value="<?= e(number_format((float) $r['shipping_refund'], 2, ',', '')) ?>" inputmode="decimal" data-money>
              <?php if ($cfg['shipping'] > 0): ?><small class="muted">Όταν φταίει το κατάστημα: <button type="button" class="linkbtn" data-set="h[shipping_refund]" data-val="<?= e(number_format($cfg['shipping'], 2, ',', '')) ?>"><?= money($cfg['shipping']) ?></button></small><?php endif; ?></label>
            <label class="f"><span>Κράτηση (έξοδα επιστροφής)</span><input class="input num" name="h[fee]" value="<?= e(number_format((float) $r['fee'], 2, ',', '')) ?>" inputmode="decimal" data-money>
              <?php if ($cfg['fee'] > 0): ?><small class="muted">Όταν φταίει ο πελάτης: <button type="button" class="linkbtn" data-set="h[fee]" data-val="<?= e(number_format($cfg['fee'], 2, ',', '')) ?>"><?= money($cfg['fee']) ?></button></small><?php endif; ?></label>
            <label class="f"><span>Voucher επιστροφής</span><input class="input mono" name="h[tracking]" value="<?= e((string) $r['tracking']) ?>" maxlength="60"></label>
          </div>
          <div class="rt-actions">
            <button class="btn" name="then" value="save"><?= icon('check', 15) ?> Αποθήκευση</button>
            <button class="btn primary" name="then" value="inspect" data-inspect><?= icon('check', 15) ?> Ολοκλήρωση ελέγχου</button>
          </div>
        </div>
        <?php endif; ?>
      </form>

      <?php if ((in_array($r['status'], ['refund', 'done'], true) && $due >= 0) || $refunds): ?>
      <section class="card rt-refund" id="refund">
        <div class="card-h"><h3><?= icon('euro', 16) ?> Επιστροφή χρημάτων</h3><span class="grow"></span>
          <?php if ($due > 0): $open = round($due - (float) $r['refunded'] - $remaining, 2); ?><span class="rt-left <?= $remaining > 0.004 || $open > 0.004 ? '' : 'ok' ?>"><?=
            $remaining > 0.004 ? 'Μένουν <b class="num">' . money($remaining) . '</b> από ' . money($due) . ($open > 0.004 ? ' · ' . money($open) . ' σε εξέλιξη' : '')
            : ($open > 0.004 ? 'Όλο το ποσό καταχωρίστηκε · <b class="num">' . money($open) . '</b> σε εξέλιξη' : icon('check', 14) . ' Επιστράφηκαν όλα') ?></span><?php endif; ?></div>
        <?php if ($refunds): ?>
        <div class="rt-refs">
          <?php foreach ($refunds as $f): $m = $rcfg['methods'][$f['method']] ?? ['label' => $f['method'], 'icon' => 'wallet', 'kind' => 'instant']; $d = json_decode((string) $f['details'], true) ?: []; $wait = $f['needs_approval'] && !$f['approved_by']; ?>
          <div class="rt-ref <?= e($f['status']) ?>">
            <span class="rt-ref-ic"><?= icon($m['icon'], 18) ?></span>
            <div class="rt-ref-d">
              <b><?= e($m['label']) ?> · <span class="num"><?= money($f['amount']) ?></span><?php if ((float) $f['bonus'] > 0): ?> <small class="ok">+<?= money($f['bonus']) ?> μπόνους</small><?php endif; ?></b>
              <?php
                $parts = [];
                if (isset($d['iban'])) { $parts[] = '<span class="mono">' . e(Refunds::ibanFormat($d['iban'])) . '</span>' . (!empty($d['beneficiary']) ? ' · ' . e($d['beneficiary']) : ''); }
                if (isset($d['alias'])) { $parts[] = 'IRIS <span class="mono">' . e($d['alias']) . '</span>' . (!empty($d['beneficiary']) ? ' · ' . e($d['beneficiary']) : ''); }
                if (!empty($d['txn'])) { $parts[] = (($d['via'] ?? '') === 'viva' ? 'μέσω Viva · ' : '') . 'συναλλαγή <span class="mono">' . e($d['txn']) . '</span>'; }
                if (!empty($d['device_name'])) { $parts[] = 'τερματικό ' . e($d['device_name']); }
                if (!empty($d['manual']) && $m['kind'] === 'api') { $parts[] = 'χειροκίνητα'; }
                if ($f['reference']) { $parts[] = '<span class="mono">' . e($f['reference']) . '</span>'; }
                $parts[] = e(trim(($f['created_name'] ?? '') . ' ' . dt($f['created_at'], 'd/m H:i')));
                if ($f['approved_name']) { $parts[] = 'εγκρίθηκε από ' . e($f['approved_name']); }
                if ($f['done_at']) { $parts[] = 'έγινε ' . e(dt($f['done_at'], 'd/m H:i')) . ($f['done_name'] ? ' (' . e($f['done_name']) . ')' : ''); }
                if (!empty($d['note'])) { $parts[] = '«' . e($d['note']) . '»'; }
              ?>
              <small class="muted"><?= implode(' · ', $parts) ?></small>
              <?php if ($f['error'] && $f['status'] !== 'done'): ?><small class="bad"><?= icon('alert', 12) ?> <?= e($f['error']) ?></small><?php elseif ($f['error']): ?><small class="muted"><?= e($f['error']) ?></small><?php endif; ?>
              <?php if ($f['giftcard_id'] && can('returns.giftcards')): ?><a class="rt-gc-l" href="/m/returns/giftcards/<?= (int) $f['giftcard_id'] ?>"><?= icon('gift', 12) ?> Άνοιγμα gift card</a><?php endif; ?>
            </div>
            <div class="rt-ref-s">
              <span class="badge <?= $rtTones[$f['status']] ?? '' ?>"><?= $wait ? 'Προς έγκριση' : e(Refunds::STATUSES[$f['status']] ?? $f['status']) ?></span>
              <?php if (can('returns.refund') && (in_array($f['status'], ['pending', 'failed', 'uncertain'], true) || ($f['status'] === 'sending' && $f['method'] === 'pos'))): ?>
              <details class="xmore rt-ref-act"><summary class="btn sm"><?= in_array($f['status'], ['uncertain', 'sending'], true) ? 'Έλεγχος' : 'Ενέργειες' ?></summary>
                <div class="xmore-m">
                  <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/refund/<?= (int) $f['id'] ?>"><?= csrf_field() ?>
                    <?php if ($f['status'] === 'sending'): ?>
                      <button class="xm-item" name="do" value="check"><?= icon('sync', 16) ?><span><b>Έλεγχος στο Wrapp</b><small>Αν ο πελάτης έβαλε την κάρτα</small></span></button>
                    <?php elseif ($wait): ?>
                      <?php if (can('returns.approve')): ?><button class="xm-item" name="do" value="approve"><?= icon('shield', 16) ?><span><b>Έγκριση</b><small><?= $m['kind'] === 'giftcard' || ($m['kind'] === 'api' && empty($d['manual'])) ? 'Εκτελείται αμέσως' : 'Και μετά «Έγινε»' ?></small></span></button>
                      <?php else: ?><p class="muted">Περιμένει έγκριση από χρήστη με το δικαίωμα «Έγκριση επιστροφών χρημάτων».</p><?php endif; ?>
                    <?php elseif ($f['status'] === 'uncertain'): ?>
                      <p class="muted">Ο πάροχος δεν απάντησε. Ελέγξτε στο <?= e($m['label']) ?> αν έγινε η επιστροφή.</p>
                      <label class="f"><span>Αριθμός αναφοράς (αν έγινε)</span><input class="input mono" name="reference" maxlength="120"></label>
                      <button class="xm-item" name="do" value="complete"><?= icon('check', 16) ?><span><b>Έγινε</b><small>Μετρά ως επιστροφή</small></span></button>
                      <button class="xm-item" name="do" value="not_done"><?= icon('x', 16) ?><span><b>Δεν έγινε</b><small>Μπορεί να σταλεί ξανά</small></span></button>
                    <?php else: ?>
                      <?php if ($m['kind'] === 'api' && empty($d['manual']) && $f['status'] === 'failed'): ?><button class="xm-item" name="do" value="retry" onclick="return confirm('Νέα αποστολή στον πάροχο;')"><?= icon('sync', 16) ?><span><b>Αποστολή ξανά</b><small><?= e($m['label']) ?> API</small></span></button><?php endif; ?>
                      <?php if ($m['kind'] !== 'giftcard'): ?>
                      <label class="f"><span><?= $m['kind'] === 'transfer' ? 'Αριθμός συναλλαγής τράπεζας' : 'Αριθμός αναφοράς' ?></span><input class="input mono" name="reference" maxlength="120" placeholder="Προαιρετικό"></label>
                      <button class="xm-item" name="do" value="complete"><?= icon('check', 16) ?><span><b><?= $m['kind'] === 'transfer' ? 'Πληρώθηκε' : 'Έγινε' ?></b><small>Σημείωση ως ολοκληρωμένη</small></span></button>
                      <?php elseif ($f['status'] === 'failed'): ?><button class="xm-item" name="do" value="retry"><?= icon('sync', 16) ?><span><b>Ξανά</b><small>Έκδοση / επαναφόρτιση</small></span></button><?php endif; ?>
                    <?php endif; ?>
                    <?php if ($f['status'] !== 'uncertain'): ?><button class="xm-item bad" name="do" value="cancel"><?= icon('x', 16) ?><span><b>Ακύρωση</b><small>Το ποσό ξαναμένει για επιστροφή</small></span></button><?php endif; ?>
                  </form>
                </div>
              </details>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($canRefund):
            $rowsInit = $form['rows'] ?? [['method' => $suggest && isset($methods[$suggest]) ? $suggest : (string) array_key_first($methods), 'amount' => number_format($remaining, 2, ',', '')]];
            $mm = static function (string $k, array $m) use ($r, $txn, $cfg): string {
                $pr = $m['kind'] === 'api' ? Refunds::provider($k) : null;
                $n = static fn(string $f) => 'split[__][' . $f . ']';
                $now = static fn(string $label, string $sub, bool $on) => '<label class="rt-chk rt-now"><input type="checkbox" name="' . $n('now') . '" value="1"' . ($on ? ' checked' : '') . '> ' . $label . ' <small class="muted">' . $sub . '</small></label>';
                $h = '';
                switch ($m['kind']) {
                    case 'giftcard':
                        if ($k === 'giftcard_new') {
                            $h .= '<input class="input" type="email" name="' . $n('email') . '" value="' . e((string) $r['email']) . '" maxlength="160" placeholder="Email για τον κωδικό">';
                        } else {
                            $h .= '<span class="rt-amt-in"><input class="input mono" name="' . $n('code') . '" maxlength="40" autocomplete="off" placeholder="Κωδικός gift card" data-gc-code><button type="button" class="btn sm" data-gc-check>Έλεγχος</button></span>'
                                . '<label class="rt-chk" data-gc-reg hidden><input type="checkbox" name="' . $n('register') . '" value="1"> Καταχώριση κάρτας του e-shop</label><small data-gc-msg></small>';
                        }
                        $h .= '<small class="rt-gc-calc" data-gc-calc></small>';
                        break;
                    case 'transfer':
                        if ($k === 'bank') {
                            $h .= '<input class="input mono" name="' . $n('iban') . '" maxlength="40" placeholder="IBAN" autocomplete="off" data-iban><small class="muted" data-iban-msg></small>'
                                . '<input class="input" name="' . $n('beneficiary') . '" value="' . e((string) $r['customer_name']) . '" maxlength="100" placeholder="Δικαιούχος">'
                                . '<input class="input" name="' . $n('bank') . '" maxlength="60" placeholder="Τράπεζα (προαιρετικό)">';
                        } elseif ($k === 'iris') {
                            $h .= '<input class="input mono" name="' . $n('alias') . '" value="' . e((string) $r['phone']) . '" maxlength="40" placeholder="Κινητό / ΑΦΜ / IBAN">'
                                . '<input class="input" name="' . $n('beneficiary') . '" value="' . e((string) $r['customer_name']) . '" maxlength="100" placeholder="Δικαιούχος">';
                            if (Refunds::provider('viva')) {
                                $h .= '<input class="input mono" name="' . $n('txn') . '" maxlength="120" placeholder="ή Transaction ID IRIS της Viva" title="Αν ο πελάτης πλήρωσε με IRIS μέσω Viva, η επιστροφή γίνεται αυτόματα στην ίδια συναλλαγή">';
                            }
                        } else {
                            $h .= '<input class="input mono" name="' . $n('reference') . '" maxlength="120" placeholder="Αριθμός αναφοράς (προαιρετικό)">';
                        }
                        $h .= $now('Πληρώθηκε ήδη', 'αλλιώς μένει σε αναμονή', false);
                        break;
                    case 'api':
                        if ($k === 'pos') {
                            $devs = $pr['devices'] ?? [];
                            $h .= $devs ? '<select class="input" name="' . $n('device') . '" data-device>' . implode('', array_map(static fn($d) => '<option value="' . e($d['id']) . '">' . e($d['name'] ?: $d['id']) . ($d['terminal_id'] !== '' ? ' · ' . e($d['terminal_id']) : '') . '</option>', $devs)) . '</select>'
                                . '<small class="muted">Εκδίδεται πιστωτικό από το Wrapp και η επιστροφή πάει στο τερματικό· ο πελάτης βάζει την κάρτα.</small>'
                                : '<small class="bad">Δεν υπάρχουν τερματικά: Ρυθμίσεις επιστροφών → Πάροχοι πληρωμών → Wrapp → Ενημέρωση.</small>';
                            break;
                        }
                        $h .= '<input class="input mono" name="' . $n('txn') . '" value="' . e($txn) . '" maxlength="120" placeholder="' . e(['paypal' => 'Capture ID PayPal', 'viva' => 'Transaction ID Viva', 'stripe' => 'pi_… ή ch_…'][$k] ?? 'ID συναλλαγής') . '">';
                        if ($pr) {
                            $h .= '<label class="rt-chk"><input type="checkbox" name="' . $n('manual') . '" value="1" data-manual> Χειροκίνητα <small class="muted">έγινε ήδη στο site του παρόχου</small></label>'
                                . '<small class="muted" data-api-note>Στέλνεται στο ' . e($m['label']) . ($pr['mode'] === 'live' ? '' : ' (' . e($pr['mode']) . ')') . ' με την καταχώριση.</small>';
                        } else {
                            $h .= $now('Έγινε', 'χωρίς API: καταγραφή', true);
                        }
                        break;
                    default:
                        if ($k !== 'cash') {
                            $h .= '<input class="input mono" name="' . $n('reference') . '" maxlength="120" placeholder="' . ($k === 'card' ? 'Αρ. έγκρισης POS (προαιρετικό)' : 'Αναφορά (προαιρετικό)') . '">';
                        } else {
                            $h .= '<small class="muted">Όριο ' . money($cfg['cash_max']) . ' ανά συναλλαγή</small>';
                        }
                        $h .= $now('Έγινε τώρα', 'αλλιώς μένει σε αναμονή', true);
                }
                $h .= '<input class="input rt-rnote" name="' . $n('note') . '" maxlength="250" placeholder="Σημείωση">';
                return $h;
            };
        ?>
        <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/refund" class="rt-pay" data-rt-pay data-left="<?= e((string) $remaining) ?>" data-bonus="<?= e((string) $gcBonus) ?>"
          data-init="<?= e(json_encode(array_values($rowsInit), JSON_UNESCAPED_UNICODE)) ?>" data-err="<?= e((string) ($form['row'] ?? '')) ?>">
          <?= csrf_field() ?>
          <div class="rt-pal-h"><b>Τρόποι επιστροφής</b><small class="muted">Κλικ για προσθήκη· το ποσό συμπληρώνεται με ό,τι μένει. Μπορείτε να μοιράσετε το ποσό σε όσους τρόπους θέλετε.</small></div>
          <div class="rt-methods rt-pal">
            <?php foreach ($methods as $k => $m): $pr = $m['kind'] === 'api' ? Refunds::provider($k) : null; ?>
            <button type="button" class="rt-m" data-add="<?= e($k) ?>"><span><?= icon($m['icon'], 18) ?><b><?= e($m['label']) ?></b><?php if ($suggest === $k): ?><i class="rt-sug" title="Όπως πληρώθηκε η παραγγελία (<?= e((string) $r['payment_name']) ?>)">όπως πληρώθηκε</i><?php endif; ?>
              <?php if ($m['kind'] === 'giftcard' && $gcBonus > 0): ?><i class="rt-bonus">+<?= e(rtrim(rtrim(number_format($gcBonus, 1, ',', ''), '0'), ',')) ?>%</i><?php endif; ?>
              <?php if ($m['kind'] === 'api'): ?><small><?= $pr ? 'API' . ($pr['mode'] === 'live' ? '' : ' · ' . $pr['mode']) : 'χειροκίνητα' ?></small><?php endif; ?></span></button>
            <?php endforeach; ?>
          </div>
          <div class="rt-rows" data-rows></div>
          <div class="rt-alloc" data-alloc>
            <div class="rt-alloc-bar"><i data-alloc-bar></i></div>
            <div class="rt-alloc-t"><span>Καταχωρίζονται <b class="num" data-sum>0,00 €</b> από <?= money($remaining) ?></span><span data-rest-l></span>
              <span class="grow"></span><button type="button" class="btn sm ghost" data-even title="Το ποσό μοιράζεται ισόποσα στους τρόπους">Ισόποσα</button></div>
            <small class="rt-gc-calc" data-gc-total></small>
          </div>
          <?php if ($cfg['approve_over'] > 0 && !can('returns.approve')): ?><p class="muted rt-hint"><?= icon('shield', 13) ?> Τρόπος πάνω από <?= money($cfg['approve_over']) ?> χρειάζεται έγκριση.</p><?php endif; ?>
          <button class="btn primary lg" data-pay-go><?= icon('check', 16) ?> <span data-pay-l>Επιστροφή χρημάτων</span></button>
          <?php foreach ($methods as $k => $m): ?>
          <template data-tpl="<?= e($k) ?>"><div class="rt-row" data-row data-method="<?= e($k) ?>" data-kind="<?= e($m['kind']) ?>">
            <input type="hidden" name="split[__][method]" value="<?= e($k) ?>">
            <div class="rt-row-h"><span class="rt-mic"><?= icon($m['icon'], 16) ?></span><b><?= e($m['label']) ?></b>
              <span class="grow"></span>
              <span class="rt-amt-in"><input class="input num" name="split[__][amount]" inputmode="decimal" data-ramt placeholder="0,00"><span class="muted">€</span>
                <button type="button" class="btn sm ghost" data-rest title="Συμπλήρωση με ό,τι μένει">Υπόλοιπο</button></span>
              <button type="button" class="btn ghost sm" data-del-row title="Αφαίρεση τρόπου"><?= icon('x', 14) ?></button></div>
            <div class="rt-row-f"><?= $mm($k, $m) ?></div>
          </div></template>
          <?php endforeach; ?>
        </form>
        <?php elseif ($r['status'] === 'refund' && !can('returns.refund')): ?>
          <p class="muted rt-p">Την επιστροφή χρημάτων την κάνει χρήστης με το δικαίωμα «Επιστροφή χρημάτων».</p>
        <?php endif; ?>
      </section>
      <?php endif; ?>

      <?php if (($due < 0 && in_array($r['status'], ['refund', 'done'], true)) || $payments): ?>
      <?= partial('@returns/_pay', ['r' => $r, 'payments' => $payments, 'owed' => $owed, 'payMethods' => $payMethods, 'due' => $due, 'rcfg' => $rcfg]) ?>
      <?php endif; ?>
    </div>

    <aside class="rt-side">
      <section class="card rt-sum">
        <div class="rt-sum-row"><span>Αξία ειδών</span><b class="num" data-t="items"><?= money($edit ? $totals['items'] : $r['items_value']) ?></b></div>
        <?php if ((float) ($edit ? $totals['exchange'] : $r['exchange_value']) > 0 || $r['kind'] === 'exchange'): ?><div class="rt-sum-row"><span>Είδη αλλαγής</span><b class="num">− <span data-t="exchange"><?= money($edit ? $totals['exchange'] : $r['exchange_value']) ?></span></b></div><?php endif; ?>
        <?php if ((float) $r['shipping_refund'] > 0): ?><div class="rt-sum-row"><span>Μεταφορικά</span><b class="num">+ <?= money($r['shipping_refund']) ?></b></div><?php endif; ?>
        <?php if ((float) $r['fee'] > 0): ?><div class="rt-sum-row"><span>Κράτηση</span><b class="num">− <?= money($r['fee']) ?></b></div><?php endif; ?>
        <div class="rt-sum-row tot"><span data-t-lbl><?= $due < 0 ? 'Πληρώνει ο πελάτης' : 'Προς επιστροφή' ?></span><b class="num" data-t="due"><?= money(abs($due)) ?></b></div>
        <?php if (!$edit && $due > 0): ?>
          <div class="rt-sum-row"><span>Επιστράφηκαν</span><b class="num ok"><?= money($r['refunded']) ?></b></div>
          <i class="rt-prog lg"><i style="width:<?= min(100, round(100 * (float) $r['refunded'] / $due)) ?>%"></i></i>
        <?php endif; ?>
        <?php if ($edit): ?><p class="muted rt-hint">Τα ποσά κλειδώνουν με την «Ολοκλήρωση ελέγχου».</p><?php endif; ?>
      </section>

      <section class="card rt-info">
        <div class="card-h"><h3><?= icon('orders', 15) ?> Παραγγελία</h3></div>
        <div class="card-b">
          <?php if ($order): ?>
            <div class="rt-kv"><span>Αριθμός</span><a href="/orders?q=<?= urlencode((string) $order['fincode']) ?>&tab=all"><b><?= e($order['fincode']) ?></b></a></div>
            <div class="rt-kv"><span>Ημερομηνία</span><b><?= e(dt($order['trndate'], 'd/m/Y')) ?></b></div>
            <?php if ($order['executed_at']): ?><div class="rt-kv"><span>Εστάλη</span><b><?= e(dt($order['executed_at'], 'd/m/Y')) ?><?= $days !== null ? ' · ' . $days . ' ημ. πριν την επιστροφή' : '' ?></b></div><?php endif; ?>
            <?php if ($late): ?><div class="rt-warn"><?= icon('alert', 14) ?> Εκτός περιθωρίου <?= (int) $cfg['window_days'] ?> ημερών</div><?php endif; ?>
            <div class="rt-kv"><span>Πληρωμή</span><b><?= e((string) $order['payment_name']) ?></b></div>
            <?php if ($order['total'] !== null): ?><div class="rt-kv"><span>Σύνολο</span><b class="num"><?= money($order['total']) ?></b></div><?php endif; ?>
            <?php if ($order['voucher']): ?><div class="rt-kv"><span>Voucher</span><b class="mono"><?= e($order['voucher']) ?></b></div><?php endif; ?>
            <?php if ($order['erp_doc']): ?><div class="rt-kv"><span>Παραστατικό</span><b class="mono"><?= e($order['erp_doc']) ?></b></div><?php endif; ?>
            <?php foreach ($others as $x): ?><div class="rt-kv"><span>Άλλη επιστροφή</span><a href="/m/returns/<?= (int) $x['id'] ?>"><?= e($x['code']) ?> · <?= e(Returns::STATUSES[$x['status']][0] ?? '') ?></a></div><?php endforeach; ?>
          <?php else: ?><p class="muted">Χωρίς παραγγελία.</p><?php endif; ?>
        </div>
      </section>

      <section class="card rt-info">
        <div class="card-h"><h3><?= icon('user', 15) ?> Πελάτης</h3></div>
        <div class="card-b">
          <div class="rt-kv"><span>Όνομα</span><b><?= e($r['customer_name'] ?: '—') ?></b></div>
          <?php if ($r['phone']): ?><div class="rt-kv"><span>Τηλέφωνο</span><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string) $r['phone'])) ?>"><?= e($r['phone']) ?></a></div><?php endif; ?>
          <?php if ($r['email']): ?><div class="rt-kv"><span>Email</span><a href="mailto:<?= e($r['email']) ?>"><?= e($r['email']) ?></a></div><?php endif; ?>
          <?php if ($r['tracking']): ?><div class="rt-kv"><span>Voucher επιστροφής</span><b class="mono"><?= e($r['tracking']) ?></b></div><?php endif; ?>
          <?php if ($r['note']): ?><p class="rt-note">«<?= e($r['note']) ?>»</p><?php endif; ?>
        </div>
      </section>

      <?php if ($wh['mode'] !== 'off'): ?>
      <section class="card rt-info">
        <div class="card-h"><h3><?= icon('database', 15) ?> SoftOne</h3></div>
        <div class="card-b">
          <?php if ($r['erp_status'] === 'done'): ?><p class="ok"><?= icon('check', 14) ?> Πιστωτικό <?= $r['erp_doc'] ? '<b class="mono">' . e($r['erp_doc']) . '</b>' : 'καταχωρήθηκε' ?></p>
          <?php elseif ($r['erp_status'] === 'uncertain'): ?><p class="bad"><?= icon('alert', 14) ?> Δεν επιβεβαιώθηκε· επιλύστε από την <a href="/soft1">Παρακολούθηση SoftOne</a>.</p>
          <?php elseif ($r['erp_status'] === 'sending'): ?><p class="muted">Αποστέλλεται…</p>
          <?php else: ?>
            <?php if ($r['erp_status'] === 'failed'): ?><p class="bad"><?= icon('alert', 14) ?> <?= e((string) $r['erp_error']) ?></p><?php endif; ?>
            <?php if (in_array($r['status'], ['refund', 'done'], true) && can('returns.run')): ?>
              <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/erp"><?= csrf_field() ?><button class="btn sm"><?= icon('upload', 14) ?> <?= $r['erp_status'] === 'failed' ? 'Αποστολή ξανά' : 'Πιστωτικό στο SoftOne' ?></button></form>
            <?php else: ?><p class="muted"><?= $wh['mode'] === 'auto' ? 'Στέλνεται αυτόματα με την ολοκλήρωση ελέγχου.' : 'Μετά τον έλεγχο, με το κουμπί «Πιστωτικό στο SoftOne».' ?></p><?php endif; ?>
          <?php endif; ?>
        </div>
      </section>
      <?php endif; ?>

      <section class="card rt-info" id="history">
        <div class="card-h"><h3><?= icon('clock', 15) ?> Ιστορικό</h3></div>
        <div class="card-b">
          <form method="post" action="/m/returns/<?= (int) $r['id'] ?>/note" class="rt-note-f"><?= csrf_field() ?><input class="input" name="text" maxlength="500" placeholder="Σημείωση…" required><button class="btn sm"><?= icon('plus', 13) ?></button></form>
          <ol class="rt-log">
            <?php foreach ($history as $h): ?>
            <li class="<?= str_contains($h['type'], 'failed') ? 'bad' : '' ?>"><i><?= icon($logIc[$h['type']] ?? 'activity', 12) ?></i><div><span><?= e((string) $h['text']) ?></span><small class="muted"><?= e(dt($h['at'], 'd/m H:i')) ?><?= $h['user_name'] ? ' · ' . e($h['user_name']) : '' ?></small></div></li>
            <?php endforeach; ?>
          </ol>
        </div>
      </section>
    </aside>
  </div>
</div>
<script>
(function () {
  var root = document.querySelector('[data-rt]'), id = root.getAttribute('data-rt'), tok = (document.querySelector('meta[name=csrf]') || {}).content || '';
  function post(url, data) {
    var b = new URLSearchParams(); Object.keys(data).forEach(function (k) { b.append(k, data[k]); }); b.append('_csrf', tok);
    return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json', 'X-CSRF-Token': tok }, body: b }).then(function (r) { return r.json(); });
  }
  function num(s) { return parseFloat(String(s || '').replace(/\./g, '').replace(',', '.')) || 0; }
  function fmt(n) { return n.toLocaleString('el-GR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €'; }
  function beep(ok) { try { var c = new (window.AudioContext || window.webkitAudioContext)(), o = c.createOscillator(), g = c.createGain(); o.frequency.value = ok ? 880 : 220; g.gain.value = .08; o.connect(g); g.connect(c.destination); o.start(); o.stop(c.currentTime + (ok ? .08 : .25)); } catch (e) {} }

  // ---- totals από τη σελίδα (πριν την αποθήκευση)
  function totals(t) {
    if (!t) return;
    var s = function (k, v) { var el = root.querySelector('[data-t="' + k + '"]'); if (el) el.textContent = v; };
    s('items', t.items); s('exchange', t.exchange); s('due', t.due);
    var l = root.querySelector('[data-t-lbl]'); if (l) l.textContent = t.owes ? 'Πληρώνει ο πελάτης' : 'Προς επιστροφή';
    var p = root.querySelector('[data-rt-pcs]'); if (p) p.textContent = t.pcs + ' τεμ.';
  }

  // ---- scan
  var sf = root.querySelector('[data-rt-scan]');
  if (sf) {
    var code = sf.querySelector('[data-rt-code]'), msg = sf.querySelector('[data-rt-msg]');
    sf.addEventListener('submit', function (e) {
      e.preventDefault(); var v = code.value.trim(); if (!v) return; code.value = '';
      post('/m/returns/' + id + '/scan', { code: v }).then(function (j) {
        msg.textContent = j.msg; msg.className = 'rt-scan-msg ' + (j.ok ? 'ok' : 'bad'); beep(j.ok);
        if (!j.ok) return;
        if (j.line && !root.querySelector('[data-line="' + j.line + '"]')) { location.reload(); return; }
        Object.keys(j.lines.qty).forEach(function (lid) {
          var row = root.querySelector('[data-line="' + lid + '"]'); if (!row) return;
          var q = row.querySelector('[data-qty]'); if (q) q.value = String(j.lines.qty[lid]).replace('.', ',');
          row.classList.toggle('on', j.lines.qty[lid] > 0);
          if (+lid === j.line) { row.hidden = false; row.classList.remove('flash'); void row.offsetWidth; row.classList.add('flash'); row.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); var rs = row.querySelector('[data-reason]'); if (rs && !rs.value) rs.classList.add('need'); }
        });
        totals(j.lines.totals);
      }).catch(function () { msg.textContent = 'Σφάλμα σύνδεσης'; msg.className = 'rt-scan-msg bad'; beep(false); });
    });
  }

  // ---- γραμμές: +/−, κατάσταση → ράφι, μόνο όσα επιστρέφονται
  var lf = root.querySelector('[data-rt-lines]');
  if (lf) {
    lf.addEventListener('click', function (e) {
      var b = e.target.closest('[data-q]'); if (b) { var q = b.parentNode.querySelector('[data-qty]'); q.value = String(Math.max(0, num(q.value) + +b.getAttribute('data-q'))).replace('.', ','); q.dispatchEvent(new Event('input', { bubbles: true })); }
      var s = e.target.closest('[data-set]'); if (s) { lf.querySelector('[name="' + s.getAttribute('data-set') + '"]').value = s.getAttribute('data-val'); }
    });
    lf.addEventListener('input', function (e) { var q = e.target.closest('[data-qty]'); if (q) q.closest('[data-line]').classList.toggle('on', num(q.value) > 0); });
    lf.addEventListener('change', function (e) {
      var c = e.target.closest('[data-cond]');
      if (c) { var rs = c.closest('[data-line]').querySelector('[data-restock]'); if (rs) rs.checked = c.value === 'resell'; c.closest('[data-line]').classList.toggle('miss', c.value === 'missing'); }
      var r = e.target.closest('[data-reason]'); if (r) r.classList.toggle('need', !r.value);
    });
    var only = lf.querySelector('[data-rt-only]');
    function filt() { if (!only) return; lf.querySelectorAll('[data-line]').forEach(function (row) { var q = row.querySelector('[data-qty]'); row.hidden = only.checked && q && num(q.value) <= 0; }); }
    if (only) { only.addEventListener('change', filt); filt(); }
    var ins = lf.querySelector('[data-inspect]');
    if (ins) ins.addEventListener('click', function (e) {
      var miss = [].filter.call(lf.querySelectorAll('[data-line]'), function (row) { var q = row.querySelector('[data-qty]'), rs = row.querySelector('[data-reason]'); return q && num(q.value) > 0 && rs && !rs.value; });
      if (miss.length) { e.preventDefault(); miss.forEach(function (row) { row.hidden = false; row.querySelector('[data-reason]').classList.add('need'); }); miss[0].querySelector('[data-reason]').focus(); alert('Επιλέξτε λόγο επιστροφής για κάθε είδος.'); return; }
      if (!confirm('Ολοκλήρωση ελέγχου; Τα είδη και τα ποσά κλειδώνουν.')) e.preventDefault();
    });
  }

  // ---- επιστροφή χρημάτων: πολλοί τρόποι, ο καθένας με το ποσό του
  var pf = root.querySelector('[data-rt-pay]');
  if (pf) {
    var rows = pf.querySelector('[data-rows]'), left = parseFloat(pf.getAttribute('data-left')) || 0, bonus = parseFloat(pf.getAttribute('data-bonus')) || 0, seqR = 0;
    var r2 = function (n) { return Math.round(n * 100) / 100; };
    var str = function (n) { return r2(n).toFixed(2).replace('.', ','); };
    function all() { return [].slice.call(rows.querySelectorAll('[data-row]')); }
    function amt(row) { return num(row.querySelector('[data-ramt]').value); }
    function sum(except) { return r2(all().reduce(function (s, row) { return row === except ? s : s + amt(row); }, 0)); }
    function addRow(code, amount, vals) {
      var tpl = pf.querySelector('template[data-tpl="' + code + '"]'); if (!tpl) return null;
      var i = seqR++, w = document.createElement('div'); w.innerHTML = tpl.innerHTML.replace(/split\[__\]/g, 'split[' + i + ']');
      var row = w.firstElementChild; rows.appendChild(row);
      row.querySelector('[data-ramt]').value = amount > 0 ? str(amount) : '';
      Object.keys(vals || {}).forEach(function (k) {
        if (k === 'method' || k === 'amount') return;
        var el = row.querySelector('[name="split[' + i + '][' + k + ']"]'); if (!el) return;
        if (el.type === 'checkbox') el.checked = vals[k] === '1'; else el.value = vals[k];
      });
      if (vals && vals.amount) row.querySelector('[data-ramt]').value = vals.amount;
      return row;
    }
    function update() {
      var s = sum(), rest = r2(left - s), list = all(), gcVal = 0, gcBonus = 0, api = 0;
      list.forEach(function (row) {
        var a = amt(row), kind = row.getAttribute('data-kind');
        if (kind === 'giftcard') { var b = r2(a * bonus / 100); gcVal += a + b; gcBonus += b; var c = row.querySelector('[data-gc-calc]'); if (c) c.textContent = bonus > 0 && a > 0 ? 'Η κάρτα παίρνει ' + fmt(a + b) + ' (με μπόνους ' + fmt(b) + ')' : ''; }
        var man = row.querySelector('[data-manual]'); if (kind === 'api' && man && !man.checked) api++;
        var note = row.querySelector('[data-api-note]'); if (note && man) note.hidden = man.checked;
        row.classList.toggle('zero', a <= 0);
      });
      pf.querySelector('[data-sum]').textContent = fmt(s);
      var rl = pf.querySelector('[data-rest-l]');
      rl.className = rest < -0.004 ? 'bad' : (rest > 0.004 ? 'warn' : 'ok');
      rl.textContent = rest < -0.004 ? 'Πάνω από το υπόλοιπο κατά ' + fmt(-rest) : (rest > 0.004 ? 'Μένουν ' + fmt(rest) + ' για αργότερα' : '✓ Καλύπτεται όλο το ποσό');
      var bar = pf.querySelector('[data-alloc-bar]'); bar.style.width = Math.min(100, left > 0 ? 100 * s / left : 0) + '%'; bar.className = rest < -0.004 ? 'bad' : (rest > 0.004 ? '' : 'ok');
      pf.querySelector('[data-gc-total]').textContent = gcBonus > 0 ? 'Μπόνους gift card ' + fmt(gcBonus) + ' (σύνολο σε κάρτες ' + fmt(gcVal) + ')' : '';
      pf.querySelector('[data-even]').hidden = list.length < 2;
      var n = list.filter(function (row) { return amt(row) > 0; }).length, go = pf.querySelector('[data-pay-go]');
      go.disabled = !n || rest < -0.004;
      pf.querySelector('[data-pay-l]').textContent = !n ? 'Συμπληρώστε ποσό' : 'Επιστροφή ' + fmt(s) + (n > 1 ? ' με ' + n + ' τρόπους' : ' · ' + list.filter(function (row) { return amt(row) > 0; })[0].querySelector('.rt-row-h b').textContent) + (api ? ' (API)' : '');
      pf.querySelectorAll('[data-add]').forEach(function (b) { b.classList.toggle('on', !!rows.querySelector('[data-method="' + b.getAttribute('data-add') + '"]')); });
    }
    pf.addEventListener('click', function (e) {
      var a = e.target.closest('[data-add]');
      if (a) {
        var code = a.getAttribute('data-add'), ex = rows.querySelector('[data-method="' + code + '"]'), rest = r2(left - sum());
        if (ex) { if (rest > 0) ex.querySelector('[data-ramt]').value = str(amt(ex) + rest); ex.querySelector('[data-ramt]').focus(); }
        else {
          // Αν όλο το ποσό είναι ήδη σε έναν τρόπο, ο νέος παίρνει τα μισά από αυτόν
          var one = all().length === 1 && rest <= 0.004 ? all()[0] : null, give = rest > 0.004 ? rest : 0;
          if (one) { give = r2(amt(one) / 2); one.querySelector('[data-ramt]').value = str(amt(one) - give); }
          var row = addRow(code, give); if (row) { var f = row.querySelector('.rt-row-f input:not([type=hidden]):not([type=checkbox])'); (give > 0 && f ? f : row.querySelector('[data-ramt]')).focus(); }
        }
        update(); return;
      }
      var rs = e.target.closest('[data-rest]');
      if (rs) { var row2 = rs.closest('[data-row]'); row2.querySelector('[data-ramt]').value = str(Math.max(0, left - sum(row2))); update(); return; }
      var d = e.target.closest('[data-del-row]');
      if (d) { d.closest('[data-row]').remove(); if (all().length === 1) all()[0].querySelector('[data-ramt]').value = str(left); update(); return; }
      if (e.target.closest('[data-even]')) {
        var list = all(), each = Math.floor(left / list.length * 100) / 100;
        list.forEach(function (row, i) { row.querySelector('[data-ramt]').value = str(i === list.length - 1 ? left - each * (list.length - 1) : each); }); update(); return;
      }
      var gcb = e.target.closest('[data-gc-check]'); if (gcb) check(gcb.closest('[data-row]'));
    });
    pf.addEventListener('input', function (e) {
      if (e.target.matches('[data-ramt]')) update();
      if (e.target.matches('[data-iban]')) { var ib = e.target, m = ib.parentNode.querySelector('[data-iban-msg]'), v = ib.value.replace(/\s+/g, ''); m.textContent = v.length < 15 ? '' : (ibanOk(v) ? '✓ Έγκυρο IBAN' : '✗ Λάθος IBAN'); m.className = v.length < 15 ? 'muted' : (ibanOk(v) ? 'ok' : 'bad'); }
    });
    pf.addEventListener('change', function (e) { if (e.target.matches('[data-gc-code]')) check(e.target.closest('[data-row]')); update(); });
    function ibanOk(v) { v = v.replace(/\s+/g, '').toUpperCase(); if (!/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/.test(v)) return false; if (v.slice(0, 2) === 'GR' && v.length !== 27) return false; var s = (v.slice(4) + v.slice(0, 4)).replace(/[A-Z]/g, function (c) { return c.charCodeAt(0) - 55; }), m = 0; for (var i = 0; i < s.length; i += 7) m = +(m + s.substr(i, 7)) % 97; return m === 1; }
    function check(row) {
      var gc = row.querySelector('[data-gc-code]'), gm = row.querySelector('[data-gc-msg]'), greg = row.querySelector('[data-gc-reg]');
      if (!gc || !gc.value.trim()) return;
      fetch('/m/returns/giftcards/lookup?code=' + encodeURIComponent(gc.value.trim()), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
        if (j.found) { gm.className = j.state === 'blocked' ? 'bad' : 'ok'; gm.textContent = j.code + ' · υπόλοιπο ' + j.balance + (j.customer ? ' · ' + j.customer : '') + (j.state === 'blocked' ? ' · μπλοκαρισμένη' : (j.state === 'expired' ? ' · έληξε (ανανεώνεται)' : '')); greg.hidden = true; }
        else { gm.className = 'warn'; gm.textContent = 'Δεν βρέθηκε στο μητρώο.'; greg.hidden = false; }
      });
    }
    pf.addEventListener('submit', function (e) {
      all().forEach(function (row) { if (amt(row) <= 0) row.remove(); });
      var apis = all().filter(function (row) { var m = row.querySelector('[data-manual]'); return row.getAttribute('data-kind') === 'api' && m && !m.checked; });
      var lines = all().map(function (row) { return '• ' + row.querySelector('.rt-row-h b').textContent + ' ' + fmt(amt(row)); }).join('\n');
      if (!confirm('Επιστροφή χρημάτων ' + fmt(sum()) + ':\n' + lines + (apis.length ? '\n\nΗ επιστροφή μέσω API κινεί χρήματα και δεν αναιρείται.' : ''))) { e.preventDefault(); update(); return; }
      pf.querySelector('[data-pay-go]').disabled = true;
    });
    JSON.parse(pf.getAttribute('data-init') || '[]').forEach(function (v) { addRow(v.method, num(v.amount), v); });
    var err = pf.getAttribute('data-err'); if (err !== '' && all()[+err]) all()[+err].classList.add('err');
    update();
  }
})();
</script>
