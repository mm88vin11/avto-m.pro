<?php
if(!defined('AVTOM'))exit;

require_once __DIR__.'/cash_statement.php';

const CM_CF_CATEGORY=[
    'market'=>['in','Выплата площадки'],'site'=>['in','Поступление с сайта'],'income'=>['in','Прочее поступление'],
    'supplier'=>['out','Закупка у поставщика'],'rent'=>['out','Аренда'],'tax'=>['out','Налоги'],
    'salary'=>['out','Зарплата'],'delivery'=>['out','Доставка'],'promotion'=>['out','Продвижение'],
    'refund'=>['out','Возврат покупателю'],'software'=>['out','Сервисы'],'other'=>['out','Другой расход']
];
const CM_CF_STATE=['expected'=>'Ожидается','confirmed'=>'По выписке','void'=>'Отменено'];
const CM_CF_TERM=['single'=>'Один раз','weekly'=>'Каждую неделю','monthly'=>'Каждый месяц'];
const CM_CF_HORIZONS=[7=>'7 дней',14=>'14 дней',30=>'30 дней',60=>'60 дней',90=>'90 дней'];
const CM_CF_MAX=99999999999;

function cm_cf_day(int $day,int $plus):int {
    return (new DateTimeImmutable('@'.$day))->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->modify(($plus>=0?'+':'').$plus.' days')->setTime(0,0)->getTimestamp();
}
function cm_cf_term(int $day,string $term,int $i):int {
    cm_require(isset(CM_CF_TERM[$term])&&$i>=0&&$i<24,'Проверьте периодичность и число платежей.');
    if($term==='single')return $day;
    if($term==='weekly')return cm_cf_day($day,$i*7);
    // Anchor every occurrence to the original day so February does not shift all later payments.
    $start=DateTimeImmutable::createFromFormat('!Y-m-d',date('Y-m-01',$day))->modify("+$i month");
    $last=min((int)date('j',$day),(int)$start->format('t'));
    return $start->modify('+'.($last-1).' days')->getTimestamp();
}
function cm_cf_cut():?array {
    return q_one('SELECT * FROM cm_cash_cut ORDER BY day DESC,revision DESC LIMIT 1');
}
function cm_cf_initial(array $v,string $actor,int $now):array {
    $day=cm_fin_date($v['day']??'');
    $current=cm_cf_cut();
    cm_require(!empty($v['confirm'])&&($current['id']??0)===cm_int($v['cut']??0,0,2147483647),'Откройте календарь заново и подтвердите актуальный остаток.');
    cm_require($day<=cm_cf_day($now,0)&&$day>=($current['day']??0),'Выберите дату от предыдущей сверки до сегодняшнего дня.');
    $balance=cm_cents($v['balance']??'',CM_CF_MAX);
    $reserve=cm_cents($v['reserve']??'',CM_CF_MAX);
    $revision=$current&&$current['day']===$day?$current['revision']+1:1;
    q_ins('cm_cash_cut',compact('day','balance','reserve','actor','revision')+['created'=>$now]);
    cm_log('Сверен остаток на начало дня',date('d.m.Y',$day),$actor);
    return ['text'=>'Остаток и резерв сохранены. Платежи до начала дня уже учтены в этой сумме.'];
}
/** A supplier document or a posted expense is only a suggestion. Never infer movement through the bank. */
function cm_cf_origin(array $v):array {
    $kind=cm_text($v['origin']??'',12,true);
    if($kind==='')return [];
    $id=cm_int($v['source_id']??0,1,2147483647);
    if($kind==='purchase'){
        $r=q_one('SELECT id,name,state FROM cm_purchase WHERE id=?',[$id]);
        cm_require($r&&in_array($r['state'],['ordered','received'],true),'Закупка должна быть заказана или принята.');
        $amount=0;$lines=[];
        foreach(q_all('SELECT id,cost,qty FROM cm_purchase_line WHERE purchase=? ORDER BY id',[$id]) as $item){
            cm_require($item['qty']<=intdiv(CM_CF_MAX-$amount,$item['cost']),'Сумма закупки превышает лимит одной записи.');
            $amount+=$item['qty']*$item['cost'];$lines[]=$item;
        }
        $title='Закупка №'.$id.' · '.$r['name'];
        $category='supplier';$channel='';
        $data=[$title,$lines];
    }else{
        cm_require($kind==='expense','Выберите документ из списка.');
        $r=q_one('SELECT id,amount,channel,category,note,booked FROM cm_expense WHERE id=? AND voided IS NULL',[$id]);
        cm_require($r,'Расход отменён или не найден.');
        $amount=$r['amount'];$channel=$r['channel'];
        $category=isset(CM_BILLS[$r['category']])?$r['category']:'other';
        $title='Расход №'.$id.' · '.$r['note'];$data=$r;
    }
    cm_require($amount>0&&$amount<=CM_CF_MAX,'Проверьте сумму документа.');
    $title=mb_substr($title,0,230);
    return [$kind=>$id,'origin_stamp'=>hash('sha256',cm_json([$kind,$id,$data]))]+compact('title','amount','category','channel');
}
function cm_cf_alert(array $row):string {
    if(!$row['purchase']&&!$row['expense'])return '';
    $origin=$row['purchase']?'purchase':'expense';
    try{
        $now=cm_cf_origin(['origin'=>$origin,'source_id'=>$row[$origin]]);
        if(!hash_equals($row['origin_stamp'],$now['origin_stamp']))return 'Сумма или состав документа изменились. Сверьте запись с первичным документом.';
    }catch(DomainException $e){return cm_safe($e);}
    return '';
}
function cm_cf_audit(int $id,string $event,string $actor,int $now,string $note=''):void {
    $row=q_one('SELECT * FROM cm_cash_plan WHERE id=?',[$id]);
    q_ins('cm_cash_audit',['plan'=>$id,'revision'=>$row['revision'],'created'=>$now,'snapshot'=>cm_json($row)]+compact('event','actor','note'));
}
function cm_cf_add(array $v,string $actor,int $now):array {
    $series=cm_text($v['nonce']??'',32);
    cm_require(preg_match('/^[0-9a-f]{32}$/D',$series),'Откройте новую форму операции.');
    if(q_val('SELECT 1 FROM cm_cash_plan WHERE series=?',[$series]))return ['text'=>'План уже сохранён. Повторная запись не создана.'];
    $origin=cm_cf_origin($v);
    $day=cm_fin_date($v['due']??'');
    $category=$origin['category']??cm_text($v['category']??'',15);
    cm_require(isset(CM_CF_CATEGORY[$category]),'Укажите назначение платежа.');
    $direction=CM_CF_CATEGORY[$category][0];
    $term=cm_text($v['term']??'single',12);
    $count=$term==='single'?1:cm_int($v['count']??0,2,24);
    if($origin){
        $column=isset($origin['purchase'])?'purchase':'expense';
        cm_require(!q_val("SELECT id FROM cm_cash_plan WHERE $column=? AND state<>'void'",[$origin[$column]]),'Этот документ уже есть в календаре.');
        cm_require($term==='single'&&hash_equals($origin['origin_stamp'],(string)($v['origin_stamp']??'')),'Откройте актуальную сумму по документу.');
    }
    $title=$origin['title']??cm_text($v['title']??'',230);
    $amount=$origin['amount']??cm_cents($v['amount']??'',CM_CF_MAX);
    $channel=$origin['channel']??((($v['channel']??'')!=='')?cm_fin_channel($v):'');
    cm_require($amount>0,'Введите сумму больше нуля.');
    if($category==='market')cm_require($channel!==''&&$channel!=='site.0','Укажите магазин, от которого ожидаете выплату.');
    if($category==='site')$channel='site.0';
    $due=$day;
    for($i=0;$i<$count;$i++){
        $due=cm_cf_term($day,$term,$i);
        cm_require($due<=cm_fin_date('2099-12-31'),'Последняя дата выходит за пределы календаря.');
        $id=q_ins('cm_cash_plan',$origin+compact('direction','category','channel','title','amount','due','series','actor')
            +['state'=>'expected','revision'=>1,'nonce'=>$series.'-'.$i,'created'=>$now,'updated'=>$now]);
        cm_cf_audit($id,'Запланировано',$actor,$now);
    }
    cm_log('Планы платежей','Добавлено записей · '.$count,$actor);
    return ['text'=>"В календарь добавлено платежей · $count. Деньги не переводились."];
}

function cm_cf_transition(array $v,string $actor,int $now):array {
    $id=cm_int($v['id']??0,1,2147483647);
    $r=q_one('SELECT * FROM cm_cash_plan WHERE id=?',[$id]);
    cm_require($r&&$r['revision']===cm_int($v['rev']??0,1,2147483647),'Запись уже изменена. Проверьте новый статус.');
    $rev=$r['revision']+1;
    $fresh=['revision'=>$rev,'updated'=>$now,'actor'=>$actor];
    $note=cm_text($v['note']??'',240,true);
    if($v['task']==='cf_post'){
        cm_require(!empty($v['confirm'])&&$r['state']==='expected','Убедитесь, что деньги действительно прошли по счёту.');
        cm_require(!cm_cf_alert($r),'Документ изменился. Сверьте его, отмените старый план и добавьте новый.');
        $paid=cm_fin_date($v['paid']??'');
        $actual=cm_cents($v['actual']??'',CM_CF_MAX);
        $document=cm_text($v['document']??'',80);
        cm_require($paid<=cm_cf_day($now,0)&&$actual>0,'Введите прошедшую по счёту сумму и дату не позднее сегодняшней.');
        cm_require(!q_val("SELECT 1 FROM cm_cash_plan WHERE state='confirmed' AND paid=? AND document=? AND direction=?",
            [$paid,$document,$r['direction']]),'Такая операция уже проведена. Для разных строк одного документа уточните номер строки.');
        cm_require($actual===$r['amount']||$note!=='','Поясните разницу между фактической и ожидаемой суммой.');
        $fresh+=compact('paid','actual','document')+['state'=>'confirmed'];
        $event='Подтверждено по выписке';
    }elseif($v['task']==='cf_move'){
        cm_require($r['state']==='expected'&&$note!=='','Укажите причину переноса платежа.');
        $due=cm_fin_date($v['due']??'');
        cm_require($due!==$r['due'],'Укажите другую дату.');
        $fresh+=compact('due');$event='Перенесено';
    }elseif($v['task']==='cf_void'){
        cm_require($r['state']==='expected'&&$note!==''&&!empty($v['confirm']),'Подтвердите отмену плана и укажите причину.');
        $fresh['state']='void';$event='План отменён';
    }else{
        cm_require($v['task']==='cf_reopen'&&$r['state']==='confirmed'&&$note!==''&&!empty($v['confirm']),'Подтвердите исправление и укажите причину.');
        $fresh+=['state'=>'expected','actual'=>null,'paid'=>null,'document'=>''];$event='Отметка по выписке отменена';
    }
    q_upd('cm_cash_plan',$fresh,$id);
    cm_cf_audit($id,$event,$actor,$now,$note);
    cm_log('Календарь · '.$event,'Запись №'.$id,$actor);
    return ['text'=>$event.'. В банке и на площадках изменений нет.'];
}
function cm_cf_action(array $v,string $actor,?int $now=null):array {
    cm_require(is_owner(),'Платёжный календарь доступен владельцу.');
    $now??=time();
    if($v['task']==='cf_upload')return cm_cf_upload($now);
    return cm_tx(static fn()=>match($v['task']){
        'cf_import'=>cm_cf_apply($v,$actor,$now),
        'cf_cut'=>cm_cf_initial($v,$actor,$now),
        'cf_add'=>cm_cf_add($v,$actor,$now),
        default=>cm_cf_transition($v,$actor,$now)
    });
}
function cm_cf_sum(int $amount,int $change):int {
    cm_require(abs($amount)<=1000000000000000&&abs($change)<=1000000000000000,'Слишком большая сумма для прогноза. Сверьте историю и остаток.');
    return $amount+$change;
}

function cm_cf_scenario(array $p):array {
    $days=cm_int($p['days']??30,7,90);
    cm_require(isset(CM_CF_HORIZONS[$days]),'Выберите период прогноза.');
    $delay=cm_int($p['delay']??0,0,60);
    $loss=cm_cents(($p['loss']??'')===''?0:$p['loss'],10000);
    $exclude=!empty($p['exclude']);
    return compact('days','delay','loss','exclude');
}
/** confirmed entries already live in the reconstructed balance. Forecast only pending movements. */
function cm_cf_forecast(array $p,?int $now=null):array {
    $today=cm_cf_day($now??time(),0);
    $options=cm_cf_scenario($p);
    ['days'=>$days,'delay'=>$delay,'loss'=>$loss,'exclude'=>$exclude]=$options;
    $last=cm_cf_day($today,$days-1);
    $cut=cm_cf_cut();
    $balance=$cut['balance']??null;
    $reserve=$cut['reserve']??0;
    $actual=['in'=>0,'out'=>0];
    if($cut){
        foreach(q_all("SELECT direction,SUM(actual) AS amount FROM cm_cash_plan
            WHERE state='confirmed' AND paid BETWEEN ? AND ? GROUP BY direction",[$cut['day'],$today]) as $sum)
            $actual[$sum['direction']]=$sum['amount'];
        $balance=cm_cf_sum(cm_cf_sum($balance,$actual['in']),-$actual['out']);
    }
    $timeline=[];
    for($i=0;$i<$days;$i++){
        $day=cm_cf_day($today,$i);
        $timeline[$day]=['day'=>$day,'incoming'=>0,'out'=>0,'scenario'=>0,'count'=>0];
    }
    $overdueIn=$overdueOut=$muted=$expected=$due=$scenarioIn=$pending=0;
    $cursor=q("SELECT due,category,direction,amount FROM cm_cash_plan WHERE state='expected' AND due<=? ORDER BY due,id",[$last]);
    while($row=$cursor->fetch()){
        $amount=$row['amount'];$date=$row['due'];$pending++;
        $target=max($date,$today);
        if($row['direction']==='out'){
            if($date<$today)$overdueOut=cm_cf_sum($overdueOut,$amount);
            $due=cm_cf_sum($due,$amount);
            $timeline[$target]['out']=cm_cf_sum($timeline[$target]['out'],$amount);
            $timeline[$target]['count']++;
            continue;
        }
        if($date<$today){$overdueIn=cm_cf_sum($overdueIn,$amount);continue;}
        $timeline[$target]['incoming']=cm_cf_sum($timeline[$target]['incoming'],$amount);
        $timeline[$target]['count']++;
        $expected=cm_cf_sum($expected,$amount);
        if($exclude){$muted=cm_cf_sum($muted,$amount);continue;}
        if($row['category']==='market'){
            $target=cm_cf_day($date,$delay);
            if($target>$last){$muted=cm_cf_sum($muted,$amount);continue;}
            $cutback=cm_charge($amount,$loss);
            $muted=cm_cf_sum($muted,$cutback);$amount-=$cutback;
        }
        $timeline[$target]['scenario']=cm_cf_sum($timeline[$target]['scenario'],$amount);
        $scenarioIn=cm_cf_sum($scenarioIn,$amount);
    }
    $actualEnd=$scenarioEnd=$minimum=$balance;
    $firstGap=$lowDay=null;
    foreach($timeline as $date=>&$entry){
        if(!$cut){
            $entry+=['base'=>null,'stress'=>null,'low'=>null];
            continue;
        }
        // Model scheduled expenses first, so a same-day payout cannot hide a cash shortage.
        $entry['low']=cm_cf_sum($scenarioEnd,-$entry['out']);
        $actualEnd=cm_cf_sum(cm_cf_sum($actualEnd,-$entry['out']),$entry['incoming']);
        $scenarioEnd=cm_cf_sum($entry['low'],$entry['scenario']);
        $entry+=['base'=>$actualEnd,'stress'=>$scenarioEnd];
        if($entry['low']<$minimum||$lowDay===null){$minimum=$entry['low'];$lowDay=$date;}
        if($firstGap===null&&$entry['low']<$reserve)$firstGap=$date;
    }
    unset($entry);
    $gap=$cut?max(0,$reserve-$minimum):null;
    return compact('options','cut','today','last','reserve','balance','actual','overdueIn','overdueOut','expected','due','pending',
        'scenarioIn','muted','timeline','actualEnd','scenarioEnd','minimum','firstGap','lowDay','gap');
}
function cm_cf_register(array $p):array {
    $state=cm_text($p['show']??'expected',15);
    cm_require(isset(CM_CF_STATE[$state])||$state==='late','Выберите статус операции.');
    $idx=cm_int($p['page']??1,1,1000000);
    $where=['state=?'];$args=[$state==='late'?'expected':$state];
    if($state==='late'){$where[]='due<?';$args[]=cm_cf_day(time(),0);}
    $channel=cm_text($p['store']??'',50,true);
    if($channel!==''){$where[]='channel=?';$args[]=$channel;}
    $find=cm_text($p['find']??'',110,true);
    if($find!==''){
        cm_wh_register();
        $where[]='(instr(wh_upper(title),wh_upper(?)) OR instr(wh_upper(document),wh_upper(?)))';
        array_push($args,$find,$find);
    }
    $theDay=cm_text($p['date']??'',10,true);
    if($theDay!==''){
        $where[]=$state==='confirmed'?'paid=?':'due=?';
        $args[]=cm_fin_date($theDay);
    }
    $sql=' FROM cm_cash_plan WHERE '.implode(' AND ',$where);
    $qty=(int)q_val('SELECT COUNT(*)'.$sql,$args);
    $pages=max(1,(int)ceil($qty/30));$page=min($idx,$pages);
    $sort=$state==='confirmed'?'paid DESC,id DESC':'due,id';
    $rows=q_all('SELECT *'.$sql.' ORDER BY '.$sort.' LIMIT 30 OFFSET '.(30*($page-1)),$args);
    return compact('state','channel','find','theDay','rows','qty','pages','page');
}
function cm_cf_csv(array $params):never {
    cm_require(is_owner(),'Экспорт доступен только владельцу.');
    $r=cm_cf_forecast($params);
    private_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avtom-cash-'.date('Y-m-d').'.csv"');
    $file=fopen('php://output','wb');
    fwrite($file,"\xEF\xBB\xBF");
    fputcsv($file,['День','Ожидается','К оплате','Поступит по сценарию','Остаток по плану','Остаток по сценарию','Минимум в течение дня','Резерв','Дополнить до резерва','Задержка, дн.','Уменьшение выплат, %','Без поступлений'],';','"','');
    $money=static fn($n)=>$n===null?'':str_replace('.',',',cm_decimal($n));
    foreach($r['timeline'] as $item){
        $row=[date('d.m.Y',$item['day'])];
        foreach(['incoming','out','scenario','base','stress','low'] as $k)$row[]=$money($item[$k]);
        $row[]=$money($r['cut']?$r['reserve']:null);
        $row[]=$money($r['cut']?max(0,$r['reserve']-$item['low']):null);
        $row[]=$r['options']['delay'];$row[]=$money($r['options']['loss']);$row[]=$r['options']['exclude']?'Да':'Нет';
        fputcsv($file,$row,';','"','');
    }
    fclose($file);exit;
}
