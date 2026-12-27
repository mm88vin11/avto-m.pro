<?php
// No cash register, payment server, mail, credentials or production database.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$saved=$GLOBALS['CFG']['commerce'];$staff=$GLOBALS['avtom_admin_user']??null;$get=$_GET;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $g=['enabled'=>true,'sandbox'=>true,'shop'=>'cash-fixture','secret'=>'test_fixture','receipt'=>true,
        'receipt_confirm'=>true,'vat'=>'2','delivery_vat'=>'6'];
    $calls=0;
    $cfg=['test'=>true,'network'=>true,'payments'=>['yoo'=>$g],
        'delivery'=>['courier'=>['enabled'=>true,'driver'=>'yandex-express','label'=>'Курьер','price'=>300]],
        'http'=>static function()use(&$calls){$calls++;throw new LogicException('Unexpected HTTP during receipt review');}];
    $buyer=cm_register('Покупатель','receipt-check@example.invalid','fixture-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    cm_entry($buyer,null,'Для проверки',0,50000,'receipt-test-bonus');
    $product=q_val('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 1');
    cm_stock($product,30,0,15003,'QA');
    $input=['items'=>[['id'=>$product,'qty'=>3]],'method'=>'yoo','delivery'=>'courier','bonus'=>'1.26',
        'recipient'=>'Получатель','address'=>'Москва, ул. Тестовая, дом 1','phone'=>'+79000000010'];
    $make=static function($input)use($buyer){return cm_checkout($buyer,$input,cm_id(),hash('sha256',cm_json(cm_quote($buyer,$input))));};
    $sale=$make($input);cm_discount($sale,253,'QA');$o=cm_order($sale);
    $render=static function($sale,$target='income'){
        $_GET=['receipt'=>$target];
        ob_start();cm_receipt_panel($sale);return ob_get_clean();
    };
    $action=static fn($v)=>cm_admin_action(['task'=>'receipt_review']+$v,'QA');
    $form=static function($sale,$target='income',$document='123'){
        $plan=cm_receipt_plan($sale,$target);
        return compact('sale','target','document')+['checked'=>1,'review'=>'checked','reported'=>cm_decimal($plan['doc']['amount']),
            'storage'=>'1111222233334444','revision'=>$plan['revision']];
    };
    $plan=cm_receipt_plan($sale);
    check(!$plan['paid']&&count($plan['rows'])===3&&$plan['rows'][2]['service']);
    check($plan['tax']===['goods'=>'Код 2','service'=>'Код 6']);
    check(!str_contains($render($sale),'value="receipt_review"'));
    $preview=$form($sale);reject(fn()=>$action($preview));
    $p=q_ins('cm_payment',['sale'=>$sale,'gateway'=>'yoo','state'=>'paid','created'=>time(),'external'=>'receipt-test','amount'=>$o['total'],
        'nonce'=>cm_id(),'account_ref'=>cm_billing_account('yoo',$g),'refund_profile'=>cm_payback_profile('yoo',$g),'receipt_registration'=>'pending']);
    cm_paid($sale,$o['total'],'receipt-test');
    $cfg['network_lock']=true;$cfg['payments']['yoo']['vat']='4';
    $form1=$form($sale);$html=$render($sale);
    check(str_contains($html,'Код 2')&&str_contains($html,'Код 6')&&str_contains($html,'обрабатывается'));
    foreach(['receipt-check@example','test_fixture','cash-fixture','+79000000010'] as $hidden)check(!str_contains($html,$hidden));
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    check($render($sale)==='');reject(fn()=>cm_receipt_plan($sale));reject(fn()=>$action($form1));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $unchanged=static fn()=>[q_one('SELECT * FROM cm_payment WHERE id=?',[$p]),cm_order($sale),cm_balance($buyer),
        q_val('SELECT count(*) FROM cm_job'),q_val('SELECT qty FROM cm_stock WHERE product=?',[$product])];
    $before=$unchanged();
    reject(fn()=>$action($preview));
    foreach(['review'=>'paid','reported'=>'0.01','storage'=>'x','document'=>'-1','revision'=>'old','checked'=>0,'target'=>'refund-99'] as $k=>$v)
        reject(fn()=>$action([$k=>$v]+$form1));
    check(!$plan['history']);
    reject(fn()=>$action(['review'=>'missing']+$form1));
    $missing=['review'=>'missing','reported'=>'','storage'=>'','document'=>'']+$form1;
    $action($missing);reject(fn()=>$action($missing));reject(fn()=>$action($form1));
    $action(['review'=>'mismatch','reported'=>'1']+$form($sale));
    $action($form($sale));
    reject(fn()=>$action($form($sale)));
    check($before===$unchanged()&&$calls===0);
    $plan=cm_receipt_plan($sale);
    check(array_column($plan['history'],'state')===['checked','mismatch','missing']);
    check(str_contains($render($sale),'ФД 123')&&str_contains($render($sale),'История ручной сверки'));
    q_upd('cm_order',['state'=>'done'],$sale);
    reject(fn()=>$action($form($sale,'final')));
    $action($form($sale,'final','124'));
    $line=q_val('SELECT id FROM cm_line WHERE sale=?',[$sale]);
    $sum=0;
    foreach([1,2] as $qty){
        $claim=cm_return($buyer,$line,$qty,'Проверка');
        foreach(['approved','received'] as $stage)cm_return_update($claim,$stage,'QA');
        cm_inspect_return($claim,$qty,'','QA');
        $amount=q_val('SELECT amount FROM cm_return WHERE id=?',[$claim]);$sum+=$amount;
        cm_settle_return($claim,$amount,'receipt-test-'.$qty,'QA');
        $target='refund-'.q_val('SELECT id FROM cm_refund WHERE claim=?',[$claim]);
        $review=cm_receipt_plan($sale,$target);$rows=$review['rows'];
        check(!$review['notes']&&$review['doc']['amount']===$amount);
        check(array_sum(array_map(static fn($r)=>$r['qty']*$r['price'],$rows))===$amount);
        check(end($rows)['service']===($qty===2));
        $action($form($sale,$target,(string)(124+$qty)));
        check(str_contains($render($sale,$target),'Сверено с чеком'));
        if($qty===1){
            q_upd('cm_return',['unit_offset'=>null],$claim);
            check(!cm_receipt_plan($sale,$target)['rows']);reject(fn()=>$action($form($sale,$target,'999')));
            q_upd('cm_return',['unit_offset'=>0],$claim);
        }
    }
    check($sum===$o['total']&&cm_order($sale)['payment']==='refunded');
    q_upd('cm_payment',['refund_profile'=>null],$p);
    check(cm_receipt_plan($sale)['tax']===null);
    $other=$make(['items'=>$input['items'],'method'=>'offline']);$cash=cm_order($other);
    cm_paid($other,$cash['total'],'cash-test');
    check(cm_receipt_plan($other)['tax']===null);
    reject(fn()=>$action($form($other)));
    cm_state($other,'cancelled','QA');cm_cancel_refund($other,'cash-test-ref','QA');
    $target='refund-'.q_val('SELECT id FROM cm_refund WHERE sale=?',[$other]);
    $action($form($other,$target,'208'));
    check(count(cm_receipt_plan($other,$target)['history'])===1&&$calls===0);
    foreach(['pending','succeeded','canceled'] as $state)check(cm_receipt_observed(['receipt_registration'=>$state])===$state);
    check(cm_receipt_observed([])===null&&cm_receipt_observed(['receipt_registration'=>['secret']])==='unknown');
}finally{
    db()->rollBack();$_GET=$get;
    $GLOBALS['CFG']['commerce']=$saved;$GLOBALS['avtom_admin_user']=$staff;unset($GLOBALS['cm_conn_cache']);
}
