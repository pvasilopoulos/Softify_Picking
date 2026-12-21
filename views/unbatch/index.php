<?php
/**
 * Μαζική αποδέσμευση παραγγελιών από τα pickings.
 * @var string $text @var string $reason @var ?list<array> $rows (έλεγχος) @var ?array $last (αποτέλεσμα) @var int $max
 */
$q = static fn($v) => qty((float) $v);
$okRows = $rows ? array_values(array_filter($rows, static fn($r) => $r['ok'])) : [];
$picked = array_sum(array_column($okRows, 'picked'));
?>
<div class="topbar">
  <div><h1>Αποδέσμευση παραγγελιών</h1><div class="sub">Οι παραγγελίες βγαίνουν από το picking και επιστρέφουν στις εκκρεμείς · οι συλλεγμένες ποσότητες μηδενίζονται</div></div>
</div>
<div class="content ub">
  <?= partial('partials/flashes') ?>

  <?php if ($last): ?>
    <section class="card">
      <div class="card-h"><?= icon('check', 16) ?> Αποτέλεσμα
        <span class="muted"><?= e(dt($last['at'], 'd/m H:i')) ?><?= $last['reason'] !== '' ? ' · αιτία: ' . e($last['reason']) : '' ?></span>
        <span class="grow"></span>
        <span class="badge ok"><?= count($last['released']) ?> αποδεσμεύτηκαν</span>
        <?php if ($last['failed']): ?><span class="badge bad"><?= count($last['failed']) ?> όχι</span><?php endif; ?>
      </div>
      <?= partial('unbatch/_rows', ['rows' => array_merge($last['released'], $last['failed']), 'done' => true]) ?>
    </section>

    <section class="card">
      <div class="card-h"><?= icon('box', 16) ?> Επιστροφή στο ράφι
        <span class="muted"><?= count($last['returns']) ?> είδη · <?= $q(array_sum(array_column($last['returns'], 'qty'))) ?> τεμ.</span>
        <span class="grow"></span>
        <?php if ($last['returns']): ?><a class="btn sm" href="/unbatch/print" target="_blank"><?= icon('printer', 15) ?> Εκτύπωση λίστας</a><?php endif; ?>
      </div>
      <?php if (!$last['returns']): ?>
        <p class="ub-empty muted">Καμία από τις παραγγελίες δεν είχε συλλεγμένα τεμάχια· δεν χρειάζεται επιστροφή.</p>
      <?php else: ?>
        <div class="tbl-wrap"><table class="tbl compact">
          <thead><tr><th>Θέση</th><th>Είδος</th><th>Χρώμα / μέγεθος</th><th>SKU</th><th>Από τελάρο · παραγγελία</th><th class="r">Τεμ.</th></tr></thead>
          <tbody>
          <?php foreach ($last['returns'] as $l): ?>
            <tr><td><b><?= $l['bin'] !== '' ? e($l['bin']) : '—' ?></b></td><td><?= e($l['name'] ?: $l['code']) ?></td>
              <td><?= e(trim($l['color'] . ' · ' . $l['size'], ' ·')) ?></td><td class="mono"><?= e($l['code']) ?></td>
              <td class="muted"><?= e(implode(', ', $l['from'])) ?></td><td class="r"><b class="num"><?= $q($l['qty']) ?></b></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </section>
  <?php endif; ?>

  <section class="card">
    <div class="card-h"><?= icon('undo', 16) ?> Παραγγελίες προς αποδέσμευση</div>
    <form method="post" action="/unbatch/check" class="ub-form">
      <?= csrf_field() ?>
      <label class="ub-l">Αριθμοί παραγγελίας ή FINDOC
        <textarea class="input mono" name="codes" rows="4" required placeholder="π.χ. 1394085, 1411293, 1410138" autofocus><?= e($text) ?></textarea>
        <small class="muted">Χωρίστε με κόμμα, κενό ή νέα γραμμή· μπορείτε να επικολλήσετε στήλη από Excel ή να σκανάρετε. Έως <?= (int) $max ?> τη φορά.</small>
      </label>
      <label class="ub-l">Αιτία <span class="muted">(προαιρετικά, γράφεται στο ιστορικό)</span>
        <input class="input" name="reason" maxlength="200" value="<?= e($reason) ?>" placeholder="π.χ. ακύρωση πελάτη, αλλαγή διεύθυνσης">
      </label>
      <div><button class="btn primary"><?= icon('search', 16) ?> Έλεγχος</button></div>
    </form>
  </section>

  <?php if ($rows !== null): ?>
    <section class="card">
      <div class="card-h"><?= icon('orders', 16) ?> Τι θα γίνει
        <span class="grow"></span>
        <span class="badge ok"><?= count($okRows) ?> θα αποδεσμευτούν</span>
        <?php if (count($rows) > count($okRows)): ?><span class="badge bad"><?= count($rows) - count($okRows) ?> όχι</span><?php endif; ?>
      </div>
      <?= partial('unbatch/_rows', ['rows' => $rows, 'done' => false]) ?>
      <?php if ($okRows): ?>
        <form method="post" action="/unbatch" class="ub-go" onsubmit="return confirm(<?= e(json_encode('Αποδέσμευση ' . count($okRows) . (count($okRows) === 1 ? ' παραγγελίας' : ' παραγγελιών') . ' από το picking;' . ($picked > 0 ? "\nΤα " . $q($picked) . ' συλλεγμένα τεμάχια πρέπει να επιστρέψουν στο ράφι.' : ''), JSON_UNESCAPED_UNICODE)) ?>)">
          <?= csrf_field() ?>
          <input type="hidden" name="codes" value="<?= e(implode(',', array_column($okRows, 'token'))) ?>">
          <input type="hidden" name="reason" value="<?= e($reason) ?>">
          <?php if ($picked > 0): ?><span class="muted"><?= icon('info', 15) ?> <?= $q($picked) ?> τεμ. είναι ήδη συλλεγμένα· μετά θα δείτε τη λίστα επιστροφής στο ράφι.</span><?php endif; ?>
          <span class="grow"></span>
          <button class="btn primary"><?= icon('undo', 16) ?> Αποδέσμευση <?= count($okRows) ?> <?= count($okRows) === 1 ? 'παραγγελίας' : 'παραγγελιών' ?></button>
        </form>
      <?php else: ?>
        <p class="ub-empty muted">Καμία παραγγελία δεν μπορεί να αποδεσμευτεί· δείτε την αιτία σε κάθε γραμμή.</p>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
