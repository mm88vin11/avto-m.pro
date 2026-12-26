<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }
require_once __DIR__.'/avito_table.php';

/** Only autoload history exposes the spreadsheet as submitted. No per-item API
 * supplies the seller's current description, documents or classification codes. */
function avito_online_latest(?callable $api=null): ?array {
  $api??='avito_api';
  $r=$api('GET','/autoload/v4/uploads?perPage=50&page=1',['timeout'=>10]);
  if (!is_array($r['uploads']??null) || !array_is_list($r['uploads']))
    throw new AvitoBuildBusy('Не получена история загрузок Авито.');
  $latest=null;
  foreach ($r['uploads'] as $u) {
    if (!is_int($u['upload_id']??null) || empty($u['source'])) throw new AvitoBuildBusy('Неполная история Авито.');
    if (in_array($u['source'],['Url','OpenAPI'],true) || ($u['status']??'')==='error') continue;
    if (!$latest || $u['upload_id']>$latest['upload_id']) $latest=$u;
  }
  return $latest;
}

function avito_online_guard(?callable $api=null,bool $privateWrite=false): void {
  $state=(array)setting_raw('avito_online');
  if (!$privateWrite && !empty($state['hold'])) throw new AvitoBuildBusy('Владелец защищает правки на Авито. Сначала сверьте их в разделе «Правки на Авито».');
  if (empty(setting_raw('avito_feed')['count'])) return;
  if (empty($state['upload']) && (!avito_configured() || !setting_raw('avito_profile'))) return;
  try { $last=avito_online_latest($api); }
  catch (Throwable $e) { throw new AvitoBuildBusy('Не удалось проверить историю Авито. Повторите сверку перед отправкой.'); }
  if ($last && (int)($state['upload']??0)<$last['upload_id'])
    throw new AvitoBuildBusy('На Авито есть новая ручная загрузка. Чтобы сохранить правки, откройте «Правки на Авито» и нажмите «Сверить с Авито».');
}

/** The signed URL and token never enter logs, the session or the browser. */
function avito_online_read(array $u): array {
  if (($u['source']??'')!=='OnlineTables') throw new DomainException('Для сверки нужна онлайн-таблица Авито.');
  return avito_archive_file($u,static function(string $file) use ($u):array {
    $rows=avito_table_rows($file);
    if (count($rows)!==(int)($u['stats']['count']??-1)) throw new DomainException('Число строк в таблице отличается от отчёта Авито.');
    return $rows;
  });
}

function avito_archive_file(array $u,callable $inspect): array {
  $url=$u['feed_urls'][0]['url']??'';
  if (!in_array($u['source']??'',['OnlineTables','Url','OpenAPI'],true) || count($u['feed_urls']??[])!==1
      || !is_string($url) || !str_starts_with($url,AVITO_API.'/autoload/v2/feed/content/')
      || preg_match('~[\\\\\x00-\x20]|\.\.~',$url))
    throw new DomainException('Нужна одна онлайн-таблица Авито. Другие форматы нельзя сверить автоматически.');
  $file=tempnam(cfg('data_dir'),'av-online-');
  if (!$file) throw new DomainException('Нет места для временного файла.');
  try {
    $refreshed=false;
    $raw=avito_read_resilient(static function(bool $retry) use ($url,&$refreshed): string {
      $token=avito_token();
      do {
        $ch=curl_init($url);
        $retryAfter=0;
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
          CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],CURLOPT_CONNECTTIMEOUT=>7,CURLOPT_TIMEOUT=>$retry?10:25,
          CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$retryAfter): int {
            if (stripos($line,'Retry-After:')===0) $retryAfter=avito_retry_after($line);
            return strlen($line);
          },CURLOPT_MAXFILESIZE=>16777216]);
        $bytes=curl_exec($ch);
        $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if ($status!==401 || $refreshed) break;
        $refreshed=true;
        $token=avito_token(true);
      } while (true);
      if ($status!==200 || !$bytes || strlen($bytes)>16777216) {
        $type=$bytes===false && in_array(curl_errno($ch),[6,7,18,28,52,55,56],true) ? AvitoConnectionError::class : AvitoError::class;
        $error=new $type('Авито не отдал копию загрузки. Повторите сверку позже.',$status);
        $error->retryAfter=$retryAfter;
        throw $error;
      }
      return $bytes;
    });
    if (file_put_contents($file,$raw)!==strlen($raw)) throw new DomainException('Не удалось сохранить копию загрузки для сверки.');
    unset($raw);
    return $inspect($file);
  } finally { @unlink($file); }
}

/** The ID set and the owner's review are bound to this shop and this exact saved feed.
 * Reusing a seller SKU or changing the set while the review is open must not transfer a decision. */
function avito_online_plan(array $rows,int $upload): array {
  $meta=setting_raw('avito_feed');
  $path=shop_av_path('avito-feed.xml');
  if (!$rows || !is_file($path) || count($rows)!==($meta['count']??0) ||
      !hash_equals((string)($meta['checksum']??''),hash_file('sha256',$path)))
    throw new AvitoBuildBusy('Состав таблицы и сохранённого файла различается. Нужна полная таблица текущих объявлений.');
  $ids=array_column(q_all('SELECT product_id,ad_id FROM avito_items WHERE in_feed=1'),'product_id','ad_id');
  if (array_diff_key($rows,$ids) || array_diff_key($ids,$rows)) throw new AvitoBuildBusy('Набор ID таблицы не совпал с файлом. Подмена объявлений заблокирована.');
  $old=avito_previous_ads($path,array_keys($rows),[]);
  if (count($old)!==count($ids)) throw new AvitoBuildBusy('Не удалось прочитать все ID из XML.');
  $change=[]; $omit=[]; $issues=[]; $groups=[];
  foreach ($rows as $key=>$r) {
    $ad=$old[$key]['ad'];
    $id=(int)$ids[$key];
    if (avito_item_id($id)!==$key || (string)($ad['OEM']??'')!==($r['OEM']??''))
      throw new DomainException('Не совпал номер детали для '.$key.'. Проверьте привязку в Авито.');
    foreach (['Description'=>'описание','Title'=>'название','Price'=>'цена','Address'=>'адрес',
              'Сертификат'=>'сертификат','Декларация'=>'декларация','Документы не нужны'=>'документы'] as $tag=>$label) {
      $xmlTag=['Сертификат'=>'Certificate','Декларация'=>'Declaration','Документы не нужны'=>'NoDocuments'][$tag]??$tag;
      // No document decision is created here. Only the same, already confirmed
      // exemption in BOTH sources can suppress an optional field for this shop.
      if ($tag==='Сертификат' && !empty($ad['Certificate']) && ($r[$tag]??null)==='' &&
          !empty($ad['NoDocuments']) && $ad['NoDocuments']===($r['Документы не нужны']??null)) {
        $omit[$id]=$ad['Certificate'];
        continue;
      }
      if (str_replace("\r",'',(string)($ad[$xmlTag]??''))!==str_replace("\r",'',(string)($r[$tag]??''))) $issues[$id][]=$label;
    }
    $prev=$next=[];
    foreach (['TNVED','OKPD2'] as $tag) {
      $prev[$tag]=(string)($ad[$tag]??'');
      $next[$tag]=avito_code_value($tag,(string)($r[$tag]??''));
    }
    if ($prev===$next && !isset($omit[$id])) continue;
    if (!$next['TNVED'] || !$next['OKPD2'] || !$prev['TNVED'] || !$prev['OKPD2'] || $next['OKPD2']==='Не требуется')
      throw new DomainException('Нужна проверка кодов для '.$key.'. Коды из пустых полей не переносятся.');
    $label=implode(' / ',$prev).' → '.implode(' / ',$next);
    $groups[$label]=1+($groups[$label]??0);
    $change[$id]=$next;
  }
  $digest=hash('sha256',serialize([shop_id('avito'),$upload,$meta['checksum'],$change,$issues,$omit]));
  return compact('upload','change','omit','groups','issues','digest');
}

function avito_online_override(array $p): ?array {
  $id=(int)$p['id'];
  $entry=setting_raw('avito_online')['codes'][$id]??null;
  if (!$entry || $entry['manual']!==hash('sha256',serialize(setting_raw('avito_product_codes')[$id]??null))) return null;
  return $entry;
}

/** Reconcile an owner's reviewed table with the private XML. Never submits a profile,
 * creates an ad, drops an ID, grants a document exemption or changes the base catalogue. */
function avito_online_apply(array $rows,int $upload,string $digest,bool $simulate=false): array {
  if ($simulate && PHP_SAPI!=='cli') throw new LogicException('CLI only');
  $writer=$simulate?null:avito_claim_edit();
  $file=shop_av_path('avito-feed.xml');
  $lock=fopen(shop_av_path('avito-feed.lock'),'c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new AvitoBuildBusy('Идёт сборка файла. Повторите сверку.');
  $tmp=null;
  try {
    avito_catalog_reset();
    $generation=q_val('SELECT token FROM catalog_generation WHERE id=1');
    $meta=setting_raw('avito_feed');
    $plan=avito_online_plan($rows,$upload);
    if (!$digest || !hash_equals($digest,$plan['digest']) || $plan['issues'])
      throw new AvitoBuildBusy('Данные изменились или в таблице есть другие правки. Сверьте их перед переносом кодов.');
    $state=(array)setting_raw('avito_online');
    if ($upload<=(int)($state['upload']??0)) throw new AvitoBuildBusy('Эта версия уже сверена.');
    $state['upload']=$upload;
    $state['at']=now();
    $state['count']=count($plan['change']);
    $ids=array_keys($plan['change']);
    $products=$ids?products_all(true,true,$ids):[];
    $sources=$ids?mp_product_sources($ids):[];
    $manual=(array)setting_raw('avito_product_codes');
    $key=shop_key('avito_online');
    $prior=avito_previous_ads($file,array_map('avito_item_id',$ids),[]);
    foreach ($ids as $id) {
      if (!isset($products[$id])) throw new AvitoBuildBusy('Товар больше недоступен.');
      $p=$products[$id];
      $p['_mp_sources']=$sources[$id]??[];
      $adId=avito_item_id($id);
      if (avito_binding_signature($p)!==($meta['bindings'][$adId]??null))
        throw new AvitoBuildBusy('Привязка изменилась у «'.$p['sku'].'». Проверьте товар.');
      $entry=$plan['change'][$id]+['sku'=>$p['sku'],'context'=>avito_code_context($p),
        'manual'=>hash('sha256',serialize($manual[$id]??null)),'omit'=>$plan['omit'][$id]??null];
      $confirmation=$meta['document_confirmations'][$adId]??null;
      if ($confirmation) {
        $rule=avito_cat_rules()[(int)$p['category_id']];
        $slug=avito_leaves()[$rule['leaf']??'']['slug']??'';
        if (!$slug) throw new AvitoBuildBusy('Не найдена схема категории товара № '.$id.'.');
        $schema=avito_schema_fields($slug);
        $before=avito_codes($p);
        $docs=avito_documents($p);
        $oldContext=avito_documents_context($p,$rule,$schema,$docs,[$before['values'],$before['conflicts']]);
        if ($oldContext!==$confirmation[0] || !avito_documents_confirmed($id,$oldContext)
            || !$confirmation[1] || ($confirmation[1]['NoDocuments']??'')!==($rows[$adId]['Документы не нужны']??null))
          throw new AvitoBuildBusy('Требуется повторная проверка документов «'.$p['sku'].'».');
        $entry['original']=setting_raw('avito_no_documents')[$id]['context'];
        $entry['confirmed']=avito_documents_context($p,$rule,$schema,$docs,[$plan['change'][$id],[]]);
        $meta['document_confirmations'][$adId][0]=$entry['confirmed'];
      } elseif ($entry['omit']) throw new AvitoBuildBusy('Без подтверждения нельзя менять документы.');
      $state['codes'][$id]=$entry;
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    }
    // Re-run current category, document, source and price checks before committing.
    $GLOBALS['avtom_settings_cache'][$key]=$state;
    $cat=$ids?avito_catalog($ids,false):[];
    $doc=new DOMDocument();
    if (!$doc->load($file,LIBXML_NONET)) throw new AvitoBuildBusy('Ошибка чтения предыдущего XML.');
    $hashes=[];
    foreach ($doc->documentElement->childNodes as $ad) {
      if (!($ad instanceof DOMElement) || $ad->tagName!=='Ad') continue;
      $adId=$ad->getElementsByTagName('Id')->item(0)->textContent;
      $id=(int)substr($adId,6);
      if (!isset($plan['change'][$id])) continue;
      $row=$cat[$id]??null;
      $old=$prior[$adId]['ad'];
      foreach ($plan['change'][$id] as $tag=>$val) {
        $ad->getElementsByTagName($tag)->item(0)->nodeValue=$val;
        $old[$tag]=$val;
      }
      if (isset($plan['omit'][$id])) {
        $ad->removeChild($ad->getElementsByTagName('Certificate')->item(0));
        unset($old['Certificate']);
      }
      if (!$row || $row['problems'] || !$row['in_feed'] || !avito_same_except_price($old,$row['ad'])) {
        throw new AvitoBuildBusy('Проверьте '.$adId.' перед переносом. '.($row['problems'][0]??($row['reason']?:'Поля товара изменились.')));
      }
      $row['ad']['Price']=(int)$old['Price'];
      $hashes[$id]=avito_ad_hash($row['ad']);
    }
    if (count($hashes)!==count($ids)) throw new AvitoBuildBusy('Не все объявления удалось проверить.');
    $tmp=tempnam(dirname($file),'av-review-');
    if (!$tmp || !$doc->save($tmp)) throw new AvitoBuildBusy('Не удалось записать файл.');
    avito_validate_xml($tmp,$meta['count']);
    if (hash_file('sha256',$file)!==$meta['checksum']) throw new AvitoBuildBusy('Файл изменился. Повторите проверку.');
    $meta['checksum']=hash_file('sha256',$tmp);
    $meta['size']=filesize($tmp);
    $meta['online_review']=['at'=>$state['at'],'count'=>count($ids),'upload'=>$upload];
    if (!$simulate && ($latest=avito_online_latest()) && $latest['upload_id']!==$upload) throw new AvitoBuildBusy('Последняя таблица изменилась. Повторите проверку.');
    if ($simulate) return ['state'=>$state,'meta'=>$meta,'hashes'=>$hashes];
    $restore=$file.'.before-table';
    if (!copy($file,$restore) || hash_file('sha256',$restore)!==setting_raw('avito_feed')['checksum'])
      throw new AvitoBuildBusy('Не удалось сохранить резервную копию.');
    db()->beginTransaction();
    if ($generation!==q_val('SELECT token FROM catalog_generation WHERE id=1')) throw new AvitoBuildBusy('Каталог изменился. Повторите сверку.');
    setting_save('avito_online',$state);
    setting_save('avito_feed',$meta);
    foreach ($hashes as $id=>$hash) q('UPDATE avito_items SET feed_hash=? WHERE product_id=? AND in_feed=1',[$hash,$id]);
    avito_touch();
    if (!rename($tmp,$file)) throw new AvitoBuildBusy('Не удалось заменить XML.');
    try { db()->commit(); }
    catch (Throwable $e) { rename($restore,$file); throw $e; }
    return ['count'=>count($ids)];
  } finally {
    if (db()->inTransaction()) db()->rollBack();
    if ($tmp && is_file($tmp)) @unlink($tmp);
    avito_catalog_reset();
    fclose($lock);
    if ($writer) fclose($writer);
  }
}
