<?php
if (!defined('AVTOM')) exit;

$source=array_diff_key(CM_MARKETS,['site'=>true]);
$types=['question'=>'Вопрос','review'=>'Отзыв','chat'=>'Чат Авито'];
$states=['open'=>'Ждут ответа','pending'=>'В очереди','sent'=>'Отправлены отсюда','answered'=>'С ответом на площадке','archive'=>'Архив'];
$roles=['in'=>'Покупатель','out'=>'Магазин','system'=>'Авито','shop'=>'Магазин','business'=>'Продавец',
    'user'=>'Покупатель','other'=>'Участник обсуждения','answer'=>'Ответ на площадке'];
$moderation=['published'=>'Опубликовано','moderation'=>'На модерации','rejected'=>'Отклонено',
    'PUBLISHED'=>'Опубликовано','AWAITING_MODERATION'=>'На модерации','MODERATION_FAILED'=>'Отклонено',
    'reviewRequired'=>'На модерации','wbRu'=>'Опубликовано','DUPLICATE'=>'Повтор','UNMODERATED'=>'На модерации','BANNED'=>'Заблокировано','DELETED'=>'Удалено'];
$shops=[];
foreach($source as $code=>$label){
    foreach(shop_list($code==='avito'?'avito':'mp') as $shop=>$name)$shops["$code.$shop"]=$label.' · '.$name;
}
$templates=array_column(q_all('SELECT * FROM cm_template ORDER BY title'),'title','body');
$visible="(t.head=1 OR (t.state='pending' AND w.outcome IN ('review','sending')))";
$filters=[];$where=[$visible];$params=[];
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
$views=[''=>'Все обращения','late'=>'Ждут более суток','low'=>'Оценка 1–3','draft'=>'Черновики','trouble'=>'Нужно проверить'];
$sorts=['latest'=>'Сначала новые','oldest'=>'Сначала старые','rating'=>'Сначала низкая оценка'];
$filters['view']=is_string($_GET['view']??null)&&isset($views[$_GET['view']])?$_GET['view']:'';
$filters['sort']=is_string($_GET['sort']??null)&&isset($sorts[$_GET['sort']])?$_GET['sort']:'latest';
$order=match($filters['sort']){'oldest'=>'t.created,t.id','rating'=>'COALESCE(NULLIF(t.rating,0),6),t.created,t.id',default=>'t.created DESC,t.id DESC'};
$joins=" FROM cm_thread t LEFT JOIN cm_job j ON j.uniq='reply:'||t.id
    LEFT JOIN cm_inbox_fetch f ON f.thread=t.id LEFT JOIN cm_reply_work w ON w.thread=t.id";
$day=time()-86400;
$tests=['late'=>"t.state='open' AND t.created<=$day",'low'=>"t.rating BETWEEN 1 AND 3",
    'draft'=>"t.state='open' AND w.outcome='draft'",'trouble'=>"(j.state='review' OR w.outcome='review' OR f.error<>'' OR t.moderation IN ('rejected','MODERATION_FAILED','BANNED')
        OR EXISTS(SELECT 1 FROM cm_inbox_part i WHERE i.thread=t.id AND i.moderation IN ('rejected','MODERATION_FAILED','BANNED')))"];
if($filters['view']!=='')$where[]=$tests[$filters['view']];
$page=max(1,min(1000000,(int)($_GET['page']??1)));
$offset=($page-1)*25;
$detail=max(0,(int)($_GET['thread']??0));
$history=max(1,min(1000000,(int)($_GET['history']??1)));
$skip=($history-1)*25;
$url=static fn(array $changes=[])=>'?'.h(http_build_query($changes+$filters+['page'=>$page]));
if($detail){$where=['t.id=?',$visible];$params=[$detail];$offset=0;}
$rows=q_all("SELECT t.*,j.state job,j.error problem,f.thread loading,f.error problem_read
    $joins WHERE ".implode(' AND ',$where)." ORDER BY $order LIMIT 26 OFFSET $offset",$params);
?>
<?php if($detail): ?>
<a class="cm-button" href="<?= $url() ?>">К списку обращений</a>
<?php if(!$rows)cm_empty('Переписка обновилась. Откройте последнее сообщение в списке.'); ?>
<?php else: ?>
<?php
$totals=q_one("SELECT sum(t.state='open') waiting,sum(".$tests['late'].") late,
    sum(t.state='open' AND ".$tests['low'].") low,sum(".$tests['draft'].") draft,sum(".$tests['trouble'].") trouble
    $joins WHERE $visible");
$sync=[];
foreach(cm_cfg('channels',[]) as $channel=>$cfg){
    if(!isset($shops[$channel]))continue;
    foreach($types as $kind=>$label){
        if(empty($cfg[$kind]))continue;
        $cycle=q_one('SELECT updated,error FROM cm_sync WHERE name=?',[$channel.'.'.$kind]);
        $sync[]=[$shops[$channel].' · '.$label,$cycle['updated']??null,($cycle['error']??'')!==''];
    }
}
?>
<section class="cm-sheet">
<div class="cm-top"><h2>План ответов</h2><a href="?status=">Вся переписка</a></div>
<nav class="biz-report" aria-label="Обращения по всем магазинам">
<?php foreach(['waiting'=>'Ждут ответа','late'=>'Дольше суток','low'=>'Оценка 1–3','draft'=>'Черновики','trouble'=>'Нужна проверка'] as $k=>$caption):
$href='?'.http_build_query(['status'=>$k==='trouble'?'':'open','view'=>$k==='waiting'?'':$k,'sort'=>'oldest']); ?>
<div><a href="<?= h($href) ?>"><?= $caption ?></a><strong><?= (int)$totals[$k] ?></strong></div>
<?php endforeach ?>
</nav>
<?php if(!cm_cfg('network')): ?><p class="cm-warning">Обмен приостановлен. Можно готовить черновики. Передача из очереди начнётся после включения обмена.</p><?php endif ?>
<?php if($sync): $stale=count(array_filter($sync,fn($v)=>!$v[1]||$v[2]||$v[1]<time()-3600)); ?>
<details><summary>Состояние обмена · <?= $stale?'проверить источники ('.$stale.')':'источники обновлялись за последний час' ?></summary>
<small>Показана последняя попытка загрузки списка. История и комментарии загружаются отдельно.</small>
<?php foreach($sync as [$name,$at,$failed]): ?><div class="cm-row"><b><?= h($name) ?></b><span><?= $at?cm_time($at):'Загрузок ещё нет' ?></span>
<?php if($failed||$at<time()-3600): ?><strong><?= $failed?'Ошибка загрузки':'Проверьте обмен' ?></strong><?php endif ?></div><?php endforeach ?>
<?php if(is_owner()): ?><a href="/admin/commerce/jobs">Проверить очередь</a><?php endif ?>
</details>
<?php elseif(is_owner()): ?><a href="/admin/commerce/connections">Настроить обмен</a><?php endif ?>
<form method="get" class="biz-fields">
<?= cm_select('market','Площадка',[''=>'Все площадки']+$source,$filters['market'])
    .cm_select('channel','Магазин',[''=>'Все магазины']+$shops,$filters['channel'])
    .cm_select('kind','Тип',[''=>'Все типы']+$types,$filters['kind'])
    .cm_select('status','Статус',[''=>'Все статусы']+$states,$filters['status'])
    .cm_select('view','Отбор',$views,$filters['view'])
    .cm_select('sort','Порядок',$sorts,$filters['sort'])
    .cm_field('article','Артикул или ID товара',$filters['article'],'text',false,'maxlength="255"')
    .cm_button('Показать') ?>
</form>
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
$work=cm_reply_work($thread);$product=cm_reply_product($r);
$fields=['id'=>$thread,'stamp'=>cm_reply_stamp($r,$work)];
$label=$shops[$r['market'].'.'.$r['shop']]??(CM_MARKETS[$r['market']].' · №'.$r['shop']);
$parts=$chat
    ?q_all("SELECT body,direction role,created,moderation FROM cm_thread WHERE kind='chat' AND shop=? AND account=? AND dialog=?
        AND head=0 AND id<>? AND created<=? ORDER BY created DESC,id DESC LIMIT 26 OFFSET $skip",[$r['shop'],$r['account'],$r['dialog'],$thread,$r['created']])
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
<div class="cm-row"><span>Обращение №<?= $thread ?>
<?php if($r['state']==='open'&&$r['created']<=$day): ?><strong> · Ждёт более суток</strong><?php endif ?></span>
<?php if(!$detail): ?><a href="<?= $url(['thread'=>$thread]) ?>">Открыть обращение</a><?php endif ?></div>
<?php if($product): ?>
<details<?= $detail?' open':'' ?>><summary><?= h($product['sku'].' · '.$product['name']) ?></summary>
<div class="cm-stack"><div>
<?php if($product['brand']): ?><p>Бренд · <?= h($product['brand']) ?></p><?php endif ?>
<?php if($product['oem']): ?><p>OEM · <?= h($product['oem']) ?></p><?php endif ?>
<?php if($product['updated']): ?><p>На складе за вычетом резерва · <?= max(0,$product['qty']-$product['buffer']) ?> шт.</p><small>По данным магазина на <?= cm_time($product['updated']) ?>. Уточните остаток площадки перед обещанием покупателю.</small><?php endif ?>
</div><a href="<?= cm_page('stock').'?sku='.rawurlencode($product['sku']) ?>">Остатки товара</a></div>
</details>
<?php elseif($r['sku']!==''): ?><small>Товар не удалось однозначно связать с карточкой этого магазина. Сверьте артикул на площадке.</small><?php endif ?>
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
<?php if($chat&&!$r['head']): ?><p class="cm-warning">В диалоге есть более новые сообщения. Сверьте результат этой попытки отдельно.</p><?php endif ?>
<?php if($chat): ?><b><?= $roles[$r['direction']] ?></b><?php endif ?>
<p><?= $r['body']!==''?nl2br(h($r['body'])):'Оценка без текста' ?></p>
</div>
<?php if($r['state']==='open'):
$limit=$chat?1000:1500;
$available=array_filter($templates,static fn($body)=>mb_strlen((string)$body)<=$limit,ARRAY_FILTER_USE_KEY);
$retryDraft=($why??'')!==''&&($_POST['task']??'')==='reply_draft'&&(int)($_POST['id']??0)===$thread&&is_string($_POST['answer']??null);
$draft=$retryDraft?$_POST['answer']:($work['body']??'');
$blocked=(!$chat&&$r['loading'])||!cm_inbox_reply_enabled($r);
if(!$chat&&$r['loading']): ?><small>Отправка станет доступна после загрузки ответов с площадки.</small>
<?php elseif(!cm_inbox_reply_enabled($r)): ?><small>Для этого магазина отправка ответов отключена. Черновики доступны сотрудникам.</small><?php endif ?>
<?php if($work):
$issues=cm_reply_issues($r,$work['body']);
if(!hash_equals($work['context'],cm_reply_context($r)))$issues[]='Изменились переписка, карточка или магазин. Сверьте данные и сохраните черновик заново.'; ?>
<div class="cm-notice"><b>Черновик · <?= h($work['editor']) ?></b><small><?= cm_time($work['edited']) ?> · <?= mb_strlen($work['body']) ?> из <?= $limit ?> знаков</small>
<p><?= nl2br(h($work['body'])) ?></p></div>
<?php foreach($issues as $issue): ?><p class="cm-warning"><?= h($issue) ?></p><?php endforeach ?>
<?php if(!$blocked&&!$issues&&!$retryDraft): ?>
<?= cm_form('reply',$fields,'cm-stack')
    .cm_check('confirm','Проверил текст, товар и получателя. Отправить сохранённый ответ покупателю через магазин «'.$label.'»',false,true)
    .cm_end('Отправить ответ',true,'data-confirm="Поставить проверенный ответ в очередь?"') ?>
<?php endif ?>
<details<?= $issues||$retryDraft?' open':'' ?>><summary>Изменить черновик</summary>
<?php endif ?>
<?= cm_form('reply_draft',$fields,'cm-stack') ?>
<?php if($available)echo cm_select('template','Подставить шаблон',[''=>'Свой ответ']+$available,null,'data-template'); ?>
<?= cm_field('answer','Ваш ответ, до '.$limit.' знаков',$draft,'textarea',true,'maxlength="'.$limit.'" rows="4"') ?>
<small>Сначала сохраните текст для проверки. Избегайте личных контактов и внешних ссылок.</small>
<?= cm_end('Сохранить черновик',false) ?>
<?php if($work): ?></details><?php endif ?>
<?php elseif($r['state']==='archive'): ?><small><?= ($work['outcome']??'')==='closed'?'Владелец закрыл обращение без повтора.':'Площадка не запрашивает ответ. Подтверждённого ответа магазина нет.' ?></small>
<?php else: ?>
<?php if($r['answer']!==null&&$r['answer']!==''): ?>
<div class="cm-notice"><b><?= $r['state']==='pending'?'Проверенный текст':'Ответ магазина' ?></b><p><?= nl2br(h($r['answer'])) ?></p></div>
<?php endif ?>
<?php if(!empty($work['approver'])): ?><small>Подтвердил <?= h($work['approver']) ?> · <?= cm_time($work['approved']) ?></small><?php endif ?>
<?php if(isset($moderation[$r['moderation']])): ?><small><?= $moderation[$r['moderation']] ?></small><?php endif ?>
<?php if($r['job']==='review'): ?><p class="cm-warning"><?= h($r['problem']) ?> Проверьте результат в кабинете площадки.</p><?php endif ?>
<?php if($r['state']==='pending'&&$work&&$work['outcome']==='queued'&&in_array($r['job'],['pending','review','retry'],true)): ?>
<?= cm_form('reply_cancel',$fields,'cm-stack').cm_check('confirm','Снять ответ с отправки',false,true).cm_end('Вернуть в черновики',false) ?>
<?php elseif($r['state']==='pending'&&$work&&$work['started']&&in_array($r['job'],['review',null],true)): ?>
<p class="cm-warning">Попытка уже была. Повтор из очереди заблокирован. Сверьте текст и время на площадке.</p>
<?php if(is_owner()): ?>
<?= cm_form('reply_settle',$fields,'cm-stack')
    .cm_select('outcome','Результат сверки',[''=>'Выберите результат','confirmed'=>'Наш ответ есть на площадке','closed'=>'Закрыть без повторной отправки'])
    .cm_check('confirm','Проверил переписку в кабинете и подтверждаю результат',false,true).cm_end('Сохранить результат',false) ?>
<?php endif ?>
<?php endif ?>
<?php endif ?>
<?php if(!empty($work['resolver'])): ?><small>Сверил <?= h($work['resolver']) ?> · <?= cm_time($work['settled']) ?></small><?php endif ?>
</article>
<?php endforeach;
if(!$detail&&($page>1||count($rows)>25)){
    echo '<nav class="cm-actions" aria-label="Страницы обращений">';
    if($page>1)echo '<a class="cm-button" href="'.$url(['page'=>$page-1]).'">Назад</a>';
    if(count($rows)>25)echo '<a class="cm-button" href="'.$url(['page'=>$page+1]).'">Следующие сообщения</a>';
    echo '</nav>';
}
