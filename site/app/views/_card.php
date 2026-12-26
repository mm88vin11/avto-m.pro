<?php
/**
 * Карточка товара в выдаче. $p — товар, $view — grid|list, $eager — первая строка без ленивой загрузки.
 * Порядок полей общий для всех плиток в ряду (см. .pc-body в стилях витрины).
 */
$view = $view ?? 'grid';
$b = product_brand($p);
$ph = product_photo($p);
$url = product_url($p);
$match = $p['match'] ?? null;
if (!empty($listReturn)) $url.='?'.http_build_query(['from'=>$listReturn]);
// совместимость коротко: первая модель с годами и сколько ещё моделей
$models = []; foreach ($p['compat'] as $c) $models[$c['make_name'] . ' ' . $c['model_name']] ??= years_label($c['year_from'], $c['year_to']);
$fit = $models ? array_key_first($models) . ($models[array_key_first($models)] ? ' · ' . $models[array_key_first($models)] : '') . (count($models) > 1 ? " и\u{00A0}ещё\u{00A0}" . (count($models) - 1) : '') : 'Совместимость уточняйте';
// марка уже видна на фото, поэтому в названии карточки её не повторяем — название короче и помещается целиком
$title = $previewName = product_preview_name($p['name']);
if (!empty($b['name'])) {
  $withoutBrand = preg_replace('~(?<![\p{L}\d-])' . preg_quote($b['name'], '~') . '(?![\p{L}\d-])~iu', '', $title);
  $title = trim(preg_replace('~\s{2,}~u', ' ', $withoutBrand)) ?: $title;
}
$badge = $p['badge'] ? mb_strtolower($p['badge']) : '';
$bc = $badge === '' ? '' : (str_contains($badge, 'нов') ? ' b-new' : (str_contains($badge, 'акци') ? ' b-sale' : (str_contains($badge, 'хит') ? ' b-hit' : '')));
?>
<article class="pc<?= $view === 'list' ? ' pc-row' : '' ?><?= !empty($more) ? ' is-more' : '' ?>" <?= !empty($listReturn) ? 'id="catalog-item-'.(int)$p['id'].'" ' : '' ?>data-product="<?= (int)$p['id'] ?>">
  <a class="pc-img" href="<?= h($url) ?>" tabindex="-1" aria-hidden="true">
    <?php if ($ph): ?>
    <?= picture($ph, $previewName, $view === 'list' ? '200px' : '(max-width: 599px) 46vw, (max-width: 1099px) 30vw, 240px', !empty($eager)) ?>
    <?php else: ?><img class="category-preview-photo" src="<?= h(category_illustration($p)) ?>" alt="" width="512" height="512" loading="lazy"><?php endif; ?>
    <?php if ($p['badge']): ?><span class="pc-badge<?= $bc ?>"><?= h($p['badge']) ?></span><?php endif; ?>
    <?php if (!$ph || $b): ?>
      <span class="pc-img-labels">
        <?php if (!$ph): ?><span class="category-preview-caption">Иллюстрация категории</span><?php endif; ?>
        <?php if ($b): ?><span class="pc-brand"><?= h($b['name']) ?></span><?php endif; ?>
      </span>
    <?php endif; ?>
  </a>
  <button class="pc-cmp" type="button" data-compare="<?= (int)$p['id'] ?>" aria-pressed="false" aria-label="Добавить к сравнению"><?= icon('compare') ?></button>
  <div class="pc-body">
    <div class="pc-mp-prices"><?php include __DIR__.'/_mp_prices.php'; ?></div>
    <h3 class="pc-title"><a href="<?= h($url) ?>" aria-label="<?= h($previewName) ?>" title="<?= h($previewName) ?>"><span class="pc-title-text"><?= h($title) ?></span></a></h3>
    <?php partial('mp_rating', ['p'=>$p,'ratingLink'=>$url.'#reviews']); ?>
    <p class="pc-meta"><span><span class="pc-sku-label">Арт.&nbsp;</span><?= h($p['sku']) ?></span><button class="copy pc-copy" type="button" data-copy="<?= h($p['sku']) ?>" aria-label="Скопировать артикул <?= h($p['sku']) ?>"><?= icon('copy') ?></button></p>
    <?php if ($match === 'yes'): ?><p class="pc-fit ok"><?= icon('check-circle') ?><span>Подходит к вашей машине</span></p>
    <?php elseif ($match === 'check'): ?><p class="pc-fit warn"><?= icon('alert') ?><span>Уточните кузов</span></p>
    <?php else: ?><p class="pc-fit"><?= icon('car') ?><span title="<?= h($fit) ?>"><?= h($fit) ?></span></p><?php endif; ?>
    <div class="pc-btns">
      <?php if (has_mp($p)): ?>
        <?= mp_buttons($p, '', true) ?>
      <?php else: ?>
        <button class="btn btn-line" type="button" data-lead="availability" data-product-id="<?= (int)$p['id'] ?>" data-title="Задать вопрос">Задать вопрос</button>
      <?php endif; ?>
    </div>
    <button class="pc-cart" type="button" data-cart="<?= (int)$p['id'] ?>" aria-pressed="false"><?= icon('plus') ?><span>В корзину</span></button>
  </div>
</article>
