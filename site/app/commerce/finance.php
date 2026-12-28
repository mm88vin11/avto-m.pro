<?php
if(!defined('AVTOM'))exit;

require_once __DIR__.'/profit.php';
require_once __DIR__.'/repricing.php';
const CM_RATE_FIELDS=['commission'=>'Комиссия','acquiring'=>'Эквайринг','tax'=>'Налоги','ads'=>'Реклама','other'=>'Прочие расходы'];
const CM_FIXED_FIELDS=['logistics'=>'Логистика','packing'=>'Упаковка','storage'=>'Хранение','surcharge'=>'Прочие затраты'];
const CM_FIN_STATUSES=['missing'=>'Нет расчёта','unlisted'=>'Нет цены продажи','loss'=>'Убыток','below'=>'Ниже цели','good'=>'В пределах цели','stale'=>'Обновить данные'];
const CM_BILLS=['rent'=>'Аренда','salary'=>'Оплата труда','promotion'=>'Реклама','software'=>'Сервисы','delivery'=>'Перевозки','other'=>'Прочие расходы'];
const CM_REAL=['purchase'=>'Закупка','commission'=>'Комиссия','shipping'=>'Доставка и возвраты','acquiring'=>'Эквайринг','tax'=>'Налоги','ads'=>'Реклама','other'=>'Упаковка и прочее'];

function cm_channels_list():array {
    $out=['site.0'=>'Сайт'];
    foreach(CM_MARKETS as $key=>$text){
        if($key==='site')continue;
        foreach(shop_list($key==='avito'?'avito':'mp') as $shop=>$name)$out[$key.'.'.$shop]=$text.' · '.$name;
    }
    return $out;
}
function cm_fin_channel(array $data):string {
    $c=$data['channel']??(($data['market']??'site').'.'.(int)($data['shop']??0));
    cm_require(is_string($c)&&isset(cm_channels_list()[$c]),'Выберите действующий магазин.');
    return $c;
}
function cm_fin_rate(array $fees):array {
    $rate=$fixed=0;
    foreach(CM_RATE_FIELDS as $k=>$name)$rate+=cm_cents($fees[$k]??0,10000);
    foreach(CM_FIXED_FIELDS as $k=>$name)$fixed+=cm_cents($fees[$k]??0);
    $target=cm_cents($fees['target']??0,10000);
    $markup=cm_cents($fees['markup']??0,1000000);
    // Expected reverse logistics per retained unit = losses per return * returns / retained.
    $returns=cm_cents($fees['return_rate']??0,9999);
    $reverse=cm_cents($fees['reverse']??0);
    $reserve=intdiv($returns*$reverse+9999-$returns,10000-$returns);
    cm_require($rate+$target<10000,'Расходы в процентах вместе с целевой маржой должны быть меньше 100%.');
    $fixed+=$reserve;
    return compact('rate','fixed','target','markup','reserve');
}
function cm_charge(int $amount,int $rate):int {
    return intdiv($amount,10000)*$rate+intdiv(($amount%10000)*$rate+9999,10000);
}
function cm_margin(int $cost,int $price,array $fees,?int $median=null):array {
    cm_require($cost>0&&$cost<=1000000000&&$price>=0&&$price<=1000000000,'Укажите себестоимость и проверьте цену.');
    $terms=cm_fin_rate($fees);
    ['rate'=>$rate,'fixed'=>$fixed,'target'=>$target,'markup'=>$markup]=$terms;
    $floor=static function(int $need)use($cost,$fixed,$rate){
        $p=intdiv(($cost+$fixed)*10000+9999-$rate-$need,10000-$rate-$need);
        cm_require($p<=1000000000,'При заданных расходах цена выше лимита. Проверьте проценты.');
        // A rounded commission may require a few more kopecks at a fractional threshold.
        while($p-$cost-$fixed-cm_charge($p,$rate)<cm_charge($p,$need))$p++;
        return $p;
    };
    $breakEven=$floor(0);
    $minPrice=$floor($target);
    $markupPrice=cm_retail($cost,[0=>$markup]);
    $recommended=max($minPrice,$markupPrice,($fees['ignore_median']??false)?0:($median??0));
    $step=cm_int($fees['step']??1,1,100000);
    $recommended=intdiv($recommended+$step-1,$step)*$step;
    while($recommended<=1000000000&&$recommended-$cost-$fixed-cm_charge($recommended,$rate)<cm_charge($recommended,$target))$recommended+=$step;
    cm_require($recommended<=1000000000,'Проверьте наценку, минимальная цена выше 10 млн ₽.');
    if($price===0)$price=$recommended;
    $variable=cm_charge($price,$rate);
    $expenses=$fixed+$variable;
    $profit=$price-$cost-$expenses;
    $margin=round(100*$profit/$price,2);
    $roi=round(100*$profit/$cost,2);
    $goalMet=$profit>=cm_charge($price,$target);
    // Two separate ceiling operations can create isolated failing kopecks above the first valid price.
    // Beyond one full kopeck of headroom every higher price meets the same target.
    $safeFloor=$minPrice;
    if($rate&&$target){
        $guaranteed=intdiv(($cost+$fixed+1)*10000+9999-$rate-$target,10000-$rate-$target);
        for($test=min($guaranteed,$price)-1;$test>$minPrice;$test--){
            if($test-$cost-$fixed-cm_charge($test,$rate)<cm_charge($test,$target)){$safeFloor=$test+1;break;}
        }
    }
    $discount=$goalMet?max(0,$price-$safeFloor):0;
    return compact('cost','price','variable','expenses','profit','margin','roi','discount','breakEven','recommended','minPrice','safeFloor','median','markupPrice','goalMet')+$terms;
}
function cm_fin_catalog(array $products,string $channel='site.0'):array {
    if(!$products)return [];
    $ids=array_map('intval',array_keys($products));
    $set=implode(',',$ids);
    product_links_load($products);
    $manual=mp_manual_price_rows($ids);
    $catalog=setting_raw('mp_display_prices')?:[];
    $rules=mp_discount_rules();$default=mp_discount_default();
    $plans=array_column(q_all("SELECT * FROM cm_price WHERE product IN ($set) AND channel=?",[$channel]),null,'product');
    $parts=array_column(q_all("SELECT c.product, SUM(o.cost*c.units) cost, MIN(o.updated) oldest,MIN(CAST(o.qty/c.units AS INTEGER)) capacity FROM cm_part c JOIN cm_offer o ON o.id=c.offer WHERE c.product IN ($set) GROUP BY c.product"),null,'product');
    $stock=array_column(q_all("SELECT s.product,s.price,s.qty,s.buffer,s.revision,t.qty sale_qty FROM cm_stock s JOIN cm_sale_stock t ON t.product=s.product WHERE s.product IN ($set)"),null,'product');
    $fixed=array_flip(array_column(q_all("SELECT substr(key,14) AS id FROM settings WHERE key LIKE 'manual_price.%' AND value='true'"),'id'));
    $ttl=(int)cm_cfg('offer_ttl',86400);
    $rows=[];
    [$market,$shop]=explode('.',$channel);$source=$market==='ym'?'ymarket':$market;
    $scopes=[];$sellerStamp=null;
    if($plans&&in_array($market,['ym','ozon','wb'],true)){
        try{$sellerStamp=cm_tariff_stamp($market,(int)$shop);}
        catch(DomainException|RuntimeException){/* Manual fee calculations still work without a connected seller. */}
        if($sellerStamp!==null)$scopes=cm_rate_scopes($channel,array_keys($plans));
    }
    foreach($products as $id=>$p){
        $rule=$rules[$id]??$default;
        $fees=json_decode($plans[$id]['fees']??'[]',true)?:[];
        $inputs=mp_calculation_inputs($catalog,$p,$manual[$id]??[],$rule);
        $offer=mp_calculate_offer($inputs,mp_offer_source($rule,isset($fixed[$id])),$rule);
        $quotes=[];$aged=false;
        foreach(mp_price_markets() as $key=>$name){
            $v=$inputs[$key]??null;
            if(!$v)continue;
            $pair=mp_price_snapshot_pair($catalog[$key]??[],$p,$key);
            $manualValue=mp_buyer_price($manual[$id][$key]??[])!==null;
            $owner=(int)($p['market_shops'][$key]??0);
            $stamp=$owner?($catalog[$key]['shops'][$owner]['at']??0):($catalog[$key]['at']??0);
            $stale=!$manualValue&&(!empty($pair['archived'])||!$stamp||$stamp<time()-86400*2);
            $quotes[$key]=['price'=>(int)round($v*100),'used'=>in_array($key,$fees['sources']??$inputs['eligible'],true)&&!$stale,
                'stale'=>$stale,'basis'=>$inputs['basis'][$key],'shop'=>$owner,'at'=>$manualValue?0:(int)$stamp];
            if($stale&&in_array($key,$fees['sources']??$inputs['eligible'],true))$aged=true;
        }
        $median=cm_fin_median($quotes);
        $s=$stock[$id]??null;
        $current=$market==='site'?($s['price']??(int)round(($offer['current']??0)*100)):
            ((int)($quotes[$source]['shop']??-1)===(int)$shop?($quotes[$source]['price']??0):0);
        $historic=$market!=='site'&&$current&&!empty($quotes[$source]['stale']);
        if($historic)$current=0;
        $cost=$parts[$id]['cost']??(isset($fees['cost'])&&$fees['cost']!==''?cm_cents($fees['cost']):0);
        $stale=isset($parts[$id])&&$parts[$id]['oldest']<time()-$ttl;
        $status='missing';$calc=null;$reason='';
        if($fees&&$cost){
            try{
                $calc=cm_margin($cost,$current,$fees,$median);
                if($current)$status=$calc['profit']<0?'loss':($calc['goalMet']?'good':'below');
                else $status='unlisted';
                $basis=cm_tariff_basis($fees);
                if(isset($fees['tariff_at'])){
                    if(!isset($scopes[$id])||($fees['tariff_scope']??null)!==cm_tariff_scope($sellerStamp,$scopes[$id]['digest']))
                        $reason='Сверьте магазин и привязку товара. Затем нажмите «Загрузить тарифы».';
                    elseif($fees['tariff_at']<time()-172800)$reason='Тарифу больше двух суток. Нажмите «Загрузить тарифы».';
                    elseif($basis&&$current&&$basis!==$current)$reason='Цена продажи изменилась. Сверьте цену и повторно загрузите тарифы.';
                }
                if($reason!=='')$calc=null;
                if($stale||$reason!=='')$status='stale';
            }catch(DomainException $e){$reason=$e->getMessage();}
        }
        if($historic)$status='stale';
        $rows[$id]=compact('id','fees','cost','current','status','calc','quotes','median','stale','aged','reason')+
            ['stock'=>$s,'sku'=>$p['sku'],'title'=>$p['name'],'published'=>$p['published'],'parts'=>$parts[$id]??null,'updated'=>$plans[$id]['updated']??0];
    }
    return $rows;
}
function cm_fin_median(array $quotes):?int {
    $values=array_column(array_filter($quotes,fn($a)=>$a['used']),'price');
    sort($values,SORT_NUMERIC);$n=count($values);
    return $n?intdiv($values[intdiv($n-1,2)]+$values[intdiv($n,2)]+1,2):null;
}
function cm_fin_one(int $id,string $channel):array {
    return cm_fin_catalog([$id=>cm_item($id)],$channel)[$id];
}
function cm_fin_params(array $v):array {
    $out=[];
    foreach(CM_FIXED_FIELDS+CM_RATE_FIELDS+array_flip(['reverse','return_rate','target','markup']) as $k=>$_)
        $out[$k]=cm_decimal(cm_cents(($v[$k]??'')===''?0:$v[$k]));
    $out['step']=cm_int($v['step']??1,1,100000);
    $out['sources']=array_values(array_intersect(array_keys(mp_price_markets()),(array)($v['sources']??[])));
    $out['ignore_median']=!$out['sources'];
    cm_fin_rate($out);
    return $out;
}
function cm_fin_store(int $id,string $channel,array $fees,string $actor,string $kind):void {
    $json=cm_json($fees);
    cm_tx(function()use($id,$channel,$fees,$actor,$kind,$json){
        $old=q_one('SELECT * FROM cm_price WHERE product=? AND channel=?',[$id,$channel]);
        if(($old['fees']??null)===$json)return;
        q('INSERT INTO cm_price(product,channel,fees,updated) VALUES(?,?,?,?) ON CONFLICT(product,channel) DO UPDATE SET fees=excluded.fees,updated=excluded.updated',[$id,$channel,$json,time()]);
        q_ins('cm_price_log',['product'=>$id,'channel'=>$channel,'kind'=>$kind,'details'=>cm_json(['from'=>json_decode($old['fees']??'null',true),'to'=>$fees]),'actor'=>$actor,'created'=>time()]);
    });
}
// Fingerprint only the inputs that affect this calculation, not unrelated sales or other SKUs.
function cm_fin_revision(array $r,string $channel):string {
    $id=$r['id'];
    [$market,$shop]=explode('.',$channel);
    $stamp=$scope=$schedule=null;
    if(in_array($market,['ym','ozon','wb'],true)){
        try{$stamp=cm_tariff_stamp($market,(int)$shop);}
        catch(DomainException|RuntimeException){}
        $scope=cm_rate_scopes($channel,[$id])[$id]['digest']??null;
        $schedule=cm_rate_names([$id],$channel)[$id]??null;
    }
    $components=q_all('SELECT c.offer,c.units,o.cost FROM cm_part c JOIN cm_offer o ON o.id=c.offer WHERE c.product=? ORDER BY c.offer',[$id]);
    $quotes=array_map(static fn($q)=>[$q['price'],$q['shop'],$q['used'],$q['stale']],$r['quotes']);
    return hash('sha256',cm_json([$id,$channel,$r['fees'],$r['current'],$r['cost'],$r['stale'],$quotes,$components,$stamp,$scope,$schedule]));
}
function cm_fin_estimate(array $v,string $actor):array {
    $id=cm_int($v['id'],1,2147483647);$channel=cm_fin_channel($v);
    [$m,$shop]=explode('.',$channel);
    $r=cm_fin_one($id,$channel);
    $auto=isset($v['auto_rate']);
    $revision=cm_fin_revision($r,$channel);
    if(isset($v['calc_rev']))cm_require(is_string($v['calc_rev'])&&hash_equals($revision,$v['calc_rev']),'Расчёт уже изменился. Откройте его снова и проверьте новые данные.');
    $stamp=null;$scope='';
    cm_require(!isset($v['manual_rates'])||(!$auto&&($v['task']??'')!=='tariff'),'Выберите один вариант. Для ручных условий выключите автоматический запрос тарифа.');
    if(($v['task']??'')==='tariff'||$auto){
        cm_require(in_array($m,['wb','ozon','ym'],true),'Для этой площадки расходы вводятся вручную.');
        $stamp=cm_tariff_stamp($m,(int)$shop);
        $binding=cm_rate_scopes($channel,[$id])[$id];
        $scope=$binding['digest'];
        $v=cm_rate_bind($m,$binding,$v)+$v;
        $quote=cm_tariff($m,(int)$shop,$v);
        $v=array_replace($v,$quote);
        $at=time();
    }
    $fees=cm_fin_params($v)+['market'=>$m,'shop'=>(int)$shop,'cost'=>$r['parts']?'':cm_decimal(cm_cents(($v['cost']??'')===''?0:$v['cost'])),
        'price'=>($v['price']??'')===''?'':cm_decimal(cm_cents($v['price']))];
    foreach(['offer','category','weight','length','width','height'] as $k)$fees[$k]=cm_text($v[$k]??'',120,true);
    if($m==='ym')$fees['payout']=cm_tariff_cycle_key($m,$v);
    if(isset($at)){
        $fees['tariff_at']=$at;
        $fees['tariff_detail']=$quote['tariff_detail'];
        $fees['tariff_scope']=cm_tariff_scope($stamp,$scope);
    }elseif(isset($r['fees']['tariff_at'])&&!isset($v['manual_rates'])){
        cm_require(cm_tariff_same($m,$r['fees'],$fees),'Изменились условия тарифа. Загрузите тарифы ещё раз либо отметьте, что проверили их вручную.');
        $fees+=array_intersect_key($r['fees'],array_flip(['tariff_at','tariff_detail','tariff_scope']));
    }
    $values=cm_fin_simulate($r,$fees);
    cm_tx(function()use($id,$channel,$fees,$actor,$auto,$m,$shop,$stamp,$revision,$scope){
        foreach(['mp_display_prices','mp_discount_default','wb_discount_default'] as $key)unset($GLOBALS['avtom_settings_cache'][shop_key($key)]);
        $current=cm_fin_one($id,$channel);
        cm_require(hash_equals($revision,cm_fin_revision($current,$channel)),'Во время проверки изменились условия, закупка или расписание. Сверьте обновлённый расчёт.');
        if($stamp!==null)cm_require(cm_rate_scopes($channel,[$id])[$id]['digest']===$scope&&hash_equals($stamp,cm_tariff_stamp($m,(int)$shop)),'Изменились реквизиты магазина. Сверьте подключение и обновите тарифы.');
        cm_fin_store($id,$channel,$fees,$actor,'Расчёт');
        if($auto)q('INSERT OR REPLACE INTO cm_rateload(product,channel,updated,next_try,stamp,cycle,scope) VALUES(?,?,?,?,?,?,?)',
            [$id,$channel,time(),time()+86400,$stamp,$fees['payout']??'',$scope]);
        else q('DELETE FROM cm_rateload WHERE product=? AND channel=?',[$id,$channel]);
        cm_price_day_write(cm_fin_one($id,$channel),$channel);
    });
    return compact('values','fees','channel');
}
function cm_fin_simulate(array $r,array $fees):array {
    $quotes=$r['quotes'];
    if(isset($fees['sources']))foreach($quotes as $k=>&$q)$q['used']=!$q['stale']&&in_array($k,$fees['sources'],true);
    unset($q);
    $cost=$r['parts']['cost']??cm_cents(($fees['cost']??'')===''?0:$fees['cost']);
    return cm_margin($cost,($fees['price']??'')!==''?cm_cents($fees['price']):$r['current'],$fees,cm_fin_median($quotes));
}
