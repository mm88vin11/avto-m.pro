<?php
if(!defined('AVTOM'))exit;

$market=explode('.',$channel)[0];
if(!in_array($market,['ozon','wb','ym'],true))return;
$stored=$r['fees']??[];
$detail=$stored['tariff_detail']??null;
$labels=match($market){
    'wb'=>['category'=>'ID предмета WB'],
    'ozon'=>['offer'=>'Артикул продавца Ozon'],
    'ym'=>['category'=>'ID категории Маркета','length'=>'Длина, см','width'=>'Ширина, см','height'=>'Высота, см','weight'=>'Масса, г']
};
$help=match($market){
    'wb'=>'Подставим комиссию FBS по предмету. Укажите логистику и остальные расходы отдельно.',
    'ozon'=>'Подставим комиссию и верхнюю оценку логистики FBS. Эквайринг и другие расходы проверьте отдельно.',
    'ym'=>'Укажите размеры упаковки и пробную цену. В поле «Логистика» попадёт сумма услуг Маркета на одну единицу, включая комиссию и приём платежа. Поля комиссии и эквайринга обнулятся. Не добавляйте те же услуги второй раз.'
};
?>
<details <?= $r['status']==='stale'||$load&&($load['paused']||$load['note'])||isset($result['fees']['tariff_at'])||($why&&($_POST['task']??'')==='tariff')?'open':'' ?>>
<summary>Тарифы по API <?= isset($stored['tariff_at'])?'· '.cm_time($stored['tariff_at']):'' ?></summary>
<p><?= $help ?></p>
<div class="biz-fields biz-api-fields">
<?php foreach($labels as $k=>$label)echo cm_field($k,$label,$fees[$k]??($k==='offer'?$sku:''),'text',false); ?>
<?php if($market==='ym')echo cm_select('payout','Получение выплат',CM_TARIFF_SCHEDULE,$fees['payout']??''); ?>
</div>
<?php if($detail&&$detail['market']===$market): ?>
<?php if($market==='ym'): ?>
<p data-tariff-basis="<?= (int)$detail['basis'] ?>">Расчёт для цены <b><?= cm_rub($detail['basis']) ?></b>. Из вариантов одной услуги берём самый дорогой. При другой цене запросите тариф повторно.</p>
<?php if($r['current']&&$r['current']!==$detail['basis']): ?>
<p class="cm-warning">Цена продажи отличается от пробной. Для проверки текущей маржи укажите <?= cm_rub($r['current']) ?> и нажмите «Загрузить тарифы».</p>
<?php endif ?>
<?php elseif($market==='ozon'): ?>
<?php if(!empty($detail['basis'])): ?><p data-tariff-basis="<?= (int)$detail['basis'] ?>">Ozon рассчитал удержания для цены <b><?= cm_rub($detail['basis']) ?></b>. После изменения цены повторно загрузите тарифы.</p><?php endif ?>
<?php if(!isset($detail['services']['fbs_first_mile_max_amount'])): ?>
<p class="cm-notice">Ozon не указал первую милю. Если за неё есть плата, добавьте её в «Прочие затраты».</p>
<?php endif ?>
<?php endif ?>
<?php if($market!=='ym'): ?><p>Комиссия FBS · <b><?= h(str_replace('.',',',$stored['commission'])) ?>%</b></p><?php endif ?>
<?php if(!empty($detail['services'])): ?>
<table class="biz-api-lines"><thead><tr><th>Услуга</th><th>От</th><th>В расчёте</th></tr></thead><tbody>
<?php foreach($detail['services'] as $type=>$item): ?>
<tr><td data-title="Услуга"><span><?= h(CM_TARIFF_SERVICE[$type]??'Услуга площадки') ?></span>
<?php if($item['count']>1): ?><small>Вариантов · <?= (int)$item['count'] ?></small><?php endif ?></td>
<td data-title="От"><?= cm_rub($item['low']) ?></td>
<td data-title="В расчёте"><?= cm_rub($item['high']) ?></td></tr>
<?php endforeach ?>
<tr><td data-title="Итого"><?= $market==='ym'?'Все услуги':'Логистика' ?></td>
<td data-title="От"><?= cm_rub($detail['low']) ?></td><td data-title="В расчёте"><strong><?= cm_rub($detail['high']) ?></strong></td></tr>
</tbody></table>
<?php endif ?>
<?php endif ?>
<?php if($load): ?>
<p><?= $load['paused']?'Автозапрос приостановлен. Проверьте условия и включите его повторно.':($load['once_only']?'Разовая проверка после ':'Следующая проверка после ').cm_time($load['next_try']).'.' ?></p>
<?php endif ?>
<div class="cm-stack">
<?= cm_check('auto_rate','Обновлять тарифы раз в сутки',$load&&!$load['paused']&&!$load['once_only']) ?>
<?php if(isset($stored['tariff_at']))echo cm_check('manual_rates','Перейти на ручные условия после отключения автозапроса'); ?>
<div class="cm-actions"><?= cm_button('Загрузить тарифы',false,'name="task" value="tariff"') ?><small>Данные сохранятся в расчёте. Цена продажи останется прежней.</small></div>
</div>
</details>
