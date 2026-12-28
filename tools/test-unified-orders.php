<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/unified_orders.php';
require_once APP_DIR.'/commerce/forms.php';
$staff=$GLOBALS['avtom_admin_user']??null;
$savedGet=$_GET;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_unified_orders([]));
    reject(static function(){$_GET=['unified'=>1];require APP_DIR.'/commerce/admin_orders.php';});
    check(cm_unified_back(['timeline'=>['q'=>'a']],'store',1)==='');
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $day=cm_fin_date('2041-04-11');
    $period=['from'=>'2041-04-11','to'=>'2041-04-11'];
    $view=static fn($a=[])=>cm_unified_orders($a+$period);
    $rows=static fn($a=[])=>$view($a)['rows'];
    foreach([['from'=>'2041-04-12'],['status'=>'___'],['q'=>['x']],['channel'=>'wb.9999999'],['page'=>'0'],['origin'=>'FBS'],['to'=>'2041-02-29']] as $invalid){
        reject(fn()=>$view($invalid));
    }
    $pid=(int)q_val('SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1');
    $seller=static function(string $market,string $remote,int $created,string $state='new',int $shop=0)use($pid){
        $sale=q_ins('cm_order',compact('market','state','shop','remote','created')+[
            'payment'=>$market==='site'?'pending':'external','method'=>'market','delivery'=>'market','version'=>1,'subtotal'=>30000,'total'=>30000,
            'address'=>'DO_NOT_SHOW_UNIFIED','recipient'=>'DO_NOT_SHOW_UNIFIED','phone'=>'+71111110000','updated'=>$created]);
        foreach([1,2] as $n){
            q_ins('cm_line',compact('sale')+['product'=>$pid,'sku'=>'ДЕТ/0'.$n,'title'=>'Тест','qty'=>$n,'price'=>10000]);
        }
        return $sale;
    };
    $mp=static function(string $market,string $remote,int $created,string $state='delivered',int $shop=0,string $parent='',$total=5700){
        $sale=q_ins('cm_fbo',compact('market','remote','created','state','shop','total')+['status'=>'DO_NOT_SHOW_UNIFIED','qty'=>2,'revision'=>1,
            'parent_no'=>$parent,'issue'=>'','warehouse'=>'DO_NOT_SHOW_UNIFIED','updated'=>$created,'source'=>$market==='wb'?null:'{}']);
        foreach(['АРТ-A','АРТ-Б'] as $article){
            q_ins('cm_fbo_line',compact('sale','article')+['remote'=>'MP-001','catalog_id'=>'fixture','title'=>'Тест','qty'=>1,'amount'=>null]);
        }
        return $sale;
    };
    $site=$seller('site','DO_NOT_SHOW_UNIFIED',$day,'done');
    $local=$seller('ozon','OZ-443',$day+5,'packed');
    $seller('avito','AV-10',$day+6,'cancelled');
    $seller('site','DO_NOT_SHOW_NEXT',$day+86400);
    $mp('ozon','P0',$day-1);
    $mp('ozon','P1',$day+7,'processing',0,'ORDER');
    $mp('ozon','P2',$day+10,'shipping',0,'ORDER');
    $mp('ym','P1',$day+86399,'partial',0,'',null);
    $mp('wb','<test>',$day+3,'returned');
    $changes=q_val('SELECT total_changes()');
    $latest=$rows();
    check(count($latest)===7&&$latest[0]['market']==='ym'&&$latest[6]['id']===$site);
    check($latest[0]['total']===null&&$latest[0]['issue']&&$latest[5]['proxy']);
    check(!str_contains(cm_json($latest),'DO_NOT_SHOW_UNIFIED')&&!str_contains(cm_json($latest),'+71111110000'));
    check(count($rows(['origin'=>'store']))===3&&count($rows(['origin'=>'platform']))===4);
    check(count($rows(['origin'=>'wb']))===1&&count($rows(['origin'=>'ym']))===1);
    check(count($rows(['channel'=>'ozon.0']))===3&&count($rows(['origin'=>'ozon']))===2);
    check(count($rows(['status'=>'work']))===2&&count($rows(['status'=>'received']))===1);
    check(count($rows(['status'=>'returns']))===2&&count($rows(['status'=>'check']))===1);
    check(count($rows(['status'=>'shipping']))===1&&count($rows(['status'=>'cancelled']))===1);
    check(count($rows(['q'=>'арт-б']))===4&&count($rows(['q'=>'MP-001']))===4);
    check(count($rows(['q'=>'ORDER']))===2&&count($rows(['q'=>'P1']))===2);
    check($rows(['q'=>'P1','channel'=>'ozon.0'])[0]['parent_no']==='ORDER');
    check(count($rows(['q'=>'дет/02']))===3&&$rows(['q'=>'№'.$local])[0]['units']===3);
    check($rows(['q'=>'DO_NOT_SHOW_UNIFIED'])===[]&&$rows(['q'=>'00'.$site])===[]);
    check($rows(['q'=>'%'])===[]&&$rows(['q'=>'1e0'])===[]);
    check($rows(['q'=>cm_item($pid)['sku']])[0]['id']>0);
    check($rows(['channel'=>'site.0','origin'=>'platform'])===[]);
    check(q_val('SELECT total_changes()')===$changes);
    // Only open or completed claims belong to the returns filter. The reason stays in the detail view.
    $claim=q_ins('cm_return',['sale'=>$site,'line'=>q_val('SELECT min(id) FROM cm_line WHERE sale=?',[$site]),'qty'=>1,
        'created'=>$day,'updated'=>$day,'reason'=>'DO_NOT_SHOW_UNIFIED','state'=>'rejected']);
    $claims=static fn()=>$rows(['channel'=>'site.0','status'=>'returns']);
    check(!$claims());
    q_upd('cm_return',['state'=>'new'],$claim);
    check($claims()[0]['claim']===2);
    q_upd('cm_return',['state'=>'closed'],$claim);
    check($claims()[0]['claim']===1);
    // Historic collisions refer to the exact seller + posting only, never to an entire parent order.
    $conflict=$mp('ozon','OZ-443',$day+25,'shipping',0,'OZ-PARENT');
    $mp('ozon','OZ-443',$day+8,'shipping',1);
    $dupe=$rows(['q'=>'OZ-443']);
    check(count($dupe)===2&&$dupe[0]['shop']===1&&!$dupe[0]['twin']&&$dupe[1]['twin']===$conflict);
    check($rows(['q'=>'OZ-PARENT'])[0]['twin']===$local);
    check($rows(['q'=>'OZ-443','channel'=>'ozon.0','status'=>'shipping'])[0]['twin']===$local);
    check($rows(['q'=>'OZ-443','origin'=>'ozon','channel'=>'ozon.0'])[0]['twin']===$local);
    check($rows(['status'=>'check','channel'=>'ozon.0'])[0]['id']===$local);
    $ws=$seller('wb','WB-task-9',$day+500);
    $mp('wb','WB-task-9',$day+10);
    check(count($rows(['q'=>'WB-task-9']))===2);
    q_ins('cm_report_link',['sale'=>$ws,'channel'=>'wb.0','external'=>'WB-full-9']);
    $wf=$mp('wb','WB-full-9',$day+35);
    check(count($rows(['q'=>'WB-full-9']))===1&&$rows(['q'=>'WB-full-9'])[0]['twin']===$wf);
    check($rows(['q'=>'WB-full-9','origin'=>'platform'])[0]['twin']===$ws);
    $html=static function(array $v):string{
        $_GET=$v;
        ob_start();
        try{require APP_DIR.'/commerce/admin_unified_orders.php';return ob_get_contents();}
        finally{ob_end_clean();}
    };
    $changes=q_val('SELECT total_changes()');
    $out=$html($period);
    check(str_contains($out,'&lt;test&gt;')&&!str_contains($out,'<test>')&&!str_contains($out,'DO_NOT_SHOW'));
    check(str_contains($out,'Возврат завершён')&&str_contains($out,'Отправление №OZ-443'));
    check(str_contains($out,'Сверить запись площадки')&&str_contains($out,'Дата операции WB'));
    check(str_contains($out,'/admin/commerce/fbo?id=')&&str_contains($out,'/admin/commerce/orders?id='));
    check(!str_contains($out,'method="post"')&&!str_contains($out,'+71111110000'));
    check(str_contains($html(['q'=>'"><a>']+$period),'&quot;&gt;&lt;a&gt;'));
    check(str_contains($html(['page'=>'-1']),'Сбросить фильтры'));
    $back=cm_unified_back(['timeline'=>['q'=>'零','page'=>'2','other'=>'DO_NOT_SHOW']],'store',$local);
    check(str_contains($back,'page=2#store-'.$local)&&!str_contains($back,'DO_NOT_SHOW'));
    check(q_val('SELECT total_changes()')===$changes);
    // Same-second rows and overlapping internal primary keys retain a deterministic page boundary.
    for($i=0;$i<24;$i++){
        $seller('ym','LOCAL-'.$i,$day+15);
        $mp('ym','PLATFORM-'.$i,$day+15);
    }
    $before=q_val('SELECT total_changes()');
    $v=$view();$v2=$view(['page'=>2]);
    $merged=array_merge($v['rows'],$v2['rows']);
    check($v['next']&&!$v2['next']&&count($v['rows'])===40&&count($merged)===58);
    check(count(array_unique(array_map(fn($r)=>$r['origin'].'-'.$r['id'],$merged)))===58);
    check($view()===$v&&$view(['page'=>2])===$v2);
    check(str_contains($html($period),'Следующие заказы')&&str_contains($html(['page'=>2]+$period),'Предыдущие заказы'));
    check(str_contains($html(['page'=>5]+$period),'К первой странице'));
    check(q_val('SELECT total_changes()')===$before);
}finally{
    db()->rollBack();
    $_GET=$savedGet;
    $GLOBALS['avtom_admin_user']=$staff;
}
