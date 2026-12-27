<?php
if(!defined('AVTOM'))exit;

/** Count the same actionable rows as the linked lists. Keep logistics and FBO separate. */
function cm_workday(bool $owner,?int $at=null):array {
    $at??=time();
    $today=strtotime(date('Y-m-d',$at));
    $start=strtotime('-6 days',$today);
    $days=[];
    for($i=0;$i<7;++$i){
        $key=date('Y-m-d',strtotime("+$i days",$start));
        $days[$key]=['orders'=>0,'value'=>0,'cancelled'=>0];
    }
    $zoneOffset=(int)date('Z',$at);
    $daily=q_all("SELECT strftime('%Y-%m-%d',created+?, 'unixepoch') AS stamp,
        SUM(state<>'cancelled') AS orders, SUM(CASE WHEN state<>'cancelled' THEN total ELSE 0 END) AS value,
        SUM(state='cancelled') AS cancelled FROM cm_order WHERE created BETWEEN ? AND ? GROUP BY stamp",[$zoneOffset,$start,$at]);
    foreach($daily as $day){
        $key=$day['stamp'];
        if(isset($days[$key]))$days[$key]=array_intersect_key($day,$days[$key]);
    }
    $open=q_all("SELECT state,count(*) AS n,MIN(created) AS oldest FROM cm_order
        WHERE state IN ('new','packing','packed','ready','shipped') GROUP BY state");
    $amounts=array_column($open,'n','state');
    $queue=[];
    $add=static function(string $label,string $url,int $qty,string $hint)use(&$queue){
        if($qty>0)$queue[]=['label'=>$label,'href'=>cm_page($url),'qty'=>$qty,'hint'=>$hint];
    };
    if($owner){
        $add('Проверить возвраты денег','orders?pay=refund_due',(int)q_val("SELECT count(*) FROM cm_order WHERE payment='refund_due'"),'Сверьте сумму и статус платежа');
        $add('Устранить дефицит','stock?status=debt',(int)q_val('SELECT count(*) FROM cm_stock WHERE qty<0'),'Сверьте остаток и открытые заказы');
        $add('Разобрать сбои обмена','jobs?state=review',(int)q_val("SELECT count(*) FROM cm_job WHERE state='review'"),'Проверьте ответ площадки до повтора');
    }
    $add('Открыть новые заказы','orders?state=new',$amounts['new']??0,'Проверьте оплату и лист подбора');
    $add('Продолжить сборку','orders?state=packing',$amounts['packing']??0,'Отметьте собранные позиции');
    $add('Передать собранные заказы','orders?state=packed',$amounts['packed']??0,'Проверьте способ получения и наклейки');
    $add('Проверить самовывоз','orders?state=ready',$amounts['ready']??0,'Перед выдачей сверьте оплату');
    $add('Рассмотреть заявки на возврат','returns?state=new',(int)q_val("SELECT count(*) FROM cm_return WHERE state='new'"),'Откройте заказ и посмотрите причину');
    $add('Проверить принятые возвраты','returns?state=received',(int)q_val("SELECT count(*) FROM cm_return WHERE state='received'"),'Проверьте осмотр и сумму к возврату');
    $add('Уточнить поставки','requests?state=new',(int)q_val("SELECT count(*) FROM cm_request WHERE state='new'"),'Проверьте цену и срок у поставщика');
    $add('Ответить покупателям','messages?status=open',(int)q_val("SELECT count(*) FROM cm_thread WHERE state='open' AND head=1"),'Вопросы, отзывы и чаты без ответа');
    $focus=q_all("SELECT id,created,market,shop,total,payment,state FROM cm_order
        WHERE state IN ('new','packing','packed','ready') ORDER BY created,id LIMIT 6");
    return ['days'=>$days,'states'=>$amounts,'queue'=>$queue,'focus'=>$focus];
}

function cm_business_links(array $tabs,string $tab,array $params):array {
    $sections=[
        'Обзор'=>['overview'=>'Обзор'],
        'Заказы'=>['orders'=>'Все заказы','settlement'=>'Сверка заказов','requests'=>'Запросы поставки','fbo'=>'Склады площадок','returns'=>'Возвраты'],
        'Товары и склад'=>['stock'=>'Остатки','inventory'=>'Сверка остатков','packages'=>'Комплекты','purchase'=>'Закупки','suppliers'=>'Поставщики','cards'=>'Карточки'],
        'Клиенты'=>['messages'=>'Переписка','crm'=>'Клиенты и акции','crm?marketing=history'=>'Рассылки'],
        'Финансы'=>['finance'=>'Доходы и расходы','cost'=>'Цены и маржа','finance?compare=1'=>'Динамика прибыли','finance?report=0'=>'Отчёты площадок'],
        'Обмен данными'=>['connections'=>'Подключения','jobs'=>'Очередь'],
    ];
    $current=match(true){
        $tab==='finance'&&isset($params['compare'])=>'finance?compare=1',
        $tab==='finance'&&isset($params['report'])=>'finance?report=0',
        $tab==='crm'&&isset($params['marketing'])=>'crm?marketing=history',
        default=>$tab
    };
    $nav=[];$sub=[];$active='';
    foreach($sections as $title=>$links){
        $visible=array_filter($links,fn($v)=>isset($tabs[explode('?',$v)[0]]),ARRAY_FILTER_USE_KEY);
        if(!$visible)continue;
        $first=array_key_first($visible);
        $nav[$first]=count($visible)===1?reset($visible):$title;
        if(isset($visible[$current])){
            $active=$first;
            if(count($visible)>1)$sub=$visible;
        }
    }
    return compact('nav','sub','active','current');
}
function cm_business_nav(array $tabs,string $tab):void {
    $v=cm_business_links($tabs,$tab,$_GET);
    echo '<nav class="biz-nav" aria-label="Управление продажами" id="sales-nav"><div class="biz-main">';
    foreach($v['nav'] as $key=>$label){
        $highlight=$key===$v['active'];
        $dest=$highlight&&$v['sub']?$v['current']:$key;
        echo '<a href="'.h(cm_page($dest)).'"'.($highlight?' aria-current="'.($v['sub']?'location':'page').'"':'').'>'.h($label).'</a>';
    }
    echo '</div>';
    if($v['sub']){
        echo '<div class="biz-local">';
        foreach($v['sub'] as $key=>$label)
            echo '<a href="'.h(cm_page($key)).'"'.($key===$v['current']?' aria-current="page"':'').'>'.h($label).'</a>';
        echo '</div>';
    }
    echo '</nav>';
}
