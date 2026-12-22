<?php
/**
 * Επιστροφές: σύνοψη, καρτέλες κατάστασης, φίλτρα, λίστα.
 * @var array $f @var list<array> $rows @var array $counts @var array $methods @var ?array $gc @var int $bank
 */
use Modules\Returns\Refunds;
use Modules\Returns\Returns;

$c = static fn(string $k) => (int) ($counts[$k] ?? 0);
$tabs = [
    'active' => ['box', 'Σε εξέλιξη', $c('requested') + $c('received')],
    'refund' => ['euro', 'Προς επιστροφή χρημάτων', $c('refund')],
    'issues' => ['alert', 'Θέλουν προσοχή', $c('issues') + $c('approve')],
    'done' => ['check', 'Ολοκληρωμένες', null],
    'cancelled' => ['x', 'Ακυρωμένες', null],
    'all' => ['activity', 'Όλες', null],
];
$qs = static fn(array $o) => '/m/returns?' . http_build_query(array_filter($o + $f, static fn($v) => $v !== '' && $v !== null));
$tones = ['requested' => 'info', 'received' => 'warn', 'refund' => 'brand', 'done' => 'ok', 'cancelled' => ''];
$hasFilters = $f['q'] !== '' || $f['method'] !== '' || $f['kind'] !== '' || $f['from'] !== '' || $f['to'] !== '';
?>
<div class="topbar">
  <div><h1>Επιστροφές &amp; αλλαγές</h1><div class="sub">Παραλαβή με scan, έλεγχος ειδών, αλλαγές μεγέθους, επιστροφή χρημάτων και πιστωτικό στο SoftOne</div></div>
  <div class="grow"></div>
  <a class="btn" href="/m/returns/reports"><?= icon('activity', 15) ?> Αναφορές</a>
  <?php if (can('returns.giftcards')): ?><a class="btn" href="/m/returns/giftcards"><?= icon('gift', 15) ?> Gift cards</a><?php endif; ?>
  <?php if (can('returns.manage')): ?><a class="btn ghost" href="/m/returns/setup" title="Ρυθμίσεις επιστροφών"><?= icon('settings', 15) ?></a><?php endif; ?>
  <?php if (can('returns.run')): ?><a class="btn primary" href="/m/returns/new"><?= icon('plus', 15) ?> Νέα επιστροφή</a><?php endif; ?>
</div>
<div class="content rt">
  <?= partial('partials/flashes') ?>

  <div class="rt-kpis">
    <a class="rt-kpi" href="<?= e($qs(['tab' => 'requested'])) ?>"><span class="rt-kpi-ic info"><?= icon('clock', 18) ?></span><span><b class="num"><?= $c('requested') ?></b><small>Αναμένονται</small></span></a>
    <a class="rt-kpi" href="<?= e($qs(['tab' => 'received'])) ?>"><span class="rt-kpi-ic warn"><?= icon('box', 18) ?></span><span><b class="num"><?= $c('received') ?></b><small>Σε έλεγχο</small></span></a>
    <a class="rt-kpi" href="<?= e($qs(['tab' => 'refund'])) ?>"><span class="rt-kpi-ic brand"><?= icon('euro', 18) ?></span><span><b class="num"><?= $c('refund') ?></b><small>Προς επιστροφή χρημάτων</small></span></a>
    <a class="rt-kpi<?= $c('issues') + $c('approve') ? ' hot' : '' ?>" href="<?= e($qs(['tab' => 'issues'])) ?>"><span class="rt-kpi-ic bad"><?= icon('alert', 18) ?></span><span><b class="num"><?= $c('issues') + $c('approve') ?></b><small>Σφάλματα · προς έγκριση <?= $c('approve') ?></small></span></a>
    <?php if (can('returns.refund')): ?>
    <a class="rt-kpi" href="/m/returns/bank.csv" title="Εξαγωγή CSV για μαζική πληρωμή από την τράπεζα"><span class="rt-kpi-ic"><?= icon('bank', 18) ?></span><span><b class="num"><?= (int) $bank ?></b><small>Μεταφορές / IRIS σε αναμονή · CSV</small></span></a>
    <?php endif; ?>
    <?php if ($gc): ?>
    <a class="rt-kpi" href="/m/returns/giftcards"><span class="rt-kpi-ic ok"><?= icon('gift', 18) ?></span><span><b class="num"><?= money($gc['balance'] ?? 0) ?></b><small><?= (int) ($gc['n'] ?? 0) ?> ενεργές gift cards</small></span></a>
    <?php endif; ?>
  </div>

  <section class="card">
    <div class="rt-bar">
      <nav class="tabs" style="margin:0"><?php foreach ($tabs as $k => [$ic, $label, $n]): ?><a class="<?= $f['tab'] === $k ? 'on' : '' ?>" href="<?= e($qs(['tab' => $k])) ?>"><?= icon($ic, 15) ?> <?= e($label) ?><?php if ($n): ?> <i class="pill<?= $k === 'issues' ? ' bad' : '' ?>"><?= $n ?></i><?php endif; ?></a><?php endforeach; ?></nav>
    </div>
    <form method="get" action="/m/returns" class="rt-filters">
      <input type="hidden" name="tab" value="<?= e($f['tab']) ?>">
      <label class="s1-q rt-q"><?= icon('search', 14) ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Κωδικός, παραγγελία, πελάτης, τηλέφωνο, voucher…" data-rt-slash></label>
      <select class="input" name="method" onchange="this.form.submit()"><option value="">Όλοι οι τρόποι</option><?php foreach ($methods as $k => $m): ?><option value="<?= e($k) ?>" <?= $f['method'] === $k ? 'selected' : '' ?>><?= e($m['label']) ?></option><?php endforeach; ?></select>
      <select class="input" name="kind" onchange="this.form.submit()"><option value="">Επιστροφές &amp; αλλαγές</option><option value="return" <?= $f['kind'] === 'return' ? 'selected' : '' ?>>Μόνο επιστροφές</option><option value="exchange" <?= $f['kind'] === 'exchange' ? 'selected' : '' ?>>Μόνο αλλαγές</option></select>
      <input class="input" type="date" name="from" value="<?= e($f['from']) ?>" title="Από" onchange="this.form.submit()">
      <input class="input" type="date" name="to" value="<?= e($f['to']) ?>" title="Έως" onchange="this.form.submit()">
      <select class="input" name="sort" onchange="this.form.submit()">
        <?php foreach (['' => 'Νεότερες πρώτα', 'old' => 'Παλαιότερες πρώτα', 'due' => 'Μεγαλύτερο υπόλοιπο', 'updated' => 'Πρόσφατη αλλαγή'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['sort'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select>
      <?php if ($hasFilters): ?><a class="btn ghost sm" href="<?= e('/m/returns?tab=' . urlencode($f['tab'])) ?>"><?= icon('x', 13) ?> Καθαρισμός</a><?php endif; ?>
      <span class="grow"></span>
      <a class="btn sm" href="<?= e('/m/returns/export?' . http_build_query(array_filter($f, static fn($v) => $v !== ''))) ?>"><?= icon('download', 14) ?> CSV</a>
    </form>

    <?php if (!$rows): ?>
      <div class="empty sm"><?= icon('undo', 22) ?><p><?= $hasFilters ? 'Καμία επιστροφή δεν ταιριάζει στα φίλτρα.' : match ($f['tab']) { 'active' => 'Καμία επιστροφή σε εξέλιξη.', 'refund' => 'Καμία επιστροφή δεν περιμένει χρήματα.', 'issues' => 'Τίποτα δεν θέλει προσοχή.', default => 'Δεν υπάρχουν επιστροφές.' } ?></p>
      <?php if (can('returns.run') && in_array($f['tab'], ['active', 'all'], true)): ?><a class="btn primary" href="/m/returns/new"><?= icon('plus', 15) ?> Νέα επιστροφή</a><?php endif; ?></div>
    <?php else: ?>
    <div class="tbl-wrap"><table class="tbl rt-tbl">
      <thead><tr><th>Επιστροφή</th><th>Πελάτης</th><th class="hide-m">Είδη</th><th class="r">Αξία</th><th>Χρήματα</th><th class="hide-m">Τρόποι</th><th>Κατάσταση</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $st = Returns::STATUSES[$r['status']] ?? [$r['status'], 'info']; $due = (float) $r['due']; $pct = $due > 0 ? min(100, round(100 * (float) $r['refunded'] / $due)) : ($r['status'] === 'done' ? 100 : 0); ?>
        <tr class="rt-row" onclick="if(!event.target.closest('a'))location.href='/m/returns/<?= (int) $r['id'] ?>'">
          <td><a href="/m/returns/<?= (int) $r['id'] ?>"><b class="mono"><?= e($r['code']) ?></b></a>
            <?php if ($r['kind'] === 'exchange'): ?> <span class="badge sm info" title="Αλλαγή μεγέθους / χρώματος">Αλλαγή</span><?php endif; ?>
            <small class="muted"><?= e(dt($r['created_at'], 'd/m/Y H:i')) ?><?= $r['fincode'] ? ' · ' . e($r['fincode']) : '' ?></small></td>
          <td><b><?= e($r['customer_name'] ?: '—') ?></b><small class="muted"><?= e($r['phone'] ?: ($r['email'] ?: '')) ?><?= $r['tracking'] ? ' · ' . e($r['tracking']) : '' ?></small></td>
          <td class="hide-m num"><?= qty($r['pcs']) ?> τεμ.</td>
          <td class="r num"><?= (float) $r['items_value'] > 0 ? money($r['items_value']) : '<span class="muted">—</span>' ?></td>
          <td class="rt-money">
            <?php if (in_array($r['status'], ['requested', 'received'], true)): ?><span class="muted">μετά τον έλεγχο</span>
            <?php elseif ($due < 0): ?><span class="warn">Πληρώνει <?= money(-$due) ?></span>
            <?php elseif ($due == 0.0): ?><span class="muted">Χωρίς επιστροφή</span>
            <?php else: ?><span class="num"><?= money($r['refunded']) ?> / <?= money($due) ?></span><i class="rt-prog"><i style="width:<?= $pct ?>%"></i></i><?php endif; ?>
            <?php if ((int) $r['ref_issues']): ?><span class="badge sm bad"><?= icon('alert', 11) ?> <?= (int) $r['ref_issues'] ?></span><?php elseif ((int) $r['ref_pending']): ?><span class="badge sm warn" title="Σε αναμονή"><?= (int) $r['ref_pending'] ?> σε αναμονή</span><?php endif; ?>
          </td>
          <td class="hide-m rt-mi"><?php foreach ($r['methods'] as $mk): $m = $methods[$mk] ?? null; ?><span title="<?= e($m['label'] ?? $mk) ?>"><?= icon($m['icon'] ?? 'wallet', 15) ?></span><?php endforeach; ?></td>
          <td><span class="badge <?= $tones[$r['status']] ?? '' ?>"><?= icon($st[1], 12) ?> <?= e($st[0]) ?></span>
            <?php if (in_array($r['erp_status'], ['failed', 'uncertain'], true)): ?><span class="badge sm bad" title="<?= e((string) $r['erp_error']) ?>">SoftOne</span><?php elseif ($r['erp_status'] === 'done'): ?><small class="muted" title="Πιστωτικό στο SoftOne"><?= icon('check', 11) ?> <?= e($r['erp_doc'] ?: 'SoftOne') ?></small><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </section>
</div>
<script>
document.addEventListener('keydown', function (e) {
  if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test((document.activeElement || {}).tagName || '')) { e.preventDefault(); var q = document.querySelector('[data-rt-slash]'); if (q) { q.focus(); q.select(); } }
});
</script>
