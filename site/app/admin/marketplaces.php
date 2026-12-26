<?php
/** Настройки продавца, права доступа, расписание и результаты импорта. */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once APP_DIR . '/lib/marketplace.php';

if (isset($_GET['pending_market'], $_GET['pending_id'])) {
  if (!is_owner()) not_found();
  $market = (string)$_GET['pending_market'];
  $id = (string)$_GET['pending_id'];
  $shop = shop_id('mp');
  if ($shop ? !str_starts_with($id, 'shop-'.$shop.':') : preg_match('~^shop-[0-9]+:~', $id)) not_found();
  $row = q_one('SELECT payload,fetched_at FROM mp_pending_cards WHERE market=? AND external_id=?', [$market, $id]);
  if (!$row) not_found();
  $data = json_decode($row['payload'], true);
  if (!is_array($data) || (int)($data['shop_id'] ?? 0) !== $shop) not_found();
  while (ob_get_level()) ob_end_clean();
  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="marketplace-product.json"');
  header('Cache-Control: no-store');
  echo json_encode(['market' => $market, 'id' => $data['external_id'] ?? $id, 'fetched_at' => $row['fetched_at']] + $data,
    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
  exit;
}

try {
  $cfg = mp_api_settings();
} catch (RuntimeException $e) {
  flash(is_owner() ? h($e->getMessage()) : 'Не удалось прочитать настройки магазина. Обратитесь к владельцу.', 'err');
  a_head('Маркетплейсы', '/products/mp');
  echo '<div class="a-page-head"><h1>Маркетплейсы</h1></div>', shop_panel('mp');
  a_foot();
  return;
}
$configuredMarkets = static function (array $settings): array {
  $markets = [];
  if (!empty($settings['wb_token'])) $markets['wb'] = 'Wildberries';
  if (!empty($settings['ozon_client_id']) && !empty($settings['ozon_api_key'])) $markets['ozon'] = 'Ozon';
  if (!empty($settings['ymarket_business_id']) && !empty($settings['ymarket_token'])) $markets['ymarket'] = 'Яндекс Маркет';
  return $markets;
};
$shopId = shop_id('mp');
$shopNames = is_owner() ? shop_list('mp') : [];
$ymWbOptions = [''=>'Выключено'] + $shopNames;
unset($ymWbOptions[$shopId]);
$ymConflict = is_owner() && $cfg['ymarket_business_id'] !== '' &&
  (!preg_match('~^[1-9][0-9]{0,15}$~D', $cfg['ymarket_business_id']) || mp_ymarket_scope_conflict($cfg));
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
  if (isset($_POST['mp_profile_id']) && $_POST['mp_profile_id'] !== (string)$shopId) {
    flash('Магазин в форме не совпадает с выбранным. Проверьте профиль и повторите сохранение.', 'err');
    redirect('/admin/products/mp');
  }
  if ($act==='ozon_access') {
    try {
      $access=mp_ozon_read_access($cfg);
      $unknown=array_keys(array_filter($access['listed'],static fn($listed)=>!$listed));
      $count=count($access['listed']);
      $note='В списке прав Ozon найдено методов для чтения — '.($count-count($unknown)).' из '.$count.'.';
      if ($unknown) {
        $labels=mp_ozon_read_methods();
        $note.=' Проверьте права в Seller API. В списке нет явного доступа к следующим данным — '
          .implode(', ',array_map(static fn($method)=>$labels[$method] ?? $method,$unknown)).'.';
      }
      if ($access['expires_at']) $note.=' Срок ключа '.($access['expired']?'истёк':'до').' '.date('d.m.Y H:i',strtotime($access['expires_at'])).' МСК.';
      $status=$unknown || $access['expired']?'warn':'ok';
    } catch (Throwable $e) {
      $hint=$e instanceof DomainException ? $e->getMessage() : 'Ozon не подтвердил список прав. Проверьте сохранённый ключ и доступ к /v1/roles.';
      if ($e->getCode()===403 && str_contains($e->getMessage(),'ограничении IP')) $hint='Ozon сообщил об ограничении IP. Сверьте разрешённые адреса и исходящий адрес хостинга.';
      if (in_array($e->getCode(),[401,403,429],true)) $hint.=' HTTP '.(int)$e->getCode().'.';
      $note=$hint;
      $status='err';
    }
    // Результат расположен вверху страницы. Прежний переход к форме прятал его за пределами экрана.
    flash(h($note).' <a href="#ozon-methods">К методам и ключу Ozon</a>',$status);
    redirect('/admin/products/mp');
  }
  if ($act==='queue_all_shops') {
    $count=shop_queue_all();
    flash($count ? 'Магазинов в очереди на полный импорт — '.$count.'. Задания на восстановление удалённых товаров сохранены.' : 'Очередь не изменилась. Проверьте ключи магазинов и задания на восстановление.', $count ? 'ok' : 'warn');
    redirect('/admin/products/mp#card-content');
  }
  if ($act === 'content_options') {
    setting_save('mp_content_auto', isset($_POST['content_auto']));
    flash('Расписание импорта сохранено.');
    redirect('/admin/products/mp#card-content');
  }
  if ($act === 'content_queue' || $act === 'content_ymarket') {
    $markets = $configuredMarkets($cfg);
    if ($ymConflict && ($act === 'content_ymarket' || count($markets) <= 1)) {
      flash('Сверьте ID бизнеса и ключ Яндекс Маркета с привязками этого магазина.', 'err');
      redirect('/admin/products/mp');
    }
    if (!$markets || ($act === 'content_ymarket' && !isset($markets['ymarket']))) {
      flash('Сначала сохраните ключи для нужной площадки.', 'err');
      redirect('/admin/products/mp#mp-access');
    }
    if (setting_raw('mp_content_requested')) {
      flash('Задание уже в очереди. Дождитесь завершения импорта.', 'warn');
    } else {
      setting_save('mp_content_requested', ['id'=>bin2hex(random_bytes(8)), 'restore_deleted'=>!empty($_POST['restore_deleted']), 'source'=>$act === 'content_ymarket' ? 'ymarket' : '']);
      flash('Импорт поставлен в очередь. Результат появится здесь после обработки.');
    }
    redirect('/admin/products/mp#card-content');
  }
  if ($act === 'save' || $act === 'check' || $act === 'sync') {
    $new = $cfg;
    if (array_key_exists('ymarket_match_wb_shop', $_POST)) {
      $matchShop = $_POST['ymarket_match_wb_shop'];
      // Строка «0» выбирает основной магазин, пустая строка выключает сопоставление.
      if (!is_string($matchShop) || !isset($ymWbOptions[$matchShop])) {
        flash('Выберите один другой магазин Wildberries или выключите сопоставление.', 'err');
        redirect('/admin/products/mp');
      }
      $new['ymarket_match_wb_shop'] = $matchShop;
    }
    foreach (['ozon_client_id', 'ozon_api_key', 'wb_token', 'ymarket_business_id', 'ymarket_token'] as $k) {
      if (!array_key_exists($k, $_POST)) continue;
      if (!is_string($_POST[$k])) {
        flash('Проверьте ID кабинета и ключи API.', 'err');
        redirect('/admin/products/mp');
      }
      $v = trim($_POST[$k]);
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
    foreach($shopNames as $id=>$name) {
      if ($id===$shopId) continue;
      try {
        $other = mp_api_for_shop((int)$id);
      } catch (RuntimeException $e) {
        flash('Не удалось проверить магазин «'.h($name).'». '.h($e->getMessage()), 'err');
        redirect('/admin/products/mp#mp-access');
      }
      foreach (['ozon_client_id'=>'Ozon','ymarket_business_id'=>'Яндекс Маркет','wb_token'=>'WB'] as $key=>$market) {
        if ($new[$key]!=='' && $new[$key]===($other[$key]??'')) {
          flash($market.' уже подключён к другому магазину. Проверьте выбранный кабинет.','err');
          redirect('/admin/products/mp');
        }
      }
    }
    if (!empty($cfg['ozon_client_id']) && $new['ozon_client_id'] !== $cfg['ozon_client_id'] && $new['ozon_client_id'] !== '') {
      flash('Для другого ID продавца Ozon добавьте магазин. Старые настройки сохранены.', 'err');
      redirect('/admin/products/mp');
    }
    $ymChanged = $new['ymarket_business_id'] !== $cfg['ymarket_business_id'];
    if (($ymChanged || $new['ymarket_token'] !== $cfg['ymarket_token']) && mp_ymarket_scope_conflict($new)) {
      flash('ID бизнеса Яндекс Маркета не совпадает с привязками товаров. Проверьте ID или добавьте другой магазин.', 'err');
      redirect('/admin/products/mp');
    }
    if ($ymChanged && $new['ymarket_business_id'] !== '' && $cfg['ymarket_business_id'] !== '') {
      if (!$ymConflict || !isset($_POST['ymarket_token']) || in_array(trim((string)$_POST['ymarket_token']), ['', '••••••'], true)) {
        flash($ymConflict ? 'Укажите ключ Яндекс Маркета для исправленного ID бизнеса.' : 'Для другого ID бизнеса добавьте новый магазин.', 'err');
        redirect('/admin/products/mp');
      }
    }
    if (isset($_POST['creation_options'])) {
      $new['create_other']=!empty($_POST['create_other']);
      $new['ozon_regular']=!empty($_POST['ozon_regular'])?'1':'0';
    }
    foreach ([['ozon_client_id','ozon_api_key','Ozon'], ['ymarket_business_id','ymarket_token','Яндекс Маркета']] as [$idKey, $tokenKey, $name]) {
      if (($new[$idKey] === '') !== ($new[$tokenKey] === '')) {
        flash('Для ' . $name . ' укажите и ID, и ключ API. Чтобы отключить площадку, очистите оба поля.', 'err');
        redirect('/admin/products/mp#mp-access');
      }
    }
    try {
      mp_save_shop_connection($cfg, $new, $_POST['connection_version'] ?? null);
    } catch (RuntimeException $e) {
      flash(h($e->getMessage()), 'err');
      redirect('/admin/products/mp');
    }
    $changed=array_diff_assoc(array_intersect_key($new,array_flip(['ozon_client_id','ozon_api_key','wb_token','ymarket_business_id','ymarket_token','create_other'])),$cfg);
    $matchRequested = !$changed && !$ymConflict && !empty($new['ymarket_token'])
      && ($new['ymarket_match_wb_shop'] ?? '') !== ''
      && $new['ymarket_match_wb_shop'] !== ($cfg['ymarket_match_wb_shop'] ?? '');
    if (($changed || $matchRequested) && $configuredMarkets($new) && setting_raw('mp_content_auto')!==false && !setting_raw('mp_content_requested')) {
      setting_save('mp_content_requested',['id'=>bin2hex(random_bytes(8)),'restore_deleted'=>false,'source'=>$matchRequested ? 'ymarket' : '']);
      flash($matchRequested ? 'Настройки сохранены. Сверка Яндекс Маркета добавлена в очередь этого магазина.' : 'Настройки сохранены. Импорт добавлен в очередь этого магазина.');
    } elseif ($act === 'save') flash('Настройки сохранены.');
    if ($act === 'save') redirect('/admin/products/mp');
    $cfg = $new;
    if ($ymChanged) $ymConflict = false; // Новое значение уже сверено с привязками. Сверка WB и Ozon выводится в том же запросе.
    if (!$cfg['wb_token'] && !$cfg['ozon_api_key']) {
      flash('Настройки сохранены. Для сверки ссылок нужны ключи Wildberries или Ozon. Яндекс Маркет проверяется при импорте товаров.', 'warn');
      redirect('/admin/products/mp#card-content');
    }
    $report = mp_sync($act === 'check', admin_user()['name'] ?? 'Маркетплейсы');
    if ($act === 'sync') flash($report['errors'] && !$report['matched'] ? 'Не получилось — подробности ниже.' : 'Готово: обновлено товаров — ' . count($report['changed']) . '.', $report['errors'] && !$report['matched'] ? 'err' : 'ok');
  }
}
$last = setting_raw('mp_api_last');
$mask = fn($v) => $v === '' ? '' : '••••••';
$markets = $configuredMarkets($cfg);
if ($ymConflict) unset($markets['ymarket']);
$multiple = false;
if (count($shopNames) > 1) {
  foreach (q_all("SELECT value FROM settings WHERE key='mp_api' OR key GLOB 'shop.[0-9]*.mp_api'") as $row) {
    if ($configuredMarkets((array)json_decode($row['value'], true))) { $multiple = true; break; }
  }
}
// В закрытых списках не создаём тысячи ссылок. Номер страницы относится к одному отчёту.
$reportRows = static function (array $rows, string $id, int $size = 50, array $filters = []): array {
  $pages = max(1, (int)ceil(count($rows) / $size));
  $open = ($_GET['report'] ?? '') === $id;
  $page = $open ? max(1, min($pages, (int)($_GET['page'] ?? 1))) : 1;
  $url = static fn(int $n) => h('/admin/products/mp?' . http_build_query(['report'=>$id,'page'=>$n] + $filters) . '#' . $id);
  $pager = '';
  if ($pages > 1) {
    $pager = '<div class="a-btns">';
    if ($page > 1) $pager .= '<a class="a-btn a-btn-soft" href="' . $url($page - 1) . '">Назад</a>';
    $pager .= '<span>Страница ' . $page . ' из ' . $pages . '</span>';
    if ($page < $pages) $pager .= '<a class="a-btn a-btn-soft" href="' . $url($page + 1) . '">Далее</a>';
    $pager .= '</div>';
  }
  return [array_slice($rows, ($page - 1) * $size, $size), 'id="' . h($id) . '"' . ($open ? ' open' : ''), $pager];
};
$priceStatus = $wbMissing = [];
$snapshots = shop_prices(setting_raw('mp_display_prices') ?: [], shop_id('mp'));
if ($snapshots) {
  $publishedProducts = array_column(q_all('SELECT id,sku,wb_url,ozon_url FROM products WHERE published=1'), null, 'id');
  product_links_load($publishedProducts);
  foreach ($snapshots as $code => $snapshot) {
    $st = ['at'=>(int)($snapshot['at'] ?? 0), 'buyer'=>0, 'promotion'=>0, 'archived'=>0, 'count'=>0];
    foreach ($publishedProducts as $entry) {
      if (($entry['market_shops'][$code] ?? 0) !== shop_id('mp')) continue;
      $pair = mp_price_snapshot_pair($snapshot, $entry, $code);
      if ($code === 'wb' && (!$pair || !empty($pair['archived'])) && mp_wb_product_nm($entry) !== '') $wbMissing[] = $entry;
      if (!$pair) continue;
      $st['count']++;
      if (!empty($pair['archived'])) $st['archived']++;
      elseif (mp_buyer_price($pair) !== null) $st['buyer']++;
      elseif (mp_promotion_price($pair) !== null) $st['promotion']++;
    }
    $priceStatus[$code] = $st;
  }
}
unset($snapshots, $publishedProducts, $snapshot);
$labels = ['wb_url' => 'ссылка WB', 'ozon_url' => 'ссылка Ozon', 'price_from' => 'стоимость', 'stock' => 'наличие'];
a_head('Маркетплейсы', '/products/mp');
?>
<div class="a-page-head"><div><?php if (admin_can('products')): ?><a class="a-back" href="/admin/products"><?= a_icon('arrow-left') ?>Товары</a><?php endif; ?><h1>Маркетплейсы</h1>
  <p class="a-muted">Каталог общий. У каждого магазина свои ключи Wildberries, Ozon и Яндекс Маркета, расписание и отчёты.</p></div>
</div>
<div id="mp-shops"><?= shop_panel('mp') ?></div>
<nav class="av-subnav mp-nav" aria-label="Настройки маркетплейсов">
  <?php if (is_owner()): ?>
    <a href="#mp-access">Ключи API</a>
    <a href="#card-content">Импорт товаров</a>
  <?php endif; ?>
  <?php if ($priceStatus): ?><a href="#mp-prices">Цены</a><?php endif; ?>
  <a href="#stores">Кнопки на сайте</a>
  <?php if (admin_can('products')): ?><a href="#mp-table">Загрузка из таблицы</a><?php endif; ?>
</nav>

<?php if ($priceStatus): ?>
<section class="a-card" id="mp-prices">
  <h2>Последние доступные цены</h2>
  <?php if ($wbMissing): [$shown, $attrs, $pager] = $reportRows($wbMissing, 'mp-wb-prices'); ?>
    <details class="a-details" <?= $attrs ?>><summary>WB не вернул свежую цену · <?= count($wbMissing) ?></summary>
      <p class="a-hint">Проверьте привязку по номеру WB. На сайте может использоваться предыдущая или ручная цена. При следующем обновлении сайт снова запросит недостающие цены.</p>
      <ul class="import-results"><?php foreach ($shown as $entry): ?>
        <li><?php if (admin_can('products')): ?><a href="/admin/products/<?= (int)$entry['id'] ?>"><?= h($entry['sku']) ?></a><?php else: ?><?= h($entry['sku']) ?><?php endif; ?> · WB <?= h(mp_wb_product_nm($entry)) ?></li>
      <?php endforeach; ?></ul><?= $pager ?>
    </details>
  <?php endif; ?>
  <?php foreach ($priceStatus as $code=>$st): ?>
    <p><b><?= h(marketplaces_all()[$code]['name'] ?? $code) ?></b> · Всего <?= $st['count'] ?> · Для покупателя <?= $st['buyer'] ?> · Со скидкой продавца <?= $st['promotion'] ?> · Обычные <?= $st['count']-$st['buyer']-$st['promotion']-$st['archived'] ?> · Из прошлых загрузок <?= $st['archived'] ?><?php if ($st['at']): ?> · Проверка <?= h(date('d.m H:i',$st['at'])) ?><?php endif; ?></p>
  <?php endforeach; ?>
  <p class="a-hint">Для расчёта цены сайт берёт цену покупателя, разрешённую в настройках цену продавца или последнее сохранённое значение. Цены с картой также можно подтвердить вручную или загрузить из таблицы.</p>
</section>
<?php endif; ?>

<?php if ($report): ?>
<section class="a-card<?= $report['errors'] ? ' a-warn' : '' ?>">
  <h2><?= $report['dry'] ? 'Проверка ссылок WB и Ozon' : 'Обновление ссылок WB и Ozon' ?></h2>
  <ul class="a-mini">
    <?php if ($report['ozon'] !== null): ?><li>Ozon: товаров у продавца — <b><?= (int)$report['ozon'] ?></b></li><?php endif; ?>
    <?php if ($report['wb'] !== null): ?><li>Wildberries: карточек — <b><?= (int)$report['wb'] ?></b></li><?php endif; ?>
    <li>Сопоставлено с товарами сайта — <b><?= (int)$report['matched'] ?></b>; <?= $report['dry'] ? 'изменится' : 'обновлено' ?> — <b><?= count($report['changed']) ?></b></li>
    <li>Конфликты привязки — <b><?= count($report['conflicts'] ?? []) ?></b> · Ошибки — <b><?= count($report['errors']) ?></b></li>
    <?php foreach ($report['errors'] as $e): ?><li class="a-err"><?= h($e) ?></li><?php endforeach; ?>
  </ul>
  <?php if (!empty($report['wb_renamed'])): ?><details class="a-details" open><summary>Изменения артикулов продавца WB: <?= count($report['wb_renamed']) ?></summary><p>Сайт сверяет товар по номеру WB. Новый артикул появится на сайте после импорта карточек, если прежний совпадал с данными продавца.</p><ul class="import-results"><?php foreach ($report['wb_renamed'] as $r): ?><li><a href="/admin/products/<?= (int)$r['id'] ?>">WB <?= h($r['nmID']) ?></a> · <?= h($r['from']) ?> → <?= h($r['to']) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
  <?php if ($report['changed']): ?>
  <table class="a-table a-table-compact"><thead><tr><th>Артикул</th><th>Товар</th><th>Что</th></tr></thead><tbody>
    <?php foreach (array_slice($report['changed'], 0, 200) as $c): ?><tr><td><a href="/admin/products/<?= (int)$c['id'] ?>"><?= h($c['sku']) ?></a></td><td><?= h($c['name']) ?></td><td><?= h(implode(', ', array_map(fn($k) => $labels[$k] ?? $k, array_keys($c['fields'])))) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php foreach ($report['missing'] as $mp => $list): ?>
    <details class="a-details"><summary>Есть на <?= $mp === 'wb' ? 'Wildberries' : 'Ozon' ?>, но нет на сайте — <?= count($list) ?></summary><p class="a-muted"><?= h(implode(', ', array_slice($list, 0, 300))) ?></p><p class="a-hint">Для новых товаров с названием и фото запустите <a href="#card-content">импорт товаров</a>.</p></details>
  <?php endforeach; ?>
  <?php if ($report['dry'] && ($report['changed'] || !empty($report['wb_renamed']))): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sync">
    <input type="hidden" name="mp_profile_id" value="<?= $shopId ?>">
    <input type="hidden" name="connection_version" value="<?= h(mp_connection_version($cfg)) ?>">
    <?php foreach (['links'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($cfg[$k]) ?>"><?php endforeach; ?><?php if (($cfg['promotion'] ?? '1') === '1'): ?><input type="hidden" name="promotion" value="1"><?php endif; ?><?php if ($cfg['stock'] === '1'): ?><input type="hidden" name="stock" value="1"><?php endif; ?><?php if ($cfg['auto'] === '1'): ?><input type="hidden" name="auto" value="1"><?php endif; ?>
    <?php foreach (['ozon_client_id', 'ozon_api_key', 'wb_token', 'ymarket_business_id', 'ymarket_token'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($mask($cfg[$k])) ?>"><?php endforeach; ?>
    <button class="a-btn a-btn-primary" type="submit">Применить эти изменения</button></form><?php endif; ?>
</section>
<?php endif; ?>

<?php if (is_owner()):
  $contentLast = setting_raw('mp_content_last');
  $pending = setting_raw('mp_content_requested');
  $autoImport = setting_raw('mp_content_auto') !== false;
  $lastPrices = setting_raw('mp_prices_last_run');
?>
<section class="a-card" id="card-content">
  <h2>Импорт товаров · <?= h($shopNames[$shopId]) ?></h2>
  <?php if ($ymConflict): ?>
    <p class="a-flash a-flash-warn" role="status"><span>Импорт с Яндекс Маркета приостановлен. <a href="#ymarket-access">Сверьте ID бизнеса</a> с привязками товаров этого магазина.</span></p>
  <?php endif; ?>
  <?php if (!$markets): ?>
    <p>Для импорта нужны ключи Wildberries, Ozon или Яндекс Маркета. Для каждого продавца создайте отдельный магазин.</p>
    <div class="a-btns"><a class="a-btn a-btn-primary" href="#mp-access">Настроить ключи API</a></div>
  <?php else: ?>
    <p>Ключи сохранены для <?= h(implode(', ', $markets)) ?>. Права доступа видны по результатам импорта.</p>
    <p class="a-hint">Сайт загружает доступные фото, описания, характеристики, коды и документы. <?= !empty($cfg['create_other']) ? 'Новые запчасти могут поступать со всех подключённых площадок.' : 'Новые товары создаются только из Wildberries.' ?></p>
  <?php endif; ?>
  <?php if ($pending): ?>
    <p class="a-flash a-flash-warn" role="status">В очереди <?= ($pending['source'] ?? '') === 'ymarket' ? 'сверка Яндекс Маркета' : 'полный импорт' ?><?= !empty($pending['restore_deleted']) ? ' с восстановлением удалённых товаров' : '' ?>. Задание обработает планировщик хостинга.</p>
  <?php elseif ($markets): ?>
    <form method="post">
      <?= csrf_field() ?>
      <?= a_check('restore_deleted', 'Восстановить ранее удалённые товары', false, 'Без этой отметки удалённые позиции останутся исключены из импорта.') ?>
      <div class="a-btns">
        <button class="a-btn a-btn-primary" name="action" value="content_queue">Запустить импорт товаров</button>
        <?php if (isset($markets['ymarket'])): ?><button class="a-btn a-btn-soft" name="action" value="content_ymarket">Сверить Яндекс Маркет</button><?php endif; ?>
      </div>
    </form>
  <?php endif; ?>
  <?php if ($multiple): ?>
    <form method="post" class="a-btns"><?= csrf_field() ?>
      <button class="a-btn a-btn-soft" name="action" value="queue_all_shops">Запустить импорт всех магазинов</button>
    </form>
    <p class="a-hint">Магазины с сохранёнными ключами обработаются по очереди.</p>
  <?php endif; ?>
  <form method="post" class="mp-schedule">
    <?= csrf_field() ?>
    <?= a_check('content_auto', 'Импортировать автоматически', $autoImport, 'При работающем планировщике полный импорт идёт ежедневно. После частичного ответа сайт повторяет его через 6 часов. Цены и изменения карточек Wildberries проверяются раз в час.') ?>
    <button class="a-btn a-btn-soft" name="action" value="content_options">Сохранить расписание</button>
  </form>
  <?php if ($lastPrices && !empty($lastPrices['errors']) && ($lastPrices['at'] ?? 0) > strtotime($contentLast['at'] ?? '') && empty($contentLast['wb_delta'])): ?>
    <details class="a-details" open><summary>Ошибки при проверке цен</summary>
      <ul class="import-results"><?php foreach ($lastPrices['errors'] as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
    </details>
  <?php endif; ?>
  <?php if ($retry=setting_raw('mp_code_check.'.shop_id('mp'))): ?>
    <details class="a-details">
      <summary>Автопроверка кодов · <?= h(ru_date(date('Y-m-d H:i:s',$retry['at']))) ?> · проверено <?= (int)$retry['checked'] ?> · дополнено <?= count($retry['fixed']) ?></summary>
      <p>Проверяем пропуски по привязкам WB и Ozon небольшими партиями. Ручные решения защищены. Отправка на Авито выполняется отдельно.</p>
      <?php foreach ($retry['fixed'] as [$productId,$source,$values]): ?>
        <p>Товар №<?= (int)$productId ?> · <?= h(mp_source_label($source)) ?> · <?= h(implode(' · ', $values)) ?></p>
      <?php endforeach; ?>
      <?php foreach ($retry['errors'] as $source=>$err): ?>
        <p><?= h(mp_source_label($source)) ?> · <?= $err?'Код ошибки '.(int)$err:'Ответ не получен' ?>. Данные сохранены, следующая проверка пройдёт автоматически.</p>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
  <?php if ($contentLast):
    $reports = array_filter(['wb' => $contentLast['wb_delta'] ?? null, 'all' => $contentLast]);
    foreach ($reports as $reportId => $contentLast): ?>
  <h3 class="a-sub"><?= $reportId === 'wb' ? 'Последние изменения Wildberries' : 'Последний импорт' ?> · <?= h(ru_date($contentLast['at'])) ?></h3>
  <?php if (isset($contentLast['photo_scan']['ready'])): ?><p>Снимков сравнено при импорте: <?= (int)$contentLast['photo_scan']['ready'] ?>.</p><?php endif; ?>
  <?php if (!empty($contentLast['errors'])): ?><details class="a-details" open><summary>Ошибки API и частичные ответы</summary><ul class="import-results"><?php foreach ($contentLast['errors'] as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
  <?php if (!empty($contentLast['wb_renamed'])): ?>
    <details class="a-details">
      <summary>Обновлены артикулы на сайте · <?= count($contentLast['wb_renamed']) ?></summary>
      <ul class="import-results">
        <?php foreach ($contentLast['wb_renamed'] as $r): ?>
          <li><a href="/admin/products/<?= (int)$r['id'] ?>">WB <?= h($r['nmID']) ?></a> · <?= h($r['from']) ?> → <?= h($r['to']) ?></li>
        <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>
  <?php if (!empty($contentLast['conflicts'])): ?><details class="a-details" open><summary>Конфликты привязки: <?= count($contentLast['conflicts']) ?></summary><p>Сверьте карточку на площадке и ссылки товаров в админке. Спорные привязки пропущены.</p><ul class="import-results"><?php foreach ($contentLast['conflicts'] as $conflict): ?><li><?= h($conflict) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
  <?php if (!empty($contentLast['ymarket_review'])):
    $reviewId = 'mp-'.$reportId.'-ymarket-review';
    $reviewSize = 20;
    $reviews = $contentLast['ymarket_review'];
    $reviewTotal = count($reviews);
    $reviewQuery = ($_GET['report'] ?? '') === $reviewId && is_string($_GET['review_q'] ?? null)
      ? mb_substr(trim($_GET['review_q']), 0, 100) : '';
    if ($reviewQuery !== '') {
      $reviews = array_filter($reviews, static function (array $row) use ($reviewQuery): bool {
        $id = (string)(int)$row['id'];
        if (preg_match('~^#[0-9]+$~D', $reviewQuery)) return '#'.$id === $reviewQuery;
        return $id === $reviewQuery || mb_stripos((string)$row['sku'], $reviewQuery) !== false;
      });
    }
    [$shown, $attrs, $pager] = $reportRows($reviews, $reviewId, $reviewSize, $reviewQuery !== '' ? ['review_q'=>$reviewQuery] : []);
  ?>
    <details class="a-details" <?= $attrs ?>>
      <summary>Яндекс Маркет и Wildberries · разные коды товаров · <?= $reviewTotal ?></summary>
      <p>Яндекс Маркет вернул другие коды. Новые данные не записаны в карточки. Сверьте ТН ВЭД и ОКПД 2 с документами на товар.</p>
      <p class="a-hint">Среди номеров из Яндекса встречаются OEM, артикулы производителя и продавца. Проверьте их перед использованием.</p>
      <?php if ($reviewTotal > $reviewSize || $reviewQuery !== ''): ?>
        <form class="a-filters audit mp-schedule" role="search" aria-label="Поиск по расхождениям кодов" method="get" action="/admin/products/mp#<?= h($reviewId) ?>">
          <input type="hidden" name="report" value="<?= h($reviewId) ?>">
          <label class="a-search"><?= a_icon('search') ?><input type="search" name="review_q" maxlength="100"
            aria-label="Артикул или ID сайта" placeholder="Артикул или ID сайта" value="<?= h($reviewQuery) ?>"></label>
          <button class="a-btn a-btn-soft" type="submit">Найти</button>
        </form>
      <?php endif; ?>
      <?php if ($reviewQuery !== ''): ?>
        <div class="audit-heading">
          <strong><?= $reviews ? 'Найдено '.count($reviews).' из '.$reviewTotal : 'Нет совпадений' ?></strong>
          <a href="/admin/products/mp?report=<?= h($reviewId) ?>#<?= h($reviewId) ?>">Сбросить поиск</a>
        </div>
      <?php endif; ?>
      <?php if ($shown): ?>
        <div class="av-code-table">
          <table aria-label="Коды товаров Wildberries и Яндекс Маркета">
            <thead><tr><th scope="col">Товар</th><th scope="col">ТН ВЭД</th><th scope="col">ОКПД 2</th><th scope="col">Номера из Яндекса</th></tr></thead>
            <tbody>
            <?php foreach ($shown as $item): $productId = (int)$item['id']; ?>
              <tr>
                <th scope="row">
                  <?= h($item['sku']) ?><small>ID сайта <?= $productId ?></small>
                  <?php if ($productId > 0 && admin_can('products')): ?>
                    <div class="audit-actions"><a href="/admin/products/<?= $productId ?>">Открыть карточку</a></div>
                  <?php endif; ?>
                </th>
                <?php foreach (['TNVED'=>'ТН ВЭД', 'OKPD2'=>'ОКПД 2'] as $kind=>$title):
                  $wbCode = trim((string)($item['wb'][$kind] ?? ''));
                  $marketCode = trim((string)($item['ymarket'][$kind] ?? '')); ?>
                  <td data-kind="<?= $kind ?>">
                    <span class="av-code-label" aria-hidden="true"><?= $title ?></span>
                    <?php foreach (['Wildberries'=>$wbCode, 'Яндекс Маркет'=>$marketCode] as $source=>$number): ?>
                      <div class="av-code-value">
                        <small><?= $source ?></small>
                        <?php if ($number !== ''): ?><b<?= $wbCode !== $marketCode ? ' class="av-code-conflict"' : '' ?>><?= h($number) ?></b>
                        <?php else: ?><span class="av-code-absent">Нет кода</span><?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  </td>
                <?php endforeach; ?>
                <td><span class="av-code-label" aria-hidden="true">Номера из Яндекса</span><?= h(trim((string)($item['oem'] ?? '')) ?: 'Нет данных') ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <?= $pager ?>
        </div>
      <?php endif; ?>
    </details>
  <?php endif; ?>
  <?php foreach ($contentLast['sources'] ?? [] as $name => $st): ?>
    <details class="a-details">
      <summary><?= h($name) ?> · Получено <?= (int)($st['received'] ?? 0) ?> · Новых <?= (int)($st['created'] ?? 0) ?> · Изменено <?= (int)($st['changed'] ?? 0) ?> · Без названия или фото <?= (int)($st['incomplete'] ?? 0) ?></summary>
      <dl class="mp-report">
        <?php foreach (['matched'=>'Совпало', 'rename'=>'Сменили артикул', 'restored'=>'Восстановлено', 'deleted_skipped'=>'Исключены как удалённые', 'excluded'=>'Вне ассортимента', 'unmapped'=>'Маркет не вернул ссылку', 'photos'=>'Обновлены фото', 'description'=>'Описание', 'attrs'=>'Характеристики', 'facts'=>'Данные площадки'] as $key => $label): ?>
          <?php if (isset($st[$key])): ?><div><dt><?= $label ?></dt><dd><?= (int)$st[$key] ?></dd></div><?php endif; ?>
        <?php endforeach; ?>
      </dl>
    </details>
  <?php endforeach; ?>
  <?php if (!empty($contentLast['excluded_examples'])): ?>
    <details class="a-details"><summary>Категории и примеры пропущенных предложений</summary>
      <?php foreach ($contentLast['excluded_examples'] as $source=>$groups): ?><h3><?= h($source) ?></h3>
        <ul class="import-results"><?php foreach ($groups as $category=>$item): ?><li><?= h($category) ?> · <?= (int)$item['count'] ?><small><?= h($item['example']) ?></small></li><?php endforeach; ?></ul>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
  <?php foreach (['ozon'=>'Ozon','ymarket'=>'Яндекс Маркет'] as $code=>$label): if ($unlinked = ($contentLast['unlinked_'.$code] ?? [])):
    [$shown, $attrs, $pager] = $reportRows($unlinked, 'mp-'.$reportId.'-'.$code); ?>
    <details class="a-details" <?= $attrs ?>><summary><?= h($label) ?> · предложения без привязки · <?= count($unlinked) ?></summary>
      <p>Если товар уже есть на сайте, сверьте артикул или вставьте точную ссылку в его карточку.</p>
      <ul class="import-results"><?php foreach ($shown as $item): ?><li><?= h($item['name']) ?><small><?= h($item['sku']) ?><?php if ($item['url'] && mp_link_ok($item['url'],$code)): ?> · <a href="<?= h($item['url']) ?>" target="_blank" rel="noopener">Открыть на площадке</a><?php endif; ?><?php if (is_owner() && !empty($item['external_id'])): ?> · <a href="/admin/products/mp?pending_market=<?= h(rawurlencode($code)) ?>&amp;pending_id=<?= h(rawurlencode($item['external_id'])) ?>">Скачать ответ API</a><?php endif; ?></small></li><?php endforeach; ?></ul><?= $pager ?>
    </details>
  <?php endif; endforeach; ?>
  <?php if (isset($contentLast['new_products'])): $added=$contentLast['new_products'];
    [$shown, $attrs, $pager] = $reportRows($added, 'mp-'.$reportId.'-new'); ?>
    <details class="a-details" <?= $attrs ?>><summary>Новые товары · <?= count($added) ?></summary>
      <?php if (!$added): ?><p>В этом запуске новых товаров не появилось.</p><?php else: ?>
        <ul class="import-results"><?php foreach ($shown as $item): ?><li><a href="/admin/products/<?= (int)$item['id'] ?>"><?= h($item['name']) ?></a><small><?= h($item['sku']) ?> · <?= h($item['source']) ?></small></li><?php endforeach; ?></ul><?= $pager ?>
      <?php endif; ?>
    </details>
  <?php endif; ?>
  <?php endforeach; endif; ?>
</section>
<?php endif; ?>

<?php if (is_owner()): $linkConflicts = ($report ?? $last)['conflicts'] ?? []; ?>
<?php if ($linkConflicts): ?><details class="a-card a-details" open><summary>Конфликты при синхронизации ссылок: <?= count($linkConflicts) ?></summary><ul class="import-results"><?php foreach ($linkConflicts as $conflict): ?><li><?= h($conflict) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
<form class="a-grid2" id="mp-access" method="post" data-dirty-guard>
  <?= csrf_field() ?>
  <input type="hidden" name="mp_profile_id" value="<?= $shopId ?>">
  <input type="hidden" name="connection_version" value="<?= h(mp_connection_version($cfg)) ?>">
  <header class="mp-profile-bar">
    <h2>Ключи API · <?= h($shopNames[$shopId]) ?></h2>
    <a href="#mp-shops">Выбрать другой магазин</a>
  </header>
  <section class="a-card">
    <h3>Wildberries</h3>
    <p class="a-step-hint">В разделе «Доступ к API» создайте токен на чтение. Нужны «Контент», «Цены и скидки», «Статистика» и «Аналитика» для остатков.</p>
    <?= a_field('wb_token', 'Токен Wildberries', $mask($cfg['wb_token']), ['type' => 'password', 'attrs' => ' autocomplete="new-password" spellcheck="false"']) ?>
    <p class="a-hint">Сайт узнаёт товар по магазину и номеру WB (nmID). Если продавец изменит артикул, импорт обновит ту же карточку. Артикулы, заданные на сайте отдельно, сохранятся.</p>
    <h2 class="a-sub">Ozon</h2>
    <p class="a-step-hint">В разделе «Seller API» выберите Product read-only для товаров и цен, Description Category для характеристик и Actions read-only для акций. Проверьте также чтение сертификатов, их привязок и маркировки. Цена по Ozon Карте может быть недоступна.</p>
    <?php $ozonMethods = mp_ozon_read_methods(); ?>
    <details id="ozon-methods">
      <summary>Какие методы проверяем · <?= count($ozonMethods) ?></summary>
      <p class="a-hint">Сверяем список прав из /v1/roles. Наличие метода в списке не гарантирует, что для каждого товара у продавца есть данные.</p>
      <dl>
        <?php foreach ($ozonMethods as $method => $description): ?>
          <dt><?= h($description) ?></dt><dd><code><?= str_replace('/', '/<wbr>', h($method)) ?></code></dd>
        <?php endforeach; ?>
      </dl>
    </details>
    <?= a_field('ozon_client_id', 'Client ID Ozon', $cfg['ozon_client_id'], ['attrs' => ' autocomplete="off" inputmode="numeric"']) ?>
    <?= a_field('ozon_api_key', 'API-ключ Ozon', $mask($cfg['ozon_api_key']), ['type' => 'password', 'attrs' => ' autocomplete="new-password" spellcheck="false"']) ?>
    <?php if (!empty($cfg['ozon_api_key']) && !empty($cfg['ozon_client_id'])): ?>
      <button class="a-btn a-btn-soft" type="submit" name="action" value="ozon_access" formnovalidate aria-describedby="ozon-access-hint">Проверить права Ozon</button>
      <p class="a-hint" id="ozon-access-hint">Проверка использует сохранённый ключ этого магазина. Если вы ввели новый ключ, сначала сохраните его.</p>
    <?php endif; ?>
    <h2 class="a-sub" id="ymarket-access">Яндекс Маркет</h2>
    <p class="a-step-hint">Разрешите чтение ассортимента, цен и складов. ID и ключ должны относиться к одному кабинету.</p>
    <?php if ($ymConflict || $cfg['ymarket_business_id'] === ''):
      $binding = q_one("SELECT COUNT(*) AS total, MIN(scope) AS first_id, MAX(scope) AS last_id FROM (
        SELECT substr(external_id,1,instr(external_id,':')-1) AS scope FROM mp_product_ids
        WHERE shop_id=? AND market='ymarket' AND retired=0 AND product_id IS NOT NULL)", [$shopId]);
      $expected = $binding['first_id'] === $binding['last_id'] && preg_match('~^[1-9][0-9]{0,15}$~D', $binding['first_id'] ?? '')
        ? $binding['first_id'] : '';
      if ($ymConflict || $binding['total']): ?>
        <p id="ymarket-bindings" class="a-flash a-flash-warn" role="status"><span>
          <?php if ($ymConflict): ?><b>Проверьте сохранённый ID бизнеса.</b> <?php endif; ?>
          <?php if ($expected): ?>
            Привязок к бизнесу <b><?= h($expected) ?></b> в этом магазине — <?= (int)$binding['total'] ?>.
            Укажите этот ID и ключ от того же кабинета.
          <?php elseif ($binding['total']): ?>
            Не удалось определить единый ID по привязкам. Сверьте их перед подключением.
          <?php endif; ?>
          Для другого бизнеса <a href="#mp-shops">добавьте магазин</a>. Очистка ключей сохранит привязки.
        </span></p>
    <?php endif; endif; ?>
    <?= a_field('ymarket_business_id', 'ID бизнеса Яндекс Маркета', $cfg['ymarket_business_id'], ['attrs'=>' inputmode="numeric" autocomplete="off"'.($ymConflict || !empty($binding['total']) ? ' aria-describedby="ymarket-bindings"' : '')]) ?>
    <?= a_field('ymarket_token', 'API-ключ Яндекс Маркета', $mask($cfg['ymarket_token']), ['type'=>'password','attrs'=>' autocomplete="new-password" spellcheck="false"']) ?>
    <p class="a-hint">Сохранённые ключи скрыты. Для замены вставьте новый ключ. Чтобы отключить Ozon или Яндекс Маркет, очистите оба поля площадки.</p>
    <div class="mp-schedule">
      <?= a_field('ymarket_match_wb_shop', 'Сопоставлять с Wildberries другого магазина', $cfg['ymarket_match_wb_shop'] ?? '', [
        'type'=>'select', 'options'=>$ymWbOptions,
        'attrs'=>' aria-describedby="ymarket-match-help"'.(count($shopNames) < 2 ? ' disabled' : ''),
      ]) ?>
      <p class="a-hint" id="ymarket-match-help">
        <?php if (count($shopNames) < 2): ?>Сначала <a href="#mp-shops">добавьте другой магазин</a>.<?php endif; ?>
        При импорте из Яндекс Маркета артикул и штрихкод (GTIN) должны точно совпасть с данными Wildberries выбранного магазина.
        Неоднозначные совпадения будут пропущены. Данные двух магазинов дополнят общую карточку. Это может изменить отбор товаров для Авито.
      </p>
    </div>
  </section>
  <section class="a-card">
    <h2>Что подгружать</h2>
    <?= a_field('links', 'Ссылки на карточки', $cfg['links'], ['type' => 'select', 'options' => ['empty' => 'Только там, где ссылки нет', 'all' => 'Обновлять все ссылки']]) ?>
    <p class="a-hint">Товары, фото, ссылки и последние полученные цены хранятся на сайте. Очистка или смена ключа их не удаляет. Новый ответ обновляет данные сопоставленных карточек. Источник цены и дополнительная скидка настраиваются в списке товаров.</p>
    <input type="hidden" name="wb_regular_present" value="1">
    <?= a_check('wb_regular', 'Использовать обычную цену WB без скидки', ($cfg['wb_regular'] ?? '1') === '1', 'Если витрина недоступна, брать обычную цену из API продавца WB. Это влияет на расчёт цены сайта и Авито.') ?>
    <?= a_check('promotion', 'Использовать цены со скидкой продавца', ($cfg['promotion'] ?? '1') === '1', 'Если цены покупателя нет, использовать подтверждённую скидку продавца Ozon или WB.') ?>
    <?= a_check('stock', 'Наличие с маркетплейсов', $cfg['stock'] === '1', 'Учитываются доступные остатки WB, Ozon и Яндекс Маркета. При неполном ответе сайт не переведёт товар в «Под заказ».') ?>
    <input type="hidden" name="creation_options" value="1">
    <?= a_check('ozon_regular','Использовать цену продавца Ozon', ($cfg['ozon_regular']??'1')==='1','Если площадка не вернула цену покупателя.') ?>
    <?= a_check('create_other','Создавать новые товары также из Ozon и Яндекс Маркета', !empty($cfg['create_other']), 'Для автозапчастей с фото, названием и артикулом. Спорные совпадения остаются в отчёте.') ?>
    <?= a_check('auto', 'Ежедневно сверять ссылки WB и Ozon', $cfg['auto'] === '1', 'Дополнительная сверка при запуске /cron на хостинге. Расписание импорта карточек задаётся в разделе «Импорт товаров».') ?>
    <div class="a-btns">
      <button class="a-btn a-btn-primary" type="submit" name="action" value="save">Сохранить для «<?= h($shopNames[$shopId]) ?>»</button>
      <button class="a-btn a-btn-soft" type="submit" name="action" value="check"><?= a_icon('search') ?>Сохранить и проверить WB и Ozon</button>
      <button class="a-btn a-btn-soft" type="submit" name="action" value="sync">Сохранить и обновить WB и Ozon</button>
    </div>
    <p class="a-hint">Проверка показывает будущие изменения для WB и Ozon. Обновление сразу применяет их к товарам. Яндекс Маркет сверяется при импорте.</p>
    <?php if ($last && !$report): ?><p class="a-hint">Последняя подгрузка: <?= h(ru_date($last['at'])) ?> — обновлено <?= count($last['changed'] ?? []) ?>, совпало <?= (int)($last['matched'] ?? 0) ?><?= !empty($last['errors']) ? ', есть ошибки: ' . h(implode('; ', $last['errors'])) : '' ?>.</p><?php endif; ?>
  </section>
</form>
<?php endif; ?>
<form class="a-card" id="stores" method="post" data-dirty-guard>
  <?= csrf_field() ?>
  <h2>Кнопки площадок на сайте</h2>
  <p>Эти настройки общие для всех магазинов. Чтобы добавить площадку на сайт, заполните последнюю строку. Для автоматического импорта с новой площадки потребуется подключить её API.</p>
  <p class="a-hint">На главной отображаются площадки с прямой ссылкой на ваш магазин.</p>
  <p class="a-step-hint">Какие кнопки «Купить на …» показывать в карточках товаров. Цвет кнопки — ваш, текст на ней сам станет тёмным или белым, чтобы читался. Логотип — квадратная картинка (PNG с прозрачным фоном или JPG). Выключенная площадка пропадает с сайта, ссылки товаров на неё сохраняются. «Домены» — с каких адресов принимать ссылки (пусто — любые https).</p>
  <div class="a-stores">
    <div class="a-store a-store-h"><span>Логотип</span><span>Название и домены</span><span>Цвет</span><span>Порядок</span><span>Показывать</span><span></span></div>
    <?php $linkCounts = array_column(q_all('SELECT mp_id, COUNT(*) n FROM product_links GROUP BY mp_id'), 'n', 'mp_id');
    foreach (marketplaces_all() as $code => $m): $cnt = (int)($linkCounts[$m['id']] ?? 0); ?>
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

<?php if (admin_can('products')): ?>
<section class="a-card" id="mp-table">
  <h2>Загрузка из таблицы</h2>
  <p>Скачайте из личного кабинета Ozon или Wildberries выгрузку товаров (Excel) и загрузите её: «Товары» → <a href="/admin/products/import">«Загрузить таблицу»</a>. Ссылки построятся по колонкам «SKU» (Ozon) и «Артикул WB», цена — из «Предельной цены» или «Цены». У товаров, которые уже есть на сайте, названия не меняются.</p>
  <p class="a-hint">Авито, Яндекс Маркет и свои площадки: ссылку вставьте в карточке товара («Цена и где купить») или таблицей — столбец «Ссылка Название площадки».</p>
</section>
<?php endif;
a_foot();
