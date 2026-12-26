<?php
if (!defined('AVTOM')) exit;

function wb_discount_value(string $value): float {
  $value = num_clean($value);
  if (!preg_match('~^\d{1,2}(?:\.\d{1,2})?$~D', $value) || (float)$value > 99) {
    throw new DomainException('Укажите скидку от 0 до 99%.');
  }
  return (float)$value;
}

function mp_discount_rules(): array {
  $rules = [];
  foreach (q_all("SELECT key,value FROM settings WHERE key GLOB 'wb_discount.*' OR key GLOB 'mp_discount.*' ORDER BY key DESC") as $row) {
    [$prefix,$id] = explode('.',$row['key'],2);
    $value = json_decode($row['value'], true);
    $rules[(int)$id] = $prefix==='wb_discount' && is_numeric($value) ? ['source'=>'wb','percent'=>$value] : $value;
  }
  return $rules;
}

function mp_discount_default() {
  $rule = setting_raw('mp_discount_default');
  if ($rule !== null) return $rule;
  $legacy = setting_raw('wb_discount_default');
  return is_numeric($legacy) ? ['source'=>'wb','percent'=>$legacy] : null;
}

function mp_manual_price_rows(array $ids): array {
  if (!$ids) return [];
  $keys = array_map(fn($id) => 'mp_prices.'.(int)$id,$ids);
  $rows = [];
  foreach (array_chunk($keys,400) as $chunk) {
    $params = implode(',',array_fill(0,count($chunk),'?'));
    foreach (q_all("SELECT substr(key,11) AS id,value FROM settings WHERE key IN ($params)",$chunk) as $row) {
      $rows[(int)$row['id']] = json_decode($row['value'],true) ?: [];
    }
  }
  return $rows;
}

function mp_price_markets(): array {
  return ['wb'=>'Wildberries', 'ozon'=>'Ozon', 'ymarket'=>'Яндекс Маркет', 'avito'=>'Авито'];
}

function mp_price_sources(): array {
  return ['median'=>'Медиана выбранных'] + mp_price_markets() + ['manual'=>'Ручная цена'];
}

function mp_buyer_price(array $pair): ?float {
  $amount = (float)($pair['current'] ?? 0);
  $kind = $pair['kind'] ?? '';
  if ($amount <= 0) return null;
  if (in_array($kind, ['card','verified'], true) || ($kind === 'display' && (empty($pair['old']) || (float)$pair['old'] > $amount))) return $amount;
  return null;
}

function mp_promotion_price(array $pair): ?float {
  $amount = (float)($pair['current'] ?? 0);
  return ($pair['kind'] ?? '') === 'promotion' && $amount > 0 && (float)($pair['old'] ?? 0)>$amount ? $amount : null;
}

function mp_price_listing_id(string $code, string $url): string {
  $path = (string)parse_url($url,PHP_URL_PATH);
  $pattern = match ($code) {
    'wb' => '~/catalog/(\d+)(?:/|$)~',
    'ozon' => '~/product/(?:[^/]+-)?(\d+)/?$~',
    default => null,
  };
  return $pattern && preg_match($pattern,$path,$match) ? $match[1] : '';
}

/** WB article from saved identity or a validated product URL. Conflicts are not priced. */
function mp_wb_product_nm(array $product): string {
  $id=mp_external_id($product['market_ids']['wb'] ?? '');
  $url=(string)($product['links']['wb'] ?? $product['wb_url'] ?? '');
  $linked=$url!=='' && mp_link_ok($url,'wb') ? mp_external_id(mp_price_listing_id('wb',$url)) : '';
  if ($id!=='' && $url!=='' && $id!==$linked) return '';
  return $id!=='' ? $id : $linked;
}

function mp_price_checks_key(int $shop): string {
  return $shop ? "shop.$shop.mp_price_checks" : 'mp_price_checks';
}

function shop_prices(array $all,int $shop,bool $forDisplay=true): array {
  $prices=[];
  $checks=$forDisplay ? setting_raw(mp_price_checks_key($shop)) : [];
  foreach($all as $market=>$snap) {
    if ($shop) $snap=$snap['shops'][$shop]??[];
    unset($snap['shops']);
    if ($snap && $forDisplay) {
      $snap['_shop']=$shop;
      $snap['at']=max((int)($snap['at']??0),(int)($checks[$market]??0));
    }
    if ($snap) $prices[$market]=$snap;
  }
  return $prices;
}

function mp_price_snapshot_pair(array $snap, array $product, string $code): array {
  $shop=(int)($product['market_shops'][$code]??0);
  if (isset($snap['_shop'])) {
    if ($snap['_shop']!==$shop) return [];
  } elseif ($shop) {
    // Never fall through to the primary account while a new shop has no prices.
    $snap=$snap['shops'][$shop]??[];
  } elseif (!empty($snap['shops']) && empty($product['market_ids'][$code])) {
    // A legacy URL must identify exactly one account. Matching an offer code is insufficient.
    $listing=mp_price_listing_id($code,(string)($product['links'][$code]??$product[$code.'_url']??''));
    if ($listing!=='') {
      $matches=array_filter($snap['shops'],static fn($s)=>array_key_exists($listing,$s['listing_skus']??[]));
      if (array_key_exists($listing,$snap['listing_skus']??[])) $matches[]=$snap;
      if (count($matches)>1) return [];
      if ($matches) $snap=reset($matches);
    } elseif ($code==='ozon') return [];
  }
  if (!$snap) return [];
  if ($code==='wb') {
    $nm=mp_wb_product_nm($product);
    if ($nm==='') return [];
    $previous=$snap['archive']['listings'][$nm] ?? [];
    if ((string)($previous['listing_id'] ?? '')!==$nm) $previous=[];
    // New snapshots are indexed by nmID. Old snapshots contain a listing-to-seller-code index.
    if (array_key_exists($nm,$snap['listing_skus']??[]) && $snap['listing_skus'][$nm]===null) return [];
    $index=$snap['listing_skus'][$nm] ?? $nm;
    $pair=$snap['items'][$index] ?? [];
    if ((string)($pair['listing_id'] ?? '')!==$nm) return $previous ? $previous+['archived'=>true] : [];
    return ($pair['current'] ?? 0)>0 ? $pair : ($previous ? $previous+['archived'=>true] : []);
  }
  $listing = mp_price_listing_id($code,(string)($product['links'][$code] ?? $product[$code.'_url'] ?? ''));
  $externalId = (string)($product['market_ids'][$code] ?? '');
  $archive=$snap['archive'] ?? [];
  $previous=$archive['external'][$externalId] ?? $archive['listings'][$listing] ?? [];
  if ($previous) $previous['archived']=true;
  if ($externalId!=='' && (string)($previous['external_id']??'')!==$externalId) $previous=[];
  if ($listing!=='' && !empty($previous['listing_id']) && (string)$previous['listing_id']!==$listing) $previous=[];
  if ($code==='ymarket') {
    if ($externalId==='') return $snap['legacy_items'][$product['sku']] ?? (empty($snap['scope']) ? ($snap['items'][$product['sku']] ?? []) : []);
    if (!array_key_exists($externalId,$snap['external_skus']??[])) return $previous;
    $sku=$snap['external_skus'][$externalId];
    if ($sku===null) return [];
    $pair=$snap['items'][$sku] ?? [];
    return ($pair['external_id']??'')===$externalId && ($pair['current']??0)>0 ? $pair : $previous;
  }
  $prefer = static function (array $pair) use ($previous,$listing,$externalId): array {
    if ($externalId!=='' && (string)($pair['external_id']??'')!==$externalId) return $previous;
    if ($listing!=='' && !empty($pair['listing_id']) && (string)$pair['listing_id']!==$listing) return [];
    // A fresh regular price wins over an expired promotion.
    return ($pair['current']??0)>0 ? $pair : $previous;
  };
  if ($code === 'ozon' && $externalId !== '' && array_key_exists($externalId,$snap['external_skus'] ?? [])) {
    $sku=$snap['external_skus'][$externalId];
    return $sku===null ? [] : $prefer($snap['items'][$sku] ?? []);
  }
  if ($listing !== '' && array_key_exists($listing,$snap['listing_skus'] ?? [])) {
    $sku=$snap['listing_skus'][$listing];
    return $sku===null ? [] : $prefer($snap['items'][$sku] ?? []);
  }
  $pair = $snap['items'][$product['sku']??''] ?? [];
  if ($code==='ozon' && $externalId==='' && $listing!=='' && empty($pair['listing_id'])) return $previous;
  return $prefer($pair);
}

function mp_calculation_inputs(array $snapshots, array $product, array $manual, $rule = null): array {
  $defaults=setting_global('mp_api') ?: [];
  $prices = [];
  $basis = [];
  $automatic = [];
  foreach (mp_price_markets() as $code => $_) {
    $owner=$product['market_shops'][$code]??0;
    $options=$owner ? (setting_raw("shop.$owner.mp_api") ?: []) : $defaults;
    $allowPromotion = ($options['promotion'] ?? '1') === '1';
    $allowSeller = ($options['wb_regular'] ?? '1') === '1';
    $pair = mp_price_snapshot_pair($snapshots[$code] ?? [],$product,$code);
    $automatic[$code] = mp_buyer_price($pair) ?? ($allowPromotion ? mp_promotion_price($pair) : null);
    if (($code==='ymarket' || ($code==='ozon' && ($options['ozon_regular']??'1')==='1') || ($code==='wb' && $allowSeller)) && ($pair['kind'] ?? '')==='seller' && (float)($pair['current'] ?? 0)>0) $automatic[$code]=(float)$pair['current'];
    $confirmed = mp_buyer_price($manual[$code] ?? []);
    $prices[$code] = $confirmed ?? $automatic[$code];
    $basis[$code] = $confirmed !== null ? 'Из таблицы или вручную'
      : ($automatic[$code] === null ? 'Цена покупателя не получена'
      : (!empty($pair['archived']) ? 'Последняя сохранённая цена, новая не получена' : match ($pair['kind']) {
        'card'=>'Цена с картой площадки', 'promotion'=>'Скидка продавца по API', 'seller'=>'Цена продавца по API', default=>'Цена на витрине',
      }));
  }
  $eligible = $rule['markets'] ?? array_keys(mp_price_markets());
  $selected = array_intersect_key($prices, array_flip($eligible));
  $values = array_values(array_filter($selected, fn($v)=>$v !== null));
  sort($values, SORT_NUMERIC);
  $n = count($values);
  $prices['median'] = $n ? ($values[intdiv($n-1,2)] + $values[intdiv($n,2)]) / 2 : null;
  $prices['average'] = $n ? array_sum($values) / $n : null;
  $prices['count'] = $n;
  $prices['basis'] = $basis;
  $prices['automatic'] = $automatic;
  $prices['eligible'] = $eligible;
  $catalog = (float)($product['price_from'] ?? 0);
  $prices['manual'] = $catalog > 0 ? round($catalog, 2) : null;
  return $prices;
}

function mp_offer_source($rule, bool $fixed): string {
  $source = $rule['source'] ?? '';
  if (isset(mp_price_sources()[$source])) return $source;
  return $fixed ? 'manual' : 'median';
}

function mp_calculate_offer(array $inputs, string $source, $rule): ?array {
  $base = $inputs[$source] ?? null;
  if ($base === null) return null;
  $percent = max(0, min(99, (float)($rule['percent'] ?? 0)));
  $points = (int)round($percent * 100);
  // A median of two prices can contain a half kopeck.
  $halfKopecks = (int)round($base * 200);
  $total = intdiv($halfKopecks * (10000 - $points) + 1999999, 2000000);
  return [
    'raw'=>$base, 'base'=>(int)ceil($base), 'current'=>max(1,$total),
    'discount'=>$percent, 'source'=>$source, 'count'=>$inputs['count'] ?? 0,
    'median'=>$inputs['median'] ?? null, 'average'=>$inputs['average'] ?? null,
  ];
}

function mp_offer_stats(?array $offer): string {
  return !empty($offer['count'])
    ? 'Медиана '.fmt_price($offer['median']).' · Средняя '.fmt_price($offer['average']).' · Площадок '.$offer['count']
    : 'Нет цен маркетплейсов для сравнения';
}
