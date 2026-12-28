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

$sections=['general'=>'Сайт и очередь','channels'=>'Магазины','payments'=>'Оплата','delivery'=>'Доставка','services'=>'Поставщики и ИИ','check'=>'Диагностика','trial'=>'Пробная продажа'];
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
<?php if($section==='trial'):
    require __DIR__.'/admin_trial.php';
elseif($section==='check'):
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
        <div class="cm-row"><b>Очередь</b><a href="/admin/commerce/jobs">К обработке · <?= $report['ready_now'] ?></a>
        <span>Последний завершённый запуск · <?= $report['last_cycle']?cm_time($report['last_cycle']):'пока не зарегистрирован' ?></span></div>
        <div class="cm-row"><b>Оплата</b><span><?= h(implode(', ',$report['payment_options'])) ?></span></div>
        <div class="cm-row"><b>Доставка</b><span><?= h(implode(', ',$report['delivery_options'])) ?></span></div>
        <?php if($report['notes']): ?>
            <h3>Что проверить · <?= count($report['notes']) ?></h3>
            <ul class="cn-notes"><?php foreach($report['notes'] as $note)echo '<li>'.h($note).'</li>'; ?></ul>
        <?php else: ?><p class="cm-notice">Проблем в локальных настройках не найдено.</p><?php endif ?>
    </section>
    <div class="cm-actions"><a class="cm-button" href="?section=trial">Проверить продажу без списания</a></div>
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
        $ops=array_keys(array_filter(array_intersect_key($c,cm_conn_features($market))));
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
                <?php if($market!=='avito')echo cm_field($where,$market==='ym'?'ID кампании Маркета':'ID склада продавца',($c[$where]??0)?:'','text',false,'inputmode="numeric" pattern="[0-9]{1,19}"'); ?>
                <?= cm_field('since','Момент сверки, Москва',!empty($c['since'])?date('Y-m-d\TH:i:s',$c['since']):'','datetime-local',false,'step="1"') ?>
            </div>
            <p class="cm-quiet">Сначала вычтите старые резервы из остатков. Заказы до момента сверки пропускаются. Площадки ограничивают глубину загрузки, обычно до 28 дней.</p>
            <div class="cn-options">
                <?php foreach(cm_conn_features($market) as $flag=>$title)echo cm_check($flag,$title,!empty($c[$flag])); ?>
            </div>
            <?php cm_empty($market==='avito'?'Для диалогов нужны права мессенджера и доступ к собственному профилю. Публикация остаётся в разделе «Авито».':'Для отправки остатка включите привязку товара. Публикация карточек требует отдельного подтверждения для каждого товара.'); ?>
            <?php if($market==='ym'): ?><p>Для нового магазина сохраните ID кампании без передачи остатков. Затем <a href="/admin/commerce/inventory?channel=<?= rawurlencode($key) ?>">проверьте склад Маркета</a> и включите обмен.</p><?php endif ?>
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
                elseif($key==='ozon-checkout')echo cm_conn_password('access','Идентификатор токена (accessKey)',$api)
                    .cm_conn_password('secret','Секретный ключ (secretKey)',$api).cm_conn_password('notification_secret','Секрет уведомлений, если подключены',$api);
                else echo cm_conn_password('token','Токен адаптера Ozon Pay',$api); ?>
            </div>
            <?php if($key==='yoo'): ?>
                <p>Для уведомлений ЮKassa укажите путь <code>/payment-notification</code>. Для тестовых платежей нужны реквизиты тестового магазина.</p>
            <?php elseif($key==='yandex'): ?>
                <p>Реквизиты платёжной системы выдаёт Яндекс Пэй отдельно от кабинета Маркета.</p>
            <?php elseif($key==='ozon-checkout'): ?>
                <p>Токен создаётся в кабинете эквайринга Ozon Банка для одного магазина. Для уведомлений укажите путь <code>/payment-notification</code>.</p>
                <p><?= cm_billing_hosts($api)?'Домены платёжных ссылок заданы на сервере.':'Перед включением попросите специалиста добавить домены платёжных ссылок из договора в закрытые настройки.' ?></p>
            <?php else: ?>
                <p><?= cm_conn_adapter($api)&&cm_billing_hosts($api)?'Адрес адаптера и домены банка заданы на сервере.':'Нужны договор с банком, адрес адаптера и разрешённые домены в закрытых настройках сервера.' ?></p>
            <?php endif ?>
            <div class="cn-options">
                <?= cm_check('enabled','Разрешить оплату',!empty($api['enabled'])) ?>
                <?php if($key==='yoo')echo cm_check('sbp','Принимать СБП',!empty($api['sbp'])); ?>
                <?php if($key!=='ozon')echo cm_check('sandbox',$key==='yandex'?'Тестовая среда':'Тестовые реквизиты по договору',$api['sandbox']??false); ?>
            </div>
            <?php if($key!=='ozon'):
                $codes=[''=>'Выберите код']+cm_billing_vats($key); ?>
                <details <?= !empty($api['receipt'])?'open':'' ?>><summary>Данные для чека</summary>
                    <p>Подходит для немаркированных товаров с одной ставкой НДС. Доставка идёт отдельной услугой. Для предоплаты заранее согласуйте с кассой порядок окончательного расчёта и возврата.</p>
                    <p class="cm-quiet">Используйте коды НДС выбранной системы. Коды ЮKassa и Яндекс Пэй различаются.</p>
                    <div class="cm-grid">
                        <?= cm_select('vat','НДС товаров',$codes,$api['vat']??'').cm_select('delivery_vat','НДС доставки',$codes,$api['delivery_vat']??'') ?>
                    </div>
                    <?= cm_check('receipt','Передавать позиции и почту покупателя для чека',!empty($api['receipt'])) ?>
                    <?= cm_check('receipt_confirm','Подтверждаю подключение фискализации и коды НДС по договору') ?>
                </details>
            <?php endif ?>
            <?php if($key!=='ozon'): ?>
                <details <?= !empty($api['refund_api'])?'open':'' ?>><summary>Возврат денег через платёжный сервис</summary>
                    <p>Владелец сможет отправить выплату по отменённому заказу или осмотренной заявке. Для каждого возврата потребуется отдельно ввести сумму и подтвердить операцию.</p>
                    <?php if($key==='yandex'): ?><p>Для Яндекс Пэй доступна только отдельная касса. Если в платёж передаётся чек, оформляйте возврат в кабинете оператора.</p><?php endif ?>
                    <?= cm_check('refund_api','Разрешить владельцу возвращать деньги через API',!empty($api['refund_api'])) ?>
                    <?= cm_check('refund_confirm','Проверил права, условия договора и порядок оформления возвратных чеков') ?>
                </details>
            <?php endif ?>
            <?= cm_conn_submit('Сохранить способ оплаты','Проверил реквизиты и режим приёма платежей') ?>
        </section>
    <?php elseif($section==='delivery'):
        $routes=cm_conn_routes($cfg);
        $key=$key?:array_key_first($routes);
        $options=[];
        foreach($routes as $id=>$route)$options[$id]=$route['label']??$id;
        $options['new-cdek']='+ Добавить ПВЗ СДЭК';
        $options['new-ozon']='+ Добавить ПВЗ Ozon';
        cm_require(isset($options[$key]),'Выберите способ доставки.');
        $api=$routes[$key]??cm_conn_templates()['delivery'][$key==='new-cdek'?'cdek-v2':'ozon'];
        $driver=$api['driver']??'bridge';$dynamic=!empty($api['dynamic_points']);
        cm_conn_picker($section,$options,$key); ?>
        <section class="cm-sheet">
            <div class="cm-top"><h2><?= h(CM_CONN_DRIVERS[$driver]??'Доставка') ?></h2><span><?= !empty($api['enabled'])?'Включено':'Выключено' ?></span></div>
            <p class="cm-quiet">Для доставки нужна онлайн-оплата. Сохранённые ключи заменяются только при заполнении поля.</p>
            <?= cm_conn_form('delivery',$key) ?>
            <div class="cm-grid">
                <?= cm_field('label','Название на сайте',$api['label']??'').cm_field('price','Для покупателя, ₽',$api['price']??0,'money') ?>
                <?php if(in_array($driver,['ozon-delivery','cdek-v2'],true))echo cm_field('limit','Лимит с учётом страховки, ₽',$api['limit']??$api['price']??0,'money'); ?>
            </div>
            <?php if($driver==='cdek-v2'): ?>
                <p class="cm-quiet">Нужен договор интернет-магазина СДЭК в рублях. Укажите код тарифа по договору. Стоимость и срок проверим по фактической упаковке перед отправкой.</p>
                <div class="cm-grid">
                    <?= cm_conn_password('client','Идентификатор аккаунта',$api).cm_conn_password('secret','Секретный ключ',$api) ?>
                    <?= cm_field('from_code','Код города отправителя СДЭК',($api['from_code']??0)?:'','number',false,'min="1"') ?>
                    <?= cm_field('address','Адрес отправителя',$api['address']??'','text',false,'maxlength="255"') ?>
                    <?= cm_field('contact','Контакт отправителя',$api['contact']??'','text',false,'maxlength="80"') ?>
                    <?= cm_field('phone','Телефон отправителя',$api['phone']??'','tel',false) ?>
                    <?= cm_field('tariff','Код тарифа',($api['tariff']??0)?:'','number',false,'min="1"') ?>
                    <?php if(!$dynamic)echo cm_field('point','Код ПВЗ для получения',$api['point']??'','text',$key==='new-cdek','maxlength="32"') ?>
                </div>
                <?php if(!$dynamic): ?><p class="cm-quiet">Для курьера оставьте код ПВЗ пустым. Для пункта выдачи укажите его город и адрес в названии на сайте. Сверьте адрес, который вернёт СДЭК при расчёте.</p><?php endif ?>
            <?php elseif($driver==='ozon-delivery'): ?>
                <p class="cm-quiet">Нужны отдельные ключи Ozon Доставки и способ отгрузки этого склада.</p>
                <div class="cm-grid">
                    <?php if(!$dynamic)echo cm_field('point_id','ID пункта выдачи',($api['point_id']??0)?:'','number',false,'min="1"') ?>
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
            <?php if(in_array($driver,['cdek-v2','yandex-express'],true)): ?>
                <?= cm_check('status_push','Ускорять проверку статуса по уведомлению перевозчика',!empty($api['status_push'])) ?>
                <small><?= $driver==='cdek-v2'?'Подключите ORDER_STATUS в СДЭК с адресом сайта и путём /shipping-notification.':'Адрес для уведомлений будет передан для новых заявок Яндекс Доставки.' ?> Статус проверяется по API.</small>
            <?php endif ?>
            <?php if($dynamic): ?>
                <h3>Стоимость доставки в ПВЗ</h3>
                <p>Покупатель ищет пункт выдачи по адресу. С фиксированной ценой применяется сумма «Для покупателя». При расчёте у перевозчика магазин запрашивает стоимость доставки со страховкой для каждой корзины.</p>
                <?= cm_check('auto_rate','Рассчитывать цену у перевозчика по размерам товаров',!empty($api['auto_rate'])) ?>
                <div class="cm-grid">
                    <?= cm_field('tare','Масса внешней упаковки, г',$api['tare']??0,'number',false,'min="0" max="50000"') ?>
                    <?= cm_field('padding','Запас с каждой стороны, см',$api['padding']??0,'number',false,'min="0" max="50"') ?>
                </div>
                <small>Позиции складываем друг на друга в одну посылку. Для расчёта нужны размеры и масса каждой детали. При нехватке данных способ с расчётом будет недоступен для этой корзины.</small>
            <?php endif ?>
            <?= cm_check('enabled','Предлагать доставку покупателям',!empty($api['enabled'])).cm_conn_submit('Сохранить доставку','Проверил тариф, данные службы и условия доставки') ?>
        </section>
        <?php if($driver==='ozon-delivery')require __DIR__.'/admin_ozon_methods.php'; ?>
        <?php if($dynamic)require __DIR__.'/admin_points.php'; ?>
    <?php elseif($section==='services'):
        $ai=$cfg['ai']??[];
        $suppliers=$cfg['suppliers']??[]; ?>
        <section class="cm-sheet">
            <div class="cm-top"><h2>Поставщики</h2><div class="cm-actions"><a href="/admin/commerce/suppliers">Условия и наценки</a><a href="/admin/commerce/suppliers?mapping=1">Настроить поля API</a></div></div>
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
                        cm_empty('Прямое подключение REST · '.$rest['method'].' · JSON. '.(isset($api['mapping'])?'Поля ответа настроены владельцем.':'Используется схема ответа с сервера.'));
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
