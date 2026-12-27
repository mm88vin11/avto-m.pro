<?php
if(!defined('AVTOM')||PHP_SAPI!=='cli'||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
$previous=$GLOBALS['avtom_admin_user']??null;
try {
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    $act=fn($in)=>cm_warehouse_action($in,'Тест склада');
    $apply=fn($plan)=>$act(['task'=>'wh_apply','token'=>$plan['token']]);
    reject(fn()=>$act(['task'=>'wh_stock','qty'=>1,'all'=>1]));
    $GLOBALS['avtom_admin_user']=['role'=>'owner','id'=>122,'name'=>'Test'];
    reject(fn()=>$act(['task'=>'wh_stock','qty'=>1]));
    reject(fn()=>$act(['task'=>'wh_offers_csv']));
    reject(fn()=>$act(['task'=>'wh_stock','mode'=>'enable','channels'=>['invalid'],'all'=>1]));
    $supplier=cm_supplier(['name'=>'Тест склада','tiers'=>'0=20','delay'=>2]);
    $other=cm_supplier(['name'=>'Тест склада 2','tiers'=>'0=30','delay'=>1]);
    $sku='TST-WH/010';$brand='Фабрика';
    $offer=['sku'=>$sku,'brand'=>$brand,'title'=>'Товар','cost'=>'5,73','qty'=>100,'days'=>1,'description'=>'описание'];
    $first=cm_offer($supplier,$offer);
    $a=cm_product_draft($first);
    $second=cm_offer($supplier,['sku'=>'TST-WH/020']+$offer);
    $b=cm_product_draft($second);
    cm_stock($a,3,1,34000,'QA');
    cm_link($a,'wb',0,'55511',(string)(cm_cfg('channels',[])['wb.0']['warehouse']??100),false);
    cm_link($a,'ozon',0,'wh-a',(string)(cm_cfg('channels',[])['ozon.0']['warehouse']??200),true);
    $base=['task'=>'wh_stock','all'=>1,'q'=>'tst-wh/','qty'=>4,'buffer'=>2];
    $before=$act($base);
    check($before['wh_plan']['changed']===2);
    cm_stock($a,1,1,34000,'QA');
    reject(fn()=>$apply($before));
    check(!q_val('SELECT revision FROM cm_stock WHERE product=?',[$b]));
    $change=$act($base+['mode'=>'only','channels'=>['wb.0']]);
    check($change['wh_plan']['changed']===1&&$change['wh_plan']['tasks']===1);
    reject(fn()=>cm_warehouse_action(['task'=>'wh_apply','token'=>$change['token']],'другой'));
    $apply($change);
    reject(fn()=>$apply($change));
    check(q_val('SELECT market FROM cm_link WHERE product=? AND enabled=1',[$a])==='wb');
    check(!q_val('SELECT count(*) FROM cm_link WHERE product=?',[$b]));
    $stock=fn($id)=>q_one('SELECT * FROM cm_stock WHERE product=?',[$id]);
    check($stock($a)['qty']===4&&$stock($a)['price']===34000&&$stock($a)['buffer']===2);
    $rev=$stock($a)['revision'];
    reject(fn()=>$act(['task'=>'wh_stock','pick'=>[$a=>$rev-1],'qty'=>1]));
    $batch=['kind'=>'stock','tab'=>'stock','csv'=>"sku;revision;qty;buffer\n$sku;$rev;3;1\nTST-WH/020;0;;0"];
    $stalePrice=cm_wh_prepare($batch,'Тест склада');
    q('UPDATE cm_stock SET price=33000 WHERE product=?',[$a]);
    reject(fn()=>$apply($stalePrice));
    check($stock($a)['price']===33000&&$stock($a)['qty']===4);
    q('UPDATE cm_stock SET price=34000 WHERE product=?',[$a]);
    $apply(cm_wh_prepare($batch,'Тест склада'));
    check($stock($a)['qty']===3&&$stock($a)['price']===34000&&!$stock($b));
    reject(fn()=>cm_wh_plan($batch));
    $csv="\xEF\xBB\xBFsku;brand;title;cost;qty;days\n$sku;$brand;Товар;11,29;15;2\n$sku;Другой;Товар;1;40;2";
    $vendor=['tab'=>'suppliers','kind'=>'offers','supplier'=>$supplier];
    reject(fn()=>cm_wh_plan($vendor+['csv'=>$csv."\n$sku;фабрика;Ошибка;42;3;2"]));
    reject(fn()=>cm_wh_plan($vendor+['csv'=>$csv."\nX;B;Y;0;3;2"]));
    $review=cm_wh_prepare($vendor+['csv'=>$csv],'Тест склада');
    cm_offer($supplier,['cost'=>'5,00']+$offer);
    reject(fn()=>$apply($review));
    $apply(cm_wh_prepare($vendor+['csv'=>$csv],'Тест склада'));
    check(q_val('SELECT cost FROM cm_offer WHERE id=?',[$first])===1129);
    check(q_val('SELECT description FROM cm_offer WHERE id=?',[$first])==='описание');
    foreach(['=7+1','+1','@row','-TEST',"'abc"] as $s)check(cm_wh_decode(cm_wh_escape($s))===$s&&str_starts_with(cm_wh_escape($s),"'"));
    $stale=cm_offer($other,['cost'=>1]+$offer);
    q('UPDATE cm_offer SET updated=0 WHERE id=?',[$stale]);
    $replenish=['task'=>'wh_replenish','source'=>'stock','target'=>5,'q'=>'TST-WH/','all'=>1];
    $buy=$act($replenish);
    check($buy['wh_plan']['units']===8&&$buy['wh_plan']['total']===3*1129+5*573&&count($buy['wh_plan']['suppliers'])===1);
    $purchaseFromOffers=$act(['source'=>'suppliers','supplier'=>$supplier]+$replenish);
    check($purchaseFromOffers['wh_plan']['total']===$buy['wh_plan']['total']);
    $apply($purchaseFromOffers);
    check(!$act($replenish)['wh_plan']['changed']);
    $id=q_val('SELECT id FROM cm_purchase WHERE supplier=?',[$supplier]);
    $line=q_val('SELECT id FROM cm_purchase_line WHERE purchase=? AND product=?',[$id,$a]);
    reject(fn()=>$act(['id'=>$id,'task'=>'wh_receive','rev'=>1,'receive_all'=>1]));
    q('UPDATE cm_offer SET updated=0 WHERE id=?',[$first]);
    reject(fn()=>$act(['id'=>$id,'task'=>'wh_order','rev'=>1]));
    q('UPDATE cm_offer SET updated=? WHERE id=?',[time(),$first]);
    $act(['id'=>$id,'task'=>'wh_order','rev'=>1,'reference'=>'Заказ 12']);
    $partial=['id'=>$id,'task'=>'wh_receive','rev'=>2,'receive'=>[$line=>1]];
    reject(fn()=>$act(['receive'=>[$line=>4]]+$partial));
    $act($partial);reject(fn()=>$act($partial));
    check($stock($a)['qty']===4&&$stock($b)===null);
    $full=['id'=>$id,'task'=>'wh_receive','rev'=>3,'receive_all'=>1];
    q_upd('products',['sku'=>'TST-REPLACED'],$b);
    reject(fn()=>$act($full));
    check($stock($a)['qty']===4&&$stock($b)===null);
    q_upd('products',['sku'=>'TST-WH/020'],$b);
    $act($full);reject(fn()=>$act($full));
    check($stock($a)['qty']===6&&$stock($b)['qty']===5&&$stock($a)['price']===34000&&$stock($a)['buffer']===1);
    check(q_val('SELECT state FROM cm_purchase WHERE id=?',[$id])==='received');
    check(!$act($replenish)['wh_plan']['changed']);
    $apply($act(['target'=>7]+$replenish));
    $cancel=['task'=>'wh_cancel','id'=>q_val('SELECT max(id) FROM cm_purchase'),'rev'=>1];
    $act($cancel);
    reject(fn()=>$act($cancel));
    check($act(['target'=>7]+$replenish)['wh_plan']['units']===4);
    [$sql,$args,$order]=cm_wh_sql('stock',cm_wh_filters('stock',['q'=>'фабрика','channel'=>'wb.0']));
    check(cm_wh_page($sql,$args,$order,[])['total']===1);
    [$sql,$args,$order]=cm_wh_sql('purchase',cm_wh_filters('purchase',['q'=>$sku,'status'=>'received']));
    check(cm_wh_page($sql,$args,$order,[])['total']===1);
    [$sql,$args,$order]=cm_wh_sql('stock',cm_wh_filters('stock',[]));
    $page=cm_wh_page($sql,$args,$order,['size'=>25,'page'=>2]);
    check($page['offset']===25&&count($page['rows'])===25&&$page['total']===q_val('SELECT count(*) FROM products'));
    require_once APP_DIR.'/lib/product_list_edit.php';
    $guard=static function(int $product){
        reject(fn()=>list_delete_product($product));
        try{
            q('DELETE FROM products WHERE id=?',[$product]);
            check(false,'Unprotected product deletion');
        }catch(PDOException $e){check(str_contains($e->getMessage(),'Product has sales or purchase history'));}
        check((bool)cm_item($product));
    };
    $guard($a); // Purchase history alone must protect the product.
    $shop=q_ins('integration_shops',['kind'=>'mp','name'=>'Тест привязки склада']);
    $p=q_ins('products',['sku'=>'WH-GUARD','slug'=>'wh-guard','name'=>'Тест привязки']);
    cm_stock($p,12,1,45000,'Тест склада');
    cm_link($p,'ozon',$shop,'old-id','501',true);
    $link=q_one('SELECT * FROM cm_link WHERE product=?',[$p]);
    $change=['task'=>'wh_replace','id'=>$link['id'],'binding_rev'=>$link['binding_rev'],'product'=>$p,'checked'=>1,'remote'=>'new-id','warehouse'=>'502'];
    reject(fn()=>$act($change)); // Still active.
    $channel=['task'=>'conn_channel','stock'=>1,'confirm'=>1,'warehouse'=>'502'];
    $validate=static function(array $v)use($shop){$patch=[];cm_conn_channel($v,"ozon.$shop",[],$patch);};
    reject(fn()=>$validate($channel));
    $toggle=['task'=>'wh_toggle','id'=>$link['id'],'product'=>$p,'binding_rev'=>$link['binding_rev']];
    $act($toggle);reject(fn()=>$act($toggle));
    $change['binding_rev']++;
    reject(fn()=>$validate(['order'=>1,'since'=>date('Y-m-d\TH:i:s',time()-60)]+$channel));
    reject(fn()=>$act($change)); // A stock job for the old binding is queued.
    q("UPDATE cm_job SET state='skipped' WHERE uniq LIKE ?",['stock:'.$link['id'].':%']);
    $event=['id'=>'order-guard','version'=>500,'created'=>time(),'items'=>[['remote'=>'old-id','warehouse'=>'501','qty'=>2,'price'=>45000]],'state'=>'new'];
    $order=cm_external_order('ozon',$shop,$event);
    reject(fn()=>$act($change)); // Unfulfilled order.
    $guard($p);
    check($stock($p)['qty']===10&&q_val('SELECT remote FROM cm_link WHERE product=?',[$p])==='old-id');
    cm_external_order('ozon',$shop,['state'=>'cancelled','version'=>510]+$event);
    check($stock($p)['qty']===12);
    cm_queue('order','test-warehouse-order',['market'=>'ozon','shop'=>$shop,'event'=>$event]);
    reject(fn()=>$act($change));
    q("UPDATE cm_job SET state='done' WHERE uniq='test-warehouse-order'");
    reject(fn()=>$act(['checked'=>0]+$change));
    reject(fn()=>$act(['warehouse'=>'0']+$change));
    $rev=$stock($p)['revision'];
    $act($change);
    $validate($channel);
    reject(fn()=>$act(['remote'=>'again']+$change)); // Old form.
    $now=q_one('SELECT * FROM cm_link WHERE product=?',[$p]);
    check(!$now['enabled']&&$now['remote']==='new-id'&&$now['warehouse']==='502'&&$now['binding_rev']===$change['binding_rev']+1);
    check($stock($p)['revision']===$rev+1&&$stock($p)['price']===45000);
    reject(fn()=>$act(['binding_rev'=>$change['binding_rev']]+$toggle));
    $act(['binding_rev'=>$now['binding_rev']]+$toggle);
    check(q_val('SELECT enabled FROM cm_link WHERE id=?',[$link['id']])===1);
    $loose=q_ins('products',['sku'=>'WH-LOOSE','slug'=>'wh-loose','name'=>'Не связан']);
    reject(fn()=>cm_tx(function()use($loose,$p){list_delete_product($loose);list_delete_product($p);}));
    check((bool)cm_item($loose)&&!q_val('SELECT 1 FROM versions WHERE entity=? AND entity_id=?',['product',$loose]));
    cm_tx(fn()=>list_delete_product($loose));
    check(!q_val('SELECT 1 FROM products WHERE id=?',[$loose]));
    // Check the server-side filter covers more rows than PHP's default max_input_vars.
    db()->beginTransaction();
    try {
        $brandId=cm_item($a)['brand_id'];
        for($i=0;$i<1050;$i++){
            $code='TST-BULK-'.$i;
            q_ins('products',['sku'=>$code,'slug'=>strtolower($code),'name'=>'Партия склада','brand_id'=>$brandId]);
        }
        $bulk=$act(['task'=>'wh_stock','q'=>'TST-BULK-','all'=>1,'qty'=>9,'buffer'=>3]);
        check($bulk['wh_plan']['changed']===1050);
        $apply($bulk);
        check(q_val("SELECT count(*) FROM products p JOIN cm_stock s ON p.id=s.product WHERE p.sku LIKE 'TST-BULK-%' AND s.qty=9 AND s.buffer=3")===1050);
        check($stock($a)['qty']===6);
    } finally {db()->rollBack();}
} finally {
    unset($_SESSION['cm_wh']);
    if($previous!==null)$GLOBALS['avtom_admin_user']=$previous;
    else unset($GLOBALS['avtom_admin_user']);
}
