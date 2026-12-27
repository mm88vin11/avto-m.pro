<?php
if(!defined('AVTOM'))exit;

const CM_WATCH_PERIOD=[1=>'Каждый день',7=>'Раз в неделю',14=>'Раз в две недели',28=>'Раз в четыре недели'];
function cm_watch_stamp(string $channel):string {
    [$m,$shop,$feed]=cm_charge_config($channel);
    $credentials=mp_api_for_shop($shop);
    $reference=match($m){
        'wb'=>[$credentials['wb_token']??''],
        'ozon'=>[$credentials['ozon_client_id']??'',$credentials['ozon_api_key']??''],
        'ym'=>[$credentials['ymarket_business_id']??'',$credentials['ymarket_token']??'',$feed['campaign']??0]
    };
    cm_require(!array_filter($reference,static fn($n)=>!is_scalar($n)||trim((string)$n)===''),'Подключите реквизиты магазина перед запуском расписания.');
    // Rotate the authorization along with the credential. Never expose the stored stamp to the client.
    return hash('sha256',cm_json([$channel,$reference]));
}
function cm_watch_clock(int $at,int $hour,int $offset=0):int {
    $zone=new DateTimeZone(date_default_timezone_get());
    return (new DateTimeImmutable('@'.$at))->setTimezone($zone)->setTime($hour,0)->modify($offset.' days')->getTimestamp();
}
function cm_watch_period(int $now,int $days,int $lag):array {
    $to=cm_watch_clock($now,0,-1-$lag);
    $from=cm_watch_clock($to,0,1-$days);
    return ['from'=>date('Y-m-d',$from),'to'=>date('Y-m-d',$to)];
}
function cm_watch_change(array $v,string $actor,?int $now=null):array {
    cm_require(is_owner(),'Расписание может менять владелец.');
    $enable=($v['task']??'')==='watch_save';
    cm_require($enable||($v['task']??'')==='watch_stop','Выберите расписание.');
    $channel=cm_text($v['channel']??'',45);
    $rev=cm_int($v['rev']??'',0,2147483647);
    $now??=time();
    return cm_tx(function()use($enable,$channel,$rev,$v,$actor,$now){
        $old=q_one('SELECT * FROM cm_charge_schedule WHERE channel=?',[$channel]);
        cm_require(($old['revision']??0)===$rev,'Расписание уже изменилось. Обновите страницу перед сохранением.');
        if(!$enable){
            cm_require(!empty($old['enabled']),'Расписание уже выключено.');
            q("UPDATE cm_charge_schedule SET revision=revision+1,enabled=0,updated=?,actor=?,detail='Остановлено владельцем' WHERE channel=?",[$now,$actor,$channel]);
            cm_log('Автоматическая проверка отчётов остановлена',$channel,$actor);
            $text='Новые отчёты по расписанию запрашиваться не будут. Текущую загрузку можно остановить на странице отчёта.';
        }else{
            cm_require(cm_conn_tick($v,'confirm'),'Подтвердите чтение отчётов по расписанию.');
            $stamp=cm_watch_stamp($channel);
            $days=cm_int($v['days']??'',1,31);$lag=cm_int($v['lag']??'',0,30);
            $interval=cm_int($v['every_days']??'',1,28);$hour=cm_int($v['hour']??'',0,23);
            cm_require(isset(CM_WATCH_PERIOD[$interval])&&$interval<=$days,'Выберите период не короче интервала между запросами. Иначе часть дней пропадёт из сверки.');
            $next=cm_watch_clock($now,$hour);
            if($next<=$now)$next=cm_watch_clock($now,$hour,1);
            q("INSERT INTO cm_charge_schedule(channel,enabled,revision,days,lag,every_days,hour,actor,stamp,updated,next)
                VALUES(?,1,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(channel) DO UPDATE SET enabled=1,revision=excluded.revision,days=excluded.days,lag=excluded.lag,
                    every_days=excluded.every_days,hour=excluded.hour,actor=excluded.actor,stamp=excluded.stamp,updated=excluded.updated,
                    next=excluded.next,detail='',checked=NULL",[$channel,$rev+1,$days,$lag,$interval,$hour,$actor,$stamp,$now,$next]);
            cm_log('Настроено чтение отчётов',$channel.' · '.$days.' дней за раз',$actor);
            $text='Расписание сохранено. Первый запрос после '.date('d.m.Y, H:i',$next).'.';
        }
        return ['redirect'=>cm_page('finance').'?report=0&schedule='.rawurlencode($channel).'#calendar','text'=>$text];
    });
}
function cm_watch_guard(array $run):void {
    $stamp=q_val('SELECT stamp FROM cm_charge_timed WHERE run=?',[$run['id']]);
    if(!$stamp)return;
    cm_require(hash_equals($stamp,cm_watch_stamp($run['channel'])),'Реквизиты изменились. Остановите загрузку, сверьте магазин и сохраните расписание заново.');
}
function cm_watch_due(string $channel,int $now):int {
    return cm_tx(function()use($channel,$now){
        $s=q_one('SELECT * FROM cm_charge_schedule WHERE channel=? AND enabled=1 AND next<=?',[$channel,$now]);
        if(!$s)return 0;
        $next=cm_watch_clock($now,$s['hour'],$s['every_days']);
        $slot=date('Y-m-d',$now);
        $later=static function(string $message,?int $when=null)use($s,$now,$next){
            q('UPDATE cm_charge_schedule SET next=?,checked=?,detail=? WHERE channel=? AND revision=?',
                [$when??$next,$now,$message,$s['channel'],$s['revision']]);
            return 0;
        };
        if(q_val('SELECT 1 FROM cm_charge_timed WHERE channel=? AND slot=?',[$channel,$slot]))return $later('Сегодня отчёт уже запрашивали.');
        try{
            $stamp=cm_watch_stamp($channel);
            cm_require(hash_equals($s['stamp'],$stamp),'Реквизиты изменились. Сверьте кабинет и сохраните расписание заново.');
        }catch(DomainException $e){
            q('UPDATE cm_charge_schedule SET enabled=0,revision=revision+1,updated=?,checked=?,detail=? WHERE channel=?',
                [$now,$now,cm_safe($e),$channel]);
            cm_log('Автопроверка приостановлена',$channel.' · проверьте подключение');
            return 0;
        }
        $last=q_one('SELECT id,created,state FROM cm_charge_run WHERE channel=? ORDER BY id DESC LIMIT 1',[$channel]);
        if($last&&in_array($last['state'],['queued','running'],true))return $later('Дождёмся завершения текущей загрузки.',$now+900);
        if($last&&$last['created']>$now-60)return $later('Последний запрос был меньше минуты назад.',$now+120);
        if($last&&$last['state']==='error')return $later('Проверьте отчёт №'.$last['id'].' и продолжите или отмените загрузку.',$now+3600);
        $range=cm_watch_period($now,$s['days'],$s['lag']);
        [$market,$shop]=explode('.',$channel);
        if($market!=='wb'&&!q_val("SELECT 1 FROM cm_order WHERE market=? AND shop=? AND created>=? AND created<? AND state='done' LIMIT 1",
            [$market,$shop,cm_fin_date($range['from']),cm_fin_date($range['to'])+86400]))
            return $later('За выбранные дни нет полученных заказов. Запрос не создавался.');
        $id=cm_charge_start(['channel'=>$channel]+$range,'Расписание');
        q_ins('cm_charge_timed',['run'=>$id,'revision'=>$s['revision']]+compact('channel','slot','stamp'));
        $later('В очередь добавлен отчёт №'.$id.'.');
        return $id;
    });
}
function cm_watch_cycle(?int $now=null):int {
    if(cm_cfg('network')!==true)return 0;
    $now??=time();$queued=0;
    $due=q_all('SELECT channel,revision FROM cm_charge_schedule WHERE enabled=1 AND next<=? ORDER BY next,channel LIMIT 3',[$now]);
    foreach($due as $s){
        try{$queued+=(int)(cm_watch_due($s['channel'],$now)>0);}
        catch(Throwable $e){
            q('UPDATE cm_charge_schedule SET detail=?,checked=?,next=? WHERE channel=? AND revision=? AND next<=?',
                [cm_safe($e),$now,$now+3600,$s['channel'],$s['revision'],$now]);
        }
    }
    return $queued;
}

const CM_WATCH_STATE=[
    'above'=>'Удержано больше','below'=>'Удержано меньше','same'=>'Суммы совпали',
    'missing'=>'Нет расчёта','manual'=>'Уточнить статью','credit'=>'Сверить корректировку',
    'info'=>'Только справочные строки','open'=>'Заказ не завершён'
];
/** Compare only expense categories that actually occur. Never interpret missing report rows as zero charges. */
function cm_watch_compare(array $g,?array $o):array {
    $sale=$g['sale'];$rows=$g['rows'];
    $baseline=$o['actual']??$o['expected']??null;
    $basis=!empty($o['actual'])?'actual':($baseline?'estimate':'');
    $items=[];$reported=$planned=$delta=null;
    $unknown=$g['unknown'];$info=$g['info'];$credits=false;
    foreach($g['sums'] as $bucket=>$amount){
        if(!isset(CM_REAL[$bucket])||in_array($bucket,['purchase','tax'],true)){$unknown++;continue;}
        $ref=$baseline[$bucket]??null;
        if($amount<0||$amount>1000000000)$credits=true;
        $items[$bucket]=['value'=>$amount,'reference'=>$ref,'delta'=>$ref===null?null:($amount-$ref)];
    }
    $reason=match(true){
        !$o||$o['state']!=='done'=>'open',
        $unknown>0=>'manual',
        $credits=>'credit',
        !$items=>'info',
        !$baseline||$o['waiting']||(!empty($o['last_return'])&&!$o['actual'])||array_diff_key($items,$baseline)=>'missing',
        default=>''
    };
    if(!$reason){
        $reported=array_sum(array_column($items,'value'));
        $planned=array_sum(array_column($items,'reference'));
        $delta=$reported-$planned;
        $reason=$delta>0?'above':($delta<0?'below':'same');
    }
    $current=$delta!==null?$o['profit']:null;
    $impact=$current===null?null:$current-$delta;
    $rev=$o['revenue']??0;
    $margin=$impact===null||$rev<=0?null:round(100*$impact/$rev,2);
    return compact('sale','basis','reason','rows','unknown','info','items','reported','planned','delta','current','impact','margin');
}
function cm_watch_collect(array $groups):Generator {
    $period=['from'=>0,'to'=>4102444800,'channel'=>''];
    $orders=array_column(cm_fin_orders($period,null,0,null,array_keys($groups)),null,'id');
    foreach($groups as $id=>$g)yield cm_watch_compare($g,$orders[$id]??null);
}
function cm_watch_scan(array $r):Generator {
    [$sql,$args]=cm_charge_query($r);
    $sums=q("SELECT sale,category,COUNT(*) n,SUM(amount) amount FROM ($sql)
        WHERE sale IS NOT NULL GROUP BY sale,category ORDER BY sale DESC,category",$args);
    $groups=[];
    foreach($sums as $line){
        $sale=(int)$line['sale'];$bucket=$line['category'];
        if(!isset($groups[$sale])&&count($groups)>=150){
            yield from cm_watch_collect($groups);$groups=[];
        }
        $groups[$sale]??=['sale'=>$sale,'rows'=>0,'unknown'=>0,'info'=>0,'sums'=>[]];
        $groups[$sale]['rows']+=(int)$line['n'];
        if($bucket==='unknown')$groups[$sale]['unknown']+=(int)$line['n'];
        elseif($bucket==='skip')$groups[$sale]['info']+=(int)$line['n'];
        else $groups[$sale]['sums'][$bucket]=(int)$line['amount'];
    }
    if($groups)yield from cm_watch_collect($groups);
}
function cm_watch_filter(array $params):string {
    $mode=$params['change']??'all';
    cm_require(is_string($mode)&&($mode==='all'||isset(CM_WATCH_STATE[$mode])),'Выберите фильтр удержаний.');
    return $mode;
}
function cm_watch_totals(array $r,array $params):array {
    $mode=cm_watch_filter($params);
    $page=cm_int($params['page']??1,1,100000);
    $counts=array_fill_keys(array_keys(CM_WATCH_STATE),0);
    $offset=($page-1)*30;
    $selected=[];$extra=$saved=$matches=$compared=$negative=0;$details=[];
    foreach(cm_watch_scan($r) as $line){
        $counts[$line['reason']]++;
        if($line['delta']!==null){
            $compared++;$extra+=max(0,$line['delta']);$saved+=max(0,-$line['delta']);
            if($line['impact']!==null&&$line['impact']<0)$negative++;
            foreach($line['items'] as $key=>$row){
                $details[$key]??=['qty'=>0,'ref'=>0,'amount'=>0];
                ++$details[$key]['qty'];$details[$key]['ref']+=$row['reference'];$details[$key]['amount']+=$row['value'];
            }
        }
        if($mode!=='all'&&$mode!==$line['reason'])continue;
        if($matches>=$offset&&count($selected)<30)$selected[]=$line;
        ++$matches;
    }
    $pages=max(1,(int)ceil($matches/30));
    return compact('mode','page','pages','counts','selected','extra','saved','compared','negative','matches','details');
}
function cm_watch_csv(int $id,array $params):never {
    cm_require(is_owner(),'Выгрузить сверку может только владелец.');
    $report=q_one("SELECT * FROM cm_charge_run WHERE id=? AND state='done'",[$id]);
    cm_require($report,'Выберите завершённую загрузку.');
    $mode=cm_watch_filter($params);
    $fp=fopen('php://temp/maxmemory:1048576','w+b');
    fwrite($fp,"\xEF\xBB\xBF");
    $money=static fn($v)=>$v===null?'':str_replace('.',',',cm_decimal($v));
    fputcsv($fp,['Отчёт','Заказ','Статус','База сравнения','Строк','Уточнить','Вошедшие статьи','База ₽','Из отчёта ₽','Разница ₽',
        'Прибыль до ₽','Прибыль по сценарию ₽','Маржа по сценарию %'],';','"','');
    foreach(cm_watch_scan($report) as $line){
        if($mode!=='all'&&$mode!==$line['reason'])continue;
        $values=[$id,$line['sale'],CM_WATCH_STATE[$line['reason']],['actual'=>'Документы','estimate'=>'План',''=>''][$line['basis']],
            $line['rows'],$line['unknown'],implode(', ',array_intersect_key(CM_REAL,$line['items'])),
            $money($line['planned']),$money($line['reported']),$money($line['delta']),$money($line['current']),$money($line['impact']),
            str_replace('.',',',(string)$line['margin'])];
        fputcsv($fp,$values,';','"','');
        cm_require(ftell($fp)<=25000000,'Слишком много строк. Выгрузите один вид расхождений.');
    }
    rewind($fp);private_headers();header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="charges-'.$id.'.csv"');
    fpassthru($fp);fclose($fp);exit;
}
