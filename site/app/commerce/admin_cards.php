<?php
if (!defined('AVTOM')) exit;

if(isset($_GET['placements'])){require __DIR__.'/admin_placements.php';return;}
echo '<div class="cm-actions"><a class="cm-button" href="?placements=1">История отправок</a></div>';
if(!$pid){echo '<section class="cm-sheet"><h2>Создать карточку</h2><p>Откройте товар по артикулу или начните с предложения поставщика. Для новой запчасти можно собрать описание и инфографику перед отправкой.</p><div class="cm-actions"><a href="/admin/commerce/suppliers">По данным поставщика</a><a href="/admin/products/new">Заполнить вручную</a></div></section>';return;}
$draft=q_one('SELECT * FROM cm_draft WHERE product=? ORDER BY id DESC LIMIT 1',[$pid]);
if(isset($_GET['draft']))$draft=q_one('SELECT * FROM cm_draft WHERE product=? AND id=?',[$pid,(int)$_GET['draft']]);
$site=cm_site_offer($pid);
?>
<section class="cm-sheet cm-studio">
<div class="cm-row"><h2>Описание и инфографика</h2><small>JPEG · 1080 × 1440 · 3:4</small></div>
<?php
$studioFacts=cm_studio_facts(cm_facts($pid));
$availablePhotos=array_slice(cm_pictures($pid),0,7);
$factOptions=[];
foreach($studioFacts as $k=>$fact)$factOptions[$k]=$fact['title'].' · '.$fact['value'];
$canPlan=cm_studio_ai_available();$canSee=cm_studio_ai_available(true)&&$availablePhotos;
?>
<p>Для каждого слайда берём одну характеристику и фото целиком. Доступно фактов — <?= count($studioFacts) ?>, фотографий — <?= count($availablePhotos) ?>.</p>
<?php if(count($studioFacts)<7)cm_empty('Если фактов меньше, чем слайдов, серия будет короче. Длинные значения можно вписать вручную в сокращённом виде.'); ?>
<?php if(!$availablePhotos): ?><p class="cm-warning">Пока доступны только тексты. Добавьте фото в <a href="/admin/products/<?= $pid ?>">карточку товара</a> и соберите макеты заново.</p><?php endif ?>
<?= cm_form('creative',['id'=>$pid],'cm-stack') ?>
<div class="cm-grid">
<?= cm_select('count','Слайдов, до',[5=>5,6=>6,7=>7],6).cm_select('palette','Палитра',['auto'=>'Чередовать цвета']+CM_STUDIO_TONES,'auto').cm_select('branding','Оформление',CM_STUDIO_BRAND,'logo') ?>
</div>
<?php if($canPlan): ?>
<?= cm_hidden('studio_token',cm_studio_fingerprint($pid)) ?>
<details class="studio-options"><summary>Планирование с ИИ</summary>
<p>По умолчанию работаем на сервере магазина. Подключённой модели можно поручить выбор фактов, фото, макетов и палитры. Изображение детали остаётся исходным.</p>
<details><summary>Проверить состав отправки</summary>
<?php foreach($studioFacts as $fact): ?><div class="cm-row"><strong><?= h($fact['title']) ?></strong><span><?= h($fact['value']) ?></span></div><?php endforeach ?>
<p><strong>Описание по выбору</strong></p><p><?= h(trim(strip_tags((string)$p['description']))) ?></p>
<?php if($canSee): ?><div class="cm-media-strip">
<?php foreach($availablePhotos as $j=>$url): ?>
<div><?php if(cm_cfg('network')===true||str_starts_with($url,site_url('/uploads/p/'))): ?><img loading="lazy" src="<?= h($url) ?>" referrerpolicy="no-referrer" alt="Фото <?= $j+1 ?>"><?php endif ?><small>Фото <?= $j+1 ?></small></div>
<?php endforeach ?></div><?php endif ?>
</details>
<?= cm_check('ai','Передать факты о товаре для планирования слайдов') ?>
<?= cm_check('ai_text','Также передать описание и предложить новую редакцию для проверки') ?>
<?php if($canSee)echo cm_check('vision','Передать модели миниатюры фотографий из галереи · '.count($availablePhotos).' шт.'); ?>
<small>Запрос может быть платным. Проверьте права на фото и отсутствие личных данных. Ни один файл не публикуется при сборке.</small>
</details>
<?php else: ?><small>Сборка на сервере магазина без ИИ. Для планирования с моделью проверьте раздел <a href="/admin/commerce/connections">«Подключения»</a>.</small><?php endif ?>
<div class="cm-row"><?= cm_button('Собрать макеты') ?><a href="/admin/products/<?= $pid ?>">Открыть товар</a></div></form>
<?php if($draft):
$b=json_decode($draft['body'],true);
$photos=array_slice($b['pictures'],0,7);
$stale=!cm_media_current($pid,$b);
$editFailed=($_POST['task']??'')==='card_edit'&&($_POST['draft']??'')===(string)$draft['id'];
$posted=$editFailed?$_POST:[];
?>
<div class="cm-row studio-version">
<strong>Версия №<?= $draft['id'] ?> · <?= h($draft['source']) ?></strong><small><?= cm_time($draft['created']) ?></small>
</div>
<details><summary>История версий</summary>
<?php foreach(q_all('SELECT id,created,source FROM cm_draft WHERE product=? ORDER BY id DESC LIMIT 25',[$pid]) as $v)
echo '<div class="cm-row"><a href="?sku='.rawurlencode($sku).'&amp;draft='.$v['id'].'">№'.$v['id'].' · '.h($v['source']).'</a><small>'.cm_time($v['created']).'</small></div>'; ?>
</details>
<?php if($stale): ?>
<p class="cm-warning">Изменились характеристики или фото. Соберите новую серию по актуальным данным.</p>
<?php else: ?>
<?= cm_form('card_edit',['id'=>$pid,'draft'=>$draft['id']],'cm-stack') ?>
<div class="cm-row"><h3>Описание для площадок</h3><button type="button" class="cm-button" data-copy>Скопировать описание</button></div>
<?= cm_field('description','Текст сохранённой версии',is_string($posted['description']??null)?$posted['description']:$b['description'],'textarea',empty($b['proposal']),'maxlength="8000" rows="4"') ?>
<?php if(!empty($b['proposal'])): ?>
<div class="cm-stack studio-options">
<h3>Предложение ИИ</h3>
<p>Сверьте характеристики и применимость с исходными данными. Пока вы не подтвердите текст, в описании останется верхний вариант.</p>
<?= cm_field('proposal','Текст на проверку',is_string($posted['proposal']??null)?$posted['proposal']:$b['proposal'],'textarea',false,'maxlength="8000" rows="4"') ?>
<?= cm_check('approve_copy','Проверил текст и хочу заменить им описание в новой версии') ?>
</div>
<?php endif ?>
<div class="cm-row"><h3>Слайды · <?= count($b['slides']) ?></h3>
<?php if($photos&&$b['slides']): ?><a class="cm-button" download href="?sku=<?= rawurlencode($sku) ?>&amp;slides=<?= $draft['id'] ?>">Скачать ZIP версии №<?= $draft['id'] ?></a><?php endif ?>
</div>
<?php if(count($photos)>1): ?>
<details><summary>Фотографии для слайдов · <?= count($photos) ?></summary><div class="cm-media-strip">
<?php foreach($photos as $j=>$url): ?>
<div><?php if(cm_cfg('network')===true||str_starts_with($url,site_url('/uploads/p/'))): ?><img loading="lazy" src="<?= h($url) ?>" referrerpolicy="no-referrer" alt="Фото <?= $j+1 ?> из галереи"><?php endif ?><small>Фото <?= $j+1 ?></small></div>
<?php endforeach ?>
</div></details>
<?php endif ?>
<small>Откройте снимок для просмотра JPEG. Изменения появятся на слайдах после сохранения новой версии.</small>
<div class="studio-slides" data-studio-facts="<?= h(cm_json($studioFacts)) ?>">
<?php foreach($b['slides'] as $i=>$slide):
    $layout=$slide['layout']??'banner';$pic=$slide['photo']??($i%max(1,count($photos)));
    $previewUrl='?'.http_build_query(['sku'=>$sku,'draft'=>$draft['id'],'render'=>$i]);
    $value=static fn($key,$fallback)=>is_string($posted[$key][$i]??null)?$posted[$key][$i]:$fallback;
?>
<article class="studio-slide">
<?php if($photos): ?>
<a class="studio-preview" href="<?= h($previewUrl) ?>" target="_blank" rel="noopener"><img loading="lazy" width="1080" height="1440" src="<?= h($previewUrl) ?>" alt="<?= h('Слайд '.($i+1).' · '.$slide['title'].' · '.$slide['value']) ?>"></a>
<?php else: ?>
<div class="studio-empty"><small><?= h($slide['title']) ?></small><strong><?= h($slide['value']) ?></strong></div>
<?php endif ?>
<div class="cm-row"><strong>Слайд <?= $i+1 ?></strong><small><?= h(CM_STUDIO_LAYOUTS[$layout]) ?></small></div>
<details<?= $editFailed?' open':'' ?>><summary>Изменить слайд <?= $i+1 ?></summary><div class="cm-stack">
<?= cm_select("layout[$i]",'Макет',CM_STUDIO_LAYOUTS,$value('layout',$layout)).
    cm_select("tone[$i]",'Цвет',CM_STUDIO_TONES,$value('tone',$slide['tone']??'navy')) ?>
<?php if($photos)echo cm_select("pic[$i]",'Фото из галереи',array_map(fn($n)=>'Фото '.($n+1),array_keys($photos)),$value('pic',$pic)); ?>
<?= cm_select("fact[$i]",'Взять из карточки',[''=>'Оставить текст ниже']+$factOptions,$value('fact','')).
    cm_field("heading[$i]",'Заголовок',$value('heading',$slide['title']),'text',false,'maxlength="36"').
    cm_field("point[$i]",'Текст',$value('point',$slide['value']),'textarea',false,'maxlength="110"').
    cm_select("pos[$i]",'Позиция в новой версии',array_combine(range(1,count($b['slides'])),range(1,count($b['slides']))),$value('pos',$i+1)).
    cm_check("drop[$i]",'Убрать слайд',isset($posted['drop'][$i])) ?>
</div></details>
</article>
<?php endforeach ?></div>
<div class="cm-grid">
<?= cm_select('branding','Оформление новой версии',CM_STUDIO_BRAND,$posted['branding']??$b['slides'][0]['brand']??'logo') ?>
<?php if(count($b['slides'])<7&&$factOptions)echo cm_select('add','Добавить слайд из карточки',[''=>'Не добавлять']+$factOptions,$posted['add']??''); ?>
</div>
<div class="cm-row"><small>Проверьте текст и правила площадки для логотипов. Галерея и описание витрины не изменятся.</small><?= cm_button('Сохранить новую версию') ?></div>
</form>
<?php endif;endif ?></section>
<?php require __DIR__.'/admin_media_sets.php'; require __DIR__.'/admin_listing.php'; ?>
<?php $runs=q_all('SELECT * FROM cm_publication WHERE product=? ORDER BY id DESC LIMIT 25',[$pid]);
if($runs): ?>
<section class="cm-sheet"><div class="cm-row"><h2>История отправок</h2><a href="/admin/commerce/jobs">Очередь</a></div>
<?php foreach($runs as $run): ?>
<div class="cm-row">
<div><b><?= h(CM_MARKETS[$run['market']].' · '.(shop_list('mp')[$run['shop']]??'Магазин №'.$run['shop'])) ?></b>
<small><?= cm_time($run['updated']).' · '.h($run['actor']) ?></small></div>
<div><?= h(CM_PUB_STATE[$run['state']]??$run['state']) ?>
<?php if($run['task']!==''): ?><small>Задание №<?= h($run['task']) ?></small><?php endif ?>
<?php if($run['detail']!==''): ?><small><?= h($run['detail']) ?></small><?php endif ?></div>
</div><?php endforeach ?></section><?php endif ?>
