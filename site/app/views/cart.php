<?php
meta('title', 'Корзина | AVTO-M');
meta('robots', 'noindex, follow');
meta('canonical', '/cart');
meta('body_class', 'page-cart');
// что предложить, если корзина пуста: по одной-две детали из каждой категории, сначала те, что есть на маркетплейсах
$sugg = [];
$byCat = [];
$offers = [];
$checkout = shop_checkout_open();
if ($checkout) meta('commerce',true);
foreach (products_all() as $p) {
  $byCat[$p['category_id']][] = $p;
  if ($checkout) $p = shop_sale_view($p);
  if ($checkout && !empty($p['local_qty']) && !empty($p['site_offer']['current'])) {
    $offers[$p['id']] = [min(99,$p['local_qty']),$p['local_price'] ?? (int)round(100*$p['site_offer']['current'])];
  }
}
foreach ($byCat as $list) {
  usort($list, fn($a, $b) => [has_mp($b) ? 1 : 0, $b['photos'] ? 1 : 0] <=> [has_mp($a) ? 1 : 0, $a['photos'] ? 1 : 0]);
  $sugg = array_merge($sugg, array_slice($list, 0, 2));
}
$sugg = array_slice($sugg, 0, 4);
?>
<div class="wrap">
  <?= breadcrumbs([['Корзина', null]]) ?>
  <div class="page-head page-head-row"><h1>Корзина</h1><span class="cart-count" data-count-text="cart"></span></div>
  <div class="cart-layout" data-cart-page>
    <section class="cart-list" aria-label="Детали в корзине">
      <div class="cart-items" data-cart-items><div class="skeleton"></div><div class="skeleton"></div></div>
      <div class="cart-empty panel" data-cart-empty hidden>
        <?= empty_art('cart', 'clipboard') ?>
        <div>
          <h2>Корзина пуста</h2>
          <p>Загляните в каталог или подберите детали по машине.</p>
          <div class="empty-btns"><a class="btn btn-primary" href="/catalog"><?= icon('catalog') ?>В каталог</a><a class="btn btn-soft" href="/podbor"><?= icon('car') ?>Подбор по авто</a></div>
        </div>
      </div>
    </section>
    <aside class="panel cart-form" data-cart-form hidden>
      <?php if($checkout): ?><h2>Оформление заказа</h2>
      <p data-cart-selected role="status"></p>
      <a class="btn btn-primary btn-block" data-checkout="<?= h(json_encode($offers)) ?>" href="/checkout">Перейти к оформлению</a>
      <p class="cart-note">Остальные товары останутся в корзине. Запрос на уточнение наличия включает всю корзину.</p>
      <p class="cart-note"><a href="/account">Личный кабинет и история заказов</a></p>
      <h3>Уточнить наличие</h3><?php else: ?><h2>Уточнить наличие</h2><?php endif ?>
      <p class="muted" data-cart-sum></p>
      <?php partial('lead_form', ['kind' => 'cart', 'id' => 'cf', 'withCar' => true, 'btn' => 'Отправить запрос']); ?>
      <p class="cart-note">Заявка не резервирует товар. Менеджер уточнит срок поставки и стоимость.</p>
    </aside>
  </div>
  <?php if ($sugg): ?>
  <section class="band" aria-labelledby="sugg-title">
    <div class="sec-h"><h2 id="sugg-title">Часто берут</h2><a class="pill-link" href="/catalog">Весь каталог<?= icon('arrow') ?></a></div>
    <div class="grid grid-home"><?php foreach ($sugg as $p) partial('card', ['p' => $p]); ?></div>
  </section>
  <?php endif; ?>
</div>
