<?php
if(!defined('AVTOM'))exit;

require_once __DIR__.'/tariff_groups.php';

const CM_TARIFF_SCHEDULE=[
    ''=>'По условиям кампании','daily'=>'Ежедневно','1'=>'Раз в неделю, задержка 1 неделя',
    '2'=>'Раз в неделю, задержка 2 недели','4'=>'Раз в неделю, задержка 4 недели'
];
const CM_TARIFF_SERVICE=[
    'AGENCY_COMMISSION'=>'Приём платежа','PAYMENT_TRANSFER'=>'Перевод платежа','FEE'=>'Размещение',
    'DELIVERY_TO_CUSTOMER'=>'Доставка покупателю','CROSSREGIONAL_DELIVERY'=>'Доставка в регион',
    'EXPRESS_DELIVERY'=>'Экспресс-доставка','SORTING'=>'Обработка заказа','ORDER_ASSEMBLY'=>'Сборка и распределение',
    'MIDDLE_MILE'=>'Средняя миля','ITEM_BOOKING'=>'Бронирование',
    'fbs_direct_flow_trans_max_amount'=>'Логистика до региона, верхняя оценка',
    'fbs_deliv_to_customer_amount'=>'Доставка покупателю',
    'fbs_first_mile_max_amount'=>'Приёмка и первая миля, верхняя оценка'
];

function cm_tariff_stamp(string $m,int $shop):string {
    // The owner can change this account in another request while the API call is in flight.
    unset($GLOBALS['avtom_settings_cache'][$shop ? "shop.$shop.mp_api" : 'mp_api']);
    cm_conn_read(true);
    $feed=cm_feed($m,$shop);
    $cfg=mp_api_for_shop($shop);
    $key=match($m){
        'wb'=>[$cfg['wb_token']??''],
        'ozon'=>[$cfg['ozon_client_id']??'',$cfg['ozon_api_key']??''],
        'ym'=>[$cfg['ymarket_business_id']??'',$cfg['ymarket_token']??'',cm_int($feed['campaign']??0,1,999999999999)],
        default=>throw new DomainException('Для этой площадки расходы вводятся вручную.')
    };
    cm_require(!array_filter($key,static fn($v)=>!is_scalar($v)||trim((string)$v)===''),'Подключите ключи выбранного магазина.');
    return hash('sha256',cm_json([$m,$shop,$key]));
}
function cm_tariff_scope(string $stamp,string $binding):string {
    return hash('sha256',cm_json([$stamp,$binding]));
}
function cm_tariff_basis(array $fees):int {
    $basis=(int)($fees['tariff_detail']['basis']??0);
    if($basis>0)return $basis;
    // Older Market calculations stored the trial price outside of the service breakdown.
    if(!empty($fees['tariff_at'])&&($fees['market']??'')==='ym'&&($fees['price']??'')!=='')return cm_cents($fees['price']);
    return 0;
}
function cm_tariff_cycle_key(string $m,array $v):string {
    if($m!=='ym')return '';
    $cycle=cm_text($v['payout']??'',12,true);
    cm_require(isset(CM_TARIFF_SCHEDULE[$cycle]),'Выберите график выплат Маркета.');
    return $cycle;
}
function cm_tariff_params(int $shop,string $cycle):array {
    $id=cm_int(cm_feed('ym',$shop)['campaign']??0,1,999999999999);
    $params=['campaignId'=>$id];
    if($cycle==='')return $params;
    if($cycle==='daily')return $params+['frequency'=>'DAILY'];
    cm_require(in_array($cycle,['1','2','4'],true),'Проверьте график выплат Маркета.');
    return $params+['frequency'=>'WEEKLY','paymentDelayWeeks'=>(int)$cycle];
}
function cm_tariff_money($v,int $max=1000000000):int {
    cm_require(is_int($v)||is_string($v)||is_float($v),'Площадка не передала числовое значение тарифа.');
    return cm_cents($v,$max);
}
function cm_tariff_offer(array $v):array {
    $offer=['categoryId'=>cm_int($v['category']??0,1,999999999999),'price'=>cm_tariff_money($v['price']??null)/100];
    cm_require($offer['price']>0,'Для Маркета укажите пробную цену продажи.');
    foreach(['length','width','height'] as $k){
        $offer[$k]=cm_tariff_money($v[$k]??null,1000000)/100;
        cm_require($offer[$k]>0,'Укажите размеры упаковки в сантиметрах.');
    }
    $offer['weight']=cm_int($v['weight']??0,1,10000000)/1000;
    return $offer;
}
/** Match the echo, never the order of results. Do not round a different parcel into a match. */
function cm_tariff_identity(array $offer):string {
    cm_require(cm_int($offer['quantity']??1,1)===1,'Ожидался расчёт на одну единицу товара.');
    $key=[cm_int($offer['categoryId']??0,1,999999999999)];
    foreach(['price','length','width','height'] as $k)$key[]=cm_tariff_money($offer[$k]??null);
    $mass=$offer['weight']??null;
    cm_require(!is_bool($mass)&&is_numeric($mass)&&$mass>0&&$mass<=10000&&abs(1000*$mass-round(1000*$mass))<0.000001,'Сверьте массу в граммах.');
    return 'ym/'.implode('/',$key).'/'.(int)round($mass*1000);
}
function cm_tariff_input(string $m,array $v):array {
    if($m==='wb'){$input=cm_int($v['category']??0,1,2147483647);return ["wb/$input",$input];}
    if($m==='ozon'){$input=cm_text($v['offer']??'',120);return ['ozon/'.$input,$input];}
    cm_require($m==='ym','Выберите магазин WB, Ozon или Маркета.');
    $offer=cm_tariff_offer($v);
    return [cm_tariff_identity($offer),$offer];
}
function cm_tariff_quote(string $m,array $row):array {
    if($m==='wb'){
        $rate=cm_tariff_money($row['kgvpMarketplace']??null,10000);
        return ['commission'=>cm_decimal($rate),'tariff_detail'=>['market'=>'wb','category'=>(int)$row['subjectID']]];
    }
    $services=[];
    if($m==='ozon'){
        $c=$row['commissions']??[];
        cm_require(is_array($c)&&isset($c['sales_percent_fbs'],$c['fbs_direct_flow_trans_max_amount'],$c['fbs_deliv_to_customer_amount']),'Не хватает тарифов FBS. Проверьте артикул и кабинет Ozon.');
        $commission=cm_tariff_money($c['sales_percent_fbs'],10000);
        foreach(['fbs_direct_flow_trans_max_amount','fbs_deliv_to_customer_amount','fbs_first_mile_max_amount'] as $type){
            if($type==='fbs_first_mile_max_amount'&&!array_key_exists($type,$c))continue;
            $val=cm_tariff_money($c[$type]);
            $services[$type]=['low'=>$val,'high'=>$val,'count'=>1];
        }
        $fees=['commission'=>cm_decimal($commission)];
        $meta=['offer'=>$row['offer_id']];
        if(isset($row['price']['price'])){
            cm_require(in_array($row['price']['currency_code']??'RUB',['RUB','RUR'],true),'Проверьте валюту цены Ozon. Нужны рубли.');
            $meta['basis']=cm_tariff_money($row['price']['price']);
            cm_require($meta['basis']>0,'Нет действующей цены Ozon. Сверьте цену в кабинете.');
        }
    }else{
        $items=$row['tariffs']??[];
        cm_require(is_array($items)&&$items&&count($items)<=200,'Нет полного расчёта услуг Маркета.');
        foreach($items as $item){
            $type=$item['type']??null;
            cm_require(is_string($type)&&isset(CM_TARIFF_SERVICE[$type])&&!str_starts_with($type,'fbs_'),'Маркет вернул неизвестную услугу. Передайте отчёт специалисту.');
            cm_require(!array_key_exists('currency',$item)||in_array($item['currency'],['RUB','RUR'],true),'Проверьте валюту тарифа. Нужны рубли.');
            $val=cm_tariff_money($item['amount']??null);
            $prev=$services[$type]??['low'=>$val,'high'=>$val,'count'=>0];
            $services[$type]=['low'=>min($prev['low'],$val),'high'=>max($prev['high'],$val),'count'=>$prev['count']+1];
        }
        ksort($services);
        $fees=['commission'=>'0.00','acquiring'=>'0.00'];
        $meta=['basis'=>cm_tariff_money($row['offer']['price'])];
    }
    $meta+=['market'=>$m,'services'=>$services,'low'=>array_sum(array_column($services,'low')),'high'=>array_sum(array_column($services,'high'))];
    cm_require($meta['high']<=1000000000,'Сумма услуг выше лимита. Сверьте тарифы вручную.');
    return $fees+['logistics'=>cm_decimal($meta['high']),'tariff_detail'=>$meta];
}

/** Deduplicate offers, then fan a successful quote back to all identical requests. */
function cm_tariff_batch(string $m,int $shop,string $cycle,array $requests):array {
    cm_require(count($requests)<=100,'В одном расчёте допустимо до 100 товаров.');
    $result=$sources=$unique=[];
    foreach($requests as $id=>$v){
        try{
            cm_require(is_array($v)&&cm_tariff_cycle_key($m,$v)===$cycle,'Проверьте график выплат.');
            [$key,$input]=cm_tariff_input($m,$v);
            $unique[$key]=$input;$sources[$key][]=$id;
        }catch(DomainException $e){$result[$id]=['note'=>$e->getMessage()];}
    }
    if(!$unique)return $result;
    $inputs=array_values($unique);
    $response=match($m){
        'wb'=>cm_api('wb',$shop,'GET','/api/v1/tariffs/commission?locale=ru')['report']??[],
        'ozon'=>cm_api('ozon',$shop,'POST','/v5/product/info/prices',[
            'filter'=>['offer_id'=>$inputs],'limit'=>count($inputs)])['items']??[],
        'ym'=>cm_api('ym',$shop,'POST','/v2/tariffs/calculate',[
            'parameters'=>cm_tariff_params($shop,$cycle),'offers'=>$inputs])['result']['offers']??[]
    };
    if(!$response||!is_array($response))throw new CmTransient('Площадка не вернула тарифы. Проверьте доступ и повторите расчёт.');
    $byKey=[];
    foreach($response as $row){
        if(!is_array($row))continue;
        try{
            $key=match($m){
                'ym'=>is_array($row['offer']??null)?cm_tariff_identity($row['offer']):'',
                'wb'=>'wb/'.cm_int($row['subjectID']??0,1,2147483647),
                'ozon'=>is_string($row['offer_id']??null)?'ozon/'.$row['offer_id']:''
            };
        }catch(DomainException){continue;}
        if(!isset($sources[$key]))continue;
        if(isset($byKey[$key])){$byKey[$key]=['note'=>'Площадка прислала несколько ответов на один товар. Сверьте тариф вручную.'];continue;}
        try{$byKey[$key]=['quote'=>cm_tariff_quote($m,$row)];}
        catch(DomainException $e){$byKey[$key]=['note'=>$e->getMessage()];}
    }
    $missing=match($m){
        'ym'=>'Маркет не подтвердил категорию, цену и размеры. Сверьте данные упаковки.',
        'wb'=>'Нет комиссии WB. Сверьте ID предмета.',
        'ozon'=>'Нет расчёта FBS. Сверьте идентификатор товара Ozon и магазин.'
    };
    foreach($sources as $key=>$ids)foreach($ids as $id)$result[$id]=$byKey[$key]??['note'=>$missing];
    return $result;
}
function cm_tariff(string $m,int $shop,array $in):array {
    $r=cm_tariff_batch($m,$shop,cm_tariff_cycle_key($m,$in),[$in])[0];
    cm_require(isset($r['quote']),$r['note']??'Проверьте поля тарифа.');
    return $r['quote'];
}
function cm_tariff_same(string $market,array $a,array $b):bool {
    $keys=match($market){
        'wb'=>['category','commission'],
        'ozon'=>['offer','commission','logistics'],
        'ym'=>['category','commission','acquiring','logistics','payout','price','length','width','height','weight'],
        default=>[]
    };
    foreach($keys as $key)if((string)($a[$key]??'')!==(string)($b[$key]??''))return false;
    return true;
}
function cm_tariff_claim(int $now):?array {
    if(!q_val('SELECT 1 FROM cm_rateload WHERE paused=0 AND next_try<=? LIMIT 1',[$now]))return null;
    return cm_tx(static function()use($now){
        $goal=q_one('SELECT t.channel,t.cycle,t.batch_size FROM cm_rateload t LEFT JOIN cm_rate_lock l USING(channel)
            WHERE t.paused=0 AND t.next_try<=? AND (l.available IS NULL OR l.available<=?)
            ORDER BY t.next_try,t.channel,t.cycle,t.product LIMIT 1',[$now,$now]);
        if(!$goal)return null;
        $channel=$goal['channel'];
        $nonce=cm_id();
        q("INSERT INTO cm_rate_lock(channel,available,nonce) VALUES(?,?,?)
            ON CONFLICT(channel) DO UPDATE SET available=excluded.available,nonce=excluded.nonce,note=''",[$channel,$now+180,$nonce]);
        $rows=q_all('SELECT t.*,p.fees FROM cm_rateload t JOIN cm_price p USING(product,channel)
            WHERE t.channel=? AND t.cycle=? AND t.paused=0 AND t.next_try<=? AND t.batch_size=? ORDER BY t.next_try,t.product LIMIT '.(int)$goal['batch_size'],[$channel,$goal['cycle'],$now,$goal['batch_size']]);
        return $goal+compact('rows','nonce');
    });
}

function cm_tariff_cycle(?int $now=null):int {
    if(cm_cfg('network')!==true&&!(cfg('dev')&&cm_cfg('http') instanceof Closure))return 0;
    $now??=time();
    $batch=cm_tariff_claim($now);
    if(!$batch)return 0;
    ['channel'=>$channel,'cycle'=>$cycle,'rows'=>$rows,'nonce'=>$nonce]=$batch;
    [$m,$slot]=explode('.',$channel);
    $shop=(int)$slot;
    $fail='';$gate=0;$retry=false;$result=[];$work=[];$pause=[];$split=false;
    try{
        $stamp=cm_tariff_stamp($m,$shop);
        $scopes=cm_rate_scopes($channel,array_column($rows,'product'));
        foreach($rows as $row){
            $id=$row['product'];
            if(!hash_equals($row['stamp'],$stamp)){
                $pause[$id]='Реквизиты изменились. Сверьте магазин и заново сохраните расчёт.';
                continue;
            }
            $fees=json_decode($row['fees'],true);
            if(!is_array($fees)){$pause[$id]='Не удаётся прочитать расчёт. Обратитесь к специалисту.';continue;}
            if($row['scope']!==''&&($scopes[$id]['digest']??null)!==$row['scope']){
                $pause[$id]='Изменилась карточка или привязка. Сверьте параметры и запустите расчёт ещё раз.';
                continue;
            }
            $preset=json_decode($row['preset'],true);
            $work[$id]=is_array($preset)?array_replace($fees,$preset):$fees;
        }
        if($work)$result=cm_tariff_batch($m,$shop,$cycle,$work);
        cm_require(hash_equals($stamp,cm_tariff_stamp($m,$shop)),'Во время проверки изменился магазин. Сверьте подключение.');
    }catch(Throwable $e){
        $fail=cm_safe($e);
        $split=count($work)>1&&$e instanceof CmRequestRejected&&in_array($e->getCode(),[400,422],true);
        $retry=$split||$e instanceof CmTransient;
        if($e instanceof CmServiceWait)$gate=max(60,$e->delay);
        elseif($retry)$gate=60;
        else $gate=300;
    }
    $saved=0;
    // No HTTP inside a write transaction. Limit each write group so checkout can interleave.
    foreach(array_chunk($rows,10) as $group){
        $saved+=cm_tx(static function()use($group,$work,$result,$fail,$retry,$pause,$now,$channel,$nonce,$gate,$split,$m,$shop){
            if(q_val('SELECT nonce FROM cm_rate_lock WHERE channel=?',[$channel])!==$nonce)return 0;
            $account=null;
            if($fail===''){
                try{$account=cm_tariff_stamp($m,$shop);}
                catch(DomainException|RuntimeException){/* Pause without writing an unverified quote. */}
            }
            $current=cm_rate_scopes($channel,array_column($group,'product'));
            $n=0;
            foreach($group as $row){
                $id=$row['product'];
                $fresh=q_one('SELECT t.*,p.fees FROM cm_rateload t JOIN cm_price p USING(product,channel) WHERE product=? AND channel=?',[$id,$channel]);
                if($fresh!==$row)continue;
                $note=$pause[$id]??($fail!==''?$fail:($result[$id]['note']??''));
                $paused=isset($pause[$id])||($fail!==''&&!$retry);
                if($fail===''&&$account!==$row['stamp']){
                    $paused=true;$note='Изменился магазин. Проверьте подключение и заново запросите тариф.';
                }elseif(!isset($current[$id])||($row['scope']!==''&&$current[$id]['digest']!==$row['scope'])){
                    $paused=true;$note='Изменилась привязка во время проверки. Сверьте магазин и параметры тарифа.';
                }
                $fees=null;
                if($note===''){
                    try{
                        cm_require(isset($result[$id]['quote']),'Тариф отсутствует. Сверьте параметры товара.');
                        $fees=array_replace($work[$id],$result[$id]['quote']);
                        $fees['tariff_at']=$now;
                        $fees['tariff_scope']=cm_tariff_scope($account,$current[$id]['digest']);
                        $fees['market']=$m;$fees['shop']=$shop;
                        cm_fin_rate($fees);
                    }catch(DomainException $e){$fees=null;$note=cm_safe($e);}
                }
                if($fees!==null){
                    $last=json_decode($row['fees'],true);$last['tariff_at']=$now;
                    if($last===$fees)q('UPDATE cm_price SET fees=?,updated=? WHERE product=? AND channel=?',[cm_json($fees),$now,$id,$channel]);
                    else cm_fin_store($id,$channel,$fees,'Планировщик','Тариф API');
                    $n++;
                    if($row['once_only']){
                        q('DELETE FROM cm_rateload WHERE product=? AND channel=?',[$id,$channel]);
                        continue;
                    }
                    $failures=0;$delay=86400;
                }else{
                    $failures=min(10,(int)$row['failures']+1);
                    $delay=$retry?max($gate,min(21600,120*(1<<$failures))):86400;
                }
                $batchSize=100;
                if($split&&!$paused){
                    $batchSize=max(1,intdiv(count($work),2));
                    $note='Площадка отклонила группу. Повторим проверку меньшими частями.';
                    $delay=90;
                }elseif($retry)$batchSize=$row['batch_size'];
                q('UPDATE cm_rateload SET updated=?,next_try=?,failures=?,paused=?,note=?,batch_size=? WHERE product=? AND channel=?',
                    [$now,$now+$delay,$failures,(int)$paused,$note,$batchSize,$id,$channel]);
            }
            return $n;
        });
    }
    q('UPDATE cm_rate_lock SET available=?,note=? WHERE channel=? AND nonce=?',[$now+max(15,$gate),$fail,$channel,$nonce]);
    return $saved;
}

/** Keep the quoted total unchanged, but compare each reported service against the right expense. */
function cm_tariff_buckets(array $fees,int $qty,int $gross):array {
    $amount=cm_cents($fees['logistics']??0);
    $detail=$fees['tariff_detail']??[];
    if(($detail['market']??'')==='ozon'&&!empty($detail['basis']))
        cm_require($gross===$detail['basis']*$qty,'Цена в заказе отличается от цены расчёта Ozon. Уточните услуги по отчёту магазина.');
    if(($detail['market']??'')!=='ym')return ['shipping'=>$amount*$qty];
    cm_require(!empty($detail['basis'])&&$gross===$detail['basis']*$qty,'Цена в заказе отличается от цены расчёта Маркета. Уточните услуги по отчёту магазина.');
    $out=[];
    foreach($detail['services'] as $type=>$entry){
        $bucket=match($type){
            'AGENCY_COMMISSION','PAYMENT_TRANSFER'=>'acquiring',
            'FEE'=>'commission',
            'DELIVERY_TO_CUSTOMER','CROSSREGIONAL_DELIVERY','EXPRESS_DELIVERY','MIDDLE_MILE'=>'shipping',
            'SORTING','ORDER_ASSEMBLY','ITEM_BOOKING'=>'other',
            default=>throw new DomainException('Сверьте состав тарифа Маркета.')
        };
        $out[$bucket]=($out[$bucket]??0)+$entry['high']*$qty;
    }
    cm_require(array_sum($out)===$amount*$qty,'Сумма тарифа Маркета изменилась. Сверьте её в отчёте.');
    return $out;
}
