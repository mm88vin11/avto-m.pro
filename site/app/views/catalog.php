<?php
$sizes = [10,20,30,50];
$pageSize = (int)($_GET['per_page'] ?? 20);
if (!in_array($pageSize,$sizes,true)) $pageSize=20;   // сколько карточек показывать сразу; остальные — по кнопке «Показать ещё»
$cat = $cat ?? null;
$f = filters_from_query();
$cardsOnly = ($_SERVER['HTTP_X_CATALOG_CARDS'] ?? '') === '1';
$r = catalog_query($cat['id'] ?? null, $f, !$cardsOnly, !$cardsOnly);
$items = $r['items'];
$facets = $r['facets'];
$car = $f['car'];
$base = $cat ? '/catalog/' . $cat['slug'] : '/catalog';
$n = count($items);
$page = max(1,min(max(1,(int)ceil($n/$pageSize)),(int)($_GET['page'] ?? 1)));
$focus=(int)($_GET['focus'] ?? 0);
if ($focus>0 && ($index=array_search($focus,array_map('intval',array_column($items,'id')),true))!==false) $page=intdiv($index,$pageSize)+1;
$offset = ($page-1)*$pageSize;
$catalogPage = fn($n) => $base.qs_without(['page','focus'],$n>1?['page'=>$n]:[]);
if ($cardsOnly) {
  partial('catalog_cards', compact('items','f','offset','pageSize','page','n','catalogPage','cardsOnly'));
  return;
}


if ($cat) {
  meta('title', $cat['seo_title'] ?: $cat['name'] . ' — купить с подбором по автомобилю | AVTO-M');
  meta('desc', $cat['seo_desc'] ?: md_plain($cat['intro'] . ' ' . $cat['description'], 160));
} else {
  meta('title', 'Каталог автозапчастей с подбором по автомобилю | AVTO-M');
  meta('desc', 'Газовые упоры багажника и капота, расширительные бачки, ручки дверей: подбор по марке, модели, году, кузову и двигателю. Покупка на Wildberries и Ozon или по заявке.');
}
if ($car) meta('title', 'Запчасти для ' . trim($car['make_name'] . ' ' . $car['model_name']) . ($cat ? ' — ' . mb_strtolower($cat['name']) : '') . ' | AVTO-M');
meta('canonical', $base);
$filtered = array_diff(array_keys($_GET), ['sort', 'view']);
if ($filtered || ($_GET['sort'] ?? '') || ($_GET['view'] ?? '')) meta('robots', 'noindex, follow');
meta('body_class', 'page-catalog');

$h1 = $cat ? ($cat['h1'] ?: $cat['name']) : 'Каталог';
$crumbs = $cat ? [['Каталог', '/catalog'], [$cat['name'], null]] : [['Каталог', null]];
$checkCount = count(array_filter($items, fn($p) => ($p['match'] ?? '') === 'check'));
$activeCount = ($car ? 1 : 0) + count($f['brand']) + count($f['a']) + ($f['q'] !== '' ? 1 : 0);

// активные фильтры — снимаются по одному
$chips = [];
if (!empty($f['store'])) $chips[] = [marketplaces_all()[$f['store']]['name'] ?? 'Площадка',qs_without(['store'])];
if ($car) $chips[] = [car_label($car), qs_without(['make', 'model', 'year', 'body', 'engine'])];
if ($f['q'] !== '') $chips[] = ['«' . $f['q'] . '»', qs_without(['q'])];
foreach ($f['brand'] as $bs) { $bn = $facets['brands'][$bs]['name'] ?? $bs; $q = $_GET; $q['brand'] = array_values(array_diff((array)$q['brand'], [$bs])); $chips[] = [$bn, '?' . http_build_query(array_filter($q))]; }
foreach ($f['a'] as $code => $rg) { $a = attribute_by_code($code); $q = $_GET; unset($q['a'][$code]); $lbl = $a['name'] . ': ' . ($rg['min'] !== null ? 'от ' . fmt_num($rg['min']) . ' ' : '') . ($rg['max'] !== null ? 'до ' . fmt_num($rg['max']) . ' ' : '') . $a['unit']; $chips[] = [trim($lbl), '?' . http_build_query(array_filter($q))]; }
$viewUrl = fn($v) => $base . qs_without(['view','page'], $v === 'grid' ? [] : ['view' => $v]);
?>
<?php
$sections = $cat ? catalog_sections($cat['id']) : [];
$section = is_string($_GET['section'] ?? null) ? $_GET['section'] : '';
if ($cat && $section!=='' && !isset($sections[$section])) {
  foreach (categories_all() as $candidate) {
    if (!$candidate['cnt'] || $candidate['slug']!==$section) continue;
    $group=catalog_group_for($candidate);
    if ($group!==$cat['id']) {
      redirect('/catalog/'.catalog_groups()[$group]['slug'].qs_without(['page']),302);
    }
    break;
  }
}
if (!isset($sections[$section])) $section = '';
?>
<div class="wrap" id="catalog-root" data-catalog>
  <?= breadcrumbs($crumbs) ?>
  <?php $categoryPhoto = !empty($cat['photo_id']) ? photo_row($cat['photo_id']) : null; ?>
  <div class="cat-head<?= $categoryPhoto ? ' cat-head-with-photo' : '' ?>">
    <div><h1><?= h($h1) ?></h1><?php if ($cat && $cat['intro']): ?><p class="lead"><?= h($cat['intro']) ?></p><?php endif; ?></div>
    <?php if ($categoryPhoto): ?><img class="category-heading-photo" src="<?= h(img_url($categoryPhoto,400)) ?>" alt="" width="140" height="110"><?php endif; ?>
  </div>

  <?php if (!$cat && ($cats = categories_visible())): ?>
  <nav class="chips-nav" aria-label="Категории">
    <a class="chip is-on" href="/catalog" aria-current="page">Все товары</a>
    <?php foreach ($cats as $c): ?><a class="chip" href="/catalog/<?= h($c['slug']) ?><?= h(qs_without(['page', 'focus'])) ?>"><?= h($c['name']) ?> <small><?= (int)$c['cnt'] ?></small></a><?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if ($cat): ?>
  <section class="cat-sections" aria-labelledby="catalog-sections-title">
    <h2 id="catalog-sections-title"><?= $sections ? 'Разделы категории' : 'Поиск по категории' ?></h2>
    <form class="category-part-search" method="get" action="<?= h($base) ?>#catalog-results">
      <?php foreach (['section','store','make','model','year','body','engine','sort','view','per_page'] as $key): $value=$_GET[$key] ?? ''; if (!is_string($value) || $value === '') continue; ?>
        <input type="hidden" name="<?= h($key) ?>" value="<?= h($value) ?>">
      <?php endforeach; ?>
      <?php partial('catalog_constraints', ['f'=>$f]); ?>
      <label class="sr" for="category-query">Найти деталь в разделе</label>
      <input type="search" id="category-query" name="q" value="<?= h($f['q']) ?>" placeholder="Деталь, артикул" maxlength="80" enterkeyhint="search">
      <button class="btn btn-primary" type="submit">Найти</button>
    </form>
    <?php if ($sections): ?>
    <div class="category-directory" data-category-directory>
      <div class="category-directory-viewport">
      <nav class="category-directory-grid" id="section-options" aria-label="Подкатегории">
      <a class="category-link<?= $section === '' ? ' is-on' : '' ?>" href="<?= h($base.qs_without(['section','page'])) ?>"<?= $section === '' ? ' aria-current="page"' : '' ?>>Все детали</a>
      <?php foreach ($sections as $slug => $sub): ?>
        <a class="category-link<?= $section === $slug ? ' is-on' : '' ?>" href="<?= h($base.qs_without(['section','page'], ['section'=>$slug])) ?>"<?= $section === $slug ? ' aria-current="page"' : '' ?>><span><?= h($sub['name']) ?></span> <small><?= (int)$sub['cnt'] ?></small></a>
      <?php endforeach; ?>
      </nav>
      <div class="category-directory-fade" aria-hidden="true"></div>
      </div>
      <button class="btn btn-soft section-expand" type="button" aria-expanded="false" aria-controls="section-options" hidden data-section-expand><span>Все подразделы</span> <?= icon('chevron') ?></button>
    </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <div class="carbar panel<?= $car ? ' has-car' : '' ?>">
    <span class="carbar-ic"><?= icon('car') ?></span>
    <?php if ($car): ?>
      <div class="carbar-t"><small>Подбор для автомобиля</small><b><?= h(car_label($car)) ?></b>
        <?php if($car['model']&&shop_checkout_open()): ?>
          <a class="link" href="/account/garage?<?= h(http_build_query(array_filter(array_intersect_key($car,array_flip(['make','model','body','engine','year']))))) ?>#edit-car">Сохранить в гараж</a>
        <?php endif ?>
      </div>
      <button class="btn btn-soft" type="button" data-open-filters="car"><?= icon('car') ?><span>Изменить</span></button>
      <a class="icon-btn" href="<?= h($base . qs_without(['make', 'model', 'year', 'body', 'engine'])) ?>" aria-label="Сбросить автомобиль"><?= icon('close') ?></a>
    <?php else: ?>
      <div class="carbar-t"><b>Выберите автомобиль</b><small>Покажем только то, что подходит, и отметим совместимость</small></div>
      <button class="btn btn-primary" type="button" data-open-filters="car"><span>Подобрать</span></button>
    <?php endif; ?>
  </div>

  <div class="cat-layout">
    <aside class="filters" id="filters" aria-label="Фильтры">
      <form class="filters-form" action="<?= h($base) ?>" method="get" data-filters><?php if ($section !== ''): ?><input type="hidden" name="section" value="<?= h($section) ?>"><?php endif; ?><?php if ($f['store']): ?><input type="hidden" name="store" value="<?= h($f['store']) ?>"><?php endif; ?>
        <div class="filters-head"><h2>Фильтр</h2><button class="icon-btn" type="button" data-close-filters aria-label="Закрыть фильтры"><?= icon('close') ?></button></div>
        <div class="filters-scroll">
          <?php if ($pageSize !== 20): ?><input type="hidden" name="per_page" value="<?= $pageSize ?>"><?php endif; ?>
          <input type="hidden" name="sort" value="<?= $f['sort'] === 'popular' ? '' : h($f['sort']) ?>">
          <input type="hidden" name="view" value="<?= $f['view'] === 'grid' ? '' : h($f['view']) ?>">
          <?php if ($cat): ?><input type="hidden" name="q" value="<?= h($f['q']) ?>"><?php else: ?>
          <fieldset class="fgroup fgroup-name">
            <legend><label for="f-q">Название детали</label></legend>
            <div class="fq"><?= icon('search') ?><input id="f-q" type="search" name="q" value="<?= h($f['q']) ?>" maxlength="80" placeholder="Упор капота" autocomplete="off" enterkeyhint="search" data-name-filter></div>
          </fieldset>
          <?php endif; ?>
          <fieldset class="fgroup" id="f-car">
            <legend>Автомобиль</legend>
            <?php partial('picker', ['id' => 'fc', 'car' => $car, 'action' => $base, 'embedded' => true]); ?>
          </fieldset>
          <?php partial('catalog_constraints', ['f'=>$f, 'visible'=>$facets]); ?>
          <?php if (count($facets['brands']) > 0): ?>
          <fieldset class="fgroup">
            <legend>Бренд</legend>
            <?php foreach ($facets['brands'] as $slug => $fb): ?>
              <label class="check"><input type="checkbox" name="brand[]" value="<?= h($slug) ?>"<?= in_array($slug, $f['brand'], true) ? ' checked' : '' ?>><span class="check-box" aria-hidden="true"><?= icon('check') ?></span><span><?= h($fb['name']) ?> <small class="muted"><?= (int)$fb['n'] ?></small></span></label>
            <?php endforeach; ?>
          </fieldset>
          <?php endif; ?>
          <?php if ($facets['attrs']): ?><details class="filter-specs" <?= $f['a'] ? 'open' : '' ?>><summary>Характеристики деталей</summary>
          <?php foreach ($facets['attrs'] as $code => $fa): $cur = $f['a'][$code] ?? ['min' => null, 'max' => null]; ?>
          <fieldset class="fgroup">
            <legend><?= h($fa['name']) ?><?= $fa['unit'] ? ', ' . h($fa['unit']) : '' ?></legend>
            <div class="range">
              <label><span class="sr"><?= h($fa['name']) ?> от</span><input type="number" step="any" inputmode="decimal" name="a[<?= h($code) ?>][min]" value="<?= $cur['min'] !== null ? h($cur['min']) : '' ?>" placeholder="от <?= h(fmt_num($fa['min'])) ?>"></label>
              <span aria-hidden="true">—</span>
              <label><span class="sr"><?= h($fa['name']) ?> до</span><input type="number" step="any" inputmode="decimal" name="a[<?= h($code) ?>][max]" value="<?= $cur['max'] !== null ? h($cur['max']) : '' ?>" placeholder="до <?= h(fmt_num($fa['max'])) ?>"></label>
            </div>
          </fieldset>
          <?php endforeach; ?>
          </details><?php endif; ?>
        </div>
        <div class="filters-foot">
          <button class="btn btn-primary btn-block" type="submit" data-apply><span>Показать <?= $n ?> <?= plural($n, 'товар', 'товара', 'товаров') ?></span></button>
          <a class="btn btn-line btn-block" href="<?= h($base) ?>">Сбросить фильтр</a>
        </div>
      </form>
    </aside>
    <div class="filters-backdrop" data-close-filters hidden></div>

    <section class="results" id="catalog-results" aria-live="polite" aria-busy="false" data-results>
      <div class="toolbar">
        <button class="btn btn-soft filters-open" type="button" data-open-filters><?= icon('filter') ?><span>Фильтры</span><?php if ($activeCount): ?><b class="badge"><?= $activeCount ?></b><?php endif; ?></button>
        <p class="found"><?= $n ? 'Найдено ' . $n . ' ' . plural($n, 'товар', 'товара', 'товаров') : 'Ничего не нашли' ?></p>
        <label class="sort"><span class="sort-l">Сортировать:</span>
          <select data-sort aria-label="Сортировка">
            <?php foreach (['popular' => 'По популярности', 'name' => 'По названию', 'price' => 'Сначала дешевле', 'new' => 'Сначала новые'] as $k => $v): ?>
              <option value="<?= h($base . qs_without(['sort','page'], $k === 'popular' ? [] : ['sort' => $k])) ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= $v ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label class="catalog-page-size">На странице
          <select data-sort><?php foreach ($sizes as $size): ?><option value="<?= h($base.qs_without(['page','per_page'],$size===20?[]:['per_page'=>$size])) ?>"<?= $pageSize===$size?' selected':'' ?>><?= $size ?></option><?php endforeach; ?></select>
        </label>
        <div class="viewsw" role="group" aria-label="Вид списка">
          <a class="icon-btn<?= $f['view'] === 'grid' ? ' is-on' : '' ?>" href="<?= h($viewUrl('grid')) ?>" aria-label="Плиткой"<?= $f['view'] === 'grid' ? ' aria-current="true"' : '' ?>><?= icon('grid') ?></a>
          <a class="icon-btn<?= $f['view'] === 'list' ? ' is-on' : '' ?>" href="<?= h($viewUrl('list')) ?>" aria-label="Списком"<?= $f['view'] === 'list' ? ' aria-current="true"' : '' ?>><?= icon('rows') ?></a>
        </div>
      </div>
      <?php if ($chips): ?>
      <div class="active-chips">
        <?php foreach ($chips as [$t, $u]): ?><a class="chip chip-x" href="<?= h($base . ($u === '?' ? '' : $u)) ?>"><?= h($t) ?><?= icon('close') ?><span class="sr"> — убрать</span></a><?php endforeach; ?>
        <a class="link-reset" href="<?= h($base) ?>">Сбросить всё</a>
      </div>
      <?php endif; ?>
      <?php if (($items || $r['elsewhere']) && $r['matchedBy'] !== 'exact'): ?>
        <p class="catalog-search-correction"><?= $r['matchedBy']==='fixed' ? 'Показаны результаты по запросу «'.h($r['searched']).'»' : 'Показаны похожие результаты' ?></p>
      <?php endif; ?>
      <?php if ($checkCount): ?>
      <div class="note note-warn"><?= icon('alert') ?><div><b>Для <?= $checkCount ?> <?= plural($checkCount, 'детали', 'деталей', 'деталей') ?> не хватает данных о кузове или двигателе.</b> Модель совпадает, но точную совместимость лучше уточнить. <button class="linklike" type="button" data-lead="pick" data-title="Уточнить совместимость">Спросить менеджера</button></div></div>
      <?php endif; ?>

      <?php if ($items): ?>
        <?php partial('catalog_cards', compact('items','f','offset','pageSize','page','n','catalogPage','cardsOnly')); ?>
      <?php elseif ($r['elsewhere']): ?>
        <div class="panel catalog-elsewhere">
          <h2>Подходящие товары в других разделах</h2>
          <ul>
          <?php foreach ($r['elsewhere'] as $other):
            $otherCategory = storefront_category($other);
            $group=catalog_groups()[catalog_group_for($otherCategory)];
            $destination='/catalog/'.$group['slug'];
            $query=qs_without(['section','page','focus','q'], ($otherCategory ? ['section'=>$otherCategory['slug']] : []) + ['q'=>$other['sku']]);
          ?>
            <li><a href="<?= h(product_url($other)) ?>"><?= h($other['name']) ?></a><a href="<?= h($destination.$query) ?>"><?= h($group['name'].($otherCategory ? ' · '.$otherCategory['name'] : '')) ?></a></li>
          <?php endforeach; ?>
          </ul>
        </div>
      <?php else: ?>
        <div class="empty panel">
          <div class="empty-ic" aria-hidden="true"><?= icon('search') ?></div>
          <h2>По этим условиям ничего нет</h2>
          <p>Попробуйте убрать часть фильтров или напишите нам — проверим совместимость по VIN-номеру и подскажем, что подойдёт.</p>
          <div class="empty-btns">
            <a class="btn btn-soft" href="<?= h($base) ?>">Сбросить фильтры</a>
            <button class="btn btn-primary" type="button" data-lead="pick" data-title="Помощь с подбором"><?= icon('chat') ?>Помогите подобрать</button>
          </div>
        </div>
      <?php endif; ?>
    </section>
  </div>

  <?php if ($cat && !$filtered && $cat['id'] === 'struts'): ?><div class="section"><?php partial('measure'); ?></div><?php endif; ?>

  <?php if ($cat && $cat['description'] && !$filtered): ?>
  <section class="seo-text panel"><div class="prose"><?= md($cat['description']) ?></div></section>
  <?php endif; ?>
</div>
<?php
jsonld(['@context' => 'https://schema.org', '@type' => 'ItemList', 'name' => $h1, 'numberOfItems' => $n,
  'itemListElement' => array_map(fn($p, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'url' => site_url(product_url($p)), 'name' => $p['name']], array_slice($items, 0, 30), array_keys(array_slice($items, 0, 30)))]);
