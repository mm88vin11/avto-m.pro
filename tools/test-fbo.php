<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$savedConfig=$GLOBALS['CFG']['commerce'];
$savedUser=$GLOBALS['avtom_admin_user']??null;
$savedGet=$_GET;$savedSession=$_SESSION??[];
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg['channels']=['ozon.0'=>['fbo'=>true]];
    setting_save('mp_api',['wb_token'=>'fixture','ozon_client_id'=>'42','ozon_api_key'=>'fixture',
        'ymarket_token'=>'fixture','ymarket_business_id'=>12345]);
    $stock=fn()=>[q_all('SELECT * FROM cm_stock ORDER BY product'),q_val('SELECT count(*) FROM cm_movement'),
        q_val('SELECT count(*) FROM cm_job'),q_val('SELECT count(*) FROM cm_order'),q_val('SELECT count(*) FROM cm_line')];
    $before=$stock();
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action(['task'=>'fbo_refresh','channel'=>'ozon.0'],'QA'));
    reject(fn()=>cm_fbo_export([]));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $today=date('Y-m-d');$day=date('Y-m-d',strtotime('yesterday'));
    $old=date('Y-m-d',strtotime('-30 days'));
    reject(fn()=>cm_fbo_window('ym',$today,$day));
    reject(fn()=>cm_fbo_window('ozon',$today,date('Y-m-d',strtotime('tomorrow'))));
    reject(fn()=>cm_fbo_window('wb',date('Y-m-d',strtotime('-90 days')),$today));
    reject(fn()=>cm_fbo_stamp('2026-02-29T12:00:00Z'));
    reject(fn()=>cm_fbo_stamp($day.'T12:00:00'));
    check(cm_fbo_stamp($day.'T12:00:00',true)===cm_fbo_stamp($day.'T09:00:00Z'));
    reject(fn()=>cm_fbo_enabled('wb.0'));
    $remote='fbo-order-1';
    $oz=['posting_number'=>$remote,'order_number'=>'buyer-1','status'=>'delivered',
        'created_at'=>$day.'T12:00:00.123456Z','analytics_data'=>['warehouse_name'=>'Москва','city'=>'DO_NOT_SAVE'],
        'products'=>[['offer_id'=>'oz','name'=>'Фильтр','quantity'=>2,'price'=>['currency'=>'RUB','amount'=>'137.49']],
                     ['offer_id'=>'=1+2','name'=>'<script>','quantity'=>1,'price'=>['currency'=>'RUB','amount'=>'0.99']]]];
    $bad=$oz;$bad['products'][0]['price']['currency']='USD';
    reject(fn()=>cm_fbo_parse('ozon',$bad));
    $calls=0;
    $cfg['http']=function($verb,$url,$headers,$body)use($oz,&$calls){
        ++$calls;
        check($url==='https://api-seller.ozon.ru/v3/posting/fbo/list'&&$verb==='POST'&&$body['limit']===100);
        check($body['cursor']===($calls===1?'':'0'));
        return ['postings'=>[$oz],'has_next'=>$calls<3,'cursor'=>'0'];
    };
    check(cm_fbo_cycle(time()+10)===1);
    $get=fn()=>q_one('SELECT * FROM cm_fbo WHERE remote=?',[$remote]);
    $row=$get();
    check($row['qty']===3&&$row['total']===27597&&$row['state']==='delivered');
    check(!str_contains($row['source'],'DO_NOT_SAVE'));
    $id=$row['id'];
    $s=cm_fbo_summary(['q'=>'фильтр','channel'=>'ozon.0','from'=>$day,'to'=>$day]);
    check($s['orders']===1&&$s['qty']===3&&$s['amount']===27597&&$s['unlinked']===1);
    check(cm_fbo_summary(['from'=>$today])['orders']===0);
    $stream=fn()=>q_one("SELECT * FROM cm_fbo_sync WHERE channel='ozon.0' AND lane='live'");
    $initial=$stream()['run'];
    check(cm_fbo_cycle(time()+10)===0&&$calls===1);
    q('UPDATE cm_fbo_sync SET started=0,due=0');
    check(cm_fbo_cycle(time()+10)===0&&$calls===2&&$stream()['run']===$initial&&$stream()['error']!=='');
    q('UPDATE cm_fbo_sync SET started=0,due=0');
    check(cm_fbo_cycle(time()+10)===1&&$stream()['error']===''&&$get()['revision']===1);
    check(q_val('SELECT count(*) FROM cm_fbo_history WHERE sale=?',[$id])===1);
    $mark=['task'=>'fbo_check','id'=>$id,'revision'=>1,'note'=>'Отчёт 1'];
    cm_admin_action($mark,'QA');reject(fn()=>cm_admin_action($mark,'QA'));
    check(cm_fbo_summary(['review'=>'checked'])['orders']===1);
    cm_fbo_save('ozon',0,cm_fbo_parse('ozon',['status'=>'processing']+$oz));
    check($get()['state']==='delivered');
    cm_fbo_save('ozon',0,cm_fbo_parse('ozon',['status'=>'cancelled']+$oz));
    check($get()['revision']===2&&cm_fbo_summary()['cancelled']===1&&cm_fbo_summary()['unchecked']===1);
    reject(fn()=>cm_admin_action($mark,'QA'));
    $f=fopen('php://memory','w+');cm_fbo_csv($f,['channel'=>'ozon.0']);rewind($f);
    $file=stream_get_contents($f);fclose($f);
    check(str_contains($file,"'=1+2")&&str_contains($file,'274.98')&&substr_count($file,$remote)===2);
    $_SESSION['csrf']=cm_id();$_GET=[];
    $render=static function(int $id){ob_start();require APP_DIR.'/commerce/admin_fbo.php';return ob_get_clean();};
    check(str_contains($render(0),$remote));
    $html=$render($id);
    check(str_contains($html,'&lt;script&gt;')&&!str_contains($html,'<script>')&&!str_contains($html,'DO_NOT_SAVE'));

    $cfg['channels']=['ym.0'=>['fbo'=>true,'campaign'=>999]];
    $ym=['programType'=>'FBY','fake'=>false,'campaignId'=>42,'orderId'=>123,'status'=>'DELIVERED',
        'creationDate'=>$day.'T13:00:00+03:00','updateDate'=>$day.'T17:00:00.901+03:00',
        'items'=>[['offerId'=>'s1','offerName'=>'Щётка','count'=>3,
            'prices'=>['payment'=>['currencyId'=>'RUR','value'=>90.01],'cashback'=>['currencyId'=>'RUR','value'=>10]]]]];
    $calls=0;
    $cfg['http']=function($verb,$url,$headers,$body)use(&$calls,$ym){
        ++$calls;
        check($verb==='POST'&&$url==='https://api.partner.market.yandex.ru/v1/businesses/12345/orders?limit=50'.($calls===2?'&pageToken=a%2Fb%3F':''));
        check($body['programTypes']===['FBY']&&$body['fake']===false&&!isset($body['campaignIds']));
        $d=$body['dates'];
        check(cm_fin_date($d['creationDateTo'])-cm_fin_date($d['creationDateFrom'])===($calls===3?1:30)*86400);
        if($calls===1)return ['orders'=>[$ym,['programType'=>'FBS']+$ym,['fake'=>true]+$ym],'paging'=>['nextPageToken'=>'a/b?']];
        return ['orders'=>[]];
    };
    $request=['task'=>'fbo_history','channel'=>'ym.0','from'=>$old,'to'=>$today];
    cm_admin_action($request,'QA');
    check(cm_fbo_pull('ym.0','history')===1);
    reject(fn()=>cm_admin_action($request,'QA'));
    foreach([2,3] as $n){
        q('UPDATE cm_fbo_sync SET started=0,due=0');
        check(cm_fbo_pull('ym.0','history')===0&&$calls===$n);
    }
    check(cm_fbo_summary(['channel'=>'ym.0'])['amount']===10001);
    $stale=['status'=>'CANCELLED','updateDate'=>$day.'T17:00:00.900+03:00']+$ym;
    cm_fbo_save('ym',0,cm_fbo_parse('ym',$stale));
    check(cm_fbo_summary(['channel'=>'ym.0'])['delivered']===1);
    cm_fbo_save('ym',0,cm_fbo_parse('ym',['status'=>'RETURNED','updateDate'=>$day.'T18:00:00+03:00']+$ym));
    check(cm_fbo_summary(['state'=>'returned'])['orders']===1);
    $unpaid=$ym;unset($unpaid['items'][0]['prices']);
    check(cm_fbo_parse('ym',$unpaid)['total']===null);
    $bad=$ym;$bad['items'][0]['prices']['cashback']['currencyId']='USD';
    reject(fn()=>cm_fbo_parse('ym',$bad));

    $cfg['channels']=['wb.0'=>['fbo'=>true]];
    $wb=['srid'=>'wb-1','date'=>$day.'T07:10:00','lastChangeDate'=>$day.'T08:00:00','nmId'=>404,
        'warehouseType'=>'Склад WB','warehouseName'=>'Подольск','supplierArticle'=>'WB-арт','isCancel'=>false,'priceWithDisc'=>234.56];
    $cfg['http']=function($verb,$url)use($day,$wb){
        check($verb==='GET'&&str_starts_with($url,'https://statistics-api.wildberries.ru/api/v1/supplier/')&&str_ends_with($url,'?flag=1&dateFrom='.$day));
        return str_contains($url,'/sales?')?[['saleID'=>'S123']+$wb]:[$wb,['warehouseType'=>'Склад продавца']+$wb];
    };
    [$events,$run]=cm_fbo_page('wb',0,cm_fbo_window('wb',$day,$day));
    check(count($events)===1&&$run['sales']);
    [$sales,$run]=cm_fbo_page('wb',0,$run);
    check(count($sales)===1&&$run['until']===$run['start']);
    cm_fbo_save('wb',0,$sales[0]);
    check(cm_fbo_summary(['review'=>'issue'])['orders']===1);
    cm_fbo_save('wb',0,$events[0]);cm_fbo_save('wb',0,$sales[0]);
    $s=cm_fbo_summary(['channel'=>'wb.0']);
    check($s['orders']===1&&$s['delivered']===1&&$s['amount']===23456&&$s['unlinked']===1);
    $pid=q_val('SELECT id FROM products WHERE id NOT IN (SELECT product_id FROM mp_product_ids WHERE product_id IS NOT NULL) LIMIT 1');
    q_ins('mp_product_ids',['market'=>'wb','external_id'=>'404','product_id'=>$pid,'offer_code'=>'WB-арт']);
    $linked=cm_fbo_summary(['channel'=>'wb.0','q'=>cm_item($pid)['sku']]);
    check($linked['orders']===1&&$linked['unlinked']===0);
    q_ins('mp_product_ids',['market'=>'ozon','external_id'=>'101','product_id'=>$pid,'offer_code'=>'=1+2']);
    check(cm_fbo_summary(['channel'=>'ozon.0'])['unlinked']===0);
    q_ins('mp_product_ids',['market'=>'ymarket','external_id'=>mp_ymarket_offer_id('12345','s1'),'product_id'=>$pid,'offer_code'=>'s1']);
    q("DELETE FROM cm_link WHERE market='ym' AND shop=0 AND remote='s1'");
    check(cm_fbo_summary(['channel'=>'ym.0'])['unlinked']===0);
    q("UPDATE mp_product_ids SET retired=1 WHERE market='ymarket' AND product_id=?",[$pid]);
    check(cm_fbo_summary(['channel'=>'ym.0'])['unlinked']===1);
    $return=cm_fbo_parse('wb',['saleID'=>'R123','date'=>$day.'T09:00:00','lastChangeDate'=>$day.'T10:00:00']+$wb,true);
    cm_fbo_save('wb',0,$return);cm_fbo_save('wb',0,$sales[0]);
    check(cm_fbo_summary(['channel'=>'wb.0','state'=>'returned'])['orders']===1);
    check($before===$stock(),'marketplace fulfilment must never reserve shop stock or enqueue writes');
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$savedConfig;
    $GLOBALS['avtom_admin_user']=$savedUser;
    unset($GLOBALS['avtom_settings_cache']['mp_api']);
    $_GET=$savedGet;$_SESSION=$savedSession;
}
