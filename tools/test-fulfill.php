<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$staff=$GLOBALS['avtom_admin_user']??null;
$GLOBALS['avtom_admin_user']=['role'=>'manager'];
$buyer=cm_register('Тестовый клиент','fulfill@example.invalid','test-fixture-password',false);
q_upd('cm_customer',['verified'=>1],$buyer);
cm_entry($buyer,null,'Тест',0,1000,'fulfill-gift');
[$one,$two]=array_column(q_all('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 2'),'id');
cm_stock($one,7,0,899,'QA');
cm_stock($two,6,0,312,'QA');
$data=['items'=>[['id'=>$one,'qty'=>3],['id'=>$two,'qty'=>2]],'recipient'=>'Покупатель','phone'=>'8 (900) 000-00-01','bonus'=>'4.53'];
reject(fn()=>cm_quote($buyer,['phone'=>'12']+$data));
reject(fn()=>cm_quote($buyer,['recipient'=>'123']+$data));
reject(fn()=>cm_address('x'));
$quote=cm_quote($buyer,$data);
check($quote['phone']==='+79000000001'&&$quote['recipient']==='Покупатель');
$digest=hash('sha256',cm_json($quote));$nonce=cm_id();
reject(fn()=>cm_checkout($buyer,['phone'=>'+79000000002']+$data,$nonce,$digest));
$sale=cm_checkout($buyer,$data,$nonce,$digest);
q_upd('cm_customer',['phone'=>'+79000000003'],$buyer);
check(cm_order($sale)['phone']==='+79000000001');
cm_discount($sale,98,'QA');
$total=cm_order($sale)['total'];
cm_paid($sale,$total,'qa');
cm_state($sale,'packing','QA');q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);
foreach(['packed','ready','done'] as $status)cm_state($sale,$status,'QA');
check(q_val('SELECT COUNT(*) FROM cm_history WHERE sale=?',[$sale])===7);
$lines=array_column(q_all('SELECT id,product FROM cm_line WHERE sale=?',[$sale]),'id','product');
$claims=[];
foreach([[$one,1],[$two,2],[$one,2]] as [$product,$qty]){
    $r=cm_return($buyer,$lines[$product],$qty,'Тест');
    $claims[]=$r;
    reject(fn()=>cm_inspect_return($r,1,'','QA'));
    foreach(['approved','received'] as $status)cm_return_update($r,$status,'QA');
    reject(fn()=>cm_admin_action(['task'=>'return','id'=>$r,'state'=>'closed'],'QA'));
}
[$a,$b,$c]=$claims;
reject(fn()=>cm_inspect_return($a,2,'','QA'));
reject(fn()=>cm_inspect_return($a,0,'','QA'));
reject(fn()=>cm_fulfill_action(['task'=>'fulfill_inspect','id'=>$a,'restock'=>1],'QA'));
cm_inspect_return($a,1,'','QA');
reject(fn()=>cm_inspect_return($a,1,'','QA'));
reject(fn()=>cm_return_update($a,'closed','QA'));
$amount=fn($id)=>q_val('SELECT amount FROM cm_return WHERE id=?',[$id]);
check(cm_balance($buyer)['money']===$amount($a));
check(q_val('SELECT qty FROM cm_stock WHERE product=?',[$one])===5);
$pay=['task'=>'fulfill_settle','id'=>$a,'amount'=>cm_decimal($amount($a)),'ref'=>'qa-partial','checked'=>1];
reject(fn()=>cm_admin_action($pay,'QA'));
$GLOBALS['avtom_admin_user']=['role'=>'owner'];
reject(fn()=>cm_settle_return($a,$amount($a)+1,'qa-partial','QA'));
cm_admin_action($pay,'QA');cm_admin_action($pay,'QA');
check(cm_balance($buyer)['money']===0&&cm_order($sale)['payment']==='paid');
cm_inspect_return($c,0,'Брак','QA');
cm_inspect_return($b,1,'Одна повреждена','QA');
check($amount($a)+$amount($b)+$amount($c)===$total);
check(cm_balance($buyer)['points']===1000&&cm_balance($buyer)['money']===$total-$amount($a));
reject(fn()=>cm_settle_return($b,$amount($b),'  QA-partial ','QA'));
cm_settle_return($b,$amount($b),'qa-doc-2','QA');
cm_settle_return($c,$amount($c),'qa-doc-3','QA');
check(q_val('SELECT SUM(amount) FROM cm_refund WHERE sale=?',[$sale])===$total);
check(cm_balance($buyer)['money']===0&&cm_order($sale)['payment']==='refunded');
check(q_val('SELECT qty FROM cm_stock WHERE product=?',[$two])===5);
cm_fulfill_action(['task'=>'fulfill_note','id'=>$sale,'body'=>'<private>'],'QA');
ob_start();cm_customer_order(cm_order($sale));$html=ob_get_clean();
check(!str_contains($html,'private')&&str_contains($html,'qa-doc-3'));
$cancel=cm_checkout($buyer,$data,cm_id(),$digest);
cm_paid($cancel,$quote['total'],'qa');
cm_state($cancel,'cancelled','QA');
reject(fn()=>cm_cancel_refund($cancel,'QA-PARTIAL','QA'));
check(cm_balance($buyer)['money']===$quote['total']);
cm_cancel_refund($cancel,'QA-VOID','QA');cm_cancel_refund($cancel,'qa-void','QA');
check(cm_balance($buyer)['money']===0&&cm_balance($buyer)['points']===1000);
check(cm_order($cancel)['payment']==='refunded');
// Fully bonus-funded purchase. No money is posted, points still return once.
$free=['items'=>[['id'=>$one,'qty'=>1]],'bonus'=>'8.99']+$data;
$gift=cm_checkout($buyer,$free,cm_id(),hash('sha256',cm_json(cm_quote($buyer,$free))));
check(cm_order($gift)['total']===0&&cm_balance($buyer)['points']===101);
q_upd('cm_order',['state'=>'done'],$gift);
$claim=cm_return($buyer,q_val('SELECT id FROM cm_line WHERE sale=?',[$gift]),1,'Возврат');
foreach(['approved','received'] as $status)cm_return_update($claim,$status,'QA');
cm_inspect_return($claim,1,'','QA');
cm_settle_return($claim,0,'Gift-act','QA');
check(cm_balance($buyer)['money']===0&&cm_balance($buyer)['points']===1000);
check(cm_order($gift)['payment']==='refunded');
$GLOBALS['avtom_admin_user']=$staff;

// Unknown articles only reach a configured adapter through a queued, throttled lookup.
$prior=$GLOBALS['CFG']['commerce'];
db()->beginTransaction();
try{
    $calls=0;
    $GLOBALS['CFG']['commerce']=[
        'network'=>false,'suppliers'=>['local-test'=>['url'=>'https://supplier.example.invalid','token'=>'fixture']],
        'http'=>function($method,$url,$headers,$body)use(&$calls){
            ++$calls;
            check($body['action']==='offer'&&$body['data']===['sku'=>'X/20-4','brand'=>'БРЕНД']);
            return ['ok'=>true,'result'=>$body['data']+['title'=>'Запчасть','cost'=>'55.50','qty'=>4,'days'=>3,'currency'=>'RUB']];
        }
    ]+$prior;
    $s=cm_supplier(['name'=>'Supplier lookup fixture','connector'=>'local-test','delay'=>1,'visible'=>1,'tiers'=>'0=100']);
    $hidden=cm_supplier(['name'=>'Hidden fixture','connector'=>'local-test','delay'=>2,'visible'=>0,'tiers'=>'0=200']);
    reject(fn()=>cm_lookup_request('X/20-4','Бренд'));
    $GLOBALS['CFG']['commerce']['network']=true;
    check(cm_lookup_sources()===[$s=>'local-test']);
    reject(fn()=>cm_lookup_request('X/20-4',''));
    reject(fn()=>cm_lookup_request('https://example.invalid','Бренд'));
    q("UPDATE cm_job SET next=? WHERE state IN ('pending','retry')",[time()+3600]);
    check(cm_lookup_request('X/20-4','Бренд')===1);
    check(cm_lookup_request('x/20-4','БРЕНД')===0&&$calls===0);
    check(cm_lookup_status(cm_lookup_sources(),'X/20-4','БРЕНД')==='pending');
    check(cm_work(1)===1&&$calls===1);
    $fresh=cm_public_offers('X/20-4');
    check(count($fresh)===1&&$fresh[0]['retail']===11100&&$fresh[0]['eta']===4&&!isset($fresh[0]['cost']));
    check(cm_lookup_status(cm_lookup_sources(),'X/20-4','БРЕНД')==='finished');
    q("UPDATE cm_job SET updated=0 WHERE kind='lookup'");
    check(cm_lookup_request('X/20-4','Бренд')===0);
    check(cm_lookup_request('unavailable','Бренд')===1);
    q_upd('cm_supplier',['visible'=>0],$s);
    check(cm_work(1)===1&&$calls===1);
    check(q_val("SELECT COUNT(*) FROM cm_job WHERE kind='lookup' AND state='skipped'")===1);
    q_upd('cm_supplier',['visible'=>1],$s);
    for($i=0;$i<4;$i++)check(cm_lookup_request('unavailable','Бренд')===0);
    reject(fn()=>cm_lookup_request('another-article','Бренд'));
    q("DELETE FROM rate WHERE k LIKE 'cm-lookup:%'");
    for($i=0;$i<60;$i++)cm_queue('lookup','fixture:'.$i,[]);
    reject(fn()=>cm_lookup_request('another-article','Бренд'));
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$prior;
}
