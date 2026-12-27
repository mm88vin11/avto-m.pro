<?php
if(!defined('AVTOM'))exit;

const CM_POINT_MAX_AGE=259200;
const CM_POINT_SELECTION_TTL=600;

function cm_carrier_account(array $g):string {
    $driver=$g['driver']??'bridge';
    $id=match($driver){
        'cdek-v2','ozon-delivery'=>$g['client']??'',
        'yandex-express'=>$g['token']??'',
        default=>$g['url']??''
    };
    return hash('sha256',cm_json([$driver,$id]));
}
function cm_point_account(array $g):string {
    return hash('sha256',cm_json([cm_carrier_account($g),$g['shipment_method_id']??null]));
}
function cm_points_config(string $route):array {
    $g=cm_cfg('delivery',[])[$route]??[];
    cm_require(!empty($g['dynamic_points'])&&!empty($g['enabled'])&&cm_cfg('network')===true
        &&in_array($g['driver']??null,CM_SHIPPING_RATES,true),'Включите выбор ПВЗ и сетевые подключения.');
    cm_conn_required($g,['client','secret']);
    if($g['driver']==='cdek-v2')cm_cdek_config($g);
    else cm_int($g['shipment_method_id']??0,1,99999999999);
    return $g;
}
function cm_points_active(string $route,array $g):?string {
    return q_val('SELECT active FROM cm_point_sync WHERE route=? AND account=? AND completed>=?',
        [$route,cm_point_account($g),time()-CM_POINT_MAX_AGE])?:null;
}
function cm_points_enqueue(string $route,string $generation,int $page):void {
    cm_queue('delivery_points',"points:$generation:$page",compact('route','generation','page'));
}
function cm_points_start(string $route,bool $automatic=false):void {
    cm_tx(function()use($route,$automatic){
        cm_conn_read(true);
        $g=cm_points_config($route);$account=cm_point_account($g);
        $prior=q_one('SELECT * FROM cm_point_sync WHERE route=?',[$route]);
        if($automatic&&(!$prior||$prior['loading']||$prior['completed']>time()-86400||$prior['account']!==$account))return;
        if($prior&&$prior['account']===$account&&$prior['loading']){
            $job=q_val("SELECT state FROM cm_job WHERE uniq=?",['points:'.$prior['loading'].':'.$prior['page']]);
            cm_require(!in_array($job,['pending','retry','running'],true),'Список уже загружается. Обновите страницу после обработки очереди.');
        }
        if($prior&&$prior['loading'])q('DELETE FROM cm_point WHERE generation=?',[$prior['loading']]);
        if($prior&&$prior['account']!==$account)q('DELETE FROM cm_point WHERE generation=?',[$prior['active']]);
        $loading=cm_id();
        q('INSERT INTO cm_point_sync(route,account,loading,updated) VALUES(?,?,?,?)
           ON CONFLICT(route) DO UPDATE SET active=CASE WHEN account=excluded.account THEN active END,
           completed=CASE WHEN account=excluded.account THEN completed END,account=excluded.account,
           loading=excluded.loading,page=0,cursor=NULL,updated=excluded.updated',[$route,$account,$loading,time()]);
        cm_points_enqueue($route,$loading,0);
    });
}
function cm_points_cycle():void {
    if(cm_cfg('network')!==true)return;
    // A first download is always initiated by the owner.
    foreach(q_all('SELECT route FROM cm_point_sync WHERE loading IS NULL AND completed<?',[time()-86400]) as $row){
        try{cm_points_start($row['route'],true);}catch(DomainException){continue;}
    }
}
function cm_point_text(string $text):string {
    return trim(preg_replace('/[^\p{L}\d]+/u',' ',str_replace('ё','е',mb_strtolower($text))));
}
function cm_point_address($address):string {
    $address=cm_address($address);
    cm_require(!preg_match('/[\r\n]/u',$address),'Проверьте адрес ПВЗ у перевозчика.');
    return $address;
}
function cm_active_ozon_points(array $headers,array $ids):array {
    if(!$ids)return [];
    $r=cm_http('POST',CM_OZON_DELIVERY.'v1/delivery-point/info',$headers,['delivery_point_ids'=>array_values($ids)]);
    cm_require(is_array($r['delivery_points']??null),'Ozon не вернул адреса пунктов выдачи.');
    $out=[];$requested=array_fill_keys($ids,true);
    foreach($r['delivery_points'] as $point){
        $id=cm_int($point['delivery_point_id']??0,1,99999999999);
        cm_require(isset($requested[$id]),'Ozon вернул другой пункт выдачи.');
        unset($requested[$id]);
        if(($point['is_active']??null)===true&&($point['type']??null)==='pvz')$out[$id]=cm_point_address($point['full_address']??'');
    }
    cm_require(!$requested,'Ozon вернул неполный список адресов. Обновите справочник позже.');
    return $out;
}
function cm_points_page(array $g,array $s):array {
    $headers=cm_shipping_headers($g,'points');$page=$s['page'];
    if($g['driver']==='cdek-v2'){
        $url=CM_CDEK.'deliverypoints?country_code=RU&type=PVZ&is_handout=true&size=100&page='.$page;
        $rows=cm_http('GET',$url,$headers);
        cm_require(array_is_list($rows)&&count($rows)<=100,'СДЭК вернул неверный формат списка ПВЗ.');
        $points=[];
        foreach($rows as $row){
            $loc=$row['location']??[];
            // The official SDK filters by is_handout but the DTO may omit that flag.
            if(($row['type']??'')!=='PVZ'||($loc['country_code']??'')!=='RU'||($row['is_handout']??true)!==true)continue;
            $id=cm_cdek_point($row['code']??'');
            $address=cm_point_address($loc['address_full']??'');
            $points[$id]=[$address,cm_point_text($id.' '.($loc['postal_code']??'').' '.$address)];
        }
        return [$points,count($rows)===100?(string)($page+1):null];
    }
    $pagination=['limit'=>500];
    if($s['cursor']!==null)$pagination['cursor']=$s['cursor'];
    $r=cm_http('POST',CM_OZON_DELIVERY.'v1/delivery-point/list',$headers,compact('pagination'));
    $rows=$r['delivery_points']??null;
    cm_require(is_array($rows)&&array_is_list($rows)&&count($rows)<=500,'Ozon не вернул список ПВЗ.');
    $ids=[];
    foreach($rows as $row){
        if(!in_array((int)$g['shipment_method_id'],$row['shipment_method_ids']??[],true))continue;
        $ids[]=cm_int($row['delivery_point_id']??0,1,99999999999);
    }
    $points=[];
    foreach(cm_active_ozon_points($headers,$ids) as $id=>$address)
        $points[$id]=[$address,cm_point_text($id.' '.$address)];
    $cursor=$r['next_cursor']??null;
    if($cursor==='')$cursor=null;
    cm_require($cursor===null||(is_string($cursor)&&strlen($cursor)<=2048&&$cursor!==$s['cursor']),'Ozon повторил страницу справочника.');
    return [$points,$cursor];
}
function cm_points_sync(array $data):void {
    ['route'=>$route,'generation'=>$generation,'page'=>$page]=$data;
    $s=q_one('SELECT * FROM cm_point_sync WHERE route=? AND loading=? AND page=?',[$route,$generation,$page]);
    if(!$s)return;
    $g=cm_points_config($route);
    cm_require($s['account']===cm_point_account($g)&&$page<2000,'Метод доставки изменился или превышен лимит страниц. Начните загрузку заново.');
    [$points,$next]=cm_points_page($g,$s);
    cm_tx(function()use($route,$s,$points,$next,$generation,$page){
        cm_conn_read(true);
        if(q_one('SELECT * FROM cm_point_sync WHERE route=?',[$route])!==$s)return;
        cm_require(cm_point_account(cm_points_config($route))===$s['account'],'Подключение изменилось. Начните загрузку заново.');
        $added=0;
        foreach($points as $code=>[$address,$search])
            $added+=q('INSERT INTO cm_point(generation,code,address,search) VALUES(?,?,?,?) ON CONFLICT DO NOTHING',[$generation,$code,$address,$search])->rowCount();
        if($next!==null){
            cm_require(!$points||$added>0,'Служба повторила страницу ПВЗ. Проверьте подключение.');
            q('UPDATE cm_point_sync SET page=page+1,cursor=?,updated=? WHERE route=?',[$next,time(),$route]);
            cm_points_enqueue($route,$generation,$page+1);
            return;
        }
        cm_require(q_val('SELECT 1 FROM cm_point WHERE generation=? LIMIT 1',[$generation]),'У перевозчика нет доступных ПВЗ. Проверьте договор и метод отгрузки.');
        q('UPDATE cm_point_sync SET active=loading,loading=NULL,cursor=NULL,completed=?,updated=? WHERE route=?',[time(),time(),$route]);
        q('DELETE FROM cm_point WHERE generation=?',[$s['active']]);
    });
}
function cm_points_action(array $v,string $actor):array {
    cm_require(is_owner(),'Проверку справочника ПВЗ и размеров выполняет владелец.');
    $route=cm_text($v['route']??'',64);
    cm_require(!empty(cm_conn_routes(cm_effective_config())[$route]['dynamic_points']),'Проверьте способ доставки.');
    if($v['task']==='points_refresh'){
        cm_require(cm_conn_tick($v,'checked'),'Подтвердите загрузку адресов перевозчика.');
        cm_points_start($route);
        $text='Загрузка ПВЗ поставлена в очередь. Проверьте результат после её обработки.';
    }else{
        cm_require($v['task']==='points_sizes','Неизвестное действие с ПВЗ.');
        $lines=preg_split('/\R/u',cm_text($v['sizes']??'',25000));
        cm_require(count($lines)<=250,'Сохраните не более 250 артикулов за раз.');
        $text=cm_tx(function()use($lines){
            $seen=[];
            foreach($lines as $i=>$line){
                if(trim($line)==='')continue;
                try{
                    $cells=array_map('trim',explode(';',$line));
                    cm_require(count($cells)===5,'Укажите артикул, вес и три размера через точку с запятой.');
                    [$sku,$w,$l,$b,$h]=$cells;$product=cm_product($sku);
                    cm_require(!isset($seen[$product]),'Артикул повторяется.');
                    $seen[$product]=true;
                    q('INSERT INTO cm_parcel_size(product,weight,length,width,height,updated) VALUES(?,?,?,?,?,?)
                        ON CONFLICT(product) DO UPDATE SET weight=excluded.weight,length=excluded.length,width=excluded.width,height=excluded.height,updated=excluded.updated',
                        [$product,cm_int($w,1,100000),cm_int($l,1,500),cm_int($b,1,500),cm_int($h,1,500),time()]);
                }catch(DomainException $e){throw new DomainException('Строка '.($i+1).'. '.$e->getMessage());}
            }
            cm_require($seen,'Добавьте хотя бы один товар.');
            return 'Размеры сохранены. Артикулов обновлено — '.count($seen).'.';
        });
    }
    cm_log('Настройки ПВЗ',$route.' · '.$text,$actor);
    return compact('text');
}

function cm_points_search(int $customer,string $route,string $query):array {
    unset($_SESSION['cm_points']);
    $g=cm_points_config($route);
    $active=cm_points_active($route,$g);
    cm_require($active,'Список ПВЗ обновляется. Попробуйте позже или выберите другой способ получения.');
    $query=cm_point_text(cm_text($query,100));
    cm_require(mb_strlen($query)>=3,'Введите город и улицу, индекс или код пункта выдачи.');
    $words=explode(' ',$query);
    cm_require(count($words)<=10,'Сократите адрес для поиска до десяти слов.');
    $filter=implode(' AND ',array_fill(0,count($words),'instr(search,?)>0'));
    $rows=q_all("SELECT code,address FROM cm_point WHERE generation=? AND $filter ORDER BY address,code LIMIT 51",[$active,...$words]);
    cm_require($rows,'Пункты не найдены. Уточните город или улицу, попробуйте без номера дома.');
    $choices=[];
    foreach(array_slice($rows,0,50) as $row)$choices[cm_id()]=$row;
    return $_SESSION['cm_points']=compact('customer','route','choices','query')+['expire'=>time()+CM_POINT_SELECTION_TTL,
        'account'=>cm_point_account($g),'more'=>count($rows)>50];
}
function cm_point_choice(int $customer,string $route,array $in,array $g):array {
    $results=$_SESSION['cm_points']??[];
    $key=cm_text($in['point_choice']??'',64,true);
    $row=$results['choices'][$key]??[];
    cm_require($row&&$results['route']===$route&&$results['customer']===$customer&&$results['account']===cm_point_account($g)
        &&$results['query']===cm_point_text(cm_text($in['point_query']??'',100,true))&&$results['expire']>=time(),
        'Найдите и выберите пункт выдачи заново. Результаты действуют 10 минут.');
    $address=q_val('SELECT address FROM cm_point WHERE generation=? AND code=?',[cm_points_active($route,$g),$row['code']]);
    cm_require($address===$row['address'],'Список пунктов изменился. Выберите ПВЗ ещё раз.');
    return $row+['expire'=>$results['expire']];
}
// Conservative single stack. A one-unit height is added for every unit.
// Each SKU is measured in its individual protective packaging.
function cm_point_package(array $lines,array $g):array {
    $pad=cm_int($g['padding']??'',0,50)*2;
    $weight=cm_int($g['tare']??'',1,50000);
    $length=0;$width=0;$height=0;$weights=[];
    foreach($lines as $line){
        $size=q_one('SELECT * FROM cm_parcel_size WHERE product=?',[$line['product']]);
        cm_require($size,'Для артикула '.$line['sku'].' нет размеров упаковки. Выберите другой способ получения или обратитесь в магазин.');
        $qty=cm_int($line['qty'],1,99);
        $length=max($length,cm_int($size['length'],1,500));$width=max($width,cm_int($size['width'],1,500));
        $height+=cm_int($size['height'],1,500)*$qty;$weight+=cm_int($size['weight'],1,100000)*$qty;
        $weights[$line['product']]=$size['weight'];
    }
    $length+=$pad;$width+=$pad;$height+=$pad;
    cm_require($weights&&max($length,$width,$height)<=500&&$weight<=100000,
        'Заказ не помещается в одну посылку. Разделите его или выберите другой способ получения.');
    return compact('weight','length','width','height','weights');
}
function cm_point_confirm_ozon(array $headers,array $post,string $code,string $expected):string {
    $id=(int)$code;
    $destination=cm_active_ozon_points($headers,[$id])[$id]??'';
    cm_require($destination!==''&&$destination===$expected,'Выбранный пункт Ozon изменился или закрыт. Проверьте адрес.');
    $method=$post['shipment_method_id'];unset($post['shipment_method_id']);
    $body=['delivery_point_ids'=>[$id],'shipment_method_id'=>$method,'postings'=>[$post]];
    $rows=cm_http('POST',CM_OZON_DELIVERY.'v1/delivery-point/check-availability',$headers,$body)['results']??[];
    cm_require(is_array($rows)&&array_is_list($rows)&&count($rows)===1&&($rows[0]['request_id']??null)===$post['request_id']&&($rows[0]['delivery_point_id']??null)===$id
        &&empty($rows[0]['error']),'Ozon не подтвердил доступность выбранного ПВЗ для этой посылки.');
    return $destination;
}
function cm_point_verify_only(array $g,array $point):void {
    $headers=cm_shipping_headers($g,'points');$code=$point['code'];
    if($g['driver']==='ozon-delivery')$address=cm_active_ozon_points($headers,[(int)$code])[$code]??null;
    else{
        $rows=cm_http('GET',CM_CDEK.'deliverypoints?code='.rawurlencode($code).'&is_handout=true',$headers);
        $r=$rows[0]??[];
        cm_require(count($rows)===1&&($r['code']??null)===$code&&($r['type']??null)==='PVZ'&&($r['is_handout']??true)===true
            &&($r['location']['country_code']??null)==='RU','СДЭК не подтвердил доступность выбранного пункта выдачи.');
        $address=$r['location']['address_full']??null;
    }
    cm_require($address===$point['address'],'Адрес пункта изменился. Выберите ПВЗ заново.');
}
// The checkout does not expose account settings, merchant limits or raw service errors.
function cm_point_offer(array $g,array $point,?array $context):?array {
    $service=$g['driver']==='cdek-v2'?'СДЭК':'Ozon';
    try{
        if($context)return cm_shipping_plan($context);
        cm_point_verify_only($g,$point);
        return null;
    }catch(CmTransient){
        throw new DomainException("Сервис $service временно недоступен. Повторите проверку позже или выберите другой способ получения.");
    }catch(DomainException){
        throw new DomainException("Сервис $service не подтвердил доставку в этот пункт. Выберите другой ПВЗ или способ получения.");
    }
}
function cm_point_rate(int $customer,array $q,array $in,array $g,array $point,?array $verified):array {
    $auto=!empty($g['auto_rate']);$driver=$g['driver'];
    $package=$auto?cm_point_package($q['lines'],$g):[];
    $fingerprint=hash('sha256',cm_json([$customer,$q,$point,$package,$g]));
    $details=$point+['carrier'=>cm_point_account($g),'package'=>$package,'auto'=>$auto,'term'=>''];
    if($verified!==null){
        // The repeat quote was fetched immediately before entering the writer
        // transaction. Validate all inputs again without holding a lock over HTTP.
        $old=json_decode($verified['point_details']??'',true);
        cm_require(($old['fingerprint']??'')===$fingerprint,'Корзина или условия доставки изменились. Проверьте заказ заново.');
        return $verified;
    }
    cm_require(!db()->inTransaction(),'Повторите расчёт доставки вне операции записи.');
    if(!$auto){
        cm_point_offer($g,$point,null);
    }else{
        cm_require($q['total']>$q['freight'],'Для перевозчика нужна положительная стоимость товаров. Уменьшите списание бонусов.');
        $lines=$q['lines'];
        foreach($lines as &$l)$l['id']=$l['product'];
        unset($l);
        $p=$package+['recipient'=>$q['recipient'],'phone'=>$q['phone'],'email'=>'','item_weights'=>cm_json($package['weights'])];
        if($driver==='ozon-delivery'){
            cm_require(cm_conn_tick($in,'ozon_check'),'Подтвердите проверку номера телефона в Ozon Доставке.');
            $p['email']=q_val('SELECT email FROM cm_customer WHERE id=? AND verified=1',[$customer]);
        }
        $ctx=compact('p','lines','driver')+['id'=>1,'o'=>$q,'api'=>$g,'point'=>$point['code'],'ref'=>'','destination'=>$point['address']];
        $plan=cm_point_offer($g,$point,$ctx);
        cm_require($plan['destination']===$point['address'],'Перевозчик изменил адрес пункта выдачи. Выберите ПВЗ заново.');
        $q['total']+=$plan['price']-$q['freight'];$q['freight']=$plan['price'];
        $details['term']=$plan['term'];
    }
    cm_require($point['expire']>=time(),'Срок выбора ПВЗ истёк. Обновите список и проверьте заказ.');
    $q['point_details']=cm_json($details+compact('fingerprint'));
    return $q;
}
