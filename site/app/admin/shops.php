<?php
if (!defined('AVTOM')) exit;
function shop_panel(string $kind): string {
  $av=$kind==='avito'; $route=$av?'/avito':'/products/mp';
  ob_start(); ?>
  <section class="a-card shop-panel">
    <div class="shop-links"><strong><?= $av?'Кабинет Авито':'Магазин' ?></strong>
      <?php foreach (shop_list($kind) as $id=>$name): ?>
        <a class="a-btn <?= $id===shop_id($kind)?'a-btn-primary':'a-btn-ghost' ?>" href="/admin/shop/<?= $id.$route ?>" <?= $id===shop_id($kind)?'aria-current="page"':'' ?>><?= h($name) ?></a>
      <?php endforeach; ?>
      <?php if(is_owner()): ?>
        <details><summary>+ Добавить магазин</summary>
          <form class="shop-links" method="post" action="/admin/new-shop"><?= csrf_field() ?>
            <input type="hidden" name="kind" value="<?= $kind ?>">
            <input class="a-input" aria-label="Название магазина" name="shop_name" maxlength="64" placeholder="Название магазина" required>
            <button class="a-btn a-btn-primary">Создать</button>
          </form>
        </details>
      <?php endif; ?>
    </div>
    <p class="a-hint"><?= $av?'У каждого кабинета свои ключи, ссылка XML, выбор товаров и история. Проверьте настройки перед включением автозагрузки.':'Каталог сайта общий. Ключи, очередь импорта и отчёты относятся к выбранному магазину. Для нового продавца создайте отдельный магазин.' ?></p>
    <?php if ($av && avito_settings()['no_wb']==='skip'): ?>
      <p class="a-hint">Товары без цены WB пропускаются. Для товаров только с Ozon или Яндекс Маркета выберите <a href="/admin/avito/settings">Настройки → Если у товара нет цены WB → Взять цену сайта</a>.</p>
    <?php endif; ?>
  </section>
  <?php return ob_get_clean();
}
