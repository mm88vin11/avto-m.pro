<?php
if(!defined('AVTOM'))exit;
require_once __DIR__.'/promotion.php';

/** Quotient and exact remainder of amount * weight / total. No float even for a large B2B basket. */
function cm_proportion(int $amount,int $weight,int $total):array {
    if(!$amount||!$weight)return [0,0];
    if($amount<=intdiv(PHP_INT_MAX,$weight)){
        $p=$amount*$weight;
        return [intdiv($p,$total),$p%$total];
    }
    $whole=$part=0;
    foreach(str_split(decbin($amount)) as $digit){
        $whole*=2;
        if($part>=$total-$part){$part-=$total-$part;++$whole;}else $part*=2;
        if($digit==='1'){
            if($part>=$total-$weight){$part-=$total-$weight;++$whole;}else $part+=$weight;
        }
    }
    return [$whole,$part];
}
function cm_allocate(int $amount,array $weights):array {
    cm_require($weights&&min($weights)>=0,'Проверьте состав и количества в заказе.');
    if(count($weights)===1)return [array_key_first($weights)=>$amount];
    if(!$amount)return array_fill_keys(array_keys($weights),0);
    $sum=array_sum($weights);
    if(!$sum){$weights=array_fill_keys(array_keys($weights),1);$sum=count($weights);}
    $result=$ranking=[];$left=abs($amount);
    foreach($weights as $i=>$weight){
        [$n,$rem]=cm_proportion(abs($amount),$weight,$sum);
        $result[$i]=$n;$left-=$n;
        if($rem)$ranking[$i]=$rem;
    }
    if($left){
        uasort($ranking,static fn($a,$b)=>$b<=>$a);
        foreach($ranking as $i=>$rem){
            ++$result[$i];
            if(!--$left)break;
        }
    }
    return $amount<0?array_map(fn($n)=>-$n,$result):$result;
}

// Site receipts apply the discount, then points, to cumulative line values in line ID order.
// A largest-remainder split here could leave a returned SKU with a fictitious profit or loss.
function cm_fin_goods(array $sale,array $weights,int $amount):array {
    $subtotal=$sale['subtotal']??0;
    $base=$subtotal-($sale['discount']??0);
    $bonus=$sale['bonus']??0;
    if(($sale['market']??'')!=='site'||$subtotal<1||$subtotal>1000000000||$subtotal!==array_sum($weights)
        ||$base<$bonus||$base>$subtotal||$bonus<0||$base-$bonus!==$amount)return cm_allocate($amount,$weights);
    $gross=$prior=0;$paid=[];
    foreach($weights as $i=>$value){
        $gross+=$value;
        $discounted=intdiv($gross*$base,$subtotal);
        $net=$base?$discounted-intdiv($discounted*$bonus,$base):0;
        $paid[$i]=$net-$prior;
        $prior=$net;
    }
    return $paid;
}

/** Assign refunds to their own lines. Allocate each charge using its historical cost driver. */
function cm_fin_parts(array $sale):array {
    $lines=$sale['lines'];$parts=$gross=$quantities=$purchase=[];
    if(!$lines)return [];
    $multi=count($lines)>1;$known=$sale['profit']!==null;
    foreach($lines as $i=>$l){
        $qty=$l['qty'];$quantities[$i]=$qty;
        $gross[$i]=$l['price']*$qty;
        $returned=$l['returned_qty']??$l['restock'];
        $parts[$i]=['id'=>$l['id'],'product'=>$l['product'],'sku'=>$l['sku'],'units'=>$qty-$returned,
            'returns'=>$returned,'restock'=>$l['restock'],'refund'=>$l['refund']??0,'fees'=>[],
            'estimated'=>$multi||$sale['basis']!=='actual','profit'=>null,'target'=>null];
        if(isset($l['purchase']))$purchase[$i]=$l['purchase']*max(0,$qty-$l['restock']);
    }
    $sold=array_sum($gross)?$gross:$quantities;
    $totalPaid=$sale['revenue']+array_sum(array_column($parts,'refund'));
    $goods=cm_fin_goods($sale,$sold,max(0,$totalPaid-($sale['freight']??0)));
    // The last item returned can carry the entire refund for delivery. Allocate only the
    // remaining freight income across retained items, never to a fully refunded line.
    $eligible=[];
    foreach($parts as $i=>$part)$eligible[$i]=max(0,$goods[$i]-$part['refund']);
    $units=array_map(static fn($p)=>max(0,$p['units']),$parts);
    $freight=cm_allocate($sale['revenue']-array_sum($eligible),array_sum($eligible)?$eligible:$units);
    $totals=$sale['actual']??$sale['expected']??[];
    if($known)foreach(CM_REAL as $k=>$label){
        $weights=match($k){
            'purchase'=>count($purchase)===count($parts)&&array_sum($purchase)?$purchase:$sold,
            'shipping'=>$quantities,
            default=>$sold,
        };
        if(isset($sale['planned_rows'])&&count($sale['planned_rows'])===count($parts)){
            $basis=array_column($sale['planned_rows'],$k);
            if(array_sum($basis)>0)$weights=$basis;
        }
        foreach(cm_allocate($totals[$k],$weights) as $i=>$amount)$parts[$i]['fees'][$k]=$amount;
    }
    foreach($parts as $i=>&$part){
        $part['rev']=$eligible[$i]+$freight[$i];
        $part['eligible']=$eligible[$i];
        if(!$known)continue;
        $part['profit']=$part['rev']-array_sum($part['fees']);
        if($part['rev']>0&&isset($sale['targets'][$i]))$part['target']=cm_charge($part['rev'],$sale['targets'][$i]);
    }
    return $parts;
}

function cm_mix_blank(array $p):array {
    return ['id'=>$p['product'],'sku'=>$p['sku'],'aliases'=>[],'count'=>0,'rev'=>0,'eligible'=>0,'profit'=>0,'unknown'=>0,
        'est'=>0,'units'=>0,'returns'=>0,'refund'=>0,'restock'=>0,'target'=>0,'has_target'=>true,'channels'=>[],
        'fees'=>array_fill_keys(array_keys(CM_REAL),0)];
}
function cm_mix_accumulate(array &$rows,array $sale):void {
    if($sale['state']!=='done'||!$sale['lines'])return;
    $seen=[];
    foreach(cm_fin_parts($sale) as $p){
        $id=$p['product'];$rows[$id]??=cm_mix_blank($p);$r=&$rows[$id];
        $r['channels'][$sale['channel']]=true;$r['aliases'][$p['sku']]=true;
        foreach(['rev','eligible','units','returns','restock','refund'] as $key)$r[$key]+=$p[$key];
        if(!isset($seen[$id])){
            ++$r['count'];
            if($p['profit']===null)++$r['unknown'];
            elseif($p['estimated'])++$r['est'];
        }
        $seen[$id]=true;
        if($p['profit']!==null){
            $r['profit']+=$p['profit'];
            if($p['target']!==null)$r['target']+=$p['target'];
            else $r['has_target']=false;
            foreach($p['fees'] as $key=>$amt)$r['fees'][$key]+=$amt;
        }
        unset($r);
    }
}
function cm_mix_finish(array $rows):array {
    uasort($rows,fn($a,$b)=>$b['rev']<=>$a['rev']?:$a['id']<=>$b['id']);
    $total=array_sum(array_map(fn($r)=>max(0,$r['rev']),$rows));$before=0;
    foreach($rows as &$r){
        $r['class']=$r['rev']<=0?'—':($before<$total*0.8?'A':($before<$total*0.95?'B':'C'));
        $before+=max(0,$r['rev']);
        $r['share']=$total&&$r['rev']>=0?round($r['rev']*100/$total,2):null;
        $r['margin']=!$r['unknown']&&$r['rev']>0?round(100*$r['profit']/$r['rev'],2):null;
        $r['loss']=!$r['unknown']&&$r['profit']<0;
        $r['gap']=!$r['unknown']&&$r['has_target']?$r['profit']-$r['target']:null;
    }
    return $rows;
}
function cm_fin_assortment(array $sales):array {
    $rows=[];
    foreach($sales as $sale)cm_mix_accumulate($rows,$sale);
    return cm_mix_finish($rows);
}
const CM_MIX_VIEW=['all'=>'Все товары','loss'=>'Продаются в убыток','below'=>'Ниже целевой маржи','verify'=>'Нужна сверка','returned'=>'Есть возвраты','actual'=>'Точные расходы'];
const CM_MIX_ORDER=['loss'=>'Сначала убытки','top'=>'Больше прибыли','revenue'=>'Больше выручки','units'=>'Больше продано','return'=>'Больше возвратов'];
function cm_mix_filter(array $q):array {
    $view=$q['view']??'all';$sort=$q['sort']??'loss';$sku=cm_text($q['sku']??'',120,true);
    cm_require(is_string($view)&&is_string($sort)&&isset(CM_MIX_VIEW[$view],CM_MIX_ORDER[$sort]),'Выберите фильтр и порядок сортировки.');
    return compact('view','sort','sku');
}
function cm_mix_choose(array $rows,array $filter):array {
    $rows=array_filter($rows,static function($r)use($filter){
        if($filter['sku']!==''&&mb_stripos(implode("\n",array_keys($r['aliases'])),$filter['sku'])===false)return false;
        return match($filter['view']){
            'loss'=>$r['loss'],'below'=>$r['gap']!==null&&$r['gap']<0,'returned'=>$r['returns']>0,
            'verify'=>$r['unknown']>0,'actual'=>!$r['unknown']&&!$r['est'],default=>true
        };
    });
    uasort($rows,static function($a,$b)use($filter){
        $order=match($filter['sort']){
            'units'=>$b['units']<=>$a['units'],'return'=>$b['returns']<=>$a['returns'],'revenue'=>$b['rev']<=>$a['rev'],
            default=>((int)(bool)$a['unknown']<=>(int)(bool)$b['unknown'])?:($a['unknown']?0:(($a['profit']<=>$b['profit'])*($filter['sort']==='top'?-1:1)))
        };
        return $order?:($b['rev']<=>$a['rev'])?:($a['id']<=>$b['id']);
    });
    return $rows;
}
function cm_mix_report(array $period):array {
    $rows=[];$cursor=null;
    do {
        $batch=cm_fin_orders($period,null,250,$cursor);
        foreach($batch as $sale)cm_mix_accumulate($rows,$sale);
        if(!$batch)break;
        $last=end($batch);$cursor=[$last['created'],$last['id']];
    }while(count($batch)===250);
    return cm_mix_finish($rows);
}
function cm_mix_csv(array $period,array $filter):array {
    $out=[['Группа','Артикул','Заказов','Продано за вычетом возвратов','Вернули, шт.','Из них на склад','Сумма возврата','Выручка',
        ...array_values(CM_REAL),'Прибыль до общих затрат','Маржа %','Превышение цели, ₽','Заказов без сверки','Заказов с оценкой','Магазины']];
    foreach(cm_mix_choose(cm_mix_report($period),$filter) as $r){
        $fees=array_map(fn($n)=>$r['unknown']?'':cm_decimal($n),$r['fees']);
        $out[]=[$r['class'],$r['sku'],$r['count'],$r['units'],$r['returns'],$r['restock'],cm_decimal($r['refund']),cm_decimal($r['rev']),
            ...array_values($fees),$r['unknown']?'':cm_decimal($r['profit']),$r['margin'],$r['gap']===null?'':cm_decimal($r['gap']),
            $r['unknown'],$r['est'],implode(', ',array_keys($r['channels']))];
    }
    return $out;
}
function cm_mix_sales(array $period,int $product,int $page):array {
    $where="o.state='done' AND o.created>=? AND o.created<? AND EXISTS (SELECT 1 FROM cm_line l WHERE l.sale=o.id AND l.product=?)";
    $args=[$period['from'],$period['to'],$product];
    if($period['channel']!==''){
        [$market,$shop]=explode('.',$period['channel']);
        $where.=' AND o.market=? AND o.shop=?';$args[]=$market;$args[]=(int)$shop;
    }
    $ids=array_column(q_all('SELECT o.id FROM cm_order o WHERE '.$where.' ORDER BY o.created DESC,o.id DESC LIMIT 31 OFFSET '.(30*($page-1)),$args),'id');
    $more=count($ids)>30;
    if(!$ids)return ['sales'=>[],'more'=>false];
    $sales=cm_fin_orders($period,null,30,null,array_slice($ids,0,30));
    foreach($sales as &$sale)$sale['parts']=array_filter(cm_fin_parts($sale),fn($part)=>$part['product']===$product);
    return compact('sales','more');
}
