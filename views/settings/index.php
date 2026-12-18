<?php
use App\Carriers\Carriers;
use App\Services\Execute;
use App\Services\Fifo;
use App\Services\Workstations;

$sel = static fn(bool $c) => $c ? 'selected' : '';
$chk = static fn(bool $c) => $c ? 'checked' : '';
$panes = [
    ['soft1', 'link', 'Σύνδεση SoftOne', 'Web Services · custom υπηρεσίες'],
    ['payloads', 'database', 'Payloads Web Services', 'Τι στέλνεται στο SoftOne'],
    ['docs', 'orders', 'Παραστατικά', 'Μετασχηματισμός · εκτύπωση'],
    ['stock', 'box', 'Απόθεμα & κανόνας', 'Υπολογισμός διαθεσιμότητας'],
    ['exec', 'play', 'Εκτέλεση', 'Αυτοματισμοί · έλεγχος'],
    ['carriers', 'truck', 'Μεταφορείς', 'Voucher · API'],
    ['printing', 'printer', 'Εκτυπωτές', 'Σταθμοί εργασίας'],
    ['general', 'settings', 'Γενικά', 'Αποστολέας · συγχρονισμός'],
];
?>
<div class="topbar"><div><h1>Ρυθμίσεις</h1><div class="sub">Σύνδεση με SoftOne και λειτουργία της εφαρμογής</div></div></div>
<div class="content">
  <?= partial('partials/flashes') ?>
  <form method="post" action="/settings" class="settings" autocomplete="off" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="_pane" value="soft1" data-pane-field>
    <div class="set-wrap">
      <nav class="set-nav" aria-label="Ενότητες ρυθμίσεων">
        <?php foreach ($panes as $i => [$k, $ic, $t, $s]): ?>
          <?php if ($i === 5): ?><div class="sep"></div><?php endif; ?>
          <a href="#<?= $k ?>" data-pane="<?= $k ?>"><?= icon($ic, 17) ?><span><?= e($t) ?><small><?= e($s) ?></small></span></a>
        <?php endforeach; ?>
      </nav>
      <div>

<!-- ============ Payloads Web Services ============ -->
<div class="set-pane" id="pane-payloads">
  <h2>Payloads Web Services</h2>
  <p class="lead">Ακριβώς τι στέλνει η εφαρμογή στο SoftOne σε κάθε κλήση, με τις <b>τρέχουσες ρυθμίσεις</b> αυτής της εταιρείας, η αναμενόμενη απάντηση και η <b>τελευταία πραγματική κλήση</b>. Ο κωδικός και το clientID δεν εμφανίζονται ποτέ.</p>
  <?php $wsAll = \App\Services\WsPayloads::all(); $J = [\App\Services\WsPayloads::class, 'json']; ?>
  <div class="ws-index">
    <?php foreach ($wsAll as $i => $w): ?>
      <a href="#ws-<?= $i ?>" class="ws-chip <?= $w['configured'] ? '' : 'off' ?>" data-ws-jump="ws-<?= $i ?>">
        <span class="ws-dot <?= $w['log'] ? ($w['log']['ok'] ? 'ok' : 'bad') : '' ?>"></span><?= e($w['title']) ?></a>
    <?php endforeach; ?>
  </div>
  <?php foreach ($wsAll as $i => $w): $rid = 'wsq' . $i; $sid = 'wss' . $i; ?>
    <section class="card ws-card" id="ws-<?= $i ?>">
      <div class="card-h"><?= icon('link') ?><div class="h-t"><b><?= e($w['title']) ?></b><small><?= e($w['when']) ?></small></div>
        <div class="grow"></div>
        <?php if (!$w['configured']): ?><span class="badge warn">Δεν έχει οριστεί</span><?php endif; ?>
        <?php if ($w['log']): ?><span class="badge <?= $w['log']['ok'] ? 'ok' : 'bad' ?>" title="Τελευταία κλήση"><span class="dot"></span><?= $w['log']['ok'] ? 'OK' : 'Σφάλμα' ?> · <?= e(dt($w['log']['at'], 'd/m H:i')) ?> · <?= (int) $w['log']['ms'] ?> ms</span><?php else: ?><span class="badge">Καμία κλήση ακόμη</span><?php endif; ?>
      </div>
      <div class="ws-url"><span class="ws-method"><?= e($w['method']) ?></span><code class="mono"><?= e($w['url']) ?></code><span class="muted">Content-Type: application/json</span></div>
      <div class="ws-grid">
        <div class="ws-block">
          <div class="ws-bh"><b>Αίτημα (request)</b><button type="button" class="btn ghost sm" data-copy="#<?= $rid ?>"><?= icon('copy', 14) ?> Αντιγραφή</button></div>
          <pre class="ws-pre" id="<?= $rid ?>"><?= e($J($w['request'])) ?></pre>
        </div>
        <div class="ws-block">
          <div class="ws-bh"><b>Αναμενόμενη απάντηση</b><button type="button" class="btn ghost sm" data-copy="#<?= $sid ?>"><?= icon('copy', 14) ?> Αντιγραφή</button></div>
          <pre class="ws-pre" id="<?= $sid ?>"><?= e($J($w['response'])) ?></pre>
        </div>
      </div>
      <?php if ($w['note']): ?><div class="ws-note"><?= icon('info', 14) ?> <?= e($w['note']) ?></div><?php endif; ?>
      <?php if ($w['log']): ?>
        <details class="ws-last">
          <summary><?= icon('chevron', 14) ?> Τελευταία πραγματική κλήση · <?= e(dt($w['log']['at'], 'd/m/Y H:i:s')) ?></summary>
          <?php if ($w['log']['error'] !== ''): ?><div class="ws-err"><?= icon('alert', 14) ?> <?= e($w['log']['error']) ?></div><?php endif; ?>
          <div class="ws-grid">
            <div class="ws-block"><div class="ws-bh"><b>Στάλθηκε</b></div><pre class="ws-pre"><?= e($w['log']['request']) ?></pre></div>
            <div class="ws-block"><div class="ws-bh"><b>Απάντηση</b></div><pre class="ws-pre"><?= e($w['log']['response'] ?: '—') ?></pre></div>
          </div>
        </details>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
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
      <label class="f"><span>Εκτύπωση παραστατικού (PDF)</span><input class="input mono" name="ep_print" value="<?= e($v['endpoints']['print'] ?: ($print['endpoint'] ?? '')) ?>" placeholder="JS/MysPicking/printDoc"></label>
    </div>
    <div class="fgrid" data-api="standard">
      <label class="f wide"><span>Custom SQL εκκρεμών παραγγελιών (SqlData)</span><input class="input mono" name="pending_sql" value="<?= e($v['pending_sql']) ?>"></label>
    </div>
    <details class="callout contract" data-api="custom">
      <summary><b>Συμβόλαιο κλήσεων</b><span class="muted">τι στέλνεται και τι αναμένεται από κάθε υπηρεσία</span></summary>
      κάθε υπηρεσία καλείται με <code>POST {URL}/{διαδρομή}</code> και σώμα JSON που περιέχει πάντα <code>clientID</code>, <code>appId</code>:<br>
      • <b>Παραγγελίες</b>: <code>{COMPANY, BRANCH}</code> → λίστα <code>[{FINDOC, HEADER:{TRNDATE, CustomerId, CustomerName, CustomerEmail, CarrierId, PaymentDesc, VoucherPieces, TotalAmount…}, DETAILS:[{MTRL, MTRLINES, MtrDim1, MtrDim2, CODE1, MtrlName, COLORCODE, SIZE, QTY1, PRICE, LINEVAL, Ypol1000}]}]</code>. Για voucher χρειάζονται επίσης στο HEADER: <code>CustomerPhone, ShipAddress, ShipCity, ShipZip</code> (και <code>LockerId</code> για locker). Δεκτή και η παλιά μορφή <code>{success, rows:[…]}</code>.<br>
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
      <label class="f"><span>Object</span><input class="input" name="exec_object" value="<?= e($exec['object'] ?? 'SALDOC') ?>"></label>
      <label class="f"><span>Σειρά παραστατικού (SERIES)</span><input class="input" name="exec_series" value="<?= e($exec['series'] ?? '') ?>" inputmode="numeric"></label>
      <label class="f"><span>Πεδίο για τον αριθμό voucher</span><input class="input mono" name="voucher_field" value="<?= e($exec['voucher_field'] ?? '') ?>" placeholder="π.χ. MTRDOC.CCCVOUCHER"></label>
      <label class="f wide"><span>Επιπλέον πεδία κεφαλίδας (JSON)</span><input class="input mono" name="exec_header" value="<?= e(($exec['header'] ?? []) ? json_encode($exec['header'], JSON_UNESCAPED_UNICODE) : '') ?>" placeholder='{"WHOUSE": 1000}'></label>
    </div>
    <div class="f-hint"><b>Αμέσως:</b> Εκτέλεση → voucher → παραστατικό → εκτυπώσεις → επόμενη. <b>Στο τέλος του batch:</b> κάθε παραγγελία συσκευάζεται (voucher, ετικέτα) και ένα κουμπί μετασχηματίζει όλες μαζί. Οι γραμμές «διαβάζουν» την παραγγελία (<code>FINDOCS</code> / <code>MTRLINESS</code>) ώστε να ενημερώνεται το υπόλοιπό της.</div>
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
  <section class="card">
    <div class="card-h"><?= icon('zap') ?> Κανόνας</div>
    <div class="fgrid">
      <label class="f"><span>Σειρά κατανομής αποθέματος</span><select class="select" name="alloc_order"><?php foreach (Fifo::ORDERS as $k => $l): ?><option value="<?= $k ?>" <?= $sel($rule['order'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Απόθεμα ασφαλείας ανά είδος (τεμ.)</span><input class="input" name="stock_reserve" value="<?= (int) $rule['reserve'] ?>" inputmode="numeric"></label>
      <label class="f wide"><span>Δέσμευση αποθέματος στην Εκτέλεση</span><select class="select" name="reserve_mode"><?php foreach (Execute::RESERVE as $k => $l): ?><option value="<?= $k ?>" <?= $sel($app['reserve_mode'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
      <label class="f toggle wide"><input type="checkbox" name="alloc_all_or_nothing" value="1" <?= $chk($rule['all_or_nothing']) ?>><span><b>Όλα ή τίποτα</b><small>Μια παραγγελία που δεν καλύπτεται πλήρως δεν δεσμεύει απόθεμα, ώστε να ολοκληρωθούν οι επόμενες.</small></span></label>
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
      <li><b>Διαθέσιμο</b> = απόθεμα − απόθεμα ασφαλείας (τώρα <b><?= (int) $rule['reserve'] ?></b> τεμ./είδος). Ποτέ αρνητικό.</li>
      <li><b>Σειρά προτεραιότητας.</b>
        <?= $app['reserve_mode'] === 'strict'
            ? 'Πρώτα οι παραγγελίες που έχουν ήδη <b>συσκευαστεί</b>, έπειτα <b>όλες οι υπόλοιπες</b> (σε batch ή όχι) με τη σειρά του κανόνα — η ένταξη σε batch δεν δίνει προτεραιότητα.'
            : 'Πρώτα οι παραγγελίες που είναι ήδη <b>σε batch</b> (δουλεύονται), έπειτα οι εκκρεμείς με τη σειρά του κανόνα.' ?>
        Κανόνας: <b><?= e(Fifo::ORDERS[$rule['order']]) ?></b>· ισοπαλίες κατά ημερομηνία και αριθμό παραγγελίας.</li>
      <li><b>Κατανομή.</b> Για κάθε παραγγελία με τη σειρά, κάθε γραμμή παίρνει <code>min(ζητούμενα, διαθέσιμο που απέμεινε)</code> και το διαθέσιμο μειώνεται για τις επόμενες.
        <?= $rule['all_or_nothing'] ? ' Με <b>όλα ή τίποτα</b>, αν μια εκκρεμής παραγγελία δεν καλύπτεται πλήρως, επιστρέφει ό,τι πήρε.' : '' ?></li>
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
  <section class="card">
    <div class="card-h"><?= icon('scan') ?> Picking</div>
    <div class="fgrid">
      <label class="f"><span>Μέγιστο παραγγελιών ανά batch</span><input class="input" name="batch_max" value="<?= (int) $app['batch_max'] ?>" inputmode="numeric"></label>
    </div>
  </section>
  <?php $P = $app['picklist']; $PL = \App\Services\PickList::class; ?>
  <section class="card" id="picklist">
    <div class="card-h"><?= icon('printer') ?> Picking list (αναφορά)
      <?php if ($app['picklist_preview']): ?><a class="btn sm" style="margin-left:auto" target="_blank" href="/pick/<?= (int) $app['picklist_preview'] ?>/print"><?= icon('eye', 15) ?> Προεπισκόπηση</a><?php endif; ?></div>
    <p class="muted" style="margin:0 0 12px">Τι τυπώνεται στο φύλλο συλλογής. Ομαδοποίηση και ταξινόμηση αλλάζουν και προσωρινά από την ίδια τη σελίδα εκτύπωσης.</p>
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
      </fieldset>
    </div>
    <label class="f wide" style="margin-top:12px"><span>Σημείωση στο τέλος</span><textarea class="input" name="pl_footer" rows="2" maxlength="300" placeholder="π.χ. Τα ελλείποντα σημειώνονται με Χ και παραδίδονται στον υπεύθυνο."><?= e($P['footer']) ?></textarea></label>
  </section>
</div>

<!-- ============ 5. Μεταφορείς ============ -->
<div class="set-pane" id="pane-carriers">
  <h2>Μεταφορείς</h2>
  <p class="lead">Κωδικοί τρόπου αποστολής του SoftOne (SHIPMENT) → μεταφορέας, και σύνδεση με τα συστήματά τους. Ο μεταφορέας αλλάζει και ανά παραγγελία στην Εκτέλεση.</p>
  <section class="card">
    <div class="carriers">
      <?php foreach (Carriers::CATALOG as $code => [$name, $color, $fields]): $cc = $carriers[$code]; ?>
        <details class="carrier" <?= $cc['mode'] !== 'off' ? 'open' : '' ?>>
          <summary>
            <span class="c-logo" style="background:<?= e($color) ?>"><?= e(mb_substr($name, 0, 2)) ?></span>
            <b><?= e($name) ?></b>
            <span class="badge <?= ['off' => '', 'test' => 'warn', 'manual' => 'info', 'live' => 'ok'][$cc['mode']] ?>"><?= e(Carriers::MODES[$cc['mode']]) ?></span>
            <label class="sum-edit" title="Κωδικοί τρόπου αποστολής (ShipmentId) του SoftOne που πάνε σε αυτόν τον μεταφορέα, χωρισμένοι με κόμμα (π.χ. 102). Δεκτός και ο κωδικός μεταφορέα (CarrierId). Η «παραλαβή από κατάστημα» αναγνωρίζεται και αυτόματα από την περιγραφή."><span>SoftOne</span><input class="input sm" name="carrier[<?= $code ?>][erp_codes]" value="<?= e($cc['erp_codes']) ?>" placeholder="π.χ. 101, 112"></label>
          </summary>
          <div class="fgrid">
            <label class="f"><span>Λειτουργία</span><select class="select" name="carrier[<?= $code ?>][mode]"><?php foreach (Carriers::MODES as $k => $l): if (($code === 'STORE' && in_array($k, ['manual', 'live'], true)) || ($k === 'live' && !in_array($code, Carriers::LIVE, true))) continue; ?><option value="<?= $k ?>" <?= $sel($cc['mode'] === $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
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
        </details>
      <?php endforeach; ?>
    </div>
    <div class="f-hint">Test: δοκιμαστικοί αριθμοί voucher (σημαίνονται «TEST»). Χειροκίνητο: ο αριθμός γράφεται στην Εκτέλεση. Live: έκδοση στο σύστημα του μεταφορέα και επίσημη ετικέτα — ACS, BOX NOW, ΕΛΤΑ Courier, Γενική Ταχυδρομική, Speedex, Courier Center, Ταχυδέμα, Skroutz Last Mile, DHL Express, UPS. Τα στοιχεία σύνδεσης τα δίνει ο μεταφορέας με τη σύμβαση· όπου υπάρχει περιβάλλον test, δοκιμάστε πρώτα εκεί.</div>
  </section>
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
      <div class="f"><span>Σε χρήση τώρα</span><div style="padding-top:8px"><b><?= e($currentWs['name'] ?? 'Κανένας — παράθυρο εκτύπωσης') ?></b><?php if ($currentWs): ?> · <span class="muted"><?= e(Workstations::METHODS[$currentWs['method']] ?? '') ?></span><?php endif; ?></div></div>
    </div>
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

<!-- ============ 7. Γενικά ============ -->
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
    <div class="card-h"><?= icon('settings') ?> Συγχρονισμός</div>
    <div class="fgrid">
      <label class="f"><span>Αυτόματος συγχρονισμός κάθε (δευτ.)</span><input class="input" name="sync_seconds" value="<?= (int) $app['sync_seconds'] ?>" inputmode="numeric"></label>
    </div>
  </section>
</div>

        <div class="save-bar"><span class="save-state" data-save-state><i></i><span>Όλες οι αλλαγές είναι αποθηκευμένες</span></span><button class="btn primary"><?= icon('check', 16) ?> Αποθήκευση</button></div>
      </div>
    </div>
  </form>
</div>
<script>
// Ένδειξη μη αποθηκευμένων αλλαγών
(function () {
  var f = document.querySelector('form.settings'), st = document.querySelector('[data-save-state]');
  if (!f || !st) { return; }
  var mark = function (e) { if (e.target.closest('.colpick,[data-no-dirty]')) { return; } st.classList.add('dirty'); st.querySelector('span').textContent = 'Υπάρχουν μη αποθηκευμένες αλλαγές'; };
  f.addEventListener('input', mark); f.addEventListener('change', mark);
  f.addEventListener('submit', function () { st.classList.remove('dirty'); st.querySelector('span').textContent = 'Αποθήκευση…'; });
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
