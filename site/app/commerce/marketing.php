<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/crm.php';
require_once __DIR__.'/marketing_policy.php';

const CM_MKT_STATES=['queued'=>'В очереди','sending'=>'Отправляется','sent'=>'Принято почтой',
    'skipped'=>'Пропущено','review'=>'Требуется проверка','cancelled'=>'Отменено'];
const CM_MKT_GARAGE=[''=>'Любой','yes'=>'Есть автомобиль','no'=>'Без автомобиля'];
const CM_MKT_HISTORY=[''=>'Любые','yes'=>'Есть','no'=>'Нет'];

function cm_marketing_text(array $v):array {
    $subject=cm_text($v['subject']??'',120);
    cm_require(!preg_match('/[\r\n]/',$subject),'Укажите тему письма в одну строку.');
    return ['subject'=>$subject,'body'=>cm_text($v['body']??'',3000)];
}
function cm_marketing_date($value,bool $withTime=false):?int {
    $value=cm_text($value??'',16,true);
    if($value==='')return null;
    $format=$withTime?'Y-m-d\TH:i':'Y-m-d';
    $date=DateTimeImmutable::createFromFormat('!'.$format,$value);
    cm_require($date&&$date->format($format)===$value,'Проверьте дату и время.');
    return $date->getTimestamp();
}
function cm_marketing_input(array $v):array {
    $segment=cm_crm_segment($v)+['history'=>cm_text($v['history']??'',3,true),'model'=>cm_text($v['model']??'',100,true)];
    $gap=cm_mkt_policy()['gap'];
    if($gap>0)$segment['quiet_days']=max($segment['quiet_days']??0,$gap);
    $segment['garage']=cm_text($v['garage']??'',3,true);
    cm_require(isset(CM_MKT_GARAGE[$segment['garage']]),'Проверьте условие для гаража.');
    cm_require(isset(CM_MKT_HISTORY[$segment['history']]),'Выберите историю покупок.');
    foreach(['year','received','turnover','points'] as $field){
        foreach(['from','to'] as $side){
            $key=$field.'_'.$side;
            $value=cm_text($v[$key]??'',20,true);
            $segment[$key]=$value===''?null:match($field){
                'year'=>cm_int($value,1900,(int)date('Y')+1),
                'received'=>cm_marketing_date($value),
                default=>cm_cents($value,99999999999)
            };
        }
        $min=$segment[$field.'_from'];$max=$segment[$field.'_to'];
        cm_require($min===null||$max===null||$min<=$max,'Нижняя граница не может превышать верхнюю.');
    }
    cm_require($segment['history']!=='no'||!isset($segment['received_from'])&&!isset($segment['received_to']),
        'Период получения заказа не подходит для клиентов без полученных заказов.');
    cm_require($segment['garage']!=='no'||$segment['model']===''&&!isset($segment['year_from'])&&!isset($segment['year_to']),
        'Выберите гараж с автомобилем для поиска по модели или году.');
    $starts=cm_marketing_date($v['starts']??'',true);
    cm_require($starts===null||$starts>time(),'Укажите будущее время запуска или оставьте поле пустым.');
    $code=cm_text($v['code']??'',32,true);
    return cm_marketing_text($v)+['starts'=>$starts,'segment'=>$segment,'bonus'=>cm_cents($v['bonus']??'0'),
        'coupon'=>$code===''?'':cm_code($code)];
}
function cm_marketing_audience(array $input,?int $only=null):PDOStatement {
    cm_wh_register();
    $s=$input['segment'];
    $s['quiet_days']=max($s['quiet_days']??0,cm_mkt_policy()['gap']);
    $where=['c.verified=1','c.consent=1'];$args=[];$car=['g.customer=c.id'];
    if($s['model']!==''){
        $car[]='instr(wh_upper(g.model),wh_upper(?))>0';
        $args[]=$s['model'];
    }
    foreach(['from'=>'>=','to'=>'<='] as $side=>$op){
        if(isset($s['year_'.$side])){
            $car[]="g.year $op ?";
            $args[]=$s['year_'.$side];
        }
    }
    if(count($car)>1||$s['garage']!=='')$where[]=($s['garage']==='no'?'NOT ':'').'EXISTS(SELECT 1 FROM cm_car g WHERE '.implode(' AND ',$car).')';
    if($s['history']!=='')$where[]=$s['history']==='yes'?'sales.received IS NOT NULL':'sales.received IS NULL';
    foreach(['received'=>'sales.received','turnover'=>'COALESCE(sales.turnover,0)','points'=>'COALESCE(b.points,0)'] as $field=>$sql){
        foreach(['from'=>'>=','to'=>'<='] as $side=>$op){
            $value=$s[$field.'_'.$side];
            if($value===null)continue;
            $where[]="$sql $op CAST(? AS INTEGER)";
            $args[]=$value+($field==='received'&&$side==='to'?86399:0);
        }
    }
    if($input['coupon']!==''){
        $where[]='NOT EXISTS (SELECT 1 FROM cm_use u WHERE u.customer=c.id AND u.code=?)';
        $args[]=$input['coupon'];
    }
    cm_crm_conditions($s,$where,$args);
    $selected='';
    if($only!==null){
        $selected='WHERE customer='.$only;
        $where[]='c.id=?';$args[]=$only;
    }
    $duplicate='0';
    if(isset($input['final'])){
        [$duplicate,$before]=cm_mkt_collision($input['subject'],$input['final'],$input['starts']??time());
        $args=array_merge($before,$args);
    }
    // Restrict work to one customer on the final delivery check.
    return q("WITH sales AS (SELECT * FROM cm_crm_sales $selected),
        b AS (SELECT customer,SUM(bonus) points FROM cm_ledger $selected GROUP BY customer)
    SELECT c.id,c.email,c.name,c.consent_version,$duplicate AS duplicate,sales.received,COALESCE(sales.purchases,0) purchases,
        COALESCE(sales.turnover,0) turnover,COALESCE(b.points,0) points,
        (SELECT MAX(m.updated) FROM cm_mkt_member m WHERE m.customer=c.id AND m.state='sent') last_sent
    FROM cm_customer c LEFT JOIN sales ON sales.customer=c.id LEFT JOIN b ON b.customer=c.id
    WHERE ".implode(' AND ',$where).' ORDER BY c.id',$args);
}
function cm_marketing_snapshot(array $input,int $page=1):array {
    $coupon=null;
    if($input['coupon']!==''){
        $coupon=q_one('SELECT * FROM cm_coupon WHERE code=? AND expires>=? AND quota>0',[$input['coupon'],$input['starts']??time()]);
        cm_require($coupon,'Промокод недействителен, закончился или истечёт до запуска.');
    }
    $body=$input['body'];
    if($coupon)$body.="\nПромокод ".$coupon['code'].' на '.cm_decimal($coupon['bp']).'% до '.date('d.m.Y',$coupon['expires']).'.';
    if($input['bonus'])$body.="\nНачислено бонусов на ".cm_rub($input['bonus']).'.';
    $ctx=hash_init('sha256');$policy=cm_mkt_policy();$duplicates=0;
    hash_update($ctx,cm_json([$input,$coupon,$policy['version']]));
    $offset=($page-1)*40;$rows=[];$count=0;
    foreach(cm_marketing_audience($input+['final'=>$body]) as $row){
        if($row['duplicate'])$duplicates++;
        hash_update($ctx,cm_json($row));
        if($count>=$offset&&$count<$offset+40)$rows[]=$row;
        $count++;
    }
    cm_require(!$coupon||$coupon['quota']>=$count,'Лимита промокода не хватит для выбранной аудитории. Сузьте выборку или создайте новый код.');
    return compact('count','rows','body','coupon','duplicates')+['digest'=>hash_final($ctx),'budget'=>$count*$input['bonus']];
}
function cm_marketing_preview(array $v,string $actor):array {
    $input=cm_marketing_input($v);
    $view=cm_marketing_snapshot($input);
    $draft=compact('input','actor')+['batch'=>cm_id(),'created'=>time(),'digest'=>$view['digest']];
    $_SESSION['cm_mkt_preview']=$draft;
    return $draft+$view;
}
function cm_marketing_checked(string $actor,string $batch,int $page=1):array {
    $draft=$_SESSION['cm_mkt_preview']??[];
    cm_require($draft&&$draft['actor']===$actor&&hash_equals($draft['batch'],$batch)&&$draft['created']>=time()-900,
        'Предпросмотр устарел. Проверьте получателей заново.');
    $view=cm_marketing_snapshot($draft['input'],$page);
    cm_require(hash_equals($draft['digest'],$view['digest']),'Аудитория, её данные или промокод изменились. Повторите предпросмотр.');
    return $draft+$view;
}
function cm_marketing_ready():bool {
    return cm_cfg('network')===true&&cm_cfg('mail')===true&&(CM_CANONICAL||cfg('dev'));
}
function cm_marketing_launch(array $view,bool $legacy=false):int {
    $v=$view['input'];$coupon=$view['coupon'];$now=time();
    $block=cm_mkt_block(cm_mkt_policy(),$view['count'],$view['budget'],$view['duplicates']);
    cm_require($block==='',$block);
    cm_require($v['starts']===null||$v['starts']>$now,'Время запуска прошло. Повторите предпросмотр.');
    cm_require(!q_val('SELECT id FROM cm_mkt_campaign WHERE batch=?',[$view['batch']]),'Эта рассылка уже подтверждена.');
    $id=q_ins('cm_mkt_campaign',[
        'batch'=>$view['batch'],'actor'=>$view['actor'],'created'=>$now,'starts'=>$v['starts']??$now,
        'subject'=>$v['subject'],'body'=>$view['body'],'segment'=>cm_json($v['segment']),'coupon'=>$v['coupon'],
        'bp'=>$coupon['bp']??null,'expires'=>$coupon['expires']??null,'bonus'=>$v['bonus'],'audience'=>$view['count']
    ]);
    // Freeze only the approved IDs and consent versions. Don't duplicate addresses in queued payloads.
    $ctx=hash_init('sha256');$count=0;
    hash_update($ctx,cm_json([$v,$coupon,cm_mkt_policy()['version']]));
    foreach(cm_marketing_audience($v+['final'=>$view['body']]) as $row){
        hash_update($ctx,cm_json($row));$count++;
        $customer=$row['id'];$ref="campaign:{$view['batch']}:$customer";
        q_ins('cm_mkt_member',['campaign'=>$id,'customer'=>$customer,'version'=>$row['consent_version'],'state'=>'queued','updated'=>$now]);
        cm_queue('email',$ref,['campaign_id'=>$id,'customer'=>$customer,'marketing'=>true],max(0,($v['starts']??$now)-time()));
        if($legacy&&$v['bonus'])cm_entry($customer,null,'Бонусы по акции',0,$v['bonus'],$ref);
    }
    cm_require($count===$view['count']&&hash_equals($view['digest'],hash_final($ctx)),
        'Аудитория изменилась при подготовке. Проверьте условия заново.');
    cm_log('Рассылка подтверждена',"№$id · ".$view['count'].' получателей',$view['actor']);
    return $id;
}
function cm_marketing_cancel(int $id,string $actor):void {
    cm_tx(function()use($id,$actor){
        $t=time();
        $c=q_one('SELECT * FROM cm_mkt_campaign WHERE id=? AND starts>? AND cancelled IS NULL',[$id,$t]);
        cm_require($c,'Рассылка уже началась или была отменена.');
        cm_mkt_stop($id,$actor);
    });
}
function cm_marketing_action(array $v,string $actor):array {
    cm_require(is_owner(),'Рассылки доступны владельцу магазина.');
    switch($v['task']){
        case 'mkt_policy':
            cm_mkt_change($v,$actor);
            return ['redirect'=>cm_page('crm').'?marketing=settings','text'=>'Настройки рекламных писем сохранены.'];
        case 'mkt_stop':
            cm_require(($v['confirm']??'')==='1','Подтвердите остановку оставшихся писем.');
            cm_mkt_stop(cm_int($v['id']??'',1,2147483647),$actor);
            return ['text'=>'Отменены письма, отправка которых ещё не началась.'];
        case 'mkt_template':
            $text=cm_marketing_text($v);
            q('INSERT INTO cm_mkt_template(title,subject,body) VALUES(?,?,?) ON CONFLICT(title)
                DO UPDATE SET subject=excluded.subject,body=excluded.body',[cm_text($v['title']??'',80),$text['subject'],$text['body']]);
            return ['redirect'=>cm_page('crm').'?marketing=compose','text'=>'Шаблон письма сохранён.'];
        case 'mkt_preview':
            return ['marketing'=>cm_marketing_preview($v,$actor)];
        case 'mkt_confirm':
            cm_require(($v['confirm']??'')==='1','Подтвердите получателей, текст письма и бюджет.');
            cm_require(cm_marketing_ready()&&cm_notice_ready(),'Включите почту и обмен в подключениях перед запуском.');
            $id=cm_tx(function()use($v,$actor){
                $view=cm_marketing_checked($actor,cm_text($v['batch']??'',32));
                cm_require($view['count']>0,'По заданным условиям нет получателей.');
                return cm_marketing_launch($view);
            });
            unset($_SESSION['cm_mkt_preview']);
            return ['redirect'=>cm_page('crm').'?marketing=history&run='.$id,'text'=>'Рассылка подтверждена. Проверьте ход отправки.'];
        case 'mkt_cancel':
            cm_require(($v['confirm']??'')==='1','Подтвердите отмену рассылки.');
            cm_marketing_cancel(cm_int($v['id']??'',1,2147483647),$actor);
            return ['text'=>'Рассылка отменена.'];
    }
    throw new DomainException('Проверьте действие с рассылкой.');
}

// Acquire a one-time delivery claim and post the corresponding bonus in the same transaction.
// A timeout after SMTP accepted a message must never trigger a second letter.
function cm_marketing_send(int $campaign,int $customer):bool {
    $mail=cm_tx(function()use($campaign,$customer){
        $row=q_one("SELECT c.*,m.version,u.email,u.consent,u.verified,u.consent_version
            FROM cm_mkt_member m JOIN cm_mkt_campaign c ON c.id=m.campaign JOIN cm_customer u ON u.id=m.customer
            WHERE m.campaign=? AND m.customer=? AND m.state='queued' AND c.cancelled IS NULL",[$campaign,$customer]);
        if(!$row)return null;
        cm_require($row['starts']<=time(),'Время запуска рассылки ещё не наступило.');
        $reason=cm_mkt_block(cm_mkt_policy(),$row['audience'],$row['audience']*$row['bonus']);
        if(!$row['consent']||!$row['verified']||$row['consent_version']!==$row['version']){
            $reason='Изменились адрес или согласие.';
        }elseif(cm_mkt_conflict($customer,$row['subject'],$row['body'],time(),$campaign)){
            $reason='Совпало с предыдущим письмом за сутки.';
        }elseif($row['coupon']!==''&&!q_val('SELECT 1 FROM cm_coupon p WHERE code=? AND bp=? AND expires=? AND quota>0 AND expires>=?
              AND NOT EXISTS (SELECT 1 FROM cm_use WHERE code=p.code AND customer=?)',
              [$row['coupon'],$row['bp'],$row['expires'],time(),$customer])){
            $reason='Промокод недоступен или уже использован.';
        }else{
            $segment=json_decode($row['segment'],true,30,JSON_THROW_ON_ERROR);
            if(!cm_marketing_audience(['segment'=>$segment,'coupon'=>$row['coupon']],$customer)->fetch())
                $reason='Клиент больше не входит в выбранную аудиторию.';
        }
        if($reason!==''){
            q("UPDATE cm_mkt_member SET state='skipped',note=?,updated=? WHERE campaign=? AND customer=?",[$reason,time(),$campaign,$customer]);
            return null;
        }
        cm_require(cm_marketing_ready()&&cm_notice_ready(),'Проверьте разрешения почты и обмена перед запуском.');
        $url=cm_marketing_link(['id'=>$customer,'consent_version'=>$row['version']],$campaign);
        cm_require($url,'Проверьте согласие получателя.');
        q("UPDATE cm_mkt_member SET state='sending',updated=? WHERE campaign=? AND customer=?",[time(),$campaign,$customer]);
        if($row['bonus'])cm_entry($customer,null,'Бонусы по акции',0,$row['bonus'],"campaign:{$row['batch']}:$customer");
        return ['email'=>$row['email'],'subject'=>$row['subject'],'text'=>$row['body'],'url'=>$url];
    });
    if(!$mail)return false;
    $state='review';
    try{
        cm_deliver_email($mail['email'],$mail['subject'],$mail['text'],$mail['url'],true);
        $state='sent';
        return true;
    }finally{
        q("UPDATE cm_mkt_member SET state=?,updated=? WHERE campaign=? AND customer=? AND state='sending'",[$state,time(),$campaign,$customer]);
    }
}
function cm_marketing_link(array $c,?int $campaign=null):?string {
    return cm_tx(function()use($c,$campaign){
        if(!q_val('SELECT 1 FROM cm_customer WHERE id=? AND consent=1 AND verified=1 AND consent_version=?',
            [$c['id'],$c['consent_version']]))return null;
        $token=bin2hex(random_bytes(32));
        q('DELETE FROM cm_mkt_leave WHERE expires<?',[time()]);
        q_ins('cm_mkt_leave',['digest'=>hash('sha256',$token),'customer'=>$c['id'],'version'=>$c['consent_version'],'expires'=>time()+365*86400,'campaign'=>$campaign]);
        // The URL fragment stays in the browser, outside access logs and request paths.
        return site_url('/account/unsubscribe#'.$token);
    });
}
function cm_marketing_leave(string $token):bool {
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
    return cm_tx(function()use($token){
        $u=q_one('SELECT customer,version,campaign FROM cm_mkt_leave WHERE digest=? AND expires>=?',[hash('sha256',$token),time()]);
        if(!$u)return false;
        $changed=q('UPDATE cm_customer SET consent=0,consent_at=? WHERE id=? AND consent=1 AND consent_version=?',
            [time(),$u['customer'],$u['version']])->rowCount()===1;
        if($changed)cm_crm_consent_source($u['customer'],'letter',$u['campaign']);
        return $changed;
    });
}
function cm_marketing_unsubscribe_page(string $method):never {
    unset($_GET['preview']);
    site_headers();
    cm_session();
    $nonce=base64_encode(random_bytes(18));
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'self'; font-src 'self'; img-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex,nofollow');
    $sent=false;$error='';
    if($method==='POST'){
        if(!csrf_ok()||!rate_hit('cm-unsubscribe:'.ip_hash(),30,600))$error='Откройте ссылку из письма ещё раз через несколько минут.';
        else{
            $token=is_string($_POST['token']??null)?$_POST['token']:'';
            cm_marketing_leave($token);
            $sent=true;
        }
    }
    ?>
<!doctype html><html lang="ru"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Отписка от рассылки · AVTO-M</title>
<link rel="stylesheet" href="<?= asset('css/style.css') ?>"><link rel="stylesheet" href="<?= asset('css/commerce.css') ?>">
</head><body><main class="wrap cm cm-public"><section class="cm-sheet cm-auth">
<strong>AVTO-M</strong><h1>Отписка от рассылки</h1>
<?php if($sent): ?>
<p role="status">Если ссылка действительна, подписка отключена. Проверить её можно в профиле. Служебные письма о заказах и доступе к аккаунту сохранятся.</p>
<?php elseif($error!==''): ?><p class="cm-warning" role="alert"><?= h($error) ?></p>
<?php else: ?>
<p>Подтвердите, что больше не хотите получать новости и предложения магазина.</p>
<form method="post" class="cm-stack"><?= csrf_field() ?>
<label class="cm-field" id="paste"><span>Код из ссылки после знака #</span><input name="token" required autocomplete="off" pattern="[a-f0-9]{64}" maxlength="64"></label>
<?= cm_button('Отписаться') ?></form>
<script nonce="<?= h($nonce) ?>">
const value=location.hash.slice(1);
if(/^[a-f0-9]{64}$/.test(value)){
    document.querySelector('input[name=token]').value=value;
    document.getElementById('paste').hidden=true;
    history.replaceState(null,'',location.pathname);
}
</script>
<?php endif ?>
<a href="/account/profile">Открыть профиль</a>
</section></main></body></html>
    <?php
    exit;
}
