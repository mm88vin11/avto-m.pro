<?php
if(!defined('AVTOM'))exit;

$destinations=cm_listing_channels();
$target=(string)($_GET['destination']??'');
$listing=null;
$jump=cm_page('cards').'?'.http_build_query(['sku'=>$sku]+($draft?['draft'=>$draft['id']]:[]));

if($target===''){
    $available=[];
    foreach($destinations as $key=>$name){
        if(isset(cm_cfg('channels',[])[$key]['categories'][$p['category_id']]))$available[$key]=$name;
    }
    if(count($available)===1)$target=array_key_first($available);
}
$posted=$isPost&&($_POST['destination']??null)===$target;
$opts=[''=>'Выберите площадку и магазин']+$destinations;
?>
<section class="cm-sheet" id="placement">
<div class="cm-row"><h2>Размещение</h2><div class="cm-actions">
<a href="/admin/avito?q=<?= rawurlencode($sku) ?>">Открыть Авито</a>
<a href="/admin/commerce/cost?sku=<?= rawurlencode($sku) ?>">Рассчитать цену</a></div></div>
<form method="get" class="cm-actions" action="<?= cm_page('cards') ?>#placement">
<?= cm_hidden('sku',$sku).($draft?cm_hidden('draft',$draft['id']):'') ?>
<?= cm_select('destination','Куда отправить карточку',$opts,$target,'required') ?>
<?= cm_button('Открыть условия магазина',false) ?></form>
<?php
if($target===''){
    cm_empty('Для WB, Ozon или Маркета выберите магазин. Новое размещение на Авито готовится в разделе «Авито».');
    echo '<a href="/admin/commerce/connections?section=channels">Подключить магазин и связать категории</a></section>';return;
}
$url=$jump.'&destination='.rawurlencode($target);
$connect=cm_page('connections').'?'.http_build_query(['section'=>'channels','key'=>$target,'local'=>$p['category_id']]).'#categories';
try{$map=cm_listing_map($pid,$target);}catch(DomainException $e){
    echo '<p>'.h($e->getMessage()).'</p><a href="'.h($connect).'">Настроить категорию для этого магазина</a></section>';return;
}
$schema=cm_listing_schema($map);
$listing=cm_listing_profile($pid,$target);
$profileOkay=$listing&&$listing['map_stamp']===$map['mapStamp'];
$source=cm_listing_source($pid);
$hidden=['id'=>$pid,'market'=>$map['m'],'shop'=>$map['shop'],'destination'=>$target,'map_stamp'=>$map['mapStamp'],
    'schema_stamp'=>$schema['stamp'],'revision'=>$listing['revision']??0,'item_stamp'=>$source];
$data=$profileOkay?$listing['data']:[];
$selected=null;
if(isset($_GET['version'])&&$listing){
    $selected=q_one('SELECT * FROM cm_listing_revision WHERE listing=? AND revision=?',[$listing['id'],(int)$_GET['version']]);
    if($selected&&$selected['map_stamp']===$map['mapStamp'])$data=json_decode($selected['data'],true);
    else{$selected=null;cm_empty('У версии другая категория или магазин. Показываем текущие данные.');}
}
if($posted&&$why!=='')echo '<p class="cm-warning" tabindex="-1" data-placement-warning>'.h($why).'</p>';
if($posted&&in_array($_POST['task']??'',['listing_save','preview','listing_options'],true))$data=$_POST;
$facts=cm_facts($pid);$special=[];
$hints=cm_listing_suggestions($map,$schema);
$defaults=cm_listing_default_ids($map,$data);
$title=$data['title']??$p['name'];
$barcode='';
foreach(['Штрихкод','Штрихкод товара','Баркод'] as $name)if(isset($facts[$name])&&preg_match('/^\d{8,14}$/D',$facts[$name])){$barcode=$facts[$name];break;}
$maxTitle=match($map['m']){'wb'=>60,'ym'=>256,default=>200};
$schemaKey=$map['category'].($map['type']?' · тип '.$map['type']:'');
?>
<div class="cm-row">
<div><h3><?= h($destinations[$target]) ?></h3>
<small>Категория №<?= h($schemaKey) ?> · <a href="<?= h($connect) ?>">Проверить привязку</a></small></div>
<?= cm_form('listing_schema',$hidden,'',$url.'#placement').cm_end($schema['checked']?'Обновить требования':'Загрузить требования',false) ?>
</div>
<?php if(!$map['live']): ?><p>Отправка в этот магазин отключена. Можно подготовить черновик и проверить данные. <a href="<?= h($connect) ?>">Настройки магазина</a></p><?php endif ?>
<?php if(!$schema['checked']): ?>
<small>Получите характеристики категории по API, чтобы заполнить их в форме. Без запроса доступны общие настройки и ручное заполнение.</small>
<?php else: ?>
<small>Требования от <?= cm_time($schema['checked']) ?>. Сначала сохраните свои изменения, затем обновляйте список полей.</small>
<?php endif ?>
<?php if($listing):
$history=q_all('SELECT revision,created,actor,map_stamp FROM cm_listing_revision WHERE listing=? ORDER BY revision DESC LIMIT 15',[$listing['id']]); ?>
<details><summary>Черновик №<?= (int)($selected['revision']??$listing['revision']) ?> · История изменений</summary>
<?php foreach($history as $old): ?><div class="cm-row"><span>№<?= (int)$old['revision'] ?> · <?= cm_time($old['created']).' · '.h($old['actor']) ?></span>
<?php if($old['map_stamp']===$map['mapStamp']): ?><a href="<?= h($url.'&version='.$old['revision']) ?>#placement">Открыть версию</a><?php else: ?><small>Старая категория</small><?php endif ?></div><?php endforeach ?>
</details>
<?php if(!$profileOkay||($data['source']??$source)!==$source||$listing['stamp']!==$schema['stamp']): ?><p class="cm-warning">После сохранения изменился товар или требования. Сверьте название, упаковку и параметры.</p><?php endif ?>
<?php endif ?>
<?= cm_form('preview',$hidden,'cm-stack cm-placement',$url.'#placement') ?>
<button type="submit" hidden tabindex="-1" aria-hidden="true">Проверить карточку</button>
<div class="biz-fields cm-list-title"><?= cm_field('title','Название на площадке · до '.$maxTitle.' знаков',$title,'text',true,'maxlength="'.$maxTitle.'"') ?>
<?= cm_field('price','Цена на площадке, ₽',$data['price']??($site['current']??''),'money') ?></div>
<?php require __DIR__.'/admin_album.php'; ?>
<h3>Упаковка для отгрузки</h3><div class="biz-fields">
<?php foreach(['length'=>'Длина, мм','width'=>'Ширина, мм','height'=>'Высота, мм','weight'=>'Вес, г','barcode'=>'Штрихкод'] as $field=>$label)
    echo cm_field($field,$label,$data[$field]??($field==='barcode'?$barcode:''),$field==='barcode'?'text':'number',false,$field==='barcode'?'inputmode="numeric"':'min="1" max="500000"'); ?>
<?php if($map['m']==='ozon')echo cm_select('vat','НДС для Ozon',CM_LIST_VAT,$data['vat']??''); ?>
</div>
<?php if($schema['fields']): ?>
<h3>Характеристики категории</h3>
<small>Для совпавших названий и единиц подставлены данные из карточки. Проверьте их перед отправкой. Для нескольких значений используйте отдельные строки.</small>
<?php
$wanted=(int)($result['attribute']??0);
foreach([true,false] as $required){
    $subset=array_filter($schema['fields'],fn($f)=>$f['required']===$required&&!in_array($f['kind'],['description','special'],true));
    if(!$subset)continue;
    if(!$required)echo '<details'.(isset($subset[$wanted])?' open':'').'><summary>Дополнительные характеристики · '.count($subset).'</summary>';
    else echo '<strong>Обязательные поля · '.count($subset).'</strong>';
    if(count($subset)>8)echo '<label class="cm-field cm-param-filter" hidden><span>Поиск по названиям характеристик</span><input type="search" autocomplete="off"><small role="status"></small></label>';
    echo '<div class="cm-params">';
    foreach($subset as $id=>$f){
        $name='params['.$id.']';$fromDefaults=isset($defaults[$id]);
        $suggested=$fromDefaults?'':cm_listing_prefill($facts,$f);
        $value=$data['params'][$id]??($posted?'':$suggested);
        $label=$f['name'].($f['unit']?' · '.$f['unit']:'');
        $manualBrand=$map['m']==='ozon'&&$id===85&&$f['kind']==='text';
        $needed=$required&&!$fromDefaults&&!$manualBrand;
        $large=$f['kind']==='enum'&&count($f['values'])>100;
        $choices=$f['kind']==='dictionary'?($id===$wanted?[]:($hints[$id]??[])):($large?[]:$f['values']);
        echo '<div class="cm-param" id="param-'.$id.'"'.($id===$wanted?' data-results':'').'>';
        if($f['kind']==='boolean')echo cm_select($name,$label,[''=>'Выберите','true'=>'Да','false'=>'Нет'],$value,$needed?'required':'');
        elseif($f['kind']==='enum'&&$f['limit']===1&&!$f['custom']&&!$large){
            $list=[''=>'Выберите значение'];
            foreach($choices as $k=>$nameLabel)$list[$k.' — '.$nameLabel]=$nameLabel;
            if($value!==''&&!isset($list[$value]))$list[$value]=$value.' · проверьте';
            echo cm_select($name,$label,$list,$value,$needed?'required':'');
        }else{
            $multi=$f['limit']>1;$list='param-values-'.$id;
            $attr=$multi?'maxlength="8000"':'maxlength="2000"';
            if($choices&&!$multi)$attr.=' list="'.$list.'"';
            if(in_array($f['kind'],['number','integer'],true))$attr.=' inputmode="decimal"';
            echo cm_field($name,$label,$value,$multi?'textarea':'text',$needed,$attr);
            if($choices&&!$multi){
                echo '<datalist id="'.$list.'">';
                foreach($choices as $k=>$nameLabel)echo '<option value="'.h($k.' — '.$nameLabel).'"></option>';
                echo '</datalist>';
            }elseif($choices){
                echo '<details><summary>Значения из справочника</summary>';
                foreach($choices as $k=>$nameLabel)echo '<button type="button" class="cm-button" data-add-param="'.h($k.' — '.$nameLabel).'">'.h($nameLabel).'</button>';
                echo '</details>';
            }
        }
        if($fromDefaults)echo '<small>Пустое поле сохранит параметр категории.</small>';
        if($f['restricted'])echo '<small>Выбор зависит от других параметров. Проверьте сочетание по правилам Маркета.</small>';
        if($f['kind']==='dictionary'||$large){
            echo '<div class="cm-row"><button type="submit" name="search_option" value="'.$id.'" class="cm-button" formnovalidate>'.($large?'Найти вариант':'Найти на Ozon').'</button></div>';
            if($wanted===$id){
                echo '<div role="status" tabindex="-1">'.($result['options']?'Добавьте вариант из справочника.':'Совпадений нет. Уточните запрос.').'</div>';
                foreach($result['options'] as $k=>$text)echo '<button type="button" class="cm-button" data-add-param="'.h($k.' — '.$text).'">'.h($text).'</button>';
            }else echo '<small>Введите первые буквы и нажмите кнопку поиска.</small>';
        }
        echo '</div>';
    }
    echo '</div>';if(!$required)echo '</details>';
}
$special=array_filter($schema['fields'],fn($f)=>$f['kind']==='special'&&$f['required']&&!isset($defaults[$f['id']]));
if($special)echo '<p class="cm-warning">Требуют ручного заполнения в расширенных настройках — '.h(implode(', ',array_column($special,'name'))).'.</p>';
endif ?>
<details><summary>Расширенные настройки категории</summary>
<?= cm_field('fields','Поля API в формате JSON',$data['fields']??'{}','textarea',false) ?>
<small>Для нестандартных параметров. Поля формы заменят только одноимённые характеристики. Указанные вручную списки заменят соответствующие списки из общих настроек.</small></details>
<div class="cm-row cm-list-actions"><small>В черновике сохраняются цена, название, упаковка и параметры. Версия описания и выбор фотографий сохраняются для этого магазина.</small>
<div class="cm-actions"><button type="submit" class="cm-button" name="task" value="listing_save" formnovalidate>Сохранить черновик</button>
<?= cm_button('Проверить карточку') ?></div></div></form>
<?php if(isset($result['payload'])): ?>
<div class="cm-stack" id="listing-preview" tabindex="-1">
<h3><?= h($destinations[$target]) ?> · Проверьте отправку</h3>
<strong><?= h($result['input']['title']??$p['name']) ?></strong>
<div class="cm-row"><strong><?= h($p['sku']) ?> · <?= cm_rub($result['m']==='wb'?(int)ceil(cm_cents($result['input']['price'])/100)*100:cm_cents($result['input']['price'])) ?></strong>
<span><?= h(CM_ALBUM[$result['input']['album']]) ?> · <?= count($result['images']) ?> шт.</span></div>
<?php if($result['input']['album']==='mixed'&&($omitted=count(cm_pictures($pid))+count($result['input']['assets'])-count($result['images']))>0): ?>
<p class="cm-warning">В подборку вошли первые 10 изображений. Пропущено фото в конце галереи · <?= $omitted ?>.</p>
<?php endif ?>
<div class="cm-media-strip">
<?php
$galleryLinks=cm_pictures($pid);
$slideMap=array_column(cm_media_set($pid,$result['input']),'position','filename');
if($slideMap)$approvedSlides=cm_card_version($pid,$result['input']['slides_version'])['slides'];
foreach($result['images'] as $j=>$imageHref):
    $approvedFile=basename($imageHref);
    $caption=($j+1).' · ';
    if(isset($slideMap[$approvedFile])){
        $slideNo=$slideMap[$approvedFile];
        $imageHref='?'.http_build_query(['sku'=>$sku,'draft'=>$result['input']['slides_version'],'staged'=>$approvedFile]);
        $caption.='Слайд №'.($slideNo+1).' · фото №'.(($approvedSlides[$slideNo]['photo']??$slideNo%min(7,count($galleryLinks)))+1);
    }else $caption.='Фото №'.(array_search($imageHref,$galleryLinks,true)+1);
?><a href="<?= h($imageHref) ?>" target="_blank" rel="noopener"><img loading="lazy" alt="<?= h($caption) ?>" src="<?= h($imageHref) ?>"><small><?= h($caption) ?></small></a><?php endforeach ?>
</div>
<?php if($result['m']==='wb')cm_empty('WB создаёт карточку и принимает фотографии отдельно. Если на WB уже есть снимки, они сохранятся. Цена округлится вверх до рубля.'); ?>
<?php
$approvedBody=match($result['m']){
    'wb'=>$result['payload'][0]['variants'][0]['description'],
    'ym'=>$result['payload']['offerMappings'][0]['offer']['description'],
    default=>array_column($result['payload']['items'][0]['attributes'],'values','id')[4191][0]['value']??''
};
?>
<details><summary>Проверить описание</summary><p class="cm-list-body"><?= h($approvedBody) ?></p></details>
<details><summary>Данные для площадки</summary><pre><?= h(json_encode($result['payload'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?></pre></details>
<?php if($map['live']): ?>
<?= cm_form('publish',['token'=>$result['token']],'cm-stack',$url.'#placement') ?>
<?php if(!empty($result['input']['assets']))echo cm_check('media_approved','Сверил изображения и разрешаю открыть площадке общедоступные ссылки на выбранные слайды',false,true);
if(!cm_media_visible($pid))echo cm_check('hidden_approved','Разрешаю разместить скрытый на сайте товар '.$sku.' в магазине '.$destinations[$target],false,true); ?>
<?= cm_end('Отправить в выбранный магазин',true,'data-confirm="Отправить эти сведения на площадку?"') ?>
<?php else: ?><a class="cm-button" href="<?= h($connect) ?>">Настроить отправку в магазин</a><?php endif ?>
</div><?php endif ?></section>
