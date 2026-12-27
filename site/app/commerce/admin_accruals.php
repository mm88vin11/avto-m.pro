<?php
if(!defined('AVTOM'))exit;

$id=cm_int($_GET['report'],0,2147483647);
$shops=array_filter($channels,fn($c)=>preg_match('/^(ozon|wb|ym)\./',$c),ARRAY_FILTER_USE_KEY);
?>
<div class="cm-row"><a href="?<?= h(http_build_query(array_intersect_key($_GET,array_flip(['from','to','channel'])))) ?>">← К финансам</a>
<a href="/admin/commerce/connections?section=channels">Настроить обмен</a></div>
<?php if(!$id): ?>
<section class="cm-sheet">
<h2>Начисления по заказам</h2>
<p>На WB выберите даты отчёта реализации. Для Ozon и Маркета укажите даты создания полученных заказов со своего склада. Можно запросить до 31 дня за раз.</p>
<?php if(!cm_cfg('network'))cm_empty('Внешние запросы выключены. Задание останется в очереди до подключения.'); ?>
<?= cm_form('charge_start',[],'biz-fields').cm_select('channel','Магазин',$shops,$_GET['channel']??'')
.cm_field('from','Дата начала',$_GET['from']??date('Y-m-01'),'date').cm_field('to','Дата окончания',$_GET['to']??date('Y-m-d'),'date').cm_end('Запросить отчёт') ?>
<small>Потребуются права на чтение отчётов. Суммы в заказах обновятся только после вашей сверки.</small>
</section>
<?php require __DIR__.'/admin_charge_schedule.php'; ?>
<section class="cm-sheet" id="history">
<?php
$filterShop=$_GET['store']??'';
$filterState=$_GET['state']??'';
$stores=$shops;
foreach(q_all('SELECT DISTINCT channel FROM cm_charge_run') as $sh)$stores[$sh['channel']]??=$sh['channel'];
if(!is_string($filterShop)||!isset($stores[$filterShop]))$filterShop='';
if(!is_string($filterState)||!isset(CM_CHARGE_STATE[$filterState]))$filterState='';
$cond=[];$whereArgs=[];
if($filterShop!==''){$cond[]='channel=?';$whereArgs[]=$filterShop;}
if($filterState!==''){$cond[]='state=?';$whereArgs[]=$filterState;}
$where=$cond?' WHERE '.implode(' AND ',$cond):'';
$hits=(int)q_val('SELECT count(*) FROM cm_charge_run'.$where,$whereArgs);
$pages=max(1,(int)ceil($hits/40));
$page=min($pages,max(1,(int)($_GET['page']??1)));
$href=static fn(int $i)=>h('?'.http_build_query(['report'=>0,'state'=>$filterState,'store'=>$filterShop,'page'=>$i]).'#history');
$runs=q_all('SELECT id,channel,start,finish,state,updated FROM cm_charge_run'.$where.' ORDER BY id DESC LIMIT 40 OFFSET '.(40*($page-1)),$whereArgs);
?>
<div class="cm-row"><h2>История загрузок</h2><span>Отчётов · <?= $hits ?></span></div>
<form method="get" class="cm-actions" action="#history">
<?= cm_hidden('report',0).cm_select('store','Магазин в истории',[''=>'Все магазины']+$stores,$filterShop)
.cm_select('state','Результат загрузки',[''=>'Все результаты']+CM_CHARGE_STATE,$filterState).cm_button('Найти отчёты') ?>
<?php if($cond): ?><a href="?report=0#history">Сбросить фильтры</a><?php endif ?>
</form>
<?php if(!$runs)cm_empty($cond?'Нет отчётов по этим условиям. Измените фильтры.':'Здесь появятся отчёты по магазинам и даты загрузки.');
foreach($runs as $row): ?>
<div class="cm-row"><div><a href="?report=<?= $row['id'] ?>">№<?= $row['id'] ?> · <?= h($channels[$row['channel']]??$row['channel']) ?></a>
<small><?= date('d.m.Y',$row['start']).' — '.date('d.m.Y',$row['finish']-1) ?></small></div>
<span><?= CM_CHARGE_STATE[$row['state']] ?></span><small><?= cm_time($row['updated']) ?></small></div>
<?php endforeach ?>
<?php if($pages>1): ?>
<nav class="cm-row" aria-label="Страницы истории">
<?php if($page>1): ?><a href="<?= $href($page-1) ?>">← Назад</a><?php endif ?>
<span>Страница <?= $page ?> из <?= $pages ?></span>
<?php if($page<$pages): ?><a href="<?= $href($page+1) ?>">Далее →</a><?php endif ?>
</nav>
<?php endif ?>
</section>
<?php return;endif;
$r=q_one('SELECT * FROM cm_charge_run WHERE id=?',[$id]);cm_require($r,'Отчёт не найден.');
$ozon=str_starts_with($r['channel'],'ozon.');
$wb=str_starts_with($r['channel'],'wb.');
?>
<section class="cm-sheet">
<div class="cm-row"><a href="?report=0">Все загрузки</a><small>Последняя проверка · <?= cm_time($r['updated']) ?></small></div>
<div class="cm-row"><h2><?= h($channels[$r['channel']]??$r['channel']) ?> · №<?= $id ?></h2><span><?= date('d.m.Y',$r['start']).' — '.date('d.m.Y',$r['finish']-1) ?></span></div>
<?php if($r['state']!=='done'): ?>
<p><?= CM_CHARGE_STATE[$r['state']] ?>. Получено страниц · <?= $r['pages'] ?>.</p>
<?php if(!cm_cfg('network'))cm_empty('Обмен на сервере выключен. Разрешите его после проверки настроек.');
if($r['reason'])echo '<p class="cm-warning">'.h($r['reason']).'</p>';
if($r['state']!=='cancelled'): ?>
<div class="cm-actions"><a class="cm-button" href="?report=<?= $id ?>">Обновить статус</a><a href="/admin/commerce/jobs">Очередь</a>
<?php if($r['state']==='error'): ?><?= cm_form('charge_retry',['id'=>$id],'').cm_end('Продолжить загрузку') ?><?php endif ?>
<?= cm_form('charge_cancel',['id'=>$id],'').cm_end('Остановить загрузку',false,'data-confirm="Остановить загрузку отчёта?"') ?></div>
<?php else: ?><a href="?report=0">Запросить заново</a><?php endif ?>
</section>
<?php return; endif;
if(isset($_GET['compare_fees'])){
    echo '</section>';
    require __DIR__.'/admin_charge_watch.php';return;
}
[$sql,$args]=cm_charge_query($r);
$base='?report='.$id;
$filter=$_GET['filter']??'all';
$parts=['all'=>['Все строки','1=1'],'known'=>['Есть заказ','sale IS NOT NULL'],'unmatched'=>['Нет связи с заказом','sale IS NULL'],'unknown'=>['Уточнить статью',"category='unknown'"]];
cm_require(is_string($filter)&&isset($parts[$filter]),'Выберите фильтр отчёта.');
$counts=q_one("SELECT count(*) AS n, count(DISTINCT sale) AS sales, count(CASE WHEN sale IS NULL THEN 1 END) AS unlinked, count(CASE WHEN category='unknown' THEN 1 END) AS unclear FROM ($sql)",$args);
$page=cm_int($_GET['page']??1,1,100000);
$list=q_all("SELECT * FROM ($sql) WHERE ".$parts[$filter][1]." ORDER BY id LIMIT 41 OFFSET ".(($page-1)*40),$args);
?>
<div class="biz-report">
<?php foreach(['n'=>'Строк','sales'=>'Заказов найдено','unlinked'=>'Без привязки','unclear'=>'Уточнить статью'] as $k=>$name): ?>
<div><small><?= $name ?></small><strong><?= $counts[$k] ?></strong></div>
<?php endforeach ?></div>
<?php if(!$counts['n'])cm_empty('В ответе площадки нет начислений. Проверьте период или повторите запрос после формирования отчёта.');
elseif($wb)cm_empty('Сверяем по идентификатору заказа WB. Суммы к перечислению и вознаграждение до вычета услуг показаны справочно. Сверьте фактическую комиссию и НДС по документам.');
elseif($ozon)cm_empty('Удержания показаны со знаком плюс, зачисления со знаком минус. Выберите статью для каждой услуги. Продажу и другие справочные операции оставьте вне расходов. Общие услуги без номера отправления проверяйте по выписке отдельно.');
else cm_empty('В стоимость услуг Маркета входят корректировки. При проверке заказа они суммируются по каждой статье.');
if($counts['unlinked'])cm_empty('Строки без связи остаются здесь. Не подбираем заказы по похожей сумме или артикулу.');
?>
<div class="cm-actions">
<?php if($counts['sales']): ?><a class="cm-button cm-primary" href="<?= $base ?>&amp;compare_fees=1">Сравнить удержания с расчётом</a><?php endif ?>
<a href="<?= $base ?>&amp;charge_export=1">Скачать все строки CSV</a></div>
</section>
<?php if($ozon&&$counts['n']):
$rules=q_all("SELECT MIN(id) AS row,code,label,category FROM ($sql) GROUP BY code,label,category ORDER BY category='unknown' DESC,label",$args);
$classes=array_column(q_all('SELECT * FROM cm_charge_code WHERE channel=?',[$r['channel']]),null,'code'); ?>
<section class="cm-sheet"><details <?= $counts['unclear']?'open':'' ?>>
<summary>Статьи расходов Ozon · <?= count($rules) ?></summary>
<p>Один раз выберите статью для каждого вида начисления этого магазина. Суммы, которые уже проверены по документам, сохранятся.</p>
<?php foreach($rules as $rule):
$old=$classes[$rule['code']]??null;
echo cm_form('charge_map',['id'=>$id,'row'=>$rule['row'],'previous'=>hash('sha256',cm_json($old))],'cm-actions').cm_select('bucket',$rule['label'].' · '.$rule['code'],CM_CHARGE_BUCKET,$rule['category']).cm_end('Запомнить',false);
endforeach ?></details></section>
<?php endif ?>
<section class="cm-sheet">
<div class="cm-actions"><?php foreach($parts as $k=>[$name])echo '<a class="cm-button'.($filter===$k?' cm-primary':'').'" href="'.$base.'&amp;filter='.$k.'">'.$name.'</a>'; ?></div>
<?php if(!$list): cm_empty('По этому фильтру строк нет.');else: ?>
<table><thead><tr><th>Заказ</th><th>Услуга</th><th>Статья</th><th>Сумма</th><th>Действие</th></tr></thead><tbody>
<?php foreach(array_slice($list,0,40) as $line): ?>
<tr><td data-title="Заказ"><?= $line['sale']?'№'.$line['sale']:'Без привязки' ?><small><?= h($line['external']) ?></small></td>
<td data-title="Услуга"><?= h($line['label']) ?><small><?= h(implode(' · ',array_filter([$line['code'],$line['booked'],$line['sku']]))) ?></small></td>
<td data-title="Статья"><?= CM_CHARGE_BUCKET[$line['category']] ?></td><td data-title="Сумма"><?= cm_rub($line['amount']) ?></td>
<td data-title="Действие"><?php if($line['stage']==='done'): ?><a href="?sale=<?= $line['sale'] ?>&amp;source=<?= $id ?>">Сверить заказ</a>
<?php elseif($line['sale']): ?><a href="/admin/commerce/orders?id=<?= $line['sale'] ?>">Открыть заказ</a><?php else: ?>Сверьте номер<?php endif ?></td></tr>
<?php endforeach ?></tbody></table>
<?php endif ?>
<div class="cm-actions"><?php foreach([-1=>'Назад',1=>'Далее'] as $i=>$text)if($i<0?$page>1:count($list)>40)echo '<a href="'.$base.'&amp;filter='.$filter.'&amp;page='.($page+$i).'">'.$text.'</a>'; ?></div>
</section>
