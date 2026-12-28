<?php
if(!defined('AVTOM'))exit;

require_once __DIR__.'/settlement.php';
function cm_fin_date(string $s):int {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$s);
    cm_require($d&&$d->format('Y-m-d')===$s&&$s>='2000-01-01'&&$s<='2099-12-31','Укажите календарную дату.');
    return $d->getTimestamp();
}
function cm_fin_period(array $data):array {
    $from=cm_fin_date($data['from']??date('Y-m-01'));$to=cm_fin_date($data['to']??date('Y-m-d'))+86400;
    cm_require($to>$from&&$to-$from<=367*86400,'Выберите период до года. Проверьте даты.');
    $channel=($data['channel']??'')!==''?cm_fin_channel($data):'';
    return compact('from','to','channel');
}
function cm_fin_orders(array $period,?int $only=null,int $limit=0,?array $before=null,?array $onlyIds=null):array {
    ['from'=>$from,'to'=>$to,'channel'=>$channel]=$period;
    $where='o.created>=? AND o.created<?';$args=[$from,$to];
    if($channel!==''){
        [$market,$shop]=explode('.',$channel,2);
        $where.=' AND o.market=? AND o.shop=?';$args[]=$market;$args[]=(int)$shop;
    }
    if($onlyIds!==null){
        if(!$onlyIds)return [];
        cm_require(count($onlyIds)<=250,'Сократите число заказов на странице.');
        $where.=' AND o.id IN ('.implode(',',array_map('intval',$onlyIds)).')';
    }
    if($before){
        $where.=' AND (o.created,o.id)<(?,?)';$args[]=$before[0];$args[]=$before[1];
    }
    $suffix=$limit>0?' LIMIT '.(int)$limit:'';
    if($only){$where='o.id=?';$args=[$only];}
    $rows=q_all("SELECT o.id,o.remote,o.total,o.subtotal,o.freight,o.discount,o.bonus,o.market,o.shop,o.created,o.state,o.payment,
        a.amounts,a.actor,a.reference,a.revision,a.created verified_at,
        (SELECT coalesce(sum(r.amount),0) FROM cm_return r WHERE r.sale=o.id AND r.state IN ('received','closed')) returned,
        (SELECT count(*) FROM cm_return r WHERE r.sale=o.id AND r.state IN ('received','closed') AND r.inspected IS NULL) waiting,
        (SELECT coalesce(sum(r.inspected),0) FROM cm_return r WHERE r.sale=o.id AND r.state IN ('received','closed')) last_return
        FROM cm_order o LEFT JOIN cm_settlement a ON a.sale=o.id WHERE $where ORDER BY o.created DESC,o.id DESC$suffix",$args);
    if(!$rows)return [];
    if($limit>0){
        $where='o.id IN ('.implode(',',array_map('intval',array_column($rows,'id'))).')';
        $args=[];
    }
    $lines=[];
    foreach(q("SELECT l.id,l.sale,l.product,l.sku,l.qty,l.price,s.fees,s.purchase,s.captured,s.oldest,
        (SELECT coalesce(sum(r.qty),0) FROM cm_return r WHERE r.line=l.id AND r.state IN ('received','closed')) returned_qty,
        (SELECT coalesce(sum(r.amount),0) FROM cm_return r WHERE r.line=l.id AND r.state IN ('received','closed')) refund,
        (SELECT coalesce(sum(r.restock),0) FROM cm_return r WHERE r.line=l.id AND r.state IN ('received','closed')) restock
        FROM cm_order o JOIN cm_line l ON l.sale=o.id LEFT JOIN cm_snapshot s ON s.line=l.id WHERE $where ORDER BY l.id",$args) as $line)$lines[$line['sale']][]=$line;
    $ttl=(int)cm_cfg('offer_ttl',86400);
    foreach($rows as &$r){
        $r['channel']=$r['market'].'.'.$r['shop'];
        $r['lines']=$lines[$r['id']]??[];
        $r['revenue']=$r['total']-$r['returned'];
        $r['profit']=$r['margin']=null;
        $r['expected']=null;
        $est=array_fill_keys(array_keys(CM_REAL),0);
        $r['issue']='';
        try{
            cm_require($r['lines']&&$r['subtotal']>=0,'Нет состава заказа.');
            $base=max(0,$r['total']-$r['freight']);
            $lineBases=cm_fin_goods($r,array_map(static fn($line)=>$line['qty']*$line['price'],$r['lines']),$base);
            $planned=[];$targets=[];
            foreach($r['lines'] as $i=>$l){
                $fees=json_decode($l['fees']??'[]',true)?:[];
                $cost=$l['purchase']??cm_cents(($fees['cost']??'')===''?0:$fees['cost']);
                cm_require($cost&&$fees,'Нужна сверка себестоимости и тарифа на дату продажи.');
                cm_require(empty($fees['tariff_at'])||$fees['tariff_at']>=$l['captured']-172800,'На дату продажи тариф площадки устарел.');
                cm_require($l['oldest']===null||$l['oldest']>=$l['captured']-$ttl,'Закупка на дату продажи устарела. Сверьте затраты.');
                $before=$est;
                $qty=$l['qty'];$est['purchase']+=$cost*($qty-$l['restock']);
                $lineBase=$lineBases[$i];
                $rates=cm_fin_rate($fees);
                // Split the combined, rounded fee without charging a rounding cent on every component.
                $used=$bp=0;
                foreach(CM_RATE_FIELDS as $k=>$_){
                    $bp+=cm_cents($fees[$k]??0);$part=cm_charge($lineBase,$bp);
                    $est[$k]+=$part-$used;$used=$part;
                }
                foreach(cm_tariff_buckets($fees,$qty,$lineBase) as $k=>$charge)$est[$k]+=$charge;
                $est['other']+=$qty*($rates['fixed']-$rates['reserve']-cm_cents($fees['logistics']??0));
                foreach($est as $key=>$value)$planned[$i][$key]=$value-$before[$key];
                if(array_key_exists('target',$fees))$targets[$i]=$rates['target'];
            }
            $r['expected']=$est;$r['planned_rows']=$planned;$r['targets']=$targets;
        }catch(DomainException $e){$r['issue']=$e->getMessage();}
        $actual=json_decode($r['amounts']??'[]',true);
        $checked=$actual&&($actual['returns']??0)===$r['last_return'];
        $r['actual']=$checked?array_intersect_key($actual,CM_REAL):null;
        if($actual&&!$checked)$r['issue']='После сверки приняли возврат. Обновите сумму закупки и удержаний.';
        if($r['waiting']){
            $r['issue']='Уточните сумму и результат приёмки возврата в разделе «Возвраты».';
            $r['expected']=$r['actual']=null;$checked=false;
        }
        $r['basis']=$r['state']!=='done'?'open':($checked?'actual':($r['expected']&&!$r['last_return']&&!$actual?'estimate':'incomplete'));
        if($r['state']==='done'&&in_array($r['basis'],['actual','estimate'],true)){
            $r['profit']=$r['revenue']-array_sum($r['actual']??$r['expected']);
            $r['margin']=$r['revenue']>0?round(100*$r['profit']/$r['revenue'],2):null;
        }
        $r['version']=hash('sha256',cm_json([$r['id'],$r['total'],$r['state'],$r['revision'],$r['last_return'],$r['returned'],$r['waiting']]));
    }
    return $rows;
}
function cm_fin_sale(int $sale):array {
    $o=cm_fin_orders(['from'=>0,'to'=>0,'channel'=>''],$sale)[0]??null;
    cm_require($o&&$o['state']==='done','Для сверки выберите полученный заказ.');
    return $o;
}
function cm_fin_summary(array $rows,int $overhead):array {
    $n=$revenue=$returns=$estimate=$incomplete=$actual=$cleared=$contribution=0;
    $days=$byChannel=[];
    foreach($rows as $o){
        if($o['state']!=='done')continue;
        $day=date('Y-m-d',$o['created']);$channel=$o['channel'];
        $n++;$revenue+=$o['revenue'];$returns+=$o['returned'];
        $days[$day]=($days[$day]??0)+$o['revenue'];
        $byChannel[$channel]??=['count'=>0,'revenue'=>0,'profit'=>0,'unknown'=>0,'checked'=>0];
        $byChannel[$channel]['count']++;$byChannel[$channel]['revenue']+=$o['revenue'];
        if($o['basis']==='actual'){$actual++;$cleared+=$o['profit'];$byChannel[$channel]['checked']++;}
        elseif($o['basis']==='estimate')$estimate++;
        else {$incomplete++;$byChannel[$channel]['unknown']++;continue;}
        $contribution+=$o['profit'];
        $byChannel[$channel]['profit']+=$o['profit'];
    }
    $net=$incomplete?null:($contribution-$overhead);
    $margin=$net!==null&&$revenue>0?round(100*$net/$revenue,2):null;
    return compact('n','revenue','returns','estimate','incomplete','actual','cleared','overhead','contribution','net','margin','days','byChannel');
}
function cm_fin_expenses(array $period):array {
    $args=[$period['from'],$period['to']];$w='';
    if($period['channel']!==''){$w=' AND channel=?';$args[]=$period['channel'];}
    return q_all('SELECT * FROM cm_expense WHERE booked>=? AND booked<? AND voided IS NULL'.$w.' ORDER BY booked DESC,id DESC',$args);
}
function cm_fin_expense(array $v,string $actor):void {
    $category=$v['category']??'';$channel=$v['channel']??'';
    cm_require(isset(CM_BILLS[$category])&&($channel===''||isset(cm_channels_list()[$channel])),'Выберите статью расходов и магазин.');
    $amount=cm_cents($v['amount']);$booked=cm_fin_date($v['booked']);
    $nonce=cm_text($v['nonce'],32);$note=cm_text($v['note'],250);
    cm_require($amount>0&&preg_match('/^[a-f0-9]{32}$/D',$nonce),'Введите сумму больше нуля.');
    q('INSERT INTO cm_expense(category,amount,channel,note,booked,actor,created,nonce) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(nonce) DO NOTHING',
        [$category,$amount,$channel,$note,$booked,$actor,time(),$nonce]);
}
function cm_fin_settle(array $v,string $actor):void {
    cm_tx(function()use($v,$actor){
        $sale=cm_int($v['id'],1,2147483647);$o=cm_fin_sale($sale);
        cm_require(hash_equals($o['version'],(string)($v['version']??'')),'Заказ изменился. Проверьте возвраты и расходы повторно.');
        cm_require(!$o['waiting'],'Сначала проверьте принятый возврат и его сумму.');
        cm_charge_checked($v,$sale);
        if(empty($v['charge_id']))q('DELETE FROM cm_charge_match WHERE sale=?',[$sale]);
        $data=[];
        foreach(CM_REAL as $k=>$label)$data[$k]=cm_cents($v[$k]??'');
        $data['returns']=$o['last_return'];
        $ref=cm_text($v['reference']??'',120);
        cm_require(!empty($v['checked']),'Подтвердите суммы по документам.');
        q('INSERT INTO cm_settlement(sale,revision,amounts,reference,actor,created) VALUES(?,1,?,?,?,?)
          ON CONFLICT(sale) DO UPDATE SET revision=revision+1,amounts=excluded.amounts,reference=excluded.reference,actor=excluded.actor,created=excluded.created',
            [$sale,cm_json($data),$ref,$actor,time()]);
        q_ins('cm_fin_history',compact('sale','actor')+['created'=>time(),'details'=>cm_json(['reference'=>$ref,'amounts'=>$data,'report'=>(int)($v['charge_id']??0)])]);
    });
}
function cm_fin_csv_cell($v):string {
    $s=(string)$v;
    return !is_numeric($s)&&preg_match('/^[\x00-\x20]*[=+\-@]/u',$s)?"'".$s:$s;
}
function cm_fin_export(string $tab,array $q):never {
    cm_require(in_array($tab,['finance','cost'],true),'Откройте отчёт заново.');
    if($tab==='finance'){
        $period=cm_fin_period($q);
        if($q['fin_export']==='mix')$lines=cm_mix_csv($period,cm_mix_filter($q));
        elseif($q['fin_export']==='compare')$lines=cm_perf_csv($period);
        else{
        $rows=cm_fin_orders($period);
        if($q['fin_export']==='template')$lines=cm_doc_template($rows);
        elseif($q['fin_export']==='abc'){
            $lines=[['Группа','Артикул','Выручка','Доля %','Прибыль до общих затрат','Основание']];
            foreach(cm_fin_assortment($rows) as $r)$lines[]=[$r['class'],$r['sku'],cm_decimal($r['rev']),$r['share'],$r['unknown']?'':cm_decimal($r['profit']),$r['unknown']?'Нужна сверка':($r['est']?'Оценка':'По документам')];
        }else{
            $lines=[['Заказ','Номер на площадке','Создан','Канал','Статус','Итого','Возвраты','Выручка','Прибыль до общих затрат','Основание']];
            foreach($rows as $r)$lines[]=[$r['id'],$r['remote'],date('d.m.Y',$r['created']),$r['channel'],CM_STATE[$r['state']],cm_decimal($r['total']),cm_decimal($r['returned']),$r['state']==='done'?cm_decimal($r['revenue']):'',$r['profit']!==null?cm_decimal($r['profit']):'',cm_fin_basis($r)];
            $lines[]=[];$lines[]=['Дата','Статья','Канал','Сумма','Комментарий'];
            foreach(cm_fin_expenses($period) as $e)$lines[]=[date('d.m.Y',$e['booked']),CM_BILLS[$e['category']],$e['channel'],cm_decimal($e['amount']),$e['note']];
        }
        }
    }else{
        $lines=[['Артикул','Товар','Закупка','Цена','Медиана','Минимум','Рекомендация','Прибыль','Маржа %','Статус']];
        foreach(cm_fin_filtered($q) as $r){
            $a=$r['calc'];
            $basis=cm_tariff_basis($r['fees']);
            $lines[]=[$r['sku'],$r['title'],$r['cost']?cm_decimal($r['cost']):'',$r['current']?cm_decimal($r['current']):'',$r['median']?cm_decimal($r['median']):'',$a&&(!$basis||$basis===$a['minPrice'])?cm_decimal($a['minPrice']):'',$a&&(!$basis||$basis===$a['recommended'])?cm_decimal($a['recommended']):'',$a&&$r['current']?cm_decimal($a['profit']):'',$a&&$r['current']?$a['margin']:'',CM_FIN_STATUSES[$r['status']]];
        }
    }
    private_headers();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="avtom-'.$tab.'.csv"');
    $stream=fopen('php://output','w');fwrite($stream,"\xEF\xBB\xBF");
    foreach($lines as $line)fputcsv($stream,array_map('cm_fin_csv_cell',$line),';','"','');
    fclose($stream);exit;
}
function cm_fin_basis(array $r):string {
    return ['actual'=>'По документам','estimate'=>'По расчёту','incomplete'=>'Нужны расходы','open'=>'Вне расчёта'][$r['basis']];
}
