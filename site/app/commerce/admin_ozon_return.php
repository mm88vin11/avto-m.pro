<?php
if(!defined('AVTOM')||!is_owner())exit;
$linked=q_all('SELECT * FROM cm_ozon_return WHERE sale=? ORDER BY id DESC',[$id]);
$canCheck=true;
try{cm_ozon_inbound_context($id);}catch(DomainException){$canCheck=false;}
?>
<section class="cm-sheet" id="ozon-return">
    <h2>Обратная доставка Ozon</h2>
    <p>Сверка показывает путь посылки. Осмотр товара, приёмку на склад и возврат денег оформляйте отдельно.</p>
    <?php foreach($linked as $inbound):
        $kind=$inbound['kind']==='client_return'?'Возврат покупателя':'Отмена доставки'; ?>
        <div class="cm-row">
            <div><strong><?= $kind ?> №<?= h($inbound['waybill']) ?></strong>
                <small>Сверено <?= cm_time($inbound['checked']) ?></small></div>
            <b><?= CM_OZON_INBOUND[$inbound['status']] ?></b>
        </div>
        <details><summary>История возврата</summary>
            <?php foreach(q_all('SELECT * FROM cm_ozon_return_event WHERE inbound=? ORDER BY happened DESC',[$inbound['id']]) as $change): ?>
                <div class="cm-row"><span><?= CM_OZON_INBOUND[$change['status']] ?></span>
                    <span><?= cm_time(intdiv($change['happened'],1000000)) ?></span></div>
            <?php endforeach ?>
        </details>
        <?php if($canCheck)echo cm_form('ozon_delivery_refresh',['id'=>$id,'inbound'=>$inbound['id']],'cm-actions').cm_end('Обновить движение возврата',false);
    endforeach;
    if($canCheck): ?>
        <details <?= !$linked?'open':'' ?>><summary>Проверить номер возврата</summary>
        <p class="cm-quiet">В кабинете Ozon найдите возврат по отправлению №<?= h($shipment['tracking']) ?> и заказу avtom-<?= $id ?>. Потребуется совпадение внешнего номера и стоимости всей посылки.</p>
        <?= cm_form('ozon_delivery_return',['id'=>$id,'posting'=>$shipment['tracking']],'cm-stack')
            .cm_field('waybill','Номер возврата из Ozon','','text',true,'maxlength="128"')
            .cm_check('confirm','Сверил отправление и возврат в кабинете Ozon',false,true)
            .cm_end('Сверить и привязать возврат',false) ?>
        </details>
    <?php else:cm_empty('Для проверки нужны исходное подключение Ozon и подтверждённый номер отправления.');endif ?>
</section>
