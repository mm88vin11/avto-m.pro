<?php
// CLI helper for check-provider-config.py. No bootstrap, private config, database or network.
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--offline' || !ini_get('open_basedir')
    || ini_get('allow_url_fopen') || function_exists('curl_init') || function_exists('stream_socket_client')) exit(2);
define('AVTOM', true);
define('APP_DIR', dirname(__DIR__, 2).'/site/app');
define('CM_CANONICAL', true); // Assume an HTTPS test stand for validation only.
set_error_handler(static function () { throw new RuntimeException('Offline check failed'); });

function cfg(string $key, $default=null) {
    return match($key) {
        'dev' => true,
        'commerce' => ['network'=>false,'network_lock'=>true,'mail'=>false,'storefront'=>false],
        default => $default
    };
}
// These two read-only fixture lookups stand in for a verified buyer and a measured item.
// Fail closed on any other read. No SQL is executed.
function q_val(string $query, array $args) {
    if ($query==='SELECT email FROM cm_customer WHERE id=? AND verified=1' && $args === [1])
        return 'example@example.invalid';
    throw new RuntimeException('Unexpected lookup');
}
function q_one(string $query, array $args): array {
    if ($query==='SELECT * FROM cm_parcel_size WHERE product=?' && $args === [1])
        return ['length'=>28,'width'=>16,'height'=>8,'weight'=>450];
    throw new RuntimeException('Unexpected lookup');
}
require_once APP_DIR.'/commerce/core.php';

function offline_payment(string $key, array $v, array $cfg): array {
    // Reuse the production form parser and its conditional checks. Only local arrays change.
    $controls = ['enabled'=>1,'confirm'=>1,'refund_confirm'=>1,'receipt_confirm'=>1];
    $names = match($key) {
        'yoo'=>['shop','secret'], 'yandex'=>['merchant','key'],
        'ozon-checkout'=>['access','secret'], 'ozon'=>['token']
    };
    if (!empty($v['notifications'])) $names[]='notification_secret';
    $controls['credential']=array_fill_keys($names,'offline');
    if (isset($v['hosts'])) $cfg['payments'][$key]['hosts']=$v['hosts'];
    if (isset($v['adapter_host'])) $cfg['payments'][$key]['url']='https://'.$v['adapter_host'].'/offline';
    if (!empty($v['receipt'])) {
        $codes=cm_billing_vats($key);
        foreach (['vat','delivery_vat'] as $field)
            cm_require(isset($codes[$v[$field]]), "Поле $field. Выберите код НДС по справочнику оператора.");
    }
    $patch=[];
    cm_conn_payment($controls+$v,$key,$cfg,$patch);
    $config=$patch['payments'][$key]+$cfg['payments'][$key];
    $methods=[$key];
    if (!empty($config['sbp'])) $methods[]='sbp';
    foreach ($methods as $method) {
        cm_require(cm_billing_ready($method,$config),'Сверьте параметры оплаты и режим.');
        foreach ($config['hosts']??[] as $host) {
            cm_require(cm_invoice_url($method,$config,'https://'.$host.'/offline')!==null,
                'Проверьте домены платёжных переходов.');
        }
        // 3 × 100 ₽ − 1 ₽ − 2 ₽ + 200 ₽. The site's own code splits discounts and shipping.
        $order=['method'=>$method,'subtotal'=>30000,'discount'=>100,'bonus'=>200,'freight'=>20000,'total'=>49700,
            'customer'=>1,'lines'=>[['id'=>1,'sku'=>'DEMO','title'=>'Фильтр','qty'=>3,'price'=>10000]]];
        $basket=cm_billing_basket($order,$config);
        if ($method==='yandex'||!empty($config['receipt'])) {
            cm_require(count($basket['items']??[])===2,'Не удалось разделить товары и доставку.');
            if (!empty($config['receipt'])) cm_require(isset($basket['email']),'Нет контакта для чека.');
        }
    }
    return ['methods'=>$methods,'basket_positions'=>count($basket['items']??[])];
}
function offline_delivery(string $key, array $v, array $cfg): array {
    if ($key==='cdek-point') $key='new-cdek';
    if (isset($v['adapter_host'])) $cfg['delivery'][$key]['url']='https://'.$v['adapter_host'].'/offline';
    $controls=['enabled'=>1,'confirm'=>1,'label'=>'Пробная доставка',
        'credential'=>array_fill_keys(['client','secret','token'],'offline'),
        'contact'=>'Тестовый отправитель','phone'=>'+70000000000','address'=>'Условный город, склад 1'];
    $patch=[];
    $route=cm_conn_delivery($controls+$v,$key,$cfg,$patch);
    $config=$patch['delivery'][$route]+($cfg['delivery'][$route]??[]);
    if ($config['driver']==='cdek-v2') cm_cdek_config($config);
    // A zero limit on a fixed Ozon route can pass form validation but cannot cover any positive quote.
    if ($config['driver']==='ozon-delivery') cm_require(cm_cents($config['limit'])>0,
        'Поле limit. Для положительного тарифа Ozon нужен лимит выше нуля.');
    $result=['driver'=>$config['driver'],'fixed_point'=>cm_shipping_point($config)!==''];
    if (!empty($config['auto_rate'])) {
        $box=cm_point_package([['product'=>1,'sku'=>'DEMO','qty'=>2]],$config);
        $result['box']=array_intersect_key($box,array_flip(['length','width','height','weight']));
    }
    return $result;
}

$profiles=json_decode(stream_get_contents(STDIN,65537),true,8,JSON_THROW_ON_ERROR);
$results=[];
foreach ($profiles as $name=>$profile) {
    [$group,$key]=explode('.',$name,2);
    $values=array_map(static fn($v)=>is_bool($v)?(int)$v:$v,$profile);
    try {
        $facts=match($group) {
            'payments'=>offline_payment($key,$values,cm_conn_templates()),
            'delivery'=>offline_delivery($key,$values,cm_conn_templates())
        };
        $results[$name]=['ok'=>true,'facts'=>$facts];
    } catch (DomainException $e) {
        $results[$name]=['ok'=>false,'errors'=>[$e->getMessage()]];
    }
}
echo cm_json($results);
