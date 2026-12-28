<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||function_exists('curl_init'))exit(2);
$staff=$GLOBALS['avtom_admin_user']??null;
$session=$_SESSION??[];
$cfg0=$GLOBALS['CFG']['commerce'];
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg['channels']['ym.0']=['campaign'=>200]; // Isolate from the catalogue publication test's category 123.
    $cfg['channels']['wb.0']=[];$cfg['channels']['ozon.0']=[];
    setting_save('mp_api',['wb_token'=>'test','ymarket_token'=>'test','ymarket_business_id'=>678,'ozon_client_id'=>'1','ozon_api_key'=>'test']);
    $v=['category'=>12,'price'=>'500.01','cost'=>300,'weight'=>2159,'length'=>'20,5','width'=>12,'height'=>9,'payout'=>'2','channel'=>'ym.0'];
    foreach(['0','week','3','5','07',[]] as $p)reject(fn()=>cm_tariff_cycle_key('ym',['payout'=>$p]));
    foreach(['weight'=>1.1,'height'=>0,'length'=>false,'category'=>'XX','price'=>-1] as $k=>$z)reject(fn()=>cm_tariff_offer([$k=>$z]+$v));
    check(cm_tariff_params(0,'')===['campaignId'=>200]);
    check(cm_tariff_params(0,'daily')===['campaignId'=>200,'frequency'=>'DAILY']);
    $calls=0;
    $cfg['http']=static function($method,$url,$headers,$request)use(&$calls){
        $calls++;
        if(str_contains($url,'wildberries')){
            check($method==='GET'&&str_ends_with($url,'/api/v1/tariffs/commission?locale=ru'));
            return ['report'=>[['subjectID'=>32,'kgvpMarketplace'=>25],['subjectID'=>12,'kgvpMarketplace'=>'3.5'],['subjectID'=>21,'kgvpMarketplace'=>0]]];
        }
        if(str_contains($url,'ozon')){
            check($method==='POST'&&$request===['filter'=>['offer_id'=>['021','21','A','B','C']],'limit'=>5]);
            $out=[];
            foreach(['B','21','021','C','C'] as $id){
                $out[]=['offer_id'=>$id,'commissions'=>['sales_percent_fbs'=>$id==='021'?5:15,'fbs_direct_flow_trans_max_amount'=>23.2,
                    'fbs_deliv_to_customer_amount'=>$id==='B'?null:2,'fbs_first_mile_max_amount'=>7]];
            }
            return ['items'=>$out];
        }
        check(str_ends_with($url,'/v2/tariffs/calculate'));
        check($method==='POST'&&$request['parameters']===['campaignId'=>200,'frequency'=>'WEEKLY','paymentDelayWeeks'=>2]);
        $result=[];
        foreach(array_reverse($request['offers']) as $offer){
            check($offer['length']==20.5&&$offer['weight']==2.159);
            if($offer['categoryId']===40)continue;
            $item=['offer'=>$offer+['quantity'=>1],'tariffs'=>[
                ['type'=>'FEE','amount'=>$offer['categoryId'],'currency'=>'RUR'],
                ['type'=>'SORTING','amount'=>'12.01'],['type'=>'PAYMENT_TRANSFER','amount'=>7],
                ['type'=>'SORTING','amount'=>10.20,'currency'=>'RUB'],['type'=>'SORTING','amount'=>'8.9']
            ]];
            if($offer['categoryId']===41)$item['offer']['quantity']=2;
            if($offer['categoryId']===42)$item['offer']['price']+=0.01;
            if($offer['categoryId']===43)$item['tariffs'][0]['amount']=null;
            if($offer['categoryId']===44)$item['tariffs'][0]['currency']='UZS';
            if($offer['categoryId']===45)$item['tariffs'][0]['type']='CHANGED';
            if($offer['categoryId']===46)$result[]=$item;
            if($offer['categoryId']===47)$item['offer']['weight']+=0.0001;
            $result[]=$item;
        }
        return ['result'=>['offers'=>$result]];
    };
    $r=cm_tariff_batch('ozon',0,'',array_map(fn($id)=>['offer'=>$id],['021','21','A','B','C','21']));
    check($r[0]['quote']['commission']==='5.00'&&$r[1]['quote']['commission']==='15.00');
    check($r[0]['quote']['logistics']==='32.20'&&$r[1]===$r[5]&&isset($r[2]['note'],$r[3]['note'],$r[4]['note']));
    $r=cm_tariff_batch('wb',0,'',array_map(fn($id)=>['category'=>$id],[21,12,15,32,12]));
    check($r[0]['quote']['commission']==='0.00'&&$r[1]['quote']['commission']==='3.50'&&$r[1]===$r[4]&&isset($r[2]['note']));
    $r=cm_tariff_batch('ym',0,'2',array_map(fn($n)=>['category'=>$n]+$v,[12,11,40,41,42,43,44,45,46,47,12,0]));
    check($calls===3&&$r[0]===$r[10]&&$r[1]['quote']['logistics']==='30.01');
    check($r[0]['quote']['tariff_detail']['low']===2790&&$r[0]['quote']['tariff_detail']['high']===3101);
    check($r[0]['quote']['tariff_detail']['services']['SORTING']['count']===3);
    foreach([2,3,4,5,6,7,8,9,11] as $i)check(isset($r[$i]['note']));
    reject(fn()=>cm_tariff_batch('ym',0,'2',array_fill(0,101,$v)));
    $ids=array_column(q_all('SELECT id FROM products ORDER BY id LIMIT 110'),'id');
    $id=$ids[0];
    q('DELETE FROM cm_rateload');q('DELETE FROM cm_rate_lock');
    $calc=cm_fin_estimate(['id'=>$id,'auto_rate'=>1]+$v,'QA');
    check($calc['fees']['logistics']==='31.01'&&$calc['fees']['tariff_detail']['basis']===50001);
    $read=fn($n)=>json_decode(q_val("SELECT fees FROM cm_price WHERE channel='ym.0' AND product=?",[$n]),true);
    $rule=fn($n)=>q_one("SELECT * FROM cm_rateload WHERE channel='ym.0' AND product=?",[$n]);
    $totals=cm_tariff_buckets($calc['fees'],2,100002);
    check($totals===['commission'=>2400,'acquiring'=>1400,'other'=>2402]);
    reject(fn()=>cm_tariff_buckets($calc['fees'],2,100001));
    foreach([50001,50002] as $price){
        $order=q_ins('cm_order',['market'=>'ym','shop'=>0,'state'=>'done','remote'=>'TEST_MKT_FEES_'.$price,'delivery'=>'market',
            'address'=>'','payment'=>'external','method'=>'market','subtotal'=>2*$price,'total'=>2*$price,'version'=>1,'updated'=>time(),'created'=>time()]);
        q_ins('cm_line',['product'=>$id,'sku'=>'QA-FEES','title'=>'Проверка тарифа','qty'=>2,'price'=>$price,'sale'=>$order]);
        $sale=cm_fin_sale($order);
        if($price===50001){
            foreach($totals as $k=>$n)check($sale['expected'][$k]===$n);
            check($sale['expected']['shipping']===0);
        }else check($sale['basis']==='incomplete'&&$sale['profit']===null);
    }
    $n0=$calls;
    reject(fn()=>cm_fin_estimate(['id'=>$id,'category'=>405]+$v,'QA'));
    reject(fn()=>cm_fin_estimate(['id'=>$id,'manual_rates'=>1,'auto_rate'=>1]+$v,'QA'));
    reject(fn()=>cm_fin_estimate(['id'=>$id,'calc_rev'=>'outdated','auto_rate'=>1]+$v,'QA'));
    check($calls===$n0);
    $now=time()+87000;
    $fees=$read($id);
    check($rule($id)['next_try']>$now-5000&&$rule($id)['cycle']==='2');
    foreach(array_slice($ids,1) as $j=>$pid){
        $x=['category'=>(string)($j+150)]+$fees;
        cm_fin_store($pid,'ym.0',$x,'QA','Условия');
        q('INSERT INTO cm_rateload(product,channel,next_try,cycle,stamp) VALUES(?,?,?,?,?)',[$pid,'ym.0',$rule($id)['next_try'],'2',$rule($id)['stamp']]);
    }
    $before=(int)q_val('SELECT count(*) FROM cm_price_log');
    check(cm_tariff_cycle($now)===100&&$calls===$n0+1);
    check(cm_tariff_cycle($now+1)===0&&cm_tariff_cycle($now+60)===10&&$calls===$n0+2);
    check((int)q_val('SELECT count(*) FROM cm_price_log')===$before+109);
    foreach($ids as $j=>$pid){
        check($read($pid)['tariff_at']===($j<100?$now:$now+60));
        check($read($pid)['logistics']===cm_decimal(1901+100*($j===0?12:$j+149)));
        check($rule($pid)['note']===''&&$rule($pid)['paused']===0);
    }
    q('DELETE FROM cm_rateload WHERE product NOT IN (?,?,?)',array_slice($ids,0,3));
    $cfg['http']=static function(){throw new CmServiceWait(1250,429);};
    $n=$now+86401;
    check(cm_tariff_cycle($n)===0&&$rule($id)['next_try']===$n+1250&&$rule($id)['paused']===0);
    check($read($id)['tariff_at']===$now&&cm_tariff_cycle($n+1100)===0);
    $cfg['http']=static function(){cm_http_result(422,true,0);};
    $n+=1251;
    check(cm_tariff_cycle($n)===0&&$rule($id)['batch_size']===1&&$rule($id)['next_try']===$n+90);
    $cfg['http']=static function($a,$b,$c,$body)use($id,$read){
        check(count($body['offers'])===1);
        $of=$body['offers'][0];
        if($of['categoryId']===150)cm_http_result(422,true,0);
        if($of['categoryId']===12)cm_fin_store($id,'ym.0',['cost'=>'660.00']+$read($id),'QA','Изменение закупки');
        return ['result'=>['offers'=>[['offer'=>$of,'tariffs'=>[['type'=>'FEE','amount'=>7]]]]]];
    };
    check(cm_tariff_cycle($n+90)===0);
    check($read($id)['cost']==='660.00'&&$read($id)['logistics']==='31.01');
    check(cm_tariff_cycle($n+110)===1);
    check(cm_tariff_cycle($n+130)===0&&$rule($ids[1])['paused']===1);
    check(cm_tariff_cycle($n+432)===1&&$read($ids[2])['logistics']==='7.00');
    $cfg['channels']['ym.0']['campaign']=201;
    check(cm_tariff_cycle($n+90000)===0&&$rule($id)['paused']===1);
    check($read($id)['logistics']==='7.00');
    $cfg['channels']['ym.0']=['campaign'=>200]; // Isolate from the catalogue publication test's category 123.
    $manual=cm_fin_estimate(['id'=>$id,'manual_rates'=>1,'commission'=>11]+$v,'QA');
    check(!$rule($id)&&!isset($manual['fees']['tariff_at'])&&!isset($manual['fees']['tariff_detail']));
    $GLOBALS['avtom_admin_user']=['role'=>'owner','id'=>1,'name'=>'QA'];
    $cfg['channels']['wb.0']['categories']=[cm_item($id)['category_id']=>['category'=>12]];
    $ids=array_slice($ids,0,5);
    foreach($ids as $n=>$pid){
        if($n<4)cm_fin_store($pid,'wb.0',['cost'=>'120.00','category'=>$n?(string)($n+12):''],'QA','Условия');
        else q("DELETE FROM cm_price WHERE channel='wb.0' AND product=?",[$pid]);
    }
    $proposal=['task'=>'rates_review','channel'=>'wb.0','ids'=>array_fill_keys($ids,1),'rate_mode'=>'once'];
    $btn=cm_rate_action($proposal,'test');
    check(isset($btn['rates']['ready'][$id],$btn['rates']['skip'][$ids[4]]));
    check(!isset($btn['rates']['stamp']));
    $before=count($btn['rates']['ready']);
    cm_fin_store($id,'wb.0',['cost'=>'130.00','category'=>'12'],'QA','Обновление');
    $apply=['task'=>'rates_apply','confirm'=>1,'rate_key'=>$btn['rate_key']];
    reject(fn()=>cm_rate_action(['rate_key'=>'x']+$apply,'test'));
    cm_rate_action($apply,'test');
    reject(fn()=>cm_rate_action($apply,'test'));
    check(q_val("SELECT count(*) FROM cm_rateload WHERE channel='wb.0'")===$before-1);
    q("DELETE FROM cm_rateload");
    q('DELETE FROM cm_rate_lock');
    $cfg['http']=static fn()=>['report'=>[['subjectID'=>12,'kgvpMarketplace'=>'14.25']]];
    foreach(['once','daily','off'] as $mode){
        $button=cm_rate_action(['rate_mode'=>$mode,'ids'=>[$id=>1]]+$proposal,'QA');
        check(count($button['rates']['ready'])===1);
        cm_rate_action(['rate_key'=>$button['rate_key']]+$apply,'QA');
        check(count(cm_rate_names([$id],'wb.0'))===($mode==='off'?0:1));
        if($mode==='off')continue;
        check(cm_tariff_cycle(time()+($mode==='once'?1:100))===1);
        check(count(cm_rate_names([$id],'wb.0'))===($mode==='once'?0:1));
    }
    check(json_decode(q_val("SELECT fees FROM cm_price WHERE product=? AND channel='wb.0'",[$id]),true)['commission']==='14.25');
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_rate_action($proposal,'QA'));
}finally{
    $_SESSION=$session;$GLOBALS['avtom_admin_user']=$staff;
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$cfg0;
}
