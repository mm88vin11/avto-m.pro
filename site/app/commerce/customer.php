<?php
if (!defined('AVTOM')) exit;

function cm_session():void {
    cm_require(session_status()===PHP_SESSION_NONE,'Откройте личный кабинет без предпросмотра.');
    $dir=cfg('data_dir').'/customer-sessions';
    if(!is_dir($dir))@mkdir($dir,0700,true);
    cm_require(is_writable($dir),'Личный кабинет временно недоступен. Обратитесь к администратору.');
    session_save_path($dir);
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    ini_set('session.gc_maxlifetime','86400');
    session_name('avtom_customer');
    session_set_cookie_params(['path'=>BASE.'/','secure'=>is_https(),'httponly'=>true,'samesite'=>'Lax']);
    session_start();
    if(($_SESSION['seen']??0)<time()-86400){$_SESSION=[];session_regenerate_id(true);}
    $_SESSION['seen']=time();
    $_SESSION['csrf']??=cm_id();
    $GLOBALS['avtom_admin_user']=null;
}
function cm_email(string $address):string {
    $email=strtolower(trim($address));
    cm_require(filter_var($email,FILTER_VALIDATE_EMAIL)&&strlen($email)<=254,'Проверьте адрес почты.');
    return $email;
}
function cm_password(string $pass):string {
    cm_require(mb_strlen($pass)>=10&&strlen($pass)<=72,'Введите пароль от 10 символов до 72 байт.');
    return password_hash($pass,PASSWORD_DEFAULT);
}
function cm_token(int $customer,string $purpose):string {
    $v=bin2hex(random_bytes(32));
    q_ins('cm_token',['digest'=>hash('sha256',$v),'customer'=>$customer,'purpose'=>$purpose,'expires'=>time()+($purpose==='reset'?1800:86400)]);
    return $v;
}
function cm_mail_token(int $customer,string $purpose):void {
    $token=cm_token($customer,$purpose);
    $verify=$purpose==='verify';
    cm_queue('email',cm_id(),['customer'=>$customer,'subject'=>$verify?'Подтвердите адрес почты':'Смена пароля',
        'text'=>$verify?'Ссылка действует 24 часа. Если вы не регистрировались, проигнорируйте письмо.':'Ссылка действует 30 минут. Если вы не запрашивали смену пароля, ничего не делайте.',
        'url'=>'/account/'.$purpose.'?token='.$token]);
}
function cm_register(string $name,string $email,string $pass,bool $consent):int {
    $name=cm_text($name,80);$email=cm_email($email);$password=cm_password($pass);
    return cm_tx(function()use($name,$email,$password,$consent){
        if(q_val('SELECT id FROM cm_customer WHERE email=?',[$email]))return 0;
        $id=q_ins('cm_customer',compact('name','email','password')+['created'=>time(),'consent'=>(int)$consent,'consent_at'=>$consent?time():null]);
        cm_mail_token($id,'verify');
        return $id;
    });
}
function cm_auth(string $email,string $pass):array {
    $email=cm_email($email);
    $r=q_one('SELECT * FROM cm_customer WHERE email=?',[$email]);
    $valid=password_verify($pass,$r['password']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
    cm_require($valid&&$r,'Почта или пароль не совпадают. Проверьте ввод или восстановите пароль.');
    return $r;
}
function cm_confirm(string $token,string $purpose,string $pass=''):void {
    cm_tx(function()use($token,$purpose,$pass){
        $t=q_one('SELECT * FROM cm_token WHERE digest=? AND purpose=? AND expires>=?',[hash('sha256',$token),$purpose,time()]);
        cm_require($t,'Срок действия ссылки истёк. Запросите новое письмо.');
        $id=$t['customer'];
        if($purpose==='reset'){
            q('UPDATE cm_customer SET password=?,generation=generation+1,verified=1 WHERE id=?',[cm_password($pass),$id]);
            q('DELETE FROM cm_token WHERE customer=?',[$id]);
        }else{
            cm_require($purpose==='verify','Проверьте ссылку.');
            $owner=q_one('SELECT * FROM cm_customer WHERE id=?',[$id]);
            cm_require(password_verify($pass,$owner['password']),'Введите пароль, который указали при регистрации.');
            q('UPDATE cm_customer SET verified=1 WHERE id=?',[$id]);
            q("DELETE FROM cm_token WHERE customer=? AND purpose='verify'",[$id]);
        }
    });
}
function cm_coupon(string $code,string $percent,string $date,int $quota):void {
    $code=cm_code($code);$bp=cm_cents($percent,10000);
    $expires=strtotime($date.' 23:59:59');
    cm_require(preg_match('/^[A-ZА-ЯЁ0-9_-]{3,32}$/uD',$code)&&$bp>0&&$expires>time()&&date('Y-m-d',$expires)===$date,'Проверьте код, процент скидки и дату.');
    cm_require(!q_val('SELECT code FROM cm_coupon WHERE code=?',[$code]),'Промокод уже есть в списке.');
    q_ins('cm_coupon',compact('code','bp','expires')+['quota'=>cm_int($quota,1)]);
}
function cm_campaign(string $batch,string $subject,string $body,string $code,int $bonus):int {
    $subject=cm_text($subject,120);$body=cm_text($body,3000);
    cm_require(!preg_match('/[\r\n]/',$subject)&&preg_match('/^[a-f0-9]{32}$/D',$batch),'Проверьте тему и повторите отправку.');
    if($code!==''){
        $coupon=q_one('SELECT * FROM cm_coupon WHERE code=? AND expires>=? AND quota>0',[cm_code($code),time()]);
        cm_require($coupon,'Выберите действующий промокод.');
        $body.="\nПромокод ".$coupon['code'].' на '.cm_decimal($coupon['bp']).'% до '.date('d.m.Y',$coupon['expires']).'.';
    }
    if($bonus)$body.="\nНачислено бонусов на ".cm_rub($bonus).'.';
    return cm_tx(function()use($batch,$subject,$body,$bonus){
        $n=0;
        foreach(q('SELECT id FROM cm_customer WHERE consent=1 AND verified=1') as $row){
            $customer=$row['id'];$ref="campaign:$batch:$customer";
            if($bonus)cm_entry($customer,null,'Бонусы по акции',0,$bonus,$ref);
            cm_queue('email',$ref,compact('customer','subject')+['text'=>$body,'marketing'=>true,'url'=>'/account/profile']);$n++;
        }
        return $n;
    });
}
function cm_send_email(array $payload):bool {
    $c=q_one('SELECT * FROM cm_customer WHERE id=?',[$payload['customer']]);
    if(!$c||(!empty($payload['marketing'])&&(!$c['verified']||!$c['consent'])))return false;
    if(str_contains($payload['url'],'?token=')){
        $token=substr($payload['url'],strpos($payload['url'],'?token=')+7);
        if(!q_val('SELECT 1 FROM cm_token WHERE digest=? AND customer=? AND expires>=?',[hash('sha256',$token),$c['id'],time()]))return false;
    }
    cm_require(CM_CANONICAL||cfg('dev'),'Укажите постоянный HTTPS-адрес сайта.');
    $url=site_url($payload['url']);
    $link=empty($payload['marketing'])?'Открыть на сайте':'Настроить подписку или отписаться';
    $html='<p>'.nl2br(h($payload['text'])).'</p><a href="'.h($url).'">'.$link.'</a>';
    if(cfg('dev')&&cm_cfg('mailer') instanceof Closure) return cm_cfg('mailer')($c['email'],$payload['subject'],$html);
    cm_require(cm_cfg('mail')===true&&cm_cfg('network')===true,'Почта не подключена. Проверьте SMTP и разрешение на отправку.');
    $error=mail_send($c['email'],$payload['subject'],$html,$payload['text']."\n".$url);
    cm_require(!$error,'Почтовый сервер не подтвердил отправку. Проверьте SMTP.');
    return true;
}
