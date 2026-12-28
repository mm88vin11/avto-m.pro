<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Настройки API доступны владельцу.');
$state=cm_conn_read();
$apis=cm_conn_merge($state['patch'])['suppliers']??[];
$options=[];
foreach($apis as $code=>$api)if(is_array($api['rest']??null))$options[$code]=$api['label']??$code;
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Поля ответа поставщика</h2><div class="cm-actions"><a href="/admin/commerce/suppliers">Прайсы</a><a href="/admin/commerce/connections?section=services">Подключения</a></div></div>
<?php if(!$options): ?>
<p>В закрытых настройках пока нет прямого REST API поставщика. Попросите специалиста указать код поставщика, защищённый адрес и параметры запроса. Затем здесь можно проверить поля ответа на примере JSON.</p>
<a href="/admin/commerce/suppliers">Работать с прайсами CSV</a></section>
<?php return;endif;
$key=cm_text($_GET['key']??array_key_first($options),64);
cm_require(isset($options[$key]),'Выберите прямое подключение поставщика.');
$api=$apis[$key];
$revision=cm_supplier_revision($state,$api);
$route=cm_page('suppliers').'?mapping=1&key='.rawurlencode($key);
$base=compact('key','revision');
$preview=$result['supplier_preview']??null;
$map=$preview['mapping']??$api['mapping']??$api['rest'];
$fields=$map['fields']??[];
$min=max(300,(int)cm_cfg('supplier_interval',3600));
$ttl=(int)cm_cfg('offer_ttl',86400);
$interval=max($min,(int)($map['interval']??0));
$active=!isset($api['enabled'])||$api['enabled'];
?>
<form method="get" class="cm-actions"><?= cm_hidden('mapping',1).cm_select('key','Подключение',$options,$key).cm_button('Открыть',false) ?></form>
<div class="cm-row"><strong><?= h($options[$key]) ?></strong><span><?= $active?'Подключение включено':'Подключение выключено' ?></span><span><?= isset($api['mapping'])?'Поля заданы владельцем':'Поля из настроек сервера' ?></span></div>
<?php if(!$preview)try{cm_supplier_rest_config($api);}catch(DomainException $e){ ?>
<p class="cm-warning"><?= h($e->getMessage()) ?></p>
<?php } ?>
<p>Период обновления <?= $interval ?> с. Цена действует <?= $ttl ?> с. Очередь подбирает до 30 предложений за проход. Ручной запрос и поиск нового артикула выполняются отдельно.</p>
<?php if($interval>=$ttl): ?><p class="cm-warning">К следующему обновлению цена может устареть. Уменьшите интервал или проверьте срок действия цены в настройках.</p><?php endif ?>
</section>
<?php if($preview):
    $row=$preview['row'];
    $impact=cm_supplier_impact($key,$row);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Проверка по примеру</h2><a href="#mapping">Исправить поля</a></div>
<div class="cm-row"><div><strong><?= h($row['title']) ?></strong><small><?= h($row['brand'].' · '.$row['sku']) ?></small></div>
<div><strong><?= cm_rub(cm_cents($row['cost'])) ?></strong><small>Закупка за штуку</small></div><span><?= $row['qty'] ?> шт.</span><span>Поставка <?= $row['days'] ?> дн.</span></div>
<div class="cm-row"><span>Склад · <?= h($map['warehouse']!==''?$map['warehouse']:'без фильтра') ?></span><span>Цена · <?= CM_SUPPLIER_COST[$map['cost_unit']] ?></span><span>Срок · <?= CM_SUPPLIER_LEAD[$map['lead_unit']] ?></span></div>
<?php if(!empty($row['attributes'])): ?>
<h3>Распознано характеристик · <?= count($row['attributes']) ?></h3>
<?php foreach($row['attributes'] as $a): ?><div class="cm-row"><span><?= h($a['code']) ?></span><b><?= h($a['value'].' '.$a['unit']) ?></b></div><?php endforeach ?>
<?php elseif(isset($map['fields']['attributes'])): ?><p>Совпадений с характеристиками каталога нет. Сверьте коды, типы и единицы измерения.</p><?php endif ?>
<?php if($impact['suppliers']): ?>
<h3>С учётом наценки и запаса по сроку</h3>
<?php foreach(array_slice($impact['suppliers'],0,20) as $s): ?>
<div class="cm-row"><div><b><?= h($s['name']) ?></b><small>Текущая закупка <?= cm_rub($s['cost']) ?></small></div>
<span><?= $s['visible']&&$row['qty']?'Для покупателя':'Витрина скрыта' ?> · <?= cm_rub($s['retail']) ?></span><span><?= $s['eta'] ?> дн.</span></div>
<?php endforeach;else:cm_empty('К этому подключению пока не привязан поставщик. После проверки выберите его в разделе «Поставщики и наценки».');endif ?>
<?php if($impact['parts']): ?>
<h3>Как изменится себестоимость по составу</h3>
<?php foreach(array_slice($impact['parts'],0,20) as $part): ?>
<div class="cm-row"><div><a href="/admin/commerce/cost?sku=<?= rawurlencode($part['sku']) ?>"><?= h($part['sku']) ?></a><small><?= h($part['name']) ?></small></div>
<span>Сейчас <?= cm_rub($part['initial']) ?></span><span>По примеру <?= cm_rub($part['projected']) ?></span>
<span><?= $part['oldest']!==null&&$part['oldest']<time()-$ttl?'Другие цены устарели':'Можно собрать '.$part['capacity'].' шт.' ?></span></div>
<?php endforeach;endif ?>
<?php if(count($impact['suppliers'])>20||count($impact['parts'])>20)cm_empty('Для каждого списка показаны первые 20 строк.'); ?>
<p>Пример не попадёт в прайс. После сохранения новая схема будет применяться к ответам API. При обновлении изменятся закупочные цены и расчёты по составу. Остатки и цены продажи в магазине сохранятся.</p>
<?= cm_form('supplier_rest_save',$base+['review'=>$preview['review']],'cm-stack',$route)
    .cm_check('confirm','Сверил цену, количество, склад и срок. Применить проверенную схему к этому подключению.',false,true)
    .cm_end('Сохранить проверенную схему') ?>
</section>
<?php endif;
$retry=($_POST['task']??'')==='supplier_rest_preview'&&($_POST['key']??null)===$key&&($_POST['revision']??null)===$revision;
$input=static fn($name,$default='')=>$retry&&is_string($_POST[$name]??null)?$_POST[$name]:$default;
if($retry&&is_array($_POST['column']??null))$fields=array_filter($_POST['column'],'is_string');
?>
<section class="cm-sheet" id="mapping">
<h2>Сопоставить поля JSON</h2>
<p>Используйте точные имена полей из документации. Точка в имени относится к полю. Для вложенных списков укажите путь по одному ключу в строке.</p>
<?= cm_form('supplier_rest_preview',$base,'cm-stack',$route) ?>
<?= cm_field('path','Путь к списку предложений, пусто для верхнего уровня',$input('path',implode("\n",$map['rows']??[])),'textarea',false,'maxlength="1000" spellcheck="false"') ?>
<div class="cm-grid">
<?php foreach(CM_SUPPLIER_FIELDS as $field=>$label)echo cm_field('column['.$field.']',$label,$fields[$field]??($field==='attributes'?'':$field),'text',!in_array($field,['description','attributes'],true),'maxlength="100" spellcheck="false"') ?>
</div>
<div class="cm-grid">
<?= cm_select('cost_unit','Цена в ответе',CM_SUPPLIER_COST,$input('cost_unit',$map['cost_unit']??'rub'))
    .cm_select('lead_unit','Срок в ответе',CM_SUPPLIER_LEAD,$input('lead_unit',$map['lead_unit']??'days')) ?>
</div>
<small>Описание и характеристики необязательны. Для характеристик укажите поле со списком значений. Принимаем точный код или название из справочника, значение и единицу измерения.</small>
<small>Принимаем только валюту RUB и остатки в штуках. Часы округляются вверх до целого дня.</small>
<div class="cm-grid">
<?= cm_field('warehouse_column','Поле склада',$input('warehouse_column',$map['warehouse_column']??''),'text',false,'maxlength="100"')
    .cm_field('warehouse','Точный код склада',$input('warehouse',$map['warehouse']??''),'text',false,'maxlength="100"')
    .cm_field('interval','Период обновления, с',$input('interval',($map['interval']??0)?:''),'number',false,'min="'.$min.'" max="2592000" placeholder="Общий · '.$min.'"') ?>
</div>
<small>Для нескольких предложений на один артикул и бренд выберите один склад. Пустой период означает общее расписание. Минимум <?= $min ?> с.</small>
<h3>Проверка без обращения к поставщику</h3>
<div class="cm-grid"><?= cm_field('sku','Артикул из примера',$input('sku'),'text',true,'maxlength="100"').cm_field('brand','Бренд из примера',$input('brand'),'text',true,'maxlength="100"') ?></div>
<p>Удалите ключи доступа и персональные данные. Пример используется только для проверки. Для повторной проверки вставьте его заново.</p>
<?= cm_field('sample','Обезличенный ответ JSON до 256 КБ','','textarea',true,'maxlength="262144" autocomplete="off" spellcheck="false"')
    .cm_end('Проверить на примере',!$preview) ?>
<?php if(isset($api['mapping'])): ?>
<details><summary>Вернуть поля из настроек сервера</summary>
<?= cm_form('supplier_rest_reset',$base,'cm-stack',$route)
    .cm_check('confirm','Удалить схему владельца, фильтр склада и особый период обновления для этого подключения',false,true)
    .cm_end('Вернуть схему сервера',false) ?>
</details>
<?php endif ?>
</section>
