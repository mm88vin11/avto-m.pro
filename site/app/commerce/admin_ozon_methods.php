<?php
if(!defined('AVTOM')||!is_owner())exit;
$revision=cm_conn_read()['revision'];
$lookup=cm_ozon_selection($key,$api,$revision);
$fields=compact('key','revision');
$current=(int)($api['shipment_method_id']??0);
?>
<section class="cm-sheet" id="ozon-methods">
    <div class="cm-top"><h2>Способ отгрузки Ozon</h2>
        <span><?= $current?'Выбран №'.$current:'Не выбран' ?></span></div>
    <?php if($key==='new-ozon'||empty($api['client'])||empty($api['secret'])): ?>
        <p>Сохраните ключи Ozon в форме выше. Пока способ отгрузки не выбран, оставьте доставку выключенной. После сохранения здесь появится поиск по названию склада.</p>
    <?php elseif(cm_cfg('network')!==true): ?>
        <p class="cm-quiet">Сетевые подключения выключены. Сверка способов отгрузки недоступна.</p>
    <?php else: ?>
        <p>Ищем активные способы по сохранённым ключам. Проверьте, где сдавать посылку и забирать возврат. Для сверки нужны права приложения на способы отгрузки.</p>
        <?= cm_form('ozon_delivery_search',$fields,'cm-actions')
            .cm_field('query','Название способа или часть названия',$lookup['query']??'','text',false,'maxlength="100"')
            .cm_end('Найти способы отгрузки') ?>
        <?php if($current)echo cm_form('ozon_delivery_verify',$fields,'cm-actions').cm_end('Сверить способ №'.$current,false);
        if(!empty($api['enabled']))cm_empty('Чтобы сменить способ, завершите открытые заказы и отключите доставку в форме выше.');
        if($lookup):
            $fields['token']=$lookup['token'];
            foreach($lookup['rows'] as $method):
                $selected=$method['id']===$current; ?>
                <div class="cm-row">
                    <div><strong><?= h($method['name']) ?> · №<?= $method['id'] ?></strong>
                        <?php if($method['address']!==''): ?><small><?= h($method['address']) ?></small><?php endif ?>
                        <?php if($method['handoff']): ?>
                            <small>Отгрузка в пункте №<?= $method['handoff'] ?> · Возврат в пункте №<?= $method['back'] ?></small>
                        <?php endif ?>
                        <?php if($method['flags']): ?><small><?= h(implode(' · ',$method['flags'])) ?></small><?php endif ?>
                    </div>
                    <span><?= CM_OZON_METHODS[$method['status']].($selected?' · Выбран':'') ?></span>
                </div>
                <?php if(!$method['usable']):cm_empty('Способ недоступен для выбора. Проверьте его в кабинете Ozon.');
                elseif(empty($api['enabled'])&&!$selected):
                    echo cm_form('ozon_delivery_choose',$fields+['method'=>$method['id']],'cm-stack')
                        .cm_check('confirm','Сверил пункты отгрузки и возврата',false,true)
                        .cm_end('Сверить и сохранить №'.$method['id'],false);
                endif;
            endforeach;
            if($lookup['next']!==null)echo cm_form('ozon_delivery_next',$fields,'cm-actions').cm_end('Следующая страница',false);
        endif;endif ?>
</section>
