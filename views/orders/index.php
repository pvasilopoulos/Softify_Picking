<?php
$M = \App\Services\ItemFields::money();
$q = static fn(array $over = []) => '/orders?' . http_build_query(array_filter($over + ['tab' => $tab] + $f, static fn($v) => $v !== '' && $v !== null));
$avMeta = ['full' => ['ok', 'Πλήρως', 'check'], 'partial' => ['warn', 'Μερικώς', 'alert'], 'none' => ['bad', 'Χωρίς απόθεμα', 'x']];
$canBatch = can('batches.create') && $tab === 'open';
$nFilters = \App\Controllers\OrdersController::activeFilters($f);
// Κεφαλίδα με ταξινόμηση: 1ο κλικ αύξουσα (φθίνουσα για ποσά/ημερομηνίες), 2ο αντίστροφα, 3ο επιστροφή στην προεπιλογή
$th = static function (string $key, string $label, string $cls = '') use ($q, $f): string {
    $on = $f['sort'] === $key;
    $first = in_array($key, ['date', 'cod', 'pieces', 'value'], true) ? 'desc' : 'asc';
    $next = !$on ? ['sort' => $key, 'dir' => $first] : ($f['dir'] === $first ? ['sort' => $key, 'dir' => $first === 'asc' ? 'desc' : 'asc'] : ['sort' => null, 'dir' => null]);
    $arrow = $on ? ($f['dir'] === 'desc' ? '↓' : '↑') : '↕';
    return '<th class="' . e(trim($cls . ' sortable' . ($on ? ' sorted' : ''))) . '"' . ($on ? ' aria-sort="' . ($f['dir'] === 'desc' ? 'descending' : 'ascending') . '"' : '') . '><a href="' . e($q($next)) . '" title="Ταξινόμηση κατά «' . e($label) . '»">' . e($label) . '<span class="sort-ar">' . $arrow . '</span></a></th>';
};
?>
<div class="topbar">
  <div>
    <h1>Παραγγελίες</h1>
    <div class="sub">
      <?php if ($mode !== 'live'): ?><span class="badge warn">Δοκιμαστικά δεδομένα</span><?php endif; ?>
      <span class="syncbar <?= in_array($sync['state'], ['running', 'queued'], true) ? 'is-run' : ($sync['state'] === 'error' ? 'is-err' : 'is-ok') ?>" data-syncbar data-status="<?= e(json_encode($sync, JSON_UNESCAPED_UNICODE)) ?>">
        <span class="sb-dot"></span>
        <span class="sb-item"><small>Τελευταίος</small><b data-sync-label data-last="<?= e((string) $lastSync) ?>"><?= $lastSync ? e(dt($lastSync, 'H:i:s')) : '—' ?></b><em data-sb-ago><?= e(ago($lastSync)) ?></em></span>
        <span class="sb-sep"></span>
        <span class="sb-item"><small>Επόμενος</small><b data-sb-next>—</b><em data-sb-in></em></span>
        <span class="sb-ring" aria-hidden="true"><svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="15" class="sb-ring-bg"/><circle cx="18" cy="18" r="15" class="sb-ring-fg" data-sb-ring/></svg></span>
        <span class="sb-res" data-sb-res></span>
      </span>
    </div>
  </div>
  <div class="grow"></div>
  <?php if (can('orders.sync')): ?><form method="post" action="/orders/sync" data-sync-form><?= csrf_field() ?><button class="btn" data-sync-btn <?= in_array($sync['state'], ['running', 'queued'], true) ? 'disabled' : '' ?>><?= icon('sync', 16) ?><span class="hide-m">Συγχρονισμός</span></button></form><?php endif; ?>
  <?php if (can('batches.create')): ?>
    <form method="post" action="/batches/next" data-next-form class="hide-m" style="display:flex;gap:6px" title="Οι επόμενες κατά τον κανόνα διαθεσιμότητας, με τα φίλτρα της λίστας">
      <?= csrf_field() ?>
      <?php foreach ($f as $k => $v): if ($v !== ''): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endif; endforeach; ?>
      <select class="select" name="n" aria-label="Πλήθος"><?php foreach ([5, 10, 15, 20, 30] as $n): ?><option <?= $n === 10 ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select>
      <button class="btn primary"><?= icon('zap', 16) ?> Φέρε μου τις επόμενες<?= $nFilters ? ' (' . $nFilters . ' φίλτρα)' : '' ?></button>
    </form>
  <?php endif; ?>
</div>

<div class="content">
  <?= partial('partials/flashes') ?>
  <?php $held = (\App\Services\SyncRunner::state()['result'] ?? [])['close_held'] ?? 0; if ($held): ?>
    <div class="flash warning co-held"><?= icon('alert', 17) ?><span>Ο τελευταίος συγχρονισμός θα έκλεινε <b><?= (int) $held ?></b> παραγγελίες μαζί, πάνω από το όριο ασφαλείας (<?= (int) \App\Services\OrderSync::closeMax() ?>). <b>Δεν έκλεισε καμία.</b> Αν είναι σωστό (π.χ. εκτελέστηκαν μαζικά στο SoftOne), εγκρίνετέ το· αλλιώς ελέγξτε το SoftOne.</span>
      <?php if (can('orders.sync')): ?><form method="post" action="/orders/sync/approve-close" onsubmit="return confirm('Να κλείσουν έως <?= (int) $held ?> παραγγελίες που δεν είναι πια εκκρεμείς στο SoftOne;')"><?= csrf_field() ?><button class="btn sm"><?= icon('check', 14) ?> Έγκριση κλεισίματος</button></form><?php endif; ?>
      <?php if (can('settings.manage')): ?><a class="btn sm ghost" href="/settings?pane=general#closed-orders">Όριο</a><?php endif; ?></div>
  <?php endif; ?>
  <div class="flash error" data-sync-error <?= $syncError ? '' : 'hidden' ?>><?= icon('alert', 17) ?><span>Αποτυχία συγχρονισμού με το SoftOne: <span data-sync-msg><?= e((string) $syncError) ?></span></span></div>
  <div class="flash info" data-sync-fresh hidden><?= icon('sync', 17) ?><span data-sync-fresh-msg></span> <a href="" class="btn sm" data-sync-reload>Ανανέωση λίστας</a></div>

  <div class="stats stats-5">
    <?php foreach (['full', 'partial', 'none'] as $k): [$tone, $label, $ic] = $avMeta[$k]; ?>
      <a class="card stat <?= $f['av'] === $k && $tab === 'open' ? 'on' : '' ?>" style="--tone:var(--<?= $tone ?>)" href="<?= e($q(['tab' => 'open', 'av' => $f['av'] === $k ? null : $k])) ?>">
        <span class="stat-ic" style="background:var(--<?= $tone ?>-soft);color:var(--<?= $tone ?>)"><?= icon($ic, 20) ?></span>
        <span><b class="num"><?= (int) ($av[$k] ?? 0) ?></b><small><?= $k === 'none' ? 'Δεν εξυπηρετούνται' : 'Εξυπηρετούνται ' . mb_strtolower($label) ?></small></span>
      </a>
    <?php endforeach; ?>
    <a class="card stat <?= $tab === 'batched' ? 'on' : '' ?>" style="--tone:var(--brand)" href="/orders?tab=batched">
      <span class="stat-ic" style="background:var(--brand-soft);color:var(--brand)"><?= icon('batch', 20) ?></span>
      <span><b class="num"><?= $counts['batched'] ?></b><small>Σε picking · <?= count($myBatches) ?> batches</small></span>
    </a>
    <a class="card stat <?= $f['late'] !== '' && $tab === 'open' ? 'on' : '' ?>" style="--tone:var(--<?= $late ? 'bad' : 'ok' ?>)" href="<?= e($q(['tab' => 'open', 'late' => $f['late'] !== '' ? null : '1'])) ?>" title="Εκκρεμείς παλαιότερες από <?= $lateDays ?> ημέρες">
      <span class="stat-ic" style="background:var(--<?= $late ? 'bad' : 'ok' ?>-soft);color:var(--<?= $late ? 'bad' : 'ok' ?>)"><?= icon('clock', 20) ?></span>
      <span><b class="num"><?= $late ?></b><small>Καθυστερημένες · > <?= $lateDays ?> ημ.</small></span>
    </a>
  </div>

  <?php
    $vq = static fn(array $vf) => '/orders?' . http_build_query(['tab' => 'open'] + $vf);
    $isView = static fn(array $vf) => $tab === 'open' && array_filter(array_intersect_key($f, array_flip(['q', 'from', 'to', 'pay', 'pcs', 'cat', 'av', 'cod', 'city', 'late', 'prio', 'courier'])), static fn($v) => $v !== '') == $vf;
  ?>
  <div class="oviews" data-oviews>
    <span class="ov-l"><?= icon('zap', 14) ?> Προβολές</span>
    <a class="ov <?= $tab === 'open' && !$nFilters ? 'on' : '' ?>" href="/orders">Όλες οι εκκρεμείς <b class="num"><?= $counts['open'] ?></b></a>
    <?php foreach ($views as $k => $v): ?>
      <a class="ov ov-<?= $k ?> <?= $isView($v['f']) ? 'on' : '' ?> <?= $v['n'] ? '' : 'zero' ?>" href="<?= e($vq($v['f'])) ?>"><?= e($v['label']) ?> <b class="num"><?= $v['n'] ?></b></a>
    <?php endforeach; ?>
    <span class="ov-mine" data-ov-mine></span>
    <button type="button" class="ov ov-save" data-ov-save title="Αποθήκευση των τρεχόντων φίλτρων ως προσωπική προβολή (σε αυτή τη συσκευή)">☆ Αποθήκευση προβολής</button>
  </div>
  <div class="orders-wrap">
    <div class="card">
      <div class="tabs in-card">
        <?php foreach (\App\Controllers\OrdersController::TABS as $k => $l): ?>
          <a href="<?= e($q(['tab' => $k])) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= e($l) ?> <span class="cnt num"><?= $counts[$k] ?></span></a>
        <?php endforeach; ?>
      </div>
      <?php
        $panelKeys = ['from', 'to', 'pay', 'pcs', 'cat', 'av', 'cod', 'city', 'prio'];
        $nPanel = count(array_filter(array_intersect_key($f, array_flip($panelKeys)), static fn($v) => $v !== ''));
        $sel = static fn(string $name, array $opts, string $cur) => '<select class="input" name="' . $name . '" data-autosubmit>' . implode('', array_map(static fn($k, $l) => '<option value="' . e((string) $k) . '"' . ($cur === (string) $k ? ' selected' : '') . '>' . e($l) . '</option>', array_keys($opts), $opts)) . '</select>';
        $today = date('Y-m-d');
        $ranges = ['Σήμερα' => [$today, $today], 'Χθες' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))], '7 ημέρες' => [date('Y-m-d', strtotime('-6 days')), $today], '30 ημέρες' => [date('Y-m-d', strtotime('-29 days')), $today]];
      ?>
      <form class="toolbar tb2" method="get" action="/orders">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <?php if ($f['av'] && $tab !== 'open'): ?><input type="hidden" name="av" value="<?= e($f['av']) ?>"><?php endif; ?>
        <?php if ($f['late'] !== ''): ?><input type="hidden" name="late" value="1"><?php endif; ?>
        <?php if ($f['courier'] !== ''): ?><input type="hidden" name="courier" value="<?= e($f['courier']) ?>"><?php endif; ?>
        <?php if ($f['sort'] !== ''): ?><input type="hidden" name="sort" value="<?= e($f['sort']) ?>"><input type="hidden" name="dir" value="<?= e($f['dir']) ?>"><?php endif; ?>
        <div class="tb-row">
          <label class="search"><?= icon('search', 16) ?><input class="input" name="q" value="<?= e($f['q']) ?>" placeholder="Αναζήτηση: αριθμός, πελάτης, τηλέφωνο, κωδικός, περιγραφή ή barcode είδους" data-autofocus-key="/"><button type="button" class="search-x" data-search-clear title="Καθαρισμός αναζήτησης" aria-label="Καθαρισμός αναζήτησης" <?= $f['q'] === '' ? 'hidden' : '' ?>>×</button><kbd class="kbd">/</kbd></label>
          <button type="button" class="btn tb-ftoggle <?= $nPanel ? 'has' : '' ?>" data-ftoggle aria-expanded="false" aria-controls="fpanel"><?= icon('sliders', 16) ?> Φίλτρα<?php if ($nPanel): ?> <span class="cnt num"><?= $nPanel ?></span><?php endif; ?><span class="chev"><?= icon('chevron', 14) ?></span></button>
          <?php $QS = (int) \App\Core\App::config('app.quick_select', 0); if ($canBatch && $orders && $QS > 0): ?><button type="button" class="btn tb-quick" data-sel-first="<?= $QS ?>" title="Τσεκάρει τις πρώτες <?= $QS ?> παραγγελίες της λίστας για νέο batch (αλλάζει στις Ρυθμίσεις → Εκτέλεση)"><?= icon('check', 16) ?> Πρώτες <b class="num"><?= $QS ?></b></button><?php endif; ?>
          <?php if ($canBatch && $tab === 'open' && ai_on('batch')): ?><button type="button" class="btn tb-ai" data-ai-run="/ai/batch" data-ai-kind="batch" data-ai-out="#aiOrdersOut" title="Το AI προτείνει παραγγελίες για το επόμενο picking (επείγουσες, παλιές, λίγες ζώνες) και τις τσεκάρει· εσείς ελέγχετε και δημιουργείτε"><?= icon('sparkles', 16) ?> Πρόταση batch</button><?php endif; ?>
          <?php if (ai_on('flags')): ?><button type="button" class="btn tb-ai" data-ai-run="/ai/flags" data-ai-kind="flags" data-ai-out="#aiOrdersOut" title="Το AI διαβάζει τις σημειώσεις πελατών και βάζει ετικέτες (δώρο, ώρα παράδοσης, τηλέφωνο πριν…)"><?= icon('sparkles', 16) ?> Ετικέτες</button><?php endif; ?>
          <label class="tb-sort <?= $f['sort'] !== '' ? 'on' : '' ?>" title="Ταξινόμηση"><?= icon('columns', 15) ?><select data-sort-select aria-label="Ταξινόμηση"><option value="<?= e($q(['sort' => null, 'dir' => null])) ?>">Ταξινόμηση: <?= $tab === 'open' ? 'FIFO' : 'νεότερες' ?></option><?php foreach (\App\Controllers\OrdersController::SORTS as $k => [$l]): foreach (['asc' => '↑', 'desc' => '↓'] as $d => $ar): ?><option value="<?= e($q(['sort' => $k, 'dir' => $d])) ?>" <?= $f['sort'] === $k && $f['dir'] === $d ? 'selected' : '' ?>><?= e($l) ?> <?= $ar ?></option><?php endforeach; endforeach; ?></select></label>
          <?= column_picker('orders', \App\Controllers\OrdersController::allowedColumns(), $cols, ['Παραγγελία']) ?>
        </div>

        <div class="ai-result" id="aiOrdersOut" hidden></div>
        <div class="fpanel" id="fpanel" data-fpanel hidden>
          <section class="fgroup">
            <h5><?= icon('clock', 13) ?> Ημερομηνία παραγγελίας</h5>
            <div class="frange">
              <label class="ff <?= $f['from'] !== '' ? 'on' : '' ?>"><span>Από</span><input class="input" type="date" name="from" value="<?= e($f['from']) ?>" data-autosubmit></label>
              <span class="dash">–</span>
              <label class="ff <?= $f['to'] !== '' ? 'on' : '' ?>"><span>Έως</span><input class="input" type="date" name="to" value="<?= e($f['to']) ?>" data-autosubmit></label>
            </div>
            <div class="fquick">
              <?php foreach ($ranges as $l => [$a, $b]): ?><a class="qchip <?= $f['from'] === $a && $f['to'] === $b ? 'on' : '' ?>" href="<?= e($q(['from' => $a, 'to' => $b])) ?>"><?= e($l) ?></a><?php endforeach; ?>
            </div>
          </section>
          <section class="fgroup">
            <h5><?= icon('box', 13) ?> Περιεχόμενο</h5>
            <div class="fgrid">
              <label class="ff <?= $f['pcs'] !== '' ? 'on' : '' ?>"><span>Τεμάχια</span><?= $sel('pcs', ['' => 'Όλα', '1' => 'Μονοτεμάχιες', '2' => '2 τεμάχια', '3+' => '3 και πάνω'], $f['pcs']) ?></label>
              <label class="ff <?= $f['cat'] !== '' ? 'on' : '' ?>"><span>Σεζόν / κατηγορία</span><?= $sel('cat', ['' => 'Όλες'] + array_combine($categories, $categories), $f['cat']) ?></label>
              <?php if ($tab === 'open'): ?><label class="ff <?= $f['av'] !== '' ? 'on' : '' ?>"><span>Διαθεσιμότητα</span><?= $sel('av', ['' => 'Όλες', 'full' => 'Πλήρως', 'partial' => 'Μερικώς', 'none' => 'Χωρίς απόθεμα'], $f['av']) ?></label><?php endif; ?>
              <label class="ff check <?= $f['prio'] !== '' ? 'on' : '' ?>"><span>Προτεραιότητα</span><span class="ck"><input type="checkbox" name="prio" value="1" <?= $f['prio'] !== '' ? 'checked' : '' ?> data-autosubmit> Μόνο επείγουσες</span></label>
            </div>
          </section>
          <section class="fgroup">
            <h5><?= icon('truck', 13) ?> Πληρωμή &amp; αποστολή</h5>
            <div class="fgrid">
              <label class="ff <?= $f['pay'] !== '' ? 'on' : '' ?>"><span>Τρόπος πληρωμής</span><?= $sel('pay', ['' => 'Όλοι'] + array_combine($payments, $payments), $f['pay']) ?></label>
              <label class="ff <?= $f['cod'] !== '' ? 'on' : '' ?>"><span>Αντικαταβολή</span><?= $sel('cod', ['' => 'Όλες', 'yes' => 'Με αντικαταβολή', 'no' => 'Χωρίς'], $f['cod']) ?></label>
              <label class="ff <?= $f['city'] !== '' ? 'on' : '' ?>"><span>Πόλη / Τ.Κ.</span><input class="input" name="city" value="<?= e($f['city']) ?>" placeholder="π.χ. Αθήνα ή 151" data-autosubmit></label>
            </div>
          </section>
        </div>

        <?php
          $labels = ['q' => 'Αναζήτηση', 'from' => 'Από', 'to' => 'Έως', 'pay' => 'Πληρωμή', 'pcs' => 'Τεμάχια', 'cat' => 'Κατηγορία', 'av' => 'Διαθεσιμότητα', 'cod' => 'Αντικαταβολή', 'city' => 'Πόλη / Τ.Κ.', 'late' => 'Καθυστέρηση', 'prio' => 'Επείγουσες', 'courier' => 'Μεταφορέας', 'sort' => 'Ταξινόμηση'];
          $nice = ['late' => ['1' => '> ' . $lateDays . ' ημέρες'], 'pcs' => ['1' => 'Μονοτεμάχιες', '2' => '2 τεμάχια', '3+' => '3 και πάνω'], 'av' => ['full' => 'Πλήρως', 'partial' => 'Μερικώς', 'none' => 'Χωρίς απόθεμα'], 'cod' => ['yes' => 'Με αντικαταβολή', 'no' => 'Χωρίς'], 'prio' => ['1' => 'Ναι']];
          $cn = array_column($couriers, 'name', 'code');
          $active = [];
          foreach ($labels as $k => $l) {
              if (($f[$k] ?? '') === '') { continue; }
              $v = $k === 'sort' ? ((\App\Controllers\OrdersController::SORTS[$f['sort']][0] ?? $f['sort']) . ($f['dir'] === 'desc' ? ' ↓' : ' ↑'))
                 : ($k === 'courier' ? ($cn[$f['courier']] ?? $f['courier']) : (in_array($k, ['from', 'to'], true) ? date('d/m/Y', strtotime($f[$k])) : ($nice[$k][$f[$k]] ?? $f[$k])));
              $active[] = [$l, $v, $q($k === 'sort' ? ['sort' => null, 'dir' => null] : [$k => null])];
          }
        ?>
        <div class="afilters" data-clear-filters <?= $active ? '' : 'hidden' ?>>
          <span class="af-label">Ενεργά:</span>
          <?php foreach ($active as [$l, $v, $href]): ?><a class="af" href="<?= e($href) ?>" title="Αφαίρεση φίλτρου"><span><?= e($l) ?>:</span> <b><?= e($v) ?></b><i>×</i></a><?php endforeach; ?>
          <a class="btn sm clear-f on" href="/orders?tab=<?= e($tab) ?>" title="Καθαρισμός όλων των φίλτρων, της αναζήτησης και της ταξινόμησης"><?= icon('x', 14) ?> Καθαρισμός όλων</a>
        </div>
        <div class="chips carriers">
          <a class="chip <?= $f['courier'] === '' ? 'on' : '' ?>" href="<?= e($q(['courier' => null])) ?>">Όλοι οι μεταφορείς</a>
          <?php foreach ($couriers as $c): ?>
            <a class="chip <?= $f['courier'] === (string) $c['code'] ? 'on' : '' ?>" href="<?= e($q(['courier' => $c['code']])) ?>"><?= carrier_tag(['courier_code' => $c['code'], 'courier_name' => $c['name'], 'shipment_id' => $c['shipment_id'], 'carrier' => $c['carrier']]) ?> <span class="n num"><?= (int) $c['n'] ?></span></a>
          <?php endforeach; ?>
        </div>
      </form>
      <div class="resbar">
        <span class="rb-n"><b class="num"><?= number_format((int) ($sum['n'] ?? 0), 0, ',', '.') ?></b> παραγγελίες<?php if ((int) ($sum['n'] ?? 0) > count($orders)): ?> <span class="muted">· εμφανίζονται οι πρώτες <?= count($orders) ?></span><?php endif; ?></span>
        <span class="rb-k"><?= icon('box', 14) ?> <b class="num"><?= qty($sum['pieces'] ?? 0) ?></b> τεμ.</span>
        <?php if ($M): ?><span class="rb-k"><?= icon('orders', 14) ?> <b class="num"><?= money($sum['total'] ?? 0) ?></b></span><?php endif; ?>
        <?php if ((float) ($sum['cod'] ?? 0) > 0): ?><span class="rb-k" title="Αντικαταβολές"><?= icon('truck', 14) ?> <?php if ($M): ?><b class="num"><?= money($sum['cod']) ?></b> <?php endif; ?>αντικ. · <?= (int) $sum['n_cod'] ?></span><?php endif; ?>
        <div class="grow"></div>
        <?php if ($canBatch && $orders): ?><button type="button" class="btn ghost sm" data-sel-full title="Επιλέγει όλες τις πλήρως διαθέσιμες της λίστας για νέο batch"><?= icon('check', 15) ?> Πλήρως διαθέσιμες</button><?php endif; ?>
        <button type="button" class="btn ghost sm" data-density title="Συμπαγής / άνετη προβολή γραμμών"><?= icon('menu', 15) ?> <span data-density-l>Συμπαγής</span></button>
        <a class="btn ghost sm" href="<?= e(str_replace('/orders?', '/orders/export?', $q())) ?>" title="Εξαγωγή της λίστας με τα τρέχοντα φίλτρα σε CSV (Excel)"><?= icon('upload', 15) ?> CSV</a>
      </div>
      <div class="tbl-wrap">
        <?php $C = \App\Controllers\OrdersController::COLUMNS; ?>
        <table class="tbl <?= hidden_col_classes($C, $cols) ?>" id="ordersTable" data-cols-table="orders">
          <thead><tr>
            <?php if ($canBatch): ?><th class="cb"><input type="checkbox" data-check-all aria-label="Επιλογή όλων"></th><?php endif; ?>
            <th class="sortable<?= in_array($f['sort'], ['order', 'date', 'fifo'], true) ? ' sorted' : '' ?>"><span class="th-multi"><?= str_replace(['<th class="sortable', '</th>'], ['<span class="', '</span>'], $th('order', 'Παραγγελία') . str_replace('<th class="', '<th class="sortable c-fifo ', $th('fifo', 'FIFO'))) ?></span></th>
            <?= $th('customer', 'Πελάτης', 'c-customer') ?>
            <th class="c-items">Είδη</th>
            <th class="c-phone">Τηλέφωνο</th>
            <th class="c-email">Email</th>
            <th class="c-address">Διεύθυνση</th>
            <?= $th('city', 'Πόλη', 'c-city') ?>
            <?= $th('zip', 'Τ.Κ.', 'c-zip') ?>
            <?= $th('payment', 'Πληρωμή', 'c-payment') ?>
            <?= $th('carrier', 'Μεταφορέας', 'c-carrier hide-m') ?>
            <th class="c-locker">Locker</th>
            <?= $th('cod', 'Αντικαταβολή', 'c-cod r') ?>
            <?= $th('series', 'Σειρά', 'c-series r') ?>
            <?= $th('pieces', 'Τεμ.', 'c-pieces r hide-m') ?>
            <?= $th('value', 'Αξία', 'c-value r hide-m') ?>
            <?= $th('status', 'Κατάσταση', 'c-status') ?>
          </tr></thead>
          <tbody>
          <?php foreach ($orders as $o): [$tone, $label] = $avMeta[$o['availability'] ?? 'none'] ?? ['', '—']; ?>
            <?php $ageD = (int) floor((strtotime(date('Y-m-d')) - strtotime(date('Y-m-d', strtotime((string) $o['trndate'])))) / 86400); $ageC = $o['status'] !== 'open' ? '' : ($ageD >= $lateDays ? 'age-bad' : ($ageD >= 1 ? 'age-warn' : 'age-ok')); ?>
            <tr data-findoc="<?= (int) $o['findoc'] ?>" data-pcs="<?= (float) $o['pieces'] ?>" data-val="<?= $M ? (float) $o['total'] : '' ?>" data-cod="<?= $M ? (float) $o['cod_amount'] : ((float) $o['cod_amount'] > 0 ? 'x' : '') ?>" data-av="<?= e((string) $o['availability']) ?>" class="<?= $ageC === 'age-bad' ? 'is-late' : '' ?>">
              <?php if ($canBatch): ?><td onclick="event.stopPropagation()"><input type="checkbox" name="ids[]" value="<?= (int) $o['findoc'] ?>" form="batchForm" aria-label="Επιλογή <?= e($o['fincode']) ?>"></td><?php endif; ?>
              <?php $hasNo = (string) $o['fincode'] !== '' && (string) $o['fincode'] !== (string) $o['findoc']; ?>
              <td class="ord"><div class="ord-top"><b class="ord-no num"<?= cp_attr($hasNo ? $o['fincode'] : (string) $o['findoc'], 'Αριθμός παραγγελίας') ?>><?= $hasNo ? e($o['fincode']) : (int) $o['findoc'] ?></b><?php if ($hasNo): ?><span class="fid-chip num c-findoc" title="FINDOC SoftOne">FINDOC <?= (int) $o['findoc'] ?></span><?php endif; ?><?= $o['priority'] ? '<span class="prio">● Επείγον</span>' : '' ?></div>
                <div class="ord-meta"><span class="age <?= $ageC ?>" title="<?= e(dt($o['trndate'], 'd/m/Y H:i')) ?>"><?= e(dt($o['trndate'])) ?> · <?= e(ago($o['trndate'])) ?></span><?= $o['fifo_rank'] ? '<span class="fifo c-fifo" title="Σειρά κατανομής αποθέματος">FIFO ' . (int) $o['fifo_rank'] . '</span>' : '' ?></div>
                <?php $AF = \App\Services\Ai\Insights::storedFlags($o['ai_flags'] ?? null); if ($AF['tags']): ?><div class="ai-tags" title="<?= e($AF['note'] ?: 'Ετικέτες AI από τις σημειώσεις') ?>"><?php foreach ($AF['tags'] as $t): ?><span class="ai-tag t-<?= e($t['key']) ?>"><?= e($t['label']) ?></span><?php endforeach; ?></div><?php endif; ?></td>
              <td class="c-customer"><div class="cust-cell"><div class="cust"><b<?= cp_attr($o['customer_name'], 'Πελάτης') ?>><?= e($o['customer_name']) ?></b><small><?= e(implode(' · ', array_filter([in_array('city', $cols, true) ? null : $o['ship_city'], in_array('payment', $cols, true) ? null : $o['payment_name']]))) ?></small></div></div></td>
              <td class="c-items"><?php $tb = $thumbs[(int) $o['findoc']] ?? null; if ($tb): ?><div class="mini-ths"><?php foreach ($tb['items'] as $it): ?><span class="mini-th" title="<?= e($it['name']) ?>"><?php if ($it['url'] !== ''): ?><img src="<?= e($it['url']) ?>" alt="" loading="lazy" onerror="this.remove()"><?php endif; ?></span><?php endforeach; ?><?php if ($tb['more']): ?><span class="mini-more">+<?= (int) $tb['more'] ?></span><?php endif; ?></div><?php endif; ?></td>
              <td class="c-phone num nowrap"><span<?= cp_attr($o['phone'], 'Τηλέφωνο') ?>><?= e((string) $o['phone']) ?></span></td>
              <td class="c-email muted"><span<?= cp_attr($o['email'], 'Email') ?>><?= e((string) $o['email']) ?></span></td>
              <td class="c-address"><?= e((string) $o['ship_address']) ?></td>
              <td class="c-city"><?= e((string) $o['ship_city']) ?></td>
              <td class="c-zip num"><?= e((string) $o['ship_zip']) ?></td>
              <td class="c-payment"><?= e((string) $o['payment_name']) ?></td>
              <td class="c-carrier hide-m"><?= carrier_tag($o) ?></td>
              <td class="c-locker num"><?= e((string) $o['locker_id']) ?></td>
              <td class="c-cod r num"><?= $M && (float) $o['cod_amount'] > 0 ? money($o['cod_amount']) : '' ?></td>
              <td class="c-series r num"><?= $o['series'] ? (int) $o['series'] : '' ?></td>
              <td class="c-pieces r num hide-m"><?= qty($o['pieces']) ?></td>
              <td class="c-value r num hide-m"><?= $M ? money($o['total']) : '' ?></td>
              <td class="c-status">
                <?php if ($o['status'] === 'open'): $ap = (float) $o['pieces'] > 0 ? min(100, (int) round(100 * (float) $o['alloc'] / (float) $o['pieces'])) : 0; ?><span class="badge <?= $tone ?>"><span class="dot"></span><?= e($label) ?></span>
                  <?php if (($o['availability'] ?? '') !== 'full'): ?><span class="avbar" title="Καλύπτονται <?= qty($o['alloc']) ?> από <?= qty($o['pieces']) ?> τεμάχια"><i class="rbar <?= $ap > 0 ? 'w' : 'z' ?>"><i style="width:<?= $ap ?>%"></i></i><small class="num"><?= qty($o['alloc']) ?>/<?= qty($o['pieces']) ?></small></span><?php endif; ?>
                <?php elseif ($o['status'] === 'batched' && $o['packed_at']): ?><a class="badge info blink" href="/execute/batch/<?= (int) $o['batch_id'] ?>" title="Άνοιγμα στην Εκτέλεση"><?= icon('check', 13) ?>Συσκευάστηκε · <?= e($o['batch_code']) ?></a>
                <?php elseif ($o['status'] === 'batched'): ?><a class="badge brand blink" href="/<?= can('picking.run') ? 'pick' : 'execute/batch' ?>/<?= (int) $o['batch_id'] ?>" title="Άνοιγμα του batch"><?= icon('batch', 13) ?><?= e($o['batch_code']) ?> · T<?= (int) $o['tote'] ?></a><?php if ($o['picker_name']): ?> <small class="muted"><?= e($o['picker_name']) ?></small><?php endif; ?>
                <?php elseif ($o['status'] === 'closed'): ?><span class="badge" title="Δεν είναι πια εκκρεμής στο SoftOne<?= $o['closed_at'] ? ' · ' . e(dt($o['closed_at'])) : '' ?>"><?= icon('x', 12) ?>Έκλεισε<?= $o['closed_at'] ? ' ' . e(ago($o['closed_at'])) : '' ?></span><?php if ($o['batch_code']): ?> <small class="muted" title="Ήταν σε picking όταν έκλεισε"><?= e($o['batch_code']) ?> · T<?= (int) $o['tote'] ?></small><?php endif; ?>
                <?php else: ?><span class="badge ok"><?= icon('check', 13) ?><?= e($o['erp_doc']) ?></span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php if (!$orders): ?><div class="empty"><?= icon('orders', 34) ?><div>Δεν υπάρχουν παραγγελίες με αυτά τα κριτήρια.</div></div><?php endif; ?>
      </div>
    </div>

    <div class="drawer-bg" data-drawer-close hidden></div>
    <aside class="card panel drawer" id="panel" aria-label="Λεπτομέρειες παραγγελίας"></aside>
  </div>

  <?php if ($canBatch): ?>
    <form id="batchForm" method="post" action="/batches" class="selbar" hidden>
      <?= csrf_field() ?>
      <span><b data-sel-count>0</b> επιλεγμένες</span>
      <span class="sel-sum muted" data-sel-sum></span>
      <span class="sel-warn" data-sel-warn hidden></span>
      <div class="grow"></div>
      <button type="button" class="btn sm" data-sel-full title="Επιλογή όλων των πλήρως διαθέσιμων της λίστας">Μόνο πλήρως διαθέσιμες</button>
      <button type="button" class="btn sm" data-clear-sel>Καθαρισμός</button>
      <button class="btn primary" data-batch-go><?= icon('batch', 16) ?> Δημιουργία batch <span data-kbd="ord_batch"></span></button>
    </form>
  <?php endif; ?>
</div>
