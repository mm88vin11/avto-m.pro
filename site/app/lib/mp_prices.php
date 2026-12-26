<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Ozon /v3/product/info/list. Missing data is not a stockout. */
function mp_ozon_stock_flag($stocks): ?bool {
  if (!is_array($stocks)) return null;
  if (is_bool($stocks['has_stock'] ?? null)) return $stocks['has_stock'];
  if (!is_array($stocks['stocks'] ?? null) || !$stocks['stocks']) return null;
  $complete=true;
  foreach ($stocks['stocks'] as $row) {
    $present=$row['present'] ?? null;
    $reserved=$row['reserved'] ?? null;
    if (!is_int($present) || !is_int($reserved) || $present < 0 || $reserved < 0) {
      $complete=false;
      continue;
    }
    if ($present > $reserved) return true;
  }
  return $complete ? false : null;
}

/** Reject currency strings, booleans, malformed arrays and amounts overflowing kopeck math. */
function mp_money($value): float {
  if (!is_numeric($value) || !is_finite((float)$value) || $value <= 0 || $value > intdiv(PHP_INT_MAX-1999999,2000000)) return 0.0;
  return round((float)$value, 2);
}

/** Пара цен относится к одному предложению и размеру. */
function mp_price_pair($current, $old, $kind) {
  $current = mp_money($current);
  $old = mp_money($old);
  return $current > 0 ? ['current'=>$current, 'old'=>$old > $current ? $old : null, 'kind'=>$kind] : null;
}

function mp_wb_prices($token, &$errors) {
  $result = []; $ids = [];
  $base = cfg('wb_prices_api') ?: 'https://discounts-prices-api.wildberries.ru';
  $headers = ['Authorization: '.$token];
  $url = rtrim($base,'/').'/api/v2/list/goods/filter';
  $consume = static function (array $data, ?array $requested = null) use (&$result, &$ids): int {
    $items = $data['data']['listGoods'] ?? null;
    if (!empty($data['error']) || !is_array($items) || !array_is_list($items)) throw new RuntimeException('WB не вернул список цен.');
    foreach ($items as $item) {
      $nm=mp_external_id($item['nmID'] ?? '');
      if ($nm==='' || ($requested !== null && !isset($requested[$nm])) || ($item['currencyIsoCode4217'] ?? 'RUB') !== 'RUB') continue;
      $ids[$nm]=true;
      foreach ($item['sizes'] ?? [] as $size) {
        $amount=$size['discountedPrice'] ?? null;
        if (!is_numeric($amount) || $amount<=0) {
          if (!empty($item['discount'])) continue;
          $amount=$size['price'] ?? 0;
        }
        if (!is_numeric($amount)) continue;
        $pair=mp_price_pair($amount,$size['price'] ?? 0,'seller');
        if (!$pair) continue;
        if ($pair['old']!==null) $pair['kind']='promotion';
        if (!isset($result[$nm]) || $pair['current']<$result[$nm]['current']) $result[$nm]=$pair+['listing_id'=>$nm];
      }
    }
    return count($items);
  };
  $expected = [];
  foreach (q_all("SELECT external_id FROM mp_product_ids WHERE market='wb' AND retired=0 AND product_id IS NOT NULL AND shop_id=?",[shop_id('mp')]) as $row) {
    if ($nm=mp_external_id($row['external_id'])) $expected[$nm]=true;
  }
  // Do not spend the seller's quota retrying every legacy ID from a different
  // catalogue. Only a complete content scan can add to this list, never a delta.
  $expected=array_diff_key($expected,mp_missing_ids('wb'));
  $canRetry=true;
  for ($offset=0; $offset<50000; $offset+=1000) {
    if ($offset) usleep(610000);
    try {
      $before=count($ids);
      $count=$consume(mp_http('GET',$url.'?limit=1000&offset='.$offset,$headers));
      // getV2ListGoodsFilter ends on an empty list. A short page can have a successor.
      if (!$count) break;
      if ($offset && count($ids)===$before) {
        // An echoed last partial page cannot contribute new IDs. The targeted
        // POST below still checks every expected listing without a usable price.
        if ($count<1000) break;
        throw new RuntimeException('WB повторил страницу цен.');
      }
      if ($offset===49000) throw new RuntimeException('Достигнут предел страниц цен WB.');
    } catch (RuntimeException $e) {
      $errors[]='WB · список цен: '.$e->getMessage();
      if (!$expected) return $result;
      $canRetry=!in_array($e->getCode(),[401,402,403,429],true);
      break;
    }
  }
  // Cards may appear in Content before they reach the paginated price listing.
  foreach ($canRetry ? array_chunk(array_keys(array_diff_key($expected,$result)),1000) : [] as $chunk) {
    usleep(610000);
    try {
      $data=mp_http('POST',$url,$headers,['nmList'=>array_map('intval',$chunk)]);
      $consume($data,array_fill_keys($chunk,true));
    } catch (RuntimeException $e) {
      $errors[]='WB · запрос цен по nmID: '.$e->getMessage();
      if (in_array($e->getCode(),[401,402,403,429],true)) break;
    }
  }
  $ids += $expected;
  // Витрина возвращает цены в копейках. Часть карточек может отсутствовать в этом регионе.
  $hosts = cfg('wb_public_price_api') ? [cfg('wb_public_price_api')] : [
    'https://card.wb.ru/cards/v4/detail',
    'https://www.wildberries.ru/__internal/u-card/cards/v4/detail',
  ];
  $publicEndpoint = null;
  $storeIds = [];
  $publicCards = 0;
  foreach (array_chunk(array_keys($ids),60) as $chunk) {
    $query = http_build_query(['appType'=>1,'curr'=>'rub','dest'=>cfg('wb_price_dest') ?: '-1257786','nm'=>implode(';',$chunk)]);
    $items = null;
    foreach ($publicEndpoint ? [$publicEndpoint] : $hosts as $endpoint) {
      try {
        $data = mp_http('GET',$endpoint.'?'.$query,[],null,7);
        $candidate = $data['products'] ?? $data['data']['products'] ?? null;
        if (!is_array($candidate)) continue;
        $items = $candidate;
        $publicEndpoint = $endpoint;
        break;
      } catch (Throwable $e) { /* Another storefront URL can still answer. */ }
    }
    if ($items === null) break;
    $requested=array_fill_keys($chunk,true);
    foreach ($items as $item) {
      $sku=mp_external_id($item['id'] ?? '');
      if ($sku==='' || !isset($requested[$sku])) continue;
      $publicCards++;
      $supplier = (int)($item['supplierId'] ?? 0);
      if ($supplier>0) $storeIds[$supplier]=($storeIds[$supplier] ?? 0)+1;
      $best = null;
      foreach ($item['sizes'] ?? [] as $size) {
        $price = $size['price'] ?? [];
        $p = mp_price_pair(mp_money($price['product'] ?? null)/100,mp_money($price['basic'] ?? null)/100,'display');
        if ($p && (!$best || $p['current']<$best['current'])) $best=$p;
      }
      if ($best) $result[$sku]=$best+['listing_id'=>$sku];
    }
  }
  $missing=array_diff_key($expected,$result);
  if ($missing) $errors[]='WB не вернул цену для '.count($missing).' карточек после повторной проверки по nmID. Примеры: '.implode(', ',array_slice(array_keys($missing),0,10)).'.';
  if ($publicCards>=2 && count($storeIds)===1 && reset($storeIds)===$publicCards) {
    setting_save('wb_discovered_shop','https://www.wildberries.ru/seller/'.array_key_first($storeIds));
  }
  return $result;
}

function mp_ozon_prices($cfg, &$errors, ?array &$archived=null) {
  $base=rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru','/');
  $headers=['Client-Id: '.$cfg['ozon_client_id'],'Api-Key: '.$cfg['ozon_api_key']];
  $result=[]; $cursor=''; $seen=[]; $received=[]; $total=null; $byOffer=$archived=[];
  for ($page=0; $page<50; $page++) {
    $data=mp_http('POST',$base.'/v5/product/info/prices',$headers,['cursor'=>$cursor,'filter'=>['visibility'=>'ALL'],'limit'=>1000]);
    $data = $data['result'] ?? $data;
    if (!is_array($data['items'] ?? null) || !array_is_list($data['items'])) throw new RuntimeException('Ozon не вернул список цен.');
    $total ??= $data['total_items'] ?? $data['total'] ?? null;
    foreach ($data['items'] as $item) {
      $sku=trim((string)($item['offer_id'] ?? ''));
      if ($sku==='') continue;
      // ALL can include retired IDs whose offer_id has since been reused.
      $id=mp_external_id($item['product_id'] ?? '');
      $received[$id!=='' ? $id : 'offer:'.$sku]=true;
      if (mp_ozon_archived($item)) {
        if ($id!=='') $archived[$id]=true;
        continue;
      }
      $price=$item['price'] ?? [];
      if (($price['currency_code'] ?? 'RUB') !== 'RUB') continue;
      $regular=mp_money($price['price'] ?? null);
      $seller=mp_money($price['marketing_seller_price'] ?? null);
      if ($regular && $seller>$regular) $seller=$regular;
      $reference=max(mp_money($price['old_price'] ?? null),$regular);
      $p=mp_price_pair($seller ?: $regular,$reference,$seller > 0 && $seller < $reference ? 'promotion' : 'seller');
      $display=mp_price_pair($price['marketing_price'] ?? null,max($reference,$seller),'display');
      if ($display && (!$p || $display['current'] <= $p['current'])) $p=$display;
      if (!$p) continue;
      $entry=$p+['external_id'=>$id];
      if (isset($byOffer[$sku][$id]) && $byOffer[$sku][$id]!==$entry) throw new RuntimeException('Ozon вернул разные цены одного товара.');
      $byOffer[$sku][$id]=$entry;
    }
    $next=(string)($data['cursor'] ?? '');
    if ((int)$total>0 && count($received)>=(int)$total) break;
    if ($next==='' || !$data['items']) {
      if (count($received)<(int)$total) throw new RuntimeException('Ozon завершил выдачу до получения всех цен.');
      break;
    }
    if (isset($seen[$next])) throw new RuntimeException('Ozon повторил курсор страницы цен.');
    if ($page===49) throw new RuntimeException('Достигнут предел страниц цен Ozon.');
    $seen[$next]=true;
    $cursor=$next;
  }
  // Do not publish an unverified price if the catalogue request fails.
  $catalog=mp_ozon_fetch($cfg['ozon_client_id'],$cfg['ozon_api_key'],false,$errors,$catalogArchive);
  $archived+=$catalogArchive;
  foreach ($catalog as $sku=>$offer) {
    $id=$offer['external_id'];
    if (!isset($byOffer[$sku]) || isset($archived[$id])) continue;
    if ($id==='' || !isset($byOffer[$sku][$id])) {
      $errors[]='Ozon · ID товара в ценах не совпал с каталогом, цена пропущена.';
      continue;
    }
    $result[$sku]=$byOffer[$sku][$id];
    $listing=mp_price_listing_id('ozon',$offer['url'] ?? '');
    if ($listing !== '') $result[$sku]['listing_id']=$listing;
  }
  return $result;
}

/** A confirmed archive must not reappear via the previous price or a listing URL. */
function mp_ozon_clear_archived_prices(array $snapshot, array $archived): array {
  if (!$archived) return $snapshot;
  foreach ($snapshot['items'] ?? [] as $sku=>$pair) {
    if (!isset($archived[$pair['external_id'] ?? ''])) continue;
    unset($snapshot['items'][$sku]);
    foreach (['listing_id'=>'listing_skus','external_id'=>'external_skus'] as $field=>$index) {
      $id=$pair[$field] ?? '';
      if (($snapshot[$index][$id] ?? null)===$sku) unset($snapshot[$index][$id]);
    }
  }
  foreach (['listings','external'] as $index) {
    foreach ($snapshot['archive'][$index] ?? [] as $key=>$pair) {
      if (isset($archived[$pair['external_id'] ?? ''])) unset($snapshot['archive'][$index][$key]);
    }
    if (empty($snapshot['archive'][$index])) unset($snapshot['archive'][$index]);
  }
  return $snapshot;
}

// A business ID forms part of every Yandex offer ID. Changing the token must never
// replace an unrelated seller's card or price archive in a pre-existing profile.
function mp_ymarket_scope_conflict(array $cfg): bool {
  if (empty($cfg['ymarket_business_id'])) return false;
  $prefix=mp_ymarket_scope($cfg).':';
  return (bool)q_val("SELECT 1 FROM mp_product_ids WHERE shop_id=? AND market='ymarket'
    AND retired=0 AND product_id IS NOT NULL AND substr(external_id,1,?)<>? LIMIT 1",
    [shop_id('mp'),strlen($prefix),$prefix]);
}
function mp_guard_ymarket_scope(array &$cfg,array &$errors): void {
  if (empty($cfg['ymarket_token']) || empty($cfg['ymarket_business_id'])) return;
  try {
    if (!mp_ymarket_scope_conflict($cfg)) return;
    $errors[]='Яндекс Маркет · у привязанных товаров другой ID бизнеса. Создайте отдельный магазин для нового кабинета. Ссылки, цены и остатки Яндекса сохранены.';
  } catch (Throwable $e) {
    $errors[]='Яндекс Маркет · не удалось сверить ID бизнеса. Проверьте настройки магазина.';
  }
  $cfg['ymarket_token']='';
}

function mp_ymarket_scope(array $cfg): string {
  $id=(string)($cfg['ymarket_business_id'] ?? '');
  if (!preg_match('~^[1-9][0-9]{0,15}$~D',$id)) throw new DomainException('Укажите числовой ID кабинета Яндекс Маркета.');
  return $id;
}
function mp_ymarket_offer_id(string $business,string $offer): string {
  return $business.':'.hash('sha256',mb_strtolower(trim($offer)));
}
function mp_ymarket_pages(array $cfg,string $endpoint,string $items): Generator {
  $id=mp_ymarket_scope($cfg);
  $limit=match($endpoint) {'offer-mappings'=>100,'offer-prices'=>500,default=>200};
  $filters=$endpoint==='offer-mappings'?['archived'=>false]:[];
  yield from mp_ymarket_read_pages($cfg,'/v2/businesses/'.$id.'/'.$endpoint,$items,$limit,$filters);
}

/** All read methods here use forward-only page tokens, not page numbers. */
function mp_ymarket_read_pages(array $cfg,string $path,string $items,int $limit,array $body=[]): Generator {
  $url=rtrim(cfg('ymarket_api') ?: 'https://api.partner.market.yandex.ru','/').$path;
  $headers=['Api-Key: '.$cfg['ymarket_token']];
  $token='';$seen=[];
  for ($page=0;$page<200;$page++) {
    $query=['limit'=>$limit]+($token===''?[]:['pageToken'=>$token]);
    $request=$url.'?'.http_build_query($query);
    // Retry the exact same read before yielding any row. Page tokens must
    // never advance on a transient server failure. Do not retry access denials.
    foreach ([0,2,6] as $delay) {
      if ($delay) sleep($delay);
      try {
        $data=$path==='/v2/campaigns' ? mp_http('GET',$request,$headers)
          : (mp_http('POST',$request,$headers,(object)$body)['result'] ?? []);
        break;
      } catch (RuntimeException $e) {
        if ($delay===6 || !in_array($e->getCode(),[500,502,503,504],true)) throw $e;
      }
    }
    if (isset($body['partnerWarehouseId']) && ($data['partnerWarehouseId']??null)!==$body['partnerWarehouseId']) {
      throw new RuntimeException('Яндекс Маркет вернул остатки другого склада.');
    }
    $list=$data[$items] ?? null;
    if (!is_array($list)) throw new RuntimeException('Яндекс Маркет не вернул '.$items.'.');
    yield from $list;
    $token=(string)($data['paging']['nextPageToken'] ?? '');
    if ($token==='') return;
    if (isset($seen[$token])) throw new RuntimeException('API повторил идентификатор страницы.');
    $seen[$token]=true;
  }
  throw new RuntimeException('Превышено число страниц ответа API.');
}

/** FBY/LaaS and grouped shops report by campaign. Unified partner warehouses report by warehouse ID. */
function mp_ymarket_stock_flags(array $cfg): array {
  $id=mp_ymarket_scope($cfg);
  $base=rtrim(cfg('ymarket_api') ?: 'https://api.partner.market.yandex.ru','/');
  $business=mp_http('POST',$base.'/v2/businesses/'.$id.'/settings',['Api-Key: '.$cfg['ymarket_token']])['result']??[];
  $model=$business['settings']['warehouseModel']??'';
  if (!in_array($model,['CAMPAIGN','WAREHOUSE'],true) || (string)($business['info']['id']??$id)!==$id) {
    throw new RuntimeException('Яндекс Маркет не подтвердил настройки складов кабинета.');
  }
  $flags=[];
  $consume=static function(array $offer) use ($id,&$flags):void {
    $sku=trim((string)($offer['offerId']??''));
    if ($sku==='') return;
    // FIT includes reservations, FREEZE and returns are not available stock.
    foreach ($offer['stocks']??[] as $stock) {
      if (($stock['type']??'')!=='AVAILABLE') continue;
      $count=$stock['count']??null;
      if (!is_int($count) || $count<0) throw new RuntimeException('Яндекс Маркет не подтвердил доступное количество.');
      $key=mp_ymarket_offer_id($id,$sku);
      $flags[$key]=!empty($flags[$key]) || $count>0;
    }
  };
  foreach (mp_ymarket_read_pages($cfg,'/v2/campaigns','campaigns',100) as $campaign) {
    if ((string)($campaign['business']['id']??'')!==$id || ($campaign['apiAvailability']??'AVAILABLE')!=='AVAILABLE') continue;
    if ($model==='WAREHOUSE' && !in_array($campaign['placementType']??'',['FBY','LAAS'],true)) continue;
    $campaignId=mp_external_id($campaign['id']??'');
    if ($campaignId==='') throw new RuntimeException('Яндекс Маркет не вернул ID магазина.');
    foreach (mp_ymarket_read_pages($cfg,"/v2/campaigns/$campaignId/offers/stocks",'warehouses',100) as $warehouse) {
      foreach ($warehouse['offers']??[] as $offer) $consume($offer);
    }
  }
  if ($model==='WAREHOUSE') {
    foreach (mp_ymarket_read_pages($cfg,"/v3/businesses/$id/warehouses",'warehouses',30) as $warehouse) {
      if (!in_array('AVAILABLE',array_column($warehouse['models']??[],'apiAvailability'),true)) continue;
      $warehouseId=$warehouse['id']??null;
      if (!is_int($warehouseId) || $warehouseId<=0) throw new RuntimeException('Яндекс Маркет не вернул ID склада.');
      foreach (mp_ymarket_read_pages($cfg,"/v3/businesses/$id/offers/stocks",'offers',100,['partnerWarehouseId'=>$warehouseId]) as $offer) $consume($offer);
    }
  }
  return $flags;
}

/** Seller prices expose a base price and a seller discount. */
function mp_ymarket_prices(array $cfg): array {
  $business=mp_ymarket_scope($cfg);
  $prices=[];
  foreach (mp_ymarket_pages($cfg,'offer-prices','offers') as $offer) {
    $sku=trim((string)($offer['offerId'] ?? ''));
    $price=$offer['price'] ?? [];
    if ($sku==='' || !in_array($price['currencyId'] ?? null,['RUR','RUB'],true)) continue;
    $value=mp_money($price['value'] ?? null);
    $old=mp_money($price['discountBase'] ?? null);
    $pair=mp_price_pair($value,$old,$old>$value ? 'promotion' : 'seller');
    if ($pair) $prices[$sku]=$pair+['external_id'=>mp_ymarket_offer_id($business,$sku)];
  }
  return $prices;
}

function mp_price_archive(array $previous, string $code): array {
  $archive=$previous['archive'] ?? [];
  foreach ($previous['items'] ?? [] as $pair) {
    if (!mp_buyer_price($pair) && !mp_promotion_price($pair) &&
        !(in_array($code,['ymarket','wb','ozon'],true) && ($pair['kind'] ?? '')==='seller')) continue;
    if (!empty($pair['listing_id'])) $archive['listings'][(string)$pair['listing_id']]=$pair;
    if (!empty($pair['external_id'])) $archive['external'][(string)$pair['external_id']]=$pair;
  }
  return $archive;
}

/**
 * Both WB reports expose quantity available to customers by nmId, size and warehouse.
 * Do not sum transit quantities, treat a missing item as unknown, and do not publish
 * zero when one of the two reports was unavailable or truncated.
 */
function mp_wb_stock_flags(string $token,array &$errors): array {
  $base=rtrim(cfg('wb_analytics_api') ?: 'https://seller-analytics-api.wildberries.ru','/');
  $flags=[];
  $complete=true;
  $limit=10000;
  foreach (['wb-warehouses'=>'WB','seller-warehouses'=>'продавца'] as $endpoint=>$label) {
    $url=$base.'/api/analytics/v1/stocks-report/'.$endpoint;
    try {
      $previous=null;
      for ($offset=0;;$offset+=$limit) {
        if ($offset) sleep(20); // WB allows three requests per minute to this method.
        try {
          $data=mp_http('POST',$url,['Authorization: '.$token],['limit'=>$limit,'offset'=>$offset]);
        } catch (RuntimeException $e) {
          if ($e->getCode()===204) break;
          throw $e;
        }
        $rows=$data['data']['items'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) throw new RuntimeException('в ответе нет списка остатков.');
        foreach ($rows as $row) {
          $nm=mp_external_id($row['nmId'] ?? '');
          $qty=$row['quantity'] ?? null;
          if ($nm==='' || !is_int($qty) || $qty<0) throw new RuntimeException('получена неполная строка остатков.');
          $flags[$nm]=!empty($flags[$nm]) || $qty>0;
        }
        if (count($rows)<$limit) break;
        $first=$rows[0];
        if ($first===$previous || $offset>=90000) throw new RuntimeException('не удалось получить все страницы остатков.');
        $previous=$first;
        unset($rows,$data);
      }
    } catch (Throwable $e) {
      $complete=false;
      $errors[]='Остатки на складах '.$label.' (Аналитика WB): '.$e->getMessage();
    }
  }
  return $complete ? $flags : array_filter($flags);
}

/** Any verified stock is enough, but all linked sources must confirm a stockout. */
function mp_stock_status(array $flags): ?string {
  if (in_array(true,$flags,true)) return 'in';
  foreach ($flags as $flag) if ($flag!==false) return null;
  return $flags ? 'order' : null;
}

/** The hourly worker only touches already bound products. No matching by seller SKU. */
function mp_refresh_stocks(array $cfg,array &$errors): int {
  mp_guard_ymarket_scope($cfg,$errors);
  $stock=[];
  if (!empty($cfg['wb_token'])) $stock['wb']=mp_wb_stock_flags($cfg['wb_token'],$errors);
  if (!empty($cfg['ozon_client_id']) && !empty($cfg['ozon_api_key'])) {
    try {
      foreach (mp_ozon_fetch($cfg['ozon_client_id'],$cfg['ozon_api_key']) as $offer) {
        if ($offer['external_id']!=='') $stock['ozon'][$offer['external_id']]=$offer['stock'];
      }
    } catch (Throwable $e) { $errors[]='Остатки Ozon: '.$e->getMessage(); }
  }
  if (!empty($cfg['ymarket_business_id']) && !empty($cfg['ymarket_token'])) {
    try { $stock['ymarket']=mp_ymarket_stock_flags($cfg); }
    catch (Throwable $e) { $errors[]='Остатки Яндекс Маркета: '.$e->getMessage(); }
  }
  if (!$stock) return 0;
  $shop=shop_id('mp');
  $pdo=db();
  $changed=0;
  $pdo->exec('BEGIN IMMEDIATE');
  try {
    $apply=$pdo->prepare('UPDATE products SET stock=?,updated_at=? WHERE id=? AND stock=?');
    $draft=$pdo->prepare("UPDATE drafts SET data=? WHERE entity='product' AND entity_id=?");
    $rows=q_all("SELECT p.id,p.stock,w.external_id wb,w.shop_id wb_shop,o.external_id ozon,o.shop_id ozon_shop,
        y.external_id ymarket,y.shop_id ymarket_shop
      FROM products p
      LEFT JOIN mp_product_ids w ON w.product_id=p.id AND w.market='wb' AND w.retired=0
      LEFT JOIN mp_product_ids o ON o.product_id=p.id AND o.market='ozon' AND o.retired=0
      LEFT JOIN mp_product_ids y ON y.product_id=p.id AND y.market='ymarket' AND y.retired=0
      WHERE w.shop_id=? OR o.shop_id=? OR y.shop_id=?",[$shop,$shop,$shop]);
    $at=now();
    foreach ($rows as $row) {
      $flags=[];
      foreach (['wb','ozon','ymarket'] as $code) {
        if ($row[$code]===null) continue;
        $flags[]=(int)$row[$code.'_shop']===$shop ? ($stock[$code][$row[$code]] ?? null) : null;
      }
      $next=mp_stock_status($flags);
      if (!$next || $next===$row['stock']) continue;
      $apply->execute([$next,$at,$row['id'],$row['stock']]);
      $changed++;
      // Preserve any distinct availability the editor intentionally entered in a draft.
      $d=draft_get('product',$row['id']);
      if ($d && ($d['stock']??null)===$row['stock']) {
        $d['stock']=$next;
        $draft->execute([json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),(string)$row['id']]);
      }
    }
    $pdo->exec('COMMIT');
    return $changed;
  } catch (Throwable $e) {
    $pdo->exec('ROLLBACK');
    throw $e;
  }
}

function mp_refresh_prices($cfg,&$errors,bool $checkStock=true) {
  mp_guard_ymarket_scope($cfg,$errors);
  $lock=fopen(cfg('data_dir').'/mp-price-refresh.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) {
    if ($lock) fclose($lock);
    $errors[]='Цены уже обновляются. Следующее обновление использует сохранённые данные.';
    return;
  }
  try {
    $shop=shop_id('mp');
    unset($GLOBALS['avtom_settings_cache']['mp_display_prices']);
    $all=setting_raw('mp_display_prices') ?: [];
    $saved=shop_prices($all,$shop,false);
    $checks=setting_raw(mp_price_checks_key($shop)) ?: [];
    $updated=false;
    foreach (['wb','ozon','ymarket'] as $code) {
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
      try {
        if ($code==='wb' && !empty($cfg['wb_token'])) $prices=mp_wb_prices($cfg['wb_token'],$errors);
        elseif ($code==='ozon' && !empty($cfg['ozon_client_id']) && !empty($cfg['ozon_api_key'])) {
          $prices=mp_ozon_prices($cfg,$errors,$archived);
          if (!empty($saved[$code]) && ($saved[$code]['scope']??(string)$cfg['ozon_client_id'])===(string)$cfg['ozon_client_id']) {
            // Some sellers' ALL responses omit archived rows entirely. A complete
            // content scan records missing IDs per seller; never reuse their prices.
            $inactive=$archived+mp_missing_ids('ozon');
            foreach ($prices as $price) unset($inactive[$price['external_id']]);
            $clean=mp_ozon_clear_archived_prices($saved[$code],$inactive);
            if ($clean!==$saved[$code]) { $saved[$code]=$clean; $updated=true; }
          }
        }
        elseif ($code==='ymarket' && !empty($cfg['ymarket_token']) && !empty($cfg['ymarket_business_id'])) $prices=mp_ymarket_prices($cfg);
        else continue;
        if (!$prices && !empty($saved[$code]['items'])) { $errors[]=strtoupper($code).' · API вернул пустой список цен. Предыдущие цены сохранены.'; continue; }
        $listings=[]; $externalIds=[];
        foreach ($prices as $sku=>$price) {
          if (!empty($price['listing_id'])) {
            $id=(string)$price['listing_id'];
            $listings[$id]=array_key_exists($id,$listings) ? null : $sku;
          }
          if (!empty($price['external_id'])) {
            $id=(string)$price['external_id'];
            $externalIds[$id]=array_key_exists($id,$externalIds) ? null : $sku;
          }
        }
        $old=$saved[$code] ?? [];
        $scope=match($code) {
          'wb'=>hash('sha256',$cfg['wb_token']),
          'ozon'=>(string)$cfg['ozon_client_id'],
          'ymarket'=>mp_ymarket_scope($cfg),
        };
        $archive=isset($old['scope']) && $old['scope']!==$scope ? [] : mp_price_archive($old,$code);
        // Keep only missing, unambiguous identities in the archive. Repeating the
        // same price response must not double the snapshot or evict catalogue caches.
        foreach (['listings'=>$listings,'external'=>$externalIds] as $key=>$present) {
          if (isset($archive[$key])) {
            $archive[$key]=array_diff_key($archive[$key],$present);
            if (!$archive[$key]) unset($archive[$key]);
          }
        }
        $legacy=$code==='ymarket' && ($old['scope']??$scope)===$scope
          ? ($old['legacy_items'] ?? (empty($old['scope']) ? ($old['items'] ?? []) : [])) : [];
        $snapshot=['scope'=>$scope,'items'=>$prices,'listing_skus'=>$listings,'external_skus'=>$externalIds,'archive'=>$archive,'legacy_items'=>$legacy];
        $checks[$code]=time();
        unset($old['at']);
        // SQLite JSON reads integer-valued floats back as ints, so compare values.
        if ($old==$snapshot) continue;
        $saved[$code]=['at'=>$checks[$code]]+$snapshot;
        $updated=true;
      } catch (Throwable $e) { $errors[]=strtoupper($code).' · цены: '.$e->getMessage(); }
    }
    if (!empty($cfg['wb_token']) && (int)setting_raw('wb_sales_attempt')<time()-86400) {
      setting_save('wb_sales_attempt',time());
      try {
        $stats = rtrim(cfg('wb_stats_api') ?: 'https://statistics-api.wildberries.ru','/');
        $orders=mp_http('GET',$stats.'/api/v1/supplier/orders?dateFrom='.date('Y-m-d',strtotime('-29 days')),['Authorization: '.$cfg['wb_token']],null,15);
        $listings=[];
        foreach ($orders as $order) {
          if (empty($order['isCancel'])) {
            $listing=mp_external_id($order['nmId'] ?? $order['nmID'] ?? '');
            if ($listing!=='') $listings[$listing]=($listings[$listing] ?? 0)+1;
          }
        }
        $previous=setting_raw('wb_sales_by_listing') ?: [];
        foreach (q_all("SELECT external_id FROM mp_product_ids WHERE market='wb' AND shop_id=?",[$shop]) as $row) unset($previous[$row['external_id']]);
        setting_save('wb_sales_by_listing',$listings+$previous);
      } catch (Throwable $e) { $errors[]='Заказы WB: '.$e->getMessage(); }
    }
    $stockChanged=0;
    if ($checkStock && ($cfg['stock']??'0')==='1') {
      try { $stockChanged=mp_refresh_stocks($cfg,$errors); }
      catch (Throwable $e) { $errors[]='Не удалось обновить наличие: '.$e->getMessage(); }
    }
    if ($checks) setting_save(mp_price_checks_key($shop),$checks);
    if ($updated) foreach ($saved as $market=>$snapshot) {
      if ($shop) $all[$market]['shops'][$shop]=$snapshot;
      else $all[$market]=$snapshot+array_intersect_key($all[$market]??[],['shops'=>true]);
    }
    if ($updated) setting_save('mp_display_prices',$all);
    if (($updated || $stockChanged) && function_exists('avito_touch')) avito_touch();
  } finally {
    fclose($lock);
  }
}
