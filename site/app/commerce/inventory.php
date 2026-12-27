<?php
if(!defined('AVTOM'))exit;

const CM_INVENTORY_TTL=900;
const CM_INVENTORY_LIMIT=40;
function cm_inventory_id($n):int {
    cm_require((is_int($n)||is_string($n))&&(int)$n>0&&(string)(int)$n===(string)$n,
        'Проверьте числовой ID склада, кампании или товара в настройках магазина.');
    return (int)$n;
}
function cm_inventory_number($n):int {
    cm_require(is_int($n)&&$n>=0&&$n<=2000000000,'Площадка не подтвердила доступное количество.');
    return $n;
}
function cm_inventory_list($rows):array {
    cm_require(is_array($rows)&&array_is_list($rows),'Не удалось прочитать список остатков.');
    return $rows;
}
function cm_inventory_context(string $channel):array {
    cm_require(isset(cm_wh_channels()[$channel]),'Выберите действующий магазин.');
    [$market,$shop]=explode('.',$channel);$shop=(int)$shop;
    cm_conn_read(true);
    $cfg=cm_feed($market,$shop);
    $location=$market==='avito'?'':(string)cm_inventory_id($cfg[$market==='ym'?'campaign':'warehouse']??0);
    $key=($shop?"shop.$shop.":'').($market==='avito'?'avito':'mp_api');
    unset($GLOBALS['avtom_settings_cache'][$key]);
    $a=setting_global($key)?:[];
    $credentials=match($market){
        'wb'=>[$a['wb_token']??''],
        'ozon'=>[$a['ozon_client_id']??'',$a['ozon_api_key']??''],
        'ym'=>[$a['ymarket_business_id']??'',$a['ymarket_token']??''],
        'avito'=>[$a['client_id']??'',$a['secret']??'',$shop?'':cfg('avito_client_id'),$shop?'':cfg('avito_client_secret')]};
    $stamp=$market==='ym'?q_val('SELECT stamp FROM cm_inventory_route WHERE shop=?',[$shop]):null;
    $identity=hash('sha256',cm_json([$channel,$location,$credentials,$stamp]));
    $enabled=!empty($cfg['stock']);
    return compact('market','shop','channel','location','identity','enabled');
}
function cm_inventory_scope(array $c,array $r):string {
    return hash('sha256',cm_json([$c['identity'],$r['id'],$r['product'],$r['sku'],$r['remote'],$r['warehouse'],
        $r['binding_rev'],$r['revision'],$r['qty'],$r['buffer']]));
}
function cm_inventory_select(array $c,array $ids):array {
    cm_require($ids&&count($ids)<=CM_INVENTORY_LIMIT,'Отметьте от 1 до 40 привязок одного магазина.');
    $items=[];
    foreach($ids as $key=>$rev){
        $id=cm_int($key,1,2147483647);
        $r=q_one('SELECT l.*,s.revision,s.qty,s.buffer,p.sku FROM cm_link l JOIN products p ON p.id=l.product
            JOIN cm_sale_stock s ON s.product=l.product WHERE l.id=? AND l.market=? AND l.shop=? AND l.enabled=1',[$id,$c['market'],$c['shop']]);
        cm_require($r&&!isset($items[$id])&&$r['revision']>0&&$r['binding_rev']===cm_int($rev,1,2147483647),
            'Привязка изменилась, отключена или принадлежит другому магазину. Обновите список.');
        cm_link_values($r['market'],$r['shop'],$r['remote'],$r['warehouse']);
        cm_require($r['warehouse']===$c['location'],'Склад или кампания не совпадают с настройками магазина.');
        if(in_array($c['market'],['wb','avito'],true))
            cm_require((string)(int)$r['remote']===$r['remote'],'Проверьте числовой идентификатор товара.');
        $r['site']=max(0,$r['qty']-$r['buffer']);
        $r['scope']=cm_inventory_scope($c,$r);
        $items[$id]=$r;
    }
    ksort($items);
    if($c['market']==='avito'){
        $prev=$GLOBALS['integration_shop']??[];
        try{
            shop_select('avito',$c['shop']);
            foreach($items as $r){
                $ad=q_one('SELECT * FROM avito_items WHERE product_id=? AND avito_id=?',[$r['product'],$r['remote']]);
                cm_require($ad&&$ad['avito_status']==='active'&&!$ad['excluded'],'Обновите статус и привязку объявления Авито.');
            }
        }finally{$GLOBALS['integration_shop']=$prev;avito_catalog_reset();}
    }
    return $items;
}
// The campaign ID in cm_link is not the physical warehouse ID. Verify both on every read.
function cm_inventory_ym_target(array $c,array $input):array {
    $campaign=(int)$c['location'];
    $mode=$input['mode']??'';
    cm_require(in_array($mode,['group','single'],true),'Укажите тип склада Маркета.');
    if($mode==='single'){
        $warehouse=cm_inventory_id($input['warehouse']??0);
        $r=cm_api('ym',$c['shop'],'POST','/v3/businesses/{business}/warehouses',['warehouseIds'=>[$warehouse]]);
    }else{
        $r=cm_api('ym',$c['shop'],'POST','/v2/businesses/{business}/warehouses',['campaignIds'=>[$campaign]]);
    }
    $rows=cm_inventory_list($r['result']['warehouses']??null);
    cm_require(($r['status']??'')==='OK'&&count($rows)===1&&empty($r['result']['paging']['nextPageToken']),
        'Маркет не подтвердил единственный склад. Сверьте тип склада и кампанию.');
    $w=$rows[0];
    if($mode==='single'){
        cm_require(($w['id']??0)===$warehouse,'Маркет вернул другой склад.');
        $matches=array_filter(cm_inventory_list($w['models']??null),fn($m)=>($m['campaignId']??null)===$campaign
            &&($m['placementType']??'')==='FBS'&&($m['apiAvailability']??'')==='AVAILABLE');
        cm_require(count($matches)===1,'Склад не подтверждён для этой кампании FBS или отключён доступ.');
        return compact('mode','warehouse','campaign');
    }
    cm_require(($w['campaignId']??0)===$campaign,'Группа складов привязана к другой кампании.');
    $warehouse=cm_inventory_id($w['id']??0);
    $group=cm_inventory_id($w['groupInfo']['id']??0);
    return compact('mode','warehouse','campaign','group');
}
function cm_inventory_ym_read(array $c,array $keys,array $input):array {
    $target=cm_inventory_ym_target($c,$input);
    $single=$target['mode']==='single';
    $body=['offerIds'=>$keys];
    if($single)$body['partnerWarehouseId']=$target['warehouse'];
    $r=cm_api('ym',$c['shop'],'POST',$single?'/v3/businesses/{business}/offers/stocks':'/v2/campaigns/{campaign}/offers/stocks',$body);
    cm_require(($r['status']??'')==='OK'&&empty($r['result']['paging']['nextPageToken']),'Маркет вернул неполные остатки.');
    if($single){
        cm_require(($r['result']['partnerWarehouseId']??0)===$target['warehouse'],'Маркет сообщил количество для другого склада.');
        $source=$r['result'];
    }else{
        $rows=cm_inventory_list($r['result']['warehouses']??null);
        $matches=array_filter($rows,fn($w)=>($w['warehouseId']??0)===$target['warehouse']);
        cm_require(count($matches)===1,'Не удалось отличить склад продавца от склада возвратов.');
        $source=reset($matches);
    }
    $out=[];
    foreach(cm_inventory_list($source['offers']??null) as $row){
        $id=$row['offerId']??null;
        cm_require(in_array($id,$keys,true)&&!isset($out[$id]),'Маркет вернул чужой или повторный артикул.');
        $available=array_filter(cm_inventory_list($row['stocks']??null),fn($s)=>($s['type']??'')==='AVAILABLE');
        cm_require(count($available)<=1,'Маркет вернул противоречивые данные.');
        $out[$id]=['actual'=>$available?cm_inventory_number(reset($available)['count']??null):null,'target'=>$target];
    }
    return $out;
}
function cm_inventory_read(array $c,array $items,array $input):array {
    $market=$c['market'];$shop=$c['shop'];$warehouse=(int)$c['location'];
    $keys=array_column($items,'remote');
    $out=[];
    if($market==='ym')return cm_inventory_ym_read($c,$keys,$input);
    if($market==='wb'){
        $r=cm_api('wb',$shop,'POST',"/api/v3/stocks/$warehouse",['chrtIds'=>array_map('intval',$keys)]);
        foreach(cm_inventory_list($r['stocks']??null) as $row){
            $id=$row['chrtId']??null;
            cm_require(is_int($id)&&in_array((string)$id,$keys,true)&&!isset($out[$id]),'WB вернул чужой или повторный номер варианта.');
            $out[$id]=['actual'=>cm_inventory_number($row['amount']??null),'target'=>compact('warehouse')];
        }
    }elseif($market==='ozon'){
        $cursor='';$seen=[];
        do{
            $r=cm_api($market,$shop,'POST','/v2/product/info/stocks-by-warehouse/fbs',['offer_id'=>$keys,'cursor'=>$cursor,'limit'=>1000]);
            foreach(cm_inventory_list($r['products']??null) as $row){
                $id=$row['offer_id']??null;
                cm_require(in_array($id,$keys,true),'Ozon вернул другой артикул.');
                if(($row['warehouse_id']??null)!==$warehouse)continue;
                cm_require(!isset($out[$id]),'Ozon вернул несколько записей товара на одном складе.');
                $product_id=cm_inventory_id($row['product_id']??0);
                $out[$id]=['actual'=>cm_inventory_number($row['free_stock']??null),'target'=>compact('warehouse','product_id')];
            }
            cm_require(is_bool($r['has_next']??null),'Ozon не подтвердил окончание списка.');
            if(!$r['has_next'])break;
            $cursor=$r['cursor']??null;
            cm_require(is_string($cursor)&&$cursor!==''&&!isset($seen[$cursor])&&count($seen)<10,
                'Проверьте страницы Ozon. Повторите чтение для меньшего числа товаров.');
            $seen[$cursor]=true;
        }while(true);
    }else{
        $ads=array_fill_keys(array_map('intval',$keys),true);
        $rows=avito_stock_read($ads,static function($verb,$path,$opts)use($shop){
            cm_require($verb==='POST'&&$path==='/stock-management/1/info','Допустимо только чтение остатков Авито.');
            $reply=cm_api('avito',$shop,$verb,$path,$opts['json']);
            cm_inventory_list($reply['stocks']??null);
            return $reply;
        });
        foreach($rows as $id=>$row){
            $count=cm_inventory_number($row['quantity']);
            if($row['unlimited']||$row['out']!==($count===0))continue;
            $out[$id]=['actual'=>$count,'target'=>['ad'=>$id,'multiple'=>$row['multiple']]];
        }
    }
    return $out;
}

// Claim the rows together. A failed or interrupted read invalidates the previous comparison.
function cm_inventory_compare(string $channel,array $ids,array $input,string $actor):array {
    [$context,$items]=cm_tx(function()use($channel,$ids){
        $context=cm_inventory_context($channel);$items=cm_inventory_select($context,$ids);
        foreach($items as $id=>$r){
            $previous=q_one('SELECT i.*,j.state FROM cm_inventory i LEFT JOIN cm_job j ON j.uniq=i.job WHERE i.id=?',[$id]);
            cm_require(!$previous||($previous['checked']!==null||$previous['started']<time()-180)
                &&!in_array($previous['state'],['pending','running','retry'],true),
                'Идёт чтение или отправка. Обновите страницу после выполнения.');
        }
        foreach($items as $id=>$r){
            $stamp=cm_id();
            $items[$id]['stamp']=$stamp;
            q('INSERT OR REPLACE INTO cm_inventory(id,stamp,scope,revision,started,site) VALUES(?,?,?,?,?,?)',
                [$id,$stamp,$r['scope'],$r['revision'],time(),$r['site']]);
        }
        return [$context,$items];
    });
    try{
        $observed=cm_inventory_read($context,$items,$input);
        return cm_tx(function()use($items,$observed,$ids,$channel,$actor){
            $fresh=cm_inventory_select(cm_inventory_context($channel),$ids);
            $different=$unknown=0;
            foreach($items as $id=>$r){
                $v=$observed[$r['remote']]??null;
                $actual=$v['actual']??null;
                $error=$actual===null?'Нет однозначного количества. Проверьте склад и товар в кабинете.':'';
                if($error!=='')$unknown++;
                elseif($actual!==$r['site'])$different++;
                cm_require($fresh[$id]['scope']===$r['scope']&&q('UPDATE cm_inventory SET checked=?,actual=?,target=?,error=? WHERE id=? AND stamp=?',
                    [time(),$actual,cm_json($v['target']??[]),$error,$id,$r['stamp']])->rowCount(),
                    'Во время проверки изменились настройки или остаток. Повторите чтение.');
            }
            cm_log('Сверка остатков',$channel.' · позиций '.count($items).' · расхождений '.$different.' · без данных '.$unknown,$actor);
            return ['text'=>'Проверено '.count($items).' · расхождений '.$different.' · без данных '.$unknown.'. Остатки не изменены.'];
        });
    }catch(Throwable $e){
        $error=cm_safe($e);
        foreach($items as $r)q('UPDATE cm_inventory SET checked=?,error=?,actual=NULL WHERE id=? AND stamp=?',
            [time(),$error,$r['id'],$r['stamp']]);
        throw new DomainException($error);
    }
}
function cm_inventory_plan(string $channel,array $ids):array {
    $c=cm_inventory_context($channel);
    cm_require($c['enabled'],'Передача остатков отключена. Проверьте настройки магазина.');
    $items=cm_inventory_select($c,$ids);
    $target=null;$group=false;
    if($c['market']==='ym')$saved=cm_inventory_route($c['shop'],(int)$c['location']);
    foreach($items as $id=>$r){
        cm_stock_guard_allow($r['product'],$r['site']);
        $s=q_one('SELECT * FROM cm_inventory WHERE id=?',[$id]);
        cm_require($s&&$s['checked']>=time()-CM_INVENTORY_TTL&&$s['scope']===$r['scope']&&$s['actual']!==null
            &&$s['actual']!==$r['site']&&$s['error']===''&&$s['job']===null,
            'Для каждой выбранной позиции нужна свежая сверка с расхождением. Обновите список и повторите чтение.');
        cm_require(!q_val("SELECT id FROM cm_job WHERE kind='stock' AND state IN ('pending','retry','running')
            AND json_extract(payload,'$.link')=?+0 AND json_extract(payload,'$.revision')=?+0",[$id,$r['revision']]),
            'Для выбранного товара уже ожидается отправка. Проверьте очередь.');
        $route=json_decode($s['target'],true,16,JSON_THROW_ON_ERROR);
        if($c['market']==='ym'){
            cm_require(!$target||$target===$route,'Выберите один склад Маркета. Повторите чтение для всех выбранных товаров.');
            $group=$route['mode']==='group';
            cm_require($saved&&($saved['target']===$route||($saved['target']['mode']==='legacy'&&$group)),
                'Подтвердите этот склад в настройках передачи Маркета и повторите чтение.');
        }
        $target=$route;
        $items[$id]+=array_intersect_key($s,array_flip(['stamp','actual','checked']))+['target'=>$route];
    }
    return compact('channel','items','group');
}
function cm_inventory_confirm(array $v,string $actor):array {
    $review=$_SESSION['cm_inventory']??null;
    cm_require($review&&$review['actor']===$actor&&is_string($v['token']??null)&&hash_equals($review['token'],$v['token'])
        &&$review['created']>=time()-300,'Предпросмотр устарел. Выберите позиции заново.');
    cm_require(cm_conn_tick($v,'confirm')&&(!$review['group']||cm_conn_tick($v,'group_ok')),
        'Подтвердите отправку выбранных остатков и проверьте склад.');
    unset($_SESSION['cm_inventory']);
    $channel=$review['channel'];$ids=$review['ids'];
    $plan=cm_inventory_plan($channel,$ids);
    cm_require(hash_equals($review['digest'],hash('sha256',cm_json($plan))),'Сверка изменилась. Повторите предпросмотр.');
    $items=$plan['items'];
    $first=reset($items);
    $fresh=cm_inventory_read(cm_inventory_context($channel),$items,$first['target']);
    foreach($items as $r){
        $v=$fresh[$r['remote']]??[];
        cm_require(($v['actual']??null)===$r['actual']&&$v['target']===$r['target'],
            'На площадке изменились остатки или склад. Обновите сверку.');
    }
    return cm_tx(function()use($ids,$plan,$channel,$actor){
        cm_require(cm_inventory_plan($channel,$ids)===$plan,'За время проверки изменились данные. Повторите сверку.');
        foreach($plan['items'] as $id=>$r){
            $uniq='inventory:'.$id.':'.$r['stamp'];
            $payload=['link'=>$id,'revision'=>$r['revision'],'inventory'=>$r['stamp'],'target'=>$r['target']];
            cm_queue('stock',$uniq,$payload);
            q('UPDATE cm_inventory SET job=? WHERE id=?',[$uniq,$id]);
            cm_log('Повторная передача остатка',$channel.' · '.$r['sku'].' · '.$r['actual'].' → '.$r['site'].' шт.',$actor);
        }
        return ['text'=>'В очередь добавлено '.count($ids).'. После выполнения повторите чтение для проверки результата.'];
    });
}
function cm_inventory_action(array $v,string $actor):array {
    cm_require(is_owner(),'Сверка остатков доступна владельцу.');
    if(in_array($v['task']??'',['inventory_route','inventory_route_confirm'],true))return cm_inventory_choose_route($v,$actor);
    if(($v['task']??'')==='inventory_confirm')return cm_inventory_confirm($v,$actor);
    cm_require(($v['task']??'')==='inventory_select'&&is_array($v['ids']??null),'Отметьте привязки для сверки.');
    $channel=cm_text($v['channel']??'',40);$ids=$v['ids'];
    if(($v['operation']??'')==='read')return cm_inventory_compare($channel,$ids,$v,$actor);
    cm_require(($v['operation']??'')==='preview','Выберите действие.');
    $plan=cm_inventory_plan($channel,$ids);$token=cm_id();
    $_SESSION['cm_inventory']=compact('channel','ids','actor','token')+
        ['group'=>$plan['group'],'digest'=>hash('sha256',cm_json($plan)),'created'=>time()];
    return ['inventory'=>$plan,'token'=>$token];
}
// Only jobs originating in the reviewed comparison use this guard. Never hold a writer lock during HTTP.
function cm_inventory_guard(array $job,array $link):bool {
    $channel=$link['market'].'.'.$link['shop'];$id=$link['id'];
    $ids=[$id=>$link['binding_rev']];
    $c=cm_inventory_context($channel);
    $s=q_one('SELECT * FROM cm_inventory WHERE id=? AND stamp=? AND job=?',[$id,$job['inventory'],'inventory:'.$id.':'.$job['inventory']]);
    if(!$s||!$c['enabled']||$s['checked']<time()-CM_INVENTORY_TTL||$s['scope']!==cm_inventory_scope($c,$link)
        ||($job['target']??null)!==json_decode($s['target'],true))return false;
    $items=cm_inventory_select($c,$ids);
    if($items[$id]['scope']!==$s['scope'])return false;
    $fresh=cm_inventory_read($c,$items,$job['target'])[$link['remote']]??null;
    if(($fresh['actual']??null)!==$s['actual']||($fresh['target']??null)!==$job['target'])return false;
    $now=cm_inventory_context($channel);
    return $now['enabled']&&cm_inventory_select($now,$ids)[$id]['scope']===$s['scope'];
}
function cm_inventory_send_ym(array $job,array $l):bool {
    $target=$job['target'];$single=$target['mode']==='single';
    $offer=['offerId'=>$l['remote'],'count'=>max(0,$l['qty']-$l['buffer']),'updatedAt'=>gmdate('c')];
    if($single)$offer['partnerWarehouseId']=$target['warehouse'];
    else $offer['campaignId']=$target['campaign'];
    $r=cm_api('ym',$l['shop'],'POST','/v4/businesses/{business}/offers/stocks/update',['offers'=>[$offer]]);
    cm_require(($r['status']??'')==='OK'&&is_array($r['result']??null)&&empty($r['result']['rejectedOffers']),
        'Маркет не принял остаток. Сверьте магазин, склад и предложение.');
    return true;
}

// Read only the local business ID. The migration must not call a marketplace or initialize credentials.
function cm_inventory_business(int $shop):int {
    $key=$shop?"shop.$shop.mp_api":'mp_api';
    unset($GLOBALS['avtom_settings_cache'][$key]);
    $business=setting_global($key)['ymarket_business_id']??'';
    cm_require(is_scalar($business)&&!is_bool($business)&&preg_match('/^[1-9]\d{0,15}$/D',(string)$business),
        'Укажите ID кабинета Маркета в подключениях.');
    return (int)$business;
}
function cm_inventory_upgrade():void {
    try{
        cm_conn_read(true);
        $channels=cm_cfg('channels',[]);
        cm_require(is_array($channels),'Проверьте настройки каналов.');
    }catch(Throwable $e){
        cm_log('Проверьте склады Маркета','Настройки недоступны при обновлении. Подтвердите склад вручную.');
        return;
    }
    foreach($channels as $key=>$entry){
        if(!preg_match('/^ym\.(0|[1-9]\d*)$/D',(string)$key,$match)||empty($entry['stock']))continue;
        $shop=(int)$match[1];
        try{
            cm_scope('ym',$shop);
            $campaign=cm_inventory_id($entry['campaign']??0);
            $business=cm_inventory_business($shop);
        }catch(Throwable $e){
            cm_log('Проверьте склад Маркета',$key.' · при обновлении не удалось сопоставить кампанию и кабинет.');
            continue;
        }
        q('INSERT OR IGNORE INTO cm_inventory_route(shop,business,campaign,stamp,target,actor,updated) VALUES(?,?,?,?,?,?,?)',
            [$shop,$business,$campaign,cm_id(),cm_json(['mode'=>'legacy','campaign'=>$campaign]),'Настройки до обновления',time()]);
    }
}
function cm_inventory_route(int $shop,int $campaign):?array {
    $row=q_one('SELECT * FROM cm_inventory_route WHERE shop=? AND campaign=?',[$shop,$campaign]);
    if(!$row||cm_inventory_business($shop)!==$row['business'])return null;
    $row['target']=json_decode($row['target'],true,12,JSON_THROW_ON_ERROR);
    return $row;
}
// Called inside the settings transaction. A switch of campaign must never retarget pending jobs.
function cm_inventory_require_ym(int $shop,array $old,array $next):void {
    $campaign=(int)($next['campaign']??0);
    $changed=(int)($old['campaign']??0)!==$campaign;
    if(!empty($next['stock'])){
        $route=cm_inventory_route($shop,$campaign);
        cm_require(!$changed&&$route&&($route['target']['mode']!=='legacy'||!empty($old['stock'])),
            'Сначала сохраните кампанию без передачи остатков. В «Сверить остатки» проверьте и подтвердите склад Маркета.');
    }elseif($changed){
        q('DELETE FROM cm_inventory_route WHERE shop=?',[$shop]);
    }elseif(!empty($old['stock'])){
        q("DELETE FROM cm_inventory_route WHERE shop=? AND json_extract(target,'$.mode')='legacy'",[$shop]);
        q('UPDATE cm_inventory_route SET stamp=? WHERE shop=?',[cm_id(),$shop]);
    }
}

function cm_inventory_choose_route(array $v,string $actor):array {
    if($v['task']==='inventory_route'){
        $channel=cm_text($v['channel']??'',30);
        $context=cm_inventory_context($channel);
        cm_require($context['market']==='ym','Выберите магазин Яндекс Маркета.');
        $business=cm_inventory_business($context['shop']);
        $target=cm_inventory_ym_target($context,$v);
        $token=cm_id();
        $_SESSION['cm_route']=compact('actor','context','business','target','token')+['created'=>time()];
        return ['route'=>compact('context','business','target','token')];
    }
    $p=$_SESSION['cm_route']??null;
    cm_require($p&&$p['actor']===$actor&&is_string($v['token']??null)&&hash_equals($p['token'],$v['token'])
        &&$p['created']>=time()-300,'Проверка склада устарела. Запросите данные заново.');
    $context=$p['context'];$channel=$context['channel'];$target=$p['target'];
    cm_require(cm_conn_tick($v,'confirm')&&($target['mode']!=='group'||cm_conn_tick($v,'group_ok'))
        &&(!$context['enabled']||cm_conn_tick($v,'active_ok')),'Подтвердите склад и условия передачи остатков.');
    unset($_SESSION['cm_route']);
    cm_require(cm_inventory_context($channel)===$context&&cm_inventory_ym_target($context,$target)===$target,
        'Кабинет, кампания или склад изменились. Повторите проверку.');
    return cm_tx(function()use($context,$channel,$target,$p,$actor){
        cm_require(cm_inventory_context($channel)===$context,'Настройки изменились. Проверьте склад заново.');
        q('INSERT OR REPLACE INTO cm_inventory_route(shop,business,campaign,stamp,target,actor,updated) VALUES(?,?,?,?,?,?,?)',
            [$context['shop'],$p['business'],$target['campaign'],cm_id(),cm_json($target),$actor,time()]);
        cm_log('Подтверждён склад Маркета',$channel.' · кабинет '.$p['business'].' · кампания '.$target['campaign'].
            ' · склад '.$target['warehouse'].(isset($target['group'])?' · группа '.$target['group']:''),$actor);
        return ['text'=>'Склад подтверждён для новых заданий. Проверьте включение передачи в настройках магазина.'];
    });
}
// Invalid or incomplete configuration must not block an order reservation.
// Such a job cannot become eligible merely by activating another account later.
function cm_inventory_route_stamp(array $link):string {
    $shop=$link['shop'];$campaign=(int)$link['warehouse'];
    $cfg=cm_cfg('channels',[])["ym.$shop"]??[];
    if(empty($cfg['stock'])||($cfg['campaign']??0)!=$campaign)return 'disabled';
    try{return cm_inventory_route($shop,$campaign)['stamp']??'unverified';}
    catch(DomainException $e){return 'unverified';}
}
function cm_inventory_regular_ym(array $job,array $link,string $scope):bool {
    $shop=$link['shop'];$campaign=(int)$link['warehouse'];
    $route=cm_inventory_route($shop,$campaign);
    if(!$route)throw new DomainException('Подтвердите склад Маркета для этого кабинета в разделе «Сверить остатки».');
    $target=$route['target'];
    // A pre-upgrade job contains no stamp. It may only use its original legacy channel.
    if(!array_key_exists('ym_route',$job)){
        if($target['mode']!=='legacy')return false;
    }elseif($job['ym_route']!==$route['stamp'])return false;
    if($target['mode']==='legacy'){
        cm_api('ym',$shop,'PUT','/v2/campaigns/{campaign}/offers/stocks',
            ['skus'=>[['sku'=>$link['remote'],'items'=>[['count'=>max(0,$link['qty']-$link['buffer']),'updatedAt'=>gmdate('c')]]]]]);
        return true;
    }
    $channel="ym.$shop";$context=cm_inventory_context($channel);
    if(!$context['enabled']||$context['location']!==$link['warehouse'])return false;
    cm_require(cm_inventory_ym_target($context,$target)===$target,
        'Маркет сообщил другой склад или группу. Повторите проверку в разделе «Сверить остатки».');
    $latest=cm_inventory_context($channel);
    if($latest!==$context||cm_inventory_route_stamp($link)!==$route['stamp'])return false;
    $fresh=cm_inventory_select($latest,[$link['id']=>$link['binding_rev']])[$link['id']];
    if($fresh['scope']!==cm_inventory_scope($context,$link))return false;
    if(!cm_stock_guard_check($job,$link,$scope))return false;
    return cm_inventory_send_ym(compact('target'),$link);
}
