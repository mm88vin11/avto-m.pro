<?php
if (!defined('AVTOM')) exit;

$m=$_GET['market']??'';$kind=$_GET['kind']??'';$status=$_GET['status']??'open';
$source=array_diff_key(CM_MARKETS,['site'=>true]);
$types=['question'=>'Вопрос','review'=>'Отзыв'];$states=['open'=>'Ждут ответа','pending'=>'В очереди','sent'=>'Отправлены'];
$templates=array_column(q_all('SELECT * FROM cm_template ORDER BY title'),'title','body');
$where=[];$params=[];
foreach(['market'=>[$source,$m],'kind'=>[$types,$kind],'state'=>[$states,$status]] as $key=>[$options,$v]){
    if(isset($options[$v])){$where[]="$key=?";$params[]=$v;}
}
$offset=max(0,(int)($_GET['page']??1)-1)*25;
$rows=q_all('SELECT * FROM cm_thread WHERE '.($where?implode(' AND ',$where):'1=1')." ORDER BY created DESC,id DESC LIMIT 26 OFFSET $offset",$params);
?>
<section class="cm-sheet">
<form method="get" class="cm-grid"><?= cm_select('market','Площадка',[''=>'Все площадки']+$source,$m).cm_select('kind','Тип',[''=>'Все сообщения']+$types,$kind).cm_select('status','Статус',[''=>'Все статусы']+$states,$status).cm_button('Применить фильтры') ?></form>
<?php if(is_owner()): ?><details><summary>Шаблоны ответов · <?= count($templates) ?></summary>
<?php foreach($templates as $body=>$title)echo '<p><b>'.h($title).'</b> · '.h($body).'</p>'; ?>
<?= cm_form('template').cm_field('title','Название шаблона').cm_field('body','Текст ответа','','textarea').cm_end('Сохранить шаблон',false) ?></details><?php endif ?>
<?php if(!$rows)cm_empty('По этим условиям обращений пока нет. После синхронизации здесь будут вопросы и отзывы покупателей.'); ?>
</section>
<?php foreach(array_slice($rows,0,25) as $r): ?>
<section class="cm-sheet">
<div class="cm-top"><strong><?= $types[$r['kind']] ?> · <?= CM_MARKETS[$r['market']] ?> · <?= h(shop_list($r['market']==='avito'?'avito':'mp')[$r['shop']]??'') ?></strong><span><?= h($r['sku']) ?><?= $r['rating']?' · '.(int)$r['rating'].' из 5':'' ?></span><small><?= cm_time($r['created']) ?></small></div>
<p><?= nl2br(h($r['body']?:'Оценка без текста')) ?></p>
<?php if($r['state']==='open'): ?>
<?= cm_form('reply',['id'=>$r['id']],'cm-stack') ?>
<?php if($templates)echo cm_select('template','Подставить шаблон',[''=>'Свой ответ']+$templates,null,'data-template'); ?>
<?= cm_field('answer','Ваш ответ','','textarea',true,'maxlength="1500"').cm_end('Отправить ответ') ?>
<?php else: ?><small><?= $r['state']==='sent'?'Отправлено на площадку':'В очереди' ?></small><p><?= h($r['answer']) ?></p><?php endif ?>
</section>
<?php endforeach;
if(count($rows)>25)echo '<a href="?'.h(http_build_query(['page'=>$offset/25+2]+$_GET)).'">Следующие сообщения</a>';
