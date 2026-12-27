<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$prior=$GLOBALS['CFG']['commerce'];
$staff=$GLOBALS['avtom_admin_user']??null;
$beforeGet=$_GET;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'QA','id'=>1];
    $id=$GLOBALS['pid'];$p=cm_item($id);$cfg=&$GLOBALS['CFG']['commerce'];
    $day=date('Y-m-d',time()-3*86400);$old=cm_fin_date($day)+3600;
    $makeSale=function($m,$rid)use($p,$old){
        $s=q_ins('cm_order',['market'=>$m,'shop'=>0,'remote'=>$rid,'state'=>'done','delivery'=>'market','address'=>'','payment'=>'external','method'=>'market',
            'subtotal'=>24000,'total'=>24000,'version'=>$old,'updated'=>$old,'created'=>$old]);
        q_ins('cm_line',['product'=>$p['id'],'sku'=>$p['sku'],'title'=>$p['name'],'qty'=>1,'price'=>24000,'sale'=>$s]);
        return $s;
    };
    $input=fn($m)=>['from'=>$day,'to'=>$day,'channel'=>$m.'.0','task'=>'charge_start'];
    $run=fn($id)=>q_one('SELECT * FROM cm_charge_run WHERE id=?',[$id]);
    $stage=fn($id,$n=0)=>cm_charge_page(['id'=>$id,'page'=>$n]);
    check(cm_charge_amount('-0.09')===-9&&cm_charge_amount('10.80')===1080);
    reject(fn()=>cm_charge_amount('1.234'));
    reject(fn()=>cm_charge_start($input('ozon'),'QA'));
    $cfg['channels']['ozon.0']['accruals']=true;
    reject(fn()=>cm_charge_start($input('ozon'),'QA'));
    $oz=$makeSale('ozon','test-oz-one');
    $stocks=qty();
    $id1=cm_charge_start($input('ozon'),'QA');
    reject(fn()=>cm_charge_start($input('ozon'),'QA'));
    $mode='wrong';
    $cfg['http']=function($method,$url,$h,$body)use(&$mode,$day){
        check($method==='POST'&&str_starts_with($url,'https://api-seller.ozon.ru/v1/finance/accrual/'));
        if(str_ends_with($url,'/types'))return ['accrual_types'=>[['id'=>34,'name'=>'Перевозка'],['id'=>35,'name'=>'Услуга']]];
        check($body['posting_numbers']===['test-oz-one']);
        $row=fn($type,$amount)=>['type_id'=>$type,'sku'=>115,'accrual_date'=>$day,'accrued'=>['amount'=>$amount,'currency'=>$mode==='currency'?'USD':'RUB']];
        return ['posting_accruals'=>[['posting_number'=>$mode==='wrong'?'zz':'test-oz-one','accruals'=>[$row(34,'-18.42'),$row(34,'2.17'),$row(35,'-0.19')]]]];
    };
    reject(fn()=>$stage($id1));$mode='currency';reject(fn()=>$stage($id1));$mode='valid';
    check(!q_val('SELECT count(*) FROM cm_charge_row WHERE run=?',[$id1]));
    check($stage($id1)&&!$stage($id1)&&$run($id1)['state']==='done');
    $receipt=cm_charge_order($oz,$id1);check($receipt['manual']===3&&!$receipt['allowed']);
    $cmd=['task'=>'charge_map','id'=>$id1,'row'=>$receipt['rows'][0]['id'],'bucket'=>'shipping',
        'previous'=>hash('sha256',cm_json(q_one('SELECT * FROM cm_charge_code WHERE 0')))];
    cm_admin_action($cmd,'QA');reject(fn()=>cm_admin_action($cmd,'QA'));
    $current=cm_charge_order($oz,$id1);
    check($current['manual']===1&&$current['allowed']['shipping']===1625);
    $verify=['charge_digest'=>$receipt['digest'],'charge_id'=>$id1,'id'=>$oz,'version'=>cm_fin_sale($oz)['version'],
        'purchase'=>'120.00','reference'=>'Проверка','checked'=>1,'shipping'=>'16.25']+array_fill_keys(array_keys(CM_REAL),'0');
    reject(fn()=>cm_fin_settle($verify,'QA'));
    cm_fin_settle(['charge_digest'=>$current['digest']]+$verify,'QA');
    check(cm_fin_sale($oz)['profit']===10375&&q_val('SELECT run FROM cm_charge_match WHERE sale=?',[$oz])===$id1);
    $channels=cm_channels_list();$base=cm_page('finance');
    $_GET=['report'=>$id1];ob_start();require APP_DIR.'/commerce/admin_accruals.php';$html=ob_get_clean();
    check(str_contains($html,'Перевозка')&&str_contains($html,'Сверить заказ'));
    $_GET=['sale'=>$oz,'source'=>$id1,'fill'=>1];ob_start();require APP_DIR.'/commerce/admin_finance.php';$html=ob_get_clean();
    check(str_contains($html,'16.25')&&str_contains($html,'charge_digest'));

    $ym=$makeSale('ym','88440');
    $cfg['channels']['ym.0']['accruals']=true;$cfg['channels']['ym.0']['campaign']=200;
    $id2=cm_charge_start($input('ym'),'QA');
    $cfg['channels']['ym.0']['campaign']=201;reject(fn()=>$stage($id2));$cfg['channels']['ym.0']['campaign']=200;
    $cfg['http']=function($method,$url,$h,$body){
        check(str_contains($url,'/campaigns/200/stats/orders?')&&$body['orders']===[88440]);
        return ['status'=>'OK','result'=>['orders'=>[['id'=>88440,'currency'=>'RUR','commissions'=>[
            ['type'=>'FEE','actual'=>25.12],['type'=>'SHOP_SERVICE_PLACEMENT','actual'=>-5.44],['type'=>'OTHER','actual'=>1],['type'=>'DELIVERY_TO_CUSTOMER','actual'=>32]]]]]];
    };
    check($stage($id2));
    $fees=cm_charge_order($ym,$id2);check($fees['allowed']===['commission'=>1968,'shipping'=>3200]&&$fees['manual']===1);
    reject(fn()=>cm_charge_order($ym,$id1));
    $wb=$makeSale('wb','wb-5');
    $cfg['channels']['wb.0']['accruals']=true;
    cm_report_identify($wb,'wb',0,['rid'=>'ref42']);
    $id3=cm_charge_start($input('wb'),'QA');
    $cfg['http']=function($method,$url,$h,$body)use($day){
        check(str_starts_with($url,'https://finance-api.wildberries.ru/api/finance/v1/sales-reports/detailed'));
        if($body['rrdId']===22)return [];
        check($body['dateFrom']===$day&&$body['dateTo']===$day);
        return [['rrdId'=>21,'srid'=>'ref42','currency'=>'RUB','rrDate'=>$day,'docTypeName'=>'Продажа','forPay'=>'131','deliveryService'=>'13.5','acquiringFee'=>'1.36'],
            ['rrdId'=>22,'srid'=>'unmatched','currency'=>'RUB','rrDate'=>$day,'penalty'=>'63']];
    };
    check($stage($id3)&&!$stage($id3)&&$run($id3)['state']==='running');
    reject(fn()=>cm_charge_order($wb,$id3));
    check(q_val("SELECT next FROM cm_job WHERE uniq=?",["accruals:$id3:1"])>=time()+60);
    reject(fn()=>$stage($id3,1));
    q('UPDATE cm_charge_window SET allowed=0');
    check($stage($id3,1)&&!$stage($id3,1));
    $cost=cm_charge_order($wb,$id3);
    check(count(cm_charge_rows($run($id3)))===4&&$cost['allowed']===['shipping'=>1350,'acquiring'=>136]&&$cost['info']===1);
    cm_report_identify($makeSale('wb','wb-conflict'),'wb',0,['rid'=>'ref42']);
    reject(fn()=>cm_charge_order($wb,$id3));
    $third=$makeSale('wb','wb-third');
    cm_report_identify($third,'wb',0,['rid'=>'ref42']);
    cm_report_identify($third,'wb',0,['rid'=>'ref42']);
    reject(fn()=>cm_charge_order($third,$id3));
    check(!q_val("SELECT 1 FROM cm_report_link WHERE external='ref42'"));
    $four=$makeSale('wb','wb-fourth');
    cm_report_identify($four,'wb',0,['rid'=>'A']);
    cm_report_identify($four,'wb',0,['rid'=>'B']);
    check(q_val("SELECT count(*) FROM cm_report_conflict WHERE external IN ('A','B')")===2);
    q('UPDATE cm_charge_run SET created=created-70');
    $id4=cm_charge_start($input('wb'),'QA');
    cm_charge_error(['id'=>$id4,'page'=>0],'Проверка');
    $job=q_val('SELECT id FROM cm_job WHERE uniq=?',["accruals:$id4:0"]);
    q("UPDATE cm_job SET state='review' WHERE id=?",[$job]);
    cm_charge_action(['task'=>'charge_retry','id'=>$id4],'QA');
    check($run($id4)['state']==='queued'&&q_val('SELECT state FROM cm_job WHERE id=?',[$job])==='pending');
    reject(fn()=>cm_retry_job($job,'QA'));
    cm_charge_action(['task'=>'charge_cancel','id'=>$id4],'QA');
    reject(fn()=>cm_retry_job($job,'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action($input('wb'),'QA'));
    check(qty()===$stocks);
} finally {
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$staff;$GLOBALS['CFG']['commerce']=$prior;
    $_GET=$beforeGet;
}
