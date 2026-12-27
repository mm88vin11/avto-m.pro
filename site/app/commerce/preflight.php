<?php
if (!defined('AVTOM')) exit;

// Local checks only. In particular, avito_settings() would initialize an XML
// feed key on first access, so inspect the existing record without switching shops.
function cm_conn_seller(string $kind,int $shop,array $ops):array {
    $warn=[];
    try{
        cm_scope($kind,$shop);
        if($kind==='avito'){
            $s=setting_global($shop?"shop.$shop.avito":'avito')?:[];
            $client=(!$shop&&cfg('avito_client_id'))||!empty($s['client_id']);
            $secret=(!$shop&&cfg('avito_client_secret'))||(!empty($s['secret'])&&is_file(cfg('data_dir').'/salt.txt')&&avito_secret_dec($s['secret'])!=='');
            if(!$client||!$secret)$warn[]='Проверьте ключи Авито';
            if(array_intersect($ops,['stock','reply'])&&cfg('avito_hold'))$warn[]='Отправка в Авито приостановлена на сервере';
            if(array_intersect($ops,['question','publish']))$warn[]='Для публикации используйте раздел «Авито», для диалогов выберите «Сообщения Авито»';
            return $warn;
        }
        $a=mp_api_for_shop($shop);
        $required=['wb'=>['wb_token'=>'токен Wildberries'],'ozon'=>['ozon_client_id'=>'Client-Id Ozon','ozon_api_key'=>'ключ Ozon'],
            'ym'=>['ymarket_token'=>'токен Маркета','ymarket_business_id'=>'ID кабинета Маркета']];
        foreach($required[$kind] as $field=>$name)if(empty($a[$field]))$warn[]="Добавьте $name в настройках магазина";
        if($kind==='wb'&&!empty($a['wb_token'])){
            // Claims are a hint, never an authorization check.
            $part=explode('.',$a['wb_token'])[1]??'';
            $token=json_decode((string)base64_decode(strtr($part,'-_','+/'),true),true);
            if(!empty($token['exp'])&&$token['exp']<=time())$warn[]='Проверьте срок токена';
            if(((int)($token['s']??0)&(1<<30))&&array_intersect($ops,['stock','reply','publish']))
                $warn[]='У токена стоит признак «только чтение». Проверьте права на запись';
        }
    }catch(Throwable $e){$warn[]='Проверьте кабинет и доступ к ключам';}
    return $warn;
}
function cm_preflight():array {
    $warn=[];
    try{cm_conn_read();}catch(DomainException $e){$warn[]=CM_CONN_ERROR;}
    foreach(['pdo_sqlite','mbstring','curl','openssl','gd','zip','fileinfo'] as $name)
        if(!extension_loaded($name))$warn[]='Установите расширение PHP '.$name;
    if(!is_writable(cfg('data_dir')))$warn[]='Проверьте права записи в хранилище';
    if(!CM_CANONICAL)$warn[]='Укажите фиксированный HTTPS-адрес в site_url';
    if(cfg('dev'))$warn[]='Перед размещением отключите dev';
    if(cm_cfg('network_lock'))$warn[]='Внешние подключения заблокированы на сервере';
    if(!cm_cfg('network'))$warn[]='Внешние операции продаж отключены';
    if(!cm_cfg('storefront'))$warn[]='Кабинет покупателя выключен для публичного сайта';
    if(!cm_cfg('mail')||empty(mail_conf()['host'])||empty(mail_conf()['from']))$warn[]='Подключите почту и проверьте доставку писем';
    if(!function_exists('imagettftext'))$warn[]='Для слайдов нужен GD с FreeType';
    $channels=[];
    foreach(cm_cfg('channels',[]) as $key=>$c){
        if(!preg_match('/^(wb|ozon|ym|avito)\.(\d+)$/D',$key,$m)||!is_array($c)){$warn[]='Исправьте идентификатор магазина в channels';continue;}
        $kind=$m[1];$shop=(int)$m[2];
        $ops=array_keys(array_filter(array_intersect_key($c,cm_conn_features($kind))));
        $channels[$key]=$ops;
        if(!$ops)continue;
        $name=CM_MARKETS[$kind].' · №'.$shop;
        foreach(cm_conn_seller($kind,$shop,$ops) as $problem)$warn[]="$name — $problem";
        if(in_array('order',$ops,true)&&(empty($c['since'])||(int)$c['since']>time()))$warn[]="$name — проверьте дату начала учёта";
        if(array_intersect($ops,['order','stock'])){
            $warehouse=$kind==='ym'?($c['campaign']??0):($c['warehouse']??0);
            if($kind!=='avito'&&!$warehouse)$warn[]="$name — ".($kind==='ym'?'укажите ID кампании':'проверьте ID склада');
            $where=" FROM cm_link l JOIN cm_stock s ON s.product=l.product WHERE l.market=? AND l.shop=?".(!empty($c['stock'])?' AND l.enabled=1':'');
            if(!q_val("SELECT 1 $where",[$kind,$shop]))$warn[]="$name — нет товара с остатком и подходящей привязкой";
            elseif($warehouse&&q_val("SELECT 1 $where AND l.warehouse<>?",[$kind,$shop,(string)$warehouse]))
                $warn[]="$name — склад или кампания в привязках отличаются от настроек магазина";
        }
        if(!empty($c['publish'])&&empty($c['categories']))$warn[]="$name — настройте категории";
    }
    foreach(cm_cfg('payments',[]) as $k=>$v)if(!empty($v['enabled'])){
        $label=CM_CONN_PAYMENTS[$k]??'Онлайн-оплата';
        if(!cm_billing_mode($k,$v))$warn[]="$label — способ недоступен, проверьте режим сайта и реквизиты платёжной среды";
        elseif(!cm_billing_ready($k,$v))$warn[]="$label — проверьте реквизиты, настройки чеков и домены оплаты";
        if(!empty($v['refund_api']))$warn[]=empty($v['refund_confirm'])?"$label — для возвратов подтвердите условия договора":"$label — включены возвраты владельцем, проверьте права, чеки и проверку статусов";
        if(!empty($v['receipt']))$warn[]="$label — сверьте с кассой чеки, коды НДС и окончательный расчёт";
        if(!empty($v['sandbox']))$warn[]="$label — проверьте тестовый режим и ключи";
    }
    $delivery=['Самовывоз'];
    foreach(cm_cfg('delivery',[]) as $route=>$v)if(!empty($v['enabled'])){
        $driver=$v['driver']??'bridge';
        $label=CM_CONN_DRIVERS[$driver]??'Доставка';
        if(count(cm_methods())===1)$warn[]="$label — подключите онлайн-оплату";
        $valid=match($driver){
            'cdek-v2'=>cm_cdek_ready($v),
            'ozon-delivery'=>(!empty($v['point_id'])||!empty($v['dynamic_points']))&&!empty($v['shipment_method_id'])&&!empty($v['client'])&&!empty($v['secret']),
            'yandex-express'=>!empty($v['sender']['address']['fullname'])&&!empty($v['sender']['contact']['name'])&&!empty($v['sender']['contact']['phone'])&&!empty($v['token']),
            default=>cm_conn_adapter($v)&&!empty($v['token'])
        };
        try{
            cm_cents($v['price']??'');
            cm_text($v['label']??'');
        }catch(Throwable $e){$valid=false;}
        if(!$valid)$warn[]="$label — проверьте реквизиты, адрес и тариф";
        elseif(!empty($v['dynamic_points'])&&!cm_points_active($route,$v))$warn[]="$label — загрузите актуальный список пунктов выдачи";
        elseif(count(cm_methods())>1&&cm_cfg('network')===true)$delivery[]=$v['label'];
    }
    foreach(cm_cfg('suppliers',[]) as $api){
        if(!cm_conn_adapter($api)||empty($api['token']))$warn[]='Проверьте адрес и токен поставщика';
        if(isset($api['rest'])){
            try{cm_supplier_rest_config($api);}catch(DomainException $e){$warn[]=$e->getMessage();}
        }
    }
    foreach(q_all("SELECT DISTINCT connector FROM cm_supplier WHERE connector<>''") as $row)
        if(!isset(cm_cfg('suppliers',[])[$row['connector']]))$warn[]='У поставщика отключён адаптер. Обновите привязку или выберите ручной ввод';
    $ai=cm_cfg('ai',[]);
    if($ai&&(!cm_conn_adapter($ai)||empty($ai['model'])||empty($ai['key'])))$warn[]='Проверьте адрес, модель и ключ ИИ';
    if(cm_cfg('offer_ttl',86400)<=cm_cfg('supplier_interval',3600))$warn[]='Увеличьте срок действия цены. Поставщик может не успеть обновить предложение';
    $worker=cm_worker_health();
    if(in_array($worker['health'],['late','failed','stuck','backlog'],true))$warn[]=$worker['title'];
    return ['worker'=>$worker['health'],'last_cycle'=>$worker['done']['finished']??null,'ready_now'=>$worker['stats']['n'],'version'=>APP_VERSION,'schema'=>q_val('PRAGMA user_version'),'configured_channels'=>$channels,
        'stock_rows'=>(int)q_val('SELECT count(*) FROM cm_stock'),'jobs_review'=>(int)q_val("SELECT count(*) FROM cm_job WHERE state='review'"),
        'jobs_waiting'=>(int)q_val("SELECT count(*) FROM cm_job WHERE state IN ('pending','retry')"),
        'payment_options'=>array_values(cm_methods()),'delivery_options'=>$delivery,'notes'=>array_values(array_unique($warn))];
}
