<?php
if (!defined('AVTOM')) exit;

$source=array_diff_key(CM_MARKETS,['site'=>true]);
$types=['question'=>'Вопрос','review'=>'Отзыв','chat'=>'Чат Авито'];
$states=['open'=>'Ждут ответа','pending'=>'В очереди','sent'=>'Отправлены отсюда','answered'=>'С ответом на площадке','archive'=>'Архив'];
$roles=['in'=>'Покупатель','out'=>'Магазин','system'=>'Авито','shop'=>'Магазин','business'=>'Продавец',
    'user'=>'Покупатель','other'=>'Участник обсуждения','answer'=>'Ответ на площадке'];
$moderation=['published'=>'Опубликовано','moderation'=>'На модерации','rejected'=>'Отклонено',
    'PUBLISHED'=>'Опубликовано','AWAITING_MODERATION'=>'На модерации','MODERATION_FAILED'=>'Отклонено',
    'DUPLICATE'=>'Повтор','UNMODERATED'=>'На модерации','BANNED'=>'Заблокировано','DELETED'=>'Удалено'];
$shops=[];
foreach($source as $code=>$label){
    foreach(shop_list($code==='avito'?'avito':'mp') as $shop=>$name)$shops["$code.$shop"]=$label.' · '.$name;
}
$templates=array_column(q_all('SELECT * FROM cm_template ORDER BY title'),'title','body');
$filters=[];$where=['t.head=1'];$params=[];
foreach(['market'=>$source,'kind'=>$types,'channel'=>$shops,'status'=>$states] as $key=>$options){
    $value=$_GET[$key]??($key==='status'?'open':'');
    $filters[$key]=is_string($value)&&isset($options[$value])?$value:'';
    if($filters[$key]!==''){
        $where[]=match($key){'channel'=>"t.market||'.'||t.shop=?",'status'=>'t.state=?',default=>"t.$key=?"};
        $params[]=$filters[$key];
    }
}
$filters['article']=is_string($_GET['article']??null)?mb_substr(trim($_GET['article']),0,255):'';
if($filters['article']!==''){$where[]='t.sku=?';$params[]=$filters['article'];}
$page=max(1,min(1000000,(int)($_GET['page']??1)));
$offset=($page-1)*25;
$detail=max(0,(int)($_GET['thread']??0));
$history=max(1,min(1000000,(int)($_GET['history']??1)));
$skip=($history-1)*25;
$url=static fn(array $changes=[])=>'?'.h(http_build_query($changes+$filters+['page'=>$page]));
if($detail){$where=['t.id=?','t.head=1'];$params=[$detail];$offset=0;}
$rows=q_all("SELECT t.*,j.state job,j.error problem,f.thread loading,f.error problem_read
    FROM cm_thread t LEFT JOIN cm_job j ON j.uniq='reply:'||t.id LEFT JOIN cm_inbox_fetch f ON f.thread=t.id
    WHERE ".implode(' AND ',$where)." ORDER BY t.created DESC,t.id DESC LIMIT 26 OFFSET $offset",$params);
?>
<?php if($detail): ?>
<a class="cm-button" href="<?= $url() ?>">К списку обращений</a>
<?php if(!$rows)cm_empty('Переписка обновилась. Откройте последнее сообщение в списке.'); ?>
<?php else: ?>
<section class="cm-sheet">
<form method="get" class="biz-fields">
<?= cm_select('market','Площадка',[''=>'Все площадки']+$source,$filters['market'])
    .cm_select('channel','Магазин',[''=>'Все магазины']+$shops,$filters['channel'])
    .cm_select('kind','Тип',[''=>'Все типы']+$types,$filters['kind'])
    .cm_select('status','Статус',[''=>'Все статусы']+$states,$filters['status'])
    .cm_field('article','Артикул или ID товара',$filters['article'],'text',false,'maxlength="255"')
    .cm_button('Показать') ?>
</form>
<div class="cm-top"><div class="cm-actions">
<a href="?status=open">Ждут ответа · <?= (int)q_val("SELECT count(*) FROM cm_thread WHERE head=1 AND state='open'") ?></a>
<a href="?status=">Вся переписка</a></div>
<?php if(is_owner()&&!$rows): ?><a href="/admin/commerce/connections">Настроить обмен</a><?php endif ?></div>
<?php if(is_owner()): ?><details><summary>Шаблоны ответов · <?= count($templates) ?></summary>
<?php foreach($templates as $body=>$title)echo '<div class="cm-row"><div><b>'.h($title).'</b><p>'.nl2br(h($body)).'</p></div></div>'; ?>
<small>Чтобы обновить шаблон, сохраните новый текст под тем же названием.</small>
<?= cm_form('template').cm_field('title','Название шаблона','','text',true,'maxlength="80"')
    .cm_field('body','Текст ответа','','textarea',true,'maxlength="1500"').cm_end('Сохранить шаблон',false) ?>
</details><?php endif ?>
<?php if(!$rows)cm_empty('По этим условиям обращений нет. После обмена с площадками здесь появятся новые сообщения.'); ?>
</section>
<?php endif ?>
<?php foreach(array_slice($rows,0,25) as $r):
$chat=$r['kind']==='chat';$thread=$r['id'];
$label=$shops[$r['market'].'.'.$r['shop']]??(CM_MARKETS[$r['market']].' · №'.$r['shop']);
$parts=$chat
    ?q_all("SELECT body,direction role,created,moderation FROM cm_thread WHERE kind='chat' AND shop=? AND account=? AND dialog=?
        AND head=0 ORDER BY created DESC,id DESC LIMIT 26 OFFSET $skip",[$r['shop'],$r['account'],$r['dialog']])
    :q_all("SELECT body,role,created,moderation FROM cm_inbox_part WHERE thread=? ORDER BY created DESC,rowid DESC LIMIT 26 OFFSET $skip",[$thread]);
?>
<article class="cm-sheet" id="thread-<?= $thread ?>">
<div class="cm-top"><h2><?= $chat?'Чат':$types[$r['kind']] ?> · <?= h($label) ?></h2><small><?= cm_time($r['created']) ?></small></div>
<div class="cm-top">
<strong><?= match($r['state']){'open'=>'Ждёт ответа','sent'=>'Ответ отправлен','answered'=>'Есть ответ',default=>$states[$r['state']]} ?></strong>
<small><?= h(implode(' · ',array_filter([
    $r['sku']!==''?(($chat?'Объявление № ':'Товар ').$r['sku']):'',
    $r['rating']?(int)$r['rating'].' из 5':''
]))) ?></small>
</div>
<?php if($parts): ?>
<details<?= $detail?' open':'' ?>><summary><?= $chat?'Ранее в диалоге':'Ответы и комментарии' ?></summary>
<?php foreach(array_reverse(array_slice($parts,0,25)) as $part): ?>
<div class="cm-row"><div>
<b><?= $roles[$part['role']] ?></b>
<small><?= h(implode(' · ',array_filter([$part['created']?cm_time($part['created']):'',$moderation[$part['moderation']]??'']))) ?></small>
<p><?= nl2br(h($part['body'])) ?></p>
</div></div>
<?php endforeach ?>
<div class="cm-actions">
<?php if($history>1): ?><a href="<?= $url(['thread'=>$thread,'history'=>$history-1]) ?>">К новым сообщениям</a><?php endif ?>
<?php if(count($parts)>25): ?><a href="<?= $url(['thread'=>$thread,'history'=>$history+1]) ?>">Ранее</a><?php endif ?>
</div></details>
<?php endif ?>
<?php if($r['problem_read']): ?><p class="cm-warning"><?= h($r['problem_read']) ?> Фоновая загрузка истории повторится позже.</p>
<?php elseif($r['loading']): ?><small>История загружается. Обновите страницу позже.</small><?php endif ?>
<div>
<?php if($chat): ?><b><?= $roles[$r['direction']] ?></b><?php endif ?>
<p><?= $r['body']!==''?nl2br(h($r['body'])):'Оценка без текста' ?></p>
</div>
<?php if(!$chat&&$r['loading']&&$r['state']==='open'): ?>
<small>Форма ответа появится после сверки с площадкой, если обращение ещё открыто.</small>
<?php elseif($r['state']==='open'&&cm_inbox_reply_enabled($r)):
$limit=$chat?1000:1500;
$available=array_filter($templates,static fn($body)=>mb_strlen((string)$body)<=$limit,ARRAY_FILTER_USE_KEY);
$draft=($why??'')!==''&&($_POST['task']??'')==='reply'&&(int)($_POST['id']??0)===$thread&&is_string($_POST['answer']??null)?$_POST['answer']:'';
?>
<?= cm_form('reply',['id'=>$thread],'cm-stack') ?>
<?php if($available)echo cm_select('template','Подставить шаблон',[''=>'Свой ответ']+$available,null,'data-template'); ?>
<?= cm_field('answer','Ваш ответ, до '.$limit.' знаков',$draft,'textarea',true,'maxlength="'.$limit.'"') ?>
<?php if(!cm_cfg('network'))cm_empty('Обмен приостановлен. Ответ останется в очереди до включения обмена.'); ?>
<?= cm_end('Отправить ответ',true,'data-confirm="Отправить ответ покупателю?"') ?>
<?php elseif($r['state']==='open'): ?><small>Для этого магазина отправка ответов отключена.</small>
<?php elseif($r['state']==='archive'): ?><small>Площадка не запрашивает ответ. Подтверждённого ответа магазина нет.</small>
<?php else: ?>
<?php if($r['answer']!==null&&$r['answer']!==''): ?>
<div class="cm-notice"><b><?= $r['state']==='pending'?'Текст в очереди':'Ответ магазина' ?></b><p><?= nl2br(h($r['answer'])) ?></p></div>
<?php endif ?>
<?php if(isset($moderation[$r['moderation']])): ?><small><?= $moderation[$r['moderation']] ?></small><?php endif ?>
<?php if($r['job']==='review'): ?><p class="cm-warning"><?= h($r['problem']) ?> Проверьте результат в кабинете площадки.</p><?php endif ?>
<?php endif ?>
</article>
<?php endforeach;
if(!$detail&&($page>1||count($rows)>25)){
    echo '<nav class="cm-actions" aria-label="Страницы обращений">';
    if($page>1)echo '<a class="cm-button" href="'.$url(['page'=>$page-1]).'">Назад</a>';
    if(count($rows)>25)echo '<a class="cm-button" href="'.$url(['page'=>$page+1]).'">Следующие сообщения</a>';
    echo '</nav>';
}
