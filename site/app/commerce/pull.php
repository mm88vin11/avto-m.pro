<?php
if (!defined('AVTOM')) exit;

/** Each order reserves once. Terminal events never reopen a sale. Source timestamps are seconds. */
function cm_external_order(string $m,int $s,array $event,?string $accepted=null):int {
    cm_scope($m,$s);
    $remote=cm_text($event['id']??'');
    $state=$event['state']??'';
    $version=cm_int($event['version']??0,1,4102444800);
    cm_require(empty($event['issue']),'Заказ '.$remote.' · '.($event['issue']??'').' Повторите импорт.');
    cm_require(isset(CM_STATE[$state]),'Проверьте статус заказа площадки.');
    return cm_tx(function()use($event,$m,$s,$state,$version,$remote,$accepted){
        $old=q_one('SELECT * FROM cm_order WHERE market=? AND shop=? AND remote=?',[$m,$s,$remote]);
        if($old){
            $id=$old['id'];
            if($old['version']>$version)return $id;
            $terminal=in_array($old['state'],['cancelled','done'],true);
            if($terminal&&($m!=='wb'||empty($event['rid'])))return $id;
            $route=cm_dispatch_route($old);
            // A late WB settlement ID can still reconcile a closed sale in its original shop.
            if($terminal){
                if($route['same'])cm_report_identify($id,$m,$s,$event);
                return $id;
            }
            cm_require(!$route['row']||$route['same'],'Кабинет, склад или привязки изменились. Подтвердите исходный склад в заказе №'.$id.'.');
            cm_report_identify($id,$m,$s,$event);
            // Some cancellation notices contain only an order number. When lines are supplied,
            // they must still identify exactly the original seller stock and quantities.
            if($state!=='cancelled'||!empty($event['items'])){
                $before=q_all('SELECT product,SUM(qty) qty FROM cm_line WHERE sale=? GROUP BY product ORDER BY product',[$id]);
                $after=[];
                foreach(cm_external_lines($m,$s,$event) as $l)$after[$l['product']]=($after[$l['product']]??0)+$l['qty'];
                ksort($after);
                cm_require($after===array_column($before,'qty','product'),'Состав заказа изменился. Сверьте резерв и новую комплектацию.');
            }
            if($state==='cancelled'){
                cm_require($old['state']!=='shipped','Заказ отменён после отгрузки. Проверьте фактический возврат.');
                cm_cancel($old,CM_MARKETS[$m]);
            }else{
                $rank=array_flip(array_keys(CM_STATE));
                if($rank[$state]>$rank[$old['state']])q_upd('cm_order',['state'=>$state,'updated'=>time()],$id);
            }
            q_upd('cm_order',['version'=>$version],$id);
            return $id;
        }
        // WB assembly IDs and FBO srids use different namespaces. Compare rid to srid.
        $fbo=$m==='wb'?cm_text($event['rid']??'',250,true):$remote;
        if($fbo!==''&&in_array($m,['wb','ozon','ym'],true))
            cm_require(!q_val('SELECT id FROM cm_fbo WHERE market=? AND shop=? AND remote=?',[$m,$s,$fbo]),
                'Заказ '.$remote.' уже есть среди продаж со склада площадки. Сверьте схему отгрузки. Резерв не создан.');
        $lines=cm_external_lines($m,$s,$event);
        if($state!=='cancelled')cm_package_external($lines,$m,$s,$event,$accepted);
        $total=0;foreach($lines as $l)$total+=$l['qty']*$l['price'];
        $id=q_ins('cm_order',compact('remote','state','version','total')+['market'=>$m,'shop'=>$s,'payment'=>'external','method'=>'market',
            'delivery'=>'market','address'=>'','subtotal'=>$total,'created'=>$event['created'],'updated'=>time()]);
        cm_report_identify($id,$m,$s,$event);
        foreach($lines as $line){
            $row=q_ins('cm_line',$line+['sale'=>$id]);
            if($state!=='cancelled')cm_package_reserve($row,$line,$id,CM_MARKETS[$m],true);
        }
        cm_dispatch_capture($id,$event);
        return $id;
    });
}
function cm_external_lines(string $m,int $s,array $event):array {
    $lines=[];$warehouse=null;
    foreach($event['items']??[] as $item){
        $link=q_one('SELECT * FROM cm_link WHERE market=? AND shop=? AND remote=?',[$m,$s,cm_text($item['remote']??'')]);
        cm_require($link&&(!isset($item['warehouse'])||(string)$item['warehouse']===$link['warehouse']),'Заказ '.$event['id'].' — проверьте склад и привязку '.$item['remote'].' в разделе «Остатки».');
        $warehouse??=$link['warehouse'];
        cm_require($warehouse===$link['warehouse'],'В заказе несколько складов. Сверьте состав отправлений по каждому складу.');
        cm_link_location($m,$s,$warehouse,false);
        $p=cm_item($link['product']);
        $lines[]=['product'=>$p['id'],'sku'=>$p['sku'],'title'=>$p['name'],'qty'=>cm_int($item['qty'],1,1000000),'price'=>cm_int($item['price'],0,1000000000)];
    }
    cm_require($lines,'Площадка не вернула позиции.');
    return $lines;
}
// Market returns a total per offer. Allocate remainder kopecks to individual units.
function cm_market_amount(string $remote,int $warehouse,int $count,int $sum):array {
    $base=intdiv($sum,$count);$remainder=$sum%$count;
    $rows=[compact('remote','warehouse')+['qty'=>$count-$remainder,'price'=>$base]];
    if($remainder)$rows[]=compact('remote','warehouse')+['qty'=>$remainder,'price'=>$base+1];
    return $rows;
}
function cm_replay_order(array $data,?string $accepted=null):bool {
    $market=$data['market'];$shop=$data['shop'];$event=$data['event'];
    return cm_tx(function()use($market,$shop,$event,$accepted,$data){
        cm_conn_read(true);
        $cfg=cm_cfg('channels',[])["$market.$shop"]??[];
        $since=(int)($cfg['since']??0);
        $match=$market==='ym'?($cfg['campaign']??null):($cfg['warehouse']??null);
        $existing=q_val('SELECT id FROM cm_order WHERE market=? AND shop=? AND remote=?',[$market,$shop,$event['id']]);
        $reason='';
        if(empty($cfg['order']))$reason='Импорт заказов выключен';
        elseif(!$since||$since>time())$reason='Нет действующей даты сверки';
        elseif(!$existing&&($event['created']??0)<$since)$reason='Заказ создан до сверки склада';
        elseif(!$existing&&$match!==null){
            foreach($event['items'] as $item)if(isset($item['warehouse'])&&(string)$item['warehouse']!==(string)$match)$reason='Магазин перешёл на другой склад';
        }
        if($reason!==''){
            cm_log('Пропущен повтор заказа',"$market · $shop · ".$event['id'].' · '.$reason);
            return false;
        }
        // The original seller and warehouse must still own this event. Legacy kit
        // reviews have their own owner-confirmed, live account and stock snapshot.
        if(isset($data['scope'])||$accepted===null)cm_order_stream_require($market,$shop,$data['scope']??'');
        $latest=q_val("SELECT payload FROM cm_job WHERE uniq=? AND kind='order'",["order:$market:$shop:".$event['id']]);
        if($latest!==null&&json_decode($latest,true,40,JSON_THROW_ON_ERROR)!==$data)return false;
        cm_external_order($market,$shop,$event,$accepted);
        return true;
    });
}
// Only known, business-relevant statuses are allowed to reserve physical stock.
// A returned parcel never replenishes inventory before physical confirmation.
function cm_order_state(string $market,array $o,array $st):?string {
    $state=$o['status']??'';
    $unknown='Неизвестный статус. Сверьте заказ в магазине и передайте его номер специалисту.';
    $returned='Проверьте возврат в кабинете площадки. До приёмки товар не добавлен в остаток.';
    return match($market){
        'wb'=>match($st['wbStatus']??''){
            'sold'=>'done',
            'canceled','declined_by_client','canceled_by_missed_call'=>'cancelled',
            'canceled_by_client','defect','canceled_by_carrier'=>throw new DomainException($returned),
            'sorted','ready_for_pickup','accepted_by_carrier','sent_to_carrier'=>'shipped',
            'waiting'=>match($st['supplierStatus']??'new'){
                'new'=>'new','confirm'=>'packing','complete'=>'shipped','cancel'=>'cancelled',
                'cancel_carrier'=>throw new DomainException($returned),
                default=>throw new DomainException($unknown)},
            default=>throw new DomainException($unknown)},
        'ozon'=>match($state){
            'cancelled','cancelled_from_split_pending'=>'cancelled','delivered'=>'done',
            'delivering','driver_pickup','acceptance_in_progress'=>'shipped',
            'awaiting_approve','awaiting_deliver','awaiting_packaging','awaiting_registration','awaiting_verification'=>'new',
            'arbitration','client_arbitration','not_accepted'=>throw new DomainException('Сверьте отгрузку и статус отправления в Ozon. Остаток не изменён.'),
            default=>throw new DomainException($unknown)},
        'ym'=>match($state){
            'PLACING','RESERVED','UNPAID'=>null,
            'PROCESSING','PENDING'=>'new','CANCELLED'=>'cancelled','DELIVERED'=>'done','DELIVERY','PICKUP'=>'shipped',
            'PARTIALLY_RETURNED','RETURNED'=>throw new DomainException($returned),
            default=>throw new DomainException($unknown)},
        'avito'=>match($state){
            'canceled','cancelled'=>'cancelled','delivered','closed'=>'done','in_transit','on_return','in_dispute'=>'shipped',
            'confirming','on_confirmation','on_approval','on_packing','ready_to_ship'=>'new',
            default=>throw new DomainException($unknown)}
    };
}
function cm_order_key($key):string {
    cm_require(is_int($key)||is_string($key),'Площадка не передала идентификатор товара.');
    return cm_text($key,100);
}
function cm_order_items(string $market,array $o,?int $campaign,string $state):array {
    $items=[];
    if($market==='wb'){
        if($state==='cancelled'&&!isset($o['chrtId']))return [];
        $price=cm_int($o['convertedPrice']??$o['price']??'',0,1000000000);
        return [['remote'=>cm_order_key($o['chrtId']??''),'warehouse'=>$o['warehouseId']??null,'qty'=>1,'price'=>$price]];
    }
    $list=$o[$market==='ozon'?'products':'items']??[];
    cm_require(is_array($list)&&array_is_list($list)&&($list||$state==='cancelled'),'Площадка не вернула состав заказа.');
    foreach($list as $p){
        cm_require(is_array($p),'Проверьте позиции заказа на площадке.');
        if($market==='ozon'){
            cm_require(($p['price']['currency']??null)==='RUB','Сверьте валюту заказа Ozon.');
            $items[]=['remote'=>cm_order_key($p['offer_id']??''),'qty'=>cm_int($p['quantity']??'',1,1000000),
                'price'=>cm_cents($p['price']['amount']??''),'warehouse'=>$o['delivery_method']['warehouse_id']??null];
        }elseif($market==='ym'){
            $payment=$p['prices']['payment']??[];
            $cash=$p['prices']['cashback']??[];
            foreach([$payment,$cash] as $v)cm_require(in_array($v['currencyId']??'RUR',['RUR','RUB'],true),'Проверьте валюту заказа Маркета.');
            $sum=cm_cents($payment['value']??'')+cm_cents($cash['value']??0);
            array_push($items,...cm_market_amount(cm_order_key($p['offerId']??''),$campaign,cm_int($p['count']??'',1,1000000),$sum));
        }else{
            $items[]=['remote'=>cm_order_key($p['avitoId']??''),'qty'=>cm_int($p['count']??'',1,1000000),'price'=>cm_cents($p['prices']['price']??'')];
        }
    }
    return $items;
}
// Keep only product identifiers for diagnostics and the stock guard, never the raw order.
function cm_order_issue_items(string $market,array $o):array {
    $items=[];
    $field=['wb'=>'chrtId','ozon'=>'offer_id','ym'=>'offerId','avito'=>'avitoId'][$market];
    $rows=$market==='wb'?[$o]:($o[$market==='ozon'?'products':'items']??[]);
    foreach(is_array($rows)?$rows:[] as $row){
        $remote=$row[$field]??null;
        if((is_int($remote)||is_string($remote))&&trim((string)$remote)!==''&&mb_strlen((string)$remote)<=100)
            $items[]=['remote'=>trim((string)$remote)];
    }
    return $items;
}
function cm_order_next($value):string {
    cm_require((is_int($value)||is_string($value))&&trim((string)$value)!==''&&strlen((string)$value)<=8192,
        'Площадка не вернула номер следующей страницы. Повторим проверку заказов.');
    return (string)$value;
}
function cm_page_orders(string $m,int $s,array $c,string $cursor,int $since,int $to,?string &$incomplete=null):array {
    $events=[];$next='';$states=[];$campaign=null;
    if($m==='wb'){
        $query=http_build_query(['limit'=>100,'next'=>(int)$cursor,'dateFrom'=>$since,'dateTo'=>$to]);
        $r=cm_api($m,$s,'GET','/api/v3/orders?'.$query);
        $orders=$r['orders']??null;
        cm_require(is_array($orders)&&array_is_list($orders),'WB не вернул список заказов.');
        if($orders){
            $ids=[];
            foreach($orders as $row){
                $key=$row['id']??null;
                if((is_int($key)||is_string($key))&&ctype_digit((string)$key)&&(int)$key>0)$ids[]=(int)$key;
            }
            if($ids){
                $response=cm_api($m,$s,'POST','/api/v3/orders/status',['orders'=>$ids]);
                cm_require(is_array($response['orders']??null),'WB не подтвердил статусы заказов.');
                foreach($response['orders'] as $status){
                    $key=$status['id']??null;
                    if(is_int($key)||is_string($key))$states[$key]=$status;
                }
            }
            if(!empty($r['next'])){
                $next=cm_order_next($r['next']);
                cm_require(ctype_digit($next)&&((string)(int)$next)===$next,'WB не подтвердил номер следующей страницы.');
            }
        }
    }elseif($m==='ozon'){
        $filter=['since'=>gmdate('Y-m-d\TH:i:s\Z',$since),'to'=>gmdate('Y-m-d\TH:i:s\Z',$to)];
        if(!empty($c['warehouse']))$filter['warehouse_ids']=[(int)$c['warehouse']];
        $r=cm_api($m,$s,'POST','/v4/posting/fbs/list',['filter'=>$filter,'limit'=>50,'cursor'=>$cursor,'sort_dir'=>'DESC']);
        $orders=$r['postings']??null;
        cm_require(is_array($orders)&&array_is_list($orders),'Ozon не вернул список отправлений.');
        if(!empty($r['has_next']))$next=cm_order_next($r['cursor']??null);
    }elseif($m==='ym'){
        $campaign=cm_int($c['campaign']??0,1,2147483647);
        $r=cm_api($m,$s,'POST','/v1/businesses/{business}/orders?limit=50'.($cursor!==''?'&pageToken='.rawurlencode($cursor):''),
            ['campaignIds'=>[$campaign],'programTypes'=>['FBS'],'fake'=>false,
             'dates'=>['creationDateFrom'=>date('Y-m-d',$since),'creationDateTo'=>date('Y-m-d',$to+86400)]]);
        $orders=$r['orders']??null;
        cm_require(is_array($orders)&&array_is_list($orders),'Маркет не вернул список заказов.');
        if(isset($r['paging']['nextPageToken'])&&$r['paging']['nextPageToken']!=='')$next=cm_order_next($r['paging']['nextPageToken']);
    }else{
        $page=max(1,(int)$cursor);
        $r=cm_api('avito',$s,'GET',"/order-management/1/orders?dateFrom=$since&page=$page&limit=20");
        $orders=$r['orders']??null;
        cm_require(is_array($orders)&&array_is_list($orders),'Авито не подтвердил список заказов.');
        if(!empty($r['hasMore']))$next=(string)($page+1);
    }
    foreach($orders as $o){
        try{
            cm_require(is_array($o),'Проверьте список заказов у площадки.');
            if($m==='wb'&&!empty($c['warehouse'])){
                cm_require(isset($o['warehouseId']),'WB не указал склад заказа.');
                if($o['warehouseId']!=$c['warehouse'])continue;
            }
            if($m==='ym'){
                if(!empty($o['fake']))continue;
                cm_require(isset($o['campaignId'],$o['programType']),'Маркет не подтвердил магазин или схему отгрузки.');
                if($o['campaignId']!=$campaign||$o['programType']!=='FBS')continue;
            }
            $identifier=$o[match($m){'ozon'=>'posting_number','ym'=>'orderId',default=>'id'}]??null;
            cm_require(is_int($identifier)||is_string($identifier),'Площадка не вернула номер заказа.');
            $id=cm_text($identifier);
            $created=intdiv(cm_fbo_stamp($o[match($m){'ozon'=>'in_process_at','ym'=>'creationDate',default=>'createdAt'}]??null,$m==='wb'),1000000);
            $stamp=match($m){'ym'=>$o['updateDate']??null,'avito'=>$o['updatedAt']??null,default=>null};
            $version=$stamp===null?(in_array($m,['avito','ym'],true)?$created:$to):intdiv(cm_fbo_stamp($stamp),1000000);
        }catch(DomainException $e){
            $incomplete='В списке есть заказ без номера, склада или корректной даты. Сверьте ответ площадки. Другие заказы обработаны.';
            continue;
        }
        $event=compact('id','created','version');
        if($m==='wb'&&is_scalar($o['rid']??''))$event['rid']=(string)($o['rid']??'');
        try{
            if($m==='wb')cm_require(isset($states[$id]),'WB не подтвердил статус заказа.');
            $state=cm_order_state($m,$o,$states[$id]??[]);
            if($state===null)continue;
            $items=cm_order_items($m,$o,$campaign,$state);
            $event+=compact('state','items');
        }catch(DomainException $e){
            $event+=['state'=>'review','issue'=>$e->getMessage(),'items'=>cm_order_issue_items($m,$o)];
            if(!$event['items'])$incomplete='Есть заказ без идентификаторов товаров. Сверьте состав в кабинете площадки.';
        }
        $events[]=$event;
    }
    return [$events,$next];
}
function cm_page_messages(string $m,int $s,string $kind,string $cursor,bool $history=false):array {
    $page=$cursor===''?[]:json_decode($cursor,true,4,JSON_THROW_ON_ERROR);
    $question=$kind==='question';
    [$rows,$next]=match($m){
        'wb'=>cm_inbox_wb($s,$question,$page,$history),
        'ozon'=>cm_inbox_ozon($s,$question,$page,$history),
        'ym'=>cm_inbox_ym($s,$question,$page,$history),
        'avito'=>cm_inbox_avito($s,$kind==='chat',$page),
        default=>throw new DomainException('Проверьте подключение сообщений.')
    };
    if(isset($next['offset'])){
        $next['stamp']??=hash('sha256',cm_json(array_column($rows,'id')));
        cm_require($next['stamp']!==($page['stamp']??''),'Площадка повторила список сообщений. Проверьте обмен.');
    }
    return [$rows,$next?cm_json($next):''];
}
function cm_order_stream_require(string $market,int $shop,string $scope):void {
    cm_require($scope!=='','Исходный кабинет заказа не подтверждён. Обновите заказы площадки, затем проверьте очередь.');
    cm_require($scope===cm_stock_stream_scope("$market.$shop"),
        'Магазин, склад или ключ доступа изменились. Сверьте подключение и обновите заказы площадки.');
}
// Use short write transactions and isolate individual failed reservations. A seller change
// between the network response and a batch, or between batches, must invalidate the page.
function cm_order_import_batch(string $market,int $shop,string $scope,array $rows):void {
    cm_tx(function()use($market,$shop,$scope,$rows){
        cm_order_stream_require($market,$shop,$scope);
        foreach($rows as $event){
            $uniq="order:$market:$shop:".($event['id']??'');
            $prior=q_val("SELECT payload FROM cm_job WHERE uniq=? AND state IN ('review','pending','retry','running')",[$uniq]);
            if($prior!==null){
                $held=json_decode($prior,true,40,JSON_THROW_ON_ERROR);
                if(($held['scope']??'')===$scope&&($held['event']['version']??0)>($event['version']??0))continue;
            }
            db()->exec('SAVEPOINT cm_order_row');
            try{
                cm_external_order($market,$shop,$event);
                q("UPDATE cm_job SET state='done',updated=?,error='' WHERE uniq=? AND state IN ('review','pending','retry','running')",[time(),$uniq]);
            }catch(DomainException $x){
                db()->exec('ROLLBACK TO cm_order_row');
                $payload=cm_json(compact('market','shop','scope','event'));
                q("INSERT INTO cm_job(uniq,kind,payload,state,next,error,created,updated) VALUES(?,'order',?,'review',?,?,?,?)
                    ON CONFLICT(uniq) DO UPDATE SET payload=excluded.payload,state='review',error=excluded.error,updated=excluded.updated",
                    [$uniq,$payload,time(),$x->getMessage(),time(),time()]);
            }finally{
                db()->exec('RELEASE cm_order_row');
            }
        }
    });
}

// One page per stream per run. Never move the cursor past a failed network response.
function cm_pull(string $market,int $shop,string $kind):int {
    if($kind!=='order')return cm_inbox_pull($market,$shop,$kind);
    cm_conn_read(true);
    $name="$market.$shop.$kind";
    $old=q_one('SELECT * FROM cm_sync WHERE name=?',[$name]);
    $scope=cm_stock_stream_scope("$market.$shop");
    $c=cm_feed($market,$shop);
    cm_require(!empty($c[$kind]),'Импорт выключен.');
    $cur=json_decode($old['cursor']??'[]',true);
    if(($cur['scope']??'')!==$scope)$cur=[];
    $cursor=$cur['next']??'';$to=$cur['to']??time();
    $cutover=(int)($c['since']??0);
    cm_require($cutover>0&&$cutover<=time(),'Задайте дату начала учёта продаж для этого магазина.');
    cm_require($scope!=='','Проверьте кабинет и склад для импорта заказов.');
    $incomplete=$cur['incomplete']??'';
    [$rows,$next]=cm_page_orders($market,$shop,$c,$cursor,max($to-28*86400,$cutover),$to,$incomplete);
    // Bad rows without an ID cannot go into the review queue. Finish other pages,
    // then retry the whole interval without marking inventory fresh in the meantime.
    $seen=$cur['seen']??[];
    if($next!==''){
        $token=hash('sha256',$next);
        if($cursor===$next||in_array($token,$seen,true)){
            $next='';
            $incomplete='Площадка повторила страницу заказов. Начнём проверку заново. Если повторится, сообщите специалисту.';
        }else{
            $seen[]=$token;
            $seen=array_slice($seen,-128);
        }
    }
    $rows=array_filter($rows,static fn($e)=>($e['created']??0)>=$cutover);
    foreach(array_chunk($rows,10) as $batch)cm_order_import_batch($market,$shop,$scope,$batch);
    cm_tx(function()use($market,$shop,$name,$next,$to,$scope,$old,$incomplete,$seen){
        cm_order_stream_require($market,$shop,$scope);
        cm_require(q_one('SELECT * FROM cm_sync WHERE name=?',[$name])===$old,
            'Заказы уже обновляются. Дождитесь завершения проверки.');
        q("INSERT INTO cm_sync(name,cursor,updated,error) VALUES(?,?,?,?) ON CONFLICT(name) DO UPDATE SET cursor=excluded.cursor,updated=excluded.updated,error=excluded.error",
            [$name,$next!==''?cm_json(compact('next','to','scope','seen','incomplete')):'',time(),$incomplete]);
        if($next===''&&$incomplete==='')q('INSERT INTO cm_stock_stream(name,scope,checked) VALUES(?,?,?)
            ON CONFLICT(name) DO UPDATE SET scope=excluded.scope,checked=excluded.checked',[$name,$scope,$to]);
    });
    return count($rows);
}
