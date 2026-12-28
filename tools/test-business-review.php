<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
$staff=$GLOBALS['avtom_admin_user']??null;
db()->beginTransaction();
try{
    $buyer=cm_register('Проверка скидки','business-review@example.invalid','review-test-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    cm_entry($buyer,null,'Проверка',0,2000,'business-review-gift');
    [$first,$last]=array_column(q_all("SELECT id FROM products WHERE published=1
        AND id NOT IN (SELECT product FROM cm_sale_stock WHERE package_version>0)
        ORDER BY id DESC LIMIT 2"),'id');
    cm_stock($first,7,0,2222,'QA');
    cm_stock($last,7,0,3333,'QA');
    $v=['items'=>[['id'=>$first,'qty'=>2],['id'=>$last,'qty'=>1]],'bonus'=>'11.32'];
    $quote=cm_quote($buyer,$v);
    $sale=cm_checkout($buyer,$v,cm_id(),hash('sha256',cm_json($quote)));
    $form=['task'=>'discount','id'=>$sale,'discount'=>'2,33','seen_total'=>(string)$quote['total'],'seen_discount'=>'0'];
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action($form,'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    reject(fn()=>cm_admin_action(['task'=>'discount','id'=>$sale,'discount'=>'2.33'],'QA'));
    reject(fn()=>cm_admin_action(['seen_discount'=>[]]+$form,'QA'));
    check(cm_order($sale)['total']===$quote['total']);
    cm_admin_action($form,'QA');
    reject(fn()=>cm_admin_action($form,'QA'));
    reject(fn()=>cm_admin_action(['discount'=>'1.00']+$form,'QA'));
    $o=cm_order($sale);
    check($o['total']===$quote['total']-233&&$o['discount']===233);
    $fresh=['seen_discount'=>$o['discount'],'seen_total'=>$o['total'],'discount'=>1]+$form;
    cm_admin_action($fresh,'QA');
    $o=cm_order($sale);
    check($o['total']===$quote['total']-333&&$o['discount']===333);
    cm_paid($sale,$o['total'],'QA');
    reject(fn()=>cm_admin_action(['seen_discount'=>333,'seen_total'=>$o['total']]+$form,'QA'));
    cm_state($sale,'packing','QA');
    q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);
    foreach(['packed','ready','done'] as $state)cm_state($sale,$state,'QA');
    $lines=q_all('SELECT * FROM cm_line WHERE sale=? ORDER BY id',[$sale]);
    $receipts=cm_billing_rows($o,$lines);
    $paidByLine=array_fill_keys(array_column($lines,'id'),0);
    foreach($receipts as $r)$paidByLine[$r['line']]+=$r['price']*$r['qty'];
    check(array_column(cm_fin_parts(cm_fin_sale($sale)),'rev','id')===$paidByLine);
    foreach(array_reverse($lines) as $l){
        $claim=cm_return($buyer,$l['id'],$l['qty'],'Не подошло');
        foreach(['approved','received'] as $state)cm_return_update($claim,$state,'QA');
        cm_inspect_return($claim,$l['qty'],'','QA');
        $parts=cm_fin_parts(cm_fin_sale($sale));
        check(array_column($parts,'rev','id')[$l['id']]===0);
        check(array_column($parts,'refund','id')[$l['id']]===$paidByLine[$l['id']]);
        cm_settle_return($claim,$paidByLine[$l['id']],'review-'.$claim,'QA');
    }
    check(cm_order($sale)['payment']==='refunded'&&cm_balance($buyer)===['money'=>0,'points'=>2000]);
}finally{
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$staff;
}

// Check odd kopecks and a delivery refund attributed to the last claim in either return order.
$fees=array_fill_keys(array_keys(CM_REAL),0);
foreach(range(1,150) as $i){
    $lines=[];
    foreach([3,2] as $j=>$qty)$lines[]=['id'=>$j+1,'price'=>27*$i+11*$j,'qty'=>$qty,'sku'=>'PART-'.$j,
        'title'=>'Деталь','product'=>$j+1,'refund'=>0,'returned_qty'=>0,'restock'=>0];
    $subtotal=$i*135+22;
    $discount=$i%17;
    $bonus=$i%7===0?$subtotal-$discount:$i%31;
    $freight=$i%3===0?0:333;
    $total=$subtotal-$discount-$bonus+$freight;
    $sale=compact('lines','subtotal','discount','bonus','freight','total')+['market'=>'site','state'=>'done',
        'revenue'=>$total,'profit'=>$total,'basis'=>'actual','actual'=>$fees];
    $paid=[0,0];
    foreach(cm_billing_rows($sale,$lines) as $r)if(!$r['service'])$paid[$r['line']-1]+=$r['price']*$r['qty'];
    $parts=cm_fin_parts($sale);
    check(array_column($parts,'eligible')===$paid&&array_sum(array_column($parts,'rev'))===$total);
    foreach([0,1] as $first){
        $o=$sale;
        foreach([$first,1-$first] as $idx=>$j){
            $amount=$paid[$j]+($idx?$freight:0);
            $o['revenue']-=$amount;$o['profit']-=$amount;
            $o['lines'][$j]['refund']=$amount;
            $o['lines'][$j]['returned_qty']=$o['lines'][$j]['qty'];
            $parts=cm_fin_parts($o);
            check($parts[$j]['rev']===0&&$parts[$j]['eligible']===0&&$parts[$j]['profit']===0);
            check(array_sum(array_column($parts,'rev'))===$o['revenue']&&array_sum(array_column($parts,'profit'))===$o['profit']);
        }
    }
}

// A stale queued sale belongs to the former seller, even if the replacement seller
// uses the same warehouse number and the same offer ID.
$oldCfg=$GLOBALS['CFG']['commerce'];$settings=$GLOBALS['avtom_settings_cache']??[];
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['test'=>true,'network'=>false,'channels'=>['wb.0'=>['warehouse'=>13579,'order'=>true,'since'=>time()-5000]]];
    q("DELETE FROM cm_sync WHERE name='wb.0.order'");
    setting_save('mp_api',['wb_token'=>'buyer-review-first']);
    $scope=cm_stock_stream_scope('wb.0');
    check($scope!=='');
    $sp=cm_supplier(['name'=>'Тест резерва','delay'=>0,'tiers'=>'0=0']);
    $make=static function($remote)use($sp){
        $p=cm_product_draft(cm_offer($sp,['sku'=>'QA-SCOPE-'.$remote,'brand'=>'Тест','qty'=>11,'cost'=>77,'days'=>1,'title'=>'Деталь '.$remote]));
        cm_link($p,'wb',0,$remote,'13579',false);
        return $p;
    };
    $p=$make('753101');$missing=$make('753102');
    cm_stock($p,8,0,9500,'QA');
    $stock=fn()=>q_val('SELECT qty FROM cm_stock WHERE product=?',[$p]);
    $e=['id'=>'review-row','version'=>time(),'created'=>time(),'state'=>'new','items'=>[
        ['remote'=>'753101','warehouse'=>13579,'qty'=>3,'price'=>9500],
        ['remote'=>'753102','warehouse'=>13579,'qty'=>1,'price'=>8000]]];
    $other=['id'=>'review-other','items'=>[$e['items'][0]]]+$e;
    $order=fn()=>q_val("SELECT id FROM cm_order WHERE market='wb' AND shop=0 AND remote='review-row'");
    $payload=fn()=>json_decode(q_val("SELECT payload FROM cm_job WHERE uniq='order:wb:0:review-row' AND state='review'"),true);
    cm_order_import_batch('wb',0,$scope,[$e,$other]);
    check(!$order()&&$stock()===5);
    $held=$payload();
    check($held['scope']===$scope&&!str_contains(cm_json($held),'buyer-review-first'));
    $newer=['version'=>$e['version']+1]+$e;
    cm_order_import_batch('wb',0,$scope,[$newer,$e]);
    check($payload()['event']['version']===$newer['version']&&$stock()===5);
    cm_stock($missing,9,0,8000,'QA');
    check(!cm_replay_order($held)&&!$order()&&$stock()===5);
    $held=$payload();
    $legacy=$held;unset($legacy['scope']);
    reject(fn()=>cm_replay_order($legacy));
    setting_save('mp_api',['wb_token'=>'buyer-review-second']);
    reject(fn()=>cm_order_import_batch('wb',0,$scope,[$newer]));
    reject(fn()=>cm_replay_order($held));
    check(!$order()&&$stock()===5);
    setting_save('mp_api',['wb_token'=>'buyer-review-first']);
    check(cm_replay_order($held)&&$order()&&$stock()===2);
    cm_order_import_batch('wb',0,$scope,[$newer,$other]);
    check($stock()===2&&q_val("SELECT state FROM cm_job WHERE uniq='order:wb:0:review-row'")==='done');
    check(q_val("SELECT qty FROM cm_stock WHERE product=?",[$missing])===8);
    $cfg['http']=function($verb,$url){
        if(str_contains($url,'/orders?'))return ['orders'=>[
            ['id'=>91561,'chrtId'=>753101,'warehouseId'=>13579,'price'=>9500,'createdAt'=>gmdate('c')]],'next'=>0];
        if(str_contains($url,'/orders/status')){
            setting_save('mp_api',['wb_token'=>'buyer-review-second']);
            return ['orders'=>[['id'=>91561,'wbStatus'=>'waiting']]];
        }
        throw new Exception('Unexpected channel request');
    };
    reject(fn()=>cm_pull('wb',0,'order'));
    check($stock()===2&&!q_val("SELECT 1 FROM cm_sync WHERE name='wb.0.order'"));
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$oldCfg;
    $GLOBALS['avtom_settings_cache']=$settings;
    cm_conn_read(true);
}
