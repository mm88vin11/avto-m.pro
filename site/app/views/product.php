<?php
/** @var array $p */
$b = product_brand($p);
$cat = product_category($p);
$ph0 = product_photo($p);
$url = product_url($p);
if (!preview_mode()) { try { q('UPDATE products SET views = views + 1 WHERE id = ?', [$p['id']]); } catch (Throwable $e) {} }

$title = $p['seo_title'] ?: $p['name'] . ' — артикул ' . $p['sku'] . ' | AVTO-M';
$desc = $p['seo_desc'] ?: md_plain($p['name'] . '. ' . ($p['short'] ?: '') . ' Совместимость: ' . compat_short($p, 4) . '.', 165);
meta('title', $title);
meta('desc', $desc);
meta('canonical', $url);
meta('og_type', 'product');
meta('og_title', $p['name']);
if ($ph0) meta('og_image', site_url(img_og($ph0)));
meta('body_class', 'page-product');

$attrs = []; $buyAttrs = [];
foreach (attributes_all() as $a) if (isset($p['attrs'][$a['code']])) {
  $attrs[] = [attr_name($a), attr_value($a, $p['attrs'][$a['code']])];
  if (!empty($a['in_buy'])) $buyAttrs[] = [attr_name($a), attr_value($a, $p['attrs'][$a['code']])];
}
$oems = list_split($p['oem']);
$analogs = list_split($p['analogs'] ?? '');
$showBodies = (bool)array_filter($p['compat'], fn($c) => $c['bodies']);
$showEngines = (bool)array_filter($p['compat'], fn($c) => $c['engines']);
$byMake = [];
foreach ($p['compat'] as $c) $byMake[$c['make_name']][] = $c;
// применимость коротко: модели без повторов, с годами
$fits = [];
foreach ($p['compat'] as $c) { $k = $c['make_name'] . ' ' . $c['model_name']; $fits[$k] ??= ['/avto/' . $c['make'] . '/' . $c['model'], years_label($c['year_from'], $c['year_to'])]; }
$hasMp = has_mp($p);
$stockCls = ['in' => 'ok', 'order' => 'warn'][$p['stock']] ?? 'muted';
$deliveryUrl = site('delivery_url') ?: '/how-to-buy#dostavka';
$certUrl = trim((string)($p['cert_url'] ?? ''));
/** Список номеров: первые $n видны, остальные — под «Показать все» (раскрывается без скрипта) */
$chips = function ($list, $n = 3) {
  $btn = fn($o) => '<li><button type="button" class="oem" data-copy="' . h($o) . '" title="Скопировать">' . h($o) . icon('copy') . '</button></li>';
  $out = '<ul class="oems">' . implode('', array_map($btn, array_slice($list, 0, $n))) . '</ul>';
  if (count($list) > $n) $out .= '<details class="more-list"><summary><span class="ml-open">Показать все · ещё ' . (count($list) - $n) . '</span><span class="ml-close">Свернуть</span></summary><ul class="oems">' . implode('', array_map($btn, array_slice($list, $n))) . '</ul></details>';
  return $out;
};

$ld = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $p['name'], 'sku' => $p['sku'], 'mpn' => $p['sku'],
  'description' => md_plain($p['description'] ?: $p['short'], 500), 'url' => site_url($url), 'category' => $cat['name'] ?? ''];
if ($b) $ld['brand'] = ['@type' => 'Brand', 'name' => $b['name']];
if ($p['photos']) $ld['image'] = array_map(fn($x) => site_url(img_og($x)), $p['photos']);
foreach ($attrs as [$n, $v]) $ld['additionalProperty'][] = ['@type' => 'PropertyValue', 'name' => $n, 'value' => $v];
if ($p['price_from']) $ld['offers'] = ['@type' => 'Offer', 'priceCurrency' => 'RUB', 'price' => (int)$p['price_from'], 'availability' => $p['stock'] === 'in' ? 'https://schema.org/InStock' : 'https://schema.org/PreOrder', 'url' => site_url($url)];
jsonld($ld);
?>
<div class="wrap">
  <?= breadcrumbs(array_filter([['Каталог', '/catalog'], $cat ? [$cat['name'], '/catalog/' . $cat['slug']] : null, [$p['name'], null]])) ?>
  <div class="pp" data-pp="<?= (int)$p['id'] ?>" data-name="<?= h($p['name']) ?>" data-sku="<?= h($p['sku']) ?>" data-img="<?= $ph0 ? h(img_url($ph0, 400)) : '' ?>">
    <div class="pp-head">
      <h1><?= h($p['name']) ?></h1>
      <p class="pp-sub">
        <?php if ($b): ?><a href="/brand/<?= h($b['slug']) ?>"><?= h($b['name']) ?></a><span>·</span><?php endif; ?>
        Артикул <b><?= h($p['sku']) ?></b>
        <button class="copy" type="button" data-copy="<?= h($p['sku']) ?>" aria-label="Скопировать артикул"><?= icon('copy') ?></button>
      </p>
    </div>

    <div class="pp-gallery panel" data-gallery>
      <div class="gal-main">
        <?php if ($p['photos']): foreach ($p['photos'] as $i => $ph): ?>
          <button class="gal-slide<?= $i ? '' : ' is-on' ?>" type="button" data-zoom="<?= $i ?>" aria-label="Увеличить фото <?= $i + 1 ?>" <?= $i ? 'hidden' : '' ?>>
            <?= picture($ph, $ph['alt'] ?: $p['name'], '(max-width: 900px) 100vw, 560px', $i === 0) ?>
          </button>
        <?php endforeach; else: ?>
          <?= picture(null, $p['name']) ?>
        <?php endif; ?>
        <?php if ($p['badge']): ?><span class="tag tag-accent"><?= h($p['badge']) ?></span><?php endif; ?>
        <?php if (count($p['photos']) > 1): ?>
          <button class="gal-nav prev" type="button" data-gal="-1" aria-label="Предыдущее фото"><?= icon('arrow-left') ?></button>
          <button class="gal-nav next" type="button" data-gal="1" aria-label="Следующее фото"><?= icon('arrow') ?></button>
          <span class="gal-count" aria-hidden="true"><b>1</b> / <?= count($p['photos']) ?></span>
        <?php endif; ?>
      </div>
      <?php if (count($p['photos']) > 1): ?>
      <div class="gal-thumbs" role="tablist" aria-label="Фото товара">
        <?php foreach ($p['photos'] as $i => $ph): ?>
          <button class="gal-thumb<?= $i ? '' : ' is-on' ?>" type="button" role="tab" aria-selected="<?= $i ? 'false' : 'true' ?>" data-thumb="<?= $i ?>" aria-label="Фото <?= $i + 1 ?>"><img src="<?= h(img_url($ph, 400)) ?>" alt="" width="80" height="107" loading="lazy"></button>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <aside class="pp-buy panel" aria-label="Покупка">
      <div class="buy-price">
        <span class="buy-l">Стоимость</span>
        <?php if ($p['price_from']): ?><b class="buy-sum"><?= h(fmt_price($p['price_from'])) ?></b>
        <?php else: ?><b class="buy-sum buy-sum-ask">по запросу</b><?php endif; ?>
      </div>

      <?php if ($hasMp): ?>
      <div class="buy-mp">
        <p class="buy-h">Купить на маркетплейсе</p>
        <div class="mp-grid"><?= mp_buttons($p, 'btn-lg') ?></div>
        <p class="buy-note"><?= icon('info') ?>Откроется карточка этой детали. Оплата и доставка — по правилам площадки.</p>
      </div>
      <?php endif; ?>

      <ul class="buy-facts">
        <?php if (!isset($p['delivery']) || $p['delivery']): ?>
        <li><span class="bf-ic"><?= icon('truck') ?></span><span><b>Доставка по России</b><a href="<?= h($deliveryUrl) ?>">Условия доставки<?= icon('chevron-r') ?></a></span></li>
        <?php endif; ?>
        <li class="bf-<?= $stockCls ?>"><span class="bf-ic"><?= icon($p['stock'] === 'in' ? 'check-circle' : 'clock') ?></span><span><b><?= h(stock_label($p['stock'])) ?></b><small><?= $p['stock'] === 'in' ? 'Отправим или отложим для самовывоза' : 'Уточним наличие и срок за пару минут' ?></small></span></li>
      </ul>

      <div class="buy-btns">
        <button class="btn <?= $hasMp ? 'btn-soft' : 'btn-primary' ?> btn-lg" type="button" data-lead="availability" data-product-id="<?= (int)$p['id'] ?>" data-title="Задать вопрос"><?= icon('chat') ?>Задать вопрос</button>
        <div class="buy-row">
          <button class="btn btn-soft" type="button" data-cart="<?= (int)$p['id'] ?>" aria-pressed="false"><?= icon('plus') ?><span>В корзину</span></button>
          <button class="btn btn-soft" type="button" data-compare="<?= (int)$p['id'] ?>" aria-pressed="false"><?= icon('compare') ?><span>Сравнить</span></button>
        </div>
      </div>

      <?php if ($buyAttrs || $p['kit']): ?>
      <dl class="specs specs-buy">
        <?php foreach ($buyAttrs as [$n, $v]): ?><div><dt><?= h($n) ?></dt><dd><?= h($v) ?></dd></div><?php endforeach; ?>
        <?php if ($p['kit']): ?><div><dt>В комплекте</dt><dd><?= h($p['kit']) ?></dd></div><?php endif; ?>
      </dl>
      <?php endif; ?>
    </aside>

    <div class="pp-info">
      <?php if ($p['short']): ?><p class="pp-short"><?= h($p['short']) ?></p><?php endif; ?>

      <section class="panel pp-sec" aria-labelledby="sec-specs">
        <h2 id="sec-specs">Характеристики</h2>
        <dl class="specs specs-full">
          <div><dt>Артикул</dt><dd><?= h($p['sku']) ?></dd></div>
          <?php if ($b): $facts = json_decode($b['facts'] ?: '[]', true); ?>
          <div class="spec-brand"><dt>Производитель</dt><dd>
            <details class="brand-pop">
              <summary><?= h($b['name']) ?><?= icon('chevron') ?></summary>
              <div class="brand-pop-box">
                <?php if ($facts): ?><div class="brand-facts brand-facts-row"><?php foreach ($facts as [$k, $v]): ?><span><small><?= h($k) ?></small><b><?= h($v) ?></b></span><?php endforeach; ?></div><?php endif; ?>
                <div class="prose prose-sm"><?= md(implode("\n\n", array_slice(preg_split('~\n{2,}~', trim((string)$b['description'])), 0, 2))) ?></div>
                <a class="link-arrow" href="/brand/<?= h($b['slug']) ?>">Все товары <?= h($b['name']) ?><?= icon('arrow') ?></a>
              </div>
            </details>
          </dd></div>
          <?php endif; ?>
          <?php if ($cat): ?><div><dt>Категория</dt><dd><a href="/catalog/<?= h($cat['slug']) ?>"><?= h($cat['name']) ?></a></dd></div><?php endif; ?>
          <?php if ($fits): $fk = array_keys($fits); ?>
          <div class="spec-fit"><dt>Применимость</dt><dd>
            <?php $fitLink = fn($k) => '<a href="' . h($fits[$k][0]) . '">' . h($k) . '</a>' . ($fits[$k][1] ? ' <small>' . h($fits[$k][1]) . '</small>' : ''); ?>
            <span class="fit-list"><?= implode('<br>', array_map($fitLink, array_slice($fk, 0, 3))) ?></span>
            <?php if (count($fk) > 3): ?><details class="more-list more-inline"><summary><span class="ml-open">ещё <?= count($fk) - 3 ?></span><span class="ml-close">свернуть</span></summary><span class="fit-list"><?= implode('<br>', array_map($fitLink, array_slice($fk, 3))) ?></span></details><?php endif; ?>
          </dd></div>
          <?php endif; ?>
          <?php foreach ($attrs as [$n, $v]): ?><div><dt><?= h($n) ?></dt><dd><?= h($v) ?></dd></div><?php endforeach; ?>
          <?php if ($p['kit']): ?><div><dt>В комплекте</dt><dd><?= h($p['kit']) ?></dd></div><?php endif; ?>
          <?php if (!empty($p['cert_no'])): ?><div><dt>Сертификат</dt><dd class="nowrap-code"><?php if ($certUrl): ?><a href="<?= h($certUrl) ?>" target="_blank" rel="noopener" title="Открыть в реестре Росаккредитации"><?= h($p['cert_no']) ?><?= icon('external') ?></a><?php else: ?><?= h($p['cert_no']) ?><?php endif; ?></dd></div><?php endif; ?>
        </dl>
        <?php if ($oems): ?><h3 class="oem-h">Оригинальные номера</h3><?= $chips($oems) ?><?php endif; ?>
        <?php if ($analogs): ?><h3 class="oem-h">Номер производителя и аналоги</h3><?= $chips($analogs) ?><?php endif; ?>
      </section>

      <section class="panel pp-sec" aria-labelledby="sec-compat">
        <h2 id="sec-compat">Совместимость</h2>
        <div class="fitbox" data-fitbox>
          <div class="fitbox-state" data-fit-state>
            <span class="fitbox-ic"><?= icon('car') ?></span>
            <div><b>Подойдёт ли к вашей машине?</b><small>Выберите автомобиль — проверим по данным производителя</small></div>
          </div>
          <button class="btn btn-soft" type="button" data-fit-open><?= icon('car') ?>Проверить мой автомобиль</button>
          <div class="fitbox-form" data-fit-form hidden>
            <?php partial('picker', ['id' => 'pf', 'embedded' => true]); ?>
            <button class="btn btn-primary btn-block" type="button" data-fit-check>Проверить</button>
          </div>
        </div>
        <script type="application/json" data-fit-compat><?= json_encode(array_map(fn($c) => ['mk' => $c['make'], 'md' => $c['model'], 'yf' => $c['year_from'], 'yt' => $c['year_to'], 'b' => $c['bodies'], 'e' => $c['engines']], $p['compat']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
        <?php if ($byMake): ?>
        <div class="table-wrap">
          <table class="ctable">
            <thead><tr><th scope="col">Автомобиль</th><th scope="col">Годы</th><?php if ($showBodies): ?><th scope="col">Кузов</th><?php endif; ?><?php if ($showEngines): ?><th scope="col">Модификация, л</th><?php endif; ?></tr></thead>
            <tbody>
              <?php foreach ($byMake as $mk => $rows): foreach ($rows as $c): ?>
                <tr>
                  <th scope="row"><a href="/avto/<?= h($c['make']) ?>/<?= h($c['model']) ?>"><?= h($mk . ' ' . $c['model_name']) ?></a><?php if ($c['note']): ?><small class="ct-note"><?= h($c['note']) ?></small><?php endif; ?></th>
                  <td data-l="Годы"><?= h(years_label($c['year_from'], $c['year_to']) ?: '—') ?></td>
                  <?php if ($showBodies): ?><td data-l="Кузов"><?= h($c['bodies'] ? implode(', ', $c['bodies']) : 'уточняйте') ?></td><?php endif; ?>
                  <?php if ($showEngines): ?><td data-l="Двигатель"><?= h($c['engines'] ? implode(', ', $c['engines']) : 'уточняйте') ?></td><?php endif; ?>
                </tr>
              <?php endforeach; endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php else: ?><p class="muted">Совместимость уточняйте у менеджера.</p><?php endif; ?>
        <div class="help-pick">
          <div><b>Не уверены, что подойдёт?</b><span>Пришлите VIN-номер или номер кузова — проверим по каталогу производителя и перезвоним.</span></div>
          <button class="btn btn-primary" type="button" data-lead="vin" data-product-id="<?= (int)$p['id'] ?>" data-title="Помогите подобрать"><?= icon('chat') ?>Помогите подобрать</button>
        </div>
      </section>

      <?php if ($p['description']): ?>
      <section class="panel pp-sec" aria-labelledby="sec-desc">
        <h2 id="sec-desc">Описание</h2>
        <div class="prose"><?= md($p['description']) ?></div>
      </section>
      <?php endif; ?>
    </div>
  </div>

  <section class="band" data-recent hidden aria-labelledby="recent-title"><div class="sec-h"><h2 id="recent-title">Вы смотрели</h2></div><div class="recent" data-recent-list></div></section>

  <?php $rel = related_products($p); if ($rel): ?>
  <section class="section" aria-labelledby="rel-title">
    <div class="section-head"><h2 id="rel-title">Ещё для этих автомобилей</h2></div>
    <div class="grid"><?php foreach ($rel as $x) partial('card', ['p' => $x]); ?></div>
  </section>
  <?php endif; ?>
</div>

<div class="buybar" data-buybar>
  <?php if ($hasMp): ?><?= mp_buttons($p) ?><?php else: ?><button class="btn btn-primary" type="button" data-lead="availability" data-product-id="<?= (int)$p['id'] ?>" data-title="Задать вопрос"><?= icon('chat') ?>Задать вопрос</button><?php endif; ?>
  <button class="btn btn-soft btn-square" type="button" data-cart="<?= (int)$p['id'] ?>" aria-pressed="false" aria-label="В корзину"><?= icon('plus') ?></button>
</div>

<div class="lightbox" data-lightbox hidden role="dialog" aria-modal="true" aria-label="Фото товара">
  <button class="icon-btn lb-close" type="button" data-lb-close aria-label="Закрыть"><?= icon('close') ?></button>
  <button class="icon-btn lb-nav prev" type="button" data-lb="-1" aria-label="Предыдущее"><?= icon('arrow-left') ?></button>
  <img alt="" data-lb-img>
  <button class="icon-btn lb-nav next" type="button" data-lb="1" aria-label="Следующее"><?= icon('arrow') ?></button>
  <script type="application/json" data-lb-list><?= json_encode(array_map(fn($x) => img_url($x, 1400), $p['photos']), JSON_UNESCAPED_SLASHES) ?></script>
</div>
