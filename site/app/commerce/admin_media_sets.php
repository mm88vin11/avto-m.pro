<?php
if(!defined('AVTOM'))exit;
$bundle=cm_media_bundle($pid);$bundleRows=[];$bundleError='';
if($bundle){
    try{$bundleRows=cm_media_checked($bundle);}
    catch(DomainException $e){$bundleError=$e->getMessage();}
}
$canMake=$draft&&!$stale&&!empty($b['pictures'])&&!empty($b['slides']);
if(!$canMake&&!$bundle)return;
?>
<section class="cm-sheet cm-media-pack" id="media-set">
<div class="cm-row"><h2>Слайды для площадок</h2><a href="/admin/products/<?= $pid ?>#photos">Фото в карточке товара</a></div>
<p>Подготовьте набор для этого товара. Выбрать магазин и состав фотографий можно в разделе «Размещение».</p>
<?php if($bundle): ?>
<div class="cm-row"><strong>Набор из версии №<?= $bundle['draft'] ?></strong>
<small><?= cm_time($bundle['updated']) ?> · <?= h($bundle['actor']) ?></small></div>
<?php if($bundleError): ?>
<p class="cm-warning"><?= h($bundleError) ?></p>
<?php else: ?>
<div class="cm-media-strip">
<?php foreach($bundleRows as $asset):
    $fileLink='?'.http_build_query(['sku'=>$sku,'draft'=>$bundle['draft'],'staged'=>$asset['filename']]); ?>
<a href="<?= h($fileLink) ?>" target="_blank" rel="noopener"><img src="<?= h($fileLink) ?>" alt="Слайд <?= $asset['position']+1 ?>" loading="lazy">
<small>№<?= $asset['position']+1 ?> · <?= $asset['visible']===null?'Закрыт':'Доступен по ссылке' ?></small></a>
<?php endforeach ?>
</div>
<div class="cm-actions">
<a class="cm-button" download href="?<?= h(http_build_query(['sku'=>$sku,'slides'=>$bundle['draft'],'bundle'=>$bundle['ticket']])) ?>">Скачать набор в ZIP</a>
<a class="cm-button cm-primary" href="#placement">Выбрать магазин</a>
</div>
<?php endif ?>
<details><summary>Отвязать набор</summary>
<?= cm_form('media_set_remove',['id'=>$pid,'ticket'=>$bundle['ticket']],'cm-stack').
    cm_check('checked','Отвязать набор от товара. Для новых отправок понадобится заново проверить фотографии.',false,true).
    cm_end('Отвязать',false) ?></details>
<?php endif ?>
<?php if($canMake):
    $current=$bundle&&$bundle['draft']===$draft['id']&&$bundleRows;
    $sameTask=($_POST['task']??'')==='media_set_save'&&($_POST['draft']??'')===(string)$draft['id']; ?>
<details class="pack-picker" <?= !$bundle||$bundleError||$sameTask?'open':'' ?>>
<summary><?= $bundle?'Изменить набор':'Выбрать слайды' ?> · версия №<?= $draft['id'] ?></summary>
<?= cm_form('media_set_save',['id'=>$pid,'ticket'=>$bundle['ticket']??'','draft'=>$draft['id'],'source'=>cm_media_source($pid)],'cm-stack') ?>
<small>Выберите готовые слайды. У каждого указан номер исходного снимка. Правки из формы выше попадут в набор только после сохранения новой версии.</small>
<div class="pack-choices">
<?php foreach($b['slides'] as $i=>$slide):
    $checked=$sameTask?isset($_POST['pick'][$i]):($current&&in_array($i,$bundle['positions'],true));
    $src='?'.http_build_query(['sku'=>$sku,'draft'=>$draft['id'],'render'=>$i]); ?>
<label class="pack-choice"><img src="<?= h($src) ?>" loading="lazy" alt="">
<span><input name="pick[<?= $i ?>]" value="1" type="checkbox" <?= $checked?'checked':'' ?>>
<b><?= ($i+1).'. '.h($slide['title']) ?></b></span>
<small>Исходное фото №<?= ($slide['photo']??$i%count($photos))+1 ?></small></label>
<?php endforeach ?>
</div>
<small>При сохранении новые файлы останутся закрытыми. Витрина и её черновик не изменятся. Уже отправленные ссылки продолжат работать.</small>
<?= cm_check('checked',$bundle?'Проверил изображения и разрешаю заменить набор':'Проверил выбранные изображения',false,true) ?>
<div class="cm-actions"><?= cm_button($bundle?'Заменить набор':'Сохранить набор') ?><span data-pack-count aria-live="polite"></span></div>
</form>
</details>
<?php endif ?>
</section>
