<?php $b = $s['batch']; ?>
<div class="topbar">
  <a class="btn ghost sm" href="/pick" aria-label="Πίσω">←</a>
  <div><h1>Picking <?= e($b['code']) ?></h1><div class="sub">Σκανάρετε το barcode του είδους· η οθόνη λέει σε ποιο τελάρο μπαίνει</div></div>
  <div class="grow"></div>
  <a class="btn sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank"><?= icon('printer', 15) ?> Picking list</a>
  <button class="btn sm" data-undo>↶ Αναίρεση</button>
</div>
<div class="content pick">
  <div class="pick-kpis">
    <div><small>Πρόοδος</small><b class="num" data-pct>0%</b></div>
    <div><small>Στάσεις που μένουν</small><b class="num" data-stops-left>0</b></div>
    <div><small>Ελλείψεις</small><b class="num bad-t" data-short-total>0</b></div>
    <div><small>Picker</small><b><?= e($b['user_name'] ?: '—') ?></b></div>
    <div><small>Χρόνος σε αυτή την οθόνη</small><b class="num" data-elapsed>0′</b></div>
  </div>
  <div class="card scan-bar">
    <label class="scan-in"><?= icon('scan', 20) ?><input id="scanInput" autocomplete="off" inputmode="none" placeholder="Σκανάρετε barcode ή γράψτε κωδικό + Enter" autofocus></label>
    <div class="pick-prog"><span class="num"><b data-picked>0</b>/<span data-total>0</span></span><div class="progress"><i data-bar></i></div></div>
  </div>
  <div id="toast" class="pick-toast" hidden></div>
  <div class="pick-grid">
    <div class="card" id="currentStop"></div>
    <div class="pick-side">
      <div class="card"><div class="card-h"><?= icon('pin', 16) ?> Διαδρομή <span class="muted" style="font-weight:500" data-left></span><div class="grow"></div><button type="button" class="chip" data-hide-done title="Απόκρυψη ολοκληρωμένων στάσεων">Κρύψε τα ✓</button></div><div id="route" class="route-list"></div></div>
      <div class="card"><div class="card-h"><?= icon('activity', 16) ?> Τελευταίες σαρώσεις</div><div id="scanLog"></div></div>
    </div>
  </div>
  <form method="post" action="/pick/<?= (int) $b['id'] ?>/finish" id="finishForm" class="selbar" hidden><?= csrf_field() ?>
    <span><b>Όλα μαζεύτηκαν</b> <span style="opacity:.7" data-short-note></span></span><div class="grow"></div>
    <button class="btn primary"><?= icon('check', 16) ?> Ολοκλήρωση → Εκτέλεση</button>
  </form>
</div>
<script>window.PICK = <?= json_encode(['id' => (int) $b['id'], 'state' => $s, 'manual' => can('picking.run')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
