<?php
/**
 * Подгрузка с маркетплейсов по API: ссылки на карточки, цены и наличие — по артикулу продавца.
 *  Ozon — Seller API (Client-Id + Api-Key, ключ с правами на чтение товаров);
 *  Wildberries — токен с доступом к «Контенту», «Ценам и скидкам», «Аналитике» и «Статистике».
 * Ключи хранятся в настройках (раздел «Товары → Маркетплейсы», видит только владелец).
 * WB: связь по nmID; vendorCode — изменяемый артикул продавца. Ozon — по сохранённому ID или первичной привязке.
 * Изменения пишутся сразу в опубликованный товар и в его черновик, если он есть; в историю товара — запись «Маркетплейсы».
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__ . '/api_access.php';

require_once __DIR__ . '/mp_prices.php';

// A saved token can only be opened in the original shop and marketplace.
// During the upgrade legacy plaintext values remain readable until the owner saves the form.
const MP_SECRET_FIELDS = ['wb_token','ozon_api_key','ymarket_token'];

function mp_secret_key(bool $create=false): string {
  $salt=secret_salt($create);
  if (strlen($salt)<24) throw new RuntimeException('Не удалось прочитать файл соли в хранилище сайта.');
  return hash_hkdf('sha256',$salt,32,'avtom/marketplace/v1');
}

function mp_api_for_shop(int $id): array {
  $settings=setting_global($id ? "shop.$id.mp_api" : 'mp_api') ?: [];
  foreach (MP_SECRET_FIELDS as $field) {
    $value=$settings[$field]??'';
    if (!str_starts_with($value,'mp1:')) continue;
    $bytes=base64_decode(substr($value,4),true);
    if ($bytes===false || strlen($bytes)<29 || !function_exists('openssl_decrypt')) {
      throw new RuntimeException('Не удалось прочитать защищённый ключ маркетплейса.');
    }
    $plain=openssl_decrypt(substr($bytes,28),'aes-256-gcm',mp_secret_key(),OPENSSL_RAW_DATA,
      substr($bytes,0,12),substr($bytes,12,16),$id.'|'.$field);
    if ($plain===false) throw new RuntimeException('Не удалось открыть ключ. Проверьте файл соли из хранилища сайта.');
    $settings[$field]=$plain;
  }
  return $settings;
}
/**
 * A sid in a WB JWT is a hint for detecting the wrong account on rotation.
 * It never authenticates the caller or grants access. Opaque tokens continue
 * to be checked by the vendor APIs and the external product identity checks.
 */
function mp_wb_seller_hint(string $token): string {
  $parts=explode('.',$token);
  if (count($parts)!==3 || strlen($parts[1])>16384) return '';
  $bytes=base64_decode(strtr($parts[1],'-_','+/'),true);
  $value=$bytes!==false ? json_decode($bytes,true,16) : null;
  $sid=$value['sid']??null;
  if (!is_string($sid) || !preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$sid)) return '';
  return hash('sha256',strtolower($sid));
}

/** Retain only an account fingerprint on disconnect while products are linked. */
function mp_keep_account_bindings(array $cfg,array &$new): void {
  foreach (['wb'=>'Wildberries','ozon'=>'Ozon'] as $market=>$label) {
    $field=$market==='wb'?'wb_token':'ozon_client_id';
    $digest=static fn($value)=>$market==='wb' ? mp_wb_seller_hint((string)$value) : ($value!=='' ? hash('sha256',(string)$value) : '');
    $old=$digest($cfg[$field]??'') ?: ($cfg['_owner'][$market]??'');
    $candidate=$digest($new[$field]??'');
    $bound=(bool)q_val('SELECT 1 FROM mp_product_ids WHERE market=? AND shop_id=? AND retired=0 AND product_id IS NOT NULL LIMIT 1',[$market,shop_id('mp')]);
    if ($old!=='' && $candidate!=='' && $candidate!==$old && ($bound || !empty($cfg[$field]))) {
      throw new RuntimeException('Для другого кабинета '.$label.' добавьте отдельный магазин. Сохранённые привязки принадлежат прежнему продавцу.');
    }
    if ($bound && $old!=='') $new['_owner'][$market]=$old;
    else unset($new['_owner'][$market]);
    if ($candidate==='' || $market!=='wb' || ($new[$field]??'')===($cfg[$field]??'')) continue;
    foreach (shop_list('mp') as $shop=>$_) {
      if ($shop===shop_id('mp')) continue;
      $other=mp_api_for_shop($shop);
      if ($candidate===mp_wb_seller_hint((string)($other[$field]??'')) || $candidate===($other['_owner'][$market]??''))
        throw new RuntimeException('Кабинет Wildberries уже связан с другим магазином. Обновите токен в его профиле.');
    }
  }
}

function mp_api_encrypted(array $settings,int $shop): array {
  foreach (MP_SECRET_FIELDS as $field) {
    if (($settings[$field]??'')==='') continue;
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('Для хранения ключей нужен OpenSSL.');
    $iv=random_bytes(12); $tag='';
    $cipher=openssl_encrypt($settings[$field],'aes-256-gcm',mp_secret_key(true),OPENSSL_RAW_DATA,$iv,$tag,$shop.'|'.$field);
    if ($cipher===false) throw new RuntimeException('Не удалось сохранить защищённый ключ.');
    $settings[$field]='mp1:'.base64_encode($iv.$tag.$cipher);
  }
  return $settings;
}

function mp_api_save(array $settings): void {
  setting_save('mp_api',mp_api_encrypted($settings,shop_id('mp')));
}

function mp_api_settings() {
  return array_replace(['create_other'=>true,'ozon_client_id' => '', 'ozon_api_key' => '', 'wb_token' => '', 'ymarket_token' => '', 'ymarket_business_id' => '', 'links' => 'empty', 'stock' => '0', 'auto' => '0'], mp_api_for_shop(shop_id('mp')));
}

/** Запрос к API. Возвращает массив из JSON или бросает исключение с понятным текстом */
function mp_http($method, $url, array $headers, $body = null, $timeout = 40) {
  if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
  foreach ($headers as $header) if (preg_match('/[\r\n]/', $header)) throw new RuntimeException('Недопустимый перенос строки в заголовке API.');
  $hdr = array_merge(['Accept: application/json'], $headers);
  if ($body !== null) { $hdr[] = 'Content-Type: application/json'; $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); }
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
      api_record_connection($ch,$url,$code,false);
      throw new RuntimeException('нет связи с API (cURL '.curl_errno($ch).')');
    }
  } else {
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $hdr), 'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location'=>0]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) throw new RuntimeException('нет связи');
    $code = 0;
    foreach ($http_response_header ?? [] as $line) if (preg_match('~^HTTP/\S+\s+(\d{3})\b~i',$line,$m)) $code=(int)$m[1];
  }
  $j = json_decode((string)$raw, true, 512, JSON_BIGINT_AS_STRING);
  $denied=api_explicit_ip_denial($code,$j);
  api_record_connection($ch??null,$url,$code,$denied);
  if ($denied) throw new RuntimeException('площадка сообщила об ограничении IP (ответ '.$code.')',$code);
  if ($code===401) throw new RuntimeException('не удалось подтвердить ключ (ответ 401)',401);
  if ($code===403) throw new RuntimeException('доступ к методу запрещён (ответ 403)',403);
  if (in_array($code,[420,429],true)) throw new RuntimeException('слишком много запросов (ответ '.$code.') — маркетплейс просит подождать',$code);
  if ($code < 200 || $code >= 300 || !is_array($j) || ($j['error'] ?? false) === true || ($j['status'] ?? '') === 'ERROR') {
    // Never put an echoed request or an HTML error page in the admin report.
    $local = in_array(parse_url($url,PHP_URL_HOST), ['127.0.0.1','localhost','[::1]'],true);
    $message = $local && is_string($j['message'] ?? null) ? $j['message'] : '';
    throw new RuntimeException('ответ ' . $code . ($message!=='' ? ': ' . mb_substr(trim(strip_tags($message)), 0, 200) : ''), $code);
  }
  return $j;
}

/** Include only a fixed operation name, never a request, response or account identifier. */
function mp_ozon_read(string $base,string $path,array $headers,array $body): array {
  try { return mp_http('POST',$base.$path,$headers,$body); }
  catch (RuntimeException $error) {
    throw new RuntimeException('POST '.$path.' · '.$error->getMessage(),$error->getCode(),$error);
  }
}

/** Один список для проверки ролей, формы подключения и диагностического отчёта. */
function mp_ozon_read_methods(): array {
  return [
    '/v3/product/list' => 'Список товаров',
    '/v3/product/info/list' => 'Карточки товаров',
    '/v4/product/info/attributes' => 'Характеристики товаров',
    '/v1/description-category/attribute' => 'Справочник характеристик по категории',
    '/v1/product/marking/info/list' => 'Коды и маркировка по SKU',
    '/v1/product/certificate/list' => 'Список сертификатов',
    '/v2/product/certificate/products/list' => 'Привязка сертификатов к товарам',
    '/v5/product/info/prices' => 'Цены',
    '/v4/product/info/stocks' => 'Остатки',
  ];
}

/** POST /v1/roles returns an explicit list of API methods. Non-enumerated paths need a live read check. */
function mp_ozon_read_access(array $settings): array {
  if (empty($settings['ozon_client_id']) || empty($settings['ozon_api_key'])) throw new DomainException('Сначала сохраните Client ID и ключ Ozon.');
  $base=rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru','/');
  $response=mp_http('POST',$base.'/v1/roles',['Client-Id: '.$settings['ozon_client_id'],'Api-Key: '.$settings['ozon_api_key']],null,12);
  if (!is_array($response['roles']??null)) throw new RuntimeException('Ozon не вернул список ролей.');
  $offered=[];
  foreach ($response['roles'] as $role) {
    if (!is_array($role['methods']??null)) continue;
    foreach ($role['methods'] as $method) if (is_string($method)) $offered[rtrim(trim($method),'/')]=true;
  }
  $access=[];
  foreach (mp_ozon_read_methods() as $method=>$_) $access[$method]=isset($offered[$method]);
  $expires=is_string($response['expires_at']??null)?strtotime($response['expires_at']):false;
  return ['listed'=>$access,'expires_at'=>$expires?date('c',$expires):null,'expired'=>$expires && $expires<=time()];
}

/** Ozon uses different flags in /product/list and /product/info/list. */
function mp_ozon_archived(array $item): bool {
  foreach (['archived','is_archived','is_autoarchived'] as $flag) {
    if (!array_key_exists($flag,$item)) continue;
    if (!is_bool($item[$flag])) throw new RuntimeException('Ozon вернул неизвестный статус архива товара.');
    if ($item[$flag]) return true;
  }
  return false;
}

function mp_ozon_offers($base, $h, ?array &$productIds = null, ?array &$payloads = null, ?array &$archived = null) {
  $offers = []; $last = ''; $seen = []; $ids = []; $received = $archived = [];
  for ($page = 0; $page < 50; $page++) {
    $response = mp_ozon_read($base,'/v3/product/list', $h, ['filter' => ['visibility' => 'ALL'], 'last_id' => $last, 'limit' => 1000]);
    $result = $response['result'] ?? $response;
    $items = $result['items'] ?? null;
    if (!is_array($items)) throw new RuntimeException('Ozon не вернул список товаров.');
    foreach ($items as $item) {
      $offer = (string)($item['offer_id'] ?? '');
      $id = mp_external_id($item['product_id'] ?? '');
      $hidden = mp_ozon_archived($item);
      // ALL totals include archived products. Their seller codes can be reused.
      $key = $id !== '' ? $id : 'offer:'.$offer;
      if (isset($received[$key]) && $received[$key] !== [$offer,$hidden]) {
        throw new RuntimeException('Артикул или статус архива Ozon изменился между страницами каталога.');
      }
      $received[$key] = [$offer,$hidden];
      if ($hidden) {
        if ($id === '') throw new RuntimeException('Ozon вернул архивный товар без ID.');
        $archived[$id] = true;
        continue;
      }
      if ($offer === '') throw new RuntimeException('Ozon вернул товар без артикула.');
      if (isset($offers[$offer]) && $ids[$offer] !== $id) throw new RuntimeException('Ozon вернул несколько ID для одного артикула. Повторите импорт.');
      $offers[$offer] = $offer;
      $ids[$offer] = $id;
      if ($productIds !== null) $productIds[$offer] = $id;
      if ($payloads !== null) $payloads[$offer] = $item;
    }
    $total = $result['total_items'] ?? $result['total'] ?? null;
    $next = (string)($result['last_id'] ?? '');
    if ($total !== null && count($received) >= (int)$total) return array_values($offers);
    if ($next === '' || !$items) {
      if ($total !== null && count($received) < (int)$total) throw new RuntimeException('Ozon завершил выдачу до получения всех товаров.');
      return array_values($offers);
    }
    if (isset($seen[$next])) throw new RuntimeException('Ozon повторил курсор страницы каталога.');
    $seen[$next] = true;
    $last = $next;
  }
  throw new RuntimeException('Ozon превысил предел страниц каталога.');
}

/** Ozon: все товары продавца → [артикул => ['url', 'stock']] */
function mp_ozon_fetch($clientId, $apiKey, bool $includePayload = false, ?array &$errors = null, ?array &$archived = null) {
  static $cache=[], $denied=[];
  $base = rtrim(cfg('ozon_api') ?: 'https://api-seller.ozon.ru', '/');
  $cacheKey=hash('sha256',$base.':'.$clientId.':'.$apiKey);
  if ($includePayload) unset($cache[$cacheKey],$denied[$cacheKey]);
  elseif (isset($denied[$cacheKey])) throw new RuntimeException(...$denied[$cacheKey]);
  elseif (isset($cache[$cacheKey])) {
    [$items,$archived]=$cache[$cacheKey];
    return $items;
  }
  $errorsBefore = count($errors ?? []);
  $h = ['Client-Id: ' . $clientId, 'Api-Key: ' . $apiKey];
  $productIds = [];
  $listings = $includePayload ? [] : null;
  try { $offers = mp_ozon_offers($base, $h, $productIds, $listings, $archived); }
  catch (RuntimeException $error) {
    if (in_array($error->getCode(),[401,403,429],true)) $denied[$cacheKey]=[$error->getMessage(),$error->getCode()];
    throw $error;
  }
  $out = $ambiguous = $hidden = [];
  foreach (array_chunk(array_values(array_unique($offers)), 1000) as $chunk) {
    try {
      $r = mp_ozon_read($base,'/v3/product/info/list',$h,['offer_id'=>$chunk]);
      $items = $r['items'] ?? $r['result']['items'] ?? null;
      if (!is_array($items)) throw new RuntimeException('Ozon не вернул сведения о товарах.');
    } catch (RuntimeException $error) {
      $stop = in_array($error->getCode(),[401,403,429],true);
      if ($stop) $denied[$cacheKey]=[$error->getMessage(),$error->getCode()];
      if (!$includePayload || $errors === null) throw $error;
      $errors[] = 'Ozon · сведения о партии из ' . count($chunk) . ' товаров: ' . $error->getMessage();
      if ($stop) break;
      continue; // The catalogue IDs still allow independent attributes and certificate requests.
    }
    $requested = array_fill_keys($chunk, true);
    foreach ($items as $it) {
      $offer = (string)($it['offer_id'] ?? '');
      if (!isset($requested[$offer]) || isset($ambiguous[$offer])) continue;
      $id = mp_external_id($it['id'] ?? $it['product_id'] ?? '');
      $listedId = $productIds[$offer] ?? '';
      if (mp_ozon_archived($it)) {
        $archivedId = $id !== '' ? $id : $listedId;
        if ($archivedId === '') throw new RuntimeException('Ozon вернул архивный товар без ID.');
        if ($listedId !== '' && $listedId !== $archivedId && isset($archived[$archivedId])) continue;
        if ($listedId === '' || $listedId === $archivedId) {
          $archived[$archivedId] = $hidden[$offer] = true;
          unset($out[$offer]);
          continue;
        }
      }
      if (isset($hidden[$offer])) continue;
      if (($listedId !== '' && $id !== '' && $id !== $listedId) || isset($out[$offer])) {
        $message = 'Ozon · ' . $offer . ': ID изменился между запросами. Перепроверьте карточку.';
        if (!$includePayload || $errors === null) throw new RuntimeException($message);
        $errors[] = $message;
        unset($out[$offer]);
        $ambiguous[$offer]=true;
        continue;
      }
      $sku = $it['sku'] ?? null;
      if (!$sku) foreach ($it['sources'] ?? [] as $src) if (!empty($src['sku'])) { $sku = $src['sku']; break; }
      if (!$sku) $sku = $it['fbo_sku'] ?? ($it['fbs_sku'] ?? null);
      $sku = mp_external_id($sku);
      $stock = mp_ozon_stock_flag($it['stocks'] ?? null);
      $out[$offer] = ['url' => $sku ? 'https://www.ozon.ru/product/' . $sku . '/' : '', 'stock' => $stock,
        'external_id' => $id !== '' ? $id : $listedId];
      if ($includePayload) {
        $out[$offer]['payload'] = $it;
        $out[$offer]['listing_payload'] = $listings[$offer] ?? [];
      }
    }
  }
  if ($includePayload) {
    if (count($out)+count($hidden) === count($offers) && $errorsBefore === count($errors ?? [])) {
      $cache[$cacheKey] = [array_map(static function ($entry) {
        unset($entry['payload'],$entry['listing_payload']);
        return $entry;
      }, $out),$archived];
    }
    foreach ($offers as $offer) {
      if (isset($ambiguous[$offer]) || isset($hidden[$offer])) continue;
      $out[$offer] ??= ['url' => '', 'stock' => null, 'external_id' => $productIds[$offer] ?? '', 'listing_payload' => $listings[$offer] ?? []];
    }
    return $out;
  }
  $cache[$cacheKey]=[$out,$archived];
  return $out;
}

function mp_wb_cards($content, $h, array $resume = [], ?array &$latest = null) {
  $cursor = ['limit' => 100] + array_intersect_key($resume, ['updatedAt'=>1,'nmID'=>1]);
  $latest = null;
  $seen = [];
  if ($resume) {
    if (empty($cursor['updatedAt']) || mp_external_id($cursor['nmID'] ?? '') === '') throw new RuntimeException('Неверный курсор Wildberries.');
    $seen[$cursor['updatedAt'].':'.$cursor['nmID']] = true;
  }
  for ($page = 0; $page < 200; $page++) {
    if ($page>0) usleep(750000);
    $request=['settings'=>['sort'=>['ascending'=>true],'cursor'=>$cursor,'filter'=>['withPhoto'=>-1,'allowedCategoriesOnly'=>false]]];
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
    $cur=$r['cursor'] ?? [];
    if (isset($cur['total']) && (int)$cur['total'] !== count($cards)) throw new RuntimeException('Wildberries вернул неполную страницу карточек.');
    if (!$cards) return;
    $next = null;
    if (mp_external_id($cur['nmID'] ?? '') !== '' && !empty($cur['updatedAt'])) {
      $key = $cur['updatedAt'].':'.$cur['nmID'];
      if (isset($seen[$key])) throw new RuntimeException('Wildberries повторил курсор страницы.');
      $seen[$key] = true;
      $next = ['updatedAt'=>$cur['updatedAt'],'nmID'=>$cur['nmID']];
    } elseif ($resume || $page || count($cards)>=100) {
      throw new RuntimeException('Wildberries не вернул курсор. Импорт неполный.');
    }
    // Marketplace pages restart their numeric keys at zero. Give callers a single sequence.
    foreach ($cards as $card) yield $card;
    $latest = $next;
    // A short page is terminal only when WB supplied total. Some proxies split a response.
    if (count($cards)<100 && (isset($cur['total']) || !$latest)) return;
    $cursor = ['limit'=>100] + $latest;
  }
  throw new RuntimeException('Wildberries превысил предел страниц каталога.');
}

/** Wildberries: cards and stocks keyed by immutable nmID, never vendorCode. */
function mp_wb_fetch($token,bool $withStock=true) {
  $content = rtrim(cfg('wb_content_api') ?: 'https://content-api.wildberries.ru', '/');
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
    $out[$id]=['url'=>'https://www.wildberries.ru/catalog/'.$id.'/detail.aspx','stock'=>null,'external_id'=>$id,'offer'=>$offer,'updatedAt'=>$c['updatedAt']??null];
  }
  if ($withStock && $out) {
    $errors=[];
    foreach (mp_wb_stock_flags($token,$errors) as $id=>$available) {
      if (isset($out[$id])) $out[$id]['stock']=$available;
    }
    if ($errors) $out['__warn']=$errors;
  }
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
    try { $src['wb'] = mp_wb_fetch($cfg['wb_token'],$cfg['stock']==='1'); foreach ($src['wb']['__warn'] ?? [] as $w) $rep['errors'][] = $w; unset($src['wb']['__warn']); $rep['conflicts'] = $src['wb']['__conflict'] ?? []; unset($src['wb']['__conflict']); $rep['wb'] = count($src['wb']); }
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
  $bound=[];
  if ($cfg['stock']==='1') {
    // This legacy action only fetches WB and Ozon. A linked Market offer may still have stock.
    foreach (q("SELECT product_id,market FROM mp_product_ids WHERE retired=0 AND product_id IS NOT NULL AND market IN ('wb','ozon','ymarket')") as $link) {
      $bound[$link['product_id']][$link['market']]=null;
    }
  }
  $identityChanged=false;
  foreach ($seen as $id => $byMp) {
    $byMp = array_filter($byMp);
    if (!$byMp) continue;
    $p = q_one('SELECT id,sku,name,stock FROM products WHERE id=?',[$id]);
    if (!$p) continue;
    $rep['matched']++;
    $upd = []; $renamed=[]; $linked=false;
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
          $previous=q_one("SELECT i.offer_code,json_extract(a.payload,'$.updatedAt') AS updated
            FROM mp_product_ids i LEFT JOIN mp_product_payloads a ON a.product_id=i.product_id
              AND a.market=i.market AND a.external_id=i.external_id AND a.section='card'
            WHERE i.market='wb' AND i.external_id=?",[$info['external_id']]);
          $lastAt=$previous['updated']??null;
          if (!$lastAt && $previous && !empty($info['updatedAt'])) {
            $stamp=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',['mp_import_stamp.'.$id]),true);
            $lastAt=$stamp['wb_last_at'][$info['external_id']]??null;
          }
          if (mp_wb_outdated($info['updatedAt']??null,$lastAt))
            throw new DomainException('Устаревший ответ WB. Привязка сохранена без изменений.');
          $oldOffer=(string)($previous['offer_code']??'');
          if ($oldOffer!=='' && $info['offer']!=='' && $oldOffer!==$info['offer']) {
            $renamed=['id'=>$id,'nmID'=>$info['external_id'],'from'=>$oldOffer,'to'=>$info['offer']];
            // Link sync can run before any card payload has been archived.
            if (!$dry && $oldOffer===q_val('SELECT sku FROM products WHERE id=?',[$id])) {
              $stamp=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',['mp_import_stamp.'.$id]),true) ?: [];
              $stamp['wb_sku_pending']=[shop_id('mp'),$info['external_id'],$oldOffer];
              setting_save('mp_import_stamp.'.$id,$stamp);
            }
          }
        }
        if (!$dry && mp_identity_save($id,$code,$info['external_id'],$info['offer'],$url)) $linked=true;
      }
      if ($cfg['stock'] === '1') {
        $flags=array_map(static fn($offer)=>$offer['stock'],$byMp);
        $stock=mp_stock_status($flags+($bound[$id]??[]));
        if ($stock!==null && $stock!==$p['stock']) $upd['stock']=$stock;
      }
      if ($upd && !$dry) {
        q_upd('products', $upd + ['updated_at'=>now()], $id);
        if ($draft = draft_get('product',$id)) {
          foreach ($upd as $field=>$value) {
            if (($field === 'stock' && ($draft['stock']??null)===$p['stock']) || ($draft[$field] ?? '') === '') $draft[$field] = $value;
            if ($field !== 'stock' && empty($draft['links'][substr($field,0,-4)])) $draft['links'][substr($field,0,-4)] = $value;
          }
          draft_save('product',$id,$draft);
        }
        version_add('product',$id,product_snapshot($id),'publish',$who);
      }
      if (!$dry) db()->commit();
      if ($linked) $identityChanged=true;
      if ($renamed) $rep['wb_renamed'][]=$renamed;
      if ($upd) $rep['changed'][] = $p + ['fields'=>$upd];
    } catch (Throwable $e) {
      if (!$dry && db()->inTransaction()) db()->rollBack();
      $group = $e instanceof DomainException ? 'conflicts' : 'errors';
      $rep[$group][] = $p['sku'].': '.$e->getMessage();
    }
  }
  if (!$dry) {
    mp_refresh_prices($cfg,$rep['errors'],false);
    setting_save('mp_api_last',$rep);
    if (($rep['changed'] || $identityChanged) && function_exists('avito_touch')) avito_touch();
  }
  return $rep;
}

/** Reject an outdated owner form without ever embedding access keys into HTML. */
function mp_connection_version(array $cfg): string {
  return hash_hmac('sha256',shop_id('mp').'|'.json_encode($cfg,JSON_THROW_ON_ERROR),secret_salt());
}

/** Seller ID supplied by WB. Never log the token or the seller record. */
function mp_wb_verified_seller(string $token): string {
  $base=rtrim(cfg('wb_common_api') ?: 'https://common-api.wildberries.ru','/');
  $seller=mp_http('GET',$base.'/api/v1/seller-info',['Authorization: '.$token],null,8);
  $sid=strtolower((string)($seller['sid']??''));
  if (!preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$sid))
    throw new RuntimeException('WB не подтвердил кабинет продавца.');
  return hash('sha256',$sid);
}

/** Verify seller uniqueness and save under a single SQLite writer lock. Keep network I/O outside it. */
function mp_save_shop_connection(array $before,array &$new,mixed $version): void {
  $pdo=db();
  $shop=shop_id('mp');
  $next=(string)($new['wb_token']??'');
  $prior=(string)($before['wb_token']??'');
  $proof='';
  $owner=mp_wb_seller_hint($prior) ?: ($before['_owner']['wb']??'');
  $bound=static fn()=>(bool)q_val("SELECT 1 FROM mp_product_ids WHERE market='wb' AND shop_id=? AND retired=0 AND product_id IS NOT NULL LIMIT 1",[$shop]);
  if ($next!==$prior && $bound()) {
    if ($version!==null && (!is_string($version) || !hash_equals(mp_connection_version($before),$version)))
      throw new RuntimeException('Настройки магазина изменились. Обновите страницу.');
    try {
      if ($owner==='' && $prior!=='') $owner=mp_wb_verified_seller($prior);
      if ($next!=='') $proof=mp_wb_verified_seller($next);
    } catch (RuntimeException $e) {
      // Always allow the owner to revoke a key, even if the seller API is down.
      if ($next!=='') throw new RuntimeException('Не удалось сверить продавца Wildberries. Проверьте доступ к seller-info. Для другого кабинета добавьте магазин.');
    }
  }
  $locked=false;
  try {
    $pdo->exec('BEGIN IMMEDIATE');
    $locked=true;
    $profiles=shop_list('mp');
    foreach ($profiles as $id=>$_) unset($GLOBALS['avtom_settings_cache'][$id ? "shop.$id.mp_api" : 'mp_api']);
    $current=mp_api_settings();
    if (!isset($profiles[$shop]) || $current!==$before ||
        ($version!==null && (!is_string($version) || !hash_equals(mp_connection_version($current),$version)))) {
      throw new RuntimeException('Настройки магазина изменились. Обновите страницу и повторите сохранение.');
    }
    $ozon=(string)($new['ozon_client_id']??'');
    $ym=(string)($new['ymarket_business_id']??'');
    $wb=(string)($new['wb_token']??'');
    if ($ozon!=='' && !preg_match('/^[1-9][0-9]*$/D',$ozon))
      throw new RuntimeException('Проверьте Client-Id Ozon. Нужны цифры без ведущих нулей.');
    if ($ym!=='') {
      $prefix=mp_ymarket_scope($new).':';
      $moved=$ym!==$current['ymarket_business_id'] || ($new['ymarket_token']??'')!==$current['ymarket_token'];
      if ($moved && mp_ymarket_scope_conflict($new)) throw new RuntimeException('Проверьте ID бизнеса. У товаров этого магазина другой кабинет Яндекс Маркета.');
      if (q_val("SELECT 1 FROM mp_product_ids WHERE market='ymarket' AND shop_id<>? AND retired=0
            AND product_id IS NOT NULL AND substr(external_id,1,?)=? LIMIT 1",[$shop,strlen($prefix),$prefix]))
        throw new RuntimeException('У другого магазина остались привязки этого бизнеса Яндекс Маркета. Обновите доступ в его профиле.');
    }
    foreach ($profiles as $id=>$_) {
      if ($id===$shop) continue;
      $other=mp_api_for_shop($id);
      if ($ozon!=='' && ($ozon===ltrim((string)($other['ozon_client_id']??''),'0') ||
          (hash('sha256',$ozon)===($other['_owner']['ozon']??'') &&
           q_val("SELECT 1 FROM mp_product_ids WHERE market='ozon' AND shop_id=? AND retired=0 AND product_id IS NOT NULL LIMIT 1",[$id]))))
        throw new RuntimeException('Кабинет Ozon уже связан с другим магазином. Обновите доступ в его профиле.');
      if ($ym!=='' && $ym===(string)($other['ymarket_business_id']??''))
        throw new RuntimeException('Яндекс Маркет уже подключён к другому магазину.');
      if ($wb!=='' && $wb===($other['wb_token']??''))
        throw new RuntimeException('WB уже подключён к другому магазину.');
    }
    mp_keep_account_bindings($current,$new);
    if ($wb!==$prior && $bound()) {
      if ($wb!=='' && ($proof==='' || $owner==='' || !hash_equals($owner,$proof))) {
        throw new RuntimeException('Не подтверждён прежний продавец Wildberries. Для другого кабинета добавьте магазин и сверьте привязки.');
      }
      if ($owner!=='') $new['_owner']['wb']=$owner;
    }
    mp_api_save($new);
    $pdo->exec('COMMIT');
  } catch (Throwable $e) {
    if ($locked) $pdo->exec('ROLLBACK');
    if ($e instanceof PDOException) throw new RuntimeException('Не удалось сохранить доступ. Дождитесь завершения других изменений и повторите попытку.',0,$e);
    throw $e;
  }
}
