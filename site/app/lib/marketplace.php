<?php
/**
 * Подгрузка с маркетплейсов по API: ссылки на карточки, цены и наличие — по артикулу продавца.
 *  Ozon — Seller API (Client-Id + Api-Key, ключ с правами на чтение товаров);
 *  Wildberries — токен с доступом к «Контенту», «Ценам и скидкам» и «Статистике».
 * Ключи хранятся в настройках (раздел «Товары → Маркетплейсы», видит только владелец).
 * Товар на сайте и на маркетплейсе связываются по артикулу: «11-10262-HB» = offer_id на Ozon = артикул продавца на WB.
 * Изменения пишутся сразу в опубликованный товар и в его черновик, если он есть; в историю товара — запись «Маркетплейсы».
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

require_once __DIR__ . '/mp_prices.php';

function mp_api_settings() {
  return array_replace(['ozon_client_id' => '', 'ozon_api_key' => '', 'wb_token' => '', 'links' => 'empty', 'price' => '', 'stock' => '0', 'auto' => '0'], setting_raw('mp_api') ?: []);
}

/** Запрос к API. Возвращает массив из JSON или бросает исключение с понятным текстом */
function mp_http($method, $url, array $headers, $body = null, $timeout = 40) {
  $hdr = array_merge(['Accept: application/json'], $headers);
  if ($body !== null) { $hdr[] = 'Content-Type: application/json'; $body = json_encode($body, JSON_UNESCAPED_UNICODE); }
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('нет связи: ' . $err);
  } else {
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $hdr), 'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) throw new RuntimeException('нет связи');
    $code = preg_match('~\s(\d{3})\s~', $http_response_header[0] ?? '', $m) ? (int)$m[1] : 0;
  }
  $j = json_decode((string)$raw, true);
  if ($code === 401 || $code === 403) throw new RuntimeException('ключ не подошёл или у него нет нужных прав (ответ ' . $code . ')');
  if ($code === 429) throw new RuntimeException('слишком много запросов — маркетплейс просит подождать, попробуйте через минуту');
  if ($code >= 400 || !is_array($j)) throw new RuntimeException('ответ ' . $code . ': ' . mb_substr(trim(strip_tags((string)($j['message'] ?? $raw))), 0, 200));
  return $j;
}

function mp_ozon_offers($base, $h) {
  $offers = []; $last = '';
  for ($page = 0; $page < 50; $page++) {
    $r = mp_http('POST', $base . '/v3/product/list', $h, ['filter' => ['visibility' => 'ALL'], 'last_id' => $last, 'limit' => 1000]);
    $res = $r['result'] ?? $r;
    foreach ($res['items'] ?? [] as $it) if (!empty($it['offer_id'])) $offers[] = (string)$it['offer_id'];
    $last = (string)($res['last_id'] ?? '');
    if ($last === '' || count($res['items'] ?? []) < 1000) break;
  }
  return array_values(array_unique($offers));
}

/** Ozon: все товары продавца → [артикул => ['url', 'price', 'stock']] */
function mp_ozon_fetch($clientId, $apiKey) {
  $base = rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru', '/');
  $h = ['Client-Id: ' . $clientId, 'Api-Key: ' . $apiKey];
  $offers = mp_ozon_offers($base, $h);
  $out = [];
  foreach (array_chunk(array_values(array_unique($offers)), 1000) as $chunk) {
    $r = mp_http('POST', $base . '/v3/product/info/list', $h, ['offer_id' => $chunk]);
    foreach (($r['items'] ?? ($r['result']['items'] ?? [])) as $it) {
      $sku = $it['sku'] ?? null;
      if (!$sku) foreach ($it['sources'] ?? [] as $src) if (!empty($src['sku'])) { $sku = $src['sku']; break; }
      if (!$sku) $sku = $it['fbo_sku'] ?? ($it['fbs_sku'] ?? null);
      $stock = null;
      if (isset($it['stocks']['has_stock'])) $stock = (bool)$it['stocks']['has_stock'];
      elseif (isset($it['stocks']['stocks'])) $stock = array_sum(array_map(fn($s) => (int)($s['present'] ?? 0) - (int)($s['reserved'] ?? 0), $it['stocks']['stocks'])) > 0;
      $price = (float)($it['price'] ?? ($it['marketing_price'] ?? 0));
      $out[(string)$it['offer_id']] = ['url' => $sku ? 'https://www.ozon.ru/product/' . $sku . '/' : '', 'price' => $price > 0 ? (int)round($price) : null, 'stock' => $stock];
    }
  }
  return $out;
}

function mp_wb_cards($content, $h) {
  $cursor = ['limit' => 100];
  for ($page = 0; $page < 200; $page++) {
    $r = mp_http('POST', $content . '/content/v2/get/cards/list', $h, ['settings' => ['cursor' => $cursor, 'filter' => ['withPhoto' => -1]]]);
    yield from ($r['cards'] ?? []);
    $cur = $r['cursor'] ?? [];
    if (count($r['cards'] ?? []) < 100 || empty($cur['nmID'])) break;
    $cursor = ['limit' => 100, 'updatedAt' => $cur['updatedAt'] ?? null, 'nmID' => $cur['nmID']];
  }
}

/** Wildberries: карточки, цены со скидкой и остатки → [артикул => ['url', 'price', 'stock']] */
function mp_wb_fetch($token) {
  $content = rtrim(cfg('wb_content_api') ?: 'https://content-api.wildberries.ru', '/');
  $prices = rtrim(cfg('wb_prices_api') ?: 'https://discounts-prices-api.wildberries.ru', '/');
  $stats = rtrim(cfg('wb_stats_api') ?: 'https://statistics-api.wildberries.ru', '/');
  $h = ['Authorization: ' . $token];
  $out = []; $byNm = [];
    foreach (mp_wb_cards($content, $h) as $c) {
      if (empty($c['vendorCode']) || empty($c['nmID'])) continue;
      $out[(string)$c['vendorCode']] = ['url' => 'https://www.wildberries.ru/catalog/' . (int)$c['nmID'] . '/detail.aspx', 'price' => null, 'stock' => null];
      $byNm[(int)$c['nmID']] = (string)$c['vendorCode'];
    }
  // цены: берём цену со скидкой первого размера
  try {
    for ($off = 0; $off < 50000; $off += 1000) {
      $r = mp_http('GET', $prices . '/api/v2/list/goods/filter?limit=1000&offset=' . $off, $h);
      $list = $r['data']['listGoods'] ?? [];
      foreach ($list as $g) {
        $vc = $byNm[(int)($g['nmID'] ?? 0)] ?? ($g['vendorCode'] ?? null);
        $sz = $g['sizes'][0] ?? [];
        $p = (float)($sz['discountedPrice'] ?? ($sz['price'] ?? 0));
        if ($vc && isset($out[$vc]) && $p > 0) $out[$vc]['price'] = (int)round($p);
      }
      if (count($list) < 1000) break;
    }
  } catch (Throwable $e) { $out['__warn'][] = 'Цены WB не получены: ' . $e->getMessage(); }
  // остатки на складах WB
  try {
    $r = mp_http('GET', $stats . '/api/v1/supplier/stocks?dateFrom=2019-06-20', $h);
    $qty = [];
    foreach ($r as $s) if (is_array($s) && isset($s['supplierArticle'])) $qty[(string)$s['supplierArticle']] = ($qty[(string)$s['supplierArticle']] ?? 0) + (int)($s['quantity'] ?? 0);
    foreach ($qty as $vc => $n) if (isset($out[$vc])) $out[$vc]['stock'] = $n > 0;
  } catch (Throwable $e) { $out['__warn'][] = 'Остатки WB не получены: ' . $e->getMessage(); }
  return $out;
}

/**
 * Синхронизация. $dry — только посчитать, что поменяется. Возвращает отчёт для админки.
 * Настройки: links — empty (только пустые ссылки) | all (обновлять все); price — '' | ozon | wb | min; stock — 1 (ставить «В наличии»/«Под заказ»).
 */
function mp_sync($dry = false, $who = 'Маркетплейсы') {
  @set_time_limit(300);
  $cfg = mp_api_settings();
  $rep = ['at' => now(), 'dry' => $dry, 'ozon' => null, 'wb' => null, 'errors' => [], 'changed' => [], 'missing' => [], 'matched' => 0];
  $src = [];
  if ($cfg['ozon_client_id'] && $cfg['ozon_api_key']) {
    try { $src['ozon'] = mp_ozon_fetch($cfg['ozon_client_id'], $cfg['ozon_api_key']); $rep['ozon'] = count($src['ozon']); }
    catch (Throwable $e) { $rep['errors'][] = 'Ozon: ' . $e->getMessage(); }
  }
  if ($cfg['wb_token']) {
    try { $src['wb'] = mp_wb_fetch($cfg['wb_token']); foreach ($src['wb']['__warn'] ?? [] as $w) $rep['errors'][] = $w; unset($src['wb']['__warn']); $rep['wb'] = count($src['wb']); }
    catch (Throwable $e) { $rep['errors'][] = 'Wildberries: ' . $e->getMessage(); }
  }
  if (!$src) { if (!$rep['errors']) $rep['errors'][] = 'Не заданы ключи API — заполните их выше.'; return $rep; }

  // артикулы сайта: сравниваем без пробелов, дефисов и регистра
  $site = [];
  foreach (q_all('SELECT id, sku, name, wb_url, ozon_url, price_from, stock FROM products') as $p) $site[norm_code($p['sku'])] = $p;
  $seen = [];
  foreach ($src as $mp => $list) foreach ($list as $offer => $info) {
    $k = norm_code($offer);
    if (!isset($site[$k])) { $rep['missing'][$mp][] = $offer; continue; }
    $seen[$k][$mp] = $info;
  }
  foreach ($seen as $k => $byMp) {
    $p = $site[$k]; $rep['matched']++;
    $upd = [];
    foreach (['wb' => 'wb_url', 'ozon' => 'ozon_url'] as $mp => $col) {
      $u = $byMp[$mp]['url'] ?? '';
      if ($u && $u !== $p[$col] && ($cfg['links'] === 'all' || (string)$p[$col] === '')) $upd[$col] = $u;
    }
    if ($cfg['price'] && !setting_raw('manual_price.'.$p['id'])) {
      $cand = array_filter([$byMp['ozon']['price'] ?? null, $byMp['wb']['price'] ?? null]);
      $price = $cfg['price'] === 'min' ? ($cand ? min($cand) : null) : ($byMp[$cfg['price']]['price'] ?? null);
      if ($price && (int)$price !== (int)$p['price_from']) $upd['price_from'] = (int)$price;
    }
    if ($cfg['stock'] === '1') {
      $flags = array_filter([$byMp['ozon']['stock'] ?? null, $byMp['wb']['stock'] ?? null], fn($x) => $x !== null);
      if ($flags) { $st = in_array(true, $flags, true) ? 'in' : 'order'; if ($st !== $p['stock']) $upd['stock'] = $st; }
    }
    if (!$upd) continue;
    $rep['changed'][] = ['id' => (int)$p['id'], 'sku' => $p['sku'], 'name' => $p['name'], 'fields' => $upd];
    if ($dry) continue;
    q_upd('products', $upd + ['updated_at' => now()], (int)$p['id']);
    // ссылки — и в общую таблицу площадок (по ней строятся кнопки)
    if (isset($upd['wb_url']) || isset($upd['ozon_url'])) {
      $one = [(int)$p['id'] => ['id' => (int)$p['id']]]; product_links_load($one); $links = $one[(int)$p['id']]['links'];
      if (isset($upd['wb_url'])) $links['wb'] = $upd['wb_url'];
      if (isset($upd['ozon_url'])) $links['ozon'] = $upd['ozon_url'];
      product_links_save((int)$p['id'], $links);
    }
    // черновик с прежними значениями не должен откатить подгруженное при публикации
    $dr = draft_get('product', (int)$p['id']);
    if ($dr) {
      foreach ($upd as $c => $v) $dr[$c] = $v;
      if (isset($upd['wb_url'])) $dr['links']['wb'] = $upd['wb_url'];
      if (isset($upd['ozon_url'])) $dr['links']['ozon'] = $upd['ozon_url'];
      draft_save('product', (int)$p['id'], $dr);
    }
    version_add('product', (int)$p['id'], product_snapshot((int)$p['id']), 'publish', $who . ': ' . implode(', ', array_map(fn($c) => ['wb_url' => 'ссылка WB', 'ozon_url' => 'ссылка Ozon', 'price_from' => 'стоимость', 'stock' => 'наличие'][$c] ?? $c, array_keys($upd))));
  }
  if (!$dry) { mp_refresh_prices($cfg,$rep['errors']); setting_save('mp_api_last', $rep); }
  return $rep;
}
