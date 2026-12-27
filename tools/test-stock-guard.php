<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/stock_guard_admin.php';
$save=$GLOBALS['CFG']['commerce'];$oldUser=$GLOBALS['avtom_admin_user']??null;
$oldSession=$_SESSION??[];$oldGet=$_GET;
db()->beginTransaction();
try{
    $owner=['role'=>'owner','name'=>'Проверка','id'=>1];$actor='Проверка · №1';
    $GLOBALS['avtom_admin_user']=$owner;
    $_SESSION=['csrf'=>'test'];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['test'=>true,'network'=>false,'mail'=>false,'channels'=>[
       'wb.0'=>['stock'=>true,'warehouse'=>13,'order'=>true,'since'=>time()-5000],
       'ozon.0'=>['stock'=>true,'warehouse'=>24,'order'=>true,'since'=>time()-5000]]];
    $keys=['wb_token'=>'demo-A','ozon_api_key'=>'dummy','ozon_client_id'=>'111'];
    setting_save('mp_api',$keys);
    q("DELETE FROM cm_sync WHERE name IN('wb.0.order','ozon.0.order')");
    $sp=cm_supplier(['name'=>'Проверка защиты склада','delay'=>0,'tiers'=>'0=0']);
    $make=function($sku,$qty)use($sp){
        $p=cm_product_draft(cm_offer($sp,['sku'=>$sku,'brand'=>'Пример','qty'=>18,'cost'=>39,'days'=>1,'title'=>'Товар '.$sku]));
        q_upd('products',['published'=>1],$p);
        cm_stock($p,$qty,0,500,'QA');
        return $p;
    };
    $a=$make('GUARD-A',12);$kit=$make('GUARD-K1',0);$other=$make('GUARD-K2',0);
    foreach([$kit=>2,$other=>3] as $id=>$units){
        $plan=cm_package_action(['id'=>$id,'revision'=>cm_package_card($id)['revision'],'mode'=>'assemble','task'=>'package_preview',
            'parts'=>[['sku'=>'GUARD-A','units'=>$units]]],$actor);
        cm_package_action(['task'=>'package_apply','token'=>$plan['token'],'confirm'=>'1'],$actor);
    }
    cm_link($kit,'wb',0,'31911','13',true);cm_link($kit,'ozon',0,'kit-one','24',true);
    cm_link($other,'wb',0,'31912','13',true);cm_link($a,'ozon',0,'solo','24',true);
    $read=fn()=>array_column(q_all('SELECT product,qty FROM cm_sale_stock WHERE product IN(?,?,?) ORDER BY product',[$a,$kit,$other]),'qty');
    $job=fn($pid,$market)=>json_decode(q_val('SELECT j.payload FROM cm_job j JOIN cm_link l ON l.id=json_extract(j.payload,"$.link")
        WHERE l.product=? AND l.market=? AND j.kind="stock" ORDER BY j.id DESC LIMIT 1',[$pid,$market]),true);
    $customer=q_ins('cm_customer',['name'=>'Проверка','password'=>'-','email'=>'guard@example.invalid','created'=>time(),'verified'=>1]);
    $in=['items'=>[['id'=>$a,'qty'=>1],['id'=>$kit,'qty'=>1],['id'=>$other,'qty'=>1]]];
    $order=cm_checkout($customer,$in,cm_id(),hash('sha256',cm_json(cm_quote($customer,$in))));
    check($read()===[6,3,2]);
    $obsolete=$job($kit,'wb');
    cm_state($order,'cancelled','QA');
    check($read()===[12,6,4]&&!cm_stock_send($obsolete));
    $wb=$job($kit,'wb');$wb2=$job($other,'wb');$oz=$job($kit,'ozon');
    $writes=[];$race='';$page=0;
    $cfg['http']=function($method,$url,$headers,$data)use($a,&$writes,&$race,&$page,$keys){
        if(str_contains($url,'/api/v3/orders?'))return ['orders'=>[],'next'=>0];
        if(str_contains($url,'/v4/posting/fbs/list'))return ['postings'=>[],'has_next'=>$page===1,'cursor'=>'next'];
        if(str_contains($url,'/api/v3/stocks/')){$writes[]=$data['stocks'][0]['amount'];return [];}
        if(str_contains($url,'/v3/product/info/list')){
            if($race==='order')cm_move($a,-10,'Конкурирующий заказ','QA');
            if($race==='key')setting_save('mp_api',['ozon_client_id'=>'222']+$keys);
            if($race==='off')$GLOBALS['CFG']['commerce']['channels']['ozon.0']['stock']=false;
            return ['items'=>[['offer_id'=>'kit-one','id'=>8347]]];
        }
        if(str_contains($url,'/v2/products/stocks')){
            $writes[]=$data['stocks'][0]['stock'];
            return ['result'=>[['product_id'=>8347,'warehouse_id'=>24,'updated'=>true]]];
        }
        throw new Exception('Неожиданный запрос теста');
    };
    $render=static function($v,$result=[]){
        ob_start();try{cm_stock_guard_page($v,$result);return ob_get_contents();}finally{ob_end_clean();}
    };
    $preview=fn($v)=>cm_admin_action(['task'=>'stock_guard_preview']+$v,$actor);
    $apply=fn($p,$ok='1')=>cm_admin_action(['task'=>'stock_guard_apply','token'=>$p['token'],'confirm'=>$ok],$actor);
    $policy=fn($min)=>$preview(['type'=>'policy','product'=>$a,'minutes'=>$min]);
    $account=['channel'=>'wb.0','type'=>'account','ids'=>[$wb['link']=>1,$wb2['link']=>1]];
    check(str_contains($render(['sku'=>'GUARD-A']),'может не хватить на 36 шт.'));
    check(str_contains($render(['sku'=>'GUARD-K1']),'GUARD-A'));
    check(str_contains($render([]),'Возможна перепродажа'));
    reject(fn()=>$preview($account));
    reject(fn()=>cm_stock_send(array_diff_key($wb,['account'=>true])));
    setting_save('mp_api',['wb_token'=>'demo-B']+$keys);
    reject(fn()=>cm_stock_send($wb));
    check(!$writes&&str_contains($render(['channel'=>'wb.0']),'Проверить выбранные'));
    reject(fn()=>$preview(['channel'=>'ozon.0']+$account));
    reject(fn()=>$preview(['ids'=>[$wb['link']=>5]]+$account));
    $GLOBALS['avtom_admin_user']=['id'=>2,'name'=>'Сотрудник','role'=>'manager','permissions'=>'["commerce"]'];
    reject(fn()=>$preview($account));reject(fn()=>$policy(15));reject(fn()=>$render([]));
    $GLOBALS['avtom_admin_user']=$owner;
    $p=$preview($account);
    check(str_contains($render([],$p),'GUARD-K1')&&!str_contains($render([],$p),'demo-B'));
    reject(fn()=>$apply($p,0));
    $p=$preview($account);
    setting_save('mp_api',['wb_token'=>'demo-C']+$keys);
    reject(fn()=>$apply($p));
    $p=$preview($account);
    $apply($p);reject(fn()=>$apply($p));
    reject(fn()=>cm_stock_send($wb));check(!$writes);
    check(str_contains($render(['channel'=>'wb.0']),'Подтверждено'));
    $keys=['wb_token'=>'demo-C']+$keys;
    $race='key';check(!cm_stock_send($oz)&&!$writes);
    setting_save('mp_api',$keys);
    $race='off';reject(fn()=>cm_stock_send($oz));check(!$writes);
    $cfg['channels']['ozon.0']['stock']=true;
    $race='order';check(!cm_stock_send($oz)&&!$writes&&$read()===[2,1,0]);
    $race='';$fresh=$job($kit,'ozon');
    check(cm_stock_send($fresh)&&$writes===[1]);
    check(cm_stock_guard_model($a)['committed']===2);
    reject(fn()=>$policy(45));
    reject(fn()=>$preview(['type'=>'policy','product'=>$kit,'minutes'=>15]));
    $p=$policy(15);$_SESSION['cm_stock_guard']['expires']=time()-1;
    reject(fn()=>$apply($p));
    $p=$policy(15);cm_move($a,10,'Отмена','QA');
    reject(fn()=>$apply($p));
    $apply($policy(15));$j=$job($kit,'wb');
    check(cm_stock_guard_model($a)['minutes']===15);
    reject(fn()=>cm_stock_send($j));check($writes===[1]);
    $page=1;
    cm_pull('wb',0,'order');cm_pull('ozon',0,'order');
    reject(fn()=>cm_stock_send($j));
    $page=2;cm_pull('ozon',0,'order');
    check(!cm_stock_guard_model($a)['reasons']);
    check(cm_stock_send($j)&&$writes===[1,6]);
    q("UPDATE cm_stock_stream SET checked=? WHERE name='ozon.0.order'",[time()-901]);
    reject(fn()=>cm_stock_send($j));
    cm_pull('ozon',0,'order');
    q("UPDATE cm_sync SET error='Ошибка' WHERE name='ozon.0.order'");
    reject(fn()=>cm_stock_send($j));
    cm_pull('ozon',0,'order');
    $cfg['channels']['ozon.0']['order']=false;
    reject(fn()=>cm_stock_send($j));
    $cfg['channels']['ozon.0']['order']=true;
    cm_queue('order','order:guard:review',['market'=>'ozon','shop'=>0,'event'=>['items'=>[['remote'=>'solo']]]]);
    check(cm_stock_guard_model($a)['review']>0);
    reject(fn()=>cm_stock_send($j));
    cm_move($a,-12,'Все продано','QA');
    check(cm_stock_send($job($kit,'wb'))&&$writes===[1,6,0]);
    cm_move($a,6,'Поставка','QA');
    $apply($policy(0));
    check(cm_stock_send($job($other,'wb'))&&$writes===[1,6,0,2]);
}finally{
    db()->rollBack();$GLOBALS['CFG']['commerce']=$save;$GLOBALS['avtom_admin_user']=$oldUser;
    $_SESSION=$oldSession;$_GET=$oldGet;
    unset($GLOBALS['avtom_settings_cache']['mp_api'],$GLOBALS['cm_conn_cache']);
}
