<?php if (!empty($p['site_offer'])): ?><span class="mp-price-line"><small>Цена сайта</small><?php if ($p['site_offer']['discount'] > 0): ?> <del><?= h(fmt_price($p['site_offer']['base'])) ?></del><?php endif; ?> <strong><?= h(fmt_price($p['site_offer']['current'])) ?></strong></span><?php elseif (!empty($p['manual_price'])): ?><span class="mp-price-line"><small>Цена сайта</small> <strong><?= h(fmt_price($p['price_from'])) ?></strong></span><?php endif; ?>
<?php foreach ($p['mp_prices'] as $code => $pair): ?>
<span class="mp-price-line"><small><?= h(marketplaces_all()[$code]['name'] ?? $code) ?><?= $pair['kind'] === 'seller' ? ' · цена продавца' : ($pair['kind'] === 'manual' ? ' · указана магазином' : '') ?></small>
<?php if ($pair['old']): ?><del><?= h(fmt_price($pair['old'])) ?></del><?php endif; ?> <strong><?= h(fmt_price($pair['current'])) ?></strong></span>
<?php endforeach; ?>
