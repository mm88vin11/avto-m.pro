<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/dispatch_admin.php';
$save=$GLOBALS['CFG']['commerce'];$oldUser=$GLOBALS['avtom_admin_user']??null;
$oldSession=$_SESSION??[];$oldGet=$_GET;
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];$cfg=['test'=>true,'network'=>false];
    $owner=['role'=>'owner','id'=>1,'name'=>'Кладовщик'];$manager=['role'=>'manager','id'=>2,'name'=>'Сборщик','permissions'=>cm_json(['commerce'])];
    $GLOBALS['avtom_admin_user']=$owner;
    $_SESSION=['csrf'=>'test'];$actor='Кладовщик · №1';
    $supplier=cm_supplier(['name'=>'Отгрузка со склада','delay'=>0,'tiers'=>'0=0']);
    $product=function($sku)use($supplier){
        $id=cm_product_draft(cm_offer($supplier,['sku'=>$sku,'brand'=>'AVTOM','title'=>'Проверка '.$sku,'days'=>1,'cost'=>'35','qty'=>60]));
        q_upd('products',['published'=>1],$id);
        cm_stock($id,560,1,10000,'QA');
        return $id;
    };
    $a=$product('DISP-49380');$b=$product('DISP-49381');
    $customer=q_ins('cm_customer',['name'=>'Проверка','password'=>'-','email'=>'dispatch@example.invalid','created'=>time(),'verified'=>1]);
    $in=['items'=>[['id'=>$a,'qty'=>2]]];
    $id=cm_checkout($customer,$in,cm_id(),hash('sha256',cm_json(cm_quote($customer,$in))));
    $left=fn()=>q_val('SELECT qty FROM cm_stock WHERE product=?',[$a]);
    $snapshot=fn($sale)=>cm_dispatch_status(cm_order($sale));
    $print=function($sale,$doc,$part=1)use($actor){
        $ticket=cm_dispatch_issue(cm_dispatch_ticket_state(cm_order($sale),$doc,$part),$actor);
        return ['task'=>'print','id'=>$sale,'ticket'=>$ticket,'confirm'=>'1'];
    };
    $post=fn($v)=>cm_admin_action($v,$actor);
    $pass=fn($sale)=>['task'=>'dispatch_handoff','id'=>$sale,'stamp'=>$snapshot($sale)['stamp'],'code'=>cm_dispatch_code($sale),'confirm'=>'1'];
    $pick=fn($sale)=>['task'=>'pick','id'=>$sale,'stamp'=>cm_pick_stamp(cm_order($sale)),
        'picked'=>array_fill_keys(array_column(cm_dispatch_lines($sale),'id'),1)];
    $undo=fn($sale)=>['task'=>'dispatch_undo','id'=>$sale,'stamp'=>$snapshot($sale)['stamp'],'confirm'=>'1','reason'=>'Коробка осталась на столе'];
    check($left()===558);
    q_upd('cm_order',['method'=>'yoo'],$id);
    reject(fn()=>$post($pick($id)));
    reject(fn()=>cm_state($id,'packing',$actor));
    q_upd('cm_order',['method'=>'offline'],$id);
    reject(fn()=>$post(['task'=>'print','kind'=>'Товарная','id'=>$id,'confirm'=>'1']));
    reject(fn()=>$post($pass($id)));
    $expired=$print($id,'item');$_SESSION['cm_dispatch_tickets'][$expired['ticket']]['until']=time()-1;
    reject(fn()=>$post($expired));
    $stale=$print($id,'pick');
    $item=$print($id,'item');$other=$print($id,'item');
    reject(fn()=>cm_dispatch_confirm($item,'Чужой · №2'));
    reject(fn()=>$post(['confirm'=>'0']+$item));
    reject(fn()=>$post(['id'=>$id+1]+$item));
    $post($item);
    reject(fn()=>$post($item));
    reject(fn()=>$post($other));
    check($snapshot($id)['receipts']['item']['actual']===1);
    $post($pick($id));
    reject(fn()=>$post($stale));
    cm_state($id,'packed',$actor);
    cm_state($id,'ready',$actor);
    reject(fn()=>$post($pass($id)));
    cm_paid($id,cm_order($id)['total'],'Касса');
    $stale=$pass($id);
    $repeat=$print($id,'item');
    reject(fn()=>$post($repeat));
    $post($repeat+['reason'=>'Порвана наклейка']);
    reject(fn()=>$post($stale));
    reject(fn()=>$post(['code'=>cm_dispatch_code($id+1)]+$pass($id)));
    reject(fn()=>$post(['confirm'=>'0']+$pass($id)));
    check(!$snapshot($id)['issues']&&$left()===558);
    $GLOBALS['avtom_admin_user']=$manager;
    $transfer=$pass($id);
    $post($transfer);
    check($snapshot($id)['active']&&cm_order($id)['state']==='ready'&&$left()===558);
    reject(fn()=>$post($transfer));
    reject(fn()=>$post($pass($id)));
    reject(fn()=>$post($undo($id)));
    reject(fn()=>cm_state($id,'cancelled',$actor));
    check($left()===558);
    $GLOBALS['avtom_admin_user']=$owner;
    $post($undo($id));
    reject(fn()=>$post($transfer));
    $before=cm_order($id);
    cm_state($id,'cancelled',$actor);
    cm_cancel($before,$actor);
    check($left()===560);
    reject(fn()=>$print($id,'item'));

    // External orders preserve warehouse identity even when the same remote SKU is rebound.
    cm_link($a,'wb',0,'49380','501',false);
    cm_link($b,'wb',0,'49381','502',false);
    $first=['remote'=>'49380','warehouse'=>501,'qty'=>1,'price'=>10000];
    $event=['id'=>'610557','created'=>time(),'state'=>'new','version'=>time(),'items'=>[$first]];
    $mixed=['items'=>[$first,['remote'=>'49381','warehouse'=>502,'qty'=>1,'price'=>10000]]]+$event;
    $add=fn($event)=>cm_external_order('wb',0,$event);
    reject(fn()=>$add($mixed));check($left()===560);
    $cfg['channels']=['wb.0'=>['order'=>true,'warehouse'=>501,'since'=>time()-1800]];
    setting_save('mp_api',['wb_token'=>'example-1']);
    $sale=$add($event);
    check($left()===559&&$snapshot($sale)['route']['verified']);
    $cancel=['state'=>'cancelled','version'=>time()+1]+$event;
    reject(fn()=>$add(['items'=>[['warehouse'=>502]+$first]]+$cancel));
    reject(fn()=>$add(['items'=>[['qty'=>5]+$first]]+$cancel));
    check($left()===559);
    $route=$snapshot($sale)['route'];
    q('UPDATE cm_link SET warehouse=? WHERE market=? AND remote=?',['502','wb','49380']);
    reject(fn()=>$add($cancel));
    reject(fn()=>$print($sale,'label'));
    q('UPDATE cm_link SET warehouse=? WHERE market=? AND remote=?',['501','wb','49380']);
    $ticket=$print($sale,'label');
    reject(fn()=>$post($ticket));
    $pdf=fn($v)=>cm_dispatch_pdf(['task'=>'dispatch_label']+$v,$actor);
    $cfg['http']=fn()=>['stickers'=>[['orderId'=>610558,'file'=>base64_encode('%PDF-1.5')]]];
    reject(fn()=>$pdf($ticket));
    $cfg['http']=function($method,$url,$headers,$data){
        check($method==='POST'&&str_contains($url,'/api/v3/orders/stickers?type=pdf')&&$data['orders']===[610557]);
        return ['stickers'=>[['orderId'=>610557,'file'=>base64_encode('%PDF-1.5')]]];
    };
    check($pdf($ticket)==='%PDF-1.5');
    reject(fn()=>$pdf($ticket));
    $post($ticket);
    $post($pick($sale));cm_state($sale,'packed',$actor);
    $post($print($sale,'item'));
    check(!$snapshot($sale)['issues']);
    $ready=$pass($sale)+['reference'=>'610557'];
    reject(fn()=>$post(['reference'=>'610558']+$ready));
    setting_save('mp_api',['wb_token'=>'example-2']);
    reject(fn()=>$post($ready));
    reject(fn()=>$add($cancel));
    $verify=fn($n)=>['task'=>'dispatch_route','id'=>$n,'stamp'=>$snapshot($n)['route']['stamp'],'confirm'=>'1','reason'=>'Сверено в кабинете продавца'];
    reject(fn()=>$post(['stamp'=>$route['stamp']]+$verify($sale)));
    $GLOBALS['avtom_admin_user']=$manager;
    reject(fn()=>$post($verify($sale)));
    $GLOBALS['avtom_admin_user']=$owner;
    $post($verify($sale));
    check(isset($snapshot($sale)['issues']['print']));
    $ticket=$print($sale,'label');$pdf($ticket);$post($ticket+['reason'=>'Обновлён ключ']);
    $post($pass($sale)+['reference'=>'610557']);
    reject(fn()=>$add($cancel));check($left()===559);
    $post($undo($sale));
    $add($cancel);$add($cancel);check($left()===560);
    unset($first['warehouse']);
    $legacy=$add(['id'=>'610559','items'=>[['qty'=>501]+$first]]+$event);
    check($left()===59&&!$snapshot($legacy)['route']['verified']);
    reject(fn()=>$print($legacy,'label'));
    $post($verify($legacy));
    check($snapshot($legacy)['route']['verified']);
    q('DELETE FROM cm_dispatch_route WHERE sale=?',[$legacy]);
    reject(fn()=>$print($legacy,'label'));
    $post($verify($legacy));
    check($snapshot($legacy)['route']['verified']);
    reject(fn()=>$print($legacy,'item',7));
    $post($print($legacy,'item',6));
    check($snapshot($legacy)['receipts']['item']['pages']===6&&$snapshot($legacy)['receipts']['item']['actual']===1);
    $render=static function($id,$actor,$page){
        $sale=cm_order($id);$format='item';$_GET=['part'=>$page];ob_start();
        try{require APP_DIR.'/commerce/print.php';return ob_get_contents();}
        finally{ob_end_clean();}
    };
    check(substr_count($render($legacy,$actor,5),'class="cm-tag"')===100);
    $part=$render($legacy,$actor,6);
    check(substr_count($part,'class="cm-tag"')===1&&str_contains($part,'501 из 501')&&str_contains($part,'Причина повторной'));
    $board=static function($v){
        ob_start();try{cm_dispatch_board($v);return ob_get_contents();}finally{ob_end_clean();}
    };
    check(str_contains($board(['channel'=>'wb.0','location'=>'501']),'610559'));
    check(!str_contains($board(['channel'=>'wb.0','location'=>'502']),'610559'));
    check(str_contains($board(['scan'=>cm_dispatch_code($legacy)]),'DISP-49380'));
    check(str_contains($board(['scan'=>'D0-00000']),'Не удалось найти'));

    // Split prices for one physical SKU still receive continuous label numbering.
    $split=$add(['id'=>'610560','items'=>cm_market_amount('49380',501,3,10001)]+$event);
    check(count(cm_dispatch_lines($split))===2);
    $html=$render($split,$actor,1);
    check(substr_count($html,'class="cm-tag"')===3&&str_contains($html,'1 из 3')&&str_contains($html,'3 из 3'));

    // The courier may cancel or return a parcel while the scan screen is open.
    $parcel=cm_checkout($customer,$in,cm_id(),hash('sha256',cm_json(cm_quote($customer,$in))));
    cm_paid($parcel,cm_order($parcel)['total'],'Касса');
    $post($pick($parcel));
    cm_state($parcel,'packed',$actor);
    $service=['driver'=>'yandex-express','token'=>'local-test-only'];
    $cfg['delivery']['dispatch-test']=$service;
    q_upd('cm_order',['delivery'=>'dispatch-test','tracking'=>'TRACK-25'],$parcel);
    q_ins('cm_shipment',['sale'=>$parcel,'driver'=>'yandex-express','remote'=>'claim-25','tracking'=>'TRACK-25',
        'status'=>'accepted','account_ref'=>cm_carrier_account($service),'created'=>time()]);
    $post($print($parcel,'item'));
    $pending=$pass($parcel)+['reference'=>'TRACK-25'];
    check(!$snapshot($parcel)['issues']);
    q('UPDATE cm_shipment SET status=? WHERE sale=?',['returning',$parcel]);
    reject(fn()=>$post($pending));
    reject(fn()=>$post($pass($parcel)+['reference'=>'TRACK-25']));
    check(isset($snapshot($parcel)['issues']['route']));
    q('UPDATE cm_shipment SET status=? WHERE sale=?',['accepted',$parcel]);
    $cfg['delivery']['dispatch-test']['token']='other-test-account';
    check(isset($snapshot($parcel)['issues']['route']));
    $cfg['delivery']['dispatch-test']=$service;
    reject(fn()=>$post($pass($parcel)+['reference'=>'TRACK-26']));
    $post($pass($parcel)+['reference'=>'TRACK-25']);
    check(cm_dispatch_active($parcel)&&cm_order($parcel)['state']==='packed');
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$save;$GLOBALS['avtom_admin_user']=$oldUser;
    $_SESSION=$oldSession;$_GET=$oldGet;
    unset($GLOBALS['avtom_settings_cache']['mp_api'],$GLOBALS['cm_conn_cache']);
}
