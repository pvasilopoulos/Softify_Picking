<?php
/**
 * Ρυθμίσεις του module: πεδία, δικαιώματα ανά ρόλο, εξαιρέσεις ανά χρήστη, SoftOne.
 * @var array $fields @var array $cfg @var array $matrix @var list<array> $roles @var list<array> $users @var string $tab @var bool $custom
 */
use Modules\Orderedit\Fields;

$tabs = ['fields' => ['sliders', 'Πεδία'], 'perms' => ['shield', 'Δικαιώματα ανά ρόλο'], 'users' => ['users', 'Εξαιρέσεις χρηστών'], 'erp' => ['database', 'SoftOne']];
$noUse = array_filter($roles, static fn($r) => !$r['can_use']);
$lvlSel = static function (string $name, string $cur, bool $inherit = false): string {
    $h = '<select class="input sm oe-lvl" name="' . e($name) . '" data-lvl="' . e($cur) . '" onchange="this.dataset.lvl=this.value">';
    foreach (Fields::LEVELS as $k => $l) {
        $h .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    return $h . '</select>';
};
$stateBoxes = static function (string $prefix, array $f): string {
    $h = '';
    foreach (Fields::STATES as $k => $l) {
        $h .= '<label class="oe-chk" title="' . e($l) . '"><input type="checkbox" name="' . e($prefix) . '[states][' . $k . ']" value="1"' . (in_array($k, $f['states'], true) ? ' checked' : '') . '> ' . e(match ($k) { 'open' => 'Εκκρ.', 'batched' => 'Picking', default => 'Voucher' }) . '</label>';
    }
    return $h;
};
$byGroup = [];
foreach ($fields as $k => $f) {
    $byGroup[$f['group']][$k] = $f;
}
?>
<div class="topbar">
  <?= back_btn('/m/orderedit') ?>
  <div><h1>Αλλαγές παραγγελιών · Ρυθμίσεις</h1><div class="sub">Ποια πεδία αλλάζουν, ποιος τα αλλάζει, πότε, και πώς περνούν στο SoftOne</div></div>
  <div class="grow"></div>
</div>
<div class="content oe">
  <?= partial('partials/flashes') ?>
  <nav class="tabs"><?php foreach ($tabs as $k => [$ic, $l]): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="/m/orderedit/setup?tab=<?= $k ?>"><?= icon($ic, 15) ?> <?= e($l) ?></a><?php endforeach; ?></nav>

  <form method="post" action="/m/orderedit/setup" class="oe-setup">
    <?= csrf_field() ?><input type="hidden" name="tab" value="<?= e($tab) ?>">

  <?php if ($tab === 'fields'): ?>
    <section class="card">
      <div class="card-h"><?= icon('sliders', 16) ?> Πεδία παραγγελίας</div>
      <p class="oe-p muted">«Πεδίο SoftOne»: πού γράφεται η τιμή στο τυπικό setData (ΑΝΤΙΚΕΙΜΕΝΟ.ΠΕΔΙΟ, π.χ. <span class="mono">MTRDOC.SHIPPINGADDR</span>). <?= $custom ? 'Με custom υπηρεσία το SoftOne παίρνει επιπλέον τη λίστα CHANGES με το κλειδί κάθε πεδίου, οπότε το πεδίο SoftOne είναι προαιρετικό.' : 'Με το τυπικό setData, πεδίο χωρίς πεδίο SoftOne δεν αλλάζει.' ?>
        Καταστάσεις: σε ποιες καταστάσεις της παραγγελίας επιτρέπεται η αλλαγή (Εκκρεμεί · Σε picking · Συσκευάστηκε / με voucher). Εκτελεσμένες παραγγελίες δεν αλλάζουν ποτέ.</p>
      <div class="tbl-wrap"><table class="tbl compact oe-ftbl">
        <thead><tr><th>Ενεργό</th><th>Πεδίο</th><th>Πεδίο SoftOne</th><th>Επιτρέπεται σε</th><th title="Υποχρεωτικό">Υποχρ.</th><th title="Ζητά αιτία">Αιτία</th><th>Όριο · μορφή</th></tr></thead>
        <?php foreach ($byGroup as $g => $fs): ?>
          <tbody><tr class="oe-grp"><th colspan="7"><?= e($g) ?></th></tr>
          <?php foreach ($fs as $k => $f): $p = $f['custom'] ? "cf[$k]" : "fd[$k]"; ?>
            <tr>
              <td><input type="checkbox" name="<?= e($p) ?>[on]" value="1"<?= $f['on'] ? ' checked' : '' ?>></td>
              <td><input class="input sm" name="<?= e($p) ?>[label]" value="<?= e($f['label']) ?>" maxlength="60">
                <small class="muted mono"><?= e($k) ?><?= $f['custom'] ? ' · ' . e(Fields::TYPES[$f['type']] ?? $f['type']) : '' ?></small>
                <?php if ($f['custom']): ?>
                  <input type="hidden" name="<?= e($p) ?>[type]" value="<?= e($f['type']) ?>">
                  <label class="oe-chk bad"><input type="checkbox" name="<?= e($p) ?>[del]" value="1"> διαγραφή</label>
                <?php endif; ?></td>
              <td><?php if ($f['line']): ?><span class="muted mono"><?= e($f['path']) ?></span><small class="muted">όλες οι γραμμές με MTRLINES</small>
                <?php else: ?><input class="input sm mono" name="<?= e($p) ?>[path]" value="<?= e($f['path']) ?>" placeholder="<?= $custom ? '(προαιρετικό)' : 'π.χ. SALDOC.REMARKS' ?>" maxlength="60"><?php if (!Fields::sendable($f)): ?><small class="oe-err">χωρίς πεδίο SoftOne δεν αλλάζει</small><?php endif; ?>
                  <?php if ($f['custom']): ?><input class="input sm mono" name="<?= e($p) ?>[sync]" value="<?= e($f['sync']) ?>" placeholder="πεδίο συγχρονισμού, π.χ. CCCDELIVERY" maxlength="60" title="Κλειδί της κεφαλίδας στη λήψη παραγγελιών, για να φαίνεται η τρέχουσα τιμή"><?php endif; ?>
                <?php endif; ?></td>
              <td class="oe-states"><?= $stateBoxes($p, $f) ?></td>
              <td><?php if (!$f['line']): ?><input type="checkbox" name="<?= e($p) ?>[req]" value="1"<?= $f['req'] ? ' checked' : '' ?>><?php endif; ?></td>
              <td><input type="checkbox" name="<?= e($p) ?>[reason]" value="1"<?= $f['reason'] ? ' checked' : '' ?>></td>
              <td><?php if (!$f['line']): ?>
                <details class="oe-adv"><summary><?= (int) $f['max'] ?> χαρ.<?= $f['pattern'] !== '' ? ' · μορφή' : '' ?></summary>
                  <label>Μέγιστο μήκος <input class="input sm num" name="<?= e($p) ?>[max]" value="<?= (int) $f['max'] ?>" size="4"></label>
                  <?php if ($f['custom'] && in_array($f['type'], ['number', 'money'], true)): ?>
                    <label>Ελάχιστο <input class="input sm num" name="<?= e($p) ?>[min]" value="<?= e((string) ($f['min'] ?? '')) ?>" size="6"></label>
                    <label>Μέγιστο <input class="input sm num" name="<?= e($p) ?>[maxv]" value="<?= e((string) ($f['maxv'] ?? '')) ?>" size="6"></label>
                  <?php endif; ?>
                  <?php if ($f['custom'] && $f['type'] === 'select'): ?><label>Επιλογές (μία ανά γραμμή) <textarea class="input sm" name="<?= e($p) ?>[options]" rows="3"><?= e(implode("\n", $f['options'])) ?></textarea></label><?php endif; ?>
                  <label>Μορφή (regex) <input class="input sm mono" name="<?= e($p) ?>[pattern]" value="<?= e($f['pattern']) ?>" placeholder="π.χ. ^69\d{8}$"></label>
                  <label>Μήνυμα λάθους <input class="input sm" name="<?= e($p) ?>[hint]" value="<?= e($f['hint']) ?>" placeholder="π.χ. Κινητό 10 ψηφία"></label>
                </details>
              <?php endif; ?></td>
            </tr>
          <?php endforeach; ?></tbody>
        <?php endforeach; ?>
      </table></div>
    </section>
    <section class="card">
      <div class="card-h"><?= icon('plus', 16) ?> Νέο πεδίο του SoftOne</div>
      <p class="oe-p muted">Οποιοδήποτε πεδίο του παραστατικού, π.χ. custom <span class="mono">CCC…</span>. Για να φαίνεται η τρέχουσα τιμή, η λήψη παραγγελιών πρέπει να επιστρέφει το πεδίο στην κεφαλίδα (πεδίο συγχρονισμού).</p>
      <div class="oe-grid">
        <label class="oe-f"><span class="oe-l">Όνομα</span><input class="input" name="nf[label]" maxlength="60" placeholder="π.χ. Ώρα παράδοσης"></label>
        <label class="oe-f"><span class="oe-l">Κωδικός <span class="muted">(προαιρετικά)</span></span><input class="input mono" name="nf[key]" maxlength="30" placeholder="π.χ. delivery_time"></label>
        <label class="oe-f"><span class="oe-l">Τύπος</span><select class="input" name="nf[type]"><?php foreach (Fields::TYPES as $tk => $tl): ?><option value="<?= $tk ?>"><?= e($tl) ?></option><?php endforeach; ?></select></label>
        <label class="oe-f"><span class="oe-l">Πεδίο SoftOne</span><input class="input mono" name="nf[path]" maxlength="60" placeholder="π.χ. SALDOC.CCCDELIVERY"></label>
        <label class="oe-f"><span class="oe-l">Πεδίο συγχρονισμού</span><input class="input mono" name="nf[sync]" maxlength="60" placeholder="π.χ. CCCDELIVERY"></label>
        <label class="oe-f"><span class="oe-l">Επιλογές <span class="muted">(λίστα: μία ανά γραμμή)</span></span><textarea class="input" name="nf[options]" rows="2"></textarea></label>
      </div>
    </section>

  <?php elseif ($tab === 'perms'): ?>
    <section class="card">
      <div class="card-h"><?= icon('shield', 16) ?> Ρόλος × πεδίο</div>
      <p class="oe-p muted"><b>Αλλαγή</b>: αλλάζει αμέσως και στο SoftOne · <b>Με έγκριση</b>: η αλλαγή περιμένει έγκριση από χρήστη με δικαίωμα «Έγκριση» · <b>Προβολή</b>: φαίνεται κλειδωμένο · <b>—</b>: δεν φαίνεται. Ο Διαχειριστής αλλάζει πάντα όλα.</p>
      <?php if ($noUse): ?><div class="oe-alert"><?= icon('info', 15) ?> <span>Οι ρόλοι <b><?= e(implode(', ', array_column($noUse, 'label'))) ?></b> δεν έχουν το δικαίωμα «Επεξεργασία παραγγελιών»· βλέπουν μόνο, ό,τι κι αν οριστεί εδώ. <a href="/roles">Ρόλοι</a></span></div><?php endif; ?>
      <div class="tbl-wrap"><table class="tbl compact oe-matrix">
        <thead><tr><th>Πεδίο</th><?php foreach ($roles as $r): ?><th><?= e($r['label']) ?><?= $r['can_use'] ? '' : ' <small class="muted">(χωρίς δικαίωμα)</small>' ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($fields as $k => $f): if (!$f['on']) { continue; } ?>
          <tr><td><b><?= e($f['label']) ?></b><small class="muted"> · <?= e($f['group']) ?></small></td>
            <?php foreach ($roles as $r): $cur = $matrix[$r['code']][$k] ?? 'none'; ?>
              <td><?= $r['code'] === 'admin' ? '<span class="badge ok">Αλλαγή</span>' : $lvlSel('m[' . $r['code'] . '][' . $k . ']', $cur) ?></td>
            <?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>

  <?php elseif ($tab === 'users'): $ov = (array) ($cfg['users'] ?? []); $uById = array_column($users, null, 'id'); $i = 0; ?>
    <section class="card">
      <div class="card-h"><?= icon('users', 16) ?> Εξαιρέσεις ανά χρήστη</div>
      <p class="oe-p muted">Υπερισχύουν του ρόλου, για συγκεκριμένο χρήστη και πεδίο (π.χ. ένας packer που αλλάζει και διευθύνσεις χωρίς έγκριση).</p>
      <div class="tbl-wrap"><table class="tbl compact">
        <thead><tr><th>Χρήστης</th><th>Πεδίο</th><th>Επίπεδο</th><th>Ρόλος λέει</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($ov as $uid => $row): foreach ((array) $row as $k => $l): $u = $uById[(int) $uid] ?? null; $f = $fields[$k] ?? null; if (!$u || !$f) { continue; } ?>
          <tr><td><input type="hidden" name="u[<?= $i ?>][user]" value="<?= (int) $uid ?>"><b><?= e($u['name']) ?></b> <small class="muted"><?= e($u['username']) ?></small></td>
            <td><input type="hidden" name="u[<?= $i ?>][field]" value="<?= e($k) ?>"><?= e($f['label']) ?></td>
            <td><?= $lvlSel('u[' . $i . '][level]', (string) $l) ?></td>
            <td class="muted"><?= e(Fields::LEVELS[$matrix[$u['role']][$k] ?? 'none'] ?? '—') ?></td>
            <td><label class="oe-chk bad"><input type="checkbox" name="u[<?= $i++ ?>][del]" value="1"> διαγραφή</label></td></tr>
        <?php endforeach; endforeach; ?>
        <?php for ($n = 0; $n < 3; $n++, $i++): ?>
          <tr class="oe-new-row"><td><select class="input sm" name="u[<?= $i ?>][user]"><option value="">+ χρήστης…</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"><?= e($u['name']) ?></option><?php endforeach; ?></select></td>
            <td><select class="input sm" name="u[<?= $i ?>][field]"><?php foreach ($fields as $k => $f): if (!$f['on']) { continue; } ?><option value="<?= e($k) ?>"><?= e($f['label']) ?></option><?php endforeach; ?></select></td>
            <td><?= $lvlSel('u[' . $i . '][level]', 'edit') ?></td><td></td><td></td></tr>
        <?php endfor; ?>
        </tbody>
      </table></div>
    </section>

  <?php else: ?>
    <section class="card">
      <div class="card-h"><?= icon('database', 16) ?> Ενημέρωση SoftOne</div>
      <div class="oe-grid">
        <label class="oe-f"><span class="oe-l">Αντικείμενο παραγγελίας</span><input class="input mono" name="object" value="<?= e(Fields::object()) ?>" maxlength="30"><small class="muted">Συνήθως SALDOC.</small></label>
        <label class="oe-f"><span class="oe-l">Έγκριση</span><span class="oe-chk"><input type="checkbox" name="self_approve" value="1"<?= !empty($cfg['self_approve']) ? ' checked' : '' ?>> Επιτρέπεται να εγκρίνει κανείς δική του αλλαγή</span><small class="muted">Ο Διαχειριστής μπορεί πάντα.</small></label>
        <label class="oe-f oe-f-wide"><span class="oe-l">Ενημέρωση δεδομένων εφαρμογής</span><select class="input" name="local" data-oe-local><?php $lm = Fields::localMode(); foreach (Fields::LOCAL as $k => [$lb, $hn]): ?><option value="<?= $k ?>"<?= $lm === $k ? ' selected' : '' ?> data-hint="<?= e($hn) ?>"><?= e($lb) ?></option><?php endforeach; ?></select><small class="muted" data-oe-local-hint><?= e(Fields::LOCAL[$lm][1]) ?></small></label>
      </div>
      <ul class="oe-list">
        <li>Τρόπος: <b><?= $custom ? 'custom υπηρεσία' : 'τυπικό setData (KEY = FINDOC)' ?></b><?= $custom ? ' — διαδρομή «Αλλαγή παραγγελίας» στις <a href="/settings?pane=soft1#soft1">Ρυθμίσεις → Σύνδεση SoftOne</a>' . ((((array) \App\Core\App::config('soft1.endpoints', []))['orderedit'] ?? '') === '' ? ' <span class="badge bad">δεν έχει οριστεί</span>' : '') : '' ?>.</li>
        <li>Στέλνονται <b>μόνο τα πεδία που άλλαξαν</b>. Σε αλλαγή γραμμών στέλνονται όλες οι γραμμές με το MTRLINES τους (όσες λείπουν διαγράφονται στο SoftOne).</li>
        <li>Κάθε αποστολή γράφεται πρώτα στην ουρά (οθόνη SoftOne → Κινήσεις). Αν το SoftOne δεν απαντήσει, μένει «προς έλεγχο» και δεν ξαναστέλνεται μόνη της.</li>
        <li>Με «Και τοπικά» ή «Μόνο τοπικά» η εφαρμογή κρατά τη νέα τιμή και στους συγχρονισμούς, μέχρι το SoftOne να έχει την ίδια τιμή ή να αλλάξει το πεδίο σε κάτι άλλο (τότε υπερισχύει το SoftOne). Αν ακυρώσετε μια τέτοια αλλαγή, επανέρχονται οι τιμές του SoftOne.</li>
        <li>Με την προεπιλογή, η εφαρμογή αλλάζει την τιμή μόνο αφού το SoftOne απαντήσει θετικά, και ξαναδιαβάζει την παραγγελία στον επόμενο συγχρονισμό.</li>
        <li>Το ακριβές JSON και κανόνες σύνθεσης: <a href="/settings?pane=payloads#payloads">Ρυθμίσεις → Payloads → Αλλαγή παραγγελίας</a>.</li>
      </ul>
    </section>
  <?php endif; ?>

    <div class="oe-actions"><button class="btn primary"><?= icon('check', 15) ?> Αποθήκευση</button></div>
  </form>
</div>
<script>document.querySelector('[data-oe-local]')?.addEventListener('change', function (e) { var h = document.querySelector('[data-oe-local-hint]'); if (h) { h.textContent = e.target.selectedOptions[0].dataset.hint || ''; } });</script>
