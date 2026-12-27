<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/notifications.php';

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
    $email=trim($address,' ');
    cm_require(!preg_match('/[\x00-\x20\x7f,;]/',$email)&&substr_count($email,'@')===1,'Укажите один адрес электронной почты.');
    [$local,$domain]=explode('@',$email,2);
    if(preg_match('/[^\x00-\x7f]/',$domain)&&function_exists('idn_to_ascii'))
        $domain=idn_to_ascii($domain,IDNA_DEFAULT,INTL_IDNA_VARIANT_UTS46)?:'';
    $email=strtolower($local.'@'.$domain);
    cm_require(filter_var($email,FILTER_VALIDATE_EMAIL)&&strlen($email)<=254,'Проверьте адрес почты. Для международного домена можно ввести адрес в формате Punycode.');
    return $email;
}
function cm_password(string $pass):string {
    cm_require(mb_check_encoding($pass,'UTF-8')&&!str_contains($pass,chr(0))&&mb_strlen($pass)>=10&&strlen($pass)<=72,'Введите пароль от 10 символов до 72 байт.');
    return password_hash($pass,PASSWORD_DEFAULT);
}
function cm_token(int $customer,string $purpose):string {
    cm_require(in_array($purpose,['verify','reset'],true),'Проверьте тип ссылки.');
    $v=bin2hex(random_bytes(32));
    q_ins('cm_token',['digest'=>hash('sha256',$v),'customer'=>$customer,'purpose'=>$purpose,'expires'=>time()+($purpose==='reset'?1800:86400)]);
    return $v;
}
function cm_mail_token(int $customer,string $purpose):void {
    cm_notice_access($customer,$purpose);
}
function cm_register(string $name,string $email,string $pass,bool $consent):int {
    $name=cm_text($name,80);$email=cm_email($email);$password=cm_password($pass);
    return cm_tx(function()use($name,$email,$password,$consent){
        if(q_val('SELECT id FROM cm_customer WHERE email=?',[$email]))return 0;
        $id=q_ins('cm_customer',compact('name','email','password')+['created'=>time(),'consent'=>(int)$consent,'consent_at'=>$consent?time():null]);
        if($consent)cm_crm_consent_source($id,'register');
        cm_mail_token($id,'verify');
        return $id;
    });
}
function cm_auth(string $email,string $pass):array {
    $email=cm_email($email);
    $r=q_one('SELECT * FROM cm_customer WHERE email=?',[$email]);
    $dummy='$2y$'.str_pad((string)PASSWORD_BCRYPT_DEFAULT_COST,2,'0',STR_PAD_LEFT).'$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    $valid=strlen($pass)<=72&&!str_contains($pass,chr(0))&&password_verify($pass,$r['password']??$dummy);
    cm_require($valid&&$r,'Почта или пароль не совпадают. Проверьте ввод или восстановите пароль.');
    return $r;
}
function cm_confirm(string $token,string $purpose,string $pass=''):void {
    cm_tx(function()use($token,$purpose,$pass){
        cm_require(preg_match('/^[a-f0-9]{64}$/D',$token)&&in_array($purpose,['verify','reset'],true),'Откройте действующую ссылку из письма.');
        $t=q_one('SELECT * FROM cm_token WHERE digest=? AND purpose=? AND expires>?' ,[hash('sha256',$token),$purpose,time()]);
        cm_require($t,'Срок действия ссылки истёк. Запросите новое письмо.');
        $id=$t['customer'];
        if($purpose==='reset'){
            q('UPDATE cm_customer SET password=?,generation=generation+1,verified=1 WHERE id=?',[cm_password($pass),$id]);
            q('DELETE FROM cm_token WHERE customer=?',[$id]);
        }else{
            cm_require($purpose==='verify','Проверьте ссылку.');
            $owner=q_one('SELECT * FROM cm_customer WHERE id=?',[$id]);
            cm_require(strlen($pass)<=72&&!str_contains($pass,chr(0))&&password_verify($pass,$owner['password']),'Введите пароль, который указали при регистрации.');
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
// Compatibility for existing internal callers. Admin launches require a checked preview.
function cm_campaign(string $batch,string $subject,string $body,string $code,int $bonus):int {
    cm_require(preg_match('/^[a-f0-9]{32}$/D',$batch)&&$bonus>=0,'Проверьте параметры рассылки.');
    return cm_tx(function()use($batch,$subject,$body,$code,$bonus){
        $old=q_val('SELECT audience FROM cm_mkt_campaign WHERE batch=?',[$batch]);
        if($old!==null)return $old;
        $input=cm_marketing_input(compact('subject','body','code')+['bonus'=>cm_decimal($bonus)]);
        $view=cm_marketing_snapshot($input);
        cm_marketing_launch(compact('batch','input')+['actor'=>'Система']+$view,true);
        return $view['count'];
    });
}
function cm_send_email(array $payload):bool {
    if(isset($payload['notice']))return cm_notice_send(cm_int($payload['notice'],1,2147483647));
    if(isset($payload['campaign_id']))return cm_marketing_send($payload['campaign_id'],$payload['customer']);
    // Pre-campaign marketing jobs only. Service jobs from old installations are migrated.
    if(empty($payload['marketing'])||empty($payload['customer']))return false;
    $c=q_one('SELECT * FROM cm_customer WHERE id=?',[$payload['customer']]);
    if(!$c||!$c['verified']||!$c['consent']||$c['consent_version']!==($payload['version']??0))return false;
    $url=cm_marketing_link($c);
    if(!$url)return false;
    cm_deliver_email($c['email'],$payload['subject'],$payload['text'],$url,true);
    return true;
}
function cm_deliver_email(string $email,string $subject,string $body,string $url,bool $marketing):void {
    $email=cm_email($email);
    cm_notice_address($url);
    cm_require(mb_check_encoding([$subject,$body],'UTF-8')&&!preg_match('/[\x00-\x1f\x7f]/',$subject)
        &&!str_contains($body,chr(0))&&mb_strlen($subject)<=150,'Проверьте текст уведомления.');
    $link=$marketing?'Отписаться от рассылки':'Открыть на сайте';
    $html='<p>'.nl2br(h($body)).'</p><a href="'.h($url).'">'.$link.'</a>';
    if(cfg('dev')&&cm_cfg('mailer') instanceof Closure){
        try{$ok=cm_cfg('mailer')($email,$subject,$html);}
        catch(CmNoticeTemporary){throw new CmNoticeTemporary('Нет связи с почтовым сервером.');}
        catch(Throwable){$ok=false;}
        cm_require($ok,'Почта не подтвердила отправку.');
        return;
    }
    cm_require(cm_cfg('mail')===true&&cm_cfg('network')===true,'Почта не подключена. Проверьте SMTP и разрешение на отправку.');
    $error=mail_send([$email],$subject,$html,$body."\n\n".$link."\n".$url,'','',$submitted);
    if($error&&!$submitted){
        if(str_starts_with($error,'Нет соединения')||preg_match('/отказ \(4\d\d\)|неполный ответ|ошибка соединения/u',$error))
            throw new CmNoticeTemporary('Нет связи с почтовым сервером. Проверьте SMTP.');
        throw new CmNoticeBlocked('До отправки письма произошла ошибка. Проверьте SMTP.');
    }
    cm_require(!$error,'Почтовый сервер не подтвердил отправку. Проверьте SMTP.');
}

// The public page only queues exact article/brand pairs. Credentials and source
// selection stay on the server, and the worker checks visibility again at send time.
function cm_lookup_pair($sku,$brand):array {
    $sku=cm_code($sku);$brand=cm_code($brand);
    cm_require(preg_match('~^[\pL\pN][\pL\pN ._+/-]{1,63}$~uD',$sku)
        &&preg_match("~^[\\pL\\pN][\\pL\\pN ._+&'/-]{0,63}$~uD",$brand),
        'Укажите артикул и бренд без ссылок и специальных символов. Максимум 64 знака.');
    return [$sku,$brand];
}
function cm_lookup_sources():array {
    if(cm_cfg('network')!==true)return [];
    $apis=cm_cfg('suppliers',[]);$sources=[];
    if(!$apis)return [];
    foreach(q_all("SELECT id,connector FROM cm_supplier WHERE visible=1 AND connector<>'' ORDER BY id") as $s){
        $api=$apis[$s['connector']]??[];
        if(empty($api['token'])||!cm_conn_adapter($api))continue;
        $sources[$s['id']]=$s['connector'];
        if(count($sources)>=5)break;
    }
    return $sources;
}
function cm_lookup_keys(array $sources,string $sku,string $brand):array {
    $keys=[];
    foreach($sources as $id=>$connector)$keys[$id]='lookup:'.hash('sha256',cm_json([$id,$connector,$sku,$brand]));
    return $keys;
}
function cm_lookup_jobs(array $keys):array {
    if(!$keys)return [];
    $params=implode(',',array_fill(0,count($keys),'?'));
    return array_column(q_all("SELECT id,uniq,state,updated FROM cm_job WHERE kind='lookup' AND uniq IN ($params)",array_values($keys)),null,'uniq');
}
function cm_lookup_fresh(int $supplier,string $sku,string $brand):bool {
    $row=q_one('SELECT qty,updated FROM cm_offer WHERE supplier=? AND sku=? AND brand=?',[$supplier,$sku,$brand]);
    return $row&&$row['updated']>=time()-($row['qty']?(int)cm_cfg('offer_ttl',86400):600);
}
function cm_lookup_request($article,$manufacturer):int {
    [$sku,$brand]=cm_lookup_pair($article,$manufacturer);
    return cm_tx(function()use($sku,$brand){
        $sources=cm_lookup_sources();
        cm_require($sources,'Проверка у поставщиков сейчас недоступна.');
        cm_require(rate_hit('cm-lookup:'.ip_hash(),8,600),'Слишком много запросов. Повторите через 10 минут.');
        $keys=cm_lookup_keys($sources,$sku,$brand);
        $jobs=cm_lookup_jobs($keys);
        $pending=[];
        foreach($keys as $supplier=>$key){
            $job=$jobs[$key]??null;
            if($job&&(in_array($job['state'],['pending','retry','running'],true)||$job['updated']>=time()-600))continue;
            if(!cm_lookup_fresh($supplier,$sku,$brand))$pending[$supplier]=$key;
        }
        if(!$pending)return 0;
        $load=q_val("SELECT count(*) FROM cm_job WHERE kind='lookup' AND (created>=? OR state IN ('pending','retry','running'))",[time()-600]);
        cm_require($load+count($pending)<=60,'Сейчас много запросов. Проверьте наличие позже или свяжитесь с менеджером.');
        foreach($pending as $supplier=>$key){
            $payload=compact('supplier','sku','brand')+['connector'=>$sources[$supplier]];
            // Reuse a finished lookup for the same source instead of growing an
            // unbounded history of repeated negative lookups.
            if(isset($jobs[$key]))q_upd('cm_job',['state'=>'pending','attempts'=>0,'error'=>'','next'=>time(),
                'payload'=>cm_json($payload),'created'=>time(),'updated'=>time()],$jobs[$key]['id']);
            else cm_queue('lookup',$key,$payload);
        }
        return count($pending);
    });
}
function cm_lookup_run(array $data):bool {
    [$sku,$brand]=cm_lookup_pair($data['sku'],$data['brand']);
    $id=cm_int($data['supplier'],1,2147483647);
    if((cm_lookup_sources()[$id]??null)!==$data['connector']||cm_lookup_fresh($id,$sku,$brand))return false;
    cm_supplier_load($id,$sku,$brand);
    return true;
}
function cm_lookup_status(array $sources,string $sku,string $brand):string {
    if(!$sources)return 'off';
    $status='finished';
    foreach(cm_lookup_jobs(cm_lookup_keys($sources,$sku,$brand)) as $job){
        if(in_array($job['state'],['pending','retry','running'],true))return 'pending';
        if($job['state']==='review'&&$job['updated']>=time()-600)$status='unavailable';
    }
    return $status;
}
