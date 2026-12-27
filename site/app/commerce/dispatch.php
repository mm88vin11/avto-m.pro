<?php
if(!defined('AVTOM'))exit;

// Route fingerprints never contain customer data or raw marketplace credentials.
const CM_DISPATCH_DOC=['pick'=>'Лист подбора','item'=>'Товарная','label'=>'Транспортная','shipping'=>'Этикетка доставки'];
const CM_DISPATCH_LIMIT=100;
function cm_dispatch_url(int $id):string {return cm_page('orders').'?id='.$id;}
function cm_dispatch_event(int $sale,string $kind,string $actor,string $details):void {
    q_ins('cm_dispatch_event',compact('sale','kind','actor','details')+['created'=>time()]);
    cm_log($kind,"Заказ №$sale · ".$details,$actor);
}
function cm_dispatch_route(array $o):array {
    $sale=$o['id'];$market=$o['market'];$shop=$o['shop'];
    $links=q_all('SELECT DISTINCT a.product,l.remote,l.warehouse FROM cm_line a LEFT JOIN cm_link l
        ON l.product=a.product AND l.market=? AND l.shop=? WHERE a.sale=? ORDER BY a.product',[$market,$shop,$sale]);
    $warehouses=array_values(array_unique(array_column($links,'warehouse')));
    $location=(string)($warehouses[0]??'');
    $complete=count($warehouses)===1&&!!$links&&!in_array(null,array_column($links,'remote'),true);
    $context=null;
    if($complete)try{$context=cm_inventory_context("$market.$shop");}catch(DomainException $e){/* require a manual check */}
    $configured=$context&&($market==='avito'||$context['location']===$location);
    $scope=hash('sha256',cm_json([$market,$shop,$context['identity']??null]));
    $source=cm_json($links);
    $row=q_one('SELECT * FROM cm_dispatch_route WHERE sale=?',[$sale]);
    $same=$row&&$row['scope']===$scope&&$row['source']===$source;
    $verified=$configured&&$same&&$row['verified'];
    $stamp=hash('sha256',cm_json([$sale,$o['remote'],$scope,$source,$row,$configured]));
    return compact('location','complete','configured','scope','source','row','same','verified','stamp');
}
function cm_dispatch_origin(array $o,?array $route):string {
    if(!$route)return $o['delivery']==='pickup'?'Сайт · Самовывоз':'Сайт · Доставка';
    $key=$o['market'].'.'.$o['shop'];
    $origin=cm_wh_channels()[$key]??(CM_MARKETS[$o['market']].' · №'.$o['shop']);
    if($o['market']!=='avito'){
        $place=$route['row']['location']??'';
        $origin.=$place!==''?' · '.($o['market']==='ym'?'кампания ':'склад ').$place:' · склад не сохранён';
    }
    return $origin;
}
function cm_dispatch_capture(int $sale,array $event):void {
    $order=cm_order($sale);
    $r=cm_dispatch_route($order);
    cm_require($r['complete'],'В одном заказе разные склады. Проверьте отправления и привязки до резервирования.');
    $verified=$r['configured'];
    if($order['market']!=='avito')foreach($event['items'] as $item){
        if(!isset($item['warehouse']))$verified=false;
    }
    q_ins('cm_dispatch_route',['sale'=>$sale,'location'=>$r['location'],'scope'=>$r['scope'],'source'=>$r['source'],
        'verified'=>(int)$verified,'actor'=>'Импорт','reason'=>$verified?'Склад из заказа':'Нужна сверка','revision'=>1,'updated'=>time()]);
}
function cm_dispatch_verify(array $v,string $actor):array {
    cm_require(is_owner()&&($v['confirm']??null)==='1','Подтвердить склад может только владелец.');
    $sale=cm_int($v['id']??'',1,2147483647);$o=cm_order($sale);
    cm_require($o['market']!=='site'&&$o['state']!=='cancelled','Проверьте состояние заказа перед сверкой склада.');
    $r=cm_dispatch_route($o);
    cm_require(!$r['verified']&&$r['configured']&&$r['stamp']===($v['stamp']??null),
        'Проверьте магазин, склад и привязки всех товаров, затем обновите страницу.');
    $reason=cm_text($v['reason']??'',400);
    cm_require(mb_strlen($reason)>=8,'Укажите документ или данные сверки в кабинете.');
    $reference=$r['row'];
    if($reference){
        cm_require($reference['source']===$r['source'],'Товары или склад отличаются от сохранённых в заказе. Восстановите исходную привязку.');
        if($o['market']==='avito'&&!$r['same']){
            q('DELETE FROM cm_label WHERE sale=?',[$sale]);
            q('DELETE FROM cm_dispatch_label WHERE sale=?',[$sale]);
        }
    }
    q('INSERT INTO cm_dispatch_route(sale,location,scope,source,verified,actor,reason,revision,updated)
        VALUES(?,?,?,?,1,?,?,1,?) ON CONFLICT(sale) DO UPDATE SET scope=excluded.scope,verified=1,
        actor=excluded.actor,reason=excluded.reason,revision=revision+1,updated=excluded.updated',
        [$sale,$r['location'],$r['scope'],$r['source'],$actor,$reason,time()]);
    cm_dispatch_event($sale,'Проверен склад',$actor,CM_MARKETS[$o['market']].' · №'.$o['shop'].' · '.$r['location'].' · '.$reason);
    return ['text'=>'Привязки заказа и склад подтверждены.','redirect'=>cm_dispatch_url($sale)];
}
function cm_dispatch_active(int $sale):bool {
    return (bool)q_val('SELECT active FROM cm_dispatch_handoff WHERE sale=?',[$sale]);
}
function cm_dispatch_lines(int $sale):array {
    return q_all('SELECT l.id,l.sku,l.title,l.product,l.qty,l.picked,s.version FROM cm_line l
        LEFT JOIN cm_package_line s ON s.line=l.id WHERE l.sale=? ORDER BY l.id',[$sale]);
}
function cm_dispatch_code(int $sale):string {
    // A sorting reference printed on local paperwork, never an access token.
    return 'D'.$sale.'-'.sprintf('%05d',hexdec(substr(hash('sha256','dispatch-'.$sale),0,7))%100000);
}
function cm_dispatch_barcode(int $sale):string {
    $code=cm_dispatch_code($sale);
    // Code 39, 3:1 wide/narrow ratio, quiet zone on both sides.
    $symbols=['000110100','100100001','001100001','101100000','000110001',
        '100110000','001110000','000100101','100100100','001100100',
        'D'=>'000011001','-'=>'010000101','*'=>'010010100'];
    $x=12;$bars='';
    foreach(str_split('*'.$code.'*') as $letter){
        foreach(str_split($symbols[$letter]) as $index=>$wide){
            $w=$wide==='1'?3:1;
            if(!($index%2))$bars.='<rect x="'.$x.'" y="0" width="'.$w.'" height="36"/>';
            $x+=$w;
        }
        $x++;
    }
    $width=$x+12;
    return '<div><svg xmlns="http://www.w3.org/2000/svg" width="100%" height="42" preserveAspectRatio="xMinYMid meet" viewBox="0 0 '.$width.' 42" role="img" aria-label="Код передачи '.$code.'"><rect width="'.$width.'" height="42" fill="white"/><g fill="black" transform="translate(0 3)">'.$bars.'</g></svg><small>'.$code.'</small></div>';
}
function cm_dispatch_ticket_state(array $o,string $doc,int $part=1):array {
    $sale=$o['id'];$site=$o['market']==='site';
    cm_require(isset(CM_DISPATCH_DOC[$doc])&&$o['state']!=='cancelled','Для этого заказа печать недоступна.');
    $lines=cm_dispatch_lines($sale);
    cm_require($lines,'Заказ без позиций. Сверьте его состав.');
    $pages=$doc==='item'?intdiv(array_sum(array_column($lines,'qty'))+CM_DISPATCH_LIMIT-1,CM_DISPATCH_LIMIT):1;
    cm_require($part>=1&&$part<=$pages,'Выберите существующую часть документа.');
    $route=$site||$doc==='item'?null:cm_dispatch_route($o);
    $parts=[$sale,$doc,$o['market'],$o['shop'],$o['remote']];
    if($doc==='label'){
        cm_require(!$site&&$route['verified'],'Для транспортной этикетки подтвердите кабинет и склад заказа.');
        $parts[]=$route['stamp'];
    }
    if($doc==='shipping'){
        $ship=$site?cm_shipment($sale):null;
        cm_require($site&&$o['delivery']!=='pickup'&&$ship&&$ship['remote']&&$ship['tracking']&&$ship['tracking']===$o['tracking'],
            'Этикетка доступна владельцу для подтверждённого отправления.');
        cm_dispatch_shipping_guard($o,$ship);
        $parts[]=[$ship['driver'],$ship['remote'],$ship['tracking'],$ship['account_ref']??null,$o['address']];
    }
    if($doc==='pick')$parts[]=[$o['state'],$o['recipient'],$o['phone'],$o['address'],$o['payment'],$route['stamp']??''];
    else foreach($lines as &$line)unset($line['picked']);
    unset($line);
    $stamp=hash('sha256',cm_json([$parts,$lines]));
    $last=(int)q_val('SELECT max(printed) FROM cm_dispatch_print WHERE sale=? AND document=? AND part=?',[$sale,$doc,$part]);
    // Old confirmations remain visible but cannot prove an up-to-date document.
    $legacy=(int)q_val('SELECT max(id) FROM cm_print WHERE sale=? AND kind=?',[$sale,CM_DISPATCH_DOC[$doc]]);
    $last=max($last,$legacy);
    return compact('sale','doc','part','pages','stamp','last');
}
function cm_dispatch_issue(array $state,string $actor):string {
    $tickets=array_filter($_SESSION['cm_dispatch_tickets']??[],fn($r)=>$r['until']>time());
    $token=cm_id();
    $tickets[$token]=$state+compact('actor')+['until'=>time()+900,'digest'=>in_array($state['doc'],['label','shipping'],true)?'':$state['stamp']];
    $_SESSION['cm_dispatch_tickets']=array_slice($tickets,-40,null,true);
    return $token;
}
function cm_dispatch_ticket(array $v,string $actor):array {
    $token=cm_text($v['ticket']??'',32);
    $ticket=$_SESSION['cm_dispatch_tickets'][$token]??null;
    cm_require($ticket&&$ticket['actor']===$actor&&$ticket['until']>time()&&$ticket['sale']===cm_int($v['id']??'',1,2147483647),
        'Откройте документ заново. Печать можно подтвердить в течение 15 минут.');
    $fresh=cm_dispatch_ticket_state(cm_order($ticket['sale']),$ticket['doc'],$ticket['part']);
    cm_require($fresh['stamp']===$ticket['stamp']&&$fresh['last']===$ticket['last'],'Документ или история печати изменились. Обновите страницу.');
    return $ticket+compact('token');
}
function cm_dispatch_pdf(array $v,string $actor):?string {
    cm_require(admin_can('commerce'),'Нет доступа к документам заказа.');
    $t=cm_dispatch_ticket($v,$actor);$id=$t['sale'];$doc=$t['doc'];
    cm_require(!$t['digest']&&(($v['task']==='shipping_label'&&$doc==='shipping')||($v['task']==='dispatch_label'&&$doc==='label')),
        'Этикетка уже открыта или не соответствует запросу.');
    $pdf=$doc==='label'?cm_label(cm_order($id)):cm_shipping_label($id);
    if($pdf===null)return null;
    cm_require(str_starts_with($pdf,'%PDF-')&&strlen($pdf)<12000000,'Сервис не подтвердил файл PDF.');
    cm_dispatch_ticket($v,$actor);
    $_SESSION['cm_dispatch_tickets'][$t['token']]['digest']=hash('sha256',$pdf);
    cm_log('Получена этикетка доставки',"Заказ №$id",$actor);
    return $pdf;
}
function cm_dispatch_confirm(array $v,string $actor):array {
    cm_require(admin_can('commerce')&&($v['confirm']??null)==='1','Подтвердите успешную печать документа.');
    return cm_tx(function()use($v,$actor){
        $t=cm_dispatch_ticket($v,$actor);
        cm_require($t['digest']!=='','Сначала получите PDF именно этого заказа.');
        $reason=$t['last']?cm_text($v['reason']??'',300):'';
        if($t['last'])cm_require(mb_strlen($reason)>=4,'Укажите причину повторной печати.');
        $sale=$t['sale'];$document=$t['doc'];
        $kind=CM_DISPATCH_DOC[$document].($t['pages']>1?' · часть '.$t['part'].' из '.$t['pages']:'');
        $printed=q_ins('cm_print',compact('sale','actor','kind')+['created'=>time()]);
        q_ins('cm_dispatch_print',compact('sale','printed','document','reason')+array_intersect_key($t,array_flip(['stamp','part','pages','digest','token'])));
        unset($_SESSION['cm_dispatch_tickets'][$t['token']]);
        cm_log($reason?'Повторная печать':'Подтверждена печать',"Заказ №$sale · ".$kind.($reason?' · '.$reason:''),$actor);
        return ['text'=>'Печать документа подтверждена.','redirect'=>cm_dispatch_url($sale).'#prints'];
    });
}

function cm_dispatch_shipping_guard(array $o,array $ship):void {
    cm_shipping_transition($o,'shipped');
    if(isset($ship['account_ref'])){
        cm_conn_read(true);
        $cfg=cm_cfg('delivery',[])[$o['delivery']]??[];
        cm_require($ship['account_ref']===cm_carrier_account($cfg),'Восстановите подключение, с которым создана посылка.');
    }
    if($ship['driver']==='ozon-delivery')cm_require(in_array($ship['status'],CM_OZON_PRINTABLE,true),
        'Сверьте готовность отправления в Ozon.');
}
function cm_dispatch_status(array $o):array {
    $sale=$o['id'];$site=$o['market']==='site';$pickup=$site&&$o['delivery']==='pickup';
    $route=$site?null:cm_dispatch_route($o);
    $last=q_one('SELECT * FROM cm_dispatch_handoff WHERE sale=?',[$sale]);
    $active=(bool)($last['active']??false);
    $items=cm_dispatch_lines($sale);
    $issues=[];$receipts=[];$required=['item'];$reference=$site?$o['tracking']:$o['remote'];
    if($o['state']!==($pickup?'ready':'packed'))$issues['state']=$pickup?'Подтвердите готовность к выдаче':'Завершите сборку';
    if(!$items||array_filter($items,fn($l)=>$l['picked']!==$l['qty'])||cm_pick_active($sale))$issues['state']='Завершите проверку всех позиций';
    if($site&&$o['payment']!=='paid')$issues['payment']='Подтвердите получение оплаты';
    if(!$site&&($o['payment']!=='external'||$o['delivery']!=='market'||$o['method']!=='market'))
        $issues['state']='Сверьте оплату и тип заказа';
    $debts=q_all('SELECT DISTINCT coalesce(a.sku,l.sku) sku,s.qty FROM cm_line l LEFT JOIN cm_package_snapshot a ON a.line=l.id
        LEFT JOIN cm_stock s ON s.product=coalesce(a.component,l.product) WHERE l.sale=? AND (s.product IS NULL OR s.qty<0) ORDER BY sku',[$sale]);
    if($debts)$issues['debt']='Сверьте дефицит · '.implode(', ',array_column($debts,'sku'));
    if(!$site){
        if(!$route['verified'])$issues['route']='Подтвердите склад заказа';
        $required[]='label';
    }elseif(!$pickup){
        $shipping=cm_shipment($sale);
        if(!$reference||!$shipping||$shipping['tracking']!==$reference||!$shipping['remote'])
            $issues['route']='Проверьте отправление и номер отслеживания';
        else try{cm_dispatch_shipping_guard($o,$shipping);}
            catch(DomainException $e){$issues['route']=$e->getMessage();}
        if(in_array($shipping['driver']??'',CM_SHIPPING_RATES,true))$required[]='shipping';
    }
    foreach($required as $doc){
        try{$s=cm_dispatch_ticket_state($o,$doc);}
        catch(DomainException $e){$issues['print']='Нужны актуальные документы';continue;}
        $history=q_one('SELECT count(DISTINCT part) n,max(printed) last FROM cm_dispatch_print WHERE sale=? AND document=? AND stamp=?',
            [$sale,$doc,$s['stamp']]);
        $receipts[$doc]=['pages'=>$s['pages'],'actual'=>$history['n'],'last'=>$history['last']];
        if($history['n']!==$s['pages'])$issues['print']=($doc==='item'?'Подтвердите товарные наклейки':'Подтвердите этикетку отправления');
    }
    $stamp=hash('sha256',cm_json([$sale,$o['state'],$o['payment'],$items,$reference,$route['stamp']??null,$shipping['status']??null,$shipping['remote']??null,$debts,$last,$receipts]));
    return compact('issues','stamp','receipts','route','last','active','reference','items','pickup');
}
function cm_dispatch_action(array $v,string $actor):array {
    cm_require(admin_can('commerce'),'Нет доступа к контролю передачи.');
    return cm_tx(function()use($v,$actor){
        if($v['task']==='dispatch_route')return cm_dispatch_verify($v,$actor);
        $sale=cm_int($v['id']??'',1,2147483647);$o=cm_order($sale);
        $state=cm_dispatch_status($o);
        cm_require(($v['stamp']??null)===$state['stamp']&&($v['confirm']??null)==='1',
            'Данные заказа или отметки изменились. Повторите сверку.');
        if($v['task']==='dispatch_undo'){
            cm_require(is_owner()&&$state['active']&&!in_array($o['state'],['shipped','done','cancelled'],true),
                'Снять ошибочную отметку до отгрузки может только владелец.');
            $details=cm_text($v['reason']??'',400);
            cm_require(mb_strlen($details)>=8,'Укажите причину и где находится товар.');
            $kind='Отметка передачи снята';$active=0;
        }else{
            cm_require($v['task']==='dispatch_handoff'&&!$state['active']&&!$state['issues'],'Передача недоступна. Проверьте документы и состояние заказа.');
            $code=strtoupper(cm_text($v['code']??'',40));
            cm_require($code===cm_dispatch_code($sale),'Код относится к другому заказу. Сверьте этикетку.');
            if(!$state['pickup'])cm_require(cm_text($v['reference']??'',200)===(string)$state['reference'],
                'Номер на упаковке не совпадает с отправлением. Проверьте посылку.');
            $details=$code.($state['pickup']?' · Самовывоз':' · '.$state['reference']).' · '.CM_MARKETS[$o['market']].
                ($o['market']==='site'?'':' · магазин №'.$o['shop'].' · '.$state['route']['location']);
            $kind='Передача проверена';$active=1;
        }
        q('INSERT INTO cm_dispatch_handoff(sale,revision,active,stamp,actor,updated) VALUES(?,1,?,?,?,?)
            ON CONFLICT(sale) DO UPDATE SET revision=revision+1,active=excluded.active,stamp=excluded.stamp,actor=excluded.actor,updated=excluded.updated',
            [$sale,$active,$state['stamp'],$actor,time()]);
        cm_dispatch_event($sale,$kind,$actor,$details);
        return ['text'=>$kind." · заказ №$sale. Статусы площадки и доставки сохранены.",
            'redirect'=>cm_page('orders').'?dispatch=1'];
    });
}

function cm_dispatch_ack(array $state,string $ticket):string {
    $id=$state['sale'];$repeat=$state['last']>0;
    return cm_form('print',compact('id','ticket'),'cm-stack',cm_dispatch_url($id)).
        ($repeat?cm_field('reason','Причина повторной печати','','text',true,'minlength="4" maxlength="300"'):'').
        cm_check('confirm','Принтер выдал документ полностью. Проверил заказ №'.$id,false,true).
        cm_end($repeat?'Отметить повторную печать':'Подтвердить печать',false);
}
function cm_dispatch_pdf_controls(array $o,string $actor,string $doc,string $label):void {
    try{$state=cm_dispatch_ticket_state($o,$doc);}
    catch(DomainException $e){cm_empty($e->getMessage());return;}
    $ticket=cm_dispatch_issue($state,$actor);$id=$o['id'];
    echo '<div class="cm-stack"><form method="post" action="'.cm_dispatch_url($id).'" target="_blank" class="cm-actions">'.csrf_field().
        cm_hidden('task',$doc==='label'?'dispatch_label':'shipping_label').cm_hidden('id',$id).cm_hidden('ticket',$ticket).
        cm_end($label,false).'<small>PDF откроется отдельно. После печати вернитесь сюда, чтобы сохранить отметку.</small>'.
        cm_dispatch_ack($state,$ticket).'</div>';
}
