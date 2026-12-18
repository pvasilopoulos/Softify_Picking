<?php
use App\Controllers\SetupController;

$steps = SetupController::STEPS;
$keys = array_keys($steps);
$cur = array_search($step, $keys, true);
$old = $msg['old'] ?? [];
$db = $old + ($s['db'] ?? []) + ['host' => 'localhost', 'port' => 3306, 'database' => '', 'username' => ''];
$info = $s['dbinfo'] ?? [];
$adm = ($old + ($s['admin'] ?? [])) + ['company' => '', 'username' => 'admin', 'name' => '', 'pin' => ''];
?>
<div class="setup">
  <aside class="setup-side">
    <div class="brand" style="padding:0 0 26px"><span class="brand-mark"><?= icon('box', 18) ?></span><span>Softify Picking<small>Εγκατάσταση</small></span></div>
    <ol class="setup-steps">
      <?php foreach ($steps as $k => $l): $i = array_search($k, $keys, true); if ($k === 'admin' && ($s['mode'] ?? 'new') !== 'new') { continue; } ?>
        <li class="<?= $i < $cur ? 'done' : ($i === $cur ? 'on' : '') ?>">
          <?php if ($i < $cur && $k !== 'token'): ?><a href="/setup?step=<?= $k ?>"><?php endif; ?>
          <i><?= $i < $cur ? icon('check', 13) : $i + 1 ?></i><span><?= e($l) ?></span>
          <?php if ($i < $cur && $k !== 'token'): ?></a><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ol>
    <div class="setup-help"><?= icon('info', 15) ?><span>Οδηγίες για Plesk: <b>docs/PLESK.md</b>. Ο οδηγός κλείνει μόνιμα μόλις δημιουργηθεί το <span class="mono">config/config.php</span>.</span></div>
  </aside>

  <main class="setup-main">
    <div class="setup-card">
      <?php if (!empty($msg['error'])): ?><div class="flash error"><?= icon('alert', 17) ?><span><?= e($msg['error']) ?></span></div><?php endif; ?>

      <?php if ($step === 'token'): ?>
        <h1>Καλώς ήρθατε</h1>
        <p class="lead">Για να μη μπορεί να ολοκληρώσει την εγκατάσταση κάποιος άλλος, δώστε τον κωδικό που δημιουργήθηκε στον server.</p>
        <?php if (!$tokenOk): ?>
          <div class="flash error"><?= icon('alert', 17) ?><span>Ο φάκελος <b class="mono">storage/</b> δεν είναι εγγράψιμος. Στο Plesk: <b>Files</b> → <span class="mono">storage</span> → <b>Change Permissions</b> → εγγραφή για τον χρήστη του site. Μετά ανανεώστε τη σελίδα.</span></div>
        <?php else: ?>
          <?php $th = \App\Services\Setup::tokenHint(); ?>
          <div class="setup-note"><?= icon('key', 16) ?><span>Ανοίξτε στο Plesk <b>Files</b> το αρχείο <b class="mono"><?= e($th['plesk']) ?></b> (κλικ στο όνομα ή «Edit in Text Editor») και αντιγράψτε τον κωδικό (μορφή XXXX-XXXX-XXXX-XXXX).</span></div>
          <details class="setup-help"><summary>Δεν βρίσκω το αρχείο</summary>
            <ul>
              <li>Πλήρης διαδρομή στον server: <span class="mono"><?= e($th['full']) ?></span></li>
              <li>Ο φάκελος <span class="mono">storage</span> είναι δίπλα στους <span class="mono">app</span>, <span class="mono">public</span>, <span class="mono">config</span> — εκεί όπου αποσυμπιέσατε το zip.</li>
              <li>Εναλλακτικά: δημιουργήστε (ή αντικαταστήστε) εσείς το <span class="mono">storage/setup-token.txt</span> στο Plesk Files με δικό σας κωδικό τουλάχιστον 16 χαρακτήρων και γράψτε τον εδώ.</li>
            </ul>
          </details>
          <form method="post" action="/setup" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="token">
            <label class="field"><span>Κωδικός εγκατάστασης</span><input class="input mono lgi" name="token" required autofocus placeholder="XXXX-XXXX-XXXX-XXXX" autocapitalize="characters" spellcheck="false"></label>
            <button class="btn primary lg">Συνέχεια <?= icon('arrow-r', 17) ?></button>
          </form>
        <?php endif; ?>

      <?php elseif ($step === 'db'): ?>
        <h1>Έλεγχος server και βάση</h1>
        <ul class="req">
          <?php foreach ($req as $r): ?>
            <li class="<?= $r['ok'] ? 'ok' : ($r['required'] ? 'bad' : 'warn') ?>"><i><?= icon($r['ok'] ? 'check' : 'alert', 13) ?></i><b><?= e($r['label']) ?></b><span><?= e($r['detail']) ?></span></li>
          <?php endforeach; ?>
        </ul>
        <?php if (!$reqOk): ?><div class="flash error"><?= icon('alert', 17) ?><span>Ενεργοποιήστε τα παραπάνω στο Plesk (<b>PHP Settings</b> / <b>PHP Extensions</b>) και ανανεώστε.</span></div><?php endif; ?>
        <h2>Βάση MySQL / MariaDB</h2>
        <p class="muted">Δημιουργήστε στο Plesk <b>Databases → Add Database</b> μια άδεια βάση με δικό της χρήστη.</p>
        <form method="post" action="/setup" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="db">
          <div class="grid2">
            <label class="field"><span>Server</span><input class="input" name="host" value="<?= e((string) $db['host']) ?>" required></label>
            <label class="field"><span>Θύρα</span><input class="input" name="port" value="<?= (int) $db['port'] ?>" inputmode="numeric"></label>
            <label class="field"><span>Όνομα βάσης</span><input class="input" name="database" value="<?= e((string) $db['database']) ?>" required></label>
            <label class="field"><span>Χρήστης βάσης</span><input class="input" name="username" value="<?= e((string) $db['username']) ?>" required autocomplete="off"></label>
            <label class="field wide"><span>Κωδικός βάσης<?= !empty($s['db']['password']) ? ' <small class="muted">(κενό = ίδιος με πριν)</small>' : '' ?></span><input class="input" type="password" name="password" autocomplete="new-password"></label>
          </div>
          <button class="btn primary lg" <?= $reqOk ? '' : 'disabled' ?>><?= icon('database', 17) ?> Έλεγχος σύνδεσης και συνέχεια</button>
        </form>

      <?php elseif ($step === 'data'): ?>
        <h1>Δεδομένα</h1>
        <div class="setup-note ok"><?= icon('check', 16) ?><span>Σύνδεση επιτυχής · <?= e((string) ($info['version'] ?? '')) ?> · <?= (int) ($info['tables'] ?? 0) ?> πίνακες<?= !empty($info['users']) ? ' · βρέθηκαν <b>' . (int) $info['users'] . ' χρήστες</b> και ' . (int) $info['rows'] . ' εγγραφές Softify Picking' : '' ?></span></div>
        <form method="post" action="/setup"><?= csrf_field() ?><input type="hidden" name="action" value="data">
          <div class="choices">
            <label class="choice"><input type="radio" name="mode" value="new" <?= !empty($info['rows']) ? 'disabled' : (($s['mode'] ?? '') === 'new' || empty($info['users']) ? 'checked' : '') ?>>
              <span><b><?= icon('plus', 16) ?> Νέα εγκατάσταση</b><small>Άδεια βάση· δημιουργείτε τον διαχειριστή στο επόμενο βήμα. SoftOne και μεταφορείς ρυθμίζονται μετά από τις Ρυθμίσεις.</small></span></label>
            <label class="choice"><input type="radio" name="mode" value="existing" <?= empty($info['users']) ? 'disabled' : 'checked' ?>>
              <span><b><?= icon('database', 16) ?> Υπάρχοντα δεδομένα</b><small>Έχετε ήδη εισαγάγει dump (Plesk → Databases → Import Dump). Χρησιμοποιούνται οι υπάρχοντες χρήστες.</small></span></label>
            <label class="choice"><input type="radio" name="mode" value="sqlite" <?= !$sqlite || !empty($info['rows']) ? 'disabled' : '' ?>>
              <span><b><?= icon('upload', 16) ?> Εισαγωγή από SQLite</b><small>Αρχείο <span class="mono">.sqlite</span> που ανεβάσατε στο <span class="mono">storage/</span>.<?= !$sqlite ? ' Δεν βρέθηκε κανένα.' : '' ?></small>
                <?php if ($sqlite): ?><select class="select" name="sqlite" style="margin-top:8px"><?php foreach ($sqlite as $f): ?><option value="<?= e($f['name']) ?>"><?= e($f['name']) ?> · <?= round($f['size'] / 1048576, 1) ?> MB · <?= e($f['at']) ?></option><?php endforeach; ?></select><?php endif; ?></span></label>
          </div>
          <div class="setup-note <?= $appKey ? 'ok' : 'warn' ?>"><?= icon($appKey ? 'check' : 'key', 16) ?><span>
            <?php if ($appKey): ?>Βρέθηκε το <b class="mono">storage/app.key</b>: οι αποθηκευμένοι κωδικοί SoftOne / μεταφορέων και η άδεια χρήσης συνεχίζουν να ισχύουν.
            <?php else: ?>Δεν βρέθηκε <b class="mono">storage/app.key</b>. Αν μεταφέρετε δεδομένα, ανεβάστε πρώτα το αρχείο από την παλιά εγκατάσταση — αλλιώς θα χρειαστεί να ξαναδώσετε τους κωδικούς SoftOne / μεταφορέων και νέα άδεια χρήσης. Για νέα εγκατάσταση δημιουργείται αυτόματα.<?php endif; ?></span></div>
          <button class="btn primary lg">Συνέχεια <?= icon('arrow-r', 17) ?></button>
        </form>

      <?php elseif ($step === 'admin'): ?>
        <h1>Διαχειριστής</h1>
        <p class="lead">Ο πρώτος λογαριασμός με πλήρη δικαιώματα. Τους υπόλοιπους χρήστες τους φτιάχνετε μετά από το μενού Χρήστες.</p>
        <form method="post" action="/setup" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="admin">
          <div class="grid2">
            <label class="field wide"><span>Επωνυμία εταιρείας</span><input class="input" name="company" value="<?= e((string) $adm['company']) ?>" placeholder="Εμφανίζεται σε ετικέτες και picking list"></label>
            <label class="field"><span>Όνομα χρήστη</span><input class="input" name="username" value="<?= e((string) $adm['username']) ?>" required autocapitalize="none" spellcheck="false"></label>
            <label class="field"><span>Ονοματεπώνυμο</span><input class="input" name="name" value="<?= e((string) $adm['name']) ?>" required></label>
            <label class="field"><span>Κωδικός <small class="muted">(≥10, γράμματα + αριθμοί)</small></span><input class="input" type="password" name="password" required autocomplete="new-password" minlength="10"></label>
            <label class="field"><span>Επανάληψη κωδικού</span><input class="input" type="password" name="password2" required autocomplete="new-password"></label>
            <label class="field"><span>PIN για γρήγορη σύνδεση <small class="muted">(προαιρετικό)</small></span><input class="input" name="pin" value="<?= e((string) $adm['pin']) ?>" inputmode="numeric" maxlength="8" autocomplete="off"></label>
          </div>
          <button class="btn primary lg">Συνέχεια <?= icon('arrow-r', 17) ?></button>
        </form>

      <?php else: ?>
        <h1>Έτοιμο για εγκατάσταση</h1>
        <dl class="sum">
          <dt>Βάση</dt><dd class="mono"><?= e($s['db']['username'] . '@' . $s['db']['host'] . ':' . $s['db']['port'] . ' / ' . $s['db']['database']) ?></dd>
          <dt>Δεδομένα</dt><dd><?= e(['new' => 'Νέα εγκατάσταση', 'existing' => 'Υπάρχοντα δεδομένα στη βάση', 'sqlite' => 'Εισαγωγή από ' . ($s['sqlite'] ?? '')][$s['mode']]) ?></dd>
          <?php if ($s['mode'] === 'new'): ?><dt>Διαχειριστής</dt><dd><?= e($s['admin']['name'] . ' (' . $s['admin']['username'] . ')') ?></dd><?php endif; ?>
          <dt>Κλειδί εφαρμογής</dt><dd><?= $appKey ? 'Υπάρχον storage/app.key' : 'Νέο (δημιουργείται τώρα)' ?></dd>
        </dl>
        <form method="post" action="/setup" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').lastChild.textContent=' Εγκατάσταση…'"><?= csrf_field() ?><input type="hidden" name="action" value="install">
          <label class="field" style="max-width:280px"><span>Ζώνη ώρας</span><select class="select" name="timezone"><?php foreach (['Europe/Athens', 'Europe/Nicosia', 'Europe/London', 'Europe/Berlin', 'UTC'] as $tz): ?><option><?= $tz ?></option><?php endforeach; ?></select></label>
          <p class="muted">Θα γραφτεί το <span class="mono">config/config.php</span>, θα δημιουργηθούν οι πίνακες<?= $s['mode'] === 'sqlite' ? ', θα μεταφερθούν και θα ελεγχθούν τα δεδομένα' : '' ?> και ο οδηγός θα κλείσει.</p>
          <button class="btn primary lg"><?= icon('check', 17) ?><span> Εγκατάσταση</span></button>
        </form>
      <?php endif; ?>
    </div>
  </main>
</div>
