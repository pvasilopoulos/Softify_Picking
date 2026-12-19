<?php
/** @var array $board από Shortage::board() */
use App\Services\Shortage as SH;
use App\Services\StockFix as SF;

$GROUPS = [
    'decide' => ['bad', 'Χρειάζονται απόφαση', 'Έλλειψη στο picking· η Εκτέλεση περιμένει.'],
    'reply'  => ['info', 'Περιμένουν απάντηση πελάτη', 'Πρόταση αντικατάστασης· όταν αλλάξει η παραγγελία στο SoftOne, φεύγει από εδώ.'],
    'wait'   => ['warn', 'Σε αναμονή αποθέματος', 'Θα μπουν σε picking όταν έρθει απόθεμα.'],
    'ship'   => ['brand', 'Μερική αποστολή προς εκτέλεση', 'Αποφασίστηκε· εκτελούνται με ό,τι μαζεύτηκε.'],
    'back'   => ['', 'Υπόλοιπα παραγγελιών', 'Το υπόλοιπο μετά από μερική αποστολή, ξανά στις εκκρεμείς.'],
    'close'  => ['bad', 'Υπόλοιπα προς κλείσιμο στο SoftOne', 'Ακύρωση υπολοίπου: κλείστε τις γραμμές στο SoftOne.'],
];
$total = array_sum(array_map('count', $board));
$pol = SH::policy();
?>
<section class="card sh-board" id="orders">
  <div class="card-h"><?= icon('orders', 16) ?> Παραγγελίες με έλλειψη <span class="muted"><?= $total ?></span>
    <span class="grow"></span><small class="muted">Πολιτική: <?= e(['ask' => 'αποφασίζει ο υπεύθυνος', 'partial' => 'μερική αποστολή αυτόματα', 'wait' => 'αναμονή αυτόματα'][$pol]) ?></small></div>
  <?php if (!$total): ?>
    <div class="sh-none muted"><?= icon('check', 16) ?> Καμία παραγγελία με έλλειψη αυτή τη στιγμή.</div>
  <?php else: ?>
  <div class="sh-groups">
    <?php foreach ($GROUPS as $k => [$tone, $title, $hint]): if (!$board[$k]) { continue; } ?>
    <div class="sh-grp">
      <div class="sh-gh"><span class="badge <?= $tone ?>"><?= count($board[$k]) ?></span><b><?= e($title) ?></b><small class="muted"><?= e($hint) ?></small></div>
      <ul>
        <?php foreach ($board[$k] as $o): ?>
        <li><a href="/shortages/<?= (int) $o['findoc'] ?>?back=<?= rawurlencode('/issues#orders') ?>">
          <b class="mono"><?= e($o['fincode']) ?></b>
          <span class="sh-cu"><?= e($o['customer_name'] ?: '—') ?><?php if ($o['batch'] && $o['status'] === 'batched'): ?> <small class="muted">· <?= e($o['batch']) ?> T<?= (int) $o['tote'] ?></small><?php endif; ?></span>
          <span class="sh-n"><?php if ((float) $o['short'] > 0): ?><span class="bad-t">−<?= SF::q((float) $o['short']) ?></span> / <?= SF::q((float) $o['qty']) ?><?php else: ?><?= SF::q((float) $o['qty']) ?> τεμ.<?php endif; ?></span>
          <?php if (in_array($k, ['reply', 'wait', 'ship'], true)): ?><span class="badge <?= $o['msg_at'] ? 'ok' : 'warn' ?>"><?= $o['msg_at'] ? 'ενημερώθηκε' : 'χωρίς ενημέρωση' ?></span>
          <?php elseif ($k === 'back'): ?><span class="badge <?= $o['availability'] === 'full' ? 'ok' : '' ?>"><?= $o['availability'] === 'full' ? 'διαθέσιμη' : 'χωρίς απόθεμα' ?></span><?php else: ?><span></span><?php endif; ?>
          <small class="muted" title="<?= e(dt($o['short_at'] ?: $o['trndate'])) ?>"><?= e(ago($o['short_at'] ?: $o['trndate'])) ?></small>
        </a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
