<?php
/**
 * Άδεια εταιρείας: τρέχουσα, αλλαγή (αναβάθμιση / υποβάθμιση / ανανέωση) με «Τι αλλάζει», ιστορικό, επαναφορά.
 * @var array $t @var array $info @var ?array $cur @var list<array> $hist @var ?array $preview @var ?array $issued @var array $vals @var ?array $restore @var array $mods
 */
use App\Core\Modules;
use App\Services\LicenseChange;

$id = (int) $t['id'];
$allM = Modules::all();
$K = LicenseChange::KINDS;
$kb = static fn(?string $k) => $k && isset($K[$k]) ? '<span class="badge ' . $K[$k][1] . '">' . e($K[$k][0]) . '</span>' : '<span class="badge">Έκδοση</span>';
$v = static fn(string $k) => e((string) ($vals[$k] ?? ''));
$expD = $cur['expires'] ?? null;
$stateL = ['on' => 'ενεργό', 'off' => 'στην άδεια · κλειστό', 'nolic' => 'εκτός άδειας'];
$P = $preview && !empty($preview['ok']) ? $preview : null;
?>
<div class="topbar">
  <?= back_btn('/tenants#t' . $id, 'Εταιρείες') ?>
  <div><h1>Άδεια χρήσης · <?= e($t['name']) ?></h1>
    <div class="sub"><span class="mono"><?= e($t['code']) ?></span> · Install ID <span class="mono"<?= cp_attr((string) \App\Core\Tenant::as($id, static fn() => \App\Core\License::installId()), 'Install ID') ?>><?= e(\App\Core\Tenant::as($id, static fn() => \App\Core\License::installId())) ?></span></div></div>
  <div class="grow"></div>
</div>
<div class="content tl">

  <section class="card tl-cur">
    <div class="card-h"><?= icon('shield') ?> Τρέχουσα άδεια</div>
    <div class="card-b">
      <?php if ($cur): ?>
        <div class="tl-kpis">
          <div><small>Ταυτόχρονοι χρήστες</small><b><?= (int) $cur['users'] ?></b></div>
          <div><small>Τερματικά</small><b><?= (int) $cur['terminals'] ?></b></div>
          <div><small>Λογαριασμοί</small><b><?= (int) $cur['named'] ?: '∞' ?></b></div>
          <div><small>Λήξη</small><b class="<?= $expD && ($info['days_left'] ?? 99) < 30 ? 'warn-t' : '' ?>"><?= $expD ? e(date('d/m/Y', strtotime($expD))) : 'Χωρίς λήξη' ?></b><?php if ($expD): ?><small><?= (int) $info['days_left'] >= 0 ? 'σε ' . (int) $info['days_left'] . ' ημέρες' : 'σε περίοδο χάριτος' ?></small><?php endif; ?></div>
        </div>
      <?php else: ?>
        <div class="note warn"><?= icon('alert', 15) ?> <b>Χωρίς έγκυρη άδεια</b><?= $info['error'] ? ' · ' . e((string) $info['error']) : '' ?></div>
      <?php endif; ?>
      <div class="tl-mods">
        <?php foreach ($allM as $c => $m): $s = $mods[$c] ?? 'nolic'; ?>
          <span class="tl-mod <?= $s ?>" title="<?= e($m['name'] . ': ' . $stateL[$s]) ?>"><?= icon($m['icon'], 13) ?> <?= e($m['name']) ?><small><?= $stateL[$s] ?></small></span>
        <?php endforeach; ?>
      </div>
      <?php if ($cur): ?><div class="muted sm-t"><?= is_array($cur['modules']) ? 'Η άδεια ορίζει ρητά ' . count($cur['modules']) . ' modules.' : 'Η άδεια επιτρέπει όλα τα modules, και όσα προστεθούν στο μέλλον.' ?></div><?php endif; ?>
    </div>
  </section>

  <?php if ($issued): ?>
    <section class="card tl-issued">
      <div class="card-b">
        <div><?= $kb($issued['kind'] ?? null) ?> <b>Η νέα άδεια εγκαταστάθηκε στην εταιρεία.</b></div>
        <ul class="tl-chg"><?php foreach ((array) ($issued['changes'] ?? []) as $c): ?><li><?= e($c) ?></li><?php endforeach; ?></ul>
        <textarea class="input mono key-out" id="tlKey" rows="2" readonly><?= e($issued['key']) ?></textarea>
        <button type="button" class="btn sm" data-copy="#tlKey"><?= icon('copy', 14) ?> Αντιγραφή κλειδιού</button>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($P): $C = $P['cmp']; $down = in_array($C['kind'], ['downgrade', 'change'], true); ?>
    <section class="card tl-prev <?= e($C['kind']) ?>" id="preview">
      <div class="card-h"><?= icon('eye') ?> Τι αλλάζει <?= $kb($C['kind']) ?></div>
      <div class="card-b">
        <?php if ($C['rows']): ?>
        <table class="tbl compact tl-diff"><tbody>
          <?php foreach ($C['rows'] as $r): ?>
            <tr class="<?= $r['dir'] > 0 ? 'up' : 'down' ?>"><td><?= e($r['label']) ?></td><td class="muted"><?= e($r['from']) ?></td><td><?= icon('arrow-r', 13) ?></td><td><b><?= e($r['to']) ?></b></td><td><?= $r['dir'] > 0 ? '▲' : '▼' ?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
        <?php endif; ?>
        <?php if ($C['added'] || $C['removed']): ?>
          <div class="tl-mchg">
            <?php foreach ($C['added'] as $c): ?><span class="tl-mod add">+ <?= e($allM[$c]['name'] ?? $c) ?></span><?php endforeach; ?>
            <?php foreach ($C['removed'] as $c): ?><span class="tl-mod rem">− <?= e($allM[$c]['name'] ?? $c) ?></span><?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if (!$C['rows'] && !$C['added'] && !$C['removed']): ?><div class="muted">Καμία αλλαγή· θα βγει νέο κλειδί με τα ίδια στοιχεία.</div><?php endif; ?>
        <?php foreach ($P['warnings'] as $w): ?><div class="note warn"><?= icon('alert', 15) ?> <?= e($w) ?></div><?php endforeach; ?>
        <form method="post" action="/tenants/<?= $id ?>/license" class="tl-confirm">
          <?= csrf_field() ?><input type="hidden" name="step" value="issue">
          <?php foreach (['users', 'terminals', 'named', 'expires', 'note', 'modules_limit', 'restore'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= $v($k) ?>"><?php endforeach; ?>
          <?php foreach ((array) ($vals['modules'] ?? []) as $c): ?><input type="hidden" name="modules[]" value="<?= e((string) $c) ?>"><?php endforeach; ?>
          <a class="btn ghost" href="#form"><?= icon('edit', 15) ?> Διόρθωση</a>
          <button class="btn <?= $down ? 'danger-o' : 'primary' ?>" <?= $unlocked ? '' : 'disabled' ?>><?= icon('key', 15) ?> <?= e($K[$C['kind']][0]) ?>: έκδοση &amp; εγκατάσταση</button>
        </form>
      </div>
    </section>
  <?php endif; ?>

  <div class="tl-grid">
    <section class="card" id="form">
      <div class="card-h"><?= icon('key') ?> <?= $cur ? 'Αλλαγή άδειας' : 'Έκδοση άδειας' ?>
        <div class="grow"></div><?php if ($unlocked): ?><span class="muted sm-t">έκδοση ξεκλείδωτη για <?= (int) $minutes ?>′</span><?php endif; ?></div>
      <?php if (!$unlocked): ?>
        <div class="card-b"><div class="note"><?= icon('lock', 15) ?> <?= $available ? 'Ξεκλειδώστε την έκδοση αδειών στη σελίδα <a href="/license#issuer">Άδεια χρήσης</a>· μετά επιστρέψτε εδώ.' : 'Ενεργοποιήστε πρώτα την έκδοση αδειών στη σελίδα <a href="/license#issuer">Άδεια χρήσης</a>.' ?></div></div>
      <?php else: ?>
      <form method="post" action="/tenants/<?= $id ?>/license" class="card-b settings" autocomplete="off">
        <?= csrf_field() ?>
        <?php if ($restore): ?><div class="note info"><?= icon('undo', 15) ?> Επαναφορά της έκδοσης της <b><?= e(date('d/m/Y H:i', strtotime((string) $restore['at']))) ?></b>· ελέγξτε τα στοιχεία και πατήστε «Τι αλλάζει».<input type="hidden" name="restore" value="<?= (int) $restore['id'] ?>"></div>
        <?php elseif (!empty($vals['restore'])): ?><input type="hidden" name="restore" value="<?= $v('restore') ?>"><?php endif; ?>
        <div class="fgrid">
          <label class="f"><span>Ταυτόχρονοι χρήστες</span><input class="input" type="number" name="users" min="1" max="999" required value="<?= $v('users') ?>"><?php if ($cur): ?><small class="muted">τώρα <?= (int) $cur['users'] ?></small><?php endif; ?></label>
          <label class="f"><span>Τερματικά</span><input class="input" type="number" name="terminals" min="1" max="999" required value="<?= $v('terminals') ?>"><?php if ($cur): ?><small class="muted">τώρα <?= (int) $cur['terminals'] ?></small><?php endif; ?></label>
          <label class="f"><span>Λογαριασμοί (0 = ∞)</span><input class="input" type="number" name="named" min="0" max="9999" value="<?= $v('named') ?>"><?php if ($cur): ?><small class="muted">τώρα <?= (int) $cur['named'] ?: '∞' ?></small><?php endif; ?></label>
          <label class="f"><span>Λήξη (κενό = χωρίς)</span><input class="input" type="date" name="expires" value="<?= $v('expires') ?>" data-tl-exp>
            <small class="lic-pre">
              <?php if ($expD): ?><button type="button" data-v="<?= date('Y-m-d', strtotime(max($expD, date('Y-m-d')) . ' +1 year')) ?>" title="Ανανέωση από την τρέχουσα λήξη">+1 έτος (ανανέωση)</button><?php endif; ?>
              <?php foreach (['' => 'χωρίς', '+1 month' => '1 μήνας', '+1 year' => '1 έτος', '+2 years' => '2 έτη'] as $k => $l): ?><button type="button" data-v="<?= $k === '' ? '' : date('Y-m-d', strtotime($k)) ?>"><?= $l ?></button><?php endforeach; ?></small></label>
        </div>
        <?= partial('security/_lic_modules', ['limit' => !empty($vals['modules_limit']), 'sel' => !empty($vals['modules_limit']) ? (array) ($vals['modules'] ?? []) : null,
            'active' => $cur ? (is_array($cur['modules']) ? $cur['modules'] : 'all') : false]) ?>
        <label class="f"><span>Σημείωση</span><input class="input" name="note" maxlength="150" placeholder="π.χ. τιμολόγιο 123, αναβάθμιση σε Πλήρες" value="<?= $v('note') ?>"></label>
        <div class="muted sm-t">Δεσμεύεται στο Install ID της εταιρείας. Πρώτα βλέπετε τι αλλάζει· η έκδοση γίνεται μόνο αφού επιβεβαιώσετε.</div>
        <div class="save-row"><button class="btn primary"><?= icon('eye', 15) ?> Τι αλλάζει →</button></div>
      </form>
      <?php endif; ?>
    </section>

    <section class="card tl-hist">
      <div class="card-h"><?= icon('clock') ?> Ιστορικό αδειών <span class="badge"><?= count($hist) ?></span></div>
      <div class="card-b">
        <?php if (!$hist): ?><div class="muted">Δεν έχει εκδοθεί άδεια για αυτή την εταιρεία από εδώ.</div><?php endif; ?>
        <ol class="tl-tline">
          <?php foreach ($hist as $i => $h): ?>
            <li class="<?= e((string) ($h['kind'] ?? '')) ?><?= $i === 0 ? ' last' : '' ?>">
              <div class="tl-th"><?= $kb($h['kind']) ?> <b><?= e(date('d/m/Y H:i', strtotime((string) $h['at']))) ?></b><?= $i === 0 ? ' <span class="badge ok">τελευταία</span>' : '' ?><div class="grow"></div>
                <?php if ($i > 0 && $unlocked): ?><a class="btn ghost sm" href="/tenants/<?= $id ?>/license?from=<?= (int) $h['id'] ?>#form" title="Νέα άδεια με αυτά τα στοιχεία"><?= icon('undo', 13) ?> Επαναφορά</a><?php endif; ?>
                <textarea class="sr-key" id="tk<?= $i ?>" readonly><?= e((string) $h['key']) ?></textarea><button type="button" class="btn ghost sm" data-copy="#tk<?= $i ?>" title="Αντιγραφή κλειδιού"><?= icon('copy', 13) ?></button></div>
              <div class="tl-ts"><?= (int) $h['users'] ?> χρήστες · <?= (int) $h['terminals'] ?> τερματικά · <?= (int) $h['named'] ?: '∞' ?> λογαριασμοί · <?= $h['expires'] ? 'λήξη ' . e(date('d/m/Y', strtotime((string) $h['expires']))) : 'χωρίς λήξη' ?>
                · <?= e(LicenseChange::modulesLabel($h['modules'])) ?></div>
              <?php if ($h['changes']): ?><ul class="tl-chg"><?php foreach ($h['changes'] as $c): ?><li><?= e((string) $c) ?></li><?php endforeach; ?></ul><?php endif; ?>
              <small class="muted"><?= e((string) ($h['by'] ?? '')) ?><?= !empty($h['note']) ? ' · ' . e((string) $h['note']) : '' ?></small>
            </li>
          <?php endforeach; ?>
        </ol>
      </div>
    </section>
  </div>
</div>
<script>
document.querySelectorAll('.lic-pre [data-v]').forEach(function (b) { b.addEventListener('click', function () { var i = document.querySelector('[data-tl-exp]'); if (i) { i.value = b.dataset.v; } }); });
</script>
