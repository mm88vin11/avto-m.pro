<?php
if(!defined('AVTOM'))exit;
require_once __DIR__.'/preflight.php';

// This calculation does not issue commands, create a buyer, reserve stock or touch the job queue.
const CM_TRIAL_LIMIT=20;
function cm_trial_input(array $q):array {
    $names=$q['article']??[''];
    $qty=$q['quantity']??[1];
    cm_require(is_array($names)&&is_array($qty)&&array_is_list($names)&&array_is_list($qty)
        &&count($names)===count($qty)&&count($names)>=1&&count($names)<=CM_TRIAL_LIMIT,
        'Проверьте список. За один раз можно проверить до 20 строк.');
    $rows=[];
    foreach($names as $i=>$value){
        $sku=cm_text($value,150,true);
        $rows[]=['sku'=>$sku,'quantity'=>$sku===''?1:cm_int($qty[$i],1,99)];
    }
    return $rows;
}
function cm_trial_snapshot(array $rows):array {
    cm_require(is_owner(),'Пробная продажа доступна владельцу.');
    // A single deferred read transaction keeps the stock and all linked versions consistent.
    $db=db();$opened=!$db->inTransaction();
    if($opened)$db->beginTransaction();
    try{
        $result=cm_trial_model($rows);
        if($opened)$db->commit();
        return $result;
    }catch(Throwable $e){
        if($opened&&$db->inTransaction())$db->rollBack();
        throw $e;
    }
}
function cm_trial_model(array $rows):array {
    cm_require(is_owner()&&$rows&&count($rows)<=CM_TRIAL_LIMIT,'Проверьте права и список товаров.');
    $items=[];
    foreach($rows as $row){
        $sku=cm_text($row['sku']??null,150,true);
        if($sku==='')continue;
        $matching=q_all('SELECT id FROM products WHERE sku=? LIMIT 2',[$sku]);
        cm_require(count($matching)===1,$matching?'Несколько товаров с артикулом «'.$sku.'». Проверьте карточки.':
            'Не найден артикул «'.$sku.'». Скопируйте внутренний артикул из раздела «Товары».');
        $id=(int)$matching[0]['id'];
        $items[$id]=($items[$id]??0)+cm_int($row['quantity']??null,1,99);
        cm_require($items[$id]<=99,'По артикулу «'.$sku.'» можно проверить до 99 штук за заказ.');
    }
    cm_require($items,'Введите внутренний артикул товара.');
    $visible=products_all(false,true,array_keys($items),false);
    $needed=[];$issues=[];$lines=[];$sum=0;$priced=true;
    foreach($items as $id=>$count){
        $stock=q_one('SELECT p.sku,p.name,s.price,s.product,s.package_version FROM products p
            LEFT JOIN cm_sale_stock s ON s.product=p.id WHERE p.id=?',[$id]);
        $sku=$stock['sku'];
        $page=cm_page('stock').'?sku='.rawurlencode($sku);
        if(!$stock['product'])$issues[]=['Для «'.$sku.'» не задан остаток.',$page,'Указать остаток'];
        if(empty($visible[$id]['published']))$issues[]=['«'.$sku.'» скрыт на витрине. Проверьте товар и категорию.', '/admin/products/'.$id,'Проверить товар'];
        $price=$stock['price']??(int)round(100*($visible[$id]['site_offer']['current']??0));
        if($price>0)$sum+=$price*$count;
        else{$priced=false;$issues[]=['У «'.$sku.'» нет цены для покупки.',$page,'Проверить цену'];}
        $parts=cm_package_parts($id);
        if($parts)foreach($parts as $part){
            $key=$part['component'];
            $needed[$key]=($needed[$key]??0)+$part['units']*$count;
        }else $needed[$id]=($needed[$id]??0)+$count;
        $lines[]=['title'=>$stock['name'],'kit'=>(bool)$parts]+compact('sku','price','count');
    }
    if($sum>1000000000)$issues[]=['Сумма превышает 10 млн ₽. Разделите покупку на несколько заказов.',null,null];
    if(!$priced)$sum=null;
    // Only integer primary keys taken from SQLite are interpolated into the set clauses.
    $ids=implode(',',array_map('intval',array_keys($needed)));
    $physical=[];$stockOK=true;
    foreach(q_all("SELECT p.id,p.sku,s.qty,s.buffer FROM products p LEFT JOIN cm_stock s ON s.product=p.id
            WHERE p.id IN ($ids) ORDER BY p.sku") as $p){
        $id=$p['id'];$use=$needed[$id];
        $before=$p['qty']===null?null:max(0,$p['qty']-$p['buffer']);
        $missing=max(0,$use-($before??0));
        if($missing){
            $stockOK=false;
            if($before!==null)$issues[]=['Не хватает '.$missing.' шт. «'.$p['sku'].'». Учтены все комплекты и страховой запас.',
                cm_page('stock').'?sku='.rawurlencode($p['sku']),'Открыть остаток'];
        }
        $physical[$id]=$p+compact('before','use','missing')+['type'=>'Деталь','after'=>$missing?null:$before-$use];
    }
    cm_require(count($physical)===count($needed),'Состав изменился. Сверьте комплект.');
    $kits=[];
    $parts=q("SELECT a.product,a.component,a.units,p.sku,c.qty,c.buffer
        FROM cm_package_parts a JOIN products p ON p.id=a.product LEFT JOIN cm_stock c ON c.product=a.component
        WHERE a.product IN (SELECT product FROM cm_package_parts WHERE component IN ($ids))
        ORDER BY p.sku,a.product,a.component");
    foreach($parts as $r){
        $id=$r['product'];$p=$r['component'];
        $free=max(0,($r['qty']??0)-($r['buffer']??0));$units=$r['units'];
        $kits[$id]??=['sku'=>$r['sku'],'id'=>$id,'type'=>'Комплект','before'=>PHP_INT_MAX,'after'=>PHP_INT_MAX];
        $kits[$id]['before']=min($kits[$id]['before'],intdiv($free,$units));
        $kits[$id]['after']=min($kits[$id]['after'],intdiv(max(0,$free-($needed[$p]??0)),$units));
    }
    $changes=$physical+$kits;
    if(!$stockOK){
        // A blocked basket never reserves a partial quantity, even for lines in stock.
        foreach($changes as &$item)$item['after']=null;
        unset($item);
    }
    foreach($changes as &$item)$item['selected']=isset($items[$item['id']]);
    unset($item);
    $all=implode(',',array_map('intval',array_keys($changes)));
    $channels=cm_wh_channels();$destinations=[];$unlinked=$items;
    $net=cm_cfg('network')===true&&!cm_cfg('network_lock');
    $worker=cm_worker_health();
    $online=cm_cfg('storefront')===true;
    $cache=[];$checked=[];
    foreach(q("SELECT l.* FROM cm_link l WHERE l.product IN ($all) ORDER BY market,shop,id") as $l){
        $id=$l['product'];$article=$changes[$id];
        unset($unlinked[$id]);
        $channel=$l['market'].'.'.$l['shop'];
        if(!isset($cache[$channel])){
            $ctx=cm_stock_guard_context($channel);
            $problems=$ctx&&$ctx['enabled']?cm_conn_seller($l['market'],$l['shop'],['stock']):[];
            $stream=$ctx?cm_stock_stream_check($channel,$ctx,60)['reason']:'';
            $cache[$channel]=compact('ctx','problems','stream');
        }
        ['ctx'=>$ctx,'problems'=>$problems,'stream'=>$stream]=$cache[$channel];
        $url=cm_page('connections').'?section=channels&key='.rawurlencode($channel);
        $inventory=cm_page('inventory').'?channel='.rawurlencode($channel).'&sku='.rawurlencode($article['sku']);
        $state='check';$label='Проверить магазин';
        if(!$l['enabled']){
            $state='off';$note='Передача по товару выключена';$url=cm_page('stock').'?sku='.rawurlencode($article['sku']);$label='Привязки';
        }elseif(!isset($channels[$channel])){
            $note='Магазин не найден';$url=cm_page('connections').'?section=channels';
        }elseif(!$ctx)$note='Проверьте подключение и склад';
        elseif(!$ctx['enabled']){$state='off';$note='Передача по магазину выключена';}
        elseif(!cm_stock_guard_scope($l,$ctx)){$note='Склад привязки отличается';$url=$inventory;$label='Сверить склад';}
        elseif($problems)$note=$problems[0];
        elseif($l['market']==='ym'&&cm_inventory_route_stamp($l)==='unverified'){
            $note='Склад Маркета требует подтверждения';$url=$inventory;$label='Открыть сверку';
        }elseif(cm_stock_guard_token($l,$ctx)===''){
            $note='Проверьте привязку к кабинету';$url=cm_stock_guard_url(['channel'=>$channel]);$label='Сверить кабинет';
        }else{
            if(!array_key_exists($id,$checked)){
                try{cm_stock_guard_allow($id,$article['after']??0);$checked[$id]='';}
                catch(DomainException $e){$checked[$id]=$e->getMessage();}
            }
            if($checked[$id]!==''){$note=$checked[$id];$url=cm_stock_guard_url(['sku'=>$article['sku']]);$label='Проверить защиту';}
            elseif($stream!==''){$note=$stream;$url=cm_page('jobs');$label='Проверить обмен';}
            elseif(cm_stock_job_wait($l['id'])){$note='Площадка попросила подождать';$url=cm_page('jobs');$label='Уточнить время';}
            else{$state='linked';$note='Привязка проверена локально';$url=$inventory;$label='К остаткам';}
        }
        $destinations[]=['sku'=>$article['sku'],'shop'=>$channels[$channel]??$channel,'value'=>$article['after']]+compact('state','note','url','label');
    }
    $absent=array_map(static fn($id)=>$changes[$id]['sku'],array_keys($unlinked));
    $health=['health'=>$worker['health'],'title'=>$worker['title']];
    return compact('lines','changes','issues','sum','stockOK','destinations','absent','net','health','online');
}
