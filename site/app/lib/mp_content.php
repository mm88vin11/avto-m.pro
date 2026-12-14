<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__ . '/marketplace.php';
require_once __DIR__ . '/mp_catalog_rules.php';
require_once __DIR__ . '/mp_seller_content.php';

function mp_card_text($value) {
  $plain = preg_replace('~<(?:br\s*/?|/p)>~i', "\n", (string)$value);
  return trim(html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function mp_wb_auto_subjects(string $base,array $headers): array {
  $cache=setting_raw('wb_auto_subjects') ?: [];
  if (($cache['at'] ?? 0)>time()-604800) return $cache['subjects'] ?? [];
  try {
    $r=mp_http('GET',$base.'/content/v2/object/parent/all?locale=ru',$headers,null,10);
    $auto=[];
    foreach ($r['data'] ?? [] as $parent) {
      $name=search_norm((string)($parent['name'] ?? ''));
      if (!preg_match('~автотовар|автозапчаст|авто и мото|автомобильные товары|товары для авто~u',$name) || empty($parent['id'])) continue;
      for ($offset=0;$offset<10000;$offset+=1000) {
        $url=$base.'/content/v2/object/all?'.http_build_query(['locale'=>'ru','parentID'=>(int)$parent['id'],'limit'=>1000,'offset'=>$offset]);
        $response=mp_http('GET',$url,$headers,null,10);
        $subjects=$response['data'] ?? [];
        foreach ($subjects as $row) if (!empty($row['subjectID'])) $auto[(int)$row['subjectID']]=$parent['name'];
        if (count($subjects)<1000) break;
      }
    }
    if ($auto) setting_save('wb_auto_subjects',['at'=>time(),'subjects'=>$auto]);
    return $auto ?: ($cache['subjects'] ?? []);
  } catch (RuntimeException $e) { return $cache['subjects'] ?? []; }
}

function mp_wb_barcodes(array $sizes): string {
  $barcodes=[];
  foreach ($sizes as $size) foreach ((array)($size['skus'] ?? []) as $raw) {
    if (!is_string($raw) && !is_int($raw)) continue;
    $code = trim((string)$raw);
    // Seller barcodes can be internal identifiers and need not pass a GTIN checksum.
    if (preg_match('~^[\p{L}0-9][\p{L}0-9._/-]{2,63}$~uD',$code)) $barcodes[$code]=$code;
  }
  $selected=[];
  $length=0;
  foreach ($barcodes as $barcode) {
    $length+=strlen($barcode)+($selected ? 2 : 0);
    if ($length>PRODUCT_TRADE_CODE_LIMIT) break;
    $selected[]=$barcode;
  }
  return implode(', ',$selected);
}

function mp_wb_dimensions(array $card): array {
  $values=[];
  foreach ($card['characteristics'] ?? [] as $field) {
    $dimension=product_dimension_attribute((string)($field['name'] ?? ''));
    $raw=array_values((array)($field['value'] ?? []));
    if (!$dimension || count($raw)!==1) continue;
    [$code,$unit]=$dimension;
    if ($amount=product_dimension_amount($raw[0],$unit)) $values[$code]=$amount;
  }
  $package=$card['dimensions'] ?? [];
  if (($package['isValid'] ?? true) === false) return $values;
  foreach (['length'=>'package-length','height'=>'package-height','width'=>'package-width','weightBrutto'=>'package-weight'] as $field=>$code) {
    if ($amount=product_dimension_amount($package[$field] ?? null,PRODUCT_DIMENSIONS[$code][1])) $values[$code]=$amount;
  }
  return $values;
}

function mp_wb_content($token) {
  $base = cfg('wb_content_api') ?: 'https://content-api.wildberries.ru';
  $headers=['Authorization: '.$token];
  $auto=mp_wb_auto_subjects($base,$headers);
  foreach (mp_wb_cards($base,$headers) as $c) {
    $attrs = []; $photos = [];
    foreach ($c['characteristics'] ?? [] as $a) {
      $values = mp_fact_values($a['value'] ?? $a['values'] ?? []);
      if (!empty($a['name']) && $values) $attrs = mp_merge_named_values($attrs, [$a['name'] => $values]);
    }
    $dimensions=mp_wb_dimensions($c);
    foreach (array_keys($attrs) as $name) {
      if (($dimension=product_dimension_attribute($name)) && isset($dimensions[$dimension[0]])) unset($attrs[$name]);
    }
    $attrs+=$dimensions;
    if (!empty($c['tnved'])) $attrs['ТН ВЭД ЕАЭС'] ??= $c['tnved'];
    if (!empty($c['okpd2'])) $attrs['ОКПД 2'] ??= $c['okpd2'];

    if ($barcode=mp_wb_barcodes($c['sizes'] ?? [])) $attrs['trade-ean']=$barcode;
    foreach ($c['photos'] ?? [] as $p) $photos[] = $p['big'] ?? $p['c516x688'] ?? '';
    $description = (string)($c['description'] ?? '');
    $attrs = mp_merge_named_values($attrs, mp_labelled_product_fields($description));
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($c));
    $docs = mp_wb_documents($c);
    $facts = mp_product_facts($attrs, [], $docs);
    $documentsComplete = is_array($c['certificates'] ?? null) || is_array($c['documents']['items'] ?? null)
      || (is_array($c['documents'] ?? null) && array_is_list($c['documents'])) || ($c['documents']['excludeDocuments'] ?? false) === true;
    if (isset($c['documents']['excludeDocuments'])) $facts['wb_exclude_documents'] = $c['documents']['excludeDocuments'] === true;
    yield [$c['vendorCode'] ?? '', $c['description'] ?? '', $attrs, $photos, $c['title'] ?? '', $c['subjectName'] ?? '', !empty($c['nmID']) ? 'https://www.wildberries.ru/catalog/' . (int)$c['nmID'] . '/detail.aspx' : '', $c['brand'] ?? '', mp_external_id($c['nmID'] ?? ''),$auto[$c['subjectID'] ?? 0] ?? '', $facts, $documentsComplete, is_array($c['characteristics'] ?? null), ['card' => $c]];
  }
}

function mp_ozon_content(array $cfg, array &$errors): Generator {
  $base = rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru', '/');
  $headers = ['Client-Id: ' . $cfg['ozon_client_id'], 'Api-Key: ' . $cfg['ozon_api_key']];
  $offers = mp_ozon_fetch($cfg['ozon_client_id'], $cfg['ozon_api_key'], true, $errors);
  $missing = count(array_filter($offers, static fn($offer) => !array_key_exists('payload', $offer)));
  if ($missing) $errors[] = 'Ozon · сведения о ' . $missing . ' товарах отсутствовали в ответе метода /v3/product/info/list.';
  $details = mp_ozon_product_details($base, $headers, array_keys($offers), $errors);
  $documentsComplete = true;
  $documentPayloads = [];
  $documents = [];
  try { mp_ozon_certificates($base, $headers, $documentPayloads, $documents); }
  catch (RuntimeException $error) {
    $documentsComplete = false;
    $errors[] = 'Ozon · документы: ' . $error->getMessage();
  }
  foreach ($offers as $sku => $offer) {
    $detailsRow = $details[$sku] ?? [];
    $card = $detailsRow['card'] ?? [];
    $attrs = $detailsRow['attrs'] ?? [];
    $id = $offer['external_id'];
    if ($card && mp_external_id($card['id'] ?? '') !== $id) {
      $errors[] = 'Ozon · ' . $sku . ': ID характеристик не совпадает с ID товара.';
      $card = $attrs = $detailsRow = [];
    }
    $info = $offer['payload'] ?? [];
    $description = mp_fact_text($info['description'] ?? $info['marketing_description'] ?? '');
    $attrs = mp_merge_named_values($attrs, mp_labelled_product_fields($description));
    foreach (['tnved' => 'ТН ВЭД ЕАЭС', 'okpd2' => 'ОКПД 2'] as $key => $label) {
      $attrs = mp_merge_named_values($attrs, [$label => $card[$key] ?? $info[$key] ?? []]);
    }
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($info));
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($card));
    $facts = mp_product_facts($attrs, mp_ozon_classifications($card['attributes'] ?? []), array_merge(mp_structured_documents($info), mp_structured_documents($card), $documents[$id] ?? []));
    $payloads = ['listing' => ['url' => $offer['url'], 'item' => $offer['listing_payload'] ?? []]];
    if (array_key_exists('payload', $offer)) $payloads['offer'] = $info;
    if ($card) $payloads['attributes'] = $card;
    if ($documentsComplete) $payloads['certificates'] = $documentPayloads[$id] ?? [];
    elseif (!empty($documentPayloads[$id])) $payloads['certificates_partial'] = $documentPayloads[$id];
    $images=array_merge((array)($card['primary_image']??[]),(array)($info['primary_image']??[]),
      (array)($card['images']??[]),(array)($info['images']??[]));
    $title=trim((string)($card['name']??'')) ?: ($info['name']??'');
    yield [(string)$sku, $description, $attrs, $images,
      (string)$title, (string)($card['category_name']??$info['category_name']??''), $offer['url'],
      (string)($facts['attributes']['Бренд'][0] ?? $info['brand'] ?? ''), $id, '', $facts, $documentsComplete, array_key_exists('payload', $offer) && !empty($detailsRow['complete']), $payloads];
  }
}

function mp_ymarket_content(array $cfg, array &$errors): Generator {
  $business = mp_ymarket_scope($cfg);
  $base = rtrim(cfg('ymarket_api') ?: 'https://api.partner.market.yandex.ru', '/');
  $headers = ['Api-Key: ' . $cfg['ymarket_token']];
  $cards = [];
  $complete = true;
  try {
    foreach (mp_ymarket_pages($cfg, 'offer-cards', 'offerCards') as $card) {
      $sku = trim((string)($card['offerId'] ?? ''));
      if ($sku !== '') $cards[$sku] = $card;
    }
  } catch (RuntimeException $error) {
    $complete = false;
    $errors[] = 'Яндекс Маркет · характеристики: ' . $error->getMessage();
  }
  $mappings = [];
  try {
    foreach (mp_ymarket_pages($cfg, 'offer-mappings', 'offerMappings') as $row) {
      $sku = trim((string)($row['offer']['offerId'] ?? ''));
      if ($sku !== '') $mappings[$sku] = $row;
    }
  } catch (RuntimeException $error) {
    $complete = false;
    $errors[] = 'Яндекс Маркет · ассортимент: ' . $error->getMessage();
  }
  $onlyCards = array_diff_key($cards, $mappings);
  if ($onlyCards) $errors[] = 'Яндекс Маркет · предложений есть только в ответе с характеристиками: ' . count($onlyCards) . '. Карточки сохранены с признаком неполных данных.';
  $parameters = [];
  foreach ($mappings + array_fill_keys(array_keys($onlyCards), []) as $sku => $row) {
    $sku = (string)$sku;
    $offer = $row['offer'] ?? [];
    $card = $cards[$sku] ?? [];
    $mapping = ($row['mapping'] ?? []) + (array)($card['mapping'] ?? []);
    $marketSku = mp_external_id($mapping['marketSku'] ?? '');
    $lead = (string)($mapping['marketSkuName'] ?? $offer['name'] ?? '');
    $link = $marketSku ? mp_ymarket_card_url($marketSku, $lead) : '';
    $category = (int)($mapping['marketCategoryId'] ?? $offer['marketCategoryId'] ?? 0);
    if ($category && !isset($parameters[$category])) {
      try { $parameters[$category] = mp_ymarket_parameters($base, $headers, $category); }
      catch (RuntimeException $error) {
        $parameters[$category] = [];
        $errors[] = 'Яндекс Маркет · справочник ' . $category . ': ' . $error->getMessage();
      }
    }
    [$attrs, $codes, $docs] = mp_ymarket_card_facts($offer, $card, $parameters[$category] ?? []);
    $attrs = mp_merge_named_values($attrs, mp_labelled_product_fields((string)($offer['description'] ?? '')));
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($offer));
    $attrs = mp_merge_named_values($attrs, mp_structured_product_attributes($card));
    $payloads = ['listing' => ['url' => $link]];
    if ($row) $payloads['offer_mapping'] = $row;
    if ($card) $payloads['card'] = $card;

    yield [$sku, $offer['description'] ?? '', $attrs, (array)($offer['pictures'] ?? []), $offer['name'] ?? $lead,
      $mapping['marketCategoryName'] ?? '', $link, $offer['vendor'] ?? '', mp_ymarket_offer_id($business, $sku),
      '', mp_product_facts($attrs, $codes, array_merge($docs, mp_structured_documents($offer), mp_structured_documents($card))),
      is_array($offer['certificates'] ?? null) && $complete && $card, $complete && $row && $card && (empty($card['parameterValues']) || !empty($parameters[$category])), $payloads];
  }
}

function mp_assign_brand($id,$brand) {
  $brand=trim($brand);
  if (!$brand || mb_strlen($brand)>100 || q_val('SELECT brand_id FROM products WHERE id=?',[$id])) return;
  $slug=slugify($brand);
  if (!$slug) return;
  q('INSERT OR IGNORE INTO brands(slug,name) VALUES (?,?)',[$slug,$brand]);
  q('UPDATE products SET brand_id=(SELECT id FROM brands WHERE slug=?) WHERE id=? AND brand_id IS NULL',[$slug,$id]);
}

function mp_photo_inputs(array $items): array {
  $urls=[];
  foreach ($items as $item) {
    $url=is_array($item) ? ($item['url'] ?? $item['image'] ?? $item['src'] ?? '') : $item;
    if (mp_photo_url_ok($url)) { $key=implode(':',mp_photo_identity($url)); $urls[$key]??=$url; }
  }
  return array_values($urls);
}

function mp_fill_card(&$id, $sku, $title, $category, $code, $link, $description, $attrs, $urls, $brand, $externalId, $restoreDeleted, string $taxonomy = '', ?array $facts = null, bool $documentsComplete = true, bool $attributesComplete = true, array $payloads = [], ?array $rename = null) {
  $urls = mp_photo_inputs((array)$urls);
  $title = mp_card_text($title);
  if (!$id && !mp_is_auto_part($title,$category,$taxonomy,(string)$description)) return ['excluded'];
  if (!$id && (!$urls || $title === '' || $sku === '')) return ['incomplete'];
  $changes = [];
  $db = db();
  // Acquire the SQLite write lock before resolving the card. The image worker writes in parallel.
  $db->exec('BEGIN IMMEDIATE');
  try {
      if ($rename) mp_apply_ymarket_rename($rename, $externalId, $sku);
      $resolved = mp_resolve_product($code,$externalId,$sku,$link);
      if ($resolved['id'] !== $id || ($resolved['deleted'] && !$restoreDeleted)) {
        throw new DomainException('Привязка изменилась. Повторите импорт.');
      }
      if (!$id) {
        $primary = catalog_group_code($category ?: $title);
        if ($primary==='other') $primary=catalog_group_code($title);
        if ($category === '') {
          $category = catalog_primary_definitions()[$primary][0] ?? 'Другие запчасти';
          $catSlug = 'mp-' . $primary;
        } else {
          $catSlug = slugify($category);
        }
        q('INSERT OR IGNORE INTO categories(slug,name) VALUES (?,?)', [$catSlug, $category ?: 'Товары маркетплейсов']);
        $categoryId = q_val('SELECT id FROM categories WHERE slug=?',[$catSlug]);
        if ($categoryId && !setting_raw('category_parent.'.$categoryId)) setting_save('category_parent.'.$categoryId,$primary);
        $id = q_ins('products', ['sku'=>$sku, 'sku_norm'=>norm_code($sku), 'name'=>$title,
          'slug'=>substr(slugify($title),0,100) . '-' . substr(hash('sha256',$sku),0,14),
          'category_id'=>$categoryId,
          'published'=>1, 'published_at'=>now(), 'created_at'=>now(), 'updated_at'=>now(),
          'sort'=>(int)q_val('SELECT MAX(sort) FROM products')+1]);
        $changes[] = 'created';
      }
      $draft=draft_get('product',$id);
      $previousLink = $code === 'ozon' ? q_val("SELECT payload FROM mp_product_payloads WHERE product_id=? AND market='ozon' AND external_id=? AND section='listing'", [$id, $externalId]) : null;
      $priorImported = $previousLink ? (json_decode($previousLink, true)['url'] ?? '') : '';
      if ($priorImported !== '' && isset($payloads['listing']) && $link === '') {
        $payloads['listing']['url'] = $priorImported;
      }
      $previousOffer = $externalId !== '' ? q_val('SELECT offer_code FROM mp_product_ids WHERE market=? AND external_id=?', [$code, $externalId]) : null;
      if ($rename || ($previousOffer !== null && $previousOffer !== '' && $sku !== '' && $previousOffer !== $sku)) $changes[] = 'rename';
      if (mp_identity_save($id,$code,$externalId,$sku,$link,$restoreDeleted)) $changes[] = 'identity';
      $facts ??= mp_product_facts((array)$attrs);
      if (mp_save_product_facts($id, $code, $externalId, $facts, $documentsComplete, $attributesComplete)) $changes[] = 'facts';
      $pending = $code === 'wb' ? [] : mp_pending_card_sections($code, $externalId);
      if (array_key_exists('certificates', $payloads)) unset($pending['certificates_partial']);
      mp_save_product_payloads($id, $code, $externalId, $payloads + $pending);
      if ($pending) q('DELETE FROM mp_pending_cards WHERE market=? AND external_id=?', [$code, $externalId]);
        $currentLink = mp_product_link($id, $code);
        if ($link !== '' && ($currentLink === '' || ($priorImported !== '' && $currentLink === $priorImported && $link !== $currentLink))) {
          if ($reason = mp_link_conflict($id,$code,$link)) throw new DomainException($reason);
          mp_link_set($id,$code,$link);
          if ($draft && (empty(draft_links($draft)[$code]) || (draft_links($draft)[$code] ?? '') === $currentLink)) {
            $draft['links']=draft_links($draft);
            $draft['links'][$code]=$link;
            if ($code === 'ozon') $draft['ozon_url'] = $link;
            draft_save('product',$id,$draft);
          }
          $changes[] = 'links';
        }
      if (!$draft) {
        mp_assign_brand($id,$brand);
        $description = mp_card_text($description);
        if ($description !== '' && q("UPDATE products SET description=? WHERE id=? AND trim(coalesce(description,''))=''", [$description,$id])->rowCount()) $changes[] = 'description';
      }
      $known=$byCode=[];
      foreach (q_all('SELECT * FROM attributes ORDER BY id') as $a) {
        $known[mb_strtolower(trim($a['name']))] ??= $a;
        $byCode[$a['code']]=$a;
      }
      foreach ($attrs as $name => $raw) {
        $name = trim(strip_tags((string)$name)); $key = mb_strtolower($name); $value = implode(', ', mp_fact_values($raw));
        if ($key === '' || $value === '' || mb_strlen($name)>200 || mb_strlen($value)>2000) continue;
        $tradeCode=product_trade_code_group(['code'=>$name,'name'=>$name]);
        // Regulatory values stay separated by source until validated for the export.
        if (mp_regulatory_kind($name) !== '' || in_array($tradeCode, ['trade-tnved', 'trade-okpd2'], true)
            || str_contains($name, ' · характеристика №') || str_starts_with($name, 'Ozon · по умолчанию:')) continue;
        $canonical=$tradeCode ?? (isset(PRODUCT_DIMENSIONS[$name]) ? $name : null);
        $a=$canonical ? ($byCode[$canonical] ?? null) : ($known[$key] ?? null);
        if (!$a) {
          $attributeCode = 'mp_' . substr(hash('sha256',$key),0,20);
          $aid = q_ins('attributes',['code'=>$attributeCode,'name'=>$name,'type'=>'text','filter'=>0,'sort'=>1000]);
          $known[$key] = $a = ['id'=>$aid,'type'=>'text','code'=>$attributeCode];
        }
        $sourceKey='wb_attribute.'.$a['id'];
        if (!setting_raw($sourceKey)) setting_save($sourceKey,true);
        $num = null;
        if ($a['type']==='number') {
          $normalized = str_replace(',', '.', $value);
          if (!is_numeric($normalized)) continue;
          $num = (float)$normalized;
        }
        if (q("INSERT INTO product_attrs (product_id,attribute_id,value_text,value_num) VALUES (?,?,?,?) ON CONFLICT(product_id,attribute_id) DO UPDATE SET value_text=excluded.value_text,value_num=excluded.value_num WHERE product_attrs.value_num IS NULL AND trim(coalesce(product_attrs.value_text,''))=''",
          [$id,$a['id'],$num === null ? $value : null,$num])->rowCount()) $changes['attrs'] = 'attrs';
        if ($draft && trim((string)($draft['attrs'][$a['code']] ?? ''))==='') {
          $draft['attrs'][$a['code']]=$num ?? $value;
          $draftFilled=true;
        }
      }
      if (!empty($draftFilled)) draft_save('product',$id,$draft);
      $gallery = q_all('SELECT ph.id,ph.file,ph.ext,ph.orig_name,pp.sort FROM product_photos pp JOIN photos ph ON ph.id=pp.photo_id WHERE pp.product_id=? ORDER BY pp.sort, ph.id',[$id]);
      $seen = [];
      foreach ($gallery as $photo) {
        if ($photo['ext'] !== 'cdn') continue;
        [$provider, $key] = mp_photo_identity($photo['file']);
        $seen[$provider][$key] = true;
      }
      $legacy = array_fill_keys(array_column(array_filter($gallery,fn($ph)=>$ph['ext'] !== 'cdn'),'orig_name'),true);
      $seedCover = !$draft && $gallery && preg_match('~^oz-.*\.jpg$~i',$gallery[0]['orig_name'] ?? '');
      $sort = $gallery ? (int)end($gallery)['sort']+1 : 0;
      foreach ($urls as $url) {
        $file = basename(parse_url($url, PHP_URL_PATH));
        [$provider, $key] = mp_photo_identity($url);
        if (isset($seen[$provider][$key]) || ($code === 'wb' && preg_match('~^\d+\.webp$~i',$file) && isset($legacy[$file]))) continue;
        $seen[$provider][$key] = true;
        $ph = q_ins('photos',['file'=>$url,'ext'=>'cdn','orig_name'=>$file,'created_at'=>now()]);
        $position = $seedCover ? (int)$gallery[0]['sort']-1 : $sort++;
        $seedCover = false;
        q_ins('product_photos',['product_id'=>$id,'photo_id'=>$ph,'sort'=>$position,'alt'=>'']);
        $changes['photos']='photos';
      }
      if ($draft && isset($changes['photos']) &&
          array_map('intval',array_column($draft['photos'] ?? [],'id'))===array_map('intval',array_column($gallery,'id'))) {
        $draft['photos']=product_snapshot($id)['photos'];
        draft_save('product',$id,$draft);
      }
      if ($changes) {
        q('UPDATE products SET updated_at=? WHERE id=?',[now(),$id]);
        version_add('product',$id,product_snapshot($id),'publish','Фото и данные с маркетплейса');
        $stamp = setting_raw('mp_import_stamp.'.$id) ?: [];
        if (in_array('created', $changes, true)) $stamp['created'] = now();
        $stamp['updated'] = now();
        $stamp['source'] = ['wb'=>'WB','ozon'=>'Ozon','ymarket'=>'Яндекс Маркет'][$code];
        setting_save('mp_import_stamp.'.$id, $stamp);
      }
      $db->exec('COMMIT');
      return array_values($changes);
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $ignored) {} throw $e; }
}

function mp_import_content(bool $restoreDeleted = false, string $only = '') {
  $lock = fopen(cfg('data_dir') . '/mp-content.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return ['status'=>'busy'];
  try {
    q('CREATE TABLE IF NOT EXISTS mp_excluded_skus (sku TEXT PRIMARY KEY COLLATE NOCASE)');
    $cfg=mp_api_settings();
    $report=['catalog_import'=>1,'at'=>now(),'status'=>'done','sources'=>[],'errors'=>[],'conflicts'=>[],'excluded_examples'=>[],'unlinked_ozon'=>[],'unlinked_ymarket'=>[],'new_products'=>[]];
    $photoProducts=[];
    $loaders=[];
    if ($cfg['wb_token']) $loaders['WB']=fn()=>mp_wb_content($cfg['wb_token']);
    if ($cfg['ozon_client_id'] && $cfg['ozon_api_key']) $loaders['Ozon']=function () use ($cfg, &$report) { return mp_ozon_content($cfg, $report['errors']); };
    if ($cfg['ymarket_token'] && $cfg['ymarket_business_id']) $loaders['Яндекс Маркет']=function () use ($cfg, &$report) { return mp_ymarket_content($cfg, $report['errors']); };
    if (($only==='' || $only==='ymarket') && (!empty($cfg['ymarket_token']) xor !empty($cfg['ymarket_business_id']))) {
      $report['errors'][]='Яндекс Маркет · для импорта нужны и токен, и числовой ID кабинета.';
    }
    if (!$loaders) $report['errors'][]='Заполните ключи в разделе «Маркетплейсы».';
    foreach ($loaders as $source=>$load) {
      $code = ['WB'=>'wb','Ozon'=>'ozon','Яндекс Маркет'=>'ymarket'][$source];
      if ($only!=='' && $only!==$code) continue;
      $stats=['excluded'=>0,'deleted_skipped'=>0,'restored'=>0,'created'=>0,'incomplete'=>0,'matched'=>0,'changed'=>0,'photos'=>0,'description'=>0,'attrs'=>0,'facts'=>0,'rename'=>0,'identity'=>0,'links'=>0,'conflicts'=>0];
      try {
        $cards = [];
        $errorsBeforeLoad = count($report['errors']);
        $complete = true;
        try { foreach ($load() as $card) $cards[] = $card; }
        catch (Throwable $error) {
          $complete = false;
          $report['errors'][] = $source . ' · импорт прерван: ' . $error->getMessage();
        }
        $offers = [];
        $externalIds = [];
        $stats['received']=count($cards);
        if (!$cards && $complete && count($report['errors'])===$errorsBeforeLoad) {
          $report['errors'][]=$source.' · API вернул 0 товаров. Проверьте кабинет и доступ к ассортименту.';
        }
        foreach ($cards as [$offer,,,,,,,,$externalId]) {
          $offer = mb_strtolower(trim((string)$offer));
          if ($offer !== '') $offers[$offer][$externalId] = true;
          if ($externalId !== '') $externalIds[$externalId][$offer] = true;
        }
        $wholeMarket = $complete && count($report['errors']) === $errorsBeforeLoad;
        $renames = $code === 'ymarket' && $wholeMarket ? mp_ymarket_renames($cfg['ymarket_business_id'], $cards) : [];
        foreach ($cards as $card) {
          [$sku,$desc,$attrs,$urls,$title,$category,$link,$brand,$externalId,$taxonomy] = $card;
          $sku = trim((string)$sku);
          if ($sku === '' && ($code!=='wb' || $externalId==='')) { $stats['incomplete']++; continue; }
          try {
            if (($code!=='wb' && count($offers[mb_strtolower($sku)] ?? []) > 1) || count($externalIds[$externalId] ?? []) > 1) {
              throw new DomainException('Площадка вернула неоднозначную пару артикула и ID.');
            }
            $rename = $renames[$externalId] ?? null;
            $matched = $rename ? ['id' => $rename['product_id'], 'deleted' => false] : mp_resolve_product($code,$externalId,$sku,$link);
            $id = $matched['id'];
            if ($code==='wb' && !$id && count($offers[mb_strtolower($sku)] ?? [])>1) throw new DomainException('Несколько новых nmID с одним артикулом продавца. Укажите точные ссылки в карточках сайта; спорные товары не создаются.');
            $deleted = $matched['deleted'] || (!$id && q_val('SELECT 1 FROM mp_excluded_skus WHERE sku=?',[$sku]));
            if ($deleted && !$restoreDeleted) { $stats['deleted_skipped']++; continue; }
            if (!$id && $externalId === '') throw new DomainException('API не вернул ID карточки. Товар не создан.');
            if (!$id && $code!=='wb' && empty($cfg['create_other'])) {
              mp_save_pending_card($code, $externalId, $sku, $card[13] ?? []);
              $report['unlinked_'.$code][]=['sku'=>$sku,'name'=>$title,'url'=>$link,'external_id'=>$externalId];
              continue;
            }
            if ($id) $stats['matched']++;
            if ($code==='ymarket' && $link==='') $stats['unmapped']=($stats['unmapped'] ?? 0)+1;
            $changes = mp_fill_card($id, $sku, $title, $category, $code, $link, $desc, $attrs, $urls, $brand, $externalId,
              $restoreDeleted, $taxonomy, $card[10] ?? null, $card[11] ?? true, $card[12] ?? true, $card[13] ?? [], $rename);
            if (in_array('photos',$changes,true)) $photoProducts[(int)$id]=true;
            if (in_array('excluded',$changes,true)) {
              $label=$category ?: 'Без категории';
              $report['excluded_examples'][$source][$label] ??= ['count'=>0,'example'=>$title];
              $report['excluded_examples'][$source][$label]['count']++;
            }
            if ($changes && !in_array($changes[0], ['incomplete','excluded'], true)) $stats['changed']++;
            foreach ($changes as $field) $stats[$field]++;
            if ($deleted && (in_array('created',$changes,true) || ($matched['deleted'] && in_array('identity',$changes,true)))) {
              q('DELETE FROM mp_excluded_skus WHERE sku=?',[$sku]);
              $stats['restored']++;
            }
            if (in_array('created', $changes, true)) $report['new_products'][] = ['id'=>$id,'sku'=>$sku,'name'=>$title,'source'=>$source];
          } catch (DomainException $e) {
            $stats['conflicts']++;
            $report['conflicts'][] = $source.' · '.$sku.($externalId !== '' ? ' · ID '.$externalId : '').': '.$e->getMessage();
          } catch (Throwable $e) { $report['errors'][]=$source.' · '.$sku.': '.$e->getMessage(); }
        }
      } catch (Throwable $e) { $report['errors'][]=$source.': '.$e->getMessage(); }
      $report['sources'][$source]=$stats;
    }
    $scopeKeys=['wb'=>'wb_token','ozon'=>'ozon_api_key','ymarket'=>'ymarket_token'];
    if (isset($scopeKeys[$only])) {
      foreach (array_diff_key($scopeKeys,[$only=>true]) as $key) $cfg[$key]='';
    }
    if ($photoProducts && cfg('mp_auto_fingerprint',true)) {
      try {
        require_once APP_DIR.'/lib/photo_scan.php';
        $report['photo_scan']=gallery_scan_pending(160,array_keys($photoProducts));
      } catch (Throwable $e) { $report['errors'][]='Проверка фотографий: '.$e->getMessage(); }
    }
    mp_refresh_prices($cfg,$report['errors']);
    if ($report['errors']) $report['status'] = 'partial';
    setting_save('mp_content_last',$report);
    if (function_exists('avito_touch')) avito_touch();
    return $report;
  } finally { fclose($lock); }
}


// Run stores sequentially. Web cron and CLI share the same schedule and lock.
function mp_run_shops(bool $requestedOnly=false): string {
  $guard=fopen(cfg('data_dir').'/mp-scheduler.lock','c');
  if (!$guard || !flock($guard,LOCK_EX|LOCK_NB)) return 'busy';
  try {
    return shop_run('mp',static function() use ($requestedOnly) {
      $requested=setting_raw('mp_content_requested');
      if (!$requested && ($requestedOnly || setting_raw('mp_content_auto')===false)) return '';
      $cfg=mp_api_settings();
      if (!$requested && !$cfg['wb_token'] && !$cfg['ozon_api_key'] && !$cfg['ymarket_token']) return '';
      $last=setting_raw('mp_content_last');
      $delay=($last['status']??'')==='partial'?21600:86400;
      if (!$requested && isset($last['catalog_import']) && strtotime($last['at'])>time()-$delay) {
        $lastPrices=setting_raw('mp_prices_last_run');
        if (time()-max((int)($lastPrices['at']??0),strtotime($last['at']))<3600) return '';
        $lock=fopen(cfg('data_dir').'/mp-content.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return 'busy';
        try {
          $errors=[];
          mp_refresh_prices($cfg,$errors);
          setting_save('mp_prices_last_run',['at'=>time(),'errors'=>$errors]);
        } finally { fclose($lock); }
        return 'prices';
      }
      $report=mp_import_content(!empty($requested['restore_deleted']), ($requested['source']??'')==='ymarket'?'ymarket':'');
      if ($requested && $report['status']!=='busy') {
        q('DELETE FROM settings WHERE key=? AND value=?',[shop_key('mp_content_requested'),json_encode($requested)]);
      }
      return $report['status']??'';
    });
  } finally { fclose($guard); }
}
