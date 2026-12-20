<?php
/** @var array $o @var list<array> $lines @var array $t @var list<string> $allowed @var bool $canDecide @var array $alts @var list<array> $history @var ?array $msg @var string $back */
use App\Services\Shortage as SH;
use App\Services\StockFix as SF;

$IF = static fn(string $k) => \App\Services\ItemFields::show('execute', $k);
$cur = $o['short_decision'];
$state = match (true) {
    $o['status'] === 'executed' => ['ok', 'Εκτελέστηκε'],
    $o['status'] === 'closed' => ['', 'Έκλεισε στο SoftOne'],
    $o['status'] === 'open' && $cur === 'wait' => ['warn', 'Αναμονή αποθέματος'],
    $o['status'] === 'open' && $cur === 'replace' => ['info', 'Περιμένει απάντηση πελάτη'],
    $o['status'] === 'open' => ['', 'Εκκρεμής'],
    !empty($o['packed_at']) => ['info', 'Συσκευάστηκε'],
    $t['short'] > 0 && !$cur => ['bad', 'Χρειάζεται απόφαση'],
    default => ['brand', 'Προς εκτέλεση'],
};
$last = $history[0] ?? null;
?>
<div class="topbar">
  <a class="btn ghost sm" href="<?= e($back) ?>" aria-label="Πίσω">←</a>
  <div><h1>Έλλειψη · <?= e($o['fincode']) ?></h1>
    <div class="sub"><?= e($o['customer_name'] ?: '—') ?> · <?= e(dt($o['trndate'])) ?><?php if ($o['batch_id'] && $o['status'] === 'batched'): ?> · <a href="/execute/batch/<?= (int) $o['batch_id'] ?>"><?= e($o['batch_code']) ?></a> · τελάρο T<?= (int) $o['tote'] ?><?php endif; ?><?= (int) $o['backorder'] ? ' · υπόλοιπο #' . (int) $o['backorder'] : '' ?></div></div>
  <div class="grow"></div>
  <span class="badge lg <?= $state[0] ?>"><?= e($state[1]) ?></span>
</div>
<div class="content sh-page">
  <?= partial('partials/flashes') ?>
  <div class="sh-grid<?= !$msg && !$history ? ' one' : '' ?>">
    <div class="sh-main">
      <section class="card">
        <div class="card-h"><?= icon('box', 16) ?> Είδη <span class="muted"><?= count($lines) ?> γραμμές<?= !empty($asDecided) ? ' · όπως στο picking, ' . e(ago($history[0]['created_at'])) : '' ?></span>
          <span class="grow"></span>
          <span class="sh-tot"><span>Ζητήθηκαν <b class="num"><?= SF::q($t['open']) ?></b></span><span>Μαζεύτηκαν <b class="num ok-t"><?= SF::q($t['picked']) ?></b></span><span>Λείπουν <b class="num <?= $t['short'] > 0 ? 'bad-t' : '' ?>"><?= SF::q($t['short']) ?></b></span></span></div>
        <ul class="sh-lines">
          <?php $ST = \App\Services\Stores::byMtrl(array_column($lines, 'mtrl')); foreach ($lines as $l): $miss = (float) $l['qty_short']; $iu = $IF('image') ? \App\Services\ItemImages::url($l) : null; ?>
          <li class="<?= $miss > 0 ? 'is-short' : '' ?>">
            <?php if ($IF('image')): ?><span class="mini-th"><?php if ($iu): ?><img src="<?= e($iu) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><?php endif; ?>
            <div class="sh-li"><b><?= e($l['item_name'] ?: $l['item_code']) ?></b>
              <small class="muted"><?= e(trim(implode(' · ', array_filter([$l['color'], $l['size']])))) ?><?= $IF('sku') ? ' · SKU ' . e($l['item_code']) : '' ?><?= $IF('bin') && $l['bin'] ? ' · ' . e($l['bin']) : '' ?></small>
              <?= (float) $l['qty_short'] > 0 ? \App\Services\Stores::chips($ST[(int) $l['mtrl']] ?? null) : '' ?></div>
            <span class="sh-q"><b class="num"><?= SF::q((float) $l['qty_picked']) ?></b><small>/<?= SF::q((float) $l['qty_open']) ?></small></span>
            <?php if ($miss > 0): ?><span class="badge bad">−<?= SF::q($miss) ?></span><?php elseif ((float) $l['qty_picked'] >= (float) $l['qty_open'] && (float) $l['qty_open'] > 0): ?><span class="badge ok">✓</span><?php else: ?><span></span><?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul>
      </section>

      <?php if ($canDecide && ai_on('shortage')): ?>
      <section class="card ai-card">
        <div class="card-h"><?= icon('sparkles', 16) ?> Πρόταση AI <span class="muted">· απόφαση, υποκατάστατα και μήνυμα προς τον πελάτη</span>
          <button type="button" class="btn sm" style="margin-left:auto" data-ai-run="/ai/shortage/<?= (int) $o['findoc'] ?>" data-ai-kind="shortage" data-ai-out="#aiShortOut"><?= icon('sparkles', 14) ?> Πρόταση</button></div>
        <div class="ai-result" id="aiShortOut" hidden></div>
      </section>
      <?php endif; ?>
      <?php if ($canDecide): ?>
      <form method="post" action="/shortages/<?= (int) $o['findoc'] ?>" class="card sh-decide" data-sh-form><?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= e($back) ?>">
        <div class="card-h"><?= icon('alert', 16) ?> Απόφαση <?= $cur ? '<span class="muted">· τρέχουσα: ' . e(SH::DECISIONS[$cur][0]) . '</span>' : '' ?></div>
        <div class="sh-opts" role="radiogroup" aria-label="Απόφαση">
          <?php foreach (SH::DECISIONS as $k => [$lbl, $hint, $ic]): $ok = in_array($k, $allowed, true); ?>
          <label class="sh-opt <?= $ok ? '' : 'off' ?>" <?= $ok ? '' : 'title="Δεν μαζεύτηκε κανένα τεμάχιο"' ?>>
            <input type="radio" name="decision" value="<?= $k ?>" required <?= $ok ? '' : 'disabled' ?> <?= $cur === $k ? 'checked' : '' ?> data-sh-opt data-ai-decision>
            <span class="sh-ic"><?= icon($ic, 18) ?></span><span class="sh-ot"><b><?= e($lbl) ?></b><small><?= e($hint) ?></small></span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="sh-alts" data-sh-alts hidden>
          <b>Εναλλακτικές για πρόταση στον πελάτη</b>
          <?php $any = false; foreach ($lines as $l): if ((float) $l['qty_short'] <= 0) { continue; } $list = $alts[(int) $l['id']] ?? []; ?>
          <div class="sh-alt"><small><?= e($l['item_name'] ?: $l['item_code']) ?> <span class="muted"><?= e(trim($l['color'] . ' ' . $l['size'])) ?></span></small>
            <?php if ($list): $any = true; ?><div class="sh-chips"><?php foreach ($list as $a): ?>
              <label class="chip"><input type="checkbox" name="alts[]" value="<?= (int) $a['mtrl'] ?>"><span><?= e(trim(implode(' · ', array_filter([$a['color'], $a['size']]))) ?: $a['code']) ?> <em><?= SF::q($a['stock']) ?> τεμ.</em></span></label>
            <?php endforeach; ?></div>
            <?php else: ?><span class="muted">Δεν βρέθηκε άλλη παραλλαγή με απόθεμα.</span><?php endif; ?>
          </div>
          <?php endforeach; ?>
          <?php if (!$any): ?><small class="muted">Μπορείτε να προτείνετε εναλλακτική και τηλεφωνικά· το μήνυμα θα το αναφέρει.</small><?php endif; ?>
        </div>
        <div class="sh-foot">
          <input class="input" name="note" maxlength="200" placeholder="Σημείωση (προαιρετικά, π.χ. «ο πελάτης ενημερώθηκε τηλεφωνικά»)">
          <button class="btn primary"><?= icon('check', 15) ?> Εφαρμογή</button>
        </div>
      </form>
      <?php elseif ($t['short'] <= 0 && !$history): ?>
      <div class="card iss-empty"><span><?= icon('check', 26) ?></span><b>Χωρίς έλλειψη</b><small>Όλα τα τεμάχια της παραγγελίας μαζεύτηκαν.</small></div>
      <?php endif; ?>
    </div>

    <div class="sh-side">
      <?php if ($msg): ?>
      <section class="card sh-msg" id="msg" data-sh-msg="<?= (int) $o['findoc'] ?>">
        <div class="card-h"><?= icon('user', 16) ?> Ενημέρωση πελάτη
          <span class="grow"></span><span class="badge <?= $o['msg_at'] || ($last['msg_at'] ?? null) ? 'ok' : 'warn' ?>" data-sh-st><?= ($last['msg_at'] ?? null) ? 'Ενημερώθηκε ' . e(ago($last['msg_at'])) . ' · ' . e(SH::VIA[$last['msg_via']] ?? '') : 'Δεν έχει ενημερωθεί' ?></span></div>
        <div class="sh-mb">
          <small class="muted"><?= e(SH::DECISIONS[$last['decision']][0]) ?> · <?= $msg['email'] ? e($msg['email']) : 'χωρίς email' ?> · <?= $msg['phone'] ? e($msg['phone']) : 'χωρίς τηλέφωνο' ?></small>
          <input class="input" value="<?= e($msg['subject']) ?>" data-sh-subj aria-label="Θέμα">
          <textarea class="input" rows="12" data-sh-body aria-label="Κείμενο"><?= e($msg['body']) ?></textarea>
          <div class="sh-send">
            <?php if ($msg['email']): ?><a class="btn primary sm" href="#" data-sh-via="email" data-to="<?= e($msg['email']) ?>"><?= icon('upload', 14) ?> Email</a><?php endif; ?>
            <?php if ($msg['phone']): ?><a class="btn sm" href="#" data-sh-via="sms" data-to="<?= e(preg_replace('/[^0-9+]/', '', (string) $msg['phone'])) ?>">SMS</a>
            <a class="btn sm" href="#" data-sh-via="viber">Viber</a><?php endif; ?>
            <button type="button" class="btn sm" data-sh-via="copy"><?= icon('copy', 14) ?> Αντιγραφή</button>
            <button type="button" class="btn ghost sm" data-sh-via="other" title="Ο πελάτης ενημερώθηκε με άλλο τρόπο (π.χ. τηλεφωνικά)">Ενημερώθηκε τηλεφωνικά</button>
          </div>
          <small class="muted">Το email και το SMS ανοίγουν στο δικό σας πρόγραμμα με το κείμενο έτοιμο. Τα πρότυπα αλλάζουν στις Ρυθμίσεις → Εκτέλεση.</small>
        </div>
      </section>
      <?php endif; ?>
      <?php if ($history): ?>
      <section class="card sh-hist">
        <div class="card-h"><?= icon('clock', 16) ?> Ιστορικό</div>
        <ul>
          <?php foreach ($history as $h): ?>
          <li><b><?= e(SH::DECISIONS[$h['decision']][0] ?? $h['decision']) ?></b>
            <small class="muted"><?= $h['auto'] ? 'αυτόματα' : e($h['user_name'] ?: '—') ?> · <span title="<?= e(dt($h['created_at'])) ?>"><?= e(ago($h['created_at'])) ?></span><?= $h['msg_at'] ? ' · ενημέρωση ' . e(SH::VIA[$h['msg_via']] ?? '') . ' ' . e(ago($h['msg_at'])) : '' ?></small>
            <?php if ($h['note']): ?><em>«<?= e($h['note']) ?>»</em><?php endif; ?></li>
          <?php endforeach; ?>
        </ul>
      </section>
      <?php endif; ?>
    </div>
  </div>
</div>
