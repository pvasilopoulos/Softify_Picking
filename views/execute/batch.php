<?php
use App\Carriers\Carriers;
use App\Core\App;
use App\Services\Execute;

$cfg = Carriers::config();
$M = \App\Services\ItemFields::money();
$data = [];
$pieces = 0.0;
// Αύξων αριθμός (1, 2, 3…) με τη σειρά τελάρου· ίδιος με το picking list
$seqMap = \App\Services\PickList::seqMap($orders);
$sharedTote = count(array_unique(array_map(static fn($o) => (int) $o['tote'], $orders))) < count($orders);
foreach ($orders as $o) {
    $ls = $lines[$o['findoc']] ?? [];
    $v = $vouchers[$o['findoc']] ?? null;
    $cc = Carriers::forOrder($o);
    $shortQ = array_sum(array_map(static fn($l) => (float) $l['qty_short'], $ls));
    $data[] = [
        'findoc' => (int) $o['findoc'], 'fincode' => $o['fincode'], 'tote' => (int) $o['tote'], 'seq' => $seqMap[(string) $o['fincode']] ?? 0, 'status' => $o['status'], 'packed' => !empty($o['packed_at']), 'picked' => array_sum(array_map(static fn($l) => (float) $l['qty_picked'], $ls)),
        'doc' => $o['erp_doc'], 'hasErpId' => !empty($o['erp_findoc']), 'date' => dt($o['trndate']),
        'customer' => $o['customer_name'], 'zip' => $o['ship_zip'], 'cityName' => $o['ship_city'], 'city' => trim($o['ship_zip'] . ' ' . $o['ship_city']),
        'address' => $o['ship_address'], 'phone' => $o['phone'], 'email' => $o['email'],
        'courier' => $o['courier_name'], 'payment' => $o['payment_name'], 'comments' => $o['comments'], 'priority' => (int) $o['priority'],
        'total' => $M ? round(array_sum(array_map(static fn($l) => (float) $l['lineval'], $ls)), 2) : null,
        'job' => $jobs[$o['findoc']] ?? null,
        'carrier' => $cc, 'carrierName' => $cc ? Carriers::name($cc) : null, 'carrierMode' => $cc ? $cfg[$cc]['mode'] : null, 'carrierOverride' => !empty($o['carrier']) && !$v,
        'voucher' => $o['voucher'], 'vsrc' => $v['source'] ?? null, 'vparcels' => $v ? (int) $v['parcels'] : null, 'vweight' => $v['weight'] ?? null,
        'cod' => $M ? (float) $o['cod_amount'] : ((float) $o['cod_amount'] > 0 ? 1 : 0), 'locker' => $o['locker_id'], 'parcels' => max(1, (int) ($o['parcels'] ?? 1)),
        'history' => $history[(string) $o['findoc']] ?? [],
        'short' => $shortQ, 'decision' => $o['short_decision'], 'decisionLabel' => $o['short_decision'] ? (\App\Services\Shortage::DECISIONS[$o['short_decision']][0] ?? null) : null,
        'needsDecision' => \App\Services\Shortage::blocks($o, $shortQ),
        'lines' => array_map(static function ($l) use ($o, &$pieces, $M) {
            $q = Execute::qty($o, $l);
            $pieces += $q;
            return ['id' => (int) $l['id'], 'name' => $l['item_name'], 'code' => $l['item_code'], 'barcode' => $l['barcode'], 'color' => $l['color'], 'size' => $l['size'],
                'var' => trim(($l['color'] ?? '') . ' · ' . ($l['size'] ?? ''), ' ·'), 'img' => \App\Services\ItemImages::url($l), 'price' => $M ? (float) $l['price'] : null,
                'bin' => $l['bin'], 'qty' => $q, 'alloc' => (float) $l['qty_alloc'], 'checked' => (float) $l['qty_checked'], 'short' => (float) $l['qty_short']];
        }, $ls),
    ];
}
$printAfter = (string) App::config('app.print_after', 'label');
$js = [
    'orders' => $data, 'sharedTote' => $sharedTote, 'pulse' => max(3, min(15, \App\Services\Live::seconds())), 'requireCheck' => Execute::requireCheck(), 'convertMode' => Execute::convertMode(), 'strict' => Execute::reserveMode() === 'strict',
    'auto' => ['voucher' => (bool) App::config('app.voucher_on_execute', true), 'label' => in_array($printAfter, ['label', 'both'], true),
        'slip' => in_array($printAfter, ['slip', 'both'], true), 'doc' => (bool) App::config('app.print_doc', false)],
    'carriers' => Carriers::enabled(), 'open' => $b['status'] === 'open', 'batchId' => (int) $b['id'], 'canDecide' => can('stock.issues'), 'canEdit' => \App\Core\Modules::on('orderedit') && can('orderedit.use'),
    'fields' => \App\Services\ItemFields::forJs('execute'),
];
?>
<div class="topbar">
  <?= back_btn('/execute') ?>
  <div><h1 class="mono" style="font-family:inherit">Batch <?= e($b['code']) ?></h1><div class="sub"><?= e($b['user_name'] ?: '—') ?> · <?= e(dt($b['created_at'])) ?> · <?= $b['picked_at'] ? 'συλλέχθηκε με scan ' . e(dt($b['picked_at'])) : 'picking εκτός συστήματος' ?> · <?= Execute::convertMode() === 'batch' ? 'μετασχηματισμός στο τέλος του batch' : 'μετασχηματισμός ανά παραγγελία' ?></div></div>
  <div class="grow"></div>
  <a class="btn sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank"><?= icon('printer', 15) ?> Picking list</a>
  <a class="btn sm" href="/print/batch/<?= (int) $b['id'] ?>/labels" target="_blank"><?= icon('truck', 15) ?> Όλες οι ετικέτες</a>
  <?php if ($b['status'] === 'open' && can('picking.run') && !$b['picked_at']): ?><a class="btn sm" href="/pick/<?= (int) $b['id'] ?>"><?= icon('scan', 15) ?> Picking με scan</a><?php endif; ?>
  <?php if ($b['status'] === 'open'): ?>
    <details class="xmore"><summary class="btn sm" title="Περισσότερες ενέργειες">⋯</summary><div class="xmore-m">
      <form method="post" action="/execute/batch/<?= (int) $b['id'] ?>/release" onsubmit="return confirm('Οι παραγγελίες που δεν εκτελέστηκαν (και δεν έχουν συσκευαστεί) επιστρέφουν στις εκκρεμείς. Συνέχεια;')"><?= csrf_field() ?><button class="xm-item bad"><?= icon('undo', 15) ?><span><b>Αποδέσμευση υπολοίπων</b><small>Όσες δεν εκτελέστηκαν/συσκευάστηκαν επιστρέφουν στις εκκρεμείς</small></span></button></form>
    </div></details>
  <?php endif; ?>
</div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="card xhead">
    <div class="xprog"><span class="num"><b data-done>0</b><span>/<?= count($data) ?></span></span>
      <div class="xprog-m"><div class="xseg" data-seg></div>
        <div class="xleg"><span><i class="s-ex"></i>SoftOne</span><span><i class="s-pk"></i>συσκευασμένες</span><span><i class="s-vo"></i>voucher</span><span><i class="s-er"></i>σφάλμα</span><em data-eta></em></div></div>
      <b class="xpct num" data-pct>0%</b></div>
    <div class="xkpis" data-kpis></div>
    <?php $kb = \App\Services\Shortcuts::config(); if ($kb['rules']['enabled'] && $kb['rules']['hints']): $pk = static fn($k) => e(strtr($k, ['ArrowDown' => '↓', 'ArrowUp' => '↑', 'Space' => 'Κενό'])); ?>
    <div class="xkeys">
      <?php foreach (['run' => 'εκτέλεση', 'voucher' => 'voucher', 'label' => 'ετικέτα', 'slip' => 'δελτίο', 'softone' => 'SoftOne', 'doc' => 'απόδειξη', 'check' => 'scan', 'unbatch' => 'αποδέσμευση'] as $ka => $kl): if ($kb['keys'][$ka] === '') { continue; } ?><span><kbd><?= $pk($kb['keys'][$ka]) ?></kbd> <?= e($kl) ?></span><?php endforeach; ?>
      <?php if ($kb['keys']['prev'] !== '' || $kb['keys']['next'] !== ''): ?><span><?php if ($kb['keys']['prev'] !== ''): ?><kbd><?= $pk($kb['keys']['prev']) ?></kbd><?php endif; ?><?php if ($kb['keys']['next'] !== ''): ?><kbd><?= $pk($kb['keys']['next']) ?></kbd><?php endif; ?> επιλογή</span><?php endif; ?>
      <?php if ($kb['keys']['help'] !== ''): ?><button type="button" class="xkeys-more" onclick="KB.help()"><kbd><?= $pk($kb['keys']['help']) ?></kbd> όλες</button><?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <div class="card conv-bar" id="convBar" hidden></div>

  <div class="queue">
    <div class="card qlist">
      <div class="qtools" data-qtools>
        <label class="qsearch"><span>⌕</span><input type="search" data-qsearch data-autofocus-key="/" placeholder="Παραγγελία, πελάτης, SKU, voucher, T…" autocomplete="off" aria-label="Αναζήτηση στο batch"></label>
        <div class="qsel"><select class="select sm" data-qcarrier aria-label="Μεταφορέας"></select>
        <select class="select sm" data-qsort aria-label="Σειρά"><option value="tote">Σειρά: τελάρο</option><option value="status">Σειρά: κατάσταση</option><option value="carrier">Σειρά: μεταφορέας</option><option value="pieces">Σειρά: τεμάχια</option><option value="value">Σειρά: αξία</option><option value="date">Σειρά: ημερομηνία</option></select></div>
      </div>
      <div class="qtabs" data-qtabs>
        <button data-f="all" class="on">Όλες</button><button data-f="todo">Εκκρεμούν</button><button data-f="done">Έτοιμες</button><button data-f="err">Σφάλματα</button>
      </div>
      <div id="queue"></div>
    </div>
    <div class="card exec-card" id="current"></div>
  </div>
</div>
<script>window.BATCH = <?= json_encode($js, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= asset('exec.js') ?>" defer></script>
