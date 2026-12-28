<?php
if(!defined('AVTOM'))exit;

const CM_UNIFIED_ORIGIN=[''=>'Все склады','store'=>'Склад магазина','platform'=>'Склады площадок',
    'ozon'=>'Ozon FBO','ym'=>'Яндекс Маркет FBY','wb'=>'Wildberries FBW'];
const CM_UNIFIED_STATUS=[''=>'Все статусы','work'=>'До отгрузки','shipping'=>'В пути и на выдаче',
    'received'=>'Получены','cancelled'=>'Отменены','returns'=>'Возвраты','check'=>'Проверить совпадения и ошибки'];
const CM_UNIFIED_SIZE=40;

function cm_unified_filter(array $v):array {
    cm_require(is_owner(),'Общий список заказов доступен владельцу.');
    $channel=cm_text($v['channel']??'',40,true);
    $origin=cm_text($v['origin']??'',12,true);
    $status=cm_text($v['status']??'',14,true);
    cm_require($channel===''||isset(cm_channels_list()[$channel]),'Выберите магазин из списка.');
    cm_require(isset(CM_UNIFIED_ORIGIN[$origin],CM_UNIFIED_STATUS[$status]),'Проверьте склад и статус в фильтре.');
    $from=cm_text($v['from']??'',10,true);
    $to=cm_text($v['to']??'',10,true);
    if($from!=='')cm_fin_date($from);
    if($to!=='')cm_fin_date($to);
    cm_require($to===''||$from<=$to,'Конец периода раньше начала.');
    $q=cm_text($v['q']??'',250,true);
    $page=cm_int($v['page']??1,1,10000000);
    return compact('channel','origin','status','from','to','q','page');
}

function cm_unified_url(array $filter=[]):string {
    return cm_page('orders').'?'.http_build_query(['unified'=>1]+array_filter($filter,static fn($v)=>$v!==''));
}
function cm_unified_back(array $v,string $source,int $id):string {
    if(!is_owner()||!is_array($v['timeline']??null)||!$id)return '';
    try{$filter=cm_unified_filter($v['timeline']);}
    catch(DomainException $e){$filter=[];}
    $url=cm_unified_url($filter).'#'.$source.'-'.$id;
    return '<div class="cm-actions"><a href="'.h($url).'">← К общей ленте заказов</a></div>';
}

// Distinct match rules for the two ledgers. Ignore personal fields and private checkout nonces.
function cm_unified_conditions(array $filter,bool $platform):array {
    $t=$platform?'p':'o';
    $where=['1=1'];$params=[];
    if($filter['channel']!==''){
        [$market,$shop]=explode('.',$filter['channel']);
        $where[]="$t.market=? AND $t.shop=?";
        array_push($params,$market,(int)$shop);
    }
    if($platform&&isset(CM_FBO_MODE[$filter['origin']])){
        $where[]='p.market=?';$params[]=$filter['origin'];
    }
    if($filter['from']!==''){$where[]="$t.created>=?";$params[]=cm_fin_date($filter['from']);}
    if($filter['to']!==''){$where[]="$t.created<?";$params[]=strtotime('+1 day',cm_fin_date($filter['to']));}
    $where[]=match($filter['status']){
        'work'=>$platform?"p.state IN ('ordered','unpaid','processing')":"o.state IN ('new','packing','packed')",
        'shipping'=>$platform?"p.state IN ('shipping','pickup')":"o.state IN ('ready','shipped')",
        'received'=>$platform?"p.state='delivered'":"o.state='done'",
        'cancelled'=>"$t.state='cancelled'",
        'returns'=>$platform?"p.state IN ('partial','returned')":
            "(o.payment IN ('refund_due','refunded') OR EXISTS(SELECT 1 FROM cm_return r WHERE r.sale=o.id AND r.state<>'rejected'))",
        'check'=>$platform?"(o.id IS NOT NULL OR p.issue<>'' OR p.state='unknown' OR p.total IS NULL)":"p.id IS NOT NULL",
        default=>'1=1'
    };
    if($filter['q']!==''){
        cm_wh_register();
        $term=$filter['q'];
        if($platform){
            $where[]="(p.remote=? OR p.parent_no=? OR EXISTS(
                SELECT 1 FROM cm_fbo_items i WHERE i.sale=p.id AND
                (wh_upper(i.remote)=? OR wh_upper(i.article)=? OR wh_upper(i.sku)=?)))";
            $sku=mb_strtoupper($term);
            array_push($params,$term,$term,$sku,$sku,$sku);
        }else{
            $where[]="(o.id=? OR (o.market<>'site' AND o.remote=?) OR w.external=? OR EXISTS(
                SELECT 1 FROM cm_line l LEFT JOIN products item ON item.id=l.product
                WHERE l.sale=o.id AND (wh_upper(l.sku)=? OR wh_upper(item.sku)=?)))";
            // SQLite would otherwise treat '001' and even '1e0' as local order number 1.
            $id=preg_match('/^(?:№\s*)?([1-9][0-9]{0,17})$/Du',$term,$m)?(int)$m[1]:-1;
            $sku=mb_strtoupper($term);
            array_push($params,$id,$term,$term,$sku,$sku);
        }
    }
    return [implode(' AND ',$where),$params];
}

function cm_unified_orders(array $v):array {
    $filter=cm_unified_filter($v);
    [$storeWhere,$storeParams]=cm_unified_conditions($filter,false);
    [$platformWhere,$platformParams]=cm_unified_conditions($filter,true);
    $queries=[];$params=[];
    // Identity is market + seller account + posting (or WB's confirmed rid/srid).
    // An order number shared by several Ozon postings is never a join key.
    if(in_array($filter['origin'],['','store'],true)){
        $queries[]="SELECT o.id AS id,'store' origin,o.market,o.shop,o.created AS created,o.state,o.payment,
            CASE WHEN o.market<>'site' THEN o.remote ELSE '' END remote,'' parent_no,
            (SELECT sum(qty) FROM cm_line l WHERE l.sale=o.id) units,o.total,0 proxy,0 issue,p.id twin,
            (SELECT max(CASE WHEN r.state='closed' THEN 1 ELSE 2 END) FROM cm_return r WHERE r.sale=o.id AND r.state<>'rejected') claim
            FROM cm_order o
            LEFT JOIN cm_report_link w ON o.market='wb' AND w.sale=o.id AND w.channel='wb.'||o.shop AND w.external NOT LIKE '!%'
            LEFT JOIN cm_fbo p ON p.market=o.market AND p.shop=o.shop AND p.remote=CASE
                WHEN o.market='wb' THEN w.external WHEN o.market IN ('ym','ozon') THEN o.remote END
            WHERE $storeWhere";
        $params=$storeParams;
    }
    if($filter['origin']!=='store'){
        array_push($params,...$platformParams);
        // If both records match, show the store row once with a link to the other ledger.
        // If only the platform half matches the search or period, it stays accessible.
        if($queries){
            $platformWhere.=" AND (o.id IS NULL OR NOT coalesce(($storeWhere),0))";
            array_push($params,...$storeParams);
        }
        $queries[]="SELECT p.id AS id,'platform' origin,p.market,p.shop,p.created AS created,p.state,'' payment,p.remote,p.parent_no,
            p.qty units,p.total,(p.market='wb' AND p.source IS NULL) proxy,(p.issue<>'' OR p.state='unknown' OR p.total IS NULL) issue,o.id twin,
            NULL claim
            FROM cm_fbo p
            LEFT JOIN cm_report_link w ON p.market='wb' AND w.channel='wb.'||p.shop AND w.external=p.remote AND w.external NOT LIKE '!%'
            LEFT JOIN cm_order o ON o.market=p.market AND o.shop=p.shop AND o.id=CASE
                WHEN p.market='wb' THEN w.sale WHEN p.market IN ('ym','ozon') THEN
                    (SELECT s.id FROM cm_order s WHERE s.market=p.market AND s.shop=p.shop AND s.remote=p.remote) END
            WHERE $platformWhere";
    }
    $sql=implode(' UNION ALL ',$queries).' ORDER BY created DESC,origin DESC,id DESC LIMIT '.(CM_UNIFIED_SIZE+1).
        ' OFFSET '.(($filter['page']-1)*CM_UNIFIED_SIZE);
    $rows=q_all($sql,$params);
    $next=count($rows)>CM_UNIFIED_SIZE;
    if($next)array_pop($rows);
    return compact('filter','rows','next');
}
