<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$saved=$GLOBALS['CFG']['commerce'];$user=$GLOBALS['avtom_admin_user']??null;
$get=$_GET;$session=$_SESSION??[];$post=$_POST;
db()->beginTransaction();
try{
    $_SESSION['csrf']='marketing-test';$_POST=[];
    $letters=[];$ok=true;
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['test'=>true,'network'=>false,'mail'=>false,
        'http'=>static function(){throw new LogicException('Unexpected request');},
        'mailer'=>static function($to,$subject,$body)use(&$letters,&$ok){$letters[]=compact('to','subject','body');return $ok;}];
    $act=static fn(array $v)=>cm_admin_action($v,'Owner 1');
    $savedJobs=q_val('SELECT COUNT(*) FROM cm_job');
    $preview=static fn(array $v)=>$act(['task'=>'mkt_preview']+$v)['marketing'];
    $approve=static fn(array $view)=>$act(['task'=>'mkt_confirm','confirm'=>'1','batch'=>$view['batch']]);
    $run=static fn(array $view)=>q_val('SELECT id FROM cm_mkt_campaign WHERE batch=?',[$view['batch']]);
    $status=static fn($id,$cid)=>q_val('SELECT state FROM cm_mkt_member WHERE campaign=? AND customer=?',[$id,$cid]);
    $render=static function($params,$result=[]){
        $_GET=$params;$actor='Owner 1';$id=(int)($params['id']??0);
        ob_start();
        try{require APP_DIR.'/commerce/admin_crm.php';}finally{$html=ob_get_clean();}
        return $html;
    };
    $create=static fn($name,$consent,$verified)=>q_ins('cm_customer',['email'=>$name.'@example.invalid',
        'password'=>'fixture','name'=>$name,'consent'=>$consent,'verified'=>$verified,'created'=>time()]);
    q('UPDATE cm_customer SET consent=0');
    $a=$create('customer-a',1,1);$b=$create('customer-b',1,1);$c=$create('customer-c',0,1);$d=$create('customer-d',1,0);
    foreach([[$a,'Лада Веста',2020],[$a,'Лада Веста',2021],[$b,'Лада Нива',2020],[$b,'Лада Веста',2016]] as [$person,$model,$year])
        q_ins('cm_car',['customer'=>$person,'model'=>$model,'year'=>$year,'engine'=>'']);
    $ts=time()-2*86400;
    $sale=q_ins('cm_order',['market'=>'site','shop'=>0,'remote'=>'mkt-test','version'=>1,'customer'=>$a,'state'=>'new',
        'payment'=>'paid','method'=>'offline','delivery'=>'pickup','address'=>'','subtotal'=>15000,'discount'=>0,'bonus'=>0,
        'freight'=>0,'total'=>15000,'created'=>$ts-86400,'updated'=>$ts]);
    q_upd('cm_order',['state'=>'done','updated'=>$ts],$sale);
    q_upd('cm_order',['tracking'=>'changed','updated'=>time()],$sale);
    q_ins('cm_refund',['sale'=>$sale,'amount'=>2345,'bonus'=>0,'ref'=>'mkt-ref','ref_key'=>'mkt-ref','actor'=>'Owner 1','created'=>time()]);
    cm_entry($a,null,'Начальное начисление',0,500,'mkt-start');
    cm_coupon('MKT1','10',date('Y-m-d',time()+4*86400),1);
    $base=['subject'=>'Новости','body'=>'<b>Предложение</b>','bonus'=>'25.42'];
    $select=['model'=>'веста','year_from'=>'2020','year_to'=>'2021','received_from'=>date('Y-m-d',$ts),
        'received_to'=>date('Y-m-d',$ts),'points_from'=>'5','points_to'=>'5','turnover_from'=>'126.55','turnover_to'=>'126.55',
        'history'=>'yes','garage'=>'yes','code'=>'MKT1']+$base;
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>$preview($base));
    reject(fn()=>cm_marketing_action(['task'=>'mkt_template']+$base,'Member'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    reject(fn()=>$act(['task'=>'campaign','confirm'=>'1']+$base));
    reject(fn()=>$preview(['year_to'=>'2019','year_from'=>'2020']+$base));
    reject(fn()=>$preview(['received_to'=>'2026-02-29']+$base));
    reject(fn()=>$preview(['garage'=>'no']+$select));
    reject(fn()=>$preview(['subject'=>"ok\r\nBcc: foo"]+$base));
    reject(fn()=>$preview(['starts'=>'2020-01-01T00:00']+$base));
    reject(fn()=>$preview(['code'=>'MKT1']+$base));
    reject(fn()=>$preview(['starts'=>date('Y-m-d\TH:i',time()+7*86400)]+$select));
    check($preview($base)['count']===2&&$preview(['history'=>'no']+$base)['count']===1);
    check($preview(['turnover_from'=>'0','turnover_to'=>'126.54']+$select)['count']===0);
    $act(['task'=>'mkt_template','title'=>'Первое']+$base);
    $tpl=q_val("SELECT id FROM cm_mkt_template WHERE title='Первое'");
    check(str_contains($render(['marketing'=>'compose','template'=>$tpl]),'&lt;b&gt;Предложение&lt;/b&gt;'));
    $view=$preview($select);
    check($view['count']===1&&$view['rows'][0]['id']===$a&&$view['rows'][0]['turnover']===12655);
    check($view['budget']===2542&&str_contains($view['body'],'MKT1'));
    check(q_val('SELECT COUNT(*) FROM cm_job')===$savedJobs&&cm_balance($a)['points']===500);
    $html=$render(['marketing'=>'compose'],['marketing'=>$view]);
    check(str_contains($html,'customer-a@example.invalid')&&!str_contains($html,'customer-b@example.invalid')&&!str_contains($html,'mkt_confirm'));
    reject(fn()=>$approve($view));
    $cfg['network']=true;$cfg['mail']=true;
    check(!cm_mkt_policy()['active']);
    reject(fn()=>$approve($view));
    $update=static fn(array $extra=[])=>$act(['task'=>'mkt_policy','version'=>cm_mkt_policy()['version']]+$extra+
        ['active'=>'1','audience'=>'100','budget'=>'5000','gap'=>'0','confirm'=>'1']);
    $update();
    $view=$preview($select);
    check(str_contains($render(['marketing'=>'preview']),'mkt_confirm'));
    reject(fn()=>$act(['task'=>'mkt_confirm','batch'=>$view['batch']]));
    reject(fn()=>$act(['task'=>'mkt_confirm','batch'=>cm_id(),'confirm'=>'1']));
    reject(fn()=>cm_marketing_checked('Another owner',$view['batch']));
    $_SESSION['cm_mkt_preview']['created']-=901;reject(fn()=>$approve($view));
    $view=$preview($base);
    q_upd('cm_customer',['consent'=>0],$b);
    q_upd('cm_customer',['consent'=>1],$c);
    reject(fn()=>$approve($view)); // Same count, different recipients.
    q_upd('cm_customer',['consent'=>1],$b);
    q_upd('cm_customer',['consent'=>0],$c);
    $view=$preview(['starts'=>date('Y-m-d\TH:i',time()+3600)]+$select);
    $approve($view);$id=$run($view);
    reject(fn()=>$approve($view));reject(fn()=>cm_marketing_send($id,$a));
    check(str_contains($render(['marketing'=>'history','run'=>$id]),'mkt_cancel')&&cm_balance($a)['points']===500);
    reject(fn()=>$act(['task'=>'mkt_cancel','id'=>$id]));
    $act(['task'=>'mkt_cancel','id'=>$id,'confirm'=>'1']);
    check($status($id,$a)==='cancelled'&&!cm_marketing_send($id,$a)&&!$letters);
    check(q_val('SELECT state FROM cm_job WHERE uniq=?',["campaign:{$view['batch']}:$a"])==='skipped');
    $view=$preview($select);$approve($view);$id=$run($view);
    reject(fn()=>$act(['task'=>'mkt_cancel','id'=>$id,'confirm'=>'1']));
    q("UPDATE cm_coupon SET quota=0 WHERE code='MKT1'");
    check(!cm_marketing_send($id,$a)&&$status($id,$a)==='skipped'&&cm_balance($a)['points']===500);
    q("UPDATE cm_coupon SET quota=1 WHERE code='MKT1'");
    q_ins('cm_use',['customer'=>$a,'code'=>'MKT1','sale'=>$sale]);
    check($preview($select)['count']===0);
    q('DELETE FROM cm_use WHERE sale=?',[$sale]);
    $view=$preview($base);$approve($view);$id=$run($view);
    q_upd('cm_customer',['consent'=>0],$b);q_upd('cm_customer',['consent'=>1],$b);
    check(!cm_marketing_send($id,$b)&&cm_balance($b)['points']===0);
    $payload=json_decode(q_val('SELECT payload FROM cm_job WHERE uniq=?',["campaign:{$view['batch']}:$a"]),true);
    check(!isset($payload['email'],$payload['text'])&&cm_send_email($payload)&&!cm_send_email($payload));
    check(count($letters)===1&&$letters[0]['to']==='customer-a@example.invalid'&&str_contains($letters[0]['body'],'&lt;b&gt;'));
    check(cm_balance($a)['points']===3042&&$status($id,$a)==='sent');
    check(preg_match('~/account/unsubscribe#([a-f0-9]{64})~',$letters[0]['body'],$match)===1);
    check(!str_contains($letters[0]['body'],'customer-a@')&&!str_contains(cm_json(q_all('SELECT * FROM cm_mkt_leave')),$match[1]));
    $view=$preview($base);check($view['duplicates']===1);reject(fn()=>$approve($view));
    $view=$preview(['subject'=>'Другая акция']+$base);$approve($view);$id=$run($view);
    check(!cm_marketing_leave('bad')&&cm_marketing_leave($match[1])&&!cm_marketing_leave($match[1]));
    check(!cm_marketing_send($id,$a)&&cm_balance($a)['points']===3042&&count($letters)===1);
    q_upd('cm_customer',['consent'=>1],$a);
    check(!cm_marketing_leave($match[1])&&q_val('SELECT consent FROM cm_customer WHERE id=?',[$a])===1);
    $ok=false;
    reject(fn()=>cm_marketing_send($id,$b));
    check(!cm_marketing_send($id,$b)&&$status($id,$b)==='review'&&count($letters)===2&&cm_balance($b)['points']===2542);
    check(str_contains($render(['marketing'=>'history']),'Новости')&&str_contains($render(['marketing'=>'history','run'=>$id]),'Требуется проверка'));
    check(str_contains($render(['id'=>$a]),'Рассылки покупателю'));
    $ok=true;
    $view=$preview(['subject'=>'Третья акция']+$base);$approve($view);$id=$run($view);
    q_upd('cm_customer',['email'=>'changed@example.invalid'],$a);
    check(!cm_marketing_send($id,$a)&&$status($id,$a)==='skipped');
    $job=q_one('SELECT * FROM cm_job WHERE uniq=?',["campaign:{$view['batch']}:$b"]);
    $cfg['mail']=false;
    reject(fn()=>cm_job($job));
    check($status($id,$b)==='queued'&&cm_balance($b)['points']===2542);
    $cfg['mail']=true;
    check(cm_job($job)&&!cm_job($job)&&cm_balance($b)['points']===5084);
    q('DELETE FROM cm_job WHERE id=?',[$job['id']]);
    check(!cm_job($job)&&count($letters)===3);
    check(q_val('SELECT state FROM cm_mkt_status WHERE campaign=? AND customer=?',[$id,$b])==='sent');
    check(!q_val('SELECT verified OR consent FROM cm_customer WHERE id=?',[$a]));
    q_upd('cm_customer',['verified'=>1,'consent'=>1,'consent_at'=>time()],$a);
    foreach(range(1,40) as $n)$create('sub-'.$n,1,1);
    $view=$preview($base);
    $part=cm_marketing_checked('Owner 1',$view['batch'],2);
    check(count($view['rows'])===40&&count($part['rows'])===2&&$part['count']===42&&$part['budget']===42*2542);
    check(!str_contains(cm_json($_SESSION['cm_mkt_preview']),'example.invalid'));
    check(!cm_send_email(['marketing'=>true,'customer'=>$b,'subject'=>'Старое письмо','text'=>'Тест']));

    // Consent and bonus limits are enforced on approved campaign jobs as well as the form.
    $before=count($letters);$money=cm_balance($a)['points'];
    check(str_contains($render(['marketing'=>'settings']),'Настройки рассылок'));
    reject(fn()=>$update(['confirm'=>'0']));
    reject(fn()=>$update(['audience'=>'0']));
    reject(fn()=>$update(['gap'=>'366']));
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>$update());$GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $revision=cm_mkt_policy()['version'];
    $update(['audience'=>'1']);
    reject(fn()=>cm_marketing_checked('Owner 1',$view['batch']));
    reject(fn()=>$act(['task'=>'mkt_policy','confirm'=>'1','version'=>$revision,'active'=>'1','gap'=>'0','budget'=>'5000','audience'=>'100']));
    $full=$preview(['subject'=>'Лимит получателей']+$base);reject(fn()=>$approve($full));
    check(!str_contains($render(['marketing'=>'preview']),'mkt_confirm'));
    $update(['budget'=>'10']);
    $full=$preview(['subject'=>'Слишком много бонусов']+$base);reject(fn()=>$approve($full));
    $update(['gap'=>'7']);
    $quiet=$preview(['subject'=>'За неделю']+$base);
    check($quiet['count']===40);
    $update();
    $next=['subject'=>'Предложение выходного дня','garage'=>'yes']+$base;
    $full=$preview($next);$approve($full);$id=$run($full);
    $dup=$preview($next);check($dup['duplicates']===2);reject(fn()=>$approve($dup));
    check(str_contains($render(['marketing'=>'history','run'=>$id]),'mkt_stop'));
    $update(['budget'=>'0']);
    check(!cm_marketing_send($id,$a)&&$status($id,$a)==='skipped'&&cm_balance($a)['points']===$money);
    reject(fn()=>$act(['task'=>'mkt_stop','id'=>$id]));
    $act(['task'=>'mkt_stop','id'=>$id,'confirm'=>'1']);
    check($status($id,$b)==='cancelled'&&!cm_marketing_send($id,$b));
    $update();$full=$preview($next);$approve($full);$id=$run($full);
    reject(fn()=>$update(['active'=>'0']));
    reject(fn()=>$update(['active'=>'0','stop_all'=>'1','queued'=>'1']));
    $update(['active'=>'0','stop_all'=>'1','queued'=>'2']);
    check($status($id,$a)==='cancelled'&&$status($id,$b)==='cancelled');
    check(!cm_marketing_send($id,$a)&&count($letters)===$before&&cm_balance($a)['points']===$money);
    check(!cm_mkt_policy()['active']&&cm_notice_ready());
    // The service-mail channel remains available to an unsubscribed customer.
    cm_notice_email('mkt-service-test',$c,'reset',null,1800);
    $notice=q_val("SELECT id FROM cm_notice WHERE uniq='mkt-service-test'");
    check(cm_notice_send($notice)&&count($letters)===$before+1&&!str_contains(end($letters)['body'],'unsubscribe'));
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$saved;$GLOBALS['avtom_admin_user']=$user;
    $_GET=$get;$_POST=$post;$_SESSION=$session;
}
