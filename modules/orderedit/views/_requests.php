<?php
/**
 * Λίστα αιτημάτων αλλαγής με τα πεδία τους.
 * @var list<array> $rows @var bool $showOrder @var string $back @var array $byMl (γραμμές ανά mtrlines, προαιρετικά)
 */
use Modules\Orderedit\Edits;

$me = (int) \App\Core\Auth::id();
$canApprove = can('orderedit.approve');
$selfOk = Edits::canSelfApprove();
$byMl ??= [];
?>
<div class="oe-reqs">
<?php foreach ($rows as $r): [$tone, $label] = Edits::STATUS[$r['status']] ?? ['', $r['status']];
    $mine = (int) $r['user_id'] === $me;
    $pending = in_array($r['status'], ['approval', 'conflict'], true); ?>
  <article class="oe-req s-<?= e($r['status']) ?>" data-q="<?= e(mb_strtolower(($r['fincode'] ?? '') . ' ' . $r['findoc'] . ' ' . ($r['customer_name'] ?? '') . ' ' . ($r['user_name'] ?? ''))) ?>">
    <header>
      <span class="badge <?= $tone ?>"><?= e($label) ?></span>
      <?php if (!empty($r['local_at']) && $r['status'] !== 'local'): ?><span class="badge info" title="Εφαρμόστηκε στην εφαρμογή <?= e(dt($r['local_at'], 'd/m/Y H:i')) ?> χωρίς επιβεβαίωση SoftOne">ισχύει τοπικά</span><?php endif; ?>
      <?php if ($showOrder): ?><a class="oe-ord" href="/orders/<?= (int) $r['findoc'] ?>/edit?back=<?= rawurlencode('/m/orderedit') ?>"><b class="num"><?= e((string) ($r['fincode'] ?: $r['findoc'])) ?></b></a>
        <span class="muted"><?= e((string) ($r['customer_name'] ?? '')) ?></span><?php endif; ?>
      <span class="grow"></span>
      <span class="muted" title="<?= e(dt($r['created_at'], 'd/m/Y H:i:s')) ?>"><?= e((string) ($r['user_name'] ?? '—')) ?> · <?= e(dt($r['created_at'])) ?><?= $r['bulk'] ? ' · μαζική ' . e((string) $r['bulk']) : '' ?></span>
    </header>
    <table class="oe-items">
      <?php foreach ($r['items'] as $i): [$fl, $old, $new] = Edits::describe($i, $byMl); ?>
        <tr><th><?= e($fl) ?><?= $i['approval'] ? ' <em class="badge warn sm">έγκριση</em>' : '' ?></th><td class="muted oe-old"><?= nl2br(e($old)) ?></td><td class="muted">→</td><td class="oe-new"><?= nl2br(e($new)) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php if ($r['reason']): ?><p class="oe-why"><?= icon('info', 13) ?> <?= e((string) $r['reason']) ?></p><?php endif; ?>
    <?php if ($r['error'] && in_array($r['status'], ['conflict', 'failed', 'uncertain', 'cancelled'], true)): ?><p class="oe-errline"><?= icon('alert', 13) ?> <?= nl2br(e((string) $r['error'])) ?></p><?php endif; ?>
    <?php if ($r['decided_at'] && in_array($r['status'], ['done', 'rejected', 'cancelled', 'failed', 'uncertain'], true) && $r['decided_name']): ?>
      <p class="muted oe-dec"><?= $r['status'] === 'rejected' ? 'Απορρίφθηκε' : ($r['status'] === 'cancelled' ? 'Ακυρώθηκε' : 'Εγκρίθηκε') ?> από <?= e((string) $r['decided_name']) ?> · <?= e(dt($r['decided_at'])) ?><?= $r['decision_note'] ? ' · ' . e((string) $r['decision_note']) : '' ?></p>
    <?php endif; ?>
    <?php if ($r['status'] === 'done' && $r['sent_at']): ?><p class="muted oe-dec"><?= icon('check', 12) ?> Στο SoftOne · <?= e(dt($r['sent_at'])) ?></p><?php endif; ?>
    <?php if (in_array($r['status'], ['failed', 'uncertain'], true)): ?><p class="oe-dec"><a href="/soft1#jobs"><?= icon('database', 13) ?> Επίλυση στην οθόνη SoftOne</a></p><?php endif; ?>
    <?php if (($pending && $canApprove && (!$mine || $selfOk)) || (($pending || $r['status'] === 'failed') && ($mine || $canApprove))): ?>
      <footer>
        <?php if ($pending && $canApprove && (!$mine || $selfOk)): ?>
          <form method="post" action="/m/orderedit/<?= (int) $r['id'] ?>/approve?back=<?= rawurlencode($back) ?>" class="oe-dec-f">
            <?= csrf_field() ?><input class="input sm" name="note" maxlength="250" placeholder="Σημείωση (προαιρετικά)">
            <?php if ($r['status'] !== 'conflict'): ?><button class="btn sm primary"><?= icon('check', 14) ?> Έγκριση</button><?php endif; ?>
            <button class="btn sm" formaction="/m/orderedit/<?= (int) $r['id'] ?>/reject?back=<?= rawurlencode($back) ?>"><?= icon('x', 14) ?> Απόρριψη</button>
          </form>
        <?php endif; ?>
        <?php if (($pending || $r['status'] === 'failed') && ($mine || $canApprove)): ?>
          <form method="post" action="/m/orderedit/<?= (int) $r['id'] ?>/cancel?back=<?= rawurlencode($back) ?>" onsubmit="return confirm('Ακύρωση της αλλαγής; Η παραγγελία μένει όπως είναι.')">
            <?= csrf_field() ?><button class="btn sm ghost"><?= icon('undo', 14) ?> Ακύρωση</button>
          </form>
        <?php endif; ?>
        <?php if ($pending && $mine && !$selfOk && $canApprove): ?><span class="muted">Τη δική σας αλλαγή την εγκρίνει άλλος υπεύθυνος.</span><?php endif; ?>
      </footer>
    <?php endif; ?>
  </article>
<?php endforeach; ?>
</div>
