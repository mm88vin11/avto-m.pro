<?php
if(!defined('AVTOM'))exit;

/** A report is tied to the order cohort. Costs are never reconstructed from today's supplier prices. */
function cm_perf_zero():array {
    $empty=array_fill_keys(array_keys(CM_REAL),0);
    return [
        'orders'=>0,'revenue'=>0,'returns'=>0,'cancelled'=>0,'open'=>0,'fees'=>$empty,'expenses'=>array_fill_keys(array_keys(CM_BILLS),0),
        'settled'=>0,'estimate'=>0,'missing'=>0,'matched'=>0,'plan'=>$empty,'actual'=>$empty,
        'freight'=>0,'discounts'=>0,'losses'=>0,'loss'=>0,'worst'=>[],'deltas'=>[],'tickets'=>[]
    ];
}
function cm_perf_sale(array &$a,array $o):void {
    if($o['state']==='cancelled'){$a['cancelled']++;return;}
    if($o['state']!=='done'){$a['open']++;return;}
    $a['orders']++;
    $a['revenue']+=$o['revenue'];$a['returns']+=$o['returned'];$a['freight']+=$o['freight'];
    $a['tickets'][]=(int)$o['revenue'];
    $a['discounts']+=$o['discount']+$o['bonus'];
    if($o['basis']==='incomplete'){$a['missing']++;return;}
    if($o['basis']==='actual')$a['settled']++;else $a['estimate']++;
    $amounts=$o['actual']??$o['expected'];
    foreach(CM_REAL as $k=>$name)$a['fees'][$k]+=$amounts[$k];
    $row=array_intersect_key($o,array_flip(['id','channel','created','revenue','profit','basis','reference']));
    if($o['profit']<0){
        $a['losses']++;$a['loss']+=$o['profit'];
        $a['worst'][]=$row;
        if(count($a['worst'])>30){
            usort($a['worst'],fn($x,$y)=>$x['profit']<=>$y['profit']?:$x['id']<=>$y['id']);
            array_pop($a['worst']);
        }
    }
    if($o['basis']!=='actual'||!$o['expected']||$o['last_return']||$o['returned'])return;
    $a['matched']++;$diff=[];
    foreach(CM_REAL as $k=>$name){
        $a['plan'][$k]+=$o['expected'][$k];$a['actual'][$k]+=$amounts[$k];
        $diff[$k]=$amounts[$k]-$o['expected'][$k];
    }
    $delta=array_sum($diff);
    if($delta===0&&!array_filter($diff))return;
    uasort($diff,static fn($x,$y)=>abs($y)<=>abs($x));
    $key=array_key_first($diff);
    $a['deltas'][]=$row+['change'=>$delta,'driver'=>$key,'driverDelta'=>$diff[$key]];
    if(count($a['deltas'])>30){
        usort($a['deltas'],fn($x,$y)=>abs($y['change'])<=>abs($x['change'])?:$x['id']<=>$y['id']);
        array_pop($a['deltas']);
    }
}
function cm_perf_result(array $a):array {
    $a['overhead']=array_sum($a['expenses']);
    $a['contribution']=$a['missing']?null:$a['revenue']-array_sum($a['fees']);
    $a['profit']=$a['missing']?null:$a['contribution']-$a['overhead'];
    $a['margin']=$a['profit']!==null&&$a['revenue']>0?round(100*$a['profit']/$a['revenue'],2):null;
    $a['mean']=$a['orders']?(int)round($a['revenue']/$a['orders']):null;
    sort($a['tickets'],SORT_NUMERIC);
    $a['median']=null;
    if($a['orders']){
        $n=$a['orders'];$a['median']=intdiv($a['tickets'][intdiv($n-1,2)]+$a['tickets'][intdiv($n,2)]+1,2);
    }
    unset($a['tickets']);
    $a['overrun']=$a['matched']?array_sum($a['actual'])-array_sum($a['plan']):null;
    usort($a['worst'],fn($x,$y)=>$x['profit']<=>$y['profit']?:$x['id']<=>$y['id']);
    usort($a['deltas'],fn($x,$y)=>abs($y['change'])<=>abs($x['change'])?:$x['id']<=>$y['id']);
    return $a;
}
function cm_perf_period(array $p):array {
    $a=cm_perf_zero();
    foreach(cm_fin_expenses($p) as $e)$a['expenses'][$e['category']]+=$e['amount'];
    // Keyset pagination keeps snapshots and line items bounded, even on a full-year report.
    $before=null;
    do{
        $batch=cm_fin_orders($p,null,350,$before);
        foreach($batch as $o)cm_perf_sale($a,$o);
        if(!$batch)break;
        $last=end($batch);$before=[$last['created'],$last['id']];
    }while(count($batch)===350);
    return cm_perf_result($a);
}
function cm_perf_compare(array $period):array {
    $then=['from'=>2*$period['from']-$period['to'],'to'=>$period['from'],'channel'=>$period['channel']];
    // A consistent read transaction prevents gaps between pages. Never take the writer lock for analytics.
    $pdo=db();$local=!$pdo->inTransaction();
    if($local)$pdo->beginTransaction();
    try{
        $now=cm_perf_period($period);$past=cm_perf_period($then);
        if($local)$pdo->commit();
    }catch(Throwable $e){
        if($local&&$pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }
    $bridge=[];
    if($now['profit']!==null&&$past['profit']!==null){
        $bridge['Выручка после возвратов']=$now['revenue']-$past['revenue'];
        foreach(CM_REAL as $key=>$label)$bridge[$label]=$past['fees'][$key]-$now['fees'][$key];
        foreach(CM_BILLS as $key=>$label)$bridge['Общие расходы · '.$label]=$past['expenses'][$key]-$now['expenses'][$key];
        $bridge=array_filter($bridge,static fn($n)=>$n!==0);
        uasort($bridge,static fn($a,$b)=>abs($b)<=>abs($a));
    }
    return compact('period','then','now','past','bridge');
}
function cm_perf_dates(array $period):string {
    return date('d.m.Y',$period['from']).' — '.date('d.m.Y',$period['to']-1);
}
function cm_perf_signed(?int $c):string {
    return $c===null?'—':($c>0?'+':'').cm_rub($c);
}
function cm_perf_metrics():array {
    return ['orders'=>'Полученные заказы','cancelled'=>'Отменено','open'=>'Ещё в работе','mean'=>'Средний чек','median'=>'Медианный чек',
        'discounts'=>'Скидки и бонусы','returns'=>'Денежные возвраты','revenue'=>'Выручка','contribution'=>'Прибыль до общих расходов',
        'overhead'=>'Общие расходы','profit'=>'Прибыль за период','margin'=>'Маржа, %','missing'=>'Нужна сверка','losses'=>'Убыточные заказы с известными расходами'];
}
function cm_perf_csv(array $p):array {
    $r=cm_perf_compare($p);$lines=[['Магазин',$p['channel']?:'Все магазины'],['Показатель',cm_perf_dates($p),cm_perf_dates($r['then'])]];
    $amount=static fn($n)=>$n===null?'':cm_decimal($n);
    foreach(cm_perf_metrics() as $k=>$label){
        $fn=in_array($k,['orders','cancelled','open','margin','missing','losses'],true)?static fn($n)=>$n??'':$amount;
        $lines[]=[$label,$fn($r['now'][$k]),$fn($r['past'][$k])];
    }
    $lines[]=['Сверено заказов по документам',$r['now']['settled'],$r['past']['settled']];
    $lines[]=['Оценка по тарифам, заказов',$r['now']['estimate'],$r['past']['estimate']];
    $lines[]=[];$lines[]=['Изменение прибыли','Вклад, ₽'];
    foreach($r['bridge'] as $name=>$n)$lines[]=[$name,$amount($n)];
    $a=$r['now'];$lines[]=[];$lines[]=['Заказов для сравнения с документами',$a['matched']];
    if($a['matched']){
        $lines[]=['Статья','По расчёту, ₽','По документам, ₽','Разница расходов, ₽'];
        foreach(CM_REAL as $k=>$label)$lines[]=[$label,$amount($a['plan'][$k]),$amount($a['actual'][$k]),$amount($a['actual'][$k]-$a['plan'][$k])];
    }
    return $lines;
}
