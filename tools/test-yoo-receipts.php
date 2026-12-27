<?php
// Payment-bound receipt lookup. All reads terminate in the local fixture below.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$savedConfig=$GLOBALS['CFG']['commerce'];$savedUser=$GLOBALS['avtom_admin_user']??null;$savedSession=$_SESSION??[];$savedGet=$_GET;
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];$_SESSION=['csrf'=>'test'];$_GET=['receipt'=>'income'];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $g=['enabled'=>true,'sbp'=>true,'sandbox'=>true,'shop'=>'qa-receipts','secret'=>'test_fixture','receipt'=>true,
        'receipt_confirm'=>true,'vat'=>'2','delivery_vat'=>'6'];
    $cfg=['network'=>true,'test'=>true,'payments'=>['yoo'=>$g]];
    $mode='';$calls=0;$gets=0;$nonce=cm_id();
    $sale=q_ins('cm_order',['market'=>'site','shop'=>0,'remote'=>'qa-yoo-receipts','version'=>1,'state'=>'shipped','payment'=>'paid',
        'method'=>'yoo','delivery'=>'express','address'=>'Тестовая','freight'=>30000,'subtotal'=>30609,'discount'=>1,'total'=>60608,
        'created'=>time(),'updated'=>time()]);
    q_ins('cm_line',['sale'=>$sale,'product'=>1,'sku'=>'D-1','title'=>'Деталь','qty'=>3,'price'=>10203,'picked'=>3]);
    $base=['sale'=>$sale,'amount'=>60608,'created'=>time(),'gateway'=>'yoo','state'=>'paid','external'=>'operation-100',
        'nonce'=>$nonce,'account_ref'=>cm_billing_account('yoo',$g),'refund_profile'=>cm_payback_profile('yoo',$g),'receipt_registration'=>'pending'];
    $payment=q_ins('cm_payment',$base);
    $cfg['http']=static function($verb,$url,$headers,$body,$binary,$form)use(&$cfg,$sale,$nonce,&$mode,&$gets,&$calls){
        $calls++;
        check($verb==='GET'&&!$binary&&!$form&&$body===null&&!db()->inTransaction());
        check($headers===['Authorization: Basic '.base64_encode('qa-receipts:test_fixture')]);
        $money=static fn($v)=>['currency'=>'RUB','value'=>$v];
        if($url==='https://api.yookassa.ru/v3/payments/operation-100'){
            $r=['id'=>'operation-100','payment_method'=>['type'=>$mode==='sbp'?'sbp':'bank_card'],
                'metadata'=>['nonce'=>$nonce,'sale'=>(string)$sale],'amount'=>$money('606.08'),'recipient'=>['account_id'=>'qa-receipts'],
                'test'=>true,'status'=>'succeeded','paid'=>true,'receipt_registration'=>'succeeded'];
            if($mode==='id')$r['id']='operation-101';
            if($mode==='sale')$r['metadata']['sale']='99999';
            if($mode==='nonce')$r['metadata']['nonce']=cm_id();
            if($mode==='shop')$r['recipient']['account_id']='other';
            if($mode==='live')$r['test']=false;
            if($mode==='sum')$r['amount']=$money('606.09');
            if($mode==='refund')$r['refunded_amount']=$money('1.05');
            if($mode==='pending')$r['status']='pending';
            if($mode==='unpaid')$r['paid']=false;
            if($mode==='instrument')$r['payment_method']['type']='cash';
            return $r;
        }
        $gets++;
        $list='https://api.yookassa.ru/v3/receipts?payment_id=operation-100&limit=20';
        $more=$url===$list.'&cursor='.rawurlencode('+more/1=');
        check($url===$list||$more);
        $line=static fn($name,$price,$qty,$vat,$subject)=>['description'=>$name,'quantity'=>$qty,'amount'=>$money($price),
            'vat_code'=>$vat,'payment_subject'=>$subject,'payment_mode'=>'full_prepayment','measure'=>'piece'];
        $row=['id'=>$more?'rcpt-2':'rcpt-1','type'=>'payment','payment_id'=>'operation-100','status'=>$more?'canceled':'succeeded',
            'registered_at'=>'2026-01-01T10:12:00Z','fiscal_storage_number'=>'1234000012340000','fiscal_document_number'=>'741',
            'fiscal_attribute'=>'private-attribute','customer'=>['email'=>'private-customer'],'settlements'=>[['type'=>'cashless','amount'=>$money('606.08')]],
            'items'=>[$line('Доставка','300.00','1.000',6,'service'),$line('Деталь','102.03','2.000',2,'commodity'),$line('Деталь','102.02','1',2,'commodity')]];
        if($mode==='limit')throw new CmServiceWait(150,429);
        if($mode==='timeout'&&$more)throw new CmTransient('timeout');
        if($mode==='empty')return ['type'=>'list','items'=>[]];
        if($mode==='wrong-page'&&$more)$row['payment_id']='operation-101';
        if($mode==='no-link')unset($row['payment_id']);
        if($mode==='other-shop')$row['on_behalf_of']='other';
        if($mode==='unknown')$row['status']='active';
        if($mode==='currency')$row['settlements'][0]['amount']['currency']='USD';
        if($mode==='fraction')$row['items'][0]['quantity']='1.020';
        if($mode==='items')unset($row['items']);
        if($mode==='receipt-id')$row['id']='<script>';
        if($mode==='duplicate')$row['id']='rcpt-1';
        if($mode==='vat')$row['items'][2]['vat_code']=1;
        if($mode==='qty')$row['items'][1]['quantity']='1.000';
        if($mode==='title')$row['items'][1]['description']='Другая деталь';
        if($mode==='mode')$row['items'][2]['payment_mode']='full_payment';
        if($mode==='price')$row['items'][2]['amount']=$money('102.03');
        if($mode==='amount')$row['settlements'][0]['amount']=$money('606.09');
        if($mode==='settle')$row['settlements'][0]['type']='prepayment';
        if($mode==='race'&&$more)$cfg['payments']['yoo']['shop']='different';
        if($mode==='returned'&&$more){$row['type']='refund';$row['refund_id']='return-123';}
        return ['type'=>'list','items'=>[$row],'next_cursor'=>$more&&$mode!=='loop'?null:'+more/1='];
    };
    $action=static fn($input)=>cm_admin_action($input,'QA');
    $render=static function()use($sale){ob_start();cm_receipt_panel($sale);return ob_get_clean();};
    $form=static function()use($sale,$payment,$render){
        $html=$render();check(str_contains($html,'value="yoo_receipts"')&&str_contains($html,'value="receipt_review"'));
        check(preg_match('/name="token" value="([0-9a-f]{32})"/D',$html,$m));
        return compact('sale','payment')+['task'=>'yoo_receipts','token'=>$m[1],'confirm'=>1];
    };
    $order=cm_order($sale);
    $first=$form();$GLOBALS['avtom_admin_user']['role']='manager';
    reject(fn()=>$action($first));check($render()==='');$GLOBALS['avtom_admin_user']['role']='owner';
    foreach([['confirm'=>0],['token'=>'other'],['payment'=>$payment+1],['sale'=>$sale+1]] as $bad)reject(fn()=>$action($bad+$first));
    $cfg['network_lock']=true;reject(fn()=>$action($first));check(!str_contains($render(),'value="yoo_receipts"'));unset($cfg['network_lock']);
    foreach([['receipt'=>false],['receipt_confirm'=>false],['shop'=>'other'],['secret'=>'live_fixture'],['enabled'=>false]] as $bad){
        $cfg['payments']['yoo']=$bad+$g;reject(fn()=>$action($first));
    }
    $cfg['payments']['yoo']=$g;
    foreach([['account_ref'=>null],['refund_profile'=>null],['state'=>'pending'],['amount'=>60609],['gateway'=>'sbp'],['external'=>'../../private']] as $bad){
        q_upd('cm_payment',$bad,$payment);reject(fn()=>$action($first));q_upd('cm_payment',$base,$payment);
    }
    check(!$calls);
    foreach(['id','sale','nonce','shop','live','sum','refund','pending','unpaid','instrument'] as $mode)reject(fn()=>$action($form()));
    check(!$gets);
    foreach(['timeout','wrong-page','no-link','other-shop','unknown','currency','fraction','items','receipt-id','duplicate','loop','race'] as $mode){
        reject(fn()=>$action($form()));check(!isset($_SESSION['cm_yoo_report']));
    }
    $cfg['payments']['yoo']=$g;
    $mode='limit';reject(fn()=>$action($form()));$count=$calls;
    check($_SESSION['cm_yoo_wait']>time()+140&&str_contains($render(),'Повторите запрос после'));
    reject(fn()=>$action($first));check($calls===$count);unset($_SESSION['cm_yoo_wait']);
    foreach(['vat','qty','title','mode','price','amount','settle'] as $mode){
        $action($form());check(!$_SESSION['cm_yoo_report']['list'][0]['same']);
    }
    $mode='empty';$action($form());check(str_contains($render(),'не вернула чеков оплаты'));
    $mode='returned';$action($form());check(count($_SESSION['cm_yoo_report']['list'])===1&&$_SESSION['cm_yoo_report']['other']===1);
    $cfg['payments']['yoo']['vat']='1'; // The payment was issued with VAT code 2.
    $mode='';$post=$form();$result=$action($post);reject(fn()=>$action($post));
    $report=$_SESSION['cm_yoo_report'];$html=$render();
    check(str_ends_with($result['redirect'],'#yoo-receipts')&&$report['registration']==='succeeded');
    check(count($report['list'])===2&&$report['list'][0]['same']&&$report['list'][0]['sum']===60608);
    check(str_contains($html,'ФД 741')&&str_contains($html,'регистрация отменена')&&!str_contains($html.cm_json($_SESSION),'private-'));
    check(cm_order($sale)===$order&&q_val('SELECT receipt_registration FROM cm_payment WHERE id=?',[$payment])==='pending'
        &&!q_val('SELECT 1 FROM cm_receipt_review WHERE sale=?',[$sale]));
    $_SESSION['cm_yoo_report']['checked']=time()-301;check(!str_contains($render(),'ФД 741')&&!isset($_SESSION['cm_yoo_report']));
    $mode='sbp';q_upd('cm_order',['method'=>'sbp'],$sale);
    q_upd('cm_payment',['gateway'=>'sbp','account_ref'=>cm_billing_account('sbp',$g)],$payment);
    $action($form());check($_SESSION['cm_yoo_report']['list'][0]['same']);
}finally{
    $_GET=$savedGet;$_SESSION=$savedSession;$GLOBALS['CFG']['commerce']=$savedConfig;$GLOBALS['avtom_admin_user']=$savedUser;unset($GLOBALS['cm_conn_cache']);
}
