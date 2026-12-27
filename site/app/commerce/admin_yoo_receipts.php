<?php
if(!defined('AVTOM')||!is_owner())exit;
try{$ctx=cm_yoo_receipts_context($sale);}
catch(DomainException){
    cm_empty('Запрос в ЮKassa недоступен. Нужны исходный подтверждённый счёт с данными для чека, подключение магазина и доступ к сети. Проверьте документы в кабинете кассы.');
    return;
}
$report=$_SESSION['cm_yoo_report']??null;
if($report&&$report['checked']<time()-300){
    unset($_SESSION['cm_yoo_report']);
    $report=null;
}
if($report&&$report['revision']!==$ctx['revision'])$report=null;
$invoice=$ctx['p'];
?>
<section id="yoo-receipts" class="cm-stack">
    <div class="cm-row"><h3>Чеки оплаты в ЮKassa</h3><strong>Счёт №<?= $invoice['id'] ?> · <?= cm_rub($invoice['amount']) ?></strong></div>
    <p>Платёж <?= h($invoice['external']) ?>. Запрос проверит уже оформленные документы. Новые чеки не создаются.</p>
    <?php if(($_SESSION['cm_yoo_wait']??0)>time()): ?>
        <p>Повторите запрос после <?= date('d.m.Y, H:i:s',$_SESSION['cm_yoo_wait']) ?> по Москве.</p>
    <?php else:
        echo cm_form('yoo_receipts',['sale'=>$sale,'payment'=>$invoice['id'],'token'=>cm_yoo_receipts_token($ctx)],'cm-stack')
            .cm_check('confirm','Сверил номер и сумму платежа, запрашиваю его чеки',false,true)
            .cm_end('Получить чеки из ЮKassa',false);
    endif;
    if($report): ?>
        <h3>Ответ от <?= cm_time($report['checked']) ?></h3>
        <?php if($report['registration']): ?><p>Регистрация по данным платежа · <?= h(CM_RECEIPT_BANK[$report['registration']]) ?></p><?php endif ?>
        <?php if(!$report['list']): ?>
            <p>ЮKassa не вернула чеков оплаты. Проверьте их наличие у оператора кассы.</p>
        <?php endif ?>
        <?php foreach($report['list'] as $entry): ?>
            <div class="cm-row">
                <div><b>Чек <?= h($entry['id']) ?></b><small>Статус · <?= h(CM_RECEIPT_BANK[$entry['status']]) ?></small>
                    <?php if($entry['storage']): ?><small>ФН <?= h($entry['storage']) ?> · ФД <?= h($entry['document']) ?></small><?php endif ?>
                </div>
                <strong><?= cm_rub($entry['sum']) ?></strong>
            </div>
            <?php if($entry['same']):cm_empty('Сумма, строки, признаки расчёта и коды НДС совпадают с расчётом предоплаты.');
            else: ?><p class="cm-warning">Документ отличается от расчёта предоплаты. Проверьте сумму, позиции, НДС и этап расчёта у оператора.</p><?php endif ?>
        <?php endforeach ?>
        <?php if($report['other'])cm_empty('Чеки возврата проверяйте отдельно.'); ?>
        <p class="cm-quiet">Ответ виден пять минут в этой сессии. Подтверждение кассы и отметка в журнале требуют отдельной проверки.</p>
    <?php endif ?>
</section>
