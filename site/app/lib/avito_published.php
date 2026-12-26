<?php
if (!defined('AVTOM') || PHP_SAPI!=='cli') { http_response_code(404); exit; }

// Only canonical public paths belonging to this listing. Rebuild the origin,
// never send API credentials, cookies or query strings to a public page.
function av_pub_url(string $id,string $url): ?string {
  if (!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) return null;
  $clean=mp_avito_status_url($id,$url);
  if (!$clean || strlen($clean)>2048) return null;
  $path=parse_url($clean,PHP_URL_PATH);
  if (!is_string($path) || !preg_match('~^/(?:[a-z0-9_-]+/){1,5}[a-z0-9_-]+_'.$id.'/?$~iD',$path)) return null;
  return 'https://www.avito.ru'.$path;
}

function av_pub_description(string $id,string $body): ?string {
  if ($body==='' || strlen($body)>6000000 || !mb_check_encoding($body,'UTF-8') ||
      str_contains($body,"\0") || !str_contains($body,'item-view/item-description')) return null;
  $doc=new DOMDocument();
  if (!@$doc->loadHTML('<?xml encoding="UTF-8">'.$body,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return null;
  $xp=new DOMXPath($doc);
  $identity=$xp->query('//head/link[@rel="canonical"]/@href | //head/meta[@property="og:url"]/@content');
  if (!$identity->length) return null;
  foreach ($identity as $url) if (!av_pub_url($id,$url->value)) return null;
  $sections=$xp->query('//*[@data-marker="item-view/item-description"]');
  if ($sections->length!==1) return null;
  $section=$sections->item(0);
  $hidden='@hidden or @aria-hidden="true" or @aria-expanded="false" or @contenteditable or @role="dialog" or self::dialog or self::form or self::template or self::aside';
  if ($xp->query("ancestor-or-self::*[$hidden] | .//*[$hidden or self::button or self::input or self::textarea or @role='button' or self::script or self::style or self::noscript]",$section)->length) return null;
  foreach ($xp->query('ancestor-or-self::*/@style | .//*/@style',$section) as $v)
    if (preg_match('~display\s*:\s*none|visibility\s*:\s*hidden|line-clamp~i',$v->value)) return null;
  $nodes=$xp->query('.//*[@itemprop="description" and not(self::meta)]',$section);
  if ($nodes->length>1) return null;
  $el=$nodes->item(0)??$section;
  if ($el===$section) {
    $heading=$xp->query('./h2|./h3',$el)->item(0);
    if (!$heading || trim($heading->textContent)!=='Описание') return null;
    $section->removeChild($heading);
  }
  foreach ($xp->query('.//*',$el) as $node) {
    if (!in_array($node->tagName,['p','div','span','br','b','i','strong','em','u','ol','ul','li'],true)) return null;
    if (in_array($node->tagName,['br','p','div','li'],true)) $node->appendChild($doc->createTextNode("\n"));
  }
  $text=trim(preg_replace('~\h*\R~u',"\n",$el->textContent));
  if (mb_strlen($text)<30 || mb_strlen($text)>AVITO_DESC_MAX ||
      preg_match('~(?:…|\.\.\.|(?:показать|читать|раскрыть) (?:полностью|дальше|ещ[её]))$~iuD',$text)) return null;
  return $text;
}

function av_pub_fetch(string $url): array {
  $ch=curl_init($url);
  $body='';
  curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_ENCODING=>'',CURLOPT_USERAGENT=>'AVTO-M owner sync/1.0 (+https://avto-m.pro)',
    CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){
      if (strlen($body)+strlen($chunk)>6000000) return 0;
      $body.=$chunk;return strlen($chunk);
    }]);
  $ok=curl_exec($ch);
  $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
  $html=str_starts_with(strtolower(curl_getinfo($ch,CURLINFO_CONTENT_TYPE)?:''),'text/html');
  return [$code,(int)curl_getinfo($ch,CURLINFO_RETRY_AFTER),$ok && $html?$body:''];
}

// Called under market-jobs.lock. One request across shops per invocation.
// A host-wide cooldown also applies to other shops using this IP.
function av_pub_poll(?callable $fetch=null): void {
  $now=time();
  $guard=setting_raw('listing_read_limit')?:[];
  if (!empty($guard['denied']) || ($guard['after']??0)>$now) return;
  // Rotate the host slot so large stores cannot starve another account.
  $shops=array_keys(shop_list('avito'));
  if (count($shops)>1 && $shops[intdiv($now,180)%count($shops)]!==shop_id('avito')) return;
  $account=avito_selection_account();
  $live=setting_raw('avito_live_prices');
  if (($live['at']??0)<$now-1800 || ($live['account']??null)!==$account) return;
  $state=setting_raw('avito_server_read');
  if (($state['account']??null)!==$account) $state=['account'=>$account];
  if (($state['after']??0)>$now) return;
  $candidates=[];
  foreach (avito_inbound_index() as $id=>$binding) {
    if (!$binding || !isset($live['titles'][$id]) || isset($live['described'][$id])) continue;
    $url=av_pub_url((string)$id,$binding['avito_url']??'');
    if ($url) $candidates[$id]=$url;
  }
  if (!$candidates) return;
  ksort($candidates,SORT_NUMERIC);
  $ids=array_keys($candidates);
  $priority=array_intersect($state['priority']??[],$ids);
  $id=reset($priority)?:$ids[0];
  if (!$priority) foreach ($ids as $key) if ($key>($state['cursor']??0)) { $id=$key;break; }
  $id=(string)$id;
  // Reserve the slot before I/O. A failed request must never fan out.
  setting_save('listing_read_limit',['after'=>$now+150]+$guard);
  [$code,$retry,$body]=($fetch??'av_pub_fetch')($candidates[$id]);
  $guard=['after'=>time()+max(150,$retry),'code'=>$code];
  $state['at']=now();$state['id']=$id;$state['total']=count($ids);
  $state['result']='unavailable';
  $text=$code===200?av_pub_description($id,$body):null;
  if ($code===429) {
    $guard['strikes']=min(4,1+(int)(setting_raw('listing_read_limit')['strikes']??0));
    $guard['after']=time()+max($retry,86400*(1<<($guard['strikes']-1)));
    $state['result']='limited';
  } elseif (in_array($code,[401,403,451],true) || ($code===200 && !$text && preg_match('~<title>[^<]*(?:captcha|ограничен|проверка доступа)~iu',$body))) {
    $guard['denied']=true;$state['result']='denied';
  } elseif ($text!==null) {
    $res=avito_inbound_import([['account'=>$account,'avito_id'=>$id,'description'=>$text]],'public');
    foreach ($res as $key=>$n) if ($n) $state['result']=$key;
    $state['cursor']=$id;$state['success']=$state['at'];
    $state['priority']=array_values(array_diff($priority,[$id]));
  } elseif ($code===404 || $code===410 || $code===200 || ($code>=300 && $code<400)) {
    $state['cursor']=$id;$state['priority']=array_values(array_diff($priority,[$id]));
    if ($code===200) $guard['after']=max($guard['after'],time()+3600);
  } else $guard['after']=max($guard['after'],time()+3600);
  setting_save('listing_read_limit',$guard);
  $state['after']=time()+max(150,intdiv(86400,count($ids)));
  if ($state['result']==='unavailable') $state['after']=time()+900;
  setting_save('avito_server_read',$state);
}
