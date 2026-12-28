<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
$oldCfg=$GLOBALS['CFG']['commerce'];$settings=$GLOBALS['avtom_settings_cache']??[];
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['test'=>true,'network'=>false,'channels'=>[]];
    $links=['wb'=>['94001','1234'],'ozon'=>['audit-oz','1235'],'ym'=>['audit-ym','1236'],'avito'=>['94002','']];
    $start=time()-5000;
    foreach($links as $m=>[$sku,$wh])$cfg['channels'][$m.'.0']=['order'=>true,'since'=>$start,$m==='ym'?'campaign':'warehouse'=>$wh];
    q("DELETE FROM cm_sync WHERE name LIKE '%.order'");
    q("DELETE FROM cm_stock_stream");
    setting_save('mp_api',['wb_token'=>'test','ozon_client_id'=>'1','ozon_api_key'=>'test','ymarket_business_id'=>678,'ymarket_token'=>'test']);
    $sp=cm_supplier(['name'=>'Тест продажи','delay'=>0,'tiers'=>'0=0']);
    $id=cm_product_draft(cm_offer($sp,['sku'=>'QA-AUDIT-ORD','brand'=>'Тест','qty'=>88,'cost'=>77,'days'=>1,'title'=>'Деталь ABC']));
    cm_stock($id,20,0,9500,'QA');
    foreach($links as $m=>[$sku,$wh])cm_link($id,$m,0,$sku,$wh,false);
    $qty=fn()=>q_val('SELECT qty FROM cm_stock WHERE product=?',[$id]);
    $when=gmdate('c',time()-300);
    $wb=['id'=>85050,'chrtId'=>94001,'warehouseId'=>1234,'price'=>200,'createdAt'=>$when,'rid'=>'audit-rid'];
    $oz=['posting_number'=>'audit-1','in_process_at'=>$when,'delivery_method'=>['warehouse_id'=>1235],'status'=>'awaiting_packaging',
        'products'=>[['price'=>['currency'=>'RUB','amount'=>'123.00'],'quantity'=>1,'offer_id'=>'audit-oz']]];
    $ym=['orderId'=>9271,'campaignId'=>1236,'programType'=>'FBS','status'=>'PROCESSING','creationDate'=>$when,
        'items'=>[['offerId'=>'audit-ym','count'=>1,'prices'=>['payment'=>['currencyId'=>'RUR','value'=>200]]]]];
    $av=['id'=>'av-777','createdAt'=>$when,'updatedAt'=>$when,'items'=>[['avitoId'=>'94002','count'=>1,'prices'=>['price'=>51]]],'status'=>'ready_to_ship'];
    $responses=['wb'=>['orders'=>[$wb],'next'=>0],'ozon'=>['postings'=>[$oz]],'ym'=>['orders'=>[$ym]],'avito'=>['orders'=>[$av]]];
    $states=[['id'=>85050,'wbStatus'=>'waiting']];
    $cfg['http']=function($verb,$url,$headers,$body)use(&$responses,&$states,&$last){
        $last=[$url,$body];
        return match(true){
            str_contains($url,'/orders/status')=>['orders'=>$states],
            str_contains($url,'/api/v3/orders?')=>$responses['wb'],
            str_contains($url,'/v4/posting/fbs/list')=>$responses['ozon'],
            str_contains($url,'/v1/businesses/678/orders')=>$responses['ym'],
            str_contains($url,'/order-management/1/orders')=>$responses['avito'],
            default=>throw new Exception('Unexpected HTTP call')
        };
    };
    $pull=fn($m)=>cm_pull($m,0,'order');
    $job=fn($m,$r)=>q_one('SELECT * FROM cm_job WHERE uniq=?',["order:$m:0:$r"]);
    $sync=fn($m)=>q_one('SELECT * FROM cm_sync WHERE name=?',["$m.0.order"]);
    $sale=fn($m,$r)=>q_one('SELECT * FROM cm_order WHERE market=? AND shop=0 AND remote=?',[$m,$r]);
    foreach(['wb'=>'canceled','ozon'=>'cancelled','ym'=>'CANCELLED','avito'=>'canceled'] as $m=>$cancel){
        check($pull($m)===1&&$qty()===19,$m.' reserve');
        check($pull($m)===1&&$qty()===19,$m.' no second reserve');
        if($m==='wb')$states[0]['wbStatus']=$cancel;
        else $responses[$m][$m==='ozon'?'postings':'orders'][0]['status']=$cancel;
        check($pull($m)===1&&$qty()===20,$m.' release');
        check($pull($m)===1&&$qty()===20,$m.' no second release');
    }
    // A broken posting must never discard its healthy neighbour or leak customer data into the queue.
    $broken=['posting_number'=>'audit-bad','buyer'=>'личные данные']+$oz;
    $broken['products'][0]['price']['currency']='USD';
    $responses['ozon']=['postings'=>[$broken,['posting_number'=>'audit-good']+$oz]];
    check($pull('ozon')===2&&$qty()===19&&$sale('ozon','audit-good')['total']===12300);
    $j=$job('ozon','audit-bad');
    check($j['state']==='review'&&str_contains($j['error'],'валют')&&!str_contains($j['payload'],'личные данные'));
    check(cm_stock_guard_review($id)===$j['id']);
    $responses['ozon']['postings'][0]=['posting_number'=>'audit-bad']+$oz;
    check($pull('ozon')===2&&$qty()===18&&$job('ozon','audit-bad')['state']==='done');
    $responses['ozon']=['postings'=>[['posting_number'=>'audit-good','status'=>'delivering']+$oz]];
    $pull('ozon');
    $responses['ozon']['postings'][0]['status']='cancelled';
    check($pull('ozon')===1&&$qty()===18&&$job('ozon','audit-good')['state']==='review');
    // A status we have never seen cannot be considered a new sale.
    $responses['ym']=['orders'=>[['orderId'=>9272,'status'=>'PLACING']+$ym,['orderId'=>9273,'status'=>'FUTURE']+$ym]];
    check($pull('ym')===1&&$qty()===18&&!$sale('ym',9272)&&!$sale('ym',9273)&&$job('ym',9273)['state']==='review');
    // A malformed date must not advance the safety watermark, including across multiple pages.
    q("DELETE FROM cm_stock_stream WHERE name='ozon.0.order'");
    $responses['ozon']=['postings'=>[['posting_number'=>'audit-date','in_process_at'=>'2026-02-30T10:00:00Z']+$oz,
        ['posting_number'=>'audit-ok2']+$oz],'has_next'=>true,'cursor'=>'0'];
    check($pull('ozon')===1&&$qty()===17&&$sync('ozon')['error']!=='');
    $responses['ozon']=['postings'=>[]];
    check($pull('ozon')===0&&$last[1]['cursor']==='0'&&$sync('ozon')['cursor']==='');
    check(!q_val("SELECT checked FROM cm_stock_stream WHERE name='ozon.0.order'")&&$sync('ozon')['error']!=='');
    $pull('ozon');
    check(q_val("SELECT checked FROM cm_stock_stream WHERE name='ozon.0.order'")&&$sync('ozon')['error']==='');
    foreach(['0','B','0'] as $next){
        $responses['ym']=['orders'=>[],'paging'=>['nextPageToken'=>$next]];
        $pull('ym');
        if($next==='B')check(str_contains($last[0],'pageToken=0'));
    }
    check($sync('ym')['cursor']===''&&str_contains($sync('ym')['error'],'повторила'));
    // Marking a missing update timestamp with the local import time would discard a later,
    // correctly timestamped cancellation that happened before this import.
    $responses['ym']=['orders'=>[['orderId'=>9275]+$ym]];
    check($pull('ym')===1&&$qty()===16);
    $responses['ym']['orders']=[['orderId'=>9275,'updateDate'=>gmdate('c',time()-299),'status'=>'CANCELLED','items'=>[]]+$ym];
    check($pull('ym')===1&&$qty()===17&&$sale('ym',9275)['state']==='cancelled');
    $responses['ym']['orders']=[['orderId'=>9275]+$ym];
    check($pull('ym')===1&&$qty()===17&&$sale('ym',9275)['state']==='cancelled');
    // WB sometimes returns no status for one ID. Its neighbour must still reserve.
    $responses['wb']['orders']=[['id'=>85051,'rid'=>'audit-rid-1']+$wb,['id'=>85052,'rid'=>'audit-rid-2']+$wb];
    $states=[['id'=>85052,'wbStatus'=>'waiting','supplierStatus'=>'confirm']];
    check($pull('wb')===2&&$qty()===16&&$sale('wb',85052)['state']==='packing'&&$job('wb',85051)['state']==='review');
    $states[]=['id'=>85051,'wbStatus'=>'waiting'];
    check($pull('wb')===2&&$qty()===15&&$job('wb',85051)['state']==='done');
    $states=[['id'=>85051,'wbStatus'=>'canceled'],['id'=>85052,'wbStatus'=>'canceled']];
    $credentials=setting_global('mp_api');
    setting_save('mp_api',['wb_token'=>'audit-new-seller']+$credentials);
    check($pull('wb')===2&&$qty()===15&&$job('wb',85051)['state']==='review');
    setting_save('mp_api',$credentials);
    check($pull('wb')===2&&$qty()===17&&$job('wb',85051)['state']==='done');
    // No status is allowed to send an invalid product ID to the stock engine.
    $bad=['id'=>'audit-item']+$av;
    $bad['items'][0]['avitoId']=true;
    $responses['avito']=['orders'=>[$bad]];
    check($pull('avito')===1&&!$sale('avito','audit-item')&&$qty()===17&&$sync('avito')['error']!=='');
    // Marketplace-fulfilled orders imported first must never reserve our stock later.
    foreach(['wb'=>'audit-fbo-rid','ozon'=>'audit-fbo-o','ym'=>'9274'] as $m=>$remote){
        q_ins('cm_fbo',['market'=>$m,'shop'=>0,'remote'=>$remote,'parent_no'=>'','warehouse'=>'sample','created'=>time(),
            'state'=>'new','status'=>'test','qty'=>1,'total'=>500,'issue'=>'','revision'=>1,'updated'=>time()]);
        $e=['id'=>$m==='wb'?'9051':$remote,'rid'=>$remote,'state'=>'new','created'=>time(),'version'=>time(),
            'items'=>[['remote'=>$links[$m][0],'warehouse'=>$links[$m][1],'qty'=>1,'price'=>500]]];
        cm_order_import_batch($m,0,cm_stock_stream_scope($m.'.0'),[$e]);
        check(!$sale($m,$e['id'])&&$qty()===17&&str_contains($job($m,$e['id'])['error'],'со склада площадки'));
    }
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$oldCfg;
    $GLOBALS['avtom_settings_cache']=$settings;
    cm_conn_read(true);
}
