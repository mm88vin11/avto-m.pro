<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$staff=$GLOBALS['avtom_admin_user']??null;
$prior=$GLOBALS['CFG']['commerce'];
$dev=cfg('dev');
db()->beginTransaction();
try{
    $posts=0;$reads=0;$status='succeeded';$mode='timeout';$issued=[];$wrong=false;
    $GLOBALS['CFG']['commerce']=[
        'network'=>true,'hold_minutes'=>15,
        'payments'=>[
            'yoo'=>['enabled'=>true,'sbp'=>true,'shop'=>'pay-fixture','secret'=>'fixture'],
            'yandex'=>['enabled'=>true,'sandbox'=>true,'merchant'=>'fixture','key'=>'fixture']
        ],
        'http'=>static function($method,$url,$headers,$body)use(&$posts,&$reads,&$status,&$mode,&$issued,&$wrong){
            if($method==='POST'){
                ++$posts;$issued=$body;
                if($mode==='reject')throw new CmRequestRejected('Declined');
                if($mode==='invalid')return ['id'=>'invalid-url','test'=>false,'status'=>'pending','metadata'=>$issued['metadata'],'amount'=>$issued['amount'],'recipient'=>['account_id'=>'pay-fixture'],'confirmation'=>['confirmation_url'=>'https://bad.invalid/']];
                throw new CmTransient('Timeout after request');
            }
            check($method==='GET');++$reads;
            if(str_contains($url,'yandex.ru/')){
                check(str_ends_with($url,'/'.$issued['orderId']));
                return ['data'=>['order'=>['merchantId'=>'fixture','paymentStatus'=>'CAPTURED']+$issued]];
            }
            $meta=$issued['metadata'];
            if($wrong)$meta['sale']='999999';
            return ['id'=>basename($url),'test'=>false,'recipient'=>['account_id'=>'pay-fixture'],'amount'=>$issued['amount'],
                'confirmation'=>['confirmation_url'=>'https://yookassa.ru/payment/recovered'],
                'metadata'=>$meta,'status'=>$status,'paid'=>$status==='succeeded'];
        }
    ]+$prior;
    $GLOBALS['CFG']['dev']=false;
    $GLOBALS['CFG']['commerce']['payments']['yoo']['sandbox']=true;
    check(!cm_ready_payment('yoo')&&!cm_ready_payment('sbp')&&!cm_ready_payment('yandex'));
    $GLOBALS['CFG']['commerce']['payments']['yoo']['sandbox']=false;
    $GLOBALS['CFG']['dev']=true;
    $buyer=cm_register('Покупатель','payment-check@example.invalid','test-fixture-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    $product=q_val('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 1');
    cm_stock($product,10,0,12799,'QA');
    $open=static function($method='yoo')use($buyer,$product){
        $data=['items'=>[['id'=>$product,'qty'=>1]],'method'=>$method];
        $sale=cm_checkout($buyer,$data,cm_id(),hash('sha256',cm_json(cm_quote($buyer,$data))));
        reject(fn()=>cm_pay_open($sale,$buyer));
        $id=q_val('SELECT id FROM cm_payment WHERE sale=?',[$sale]);
        check(q_val('SELECT id FROM cm_job WHERE uniq=?',["payment:$id"])>0);
        return [$sale,$id];
    };
    $holdJobs=static fn()=>q("UPDATE cm_job SET next=? WHERE state IN ('pending','retry')",[time()+3600]);
    $job=static fn($id)=>q_val("SELECT state FROM cm_job WHERE uniq=?",["payment:$id"]);
    [$sale,$id]=$open();
    reject(fn()=>cm_pay_open($sale,$buyer));
    check($posts===1);
    ob_start();cm_customer_order(cm_order($sale));$page=ob_get_clean();
    check(str_contains($page,'сверяет счёт')&&!str_contains($page,'value="pay"'));
    q("UPDATE cm_order SET updated=0 WHERE id=?",[$sale]);
    q("UPDATE cm_payment SET created=0 WHERE id=?",[$id]);
    q("DELETE FROM cm_job WHERE uniq=?",["payment:$id"]);
    $holdJobs();
    check(cm_work(1)===1&&$job($id)==='review');
    cm_expire_reservations();
    check(cm_order($sale)['state']==='new');
    $action=['task'=>'payment_check','id'=>$sale,'payment_id'=>$id,'external'=>'recovered-payment'];
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action($action,'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    reject(fn()=>cm_admin_action(['id'=>0]+$action,'QA'));
    check($reads===0);
    $wrong=true;
    reject(fn()=>cm_admin_action($action,'QA'));
    check(q_val('SELECT external FROM cm_payment WHERE id=?',[$id])===null&&cm_order($sale)['payment']==='pending');
    $wrong=false;$status='pending';
    cm_admin_action($action,'QA');
    check($job($id)==='pending');
    check(cm_pay_open($sale,$buyer)==='https://yookassa.ru/payment/recovered');
    $status='succeeded';
    cm_admin_action($action,'QA');cm_admin_action($action,'QA');
    check($posts===1&&cm_order($sale)['payment']==='paid'&&$job($id)==='done');
    check(q_val('SELECT COUNT(*) FROM cm_ledger WHERE sale=?',[$sale])===2);
    [$sale,$id]=$open('sbp');
    cm_state($sale,'cancelled','QA');
    $holdJobs();
    cm_payment_hint(['object'=>['metadata'=>$issued['metadata'],'id'=>'late-payment']]);
    check(cm_order($sale)['payment']==='void'&&q_val('SELECT external FROM cm_payment WHERE id=?',[$id])===null);
    check(cm_work(1)===1&&$job($id)==='done'&&cm_order($sale)['payment']==='refund_due');
    [$sale,$id]=$open('yandex');
    check(cm_verify_payment($id)==='paid'&&$job($id)==='done'&&$posts===3);
    $mode='reject';
    [$sale,$id]=$open();
    check($job($id)==='done'&&q_val('SELECT state FROM cm_payment WHERE id=?',[$id])==='cancelled');
    $mode='invalid';
    reject(fn()=>cm_pay_open($sale,$buyer));
    $invoice=q_one('SELECT * FROM cm_payment WHERE sale=? ORDER BY id DESC LIMIT 1',[$sale]);
    check($invoice['external']==='invalid-url'&&$invoice['url']===null&&$invoice['state']==='pending');
    $status='canceled';
    check(cm_verify_payment($invoice['id'])==='cancelled'&&$posts===5);
}finally{
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$staff;
    $GLOBALS['CFG']['commerce']=$prior;
    $GLOBALS['CFG']['dev']=$dev;
}
