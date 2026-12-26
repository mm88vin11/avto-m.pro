<?php
if (!defined('AVTOM')) exit;

// Inspect configured options only. Never print keys or contact any provider.
function cm_preflight():array {
    $warn=[];
    foreach(['pdo_sqlite','mbstring','curl','openssl','gd','zip','fileinfo'] as $name)
        if(!extension_loaded($name))$warn[]='Установите расширение PHP '.$name;
    if(!is_writable(cfg('data_dir')))$warn[]='Проверьте права записи в хранилище';
    if(!CM_CANONICAL)$warn[]='Укажите фиксированный HTTPS-адрес в site_url';
    if(cfg('dev'))$warn[]='Перед размещением отключите dev';
    if(!cm_cfg('network'))$warn[]='Внешние операции продаж отключены';
    if(!cm_cfg('storefront'))$warn[]='Кабинет покупателя выключен для публичного сайта';
    if(!cm_cfg('mail')||empty(mail_conf()['host'])||empty(mail_conf()['from']))$warn[]='Подключите почту и проверьте доставку писем';
    if(!function_exists('imagettftext'))$warn[]='Для слайдов нужен GD с FreeType';
    $channels=[];
    foreach(cm_cfg('channels',[]) as $key=>$c){
        if(!preg_match('/^(wb|ozon|ym|avito)\.(\d+)$/D',$key,$m)){$warn[]='Исправьте идентификатор магазина в channels';continue;}
        $kind=$m[1];$shop=(int)$m[2];
        $ops=array_keys(array_filter(array_intersect_key($c,array_flip(['order','stock','reply','question','review','publish']))));
        $channels[$key]=$ops;
        if(!$ops)continue;
        try{
            cm_scope($kind,$shop);
            if($kind!=='avito'){
                $a=mp_api_for_shop($shop);
                $required=['wb'=>['wb_token'],'ozon'=>['ozon_client_id','ozon_api_key'],'ym'=>['ymarket_token','ymarket_business_id']];
                foreach($required[$kind] as $k)if(empty($a[$k]))$warn[]="$key — отсутствует $k";
                if($kind==='wb'&&!empty($a['wb_token'])){
                    // A local hint only. Token claims are not a server authorization check.
                    $part=explode('.',$a['wb_token'])[1]??'';
                    $token=json_decode((string)base64_decode(strtr($part,'-_','+/'),true),true);
                    if(!empty($token['exp'])&&$token['exp']<=time())$warn[]="$key — проверьте срок токена";
                    if(((int)($token['s']??0)&(1<<30))&&array_intersect($ops,['stock','reply','publish']))
                        $warn[]="$key — у токена стоит признак «только чтение». Проверьте права на запись";
                }
            }elseif(array_intersect($ops,['question','publish']))$warn[]="$key — для публикации и чатов используйте отдельный раздел Авито";
            if(in_array('order',$ops,true)&&(empty($c['since'])||(int)$c['since']>time()))$warn[]="$key — проверьте дату начала учёта";
            if(array_intersect($ops,['order','stock'])){
                if($kind==='ym'&&empty($c['campaign']))$warn[]="$key — укажите ID кампании";
                if(in_array($kind,['wb','ozon'],true)&&empty($c['warehouse']))$warn[]="$key — проверьте ID склада";
                if(!q_val("SELECT 1 FROM cm_link l JOIN cm_stock s ON s.product=l.product WHERE l.market=? AND l.shop=?".(!empty($c['stock'])?' AND l.enabled=1':''),[$kind,$shop]))
                    $warn[]="$key — нет товара с остатком и подходящей привязкой";
            }
            if(!empty($c['publish'])&&empty($c['categories']))$warn[]="$key — настройте категории";
        }catch(Throwable $e){$warn[]="$key — проверьте кабинет и доступ к ключам";}
    }
    foreach(cm_cfg('payments',[]) as $k=>$v)if(!empty($v['enabled'])){
        if(!cm_ready_payment($k))$warn[]="Оплата $k — проверьте реквизиты";
        if(!empty($v['sandbox']))$warn[]="Оплата $k — проверьте тестовый режим и ключи";
    }
    foreach(cm_cfg('delivery',[]) as $k=>$v)if(!empty($v['enabled'])){
        if(count(cm_methods())===1)$warn[]="Доставка $k требует онлайн-оплаты";
        foreach(match($v['driver']??''){
            'ozon-delivery'=>['point_id','shipment_method_id','client','secret'],
            'yandex-express'=>['sender','token'],default=>['url','token']
        } as $prop)if(empty($v[$prop]))$warn[]="Доставка $k — заполните $prop";
    }
    return ['version'=>APP_VERSION,'schema'=>q_val('PRAGMA user_version'),'configured_channels'=>$channels,
        'stock_rows'=>(int)q_val('SELECT count(*) FROM cm_stock'),'jobs_review'=>(int)q_val("SELECT count(*) FROM cm_job WHERE state='review'"),
        'payment_options'=>array_values(cm_methods()),'delivery_options'=>array_column(cm_delivery(),'label'),'notes'=>$warn];
}
