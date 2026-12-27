<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
$sub = $a[1] ?? '';
if ($sub === 'mp') { require __DIR__ . '/marketplaces.php'; return; }

require_once APP_DIR.'/lib/product_list_edit.php';
require_once __DIR__.'/product-spec-fields.php';
require_once __DIR__.'/product-attention.php';
if ($sub==='attention' && a_require_post()) {
  $id=(int)($_POST['id'] ?? 0);
  $reason=is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '';
  $db=db();
  $db->beginTransaction();
  try {
    // Write the individual decision atomically so two tabs can acknowledge different reasons.
    if (isset(products_all(true)[$id]) && isset(product_attention_reasons(products_all(true)[$id])[$reason])) {
      $key='product_attention.'.$id;
      q("INSERT INTO settings(key,value,updated_at) VALUES (?,json_object(?,1),?)
         ON CONFLICT(key) DO UPDATE SET value=json_patch(settings.value,excluded.value),updated_at=excluded.updated_at",
        [$key,$reason,now()]);
    }
    $db->commit();
  } catch (Throwable $e) {
    $db->rollBack();
    throw $e;
  }
  $back=['st'=>'attention'];
  foreach (['q','cat','brand','src','sort','assign','page'] as $filter) {
    if (is_string($_GET[$filter] ?? null)) $back[$filter]=mb_substr($_GET[$filter],0,120);
  }
  redirect('/admin/products?'.http_build_query($back));
}
if ($sub === 'list-edit' && a_require_post()) {
  $db=db();
  $inline = ($_SERVER['HTTP_X_PRODUCT_EDIT'] ?? '')==='1';
  $idsInput = (array)($_POST['ids'] ?? []);
  if (isset($_POST['selected_ids']) && is_string($_POST['selected_ids'])) {
    $idsInput = explode(',',$_POST['selected_ids'],10001);
  }
  try {
    if (count($idsInput)>10000 && !isset($_POST['discount_all'])) {
      throw new DomainException('Для групповой правки выберите до 10 000 товаров. Уточните фильтры.');
    }
    $db->beginTransaction();
    if (isset($_POST['discount_selected']) || isset($_POST['discount_all']) || isset($_POST['discount_one'])) {
      $percent = wb_discount_value($_POST['discount'] ?? '');
      $rules = mp_discount_rules();
      $all = isset($_POST['discount_all']);
      if ($all) {
        setting_save('mp_discount_default', ['percent'=>$percent]);
        $ids = array_keys($rules);
      } else {
        $ids = isset($_POST['discount_one']) ? [(int)$_POST['discount_one']] : array_unique(array_filter(array_map('intval', $idsInput)));
        if (!$ids) throw new DomainException('Выберите товары.');
      }
      foreach ($ids as $id) {
        if (!q_val('SELECT id FROM products WHERE id=?', [$id])) continue;
        $rule = (array)($rules[$id] ?? []);
        $rule['percent'] = $percent;
        setting_save('mp_discount.'.$id, $rule);
      }
      $message = $all ? 'Скидка применена ко всему каталогу.' : 'Скидка сохранена.';
    } elseif (isset($_POST['bulk_certificate'])) {
      $url=cert_registry_url((string)($_POST['bulk_cert_url'] ?? ''));
      $number=cert_clean($_POST['bulk_cert_no'] ?? '');
      if ($url==='') throw new DomainException('Вставьте ссылку на конкретный сертификат или декларацию из реестра Росаккредитации.');
      $ids=array_values(array_unique(array_filter(array_map('intval',$idsInput),fn($id)=>$id>0)));
      if (!$ids) throw new DomainException('Отметьте товары для привязки сертификата.');
      $items=q_all('SELECT id,cert_no FROM products WHERE id IN ('.implode(',',$ids).')');
      if (!$items) throw new DomainException('Выбранные товары отсутствуют. Обновите список.');
      $replaceNumber=$number!=='';
      if ($replaceNumber && (mb_strlen($number)>100 || cert_number_key($number)==='')) {
        throw new DomainException('Укажите действительный номер документа длиной до 100 символов.');
      }
      if (!$replaceNumber) {
        $existing=array_unique(array_filter(array_map(fn($item)=>cert_number_key($item['cert_no']),$items)));
        if (count($existing)!==1) throw new DomainException('Введите номер документа, чтобы применить одну ссылку к товарам с разными номерами.');
        foreach ($items as $item) {
          if (cert_number_key($item['cert_no'])!=='') { $number=$item['cert_no']; break; }
        }
      }
      foreach ($items as $item) {
        $targetNumber=$replaceNumber || cert_number_key($item['cert_no'])==='' ? $number : $item['cert_no'];
        list_assign_certificate((int)$item['id'],$targetNumber,$url,$replaceNumber);
      }
      $message=($replaceNumber ? 'Номер и ссылка документа обновлены. Товаров: ' : 'Ссылка документа привязана. Товаров: ').count($items).'.';
    } elseif (isset($_POST['certificate_table'])) {
      $input = trim((string)($_POST['certificate_rows'] ?? ''));
      if ($input==='' || strlen($input)>500000) throw new DomainException('Вставьте таблицу из трёх столбцов. Максимум 2 000 строк за раз.');
      $lines=preg_split('~\R~u',$input) ?: [];
      if (count($lines)>2001) throw new DomainException('Максимум 2 000 строк за раз.');
      $seen=[];
      foreach ($lines as $i=>$line) {
        if (trim($line)==='') continue;
        $cells=array_map('trim',explode("\t",$line));
        if (count($cells)===1) $cells=array_map('trim',str_getcsv($line,';','"',''));
        [$sku,$number,$url]=array_pad($cells,3,'');
        if ($i===0 && product_spec_label_key($sku)==='артикул') continue;
        $number=cert_clean($number);
        $url=cert_registry_url($url);
        if (count($cells)!==3 || $sku==='' || $number==='' || mb_strlen($number)>100 || $url==='') {
          throw new DomainException('Строка '.($i+1).': проверьте артикул, номер и адрес открытого документа.');
        }
        $ids=q_all('SELECT id FROM products WHERE sku=? COLLATE NOCASE',[$sku]);
        if (count($ids)!==1) throw new DomainException('Строка '.($i+1).': нужен точный артикул одного товара.');
        $id=(int)$ids[0]['id'];
        if (isset($seen[$id]) && $seen[$id]!==[$number,$url]) throw new DomainException('Строка '.($i+1).': для артикула указаны разные документы.');
        $seen[$id]=[$number,$url];
      }
      if (!$seen) throw new DomainException('В таблице нет товаров.');
      foreach ($seen as $id=>[$number,$url]) list_assign_certificate($id,$number,$url);
      $message='Документы привязаны. Товаров: '.count($seen).'.';
    } elseif (isset($_POST['bulk_source'])) {
      $source = (string)($_POST['bulk_price_source'] ?? '');
      if (!isset(mp_price_sources()[$source])) throw new DomainException('Выберите источник цены.');
      $ids = array_values(array_unique(array_filter(array_map('intval',$idsInput),fn($id)=>$id>0)));
      if (!$ids) throw new DomainException('Отметьте товары, у которых меняется цена.');
      $rules = mp_discount_rules();
      $default = (array)mp_discount_default();
      $changed = 0;
      foreach ($ids as $id) {
        if (!q_val('SELECT id FROM products WHERE id=?',[$id])) continue;
        $rule = (array)($rules[$id] ?? $default);
        setting_save('mp_discount.'.$id,['source'=>$source]+$rule);
        $changed++;
      }
      $message = 'Источник цены «'.mp_price_sources()[$source].'» применён. Товаров: '.$changed.'.';
    } elseif (isset($_POST['bulk_category'])) {
      $category = (int)($_POST['bulk_category_id'] ?? 0);
      if (!isset(categories_all(false)[$category])) throw new DomainException('Выберите категорию для переноса.');
      $ids = array_values(array_unique(array_filter(array_map('intval', $idsInput))));
      if (!$ids) throw new DomainException('Отметьте товары для переноса.');
      $changed = 0;
      foreach ($ids as $id) {
        $product = product_snapshot($id);
        if (!$product || (int)$product['category_id'] === $category) continue;
        q('UPDATE products SET category_id=?,updated_at=? WHERE id=?', [$category, now(), $id]);
        if ($draft = draft_get('product', $id)) {
          $draft['category_id'] = $category;
          draft_save('product', $id, $draft);
        }
        version_add('product', $id, product_snapshot($id), 'publish', 'Перенос в категорию из списка');
        $changed++;
      }
      $message = 'Перенесено товаров: '.$changed.'.';
    } elseif (isset($_POST['visibility'])) {
      $id=(int)$_POST['id'];
      $product=product_snapshot($id);
      if (!$product) throw new DomainException('Товар отсутствует.');
      if (isset($_POST['stamp']) && $_POST['stamp']!==q_val('SELECT updated_at FROM products WHERE id=?',[$id])) {
        throw new DomainException('Товар изменился. Обновите список.');
      }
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
      $original=q_one('SELECT sku,name,category_id,updated_at,rating_override,price_from FROM products WHERE id=?',[$id]);
      if (!$original || $original['updated_at']!==($_POST['stamp'] ?? '')) throw new DomainException('Обновите строку: товар изменился.');
      $sku=trim($_POST['sku'] ?? '');
      if ($sku==='' || mb_strlen($sku)>120 || q_val('SELECT id FROM products WHERE sku=? AND id!=?',[$sku,$id])) throw new DomainException('Проверьте артикул.');
      if ($original['sku']!==$sku && ($issue=product_package_change($id,['sku'=>$sku]))) throw new DomainException($issue);
      $name = trim((string)($_POST['product_name'] ?? $original['name']));
      $category = (int)($_POST['category_id'] ?? $original['category_id']);
      if ($name === '' || mb_strlen($name) > 250) throw new DomainException('Укажите название до 250 символов.');
      if ($category && !isset(categories_all(false)[$category])) throw new DomainException('Выберите категорию из списка.');
      $category = $category ?: null;
      $stock=mb_strtolower(trim($_POST['quantity'] ?? ''));
      if (!preg_match('~^(?:[0-9]{1,8}|много|мало)?$~uD',$stock)) throw new DomainException('Введите количество, «много» или «мало».');
      $pct=wb_discount_value($_POST['discount'] ?? '0');
      $source = (string)($_POST['price_source'] ?? 'median');
      if (!isset(mp_price_sources()[$source])) throw new DomainException('Выберите источник цены.');
      // Ручная цена и остальные поля строки фиксируются одной транзакцией.
      $priceChanged = array_key_exists('price',$_POST) && (string)$_POST['price'] !== (string)$original['price_from'];
      if ($priceChanged) {
        $price = list_edit_price((string)$_POST['price']);
        q('UPDATE products SET price_from=? WHERE id=?',[$price,$id]);
        setting_save('manual_price.'.$id,$price!==null);
        if ($source==='manual' && $price===null) $source='median';
      }
      $rating=array_key_exists('rating_override',$_POST) ? product_rating_override($_POST['rating_override']) : $original['rating_override'];
      $currentLinks=draft_links(product_snapshot($id));
      $newLinks=$currentLinks;
      foreach (marketplaces_all() as $code=>$market) {
        $raw=$_POST['links'][$code] ?? null;
        if (!is_string($raw)) continue;
        $url=mp_clean($raw);
        if ($code==='avito') $url=mp_avito_form_link((string)($currentLinks[$code]??''),$url,(string)($_POST['avito_url_stamp']??''));
        if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || !mp_link_ok($url,$code))) {
          throw new DomainException('Проверьте ссылку на '.$market['name'].'.');
        }
        if ($url==='') unset($newLinks[$code]); else $newLinks[$code]=$url;
      }
      if ($newLinks!==$currentLinks) product_links_save($id,$newLinks);
      if ($sku!==$original['sku']) list_block_sku($original['sku']);
      q('UPDATE products SET sku=?,sku_norm=?,name=?,category_id=?,rating_override=?,updated_at=? WHERE id=?',[$sku,norm_code($sku),$name,$category,$rating,now(),$id]);
      $draft=draft_get('product',$id);
      $values=a_product_spec_values([$id])[$id] ?? [];
      $incoming=is_array($_POST['attrs'] ?? null) ? $_POST['attrs'] : [];
      foreach (attributes_all() as $attribute) {
        $code=$attribute['code'];
        if (!isset($incoming[$code]) || !is_string($incoming[$code])) continue;
        $value=trim($incoming[$code]);
        $number=$attribute['type']==='number';
        if ($number) $value=num_clean($value);
        if (($number && $value!=='' && !is_numeric($value)) || (!$number && mb_strlen($value)>300)) {
          throw new DomainException('Проверьте поле «'.$attribute['name'].'».');
        }
        $old=$values[$code] ?? '';
        if ($number && $value!=='' && is_numeric($old) && (float)$old===(float)$value) continue;
        if ((string)$old===$value) continue;
        if ($value==='') q('DELETE FROM product_attrs WHERE product_id=? AND attribute_id=?',[$id,$attribute['id']]);
        else q('INSERT OR REPLACE INTO product_attrs(product_id,attribute_id,value_num,value_text) VALUES (?,?,?,?)',[$id,$attribute['id'],$number?(float)$value:null,$number?null:$value]);
        if ($draft) $draft['attrs'][$code]=$value;
      }
      if ($draft) {
        if ($newLinks!==$currentLinks) {
          $draft['links']=draft_links($draft);
          foreach (array_unique(array_merge(array_keys($currentLinks),array_keys($newLinks))) as $code) {
            if (($newLinks[$code] ?? '')===($currentLinks[$code] ?? '')) continue;
            $draft['links'][$code]=$newLinks[$code] ?? '';
          }
          foreach (['wb','ozon','avito'] as $code) $draft[$code.'_url']=$draft['links'][$code] ?? '';
        }
        $draft['sku']=$sku;
        if ($priceChanged) $draft['price_from']=$price;
        if ($name !== $original['name']) $draft['name']=$name;
        if ($category !== $original['category_id']) $draft['category_id']=$category;
        if ($rating !== ($original['rating_override'] === null ? null : (float)$original['rating_override'])) $draft['rating_override']=$rating;
        draft_save('product',$id,$draft);
      }
      setting_save('row_stock.'.$id,$stock);
      $rule = ['source'=>$source,'percent'=>$pct];
      if (isset($_POST['market_settings'])) {
        $rule['markets'] = array_values(array_intersect(array_keys(mp_price_markets()), array_filter((array)($_POST['markets'] ?? []), 'is_string')));
        $prices = setting_raw('mp_prices.'.$id) ?: [];
        foreach (array_keys(mp_price_markets()) as $code) {
          if (!array_key_exists($code, (array)($_POST['manual_market'] ?? []))) continue;
          $entered = list_edit_price((string)$_POST['manual_market'][$code]);
          if ($entered === null) unset($prices[$code]);
          elseif ((float)($prices[$code]['current'] ?? 0) !== $entered) $prices[$code] = ['current'=>$entered,'old'=>null,'kind'=>'verified'];
        }
        setting_save('mp_prices.'.$id, $prices);
      }
      setting_save('mp_discount.'.$id,$rule);
      version_add('product', $id, product_snapshot($id), 'publish', 'Изменение в списке товаров');
      $message='Изменения сохранены.';
    } elseif (isset($_POST['market_price'])) {
      $id = (int)$_POST['market_price'];
      $source = (string)($_POST['source'] ?? '');
      if (!q_val('SELECT 1 FROM products WHERE id=?',[$id]) || !isset(marketplaces_all()[$source])) throw new DomainException('Выберите товар и площадку.');
      $current = list_edit_price($_POST['mp_current'] ?? '');
      $old = list_edit_price($_POST['mp_old'] ?? '');
      if (($current !== null && $current <= 0) || ($old !== null && ($current === null || $old <= $current))) throw new DomainException('Исходная цена должна быть выше текущей. Чтобы вернуть автозагрузку, очистите обе цены.');
      $prices = setting_raw('mp_prices.'.$id) ?: [];
      if ($current === null) unset($prices[$source]); else $prices[$source] = ['current'=>$current,'old'=>$old,'kind'=>'card'];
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
    avito_touch();
    $db->commit();
    if ($inline) {
      $rowId=(int)($_POST['market_price'] ?? $_POST['discount_one'] ?? $_POST['id'] ?? 0);
      $value=q_one('SELECT id,sku,name,category_id,published,price_from,rating_override,updated_at,wb_url,ozon_url,avito_url FROM products WHERE id=?',[$rowId]);
      $hasManual=(bool)setting_raw('manual_price.'.$rowId);
      $manual=mp_manual_price_rows([$rowId])[$rowId] ?? [];
      $rules=mp_discount_rules();
      $rule = $rules[$rowId] ?? mp_discount_default();
      $source = mp_offer_source($rule, $hasManual);
      $priceProduct = $value ? [$rowId=>$value] : [];
      product_links_load($priceProduct);
      mp_avito_filter_links($priceProduct,true);
      if ($value) $value['avito_url']=$priceProduct[$rowId]['links']['avito']??'';
      $inputs = mp_calculation_inputs(setting_raw('mp_display_prices') ?: [], $priceProduct[$rowId] ?? ['sku'=>''], $manual, $rule);
      $preview = mp_calculate_offer($inputs, $source, $rule);
      $rowLinks=[];
      if (isset($_POST['row_save'])) foreach (product_links($priceProduct[$rowId] ?? []) as $code=>$url) {
        if ($url && mp_link_ok($url,$code)) $rowLinks[]=['code'=>$code,'url'=>$url,'label'=>mp_short($code,marketplaces_all()[$code]['name'] ?? $code)];
      }
      $wbNm=mp_wb_product_nm($priceProduct[$rowId] ?? []);
      $sales=$wbNm!=='' ? setting_raw('wb_sales_by_listing') : null;
      json_out(['ok'=>true,'message'=>$message,'product'=>$value,'links'=>isset($_POST['row_save']) ? $rowLinks : null,'source'=>$source,'inputs'=>$inputs,
        'avitoLabel'=>$priceProduct[$rowId]['avito_label']??'', 'avitoStamp'=>hash('sha256',mp_clean($value['avito_url']??'')),
        'wbNm'=>$wbNm,'wbOrders'=>$sales ? (int)($sales[$wbNm] ?? 0) : null,
        'discount'=>$rule['percent'] ?? 0,'manual'=>$manual,'stats'=>mp_offer_stats($preview),
        'category'=>$value ? (categories_all(false)[$value['category_id']]['name'] ?? 'Без категории') : '',
        'quantity'=>setting_raw('row_stock.'.$rowId), 'price'=>$preview ? fmt_price($preview['current']) : 'По запросу']);
    }
    flash($message);
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $message=$e instanceof DomainException ? $e->getMessage() : 'Не удалось сохранить изменения.';
    if ($inline) json_out(['ok'=>false,'message'=>$message],422);
    flash(h($message),'err');
  }
  if (isset($_POST['bulk_category'],$_POST['category_assignment']) && (int)$_POST['category_assignment']===(int)($_POST['bulk_category_id'] ?? 0) && isset(categories_all(false)[(int)$_POST['category_assignment']])) {
    redirect('/admin/products?cat='.(int)$_POST['category_assignment']);
  }
  $back = array_filter(['q'=>mb_substr((string)($_GET['q'] ?? ''),0,120), 'cat'=>(int)($_GET['cat'] ?? 0),
    'brand'=>(int)($_GET['brand'] ?? 0),'st'=>(string)($_GET['st'] ?? ''), 'src'=>(string)($_GET['src'] ?? ''), 'sort'=>(string)($_GET['sort'] ?? '')]);
  redirect('/admin/products?'.http_build_query($back));
}
/* ================= список ================= */
if ($sub === '') {
  // A restored tab needs just the current destinations, not a second full catalogue.
  if (($_SERVER['HTTP_X_PRODUCT_AVITO']??'')==='1' && $_SERVER['REQUEST_METHOD']==='GET') {
    $links=[];
    foreach (q("SELECT p.id,coalesce(pl.url,p.avito_url,'') AS url FROM products p
      LEFT JOIN product_links pl ON pl.product_id=p.id AND pl.mp_id=(SELECT id FROM marketplaces WHERE code='avito')") as $r) {
      $links[$r['id']]=['links'=>['avito'=>$r['url']]];
    }
    mp_avito_filter_links($links,true);
    $result=[];
    foreach ($links as $id=>$entry) {
      $url=$entry['links']['avito']??'';
      if ($url!=='' && !mp_link_ok($url,'avito')) $url='';
      if ($url!=='' || $entry['avito_label']!=='') $result[$id]=[$entry['avito_label'],$url,hash('sha256',mp_clean($url))];
    }
    json_out(['avito'=>$result,'emptyStamp'=>hash('sha256','')]);
  }
  $scrollPage = ($_SERVER['HTTP_X_PRODUCT_PAGE'] ?? '') === '1';
  $fragment = $scrollPage || ($_SERVER['HTTP_X_PRODUCT_ROWS'] ?? '') === '1';
  $filterUpdate = ($_SERVER['HTTP_X_PRODUCT_FILTER'] ?? '') === '1';
  $indexOnly = ($_SERVER['HTTP_X_PRODUCT_INDEX'] ?? '') === '1';
  $selectionOnly = ($_SERVER['HTTP_X_PRODUCT_SELECTION'] ?? '') === '1';
  $editorBatch = ($_SERVER['HTTP_X_PRODUCT_EDITORS'] ?? '') === '1';
  $editorIds = $editorBatch ? array_values(array_unique(array_filter(array_map('intval',explode(',',(string)($_GET['editor_ids'] ?? ''),17)),fn($id)=>$id>0))) : [];
  if ($editorBatch && (!$editorIds || count($editorIds)>16)) { http_response_code(400); return; }
  $assign=(int)($_GET['assign'] ?? 0);
  $assignCategory=categories_all(false)[$assign] ?? null;
  if (!$assignCategory) $assign=0;
  $qs = trim((string)($_GET['q'] ?? ''));
  $fc = (int)($_GET['cat'] ?? 0);
  $fs = (string)($_GET['st'] ?? '');
  $mpHistory = "SELECT MAX(v.created_at) FROM versions v WHERE v.entity='product' AND v.entity_id=CAST(p.id AS TEXT) AND v.note='Фото и данные с маркетплейса'";
  $mpCreated = "EXISTS (SELECT 1 FROM versions v WHERE v.entity='product' AND v.entity_id=CAST(p.id AS TEXT)
      AND v.note='Фото и данные с маркетплейса' AND v.id=(SELECT MIN(v0.id) FROM versions v0 WHERE v0.entity='product' AND v0.entity_id=v.entity_id)
      AND v.created_at BETWEEN p.created_at AND datetime(p.created_at, '+3 seconds'))";
  $newImport = "(json_extract(import_stamp.value, '$.created') IS NOT NULL OR $mpCreated)";
  $sorts = [''=>'Порядок каталога','popular'=>'По заказам WB за 30 дней','qty_desc'=>'По количеству: больше','qty_asc'=>'По количеству: меньше','views'=>'По просмотрам','new'=>'Сначала новые','name'=>'По названию'];
  $sort = is_string($_GET['sort'] ?? null) && isset($sorts[$_GET['sort']]) ? $_GET['sort'] : '';
  $conditions = [];
  $params = [];
  $draft = "EXISTS (SELECT 1 FROM drafts d WHERE d.entity='product' AND d.entity_id=CAST(p.id AS TEXT))";
  if ($qs !== '' && !$editorBatch) {
    $ids = search_resolve(mb_substr($qs,0,120),true)[0];
    $conditions[] = $ids ? 'p.id IN ('.implode(',',array_map('intval',$ids)).')' : '0';
  }
  $brand=(int)($_GET['brand'] ?? 0);
  if ($brand>0) { $conditions[]='p.brand_id=?'; $params[]=$brand; }
  if ($brand===-1) $conditions[]='p.brand_id IS NULL';
  if ($assign) { $conditions[]='p.category_id IS NOT ?'; $params[]=$assign; }
  if ($fc) { $conditions[] = 'p.category_id=?'; $params[] = $fc; }
  $src = is_string($_GET['src'] ?? null) && isset(mp_price_sources()[$_GET['src']]) ? $_GET['src'] : '';
  if ($src !== '' && !$editorBatch) {
    $validSources = "'".implode("','",array_keys(mp_price_sources()))."'";
    $defaultSource = (string)(mp_discount_default()['source'] ?? '');
    if (!isset(mp_price_sources()[$defaultSource])) $defaultSource='';
    $sourceExpr = "CASE
      WHEN EXISTS (SELECT 1 FROM settings ds WHERE ds.key='mp_discount.'||p.id)
        THEN (SELECT json_extract(ds.value,'$.source') FROM settings ds WHERE ds.key='mp_discount.'||p.id)
      WHEN EXISTS (SELECT 1 FROM settings ws WHERE ws.key='wb_discount.'||p.id AND json_type(ws.value) IN ('real','integer'))
        THEN 'wb'
      ELSE ?
    END";
    $conditions[] = "coalesce((SELECT CASE WHEN s IN ($validSources) THEN s END FROM (SELECT $sourceExpr AS s)),
      CASE WHEN (SELECT json_extract(fp.value,'$') FROM settings fp WHERE fp.key='manual_price.'||p.id) THEN 'manual' ELSE 'median' END)=?";
    $params[]=$defaultSource;
    $params[]=$src;
  }
  $attention = !$editorBatch && (!$fragment && !$indexOnly && !$filterUpdate && !$selectionOnly || $fs==='attention') ? product_attention_list() : [];
  $attentionCount = count($attention);
  if ($fs==='attention') $conditions[]=$attention ? 'p.id IN ('.implode(',',array_keys($attention)).')' : '0';
  if ($fs === 'pub') $conditions[] = 'p.published=1';
  if ($fs === 'draft') $conditions[] = $draft;
  if ($fs === 'import_new') $conditions[] = $newImport;
  if ($fs === 'import_updated') $conditions[] = "(import_stamp.key IS NOT NULL OR ($mpHistory) IS NOT NULL)";
  if ($fs === 'hidden') $conditions[] = 'p.published=0';
  if ($fs === 'nolinks') $conditions[] = 'NOT EXISTS (SELECT 1 FROM product_links WHERE product_id=p.id)';
  if ($editorBatch) {
    $conditions=['p.id IN ('.implode(',',$editorIds).')'];
    $params=[];
  }
  $where = $conditions ? ' WHERE '.implode(' AND ',$conditions) : '';
  $productFrom = " FROM products p LEFT JOIN settings import_stamp ON import_stamp.key='mp_import_stamp.'||p.id";
  if ($selectionOnly) {
    private_headers();
    json_out(['ids'=>array_column(q_all('SELECT p.id'.$productFrom.$where.' LIMIT 10001',$params),'id')]);
  }
  $total = (int)q_val('SELECT COUNT(*)'.$productFrom.$where,$params);
  $draftCount = (int)q_val("SELECT COUNT(*) FROM drafts WHERE entity='product'");
  $qty = "CASE WHEN coalesce(stock.value,'') != '' AND json_valid(stock.value) AND json_extract(stock.value,'$') NOT GLOB '*[^0-9]*' THEN CAST(json_extract(stock.value,'$') AS INTEGER) END";
  $wbUrl = "COALESCE((SELECT pl.url FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id WHERE pl.product_id=p.id AND m.code='wb'), p.wb_url, '')";
  $wbPath = "substr($wbUrl,instr($wbUrl,'/catalog/')+9)";
  $wbFromUrl = "CASE WHEN instr($wbUrl,'/catalog/')>0 THEN CASE WHEN instr($wbPath,'/')>0 THEN substr($wbPath,1,instr($wbPath,'/')-1) ELSE $wbPath END END";
  $wbSaved = "(SELECT external_id FROM mp_product_ids WHERE market='wb' AND product_id=p.id AND retired=0)";
  $wbId = "CASE WHEN $wbSaved IS NOT NULL AND $wbUrl<>'' AND coalesce($wbFromUrl,'')<>$wbSaved THEN NULL ELSE coalesce($wbSaved,$wbFromUrl) END";
  // Materialize the WB map once instead of scanning every order for every product.
  if ($sort === 'popular') {
    $productFrom .= " LEFT JOIN (SELECT j.key AS nm, CAST(j.value AS INTEGER) AS orders
      FROM settings sales, json_each(sales.value) j WHERE sales.key='wb_sales_by_listing' GROUP BY j.key)
      wb_sales ON wb_sales.nm=$wbId";
  }
  $order = match ($sort) {
    'popular' => "coalesce(wb_sales.orders,0) DESC, p.views DESC, p.sort,p.id",
    'qty_desc' => "$qty IS NULL,$qty DESC,p.sort,p.id",
    'qty_asc' => "$qty IS NULL,$qty ASC,p.sort,p.id",
    'views' => 'p.views DESC,p.sort,p.id',
    'new' => 'p.id DESC',
    'name' => 'p.name COLLATE NOCASE,p.id',
    default => match ($fs) {
      'import_new' => "COALESCE(json_extract(import_stamp.value,'$.created'),p.created_at) DESC,p.id DESC",
      'import_updated' => "COALESCE(json_extract(import_stamp.value,'$.updated'),($mpHistory)) DESC,p.id DESC",
      default => 'p.sort,p.id',
    },
  };
  $pageSize = 16;
  $pages = max(1,(int)ceil($total/$pageSize));
  $page = max(1,min($pages,(int)($_GET['page'] ?? 1)));
  $offset = $editorBatch ? 0 : ($page-1)*$pageSize;
  $limit = $indexOnly ? -1 : $pageSize;
  $columns = $editorBatch ? 'p.*' : ($indexOnly ? 'p.id,p.name,p.slug,p.sku,p.category_id,p.published,p.created_at,p.updated_at,p.wb_url,p.ozon_url,p.avito_url' : 'p.*');
  $extras = $editorBatch ? '' : ", (SELECT ph.file || '|' || ph.ext FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id WHERE pp.product_id=p.id ORDER BY pp.sort,pp.photo_id LIMIT 1) AS ph,
    $draft AS draft_at, import_stamp.value AS import_stamp, $newImport AS imported_new, ($mpHistory) AS imported_at";
  $rows = q_all("SELECT $columns $extras
    $productFrom LEFT JOIN settings stock ON stock.key='row_stock.'||p.id $where ORDER BY $order LIMIT $limit OFFSET $offset",$params);
  $cats = names_alpha(categories_all(false)); // в фильтрах и списках — по алфавиту
  $plinks = array_column($rows,null,'id');
  product_links_load($plinks);
  mp_avito_filter_links($plinks,true);
  // Страница и обычная прокрутка получают готовые формы. При выборе всех позиций
  // загружаем только индекс, а цены и поля запрашиваем для строк рядом с экраном.
  $editorProducts = $indexOnly ? [] : $rows;
  $rowMarkets = [];
  if ($editorProducts) foreach (mp_price_markets() as $code=>$label) {
    $market = marketplaces_all()[$code] ?? ['code'=>$code];
    $rowMarkets[$code] = ['label'=>$label,'logo'=>mp_logo($market),'domain'=>list_split($market['domains'] ?? '')[0] ?? ''];
  }
  $snapshots = $editorProducts ? (setting_raw('mp_display_prices') ?: []) : [];
  $discounts = $editorProducts ? mp_discount_rules() : [];
  $defaultDiscount = mp_discount_default();
  $manualMarketPrices = $editorProducts ? mp_manual_price_rows(array_column($editorProducts,'id')) : [];
  $rowSettings=[];
  if ($editorProducts) {
    $keys=[];
    foreach ($editorProducts as $product) {
      $keys[]='row_stock.'.$product['id'];
      $keys[]='manual_price.'.$product['id'];
    }
    $marks=implode(',',array_fill(0,count($keys),'?'));
    foreach(q_all("SELECT key,value FROM settings WHERE key IN ($marks)",$keys) as $setting) {
      $rowSettings[$setting['key']]=json_decode($setting['value'],true);
    }
  }
  $listQuery = array_filter(['q'=>$qs,'cat'=>$fc,'brand'=>$brand,'st'=>$fs,'src'=>$src,'sort'=>$sort,'assign'=>$assign]);
  $pageHref = fn($n) => '/admin/products?'.http_build_query($listQuery + ['page'=>$n]);
  $listBack=http_build_query($listQuery);
  $editHref = '/admin/products/list-edit?'.http_build_query($listQuery+['page'=>$page]);
  $sales=setting_raw('wb_sales_by_listing') ?: [];
  if ($editorBatch) {
    private_headers();
    header('Content-Type: text/html; charset=utf-8');
    foreach ($editorProducts as $p) {
      echo '<div data-editor-for="'.(int)$p['id'].'">';
      require __DIR__.'/product-row-editor.php';
      echo '</div>';
    }
    return;
  }
  if ($fragment || $indexOnly) {
    private_headers();
    header('Content-Type: text/html; charset=utf-8');
    require __DIR__.'/product-rows.php';
    return;
  }
  if ($filterUpdate) {
    private_headers();
    header('Content-Type: text/html; charset=utf-8');
  } else a_head('Товары', '/products');
  ?>
  <div class="a-page-head product-list-head" data-product-heading>
    <div class="a-list-name product-heading-title">
      <h1><?= $assign ? 'Добавить товары в «'.h($assignCategory['name']).'»' : ($fc && isset($cats[$fc]) ? h($cats[$fc]['name']) : 'Товары') ?></h1>
      <span class="a-muted" aria-live="polite"><?= $total ?> <?= plural($total, 'товар', 'товара', 'товаров') ?></span>
      <?= a_section_help('/products', true) ?>
      <?php if ($assign): ?><a href="/admin/products?cat=<?= $assign ?>">Вернуться в категорию</a><?php elseif ($fc && isset($cats[$fc])): ?><a href="/admin/products?assign=<?= $fc ?>">Добавить товары в категорию</a><?php endif; ?>
    </div>
    <div class="a-head-btns">
      <?php if (admin_can('marketplaces')): ?><a class="a-btn a-btn-tone" href="/admin/products/mp"><?= a_icon('bag') ?><span>Маркетплейсы</span></a><?php endif; ?>
      <a class="a-btn a-btn-tone" href="/admin/products/export?format=xlsx"><?= a_icon('external') ?><span>Экспорт в Excel</span></a>
      <a class="a-btn a-btn-tone" href="/admin/products/import"><?= a_icon('list') ?><span>Импорт таблицы</span></a>
      <a class="a-btn a-btn-primary" href="/admin/products/new"><?= a_icon('plus') ?>Добавить товар</a>
    </div>
  </div>
  <?php if (!$filterUpdate):
    $baseList = '/admin/products'.($assign ? '?assign='.$assign : '');
    $quick = [''=>'Все', 'pub'=>'На сайте', 'import_new'=>'Новые с площадок', 'import_updated'=>'Обновлены импортом',
      'attention'=>'Проверить', 'draft'=>'К публикации'];
  ?>
  <div class="product-finder">
    <nav class="a-product-statuses" aria-label="Быстрые фильтры">
      <?php foreach ($quick as $state=>$title):
        $amount = ['attention'=>$attentionCount,'draft'=>$draftCount][$state] ?? 0;
        $href = $state ? $baseList.($assign?'&':'?').'st='.$state : $baseList; ?>
        <a class="a-btn<?= $state==='pub'?' a-tone-mint':'' ?><?= in_array($state,['attention','draft'],true) ? ' publication-attention' : '' ?>" data-product-status="<?= h($state) ?>" href="<?= h($href) ?>"<?= $fs===$state ? ' aria-current="true"' : '' ?>><?= $state==='pub'?a_icon('check-circle'):'' ?><?= h($title) ?><?php if (in_array($state,['attention','draft'],true)): ?> <b><?= $amount ?></b><?php endif; ?></a>
      <?php endforeach; ?>
    </nav>
    <form class="a-filters a-product-filters" method="get" action="/admin/products" data-product-filters>
      <?php if ($assign): ?><input type="hidden" name="assign" value="<?= $assign ?>"><?php endif; ?>
      <label class="product-query">Поиск товара<span class="a-search"><?= a_icon('search') ?><input type="search" name="q" value="<?= h($qs) ?>" placeholder="Артикул, название"></span></label>
      <button class="a-btn a-btn-ghost product-filter-toggle" type="button" aria-expanded="true" hidden><?= a_icon('filter') ?>Фильтры</button>
      <div class="product-category-picker">
        <label for="product-category">Категория</label>
        <select id="product-category" name="cat" data-category-filter><option value="">Все категории</option><?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $fc == $c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
        <button type="button" class="a-btn a-btn-ghost" data-search-category title="Найти категорию" aria-label="Найти категорию" aria-expanded="false" hidden><?= a_icon('search') ?></button>
      </div>
      <label>Бренд<select name="brand"><option value="">Все бренды</option><option value="-1"<?= $brand===-1?' selected':'' ?>>Без бренда</option><?php foreach(names_alpha(brands_all(false)) as $br): ?><option value="<?= (int)$br['id'] ?>"<?= $brand==$br['id']?' selected':'' ?>><?= h($br['name']) ?></option><?php endforeach; ?></select></label>
      <label>Статус<select name="st"><?php foreach (['' => 'Любой статус', 'pub' => 'На сайте', 'draft' => 'Требуют публикации', 'attention' => 'Требуют проверки', 'import_new' => 'Новые с площадок', 'import_updated' => 'Обновлены импортом', 'hidden' => 'Скрытые', 'nolinks' => 'Без ссылок на маркетплейсы'] as $k => $v): ?><option value="<?= $k ?>"<?= $fs === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
      <label>Источник цены<select name="src"><option value="">Все источники</option><?php foreach (mp_price_sources() as $key=>$label): ?><option value="<?= h($key) ?>"<?= $key===$src?' selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
      <label>Сортировка<select name="sort">
        <?php foreach ($sorts as $key=>$label): ?><option value="<?= h($key) ?>"<?= $key===$sort ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
      </select></label>
      <div class="product-find-actions">
        <button class="a-btn a-btn-soft" type="submit">Найти</button>
        <a class="a-btn a-btn-ghost" href="<?= h($baseList) ?>">Сбросить</a>
      </div>
    </form>
  </div>
  <?php endif; ?>
  <div data-product-results>
  <?php if (!$rows): ?><div class="a-card a-empty"><p><?= !$listQuery ? 'Каталог пока пуст.' : ($fs==='attention' ? 'Нет товаров, требующих внимания по выбранным фильтрам.' : 'Ничего не нашли.') ?></p>
    <?php if ($listQuery): ?><a class="a-btn a-btn-soft" href="/admin/products">Все товары</a><?php else: ?><a class="a-btn a-btn-primary" href="/admin/products/new">Добавить товар</a> <?php if (admin_can('marketplaces')): ?><a class="a-btn a-btn-soft" href="/admin/products/mp#card-content">Загрузить с маркетплейсов</a><?php endif; endif; ?>
  </div>
  <?php else: ?>
  <div class="a-product-workbench">
    <div class="product-batch<?= $assign ? ' is-assign' : '' ?>" role="group" aria-label="Групповые действия">
      <form id="bulk-remove" class="bulk-product-tools" action="<?= h($editHref) ?>" method="post">
        <?= csrf_field() ?>
        <div class="bulk-selection">
          <label class="bulk-check"><input type="checkbox" data-select-page> <?= $listQuery ? 'Все по фильтру' : 'Выбрать все' ?></label>
          <output data-selected-count aria-live="polite">Выбрано 0</output>
          <?php if (!$assign): ?><button type="button" class="a-btn a-btn-soft" data-batch-toggle aria-expanded="false">Действия <?= a_icon('chevron') ?></button><?php endif; ?>
        </div>
        <?php if ($assign): ?>
          <input type="hidden" name="category_assignment" value="<?= $assign ?>">
          <input type="hidden" name="bulk_category_id" value="<?= $assign ?>">
          <button class="a-btn a-btn-primary" name="bulk_category" value="1" formnovalidate>Добавить выбранные в категорию</button>
        <?php else: ?>
          <details name="product-action">
            <summary>Скидка <?= a_icon('chevron') ?></summary>
            <div class="bulk-options">
              <div class="discount-step">
                <label>Скидка, %<input name="discount" type="number" min="0" max="99" step="any" data-percent-step value="<?= h($defaultDiscount['percent'] ?? '') ?>"></label>
                <div class="discount-step-buttons">
                  <button type="button" data-discount-step="-1" aria-label="Уменьшить скидку на один процент"><?= a_icon('minus') ?></button>
                  <button type="button" data-discount-step="1" aria-label="Увеличить скидку на один процент"><?= a_icon('plus') ?></button>
                </div>
              </div>
              <button class="a-btn a-btn-primary" name="discount_selected" value="1">Применить к выбранным</button>
              <button class="a-btn a-btn-ghost" name="discount_all" value="1" data-confirm="Заменить скидку во всём каталоге, включая товары вне фильтра?">На весь каталог</button>
            </div>
          </details>
          <details name="product-action">
            <summary>Источник цены <?= a_icon('chevron') ?></summary>
            <div class="bulk-options">
              <label>Новый источник цены<select name="bulk_price_source"><option value="">Выберите источник</option><?php foreach (mp_price_sources() as $key=>$label): ?><option value="<?= h($key) ?>"><?= h($label) ?></option><?php endforeach; ?></select></label>
              <button class="a-btn a-btn-primary" name="bulk_source" value="1" formnovalidate>Применить к выбранным</button>
            </div>
          </details>
          <details name="product-action">
            <summary>Категория <?= a_icon('chevron') ?></summary>
            <div class="bulk-options">
              <label>Перенести в категорию<select name="bulk_category_id"><option value="">Выберите категорию</option><?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach; ?></select></label>
              <button class="a-btn a-btn-primary" name="bulk_category" value="1" formnovalidate>Перенести выбранные</button>
            </div>
          </details>
          <details name="product-action" class="bulk-certificate">
            <summary>Сертификат <?= a_icon('chevron') ?></summary>
            <div class="bulk-options">
              <p>Один документ для выбранных товаров. Если у всех уже указан один и тот же номер, можно обновить только ссылку.</p>
              <label>Номер документа<input name="bulk_cert_no" maxlength="100"></label>
              <label>Ссылка на документ в реестре<input type="url" name="bulk_cert_url" placeholder="https://pub.fsa.gov.ru/…"></label>
              <button class="a-btn a-btn-primary" type="submit" name="bulk_certificate" value="1" formnovalidate>Применить к выбранным</button>
            </div>
          </details>
          <button class="a-btn a-btn-tone a-tone-danger" name="remove" value="1" formnovalidate data-confirm="Удалить все отмеченные товары?" aria-label="Удалить выбранные товары"><?= a_icon('trash') ?>Удалить</button>
        <?php endif; ?>
      </form>
      <?php if (!$assign): ?>
        <details name="product-action" id="certificate-table">
          <summary>Сертификаты из Excel <?= a_icon('chevron') ?></summary>
          <form class="bulk-options" method="post" action="<?= h($editHref) ?>#certificate-table">
            <?= csrf_field() ?>
            <p>Вставьте три столбца из Excel. Строка с заголовками необязательна. Документы обновятся у товаров с совпавшим артикулом независимо от выбора в списке.</p>
            <label for="certificate-rows">Артикул, номер документа и ссылка на документ
              <textarea id="certificate-rows" name="certificate_rows" rows="5" required></textarea>
            </label>
            <button class="a-btn a-btn-primary" type="submit" name="certificate_table" value="1">Привязать документы</button>
          </form>
        </details>
      <?php endif; ?>
    </div>
    <template data-product-category-options><select><option value="0">Без категории</option><?php foreach ($cats as $category): ?><option value="<?= (int)$category['id'] ?>"><?= h($category['name']) ?></option><?php endforeach; ?></select></template>
    <?php require __DIR__.'/product-rows.php'; ?>
  </div>
  <?php endif; ?>
  </div>
  <?php if (!$filterUpdate) a_foot();
  return;
}

/* ================= порядок (перетаскивание) ================= */
if ($sub === 'order') {
  if (!a_require_post()) json_out(['ok' => false], 405);
  $move=(int)($_POST['product'] ?? 0);
  $anchor=(int)($_POST['anchor'] ?? 0);
  $side=$_POST['side'] ?? '';
  if ($move || $anchor) {
    if ($move<=0 || $anchor<=0 || $move===$anchor || !in_array($side,['before','after'],true)) json_out(['ok'=>false],400);
    $db=db();
    $db->beginTransaction();
    try {
      $ordered=q_all('SELECT id,sort FROM products ORDER BY sort,id');
      $ids=array_map('intval',array_column($ordered,'id'));
      if (!in_array($move,$ids,true) || !in_array($anchor,$ids,true)) { $db->rollBack(); json_out(['ok'=>false],409); }
      $result=array_values(array_diff($ids,[$move]));
      array_splice($result,array_search($anchor,$result,true)+(int)($side==='after'),0,[$move]);
      if ($ids!==$result) {
        $old=array_column($ordered,'sort','id');
        $update=$db->prepare('UPDATE products SET sort=? WHERE id=?');
        foreach ($result as $pos=>$id) if ((int)$old[$id]!==($pos+1)*10) $update->execute([($pos+1)*10,$id]);
      }
      $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    json_out(['ok'=>true]);
  }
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
  require_once APP_DIR.'/lib/xlsx.php';
  $mpsAll = marketplaces_all();
  $head = ['Артикул', 'Название', 'Категория', 'Производитель', 'OEM-номер', 'Альтернативные артикулы товара', 'В комплекте', 'Сертификат', 'Ссылка на сертификат', 'Стоимость', 'Наличие', 'На сайте'];
  foreach ($attrs as $at) $head[] = $at['name'] . ($at['unit'] ? ', ' . $at['unit'] : '');
  foreach ($mpsAll as $m) $head[] = 'Ссылка ' . $m['name'];
  $head[] = 'Совместимость';
  // Нельзя записать рассчитанную цену в исходную стоимость при обратной загрузке.
  $head[] = 'Цена на витрине';
  $prices = q('SELECT id,price_from FROM products')->fetchAll(PDO::FETCH_KEY_PAIR);
  $out = new AdminTableExport('avto-m-tovary-'.date('Y-m-d'), 'Товары', $head, [9,count($head)-1]);
  $cats = categories_all(false); $brands = brands_all(false);
  foreach (products_all(true) as $p) {
    $row = [$p['sku'], $p['name'], $cats[$p['category_id']]['name'] ?? '', $brands[$p['brand_id']]['name'] ?? '', $p['oem'], $p['analogs'] ?? '', $p['kit'], $p['cert_no'] ?? '', $p['cert_url'] ?? '', $prices[$p['id']] ?? '', stock_label($p['stock']), $p['published'] ? 'да' : 'нет'];
    // Коды и штрихкоды хранятся как текст, даже если состоят из цифр.
    foreach ($attrs as $at) $row[] = $p['attrs'][$at['code']] ?? '';
    foreach ($mpsAll as $code => $m) $row[] = product_links($p)[$code] ?? '';
    $row[] = implode('; ', array_map(fn($c) => trim($c['make_name'] . ' ' . $c['model_name'] . ' ' . years_label($c['year_from'], $c['year_to']) . ' ' . implode('/', $c['bodies']) . ' ' . implode('/', $c['engines'])), $p['compat']));
    $row[] = $p['price_from'];
    $out->row($row);
  }
  $out->download();
}

/* ================= загрузка таблицы ================= */
/** В таблице нет кабинета. Сверяем все магазины в одном снимке БД, не меняя привязки API.
 * Ноль в индексе означает конфликт или удалённую карточку, а не свободное место. */
final class TableProductIdentity {
  private array $bySku=[], $byNm=[], $nmById=[], $skuById=[], $pending=[], $excluded=[];
  private array $numbers, $links, $conflicts=[], $unpublishedLinks=[];

  public function __construct(array $head,array $lines,Closure $sellerSku) {
    $name=mb_strtolower(marketplaces_all()['wb']['name'] ?? 'Wildberries');
    $this->numbers=array_intersect($head,['артикул wb','артикул вб','nm id','nmid','nm_id','код номенклатуры','артикул wildberries']);
    $this->links=array_intersect($head,['ссылка wildberries','ссылка wb','cсылка wb','wb','ссылка на wb','ссылка на wildberries','ссылка '.$name,'ссылка на '.$name]);
    // Не выбирать победителя по порядку строк в выгрузке.
    $offers=$numbers=[];
    if ($this->numbers || $this->links) foreach ($lines as $row) {
      $sku=mb_strtolower((string)$sellerSku($row));
      if ($sku==='' || preg_match('~^обнулить\s~u',$sku)) continue;
      try { [$nm]=$this->readWb($row); }
      catch (DomainException $e) { continue; } // Ошибка будет показана с номером строки при resolve().
      if (isset($offers[$sku]) && $offers[$sku]!==$nm) $this->conflicts['sku:'.$sku]=true;
      if ($nm!=='' && isset($numbers[$nm]) && $numbers[$nm]!==$sku) $this->conflicts['wb:'.$nm]=true;
      $offers[$sku]=$nm;
      $numbers[$nm]=$sku;
    }
    foreach (q("SELECT p.id,p.sku,coalesce(l.url,p.wb_url) AS url FROM products p
        LEFT JOIN product_links l ON l.product_id=p.id AND l.mp_id=(SELECT id FROM marketplaces WHERE code='wb')") as $r) {
      $id=(int)$r['id'];
      $this->remember($id,$r['sku'],(string)$r['url']);
    }
    foreach (q("SELECT product_id,offer_code,external_id,retired FROM mp_product_ids WHERE market='wb'") as $r) {
      $id=$r['retired'] ? 0 : (int)$r['product_id'];
      $this->index($this->bySku,mb_strtolower(trim($r['offer_code'])),$id);
      $this->number($id,$r['external_id']);
    }
    foreach (q("SELECT entity_id,json_extract(data,'$.sku') AS sku,
        coalesce(json_extract(data,'$.links.wb'),json_extract(data,'$.wb_url')) AS url
        FROM drafts WHERE entity='product'") as $r) {
      $id=(int)$r['entity_id'];
      $sku=trim((string)$r['sku']);
      if ($sku!==($this->skuById[$id]??null)) $this->pending[$id]=true;
      if ($r['url'] && !isset($this->nmById[$id])) $this->unpublishedLinks[$id]=true;
      $this->remember($id,$sku,(string)$r['url']);
    }
    if (q_val("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mp_excluded_skus'"))
      foreach (q('SELECT sku FROM mp_excluded_skus') as $r) $this->excluded[mb_strtolower(trim($r['sku']))]=true;
  }

  private function index(array &$map,string $key,int $id): void {
    if ($key!=='') $map[$key]=($map[$key]??$id)===$id ? $id : 0;
  }

  private function number(int $id,string $nm): void {
    $this->index($this->byNm,$nm,$id);
    if ($id) $this->nmById[$id]=($this->nmById[$id]??$nm)===$nm ? $nm : '';
  }

  public function remember(int $id,string $sku,string $url): void {
    $this->skuById[$id]??=$sku;
    $this->index($this->bySku,mb_strtolower(trim($sku)),$id);
    if ($url!=='') $this->number($id,mp_wb_product_nm(['wb_url'=>$url]));
  }

  private function readWb(array $row): array {
    $nm=$url='';
    foreach ($this->numbers+$this->links as $i=>$column) {
      $v=trim((string)($row[$i]??''));
      if ($v==='') continue;
      if (isset($this->numbers[$i])) $value=mp_external_id($v);
      else {
        $url=mp_clean($v);
        $value=mp_wb_product_nm(['wb_url'=>$url]);
      }
      if ($value==='') throw new DomainException('Проверьте артикул WB или ссылку на Wildberries.');
      if ($nm!=='' && $nm!==$value) throw new DomainException('В строке указаны разные артикулы WB.');
      $nm=$value;
    }
    return [$nm,$url];
  }

  /** Возвращает ID, ссылку, действующий артикул сайта и nmID. Переименование делает API WB. */
  public function resolve(array $row,string $sku,bool $direct=false): array {
    [$nm,$url]=$this->readWb($row);
    $key=mb_strtolower($sku);
    if (isset($this->conflicts['sku:'.$key]) || isset($this->conflicts['wb:'.$nm]))
      throw new DomainException('В файле одному артикулу соответствуют разные товары. Проверьте пары «Артикул продавца» и «Артикул WB».');
    $id=$this->byNm[$nm]??null;
    $owner=$this->bySku[$key]??null;
    $previous=mp_wb_previous_sku_owner($sku);
    if ($id===0 || $owner===0 || ($id && $owner && $id!==$owner))
      throw new DomainException('Конфликт привязок или удалённый товар. Проверьте артикул продавца и артикул WB.');
    if ($previous && ($id??$owner)!==$previous)
      throw new DomainException('Это прежний артикул товара №'.$previous.'. Укажите актуальный артикул или артикул WB.');
    if ($direct && $nm!=='' && (!$id || isset($this->unpublishedLinks[$id])))
      throw new DomainException('Для изменения цены нужна подтверждённая привязка WB. Проверьте карточку и черновик.');
    $id=$id??$owner??0;
    if (!$id && isset($this->excluded[$key])) throw new DomainException('Артикул был изменён или удалён. Проверьте карточку.');
    if (isset($this->pending[$id]) || ($id && !isset($this->skuById[$id])))
      throw new DomainException('Сначала проверьте артикул в черновике товара №'.$id.'.');
    if ($id && isset($this->nmById[$id]) && ($this->nmById[$id]==='' || ($nm!=='' && $this->nmById[$id]!==$nm)))
      throw new DomainException('У товара №'.$id.' другая привязка WB. Проверьте карточку и черновик.');
    return [$id,$url,$this->skuById[$id]??$sku,$nm];
  }
}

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
        require_once APP_DIR.'/lib/xlsx.php';
        [$head, $lines] = substr($raw,0,2)==='PK'
          ? table_with_header(xlsx_rows($f, ['Шаблон', 'Товары', 'Лист1', 'Sheet1']))
          : table_csv_rows($raw);
        unset($raw);
      } catch (Throwable $ex) { flash($ex->getMessage(), 'err'); redirect('/admin/products/import'); }
      $col = function ($row, $names) use ($head) { foreach ($names as $n) { $i = array_search($n, $head, true); if ($i !== false) return trim((string)($row[$i] ?? '')); } return null; };
      $priceColumns = [
        'wb'=>['card'=>'wb кошелёк','verified'=>'wb со скидкой'],
        'ozon'=>['card'=>'ozon карта','verified'=>'ozon со скидкой'],
        'ymarket'=>['verified'=>'яндекс маркет'],
        'avito'=>['verified'=>'авито'],
      ];
      $marketImport = (bool)array_intersect(array_merge(...array_values(array_map('array_values', $priceColumns))), $head);
      $pricesOnly=!empty($_POST['prices_only']) || $marketImport;
      $sellerSku=fn($row)=>$col($row,['артикул','артикул продавца','offer_id','артикул товара',...($pricesOnly ? ['sku'] : [])]);
      $db=db();$db->beginTransaction();
      try {
        $identity=new TableProductIdentity($head,$lines,$sellerSku);
        if ($pricesOnly) {
          $total=0;
          foreach ($lines as $n=>$line) {
            if (!array_filter($line)) continue;
            $sku=$sellerSku($line);
            $raw=$col($line,['цена','стоимость','цена сайта','цена, руб.']);
            if ($sku===null || $sku==='') throw new DomainException('Нет артикула в строке '.($n+2));
            try { [$id,,$siteSku]=$identity->resolve($line,$sku,true); }
            catch (DomainException $e) { throw new DomainException('Строка '.($n+2).': '.$e->getMessage()); }
            if ($marketImport) {
              if (!$id) throw new DomainException('Неизвестный артикул в строке '.($n+2));
              $prices=setting_raw('mp_prices.'.$id) ?: [];
              $received = false;
              foreach ($priceColumns as $market=>$columns) {
                foreach ($columns as $kind=>$column) {
                  $cell=$col($line,[$column]);
                  if ($cell===null || $cell==='') continue;
                  $price=list_edit_price($cell);
                  if (!$price || $price<=0) throw new DomainException('Проверьте цену в строке '.($n+2));
                  $prices[$market]=['current'=>$price,'old'=>null,'kind'=>$kind];
                  $received = true;
                  break;
                }
              }
              if ($received) {
                setting_save('mp_prices.'.$id,$prices);
                $total++;
              }
              continue;
            }
            if (!$id || $raw===null || $raw==='') throw new DomainException('Проверьте артикул и цену в строке '.($n+2));
            list_edit_product($id,$siteSku,list_edit_price($raw));$total++;
          }
          $db->commit();flash('Обновлено цен: '.$total);
          redirect('/admin/products/import');
        }
        $upd = 0; $new = 0; $errs = [];
        foreach ($lines as $n => $row) {
          if (!array_filter($row)) continue;
          $sku = $sellerSku($row);
          if ($sku !== null && preg_match('~^обнулить\s~ui', $sku)) continue;   // строки, помеченные в выгрузке на удаление
          if ($sku===null || $sku==='') { $errs[] = 'Строка ' . ($n + 2) . ': нет артикула'; continue; }
          try { [$id,$wbUrl,$siteSku,$nm]=$identity->resolve($row,$sku); }
          catch (DomainException $e) { $errs[]='Строка '.($n+2).' ('.$sku.'): '.$e->getMessage(); continue; }
          $d = $id ? (draft_get('product', $id) ?: product_snapshot($id)) : ['sku' => $sku, 'name' => '', 'category_id' => null, 'attrs' => [], 'photos' => [], 'compat' => [], 'published' => 0, 'stock' => 'request'];
          $before=$d;
          $map = ['name' => ['название', 'наименование', 'название товара'], 'oem' => ['oem-номер', 'оригинальные номера', 'оем', 'oem'], 'analogs' => ['альтернативные артикулы товара', 'аналоги', 'номер производителя и аналоги'], 'kit' => ['в комплекте'], 'ozon_url' => ['ссылка ozon', 'ozon'], 'avito_url' => ['ссылка авито', 'авито', 'avito'], 'cert_no' => ['сертификат', 'декларация', 'номер сертификата'], 'cert_url' => ['ссылка на сертификат'], 'price_from' => ['стоимость', 'цена от', 'цена', 'цена, руб.', 'цена, ₽', 'предельная цена, руб.', 'предельная цена, руб.*', 'цена до скидки', 'текущая цена с учетом скидки, ₽']];
          // выгрузка маркетплейса: у товаров, которые уже есть на сайте, название и номера не трогаем — только ссылки, цену, наличие
          $mpExport = $sku!==$siteSku || ($nm!=='' && $wbUrl==='') || in_array('ндс, %', $head, true) || in_array('предельная цена, руб.', $head, true) || in_array('артикул wb', $head, true);
          foreach ($map as $k => $names) { if ($mpExport && $id && in_array($k, ['name', 'oem', 'analogs', 'kit'], true)) continue; $v = $col($row, $names); if ($v !== null && $v !== '') $d[$k] = in_array($k, ['ozon_url', 'avito_url'], true) ? mp_clean($v) : $v; }
          $dlinks = draft_links($d);
          foreach (marketplaces_all() as $code => $m) { if ($code==='wb') continue; $v = $col($row, ['ссылка ' . mb_strtolower($m['name']), 'ссылка на ' . mb_strtolower($m['name'])]); if ($v) $dlinks[$code] = mp_clean($v); }
          foreach (['ozon', 'avito'] as $k) if (!empty($d[$k . '_url'])) $dlinks[$k] = $d[$k . '_url'];
          // номера товаров на маркетплейсах → ссылки на карточки
          $oz = $col($row, ['ozon sku id', 'sku ozon', 'ozon sku', 'fbo ozon sku id', 'fbs ozon sku id', 'sku']);
          if ($oz && preg_match('~^\d{5,}$~', $oz) && empty($d['ozon_url'])) $d['ozon_url'] = 'https://www.ozon.ru/product/' . $oz . '/';
          if ($wbUrl!=='' && ($sku===$siteSku || empty($dlinks['wb']))) $d['wb_url']=$wbUrl;
          elseif (!empty($dlinks['wb'])) $d['wb_url']=$dlinks['wb'];
          elseif ($nm!=='') $d['wb_url']='https://www.wildberries.ru/catalog/'.$nm.'/detail.aspx';
          if (!empty($d['ozon_url'])) $dlinks['ozon'] = $d['ozon_url'];
          if (!empty($d['wb_url'])) $dlinks['wb'] = $d['wb_url'];
          $d['links'] = $dlinks;
          if (isset($d['price_from'])) $d['price_from'] = ($v = num_clean((string)$d['price_from'])) !== '' && is_numeric($v) && (float)$v > 0 ? (string)round((float)$v, 2) : '';
          if (isset($d['oem']) && (!$id || !$mpExport)) $d['oem'] = implode(', ', list_split($d['oem']));
          $cv = $col($row, ['категория']); if ($cv) { $cid = q_val('SELECT id FROM categories WHERE name = ? COLLATE NOCASE', [$cv]); if ($cid) $d['category_id'] = $cid; }
          $bv = $col($row, ['производитель', 'бренд']); if ($bv) { $bid = q_val('SELECT id FROM brands WHERE name = ? COLLATE NOCASE', [$bv]); if ($bid) $d['brand_id'] = $bid; }
          $sv = mb_strtolower((string)$col($row, ['наличие'])); if ($sv) $d['stock'] = (str_starts_with($sv,'в наличии') || str_starts_with($sv,'налич')) && !str_contains($sv,'запрос') ? 'in' : (strpos($sv, 'заказ') !== false ? 'order' : 'request');
          foreach (attributes_all() as $at) { $v = $col($row, [mb_strtolower($at['name'] . ($at['unit'] ? ', ' . $at['unit'] : '')), mb_strtolower($at['name'])]); if ($v !== null && $v !== '') $d['attrs'][$at['code']] = $at['type'] === 'number' ? num_clean($v) : $v; }
          // Пустой черновик после смены артикула остановил бы последующую синхронизацию API.
          if ($id && $sku!==$siteSku && $d==$before) continue;
          if (!$id) {
            if (empty($d['name'])) { $errs[] = "Строка " . ($n + 2) . " ($sku): нет названия"; continue; }
            if (empty($d['category_id'])) { $first = q_val('SELECT id FROM categories ORDER BY sort LIMIT 1'); $d['category_id'] = $first; }
            $d['slug']=slugify($d['name'].' '.$sku);
          }
          $e=product_validate($id,$d);
          if (!$id) {
            $conflicts=array_filter($e,static fn($key)=>$key==='sku' || $key==='slug' || str_starts_with($key,'link_'),ARRAY_FILTER_USE_KEY);
            if ($conflicts) { $errs[]="$sku: ".implode(' ',$conflicts); continue; }
            $id = q_ins('products', ['slug' => $d['slug'], 'sku' => $sku, 'sku_norm' => norm_code($sku), 'name' => $d['name'], 'category_id' => $d['category_id'], 'published' => 0, 'sort' => 1000, 'created_at' => now(), 'updated_at' => now()]);
            $new++;
          } else $upd++;
          if ($e) { $errs[] = "$sku: " . implode(' ', $e); }
          draft_save('product', $id, $d);
          $identity->remember($id,$sku,(string)($dlinks['wb']??''));
        }
        $db->commit();
      } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        flash($e instanceof DomainException ? h($e->getMessage()) : 'Не удалось применить таблицу. Изменения отменены.', 'err');
        redirect('/admin/products/import');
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
      <p>Для цен покупателя укажите «Артикул» и нужные колонки: «WB Кошелёк», «Ozon Карта», «WB со скидкой», «Ozon со скидкой», «Яндекс Маркет» или «Авито». Пустые ячейки сохраняют предыдущие значения. Если заполнены обе колонки одной площадки, используется цена с картой.</p>
      <label><input type="checkbox" name="prices_only" value="1"> Только цены · сразу применить к существующим товарам. Столбцы «Артикул» и «Цена».</label>
      <label class="a-drop"><input type="file" name="csv" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required><?= a_icon('plus') ?><span>Выберите файл Excel или CSV</span></label>
      <button class="a-btn a-btn-primary" type="submit">Загрузить</button>
      <p class="a-hint">Цены из ценовой таблицы применяются сразу. При обычном импорте новых товаров создаются черновики.</p>
    </form>
    <div class="a-card">
      <h2>Какие столбцы понимает</h2>
      <p>Первая строка — заголовки. Обязателен только «Артикул».</p>
      <ul class="a-mini"><li>Артикул, Название, Категория, Производитель</li><li>OEM-номер, Альтернативные артикулы товара, В комплекте</li><li>Ссылка Wildberries, Ссылка Ozon, Ссылка Авито, Стоимость, Наличие</li><li>Сертификат, Ссылка на сертификат</li><li>Из выгрузки Ozon: «Артикул», «Название товара», «Предельная цена», «OEM-номер», «SKU» (станет ссылкой на Ozon); из Wildberries — «Артикул WB» (станет ссылкой на WB)</li><?php foreach (attributes_all() as $at): ?><li><?= h($at['name'] . ($at['unit'] ? ', ' . $at['unit'] : '')) ?></li><?php endforeach; ?></ul>
      <p class="a-hint">Скачайте каталог в <a href="/admin/products/export?format=xlsx">Excel</a> или <a href="/admin/products/export">CSV</a>, внесите изменения и загрузите файл обратно. Изменяйте исходную цену в столбце «Стоимость». Столбец «Цена на витрине» показывает результат расчёта и при импорте не используется. Совместимость с автомобилями правится в карточке товара.</p>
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
$backState=[];
if (is_string($_GET['list'] ?? null) && strlen($_GET['list'])<=1000) {
  parse_str($_GET['list'],$candidate);
  $backState=array_filter(array_intersect_key($candidate,array_flip(['q','cat','brand','st','src','sort','assign'])),'is_string');
}
$backQuery=http_build_query($backState);
$editorUrl=fn($productId)=>'/admin/products/'.$productId.($backQuery!=='' ? '?'.http_build_query(['list'=>$backQuery]) : '');
$listUrl='/admin/products'.($backQuery!=='' ? '?'.$backQuery : '').($id ? '#product-row-'.$id : '');

if (a_require_post()) {
  $act = (string)($_POST['action'] ?? 'save');
  if ($act === 'delete' && $id) {
    db()->beginTransaction();
    try { list_delete_product($id); db()->commit(); }
    catch (DomainException $e) { db()->rollBack(); flash(h($e->getMessage()),'err'); redirect($editorUrl($id)); }
    catch (Throwable $e) { db()->rollBack(); throw $e; }
    flash('Товар «' . h($row['name']) . '» удалён. Копия осталась в истории правок.');
    redirect('/admin/products');
  }
  if ($act === 'discard' && $id) { draft_drop('product', $id); flash('Черновик удалён, в форме — опубликованная версия.'); redirect($editorUrl($id)); }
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
  if (isset($P['market_order_fields'])) $d['market_order']=product_market_order($P['market_order'] ?? []);
  if (array_key_exists('rating_override',$P)) $d['rating_override'] = $P['rating_override'];
  $d['links'] = [];
  foreach (marketplaces_all() as $code => $m) $d['links'][$code] = mp_clean(trim((string)($P['links'][$code] ?? '')));
  if ($id && isset($P['avito_url_stamp'])) {
    $original=draft_get('product',$id);
    $current=$original ? draft_links($original)['avito']??'' : (mp_product_link($id,'avito') ?: ($row['avito_url']??''));
    $d['links']['avito']=mp_avito_form_link($current,$d['links']['avito']??'',(string)$P['avito_url_stamp']);
  }
  foreach (['wb', 'ozon', 'avito'] as $k) $d[$k . '_url'] = $d['links'][$k] ?? '';
  $d['cert_no'] = cert_clean($d['cert_no']); $d['delivery'] = !empty($P['delivery']) ? 1 : 0;
  $d['price_from'] = num_clean($d['price_from']);
  $d['category_id'] = (int)($P['category_id'] ?? 0);
  $d['brand_id'] = (int)($P['brand_id'] ?? 0);
  $d['published'] = !empty($P['published']) ? 1 : 0;
  $d['attrs'] = $id ? ((draft_get('product',$id) ?: product_snapshot($id))['attrs'] ?? []) : [];
  $atByCode = array_column(attributes_all(), null, 'code');
  foreach ((array)($P['attrs'] ?? []) as $k => $v) {
    if (!isset($atByCode[$k]) || !is_string($v)) continue;
    $v = trim($v);
    // у чисел убираем пробелы между разрядами («1 000» → 1000) и меняем запятую на точку; текст оставляем как есть
    if (($atByCode[(string)$k]['type'] ?? '') === 'number') $v = num_clean($v);
    $d['attrs'][(string)$k] = $v;
  }
  a_product_apply_trade_codes($d['attrs'],(array)($P['trade_codes'] ?? []));
  foreach (PRODUCT_COMPLIANCE_FIELDS as $field => $label) {
    $value = $P['compliance_fields'][$field] ?? null;
    if (is_string($value)) $d['attrs'][$field] = mb_substr(trim($value), 0, 500);
  }

  a_product_apply_vehicle_model($d['attrs'],$P['vehicle_model'] ?? null);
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
  // Only an explicit toggle on a valid form changes the live Avito setting.
  // Old forms had a presence marker ("1") and no initial state.
  $excluded = !empty($P['avito_excluded']);
  $toggleAvito = $id && !$errors && in_array($act, ['save','publish','unpublish'], true)
    && ($P['avito_field'] ?? '') === ($excluded ? 'included' : 'excluded') && admin_can('avito');
  if (!isset($errors['rating_override']) && array_key_exists('rating_override',$d)) $d['rating_override']=product_rating_override($d['rating_override']);
  if (!$errors || ($act === 'save' && !isset($errors['sku']) && !isset($errors['rating_override']) && ($id || !isset($errors['name'])))) {
    if (!$id) {
      $id = q_ins('products', ['slug' => $d['slug'] ?: slugify($d['name'] . ' ' . $d['sku']), 'sku' => $d['sku'], 'sku_norm' => norm_code($d['sku']), 'name' => $d['name'], 'category_id' => $d['category_id'] ?: null, 'published' => 0, 'sort' => (int)$d['sort'] ?: 1000, 'created_at' => now(), 'updated_at' => now()]);
    }
    $publish = in_array($act, ['publish', 'unpublish'], true) && !$errors;
    if ($toggleAvito) db()->beginTransaction();
    try {
      if ($publish) product_publish($id, $d, $act === 'publish' ? 'Опубликовано' : 'Снято с сайта');
      elseif ($act === 'save' || $act === 'preview' || $errors) draft_save('product', $id, $d);
      if ($toggleAvito) {
        avito_items([$id]);
        q('UPDATE avito_items SET excluded=? WHERE product_id=? AND excluded=?', [(int)$excluded, $id, (int)!$excluded]);
        if (!$publish) avito_touch();
        db()->commit();
      }
    } catch (Throwable $e) {
      if ($toggleAvito && db()->inTransaction()) db()->rollBack();
      throw $e;
    }
    if ($publish) {
      flash($act === 'publish' ? 'Опубликовано — изменения уже на сайте. <a href="' . h(product_url(['slug' => q_val('SELECT slug FROM products WHERE id = ?', [$id])])) . '" target="_blank">Посмотреть</a>' : 'Товар скрыт с сайта.');
      redirect($editorUrl($id));
    }
    if ($act === 'save' || $act === 'preview' || $errors) {
      if ($act === 'preview') redirect(product_url(['slug' => q_val('SELECT slug FROM products WHERE id = ?', [$id])]) . '?preview=1');
      if (!$errors) { flash('Черновик сохранён. На сайте пока прежняя версия.'); redirect($editorUrl($id)); }
    }
  }
  if ($errors) flash('Проверьте выделенные поля — ' . (in_array($act, ['publish'], true) ? 'публикация не выполнена' : 'черновик сохранён частично') . '.', 'err');
  $row = $id ? q_one('SELECT * FROM products WHERE id = ?', [$id]) : null;
  $data = $d;
} else {
  $data = $id ? (draft_get('product', $id) ?: product_snapshot($id)) : ['name' => '', 'slug' => '', 'sku' => '', 'category_id' => (int)($_GET['cat'] ?? 0), 'brand_id' => 0, 'short' => '', 'description' => '', 'oem' => '', 'analogs' => '', 'kit' => '', 'wb_url' => '', 'ozon_url' => '', 'avito_url' => '', 'cert_no' => '', 'cert_url' => '', 'delivery' => 1, 'price_from' => '', 'stock' => 'request', 'badge' => '', 'sort' => 1000, 'seo_title' => '', 'seo_desc' => '', 'published' => 1, 'attrs' => [], 'photos' => [], 'compat' => []];
}
$dInfo = $id ? draft_info('product', $id) : null;
// A draft has no seller bindings. Resolve against the active links, without copying
// marketplace codes into editable attributes when saving unrelated changes.
$tradeProduct = ['id'=>(int)$id, '_mp_sources'=>$id ? (mp_product_sources([$id])[$id] ?? []) : []] + $data;
if ($id) {
  $bound = [$id=>$tradeProduct];
  product_links_load($bound);
  $tradeProduct = $bound[$id];
}
$cats = names_alpha(categories_all(false));
$brands = names_alpha(brands_all(false));
$makes = q_all('SELECT * FROM makes ORDER BY sort, name');
$models = q_all('SELECT * FROM models ORDER BY sort, name');
$bodies = site('bodies');
$title = $id ? $row['name'] : 'Новый товар';
a_head($title, '/products');
?>
<form class="a-edit" method="post" action="<?= h($editorUrl($id ?: 'new')) ?>" data-dirty-guard novalidate>
  <?= csrf_field() ?>
  <div class="a-page-head">
    <div><a class="a-back" href="<?= h($listUrl) ?>"><?= a_icon('arrow-left') ?>Товары</a><h1><?= h($title) ?></h1>
      <p class="a-muted"><?php if ($row): ?><?= a_status_badge($row, (bool)$dInfo) ?> <?php if ($dInfo): ?>неопубликованные правки от <?= h(ru_date($dInfo['updated_at'])) ?><?= $dInfo['name'] ? ', ' . h($dInfo['name']) : '' ?> · <?php endif; ?>на сайте видна опубликованная версия<?php else: ?>Заполните карточку и нажмите «Опубликовать» или «Сохранить черновик»<?php endif; ?></p></div>
    <?php if ($row): ?><div class="a-head-btns">
      <a class="a-btn a-btn-ghost" href="/admin/products/<?= $id ?>/history"><?= a_icon('clock') ?><span>История</span></a>
      <?php if ($row['published']): ?><a class="a-btn a-btn-ghost" href="<?= h(product_url($row)) ?>" target="_blank"><?= a_icon('external') ?><span>На сайте</span></a><?php endif; ?>
    </div><?php endif; ?>
  </div>

  <nav class="a-steps-nav" aria-label="Разделы карточки товара">
    <a href="#product-basics"><span>1</span>Основное</a><a href="#photos"><span>2</span>Фото</a><a href="#mp"><span>3</span>Цена и ссылки</a><a href="#specs"><span>4</span>Характеристики</a><a href="#compat"><span>5</span>Автомобили</a><a href="#seo"><span>6</span>Поисковики</a>
  </nav>

  <div class="a-edit-grid">
    <div class="a-edit-main">
      <section class="a-card a-step" id="product-basics">
        <h2><span class="a-step-n">1</span>Основное</h2>
        <p class="a-step-hint">Название и артикул видят покупатели в каталоге и в поиске.</p>
        <?= a_field('name', 'Название', $data['name'], ['required' => true, 'error' => $errors['name'] ?? '', 'attrs' => ' data-slug-src', 'placeholder' => 'Газовые упоры багажника LIFTAUTOPRO для Ford Focus II седан']) ?>
        <div class="a-row3">
          <?= a_field('sku', 'Артикул', $data['sku'], ['required' => true, 'error' => $errors['sku'] ?? '', 'placeholder' => 'LAP-10488']) ?>
          <?= a_field('category_id', 'Категория', $data['category_id'], ['type' => 'select', 'options' => ['' => 'Выберите'] + array_column($cats, 'name', 'id'), 'error' => $errors['category_id'] ?? '']) ?>
          <?= a_field('brand_id', 'Бренд', $data['brand_id'], ['type' => 'select', 'options' => ['' => 'Не указан'] + array_column($brands, 'name', 'id')]) ?>
        </div>
        <?= a_field('rating_override', 'Рейтинг товара', is_scalar($data['rating_override'] ?? null) ? $data['rating_override'] : '', ['placeholder' => product_rating_label(null), 'leading_icon' => 'rating-star', 'error' => $errors['rating_override'] ?? '', 'attrs' => ' inputmode="decimal" maxlength="4"', 'hint' => 'Если оставить поле пустым, на витрине появится оценка с маркетплейсов при наличии отзывов.']) ?>
        <?= a_field('short', 'Коротко — под названием', $data['short'], ['optional' => true, 'placeholder' => 'Также подходит для…']) ?>
        <?= a_field('description', 'Описание', $data['description'], ['type' => 'textarea', 'rows' => 8, 'hint' => 'Пустая строка — новый абзац. «- » в начале строки — пункт списка. **жирный**. Ссылка: [текст](/catalog).']) ?>
        <div class="a-row2">
          <?= a_field('oem', 'OEM-номер', product_oem_field($data), ['type' => 'textarea', 'rows' => 3, 'optional' => true, 'hint' => 'Через запятую. По ним работает поиск.']) ?>
          <?= a_field('kit', 'В комплекте', $data['kit'], ['optional' => true, 'placeholder' => '2 шт.']) ?>
        </div>
        <div class="a-row2">
          <?= a_field('cert_no', 'Сертификат или декларация', $data['cert_no'] ?? '', ['optional' => true, 'error' => $errors['cert_no'] ?? '', 'placeholder' => 'ЕАЭС RU С-AE.НА72.В.00863/24', 'hint' => 'Номер покажем в характеристиках. Если товар не подлежит обязательной сертификации — оставьте пустым.']) ?>
          <?= a_field('cert_url', 'Ссылка на сертификат в реестре', $data['cert_url'] ?? '', ['type' => 'url', 'optional' => true, 'error' => $errors['cert_url'] ?? '', 'placeholder' => 'https://pub.fsa.gov.ru/rss/certificate/view/…/baseInfo', 'hint' => 'Найдите сертификат на pub.fsa.gov.ru и скопируйте адрес страницы. Номер на сайте станет ссылкой.']) ?>
        </div>
        <?php if ($id) a_market_product_sources($tradeProduct['_mp_sources'], $id); ?>
        <?= a_field('analogs', 'Альтернативные артикулы товара', $data['analogs'] ?? '', ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'hint' => 'Номера этой детали в каталогах других производителей, через точку с запятой. Поиск находит товар и по ним.']) ?>
      </section>

      <section class="a-card a-step" id="photos">
        <h2><span class="a-step-n">2</span>Фото</h2>
        <p class="a-step-hint">Первое фото — главное в каталоге. Можно загрузить сразу несколько.</p>
        <?php $publicPhotos=array_column(product_gallery_unique($data['photos']),'id'); $editPhotos=product_gallery_unique($data['photos'],null,false); ?>
        <?php if(count($editPhotos)<count($data['photos'])): ?><p class="a-hint">Повторные снимки скрыты (<?= count($data['photos'])-count($editPhotos) ?>). При сохранении останутся уникальные фотографии.</p><?php endif; ?>
        <div class="a-photos" data-photos>
          <?php foreach ($editPhotos as $i => $ph): $r = photo_row($ph['id']); if (!$r) continue; ?>
            <div class="a-ph" draggable="true"><img src="<?= h(img_url($r, 400)) ?>" alt=""><input type="hidden" name="photos[<?= $i ?>][id]" value="<?= (int)$r['id'] ?>"><input class="a-ph-alt" name="photos[<?= $i ?>][alt]" value="<?= h($ph['alt']) ?>" placeholder="Подпись к фото" aria-label="Подпись к фото"><?php if (!in_array((int)$r['id'],$publicPhotos,true)): ?><small class="a-muted">Не выводится на витрине</small><?php endif; ?><button type="button" class="a-ph-del" data-ph-del aria-label="Убрать фото"><?= a_icon('close') ?></button></div>
          <?php endforeach; ?>
        </div>
        <label class="a-drop" data-ph-drop><input type="file" accept="image/jpeg,image/png,image/webp" multiple hidden data-ph-input><?= a_icon('photo') ?><span><b>Добавить фото</b><small>Перетащите сюда или нажмите. JPG, PNG, WebP до 20 МБ — уменьшим и сожмём сами.</small></span></label><p class="a-hint">Рекомендуемый размер 1200 × 1600 px. Для фото на прозрачном фоне подойдёт PNG.</p>
        <p class="a-hint">Порядок меняется перетаскиванием.</p>
        <?php if($id&&is_owner())require APP_DIR.'/commerce/admin_product_media.php'; ?>
      </section>

      <section class="a-card a-step" id="mp">
        <h2><span class="a-step-n">3</span>Ссылки на маркетплейсы и цена</h2>
        <p class="a-step-hint">Скопируйте адрес карточки товара с Wildberries, Ozon, Авито или Яндекс Маркета и нажмите «Опубликовать». Пустое поле скрывает кнопку на витрине.</p>
        <?php $dl = draft_links($data); $mpsAll = marketplaces_all();
        if ($id) {
          $editorLink=[$id=>['links'=>$dl]];
          mp_avito_filter_links($editorLink,true);
          $dl=$editorLink[$id]['links'];
        } ?>
        <input type="hidden" name="avito_url_stamp" value="<?= hash('sha256',mp_clean($dl['avito']??'')) ?>">
        <?php if ($id): $wbIdentity=q_one("SELECT external_id,offer_code FROM mp_product_ids WHERE market='wb' AND product_id=? AND retired=0",[$id]); $wbNm=mp_external_id(mp_price_listing_id('wb',$dl['wb'] ?? '')); ?>
          <?php if ($wbIdentity || $wbNm): ?><p class="a-hint"><b>Артикул WB (nmID):</b> <?= h($wbIdentity['external_id'] ?? $wbNm) ?><?php if (!empty($wbIdentity['offer_code'])): ?> · <b>Артикул продавца WB:</b> <?= h($wbIdentity['offer_code']) ?><?php endif; ?>. Внутренний артикул сайта хранится отдельно.</p><?php endif; ?>
        <?php endif; ?>
        <div class="a-row2 a-mp-links">
          <?php foreach ($mpsAll as $code => $m): $dom = list_split($m['domains'] ?? '')[0] ?? ''; ?>
            <?= a_field('links[' . $code . ']', 'Ссылка на ' . $m['name'] . ((int)$m['active'] ? '' : ' (кнопка выключена)'), $dl[$code] ?? '', ['type' => 'url', 'optional' => true, 'placeholder' => 'https://' . ($dom ?: '…') . '/…', 'error' => $errors['link_' . $code] ?? '', 'attrs' => ' data-mp-domains="' . h(json_encode(list_split($m['domains'] ?? ''))) . '"']) ?>
          <?php endforeach; ?>
        </div>
        <?php $marketOrder=product_market_order($data['market_order'] ?? null); ?>
        <input type="hidden" name="market_order_fields" value="1">
        <fieldset class="a-market-order"><legend>Порядок кнопок в этой карточке</legend>
          <?php foreach ($mpsAll as $code=>$market): ?>
            <?= a_field('market_order['.$code.']',$market['name'],$marketOrder[$code] ?? '',['type'=>'select','options'=>[''=>'Общий порядок']+array_combine(range(1,count($mpsAll)),range(1,count($mpsAll)))]) ?>
          <?php endforeach; ?>
        </fieldset>
        <?php if (admin_can('marketplaces')): ?><p class="a-hint">Площадки — кнопки, их названия, цвета и логотипы — в разделе <a href="/admin/products/mp#stores">«Товары» → «Маркетплейсы»</a>: там же можно добавить свою площадку или выключить ненужную.</p><?php endif; ?>
        <?php if ($id && admin_can('avito')): $avIt = q_one('SELECT excluded, avito_id, avito_url, avito_status FROM avito_items WHERE product_id=?', [$id]); ?>
        <?= a_check('avito_excluded', 'Исключить из следующей выгрузки на Авито', !empty($avIt['excluded']), 'Действует в основном кабинете после сохранения. Снятие объявления подтверждает Авито.') ?>
        <input type="hidden" name="avito_field" value="<?= !empty($avIt['excluded']) ? 'excluded' : 'included' ?>">
        <p class="a-hint"><?php if ($editorLink[$id]['avito_label']!==''): ?><strong>Авито · <?= h($editorLink[$id]['avito_label']) ?></strong> · <?php endif; ?>
          <a href="/admin/avito?q=<?= h(rawurlencode((string)$row['sku'])) ?>">Открыть товар в разделе «Авито»</a><?php if (($avIt['avito_status']??'')==='active' && !empty($avIt['avito_url']) && mp_avito_matches($avIt['avito_url'],$avIt)): ?> · <a href="<?= h($avIt['avito_url']) ?>" target="_blank" rel="noopener">Открыть объявление</a><?php endif; ?></p>
        <?php endif; ?>
        <?= a_check('delivery', 'Показывать «Доставка по России»', !isset($data['delivery']) || !empty($data['delivery']), 'Строка в карточке со ссылкой на страницу «Доставка и оплата». Выключите, если этот товар не отправляем.') ?>
        <div class="a-row3">
          <?= a_field('stock', 'Наличие', $data['stock'], ['type' => 'select', 'options' => ['request' => 'По запросу', 'in' => 'В наличии', 'order' => 'Под заказ']]) ?>
          <?= a_field('price_from', 'Стоимость, ₽', $data['price_from'], ['optional' => true, 'error' => $errors['price_from'] ?? '', 'attrs' => ' inputmode="decimal"', 'hint' => 'Используется, если выбрана «Цена сайта» или нет предложения площадки.']) ?>
          <?= a_field('badge', 'Метка на фото', $data['badge'], ['optional' => true, 'placeholder' => 'Новинка', 'attrs' => ' list="badges"']) ?>
          <datalist id="badges"><option value="Новинка"><option value="Хит продаж"><option value="Скоро в продаже"></datalist>
        </div>
      </section>

      <section class="a-card a-step" id="specs" data-current-product="<?= $id ?>">
        <div class="a-card-head"><h2><span class="a-step-n">4</span>Характеристики</h2><?php if (admin_can('references')): ?><a href="<?= h($data['category_id'] ? '/admin/categories/'.(int)$data['category_id'].'?'.http_build_query(['product'=>$id,'list'=>$backQuery]).'#category-specs' : '/admin/categories') ?>" class="a-link-sm" data-spec-config data-product="<?= $id ?>" data-product-list="<?= h($backQuery) ?>">Настроить поля категории</a><?php endif; ?></div>
        <?php a_product_spec_json(); a_product_spec_group($data,$data['attrs'] ?? [],$errors); a_product_vehicle_model_field($data['attrs'] ?? []); a_product_dimensions($data['attrs'] ?? [],$errors); ?>
        <?php a_product_trade_fields($tradeProduct); ?>
        <h3>Сертификаты, декларации и маркировка</h3>
        <div class="a-grid2">
          <?php foreach (PRODUCT_COMPLIANCE_FIELDS as $field => $label): ?>
            <?= a_field('compliance_fields[' . $field . ']', $label, $data['attrs'][$field] ?? '', ['optional' => true, 'attrs' => ' maxlength="500"']) ?>
          <?php endforeach; ?>
        </div>

      </section>

      <section class="a-card a-step" id="compat">
        <div class="a-card-head"><h2><span class="a-step-n">5</span>К каким машинам подходит</h2><?php if (admin_can('references')): ?><a href="/admin/cars" class="a-link-sm">Справочник автомобилей</a><?php endif; ?></div>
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
