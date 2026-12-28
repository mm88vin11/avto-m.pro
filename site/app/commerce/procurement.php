<?php
if(!defined('AVTOM'))exit;

const CM_PROC_STRATEGY=['cost'=>'Дешевле к сроку','speed'=>'Быстрее'];
function cm_procurement_url(array $args=[]):string {
    return cm_wh_url('purchase',['procurement'=>1]+$args);
}
function cm_procurement_round(int $qty,int $step):int {
    return intdiv($qty+$step-1,$step)*$step;
}
function cm_procurement_offer(int $offer):array {
    $r=q_one('SELECT o.id,o.sku,o.brand,o.supplier,o.cost,o.days,o.qty,o.updated,o.title,s.name,s.delay,s.tiers,
        coalesce(t.minimum,1) minimum,coalesce(t.step,1) step,coalesce(t.revision,0) revision
        FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier LEFT JOIN cm_procurement_term t ON t.offer=o.id WHERE o.id=?',[$offer]);
    cm_require($r,'Предложение поставщика не найдено.');
    return $r;
}
function cm_procurement_terms(array $v,string $actor):array {
    cm_require(is_owner()&&($v['confirm']??'')==='1','Подтвердите условия закупки от имени владельца.');
    $offer=cm_int($v['offer']??'',1,2147483647);
    $minimum=cm_int($v['minimum']??'',1);$step=cm_int($v['step']??'',1);
    cm_require(cm_procurement_round($minimum,$step)<=1000000,'Первая допустимая партия превышает 1 000 000 штук.');
    return cm_tx(function()use($v,$actor,$offer,$minimum,$step){
        $row=cm_procurement_offer($offer);
        cm_require(($v['stamp']??null)===hash('sha256',cm_json($row)),'Условия или прайс изменились. Сверьте предложение повторно.');
        cm_require($row['minimum']!==$minimum||$row['step']!==$step,'Уже применяются эти условия.');
        q('INSERT INTO cm_procurement_term(offer,minimum,step,actor,updated) VALUES(?,?,?,?,?)
            ON CONFLICT(offer) DO UPDATE SET minimum=excluded.minimum,step=excluded.step,actor=excluded.actor,
            updated=excluded.updated,revision=revision+1',[$offer,$minimum,$step,$actor,time()]);
        cm_log("Минимум $minimum шт. · кратность $step шт.",$row['name'].' · '.$row['brand'].' · '.$row['sku'],$actor);
        return ['text'=>'Условия сохранены для одного предложения. Пересчитайте закупку.',
            'redirect'=>cm_procurement_url(['offer'=>$offer])];
    });
}

// Minimum money for the complete line, accounting for the entire last pack.
// For counts below the target, each residue modulo the pack step has a sliding
// minimum of (previous cost - count * unit price). This bounds work by O(n*target).
function cm_procurement_pick(int $need,array $offers):array {
    if(!$need)return [];
    $capacity=array_sum(array_column($offers,'capacity'));
    if($capacity<=$need)return array_column($offers,'capacity','id');
    if(count($offers)===1){
        $o=reset($offers);
        return [$o['id']=>cm_procurement_round(max($need,$o['minimum']),$o['step'])];
    }
    cm_require($need<=5000,'Для сравнения нескольких поставщиков укажите до 5 000 недостающих деталей одного артикула или выберите одного поставщика.');
    $dp=[0=>[0,[]]];
    $best=null;$picks=[];
    foreach($offers as $o){
        $id=$o['id'];$step=$o['step'];$price=$o['cost'];$cap=$o['capacity'];
        $min=cm_procurement_round($o['minimum'],$step);
        // Above the target every extra unit has a positive cost. Test only the first feasible finish.
        foreach($dp as $n=>[$cost,$lines]){
            $qty=cm_procurement_round(max($min,$need-$n),$step);
            if($qty>$cap)continue;
            $score=[$cost+$qty*$price,$qty+$n-$need,count($lines)];
            if($best===null||$score<$best){$best=$score;$picks=$lines+[$id=>$qty];}
        }
        $next=$dp;
        for($r=0;$r<$step&&$r+$min<$need;$r++){
            $window=[];$first=0;$last=0;
            for($count=$r+$min;$count<$need;$count+=$step){
                $pos=$count-$min;
                if(isset($dp[$pos])){
                    $score=$dp[$pos][0]-$pos*$price;
                    while($first<$last&&$window[$last-1][1]>=$score)--$last;
                    $window[$last++]=[$pos,$score];
                }
                while($first<$last&&$window[$first][0]<$count-$cap)++$first;
                if($first===$last)continue;
                [$from,$base]=$window[$first];
                $cost=$base+$count*$price;
                if(!isset($next[$count])||$cost<$next[$count][0])
                    $next[$count]=[$cost,$dp[$from][1]+[$id=>$count-$from]];
            }
        }
        $dp=$next;
    }
    cm_require($best!==null,'Проверьте ограничения партий. Полный расчёт невозможен.');
    return $picks;
}
function cm_procurement_input(array $v):array {
    $strategy=cm_text($v['strategy']??'cost',12);
    cm_require(isset(CM_PROC_STRATEGY[$strategy]),'Выберите способ сравнения.');
    $vendor=cm_int($v['vendor']??0,0,2147483647);
    if($vendor)cm_require(q_val('SELECT id FROM cm_supplier WHERE id=?',[$vendor]),'Выберите существующего поставщика.');
    $deadline=cm_text($v['deadline']??'',10);
    cm_require(preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$deadline,$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1])&&
        $deadline>=date('Y-m-d')&&$deadline<=date('Y-m-d',strtotime('+730 days')),'Укажите дату от сегодня до двух лет вперёд.');
    $budget=($v['budget']??'')===''?null:cm_cents($v['budget'],99999999999);
    cm_require($budget===null||$budget>0,'Бюджет должен быть положительным.');
    $targets=$omit=[];
    cm_require(is_array($v['targets']??null)&&count($v['targets'])<=10,'Укажите до 10 товаров. Остальные можно проверить следующим расчётом.');
    foreach($v['targets'] as $r){
        cm_require(is_array($r),'Проверьте строки товаров.');
        $sku=cm_text($r['sku']??'',120,true);
        if($sku===''&&($r['qty']??'')==='')continue;
        $product=cm_product($sku);$qty=cm_int($r['qty']??'',1,10000);
        cm_require(!isset($targets[$product]),'Артикул повторяется. Укажите общее количество одной строкой.');
        $targets[$product]=compact('sku','qty');
    }
    cm_require($targets,'Добавьте артикул и количество для продажи.');
    cm_require(is_array($v['omit']??[])&&count($v['omit']??[])<=200,'Исключайте предложения только из текущего расчёта.');
    foreach($v['omit']??[] as $offer)$omit[cm_int($offer,1,2147483647)]=true;
    ksort($targets);ksort($omit);
    return compact('strategy','vendor','deadline','budget','targets','omit');
}

function cm_procurement_plan(array $input):array {
    cm_wh_register();
    ['targets'=>$targets,'deadline'=>$deadline,'strategy'=>$strategy,'vendor'=>$vendor,'budget'=>$budget,'omit'=>$omit]=$input;
    $routes=cm_vendor_routes();
    $today=date('Y-m-d',$routes['base']);$cutoff=cm_wh_cutoff();
    cm_require($today<=$deadline,'Срок уже прошёл. Выберите новую дату.');
    $required=[];$goods=[];$materials=[];
    foreach($targets as $product=>$target){
        $card=cm_package_card($product);
        cm_require($card['sku']===$target['sku'],'Проверьте точный артикул '.$target['sku'].' в каталоге.');
        $parts=cm_package_parts($product)?:[['component'=>$product,'units'=>1,'sku'=>$card['sku']]];
        $goods[]=$card+['target'=>$target['qty'],'parts'=>$parts];
        foreach($parts as $p){
            $id=$p['component'];$required[$id]=($required[$id]??0)+$p['units']*$target['qty'];
        }
    }
    cm_require(count($required)<=40,'После объединения осталось больше 40 разных деталей. Уберите часть комплектов и повторите расчёт.');
    ksort($required);
    $pending=[];$reserved=[];
    // One line of a previous purchase only counts once, even when several kits use the same offer.
    foreach(q("SELECT l.id,l.purchase,l.product,l.sku,l.brand,l.offer,l.qty-l.received remaining,
        h.name,h.state,h.ordered,h.revision,(SELECT max(days) FROM cm_purchase_line WHERE purchase=h.id) transit
        FROM cm_purchase_line l JOIN cm_purchase h ON h.id=l.purchase
        WHERE h.state IN ('draft','ordered') AND l.received<l.qty ORDER BY h.ordered+transit*86400,l.id") as $line){
        $reserved[$line['offer']]=($reserved[$line['offer']]??0)+$line['remaining'];
        if(isset($required[$line['product']]))$pending[$line['product']][]=$line;
    }
    $fastest=$today;$issues=[];$risky=false;$count=0;$steps=0;$eligible=[];
    foreach($required as $id=>$target){
        $card=cm_package_card($id);
        cm_require(!$card['package_version'],'Проверьте состав. Вложенные комплекты не поддерживаются.');
        $sku=cm_code($card['sku']);$brand=cm_code($card['brand']??'');
        cm_require(q_val('SELECT count(*) FROM products p JOIN brands b ON b.id=p.brand_id WHERE wh_upper(p.sku)=? AND wh_upper(b.name)=?',[$sku,$brand])===1,
            'Неоднозначная пара артикула и бренда для '.$sku.'. Сверьте каталог.');
        $need=max(0,$target+$card['buffer']-$card['qty']);
        $incoming=[];$late=0;$draft=0;$used=0;
        foreach($pending[$id]??[] as $line){
            $eta=$line['state']==='ordered'&&$line['ordered']?date('Y-m-d',$line['ordered']+$line['transit']*86400):null;
            $units=$line['remaining'];$credit=0;
            if($line['sku']!==$sku||$line['brand']!==$brand){
                $issues[]=$sku.' · изменилась пара артикул и бренд в закупке №'.$line['purchase'].'. Сверьте поставку.';
            }elseif($line['state']==='draft')$draft+=$units;
            elseif(!$eta||$eta<$today||$eta>$deadline)$late+=$units;
            elseif($need){
                $credit=min($units,$need);$used+=$credit;$need-=$credit;
                $fastest=max($eta,$fastest);
            }
            $incoming[]=$line+compact('eta','credit');
        }
        if($draft&&$need)$issues[]=$sku.' · уже есть черновик. Проверьте, передайте или закройте его перед новой закупкой.';
        if($late&&$need)$risky=true;
        $offers=[];$canBuy=0;
        if($need){
            $query='SELECT o.id,o.cost,o.supplier,o.qty,o.title,o.updated,o.days,s.name,s.delay,s.tiers,
                coalesce(t.minimum,1) minimum,coalesce(t.step,1) step,coalesce(t.revision,0) revision
                FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier LEFT JOIN cm_procurement_term t ON t.offer=o.id
                WHERE o.sku=? AND o.brand=? '.($vendor?'AND o.supplier=? ':'').'ORDER BY o.days+s.delay,o.cost,o.id LIMIT 201';
            $candidates=q_all($query,$vendor?[$sku,$brand,$vendor]:[$sku,$brand]);
            foreach(cm_vendor_rank($candidates,$routes,true) as $r){
                cm_require(++$count<=200,'Больше 200 предложений. Выберите одного поставщика или сократите список товаров.');
                $offer=$r['id'];$step=$r['step'];$busy=$reserved[$offer]??0;
                $free=max(0,$r['qty']-$busy);$capacity=intdiv($free,$step)*$step;
                $eta=$r['arrival'];
                $r['transit']=$r['eta'];
                unset($r['eta']);
                $retail=cm_retail($r['cost'],json_decode($r['tiers'],true,32,JSON_THROW_ON_ERROR));
                $why=match(true){
                    isset($omit[$offer])=>'Исключено',
                    $r['updated']<$cutoff=>'Цена устарела',
                    !$free=>'Нет свободного остатка',
                    $capacity<$r['minimum']=>'Не набирается партия',
                    $eta>$deadline=>'Позже срока',
                    default=>''
                };
                $offers[$offer]=$r+compact('busy','free','capacity','eta','retail','why');
                if($why!=='')continue;
                if($canBuy<$need)$fastest=max($fastest,$eta);
                $canBuy+=$capacity;
                $eligible[$id][$offer]=$offers[$offer];
            }
        }
        $short=max(0,$need-$canBuy);
        if($short)$issues[]="$sku · не хватает $short шт. к выбранной дате. Проверьте предложения или перенесите срок.";
        $num=count($eligible[$id]??[]);
        if($num>1&&$canBuy>$need)$steps+=$num*$need;
        cm_require($steps<=150000,'Слишком много вариантов партий. Выберите одного поставщика, исключите лишние предложения или уменьшите количество.');
        $materials[$id]=compact('card','target','need','draft','late','used','incoming','offers','short','sku','brand');
    }
    $orders=[];$extra=0;
    $comparison=['cost'=>['sum'=>0,'date'=>$today],'speed'=>['sum'=>0,'date'=>$today]];
    // The fastest feasible date is the maximum of the component-ready dates.
    // Re-optimise money for that common date, not for each component's earliest date.
    foreach($materials as $id=>$m){
        $options=$eligible[$id]??[];
        $early=array_filter($options,fn($r)=>$r['eta']<=$fastest);
        $choices=['cost'=>cm_procurement_pick($m['need'],$options)];
        $choices['speed']=count($early)===count($options)?$choices['cost']:cm_procurement_pick($m['need'],$early);
        foreach($choices as $mode=>$quantities){
            foreach($m['incoming'] as $row)if($row['credit'])$comparison[$mode]['date']=max($comparison[$mode]['date'],$row['eta']);
            foreach($quantities as $key=>$count){
                $comparison[$mode]['sum']+=$options[$key]['cost']*$count;
                $comparison[$mode]['date']=max($comparison[$mode]['date'],$options[$key]['eta']);
            }
        }
        $chosen=$choices[$strategy];
        if($chosen&&$m['card']['qty']+array_sum(array_column($m['incoming'],'remaining'))+array_sum($chosen)>1000000)
            $issues[]=$m['sku'].' · с поставками остаток превысит 1 000 000 шт. Уменьшите объём или проверьте размер партии.';
        $surplus=max(0,array_sum($chosen)-$m['need']);
        $extra+=$surplus;$materials[$id]+=compact('chosen','surplus');
        foreach($chosen as $offer=>$qty){
            $r=$options[$offer];$supplier=$r['supplier'];$value=$qty*$r['cost'];
            $orders[$supplier]??=['name'=>$r['name'],'total'=>0,'eta'=>$today,'lines'=>[]];
            $orders[$supplier]['total']+=$value;
            $orders[$supplier]['eta']=max($orders[$supplier]['eta'],$r['eta']);
            $orders[$supplier]['lines'][]=['product'=>$id,'offer'=>$offer,'qty'=>$qty,'sku'=>$m['sku'],'brand'=>$m['brand'],
                'title'=>$r['title'],'cost'=>$r['cost'],'days'=>$r['transit'],'supplier_slot'=>$r['supplier_slot']];
        }
    }
    ['sum'=>$total,'date'=>$arrival]=$comparison[$strategy];
    if($budget!==null&&$total>$budget)$issues[]='Превышение бюджета на '.cm_rub($total-$budget).'. Измените отбор или лимит.';
    $ready=!$issues&&$orders;
    return compact('input','today','goods','materials','orders','total','extra','arrival','comparison','issues','risky','ready');
}

// Existing receipts still use cm_wh_purchase_action. This feature only prepares local drafts.
function cm_procurement_action(array $v,string $actor):array {
    cm_require(is_owner(),'Планировать закупки может только владелец.');
    $task=$v['task']??'';
    $saved=$_SESSION['cm_procurement']??[];
    unset($_SESSION['cm_procurement']);
    if($task==='procurement_terms')return cm_procurement_terms($v,$actor);
    if($task==='procurement_preview'){
        $input=cm_procurement_input($v);
        $plan=cm_tx(fn()=>cm_procurement_plan($input));
        $token=cm_id();
        if($plan['ready']){
            $digest=hash('sha256',cm_json($plan));
            $_SESSION['cm_procurement']=compact('actor','input','token','digest')+['until'=>time()+600];
        }
        return ['procurement'=>$plan,'token'=>$token];
    }
    cm_require($task==='procurement_apply'&&$saved&&$saved['until']>time()&&$saved['actor']===$actor&&
        is_string($v['token']??null)&&hash_equals($saved['token'],$v['token']),'Сверьте расчёт заново. Подтверждение одноразовое и действует 10 минут.');
    cm_require(($v['confirm']??'')==='1','Проверьте суммы и подтвердите создание черновиков.');
    return cm_tx(function()use($saved,$v,$actor){
        $plan=cm_procurement_plan($saved['input']);
        cm_require($plan['ready']&&hash_equals($saved['digest'],hash('sha256',cm_json($plan))),
            'Состав, сроки, остатки, цены или условия закупки изменились. Повторите расчёт.');
        cm_require(!$plan['extra']||($v['extra']??'')==='1','Подтвердите закупку сверх потребности для соблюдения партий.');
        cm_require(!$plan['risky']||($v['replace']??'')==='1','Сверьте опаздывающие поставки и подтвердите дополнительную закупку.');
        $token=$saved['token'];$now=time();
        cm_require(!q_val('SELECT 1 FROM cm_procurement_run WHERE token=?',[$token]),'Черновики по этому расчёту уже созданы.');
        $detail=cm_json(['goods'=>$plan['goods'],'materials'=>$plan['materials'],'input'=>$plan['input'],'extra'=>$plan['extra'],'risky'=>$plan['risky']]);
        $run=q_ins('cm_procurement_run',compact('actor','token','detail')+['created'=>$now,'deadline'=>$saved['input']['deadline'],
            'arrival'=>$plan['arrival'],'strategy'=>$saved['input']['strategy'],'total'=>$plan['total']]);
        foreach($plan['orders'] as $supplier=>$order){
            $purchase=q_ins('cm_purchase',compact('actor','supplier')+['name'=>$order['name'],'state'=>'draft','created'=>$now,'updated'=>$now]);
            foreach($order['lines'] as $line)q_ins('cm_purchase_line',compact('purchase')+$line);
            q_ins('cm_procurement_order',compact('purchase','run'));
        }
        $count=count($plan['orders']);
        cm_log("Созданы черновики по расчёту №$run","Поставщиков $count · ".cm_rub($plan['total']),$actor);
        return ['text'=>"Создано черновиков — $count. Отправки поставщикам не было.",'redirect'=>cm_procurement_url(compact('run'))];
    });
}
function cm_procurement_rule(int $offer):?array {
    return q_one('SELECT * FROM cm_procurement_term WHERE offer=? AND (minimum>1 OR step>1)',[$offer]);
}
function cm_procurement_changed(int $purchase):bool {
    $run=q_one('SELECT r.deadline,r.arrival FROM cm_procurement_order o JOIN cm_procurement_run r ON r.id=o.run WHERE o.purchase=?',[$purchase]);
    if(q_val('SELECT 1 FROM cm_purchase_line l JOIN cm_procurement_term t ON t.offer=l.offer
        WHERE l.purchase=? AND (l.qty<t.minimum OR l.qty%t.step<>0) LIMIT 1',[$purchase]))return true;
    if(!$run)return false;
    $maxDays=(int)q_val('SELECT max(days) FROM cm_purchase_line WHERE purchase=?',[$purchase]);
    if(date('Y-m-d',strtotime("+$maxDays days"))>$run['arrival'])return true;
    return (bool)q_val("SELECT 1 FROM cm_purchase_line l JOIN cm_offer o ON o.id=l.offer WHERE l.purchase=? AND o.qty<(
        SELECT coalesce(sum(w.qty-w.received),0) FROM cm_purchase_line w JOIN cm_purchase p ON p.id=w.purchase
        WHERE w.offer=l.offer AND p.state IN ('draft','ordered')) LIMIT 1",[$purchase]);
}
