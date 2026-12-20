<?php $b = $s['batch']; ?>
<div class="topbar">
  <a class="btn ghost sm" href="/pick" aria-label="Πίσω">←</a>
  <div><h1><span class="t-hide">Picking </span><?= e($b['code']) ?></h1><div class="sub"><?= e($b['user_name'] ?: '—') ?> · <?= e(dt($b['created_at'])) ?> · σκανάρετε το είδος, η οθόνη λέει σε ποιο τελάρο μπαίνει <span class="pk-who" data-pickers hidden></span></div></div>
  <div class="grow"></div>
  <div class="pk-tools">
    <span class="pk-live" data-live role="status" aria-live="polite" title="Συνδεδεμένο: οι σαρώσεις καταχωρούνται αμέσως"><i></i><b>Live</b></span>
    <span class="pk-off" data-offline hidden><span aria-hidden="true">💾</span><b></b></span>
    <button type="button" class="btn ghost sm" data-sound title="Ήχοι σάρωσης">🔊</button>
    <button type="button" class="btn ghost sm" data-big title="Μεγάλα γράμματα (κινητό / τερματικό)">A⁺</button>
    <button type="button" class="btn ghost sm" data-fullscreen title="Πλήρης οθόνη">⛶</button>
    <a class="btn sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank"><?= icon('printer', 15) ?><span class="hide-m"> Picking list</span></a>
    <a class="btn ghost sm hide-m" href="/pick/<?= (int) $b['id'] ?>/print?pending=1" target="_blank" title="Επανεκτύπωση μόνο όσων δεν έχουν μαζευτεί ακόμη">⏳ Εκκρεμή</a>
    <button class="btn sm" data-undo title="Αναίρεση τελευταίας σάρωσης">↶<span class="hide-m"> Αναίρεση</span> <span data-kbd="pick_undo"></span></button>
  </div>
</div>
<div class="content pick">
  <div class="pk-lock" id="pkLock" role="status" hidden></div>
  <div class="pk-head card">
    <div class="t-only pk-tline"><i class="pk-tbar"><i data-tbar style="width:0"></i></i><div><span data-tq>0 / 0 τεμ.</span><span data-ts>στάση 0 / 0</span></div></div>
    <div class="pk-ring" data-ring style="--p:0"><b class="num" data-pct>0%</b><small>ολοκλήρωση</small></div>
    <div class="pk-stats">
      <div><small>Τεμάχια</small><b class="num"><span data-picked>0</span><span class="muted">/<span data-total>0</span></span></b></div>
      <div><small>Στάσεις που μένουν</small><b class="num" data-stops-left>0</b></div>
      <div><small>Ελλείψεις</small><b class="num bad-t" data-short-total>0</b></div>
      <div><small>Ρυθμός</small><b class="num" data-rate>—</b></div>
      <div><small>Εκτίμηση λήξης</small><b class="num" data-eta>—</b></div>
      <div><small>Χρόνος</small><b class="num" data-elapsed>0′</b></div>
    </div>
    <label class="scan-in pk-scan"><?= icon('scan', 22) ?><input id="scanInput" autocomplete="off" inputmode="none" placeholder="Σκανάρετε barcode ή γράψτε SKU + Enter" autofocus><span class="pk-scan-state" data-scan-state>έτοιμο</span></label>
  </div>
  <div id="toast" class="pick-toast" hidden></div>
  <div id="pkFlash" class="pk-flash" hidden role="alert"></div>
  <div class="pk-gone" id="pkGone" role="alert" hidden></div>
  <div class="pick-grid">
    <div class="pk-main">
      <div class="card" id="currentStop"></div>
      <div class="card pk-upnext"><div class="card-h"><?= icon('pin', 16) ?> Επόμενες στάσεις</div><div id="upNext"></div></div>
    </div>
    <div class="pick-side" id="pkSheet">
      <button type="button" class="t-only pk-sheet-h" data-sheet aria-expanded="false"><?= icon('chevron', 15) ?> Τελάρα · Διαδρομή · Σαρώσεις</button>
      <div class="card">
        <div class="pk-tabs" role="tablist">
          <button type="button" class="on" data-ptab="route">Διαδρομή <i data-left-n></i></button>
          <button type="button" data-ptab="totes">Τελάρα <i data-totes-n></i></button>
          <button type="button" data-ptab="log">Σαρώσεις <i data-log-n></i></button>
        </div>
        <div data-ppane="route">
          <div class="pk-rtools">
            <label class="qsearch"><span>⌕</span><input type="search" data-rsearch data-autofocus-key="/" placeholder="Είδος, SKU, θέση, τελάρο…" autocomplete="off"></label>
            <div class="pk-rf">
              <button type="button" class="chip on" data-rf="todo">Εκκρεμούν</button>
              <button type="button" class="chip" data-rf="all">Όλες</button>
              <button type="button" class="chip" data-rf="short">Ελλείψεις</button>
            </div>
          </div>
          <div id="route" class="route-list"></div>
        </div>
        <div data-ppane="totes" hidden><div id="toteGrid" class="tote-grid"></div></div>
        <div data-ppane="log" hidden><div id="scanLog"></div></div>
      </div>
    </div>
  </div>
  <form method="post" action="/pick/<?= (int) $b['id'] ?>/finish" id="finishForm" class="selbar" hidden><?= csrf_field() ?>
    <span><b>✅ Όλα μαζεύτηκαν</b> <span style="opacity:.7" data-short-note></span></span><div class="grow"></div>
    <button class="btn primary"><?= icon('check', 16) ?> Ολοκλήρωση → Εκτέλεση</button>
  </form>
</div>
<script>window.PICK = <?= json_encode(['id' => (int) $b['id'], 'ts' => time(), 'state' => $s, 'manual' => can('picking.run'), 'me' => \App\Core\Auth::id(), 'lockMin' => \App\Services\Picking::LOCK_MINUTES, 'fields' => \App\Services\ItemFields::forJs('picking')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
