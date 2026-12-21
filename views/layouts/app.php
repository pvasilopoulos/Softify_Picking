<?php
use App\Core\App;
use App\Core\Auth;

$u = user();
$db = App::db();
$nOpen = (int) $db->value("SELECT COUNT(*) FROM orders WHERE tenant_id = {T} AND status = 'open'");
$nBatches = (int) $db->value("SELECT COUNT(*) FROM batches WHERE tenant_id = {T} AND status = 'open'");
$nCounts = 0;
try {
    $nCounts = can('counts.run') ? (int) $db->value("SELECT COUNT(*) FROM count_tasks WHERE tenant_id = {T} AND status = 'open'") : 0;
} catch (\Throwable) {
}
$nRecv = 0;
try {
    $nRecv = can('receive.run') ? \App\Controllers\ReceiveController::openCount() : 0;
} catch (\Throwable) {
}
$nIssues = can('stock.issues') ? (int) $db->value("SELECT COUNT(DISTINCT mtrl) FROM stock_issues WHERE tenant_id = {T} AND status = 'open'") + \App\Services\Shortage::attention() : 0;
$nShip = 0;
try {
    $nShip = can('shipments.view') ? \App\Services\Tracking::problemCount() : 0;
} catch (\Throwable) {
}
$nav = $nav ?? '';
$problems = (int) $db->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND status IN ('failed','uncertain')");
$items = [
    ['', [['dashboard', '/dashboard', 'home', 'Dashboard', can('dashboard.view'), null]]],
    ['Ροή εργασίας', [
        ['orders', '/orders', 'orders', 'Παραγγελίες', can('orders.view'), $nOpen],
        ['picking', '/pick', 'scan', 'Picking', can('picking.run'), null],
        ['execute', '/execute', 'play', 'Εκτέλεση', can('execute.run'), $nBatches],
        ['issues', '/issues', 'alert', 'Ελλείψεις', can('stock.issues'), $nIssues ?: null],
        ['stock', '/stock', 'box', 'Απόθεμα', can('orders.view'), null],
        ['stores', '/stock/stores', 'database', 'Απόθεμα ανά χώρο', can('orders.view'), null],
        ['replenish', '/stock/replenish', 'download', 'Αναπλήρωση', can('orders.view'), null],
        ['receive', '/receive', 'truck', 'Παραλαβή', can('receive.run'), $nRecv ?: null],
        ['counts', '/counts', 'check', 'Απογραφή', can('counts.run'), $nCounts ?: null],
        ['shipments', '/shipments', 'truck', 'Αποστολές', can('shipments.view'), $nShip ?: null],
        ['cod', '/cod', 'euro', 'Αντικαταβολές', can('cod.manage'), null],
        ['labels', '/labels', 'tag', 'Ετικέτες', can('labels.print'), null],
        ['team', '/team', 'users', 'Παραγωγικότητα', can('team.view') || can('picking.run') || can('execute.run'), null],
    ]],
    ['Σύστημα', [
        ['soft1', '/soft1', 'link', 'SoftOne', can('soft1.monitor'), $problems ?: null],
        ['ai', '/ai', 'sparkles', 'AI', ai_on() || can('ai.audit'), null],
        ['settings', '/settings', 'settings', 'Ρυθμίσεις', can('settings.manage'), null],
    ]],
    ['Ασφάλεια', [
        ['users', '/users', 'user', 'Χρήστες', can('users.manage'), null],
        ['roles', '/roles', 'shield', 'Ρόλοι & δικαιώματα', can('roles.manage'), null],
        ['sessions', '/sessions', 'monitor', 'Συνδέσεις', can('sessions.manage'), can('sessions.manage') ? (\App\Core\Sessions::usage()['users'] ?: null) : null],
        ['audit', '/audit', 'activity', 'Audit log', can('audit.view'), null],
        ['license', '/license', 'key', 'Άδεια χρήσης', can('license.manage') || \App\Core\LicenseIssuer::eligible(), null],
        ['tenants', '/tenants', 'users', 'Εταιρείες', \App\Services\Tenants::allowed(), null],
    ]],
];
// Modules: στοιχεία ανενεργών modules κρύβονται· τα modules προσθέτουν δικά τους στοιχεία στην ομάδα που δηλώνουν
foreach ($items as $gi => [$gLabel, $gLinks]) {
    $gLinks = array_values(array_filter($gLinks, static fn($x) => \App\Core\Modules::navAllowed($x[0])));
    $items[$gi][1] = array_merge($gLinks, \App\Core\Modules::menu($gLabel === '' ? 'Ροή εργασίας' : $gLabel));
}
$ini = mb_strtoupper(mb_substr($u['name'], 0, 1) . (mb_substr(explode(' ', $u['name'])[1] ?? '', 0, 1)));
?><!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title ?? '') ?> · <?= e(\App\Core\Brand::title()) ?></title>
<meta name="csrf" content="<?= e(csrf_token()) ?>">
<?php if (!empty($_SESSION['autoprint'])): ?><meta name="autoprint" content="<?= e((string) $_SESSION['autoprint']) ?>"><?php unset($_SESSION['autoprint']); endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<?php if (\App\Core\Brand::logoUrl()): ?><link rel="icon" href="<?= e(\App\Core\Brand::logoUrl()) ?>"><?php endif; ?>
<?= \App\Core\Brand::styleTag() ?>
<script>try{var t=localStorage.getItem('theme');if(t)document.documentElement.dataset.theme=t}catch(e){}
// Προβολή «Τερματικό» (PDA / κινητό): αυτόματα σε στενή οθόνη ή όπως ορίστηκε σε αυτή τη συσκευή — πριν τη σχεδίαση, χωρίς αναβόσβημα
(function(){try{var m=localStorage.getItem('mys.layout')||'auto',d=document.documentElement;function f(){d.classList.toggle('term',m==='term'||(m==='auto'&&window.matchMedia('(max-width:820px)').matches));}f();if(m==='auto'){window.addEventListener('resize',f);}}catch(e){}})();</script>
</head>
<body <?= can('orders.view') ? 'data-sync-auto' : '' ?>>
<div class="mobile-bar"><button class="icon-btn" data-side-toggle aria-label="Μενού"><?= icon('menu') ?></button><b><?= e($title ?? '') ?></b></div>
<div class="shell">
  <aside class="side" id="side">
    <div class="brand"><?= \App\Core\Brand::markHtml() ?><span><?= e(\App\Core\Brand::name()) ?><small><?= e(\App\Core\Brand::subtitle() ?: (App::soft1()->mode() === 'live' ? 'SoftOne · live' : 'SoftOne · δοκιμαστικά δεδομένα')) ?></small></span></div>
    <nav class="nav">
      <?php $navClosed = (array) Auth::pref('nav.closed', []); foreach ($items as [$label, $links]):
          $vis = array_values(array_filter($links, static fn($x) => $x[4]));
          if (!$vis) { continue; }
          $hasOn = (bool) array_filter($vis, static fn($x) => $x[0] === $nav);
          // Ομάδα κλειστή όπως την άφησε ο χρήστης — εκτός αν περιέχει τη σελίδα που είναι ανοιχτή τώρα
          $closed = $label !== '' && in_array($label, $navClosed, true) && !$hasOn;
          $sum = array_sum(array_map(static fn($x) => (int) $x[5], $vis)); ?>
        <div class="nav-g<?= $closed ? ' closed' : '' ?>"<?= $label !== '' ? ' data-nav-g="' . e($label) . '"' : '' ?>>
          <?php if ($label !== ''): ?><button type="button" class="nav-l" data-nav-toggle aria-expanded="<?= $closed ? 'false' : 'true' ?>"><span><?= e($label) ?></span><?php if ($sum): ?><span class="nav-sum"><?= $sum ?></span><?php endif; ?><?= icon('chevron', 14) ?></button><?php endif; ?>
          <div class="nav-gi"><div>
          <?php foreach ($vis as [$key, $href, $ic, $text, $allowed, $cnt]): ?>
            <a href="<?= $href ?>" class="<?= $nav === $key ? 'on' : '' ?>"<?= $closed ? ' tabindex="-1"' : '' ?>><?= icon($ic) ?><span><?= e($text) ?></span><?php if ($cnt): ?><span class="pill num"><?= $cnt ?></span><?php endif; ?></a>
          <?php endforeach; ?>
          </div></div>
        </div>
      <?php endforeach; ?>
    </nav>
    <div class="side-foot">
      <div class="me">
        <span class="avatar"><?= e($ini) ?></span>
        <a href="/account/password" style="min-width:0;color:inherit" title="Ο λογαριασμός μου · αλλαγή κωδικού"><b><?= e($u['name']) ?></b><small><?= e(Auth::roleLabel($u['role'])) ?></small></a>
        <button class="icon-btn" data-theme-toggle title="Φωτεινό / σκούρο" aria-label="Αλλαγή θέματος"><?= icon('moon', 17) ?></button>
        <form method="post" action="/logout"><?= csrf_field() ?><button class="icon-btn" title="Αποσύνδεση" aria-label="Αποσύνδεση"><?= icon('logout', 17) ?></button></form>
      </div>
      <?php $tAcc = \App\Services\TenantAccess::available(); if (count($tAcc) > 1):
          $tCur = array_values(array_filter($tAcc, static fn($t) => $t['current']))[0] ?? $tAcc[0];
          $tHue = static fn(string $s): int => crc32($s) % 360;
          $tIni = static fn(string $n): string => mb_strtoupper(mb_substr(trim($n) !== '' ? trim($n) : '?', 0, 1)); ?>
        <form method="post" action="/switch-tenant" class="tsw" data-tsw>
          <?= csrf_field() ?><input type="hidden" name="tenant" value="" data-tsw-val>
          <button type="button" class="tsw-btn" data-tsw-btn aria-haspopup="listbox" aria-expanded="false" title="Αλλαγή εταιρείας (Alt+E)">
            <span class="tsw-av" style="--h:<?= $tHue($tCur['code'] . $tCur['name']) ?>"><?= e($tIni($tCur['name'])) ?></span>
            <span class="tsw-t"><small>Εταιρεία<?= $tCur['home'] ? ' · κύρια' : '' ?></small><b><?= e($tCur['name']) ?></b></span>
            <span class="tsw-n" title="<?= count($tAcc) ?> εταιρείες"><?= count($tAcc) ?></span>
            <span class="tsw-chev"><?= icon('chevron', 14) ?></span>
          </button>
          <div class="tsw-pop" data-tsw-pop hidden>
            <div class="tsw-h"><b>Αλλαγή εταιρείας</b><small><?= count($tAcc) ?> διαθέσιμες</small></div>
            <label class="tsw-q"><?= icon('search', 14) ?><input type="search" placeholder="Όνομα ή κωδικός εταιρείας…" data-tsw-q autocomplete="off" spellcheck="false" aria-label="Αναζήτηση εταιρείας"></label>
            <ul class="tsw-list" role="listbox" data-tsw-list aria-label="Εταιρείες">
              <?php foreach ($tAcc as $ta): ?>
                <li role="option" class="<?= $ta['current'] ? 'cur' : '' ?>" data-id="<?= (int) $ta['id'] ?>" aria-selected="<?= $ta['current'] ? 'true' : 'false' ?>" data-q="<?= e(mb_strtolower($ta['name'] . ' ' . $ta['code'])) ?>">
                  <span class="tsw-av" style="--h:<?= $tHue($ta['code'] . $ta['name']) ?>"><?= e($tIni($ta['name'])) ?></span>
                  <span class="tsw-it"><b data-tsw-name><?= e($ta['name']) ?></b><small><span class="mono" data-tsw-code><?= e($ta['code']) ?></span><?= $ta['home'] ? ' · κύρια' : ($ta['role'] !== '' ? ' · ' . e(Auth::roleLabel($ta['role'])) : '') ?></small></span>
                  <?php if ($ta['current']): ?><span class="tsw-tag"><?= icon('check', 12) ?> Τώρα</span><?php elseif ($ta['home']): ?><span class="tsw-tag home"><?= icon('home', 11) ?> Κύρια</span><?php endif; ?>
                </li>
              <?php endforeach; ?>
            </ul>
            <div class="tsw-empty" data-tsw-empty hidden>Καμία εταιρεία δεν ταιριάζει.</div>
            <div class="tsw-f"><span><kbd>↑</kbd><kbd>↓</kbd> επιλογή</span><span><kbd>Enter</kbd> αλλαγή</span><span><kbd>Esc</kbd> κλείσιμο</span></div>
          </div>
        </form>
      <?php endif; ?>
      <?php $ws = \App\Services\Workstations::current(); ?>
      <a class="ws-pill" href="/settings#printing" title="Σταθμός εργασίας και εκτυπωτές"><?= icon('printer', 14) ?><span><?= $ws ? e($ws['name']) : 'Χωρίς σταθμό εργασίας' ?></span></a>
      <label class="lay-sel" title="Πώς εμφανίζεται η εφαρμογή σε αυτή τη συσκευή"><?= icon('monitor', 14) ?><span>Προβολή</span><select data-layout aria-label="Προβολή σε αυτή τη συσκευή"><option value="auto">Αυτόματη</option><option value="term">Τερματικό (PDA)</option><option value="desk">Γραφείο</option></select></label>
    </div>
  </aside>
  <main class="main">
    <?php $lic = \App\Core\License::info(); if (can('license.manage') && (!$lic['licensed'] || $lic['grace'] || ($lic['days_left'] !== null && $lic['days_left'] <= 14))): ?>
      <div class="flash <?= $lic['licensed'] && !$lic['grace'] ? 'warning' : 'error' ?>" style="margin:12px 24px 0"><?= icon('key', 16) ?><span>
        <?= !$lic['licensed'] ? 'Χωρίς έγκυρη άδεια χρήσης' . ($lic['error'] ? ' (' . e($lic['error']) . ')' : '') . ': ισχύουν όρια ' . $lic['users'] . ' χρηστών / ' . $lic['terminals'] . ' τερματικών.' : ($lic['grace'] ? 'Η άδεια έληξε — περίοδος χάριτος ' . (\App\Core\License::GRACE_DAYS + (int) $lic['days_left']) . ' ημερών.' : 'Η άδεια λήγει σε ' . (int) $lic['days_left'] . ' ημέρες.') ?>
        <a href="/license">Άδεια χρήσης →</a></span></div>
    <?php endif; ?>
    <?php if (can('ai.admin') && ($aiC = \App\Services\Ai\Ai::config())['enabled'] && $aiC['budget'] > 0 && ($aiS = \App\Services\Ai\Ai::spent()) >= 0.8 * $aiC['budget']): ?>
      <div class="flash <?= $aiS >= $aiC['budget'] ? 'error' : 'warning' ?>" style="margin:12px 24px 0"><?= icon('sparkles', 16) ?><span>
        AI: <b>$<?= number_format($aiS, 2) ?></b> από $<?= number_format($aiC['budget'], 2) ?> του μηνιαίου ορίου<?= $aiS >= $aiC['budget'] ? ' — το AI σταμάτησε μέχρι την 1η του μήνα' : '' ?>.
        <a href="/ai?tab=usage">Χρήση →</a> · <a href="/settings#ai">Ρυθμίσεις →</a></span></div>
    <?php endif; ?>
    <?= $content ?>
  </main>
</div>
<?php
$tbItems = array_values(array_filter([
    ['picking', '/pick', 'scan', 'Picking', can('picking.run'), null],
    ['counts', '/counts', 'check', 'Απογραφή', can('counts.run'), $nCounts ?: null],
    ['issues', '/issues', 'alert', 'Ελλείψεις', can('stock.issues'), $nIssues ?: null],
    ['receive', '/receive', 'truck', 'Παραλαβή', can('receive.run'), $nRecv ?: null],
    ['execute', '/execute', 'play', 'Εκτέλεση', can('execute.run'), $nBatches ?: null],
    ['orders', '/orders', 'orders', 'Παραγγελίες', can('orders.view'), null],
    ['dashboard', '/dashboard', 'home', 'Αρχική', can('dashboard.view'), null],
], static fn($x) => $x[4]));
?>
<nav class="tbar" aria-label="Γρήγορη πλοήγηση">
  <?php foreach (array_slice($tbItems, 0, 3) as [$k, $h, $ic, $t, , $c]): ?>
    <a href="<?= $h ?>" class="<?= $nav === $k ? 'on' : '' ?>"><span class="tb-ic"><?= icon($ic, 21) ?><?php if ($c): ?><i class="num"><?= $c > 99 ? '99+' : $c ?></i><?php endif; ?></span><span><?= e($t) ?></span></a>
  <?php endforeach; ?>
  <button type="button" data-side-toggle><span class="tb-ic"><?= icon('menu', 21) ?></span><span>Άλλα</span></button>
</nav>
<div class="side-scrim" data-side-close hidden></div>
<script>window.KEYS = <?= json_encode(\App\Services\Shortcuts::client(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script>window.PRINT = <?= json_encode(\App\Services\Workstations::client(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script src="<?= asset('app.js') ?>"></script>
<?php if (ai_on() && !preg_match('#^/pick/\d+#', (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH))): ?>
<?= partial('partials/ai_drawer', ['assistant' => ai_on('assistant')]) ?>
<script src="<?= asset('ai.js') ?>"></script>
<?php elseif (ai_on()): ?><script src="<?= asset('ai.js') ?>"></script><?php endif; ?>
</body>
</html>
