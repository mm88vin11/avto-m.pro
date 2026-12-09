<?php
$qs = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 160));
$all = products_all();
[$ids, $used, $kind] = $qs !== '' ? search_resolve($qs) : [[], '', 'exact'];
$items = array_values(array_filter(array_map(fn($id)=>$all[$id] ?? null,$ids)));
$n = count($items);
$pageSize = 20;
$page = max(1, min((int)ceil($n / $pageSize), (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$catalogPage = fn(int $number) => '/search?' . http_build_query(['q' => $qs] + ($number > 1 ? ['page' => $number] : []));
if ($qs !== '' && $page === 1) search_log($qs, $n);
meta('title', ($qs !== '' ? 'Поиск: ' . $qs : 'Поиск') . ' | AVTO-M');
meta('robots', 'noindex, follow');
meta('canonical', '/search');
?>
<div class="wrap">
  <?= breadcrumbs([['Поиск', null]]) ?>
  <div class="page-head">
    <h1><?= $qs !== '' ? 'Поиск: «' . h($qs) . '»' : 'Поиск' ?></h1>
    <?php if ($qs !== ''): ?><p class="lead"><?= $n ? 'Нашли ' . $n . ' ' . plural($n, 'товар', 'товара', 'товаров') : 'Ничего не нашли' ?><?php if ($n && $kind === 'fixed'): ?> по запросу «<?= h(mb_strtolower($used)) ?>»<?php elseif ($n && $kind === 'fuzzy'): ?> — похожие на ваш запрос<?php endif; ?></p><?php endif; ?>
  </div>
  <form class="search-big panel" action="/search" method="get" role="search">
    <label class="sr" for="q2">Что ищем</label>
    <input id="q2" name="q" type="search" value="<?= h($qs) ?>" placeholder="Например: Focus 2 седан, LAP-10262 или 1336159" autofocus>
    <button class="btn btn-primary btn-lg" type="submit"><?= icon('search') ?>Найти</button>
  </form>
  <?php if ($items): ?>
    <?php partial('catalog_cards', compact('items', 'n', 'pageSize', 'page', 'offset', 'catalogPage') + [
      'f' => ['view' => 'grid'], 'cardsOnly' => false, 'navLabel' => 'Страницы результатов поиска',
    ]); ?>
  <?php else: ?>
    <div class="empty panel">
      <?= empty_art('search', 'search') ?>
      <h2><?= $qs !== '' ? 'По запросу ничего нет' : 'Введите название, артикул или номер' ?></h2>
      <p>Попробуйте модель машины, артикул или номер детали.</p>
      <div class="empty-btns">
        <a class="btn btn-soft" href="/podbor"><?= icon('car') ?>Подбор по автомобилю</a>
        <button class="btn btn-primary" type="button" data-lead="pick" data-title="Помощь с подбором"><?= icon('chat') ?>Спросить менеджера</button>
      </div>
    </div>
  <?php endif; ?>
</div>
