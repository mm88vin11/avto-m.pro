<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$cfg0=$GLOBALS['CFG']['commerce'];$staff=$GLOBALS['avtom_admin_user']??null;$get=$_GET;
db()->beginTransaction();
try{
    $now=time();$yesterday=date('Y-m-d',$now-86400);$day=strtotime($yesterday);
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg['channels']['ym.0']['campaign']=200;$cfg['channels']['ym.0']['accruals']=true;
    $cfg['channels']['wb.0']['accruals']=true;
    $cfg['http']=static function(){throw new LogicException('No HTTP requests expected');};
    $form=['task'=>'watch_save','days'=>14,'lag'=>0,'every_days'=>7,'hour'=>21,'rev'=>0,'confirm'=>1,'channel'=>'ym.0'];
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_watch_change($form,'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner','id'=>1,'name'=>'QA'];
    foreach(['days'=>5,'lag'=>-1,'hour'=>24,'channel'=>'avito.0','every_days'=>2,'confirm'=>0,'rev'=>2] as $k=>$v){
        reject(fn()=>cm_watch_change([$k=>$v]+$form,'QA'));
    }
    check(cm_watch_period(strtotime('2028-03-01'),5,0)===['from'=>'2028-02-25','to'=>'2028-02-29']);
    check(cm_watch_period(strtotime('2027-01-02'),7,1)===['from'=>'2026-12-25','to'=>'2026-12-31']);
    $result=cm_admin_action($form,'QA');
    check(str_contains($result['redirect'],'schedule=ym.0'));
    $rule=fn()=>q_one("SELECT * FROM cm_charge_schedule WHERE channel='ym.0'");
    check($rule()['next']>$now&&$rule()['enabled']===1);
    reject(fn()=>cm_watch_change($form,'QA'));
    q("UPDATE cm_charge_schedule SET next=? WHERE channel='ym.0'",[$now-1]);
    q("UPDATE cm_charge_run SET state='cancelled',created=? WHERE channel='ym.0'",[$now-120]);
    $cfg['network']=false;
    check(cm_watch_cycle()===0&&$rule()['next']===$now-1);
    $product=$GLOBALS['pid'];$price=100000;
    cm_fin_store($product,'ym.0',['cost'=>'500','commission'=>'15','logistics'=>'100','tax'=>'6'],'QA','test');
    $orders=[];
    for($i=0;$i<164;++$i){
        $ref='test_watch_'.$i;
        $sale=q_ins('cm_order',['market'=>'ym','shop'=>0,'state'=>$i===11?'shipped':'done','remote'=>$ref,'delivery'=>'market',
            'address'=>'','payment'=>'external','method'=>'market','subtotal'=>$price,'total'=>$price,'version'=>$day,'updated'=>$day,'created'=>$day]);
        q_ins('cm_line',['product'=>$product,'sku'=>'QA-WATCH','title'=>'Тестовая деталь','qty'=>1,'price'=>$price,'sale'=>$sale]);
        $orders[$sale]=$ref;
    }
    $cfg['network']=true;
    check(cm_watch_cycle()===1);
    $rid=(int)q_val("SELECT run FROM cm_charge_timed WHERE channel='ym.0'");
    $run=fn()=>q_one('SELECT * FROM cm_charge_run WHERE id=?',[$rid]);
    check($run()['state']==='queued'&&$run()['finish']===strtotime('today'));
    check(cm_watch_cycle()===0&&$rule()['next']>$now);
    cm_watch_guard($run());
    $cfg['channels']['ym.0']['campaign']=201;
    reject(fn()=>cm_watch_guard($run()));
    $cfg['channels']['ym.0']['campaign']=200;
    $work=q_val("SELECT COUNT(*) FROM cm_job");
    q("UPDATE cm_charge_schedule SET next=0 WHERE channel='ym.0'");
    check(cm_watch_cycle()===0&&q_val('SELECT count(*) FROM cm_job')===$work);
    $add=static function($ref,$i,$amount,$key,$part=0)use($rid,$yesterday){
        q_ins('cm_charge_row',['run'=>$rid]+cm_charge_row($ref,'charge'.$i,$part,$yesterday,'fee-'.$key,'Статья',$amount,$key));
    };
    foreach(array_values($orders) as $i=>$ref){
        $key=match($i){0=>'unknown',1=>'skip',default=>'commission'};
        $amount=match($i){2=>-1,3=>60000,4=>14000,5=>15000,default=>16000};
        $add($ref,$i,$amount,$key);
        if($i===6)$add($ref,$i,1,'unknown',1);
        if($i===7)$add($ref,$i,-1000,'commission',1);
    }
    $add('unknown-order',200,20000,'commission');
    reject(fn()=>cm_watch_totals($run(),[]));
    q("UPDATE cm_charge_run SET state='done' WHERE id=?",[$rid]);
    $summary=cm_watch_totals($run(),[]);
    check($summary['matches']===164&&count($summary['selected'])===30&&$summary['pages']===6);
    $counts=$summary['counts'];
    check($counts===['above'=>156,'below'=>1,'same'=>2,'missing'=>0,'manual'=>2,'credit'=>1,'info'=>1,'open'=>1],cm_json($counts));
    check($summary['compared']===159&&$summary['negative']===1);
    check($summary['extra']===155*1000+45000&&$summary['saved']===1000);
    check(cm_watch_totals($run(),['change'=>'credit'])['selected'][0]['delta']===null);
    check(cm_watch_totals($run(),['change'=>'same'])['selected'][0]['delta']===0);
    $cheaper=cm_watch_totals($run(),['change'=>'below'])['selected'][0];
    check($cheaper['planned']===15000&&$cheaper['impact']===$cheaper['current']+1000);
    check($cheaper['margin']==20);
    check(count(cm_watch_totals($run(),['page'=>6])['selected'])===14);
    reject(fn()=>cm_watch_totals($run(),['change'=>[]]));
    $render=static function($p){
        $_GET=$p;
        ob_start();require APP_DIR.'/commerce/admin_finance.php';return ob_get_clean();
    };
    check(str_contains($render(['report'=>$rid,'compare_fees'=>1]),'Скачать сверку CSV'));
    check(str_contains($render(['report'=>0,'schedule'=>'ym.0']),'Сохранить расписание'));
    check(q_val('SELECT COUNT(*) FROM cm_job')===$work);
    cm_watch_change(['task'=>'watch_stop','rev'=>1]+$form,'QA');
    check(!$rule()['enabled']&&$run()['state']==='done');
    reject(fn()=>cm_watch_change(['rev'=>1]+$form,'QA'));
    cm_watch_change(['rev'=>2]+$form,'QA');
    $cfg['channels']['ym.0']['campaign']=201;
    check(cm_watch_cycle(time()+86400*2)===0&&!$rule()['enabled']);
    check(str_contains($rule()['detail'],'Реквизиты'));
    check(!str_contains(cm_json($summary),'test_watch_'));
}finally{
    db()->rollBack();$_GET=$get;$GLOBALS['CFG']['commerce']=$cfg0;$GLOBALS['avtom_admin_user']=$staff;
}
