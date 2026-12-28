<?php
if(!defined('AVTOM'))exit;
$base=cm_page('fbo');
$channels=cm_fbo_channels();$enabled=cm_fbo_channels(true);
[$where,$params,$missing,$filter]=cm_fbo_filter($_GET);
$href=fn($extra=[])=>h($base.'?'.http_build_query(array_filter($extra+$filter,fn($v)=>$v!=='')));
if($id):
    require_once __DIR__.'/unified_orders.php';
    echo cm_unified_back($_GET,'platform',$id);
    $o=q_one('SELECT * FROM cm_fbo WHERE id=?',[$id]);
    cm_require($o,'Заказ площадки не найден.');
    $market=$o['market'];$channel=$market.'.'.$o['shop'];
    $lines=q_all('SELECT * FROM cm_fbo_items WHERE sale=? ORDER BY id',[$id]);
?>
<div class="cm-top"><a href="<?= $href(['page'=>max(1,(int)($_GET['page']??1))]) ?>">← К заказам со складов площадок</a>
<span><?= h($channels[$channel]??$channel) ?></span></div>
<section class="cm-sheet">
<div class="cm-row"><h2><?= $market==='ozon'?'Отправление':'Заказ' ?> №<?= h($o['remote']) ?></h2>
<strong><?= CM_FBO_STATE[$o['state']] ?></strong></div>
<div class="cm-row"><span><?= $o['source']?'Заказ':'Операция' ?> от <?= cm_time($o['created']) ?> МСК</span>
<?php if($o['parent_no']!==''): ?><span><?= $market==='wb'?'Корзина':'Заказ' ?> №<?= h($o['parent_no']) ?></span><?php endif ?>
<?php if($o['warehouse']!==''): ?><span><?= h($o['warehouse']) ?></span><?php endif ?>
<small><?= h($o['status']) ?></small></div>
<?php if($o['issue']!==''): ?><p class="cm-warning"><?= h($o['issue']) ?></p><?php endif ?>
<?php foreach($lines as $line): ?>
<div class="cm-row">
<div><b><?= h($line['title']?:$line['remote']) ?></b><small><?= $market==='wb'?'Артикул WB':'Код продавца' ?> · <?= h($line['remote']) ?>
<?= $line['article']!==''?' · '.h($line['article']):'' ?></small></div>
<?php if($line['product']): ?>
<a href="<?= cm_page('stock').'?sku='.rawurlencode($line['sku']) ?>"><?= h($line['sku']) ?></a>
<?php if(is_owner()): ?><a href="<?= cm_page('cost').'?sku='.rawurlencode($line['sku']).'&amp;channel='.rawurlencode($channel) ?>">Расчёт цены</a><?php endif ?>
<?php elseif($market==='wb'): ?>
<?php if(admin_can('marketplaces')): ?><a href="<?= $o['shop']?'/admin/shop/'.$o['shop'].'/products/mp':'/admin/products/mp' ?>">Сверить карточку WB</a><?php else: ?><span>Нет привязки</span><?php endif ?>
<?php else: ?><a href="<?= cm_page('stock') ?>">Проверить привязку</a><?php endif ?>
<span><?= $line['qty'] ?> шт.</span><b><?= cm_rub($line['amount']) ?></b>
</div>
<?php endforeach ?>
<div class="cm-row"><span>Сумма товаров</span><strong><?= cm_rub($o['total']) ?></strong></div>
<?php cm_empty(match($market){
    'wb'=>'Предварительная цена после скидки продавца. Сверьте с отчётом о реализации. Отсутствие отмены ещё не подтверждает продажу.',
    'ym'=>'В сумму товаров входят платёж покупателя и баллы Плюса. Доставка и вознаграждения в неё не входят.',
    'ozon'=>'Сумма указана за товары в этом отправлении. Один заказ может включать несколько отправлений.'});
if($o['total']===null)cm_empty('Площадка не передала полную сумму. Сверьте её в кабинете.');
cm_empty('Заказ обслуживает площадка. Остатки магазина и касса не меняются.'); ?>
</section>
<section class="cm-sheet">
<h2><?= $o['checked']===$o['revision']?'Сверено с площадкой':($o['checked']?'После сверки данные изменились':'Сверка с площадкой') ?></h2>
<?php if(is_owner()&&$o['checked']!==$o['revision']): ?>
<p>Сравните статус, состав и сумму с кабинетом продавца. Укажите номер отчёта или дату проверки без личных данных.</p>
<?= cm_form('fbo_check',['id'=>$id,'revision'=>$o['revision']],'cm-actions').cm_field('note','Основание сверки','','text',true,'maxlength="250"').cm_end('Подтверждаю сверку') ?>
<?php endif ?>
<h3>История изменений</h3>
<?php foreach(q_all('SELECT * FROM cm_fbo_history WHERE sale=? ORDER BY id DESC',[$id]) as $event): ?>
<div class="cm-row"><div><?= h($event['note']) ?><small><?= h($event['actor']) ?> · <?= cm_time($event['created']) ?></small></div>
<span><?= h($event['status']) ?></span><strong><?= cm_rub($event['total']) ?></strong></div>
<?php endforeach ?>
</section>
<?php return;endif;

$s=cm_fbo_summary($filter);
$page=cm_int($_GET['page']??1,1,10000000);
$offset=($page-1)*40;
$orders=q_all("SELECT o.id,o.remote,o.created,o.market,o.shop,o.state,o.qty,o.total,o.issue,o.checked,o.revision,
    o.source IS NULL AS proxy,$missing AS unlinked FROM cm_fbo o WHERE $where ORDER BY o.created DESC,o.id DESC LIMIT 40 OFFSET $offset",$params);
$reviews=[''=>'Все записи','unchecked'=>'Ждут сверки','checked'=>'Сверены','missing'=>'Нет привязки','issue'=>'Проверить данные'];
?>
<div class="cm-top"><p>Здесь заказы, которые собирает площадка. Остатки магазина не меняются.</p><div class="cm-actions"><?php if(is_owner()): ?><a class="cm-button" href="<?= cm_page('orders') ?>?unified=1">Общая лента заказов</a><?php endif ?>
<a href="<?= cm_page('orders') ?>">Заказы для сборки в магазине</a></div></div>
<?php if(is_owner()):
    $sync=q_all('SELECT * FROM cm_fbo_sync ORDER BY channel,lane');
    $errors=count(array_filter($sync,fn($stream)=>isset($enabled[$stream['channel']])&&$stream['error']!==''));
?>
<section class="cm-sheet">
<details <?= (!$enabled||$errors||!$s['orders']&&!$params)?'open':'' ?>>
<summary>Загрузка и история<?= $errors?' · ошибок '.$errors:'' ?></summary>
<div class="cm-stack">
<div class="cm-row"><h2>Подключено магазинов · <?= count($enabled) ?></h2><a href="<?= cm_page('connections') ?>?section=channels">Настроить магазины</a></div>
<?php if(!$enabled): ?>
<p>В «Подключениях» выберите магазин и включите получение заказов со складов площадки. Для Wildberries нужен доступ к статистике. Маркет загружает заказы FBY из всех кампаний кабинета.</p>
<?php else: ?>
<?php if(!cm_cfg('network'))cm_empty('Внешние подключения отключены. Проверьте настройки сайта и очереди.'); ?>
<p>Фоновая задача читает заказы Ozon и Маркета за последние 30 дней, Wildberries за 7 дней. Для сверки более ранних заказов укажите период ниже.</p>
<?php foreach($sync as $stream):
    $key=$stream['channel'];if(!isset($enabled[$key]))continue;
    $run=json_decode($stream['run'],true);
    $done=$run&&$run['until']===$run['start'];
?>
<div class="cm-row"><div><b><?= h($enabled[$key]) ?> · <?= $stream['lane']==='live'?'Обновление':'История' ?></b>
<?php if($run): ?><small><?= date('d.m.Y',$run['start']).' — '.date('d.m.Y',$run['end']) ?> · строк получено <?= $run['count'] ?></small><?php endif ?>
<?php if($stream['updated']): ?><small>Последняя успешная загрузка · <?= cm_time($stream['updated']) ?></small><?php endif ?></div>
<?php if($stream['error']!==''): ?><span role="alert"><?= h($stream['error']) ?> Повтор через 5 минут.</span>
<?php elseif($done): ?><span>Период загружен</span>
<?php elseif($run): ?><span>В работе · <?= date('d.m.Y',$run['until']-1) ?></span>
<?php else: ?><span>В очереди</span><?php endif ?></div>
<?php endforeach ?>
<?= cm_form('fbo_refresh',[],'cm-actions').cm_select('channel','Магазин',$enabled,$filter['channel']).cm_end('Обновить последние заказы',false) ?>
<h3>Загрузить историю</h3>
<?php cm_empty('Период до 366 дней включительно. Для WB доступны последние 90 дней. Время московское. Повторная загрузка обновит уже полученные заказы.'); ?>
<?= cm_form('fbo_history',[],'cm-stack').'<div class="cm-grid">'.cm_select('channel','Магазин',$enabled,$filter['channel'])
    .cm_field('from','С даты',date('Y-m-d',strtotime('-29 days')),'date',true,'max="'.date('Y-m-d').'"')
    .cm_field('to','По дату',date('Y-m-d'),'date',true,'max="'.date('Y-m-d').'"').cm_button('Загрузить историю').'</div>'
    .cm_check('restart','Заменить незавершённую загрузку истории этого магазина').'</form>' ?>
<?php endif ?>
</div></details></section>
<?php endif ?>
<section class="cm-sheet">
<form class="cm-grid" method="get">
<?= cm_field('q','Номер, артикул или товар',$filter['q'],'text',false).cm_select('channel','Магазин',[''=>'Все магазины']+$channels,$filter['channel'])
    .cm_field('from','С даты',$filter['from'],'date',false).cm_field('to','По дату',$filter['to'],'date',false)
    .cm_select('state','Статус',[''=>'Все статусы']+CM_FBO_STATE,$filter['state']).cm_select('review','Сверка',$reviews,$filter['review'])
    .cm_button('Найти заказы') ?>
</form>
<div class="cm-actions"><a href="<?= $base ?>">Сбросить фильтры</a>
<?php if(is_owner()&&$s['orders']): ?><a href="<?= $href(['fbo_export'=>1]) ?>">Скачать все найденные позиции в CSV</a><?php endif ?></div>
<?php if(!$s['orders']): ?>
<h2><?= $params||$filter['review']?'Заказов по этим условиям нет':'Заказов пока нет' ?></h2>
<?php cm_empty('Здесь появятся отправления Ozon FBO, заказы Яндекс Маркета FBY и Wildberries FBW.'); ?>
<?php else: ?>
<div class="biz-report">
<div><small>Записей · все статусы</small><strong><?= $s['orders'] ?></strong><small><?= $s['qty'] ?> шт.</small></div>
<div><small>Получено · <?= $s['delivered'] ?></small><strong><?= cm_rub($s['amount']) ?></strong><small>Сумма товаров</small></div>
<div><small>Отменено</small><strong><?= $s['cancelled'] ?></strong></div>
<div><small>Ждут сверки</small><strong><?= $s['unchecked'] ?></strong>
<?php if($s['unlinked']): ?><a href="<?= $href(['review'=>'missing']) ?>">Без привязки · <?= $s['unlinked'] ?></a><?php endif ?></div>
</div>
<?php cm_empty('Ozon учитывается по отправлениям, WB по единицам товара. У WB при отсутствии заказа показана дата продажи или возврата. Суммы предварительные, до удержаний площадки.'); ?>
<table><thead><tr><th>Номер</th><th>Дата, МСК</th><th>Магазин</th><th>Статус</th><th>Штук</th><th>Сумма</th><th>Сверка</th></tr></thead><tbody>
<?php foreach($orders as $o): $channel=$o['market'].'.'.$o['shop']; ?>
<tr>
<td data-title="Номер"><a href="<?= $href(['id'=>$o['id'],'page'=>$page]) ?>"><?= h($o['remote']) ?></a>
<?php if($o['unlinked']): ?><small>Нет привязки</small><?php endif ?></td>
<td data-title="Дата, МСК"><?= cm_time($o['created']) ?><?= $o['proxy']?'<small>Операция</small>':'' ?></td>
<td data-title="Магазин"><?= h($channels[$channel]??$channel) ?></td>
<td data-title="Статус"><?= CM_FBO_STATE[$o['state']] ?></td><td data-title="Штук"><?= $o['qty'] ?></td>
<td data-title="Сумма"><?= cm_rub($o['total']) ?></td>
<td data-title="Сверка"><?= $o['checked']===$o['revision']?'Сверено':($o['checked']?'Изменено':'Ожидает') ?>
<?php if($o['issue']!==''||$o['total']===null): ?><small>Проверить данные</small><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody></table>
<div class="cm-actions">
<?php if($page>1): ?><a href="<?= $href(['page'=>$page-1]) ?>">Предыдущие заказы</a><?php endif ?>
<?php if($offset+40<$s['orders']): ?><a href="<?= $href(['page'=>$page+1]) ?>">Следующие заказы</a><?php endif ?>
</div>
<?php endif ?>
</section>
