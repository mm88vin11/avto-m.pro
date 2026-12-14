<?php
/** Товары → Маркетплейсы: ключи API Ozon и Wildberries, проверка и подгрузка ссылок, цен и наличия по артикулу. */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once APP_DIR . '/lib/marketplace.php';

if (isset($_GET['pending_market'], $_GET['pending_id'])) {
  if (!is_owner()) not_found();
  $market = (string)$_GET['pending_market'];
  $id = (string)$_GET['pending_id'];
  $row = q_one('SELECT payload,fetched_at FROM mp_pending_cards WHERE market=? AND external_id=?', [$market, $id]);
  if (!$row) not_found();
  while (ob_get_level()) ob_end_clean();
  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="marketplace-product.json"');
  header('Cache-Control: no-store');
  echo json_encode(['market' => $market, 'id' => $id, 'fetched_at' => $row['fetched_at']] + json_decode($row['payload'], true),
    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
  exit;
}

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
  if ($act==='queue_all_shops') {
    $count=shop_queue_all();
    flash('Магазинов в очереди на полный импорт — '.$count.'. Задания на восстановление удалённых товаров оставлены без изменений.');
    redirect('/admin/products/mp#card-content');
  }
  if (in_array($act,['content_queue','content_ymarket','content_options'],true)) {
    setting_save('mp_content_auto', isset($_POST['content_auto']));
    if ($act !== 'content_options') setting_save('mp_content_requested', ['id'=>bin2hex(random_bytes(8)), 'restore_deleted'=>!empty($_POST['restore_deleted']), 'source'=>$act === 'content_ymarket' ? 'ymarket' : '']);
    flash($act !== 'content_options' ? 'Импорт поставлен в очередь. Результат появится здесь после обработки.' : 'Настройка импорта сохранена.');
    redirect('/admin/products/mp#card-content');
  }
  if ($act === 'save' || $act === 'check' || $act === 'sync') {
    $new = $cfg;
    foreach (['ozon_client_id', 'ozon_api_key', 'wb_token', 'ymarket_business_id', 'ymarket_token'] as $k) {
      if (!array_key_exists($k, $_POST)) continue;
      $v = trim((string)$_POST[$k]);
      if ($v === '••••••') continue;                 // ключ не меняли — оставляем сохранённый
      if (preg_match('~[\x00-\x1f\x7f]~', $v) || ($k === 'ymarket_business_id' && $v !== '' && !preg_match('~^[1-9][0-9]{0,15}$~D', $v))) {
        flash('Проверьте ID кабинета и ключи API.', 'err');
        redirect('/admin/products/mp');
      }
      $new[$k] = $v;
    }
    $new['links'] = ($_POST['links'] ?? '') === 'all' ? 'all' : 'empty';
    unset($new['price']);
    if (isset($_POST['wb_regular_present'])) $new['wb_regular'] = !empty($_POST['wb_regular']) ? '1' : '0';
    $new['promotion'] = !empty($_POST['promotion']) ? '1' : '0';
    $new['stock'] = !empty($_POST['stock']) ? '1' : '0';
    $new['auto'] = !empty($_POST['auto']) ? '1' : '0';
    foreach(shop_list('mp') as $id=>$name) {
      if ($id===shop_id('mp')) continue;
      $other=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',[$id?"shop.$id.mp_api":"mp_api"]),true);
      foreach (['ozon_client_id'=>'Ozon','ymarket_business_id'=>'Яндекс Маркет','wb_token'=>'WB'] as $key=>$market) {
        if ($new[$key]!=='' && $new[$key]===($other[$key]??'')) {
          flash($market.' уже подключён к другому магазину. Проверьте выбранный кабинет.','err');
          redirect('/admin/products/mp');
        }
      }
    }
    foreach(['ozon_client_id','ymarket_business_id'] as $key) {
      if (!empty($cfg[$key]) && $new[$key]!==$cfg[$key] && $new[$key]!=='') {
        flash('Для другого ID продавца добавьте магазин. Старые настройки сохранены.','err');
        redirect('/admin/products/mp');
      }
    }
    if (isset($_POST['creation_options'])) {
      $new['create_other']=!empty($_POST['create_other']);
      $new['ozon_regular']=!empty($_POST['ozon_regular'])?'1':'0';
    }
    setting_save('mp_api', $new);
    if ($act === 'save') {
      $changed=array_diff_assoc(array_intersect_key($new,array_flip(['ozon_client_id','ozon_api_key','wb_token','ymarket_business_id','ymarket_token','create_other'])),$cfg);
      if ($changed && ($new['wb_token'] || $new['ozon_api_key'] || $new['ymarket_token']) && setting_raw('mp_content_auto')!==false) {
        setting_save('mp_content_requested',['id'=>bin2hex(random_bytes(8)),'restore_deleted'=>false,'source'=>'']);
        flash('Настройки сохранены. Импорт добавлен в очередь этого магазина.');
      } else flash('Настройки сохранены.');
      redirect('/admin/products/mp');
    }
    $cfg = $new;
    $report = mp_sync($act === 'check', admin_user()['name'] ?? 'Маркетплейсы');
    if ($act === 'sync') flash($report['errors'] && !$report['matched'] ? 'Не получилось — подробности ниже.' : 'Готово: обновлено товаров — ' . count($report['changed']) . '.', $report['errors'] && !$report['matched'] ? 'err' : 'ok');
  }
}
$last = setting_raw('mp_api_last');
$mask = fn($v) => $v === '' ? '' : '••••••';
$priceStatus = [];
$publishedProducts=array_column(q_all('SELECT id,sku,wb_url,ozon_url FROM products WHERE published=1'),null,'id');
product_links_load($publishedProducts);

foreach (shop_prices(setting_raw('mp_display_prices') ?: [],shop_id('mp')) as $code=>$snapshot) {
  $prices=[];
  foreach($publishedProducts as $p) {
    if (($p['market_shops'][$code]??0)!==shop_id('mp')) continue;
    $pair=mp_price_snapshot_pair($snapshot,$p,$code);
    if ($pair) $prices[]=$pair;
  }
  $priceStatus[$code] = ['at'=>(int)($snapshot['at'] ?? 0),'buyer'=>count(array_filter($prices, fn($x)=>mp_buyer_price($x) !== null)),'promotion'=>count(array_filter($prices, fn($x)=>mp_promotion_price($x) !== null)),'count'=>count($prices)];
}
$labels = ['wb_url' => 'ссылка WB', 'ozon_url' => 'ссылка Ozon', 'price_from' => 'стоимость', 'stock' => 'наличие'];
a_head('Маркетплейсы', '/products'); echo shop_panel('mp');
?>
<div class="a-page-head"><div><a class="a-back" href="/admin/products"><?= a_icon('arrow-left') ?>Товары</a><h1>Маркетплейсы</h1>
  <p class="a-muted">Подгрузка ссылок, цен и наличия с Ozon и Wildberries по API, цены Яндекс Маркета и кнопки площадок на сайте. Wildberries: связь только по артикулу WB (nmID) или точной ссылке на карточку. Артикул продавца обновляется отдельно, внутренний артикул сайта не меняется. Ozon использует собственные правила привязки.</p></div>
  <div class="a-head-btns"><a class="a-btn a-btn-ghost" href="#stores"><?= a_icon('bag') ?><span>Кнопки площадок</span></a></div></div>

<?php if ($priceStatus): ?>
<section class="a-card">
  <h2>Проверка цен площадок</h2>
  <?php
    $wbMissing=[];
    $wbSnapshot=shop_prices(setting_raw('mp_display_prices') ?: [],shop_id('mp'))['wb'] ?? [];
    foreach ($publishedProducts as $entry) {
      if (($entry['market_shops']['wb']??0)!==shop_id('mp')) continue;
      $nm=mp_wb_product_nm($entry);
      if ($nm!=='' && empty($wbSnapshot['items'][$wbSnapshot['listing_skus'][$nm] ?? $nm]['current'])) $wbMissing[]=$entry;
    }
  ?>
  <?php if ($wbMissing): ?>
    <details class="a-details"><summary>WB не вернул свежую цену · <?= count($wbMissing) ?></summary>
      <p class="a-hint">Проверьте привязку по номеру WB. На сайте может использоваться предыдущая или ручная цена. При следующем обновлении сайт снова запросит недостающие цены.</p>
      <ul class="import-results"><?php foreach ($wbMissing as $entry): ?>
        <li><a href="/admin/products/<?= (int)$entry['id'] ?>"><?= h($entry['sku']) ?></a> · WB <?= h(mp_wb_product_nm($entry)) ?></li>
      <?php endforeach; ?></ul>
    </details>
  <?php endif; ?>
  <?php foreach ($priceStatus as $code=>$st): ?>
    <p><b><?= h(marketplaces_all()[$code]['name'] ?? $code) ?></b> · <?= $st['buyer'] ?> цен покупателя, <?= $st['promotion'] ?> цен со скидкой продавца, <?= $st['count']-$st['buyer']-$st['promotion'] ?> обычных цен из <?= $st['count'] ?> полученных. Обновлено <?= h(date('d.m H:i',$st['at'])) ?>.</p>
  <?php endforeach; ?>
  <p class="a-hint">В первую очередь используется цена покупателя. Для остальных позиций можно включить цены продавца WB, в том числе без скидки, и акционные цены Ozon. Цены с картой также можно подтвердить вручную или загрузить из таблицы.</p>
</section>
<?php endif; ?>

<?php if ($report): ?>
<section class="a-card<?= $report['errors'] ? ' a-warn' : '' ?>">
  <h2><?= $report['dry'] ? 'Проверка: что поменяется' : 'Результат подгрузки' ?></h2>
  <ul class="a-mini">
    <?php if ($report['ozon'] !== null): ?><li>Ozon: товаров у продавца — <b><?= (int)$report['ozon'] ?></b></li><?php endif; ?>
    <?php if ($report['wb'] !== null): ?><li>Wildberries: карточек — <b><?= (int)$report['wb'] ?></b></li><?php endif; ?>
    <li>Сопоставлено с товарами сайта — <b><?= (int)$report['matched'] ?></b>; <?= $report['dry'] ? 'изменится' : 'обновлено' ?> — <b><?= count($report['changed']) ?></b></li>
    <?php foreach ($report['errors'] as $e): ?><li class="a-err"><?= h($e) ?></li><?php endforeach; ?>
  </ul>
  <?php if (!empty($report['wb_renamed'])): ?><details class="a-details" open><summary>Изменения артикулов продавца WB: <?= count($report['wb_renamed']) ?></summary><p>Связь с товаром сохранена по nmID. Внутренние артикулы не изменяются.</p><ul class="import-results"><?php foreach ($report['wb_renamed'] as $r): ?><li><a href="/admin/products/<?= (int)$r['id'] ?>">WB <?= h($r['nmID']) ?></a> · <?= h($r['from']) ?> → <?= h($r['to']) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
  <?php if ($report['changed']): ?>
  <table class="a-table a-table-compact"><thead><tr><th>Артикул</th><th>Товар</th><th>Что</th></tr></thead><tbody>
    <?php foreach (array_slice($report['changed'], 0, 200) as $c): ?><tr><td><a href="/admin/products/<?= (int)$c['id'] ?>"><?= h($c['sku']) ?></a></td><td><?= h($c['name']) ?></td><td><?= h(implode(', ', array_map(fn($k) => $labels[$k] ?? $k, array_keys($c['fields'])))) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php foreach ($report['missing'] as $mp => $list): ?>
    <details class="a-details"><summary>Есть на <?= $mp === 'wb' ? 'Wildberries' : 'Ozon' ?>, но нет на сайте — <?= count($list) ?></summary><p class="a-muted"><?= h(implode(', ', array_slice($list, 0, 300))) ?></p><p class="a-hint">Для публикации новых товаров с названием и фото запустите импорт в блоке «Фото, описание и характеристики».</p></details>
  <?php endforeach; ?>
  <?php if ($report['dry'] && ($report['changed'] || !empty($report['wb_renamed']))): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sync">
    <?php foreach (['links'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($cfg[$k]) ?>"><?php endforeach; ?><?php if (($cfg['promotion'] ?? '1') === '1'): ?><input type="hidden" name="promotion" value="1"><?php endif; ?><?php if ($cfg['stock'] === '1'): ?><input type="hidden" name="stock" value="1"><?php endif; ?><?php if ($cfg['auto'] === '1'): ?><input type="hidden" name="auto" value="1"><?php endif; ?>
    <?php foreach (['ozon_client_id', 'ozon_api_key', 'wb_token', 'ymarket_business_id', 'ymarket_token'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($mask($cfg[$k])) ?>"><?php endforeach; ?>
    <button class="a-btn a-btn-primary" type="submit">Применить эти изменения</button></form><?php endif; ?>
</section>
<?php endif; ?>

<?php if (is_owner()): $contentLast = setting_raw('mp_content_last'); ?>
<section class="a-card" id="card-content">
  <h2>Фото, описание и характеристики</h2>
  <p>Новые запчасти загружаются из Wildberries, Ozon и Яндекс Маркета. Создание товаров из Ozon и Яндекс Маркета можно отключить в настройках ключей. Для существующих товаров загружаются доступные характеристики, фото, коды и документы. Цены обновляются отдельно по подключённым площадкам.</p>
  <form method="post">
    <?= csrf_field() ?>
    <?= a_check('content_auto', 'Загружать ежедневно', setting_raw('mp_content_auto') !== false, 'Используются сохранённые ниже ключи.') ?>
    <button class="a-btn a-btn-soft" name="action" value="content_options">Сохранить расписание</button>
    <?= a_check('restore_deleted', 'Восстановить ранее удалённые товары', !(int)q_val('SELECT COUNT(*) FROM products'), 'Вернёт подходящие карточки из подключённых кабинетов. Без этой галочки удалённые позиции остаются исключены из импорта.') ?>
    <button class="a-btn a-btn-primary" name="action" value="content_queue">Запустить импорт товаров</button>
    <?php if ($cfg['ymarket_token'] && $cfg['ymarket_business_id']): ?><button class="a-btn a-btn-soft" name="action" value="content_ymarket">Сверить Яндекс Маркет</button><?php endif; ?>
  </form>
  <?php if(count(shop_list('mp'))>1): ?>
    <form method="post" class="a-btns"><?= csrf_field() ?>
      <button class="a-btn a-btn-soft" name="action" value="queue_all_shops">Запустить импорт всех магазинов</button>
    </form>
    <p class="a-hint">Сохранённые подключения обработаются по очереди. Для автоматической выгрузки в Авито включите «Весь каталог» в настройках нужного кабинета.</p>
  <?php endif; ?>
  <?php if (setting_raw('mp_content_requested')): ?><p>Импорт в очереди. Он начнётся при следующем запуске планировщика хостинга.</p><?php endif; ?>
  <?php if ($contentLast): ?><p>Последняя обработка · <?= h($contentLast['at']) ?></p>
  <?php if (isset($contentLast['photo_scan']['ready'])): ?><p>Снимков сравнено при импорте: <?= (int)$contentLast['photo_scan']['ready'] ?>.</p><?php endif; ?>
  <?php if (!empty($contentLast['errors'])): ?><details class="a-details" open><summary>Ошибки API и частичные ответы</summary><ul class="import-results"><?php foreach ($contentLast['errors'] as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
  <?php if (!empty($contentLast['conflicts'])): ?><details class="a-details" open><summary>Конфликты привязки: <?= count($contentLast['conflicts']) ?></summary><p>Сверьте карточку на площадке и ссылки товаров в админке. Спорные привязки пропущены.</p><ul class="import-results"><?php foreach ($contentLast['conflicts'] as $conflict): ?><li><?= h($conflict) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
  <?php foreach ($contentLast['sources'] as $name => $st): ?><p><?= h($name) ?> · получено <?= (int)($st['received'] ?? 0) ?>, вне ассортимента <?= (int)($st['excluded'] ?? 0) ?><?php if (!empty($st['unmapped'])): ?>, без ссылки от Маркета <?= (int)$st['unmapped'] ?><?php endif; ?>, совпало <?= (int)$st['matched'] ?>, сменили артикул на площадке <?= (int)($st['rename'] ?? 0) ?>, создано <?= (int)($st['created'] ?? 0) ?>, восстановлено <?= (int)($st['restored'] ?? 0) ?>, пропущено как удалённые <?= (int)($st['deleted_skipped'] ?? 0) ?>, пропущено без названия или фото <?= (int)($st['incomplete'] ?? 0) ?>, изменено <?= (int)$st['changed'] ?>. Товаров с добавленными фото — <?= (int)$st['photos'] ?>, описанием — <?= (int)$st['description'] ?>, характеристиками — <?= (int)$st['attrs'] ?>, обновлёнными данными площадки — <?= (int)($st['facts'] ?? 0) ?>.</p><?php endforeach; ?>
  <?php if (!empty($contentLast['excluded_examples'])): ?>
    <details class="a-details"><summary>Категории и примеры пропущенных предложений</summary>
      <?php foreach ($contentLast['excluded_examples'] as $source=>$groups): ?><h3><?= h($source) ?></h3>
        <ul class="import-results"><?php foreach ($groups as $category=>$item): ?><li><?= h($category) ?> · <?= (int)$item['count'] ?><small><?= h($item['example']) ?></small></li><?php endforeach; ?></ul>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
  <?php foreach (['ozon'=>'Ozon','ymarket'=>'Яндекс Маркет'] as $code=>$label): if ($unlinked = ($contentLast['unlinked_'.$code] ?? [])): ?>
    <details class="a-details"><summary><?= h($label) ?> · предложения без привязки · <?= count($unlinked) ?></summary>
      <p>Если товар уже есть на сайте, сверьте артикул или вставьте точную ссылку в его карточку.</p>
      <ul class="import-results"><?php foreach ($unlinked as $item): ?><li><?= h($item['name']) ?><small><?= h($item['sku']) ?><?php if ($item['url'] && mp_link_ok($item['url'],$code)): ?> · <a href="<?= h($item['url']) ?>" target="_blank" rel="noopener">Открыть на площадке</a><?php endif; ?><?php if (is_owner() && !empty($item['external_id'])): ?> · <a href="/admin/products/mp?pending_market=<?= h(rawurlencode($code)) ?>&amp;pending_id=<?= h(rawurlencode($item['external_id'])) ?>">Скачать ответ API</a><?php endif; ?></small></li><?php endforeach; ?></ul>
    </details>
  <?php endif; endforeach; ?>
  <?php if (isset($contentLast['new_products'])): $added=$contentLast['new_products']; ?>
    <details class="a-details"><summary>Добавлено новых товаров: <?= count($added) ?></summary>
      <?php if (!$added): ?><p>В этом запуске новых товаров не появилось.</p><?php else: ?>
        <ul class="import-results"><?php foreach ($added as $item): ?><li><a href="/admin/products/<?= (int)$item['id'] ?>"><?= h($item['name']) ?></a><small><?= h($item['sku']) ?> · <?= h($item['source']) ?></small></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </details>
  <?php endif; ?>
  <?php foreach (array_slice($contentLast['errors'],0,12) as $error): ?><p class="a-err"><?= h($error) ?></p><?php endforeach; endif; ?>
</section>
<?php endif; ?>

<?php $linkConflicts = ($report ?? $last)['conflicts'] ?? []; ?>
<?php if ($linkConflicts): ?><details class="a-card a-details" open><summary>Конфликты при синхронизации ссылок: <?= count($linkConflicts) ?></summary><ul class="import-results"><?php foreach ($linkConflicts as $conflict): ?><li><?= h($conflict) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
<form class="a-grid2" method="post" data-dirty-guard>
  <?= csrf_field() ?>
  <section class="a-card">
    <h2>Ozon</h2>
    <p class="a-step-hint">Личный кабинет Ozon → «Настройки» → «Seller API» → «Сгенерировать ключ». Для товаров и цен — Product read-only. Для названий характеристик — Description Category. Actions read-only даёт доступ к чтению акций. Цена Ozon Карты отдельной ролью не выдаётся.</p>
    <?= a_field('ozon_client_id', 'Client ID', $cfg['ozon_client_id'], ['optional' => true, 'attrs' => ' autocomplete="off" inputmode="numeric"']) ?>
    <?= a_field('ozon_api_key', 'API-ключ', $mask($cfg['ozon_api_key']), ['type' => 'password', 'optional' => true, 'attrs' => ' autocomplete="new-password"', 'hint' => 'Сохранённый ключ не показываем. Чтобы заменить — вставьте новый.']) ?>
    <h2 class="a-sub">Wildberries</h2>
    <p class="a-step-hint">Личный кабинет WB → «Настройки» → «Доступ к API» → новый токен с доступом «Контент», «Цены и скидки», «Статистика», режим «Только чтение».</p>
    <?= a_field('wb_token', 'Токен', $mask($cfg['wb_token']), ['type' => 'password', 'optional' => true, 'attrs' => ' autocomplete="new-password"']) ?>
    <h2 class="a-sub">Яндекс Маркет</h2>
    <p class="a-step-hint">Укажите ID бизнеса и API-ключ с чтением каталога и цен. Импорт добавляет фото, данные и ссылки. Цены продавца сохраняются при смене магазина.</p>
    <?= a_field('ymarket_business_id', 'ID кабинета', $cfg['ymarket_business_id'], ['optional'=>true,'attrs'=>' inputmode="numeric"']) ?>
    <?= a_field('ymarket_token', 'API-ключ', $mask($cfg['ymarket_token']), ['type'=>'password','optional'=>true,'attrs'=>' autocomplete="new-password"']) ?>
    <p class="a-hint">Ключи видит и меняет только владелец. На сайт и в письма они не попадают.</p>
  </section>
  <section class="a-card">
    <h2>Что подгружать</h2>
    <?= a_field('links', 'Ссылки на карточки', $cfg['links'], ['type' => 'select', 'options' => ['empty' => 'Только там, где ссылки нет', 'all' => 'Обновлять все ссылки']]) ?>
    <p class="a-hint">Товары, фото, ссылки и последние полученные цены хранятся на сайте. Очистка или смена ключа их не удаляет. Новый ответ обновляет данные сопоставленных карточек. Источник цены и дополнительная скидка настраиваются в списке товаров.</p>
    <input type="hidden" name="wb_regular_present" value="1">
    <?= a_check('wb_regular', 'Использовать обычную цену WB без скидки', ($cfg['wb_regular'] ?? '1') === '1', 'Если витрина недоступна, брать обычную цену из API продавца WB. Это влияет на расчёт цены сайта и Авито.') ?>
    <?= a_check('promotion', 'Использовать цены со скидкой продавца', ($cfg['promotion'] ?? '1') === '1', 'Если цены покупателя нет, использовать подтверждённую скидку продавца Ozon или WB.') ?>
    <?= a_check('stock', 'Наличие с маркетплейсов', $cfg['stock'] === '1', 'Есть остаток на складе маркетплейса — «В наличии», нет — «Под заказ».') ?>
    <input type="hidden" name="creation_options" value="1">
    <?= a_check('ozon_regular','Использовать цену продавца Ozon', ($cfg['ozon_regular']??'1')==='1','Если площадка не вернула цену покупателя.') ?>
    <?= a_check('create_other','Создавать новые товары также из Ozon и Яндекс Маркета', !empty($cfg['create_other']), 'Для автозапчастей с фото, названием и артикулом. Спорные совпадения остаются в отчёте.') ?>
    <?= a_check('auto', 'Обновлять каждый день автоматически', $cfg['auto'] === '1', 'Работает вместе с ежедневной резервной копией (планировщик на хостинге, docs/DEPLOY.md).') ?>
    <div class="a-btns">
      <button class="a-btn a-btn-soft" type="submit" name="action" value="save">Сохранить</button>
      <button class="a-btn a-btn-soft" type="submit" name="action" value="check"><?= a_icon('search') ?>Проверить, что поменяется</button>
      <button class="a-btn a-btn-primary" type="submit" name="action" value="sync">Обновить цены и ссылки</button>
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
