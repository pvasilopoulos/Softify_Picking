<?php
/**
 * Εισαγωγή αρχείου αντικαταβολών, βήμα 2: στήλες και προεπισκόπηση.
 * @var string $token @var array $meta @var list<list<string>> $rows @var array $det @var array $map @var ?array $res @var ?string $err
 * @var string $carrier @var string $paidOn @var array $carriers
 */
use App\Services\CodRecon;

$sel = static function (string $name, ?int $cur, array $cols, bool $optional = false): string {
    $h = '<select class="select" name="' . $name . '" onchange="this.form.submit()">' . ($optional ? '<option value="">— καμία (ημερομηνία πληρωμής πιο κάτω) —</option>' : '');
    foreach ($cols as $i => $c) {
        $h .= '<option value="' . $i . '"' . ($cur === $i ? ' selected' : '') . '>' . e($c) . '</option>';
    }
    return $h . '</select>';
};
$s = $res['sum'] ?? null;
?>
<div class="topbar">
  <div><h1>Εισαγωγή αρχείου αντικαταβολών</h1><div class="sub"><?= e($meta['name']) ?> · βήμα 2 από 2: ελέγξτε τις στήλες και το αποτέλεσμα πριν την καταχώριση</div></div>
  <div class="grow"></div><a class="btn ghost" href="/cod">Άκυρο</a>
</div>
<div class="content cod">
  <?= partial('partials/flashes') ?>
  <section class="card">
    <div class="card-h"><?= icon('columns', 16) ?> Στήλες του αρχείου<?php if ($det['matches']): ?> <span class="badge ok"><?= (int) $det['matches'] ?> γνωστά voucher στα πρώτα 300</span><?php endif; ?></div>
    <form class="fgrid" method="get" action="/cod/map/<?= e($token) ?>">
      <label class="f"><span>Αριθμός voucher</span><?= $sel('number', $map['number'], $det['cols']) ?></label>
      <label class="f"><span>Ποσό αντικαταβολής</span><?= $sel('amount', $map['amount'], $det['cols']) ?></label>
      <label class="f"><span>Ημερομηνία πληρωμής</span><?= $sel('date', $map['date'], $det['cols'], true) ?></label>
      <label class="f toggle"><input type="hidden" name="header" value="0"><input type="checkbox" name="header" value="1" <?= $map['header'] ? 'checked' : '' ?> onchange="this.form.submit()"><span><b>Η πρώτη γραμμή είναι επικεφαλίδες</b><small>Δεν μετράει ως εγγραφή</small></span></label>
      <input type="hidden" name="carrier" value="<?= e($carrier) ?>"><input type="hidden" name="paid_on" value="<?= e($paidOn) ?>">
    </form>
    <div class="tbl-wrap"><table class="tbl compact cod-prev">
      <tbody><?php foreach ($rows as $ri => $r): ?><tr class="<?= $ri === 0 && $map['header'] ? 'cod-hdr' : '' ?>"><?php foreach ($r as $ci => $c): ?><td class="<?= $ci === $map['number'] ? 'cod-cn' : ($ci === $map['amount'] ? 'cod-ca' : ($ci === $map['date'] ? 'cod-cd' : '')) ?>"><?= e(mb_substr($c, 0, 40)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
    </table></div>
    <p class="muted cod-hint">Χρώματα: <span class="cod-cn">αριθμός voucher</span> · <span class="cod-ca">ποσό</span> · <span class="cod-cd">ημερομηνία</span>. Γραμμές χωρίς αριθμό ή ποσό (σύνολα, υποσέλιδα) παραλείπονται.</p>
  </section>

  <?php if ($err): ?><div class="flash error"><?= icon('alert', 17) ?><span><?= e($err) ?></span></div><?php endif; ?>
  <?php if ($s): ?>
  <section class="card">
    <div class="card-h"><?= icon('check', 16) ?> Αποτέλεσμα (δεν έχει καταχωρηθεί ακόμη)</div>
    <div class="cod-sum">
      <div><small>Γραμμές</small><b class="num"><?= (int) $s['lines'] ?></b></div>
      <div><small>Σύνολο αρχείου</small><b class="num"><?= money($s['total']) ?></b></div>
      <div><small>Αναμενόμενα</small><b class="num"><?= money($s['expected']) ?></b></div>
      <div class="<?= abs($s['delta']) >= 0.01 ? 'bad-t' : '' ?>"><small>Διαφορά</small><b class="num"><?= ($s['delta'] > 0 ? '+' : '') . money($s['delta']) ?></b></div>
    </div>
    <div class="chips cod-chips"><?php foreach (['ok', 'diff', 'unknown', 'nocod', 'dup'] as $k): if (!$s[$k]) { continue; } [$l, $t] = CodRecon::RESULTS[$k]; ?><span class="badge <?= $t ?>"><?= e($l) ?>: <?= (int) $s[$k] ?></span><?php endforeach; ?></div>
    <?php $bad = array_values(array_filter($res['lines'], static fn($l) => $l['result'] !== 'ok')); if ($bad): ?>
    <div class="tbl-wrap"><table class="tbl compact">
      <thead><tr><th>Γραμμή</th><th>Voucher</th><th>Παραγγελία</th><th>Αποτέλεσμα</th><th class="r">Ποσό</th><th class="r">Αναμενόταν</th></tr></thead>
      <tbody><?php foreach (array_slice($bad, 0, 200) as $l): [$rl, $rt] = CodRecon::RESULTS[$l['result']]; ?>
        <tr><td class="muted"><?= (int) $l['row_no'] ?></td><td class="mono"><?= e($l['number']) ?></td><td><?= e((string) $l['fincode']) ?> <?= e((string) $l['customer']) ?></td>
          <td><span class="badge <?= $rt ?>"><?= e($rl) ?></span></td><td class="r num"><?= money($l['amount']) ?></td><td class="r num"><?= $l['expected'] !== null ? money($l['expected']) : '—' ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
    <form class="cod-go" method="post" action="/cod/import/<?= e($token) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="number" value="<?= (int) $map['number'] ?>"><input type="hidden" name="amount" value="<?= (int) $map['amount'] ?>">
      <input type="hidden" name="date" value="<?= $map['date'] === null ? '' : (int) $map['date'] ?>"><input type="hidden" name="header" value="<?= $map['header'] ? 1 : 0 ?>">
      <label class="f"><span>Μεταφορέας</span><select class="select" name="carrier"><option value="">—</option><?php foreach ($carriers as $c => $n): ?><option value="<?= e($c) ?>" <?= $carrier === $c ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Ημερομηνία πληρωμής<?= $map['date'] !== null ? ' (όπου λείπει)' : '' ?></span><input class="input" type="date" name="paid_on" value="<?= e($paidOn) ?>"></label>
      <label class="f grow"><span>Σημείωση</span><input class="input" name="note" maxlength="200" placeholder="π.χ. κατάθεση 20/12, αρ. συναλλαγής"></label>
      <button class="btn primary"><?= icon('check', 16) ?> Καταχώριση <?= (int) $s['lines'] ?> γραμμών</button>
    </form>
  </section>
  <?php endif; ?>
</div>
