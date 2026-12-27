<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$saved=$GLOBALS['CFG']['commerce'];$user=$GLOBALS['avtom_admin_user']??null;
$get=$_GET;$session=$_SESSION??[];$post=$_POST;
db()->beginTransaction();
try{
    $_SESSION=['csrf'=>cm_id()];$_POST=[];
    $mail=[];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['test'=>true,'network'=>true,'mail'=>true,
        'http'=>static function(){throw new LogicException('Unexpected request');},
        'mailer'=>static function($to,$subject,$body)use(&$mail){$mail[]=compact('to','subject','body');return true;}];
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'CRM','id'=>1];
    cm_mkt_change(['active'=>'1','audience'=>'20','budget'=>'1000','gap'=>'0','version'=>cm_mkt_policy()['version'],'confirm'=>'1'],'CRM');
    $render=static function(array $params){
        $_GET=$params;$actor='CRM';$result=[];$id=(int)($params['id']??0);
        ob_start();
        try{require APP_DIR.'/commerce/admin_crm.php';}finally{$html=ob_get_clean();}
        return $html;
    };
    $make=static function($name,$sub){
        $id=cm_register($name,$name.'@example.invalid','example-password',$sub);
        q_upd('cm_customer',['verified'=>1],$id);
        return $id;
    };
    $event=static fn($id)=>q_one('SELECT * FROM cm_crm_consent WHERE customer=? ORDER BY id DESC LIMIT 1',[$id]);
    $order=static function($customer,$amount,$when,$sku,$code='',$market='site'){
        $id=q_ins('cm_order',['market'=>$market,'shop'=>0,'remote'=>cm_id(),'version'=>1,'customer'=>$customer,'state'=>'done',
            'payment'=>'paid','method'=>'offline','delivery'=>'pickup','address'=>'','subtotal'=>$amount,'discount'=>0,
            'bonus'=>0,'freight'=>0,'total'=>$amount,'created'=>$when,'updated'=>$when+300,'coupon'=>$code]);
        q('UPDATE cm_history SET created=? WHERE sale=? AND state=?',[$when+300,$id,'done']);
        q_ins('cm_line',['sale'=>$id,'product'=>1,'sku'=>$sku,'title'=>'Test','qty'=>1,'price'=>$amount]);
        return $id;
    };
    $refund=static function($id,$sum){
        $ref=cm_id();
        q_ins('cm_refund',['sale'=>$id,'amount'=>$sum,'bonus'=>0,'ref'=>$ref,'ref_key'=>$ref,'actor'=>'QA','created'=>time()]);
    };
    $view=static fn($v)=>cm_marketing_preview($v+['subject'=>'CRM','body'=>'Предложение магазина'],'CRM');
    $launch=static function($v)use($view){
        $check=$view($v);
        cm_marketing_action(['task'=>'mkt_confirm','batch'=>$check['batch'],'confirm'=>'1'],'CRM');
        return q_val('SELECT id FROM cm_mkt_campaign WHERE batch=?',[$check['batch']]);
    };
    q('UPDATE cm_customer SET consent=0');
    $before=cm_crm_summary();
    $a=$make('repeat-crm',true);$b=$make('single-crm',false);$c=$make('return-crm',true);
    check($event($a)['source']==='register'&&!$event($b));
    $_SESSION+=['client'=>$b,'generation'=>1];
    reject(fn()=>cm_marketing_consent($a,false));
    cm_marketing_consent($b,true);$profile=$event($b);
    check($profile['source']==='profile'&&$profile['active']===1);
    cm_marketing_consent($b,true);
    check($event($b)['id']===$profile['id']);
    $now=time();$day=86400;
    $order($a,18000,$now-110*$day,'SKU-1');
    $second=$order($a,12000,$now-100*$day,'SKU-1');$refund($second,3000);
    $order($b,7000,$now-90*$day,'SKU-2');
    $order($b,55500,$now-80*$day,'EXTERNAL','','ozon');
    $refunded=$order($c,20000,$now-20*$day,'RETURN');$refund($refunded,20000);
    $after=cm_crm_summary();
    check($after['customers']===$before['customers']+2&&$after['repeat']===$before['repeat']+1);
    check($after['turnover']===$before['turnover']+34000&&$after['repeat_sales']===$before['repeat_sales']+27000);
    check($after['cutoff']>0&&cm_crm_target('top')['purchases_from']===2);
    check($view(cm_crm_target('first'))['rows'][0]['id']===$b);
    check($view(cm_crm_target('return'))['count']===1);
    check($view(['purchases_to'=>0])['rows'][0]['id']===$c);
    check($view(['bought_sku'=>'sku-1'])['count']===1);
    check($view(['bought_sku'=>'EXTERNAL'])['count']===0&&$view(['bought_sku'=>'RETURN'])['count']===0);
    reject(fn()=>$view(['history'=>'no','purchases_from'=>2]));
    reject(fn()=>$view(['purchases_to'=>1,'purchases_from'=>2]));
    reject(fn()=>$view(['quiet_days'=>366]));
    reject(fn()=>$view(['previous'=>2147483000]));
    $target=['purchases_from'=>2,'turnover_from'=>'270','bought_sku'=>'SKU-1'];
    check($view($target)['rows'][0]['purchases']===2);
    cm_coupon('CRM30','10',date('Y-m-d',$now+90*$day),100);
    $first=$launch($target+['code'=>'CRM30']);
    check(cm_marketing_send($first,$a)&&count($mail)===1);
    check(preg_match('~/account/unsubscribe#([a-f0-9]{64})~',$mail[0]['body'],$token)===1);
    check($view(['previous'=>$first])['count']===1&&$view(['quiet_days'=>7])['count']===2);
    q('UPDATE cm_mkt_member SET updated=? WHERE campaign=?',[$now-75*$day,$first]);
    $later=$launch(['previous'=>$first]);check(cm_marketing_send($later,$a));
    q('UPDATE cm_mkt_member SET updated=? WHERE campaign=?',[$now-70*$day,$later]);
    $response=$order($a,21000,$now-68*$day,'SKU-3','CRM30');$refund($response,1000);
    $order($a,9600,$now-67*$day,'SKU-4');
    $order($a,12000,$now-5*$day,'TOO-LATE','CRM30');
    $void=$order($a,8100,$now-56*$day,'VOID');$refund($void,8100);
    $x=cm_crm_response($first);$y=cm_crm_response($later);
    check($x['buyers']===1&&$x['sent']===1&&$x['orders']===1&&$x['turnover']===20000);
    check($x['repeat_buyers']===1&&$x['coupon_orders']===1&&$x['coupon_revenue']===20000);
    check($y['turnover']===9600&&$y['orders']===1&&$y['coupon_orders']===0);
    $history=$render(['marketing'=>'history','run'=>$first]);
    check(str_contains($history,'Отклик за 30 дней'));
    check(str_contains($history,'Артикул SKU-1')&&str_contains($history,'Покупок от 2'));
    check(str_contains(cm_crm_segment_text(['purchases_to'=>0]),'Покупок до 0'));
    check(str_contains($render(['marketing'=>'compose','group'=>'top']),'purchases_from'));
    check(str_contains($render([]),'Повторные покупки'));
    $limited=$launch($target+['quiet_days'=>7,'bonus'=>'22']);
    $other=$launch($target);check(cm_marketing_send($other,$a));
    $points=cm_balance($a)['points'];
    check(!cm_marketing_send($limited,$a)&&cm_balance($a)['points']===$points&&count($mail)===3);
    $single=$launch(['purchases_from'=>1,'purchases_to'=>1]);
    $order($b,6700,$now-2*$day,'SKU-4');
    check(!cm_marketing_send($single,$b)&&count($mail)===3);
    check(cm_marketing_leave($token[1])&&!cm_marketing_leave($token[1]));
    check($event($a)['source']==='letter'&&$event($a)['campaign']===$first);
    check(cm_crm_response($first)['left']===1&&cm_crm_response($later)['left']===0);
    check(str_contains($render(['id'=>$a]),'Ссылка в письме'));
    q_upd('cm_customer',['email'=>'single-changed@example.invalid'],$b);
    check($event($b)['active']===0&&$event($b)['source']==='address');
    reject(fn()=>cm_marketing_consent($b,true));
    check(!q_val('SELECT consent OR verified FROM cm_customer WHERE id=?',[$b]));
    check($view($target)['count']===0&&count($mail)===3);
}finally{
    db()->rollBack();$GLOBALS['CFG']['commerce']=$saved;$GLOBALS['avtom_admin_user']=$user;
    $_GET=$get;$_POST=$post;$_SESSION=$session;
}
