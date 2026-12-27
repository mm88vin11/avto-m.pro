<?php
// Duplicate submissions, reassigned routes and return settlement boundaries. No provider calls.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/forms.php';
$savedConfig=$GLOBALS['CFG']['commerce'];$savedSession=$_SESSION??[];$savedGet=$_GET;
db()->beginTransaction();
try{
    $_SESSION=['csrf'=>'fixture'];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $route=['driver'=>'ozon-delivery','client'=>'dummy','secret'=>'fixture','shipment_method_id'=>34,'point_id'=>345,
        'label'=>'ПВЗ у дома','price'=>300,'limit'=>400,'enabled'=>true];
    $cfg=['test'=>true,'network'=>true,'payments'=>['yoo'=>['enabled'=>true,'shop'=>'test','secret'=>'test_fixture','sandbox'=>true]],
        'delivery'=>['qa-oz'=>$route],'http'=>static fn()=>throw new LogicException('Unexpected HTTP')];
    $new=static fn($code)=>q_ins('cm_customer',['name'=>'Покупатель','email'=>"checkout-guard-$code@example.invalid",
        'password'=>'invalid','verified'=>1,'created'=>time()]);
    $buyer=$new(1);$other=$new(2);
    $product=q_val('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 1');
    cm_stock($product,50,0,15003,'QA');
    $input=['items'=>[['id'=>$product,'qty'=>3]],'recipient'=>'Покупатель','phone'=>'+79000000009','method'=>'yoo','delivery'=>'qa-oz'];
    $nonce=cm_id();$quote=cm_quote($buyer,$input);$hash=hash('sha256',cm_json($quote));
    check($quote['route_ref']===cm_shipping_route_ref($route)&&!str_contains(cm_json($quote),'fixture'));
    foreach([['shipment_method_id'=>35],['client'=>'changed'],['driver'=>'bridge','token'=>'other']] as $delta){
        $cfg['delivery']['qa-oz']=$delta+$route;
        reject(fn()=>cm_checkout($buyer,$input,$nonce,$hash));
    }
    $cfg['delivery']['qa-oz']=$route;
    $sale=cm_checkout($buyer,$input,$nonce,$hash);
    check(cm_checkout_existing($buyer,$nonce)===$sale&&cm_checkout_existing($other,$nonce)===null);
    reject(fn()=>cm_checkout_existing($buyer,['invalid']));
    $qty=static fn()=>q_val('SELECT qty FROM cm_stock WHERE product=?',[$product]);
    check($qty()===47);
    $cfg['network_lock']=true;
    check(cm_checkout($buyer,$input,$nonce,$hash)===$sale&&$qty()===47);unset($cfg['network_lock']);
    $o=cm_order($sale);check($o['route_ref']===$quote['route_ref']);
    foreach([['client'=>'other'],['shipment_method_id'=>35],['point_id'=>346],['driver'=>'bridge']] as $delta){
        $cfg['delivery']['qa-oz']=$delta+$route;
        reject(fn()=>cm_shipping_route($o));
    }
    $cfg['delivery']['qa-oz']=['secret'=>'rotated','limit'=>500]+$route;
    check(cm_shipping_route($o)['limit']===500);
    $cdek=['driver'=>'cdek-v2','client'=>'demo','from_code'=>9,'tariff'=>136,'address'=>'Москва, 1','point'=>'ABC9'];
    foreach([['from_code'=>10],['address'=>'Москва, 2'],['tariff'=>137],['point'=>'ABC10']] as $delta)
        check(cm_shipping_route_ref($cdek)!==cm_shipping_route_ref($delta+$cdek));
    $express=['driver'=>'yandex-express','sender'=>['address'=>['fullname'=>'Склад A']],'token'=>'a'];
    check(cm_shipping_route_ref($express)!==cm_shipping_route_ref(['token'=>'b']+$express));
    check(cm_shipping_route_ref($express)!==cm_shipping_route_ref(['class'=>'cargo']+$express));
    $render=static function($cid,$filter=[]){$_GET=$filter;ob_start();require APP_DIR.'/commerce/client_returns.php';return ob_get_clean();};
    $order=static function($id){ob_start();cm_customer_order(cm_order($id));return ob_get_clean();};
    $bill=q_ins('cm_payment',['gateway'=>'yoo','sale'=>$sale,'nonce'=>cm_id(),'external'=>'guard-payment',
        'amount'=>$o['total'],'state'=>'pending','created'=>time()]);
    check(str_contains($order($sale),'Оплата пока не подтверждена'));
    cm_state($sale,'cancelled','QA');
    $view=$order($sale);check(str_contains($view,'Магазин проверяет оплату')&&!str_contains($view,'value="pay"'));
    q_upd('cm_payment',['state'=>'paid'],$bill);cm_paid($sale,$o['total'],'test');
    check(str_contains($render($buyer),'Ожидает выплаты')&&str_contains($order($sale),'Магазину нужно вернуть'));
    $busy=q_ins('cm_payback',['sale'=>$sale,'claim'=>null,'payment'=>$bill,'amount'=>$o['total'],'prior'=>0,
        'revision'=>'qa','nonce'=>cm_id(),'state'=>'pending','actor'=>'private-agent','created'=>time(),'updated'=>time()]);
    check(str_contains($render($buyer),'Проверяем возврат денег')&&!str_contains($render($buyer),'private-agent'));
    q_upd('cm_payback',['state'=>'cancelled'],$busy);cm_cancel_refund($sale,'guard-document-1','QA');
    check(str_contains($render($buyer),'Выплата зарегистрирована')&&str_contains($render($buyer),'guard-document-1'));
    check(!str_contains($render($other,['sale'=>$sale]),'guard-document-1'));
    check(cm_client_list($buyer,['state'=>'returns'])['total']===1);
    $cfg['delivery']['qa-oz']=$route;
    $sale=cm_checkout($buyer,$input,cm_id(),$hash);
    cm_paid($sale,$quote['total'],'test');q_upd('cm_order',['state'=>'done'],$sale);
    $line=q_val('SELECT id FROM cm_line WHERE sale=?',[$sale]);
    check(preg_match('/name="token" value="([0-9a-f]{32})"/D',$order($sale),$m));
    $token=$m[1];$reason='Товар <А>';
    reject(fn()=>cm_return($buyer,$line,1,$reason,''));
    $claim=cm_return($buyer,$line,1,$reason,$token);
    check(cm_return($buyer,$line,1,$reason,$token)===$claim);
    reject(fn()=>cm_return($other,$line,1,$reason,$token));
    reject(fn()=>cm_return($buyer,$line,2,$reason,$token));
    reject(fn()=>cm_return($buyer,$line,1,'другое',$token));
    check(q_val('SELECT count(*) FROM cm_return WHERE sale=?',[$sale])===1);
    $view=$render($buyer,['sale'=>$sale]);check(str_contains($view,'Товар &lt;А&gt;')&&!str_contains($view,'guard-document-1'));
    cm_return_update($claim,'approved','QA');check(str_contains($render($buyer),'Согласуйте с магазином'));
    cm_return_update($claim,'received','QA');check(str_contains($render($buyer),'Товар на проверке'));
    reject(fn()=>cm_return_update($claim,'closed','QA'));
    cm_inspect_return($claim,1,'','QA');reject(fn()=>cm_return_update($claim,'closed','QA'));
    check(str_contains($render($buyer),'Ожидает выплаты')&&$qty()===48);
    cm_settle_return($claim,15003,'guard-document-2','QA');
    check(str_contains($order($sale),'Часть товаров возвращена')&&cm_return($buyer,$line,1,$reason,$token)===$claim);
    $next=cm_id();$second=cm_return($buyer,$line,2,'Остальные товары',$next);
    check($second!==$claim);cm_return_update($second,'approved','QA');cm_return_update($second,'received','QA');
    cm_inspect_return($second,0,'Дефект','QA');
    cm_settle_return($second,60006,'guard-document-3','QA');
    check(cm_return($buyer,$line,2,'Остальные товары',$next)===$second&&cm_order($sale)['payment']==='refunded'&&$qty()===48);
    check(str_contains($order($sale),'Магазин оформил возврат')&&!str_contains($order($sale),'value="return"'));
    check(cm_client_list($buyer,['state'=>'returns'])['total']===2&&cm_client_list($other,['state'=>'returns'])['total']===0);
}finally{
    db()->rollBack();$_GET=$savedGet;$_SESSION=$savedSession;$GLOBALS['CFG']['commerce']=$savedConfig;unset($GLOBALS['cm_conn_cache']);
}
