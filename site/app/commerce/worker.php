<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/creative.php';
function cm_job(array $job):bool {
    $data=json_decode($job['payload'],true,40,JSON_THROW_ON_ERROR);
    switch($job['kind']){
        case 'stock': return cm_stock_send($data);
        case 'wb_media':return cm_wb_media($data);
        case 'reply': cm_send_answer($data['id']);break;
        case 'email':return cm_send_email($data);
        case 'order':return cm_replay_order($data);
        case 'publish':cm_publish($data);break;
        case 'delivery':cm_shipping($data['id']);break;
        case 'lookup':return cm_lookup_run($data);
        case 'supplier':cm_supplier_load($data['supplier'],$data['sku'],$data['brand']);break;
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
    $safe=['stock','order','payment','supplier','lookup','wb_media'];
    q("UPDATE cm_job SET state=CASE WHEN kind IN ('stock','order','payment','supplier','lookup') THEN 'retry' ELSE 'review' END,
        error='Выполнение прервалось. Проверьте результат у получателя.', next=? WHERE state='running' AND updated<?",[time(),time()-900]);
    while($n<$max&&time()-$start<$seconds){
        $job=cm_tx(function(){
            $row=q_one("SELECT * FROM cm_job WHERE state IN ('pending','retry') AND next<=? ORDER BY CASE kind WHEN 'order' THEN 0 WHEN 'payment' THEN 1 WHEN 'email' THEN CASE WHEN payload LIKE '%?token=%' THEN 2 ELSE 4 END WHEN 'stock' THEN 3 WHEN 'lookup' THEN 5 ELSE 4 END, next,id LIMIT 1",[time()]);
            if(!$row)return null;
            q("UPDATE cm_job SET state='running',attempts=attempts+1,updated=? WHERE id=?",[time(),$row['id']]);
            return $row;
        });
        if(!$job)break;
        $n++;$err='';$delay=0;
        try{$state=cm_job($job)?'done':'skipped';}
        catch(Throwable $e){
            $err=cm_safe($e);
            $retry=$e instanceof CmTransient&&in_array($job['kind'],$safe,true)&&$job['attempts']<match($job['kind']){'payment'=>14,'lookup'=>1,default=>5};
            $state=$retry?'retry':'review';
            $delay=min(3600,30*(2**min(7,$job['attempts'])));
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
    $streams=[];$n=0;$start=time();
    foreach(cm_cfg('channels',[]) as $key=>$c){
        if(!preg_match('/^(wb|ym|ozon|avito)\.(\d+)$/D',$key,$match))continue;
        foreach(['order','question','review'] as $kind){
            if(empty($c[$kind]))continue;
            $name=$key.'.'.$kind;
            $last=q_one('SELECT * FROM cm_sync WHERE name=?',[$name]);
            $interval=($last['error']??'')!==''?300:(!empty($last['cursor'])?30:($kind==='order'?60:300));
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
    foreach(q_all("SELECT o.*,s.connector FROM cm_offer o JOIN cm_supplier s ON o.supplier=s.id WHERE s.connector<>'' AND o.updated<?
      AND NOT EXISTS (SELECT 1 FROM cm_job j WHERE j.uniq='supplier:'||o.id||':'||o.updated) ORDER BY o.updated LIMIT 30",[time()-max(300,(int)cm_cfg('supplier_interval',3600))]) as $o){
        if(!isset(cm_cfg('suppliers',[])[$o['connector']]))continue;
        cm_queue('supplier',"supplier:{$o['id']}:{$o['updated']}",array_intersect_key($o,array_flip(['supplier','sku','brand'])));
    }
    if(time()-$start<$seconds)cm_fin_cycle();
    q('DELETE FROM cm_token WHERE expires<?',[time()]);
    q("DELETE FROM cm_job WHERE kind IN ('email','lookup') AND created<? AND state IN ('done','skipped','review')",[time()-7*86400]);
    return $n;
}
