<?php
if(!defined('AVTOM'))exit;

// Physical stock, supplier cost formulas and stock held by the platforms are separate ledgers.
function cm_package_parts(int $product):array {
    return q_all('SELECT * FROM cm_package_parts WHERE product=? ORDER BY component',[$product]);
}
function cm_package_physical(int $product):void {
    cm_require(!q_val('SELECT 1 FROM cm_package_parts WHERE product=? LIMIT 1',[$product]),
        'Это складской комплект. Изменяйте остатки его деталей. Для приёмки готового товара сначала проверьте режим сборки.');
}
function cm_package_touch(int $parent):void {
    q('UPDATE cm_stock SET revision=revision+1,updated=? WHERE product=?',[time(),$parent]);
    cm_enqueue_stock($parent);
}
function cm_package_dependents(int $component):void {
    foreach(q_all('SELECT product FROM cm_package_parts WHERE component=? ORDER BY product',[$component]) as $r)
        cm_package_touch($r['product']);
}
// Include dependent destinations in the digest of a bulk stock preview.
function cm_package_destinations(int $component):array {
    return q_all('SELECT a.product,a.version,s.revision,l.id,l.market,l.shop,l.warehouse,l.remote,l.binding_rev
        FROM cm_package_parts a JOIN cm_stock s ON s.product=a.product
        JOIN cm_link l ON l.product=a.product AND l.enabled=1 WHERE a.component=? ORDER BY l.id',[$component]);
}

// A basket can contain standalone parts, multiple kits, and kits that draw on the same part.
function cm_package_cart(array $items,array $versions):void {
    $need=[];
    foreach($items as $product=>$qty){
        if(!isset($versions[$product]))$need[$product]=($need[$product]??0)+$qty;
        else{
            $parts=cm_package_parts($product);
            cm_require($parts&&$parts[0]['version']===$versions[$product],'Состав комплекта изменился. Обновите корзину.');
            foreach($parts as $part){
                $c=$part['component'];
                $need[$c]=($need[$c]??0)+$qty*$part['units'];
            }
        }
    }
    foreach($need as $id=>$qty){
        $available=q_val('SELECT qty-buffer FROM cm_stock WHERE product=?',[$id]);
        cm_require($available!==null&&$available>=$qty,'Для выбранных товаров и комплектов не хватает общих деталей. Уменьшите количество в корзине.');
    }
}
// Reject stale marketplace data before creating any local order, even in a larger transaction.
function cm_package_delayed(array $lines,int $created):array {
    $delayed=[];
    foreach(array_unique(array_column($lines,'product')) as $product){
        $v=q_one('SELECT v.* FROM cm_package p JOIN cm_package_version v ON v.id=p.version WHERE p.product=?',[$product]);
        if($v&&$created<=$v['changed'])$delayed[$product]=$v;
    }
    return $delayed;
}
function cm_package_external(array $lines,string $market,int $shop,array $event,?string $accepted):void {
    $delayed=cm_package_delayed($lines,(int)$event['created']);
    if(!$delayed)return;
    cm_require($accepted!==null&&is_owner()&&hash_equals($accepted,hash('sha256',cm_json([$market,$shop,$event,$delayed]))),
        'Заказ '.$event['id'].' создан до смены состава или одновременно с ней. Сверьте фактический резерв по артикулам '.implode(', ',array_column($delayed,'sku')).'.');
}
// The immutable version is shared across order lines, including split kopeck allocations.
function cm_package_reserve(int $line,array $row,int $sale,string $actor,bool $external=false):void {
    $product=$row['product'];
    $v=q_one('SELECT v.* FROM cm_package p JOIN cm_package_version v ON v.id=p.version WHERE p.product=?',[$product]);
    if(!$v||!$v['enabled']){
        cm_move($product,-$row['qty'],"Заказ №$sale",$actor,$external);
        return;
    }
    $parts=cm_package_parts($product);
    cm_require($parts&&$row['sku']===$v['sku'],'Проверьте состав и артикул комплекта.');
    q_ins('cm_package_line',['line'=>$line,'version'=>$v['id']]);
    foreach($parts as $part){
        $component=$part['component'];
        cm_require($part['sku']===q_val('SELECT sku FROM products WHERE id=?',[$component]),'Артикул детали изменился. Проверьте комплект.');
        cm_move($component,-$part['units']*$row['qty'],"Заказ №$sale · ".$row['sku'],$actor,$external);
    }
}
// Accept a renamed part only if the original and current seller codes still resolve
// to the same active WB card in the original shop, without another owner of the old SKU.
function cm_package_same_part(int $id,string $original):bool {
    $current=q_val('SELECT sku FROM products WHERE id=?',[$id]);
    if($current===$original)return true;
    if(!$current||mp_wb_previous_sku_owner($original)!==$id||
        q_val('SELECT 1 FROM products WHERE sku=? COLLATE NOCASE AND id<>?',[$original,$id]))return false;
    $history=json_decode((string)q_val('SELECT value FROM settings WHERE key=?',[mp_wb_sku_history_key($original)]),true);
    [$shop,$nm]=$history[$id]??[null,null];
    return (bool)q_val("SELECT 1 FROM mp_product_ids WHERE market='wb' AND shop_id=? AND external_id=? AND product_id=?
        AND retired=0 AND offer_code COLLATE BINARY=?",[$shop,$nm,$id,$current]);
}
function cm_package_restore(array $line,int $qty,string $reason,string $actor):void {
    $parts=q_all('SELECT * FROM cm_package_snapshot WHERE line=? ORDER BY component',[$line['id']]);
    if(!$parts){
        cm_move($line['product'],$qty,$reason,$actor);
        return;
    }
    foreach($parts as $part){
        cm_require(cm_package_same_part($part['component'],$part['sku']),
            'Артикул детали заказа изменился. Сверьте поступление '.$part['sku'].' со складом.');
    }
    foreach($parts as $part){
        cm_move($part['component'],$qty*$part['units'],$reason.' · '.$line['sku'],$actor);
    }
}
function cm_package_note(int $line,int $qty):string {
    $rows=q_all('SELECT * FROM cm_package_snapshot WHERE line=? ORDER BY sku',[$line]);
    if(!$rows)return '';
    $list=array_map(static fn($r)=>$r['sku'].' × '.($qty*$r['units']),$rows);
    return '<small>На сборку '.h(implode(', ',$list)).'</small>';
}

function cm_package_input(array $v):array {
    $product=cm_int($v['id']??'',1,2147483647);
    $revision=cm_int($v['revision']??'',1,2147483647);
    $items=[];
    if(($v['mode']??'')==='assemble'){
        $rows=$v['parts']??null;
        cm_require(is_array($rows)&&count($rows)<=20,'Добавьте от 1 до 20 различных деталей.');
        foreach($rows as $r){
            cm_require(is_array($r),'Проверьте строки состава.');
            $sku=cm_text($r['sku']??'',120,true);
            if($sku===''&&($r['units']??'')==='')continue;
            $component=cm_product($sku);
            cm_require(!isset($items[$component]),'Деталь повторяется. Укажите общее количество одной строкой.');
            $items[$component]=['sku'=>$sku,'units'=>cm_int($r['units']??'',1,1000)];
        }
        cm_require($items,'Укажите хотя бы одну деталь и расход на один комплект.');
        ksort($items);
    }else cm_require(($v['mode']??'')==='separate','Выберите режим учёта.');
    return compact('product','revision','items');
}
function cm_package_card(int $id):array {
    $r=q_one('SELECT p.id,p.sku,p.name,p.published,b.name brand,s.revision,s.qty,s.buffer,s.price,t.qty available,t.package_version
        FROM products p LEFT JOIN brands b ON p.brand_id=b.id JOIN cm_stock s ON s.product=p.id
        JOIN cm_sale_stock t ON t.product=p.id WHERE p.id=?',[$id]);
    cm_require($r&&$r['revision']>0,'Сначала задайте остатки и страховой запас всех артикулов в разделе «Остатки».');
    return $r;
}
function cm_package_plan(array $input):array {
    ['product'=>$product,'revision'=>$revision,'items'=>$items]=$input;
    $parent=cm_package_card($product);
    cm_require(!q_val('SELECT 1 FROM cm_stock_guard WHERE product=? AND minutes>0',[$product]),
        'На готовом товаре включена защита остатка. Сначала проверьте её в разделе «Сверить остатки → Риски».');
    cm_require($parent['revision']===$revision,'Остатки или настройки комплекта изменились. Обновите страницу.');
    cm_require(!$parent['qty']&&!$parent['buffer'],'Сначала сверьте готовую продукцию. Для переключения нужны нулевые физический остаток и запас комплекта.');
    cm_require(!q_val('SELECT 1 FROM cm_package_parts WHERE component=? LIMIT 1',[$product]),
        'Этот артикул входит в другой комплект. Вложенные комплекты запрещены.');
    cm_require(!q_val("SELECT 1 FROM cm_purchase_line l JOIN cm_purchase p ON p.id=l.purchase WHERE l.product=? AND p.state IN ('draft','ordered') AND l.qty>l.received LIMIT 1",[$product]),
        'Есть незакрытая закупка готового товара. Проверьте приёмку.');
    cm_require(!q_val("SELECT 1 FROM cm_line l JOIN cm_order o ON o.id=l.sale
        WHERE (l.product=? OR l.id IN (SELECT line FROM cm_package_snapshot WHERE component=?))
        AND (o.state NOT IN ('done','cancelled') OR EXISTS(SELECT 1 FROM cm_return r WHERE r.line=l.id AND r.state NOT IN ('closed','rejected'))) LIMIT 1",[$product,$product]),
        'Сначала завершите открытые заказы и возвраты по этому артикулу.');
    $links=q_all('SELECT * FROM cm_link WHERE product=? ORDER BY id',[$product]);
    if($links){
        cm_require(!q_val("SELECT 1 FROM cm_job j JOIN cm_link l ON l.id=json_extract(j.payload,'$.link')
            WHERE j.kind='stock' AND j.state='running' AND l.product=? LIMIT 1",[$product]),
            'Выполняется отправка остатков. Дождитесь результата и повторите проверку.');
        cm_require(!q_val("SELECT 1 FROM cm_job j JOIN cm_link l ON l.market=json_extract(j.payload,'$.market')
            AND l.shop=json_extract(j.payload,'$.shop') JOIN json_each(j.payload,'$.event.items') e ON l.remote=CAST(json_extract(e.value,'$.remote') AS TEXT)
            WHERE j.kind='order' AND j.state IN ('pending','running','retry','review') AND l.product=? LIMIT 1",[$product]),
            'В очереди есть незавершённый импорт заказа. Сверьте заказ до изменения состава.');
    }
    $old=cm_package_parts($product);
    $oldItems=[];
    foreach($old as $r)$oldItems[$r['component']]=['sku'=>$r['sku'],'units'=>$r['units']];
    cm_require($oldItems!==$items,'Режим и состав уже совпадают. Изменений нет.');
    $parts=[];$available=null;
    foreach($items as $component=>$item){
        cm_require($component!==$product,'Комплект не может входить сам в себя.');
        $part=cm_package_card($component);
        cm_require(!$part['package_version'],'Другой складской комплект не может быть деталью.');
        cm_require($part['sku']===$item['sku'],'Вставьте точный артикул детали из каталога.');
        $free=max(0,$part['qty']-$part['buffer']);
        $capacity=intdiv($free,$item['units']);
        $available=min($available??$capacity,$capacity);
        $parts[]=$part+$item+compact('free','capacity');
    }
    $available??=0;
    return compact('parent','links','old','parts','available');
}
function cm_package_action(array $v,string $actor):array {
    cm_require(is_owner(),'Настроить складской комплект может только владелец.');
    $task=$v['task']??'';
    if(in_array($task,['package_late','package_resolve'],true))return cm_package_review($v,$actor);
    $saved=$_SESSION['cm_package']??[];
    unset($_SESSION['cm_package']);
    if($task==='package_preview'){
        $input=cm_package_input($v);
        $plan=cm_tx(fn()=>cm_package_plan($input));
        $token=cm_id();$digest=hash('sha256',cm_json($plan));
        $_SESSION['cm_package']=compact('input','token','digest','actor')+['expires'=>time()+600];
        return compact('plan','token');
    }
    cm_require($task==='package_apply'&&($v['confirm']??'')==='1','Подтвердите режим учёта и риски передачи остатков.');
    cm_require($saved&&$saved['expires']>time()&&$actor===$saved['actor']&&is_string($v['token']??null)&&hash_equals($saved['token'],$v['token']),
        'Откройте предварительную проверку ещё раз.');
    return cm_tx(function()use($saved,$actor){
        $plan=cm_package_plan($saved['input']);
        cm_require(hash_equals($saved['digest'],hash('sha256',cm_json($plan))),'Данные изменились. Сверьте детали и привязки повторно.');
        $product=$plan['parent']['id'];$sku=$plan['parent']['sku'];$enabled=(int)(bool)$plan['parts'];
        $version=q_ins('cm_package_version',compact('product','sku','actor','enabled')+['changed'=>time()]);
        foreach($plan['parts'] as $part)q_ins('cm_package_item',compact('version')+[
            'component'=>$part['id'],'sku'=>$part['sku'],'units'=>$part['units']]);
        q('INSERT INTO cm_package(product,version) VALUES(?,?) ON CONFLICT(product) DO UPDATE SET version=excluded.version',[$product,$version]);
        cm_package_touch($product);
        $text=$enabled?'Сборка по деталям включена. В продаже '.$plan['available'].' шт.':'Включён отдельный учёт. Готовый остаток равен нулю.';
        cm_log($text,$sku.' · версия №'.$version,$actor);
        return compact('text')+['redirect'=>cm_page('packages').'?sku='.rawurlencode($sku)];
    });
}

// Rebuild the entire delayed order under the SQLite write lock. There is no durable
// bypass in cm_job: a worker can only perform a normal replay.
function cm_package_delayed_plan(int $id):array {
    $job=q_one("SELECT * FROM cm_job WHERE id=? AND kind='order' AND state='review'",[$id]);
    cm_require($job,'Задание изменилось. Вернитесь в очередь.');
    $data=json_decode($job['payload'],true,40,JSON_THROW_ON_ERROR);
    $market=cm_text($data['market']??'');$shop=cm_int($data['shop']??'',0,2147483647);
    $event=$data['event']??[];
    $remote=cm_text($event['id']??'');
    $created=cm_int($event['created']??'',1,4102444800);
    $version=cm_int($event['version']??'',1,4102444800);
    cm_require($job['uniq']==="order:$market:$shop:$remote"&&isset(CM_STATE[$event['state']??''])&&$event['state']!=='cancelled'&&
        !q_val('SELECT 1 FROM cm_order WHERE market=? AND shop=? AND remote=?',[$market,$shop,$remote]),
        'Заказ уже учтён, отменён или не соответствует заданию. Проверьте привязку.');
    $context=cm_inventory_context("$market.$shop");
    $cfg=cm_feed($market,$shop);$since=(int)($cfg['since']??0);
    cm_require(!empty($cfg['order'])&&$since>0&&$since<=time()&&$created>=$since,
        'Импорт заказов отключён или заказ не входит в период учёта этого магазина.');
    $lines=cm_external_lines($market,$shop,$event);
    $delayed=cm_package_delayed($lines,$created);
    cm_require($delayed,'Для этого заказа нет смены состава. Повторите обычную обработку через очередь.');
    $items=[];$needed=[];$total=0;
    foreach($lines as $line){
        $product=$line['product'];
        if(!isset($items[$product])){
            $link=q_one('SELECT * FROM cm_link WHERE product=? AND market=? AND shop=?',[$product,$market,$shop]);
            cm_require($link&&($market==='avito'||$link['warehouse']===$context['location']),
                'Проверьте склад или кампанию в привязке товара.');
            $parts=cm_package_parts($product);
            $items[$product]=compact('product','link','parts')+['sku'=>$line['sku'],'title'=>$line['title'],'qty'=>0];
        }
        $qty=$line['qty'];$items[$product]['qty']+=$qty;
        $total+=$qty*$line['price'];
        $parts=$items[$product]['parts']?:[['component'=>$product,'units'=>1]];
        foreach($parts as $r){
            $c=$r['component'];$needed[$c]=($needed[$c]??0)+$r['units']*$qty;
        }
    }
    $stock=[];
    foreach($needed as $c=>$qty){
        $card=cm_package_card($c);
        cm_require(!$card['package_version'],'Проверьте складской состав деталей.');
        $stock[]=$card+['required'=>$qty,'after'=>$card['qty']-$qty];
    }
    return compact('job','data','market','shop','remote','created','version','context','since','items','delayed','stock','total');
}
function cm_package_review(array $v,string $actor):array {
    cm_require(is_owner(),'Разобрать заказ может только владелец.');
    $saved=$_SESSION['cm_package_late']??[];
    unset($_SESSION['cm_package_late']);
    if($v['task']==='package_late'){
        $id=cm_int($v['id']??'',1,2147483647);
        $late=cm_tx(fn()=>cm_package_delayed_plan($id));
        $token=cm_id();$digest=hash('sha256',cm_json($late));
        $_SESSION['cm_package_late']=compact('actor','token','digest','id')+['expires'=>time()+600];
        return compact('token','late');
    }
    cm_require($v['task']==='package_resolve'&&($v['confirm']??'')==='1'&&$saved&&$actor===$saved['actor']&&$saved['expires']>time()&&
        is_string($v['token']??null)&&hash_equals($saved['token'],$v['token']),'Подтвердите решение после повторной сверки заказа.');
    $reason=cm_text($v['reason']??'',500);
    cm_require(mb_strlen($reason)>=8,'Укажите, как вы сверили фактический состав и расход деталей.');
    return cm_tx(function()use($saved,$actor,$reason){
        $approval=cm_package_delayed_plan($saved['id']);
        cm_require(hash_equals($saved['digest'],hash('sha256',cm_json($approval))),
            'Заказ, остатки, состав, привязка или кабинет изменились. Сверьте заказ заново.');
        ['market'=>$market,'shop'=>$shop,'remote'=>$remote,'data'=>$data,'delayed'=>$delayed]=$approval;
        $accepted=hash('sha256',cm_json([$market,$shop,$data['event'],$delayed]));
        cm_require(cm_replay_order($data,$accepted),'Не удалось повторить импорт. Сверьте настройки магазина.');
        $sale=q_val('SELECT id FROM cm_order WHERE market=? AND shop=? AND remote=?',[$market,$shop,$remote]);
        cm_require($sale&&q("UPDATE cm_job SET state='done',updated=?,error='' WHERE id=? AND state='review'",[time(),$saved['id']])->rowCount()===1,
            'Задание изменилось. Повторите проверку в очереди.');
        $versions=implode(', ',array_map(fn($r)=>$r['sku'].' №'.$r['id'],$delayed));
        cm_log('Подтверждён состав отложенного заказа · '.$reason,
            "Заказ №$sale · $market.$shop · $remote · версия ".$approval['version'].' · задание №'.$saved['id'].' · '.$versions,$actor);
        return ['text'=>'Заказ принят по проверенному составу. Остатки пересчитаны.','redirect'=>cm_page('orders').'?id='.$sale];
    });
}
