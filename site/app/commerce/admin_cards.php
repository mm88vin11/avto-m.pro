<?php
if (!defined('AVTOM')) exit;

if(!$pid){echo '<section class="cm-sheet"><h2>Создать карточку</h2><p>Откройте товар по артикулу или начните с предложения поставщика. Для новой запчасти можно собрать описание и инфографику перед отправкой.</p><div class="cm-actions"><a href="/admin/commerce/suppliers">По данным поставщика</a><a href="/admin/products/new">Заполнить вручную</a></div></section>';return;}
$draft=q_one('SELECT * FROM cm_draft WHERE product=? ORDER BY id DESC LIMIT 1',[$pid]);
$site=cm_site_offer($pid);
?>
<section class="cm-sheet">
<h2>Описание и инфографика</h2>
<p>Слайды собираются из фактов карточки и фотографий товара. Если характеристик мало, слайдов будет меньше. Проверьте текст до размещения.</p>
<?= cm_form('creative',['id'=>$pid]).cm_select('count','Слайдов, до',[5=>5,6=>6,7=>7],6) ?>
<?php if(cm_cfg('ai'))echo cm_check('ai','Подготовить текст с ИИ');else cm_empty('Сейчас используются данные карточки. ИИ не подключён.'); ?>
<?= cm_end('Собрать макеты') ?>
<?php if($draft): $b=json_decode($draft['body'],true); ?>
<div class="cm-row"><strong><?= h($draft['source']) ?> · <?= cm_time($draft['created']) ?></strong><button class="cm-button" data-copy>Скопировать описание</button></div>
<?= cm_field('description','Черновик описания',$b['description'],'textarea',false) ?>
<div class="cm-tiles">
<?php foreach($b['slides'] as $i=>$slide): $url=$b['pictures']?$b['pictures'][$i%count($b['pictures'])]:null; ?>
<article class="cm-slide"><strong><?= h($slide['title']) ?></strong>
<?php if($url): ?><img loading="lazy" src="<?= h($url) ?>" alt="<?= h($p['name']) ?>"><?php endif ?>
<p><?= h($slide['value']) ?></p></article>
<?php endforeach ?></div>
<div class="cm-row"><a class="cm-button" href="?sku=<?= rawurlencode($sku) ?>&amp;slides=<?= $draft['id'] ?>">Скачать слайды ZIP</a><a href="/admin/products/<?= $pid ?>">Внести проверенный текст в карточку</a></div>
<?php endif ?></section>
<section class="cm-sheet"><h2>Размещение</h2>
<p>На Авито сохранён выбор отдельных объявлений и полей. Для остальных площадок сначала проверьте состав данных.</p>
<div class="cm-actions"><a href="/admin/avito?q=<?= rawurlencode($sku) ?>">Открыть Авито</a><a href="/admin/commerce/cost?sku=<?= rawurlencode($sku) ?>">Рассчитать цену</a></div>
<?= cm_form('preview',['id'=>$pid],'cm-stack') ?><div class="cm-grid">
<?= cm_select('market','Площадка',['wb'=>'Wildberries','ozon'=>'Ozon','ym'=>'Яндекс Маркет'],$_POST['market']??'').cm_select('shop','Магазин',shop_list('mp'),$_POST['shop']??0).cm_field('price','Цена, ₽',$_POST['price']??($site['current']??''),'money') ?></div>
<h3>Упаковка для отгрузки</h3><div class="cm-grid">
<?php foreach(['length'=>'Длина, мм','width'=>'Ширина, мм','height'=>'Высота, мм','weight'=>'Вес, г','barcode'=>'Штрихкод'] as $field=>$label)echo cm_field($field,$label,$_POST[$field]??'',$field==='barcode'?'text':'number',false); ?>
<?= cm_select('vat','НДС для Ozon',[''=>'Из настроек категории','0'=>'Без НДС','0.05'=>'5%','0.07'=>'7%','0.1'=>'10%','0.2'=>'20%','0.22'=>'22%'],$_POST['vat']??'') ?>
</div><details><summary>Дополнительные характеристики категории</summary>
<?= cm_field('fields','Параметры категории в формате JSON',$_POST['fields']??'{}','textarea') ?>
<small>Проверьте коды категории, габариты, обязательные параметры и НДС. После присвоения номера WB добавим фото, если галерея ещё пуста.</small></details>
<?= cm_end('Проверить карточку',false) ?>
<?php if(isset($result['payload'])): ?>
<h3><?= CM_MARKETS[$result['m']].' · '.h(shop_list('mp')[$result['shop']]) ?></h3>
<pre><?= h(json_encode($result['payload'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?></pre>
<?= cm_form('publish',['token'=>$result['token']],'cm-actions').cm_end('Отправить в выбранный магазин',true,'data-confirm="Отправить эти сведения на площадку?"') ?>
<?php endif ?></section>
