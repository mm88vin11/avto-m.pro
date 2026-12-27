<?php
if(!defined('AVTOM'))exit;

const CM_WALLET_FLOW="CASE WHEN l.bonus<>0 THEN 'bonus' WHEN l.ref GLOB 'in:*' THEN 'in'
           WHEN l.ref GLOB 'out:*' THEN 'out' WHEN l.ref GLOB 'due:*' OR l.ref GLOB 'cancel:*' THEN 'due'
           WHEN l.ref GLOB 'payout:*' OR l.ref GLOB 'refund:*' THEN 'paid' ELSE 'other' END";
const CM_WALLET_LABELS=[
    'all'=>'Все операции','in'=>'Поступления','out'=>'Оплата заказов','due'=>'К возврату','paid'=>'Выплаченные возвраты','bonus'=>'Бонусы'
];
const CM_BUYER_STATES=['all'=>'Все заказы','work'=>'В работе','pay'=>'Ждут оплаты','done'=>'Получены','cancelled'=>'Отменены','returns'=>'С возвратами'];
function cm_client_list(int $cid,array $q):array {
    cm_require($cid>0,'Войдите в кабинет.');
    $status=$q['state']??'all';
    cm_require(is_string($status)&&isset(CM_BUYER_STATES[$status]),'Проверьте фильтр заказов.');
    $sale=cm_int($q['id']??0,0,2147483647);
    $page=cm_int($q['page']??1,1,100000);
    $needle=cm_text($q['query']??'',120,true);
    $w=['o.customer=?'];$args=[$cid];
    if($sale){$w[]='o.id=?';$args[]=$sale;}
    else{
        $w[]=match($status){
            'work'=>"o.state NOT IN ('done','cancelled')",
            'pay'=>"o.payment='pending' AND o.method<>'offline' AND o.state NOT IN ('done','cancelled')",
            'done'=>"o.state='done'",
            'cancelled'=>"o.state='cancelled'",
            'returns'=>"(o.payment IN ('refund_due','refunded') OR EXISTS (SELECT 1 FROM cm_return r WHERE r.sale=o.id))",
            default=>'1'
        };
        if($needle!==''){
            // SQLite's built-in lower() only folds ASCII. Keep Russian titles searchable too.
            db()->sqliteCreateFunction('cm_history_fold',static fn($s)=>mb_strtolower((string)$s),1);
            $w[]='(o.id=? OR EXISTS (SELECT 1 FROM cm_line l WHERE l.sale=o.id AND (instr(cm_history_fold(l.sku),?)>0 OR instr(cm_history_fold(l.title),?)>0)))';
            $n=ltrim($needle,"№# ");
            $args[]=ctype_digit($n)?(int)$n:0;
            $args[]=mb_strtolower($needle);$args[]=mb_strtolower($needle);
        }
    }
    $where=implode(' AND ',$w);
    $total=(int)q_val("SELECT count(*) FROM cm_order o WHERE $where",$args);
    $pages=max(1,(int)ceil($total/10));$page=min($page,$pages);
    $orders=q_all("SELECT o.* FROM cm_order o WHERE $where ORDER BY o.id DESC LIMIT 10 OFFSET ".(($page-1)*10),$args);
    return compact('orders','total','page','pages','status','needle','sale');
}
function cm_wallet_filters(int $cid,array $q):array {
    cm_require($cid>0,'Войдите в кабинет.');
    $period=cm_int($q['days']??0,0,365);
    $type=$q['flow']??'all';$sale=cm_int($q['sale']??0,0,2147483647);
    cm_require(in_array($period,[0,30,90,365],true)&&is_string($type)&&isset(CM_WALLET_LABELS[$type]),'Проверьте параметры истории операций.');
    if($sale)cm_order($sale,$cid);
    $page=cm_int($q['page']??1,1,100000);
    $from=$period?strtotime('today -'.($period-1).' days'):0;
    $w='l.customer=? AND l.created>=?';$args=[$cid,$from];
    if($sale){$w.=' AND l.sale=?';$args[]=$sale;}
    return compact('w','args','type','period','page','sale');
}
/** Never infer spend from the absolute value of a ledger amount. A payment creates two linked entries. */
function cm_wallet_report(int $cid,array $q):array {
    ['w'=>$w,'args'=>$args,'type'=>$type,'period'=>$period,'page'=>$page,'sale'=>$sale]=cm_wallet_filters($cid,$q);
    $flow=CM_WALLET_FLOW;
    $totals=q_one("SELECT COALESCE(SUM(CASE WHEN ($flow)='in' THEN l.amount END),0) incoming,
        COALESCE(SUM(CASE WHEN ($flow)='out' THEN -l.amount END),0) spent,
        COALESCE(SUM(CASE WHEN ($flow)='paid' THEN -l.amount END),0) refunded,
        COALESCE(SUM(CASE WHEN l.bonus>0 THEN l.bonus END),0) added,
        COALESCE(SUM(CASE WHEN l.bonus<0 THEN -l.bonus END),0) used
        FROM cm_ledger l WHERE $w",$args);
    if($type!=='all'){$w.=" AND ($flow)=?";$args[]=$type;}
    $total=(int)q_val("SELECT COUNT(*) FROM cm_ledger l WHERE $w",$args);
    $pages=max(1,(int)ceil($total/25));$page=min($page,$pages);
    $entries=q_all("SELECT l.id,l.kind,l.amount,l.bonus,l.created,o.id sale,$flow category FROM cm_ledger l
        LEFT JOIN cm_order o ON o.id=l.sale AND o.customer=l.customer
        WHERE $w ORDER BY l.id DESC LIMIT 25 OFFSET ".(($page-1)*25),$args);
    $lines=[];$ids=array_filter(array_unique(array_column($entries,'sale')));
    if($ids){
        $s=implode(',',array_map('intval',$ids));
        foreach(q_all("SELECT l.sale,l.title,l.sku,l.qty,l.price FROM cm_line l JOIN cm_order o ON o.id=l.sale
            WHERE o.customer=? AND o.id IN ($s) ORDER BY l.id",[$cid]) as $row)$lines[$row['sale']][]=$row;
    }
    return compact('totals','period','page','pages','total','sale','type','entries','lines');
}
function cm_wallet_csv(int $cid,array $q):never {
    ['w'=>$where,'args'=>$args,'type'=>$type]=cm_wallet_filters($cid,$q);
    if($type!=='all'){$where.=' AND ('.CM_WALLET_FLOW.')=?';$args[]=$type;}
    $rows=q("SELECT l.kind,l.amount,l.bonus,l.created,o.id sale,
        (SELECT group_concat(leftline.sku||' × '||leftline.qty,', ') FROM cm_line leftline WHERE leftline.sale=o.id) items
        FROM cm_ledger l LEFT JOIN cm_order o ON o.id=l.sale AND o.customer=l.customer
        WHERE $where ORDER BY l.id DESC LIMIT 25001",$args);
    $stream=fopen('php://temp/maxmemory:1048576','w+b');
    fwrite($stream,"\xEF\xBB\xBF");$n=0;
    fputcsv($stream,['Дата','Операция','Номер заказа','Сумма ₽','Бонусы ₽','Артикулы и количество'],';','"','');
    foreach($rows as $e){
        cm_require(++$n<=25000&&ftell($stream)<25000000,'Для выгрузки выберите меньший период или конкретный заказ.');
        $cells=[date('Y-m-d H:i:s',$e['created']),$e['kind'],$e['sale']??'',cm_decimal($e['amount']),cm_decimal($e['bonus']),$e['items']??''];
        fputcsv($stream,array_map('cm_fin_csv_cell',$cells),';','"','');
    }
    rewind($stream);private_headers();header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avto-m-operations-'.date('Ymd').'.csv"');
    fpassthru($stream);fclose($stream);exit;
}
function cm_repeat_catalog(int $cid,int $sale):array {
    cm_require($cid>0,'Войдите в кабинет.');
    $order=cm_order($sale,$cid);
    cm_require($order['market']==='site'&&in_array($order['state'],['done','cancelled'],true),'Для повтора откройте полученный или отменённый заказ.');
    $old=q_all('SELECT product,title,sku,qty,price FROM cm_line WHERE sale=? ORDER BY id',[$sale]);
    cm_require($old&&count($old)<=100,'Для этого заказа выберите детали заново в каталоге.');
    $ids=array_unique(array_column($old,'product'));$s=implode(',',array_map('intval',$ids));
    $products=products_all(false,true,$ids,false);
    $stock=array_column(q_all("SELECT * FROM cm_sale_stock WHERE product IN ($s)"),null,'product');
    $result=[];
    foreach($old as $l){
        $id=$l['product'];$p=$products[$id]??null;$r=$stock[$id]??null;
        $price=$r['price']??(int)round(100*($p['site_offer']['current']??0));
        $available=$r&&$p&&!empty($p['published'])&&$price>0?min(99,max(0,$r['qty']-$r['buffer'])):0;
        if(isset($result[$id])){$result[$id]['qty']+=$l['qty'];continue;}
        $result[$id]=['id'=>$id,'title'=>$available?$p['name']:$l['title'],'sku'=>$available?$p['sku']:$l['sku'],
            'was'=>$l['price'],'price'=>$available?$price:null,'qty'=>$l['qty'],'available'=>$available];
    }
    return $result;
}
function cm_repeat_items(int $cid,int $sale,array $in):array {
    $rows=cm_repeat_catalog($cid,$sale);
    $selected=$in['again']??[];$qty=$in['pieces']??[];
    cm_require(is_array($selected)&&$selected&&is_array($qty),'Отметьте хотя бы один доступный товар.');
    $items=[];
    foreach($selected as $id=>$on){
        cm_require(isset($rows[$id])&&$rows[$id]['available']>0&&$on==='1','Доступность изменилась. Сверьте выбранные товары.');
        $n=cm_int($qty[$id]??0,1,99);
        cm_require($n<=$rows[$id]['available'],'Количество на складе изменилось. Уменьшите число деталей и повторите проверку.');
        $items[]=['id'=>$id,'qty'=>$n];
    }
    return $items;
}
