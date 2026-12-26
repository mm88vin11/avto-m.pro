<?php
if (!defined('AVTOM')) exit;

/** Parse only vendor error fields. Never use echoed headers, request parameters or network addresses as proof. */
function api_explicit_ip_denial(int $status, mixed $json): bool {
  if (!in_array($status,[401,403],true) || !is_array($json)) return false;
  $queue=[$json];
  for ($i=0; isset($queue[$i]) && $i<24; $i++) {
    $node=$queue[$i];
    foreach (['code','title','detail','reason','message','error','error_description','errors','details'] as $field) {
      $value=$node[$field]??null;
      if (is_array($value)) {
        if (count($queue)>=24) continue;
        if (!array_is_list($value)) $queue[]=$value;
        else foreach (array_slice($value,0,8) as $entry) {
          if (count($queue)>=24) break;
          if (is_array($entry)) $queue[]=$entry;
          elseif (is_string($entry)) $queue[]=['message'=>$entry];
        }
        continue;
      }
      if (!is_string($value)) continue;
      $reason=trim(preg_replace('~[\s_\-]+~u',' ',mb_strtolower(mb_substr($value,0,512))));
      $reason=preg_replace('~\b(?:if|если)\b[^!?;\n]{0,120}?\bip\b[^!?;\n]*~u','',$reason);
      $address='ip(?: address| адрес[ау]?)?(?: клиента| отправителя)?';
      $literal='(?: [0-9a-f:.]{3,45})?';
      if (preg_match('~\b'.$address.'\b'.$literal.' (?:is |was |has been )?(?:not (?:allowed|permitted|whitelisted|in (?:the )?(?:white|allow) ?list)|denied|forbidden|blocked|restricted|запрещ[ёе]н|заблокирован|не разреш[её]н|не (?:входит |добавлен |включ[её]н )?в (?:белый |белом |разреш[её]нный )?спис(?:ок|ке)|нет в (?:белом )?списке)\b~u',$reason)
        || preg_match('~\b(?:blocked|forbidden|denied|restricted|not allowed|запрещ[её]н|ограничен) (?:for |from |by |с |по |для )?(?:this |your |данного |этого )?ip\b~u',$reason)
        || preg_match('~\b(?:доступ|запросы?) с (?:этого |данного )?'.$address.'\b'.$literal.' (?:не разреш[её]н|запрещ[её]н|заблокирован)[ыа]?\b~u',$reason)) return true;
    }
  }
  return false;
}

/** Optional CLI audit of actual requests only, without any request to an IP lookup service. */
function api_record_connection(?CurlHandle $ch, string $url, int $code, bool $ipDenied): void {
  if (PHP_SAPI!=='cli' || !isset($GLOBALS['avtom_connection_audit'])) return;
  $host=parse_url($url,PHP_URL_HOST);
  $market=match ($host) {
    'api.avito.ru'=>'avito',
    'api-seller.ozon.ru'=>'ozon',
    'api.partner.market.yandex.ru'=>'ymarket',
    'common-api.wildberries.ru','discounts-prices-api.wildberries.ru','content-api.wildberries.ru'=>'wb',
    default=>null,
  };
  if (!$market) return;
  $path=(string)parse_url($url,PHP_URL_PATH);
  $path=preg_replace(['~/businesses/[^/]+/~','~/category/[^/]+/~','~/node/[^/]+/~','~/uploads/[^/]+(?=/|$)~'],
    ['/businesses/{businessId}/','/category/{categoryId}/','/node/{slug}/','/uploads/{id}'],$path);
  if (!in_array($path,[
    '/token','/autoload/v2/profile','/autoload/v1/user-docs/node/{slug}/fields',
    '/autoload/v4/uploads','/autoload/v4/uploads/{id}','/autoload/v4/uploads/{id}/items','/core/v1/items',
    '/v1/roles','/v3/product/list','/v3/product/info/list','/v4/product/info/attributes','/v1/description-category/attribute','/v1/product/marking/info/list',
    '/v1/product/certificate/list','/v2/product/certificate/products/list','/v1/product/certificate/products/list',
    '/v2/businesses/{businessId}/offer-cards','/v2/businesses/{businessId}/offer-mappings',
    '/v2/category/{categoryId}/parameters','/v1/businesses/{businessId}/offers/documents',
    '/api/v1/seller-info','/api/v2/list/goods/filter','/content/v2/get/cards/list','/content/v2/get/cards/trash',
  ],true)) $path='other';
  $local=$ch?curl_getinfo($ch,CURLINFO_LOCAL_IP):null;
  $peer=$ch?curl_getinfo($ch,CURLINFO_PRIMARY_IP):null;
  $entry=['market'=>$market,'operation'=>$path,'status'=>$code,
    'local_ip'=>filter_var($local,FILTER_VALIDATE_IP)?:null,
    'peer_ip'=>filter_var($peer,FILTER_VALIDATE_IP)?:null,'explicit_ip_denial'=>$ipDenied];
  $key=serialize($entry);
  $rows=&$GLOBALS['avtom_connection_audit'];
  if (!isset($rows[$key])) $rows[$key]=$entry+['requests'=>0];
  $rows[$key]['requests']++;
}
