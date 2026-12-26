<?php
// Изменения из «Продажи → Подключения» имеют приоритет для редактируемых полей.
// Адреса адаптеров, их коды и разрешённые домены задаются только здесь.
// Шаблон. Скопируйте за пределы сайта и подключите из закрытого app/config.php.
// В репозитории и в каталоге сайта секреты хранить не следует.
if (!defined('AVTOM')) exit;
$off=['order'=>false,'question'=>false,'review'=>false,'reply'=>false,'stock'=>false,'publish'=>false,
      'since'=>0, // Фиксированная метка Unix после сверки начальных остатков
      'categories'=>[]]; // ID категории сайта => ['category'=>ID площадки,'type'=>ID типа Ozon,'defaults'=>[]]
return [
    'storefront'=>false, // Включить после настройки канонического HTTPS, почты, фоновых задач и юридических страниц
    // Включите блокировку на изолированной копии. Владелец не сможет снять её из панели.
    'network_lock'=>false,
    'network'=>false,    // Только для нового модуля «Продажи»
    'mail'=>false,       // Использует существующее подключение SMTP
    'hold_minutes'=>0,   // 0 отключает снятие резерва. 15–10080 минут только для новых заказов без открытого счёта
    'offer_ttl'=>86400,
    'supplier_interval'=>3600,
    'channels'=>[
        'wb.0'=>['warehouse'=>0]+$off,
        'ozon.0'=>['warehouse'=>0]+$off,
        'ym.0'=>['campaign'=>0]+$off,
        'avito.0'=>$off, // Только заказы, остатки, отзывы и ответы. Публикация остаётся в «Авито»
    ],
    'payments'=>[
        'yoo'=>['enabled'=>false,'shop'=>'','secret'=>'','sbp'=>false,'sandbox'=>true],
        'yandex'=>['enabled'=>false,'merchant'=>'','key'=>'','sandbox'=>true],
        'ozon'=>['enabled'=>false,'url'=>'','token'=>'','hosts'=>[]], // Адаптер по договору, см. документацию
    ],
    'delivery'=>[
        'ozon'=>['driver'=>'ozon-delivery','label'=>'Ozon ПВЗ','enabled'=>false,
            'client'=>'','secret'=>'','point_id'=>0,'shipment_method_id'=>0,'price'=>0,'limit'=>0],
        'express'=>['driver'=>'yandex-express','label'=>'Яндекс Доставка','enabled'=>false,
            'token'=>'','price'=>0,'class'=>'courier','sender'=>['address'=>['fullname'=>''],'contact'=>['name'=>'','phone'=>'']]],
        'cdek'=>['driver'=>'bridge','label'=>'СДЭК','enabled'=>false,'price'=>0,'url'=>'','token'=>''],
    ],
    'suppliers'=>[
        // Без rest используется адаптер. Пример прямого GET/POST и схема полей приведены в docs/CONNECTIONS.md.
        // 'warehouse'=>['enabled'=>false,'label'=>'Склад поставщика','url'=>'https://supplier.example.invalid/api','token'=>''],
    ],
    'ai'=>[], // ['enabled'=>false,'url'=>'https://provider.example.invalid/v1/chat/completions','key'=>'','model'=>'']
];
