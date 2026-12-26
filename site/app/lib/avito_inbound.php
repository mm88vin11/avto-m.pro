<?php
if (!defined('AVTOM')) exit;

/** Public listing IDs belong to one shop. A seller SKU is never identity. */
function avito_inbound_index(?string $only=null): array {
  $where=$only!==null?' AND a.avito_id=?':'';
  $rows=q_all("SELECT a.product_id,a.avito_id,a.avito_url,a.avito_status,a.ad_id,p.sku,p.created_at
    FROM avito_items a JOIN products p ON a.product_id=p.id
    WHERE a.avito_id IS NOT NULL".$where,$only===null?[]:[$only]);
  $out=[];
  foreach ($rows as $r) {
    $k=(string)$r['avito_id'];
    if (array_key_exists($k,$out) || $r['avito_status']!=='active' || $r['ad_id']!==avito_item_id((int)$r['product_id'])) $out[$k]=null;
    else $out[$k]=$r;
  }
  return $out;
}

function avito_inbound_check(string $id): array {
  if (!is_owner() || !preg_match('/^[1-9][0-9]{0,19}$/D',$id)) throw new DomainException('Нужны права владельца и номер объявления Авито.');
  $row=avito_inbound_index($id)[$id]??null;
  if (!$row) throw new DomainException('Нет однозначной связи с активным объявлением в этом кабинете. Обновите статусы.');
  return $row;
}

function avito_inbound_key(int $pid): string { return 'avito_inbound.'.$pid; }

/** A final full stop can be punctuation or part of the actual seller SKU. */
function avito_inbound_sku_matches(string $raw, string $sku): bool {
  if (preg_match_all(AVITO_DESCRIPTION_SKU_LINE,$raw,$matches)===false) return false;
  $sku=trim($sku);
  foreach ($matches[1] as $value) {
    $value=trim($value);
    if ($sku==='' || ($value!==$sku && $value!==$sku.'.')) return false;
  }
  return true;
}

/** Receive into a local version history. Never write a marketplace, the general
 * product description or the active file here. Do not replace a local edit. */
function avito_inbound_import(array $rows,string $from): array {
  $background=PHP_SAPI==='cli' && in_array($from,['online','core','public'],true);
  if (!$background && (!is_owner() || !in_array($from,['browser','xlsx'],true))) throw new DomainException('Принимать описания может только владелец.');
  if (!$rows || count($rows)>10000) throw new DomainException('Проверьте количество объявлений.');
  if ($from==='browser' && (count($rows)!==1 || !mp_avito_status_url($rows[0]['avito_id'],$rows[0]['url']??'')))
    throw new DomainException('Ссылка не соответствует объявлению.');
  $res=['accepted'=>0,'pending'=>0,'unchanged'=>0,'skipped'=>0];
  $seen=[];$notes=[];
  $db=db();$db->beginTransaction();
  try {
    $GLOBALS['avtom_settings_cache']=[];
    $index=avito_inbound_index(count($rows)===1?(string)$rows[0]['avito_id']:null);
    $account=$background?avito_selection_account():null;
    $overrides=setting_raw('avito_description_overrides')?:[];
    $summary=setting_raw('avito_inbound_recent')?:[];
    $oldIds=[];
    foreach($rows as $r) {
      $link=$index[$r['avito_id']]??null;
      if ($link) $oldIds[]=$link['ad_id'];
    }
    $saved=avito_previous_ads(shop_av_path('avito-feed.xml'),$oldIds,[]);
    foreach ($rows as $incoming) {
      $id=(string)$incoming['avito_id'];
      $link=$index[$id]??null;
      if (isset($seen[$id])) throw new DomainException('В файле повторяется номер объявления.');
      $seen[$id]=true;
      if (!$link || (!empty($incoming['ad_id']) && $link['ad_id']!==$incoming['ad_id'])) {
        if ($from==='browser') throw new DomainException('Связь с активным объявлением изменилась.');
        $res['skipped']++; continue;
      }
      $pid=(int)$link['product_id'];
      if ($background && ($incoming['account']??null)!==$account) throw new DomainException('Сменился кабинет Авито.');
      $raw=trim(str_replace(["\r\n","\r"],"\n",(string)$incoming['description']));
      if ($raw==='' || !mb_check_encoding($raw,'UTF-8') || mb_strlen($raw)>AVITO_DESC_MAX || str_contains($raw,"\0")) {
        $res['skipped']++;continue;
      }
      $key=avito_inbound_key($pid);
      $versions=setting_raw($key)?:[];
      $current=$overrides[$pid]??null;
      if (($current['created_at']??null)!==$link['created_at']) $current=null;
      if (($versions[0]['created']??null)!==$link['created_at'] || ($versions[0]['id']??null)!==$id) $versions=[];
      $old=$saved[$link['ad_id']]['ad']['Description']??'';
      if (($versions[0]['raw']??null)===$raw || (!$versions && $raw===trim(str_replace("\r",'',$old)))) {
        // A published confirmation can follow an earlier received spreadsheet.
        if (in_array($from,['browser','core','public'],true) && ($versions[0]['reason']??null)===''
            && in_array($current['source']??null,['online','xlsx'],true) && ($current['source_id']??null)===$id
            && $current['source_hash']===hash('sha256',$current['text'])) {
          $overrides[$pid]['source']=$from;
          $res['accepted']++;
          continue;
        }
        $res['unchanged']++;continue;
      }
      $why='';$text='';
      try {
        $text=avito_description_manual_text($raw);
        if ($current && (($current['source_id']??null)!==$id || ($current['source_hash']??'')!==hash('sha256',$current['text'])))
          $why='В админке есть своё описание. Сравните обе версии.';
        elseif ($from==='online' && $current && ($current['source']??null)!=='online') $why='В карточке есть более точная версия. Сравните её с таблицей Авито.';
        elseif ($versions && $from==='xlsx') $why='Сверьте новую таблицу с ранее полученным текстом.';
        elseif ($versions && !$current) $why='Ранее вы вернули описание сайта. Сверьте новый текст.';
        elseif (array_search($raw,array_column($versions,'raw'),true)!==false || ($versions && $raw===$old))
          $why='Получен прежний вариант текста. Проверьте его перед заменой.';
        elseif (!avito_inbound_sku_matches($raw,(string)$link['sku']))
          $why='В описании указан другой артикул.';
      } catch (DomainException $e) { $why=$e->getMessage(); }
      if (!$versions && $old!=='' && $raw!==$old)
        $versions[]=['id'=>$id,'created'=>$link['created_at'],'raw'=>$old,'at'=>setting_raw('avito_feed')['at']??'','from'=>'xml','reason'=>''];
      $record=['id'=>$id,'created'=>$link['created_at'],'raw'=>$raw,'at'=>now(),'from'=>$from,'reason'=>$why];
      array_unshift($versions,$record);
      setting_save($key,array_slice($versions,0,5));
      if ($why==='') {
        $overrides[$pid]=['source'=>$from,'created_at'=>$link['created_at'],'text'=>$text,'source_id'=>$id,'source_hash'=>hash('sha256',$text)];
        $res['accepted']++;
      } else $res['pending']++;
      $notes[$pid]=['at'=>$record['at'],'sku'=>$link['sku'],'pending'=>$why!=='','id'=>$id];
    }
    if ($res['accepted']) {setting_save('avito_description_overrides',$overrides);avito_touch();}
    if ($notes) setting_save('avito_inbound_recent',array_slice($notes+$summary,0,100,true));
    $db->commit();
    avito_catalog_reset();
    return $res;
  } catch(Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    avito_catalog_reset();throw $e;
  }
}

/** Read a finished seller spreadsheet once. The archive is a submitted
 * revision, never proof of what was published after moderation. */
function avito_inbound_table(?callable $api=null,?callable $read=null): array {
  if (PHP_SAPI!=='cli') throw new LogicException('CLI only');
  $api??='avito_api';$read??='avito_online_read';
  $account=avito_selection_account();
  $last=setting_raw('avito_text_poll');
  $u=avito_selection_latest($api);
  if ($u['source']!=='OnlineTables' || $u['status']==='processing' ||
      (($last['account']??'')===$account && ($last['upload']??0)>=$u['upload_id'])) return [];
  $rows=$read($u);
  $meta=setting_raw('avito_feed');
  $file=shop_av_path('avito-feed.xml');
  if (!$rows || count($rows)!==$u['stats']['count'] || !is_file($file) ||
      !hash_equals((string)($meta['checksum']??''),hash_file('sha256',$file))) throw new DomainException('Проверьте XML сайта.');
  $ads=avito_previous_ads($file,array_keys($rows),[]);
  $index=avito_inbound_index();
  $links=[];
  foreach ($index as $id=>$binding) if ($binding) $links[$binding['ad_id']]=(string)$id;
  $incoming=[];$different=0;
  foreach ($rows as $key=>$row) {
    $ad=$ads[$key]['ad']??[];
    $id=$links[$key]??'';
    if (!$id || ($row['Id']??'')!==$key || !$ad || empty($row['Description']) ||
        (($row['AvitoId']??'')!=='' && (string)$row['AvitoId']!==$id) ||
        ($ad['OEM']??$ad['PartNumber']??'')==='' || ($row['OEM']??'')!==($ad['OEM']??$ad['PartNumber']??'')) { $different++;continue; }
    if (trim(str_replace("\r",'',$row['Description']))===trim(str_replace("\r",'',$ad['Description']??''))) continue;
    $incoming[]=['avito_id'=>$id,'ad_id'=>$key,'account'=>$account,'description'=>$row['Description']];
  }
  unset($rows,$ads,$index);
  if (avito_selection_identity($u)!==avito_selection_identity(avito_selection_latest($api)) ||
      !hash_equals((string)$meta['checksum'],hash_file('sha256',$file))) throw new DomainException('Во время чтения изменилась загрузка.');
  $stats=$incoming ? avito_inbound_import($incoming,'online') : ['accepted'=>0,'unchanged'=>0,'pending'=>0,'skipped'=>0];
  $stats['skipped']+=$different;
  $record=$stats+['at'=>now(),'account'=>$account,'upload'=>$u['upload_id']];
  setting_save('avito_text_poll',$record);
  return $record;
}

/** Never treat an error/report description as the seller's text. Only a
 * top-level property on an active Core item can represent a live description. */
function avito_inbound_core(array $items,string $account): array {
  if (PHP_SAPI!=='cli') throw new LogicException('CLI only');
  $rows=[];
  foreach ($items as $id=>$row) {
    if (($row['status']??'')!=='active' || (string)($row['id']??'')!==(string)$id ||
        !is_string($row['description']??null) || trim($row['description'])==='') continue;
    $rows[]=['account'=>$account,'avito_id'=>(string)$id,'description'=>$row['description']];
  }
  return $rows?avito_inbound_import($rows,'core'):[];
}
