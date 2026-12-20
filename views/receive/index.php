<?php
/**
 * Παραλαβή εμπορευμάτων: ανοιχτές παραγγελίες σε προμηθευτή + πρόσφατες παραλαβές.
 * @var array $po @var list<array> $recent @var array<int,int> $busy @var ?string $blocker
 */
use App\Services\Receiving;

$q = static fn($v) => qty((float) $v);
$list = $po['list'];
?>
<div class="topbar">
  <div><h1>Παραλαβή</h1><div class="sub">Παραγγελίες σε προμηθευτή από το SoftOne<?= $po['at'] ? ' · ενημέρωση ' . e(ago((string) $po['at'])) : '' ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="/receive?refresh=1"><?= icon('sync', 16) ?><span class="t-hide"> Ανανέωση</span></a>
</div>
<div class="content rc">
  <?= partial('partials/flashes') ?>
  <?php if ($po['error']): ?><div class="flash error"><?= icon('alert', 17) ?><span><?= e($po['error']) ?></span></div><?php endif; ?>
  <?php if ($blocker && can('receive.send')): ?><div class="flash info"><?= icon('info', 17) ?><span>Μπορείτε να σαρώσετε· για την καταχώριση στο SoftOne: <?= e($blocker) ?></span></div><?php endif; ?>

  <form class="rc-find" onsubmit="return rcFind(this)">
    <?= icon('scan', 18) ?><input class="input" id="rcFind" placeholder="Σαρώστε ή γράψτε αριθμό παραγγελίας / προμηθευτή" autocomplete="off" autofocus>
  </form>

  <div class="rc-pos" id="rcPos">
    <?php foreach ($list as $p): $open = array_sum(array_column($p['lines'], 'qty_open')); $rid = $busy[$p['findoc']] ?? null; ?>
      <form method="post" action="/receive/start" class="rc-po" data-s="<?= e(mb_strtolower($p['fincode'] . ' ' . $p['supplier'] . ' ' . $p['findoc'])) ?>">
        <?= csrf_field() ?><input type="hidden" name="po" value="<?= (int) $p['findoc'] ?>">
        <button class="rc-po-b">
          <span class="rc-po-h"><b class="mono"><?= e($p['fincode']) ?></b><?php if ($rid): ?><span class="badge info">σε εξέλιξη</span><?php endif; ?></span>
          <span class="rc-po-s"><?= e($p['supplier'] ?: '—') ?></span>
          <span class="rc-po-m muted"><?= $p['date'] ? e(dt((string) $p['date'], 'd/m')) . ' · ' : '' ?><?= count($p['lines']) ?> γραμμές · <b><?= $q($open) ?></b> τεμ.</span>
        </button>
      </form>
    <?php endforeach; ?>
    <?php if (!$list && !$po['error']): ?><div class="empty"><?= icon('check', 22) ?><div>Δεν υπάρχουν ανοιχτές παραγγελίες σε προμηθευτή.</div></div><?php endif; ?>
  </div>

  <?php if ($recent): ?>
  <section class="card rc-recent">
    <div class="card-h"><?= icon('clock', 17) ?> Πρόσφατες παραλαβές</div>
    <div class="tbl-wrap"><table class="tbl">
      <thead><tr><th>Παραγγελία</th><th class="t-hide">Προμηθευτής</th><th class="num">Τεμ.</th><th>Κατάσταση</th><th class="t-hide">Παραστατικό</th><th class="t-hide">Από</th></tr></thead>
      <tbody>
      <?php foreach ($recent as $r): [$tone, $lbl] = Receiving::STATUS[$r['status']] ?? ['', $r['status']]; ?>
        <tr onclick="location='/receive/<?= (int) $r['id'] ?>'" class="clickable">
          <td><b class="mono"><?= e((string) $r['po_fincode']) ?></b><div class="muted small"><?= e(ago((string) $r['created_at'])) ?></div></td>
          <td class="t-hide"><?= e((string) $r['supplier']) ?></td>
          <td class="num"><b><?= $q($r['recv']) ?></b><span class="muted">/<?= $q($r['expected']) ?></span></td>
          <td><span class="badge <?= $tone ?>"><?= e($lbl) ?></span></td>
          <td class="t-hide mono"><?= e((string) ($r['doc'] ?? '')) ?></td>
          <td class="t-hide muted"><?= e((string) ($r['user_name'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <?php endif; ?>
</div>
<script>
function rcFind(f) {
  var v = document.getElementById('rcFind').value.trim().toLowerCase();
  var hits = Array.prototype.filter.call(document.querySelectorAll('.rc-po'), function (p) { var on = !v || p.dataset.s.indexOf(v) >= 0; p.hidden = !on; return on; });
  if (v && hits.length === 1) { hits[0].submit(); }
  return false;
}
document.getElementById('rcFind').addEventListener('input', function () { var v = this.value.trim().toLowerCase(); document.querySelectorAll('.rc-po').forEach(function (p) { p.hidden = v && p.dataset.s.indexOf(v) < 0; }); });
</script>
