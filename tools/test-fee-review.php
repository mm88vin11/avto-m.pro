<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||function_exists('curl_init'))exit(2);
$cfg=&$GLOBALS['CFG']['commerce'];
$original=$cfg;
$settings=$GLOBALS['avtom_settings_cache']??[];
db()->beginTransaction();
try{
    $cfg['channels']['ym.0']=['campaign'=>200];
    $cfg['channels']['ozon.0']=[];$cfg['channels']['wb.0']=[];
    $keys=['wb_token'=>'test','ymarket_token'=>'test','ymarket_business_id'=>678,'ozon_client_id'=>'1','ozon_api_key'=>'test'];
    setting_save('mp_api',$keys);
    $id=q_val('SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1 OFFSET 92');
    cm_stock($id,20,0,50001,'QA');
    q('DELETE FROM cm_rateload');q('DELETE FROM cm_rate_lock');
    $v=['id'=>$id,'channel'=>'ym.0','category'=>'12','price'=>'500.01','weight'=>2159,'length'=>'20,5','width'=>12,'height'=>9,
        'payout'=>'2','tax'=>6,'cost'=>300,'target'=>12,'task'=>'tariff','auto_rate'=>1];
    $calls=0;$hook=null;
    $cfg['http']=static function($method,$url,$headers,$request)use(&$calls,&$hook){
        $calls++;
        if($hook)$hook();
        check(str_ends_with($url,'/v2/tariffs/calculate'));
        return ['result'=>['offers'=>[['offer'=>$request['offers'][0],'tariffs'=>[['type'=>'FEE','amount'=>'20.00']]]]]];
    };
    $view=static fn()=>cm_fin_one($id,'ym.0');
    $rev=static fn()=>cm_fin_revision($view(),'ym.0');
    $rotate=static fn()=>q('UPDATE settings SET value=? WHERE key=?',[cm_json(['ymarket_token'=>'updated']+$keys),'mp_api']);
    $hook=$rotate;
    reject(fn()=>cm_fin_estimate($v,'QA'));
    check(!$view()['fees']&&!cm_rate_names([$id],'ym.0'),'seller changed during request');
    $hook=null;
    setting_save('mp_api',$keys);
    setting_save('mp_prices.'.$id,['ymarket'=>['kind'=>'verified','current'=>500.01]]);
    $saved=cm_fin_estimate(['calc_rev'=>$rev()]+$v,'QA');
    $r=$view();
    check($r['current']===50001&&$r['status']==='good'&&$r['calc']['profit']===15000,'tax on gross amount after tariff import');
    check($saved['fees']['tax']==='6.00'&&$saved['fees']['commission']==='0.00');
    check(q_val('SELECT safe_price FROM cm_price_day WHERE product=? AND channel=?',[$id,'ym.0'])===null,'unquoted recommendation withheld');
    $params=cm_plan_read(['quantity'=>2,'scenario_price'=>'500.01']);
    $plan=cm_plan_sale($r,$params);
    check(!$plan['sensitive']&&$plan['maxPct']===null&&$plan['required']===null);
    unset($r['fees']['market']); // Quotes scheduled from older group settings only had tariff_detail.market.
    $probe=cm_plan_sale($r,['discount'=>100]+$params);
    check($probe['net']===49500&&$probe['sensitive']&&$probe['maxPct']===null);
    $before=$rev();$n=$calls;
    q('UPDATE cm_rateload SET paused=1 WHERE product=?',[$id]);
    reject(fn()=>cm_fin_estimate(['calc_rev'=>$before]+$v,'QA'));
    check($calls===$n,'refuse changed schedule before API');
    q('UPDATE cm_rateload SET paused=0 WHERE product=?',[$id]);
    $hook=static fn()=>setting_save('mp_prices.'.$id,['ymarket'=>['kind'=>'verified','current'=>499]]);
    reject(fn()=>cm_fin_estimate(['cost'=>109]+$v,'QA'));
    $hook=null;
    check($view()['status']==='stale'&&$view()['calc']===null&&$view()['fees']['cost']==='300.00','price changed during request');
    setting_save('mp_prices.'.$id,['ymarket'=>['kind'=>'verified','current'=>500.01]]);
    $rotate();
    check($view()['status']==='stale'&&$view()['calc']===null,'detached quote hidden');
    setting_save('mp_api',$keys);
    check($view()['status']==='good');
    $expired=['tariff_at'=>time()-172801]+$saved['fees'];
    cm_fin_store($id,'ym.0',$expired,'QA','Тест');
    check($view()['status']==='stale'&&$view()['calc']===null&&str_contains($view()['reason'],'суток'));
    reject(fn()=>cm_plan_sale($view(),$params));
    $hook=$rotate;
    check(cm_tariff_cycle(time()+87000)===0&&cm_rate_names([$id],'ym.0')[$id]['paused']===1,'scheduled switch');
    check($view()['fees']===$expired);
    $hook=null;
    setting_save('mp_api',$keys);
    $supplier=cm_supplier(['name'=>'Проверка закупки','tiers'=>'0=10','delay'=>1,'visible'=>0]);
    $part=cm_offer($supplier,['brand'=>'QA','sku'=>'RC-FEE-1','title'=>'Фильтр','cost'=>150,'qty'=>10,'days'=>1]);
    cm_part($id,$part,2);
    $withParts=$view()['fees'];
    $prior=$rev();
    $hook=static fn()=>q('UPDATE cm_offer SET cost=cost+1 WHERE id=?',[$part]);
    reject(fn()=>cm_fin_estimate(['calc_rev'=>$prior]+$v,'QA'));
    check($view()['cost']===30002&&$view()['fees']===$withParts,'supplier changed while API was calculating');
    $hook=null;
    $prior=$rev();
    q('UPDATE cm_offer SET qty=qty-1 WHERE id=?',[$part]);
    check($rev()===$prior,'warehouse movements alone do not invalidate a tariff');
    cm_part($id,$part,0);
    $cfg['channels']['wb.0']['categories']=[cm_item($id)['category_id']=>['category'=>12]];
    $n=$calls;
    reject(fn()=>cm_fin_estimate(['channel'=>'wb.0','category'=>13]+$v,'QA'));
    cm_link($id,'ozon',0,'012','300',false);
    reject(fn()=>cm_fin_estimate(['channel'=>'ozon.0','offer'=>'12']+$v,'QA'));
    check($calls===$n,'unrelated category or seller SKU never queried');
    $ozon=['offer_id'=>'012','commissions'=>['sales_percent_fbs'=>5,'fbs_direct_flow_trans_max_amount'=>20,'fbs_deliv_to_customer_amount'=>5],
        'price'=>['price'=>'490.00','currency_code'=>'RUB']];
    $f=cm_tariff_quote('ozon',$ozon);
    check(cm_tariff_basis($f)===49000&&cm_tariff_buckets($f,2,98000)['shipping']===5000);
    reject(fn()=>cm_tariff_buckets($f,2,97999));
    reject(fn()=>cm_tariff_quote('ozon',['price'=>['price'=>490,'currency_code'=>'USD']]+$ozon));
    // A trial discount must not cause an unverified winner to replace a known one.
    cm_fin_store($id,'ym.0',$saved['fees'],'QA','Проверка');
    cm_fin_store($id,'site.0',['cost'=>'400.00','target'=>'10.00'],'QA','Проверка');
    $comp=cm_plan_matrix($id,'ym.0',$params);
    check($comp['best']===['ym.0']);
    $comp=cm_plan_matrix($id,'ym.0',['discount'=>100]+$params);
    check(!$comp['best']&&$comp['result']['ym.0']['calc']['sensitive']);
    $r=['cost'=>5021,'current'=>8000,'fees'=>['commission'=>20,'target'=>17],'status'=>'good','stale'=>false,'median'=>null];
    foreach([0,35,36,37,38] as $discount){
        $trial=cm_plan_sale($r,['discount'=>$discount,'price'=>8000]+$params);
        check($trial['maxPct']===35,'maximum contiguous discount from the original price');
        check($trial['unitMeets']===in_array($discount,[0,35,37],true));
    }
}finally{
    db()->rollBack();
    $cfg=$original;$GLOBALS['avtom_settings_cache']=$settings;
    unset($GLOBALS['cm_conn_cache']);
}
