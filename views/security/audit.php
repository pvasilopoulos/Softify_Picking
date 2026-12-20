<?php
use App\Core\Perms;

$mods = Perms::moduleLabels();
$levels = ['security' => ['bad', 'Ασφάλεια', 'shield'], 'warn' => ['warn', 'Προειδοποίηση', 'alert'], 'info' => ['', 'Ενέργεια', 'activity'], 'debug' => ['', 'Αναλυτικό', 'info']];
$modIc = ['dashboard' => 'home', 'orders' => 'orders', 'batches' => 'batch', 'picking' => 'scan', 'execute' => 'play', 'stock' => 'box', 'carriers' => 'truck', 'settings' => 'settings',
    'users' => 'users', 'security' => 'shield', 'system' => 'database', 'soft1' => 'link', 'license' => 'key', 'tenants' => 'columns', 'ai' => 'sparkles'];
$qs = static fn(array $over = []) => '/audit?' . http_build_query(array_filter($over + $f, static fn($v) => $v !== '' && $v !== null));
$pages = max(1, (int) ceil($total / $per));
$hue = static fn(string $s): int => crc32($s) % 360;
$today = date('Y-m-d');
$preset = static fn(int $d): string => date('Y-m-d', strtotime("-$d days"));
$rangeDays = (int) round((strtotime($f['to'] ?: $today) - strtotime($f['from'] ?: $today)) / 86400) + 1;
$userName = '';
foreach ($users as $u) {
    if ((string) $u['id'] === $f['user']) {
        $userName = $u['name'];
    }
}
$termName = '';
foreach ($terminals as $t) {
    if ((string) $t['id'] === $f['terminal']) {
        $termName = (string) $t['name'];
    }
}
// Ενεργά φίλτρα (εκτός από διάστημα και module, που φαίνονται αλλού)
$active = array_filter([
    'user' => $f['user'] !== '' ? ['Χρήστης', $userName ?: '#' . $f['user']] : null,
    'terminal' => $f['terminal'] !== '' ? ['Τερματικό', $termName ?: '#' . $f['terminal']] : null,
    'level' => $f['level'] !== '' ? ['Επίπεδο', $levels[$f['level']][1] ?? $f['level']] : null,
    'type' => $f['type'] !== '' ? ['Τύπος', $f['type']] : null,
    'q' => $f['q'] !== '' ? ['Αναζήτηση', '«' . $f['q'] . '»'] : null,
]);

// Σύντομη περιγραφή για συμβάντα χωρίς summary
$summaryOf = static function (array $r, ?array $d): string {
    if ($r['summary']) {
        return (string) $r['summary'];
    }
    if ($r['type'] === 'sync' && $d) {
        $p = [($d['orders'] ?? 0) . ' παραγγελίες'];
        if (!empty($d['new'])) {
            $p[] = $d['new'] . ' νέες';
        }
        if (!empty($d['changed'])) {
            $p[] = $d['changed'] . ' αλλαγές';
        }
        if (!empty($d['closed'])) {
            $p[] = $d['closed'] . ' έκλεισαν';
        }
        return 'Συγχρονισμός · ' . implode(' · ', $p) . (isset($d['ms']) ? ' · ' . number_format($d['ms'] / 1000, 1, ',', '') . '″' : '');
    }
    return match ($r['type']) {
        'login' => 'Σύνδεση', 'logout' => 'Αποσύνδεση', 'login.failed' => 'Αποτυχημένη σύνδεση', 'login.denied' => 'Άρνηση σύνδεσης',
        'page' => 'Προβολή σελίδας', 'settings_save' => 'Αποθήκευση ρυθμίσεων', 'execute' => 'Εκτέλεση παραγγελίας', 'execute_failed' => 'Αποτυχία εκτέλεσης',
        'voucher' => 'Έκδοση voucher', 'voucher_cancel' => 'Ακύρωση voucher', 'batch_create' => 'Δημιουργία picking', 'unbatch' => 'Αφαίρεση από picking',
        'pack' => 'Συσκευασία', 'pick_finish' => 'Ολοκλήρωση picking', 'carrier_change' => 'Αλλαγή μεταφορέα', 'carrier_test' => 'Δοκιμή σύνδεσης μεταφορέα',
        'orders_export' => 'Εξαγωγή παραγγελιών', 'stock_export' => 'Εξαγωγή αποθέματος', 'qz_cert' => 'Πιστοποιητικό QZ Tray', 'password.change' => 'Αλλαγή κωδικού', default => (string) $r['type'],
    };
};
// Τιμή για εμφάνιση στις λεπτομέρειες
$val = static function ($v): string {
    if ($v === null) {
        return '<span class="muted">—</span>';
    }
    if (is_bool($v)) {
        return $v ? 'ναι' : 'όχι';
    }
    if (is_array($v)) {
        if (!$v) {
            return '<span class="muted">' . (array_is_list($v) ? '[ ] κενή λίστα' : '{ } κενό') . '</span>';
        }
        $j = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $c = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return mb_strlen($c) > 60 ? '<pre class="al-json">' . e($j) . '</pre>' : '<code>' . e($c) . '</code>';
    }
    $s = (string) $v;
    return $s === '' ? '<span class="muted">κενό</span>' : e(mb_strlen($s) > 160 ? mb_substr($s, 0, 160) . '…' : $s);
};
// Διαφορά πριν/μετά: για αντικείμενα μόνο τα κλειδιά που άλλαξαν
$diffHtml = static function ($from, $to) use ($val): string {
    if (is_array($from) && is_array($to) && $from && $to && !array_is_list($from) && !array_is_list($to)) {
        // Ισοπέδωση εμφωλευμένων αντικειμένων σε διαδρομές (π.χ. ACS.mode) ώστε να φαίνεται ακριβώς τι άλλαξε
        $flat = static function (array $a, string $p = '') use (&$flat): array {
            $o = [];
            foreach ($a as $k => $v) {
                $key = $p === '' ? (string) $k : $p . '.' . $k;
                if (is_array($v) && $v && !array_is_list($v)) {
                    $o += $flat($v, $key);
                } else {
                    $o[$key] = $v;
                }
            }
            return $o;
        };
        $from = $flat($from);
        $to = $flat($to);
        $keys = array_unique(array_merge(array_keys($from), array_keys($to)));
        $nz = static fn($v) => $v === '' || $v === [] ? null : $v; // κενό = χωρίς τιμή
        $ch = array_values(array_filter($keys, static fn($k) => $nz($from[$k] ?? null) !== $nz($to[$k] ?? null)));
        if (!$ch) {
            return '<span class="muted">Καμία ουσιαστική αλλαγή</span>';
        }
        $h = '<div class="al-sub">';
        foreach ($ch as $k) {
            $h .= '<div class="al-sub-r"><span class="mono">' . e((string) $k) . '</span><span class="al-from al-chip">' . $val($from[$k] ?? null) . '</span><span class="al-arrow">→</span><span class="al-to al-chip">' . $val($to[$k] ?? null) . '</span></div>';
        }
        $same = count($keys) - count($ch);
        return $h . '</div>' . ($same ? '<small class="muted al-same">+ ' . $same . ' ίδια πεδία δεν εμφανίζονται</small>' : '');
    }
    $big = is_array($from) || is_array($to);
    return '<div class="al-diff' . ($big ? ' big' : '') . '"><div class="al-from"><small>Πριν</small>' . $val($from) . '</div><span class="al-arrow">→</span><div class="al-to"><small>Μετά</small>' . $val($to) . '</div></div>';
};
$maxDay = 1;
foreach ($days as $d) {
    $maxDay = max($maxDay, (int) $d['n']);
}
$dayMap = array_column($days, null, 'd');
$wd = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];
$wdS = static fn(string $d): string => mb_substr($wd[(int) date('w', strtotime($d))], 0, 3);
$dayLabel = static fn(string $d): string => $d === $today ? 'Σήμερα' : ($d === date('Y-m-d', strtotime('-1 day')) ? 'Χθες' : $wd[(int) date('w', strtotime($d))] . ' ' . dt($d . ' 00:00:00', 'd/m/Y'));
?>
<div class="topbar"><div><h1>Audit log</h1>
    <div class="sub"><?= number_format($total, 0, ',', '.') ?> εγγραφές · <?= e(dt(($f['from'] ?: $today) . ' 00:00:00', 'd/m')) ?> – <?= e(dt(($f['to'] ?: $today) . ' 00:00:00', 'd/m/Y')) ?><?= $security24 ? ' · <span class="al-bad">' . $security24 . ' αποτυχίες / αρνήσεις σύνδεσης το 24ωρο</span>' : '' ?></div></div><div class="grow"></div>
  <a class="btn" href="<?= e(str_replace('/audit?', '/audit/export?', $qs(['page' => null]))) ?>" title="Εξαγωγή των εγγραφών με τα τρέχοντα φίλτρα"><?= icon('download', 16) ?><span class="hide-m">Εξαγωγή CSV</span></a>
  <?php if (can('license.manage')): ?><a class="btn" href="/license#policy" title="Επίπεδο καταγραφής ανά ενότητα και διάρκεια διατήρησης"><?= icon('sliders', 16) ?><span class="hide-m">Πολιτική καταγραφής</span></a><?php endif; ?></div>
<div class="content">
  <?= partial('partials/flashes') ?>

  <div class="kpis kpis-ic al-kpis">
    <div class="kpi"><span class="kpi-ic"><?= icon('activity', 18) ?></span><div><small>Εγγραφές στο διάστημα</small><b class="num"><?= number_format($total, 0, ',', '.') ?></b>
      <?php if ($routine): ?><small class="al-kpi-sub">+ <?= number_format($routine, 0, ',', '.') ?> ρουτίνας κρυμμένες</small><?php endif; ?></div></div>
    <a class="kpi <?= (int) ($sum['sec'] ?? 0) ? 'bad' : '' ?>" href="<?= e($qs(['level' => 'security', 'page' => null])) ?>"><span class="kpi-ic"><?= icon('shield', 18) ?></span><div><small>Συμβάντα ασφαλείας</small><b class="num"><?= (int) ($sum['sec'] ?? 0) ?></b></div></a>
    <div class="kpi"><span class="kpi-ic"><?= icon('sliders', 18) ?></span><div><small>Αλλαγές ρυθμίσεων / χρηστών</small><b class="num"><?= (int) ($sum['changes'] ?? 0) ?></b></div></div>
    <div class="kpi"><span class="kpi-ic"><?= icon('users', 18) ?></span><div><small>Χρήστες με ενέργειες</small><b class="num"><?= (int) ($sum['people'] ?? 0) ?></b></div></div>
  </div>

  <div class="card al-filters">
    <form method="get" action="/audit" class="al-form" data-al-form>
      <input type="hidden" name="module" value="<?= e($f['module']) ?>">
      <?php if ($f['routine'] === '1'): ?><input type="hidden" name="routine" value="1"><?php endif; ?>
      <div class="al-row">
        <div class="s1-f al-range">
          <?php foreach ([0 => 'Σήμερα', 6 => '7 ημ.', 29 => '30 ημ.', 89 => '90 ημ.'] as $d => $l): $on = $f['from'] === $preset($d) && $f['to'] === $today; ?>
            <a class="<?= $on ? 'on' : '' ?>" href="<?= e($qs(['from' => $preset($d), 'to' => $today, 'page' => null])) ?>"><?= $l ?></a>
          <?php endforeach; ?>
        </div>
        <label class="al-date"><?= icon('clock', 14) ?><input type="date" name="from" value="<?= e($f['from']) ?>" aria-label="Από" data-al-auto><span>–</span><input type="date" name="to" value="<?= e($f['to']) ?>" aria-label="Έως" data-al-auto></label>
        <label class="s1-q"><?= icon('search', 14) ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Περιγραφή, αναφορά (π.χ. αρ. παραγγελίας), IP, δεδομένα…" data-al-q><kbd>/</kbd></label>
      </div>
      <button type="button" class="btn sm al-ftog" data-al-ftog aria-expanded="false"><?= icon('filter', 14) ?> Περισσότερα φίλτρα<?= $active ? ' <i>' . count($active) . '</i>' : '' ?></button>
      <div class="al-row al-more">
        <select class="select sm" name="user" aria-label="Χρήστης" data-al-auto><option value="">Όλοι οι χρήστες</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= $f['user'] === (string) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
        <select class="select sm" name="terminal" aria-label="Τερματικό" data-al-auto><option value="">Όλα τα τερματικά</option><?php foreach ($terminals as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $f['terminal'] === (string) $t['id'] ? 'selected' : '' ?>><?= e((string) $t['name']) ?></option><?php endforeach; ?></select>
        <select class="select sm" name="level" aria-label="Επίπεδο" data-al-auto><option value="">Όλα τα επίπεδα</option><?php foreach ($levels as $k => [, $l]): ?><option value="<?= $k ?>" <?= $f['level'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
        <select class="select sm" name="type" aria-label="Τύπος" data-al-auto><option value="">Όλοι οι τύποι</option><?php foreach ($types as $t): ?><option <?= $f['type'] === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
        <div class="grow"></div>
        <a class="al-routine <?= $f['routine'] === '1' ? 'on' : '' ?>" href="<?= e($qs(['routine' => $f['routine'] === '1' ? null : '1', 'page' => null])) ?>" title="Αυτόματος συγχρονισμός και προβολές σελίδων">
          <span class="al-sw"></span>Εμφάνιση ρουτίνας<?= $routine ? ' <i>' . number_format($routine, 0, ',', '.') . '</i>' : '' ?></a>
        <noscript><button class="btn primary sm"><?= icon('filter', 14) ?> Φίλτρα</button></noscript>
      </div>
    </form>

    <div class="al-mods">
      <a class="al-mod <?= $f['module'] === '' ? 'on' : '' ?>" href="<?= e($qs(['module' => null, 'page' => null])) ?>">Όλες οι ενότητες <i><?= array_sum($byModule) ?></i></a>
      <?php foreach ($mods as $m => $l): $n = $byModule[$m] ?? 0; if (!$n && $f['module'] !== $m) { continue; } ?>
        <a class="al-mod <?= $f['module'] === $m ? 'on' : '' ?>" href="<?= e($qs(['module' => $m, 'page' => null])) ?>"><?= icon($modIc[$m] ?? 'info', 13) ?><?= e($l) ?> <i><?= $n ?></i></a>
      <?php endforeach; ?>
    </div>

    <?php if ($active): ?>
      <div class="al-active"><span class="muted">Φίλτρα:</span>
        <?php foreach ($active as $k => [$l, $v]): ?><a class="al-pill" href="<?= e($qs([$k => null, 'page' => null])) ?>" title="Αφαίρεση φίλτρου"><small><?= e($l) ?></small> <?= e($v) ?> <?= icon('x', 12) ?></a><?php endforeach; ?>
        <a class="al-clear" href="<?= e($qs(['user' => null, 'terminal' => null, 'level' => null, 'type' => null, 'q' => null, 'module' => null, 'page' => null])) ?>">Καθαρισμός όλων</a>
      </div>
    <?php endif; ?>

    <?php if ($rangeDays > 1 && $rangeDays <= 92 && $days): ?>
      <div class="al-chart" aria-label="Εγγραφές ανά ημέρα">
        <?php for ($i = 0; $i < $rangeDays; $i++): $d = date('Y-m-d', strtotime(($f['from'] ?: $today) . " +$i days")); $x = $dayMap[$d] ?? ['n' => 0, 'sec' => 0, 'warn' => 0];
            $n = (int) $x['n']; $h = $n ? max(6, (int) round($n * 100 / $maxDay)) : 0; $sec = (int) $x['sec']; $wr = (int) $x['warn']; ?>
          <a class="al-bar <?= $d === $today ? 'today' : '' ?>" href="<?= e($qs(['from' => $d, 'to' => $d, 'page' => null])) ?>"
             title="<?= e($wdS($d) . ' ' . dt($d . ' 00:00:00', 'd/m')) ?>: <?= $n ?> εγγραφές<?= $sec ? ' · ' . $sec . ' ασφαλείας' : '' ?><?= $wr ? ' · ' . $wr . ' προειδοποιήσεις' : '' ?>">
            <span style="height:<?= $h ?>%"><?php if ($n): ?><i class="s" style="flex:<?= $sec ?>"></i><i class="w" style="flex:<?= $wr ?>"></i><i class="o" style="flex:<?= $n - $sec - $wr ?>"></i><?php endif; ?></span></a>
        <?php endfor; ?>
      </div>
      <div class="al-axis"><span><?= e(dt(($f['from'] ?: $today) . ' 00:00:00', 'd/m')) ?></span><span class="al-leg"><i class="o"></i>Ενέργειες <i class="w"></i>Προειδοποιήσεις <i class="s"></i>Ασφάλεια · κλικ σε μια ημέρα για φιλτράρισμα</span><span><?= e(dt(($f['to'] ?: $today) . ' 00:00:00', 'd/m')) ?></span></div>
    <?php endif; ?>
  </div>

  <div class="card al-list">
    <?php if (!$rows): ?>
      <div class="empty-s"><?= icon('search', 26) ?><b>Δεν βρέθηκαν εγγραφές</b><span>Δοκιμάστε μεγαλύτερο διάστημα ή λιγότερα φίλτρα<?= $routine ? ' — ή ενεργοποιήστε την «Εμφάνιση ρουτίνας»' : '' ?>.</span>
        <a class="btn sm" href="/audit?from=<?= $preset(29) ?>&to=<?= $today ?>">Τελευταίες 30 ημέρες, χωρίς φίλτρα</a></div>
    <?php else: ?>
      <?php $lastDay = null; foreach ($rows as $i => $r):
          $lv = (string) ($r['level'] ?? 'info'); [$tone, $lvl, $lic] = $levels[$lv] ?? $levels['info'];
          $data = $r['data'] ? json_decode((string) $r['data'], true) : null; $data = is_array($data) ? $data : ($r['data'] ? ['_' => (string) $r['data']] : null);
          $m = (string) ($r['module'] ?? 'system'); $d = substr((string) $r['at'], 0, 10); $routineRow = in_array($r['type'], ['sync', 'page'], true);
          if ($d !== $lastDay): $lastDay = $d; ?><div class="al-day"><?= e($dayLabel($d)) ?></div><?php endif; ?>
        <div class="al-e lvl-<?= e($lv) ?><?= $routineRow ? ' quiet' : '' ?>" tabindex="-1" data-al-row>
          <button type="button" class="al-h" aria-expanded="false">
            <span class="al-t mono" title="<?= e(ago($r['at'])) ?>"><?= e(dt($r['at'], 'H:i:s')) ?></span>
            <span class="al-ic <?= $tone ?>" title="<?= e($lvl) ?>"><?= icon($tone ? $lic : ($modIc[$m] ?? 'activity'), 14) ?></span>
            <span class="al-s"><b><?= e($summaryOf($r, $data)) ?></b>
              <small><span class="mono"><?= e((string) $r['type']) ?></span><?= $r['ref'] !== null && $r['ref'] !== '' ? ' · <span class="mono">' . e((string) $r['ref']) . '</span>' : '' ?></small></span>
            <span class="al-m hide-m"><?= e($mods[$m] ?? $m) ?></span>
            <span class="al-u"><?php if (!empty($r['user_name'])): ?><span class="avatar us-av sm" style="--h:<?= $hue((string) $r['user_name']) ?>"><?= e(mb_strtoupper(mb_substr((string) $r['user_name'], 0, 1))) ?></span><span class="hide-m"><?= e($r['user_name']) ?></span><?php else: ?><span class="al-sys"><?= icon('database', 12) ?> σύστημα</span><?php endif; ?></span>
            <span class="al-w hide-m"><?= e($r['terminal_name'] ?? '') ?><small class="mono"><?= e((string) $r['ip']) ?></small></span>
            <span class="al-chev"><?= icon('chevron', 14) ?></span>
          </button>
          <div class="al-d" hidden>
            <div class="al-meta">
              <span><small>Ώρα</small><?= e(dt($r['at'], 'd/m/Y H:i:s')) ?></span>
              <span><small>Επίπεδο</small><?= e($lvl) ?></span>
              <span><small>Ενότητα</small><?= e($mods[$m] ?? $m) ?></span>
              <?php if ($r['ip']): ?><span><small>IP</small><span class="mono"><?= e((string) $r['ip']) ?></span></span><?php endif; ?>
              <?php if ($r['session_id']): ?><span><small>Συνεδρία</small>#<?= (int) $r['session_id'] ?></span><?php endif; ?>
              <span><small>Εγγραφή</small>#<?= (int) $r['id'] ?></span>
            </div>
            <?php if ($data): ?>
              <table class="al-kv"><tbody>
              <?php foreach ($data as $k => $v): $diff = is_array($v) && array_key_exists('from', $v) && array_key_exists('to', $v) && count($v) === 2; ?>
                <tr><th><?= e($k === '_' ? 'δεδομένα' : (string) $k) ?></th>
                  <td><?php if ($diff): ?><?= $diffHtml($v['from'], $v['to']) ?><?php else: ?><?= $val($v) ?><?php endif; ?></td></tr>
              <?php endforeach; ?>
              </tbody></table>
            <?php else: ?><p class="muted al-nodata">Χωρίς επιπλέον δεδομένα.</p><?php endif; ?>
            <div class="al-acts">
              <?php if ($r['user_id']): ?><a class="btn sm ghost" href="<?= e($qs(['user' => (string) $r['user_id'], 'page' => null])) ?>">Μόνο αυτός ο χρήστης</a><?php endif; ?>
              <a class="btn sm ghost" href="<?= e($qs(['type' => (string) $r['type'], 'page' => null])) ?>">Μόνο «<?= e((string) $r['type']) ?>»</a>
              <?php if ($r['ref'] !== null && $r['ref'] !== ''): ?><a class="btn sm ghost" href="<?= e($qs(['q' => (string) $r['ref'], 'page' => null])) ?>">Ό,τι αφορά «<?= e((string) $r['ref']) ?>»</a><?php endif; ?>
              <?php if ($r['terminal_id']): ?><a class="btn sm ghost" href="<?= e($qs(['terminal' => (string) $r['terminal_id'], 'page' => null])) ?>">Μόνο αυτό το τερματικό</a><?php endif; ?>
              <?php if ($r['data']): ?><button type="button" class="btn sm ghost" data-al-copy="<?= e((string) $r['data']) ?>">Αντιγραφή JSON</button><?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
      <div class="al-foot">
        <span class="muted"><?= number_format(($page - 1) * $per + 1, 0, ',', '.') ?>–<?= number_format(min($total, $page * $per), 0, ',', '.') ?> από <?= number_format($total, 0, ',', '.') ?></span>
        <button type="button" class="btn sm ghost" data-al-all>Άνοιγμα όλων</button>
        <span class="hide-m muted al-keys"><kbd>/</kbd> αναζήτηση <kbd>↑</kbd><kbd>↓</kbd> μετακίνηση <kbd>Enter</kbd> λεπτομέρειες</span>
        <?php if ($pages > 1): ?>
          <div class="al-pages">
            <?php if ($page > 1): ?><a class="btn sm" href="<?= e($qs(['page' => $page - 1])) ?>">← Νεότερα</a><?php endif; ?>
            <?php foreach (array_unique([1, max(1, $page - 1), $page, min($pages, $page + 1), $pages]) as $pg): ?>
              <a class="al-pg <?= $pg === $page ? 'on' : '' ?>" href="<?= e($qs(['page' => $pg])) ?>"><?= $pg ?></a>
            <?php endforeach; ?>
            <?php if ($page < $pages): ?><a class="btn sm" href="<?= e($qs(['page' => $page + 1])) ?>">Παλαιότερα →</a><?php endif; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<script>
(function () {
  var form = document.querySelector('[data-al-form]'), q = document.querySelector('[data-al-q]');
  // Τα φίλτρα εφαρμόζονται αμέσως· η αναζήτηση με Enter
  form.querySelectorAll('[data-al-auto]').forEach(function (el) { el.addEventListener('change', function () { form.submit(); }); });

  var rows = Array.prototype.slice.call(document.querySelectorAll('[data-al-row]')), cur = -1;
  function toggle(row, open) {
    var d = row.querySelector('.al-d'), b = row.querySelector('.al-h');
    open = open === undefined ? d.hidden : open;
    d.hidden = !open; b.setAttribute('aria-expanded', open ? 'true' : 'false'); row.classList.toggle('open', open);
  }
  function sel(i) {
    if (!rows.length) { return; }
    cur = Math.max(0, Math.min(rows.length - 1, i));
    rows.forEach(function (r, k) { r.classList.toggle('sel', k === cur); });
    rows[cur].scrollIntoView({ block: 'nearest' });
  }
  rows.forEach(function (r, k) { r.querySelector('.al-h').addEventListener('click', function () { cur = k; rows.forEach(function (x, j) { x.classList.toggle('sel', j === k); }); toggle(r); }); });

  var allB = document.querySelector('[data-al-all]');
  if (allB) { allB.addEventListener('click', function () { var open = !rows.some(function (r) { return r.classList.contains('open'); }); rows.forEach(function (r) { toggle(r, open); }); allB.textContent = open ? 'Κλείσιμο όλων' : 'Άνοιγμα όλων'; }); }
  var ft = document.querySelector('[data-al-ftog]');
  if (ft) { ft.addEventListener('click', function () { var o = form.classList.toggle('fopen'); ft.setAttribute('aria-expanded', o ? 'true' : 'false'); }); }

  document.querySelectorAll('[data-al-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var t = b.dataset.alCopy;
      try { t = JSON.stringify(JSON.parse(t), null, 2); } catch (e) {}
      (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () {
        var o = b.innerHTML; b.textContent = '✓ Αντιγράφηκε'; setTimeout(function () { b.innerHTML = o; }, 1400);
      }).catch(function () {});
    });
  });

  document.addEventListener('keydown', function (e) {
    var t = e.target, typing = !!(t.matches && t.matches('input, select, textarea'));
    if (e.key === '/' && !typing) { e.preventDefault(); q.focus(); q.select(); return; }
    if (typing) { if (e.key === 'Escape') { t.blur(); } return; }
    if (e.key === 'ArrowDown' || e.key === 'j') { e.preventDefault(); sel(cur + 1); }
    else if (e.key === 'ArrowUp' || e.key === 'k') { e.preventDefault(); sel(cur - 1); }
    else if (e.key === 'Enter' && cur >= 0 && !(t.closest && t.closest('a, button'))) { e.preventDefault(); toggle(rows[cur]); }
    else if (e.key === 'Escape' && cur >= 0) { toggle(rows[cur], false); }
  });
})();
</script>
