<?php
if(!defined('AVTOM'))exit;

/** A rate limit is different from missing permissions. Respect both delta seconds and HTTP dates. */
class CmServiceWait extends CmTransient {
    public function __construct(public int $delay,int $code){
        parent::__construct($code===429?'Сервис ограничил частоту запросов (429).':'Сервис временно недоступен (503).',$code);
    }
}
function cm_retry_delay(string $text,int $at):int {
    $v=trim($text);
    if(preg_match('/^[0-9]{1,10}$/D',$v))return min(86400,(int)$v);
    if(!preg_match('/^[A-Z][a-z]{2}, \d\d [A-Z][a-z]{2} \d{4} \d\d:\d\d:\d\d GMT$/D',$v))return 0;
    $date=DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T',$v,new DateTimeZone('UTC'));
    return $date&&$date->format('D, d M Y H:i:s \G\M\T')===$v?max(0,min(86400,$date->getTimestamp()-$at)):0;
}
function cm_http_result(int $code,bool $valid,int $retry):void {
    if(!$valid||$code===0)throw new CmTransient('Сервис не подтвердил получение запроса. Проверьте результат перед повтором.');
    if($code===429||($code===503&&$retry>0))throw new CmServiceWait(min(86400,max($retry,60)),$code);
    if($code>=500||$code===408)throw new CmTransient("Сервис временно недоступен ($code). Проверьте статус операции.");
    if(in_array($code,[401,403],true))throw new CmRequestRejected($code===401
        ?'Сервис не принял ключ (401). Попросите специалиста проверить подключение.'
        :'Нет доступа к действию (403). Проверьте права ключа и условия сервиса в кабинете.');
    if(in_array($code,[400,422],true))throw new CmRequestRejected("Сервис отклонил данные ($code). Проверьте обязательные поля.",$code);
    cm_require($code>=200&&$code<300,match($code){
        404=>'Запись или метод не найдены (404). Сверьте номер и магазин. Если они верны, обратитесь к специалисту.',
        409=>'Данные уже изменились (409). Сверьте результат в кабинете перед повтором.',
        default=>"Сервис отклонил запрос ($code). Передайте код техническому специалисту."});
}
function cm_worker_begin():int {
    return cm_tx(static function(){
        $now=time();
        // Called only after the exclusive cron lock was obtained. A previous open row means an unclean exit.
        q("UPDATE cm_worker_run SET stage='stopped' WHERE finished IS NULL AND stage IN ('sync','queue')");
        q('DELETE FROM cm_worker_run WHERE started<?',[$now-14*86400]);
        q('DELETE FROM cm_stock_gate WHERE until<=?',[$now]);
        return q_ins('cm_worker_run',['started'=>$now,'stage'=>'sync']);
    });
}
function cm_worker_end(int $id,int $received,int $handled,int $folded,?Throwable $failure=null):void {
    $incident='';
    if($failure){
        // Never store gateway payloads, addresses or tokens in the worker history.
        $incident=substr(cm_id(),0,10);
        error_log("commerce worker $incident ".get_class($failure).' '.basename($failure->getFile()).':'.$failure->getLine());
    }
    q_upd('cm_worker_run',compact('received','handled','folded','incident')+
        ['stage'=>$failure?'failed':'done','finished'=>time()],$id);
}
function cm_job_delay(array $job,Throwable $e):int {
    $delay=min(3600,30*(2**min(7,max(0,(int)$job['attempts']))));
    if($job['kind']==='accruals')$delay=max(65,$delay);
    if($e instanceof CmServiceWait)$delay=max($delay,$e->delay);
    return $delay;
}
function cm_stock_gate_delay(string $market,int $shop):int {
    return max(0,(int)q_val('SELECT until FROM cm_stock_gate WHERE market=? AND shop=?',[$market,$shop])-time());
}
/** The failed request is already running. Only delay the other queued stock updates for this seller. */
function cm_stock_gate_apply(array $job,CmServiceWait $e):void {
    if($job['kind']!=='stock'||!in_array($e->getCode(),[429,503],true))return;
    $data=json_decode($job['payload'],true);
    if(!is_int($data['link']??null))return;
    cm_tx(static function()use($data,$e){
        $row=q_one('SELECT market,shop FROM cm_link WHERE id=?',[$data['link']]);
        if(!$row)return;
        $market=$row['market'];$shop=$row['shop'];
        $until=time()+min(86400,max(60,$e->delay));
        q('INSERT INTO cm_stock_gate(market,shop,until) VALUES(?,?,?)
            ON CONFLICT(market,shop) DO UPDATE SET until=MAX(cm_stock_gate.until,excluded.until)',[$market,$shop,$until]);
        q("UPDATE cm_job SET next=? WHERE kind='stock' AND state IN ('pending','retry') AND next<?
            AND CASE WHEN json_valid(payload) THEN json_extract(payload,'$.link') END IN
            (SELECT id FROM cm_link WHERE market=? AND shop=?)",[$until,$until,$market,$shop]);
    });
}
/** Superseded absolute stock values never need to occupy an API slot. Keep explicit reconciliation requests distinct. */
function cm_stock_fold(int $limit=500):int {
    $limit=min(2000,max(1,$limit));
    return q("UPDATE cm_job SET state='skipped',updated=?,error='Есть более свежий остаток. Старая версия пропущена.'
        WHERE id IN (
            SELECT j.id FROM cm_job j
            JOIN cm_link l ON l.id=CASE WHEN json_valid(j.payload) THEN json_extract(j.payload,'$.link') END
            JOIN cm_stock s ON s.product=l.product
            WHERE j.kind='stock' AND j.state IN ('pending','retry') AND j.uniq GLOB 'stock:*'
            AND CASE WHEN json_valid(j.payload) THEN json_extract(j.payload,'$.revision') END < s.revision
            AND j.uniq='stock:'||l.id||':'||CASE WHEN json_valid(j.payload) THEN json_extract(j.payload,'$.revision') END
            LIMIT $limit
        )",[time()])->rowCount();
}
function cm_worker_health(?int $now=null):array {
    $now??=time();
    $on=cm_cfg('network')===true;
    $last=q_one('SELECT * FROM cm_worker_run ORDER BY id DESC LIMIT 1');
    $done=q_one("SELECT * FROM cm_worker_run WHERE stage='done' ORDER BY id DESC LIMIT 1");
    $stats=q_one("SELECT count(*) n, MIN(next) oldest FROM cm_job WHERE state IN ('pending','retry') AND next<=?",[$now]);
    $stale=(int)q_val("SELECT COUNT(*) FROM cm_job WHERE state='running' AND updated<?",[$now-900]);
    $wait=$stats['n']>0?max(0,$now-$stats['oldest']):0;
    $health=match(true){
        !$on=>'off',
        !$last=>'new',
        $last['stage']==='failed'=>'failed',
        $last['started']<$now-300=>'late',
        $stale>0=>'stuck',
        $wait>=600=>'backlog',
        $last['stage']==='sync'||$last['stage']==='queue'=>'busy',
        default=>'ok'
    };
    [$title,$message]=match($health){
        'off'=>['Внешний обмен выключен','Задания сохранены. До запуска проверьте подключения и очередь.'],
        'new'=>['Нет отметки о запуске','Уточните у технического специалиста, настроен ли запуск каждую минуту.'],
        'failed'=>['Фоновый запуск прервался','Передайте специалисту код '.$last['incident'].'. Незавершённые действия нужно сверить.'],
        'late'=>['Нет запуска больше пяти минут','Попросите технического специалиста проверить планировщик. Задания сохранены.'],
        'stuck'=>['Некоторые операции не завершились','После перерыва сервер повторит безопасные запросы. Остальные появятся в списке для проверки.'],
        'backlog'=>['Очередь задерживается','Самое старое задание ждёт '.intdiv($wait,60).' мин. Если время растёт, сообщите специалисту.'],
        'busy'=>['Обмен выполняется','Для проверки результата обновите страницу через минуту.'],
        default=>['Фоновая обработка работает','Ошибки отдельных действий отображаются ниже.']
    };
    return compact('on','health','title','message','last','done','stats','stale','wait');
}
function cm_stock_job_wait(int $link):int {
    $until=q_val('SELECT g.until FROM cm_stock_gate g JOIN cm_link l ON g.market=l.market AND g.shop=l.shop WHERE l.id=?',[$link]);
    return max(0,(int)$until-time());
}

const CM_JOB_POLL=['payment','refund_status','shipping_status','ozon_import'];
/** The caller only gets labels and internal links. Keep payloads (possibly with customer data) out of the UI. */
function cm_queue_context(array $job):array {
    $p=json_decode($job['payload']??'',true);
    if(!is_array($p))$p=[];
    $chapter=$job['kind'];
    $id=is_int($p['id']??null)?$p['id']:0;
    $sale=match($chapter){
        'payment'=>(int)q_val('SELECT sale FROM cm_payment WHERE id=?',[$id]),
        'refund_status'=>(int)q_val('SELECT sale FROM cm_payback WHERE id=?',[$id]),
        'shipping_status','delivery'=>$id,
        default=>0
    };
    if($sale>0)return ['Открыть заказ №'.$sale,cm_page('orders').'?id='.$sale];
    if($chapter==='reply'&&$id)return ['Открыть переписку',cm_page('messages').'?thread='.$id];
    if($chapter==='accruals'&&$id)return ['Сверить отчёт',cm_page('finance').'?report='.$id];
    if($chapter==='stock'&&is_int($p['link']??null)){
        $r=q_one('SELECT p.sku,l.market,l.shop FROM cm_link l JOIN products p ON p.id=l.product WHERE l.id=?',[$p['link']]);
        if($r)return [(cm_wh_channels()[$r['market'].'.'.$r['shop']]??'Магазин').' · '.$r['sku'],cm_page('stock').'?sku='.rawurlencode($r['sku'])];
    }
    if(in_array($chapter,['wb_media','ozon_import','publish'],true)&&is_int($p['product']??null)){
        $sku=q_val('SELECT sku FROM products WHERE id=?',[$p['product']]);
        if(is_string($sku)&&$sku!=='')return ['Открыть карточку · '.$sku,cm_page('cards').'?sku='.rawurlencode($sku)];
    }
    return match($chapter){
        'supplier','lookup'=>['К поставщикам',cm_page('suppliers')],
        'order'=>['Проверить привязки',cm_page('stock')],
        'delivery_points'=>['Настройки доставки',cm_page('connections').'?section=delivery'],
        'email'=>!empty($p['marketing'])?['Открыть рассылки',cm_page('crm').'?marketing=history']:['Проверить почту',cm_page('connections').'?section=check'],
        'stock'=>['Сверить остатки',cm_page('inventory')],
        default=>['Проверить подключение',cm_page('connections').'?section=check']
    };
}
function cm_queue_tip(array $j):string {
    if($j['state']==='retry')return 'Сервер повторит запрос автоматически. Дублировать его не нужно.';
    if($j['state']==='running'&&$j['updated']<time()-900)return 'Не получен результат. После запуска фоновой обработки проверьте статус.';
    if($j['state']!=='review')return '';
    if(preg_match('/\b(401|403)\b/u',$j['error']))return 'Подключение должен проверить технический специалист. Назовите номер операции.';
    if(str_contains($j['error'],'специалист'))return '';
    return match($j['kind']){
        'payment','refund_status'=>'Запросите статус. Повторно проводить оплату или возврат не нужно.',
        'shipping_status'=>'Обновите статус существующей накладной.',
        'ozon_import'=>'Запросите результат по номеру задания Ozon. Повторно отправлять карточку не нужно.',
        'publish','reply','wb_media','delivery'=>'Сначала проверьте результат в кабинете получателя. Если действие выполнено, не повторяйте его.',
        'stock'=>'Сверьте привязку артикула, склад и текущее количество.',
        'order'=>'Проверьте соответствие товаров и состав заказа. Для набора откройте «Комплекты».',
        'phone_code'=>'Покупатель может запросить новый код на странице входа.',
        'phone_notice'=>'Проверьте доставку в кабинете оператора. Повторное SMS отключено.',
        'email'=>'Уточните результат у почтового сервиса перед повторной отправкой.',
        default=>'Сверьте данные и подключение. Если ошибка повторится, назовите специалисту номер операции.'
    };
}
function cm_queue_query(array $params):array {
    $state=$params['state']??'';$kind=$params['kind']??'';
    cm_require(is_string($state)&&($state===''||isset(CM_JOB[$state]))&&is_string($kind)&&($kind===''||isset(CM_KIND[$kind])),'Выберите действие или статус из списка.');
    $id=cm_int(($params['job']??'')===''?0:$params['job'],0,2147483647);
    $page=cm_int($params['page']??1,1,100000);
    $where=['1=1'];$args=[];
    if($kind!==''){$where[]='kind=?';$args[]=$kind;}
    if($id){$where[]='id=?';$args[]=$id;}
    $counts=array_column(q_all('SELECT state,count(*) n FROM cm_job WHERE '.implode(' AND ',$where).' GROUP BY state',$args),'n','state');
    if($state!==''){$where[]='state=?';$args[]=$state;}
    $total=$state===''?array_sum($counts):($counts[$state]??0);
    $pages=max(1,(int)ceil($total/30));$page=min($pages,$page);
    $order=$state===''?"(state='review') DESC,":'';
    $jobs=q_all('SELECT id,state,kind,created,updated,attempts,error,next,payload FROM cm_job WHERE '.implode(' AND ',$where).
        " ORDER BY ".$order."id DESC LIMIT 30 OFFSET ".(($page-1)*30),$args);
    $throttle=[(new CmServiceWait(60,429))->getMessage(),(new CmServiceWait(60,503))->getMessage()];
    foreach($jobs as &$j){
        $j['hold']=in_array($j['error'],$throttle,true)&&$j['next']>time()&&in_array($j['state'],['review','retry'],true);
        $j['can_poll']=$j['kind']!=='ozon_import'||cm_placement_pollable($j['payload']);
        $j['context']=cm_queue_context($j);
        unset($j['payload']);
    }
    unset($j);
    return compact('state','kind','id','page','pages','counts','total','jobs');
}
/** Only status checks are safe to request in bulk. No API writes or network calls in this handler. */
function cm_queue_poll(array $v,string $actor):array {
    cm_require(is_owner(),'Перепроверку может запросить владелец.');
    $ids=$v['checks']??[];
    cm_require(is_array($ids)&&count($ids)>=1&&count($ids)<=30,'Выберите от одной до 30 проверок статуса.');
    return cm_tx(static function()use($ids,$actor){
        $moved=$old=$wait=0;
        foreach($ids as $id=>$ts){
            $id=cm_int($id,1,2147483647);
            $row=q_one('SELECT kind,state,updated,next,uniq,payload FROM cm_job WHERE id=?',[$id]);
            cm_require(!$row||in_array($row['kind'],CM_JOB_POLL,true),'Разрешено запрашивать только статусы платежей, возвратов, доставки и импорта Ozon.');
            if(!$row||$row['state']!=='review'||$row['updated']!==cm_int($ts,1,4102444800)){$old++;continue;}
            if(cm_billing_wait_until($row['uniq'])){$wait++;continue;}
            if($row['kind']==='ozon_import'&&!cm_placement_pollable($row['payload'])){$old++;continue;}
            cm_retry_job($id,$actor);
            if($row['next']>time())q("UPDATE cm_job SET next=? WHERE id=? AND state='pending'",[$row['next'],$id]);
            ++$moved;
        }
        $text=$moved?'В очередь добавлено проверок статуса · '.$moved.'.':'Нет новых проверок.';
        if($wait)$text.=' Сервис просит подождать · '.$wait.'. Проверьте время в заданиях.';
        if($old)$text.=' Состояние уже изменилось · '.$old.'.';
        return ['text'=>$text];
    });
}
