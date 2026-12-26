<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function product_review_links(array $product): array {
  $markets = marketplaces_all(true);
  $reviewLinks = [];
  $productLinks = product_links($product);
  foreach (['wb', 'ozon'] as $code) {
    if (!isset($markets[$code]) || empty($productLinks[$code])) continue;
    $market = $markets[$code];
    $target = parse_url($productLinks[$code]);
    $host = strtolower($target['host'] ?? '');
    $path = $target['path'] ?? '';
    if ($code === 'ozon' && in_array($host, ['ozon.ru', 'www.ozon.ru'], true) && preg_match('~^/product/[^/]+/?$~D', $path)) {
      $reviewLinks[$market['name']] = 'https://www.ozon.ru' . rtrim($path, '/') . '/reviews/';
    } elseif ($code === 'wb' && in_array($host, ['wildberries.ru', 'www.wildberries.ru'], true) && preg_match('~^/catalog/(\d+)/detail\.aspx$~D', $path, $match)) {
      $reviewLinks[$market['name']] = 'https://www.wildberries.ru/catalog/' . $match[1] . '/feedbacks';
    }
  }
  return $reviewLinks;
}

function product_market_rating(array $product): ?array {
  $links = product_links($product);
  $scores = [];
  foreach (['wb' => 'Wildberries', 'ozon' => 'Ozon'] as $code => $name) {
    $url = (string)($links[$code] ?? '');
    $id = $code === 'wb' ? mp_wb_product_nm($product)
      : (mp_link_ok($url, $code) ? mp_price_listing_id($code, $url) : '');
    if ($id === '') continue;
    $owner=$product['market_shops'][$code]??0;
    $key=($owner?"shop.$owner.":'').'mp_ratings.'.$code;
    $snapshot = setting_global($key);
    if (($snapshot['at'] ?? 0) < time() - 14 * 86400) continue;
    $item = $snapshot['items'][$id] ?? null;
    if (!is_numeric($item['rating'] ?? null) || !is_numeric($item['count'] ?? null)
        || $item['rating'] < 1 || $item['rating'] > 5 || (int)$item['count'] < 1) continue;
    $scores[$name] = ['rating'=>(float)$item['rating'], 'count'=>(int)$item['count']];
  }
  if (!$scores) return null;
  return [
    'rating' => array_sum(array_column($scores, 'rating')) / count($scores),
    'count' => array_sum(array_column($scores, 'count')),
    'sources' => $scores,
  ];
}

function mp_rating_wb_seller(array $config): array {
  if (empty($config['wb_token'])) throw new RuntimeException('Токен Wildberries не настроен');
  $headers = ['Authorization: '.$config['wb_token']];
  $base = 'https://feedbacks-api.wildberries.ru/api/v1/feedbacks';
  $feeds = [
    [$base, ['isAnswered'=>'false']],
    [$base, ['isAnswered'=>'true']],
    [$base.'/archive', []],
  ];
  $ratings = [];
  $seen = [];
  $take = 1000;
  foreach ($feeds as [$endpoint, $filter]) {
    for ($skip = 0; ; $skip += $take) {
      if ($skip >= 10000) throw new RuntimeException('Достигнут предел выдачи отзывов Wildberries');
      $query = http_build_query($filter + ['take'=>$take, 'skip'=>$skip, 'order'=>'dateDesc']);
      $reply = mp_http('GET', $endpoint.'?'.$query, $headers, null, 14);
      if (!is_array($reply['data'] ?? null) || !array_key_exists('feedbacks', $reply['data']) || !empty($reply['error'])) {
        throw new RuntimeException('Wildberries не вернул список отзывов');
      }
      $reviews = $reply['data']['feedbacks'] ?? [];
      foreach ($reviews as $review) {
        $feedbackId = (string)($review['id'] ?? '');
        $id = (string)($review['productDetails']['nmId'] ?? '');
        $stars = (int)($review['productValuation'] ?? 0);
        if ($feedbackId === '' || $id === '' || $stars < 1 || $stars > 5 || isset($seen[$feedbackId])) continue;
        $seen[$feedbackId] = true;
        $entry = $ratings[$id] ?? ['sum'=>0, 'count'=>0];
        $ratings[$id] = ['sum'=>$entry['sum'] + $stars, 'count'=>$entry['count'] + 1];
      }
      if (count($reviews) < $take) break;
    }
  }
  return array_map(fn($r) => ['rating'=>$r['sum'] / $r['count'], 'count'=>$r['count']], $ratings);
}

function mp_rating_wb(array $config): array {
  try {
    return mp_rating_wb_storefront();
  } catch (RuntimeException $storefrontError) {
    try {
      return mp_rating_wb_seller($config);
    } catch (RuntimeException $sellerError) {
      throw new RuntimeException($storefrontError->getMessage() . '. API отзывов: ' . $sellerError->getMessage(), 0, $sellerError);
    }
  }
}

function mp_rating_wb_storefront(): array {
  $urls = q_all("SELECT DISTINCT pl.url FROM product_links pl JOIN marketplaces m ON m.id=pl.mp_id
    JOIN products p ON p.id=pl.product_id LEFT JOIN mp_product_ids i ON i.product_id=p.id AND i.market='wb' AND i.retired=0
    WHERE m.code='wb' AND p.published=1 AND coalesce(i.shop_id,0)=?
    UNION SELECT DISTINCT p.wb_url FROM products p LEFT JOIN mp_product_ids i ON i.product_id=p.id AND i.market='wb' AND i.retired=0
    WHERE p.published=1 AND p.wb_url<>'' AND coalesce(i.shop_id,0)=?",[shop_id('mp'),shop_id('mp')]);
  $ids = array_unique(array_filter(array_map(fn($row) => mp_price_listing_id('wb', $row['url']), $urls)));
  if (!$ids) return [];
  $endpoints = [
    'https://card.wb.ru/cards/v4/detail',
    'https://www.wildberries.ru/__internal/u-card/cards/v4/detail',
  ];
  $used = null;
  $ratings = [];
  foreach (array_chunk($ids, 60) as $chunk) {
    $query = http_build_query(['appType'=>1, 'curr'=>'rub', 'dest'=>cfg('wb_price_dest') ?: '-1257786', 'nm'=>implode(';', $chunk)]);
    $items = null;
    foreach ($used ? [$used] : $endpoints as $endpoint) {
      try {
        $response = mp_http('GET', $endpoint . '?' . $query, [], null, 9);
        $items = $response['products'] ?? $response['data']['products'] ?? null;
        if (is_array($items)) { $used = $endpoint; break; }
      } catch (RuntimeException $e) { /* Try the other storefront endpoint on the first batch. */ }
    }
    if (!is_array($items)) throw new RuntimeException('Витрина Wildberries не вернула карточки');
    foreach ($items as $item) {
      $id = (string)($item['id'] ?? '');
      $rating = (float)($item['nmReviewRating'] ?? $item['reviewRating'] ?? 0);
      $count = (int)($item['nmFeedbacks'] ?? $item['feedbacks'] ?? 0);
      if ($id !== '' && $rating >= 1 && $rating <= 5 && $count > 0) $ratings[$id] = ['rating'=>$rating, 'count'=>$count];
    }
  }
  if (!$ratings) throw new RuntimeException('В карточках Wildberries нет оценок');
  return $ratings;
}

function mp_rating_ozon(array $config): array {
  if (empty($config['ozon_client_id']) || empty($config['ozon_api_key'])) throw new RuntimeException('Ключ Ozon не настроен');
  $headers = ['Client-Id: '.$config['ozon_client_id'], 'Api-Key: '.$config['ozon_api_key']];
  $ratings = [];
  $seen = [];
  $cursor = '';
  for ($page = 0; $page < 500; $page++) {
    $body = ['limit'=>100, 'sort_dir'=>'DESC', 'status'=>'ALL'];
    if ($cursor !== '') $body['last_id'] = $cursor;
    $response = mp_http('POST', 'https://api-seller.ozon.ru/v1/review/list', $headers, $body, 14);
    if (!is_array($response['reviews'] ?? null)) throw new RuntimeException('Ozon не вернул список отзывов');
    foreach ($response['reviews'] as $review) {
      $reviewId = (string)($review['id'] ?? '');
      $sku = (string)($review['sku'] ?? '');
      $stars = (int)($review['rating'] ?? 0);
      if ($reviewId === '' || $sku === '' || $stars < 1 || $stars > 5 || isset($seen[$reviewId])) continue;
      $seen[$reviewId] = true;
      $rating = $ratings[$sku] ?? ['sum'=>0, 'count'=>0];
      $ratings[$sku] = ['sum'=>$rating['sum'] + $stars, 'count'=>$rating['count'] + 1];
    }
    if (empty($response['has_next'])) return array_map(fn($r) => ['rating'=>$r['sum'] / $r['count'], 'count'=>$r['count']], $ratings);
    $next = (string)($response['last_id'] ?? '');
    if ($next === '' || $next === $cursor) throw new RuntimeException('Ozon не вернул следующую страницу отзывов');
    $cursor = $next;
  }
  throw new RuntimeException('Ozon не завершил выдачу отзывов');
}

function mp_refresh_ratings(bool $force = false): array {
  $lock = fopen(cfg('data_dir').'/mp-ratings.lock', 'c');
  if (!$lock) return [];
  try {
    if (!flock($lock, LOCK_EX | LOCK_NB)) return [];
    $results = [];
    foreach (['wb' => fn() => mp_rating_wb(mp_api_settings()), 'ozon' => fn() => mp_rating_ozon(mp_api_settings())] as $code => $fetch) {
      $status = setting_raw('mp_rating_status.' . $code) ?: [];
      $retryAfter = isset($status['error']) ? 3600 : 86400;
      if (!$force && ($status['at'] ?? 0) > time() - $retryAfter) continue;
      try {
        $items = $fetch();
        if ($items) setting_save('mp_ratings.' . $code, ['at'=>time(), 'items'=>$items]);
        $results[$code] = ['products'=>count($items)];
      } catch (Throwable $e) {
        $results[$code] = ['error'=>$e->getMessage()];
      }
      setting_save('mp_rating_status.' . $code, ['at'=>time()] + $results[$code]);
    }
    return $results;
  } finally {
    fclose($lock);
  }
}
