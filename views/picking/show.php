<?php $b = $s['batch']; ?>
<div class="topbar">
  <a class="btn ghost sm" href="/pick" aria-label="Πίσω">←</a>
  <div><h1>Picking <?= e($b['code']) ?></h1><div class="sub">Σκανάρετε το barcode του είδους· η οθόνη λέει σε ποιο τελάρο μπαίνει</div></div>
  <div class="grow"></div>
  <a class="btn sm" href="/pick/<?= (int) $b['id'] ?>/print" target="_blank"><?= icon('printer', 15) ?> Picking list</a>
  <button class="btn sm" data-undo>↶ Αναίρεση</button>
</div>
<div class="content pick">
  <div class="card scan-bar">
    <label class="scan-in"><?= icon('scan', 20) ?><input id="scanInput" autocomplete="off" inputmode="none" placeholder="Σκανάρετε barcode ή γράψτε κωδικό + Enter" autofocus></label>
    <div class="pick-prog"><span class="num"><b data-picked>0</b>/<span data-total>0</span></span><div class="progress"><i data-bar></i></div></div>
  </div>
  <div id="toast" class="pick-toast" hidden></div>
  <div class="pick-grid">
    <div class="card" id="currentStop"></div>
    <div class="card"><div class="card-h"><?= icon('pin', 16) ?> Διαδρομή <span class="muted" style="font-weight:500" data-left></span></div><div id="route"></div></div>
  </div>
  <form method="post" action="/pick/<?= (int) $b['id'] ?>/finish" id="finishForm" class="selbar" hidden><?= csrf_field() ?>
    <span><b>Όλα μαζεύτηκαν</b> <span style="opacity:.7" data-short-note></span></span><div class="grow"></div>
    <button class="btn primary"><?= icon('check', 16) ?> Ολοκλήρωση → Εκτέλεση</button>
  </form>
</div>
<script>window.PICK = <?= json_encode(['id' => (int) $b['id'], 'state' => $s, 'manual' => can('picking.run')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
