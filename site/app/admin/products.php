<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
$sub = $a[1] ?? '';
if ($sub === 'mp') { require __DIR__ . '/marketplaces.php'; return; }

require_once APP_DIR.'/lib/product_list_edit.php';
if ($sub === 'list-edit' && a_require_post()) {
  $db=db();
  $inline = ($_SERVER['HTTP_X_PRODUCT_EDIT'] ?? '')==='1';
  $idsInput = (array)($_POST['ids'] ?? []);
  if (isset($_POST['selected_ids']) && is_string($_POST['selected_ids'])) {
    $idsInput = explode(',',$_POST['selected_ids'],10001);
  }
  try {
    $db->beginTransaction();
    if (isset($_POST['discount_selected']) || isset($_POST['discount_all']) || isset($_POST['discount_one'])) {
      $discount = ['source'=>'median','percent'=>wb_discount_value($_POST['discount'] ?? '')];
      if (isset($_POST['discount_all'])) {
        q("DELETE FROM settings WHERE key GLOB 'wb_discount.*' OR key GLOB 'mp_discount.*'");
        setting_save('mp_discount_default', $discount);
        $message = 'Скидка от цены площадки применена ко всему каталогу.';
      } else {
        $ids = isset($_POST['discount_one']) ? [(int)$_POST['discount_one']] : array_unique(array_filter(array_map('intval',$idsInput)));
        if (!$ids) throw new DomainException('Выберите товары.');
        foreach ($ids as $id) if (q_val('SELECT id FROM products WHERE id=?',[$id])) setting_save('mp_discount.'.$id,$discount);
        $message = 'Скидка от цены площадки сохранена.';
      }
    } elseif (isset($_POST['visibility'])) {
      $id=(int)$_POST['id'];
      $product=product_snapshot($id);
      if (!$product) throw new DomainException('Товар отсутствует.');
      $visible=!empty($_POST['published']) ? 1 : 0;
      $draft=draft_get('product',$id);
      if ($visible && !$product['published'] && $draft && !q_val('SELECT published_at FROM products WHERE id=?',[$id])) {
        $draft['published']=1;
        if ($errors=product_validate($id,$draft)) throw new DomainException(implode(' ', $errors));
        product_publish($id,$draft);
      } else {
        q('UPDATE products SET published=?,published_at=CASE WHEN ?=1 THEN COALESCE(published_at,?) ELSE published_at END,updated_at=? WHERE id=?',[$visible,$visible,now(),now(),$id]);
        if ($draft) { $draft['published']=$visible; draft_save('product',$id,$draft); }
      }
      $message=$visible ? 'Товар опубликован.' : 'Товар скрыт.';
    } elseif (isset($_POST['row_save'])) {
      $id=(int)$_POST['id'];
      $original=q_one('SELECT sku,updated_at FROM products WHERE id=?',[$id]);
      if (!$original || $original['updated_at']!==($_POST['stamp'] ?? '')) throw new DomainException('Обновите строку: товар изменился.');
      $sku=trim($_POST['sku'] ?? '');
      if ($sku==='' || mb_strlen($sku)>120 || q_val('SELECT id FROM products WHERE sku=? AND id!=?',[$sku,$id])) throw new DomainException('Проверьте артикул.');
      $stock=mb_strtolower(trim($_POST['quantity'] ?? ''));
      if (!preg_match('~^(?:[0-9]{1,8}|много|мало)?$~uD',$stock)) throw new DomainException('Введите количество, «много» или «мало».');
      $pct=wb_discount_value($_POST['discount'] ?? '0');
      if ($sku!==$original['sku']) list_block_sku($original['sku']);
      q('UPDATE products SET sku=?,sku_norm=?,updated_at=? WHERE id=?',[$sku,norm_code($sku),now(),$id]);
      if ($draft=draft_get('product',$id)) { $draft['sku']=$sku; draft_save('product',$id,$draft); }
      setting_save('row_stock.'.$id,$stock);
      setting_save('mp_discount.'.$id,['source'=>'median','percent'=>$pct]);
      $message='Строка сохранена.';
    } elseif (isset($_POST['market_price'])) {
      $id = (int)$_POST['market_price'];
      $source = (string)($_POST['source'] ?? '');
      if (!q_val('SELECT 1 FROM products WHERE id=?',[$id]) || !isset(marketplaces_all()[$source])) throw new DomainException('Выберите товар и площадку.');
      $current = list_edit_price($_POST['mp_current'] ?? '');
      $old = list_edit_price($_POST['mp_old'] ?? '');
      if (($current !== null && $current <= 0) || ($old !== null && ($current === null || $old <= $current))) throw new DomainException('Исходная цена должна быть выше текущей. Чтобы вернуть автозагрузку, очистите обе цены.');
      $prices = setting_raw('mp_prices.'.$id) ?: [];
      if ($current === null) unset($prices[$source]); else $prices[$source] = ['current'=>$current,'old'=>$old,'kind'=>'manual'];
      setting_save('mp_prices.'.$id,$prices);
      $message = 'Цена площадки сохранена.';
    } elseif (isset($_POST['remove'])) {
      $ids=array_unique(array_filter(array_map('intval',$idsInput)));
      if (!$ids) throw new DomainException('Выберите товары для удаления.');
      foreach ($ids as $id) list_delete_product($id);
      $message='Удалено товаров: '.count($ids);
    } else {
      $id=(int)($_POST['id'] ?? 0);
      if (!hash_equals((string)($_POST['stamp'] ?? ''), (string)q_val('SELECT updated_at FROM products WHERE id=?',[$id]))) throw new DomainException('Товар изменился. Обновите страницу.');
      list_edit_product($id,trim($_POST['sku'] ?? ''),list_edit_price($_POST['price'] ?? ''));
      $message='Изменения сохранены.';
    }
    $db->commit();
    if ($inline) {
      $rowId=(int)($_POST['market_price'] ?? $_POST['discount_one'] ?? $_POST['id'] ?? 0);
      $value=q_one('SELECT sku,published,price_from,updated_at FROM products WHERE id=?',[$rowId]);
      $manual=mp_manual_price_rows([$rowId])[$rowId] ?? [];
      $rules=mp_discount_rules();
      $preview=$value ? mp_site_offer(setting_raw('mp_display_prices') ?: [],$value['sku'],$rules[$rowId] ?? mp_discount_default(),$manual) : null;
      json_out(['ok'=>true,'message'=>$message,'product'=>$value,'base'=>$preview ? fmt_price($preview['base']) : '—',
        'preview'=>$preview ? fmt_price($preview['current']) : ($value['price_from'] ? fmt_price(ceil($value['price_from'])) : '—')]);
    }
    flash($message);
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $message=$e instanceof DomainException ? $e->getMessage() : 'Не удалось сохранить изменения.';
    if ($inline) json_out(['ok'=>false,'message'=>$message],422);
    flash(h($message),'err');
  }
  $back = array_filter(['q'=>mb_substr((string)($_GET['q'] ?? ''),0,120), 'cat'=>(int)($_GET['cat'] ?? 0),
    'brand'=>(int)($_GET['brand'] ?? 0),'st'=>(string)($_GET['st'] ?? ''), 'page'=>max(1,(int)($_GET['page'] ?? 1))]);
  redirect('/admin/products?'.http_build_query($back));
}
/* ================= список ================= */
if ($sub === '') {
  $qs = trim((string)($_GET['q'] ?? ''));
  $fc = (int)($_GET['cat'] ?? 0);
  $fs = (string)($_GET['st'] ?? '');
  $conditions = [];
  $params = [];
  $draft = "EXISTS (SELECT 1 FROM drafts d WHERE d.entity='product' AND d.entity_id=CAST(p.id AS TEXT))";
  if ($qs !== '') {
    $ids = search_resolve(mb_substr($qs,0,120),true)[0];
    $conditions[] = $ids ? 'p.id IN ('.implode(',',array_map('intval',$ids)).')' : '0';
  }
  $brand=(int)($_GET['brand'] ?? 0);
  if ($brand>0) { $conditions[]='p.brand_id=?'; $params[]=$brand; }
  if ($brand===-1) $conditions[]='p.brand_id IS NULL';
  if ($fc) { $conditions[] = 'p.category_id=?'; $params[] = $fc; }
  if ($fs === 'pub') $conditions[] = 'p.published=1';
  if ($fs === 'draft') $conditions[] = $draft;
  if ($fs === 'hidden') $conditions[] = 'p.published=0';
  if ($fs === 'nolinks') $conditions[] = 'NOT EXISTS (SELECT 1 FROM product_links WHERE product_id=p.id)';
  $where = $conditions ? ' WHERE '.implode(' AND ',$conditions) : '';
  $total = (int)q_val('SELECT COUNT(*) FROM products p'.$where,$params);
  $pageSize = 32;
  $pages = max(1,(int)ceil($total/$pageSize));
  $page = max(1,min($pages,(int)($_GET['page'] ?? 1)));
  $offset = ($page-1)*$pageSize;
  $rows = q_all("SELECT p.*, (SELECT ph.file || '|' || ph.ext FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id WHERE pp.product_id=p.id ORDER BY pp.sort,pp.photo_id LIMIT 1) AS ph,
    (SELECT COUNT(*) FROM compat c WHERE c.product_id=p.id) AS nc, $draft AS draft_at
    FROM products p$where ORDER BY p.sort,p.id LIMIT $pageSize OFFSET $offset",$params);
  $cats = categories_all(false);
  $plinks = array_column($rows,null,'id');
  product_links_load($plinks);
  $snapshots = setting_raw('mp_display_prices') ?: [];
  $discounts = mp_discount_rules();
  $defaultDiscount = mp_discount_default();
  $manualMarketPrices = mp_manual_price_rows(array_column($rows,'id'));
  $listQuery = array_filter(['q'=>$qs,'cat'=>$fc,'brand'=>$brand,'st'=>$fs]);
  $pageHref = fn($n) => '/admin/products?'.http_build_query($listQuery + ['page'=>$n]);
  $editHref = '/admin/products/list-edit?'.http_build_query($listQuery+['page'=>$page]);
  a_head('Товары', '/products');
  ?>
  <div class="a-page-head"><div><h1>Товары</h1><p class="a-muted"><?= $total ?> <?= plural($total, 'товар', 'товара', 'товаров') ?><?= $total > $pageSize ? ' · '.($offset+1).'–'.($offset+count($rows)) : '' ?></p></div>
    <div class="a-head-btns">
      <a class="a-btn a-btn-ghost" href="/admin/products/mp"><?= a_icon('bag') ?><span>Маркетплейсы</span></a>
      <a class="a-btn a-btn-ghost" href="/admin/products/export"><?= a_icon('external') ?><span>Выгрузить в Excel</span></a>
      <a class="a-btn a-btn-soft" href="/admin/products/import"><?= a_icon('plus') ?><span>Загрузить таблицу</span></a>
      <a class="a-btn a-btn-primary" href="/admin/products/new"><?= a_icon('plus') ?>Добавить товар</a>
    </div></div>
  <form class="a-filters" method="get" action="/admin/products" data-autosubmit>
    <label class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($qs) ?>" placeholder="Артикул, номер или название" autofocus></label>
    <select name="cat" aria-label="Категория"><option value="">Все категории</option><?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $fc == $c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
    <select name="brand" aria-label="Производитель"><option value="">Все производители</option><option value="-1"<?= $brand===-1?' selected':'' ?>>Без производителя</option><?php foreach(brands_all(false) as $br): ?><option value="<?= (int)$br['id'] ?>"<?= $brand==$br['id']?' selected':'' ?>><?= h($br['name']) ?></option><?php endforeach; ?></select>
    <select name="st" aria-label="Статус"><?php foreach (['' => 'Любой статус', 'pub' => 'На сайте', 'draft' => 'Есть черновик', 'hidden' => 'Скрытые', 'nolinks' => 'Без ссылок на маркетплейсы'] as $k => $v): ?><option value="<?= $k ?>"<?= $fs === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
  </form>
  <?php if (!$rows): ?><div class="a-card a-empty"><p>Ничего не нашли.</p><a class="a-btn a-btn-primary" href="/admin/products/new">Добавить товар</a></div>
  <?php else: ?>
  <div class="a-card a-card-flush">
    <form id="bulk-remove" class="bulk-product-tools" action="<?= h($editHref) ?>" method="post">
      <?= csrf_field() ?>
      <span>От медианы цен</span>
      <label>Скидка, % <input name="discount" type="number" min="0" max="99" step=".01" value="<?= h($defaultDiscount['percent'] ?? '') ?>"></label>
      <button class="a-btn a-btn-soft" name="discount_selected" value="1">Применить к выбранным</button>
      <button class="a-btn a-btn-soft" name="discount_all" value="1" data-confirm="Заменить скидку во всём каталоге?">Применить ко всем</button>
      <label><input type="checkbox" data-select-page> Отметить загруженные</label>
      <button class="a-btn a-btn-ghost" name="remove" value="1" formnovalidate data-confirm="Удалить все отмеченные товары?">Удалить выбранные</button>
    </form>
    <ul class="a-plist" data-product-rows<?= !$listQuery ? ' data-sortable="products"' : '' ?>>
      <?php foreach ($rows as $p): [$pf, $pe] = $p['ph'] ? explode('|', $p['ph']) : [null, null]; ?>
      <li class="a-prow" data-id="<?= (int)$p['id'] ?>">
        <input form="bulk-remove" name="ids[]" value="<?= (int)$p['id'] ?>" type="checkbox" aria-label="Выбрать <?= h($p['sku']) ?>">
        <span class="a-drag" title="Перетащите, чтобы изменить порядок" aria-hidden="true"><?= a_icon('dots') ?></span>
        <a class="a-prow-img" href="/admin/products/<?= (int)$p['id'] ?>"><?php if ($pf): ?><img src="<?= h(img_url(['file' => $pf, 'ext' => $pe], 400)) ?>" alt="" loading="lazy"><?php else: ?><?= a_icon('photo') ?><?php endif; ?></a>
        <a class="a-prow-main" href="/admin/products/<?= (int)$p['id'] ?>"><b><?= h($p['name']) ?></b><small><?= h($p['sku']) ?> · <?= h($cats[$p['category_id']]['name'] ?? 'без категории') ?> <?= $p['nc'] ? ' · '.(int)$p['nc'].' авто' : '' ?></small></a>
        <div class="row-destinations"><a data-public-link href="<?= h(product_url($p)) ?>" target="_blank" rel="noopener" <?= !$p['published']?'hidden':'' ?>>На витрину ↗</a>
        <?php foreach($plinks[$p['id']]['links'] ?? [] as $code=>$link): if (!$link || !mp_link_ok($link,$code)) continue; ?><a href="<?= h($link) ?>" target="_blank" rel="noopener"><?= h(mp_short($code,marketplaces_all()[$code]['name'] ?? $code)) ?> ↗</a><?php endforeach; ?></div>
        <form action="<?= h($editHref) ?>" method="post" data-product-editor><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="visibility" value="1"><label><input type="checkbox" name="published" value="1" <?= $p['published']?'checked':'' ?> data-publication-toggle> На сайте</label></form>
        <?php $discount=$discounts[$p['id']] ?? $defaultDiscount;
        $manualPrices=$manualMarketPrices[$p['id']] ?? [];
        $siteOffer=mp_site_offer($snapshots,$p['sku'],$discount,$manualPrices); ?>
        <div class="row-pricing">
          <form method="post" action="<?= h($editHref) ?>" data-product-editor class="median-row" data-median="<?= h($siteOffer['raw'] ?? '') ?>">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="row_save" value="1"><input type="hidden" name="stamp" value="<?= h($p['updated_at']) ?>">
            <label>Артикул<input name="sku" required value="<?= h($p['sku']) ?>"></label>
            <label>Наличие<input name="quantity" placeholder="Число, много, мало" value="<?= h(setting_raw('row_stock.'.$p['id']) ?? '') ?>"></label>
            <label>Медиана, ₽<output data-base-price><?= $siteOffer ? h(fmt_price($siteOffer['base'])) : '—' ?></output></label>
            <label>Скидка, %<input type="number" step=".01" min="0" max="99" required name="discount" value="<?= h($discount['percent'] ?? 0) ?>"></label>
            <label>Итого<output data-price-preview><?= $siteOffer || $p['price_from'] ? h(fmt_price($siteOffer['current'] ?? ceil($p['price_from']))) : '—' ?></output></label>
            <button type="submit" class="a-btn a-btn-soft">Применить</button>
          </form>
          <details><summary>Цена вручную</summary><form method="post" action="<?= h($editHref) ?>" data-product-editor><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="stamp" value="<?= h($p['updated_at']) ?>"><input type="hidden" name="sku" value="<?= h($p['sku']) ?>"><label>Цена, ₽<input name="price" inputmode="decimal" value="<?= h($p['price_from']) ?>"></label><button>Сохранить</button></form></details>
          <details class="mp-row-edit"><summary>Цены площадок</summary>
            <?php foreach (marketplaces_all() as $code=>$m): $pair=$manualPrices[$code] ?? $snapshots[$code]['items'][$p['sku']] ?? []; ?>
            <form method="post" action="<?= h($editHref) ?>" data-product-editor><?= csrf_field() ?><input type="hidden" name="source" value="<?= h($code) ?>">
              <label><?= h(mp_short($code,$m['name'])) ?> · до скидки<input name="mp_old" inputmode="decimal" value="<?= h($manualPrices[$code]['old'] ?? '') ?>" placeholder="<?= h($pair['old'] ?? '') ?>"></label>
              <label>Текущая<input name="mp_current" inputmode="decimal" value="<?= h($manualPrices[$code]['current'] ?? '') ?>" placeholder="<?= h($pair['current'] ?? '') ?>"></label>
              <button class="a-btn a-btn-soft" name="market_price" value="<?= (int)$p['id'] ?>">Сохранить</button>
            </form>
            <?php endforeach; ?>
            <small>Подсказки в полях — последние значения из API. Покупательская цена показывается только при подтверждённой цене витрины или ручном вводе.</small>
            <small>Очистите оба поля, чтобы вернуть цену из API.</small>
          </details>
          <small class="row-edit-status" data-row-edit-status role="status"></small>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <nav class="list-pages" data-product-continuation aria-label="Загрузка списка товаров">
    <span data-product-progress><?= min($offset+count($rows),$total) ?> из <?= $total ?> товаров</span>
    <?php if ($page<$pages): ?><a class="a-btn a-btn-soft" data-product-next href="<?= h($pageHref($page+1)) ?>">Загрузить ещё</a><?php endif; ?>
    <span class="a-muted" data-product-load-status role="status"></span>
  </nav>
  <?php endif;
  a_foot();
  return;
}

/* ================= порядок (перетаскивание) ================= */
if ($sub === 'order') {
  if (!a_require_post()) json_out(['ok' => false], 405);
  $ids = array_values(array_unique(array_filter(array_map('intval',(array)($_POST['ids'] ?? [])))));
  if (!$ids || count($ids)>100) json_out(['ok'=>false],400);
  $db=db();
  $db->beginTransaction();
  try {
    $slots = q_all('SELECT sort FROM products WHERE id IN ('.implode(',',$ids).') ORDER BY sort,id');
    if (count($slots)!==count($ids)) { $db->rollBack(); json_out(['ok'=>false],409); }
    foreach ($ids as $i=>$id) q('UPDATE products SET sort=? WHERE id=?',[$slots[$i]['sort'],$id]);
    $db->commit();
  } catch (Throwable $e) { $db->rollBack(); throw $e; }
  json_out(['ok' => true]);
}

/* ================= выгрузка ================= */
if ($sub === 'export') {
  $attrs = attributes_all();
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="avto-m-tovary-' . date('Y-m-d') . '.csv"');
  $out = fopen('php://output', 'w');
  fwrite($out, "\xEF\xBB\xBF");
  $mpsAll = marketplaces_all();
  $head = ['Артикул', 'Название', 'Категория', 'Производитель', 'OEM-номер', 'Альтернативные артикулы товара', 'В комплекте', 'Сертификат', 'Ссылка на сертификат', 'Стоимость', 'Наличие', 'На сайте'];
  foreach ($attrs as $at) $head[] = $at['name'] . ($at['unit'] ? ', ' . $at['unit'] : '');
  foreach ($mpsAll as $m) $head[] = 'Ссылка ' . $m['name'];
  $head[] = 'Совместимость';
  fputcsv($out, $head, ';');
  $cats = categories_all(false); $brands = brands_all(false);
  foreach (products_all(true) as $p) {
    $row = [$p['sku'], $p['name'], $cats[$p['category_id']]['name'] ?? '', $brands[$p['brand_id']]['name'] ?? '', $p['oem'], $p['analogs'] ?? '', $p['kit'], $p['cert_no'] ?? '', $p['cert_url'] ?? '', $p['price_from'], stock_label($p['stock']), $p['published'] ? 'да' : 'нет'];
    foreach ($attrs as $at) $row[] = isset($p['attrs'][$at['code']]) ? (is_numeric($p['attrs'][$at['code']]) ? fmt_num($p['attrs'][$at['code']]) : $p['attrs'][$at['code']]) : '';
    foreach ($mpsAll as $code => $m) $row[] = product_links($p)[$code] ?? '';
    $row[] = implode('; ', array_map(fn($c) => trim($c['make_name'] . ' ' . $c['model_name'] . ' ' . years_label($c['year_from'], $c['year_to']) . ' ' . implode('/', $c['bodies']) . ' ' . implode('/', $c['engines'])), $p['compat']));
    fputcsv($out, $row, ';');
  }
  exit;
}

/* ================= загрузка таблицы ================= */
if ($sub === 'import') {
  $report = null;
  if (a_require_post()) {
    $f = $_FILES['csv']['tmp_name'] ?? '';
    $ue = (int)($_FILES['csv']['error'] ?? UPLOAD_ERR_NO_FILE);
    if (in_array($ue, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) flash('Файл больше, чем разрешает хостинг (' . ini_get('upload_max_filesize') . '). Сохраните таблицу без лишних листов или как CSV.', 'err');
    elseif (!$f || !is_uploaded_file($f)) flash('Выберите файл Excel (.xlsx) или CSV.', 'err');
    else {
      $raw = file_get_contents($f);
      try {
        if (substr($raw, 0, 2) === 'PK') {
          // Excel: выгрузки Ozon («Шаблон»), Wildberries и своя таблица
          require_once APP_DIR . '/lib/xlsx.php';
          [$head, $lines] = table_with_header(xlsx_rows($f, ['Шаблон', 'Товары', 'Лист1', 'Sheet1']));
        } else {
          if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1251');
          $raw = preg_replace('~^\xEF\xBB\xBF~', '', $raw);
          $lines = array_map(fn($l) => str_getcsv($l, substr_count($raw, ';') >= substr_count($raw, ',') ? ';' : ','), preg_split("~\r?\n~", trim($raw)));
          $head = array_map(fn($x) => trim(mb_strtolower(str_replace('*', '', $x))), array_shift($lines));
        }
      } catch (Throwable $ex) { flash($ex->getMessage(), 'err'); redirect('/admin/products/import'); }
      $col = function ($row, $names) use ($head) { foreach ($names as $n) { $i = array_search($n, $head, true); if ($i !== false) return trim((string)($row[$i] ?? '')); } return null; };
      if (!empty($_POST['prices_only'])) {
        $db=db();$db->beginTransaction();
        try {
          $total=0;
          foreach ($lines as $n=>$line) {
            if (!array_filter($line)) continue;
            $sku=$col($line,['артикул','артикул продавца','offer_id','sku']);
            $raw=$col($line,['цена','стоимость','цена сайта','цена, руб.']);
            $id=q_val('SELECT id FROM products WHERE sku=?',[$sku]);
            if (!$id || $raw===null || $raw==='') throw new DomainException('Проверьте артикул и цену в строке '.($n+2));
            list_edit_product($id,$sku,list_edit_price($raw));$total++;
          }
          $db->commit();flash('Обновлено цен: '.$total);
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); flash($e instanceof DomainException ? h($e->getMessage()) : 'Не удалось применить цены.', 'err'); }
        redirect('/admin/products/import');
      }
      $upd = 0; $new = 0; $errs = [];
      foreach ($lines as $n => $row) {
        if (!array_filter($row)) continue;
        $sku = $col($row, ['артикул', 'артикул продавца', 'offer_id', 'артикул товара']);
        if ($sku !== null && preg_match('~^обнулить\s~ui', $sku)) continue;   // строки, помеченные в выгрузке на удаление
        if (!$sku) { $errs[] = 'Строка ' . ($n + 2) . ': нет артикула'; continue; }
        $id = q_val('SELECT id FROM products WHERE sku = ?', [$sku]);
        $d = $id ? (draft_get('product', $id) ?: product_snapshot($id)) : ['sku' => $sku, 'name' => '', 'category_id' => null, 'attrs' => [], 'photos' => [], 'compat' => [], 'published' => 0, 'stock' => 'request'];
        $map = ['name' => ['название', 'наименование', 'название товара'], 'oem' => ['oem-номер', 'оригинальные номера', 'оем', 'oem'], 'analogs' => ['альтернативные артикулы товара', 'аналоги', 'номер производителя и аналоги'], 'kit' => ['в комплекте'], 'wb_url' => ['ссылка wildberries', 'ссылка wb', 'cсылка wb', 'wb'], 'ozon_url' => ['ссылка ozon', 'ozon'], 'avito_url' => ['ссылка авито', 'авито', 'avito'], 'cert_no' => ['сертификат', 'декларация', 'номер сертификата'], 'cert_url' => ['ссылка на сертификат'], 'price_from' => ['стоимость', 'цена от', 'цена', 'цена, руб.', 'цена, ₽', 'предельная цена, руб.', 'предельная цена, руб.*', 'цена до скидки', 'текущая цена с учетом скидки, ₽']];
        // выгрузка маркетплейса: у товаров, которые уже есть на сайте, название и номера не трогаем — только ссылки, цену, наличие
        $mpExport = in_array('ндс, %', $head, true) || in_array('предельная цена, руб.', $head, true) || in_array('артикул wb', $head, true);
        foreach ($map as $k => $names) { if ($mpExport && $id && in_array($k, ['name', 'oem', 'analogs', 'kit'], true)) continue; $v = $col($row, $names); if ($v !== null && $v !== '') $d[$k] = in_array($k, ['wb_url', 'ozon_url', 'avito_url'], true) ? mp_clean($v) : $v; }
        $dlinks = draft_links($d);
        foreach (marketplaces_all() as $code => $m) { $v = $col($row, ['ссылка ' . mb_strtolower($m['name']), 'ссылка на ' . mb_strtolower($m['name'])]); if ($v) $dlinks[$code] = mp_clean($v); }
        foreach (['wb', 'ozon', 'avito'] as $k) if (!empty($d[$k . '_url'])) $dlinks[$k] = $d[$k . '_url'];
        // номера товаров на маркетплейсах → ссылки на карточки
        $oz = $col($row, ['ozon sku id', 'sku ozon', 'ozon sku', 'fbo ozon sku id', 'fbs ozon sku id', 'sku']);
        if ($oz && preg_match('~^\d{5,}$~', $oz) && empty($d['ozon_url'])) $d['ozon_url'] = 'https://www.ozon.ru/product/' . $oz . '/';
        $nm = $col($row, ['артикул wb', 'nm id', 'nmid', 'код номенклатуры', 'артикул wildberries']);
        if ($nm && preg_match('~^\d{5,}$~', $nm) && empty($d['wb_url'])) $d['wb_url'] = 'https://www.wildberries.ru/catalog/' . $nm . '/detail.aspx';
        if (!empty($d['ozon_url'])) $dlinks['ozon'] = $d['ozon_url'];
        if (!empty($d['wb_url'])) $dlinks['wb'] = $d['wb_url'];
        $d['links'] = $dlinks;
        if (isset($d['price_from'])) $d['price_from'] = (string)(int)round((float)str_replace([' ', ','], ['', '.'], (string)$d['price_from'])) ?: '';
        if (isset($d['oem'])) $d['oem'] = implode(', ', list_split($d['oem']));
        $cv = $col($row, ['категория']); if ($cv) { $cid = q_val('SELECT id FROM categories WHERE name = ? COLLATE NOCASE', [$cv]); if ($cid) $d['category_id'] = $cid; }
        $bv = $col($row, ['производитель', 'бренд']); if ($bv) { $bid = q_val('SELECT id FROM brands WHERE name = ? COLLATE NOCASE', [$bv]); if ($bid) $d['brand_id'] = $bid; }
        $sv = mb_strtolower((string)$col($row, ['наличие'])); if ($sv) $d['stock'] = strpos($sv, 'налич') === 0 && strpos($sv, 'запрос') === false ? 'in' : (strpos($sv, 'заказ') !== false ? 'order' : 'request');
        foreach (attributes_all() as $at) { $v = $col($row, [mb_strtolower($at['name'] . ($at['unit'] ? ', ' . $at['unit'] : '')), mb_strtolower($at['name'])]); if ($v !== null && $v !== '') $d['attrs'][$at['code']] = $at['type'] === 'number' ? num_clean($v) : $v; }
        if (!$id) {
          if (empty($d['name'])) { $errs[] = "Строка " . ($n + 2) . " ($sku): нет названия"; continue; }
          if (empty($d['category_id'])) { $first = q_val('SELECT id FROM categories ORDER BY sort LIMIT 1'); $d['category_id'] = $first; }
          $id = q_ins('products', ['slug' => slugify($d['name'] . ' ' . $sku), 'sku' => $sku, 'sku_norm' => norm_code($sku), 'name' => $d['name'], 'category_id' => $d['category_id'], 'published' => 0, 'sort' => 1000, 'created_at' => now(), 'updated_at' => now()]);
          $new++;
        } else $upd++;
        $e = product_validate($id, $d);
        if ($e) { $errs[] = "$sku: " . implode(' ', $e); }
        draft_save('product', $id, $d);
      }
      $report = [$upd, $new, $errs];
      flash("Готово: обновлено $upd, новых $new. Изменения сохранены черновиками — проверьте и опубликуйте." . ($errs ? ' Есть замечания ниже.' : ''), $errs ? 'warn' : 'ok');
      $_SESSION['import_errs'] = $errs;
      redirect('/admin/products/import');
    }
  }
  $errs = $_SESSION['import_errs'] ?? []; unset($_SESSION['import_errs']);
  a_head('Загрузка таблицы', '/products');
  ?>
  <div class="a-page-head"><div><a class="a-back" href="/admin/products"><?= a_icon('arrow-left') ?>Товары</a><h1>Загрузка таблицы</h1><p class="a-muted">Массово обновить ссылки, цены, наличие и характеристики или добавить новые товары.</p></div></div>
  <?php if ($errs): ?><div class="a-card a-warn"><h2>Замечания</h2><ul class="a-mini"><?php foreach ($errs as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <div class="a-grid2">
    <form class="a-card" method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <h2>Таблица Excel или CSV</h2>
      <p>Подходит файл Excel (.xlsx) — в том числе выгрузка товаров из личного кабинета Ozon или Wildberries — или CSV. Товары ищутся по артикулу: найденные обновятся, новые создадутся скрытыми.</p>
      <label><input type="checkbox" name="prices_only" value="1"> Только цены · сразу применить к существующим товарам. Столбцы «Артикул» и «Цена».</label>
      <label class="a-drop"><input type="file" name="csv" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required><?= a_icon('plus') ?><span>Выберите файл Excel или CSV</span></label>
      <button class="a-btn a-btn-primary" type="submit">Загрузить</button>
      <p class="a-hint">Все изменения попадают в черновики — на сайте ничего не поменяется, пока вы не опубликуете товары.</p>
    </form>
    <div class="a-card">
      <h2>Какие столбцы понимает</h2>
      <p>Первая строка — заголовки. Обязателен только «Артикул».</p>
      <ul class="a-mini"><li>Артикул, Название, Категория, Производитель</li><li>OEM-номер, Альтернативные артикулы товара, В комплекте</li><li>Ссылка Wildberries, Ссылка Ozon, Ссылка Авито, Стоимость, Наличие</li><li>Сертификат, Ссылка на сертификат</li><li>Из выгрузки Ozon: «Артикул», «Название товара», «Предельная цена», «OEM-номер», «SKU» (станет ссылкой на Ozon); из Wildberries — «Артикул WB» (станет ссылкой на WB)</li><?php foreach (attributes_all() as $at): ?><li><?= h($at['name'] . ($at['unit'] ? ', ' . $at['unit'] : '')) ?></li><?php endforeach; ?></ul>
      <p class="a-hint">Удобно начать с выгрузки: <a href="/admin/products/export">скачайте текущую таблицу</a>, поправьте и загрузите обратно. Совместимость с автомобилями правится в карточке товара.</p>
    </div>
  </div>
  <?php
  a_foot();
  return;
}

/* ================= история товара ================= */
if (ctype_digit($sub) && ($a[2] ?? '') === 'history') {
  $id = (int)$sub;
  $p = q_one('SELECT * FROM products WHERE id = ?', [$id]) ?: redirect('/admin/products');
  if (a_require_post()) {
    $v = q_one("SELECT * FROM versions WHERE id = ? AND entity = 'product' AND entity_id = ?", [(int)$_POST['version'], (string)$id]);
    if ($v) { draft_save('product', $id, json_decode($v['data'], true)); flash('Версия от ' . h(ru_date($v['created_at'])) . ' загружена в черновик. Проверьте и нажмите «Опубликовать».'); }
    redirect('/admin/products/' . $id);
  }
  a_head('История: ' . $p['name'], '/products');
  $vs = versions_list('product', $id, 50);
  ?>
  <div class="a-page-head"><div><a class="a-back" href="/admin/products/<?= $id ?>"><?= a_icon('arrow-left') ?><?= h($p['name']) ?></a><h1>История публикаций</h1><p class="a-muted">Можно вернуть любую версию: она откроется черновиком, сайт не изменится до публикации.</p></div></div>
  <div class="a-card a-card-flush"><?php if (!$vs): ?><p class="a-pad a-muted">Публикаций пока не было.</p><?php endif; ?>
    <ul class="a-timeline"><?php foreach ($vs as $i => $v): ?><li><div><b><?= h($v['note'] ?: 'Опубликовано') ?></b><small><?= h(ru_date($v['created_at'])) ?> · <?= h($v['user_name']) ?></small></div>
      <?php if ($i > 0): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="version" value="<?= (int)$v['id'] ?>"><button class="a-btn a-btn-soft a-btn-sm" type="submit">Вернуть эту версию</button></form><?php else: ?><span class="a-pill a-pill-ok">Текущая</span><?php endif; ?></li><?php endforeach; ?></ul></div>
  <?php
  a_foot();
  return;
}

/* ================= редактирование ================= */
$id = $sub === 'new' ? 0 : (int)$sub;
$row = $id ? q_one('SELECT * FROM products WHERE id = ?', [$id]) : null;
if ($id && !$row) redirect('/admin/products');
$errors = [];

if (a_require_post()) {
  $act = (string)($_POST['action'] ?? 'save');
  if ($act === 'delete' && $id) {
    db()->beginTransaction();
    try { list_delete_product($id); db()->commit(); } catch (Throwable $e) { db()->rollBack(); throw $e; }
    flash('Товар «' . h($row['name']) . '» удалён. Копия осталась в истории правок.');
    redirect('/admin/products');
  }
  if ($act === 'discard' && $id) { draft_drop('product', $id); flash('Черновик удалён, в форме — опубликованная версия.'); redirect('/admin/products/' . $id); }
  if ($act === 'duplicate' && $id) {
    $d = draft_get('product', $id) ?: product_snapshot($id);
    $nsku = $d['sku'] . '-копия'; $k = 2; while (q_val('SELECT id FROM products WHERE sku = ?', [$nsku])) $nsku = $d['sku'] . '-копия-' . $k++;
    $nid = q_ins('products', ['slug' => slugify($d['name'] . ' ' . $nsku), 'sku' => $nsku, 'sku_norm' => norm_code($nsku), 'name' => $d['name'] . ' (копия)', 'category_id' => $d['category_id'], 'published' => 0, 'sort' => (int)$d['sort'] + 1, 'created_at' => now(), 'updated_at' => now()]);
    $d['sku'] = $nsku; $d['name'] .= ' (копия)'; $d['slug'] = ''; $d['published'] = 0;
    draft_save('product', $nid, $d);
    flash('Создана копия. Поменяйте артикул, название и совместимость.');
    redirect('/admin/products/' . $nid);
  }

  // данные формы → массив черновика
  $P = $_POST;
  $d = [];
  foreach (['name', 'slug', 'sku', 'short', 'description', 'oem', 'analogs', 'kit', 'wb_url', 'ozon_url', 'avito_url', 'cert_no', 'cert_url', 'price_from', 'stock', 'badge', 'sort', 'seo_title', 'seo_desc'] as $f) $d[$f] = trim((string)($P[$f] ?? ''));
  $d['links'] = [];
  foreach (marketplaces_all() as $code => $m) $d['links'][$code] = mp_clean(trim((string)($P['links'][$code] ?? '')));
  foreach (['wb', 'ozon', 'avito'] as $k) $d[$k . '_url'] = $d['links'][$k] ?? '';
  $d['cert_no'] = cert_clean($d['cert_no']); $d['delivery'] = !empty($P['delivery']) ? 1 : 0;
  $d['price_from'] = preg_replace('~\D~', '', $d['price_from']);
  $d['category_id'] = (int)($P['category_id'] ?? 0);
  $d['brand_id'] = (int)($P['brand_id'] ?? 0);
  $d['published'] = !empty($P['published']) ? 1 : 0;
  $d['attrs'] = [];
  $atByCode = array_column(attributes_all(), null, 'code');
  foreach ((array)($P['attrs'] ?? []) as $k => $v) {
    $v = trim((string)$v);
    // у чисел убираем пробелы между разрядами («1 000» → 1000) и меняем запятую на точку; текст оставляем как есть
    if (($atByCode[(string)$k]['type'] ?? '') === 'number') $v = num_clean($v);
    $d['attrs'][(string)$k] = $v;
  }
  $d['photos'] = [];
  foreach ((array)($P['photos'] ?? []) as $ph) if (!empty($ph['id'])) $d['photos'][] = ['id' => (int)$ph['id'], 'alt' => trim((string)($ph['alt'] ?? ''))];
  $d['compat'] = [];
  foreach ((array)($P['compat'] ?? []) as $c) {
    if (empty($c['model_id'])) continue;
    $d['compat'][] = ['model_id' => (int)$c['model_id'], 'year_from' => (int)($c['year_from'] ?? 0) ?: null, 'year_to' => (int)($c['year_to'] ?? 0) ?: null,
      'bodies' => implode(', ', (array)($c['bodies'] ?? [])), 'engines' => trim((string)($c['engines'] ?? '')), 'note' => trim((string)($c['note'] ?? ''))];
  }
  if ($act === 'publish' && !$d['published']) $act='unpublish';
  if ($act === 'unpublish') $d['published']=0;

  $errors = product_validate($id, $d);
  if (!$errors || ($act === 'save' && !isset($errors['sku']) && ($id || !isset($errors['name'])))) {
    if (!$id) {
      $id = q_ins('products', ['slug' => $d['slug'] ?: slugify($d['name'] . ' ' . $d['sku']), 'sku' => $d['sku'], 'sku_norm' => norm_code($d['sku']), 'name' => $d['name'], 'category_id' => $d['category_id'] ?: null, 'published' => 0, 'sort' => (int)$d['sort'] ?: 1000, 'created_at' => now(), 'updated_at' => now()]);
    }
    if (in_array($act, ['publish', 'unpublish'], true) && !$errors) {
      product_publish($id, $d, $act === 'publish' ? 'Опубликовано' : 'Снято с сайта');
      flash($act === 'publish' ? 'Опубликовано — изменения уже на сайте. <a href="' . h(product_url(['slug' => q_val('SELECT slug FROM products WHERE id = ?', [$id])])) . '" target="_blank">Посмотреть</a>' : 'Товар скрыт с сайта.');
      redirect('/admin/products/' . $id);
    }
    if ($act === 'save' || $act === 'preview' || $errors) {
      draft_save('product', $id, $d);
      if ($act === 'preview') redirect(product_url(['slug' => q_val('SELECT slug FROM products WHERE id = ?', [$id])]) . '?preview=1');
      if (!$errors) { flash('Черновик сохранён. На сайте пока прежняя версия.'); redirect('/admin/products/' . $id); }
    }
  }
  if ($errors) flash('Проверьте выделенные поля — ' . (in_array($act, ['publish'], true) ? 'публикация не выполнена' : 'черновик сохранён частично') . '.', 'err');
  $row = $id ? q_one('SELECT * FROM products WHERE id = ?', [$id]) : null;
  $data = $d;
} else {
  $data = $id ? (draft_get('product', $id) ?: product_snapshot($id)) : ['name' => '', 'slug' => '', 'sku' => '', 'category_id' => (int)($_GET['cat'] ?? 0), 'brand_id' => 0, 'short' => '', 'description' => '', 'oem' => '', 'analogs' => '', 'kit' => '', 'wb_url' => '', 'ozon_url' => '', 'avito_url' => '', 'cert_no' => '', 'cert_url' => '', 'delivery' => 1, 'price_from' => '', 'stock' => 'request', 'badge' => '', 'sort' => 1000, 'seo_title' => '', 'seo_desc' => '', 'published' => 1, 'attrs' => [], 'photos' => [], 'compat' => []];
}
$dInfo = $id ? draft_info('product', $id) : null;
$cats = categories_all(false);
$brands = brands_all(false);
$makes = q_all('SELECT * FROM makes ORDER BY sort, name');
$models = q_all('SELECT * FROM models ORDER BY sort, name');
$bodies = site('bodies');
$title = $id ? $row['name'] : 'Новый товар';
a_head($title, '/products');
?>
<form class="a-edit" method="post" action="/admin/products/<?= $id ?: 'new' ?>" data-dirty-guard novalidate>
  <?= csrf_field() ?>
  <div class="a-page-head">
    <div><a class="a-back" href="/admin/products"><?= a_icon('arrow-left') ?>Товары</a><h1><?= h($title) ?></h1>
      <p class="a-muted"><?php if ($row): ?><?= a_status_badge($row, (bool)$dInfo) ?> <?php if ($dInfo): ?>черновик от <?= h(ru_date($dInfo['updated_at'])) ?><?= $dInfo['name'] ? ', ' . h($dInfo['name']) : '' ?> · <?php endif; ?>на сайте видна опубликованная версия<?php else: ?>Заполните карточку и нажмите «Опубликовать» или «Сохранить черновик»<?php endif; ?></p></div>
    <?php if ($row): ?><div class="a-head-btns">
      <a class="a-btn a-btn-ghost" href="/admin/products/<?= $id ?>/history"><?= a_icon('clock') ?><span>История</span></a>
      <?php if ($row['published']): ?><a class="a-btn a-btn-ghost" href="<?= h(product_url($row)) ?>" target="_blank"><?= a_icon('external') ?><span>На сайте</span></a><?php endif; ?>
    </div><?php endif; ?>
  </div>

  <nav class="a-steps-nav" aria-label="Разделы карточки товара">
    <a href="#main"><span>1</span>Основное</a><a href="#photos"><span>2</span>Фото</a><a href="#mp"><span>3</span>Цена и ссылки</a><a href="#specs"><span>4</span>Характеристики</a><a href="#compat"><span>5</span>Автомобили</a><a href="#seo"><span>6</span>Поисковики</a>
  </nav>

  <div class="a-edit-grid">
    <div class="a-edit-main">
      <section class="a-card a-step" id="main">
        <h2><span class="a-step-n">1</span>Основное</h2>
        <p class="a-step-hint">Название и артикул видят покупатели в каталоге и в поиске.</p>
        <?= a_field('name', 'Название', $data['name'], ['required' => true, 'error' => $errors['name'] ?? '', 'attrs' => ' data-slug-src', 'placeholder' => 'Газовые упоры багажника LIFTAUTOPRO для Ford Focus II седан']) ?>
        <div class="a-row3">
          <?= a_field('sku', 'Артикул', $data['sku'], ['required' => true, 'error' => $errors['sku'] ?? '', 'placeholder' => 'LAP-10488']) ?>
          <?= a_field('category_id', 'Категория', $data['category_id'], ['type' => 'select', 'options' => ['' => 'Выберите'] + array_column($cats, 'name', 'id'), 'error' => $errors['category_id'] ?? '']) ?>
          <?= a_field('brand_id', 'Производитель', $data['brand_id'], ['type' => 'select', 'options' => ['' => 'Не указан'] + array_column($brands, 'name', 'id')]) ?>
        </div>
        <?= a_field('short', 'Коротко — под названием', $data['short'], ['optional' => true, 'placeholder' => 'Также подходит для…']) ?>
        <?= a_field('description', 'Описание', $data['description'], ['type' => 'textarea', 'rows' => 8, 'hint' => 'Пустая строка — новый абзац. «- » в начале строки — пункт списка. **жирный**. Ссылка: [текст](/catalog).']) ?>
        <div class="a-row2">
          <?= a_field('oem', 'OEM-номер', $data['oem'], ['type' => 'textarea', 'rows' => 3, 'optional' => true, 'hint' => 'Через запятую. По ним работает поиск.']) ?>
          <?= a_field('kit', 'В комплекте', $data['kit'], ['optional' => true, 'placeholder' => '2 шт.']) ?>
        </div>
        <div class="a-row2">
          <?= a_field('cert_no', 'Сертификат или декларация', $data['cert_no'] ?? '', ['optional' => true, 'error' => $errors['cert_no'] ?? '', 'placeholder' => 'ЕАЭС RU С-AE.НА72.В.00863/24', 'hint' => 'Номер покажем в характеристиках. Если товар не подлежит обязательной сертификации — оставьте пустым.']) ?>
          <?= a_field('cert_url', 'Ссылка на сертификат в реестре', $data['cert_url'] ?? '', ['type' => 'url', 'optional' => true, 'error' => $errors['cert_url'] ?? '', 'placeholder' => 'https://pub.fsa.gov.ru/rss/certificate/view/…/baseInfo', 'hint' => 'Найдите сертификат на pub.fsa.gov.ru и скопируйте адрес страницы. Номер на сайте станет ссылкой.']) ?>
        </div>
        <?= a_field('analogs', 'Альтернативные артикулы товара', $data['analogs'] ?? '', ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'hint' => 'Номера этой детали в каталогах других производителей, через точку с запятой. Поиск находит товар и по ним.']) ?>
      </section>

      <section class="a-card a-step" id="photos">
        <h2><span class="a-step-n">2</span>Фото</h2>
        <p class="a-step-hint">Первое фото — главное в каталоге. Можно загрузить сразу несколько.</p>
        <div class="a-photos" data-photos>
          <?php foreach ($data['photos'] as $i => $ph): $r = photo_row($ph['id']); if (!$r) continue; ?>
            <div class="a-ph" draggable="true"><img src="<?= h(img_url($r, 400)) ?>" alt=""><input type="hidden" name="photos[<?= $i ?>][id]" value="<?= (int)$r['id'] ?>"><input class="a-ph-alt" name="photos[<?= $i ?>][alt]" value="<?= h($ph['alt']) ?>" placeholder="Подпись к фото" aria-label="Подпись к фото"><button type="button" class="a-ph-del" data-ph-del aria-label="Убрать фото"><?= a_icon('close') ?></button></div>
          <?php endforeach; ?>
        </div>
        <label class="a-drop" data-ph-drop><input type="file" accept="image/jpeg,image/png,image/webp" multiple hidden data-ph-input><?= a_icon('photo') ?><span><b>Добавить фото</b><small>Перетащите сюда или нажмите. JPG, PNG, WebP до 20 МБ — уменьшим и сожмём сами.</small></span></label><p class="a-hint">Рекомендуемый размер 1200 × 1600 px. Для фото на прозрачном фоне подойдёт PNG.</p>
        <p class="a-hint">Порядок меняется перетаскиванием.</p>
      </section>

      <section class="a-card a-step" id="mp">
        <h2><span class="a-step-n">3</span>Цена и где купить</h2>
        <p class="a-step-hint">Вставьте ссылки на товар на площадках — на сайте появятся кнопки. Ссылки и цены можно подтянуть автоматически: «Товары» → «Маркетплейсы». Метки рекламы из ссылок убираются сами.</p>
        <?php $dl = draft_links($data); $mpsAll = marketplaces_all(); ?>
        <div class="a-row2 a-mp-links">
          <?php foreach ($mpsAll as $code => $m): $dom = list_split($m['domains'] ?? '')[0] ?? ''; ?>
            <?= a_field('links[' . $code . ']', 'Ссылка на ' . $m['name'] . ((int)$m['active'] ? '' : ' (кнопка выключена)'), $dl[$code] ?? '', ['type' => 'url', 'optional' => true, 'placeholder' => 'https://' . ($dom ?: '…') . '/…', 'error' => $errors['link_' . $code] ?? '', 'attrs' => ' data-mp-url="' . h($code) . '"']) ?>
          <?php endforeach; ?>
        </div>
        <p class="a-hint">Площадки — кнопки, их названия, цвета и логотипы — в разделе <a href="/admin/products/mp#stores">«Товары» → «Маркетплейсы»</a>: там же можно добавить свою площадку или выключить ненужную.</p>
        <?= a_check('delivery', 'Показывать «Доставка по России»', !isset($data['delivery']) || !empty($data['delivery']), 'Строка в карточке со ссылкой на страницу «Доставка и оплата». Выключите, если этот товар не отправляем.') ?>
        <div class="a-row3">
          <?= a_field('stock', 'Наличие', $data['stock'], ['type' => 'select', 'options' => ['request' => 'По запросу', 'in' => 'В наличии', 'order' => 'Под заказ']]) ?>
          <?= a_field('price_from', 'Стоимость, ₽', $data['price_from'], ['optional' => true, 'attrs' => ' inputmode="numeric"', 'hint' => 'Пусто — цена не показывается.']) ?>
          <?= a_field('badge', 'Метка на фото', $data['badge'], ['optional' => true, 'placeholder' => 'Новинка', 'attrs' => ' list="badges"']) ?>
          <datalist id="badges"><option value="Новинка"><option value="Хит продаж"><option value="Скоро в продаже"></datalist>
        </div>
      </section>

      <section class="a-card a-step" id="specs">
        <div class="a-card-head"><h2><span class="a-step-n">4</span>Характеристики</h2><a href="/admin/attributes" class="a-link-sm">Добавить характеристику</a></div>
        <div class="a-row3">
          <?php foreach (attributes_all() as $at): $v = $data['attrs'][$at['code']] ?? ''; ?>
            <?= a_field('attrs[' . $at['code'] . ']', $at['name'] . ($at['unit'] ? ', ' . $at['unit'] : ''), is_numeric($v) ? str_replace('.', ',', rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.')) : $v, ['optional' => true, 'error' => $errors['attr_' . $at['code']] ?? '', 'attrs' => $at['type'] === 'number' ? ' inputmode="decimal"' : '']) ?>
          <?php endforeach; ?>
        </div>
      </section>

      <section class="a-card a-step" id="compat">
        <div class="a-card-head"><h2><span class="a-step-n">5</span>К каким машинам подходит</h2><a href="/admin/cars" class="a-link-sm">Справочник автомобилей</a></div>
        <p class="a-step-hint">По этим строкам работает подбор по автомобилю. Не отметили кузов или двигатель — значит, подходит к любому.</p>
        <?php if (!empty($errors['compat'])): ?><p class="a-err"><?= h($errors['compat']) ?></p><?php endif; ?>
        <div class="a-compat" data-compat>
          <?php foreach ($data['compat'] as $i => $c) a_compat_row($i, $c, $makes, $models, $bodies); ?>
        </div>
        <template data-compat-tpl><?php a_compat_row('__i__', ['model_id' => 0, 'year_from' => '', 'year_to' => '', 'bodies' => '', 'engines' => '', 'note' => ''], $makes, $models, $bodies); ?></template>
        <button class="a-btn a-btn-soft" type="button" data-compat-add><?= a_icon('plus') ?>Добавить автомобиль</button>
        <script type="application/json" data-models><?= json_encode(array_map(fn($m) => ['id' => (int)$m['id'], 'mk' => (int)$m['make_id'], 'n' => $m['name'], 'yf' => $m['year_from'], 'yt' => $m['year_to'], 'b' => list_split($m['bodies'])], $models), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
      </section>

      <section class="a-card a-step a-step-opt" id="seo">
        <h2><span class="a-step-n">6</span>Для Яндекса и Google <span class="a-opt">можно не заполнять</span></h2>
        <p class="a-step-hint">Если пусто — заголовок и описание соберутся сами из названия, артикула и автомобилей.</p>
        <?= a_field('seo_title', 'Заголовок страницы', $data['seo_title'], ['optional' => true, 'attrs' => ' maxlength="90" data-count="70"']) ?>
        <?= a_field('seo_desc', 'Описание для поиска', $data['seo_desc'], ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'attrs' => ' maxlength="250" data-count="160"']) ?>
        <div class="a-row2">
          <?= a_field('slug', 'Адрес страницы', $data['slug'], ['optional' => true, 'error' => $errors['slug'] ?? '', 'hint' => 'Латиница и дефис. Пусто — соберётся из названия. Менять у опубликованного товара не стоит: старые ссылки перестанут работать.', 'attrs' => ' data-slug']) ?>
          <?= a_field('sort', 'Порядок', $data['sort'], ['attrs' => ' inputmode="numeric"', 'hint' => 'Меньше — выше в каталоге.']) ?>
        </div>
      </section>
    </div>

    <aside class="a-edit-side">
      <section class="a-card a-sticky-actions">
        <h2>Публикация</h2>
        <?= a_check('published', 'Показывать на сайте', !empty($data['published']), 'Снимите, чтобы скрыть товар') ?>
        <div class="a-actions">
          <button class="a-btn a-btn-primary a-btn-block" type="submit" name="action" value="publish"><?= a_icon('check') ?>Опубликовать</button>
          <button class="a-btn a-btn-soft a-btn-block" type="submit" name="action" value="save" data-hotkey="s">Сохранить черновик</button>
          <button class="a-btn a-btn-ghost a-btn-block" type="submit" name="action" value="preview" formtarget="_blank"><?= a_icon('external') ?>Предпросмотр</button>
        </div>
        <?php if ($row): ?>
        <div class="a-actions-more">
          <?php if ($dInfo): ?><button class="a-link-btn" type="submit" name="action" value="discard" data-confirm="Удалить черновик и вернуть опубликованную версию?">Отменить черновик</button><?php endif; ?>
          <button class="a-link-btn" type="submit" name="action" value="duplicate">Сделать копию</button>
          <button class="a-link-btn a-danger" type="submit" name="action" value="delete" data-confirm="Удалить товар «<?= h($row['name']) ?>»? Его можно будет найти в истории правок.">Удалить товар</button>
        </div>
        <?php endif; ?>
        <p class="a-hint">Ctrl + S — сохранить черновик.</p>
      </section>
    </aside>
  </div>
</form>
<?php
a_foot();

function a_compat_row($i, $c, $makes, $models, $bodies) {
  $mid = (int)($c['model_id'] ?? 0);
  $mk = 0; foreach ($models as $m) if ($m['id'] == $mid) $mk = $m['make_id'];
  $sel = list_split($c['bodies'] ?? '');
  ?>
  <div class="a-crow" data-crow>
    <div class="a-field"><label>Марка</label><select data-c-make><option value="">—</option><?php foreach ($makes as $m): ?><option value="<?= (int)$m['id'] ?>"<?= $mk == $m['id'] ? ' selected' : '' ?>><?= h($m['name']) ?></option><?php endforeach; ?></select></div>
    <div class="a-field"><label>Модель</label><select name="compat[<?= $i ?>][model_id]" data-c-model><option value="">—</option><?php foreach ($models as $m): if ($m['make_id'] != $mk) continue; ?><option value="<?= (int)$m['id'] ?>"<?= $mid == $m['id'] ? ' selected' : '' ?>><?= h($m['name']) ?></option><?php endforeach; ?></select></div>
    <div class="a-field a-yrs"><label>Годы</label><div class="a-range"><input name="compat[<?= $i ?>][year_from]" value="<?= h($c['year_from'] ?? '') ?>" inputmode="numeric" placeholder="с" aria-label="Год с"><span>—</span><input name="compat[<?= $i ?>][year_to]" value="<?= h($c['year_to'] ?? '') ?>" inputmode="numeric" placeholder="по" aria-label="Год по"></div></div>
    <div class="a-field a-bodies"><span class="a-lbl">Кузов</span><div class="a-chips"><?php foreach ($bodies as $b): ?><label class="a-chip"><input type="checkbox" name="compat[<?= $i ?>][bodies][]" value="<?= h($b) ?>"<?= in_array($b, $sel, true) ? ' checked' : '' ?>><span><?= h($b) ?></span></label><?php endforeach; ?></div></div>
    <div class="a-field"><label>Двигатель, л</label><input name="compat[<?= $i ?>][engines]" value="<?= h($c['engines'] ?? '') ?>" placeholder="1.6, 2.0"></div>
    <div class="a-field"><label>Примечание</label><input name="compat[<?= $i ?>][note]" value="<?= h($c['note'] ?? '') ?>" placeholder="необязательно"></div>
    <button type="button" class="a-icon-btn a-crow-del" data-crow-del aria-label="Убрать строку"><?= a_icon('trash') ?></button>
  </div>
  <?php
}
