<?php
if(!defined('AVTOM'))exit;

/** Owner-only simulation. Plan values never enter storefront pricing or outbound jobs. */
function cm_plan_read(array $in):array {
    $quantity=cm_int($in['quantity']??1,1,100000);
    $discount=cm_cents(($in['discount']??'')===''?0:$in['discount'],9999);
    $growth=cm_cents(($in['growth']??'')===''?0:$in['growth'],100000);
    $overhead=cm_cents(($in['overhead']??'')===''?0:$in['overhead']);
    $extra=cm_cents(($in['extra']??'')===''?0:$in['extra'],9999);
    $target=cm_cents(($in['objective']??'')===''?0:$in['objective']);
    $price=($in['scenario_price']??'')!==''?cm_cents($in['scenario_price']):null;
    cm_require($price!==0,'Укажите цену больше нуля или оставьте поле пустым.');
    return compact('quantity','discount','growth','overhead','extra','target','price');
}
function cm_plan_print(array $params):array {
    return ['quantity'=>$params['quantity'],'discount'=>cm_decimal($params['discount']),'growth'=>cm_decimal($params['growth']),
        'overhead'=>cm_decimal($params['overhead']),'extra'=>cm_decimal($params['extra']),'objective'=>cm_decimal($params['target']),
        'scenario_price'=>$params['price']===null?'':cm_decimal($params['price'])];
}
/** A seller-funded discount rounds up, so the net unit price is rounded down. */
function cm_plan_sale(array $r,array $params):array {
    $fees=$r['fees'];
    cm_require($fees&&$r['cost'],'Сохраните расчёт с закупкой и тарифами.');
    cm_require(!$r['stale']&&$r['status']!=='stale','Обновите закупку, тариф или цену площадки.');
    $cost=$r['cost']+cm_charge($r['cost'],$params['growth']);
    $base=$params['price']??$r['current'];
    cm_require($base>0,'Нет текущей цены. Введите общую цену для сравнения.');
    $net=$base-cm_charge($base,$params['discount']);
    cm_require($net>0,'После скидки цена ниже одной копейки.');
    $fees['ads']=cm_decimal(cm_cents($fees['ads']??0)+$params['extra']);
    $unit=cm_margin($cost,$net,$fees,$r['median']);
    $count=$params['quantity'];
    $revenue=$net*$count;
    $contribution=$unit['profit']*$count;
    $profit=$contribution-$params['overhead'];
    $invested=$cost*$count;
    $margin=round($profit*100/$revenue,2);
    $needs=$params['overhead']+$params['target'];
    $volume=$unit['profit']>0?intdiv($needs+$unit['profit']-1,$unit['profit']):($needs===0&&$unit['profit']===0?0:null);
    $surcharge=cm_cents($fees['surcharge']??0)+intdiv($needs+$count-1,$count);
    $required=null;
    if($surcharge<=1000000000){
        $req=['target'=>0,'markup'=>0,'step'=>1,'surcharge'=>cm_decimal($surcharge)]+$fees;
        try{
            $minimum=cm_margin($cost,0,$req)['breakEven'];
            $pre=intdiv($minimum*10000+(9999-$params['discount']),10000-$params['discount']);
            if($pre<=1000000000)$required=$pre;
        }catch(DomainException $e){/* A very large profit goal can be out of range even when this sale is valid. */}
    }
    // A lower discounted price may be valid while an intervening kopeck fails the margin goal.
    // The displayed "up to" limit must hold for every smaller discount from the original price.
    $initial=$base===$net?$unit:cm_margin($cost,$base,$fees,$r['median']);
    $policy=max($unit['markupPrice'],!empty($fees['ignore_median'])?0:($r['median']??0));
    $safePrice=max($initial['safeFloor'],$policy);
    $available=max(0,(int)($r['stock']['sale_qty']??$r['stock']['qty']??0)-(int)($r['stock']['buffer']??0));
    $short=isset($r['stock']['qty'])?max(0,$count-$available):null;
    $maxPct=$initial['goalMet']&&$base>=$safePrice?intdiv(($base-$safePrice)*10000,$base):null;
    $meets=$profit>=$params['target'];
    $unitMeets=$unit['goalMet']&&$net>=$policy;
    $basis=cm_tariff_basis($fees);
    $sensitive=$basis>0&&$basis!==$net;
    if($basis){
        $maxPct=null;
        if($required!==null&&$required-cm_charge($required,$params['discount'])!==$basis)$required=null;
    }
    return compact('basis','cost','base','net','revenue','invested','profit','margin','contribution','volume','required','maxPct','meets','short','unit','unitMeets','sensitive');
}
function cm_plan_matrix(int $id,string $primary,array $params):array {
    $shops=cm_channels_list();
    cm_require(isset($shops[$primary]),'Выберите действующий магазин.');
    $saved=array_column(q_all('SELECT channel FROM cm_price WHERE product=?',[$id]),'channel');
    $result=[];$valid=[];
    foreach([$primary=>$shops[$primary]]+$shops as $key=>$label){
        $entry=compact('key','label');
        if(!in_array($key,$saved,true)){
            $result[$key]=$entry+['why'=>'Не задана закупка или условия.'];
            continue;
        }
        try{
            $r=cm_fin_one($id,$key);
            $calc=cm_plan_sale($r,$params);
            $result[$key]=$entry+['why'=>'','calc'=>$calc,'fees'=>$r['fees'],'basis'=>$r['cost'],'median'=>$r['median'],'stock'=>$r['stock']];
            if(!$calc['sensitive'])$valid[$key]=$calc['profit'];
        }catch(DomainException $e){$result[$key]=$entry+['why'=>$e->getMessage()];}
    }
    arsort($valid,SORT_NUMERIC);
    $best=count($valid)>1&&reset($valid)>0?array_keys($valid,max($valid),true):[];
    $digest=hash('sha256',cm_json([$id,$params,$result[$primary]]));
    return compact('result','best','digest');
}
function cm_plan_action(array $v,string $actor):array {
    $id=cm_int($v['id']??0,1,2147483647);
    $channel=cm_fin_channel($v);
    $sku=cm_item($id)['sku'];
    $url=cm_page('cost').'?'.http_build_query(['sku'=>$sku,'channel'=>$channel,'plan'=>1]);
    if($v['task']==='plan_archive'){
        $key=cm_int($v['saved']??0,1,2147483647);
        cm_require(q('UPDATE cm_scenario SET archived=? WHERE product=? AND channel=? AND id=? AND archived IS NULL',[time(),$id,$channel,$key])->rowCount()===1,'Сценарий уже в архиве.');
        cm_log('Сценарий перенесён в архив',$sku.' · №'.$key,$actor);
        return ['redirect'=>$url,'text'=>'Сценарий в архиве.'];
    }
    cm_require($v['task']==='plan_save','Сначала сравните цены.');
    $params=cm_plan_read($v);
    $title=cm_text($v['title']??'',80);
    $nonce=cm_text($v['nonce']??'',32);
    cm_require(preg_match('/^[0-9a-f]{32}$/D',$nonce),'Повторите расчёт перед сохранением.');
    $key=cm_tx(function()use($id,$channel,$v,$actor,$params,$title,$nonce){
        $prior=q_one('SELECT * FROM cm_scenario WHERE nonce=?',[$nonce]);
        if($prior){
            cm_require($prior['product']===$id&&$prior['channel']===$channel&&$prior['params']===cm_json($params)&&$prior['title']===$title,'Сценарий уже сохранён. Обновите страницу.');
            return $prior['id'];
        }
        $matrix=cm_plan_matrix($id,$channel,$params);
        $entry=$matrix['result'][$channel];
        cm_require(isset($entry['calc'])&&hash_equals($matrix['digest'],(string)($v['digest']??'')),'Условия изменились. Сначала пересчитайте пример.');
        $key=q_ins('cm_scenario',['product'=>$id,'channel'=>$channel,'actor'=>$actor,'created'=>time(),'title'=>$title,'nonce'=>$nonce,
            'params'=>cm_json($params),'result'=>cm_json($entry)]);
        cm_log('Сохранён план продаж','№'.$key.' · '.$title,$actor);
        return $key;
    });
    return ['redirect'=>$url.'&saved='.$key,'text'=>'Сценарий сохранён. Цены и остатки остались прежними.'];
}
function cm_price_day_write(array $r,string $channel):void {
    $date=cm_fin_date(date('Y-m-d'));
    $basis=cm_tariff_basis($r['fees']);
    $usable=$r['status']!=='stale'&&!$r['stale']&&(!$basis||$basis===($r['calc']['recommended']??null));
    $sources=array_map(fn($q)=>['price'=>$q['price'],'used'=>$q['used'],'at'=>$q['at'],'stale'=>$q['stale']],$r['quotes']);
    q('INSERT INTO cm_price_day(product,day,channel,current,cost,median,safe_price,sources,sampled)
        VALUES(?,?,?,?,?,?,?,?,?) ON CONFLICT(product,channel,day) DO UPDATE SET current=excluded.current,cost=excluded.cost,
        median=excluded.median,safe_price=excluded.safe_price,sources=excluded.sources,sampled=excluded.sampled',
        [$r['id'],$date,$channel,$r['current']?:null,$r['stale']?null:($r['cost']?:null),$r['median'],$usable?($r['calc']['recommended']??null):null,cm_json($sources),time()]);
}
function cm_price_day_cycle():int {
    $day=cm_fin_date(date('Y-m-d'));
    q('DELETE FROM cm_price_day WHERE rowid IN (SELECT rowid FROM cm_price_day WHERE day<? LIMIT 600)',[$day-180*86400]);
    $todo=q_all('SELECT p.product,p.channel FROM cm_price p WHERE NOT EXISTS(
        SELECT 1 FROM cm_price_day d WHERE d.product=p.product AND d.channel=p.channel AND d.day=?
    ) ORDER BY p.channel,p.product LIMIT 120',[$day]);
    $group=[];$shops=cm_channels_list();
    foreach($todo as $r)$group[$r['channel']][]=$r['product'];
    foreach($group as $channel=>$ids){
        if(!isset($shops[$channel])){
            // Ignore disconnected accounts without starving active stores.
            foreach($ids as $id)q('INSERT OR IGNORE INTO cm_price_day(product,day,channel,sources,sampled) VALUES(?,?,?,?,?)',[$id,$day,$channel,'{}',time()]);
            continue;
        }
        $products=q_all('SELECT id,sku,name,price_from,wb_url,ozon_url,avito_url,published FROM products WHERE id IN ('.implode(',',array_map('intval',$ids)).')');
        $rows=cm_fin_catalog(array_column($products,null,'id'),$channel);
        cm_tx(function()use($channel,$rows){foreach($rows as $r)cm_price_day_write($r,$channel);});
    }
    return count($todo);
}
function cm_plan_trend(int $product,string $channel,int $days=30):array {
    cm_require(in_array($days,[7,30,90,180],true),'Укажите 7, 30, 90 или 180 дней.');
    $start=cm_fin_date(date('Y-m-d'))-($days-1)*86400;
    $rows=q_all('SELECT * FROM cm_price_day WHERE product=? AND channel=? AND day>=? ORDER BY day',[$product,$channel,$start]);
    $stats=[];
    foreach(['current','median','safe_price','cost'] as $key){
        $values=array_values(array_filter(array_column($rows,$key),fn($v)=>$v!==null&&$v>0));
        if(!$values)continue;
        $first=$values[0];$last=end($values);$n=count($values);
        sort($values,SORT_NUMERIC);
        $middle=intdiv($values[intdiv($n-1,2)]+$values[intdiv($n,2)]+1,2);
        $stats[$key]=compact('first','last','n','middle')+['change'=>$last-$first,'min'=>$values[0],'max'=>end($values)];
    }
    return compact('rows','stats','start','days');
}

/** Original daily observations only. Never interpolate a price across gaps in the feed. */
function cm_plan_graph(array $trend):void {
    $rows=$trend['rows'];
    $total=count($rows);if($total<2)return;
    $start=$rows[0]['day'];$end=$rows[$total-1]['day'];
    if($start>=$end)return;
    $names=['current'=>'Цена магазина','median'=>'Медиана площадок','cost'=>'Закупка'];
    $shown=array_intersect_key($trend['stats'],$names);
    if(!$shown)return;
    $min=min(array_column($shown,'min'));$max=max(array_column($shown,'max'));
    $span=max(1,$max-$min);
    $point=fn($date,$val)=>[round(12+776*($date-$start)/($end-$start),1),$max===$min?100:round(189-176*($val-$min)/$span,1)];
    echo '<figure class="cm-trend"><figcaption>Цены в рублях</figcaption><div class="cm-actions">';
    foreach($shown as $key=>$stat)echo '<span class="trend-'.$key.'">'.$names[$key].'</span>';
    echo '</div><div class="cm-row"><small>'.cm_rub($max).'</small><small>Верхняя отметка</small></div>';
    echo '<svg viewBox="0 0 800 202" role="img" aria-label="Динамика цен. Значения приведены в таблице по дням.">';
    foreach([13,57,101,145,189] as $y)echo '<path class="trend-grid" d="M 12 '.$y.' h 776"/>';
    foreach($shown as $key=>$stat){
        $last=null;
        echo '<g class="trend-'.$key.'">';
        foreach($rows as $row){
            if(!$row[$key]){$last=null;continue;}
            [$x,$y]=$point($row['day'],$row[$key]);
            if($last&&$last[0]+86400===$row['day'])echo '<path d="M '.$last[1].' '.$last[2].' L '.$x.' '.$y.'"/>';
            echo '<circle cx="'.$x.'" cy="'.$y.'" r="'.($total>60?2.7:4).'"><title>'.date('d.m.Y',$row['day']).' · '.$names[$key].' · '.cm_rub($row[$key]).'</title></circle>';
            $last=[$row['day'],$x,$y];
        }
        echo '</g>';
    }
    echo '</svg><div class="cm-row"><small>'.cm_rub($min).'</small><small>Нижняя отметка</small></div>';
    echo '<div class="cm-row"><span>'.date('d.m.Y',$start).'</span><span>'.date('d.m.Y',$end).'</span></div></figure>';
}
