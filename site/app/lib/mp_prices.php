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
  for ($offset=0; $offset<50000; $offset+=1000) {
    $data = mp_http('GET', $base . '/api/v2/list/goods/filter?limit=1000&offset=' . $offset, ['Authorization: '.$token]);
    $items = $data['data']['listGoods'] ?? [];
    foreach ($items as $item) {
      $sku = trim($item['vendorCode'] ?? '');
      if ($sku === '' || ($item['currencyIsoCode4217'] ?? 'RUB') !== 'RUB') continue;
      $ids[(int)$item['nmID']] = $sku;
      foreach ($item['sizes'] ?? [] as $size) {
        $p = mp_price_pair($size['discountedPrice'] ?? $size['price'] ?? 0, $size['price'] ?? 0, 'seller');
        if ($p && (!isset($result[$sku]) || $p['current'] < $result[$sku]['current'])) $result[$sku] = $p+['listing_id'=>(int)$item['nmID']];
      }
    }
    if (count($items)<1000) break;
  }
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
    if ($items === null && $publicEndpoint === null) break;
    foreach ($items ?? [] as $item) {
      $sku = $ids[(int)($item['id'] ?? 0)] ?? null;
      if (!$sku) continue;
      $publicCards++;
      $supplier = (int)($item['supplierId'] ?? 0);
      if ($supplier>0) $storeIds[$supplier]=($storeIds[$supplier] ?? 0)+1;
      $best = null;
      foreach ($item['sizes'] ?? [] as $size) {
        $price = $size['price'] ?? [];
        $p = mp_price_pair(($price['product'] ?? 0)/100,($price['basic'] ?? 0)/100,'display');
        if ($p && (!$best || $p['current']<$best['current'])) $best=$p;
      }
      if ($best) $result[$sku]=$best+['listing_id'=>(int)$item['id']];
    }
  }
  $display = count(array_filter($result,fn($p)=>$p['kind']==='display'));
  if ($display<count($ids)) $errors[]='WB: цена витрины подтверждена для '.$display.' из '.count($ids).' карточек. Для остальных карточек доступна цена продавца.';
  if ($publicCards>=2 && count($storeIds)===1 && reset($storeIds)===$publicCards) {
    setting_save('wb_discovered_shop','https://www.wildberries.ru/seller/'.array_key_first($storeIds));
  }
  return $result;
}

function mp_ozon_prices($cfg) {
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
      $p=mp_price_pair($buyer>0 ? $buyer : ($seller>0 ? $seller : ($price['price'] ?? 0)), $price['old_price'] ?? 0,$buyer>0 ? 'display':'seller');
      if ($p) $result[$item['offer_id']]=$p;
    }
    $next=(string)($data['cursor'] ?? '');
    if ($next==='' || isset($seen[$next]) || empty($data['items'])) break;
    $seen[$next]=true;
    $cursor=$next;
  }
  return $result;
}

function mp_refresh_prices($cfg,&$errors) {
  $saved=setting_raw('mp_display_prices') ?: [];
  foreach (['wb','ozon'] as $code) {
    try {
      if ($code==='wb' && $cfg['wb_token']) $prices=mp_wb_prices($cfg['wb_token'],$errors);
      elseif ($code==='ozon' && $cfg['ozon_client_id'] && $cfg['ozon_api_key']) $prices=mp_ozon_prices($cfg);
      else continue;
      $saved[$code]=['at'=>time(),'items'=>$prices];
    } catch (Throwable $e) { $errors[]=strtoupper($code).' · цены: '.$e->getMessage(); }
  }
  setting_save('mp_display_prices',$saved);
}
