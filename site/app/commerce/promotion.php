<?php
if(!defined('AVTOM'))exit;

/** Read-only sensitivity model. Never creates a real discount or changes prices. */
function cm_deal_input(array $query):array {
    $discount=cm_cents($query['discount']??'0',10000);
    $growth=cm_cents($query['growth']??'0',100000);
    $budget=cm_cents($query['budget']??'0');
    $mode=$query['basis']??'flat';
    cm_require(in_array($mode,['flat','fee'],true),'Выберите, какие удержания меняются вместе с ценой.');
    return compact('discount','growth','budget','mode');
}
function cm_deal_scale(int $amount,int $growth):int {
    cm_require($growth>=0&&$growth<=100000&&abs($amount)<=intdiv(PHP_INT_MAX,12),
        'Слишком большой период или изменение объёма. Сократите выборку.');
    $delta=intdiv(abs($amount),10000)*$growth;
    $delta+=intdiv(abs($amount)%10000*$growth+($amount<0?9999:0),10000);
    return $amount+($amount<0?-$delta:$delta);
}
function cm_deal_growth(int $target,int $unit):?int {
    if($unit>=$target)return 0;
    if($unit<=0||cm_deal_scale($unit,100000)<$target)return null;
    $lo=0;$hi=100000;
    while($lo<$hi){
        $mid=intdiv($lo+$hi,2);
        if(cm_deal_scale($unit,$mid)>=$target)$hi=$mid;
        else $lo=$mid+1;
    }
    return $lo;
}
function cm_deal_report(array $visible,array $v):array {
    $rows=[];$omitted=['unknown'=>0,'empty'=>0];$estimated=0;
    $before=$revenue=$units=$earned=$saved=$cut=$losses=$eligible=0;
    foreach($visible as $id=>$r){
        if($r['unknown']){++$omitted['unknown'];continue;}
        if($r['rev']<=0||$r['units']<=0||$r['eligible']<=0){++$omitted['empty'];continue;}
        $base=min($r['eligible'],$r['rev']);$discount=cm_charge($base,$v['discount']);
        $saving=0;
        if($v['mode']==='fee'&&$discount){
            foreach(['commission','acquiring'] as $key)$saving+=cm_proportion(max(0,$r['fees'][$key]),$discount,$r['rev'])[0];
        }
        $new=$r['profit']-$discount+$saving;
        if($r['est'])++$estimated;
        $before+=$r['profit'];$revenue+=$r['rev'];$units+=$r['units'];
        $eligible+=$base;$earned+=$new;$saved+=$saving;$cut+=$discount;
        $losses+=(int)($new<0);
        $rows[$id]=['profit'=>$new,'cut'=>$discount,'saved'=>$saving,'sku'=>$r['sku'],'before'=>$r['profit'],'est'=>$r['est']];
    }
    $need=cm_deal_growth($before+$v['budget'],$earned);
    $breakeven=cm_deal_growth($v['budget'],$earned);
    $profit=cm_deal_scale($earned,$v['growth'])-$v['budget'];
    $newRevenue=cm_deal_scale($revenue-$cut,$v['growth']);
    $delta=$profit-$before;
    $margin=$newRevenue>0?round(100*$profit/$newRevenue,2):null;
    $budgetLimit=cm_deal_scale($earned,$v['growth'])-$before;
    $neededUnits=$need!==null?$units+cm_charge($units,$need):null;
    uasort($rows,static fn($a,$b)=>$a['profit']<=>$b['profit']?:strcmp($a['sku'],$b['sku']));
    return compact('rows','omitted','estimated','before','revenue','units','earned','saved','cut','eligible','losses',
        'need','breakeven','profit','newRevenue','delta','margin','budgetLimit','neededUnits');
}
