<?php
/** Товары → Маркетплейсы: ключи API Ozon и Wildberries, проверка и подгрузка ссылок, цен и наличия по артикулу. */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once APP_DIR . '/lib/marketplace.php';

$cfg = mp_api_settings();
$report = null;
if (a_require_post()) {
  $act = $_POST['action'] ?? '';
  /* --- кнопки площадок: название, цвет, логотип, домены, порядок, вкл/выкл; своя площадка --- */
  if ($act === 'stores_save' || $act === 'store_delete') {
    if ($act === 'store_delete') {
      $sid = (int)($_POST['store_id'] ?? 0);
      $row = q_one('SELECT * FROM marketplaces WHERE id = ?', [$sid]);
      if ($row && !$row['builtin']) { q('DELETE FROM marketplaces WHERE id = ?', [$sid]); flash('Площадка «' . h($row['name']) . '» удалена вместе со ссылками товаров на неё.'); }
      else flash('Встроенную площадку нельзя удалить — её можно выключить.', 'err');
      redirect('/admin/products/mp#stores');
    }
    $shopUrls=setting_raw('shop_urls') ?: [];
    $storeCodes = array_column(marketplaces_all(),'code','id');
    foreach ((array)($_POST['store'] ?? []) as $sid=>$store) {
      if (!isset($store['shop_url'])) continue;
      $url=trim($store['shop_url']);
      if ($url!=='' && !marketplace_shop_url_ok($url,$storeCodes[(int)$sid] ?? '')) {
        flash('Укажите прямую HTTPS-ссылку на магазин продавца, а не на товар или поиск.','err'); redirect('/admin/products/mp#stores');
      }
      $shopUrls[(int)$sid]=$url;
    }
    setting_save('shop_urls',$shopUrls);
    $n = 0;
    foreach ((array)($_POST['store'] ?? []) as $sid => $r) {
      $name = trim(mb_substr((string)($r['name'] ?? ''), 0, 40));
      $color = mp_color_ok($r['color'] ?? '') ? strtolower($r['color']) : '#0a5cff';
      $doms = implode(', ', array_filter(array_map(fn($x) => strtolower(preg_replace('~^https?://|/.*$~', '', trim($x))), list_split((string)($r['domains'] ?? '')))));
      $row = ['name' => $name, 'color' => $color, 'domains' => $doms, 'logo_id' => (int)($r['logo_id'] ?? 0) ?: null, 'sort' => (int)($r['sort'] ?? 0), 'active' => !empty($r['active']) ? 1 : 0];
      if ($sid === 'new') {
        if ($name === '') continue;
        $code = slugify($name); $base = $code; $k = 2;
        while (q_val('SELECT id FROM marketplaces WHERE code = ?', [$code])) $code = $base . '-' . $k++;
        q_ins('marketplaces', array_merge($row, ['code' => $code, 'builtin' => 0, 'sort' => (int)q_val('SELECT COALESCE(MAX(sort), 0) + 10 FROM marketplaces'), 'active' => 1]));
        $n++;
      } elseif ($name !== '') { q_upd('marketplaces', $row, (int)$sid); $n++; }
    }
    version_add('marketplaces', 'all', q_all('SELECT * FROM marketplaces'), 'publish', 'Кнопки площадок');
    flash('Кнопки площадок сохранены — уже на сайте.');
    redirect('/admin/products/mp#stores');
  }
  if (!is_owner()) { flash('Ключи маркетплейсов меняет только владелец.', 'err'); redirect('/admin/products/mp'); }
  if ($act === 'content_queue' || $act === 'content_options') {
    setting_save('mp_content_auto', isset($_POST['content_auto']));
    if ($act === 'content_queue') setting_save('mp_content_requested', bin2hex(random_bytes(8)));
    flash($act === 'content_queue' ? 'Импорт поставлен в очередь. Результат появится здесь после обработки.' : 'Настройка импорта сохранена.');
    redirect('/admin/products/mp#card-content');
  }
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
$priceStatus = [];
$publishedSku = array_fill_keys(array_column(q_all('SELECT sku FROM products WHERE published=1'),'sku'),true);
foreach (setting_raw('mp_display_prices') ?: [] as $code=>$snapshot) {
  $prices = array_intersect_key($snapshot['items'] ?? [],$publishedSku);
  $priceStatus[$code] = ['at'=>(int)($snapshot['at'] ?? 0),'display'=>count(array_filter($prices,fn($x)=>($x['kind'] ?? '')==='display')),'count'=>count($prices)];
}
$labels = ['wb_url' => 'ссылка WB', 'ozon_url' => 'ссылка Ozon', 'price_from' => 'стоимость', 'stock' => 'наличие'];
a_head('Маркетплейсы', '/products');
?>
<div class="a-page-head"><div><a class="a-back" href="/admin/products"><?= a_icon('arrow-left') ?>Товары</a><h1>Маркетплейсы</h1>
  <p class="a-muted">Подгрузка ссылок, цен и наличия с Ozon и Wildberries по API и кнопки площадок на сайте. Товары связываются по артикулу: артикул на сайте = артикул продавца на маркетплейсе.</p></div>
  <div class="a-head-btns"><a class="a-btn a-btn-ghost" href="#stores"><?= a_icon('bag') ?><span>Кнопки площадок</span></a></div></div>

<?php if ($priceStatus): ?>
<section class="a-card">
  <h2>Проверка цен площадок</h2>
  <?php foreach ($priceStatus as $code=>$st): ?>
    <p><b><?= h(marketplaces_all()[$code]['name'] ?? $code) ?></b> · <?= $st['display'] ?> цен витрины, <?= $st['count']-$st['display'] ?> цен продавца. Получено <?= h(date('d.m H:i',$st['at'])) ?>.</p>
  <?php endforeach; ?>
  <p class="a-hint">Цены продавца остаются в админке. Публичная цена зависит от региона, а личные скидки видны в аккаунте покупателя.</p>
</section>
<?php endif; ?>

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
    <details class="a-details"><summary>Есть на <?= $mp === 'wb' ? 'Wildberries' : 'Ozon' ?>, но нет на сайте — <?= count($list) ?></summary><p class="a-muted"><?= h(implode(', ', array_slice($list, 0, 300))) ?></p><p class="a-hint">Для публикации новых товаров с названием и фото запустите импорт в блоке «Фото, описание и характеристики».</p></details>
  <?php endforeach; ?>
  <?php if ($report['dry'] && $report['changed']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sync">
    <?php foreach (['links', 'price'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($cfg[$k]) ?>"><?php endforeach; ?><?php if ($cfg['stock'] === '1'): ?><input type="hidden" name="stock" value="1"><?php endif; ?><?php if ($cfg['auto'] === '1'): ?><input type="hidden" name="auto" value="1"><?php endif; ?>
    <?php foreach (['ozon_client_id', 'ozon_api_key', 'wb_token'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($mask($cfg[$k])) ?>"><?php endforeach; ?>
    <button class="a-btn a-btn-primary" type="submit">Применить эти изменения</button></form><?php endif; ?>
</section>
<?php endif; ?>

<?php if (is_owner()): $contentLast = setting_raw('mp_content_last'); ?>
<section class="a-card" id="card-content">
  <h2>Фото, описание и характеристики</h2>
  <p>Новые артикулы с названием и фото публикуются сразу. В существующие галереи добавляются недостающие снимки. Описания и характеристики заполняются по свободным полям. Товары с черновиками пропускаются. Сначала проверяется Wildberries, затем Ozon.</p>
  <form method="post">
    <?= csrf_field() ?>
    <?= a_check('content_auto', 'Загружать ежедневно', setting_raw('mp_content_auto') !== false, 'Используются сохранённые ниже ключи.') ?>
    <button class="a-btn a-btn-soft" name="action" value="content_options">Сохранить расписание</button>
    <button class="a-btn a-btn-primary" name="action" value="content_queue">Запустить импорт</button>
  </form>
  <?php if (setting_raw('mp_content_requested')): ?><p>Запрос принят планировщиком. Обновите страницу через несколько минут.</p><?php endif; ?>
  <?php if ($contentLast): ?><p>Последняя обработка · <?= h($contentLast['at']) ?></p>
  <?php foreach ($contentLast['sources'] as $name => $st): ?><p><?= h($name) ?> · совпало <?= (int)$st['matched'] ?>, создано <?= (int)($st['created'] ?? 0) ?>, пропущено без названия или фото <?= (int)($st['incomplete'] ?? 0) ?>, изменено <?= (int)$st['changed'] ?>. Товаров с добавленными фото — <?= (int)$st['photos'] ?>, описанием — <?= (int)$st['description'] ?>, характеристиками — <?= (int)$st['attrs'] ?>.</p><?php endforeach; ?>
  <?php foreach (array_slice($contentLast['errors'],0,12) as $error): ?><p class="a-err"><?= h($error) ?></p><?php endforeach; endif; ?>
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
<form class="a-card" id="stores" method="post" data-dirty-guard>
  <?= csrf_field() ?>
  <h2>Кнопки площадок</h2><p class="a-hint">На главной отображаются площадки с прямой ссылкой на ваш магазин.</p>
  <p class="a-step-hint">Какие кнопки «Купить на …» показывать в карточках товаров. Цвет кнопки — ваш, текст на ней сам станет тёмным или белым, чтобы читался. Логотип — квадратная картинка (PNG с прозрачным фоном или JPG). Выключенная площадка пропадает с сайта, ссылки товаров на неё сохраняются. «Домены» — с каких адресов принимать ссылки (пусто — любые https).</p>
  <div class="a-stores">
    <div class="a-store a-store-h"><span>Логотип</span><span>Название и домены</span><span>Цвет</span><span>Порядок</span><span>Показывать</span><span></span></div>
    <?php foreach (marketplaces_all() as $code => $m): $cnt = (int)q_val('SELECT COUNT(*) FROM product_links WHERE mp_id = ?', [$m['id']]); ?>
    <div class="a-store">
      <div class="a-store-logo"><?= a_photo_pick('store[' . (int)$m['id'] . '][logo_id]', (int)$m['logo_id'], 'Логотип','512 × 512') ?></div>
      <div class="a-store-main">
        <input name="store[<?= (int)$m['id'] ?>][name]" value="<?= h($m['name']) ?>" aria-label="Название" required maxlength="40">
        <input name="store[<?= (int)$m['id'] ?>][domains]" value="<?= h($m['domains']) ?>" aria-label="Домены" placeholder="market.yandex.ru">
        <input name="store[<?= (int)$m['id'] ?>][shop_url]" type="url" aria-label="Ссылка на магазин" placeholder="Прямая ссылка на магазин продавца" value="<?= h((setting_raw('shop_urls') ?: [])[$m['id']] ?? '') ?>">
        <small class="a-muted">Ссылок у товаров: <?= $cnt ?><?= $m['builtin'] ? ' · встроенная' : '' ?></small>
      </div>
      <label class="a-store-color"><input type="color" name="store[<?= (int)$m['id'] ?>][color]" value="<?= h($m['color']) ?>" aria-label="Цвет кнопки"><span class="btn btn-mp a-store-prev" style="--mp:<?= h($m['color']) ?>;--mp-ink:<?= h(mp_ink($m['color'])) ?>"><?= h($m['name']) ?></span></label>
      <input class="a-store-sort" name="store[<?= (int)$m['id'] ?>][sort]" value="<?= (int)$m['sort'] ?>" inputmode="numeric" aria-label="Порядок">
      <label class="a-switch a-switch-sm"><input type="checkbox" name="store[<?= (int)$m['id'] ?>][active]" value="1"<?= $m['active'] ? ' checked' : '' ?>><span class="a-sw"></span><span class="a-sr-m">Показывать</span></label>
      <?php if (!$m['builtin']): ?><button class="a-icon-btn" type="submit" name="action" value="store_delete" formnovalidate onclick="this.form.querySelector('[name=store_id]').value='<?= (int)$m['id'] ?>'" data-confirm="Удалить площадку «<?= h($m['name']) ?>»? Ссылки товаров на неё тоже удалятся." aria-label="Удалить"><?= a_icon('trash') ?></button><?php else: ?><span></span><?php endif; ?>
    </div>
    <?php endforeach; ?>
    <div class="a-store a-store-new">
      <div class="a-store-logo"><?= a_photo_pick('store[new][logo_id]', 0, 'Логотип','512 × 512') ?></div>
      <div class="a-store-main"><input name="store[new][name]" placeholder="Новая площадка: например, Мегамаркет" aria-label="Название новой площадки" maxlength="40"><input name="store[new][domains]" placeholder="megamarket.ru" aria-label="Домены новой площадки"></div>
      <label class="a-store-color"><input type="color" name="store[new][color]" value="#0a5cff" aria-label="Цвет кнопки"></label>
      <span></span><span></span><span></span>
    </div>
  </div>
  <input type="hidden" name="store_id" value="">
  <div class="a-bar"><button class="a-btn a-btn-primary" type="submit" name="action" value="stores_save">Сохранить кнопки</button></div>
</form>

<section class="a-card">
  <h2>Без API — таблицей</h2>
  <p>Скачайте из личного кабинета Ozon или Wildberries выгрузку товаров (Excel) и загрузите её: «Товары» → <a href="/admin/products/import">«Загрузить таблицу»</a>. Ссылки построятся по колонкам «SKU» (Ozon) и «Артикул WB», цена — из «Предельной цены» или «Цены». У товаров, которые уже есть на сайте, названия не меняются.</p>
  <p class="a-hint">Авито, Яндекс Маркет и свои площадки: ссылку вставьте в карточке товара («Цена и где купить») или таблицей — столбец «Ссылка Название площадки».</p>
</section>
<?php
a_foot();
