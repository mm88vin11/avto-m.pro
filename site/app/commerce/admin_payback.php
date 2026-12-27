<?php
if(!defined('AVTOM'))exit;

// True while any return on this payment is in flight. Manual settlement must wait.
function cm_admin_payback(int $sale,?int $claim=null):bool {
    if(!is_owner())return false;
    if($a=cm_payback_busy($sale)){
        $target=$a['claim']?'по заявке №'.$a['claim']:'при отмене заказа';
        ?>
        <div class="cm-stack">
            <strong>Проверяем возврат <?= cm_rub($a['amount']) ?> <?= h($target) ?></strong>
            <small>Запрос от <?= cm_time($a['created']) ?> · <?= h($a['actor']) ?></small>
            <p>Дождитесь подтверждения. До ответа банка не переводите деньги повторно. Проверка статуса не отправляет выплату.</p>
            <details><summary>Данные для сверки с банком</summary>
                <p>Номер возврата в магазине <b><?= h($a['nonce']) ?></b></p>
                <?php if($a['external']): ?><p>Операция банка <?= h($a['external']) ?></p><?php endif ?>
            </details>
            <?php if($until=cm_billing_wait_until('refund_status:'.$a['id'])): ?>
                <p>Сервис просит подождать до <?= date('d.m.Y, H:i:s',$until) ?> по Москве. После этого можно проверить статус.</p>
            <?php else: ?>
                <?= cm_form('payback_check',['sale'=>$sale,'id'=>$a['id']],'cm-actions').cm_end('Проверить статус возврата') ?>
            <?php endif ?>
        </div>
        <?php
        return true;
    }
    try{
        $due=cm_payback_due($sale,$claim);
        $g=cm_payback_ready($due);
    }catch(DomainException){return false;}
    $p=$due['p'];$value=cm_rub($due['amount']);
    $channel=match($p['gateway']){'sbp'=>'ЮKassa (СБП)','yoo'=>'ЮKassa (карта)',default=>CM_CONN_PAYMENTS[$p['gateway']]};
    $target=$claim?'по заявке №'.$claim:'по заказу №'.$sale;
    $last=q_one('SELECT * FROM cm_payback WHERE sale=? AND claim IS ? ORDER BY id DESC LIMIT 1',[$sale,$claim]);
    if(($last['state']??null)==='cancelled')echo '<p class="cm-warning">Банк отклонил возврат. Проверьте причину перед новым запросом.</p>';
    $fiscal=empty($g['receipt'])?'Оформлю возвратный чек отдельно по правилам кассы':
        ($p['gateway']==='ozon-checkout'?'Проверил условия возврата по позициям и чеку Ozon Банка':
        ($claim?'Касса принимает возврат полного расчёта за выданный товар':'Касса принимает возврат предоплаты'));
    ?>
    <details>
        <summary>Вернуть <?= $value ?> через <?= h($channel) ?></summary>
        <p>Сервис получит поручение вернуть деньги по исходному платежу <?= h($p['external']) ?>. Если уже вернули деньги, запишите документ ниже.</p>
        <?= cm_form('payback_send',['sale'=>$sale,'claim'=>$claim??0,'revision'=>$due['revision']],'cm-stack') ?>
        <?= cm_field('amount','Введите сумму возврата, ₽','','money') ?>
        <?= cm_check('checked','Сверил платёж и убедился, что возврата ещё не было',false,true) ?>
        <?= cm_check('fiscal',$fiscal,false,true) ?>
        <?= cm_end('Отправить возврат на '.$value,true,'data-confirm="'.h("Вернуть $value $target через $channel? Отозвать запрос на сайте нельзя.").'"') ?>
    </details>
    <?php
    return false;
}
