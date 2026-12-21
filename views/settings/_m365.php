<?php
/** Ρυθμίσεις → Microsoft 365 (μέσα στη φόρμα των ρυθμίσεων· marker m365_form). */
use App\Core\Auth;
use App\Services\M365\Calendar;
use App\Services\M365\Files;
use App\Services\M365\Graph;
use App\Services\M365\Sync;
use App\Services\M365\Teams;

$m = Graph::config();
$roles = Auth::roles();
$status = Sync::status();
$hist = Files::history();
$base = Graph::baseUrl();
$exp = $m['secret_expires'] !== '' ? (int) floor((strtotime($m['secret_expires']) - time()) / 86400) : null;
$groups = $m['sso_groups'] + ['' => ''];
$tog = static fn(string $name, bool $on, string $title, string $sub) => '<label class="f toggle"><input type="checkbox" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '><span><b>' . e($title) . '</b><small>' . e($sub) . '</small></span></label>';
$st = static function (string $part) use ($status): string {
    $s = $status[$part] ?? null;
    return $s ? '<span class="badge ' . ($s['ok'] ? 'ok' : 'bad') . '" title="' . e($s['text']) . '">' . ($s['ok'] ? 'OK' : 'Σφάλμα') . ' · ' . e(ago((string) $s['at'])) . '</span>' : '';
};
?>
<div class="set-pane" id="pane-m365">
  <h2>Microsoft 365</h2>
  <p class="lead">Σύνδεση με τον λογαριασμό Microsoft της εταιρείας: είσοδος με εταιρικό λογαριασμό, email από το Outlook, ειδοποιήσεις στο Teams, αρχεία στο SharePoint και κοινό ημερολόγιο.</p>
  <input type="hidden" name="m365_form" value="1">

  <section class="card">
    <div class="card-h"><?= icon('key') ?><div class="h-t"><b>Σύνδεση με το Microsoft Entra</b><small>Μία καταχώριση εφαρμογής (app registration) για όλες τις λειτουργίες</small></div><div class="grow"></div>
      <?php if (Graph::ready()): ?><span class="badge ok">Ρυθμίστηκε</span><?php else: ?><span class="badge">Δεν ρυθμίστηκε</span><?php endif; ?></div>
    <details class="m365-guide" <?= Graph::ready() ? '' : 'open' ?>>
      <summary>Οδηγός: καταχώριση της εφαρμογής στο Entra (μία φορά, από διαχειριστή Microsoft 365)</summary>
      <ol>
        <li>Ανοίξτε <b>entra.microsoft.com</b> → <b>App registrations</b> → <b>New registration</b>. Όνομα: «<?= e(\App\Core\Brand::title()) ?>», τύπος λογαριασμών: <b>μόνο αυτός ο οργανισμός</b> (single tenant).</li>
        <li>Redirect URI → πλατφόρμα <b>Web</b>: <code class="m365-copy"><?= e($base . '/auth/microsoft/callback') ?></code></li>
        <li>Από την <b>Overview</b> αντιγράψτε εδώ το <b>Directory (tenant) ID</b> και το <b>Application (client) ID</b>.</li>
        <li><b>Certificates &amp; secrets</b> → <b>New client secret</b> (24 μήνες). Αντιγράψτε αμέσως τη στήλη <b>Value</b> (όχι το Secret ID) και τη λήξη.</li>
        <li><b>API permissions</b> → Microsoft Graph → <b>Application permissions</b>, ανάλογα με όσα θα ενεργοποιήσετε, και μετά <b>Grant admin consent</b>:
          <table class="tbl compact m365-perms"><tbody>
            <tr><td>Σύνδεση με Microsoft</td><td><code>User.Read.All</code> · <code>GroupMember.Read.All</code> (και το delegated <code>User.Read</code> που υπάρχει ήδη)</td></tr>
            <tr><td>Email μέσω Outlook</td><td><code>Mail.Send</code></td></tr>
            <tr><td>Αντικαταβολές από email</td><td><code>Mail.ReadWrite</code></td></tr>
            <tr><td>SharePoint</td><td><code>Sites.ReadWrite.All</code> (ή <code>Sites.Selected</code> με πρόσβαση μόνο στο site)</td></tr>
            <tr><td>Ημερολόγιο</td><td><code>Calendars.ReadWrite</code></td></tr>
          </tbody></table></li>
        <li>Προαιρετικά, για ασφάλεια: στο Exchange Online ορίστε <b>Application Access Policy</b> ώστε η εφαρμογή να έχει πρόσβαση μόνο στα γραμματοκιβώτια της αποθήκης.</li>
      </ol>
    </details>
    <div class="fgrid">
      <label class="f"><span>Directory (tenant) ID</span><input class="input mono" name="m365_tenant" value="<?= e($m['tenant']) ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" autocomplete="off" spellcheck="false"></label>
      <label class="f"><span>Application (client) ID</span><input class="input mono" name="m365_client" value="<?= e($m['client_id']) ?>" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx" autocomplete="off" spellcheck="false"></label>
      <label class="f"><span>Client secret (Value)<?= $m['has_secret'] ? ' · αποθηκευμένο ' . e($m['secret_hint']) : '' ?></span>
        <input class="input mono" type="password" name="m365_secret" value="" placeholder="<?= $m['has_secret'] ? 'Κενό = κρατά το αποθηκευμένο' : 'Επικολλήστε την τιμή Value' ?>" autocomplete="new-password" data-no-dirty-empty></label>
      <label class="f"><span>Λήξη του secret</span><input class="input" type="date" name="m365_secret_expires" value="<?= e($m['secret_expires']) ?>"></label>
      <label class="f"><span>Διεύθυνση της εφαρμογής</span><input class="input mono" name="m365_public_url" value="<?= e($m['public_url']) ?>" placeholder="<?= e($base) ?>"></label>
    </div>
    <?php if ($exp !== null && $exp <= 30): ?><div class="flash <?= $exp < 0 ? 'error' : 'warning' ?>" style="margin:0 16px 12px"><?= icon('alert', 16) ?><span><?= $exp < 0 ? 'Το client secret έληξε' : 'Το client secret λήγει σε ' . $exp . ' ημέρες' ?>: δημιουργήστε νέο στο Entra και αποθηκεύστε το εδώ.</span></div><?php endif; ?>
    <div class="f-hint">Το secret αποθηκεύεται κρυπτογραφημένο και δεν εμφανίζεται ξανά. <?php if ($m['has_secret']): ?><label class="m365-inline"><input type="checkbox" name="m365_secret_clear" value="1"> Διαγραφή του secret</label><?php endif; ?></div>
    <div class="m365-acts">
      <button type="button" class="btn sm" data-m365-test><?= icon('check', 15) ?> Δοκιμή σύνδεσης</button>
      <button type="button" class="btn sm ghost" data-m365-sync><?= icon('sync', 15) ?> Συγχρονισμός τώρα</button>
      <span class="muted" style="font-size:12px">Αποθηκεύστε πρώτα τις αλλαγές.</span>
    </div>
    <div class="m365-out" data-m365-out hidden></div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('user') ?><div class="h-t"><b>1 · Σύνδεση με Microsoft</b><small>Κουμπί «Σύνδεση με Microsoft» στη σελίδα εισόδου · MFA και πολιτικές της εταιρείας</small></div><div class="grow"></div><?= $st('users') ?></div>
    <div class="fgrid">
      <?= $tog('m365_sso', $m['sso'], 'Ενεργή', 'Οι χρήστες μπαίνουν με τον εταιρικό λογαριασμό τους.') ?>
      <?= $tog('m365_sso_create', $m['sso_create'], 'Νέοι χρήστες αυτόματα', 'Την πρώτη φορά δημιουργείται χρήστης με ρόλο από την ομάδα του.') ?>
      <?= $tog('m365_sso_disable', $m['sso_disable'], 'Απενεργοποίηση μαζί με το Entra', 'Κάθε ώρα: όποιος κλειδώθηκε ή διαγράφηκε στο Microsoft 365 απενεργοποιείται και αποσυνδέεται.') ?>
      <?= $tog('m365_sso_only', $m['sso_only'], 'Μόνο με Microsoft', 'Όσοι έχουν συνδεθεί με λογαριασμό Microsoft δεν μπαίνουν με κωδικό (το PIN μένει για τα PDA).') ?>
    </div>
    <div class="f-hint">Υπάρχοντες χρήστες συνδέονται αυτόματα την πρώτη φορά αν το όνομα χρήστη τους είναι ίδιο με τον λογαριασμό Microsoft. Αλλιώς γράψτε τον λογαριασμό (π.χ. <code>maria@εταιρεία.gr</code>) στο «Λογαριασμός Microsoft» του χρήστη (Χρήστες → επεξεργασία).</div>
    <div class="m365-groups">
      <div class="m365-gh"><b>Ομάδες Entra → ρόλοι</b><small>Object ID της ομάδας (Entra → Groups). Ισχύει η πρώτη που ταιριάζει· ο ρόλος ενημερώνεται σε κάθε σύνδεση.</small></div>
      <?php foreach ($groups as $gid => $role): ?>
        <div class="m365-g"><input class="input mono" name="m365_group_id[]" value="<?= e((string) $gid) ?>" placeholder="Object ID ομάδας">
          <select class="select" name="m365_group_role[]"><option value="">— ρόλος —</option><?php foreach ($roles as $code => [$label]): ?><option value="<?= e($code) ?>" <?= $role === $code ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
      <?php endforeach; ?>
      <button type="button" class="btn sm ghost" data-m365-addgroup><?= icon('plus', 14) ?> Ομάδα</button>
      <label class="f" style="max-width:320px"><span>Χωρίς ομάδα</span><select class="select" name="m365_sso_default"><option value="">Καμία πρόσβαση</option><?php foreach ($roles as $code => [$label]): ?><option value="<?= e($code) ?>" <?= $m['sso_default'] === $code ? 'selected' : '' ?>>Ρόλος «<?= e($label) ?>»</option><?php endforeach; ?></select></label>
    </div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('link') ?><div class="h-t"><b>2 · Email μέσω Outlook</b><small>Καθημερινή αναφορά και όλα τα email της εφαρμογής, αντί για SMTP</small></div></div>
    <div class="fgrid">
      <?= $tog('m365_mail', $m['mail'], 'Αποστολή μέσω Microsoft 365', 'Αντικαθιστά τις ρυθμίσεις SMTP της ενότητας «Αναφορές & email».') ?>
      <label class="f"><span>Γραμματοκιβώτιο αποστολής</span><input class="input" type="email" name="m365_mail_from" value="<?= e($m['mail_from']) ?>" placeholder="apothiki@εταιρεία.gr"></label>
      <?= $tog('m365_mail_save', $m['mail_save'], 'Αντίγραφο στα «Απεσταλμένα»', 'Τα μηνύματα φαίνονται στο Outlook του γραμματοκιβωτίου.') ?>
    </div>
    <div class="f-hint">Δοκιμή: Ρυθμίσεις → Αναφορές &amp; email → «Δοκιμαστικό email». Συνημμένα έως 3 MB.</div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('activity') ?><div class="h-t"><b>3 · Ειδοποιήσεις στο Teams</b><small>Κάρτες σε κανάλι, με κουμπί που ανοίγει την εφαρμογή</small></div><div class="grow"></div><?= $st('teams') ?></div>
    <div class="fgrid">
      <?= $tog('m365_teams', $m['teams'], 'Ενεργές', 'Ελέγχονται σε κάθε συγχρονισμό.') ?>
      <label class="f"><span>Webhook καναλιού<?= $m['has_webhook'] ? ' · αποθηκευμένο' : '' ?></span><input class="input mono" type="password" name="m365_webhook" value="" placeholder="<?= $m['has_webhook'] ? 'Κενό = κρατά το αποθηκευμένο' : 'https://….logic.azure.com/…' ?>" autocomplete="off"></label>
      <label class="f"><span>Ειδοποίηση πριν την αναχώρηση courier</span><span class="unit-in"><input class="input" type="number" min="5" max="180" name="m365_teams_cutoff_min" value="<?= (int) $m['teams_cutoff_min'] ?>"><em>λεπτά</em></span></label>
    </div>
    <div class="m365-checks"><?php foreach (Teams::EVENTS as $k => $l): ?><label><input type="checkbox" name="m365_teams_events[]" value="<?= $k ?>" <?= in_array($k, $m['teams_events'], true) ? 'checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></div>
    <div class="f-hint">Στο κανάλι του Teams: <b>⋯ → Workflows → «Post to a channel when a webhook request is received»</b>, και επικολλήστε εδώ τη διεύθυνση που δίνει. <?php if ($m['has_webhook']): ?><label class="m365-inline"><input type="checkbox" name="m365_webhook_clear" value="1"> Διαγραφή webhook</label><?php endif; ?></div>
    <div class="m365-acts"><button type="button" class="btn sm" data-m365-teams><?= icon('check', 15) ?> Δοκιμαστικό μήνυμα</button></div>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('database') ?><div class="h-t"><b>4 · SharePoint &amp; αντικαταβολές</b><small>Αρχεία σε βιβλιοθήκη εγγράφων και αυτόματη καταχώριση αρχείων απόδοσης</small></div><div class="grow"></div><?= $st('files') ?></div>
    <div class="fgrid">
      <?= $tog('m365_files', $m['files'], 'Αρχεία στο SharePoint', 'Στην ώρα της καθημερινής αναφοράς.') ?>
      <label class="f"><span>Site SharePoint</span><input class="input mono" name="m365_site" value="<?= e($m['site']) ?>" placeholder="https://εταιρεία.sharepoint.com/sites/Αποθήκη"></label>
      <label class="f"><span>Φάκελος στη βιβλιοθήκη</span><input class="input" name="m365_folder" value="<?= e($m['folder']) ?>"></label>
    </div>
    <div class="m365-checks"><?php foreach (Files::WHAT as $k => $l): ?><label><input type="checkbox" name="m365_files_what[]" value="<?= $k ?>" <?= in_array($k, $m['files_what'], true) ? 'checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></div>
    <div class="fgrid">
      <?= $tog('m365_cod_folder', $m['cod_folder'], 'Αντικαταβολές από φάκελο', 'Ό,τι μπαίνει στο «' . $m['folder'] . '/' . Files::COD_IN . '» καταχωρείται και μετακινείται.') ?>
      <label class="f"><span>Αντικαταβολές από email: γραμματοκιβώτιο</span><input class="input" type="email" name="m365_cod_mailbox" value="<?= e($m['cod_mailbox']) ?>" placeholder="logistirio@εταιρεία.gr (κενό = όχι)"></label>
      <label class="f"><span>Φάκελος του Outlook</span><input class="input" name="m365_cod_mail_folder" value="<?= e($m['cod_mail_folder']) ?>"></label>
    </div>
    <div class="f-hint">Κάθε <?= Sync::COD_MINUTES ?>′: τα αδιάβαστα μηνύματα του φακέλου με συνημμένο .xlsx / .csv καταχωρούνται και σημειώνονται ως αναγνωσμένα. Με ένα <b>κανόνα του Outlook</b> τα email των μεταφορέων πάνε σε αυτόν τον φάκελο. Ό,τι δεν αναγνωρίζεται με σιγουριά πάει στο «Προς έλεγχο».</div>
    <?php if ($hist): ?>
    <div class="tbl-wrap"><table class="tbl compact"><thead><tr><th>Πότε</th><th>Αρχείο</th><th>Αποτέλεσμα</th></tr></thead><tbody>
      <?php foreach (array_slice($hist, 0, 8) as $h): ?><tr><td class="nowrap muted"><?= e(dt($h['at'], 'd/m H:i')) ?></td><td><?= e($h['what']) ?></td>
        <td><span class="badge <?= $h['ok'] ? 'ok' : 'warn' ?>"><?= $h['ok'] ? 'OK' : 'Προς έλεγχο' ?></span> <?= e($h['text']) ?><?php if (!empty($h['import'])): ?> · <a href="/cod/imports/<?= (int) $h['import'] ?>">#<?= (int) $h['import'] ?></a><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-h"><?= icon('clock') ?><div class="h-t"><b>5 · Κοινό ημερολόγιο</b><small>Στο ημερολόγιο Outlook ενός γραμματοκιβωτίου (π.χ. της αποθήκης)</small></div><div class="grow"></div><?= $st('calendar') ?></div>
    <div class="fgrid">
      <?= $tog('m365_calendar', $m['calendar'], 'Ενεργό', 'Η εφαρμογή αλλάζει μόνο τα γεγονότα που δημιούργησε η ίδια.') ?>
      <label class="f"><span>Γραμματοκιβώτιο ημερολογίου</span><input class="input" type="email" name="m365_cal_mailbox" value="<?= e($m['cal_mailbox']) ?>" placeholder="apothiki@εταιρεία.gr"></label>
    </div>
    <div class="m365-checks"><?php foreach (Calendar::WHAT as $k => $l): ?><label><input type="checkbox" name="m365_cal_what[]" value="<?= $k ?>" <?= in_array($k, $m['cal_what'], true) ? 'checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?></div>
    <div class="f-hint">Οι αναχωρήσεις ακολουθούν τις ώρες του «Απόθεμα &amp; κανόνας → Ώρα αναχώρησης courier». Αν απενεργοποιήσετε το ημερολόγιο, τα γεγονότα που δημιούργησε η εφαρμογή διαγράφονται.</div>
  </section>

  <script>
  (function () {
    var pane = document.getElementById('pane-m365'), out = pane.querySelector('[data-m365-out]'), csrf = document.querySelector('meta[name=csrf]').content;
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function post(url) { return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json' } }).then(function (r) { return r.json(); }); }
    function show(html) { out.hidden = false; out.innerHTML = html; }
    pane.querySelector('[data-m365-test]').addEventListener('click', function () {
      show('<span class="muted">Έλεγχος…</span>');
      post('/settings/m365/test').then(function (r) {
        show(r.results.map(function (x) { return '<div class="m365-res ' + (x.ok ? 'ok' : 'bad') + '"><b>' + (x.ok ? '✓' : '✕') + ' ' + esc(x.label) + '</b><span>' + esc(x.text) + '</span></div>'; }).join(''));
      }).catch(function () { show('<div class="m365-res bad"><b>✕</b><span>Αποτυχία σύνδεσης με τον server.</span></div>'); });
    });
    pane.querySelector('[data-m365-sync]').addEventListener('click', function () {
      show('<span class="muted">Συγχρονισμός…</span>');
      post('/settings/m365/sync').then(function (r) {
        var k = Object.keys(r.results || {});
        show(k.length ? k.map(function (p) { var bad = String(r.results[p]).indexOf('σφάλμα') === 0; return '<div class="m365-res ' + (bad ? 'bad' : 'ok') + '"><b>' + esc(p) + '</b><span>' + esc(r.results[p]) + '</span></div>'; }).join('') : '<span class="muted">Τίποτα για συγχρονισμό αυτή τη στιγμή.</span>');
      });
    });
    pane.querySelector('[data-m365-teams]').addEventListener('click', function () {
      show('<span class="muted">Αποστολή…</span>');
      post('/settings/m365/teams-test').then(function (r) { show(r.ok ? '<div class="m365-res ok"><b>✓ Teams</b><span>Στάλθηκε· ελέγξτε το κανάλι.</span></div>' : '<div class="m365-res bad"><b>✕ Teams</b><span>' + esc(r.error) + '</span></div>'); });
    });
    pane.querySelector('[data-m365-addgroup]').addEventListener('click', function () {
      var rows = pane.querySelectorAll('.m365-g'), last = rows[rows.length - 1], n = last.cloneNode(true);
      n.querySelector('input').value = ''; n.querySelector('select').value = '';
      last.parentNode.insertBefore(n, last.nextSibling);
    });
  })();
  </script>
</div>
