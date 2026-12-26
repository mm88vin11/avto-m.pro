<?php
if (!defined('AVTOM')) exit;
function shop_panel(string $kind, string $tab = ''): string {
  $av = $kind === 'avito';
  $route = $av ? '/avito' . $tab : '/products/mp';
  $label = $av ? 'Кабинет Авито' : 'Магазин';
  $shops = shop_list($kind);
  $current = shop_id($kind);
  ob_start(); ?>
  <section class="a-card shop-panel" aria-label="<?= $label ?>">
    <?php if (!$av && is_owner()): ?>
      <p class="a-step-hint">Выберите магазин перед вводом ключей. Для другого продавца нажмите «Добавить магазин». Не заменяйте ключи действующего магазина данными другого продавца.</p>
    <?php endif; ?>
    <div class="shop-links"><strong><?= $label ?></strong>
      <?php foreach ($shops as $id => $name): ?>
        <a class="a-btn <?= $id === $current ? 'a-btn-primary' : 'a-btn-ghost' ?>" href="/admin/shop/<?= $id.h($route) ?>"<?= $id === $current ? ' aria-current="page"' : '' ?>><?= h($name) ?></a>
      <?php endforeach; ?>
      <?php if (is_owner()): ?>
        <details><summary><?= $av ? 'Добавить кабинет' : 'Добавить магазин' ?></summary>
          <form class="shop-links" method="post" action="/admin/new-shop"><?= csrf_field() ?>
            <input type="hidden" name="kind" value="<?= $kind ?>">
            <label for="new-shop-name"><?= $av ? 'Название кабинета' : 'Название магазина' ?></label>
            <input id="new-shop-name" name="shop_name" maxlength="64" required>
            <button class="a-btn a-btn-primary">Создать</button>
          </form>
          <p class="a-hint"><?= $av ? 'Новый кабинет получит свои ключи, ссылку XML и историю. Автопубликация по умолчанию выключена.' : 'После создания откроется новый профиль. В разделе «Ключи API» заполните только нужные площадки.' ?></p>
        </details>
      <?php endif; ?>
    </div>
    <?php if ($av && is_owner()):
      $settings = avito_settings();
      $sources = shop_source_selection($settings);
      $names = $sources === null ? [] : array_intersect_key(shop_source_options(), array_flip($sources)); ?>
      <p class="a-hint">Источники товаров · <a href="/admin/avito/settings#av-sources"><?= $sources === null ? 'Все магазины и товары без привязки' : h(implode(', ', $names)) ?></a></p>
      <?php if ($tab!=='' && $settings['no_wb'] === 'skip'): ?>
        <p class="a-hint">Если нет цены WB и своей цены, товар пропускается. Можно <a href="/admin/avito/settings#av-price">выбрать цену сайта или цену из Ozon и Яндекс Маркета</a>.</p>
      <?php endif; ?>
    <?php elseif (!$av && is_owner()):
      $targets = shop_list('avito');
      $rules = array_column(q_all("SELECT key, json_extract(value,'$.source_shops') AS sources FROM settings WHERE key='avito' OR key GLOB 'shop.[0-9]*.avito'"), 'sources', 'key'); ?>
      <p class="a-hint">Отбор товаров для Авито
        <?php foreach ($targets as $id => $name):
          $value = $rules[$id ? "shop.$id.avito" : 'avito'] ?? null;
          $included = $value === null || in_array($current, (array)json_decode($value, true), true); ?>
          · <a href="/admin/shop/<?= $id ?>/avito/settings#av-sources"><?= h($name) ?></a> — <?= $included ? 'магазин выбран' : 'магазин не выбран' ?>
        <?php endforeach; ?>
      </p>
    <?php endif; ?>
  </section>
  <?php return ob_get_clean();
}
