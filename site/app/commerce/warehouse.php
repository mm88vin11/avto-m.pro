<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/stock_batch.php';

const CM_WH_STATES=['draft'=>'Черновик','ordered'=>'В пути','received'=>'Принят','cancelled'=>'Закрыт без допоставки'];
const CM_WH_STOCK=[''=>'Все остатки','empty'=>'Нет в продаже','debt'=>'Дефицит','low'=>'В пределах запаса','available'=>'В наличии','missing'=>'Без учёта','tracked'=>'На учёте'];
const CM_WH_OFFER=[''=>'Все цены','fresh'=>'Актуальные в наличии','stale'=>'Устаревшие','zero'=>'Нет у поставщика','unmatched'=>'Без точной пары'];
const CM_WH_LIMIT=10000;

function cm_wh_channels():array {
    $shops=shop_list('mp');$ads=shop_list('avito');$out=[];
    foreach(CM_MARKETS as $market=>$name)if($market!=='site'){
        foreach(($market==='avito'?$ads:$shops) as $shop=>$label)$out["$market.$shop"]=$name.' · '.$label;
    }
    return $out;
}

function cm_wh_filters(string $tab,array $v):array {
    $f=['q'=>cm_text($v['q']??'',120,true)];
    if($tab==='stock'){
        $f['category']=cm_int($v['category']??0,0,2147483647);
        $f['brand_id']=cm_int($v['brand_id']??0,0,2147483647);
        $f['channel']=cm_text($v['channel']??'',60,true);
        cm_require(isset(([''=>1,'none'=>1,'active'=>1]+cm_wh_channels())[$f['channel']]),'Выберите существующий канал.');
    }else{
        $f['supplier']=cm_int($v['supplier']??0,0,2147483647);
        if($tab==='suppliers'){
            $f['sku']=cm_text($v['sku']??'',100,true);
            $f['brand']=cm_text($v['brand']??'',100,true);
        }
    }
    $states=match($tab){'stock'=>CM_WH_STOCK,'suppliers'=>CM_WH_OFFER,'purchase'=>[''=>'']+CM_WH_STATES};
    $f['status']=cm_text($v['status']??'',32,true);
    cm_require(isset($states[$f['status']]),'Проверьте фильтр статуса.');
    return $f;
}

// SQLite NOCASE only covers ASCII. Preserve punctuation, slashes and leading zeroes.
function cm_wh_register():void {
    static $registered=false;
    if(!$registered){
        db()->sqliteCreateFunction('wh_upper',static fn($s)=>mb_strtoupper(trim((string)$s)),1);
        $registered=true;
    }
}
function cm_wh_sql(string $tab,array $f):array {
    cm_wh_register();
    $args=[];$where=['1=1'];
    if($tab==='stock'){
        $select="SELECT p.id,p.name,p.sku,p.published,b.name brand,s.qty,s.buffer,s.price,s.revision,s.updated,s.package_version
            FROM products p LEFT JOIN brands b ON p.brand_id=b.id LEFT JOIN cm_sale_stock s ON s.product=p.id";
        $search="p.sku||' '||p.name||' '||coalesce(b.name,'')";
        $order='s.updated DESC,p.sku,p.id';
        $where[]=match($f['status']){
            'missing'=>'s.product IS NULL','tracked'=>'s.product IS NOT NULL','debt'=>'s.qty<0',
            'low'=>'s.qty>=0 AND s.qty<=s.buffer','empty'=>'s.qty<=s.buffer','available'=>'s.qty>s.buffer',default=>'1=1'
        };
        foreach(['category'=>'category_id','brand_id'=>'brand_id'] as $key=>$col)if($f[$key]){
            $where[]="p.$col=?";$args[]=$f[$key];
        }
        if($channel=$f['channel']){
            $cond='l.enabled=1';
            if(!in_array($channel,['none','active'],true)){
                [$market,$shop]=explode('.',$channel);
                $cond='l.market=? AND l.shop=?';array_push($args,$market,$shop);
            }
            $where[]=($channel==='none'?'NOT ':'')."EXISTS(SELECT 1 FROM cm_link l WHERE l.product=p.id AND $cond)";
        }
    }elseif($tab==='suppliers'){
        // Explicit TEXT affinity lets SQLite index both matched codes for large price lists.
        $select="SELECT o.id,o.supplier,o.sku,o.brand,o.title,o.qty,o.cost,o.days,o.updated,
                s.name,s.tiers,s.delay,m.product,p.sku product_sku,t.qty stock,t.buffer,t.revision
            FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier
            LEFT JOIN (SELECT CAST(wh_upper(p.sku) AS TEXT) code,CAST(wh_upper(b.name) AS TEXT) maker,min(p.id) product
                       FROM products p JOIN brands b ON b.id=p.brand_id GROUP BY 1,2 HAVING count(*)=1) m
            ON m.code=o.sku AND m.maker=o.brand
            LEFT JOIN products p ON p.id=m.product LEFT JOIN cm_stock t ON t.product=m.product";
        $search="o.sku||' '||o.title||' '||o.brand||' '||s.name";
        $order='o.updated DESC,o.sku,o.cost,o.id';
        if($f['supplier']){$where[]='o.supplier=?';$args[]=$f['supplier'];}
        foreach(['sku','brand'] as $col)if($f[$col]!==''){$where[]="o.$col=?";$args[]=cm_code($f[$col]);}
        if(in_array($f['status'],['fresh','stale'],true)){
            $where[]=$f['status']==='fresh'?'o.updated>=? AND o.qty>0':'o.updated<?';
            $args[]=cm_wh_cutoff();
        }elseif($f['status']==='zero')$where[]='o.qty=0';
        elseif($f['status']==='unmatched')$where[]='m.product IS NULL';
    }else{
        $select="SELECT h.*,(SELECT sum(cost*qty) FROM cm_purchase_line WHERE purchase=h.id) total,
                (SELECT sum(qty-received) FROM cm_purchase_line WHERE purchase=h.id) rest,
                (SELECT max(days) FROM cm_purchase_line WHERE purchase=h.id) days FROM cm_purchase h";
        $search="h.id||' '||h.name||' '||h.reference";
        $order='h.id DESC';
        foreach(['supplier'=>'supplier','status'=>'state'] as $key=>$col)if($f[$key]){
            $where[]="h.$col=?";$args[]=$f[$key];
        }
    }
    if($f['q']!==''){
        $part="instr(wh_upper($search),?)>0";$args[]=mb_strtoupper($f['q']);
        if($tab==='purchase'){
            $part.=" OR EXISTS(SELECT 1 FROM cm_purchase_line l WHERE l.purchase=h.id AND instr(wh_upper(l.sku||' '||l.brand),?)>0)";
            $args[]=mb_strtoupper($f['q']);
        }
        $where[]="($part)";
    }
    return [$select.' WHERE '.implode(' AND ',$where),$args,$order];
}

function cm_wh_cutoff():int {return time()-(int)cm_cfg('offer_ttl',86400);}

function cm_wh_page(string $sql,array $args,string $order,array $v):array {
    $size=cm_int($v['size']??50,1,200);
    cm_require(in_array($size,[25,50,100,200],true),'Проверьте размер страницы.');
    $total=(int)q_val("SELECT count(*) FROM ($sql)",$args);
    $last=max(1,(int)ceil($total/$size));
    $page=min($last,cm_int($v['page']??1,1,2147483647));$offset=($page-1)*$size;
    $rows=q_all("$sql ORDER BY $order LIMIT $size OFFSET $offset",$args);
    return compact('rows','total','size','page','last','offset');
}

function cm_wh_url(string $tab,array $params=[]):string {
    return cm_page($tab).($params?'?'.http_build_query($params):'');
}
function cm_wh_pager(string $tab,array $f,array $page):void {
    if(!$page['total']){cm_empty('Ничего не найдено. Измените условия поиска.');return;}
    $n=$page['page'];$last=$page['last'];
    echo '<nav class="cm-row wh-pages" aria-label="Страницы"><span>'.($page['offset']+1).'–'.($page['offset']+count($page['rows'])).' из '.$page['total'].'</span><div class="cm-actions">';
    $prev=0;
    foreach(array_unique([1,max(1,$n-1),$n,min($last,$n+1),$last]) as $i){
        if($i>$prev+1)echo '<span>…</span>';
        $url=cm_wh_url($tab,['page'=>$i,'size'=>$page['size']]+$f);
        echo $i===$n?'<strong aria-current="page">'.$i.'</strong>':'<a class="cm-button" href="'.h($url).'">'.$i.'</a>';
        $prev=$i;
    }
    echo '</div></nav>';
}
function cm_wh_size(array $page):string {
    return cm_select('size','На странице',[25=>25,50=>50,100=>100,200=>200],$page['size']);
}

function cm_wh_selected(string $tab,array $v):array {
    $filters=cm_wh_filters($tab,$v);$selected=[];
    if(!isset($v['all'])){
        $pick=$v['pick']??null;
        cm_require(is_array($pick)&&$pick&&count($pick)<=200,'Отметьте строки или выберите все результаты фильтра.');
        foreach($pick as $key=>$rev)$selected[cm_int($key,1,2147483647)]=cm_int($rev,0,2147483647);
    }
    return compact('tab','filters','selected');
}
function cm_wh_rows(array $input):Generator {
    [$sql,$args,$order]=cm_wh_sql($input['tab'],$input['filters']);
    $selected=$input['selected'];
    if($selected){
        $sql.=' AND '.($input['tab']==='stock'?'p':'o').'.id IN ('.implode(',',array_keys($selected)).')';
    }
    $n=0;
    foreach(q("$sql ORDER BY $order LIMIT 10001",$args) as $r){
        cm_require(++$n<=CM_WH_LIMIT,'Более 10 000 строк. Сузьте фильтр.');
        $version=$input['tab']==='stock'?($r['revision']??0):$r['updated'];
        cm_require(!$selected||$selected[$r['id']]===$version,'Данные изменились. Обновите страницу.');
        yield $r;
    }
    cm_require($n&&(!$selected||count($selected)===$n),'Список изменился или пуст. Повторите поиск.');
}

function cm_wh_csv_data(array $input):Generator {
    $stream=fopen('php://memory','w+');
    try{
        fwrite($stream,$input['csv']);rewind($stream);
        foreach(cm_wh_csv($stream,$input['tab']) as $r){
            if($input['tab']==='stock'){
                $id=cm_product($r['sku']);
                $old=q_one('SELECT p.id,p.sku,s.qty,s.buffer,s.price,s.revision,s.package_version FROM products p LEFT JOIN cm_sale_stock s ON s.product=p.id WHERE p.id=?',[$id]);
                cm_require(($old['revision']??0)===$r['rev'],'Изменился остаток '.$r['sku'].'. Выгрузите свежий файл.');
                yield [$old,$r];
            }else yield $r;
        }
    }finally{fclose($stream);}
}

function cm_wh_stock_changes(array $input,HashContext $hash):Generator {
    $bindings=cm_wh_channels();
    $rows=isset($input['csv'])?cm_wh_csv_data($input):cm_wh_rows($input);
    foreach($rows as $record){
        if(isset($input['csv']))[$row,$patch]=$record;
        else {$row=$record;$patch=$input;}
        $id=$row['id'];$sku=$row['sku'];$rev=$row['revision']??0;
        $qty=$patch['qty']??$row['qty'];$buffer=$patch['buffer']??$row['buffer']??0;
        $links=q_all('SELECT id,market,shop,enabled,remote,warehouse,binding_rev FROM cm_link WHERE product=? ORDER BY id',[$id]);
        hash_update($hash,cm_json([$row,$links]));
        $toggle=[];$channels=[];$bound=false;$mode=$patch['mode']??'keep';
        foreach($links as $link){
            $channel=$link['market'].'.'.$link['shop'];$enabled=(bool)$link['enabled'];
            if(in_array($channel,$patch['channels']??[],true)){
                $bound=true;$enabled=$mode!=='disable';
            }elseif($mode==='only')$enabled=false;
            if($enabled!==(bool)$link['enabled'])$toggle[$link['id']]=(int)$enabled;
            if($enabled)$channels[]=$bindings[$channel]??$channel;
        }
        $skip='';
        if(!empty($row['package_version'])&&($qty!==$row['qty']||$buffer!==$row['buffer']))$skip='Комплект · меняйте остатки деталей';
        elseif($mode!=='keep'&&!$bound)$skip='Нет выбранной привязки';
        elseif($qty===null)$skip='Сначала задайте количество';
        elseif($qty<0&&$buffer!==$row['buffer'])$skip='Сначала проверьте дефицит';
        elseif(!$toggle&&$qty===$row['qty']&&$buffer===$row['buffer'])$skip='Без изменений';
        if(!$skip&&$toggle)foreach($links as $link){
            if(!empty($toggle[$link['id']]))cm_link_location($link['market'],$link['shop'],$link['warehouse'],true);
        }
        $was=$rev?$row['qty'].' / '.$row['buffer']:'Без учёта';
        $next=$qty.' / '.$buffer.' · в продаже '.max(0,$qty-$buffer);
        $info=$channels?implode(', ',$channels):'Только сайт';
        $data=$skip?null:compact('id','rev','qty','buffer','toggle')+['price'=>$row['price'],'stock'=>$row['qty']!==$qty||$row['buffer']!==$buffer,'tasks'=>count($channels)];
        if(!empty($data['stock'])&&($destinations=cm_package_destinations($id))){
            hash_update($hash,cm_json($destinations));
            $data['tasks']+=count($destinations);
            $info.=' · привязок комплектов '.count($destinations);
        }
        yield [$sku,$was,$skip?'—':$next,$skip?:$info,$data];
    }
}

function cm_wh_offer_changes(array $input,HashContext $hash):Generator {
    $supplier=$input['supplier'];
    $s=q_one('SELECT * FROM cm_supplier WHERE id=?',[$supplier]);
    cm_require($s,'Выберите поставщика.');
    hash_update($hash,cm_json($s));
    foreach(cm_wh_csv_data($input) as $r){
        $old=q_one('SELECT id,title,cost,qty,days,updated FROM cm_offer WHERE supplier=? AND sku=? AND brand=?',[$supplier,$r['sku'],$r['brand']]);
        hash_update($hash,cm_json($old));
        $was=$old?cm_rub($old['cost']).' · '.$old['qty'].' шт. · '.$old['days'].' дн.':'Новое предложение';
        $next=cm_rub($r['cost']).' · '.$r['qty'].' шт. · '.$r['days'].' дн.';
        $info=$s['name'].' · '.$r['title'].' · розница '.cm_rub(cm_retail($r['cost'],json_decode($s['tiers'],true))).($s['visible']?' · на витрине':' · скрыт');
        yield [$r['brand'].' · '.$r['sku'],$was,$next,$info,$r];
    }
}

function cm_wh_demand(int $days):array {
    cm_require(in_array($days,[7,14,30,60,90],true),'Выберите число дней покрытия.');
    // Ordered quantities already removed from the available warehouse stock. Only observed sales drive demand.
    $r=q_all("SELECT coalesce(a.component,l.product) product,
            sum(coalesce(a.units,1)*(l.qty-coalesce((SELECT sum(r.qty) FROM cm_return r WHERE r.line=l.id AND r.state IN ('received','closed')),0))) sold
        FROM cm_order o JOIN cm_line l ON l.sale=o.id LEFT JOIN cm_package_snapshot a ON a.line=l.id
        WHERE o.state='done' AND o.created>=? GROUP BY coalesce(a.component,l.product)",[time()-30*86400]);
    $result=[];
    foreach($r as $row)$result[$row['product']]=intdiv(max(0,$row['sold'])*$days+29,30);
    return $result;
}
function cm_wh_purchase_changes(array $input,HashContext $hash):Generator {
    // Both drafts and outstanding orders count towards the target. One supplier may only
    // contribute its advertised availability less our outstanding amount from that offer.
    $pending=[];$reserved=[];$seen=[];
    $routes=cm_vendor_routes();
    $coverage=$input['coverage']??0;$demand=$coverage?cm_wh_demand($coverage):[];
    foreach(q("SELECT l.product,l.offer,sum(l.qty-l.received) amount FROM cm_purchase_line l
        JOIN cm_purchase h ON h.id=l.purchase WHERE h.state IN ('draft','ordered') GROUP BY l.product,l.offer") as $line){
        $pending[$line['product']]=($pending[$line['product']]??0)+$line['amount'];
        $reserved[$line['offer']]=($reserved[$line['offer']]??0)+$line['amount'];
    }
    $cutoff=cm_wh_cutoff();
    if($input['tab']==='stock'){
        $ambiguous=[];
        foreach(q("SELECT wh_upper(p.sku) sku,wh_upper(b.name) brand FROM products p JOIN brands b ON b.id=p.brand_id GROUP BY 1,2 HAVING count(*)>1") as $dupe){
            $ambiguous[$dupe['sku']][$dupe['brand']]=true;
        }
        $source=cm_wh_rows($input);
    }else{
        $source=cm_vendor_rank(iterator_to_array(cm_wh_rows($input)),$routes);
    }
    foreach($source as $r){
        $sku=cm_code($r['sku']);$brand=mb_strtoupper(trim((string)$r['brand']));
        $label=$brand.' · '.$sku;
        hash_update($hash,cm_json($r));
        if($input['tab']==='stock'){
            $product=$r['id'];$stock=$r['qty']??0;
            if(!$brand||isset($ambiguous[$sku][$brand])){
                yield [$label,'—','—','Нет однозначной пары артикул и бренд',null];continue;
            }
            $offers=q_all("SELECT o.id,o.title,o.supplier,o.cost,o.qty,o.days,o.updated,s.delay,s.name FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier
                WHERE o.sku=? AND o.brand=? ".($input['vendor']?'AND o.supplier=? ':'')."ORDER BY o.cost,o.days+s.delay,o.id",
                $input['vendor']?[$sku,$brand,$input['vendor']]:[$sku,$brand]);
            $offers=cm_vendor_rank($offers,$routes);
        }else{
            $product=$r['product'];$stock=$r['stock']??0;
            if(!$product){yield [$label,'—','—','Нет точной пары в каталоге',null];continue;}
            $offers=[$r];
        }
        if(q_val('SELECT 1 FROM cm_package_parts WHERE product=? LIMIT 1',[$product])){
            yield [$label,'—','—','Комплект · пополняйте детали',null];continue;
        }
        $rest=$pending[$product]??0;
        $target=max($input['target'],$demand[$product]??0);
        $need=$target+($r['buffer']??0)-$stock-$rest-($seen[$product]??0);
        $was='Склад '.$stock.' · запас '.($r['buffer']??0).' · ожидаем '.$rest.($coverage?' · цель по спросу '.$target:'');
        $found=false;
        if($need>0)foreach($offers as $o){
            $qty=min($need,$o['qty']-($reserved[$o['id']]??0));
            if($o['updated']<$cutoff||$qty<=0)continue;
            if($term=cm_procurement_rule($o['id'])){
                hash_update($hash,cm_json($term));
                if($qty<$term['minimum']||$qty%$term['step']){
                    yield [$label,$was,'—',$o['name'].' · проверьте минимум и кратность в «Закупке под комплекты»',null];
                    continue;
                }
            }
            $data=compact('product','sku','brand','qty')+['offer'=>$o['id'],'supplier'=>$o['supplier'],'name'=>$o['name'],
                'cost'=>$o['cost'],'days'=>$o['eta'],'supplier_slot'=>$o['supplier_slot'],'title'=>$o['title']];
            hash_update($hash,cm_json($o));
            $seen[$product]=($seen[$product]??0)+$qty;
            $found=true;$need-=$qty;
            yield [$label,$was,$qty.' × '.cm_rub($o['cost']).' = '.cm_rub($o['cost']*$qty),$o['name'].' · '.$data['days'].' дн.'.($o['dispatch']?' · отгрузка '.$o['dispatch']:''),$data];
            if(!$need)break;
        }
        if(!$found||($need>0&&$input['tab']==='stock'))yield [$label,$was,'—',$need<=0?'Пополнение не требуется':'Не хватает '.$need.' шт. Проверьте цены и наличие.',null];
    }
}

function cm_wh_plan(array $input):array {
    cm_wh_register();
    $hash=hash_init('sha256');
    $source=match($input['kind']){
        'stock'=>cm_wh_stock_changes($input,$hash),
        'offers'=>cm_wh_offer_changes($input,$hash),
        'purchase'=>cm_wh_purchase_changes($input,$hash)
    };
    $rows=[];$total=0;$units=0;$tasks=0;$changed=0;$suppliers=[];
    foreach($source as $row){
        cm_require(count($rows)<20000,'Слишком много строк. Сузьте фильтр.');
        $data=$row[4];
        if($data){
            $changed++;$tasks+=$data['tasks']??0;
            if($input['kind']==='purchase'){
                $units+=$data['qty'];$suppliers[$data['supplier']]=$data['name'];
                $amount=$data['qty']*$data['cost'];
                cm_require($total<=PHP_INT_MAX-$amount,'Сумма слишком велика. Разделите закупку.');
                $total+=$amount;
            }
        }
        $rows[]=$row;
        hash_update($hash,cm_json($row));
    }
    $digest=hash_final($hash);
    return compact('rows','total','units','changed','tasks','suppliers','digest');
}

function cm_wh_save_stock(array $d,string $actor):void {
    foreach($d['toggle'] as $link=>$enabled)q('UPDATE cm_link SET enabled=?,binding_rev=binding_rev+1 WHERE id=? AND product=?',[$enabled,$link,$d['id']]);
    if($d['stock']){
        cm_stock($d['id'],$d['qty'],$d['buffer'],$d['price'],$actor,$d['rev']);
    }else{
        q('UPDATE cm_stock SET revision=revision+1,updated=? WHERE product=?',[time(),$d['id']]);
        cm_enqueue_stock($d['id']);
    }
    if($d['toggle'])cm_log('Передача остатков',$d['id'].' · '.cm_json($d['toggle']),$actor);
}

function cm_wh_apply(array $input,string $digest,string $actor):array {
    return cm_tx(function()use($input,$digest,$actor){
        if(!empty($input['channels']))cm_conn_read(true);
        $plan=cm_wh_plan($input);
        cm_require($plan['changed']&&hash_equals($plan['digest'],$digest),'Данные изменились. Повторите проверку перед сохранением.');
        $orders=[];$now=time();
        foreach($plan['rows'] as $row){
            $d=$row[4];if(!$d)continue;
            if($input['kind']==='stock')cm_wh_save_stock($d,$actor);
            elseif($input['kind']==='offers'){
                // Preserve the description and links used by cost calculations.
                q("INSERT INTO cm_offer(supplier,sku,brand,title,description,cost,qty,days,updated) VALUES(?,?,?,?,'',?,?,?,?)
                    ON CONFLICT(supplier,sku,brand) DO UPDATE SET title=excluded.title,cost=excluded.cost,
                    qty=excluded.qty,days=excluded.days,updated=excluded.updated",
                    [$input['supplier'],$d['sku'],$d['brand'],$d['title'],$d['cost'],$d['qty'],$d['days'],$now]);
            }else{
                $supplier=$d['supplier'];$name=$d['name'];
                $orders[$supplier]??=q_ins('cm_purchase',compact('supplier','name','actor')+['state'=>'draft','created'=>$now,'updated'=>$now]);
                unset($d['supplier'],$d['name']);
                q_ins('cm_purchase_line',['purchase'=>$orders[$supplier]]+$d);
            }
        }
        $count=$plan['changed'];
        $text=match($input['kind']){
            'stock'=>"Изменено остатков и привязок — $count. Заданий для каналов — ".$plan['tasks'].'.',
            'offers'=>"Обновлено предложений — $count. Поставщик №".$input['supplier'].'.',
            'purchase'=>'Создано черновиков — '.count($orders).'. Передайте заказы поставщикам после проверки.'
        };
        cm_log($text,$orders?implode(', ',$orders):substr($digest,0,16),$actor);
        $filters=$input['filters']??(isset($input['supplier'])?['supplier'=>$input['supplier']]:[]);
        $redirect=$orders?cm_wh_url('purchase',count($orders)===1?['id'=>reset($orders)]:['status'=>'draft']):cm_wh_url($input['tab'],$filters);
        return compact('text','redirect');
    });
}

function cm_wh_changed_terms(int $id):int {
    $routes=cm_vendor_routes();
    $changed=0;
    foreach(q('SELECT o.supplier,o.days,s.delay,l.days transit,l.supplier_slot,
        (o.updated<? OR l.cost<>o.cost OR l.qty>o.qty) changed
        FROM cm_purchase_line l JOIN cm_offer o ON o.id=l.offer
        JOIN cm_supplier s ON s.id=o.supplier WHERE l.purchase=?',[cm_wh_cutoff(),$id]) as $line){
        $slot=cm_vendor_slot($line,$routes);
        if($line['changed']||$line['transit']!==$slot['eta']||$line['supplier_slot']!==$slot['supplier_slot'])++$changed;
    }
    return $changed;
}

function cm_wh_purchase_action(array $v,string $actor):array {
    return cm_tx(function()use($v,$actor){
        $id=cm_int($v['id']??0,1,2147483647);$task=$v['task'];
        $h=q_one('SELECT * FROM cm_purchase WHERE id=?',[$id]);
        cm_require($h&&in_array($h['state'],['draft','ordered'],true)&&$h['revision']===cm_int($v['rev']??0,1),'Заказ изменился. Проверьте последнюю версию.');
        $patch=['updated'=>time(),'revision'=>$h['revision']+1];
        if($task==='wh_cancel'){
            $patch['state']='cancelled';
            $text="Заказ №$id закрыт. Принятые остатки сохранены.";
        }elseif($task==='wh_order'){
            cm_require($h['state']==='draft','Заказ уже передан.');
            cm_require((!cm_wh_changed_terms($id)&&!cm_procurement_changed($id))||!empty($v['agreed']),'Прайс устарел или изменился. Сверьте условия с поставщиком и подтвердите их.');
            $patch['reference']=cm_text($v['reference']??'',100,true);
            $patch['state']='ordered';$patch['ordered']=time();
            $text="Заказ №$id отмечен как переданный поставщику.";
        }else{
            cm_require($task==='wh_receive'&&$h['state']==='ordered','Принять можно только заказ в пути.');
            $all=isset($v['receive_all']);$amounts=$v['receive']??[];
            cm_require(is_array($amounts)&&count($amounts)<=200&&!($all&&$amounts),'Выберите полную или частичную приёмку.');
            $units=0;$rest=0;
            $lines=q_all('SELECT * FROM cm_purchase_line WHERE purchase=? AND qty>received ORDER BY id',[$id]);
            foreach($lines as $l){
                $left=$l['qty']-$l['received'];$amount=$amounts[$l['id']]??'';
                $qty=$all?$left:($amount===''?0:cm_int($amount,0,$left));
                unset($amounts[$l['id']]);$rest+=$left-$qty;
                if(!$qty)continue;
                $p=cm_item($l['product']);
                cm_require(cm_code($p['sku'])===$l['sku']&&cm_code($p['brand'])===$l['brand'],'Товар изменился. Проверьте артикул и бренд '.$l['sku'].'.');
                q('INSERT OR IGNORE INTO cm_stock(product,qty,buffer,revision,updated) VALUES(?,0,0,0,?)',[$l['product'],time()]);
                cm_require(q_val('SELECT qty FROM cm_stock WHERE product=?',[$l['product']])+$qty<=1000000,'Превышен лимит остатка для '.$l['sku'].'.');
                cm_move($l['product'],$qty,"Приёмка закупки №$id",$actor);
                q('UPDATE cm_purchase_line SET received=received+? WHERE id=?',[$qty,$l['id']]);
                $units+=$qty;
            }
            cm_require(!$amounts&&$units,'Укажите количество по непринятым позициям заказа.');
            $patch['state']=$rest?'ordered':'received';
            $text="Принято $units шт. по заказу №$id. Осталось $rest шт.";
        }
        q_upd('cm_purchase',$patch,$id);
        cm_log($text,"№$id",$actor);
        return ['text'=>$text,'redirect'=>cm_wh_url('purchase',['id'=>$id])];
    });
}

function cm_wh_prepare(array $input,string $actor):array {
    $plan=cm_wh_plan($input);
    $token=cm_id();
    $_SESSION['cm_wh']=['input'=>$input,'actor'=>$actor,'at'=>time(),'token'=>$token,'digest'=>$plan['digest']];
    return ['wh_plan'=>$plan,'token'=>$token,'kind'=>$input['kind']];
}
function cm_wh_preview(string $actor,string $token):array {
    $job=$_SESSION['cm_wh']??[];
    cm_require($job&&$job['actor']===$actor&&hash_equals($job['token'],$token)&&time()-$job['at']<900,
        'Проверка устарела. Повторите предпросмотр.');
    return $job;
}
// Disabled stock transmission still leaves this binding available to incoming orders.
function cm_wh_binding(array $v,string $actor):array {
    return cm_tx(function()use($v,$actor){
        $id=cm_int($v['id']??0,1,2147483647);
        $old=q_one('SELECT * FROM cm_link WHERE id=?',[$id]);
        cm_require($old&&$old['binding_rev']===cm_int($v['binding_rev']??0,1,2147483647)
            &&$old['product']===cm_int($v['product']??0,1,2147483647),'Привязка изменилась. Проверьте текущие данные.');
        $market=$old['market'];$shop=$old['shop'];$product=$old['product'];
        if($v['task']==='wh_toggle'){
            cm_link($product,$market,$shop,$old['remote'],$old['warehouse'],!$old['enabled']);
            $text=$old['enabled']?'Передача остатка отключена.':'Передача остатка включена.';
            cm_log($text,"$market.$shop · №$product",$actor);
            return compact('text');
        }
        cm_require(!$old['enabled']&&in_array($v['checked']??0,[1,'1'],true),
            'Проверьте привязку и подтвердите замену. Передача должна быть отключена.');
        [$remote,$warehouse]=cm_link_values($market,$shop,cm_text($v['remote']??'',100),cm_text($v['warehouse']??'',40,true));
        cm_require($old['remote']!==$remote||$old['warehouse']!==$warehouse,'Привязка уже содержит эти данные.');
        cm_conn_read(true);
        cm_link_location($market,$shop,$warehouse,false);
        cm_require(!q_val('SELECT id FROM cm_link WHERE market=? AND shop=? AND remote=? AND id<>?',[$market,$shop,$remote,$id]),
            'Этот ID уже относится к другому товару.');
        cm_require(!q_val("SELECT 1 FROM cm_line l JOIN cm_order o ON o.id=l.sale WHERE l.product=?
            AND o.market=? AND o.shop=? AND o.state NOT IN ('done','cancelled') LIMIT 1",[$product,$market,$shop]),
            'Сначала завершите заказы по этой привязке.');
        foreach(q("SELECT id,kind,payload FROM cm_job WHERE state IN ('pending','running','retry','review')
            AND kind IN ('stock','order','publish','wb_media')") as $job){
            $data=json_decode($job['payload'],true,40,JSON_THROW_ON_ERROR);
            if($job['kind']==='stock')$conflict=(int)($data['link']??0)===$id;
            else{
                if(($data['market']??'wb')!==$market||(int)($data['shop']??-1)!==$shop)continue;
                if($job['kind']==='order'){
                    $conflict=false;
                    foreach($data['event']['items']??[] as $item){
                        $itemId=(string)($item['remote']??'');
                        if($itemId===$old['remote']||($itemId===$remote&&$job['state']!=='review'))$conflict=true;
                    }
                }else $conflict=(int)($data['product']??0)===$product;
            }
            cm_require(!$conflict,'Сначала завершите задание №'.$job['id'].' в разделе «Очередь».');
        }
        q_upd('cm_link',compact('remote','warehouse')+['binding_rev'=>$old['binding_rev']+1],$id);
        q('UPDATE cm_stock SET revision=revision+1,updated=? WHERE product=?',[time(),$product]);
        cm_enqueue_stock($product);
        cm_log('Замена привязки',"$market.$shop · №$product · ".$old['remote'].' / '.$old['warehouse']." → $remote / $warehouse",$actor);
        return ['redirect'=>cm_wh_url('stock',['sku'=>cm_item($product)['sku']]),'text'=>'Привязка заменена. Передача остаётся отключённой.'];
    });
}
function cm_warehouse_action(array $v,string $actor):array {
    cm_require(is_owner(),'Действие доступно владельцу.');
    $task=$v['task']??'';
    if(in_array($task,['wh_toggle','wh_replace'],true))return cm_wh_binding($v,$actor);
    if(in_array($task,['wh_order','wh_receive','wh_cancel'],true))return cm_wh_purchase_action($v,$actor);
    if($task==='wh_apply'){
        $job=cm_wh_preview($actor,cm_text($v['token']??'',32));
        $result=cm_wh_apply($job['input'],$job['digest'],$actor);
        unset($_SESSION['cm_wh']);
        return $result;
    }
    if(in_array($task,['wh_stock_csv','wh_offers_csv'],true)){
        $file=$_FILES['csv']??[];
        cm_require(($file['error']??null)===UPLOAD_ERR_OK&&is_uploaded_file($file['tmp_name'])&&$file['size']<=4194304,'Загрузите файл CSV до 4 МБ. Проверьте лимит загрузки сервера.');
        $csv=file_get_contents($file['tmp_name']);
        cm_require(is_string($csv)&&strlen($csv)===$file['size'],'Файл прочитан не полностью.');
        if($task==='wh_stock_csv')$input=['tab'=>'stock','kind'=>'stock','csv'=>$csv];
        else{
            cm_require(isset($v['current']),'Подтвердите актуальность прайса.');
            $input=['tab'=>'suppliers','kind'=>'offers','csv'=>$csv,'supplier'=>cm_int($v['supplier']??0,1,2147483647)];
        }
    }elseif($task==='wh_stock'){
        $input=cm_wh_selected('stock',$v)+['kind'=>'stock'];
        $input['qty']=($v['qty']??'')===''?null:cm_int($v['qty']);
        $input['buffer']=($v['buffer']??'')===''?null:cm_int($v['buffer']);
        $input['mode']=$v['mode']??'keep';
        cm_require(in_array($input['mode'],['keep','enable','disable','only'],true),'Проверьте режим передачи.');
        cm_require($input['qty']!==null||$input['buffer']!==null||$input['mode']!=='keep','Укажите количество, запас или режим передачи.');
        $input['channels']=$v['channels']??[];
        cm_require(is_array($input['channels'])&&($input['mode']==='keep'?!$input['channels']:(bool)$input['channels']),'Для изменения каналов выберите режим и магазины.');
        $allowed=cm_wh_channels();
        foreach($input['channels'] as $key)cm_require(is_string($key)&&isset($allowed[$key]),'Проверьте выбранный магазин.');
    }else{
        cm_require($task==='wh_replenish'&&in_array($v['source']??'', ['stock','suppliers'],true),'Проверьте действие.');
        $input=cm_wh_selected($v['source'],$v)+['kind'=>'purchase','target'=>cm_int($v['target']??0,empty($v['coverage'])?1:0),'coverage'=>cm_int($v['coverage']??0,0,90),'vendor'=>cm_int($v['vendor']??0,0,2147483647)];
    }
    return cm_wh_prepare($input,$actor);
}

function cm_warehouse_download(string $tab):void {
    cm_require(is_owner()&&in_array($tab,['stock','suppliers','purchase'],true),'Нет доступа к выгрузке.');
    $type=$_GET['wh_export']??'';
    if($type==='plan'){
        $user=admin_user();
        $job=cm_wh_preview($user['name'].' · №'.$user['id'],cm_text($_GET['token']??'',32));
        $plan=cm_wh_plan($job['input']);
        cm_require(hash_equals($job['digest'],$plan['digest']),'Состав изменился. Повторите проверку.');
        $headers=['Позиция','Сейчас','После','Комментарий','К применению'];
        $rows=$plan['rows'];
    }elseif($tab==='purchase'){
        $id=cm_int($_GET['id']??0,1,2147483647);
        cm_require(q_val('SELECT id FROM cm_purchase WHERE id=?',[$id]),'Заказ не найден.');
        $headers=['Заказ','Поставщик','Бренд','Артикул','Название','Количество','Цена, ₽','Сумма, ₽','Дней','Принято'];
        $rows=q('SELECT l.*,h.name FROM cm_purchase_line l JOIN cm_purchase h ON h.id=l.purchase WHERE purchase=? ORDER BY l.id',[$id]);
    }else{
        $filters=cm_wh_filters($tab,$_GET);
        [$sql,$args,$order]=cm_wh_sql($tab,$filters);
        $headers=CM_WH_HEADERS[$tab];
        $report=$tab==='suppliers'&&!$filters['supplier']&&$type!=='template';
        if($report)$headers=['supplier',...$headers,'updated'];
        $rows=$type==='template'?[]:q("$sql ORDER BY $order",$args);
    }
    private_headers();header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avtom-'.$tab.'-'.($id??date('Ymd')).'.csv"');
    $out=fopen('php://output','w');fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,$headers,';','"','');
    foreach($rows as $r){
        if($type==='plan')$data=[$r[0],$r[1],$r[2],$r[3],$r[4]?'Да':'Нет'];
        elseif($tab==='purchase')$data=[$id,$r['name'],$r['brand'],$r['sku'],$r['title'],$r['qty'],cm_decimal($r['cost']),cm_decimal($r['cost']*$r['qty']),$r['days'],$r['received']];
        elseif($tab==='stock'&&!empty($r['package_version']))continue;
        elseif($tab==='stock')$data=[$r['sku'],$r['revision']??0,$r['qty']??'',$r['buffer']??0];
        else{
            $data=[$r['sku'],$r['brand'],$r['title'],cm_decimal($r['cost']),$r['qty'],$r['days']];
            if($report)$data=[$r['name'],...$data,cm_time($r['updated'])];
        }
        fputcsv($out,array_map('cm_wh_escape',$data),';','"','');
    }
    fclose($out);exit;
}

function cm_wh_header(string $tab,array $result):bool {
    echo '<link rel="stylesheet" href="'.asset('css/warehouse.css').'"><script src="'.asset('js/warehouse.js').'" defer></script>';
    if(!isset($result['wh_plan']))return false;
    $plan=$result['wh_plan'];$kind=$result['kind'];
    $label=match($kind){'purchase'=>'Создать черновики закупок','stock'=>'Применить изменения','offers'=>'Обновить прайс'};
    $total=count($plan['rows']);$n=$plan['changed'];
    echo '<section class="cm-sheet"><h2>Проверка перед сохранением</h2><div class="cm-row"><strong>К применению · '.$n.' из '.$total.'</strong>';
    if($kind==='purchase')echo '<b>Поставщиков · '.count($plan['suppliers']).' · '.$plan['units'].' шт. · '.cm_rub($plan['total']).'</b>';
    if($kind==='stock')echo '<span>Заданий для каналов · '.$plan['tasks'].'</span>';
    echo '<a href="'.h(cm_wh_url($tab,['wh_export'=>'plan','token'=>$result['token']])).'">Все строки CSV</a></div>';
    if($kind==='stock')cm_empty('В таблице указаны количество и страховой запас. Цены сохранятся. Отключение передачи не обнуляет остатки на площадке.');
    if($kind==='purchase')cm_empty('Черновики сгруппированы по поставщикам. Отправьте их самостоятельно и отметьте передачу в разделе «Закупки».');
    if($kind==='offers')cm_empty('Срок актуальности начнётся заново. Изменятся только перечисленные предложения.');
    if($total>40)cm_empty('Показаны первые 40 строк. Скачайте полный список перед подтверждением.');
    echo '<table class="wh-table"><thead><tr><th>Позиция</th><th>Сейчас</th><th>После</th><th>Комментарий</th></tr></thead><tbody>';
    foreach(array_slice($plan['rows'],0,40) as $r)echo '<tr><td data-title="Позиция">'.h($r[0]).'</td><td data-title="Сейчас">'.h($r[1]).'</td><td data-title="После"><b>'.h($r[2]).'</b></td><td data-title="Комментарий">'.h($r[3]).'</td></tr>';
    echo '</tbody></table><div class="cm-actions">';
    if($n)echo cm_form('wh_apply',['token'=>$result['token']],'').cm_end($label);
    echo '<a class="cm-button" href="'.h(cm_wh_url($tab,cm_wh_filters($tab,$_GET))).'">Вернуться без изменений</a></div></section>';
    return true;
}

function cm_wh_upload(string $tab,array $suppliers=[],int $selected=0):void {
    $stock=$tab==='stock';
    echo '<details><summary>'.($stock?'Загрузить остатки из CSV':'Загрузить прайс поставщика').'</summary><div class="cm-stack">';
    cm_empty('CSV в UTF-8 до 4 МБ и 10 000 строк. Заголовок первой строки — '.implode(';',CM_WH_HEADERS[$tab]));
    if($stock)cm_empty('Скачайте CSV по фильтру. Измените количество и запас, сохраните артикул и версию. Пустое количество у новых позиций пропускается.');
    else echo '<p>Цена в рублях, срок в днях. Строки обновляются по артикулу и бренду. Укажите нулевое количество, чтобы убрать позицию из выдачи. <a href="?wh_export=template">Скачать шаблон</a></p>';
    echo '<form class="cm-grid" method="post" enctype="multipart/form-data">'.csrf_field().cm_hidden('task',$stock?'wh_stock_csv':'wh_offers_csv');
    if(!$stock)echo cm_select('supplier','Поставщик',[''=>'Выбрать']+$suppliers,$selected,'required');
    echo '<label class="cm-field"><span>Файл CSV</span><input type="file" name="csv" accept=".csv,text/csv" required></label>';
    if(!$stock)echo cm_check('current','Цены и наличие актуальны',false,true);
    echo cm_end('Проверить файл',false).'</div></details>';
}

function cm_wh_controls(string $tab,array $f,array $page,array $suppliers):void {
    echo '<form method="post" class="cm-stack" id="wh-selection">'.csrf_field().cm_hidden('source',$tab);
    foreach($f as $key=>$value)echo cm_hidden($key,$value);
    echo '<div class="wh-bulk"><div class="cm-row"><div class="cm-actions"><label class="cm-check" hidden data-wh-toggle><input type="checkbox">Страница</label>'.cm_check('all','Все по фильтру · '.$page['total']).'</div><strong data-wh-count="'.$page['total'].'" aria-live="polite"></strong></div>';
    if($tab==='stock'){
        echo '<details><summary>Изменить остатки и каналы</summary><div class="cm-stack"><p>Задайте итоговое количество. Пустое поле сохраняет прежнее значение. Цена не изменится.</p><div class="cm-grid">';
        echo cm_field('qty','Количество, шт.','','number',false,'min="0" max="1000000"').cm_field('buffer','Страховой запас, шт.','','number',false,'min="0" max="1000000"');
        echo cm_select('mode','Передача на площадки',['keep'=>'Не менять','enable'=>'Включить выбранные','disable'=>'Отключить выбранные','only'=>'Оставить только выбранные']).'</div><div class="cm-actions">';
        foreach(cm_wh_channels() as $key=>$name)echo '<label class="cm-check"><input type="checkbox" name="channels[]" value="'.h($key).'">'.h($name).'</label>';
        echo '</div><small>Если меняете каналы, в обработку попадут только позиции с выбранной привязкой. Отключение передачи не снимает товар с продажи.</small><div>'.cm_button('Проверить изменения',true,'name="task" value="wh_stock"').'</div></div></details>';
    }
    if($suppliers){
        echo '<details><summary>Пополнить склад до нужного количества</summary><div class="cm-stack"><p>Добавим страховой запас и вычтем товары в пути и черновиках. Сначала берём самые дешёвые актуальные предложения с тем же артикулом и брендом.</p><div class="cm-grid">';
        if($tab==='stock')echo cm_select('vendor','Поставщик',[0=>'Все поставщики']+$suppliers);
        echo cm_field('target','Минимум для продажи, шт.',1,'number',false,'min="0" max="1000000"').cm_select('coverage','Учитывать спрос',[0=>'Только минимум',7=>'На неделю',14=>'На 2 недели',30=>'На 30 дней',60=>'На 60 дней',90=>'На 90 дней']).cm_button('Рассчитать закупку',true,'name="task" value="wh_replenish"').'</div><small>Прогноз по полученным заказам за последние 30 дней за вычетом возвратов. Закупка покроет больший из двух объёмов — прогноз или минимум. Учитываются запас, черновики и поставки в пути.</small></div></details>';
    }else echo '<a href="/admin/commerce/suppliers">Добавить поставщика для закупок</a>';
    echo '</div></form>';
}
function cm_wh_check(array $row,string $tab):string {
    $rev=$tab==='stock'?($row['revision']??0):$row['updated'];
    return '<td class="wh-pick"><label class="cm-check"><input type="checkbox" form="wh-selection" name="pick['.$row['id'].']" value="'.$rev.'" aria-label="Выбрать '.h($row['sku']).'"></label></td>';
}
