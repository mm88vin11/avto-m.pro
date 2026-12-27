<?php
if(!defined('AVTOM')||!is_owner())exit;
$doc=$plan['doc'];
$state=$doc['last']['state']??null;
$title=$state?CM_RECEIPT_REVIEW[$state]:($plan['paid']?'Нет отметки':'Предпросмотр');
?>
<details id="receipts" <?= isset($_GET['receipt'])?'open':'' ?>>
<summary>Сверка чеков · <?= h($title) ?></summary>
<div class="cm-stack">
    <?php if(count($plan['docs'])>1): ?>
    <nav class="cm-actions" aria-label="Документы заказа">
    <?php foreach($plan['docs'] as $key=>$option):
        $label=$option['title'].(isset($option['last'])?' · '.CM_RECEIPT_REVIEW[$option['last']['state']]:'');
        if($target===$key): ?><b aria-current="page"><?= h($label) ?></b>
        <?php else: ?><a href="?id=<?= $sale ?>&amp;receipt=<?= h($key) ?>#receipts"><?= h($label) ?></a><?php endif ?>
    <?php endforeach ?>
    </nav>
    <?php endif ?>
    <div class="cm-row"><h3><?= h($doc['title']) ?></h3><strong><?= cm_rub($doc['amount']) ?></strong></div>
    <p><?= h(cm_method_name($plan['method'])) ?> · <?= h($plan['source']) ?></p>
    <?php if($doc['stage']==='final'): ?>
        <p>Сверьте зачёт предоплаты с кассой. Сумма относится к переданным товарам и услугам. Повторная оплата не нужна.</p>
    <?php elseif($plan['method']==='ozon-checkout'&&$plan['tax']): ?>
        <p>Для заказа выбрана одинарная фискализация Ozon Банка. Уточните порядок окончательного расчёта по договору.</p>
    <?php endif ?>
    <?php if($doc['bank']): ?>
        <p>Регистрация чека в ЮKassa на момент сверки операции · <b><?= h(CM_RECEIPT_BANK[$doc['bank']]??'уточните в кабинете') ?></b></p>
    <?php endif ?>
    <?php foreach($plan['notes'] as $note): ?><p class="cm-warning"><?= h($note) ?></p><?php endforeach ?>
    <?php foreach($plan['rows'] as $row): ?>
        <div class="cm-row">
            <div><b><?= h($row['name']) ?></b><small><?= $row['service']?'Услуга':'Артикул '.h($row['sku']) ?>
            <?php if($plan['tax']): ?> · НДС · <?= h($plan['tax'][$row['service']?'service':'goods']) ?><?php endif ?></small></div>
            <span><?= $row['qty'] ?> шт. × <?= cm_rub($row['price']) ?></span>
            <b><?= cm_rub($row['price']*$row['qty']) ?></b>
        </div>
    <?php endforeach ?>
    <p class="cm-quiet">Скидки и бонусы уже учтены. Один артикул может занимать несколько строк из-за округления цены до копеек.</p>
    <?php if($plan['paid']): ?>
        <?php if($target==='income'&&in_array($plan['method'],['yoo','sbp'],true))require __DIR__.'/admin_yoo_receipts.php'; ?>
        <h3>Ручная сверка</h3>
        <p>Откройте документ у оператора кассы. Эта форма только сохраняет отметку в заказе. Она не обращается к кассе и не меняет оплату.</p>
        <?= cm_form('receipt_review',['sale'=>$sale,'target'=>$target,'revision'=>$plan['revision']],'cm-stack') ?>
            <?= cm_select('review','Результат сверки',[''=>'Выберите результат']+CM_RECEIPT_REVIEW,null,'required') ?>
            <small>Для совпадающего чека укажите оба номера и сумму. Если чека нет, оставьте поля пустыми.</small>
            <div class="cm-grid">
                <?= cm_field('storage','ФН · 16 цифр','','text',false,'inputmode="numeric" maxlength="16" autocomplete="off"') ?>
                <?= cm_field('document','ФД · номер документа','','text',false,'inputmode="numeric" maxlength="10" autocomplete="off"') ?>
                <?= cm_field('reported','В чеке, ₽','','money',false,'maxlength="16" autocomplete="off"') ?>
            </div>
            <?= cm_check('checked','Проверил наличие чека, позиции, цены и НДС у оператора',false,true) ?>
            <?= cm_end('Сохранить сверку',false) ?>
    <?php else: ?>
        <p>Здесь показан расчёт по заказу. После подтверждения платежа можно сохранить результат сверки с кассой.</p>
    <?php endif ?>
    <?php if($plan['history']): ?>
        <h3>История ручной сверки</h3>
        <?php foreach($plan['history'] as $h): ?>
        <div class="cm-row">
            <div><b><?= h(CM_RECEIPT_REVIEW[$h['state']]) ?></b>
            <small><?= cm_time($h['created']) ?> · <?= h($h['actor']) ?></small></div>
            <?php if($h['document']): ?><span>ФН <?= h($h['storage']) ?> · ФД <?= h($h['document']) ?></span><?php endif ?>
            <?php if($h['reported']!==null): ?><span>В чеке <?= cm_rub($h['reported']) ?> · ожидалось <?= cm_rub($h['expected']) ?></span><?php endif ?>
        </div>
        <?php endforeach ?>
    <?php endif ?>
</div>
</details>
