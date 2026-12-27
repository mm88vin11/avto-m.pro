<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
$seed=716514;
$next=static function(int $below)use(&$seed):int{
    $seed=($seed*48271)%2147483647;
    return $seed%$below;
};
for($t=0;$t<1800;++$t){
    $rate=$next(8501);$target=$next(9801-$rate);
    $cost=1+$next(100000);$ab=$next(60000);
    $buyerReturns=$next(8001);$reverseCost=$next(10000);
    $step=[1,5,10,50,100][$next(5)];
    $reserve=(int)ceil($reverseCost*$buyerReturns/(10000-$buyerReturns));
    $fixed=$ab+$reserve;
    $terms=['commission'=>cm_decimal($rate),'target'=>cm_decimal($target),
        'logistics'=>cm_decimal($ab),'return_rate'=>cm_decimal($buyerReturns),'reverse'=>cm_decimal($reverseCost),
        'step'=>$step,'markup'=>'0.00','ignore_median'=>true];
    $net=static fn($p)=>$p-$cost-$fixed-(int)ceil($p*$rate/10000);
    $fits=static fn($p)=>$net($p)>=(int)ceil($p*$target/10000);
    $at=(int)ceil(($cost+$fixed)*10000/(10000-$rate-$target));
    while(!$fits($at))++$at;
    $zero=(int)ceil(($cost+$fixed)*10000/(10000-$rate));
    $current=max(1,$at+$next(800)-110);
    $got=cm_margin($cost,$current,$terms);
    check($got['profit']===$net($current),"profit $t");
    check($got['minPrice']===$at,"first qualifying price $t");
    check($got['breakEven']===$zero,"break even $t");
    check($got['recommended']>=$at&&$fits($got['recommended']),"recommendation $t");
    if(!$fits($current))check($got['discount']===0,"already below goal $t");
    else{
        $safe=$current;
        while($safe>0&&$fits($safe-1))--$safe;
        check($got['discount']===$current-$safe,"continuous safe discount $t");
    }
}
$cost=99891;$at=9989140;
$fees=['commission'=>'30','target'=>'69','markup'=>'0','step'=>1,'ignore_median'=>true];
foreach(range($at-40,$at+60) as $price){
    $ok=fn($x)=>$x-$cost-(int)ceil($x*30/100)>=(int)ceil($x*69/100);
    $floor=$price;
    if($ok($price))while($ok($floor-1))--$floor;
    check(cm_margin($cost,$price,$fees)['discount']===$price-$floor,"non-monotonic rounding at $price");
}
