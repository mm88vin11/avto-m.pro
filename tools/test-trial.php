<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/trial.php';
require_once APP_DIR.'/commerce/admin_actions.php';
$staff=$GLOBALS['avtom_admin_user']??null;$cfg=$GLOBALS['CFG']['commerce'];$session=$_SESSION??[];
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['id'=>1,'name'=>'QA','role'=>'owner'];
    $GLOBALS['CFG']['commerce']=['network'=>false,'test'=>true,'channels'=>['wb.0'=>['stock'=>true,'warehouse'=>150,'order'=>true,'since'=>time()-3600]]];
    $sp=cm_supplier(['name'=>'Поставка для проверки','tiers'=>'0=30','delay'=>0]);
    $customer=q_ins('cm_customer',['email'=>'trial@test.invalid','name'=>'Пробная продажа','password'=>'-','created'=>time(),'verified'=>1]);
    $make=static function($sku,$qty=0,$buffer=0)use($sp){
        $id=cm_product_draft(cm_offer($sp,['sku'=>$sku,'brand'=>'ПРОВЕРКА','cost'=>'101.50','qty'=>30,'days'=>1,'title'=>'Позиция '.$sku]));
        q_upd('products',['published'=>1],$id);
        cm_stock($id,$qty,$buffer,12001,'QA');
        return $id;
    };
    $before=static fn($id)=>q_val('SELECT max(0,qty-buffer) FROM cm_sale_stock WHERE product=?',[$id]);
    $a=$make('00-ША/7',22,2);$b=$make('Т-300',40,1);$kit=$make('TRIAL-AB');$other=$make('TRIAL-A');$outside=$make('TRIAL-OUT',2);
    foreach([$kit=>[$a=>2,$b=>1],$other=>[$a=>3]] as $id=>$parts){
        $v=['id'=>$id,'task'=>'package_preview','mode'=>'assemble','revision'=>q_val('SELECT revision FROM cm_stock WHERE product=?',[$id])];
        foreach($parts as $pid=>$units)$v['parts'][]=['sku'=>cm_item($pid)['sku'],'units'=>$units];
        $plan=cm_admin_action($v,'QA');
        cm_admin_action(['task'=>'package_apply','token'=>$plan['token'],'confirm'=>'1'],'QA');
    }
    cm_link($a,'wb',0,'99118993','150',true);
    cm_link($kit,'wb',0,'99118994','150',false);
    cm_link($outside,'wb',0,'99118995','150',true);
    $GLOBALS['avtom_admin_user']['role']='manager';
    reject(fn()=>cm_trial_snapshot([['sku'=>'00-ША/7','quantity'=>1]]));
    $GLOBALS['avtom_admin_user']['role']='owner';
    foreach([['quantity'=>99],['article'=>[]],['article'=>['A','B']],['quantity'=>['-1'],'article'=>['A']],
            ['article'=>array_fill(0,21,'A'),'quantity'=>array_fill(0,21,1)],['article'=>[['x']]],['quantity'=>[2=>8]]] as $bad)reject(fn()=>cm_trial_input($bad));
    $run=static fn($names,$qty)=>cm_trial_snapshot(cm_trial_input(['article'=>$names,'quantity'=>$qty]));
    $changes=q_val('SELECT total_changes()');
    reject(fn()=>$run(['00-ША/8'],[1]));
    reject(fn()=>$run([''],[1]));
    reject(fn()=>$run(['00-ША/7','00-ША/7'],[99,1]));
    $one=$run(['00-ША/7'],[1]);
    check(!$one['net']&&!$one['issues']&&$one['changes'][$a]['before']===20&&$one['changes'][$a]['after']===19);
    check($one['changes'][$kit]['before']===10&&$one['changes'][$kit]['after']===9);
    check(!isset($one['changes'][$outside])&&!str_contains(cm_json($one),'TRIAL-OUT'));
    check(count($one['destinations'])===2&&isset(array_flip(array_column($one['destinations'],'state'))['off']));
    $mixed=$run(['00-ША/7','TRIAL-AB','00-ША/7'],[1,3,2]);
    check($mixed['sum']===72006&&count($mixed['lines'])===2&&count($mixed['changes'])===4);
    check($mixed['changes'][$a]['use']===9&&$mixed['changes'][$b]['after']===36&&$mixed['changes'][$kit]['after']===5&&$mixed['changes'][$other]['after']===3);
    $short=$run(['00-ША/7','TRIAL-AB'],[5,8]);
    check(!$short['stockOK']&&$short['changes'][$a]['missing']===1&&count($short['issues'])===1);
    foreach($short['changes'] as $r)check($r['after']===null);
    check($changes===q_val('SELECT total_changes()'),'trial must be read-only');
    $quote=static fn($cart)=>cm_quote($customer,['items'=>$cart]);
    reject(fn()=>$quote([['id'=>$a,'qty'=>5],['id'=>$kit,'qty'=>8]]));
    foreach([[1,0],[3,3],[2,4],[0,10],[12,2],[20,0]] as [$singles,$sets]){
        $items=[];$names=[];$quantities=[];
        foreach([$a=>$singles,$kit=>$sets] as $id=>$qty)if($qty){
            $items[]=compact('id','qty');$names[]=cm_item($id)['sku'];$quantities[]=$qty;
        }
        $beforeWrite=q_val('SELECT total_changes()');
        $forecast=$run($names,$quantities);
        check($beforeWrite===q_val('SELECT total_changes()'));
        $nonce=cm_id();$estimate=$quote($items);
        check($estimate['subtotal']===$forecast['sum']);
        $pay=static fn()=>cm_checkout($customer,['items'=>$items],$nonce,hash('sha256',cm_json($estimate)));
        $sale=$pay();
        check($sale===$pay());
        foreach($forecast['changes'] as $p=>$r)check($before($p)===$r['after'],'sale disagrees with forecast');
        cm_state($sale,'cancelled','QA');
        foreach($forecast['changes'] as $p=>$r)check($before($p)===$r['before'],'cancellation disagrees with forecast');
    }
    q_upd('products',['published'=>0],$outside);
    check(str_contains($run(['TRIAL-OUT'],[1])['issues'][0][0],'скрыт'));
}finally{
    db()->rollBack();$GLOBALS['CFG']['commerce']=$cfg;$GLOBALS['avtom_admin_user']=$staff;$_SESSION=$session;
    unset($GLOBALS['cm_conn_cache']);shop_sale_reset();
}
