<?php
if (!defined('AVTOM')) exit;
$discount = $discounts[$p['id']] ?? $defaultDiscount;
$manualPrices = $manualMarketPrices[$p['id']] ?? [];
$source = mp_offer_source($discount, !empty($rowSettings['manual_price.'.$p['id']]));
$inputs = mp_calculation_inputs($snapshots, $plinks[$p['id']], $manualPrices, $discount);
$siteOffer = mp_calculate_offer($inputs, $source, $discount);
$links = product_links($plinks[$p['id']]);
?>
<form method="post" action="<?= h($editHref) ?>" class="row-catalog-edit" data-product-editor
      aria-label="Изменить товар <?= h($p['sku']) ?>" data-price-inputs="<?= h(json_encode($inputs, JSON_UNESCAPED_UNICODE)) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
  <input type="hidden" name="row_save" value="1">
  <input type="hidden" name="stamp" value="<?= h($p['updated_at']) ?>">
  <input type="hidden" name="market_settings" value="1">
  <input type="hidden" name="avito_url_stamp" value="<?= hash('sha256',mp_clean($links['avito']??'')) ?>">
  <div class="row-details">
    <label class="row-field-name">Название<input name="product_name" required maxlength="250" value="<?= h($p['name']) ?>"></label>
    <label class="row-field-code">Артикул<input name="sku" required maxlength="120" value="<?= h($p['sku']) ?>"></label>
    <label class="row-field-category">Категория<select name="category_id" data-product-category><option value="<?= (int)$p['category_id'] ?>" selected><?= h($cats[$p['category_id']]['name'] ?? 'Без категории') ?></option></select></label>
    <label class="row-field-stock">Наличие<input name="quantity" placeholder="Кол-во" title="Число, «много» или «мало»" value="<?= h($rowSettings['row_stock.'.$p['id']] ?? '') ?>"></label>
    <label class="row-field-score">Рейтинг<span class="a-field-icon"><?= a_icon('rating-star') ?><input name="rating_override" inputmode="decimal" maxlength="4" value="<?= h($p['rating_override'] ?? '') ?>" placeholder="<?= h(product_rating_label(null)) ?>" aria-label="Рейтинг товара" title="Оставьте пустым для автоматической оценки"></span></label>
    <label class="row-field-source">Источник цены<select name="price_source">
      <?php foreach (mp_price_sources() as $code => $name): ?>
        <option value="<?= h($code) ?>"<?= $source === $code ? ' selected' : '' ?>><?= h($name) ?></option>
      <?php endforeach; ?>
    </select></label>
    <label class="row-field-price">Вручную, ₽<input name="price" inputmode="decimal" value="<?= h($p['price_from'] ?? '') ?>" placeholder="Цена" title="При вводе источник переключится на ручную цену"></label>
    <div class="discount-step">
      <label>Скидка, %<input type="number" step="any" min="0" max="99" required name="discount" data-percent-step value="<?= h($discount['percent'] ?? 0) ?>"></label>
      <div class="discount-step-buttons">
        <button type="button" data-discount-step="-1" aria-label="Уменьшить скидку на один процент"><?= a_icon('minus') ?></button>
        <button type="button" data-discount-step="1" aria-label="Увеличить скидку на один процент"><?= a_icon('plus') ?></button>
      </div>
    </div>
  </div>
  <div class="row-offers">
    <div class="row-offer-labels" aria-hidden="true"><span title="Галочки выбирают цены для расчёта медианы. Статус объявления показан отдельно.">В расчёте цены</span><span>Ссылка</span><span>Цена, ₽</span><span>Источник</span></div>
    <?php foreach ($rowMarkets as $code=>$market): $name=$market['label']; ?>
      <div class="row-offer" data-market-cell="<?= h($code) ?>">
        <label class="row-offer-switch" title="Учитывать цену <?= h($name) ?> в медиане. Статус объявления показан отдельно.">
          <input type="checkbox" name="markets[]" value="<?= h($code) ?>" aria-label="Учитывать <?= h($name) ?> в медиане"<?= in_array($code, $inputs['eligible'], true) ? ' checked' : '' ?>>
          <?php if ($market['logo']): ?><img src="<?= h($market['logo']) ?>" width="26" height="26" loading="lazy" alt=""><?php endif; ?>
          <span><?= h(mp_short($code,$name)) ?></span>
        </label>
        <input type="url" name="links[<?= h($code) ?>]" aria-label="Ссылка на товар в <?= h($name) ?>" value="<?= h($links[$code] ?? '') ?>" placeholder="https://…" title="Страница товара на <?= h($market['domain'] ?: $name) ?>">
        <input name="manual_market[<?= h($code) ?>]" aria-label="Цена покупателя в <?= h($name) ?>, ₽" inputmode="decimal" value="<?= h($manualPrices[$code]['current'] ?? '') ?>" placeholder="<?= h($inputs[$code] !== null ? fmt_price($inputs[$code]) : 'Нет цены') ?>">
        <small data-market-basis<?= $inputs[$code] === null ? ' hidden' : '' ?>><?= h($inputs['basis'][$code]) ?></small>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="row-totals">
    <small data-price-stats><?= h(mp_offer_stats($siteOffer)) ?></small>
    <label>До скидки <output data-base-price <?= ($siteOffer['discount'] ?? 0) > 0 ? 'class="price-before"' : '' ?>><?= $siteOffer ? h(fmt_price($siteOffer['base'])) : '—' ?></output></label>
    <label>Итого <output data-price-preview data-row-total><?= $siteOffer ? h(fmt_price($siteOffer['current'])) : 'По запросу' ?></output></label>
    <button type="submit" class="a-btn a-btn-primary" data-row-save>Сохранить товар</button>
  </div>
</form>
