<?php
if(!defined('AVTOM'))exit;

const CM_CRM_CONSENT_SOURCE=[
    'existing'=>'Данные до обновления','register'=>'Регистрация','profile'=>'Профиль',
    'letter'=>'Ссылка в письме','address'=>'Смена адреса','record'=>'Изменение в базе',
];
function cm_crm_consent_source(int $customer,string $source,?int $campaign=null):void {
    // Always called inside the same transaction as the consent transition.
    q("UPDATE cm_crm_consent SET source=?,campaign=? WHERE source='record'
        AND id=(SELECT MAX(id) FROM cm_crm_consent WHERE customer=?)",[$source,$campaign,$customer]);
}
function cm_marketing_consent(int $customer,bool $active):void {
    cm_tx(function()use($customer,$active){
        $c=q_one('SELECT consent,generation FROM cm_customer WHERE id=?',[$customer]);
        cm_require($c&&$customer===($_SESSION['client']??0)&&$c['generation']===($_SESSION['generation']??0),
            'Для изменения подписки войдите в кабинет заново.');
        if((bool)$c['consent']===$active)return;
        q_upd('cm_customer',['consent'=>(int)$active,'consent_at'=>time()],$customer);
        cm_crm_consent_source($customer,'profile');
    });
}
function cm_crm_segment(array $v):array {
    $s=['bought_sku'=>cm_text($v['bought_sku']??'',120,true)];
    foreach(['purchases_from'=>1000000,'purchases_to'=>1000000,'quiet_days'=>365,'previous'=>2147483647] as $key=>$limit){
        $raw=cm_text($v[$key]??'',12,true);
        $s[$key]=$raw===''?null:cm_int($raw,$key==='previous'?1:0,$limit);
    }
    cm_require(($s['purchases_from']??0)<=($s['purchases_to']??1000000),'Проверьте границы количества покупок.');
    cm_require((($v['history']??'')!=='no'&&$s['purchases_to']!==0)||
        (!$s['purchases_from']&&$s['bought_sku']===''&&($v['history']??'')!=='yes'&&
         empty($v['received_from'])&&empty($v['received_to'])),'Для этой выборки нужны полученные заказы.');
    if($s['previous'])cm_require(q_val("SELECT 1 FROM cm_mkt_member WHERE campaign=? AND state='sent' LIMIT 1",
        [$s['previous']]),'Для этой рассылки пока нет принятых почтой писем.');
    return $s;
}
function cm_crm_conditions(array $segment,array &$where,array &$args):void {
    foreach(['purchases_from'=>'>=','purchases_to'=>'<='] as $key=>$operator){
        if(isset($segment[$key])){
            $where[]="COALESCE(sales.purchases,0) $operator CAST(? AS INTEGER)";
            $args[]=$segment[$key];
        }
    }
    if(!empty($segment['previous'])){
        $where[]="EXISTS(SELECT 1 FROM cm_mkt_member m WHERE m.campaign=? AND m.customer=c.id AND m.state='sent')";
        $args[]=$segment['previous'];
    }
    if(!empty($segment['quiet_days'])){
        $where[]="NOT EXISTS(SELECT 1 FROM cm_mkt_member m WHERE m.customer=c.id AND m.state IN ('sent','sending','review') AND m.updated>?)";
        $args[]=time()-86400*$segment['quiet_days'];
    }
    if(($segment['bought_sku']??'')!==''){
        $where[]="EXISTS(SELECT 1 FROM cm_crm_order o JOIN cm_line l ON l.sale=o.id
            WHERE o.customer=c.id AND o.net>0 AND wh_upper(l.sku)=wh_upper(?))";
        $args[]=$segment['bought_sku'];
    }
}
function cm_crm_summary():array {
    $totals=q_one('SELECT COUNT(*) customers,COALESCE(SUM(purchases>1),0) repeat,
        COALESCE(SUM(turnover),0) turnover,COALESCE(SUM(CASE WHEN purchases>1 THEN turnover ELSE 0 END),0) repeat_sales
        FROM cm_crm_sales');
    $cutoff=$totals['repeat']?q_val('SELECT turnover FROM cm_crm_sales WHERE purchases>1
        ORDER BY turnover DESC LIMIT 1 OFFSET '.intdiv($totals['repeat']-1,5)):null;
    return $totals+['cutoff'=>$cutoff];
}
function cm_crm_target(string $group):array {
    return match($group){
        'first'=>['purchases_from'=>1,'purchases_to'=>1],
        'repeat'=>['purchases_from'=>2],
        'top'=>['purchases_from'=>2,'turnover_from'=>cm_decimal(cm_crm_summary()['cutoff']??0)],
        'return'=>['history'=>'yes','received_to'=>date('Y-m-d',strtotime('-91 days'))],
        default=>[],
    };
}
function cm_crm_fraction(int $count,int $total):string {
    return $total?number_format(100*$count/$total,1,',',' ').'%':'—';
}
function cm_crm_response(int $campaign):array {
    // Each order counts once. Prefer a message carrying its exact coupon, otherwise
    // use the last accepted message before the purchase within the same 30-day window.
    $sales=q_one("WITH eligible AS (
        SELECT o.* FROM cm_mkt_member m JOIN cm_crm_order o ON o.customer=m.customer
        WHERE m.campaign=? AND m.state='sent' AND o.net>0
          AND o.created>m.updated AND o.created<=m.updated+2592000
    ), ranked AS (
        SELECT o.id,o.customer,o.net,m.campaign,m.updated,
            CASE WHEN c.coupon<>'' AND c.coupon=o.coupon THEN 1 ELSE 0 END matched,
            ROW_NUMBER() OVER (PARTITION BY o.id ORDER BY
                CASE WHEN c.coupon<>'' AND c.coupon=o.coupon THEN 0 ELSE 1 END,
                m.updated DESC,m.campaign DESC) priority
        FROM eligible o JOIN cm_mkt_member m ON m.customer=o.customer
        JOIN cm_mkt_campaign c ON c.id=m.campaign
        WHERE m.state='sent' AND o.created>m.updated AND o.created<=m.updated+2592000
    )
    SELECT COUNT(*) orders,COUNT(DISTINCT r.customer) buyers,COALESCE(SUM(r.net),0) turnover,
        COALESCE(SUM(r.matched),0) coupon_orders,COALESCE(SUM(r.matched*r.net),0) coupon_revenue,
        COUNT(DISTINCT CASE WHEN EXISTS(SELECT 1 FROM cm_crm_order old WHERE old.customer=r.customer AND old.net>0
            AND old.received<r.updated) THEN r.customer END) repeat_buyers
    FROM ranked r WHERE r.priority=1 AND r.campaign=?",[$campaign,$campaign]);
    $mail=q_one("SELECT COUNT(*) sent,MAX(updated) last_sent FROM cm_mkt_member WHERE campaign=? AND state='sent'",[$campaign]);
    $left=q_val("SELECT COUNT(DISTINCT customer) FROM cm_crm_consent WHERE source='letter' AND campaign=? AND active=0",[$campaign]);
    return $sales+$mail+['left'=>$left];
}

function cm_crm_segment_text(array $segment):string {
    $parts=[];
    $garage=$segment['garage']??'';
    $history=$segment['history']??'';
    if($garage!=='')$parts[]=CM_MKT_GARAGE[$garage]??'';
    if(($segment['model']??'')!=='')$parts[]='Модель «'.$segment['model'].'»';
    if($history!=='')$parts[]=$history==='yes'?'Есть полученные заказы':'Нет полученных заказов';
    foreach(['year'=>'Год выпуска','received'=>'Последнее получение','purchases'=>'Покупок','turnover'=>'Оборот','points'=>'Бонусы'] as $key=>$name){
        $range=[];
        foreach(['from'=>'от','to'=>'до'] as $edge=>$label){
            if(!isset($segment[$key.'_'.$edge]))continue;
            $n=(int)$segment[$key.'_'.$edge];
            $range[]=$label.' '.match($key){
                'received'=>date('d.m.Y',$n),
                'turnover','points'=>cm_rub($n),
                default=>$n,
            };
        }
        if($range)$parts[]=$name.' '.implode(' ',$range);
    }
    if(($segment['bought_sku']??'')!=='')$parts[]='Артикул '.$segment['bought_sku'];
    if(!empty($segment['previous']))$parts[]='Получатели письма №'.$segment['previous'];
    if(!empty($segment['quiet_days']))$parts[]='Перерыв между письмами от '.$segment['quiet_days'].' дн.';
    return implode(' · ',$parts)?:'Все подписчики с подтверждённой почтой';
}
