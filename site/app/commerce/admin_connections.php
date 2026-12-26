<?php
if (!defined('AVTOM')) exit;
cm_require(is_owner(),'Подключения доступны только владельцу.');
require_once __DIR__.'/preflight.php';

function cm_conn_form(string $task,string $key='',array $extra=[]):string {
    return cm_form('conn_'.$task,['revision'=>cm_conn_read()['revision'],'key'=>$key]+$extra,'cm-stack cn-form');
}
function cm_conn_password(string $name,string $label,array $entry):string {
    $saved=!empty($entry[$name]);
    $hint=$saved?'Сохранено · введите для замены':'Введите значение';
    return '<div>'.cm_field('credential['.$name.']',$label,'','password',false,
        'autocomplete="new-password" spellcheck="false" maxlength="8192" placeholder="'.$hint.'"').
        ($saved?cm_check('remove_'.$name,'Удалить значение'):'').'</div>';
}
function cm_conn_submit(string $title,string $confirm='Подтверждаю включение и изменение настроек сервиса'):string {
    $check=$confirm===''?'':'<div class="cn-confirm">'.cm_check('confirm',$confirm).'</div>';
    return $check.'<div class="cm-actions">'.cm_button($title).'</div></form>';
}
function cm_conn_picker(string $section,array $options,string $key):void {
    echo '<nav class="cn-picker" aria-label="Выбор подключения">';
    foreach($options as $value=>$name){
        echo '<a href="?section='.$section.'&amp;key='.rawurlencode($value).'"'.($key===(string)$value?' aria-current="page"':'').'>'.h($name).'</a>';
    }
    echo '</nav>';
}
function cm_conn_category_ui(string $key,string $market,array $c):void {
    $categories=array_column(q_all('SELECT id,name FROM categories ORDER BY name'),'name','id');
    $maps=$c['categories']??[];
    $edit=cm_int($_GET['local']??0,0,2147483647);
    $map=$maps[$edit]??[];
    $json=empty($map['defaults'])?'':json_encode($map['defaults'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $confirm=!empty($c['publish'])?'Применить изменения к новым публикациям':'';
    $example=match($market){
        'ozon'=>'{"attributes": [], "vat": "0.2"}',
        'wb'=>'{"characteristics": []}',
        'ym'=>'{"parameterValues": []}'
    };
    ?>
    <section class="cm-sheet" id="categories">
        <div class="cm-row"><h2>Категории для публикации</h2><span>Связей · <?= count($maps) ?></span></div>
        <?php foreach($maps as $id=>$row): ?>
            <div class="cm-row">
                <div><b><?= h($categories[$id]??'Категория удалена') ?></b>
                    <small><?= h(CM_MARKETS[$market]) ?> · <?= h($row['category']??'—') ?><?= $market==='ozon'?' · тип '.h($row['type']??'—'):'' ?></small></div>
                <a href="?section=channels&amp;key=<?= rawurlencode($key) ?>&amp;local=<?= (int)$id ?>#categories">Изменить</a>
                <details><summary>Удалить</summary>
                    <?= cm_conn_form('remove_category',$key,['local'=>$id]) ?>
                    <?= cm_check('confirm','Удалить связь категории',false,true).cm_end('Удалить связь',false) ?>
                </details>
            </div>
        <?php endforeach ?>
        <details <?= $edit||!$maps?'open':'' ?>>
            <summary><?= $map?'Изменить связь':'Связать категорию' ?></summary>
            <?= cm_conn_form('category',$key) ?>
            <div class="cm-grid">
                <?= cm_select('local','Категория сайта',[''=>'Выберите категорию']+$categories,$edit,'required') ?>
                <?= cm_field('category',$market==='wb'?'ID предмета WB':'ID категории площадки',$map['category']??'','number',true,'min="1"') ?>
                <?php if($market==='ozon')echo cm_field('type','ID типа товара Ozon',$map['type']??'','number',true,'min="1"'); ?>
            </div>
            <details <?= $json!==''?'open':'' ?>><summary>Общие характеристики для товаров категории</summary>
                <?= cm_field('defaults','Поля API в формате JSON',$json,'textarea',false,'spellcheck="false" maxlength="24000"') ?>
                <small>Оставьте пустым для индивидуального заполнения. Пример структуры — <code><?= h($example) ?></code>. Используйте требования и ставки своей категории.</small>
            </details>
            <?= cm_conn_submit('Сохранить связь',$confirm) ?>
        </details>
    </section>
    <?php
}

$sections=['general'=>'Сайт и очередь','channels'=>'Магазины','payments'=>'Оплата','delivery'=>'Доставка','services'=>'Поставщики и ИИ','check'=>'Диагностика'];
$section=cm_text($_GET['section']??'general',24);
cm_require(isset($sections[$section]),'Выберите раздел настроек.');
$key=cm_text($_GET['key']??'',64,true);
$network=cm_cfg('network')===true;
$pending=(int)q_val("SELECT count(*) FROM cm_job WHERE state IN ('pending','retry')");
?>
<link rel="stylesheet" href="<?= asset('css/connections.css') ?>">
<script defer src="<?= asset('js/connections.js') ?>"></script>
<div class="cn-wrap">
<nav class="cn-nav" aria-label="Настройки продаж">
    <?php foreach($sections as $id=>$title): ?>
        <a href="?section=<?= $id ?>" <?= $section===$id?'aria-current="page"':'' ?>><?= $title ?></a>
    <?php endforeach ?>
</nav>
<div class="cm-row cn-overview">
    <span class="cn-status <?= $network?'cn-on':'' ?>"><?= $network?'Внешние запросы разрешены':'Внешние запросы выключены' ?></span>
    <a href="/admin/commerce/jobs">В очереди · <?= $pending ?></a>
</div>
<?php if($section==='check'):
    $report=cm_preflight(); ?>
    <section class="cm-sheet">
        <div class="cm-top"><h2>Проверка готовности</h2><a href="?section=check">Проверить ещё раз</a></div>
        <p class="cm-quiet">Локальная проверка настроек и привязок. Доступы в кабинетах, фактическую доставку писем и запуск задач нужно проверить отдельно.</p>
        <div class="cn-stats">
            <div><small>Версия сайта</small><b><?= h($report['version']) ?></b></div>
            <div><small>Схема базы</small><b><?= $report['schema'] ?></b></div>
            <div><small>Учтено товаров</small><b><?= $report['stock_rows'] ?></b></div>
            <div><small>Проверить в очереди</small><a href="/admin/commerce/jobs?state=review"><?= $report['jobs_review'] ?></a></div>
        </div>
        <div class="cm-row"><b>Оплата</b><span><?= h(implode(', ',$report['payment_options'])) ?></span></div>
        <div class="cm-row"><b>Доставка</b><span><?= h(implode(', ',$report['delivery_options'])) ?></span></div>
        <?php if($report['notes']): ?>
            <h3>Что проверить · <?= count($report['notes']) ?></h3>
            <ul class="cn-notes"><?php foreach($report['notes'] as $note)echo '<li>'.h($note).'</li>'; ?></ul>
        <?php else: ?><p class="cm-notice">Проблем в локальных настройках не найдено.</p><?php endif ?>
    </section>
    <section class="cm-sheet"><h2>Последние изменения</h2>
        <?php $events=q_all("SELECT actor,target,created FROM cm_event WHERE event='Настройки продаж' ORDER BY id DESC LIMIT 10");
        if(!$events)cm_empty('Здесь появится история изменений настроек владельцем.');
        foreach($events as $event)echo '<div class="cm-row"><b>'.h($event['target']).'</b><span>'.h($event['actor']).'</span><small>'.cm_time($event['created']).'</small></div>'; ?>
    </section>
<?php else:
    $cfg=cm_conn_merge(cm_conn_read()['patch']);
    if($section==='general'): ?>
    <section class="cm-sheet">
        <div class="cm-top"><h2>Приём заказов и обмен</h2><a href="?section=check">Проверить готовность</a></div>
        <?= cm_conn_form('general') ?>
        <div class="cn-options">
            <?php if(!empty($cfg['network_lock'])): ?>
                <p class="cm-warning">На сервере действует запрет внешнего обмена.</p>
            <?php else: ?>
                <div><?= cm_check('network','Разрешить внешние запросы',$network) ?><small>API, фоновые задания, обновление выбранных тарифов</small></div>
            <?php endif ?>
            <div><?= cm_check('mail','Отправлять письма',!empty($cfg['mail'])) ?><small>Подтверждение почты, статусы заказов и рассылки</small></div>
            <div><?= cm_check('storefront','Открыть кабинет покупателя',!empty($cfg['storefront'])) ?><small>Оформление заказа на сайте и личный кабинет</small></div>
        </div>
        <p class="cm-quiet">Сначала проверьте <a href="/admin/commerce/jobs">накопившиеся задания</a>. Для публичного кабинета нужны HTTPS, <a href="/admin/settings#mail">почта SMTP</a> и все три разрешения. На сервере запускайте <code>php app/jobs/commerce.php</code> раз в минуту.</p>
        <?php if(cfg('dev'))cm_empty('В режиме разработки доступ к кабинету определяется настройками стенда.'); ?>
        <div class="cn-divider"><h3>Резервы и предложения поставщиков</h3></div>
        <div class="cm-grid">
            <?= cm_field('hold_minutes','Снять резерв через, мин',$cfg['hold_minutes']??0,'number',true,'min="0" max="10080"') ?>
            <?= cm_field('supplier_interval','Интервал обновления цен, с',$cfg['supplier_interval']??3600,'number',true,'min="300" max="2592000" list="cn-time"') ?>
            <?= cm_field('offer_ttl','Срок действия цены, с',$cfg['offer_ttl']??86400,'number',true,'min="300" max="31536000" list="cn-time"') ?>
        </div>
        <datalist id="cn-time"><option value="300">5 минут</option><option value="900">15 минут</option><option value="3600">1 час</option><option value="86400">Сутки</option></datalist>
        <p class="cm-quiet">Задайте 0 для бессрочного резерва или от 15 до 10 080 минут для новых неоплаченных онлайн-заказов без открытого счёта. Цена должна действовать дольше интервала обновления.</p>
        <?= cm_conn_submit('Сохранить настройки','Проверил очередь и подтверждаю включение выбранных функций') ?>
    </section>
    <?php elseif($section==='channels'):
        $list=[];
        foreach(CM_MARKETS as $code=>$title)if($code!=='site')
            foreach(shop_list($code==='avito'?'avito':'mp') as $shop=>$name)$list["$code.$shop"]=$title.' · '.$name;
        $key=$key?:array_key_first($list);
        cm_require(isset($list[$key]),'Выберите действующий магазин.');
        [$market,$shop]=explode('.',$key);
        $c=$cfg['channels'][$key]??[];
        $ops=array_keys(array_filter(array_intersect_key($c,CM_CONN_FEATURES)));
        $seller=cm_conn_seller($market,(int)$shop,$ops);
        $sellerUrl=($shop?'/admin/shop/'.$shop:'/admin').($market==='avito'?'/avito/settings#av-keys':'/products/mp');
        $where=$market==='ym'?'campaign':'warehouse';
        $bindings=q_one('SELECT COUNT(*) n,COALESCE(SUM(enabled),0) active FROM cm_link WHERE market=? AND shop=?',[$market,$shop]);
        cm_conn_picker($section,$list,$key); ?>
        <section class="cm-sheet">
            <div class="cm-top"><h2><?= h($list[$key]) ?></h2><a href="<?= h($sellerUrl) ?>">Ключи и магазины</a></div>
            <div class="cm-row">
                <span><?= $seller?h(implode('. ',$seller)):'Реквизиты сохранены' ?></span>
                <a href="/admin/commerce/stock?channel=<?= rawurlencode($key) ?>">Привязки · <?= $bindings['n'] ?>, активны · <?= $bindings['active'] ?></a>
            </div>
            <?= cm_conn_form('channel',$key) ?>
            <div class="cm-grid">
                <?php if($market!=='avito')echo cm_field($where,$market==='ym'?'ID кампании Маркета':'ID склада продавца',($c[$where]??0)?:'','text',false,'inputmode="numeric" pattern="[0-9]{1,12}"'); ?>
                <?= cm_field('since','Момент сверки, Москва',!empty($c['since'])?date('Y-m-d\TH:i:s',$c['since']):'','datetime-local',false,'step="1"') ?>
            </div>
            <p class="cm-quiet">Сначала вычтите старые резервы из остатков. Заказы до момента сверки пропускаются. Площадки ограничивают глубину загрузки, обычно до 28 дней.</p>
            <div class="cn-options">
                <?php foreach(cm_conn_features($market) as $flag=>$title)echo cm_check($flag,$title,!empty($c[$flag])); ?>
            </div>
            <?php cm_empty($market==='avito'?'Чаты и публикацию объявлений откройте в разделе Авито.':'Для отправки остатка включите привязку товара. Публикация карточек требует отдельного подтверждения для каждого товара.'); ?>
            <?= cm_conn_submit('Сохранить канал','Сверил магазин и остатки, разрешаю выбранные операции') ?>
        </section>
        <?php if($market!=='avito')cm_conn_category_ui($key,$market,$c); ?>
    <?php elseif($section==='payments'):
        $key=$key?:'yoo';
        cm_require(isset(CM_CONN_PAYMENTS[$key]),'Выберите способ оплаты.');
        $api=$cfg['payments'][$key]??cm_conn_templates()['payments'][$key];
        cm_conn_picker($section,CM_CONN_PAYMENTS,$key); ?>
        <section class="cm-sheet">
            <div class="cm-top"><h2><?= CM_CONN_PAYMENTS[$key] ?></h2><span><?= !empty($api['enabled'])?'Включено':'Выключено' ?></span></div>
            <p class="cm-quiet">Сохранённые реквизиты скрыты. Оставьте поле пустым, чтобы сохранить текущее значение. Перед заменой проверьте незавершённые платежи.</p>
            <?= cm_conn_form('payment',$key) ?>
            <div class="cm-grid">
                <?php if($key==='yoo')echo cm_conn_password('shop','Номер магазина (shopId)',$api).cm_conn_password('secret','Секретный ключ',$api);
                elseif($key==='yandex')echo cm_conn_password('merchant','Номер продавца (Merchant ID)',$api).cm_conn_password('key','Ключ API Яндекс Пэй',$api);
                else echo cm_conn_password('token','Токен адаптера Ozon Pay',$api); ?>
            </div>
            <?php if($key==='yoo'): ?>
                <p>Для уведомлений ЮKassa укажите путь <code>/payment-notification</code>. Для тестовых платежей нужны реквизиты тестового магазина.</p>
            <?php elseif($key==='yandex'): ?>
                <p>Реквизиты платёжной системы выдаёт Яндекс Пэй отдельно от кабинета Маркета.</p>
            <?php else: ?>
                <p><?= cm_conn_adapter($api)&&!empty($api['hosts'])?'Адрес адаптера и домены банка заданы на сервере.':'Нужны договор с банком, адрес адаптера и разрешённые домены в закрытых настройках сервера.' ?></p>
            <?php endif ?>
            <div class="cn-options">
                <?= cm_check('enabled','Разрешить оплату',!empty($api['enabled'])) ?>
                <?php if($key==='yoo')echo cm_check('sbp','Принимать СБП',!empty($api['sbp'])); ?>
                <?php if($key!=='ozon')echo cm_check('sandbox',$key==='yoo'?'Принимать тестовые ответы':'Тестовая среда',$api['sandbox']??false); ?>
            </div>
            <?= cm_conn_submit('Сохранить способ оплаты','Проверил реквизиты и режим приёма платежей') ?>
        </section>
    <?php elseif($section==='delivery'):
        $routes=cm_conn_routes($cfg);
        $key=$key?:array_key_first($routes);
        $options=[];
        foreach($routes as $id=>$route)$options[$id]=$route['label']??$id;
        $options['new-ozon']='+ Добавить ПВЗ Ozon';
        cm_require(isset($options[$key]),'Выберите способ доставки.');
        $api=$routes[$key]??cm_conn_templates()['delivery']['ozon'];
        $driver=$api['driver']??'bridge';
        cm_conn_picker($section,$options,$key); ?>
        <section class="cm-sheet">
            <div class="cm-top"><h2><?= h(CM_CONN_DRIVERS[$driver]??'Доставка') ?></h2><span><?= !empty($api['enabled'])?'Включено':'Выключено' ?></span></div>
            <p class="cm-quiet">Для доставки нужна онлайн-оплата. Покупатель увидит название и фиксированную стоимость. Сохранённые ключи заменяются только при заполнении поля.</p>
            <?= cm_conn_form('delivery',$key) ?>
            <div class="cm-grid">
                <?= cm_field('label','Название на сайте',$api['label']??'').cm_field('price','Для покупателя, ₽',$api['price']??0,'money') ?>
                <?php if($driver==='ozon-delivery')echo cm_field('limit','Лимит с учётом страховки, ₽',$api['limit']??$api['price']??0,'money'); ?>
            </div>
            <?php if($driver==='ozon-delivery'): ?>
                <p class="cm-quiet">Укажите в названии адрес ПВЗ. Нужны отдельные ключи Ozon Доставки и способ отгрузки этого склада.</p>
                <div class="cm-grid">
                    <?= cm_field('point_id','ID пункта выдачи',($api['point_id']??0)?:'','number',false,'min="1"') ?>
                    <?= cm_field('shipment_method_id','ID способа отгрузки',($api['shipment_method_id']??0)?:'','number',false,'min="1"') ?>
                </div>
                <div class="cm-grid"><?= cm_conn_password('client','Client ID',$api).cm_conn_password('secret','Секретный ключ',$api) ?></div>
            <?php elseif($driver==='yandex-express'): ?>
                <p class="cm-quiet">Заявка Express создаётся после сборки. Подтвердите стоимость и вызов курьера в кабинете сервиса.</p>
                <?= cm_field('address','Адрес отправителя',$api['sender']['address']['fullname']??'','text',false) ?>
                <div class="cm-grid">
                    <?= cm_field('contact','Контактное лицо',$api['sender']['contact']['name']??'','text',false) ?>
                    <?= cm_field('phone','Телефон отправителя',$api['sender']['contact']['phone']??'','tel',false) ?>
                </div>
                <div class="cm-grid">
                    <?= cm_field('class','Код тарифа',$api['class']??'courier').cm_conn_password('token','Токен Яндекс Доставки',$api) ?>
                </div>
            <?php else: ?>
                <p><?= cm_conn_adapter($api)?'Адрес адаптера задан на сервере.':'Для отправки заявок задайте адрес адаптера в закрытых настройках сервера.' ?></p>
                <?= cm_conn_password('token','Токен адаптера',$api) ?>
            <?php endif ?>
            <?= cm_check('enabled','Предлагать доставку покупателям',!empty($api['enabled'])).cm_conn_submit('Сохранить доставку','Проверил тариф, данные службы и условия доставки') ?>
        </section>
    <?php elseif($section==='services'):
        $ai=$cfg['ai']??[];
        $suppliers=$cfg['suppliers']??[]; ?>
        <section class="cm-sheet">
            <div class="cm-top"><h2>Поставщики</h2><a href="/admin/commerce/suppliers">Условия и наценки</a></div>
            <p class="cm-quiet">Выберите разрешённое сервером подключение. После подключения укажите его в карточке поставщика для обновления предложений по артикулу и бренду.</p>
            <?php if(!$suppliers): ?>
                <p>Нет подключений. Укажите адрес HTTPS и схему прямого REST API или адрес адаптера в разделе <code>suppliers</code> закрытого файла настроек. Цены можно вводить вручную.</p>
            <?php else:
                $options=[];
                foreach($suppliers as $id=>$supplier)$options[$id]=$supplier['label']??$id;
                $key=$key?:array_key_first($options);
                cm_require(isset($suppliers[$key]),'Выберите поставщика из списка.');
                $api=$suppliers[$key];
                cm_conn_picker($section,$options,$key);
                if(isset($api['rest'])){
                    try{
                        $rest=cm_supplier_rest_config($api);
                        cm_empty('Прямое подключение REST · '.$rest['method'].' · JSON. Сопоставление полей задано на сервере.');
                    }catch(DomainException $e){cm_empty($e->getMessage());}
                }else cm_empty('Через адаптер поставщика · POST · JSON');
                echo cm_conn_form('supplier',$key); ?>
                <div class="cm-grid"><?= cm_field('label','Название подключения',$options[$key]).cm_conn_password('token','Токен поставщика',$api) ?></div>
                <?= cm_check('enabled','Включить подключение',$api['enabled']??!empty($api['token'])).cm_conn_submit('Сохранить подключение') ?>
            <?php endif ?>
        </section>
        <section class="cm-sheet">
            <h2>Описание и слайды с ИИ</h2>
            <p>Модель получит описание и характеристики товара при подготовке черновика. Перед публикацией проверьте факты вручную.</p>
            <?php if(!cm_conn_adapter($ai))cm_empty('Адрес API с поддержкой Chat Completions и JSON нужно добавить в раздел ai закрытого файла на сервере.'); ?>
            <?= cm_conn_form('ai') ?>
            <div class="cm-grid"><?= cm_field('model','Код модели',$ai['model']??'','text',false).cm_conn_password('key','Ключ API',$ai) ?></div>
            <?= cm_check('enabled','Использовать ИИ в карточках',$ai['enabled']??!empty($ai['key'])).cm_conn_submit('Сохранить настройки ИИ','Разрешаю передавать данные товара текстовой модели') ?>
        </section>
    <?php endif ?>
<?php endif ?>
</div>
