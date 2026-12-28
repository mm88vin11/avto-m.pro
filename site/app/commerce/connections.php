<?php
if (!defined('AVTOM')) exit;

// One authenticated document. The private file, adapter URLs, callbacks and
// existing marketplace credentials never enter this document.
const CM_CONN_KEY='commerce.connections.v1';
const CM_CONN_ERROR='Не удалось открыть настройки продаж. Обмен остановлен. Проверьте OpenSSL и восстановите исходную пару базы и файла salt.txt.';
const CM_CONN_FEATURES=['order'=>'Получать заказы','question'=>'Получать вопросы','review'=>'Получать отзывы',
    'stock'=>'Обновлять остатки','reply'=>'Отправлять ответы','publish'=>'Публиковать карточки'];
const CM_CONN_PAYMENTS=['yoo'=>'ЮKassa и СБП','yandex'=>'Яндекс Пэй','ozon-checkout'=>'Ozon Pay Checkout','ozon'=>'Ozon Pay через адаптер'];
const CM_CONN_DRIVERS=['cdek-v2'=>'СДЭК API v2','ozon-delivery'=>'Ozon Доставка','yandex-express'=>'Яндекс Доставка','bridge'=>'Адаптер доставки'];

function cm_conn_key(bool $create):string {
    $salt=secret_salt($create);
    if(strlen($salt)<24)throw new DomainException(CM_CONN_ERROR);
    return hash_hkdf('sha256',$salt,32,'avtom/commerce/connections/v1');
}
function cm_conn_read(bool $refresh=false):array {
    if(!$refresh&&isset($GLOBALS['cm_conn_cache']))return $GLOBALS['cm_conn_cache'];
    unset($GLOBALS['cm_conn_cache']);
    $raw=q_val('SELECT value FROM settings WHERE key=?',[CM_CONN_KEY]);
    $patch=[];
    if($raw!==null){
        try{
            $bytes=base64_decode(json_decode($raw,true,4,JSON_THROW_ON_ERROR),true);
            if($bytes===false||strlen($bytes)<30)throw new RuntimeException();
            $plain=openssl_decrypt(substr($bytes,28),'aes-256-gcm',cm_conn_key(false),OPENSSL_RAW_DATA,
                substr($bytes,0,12),substr($bytes,12,16),CM_CONN_KEY);
            if($plain===false)throw new RuntimeException();
            $patch=json_decode($plain,true,48,JSON_THROW_ON_ERROR);
            if(!is_array($patch))throw new RuntimeException();
        }catch(Throwable $e){throw new DomainException(CM_CONN_ERROR);}
    }
    return $GLOBALS['cm_conn_cache']=['revision'=>hash('sha256',(string)$raw),'patch'=>$patch];
}
function cm_conn_write(array $patch):void {
    $plain=cm_json($patch);
    cm_require(strlen($plain)<=2000000,'Слишком много данных. Сократите общие характеристики категорий.');
    try{
        $iv=random_bytes(12);
        $cipher=openssl_encrypt($plain,'aes-256-gcm',cm_conn_key(true),OPENSSL_RAW_DATA,$iv,$tag,CM_CONN_KEY);
        if($cipher===false||strlen($tag)!==16)throw new RuntimeException();
    }catch(Throwable $e){throw new DomainException('Шифрование недоступно. Проверьте OpenSSL и хранилище сайта. Изменения не записаны.');}
    setting_save(CM_CONN_KEY,base64_encode($iv.$tag.$cipher));
    unset($GLOBALS['cm_conn_cache']);
}

function cm_conn_merge(array $patch):array {
    $cfg=cfg('commerce',[]);
    foreach($patch['general']??[] as $k=>$v)$cfg[$k]=$v;
    foreach(['channels','payments','delivery','suppliers'] as $group){
        foreach($patch[$group]??[] as $key=>$value){
            $before=$cfg[$group][$key]??[];
            if($group==='delivery'&&isset($value['sender'])){
                $value['sender']=array_replace_recursive($before['sender']??[],$value['sender']);
            }
            $cfg[$group][$key]=array_replace($before,$value);
        }
    }
    foreach($patch['categories']??[] as $key=>$changes){
        foreach($changes as $id=>$map){
            if($map===null)unset($cfg['channels'][$key]['categories'][$id]);
            else $cfg['channels'][$key]['categories'][$id]=$map;
        }
    }
    if(isset($patch['ai']))$cfg['ai']=array_replace($cfg['ai']??[],$patch['ai']);
    return $cfg;
}
function cm_effective_config():array {
    try{$cfg=cm_conn_merge(cm_conn_read()['patch']);}
    catch(DomainException $e){return ['network'=>false,'mail'=>false,'storefront'=>false];}
    if(!empty($cfg['network_lock']))$cfg['network']=false;
    foreach($cfg['suppliers']??[] as $k=>$api)if(isset($api['enabled'])&&!$api['enabled'])unset($cfg['suppliers'][$k]);
    if(isset($cfg['ai']['enabled'])&&!$cfg['ai']['enabled'])$cfg['ai']=[];
    return $cfg;
}
function cm_conn_templates():array {
    static $defaults;
    return $defaults??=require __DIR__.'/config.example.php';
}
function cm_conn_routes(array $cfg):array {
    return ($cfg['delivery']??[])+cm_conn_templates()['delivery'];
}
function cm_conn_adapter(array $api):bool {
    $url=$api['url']??'';
    return is_string($url)&&str_starts_with($url,'https://')&&filter_var($url,FILTER_VALIDATE_URL)
        &&!isset(parse_url($url)['user'])&&!str_contains($url,'\\')&&!str_contains($url,'#');
}
// Literal server-owned fields only. No request templates, URL placeholders or response expressions.
function cm_supplier_rest_config(array $api):array {
    $error='Проверьте адрес, разрешённый домен и схему REST в закрытых настройках поставщика.';
    $rest=cm_supplier_mapping_config($api);
    cm_require(is_array($rest)&&cm_conn_adapter($api),$error);
    $url=parse_url($api['url']);
    $host=$rest['host']??'';
    cm_require(is_string($host)&&strtolower($url['host'])===strtolower($host)
        &&preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}$/iD',$host)
        &&filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)&&($url['port']??443)===443
        &&!isset($url['query'])&&!isset($url['user'])&&!isset($url['pass']),$error);
    $rest+=['method'=>'GET','header'=>'Authorization','rows'=>[],'request'=>['sku'=>'sku','brand'=>'brand'],'fields'=>[]];
    $rest['scheme']??=$rest['header']==='Authorization'?'Bearer':'';
    cm_require(in_array($rest['method'],['GET','POST'],true)
        &&in_array($rest['header'],['Authorization','Api-Key','X-API-Key','X-Api-Key','X-Auth-Token'],true)
        &&in_array($rest['scheme'],['','Bearer','Token'],true),$error);
    $required=['sku','brand','title','cost','currency','qty','days'];
    cm_require(is_array($rest['rows'])&&array_is_list($rest['rows'])&&count($rest['rows'])<=8
        &&is_array($rest['request'])&&count($rest['request'])===2&&isset($rest['request']['sku'],$rest['request']['brand'])
        &&$rest['request']['sku']!==$rest['request']['brand']
        &&is_array($rest['fields'])&&!array_diff($required,array_keys($rest['fields']))
        &&!array_diff(array_keys($rest['fields']),[...$required,'description','attributes']),$error);
    foreach([...$rest['rows'],...array_values($rest['request']),...array_values($rest['fields'])] as $field){
        cm_require(is_string($field)&&preg_match('/^[\p{L}_][\p{L}\p{N}_. -]{0,99}$/uD',$field),$error);
    }
    return $rest;
}
function cm_supplier_rest_offer(array $api,string $sku,string $brand):array {
    $rest=cm_supplier_rest_config($api);
    $token=$api['token']??'';
    cm_require(is_string($token)&&preg_match('/^[!-~]{1,8192}$/D',$token),'Проверьте токен поставщика.');
    $header=$rest['header'].': '.($rest['scheme']!==''?$rest['scheme'].' ':'').$token;
    $parameters=[$rest['request']['sku']=>$sku,$rest['request']['brand']=>$brand];
    $get=$rest['method']==='GET';
    $url=$api['url'].($get?'?'.http_build_query($parameters,'','&',PHP_QUERY_RFC3986):'');
    $rows=cm_http($rest['method'],$url,[$header],$get?null:$parameters);
    cm_require(is_array($rows),'Поставщик вернул ответ в неизвестном формате.');
    return cm_supplier_parse($rest,$rows,$sku,$brand);
}
function cm_conn_features(string $market):array {
    return $market==='avito'?array_diff_key(CM_CONN_FEATURES,['question'=>0,'publish'=>0])+['chat'=>'Получать сообщения Авито']:CM_CONN_FEATURES+['accruals'=>'Читать отчёты об удержаниях по заказам','fbo'=>'Получать заказы со складов площадки без списания в магазине'];
}
function cm_conn_tick(array $v,string $name):bool {
    return in_array($v[$name]??null,['1',1],true);
}
function cm_conn_confirm(array $v):void {
    cm_require(cm_conn_tick($v,'confirm'),'Подтвердите изменение активного подключения. Проверьте настройки и очередь перед запуском.');
}
function cm_conn_secret(array $v,string $name,array &$delta):void {
    cm_require(is_array($v['credential']??[]),'Проверьте формат реквизитов.');
    $new=$v['credential'][$name]??'';
    $remove=cm_conn_tick($v,'remove_'.$name);
    cm_require(is_string($new)&&strlen($new)<=8192&&!preg_match('/[\x00-\x20\x7f]/',$new),
        'Проверьте реквизиты. Пробелы и переводы строки недопустимы.');
    cm_require(!$remove||$new==='','Выберите одно действие для ключа — заменить или удалить.');
    if($new!==''||$remove)$delta[$name]=$new;
}
function cm_conn_required(array $entry,array $names):void {
    foreach($names as $k)cm_require(!empty($entry[$k]),'Для включения заполните все реквизиты подключения.');
}
function cm_conn_since($input):int {
    $s=cm_text($input,19,true);
    if($s==='')return 0;
    $fmt=strlen($s)===16?'Y-m-d\TH:i':'Y-m-d\TH:i:s';
    $date=DateTimeImmutable::createFromFormat('!'.$fmt,$s);
    cm_require($date&&$date->format($fmt)===$s&&$date->getTimestamp()>0&&$date->getTimestamp()<=time(),
        'Укажите прошедшую дату и время сверки по Москве.');
    return $date->getTimestamp();
}
function cm_conn_channel(array $v,string $key,array $cfg,array &$patch):void {
    cm_require(preg_match('/^(wb|ozon|ym|avito)\.(0|[1-9]\d{0,9})$/D',$key,$m),'Выберите канал и магазин.');
    $market=$m[1];
    cm_scope($market,(int)$m[2]);
    $old=$cfg['channels'][$key]??[];
    if($v['task']==='conn_channel'){
        $next=[];
        foreach(cm_conn_features($market) as $flag=>$_)$next[$flag]=cm_conn_tick($v,$flag);
        cm_require($market!=='avito'||(!isset($v['publish'])&&!isset($v['question'])),'Для размещения объявлений перейдите в раздел «Авито», для переписки выберите «Сообщения Авито».');
        if(in_array(true,$next,true))cm_conn_confirm($v);
        if($market==='avito')$next+=['question'=>false,'publish'=>false];
        $next['since']=cm_conn_since($v['since']??'');
        cm_require(!$next['order']||$next['since'],'Для импорта заказов задайте момент сверки начальных остатков.');
        $location=$market==='ym'?'campaign':'warehouse';
        if($market!=='avito'){
            $id=$v[$location]??'';
            $next[$location]=in_array($id,['',0,'0'],true)?0:cm_inventory_id($id);
            cm_require((!$next['order']&&!$next['stock'])||$next[$location],'Укажите ID склада или кампании для обмена заказами и остатками.');
            // Order matching also uses bindings with stock transmission disabled.
            if($next[$location]&&($next['stock']||$next['order']||$next[$location]!==($old[$location]??0))){
                $conflict=q_val('SELECT p.sku FROM cm_link l JOIN products p ON p.id=l.product
                    WHERE l.market=? AND l.shop=? AND l.warehouse<>? '.($next['order']?'':'AND l.enabled=1 ').'LIMIT 1',
                    [$market,(int)$m[2],(string)$next[$location]]);
                cm_require($conflict===null,'У товара '.$conflict.' указан другой склад или кампания. Остановите обмен, отключите передачу в «Остатках» и исправьте привязки.');
            }
        }
        if($next['since']!==($old['since']??0)||($next[$location]??0)!==($old[$location]??0)){
            q('DELETE FROM cm_sync WHERE name=?',[$key.'.order']);
        }
        if($market==='ym')cm_inventory_require_ym((int)$m[2],$old,$next);
        $patch['channels'][$key]=$next;
        return;
    }
    cm_require($market!=='avito','Категории объявлений настраиваются в разделе Авито.');
    $id=cm_int($v['local']??'',1,2147483647);
    cm_require(q_val('SELECT 1 FROM categories WHERE id=?',[$id]),'Выберите категорию из каталога.');
    if(!empty($old['publish']))cm_conn_confirm($v);
    if($v['task']==='conn_remove_category'){
        cm_require(cm_conn_tick($v,'confirm'),'Подтвердите удаление связи категории.');
        cm_require(isset($old['categories'][$id]),'Связь уже удалена.');
        $patch['categories'][$key][$id]=null;
        return;
    }
    $map=['category'=>cm_int($v['category']??'',1,2147483647)];
    if($market==='ozon')$map['type']=cm_int($v['type']??'',1,2147483647);
    $json=cm_text($v['defaults']??'',24000,true);
    if($json==='')$json='{}';
    try{$fields=json_decode($json,true,16,JSON_THROW_ON_ERROR);}
    catch(JsonException $e){throw new DomainException('Проверьте формат JSON в общих характеристиках.');}
    cm_require(str_starts_with($json,'{')&&is_array($fields),'Общие характеристики задайте объектом JSON в фигурных скобках.');
    $allowed=match($market){
        'wb'=>['dimensions','sizes','characteristics'],
        'ozon'=>['attributes','weight','depth','width','height','vat','barcode'],
        'ym'=>['weightDimensions','barcodes','parameterValues','manufacturerCountries']
    };
    cm_require(!array_diff(array_keys($fields),$allowed),'Допустимые поля категории — '.implode(', ',$allowed).'.');
    foreach($fields as $name=>$field){
        if(in_array($name,['weight','depth','width','height','vat','barcode'],true))cm_require(is_scalar($field),'Проверьте значения полей Ozon.');
        else cm_require(is_array($field),'Для характеристик укажите массив или объект.');
    }
    $patch['categories'][$key][$id]=$map+['defaults'=>$fields];
}

function cm_conn_general(array $v,array $cfg):array {
    $next=[];
    foreach(['network','storefront','mail'] as $flag){
        $next[$flag]=cm_conn_tick($v,$flag);
        if($next[$flag]&&empty($cfg[$flag]))cm_conn_confirm($v);
    }
    cm_require(!$next['network']||empty($cfg['network_lock']),'Внешние подключения заблокированы на сервере.');
    $hold=cm_int($v['hold_minutes']??'',0,10080);
    cm_require(!$hold||$hold>=15,'Для снятия резерва выберите от 15 до 10 080 минут или 0.');
    if($hold&&$hold!==($cfg['hold_minutes']??0))cm_conn_confirm($v);
    $next['hold_minutes']=$hold;
    $next['supplier_interval']=cm_int($v['supplier_interval']??'',300,2592000);
    $next['offer_ttl']=cm_int($v['offer_ttl']??'',300,31536000);
    return $next;
}
function cm_conn_payment(array $v,string $key,array $cfg,array &$patch):void {
    cm_require(isset(CM_CONN_PAYMENTS[$key]),'Выберите способ оплаты.');
    $old=$cfg['payments'][$key]??[];
    $delta=&$patch['payments'][$key];
    $delta??=[];
    $delta['enabled']=cm_conn_tick($v,'enabled');
    if($key!=='ozon')$delta['sandbox']=cm_conn_tick($v,'sandbox');
    if($key==='yoo')$delta['sbp']=cm_conn_tick($v,'sbp');
    $keys=match($key){'yoo'=>['shop','secret'],'yandex'=>['merchant','key'],'ozon-checkout'=>['access','secret'],'ozon'=>['token']};
    foreach($keys as $k)cm_conn_secret($v,$k,$delta);
    if($key==='ozon-checkout')cm_conn_secret($v,'notification_secret',$delta);
    if($key!=='ozon'){
        $delta['refund_api']=cm_conn_tick($v,'refund_api');
        $delta['refund_confirm']=$delta['refund_api']&&cm_conn_tick($v,'refund_confirm');
        if($delta['enabled']&&$delta['refund_api']){
            cm_require($delta['refund_confirm'],'Подтвердите договор и порядок оформления возвратов.');
            cm_require($key!=='yandex'||!cm_conn_tick($v,'receipt'),'Для Яндекс Пэй с передачей чека возврат оформляют в кабинете оператора.');
        }
        $delta['receipt']=cm_conn_tick($v,'receipt');
        $delta['receipt_confirm']=$delta['receipt']&&cm_conn_tick($v,'receipt_confirm');
        $codes=cm_billing_vats($key);
        foreach(['vat','delivery_vat'] as $k){
            $delta[$k]=cm_text($v[$k]??'',20,true);
            if($delta['receipt'])cm_require(isset($codes[$delta[$k]]),'Выберите коды НДС для товаров и доставки по договору.');
        }
        if($delta['receipt']&&$delta['enabled'])cm_require($delta['receipt_confirm'],'Подтвердите условия передачи чеков по договору.');
    }
    if($delta['enabled']){
        cm_conn_confirm($v);
        cm_conn_required($delta+$old,$keys);
        cm_require(cm_billing_mode($key,$delta+$old),'Сверьте режим и платёжные ключи. На стенде разрешены тестовые платежи, на рабочем сайте — рабочие.');
        if($key==='ozon-checkout')cm_require(cm_billing_hosts($old),
            'Сначала укажите в закрытой конфигурации разрешённые домены страницы Ozon Pay Checkout.');
        if($key==='ozon')cm_require(cm_conn_adapter($old)&&cm_billing_hosts($old),
            'Для Ozon Pay на сервере нужны адрес адаптера и разрешённые домены банка.');
    }
}
function cm_conn_delivery(array $v,string $key,array $cfg,array &$patch):string {
    $routes=cm_conn_routes($cfg);
    if($key==='new-cdek'){
        $key='cdek-'.strtolower(cm_cdek_point($v['point']??''));
        cm_require(!isset($routes[$key]),'Для этого ПВЗ уже есть способ доставки. Откройте его в списке.');
        $routes[$key]=cm_conn_templates()['delivery']['cdek-v2'];
    }
    if($key==='new-ozon'){
        $key='ozon-'.cm_int($v['point_id']??'',1,99999999999);
        cm_require(!isset($routes[$key]),'Для этого ПВЗ уже есть способ доставки. Откройте его в списке.');
        $routes[$key]=cm_conn_templates()['delivery']['ozon'];
    }
    cm_require(isset($routes[$key])&&$key!=='pickup','Выберите способ доставки.');
    $old=$routes[$key];
    $driver=$old['driver']??'bridge';
    cm_require(isset(CM_CONN_DRIVERS[$driver]),'Проверьте тип доставки на сервере.');
    $delta=&$patch['delivery'][$key];
    $delta??=[];
    $delta['driver']=$driver;
    $delta['enabled']=cm_conn_tick($v,'enabled');
    $delta['label']=cm_text($v['label']??'',120);
    cm_require(!preg_match('/[\r\n]/',$delta['label']),'Введите название доставки в одну строку.');
    $delta['price']=cm_decimal(cm_cents(cm_text($v['price']??'',14)));
    if(in_array($driver,['cdek-v2','yandex-express'],true)){
        $delta['status_push']=cm_conn_tick($v,'status_push');
        if($delta['enabled']&&$delta['status_push'])cm_require(CM_CANONICAL,'Проверьте основной HTTPS-адрес сайта для уведомлений.');
    }
    $dynamic=!empty($old['dynamic_points']);
    if($dynamic){
        $delta['dynamic_points']=true;
        $delta['auto_rate']=cm_conn_tick($v,'auto_rate');
        $delta['padding']=cm_int(($v['padding']??'')?:0,0,50);
        $delta['tare']=cm_int(($v['tare']??'')?:0,0,50000);
        if($delta['enabled']){
            cm_require(cm_cents($v['limit']??'')>0,'Укажите положительный лимит с учётом страховки.');
            cm_require(!$delta['auto_rate']||$delta['tare']>0,'Укажите массу внешней упаковки для расчёта доставки.');
        }
    }
    if($driver==='cdek-v2'){
        foreach(['client','secret'] as $k)cm_conn_secret($v,$k,$delta);
        foreach(['from_code','tariff'] as $k)$delta[$k]=cm_int(($v[$k]??'')===''?0:$v[$k],0,2147483647);
        $delta['limit']=cm_decimal(cm_cents(cm_text($v['limit']??'',14)));
        $delta['point']=$dynamic||($v['point']??'')===''?'':cm_cdek_point($v['point']);
        $delta['address']=cm_text($v['address']??'',255,true);
        $delta['contact']=cm_text($v['contact']??'',80,true);
        $delta['phone']=cm_text($v['phone']??'',40,true);
        if($delta['enabled']){
            $delta['phone']=cm_phone($delta['phone']);
            cm_cdek_config($delta+$old);
        }
    }elseif($driver==='ozon-delivery'){
        foreach(['client','secret'] as $k)cm_conn_secret($v,$k,$delta);
        foreach(['point_id','shipment_method_id'] as $k)$delta[$k]=cm_int(($v[$k]??'')===''?0:$v[$k],0,99999999999);
        $delta['limit']=cm_decimal(cm_cents(cm_text($v['limit']??'',14)));
        if($dynamic)$delta['point_id']=0;
        if($delta['enabled'])cm_conn_required($delta+$old,$dynamic?['shipment_method_id','client','secret']:['point_id','shipment_method_id','client','secret']);
    }else{
        cm_conn_secret($v,'token',$delta);
        if($delta['enabled'])cm_conn_required($delta+$old,['token']);
        if($driver==='yandex-express'){
            $delta['class']=cm_text($v['class']??'',60);
            cm_require(preg_match('/^[a-z0-9_-]+$/D',$delta['class']),'Проверьте код тарифа Яндекс Доставки.');
            $allow=!$delta['enabled'];
            $delta['sender']['address']['fullname']=cm_text($v['address']??'',400,$allow);
            $delta['sender']['contact']['name']=cm_text($v['contact']??'',120,$allow);
            $delta['sender']['contact']['phone']=cm_text($v['phone']??'',25,$allow);
            if(!$allow){
                $delta['sender']['contact']['phone']=cm_phone($delta['sender']['contact']['phone']);
                $delta['sender']['address']['fullname']=cm_address($delta['sender']['address']['fullname']);
            }
        }elseif($delta['enabled'])cm_require(cm_conn_adapter($old),'Для подключения на сервере нужен адрес адаптера доставки.');
    }
    if($delta['enabled'])cm_conn_confirm($v);
    return $key;
}
function cm_conn_service(array $v,string $key,array $cfg,array &$patch):void {
    $ai=$v['task']==='conn_ai';
    if($ai){
        $old=$cfg['ai']??[];
        $delta=&$patch['ai'];
        $delta['model']=cm_text($v['model']??'',160,true);
        cm_require(preg_match('~^[a-zA-Z0-9:_./-]*$~D',$delta['model']),'Проверьте код модели.');
    }else{
        cm_require(isset($cfg['suppliers'][$key]),'Выберите разрешённый сервером адаптер.');
        $old=$cfg['suppliers'][$key];
        $delta=&$patch['suppliers'][$key];
        $delta['label']=cm_text($v['label']??'',100);
    }
    $delta['enabled']=cm_conn_tick($v,'enabled');
    cm_conn_secret($v,$ai?'key':'token',$delta);
    if($delta['enabled']){
        cm_conn_confirm($v);
        cm_require(cm_conn_adapter($old),'Попросите специалиста указать защищённый адрес службы на сервере.');
        if(!$ai&&isset($old['rest']))cm_supplier_rest_config($old);
        cm_conn_required($delta+$old,$ai?['model','key']:['token']);
    }
}
function cm_connections_action(array $v,string $actor):array {
    cm_require(is_owner(),'Изменение подключений доступно только владельцу.');
    cm_require(!array_intersect(['url','host','hosts','driver','http','mailer','network_lock','rest','fields','header','scheme','request'],array_keys($v)),
        'Адреса и протоколы подключений задаются только на сервере.');
    return cm_tx(function()use($v,$actor){
        $state=cm_conn_read(true);
        cm_require(($v['revision']??'')===$state['revision'],'Настройки уже изменили. Обновите страницу и проверьте данные.');
        $patch=$state['patch'];
        $cfg=cm_conn_merge($patch);
        $key=cm_text($v['key']??'',64,true);
        $section='';
        switch($v['task']??''){
            case 'conn_general':
                $patch['general']=cm_conn_general($v,$cfg);$section='general';$key='';break;
            case 'conn_channel':case 'conn_category':case 'conn_remove_category':
                cm_conn_channel($v,$key,$cfg,$patch);$section='channels';break;
            case 'conn_payment':
                cm_conn_payment($v,$key,$cfg,$patch);$section='payments';break;
            case 'conn_delivery':
                $key=cm_conn_delivery($v,$key,$cfg,$patch);$section='delivery';break;
            case 'conn_ai':case 'conn_supplier':
                if($v['task']==='conn_ai')$key='';
                cm_conn_service($v,$key,$cfg,$patch);$section='services';break;
            default:throw new DomainException('Выберите действие с подключением.');
        }
        cm_conn_write($patch);
        $label=['general'=>'Сайт и очередь','channels'=>'Магазин','payments'=>'Оплата','delivery'=>'Доставка','services'=>'Сервисы'][$section];
        cm_log('Настройки продаж',trim($label.' '.$key),$actor);
        return ['redirect'=>cm_page('connections').'?section='.$section.($key!==''?'&key='.rawurlencode($key):''),
            'text'=>'Настройки сохранены. Проверить готовность можно в разделе «Диагностика».'];
    });
}
