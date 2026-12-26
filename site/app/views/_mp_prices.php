<?php $p=shop_sale_view($p); $current = $p['site_offer']['current'] ?? $p['price_from'] ?? null;
if ($current): ?>
<span class="retail-price"><strong><?= h(shop_sale_price($p,$current)) ?></strong>
<?php if (($p['site_offer']['base'] ?? 0)>$current): ?><del><?= h(fmt_price($p['site_offer']['base'])) ?></del><small class="price-saving">−<?= h(fmt_num($p['site_offer']['discount'])) ?>%</small><?php endif; ?></span>
<?php else: ?>
<span class="retail-price retail-price-request"><strong>Цена по запросу</strong></span>
<?php endif; ?>
