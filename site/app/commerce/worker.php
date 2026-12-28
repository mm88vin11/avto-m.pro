<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/creative.php';
function cm_job(array $job):bool {
    $data=json_decode($job['payload'],true,40,JSON_THROW_ON_ERROR);
    switch($job['kind']){
        case 'stock': return cm_stock_send($data);
        case 'accruals':return cm_charge_page($data);
        case 'ozon_import':return cm_media_ozon_status($data);
        case 'wb_media':return cm_wb_media($data);
        case 'reply': cm_send_answer($data['id']);break;
        case 'phone_code':return cm_phone_dispatch($data['id']);
        case 'phone_notice':return cm_phone_notice_send($data);
        case 'email':return cm_send_email($data);
        case 'order':return cm_replay_order($data);
        case 'publish':cm_publish($data);break;
        case 'refund_status':cm_payback_poll($data['id']);break;
        case 'shipping_status':cm_shipping_status($data['id']);break;
        case 'delivery_points':cm_points_sync($data);break;
        case 'delivery':cm_shipping($data['id']);break;
        case 'lookup':return cm_lookup_run($data);
        case 'supplier':return cm_supplier_process($data);
        case 'payment':
            if(cm_verify_payment($data['id'],null,$data['candidate']??null)==='pending')throw new CmTransient('Платёж ещё не подтверждён. Сверьте статус у банка.');
            break;
        default:throw new DomainException('Неизвестное действие. Обратитесь к специалисту.');
    }
    return true;
}
function cm_work(int $max=12,int $seconds=25):int {
    $start=time();$n=0;
    // Earlier releases could exit between writing the invoice and enqueuing its check.
    foreach(q_all("SELECT id FROM cm_payment p WHERE state IN ('opening','pending') AND created<?
        AND NOT EXISTS (SELECT 1 FROM cm_job j WHERE j.uniq='payment:'||p.id) LIMIT 30",[time()-90]) as $p)
        cm_queue('payment','payment:'.$p['id'],$p);
    // Only idempotent jobs can be repeated after a timeout or a worker crash.
    $safe=['accruals','ozon_import','refund_status','delivery_points','shipping_status','stock','order','payment','supplier','lookup','wb_media'];
    q("UPDATE cm_job SET state=CASE WHEN kind IN ('accruals','ozon_import','refund_status','delivery_points','shipping_status','stock','order','payment','supplier','lookup') THEN 'retry' ELSE 'review' END,
        error='Выполнение прервалось. Проверьте результат у получателя.', next=? WHERE state='running' AND updated<?",[time(),time()-900]);
    while($n<$max&&time()-$start<$seconds){
        $job=cm_tx(function(){
            $row=q_one("SELECT * FROM cm_job WHERE state IN ('pending','retry') AND next<=? ORDER BY CASE kind WHEN 'order' THEN 0 WHEN 'payment' THEN 1 WHEN 'phone_code' THEN 1 WHEN 'email' THEN CASE WHEN payload LIKE '%?token=%' OR payload LIKE '%\"access\":true%' THEN 2 ELSE 4 END WHEN 'stock' THEN 3 WHEN 'lookup' THEN 5 ELSE 4 END, next,id LIMIT 1",[time()]);
            if(!$row)return null;
            q("UPDATE cm_job SET state='running',attempts=attempts+1,updated=? WHERE id=?",[time(),$row['id']]);
            return $row;
        });
        if(!$job)break;
        $n++;$err='';$delay=0;
        try{$state=cm_job($job)?'done':'skipped';}
        catch(Throwable $e){
            if($e instanceof CmServiceWait)cm_stock_gate_apply($job,$e);
            $err=cm_safe($e);
            $retry=$e instanceof CmTransient&&in_array($job['kind'],$safe,true)&&$job['attempts']<match($job['kind']){'payment','refund_status'=>14,'ozon_import'=>10,'lookup'=>1,default=>5};
            if($e instanceof CmNoticeTemporary&&$job['kind']==='email'&&isset(json_decode($job['payload'],true)['notice'])&&$job['attempts']<2)$retry=true;
            $state=$retry?'retry':'review';
            $delay=cm_job_delay($job,$e);
        }
        if($job['kind']==='accruals'&&$state==='review'){
            $input=json_decode($job['payload'],true);
            if(isset($input['id'],$input['page']))cm_charge_error($input,$err);
        }
        if(in_array($job['kind'],['publish','wb_media','ozon_import'],true)&&$state==='review'){
            $info=json_decode($job['payload'],true);
            if(isset($info['product'],$info['market'],$info['shop'],$info['digest'])&&q_val('SELECT 1 FROM products WHERE id=?',[$info['product']]))
                cm_publication_record($info,'review',$err);
        }
        $payload=($job['kind']==='email'&&in_array($state,['done','skipped']))?'{}':$job['payload'];
        // A simultaneous bank check may already have completed the payment job.
        q("UPDATE cm_job SET state=?,next=?,updated=?,error=?,payload=? WHERE id=? AND state='running'",
            [$state,time()+$delay,time(),$err,$payload,$job['id']]);
    }
    return $n;
}
// Release abandoned online checkouts only when no bank operation could be in flight.
function cm_expire_reservations():int {
    $hold=(int)cm_cfg('hold_minutes',0);
    if($hold<15||$hold>10080)return 0;
    $until=time()-$hold*60;
    $rows=q_all("SELECT id FROM cm_order o WHERE market='site' AND method<>'offline' AND state='new' AND payment='pending'
        AND updated<? AND NOT EXISTS (SELECT 1 FROM cm_payment p WHERE p.sale=o.id AND p.state<>'cancelled') ORDER BY id LIMIT 30",[$until]);
    $count=0;
    foreach($rows as $row){
        try {
            $count+=cm_tx(function()use($row,$until){
                $o=cm_order($row['id']);
                if($o['state']!=='new'||$o['payment']!=='pending'||$o['updated']>=$until||
                    q_val("SELECT 1 FROM cm_payment WHERE sale=? AND state<>'cancelled'",[$row['id']]))return 0;
                cm_state($row['id'],'cancelled','Истёк срок резерва');
                return 1;
            });
        } catch(Throwable $e){cm_log('Проверьте резерв №'.$row['id'],cm_safe($e));}
    }
    return $count;
}
function cm_sync_cycle(int $seconds=30):int {
    cm_expire_reservations();
    cm_media_clean();
    $streams=[];$n=0;$start=time();
    foreach(cm_cfg('channels',[]) as $key=>$c){
        if(!preg_match('/^(wb|ym|ozon|avito)\.(\d+)$/D',$key,$match))continue;
        foreach(['order','question','review','chat'] as $kind){
            if(empty($c[$kind]))continue;
            $name=$key.'.'.$kind;
            $last=q_one('SELECT * FROM cm_sync WHERE name=?',[$name]);
            $error=$last['error']??'';
            // A row issue must not delay subsequent pages by five minutes. Transport failures still back off.
            $continue=$kind==='order'&&$error!==''&&$error===(json_decode($last['cursor']??'',true)['incomplete']??null);
            $interval=$error!==''&&!$continue?300:(!empty($last['cursor'])?30:($kind==='order'?60:300));
            $due=($last['updated']??0)+$interval;
            if($due<=time())$streams[]=['name'=>$name,'due'=>$due,'kind'=>$kind,'market'=>$match[1],'shop'=>(int)$match[2]];
        }
    }
    usort($streams,fn($a,$b)=>$a['due']<=>$b['due']);
    foreach($streams as $s){
        if(time()-$start>=$seconds)break;
        try{$n+=cm_pull($s['market'],$s['shop'],$s['kind']);}
        catch(Throwable $e){
            q("INSERT INTO cm_sync(name,cursor,updated,error) VALUES(?,'',?,?) ON CONFLICT(name) DO UPDATE SET error=excluded.error,updated=excluded.updated",[$s['name'],time(),cm_safe($e)]);
        }
    }
    cm_supplier_schedule();
    cm_watch_cycle();
    if(time()-$start<$seconds)cm_price_day_cycle();
    if(time()-$start<$seconds)cm_fin_cycle();
    if(time()-$start<$seconds)cm_payback_cycle();
    if(time()-$start<$seconds)cm_shipping_cycle();
    if(time()-$start<$seconds)cm_points_cycle();
    if(time()-$start<$seconds)$n+=cm_inbox_history($start+$seconds);
    if(time()-$start<$seconds)$n+=cm_fbo_cycle($start+$seconds);
    cm_phone_clean();
    cm_notice_clean();
    q('DELETE FROM cm_token WHERE expires<?',[time()]);
    q("DELETE FROM cm_job WHERE kind IN ('email','lookup') AND created<? AND state IN ('done','skipped','review')",[time()-7*86400]);
    return $n;
}

/** A report's cursor and its queue entry are a single recovery unit. */
function cm_retry_job(int $id,string $actor):void {
    cm_tx(function()use($id,$actor){
        $job=q_one("SELECT * FROM cm_job WHERE id=? AND state='review'",[$id]);
        cm_require($job,'Состояние задания изменилось. Обновите очередь.');
        if(in_array($job['kind'],['payment','refund_status','shipping_status','delivery'],true))cm_billing_wait_guard($job['uniq']);
        cm_require(!in_array($job['kind'],['publish','wb_media'],true),'Откройте историю карточек и сверьте отправку в кабинете.');
        if($job['kind']==='ozon_import')cm_require(cm_placement_pollable($job['payload']),'Уточните магазин и задание в истории карточек.');
        if($job['kind']==='delivery'){
            $v=json_decode($job['payload'],true);
            $sale=cm_int($v['id']??0,1,2147483647);
            cm_require(!cm_shipment($sale),'Заявка могла быть принята. Откройте заказ и сверьте номер у перевозчика. Повторная отправка заблокирована.');
            cm_require($job['uniq']==='delivery:'.$sale&&($v['approval']??null)===cm_shipping_approval(cm_shipping_context($sale)),
                'Условия отправки изменились. Сверьте посылку и подтвердите заявку в заказе.');
        }
        cm_require(!in_array($job['kind'],['phone_code','phone_notice'],true),'Повторная отправка кода или SMS отключена.');
        if($job['kind']==='reply')cm_reply_retry($job);
        if($job['kind']==='email')cm_notice_retry($job);
        if($job['kind']==='accruals'){
            $v=json_decode($job['payload'],true,10,JSON_THROW_ON_ERROR);
            $r=q_one('SELECT * FROM cm_charge_run WHERE id=?',[$v['id']]);
            cm_require($r&&$r['pages']===$v['page']&&$r['state']==='error','Отчёт остановлен или уже обновлён. Откройте историю отчётов.');
            cm_charge_config($r['channel']);
            cm_require(!q_val("SELECT 1 FROM cm_charge_run WHERE channel=? AND id>? AND state<>'cancelled'",[$r['channel'],$r['id']]),
                'По этому магазину уже есть более свежий запрос. Проверьте отчёты площадок.');
            q("UPDATE cm_charge_run SET state=?,reason='',updated=? WHERE id=?",[$r['pages']?'running':'queued',time(),$r['id']]);
        }
        $wait=$job['kind']==='stock'?cm_stock_job_wait((int)(json_decode($job['payload'],true)['link']??0)):0;
        q("UPDATE cm_job SET state='pending',next=?,updated=?,error='',attempts=0 WHERE id=? AND state='review'",[time()+$wait,time(),$id]);
        cm_log('Повтор операции','Задание №'.$id,$actor);
    });
}
