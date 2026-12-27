<?php
// The owner dashboard must be a projection only. No live credentials, network or worker.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/settlement_queue.php';
$saved=$GLOBALS['CFG']['commerce'];$user=$GLOBALS['avtom_admin_user']??null;$get=$_GET;
db()->beginTransaction();
try{
    $GLOBALS['CFG']['commerce']=['test'=>true,'network'=>false,'network_lock'=>true,'http'=>static fn()=>throw new LogicException('Unexpected HTTP')];
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_settlement_tasks([]));
    $nav=cm_business_links(['orders'=>'Все заказы','returns'=>'Возвраты'],'orders',[]);
    check(!isset($nav['sub']['settlement']));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $nav=cm_business_links(['orders'=>'Все заказы','settlement'=>'Сверка заказов'],'settlement',[]);
    check($nav['active']==='orders'&&isset($nav['sub']['settlement']));
    foreach([['page'=>0],['kind'=>'bad'],['sale'=>['1']],['state'=>'done'],['ref'=>str_repeat('n',181)],['age'=>-1]] as $bad)
        reject(fn()=>cm_settlement_tasks($bad));
    $now=time();$then=$now-3*86400;
    $base=['market'=>'site','shop'=>0,'version'=>1,'address'=>'private-address','recipient'=>'private-name','phone'=>'private-phone',
        'created'=>$then,'updated'=>$then,'method'=>'yoo','payment'=>'pending','delivery'=>'qa-oz','subtotal'=>29901,'total'=>29901,'state'=>'new'];
    $sale=q_ins('cm_order',['remote'=>'qa-sum-1']+$base);
    $p=q_ins('cm_payment',compact('sale')+['gateway'=>'yoo','amount'=>29901,'state'=>'opening','nonce'=>'private-nonce',
        'account_ref'=>'private-account','created'=>$then,'url'=>'private-url','external'=>'QA-INVOICE-25']);
    cm_queue('payment','payment:'.$p,['id'=>$p,'other'=>'private-field']);
    $list=static fn($input=[])=>cm_settlement_tasks($input+['sale'=>$sale],$now);
    $tasks=static fn($kind)=>$list(['kind'=>$kind])['rows'];
    check($list()['counts']===['check'=>1]&&$tasks('payment')[0]['reason']==='opening');
    check($list(['age'=>3])['total']===1&&$list(['age'=>4])['total']===0);
    check($list(['ref'=>'QA-INVOICE-25'])['found'][0]['id']===$sale&&$list(['ref'=>'%'])['found']===[]);
    cm_billing_status_wait('payment',$p,new CmServiceWait(360,429));
    check($list()['counts']===['wait'=>1]&&$list(['state'=>'check'])['total']===0);
    q("UPDATE cm_job SET state='running',updated=? WHERE uniq=?",[$then,'payment:'.$p]);
    check($list()['counts']===['check'=>1]);
    q("UPDATE cm_job SET state='done' WHERE uniq=?",['payment:'.$p]);
    q_upd('cm_payment',['state'=>'paid','receipt_registration'=>'canceled'],$p);
    q_upd('cm_order',['state'=>'packed','payment'=>'paid'],$sale);
    check($tasks('payment')===[]&&$tasks('receipt')[0]['reason']==='unregistered');
    check($tasks('shipping')[0]['reason']==='pack');
    q_ins('cm_parcel',compact('sale')+['weight'=>500,'height'=>20,'length'=>12,'width'=>22,'phone'=>'private-phone','recipient'=>'private-name']);
    check($tasks('shipping')[0]['reason']==='prepare');
    q_ins('cm_shipping_quote',compact('sale')+['digest'=>'private-digest','price'=>30000,'term'=>'3 дня','destination'=>'private-address','created'=>$then]);
    check($tasks('shipping')[0]['reason']==='expired');
    q_ins('cm_shipment',compact('sale')+['driver'=>'ozon-delivery','created'=>$then]);
    check($tasks('shipping')[0]['reason']==='unknown');
    q("UPDATE cm_shipment SET remote='QA-ORDER',tracking='QA-POST',status='forming_failed',title='В пути' WHERE sale=?",[$sale]);
    check($tasks('shipping')[0]['reason']==='stopped');
    q("UPDATE cm_shipment SET status='on_way',next_check=? WHERE sale=?",[$then,$sale]);
    check($tasks('shipping')[0]['reason']==='status');
    q("UPDATE cm_shipment SET status='delivered',next_check=NULL WHERE sale=?",[$sale]);
    check($tasks('shipping')[0]['reason']==='handover');
    q_upd('cm_order',['tracking'=>'QA-POST','state'=>'done'],$sale);
    check(!$tasks('shipping')&&in_array('contract',array_column($tasks('receipt'),'reason'),true));
    $note=compact('sale')+['stage'=>'income','expected'=>29901,'actor'=>'private-actor','created'=>$now];
    q_ins('cm_receipt_review',['revision'=>cm_id(),'state'=>'missing']+$note);
    check($list(['kind'=>'receipt','state'=>'check'])['rows'][0]['reason']==='missing');
    q_ins('cm_receipt_review',['revision'=>cm_id(),'state'=>'checked','reported'=>29901,'storage'=>'1234567890123456','document'=>'123']+$note);
    check($list(['kind'=>'receipt','state'=>'check'])['total']===0);
    q_ins('cm_ozon_return',compact('sale')+['posting'=>'QA-POST','method'=>12,'account_ref'=>'private-account','waybill'=>'QA-BACK',
        'status'=>'received','kind'=>'client_return','status_at'=>$now*1000000,'created'=>$then*1000000,'checked'=>$now]);
    check($tasks('reverse')[0]['reason']==='returned');
    $line=q_ins('cm_line',compact('sale')+['product'=>1,'sku'=>'QA','title'=>'Деталь','qty'=>25,'price'=>123]);
    $baseClaim=compact('sale','line')+['reason'=>'private-reason','qty'=>1,'state'=>'new','created'=>$then,'updated'=>$then];
    $claim=q_ins('cm_return',$baseClaim);
    check($tasks('claim')[0]['reason']==='new');
    q_upd('cm_return',['state'=>'approved'],$claim);check($tasks('claim')[0]['bucket']==='wait');
    q_upd('cm_return',['state'=>'received'],$claim);check($tasks('claim')[0]['reason']==='inspect');
    q_upd('cm_return',['restock'=>0,'inspected'=>$now,'amount'=>123,'bonus'=>0],$claim);
    check(!$tasks('reverse')&&!$tasks('claim')&&$tasks('refund')[0]['reason']==='payout');
    $payback=q_ins('cm_payback',compact('sale','claim')+['payment'=>$p,'amount'=>123,'prior'=>0,'revision'=>cm_id(),'nonce'=>'private-key',
        'external'=>'QA-PAYBACK','state'=>'pending','actor'=>'private-actor','created'=>$then,'updated'=>$then]);
    check(count($tasks('refund'))===1&&$tasks('refund')[0]['reason']==='bank');
    q_upd('cm_payback',['state'=>'succeeded'],$payback);q_upd('cm_return',['state'=>'closed'],$claim);
    $refund=q_ins('cm_refund',compact('sale','claim')+['amount'=>123,'bonus'=>0,'ref'=>'QA-REFUND','ref_key'=>'QA-REFUND','actor'=>'private-actor','created'=>$now]);
    check(!$tasks('refund')&&str_ends_with($list(['kind'=>'receipt','state'=>'check'])['rows'][0]['link'],"?id=$sale&receipt=refund-$refund#receipts"));
    foreach(['QA-INVOICE-25','QA-ORDER','QA-POST','QA-BACK','QA-PAYBACK','QA-REFUND'] as $ref)
        check(cm_settlement_tasks(compact('ref'))['found'][0]['id']===$sale);
    foreach(['private-key','private-account','private-address','private-nonce'] as $ref)check(!cm_settlement_tasks(compact('ref'))['found']);
    $other=q_ins('cm_order',['remote'=>'qa-cancel','state'=>'cancelled','payment'=>'refund_due']+$base);
    check(cm_settlement_tasks(['sale'=>$other,'kind'=>'refund'])['rows'][0]['reason']==='cancel');
    $market=q_ins('cm_order',['remote'=>'qa-outside','market'=>'ozon','state'=>'cancelled','payment'=>'refund_due']+$base);
    check(cm_settlement_tasks(['sale'=>$market])['total']===0);
    for($i=0;$i<26;$i++)q_ins('cm_return',$baseClaim);
    $start=$tasks('claim');$end=$list(['kind'=>'claim','page'=>12]);
    check(count($start)===25&&$end['pages']===2&&$end['page']===2&&count($end['rows'])===1);
    check(!in_array($end['rows'][0]['entity'],array_column($start,'entity'),true));
    $touches=q_val('SELECT total_changes()');
    $_GET=compact('sale');
    ob_start();(static function(){require APP_DIR.'/commerce/admin_settlement.php';})();$html=ob_get_clean();
    check(!str_contains(cm_json($list()),'private-')&&!str_contains($html,'private-')&&!str_contains($html,'method="post"'));
    check(str_contains($html,'Внешний обмен выключен')&&str_contains($html,'Новая заявка')&&str_contains($html,'Следующие'));
    check(q_val('SELECT total_changes()')===$touches);
}finally{
    db()->rollBack();
    $_GET=$get;$GLOBALS['CFG']['commerce']=$saved;$GLOBALS['avtom_admin_user']=$user;unset($GLOBALS['cm_conn_cache']);
}
