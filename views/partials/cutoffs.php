<?php
/**
 * Αναχωρήσεις courier: αντίστροφη μέτρηση και παραγγελίες που δεν είναι ακόμη έτοιμες, ανά μεταφορέα.
 * Ανανεώνεται κάθε 30″ στη σελίδα (data-co-at = ώρα αναχώρησης, data-now = ώρα server).
 */
use App\Services\Cutoff;

$board = Cutoff::board();
if (!$board) {
    return;
}
$now = time();
?>
<div class="co-board" data-co-board data-now="<?= $now ?>" data-buf="<?= Cutoff::buffer() ?>">
  <?php foreach ($board as $b): ?>
  <div class="co-c <?= e($b['tone']) ?>" data-co-at="<?= $b['today'] ? (int) $b['at'] : '' ?>" data-co-pending="<?= $b['pending'] ?>"
       title="<?= e($b['name']) ?> · αναχώρηση <?= e($b['time']) ?> · <?= $b['todo'] ?> για picking · <?= $b['picking'] ?> σε picking · <?= $b['packed'] ?> συσκευασμένες · <?= $b['sent'] ?> έφυγαν σήμερα">
    <div class="co-t"><?= icon('truck', 15) ?><b><?= e($b['name']) ?></b><span class="co-time mono"><?= e($b['time']) ?></span></div>
    <div class="co-left" data-co-left><?= e(Cutoff::label($b, $now)) ?></div>
    <div class="co-n">
      <?php if ($b['pending']): ?><span class="co-p"><b><?= $b['pending'] ?></b> δεν έχουν μαζευτεί</span><?php elseif ($b['today']): ?><span class="co-ok">✓ όλες μαζεμένες</span><?php endif; ?>
      <?php if ($b['packed']): ?><span><b><?= $b['packed'] ?></b> για εκτέλεση</span><?php endif; ?>
      <?php if ($b['sent']): ?><span class="muted"><?= $b['sent'] ?> έφυγαν</span><?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
