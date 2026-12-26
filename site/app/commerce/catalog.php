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
function cm_supplier_load(int $supplier,string $sku,string $brand):int {
    $sku=cm_code($sku);$brand=cm_code($brand);
    $key=q_val('SELECT connector FROM cm_supplier WHERE id=?',[$supplier]);
    $api=cm_cfg('suppliers',[])[$key]??null;
    cm_require($api,'У этого поставщика нет подключения. Введите цену вручную.');
    $r=cm_bridge($api,'offer',compact('sku','brand'));
    cm_require(isset($r['sku'],$r['brand'],$r['title'],$r['cost'],$r['qty'],$r['days'])&&($r['currency']??'')==='RUB'&&cm_code($r['sku'])===$sku&&cm_code($r['brand'])===$brand,
        'Нет точного совпадения бренда, артикула и цены в рублях. Проверьте ответ поставщика.');
    return cm_offer($supplier,$r);
}
function cm_public_offers(string $query):array {
    if(trim($query)===''||mb_strlen($query)>100) return [];
    $rows=q_all('SELECT o.*,s.name,s.tiers,s.delay FROM cm_offer o JOIN cm_supplier s ON o.supplier=s.id
        WHERE o.sku=? AND o.qty>0 AND o.updated>=? AND s.visible=1 LIMIT 100',[mb_strtoupper(trim($query)),time()-cm_cfg('offer_ttl',86400)]);
    foreach($rows as &$row){
        $row['retail']=cm_retail($row['cost'],json_decode($row['tiers'],true));
        $row['eta']=$row['days']+$row['delay'];
        unset($row['cost'],$row['tiers'],$row['delay'],$row['supplier']);
    }
    unset($row);
    usort($rows,fn($a,$b)=>[$a['retail'],$a['eta']]<=>[$b['retail'],$b['eta']]);
    return $rows;
}
function cm_product_draft(int $offer):int {
    return cm_tx(function()use($offer){
        $o=q_one('SELECT * FROM cm_offer WHERE id=?',[$offer]);
        cm_require($o,'Предложение не найдено.');
        cm_require(!q_val('SELECT id FROM products WHERE sku=?',[$o['sku']]),'Артикул уже в каталоге. Откройте существующий товар.');
        $brand=null;
        foreach(q_all('SELECT id,name FROM brands') as $b) if(mb_strtoupper($b['name'])===$o['brand']) $brand=$b['id'];
        if(!$brand) $brand=q_ins('brands',['slug'=>slugify($o['brand']).'-'.substr(cm_id(),0,8),'name'=>$o['brand'],'published'=>0]);
        $product=q_ins('products',['sku'=>$o['sku'],'sku_norm'=>norm_code($o['sku']),'brand_id'=>$brand,'name'=>$o['title'],
            'slug'=>slugify($o['title'].'-'.$o['sku']).'-'.substr(cm_id(),0,6),'description'=>strip_tags($o['description']),'published'=>0,'created_at'=>now(),'updated_at'=>now()]);
        cm_part($product,$offer,1);
        return $product;
    });
}
function cm_part(int $product,int $offer,int $units):void {
    if(!$units) { q('DELETE FROM cm_part WHERE product=? AND offer=?',[$product,$offer]);return; }
    q('INSERT INTO cm_part(product,offer,units) VALUES(?,?,?) ON CONFLICT(product,offer) DO UPDATE SET units=excluded.units',
        [$product,$offer,cm_int($units,1,1000)]);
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
// Round expenses up. The target is a share of the sale price, markup a share of cost.
function cm_margin(int $cost,int $price,array $fees,?int $median=null):array {
    cm_require($cost>0&&$cost<=1000000000&&$price>=0&&$price<=1000000000,'Укажите себестоимость и проверьте цену.');
    $rate=0;
    foreach(['commission','acquiring','tax','other'] as $key) $rate+=cm_cents($fees[$key]??0,10000);
    $fixed=cm_cents($fees['logistics']??0)+cm_cents($fees['packing']??0);
    $target=cm_cents($fees['target']??0,10000);
    $markup=cm_cents($fees['markup']??0,1000000);
    cm_require($rate+$target<10000,'Сумма расходов в процентах и целевой маржи должна быть меньше 100%.');
    $minPrice=intdiv(($cost+$fixed)*10000+(9999-$rate-$target),10000-$rate-$target);
    $recommended=max($minPrice,cm_retail($cost,[0=>$markup]),$median??0);
    if(!$price) $price=$recommended;
    $expenses=$fixed+intdiv($price*$rate+9999,10000);
    $profit=$price-$cost-$expenses;
    $margin=round(100*$profit/$price,2);
    return compact('cost','price','expenses','profit','margin','recommended','minPrice','median');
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
