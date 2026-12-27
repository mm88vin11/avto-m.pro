<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('mail')||function_exists('stream_socket_client'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/lib/mail.php';
$saved=$GLOBALS['CFG']['commerce'];$user=$GLOBALS['avtom_admin_user']??null;
$get=$_GET;$post=$_POST;$session=$_SESSION??[];
db()->beginTransaction();
try{
    $_SESSION=['csrf'=>cm_id()];$_POST=[];$_GET=[];
    $mail=[];$mode='ok';
    $mailer=static function($to,$subject,$body)use(&$mail,&$mode){
        if($mode==='timeout')throw new CmNoticeTemporary('PRIVATE');
        $mail[]=compact('to','subject','body');
        if($mode==='unknown')throw new RuntimeException('PRIVATE');
        return true;
    };
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['test'=>true,'network'=>true,'mail'=>true,'mailer'=>$mailer,
        'http'=>static function(){throw new LogicException('Unexpected request');}];
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'Проверка','id'=>1];
    q("UPDATE cm_job SET state='skipped' WHERE state IN ('pending','running','retry')");
    $notice=static fn($topic)=>q_one("SELECT n.*,j.id job,j.state queue,j.payload,j.error FROM cm_notice n JOIN cm_job j ON j.uniq=n.uniq
        WHERE n.topic=? ORDER BY n.id DESC LIMIT 1",[$topic]);
    $work=static function($j){
        q("UPDATE cm_job SET next=0 WHERE id=?",[$j]);
        check(cm_work(1)===1);
    };
    $capture=static function($mail,$purpose){
        check(preg_match('~href="'.preg_quote(site_url('/account/'.$purpose),'~').'#([0-9a-f]{64})"~',$mail['body'],$m));
        return $m[1];
    };
    $recipient='test-notification@example.invalid';
    $password='Пароль.🔑123';
    $cid=cm_register('Анна',$recipient,$password,false);
    $v=$notice('verify');
    check($v['state']==='queued'&&$v['customer']===$cid&&!str_contains($v['payload'],'@'));
    check(json_decode($v['payload'],true)===['notice'=>$v['id'],'access'=>true]);
    check(!q_val('SELECT 1 FROM cm_token WHERE customer=?',[$cid]));
    check(!cm_notice_access($cid,'verify'));
    q('UPDATE cm_notice SET created=created-70 WHERE id=?',[$v['id']]);
    check(!cm_notice_access($cid,'verify'));
    $work($v['job']);
    check($notice('verify')['state']==='accepted'&&$notice('verify')['payload']==='{}');
    check(count($mail)===1&&$mail[0]['to']===$recipient&&!str_contains($mail[0]['body'],'?token='));
    $key=$capture($mail[0],'verify');
    check(q_val('SELECT digest FROM cm_token WHERE customer=?',[$cid])===hash('sha256',$key));
    reject(fn()=>cm_confirm($key,'reset',$password));
    reject(fn()=>cm_confirm($key,'verify','bad'));
    cm_confirm($key,'verify',$password);
    reject(fn()=>cm_confirm($key,'verify',$password));
    check(!cm_notice_access($cid,'verify')&&cm_auth($recipient,$password)['verified']===1);
    check(!cm_notice_send($v['id'])&&count($mail)===1);
    check(cm_email('  User@Example.invalid ')==='user@example.invalid');
    foreach(["a@x.invalid\r\nBcc: b@x.invalid",'a@x.invalid,b@x.invalid','A <b@example.invalid>','"user,admin"@x.invalid'] as $bad)
        reject(fn()=>cm_email($bad));
    foreach([str_repeat('Я',37),"Длинный пароль\0cc","1234567890\xff"] as $bad)reject(fn()=>cm_password($bad));
    reject(fn()=>cm_auth($recipient,$password."\0"));
    $subject=str_repeat('Подтверждение ✨ ',7);
    $encoded=mail_header_utf8($subject);$decoded='';
    foreach(explode("\r\n ",$encoded) as $part){
        check(strlen($part)<=75&&preg_match('~^=\?UTF-8\?B\?(.+)\?=$~D',$part,$m));
        $chunk=base64_decode($m[1],true);check(mb_check_encoding($chunk,'UTF-8'));$decoded.=$chunk;
    }
    check($decoded===$subject&&!str_contains(mail_header_utf8($subject,false),"\r"));
    $url=cm_notice_link('/account/orders');
    cm_deliver_email($recipient,$subject,"<b>Скидка</b> & \nПривет 🚙",$url,false);
    check(str_contains($mail[1]['body'],'&lt;b&gt;Скидка&lt;/b&gt; &amp;')&&!str_contains($mail[1]['body'],'<b>'));
    reject(fn()=>cm_deliver_email($recipient,"Тест\nBcc: a@a.invalid",'1',$url,false));
    foreach(['javascript:alert(1)','https://other.example.invalid/account/orders',site_url('/account/orders/#token'),
        site_url('/account/orders?next=https://other.invalid'),site_url('/account/reset#'.$key."\n"),$url.'%0a',$url.'"'] as $bad)
        reject(fn()=>cm_deliver_email($recipient,'Тест','Текст',$bad,false));
    check(count($mail)===2);
    $status=static function(string $fixture){
        $stream=fopen('php://memory','w+');fwrite($stream,$fixture);rewind($stream);
        try{return smtp_read_status($stream,250);}finally{fclose($stream);}
    };
    check($status("250-OK\r\n250 Done\r\n")===null&&$status("250\r\n")===null);
    foreach(['',"250-Incomplete\r\n","250-OK\r\n251 bad\r\n",'250 truncated',"2500\r\n","450 PRIVATE\r\n"] as $fixture){
        $result=$status($fixture);
        check(is_string($result)&&!str_contains($result,'PRIVATE'));
    }
    $mode='timeout';
    $previous=cm_token($cid,'reset');
    check(cm_notice_access($cid,'reset'));
    $r=$notice('reset');
    for($i=1;$i<=3;$i++){
        $work($r['job']);$state=$notice('reset');
        check($state['state']==='blocked'&&$state['queue']===($i<3?'retry':'review')&&$state['attempts']===$i);
        check(!str_contains($state['error'],'PRIVATE')&&$state['reason']==='connect');
        check(q_val("SELECT count(*) FROM cm_token WHERE customer=? AND purpose='reset'",[$cid])===1);
    }
    check(q_val('SELECT digest FROM cm_token WHERE customer=?',[$cid])===hash('sha256',$previous));
    $mode='ok';
    cm_retry_job($r['job'],'Проверка');
    reject(fn()=>cm_retry_job($r['job'],'Проверка'));
    $work($r['job']);
    check($notice('reset')['state']==='accepted'&&$notice('reset')['attempts']===4);
    reject(fn()=>cm_confirm($previous,'reset',$password));
    $reset=$capture(end($mail),'reset');
    check(!str_contains(cm_json($notice('reset')),$reset));
    cm_confirm($reset,'reset','Изменённый🔑');
    reject(fn()=>cm_auth($recipient,$password));
    check(cm_auth($recipient,'Изменённый🔑')['id']===$cid);
    $sale=q_ins('cm_order',['market'=>'site','shop'=>0,'remote'=>cm_id(),'version'=>1,'customer'=>$cid,'state'=>'done',
        'payment'=>'paid','method'=>'offline','delivery'=>'pickup','address'=>'','subtotal'=>12000,'discount'=>0,
        'bonus'=>0,'freight'=>0,'total'=>12000,'created'=>time(),'updated'=>time()]);
    // Simulate a queue write fault inside the same transaction as the sale.
    $log=tempnam(sys_get_temp_dir(),'notice-test-');$previousLog=ini_set('error_log',$log);
    try{
        db()->exec("CREATE TEMP TRIGGER alert_fault BEFORE INSERT ON cm_job WHEN NEW.kind='email'
            BEGIN SELECT RAISE(ABORT,'PRIVATE'); END");
        q_upd('cm_order',['address'=>'Проверка'],$sale);
        cm_notify($sale,'Создан заказ');
        db()->exec('DROP TRIGGER alert_fault');
        check(q_val('SELECT address FROM cm_order WHERE id=?',[$sale])==='Проверка');
        check(!q_val('SELECT 1 FROM cm_notice WHERE customer=? AND target=?',[$cid,$sale]));
        check(str_contains(file_get_contents($log),'could not enqueue')&&!str_contains(file_get_contents($log),'PRIVATE'));
    }finally{ini_set('error_log',$previousLog);unlink($log);}
    $event='Отправление №PRIVATE <script>';
    cm_notify($sale,$event);cm_notify($sale,$event);
    $s=$notice('shipping');
    check($s['target']===$sale&&!str_contains(cm_json($s),'PRIVATE')&&!str_contains(cm_json($s),$recipient));
    check(q_val('SELECT COUNT(*) FROM cm_notice WHERE customer=? AND target=?',[$cid,$sale])===1);
    $before=count($mail);$mode='unknown';$work($s['job']);$now=$notice('shipping');
    check($now['queue']==='review'&&$now['state']==='review'&&!str_contains($now['error'],'PRIVATE'));
    check(str_contains(end($mail)['body'],'/account/orders?id='.$sale)&&!str_contains(end($mail)['body'],'PRIVATE'));
    reject(fn()=>cm_retry_job($s['job'],'Проверка'));
    check(!cm_notice_send($s['id'])&&count($mail)===$before+1);
    unset($cfg['mailer']);$cfg['mail']=false;
    cm_notify($sale,'Оплата получена');
    $pay=$notice('payment');$work($pay['job']);
    check($notice('payment')['reason']==='off'&&$notice('payment')['attempts']===0);
    reject(fn()=>cm_retry_job($pay['job'],'Проверка'));
    $cfg['mail']=true;
    check(!cm_notice_ready());
    reject(fn()=>cm_retry_job($pay['job'],'Проверка'));
    $cfg['mailer']=$mailer;$mode='ok';
    cm_retry_job($pay['job'],'Проверка');$work($pay['job']);
    check($notice('payment')['state']==='accepted');
    cm_notice_supply($cid,2147483600,1);
    $work($notice('supply')['job']);
    check($notice('supply')['reason']==='changed');
    cm_notify($sale,'Возврат оформлен');
    q('UPDATE cm_notice SET expires=? WHERE id=?',[time()-1,$notice('return')['id']]);
    $work($notice('return')['job']);
    check($notice('return')['state']==='skipped'&&$notice('return')['reason']==='expired');
    $sms='phone_code:'.cm_id();$id=cm_notice_add($sms,$cid,'sms','bind',null,time()+300);
    $num=0;$send=static function()use(&$num){++$num;return true;};
    check(cm_notice_sms($sms,$send)&&!cm_notice_sms($sms,$send)&&$num===1);
    check(q_val('SELECT state FROM cm_notice WHERE id=?',[$id])==='accepted');
    $sms='phone_code:'.cm_id();$id=cm_notice_add($sms,$cid,'sms','login',null,time()+300);
    reject(fn()=>cm_notice_sms($sms,static function(){throw new RuntimeException('PRIVATE');}));
    check(!cm_notice_sms($sms,$send)&&q_val('SELECT state FROM cm_notice WHERE id=?',[$id])==='review');
    $render=static function($params){
        $_GET=$params;
        ob_start();
        try{require APP_DIR.'/commerce/admin_jobs.php';}finally{$html=ob_get_clean();}
        return $html;
    };
    $html=$render(['notices'=>1,'customer'=>$cid]);
    foreach(['PRIVATE',$recipient,$key,$reset] as $forbidden)check(!str_contains($html,$forbidden));
    check(str_contains($html,'Принято сервисом')&&str_contains($html,'Требует сверки')&&str_contains($html,'Клиент №'.$cid));
    reject(fn()=>$render(['notices'=>1,'channel'=>['email']]));
    $GLOBALS['avtom_admin_user']['role']='manager';
    reject(fn()=>$render(['notices'=>1]));
    $GLOBALS['avtom_admin_user']['role']='owner';
    $old=cm_token($cid,'reset');
    $pending=cm_token($cid,'reset');
    foreach(['pending'=>$pending,'done'=>$old,'running'=>$old] as $state=>$token){
        cm_queue('email','fixture:'.$state,['customer'=>$cid,'url'=>'/account/reset?token='.$token,'text'=>'PRIVATE']);
        q("UPDATE cm_job SET state=? WHERE uniq=?",[$state,'fixture:'.$state]);
    }
    cm_queue('email','fixture:marketing',['customer'=>$cid,'campaign_id'=>99]);
    cm_queue('email','order:'.$sale.':Отправление PRIVATE',['customer'=>$cid,'url'=>'/account/orders','text'=>'PRIVATE']);
    $oldSms=cm_id();
    q_ins('cm_phone_notice',['id'=>$oldSms,'sale'=>$sale,'event'=>'ready','subscription'=>cm_id(),'created'=>time()]);
    cm_queue('phone_notice','phone_notice:'.$oldSms,['id'=>$oldSms]);
    cm_notice_upgrade(db());
    check(q_val("SELECT target FROM cm_notice WHERE channel='sms' AND uniq=? AND state='queued'",['phone_notice:'.$oldSms])===$sale);
    $unresolved=q_one("SELECT * FROM cm_job WHERE uniq='fixture:running'");
    check($unresolved['state']==='review'&&str_contains($unresolved['payload'],'notice'));
    reject(fn()=>cm_retry_job($unresolved['id'],'Проверка'));
    check(q_val("SELECT 1 FROM cm_job WHERE uniq='fixture:pending' AND state='pending' AND payload LIKE '%notice%'"));
    check(q_val("SELECT 1 FROM cm_job WHERE uniq='fixture:done' AND state='done' AND payload='{}'"));
    check(q_val("SELECT 1 FROM cm_job WHERE uniq='fixture:marketing' AND payload LIKE '%campaign_id%'"));
    check(!q_val("SELECT 1 FROM cm_job WHERE kind='email' AND (payload LIKE '%PRIVATE%' OR payload LIKE '%?token=%' OR uniq LIKE '%PRIVATE%')"));
    $_GET=['token'=>$old];
    check(str_contains(cm_access_field('reset'),$old));
    cm_confirm($old,'reset','Старый запрос 📝');
    reject(fn()=>cm_confirm($pending,'reset','Старый запрос 📝'));
    $old=cm_token($cid,'reset');
    cm_notify($sale,'Заказ принят');
    q_upd('cm_customer',['email'=>'other-verify@example.invalid'],$cid);
    check(!cm_notice_send($notice('order')['id'])&&$notice('order')['reason']==='changed');
    reject(fn()=>cm_confirm($old,'reset','Старый запрос 📝'));
    $n=q_one("SELECT * FROM cm_notice WHERE customer=? AND topic='order' AND channel='email' ORDER BY id DESC LIMIT 1",[$cid]);
    q("UPDATE cm_notice SET updated=?,state='sending' WHERE id=?",[time()-1000,$n['id']]);
    cm_notice_clean();
    check($notice('order')['state']==='review');
    q("UPDATE cm_notice SET updated=? WHERE id=?",[time()-91*86400,$n['id']]);
    cm_notice_clean();
    check(!q_val("SELECT id FROM cm_notice WHERE id=?",[$n['id']]));
    $limited=cm_register('Другая запись','notify-limit@example.invalid',$password,false);
    q("UPDATE cm_notice SET created=created-61 WHERE customer=?",[$limited]);
    q("UPDATE cm_job SET state='review' WHERE uniq IN (SELECT uniq FROM cm_notice WHERE customer=?)",[$limited]);
    check(cm_notice_access($limited,'verify'));
    for($i=0;$i<4;$i++){
        q("UPDATE cm_notice SET created=created-61,state='blocked' WHERE customer=?",[$limited]);
        check(cm_notice_access($limited,'verify')===($i<3));
    }
}finally{
    db()->rollBack();
    $_GET=$get;$_POST=$post;$_SESSION=$session;
    $GLOBALS['CFG']['commerce']=$saved;$GLOBALS['avtom_admin_user']=$user;
}
