<?php
/** Товары → Маркетплейсы: ключи API Ozon и Wildberries, проверка и подгрузка ссылок, цен и наличия по артикулу. */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once APP_DIR . '/lib/marketplace.php';

$cfg = mp_api_settings();
$report = null;
if (a_require_post()) {
  if (!is_owner()) { flash('Ключи маркетплейсов меняет только владелец.', 'err'); redirect('/admin/products/mp'); }
  $act = $_POST['action'] ?? '';
  if ($act === 'save' || $act === 'check' || $act === 'sync') {
    $new = $cfg;
    foreach (['ozon_client_id', 'ozon_api_key', 'wb_token'] as $k) {
      $v = trim((string)($_POST[$k] ?? ''));
      if ($v === '••••••') continue;                 // ключ не меняли — оставляем сохранённый
      $new[$k] = $v;
    }
    $new['links'] = ($_POST['links'] ?? '') === 'all' ? 'all' : 'empty';
    $new['price'] = in_array($_POST['price'] ?? '', ['ozon', 'wb', 'min'], true) ? $_POST['price'] : '';
    $new['stock'] = !empty($_POST['stock']) ? '1' : '0';
    $new['auto'] = !empty($_POST['auto']) ? '1' : '0';
    setting_save('mp_api', $new);
    $cfg = $new;
    if ($act === 'save') { flash('Настройки сохранены.'); redirect('/admin/products/mp'); }
    $report = mp_sync($act === 'check', admin_user()['name'] ?? 'Маркетплейсы');
    if ($act === 'sync') flash($report['errors'] && !$report['matched'] ? 'Не получилось — подробности ниже.' : 'Готово: обновлено товаров — ' . count($report['changed']) . '.', $report['errors'] && !$report['matched'] ? 'err' : 'ok');
  }
}
$last = setting_raw('mp_api_last');
$mask = fn($v) => $v === '' ? '' : '••••••';
$labels = ['wb_url' => 'ссылка WB', 'ozon_url' => 'ссылка Ozon', 'price_from' => 'стоимость', 'stock' => 'наличие'];
a_head('Маркетплейсы', '/products');
?>
<div class="a-page-head"><div><a class="a-back" href="/admin/products"><?= a_icon('arrow-left') ?>Товары</a><h1>Маркетплейсы</h1>
  <p class="a-muted">Подгрузка ссылок на карточки, цен и наличия с Ozon и Wildberries по API. Товары связываются по артикулу: артикул на сайте = артикул продавца на маркетплейсе.</p></div></div>

<?php if ($report): ?>
<section class="a-card<?= $report['errors'] ? ' a-warn' : '' ?>">
  <h2><?= $report['dry'] ? 'Проверка: что поменяется' : 'Результат подгрузки' ?></h2>
  <ul class="a-mini">
    <?php if ($report['ozon'] !== null): ?><li>Ozon: товаров у продавца — <b><?= (int)$report['ozon'] ?></b></li><?php endif; ?>
    <?php if ($report['wb'] !== null): ?><li>Wildberries: карточек — <b><?= (int)$report['wb'] ?></b></li><?php endif; ?>
    <li>Совпало с сайтом по артикулу — <b><?= (int)$report['matched'] ?></b>; <?= $report['dry'] ? 'изменится' : 'обновлено' ?> — <b><?= count($report['changed']) ?></b></li>
    <?php foreach ($report['errors'] as $e): ?><li class="a-err"><?= h($e) ?></li><?php endforeach; ?>
  </ul>
  <?php if ($report['changed']): ?>
  <table class="a-table a-table-compact"><thead><tr><th>Артикул</th><th>Товар</th><th>Что</th></tr></thead><tbody>
    <?php foreach (array_slice($report['changed'], 0, 200) as $c): ?><tr><td><a href="/admin/products/<?= (int)$c['id'] ?>"><?= h($c['sku']) ?></a></td><td><?= h($c['name']) ?></td><td><?= h(implode(', ', array_map(fn($k) => $labels[$k] ?? $k, array_keys($c['fields'])))) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php foreach ($report['missing'] as $mp => $list): ?>
    <details class="a-details"><summary>Есть на <?= $mp === 'wb' ? 'Wildberries' : 'Ozon' ?>, но нет на сайте — <?= count($list) ?></summary><p class="a-muted"><?= h(implode(', ', array_slice($list, 0, 300))) ?></p><p class="a-hint">Добавьте эти товары на сайт — проще всего таблицей: «Товары» → «Загрузить таблицу», подойдёт выгрузка из личного кабинета.</p></details>
  <?php endforeach; ?>
  <?php if ($report['dry'] && $report['changed']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sync">
    <?php foreach (['links', 'price'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($cfg[$k]) ?>"><?php endforeach; ?><?php if ($cfg['stock'] === '1'): ?><input type="hidden" name="stock" value="1"><?php endif; ?><?php if ($cfg['auto'] === '1'): ?><input type="hidden" name="auto" value="1"><?php endif; ?>
    <?php foreach (['ozon_client_id', 'ozon_api_key', 'wb_token'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($mask($cfg[$k])) ?>"><?php endforeach; ?>
    <button class="a-btn a-btn-primary" type="submit">Применить эти изменения</button></form><?php endif; ?>
</section>
<?php endif; ?>

<form class="a-grid2" method="post" data-dirty-guard>
  <?= csrf_field() ?>
  <section class="a-card">
    <h2>Ozon</h2>
    <p class="a-step-hint">Личный кабинет Ozon → «Настройки» → «Seller API» → «Сгенерировать ключ», роль «Администратор» или «Только чтение».</p>
    <?= a_field('ozon_client_id', 'Client ID', $cfg['ozon_client_id'], ['optional' => true, 'attrs' => ' autocomplete="off" inputmode="numeric"']) ?>
    <?= a_field('ozon_api_key', 'API-ключ', $mask($cfg['ozon_api_key']), ['type' => 'password', 'optional' => true, 'attrs' => ' autocomplete="new-password"', 'hint' => 'Сохранённый ключ не показываем. Чтобы заменить — вставьте новый.']) ?>
    <h2 class="a-sub">Wildberries</h2>
    <p class="a-step-hint">Личный кабинет WB → «Настройки» → «Доступ к API» → новый токен с доступом «Контент», «Цены и скидки», «Статистика», режим «Только чтение».</p>
    <?= a_field('wb_token', 'Токен', $mask($cfg['wb_token']), ['type' => 'password', 'optional' => true, 'attrs' => ' autocomplete="new-password"']) ?>
    <p class="a-hint">Ключи видит и меняет только владелец. На сайт и в письма они не попадают.</p>
  </section>
  <section class="a-card">
    <h2>Что подгружать</h2>
    <?= a_field('links', 'Ссылки на карточки', $cfg['links'], ['type' => 'select', 'options' => ['empty' => 'Только там, где ссылки нет', 'all' => 'Обновлять все ссылки']]) ?>
    <?= a_field('price', 'Стоимость на сайте', $cfg['price'], ['type' => 'select', 'options' => ['' => 'Не трогать — указываю сам', 'ozon' => 'Цена на Ozon', 'wb' => 'Цена на Wildberries со скидкой', 'min' => 'Меньшая из двух']]) ?>
    <?= a_check('stock', 'Наличие с маркетплейсов', $cfg['stock'] === '1', 'Есть остаток на складе маркетплейса — «В наличии», нет — «Под заказ».') ?>
    <?= a_check('auto', 'Обновлять каждый день автоматически', $cfg['auto'] === '1', 'Работает вместе с ежедневной резервной копией (планировщик на хостинге, docs/DEPLOY.md).') ?>
    <div class="a-btns">
      <button class="a-btn a-btn-soft" type="submit" name="action" value="save">Сохранить</button>
      <button class="a-btn a-btn-soft" type="submit" name="action" value="check"><?= a_icon('search') ?>Проверить, что поменяется</button>
      <button class="a-btn a-btn-primary" type="submit" name="action" value="sync">Подгрузить сейчас</button>
    </div>
    <?php if ($last && !$report): ?><p class="a-hint">Последняя подгрузка: <?= h(ru_date($last['at'])) ?> — обновлено <?= count($last['changed'] ?? []) ?>, совпало <?= (int)($last['matched'] ?? 0) ?><?= !empty($last['errors']) ? ', есть ошибки: ' . h(implode('; ', $last['errors'])) : '' ?>.</p><?php endif; ?>
  </section>
</form>
<section class="a-card">
  <h2>Без API — таблицей</h2>
  <p>Скачайте из личного кабинета Ozon или Wildberries выгрузку товаров (Excel) и загрузите её: «Товары» → <a href="/admin/products/import">«Загрузить таблицу»</a>. Ссылки построятся по колонкам «SKU» (Ozon) и «Артикул WB», цена — из «Предельной цены» или «Цены». У товаров, которые уже есть на сайте, названия не меняются.</p>
  <p class="a-hint">Авито: ссылку вставьте в карточке товара («Цена и где купить»). Открытого API для этого у Авито нет.</p>
</section>
<?php
a_foot();
