<?php
/** @var array $p */
$p=shop_sale_view($p);
$p['photos'] = product_gallery_unique($p['photos']);
$b = product_brand($p);
$cat = storefront_category($p);
$ph0 = product_photo($p);
$url = product_url($p);
$editorShortcut = $p['published'] ? $url . '/admin' : '';
$showEditorLink = $editorShortcut !== '' && admin_user_quiet() && admin_can('products');
if (!preview_mode() && ($_SERVER['REQUEST_METHOD']??'GET')==='GET'
    && !preg_match('~bot|crawler|preview|facebookexternalhit|vkshare~i',$_SERVER['HTTP_USER_AGENT']??'')) { try { q('UPDATE products SET views = views + 1 WHERE id = ?', [$p['id']]); } catch (Throwable $e) {} }

$title = $p['seo_title'] ?: $p['name'] . ' — артикул ' . $p['sku'] . ' | AVTO-M';
$fitText = trim(compat_short($p, 4));
$desc = $p['seo_desc'] ?: md_plain($p['name'] . ' · ' . $p['sku'] . '. ' .
  ($fitText !== '' ? 'Совместимость: ' . $fitText . '. ' : '') . ($p['short'] ?: 'Проверка применимости по VIN в AVTO-M.'), 165);
meta('title', $title);
meta('desc', $desc);
meta('canonical', $url);
meta('og_type', 'product');
meta('og_title', $p['name']);
if ($ph0) meta('og_image', product_social_path($ph0));
meta('body_class', 'page-product');

$oems = list_split(product_oem_field($p));
$analogs = list_split($p['analogs'] ?? '');
// применимость коротко: модели без повторов, с годами
$fits = [];
foreach ($p['compat'] as $c) { $k = $c['make_name'] . ' ' . $c['model_name']; $fits[$k] ??= ['/avto/' . $c['make'] . '/' . $c['model'], years_label($c['year_from'], $c['year_to'])]; }
// Keep unavailable bindings so a copied description cannot restore an obsolete code.
$p['_mp_sources'] ??= mp_product_sources([(int)$p['id']],withWbDescription:true)[$p['id']] ?? [];
$attrs = product_public_specs(array_replace($p, [
  'brand_id'=>$b ? $p['brand_id'] : 0,'category_id'=>$cat ? $p['category_id'] : 0,'public_fit'=>(bool)$fits,
]), product_trade_resolution($p));
// Ozon передаёт описание и отдельным атрибутом (4191), часто без переносов.
// Основной текст сохраняет приоритет. Второй источник полезен только при пропуске.
$cleanDescription = static function (string $text): string {
  $text = preg_replace('~(*ANYCRLF)^\h*(?:#{1,3}\h+)?\*{0,2}Описание(?: товара)?\*{0,2}[:：]?\*{0,2}\h*$~imu', '', $text);
  return product_public_description($text);
};
// The storefront only consumes the active WB binding and the catalogue.
$wb = $p['_mp_sources']['wb'] ?? [];
$bound = !empty($wb['external_id']) && empty($wb['missing'])
  && (string)($p['market_ids']['wb'] ?? $wb['external_id']) === (string)$wb['external_id']
  && (int)($p['market_shops']['wb'] ?? $wb['shop_id'] ?? 0) === (int)($wb['shop_id'] ?? 0);
$description = $bound && !preview_mode() ? $cleanDescription((string)($wb['description'] ?? '')) : '';
if ($description === '') $description = $cleanDescription((string)($p['description'] ?? ''));
foreach ($attrs as $code => [$label, $value]) {
  $key = product_spec_label_key($label);
  if (in_array($key, ['описание', 'описаниетовара', 'подробноеописание', 'описаниепродукта', 'description', 'ozonпоумолчаниюописание', 'ozonхарактеристика4191'], true)) {
    if ($description === '') $description = $cleanDescription($value);
    unset($attrs[$code]);
  } elseif ($key === 'названиегруппывариантов') {
    unset($attrs[$code]); // Служебная группировка вариантов в кабинете продавца.
  }
}
$short = trim((string)($p['short'] ?? ''));
if ($short !== '' && $description !== '' && md_plain($short, PHP_INT_MAX) === md_plain($description, PHP_INT_MAX)) $short = '';
$dimensions = product_dimension_specs($p);
$hasSpecs = $attrs || $oems || $analogs;
$markets = product_mp_list($p);
$hasMp = (bool)$markets;
$stockCls = ['in' => 'ok', 'order' => 'warn'][$p['stock']] ?? 'muted';
$deliveryUrl = site('delivery_url') ?: '/how-to-buy#dostavka';
$certUrl = empty($p['cert_no']) ? product_certificate_url($p) : '';
$documents = product_public_documents($p);
$certExempt = !$documents && ($certUrl === '') && !empty(product_category_rules((int)$p['category_id'])['cert_exempt']);
$hasCertificate = $certExempt || $certUrl || $documents;
$from = is_string($_GET['from'] ?? null) ? $_GET['from'] : '';
$backUrl = $cat ? catalog_section_url($cat) : '/catalog';
$originPath = '';
$originQuery = [];
$resolveOrigin = static function(string $origin): array {
  if ($origin==='' || strlen($origin)>3000 || str_contains($origin,chr(92)) || preg_match('~[\x00-\x20\x7f]~',$origin)) return [];
  $parts=parse_url($origin);
  if ($parts===false || isset($parts['user'])) return [];
  if (!empty($parts['host']) && (strtolower($parts['scheme'] ?? '')!=='https' ||
      preg_replace('~^www\.~','',strtolower($parts['host'])) !== preg_replace('~^www\.~','',strtolower((string)parse_url(site_url('/'),PHP_URL_HOST))))) return [];
  $path=$parts['path'] ?? '';
  if (BASE!=='' && str_starts_with($path,BASE.'/')) $path=substr($path,strlen(BASE));
  if (!preg_match('~^/(?:catalog(?:/[a-z0-9-]+)?|search)?$~D',$path)) return [];
  parse_str($parts['query'] ?? '',$params);
  return [$path,$params];
};
$origin=$resolveOrigin($from);
if (!$origin) {
  $previous=$resolveOrigin((string)($_SERVER['HTTP_REFERER'] ?? ''));
  if ($previous && $previous[0]!=='/') $origin=$previous;
}
if ($origin) {
  [$originPath,$originQuery]=$origin;
  if (str_starts_with($originPath,'/catalog')) $originQuery['focus']=(int)$p['id'];
  $query=http_build_query($originQuery);
  $backUrl=$originPath.($query!==''?'?'.$query:'').'#catalog-item-'.(int)$p['id'];
}
meta('product_back', ['url' => $backUrl, 'destination' => match ($originPath) {
  '/' => 'на главную',
  '/search' => 'к поиску',
  '' => 'в каталог',
  default => 'к товарам',
}]);
$trail = [['Каталог', '/catalog']];
if ($originPath === '/') {
  $trail = [['Популярные товары', '/#prod-title']];
} elseif ($originPath === '/search') {
  $trail = [['Поиск', explode('#', $backUrl, 2)[0]]];
} else {
  $store = $originQuery['store'] ?? null;
  $store = is_string($store) ? (marketplaces_all(true)[$store] ?? null) : null;
  if ($store) {
    $trail[] = ['Товары ' . $store['name'], explode('#', $backUrl, 2)[0]];
  } elseif ($cat) {
    $trail[] = [$cat['name'], $originPath ? explode('#', $backUrl, 2)[0] : catalog_section_url($cat)];
  }
}
$trail[] = ['Товар', $url];

$reviewLinks = product_review_links($p);
/** Список номеров: первые $n видны, остальные — под «Показать все» (раскрывается без скрипта) */
$chips = function ($list, $n = 3) {
  $btn = fn($o) => '<li><button type="button" class="oem" data-copy="' . h($o) . '" title="Скопировать">' . h($o) . icon('copy') . '</button></li>';
  $out = '<ul class="oems">' . implode('', array_map($btn, array_slice($list, 0, $n))) . '</ul>';
  if (count($list) > $n) $out .= '<details class="more-list"><summary><span class="ml-open">Показать все · ещё ' . (count($list) - $n) . '</span><span class="ml-close">Свернуть</span></summary><ul class="oems">' . implode('', array_map($btn, array_slice($list, $n))) . '</ul></details>';
  return $out;
};

$ld = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $p['name'], 'sku' => $p['sku'], 'mpn' => $p['sku'],
  'description' => md_plain($description ?: $p['short'], 500), 'url' => site_url($url), 'category' => $cat['name'] ?? ''];
if ($b) $ld['brand'] = ['@type' => 'Brand', 'name' => $b['name']];
if ($p['photos']) $ld['image'] = array_map(fn($x) => site_url(img_og($x)), $p['photos']);
foreach ($attrs + $dimensions as [$n, $v]) if ($v !== '') $ld['additionalProperty'][] = ['@type' => 'PropertyValue', 'name' => $n, 'value' => $v];
if ($p['price_from']) $ld['offers'] = ['@type' => 'Offer', 'priceCurrency' => 'RUB', 'price' => (float)$p['price_from'], 'availability' => $p['stock'] === 'in' ? 'https://schema.org/InStock' : 'https://schema.org/PreOrder', 'url' => site_url($url)];
jsonld($ld);
?>
<div class="wrap">
  <?= breadcrumbs($trail) ?>
  <div class="pp" data-pp="<?= (int)$p['id'] ?>" data-product-editor="<?= h($editorShortcut) ?>" data-name="<?= h(product_preview_name($p['name'])) ?>" data-sku="<?= h($p['sku']) ?>" data-img="<?= $ph0 ? h(img_url($ph0, 400)) : '' ?>">
    <div class="pp-gallery panel" data-gallery>
      <div class="gal-main">
        <?php if ($p['photos']): foreach ($p['photos'] as $i => $ph): ?>
          <button class="gal-slide<?= $i ? '' : ' is-on' ?>" type="button" data-zoom="<?= $i ?>" aria-label="Увеличить фото <?= $i + 1 ?>" <?= $i ? 'hidden' : '' ?>>
            <?= picture($ph, $ph['alt'] ?: $p['name'], '(max-width: 900px) 100vw, 560px', $i === 0) ?>
          </button>
        <?php endforeach; else: ?>
          <figure class="product-category-preview"><img class="category-preview-photo" src="<?= h(category_illustration($p)) ?>" width="512" height="512" alt=""><figcaption class="category-preview-caption">Иллюстрация категории. Фото этого артикула уточните у менеджера.</figcaption></figure>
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

    <div class="pp-summary">
      <div class="pp-head">
        <h1><?= h($p['name']) ?></h1>
        <p class="pp-sub">
          <?php if ($b): ?><a href="/brand/<?= h($b['slug']) ?>"><?= h($b['name']) ?></a><span class="pp-sub-sep" aria-hidden="true">·</span><?php endif; ?>
          <span class="pp-sku"><span>Арт.&nbsp;<b><?= h($p['sku']) ?></b></span>
            <button class="copy" type="button" data-copy="<?= h($p['sku']) ?>" aria-label="Скопировать артикул"><?= icon('copy') ?></button>
          </span>
        </p>
        <?php if ($showEditorLink): ?><a class="btn btn-soft" href="<?= h($editorShortcut) ?>">Редактировать товар</a><?php endif; ?>
      </div>
      <div id="reviews" class="pp-feedback">
        <?php partial('mp_rating', ['p'=>$p]); ?>
      <?php if ($reviewLinks): ?>
        <nav class="pp-reviews" aria-label="Отзывы на маркетплейсах">
          <span><?= icon('chat') ?>Отзывы</span>
          <?php foreach ($reviewLinks as $name => $href): ?>
            <a href="<?= h($href) ?>" target="_blank" rel="noopener noreferrer" aria-label="Отзывы на <?= h($name) ?>"><?= h($name) ?><?= icon('external') ?></a>
          <?php endforeach; ?>
        </nav>
      <?php else: ?><span class="pp-review-empty">Отзывы о товаре пока недоступны.</span><?php endif; ?>
      </div>

      <?php if ($hasSpecs || $dimensions || $hasCertificate || $description !== ''): ?>
      <button class="btn btn-soft pp-details-trigger" type="button" commandfor="product-details" command="show-modal" aria-haspopup="dialog" data-product-details>
        <span><?= $description === '' ? 'Характеристики' : 'Характеристики и описание' ?></span><?= icon('chevron-r') ?>
      </button>
      <?php endif; ?>

      <aside class="pp-buy panel" aria-label="Покупка">
        <div class="buy-price">
          <?php include __DIR__.'/_mp_prices.php'; ?>
        </div>

        <?php if ($hasMp): ?>
        <div class="buy-mp">
          <p class="buy-h">Купить на маркетплейсе</p>
          <div class="mp-grid"><?= mp_buttons($p, 'btn-lg', true) ?></div>
          <p class="buy-note"><?= icon('info') ?>Цена при покупке, оплата и доставка указаны в карточке на площадке.</p>
        </div>
        <?php endif; ?>

        <ul class="buy-facts">
          <?php if (!isset($p['delivery']) || $p['delivery']): ?>
          <li><span class="bf-ic"><?= icon('truck') ?></span><span><b>Доставка по России</b><a href="<?= h($deliveryUrl) ?>">Условия доставки<?= icon('chevron-r') ?></a></span></li>
          <?php endif; ?>
          <li class="bf-<?= $stockCls ?>"><span class="bf-ic"><?= icon($p['stock'] === 'in' ? 'check-circle' : 'clock') ?></span><span><b><?= h(($stock=$p['stock_text'] ?? '')!=='' ? (ctype_digit((string)$stock) ? 'В наличии: '.$stock.' шт.' : 'Наличие: '.$stock) : stock_label($p['stock'])) ?></b><small><?= $p['stock'] === 'in' ? 'Отправим или отложим для самовывоза' : 'Уточним наличие и срок за пару минут' ?></small></span></li>
        </ul>

        <div class="buy-btns">
          <?php if(shop_checkout_open()&&!empty($p['local_qty'])&&!empty($p['price_from'])): ?><a class="btn btn-primary btn-lg" href="/checkout?buy=<?= (int)$p['id'] ?>">Купить на сайте</a><?php endif ?>
          <button class="btn <?= $hasMp ? 'btn-soft' : 'btn-primary' ?> btn-lg" type="button" data-lead="availability" data-product-id="<?= (int)$p['id'] ?>" data-title="Задать вопрос"><?= icon('chat') ?>Задать вопрос</button>
          <div class="buy-row">
            <button class="btn btn-soft" type="button" data-cart="<?= (int)$p['id'] ?>" aria-pressed="false"><?= icon('plus') ?><span>В корзину</span></button>
            <button class="btn btn-soft" type="button" data-compare="<?= (int)$p['id'] ?>" aria-pressed="false"><?= icon('compare') ?><span>Сравнить</span></button>
          </div>
        </div>
      </aside>
    </div>

    <div class="pp-info">
      <?php if ($short !== ''): ?><p class="pp-short"><?= h($short) ?></p><?php endif; ?>

      <section class="panel help-pick help-pick-panel" aria-label="Помощь с подбором">
        <span class="help-pick-ic" aria-hidden="true"><?= icon('car') ?></span>
        <div><b>Не уверены, что подойдёт?</b><span>Пришлите VIN-номер или номер кузова — проверим по каталогу производителя и перезвоним.</span></div>
        <button class="btn btn-primary" type="button" data-lead="vin" data-product-id="<?= (int)$p['id'] ?>" data-title="Помогите подобрать"><?= icon('chat') ?>Помогите подобрать</button>
      </section>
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

<?php if ($hasSpecs || $dimensions || $hasCertificate || $description !== ''): ?>
<dialog id="product-details" class="pp-details-dialog" aria-labelledby="pp-details-heading" data-product-details-dialog>
  <header class="pp-details-header">
    <div><h2 id="pp-details-heading">О товаре</h2><p><?= h($p['name']) ?></p></div>
    <form method="dialog" data-product-details-close>
      <button class="icon-btn" type="submit" aria-label="Закрыть характеристики" autofocus><?= icon('close') ?></button>
    </form>
  </header>
  <div class="pp-details-body" data-product-details-body>
      <?php if ($hasSpecs): ?>
      <section class="panel pp-sec" aria-labelledby="dialog-sec-specs">
        <h2 id="dialog-sec-specs">Характеристики</h2>
        <dl class="specs specs-full">
          <?php foreach ($attrs as $code => [$n, $v]): ?>
          <?php if ($code==='_sku'): ?><div><dt>Артикул</dt><dd><?= h($p['sku']) ?></dd></div>
          <?php elseif ($code==='_brand' && $b): $facts = json_decode($b['facts'] ?: '[]', true); ?>
          <div class="spec-brand"><dt>Бренд</dt><dd>
            <details class="brand-pop">
              <summary><?= h($b['name']) ?><?= icon('chevron') ?></summary>
              <div class="brand-pop-box">
                <?php if ($facts): ?><div class="brand-facts brand-facts-row"><?php foreach ($facts as [$k, $v]): ?><span><small><?= h($k) ?></small><b><?= h($v) ?></b></span><?php endforeach; ?></div><?php endif; ?>
                <div class="prose prose-sm"><?= md(implode("\n\n", array_slice(preg_split('~\n{2,}~', trim((string)$b['description'])), 0, 2))) ?></div>
                <a class="link-arrow" href="/brand/<?= h($b['slug']) ?>">Все товары <?= h($b['name']) ?><?= icon('arrow') ?></a>
              </div>
            </details>
          </dd></div>
          <?php elseif ($code==='_category' && $cat): ?><div><dt>Категория</dt><dd><a href="<?= h(catalog_section_url($cat)) ?>"><?= h($cat['name']) ?></a></dd></div>
          <?php elseif ($code==='_fit' && $fits): $fk = array_keys($fits); ?>
          <div class="spec-fit"><dt>Применимость</dt><dd>
            <?php $fitLink = fn($k) => '<a href="' . h($fits[$k][0]) . '">' . h($k) . '</a>' . ($fits[$k][1] ? ' <small>' . h($fits[$k][1]) . '</small>' : ''); ?>
            <span class="fit-list"><?= implode('<br>', array_map($fitLink, array_slice($fk, 0, 3))) ?></span>
            <?php if (count($fk) > 3): ?><details class="more-list more-inline"><summary><span class="ml-open">ещё <?= count($fk) - 3 ?></span><span class="ml-close">свернуть</span></summary><span class="fit-list"><?= implode('<br>', array_map($fitLink, array_slice($fk, 3))) ?></span></details><?php endif; ?>
          </dd></div>
          <?php elseif ($code==='_kit'): ?><div><dt>В комплекте</dt><dd><?= h($p['kit']) ?></dd></div>
          <?php else: ?><div><dt><?= h($n) ?></dt><dd><?= h($v) ?></dd></div><?php endif; ?>
          <?php endforeach; ?>
        </dl>
        <?php if ($oems): ?><h3 class="oem-h">OEM-номер</h3><?= $chips($oems) ?><?php endif; ?>
        <?php if ($analogs): ?><h3 class="oem-h">Альтернативные артикулы товара</h3><?= $chips($analogs) ?><?php endif; ?>
      </section>

      <?php endif; ?>
      <?php if ($dimensions): ?>
      <section class="panel pp-sec" aria-labelledby="dialog-sec-dimensions">
        <h2 id="dialog-sec-dimensions">Габариты</h2>
        <dl class="specs specs-full">
          <?php foreach ($dimensions as [$label,$value]): ?><div><dt><?= h($label) ?></dt><dd><?= h($value) ?></dd></div><?php endforeach; ?>
        </dl>
      </section>
      <?php endif; ?>
      <?php if ($hasCertificate): ?>
      <section class="panel pp-sec" aria-labelledby="sec-certificate">
        <h2 id="sec-certificate">Сертификат или декларация</h2>
        <?php if ($certExempt): ?><p>Сертификат не требуется</p><?php endif; ?>
        <?php foreach ($documents as $document): ?>
          <p><?= h($document['label']) ?></p>
          <p class="pp-sku"><span><?= h($document['number']) ?></span><button class="copy" type="button" data-copy="<?= h($document['number']) ?>" aria-label="Скопировать номер документа"><?= icon('copy') ?></button></p>
          <?php if ($document['url']): ?><a class="link-arrow" href="<?= h($document['url']) ?>" target="_blank" rel="noopener">Открыть документ в Росаккредитации <?= icon('external') ?></a><?php endif; ?>
        <?php endforeach; ?>
        <?php if (!$documents && $certUrl): ?><a class="link-arrow" href="<?= h($certUrl) ?>" target="_blank" rel="noopener">Открыть документ в Росаккредитации <?= icon('external') ?></a>
        <?php elseif ($documents && !array_filter(array_column($documents, 'url'))): ?><a class="link-arrow" href="https://pub.fsa.gov.ru/" target="_blank" rel="noopener">Найти документ по номеру в Росаккредитации <?= icon('external') ?></a><?php endif; ?>
      </section>
      <?php endif; ?>
      <?php if ($description !== ''): ?>
      <section class="panel pp-sec" aria-labelledby="dialog-sec-desc">
        <h2 id="dialog-sec-desc">Описание</h2>
        <div class="prose"><?= md($description) ?></div>
      </section>
      <?php endif; ?>
  </div>
</dialog>
<?php endif; ?>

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
