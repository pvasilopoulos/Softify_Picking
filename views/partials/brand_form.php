<?php
/** @var array $bv  τιμές από Brand::values()  @var string|null $logoSrc  @var string $soft1Sub */
$uid = 'b' . substr(md5((string) ($logoSrc ?? '') . random_int(0, PHP_INT_MAX)), 0, 6);
?>
<div class="brand-form">
  <div class="brand-prev" data-brand-prev style="--bp:<?= e($bv['color']) ?>">
    <span class="bp-mark"><?php if ($logoSrc): ?><img src="<?= e($logoSrc) ?>" alt=""><?php else: ?><?= icon('box', 18) ?><?php endif; ?></span>
    <span><b data-bp-name><?= e($bv['name'] ?: \App\Core\Brand::DEFAULT_NAME) ?></b><small data-bp-sub><?= e($bv['subtitle'] ?: $soft1Sub) ?></small></span>
  </div>
  <div class="fgrid">
    <label class="f"><span>Όνομα εφαρμογής</span><input class="input" name="brand_name" maxlength="40" placeholder="<?= e(\App\Core\Brand::DEFAULT_NAME) ?>" value="<?= e($bv['name']) ?>" data-bp="name"></label>
    <label class="f"><span>Υπότιτλος (πλαϊνή μπάρα)</span><input class="input" name="brand_subtitle" maxlength="60" placeholder="<?= e($soft1Sub) ?>" value="<?= e($bv['subtitle']) ?>" data-bp="sub"></label>
    <label class="f"><span>Τίτλος καρτέλας browser</span><input class="input" name="brand_title" maxlength="60" placeholder="ίδιος με το όνομα" value="<?= e($bv['title']) ?>"></label>
    <label class="f"><span>Σύνθημα στη σελίδα σύνδεσης</span><input class="input" name="brand_tagline" maxlength="80" placeholder="Διεκπεραίωση παραγγελιών" value="<?= e($bv['tagline']) ?>"></label>
    <label class="f"><span>Κύριο χρώμα</span><span class="color-in"><input type="color" value="<?= e($bv['color']) ?>" data-color-pick="<?= $uid ?>"><input class="input mono" name="brand_color" id="<?= $uid ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}" value="<?= e($bv['color']) ?>"></span></label>
    <label class="f"><span>Λογότυπο (PNG, JPG, WEBP, SVG · έως 1 MB)</span><input class="input" type="file" name="brand_logo" accept="image/png,image/jpeg,image/webp,image/svg+xml,image/gif"></label>
    <?php if ($logoSrc): ?><label class="f toggle"><input type="checkbox" name="brand_logo_remove" value="1"><span><b>Αφαίρεση λογοτύπου</b><small>Επιστροφή στο προεπιλεγμένο εικονίδιο.</small></span></label><?php endif; ?>
  </div>
</div>
