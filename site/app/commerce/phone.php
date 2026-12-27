<?php
if(!defined('AVTOM'))exit;

require_once __DIR__.'/phone_call.php';

const CM_PHONE_UNAVAILABLE='Вход по телефону сейчас недоступен. Войдите по почте и паролю.';
const CM_PHONE_WRONG='Код не подошёл или уже недействителен. Проверьте цифры или запросите новый код.';
const CM_PHONE_LIMIT='Слишком много попыток. Попробуйте позже или войдите по почте.';
const CM_PHONE_EVENTS=['ready'=>'Готов к выдаче','shipped'=>'Передан в доставку','cancelled'=>'Заказ отменён'];

function cm_phone_base():bool {
    $c=cm_cfg('phone',[]);
    $test=cfg('dev')&&cm_cfg('test')===true&&cm_cfg('http') instanceof Closure;
    return ($c['enabled']??false)===true&&($test||(!cfg('dev')&&CM_CANONICAL&&cm_cfg('network')===true&&(PHP_SAPI==='cli'||is_https())))
        &&extension_loaded('openssl')&&PHP_INT_SIZE>=8&&is_int($c['daily_limit']??null)&&$c['daily_limit']>0;
}
function cm_phone_enabled(bool $notices=false):bool {
    $c=cm_cfg('phone',[]);
    if(!cm_phone_base()||($notices&&($c['notices']??false)!==true))return false;
    if($notices&&(!is_int($c['notice_limit']??null)||$c['notice_limit']<1))return false;
    return is_string($c['login']??null)&&filter_var($c['login'],FILTER_VALIDATE_EMAIL)
        &&is_string($c['key']??null)&&trim($c['key'])!==''
        &&is_string($c['sign']??null)&&preg_match('/^[a-zA-Z0-9 ._-]{1,11}$/D',$c['sign'])&&trim($c['sign'])!=='';
}
function cm_phone_key(string $purpose):string {
    $salt=secret_salt();
    cm_require(strlen($salt)>=24,CM_PHONE_UNAVAILABLE);
    return hash_hkdf('sha256',$salt,32,'avtom/commerce/phone/v1/'.$purpose);
}
function cm_phone_hash(string $purpose,string $message):string {
    return hash_hmac('sha256',$message,cm_phone_key($purpose));
}
function cm_phone_seal(string $phone,int $customer):string {
    $iv=random_bytes(12);
    $body=openssl_encrypt($phone,'aes-256-gcm',cm_phone_key('link'),OPENSSL_RAW_DATA,$iv,$tag,(string)$customer);
    cm_require($body!==false&&strlen($tag)===16,CM_PHONE_UNAVAILABLE);
    return base64_encode($iv.$tag.$body);
}
function cm_phone_open(array $row):string {
    $v=base64_decode($row['sealed'],true);
    cm_require($v!==false&&strlen($v)===40,CM_PHONE_UNAVAILABLE);
    $phone=openssl_decrypt(substr($v,28),'aes-256-gcm',cm_phone_key('link'),OPENSSL_RAW_DATA,
        substr($v,0,12),substr($v,12,16),(string)$row['customer']);
    cm_require(is_string($phone)&&preg_match('/^\+79\d{9}$/D',$phone)&&hash_equals($row['lookup'],cm_phone_hash('lookup',$phone)),CM_PHONE_UNAVAILABLE);
    return $phone;
}
function cm_phone_link(int $customer):?array {
    $row=q_one('SELECT * FROM cm_phone_link WHERE customer=?',[$customer]);
    if(!$row)return null;
    try{$mask='•••• '.substr(cm_phone_open($row),-4);}
    catch(Throwable){$mask='Номер недоступен';}
    return ['mask'=>$mask,'opted'=>$row['subscription']!==''];
}
function cm_phone_clean():void {
    q('DELETE FROM cm_phone_challenge WHERE expires<=?',[time()]);
    q('DELETE FROM cm_phone_quota WHERE day<?',[gmdate('Y-m-d',time()-90*86400)]);
    q("UPDATE cm_phone_notice SET subscription='' WHERE created<? AND subscription<>''",[time()-86400]);
}

// The browser keeps an opaque challenge ID. The OTP, recipient and account ID
// never cross the job queue. A different session cannot redeem a leaked job ID.
function cm_phone_browser():string {
    cm_require(!empty($_SESSION['csrf']),CM_PHONE_WRONG);
    return cm_phone_hash('browser',$_SESSION['csrf']);
}
function cm_phone_owner():array {
    $owner=q_one('SELECT * FROM cm_customer WHERE id=? AND generation=? AND verified=1',
        [$_SESSION['client']??0,$_SESSION['generation']??0]);
    cm_require($owner,'Войдите по почте и подтвердите её в профиле.');
    return $owner;
}
function cm_phone_recheck(string $password):array {
    $owner=cm_phone_owner();
    $allow=cm_tx(fn()=>rate_hit('phone:password:'.ip_hash(),10,900)&&rate_hit('phone:owner:'.$owner['id'],6,900));
    cm_require($allow,CM_PHONE_LIMIT);
    cm_require(strlen($password)<=72&&!str_contains($password,chr(0))&&password_verify($password,$owner['password']),'Проверьте текущий пароль от кабинета.');
    return $owner;
}
function cm_phone_pending(string $purpose):?array {
    $pending=$_SESSION['phone_pending']??null;
    if(!$pending||$pending['purpose']!==$purpose||$pending['until']<=time())return null;
    return $pending;
}
function cm_phone_cancel():void {
    if($id=$_SESSION['phone_pending']['id']??null){
        q('DELETE FROM cm_phone_challenge WHERE id=? AND browser=?',[$id,cm_phone_browser()]);
        unset($_SESSION['phone_pending']);
    }
}
function cm_phone_request(string $input,string $purpose,string $password='',bool $agree=false,bool $call=false,string $scope=''):void {
    $method=$call?'call':'sms';
    $scope=$call?$scope:'';
    cm_require(cm_phone_method_enabled($method,$scope),CM_PHONE_UNAVAILABLE);
    cm_require(!cm_phone_pending($purpose),'Сначала отмените предыдущий запрос.');
    $binding=$purpose==='bind';
    cm_require(($binding&&$agree)||($purpose==='login'&&empty($_SESSION['client'])),'Подтвердите привязку номера.');
    $phone=cm_phone($input);
    cm_require(preg_match('/^\+79\d{9}$/D',$phone),'Введите российский мобильный номер, например +7 900 000-00-00.');
    $owner=$binding?cm_phone_recheck($password):null;
    $id=cm_id();$until=time()+300;$browser=cm_phone_browser();
    $lookup=cm_phone_hash('lookup',$phone);
    $ok=cm_tx(function()use($id,$purpose,$browser,$lookup,$owner,$phone,$until,$method,$scope){
        if(!rate_hit('phone:ip:'.ip_hash(),12,1800)||!rate_hit('phone:browser:'.$browser,5,1800))return false;
        if($owner){
            $current=cm_phone_owner();
            cm_require($current['id']===$owner['id']&&$current['generation']===$owner['generation'],CM_PHONE_WRONG);
            if(!rate_hit('phone:bind:'.$owner['id'],4,1800))return false;
        }
        // Unknown numbers, collisions, throttled numbers and accepted requests share one screen.
        if(!rate_hit('phone:minute:'.$lookup,1,59)||!rate_hit('phone:half:'.$lookup,4,1800)||
            !rate_hit('phone:day:'.$lookup,10,86400))return true;
        if($method==='call'&&!rate_hit('phone:call:'.$lookup,3,86400))return true;
        $found=q_one('SELECT c.id,c.generation FROM cm_phone_link l JOIN cm_customer c ON c.id=l.customer WHERE l.lookup=? AND c.verified=1',[$lookup]);
        if((bool)$owner===(bool)$found)return true;
        $c=$owner??$found;
        q_ins('cm_phone_challenge',['id'=>$id,'purpose'=>$purpose,'customer'=>$c['id'],'generation'=>$c['generation'],
            'lookup'=>$lookup,'sealed'=>cm_phone_seal($phone,$c['id']),'browser'=>$browser,'expires'=>$until,'method'=>$method,'call_scope'=>$scope]);
        $notice=cm_notice_add("phone_code:$id",$c['id'],$method,$purpose,null,$until);
        if($method==='call')q('UPDATE cm_notice SET terms=? WHERE id=?',[cm_cfg('phone')['call']['policy_version'],$notice]);
        cm_queue('phone_code',"phone_code:$id",['id'=>$id]);
        return true;
    });
    cm_require($ok,CM_PHONE_LIMIT);
    cm_phone_cancel();
    $_SESSION['phone_pending']=compact('id','purpose','until','method')+['mask'=>'•••• '.substr($phone,-4)];
}
function cm_phone_current(string $id,string $state):?array {
    return q_one("SELECT p.* FROM cm_phone_challenge p JOIN cm_customer c ON c.id=p.customer
        WHERE p.id=? AND p.state=? AND p.expires>? AND c.verified=1 AND p.generation=c.generation AND
        ((p.purpose='bind' AND NOT EXISTS (SELECT 1 FROM cm_phone_link l WHERE l.lookup=p.lookup))
        OR (p.purpose='login' AND EXISTS (SELECT 1 FROM cm_phone_link l WHERE l.lookup=p.lookup AND l.customer=c.id)))",
        [$id,$state,time()]);
}
function cm_phone_reserve(bool $notice=false,bool $call=false):bool {
    $day=gmdate('Y-m-d',time()+10800);
    $cfg=cm_cfg('phone');
    $q=q_one('SELECT * FROM cm_phone_quota WHERE day=?',[$day])??['attempts'=>0,'notices'=>0,'calls'=>0];
    if($q['attempts']>=$cfg['daily_limit']||($notice&&$q['notices']>=$cfg['notice_limit']))return false;
    if($call&&($notice||$q['calls']>=($cfg['call']['daily_limit']??0)||!rate_hit('phone:provider:call',90,60)))return false;
    q('INSERT INTO cm_phone_quota(day,attempts,notices,calls) VALUES(?,1,?,?)
        ON CONFLICT(day) DO UPDATE SET attempts=attempts+1,notices=notices+excluded.notices,calls=calls+excluded.calls',
        [$day,(int)$notice,(int)$call]);
    if($q['attempts']+1===(int)ceil($cfg['daily_limit']*0.8))cm_log('Использовано 80% дневного лимита SMS и звонков',$day);
    if($call&&$q['calls']+1===(int)ceil($cfg['call']['daily_limit']*0.8))cm_log('Использовано 80% дневного лимита звонков',$day);
    return true;
}
function cm_phone_send(string $phone,string $text):void {
    cm_require(cm_phone_enabled()&&mb_strlen($text)<=70,CM_PHONE_UNAVAILABLE);
    $c=cm_cfg('phone');
    try{
        $r=cm_http('POST','https://gate.smsaero.ru/v2/sms/send',
            ['Authorization: Basic '.base64_encode($c['login'].':'.$c['key'])],
            ['number'=>(int)substr($phone,1),'sign'=>$c['sign'],'text'=>$text]);
        $data=$r['data']??null;
        if(($r['success']??null)===true&&is_array($data)&&is_scalar($data['number']??null)&&
            (string)$data['number']===substr($phone,1)&&filter_var($data['id']??null,FILTER_VALIDATE_INT)>0&&
            in_array($data['status']??null,[0,1,'0','1'],true))return;
    }catch(Throwable){}
    // Gateways may echo the number, credentials and full text. Never log those details.
    throw new DomainException('SMS не подтверждено провайдером. Сверьте результат в SMS Aero. Не отправляйте повторно.');
}
function cm_phone_dispatch(string $id):bool {
    return cm_notice_sms("phone_code:$id",fn()=>cm_phone_code_attempt($id));
}
function cm_phone_code_attempt(string $id):bool {
    $row=cm_tx(function()use($id){
        $p=cm_phone_current($id,'queued');
        if(!$p)return null;
        if(!cm_phone_method_enabled($p['method'],$p['call_scope'])||$p['expires']<=time()+20||
            !cm_phone_reserve(false,$p['method']==='call')){
            q('DELETE FROM cm_phone_challenge WHERE id=?',[$id]);
            return null;
        }
        q("UPDATE cm_phone_challenge SET state='sending' WHERE id=?",[$id]);
        return $p;
    });
    if(!$row)return false;
    $code=(string)random_int(100000,999999);
    $label=$row['purpose']==='bind'?'привязки телефона':'входа';
    try{
        if($row['method']==='call')cm_phone_call_send(cm_phone_open($row),$code,$row['call_scope']);
        else cm_phone_send(cm_phone_open($row),"AVTO-M. Код $label: $code. Никому не сообщайте.");
    }catch(Throwable $e){
        q('DELETE FROM cm_phone_challenge WHERE id=?',[$id]);
        throw $e;
    }
    $digest=cm_phone_hash('code',$id.$row['browser'].$code);
    q("UPDATE cm_phone_challenge SET state='ready',digest=? WHERE id=? AND state='sending'",[$digest,$id]);
    return true;
}
function cm_phone_change(int $customer,bool $bind):int {
    // The trigger removes the old link and all outstanding challenges in this transaction.
    q('UPDATE cm_customer SET generation=generation+1 WHERE id=?',[$customer]);
    cm_notice_email('security:'.cm_id(),$customer,$bind?'bind':'unbind');
    return (int)q_val('SELECT generation FROM cm_customer WHERE id=?',[$customer]);
}
function cm_phone_verify(string $purpose,string $code):array {
    cm_require(cm_phone_available(),CM_PHONE_UNAVAILABLE);
    $pending=cm_phone_pending($purpose);
    cm_require($pending,CM_PHONE_WRONG);
    $id=$pending['id'];$browser=cm_phone_browser();
    $result=cm_tx(function()use($id,$browser,$purpose,$code){
        if(!rate_hit('phone:verify:'.ip_hash(),30,900)||!rate_hit('phone:check:'.$browser,15,900))return false;
        $p=cm_phone_current($id,'ready');
        if(!$p||!hash_equals($p['browser'],$browser)||$p['purpose']!==$purpose||
            !cm_phone_method_enabled($p['method'],$p['call_scope']))return null;
        if(!preg_match('/^\d{6}$/D',$code)||!hash_equals($p['digest'],cm_phone_hash('code',$id.$browser.$code))){
            if($p['tries']>=4)q('DELETE FROM cm_phone_challenge WHERE id=?',[$id]);
            else q('UPDATE cm_phone_challenge SET tries=tries+1 WHERE id=?',[$id]);
            return null;
        }
        $customer=$p['customer'];$generation=$p['generation'];
        if($purpose==='bind'){
            $c=cm_phone_owner();
            if($c['id']!==$customer||$c['generation']!==$generation)return null;
            cm_phone_open($p);
            $generation=cm_phone_change($customer,true);
            q_ins('cm_phone_link',['customer'=>$customer,'lookup'=>$p['lookup'],'sealed'=>$p['sealed'],'verified_at'=>time(),'changed'=>time()]);
        }else{
            if(!empty($_SESSION['client']))return null;
            q('DELETE FROM cm_phone_challenge WHERE id=?',[$id]);
        }
        return ['id'=>$customer,'generation'=>$generation];
    });
    // Failed guesses must commit even though the caller sees an error.
    cm_require($result!==false,CM_PHONE_LIMIT);
    cm_require($result,CM_PHONE_WRONG);
    unset($_SESSION['phone_pending']);
    return $result;
}
function cm_phone_remove(string $password):int {
    $owner=cm_phone_recheck($password);
    return cm_tx(function()use($owner){
        $c=cm_phone_owner();
        cm_require($owner['id']===$c['id']&&$owner['generation']===$c['generation']&&
            q_val('SELECT customer FROM cm_phone_link WHERE customer=?',[$c['id']]),'Обновите страницу профиля.');
        return cm_phone_change($c['id'],false);
    });
}
function cm_phone_opt(bool $enabled):void {
    cm_require(!$enabled||cm_phone_enabled(true),'SMS о заказах сейчас недоступны.');
    cm_tx(function()use($enabled){
        $owner=cm_phone_owner();
        $link=cm_phone_link($owner['id']);
        cm_require($link,'Сначала подтвердите номер.');
        if($link['opted']!==$enabled)q('UPDATE cm_phone_link SET subscription=?,changed=? WHERE customer=?',[$enabled?cm_id():'',time(),$owner['id']]);
    });
}

// Only site orders and the allowlist of customer-facing transitions can send SMS.
function cm_phone_notify(array $o,string $event):void {
    if($o['market']!=='site'||empty($o['customer'])||!cm_phone_enabled(true)||
        (CM_PHONE_EVENTS[$o['state']]??null)!==$event)return;
    try{
        db()->exec('SAVEPOINT phone_enqueue');
        cm_phone_enqueue_notice($o);
        db()->exec('RELEASE phone_enqueue');
    }catch(Throwable){
        try{db()->exec('ROLLBACK TO phone_enqueue; RELEASE phone_enqueue');}catch(Throwable){}
        error_log('commerce: could not enqueue order SMS');
    }
}
function cm_phone_enqueue_notice(array $o):void {
    $sub=q_val('SELECT subscription FROM cm_phone_link WHERE customer=?',[$o['customer']]);
    if(!$sub)return;
    $id=cm_id();
    q('INSERT INTO cm_phone_notice(id,sale,event,subscription,created) VALUES(?,?,?,?,?) ON CONFLICT(sale,event) DO NOTHING',
        [$id,$o['id'],$o['state'],$sub,time()]);
    if(q_val('SELECT id FROM cm_phone_notice WHERE id=?',[$id])){
        cm_notice_add("phone_notice:$id",$o['customer'],'sms','order',$o['id'],time()+3600);
        cm_queue('phone_notice',"phone_notice:$id",['id'=>$id]);
    }
}
function cm_phone_notice_send(array $data):bool {
    return cm_notice_sms('phone_notice:'.$data['id'],fn()=>cm_phone_notice_attempt($data));
}
function cm_phone_notice_attempt(array $data):bool {
    $row=cm_tx(function()use($data){
        $id=$data['id'];
        $notice=q_one("SELECT n.event,n.sale,l.* FROM cm_phone_notice n JOIN cm_order o ON o.id=n.sale
            JOIN cm_phone_link l ON l.customer=o.customer JOIN cm_customer c ON c.id=l.customer
            WHERE n.id=? AND n.claimed IS NULL AND n.subscription<>'' AND l.subscription=n.subscription
            AND c.verified=1 AND o.market='site' AND o.state=n.event AND n.created>?",[$id,time()-3600]);
        q("UPDATE cm_phone_notice SET claimed=?,subscription='' WHERE id=? AND claimed IS NULL",[time(),$id]);
        if(!$notice||!isset(CM_PHONE_EVENTS[$notice['event']])||!cm_phone_enabled(true)||!cm_phone_reserve(true))return null;
        return $notice;
    });
    if(!$row)return false;
    $text=CM_PHONE_EVENTS[$row['event']];
    cm_phone_send(cm_phone_open($row),"AVTO-M. Заказ №".$row['sale'].". $text.");
    return true;
}
