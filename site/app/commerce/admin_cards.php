<?php
if (!defined('AVTOM')) exit;

if(!$pid){echo '<section class="cm-sheet"><h2>Создать карточку</h2><p>Откройте товар по артикулу или начните с предложения поставщика. Для новой запчасти можно собрать описание и инфографику перед отправкой.</p><div class="cm-actions"><a href="/admin/commerce/suppliers">По данным поставщика</a><a href="/admin/products/new">Заполнить вручную</a></div></section>';return;}
$draft=q_one('SELECT * FROM cm_draft WHERE product=? ORDER BY id DESC LIMIT 1',[$pid]);
if(isset($_GET['draft']))$draft=q_one('SELECT * FROM cm_draft WHERE product=? AND id=?',[$pid,(int)$_GET['draft']]);
$site=cm_site_offer($pid);
?>
<section class="cm-sheet">
<h2>Описание и инфографика</h2>
<p>Слайды собираются из фактов карточки и фотографий товара. Если характеристик мало, слайдов будет меньше. Проверьте текст до размещения.</p>
<?= cm_form('creative',['id'=>$pid]).cm_select('count','Слайдов, до',[5=>5,6=>6,7=>7],6) ?>
<?php if(cm_cfg('ai'))echo cm_check('ai','Подготовить текст с ИИ');else cm_empty('Сейчас используются данные карточки. ИИ не подключён.'); ?>
<?= cm_end('Собрать макеты') ?>
<?php if($draft): $b=json_decode($draft['body'],true); ?>
<div class="cm-row"><strong>Версия №<?= $draft['id'] ?> · <?= h($draft['source']) ?> · <?= cm_time($draft['created']) ?></strong><button type="button" class="cm-button" data-copy>Скопировать описание</button></div>
<details><summary>История версий</summary>
<?php foreach(q_all('SELECT id,created,source FROM cm_draft WHERE product=? ORDER BY id DESC LIMIT 25',[$pid]) as $v)
echo '<div class="cm-row"><a href="?sku='.rawurlencode($sku).'&amp;draft='.$v['id'].'">№'.$v['id'].' · '.h($v['source']).'</a><small>'.cm_time($v['created']).'</small></div>'; ?>
</details>
<?= cm_form('card_edit',['id'=>$pid,'draft'=>$draft['id']],'cm-stack').cm_field('description','Описание для площадок',$b['description'],'textarea',true,'maxlength="8000"') ?>
<div class="cm-tiles">
<?php $photos=array_slice($b['pictures'],0,7);
foreach($b['slides'] as $i=>$slide): $pic=$photos?(($slide['photo']??$i)%count($photos)):0;$url=$photos[$pic]??null; ?>
<div class="cm-stack">
<article class="cm-slide">
<?php if($url): ?><img loading="lazy" src="<?= h($url) ?>" alt="<?= h($p['name']) ?>"><?php else: ?><span>Нет фото</span><?php endif ?>
<div><small><?= h($slide['title']) ?></small><b><?= h($slide['value']) ?></b></div></article>
<?php if($url): ?><a href="?sku=<?= rawurlencode($sku) ?>&amp;draft=<?= $draft['id'] ?>&amp;render=<?= $i ?>" target="_blank" rel="noopener">Открыть готовый слайд <?= $i+1 ?></a><?php endif ?>
<details><summary>Изменить слайд <?= $i+1 ?></summary>
<?= cm_field("heading[$i]",'Заголовок',$slide['title'],'text',false,'maxlength="36"').cm_field("point[$i]",'Текст',$slide['value'],'textarea',false,'maxlength="110"') ?>
<?php if($photos)echo cm_select("pic[$i]",'Фото из галереи',array_map(fn($n)=>'Фото '.($n+1),array_keys($photos)),$pic); ?>
<?= cm_field("pos[$i]",'Позиция',$i+1,'number',false,'min="1" max="7"').cm_check("drop[$i]",'Убрать слайд') ?></details></div>
<?php endforeach ?></div>
<div class="cm-row"><small>Правки сохраняются отдельной версией. Описание витрины остаётся прежним.</small><?= cm_button('Сохранить новую версию') ?></div></form>
<div class="cm-actions"><?php if($photos&&$b['slides']): ?><a class="cm-button" href="?sku=<?= rawurlencode($sku) ?>&amp;slides=<?= $draft['id'] ?>">Скачать слайды ZIP</a><?php endif ?><a href="/admin/products/<?= $pid ?>">Карточка сайта</a></div>
<?php endif ?></section>
<section class="cm-sheet"><h2>Размещение</h2>
<p>На Авито сохранён выбор отдельных объявлений и полей. Для остальных площадок сначала проверьте состав данных.</p>
<div class="cm-actions"><a href="/admin/avito?q=<?= rawurlencode($sku) ?>">Открыть Авито</a><a href="/admin/commerce/cost?sku=<?= rawurlencode($sku) ?>">Рассчитать цену</a></div>
<?= cm_form('preview',['id'=>$pid],'cm-stack') ?><div class="cm-grid">
<?= cm_select('market','Площадка',['wb'=>'Wildberries','ozon'=>'Ozon','ym'=>'Яндекс Маркет'],$_POST['market']??'').cm_select('shop','Магазин',shop_list('mp'),$_POST['shop']??0).cm_field('price','Цена, ₽',$_POST['price']??($site['current']??''),'money') ?></div>
<?php if($draft)echo cm_select('draft','Описание для отправки',[0=>'Из карточки сайта',$draft['id']=>'Из сохранённой версии №'.$draft['id']],$_POST['draft']??0); ?>
<?php if($draft&&!empty($b['pictures'])&&!empty($b['slides'])): ?>
<fieldset class="cm-stack cm-media-options">
<legend>Фотографии для площадки</legend>
<?= cm_hidden('slides_version',$draft['id']).cm_select('album','Что отправить',CM_ALBUM,$_POST['album']??'gallery') ?>
<div class="cm-media-choice">
<small>Отметьте слайды из версии №<?= $draft['id'] ?>. Порядок такой же, как в макете. В галерее сайта всё останется без изменений.</small>
<div class="cm-actions">
<?php foreach($b['slides'] as $i=>$s)echo cm_check('include_slide['.$i.']',($i+1).'. '.$s['title'],!isset($_POST['album'])||isset($_POST['include_slide'][$i])); ?>
</div></div>
</fieldset>
<?php else: ?><p class="cm-quiet">На площадку отправятся фотографии товара. Чтобы добавить инфографику, сначала соберите макеты с фото.</p><?php endif ?>
<h3>Упаковка для отгрузки</h3><div class="cm-grid">
<?php foreach(['length'=>'Длина, мм','width'=>'Ширина, мм','height'=>'Высота, мм','weight'=>'Вес, г','barcode'=>'Штрихкод'] as $field=>$label)echo cm_field($field,$label,$_POST[$field]??'',$field==='barcode'?'text':'number',false); ?>
<?= cm_select('vat','НДС для Ozon',[''=>'Из настроек категории','0'=>'Без НДС','0.05'=>'5%','0.07'=>'7%','0.1'=>'10%','0.2'=>'20%','0.22'=>'22%'],$_POST['vat']??'') ?>
</div><details><summary>Дополнительные характеристики категории</summary>
<?= cm_field('fields','Параметры категории в формате JSON',$_POST['fields']??'{}','textarea') ?>
<small>Проверьте коды категории, габариты, обязательные параметры и НДС. После присвоения номера WB добавим фото, если галерея ещё пуста.</small></details>
<?= cm_end('Проверить карточку',false) ?>
<?php if(isset($result['payload'])): ?>
<h3><?= CM_MARKETS[$result['m']].' · '.h(shop_list('mp')[$result['shop']]) ?></h3>
<div class="cm-row"><strong><?= h($p['sku']) ?> · <?= cm_rub(cm_cents($result['input']['price'])) ?></strong><span><?= h(CM_ALBUM[$result['input']['album']]) ?> · <?= count($result['images']) ?> шт.</span></div>
<div class="cm-media-strip">
<?php foreach($result['images'] as $j=>$url):
$slideNo=array_search(basename($url),$result['input']['assets']??[],true);
if($slideNo!==false)$url='?'.http_build_query(['sku'=>$sku,'draft'=>$result['input']['slides_version'],'staged'=>$result['input']['assets'][$slideNo]]);
?><a href="<?= h($url) ?>" target="_blank" rel="noopener"><img loading="lazy" alt="Снимок <?= $j+1 ?>" src="<?= h($url) ?>"><small><?= ($j+1).($slideNo!==false?' · Слайд':' · Фото') ?></small></a><?php endforeach ?>
</div>
<?php if($result['m']==='wb')cm_empty('WB создаёт карточку и принимает фотографии отдельно. Если на WB уже есть снимки, они сохранятся. Цена округлится вверх до рубля.'); ?>
<details><summary>Данные для площадки</summary><pre><?= h(json_encode($result['payload'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?></pre></details>
<?= cm_form('publish',['token'=>$result['token']],'cm-actions').cm_end('Отправить в выбранный магазин',true,'data-confirm="Отправить эти сведения на площадку?"') ?>
<?php endif ?></section>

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
