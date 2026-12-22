<?php
use App\Carriers\Carriers;
use App\Services\Execute;
use App\Services\Fifo;
use App\Services\Workstations;

$sel = static fn(bool $c) => $c ? 'selected' : '';
// Σειρά παραστατικού: επιλογή από τη λίστα του SoftOne (ή «Άλλη» με αριθμό)
$seriesPick = static function (string $name, int $value, string $object, ?string $other = null, array $extra = []): string {
    $c = \App\Services\Series::cached($object);
    // Σειρές που υπάρχουν στις παραγγελίες αλλά όχι (ακόμη) στη λίστα του SoftOne
    foreach ($extra as $code => $label) {
        if (!in_array((int) $code, array_column($c['list'], 'code'), true)) {
            $c['list'][] = ['code' => (int) $code, 'name' => $label];
        }
    }
    $codes = array_column($c['list'], 'code');
    $h = '<span class="ser-pick"><select class="select" name="' . $name . '" data-series-sel>'
        . '<option value="">— Χωρίς σειρά —</option>';
    foreach ($c['list'] as $s) {
        $h .= '<option value="' . $s['code'] . '"' . ($s['code'] === $value ? ' selected' : '') . '>' . $s['code'] . ($s['name'] !== '' ? ' · ' . e($s['name']) : '') . '</option>';
    }
    if ($value > 0 && !in_array($value, $codes, true)) {
        $h .= '<option value="' . $value . '" selected>' . $value . ($c['list'] ? ' (δεν υπάρχει στη λίστα)' : '') . '</option>';
    }
    return $h . '<option value="__other">Άλλη σειρά (αριθμός)…</option></select>'
        . '<input class="input" name="' . ($other ?? $name . '_other') . '" inputmode="numeric" placeholder="Αριθμός σειράς" hidden data-series-other></span>';
};
$seriesBar = static function (string $objectInput, string $object): string {
    $c = \App\Services\Series::cached($object);
    $info = $c['at'] ? count($c['list']) . ' σειρές ' . e($object) . ' · ενημέρωση ' . dt($c['at']) : 'Η λίστα σειρών δεν έχει φορτωθεί ακόμη από το SoftOne.';
    return '<div class="ser-bar"><button type="button" class="btn sm" data-series-load="' . $objectInput . '">' . icon('sync', 15) . ' Σειρές από SoftOne</button>'
        . '<span class="muted" data-series-info>' . $info . '</span></div>';
};
$chk = static fn(bool $c) => $c ? 'checked' : '';
$panes = [
    ['soft1', 'link', 'Σύνδεση SoftOne', 'Web Services · custom υπηρεσίες'],
    ['payloads', 'database', 'Payloads Web Services', 'Τι στέλνεται στο SoftOne'],
    ['docs', 'orders', 'Παραστατικά', 'Μετασχηματισμός · εκτύπωση'],
    ['stock', 'box', 'Απόθεμα & κανόνας', 'Υπολογισμός διαθεσιμότητας'],
    ['exec', 'play', 'Εκτέλεση', 'Αυτοματισμοί · έλεγχος'],
    ['carriers', 'truck', 'Μεταφορείς', 'Voucher · API'],
    ['ship', 'tv', 'Αποστολές & οθόνη', 'Παρακολούθηση · αντικαταβολές · TV'],
    ['m365', 'users', 'Microsoft 365', 'Σύνδεση · Outlook · Teams · SharePoint'],
    ['printing', 'printer', 'Εκτυπωτές', 'Σταθμοί εργασίας'],
    ['keys', 'key', 'Συντομεύσεις', 'Πλήκτρα · κανόνες'],
    ['items', 'eye', 'Εμφάνιση ειδών', 'Στοιχεία ειδών · ποσά'],
    ['ai', 'sparkles', 'AI', 'Βοηθός · προτάσεις · κόστος'],
    ['reports', 'printer', 'Αναφορές & email', 'PDF ημέρας · SMTP'],
    ['general', 'settings', 'Γενικά', 'Αποστολέας · συγχρονισμός'],
    ['help', 'orders', 'Τεκμηρίωση', 'Εγχειρίδιο · δυνατότητες'],
];
$panes = array_values(array_filter($panes, static fn($p) => ($p[0] !== 'ai' || can('ai.admin')) && \App\Core\Modules::paneAllowed($p[0])));
// Ενότητες των modules πριν την τεκμηρίωση· η «Modules» στο τέλος
$help = array_pop($panes);
foreach (\App\Core\Modules::panes() as $mp) {
    $panes[] = [$mp[0], $mp[1], $mp[2], $mp[3], $mp[5] ?? 'system'];
}
$panes[] = ['modules', 'columns', 'Modules', 'Ενεργές λειτουργίες · άδεια'];
$panes[] = $help;
// Ομάδες του μενού ρυθμίσεων· οι ενότητες των modules δηλώνουν την ομάδα τους (6ο στοιχείο του 'settings'), αλλιώς «Σύστημα»
$navGroups = [
    'softone' => 'SoftOne',
    'flow' => 'Ροή αποθήκης',
    'ship' => 'Αποστολές',
    'station' => 'Σταθμοί & εμφάνιση',
    'integr' => 'Ενοποιήσεις',
    'system' => 'Σύστημα',
];
$paneGroup = ['soft1' => 'softone', 'payloads' => 'softone', 'docs' => 'softone', 'stock' => 'flow', 'exec' => 'flow', 'carriers' => 'ship', 'ship' => 'ship',
    'printing' => 'station', 'keys' => 'station', 'items' => 'station', 'm365' => 'integr', 'ai' => 'integr', 'reports' => 'integr', 'general' => 'system', 'modules' => 'system', 'help' => 'system'];
$navTree = array_fill_keys(array_keys($navGroups), []);
foreach ($panes as $p) {
    $g = $p[4] ?? ($paneGroup[$p[0]] ?? 'system');
    $navTree[isset($navGroups[$g]) ? $g : 'system'][] = $p;
}
$navTree = array_filter($navTree);
?>
<?php
$activeC = array_filter($carriers, static fn($c) => $c['mode'] !== 'off');
$liveC = array_filter($carriers, static fn($c) => $c['mode'] === 'live');
$wsActive = array_filter($workstations, static fn($w) => !empty($w['active']));
$s1ok = $mode === 'live' && !empty($v['url']) && !empty($v['username']);
$cards = [
    ['soft1', 'link', 'SoftOne', $s1ok ? 'Live' : ($mode === 'live' ? 'Ελλιπής σύνδεση' : 'Δοκιμαστικά δεδομένα'), $s1ok ? 'ok' : 'warn', $s1ok ? (string) parse_url((string) $v['url'], PHP_URL_HOST) : 'Ρυθμίστε τη σύνδεση'],
    ['carriers', 'truck', 'Μεταφορείς', count($activeC) . ' ενεργοί', $activeC ? 'ok' : 'warn', count($liveC) ? count($liveC) . ' με live API' : 'Κανένας με live API'],
    ['printing', 'printer', 'Σταθμοί εργασίας', count($wsActive) . ' ενεργοί', $wsActive ? 'ok' : 'warn', $hasCert ? 'Πιστοποιητικό QZ ✓' : 'Χωρίς πιστοποιητικό QZ'],
    ['general', 'sync', 'Συγχρονισμός', 'κάθε ' . (int) $app['sync_seconds'] . '″', 'ok', $lastSync ? 'τελευταίος ' . ago($lastSync) : 'δεν έχει γίνει ακόμα'],
];
?>
<?php
$navWarn = array_filter([
    'soft1' => $s1ok ? null : ($mode === 'live' ? 'Ελλιπής σύνδεση SoftOne' : 'Δοκιμαστικά δεδομένα — όχι live σύνδεση'),
    'carriers' => $activeC ? null : 'Κανένας ενεργός μεταφορέας',
    'printing' => $wsActive ? null : 'Κανένας ενεργός σταθμός εργασίας',
]);
?>
<div class="topbar"><div><h1>Ρυθμίσεις</h1><div class="sub">Σύνδεση με SoftOne και λειτουργία της εφαρμογής<?php if ($lastSave): ?> · <span class="muted">τελευταία αλλαγή <?= e(dt($lastSave['at'], 'd/m/Y H:i')) ?><?= $lastSave['name'] ? ' από ' . e($lastSave['name']) : '' ?></span><?php endif; ?></div></div>
  <div class="grow"></div>
  <a class="btn" href="/settings/export" title="Αντίγραφο όλων των ρυθμίσεων σε JSON, χωρίς κωδικούς, κλειδιά και tokens"><?= icon('upload', 16) ?><span class="hide-m"> Εξαγωγή ρυθμίσεων</span></a>
  <?php if (can('audit.view')): ?><a class="btn ghost" href="/audit" title="Ιστορικό αλλαγών ρυθμίσεων"><?= icon('activity', 16) ?><span class="hide-m"> Ιστορικό</span></a><?php endif; ?>
</div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <div class="set-overview">
    <?php foreach ($cards as [$pk, $ic, $t, $val, $tone, $sub]): ?>
      <a class="so-card" href="#<?= $pk ?>" data-pane="<?= $pk ?>">
        <span class="so-ic tone-<?= $tone ?>"><?= icon($ic, 18) ?></span>
        <span class="so-t"><small><?= e($t) ?></small><b><?= e($val) ?></b><em><?= e($sub) ?></em></span>
        <span class="so-dot tone-<?= $tone ?>"></span>
      </a>
    <?php endforeach; ?>
  </div>
  <form method="post" action="/settings" class="settings" autocomplete="off" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="_pane" value="soft1" data-pane-field>
    <div class="set-wrap">
      <nav class="set-nav" aria-label="Ενότητες ρυθμίσεων">
        <label class="set-search"><?= icon('search', 15) ?><input type="search" placeholder="Αναζήτηση ρύθμισης…" data-set-search data-no-dirty aria-label="Αναζήτηση ρύθμισης"><kbd>/</kbd></label>
        <div class="set-nohit" data-set-nohit hidden>Καμία ρύθμιση δεν ταιριάζει.</div>
        <?php foreach ($navTree as $gk => $gPanes): ?>
        <div class="set-grp" data-grp="<?= e($gk) ?>">
          <button type="button" class="set-grp-h" data-grp-toggle aria-expanded="true"><span><?= e($navGroups[$gk]) ?></span><i class="set-grp-dot" title="Μη αποθηκευμένες αλλαγές"></i><?= icon('chevron', 13) ?></button>
          <div class="set-grp-b">
        <?php foreach ($gPanes as [$k, $ic, $t, $s]): ?>
          <a href="#<?= $k ?>" data-pane="<?= $k ?>"><?= icon($ic, 17) ?><span><?= e($t) ?><small><?= e($s) ?></small></span><?php if (isset($navWarn[$k])): ?><i class="nav-st" title="<?= e($navWarn[$k]) ?>"></i><?php endif; ?><b class="nav-chg num" data-nav-chg hidden></b><i class="nav-dirty" title="Μη αποθηκευμένες αλλαγές"></i><b class="nav-hits" hidden></b></a>
        <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </nav>
      <div>

<!-- ============ Payloads Web Services ============ -->
<div class="set-pane" id="pane-payloads">
  <h2>Payloads Web Services</h2>
  <p class="lead">Χτίστε το JSON <b>κάθε κλήσης</b> προς το SoftOne: πεδία με σταθερές ή μεταβλητές, τύποι, αφαιρέσεις και συνθήκες, με ζωντανή προεπισκόπηση σε πραγματικά δεδομένα. Για κάθε κλήση φαίνονται και η αναμενόμενη απάντηση και η <b>τελευταία πραγματική κλήση</b>. Ο κωδικός και το clientID δεν εμφανίζονται ποτέ.</p>
  <?= partial('settings/_api_builder') ?>
</div>
<!-- ============ 1. Σύνδεση SoftOne ============ -->
<div class="set-pane" id="pane-soft1">
  <h2>Σύνδεση SoftOne</h2>
  <p class="lead">Η εφαρμογή κάνει <b>Login</b> μία φορά για να πάρει το <code>clientID</code> και μετά καλεί τις <b>custom υπηρεσίες</b> (script Web Services) του SoftOne σας.</p>
  <a class="ws-banner" href="#payloads" data-pane="payloads"><?= icon('database', 18) ?><span><b>Δείτε τα payloads των Web Services</b><small>Τι ακριβώς στέλνεται σε κάθε κλήση και τι απάντησε το SoftOne την τελευταία φορά</small></span><span class="ws-go">Άνοιγμα →</span></a>
  <section class="card">
    <div class="card-h"><?= icon('link') ?> Λειτουργία & διαπιστευτήρια
      <div class="grow"></div>
      <div class="seg sm" role="tablist">
        <label><input type="radio" name="mode" value="demo" <?= $chk($mode !== 'live') ?>>Δοκιμαστικά</label>
        <label><input type="radio" name="mode" value="live" <?= $chk($mode === 'live') ?>>Live</label>
      </div>
    </div>
    <div class="fgrid">
      <label class="f wide"><span>URL Web Services</span><input class="input" name="url" value="<?= e($v['url']) ?>" placeholder="https://xxxx.oncloud.gr/s1services"></label>
      <label class="f"><span>Χρήστης Web Services</span><input class="input" name="username" value="<?= e($v['username']) ?>"></label>
      <label class="f"><span>Κωδικός</span><input class="input" type="password" name="password" placeholder="<?= $hasPassword ? '•••••••• αποθηκευμένος (κενό = χωρίς αλλαγή)' : '' ?>" autocomplete="new-password"></label>
      <label class="f"><span>App ID</span><input class="input" name="appId" value="<?= e($v['appId']) ?>"></label>
      <label class="f"><span>Timeout (δευτ.)</span><input class="input" name="timeout" value="<?= e($v['timeout']) ?>" inputmode="numeric"></label>
    </div>
    <div class="sub-h">Επιλογή εταιρείας</div>
    <div class="fgrid">
      <label class="f"><span>Τρόπος σύνδεσης</span><select class="select" name="auth">
        <option value="login" <?= $sel($v['auth'] !== 'authenticate') ?>>Μόνο Login → clientID</option>
        <option value="authenticate" <?= $sel($v['auth'] === 'authenticate') ?>>Login + Authenticate (εταιρεία / υποκατάστημα)</option>
      </select></label>
      <label class="f"><span>Κλήση custom υπηρεσιών</span><select class="select" name="custom_session">
        <?php $cs = (string) (\App\Core\App::config('soft1.custom_session') ?: 'auto'); ?>
        <option value="auto" <?= $sel($cs === 'auto') ?>>Αυτόματα (με clientID· αν απορριφθεί, χωρίς)</option>
        <option value="client" <?= $sel($cs === 'client') ?>>Πάντα με clientID</option>
        <option value="none" <?= $sel($cs === 'none') ?>>Χωρίς clientID (ανοιχτές υπηρεσίες)</option>
      </select></label>
      <label class="f"><span>Company</span><input class="input" name="company" value="<?= e($v['company']) ?>" inputmode="numeric"></label>
      <label class="f"><span>Branch</span><input class="input" name="branch" value="<?= e($v['branch']) ?>" inputmode="numeric"></label>
      <label class="f"><span>Module</span><input class="input" name="module" value="<?= e($v['module']) ?>" inputmode="numeric"></label>
      <label class="f"><span>RefID</span><input class="input" name="refid" value="<?= e($v['refid']) ?>" inputmode="numeric"></label>
    </div>
    <div class="f-hint">Ο κωδικός αποθηκεύεται κρυπτογραφημένος. Company / Branch στέλνονται και ως παράμετροι στις custom υπηρεσίες.</div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('zap') ?> Υπηρεσίες
      <div class="grow"></div>
      <div class="seg sm">
        <label><input type="radio" name="api" value="custom" <?= $chk($v['api'] !== 'standard') ?>>Custom</label>
        <label><input type="radio" name="api" value="standard" <?= $chk($v['api'] === 'standard') ?>>Standard</label>
      </div>
    </div>
    <div class="flowchart"><span>1 · Login</span><i>→</i><span>clientID</span><i>→</i><span>2 · Παραγγελίες</span><i>→</i><span>3 · Απόθεμα</span><i>→</i><span>4 · Μετασχηματισμός</span><i>→</i><span>5 · Εκτύπωση</span></div>
    <div class="fgrid" data-api="custom">
      <label class="f"><span>Λήψη εκκρεμών παραγγελιών</span><input class="input mono" name="ep_orders" value="<?= e($v['endpoints']['orders'] ?? '') ?>" placeholder="JS/MysPicking/pendingOrders"></label>
      <label class="f"><span>Απόθεμα ειδών (προαιρετικό)</span><input class="input mono" name="ep_stock" value="<?= e($v['endpoints']['stock'] ?? '') ?>" placeholder="JS/MysPicking/stock"></label>
      <label class="f"><span>Εικόνες ειδών (προαιρετικό)</span><input class="input mono" name="ep_image" value="<?= e($v['endpoints']['image'] ?? '') ?>" placeholder="JS/Softify.API/GetItemImage"><small class="muted">Για εικόνες αποθηκευμένες ως αρχείο (binary) στο SoftOne: παίρνει <span class="mono">MTRL</span>, επιστρέφει <span class="mono">{"success":true,"image":"&lt;base64&gt;"}</span>. Κάθε εικόνα ζητείται μία φορά και αποθηκεύεται.</small></label>
      <label class="f"><span>Μετασχηματισμός παραγγελίας</span><input class="input mono" name="ep_convert" value="<?= e($v['endpoints']['convert'] ?? '') ?>" placeholder="JS/MysPicking/convert"></label>
      <label class="f"><span>Σειρές παραστατικών (προαιρετικό)</span><input class="input mono" name="ep_series" value="<?= e($v['endpoints']['series'] ?? '') ?>" placeholder="JS/MysPicking/series"><small class="muted">Παίρνει <span class="mono">OBJECT</span>, <span class="mono">SOSOURCE</span>, επιστρέφει γραμμές <span class="mono">SERIES</span> / <span class="mono">NAME</span>. Κενό = τυπική υπηρεσία <span class="mono">getSelectorData</span>.</small></label>
      <label class="f"><span>Ενδοδιακίνηση (ITEDOC)</span><input class="input mono" name="ep_transfer" value="<?= e($v['endpoints']['transfer'] ?? '') ?>" placeholder="JS/MysPicking/transfer"><small class="muted">Παίρνει <span class="mono">OBJECT</span> και <span class="mono">data</span> (ITEDOC, MTRDOC.WHOUSE / WHOUSESEC, ITELINES), επιστρέφει <span class="mono">{"success":true,"id":…,"fincode":"…"}</span>.</small></label>
      <label class="f"><span>Παραγγελίες σε προμηθευτή (παραλαβή)</span><input class="input mono" name="ep_purchases" value="<?= e($v['endpoints']['purchases'] ?? '') ?>" placeholder="JS/MysPicking/purchaseOrders"><small class="muted">Επιστρέφει τις ανοιχτές παραγγελίες αγοράς με τις γραμμές τους (προαιρετικά μία, με <span class="mono">FINDOC</span>).</small></label>
      <label class="f"><span>Παραλαβή εμπορευμάτων</span><input class="input mono" name="ep_receive" value="<?= e($v['endpoints']['receive'] ?? '') ?>" placeholder="JS/MysPicking/receive"><small class="muted">Δημιουργεί το παραστατικό παραλαβής από την παραγγελία αγοράς (<span class="mono">OBJECT</span>, <span class="mono">FINDOC</span>, <span class="mono">data</span>).</small></label>
      <?php if (\App\Core\Modules::on('orderedit')): ?><label class="f"><span>Αλλαγή παραγγελίας</span><input class="input mono" name="ep_orderedit" value="<?= e($v['endpoints']['orderedit'] ?? '') ?>" placeholder="JS/MysPicking/updateOrder"><small class="muted">Module «Επεξεργασία παραγγελιών»: παίρνει <span class="mono">FINDOC</span>, <span class="mono">CHANGES</span> (πεδίο, παλιά και νέα τιμή) και <span class="mono">data</span> με τα πεδία του παραστατικού.</small></label><?php else: ?><input type="hidden" name="ep_orderedit" value="<?= e($v['endpoints']['orderedit'] ?? '') ?>"><?php endif; ?>
          <?php if (\App\Core\Modules::on('returns')): ?><label class="f"><span>Επιστροφή (πιστωτικό)</span><input class="input mono" name="ep_returns" value="<?= e($v['endpoints']['returns'] ?? '') ?>" placeholder="JS/MysPicking/createReturn"><small class="muted">Module «Επιστροφές &amp; αλλαγές»: παίρνει <span class="mono">data</span> με το πιστωτικό και <span class="mono">RETURN</span> (είδη, λόγοι, κατάσταση, αλλαγές, επιστροφές χρημάτων). Κενό = setData.</small></label><?php else: ?><input type="hidden" name="ep_returns" value="<?= e($v['endpoints']['returns'] ?? '') ?>"><?php endif; ?>
      <label class="f"><span>Εκτύπωση παραστατικού (PDF)</span><input class="input mono" name="ep_print" value="<?= e($v['endpoints']['print'] ?: ($print['endpoint'] ?? '')) ?>" placeholder="JS/MysPicking/printDoc"></label>
    </div>
    <div class="fgrid" data-api="standard">
      <label class="f wide"><span>Custom SQL εκκρεμών παραγγελιών (SqlData)</span><input class="input mono" name="pending_sql" value="<?= e($v['pending_sql']) ?>"></label>
      <label class="f wide"><span>Custom SQL παραγγελιών σε προμηθευτή (SqlData, για την παραλαβή)</span><input class="input mono" name="purchase_sql" value="<?= e((string) ($v['purchase_sql'] ?? '')) ?>" placeholder="π.χ. MysPicking.PurchaseOrders"></label>
    </div>
    <details class="callout contract" data-api="custom">
      <summary><b>Συμβόλαιο κλήσεων</b><span class="muted">τι στέλνεται και τι αναμένεται από κάθε υπηρεσία</span></summary>
      κάθε υπηρεσία καλείται με <code>POST {URL}/{διαδρομή}</code> και σώμα JSON που περιέχει πάντα <code>clientID</code>, <code>appId</code>:<br>
      • <b>Παραγγελίες</b>: <code>{COMPANY, BRANCH}</code> → λίστα <code>[{FINDOC, HEADER:{TRNDATE, CustomerId, CustomerName, CustomerEmail, CarrierId, PaymentDesc, VoucherPieces, TotalAmount…}, DETAILS:[{MTRL, MTRLINES, MtrDim1, MtrDim2, CODE1, MtrlName, COLORCODE, SIZE, QTY1, PRICE, LINEVAL, ItemPosition, Qty1000, Qty2000…}]}]</code> (ItemPosition = θέση του είδους για τη διαδρομή picking · Qty1000 = απόθεμα κατανομής · οι υπόλοιποι <code>Qty&lt;χώρος&gt;</code> ενημερωτικά). Για voucher χρειάζονται επίσης στο HEADER: <code>CustomerPhone, ShipAddress, ShipCity, ShipZip</code> (και <code>LockerId</code> για locker). Δεκτή και η παλιά μορφή <code>{success, rows:[…]}</code>.<br>
      • <b>Απόθεμα</b>: <code>{COMPANY}</code> → <code>{success, rows:[{MTRL, STOCK}]}</code>· αν λείπει, χρησιμοποιείται η στήλη STOCK των παραγγελιών<br>
      • <b>Μετασχηματισμός</b>: <code>{OBJECT, FINDOC, data:{SALDOC, ITELINES, MTRDOC}}</code> → <code>{success, id, fincode}</code><br>
      • <b>Εκτύπωση</b>: <code>{OBJECT, KEY, TEMPLATE, FORM}</code> → <code>{success, url}</code> ή <code>{success, pdf: base64}</code><br>
      Σε λήξη session γίνεται νέο Login και μία επανάληψη· ο μετασχηματισμός <b>δεν</b> επαναλαμβάνεται ποτέ αυτόματα αν η απάντηση χαθεί.
    </details>
    <div class="callout" data-api="standard">Standard: ανάγνωση με <code>SqlData</code> και εγγραφή με <code>setData</code> των τυπικών Web Services του SoftOne.</div>
    <div class="test-row">
      <button type="button" class="btn" data-test="login"><?= icon('link', 16) ?> Δοκιμή Login</button>
      <button type="button" class="btn" data-test="pending"><?= icon('orders', 16) ?> Δοκιμή λήψης παραγγελιών</button>
      <a class="btn ghost" href="/soft1">Log κλήσεων →</a>
    </div>
    <div class="f-hint">Οι δοκιμές χρησιμοποιούν τις <b>αποθηκευμένες</b> τιμές — πατήστε πρώτα «Αποθήκευση».</div>
    <pre class="test-out" data-test-out hidden></pre>
  </section>
</div>

<!-- ============ 2. Παραστατικά ============ -->
<div class="set-pane" id="pane-docs">
  <h2>Παραστατικά</h2>
  <p class="lead">Ποιο παραστατικό δημιουργείται στο SoftOne από την παραγγελία, πότε, και πώς τυπώνεται.</p>
  <section class="card">
    <div class="card-h"><?= icon('orders') ?> Μετασχηματισμός παραγγελίας</div>
    <div class="fgrid">
      <label class="f"><span>Πότε γίνεται</span><select class="select" name="convert_mode">
        <option value="immediate" <?= $sel($app['convert_mode'] === 'immediate') ?>>Αμέσως, με την Εκτέλεση κάθε παραγγελίας</option>
        <option value="batch" <?= $sel($app['convert_mode'] === 'batch') ?>>Στο τέλος του batch, όλες μαζί</option>
      </select></label>
      <label class="f"><span>Object (προεπιλογή)</span><input class="input" name="exec_object" value="<?= e($exec['object'] ?? 'SALDOC') ?>"></label>
      <label class="f"><span>Σειρά παραστατικού (προεπιλογή)</span><?= $seriesPick('exec_series', (int) ($exec['series'] ?? 0), (string) ($exec['object'] ?? 'SALDOC') ?: 'SALDOC') ?></label>
      <label class="f"><span>Πεδίο για τον αριθμό voucher</span><input class="input mono" name="voucher_field" value="<?= e($exec['voucher_field'] ?? '') ?>" placeholder="π.χ. MTRDOC.CCCVOUCHER"></label>
      <label class="f wide"><span>Επιπλέον πεδία κεφαλίδας (JSON)</span><input class="input mono" name="exec_header" value="<?= e(($exec['header'] ?? []) ? json_encode($exec['header'], JSON_UNESCAPED_UNICODE) : '') ?>" placeholder='{"WHOUSE": 1000}'></label>
    </div>
    <?php
    $xObj = (string) ($exec['object'] ?? 'SALDOC') ?: 'SALDOC';
    $xSeen = [];
    foreach (\App\Core\App::db()->all('SELECT series, COUNT(*) AS n FROM orders WHERE tenant_id = {T} AND series IS NOT NULL GROUP BY series ORDER BY n DESC') as $r) {
        $xSeen[(int) $r['series']] = (int) $r['n'];
    }
    $xRule = static function (string $i, array $r) use ($seriesPick, $xObj, $xSeen): string {
        $p = 'exec_rules[' . $i . ']';
        $h = '<div class="xr-row" data-xr>'
            . '<label class="f"><span>Όταν η σειρά της παραγγελίας είναι</span>' . $seriesPick($p . '[from]', (int) ($r['from'] ?? 0), $xObj, $p . '[from_other]', array_map(static fn($n) => $n . ' παραγγελίες', $xSeen)) . '</label>'
            . '<i class="xr-arrow">→</i>'
            . '<label class="f xr-obj"><span>Object</span><input class="input mono" name="' . $p . '[object]" value="' . e((string) ($r['object'] ?? '')) . '" placeholder="' . e($xObj) . '"></label>'
            . '<label class="f"><span>Μετασχηματισμός σε σειρά</span>' . $seriesPick($p . '[series]', (int) ($r['series'] ?? 0), $xObj, $p . '[series_other]') . '</label>'
            . '<label class="f xr-head"><span>Επιπλέον πεδία (JSON)</span><input class="input mono" name="' . $p . '[header]" value="' . e(!empty($r['header']) ? json_encode($r['header'], JSON_UNESCAPED_UNICODE) : '') . '" placeholder=\'{"WHOUSE": 1000}\'></label>'
            . '<button type="button" class="btn ghost sm xr-del" data-xr-del title="Διαγραφή κανόνα">' . icon('trash', 15) . '</button></div>';
        return $h;
    };
    $xRules = (array) ($exec['rules'] ?? []);
    ?>
    <div class="xr" data-xr-list>
      <div class="xr-h"><b>Σενάρια ανά σειρά παραγγελίας</b><small class="muted">Κάθε σειρά παραγγελίας μετασχηματίζεται σε δικό της παραστατικό. Σειρά χωρίς κανόνα → η προεπιλογή πάνω.<?php if ($xSeen): ?> Σειρές στις παραγγελίες: <?php foreach ($xSeen as $s => $n): ?><span class="xr-seen<?= in_array($s, array_map(static fn($r) => (int) ($r['from'] ?? 0), $xRules), true) ? ' on' : '' ?>"><?= $s ?> <em><?= $n ?></em></span><?php endforeach; ?><?php endif; ?></small></div>
      <?php foreach ($xRules as $i => $r): ?><?= $xRule((string) $i, (array) $r) ?><?php endforeach; ?>
      <template data-xr-tpl><?= $xRule('__i__', []) ?></template>
      <button type="button" class="btn sm" data-xr-add><?= icon('plus', 15) ?> Κανόνας σειράς</button>
    </div>
    <?= $seriesBar('exec_object', $xObj) ?>
    <div class="f-hint"><b>Αμέσως:</b> Εκτέλεση → voucher → παραστατικό → εκτυπώσεις → επόμενη. <b>Στο τέλος του batch:</b> κάθε παραγγελία συσκευάζεται (voucher, ετικέτα) και ένα κουμπί μετασχηματίζει όλες μαζί. Οι γραμμές «διαβάζουν» την παραγγελία (<code>FINDOCS</code> / <code>MTRLINESS</code>) ώστε να ενημερώνεται το υπόλοιπό της.</div>
  </section>
  <?php $FX = \App\Services\StockFix::config(); ?>
  <section class="card" id="stockfix">
    <div class="card-h"><?= icon('box') ?> Διόρθωση αποθέματος (ελλείψεις στο ράφι)</div>
    <div class="fgrid">
      <label class="f"><span>Object</span><input class="input mono" name="fix_object" value="<?= e($FX['object']) ?>" placeholder="ITEDOC"></label>
      <label class="f"><span>Σειρά μείωσης (έλλειμμα)</span><?= $seriesPick('fix_series_minus', (int) $FX['series_minus'], $FX['object']) ?></label>
      <label class="f"><span>Σειρά αύξησης (πλεόνασμα)</span><?= $seriesPick('fix_series_plus', (int) $FX['series_plus'], $FX['object']) ?></label>
      <label class="f"><span>Αποστολή</span><select class="select" name="fix_mode"><?php foreach (\App\Services\StockFix::MODES as $k => $l): ?><option value="<?= $k ?>" <?= $sel($FX['mode'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f wide"><span>Επιπλέον πεδία κεφαλίδας (JSON)</span><input class="input mono" name="fix_header" value="<?= e($FX['header'] ? json_encode($FX['header'], JSON_UNESCAPED_UNICODE) : '') ?>" placeholder='{"WHOUSE": 1000}'></label>
    </div>
    <?= $seriesBar('fix_object', $FX['object']) ?>
    <div class="f-hint">Στις «Ελλείψεις» ο υπεύθυνος καταχωρεί πόσα μέτρησε στο ράφι. Η διαφορά από το απόθεμα του SoftOne στέλνεται ως παραστατικό αποθήκης με γραμμή <code>MTRL</code> / <code>QTY1</code> (και διαστάσεις χρώματος/μεγέθους όταν υπάρχουν): με τη σειρά μείωσης όταν λείπουν τεμάχια, με τη σειρά αύξησης όταν περισσεύουν. Χωρίς σειρά η μέτρηση καταγράφεται αλλά δεν στέλνεται.</div>
  </section>
  <?php $RC = \App\Services\Receiving::config(); ?>
  <section class="card" id="receive">
    <div class="card-h"><?= icon('download') ?> Παραλαβή εμπορευμάτων (από παραγγελία σε προμηθευτή)</div>
    <div class="fgrid">
      <label class="f"><span>Object</span><input class="input mono" name="rc_object" value="<?= e($RC['object']) ?>" placeholder="PURDOC"></label>
      <label class="f"><span>Σειρά παραλαβής (π.χ. δελτίο αγοράς)</span><?= $seriesPick('rc_series', (int) $RC['series'], $RC['object']) ?></label>
      <label class="f"><span>Αποθήκη παραλαβής</span><select class="select" name="rc_whouse"><?php foreach (\App\Services\Stores::seen() as $wc): ?><option value="<?= e($wc) ?>" <?= $sel($RC['whouse'] === $wc) ?>><?= e(\App\Services\Stores::label($wc)) ?> · <?= e($wc) ?></option><?php endforeach; ?></select></label>
      <label class="f wide"><span>Επιπλέον πεδία κεφαλίδας (JSON)</span><input class="input mono" name="rc_header" value="<?= e($RC['header'] ? json_encode($RC['header'], JSON_UNESCAPED_UNICODE) : '') ?>" placeholder='{"BRANCH": 1000}'></label>
      <label class="f toggle wide"><input type="checkbox" name="rc_over" value="1" <?= $chk($RC['over']) ?>><span><b>Επιτρέπεται παραλαβή πάνω από την παραγγελία</b><small>Αλλιώς η σάρωση σταματά στην ποσότητα που παραγγέλθηκε.</small></span></label>
      <label class="f toggle wide"><input type="checkbox" name="rc_extra" value="1" <?= $chk($RC['extra']) ?>><span><b>Επιτρέπονται είδη εκτός παραγγελίας</b><small>Ένα γνωστό είδος που δεν είναι στην παραγγελία προστίθεται ως νέα γραμμή χωρίς σύνδεση με την παραγγελία.</small></span></label>
    </div>
    <?= $seriesBar('rc_object', $RC['object']) ?>
    <div class="f-hint">Στην οθόνη <a href="/receive">«Παραλαβή»</a> ανοίγετε μια παραγγελία σε προμηθευτή και σαρώνετε ό,τι ήρθε. Με την καταχώριση δημιουργείται το παραστατικό με γραμμές που «διαβάζουν» την παραγγελία (<code>FINDOCS</code> / <code>MTRLINESS</code>) και τις ποσότητες που σαρώθηκαν· ό,τι δεν ήρθε μένει ανοιχτό στην παραγγελία.</div>
  </section>
  <?php $TR = \App\Services\Transfers::config(); $trSrc = array_values(array_filter(\App\Services\Stores::seen(), static fn($c) => !\App\Services\Stores::isMain($c))); ?>
  <section class="card" id="transfer">
    <div class="card-h"><?= icon('truck') ?> Ενδοδιακίνηση (μεταφορά μεταξύ χώρων)</div>
    <div class="fgrid">
      <label class="f"><span>Object</span><input class="input mono" name="tr_object" value="<?= e($TR['object']) ?>" placeholder="ITEDOC"></label>
      <label class="f"><span>Σειρά ενδοδιακίνησης</span><?= $seriesPick('tr_series', (int) $TR['series'], $TR['object']) ?></label>
      <label class="f"><span>Χώρος προορισμού</span><select class="select" name="tr_to"><?php foreach (\App\Services\Stores::mains() as $mc): ?><option value="<?= e($mc) ?>" <?= $sel($TR['to'] === $mc) ?>><?= e(\App\Services\Stores::label($mc)) ?> · <?= e($mc) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Προτεινόμενη ποσότητα</span><select class="select" name="tr_qty"><?php foreach (\App\Services\Transfers::QTY as $k => $l): ?><option value="<?= $k ?>" <?= $sel($TR['qty'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <div class="f wide"><span>Χώροι προέλευσης</span>
        <div class="tr-src"><?php foreach ($trSrc as $sc): ?><label class="tr-chk"><input type="checkbox" name="tr_sources[]" value="<?= e($sc) ?>" <?= $chk($TR['sources'] === [] || in_array($sc, $TR['sources'], true)) ?>> <?= e(\App\Services\Stores::label($sc)) ?> <small class="mono muted"><?= e($sc) ?></small></label><?php endforeach; ?>
        <?php if (!$trSrc): ?><span class="muted">Δεν υπάρχουν ενημερωτικοί χώροι (Απόθεμα &amp; κανόνας → Χώροι αποθήκης).</span><?php endif; ?></div></div>
      <label class="f wide"><span>Επιπλέον πεδία κεφαλίδας (JSON)</span><input class="input mono" name="tr_header" value="<?= e($TR['header'] ? json_encode($TR['header'], JSON_UNESCAPED_UNICODE) : '') ?>" placeholder='{"BRANCH": 1000}'></label>
    </div>
    <?= $seriesBar('tr_object', $TR['object']) ?>
    <div class="f-hint">Από την αναφορά <a href="/stock/stores">«Απόθεμα ανά χώρο»</a> επιλέγετε είδη με έλλειψη που υπάρχουν σε άλλον χώρο· δημιουργείται <b>ένα παραστατικό ανά χώρο προέλευσης</b> με <code>MTRDOC.WHOUSE</code> = προέλευση και <code>MTRDOC.WHOUSESEC</code> = προορισμός (ο κωδικός του <code>Qty&lt;χώρος&gt;</code>), γραμμές <code>MTRL</code> / <code>QTY1</code>. Η ποσότητα προτείνεται με βάση την επιλογή παραπάνω και αλλάζει πριν τη δημιουργία. Το JSON ρυθμίζεται στα <a href="#payloads" data-pane="payloads">Payloads Web Services</a> → Ενδοδιακίνηση.</div>
  </section>
  <section class="card pm-moved">
    <div class="card-h"><?= icon('sliders', 18) ?> Σύνθεση payload (JSON)</div>
    <div class="pm-moved-b"><p class="f-hint">Το JSON κάθε κλήσης προς το SoftOne — μετασχηματισμός, διόρθωση αποθέματος, εκτύπωση, παραγγελίες, απόθεμα, εικόνες, σειρές — χτίζεται πλέον στα <b>Payloads Web Services</b>, με κανόνες, συνθήκες και ζωντανή προεπισκόπηση.</p>
      <a class="btn sm" href="#payloads" data-pane="payloads"><?= icon('arrow-r', 14) ?> Άνοιγμα σύνθεσης payload</a></div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('printer') ?> Απόδειξη / τιμολόγιο SoftOne</div>
    <div class="fgrid">
      <label class="f toggle wide"><input type="checkbox" name="print_doc" value="1" <?= $chk($app['print_doc']) ?>><span><b>Αυτόματη εκτύπωση μετά τον μετασχηματισμό</b><small>Απενεργοποιήστε το αν την απόδειξη την εκδίδει / αποστέλλει ο πάροχος ηλεκτρονικής τιμολόγησης. Το κουμπί «Απόδειξη SoftOne» μένει πάντα διαθέσιμο.</small></span></label>
      <label class="f"><span>Φόρμα εκτύπωσης (TEMPLATE)</span><input class="input mono" name="print_template" value="<?= e($print['template'] ?? '') ?>" placeholder="π.χ. 102"></label>
      <label class="f"><span>Όψη (FORM), προαιρετικό</span><input class="input mono" name="print_form" value="<?= e($print['form'] ?? '') ?>"></label>
    </div>
    <div class="f-hint">Η υπηρεσία εκτύπωσης ορίζεται στη «Σύνδεση SoftOne». Σε δοκιμαστική λειτουργία τυπώνεται δείγμα PDF.</div>
  </section>
</div>

<!-- ============ 3. Απόθεμα & κανόνας ============ -->
<div class="set-pane" id="pane-stock">
  <h2>Απόθεμα & κανόνας διαθεσιμότητας</h2>
  <p class="lead">Πώς αποφασίζεται ποια είδη και ποιες παραγγελίες μπορούν να εκτελεστούν.</p>
  <section class="card rule-card" data-rule-builder>
    <div class="card-h"><?= icon('zap') ?> Κανόνας κατανομής <div class="grow"></div><span class="rule-sum" data-rule-sum><?= e(Fifo::describe($rule)) ?></span></div>
    <div class="rule-grid">
      <div class="rule-col">
        <h5><span class="rn">1</span> Κανόνες προτεραιότητας <small>εφαρμόζονται με αυτή τη σειρά, πριν τη βασική σειρά</small></h5>
        <div class="boosts">
          <?php foreach (Fifo::BOOSTS as $bk => [$bl, $bd]): ?>
            <label class="boost"><input type="checkbox" name="alloc_boosts[]" value="<?= $bk ?>" <?= $chk(in_array($bk, $rule['boosts'], true) && !($bk === 'urgent' && $rule['order'] === 'priority' && !in_array('urgent', (array) (\App\Core\App::config('app.alloc_boosts', []) ?: []), true))) ?>>
              <span><b><?= e($bl) ?></b><small><?= e($bd) ?></small></span></label>
            <?php if ($bk === 'carriers'): ?><div class="boost-sub"><input class="input sm mono" name="alloc_carriers" value="<?= e(implode(', ', $rule['boost_carriers'])) ?>" placeholder="κωδικοί SoftOne, π.χ. 105, S:110"></div><?php endif; ?>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="rule-col">
        <h5><span class="rn">2</span> Βασική σειρά <small>για όσες ισοβαθμούν στους κανόνες</small></h5>
        <label class="f"><select class="select" name="alloc_order"><?php foreach (Fifo::ORDERS as $k => $l): if ($k === 'priority') { continue; } ?><option value="<?= $k ?>" <?= $sel($rule['order'] === $k || ($k === 'fifo' && $rule['order'] === 'priority')) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <h5 style="margin-top:16px"><span class="rn">3</span> Περιορισμοί</h5>
        <div class="fgrid tight">
          <label class="f"><span>Απόθεμα ασφαλείας ανά είδος</span><span class="unit-in"><input class="input" type="number" min="0" max="1000" name="stock_reserve" value="<?= (int) $rule['reserve'] ?>"><em>τεμ.</em></span></label>
          <label class="f"><span>+ ποσοστό αποθέματος</span><span class="unit-in"><input class="input" type="number" min="0" max="90" name="stock_reserve_pct" value="<?= (int) $rule['reserve_pct'] ?>"><em>%</em></span></label>
          <label class="f"><span>Ελάχιστη κάλυψη για δέσμευση</span><span class="unit-in"><input class="input" type="number" min="0" max="100" step="5" name="alloc_min_cover" value="<?= (int) (\App\Core\App::config('app.alloc_min_cover', 0)) ?>"><em>%</em></span>
            <small class="f-sub">Κάτω από αυτό μια μερική παραγγελία δεν «κρατά» απόθεμα για να ολοκληρωθούν οι επόμενες.</small></label>
          <label class="f"><span>Ελάχιστη αξία μερικής</span><span class="unit-in"><input class="input" type="number" min="0" step="1" name="alloc_min_partial_value" value="<?= (float) $rule['min_partial_value'] ?>"><em>€</em></span>
            <small class="f-sub">Μερική κάλυψη μικρότερης αξίας λογίζεται «καμία» (δεν αξίζει αποστολή).</small></label>
        </div>
        <label class="f toggle wide"><input type="checkbox" name="alloc_all_or_nothing" value="1" <?= $chk($rule['all_or_nothing']) ?>><span><b>Όλα ή τίποτα</b><small>Ισοδύναμο με ελάχιστη κάλυψη 100%: μόνο πλήρως καλυπτόμενες παραγγελίες δεσμεύουν απόθεμα.</small></span></label>
        <label class="f wide" style="margin-top:10px"><span>Δέσμευση αποθέματος στην Εκτέλεση</span><select class="select" name="reserve_mode"><?php foreach (Execute::RESERVE as $k => $l): ?><option value="<?= $k ?>" <?= $sel($app['reserve_mode'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      </div>
    </div>
    <div class="sim">
      <div class="sim-h"><b><?= icon('activity', 15) ?> Προσομοίωση</b><span class="muted">Δείτε το αποτέλεσμα του κανόνα στις τωρινές παραγγελίες πριν τον αποθηκεύσετε.</span><div class="grow"></div>
        <button type="button" class="btn sm" data-rule-sim><?= icon('play', 14) ?> Προσομοίωση</button></div>
      <div class="sim-out" data-rule-out hidden></div>
    </div>
  </section>
  <?php $stMains = \App\Services\Stores::mains(); $stNames = \App\Services\Stores::names(); $stCodes = \App\Services\Stores::seen(); ?>
  <section class="card" id="stores" data-stores>
    <div class="card-h"><?= icon('database') ?> Χώροι αποθήκης</div>
    <div class="st-box">
      <p class="f-hint st-intro">Κάθε πεδίο <code>Qty&lt;κωδικός&gt;</code> στα DETAILS της υπηρεσίας παραγγελιών είναι ένας χώρος. Τσεκάρετε όσους χώρους μετρούν στην <b>κατανομή</b>: το άθροισμά τους είναι το απόθεμα για κατανομή, εκτέλεση και ελλείψεις (δεκτό και το παλιό <code>Ypol&lt;κωδικός&gt;</code>)· οι υπόλοιποι εμφανίζονται ενημερωτικά δίπλα στο απόθεμα — στις παραγγελίες, στο picking, στις ελλείψεις και στην αναφορά «Απόθεμα ανά χώρο».</p>
      <div class="st-head"><span>Πεδίο</span><span>Τίτλος</span><span>Μετρά στην κατανομή</span></div>
      <div data-st-rows>
        <?php foreach ($stCodes as $sc): $isMain = in_array($sc, $stMains, true); ?>
          <div class="st-row<?= $isMain ? ' main' : '' ?>" data-st-row="<?= e($sc) ?>">
            <span class="mono st-code">Qty<?= e($sc) ?></span>
            <input class="input sm" name="stock_names[<?= e($sc) ?>]" value="<?= e($stNames[$sc] ?? '') ?>" placeholder="<?= e(\App\Services\Stores::label($sc)) ?>" maxlength="40" aria-label="Τίτλος χώρου <?= e($sc) ?>">
            <label class="st-role"><input type="checkbox" name="stock_main[]" value="<?= e($sc) ?>" <?= $isMain ? 'checked' : '' ?> data-st-main><span class="st-role-on">Κατανομή</span><span class="st-role-off">Ενημερωτικός</span></label>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="st-add"><input class="input sm mono" data-st-code inputmode="numeric" placeholder="κωδικός, π.χ. 3000" aria-label="Κωδικός νέου χώρου"><button type="button" class="btn sm" data-st-add><?= icon('plus', 14) ?> Χώρος</button>
        <small class="muted">Οι χώροι που στέλνει το SoftOne προστίθενται μόνοι τους στον επόμενο συγχρονισμό.</small></div>
    </div>
  </section>
  <?php $coCfg = \App\Services\Cutoff::config(); $coList = \App\Services\Cutoff::couriers(); ?>
  <section class="card" id="cutoffs">
    <div class="card-h"><?= icon('clock') ?> Ώρες αναχώρησης courier</div>
    <div class="co-box">
      <input type="hidden" name="cutoff_form" value="1">
      <p class="f-hint">Η ώρα που περνά κάθε courier να παραλάβει. Στο Picking, την Εκτέλεση και την Αρχική φαίνεται αντίστροφη μέτρηση και πόσες παραγγελίες του δεν είναι ακόμη έτοιμες. Αφήστε κενή την ώρα για όσους δεν θέλετε. Για να μπαίνουν πρώτες στα batch, τσεκάρετε και τον κανόνα «Όσες προλαβαίνουν το σημερινό courier πρώτα» παραπάνω.</p>
      <?php if (!$coList): ?><div class="empty sm">Δεν υπάρχουν ακόμη παραγγελίες με τρόπο αποστολής· οι μεταφορείς εμφανίζονται εδώ μετά τον συγχρονισμό.</div><?php else: ?>
      <div class="co-head"><span>Μεταφορέας</span><span>Ώρα</span><span>Ημέρες</span></div>
      <?php foreach ($coList as $co): $cc = $coCfg[$co['code']] ?? null; ?>
        <div class="co-row">
          <span><b><?= e($co['name'] ?: $co['code']) ?></b> <small class="muted mono"><?= e($co['code']) ?></small></span>
          <input class="input sm mono" type="time" name="cutoff_time[<?= e($co['code']) ?>]" value="<?= e($cc['time'] ?? '') ?>" aria-label="Ώρα αναχώρησης <?= e($co['name'] ?: $co['code']) ?>">
          <span class="co-days"><?php foreach (\App\Services\Cutoff::DAYS as $dn => $dl): ?><label><input type="checkbox" name="cutoff_days[<?= e($co['code']) ?>][]" value="<?= $dn ?>" <?= in_array($dn, $cc['days'] ?? [1, 2, 3, 4, 5], true) ? 'checked' : '' ?>><span><?= $dl ?></span></label><?php endforeach; ?></span>
        </div>
      <?php endforeach; ?>
      <?php endif; ?>
      <label class="f co-buf"><span>Να είναι όλα έτοιμα</span><span class="unit-in"><input class="input" type="number" min="0" max="240" step="5" name="cutoff_buffer" value="<?= \App\Services\Cutoff::buffer() ?>"><em>λεπτά πριν</em></span>
        <small class="f-sub">Από εκεί και πέρα η ένδειξη γίνεται κόκκινη αν υπάρχουν ακόμη παραγγελίες που δεν μαζεύτηκαν.</small></label>
    </div>
  </section>
  <section class="card">
    <div class="card-h"><?= icon('box') ?> Ανάλυση υπολογισμού <div class="grow"></div><a class="btn sm" href="/stock">Ζωντανή ανάλυση ανά είδος →</a></div>
    <div class="kpis" style="padding:14px 18px 0;margin:0">
      <div class="kpi"><small>Εκκρεμείς παραγγελίες</small><b><?= $stockKpi['orders'] ?></b></div>
      <div class="kpi ok"><small>Πλήρης κάλυψη</small><b><?= $stockKpi['full'] ?></b></div>
      <div class="kpi warn"><small>Μερική</small><b><?= $stockKpi['partial'] ?></b></div>
      <div class="kpi bad"><small>Καμία</small><b><?= $stockKpi['none'] ?></b></div>
    </div>
    <ol class="algo">
      <li><b>Πηγή αποθέματος.</b> Σε κάθε συγχρονισμό έρχεται το απόθεμα του SoftOne ανά είδος (στήλη <code>STOCK</code> των παραγγελιών ή η υπηρεσία «Απόθεμα»). Παραστατικά που έχουν ήδη μετασχηματιστεί έχουν μειώσει το απόθεμα στο SoftOne, άρα δεν ξαναμετρώνται.</li>
      <li><b>Διαθέσιμο</b> = απόθεμα − απόθεμα ασφαλείας (τώρα <b><?= (int) $rule['reserve'] ?></b> τεμ.<?= $rule['reserve_pct'] ? ' + <b>' . (int) $rule['reserve_pct'] . '%</b>' : '' ?> ανά είδος). Ποτέ αρνητικό.</li>
      <li><b>Σειρά προτεραιότητας.</b>
        <?= $app['reserve_mode'] === 'strict'
            ? 'Πρώτα οι παραγγελίες που έχουν ήδη <b>συσκευαστεί</b>, έπειτα <b>όλες οι υπόλοιπες</b> (σε batch ή όχι) με τη σειρά του κανόνα — η ένταξη σε batch δεν δίνει προτεραιότητα.'
            : 'Πρώτα οι παραγγελίες που είναι ήδη <b>σε batch</b> (δουλεύονται), έπειτα οι εκκρεμείς με τη σειρά του κανόνα.' ?>
        Κανόνας: <b><?= e(Fifo::describe($rule)) ?></b>· ισοπαλίες κατά ημερομηνία και αριθμό παραγγελίας.</li>
      <li><b>Κατανομή.</b> Για κάθε παραγγελία με τη σειρά, κάθε γραμμή παίρνει <code>min(ζητούμενα, διαθέσιμο που απέμεινε)</code> και το διαθέσιμο μειώνεται για τις επόμενες.
        <?= $rule['min_cover'] ? ' Αν μια εκκρεμής παραγγελία καλύπτεται κάτω από <b>' . (int) $rule['min_cover'] . '%</b>, επιστρέφει ό,τι πήρε.' : '' ?><?= $rule['min_partial_value'] > 0 ? ' Μερική κάλυψη κάτω από <b>' . money($rule['min_partial_value']) . '</b> λογίζεται «καμία».' : '' ?></li>
      <li><b>Χαρακτηρισμός.</b> <span class="badge ok">Πλήρης</span> όλες οι γραμμές καλύφθηκαν · <span class="badge warn">Μερική</span> κάποιες · <span class="badge bad">Καμία</span>. Το «Φέρε μου τις επόμενες» διαλέγει με αυτή τη σειρά.</li>
      <li><b>Στην Εκτέλεση</b> (<?= e(Execute::RESERVE[$app['reserve_mode']]) ?>):
        <ul>
          <li><b>Επιτρέπεται πάντα:</b> εκτελείται ό,τι μαζεύτηκε· το απόθεμα είναι μόνο ενδεικτικό.</li>
          <li><b>Μόνο ό,τι καλύπτει το απόθεμα:</b> εκτελείται η κατανεμημένη ποσότητα κάθε γραμμής· τα υπόλοιπα μένουν ανοιχτά στην παραγγελία του SoftOne.</li>
          <li><b>Αυστηρή:</b> πριν την Εκτέλεση ο υπολογισμός ξανατρέχει· αν κάποιο είδος της παραγγελίας είναι δεσμευμένο σε προηγούμενη, η παραγγελία <b>κλειδώνει</b> (🔒) και δεν εκτελείται. Π.χ. Α: είδος 1 (απόθεμα 1) + είδος 2 → η Β με το είδος 1 περιμένει.</li>
        </ul></li>
      <li><b>Πότε ξαναϋπολογίζεται:</b> σε κάθε συγχρονισμό, σε δημιουργία / αποδέσμευση batch, σε Εκτέλεση με αυστηρή δέσμευση και όταν αλλάζει ο κανόνας εδώ.</li>
    </ol>
  </section>
</div>

<!-- ============ 4. Εκτέλεση ============ -->
<div class="set-pane" id="pane-exec">
  <h2>Εκτέλεση</h2>
  <p class="lead">Τι γίνεται αυτόματα όταν πατάτε «Εκτέλεση» σε μια παραγγελία.</p>
  <section class="card">
    <div class="card-h"><?= icon('play') ?> Αυτοματισμοί</div>
    <div class="fgrid">
      <label class="f toggle"><input type="checkbox" name="voucher_on_execute" value="1" <?= $chk($app['voucher_on_execute']) ?>><span><b>Αυτόματη έκδοση voucher</b><small>Εκδίδεται το voucher του μεταφορέα και ο αριθμός γράφεται στο παραστατικό.</small></span></label>
      <label class="f toggle"><input type="checkbox" name="print_label" value="1" <?= $chk(in_array($app['print_after'], ['label', 'both'], true)) ?>><span><b>Αυτόματη εκτύπωση ετικέτας voucher</b><small>Μόλις εκδοθεί το voucher.</small></span></label>
      <label class="f toggle"><input type="checkbox" name="print_slip" value="1" <?= $chk(in_array($app['print_after'], ['slip', 'both'], true)) ?>><span><b>Αυτόματη εκτύπωση δελτίου συσκευασίας</b><small>Λίστα ειδών για το δέμα.</small></span></label>
      <label class="f toggle"><input type="checkbox" name="require_check" value="1" <?= $chk($app['require_check']) ?>><span><b>Υποχρεωτικός έλεγχος με scan</b><small>Κάθε τεμάχιο σκανάρεται πριν την Εκτέλεση. Αλλιώς ο έλεγχος είναι προαιρετικός.</small></span></label>
    </div>
  </section>
  <section class="card" id="picking">
    <div class="card-h"><?= icon('scan') ?> Picking</div>
    <div class="fgrid">
      <label class="f"><span>Μέγιστο παραγγελιών ανά batch</span><input class="input" name="batch_max" value="<?= (int) $app['batch_max'] ?>" inputmode="numeric" data-tote-calc></label>
      <label class="f"><span>Γρήγορη επιλογή παραγγελιών</span><span class="unit-in"><input class="input" type="number" min="0" max="500" name="quick_select" value="<?= (int) $app['quick_select'] ?>" inputmode="numeric"><em>παραγγελίες</em></span>
        <small class="f-sub">Κουμπί «Πρώτες N» στις Παραγγελίες: τσεκάρει τις πρώτες N της λίστας (με τη σειρά και τα φίλτρα που φαίνονται) για νέο batch. 0 = χωρίς κουμπί.</small></label>
    </div>
    <?php $TO = $app['totes']; $TS = \App\Services\Totes::class; ?>
    <div class="tote-cfg" data-tote-cfg>
      <div class="tote-cfg-h"><b>Τελάρα</b><span class="muted">Πώς μοιράζονται οι παραγγελίες του batch στο καρότσι του picker.</span></div>
      <div class="plt">
        <?php foreach ($TS::MODES as $k => [$t, $d]): ?>
          <label class="plt-o"><input type="radio" name="tote_mode" value="<?= $k ?>" <?= $chk($TO['mode'] === $k) ?> data-tote-calc><b><?= e($t) ?></b><small><?= e($d) ?></small></label>
        <?php endforeach; ?>
      </div>
      <div class="fgrid">
        <label class="f" data-tote-show="order shared"><span>Μέγιστος αριθμός τελάρων ανά batch</span><span class="unit-in"><input class="input" type="number" min="1" max="200" name="tote_max" value="<?= (int) $TO['max'] ?>" inputmode="numeric" data-tote-calc><em>τελάρα</em></span>
          <small class="f-sub">Όσες θέσεις έχει το καρότσι.</small></label>
        <label class="f" data-tote-show="shared"><span>Παραγγελίες ανά τελάρο</span><span class="unit-in"><input class="input" type="number" min="2" max="50" name="tote_per" value="<?= (int) $TO['per'] ?>" inputmode="numeric" data-tote-calc><em>παραγγελίες</em></span></label>
        <label class="f" data-tote-show="order shared"><span>Σειρά ανάθεσης τελάρων</span><select class="select" name="tote_order"><?php foreach ($TS::ORDER as $k => $l): ?><option value="<?= $k ?>" <?= $sel($TO['order'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
          <small class="f-sub">Ανά μεταφορέα: σε κοινά τελάρα δεν μπαίνουν μαζί παραγγελίες διαφορετικού μεταφορέα.</small></label>
      </div>
      <p class="tote-sum" data-tote-sum></p>
    </div>
    <div class="fgrid" style="margin-top:12px">
      <label class="f toggle"><input type="checkbox" name="pick_multi" value="1" <?= $chk($app['pick_multi']) ?>><span><b>Πολλοί picker στο ίδιο batch</b><small>Δύο ή περισσότεροι μαζεύουν ταυτόχρονα το ίδιο picking και βλέπουν ζωντανά ο ένας τις κινήσεις του άλλου. Αλλιώς το batch κλειδώνει σε όποιον το ξεκίνησε (ελευθερώνεται μετά από <?= \App\Services\Picking::LOCK_MINUTES ?>′ αδράνειας ή με «Ανάληψη»).</small></span></label>
      <label class="f toggle"><input type="checkbox" name="stock_hold" value="1" <?= $chk($app['stock_hold']) ?>><span><b>Πάγωμα ειδών με απόκλιση</b><small>Όταν ο picker δηλώνει ότι κάτι λείπει από το ράφι, το είδος δεν δεσμεύεται σε νέες παραγγελίες μέχρι να ελεγχθεί στις «Ελλείψεις».</small></span></label>
    </div>
  </section>
  <script>
  (function () {
    var box = document.querySelector('[data-tote-cfg]'); if (!box) { return; }
    var form = box.closest('form') || document, val = function (n) { var el = form.querySelector('[name="' + n + '"]'); return el ? el.value : ''; };
    var calc = function () {
      var m = (form.querySelector('[name="tote_mode"]:checked') || {}).value || 'order';
      var bm = Math.max(1, parseInt(val('batch_max'), 10) || 30), mx = Math.max(1, parseInt(val('tote_max'), 10) || 1), per = Math.max(2, parseInt(val('tote_per'), 10) || 2);
      box.querySelectorAll('[data-tote-show]').forEach(function (el) { el.hidden = el.dataset.toteShow.split(' ').indexOf(m) < 0; });
      var cap = m === 'single' ? bm : Math.min(bm, m === 'shared' ? mx * per : mx);
      box.querySelector('[data-tote-sum]').innerHTML = m === 'single'
        ? 'Ένα τελάρο για όλο το batch · έως <b>' + cap + '</b> παραγγελίες (όριο παραγγελιών ανά batch).'
        : 'Ένα batch χωράει έως <b>' + cap + '</b> παραγγελίες' + (cap < (m === 'shared' ? mx * per : mx) ? ' (όριο παραγγελιών ανά batch)' : (m === 'shared' ? ' (' + mx + ' τελάρα × ' + per + ')' : ' (' + mx + ' τελάρα)')) + (cap < bm ? ' · περιορίζει το όριο των ' + bm + ' παραγγελιών.' : '.');
    };
    form.addEventListener('input', function (e) { if (e.target.matches('[data-tote-calc]')) { calc(); } });
    form.addEventListener('change', function (e) { if (e.target.matches('[data-tote-calc]')) { calc(); } });
    calc();
  })();
  </script>
  <?php $SH = \App\Services\Shortage::class; $SHT = $SH::templates(); ?>
  <section class="card" id="shortages">
    <div class="card-h"><?= icon('alert') ?> Παραγγελίες με έλλειψη</div>
    <div class="fgrid">
      <label class="f"><span>Όταν λείπει κάτι μετά το picking</span><select class="select" name="short_policy"><?php foreach ($SH::POLICIES as $k => $l): ?><option value="<?= $k ?>" <?= $sel($SH::policy() === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Όνομα καταστήματος στα μηνύματα</span><input class="input" name="short_shop" maxlength="80" value="<?= e((string) \App\Core\App::config('app.short_shop', '')) ?>" placeholder="<?= e((string) \App\Core\App::config('app.company_name', '')) ?>"></label>
    </div>
    <div class="f-hint"><b>Αποφασίζει ο υπεύθυνος:</b> η παραγγελία δεν εκτελείται μέχρι να επιλεγεί μερική αποστολή, ακύρωση υπολοίπου, αναμονή ή πρόταση αντικατάστασης στις «Ελλείψεις». Με τις αυτόματες επιλογές η απόφαση παίρνεται στο τέλος του picking (παραγγελία χωρίς κανένα τεμάχιο μπαίνει πάντα σε αναμονή). Μετά από μερική αποστολή, το υπόλοιπο επιστρέφει στις εκκρεμείς όταν το SoftOne το δώσει ξανά ως εκκρεμές.</div>
    <div class="sh-tpls">
      <small class="muted">Πρότυπα μηνυμάτων προς τον πελάτη · μεταβλητές: <?php foreach ($SH::PLACEHOLDERS as $k => $l): ?><code title="<?= e($l) ?>"><?= e($k) ?></code> <?php endforeach; ?></small>
      <?php foreach ($SH::DECISIONS as $k => [$lbl]): ?>
      <details class="sh-tpl"><summary><?= e($lbl) ?></summary>
        <label class="f"><span>Θέμα</span><input class="input" name="short_msg[<?= $k ?>][subject]" value="<?= e($SHT[$k]['subject']) ?>" maxlength="200"></label>
        <label class="f"><span>Κείμενο</span><textarea class="input" rows="9" name="short_msg[<?= $k ?>][body]" maxlength="3000"><?= e($SHT[$k]['body']) ?></textarea></label>
      </details>
      <?php endforeach; ?>
      <small class="muted">Κενό πεδίο = το προεπιλεγμένο κείμενο.</small>
    </div>
  </section>
  <?php $P = $app['picklist']; $PL = \App\Services\PickList::class; ?>
  <section class="card" id="picklist">
    <div class="card-h"><?= icon('printer') ?> Picking list (αναφορά)
      <?php if ($app['picklist_preview']): ?><a class="btn sm" style="margin-left:auto" target="_blank" href="/pick/<?= (int) $app['picklist_preview'] ?>/print"><?= icon('eye', 15) ?> Προεπισκόπηση</a><?php endif; ?></div>
    <p class="muted" style="margin:0 0 12px">Τι τυπώνεται στο φύλλο συλλογής. Ομαδοποίηση, πρότυπο, «μόνο εκκρεμή» και «φύλλο ανά ζώνη» αλλάζουν και προσωρινά από την ίδια τη σελίδα εκτύπωσης.</p>
    <div class="plt" role="group" aria-label="Πρότυπο">
      <?php foreach (['detailed' => ['Αναλυτικό', 'A4 · εικόνες, θέσεις, τελάρα, άλλοι χώροι'], 'compact' => ['Συμπαγές', 'A4 · πυκνό, χωρίς εικόνες, περισσότερες γραμμές'], 'thermal' => ['Θερμικό 80mm', 'Ρολό · μία στάση ανά μπλοκ']] as $k => [$t, $d]): ?>
        <label class="plt-o"><input type="radio" name="pl_template" value="<?= $k ?>" <?= $chk($P['template'] === $k) ?> data-pl-tpl><b><?= $t ?></b><small><?= $d ?></small></label>
      <?php endforeach; ?>
    </div>
    <div class="fgrid">
      <label class="f"><span>Τίτλος</span><input class="input" name="pl_title" value="<?= e($P['title']) ?>" maxlength="80"></label>
      <label class="f"><span>Ομαδοποίηση</span><select class="select" name="pl_group"><?php foreach ($PL::GROUPS as $k => $l): ?><option value="<?= $k ?>" <?= $sel($P['group'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Ταξινόμηση</span><select class="select" name="pl_sort"><?php foreach ($PL::SORTS as $k => $l): ?><option value="<?= $k ?>" <?= $sel($P['sort'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Σελίδα</span><select class="select" name="pl_orientation"><option value="portrait" <?= $sel($P['orientation'] === 'portrait') ?>>A4 κάθετη</option><option value="landscape" <?= $sel($P['orientation'] === 'landscape') ?>>A4 οριζόντια</option></select></label>
      <label class="f"><span>Μέγεθος γραμμάτων</span><select class="select" name="pl_font"><?php foreach (['s' => 'Μικρά', 'm' => 'Κανονικά', 'l' => 'Μεγάλα'] as $k => $l): ?><option value="<?= $k ?>" <?= $sel($P['font'] === $k) ?>><?= $l ?></option><?php endforeach; ?></select></label>
    </div>
    <div class="pl-cfg">
      <fieldset><legend>Στήλες ειδών</legend>
        <?php foreach ($PL::COLUMNS as $k => [$l]): ?><label class="chk"><input type="checkbox" name="pl_columns[]" value="<?= $k ?>" <?= $chk(in_array($k, $P['columns'], true)) ?>><span><?= e($l) ?></span></label><?php endforeach; ?>
      </fieldset>
      <fieldset><legend>Πίνακας τελάρων</legend>
        <label class="chk strong"><input type="checkbox" name="pl_totes_table" value="1" <?= $chk($P['totes_table']) ?>><span>Εμφάνιση πίνακα τελάρων</span></label>
        <?php foreach ($PL::TOTE_COLUMNS as $k => [$l]): ?><label class="chk"><input type="checkbox" name="pl_tote_columns[]" value="<?= $k ?>" <?= $chk(in_array($k, $P['tote_columns'], true)) ?>><span><?= e($l) ?></span></label><?php endforeach; ?>
      </fieldset>
      <fieldset><legend>Εμφάνιση</legend>
        <label class="chk"><input type="checkbox" name="pl_show_company" value="1" <?= $chk($P['show_company']) ?>><span>Στοιχεία εταιρείας</span></label>
        <label class="chk"><input type="checkbox" name="pl_show_meta" value="1" <?= $chk($P['show_meta']) ?>><span>Picker, πλήθη, ώρα εκτύπωσης</span></label>
        <label class="chk"><input type="checkbox" name="pl_group_totals" value="1" <?= $chk($P['group_totals']) ?>><span>Σύνολα ανά ομάδα</span></label>
        <label class="chk"><input type="checkbox" name="pl_signatures" value="1" <?= $chk($P['signatures']) ?>><span>Γραμμές υπογραφής (συλλογή / έλεγχος / συσκευασία)</span></label>
        <label class="chk"><input type="checkbox" name="pl_qr" value="1" <?= $chk($P['qr']) ?>><span>QR του batch (ανοίγει το picking στο κινητό)</span></label>
        <label class="chk"><input type="checkbox" name="pl_tote_colors" value="1" <?= $chk($P['tote_colors']) ?>><span>Χρώμα ανά τελάρο (T1 μπλε, T2 κόκκινο…)</span></label>
        <label class="chk"><input type="checkbox" name="pl_page_numbers" value="1" <?= $chk($P['page_numbers']) ?>><span>Αρίθμηση σελίδων και ώρα στο υποσέλιδο</span></label>
      </fieldset>
      <fieldset><legend>Διαδρομή &amp; ζώνες</legend>
        <label class="chk strong"><input type="checkbox" name="pl_zones" value="1" <?= $chk($P['zones']) ?>><span>Επικεφαλίδα ανά ζώνη με υποσύνολα (στην ομαδοποίηση ανά θέση)</span></label>
        <label class="f" style="margin:6px 0 4px"><span>Ζώνη από τη θέση</span><select class="select" name="pl_zone_by"><?php foreach ($PL::ZONE_BY as $k => $l): ?><option value="<?= $k ?>" <?= $sel($P['zone_by'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
        <label class="chk"><input type="checkbox" name="pl_zone_break" value="1" <?= $chk($P['zone_break']) ?>><span>Νέα σελίδα σε κάθε ζώνη</span></label>
        <label class="chk"><input type="checkbox" name="pl_split" value="1" <?= $chk($P['split']) ?>><span>Ξεχωριστό φύλλο ανά ζώνη (πολλοί pickers)</span></label>
        <label class="chk"><input type="checkbox" name="pl_nobin_section" value="1" <?= $chk($P['nobin_section']) ?>><span>Ενότητα «Χωρίς θέση» στο τέλος</span></label>
      </fieldset>
      <fieldset><legend>Αυτόματη εκτύπωση</legend>
        <label class="chk strong"><input type="checkbox" name="pl_autoprint" value="1" <?= $chk($P['autoprint']) ?>><span>Εκτύπωση μόλις δημιουργηθεί batch</span></label>
        <small class="muted">Στον εκτυπωτή «Picking list» του σταθμού εργασίας (QZ Tray / kiosk = χωρίς παράθυρο, αλλιώς παράθυρο εκτύπωσης).</small>
      </fieldset>
    </div>
    <label class="f wide" style="margin-top:12px"><span>Σημείωση στο τέλος</span><textarea class="input" name="pl_footer" rows="2" maxlength="300" placeholder="π.χ. Τα ελλείποντα σημειώνονται με Χ και παραδίδονται στον υπεύθυνο."><?= e($P['footer']) ?></textarea></label>
    <?php if ($app['picklist_preview']): ?>
    <div class="pl-prev" data-pl-prev="<?= (int) $app['picklist_preview'] ?>">
      <div class="pl-prev-h"><b>Ζωντανή προεπισκόπηση</b><span class="muted">με τις ρυθμίσεις της φόρμας, πριν την αποθήκευση · batch #<?= (int) $app['picklist_preview'] ?></span><div class="grow"></div>
        <a class="btn sm ghost" target="_blank" data-pl-open href="/pick/<?= (int) $app['picklist_preview'] ?>/print"><?= icon('eye', 14) ?> Σε νέα καρτέλα</a></div>
      <iframe title="Προεπισκόπηση picking list" data-pl-frame loading="lazy"></iframe>
    </div>
    <?php else: ?><p class="muted" style="margin-top:10px">Η ζωντανή προεπισκόπηση εμφανίζεται όταν υπάρχει ανοιχτό batch.</p><?php endif; ?>
  </section>
  <script>
  (function () {
    var card = document.getElementById('picklist'); if (!card) { return; }
    // Πρότυπα: προρυθμίζουν πεδία (μετά αλλάζουν ελεύθερα)
    var set = function (n, v) { card.querySelectorAll('[name="' + n + '"]').forEach(function (el) { if (el.type === 'checkbox') { el.checked = !!v; } else { el.value = v; } }); };
    var col = function (k, on) { var el = card.querySelector('[name="pl_columns[]"][value="' + k + '"]'); if (el) { el.checked = on; } };
    card.querySelectorAll('[data-pl-tpl]').forEach(function (r) {
      r.addEventListener('change', function () {
        if (r.value === 'compact') { set('pl_font', 's'); set('pl_orientation', 'portrait'); col('image', false); col('linebc', false); }
        if (r.value === 'detailed') { set('pl_font', 'm'); col('image', true); }
        if (r.value === 'thermal') { col('image', false); set('pl_totes_table', true); }
        refresh();
      });
    });
    var box = card.querySelector('[data-pl-prev]'); if (!box) { return; }
    var fr = box.querySelector('[data-pl-frame]'), open = box.querySelector('[data-pl-open]'), t = null;
    var url = function () {
      var p = new URLSearchParams(); p.set('pv', '1');
      card.querySelectorAll('[name^="pl_"]').forEach(function (el) {
        if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) { return; }
        p.append(el.name, el.value);
      });
      return '/pick/' + box.dataset.plPrev + '/print?' + p.toString();
    };
    var refresh = function () { clearTimeout(t); t = setTimeout(function () { var u = url(); fr.src = u; open.href = u; }, 350); };
    card.addEventListener('input', refresh); card.addEventListener('change', refresh);
    window.plPreviewRefresh = refresh;
    new IntersectionObserver(function (en, ob) { if (en[0].isIntersecting) { refresh(); ob.disconnect(); } }).observe(box);
  })();
  </script>
</div>

<!-- ============ 5. Μεταφορείς ============ -->
<div class="set-pane" id="pane-carriers">
  <h2>Μεταφορείς</h2>
  <p class="lead">Κωδικοί τρόπου αποστολής του SoftOne (SHIPMENT) → μεταφορέας, και σύνδεση με τα συστήματά τους. Ο μεταφορέας αλλάζει και ανά παραγγελία στην Εκτέλεση.</p>
  <section class="card">
    <div class="carriers">
      <?php
      $mTone = ['off' => '', 'simple' => 'info', 'manual' => 'info', 'test' => 'warn', 'live' => 'ok'];
      foreach (Carriers::all() as $code => $cat): [$name, $color, $fields] = $cat; $cc = $carriers[$code]; $custom = Carriers::isCustom($code);
        $base = Carriers::CATALOG[$code] ?? [$name, $color];
        $allowed = $custom || $code === 'STORE' ? ['off', 'simple', 'manual'] : array_values(array_diff(array_keys(Carriers::MODES), in_array($code, Carriers::LIVE, true) ? [] : ['live']));
        $api = in_array($cc['mode'], ['test', 'live'], true); ?>
        <details class="carrier <?= $api ? 'is-api' : '' ?>" data-carrier="<?= e($code) ?>">
          <summary>
            <span class="c-logo" style="background:<?= e($color) ?>" data-c-logo><?= e(mb_substr($name, 0, 2)) ?></span>
            <b data-c-name><?= e($name) ?></b>
            <?php if ($custom): ?><span class="badge">Δικός σας</span><?php endif; ?>
            <span class="badge <?= $mTone[$cc['mode']] ?? '' ?>" data-c-badge><?= e(Carriers::MODES[$cc['mode']] ?? $cc['mode']) ?></span>
            <label class="sum-edit" title="Κωδικοί τρόπου αποστολής (ShipmentId) του SoftOne που πάνε σε αυτόν τον μεταφορέα, χωρισμένοι με κόμμα (π.χ. 102). Δεκτός και ο κωδικός μεταφορέα (CarrierId). Η «παραλαβή από κατάστημα» αναγνωρίζεται και αυτόματα από την περιγραφή."><span>SoftOne</span><input class="input sm" name="carrier[<?= $code ?>][erp_codes]" value="<?= e($cc['erp_codes']) ?>" placeholder="π.χ. 101, 112"></label>
          </summary>
          <div class="fgrid c-basic">
            <label class="f"><span>Όνομα</span><input class="input" name="carrier[<?= $code ?>][name]" value="<?= e($name) ?>" maxlength="40" placeholder="<?= e($base[0]) ?>" data-c-name-in></label>
            <label class="f c-color"><span>Χρώμα</span><span class="c-color-row"><input type="color" value="<?= e($color) ?>" data-c-color><input class="input mono" name="carrier[<?= $code ?>][color]" value="<?= e($color) ?>" maxlength="7" data-c-color-tx></span></label>
            <label class="f wide"><span>Τύπος μεταφορέα</span><select class="select" name="carrier[<?= $code ?>][mode]" data-c-mode>
              <option value="off" <?= $sel($cc['mode'] === 'off') ?>>Ανενεργός</option>
              <?php foreach (Carriers::MODE_GROUPS as $gl => $gm): $gm = array_intersect($gm, $allowed); if (!$gm) { continue; } ?>
                <optgroup label="<?= e($gl) ?>"><?php foreach ($gm as $k): ?><option value="<?= $k ?>" <?= $sel($cc['mode'] === $k) ?>><?= e(Carriers::MODES[$k]) ?></option><?php endforeach; ?></optgroup>
              <?php endforeach; ?>
            </select></label>
          </div>
          <p class="c-mode-hint muted" data-c-hint></p>
          <?php if ($fields): ?>
          <div class="c-api" data-c-api>
            <div class="c-api-h"><?= icon('key', 14) ?> Σύνδεση API</div>
            <div class="fgrid">
            <?php foreach ($fields as $fd): [$k, $l, $secret] = $fd; $opts = $fd[3] ?? null; ?>
              <?php if ($opts): ?>
                <label class="f"><span><?= e($l) ?></span><select class="select" name="carrier[<?= $code ?>][creds][<?= $k ?>]"><?php foreach ($opts as $ov => $ol): ?><option value="<?= e((string) $ov) ?>" <?= $sel((string) ($cc['creds'][$k] ?? array_key_first($opts)) === (string) $ov) ?>><?= e($ol) ?></option><?php endforeach; ?></select></label>
              <?php else: ?>
                <label class="f"><span><?= e($l) ?></span><input class="input" <?= $secret ? 'type="password" autocomplete="new-password"' : '' ?> name="carrier[<?= $code ?>][creds][<?= $k ?>]" value="<?= $secret ? '' : e($cc['creds'][$k] ?? '') ?>" placeholder="<?= $secret && !empty($cc['creds'][$k]) ? '•••••• αποθηκευμένο' : '' ?>"></label>
              <?php endif; ?>
            <?php endforeach; ?>
            </div>
            <?php if (in_array($code, Carriers::LIVE, true)): ?>
              <div class="c-test"><button type="button" class="btn sm" data-carrier-test="<?= $code ?>"><?= icon('zap', 14) ?> Έλεγχος σύνδεσης</button><span class="muted" data-carrier-msg>Ελέγχει τα αποθηκευμένα στοιχεία — πατήστε πρώτα «Αποθήκευση».</span></div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
          <?php if ($custom): ?>
            <label class="c-del"><input type="checkbox" name="carrier[<?= $code ?>][delete]" value="1"> <span>Διαγραφή μεταφορέα με την αποθήκευση</span></label>
          <?php endif; ?>
        </details>
      <?php endforeach; ?>
    </div>

    <details class="carrier c-new">
      <summary><span class="c-logo" style="background:var(--brand)"><?= icon('plus', 16) ?></span><b>Νέος μεταφορέας</b><span class="muted">π.χ. τοπική μεταφορική, δικό σας όχημα, παράδοση με ταξί</span></summary>
      <div class="fgrid">
        <label class="f"><span>Όνομα</span><input class="input" name="new_carrier[name]" maxlength="40" placeholder="π.χ. Μεταφορική Παπαδόπουλος"></label>
        <label class="f c-color"><span>Χρώμα</span><span class="c-color-row"><input type="color" value="#64748b" data-c-color><input class="input mono" name="new_carrier[color]" value="#64748b" maxlength="7" data-c-color-tx></span></label>
        <label class="f"><span>Κωδικοί SoftOne</span><input class="input" name="new_carrier[erp_codes]" placeholder="π.χ. 110, 111"></label>
        <label class="f"><span>Τύπος</span><select class="select" name="new_carrier[mode]"><option value="simple"><?= e(Carriers::MODES['simple']) ?></option><option value="manual"><?= e(Carriers::MODES['manual']) ?></option></select></label>
      </div>
      <p class="muted c-mode-hint">Οι δικοί σας μεταφορείς δεν έχουν σύνδεση API. Προστίθεται με την «Αποθήκευση».</p>
    </details>

    <div class="f-hint"><b>Απλός · χωρίς voucher:</b> η παραγγελία εκτελείται χωρίς αριθμό αποστολής (π.χ. δικό σας όχημα, παραλαβή). <b>Απλός · χειροκίνητο:</b> ο αριθμός voucher γράφεται στην Εκτέλεση. <b>API · test:</b> δοκιμαστικοί αριθμοί («TEST»). <b>API · live:</b> έκδοση στο σύστημα του μεταφορέα και επίσημη ετικέτα — ACS, BOX NOW, ΕΛΤΑ Courier, Γενική Ταχυδρομική, Speedex, Courier Center, Ταχυδέμα, Skroutz Last Mile, DHL Express, UPS. Τα στοιχεία σύνδεσης τα δίνει ο μεταφορέας με τη σύμβαση· όπου υπάρχει περιβάλλον test, δοκιμάστε πρώτα εκεί.</div>
  </section>
  <script>
  // Μεταφορείς: πεδία API μόνο σε τύπο «API», ζωντανό όνομα / χρώμα / ετικέτα
  (function () {
    var hints = { off: 'Ο μεταφορέας δεν χρησιμοποιείται.', simple: 'Χωρίς voucher: η παραγγελία εκτελείται χωρίς αριθμό αποστολής και χωρίς ετικέτα μεταφορέα.',
      manual: 'Ο αριθμός voucher γράφεται με το χέρι στην Εκτέλεση (από το portal του μεταφορέα).', test: 'Δοκιμαστικοί αριθμοί voucher — δεν φτάνουν στον μεταφορέα.',
      live: 'Πραγματική έκδοση voucher και ετικέτας στο σύστημα του μεταφορέα.' };
    var labels = <?= json_encode(Carriers::MODES, JSON_UNESCAPED_UNICODE) ?>, tones = { off: '', simple: 'info', manual: 'info', test: 'warn', live: 'ok' };
    document.querySelectorAll('details.carrier[data-carrier]').forEach(function (d) {
      var m = d.querySelector('[data-c-mode]'), api = d.querySelector('[data-c-api]'), hint = d.querySelector('[data-c-hint]'), badge = d.querySelector('[data-c-badge]');
      var upd = function () {
        var isApi = m.value === 'test' || m.value === 'live';
        if (api) { api.hidden = !isApi; }
        d.classList.toggle('is-api', isApi);
        hint.textContent = hints[m.value] || '';
        badge.textContent = labels[m.value] || m.value; badge.className = 'badge ' + (tones[m.value] || '');
      };
      m.addEventListener('change', upd); upd();
      var ni = d.querySelector('[data-c-name-in]');
      if (ni) { ni.addEventListener('input', function () { var v = ni.value.trim() || ni.placeholder; d.querySelector('[data-c-name]').textContent = v; d.querySelector('[data-c-logo]').textContent = v.slice(0, 2); }); }
    });
    document.querySelectorAll('.c-color-row').forEach(function (r) {
      var c = r.querySelector('[data-c-color]'), t = r.querySelector('[data-c-color-tx]'), logo = r.closest('details').querySelector('[data-c-logo]');
      c.addEventListener('input', function () { t.value = c.value; if (logo) { logo.style.background = c.value; } });
      t.addEventListener('input', function () { if (/^#[0-9a-f]{6}$/i.test(t.value)) { c.value = t.value; if (logo) { logo.style.background = t.value; } } });
    });
  })();
  </script>
</div>

<!-- ============ 6. Εκτυπωτές & σταθμοί εργασίας ============ -->
<div class="set-pane" id="pane-printing">
  <h2>Εκτυπωτές & σταθμοί εργασίας</h2>
  <p class="lead">Κάθε σταθμός (υπολογιστής packing, γραφείο κ.λπ.) έχει δικό του τρόπο εκτύπωσης και εκτυπωτή ανά έγγραφο. Ο σταθμός επιλέγεται ανά υπολογιστή, ή ορίζεται προεπιλεγμένος ανά χρήστη (Χρήστες → επεξεργασία).</p>
  <section class="card">
    <div class="card-h"><?= icon('printer') ?> Αυτός ο υπολογιστής</div>
    <div class="fgrid">
      <label class="f"><span>Σταθμός εργασίας αυτού του υπολογιστή</span><select class="select" data-ws-pick>
        <option value="">— Από τον χρήστη (<?= e($userWs['name'] ?? 'κανένας') ?>) —</option>
        <?php foreach ($workstations as $w): ?><option value="<?= (int) $w['id'] ?>" <?= $sel((int) ($_COOKIE['ws'] ?? 0) === (int) $w['id']) ?>><?= e($w['name']) ?></option><?php endforeach; ?>
      </select></label>
      <div class="f"><span>Σε χρήση τώρα</span><div class="ws-now"><b><?= e($currentWs['name'] ?? 'Κανένας — παράθυρο εκτύπωσης') ?></b><?php if ($currentWs): ?> · <span class="muted"><?= e(Workstations::METHODS[$currentWs['method']] ?? '') ?></span><?php endif; ?></div></div>
    </div>
    <div class="qz-status" data-qz-status><span class="qz-dot"></span><span class="qz-t"><b>QZ Tray</b><small data-qz-status-msg>Έλεγχος σύνδεσης…</small></span><button type="button" class="btn sm ghost" data-qz-recheck><?= icon('sync', 14) ?> Έλεγχος</button></div>
    <div class="test-row">
      <button type="button" class="btn" data-test-print="/print/test/label" data-kind="label"><?= icon('printer', 16) ?> Δοκιμή ετικέτας</button>
      <button type="button" class="btn" data-test-print="/print/test/slip" data-kind="slip"><?= icon('printer', 16) ?> Δοκιμή δελτίου</button>
      <button type="button" class="btn ghost" data-qz-find><?= icon('search', 16) ?> Εκτυπωτές από QZ Tray</button>
    </div>
    <div class="f-hint" data-qz-out>Η επιλογή αποθηκεύεται σε αυτόν τον browser.</div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('zap') ?> Αυτόματη αναγνώριση σταθμού</div>
    <div class="ws-detect">
      <div><span class="muted">IP αυτού του υπολογιστή</span><b><?= e(Workstations::clientIp() ?: '—') ?></b></div>
      <div><span class="muted">Όνομα υπολογιστή (από QZ Tray)</span><b data-ws-host>—</b></div>
      <button type="button" class="btn" data-ws-detect><?= icon('search', 16) ?> Αναγνώριση τώρα</button>
    </div>
    <div class="f-hint" data-ws-detect-out>Με κάθε σύνδεση η εφαρμογή ρωτά το QZ Tray τοπικά για το όνομα του υπολογιστή και διαλέγει τον σταθμό που το έχει. Χωρίς QZ Tray ισχύει η IP του σταθμού και, τέλος, ο σταθμός του χρήστη.</div>
    <div class="fgrid">
      <label class="f toggle"><input type="checkbox" name="ws_detect" value="1" <?= $app['ws_detect'] ? 'checked' : '' ?>><span><b>Αυτόματη αναγνώριση</b><small>Από το όνομα υπολογιστή (QZ Tray) ή την IP.</small></span></label>
      <label class="f toggle"><input type="checkbox" name="ws_autocreate" value="1" <?= $app['ws_autocreate'] ? 'checked' : '' ?>><span><b>Νέος σταθμός για άγνωστο υπολογιστή</b><small>Δημιουργείται με το όνομα του υπολογιστή και τρόπο QZ Tray· ορίζετε μετά τους εκτυπωτές.</small></span></label>
    </div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('printer') ?> Σταθμοί εργασίας</div>
    <div class="ws-list">
      <?php foreach (array_merge($workstations, [['id' => 'new', 'name' => '', 'method' => 'qz', 'printer_label' => '', 'printer_slip' => '', 'printer_doc' => '', 'printer_list' => '', 'active' => 1]]) as $w): $id = $w['id']; ?>
        <details class="carrier" <?= $id === 'new' && !$workstations ? 'open' : '' ?>>
          <summary>
            <span class="c-logo" style="background:<?= $id === 'new' ? '#94a3b8' : '#4f46e5' ?>"><?= $id === 'new' ? '+' : e(mb_substr($w['name'], 0, 2)) ?></span>
            <b><?= $id === 'new' ? 'Νέος σταθμός εργασίας' : e($w['name']) ?></b>
            <?php if ($id !== 'new'): ?><span class="badge <?= $w['method'] === 'dialog' ? '' : 'ok' ?>"><?= ['dialog' => 'Παράθυρο', 'kiosk' => 'Kiosk', 'qz' => 'QZ Tray'][$w['method']] ?? '' ?></span>
              <?php if (($currentWs['id'] ?? 0) == $id): ?><span class="badge info">αυτός ο υπολογιστής</span><?php endif; ?>
              <span class="muted"><?= e(implode(' · ', array_filter([$w['printer_label'], $w['printer_slip']]))) ?></span><?php endif; ?>
          </summary>
          <div class="fgrid">
            <label class="f"><span>Όνομα</span><input class="input" name="ws[<?= $id ?>][name]" value="<?= e($w['name']) ?>" placeholder="π.χ. Packing 1"></label>
            <label class="f wide"><span>Τρόπος εκτύπωσης</span><select class="select" name="ws[<?= $id ?>][method]"><?php foreach (Workstations::METHODS as $k => $l): ?><option value="<?= $k ?>" <?= $sel($w['method'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
            <?php foreach (Workstations::DOCS as $dk => $dl): ?>
              <label class="f"><span>Εκτυπωτής — <?= e($dl) ?></span><input class="input" name="ws[<?= $id ?>][printer_<?= $dk ?>]" value="<?= e($w['printer_' . $dk] ?? '') ?>" placeholder="όνομα στα Windows (κενό = προεπιλογή)" list="qzPrinters"></label>
            <?php endforeach; ?>
            <label class="f"><span>Όνομα υπολογιστή (αναγνώριση)</span><input class="input" name="ws[<?= $id ?>][hostname]" value="<?= e($w['hostname'] ?? '') ?>" placeholder="π.χ. PACKING-PC1"></label>
            <label class="f"><span>IP υπολογιστή (αναγνώριση χωρίς QZ)</span><input class="input" name="ws[<?= $id ?>][ip]" value="<?= e($w['ip'] ?? '') ?>" placeholder="π.χ. 192.168.1.21"></label>
            <?php if (!empty($w['last_seen'])): ?><div class="f"><span>Τελευταία χρήση</span><div style="padding-top:8px" class="muted"><?= e(dt($w['last_seen'])) ?><?= !empty($w['last_user']) ? ' · ' . e($w['last_user']) : '' ?></div></div><?php endif; ?>
            <?php if ($id !== 'new'): ?><label class="f toggle"><input type="checkbox" name="ws[<?= $id ?>][delete]" value="1"><span><b>Διαγραφή σταθμού</b><small>Με την αποθήκευση.</small></span></label><?php endif; ?>
          </div>
        </details>
      <?php endforeach; ?>
    </div>
    <datalist id="qzPrinters"></datalist>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('zap') ?> Αθόρυβη εκτύπωση (χωρίς παράθυρο)</div>
    <div class="callout">
      <b>QZ Tray (συνιστάται)</b> — εκτυπωτής ανά έγγραφο (ετικέτα στον θερμικό, δελτίο / απόδειξη στον laser):<br>
      1. Στον υπολογιστή του σταθμού ανοίξτε την εφαρμογή και κατεβάστε την <b>εγκατάσταση σταθμού</b> (κουμπί παρακάτω). Τρέξτε το αρχείο <code>Softify-QZ-Setup.cmd</code> και πατήστε «Ναι» στα δικαιώματα διαχειριστή.<br>
      2. Η εγκατάσταση κατεβάζει το QZ Tray από το επίσημο GitHub, ελέγχει την ψηφιακή υπογραφή του, το εγκαθιστά αθόρυβα και περνά το πιστοποιητικό της εφαρμογής, ώστε να μη ζητά «Allow».<br>
      3. Ανοίξτε ξανά την εφαρμογή: ο σταθμός αναγνωρίζεται αυτόματα (ή δημιουργείται με το όνομα του υπολογιστή). Ορίστε τους εκτυπωτές του — το «Εκτυπωτές από QZ Tray» τους φέρνει.
    </div>
    <div class="callout warn">
      <b>Kiosk printing (χωρίς εγκατάσταση)</b> — τυπώνει στον <b>προεπιλεγμένο</b> εκτυπωτή των Windows. Συντόμευση Chrome / Edge με:<br>
      <code>chrome.exe --kiosk-printing --app=<?= e((isset($_SERVER['HTTP_HOST']) ? 'http://' . $_SERVER['HTTP_HOST'] : '')) ?>/execute</code>
    </div>
    <div class="test-row">
      <button class="btn" formaction="/settings/qz-cert" formmethod="post"><?= icon('zap', 16) ?> <?= $hasCert ? 'Νέο πιστοποιητικό' : 'Δημιουργία πιστοποιητικού' ?></button>
      <a class="btn primary" href="/settings/qz/setup"><?= icon('printer', 16) ?> Εγκατάσταση σταθμού (QZ Tray)</a>
      <?php if ($hasCert): ?><a class="btn ghost" href="/settings/qz-cert/download">Λήψη πιστοποιητικού (.crt)</a><?php endif; ?>
    </div>
    <div class="fgrid">
      <label class="f"><span>Μέγεθος ετικέτας</span><select class="select" name="label_paper"><?php foreach (['100x150' => '100 × 150 mm', '100x100' => '100 × 100 mm', '105x148' => 'A6 (105 × 148 mm)'] as $k => $l): ?><option value="<?= $k ?>" <?= $sel($app['label_paper'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    </div>
  </section>
</div>

<!-- ============ Συντομεύσεις πληκτρολογίου ============ -->
<?php $KB = \App\Services\Shortcuts::config(); $KBd = \App\Services\Shortcuts::defaults(); $KBc = \App\Services\Shortcuts::conflicts($KB['keys']); ?>
<div class="set-pane" id="pane-keys">
  <h2>Συντομεύσεις πληκτρολογίου</h2>
  <p class="lead">Ορίστε ποιο πλήκτρο κάνει κάθε ενέργεια και πώς συμπεριφέρονται οι συντομεύσεις. Κάντε κλικ σε ένα πλήκτρο και πατήστε τον νέο συνδυασμό (π.χ. <kbd>F8</kbd>, <kbd>Ctrl</kbd>+<kbd>Enter</kbd>)· <kbd>Backspace</kbd> το καταργεί. Ισχύει για όλους τους χρήστες της εταιρείας.</p>
  <section class="card">
    <div class="card-h"><?= icon('key') ?> Κανόνες</div>
    <div class="fgrid">
      <?php foreach (\App\Services\Shortcuts::RULES as $rk => [$rl, $rd]): ?>
        <label class="f toggle"><input type="checkbox" name="kb[rules][<?= $rk ?>]" value="1" <?= $chk($KB['rules'][$rk]) ?>><span><b><?= e($rl) ?></b><small><?= e($rd) ?></small></span></label>
      <?php endforeach; ?>
    </div>
  </section>
  <?php foreach (\App\Services\Shortcuts::ACTIONS as $grp => $acts): ?>
  <section class="card">
    <div class="card-h"><?= icon('key') ?> <?= e($grp) ?></div>
    <div class="kb-list">
      <?php foreach ($acts as $ak => [$al, $adef]): $cur = $KB['keys'][$ak]; ?>
        <div class="kb-row" data-kb-row>
          <span class="kb-l"><b><?= e($al) ?></b><?php if ($adef !== ''): ?><small>προεπιλογή <kbd><?= e($adef) ?></kbd></small><?php else: ?><small>χωρίς προεπιλογή</small><?php endif; ?></span>
          <button type="button" class="kb-cap <?= $cur === '' ? 'empty' : '' ?> <?= isset($KBc[$cur]) ? 'clash' : '' ?>" data-kb-cap title="Κλικ και πατήστε τον νέο συνδυασμό"><?= $cur === '' ? '—' : e($cur) ?></button>
          <input type="hidden" name="kb[keys][<?= $ak ?>]" value="<?= e($cur) ?>" data-kb-val data-def="<?= e($adef) ?>">
          <button type="button" class="btn ghost sm" data-kb-reset <?= $cur === $adef ? 'hidden' : '' ?>>Επαναφορά</button>
          <button type="button" class="icon-btn" data-kb-clear title="Χωρίς πλήκτρο" <?= $cur === '' ? 'hidden' : '' ?>><?= icon('x', 14) ?></button>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
  <div class="kb-tools">
    <span class="kb-warn" data-kb-warn <?= $KBc ? '' : 'hidden' ?>>⚠ Το ίδιο πλήκτρο σε περισσότερες ενέργειες — ισχύει μόνο η πρώτη.</span>
    <div class="grow"></div>
    <button type="button" class="btn ghost" onclick="KB.help()"><?= icon('key', 15) ?> Λίστα συντομεύσεων</button>
    <button type="button" class="btn" data-kb-defaults>Επαναφορά όλων στις προεπιλογές</button>
  </div>
  <div class="f-hint">Δεσμευμένα από τον browser και καλύτερα να αποφεύγονται: <kbd>Ctrl</kbd>+<kbd>W</kbd>/<kbd>T</kbd>/<kbd>N</kbd>/<kbd>R</kbd>, <kbd>F5</kbd>, <kbd>F11</kbd>, <kbd>Alt</kbd>+<kbd>F4</kbd>. Τα γράμματα ταιριάζουν με τη θέση του πλήκτρου, άρα δουλεύουν και με ελληνικό πληκτρολόγιο. Οι αλλαγές ισχύουν μετά την αποθήκευση.</div>
</div>

<!-- ============ Εμφάνιση ειδών ============ -->
<?= partial('settings/_items', ['itemFields' => $itemFields, 'money' => $money]) ?>

<!-- ============ 7. Γενικά ============ -->
<?php $AI = $ai; $AIS = \App\Services\Ai\Ai::class; ?>
<?php if (can('ai.admin') && \App\Core\Modules::on('ai')): ?>
<div class="set-pane" id="pane-ai">
  <h2>AI</h2>
  <p class="lead">Βοηθός και προτάσεις με το Claude της Anthropic. Το AI <b>προτείνει</b>· τίποτα δεν εφαρμόζεται, δεν στέλνεται στο SoftOne ή στον πελάτη χωρίς δικό σας κλικ.</p>
  <section class="card" id="ai-conn">
    <div class="card-h"><?= icon('sparkles') ?> Σύνδεση
      <span class="ai-st <?= $AI['enabled'] && $AI['key_hint'] && $AI['sdk'] ? 'ok' : '' ?>" style="margin-left:auto"><?= !$AI['sdk'] ? 'Λείπει το SDK στον server' : ($AI['key_hint'] ? ($AI['enabled'] ? 'Ενεργό' : 'Ανενεργό') : 'Χωρίς κλειδί') ?></span></div>
    <?php if ($AI['sdk_why']): ?><div class="flash warning" style="margin:14px 18px 0"><?= icon('alert', 16) ?><span><?= e($AI['sdk_why']) ?></span></div><?php endif; ?>
    <div class="fgrid">
      <label class="f toggle wide"><input type="checkbox" name="ai_enabled" value="1" <?= $chk($AI['enabled']) ?>><span><b>Ενεργοποίηση AI</b><small>Κεντρικός διακόπτης για όλες τις λειτουργίες AI αυτής της εταιρείας.</small></span></label>
      <label class="f"><span>Κλειδί API Anthropic</span><input class="input" type="password" name="ai_key" autocomplete="new-password" placeholder="<?= $AI['key_hint'] ? e($AI['key_hint']) . ' · αφήστε κενό για να μείνει' : 'sk-ant-…' ?>">
        <small class="f-sub">Από το Claude Console (platform.claude.com → API keys). Αποθηκεύεται κρυπτογραφημένο και δεν εμφανίζεται ξανά.</small></label>
      <?php if ($AI['key_hint']): ?><label class="f toggle"><input type="checkbox" name="ai_key_remove" value="1"><span><b>Διαγραφή κλειδιού</b><small>Με την αποθήκευση.</small></span></label><?php endif; ?>
      <label class="f"><span>Μοντέλο</span><select class="select" name="ai_model"><?php foreach ($AIS::MODELS as $k => $l): ?><option value="<?= $k ?>" <?= $sel($AI['model'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Μοντέλο για μαζικές εργασίες</span><select class="select" name="ai_bulk_model"><?php foreach ($AIS::MODELS as $k => $l): ?><option value="<?= $k ?>" <?= $sel($AI['bulk_model'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <small class="f-sub">Ετικέτες σημειώσεων, έλεγχος διεύθυνσης, εξήγηση σφαλμάτων: πολλές μικρές κλήσεις, όπου ένα φθηνότερο μοντέλο συνήθως αρκεί.</small></label>
    </div>
    <div class="ai-test"><button type="button" class="btn sm" data-ai-test <?= $AI['key_hint'] && $AI['enabled'] ? '' : 'disabled' ?>><?= icon('zap', 14) ?> Δοκιμή σύνδεσης</button><span class="muted" data-ai-test-out>Μία πολύ μικρή κλήση· αποθηκεύστε πρώτα τις αλλαγές.</span></div>
  </section>
  <section class="card" id="ai-features">
    <div class="card-h"><?= icon('sliders') ?> Λειτουργίες</div>
    <div class="ai-feats">
      <?php foreach ($AIS::FEATURES as $k => [$l, $bulk]): ?>
        <label class="chk"><input type="checkbox" name="ai_features[]" value="<?= $k ?>" <?= $chk(in_array($k, $AI['features'], true)) ?>><span><?= e($l) ?><?= $bulk ? ' <small class="muted">· μαζική</small>' : '' ?></span></label>
      <?php endforeach; ?>
    </div>
    <label class="f toggle" style="margin-top:10px"><input type="checkbox" name="ai_auto_flags" value="1" <?= $chk($AI['auto_flags']) ?>><span><b>Αυτόματες ετικέτες σε κάθε συγχρονισμό</b><small>Νέες ή αλλαγμένες σημειώσεις αναλύονται μόνες τους (έως 40 ανά συγχρονισμό). Αλλιώς με το κουμπί «✨ Ετικέτες» στις Παραγγελίες.</small></span></label>
    <label class="f wide" style="margin-top:10px"><span>Ύφος μηνυμάτων προς πελάτες</span><input class="input" name="ai_tone" maxlength="300" value="<?= e($AI['tone']) ?>" placeholder="π.χ. Φιλικό, στον πληθυντικό ευγενείας, χωρίς emoji, σύντομο."></label>
  </section>
  <section class="card" id="ai-users">
    <div class="card-h"><?= icon('users') ?> Χρήστες &amp; όρια</div>
    <p class="muted ai-pad" style="margin-top:12px;margin-bottom:0">Ποιες λειτουργίες AI έχει ο καθένας ορίζεται στους <a href="/roles">Ρόλους</a> και στον χρήστη (δικαιώματα «AI · …»). Εδώ ορίζετε πόσο μπορεί να τις χρησιμοποιεί.</p>
    <div class="fgrid">
      <label class="f"><span>Προεπιλεγμένο μηνιαίο όριο ανά χρήστη</span><span class="unit-in"><input class="input" name="ai_user_budget" inputmode="decimal" value="<?= e(rtrim(rtrim(number_format($AI['user_budget'], 2, '.', ''), '0'), '.')) ?>"><em>$ / μήνα</em></span>
        <small class="f-sub">0 = χωρίς όριο. Μπορείτε να το αλλάξετε για κάθε χρήστη παρακάτω.</small></label>
      <label class="f"><span>Προεπιλεγμένες κλήσεις ανά ημέρα</span><span class="unit-in"><input class="input" name="ai_user_daily" inputmode="numeric" value="<?= (int) $AI['user_daily'] ?>"><em>/ ημέρα</em></span>
        <small class="f-sub">Ερωτήσεις και προτάσεις ανά χρήστη την ημέρα. 0 = χωρίς όριο.</small></label>
    </div>
    <input type="hidden" name="ai_u_present" value="1">
    <?php if ($AI['people']): ?>
      <div class="tbl-wrap ai-users-w"><table class="tbl compact ai-users"><thead><tr><th>Χρήστης</th><th class="r">Λειτουργίες</th><th class="r">Μήνας</th><th class="r">Σήμερα</th><th>Όριο $ / μήνα</th><th>Κλήσεις / ημέρα</th><th>Κλειστό</th></tr></thead><tbody>
      <?php foreach ($AI['people'] as $p): $uid = $p['id']; ?>
        <tr class="<?= $p['set']['off'] ? 'off' : '' ?>"><td><b><?= e($p['name']) ?></b> <small class="muted"><?= e($p['role']) ?></small></td>
          <td class="r"><?= $p['feats'] ?>/<?= count($AIS::FEATURES) ?></td>
          <td class="r num">$<?= number_format($p['use']['spent'], 2) ?></td><td class="r num"><?= $p['use']['today'] ?></td>
          <td><input class="input sm" name="ai_u[<?= $uid ?>][budget]" inputmode="decimal" value="<?= $p['set']['budget'] === null ? '' : e((string) $p['set']['budget']) ?>" placeholder="<?= $AI['user_budget'] > 0 ? e((string) $AI['user_budget']) : '—' ?>"></td>
          <td><input class="input sm" name="ai_u[<?= $uid ?>][daily]" inputmode="numeric" value="<?= $p['set']['daily'] === null ? '' : (int) $p['set']['daily'] ?>" placeholder="<?= $AI['user_daily'] > 0 ? (int) $AI['user_daily'] : '—' ?>"></td>
          <td><label class="ck"><input type="checkbox" name="ai_u[<?= $uid ?>][off]" value="1" <?= $chk($p['set']['off']) ?>> Χωρίς AI</label></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <small class="f-sub ai-pad">Κενό πεδίο = η προεπιλογή. Όταν ένας χρήστης φτάσει το όριό του, το AI σταματά μόνο για εκείνον και η απόπειρα καταγράφεται στο ιστορικό.</small>
    <?php else: ?><p class="muted ai-pad">Κανένας ενεργός χρήστης δεν έχει δικαίωμα AI.</p><?php endif; ?>
  </section>
  <section class="card" id="ai-audit">
    <div class="card-h"><?= icon('activity') ?> Ιστορικό AI <a class="btn sm" style="margin-left:auto" href="/ai">Άνοιγμα ιστορικού →</a></div>
    <div class="fgrid">
      <label class="f wide"><span>Τι αποθηκεύεται</span><select class="select" name="ai_store"><?php foreach ($AIS::STORE as $k => $l): ?><option value="<?= $k ?>" <?= $sel($AI['store'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <small class="f-sub">Αποθηκεύεται ό,τι στάλθηκε στο AI, δηλαδή με «Πελάτης#1» αντί για το όνομα. Οι εγγραφές δεν αλλάζουν και δεν διαγράφονται από κανέναν.</small></label>
      <label class="f"><span>Διατήρηση</span><span class="unit-in"><input class="input" name="ai_retention" inputmode="numeric" value="<?= (int) $AI['retention'] ?>"><em>ημέρες</em></span>
        <small class="f-sub">Μετά διαγράφονται αυτόματα (7–3650).</small></label>
    </div>
  </section>
  <section class="card" id="ai-cost">
    <div class="card-h"><?= icon('activity') ?> Κόστος &amp; προσωπικά δεδομένα</div>
    <div class="fgrid">
      <label class="f"><span>Μηνιαίο όριο κόστους</span><span class="unit-in"><input class="input" name="ai_budget" inputmode="decimal" value="<?= e(rtrim(rtrim(number_format($AI['budget'], 2, '.', ''), '0'), '.')) ?>"><em>$ / μήνα</em></span>
        <small class="f-sub">Μόλις φτάσει, το AI σταματά μέχρι την 1η του επόμενου μήνα. 0 = χωρίς όριο.</small></label>
      <label class="f"><span>Προσωπικά δεδομένα πελατών</span><select class="select" name="ai_pii"><?php foreach ($AIS::PII as $k => $l): ?><option value="<?= $k ?>" <?= $sel($AI['pii'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <small class="f-sub">Με απόκρυψη, το AI βλέπει «Πελάτης#1», «Τηλ#1»· τα πραγματικά επανέρχονται μόνο στην οθόνη σας. Ο έλεγχος διεύθυνσης στέλνει οδό, πόλη και ΤΚ.</small></label>
    </div>
    <?php $pct = $AI['budget'] > 0 ? min(100, (int) round(100 * $AI['spent'] / $AI['budget'])) : 0; ?>
    <div class="ai-meter"><div><b>$<?= number_format($AI['spent'], 2) ?></b> αυτόν τον μήνα<?= $AI['budget'] > 0 ? ' από $' . number_format($AI['budget'], 2) : '' ?></div><i class="rbar"><i style="width:<?= $pct ?>%"></i></i></div>
    <?php if ($AI['usage']): ?>
      <table class="tbl compact" style="margin-top:10px"><thead><tr><th>Λειτουργία</th><th class="r">Κλήσεις</th><th class="r">Tokens</th><th class="r">Σφάλματα</th><th class="r">Κόστος</th></tr></thead><tbody>
      <?php foreach ($AI['usage'] as $u): ?><tr><td><?= e($AIS::FEATURES[$u['feature']][0] ?? $u['feature']) ?></td><td class="r"><?= $u['calls'] ?></td><td class="r"><?= number_format($u['tokens'], 0, ',', '.') ?></td><td class="r"><?= $u['errors'] ?: '—' ?></td><td class="r">$<?= number_format($u['cost'], 3) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
  </section>
  <script>
  (function () {
    var b = document.querySelector('[data-ai-test]'); if (!b) { return; }
    b.addEventListener('click', function () {
      var out = document.querySelector('[data-ai-test-out]'); b.disabled = true; out.textContent = 'Δοκιμή…';
      fetch('/ai/test', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': document.querySelector('meta[name="csrf"]').content, 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); }).then(function (r) { out.textContent = r.ok ? '✓ Η σύνδεση λειτουργεί (' + r.text + ')' : '✕ ' + r.error; })
        .catch(function () { out.textContent = '✕ Σφάλμα δικτύου'; }).then(function () { b.disabled = false; });
    });
  })();
  </script>
</div>

<?php endif; ?>
<?php $MC = \App\Services\Mailer::config(); $RC = \App\Services\Report::config(); $rSent = \App\Core\Settings::meta('report.sent'); $rErr = (string) \App\Core\Settings::meta('report.error'); $cron = \App\Core\Settings::meta('last_cron'); ?>
<div class="set-pane" id="pane-reports">
  <h2>Αναφορές &amp; email</h2>
  <p class="lead">Καθημερινή αναφορά PDF στο email των υπευθύνων, και ο λογαριασμός email (SMTP) από τον οποίο στέλνεται.</p>
  <section class="card" id="report">
    <div class="card-h"><?= icon('printer') ?> Καθημερινή αναφορά PDF</div>
    <div class="fgrid">
      <label class="f toggle wide"><input type="checkbox" name="rep_enabled" value="1" <?= $chk($RC['enabled']) ?>><span><b>Αποστολή κάθε ημέρα</b><small>Ροή ημέρας, παραγωγικότητα ομάδας, ελλείψεις, απογραφή — σε PDF, με σύντομη περίληψη στο σώμα του email.</small></span></label>
      <label class="f wide"><span>Παραλήπτες</span><textarea class="input" name="rep_to" rows="2" placeholder="π.χ. manager@company.gr, owner@company.gr"><?= e($RC['to']) ?></textarea><small class="f-sub">Διευθύνσεις χωρισμένες με κόμμα ή νέα γραμμή.</small></label>
      <label class="f"><span>Ώρα αποστολής</span><input class="input" type="time" name="rep_time" value="<?= e($RC['time']) ?>"></label>
      <label class="f"><span>Ποια ημέρα καλύπτει</span><select class="select" name="rep_day"><?php foreach (\App\Services\Report::DAY as $k => $l): ?><option value="<?= $k ?>" <?= $sel($RC['day'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <div class="f wide"><span>Ημέρες αποστολής</span><div class="rep-days"><?php foreach (\App\Services\Report::WEEKDAYS as $k => $l): ?><label class="pchip-c"><input type="checkbox" name="rep_days[]" value="<?= $k ?>" <?= $chk(in_array($k, $RC['days'], true)) ?>><span><?= $l ?></span></label><?php endforeach; ?></div></div>
      <div class="f wide"><span>Περιεχόμενο</span><div class="rep-secs"><?php foreach (\App\Services\Report::SECTIONS as $k => $l): ?><label class="f toggle"><input type="checkbox" name="rep_sections[]" value="<?= $k ?>" <?= $chk(in_array($k, $RC['sections'], true)) ?>><span><?= e($l) ?></span></label><?php endforeach; ?></div></div>
    </div>
    <div class="rep-bar">
      <label class="f"><span>Ημέρα</span><input class="input" type="date" data-rep-date value="<?= e(\App\Services\Report::dayFor()) ?>"></label>
      <button type="button" class="btn" data-rep-pdf><?= icon('eye', 15) ?> Προεπισκόπηση PDF</button>
      <button type="button" class="btn" data-rep-send><?= icon('upload', 15) ?> Αποστολή τώρα</button>
      <span class="muted" data-rep-out></span>
    </div>
    <p class="muted rep-status">
      <?= $rSent ? 'Τελευταία αυτόματη αποστολή: <b>' . e(dt($rSent . ' 00:00:00', 'd/m/Y')) . '</b>.' : 'Δεν έχει σταλεί ακόμη αυτόματα.' ?>
      <?= $rErr !== '' ? '<br><span class="bad-t">Τελευταίο σφάλμα: ' . e($rErr) . '</span>' : '' ?>
      <br>Η αναφορά στέλνεται από τον συγχρονισμό, όταν περάσει η ώρα. Για να φεύγει στην ώρα της ακόμη κι αν κανείς δεν έχει ανοιχτή την εφαρμογή, βάλτε στο Plesk → Scheduled Tasks την εντολή <code>php bin/sync.php</code> κάθε 5 λεπτά<?= $cron ? ' (το cron έτρεξε τελευταία ' . e(ago($cron)) . ')' : ' (δεν έχει τρέξει ακόμη cron)' ?>.
    </p>
  </section>
  <section class="card" id="smtp">
    <div class="card-h"><?= icon('link') ?> Λογαριασμός email (SMTP)</div>
    <div class="fgrid">
      <label class="f"><span>SMTP server</span><input class="input" name="mail_host" value="<?= e($MC['host']) ?>" placeholder="π.χ. smtp.office365.com ή mail.company.gr" autocomplete="off"></label>
      <label class="f"><span>Κρυπτογράφηση</span><select class="select" name="mail_secure"><?php foreach (\App\Services\Mailer::SECURE as $k => $l): ?><option value="<?= $k ?>" <?= $sel($MC['secure'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Θύρα</span><input class="input" type="number" name="mail_port" min="1" max="65535" value="<?= (int) $MC['port'] ?>"></label>
      <label class="f"><span>Όνομα χρήστη</span><input class="input" name="mail_user" value="<?= e($MC['user']) ?>" autocomplete="off"></label>
      <label class="f"><span>Κωδικός</span><input class="input" type="password" name="mail_pass" value="" autocomplete="new-password" placeholder="<?= $MC['has_pass'] ? '•••••• αποθηκευμένος (κενό = χωρίς αλλαγή)' : '' ?>">
        <?php if ($MC['has_pass']): ?><label class="f-sub"><input type="checkbox" name="mail_pass_clear" value="1"> διαγραφή αποθηκευμένου κωδικού</label><?php endif; ?></label>
      <label class="f"><span>Αποστολέας (From)</span><input class="input" type="email" name="mail_from" value="<?= e($MC['from']) ?>" placeholder="π.χ. reports@company.gr"></label>
      <label class="f"><span>Όνομα αποστολέα</span><input class="input" name="mail_from_name" value="<?= e($MC['from_name']) ?>"></label>
    </div>
    <div class="rep-bar">
      <label class="f grow"><span>Δοκιμαστικό email σε</span><input class="input" type="email" data-mail-to placeholder="η διεύθυνσή σας"></label>
      <button type="button" class="btn" data-mail-test><?= icon('check', 15) ?> Δοκιμή</button>
      <span class="muted" data-mail-out></span>
    </div>
    <p class="muted rep-status">Ο κωδικός αποθηκεύεται κρυπτογραφημένος και δεν εμφανίζεται ξανά. Αποθηκεύστε πρώτα τις ρυθμίσεις και μετά πατήστε «Δοκιμή». Για Gmail / Microsoft 365 χρειάζεται συνήθως «κωδικός εφαρμογής».</p>
  </section>
  <script>
  (function () {
    var csrf = (document.querySelector('meta[name=csrf]') || {}).content || '';
    function post(url, data, out) {
      var b = new URLSearchParams(data); b.append('_csrf', csrf); out.textContent = 'αποστολή…'; out.className = 'muted';
      fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch' }, body: b })
        .then(function (r) { return r.json(); }).then(function (x) { out.textContent = (x.ok ? '✓ ' : '✕ ') + x.message; out.className = x.ok ? 'ok-t' : 'bad-t'; })
        .catch(function () { out.textContent = '✕ Σφάλμα σύνδεσης'; out.className = 'bad-t'; });
    }
    var d = document.querySelector('[data-rep-date]');
    document.querySelector('[data-rep-pdf]').addEventListener('click', function () { window.open('/reports/daily.pdf?date=' + encodeURIComponent(d.value), '_blank'); });
    document.querySelector('[data-rep-send]').addEventListener('click', function () {
      if (!confirm('Αποστολή της αναφοράς στους παραλήπτες τώρα;')) { return; }
      post('/reports/send', { date: d.value, rep_to: document.querySelector('[name=rep_to]').value }, document.querySelector('[data-rep-out]'));
    });
    document.querySelector('[data-mail-test]').addEventListener('click', function () { post('/settings/mail-test', { to: document.querySelector('[data-mail-to]').value }, document.querySelector('[data-mail-out]')); });
  })();
  </script>
</div>

<div class="set-pane" id="pane-general">
  <h2>Γενικά</h2>
  <p class="lead">Εμφάνιση της εφαρμογής, στοιχεία αποστολέα για ετικέτες / δελτία και συγχρονισμός.</p>
  <section class="card" id="brand">
    <div class="card-h"><?= icon('settings') ?> Εμφάνιση εφαρμογής <span class="muted" style="font-weight:500">· μόνο για αυτή την εταιρεία</span></div>
    <div class="card-b"><?= partial('partials/brand_form', ['bv' => \App\Core\Brand::values(), 'logoSrc' => \App\Core\Brand::logoUrl(), 'soft1Sub' => \App\Core\App::soft1()->mode() === 'live' ? 'SoftOne · live' : 'SoftOne · δοκιμαστικά δεδομένα']) ?></div>
  </section>
  <section class="card">
    <div class="card-h"><?= icon('user') ?> Αποστολέας</div>
    <div class="fgrid">
      <label class="f"><span>Επωνυμία</span><input class="input" name="company_name" value="<?= e($app['company_name']) ?>"></label>
      <label class="f"><span>Τηλέφωνο</span><input class="input" name="company_phone" value="<?= e($app['company_phone']) ?>"></label>
      <label class="f wide"><span>Διεύθυνση</span><input class="input" name="company_address" value="<?= e($app['company_address']) ?>"></label>
    </div>
  </section>
  <section class="card">
    <div class="card-h"><?= icon('sync') ?> Συγχρονισμός & παρακολούθηση</div>
    <div class="fgrid">
      <label class="f"><span>Αυτόματος συγχρονισμός κάθε</span>
        <span class="unit-in"><input class="input" type="number" min="15" max="3600" step="5" name="sync_seconds" value="<?= (int) $app['sync_seconds'] ?>" data-sync-sec><em>δευτ.</em></span>
        <span class="presets" data-sync-presets><?php foreach ([30 => '30″', 60 => '1′', 120 => '2′', 300 => '5′', 900 => '15′'] as $sv => $sl): ?><button type="button" class="pchip <?= (int) $app['sync_seconds'] === $sv ? 'on' : '' ?>" data-v="<?= $sv ?>"><?= $sl ?></button><?php endforeach; ?></span>
        <small class="f-sub" data-sync-human></small></label>
      <label class="f"><span>Ζωντανή ενημέρωση σελίδων</span>
        <select class="select" name="live_seconds"><?php foreach (\App\Services\Live::STEPS as $lv => $ll): ?><option value="<?= $lv ?>" <?= (int) $app['live_seconds'] === $lv ? 'selected' : '' ?>><?= $lv ? 'Κάθε ' . e($ll) : 'Κλειστή' ?></option><?php endforeach; ?></select>
        <small class="f-sub">Πόσο γρήγορα βλέπουν όλες οι συσκευές μια αλλαγή (π.χ. αποδέσμευση, εκτέλεση, νέο batch). Στον ίδιο browser η ενημέρωση είναι άμεση. Μικρότερο διάστημα = λίγο περισσότερο φορτίο στον server.</small></label>
      <label class="f"><span>Καθυστερημένη παραγγελία μετά από</span>
        <span class="unit-in"><input class="input" type="number" min="1" max="60" name="late_days" value="<?= (int) $app['late_days'] ?>"><em>ημέρες</em></span>
        <small class="f-sub">Σημαίνεται κόκκινη στις Παραγγελίες και μετρά στο KPI «Καθυστερημένες».</small></label>
    </div>
  </section>
  <section class="card" id="closed-orders">
    <div class="card-h"><?= icon('trash') ?><div class="h-t"><b>Παραγγελίες που έκλεισαν στο SoftOne</b><small>Όσες δεν είναι πια εκκρεμείς στο SoftOne (σβήστηκαν, ακυρώθηκαν ή εκτελέστηκαν αλλού)</small></div></div>
    <ul class="co-how">
      <li><?= icon('check', 14) ?><span><b>Εκκρεμείς:</b> κλείνουν και κρύβονται από Παραγγελίες, Picking και Εκτέλεση· φαίνονται στην καρτέλα «Κλεισμένες».</span></li>
      <li><?= icon('scan', 14) ?><span><b>Σε picking, χωρίς συσκευασία:</b> κλείνουν και βγαίνουν από τη διαδρομή· στο Picking και στην Εκτέλεση εμφανίζονται με κόκκινη ένδειξη για να επιστραφούν τα είδη.</span></li>
      <li><?= icon('lock', 14) ?><span><b>Συσκευασμένες ή εκτελεσμένες:</b> δεν αγγίζονται ποτέ.</span></li>
      <li><?= icon('undo', 14) ?><span>Αν ξαναγίνει εκκρεμής στο SoftOne, επιστρέφει αυτόματα στις εκκρεμείς.</span></li>
    </ul>
    <div class="fgrid">
      <label class="f"><span>Όριο ασφαλείας ανά συγχρονισμό</span>
        <span class="unit-in"><input class="input" type="number" min="0" max="100000" name="sync_close_max" value="<?= (int) $app['close_max'] ?>"><em>παραγγελίες</em></span>
        <small class="f-sub">Αν θα έκλειναν περισσότερες μαζί (π.χ. λάθος ή κενή απάντηση του SoftOne), δεν κλείνει καμία και ζητείται έγκριση στις Παραγγελίες. <b>0</b> = χωρίς όριο.</small></label>
      <label class="f"><span>Οριστική διαγραφή κλεισμένων μετά από</span>
        <select class="select" name="closed_purge_days" data-purge>
          <?php foreach (\App\Controllers\SettingsController::PURGE_DAYS as $pd): ?>
            <option value="<?= $pd ?>" <?= $app['purge_days'] === $pd ? 'selected' : '' ?> data-n="<?= (int) ($app['closed_ages'][$pd] ?? 0) ?>"><?= $pd ? $pd . ' ημέρες' : 'Ποτέ (κρατούνται)' ?></option>
          <?php endforeach; ?>
        </select>
        <small class="f-sub" data-purge-info></small></label>
    </div>
    <script>
    (function () {
      var s = document.querySelector('[data-purge]'), out = document.querySelector('[data-purge-info]'), total = <?= (int) ($app['closed_ages'][0] ?? 0) ?>;
      function upd() {
        var o = s.options[s.selectedIndex], n = +o.dataset.n;
        out.innerHTML = 'Σήμερα υπάρχουν <b>' + total.toLocaleString('el-GR') + '</b> κλεισμένες. ' + (s.value === '0'
          ? 'Δεν σβήνεται καμία.' : 'Με αυτή τη ρύθμιση, στον επόμενο συγχρονισμό σβήνονται οριστικά <b>' + n.toLocaleString('el-GR') + '</b> (έως 1.000 τη φορά). Όσες έχουν voucher δεν σβήνονται.');
      }
      s.addEventListener('change', upd); upd();
    })();
    </script>
  </section>
</div>

<?= \App\Core\Modules::paneAllowed('ship') ? partial('settings/_ship') : '' ?>
<?= \App\Core\Modules::on('m365') ? partial('settings/_m365') : '' ?>
<?php foreach (\App\Core\Modules::panes() as $mp): if (!empty($mp[4])): ?>
<div class="set-pane" id="pane-<?= e($mp[0]) ?>"><?= partial($mp[4]) ?></div>
<?php endif; endforeach; ?>
<?= partial('settings/_modules') ?>
<?= partial('settings/_help') ?>

        <div class="save-bar"><span class="save-state" data-save-state><i></i><span>Όλες οι αλλαγές είναι αποθηκευμένες</span></span>
          <span class="save-keys muted hide-m"><kbd>Ctrl</kbd> + <kbd>S</kbd></span>
          <button type="button" class="btn ghost sm" data-save-next hidden title="Μετάβαση στην επόμενη αλλαγμένη ρύθμιση">Εμφάνιση αλλαγών →</button>
          <button type="button" class="btn ghost" data-save-undo hidden><?= icon('undo', 16) ?> Αναίρεση</button>
          <button class="btn primary"><?= icon('check', 16) ?> Αποθήκευση</button></div>
      </div>
    </div>
  </form>
</div>
<script>
// Μη αποθηκευμένες αλλαγές: σύγκριση κάθε πεδίου με την αρχική τιμή, μετρητής ανά ενότητα,
// σήμανση πεδίων, μετάβαση στις αλλαγές, Αναίρεση, Ctrl+S, προειδοποίηση πριν την έξοδο
(function () {
  var f = document.querySelector('form.settings'), st = document.querySelector('[data-save-state]');
  if (!f || !st) { return; }
  var undo = document.querySelector('[data-save-undo]'), next = document.querySelector('[data-save-next]'), saving = false, dirty = false;
  var isTog = function (el) { return el.type === 'checkbox' || el.type === 'radio'; };
  var val = function (el) { return isTog(el) ? el.checked : el.value; };
  var paneOf = function (el) { var p = el.closest('.set-pane'); return p ? p.id.replace('pane-', '') : ''; };
  var fields = function () {
    return [].slice.call(f.elements).filter(function (el) {
      return el.name && el.name !== '_csrf' && el.name !== '_pane' && !/^(file|submit|button|reset)$/.test(el.type) && !el.closest('[data-no-dirty],.colpick');
    });
  };
  var init = new Map(), base = {};
  var snap = function () {
    init = new Map(); base = {};
    fields().forEach(function (el) { init.set(el, val(el)); var k = paneOf(el); base[k] = (base[k] || 0) + 1; });
  };
  var boxOf = function (el) {
    return el.closest('[data-kb-row], [data-pm-row], .seg, label.f, .f, label.chk, tr, details.carrier > summary') || (el.type === 'hidden' ? null : el.parentElement);
  };
  var changedEls = [];
  var scan = function () {
    var names = {}, cnt = {}, struct = {};
    document.querySelectorAll('.chg').forEach(function (b) { b.classList.remove('chg'); });
    changedEls = [];
    fields().forEach(function (el) {
      var k = paneOf(el); cnt[k] = (cnt[k] || 0) + 1;
      if (init.has(el) && init.get(el) === val(el)) { return; }
      (names[k] = names[k] || {})[el.name + (el.type === 'checkbox' && /\[\]$/.test(el.name) ? '=' + el.value : '')] = 1;
      var b = boxOf(el); if (b) { b.classList.add('chg'); changedEls.push(b); }
    });
    Object.keys(base).forEach(function (k) { if ((cnt[k] || 0) !== base[k]) { struct[k] = 1; } });   // γραμμές που προστέθηκαν / αφαιρέθηκαν
    var total = 0, panes = 0;
    document.querySelectorAll('.set-nav a[data-pane]').forEach(function (a) {
      var k = a.dataset.pane, n = Object.keys(names[k] || {}).length + (struct[k] && !names[k] ? 1 : 0);
      total += n; if (n) { panes++; }
      a.classList.toggle('dirty', n > 0);
      var c = a.querySelector('[data-nav-chg]'); if (c) { c.hidden = !n; c.textContent = n; c.title = n + (n === 1 ? ' αλλαγή' : ' αλλαγές') + ' χωρίς αποθήκευση'; }
      var h = document.querySelector('[data-chg-pane="' + k + '"]'); if (h) { h.hidden = !n; h.textContent = n + (n === 1 ? ' αλλαγή' : ' αλλαγές'); }
    });
    dirty = total > 0;
    st.classList.toggle('dirty', dirty);
    st.querySelector('span').textContent = dirty ? total + (total === 1 ? ' αλλαγή' : ' αλλαγές') + (panes > 1 ? ' σε ' + panes + ' ενότητες' : '') + ' χωρίς αποθήκευση' : 'Όλες οι αλλαγές είναι αποθηκευμένες';
    if (undo) { undo.hidden = !dirty; }
    if (next) { next.hidden = !changedEls.length; }
  };
  var t = null;
  var later = function (e) { if (e && e.target.closest && e.target.closest('.colpick,[data-no-dirty]')) { return; } clearTimeout(t); t = setTimeout(scan, 60); };
  f.addEventListener('input', later); f.addEventListener('change', later); f.addEventListener('click', later);
  document.addEventListener('keyup', later);
  // Μετάβαση στην επόμενη αλλαγμένη ρύθμιση (αλλάζει και ενότητα)
  var idx = -1;
  var goTo = function (b) {
    var p = b.closest('.set-pane'), link = p && document.querySelector('.set-nav a[data-pane="' + p.id.replace('pane-', '') + '"]');
    if (p && !p.classList.contains('on') && link) { link.click(); }
    var d = b.closest('details'); if (d && !d.open) { d.open = true; }
    setTimeout(function () { b.scrollIntoView({ behavior: 'smooth', block: 'center' }); b.classList.remove('chg-flash'); void b.offsetWidth; b.classList.add('chg-flash'); }, 60);
  };
  if (next) { next.addEventListener('click', function () { if (!changedEls.length) { return; } idx = (idx + 1) % changedEls.length; goTo(changedEls[idx]); }); }
  document.addEventListener('click', function (e) {
    var h = e.target.closest('[data-chg-pane]'); if (!h) { return; }
    var first = changedEls.filter(function (b) { return b.closest('#pane-' + h.dataset.chgPane); })[0]; if (first) { goTo(first); }
  });
  f.addEventListener('submit', function () { saving = true; st.classList.remove('dirty'); st.querySelector('span').textContent = 'Αποθήκευση…'; });
  if (undo) { undo.addEventListener('click', function () { if (confirm('Αναίρεση όλων των μη αποθηκευμένων αλλαγών;')) { dirty = false; saving = true; location.reload(); } }); }
  window.addEventListener('beforeunload', function (e) { if (dirty && !saving) { e.preventDefault(); e.returnValue = ''; } });
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) { e.preventDefault(); if (f.requestSubmit) { f.requestSubmit(); } else { f.submit(); } }
  });
  // Αρχικές τιμές μετά την προετοιμασία των widgets (κανόνες, payloads, συντομεύσεις)
  window.addEventListener('load', function () { setTimeout(function () { snap(); scan(); }, 50); });
  snap();
})();
// Κεφαλίδα ενότητας: εικονίδιο, μετρητής αλλαγών και γρήγορη μετάβαση στις κάρτες της
(function () {
  document.querySelectorAll('.set-pane').forEach(function (p) {
    var k = p.id.replace('pane-', ''), a = document.querySelector('.set-nav a[data-pane="' + k + '"]'), h = p.querySelector(':scope > h2');
    if (!h) { return; }
    var ph = document.createElement('div'); ph.className = 'set-ph';
    var ic = a && a.querySelector('svg'); if (ic) { var s = document.createElement('span'); s.className = 'set-ph-ic'; s.appendChild(ic.cloneNode(true)); ph.appendChild(s); }
    var tx = document.createElement('div'); tx.className = 'set-ph-t';
    p.insertBefore(ph, h); tx.appendChild(h);
    var lead = p.querySelector(':scope > .lead'); if (lead) { tx.appendChild(lead); }
    ph.appendChild(tx);
    var chg = document.createElement('button'); chg.type = 'button'; chg.className = 'set-ph-chg'; chg.hidden = true; chg.dataset.chgPane = k; chg.title = 'Μετάβαση στην πρώτη αλλαγή'; ph.appendChild(chg);
    var heads = [].slice.call(p.querySelectorAll(':scope > section.card > .card-h'));
    if (heads.length < 2) { return; }
    var toc = document.createElement('div'); toc.className = 'set-toc';
    heads.forEach(function (hd, i) {
      var sec = hd.closest('section'); if (!sec.id) { sec.id = 'sec-' + k + '-' + i; }
      var label = [].slice.call(hd.childNodes).filter(function (n) { return n.nodeType === 3; }).map(function (n) { return n.textContent; }).join(' ').replace(/\s+/g, ' ').trim();
      if (!label) { return; }
      var b = document.createElement('a'); b.href = '#'; b.dataset.tocGo = sec.id; b.textContent = label; toc.appendChild(b);
    });
    ph.after(toc);
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-toc-go]'); if (!b) { return; }
    e.preventDefault(); var sec = document.getElementById(b.dataset.tocGo); if (sec) { sec.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
  });
})();
// Ομάδες του μενού: άνοιγμα / κλείσιμο, η εφαρμογή θυμάται ποιες είναι κλειστές (σε αυτή τη συσκευή)
(function () {
  var KEY = 'mys.setNavClosed', closed = {};
  try { closed = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { closed = {}; }
  var save = function () { try { localStorage.setItem(KEY, JSON.stringify(closed)); } catch (e) {} };
  window.setGrpOpen = function (g, open, remember) {
    g.classList.toggle('closed', !open);
    var b = g.querySelector('[data-grp-toggle]'); if (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    if (remember) { if (open) { delete closed[g.dataset.grp]; } else { closed[g.dataset.grp] = 1; } save(); }
  };
  document.querySelectorAll('.set-grp').forEach(function (g) {
    if (closed[g.dataset.grp] && !g.querySelector('a.on')) { window.setGrpOpen(g, false, false); }
    g.querySelector('[data-grp-toggle]').addEventListener('click', function () { window.setGrpOpen(g, g.classList.contains('closed'), true); });
  });
})();
// Αναζήτηση ρύθμισης: ψάχνει σε τίτλους, ετικέτες και περιγραφές όλων των ενοτήτων
(function () {
  var q = document.querySelector('[data-set-search]'); if (!q) { return; }
  var nohit = document.querySelector('[data-set-nohit]');
  var norm = function (t) { return (t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  var items = [];
  document.querySelectorAll('.set-pane').forEach(function (p) {
    p.querySelectorAll('label.f, label.chk, label.f.toggle, .card-h, details.carrier summary, fieldset legend, h2, .lead').forEach(function (el) {
      items.push({ pane: p.id.replace('pane-', ''), el: el.closest('label, details, .card-h, h2, .lead, legend') || el, text: norm(el.textContent) });
    });
  });
  var clear = function () { document.querySelectorAll('.set-hit').forEach(function (x) { x.classList.remove('set-hit'); }); };
  var run = function () {
    var v = norm(q.value.trim()); clear();
    var hits = {};
    document.querySelectorAll('.set-nav [data-pane]').forEach(function (a) { var b = a.querySelector('.nav-hits'); if (b) { b.hidden = true; } a.classList.remove('nohit'); });
    var navEl = document.querySelector('.set-nav'); navEl.classList.toggle('searching', v.length >= 2);
    if (v.length < 2) { nohit.hidden = true; document.querySelectorAll('.set-grp').forEach(function (g) { g.classList.remove('nohit'); }); return; }
    items.forEach(function (it) { if (it.text.indexOf(v) >= 0) { (hits[it.pane] = hits[it.pane] || []).push(it.el); it.el.classList.add('set-hit'); } });
    var any = false;
    document.querySelectorAll('.set-nav [data-pane]').forEach(function (a) {
      var n = (hits[a.dataset.pane] || []).length, b = a.querySelector('.nav-hits');
      if (b) { b.hidden = !n; b.textContent = n; } a.classList.toggle('nohit', !n); if (n) { any = true; }
    });
    nohit.hidden = any;
    document.querySelectorAll('.set-grp').forEach(function (g) { g.classList.toggle('nohit', !g.querySelector('a[data-pane]:not(.nohit)')); });
  };
  q.addEventListener('input', run);
  q.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { q.value = ''; run(); q.blur(); }
    if (e.key === 'Enter') {
      e.preventDefault();
      var first = document.querySelector('.set-hit'); if (!first) { return; }
      var pane = first.closest('.set-pane').id.replace('pane-', ''), link = document.querySelector('.set-nav [data-pane="' + pane + '"]');
      if (link) { link.click(); }
      var det = first.closest('details'); if (det) { det.open = true; }
      setTimeout(function () { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); first.classList.add('set-flash'); setTimeout(function () { first.classList.remove('set-flash'); }, 1600); }, 60);
    }
  });
  document.addEventListener('keydown', function (e) { if (window.KB ? KB.is(e, 'search') : e.key === '/') { e.preventDefault(); q.focus(); } });
})();
// Κανόνας κατανομής: προσομοίωση με τις τιμές της φόρμας (χωρίς αποθήκευση)
(function () {
  var card = document.querySelector('[data-rule-builder]'); if (!card) { return; }
  var out = card.querySelector('[data-rule-out]'), btn = card.querySelector('[data-rule-sim]'), sum = card.querySelector('[data-rule-sum]');
  var f = document.querySelector('form.settings');
  var nf = function (v, d) { return (+v).toLocaleString('el-GR', { minimumFractionDigits: d || 0, maximumFractionDigits: d || 0 }); };
  var row = function (label, a, b, good, fmt) {
    var d = b - a, cls = d === 0 ? '' : ((d > 0) === good ? 'up' : 'down');
    return '<tr><td>' + label + '</td><td class="r num">' + fmt(a) + '</td><td class="r num"><b>' + fmt(b) + '</b></td><td class="r num ' + cls + '">' + (d === 0 ? '—' : (d > 0 ? '+' : '−') + fmt(Math.abs(d))) + '</td></tr>';
  };
  btn.addEventListener('click', function () {
    var body = new URLSearchParams();
    ['alloc_order', 'stock_reserve', 'stock_reserve_pct', 'alloc_min_cover', 'alloc_min_partial_value', 'alloc_carriers', 'reserve_mode'].forEach(function (n) { var el = f.elements[n]; if (el) { body.append(n, el.value); } });
    if (f.elements.alloc_all_or_nothing && f.elements.alloc_all_or_nothing.checked) { body.append('alloc_all_or_nothing', '1'); }
    card.querySelectorAll('input[name="alloc_boosts[]"]:checked').forEach(function (c) { body.append('alloc_boosts[]', c.value); });
    body.append('_csrf', document.querySelector('meta[name=csrf]').content);
    out.hidden = false; out.innerHTML = '<div class="muted"><span class="spin"></span> Υπολογισμός…</div>'; btn.disabled = true;
    fetch('/settings/rule-preview', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); }).then(function (j) {
        btn.disabled = false;
        if (!j.ok) { out.innerHTML = '<div class="t-bad">' + (j.error || 'Σφάλμα') + '</div>'; return; }
        var c = j.current, p = j.proposed, n0 = function (v) { return nf(v); }, eur = function (v) { return nf(v, 2) + ' €'; };
        sum.textContent = j.describe;
        out.innerHTML = '<div class="sim-rule">Νέος κανόνας: <b>' + j.describe.replace(/</g, '&lt;') + '</b></div>' +
          '<table class="tbl sim-tbl"><thead><tr><th></th><th class="r">Τώρα</th><th class="r">Με τον νέο</th><th class="r">Διαφορά</th></tr></thead><tbody>' +
          row('Πλήρης κάλυψη (παραγγελίες)', c.full, p.full, true, n0) + row('Μερική', c.partial, p.partial, false, n0) + row('Καμία', c.none, p.none, false, n0) +
          row('Τεμάχια έτοιμα για αποστολή', c.pcs_full, p.pcs_full, true, n0) + row('Αξία έτοιμη για αποστολή', c.value_full, p.value_full, true, eur) +
          row('Καθυστερημένες που καλύπτονται', c.late_full, p.late_full, true, n0) + row('Αντικαταβολές που καλύπτονται', c.cod_full, p.cod_full, true, n0) +
          '</tbody></table><div class="muted sim-note">Η προσομοίωση δεν αλλάζει τίποτα· ο κανόνας εφαρμόζεται με την «Αποθήκευση».</div>';
      }).catch(function (e) { btn.disabled = false; out.innerHTML = '<div class="t-bad">✕ ' + e + '</div>'; });
  });
})();
// Σύνθεση payload ανά κλήση API: κλήσεις, κανόνες, συνθήκες, μεταβλητές, ζωντανή προεπισκόπηση
(function () {
  var ab = document.querySelector('[data-ab]'); if (!ab) { return; }
  var esc = function (s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;'); };
  var hl = function (j) {
    return esc(j).replace(/("(?:\\.|[^"\\])*")(\s*:)?|\b(true|false|null)\b|-?\d+(?:\.\d+)?(?:e[+-]?\d+)?/gi, function (m, str, colon, lit) {
      if (str) { return colon ? '<span class="j-k">' + str + '</span>' + colon : '<span class="j-s">' + str + '</span>'; }
      return lit ? '<span class="j-l">' + m + '</span>' : '<span class="j-n">' + m + '</span>';
    });
  };
  var paint = function (pre) { pre.querySelectorAll('.l').forEach(function (l) { l.innerHTML = hl(l.textContent); }); };
  var go = function (i) {
    ab.querySelectorAll('[data-ab-go]').forEach(function (b) { b.classList.toggle('on', b.dataset.abGo === String(i)); });
    ab.querySelectorAll('[data-ab-call]').forEach(function (c) { c.hidden = c.dataset.abCall !== String(i); });
    try { sessionStorage.setItem('abCall', String(i)); } catch (e) {}
  };
  ab.querySelectorAll('[data-ab-go]').forEach(function (b) { b.addEventListener('click', function () { go(b.dataset.abGo); }); });
  try { var keep = sessionStorage.getItem('abCall'); if (keep && ab.querySelector('[data-ab-go="' + keep + '"]')) { go(keep); } } catch (e) {}
  var n = 5000;
  ab.querySelectorAll('[data-call]').forEach(function (card) {
    var call = card.dataset.call, idx = card.dataset.abCall, rows = card.querySelector('[data-ab-rows]'), tpl = card.querySelector('[data-ab-tpl]'),
      empty = card.querySelector('[data-ab-empty]'), pre = card.querySelector('[data-ab-pre]'), baseEl = card.querySelector('[data-ab-base]'),
      meta = card.querySelector('[data-ab-meta]'), cnt = ab.querySelector('[data-ab-cnt="' + idx + '"]'), lastVal = null, timer = null, seq = 0, view = 'final', finalHtml = pre.innerHTML;
    paint(pre); finalHtml = pre.innerHTML;
    var count = function () {
      var c = 0; rows.querySelectorAll('[data-ab-row]').forEach(function (r) { var on = r.querySelector('[data-ab-on]').checked; r.classList.toggle('off', !on); if (on && r.querySelector('[name$="[path]"]').value.trim()) { c++; } });
      empty.hidden = rows.children.length > 0; if (cnt) { cnt.textContent = c; cnt.classList.toggle('on', c > 0); }
    };
    var opSync = function (row) { var op = row.querySelector('[data-ab-op]'); if (op) { row.querySelector('[data-ab-ifval]').hidden = op.value === 'empty' || op.value === 'filled'; } };
    rows.querySelectorAll('[data-ab-row]').forEach(opSync);
    var refresh = function () {
      clearTimeout(timer);
      timer = setTimeout(function () {
        var body = new URLSearchParams(), my = ++seq;
        body.append('call', call);
        card.querySelectorAll('[name^="apl["], [name^="pm["]').forEach(function (el) {
          if (el.closest('template') || ((el.type === 'checkbox' || el.type === 'radio') && !el.checked)) { return; }
          body.append(el.name, el.value);
        });
        body.append('_csrf', document.querySelector('meta[name=csrf]').content);
        card.classList.add('ab-busy');
        fetch('/settings/api-preview', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } })
          .then(function (r) { return r.json(); }).then(function (j) {
            if (my !== seq) { return; }
            card.classList.remove('ab-busy');
            if (!j.ok) { meta.textContent = '✕ ' + (j.error || 'Σφάλμα'); meta.classList.add('t-bad'); return; }
            meta.classList.remove('t-bad');
            pre.innerHTML = j.lines.map(function (l) { return '<span class="l' + (l.c ? ' c' : '') + '">' + esc(l.t) + '</span>'; }).join('\n');
            paint(pre); finalHtml = pre.innerHTML; baseEl.textContent = j.base;
            meta.textContent = j.note + (j.changed.length ? ' · ' + j.changed.length + (j.changed.length === 1 ? ' αλλαγή' : ' αλλαγές') : '') + (j.errors.length ? ' · ⚠ ' + j.errors.join(' ') : '');
            if (view === 'base') { show('base'); }
          }).catch(function (e) { card.classList.remove('ab-busy'); meta.textContent = '✕ ' + e; });
      }, 350);
    };
    var show = function (v) {
      view = v;
      card.querySelectorAll('[data-ab-view]').forEach(function (t) { t.classList.toggle('on', t.dataset.abView === v); });
      if (v === 'base') { pre.innerHTML = baseEl.textContent.split('\n').map(function (t) { return '<span class="l">' + esc(t) + '</span>'; }).join('\n'); paint(pre); } else { pre.innerHTML = finalHtml; }
    };
    card.querySelectorAll('[data-ab-view]').forEach(function (t) { t.addEventListener('click', function () { show(t.dataset.abView); }); });
    var add = function (d) {
      var w = document.createElement('div');
      w.innerHTML = tpl.innerHTML.replace(/__I__/g, String(n++));
      var row = w.firstElementChild;
      Object.keys(d).forEach(function (k) {
        var el = row.querySelector('[name$="[' + k + ']"]'); if (!el) { return; }
        if (el.type === 'checkbox') { el.checked = !!d[k]; } else { el.value = d[k]; }
      });
      if (d.if_var) { row.querySelector('[data-ab-if]').hidden = false; row.querySelector('[data-ab-iftoggle]').classList.add('on'); }
      rows.appendChild(row); opSync(row); count(); refresh();
      row.dispatchEvent(new Event('change', { bubbles: true }));
      (row.querySelector(d.path ? '[data-ab-val]' : '[name$="[path]"]')).focus();
    };
    card.querySelectorAll('[data-ab-add]').forEach(function (b) { b.addEventListener('click', function () { add(JSON.parse(b.dataset.abAdd || '{}')); }); });
    card._abAdd = add;   // για τους κανόνες που προτείνει το AI
    rows.addEventListener('click', function (e) {
      var del = e.target.closest('[data-ab-del]'), tg = e.target.closest('[data-ab-iftoggle]');
      if (del) { del.closest('[data-ab-row]').remove(); count(); refresh(); card.dispatchEvent(new Event('change', { bubbles: true })); }
      if (tg) {
        var box = tg.closest('[data-ab-row]').querySelector('[data-ab-if]'); box.hidden = !box.hidden; tg.classList.toggle('on', !box.hidden);
        if (box.hidden) { box.querySelectorAll('input').forEach(function (i) { i.value = ''; }); refresh(); } else { box.querySelector('input').focus(); }
      }
    });
    rows.addEventListener('focusin', function (e) { if (e.target.matches('[data-ab-val]')) { lastVal = e.target; } });
    card.addEventListener('input', function (e) { if (e.target.closest('[data-ab-row], .ab-opts')) { count(); refresh(); } });
    card.addEventListener('change', function (e) {
      if (e.target.matches('[data-ab-op]')) { opSync(e.target.closest('[data-ab-row]')); }
      if (e.target.matches('[data-pm-lines]')) { card.querySelector('[data-pm-fields]').hidden = e.target.value !== 'custom'; }
      if (e.target.closest('[data-ab-row], .ab-opts')) { count(); refresh(); }
    });
    card.querySelectorAll('[data-pm-var]').forEach(function (b) {
      b.addEventListener('click', function () {
        var inp = lastVal && rows.contains(lastVal) ? lastVal : rows.querySelector('[data-ab-val]');
        if (!inp) { add({}); inp = rows.lastElementChild.querySelector('[data-ab-val]'); }
        var t = b.dataset.pmVar, s = inp.selectionStart != null ? inp.selectionStart : inp.value.length, en = inp.selectionEnd != null ? inp.selectionEnd : s;
        inp.value = inp.value.slice(0, s) + t + inp.value.slice(en); inp.focus(); inp.setSelectionRange(s + t.length, s + t.length);
        inp.dispatchEvent(new Event('input', { bubbles: true }));
      });
    });
    count();
  });
})();
// Χώροι αποθήκης: προσθήκη ονόματος για κωδικό χώρου
(function () {
  var box = document.querySelector('[data-stores]'); if (!box) { return; }
  box.querySelector('[data-st-add]').addEventListener('click', function () {
    var inp = box.querySelector('[data-st-code]'), c = inp.value.replace(/\D/g, '');
    if (!c || box.querySelector('[data-st-row="' + c + '"]')) { inp.focus(); return; }
    var row = document.createElement('div'); row.className = 'st-row'; row.dataset.stRow = c;
    row.innerHTML = '<span class="mono st-code">Qty' + c + '</span><input class="input sm" name="stock_names[' + c + ']" placeholder="Τίτλος, π.χ. Showroom" maxlength="40">' +
      '<label class="st-role"><input type="checkbox" name="stock_main[]" value="' + c + '" data-st-main><span class="st-role-on">Κατανομή</span><span class="st-role-off">Ενημερωτικός</span></label>';
    box.querySelector('[data-st-rows]').appendChild(row);
    inp.value = ''; row.querySelector('input').focus(); row.dispatchEvent(new Event('change', { bubbles: true }));
  });
  box.addEventListener('change', function (e) {
    if (!e.target.matches('[data-st-main]')) { return; }
    var on = box.querySelectorAll('[data-st-main]:checked');
    if (!on.length) { e.target.checked = true; if (window.toast) { toast('Τουλάχιστον ένας χώρος πρέπει να μετρά στην κατανομή.', 'warn'); } }
    e.target.closest('[data-st-row]').classList.toggle('main', e.target.checked);
  });
})();
// Συντομεύσεις: καταγραφή πλήκτρου, επαναφορά, έλεγχος διπλοεγγραφών (μετά το app.js, που ορίζει το KB)
document.addEventListener("DOMContentLoaded", function () {
  var pane = document.getElementById('pane-keys'); if (!pane || !window.KB) { return; }
  var RESERVED = ['Ctrl+W', 'Ctrl+T', 'Ctrl+N', 'Ctrl+R', 'F5', 'F11', 'Alt+F4', 'Ctrl+Tab', 'Ctrl+L'];
  var setVal = function (row, v) {
    var inp = row.querySelector('[data-kb-val]'), cap = row.querySelector('[data-kb-cap]');
    inp.value = v; cap.textContent = v || '—'; cap.classList.toggle('empty', !v);
    row.querySelector('[data-kb-reset]').hidden = v === inp.dataset.def;
    row.querySelector('[data-kb-clear]').hidden = !v;
    inp.dispatchEvent(new Event('change', { bubbles: true }));
    clashes();
  };
  var clashes = function () {
    var by = {}, any = false;
    pane.querySelectorAll('[data-kb-row]').forEach(function (r) { var v = r.querySelector('[data-kb-val]').value; if (v) { (by[v] = by[v] || []).push(r); } });
    pane.querySelectorAll('[data-kb-cap]').forEach(function (c) { c.classList.remove('clash'); });
    Object.keys(by).forEach(function (k) { if (by[k].length > 1) { any = true; by[k].forEach(function (r) { r.querySelector('[data-kb-cap]').classList.add('clash'); }); } });
    pane.querySelector('[data-kb-warn]').hidden = !any;
  };
  var rec = null;
  var stop = function () { if (rec) { rec.classList.remove('rec'); var v = rec.closest('[data-kb-row]').querySelector('[data-kb-val]').value; rec.textContent = v || '—'; rec = null; } };
  pane.addEventListener('click', function (e) {
    var cap = e.target.closest('[data-kb-cap]'), row = e.target.closest('[data-kb-row]');
    if (cap) { if (rec === cap) { stop(); return; } stop(); rec = cap; cap.classList.add('rec'); cap.textContent = 'Πατήστε πλήκτρο…'; return; }
    if (e.target.closest('[data-kb-reset]')) { setVal(row, row.querySelector('[data-kb-val]').dataset.def); }
    if (e.target.closest('[data-kb-clear]')) { setVal(row, ''); }
    if (e.target.closest('[data-kb-defaults]') && confirm('Επαναφορά όλων των συντομεύσεων στις προεπιλογές;')) {
      pane.querySelectorAll('[data-kb-row]').forEach(function (r) { setVal(r, r.querySelector('[data-kb-val]').dataset.def); });
    }
  });
  document.addEventListener('keydown', function (e) {
    if (!rec) { return; }
    e.preventDefault(); e.stopImmediatePropagation();
    if (/^(Control|Shift|Alt|Meta)$/.test(e.key)) { return; }
    if (e.key === 'Escape') { stop(); return; }
    var row = rec.closest('[data-kb-row]');
    if (e.key === 'Backspace' || e.key === 'Delete') { stop(); setVal(row, ''); return; }
    var c = KB.combo(e); if (!c) { return; }
    if (RESERVED.indexOf(c) >= 0 && !confirm('Το ' + c + ' χρησιμοποιείται από τον browser. Να οριστεί παρ’ όλα αυτά;')) { stop(); return; }
    rec.classList.remove('rec'); rec = null; setVal(row, c);
  }, true);
  document.addEventListener('click', function (e) { if (rec && !e.target.closest('[data-kb-cap]')) { stop(); } });
});
// Συγχρονισμός: γρήγορες επιλογές + ανθρώπινη μορφή
(function () {
  var inp = document.querySelector('[data-sync-sec]'); if (!inp) { return; }
  var hum = document.querySelector('[data-sync-human]'), chips = document.querySelectorAll('[data-sync-presets] .pchip');
  var upd = function () {
    var v = +inp.value || 0, m = Math.floor(v / 60), s = v % 60;
    hum.textContent = v ? '≈ ' + (m ? m + ' λεπτ' + (m === 1 ? 'ό' : 'ά') + (s ? ' και ' + s + '″' : '') : s + ' δευτερόλεπτα') + ' · ' + Math.round(86400 / Math.max(15, v)) + ' συγχρονισμοί την ημέρα' : '';
    chips.forEach(function (c) { c.classList.toggle('on', +c.dataset.v === v); });
  };
  chips.forEach(function (c) { c.addEventListener('click', function () { inp.value = c.dataset.v; inp.dispatchEvent(new Event('input', { bubbles: true })); }); });
  inp.addEventListener('input', upd); upd();
})();
// Λογότυπο: προεπισκόπηση πριν την αποθήκευση
document.querySelectorAll('input[name=brand_logo]').forEach(function (inp) {
  inp.addEventListener('change', function () {
    var file = inp.files && inp.files[0], box = inp.closest('.brand-form'); if (!file || !box) { return; }
    if (file.size > 1048576) { alert('Το λογότυπο ξεπερνά το 1 MB.'); inp.value = ''; return; }
    var mark = box.querySelector('.bp-mark'), url = URL.createObjectURL(file);
    if (mark) { mark.innerHTML = '<img src="' + url + '" alt="">'; }
  });
});
// QZ Tray: κατάσταση σύνδεσης σε αυτόν τον υπολογιστή
(function () {
  var box = document.querySelector('[data-qz-status]'); if (!box) { return; }
  var msg = box.querySelector('[data-qz-status-msg]');
  var check = function () {
    box.className = 'qz-status'; msg.textContent = 'Έλεγχος σύνδεσης…';
    if (!window.mysQzPrinters) { box.classList.add('bad'); msg.textContent = 'Δεν είναι διαθέσιμο σε αυτή τη σελίδα.'; return; }
    var t = setTimeout(function () { box.classList.add('bad'); msg.textContent = 'Δεν απαντά — δεν τρέχει ή δεν είναι εγκατεστημένο σε αυτόν τον υπολογιστή.'; }, 6000);
    window.mysQzPrinters().then(function (list) {
      clearTimeout(t); box.classList.add('ok');
      var ver = window.qz && qz.api && qz.api.getVersion ? '' : '';
      msg.textContent = 'Συνδεδεμένο · ' + (list || []).length + ' εκτυπωτές' + ver;
      var dl = document.getElementById('qzPrinters'); if (dl) { dl.innerHTML = (list || []).map(function (p) { return '<option value="' + p.replace(/"/g, '&quot;') + '">'; }).join(''); }
    }, function (e) { clearTimeout(t); box.classList.add('bad'); msg.textContent = 'Χωρίς σύνδεση: ' + ((e && e.message) || e || 'άγνωστο σφάλμα'); });
  };
  box.querySelector('[data-qz-recheck]').addEventListener('click', check);
  // Έλεγχος μόνο όταν ανοίξει η ενότητα «Εκτυπωτές» (για να μη ζητείται άδεια QZ σε κάθε σελίδα)
  var started = false;
  var maybe = function () { if (!started && document.getElementById('pane-printing').classList.contains('on')) { started = true; check(); } };
  document.addEventListener('click', function (e) { if (e.target.closest('[data-pane]')) { setTimeout(maybe, 50); } });
  setTimeout(maybe, 300);
})();
// Πεδία μέσα στη γραμμή τίτλου μεταφορέα: πληκτρολόγηση / κλικ χωρίς άνοιγμα-κλείσιμο της κάρτας
document.querySelectorAll('.sum-edit input').forEach(function (i) {
  ['click', 'keydown', 'keyup'].forEach(function (ev) { i.addEventListener(ev, function (e) { e.stopPropagation(); if (ev !== 'keydown' && e.key === ' ') { e.preventDefault(); } }); });
});
(function () {
  var panes = document.querySelectorAll('.set-pane'), links = document.querySelectorAll('[data-pane]'), field = document.querySelector('[data-pane-field]');
  function show(k) {
    if (!document.getElementById('pane-' + k)) { k = 'soft1'; }
    panes.forEach(function (p) { p.classList.toggle('on', p.id === 'pane-' + k); });
    links.forEach(function (a) { a.classList.toggle('on', a.dataset.pane === k); });
    field.value = k;
    var g = document.querySelector('.set-nav a.on'); g = g && g.closest('.set-grp'); if (g && window.setGrpOpen) { window.setGrpOpen(g, true, false); }
    // Η ενεργή ενότητα πάντα ορατή μέσα στο μενού (κύλιση μόνο του μενού, όχι της σελίδας)
    var nav = document.querySelector('.set-nav'), on = nav && nav.querySelector('a.on');
    if (on && nav.scrollHeight > nav.clientHeight) {
      var top = on.offsetTop - nav.offsetTop, bot = top + on.offsetHeight;
      if (top < nav.scrollTop + 56) { nav.scrollTop = Math.max(0, top - 56); } else if (bot > nav.scrollTop + nav.clientHeight - 12) { nav.scrollTop = bot - nav.clientHeight + 12; }
    }
  }
  links.forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); history.replaceState(null, '', '#' + a.dataset.pane); show(a.dataset.pane); window.scrollTo(0, 0); }); });
  show((location.hash || '#<?= e($pane) ?>').slice(1));
  document.addEventListener('click', function (e) { var j = e.target.closest('[data-ws-jump]'); if (j) { e.preventDefault(); document.getElementById(j.dataset.wsJump).scrollIntoView({ behavior: 'smooth', block: 'start' }); } });
  // Custom / Standard
  function api() { var v = (document.querySelector('input[name=api]:checked') || {}).value || 'custom'; document.querySelectorAll('[data-api]').forEach(function (x) { x.hidden = x.dataset.api !== v; }); }
  document.querySelectorAll('input[name=api]').forEach(function (r) { r.addEventListener('change', api); }); api();
  // Ονόματα εκτυπωτών από QZ Tray στο datalist
  document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-qz-find]') || !window.mysQzPrinters) { return; }
    window.mysQzPrinters().then(function (list) { document.getElementById('qzPrinters').innerHTML = (list || []).map(function (p) { return '<option value="' + p.replace(/"/g, '&quot;') + '">'; }).join(''); });
  });
})();
// Σενάρια μετασχηματισμού ανά σειρά παραγγελίας
document.addEventListener('click', function (e) {
  var add = e.target.closest('[data-xr-add]'), del = e.target.closest('[data-xr-del]');
  if (add) { var l = add.closest('[data-xr-list]'), t = l.querySelector('[data-xr-tpl]'), d = document.createElement('div');
    d.innerHTML = t.innerHTML.replace(/__i__/g, 'n' + Date.now()); var row = d.firstElementChild; l.insertBefore(row, t); var s = row.querySelector('select'); if (s) { s.focus(); }
    row.closest('form') && row.closest('form').dispatchEvent(new Event('input', { bubbles: true })); }
  if (del) { var f = del.closest('form'); del.closest('[data-xr]').remove(); if (f) { f.dispatchEvent(new Event('input', { bubbles: true })); } }
});
// Σειρές παραστατικών από το SoftOne
(function () {
  function sync(sel) { var o = sel.parentNode.querySelector('[data-series-other]'); o.hidden = sel.value !== '__other'; if (!o.hidden) { o.focus(); } }
  document.addEventListener('change', function (e) { if (e.target.matches('[data-series-sel]')) { sync(e.target); } });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-series-load]'); if (!b) { return; }
    var card = b.closest('.card'), info = card.querySelector('[data-series-info]'), obj = (card.querySelector('[name=' + b.dataset.seriesLoad + ']') || {}).value || '';
    b.disabled = true; info.className = 'muted'; info.textContent = 'Λήψη σειρών ' + obj + ' από SoftOne…';
    var body = new URLSearchParams({ object: obj, _csrf: document.querySelector('meta[name=csrf]').content });
    fetch('/settings/series', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); }).then(function (j) {
        b.disabled = false;
        if (!j.ok) { info.className = 'danger-text'; info.textContent = '✕ ' + j.error; return; }
        info.textContent = j.list.length + ' σειρές ' + j.object + ' · ενημέρωση ' + j.at;
        if (!j.list.length) { info.className = 'danger-text'; info.textContent = 'Δεν βρέθηκαν σειρές για ' + j.object + '.'; }
        card.querySelectorAll('[data-series-sel]').forEach(function (sel) {
          var cur = sel.value === '__other' ? (sel.parentNode.querySelector('[data-series-other]').value || '') : sel.value, found = false;
          var esc = function (s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;'); };
          var h = '<option value="">— Χωρίς σειρά —</option>';
          j.list.forEach(function (s) { var on = String(s.code) === String(cur); found = found || on; h += '<option value="' + s.code + '"' + (on ? ' selected' : '') + '>' + s.code + (s.name ? ' · ' + esc(s.name) : '') + '</option>'; });
          if (cur && !found) { h += '<option value="' + esc(cur) + '" selected>' + esc(cur) + ' (δεν υπάρχει στη λίστα)</option>'; }
          sel.innerHTML = h + '<option value="__other">Άλλη σειρά (αριθμός)…</option>'; sync(sel);
        });
      }).catch(function (err) { b.disabled = false; info.className = 'danger-text'; info.textContent = '✕ ' + err; });
  });
})();
document.querySelectorAll('[data-test]').forEach(function (b) {
  b.addEventListener('click', function () {
    var out = document.querySelector('[data-test-out]'); out.hidden = false; out.className = 'test-out'; out.textContent = 'Σύνδεση με SoftOne…';
    var body = new URLSearchParams({ what: b.dataset.test, _csrf: document.querySelector('meta[name=csrf]').content });
    fetch('/settings/test', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); }).then(function (j) {
        out.className = 'test-out ' + (j.ok ? 'ok' : 'err');
        if (b.dataset.test === 'login') {
          out.textContent = (j.ok ? '✓ ' : '✕ ') + j.message + (j.clientID ? '\n\nclientID (' + j.clientType + '):\n' + j.clientID : '') + (j.companies && j.companies.length ? '\n\nΕταιρείες/υποκαταστήματα:\n' + JSON.stringify(j.companies, null, 2) : '');
          if (j.clientID) { var cp = document.createElement('button'); cp.type = 'button'; cp.className = 'btn sm'; cp.textContent = 'Αντιγραφή clientID'; cp.style.cssText = 'float:right'; cp.onclick = function () { navigator.clipboard.writeText(j.clientID); cp.textContent = '✓ Αντιγράφηκε'; }; out.prepend(cp); }
          if (j.ordersUrl) { var cr = document.createElement('button'); cr.type = 'button'; cr.className = 'btn sm'; cr.textContent = 'Αντιγραφή request παραγγελιών'; cr.style.cssText = 'float:right;margin-left:6px';
            cr.onclick = function () { navigator.clipboard.writeText('POST ' + j.ordersUrl + '\nContent-Type: application/json\n\n' + JSON.stringify(j.ordersBody, null, 2)); cr.textContent = '✓ Αντιγράφηκε'; }; out.prepend(cr); }
          return;
        }
        out.textContent = j.ok
          ? '✓ ' + j.orders + ' παραγγελίες, ' + j.rows + ' γραμμές σε ' + j.ms + ' ms' + (j.missing.length ? '\n⚠ Λείπουν στήλες: ' + j.missing.join(', ') : '\n✓ Όλες οι απαραίτητες στήλες υπάρχουν') + '\n\nΣτήλες: ' + j.columns.join(', ') + (j.sample ? '\n\nΠρώτη γραμμή:\n' + JSON.stringify(j.sample, null, 2) : '')
          : '✕ ' + j.message;
      }).catch(function (e) { out.className = 'test-out err'; out.textContent = '✕ ' + e; });
  });
});
</script>
