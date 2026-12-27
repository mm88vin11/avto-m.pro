<?php
if(!defined('AVTOM'))exit;

const CM_OZON_INBOUND=[
    'moving'=>'В пути к продавцу','at_pickup_point'=>'Ожидает продавца в пункте выдачи',
    'received'=>'Получен продавцом','utilization'=>'Направлен на утилизацию',
    'utilized'=>'Утилизирован','written_off'=>'Списан','looking_for'=>'Идёт поиск'
];
const CM_OZON_METHODS=['active'=>'Активен','forming'=>'Создаётся','closed'=>'Отключён','blocked'=>'Заблокирован','error'=>'Ошибка создания'];
const CM_OZON_STALE='Результаты поиска устарели. Найдите способы отгрузки заново.';
const CM_OZON_MISMATCH='Ozon не подтвердил связь возврата с этой посылкой. Сверьте номера, кабинет и стоимость товаров. Связь не изменена.';

// Keep only fields used in the decision. Drop phone, barcode, coordinates and opaque errors.
function cm_ozon_method_row($row):array {
    $message='Ozon не вернул полные условия отгрузки. Проверьте способ в кабинете.';
    cm_require(is_array($row)&&is_int($row['shipment_method_id']??null)&&is_string($row['name']??null)
        &&is_string($row['status']??null)&&isset(CM_OZON_METHODS[$row['status']])&&is_array($row['type']??null),$message);
    $id=cm_int($row['shipment_method_id'],1,99999999999);
    $name=cm_text($row['name'],255);
    $address=cm_text($row['full_address']??'',500,true);
    $status=$row['status'];
    $points=$row['type']['dropoff']??[];
    $flags=[];
    foreach(['is_bulky'=>'Крупногабаритная посылка','has_entrusted_acceptance'=>'Доверительная приёмка','arrival_pass_required'=>'Нужен пропуск'] as $flag=>$title){
        cm_require(is_bool($row[$flag]??null),$message);
        if($row[$flag])$flags[]=$title;
    }
    $handoff=$back=null;
    if($points){
        cm_require(is_int($points['dropoff_point_id']??null)&&is_int($points['return_point_id']??null),$message);
        $handoff=cm_int($points['dropoff_point_id'],1,999999999999);
        $back=cm_int($points['return_point_id'],1,999999999999);
    }
    $usable=$handoff&&$status==='active'&&empty($row['error']);
    return compact('id','name','address','status','handoff','back','flags','usable');
}
function cm_ozon_selection(string $key,array $api,string $revision):?array {
    $s=$_SESSION['cm_ozon_selection']??[];
    if($s&&$s['expires']<time()){
        unset($_SESSION['cm_ozon_selection']);
        return null;
    }
    if(!$s||$s['key']!==$key||$s['revision']!==$revision
        ||$s['route']!==hash('sha256',cm_json($api)))return null;
    return $s;
}
function cm_ozon_method_route(string $key,string $revision):array {
    $state=cm_conn_read(true);
    cm_require($revision===$state['revision'],'Настройки изменились. Обновите страницу перед сверкой.');
    $api=cm_cfg('delivery',[])[$key]??[];
    cm_require(($api['driver']??'')==='ozon-delivery'&&cm_cfg('network')===true,
        'Проверьте подключение Ozon Доставки и доступ к сети.');
    cm_conn_required($api,['client','secret']);
    return $api;
}
function cm_ozon_method_action(array $v,string $actor):array {
    cm_require(is_owner(),'Сверить способ отгрузки может владелец.');
    $op=$v['task']??'';
    $key=cm_text($v['key']??'',64);
    $revision=cm_text($v['revision']??'',64);
    $api=cm_ozon_method_route($key,$revision);
    $redirect=cm_page('connections').'?section=delivery&key='.rawurlencode($key).'#ozon-methods';
    $selection=cm_ozon_selection($key,$api,$revision);
    $rows=[];$query='';$next=null;
    if(in_array($op,['ozon_delivery_next','ozon_delivery_choose'],true)){
        cm_require($selection&&($v['token']??null)===$selection['token'],CM_OZON_STALE);
    }
    if(in_array($op,['ozon_delivery_search','ozon_delivery_next'],true)){
        $pagination=['limit'=>20];
        if($op==='ozon_delivery_next'){
            cm_require($selection['next']!==null,CM_OZON_STALE);
            $pagination['cursor']=$selection['next'];
            $query=$selection['query'];
        }else $query=cm_text($v['query']??'',100,true);
        $filters=['statuses'=>['active']];
        if($query!=='')$filters['name_search']=$query;
        $response=cm_http('POST',CM_OZON_DELIVERY.'v1/shipment-method/search',cm_shipping_headers($api,'shipment-method'),compact('filters','pagination'));
        $page=$response['shipment_methods']??null;
        cm_require(is_array($page)&&array_is_list($page)&&count($page)<=20,'Проверьте доступ к способам отгрузки Ozon.');
        foreach($page as $row){
            $data=cm_ozon_method_row($row);
            cm_require(!isset($rows[$data['id']]),'Способы отгрузки повторяются. Повторите поиск позже.');
            $rows[$data['id']]=$data;
        }
        $next=$response['next_cursor']??null;
        if($next==='')$next=null;
        cm_require($next===null||(is_string($next)&&strlen($next)<=4096&&$next!==($pagination['cursor']??null)),
            'Ozon не подтвердил следующую страницу. Уточните название и повторите поиск.');
        $text=$rows?'Проверьте условия отгрузки. Результаты действуют 10 минут.':'Способы на этой странице не найдены. Проверьте название и доступ приложения.';
    }else{
        $choose=$op==='ozon_delivery_choose';
        if($choose){
            $id=cm_int($v['method']??0,1,99999999999);
            cm_require(!empty($selection['rows'][$id]['usable']),CM_OZON_STALE);
            cm_require(empty($api['enabled'])&&cm_conn_tick($v,'confirm'),'Для замены отключите способ доставки и подтвердите выбор.');
        }else{
            cm_require($op==='ozon_delivery_verify','Выберите действие со способом отгрузки.');
            $id=cm_int($api['shipment_method_id']??0,1,99999999999);
        }
        $result=cm_http('POST',CM_OZON_DELIVERY.'v1/shipment-method/info',cm_shipping_headers($api,'shipment-method'),['shipment_method_ids'=>[$id]]);
        $items=$result['shipment_methods']??null;
        cm_require(is_array($items)&&count($items)===1&&($items[0]['shipment_method_id']??null)===$id,
            'Ozon не подтвердил выбранный способ отгрузки. Проверьте кабинет.');
        $data=cm_ozon_method_row($items[0]);
        if($choose){
            cm_require($data['usable']&&$data===$selection['rows'][$id],
                'Изменились условия отгрузки Ozon. Проверьте их и повторите поиск.');
            cm_tx(function()use($key,$revision,$api,$id,$selection,$actor){
                cm_require(cm_ozon_method_route($key,$revision)===$api&&$selection['expires']>=time(),CM_OZON_STALE);
                cm_require(!q_val("SELECT 1 FROM cm_order WHERE market='site' AND delivery=? AND state NOT IN ('cancelled','done') LIMIT 1",[$key]),
                    'Сначала завершите открытые заказы с этой доставкой. Для нового склада можно добавить отдельный способ.');
                $patch=cm_conn_read()['patch'];
                $patch['delivery'][$key]['shipment_method_id']=$id;
                cm_conn_write($patch);
                cm_log('Способ отгрузки Ozon сохранён',"$key · №$id",$actor);
            });
            unset($_SESSION['cm_ozon_selection']);
            return compact('redirect')+['text'=>'Способ отгрузки сохранён. Доставка остаётся выключенной.'];
        }
        $rows=[$id=>$data];
        $text=$data['usable']?'Ozon подтвердил способ отгрузки.':'Способ недоступен. Проверьте статус и пункт отгрузки в Ozon.';
    }
    cm_require(cm_ozon_method_route($key,$revision)===$api,CM_OZON_STALE);
    $_SESSION['cm_ozon_selection']=compact('key','revision','rows','next','query')+
        ['route'=>hash('sha256',cm_json($api)),'token'=>cm_id(),'expires'=>time()+600];
    return compact('redirect','text');
}

function cm_ozon_inbound_context(int $id):array {
    $o=cm_order($id);
    $api=cm_shipping_route($o,'ozon-delivery');
    $s=cm_shipment($id);
    cm_require(($s['driver']??'')==='ozon-delivery'&&!empty($s['remote'])&&!empty($s['tracking'])
        &&$s['tracking']===$o['tracking']&&($s['account_ref']??'')===cm_carrier_account($api),
        'Для этой посылки нужен подтверждённый номер отправления и исходное подключение Ozon.');
    return ['sale'=>$id,'api'=>$api,'posting'=>$s['tracking'],'order'=>$s['remote'],'account_ref'=>$s['account_ref'],
        'amount'=>$o['total']-$o['freight'],'method'=>cm_int($api['shipment_method_id']??0,1,99999999999)];
}
function cm_ozon_inbound_value($value,int $amount):bool {
    return ($value['currency_code']??null)==='RUB'&&is_string($value['amount']??null)
        &&preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/D',$value['amount'])&&cm_cents($value['amount'])===$amount;
}
function cm_ozon_inbound_time($value):int {
    $at=cm_shipping_timestamp($value);
    cm_require($at<=(time()+300)*1000000,'У статуса возврата дата в будущем. Повторите сверку позже.');
    return $at;
}
function cm_ozon_inbound_status($status):string {
    cm_require(is_string($status)&&isset(CM_OZON_INBOUND[$status]),'Новый статус возврата Ozon. Проверьте движение в кабинете.');
    return $status;
}
function cm_ozon_inbound_read(array $ctx,string $waybill):array {
    ['sale'=>$id,'api'=>$api,'posting'=>$posting,'order'=>$order,'amount'=>$amount,'method'=>$method]=$ctx;
    $headers=cm_shipping_headers($api,'return');
    $external='avtom-'.$id.'-1';
    $posts=cm_http('POST',CM_OZON_DELIVERY.'v1/posting/info',$headers,['posting_numbers'=>[$posting]])['postings']??null;
    $p=$posts[0]??[];
    cm_require(is_array($posts)&&count($posts)===1&&($p['posting_number']??null)===$posting&&($p['order_number']??null)===$order
        &&($p['posting_external_id']??null)===$external&&($p['delivery']['shipment_method_id']??null)===$method
        &&(!isset($p['declared_value'])||cm_ozon_inbound_value($p['declared_value'],$amount)),CM_OZON_MISMATCH);
    $items=cm_http('POST',CM_OZON_DELIVERY.'v1/return/info',$headers,['return_numbers'=>[$waybill]])['returns']??null;
    $r=$items[0]??[];
    // ReturnInfo has no posting_number. Never infer a link from waybill syntax, price or method alone.
    cm_require(is_array($items)&&count($items)===1&&($r['return_number']??null)===$waybill
        &&($r['return_external_id']??null)===$external&&($r['shipment_method_id']??null)===$method
        &&cm_ozon_inbound_value($r['declared_value']??null,$amount)
        &&in_array($r['return_type']??null,['client_return','cancellation'],true),CM_OZON_MISMATCH);
    $kind=$r['return_type'];
    $created=cm_ozon_inbound_time($r['created_at']??'');
    $status=cm_ozon_inbound_status($r['status']??'');
    $status_at=cm_ozon_inbound_time($r['status_changed_at']??'');
    $history=cm_http('POST',CM_OZON_DELIVERY.'v1/return/status-history',$headers,['return_number'=>$waybill])['status_history']??null;
    cm_require(is_array($history)&&array_is_list($history)&&count($history)<=500,'Не удалось проверить историю возврата. Повторите запрос позже.');
    $events=[$status_at=>$status];
    foreach($history as $event){
        $time=cm_ozon_inbound_time($event['changed_at']??'');
        $code=cm_ozon_inbound_status($event['return_status']??'');
        cm_require($time<=$status_at&&(!isset($events[$time])||$events[$time]===$code),
            'Статус и история Ozon расходятся. Повторите сверку позже.');
        $events[$time]=$code;
    }
    foreach($events as $code){
        if(in_array($code,['received','written_off','utilized'],true)){
            cm_require($code===$status,'История содержит другой итог возврата. Сверьте его в Ozon.');
        }
    }
    return compact('kind','created','status','status_at','events');
}
function cm_ozon_inbound_action(array $v,string $actor):array {
    cm_require(is_owner(),'Проверить обратную доставку может владелец.');
    $id=cm_int($v['id']??0,1,2147483647);
    $ctx=cm_ozon_inbound_context($id);
    if($v['task']==='ozon_delivery_refresh'){
        $waybill=q_val('SELECT waybill FROM cm_ozon_return WHERE sale=? AND id=?',[$id,cm_int($v['inbound']??0,1,2147483647)]);
        cm_require($waybill!==null,CM_OZON_MISMATCH);
    }else{
        cm_require($v['task']==='ozon_delivery_return'&&cm_conn_tick($v,'confirm')&&($v['posting']??null)===$ctx['posting'],
            'Сверьте исходное отправление и номер возврата в кабинете Ozon. Подтвердите связь с этим заказом.');
        $waybill=cm_shipping_identifier($v['waybill']??'');
    }
    $identity=['sale'=>$id,'posting'=>$ctx['posting'],'method'=>$ctx['method'],'account_ref'=>$ctx['account_ref'],'waybill'=>$waybill];
    $find=static fn()=>q_one('SELECT * FROM cm_ozon_return WHERE account_ref=? AND waybill=?',[$ctx['account_ref'],$waybill]);
    $before=$find();
    if($before)cm_require(!array_diff_assoc($identity,$before),CM_OZON_MISMATCH);
    $data=cm_ozon_inbound_read($ctx,$waybill);
    cm_tx(function()use($ctx,$id,$identity,$data,$find,$actor){
        cm_conn_read(true);
        cm_require(cm_ozon_inbound_context($id)===$ctx,'Подключение или заказ изменились. Повторите проверку возврата.');
        $record=$identity+['kind'=>$data['kind'],'created'=>$data['created']];
        $last=['status'=>$data['status'],'status_at'=>$data['status_at'],'checked'=>time()];
        $old=$find();
        $conflict='Статус расходится с сохранённой историей возврата. Проверьте кабинет Ozon.';
        if($old){
            cm_require(!array_diff_assoc($record,$old),CM_OZON_MISMATCH);
            cm_require($old['status_at']<=$last['status_at']&&($old['status']===$last['status']
                ||($old['status_at']<$last['status_at']&&!in_array($old['status'],['received','written_off','utilized'],true))),$conflict);
            $inbound=$old['id'];
            q_upd('cm_ozon_return',$last,$inbound);
        }else $inbound=q_ins('cm_ozon_return',$record+$last);
        foreach($data['events'] as $happened=>$status){
            $saved=q_val('SELECT status FROM cm_ozon_return_event WHERE inbound=? AND happened=?',[$inbound,$happened]);
            if($saved===null)q_ins('cm_ozon_return_event',compact('inbound','happened','status'));
            else cm_require($saved===$status,$conflict);
        }
        cm_log($old?'Сверка обратной доставки Ozon':'Привязка обратной доставки Ozon',"Заказ №$id · ".CM_OZON_INBOUND[$last['status']],$actor);
    });
    return ['redirect'=>cm_page('orders').'?id='.$id.'#ozon-return','text'=>'Движение возврата сверено. Деньги, заказ и остатки не изменились.'];
}
function cm_ozon_delivery_action(array $v,string $actor):array {
    cm_require(is_owner(),'Сверка Ozon Доставки доступна владельцу.');
    if(in_array($v['task']??null,['ozon_delivery_return','ozon_delivery_refresh'],true))return cm_ozon_inbound_action($v,$actor);
    return cm_ozon_method_action($v,$actor);
}
