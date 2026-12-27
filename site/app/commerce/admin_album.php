<?php
if(!defined('AVTOM'))exit;
$packs=[];$versions=[];$choices=[];$descriptions=[0=>'Из карточки сайта'];
$bundle=cm_media_bundle($pid);$stamped=false;
$sourceId=$data['slides_version']??'';
if(!is_scalar($sourceId))$sourceId='';
$savedSet=$sourceId==='bundle'||(isset($data['bundle_ticket'])&&!isset($data['pick_version'])&&isset($data['include_slide']));
if($bundle){
    try{
        $setRows=cm_media_checked($bundle);
        $packs['bundle']=['draft'=>$bundle['draft'],'items'=>array_column($setRows,'filename','position')];
        $choices['bundle']='Набор товара · версия №'.$bundle['draft'];
        $stamped=($data['bundle_ticket']??'')===$bundle['ticket'];
    }catch(DomainException){/* Offer fresh versions below. Never substitute another set. */}
}
foreach([$draft['id']??0,$data['draft']??0,$sourceId,$bundle['draft']??0] as $version){
    if(!is_scalar($version)||!ctype_digit((string)$version)||!$version||isset($versions[$version]))continue;
    $version=(int)$version;
    try{$body=cm_card_version($pid,$version);}catch(DomainException){continue;}
    $versions[$version]=$body;
    $descriptions[$version]='Из проверенной версии №'.$version;
    if($body['pictures']&&$body['slides']){
        $packs[$version]=['draft'=>$version,'items'=>array_fill_keys(array_keys($body['slides']),null)];
        $choices[$version]='Макеты версии №'.$version;
    }
}
$descId=is_scalar($data['draft']??0)?(int)($data['draft']??0):0;
if(!isset($descriptions[$descId]))$descriptions[$descId]='Версия №'.$descId.' устарела. Выберите описание';
if($draft||$descId)echo cm_select('draft','Описание',$descriptions,$descId);
if(!cm_media_visible($pid)): ?>
<p class="cm-warning">Товар или категория скрыты на витрине. Для размещения на площадке понадобится отдельное разрешение владельца.</p>
<?php endif;
$album=is_string($data['album']??null)?$data['album']:'gallery';
$chosen=$savedSet?($stamped?'bundle':'changed'):(string)$sourceId;
if($chosen===''&&$album==='gallery')$chosen=(string)array_key_first($choices);
if($choices||$album!=='gallery'): ?>
<fieldset class="cm-stack cm-media-options">
<legend>Фотографии для площадки</legend>
<?= cm_select('album','Что отправить',CM_ALBUM,$album) ?>
<div class="cm-media-choice cm-stack">
<?php if(!isset($choices[$chosen])){
    $choices=[''=>'Выберите актуальный источник']+$choices;
    $chosen='';
    echo '<p class="cm-warning">Сохранённый набор изменился. Сверьте источник и выберите слайды заново.</p>';
}
echo cm_select('slides_version','Источник слайдов',$choices,$chosen);
if($bundle)echo cm_hidden('bundle_ticket',$bundle['ticket']);
foreach($packs as $sourceKey=>$pack):
    $idOfPack=$pack['draft'];$body=$versions[$idOfPack];
    $checked=$sourceKey==='bundle'?($data['pick_bundle']??null):($data['pick_version'][$idOfPack]??null);
    if($checked===null&&(string)$sourceKey===$chosen&&isset($data['include_slide']))$checked=$data['include_slide'];
    if(!is_array($checked))$checked=$sourceKey==='bundle'&&$album==='gallery'?array_fill_keys(array_keys($pack['items']),1):[];
?>
<div data-pack-picks="<?= h($sourceKey) ?>">
<small><?= h($choices[$sourceKey]) ?> · Отметьте слайды в порядке макета.</small>
<div class="pack-choices">
<?php foreach($pack['items'] as $idx=>$filename):
    $slide=$body['slides'][$idx];
    $name=$sourceKey==='bundle'?'pick_bundle['.$idx.']':'pick_version['.$idOfPack.']['.$idx.']';
    $thumb='?'.http_build_query(['sku'=>$sku,'draft'=>$idOfPack]+($filename?['staged'=>$filename]:['render'=>$idx])); ?>
<label class="pack-choice"><img loading="lazy" src="<?= h($thumb) ?>" alt="">
<span><input type="checkbox" name="<?= h($name) ?>" value="1" <?= isset($checked[$idx])?'checked':'' ?>>
<b><?= ($idx+1).'. '.h($slide['title']) ?></b></span>
<small>Исходное фото №<?= ($slide['photo']??$idx%min(7,count($body['pictures'])))+1 ?></small></label>
<?php endforeach ?>
</div></div>
<?php endforeach ?>
<small>В смешанном наборе первое фото остаётся главным. Затем идут выбранные слайды и остальные снимки. Всего до 10 изображений.</small>
</div></fieldset>
<?php else: ?><small>На площадку отправятся фотографии товара. Для добавления слайдов подготовьте макеты с фото.</small><?php endif ?>
