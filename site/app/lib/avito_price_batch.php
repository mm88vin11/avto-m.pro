<?php
if (!defined('AVTOM')) exit;

/** A price trial uses a recent, unambiguous API quote from the same WB seller.
 * Never use a site, archived, other marketplace or manually substituted price. */
function avito_wb_quote(array $p,array $snapshots,array $s): ?array {
  $nm=mp_wb_product_nm($p);
  $shop=(int)($p['market_shops']['wb']??0);
  $selected=shop_source_selection($s);
  if ($nm==='' || $nm!==(string)($p['market_ids']['wb']??'') ||
      ($selected!==null && !in_array($shop,$selected,true)) ||
      isset(setting_global("mp_missing_ids.$shop.wb")[$nm])) return null;
  $wb=$snapshots['wb']??[];
  $source=$shop ? ($wb['shops'][$shop]??[]) : $wb;
  $checked=max((int)($source['at']??0),(int)(setting_global(mp_price_checks_key($shop))['wb']??0));
  $pair=mp_price_snapshot_pair($wb,$p,'wb');
  if ($checked<=time()-86400 || $checked>time() || !empty($pair['archived']) ||
      (string)($pair['listing_id']??'')!==$nm) return null;
  $value=mp_calculation_inputs($snapshots,$p,[])['automatic']['wb']??null;
  return $value>0 ? [$value,$checked] : null;
}

/** One explicit basis per price. The marketplace quotes never fall back to a
 * different seller, manual values, or another marketplace. */
function avito_selection_price_labels(): array {
  return ['wb'=>'Wildberries','ozon'=>'Ozon','ymarket'=>'Яндекс Маркет','site'=>'Сайт'];
}

function avito_selection_quote(array $product,string $source,array $snap,array $settings): ?array {
  if ($source==='wb') return avito_wb_quote($product,$snap,$settings);
  if ($source==='site') {
    // Use the storefront offer, including the owner's published discount.
    $amount=$product['site_offer']['current']??null;
    return $amount>0 ? [(float)$amount,null] : null;
  }
  if (!in_array($source,['ozon','ymarket'],true)) throw new DomainException('Выберите источник цены из списка.');
  $inputs=mp_calculation_inputs($snap,$product,[]);
  $inputs['automatic']=array_intersect_key($inputs['automatic'],[$source=>true]);
  $linked=avito_linked_price($product,$settings,$snap,$inputs);
  if (!$linked) return null;
  $shop=(int)($product['market_shops'][$source]??0);
  $market=$snap[$source]??[];
  $saved=$shop ? ($market['shops'][$shop]??[]) : $market;
  $at=max((int)($saved['at']??0),(int)(setting_global(mp_price_checks_key($shop))[$source]??0));
  return [$linked['base'],$at];
}

function avito_quote_issue(string $source): string {
  return $source==='site' ? 'На сайте не указана цена' :
    'Нет подтверждённой цены за последние 24 часа на площадке «'.avito_selection_price_labels()[$source].'»';
}

function avito_quote_rubles(array $quote,float $percent): int {
  return $percent===0.0 ? max(1,(int)floor(round($quote[0],2))) : (int)round($quote[0]*(1+$percent/100));
}

function avito_selection_price(int $id,array $row,string $source): int {
  $p=$row['p']??[];
  if ($id<=0 || (int)($p['id']??0)!==$id) throw new DomainException('Проверьте выбранный товар.');
  $settings=avito_settings();
  $quote=avito_selection_quote($p,$source,setting_raw('mp_display_prices')?:[],$settings);
  $sku=(string)($p['sku']??$id);
  if (!$quote) throw new DomainException('«'.$sku.'». '.avito_quote_issue($source).'.');
  $price=avito_quote_rubles($quote,0.0);
  if ($price<max(1,(int)$settings['min_price']) || $price>10000000)
    throw new DomainException('Цена «'.$sku.'» выходит за допустимые границы.');
  return $price;
}

function avito_price_batch_options(array $in): array {
  $percent=str_replace(',','.',trim((string)($in['wb_percent']??'0')));
  if ($percent==='') $percent='0';
  if (!preg_match('~^[+-]?[0-9]{1,3}(?:[.][0-9]{1,2})?$~D',$percent) || (float)$percent < -90 || (float)$percent>100)
    throw new DomainException('Укажите изменение цены WB от −90 до +100 процентов.');
  return ['percent'=>(float)$percent,'undo'=>($in['price_action']??'')==='undo'];
}

/** Inputs include the previous local rule, so an edit after review invalidates confirmation. */
function avito_price_batch_plan(array $cat,array $batch,array $settings,array &$skipped): array {
  $snap=setting_raw('mp_display_prices') ?: [];
  $undo=!empty($batch['undo']);
  $source=$batch['price_source']??'wb';
  if (!is_string($source) || !isset(avito_selection_price_labels()[$source]) ||
      ($source!=='wb' && (empty($batch['chosen_prices']) || $undo)))
    throw new DomainException('Проверьте источник цены и режим обновления.');
  $history=setting_raw('avito_price_undo')['rows']??[];
  $ids=$batch['ids']??[];
  $percent=(float)($batch['percent']??0);
  $plan=[];
  $latest=$batch['price_read']??setting_raw('avito_live_prices')??[];
  $checked=(int)($latest['at']??0);
  foreach ($ids as $id) {
    $row=$cat[$id]??null;
    $it=$row['item']??[];
    $p=$row['p']??null;
    avito_check_selection($batch,$p,$it);
    $sku=$p['sku']??('№ '.$id);
    $why='';
    $quote=null;
    if (empty($it['in_feed']) || ($it['avito_status']??'')!=='active') $why='Нет активного объявления в текущем XML';
    elseif (!$row['in_feed']) $why=$row['reason'] ?: ($row['problems'][0]??'Проверьте карточку');
    elseif (!$undo && !($quote=avito_selection_quote($p,$source,$snap,$settings))) $why=avito_quote_issue($source);
    if ($why!=='') { $skipped[$id]=[$sku,$why];continue; }
    $before=[(int)$it['feed_price'],$it['price_fixed']===null?null:(int)$it['price_fixed'],
      $it['discount']===null?null:(float)$it['discount']];
    $identity=[$it['ad_id'],(string)$it['avito_id'],avito_binding_signature($p)];
    if ($undo) {
      $prior=$history[$id]??[];
      if (($prior['identity']??null)!==$identity || ($prior['after']??null)!=$before ||
          ($prior['hash']??null)!==$it['feed_hash']) {
        $skipped[$id]=[$sku,'После последней операции объявление изменилось'];continue;
      }
      $after=$prior['before'];
    } else {
      // A zero correction must match the regular feed down to the last kopeck.
      $price=avito_quote_rubles($quote,$percent);
      // Leave WB dynamic when the standard zero-discount calculation is exactly the same.
      $live=$source==='wb' && $percent===0.0 && $row['price']['wb']===$quote[0] &&
        (int)$settings['rounding']===1;
      $after=[$price,$live?null:$price,0.0];
    }
    if ($after[0]<max(1,(int)$settings['min_price']) || $after[0]>10000000) {
      $skipped[$id]=[$sku,'Цена выходит за допустимые границы'];continue;
    }
    $actual=$checked>time()-86400 && $checked<=time() ? ($latest['values'][$it['avito_id']]??null) : null;
    $plan[$id]=compact('sku','identity','before','after','quote','actual','source');
    if (!empty($batch['chosen_prices']) && !$undo) $plan[$id]['verify_source']=true;
  }
  if (!$plan) throw new DomainException('Нет подходящих цен для обновления. '.($skipped ? implode(' — ',reset($skipped)) : 'Проверьте активные товары в XML.'));
  return $plan;
}

function avito_price_batch_commit(array $plan,bool $undo,string $at): void {
  $stmt=db()->prepare(shop_sql('UPDATE avito_items SET price_fixed=?,discount=? WHERE product_id=? AND in_feed=1'));
  foreach ($plan as $id=>$item) $stmt->execute([$item['after'][1],$item['after'][2],$id]);
  setting_save('avito_price_undo',$undo?null:['at'=>$at,'rows'=>$plan]);
}

function avito_same_except_price(array $old,array $current): bool {
  unset($old['Price'],$current['Price']);
  array_walk_recursive($current,static function(&$v){$v=(string)$v;});
  return $old===$current;
}

/** Prepare only known, changed, active public IDs. No new listings or profile upload. */
function avito_price_direct_targets(array $plan,?array $snapshot=null): array {
  $snapshot??=setting_raw('avito_live_prices') ?: [];
  if (empty($snapshot['at']) || $snapshot['at']<time()-900 || $snapshot['at']>time())
    throw new DomainException('Сначала обновите статусы Авито и повторите проверку цен в течение 15 минут.');
  $targets=$seen=[];
  foreach ($plan as $id=>$row) {
    $remote=$row['identity'][1];
    if (!ctype_digit($remote) || (int)$remote<=0 || $row['actual']===null ||
        ($snapshot['values'][$remote]??null)!==$row['actual'] || isset($seen[$remote]))
      throw new DomainException('Нужно однозначное подтверждение текущей цены каждого объявления. Обновите статусы.');
    $seen[$remote]=true;
    if ($row['actual']==$row['after'][0]) continue;
    $targets[$remote]=[(int)$id,$row['identity'][0],$row['sku'],$row['actual'],$row['after'][0]];
    if (!empty($row['verify_source']))
      $targets[$remote]['verify']=[$row['source'],$row['quote'][0],$row['identity'][2]];
  }
  if (!$targets) throw new DomainException('Подтверждённые цены уже совпадают с расчётом.');
  return $targets;
}

/** One owner session per account. A claimed step cannot replay after a timeout. */
function avito_price_direct_step(string $token,int $user,callable $api): array {
  $key='av_direct_'.shop_id('avito');
  $job=$_SESSION[$key]??null;
  if (!$job || $job['uid']!==$user || $job['until']<time() || !hash_equals($job['token'],$token))
    throw new DomainException('Сеанс передачи цен завершён. Обновите статусы и повторите проверку.');
  $writer=avito_claim_edit();
  $guard=fopen(shop_av_path('avito-direct.lock'),'c');
  if (!$guard || !flock($guard,LOCK_EX|LOCK_NB)) throw new DomainException('Другой запрос уже передаёт цены.');
  try {
    avito_catalog_reset();
    avito_require_release();
    if (setting_raw('avito_price_operation')!==$token || (setting_raw('avito_feed')['checksum']??null)!==$job['checksum'])
      throw new DomainException('Общий файл или настройки цен изменились. Обновите статусы.');
    unset($_SESSION[$key]);
    $next=bin2hex(random_bytes(24));
    setting_save('avito_price_operation',$next);
    $last=setting_raw('avito_live_prices');
    if (!empty($job['price_read']) && ($job['price_read']['at']>=($last['at']??0))) $last=$job['price_read'];
    if (isset($last['account']) && $last['account']!==avito_selection_account())
      throw new DomainException('Изменился кабинет Авито. Проверьте цены заново.');
    $chunk=array_slice($job['remaining'],0,5,true);
    $products=array_column($chunk,'verify') ? products_all(false,true,array_column($chunk,0),false) : [];
    foreach ($chunk as $remote=>[$id,$adId,$sku,$from,$price]) {
      if (isset($chunk[$remote]['verify'])) {
        [$source,$amount,$binding]=$chunk[$remote]['verify'];
        $product=$products[$id]??null;
        $quote=$product ? avito_selection_quote($product,$source,setting_raw('mp_display_prices')?:[],avito_settings()) : null;
        if (!$quote || $quote[0]!==$amount || avito_binding_signature($product)!==$binding
            || ($last['at']??0)<time()-900 || ($last['at']??0)>time())
          throw new DomainException('Цена, привязка или статус «'.$sku.'» изменились. Проверьте выбор ещё раз.');
      }
      $row=q_one('SELECT a.ad_id,a.avito_id,a.feed_price,p.sku FROM avito_items a JOIN products p ON p.id=a.product_id
        WHERE a.product_id=? AND a.in_feed=1 AND a.excluded=0 AND a.avito_status=? AND p.published=1',[$id,'active']);
      if (!$row || $row['ad_id']!==$adId || $row['sku']!==$sku || (int)$row['avito_id']!==$remote || (int)$row['feed_price']!==($job['remaining'][$remote][5]??$price) ||
          !in_array($last['values'][$remote]??null,[$from,$price],true))
        throw new DomainException('Изменились данные «'.$sku.'». Обновите статусы и повторите проверку.');
      if ($last['values'][$remote]!=$price) {
        avito_require_release();
        $response=$api('POST','/core/v1/items/'.$remote.'/update_price',['json'=>['price'=>$price],'timeout'=>10]);
        if (($response['result']['success']??null)!==true) throw new DomainException('Авито не подтвердил цену «'.$sku.'».');
        usleep(500000);
      }
      unset($job['remaining'][$remote]);
      ++$job['done'];
    }
    $job['token']=$next;
    if ($job['remaining']) $_SESSION[$key]=$job;
    else {
      setting_save('avito_price_operation',null);
      avito_log('Передача цен завершена. Проверено объявлений — '.$job['done'].'. Обновите статусы Авито.');
    }
    return ['ok'=>true,'done'=>$job['done'],'next'=>$job['remaining']?$next:''];
  } catch (Throwable $e) {
    $reason=$e instanceof DomainException ? $e->getMessage() : avito_human_error($e);
    avito_log('Остановлена передача цен. Завершено — '.$job['done'].'. '.$reason,'warning');
    throw new DomainException('Завершено — '.$job['done'].'. '.$reason.' Обновите статусы перед повтором.');
  } finally {fclose($guard);fclose($writer);}
}

/** Only the selected Core IDs are kept. Never mark an old status report
 * as fresh just because current prices have been read. */
function avito_selection_price_snapshot(array $ids,?callable $api=null): array {
  $account=avito_selection_account();
  $live=avito_live_items($api??'avito_api');
  $values=[];
  foreach (avito_items($ids) as $item) {
    $key=$item['avito_id']??'';
    if (!$key || ($live[$key]['status']??'')!=='active') continue;
    $price=avito_selection_number($live[$key]['price']??null);
    if ($price>0 && $price<=10000000) $values[$key]=$price;
  }
  return ['values'=>$values,'account'=>$account,'at'=>time()];
}

/** Core price edits have no XML payload. Do not rebuild hundreds of
 * unrelated listings or replay changes made in the Avito editor. */
function avito_selected_prices(array $batch): array {
  $ids=array_map('intval',$batch['ids']??[]);
  if (!$ids || min($ids)<1 || count(array_unique($ids))!==count($ids)
      || !in_array($batch['intent'],['review','direct'],true) || !empty($batch['undo']))
    throw new DomainException('Сначала выберите объявления для обновления цен.');
  $meta=setting_raw('avito_feed');
  $file=shop_av_path('avito-feed.xml');
  if (!is_file($file) || hash_file('sha256',$file)!==($meta['checksum']??null))
    throw new AvitoBuildBusy('Не удалось сверить последнюю выгрузку.');
  $current=$batch['price_read']??setting_raw('avito_live_prices')??[];
  if (isset($current['account']) && $current['account']!==avito_selection_account())
    throw new AvitoBuildBusy('Кабинет Авито изменился. Выберите товары заново.');
  $skipped=[];
  $cat=avito_catalog($ids,true);
  $plan=avito_price_batch_plan($cat,$batch,avito_settings(),$skipped);
  $digest=hash('sha256',serialize([avito_selection_account(),$meta['checksum'],$ids,$plan,$skipped]));
  if ($batch['intent']==='review') {
    return ['price_plan'=>$plan,'problems'=>$skipped,'skipped'=>count($skipped),'digest'=>$digest,'picked_hash'=>$digest,
      'other_changes'=>0,'removed'=>0,'count'=>count($plan),'price_at'=>$current['at']??0];
  }
  if (!hash_equals($digest,(string)($batch['digest']??'')))
    throw new AvitoSelectionChanged('Цена, источник или список объявлений изменились. Проверьте выбор заново.');
  $targets=avito_price_direct_targets($plan,$current);
  foreach ($targets as $key=>$target) $targets[$key][5]=$plan[$target[0]]['before'][0];
  $token=bin2hex(random_bytes(24));
  setting_save('avito_price_operation',$token);
  return ['changes'=>['added'=>0,'changed'=>0,'removed'=>0],'count'=>count($targets),'retained'=>0,
    'checksum'=>$meta['checksum'],'direct'=>['token'=>$token,'remaining'=>$targets,'price_read'=>$batch['price_read']??null]];
}
