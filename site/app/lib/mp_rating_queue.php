<?php
/** One seller API page after the normal CLI queue. No customer text is persisted. */
if (PHP_SAPI !== 'cli' || !defined('AVTOM')) exit;

/** Atomic private checkpoints. mtime is the next allowed request for this source.
 * No writes to the catalogue or its cache generations between pages. */
function mp_rating_checkpoint(string $file,array $state,int $due): void {
  $temp=tempnam(dirname($file),'rating-');
  if ($temp===false) throw new RuntimeException();
  try {
    $json=json_encode($state,JSON_THROW_ON_ERROR);
    if (file_put_contents($temp,$json)!==strlen($json) || !touch($temp,$due) || !rename($temp,$file)) {
      throw new RuntimeException();
    }
  } finally {
    if (is_file($temp)) unlink($temp);
  }
}

/** A seller may answer a review while pages are being read. Count a review once
 * across lists. Keep a digest for deduplication, no review IDs except the Ozon cursor. */
function mp_rating_collect_page(string $code,array &$state,array $cfg,callable $http): bool {
  $wb=$code==='wb';
  if ($wb) {
    $take=1000;
    $skip=$state['skip']??0;
    if ($skip>199990) throw new RuntimeException();
    $feed=$state['feed']??0;
    $query=['take'=>$take,'skip'=>$skip,'order'=>'dateDesc'];
    if ($feed<2) $query+=['isAnswered'=>$feed?'true':'false','dateTo'=>$state['start']];
    $url='https://feedbacks-api.wildberries.ru/api/v1/feedbacks'.($feed===2?'/archive':'');
    $reply=$http('GET',$url.'?'.http_build_query($query),['Authorization: '.$cfg['wb_token']],null,12);
    $reviews=$reply['data']['feedbacks']??null;
    if (!empty($reply['error']) || !is_array($reviews) || !array_is_list($reviews) || count($reviews)>$take) {
      throw new RuntimeException();
    }
    $state['skip']=$skip+$take;
    if (count($reviews)<$take) { $state['feed']=++$feed; $state['skip']=0; }
    $done=$feed===3;
  } else {
    $body=['limit'=>100,'sort_dir'=>'DESC','filters'=>['status'=>'ALL','published_to'=>gmdate('Y-m-d\TH:i:s\Z',$state['start'])]];
    if (!empty($state['cursor'])) $body['last_id']=$state['cursor'];
    $reply=$http('POST','https://api-seller.ozon.ru/v2/review/list',
      ['Client-Id: '.$cfg['ozon_client_id'],'Api-Key: '.$cfg['ozon_api_key']],$body,12);
    $reviews=$reply['reviews']??null;
    if (!is_array($reviews) || !array_is_list($reviews) || count($reviews)>100 || !is_bool($reply['has_next']??null)) {
      throw new RuntimeException();
    }
    $done=!$reply['has_next'];
    if (!$done) {
      $cursor=$reply['last_id']??null;
      if (!$reviews || !is_string($cursor) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$cursor)
          || $cursor===($state['cursor']??'')) throw new RuntimeException();
      $state['cursor']=$cursor;
    }
  }
  foreach ($reviews as $row) {
    if (!$wb && ($row['is_rating_participant']??true)===false) continue;
    $id=mp_external_id($wb?($row['productDetails']['nmId']??''):($row['sku']??''));
    $stars=($wb?($row['productValuation']??null):($row['rating']??null));
    if (!$id || empty($row['id']) || !is_int($stars) || $stars<1 || $stars>5) continue;
    $key=substr(hash('sha256',(string)$row['id']),0,24);
    if (isset($state['seen'][$key])) continue;
    $state['seen'][$key]=1;
    $state['items'][$id]??=['sum'=>0,'count'=>0];
    $state['items'][$id]['sum']+=$stars;
    $state['items'][$id]['count']++;
  }
  return $done;
}

function mp_rating_access(string $code,?array $cfg): bool {
  return $code==='wb' ? !empty($cfg['wb_token']) : !empty($cfg['ozon_client_id']) && !empty($cfg['ozon_api_key']);
}

/** Called under market_job_begin. The caller's main sync result survives
 * missing subscription rights, throttling, a busy lock or a partial response. */
function mp_rating_queue_step(?callable $http=null,?int $now=null): string {
  if (defined('AVTOM_AUDIT_DB') || db()->inTransaction()) return '';
  $now??=time();
  $dir=cfg('data_dir');
  $lock=fopen($dir.'/mp-ratings.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return '';
  $caller=$GLOBALS['integration_shop']??[];
  try {
    // Global keys below already include the destination shop prefix.
    $GLOBALS['integration_shop']=[];
    $next=null;
    foreach (shop_list('mp') as $shop=>$_) {
      $prefix=$shop?"shop.$shop.":'';
      if (setting_global($prefix.'mp_content_auto')===false || setting_global($prefix.'mp_content_requested')) continue;
      $access=setting_global($prefix.'mp_api');
      foreach (['wb','ozon'] as $code) {
        if (!mp_rating_access($code,$access)) continue;
        $file="$dir/ratings-$shop-$code.json";
        clearstatcache(true,$file);
        $due=is_file($file)?filemtime($file):0;
        if ($due>$now || ($next && $due>=$next[0])) continue;
        if (!q_val('SELECT 1 FROM mp_product_ids WHERE market=? AND shop_id=? AND retired=0 AND product_id IS NOT NULL LIMIT 1',[$code,$shop])) continue;
        $next=[$due,$file,$shop,$code,$prefix];
      }
    }
    if (!$next) return '';
    [$due,$file,$shop,$code,$prefix]=$next;
    $tag="ratings $code #$shop ";
    $key=$prefix.'mp_api';
    unset($GLOBALS['avtom_settings_cache'][$key]);
    $scope=hash('sha256',(string)q_val('SELECT value FROM settings WHERE key=?',[$key]));
    $state=$due?json_decode((string)file_get_contents($file),true):null;
    if (($state['scope']??'')!==$scope || ($state['start']??0)<=$now-14*86400) {
      $state=['scope'=>$scope,'start'=>$now,'items'=>[],'seen'=>[]];
    }
    // Reserve the interval before opening a socket, even if cron gets killed.
    mp_rating_checkpoint($file,$state,$now+900);
    try {
      $cfg=mp_api_for_shop($shop);
      if (!mp_rating_access($code,$cfg)) {
        return $tag.'disabled';
      }
      $done=mp_rating_collect_page($code,$state,$cfg,$http ?? "mp_http");
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
      if (!$done) {
        mp_rating_checkpoint($file,$state,$now+900);
        return $tag.'next';
      }
      $items=array_map(static fn($r)=>['rating'=>$r['sum']/$r['count'],'count'=>$r['count']],$state['items']);
      if ($items) {
        // Re-read the account after the network call, in the same short transaction as the write.
        $db=db();
        $db->beginTransaction();
        try {
          $snapshot=$prefix.'mp_ratings.'.$code;
          $current=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',[$snapshot]),true);
          if ($scope!==hash('sha256',(string)q_val('SELECT value FROM settings WHERE key=?',[$key]))
              || ($current['at']??0)>=$state['start']) {
            $db->rollBack();
            mp_rating_checkpoint($file,[],$now+900);
            return $tag.'changed';
          }
          setting_save($snapshot,['at'=>$state['start'],'items'=>$items]);
          $db->commit();
        } catch (Throwable $e) {
          if ($db->inTransaction()) $db->rollBack();
          throw $e;
        }
      }
      mp_rating_checkpoint($file,['products'=>count($items)],$now+86400);
      return $tag.'products='.count($items);
    } catch (Throwable $e) {
      // Never persist failed pages, response text, authorization headers or exceptions.
      $status=(int)$e->getCode();
      $delay=in_array($status,[401,403,404],true)?86400:21600;
      $error=in_array($status,[401,403,404,420,429],true)?'HTTP '.$status:'unavailable';
      // Keep the last complete page on a temporary failure, never the failed reply.
      $previous=json_decode((string)file_get_contents($file),true)?:[];
      mp_rating_checkpoint($file,['error'=>$error]+$previous,$now+$delay);
      return $tag.$error;
    }
  } finally {
    $GLOBALS['integration_shop']=$caller;
    fclose($lock);
  }
}
