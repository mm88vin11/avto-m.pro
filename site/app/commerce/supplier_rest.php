<?php
if(!defined('AVTOM'))exit;

// The transport is owned by the private server config. The owner can describe the response only.
const CM_SUPPLIER_FIELDS=['sku'=>'Артикул','brand'=>'Бренд','title'=>'Название','cost'=>'Закупочная цена',
    'currency'=>'Валюта','qty'=>'Остаток в штуках','days'=>'Срок поставки','description'=>'Описание','attributes'=>'Характеристики'];
const CM_SUPPLIER_COST=['rub'=>'Рубли','kop'=>'Копейки'];
const CM_SUPPLIER_LEAD=['days'=>'Дни','hours'=>'Часы'];
function cm_supplier_basis(array $api):string {
    return hash('sha256',cm_json([$api['url']??null,$api['rest']??null]));
}
function cm_supplier_scope(string $key,array $api):string {
    return hash('sha256',cm_json([$key,cm_supplier_basis($api),$api['mapping']??null,$api['mapping_revision']??null,$api['token']??'']));
}
function cm_supplier_interval(array $api):int {
    return max(300,(int)cm_cfg('supplier_interval',3600),(int)($api['mapping']['interval']??0));
}
function cm_supplier_mapping_config(array $api):array {
    $base=$api['rest']??null;
    cm_require(is_array($base),'Нужна схема прямого REST API в закрытых настройках.');
    $map=$api['mapping']??null;
    if($map===null)return $base;
    cm_require(is_array($map)&&($map['basis']??null)===cm_supplier_basis($api),
        'Изменились серверные настройки поставщика. Проверьте поля ответа заново.');
    cm_require(isset(CM_SUPPLIER_COST[$map['cost_unit']],CM_SUPPLIER_LEAD[$map['lead_unit']])
        &&is_array($map['fields'])&&is_array($map['rows']),'Проверьте единицы измерения и поля ответа.');
    cm_int($map['interval'],0,2592000);
    $column=cm_text($map['warehouse_column'],100,true);
    $warehouse=cm_text($map['warehouse'],100,true);
    cm_require(($column==='')===($warehouse===''),'Укажите и название поля склада, и его точное значение.');
    $columns=array_values($map['fields']);
    if($column!==''){
        cm_require(preg_match('/^[\p{L}_][\p{L}\p{N}_. -]{0,99}$/uD',$column),'Проверьте название поля склада.');
        $columns[]=$column;
    }
    cm_require(count($columns)===count(array_unique($columns)),'Выберите разные поля для каждого значения.');
    return ['fields'=>$map['fields'],'rows'=>$map['rows'],'warehouse_column'=>$column,'warehouse'=>$warehouse,
        'cost_unit'=>$map['cost_unit'],'lead_unit'=>$map['lead_unit']]+$base;
}
function cm_supplier_parse(array $rest,array $response,string $sku,string $brand):array {
    $rows=$response;
    foreach($rest['rows'] as $key){
        cm_require(is_array($rows)&&isset($rows[$key]),'В ответе нет указанного пути к предложениям.');
        $rows=$rows[$key];
    }
    cm_require(is_array($rows)&&$rows&&count($rows)<=1000,'Проверьте путь к предложениям. Допустимо от 1 до 1 000 строк.');
    if(!array_is_list($rows))$rows=[$rows];
    $fields=$rest['fields'];
    $column=$rest['warehouse_column']??'';
    $match=null;
    foreach($rows as $row){
        if(!is_array($row))continue;
        if($column!==''){
            $value=$row[$column]??null;
            if(!(is_string($value)||is_int($value))||(string)$value!==$rest['warehouse'])continue;
        }
        $a=$row[$fields['sku']]??null;
        $b=$row[$fields['brand']]??null;
        if(!(is_string($a)||is_int($a))||!(is_string($b)||is_int($b)))continue;
        if(mb_strtoupper(trim((string)$a))!==$sku||mb_strtoupper(trim((string)$b))!==$brand)continue;
        cm_require($match===null,'Нашлось несколько точных предложений. Укажите один склад или уточните условия у поставщика.');
        $match=$row;
    }
    cm_require($match!==null,'Нет точного совпадения артикула и бренда. Проверьте поля, регистр склада и начальные нули.');
    $data=compact('sku','brand');
    foreach($fields as $target=>$field){
        $value=$match[$field]??null;
        if($target==='attributes'){
            $attrs=cm_vendor_attributes($value);
            if($attrs)$data[$target]=$attrs;
            continue;
        }
        if($target==='description'&&$value===null)continue;
        cm_require(is_scalar($value)&&!is_bool($value),'Нет подходящего значения в поле «'.CM_SUPPLIER_FIELDS[$target].'».');
        if($target!=='sku'&&$target!=='brand')$data[$target]=$value;
    }
    cm_require($data['currency']==='RUB','В поле валюты нужен код RUB. Пересчёт курсов не выполняется.');
    $data['title']=cm_text($data['title'],300);
    if(isset($data['description']))$data['description']=cm_text($data['description'],8000,true);
    try{
        $cost=($rest['cost_unit']??'rub')==='kop'?cm_int($data['cost'],1,1000000000):cm_cents($data['cost']);
        cm_require($cost>0,'Цена должна быть положительной.');
        $data['cost']=cm_decimal($cost);
    }catch(DomainException $e){throw new DomainException('Проверьте закупочную цену и единицу измерения. '. $e->getMessage());}
    try{$data['qty']=cm_int($data['qty']);}
    catch(DomainException $e){throw new DomainException('Нужен целый неотрицательный остаток в штуках до 1 000 000.');}
    $hours=($rest['lead_unit']??'days')==='hours';
    try{$lead=cm_int($data['days'],0,$hours?8760:365);}
    catch(DomainException $e){throw new DomainException('Проверьте срок поставки. Нужны целые '.($hours?'часы от 0 до 8 760.':'дни от 0 до 365.'));}
    $data['days']=$hours?intdiv($lead+23,24):$lead;
    return $data;
}

// Exclude disabled sources before limiting the queue. Only the 30 oldest eligible offers enter one cycle.
function cm_supplier_schedule():void {
    $ready=[];
    foreach(cm_cfg('suppliers',[]) as $key=>$api){
        if(!is_array($api)||empty($api['token'])||!cm_conn_adapter($api))continue;
        try{
            if(isset($api['rest'])||isset($api['mapping']))cm_supplier_rest_config($api);
            $scope=cm_supplier_scope((string)$key,$api);
            $rows=q_all("SELECT o.* FROM cm_offer o JOIN cm_supplier s ON o.supplier=s.id
                WHERE s.connector=? AND o.updated<=? AND NOT EXISTS
                (SELECT 1 FROM cm_job j WHERE j.uniq='supplier:'||o.id||':'||o.updated||':'||? AND j.state<>'skipped')
                ORDER BY o.updated,o.id LIMIT 30",[$key,time()-cm_supplier_interval($api),$scope]);
            foreach($rows as $row)$ready[]=[$row,$scope];
        }catch(DomainException $e){continue;}
    }
    usort($ready,fn($a,$b)=>[$a[0]['updated'],$a[0]['id']]<=>[$b[0]['updated'],$b[0]['id']]);
    foreach(array_slice($ready,0,30) as [$row,$scope]){
        $uniq="supplier:{$row['id']}:{$row['updated']}:$scope";
        $payload=cm_json(['supplier'=>$row['supplier'],'sku'=>$row['sku'],'brand'=>$row['brand'],
            'source'=>hash('sha256',cm_json($row)),'scope'=>$scope]);
        $now=time();
        q("INSERT INTO cm_job(kind,uniq,payload,state,next,created,updated) VALUES('supplier',?,?,'pending',?,?,?)
          ON CONFLICT(uniq) DO UPDATE SET payload=excluded.payload,state='pending',attempts=0,error='',next=excluded.next,updated=excluded.updated
          WHERE cm_job.kind='supplier' AND cm_job.state='skipped'",[$uniq,$payload,$now,$now,$now]);
    }
}
function cm_supplier_process(array $data):bool {
    // A legacy job contains no source snapshot. A fresh job will be scheduled for the current binding.
    if(empty($data['scope'])||empty($data['source']))return false;
    $id=cm_int($data['supplier']??0,1,2147483647);
    return cm_supplier_load($id,$data['sku'],$data['brand'],$data)>0;
}
function cm_supplier_mapping_input(array $v,array $api):array {
    $columns=$v['column']??null;
    cm_require(is_array($columns)&&!array_diff_key($columns,CM_SUPPLIER_FIELDS),'Проверьте список полей.');
    $fields=[];
    foreach(CM_SUPPLIER_FIELDS as $key=>$label){
        $name=cm_text($columns[$key]??'',100,in_array($key,['description','attributes'],true));
        if($name!=='')$fields[$key]=$name;
    }
    $path=cm_text($v['path']??'',1000,true);
    $rows=$path===''?[]:array_map('trim',preg_split('/\R/u',$path));
    $cost_unit=cm_text($v['cost_unit']??'',10);
    $lead_unit=cm_text($v['lead_unit']??'',10);
    $warehouse_column=cm_text($v['warehouse_column']??'',100,true);
    $warehouse=cm_text($v['warehouse']??'',100,true);
    $interval=($v['interval']??'')===''?0:cm_int($v['interval'],max(300,(int)cm_cfg('supplier_interval',3600)),2592000);
    return compact('rows','fields','cost_unit','lead_unit','warehouse_column','warehouse','interval')+['basis'=>cm_supplier_basis($api)];
}
function cm_supplier_revision(array $state,array $api):string {
    return hash('sha256',cm_json([$state['revision'],cm_supplier_basis($api),cm_cfg('offer_ttl',86400),cm_cfg('supplier_interval',3600)]));
}
function cm_supplier_rest_action(array $v,string $actor):array {
    cm_require(is_owner(),'Настраивать API поставщиков может владелец.');
    cm_require(!array_intersect(['url','host','token','credential','method','header','request','rest','scheme','enabled','http','mapping'],array_keys($v)),
        'Адрес, доступ и запрос задаются в настройках сервера.');
    $key=cm_text($v['key']??'',64);
    $task=$v['task']??'';
    if($task==='supplier_rest_preview')unset($_SESSION['cm_supplier_map']);
    return cm_tx(function()use($v,$actor,$task,$key){
        $state=cm_conn_read(true);
        $patch=$state['patch'];
        $api=cm_conn_merge($patch)['suppliers'][$key]??null;
        cm_require(isset($api['rest'])&&is_array($api['rest']),'Выберите прямое подключение поставщика, разрешённое сервером.');
        $revision=cm_supplier_revision($state,$api);
        cm_require(($v['revision']??null)===$revision,'Настройки изменились. Обновите страницу и проверьте схему ещё раз.');
        if($task==='supplier_rest_preview'){
            $mapping=cm_supplier_mapping_input($v,$api);
            $candidate=['mapping'=>$mapping]+$api;
            $rest=cm_supplier_rest_config($candidate);
            $sample=$v['sample']??null;
            cm_require(is_string($sample)&&strlen($sample)<=262144,'Пример ответа должен занимать до 256 КБ.');
            try{$json=json_decode($sample,true,32,JSON_THROW_ON_ERROR);}
            catch(JsonException $e){throw new DomainException('Проверьте формат JSON. Вставьте объект или список без комментариев.');}
            cm_require(is_array($json),'Нужен объект или список в формате JSON.');
            $row=cm_supplier_parse($rest,$json,cm_code($v['sku']??''),cm_code($v['brand']??''));
            $review=cm_id();
            // Only the mapping is kept between requests. Neither the sample nor its values enter storage.
            $_SESSION['cm_supplier_map']=compact('actor','review','key','mapping','revision')+['until'=>time()+600];
            return ['supplier_preview'=>compact('review','row','mapping')];
        }
        cm_require(cm_conn_tick($v,'confirm'),'Подтвердите изменение схемы и периода обновления.');
        if($task==='supplier_rest_save'){
            $checked=$_SESSION['cm_supplier_map']??[];
            cm_require(($checked['key']??null)===$key&&$checked['actor']===$actor&&$checked['revision']===$revision
                &&$checked['review']===($v['review']??null)&&$checked['until']>time(),
                'Предпросмотр устарел. Повторите проверку по примеру поставщика.');
            cm_supplier_rest_config(['mapping'=>$checked['mapping']]+$api);
            $patch['suppliers'][$key]['mapping']=$checked['mapping'];
            $message='Схема ответа сохранена.';
        }elseif($task==='supplier_rest_reset'){
            cm_require(isset($api['mapping']),'Уже используется схема сервера.');
            unset($api['mapping']);
            if(!isset($api['enabled'])||$api['enabled'])cm_supplier_rest_config($api);
            unset($patch['suppliers'][$key]['mapping']);
            $message='Возвращена схема сервера.';
        }else throw new DomainException('Проверьте действие.');
        $patch['suppliers'][$key]['mapping_revision']=cm_id();
        cm_conn_write($patch);
        cm_log('Настройки ответа поставщика',$key.' · '.$message,$actor);
        unset($_SESSION['cm_supplier_map']);
        return ['redirect'=>cm_page('suppliers').'?mapping=1&key='.rawurlencode($key),'text'=>$message.' Доступ и цены не изменились.'];
    });
}
// Show the effect of this sample on a linked price list and on every component of the same kit.
function cm_supplier_impact(string $key,array $row):array {
    $cost=cm_cents($row['cost']);
    $routes=cm_vendor_routes();
    $suppliers=q_all('SELECT s.id supplier,s.name,s.delay,s.tiers,s.visible,o.cost,o.qty,o.days FROM cm_supplier s
        LEFT JOIN cm_offer o ON o.supplier=s.id AND o.sku=? AND o.brand=? WHERE s.connector=? ORDER BY s.name LIMIT 21',
        [$row['sku'],$row['brand'],$key]);
    foreach($suppliers as &$s){
        $s['retail']=cm_retail($cost,json_decode($s['tiers'],true));
        $s+=cm_vendor_slot(['days'=>$row['days']]+$s,$routes);
        unset($s['tiers']);
    }
    unset($s);
    $parts=q_all("WITH affected AS (
            SELECT o.id FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier WHERE s.connector=? AND o.sku=? AND o.brand=?
        )
        SELECT p.sku,p.name,SUM(c.units*o.cost) initial,
            SUM(c.units*CASE WHEN a.id IS NOT NULL THEN ? ELSE o.cost END) projected,
            MIN(CAST((CASE WHEN a.id IS NOT NULL THEN ? ELSE o.qty END)/c.units AS INTEGER)) capacity,
            MIN(CASE WHEN a.id IS NULL THEN o.updated END) oldest
        FROM cm_part c JOIN cm_offer o ON o.id=c.offer JOIN products p ON p.id=c.product
        LEFT JOIN affected a ON a.id=o.id
        WHERE p.id IN(SELECT product FROM cm_part JOIN affected ON affected.id=cm_part.offer)
        GROUP BY p.id ORDER BY p.sku LIMIT 21",[$key,$row['sku'],$row['brand'],$cost,$row['qty']]);
    return compact('suppliers','parts');
}
