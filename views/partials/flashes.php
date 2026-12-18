<?php foreach (flashes() as [$t, $m]): ?>
  <div class="flash <?= e($t) ?>"><?= icon($t === 'error' ? 'alert' : ($t === 'warning' ? 'alert' : 'check'), 17) ?><span><?= e($m) ?></span></div>
<?php endforeach; ?>
