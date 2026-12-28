<?php
if (!defined('AVTOM')) exit;

/** Each order reserves once. Terminal events never reopen a sale. Source timestamps are seconds. */
function cm_external_order(string $m,int $s,array $event,?string $accepted=null):int {
    cm_scope($m,$s);
    $remote=cm_text($event['id']??'');
    $state=$event['state']??'';
    $version=cm_int($event['version']??0,1,4102444800);
    cm_require(isset(CM_STATE[$state]),'Проверьте статус заказа площадки.');
    return cm_tx(function()use($event,$m,$s,$state,$version,$remote,$accepted){
        $old=q_one('SELECT * FROM cm_order WHERE market=? AND shop=? AND remote=?',[$m,$s,$remote]);
        if($old){
            $id=$old['id'];
            cm_report_identify($id,$m,$s,$event);
            if($old['version']>$version||in_array($old['state'],['cancelled','done'],true))return $id;
            $route=cm_dispatch_route($old);
            cm_require(!$route['row']||$route['same'],'Кабинет, склад или привязки изменились. Подтвердите исходный склад в заказе №'.$id.'.');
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
function cm_page_orders(string $m,int $s,array $c,string $cursor,int $since,int $to):array {
    $events=[];$next='';
    if($m==='wb'){
        $query=http_build_query(['limit'=>100,'next'=>(int)$cursor,'dateFrom'=>$since,'dateTo'=>$to]);
        $r=cm_api($m,$s,'GET','/api/v3/orders?'.$query);
        $orders=$r['orders']??null;
        cm_require(is_array($orders),'WB не вернул список заказов.');
        if($orders){
            $states=cm_api($m,$s,'POST','/api/v3/orders/status',['orders'=>array_column($orders,'id')]);
            $states=array_column($states['orders']??[],null,'id');
            foreach($orders as $o){
                if(!empty($c['warehouse'])&&$o['warehouseId']!=$c['warehouse'])continue;
                $st=$states[$o['id']]??null;cm_require($st,'WB не подтвердил статусы заказов.');
                $state=match($st['wbStatus']??''){
                    'canceled','canceled_by_client','declined_by_client','defect','canceled_by_missed_call'=>'cancelled',
                    'sold'=>'done',default=>match($st['supplierStatus']??''){'cancel'=>'cancelled','complete'=>'shipped',default=>'new'}};
                $events[]=['id'=>(string)$o['id'],'rid'=>$o['rid']??'','created'=>strtotime($o['createdAt']),'version'=>$to,'state'=>$state,
                    'items'=>[['remote'=>(string)$o['chrtId'],'warehouse'=>$o['warehouseId'],'qty'=>1,'price'=>$o['convertedPrice']??$o['price']]]];
            }
            if(!empty($r['next']))$next=(string)$r['next'];
        }
    }elseif($m==='ozon'){
        $filter=['since'=>gmdate('Y-m-d\TH:i:s\Z',$since),'to'=>gmdate('Y-m-d\TH:i:s\Z',$to)];
        if(!empty($c['warehouse']))$filter['warehouse_ids']=[(int)$c['warehouse']];
        $r=cm_api($m,$s,'POST','/v4/posting/fbs/list',['filter'=>$filter,'limit'=>50,'cursor'=>$cursor,'sort_dir'=>'DESC']);
        cm_require(isset($r['postings']),'Ozon не вернул список отправлений.');
        foreach($r['postings'] as $o){
            $items=[];
            foreach($o['products'] as $p){
                cm_require($p['price']['currency']==='RUB','Сверьте валюту заказа Ozon.');
                $items[]=['remote'=>$p['offer_id'],'qty'=>$p['quantity'],'price'=>cm_cents($p['price']['amount']),'warehouse'=>$o['delivery_method']['warehouse_id']??null];
            }
            $state=match($o['status']){
                'cancelled','cancelled_from_split_pending'=>'cancelled','delivered'=>'done','delivering','driver_pickup'=>'shipped',default=>'new'};
            $events[]=['id'=>$o['posting_number'],'created'=>strtotime($o['in_process_at']),'version'=>$to,'state'=>$state,'items'=>$items];
        }
        if(!empty($r['has_next']))$next=$r['cursor'];
    }elseif($m==='ym'){
        $campaign=cm_int($c['campaign']??0,1,2147483647);
        $r=cm_api($m,$s,'POST','/v1/businesses/{business}/orders?limit=50'.($cursor?'&pageToken='.rawurlencode($cursor):''),
            ['campaignIds'=>[$campaign],'programTypes'=>['FBS'],'fake'=>false,
             'dates'=>['creationDateFrom'=>date('Y-m-d',$since),'creationDateTo'=>date('Y-m-d',$to+86400)]]);
        cm_require(isset($r['orders']),'Маркет не вернул список заказов.');
        foreach($r['orders'] as $o){
            if(!empty($o['fake'])||$o['campaignId']!=$campaign||$o['programType']!=='FBS'||in_array($o['status'],['RESERVED','UNPAID'],true))continue;
            $items=[];
            foreach($o['items'] as $p){
                $payment=$p['prices']['payment']??[];
                cm_require(($payment['currencyId']??'RUR')==='RUR'||($payment['currencyId']??'')==='RUB','Проверьте валюту заказа Маркета.');
                $sum=cm_cents($payment['value']??'')+cm_cents($p['prices']['cashback']['value']??0);
                array_push($items,...cm_market_amount($p['offerId'],$campaign,cm_int($p['count'],1,1000000),$sum));
            }
            $state=match($o['status']){'CANCELLED'=>'cancelled','DELIVERED'=>'done','DELIVERY','PICKUP'=>'shipped',default=>'new'};
            $events[]=['id'=>(string)$o['orderId'],'created'=>strtotime($o['creationDate']),'version'=>strtotime($o['updateDate']),'state'=>$state,'items'=>$items];
        }
        $next=$r['paging']['nextPageToken']??'';
    }else{
        $page=max(1,(int)$cursor);
        $r=cm_api('avito',$s,'GET',"/order-management/1/orders?dateFrom=$since&page=$page&limit=20");
        cm_require(isset($r['orders']),'Авито не подтвердил список заказов.');
        foreach($r['orders'] as $o){
            $items=[];
            foreach($o['items'] as $item)$items[]=['remote'=>$item['avitoId'],'qty'=>$item['count'],'price'=>cm_cents($item['prices']['price'])];
            $state=match($o['status']){
                'canceled','cancelled'=>'cancelled','delivered','closed'=>'done','in_transit','on_return','in_dispute'=>'shipped',default=>'new'};
            $events[]=['id'=>$o['id'],'created'=>strtotime($o['createdAt']),'version'=>strtotime($o['updatedAt']??$o['createdAt']),'items'=>$items,'state'=>$state];
        }
        if(!empty($r['hasMore']))$next=(string)($page+1);
    }
    return [$events,(string)$next];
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
    [$rows,$next]=cm_page_orders($market,$shop,$c,$cursor,max($to-28*86400,$cutover),$to);
    cm_require($next===''||$next!==$cursor,'Площадка повторила страницу. Обратитесь к специалисту.');
    $rows=array_filter($rows,static fn($e)=>($e['created']??0)>=$cutover);
    foreach(array_chunk($rows,10) as $batch)cm_order_import_batch($market,$shop,$scope,$batch);
    cm_tx(function()use($market,$shop,$name,$next,$to,$scope){
        cm_order_stream_require($market,$shop,$scope);
        q("INSERT INTO cm_sync(name,cursor,updated,error) VALUES(?,?,?,'') ON CONFLICT(name) DO UPDATE SET cursor=excluded.cursor,updated=excluded.updated,error=''",
            [$name,$next?cm_json(compact('next','to','scope')):'',time()]);
        if($next==='')q('INSERT INTO cm_stock_stream(name,scope,checked) VALUES(?,?,?)
            ON CONFLICT(name) DO UPDATE SET scope=excluded.scope,checked=excluded.checked',[$name,$scope,$to]);
    });
    return count($rows);
}
