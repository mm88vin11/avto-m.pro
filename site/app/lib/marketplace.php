<?php
/**
 * Подгрузка с маркетплейсов по API: ссылки на карточки, цены и наличие — по артикулу продавца.
 *  Ozon — Seller API (Client-Id + Api-Key, ключ с правами на чтение товаров);
 *  Wildberries — токен с доступом к «Контенту», «Ценам и скидкам» и «Статистике».
 * Ключи хранятся в настройках (раздел «Товары → Маркетплейсы», видит только владелец).
 * WB: связь по nmID; vendorCode — изменяемый артикул продавца. Ozon — по сохранённому ID или первичной привязке.
 * Изменения пишутся сразу в опубликованный товар и в его черновик, если он есть; в историю товара — запись «Маркетплейсы».
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

require_once __DIR__ . '/mp_prices.php';

function mp_api_settings() {
  return array_replace(['create_other'=>true,'ozon_client_id' => '', 'ozon_api_key' => '', 'wb_token' => '', 'ymarket_token' => '', 'ymarket_business_id' => '', 'links' => 'empty', 'stock' => '0', 'auto' => '0'], setting_raw('mp_api') ?: []);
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
  $j = json_decode((string)$raw, true, 512, JSON_BIGINT_AS_STRING);
  if ($code === 401 || $code === 403) throw new RuntimeException('ключ не подошёл или у него нет нужных прав (ответ ' . $code . ')');
  if ($code === 429) throw new RuntimeException('слишком много запросов — маркетплейс просит подождать',429);
  if ($code >= 400 || !is_array($j)) throw new RuntimeException('ответ ' . $code . ': ' . mb_substr(trim(strip_tags((string)($j['message'] ?? $raw))), 0, 200));
  return $j;
}

function mp_ozon_offers($base, $h, ?array &$productIds = null, ?array &$payloads = null) {
  $offers = []; $last = ''; $seen = [];
  for ($page = 0; $page < 50; $page++) {
    $response = mp_http('POST', $base . '/v3/product/list', $h, ['filter' => ['visibility' => 'ALL'], 'last_id' => $last, 'limit' => 1000]);
    $result = $response['result'] ?? $response;
    $items = $result['items'] ?? null;
    if (!is_array($items)) throw new RuntimeException('Ozon не вернул список товаров.');
    foreach ($items as $item) {
      $offer = (string)($item['offer_id'] ?? '');
      if ($offer === '') throw new RuntimeException('Ozon вернул товар без артикула.');
      $offers[$offer] = $offer;
      if ($productIds !== null) $productIds[$offer] = mp_external_id($item['product_id'] ?? '');
      if ($payloads !== null) $payloads[$offer] = $item;
    }
    $total = $result['total_items'] ?? $result['total'] ?? null;
    $next = (string)($result['last_id'] ?? '');
    if ($total !== null && count($offers) >= (int)$total) return array_values($offers);
    if ($next === '' || !$items) {
      if ($total !== null && count($offers) < (int)$total) throw new RuntimeException('Ozon завершил выдачу до получения всех товаров.');
      return array_values($offers);
    }
    if (isset($seen[$next])) throw new RuntimeException('Ozon повторил курсор страницы каталога.');
    $seen[$next] = true;
    $last = $next;
  }
  throw new RuntimeException('Ozon превысил предел страниц каталога.');
}

/** Ozon: все товары продавца → [артикул => ['url', 'stock']] */
function mp_ozon_fetch($clientId, $apiKey, bool $includePayload = false, ?array &$errors = null) {
  static $cache=[];
  $cacheKey=hash('sha256',$clientId.':'.$apiKey.':'.(int)$includePayload);
  if (!$includePayload && isset($cache[$cacheKey])) return $cache[$cacheKey];
  $base = rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru', '/');
  $h = ['Client-Id: ' . $clientId, 'Api-Key: ' . $apiKey];
  $productIds = [];
  $listings = $includePayload ? [] : null;
  $offers = mp_ozon_offers($base, $h, $productIds, $listings);
  $out = [];
  foreach (array_chunk(array_values(array_unique($offers)), 1000) as $chunk) {
    try {
      $r = mp_http('POST', $base . '/v3/product/info/list', $h, ['offer_id' => $chunk]);
      $items = $r['items'] ?? $r['result']['items'] ?? null;
      if (!is_array($items)) throw new RuntimeException('Ozon не вернул сведения о товарах.');
    } catch (RuntimeException $error) {
      if (!$includePayload || $errors === null) throw $error;
      $errors[] = 'Ozon · сведения о партии из ' . count($chunk) . ' товаров: ' . $error->getMessage();
      continue; // The catalogue IDs still allow independent attributes and certificate requests.
    }
    $requested = array_fill_keys($chunk, true);
    foreach ($items as $it) {
      $offer = (string)($it['offer_id'] ?? '');
      if (!isset($requested[$offer])) continue;
      $id = mp_external_id($it['id'] ?? $it['product_id'] ?? '');
      $listedId = $productIds[$offer] ?? '';
      if ($includePayload && $listedId !== '' && $id !== '' && $id !== $listedId) continue;
      $sku = $it['sku'] ?? null;
      if (!$sku) foreach ($it['sources'] ?? [] as $src) if (!empty($src['sku'])) { $sku = $src['sku']; break; }
      if (!$sku) $sku = $it['fbo_sku'] ?? ($it['fbs_sku'] ?? null);
      $stock = null;
      if (isset($it['stocks']['has_stock'])) $stock = (bool)$it['stocks']['has_stock'];
      elseif (isset($it['stocks']['stocks'])) $stock = array_sum(array_map(fn($s) => (int)($s['present'] ?? 0) - (int)($s['reserved'] ?? 0), $it['stocks']['stocks'])) > 0;
      $out[$offer] = ['url' => $sku ? 'https://www.ozon.ru/product/' . $sku . '/' : '', 'stock' => $stock,
        'external_id' => $id !== '' ? $id : $listedId];
      if ($includePayload) {
        $out[$offer]['payload'] = $it;
        $out[$offer]['listing_payload'] = $listings[$offer] ?? [];
      }
    }
  }
  if ($includePayload) foreach ($offers as $offer) {
    $out[$offer] ??= ['url' => '', 'stock' => null, 'external_id' => $productIds[$offer] ?? '', 'listing_payload' => $listings[$offer] ?? []];
  }
  if ($includePayload) return $out;
  return $cache[$cacheKey]=$out;
}

function mp_wb_cards($content, $h) {
  $cursor = ['limit' => 100];
  for ($page = 0; $page < 200; $page++) {
    if ($page>0) usleep(700000);
    $request=['settings'=>['cursor'=>$cursor,'filter'=>['withPhoto'=>-1]]];
    foreach ([0,3,10,30] as $wait) {
      if ($wait) sleep($wait);
      try {
        $r=mp_http('POST',$content.'/content/v2/get/cards/list',$h,$request);
        break;
      } catch (RuntimeException $e) {
        if ($e->getCode()!==429 || $wait===30) throw $e;
      }
    }
    $cards=$r['cards'] ?? null;
    if (!is_array($cards)) throw new RuntimeException('Wildberries не вернул список карточек.');
    yield from $cards;
    $cur=$r['cursor'] ?? [];
    if (count($cards)<100) return;
    if (empty($cur['nmID']) || empty($cur['updatedAt'])) throw new RuntimeException('Wildberries не вернул курсор после полной страницы. Импорт неполный.');
    $next=['limit'=>100,'updatedAt'=>$cur['updatedAt'] ?? null,'nmID'=>$cur['nmID']];
    if ($cursor===$next) throw new RuntimeException('Wildberries повторил курсор страницы.');
    $cursor=$next;
  }
  throw new RuntimeException('Wildberries превысил предел страниц каталога.');
}

/** Wildberries: cards and stocks keyed by immutable nmID, never vendorCode. */
function mp_wb_fetch($token) {
  $content = rtrim(cfg('wb_content_api') ?: 'https://content-api.wildberries.ru', '/');
  $stats = rtrim(cfg('wb_stats_api') ?: 'https://statistics-api.wildberries.ru', '/');
  $h = ['Authorization: ' . $token];
  $out=[]; $ambiguous=[];
  foreach (mp_wb_cards($content,$h) as $c) {
    $id=mp_external_id($c['nmID'] ?? '');
    if ($id==='') continue;
    $offer=trim((string)($c['vendorCode'] ?? ''));
    if (isset($ambiguous[$id])) continue;
    if (isset($out[$id]) && $out[$id]['offer']!==$offer) {
      unset($out[$id]); $ambiguous[$id]=true;
      $out['__conflict'][]='Wildberries · nmID '.$id.': API вернул разные артикулы продавца. Повторите синхронизацию.';
      continue;
    }
    $out[$id]=['url'=>'https://www.wildberries.ru/catalog/'.$id.'/detail.aspx','stock'=>null,'external_id'=>$id,'offer'=>$offer];
  }
  try {
    $r=mp_http('GET',$stats.'/api/v1/supplier/stocks?dateFrom=2019-06-20',$h);
    $qty=[];
    foreach ($r as $row) {
      if (!is_array($row)) continue;
      $id=mp_external_id($row['nmId'] ?? $row['nmID'] ?? '');
      if ($id==='' || !isset($out[$id]) || !isset($row['quantity']) || !is_numeric($row['quantity'])) continue;
      $qty[$id]=($qty[$id] ?? 0)+max(0,(int)$row['quantity']);
    }
    foreach($qty as $id=>$n) $out[$id]['stock']=$n>0;
  } catch(Throwable $e) { $out['__warn'][]='Остатки WB не получены: '.$e->getMessage(); }
  return $out;
}

/**
 * Синхронизация. $dry — только посчитать, что поменяется. Возвращает отчёт для админки.
 * Настройки: links — empty (только пустые ссылки) | all (обновлять все); stock — 1 (ставить «В наличии»/«Под заказ»).
 */
function mp_sync($dry = false, $who = 'Маркетплейсы') {
  @set_time_limit(300);
  $cfg = mp_api_settings();
  $rep = ['at' => now(), 'dry' => $dry, 'ozon' => null, 'wb' => null, 'errors' => [], 'conflicts'=>[], 'changed' => [], 'wb_renamed'=>[], 'missing' => [], 'matched' => 0];
  $src = [];
  if ($cfg['ozon_client_id'] && $cfg['ozon_api_key']) {
    try { $src['ozon'] = mp_ozon_fetch($cfg['ozon_client_id'], $cfg['ozon_api_key']); $rep['ozon'] = count($src['ozon']); }
    catch (Throwable $e) { $rep['errors'][] = 'Ozon: ' . $e->getMessage(); }
  }
  if ($cfg['wb_token']) {
    try { $src['wb'] = mp_wb_fetch($cfg['wb_token']); foreach ($src['wb']['__warn'] ?? [] as $w) $rep['errors'][] = $w; unset($src['wb']['__warn']); $rep['conflicts'] = $src['wb']['__conflict'] ?? []; unset($src['wb']['__conflict']); $rep['wb'] = count($src['wb']); }
    catch (Throwable $e) { $rep['errors'][] = 'Wildberries: ' . $e->getMessage(); }
  }
  if (!$src) { if (!$rep['errors']) $rep['errors'][] = 'Не заданы ключи API — заполните их выше.'; return $rep; }

  $seen = [];
  foreach ($src as $code => $list) foreach ($list as $offer => $info) {
    $offer=(string)($info['offer'] ?? $offer);
    try {
      $match = mp_resolve_product($code,$info['external_id'],(string)$offer,$info['url']);
      if (!$match['id'] || $match['deleted']) { $rep['missing'][$code][] = $code==='wb' ? 'nmID '.$info['external_id'].' · '.$offer : $offer; continue; }
      $id = $match['id'];
      if (isset($seen[$id][$code])) {
        $seen[$id][$code] = false;
        throw new DomainException('Несколько предложений этой площадки указывают на одну карточку.');
      }
      $seen[$id][$code] = $info + ['offer'=>(string)$offer];
    } catch (DomainException $e) {
      $rep['conflicts'][] = $code.' · '.$offer.': '.$e->getMessage();
    }
  }
  foreach ($seen as $id => $byMp) {
    $byMp = array_filter($byMp);
    if (!$byMp) continue;
    $p = q_one('SELECT id,sku,name,stock FROM products WHERE id=?',[$id]);
    if (!$p) continue;
    $rep['matched']++;
    $upd = []; $renamed=[];
    try {
      if (!$dry) db()->beginTransaction();
      foreach ($byMp as $code => $info) {
        $match = mp_resolve_product($code,$info['external_id'],$info['offer'],$info['url']);
        if ($match['id'] !== $id || $match['deleted']) throw new DomainException('Привязка изменилась. Повторите синхронизацию.');
        $old = mp_product_link($id,$code);
        $url = $info['url'];
        if ($url !== '' && mp_link_key($code,$url) !== mp_link_key($code,$old) && ($old === '' || $cfg['links'] === 'all')) {
          if ($reason = mp_link_conflict($id,$code,$url)) throw new DomainException($reason);
          $upd[$code.'_url'] = $url;
          if (!$dry) mp_link_set($id,$code,$url);
        }
        if ($code==='wb') {
          $oldOffer=(string)q_val('SELECT offer_code FROM mp_product_ids WHERE market=? AND external_id=?',['wb',$info['external_id']]);
          if ($oldOffer!=='' && $info['offer']!=='' && $oldOffer!==$info['offer']) $renamed=['id'=>$id,'nmID'=>$info['external_id'],'from'=>$oldOffer,'to'=>$info['offer']];
        }
        if (!$dry) mp_identity_save($id,$code,$info['external_id'],$info['offer'],$url);
      }
      if ($cfg['stock'] === '1') {
        $flags = array_filter(array_column($byMp,'stock'), fn($x) => $x !== null);
        if ($flags) {
          $stock = in_array(true,$flags,true) ? 'in' : 'order';
          if ($stock !== $p['stock']) $upd['stock'] = $stock;
        }
      }
      if ($upd && !$dry) {
        q_upd('products', $upd + ['updated_at'=>now()], $id);
        if ($draft = draft_get('product',$id)) {
          foreach ($upd as $field=>$value) {
            if ($field === 'stock' || ($draft[$field] ?? '') === '') $draft[$field] = $value;
            if ($field !== 'stock' && empty($draft['links'][substr($field,0,-4)])) $draft['links'][substr($field,0,-4)] = $value;
          }
          draft_save('product',$id,$draft);
        }
        version_add('product',$id,product_snapshot($id),'publish',$who);
      }
      if (!$dry) db()->commit();
      if ($renamed) $rep['wb_renamed'][]=$renamed;
      if ($upd) $rep['changed'][] = $p + ['fields'=>$upd];
    } catch (Throwable $e) {
      if (!$dry && db()->inTransaction()) db()->rollBack();
      $group = $e instanceof DomainException ? 'conflicts' : 'errors';
      $rep[$group][] = $p['sku'].': '.$e->getMessage();
    }
  }
  if (!$dry) { mp_refresh_prices($cfg,$rep['errors']); setting_save('mp_api_last', $rep); if (function_exists('avito_touch')) avito_touch(); }
  return $rep;
}
