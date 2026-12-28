<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);

$before=$GLOBALS['CFG']['commerce'];
$a=$GLOBALS['avtom_admin_user']??null;
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg['network']=false;
    $now=time();
    check(cm_worker_health()['health']==='off');
    $cfg['network']=true;
    q('DELETE FROM cm_worker_run');
    q("UPDATE cm_job SET state='skipped' WHERE state IN ('running','retry','pending')");
    check(cm_worker_health()['health']==='new');
    $r=cm_worker_begin();
    check(cm_worker_health()['health']==='busy');
    $b=cm_worker_begin();
    check(q_val('SELECT stage FROM cm_worker_run WHERE id=?',[$r])==='stopped');
    cm_worker_end($b,2,3,1);
    check(cm_worker_health()['health']==='ok');
    check(cm_worker_health($now+370)['health']==='late');
    $ts=strtotime('2027-02-01 00:01:59 UTC');
    foreach(['00'=>0,'60'=>60,'9999999999'=>86400,'-02'=>0,'1 minute'=>0,'19.03'=>0,'24 hrs'=>0,'02:25'=>0] as $given=>$want)
        check(cm_retry_delay((string)$given,$ts)===$want);
    for($i=-3;$i<=1100;$i+=10)
        check(cm_retry_delay(gmdate('D, d M Y H:i:s \G\M\T',$ts+$i),$ts)===max(0,$i));
    foreach([200,201,204,299] as $code)cm_http_result($code,true,10);
    foreach([0,301,302,401,403,404,408,409,422,429,500,503] as $code)reject(fn()=>cm_http_result($code,true,123));
    try{cm_http_result(429,true,270);}catch(CmServiceWait $e){$wait=$e;}
    check(isset($wait)&&$wait->delay===270);
    check(cm_job_delay(['kind'=>'stock','attempts'=>0],$wait)===270);
    check(cm_job_delay(['kind'=>'stock','attempts'=>8],$wait)===3600);
    $p=$GLOBALS['pid'];
    $wb=(int)q_val("SELECT id FROM cm_link WHERE product=? AND market='wb' AND shop=0",[$p]);
    $ym=(int)q_val("SELECT id FROM cm_link WHERE product=? AND market='ym' AND shop=0",[$p]);
    check($wb>0&&$ym>0);
    $rev=(int)q_val('SELECT revision FROM cm_stock WHERE product=?',[$p]);
    $unique=fn($link,$n)=>"stock:$link:$n";
    $stock=static function($id,$n)use($unique){cm_queue('stock',$unique($id,$n),['link'=>$id,'revision'=>$n]);};
    $stock($wb,0);
    $stock($wb,$rev+1);
    $stock($ym,$rev+1);
    cm_queue('stock','inventory:qa:1',['link'=>$wb,'revision'=>0,'inventory'=>'qa']);
    cm_queue('payment','payment:qa:1',['id'=>$wb]);
    $scheduled=fn($k)=>q_val('SELECT next FROM cm_job WHERE uniq=?',[$k]);
    $pay=$scheduled('payment:qa:1');$other=$scheduled($unique($ym,$rev+1));
    check(cm_stock_fold()===1);
    check(q_val('SELECT state FROM cm_job WHERE uniq=?',[$unique($wb,0)])==='skipped');
    check(q_val("SELECT state FROM cm_job WHERE uniq='inventory:qa:1'")==='pending');
    cm_stock_gate_apply(['kind'=>'stock','payload'=>cm_json(['link'=>$wb])],$wait);
    $stock($wb,$rev+2);
    check($scheduled($unique($wb,$rev+1))>=$now+270);
    check($scheduled($unique($wb,$rev+2))>=$now+270);
    check(cm_stock_gate_delay('wb',0)>260&&cm_stock_gate_delay('wb',2)===0);
    check($scheduled($unique($ym,$rev+1))===$other&&$scheduled('payment:qa:1')===$pay);
    cm_stock_gate_apply(['kind'=>'stock','payload'=>cm_json(['link'=>$wb])],new CmServiceWait(60,429));
    check(cm_stock_job_wait($wb)>260);
    check(cm_stock_fold()===0);
    q("UPDATE cm_job SET next=? WHERE uniq='payment:qa:1'",[$now-640]);
    check(cm_worker_health()['health']==='backlog');
    q("UPDATE cm_job SET state='running',updated=? WHERE uniq='payment:qa:1'",[$now-940]);
    check(cm_worker_health()['health']==='stuck');
    reject(fn()=>cm_queue_query(['kind'=>['stock']]));
    reject(fn()=>cm_queue_query(['state'=>'review ORDER BY id']));
    reject(fn()=>cm_queue_query(['job'=>'1e9']));
    $ids=[];
    foreach(['payment','shipping_status','ozon_import','refund_status','publish','stock','email'] as $kind){
        $nonce='cm:batch-poll:'.$kind;
        cm_queue($kind,$nonce,['id'=>1,'private'=>'sample-customer-payload']);
        q("UPDATE cm_job SET state='review',updated=?,next=? WHERE uniq=?",[$now,$now+720,$nonce]);
        $ids[$kind]=(int)q_val('SELECT id FROM cm_job WHERE uniq=?',[$nonce]);
        $view=cm_queue_query(['job'=>$ids[$kind],'page'=>100]);
        check($view['total']===1&&$view['page']===1&&!str_contains(cm_json($view),'sample-customer-payload'));
    }
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_queue_poll(['checks'=>[$ids['payment']=>$now]],'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    foreach(['stock','publish','email'] as $kind)reject(fn()=>cm_queue_poll(['checks'=>[$ids[$kind]=>$now]],'QA'));
    reject(fn()=>cm_queue_poll(['checks'=>array_fill(1,31,0)],'QA'));
    $poll=array_fill_keys(array_values(array_intersect_key($ids,array_flip(CM_JOB_POLL))),$now);
    $poll[$ids['refund_status']]--;
    $result=cm_queue_poll(['checks'=>$poll],'QA');
    check(str_contains($result['text'],'проверок статуса · 2.')&&str_contains($result['text'],'изменилось · 2.'));
    foreach($ids as $kind=>$id){
        $r=q_one('SELECT * FROM cm_job WHERE id=?',[$id]);
        $pending=$kind!=='ozon_import'&&isset($poll[$id])&&$poll[$id]===$now;
        check($r['state']===($pending?'pending':'review')&&$r['next']===$now+720);
    }
    $retry=cm_queue_poll(['checks'=>$poll],'QA');
    check(str_contains($retry['text'],'Нет новых проверок'));
    foreach([429,503] as $code){
        $a1=$ids['payment'];$a2=$ids['shipping_status'];
        q("UPDATE cm_job SET state='review',next=?,updated=?,error='' WHERE id IN (?,?)",[$now+1800,$now,$a1,$a2]);
        q('UPDATE cm_job SET error=? WHERE id=?',[(new CmServiceWait(1800,$code))->getMessage(),$a1]);
        $current=cm_queue_query(['job'=>$a1])['jobs'][0];
        check($current['hold']&&!isset($current['uniq']));
        $mixed=cm_queue_poll(['checks'=>[$a1=>$now,$a2=>$now]],'QA');
        check(str_contains($mixed['text'],'подождать · 1.')&&str_contains($mixed['text'],'статуса · 1.'));
        check(q_val("SELECT state FROM cm_job WHERE id=?",[$a1])==='review');
        check(q_val("SELECT state FROM cm_job WHERE id=?",[$a2])==='pending');
    }
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$before;
    $GLOBALS['avtom_admin_user']=$a;
}
