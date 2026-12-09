<?php if (!defined('AVTOM')) exit; ?>
<div class="inline-product-fields">
        <?php $discount=$discounts[$p['id']] ?? $defaultDiscount;
        $manualPrices=$manualMarketPrices[$p['id']] ?? [];
        $fixed=!empty($rowSettings['manual_price.'.$p['id']]);
        $displayPrice=$p['price_from'];
        $source = mp_offer_source($discount, $fixed);
        $inputs = mp_calculation_inputs($snapshots, $plinks[$p['id']], $manualPrices, $discount);
        $siteOffer = mp_calculate_offer($inputs, $source, $discount); ?>
        <?php $manualForm='manual-price-'.(int)$p['id']; ?>
        <form hidden id="<?= h($manualForm) ?>" method="post" action="<?= h($editHref) ?>" data-product-editor><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="stamp" value="<?= h($p['updated_at']) ?>"><input type="hidden" name="sku" value="<?= h($p['sku']) ?>"></form>
        <div class="row-pricing">
          <form method="post" action="<?= h($editHref) ?>" data-product-editor class="median-row" data-price-inputs="<?= h(json_encode($inputs)) ?>">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="row_save" value="1"><input type="hidden" name="stamp" value="<?= h($p['updated_at']) ?>">
<div class="row-core-fields">
            <h2 class="row-editor-title">Товар</h2>
            <label class="row-title-field">Название<input name="product_name" required maxlength="250" value="<?= h($p['name']) ?>"></label>
            <label class="row-category-field">Категория<select name="category_id" data-product-category><option value="<?= (int)$p['category_id'] ?>" selected><?= h($cats[$p['category_id']]['name'] ?? 'Без категории') ?></option></select></label>
            <label class="row-sku-field">Артикул<input name="sku" required value="<?= h($p['sku']) ?>"></label>
            <label>Наличие<input name="quantity" placeholder="Кол-во или статус" value="<?= h($rowSettings['row_stock.'.$p['id']] ?? '') ?>"></label>
            <label>Рейтинг<span class="a-field-icon"><?= a_icon('rating-star') ?><input name="rating_override" inputmode="decimal" maxlength="4" value="<?= h($p['rating_override'] ?? '') ?>" placeholder="<?= h(product_rating_label(null)) ?>" aria-label="Рейтинг товара" title="Пустое поле возвращает 5.0"></span></label>
            <fieldset class="row-market-links">
              <legend>Ссылки на маркетплейсы</legend>
              <?php foreach (array_intersect_key(marketplaces_all(), mp_price_markets()) as $code=>$market): ?>
                <label><?= h($market['name']) ?><input type="url" name="links[<?= h($code) ?>]" value="<?= h(product_links($plinks[$p['id']])[$code] ?? '') ?>" placeholder="https://<?= h(list_split($market['domains'] ?? '')[0] ?? '') ?>/…"></label>
              <?php endforeach; ?>
            </fieldset>

</div>
<div class="row-sale-fields">
            <h2 class="row-editor-title">Цена и скидка</h2>
            <input type="hidden" name="market_settings" value="1">
            <div class="market-grid">
              <?php foreach (mp_price_markets() as $code=>$name): $market = marketplaces_all()[$code] ?? ['code'=>$code]; $logo = mp_logo($market); ?>
              <div class="market-cell<?= $inputs[$code] !== null ? ' has-price' : '' ?>" data-market-cell="<?= h($code) ?>">
                <label class="market-switch">
                  <input type="checkbox" name="markets[]" value="<?= h($code) ?>" <?= in_array($code, $inputs['eligible'], true) ? 'checked' : '' ?>>
                  <?php if ($logo): ?><img src="<?= h($logo) ?>" width="28" height="28" loading="lazy" alt="<?= h($name) ?>" title="<?= h($name) ?>"><?php else: ?><?= h($name) ?><?php endif; ?>
                  <span class="a-sr">Учесть <?= h($name) ?> в медиане</span>
                </label>
                <label><span class="a-sr">Цена покупателя <?= h($name) ?></span>
                  <input name="manual_market[<?= h($code) ?>]" inputmode="decimal" value="<?= h($manualPrices[$code]['current'] ?? '') ?>" placeholder="<?= h($inputs[$code] !== null ? fmt_price($inputs[$code]) : 'Нет цены') ?>">
                </label>
                <small data-market-basis><?= h($inputs['basis'][$code]) ?></small>
              </div>
              <?php endforeach; ?>
            </div>
            <small class="market-hint">В поле можно указать подтверждённую цену покупателя. Автоматический источник указан под ценой, скидка сайта применяется дополнительно.</small>
            <label class="row-source-field">Источник цены<select name="price_source">
              <?php foreach (mp_price_sources() as $code => $label): ?>
                <option value="<?= h($code) ?>"<?= $source === $code ? ' selected' : '' ?>><?= h($label) ?></option>
              <?php endforeach; ?>
            </select></label>
            <label>До скидки<output data-base-price <?= ($siteOffer['discount'] ?? 0) > 0 ? 'class="price-before"' : '' ?>><?= $siteOffer ? h(fmt_price($siteOffer['base'])) : '—' ?></output></label>
            <div class="discount-step"><label>Скидка, %<input type="number" step="any" min="0" max="99" required name="discount" data-percent-step value="<?= h($discount['percent'] ?? 0) ?>"></label><div class="discount-step-buttons">  <button type="button" data-discount-step="-1" aria-label="Уменьшить скидку на один процент">−</button><button type="button" data-discount-step="1" aria-label="Увеличить скидку на один процент">+</button></div></div>
            <label>Итого<output data-price-preview data-row-total><?= $siteOffer ? h(fmt_price($siteOffer['current'])) : 'По запросу' ?></output></label>
            <div class="row-manual-price">
              <label>Цена вручную, ₽<input name="price" form="<?= h($manualForm) ?>" inputmode="decimal" value="<?= h($displayPrice) ?>"></label>
              <button form="<?= h($manualForm) ?>" class="a-btn a-btn-tone a-tone-sky">Сохранить цену</button>
            </div>
            <button type="submit" class="a-btn a-btn-tone a-tone-mint" title="Применить изменения на сайте">Сохранить товар</button>
</div>
          </form>
          <small class="row-price-stats" data-price-stats><?= h(mp_offer_stats($siteOffer)) ?></small>
        </div>
</div>
