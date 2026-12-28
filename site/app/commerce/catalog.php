<?php
if (!defined('AVTOM')) exit;

function cm_tiers(string $spec):array {
    $tiers=[];
    foreach(preg_split('/[\r\n;]+/',trim($spec),-1,PREG_SPLIT_NO_EMPTY) as $line){
        $pair=explode('=',trim($line));
        cm_require(count($pair)===2,'Каждый интервал задайте в формате «цена от = наценка в %».');
        $from=cm_cents($pair[0]); $bp=cm_cents($pair[1],1000000);
        cm_require(!isset($tiers[$from]),'Уберите повторяющиеся пороги наценки.');
        $tiers[$from]=$bp;
    }
    cm_require(isset($tiers[0]),'Первый интервал должен начинаться с нуля.');
    ksort($tiers,SORT_NUMERIC);
    return $tiers;
}
function cm_retail(int $cost,array $tiers):int {
    $bp=0;
    foreach($tiers as $limit=>$pct) { if($cost<$limit) break; $bp=$pct; }
    return $cost+intdiv($cost*$bp+9999,10000);
}
function cm_supplier(array $data):int {
    $name=cm_text($data['name']??'');
    $connector=cm_text($data['connector']??'',64,true);
    cm_require(!$connector||isset(cm_cfg('suppliers',[])[$connector]),'Проверьте код API поставщика.');
    $row=compact('name','connector')+['delay'=>cm_int($data['delay'],0,365),'visible'=>(int)!empty($data['visible']),'tiers'=>cm_json(cm_tiers($data['tiers']))];
    $id=(int)($data['id']??0);
    cm_require(!q_val('SELECT id FROM cm_supplier WHERE name=? AND id<>?',[$name,$id]),'Это название уже занято.');
    if(!$id) return q_ins('cm_supplier',$row);
    cm_require(q_val('SELECT id FROM cm_supplier WHERE id=?',[$id]),'Поставщик не найден.');
    q_upd('cm_supplier',$row,$id);
    return $id;
}
function cm_code($s):string {return mb_strtoupper(cm_text($s,100));}
function cm_offer(int $supplier,array $data):int {
    $sku=cm_code($data['sku']); $brand=cm_code($data['brand']);
    $cost=cm_cents($data['cost']); cm_require($cost>0,'Проверьте закупочную цену.');
    q('INSERT INTO cm_offer(supplier,sku,brand,title,description,cost,qty,days,updated) VALUES(?,?,?,?,?,?,?,?,?)
        ON CONFLICT(supplier,sku,brand) DO UPDATE SET title=excluded.title,description=excluded.description,
        cost=excluded.cost,qty=excluded.qty,days=excluded.days,updated=excluded.updated',
        [$supplier,$sku,$brand,cm_text($data['title'],300),cm_text($data['description']??'',8000,true),$cost,cm_int($data['qty']),cm_int($data['days'],0,365),time()]);
    return (int)q_val('SELECT id FROM cm_offer WHERE supplier=? AND sku=? AND brand=?',[$supplier,$sku,$brand]);
}
function cm_supplier_load(int $supplier,string $sku,string $brand,?array $job=null):int {
    $sku=cm_code($sku);$brand=cm_code($brand);
    cm_conn_read(true);
    $key=q_val('SELECT connector FROM cm_supplier WHERE id=?',[$supplier]);
    $api=cm_cfg('suppliers',[])[$key]??null;
    $read=fn()=>q_one('SELECT * FROM cm_offer WHERE supplier=? AND sku=? AND brand=?',[$supplier,$sku,$brand]);
    $before=$read();
    if($job!==null&&(!$api||!$before||$job['scope']!==cm_supplier_scope($key,$api)
       ||$job['source']!==hash('sha256',cm_json($before))||$before['updated']>time()-cm_supplier_interval($api)))return 0;
    cm_require($api,'У этого поставщика нет подключения. Введите цену вручную.');
    cm_require(!isset($api['mapping'])||isset($api['rest']),'Изменился способ подключения. Проверьте схему поставщика.');
    $r=isset($api['rest'])?cm_supplier_rest_offer($api,$sku,$brand):cm_bridge($api,'offer',compact('sku','brand'));
    cm_require(isset($r['sku'],$r['brand'],$r['title'],$r['cost'],$r['qty'],$r['days'])&&($r['currency']??'')==='RUB'&&cm_code($r['sku'])===$sku&&cm_code($r['brand'])===$brand,
        'Нет точного совпадения бренда, артикула и цены в рублях. Проверьте ответ поставщика.');
    // Never hold a write lock during HTTP. A simultaneous CSV import, edit or rebind wins over a late reply.
    return cm_tx(function()use($supplier,$key,$api,$before,$read,$r){
        cm_conn_read(true);
        cm_require(q_val('SELECT connector FROM cm_supplier WHERE id=?',[$supplier])===$key
            &&(cm_cfg('suppliers',[])[$key]??null)===$api&&$read()===$before,
            'Пока поставщик отвечал, изменились подключение или предложение. Сверьте актуальные условия.');
        $offer=cm_offer($supplier,$r+['description'=>$before['description']??'']);
        cm_vendor_snapshot($offer,$key,$api,$r['attributes']??null);
        return $offer;
    });
}
function cm_public_offers(string $query,string $brand='',?int $offer=null):array {
    $sku=mb_strtoupper(trim($query));
    $brand=mb_strtoupper(trim($brand));
    if($sku===''||mb_strlen($sku)>100||mb_strlen($brand)>100)return [];
    $args=[$sku,time()-cm_cfg('offer_ttl',86400)];
    $where='';
    if($brand!==''){$where.=' AND o.brand=?';$args[]=$brand;}
    if($offer!==null){$where.=' AND o.id=?';$args[]=$offer;}
    $rows=q('SELECT o.id,o.sku,o.brand,o.title,o.qty,o.supplier,o.cost,o.days,s.tiers,s.delay
        FROM cm_offer o JOIN cm_supplier s ON o.supplier=s.id
        WHERE o.sku=? AND o.qty>0 AND o.updated>=? AND s.visible=1'.$where.' ORDER BY o.id',$args);
    $routes=null;$list=[];
    foreach($rows as $row){
        $slot=cm_vendor_slot($row,$routes??=cm_vendor_routes());
        if($slot['eta']>730)continue;
        $row['retail']=cm_retail($row['cost'],json_decode($row['tiers'],true));
        unset($row['cost'],$row['tiers'],$row['delay'],$row['supplier'],$slot['supplier_slot']);
        $list[]=$row+$slot;
        if(count($list)>=100)break;
    }
    usort($list,fn($a,$b)=>[$a['retail'],$a['eta'],$a['id']]<=>[$b['retail'],$b['eta'],$b['id']]);
    return $list;
}
function cm_product_draft(int $offer,bool $withText=true):int {
    return cm_tx(function()use($offer,$withText){
        $o=q_one('SELECT * FROM cm_offer WHERE id=?',[$offer]);
        cm_require($o,'Предложение не найдено.');
        cm_wh_register();
        cm_require(!q_val('SELECT id FROM products WHERE wh_upper(sku)=?',[$o['sku']]),'Артикул уже в каталоге. Откройте существующий товар.');
        $o['title']=cm_text(strip_tags($o['title']),300);
        $brands=q_all('SELECT id FROM brands WHERE wh_upper(name)=? LIMIT 2',[$o['brand']]);
        cm_require(count($brands)<=1,'В каталоге несколько одинаковых названий бренда. Сначала проверьте справочник.');
        $brand=$brands[0]['id']??null;
        if(!$brand) $brand=q_ins('brands',['slug'=>slugify($o['brand']).'-'.substr(cm_id(),0,8),'name'=>$o['brand'],'published'=>0]);
        $product=q_ins('products',['sku'=>$o['sku'],'sku_norm'=>norm_code($o['sku']),'brand_id'=>$brand,'name'=>$o['title'],
            'slug'=>slugify($o['title'].'-'.$o['sku']).'-'.substr(cm_id(),0,6),'description'=>$withText?trim(strip_tags($o['description'])):'','published'=>0,'created_at'=>now(),'updated_at'=>now()]);
        cm_part($product,$offer,1);
        return $product;
    });
}
function cm_part(int $product,int $offer,int $units):void {
    if(!$units) { q('DELETE FROM cm_part WHERE product=? AND offer=?',[$product,$offer]);return; }
    cm_tx(function()use($product,$offer,$units){
    q('INSERT INTO cm_part(product,offer,units) VALUES(?,?,?) ON CONFLICT(product,offer) DO UPDATE SET units=excluded.units',
        [$product,$offer,cm_int($units,1,1000)]);
    // A component changes the basis for all channels. Never fall back to a forgotten manual cost.
    foreach(q_all('SELECT channel,fees FROM cm_price WHERE product=?',[$product]) as $p){
        $fees=json_decode($p['fees'],true);
        if(!empty($fees['cost'])){
            $fees['cost']='';
            cm_fin_store($product,$p['channel'],$fees,'Система','Перешли на закупку из состава');
        }
    }
    });
}
function cm_cost(int $product):array {
    $rows=q_all('SELECT o.*,c.units,s.name FROM cm_part c JOIN cm_offer o ON o.id=c.offer JOIN cm_supplier s ON o.supplier=s.id WHERE c.product=?',[$product]);
    $cost=0;$capacity=null;$stale=false;
    foreach($rows as $p) {
        $cost+=$p['cost']*$p['units'];
        $capacity=min($capacity??PHP_INT_MAX,intdiv($p['qty'],$p['units']));
        $stale=$stale||$p['updated']<time()-cm_cfg('offer_ttl',86400);
    }
    return compact('cost','capacity','stale','rows');
}
function cm_site_offer(int $product):?array {
    return products_all(false,true,[$product],false)[$product]['site_offer']??null;
}
function cm_estimate(int $product,array $input):array {
    $source=cm_cost($product);
    $site=cm_site_offer($product);
    $median=isset($site['median'])?(int)round(100*$site['median']):null;
    $cost=$source['rows']?$source['cost']:cm_cents($input['cost']?:0);
    $price=($input['price']??'')!==''?cm_cents($input['price']):(int)(100*($site['current']??0));
    return cm_margin($cost,$price,$input,$median)+['stale'=>$source['stale']];
}
