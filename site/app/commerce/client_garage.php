<?php
if(!defined('AVTOM'))exit;

$cars=q_all('SELECT * FROM cm_car WHERE customer=? ORDER BY chosen DESC,id DESC',[$cid]);
$garageNames=cm_garage_names();
$edit=[];
try{
    if(isset($_GET['edit']))$edit=cm_garage_record($cid,cm_int($_GET['edit'],1,2147483647));
    else $edit=cm_garage_prefill($_GET);
}catch(DomainException $e){echo '<p class="cm-warning">'.h($e->getMessage()).'</p>';}
if($error&&($_POST['task']??'')==='car'){
    foreach(['model','engine','body','year'] as $k)if(is_string($_POST[$k]??null))$edit[$k]=mb_substr($_POST[$k],0,100);
}
$editing=isset($edit['id']);
?>
<?php if($cars): ?>
<div class="cm-row"><h2>Мои автомобили · <?= count($cars) ?></h2>
<a href="<?= $edit?'/account/garage':'' ?>#edit-car">Добавить автомобиль</a></div>
<?php foreach($cars as $auto):
    $hid=['id'=>$auto['id'],'revision'=>$auto['revision']];
    $linked=$auto['model_id']&&($garageNames[mb_strtolower($auto['model'])]['id']??0)===$auto['model_id'];
    $mod=$auto['engine'];$vol=cm_garage_volume($mod);
?>
<article class="cm-sheet">
<div class="cm-row"><h3><?= h($auto['model']) ?></h3><?php if($auto['chosen']): ?><b>Основной</b><?php endif ?></div>
<p><?= h(implode(' · ',array_filter([$auto['year'].' г.',$auto['body'],$vol!==''?$vol.' л':$mod]))) ?></p>
<?php if(!$linked): ?><small>Автомобиль записан вручную. Поиск по названию не проверяет совместимость. Для подбора выберите модель из подсказок в разделе «Изменить».</small>
<?php elseif($mod!==''&&$vol===''): ?><small>В подборе учитываются модель, год и указанный кузов. Код двигателя остаётся в гараже. Сверьте его с описанием детали.</small><?php endif ?>
<div class="cm-actions">
<?php if($linked): ?><a class="cm-button cm-primary" href="/account/garage?parts=<?= $auto['id'] ?>">Подобрать детали</a>
<?php else: ?><a class="cm-button" href="/search?q=<?= rawurlencode($auto['model']) ?>">Поиск по названию</a><?php endif ?>
<a class="cm-button" href="/account/garage?edit=<?= $auto['id'] ?>#edit-car">Изменить</a>
<?php if(!$auto['chosen'])echo cm_form('chooseCar',$hid,'').cm_end('Сделать основным',false) ?>
<?= cm_form('removeCar',$hid,'').cm_end('Удалить',false,'data-confirm="Удалить автомобиль из гаража?"') ?>
</div>
</article>
<?php endforeach ?>
<?php endif ?>
<section class="cm-sheet" id="edit-car">
<div class="cm-row"><h2><?= $editing?'Изменить автомобиль':'Добавить автомобиль' ?></h2>
<?php if($edit): ?><a href="/account/garage">Отменить</a><?php endif ?></div>
<p>Начните вводить марку и выберите модель из подсказок. Если её нет, автомобиль можно сохранить под своим названием.</p>
<?= cm_form('car',$editing?['id'=>$edit['id'],'revision'=>$edit['revision']]:[],'cm-stack') ?>
<div class="cm-grid">
<?= cm_field('model','Марка и модель',$edit['model']??'','text',true,'list="cm-cars" autocomplete="off" maxlength="100"') ?>
<?= cm_field('year','Год выпуска',$edit['year']??'','number',true,'min="1900" max="'.((int)date('Y')+1).'" inputmode="numeric"') ?>
</div><div class="cm-grid">
<?= cm_field('body','Кузов',$edit['body']??'','text',false,'list="cm-bodies" maxlength="40"') ?>
<?= cm_field('engine','Объём двигателя, л или код',$edit['engine']??'','text',false,'maxlength="100"') ?>
</div>
<datalist id="cm-cars"><?php foreach($garageNames as $entry): ?><option value="<?= h($entry['label']) ?>"></option><?php endforeach ?></datalist>
<datalist id="cm-bodies"><?php foreach((array)site('bodies') as $body): ?><option value="<?= h($body) ?>"></option><?php endforeach ?></datalist>
<div class="cm-actions"><?= cm_button($editing?'Сохранить изменения':'Сохранить автомобиль') ?></div>
</form></section>
