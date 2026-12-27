<?php
if(!defined('AVTOM'))exit;

/** A missing or disputed finance ID must not stop an otherwise valid warehouse reservation. */
function cm_report_identify(int $id,string $market,int $shop,array $event):void {
    if($market!=='wb'||empty($event['rid']))return;
    $external=$event['rid'];
    if(!is_scalar($external)||!preg_match('/^[A-Za-z0-9._:-]{1,160}$/D',(string)$external))return;
    $channel="$market.$shop";
    $external=(string)$external;
    cm_tx(function()use($id,$channel,$external){
        $old=q_all('SELECT * FROM cm_report_link WHERE sale=? OR (channel=? AND external=?)',[$id,$channel,$external]);
        $disputed=(bool)q_val('SELECT 1 FROM cm_report_conflict WHERE channel=? AND external=?',[$channel,$external]);
        if(!$disputed&&!$old){
            q('INSERT INTO cm_report_link(sale,channel,external) VALUES(?,?,?)',[$id,$channel,$external]);return;
        }
        if(!$disputed&&count($old)===1&&$old[0]['sale']===$id&&$old[0]['external']===$external&&$old[0]['channel']===$channel)return;
        if($disputed&&count($old)===1&&$old[0]['external']==='!conflict:'.$id)return;
        foreach(array_merge($old,[compact('channel','external')]) as $row){
            if(!str_starts_with($row['external'],'!'))
                q('INSERT OR IGNORE INTO cm_report_conflict(channel,external,detected) VALUES(?,?,?)',[$row['channel'],$row['external'],time()]);
        }
        q("UPDATE cm_report_link SET external='!conflict:'||sale WHERE sale=? OR (channel=? AND external=?)",[$id,$channel,$external]);
        q("INSERT OR IGNORE INTO cm_report_link(sale,channel,external) VALUES(?,?,?)",[$id,$channel,'!conflict:'.$id]);
        cm_log('Сверьте номер продажи WB','Заказ №'.$id.' · пропущено сопоставление отчёта');
    });
}

const CM_CHARGE_BUCKET=['unknown'=>'Уточнить','commission'=>'Комиссия','shipping'=>'Доставка и возвраты','acquiring'=>'Приём платежей','ads'=>'Реклама','other'=>'Прочие расходы','skip'=>'Справочно'];
const CM_CHARGE_STATE=['queued'=>'В очереди','running'=>'Читаем данные','done'=>'Сверка доступна','error'=>'Проверьте подключение','cancelled'=>'Отменено'];

function cm_charge_amount($value):int {
    cm_require(is_scalar($value)&&!is_bool($value)&&preg_match('/^-?\d{1,9}(?:\.\d{1,2})?$/D',(string)$value),'Проверьте сумму из отчёта площадки.');
    $sign=str_starts_with((string)$value,'-')?-1:1;
    return $sign*cm_cents(ltrim((string)$value,'-'),99999999999);
}
function cm_charge_date(string $date):string {
    $date=substr($date,0,10);
    cm_fin_date($date);return $date;
}
function cm_charge_row(string $external,string $source,int $part,string $booked,string $code,string $label,int $amount,string $bucket,string $sku=''):array {
    $external=cm_text($external,200,true);
    $label=cm_text($label,300);
    $code=cm_text($code,120);
    return compact('external','part','booked','code','label','amount','bucket','sku')+['source_id'=>$source];
}
function cm_charge_config(string $channel):array {
    cm_require(preg_match('/^(wb|ozon|ym)\.(\d+)$/D',$channel,$m),'Выберите WB, Ozon или Яндекс Маркет.');
    $feed=cm_feed($m[1],(int)$m[2]);
    cm_require(!empty($feed['accruals']),'В подключениях магазина разрешите чтение отчётов об удержаниях.');
    if($m[1]==='ym')cm_require(!empty($feed['campaign']),'В подключениях укажите ID кампании Маркета.');
    return [$m[1],(int)$m[2],$feed];
}
function cm_charge_start(array $v,string $actor):int {
    $period=cm_fin_period($v);
    $channel=$period['channel'];
    [$m,$shop,$feed]=cm_charge_config($channel);
    $start=$period['from'];$finish=$period['to'];
    cm_require($finish-$start<=31*86400&&$start<=time(),'Выберите период до 31 дня, который уже начался.');
    $wanted=[];
    if($m!=='wb'){
        $rows=q_all("SELECT remote FROM cm_order WHERE market=? AND shop=? AND created>=? AND created<? AND state='done' ORDER BY id LIMIT 5001",[$m,$shop,$start,$finish]);
        cm_require($rows,'В этом магазине нет полученных заказов за выбранный период.');
        cm_require(count($rows)<=5000,'Больше 5 000 заказов. Разделите период на несколько частей.');
        $wanted=array_column($rows,'remote');
    }
    return cm_tx(function()use($start,$finish,$channel,$wanted,$actor,$feed,$m){
        $last=q_one('SELECT * FROM cm_charge_run WHERE channel=? ORDER BY id DESC LIMIT 1',[$channel]);
        cm_require(!$last||!in_array($last['state'],['queued','running'],true),'Уже читаем отчёты этого магазина. Проверьте ход загрузки.');
        cm_require(!$last||$last['created']<=time()-60,'Дождитесь минуты с последнего запроса этого магазина.');
        $id=q_ins('cm_charge_run',compact('channel','start','finish','actor')+['state'=>'queued','wanted'=>cm_json($wanted),
            'revision'=>$m==='ym'?(int)$feed['campaign']:0,'created'=>time(),'updated'=>time()]);
        cm_queue('accruals',"accruals:$id:0",['id'=>$id,'page'=>0]);
        cm_log('Запрошены начисления',"$channel · отчёт №$id",$actor);
        return $id;
    });
}
function cm_charge_wb(int $shop,array $r):array {
    $body=['dateFrom'=>date('Y-m-d',$r['start']),'dateTo'=>date('Y-m-d',$r['finish']-1),
        'period'=>'daily','limit'=>500,'rrdId'=>(int)$r['cursor']];
    $fields=['ppvzSalesCommission'=>['Вознаграждение до вычета услуг поверенного без НДС','skip'],
        'forPay'=>['К перечислению за товар','skip'],'deliveryService'=>['Доставка покупателю','shipping'],
        'acquiringFee'=>['Эквайринг','acquiring'],'penalty'=>['Штраф','other'],'deduction'=>['Удержания','other'],
        'additionalPayment'=>['Корректировка вознаграждения','skip']];
    $body['fields']=array_merge(['reportId','rrdId','currency','sellerOperName','docTypeName','srid','rrDate','vendorCode'],array_keys($fields));
    // Enforce the finance API window even across concurrent workers and cancelled reports.
    $slot=cm_tx(function()use($r){
        $now=time();
        return q("INSERT INTO cm_charge_window(channel,allowed) VALUES(?,?) ON CONFLICT(channel) DO UPDATE
            SET allowed=excluded.allowed WHERE cm_charge_window.allowed<=?",[$r['channel'],$now+65,$now])->rowCount()===1;
    });
    if(!$slot)throw new CmTransient('WB принимает один запрос отчёта в минуту. Повторим автоматически.');
    $reply=cm_api('wb',$shop,'POST','/api/finance/v1/sales-reports/detailed',$body);
    cm_require(is_array($reply)&&array_is_list($reply),'WB не вернул строки детализации.');
    $rows=[];$cursor='';
    foreach($reply as $item){
        cm_require(($item['currency']??'')==='RUB','Сверьте валюту отчёта WB. Поддерживаются рубли.');
        $cursor=(string)($item['rrdId']??'');
        cm_require((bool)preg_match('/^[1-9]\d{0,17}$/D',$cursor),'WB не вернул идентификатор строки.');
        $ext=(string)($item['srid']??'');
        $sku=cm_text($item['vendorCode']??'',180,true);
        $booked=cm_charge_date($item['rrDate']??'');
        $action=cm_text($item['sellerOperName']??$item['docTypeName']??'Операция',100,true);
        $p=0;
        foreach($fields as $code=>[$label,$bucket]){
            if(!isset($item[$code])||!($amount=cm_charge_amount($item[$code])))continue;
            // Reference amounts have different bases and cannot be added to the fees.
            if(($item['docTypeName']??'')==='Возврат'&&$bucket!=='skip')$bucket='unknown';
            $rows[]=cm_charge_row($ext,$cursor,$p++,$booked,$code,$label.' · '.$action,$amount,$bucket,$sku);
        }
    }
    cm_require(!$reply||(int)$cursor>(int)$r['cursor'],'WB повторил страницу. Прерванный отчёт не участвует в сверке.');
    return [$rows,$cursor];
}
function cm_charge_ozon(int $shop,array $r):array {
    $cache=q_one('SELECT * FROM cm_charge_cache WHERE channel=?',[$r['channel']]);
    if(!$cache||$cache['checked']<time()-86400){
        $types=cm_api('ozon',$shop,'POST','/v1/finance/accrual/types');
        cm_require(isset($types['accrual_types'])&&is_array($types['accrual_types']),'Ozon не вернул справочник операций.');
        $names=[];
        foreach($types['accrual_types'] as $type)$names[(int)$type['id']]=cm_text($type['name'],240);
        q('INSERT OR REPLACE INTO cm_charge_cache(channel,names,checked) VALUES(?,?,?)',[$r['channel'],cm_json($names),time()]);
    }else $names=json_decode($cache['names'],true);
    $wanted=json_decode($r['wanted'],true);
    $start=(int)$r['cursor'];$ids=array_slice($wanted,$start,100);
    $reply=cm_api('ozon',$shop,'POST','/v1/finance/accrual/postings',['posting_numbers'=>$ids]);
    cm_require(isset($reply['posting_accruals'])&&is_array($reply['posting_accruals']),'Ozon не вернул начисления по отправлениям.');
    $rows=[];$seen=[];
    foreach($reply['posting_accruals'] as $posting){
        $ext=(string)($posting['posting_number']??'');
        cm_require(in_array($ext,$ids,true)&&!isset($seen[$ext]),'Сверьте отправления в отчёте Ozon. Площадка вернула незнакомый или повторяющийся номер.');
        $seen[$ext]=1;
        foreach($posting['accruals']??[] as $i=>$line){
            cm_require(($line['accrued']['currency']??'')==='RUB','Проверьте валюту начисления Ozon.');
            $type=cm_int($line['type_id']??'',1,2147483647);
            $amount=cm_charge_amount($line['accrued']['amount']??null);
            $date=cm_charge_date($line['accrual_date']??'');
            // Store expense sign. Positive credits reduce charges; services must first be classified by the owner.
            $rows[]=cm_charge_row($ext,$ext,$i,$date,(string)$type,$names[$type]??'Тип №'.$type,-$amount,'unknown',(string)($line['sku']??''));
        }
    }
    return [$rows,$start+count($ids)<count($wanted)?(string)($start+count($ids)):''];
}

function cm_charge_ym(int $shop,array $r):array {
    $wanted=json_decode($r['wanted'],true);
    $start=(int)$r['cursor'];$ids=array_slice($wanted,$start,50);
    foreach($ids as $id)cm_require(preg_match('/^[1-9]\d{0,17}$/D',$id),'Проверьте номер заказа Маркета.');
    $reply=cm_api('ym',$shop,'POST','/v2/campaigns/{campaign}/stats/orders?limit=100',['orders'=>array_map('intval',$ids)]);
    $orders=$reply['result']['orders']??null;
    cm_require(is_array($orders)&&empty($reply['result']['paging']['nextPageToken']),'Маркет не подтвердил полный список начислений по заказам.');
    $rows=[];$seen=[];
    foreach($orders as $o){
        $ext=(string)($o['id']??'');
        cm_require(in_array($ext,$ids,true)&&!isset($seen[$ext])&&empty($o['fake']),'В отчёте Маркета есть тестовый, незнакомый или повторяющийся заказ.');
        cm_require(in_array($o['currency']??'',['RUB','RUR'],true),'Проверьте валюту заказа Маркета.');
        $seen[$ext]=1;
        foreach($o['commissions']??[] as $part=>$line){
            $code=cm_text($line['type']??'',120);
            [$bucket,$label]=match($code){
                'FEE','SHOP_SERVICE_PLACEMENT'=>['commission','Размещение'],
                'AGENCY','PAYMENT_TRANSFER'=>['acquiring','Приём и перевод платежей'],
                'AUCTION_PROMOTION','LOYALTY_PARTICIPATION_FEE'=>['ads','Продвижение'],
                'DELIVERY_TO_CUSTOMER','DELIVERY_TO_BUSINESS_CUSTOMER','EXPRESS_DELIVERY_TO_CUSTOMER','AGENCY_COMMISSION_3PL',
                'CROSSREGIONAL_DELIVERY','RETURN_PROCESSING','INTAKE_SORTING'=>['shipping','Доставка и возвраты'],
                'FULFILLMENT','ORDER_ASSEMBLY','RETURNED_ORDERS_STORAGE','SORTING','FULFILLMENT_WITHDRAW'=>['other','Обработка и хранение'],
                default=>['unknown','Уточнить вид услуги']};
            $rows[]=cm_charge_row($ext,$ext,$part,'',$code,$label,cm_charge_amount($line['actual']??null),$bucket);
        }
    }
    return [$rows,$start+count($ids)<count($wanted)?(string)($start+count($ids)):''];
}
function cm_charge_error(array $job,string $err):void {
    q("UPDATE cm_charge_run SET state='error',reason=?,updated=? WHERE id=? AND pages=? AND state IN ('queued','running')",
        [mb_substr($err,0,450),time(),$job['id'],$job['page']]);
}
function cm_charge_page(array $data):bool {
    $r=q_one('SELECT * FROM cm_charge_run WHERE id=?',[$data['id']]);
    if(!$r||$r['pages']!==$data['page']||!in_array($r['state'],['queued','running'],true))return false;
    cm_watch_guard($r);
    [$m,$shop,$feed]=cm_charge_config($r['channel']);
    cm_require($m!=='ym'||$r['revision']===(int)$feed['campaign'],'Кампания изменилась. Запросите отчёт заново.');
    cm_require($r['pages']<500,'Слишком большой отчёт. Уменьшите период.');
    [$rows,$cursor]=match($m){
        'wb'=>cm_charge_wb($shop,$r),'ym'=>cm_charge_ym($shop,$r),'ozon'=>cm_charge_ozon($shop,$r)};
    return cm_tx(function()use($r,$rows,$cursor,$m){
        $id=$r['id'];$next=$r['pages']+1;$state=$cursor===''?'done':'running';
        if(q("UPDATE cm_charge_run SET state=?,pages=?,cursor=?,updated=?,reason='' WHERE id=? AND pages=? AND state IN ('queued','running')",
            [$state,$next,$cursor,time(),$id,$r['pages']])->rowCount()!==1)return false;
        foreach($rows as $row)q_ins('cm_charge_row',['run'=>$id]+$row);
        if($cursor!=='')cm_queue('accruals',"accruals:$id:$next",['id'=>$id,'page'=>$next],$m==='wb'?65:3);
        else cm_log('Отчёт о начислениях готов',$r['channel'].' · №'.$id);
        return true;
    });
}
function cm_charge_action(array $v,string $actor):array {
    if($v['task']==='charge_start'){
        $id=cm_charge_start($v,$actor);
        return ['redirect'=>cm_page('finance').'?report='.$id,'text'=>"Отчёт №$id поставлен в очередь. Подтверждённые суммы сохранятся."];
    }
    return cm_tx(function()use($v,$actor){
        $id=cm_int($v['id']??'',1,2147483647);
        $r=q_one('SELECT * FROM cm_charge_run WHERE id=?',[$id]);cm_require($r,'Отчёт не найден.');
        if($v['task']==='charge_retry'){
            $job=(int)q_val('SELECT id FROM cm_job WHERE uniq=?',["accruals:$id:".$r['pages']]);
            cm_retry_job($job,$actor);
            return ['text'=>'Продолжим с последней незавершённой страницы.'];
        }
        if($v['task']==='charge_cancel'){
            cm_require(in_array($r['state'],['running','queued','error'],true),'Этот отчёт уже обработан.');
            q("UPDATE cm_charge_run SET state='cancelled',updated=? WHERE id=?",[time(),$id]);
            q("UPDATE cm_job SET state='skipped',updated=? WHERE uniq=? AND state IN ('pending','retry','review')",[time(),"accruals:$id:".$r['pages']]);
            cm_log('Отменена загрузка отчёта','№'.$id,$actor);
            return ['text'=>'Загрузка остановлена. Расходы по заказам сохранились.'];
        }
        cm_require($r['state']==='done'&&$v['task']==='charge_map'&&str_starts_with($r['channel'],'ozon.'),'Дождитесь полной загрузки отчёта Ozon.');
        $item=q_one('SELECT * FROM cm_charge_row WHERE run=? AND id=?',[$id,cm_int($v['row']??0,1,2147483647)]);
        $bucket=$v['bucket']??'';
        cm_require($item&&isset(CM_CHARGE_BUCKET[$bucket]),'Выберите тип расхода.');
        $old=q_one('SELECT * FROM cm_charge_code WHERE channel=? AND code=?',[$r['channel'],$item['code']]);
        cm_require(hash_equals(hash('sha256',cm_json($old)),(string)($v['previous']??'')),'Правило уже изменилось. Сверьте его и повторите.');
        q("INSERT OR REPLACE INTO cm_charge_code(channel,code,label,bucket,actor,updated) VALUES(?,?,?,?,?,?)",
            [$r['channel'],$item['code'],$item['label'],$bucket,$actor,time()]);
        cm_log('Статья отчёта',$r['channel'].' · '.$item['label'].' · '.CM_CHARGE_BUCKET[$bucket],$actor);
        return ['text'=>'Статья обновлена для этого магазина. Закрытые сверки не менялись.'];
    });
}
function cm_charge_query(array $r,?int $sale=null):array {
    cm_require($r['state']==='done','Отчёт ещё не готов.');
    $wb=str_starts_with($r['channel'],'wb.');
    $join=$wb?"LEFT JOIN cm_report_link w ON w.channel=? AND w.external=x.external AND w.external NOT LIKE '!%' LEFT JOIN cm_order o ON w.sale=o.id AND o.market||'.'||o.shop=w.channel":
        "LEFT JOIN cm_order o ON o.market=? AND o.shop=? AND o.remote=x.external";
    $bindings=$wb?[$r['channel']]:explode('.',$r['channel'],2);
    return ["SELECT x.*,coalesce(c.bucket,x.bucket) AS category,o.id AS sale,o.state AS stage
        FROM cm_charge_row x $join
        LEFT JOIN cm_charge_code c ON c.channel=? AND c.code=x.code AND c.label=x.label
        WHERE x.run=? ".($sale===null?'':'AND o.id='.(int)$sale),
        [...$bindings,$r['channel'],$r['id']]];
}
function cm_charge_rows(array $r,?int $sale=null):array {
    [$sql,$args]=cm_charge_query($r,$sale);
    return q_all($sql.' ORDER BY o.id,x.source_id,x.part',$args);
}
function cm_charge_suggest(array $rows):array {
    $totals=[];$manual=0;$info=0;
    foreach($rows as $row){
        $key=$row['category'];
        if($key==='unknown'){$manual++;continue;}
        if($key==='skip'){$info++;continue;}
        $totals[$key]=($totals[$key]??0)+$row['amount'];
    }
    $credits=array_filter($totals,fn($a)=>$a<0||$a>1000000000);
    $allowed=array_diff_key($totals,$credits);
    return compact('allowed','credits','totals','manual','info');
}
function cm_charge_order(int $sale,int $id):array {
    $report=q_one("SELECT * FROM cm_charge_run WHERE id=? AND state='done'",[$id]);
    cm_require($report,'Выберите полностью загруженный отчёт.');
    $rows=cm_charge_rows($report,$sale);
    cm_require($rows,'Этот заказ не связан с выбранным отчётом.');
    $digest=hash('sha256',cm_json($rows));
    return compact('report','rows','digest')+cm_charge_suggest($rows);
}
function cm_charge_checked(array $v,int $sale):void {
    if(empty($v['charge_id']))return;
    $id=cm_int($v['charge_id'],1,2147483647);
    $match=cm_charge_order($sale,$id);
    cm_require(hash_equals($match['digest'],(string)($v['charge_digest']??'')),'Изменились статьи отчёта. Проверьте суммы ещё раз.');
    q('INSERT OR REPLACE INTO cm_charge_match(sale,run,digest,checked) VALUES(?,?,?,?)',[$sale,$id,$match['digest'],time()]);
}

function cm_charge_csv(int $id):never {
    $report=q_one('SELECT * FROM cm_charge_run WHERE id=?',[$id]);
    cm_require($report,'Отчёт не найден.');
    [$sql,$params]=cm_charge_query($report);
    $cursor=q($sql.' ORDER BY x.id',$params);
    private_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="accruals-'.$id.'.csv"');
    $out=fopen('php://output','w');
    fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Канал','Внутренний заказ','Внешний номер','Позиция','Дата операции','Код','Услуга','Статья','Расход или справочная сумма, ₽'],';','"','');
    foreach($cursor as $r)fputcsv($out,array_map('cm_fin_csv_cell',[$report['channel'],$r['sale'],$r['external'],$r['sku'],$r['booked'],$r['code'],$r['label'],CM_CHARGE_BUCKET[$r['category']],cm_decimal($r['amount'])]),';','"','');
    fclose($out);exit;
}
