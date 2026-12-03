<?php $current = $p['site_offer']['current'] ?? $p['price_from'] ?? null;
if ($current): ?>
<span class="retail-price"><strong><?= h(fmt_price(ceil($current))) ?></strong>
<?php if (($p['site_offer']['base'] ?? 0)>ceil($current)): ?><del><?= h(fmt_price($p['site_offer']['base'])) ?></del><?php endif; ?></span>
<?php endif; ?>
