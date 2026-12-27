<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
$saved=$GLOBALS['CFG']['commerce'];$session=$_SESSION??[];
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];$sent=[];$response='ok';
    $cfg=['test'=>true,'network'=>false,'mail'=>false,'phone'=>require APP_DIR.'/commerce/phone.example.php',
        'http'=>static function($method,$url,$headers,$body)use(&$sent,&$response){
            check($method==='POST'&&$url==='https://gate.smsaero.ru/v2/sms/send');
            check($headers===['Authorization: Basic '.base64_encode('fixture@example.invalid:mock')]);
            check($body['sign']==='AVTO-M'&&is_int($body['number'])&&mb_strlen($body['text'])<=70);
            $sent[]=$body;
            if($response==='timeout')throw new CmTransient('Secret '.cm_json($body));
            if($response==='invalid')return ['success'=>false,'message'=>cm_json($body)];
            return ['success'=>true,'data'=>['id'=>123456,'number'=>(string)$body['number'],'status'=>0,'extendStatus'=>'queue']];
        }];
    $num='+79000000001';$other='+79000000002';$pass='test-password-12';
    $create=static fn($id,$verified)=>q_ins('cm_customer',['email'=>'phone'.$id.'@example.invalid','name'=>'Test',
        'password'=>cm_password($pass),'verified'=>$verified,'created'=>time(),'phone'=>$num]);
    $a=$create(1,1);$b=$create(2,1);$unverified=$create(3,0);
    $login=static function($id=0){
        $_SESSION=['csrf'=>cm_id()];
        if($id)$_SESSION+=['client'=>$id,'generation'=>q_val('SELECT generation FROM cm_customer WHERE id=?',[$id])];
    };
    $pause=static function(){q("DELETE FROM rate WHERE k LIKE 'phone:%'");};
    $dispatch=static function()use(&$sent){
        $id=$_SESSION['phone_pending']['id'];
        $job=q_one('SELECT * FROM cm_job WHERE uniq=?',["phone_code:$id"]);
        check($job&&json_decode($job['payload'],true)===['id'=>$id]);
        check(cm_job($job)&&!cm_job($job));
        check(preg_match('/\d{6}/',end($sent)['text'],$m));
        return $m[0];
    };
    $login($a);
    check(!cm_phone_enabled()&&!cm_phone_link($a));
    reject(fn()=>cm_phone_request($num,'bind',$pass,true));
    $cfg['phone']=['enabled'=>true,'notices'=>true,'daily_limit'=>40,'notice_limit'=>2,'login'=>'fixture@example.invalid','key'=>'mock','sign'=>'AVTO-M'];
    check(cm_phone_enabled()&&cm_phone_enabled(true));
    $cfg['test']=false;check(!cm_phone_enabled());$cfg['test']=true;
    $cfg['phone']['daily_limit']=0;check(!cm_phone_enabled());$cfg['phone']['daily_limit']=40;
    $login($unverified);reject(fn()=>cm_phone_request($num,'bind',$pass,true));
    $login($a);reject(fn()=>cm_phone_request($num,'bind',$pass,false));
    reject(fn()=>cm_phone_request($num,'bind','wrong',true));
    reject(fn()=>cm_phone_request('+74950000000','bind',$pass,true));
    reject(fn()=>cm_phone_request($num,'login'));
    $login();
    cm_phone_request($num,'login'); // delivery number alone never grants access
    check(cm_phone_pending('login')&&!q_val('SELECT COUNT(*) FROM cm_phone_challenge')&&!$sent);
    reject(fn()=>cm_phone_verify('login','123456'));cm_phone_cancel();$pause();
    $login($a);
    cm_phone_request('8 (900) 000-00-01','bind',$pass,true);
    check(!cm_phone_link($a)&&cm_phone_pending('bind')['mask']==='•••• 0001');
    reject(fn()=>cm_phone_request($num,'bind',$pass,true));
    reject(fn()=>cm_phone_verify('bind','123456'));
    $code=$dispatch();
    $row=q_one('SELECT * FROM cm_phone_challenge');
    check(cm_phone_open($row)===$num&&$row['state']==='ready'&&strlen($row['digest'])===64&&$row['digest']!==$code);
    $blob=cm_json([$_SESSION,$row,q_all("SELECT * FROM rate WHERE k LIKE 'phone:%'"),q_all("SELECT * FROM cm_job WHERE kind LIKE 'phone_%'")]);
    check(!str_contains($blob,substr($num,1))&&!str_contains($blob,'"'.$code.'"'));
    $row['customer']=$b;reject(fn()=>cm_phone_open($row));
    $orig=$_SESSION;
    $_SESSION['csrf']=cm_id();reject(fn()=>cm_phone_verify('bind',$code));
    $_SESSION=$orig;$_SESSION['client']=$b;reject(fn()=>cm_phone_verify('bind',$code));
    $_SESSION=$orig;
    for($i=0;$i<5;$i++)reject(fn()=>cm_phone_verify('bind','000000'));
    reject(fn()=>cm_phone_verify('bind',$code));
    check(!cm_phone_link($a)&&!q_val('SELECT COUNT(*) FROM cm_phone_challenge'));
    cm_phone_cancel();$pause();cm_phone_request($num,'bind',$pass,true);
    $code=$dispatch();$orig=$_SESSION;
    $result=cm_phone_verify('bind',$code);
    check($result===['id'=>$a,'generation'=>2]&&cm_phone_link($a)===['mask'=>'•••• 0001','opted'=>false]);
    $_SESSION=$orig;reject(fn()=>cm_phone_verify('bind',$code));reject(fn()=>cm_phone_owner());
    $login($a);q_upd('cm_customer',['phone'=>$other],$a);
    check(cm_phone_link($a)['mask']==='•••• 0001');
    $pause();$login($b);cm_phone_request($num,'bind',$pass,true);
    check(!q_val('SELECT COUNT(*) FROM cm_phone_challenge')&&!cm_phone_link($b));
    cm_phone_cancel();$pause();$login();cm_phone_request($num,'login');$code=$dispatch();
    $orig=$_SESSION;reject(fn()=>cm_phone_verify('bind',$code));
    check(cm_phone_verify('login',$code)===$result);
    $_SESSION=$orig;reject(fn()=>cm_phone_verify('login',$code));
    cm_phone_cancel();cm_phone_request($num,'login');
    check(!q_val('SELECT COUNT(*) FROM cm_phone_challenge')); // cooldown
    cm_phone_cancel();$pause();cm_phone_request($num,'login');$code=$dispatch();
    q('UPDATE cm_phone_challenge SET expires=?',[time()-1]);reject(fn()=>cm_phone_verify('login',$code));
    cm_phone_clean();check(!q_val('SELECT COUNT(*) FROM cm_phone_challenge'));
    $login($a);
    $sale=static fn()=>q_ins('cm_order',['market'=>'site','shop'=>0,'remote'=>cm_id(),'version'=>1,
        'customer'=>$a,'state'=>'ready','payment'=>'paid','method'=>'offline','delivery'=>'pickup','address'=>'',
        'subtotal'=>15000,'total'=>15000,'created'=>time(),'updated'=>time()]);
    $order=$sale();cm_notify($order,'Готов к выдаче');
    check(!q_val('SELECT COUNT(*) FROM cm_phone_notice'));
    cm_phone_opt(true);check(cm_phone_link($a)['opted']);
    cm_notify($order,'Заказ принят');
    check(!q_val('SELECT COUNT(*) FROM cm_phone_notice'));
    // Local queue failures must not roll back an order transition or its normal email.
    $log=tempnam(sys_get_temp_dir(),'phone-test-');$previous=ini_set('error_log',$log);
    try{
        db()->exec("CREATE TEMP TRIGGER phone_fixture BEFORE INSERT ON cm_job WHEN NEW.kind='phone_notice'
            BEGIN SELECT RAISE(ABORT,'Private fixture'); END");
        $failed=$sale();q_upd('cm_order',['state'=>'packed'],$failed);
        cm_state($failed,'ready','Test');
        db()->exec('DROP TRIGGER phone_fixture');
        check(cm_order($failed)['state']==='ready'&&!q_val('SELECT COUNT(*) FROM cm_phone_notice'));
        check((bool)q_val('SELECT id FROM cm_job WHERE uniq=?',["order:$failed:".hash('sha256','Готов к выдаче')]));
        check(str_contains(file_get_contents($log),'could not enqueue')&&!str_contains(file_get_contents($log),'Private'));
    }finally{ini_set('error_log',$previous);unlink($log);}
    $notify=static function($sale){
        cm_notify($sale,'Готов к выдаче');cm_notify($sale,'Готов к выдаче');
        $ids=q_all("SELECT id FROM cm_phone_notice WHERE sale=?",[$sale]);
        check(count($ids)===1);
        return q_one("SELECT * FROM cm_job WHERE uniq=?",['phone_notice:'.$ids[0]['id']]);
    };
    $job=$notify($order);cm_phone_opt(false);cm_phone_opt(true);check(!cm_job($job));
    $order=$sale();$job=$notify($order);q_upd('cm_order',['state'=>'done'],$order);check(!cm_job($job));
    $job=$notify($sale());q('UPDATE cm_phone_notice SET created=created-3601 WHERE claimed IS NULL');
    check(!cm_job($job));
    $job=$notify($sale());check(cm_job($job)&&!cm_job($job));
    check(end($sent)['number']===(int)substr($num,1)&&str_contains(end($sent)['text'],'Готов к выдаче'));
    $job=$notify($sale());$response='timeout';
    try{cm_job($job);check(false);}catch(DomainException $e){
        check(!str_contains(cm_safe($e),substr($num,1))&&!str_contains(cm_safe($e),'Secret'));
    }
    $response='ok';check(!cm_job($job)&&!cm_job($notify($sale()))); // sublimit
    check(q_val('SELECT notices FROM cm_phone_quota')===2);
    $pause();cm_phone_request($other,'bind',$pass,true);
    $code=$dispatch();check(cm_phone_link($a)['opted']);
    $result=cm_phone_verify('bind',$code);
    check($result['generation']===3&&cm_phone_link($a)===['mask'=>'•••• 0002','opted'=>false]);
    $login($a);$pause();
    reject(fn()=>cm_phone_remove('incorrect'));
    $cfg['phone']['enabled']=false;
    check(cm_phone_remove($pass)===4&&!cm_phone_link($a)); // available even without the provider
    $cfg['phone']['enabled']=true;
    $login($a);$pause();$response='invalid';cm_phone_request($num,'bind',$pass,true);
    $id=$_SESSION['phone_pending']['id'];
    reject(fn()=>cm_phone_dispatch($id));check(!cm_phone_dispatch($id)&&!cm_phone_link($a));
    $response='ok';cm_phone_cancel();$pause();cm_phone_request($num,'bind',$pass,true);
    $code=$dispatch();cm_phone_verify('bind',$code);
    $pause();$login();cm_phone_request($num,'login');$code=$dispatch();
    $pass='new-fixture-password';cm_confirm(cm_token($a,'reset'),'reset',$pass);
    reject(fn()=>cm_phone_verify('login',$code));check(!cm_phone_link($a));
    $login($a);$pause();
    $cfg['phone']['daily_limit']=q_val('SELECT attempts FROM cm_phone_quota');
    cm_phone_request($num,'bind',$pass,true);$id=$_SESSION['phone_pending']['id'];
    check(!cm_phone_dispatch($id));
    $cfg['phone']['daily_limit']=100;
    check(!cm_phone_dispatch($id));
    cm_phone_cancel();$pause();cm_phone_request($num,'bind',$pass,true);
    $id=$_SESSION['phone_pending']['id'];cm_phone_cancel();
    check(!cm_phone_dispatch($id));
    $pause();cm_phone_request($num,'bind',$pass,true);
    $id=$_SESSION['phone_pending']['id'];
    q('UPDATE cm_phone_challenge SET expires=?',[time()-1]);
    check(!cm_phone_dispatch($id));cm_phone_clean();
    $pause();$login();
    for($i=10;$i<15;$i++){
        cm_phone_request('+790000000'.$i,'login');cm_phone_cancel();
    }
    reject(fn()=>cm_phone_request('+79000000015','login'));
    check(!str_contains(cm_json(q_all('SELECT * FROM cm_event WHERE event LIKE ?',['%SMS%'])),substr($num,1)));
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$saved;$_SESSION=$session;
}
