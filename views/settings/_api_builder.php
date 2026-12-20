<?php
/**
 * Σύνθεση payload ανά κλήση API (Ρυθμίσεις → Payloads Web Services).
 * Αριστερά οι κλήσεις, δεξιά η επιλεγμένη: κανόνες «διαδρομή JSON = τιμή» με τύπο και συνθήκη, μεταβλητές,
 * ζωντανή προεπισκόπηση του αιτήματος (βασικό / τελικό, με επισήμανση όσων αλλάζουν), αναμενόμενη απάντηση και τελευταία κλήση.
 */
use App\Services\ApiPayload as AP;
use App\Services\PayloadMap;

$apCfg = AP::config();
$apCustom = \App\Core\App::config('soft1.api') !== 'standard';
$wsAll = \App\Services\WsPayloads::all();
$J = [\App\Services\WsPayloads::class, 'json'];
$PM = PayloadMap::config();
$fixObj = \App\Services\StockFix::config()['object'];
$apMigrated = !is_array(\App\Core\App::config('soft1.api_payloads')) && $apCfg['convert'];

$apPresets = [
    'orders' => [
        ['Από τελευταίο συγχρονισμό', ['path' => 'FROM', 'value' => '{SYNC.LAST}', 'type' => 'string', 'skip' => 1]],
        ['Υποκατάστημα', ['path' => 'BRANCH', 'value' => '{CFG.BRANCH}', 'type' => 'string']],
        ['Παράμετρος SQL', ['path' => 'param2', 'value' => '{SYNC.LAST_DATE}', 'type' => 'string']],
    ],
    'stock' => [['Αποθήκη', ['path' => 'WHOUSE', 'value' => '1000', 'type' => 'int']], ['Μόνο με κίνηση από', ['path' => 'FROM', 'value' => '{TODAY}', 'type' => 'string']]],
    'convert' => [
        ['Αποθήκη', ['path' => 'data.SALDOC.WHOUSE', 'value' => '1000', 'type' => 'int']],
        ['Σχόλια με voucher', ['path' => 'data.SALDOC.COMMENTS', 'value' => 'Softify · {ORDER.FINCODE} · {SHIPPING.VOUCHER}', 'type' => 'string']],
        ['Voucher σε MTRDOC', ['path' => 'data.MTRDOC.CCCVOUCHER', 'value' => '{SHIPPING.VOUCHER}', 'type' => 'string', 'skip' => 1]],
        ['Τρόπος αποστολής', ['path' => 'data.SALDOC.SHIPMENT', 'value' => '{SHIPPING.SHIPMENT_ID}', 'type' => 'int', 'skip' => 1]],
        ['Ημερομηνία σήμερα', ['path' => 'data.SALDOC.TRNDATE', 'value' => '{TODAY}', 'type' => 'string']],
        ['Θέση στη γραμμή', ['path' => 'data.ITELINES.*.COMMENTS1', 'value' => '{LINE.BIN}', 'type' => 'string', 'skip' => 1]],
        ['Αντικαταβολή → πληρωμή', ['path' => 'data.SALDOC.PAYMENT', 'value' => '1003', 'type' => 'int', 'if_var' => 'SHIPPING.COD_AMOUNT', 'if_op' => 'filled']],
    ],
    'print' => [['Αντίτυπα', ['path' => 'COPIES', 'value' => '1', 'type' => 'int']], ['Φόρμα ανά παραστατικό', ['path' => 'FORM', 'value' => '', 'type' => 'string', 'if_var' => 'DOC.OBJECT', 'if_op' => 'eq', 'if_val' => 'RETAILDOC']]],
    'stockfix' => [
        ['Σχόλια καταμέτρησης', ['path' => 'data.' . $fixObj . '.COMMENTS', 'value' => 'Καταμέτρηση {COUNT.ITEM_CODE} · θέση {COUNT.BIN} · {COUNT.COUNTED} (σύστημα {COUNT.SYSTEM})', 'type' => 'string']],
        ['Αποθήκη', ['path' => 'data.' . $fixObj . '.WHOUSE', 'value' => '1000', 'type' => 'int']],
        ['Θέση στη γραμμή', ['path' => 'data.ITELINES.*.COMMENTS1', 'value' => '{COUNT.BIN}', 'type' => 'string', 'skip' => 1]],
        ['Αιτιολογία μείωσης', ['path' => 'data.' . $fixObj . '.REMARKS', 'value' => 'Έλλειμμα', 'type' => 'string', 'if_var' => 'COUNT.DIRECTION', 'if_op' => 'eq', 'if_val' => 'minus']],
    ],
    'transfer' => [
        ['Ημερομηνία σήμερα', ['path' => 'data.ITEDOC.TRNDATE', 'value' => '{TODAY}', 'type' => 'string']],
        ['Σχόλια', ['path' => 'data.ITEDOC.COMMENTS', 'value' => 'Ενδοδιακίνηση {TRANSFER.FROM_NAME} → {TRANSFER.TO_NAME} · {TRANSFER.QTY} τεμ.', 'type' => 'string']],
        ['Αποθήκη προορισμού', ['path' => 'data.MTRDOC.WHOUSESEC', 'value' => '1000', 'type' => 'int']],
        ['Θέση στη γραμμή', ['path' => 'data.ITELINES.*.COMMENTS1', 'value' => '{LINE.BIN}', 'type' => 'string', 'skip' => 1]],
    ],
    'image' => [['Μέγεθος', ['path' => 'SIZE', 'value' => '600', 'type' => 'int']]],
    'series' => [['Μόνο ενεργές', ['path' => 'ISACTIVE', 'value' => '1', 'type' => 'int']]],
];

$apRow = static function (string $call, $i, array $r): string {
    $n = 'apl[' . $call . '][' . $i . ']';
    $hasIf = ($r['if_var'] ?? '') !== '';
    ob_start(); ?>
    <div class="ab-row<?= !empty($r['off']) ? ' off' : '' ?>" data-ab-row>
      <label class="ab-on" title="Ενεργός κανόνας"><input type="checkbox" name="<?= $n ?>[on]" value="1" <?= empty($r['off']) ? 'checked' : '' ?> data-ab-on><span></span></label>
      <input class="input sm mono" name="<?= $n ?>[path]" value="<?= e($r['path'] ?? '') ?>" list="abp-<?= $call ?>" placeholder="π.χ. data.SALDOC.WHOUSE" aria-label="Διαδρομή JSON" autocomplete="off" spellcheck="false">
      <input class="input sm mono" name="<?= $n ?>[value]" value="<?= e($r['value'] ?? '') ?>" placeholder="σταθερά ή {ΜΕΤΑΒΛΗΤΗ}" aria-label="Τιμή" data-ab-val autocomplete="off" spellcheck="false">
      <select class="select sm" name="<?= $n ?>[type]" aria-label="Τύπος" data-ab-type><?php foreach (AP::TYPES as $k => $l): ?><option value="<?= $k ?>" <?= ($r['type'] ?? 'auto') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
      <label class="pm-skip" title="Ο κανόνας παραλείπεται όταν η τιμή βγαίνει κενή"><input type="checkbox" name="<?= $n ?>[skip]" value="1" <?= !empty($r['skip']) ? 'checked' : '' ?>> αν υπάρχει</label>
      <button type="button" class="icon-btn<?= $hasIf ? ' on' : '' ?>" data-ab-iftoggle title="Συνθήκη: ο κανόνας ισχύει μόνο όταν…"><?= icon('filter', 15) ?></button>
      <button type="button" class="icon-btn" data-ab-del title="Αφαίρεση κανόνα"><?= icon('x', 15) ?></button>
      <div class="ab-if" data-ab-if <?= $hasIf ? '' : 'hidden' ?>>
        <span class="muted">Μόνο όταν</span>
        <input class="input sm mono" name="<?= $n ?>[if_var]" value="<?= e($r['if_var'] ?? '') ?>" list="abv-<?= $call ?>" placeholder="ΜΕΤΑΒΛΗΤΗ, π.χ. ORDER.SERIES" aria-label="Μεταβλητή συνθήκης" autocomplete="off">
        <select class="select sm" name="<?= $n ?>[if_op]" aria-label="Σύγκριση" data-ab-op><?php foreach (AP::OPS as $k => $l): ?><option value="<?= $k ?>" <?= ($r['if_op'] ?? 'eq') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <input class="input sm mono" name="<?= $n ?>[if_val]" value="<?= e($r['if_val'] ?? '') ?>" placeholder="τιμή" aria-label="Τιμή συνθήκης" data-ab-ifval>
      </div>
    </div>
<?php return (string) ob_get_clean(); };

$apLines = static function (array $lines): string {
    $h = '';
    foreach ($lines as $l) {
        $h .= '<span class="l' . ($l['c'] ? ' c' : '') . '">' . e($l['t']) . "</span>\n";
    }
    return $h;
};
?>
<input type="hidden" name="apl[_]" value="1">
<?php if ($apMigrated): ?>
  <div class="notice info ab-mig"><?= icon('info', 16) ?> Οι κανόνες της παλιάς «Σύνθεσης payload» μεταφέρθηκαν στον <b>Μετασχηματισμό παραγγελίας</b> ως διαδρομές JSON. Ισχύουν όπως πριν· με την αποθήκευση περνούν στη νέα μορφή.</div>
<?php endif; ?>
<div class="ab" data-ab>
  <nav class="ab-nav" aria-label="Κλήσεις API">
    <?php foreach ($wsAll as $i => $w): $call = $w['call'] ?? null; $cnt = $call ? count(array_filter($apCfg[$call] ?? [], static fn($r) => empty($r['off']))) : 0; ?>
      <button type="button" class="ab-go<?= $i === 0 ? ' on' : '' ?><?= $w['configured'] ? '' : ' dim' ?>" data-ab-go="<?= $i ?>">
        <span class="ws-dot <?= $w['log'] ? ($w['log']['ok'] ? 'ok' : 'bad') : '' ?>"></span>
        <span class="ab-go-t"><b><?= e($w['title']) ?></b><small><?= e($w['when']) ?></small></span>
        <?php if ($call): ?><span class="ab-cnt<?= $cnt ? ' on' : '' ?>" data-ab-cnt="<?= $i ?>"><?= $cnt ?></span><?php else: ?><span class="ab-lock" title="Στοιχεία σύνδεσης: δεν αλλάζουν από κανόνες"><?= icon('lock', 13) ?></span><?php endif; ?>
      </button>
    <?php endforeach; ?>
  </nav>

  <div class="ab-main">
    <?php foreach ($wsAll as $i => $w): $call = $w['call'] ?? null; $pv = $call ? AP::preview($call) : null; $rid = 'abq' . $i; $sid = 'abs' . $i; ?>
      <section class="card ab-call" data-ab-call="<?= $i ?>" <?= $call ? 'data-call="' . $call . '"' : '' ?> <?= $i === 0 ? '' : 'hidden' ?>>
        <div class="card-h"><?= icon($call ? 'sliders' : 'lock') ?><div class="h-t"><b><?= e($w['title']) ?></b><small><?= e($w['when']) ?></small></div>
          <div class="grow"></div>
          <?php if (!$w['configured']): ?><span class="badge warn">Δεν έχει οριστεί</span><?php endif; ?>
          <?php if ($w['log']): ?><span class="badge <?= $w['log']['ok'] ? 'ok' : 'bad' ?>" title="Τελευταία κλήση"><span class="dot"></span><?= $w['log']['ok'] ? 'OK' : 'Σφάλμα' ?> · <?= e(dt($w['log']['at'], 'd/m H:i')) ?> · <?= (int) $w['log']['ms'] ?> ms</span><?php else: ?><span class="badge">Καμία κλήση ακόμη</span><?php endif; ?>
        </div>
        <div class="ws-url"><span class="ws-method"><?= e($w['method']) ?></span><code class="mono"><?= e($w['url']) ?></code><span class="muted">Content-Type: application/json</span></div>

        <?php if ($call): $vars = AP::vars($call); ?>
          <div class="ab-build">
            <div class="ab-h">
              <div><b>Σύνθεση αιτήματος</b><small class="muted">Κάθε κανόνας γράφει μια τιμή σε μια διαδρομή του JSON (<code>data.SALDOC.WHOUSE</code>, <code>data.ITELINES.*.COMMENTS1</code> για κάθε γραμμή). Εφαρμόζονται με τη σειρά, πάνω στο βασικό αίτημα της εφαρμογής.</small></div>
            </div>
            <?php if (!empty($apPresets[$call])): ?>
              <div class="pm-presets ab-presets"><span class="muted">Γρήγορα:</span>
                <?php foreach ($apPresets[$call] as [$pl, $pr]): ?><button type="button" class="pchip" data-ab-add="<?= e(json_encode($pr, JSON_UNESCAPED_UNICODE)) ?>"><?= icon('plus', 12) ?> <?= e($pl) ?></button><?php endforeach; ?>
              </div>
            <?php endif; ?>
            
            <?php if (ai_on('payload')): ?>
              <div class="ab-ai"><?= icon('sparkles', 15) ?><input class="input" data-name="wish" id="abWish-<?= e($call) ?>" maxlength="1000" placeholder="Περιγράψτε τι θέλετε, π.χ. «βάλε το voucher στα σχόλια και αποθήκη 2000 όταν ο μεταφορέας είναι ACS»"
                  onkeydown="if (event.key === 'Enter') { event.preventDefault(); this.nextElementSibling.click(); }">
                <button type="button" class="btn sm" data-ai-run="/ai/payload" data-ai-kind="payload" data-ai-param-call="<?= e($call) ?>" data-ai-fields="#abWish-<?= e($call) ?>" data-ai-out="#abAi-<?= e($call) ?>">Κανόνες με AI</button></div>
              <div class="ai-result" id="abAi-<?= e($call) ?>" hidden></div>
            <?php endif; ?>
            <div class="ab-rows" data-ab-rows>
              <?php foreach ($apCfg[$call] ?? [] as $ri => $r) { echo $apRow($call, $ri, $r); } ?>
            </div>
            <div class="ab-empty muted" data-ab-empty <?= ($apCfg[$call] ?? []) ? 'hidden' : '' ?>>Χωρίς κανόνες — στέλνεται το βασικό αίτημα της εφαρμογής.</div>
            <div class="ab-actions">
              <button type="button" class="btn sm" data-ab-add="{}"><?= icon('plus', 14) ?> Νέος κανόνας</button>
              <details class="pm-vars ab-vars">
                <summary><b>{ }</b> Μεταβλητές <span class="muted">— κλικ για εισαγωγή στο τελευταίο πεδίο τιμής · σε παρένθεση η τιμή στο δείγμα</span></summary>
                <?php foreach ($vars as $g => $vs): ?>
                  <div class="pm-vg"><small><?= e($g) ?></small><?php foreach ($vs as $vv): $sv = $pv['vars'][$vv] ?? null; ?><button type="button" class="pm-var" data-pm-var="{<?= e($vv) ?>}" title="<?= $sv === null || $sv === '' ? 'κενό στο δείγμα' : e(mb_strimwidth((string) $sv, 0, 80, '…')) ?>"><?= e($vv) ?></button><?php endforeach; ?></div>
                <?php endforeach; ?>
              </details>
            </div>
            <template data-ab-tpl><?= $apRow($call, '__I__', []) ?></template>
            <datalist id="abp-<?= $call ?>"><?php foreach (AP::paths($call, $apCustom) as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?></datalist>
            <datalist id="abv-<?= $call ?>"><?php foreach ($vars as $vs) { foreach ($vs as $vv) { if (!str_contains($vv, '<')) { echo '<option value="' . e($vv) . '">'; } } } ?></datalist>

            <?php if ($call === 'convert'): ?>
              <div class="pm-two ab-opts">
                <div>
                  <div class="pm-sec-h"><b>Πεδία γραμμών (ITELINES)</b></div>
                  <div class="seg-radio">
                    <?php foreach (['standard' => ['Βασικά', 'MTRL, QTY1, FINDOCS, MTRLINESS'], 'custom' => ['Επιλογή', 'βασικά + όσα τσεκάρετε'], 'all' => ['Όλα', 'πλήρη στοιχεία (μόνο custom WS)']] as $k => [$l, $d]): ?>
                      <label><input type="radio" name="pm[lines]" value="<?= $k ?>" <?= $PM['lines'] === $k ? 'checked' : '' ?> data-pm-lines><span><b><?= $l ?></b><small><?= $d ?></small></span></label>
                    <?php endforeach; ?>
                  </div>
                  <div class="pm-fields" data-pm-fields <?= $PM['lines'] === 'custom' ? '' : 'hidden' ?>>
                    <?php foreach (array_diff(PayloadMap::LINE_ALL, PayloadMap::LINE_BASE) as $lf): ?>
                      <label class="pm-fchip"><input type="checkbox" name="pm[line_fields][]" value="<?= $lf ?>" <?= in_array($lf, $PM['line_fields'], true) ? 'checked' : '' ?>><span><?= $lf ?></span></label>
                    <?php endforeach; ?>
                  </div>
                </div>
                <div>
                  <div class="pm-sec-h"><b>Επιπλέον στοιχεία</b></div>
                  <label class="f toggle"><input type="checkbox" name="pm[softify]" value="1" <?= $PM['softify'] ? 'checked' : '' ?>><span><b>Μπλοκ SOFTIFY</b><small>Παραγγελία, πελάτης, αποστολή, picking και σύνολα — μόνο στο custom web service· το τυπικό setData δεν το δέχεται.</small></span></label>
                  <div class="f-hint">Το <code>data.SALDOC</code> στους κανόνες είναι η κεφαλίδα του παραστατικού, όποιο object κι αν βγάλει το σενάριο της σειράς (π.χ. RETAILDOC).</div>
                </div>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="ws-grid">
          <div class="ws-block">
            <div class="ws-bh"><b>Αίτημα (request)</b>
              <?php if ($call): ?>
                <span class="muted ab-meta" data-ab-meta><?= e($pv['note']) ?><?= $pv['changed'] ? ' · ' . count($pv['changed']) . ' αλλαγές' : '' ?></span>
                <div class="grow"></div>
                <div class="ab-tabs"><button type="button" class="on" data-ab-view="final">Τελικό</button><button type="button" data-ab-view="base">Βασικό</button></div>
              <?php else: ?><div class="grow"></div><?php endif; ?>
              <button type="button" class="btn ghost sm" data-copy="#<?= $rid ?>"><?= icon('copy', 14) ?> Αντιγραφή</button>
            </div>
            <?php if ($call): ?>
              <pre class="ws-pre ab-pre" id="<?= $rid ?>" data-ab-pre><?= $apLines($pv['lines']) ?></pre>
              <pre hidden data-ab-base><?= e($pv['base']) ?></pre>
              <div class="ab-sess muted"><?= icon('lock', 12) ?> Κατά την αποστολή προστίθενται το clientID και το appId της σύνδεσης· δεν αλλάζουν από κανόνες.</div>
            <?php else: ?>
              <pre class="ws-pre" id="<?= $rid ?>"><?= e($J($w['request'])) ?></pre>
            <?php endif; ?>
          </div>
          <div class="ws-block">
            <div class="ws-bh"><b>Αναμενόμενη απάντηση</b><div class="grow"></div><button type="button" class="btn ghost sm" data-copy="#<?= $sid ?>"><?= icon('copy', 14) ?> Αντιγραφή</button></div>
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
</div>
