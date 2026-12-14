<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

/** Пара цен относится к одному предложению и размеру. */
function mp_price_pair($current, $old, $kind) {
  $current = round((float)$current, 2);
  $old = round((float)$old, 2);
  return $current > 0 ? ['current'=>$current, 'old'=>$old > $current ? $old : null, 'kind'=>$kind] : null;
}

function mp_wb_prices($token, &$errors) {
  $result = []; $ids = [];
  $base = cfg('wb_prices_api') ?: 'https://discounts-prices-api.wildberries.ru';
  $headers = ['Authorization: '.$token];
  $url = rtrim($base,'/').'/api/v2/list/goods/filter';
  $consume = static function (array $data, ?array $requested = null) use (&$result, &$ids): int {
    $items = $data['data']['listGoods'] ?? null;
    if (!empty($data['error']) || !is_array($items)) throw new RuntimeException('WB не вернул список цен.');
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
  for ($offset=0; $offset<50000; $offset+=1000) {
    if ($offset) usleep(610000);
    try {
      if ($consume(mp_http('GET',$url.'?limit=1000&offset='.$offset,$headers))<1000) break;
    } catch (RuntimeException $e) {
      $errors[]='WB · список цен: '.$e->getMessage();
      if (!$expected) return $result;
      break;
    }
  }
  // Cards may appear in Content before they reach the paginated price listing.
  foreach (array_chunk(array_keys(array_diff_key($expected,$result)),1000) as $chunk) {
    usleep(610000);
    try {
      $data=mp_http('POST',$url,$headers,['nmList'=>array_map('intval',$chunk)]);
      $consume($data,array_fill_keys($chunk,true));
    } catch (RuntimeException $e) {
      $errors[]='WB · запрос цен по nmID: '.$e->getMessage();
      if ($e->getCode()===429) break;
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
    foreach ($items ?? [] as $item) {
      $sku=mp_external_id($item['id'] ?? '');
      if ($sku==='' || !isset($ids[$sku])) continue;
      $publicCards++;
      $supplier = (int)($item['supplierId'] ?? 0);
      if ($supplier>0) $storeIds[$supplier]=($storeIds[$supplier] ?? 0)+1;
      $best = null;
      foreach ($item['sizes'] ?? [] as $size) {
        $price = $size['price'] ?? [];
        $p = mp_price_pair(($price['product'] ?? 0)/100,($price['basic'] ?? 0)/100,'display');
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

function mp_ozon_prices($cfg, &$errors) {
  $base=cfg('ozon_api') ?: 'https://api-seller.ozon.ru';
  $headers=['Client-Id: '.$cfg['ozon_client_id'],'Api-Key: '.$cfg['ozon_api_key']];
  $result=[]; $cursor=''; $seen=[];
  for ($page=0; $page<50; $page++) {
    $data=mp_http('POST',$base.'/v5/product/info/prices',$headers,['cursor'=>$cursor,'filter'=>['visibility'=>'ALL'],'limit'=>1000]);
    $data = $data['result'] ?? $data;
    foreach ($data['items'] ?? [] as $item) {
      $price=$item['price'] ?? [];
      if (($price['currency_code'] ?? 'RUB') !== 'RUB') continue;
      $buyer=(float)($price['marketing_price'] ?? 0);
      $seller=(float)($price['marketing_seller_price'] ?? 0);
      $reference=max((float)($price['old_price'] ?? 0),(float)($price['price'] ?? 0));
      $p=mp_price_pair($seller, $reference,'promotion');
      if (!$p || $p['old'] === null) $p=mp_price_pair($price['price'] ?? 0, $price['old_price'] ?? 0,'seller');
      $display=mp_price_pair($buyer, max((float)($price['old_price'] ?? 0), $seller, (float)($price['price'] ?? 0)), 'display');
      if ($display && $display['old'] !== null) $p=$display;
      if ($p) $result[$item['offer_id']]=$p+['external_id'=>mp_external_id($item['product_id'] ?? '')];
    }
    $next=(string)($data['cursor'] ?? '');
    if ($next==='' || isset($seen[$next]) || empty($data['items'])) break;
    $seen[$next]=true;
    $cursor=$next;
  }
  if ($result) {
    try {
      $catalog=mp_ozon_fetch($cfg['ozon_client_id'],$cfg['ozon_api_key']);
      foreach ($catalog as $sku=>$offer) {
        $listing=mp_price_listing_id('ozon',$offer['url'] ?? '');
        if (!isset($result[$sku])) continue;
        if ($listing !== '') $result[$sku]['listing_id']=$listing;
        if ($result[$sku]['external_id'] === '') $result[$sku]['external_id']=$offer['external_id'];
      }
    } catch (Throwable $e) { $errors[]='Ozon · привязка цен к карточкам: '.$e->getMessage(); }
  }
  return $result;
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
  $base=cfg('ymarket_api') ?: 'https://api.partner.market.yandex.ru';
  $url=$base.'/v2/businesses/'.$id.'/'.$endpoint;
  $headers=['Api-Key: '.$cfg['ymarket_token']];
  $token='';$seen=[];
  for ($page=0;$page<200;$page++) {
    $query=['limit'=>($endpoint==='offer-mappings' ? 100 : 200)]+($token===''?[]:['pageToken'=>$token]);
    $data=mp_http('POST',$url.'?'.http_build_query($query),$headers,new stdClass);
    $list=$data['result'][$items] ?? null;
    if (!is_array($list)) throw new RuntimeException('Яндекс Маркет не вернул '.$items.'.');
    yield from $list;
    $token=(string)($data['result']['paging']['nextPageToken'] ?? '');
    if ($token==='') return;
    if (isset($seen[$token])) throw new RuntimeException('API повторил идентификатор страницы.');
    $seen[$token]=true;
  }
  throw new RuntimeException('Превышено число страниц ответа API.');
}

/** Seller prices expose a base price and a seller discount. */
function mp_ymarket_prices(array $cfg): array {
  $business=mp_ymarket_scope($cfg);
  $prices=[];
  foreach (mp_ymarket_pages($cfg,'offer-prices','offers') as $offer) {
    $sku=trim((string)($offer['offerId'] ?? ''));
    $price=$offer['price'] ?? [];
    if ($sku==='' || !in_array($price['currencyId'] ?? null,['RUR','RUB'],true)) continue;
    $value=(float)($price['value'] ?? 0);
    $old=(float)($price['discountBase'] ?? 0);
    $pair=mp_price_pair($value,$old,$old>$value ? 'promotion' : 'seller');
    if ($pair) $prices[$sku]=$pair+['external_id'=>mp_ymarket_offer_id($business,$sku)];
  }
  return $prices;
}

function mp_price_archive(array $previous, string $code): array {
  $archive=$previous['archive'] ?? [];
  foreach ($previous['items'] ?? [] as $pair) {
    if (!mp_buyer_price($pair) && !mp_promotion_price($pair) &&
        !(in_array($code,['ymarket','wb'],true) && ($pair['kind'] ?? '')==='seller')) continue;
    if (!empty($pair['listing_id'])) $archive['listings'][(string)$pair['listing_id']]=$pair;
    if (!empty($pair['external_id'])) $archive['external'][(string)$pair['external_id']]=$pair;
  }
  return $archive;
}

function mp_refresh_prices($cfg,&$errors) {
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
    $saved=shop_prices($all,$shop);
    foreach (['wb','ozon','ymarket'] as $code) {
      try {
        if ($code==='wb' && $cfg['wb_token']) $prices=mp_wb_prices($cfg['wb_token'],$errors);
        elseif ($code==='ozon' && $cfg['ozon_client_id'] && $cfg['ozon_api_key']) $prices=mp_ozon_prices($cfg,$errors);
        elseif ($code==='ymarket' && !empty($cfg['ymarket_token']) && !empty($cfg['ymarket_business_id'])) $prices=mp_ymarket_prices($cfg);
        else continue;
        if (!$prices && $code!=='wb' && !empty($saved[$code]['items'])) { $errors[]=strtoupper($code).' · API вернул пустой список цен'; continue; }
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
        $legacy=$code==='ymarket' ? ($old['legacy_items'] ?? (empty($old['scope']) ? ($old['items'] ?? []) : [])) : [];
        $saved[$code]=['at'=>time(),'scope'=>$scope,'items'=>$prices,'listing_skus'=>$listings,'external_skus'=>$externalIds,'archive'=>$archive,'legacy_items'=>$legacy];
      } catch (Throwable $e) { $errors[]=strtoupper($code).' · цены: '.$e->getMessage(); }
    }
    if (!empty($cfg['wb_token']) && (int)setting_raw('wb_sales_attempt')<time()-86400) {
      setting_save('wb_sales_attempt',time());
      try {
        $orders=mp_http('GET','https://statistics-api.wildberries.ru/api/v1/supplier/orders?dateFrom='.date('Y-m-d',strtotime('-29 days')),['Authorization: '.$cfg['wb_token']],null,15);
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
    foreach ($saved as $market=>$snapshot) {
      if ($shop) $all[$market]['shops'][$shop]=$snapshot;
      else $all[$market]=$snapshot+array_intersect_key($all[$market]??[],['shops'=>true]);
    }
    setting_save('mp_display_prices',$all);
    if (function_exists('avito_touch')) avito_touch();
  } finally {
    fclose($lock);
  }
}
