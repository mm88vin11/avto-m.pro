<?php
if(!defined('AVTOM')||!is_owner())exit;
$sync=q_one('SELECT * FROM cm_point_sync WHERE route=?',[$key]);
$active=cm_points_active($key,$api);
?>
<section class="cm-sheet">
    <h2>Адреса пунктов выдачи</h2>
    <?php if($active): ?>
        <p>Доступно <?= q_val('SELECT COUNT(*) FROM cm_point WHERE generation=?',[$active]) ?> пунктов. Обновлено <?= cm_time($sync['completed']) ?>.</p>
    <?php else: ?><p>Покупатели увидят этот способ после полной загрузки адресов. Сначала включите способ, сохраните настройки и подключите очередь.</p><?php endif ?>
    <?php if(!empty($sync['loading'])):
        $job=q_one('SELECT state,error FROM cm_job WHERE uniq=?',['points:'.$sync['loading'].':'.$sync['page']]);
        if(($job['state']??'')==='review')echo '<p class="cm-warning">'.h($job['error']).'</p>';
        else cm_empty('Загружено страниц · '.$sync['page'].'. Обновите страницу для проверки.');
    endif ?>
    <?php if(!empty($api['enabled'])): ?>
        <?= cm_form('points_refresh',['route'=>$key],'cm-stack') ?>
        <?= cm_check('checked','Разрешаю получать адреса у перевозчика и обновлять их раз в сутки',false,true) ?>
        <?= cm_end('Загрузить адреса ПВЗ',false) ?>
    <?php endif ?>
</section>
<section class="cm-sheet">
    <h2>Размеры одной единицы товара</h2>
    <p>Данные общие для СДЭК и Ozon. Укажите массу в граммах, длину, ширину и высоту в сантиметрах с индивидуальной защитой. Внешнюю коробку учитываем отдельно.</p>
    <?= cm_form('points_sizes',['route'=>$key],'cm-stack') ?>
    <?= cm_field('sizes','Артикул; масса; длина; ширина; высота','','textarea',true,'maxlength="25000" placeholder="Пример строки  АВС-1;800;20;10;5"') ?>
    <small>По одному артикулу в строке, до 250 строк. Повторная загрузка заменяет размеры перечисленных товаров.</small>
    <?= cm_end('Сохранить размеры товаров',false) ?>
    <?php $sizes=q_all('SELECT p.sku,s.* FROM cm_parcel_size s JOIN products p ON p.id=s.product ORDER BY s.updated DESC,p.sku LIMIT 10');
    if($sizes): ?><details><summary>Недавние изменения</summary>
        <?php foreach($sizes as $size): ?><div class="cm-row"><strong><?= h($size['sku']) ?></strong>
        <span><?= $size['length'].' × '.$size['width'].' × '.$size['height'].' см · '.$size['weight'].' г' ?></span></div><?php endforeach ?>
    </details><?php endif ?>
</section>
