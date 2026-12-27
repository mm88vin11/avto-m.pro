<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
// Exercise the upgrade with a pending SMS, quota usage and existing email and SMS records.
(static function(){
    $db=new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->exec("PRAGMA foreign_keys=ON;
        CREATE TABLE cm_customer(id INTEGER PRIMARY KEY,email TEXT,password TEXT,generation INTEGER,verified INTEGER);
        CREATE TABLE cm_order(id INTEGER PRIMARY KEY);
        CREATE TABLE cm_token(customer INTEGER,purpose TEXT,expires INTEGER);
        INSERT INTO cm_customer VALUES(13,'old@example.invalid','old',2,1);
        INSERT INTO cm_token VALUES(13,'verify',1000);");
    foreach(['phone','notifications'] as $schema)$db->exec(file_get_contents(APP_DIR.'/commerce/'.$schema.'.sql'));
    $db->exec("INSERT INTO cm_phone_challenge VALUES('request','login',13,2,'lookup','sealed','browser',999,'ready','digest',2);
        INSERT INTO cm_phone_quota VALUES('2026-12-26',10,3);
        INSERT INTO cm_notice VALUES(37,'phone_code:request',13,'sms','login',NULL,'accepted','',1,1,2,999);
        INSERT INTO cm_notice VALUES(53,'verify:first',13,'email','verify',NULL,'queued','',0,1,2,999);
        INSERT INTO cm_notice VALUES(61,'message',13,'email','order',5,'blocked','mail_off',2,1,2,999);");
    $db->beginTransaction();
    $db->exec(file_get_contents(APP_DIR.'/commerce/phone_call.sql'));
    $db->commit();
    $query=static fn($sql)=>$db->query($sql)->fetchColumn();
    check($query("SELECT count(*) FROM cm_phone_challenge WHERE method='sms' AND call_scope='' AND digest='digest' AND tries=2")===1);
    check($query('SELECT count(*) FROM cm_phone_quota WHERE calls=0 AND attempts=10 AND notices=3')===1);
    check($query("SELECT count(*) FROM cm_notice WHERE terms='' AND id IN(37,53,61)")===3);
    check($query("SELECT reason FROM cm_notice WHERE target=5 AND attempts=2 AND id=61")==='mail_off');
    $db->exec("UPDATE cm_customer SET password='new' WHERE id=13");
    check(!$query('SELECT count(*) FROM cm_token')&&!$query('SELECT count(*) FROM cm_phone_challenge'));
    check($query('SELECT state FROM cm_notice WHERE id=53')==='skipped'&&$query('SELECT state FROM cm_notice WHERE id=61')==='blocked');
    $db->exec("UPDATE cm_customer SET email='new@example.invalid' WHERE id=13");
    check($query('SELECT reason FROM cm_notice WHERE id=61')==='changed'&&$query('SELECT state FROM cm_notice WHERE id=37')==='accepted');
    check(!$query('PRAGMA foreign_key_check')&&$query('PRAGMA integrity_check')==='ok');
})();
$saved=$GLOBALS['CFG']['commerce'];$session=$_SESSION??[];$oldUser=$GLOBALS['avtom_admin_user']??null;$originalGet=$_GET;
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];$calls=[];$sms=[];$mode='ok';
    $cfg=['test'=>true,'network'=>false,'mail'=>false,'phone'=>require APP_DIR.'/commerce/phone.example.php',
        'http'=>static function($method,$url,$headers,$body,$binary,$form)use(&$calls,&$sms,&$mode){
            if($url==='https://gate.smsaero.ru/v2/sms/send'){
                $sms[]=$body;
                return ['success'=>true,'data'=>['number'=>$body['number'],'id'=>412,'status'=>0]];
            }
            check($url==='https://api.zadarma.com/v1/verify'&&$method==='POST'&&!$binary&&$form);
            check(array_keys($body)===['channel','code','format','from','language','to']);
            check($body['channel']==='call_code'&&$body['language']==='ru'&&$body['format']==='json');
            check($body['from']==='79000000990'&&preg_match('/^79[0-9]{9}$/D',$body['to']));
            check(is_int($body['code'])&&$body['code']>=100000&&$body['code']<=999999);
            $formString=http_build_query($body,'','&',PHP_QUERY_RFC1738);
            $signed='/v1/verify'.$formString.md5($formString);
            check($headers===['Authorization: dummy-key:'.base64_encode(hash_hmac('sha1',$signed,'dummy-secret'))]);
            $calls[]=$body;
            if($mode==='timeout')throw new CmTransient('PRIVATE '.cm_json([$headers,$body]));
            if($mode==='malformed')return ['status'=>'success'];
            if($mode==='denied')return ['status'=>'error','message'=>cm_json([$headers,$body])];
            return ['status'=>'success','request_id'=>'PRIVATE-TEST'];
        }];
    $clear=static function(){q("DELETE FROM rate WHERE k LIKE 'phone:%'");};
    $clear();q('DELETE FROM cm_phone_quota');
    $number='+79000000999';$password='phone-call-check';
    $id=q_ins('cm_customer',['name'=>'Тест','email'=>'voice@example.invalid','password'=>cm_password($password),'verified'=>1,'created'=>time()]);
    $sessionFor=static function(int $owner=0){
        $_SESSION=['csrf'=>cm_id()];
        if($owner)$_SESSION+=['client'=>$owner,'generation'=>q_val('SELECT generation FROM cm_customer WHERE id=?',[$owner])];
    };
    $sessionFor($id);
    check(!cm_phone_call_enabled()&&!cm_phone_available()&&cm_phone_call_fields()==='');
    $cfg['phone']['enabled']=true;$cfg['phone']['daily_limit']=7;
    $route=['operator'=>'Тестовый оператор','jurisdiction'=>'Тестовая страна','policy_version'=>'test-1','key'=>'dummy-key','secret'=>'dummy-secret',
        'from'=>'79000000990','daily_limit'=>3,'contract_checked'=>true,'route_checked'=>true,'privacy_checked'=>true,'enabled'=>true];
    foreach(['operator'=>'','jurisdiction'=>'<script>','from'=>'+79000000990','privacy_checked'=>false,'contract_checked'=>false,
        'route_checked'=>false,'policy_version'=>'','enabled'=>false,'key'=>"\r\nDENIED",'secret'=>'','daily_limit'=>8] as $k=>$bad){
        $cfg['phone']['call']=[$k=>$bad]+$route;
        check(!cm_phone_call_enabled());
    }
    $cfg['phone']['call']=$route;
    check(cm_phone_call_enabled()&&cm_phone_available()&&!cm_phone_enabled());
    $scope=cm_phone_call_scope();
    $html=cm_phone_call_fields();
    check(str_contains($html,'Тестовый оператор')&&str_contains($html,'Тестовая страна')&&str_contains($html,'за границу'));
    check(str_contains($html,'required')&&!str_contains($html,'checked')&&!str_contains($html,'dummy-'));
    reject(fn()=>cm_phone_request($number,'bind',$password,true));
    reject(fn()=>cm_phone_request($number,'bind',$password,true,true,''));
    reject(fn()=>cm_phone_request($number,'bind',$password,true,true,'old'));
    reject(fn()=>cm_phone_request($number,'bind',$password,false,true,$scope));
    reject(fn()=>cm_phone_request($number,'bind','bad',true,true,$scope));
    check(!$calls&&!$sms);
    $dispatch=static function()use(&$calls){
        $request=$_SESSION['phone_pending']['id'];
        $job=q_one("SELECT * FROM cm_job WHERE uniq=?",['phone_code:'.$request]);
        check(json_decode($job['payload'],true)===['id'=>$request]);
        check(cm_job($job)&&!cm_job($job));
        return (string)end($calls)['code'];
    };
    cm_phone_request($number,'bind',$password,true,true,$scope);
    $code=$dispatch();$request=$_SESSION['phone_pending']['id'];
    $row=q_one('SELECT * FROM cm_phone_challenge WHERE id=?',[$request]);
    $entry=q_one('SELECT * FROM cm_notice WHERE uniq=?',['phone_code:'.$request]);
    check(count($calls)===1&&!$sms&&$calls[0]['to']===substr($number,1));
    check($entry['state']==='accepted'&&$entry['channel']==='call'&&$entry['terms']==='test-1');
    check($row['method']==='call'&&strlen($row['digest'])===64&&$row['digest']!==$code);
    $blob=cm_json([$row,$entry,$_SESSION,q_all("SELECT * FROM cm_job WHERE kind='phone_code'")]);
    foreach(['PRIVATE-TEST',substr($number,1),'dummy-key','dummy-secret','"'.$code.'"'] as $secret)check(!str_contains($blob,$secret));
    $orig=$_SESSION;$_SESSION['csrf']=cm_id();reject(fn()=>cm_phone_verify('bind',$code));$_SESSION=$orig;
    $cfg['phone']['call']['enabled']=false;reject(fn()=>cm_phone_verify('bind',$code));$cfg['phone']['call']=$route;
    check(cm_phone_verify('bind',$code)['id']===$id&&cm_phone_link($id)['mask']==='•••• 0999');
    reject(fn()=>cm_phone_verify('bind',$code));
    $sessionFor();$clear();
    cm_phone_request('+79000000998','login','',false,true,$scope);
    check(cm_phone_pending('login')['method']==='call'&&!q_val('SELECT id FROM cm_phone_challenge WHERE id=?',[$_SESSION['phone_pending']['id']]));
    cm_phone_cancel();
    cm_phone_request($number,'login','',false,true,$scope);
    $request=$_SESSION['phone_pending']['id'];$cfg['phone']['call']['policy_version']='test-2';
    check(!cm_phone_dispatch($request)&&count($calls)===1&&!$sms);
    check(q_val('SELECT reason FROM cm_notice WHERE uniq=?',['phone_code:'.$request])==='skip_call');
    cm_phone_cancel();$clear();$cfg['phone']['call']=$route;
    cm_phone_request($number,'login','',false,true,$scope);
    $loginCode=$dispatch();
    check(cm_phone_verify('login',$loginCode)['id']===$id);
    reject(fn()=>cm_phone_verify('login',$loginCode));
    $clear();$mode='timeout';
    cm_phone_request($number,'login','',false,true,$scope);$request=$_SESSION['phone_pending']['id'];
    try{cm_phone_dispatch($request);check(false);}catch(DomainException $e){
        check(!str_contains($e->getMessage(),'PRIVATE')&&!str_contains($e->getMessage(),substr($number,1)));
    }
    check(count($calls)===3&&!cm_phone_dispatch($request));
    check(q_val('SELECT state FROM cm_notice WHERE uniq=?',['phone_code:'.$request])==='review');
    $job=q_one('SELECT * FROM cm_job WHERE uniq=?',['phone_code:'.$request]);
    q_upd('cm_job',['state'=>'review'],$job['id']);
    reject(fn()=>cm_retry_job($job['id'],'Owner'));
    cm_phone_cancel();$clear();$mode='ok';
    cm_phone_request($number,'login','',false,true,$scope);
    check(!cm_phone_dispatch($_SESSION['phone_pending']['id'])&&count($calls)===3&&!$sms);
    check(q_val("SELECT calls FROM cm_phone_quota")===3&&q_val("SELECT attempts FROM cm_phone_quota")===3);
    cm_phone_cancel();$clear();
    $cfg['phone']+=['notices'=>false];$cfg['phone']['login']='demo@example.invalid';$cfg['phone']['key']='DEMO';$cfg['phone']['sign']='AVTO-M';
    check(cm_phone_enabled()&&cm_phone_call_enabled()&&!str_contains(cm_phone_call_fields(),'required'));
    cm_phone_request($number,'login');
    check(cm_phone_dispatch($_SESSION['phone_pending']['id'])&&count($sms)===1&&count($calls)===3);
    check(q_val('SELECT calls FROM cm_phone_quota')===3&&q_val('SELECT attempts FROM cm_phone_quota')===4);
    cm_phone_cancel();
    cm_phone_request($number,'login','',false,true,$scope);
    check(!q_val("SELECT 1 FROM cm_phone_challenge WHERE id=?",[$_SESSION['phone_pending']['id']]));
    cm_phone_cancel();$clear();
    $cfg['phone']['call']['daily_limit']=7;
    foreach(['denied','malformed'] as $case){
        $mode=$case;
        cm_phone_request($number,'login','',false,true,$scope);
        reject(fn()=>cm_phone_dispatch($_SESSION['phone_pending']['id']));
        cm_phone_cancel();$clear();
    }
    $mode='ok';q("UPDATE cm_phone_quota SET attempts=7");
    cm_phone_request($number,'login','',false,true,$scope);
    check(!cm_phone_dispatch($_SESSION['phone_pending']['id'])&&count($calls)===5&&count($sms)===1);
    $_GET=['notices'=>'1','channel'=>'call'];$GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'Тест','id'=>1];
    $html=(static function(){
        ob_start();try{require APP_DIR.'/commerce/admin_notices.php';}finally{$view=ob_get_clean();}
        return $view;
    })();
    check(str_contains($html,'Разрешён один звонок')&&str_contains($html,'test-1'));
    check(!str_contains($html,substr($number,1))&&!str_contains($html,'PRIVATE')&&!str_contains($html,'dummy-'));
    $cfg['test']=false;check(!cm_phone_call_enabled());
}finally{
    db()->rollBack();$GLOBALS['CFG']['commerce']=$saved;$_SESSION=$session;
    $GLOBALS['avtom_admin_user']=$oldUser;$_GET=$originalGet;
}
