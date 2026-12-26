<?php
if (!defined('AVTOM')) exit;

/** Each order reserves once. Terminal events never reopen a sale. Source timestamps are seconds. */
function cm_external_order(string $m,int $s,array $event):int {
    cm_scope($m,$s);
    $remote=cm_text($event['id']??'');
    $state=$event['state']??'';
    $version=cm_int($event['version']??0,1,4102444800);
    cm_require(isset(CM_STATE[$state]),'Проверьте статус заказа площадки.');
    return cm_tx(function()use($event,$m,$s,$state,$version,$remote){
        $old=q_one('SELECT * FROM cm_order WHERE market=? AND shop=? AND remote=?',[$m,$s,$remote]);
        if($old){
            $id=$old['id'];
            if($old['version']>$version||in_array($old['state'],['cancelled','done'],true))return $id;
            if($state==='cancelled'){
                cm_require($old['state']!=='shipped','Заказ отменён после отгрузки. Проверьте фактический возврат.');
                cm_cancel($old,CM_MARKETS[$m]);
            }else{
                $before=q_all('SELECT product,SUM(qty) qty FROM cm_line WHERE sale=? GROUP BY product ORDER BY product',[$id]);
                $after=[];
                foreach(cm_external_lines($m,$s,$event) as $l)$after[$l['product']]=($after[$l['product']]??0)+$l['qty'];
                ksort($after);
                cm_require($after===array_column($before,'qty','product'),'Состав заказа изменился. Сверьте резерв и новую комплектацию.');
                $rank=array_flip(array_keys(CM_STATE));
                if($rank[$state]>$rank[$old['state']])q_upd('cm_order',['state'=>$state,'updated'=>time()],$id);
            }
            q_upd('cm_order',['version'=>$version],$id);
            return $id;
        }
        $lines=cm_external_lines($m,$s,$event);
        $total=0;foreach($lines as $l)$total+=$l['qty']*$l['price'];
        $id=q_ins('cm_order',compact('remote','state','version','total')+['market'=>$m,'shop'=>$s,'payment'=>'external','method'=>'market',
            'delivery'=>'market','address'=>'','subtotal'=>$total,'created'=>$event['created'],'updated'=>time()]);
        foreach($lines as $line){
            q_ins('cm_line',$line+['sale'=>$id]);
            if($state!=='cancelled')cm_move($line['product'],-$line['qty'],"Заказ №$id",CM_MARKETS[$m],true);
        }
        return $id;
    });
}
function cm_external_lines(string $m,int $s,array $event):array {
    $lines=[];
    foreach($event['items']??[] as $item){
        $link=q_one('SELECT * FROM cm_link WHERE market=? AND shop=? AND remote=?',[$m,$s,cm_text($item['remote']??'')]);
        cm_require($link&&(!isset($item['warehouse'])||(string)$item['warehouse']===$link['warehouse']),'Заказ '.$event['id'].' — проверьте склад и привязку '.$item['remote'].' в разделе «Остатки».');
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
function cm_replay_order(array $data):bool {
    $market=$data['market'];$shop=$data['shop'];$event=$data['event'];
    return cm_tx(function()use($market,$shop,$event){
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
        cm_external_order($market,$shop,$event);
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
                $events[]=['id'=>(string)$o['id'],'created'=>strtotime($o['createdAt']),'version'=>$to,'state'=>$state,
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
function cm_page_messages(string $m,int $s,string $kind,string $cursor):array {
    $question=$kind==='question';$rows=[];$next='';
    if($m==='wb'){
        $key=$question?'questions':'feedbacks';
        $r=cm_api($m,$s,'GET',"/api/v1/$key?isAnswered=false&take=100&skip=".(int)$cursor.'&order=dateDesc');
        cm_require(isset($r['data'][$key]),'WB не подтвердил список сообщений.');
        foreach($r['data'][$key] as $v){
            $rows[]=['id'=>$v['id'],'created'=>strtotime($v['createdDate']),'sku'=>$v['productDetails']['supplierArticle']??$v['productDetails']['nmId']??'',
                'body'=>implode("\n",array_filter([$v['text']??'',$v['pros']??'',$v['cons']??''])),'rating'=>$v['productValuation']??null];
        }
        if(count($rows)===100)$next=(string)((int)$cursor+100);
    }elseif($m==='ozon'){
        $key=$question?'questions':'reviews';
        $body=['limit'=>50,'sort_dir'=>'DESC'];
        if($cursor!=='')$body['last_id']=$cursor;
        if($question)$body['filter']=['status'=>'UNPROCESSED'];else $body['filters']=['status'=>'UNPROCESSED'];
        $r=cm_api($m,$s,'POST',$question?'/v1/question/list':'/v2/review/list',$body);
        cm_require(isset($r[$key]),'Ozon не подтвердил список сообщений.');
        foreach($r[$key] as $v)$rows[]=['id'=>$v['id'],'created'=>strtotime($v['published_at']),'sku'=>$v['sku'],'body'=>$v['text']??'','rating'=>$v['rating']??null];
        if(!empty($r['has_next']))$next=$r['last_id'];
    }elseif($m==='ym'){
        $p=$question?'/v1/businesses/{business}/goods-questions':'/v2/businesses/{business}/goods-feedback';
        $r=cm_api($m,$s,'POST',$p.'?limit=50'.($cursor?'&pageToken='.rawurlencode($cursor):''),$question?['needAnswer'=>true]:['reactionStatus'=>'NEED_REACTION']);
        $key=$question?'questions':'feedbacks';
        cm_require(isset($r['result'][$key]),'Маркет не подтвердил список сообщений.');
        foreach($r['result'][$key] as $v)$rows[]=['id'=>$question?$v['questionIdentifiers']['id']:$v['feedbackId'],'created'=>strtotime($v['createdAt']),
            'sku'=>$v['questionIdentifiers']['offerId']??$v['identifiers']['offerId']??'','body'=>$v['text']??implode("\n",array_filter($v['description']??[])),'rating'=>$v['statistics']['rating']??null];
        $next=$r['result']['paging']['nextPageToken']??'';
    }elseif($m==='avito'&&!$question){
        $r=cm_api('avito',$s,'GET','/ratings/v1/reviews?limit=20&offset='.(int)$cursor);
        cm_require(isset($r['reviews']),'Авито не подтвердил список отзывов.');
        foreach($r['reviews'] as $v){
            if(empty($v['canAnswer'])||isset($v['answer']))continue;
            $rows[]=['id'=>$v['id'],'created'=>(int)$v['createdAt'],'sku'=>(string)($v['item']['id']??''),'body'=>$v['text']??'','rating'=>$v['score']??null];
        }
        if($r['reviews']&&count($r['reviews'])+(int)$cursor<$r['total'])$next=(string)((int)$cursor+count($r['reviews']));
    }else throw new DomainException('Проверьте подключение сообщений.');
    return [$rows,(string)$next];
}
// One page per stream per run. Never move the cursor past a failed network response.
function cm_pull(string $market,int $shop,string $kind):int {
    $c=cm_feed($market,$shop);
    cm_require(in_array($kind,['order','question','review'],true)&&!empty($c[$kind]),'Импорт выключен.');
    $name="$market.$shop.$kind";
    $old=q_one('SELECT * FROM cm_sync WHERE name=?',[$name]);
    $cur=json_decode($old['cursor']??'[]',true);
    $cursor=$cur['next']??'';$to=$cur['to']??time();
    $cutover=(int)($c['since']??0);
    if($kind==='order')cm_require($cutover>0&&$cutover<=time(),'Задайте дату начала учёта продаж для этого магазина.');
    [$rows,$next]=$kind==='order'?cm_page_orders($market,$shop,$c,$cursor,max($to-28*86400,$cutover),$to):cm_page_messages($market,$shop,$kind,$cursor);
    cm_require($next===''||$next!==$cursor,'Площадка повторила страницу. Обратитесь к специалисту.');
    $n=0;
    foreach($rows as $e){
        if($kind==='order'){
            if(($e['created']??0)<$cutover)continue;
            $uniq="order:$market:$shop:".($e['id']??'');
            try {
                cm_external_order($market,$shop,$e);
                q("UPDATE cm_job SET state='done',updated=?,error='' WHERE uniq=? AND state IN ('review','pending','retry')",[time(),$uniq]);
            }catch(DomainException $x){
                $payload=cm_json(compact('market','shop')+['event'=>$e]);
                q("INSERT INTO cm_job(uniq,kind,payload,state,next,error,created,updated) VALUES(?,'order',?,'review',?,?,?,?)
                    ON CONFLICT(uniq) DO UPDATE SET payload=excluded.payload,state='review',error=excluded.error,updated=excluded.updated",
                    [$uniq,$payload,time(),$x->getMessage(),time(),time()]);
            }
        }else cm_message($market,$shop,$kind,$e);
        $n++;
    }
    q("INSERT INTO cm_sync(name,cursor,updated,error) VALUES(?,?,?,'') ON CONFLICT(name) DO UPDATE SET cursor=excluded.cursor,updated=excluded.updated,error=''",
        [$name,$next?cm_json(compact('next','to')):'',time()]);
    return $n;
}
