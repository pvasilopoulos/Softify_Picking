<?php
use App\Core\Perms;

$mods = Perms::moduleLabels();
$levels = ['security' => ['bad', 'Ασφάλεια'], 'warn' => ['warn', 'Προειδοποίηση'], 'info' => ['', 'Ενέργεια'], 'debug' => ['', 'Αναλυτικό']];
$qs = static fn(array $over = []) => '/audit?' . http_build_query(array_filter($over + $f, static fn($v) => $v !== '' && $v !== null));
$pages = max(1, (int) ceil($total / $per));
?>
<div class="topbar"><div><h1>Audit log</h1><div class="sub"><?= number_format($total, 0, ',', '.') ?> εγγραφές στο διάστημα<?= $security24 ? ' · <span style="color:var(--bad)">' . $security24 . ' συμβάντα ασφαλείας το τελευταίο 24ωρο</span>' : '' ?></div></div><div class="grow"></div>
  <a class="btn" href="<?= e(str_replace('/audit?', '/audit/export?', $qs())) ?>"><?= icon('arrow-r', 16) ?> Εξαγωγή CSV</a>
  <?php if (can('license.manage')): ?><a class="btn ghost" href="/license#policy" title="Επίπεδο καταγραφής ανά module"><?= icon('settings', 16) ?></a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="chips" style="margin-bottom:12px">
    <a class="chip <?= $f['module'] === '' ? 'on' : '' ?>" href="<?= e($qs(['module' => null, 'page' => null])) ?>">Όλα</a>
    <?php foreach ($mods as $m => $l): ?><a class="chip <?= $f['module'] === $m ? 'on' : '' ?>" href="<?= e($qs(['module' => $m, 'page' => null])) ?>"><?= e($l) ?><?= !empty($byModule[$m]) ? ' <small class="muted">' . $byModule[$m] . ' σήμερα</small>' : '' ?></a><?php endforeach; ?>
  </div>
  <form class="card audit-filters" method="get" action="/audit">
    <input type="hidden" name="module" value="<?= e($f['module']) ?>">
    <label class="f"><span>Από</span><input class="input" type="date" name="from" value="<?= e($f['from']) ?>"></label>
    <label class="f"><span>Έως</span><input class="input" type="date" name="to" value="<?= e($f['to']) ?>"></label>
    <label class="f"><span>Χρήστης</span><select class="select" name="user"><option value="">Όλοι</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= $f['user'] === (string) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></label>
    <label class="f"><span>Τερματικό</span><select class="select" name="terminal"><option value="">Όλα</option><?php foreach ($terminals as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $f['terminal'] === (string) $t['id'] ? 'selected' : '' ?>><?= e((string) $t['name']) ?></option><?php endforeach; ?></select></label>
    <label class="f"><span>Επίπεδο</span><select class="select" name="level"><option value="">Όλα</option><?php foreach ($levels as $k => [, $l]): ?><option value="<?= $k ?>" <?= $f['level'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
    <label class="f"><span>Τύπος</span><select class="select" name="type"><option value="">Όλοι</option><?php foreach ($types as $t): ?><option <?= $f['type'] === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></label>
    <label class="f grow"><span>Αναζήτηση</span><input class="input" name="q" value="<?= e($f['q']) ?>" placeholder="περιγραφή, αναφορά, IP, δεδομένα…"></label>
    <button class="btn primary"><?= icon('filter', 16) ?> Φίλτρα</button>
  </form>

  <div class="card" style="margin-top:12px"><div class="tbl-wrap"><table class="tbl audit-tbl">
    <thead><tr><th>Πότε</th><th>Module</th><th>Συμβάν</th><th>Χρήστης</th><th class="hide-m">Τερματικό / IP</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="5"><div class="empty sm"><?= icon('search', 28) ?><div>Δεν βρέθηκαν εγγραφές με αυτά τα φίλτρα.</div></div></td></tr><?php endif; ?>
    <?php foreach ($rows as $r): [$tone] = $levels[$r['level'] ?? 'info'] ?? ['']; ?>
      <tr class="audit-row lvl-<?= e((string) ($r['level'] ?? 'info')) ?><?= in_array($r['type'], ['sync', 'page'], true) ? ' quiet' : '' ?>" data-toggle-next>
        <td class="a-when"><b><?= e(dt($r['at'], 'H:i:s')) ?></b><small><?= e(dt($r['at'], 'd/m')) ?></small></td>
        <td><span class="badge"><?= e($mods[$r['module'] ?? 'system'] ?? (string) $r['module']) ?></span></td>
        <td><?php if ($tone): ?><span class="badge <?= $tone ?>"><?= e($levels[$r['level']][1]) ?></span> <?php endif; ?><b><?= e($r['summary'] ?: $r['type']) ?></b><br><small class="muted mono"><?= e($r['type']) ?><?= $r['ref'] !== null ? ' · ' . e($r['ref']) : '' ?></small></td>
        <td><?php if (!empty($r['user_name'])): ?><span class="a-user"><span class="avatar"><?= e(mb_strtoupper(mb_substr((string) $r['user_name'], 0, 1))) ?></span><?= e($r['user_name']) ?></span><?php else: ?><span class="muted">σύστημα</span><?php endif; ?></td>
        <td class="hide-m"><?= e($r['terminal_name'] ?? '—') ?><br><small class="muted mono"><?= e((string) $r['ip']) ?></small></td>
      </tr>
      <?php if ($r['data']): ?><tr class="audit-data" hidden><td colspan="5"><pre class="test-out"><?= e((string) json_encode(json_decode((string) $r['data'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></td></tr><?php endif; ?>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
  <?php if ($pages > 1): ?>
    <div class="toolbar" style="justify-content:center;margin-top:12px">
      <?php if ($page > 1): ?><a class="btn sm" href="<?= e($qs(['page' => $page - 1])) ?>">← Νεότερα</a><?php endif; ?>
      <span class="muted">Σελίδα <?= $page ?> / <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="btn sm" href="<?= e($qs(['page' => $page + 1])) ?>">Παλαιότερα →</a><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
<script>
document.querySelectorAll('[data-toggle-next]').forEach(function (tr) {
  var n = tr.nextElementSibling;
  if (n && n.classList.contains('audit-data')) { tr.style.cursor = 'pointer'; tr.addEventListener('click', function () { n.hidden = !n.hidden; }); }
});
</script>
