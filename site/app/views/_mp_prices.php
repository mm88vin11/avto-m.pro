<?php if (!empty($p['manual_price'])): ?><span class="mp-price-line">Цена сайта <strong><?= h(fmt_price($p['price_from'])) ?></strong></span><?php endif; ?>
<?php foreach ($p['mp_prices'] as $code => $pair): ?>
<span class="mp-price-line"><small><?= $code === 'wb' ? 'WB' : 'Ozon' ?><?= $pair['kind'] === 'seller' ? ' · цена продавца' : '' ?></small>
<?php if ($pair['old']): ?><del><?= h(fmt_price($pair['old'])) ?></del><?php endif; ?> <strong><?= h(fmt_price($pair['current'])) ?></strong></span>
<?php endforeach; ?>
