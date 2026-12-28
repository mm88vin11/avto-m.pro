<?php
if(PHP_SAPI!=='cli'||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require getcwd().'/app/lib/bootstrap.php';
require APP_DIR.'/commerce/core.php';
if(!cfg('dev')||!cm_cfg('test'))exit(3);
ini_set('error_log','php://stderr');
ini_set('display_errors','stderr');
set_error_handler(function($severity,$s,$file,$line){
    if(error_reporting()&$severity)throw new ErrorException($s,0,$severity,$file,$line);
});
$checks=0;
function check($ok,$name=''){
    global $checks;++$checks;
    if(!$ok)throw new Exception('Failed line '.debug_backtrace()[0]['line'].' '.$name);
}
function reject(callable $f){
    try{$f();}catch(DomainException $e){check(true);return;}
    throw new Exception('Did not reject line '.debug_backtrace()[0]['line']);
}
check(q_val('PRAGMA user_version')===56);
if(($argv[1]??'')==='upgrade')check(setting_global('upgrade_sentinel')==='keep');
check(q_val('SELECT count(*) FROM products')>100);
check(q_val('PRAGMA integrity_check')==='ok');
$tiers=cm_tiers('0=200;100=100;500=50');
check(cm_retail(9999,$tiers)===29997);
check(cm_retail(10000,$tiers)===20000);
check(cm_retail(50000,$tiers)===75000);
reject(fn()=>cm_tiers('0=20;0=40'));
reject(fn()=>cm_tiers('1=5'));
reject(fn()=>cm_cents('9.989'));
reject(fn()=>cm_cents('-1'));
$a=cm_margin(10000,20000,['commission'=>10,'logistics'=>20,'target'=>20,'markup'=>70],18000);
check($a['profit']===6000&&$a['margin']==30&&$a['minPrice']===17144&&$a['recommended']===18000);
reject(fn()=>cm_margin(100,200,['tax'=>55,'target'=>45]));
$sp=cm_supplier(['name'=>'Warehouse','tiers'=>'0=200;100=100','delay'=>2,'visible'=>1]);
$row=['brand'=>'ABC','sku'=>'EF/AB1','title'=>'Oil filter','cost'=>'139,40','qty'=>8,'days'=>1,'description'=>'<b>ABC</b>'];
$first=cm_offer($sp,$row);
$second=cm_offer($sp,['sku'=>'EF-AB1','cost'=>30,'qty'=>10]+$row);
check($first!==$second&&$first===cm_offer($sp,$row));
$offer=cm_public_offers('ef/ab1');
check(count($offer)===1&&$offer[0]['retail']===27880&&$offer[0]['eta']===3&&!isset($offer[0]['cost']));
$draft=cm_product_draft($first);
reject(fn()=>cm_product_draft($first));
check(cm_item($draft)['published']===0&&cm_item($draft)['description']==='ABC');
cm_part($draft,$first,2);cm_part($draft,$second,1);
check(cm_cost($draft)['cost']===30880&&cm_cost($draft)['capacity']===4);
q('UPDATE cm_offer SET updated=0 WHERE id=?',[$first]);
check(cm_cost($draft)['stale']&&cm_public_offers('ef/ab1')===[]);
cm_offer($sp,['cost'=>145]+$row);check(cm_cost($draft)['cost']===32000);
$user=cm_register('Buyer','buyer@example.invalid','fixture-pwd-1',true);
$user2=cm_register('Two','other@example.invalid','fixture-pwd-2',false);
check(cm_register('Buyer','buyer@example.invalid','fixture-pwd-3',true)===0);
reject(fn()=>cm_auth('buyer@example.invalid','no'));
check(cm_auth('buyer@example.invalid','fixture-pwd-1')['id']===$user);
$token=cm_token($user,'verify');
reject(fn()=>cm_confirm($token,'verify','wrong'));
cm_confirm($token,'verify','fixture-pwd-1');
reject(fn()=>cm_confirm($token,'verify','fixture-pwd-1'));
$reset=cm_token($user2,'reset');
cm_confirm($reset,'reset','updated-test-pass');
reject(fn()=>cm_confirm($reset,'reset','updated-test-pass'));
reject(fn()=>cm_auth('other@example.invalid','fixture-pwd-2'));
$batch=cm_id();
reject(fn()=>cm_campaign($batch,'News','Test','',1000));
check(cm_balance($user)['points']===0);
q('UPDATE cm_mkt_policy SET active=1,audience=10,budget=1000');
check(cm_campaign($batch,'News','Test','',1000)===1);
cm_campaign($batch,'News','Test','',1000);
q('UPDATE cm_mkt_policy SET active=0,audience=0,budget=0');
check(cm_balance($user)['points']===1000&&cm_balance($user2)['points']===0);
q('UPDATE cm_customer SET consent=0 WHERE id=?',[$user]);
check(cm_send_email(['customer'=>$user,'marketing'=>true])===false);
$cfg=&$GLOBALS['CFG']['commerce'];
$cfg['mailer']=fn()=>true;
cm_work();
check(q_val("SELECT COUNT(*) FROM cm_job WHERE state='review'")===0);
$pid=(int)q_val("SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1");
$sku=cm_item($pid)['sku'];
cm_stock($pid,20,2,10000,'QA',0);
setting_save('mp_api',['wb_token'=>'test','ymarket_token'=>'test','ymarket_business_id'=>678,'ozon_client_id'=>'1','ozon_api_key'=>'test']);
$cfg['channels']['wb.0']=['stock'=>true,'warehouse'=>100];
cm_link($pid,'wb',0,'404','100',true);
$cfg['channels']['ym.0']=['stock'=>true,'campaign'=>200,'reply'=>true];
cm_inventory_upgrade();
cm_link($pid,'ym',0,'s1','200',true);
cm_link($pid,'ozon',0,'oz','300',false);
reject(fn()=>cm_link($draft,'wb',0,'404','100',true));
reject(fn()=>cm_stock($pid,1,0,100,'QA',0));
check(cm_product($sku)===$pid);
$in=['items'=>[['id'=>$pid,'qty'=>1,'price'=>1]],'coupon'=>'SAVE','bonus'=>'5'];
cm_coupon('save','10',date('Y-m-d',time()+86000),1);
$quote=cm_quote($user,$in);
check($quote['total']===8500);
$hash=hash('sha256',cm_json($quote));
$nonce=cm_id();reject(fn()=>cm_checkout($user,$in,$nonce,'bad'));
$sale=cm_checkout($user,$in,$nonce,$hash);
check(cm_checkout($user,$in,$nonce,$hash)===$sale);
function qty(){global $pid;return q_val('SELECT qty FROM cm_stock WHERE product=?',[$pid]);}
check(qty()===19&&cm_balance($user)['points']===500);
reject(fn()=>cm_quote($user,$in));
reject(fn()=>cm_order($sale,$user2));
reject(fn()=>cm_quote($user,['items'=>[['id'=>$pid,'qty'=>18]]]));
reject(fn()=>cm_quote($user,['items'=>[['id'=>$draft,'qty'=>1]]]));
cm_state($sale,'cancelled','QA');reject(fn()=>cm_state($sale,'cancelled','QA'));
check(qty()===20&&cm_balance($user)['points']===1000&&cm_quote($user,$in)['total']===8500);
$sale=cm_checkout($user,$in,cm_id(),$hash);
cm_discount($sale,500,'QA');check(cm_order($sale)['total']===8000);
reject(fn()=>cm_paid($sale,500,'test'));
cm_paid($sale,8000,'test');cm_paid($sale,8000,'test');
check(cm_balance($user)['money']===0);
check(q_val('SELECT COUNT(*) FROM cm_ledger WHERE sale=? AND amount<>0',[$sale])===2);
reject(fn()=>cm_discount($sale,100,'QA'));
cm_state($sale,'packing','QA');
reject(fn()=>cm_state($sale,'packed','QA'));
q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);
cm_state($sale,'packed','QA');
reject(fn()=>cm_state($sale,'shipped','QA'));
cm_state($sale,'ready','QA');
check(CM_STATE[cm_order($sale)['state']]==='Готов к выдаче');
cm_state($sale,'done','QA');
$line=q_val('SELECT id FROM cm_line WHERE sale=?',[$sale]);
reject(fn()=>cm_return($user2,$line,1,'broken'));
$ret=cm_return($user,$line,1,'broken');reject(fn()=>cm_return($user,$line,1,'repeat'));
foreach(['approved','received'] as $state)cm_return_update($ret,$state,'QA');
reject(fn()=>cm_return_update($ret,'closed','QA'));
cm_inspect_return($ret,0,'Повреждение','QA');
reject(fn()=>cm_return_update($ret,'closed','QA'));
cm_settle_return($ret,8000,'QA-first-settlement','QA');
check(q_val('SELECT state FROM cm_return WHERE id=?',[$ret])==='closed');
check(qty()===19);
$event=['id'=>'450','version'=>800,'created'=>700,'items'=>[['remote'=>'404','price'=>9000,'qty'=>3]],'state'=>'new'];
$ext=cm_external_order('wb',0,$event);
check(cm_external_order('wb',0,$event)===$ext&&qty()===16);
cm_external_order('wb',0,['version'=>400,'state'=>'cancelled']+$event);check(qty()===16);
reject(fn()=>cm_external_order('wb',0,['id'=>'451','items'=>[['remote'=>'missing','qty'=>2,'price'=>100]]]+$event));
check(qty()===16);
cm_external_order('wb',0,['version'=>900,'state'=>'cancelled']+$event);check(qty()===19);
cm_external_order('wb',0,['version'=>1000]+$event);check(qty()===19);
reject(fn()=>cm_external_order('wb',456,$event));
$cfg['channels']=['wb.0'=>['warehouse'=>100,'stock'=>true,'reply'=>true,'order'=>true,'since'=>time()-2000],
    'ym.0'=>['stock'=>true,'campaign'=>200,'reply'=>true],'ozon.0'=>['warehouse'=>300,'stock'=>true,'reply'=>true]];
$sent=[];
$cfg['http']=function($verb,$url,$headers,$body)use(&$sent){
    $sent[]=[$verb,$url,$body];
    if(str_contains($url,'orders/status'))return ['orders'=>[['id'=>451,'wbStatus'=>'waiting'],['id'=>453,'wbStatus'=>'waiting']]];
    if(str_contains($url,'orders?'))return ['next'=>0,'orders'=>array_map(fn($id)=>['id'=>$id,'chrtId'=>$id===451?1234:404,'warehouseId'=>100,'price'=>20100,'createdAt'=>gmdate('c')],[451,453])];
    if(str_contains($url,'/question?id='))return ['data'=>['id'=>'1234','state'=>'suppliersPortalSynch','productDetails'=>['supplierArticle'=>'204'],'text'=>'?']];
    if(str_contains($url,'/question/info'))return ['id'=>'1234','sku'=>204,'text'=>'?','status'=>'NEW','answers_count'=>0];
    if(str_contains($url,'/goods-questions?'))return ['status'=>'OK','result'=>['questions'=>[['questionIdentifiers'=>['id'=>1234,'offerId'=>'204'],'text'=>'?']]]];
    if(str_contains($url,'answer/create'))return ['answer_id'=>'ref'];
    if(str_contains($url,'/info/list'))return ['items'=>[['id'=>22,'offer_id'=>'oz']]];
    if(str_contains($url,'/products/stocks'))return ['result'=>[['product_id'=>22,'warehouse_id'=>300,'updated'=>true]]];
    return ['status'=>'OK'];
};
cm_work(100);
$writes=array_filter($sent,fn($v)=>$v[0]==='PUT');
check(count($writes)===2,'Only two enabled channels receive the latest absolute quantity');
check($writes[array_key_first($writes)][2]['stocks'][0]['amount']===17);
check(cm_pull('wb',0,'order')===2&&qty()===18);
check(cm_pull('wb',0,'order')===2&&qty()===18);
check(q_val("SELECT count(*) FROM cm_job WHERE kind='order' AND state='review'")===1);
cm_link($pid,'ozon',0,'oz','300',true);
// The original disabled link was created without a configured channel. Verify it before sending.
$priorOwner=$GLOBALS['avtom_admin_user']??null;
$GLOBALS['avtom_admin_user']=['id'=>1,'name'=>'QA','role'=>'owner'];
$bind=q_one("SELECT id,binding_rev FROM cm_link WHERE market='ozon' AND shop=0 AND product=?",[$pid]);
$verify=cm_stock_guard_action(['task'=>'stock_guard_preview','type'=>'account','channel'=>'ozon.0','ids'=>[$bind['id']=>$bind['binding_rev']]],'QA');
cm_stock_guard_action(['task'=>'stock_guard_apply','token'=>$verify['token'],'confirm'=>'1'],'QA');
$GLOBALS['avtom_admin_user']=$priorOwner;
cm_link($pid,'ozon',0,'oz','300',true);
foreach(['ozon','ym','wb'] as $m){
    cm_message($m,0,'question',['id'=>1234,'sku'=>'204','body'=>'?']);
    $id=q_val('SELECT id FROM cm_thread WHERE market=?',[$m]);
    cm_reply($id,'Answer');reject(fn()=>cm_reply($id,'Answer'));
}
cm_work(100);
check(q_val("SELECT COUNT(*) FROM cm_thread WHERE state='sent'")===3);
check(q_val("SELECT COUNT(*) FROM cm_job WHERE kind='stock' AND state='review'")===0);
$cfg['http']=function(){throw new CmTransient('Timeout');};
cm_stock($pid,2,0,5100,'QA');cm_work(50);
check(q_val("SELECT COUNT(*) FROM cm_job WHERE state='retry' AND kind='stock'")===3);
$cfg['network']=true;
$cfg['payments']['yoo']=['enabled'=>true,'sbp'=>true,'shop'=>'fixture','secret'=>'fake'];
$input=['items'=>[['id'=>$pid,'qty'=>1]],'method'=>'sbp'];
$check=hash('sha256',cm_json(cm_quote($user,$input)));
$sale=cm_checkout($user,$input,cm_id(),$check);
$cfg['hold_minutes']=60;
$abandoned=cm_checkout($user,$input,cm_id(),$check);
check(cm_expire_reservations()===0);
q('UPDATE cm_order SET updated=0 WHERE id=?',[$abandoned]);
check(cm_expire_reservations()===1&&cm_order($abandoned)['state']==='cancelled'&&qty()===1);
check(cm_expire_reservations()===0);
$req=[];$amount='49.99';
$cfg['http']=function($method,$url,$headers,$body)use(&$req,&$amount){
    if($method==='POST'){
        $req=$body;return ['id'=>'pay-test','test'=>false,'status'=>'pending','recipient'=>['account_id'=>'fixture'],'metadata'=>$req['metadata'],'amount'=>$req['amount'],'confirmation'=>['confirmation_url'=>'https://yookassa.ru/payment/fixture']];
    }
    return ['id'=>'pay-test','test'=>false,'metadata'=>$req['metadata'],'amount'=>['value'=>$amount,'currency'=>'RUB'],'paid'=>true,'status'=>'succeeded','recipient'=>['account_id'=>'fixture']];
};
$link=cm_pay_open($sale,$user);check(cm_pay_open($sale,$user)===$link&&$req['payment_method_data']['type']==='sbp');
$payment=q_val('SELECT id FROM cm_payment WHERE sale=?',[$sale]);
q('UPDATE cm_order SET updated=0 WHERE id=?',[$sale]);
check(cm_expire_reservations()===0&&qty()===1);
reject(fn()=>cm_verify_payment($payment,$user));check(cm_order($sale)['payment']==='pending');
$amount='51.00';reject(fn()=>cm_verify_payment($payment,$user2));
check(cm_verify_payment($payment,$user)==='paid'&&cm_verify_payment($payment)==='paid');
check(cm_balance($user)['money']===0);
$cfg['network']=false;
$d=cm_creative($pid,false,6);
$zip=cfg('data_dir').'/slides.zip';
cm_zip_slides($pid,$d,$zip);
$z=new ZipArchive();check($z->open($zip)===true&&$z->numFiles===6);
$size=getimagesizefromstring($z->getFromIndex(0));check($size[0]===1080&&$size[1]===1440);
$z->close();
// Additional channel contracts. Remote IDs and recipients are synthetic.
$cfg['channels']['avito.0']=['order'=>true,'review'=>true,'reply'=>true,'since'=>time()-500];
$cfg['http']=function($method,$url,$headers,$body,$pdf=false){
    if(str_contains($url,'labels/'))return '%PDF-1.4';
    if(str_contains($url,'orders/labels'))return ['taskID'=>'task-1'];
    if(str_contains($url,'ratings/v1/reviews'))return ['total'=>1,'reviews'=>[['id'=>57,'text'=>'ok','canAnswer'=>true,'createdAt'=>time(),'score'=>5]]];
    if(str_contains($url,'ratings/v1/answers'))return ['id'=>12];
    if(str_contains($url,'/order-management/1/orders'))return ['orders'=>[['id'=>'e1','status'=>'ready_to_ship','createdAt'=>gmdate('c'),'items'=>[['avitoId'=>'909','count'=>1,'prices'=>['price'=>51]]]]]];
    if(str_contains($url,'/v4/posting/fbs/list'))return ['postings'=>[['posting_number'=>'1-2','status'=>'awaiting_packaging','in_process_at'=>gmdate('c'),'products'=>[['price'=>['currency'=>'RUB','amount'=>'234.03'],'quantity'=>1,'offer_id'=>'oz']]]]];
    if(str_contains($url,'/businesses/678/orders'))return ['orders'=>[['campaignId'=>200,'orderId'=>54,'programType'=>'FBS','status'=>'PROCESSING','creationDate'=>gmdate('c'),'updateDate'=>gmdate('c'),'items'=>[['offerId'=>'s1','count'=>1,'prices'=>['payment'=>['currencyId'=>'RUR','value'=>200]]]]]]];
    throw new Exception('Unexpected channel request');
};
cm_link($pid,'avito',0,'909','',false);
cm_stock($pid,11,0,5100,'QA');
check(cm_pull('avito',0,'order')===1&&qty()===10);
check(cm_pull('avito',0,'review')===1);
$id=q_val("SELECT id FROM cm_thread WHERE market='avito'");
cm_reply($id,'Спасибо за отзыв.');cm_send_answer($id);
check(q_val('SELECT state FROM cm_thread WHERE id=?',[$id])==='sent');
check(cm_label(q_one("SELECT * FROM cm_order WHERE market='avito'"))==='%PDF-1.4');
foreach(['ozon','ym'] as $m){
    $cfg['channels']["$m.0"]+=['order'=>true,'since'=>time()-1200];
    check(cm_pull($m,0,'order')===1);
}
check(qty()===8);
check(q_val("SELECT total FROM cm_order WHERE market='ozon'")===23403);
check(q_val("SELECT total FROM cm_order WHERE market='ym'")===20000);
$cfg['payments']['yandex']=['enabled'=>true,'key'=>'fixture','merchant'=>'fixture','sandbox'=>true];
$cfg['payments']['ozon']=['enabled'=>true,'url'=>'https://merchant.example.invalid/ozon','token'=>'fixture','hosts'=>['merchant.example.invalid']];
$cfg['network']=true;
$payRequest=[];
$cfg['http']=function($method,$url,$headers,$body)use(&$payRequest){
    if(str_contains($url,'yandex.ru/api/merchant')){
        if($method==='POST'){$payRequest=$body;return ['data'=>['paymentUrl'=>'https://sandbox.pay.yandex.ru/pay']];}
        return ['data'=>['order'=>['merchantId'=>'fixture','paymentStatus'=>'CAPTURED']+$payRequest]];
    }
    if($body['action']==='payment.create'){
        $payRequest=$body['data'];
        return ['ok'=>true,'result'=>['id'=>'ozon-fixture','url'=>'https://merchant.example.invalid/pay']];
    }
    return ['ok'=>true,'result'=>['id'=>'ozon-fixture','status'=>'paid']+$payRequest];
};
foreach(['yandex','ozon'] as $method){
    $input['method']=$method;
    $sale=cm_checkout($user,$input,cm_id(),hash('sha256',cm_json(cm_quote($user,$input))));
    check(str_starts_with(cm_pay_open($sale,$user),'https://'));
    $payment=q_val('SELECT id FROM cm_payment WHERE sale=?',[$sale]);
    check(cm_verify_payment($payment,$user)==='paid');
}
$cfg['delivery']=['ozon'=>['label'=>'Тестовый ПВЗ','price'=>300,'driver'=>'ozon-delivery','client'=>'example','secret'=>'fixture','point_id'=>9,'shipment_method_id'=>4,'enabled'=>true],
    'yandex'=>['label'=>'Курьер','price'=>350,'driver'=>'yandex-express','token'=>'test','sender'=>['address'=>['fullname'=>'Склад']],'enabled'=>true]];
$called=[];
$cfg['http']=function($method,$url,$headers,$body)use(&$called){
    $called[]=$url;
    if(str_contains($url,'xapi.ozon'))return ['access_token'=>'fixture'];
    if(str_ends_with($url,'/v2/delivery/check-client'))return ['available'=>true,'is_unregistered_recipient'=>false,'required_data'=>[],'available_delivery_types'=>['pick_point']];
    if(str_ends_with($url,'/v2/order/checkout'))return ['results'=>[['request_id'=>$body['postings'][0]['request_id'],'posting'=>['estimated_delivery_cost'=>['amount'=>'249.00','currency_code'=>'RUB'],'estimated_insurance_cost'=>['amount'=>'10.00','currency_code'=>'RUB'],'estimated_delivery_days'=>3]]]];
    if(str_contains($url,'create')&&str_contains($url,'ozon.ru')){
        check($body['delivery']['delivery_point']['delivery_point_id']===9&&$body['postings'][0]['dimensions']['width_mm']===200);
        return ['order_number'=>'ORDER','postings'=>[['posting_number'=>'POSTING','request_id'=>$body['postings'][0]['request_id']]]];
    }
    if(str_contains($url,'yandex.net')){
        check($body['items'][0]['dropoff_point']===2);
        return ['id'=>'claim'];
    }
    throw new Exception('Unexpected delivery request');
};
foreach(['ozon','yandex'] as $ship){
    $input['method']='yoo';$input['delivery']=$ship;$input['address']='Test address';
    reject(fn()=>cm_quote($user,['method'=>'offline']+$input));
    $quote=cm_quote($user,$input);
    $sale=cm_checkout($user,$input,cm_id(),hash('sha256',cm_json($quote)));
    cm_paid($sale,$quote['total'],'qa');
    q_upd('cm_order',['state'=>'packed'],$sale);
    q_ins('cm_parcel',['sale'=>$sale,'recipient'=>'Test','phone'=>'+70000000000','length'=>20,'width'=>20,'height'=>10,'weight'=>1500]);
    if($ship==='ozon'){
        reject(fn()=>cm_shipping($sale));
        $cfg['delivery']['ozon']['limit']=200;
        reject(fn()=>cm_shipping_quote($sale));
        check(!cm_order($sale)['tracking']);
        unset($cfg['delivery']['ozon']['limit']);
        check(cm_shipping_quote($sale)['price']===25900);
    }
    cm_shipping($sale);check((bool)cm_order($sale)['tracking']);reject(fn()=>cm_shipping($sale));
}
q('UPDATE products SET description=? WHERE id=?',['Verified description',$pid]);
$prod=cm_item($pid);
$extra=['price'=>'123.00','package'=>['length'=>150,'height'=>50,'width'=>100,'weight'=>300],'fields'=>[],'vat'=>'0','barcode'=>'4600000000000'];
foreach(['ozon','ym','wb'] as $m){
    $cfg['channels']["$m.0"]['categories'][$prod['category_id']]=['category'=>123,'type'=>350,'defaults'=>['attributes'=>[],'characteristics'=>[]]];
    $cfg['channels']["$m.0"]['publish']=true;
    $version=cm_card_edit($pid,$d,['description'=>'Channel description','point'=>[0=>'Updated'],'pos'=>[0=>2]],'QA');
    check(str_contains(cm_json(cm_publication($pid,$m,0,['draft'=>$version]+$extra)),'Channel description'));
    check(cm_item($pid)['description']==='Verified description'&&cm_card_version($pid,$version)['slides'][0]['value']==='Updated');
    reject(fn()=>cm_card_version($pid+1,$version));
    $payload=cm_publication($pid,$m,0,$extra);
    check(str_contains(cm_json($payload),$sku));
    $job=['market'=>$m,'shop'=>0,'product'=>$pid,'input'=>$extra,'digest'=>hash('sha256',cm_json($payload))];
    $job=cm_placement_enqueue(['scope'=>cm_placement_scope($m,0)]+$job,'QA');
    reject(fn()=>cm_publish(['digest'=>'incorrect']+$job));
    $cfg['http']=function($verb,$url,$headers,$body){
        if(str_contains($url,'get/cards/list'))return ['cards'=>[]];
        if(str_contains($url,'cards/upload'))return ['error'=>false];
        if(str_contains($url,'product/import'))return ['result'=>['task_id'=>45]];
        if(str_contains($url,'offer-mappings/update'))return ['status'=>'OK'];
        throw new Exception('Unexpected catalog request');
    };
    cm_publish($job);
    q("UPDATE cm_job SET state='done' WHERE id=?",[cm_placement_job($job)['job']]);
}
$media=json_decode(q_val("SELECT payload FROM cm_job WHERE kind='wb_media'"),true);
$cfg['http']=function($verb,$url,$headers,$body)use($prod){
    if(str_contains($url,'get/cards/list'))return ['cards'=>[['vendorCode'=>$prod['sku'],'brand'=>$prod['brand'],'subjectID'=>123,'nmID'=>42,'photos'=>[]]]];
    check($body['nmId']===42&&count($body['data'])>0);
    return ['error'=>false];
};
reject(fn()=>cm_publish($job));
check(cm_wb_media($media));
$cfg['suppliers']['qa']=['url'=>'https://vendor.example.invalid','token'=>'fixture'];
q_upd('cm_supplier',['connector'=>'qa'],$sp);
$cfg['http']=fn()=>['ok'=>true,'result'=>$row+['currency'=>'RUB']];
check(cm_supplier_load($sp,$row['sku'],$row['brand'])===$first);
reject(fn()=>cm_supplier_load($sp,$row['sku'],'WRONG'));
$cfg['ai']=['url'=>'https://ai.example.invalid','model'=>'fixture','key'=>'fixture'];
$cfg['http']=fn()=>['choices'=>[['message'=>['content'=>cm_json(['slides'=>[['fact'=>0,'photo'=>0,'layout'=>'hero','tone'=>'navy']]])]]]];
$aid=cm_creative($pid,true,5);
check($aid>0&&cm_item($pid)['description']==='Verified description');
$cfg['network']=false;

require_once APP_DIR.'/commerce/stock_batch.php';
function batch(string $lines,?string $key=null):array{
    $f=fopen('php://memory','w+');
    fwrite($f,"sku;revision;qty;buffer\n".$lines);
    rewind($f);
    try{return cm_stock_batch($f,$key);}finally{fclose($f);}
}
$rev=q_val('SELECT revision FROM cm_stock WHERE product=?',[$pid]);
$prevQty=qty();$price=q_val('SELECT price FROM cm_stock WHERE product=?',[$pid]);
$sheet=cm_item($pid)['sku'].";$rev;20;1";
$plan=batch($sheet);
check($plan['changed']===1&&$plan['sellable_in_changed_rows']===19&&qty()===$prevQty);
reject(fn()=>batch($sheet."\n".$sheet));
reject(fn()=>batch($sheet."\nnot-found;0;1;0",$plan['digest']));
reject(fn()=>batch($sheet.'0',$plan['digest']));
check(qty()===$prevQty);
check(batch($sheet,$plan['digest'])['applied']&&qty()===20);
check(q_val('SELECT price FROM cm_stock WHERE product=?',[$pid])===$price);
reject(fn()=>batch($sheet,$plan['digest']));
$manual=['wb'=>['kind'=>'verified','current'=>1000],'ozon'=>['kind'=>'verified','current'=>1200],'ymarket'=>['kind'=>'verified','current'=>3000]];
$priceInfo=mp_calculation_inputs([],cm_item($pid),$manual);
check($priceInfo['median']==1200&&$priceInfo['count']===3);
$priceInfo=mp_calculation_inputs([],cm_item($pid),$manual,['markets'=>['wb','ozon']]);
check($priceInfo['median']==1100&&$priceInfo['count']===2);
$rows=cm_market_amount('TEST',1,3,10000);
check(array_sum(array_map(fn($r)=>$r['qty']*$r['price'],$rows))===10000&&array_sum(array_column($rows,'qty'))===3);
$beforeQty=qty();$oldWB=$cfg['channels']['wb.0'];
$replay=['market'=>'wb','shop'=>0,'event'=>['id'=>'OLD-REPLAY','created'=>1,'version'=>2,'state'=>'new','items'=>[['remote'=>'404','warehouse'=>100,'qty'=>1,'price'=>10]]]];
check(!cm_replay_order($replay)&&qty()===$beforeQty);
$replay['event']['created']=time();$cfg['channels']['wb.0']['warehouse']=999;
check(!cm_replay_order($replay)&&qty()===$beforeQty);
$cfg['channels']['wb.0']['order']=false;
check(!cm_replay_order($replay)&&qty()===$beforeQty);
$cfg['channels']['wb.0']=$oldWB;
require_once APP_DIR.'/commerce/preflight.php';
$before=q_val('SELECT COUNT(*) FROM cm_job');
$info=cm_preflight();
check($info['schema']===56&&in_array('Внешние операции продаж отключены',$info['notes'],true));
check(!str_contains(cm_json($info),'fixture')&&!str_contains(cm_json($info),'Bearer '));
check($before===q_val('SELECT COUNT(*) FROM cm_job'));
$cfg['channels']['wb.0']['warehouse']=999;
$link=q_val("SELECT id FROM cm_link WHERE market='wb' AND product=?",[$pid]);
reject(fn()=>cm_stock_send(['link'=>$link,'revision'=>q_val('SELECT revision FROM cm_stock WHERE product=?',[$pid])]));
reject(fn()=>cm_link($pid,'wb',0,'0','0',true));
foreach(['finance','connections','warehouse','fulfill','pay','media','insights','shipping','fbo','inbox','inventory','marketing','billing','planner','performance','operations','phone','refund','requests','points','studio','supplier-rest','listing','assortment','limits','crm','notifications','fulfill-pick','account','packages','receipts','queue','watch','procurement','ozon-delivery','media-sets','yoo-receipts','tariffs','checkout-guard','phone-call','dispatch','cashflow','stock-guard','settlement','placements','business-review','supplier-review','trial','sale-audit','fee-review','unified-orders','packages-wb'] as $suite){
    $module=__DIR__.'/test-'.$suite.'.php';
    (static function($path){require $path;})($module);
}
check(q_all('PRAGMA foreign_key_check')===[]);
check(q_val('PRAGMA integrity_check')==='ok');
echo "PASS $checks checks, ".$argv[1]." install. No external requests.\n";
