<?php
// This file is copied into the temporary site's app/config.php by test-payment-browser.py.
if(!defined('AVTOM')||!in_array(PHP_SAPI,['cli','cli-server'],true)||function_exists('curl_init')||function_exists('mail')
    ||!str_starts_with(basename(dirname(__DIR__,2)),'avtom_test_')
    ||!preg_match('~^http://127\.0\.0\.1:\d+$~D',getenv('AVTOM_PAYMENT_FIXTURE')?:''))exit(2);

const QA_CDEK_POINT='Москва, Внутригородское шоссе, улица Садовая, дом 122, корпус 35, отделение 4';
const QA_OZON_POINT='Москва, Садовая, дом 11';
function payment_fixture_seed(string $password):void {
    if(PHP_SAPI!=='cli'||!cfg('dev')||!cm_cfg('test')||q_val('SELECT 1 FROM cm_order'))exit(2);
    $hash=password_hash($password,PASSWORD_DEFAULT);
    q_ins('users',['login'=>'test-catalog','pass_hash'=>$hash,'role'=>'manager','permissions'=>cm_json(['products']),'name'=>'Каталог']);
    q_ins('users',['login'=>'test-manager','pass_hash'=>$hash,'role'=>'manager','permissions'=>cm_json(['commerce']),'name'=>'Менеджер']);
    q_ins('users',['login'=>'test-ops','pass_hash'=>$hash,'role'=>'owner','name'=>'Владелец']);
    cm_stock(1,80,0,179900,'QA');
    q_ins('cm_parcel_size',['product'=>1,'weight'=>900,'length'=>12,'width'=>8,'height'=>4,'updated'=>time()]);
    foreach(['search-cdek','search-ozon'] as $key){
        $g=cm_points_config($key);
        q_ins('cm_point_sync',['route'=>$key,'active'=>$key,'completed'=>time(),'updated'=>time(),'account'=>cm_point_account($g)]);
        $address=$key==='search-cdek'?QA_CDEK_POINT:QA_OZON_POINT;
        q_ins('cm_point',['generation'=>$key,'code'=>$key==='search-cdek'?'MSK99':'101','address'=>$address,'search'=>cm_point_text($address)]);
    }
    foreach(['other','buyer'] as $who){
        $buyer=cm_register('Покупатель',"$who@example.invalid",$password,false);
        q_upd('cm_customer',['verified'=>1],$buyer);
    }
    $in=['items'=>[['id'=>1,'qty'=>3]],'method'=>'yoo','delivery'=>'express','address'=>'Москва, дом 1','recipient'=>'Получатель','phone'=>'+79990000001'];
    $make=static fn()=>cm_checkout($buyer,$in,cm_id(),hash('sha256',cm_json(cm_quote($buyer,$in))));
    $sale=$make();cm_discount($sale,101,'QA');$o=cm_order($sale);
    $g=cm_payment_config('yoo');
    q_ins('cm_payment',['sale'=>$sale,'gateway'=>'yoo','state'=>'paid','amount'=>$o['total'],'nonce'=>cm_id(),'external'=>'browser-test',
        'account_ref'=>cm_billing_account('yoo',$g),'created'=>time(),'refund_profile'=>cm_payback_profile('yoo',$g),'receipt_registration'=>'pending']);
    cm_paid($sale,$o['total'],'browser-test');
    // Historical shipped order. No dispatch, receipt or payment creation API is used to prepare it.
    q_upd('cm_order',['delivery'=>'search-ozon','delivery_label'=>'Ozon','address'=>QA_OZON_POINT,'route_ref'=>null,
        'state'=>'done','tracking'=>'OUT-100'],$sale);
    q_ins('cm_shipment',['sale'=>$sale,'driver'=>'ozon-delivery','remote'=>'ORDER-100','tracking'=>'OUT-100','created'=>time(),
        'account_ref'=>cm_carrier_account(cm_cfg('delivery')['search-ozon'])]);
    for($n=2;$n<=5;$n++)$make();
    $cancel=$make();cm_paid($cancel,cm_order($cancel)['total'],'browser-void');cm_state($cancel,'cancelled','QA');
    cm_cancel_refund($cancel,'PAYBACK-T1','QA');
    q("DELETE FROM settings WHERE key='seed.photos_pending'");
}
function payment_fixture_read($method,$url,$headers,$body):array {
    file_put_contents(cfg('data_dir').'/provider.calls',$method.' '.parse_url($url,PHP_URL_PATH)."\n",FILE_APPEND);
    if($method==='POST'&&in_array($url,['https://xapi.ozon.ru/oauth/token',CM_CDEK.'oauth/token'],true))return ['access_token'=>'fixture'];
    if($method==='GET'&&$url===CM_CDEK.'deliverypoints?code=MSK99&is_handout=true')
        return [['type'=>'PVZ','code'=>'MSK99','is_handout'=>true,'location'=>['city_code'=>44,'country_code'=>'RU','address_full'=>QA_CDEK_POINT]]];
    if($method==='POST'&&$url===CM_CDEK.'calculator/tarifflist')return ['tariff_codes'=>[['tariff_code'=>136,'delivery_mode'=>4]]];
    if($method==='POST'&&$url===CM_CDEK.'calculator/tariff')return ['total_sum'=>299.85,'period_min'=>2,'period_max'=>4,'currency'=>'RUB'];
    if($method==='POST'&&str_starts_with($url,CM_OZON_DELIVERY)){
        return match(substr($url,strlen(CM_OZON_DELIVERY))){
            'v2/delivery/check-client'=>['available'=>true,'required_data'=>[],'available_delivery_types'=>['pick_point'],'is_unregistered_recipient'=>false],
            'v1/delivery-point/info'=>['delivery_points'=>[['type'=>'pvz','delivery_point_id'=>101,'is_active'=>true,'full_address'=>QA_OZON_POINT]]],
            'v1/delivery-point/check-availability'=>['results'=>[['delivery_point_id'=>101,'request_id'=>1]]],
            'v2/order/checkout'=>['results'=>[['request_id'=>1,'posting'=>['estimated_delivery_cost'=>['amount'=>'310.10','currency_code'=>'RUB'],
                'estimated_insurance_cost'=>['amount'=>'1.00','currency_code'=>'RUB'],'estimated_delivery_days'=>2]]]],
            'v1/shipment-method/search','v1/shipment-method/info'=>['shipment_methods'=>[['name'=>'Москва · Склад','shipment_method_id'=>42,
                'status'=>'active','is_bulky'=>false,'has_entrusted_acceptance'=>true,
                'type'=>['dropoff'=>['dropoff_point_id'=>1234,'return_point_id'=>567]],'arrival_pass_required'=>true,
                'full_address'=>'Москва, Тестовая, 5','phone_number'=>'private-phone','barcode'=>'private-barcode']]],
            'v1/posting/info'=>['postings'=>[['order_number'=>'ORDER-100','posting_number'=>'OUT-100','posting_external_id'=>'avtom-1-1',
                'delivery'=>['shipment_method_id'=>101]]]],
            'v1/return/info'=>['returns'=>[['return_number'=>'BACK-10','return_external_id'=>'avtom-1-1','created_at'=>'2026-01-02T09:30:00Z',
                'return_type'=>'cancellation','status'=>'received','status_changed_at'=>'2026-01-03T09:40:00.15Z','shipment_method_id'=>101,
                'declared_value'=>['amount'=>cm_decimal(cm_order(1)['total']-cm_order(1)['freight']),'currency_code'=>'RUB']]]],
            'v1/return/status-history'=>['status_history'=>[['return_status'=>'moving','changed_at'=>'2026-01-02T09:30:00Z']]],
            default=>throw new LogicException('Unexpected delivery operation')
        };
    }
    $yoo='https://api.yookassa.ru/v3/';
    if($method==='POST'&&$url===$yoo.'payments'){
        $sale=(int)$body['metadata']['sale'];
        return match($sale){
            2=>['id'=>'pay-2','test'=>true,'recipient'=>['account_id'=>'dummy'],'metadata'=>$body['metadata'],'amount'=>$body['amount'],
                'status'=>'pending','confirmation'=>['confirmation_url'=>'https://yookassa.ru/pay/test']],
            3=>throw new CmServiceWait(300,429),
            4=>throw new CmTransient('private-timeout'),
            5=>throw new CmRequestRejected('private-refusal'),
            default=>throw new LogicException('Unexpected invoice')
        };
    }
    if($method==='GET'&&in_array($url,[$yoo.'payments/pay-2',$yoo.'payments/browser-test'],true)){
        $p=q_one('SELECT * FROM cm_payment WHERE external=?',[basename($url)]);
        return ['id'=>$p['external'],'payment_method'=>['type'=>'bank_card'],'metadata'=>['nonce'=>$p['nonce'],'sale'=>(string)$p['sale']],
            'amount'=>['currency'=>'RUB','value'=>cm_decimal($p['amount'])],'recipient'=>['account_id'=>'dummy'],'test'=>true,
            'status'=>'succeeded','paid'=>true,'receipt_registration'=>$p['sale']===1?'succeeded':'pending'];
    }
    if($method==='GET'&&$url===$yoo.'receipts?payment_id=browser-test&limit=20'){
        $o=cm_order(1);$basket=cm_billing_basket($o,cm_payment_config('yoo'));
        return ['type'=>'list','items'=>[['id'=>'240cd2cb-000f-5000-9000-1de77fa0d6df','type'=>'payment','payment_id'=>'browser-test',
            'status'=>'succeeded','fiscal_storage_number'=>'1234567890123456','fiscal_document_number'=>'741','items'=>$basket['items'],
            'settlements'=>[['type'=>'cashless','amount'=>['value'=>cm_decimal($o['total']),'currency'=>'RUB']]]]]];
    }
    throw new LogicException('Unexpected provider operation');
}
return ['data_dir'=>dirname(__DIR__,2).'/data','site_url'=>getenv('AVTOM_PAYMENT_FIXTURE'),'dev'=>true,'commerce'=>[
    'test'=>true,'network'=>true,'mail'=>false,'http'=>Closure::fromCallable('payment_fixture_read'),
    'payments'=>['yoo'=>['enabled'=>true,'shop'=>'dummy','secret'=>'test_fixture','sandbox'=>true,'receipt'=>true,'receipt_confirm'=>true,'vat'=>2,'delivery_vat'=>6]],
    'delivery'=>[
        'search-cdek'=>['driver'=>'cdek-v2','enabled'=>true,'label'=>'СДЭК с выбором ПВЗ','price'=>250,'from_code'=>1,'tariff'=>136,'limit'=>500,
            'address'=>'Улица, 1','phone'=>'+79990000001','contact'=>'Тест','client'=>'dummy','secret'=>'dummy','dynamic_points'=>true,
            'auto_rate'=>true,'padding'=>2,'tare'=>200],
        'search-ozon'=>['driver'=>'ozon-delivery','enabled'=>true,'label'=>'Ozon с выбором ПВЗ','price'=>250,'shipment_method_id'=>101,
            'limit'=>500,'client'=>'dummy','secret'=>'dummy','dynamic_points'=>true,'auto_rate'=>true,'padding'=>2,'tare'=>200],
        'ozon'=>['enabled'=>false,'driver'=>'ozon-delivery','label'=>'Ozon','price'=>250,'point_id'=>28,'client'=>'demo','secret'=>'dummy'],
        'express'=>['token'=>'dummy','enabled'=>true,'driver'=>'yandex-express','label'=>'Яндекс','price'=>350]
    ]
]];
