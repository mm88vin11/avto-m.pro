<?php
if (!defined('AVTOM')) exit;

$network=cm_cfg('network')===true;
$channels=cm_cfg('channels',[]);
$enabled=['order'=>'заказы','review'=>'отзывы','question'=>'вопросы','stock'=>'остатки','reply'=>'ответы','publish'=>'карточки'];
?>
<section class="cm-sheet">
<div class="cm-top"><h2>Магазины и сервисы</h2><strong><?= $network?'Разрешены запросы к API':'Внешние запросы выключены' ?></strong></div>
<?php if(!$network)cm_empty('Для подключения сервисов специалисту нужно настроить закрытый конфигурационный файл и запуск очереди. Ключи продавцов остаются в настройках магазинов.');
foreach(shop_list('mp') as $i=>$name){
    try{
        $a=mp_api_for_shop($i);
        $keys=array_keys(array_filter(['wb'=>!empty($a['wb_token']),'ozon'=>!empty($a['ozon_client_id'])&&!empty($a['ozon_api_key']),'ym'=>!empty($a['ymarket_token'])&&!empty($a['ymarket_business_id'])]));
        echo '<div class="cm-row"><strong>'.h($name).'</strong><span>'.($keys?'Есть ключи · '.implode(', ',array_map(fn($k)=>CM_MARKETS[$k],$keys)):'Нет ключей продавца').'</span><a href="'.($i?'/admin/shop/'.$i:'/admin').'/products/mp">Настроить магазин</a></div>';
    }catch(Throwable $e){cm_empty(cm_safe($e));}
}
foreach($channels as $k=>$cfg){echo '<div class="cm-row"><b>'.h($k).'</b><span>'.h(implode(', ',array_intersect_key($enabled,array_filter($cfg)))).'</span></div>';}
echo '<div class="cm-row"><b>Оплата</b><span>'.h(implode(', ',cm_methods())).'</span></div><div class="cm-row"><b>Доставка</b><span>'.h(implode(', ',array_column(cm_delivery(),'label'))).'</span></div>';
foreach(q_all('SELECT * FROM cm_sync ORDER BY name') as $run)echo '<div class="cm-row"><b>'.h($run['name']).'</b><span>'.cm_time($run['updated']).'</span><span>'.h($run['error']?:'Синхронизация прошла').'</span></div>';
?>
</section>
<section class="cm-sheet"><h2>Очередь операций</h2>
<?php
$counts=array_column(q_all('SELECT state,count(*) n FROM cm_job GROUP BY state'),'n','state');
echo '<div class="cm-actions"><a href="?">Все</a>';
foreach($counts as $k=>$n)echo '<a href="?state='.h($k).'">'.CM_JOB[$k].' · '.$n.'</a>';
echo '</div>';
$state=$_GET['state']??'';
$offset=max(0,(int)($_GET['page']??1)-1)*40;
$jobs=q_all('SELECT id,state,kind,created,attempts,error,next FROM cm_job '.(isset(CM_JOB[$state])?'WHERE state=? ':'')."ORDER BY (state='review') DESC,id DESC LIMIT 41 OFFSET $offset",isset(CM_JOB[$state])?[$state]:[]);
if(!$jobs)cm_empty('Операций нет. Здесь видно, какие действия подтвердили площадки, а какие требуют проверки.');
foreach(array_slice($jobs,0,40) as $j){
    echo '<div class="cm-row"><div><b>№'.$j['id'].' · '.CM_KIND[$j['kind']].'</b><small>'.cm_time($j['created']).' · попыток '.$j['attempts'].'</small></div><strong>'.CM_JOB[$j['state']].'</strong>';
    if($j['error'])echo '<div>'.h($j['error']).'</div>';
    if($j['state']==='review')echo '<details><summary>Повторить</summary>'.cm_form('retry',['id'=>$j['id']],'cm-stack').cm_check('checked','Убедился, что операция не выполнена',false,true).cm_end('Повторить операцию',false).'</details>';
    echo '</div>';
}
if(count($jobs)>40)echo '<a href="?'.h(http_build_query(['page'=>$offset/40+2]+$_GET)).'">Следующие операции</a>';
?></section>
