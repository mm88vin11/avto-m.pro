<?php
if(!defined('AVTOM'))exit;

const CM_FBO_MODE=['ozon'=>'FBO','ym'=>'FBY','wb'=>'FBW'];
const CM_FBO_STATE=['ordered'=>'Оформлен','unpaid'=>'Ждёт оплаты','processing'=>'В обработке',
    'shipping'=>'В пути','pickup'=>'В пункте выдачи','delivered'=>'Получен','cancelled'=>'Отменён',
    'returned'=>'Возвращён','partial'=>'Частичный возврат','unknown'=>'Проверить статус'];

function cm_fbo_channels(bool $enabled=false):array {
    $list=[];$cfg=cm_cfg('channels',[]);
    foreach(shop_list('mp') as $shop=>$name)foreach(CM_FBO_MODE as $market=>$mode){
        $key="$market.$shop";
        if(!$enabled||!empty($cfg[$key]['fbo']))$list[$key]=CM_MARKETS[$market].' '.$mode.' · '.$name;
    }
    return $list;
}
function cm_fbo_id($value):string {
    cm_require(is_string($value)||is_int($value),'Площадка не передала идентификатор.');
    return cm_text($value,250);
}
// Preserve fractional seconds when deciding whether an update is stale.
function cm_fbo_stamp($value,bool $moscow=false):int {
    $message='Проверьте дату и часовой пояс в ответе площадки.';
    cm_require(is_string($value)&&preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,9})?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)?$/D',$value,$match)
        &&($moscow||isset($match[1])),$message);
    try{$d=new DateTimeImmutable($value,new DateTimeZone('Europe/Moscow'));}
    catch(Exception $e){throw new DomainException($message);}
    $err=DateTimeImmutable::getLastErrors();
    cm_require(empty($err['warning_count'])&&empty($err['error_count'])&&$d->getTimestamp()>0&&$d->getTimestamp()<=time()+300,$message);
    return (int)$d->format('Uu');
}
function cm_fbo_price($value):int {
    cm_require(is_string($value)||is_float($value)||is_int($value),'Площадка не передала сумму.');
    return cm_cents($value,99999999999);
}
function cm_fbo_ym_amount($prices):?int {
    if(!isset($prices['payment']))return null;
    $sum=0;
    foreach(['payment','cashback'] as $k){
        if(!isset($prices[$k]))continue;
        cm_require(in_array($prices[$k]['currencyId']??'',['RUR','RUB'],true),'Проверьте валюту заказа Маркета.');
        $sum+=cm_fbo_price($prices[$k]['value']??null);
    }
    return $sum;
}
function cm_fbo_item($remote,$name,int $qty,?int $amount,$article=''):array {
    return ['remote'=>cm_fbo_id($remote),'article'=>cm_text($article,250,true),'title'=>cm_text($name,1500,true),
        'qty'=>$qty,'amount'=>$amount];
}
// Only persist order fields needed for reconciliation. No addresses, buyers or marking codes.
function cm_fbo_parse(string $market,array $o,bool $sales=false):?array {
    $items=[];$parent_no=$warehouse=$issue='';$deal=false;
    if($market==='wb'){
        $type=$o['warehouseType']??'';
        if($type==='Склад продавца')return null;
        cm_require($type==='Склад WB','Проверьте тип склада Wildberries.');
        $remote=cm_fbo_id($o['srid']??null);
        $date=cm_fbo_stamp($o['date']??null,true);
        $version=cm_fbo_stamp($o['lastChangeDate']??null,true);
        $warehouse=cm_text($o['warehouseName']??'',120,true);
        $parent_no=cm_text($o['gNumber']??'',100,true);
        if($sales){
            $deal=true;
            $status=cm_fbo_id($o['saleID']??null);
            $state=match($status[0]){'S'=>'delivered','R'=>'returned',default=>'unknown'};
        }else{
            cm_require(is_bool($o['isCancel']??null),'WB не передал признак отмены заказа.');
            $state=$o['isCancel']?'cancelled':'ordered';
            $status=$o['isCancel']?'Отмена':'Заказ';
        }
        $amount=isset($o['priceWithDisc'])?cm_fbo_price($o['priceWithDisc']):null;
        // The sales report can show a temporary zero for up to 24 hours.
        if($sales&&$amount===0)$amount=null;
        $items[]=cm_fbo_item($o['nmId']??null,$o['subject']??'',1,$amount,$o['supplierArticle']??'');
    }elseif($market==='ozon'){
        $remote=cm_fbo_id($o['posting_number']??null);
        $parent_no=cm_text($o['order_number']??'',100,true);
        $warehouse=cm_text($o['analytics_data']['warehouse_name']??'',250,true);
        $date=cm_fbo_stamp($o['created_at']??null);
        $version=0; // v3 does not expose an update timestamp. Page reads are serialized.
        $status=cm_text($o['status']??'');
        $state=match($status){
            'awaiting_packaging','awaiting_deliver'=>'processing','delivering'=>'shipping',
            'delivered'=>'delivered','cancelled'=>'cancelled',default=>'unknown'};
        $products=$o['products']??null;
        cm_require(is_array($products)&&array_is_list($products),'Ozon не передал состав отправления.');
        foreach($products as $p){
            $qty=cm_int($p['quantity']??'',1);
            cm_require(($p['price']['currency']??null)==='RUB','Проверьте валюту отправления Ozon.');
            $items[]=cm_fbo_item($p['offer_id']??null,$p['name']??'',$qty,$qty*cm_fbo_price($p['price']['amount']??null));
        }
    }else{
        cm_require($market==='ym'&&isset($o['programType'])&&is_bool($o['fake']??null),'Маркет не подтвердил модель и тип заказа.');
        if($o['fake']||$o['programType']!=='FBY')return null;
        $remote=cm_fbo_id($o['orderId']??null);
        if(isset($o['campaignId']))$warehouse='Кампания '.cm_fbo_id($o['campaignId']);
        $date=cm_fbo_stamp($o['creationDate']??null);
        $version=isset($o['updateDate'])?cm_fbo_stamp($o['updateDate']):0;
        $status=cm_text($o['status']??'');
        $state=match($status){
            'PLACING','RESERVED'=>'ordered','UNPAID'=>'unpaid','PROCESSING','PENDING'=>'processing',
            'DELIVERY'=>'shipping','PICKUP'=>'pickup','DELIVERED'=>'delivered','CANCELLED'=>'cancelled',
            'RETURNED'=>'returned','PARTIALLY_RETURNED'=>'partial',default=>'unknown'};
        $products=$o['items']??null;
        cm_require(is_array($products)&&array_is_list($products),'Маркет не передал состав заказа.');
        foreach($products as $p){
            $items[]=cm_fbo_item($p['offerId']??null,$p['offerName']??'',cm_int($p['count']??'',1),
                cm_fbo_ym_amount($p['prices']??null));
        }
    }
    cm_require($items||$state==='cancelled','Площадка вернула пустой состав заказа.');
    $qty=array_sum(array_column($items,'qty'));
    $amounts=array_column($items,'amount');
    $total=(!$items||in_array(null,$amounts,true))?null:array_sum($amounts);
    cm_require($total===null||is_int($total),'Проверьте сумму позиций.');
    if($market==='ym'){
        $reported=cm_fbo_ym_amount($o['prices']??null);
        if($reported!==null&&$total!==null&&$reported!==$total){
            $issue='Сумма позиций отличается от итога Маркета.';
            $total=null;
        }elseif($total===null)$total=$reported;
    }
    return compact('remote','parent_no','warehouse','date','version','status','state','items','qty','total','deal','issue');
}

function cm_fbo_history(array $row,string $actor,string $note):void {
    q_ins('cm_fbo_history',['sale'=>$row['id'],'revision'=>$row['revision'],'status'=>$row['status'],
        'total'=>$row['total'],'actor'=>$actor,'note'=>$note,'created'=>time()]);
}
// Called inside the page transaction. WB order and sale/return arrive independently, in any order.
function cm_fbo_save(string $market,int $shop,array $event):void {
    $remote=$event['remote'];
    $params=[$market,$shop,$remote];
    $old=q_one('SELECT * FROM cm_fbo WHERE market=? AND shop=? AND remote=?',$params);
    $order=json_decode($old['source']??'null',true);
    $sale=json_decode($old['deal']??'null',true);
    if($event['deal']){
        // lastChangeDate can change long after a sale. A later return still takes precedence.
        if($sale&&[$event['date'],$event['state']==='returned',$event['version']]<=
            [$sale['date'],$sale['state']==='returned',$sale['version']])return;
        $sale=$event;
    }else{
        if($order&&($event['version']<$order['version']||$order===$event))return;
        if($order&&$order['version']===$event['version']&&in_array($order['state'],['delivered','cancelled','returned','partial'],true)
            &&!in_array($event['state'],['delivered','cancelled','returned','partial'],true))return;
        $order=$event;
    }
    $main=$order??$sale;
    $row=array_intersect_key($main,array_flip(['parent_no','warehouse','state','status','total','qty','issue']));
    $row['created']=intdiv($main['date'],1000000);
    if($sale){
        $row['state']=$sale['state'];
        $row['status']=($order?$order['status'].' · ':'').$sale['status'];
        if(!$order)$row['issue']='Нет строки заказа WB. Показана дата операции.';
        elseif($order['state']==='cancelled'||$order['items'][0]['remote']!==$sale['items'][0]['remote']){
            $row['state']='unknown';$row['issue']='Проверьте расхождение заказа и операции WB.';
        }
    }
    $row['source']=$order?cm_json($order):null;
    $row['deal']=$sale?cm_json($sale):null;
    if($old){
        $id=$old['id'];
        $same=$old['status']===$row['status']&&$old['total']===$row['total']&&$old['state']===$row['state']
            &&$old['created']===$row['created']&&$old['issue']===$row['issue']
            &&$old['warehouse']===$row['warehouse']&&$old['parent_no']===$row['parent_no']
            &&json_decode($old['source']??$old['deal'],true)['items']===$main['items'];
        if($same){
            q_upd('cm_fbo',['source'=>$row['source'],'deal'=>$row['deal']],$id);
            return;
        }
        $row+=['revision'=>$old['revision']+1,'updated'=>time()];
        q_upd('cm_fbo',$row,$id);
        q('DELETE FROM cm_fbo_line WHERE sale=?',[$id]);
    }else{
        $duplicate=$market==='wb'
            ?q_val('SELECT sale FROM cm_report_link WHERE channel=? AND external=?',["wb.$shop",$remote])
            :q_val('SELECT id FROM cm_order WHERE market=? AND shop=? AND remote=?',$params);
        cm_require(!$duplicate,'Этот номер уже есть в заказах магазина. Проверьте схему работы площадки.');
        $row+=compact('market','shop','remote')+['revision'=>1,'updated'=>time()];
        $id=q_ins('cm_fbo',$row);
    }
    if($market==='ym')$business=mp_ymarket_scope(mp_api_for_shop($shop));
    foreach($main['items'] as $item){
        $catalog_id=$market==='ym'?mp_ymarket_offer_id($business,$item['remote']):$item['remote'];
        q_ins('cm_fbo_line',['sale'=>$id,'catalog_id'=>$catalog_id]+$item);
    }
    cm_fbo_history(['id'=>$id]+$row,CM_MARKETS[$market],CM_FBO_STATE[$row['state']]);
}

function cm_fbo_window(string $market,string $from,string $to):array {
    $start=cm_fin_date($from);$end=cm_fin_date($to);
    cm_require($start<=$end&&$end<=time()&&$end-$start<366*86400,'Укажите прошедшие даты за период до 366 дней.');
    if($market==='wb')cm_require($start>=strtotime('today -89 days'),'WB хранит заказы и операции до 90 дней.');
    return ['start'=>$start,'end'=>$end,'until'=>$end+86400,'sales'=>false,'cursor'=>'','seen'=>[],'count'=>0];
}
// Import newest windows first. 'until' is exclusive, including the last second of the selected day.
function cm_fbo_page(string $market,int $shop,array $run):array {
    $until=$run['until'];$cursor=$run['cursor'];$sales=$run['sales'];
    $from=max($run['start'],$until-($market==='wb'?1:30)*86400);
    $next='';
    if($market==='wb'){
        cm_require($from>=strtotime('today -89 days'),'Срок хранения WB истёк. Начните заново за доступные даты.');
        // flag=1 returns a whole Moscow calendar day. flag=0 is a different, change-time feed.
        $path='/api/v1/supplier/'.($sales?'sales':'orders').'?flag=1&dateFrom='.date('Y-m-d',$from);
        $rows=cm_api('wb',$shop,'GET',$path);
    }elseif($market==='ozon'){
        $filter=['since'=>gmdate('Y-m-d\TH:i:s\Z',$from),'to'=>gmdate('Y-m-d\TH:i:s\Z',$until)];
        $r=cm_api($market,$shop,'POST','/v3/posting/fbo/list',['filter'=>$filter,'cursor'=>$cursor,'limit'=>100,
            'sort_dir'=>'DESC','with'=>['analytics_data'=>true,'financial_data'=>false,'legal_info'=>false]]);
        $rows=$r['postings']??null;
        cm_require(is_bool($r['has_next']??null),'Ozon не подтвердил признак следующей страницы.');
        if($r['has_next']){
            $next=$r['cursor']??null;
            cm_require(is_string($next)&&$next!=='','Ozon не вернул указатель следующей страницы.');
        }
    }else{
        $path='/v1/businesses/{business}/orders?limit=50'.($cursor!==''?'&pageToken='.rawurlencode($cursor):'');
        $r=cm_api('ym',$shop,'POST',$path,['programTypes'=>['FBY'],'fake'=>false,
            'dates'=>['creationDateFrom'=>date('Y-m-d',$from),'creationDateTo'=>date('Y-m-d',$until)]]);
        $rows=$r['orders']??null;
        cm_require(!isset($r['paging'])||is_array($r['paging']),'Маркет не подтвердил данные о страницах.');
        $next=$r['paging']['nextPageToken']??'';
    }
    cm_require(is_array($rows)&&array_is_list($rows),'Площадка не вернула список заказов.');
    cm_require(is_string($next)&&strlen($next)<=8192,'Проверьте указатель страницы площадки.');
    $events=[];
    foreach($rows as $row){
        cm_require(is_array($row),'Проверьте формат записи площадки.');
        $event=cm_fbo_parse($market,$row,$sales);
        if(!$event)continue;
        $date=intdiv($event['date'],1000000);
        if($market==='wb')cm_require($date>=$from&&$date<$until,'WB вернул строку за другую дату.');
        // Ozon creation and processing can straddle midnight. Apply the user's outer date range.
        if($date<$run['start']||$date>=$run['end']+86400)continue;
        $events[]=$event;
    }
    $run['count']+=count($events);
    if($next!==''){
        $fingerprint=hash('sha256',$next);
        cm_require(!isset($run['seen'][$fingerprint])&&$next!==$cursor,'Площадка повторила страницу. Перезапустите чтение периода.');
        $run['seen'][$fingerprint]=true;
        $run['cursor']=$next;
    }elseif($market==='wb'&&!$sales)$run['sales']=true;
    else{
        $run['until']=$from;
        $run['cursor']='';$run['seen']=[];$run['sales']=false;
    }
    return [$events,$run];
}
function cm_fbo_enabled(string $channel):void {
    cm_require(isset(cm_fbo_channels(true)[$channel]),'Включите чтение заказов со склада площадки для этого магазина.');
    [$market,$shop]=explode('.',$channel);
    $field=match($market){'ozon'=>'ozon_client_id','ym'=>'ymarket_business_id','wb'=>'wb_token'};
    $identity=static function(int $id)use($field,$market){
        $value=(string)(mp_api_for_shop($id)[$field]??'');
        return $market==='wb'?(mp_wb_seller_hint($value)?:$value):$value;
    };
    $account=$identity((int)$shop);
    if($account==='')return; // cm_api will report the missing credential.
    foreach(cm_fbo_channels(true) as $other=>$_){
        if($other===$channel||!str_starts_with($other,$market.'.'))continue;
        $id=(int)explode('.',$other)[1];
        cm_require($identity($id)!==$account,'Чтение этого кабинета включено дважды. Оставьте один магазин.');
    }
}
function cm_fbo_pull(string $channel,string $lane):int {
    [$market,$shop]=explode('.',$channel);$shop=(int)$shop;
    $token=cm_id();$now=time();
    $stream=cm_tx(function()use($channel,$lane,$market,$token,$now){
        $s=q_one('SELECT * FROM cm_fbo_sync WHERE channel=? AND lane=? AND due<=?',[$channel,$lane,$now]);
        if(!$s||q_val("SELECT 1 FROM cm_fbo_sync WHERE channel=? AND ((token<>'' AND started>?) OR started>?)",
            [$channel,$now-300,$now-($market==='wb'?61:1)]))return null;
        q('UPDATE cm_fbo_sync SET token=?,started=? WHERE channel=? AND lane=?',[$token,$now,$channel,$lane]);
        return $s;
    });
    if(!$stream)return 0;
    try{
        cm_fbo_enabled($channel);
        $run=$stream['run']!==''?json_decode($stream['run'],true,16,JSON_THROW_ON_ERROR):null;
        if(!$run||$run['until']===$run['start']){
            cm_require($lane==='live','Чтение истории уже завершено.');
            $run=cm_fbo_window($market,date('Y-m-d',strtotime($market==='wb'?'-6 days':'-29 days')),date('Y-m-d'));
        }
        [$events,$run]=cm_fbo_page($market,$shop,$run);
        $done=$run['until']===$run['start'];
        $due=$done?($lane==='live'?time()+900:PHP_INT_MAX):time()+1;
        cm_tx(function()use($channel,$lane,$market,$shop,$token,$events,$run,$due){
            cm_require(q("UPDATE cm_fbo_sync SET run=?,due=?,updated=?,error='',token='' WHERE channel=? AND lane=? AND token=?",
                [cm_json($run),$due,time(),$channel,$lane,$token])->rowCount()===1,'Загрузка уже перезапущена.');
            foreach($events as $event)cm_fbo_save($market,$shop,$event);
        });
        return count($events);
    }catch(Throwable $e){
        q("UPDATE cm_fbo_sync SET error=?,due=?,token='' WHERE channel=? AND lane=? AND token=?",
            [cm_safe($e),time()+300,$channel,$lane,$token]);
        return 0;
    }
}
function cm_fbo_cycle(int $deadline):int {
    $enabled=cm_fbo_channels(true);
    if(!$enabled)return 0;
    foreach($enabled as $key=>$_)q("INSERT OR IGNORE INTO cm_fbo_sync(channel,lane) VALUES(?,'live')",[$key]);
    $n=0;
    foreach(q_all('SELECT channel,lane FROM cm_fbo_sync WHERE due<=? ORDER BY due,started',[time()]) as $s){
        if(time()>=$deadline)break;
        if(isset($enabled[$s['channel']]))$n+=cm_fbo_pull($s['channel'],$s['lane']);
    }
    return $n;
}

function cm_fbo_action(array $v,string $actor):array {
    cm_require(is_owner(),'Сверка и запуск импорта доступны владельцу.');
    return cm_tx(function()use($v,$actor){
        $task=$v['task']??'';
        if($task==='fbo_check'){
            $id=cm_int($v['id']??'',1,2147483647);
            $revision=cm_int($v['revision']??'',1);
            $note=cm_text($v['note']??'',250);
            cm_require(q('UPDATE cm_fbo SET checked=revision WHERE id=? AND revision=? AND checked<>revision',[$id,$revision])->rowCount(),
                'Запись уже сверена или обновлена. Откройте её заново.');
            cm_fbo_history(q_one('SELECT * FROM cm_fbo WHERE id=?',[$id]),$actor,'Сверено · '.$note);
            return ['text'=>'Сверка этой версии сохранена.'];
        }
        cm_require(in_array($task,['fbo_history','fbo_refresh'],true),'Выберите действие с заказами площадки.');
        $channel=cm_text($v['channel']??'',30);
        cm_fbo_enabled($channel);
        $market=explode('.',$channel)[0];
        $lane=$task==='fbo_refresh'?'live':'history';
        $run=$lane==='live'?'':cm_json(cm_fbo_window($market,cm_text($v['from']??'',10),cm_text($v['to']??'',10)));
        $s=q_one('SELECT * FROM cm_fbo_sync WHERE channel=? AND lane=?',[$channel,$lane]);
        if($s){
            cm_require($s['token']===''||$s['started']<time()-300,'Сейчас загружается страница. Повторите чуть позже.');
            $active=json_decode($s['run'],true);
            cm_require(!$active||$active['until']===$active['start']||$s['error']!==''||!empty($v['restart']),
                'Период ещё загружается. Дождитесь завершения или подтвердите перезапуск.');
        }
        q("INSERT INTO cm_fbo_sync(channel,lane,run) VALUES(?,?,?)
            ON CONFLICT(channel,lane) DO UPDATE SET run=excluded.run,due=0,token='',error=''",[$channel,$lane,$run]);
        cm_log('Чтение заказов площадки',$channel.' · '.($lane==='live'?'обновление':$v['from'].' — '.$v['to']),$actor);
        return ['text'=>'Загрузка поставлена в очередь. Ход работы виден в разделе «Загрузка и история».'];
    });
}

function cm_fbo_filter(array $filters):array {
    $where=['1=1'];$params=[];
    $channel=cm_text($filters['channel']??'',30,true);
    if($channel!==''){
        cm_require(isset(cm_channels_list()[$channel]),'Выберите магазин.');
        $where[]='o.market=? AND o.shop=?';
        array_push($params,...explode('.',$channel));
    }
    $from=cm_text($filters['from']??'',10,true);
    $to=cm_text($filters['to']??'',10,true);
    if($from!==''){$where[]='o.created>=?';$params[]=cm_fin_date($from);}
    if($to!==''){$where[]='o.created<?';$params[]=cm_fin_date($to)+86400;}
    cm_require($to===''||$from<=$to,'Конец периода раньше начала.');
    $state=cm_text($filters['state']??'',30,true);
    if($state!==''){
        cm_require(isset(CM_FBO_STATE[$state]),'Выберите статус заказа.');
        $where[]='o.state=?';$params[]=$state;
    }
    $missing='EXISTS(SELECT 1 FROM cm_fbo_items i WHERE i.sale=o.id AND i.product IS NULL)';
    $review=cm_text($filters['review']??'',20,true);
    $where[]=match($review){
        ''=>'1=1','missing'=>$missing,'unchecked'=>'o.checked<>o.revision','checked'=>'o.checked=o.revision',
        'issue'=>"(o.total IS NULL OR o.issue<>'' OR o.state='unknown')",default=>throw new DomainException('Проверьте отбор по сверке.')};
    $q=cm_text($filters['q']??'',250,true);
    if($q!==''){
        cm_wh_register();
        $where[]="(o.remote=? OR o.parent_no=? OR EXISTS(SELECT 1 FROM cm_fbo_items i WHERE i.sale=o.id AND
            (wh_upper(i.remote)=wh_upper(?) OR wh_upper(i.article)=wh_upper(?) OR wh_upper(i.sku)=wh_upper(?) OR instr(wh_upper(i.title),wh_upper(?)))))";
        array_push($params,...array_fill(0,6,$q));
    }
    return [implode(' AND ',$where),$params,$missing,compact('from','to','channel','state','review','q')];
}
function cm_fbo_summary(array $filters=[]):array {
    [$where,$params,$missing]=cm_fbo_filter($filters);
    return q_one("SELECT count(*) orders,coalesce(sum(o.qty),0) qty,
        count(CASE WHEN o.state='cancelled' THEN 1 END) cancelled,
        count(CASE WHEN o.state='delivered' THEN 1 END) delivered,
        CASE WHEN count(CASE WHEN o.state='delivered' AND o.total IS NULL THEN 1 END)=0
            THEN coalesce(sum(CASE WHEN o.state='delivered' THEN o.total END),0) END amount,
        count(CASE WHEN $missing THEN 1 END) unlinked,
        count(CASE WHEN o.checked<>o.revision THEN 1 END) unchecked
        FROM cm_fbo o WHERE $where",$params);
}
function cm_fbo_csv($stream,array $filters):void {
    [$where,$params]=cm_fbo_filter($filters);
    $channels=cm_fbo_channels();
    $rows=q("SELECT o.market,o.shop,o.remote,o.parent_no,o.created,o.warehouse,o.status,o.state,o.issue,
        o.checked=o.revision AS verified,i.remote offer,i.article,i.sku,i.title,i.qty,i.amount
        FROM cm_fbo o LEFT JOIN cm_fbo_items i ON i.sale=o.id WHERE $where ORDER BY o.created DESC,o.id DESC,i.id",$params);
    fwrite($stream,"\xEF\xBB\xBF");
    fputcsv($stream,['Магазин','Номер площадки','Заказ или корзина','Дата, МСК','Склад или кампания','Статус','Статус площадки',
        'Код товара','Артикул WB продавца','Артикул сайта','Товар','Штук','Сумма позиции, ₽','Сверено','Примечание'],';','"','');
    foreach($rows as $r){
        $channel=$r['market'].'.'.$r['shop'];
        $values=[$channels[$channel]??$channel,$r['remote'],$r['parent_no'],date('Y-m-d H:i:s',$r['created']),$r['warehouse'],
            CM_FBO_STATE[$r['state']],$r['status'],$r['offer'],$r['article'],$r['sku'],$r['title'],$r['qty'],
            $r['amount']===null?'':cm_decimal($r['amount']),$r['verified']?'Да':'Нет',$r['issue']];
        fputcsv($stream,array_map('cm_fin_csv_cell',$values),';','"','');
    }
}
function cm_fbo_export(array $filters):never {
    cm_require(is_owner(),'Выгрузка доступна владельцу.');
    cm_fbo_filter($filters);
    private_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avtom-fbo.csv"');
    $stream=fopen('php://output','w');
    cm_fbo_csv($stream,$filters);
    fclose($stream);exit;
}
