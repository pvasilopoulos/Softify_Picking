<?php
/** Ρυθμίσεις → Μενού: είσοδος στον Menu builder (μέσα στη φόρμα των ρυθμίσεων· μόνο σύνδεσμοι, όχι πεδία). */
use Modules\Menus\Store;

$menus = Store::all();
$a = Store::assignments();
$nAssign = ($a['tenant'] ? 1 : 0) + count($a['role']) + count($a['user']);
$tenantMenu = $a['tenant'] ? (Store::find($a['tenant'])['name'] ?? null) : null;
?>
<h2>Μενού</h2>
<p class="lead">Δικά σας μενού με drag &amp; drop: ομάδες, υπο-ομάδες, σύνδεσμοι και footer. Κάθε μενού ανατίθεται σε όλη την εταιρεία, σε ρόλους ή σε χρήστες.</p>
<div class="oe-set-links">
  <a class="oe-set-link" href="/m/menus"><span class="oe-set-ic"><?= icon('menu', 18) ?></span><span><b>Menu builder</b><small class="muted"><?= count($menus) ?> μενού · <?= $tenantMenu !== null ? 'εταιρεία: «' . e($tenantMenu) . '»' : 'εταιρεία: μενού εφαρμογής' ?></small></span><?= icon('chevron', 16) ?></a>
  <a class="oe-set-link" href="/m/menus#assign"><span class="oe-set-ic"><?= icon('users', 18) ?></span><span><b>Αναθέσεις</b><small class="muted"><?= $nAssign ? $nAssign . ' αναθέσεις σε εταιρεία, ρόλους, χρήστες' : 'Καμία: όλοι βλέπουν το μενού της εφαρμογής' ?></small></span><?= icon('chevron', 16) ?></a>
</div>
