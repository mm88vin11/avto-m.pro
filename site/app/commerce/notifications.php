<?php
if(!defined('AVTOM'))exit;

// A retry is allowed only when the transport definitely did not submit the message.
class CmNoticeTemporary extends CmTransient {}
class CmNoticeBlocked extends DomainException {}
const CM_NOTICE_TOPIC=[
    'verify'=>'Подтверждение адреса','reset'=>'Восстановление пароля','bind'=>'Привязка телефона',
    'unbind'=>'Отвязка телефона','login'=>'Код входа','order'=>'Статус заказа','payment'=>'Оплата заказа',
    'return'=>'Возврат по заказу','shipping'=>'Доставка заказа','supply'=>'Ответ по поставке',
];
const CM_NOTICE_STATES=['queued'=>'В очереди','sending'=>'Отправляется','accepted'=>'Принято сервисом',
    'blocked'=>'Отправка остановлена','review'=>'Требует сверки','skipped'=>'Пропущено'];
const CM_NOTICE_REASON=[
    'changed'=>'Изменились данные или настройки','expired'=>'Истёк срок отправки','connect'=>'Нет связи с почтовым сервером',
    'off'=>'Проверьте подключение почты','refused'=>'Проверьте адрес и настройки почты','unknown'=>'Сервис не подтвердил результат',
    'skip_sms'=>'SMS недоступно, истекло или отменено','skip_call'=>'Звонок отменён, просрочен или недоступен','replaced'=>'Запрошена новая ссылка','verified'=>'Адрес уже подтверждён','limit'=>'Исчерпаны попытки отправки',
];

function cm_access_field(string $section):string {
    cm_require(in_array($section,['verify','reset'],true),'Проверьте ссылку из письма.');
    $value=$_POST['token']??$_GET['token']??'';
    if(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value))$value='';
    return '<div data-access-field>'.cm_field('token','Код из ссылки в письме',$value,'text',true,
        'id="cm-access-token" maxlength="64" autocomplete="off" spellcheck="false"').
        '<small>Если ссылка не открылась автоматически, скопируйте часть после знака # из письма.</small></div>'.
        '<script src="'.h(asset('js/access-link.js')).'"></script>';
}
function cm_notice_link(string $path):string {
    cm_require(preg_match('~^/account/(?:orders(?:\?id=[1-9][0-9]*)?|requests\?id=[1-9][0-9]*|forgot|profile|(?:verify|reset|unsubscribe)#[a-f0-9]{64})$~D',$path),
        'Проверьте ссылку для уведомления.');
    $url=site_url($path);
    cm_require((CM_CANONICAL||cfg('dev'))&&filter_var($url,FILTER_VALIDATE_URL)&&!parse_url($url,PHP_URL_USER)
        &&!parse_url($url,PHP_URL_PASS)&&!preg_match('~[\x00-\x20\\\\]~',$url)
        &&parse_url($url,PHP_URL_FRAGMENT)===(str_contains($path,'#')?explode('#',$path,2)[1]:null)
        &&parse_url($url,PHP_URL_QUERY)===parse_url($path,PHP_URL_QUERY),
        'Проверьте постоянный HTTPS-адрес сайта.');
    return $url;
}
function cm_notice_address(string $url):void {
    $base=rtrim((string)cfg('site_url'),'/');
    cm_require($base!==''&&str_starts_with($url,$base.'/')&&hash_equals($url,cm_notice_link(substr($url,strlen($base)))),
        'Проверьте адрес ссылки.');
}
function cm_notice_add(string $uniq,int $customer,string $channel,string $topic,?int $target,int $expires):int {
    cm_require(isset(CM_NOTICE_TOPIC[$topic]),'Проверьте тип уведомления.');
    $now=time();
    q("INSERT INTO cm_notice(uniq,customer,channel,topic,target,state,created,updated,expires)
        VALUES(?,?,?,?,?,'queued',?,?,?) ON CONFLICT(uniq) DO NOTHING",[$uniq,$customer,$channel,$topic,$target,$now,$now,$expires]);
    return (int)q_val('SELECT id FROM cm_notice WHERE uniq=?',[$uniq]);
}
function cm_notice_email(string $uniq,int $customer,string $topic,?int $target=null,int $ttl=86400):void {
    cm_tx(function()use($uniq,$customer,$topic,$target,$ttl){
        $id=cm_notice_add($uniq,$customer,'email',$topic,$target,time()+$ttl);
        if(q_val("SELECT 1 FROM cm_notice WHERE id=? AND state='queued'",[$id]))
            cm_queue('email',$uniq,['notice'=>$id,'access'=>in_array($topic,['verify','reset'],true)]);
    });
}
function cm_notice_access(int $id,string $purpose):bool {
    cm_require(in_array($purpose,['verify','reset'],true),'Проверьте действие с адресом.');
    return cm_tx(function()use($id,$purpose){
        $user=q_one('SELECT verified FROM cm_customer WHERE id=?',[$id]);
        if(!$user||($purpose==='verify'&&$user['verified']))return false;
        $latest=q_one('SELECT n.*,j.state job_state FROM cm_notice n LEFT JOIN cm_job j ON j.uniq=n.uniq WHERE n.customer=? AND n.channel=? AND n.topic=? ORDER BY n.id DESC LIMIT 1',[$id,'email',$purpose]);
        if($latest&&($latest['created']>time()-60||($latest['state']==='queued'&&$latest['expires']>time()+60&&in_array($latest['job_state'],['pending','running','retry'],true))
            ||($latest['state']==='sending'&&$latest['updated']>time()-900)))return false;
        if(!rate_hit('access:'.$id.':'.$purpose,5,3600))return false;
        q("UPDATE cm_notice SET state='skipped',reason='replaced',updated=? WHERE customer=? AND topic=? AND state IN ('queued','blocked')",
            [time(),$id,$purpose]);
        cm_notice_email('access:'.cm_id(),$id,$purpose,null,$purpose==='verify'?86400:1800);
        return true;
    });
}
function cm_notice_order_topic(string $event):string {
    $text=mb_strtolower($event);
    if(str_contains($text,'возврат')||str_contains($text,'выплат'))return 'return';
    if(str_contains($text,'оплат'))return 'payment';
    if(str_contains($text,'отправление')||str_contains($text,'доставк'))return 'shipping';
    return 'order';
}
// An optional alert must not roll back a paid order or a supplier's reply.
// Access and security messages remain atomic with the related account changes.
function cm_notice_update(string $key,int $customer,string $topic,int $target):void {
    try{
        cm_tx(function()use($key,$customer,$topic,$target){
            db()->exec('SAVEPOINT alert_enqueue');
            try{
                cm_notice_email($key,$customer,$topic,$target);
                db()->exec('RELEASE alert_enqueue');
            }catch(Throwable $e){
                db()->exec('ROLLBACK TO alert_enqueue; RELEASE alert_enqueue');
                throw $e;
            }
        });
    }catch(Throwable){
        error_log('commerce: could not enqueue status email');
    }
}
function cm_notice_order(array $order,string $event):void {
    if($order['market']!=='site'||empty($order['customer']))return;
    // Tracking numbers, sums and payment references belong only in the signed-in account.
    $key='order:'.$order['id'].':'.hash('sha256',$event);
    cm_notice_update($key,$order['customer'],cm_notice_order_topic($event),$order['id']);
}
function cm_notice_supply(int $customer,int $request,int $revision):void {
    cm_notice_update("supply:$request:$revision",$customer,'supply',$request);
}
function cm_notice_mark(int $id,string $state,string $reason=''):void {
    q("UPDATE cm_notice SET state=?,reason=?,updated=? WHERE id=? AND state IN ('queued','sending','blocked')",
        [$state,$reason,time(),$id]);
}
function cm_notice_sms(string $uniq,callable $send):bool {
    $voice=q_val('SELECT channel FROM cm_notice WHERE uniq=?',[$uniq])==='call';
    $id=cm_tx(function()use($uniq){
        $row=q_one('SELECT id,state FROM cm_notice WHERE uniq=?',[$uniq]);
        if(!$row)return 0; // Already queued before this migration.
        if($row['state']!=='queued')return null;
        q("UPDATE cm_notice SET state='sending',updated=?,attempts=attempts+1 WHERE id=?",[time(),$row['id']]);
        return $row['id'];
    });
    if($id===null)return false;
    try{$ok=$send();}
    catch(Throwable $e){
        if($id)cm_notice_mark($id,'review','unknown');
        throw new DomainException($voice?'Оператор не подтвердил звонок. Сверьте результат.':'SMS не подтверждено провайдером. Проверьте результат в кабинете оператора.');
    }
    if($id)cm_notice_mark($id,$ok?'accepted':'skipped',$ok?'':($voice?'skip_call':'skip_sms'));
    return $ok;
}
function cm_notice_message(array $row):?array {
    $kind=$row['topic'];$customer=$row['customer'];$target=$row['target'];
    $subject=CM_NOTICE_TOPIC[$kind].' · AVTO-M';$token=null;
    if(in_array($kind,['verify','reset'],true)){
        $token=cm_token($customer,$kind);
        q('UPDATE cm_token SET expires=? WHERE digest=?',[$row['expires'],hash('sha256',$token)]);
        $text=($kind==='verify'?'Подтвердите электронную почту для входа в кабинет AVTO-M. Потребуется пароль, заданный при регистрации.':
            'Вы запросили смену пароля в кабинете AVTO-M. Для смены задайте новый пароль на сайте.').
            "\n\nСсылка действует до ".date('d.m.Y H:i',$row['expires'])." по Москве. Никому не пересылайте письмо. Если вы не запрашивали ссылку, проигнорируйте его.";
        $path='/account/'.$kind.'#'.$token;
    }elseif(in_array($kind,['bind','unbind'],true)){
        $text=($kind==='bind'?'Подключён вход по коду на телефон.':'Вход по коду на телефон отключён.').' Если вы этого не делали, сразу сбросьте пароль по почте.';
        $path='/account/forgot';
    }elseif($kind==='supply'){
        if(!q_val('SELECT id FROM cm_request WHERE id=? AND customer=?',[$target,$customer]))return null;
        $subject='Запрос поставки №'.$target;
        $text='Магазин обновил ответ. Посмотрите текущие условия в личном кабинете.';
        $path='/account/requests?id='.$target;
    }else{
        $o=q_one("SELECT state,payment FROM cm_order WHERE id=? AND market='site' AND customer=?",[$target,$customer]);
        if(!$o)return null;
        $subject=CM_NOTICE_TOPIC[$kind].' №'.$target;
        $text='Обновление по заказу №'.$target.".\nСостояние заказа — ".CM_STATE[$o['state']].".\nОплата — ".
            CM_PAY[$o['payment']].".\n\nПодробности доступны в личном кабинете.";
        $path='/account/orders?id='.$target;
    }
    return compact('subject','text','path','token')+['email'=>$row['email']];
}

function cm_notice_ready():bool {
    if(cfg('dev')&&cm_cfg('test')&&cm_cfg('mailer') instanceof Closure)return true;
    if(!cm_marketing_ready())return false;
    $config=mail_conf();
    return !empty($config['host'])&&filter_var($config['from'],FILTER_VALIDATE_EMAIL)
        &&in_array($config['secure'],['ssl','tls','auto'],true);
}
function cm_notice_claim(int $id):?array {
    $r=q_one("SELECT n.*,c.email,c.verified,j.state job_state FROM cm_notice n
        JOIN cm_customer c ON c.id=n.customer LEFT JOIN cm_job j ON j.uniq=n.uniq
        WHERE n.id=? AND n.channel='email'",[$id]);
    if(!$r||($r['state']!=='queued'&&!($r['state']==='blocked'&&$r['reason']==='connect'&&$r['job_state']==='running')))return null;
    $reason='';
    if($r['expires']<=time()+30)$reason='expired';
    elseif($r['topic']==='verify'&&$r['verified'])$reason='verified';
    elseif(!$r['verified']&&!in_array($r['topic'],['verify','reset'],true))$reason='changed';
    if($reason!==''){
        cm_notice_mark($id,'skipped',$reason);
        return null;
    }
    if($r['attempts']>=6){
        cm_notice_mark($id,'blocked','limit');
        return ['limit'=>true];
    }
    if(!cm_notice_ready()){
        cm_notice_mark($id,'blocked','off');
        return ['blocked'=>true];
    }
    $message=cm_notice_message($r);
    if(!$message){
        cm_notice_mark($id,'skipped','changed');
        return null;
    }
    q("UPDATE cm_notice SET state='sending',reason='',attempts=attempts+1,updated=? WHERE id=?",[time(),$id]);
    return $message;
}
function cm_notice_send(int $id):bool {
    $mail=cm_tx(fn()=>cm_notice_claim($id));
    if(!$mail)return false;
    if(!empty($mail['limit']))throw new CmNoticeBlocked('Исчерпаны попытки отправки.');
    if(!empty($mail['blocked']))throw new CmNoticeBlocked('Почта отключена. Проверьте настройки перед повтором.');
    $token=$mail['token'];$digest=$token?hash('sha256',$token):null;
    try{
        try{
            $url=cm_notice_link($mail['path']);
            cm_email($mail['email']);
        }catch(Throwable){throw new CmNoticeBlocked('Проверьте адрес получателя и HTTPS-адрес магазина.');}
        cm_deliver_email($mail['email'],$mail['subject'],$mail['text'],$url,false);
    }catch(CmNoticeTemporary|CmNoticeBlocked $e){
        if($digest)q('DELETE FROM cm_token WHERE digest=?',[$digest]);
        cm_notice_mark($id,'blocked',$e instanceof CmNoticeTemporary?'connect':'refused');
        throw $e;
    }catch(Throwable){
        cm_notice_mark($id,'review','unknown');
        throw new DomainException('Результат отправки неизвестен. Сверьте его в почтовом сервисе. Повтор исключён.');
    }
    cm_tx(function()use($id,$digest){
        cm_notice_mark($id,'accepted');
        // Revoke earlier links only once their replacement has been accepted.
        if($digest)q('DELETE FROM cm_token WHERE EXISTS (SELECT 1 FROM cm_token newer WHERE newer.digest=?
            AND newer.purpose=cm_token.purpose AND newer.customer=cm_token.customer AND newer.rowid>cm_token.rowid)',[$digest]);
    });
    return true;
}
function cm_notice_retry(array $job):void {
    $p=json_decode($job['payload'],true);
    if(isset($p['campaign_id'])){
        cm_require(q_val("SELECT 1 FROM cm_mkt_member WHERE campaign=? AND customer=? AND state='queued'",
            [$p['campaign_id'],$p['customer']]),'Для этого письма повторная отправка заблокирована.');
        return;
    }
    $row=q_one("SELECT id,state,expires,attempts FROM cm_notice WHERE id=? AND uniq=? AND channel='email'",
        [$p['notice']??0,$job['uniq']]);
    cm_require($row&&in_array($row['state'],['queued','blocked'],true)&&$row['attempts']<6&&$row['expires']>time()+30,
        'Уведомление устарело или отправка уже могла состояться. Повтор не разрешён.');
    cm_require(cm_notice_ready(),'Проверьте настройки защищённой почты и разрешения на обмен.');
    cm_notice_mark($row['id'],'queued');
}
function cm_notice_clean():void {
    $now=time();
    q("UPDATE cm_notice SET state='skipped',reason='expired',updated=? WHERE state IN ('queued','blocked') AND expires<=?",[$now,$now]);
    q("UPDATE cm_notice SET state='review',reason='unknown',updated=? WHERE state='sending' AND updated<?",[$now,$now-900]);
    q("DELETE FROM cm_notice WHERE updated<? AND state IN ('accepted','skipped','review')",[$now-90*86400]);
}

// Close the SQLite read cursor before updating the same table. A batch stays
// bounded even if the old queue contains years of unanswered requests.
function cm_notice_legacy_jobs(PDO $pdo):Generator {
    $query=$pdo->prepare("SELECT id,uniq,payload,state,attempts,created,updated FROM cm_job
        WHERE id>? AND kind='email' AND (payload<>'{}' OR uniq LIKE 'order:%')
        AND NOT EXISTS (SELECT 1 FROM cm_notice n WHERE n.uniq=cm_job.uniq) ORDER BY id LIMIT 128");
    $after=0;
    do{
        $query->execute([$after]);
        $batch=$query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();
        foreach($batch as $r){$after=$r['id'];yield $r;}
    }while(count($batch)===128);
}

// Keep pre-upgrade jobs, but remove old links and arbitrary text from the queue.
// Already sent links stay valid until used, superseded or expired.
function cm_notice_upgrade(PDO $pdo):void {
    // An outstanding SMS can be attributed only through its original challenge or sale.
    $pdo->exec("INSERT OR IGNORE INTO cm_notice(uniq,customer,channel,topic,target,state,reason,attempts,created,updated,expires)
        SELECT j.uniq,p.customer,'sms',p.purpose,NULL,
            CASE WHEN j.state IN ('pending','retry') AND p.state='queued' THEN 'queued' ELSE 'review' END,
            CASE WHEN j.state IN ('pending','retry') AND p.state='queued' THEN '' ELSE 'unknown' END,
            j.attempts,j.created,j.updated,p.expires
        FROM cm_phone_challenge p JOIN cm_job j ON j.uniq='phone_code:'||p.id
        WHERE j.kind='phone_code' AND j.state NOT IN ('done','skipped')
        UNION ALL
        SELECT j.uniq,o.customer,'sms','order',o.id,
            CASE WHEN j.state IN ('pending','retry') AND n.claimed IS NULL THEN 'queued' ELSE 'review' END,
            CASE WHEN j.state IN ('pending','retry') AND n.claimed IS NULL THEN '' ELSE 'unknown' END,
            j.attempts,j.created,j.updated,n.created+3600
        FROM cm_phone_notice n JOIN cm_order o ON o.id=n.sale JOIN cm_job j ON j.uniq='phone_notice:'||n.id
        WHERE j.kind='phone_notice' AND j.state NOT IN ('done','skipped') AND o.customer IS NOT NULL");
    $token=$pdo->prepare('SELECT expires FROM cm_token WHERE digest=? AND customer=? AND purpose=?');
    $person=$pdo->prepare('SELECT 1 FROM cm_customer WHERE id=?');
    $insert=$pdo->prepare("INSERT OR IGNORE INTO cm_notice(uniq,customer,channel,topic,target,state,reason,attempts,created,updated,expires)
        VALUES(?,?,'email',?,?,?,?,?,?,?,?)");
    $replace=$pdo->prepare('UPDATE cm_job SET uniq=?,payload=?,state=?,error=? WHERE id=?');
    foreach(cm_notice_legacy_jobs($pdo) as $r){
        $p=json_decode($r['payload'],true);
        if(!empty($p['marketing'])||isset($p['campaign_id'])||isset($p['notice']))continue;
        $uniq=$r['uniq'];$url=$p['url']??'';$customer=(int)($p['customer']??0);
        $topic='';$target=null;$access=false;$expires=(int)$r['created']+86400;
        if(preg_match('~^order:(\d+):(.*)$~sD',$uniq,$m)){
            $target=(int)$m[1];$uniq="order:$target:".hash('sha256',$m[2]);
            $topic=cm_notice_order_topic($m[2]);
        }elseif(preg_match('~^supply:([0-9]+):[0-9]+$~D',$uniq,$m)){
            $topic='supply';$target=(int)$m[1];
        }elseif(is_string($url)&&preg_match('~^/account/(verify|reset)\?token=([a-f0-9]{64})$~D',$url,$m)){
            $topic=$m[1];$access=true;
            $token->execute([hash('sha256',$m[2]),$customer,$topic]);
            $expires=(int)$token->fetchColumn();$token->closeCursor();
        }elseif($url==='/account/forgot'&&is_string($p['text']??null)){
            $topic=str_contains($p['text']??'','отключён')?'unbind':'bind';
        }
        $payload='{}';$state=$r['state'];$error='';
        $person->execute([$customer]);$exists=$person->fetchColumn();$person->closeCursor();
        if(!in_array($state,['done','skipped'],true)){
            if(!$exists||!$topic||$expires<=time())$state='skipped';
            else{
                $unknown=!in_array($state,['pending','retry'],true);
                if($unknown){$state='review';$error='После обновления необходима сверка отправки.';}
                $insert->execute([$uniq,$customer,$topic,$target,$unknown?'review':'queued',$unknown?'unknown':'',
                    $r['attempts'],$r['created'],$r['updated'],$expires]);
                if($insert->rowCount()===1)$payload=cm_json(['notice'=>(int)$pdo->lastInsertId(),'access'=>$access]);
                else $state='skipped';
            }
        }
        $replace->execute([$uniq,$payload,$state,$error,$r['id']]);
    }
}
