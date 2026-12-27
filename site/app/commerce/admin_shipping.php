<?php
if(!defined('AVTOM'))exit;
$parcel=q_one('SELECT * FROM cm_parcel WHERE sale=?',[$id]);
$shipment=cm_shipment($id);
$driver=$shipment['driver']??cm_cfg('delivery',[])[$o['delivery']]['driver']??'bridge';
$job=q_one('SELECT state,error FROM cm_job WHERE uniq=?',["delivery:$id"]);
$busy=cm_shipping_busy($id);
?>
<section class="cm-sheet" id="shipping">
<div class="cm-top"><h2>Посылка</h2><span><?= h(cm_destination($o)) ?></span></div>
<?php $quoted=json_decode($o['point_details']??'',true);
if(!empty($quoted['package'])){
    $pack=$quoted['package'];
    cm_empty('При покупке · '.$pack['length'].' × '.$pack['width'].' × '.$pack['height'].' см · '.$pack['weight'].' г · '.cm_rub($o['freight']).' · '.$quoted['term']);
    cm_empty('Измерьте собранную посылку и сохраните фактические размеры. Стоимость для покупателя уже зафиксирована.');
}
if($parcel): ?>
<div class="cm-row"><span><?= h($parcel['recipient'].' · '.$parcel['phone']) ?></span>
<b><?= $parcel['length'].' × '.$parcel['width'].' × '.$parcel['height'].' см · '.$parcel['weight'].' г' ?></b></div>
<?php if(is_owner()&&!$shipment&&!$o['tracking']&&($changes=cm_shipping_contact_changes($o,$parcel))): ?>
<div class="cm-warning"><strong>Контакты получателя изменены</strong>
<p>Сверьте изменения с покупателем по телефону из заказа. Для проверки почты используйте подтверждённый адрес из профиля.</p>
<?php foreach($changes as $field=>[$prior,$current]): ?>
<div class="cm-row"><b><?= h($field) ?></b><span>Было · <?= h($prior?:'не указано') ?></span><strong>В посылке · <?= h($current) ?></strong></div>
<?php endforeach ?>
</div>
<?php endif ?>
<?php endif ?>
<?php if($job&&$job['state']==='review'&&is_owner()): ?>
<p class="cm-warning"><?= h($job['error']) ?> <a href="/admin/commerce/jobs?state=review">Открыть очередь</a></p>
<?php endif ?>
<?php if($shipment||$o['tracking']):
    cm_shipping_summary($o);
    if(!empty($shipment['history_errors']))cm_empty('Последний статус подтверждён. История Ozon загружена не полностью. Обновите статус позже.');
    if($shipment&&$shipment['remote']!==$shipment['tracking']&&$shipment['remote'])cm_empty('Заявка · '.$shipment['remote']);
    if(is_owner()&&isset($shipment['price']))cm_empty('Расчёт при отправке · '.cm_rub($shipment['price']).' · '.$shipment['term']);
    if(is_owner()&&$driver!=='bridge'):
        if($busy):cm_empty('Обрабатываем заявку. Обновите заказ через несколько секунд.');
        elseif(($shipment&&!$shipment['remote'])||(!$shipment&&$driver==='ozon-delivery')):
            $candidate=match($driver){'cdek-v2'=>'UUID заказа СДЭК','ozon-delivery'=>'Номер отправления Ozon',default=>'ID заявки Яндекс'};
            ?>
            <p>Сверьте заказ avtom-<?= $id ?> в кабинете службы. Проверка связывает существующую заявку с заказом. Повторная отправка заблокирована.</p>
            <?= cm_form('shipping_reconcile',compact('id'),'cm-actions').cm_field('candidate',$candidate).cm_end('Сверить с перевозчиком') ?>
        <?php else:
            $statusJob=q_one('SELECT state,error FROM cm_job WHERE uniq=?',["shipping_status:$id"]);
            if(($statusJob['state']??'')==='review'){
                echo '<p class="cm-warning">'.h($statusJob['error']).'</p>';
                echo '<div class="cm-actions"><a href="/admin/commerce/connections?section=delivery&amp;key='.rawurlencode($o['delivery']).'">Проверить подключение</a>';
                echo '<a href="/admin/commerce/jobs?state=review">Открыть очередь</a></div>';
            }
            if($driver==='yandex-express'&&in_array($shipment['status']??'',['','new','estimating','ready_for_approval'],true))
                cm_empty('Стоимость и вызов курьера подтвердите в кабинете Яндекс Доставки.');
            if($driver==='ozon-delivery'&&in_array($shipment['status']??'',['','created','forming','forming_failed'],true))
                cm_empty('Подтвердите отгрузку в Ozon. Обновите статус, чтобы скачать этикетку.');
            echo '<div class="cm-actions">'.cm_form('shipping_status',compact('id'),'').cm_end('Обновить статус доставки',false);
            $cdek=$driver==='cdek-v2'&&!empty($shipment['tracking'])&&!in_array($shipment['status'],['INVALID','REMOVED','CANCELED'],true);
            if($o['state']!=='cancelled'&&($cdek||($driver==='ozon-delivery'&&in_array($shipment['status']??'',CM_OZON_PRINTABLE,true))))
                cm_dispatch_pdf_controls($o,admin_user()['name'].' · №'.admin_user()['id'],'shipping',$cdek&&!$shipment['print_uuid']?'Запросить этикетку СДЭК':'Скачать этикетку');
            echo '</div>';
        endif;
    elseif($driver==='bridge'):cm_empty('Сверьте отправление в кабинете службы доставки.');endif;
elseif($busy):cm_empty('Заявка в очереди. Обновите заказ после обработки.');
elseif(in_array($o['state'],['new','packing','packed'],true)):
    echo cm_form('parcel',compact('id'),'cm-stack').'<div class="cm-grid">';
    echo cm_field('recipient','Получатель',$parcel['recipient']??$o['recipient']).cm_field('phone','Телефон',$parcel['phone']??$o['phone'],'tel');
    if($driver==='ozon-delivery')echo cm_field('email','Почта получателя, если запросит Ozon',$parcel['email']??'','email',false);
    foreach(['length'=>'Длина, см','width'=>'Ширина, см','height'=>'Высота, см','weight'=>'С упаковкой, г'] as $k=>$label)
        echo cm_field($k,$label,$parcel[$k]??'','number',true,'min="1" max="'.($k==='weight'?100000:500).'"');
    echo '</div>';
    if($driver==='cdek-v2'){
        $weights=json_decode($parcel['item_weights']??'{}',true);
        echo '<h3>Масса одной штуки без упаковки</h3><div class="cm-grid">';
        foreach($lines as $l)echo cm_field('weight_g['.$l['id'].']',$l['sku'].' · г за 1 шт. из '.$l['qty'],$weights[$l['id']]??'','number',true,'min="1" max="100000"');
        echo '</div>';
    }
    echo '<div class="cm-actions">'.cm_button('Сохранить посылку',false).'</div></form>';
    if(!$parcel||$o['state']!=='packed'||$o['payment']!=='paid'):cm_empty('Сохраните посылку, завершите сборку и проверьте оплату. Затем владелец сможет заказать доставку.');
    elseif(is_owner()):
        try{
            $ctx=cm_shipping_context($id);
            $consent=cm_shipping_contact_changes($o,$parcel)?cm_hidden('contact_ref',$ctx['digest']).
                cm_check('confirm_recipient','Покупатель подтвердил изменённые контакты получателя',false,true):'';
            if(in_array($driver,CM_SHIPPING_RATES,true)){
                echo cm_form('shipping_quote',compact('id'),'cm-actions').$consent.cm_end('Проверить тариф',false);
                $rate=q_one('SELECT * FROM cm_shipping_quote WHERE sale=?',[$id]);
                if($rate&&$rate['digest']===$ctx['digest']){
                    echo '<div class="cm-row"><strong>Для магазина '.cm_rub($rate['price']).'</strong><span>'.h($rate['term']).'</span><small>'.cm_time($rate['created']).'</small></div>';
                    if($rate['destination'])echo '<p>Адрес ПВЗ у перевозчика · '.h($rate['destination']).'</p>';
                }
            }
            $approval=cm_shipping_approval($ctx);
            cm_empty('Проверьте сохранённые размеры и получателя. Изменения формы вступают в силу после сохранения посылки.');
            echo cm_form('delivery',compact('id','approval'),'cm-actions').$consent.cm_end('Создать заявку на доставку',true,'data-confirm="Отправить сохранённые данные в службу доставки?"');
        }catch(DomainException $e){cm_empty($e->getMessage());}
    endif;
endif; ?>
</section>
<?php if(is_owner()&&$driver==='ozon-delivery'&&!empty($shipment['tracking']))require __DIR__.'/admin_ozon_return.php'; ?>
