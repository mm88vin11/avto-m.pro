<?php
if (!defined('AVTOM')) exit;

$network=cm_cfg('network')===true;
?>
<section class="cm-sheet">
<div class="cm-top"><h2><?= $network?'Обмен разрешён':'Обмен приостановлен' ?></h2><a href="/admin/commerce/connections">Настроить подключения</a></div>
<?php
if(!$network)cm_empty('Фоновая обработка приостановлена. Проверьте задания перед включением внешних запросов.');
$sync=q_all('SELECT name,updated,error FROM cm_sync ORDER BY name');
if($sync){
    echo '<details><summary>Последний обмен с магазинами</summary>';
    foreach($sync as $run){
        [$code,$shop,$kind]=array_pad(explode('.',$run['name']),3,'');
        $title=(CM_MARKETS[$code]??'Магазин').' · №'.$shop.' · '.(cm_conn_features($code)[$kind]??'Обмен');
        if(str_ends_with($run['name'],'.history'))$title.=' · История';
        echo '<div class="cm-row"><b>'.h($title).'</b><span>'.cm_time($run['updated']).'</span><span>'.h($run['error']?:'Успешно').'</span></div>';
    }
    echo '</details>';
}
?>
<div class="cm-actions"><a href="/admin/commerce/connections?section=check">Локальная диагностика</a></div>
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
    if($j['state']==='review'&&in_array($j['kind'],['phone_code','phone_notice'],true)){
        echo '<small>'.($j['kind']==='phone_code'?'Покупатель может запросить новый код на странице входа.':'Проверьте доставку в кабинете оператора. Повторное SMS отключено.').'</small>';
    }elseif($j['state']==='review')echo '<details><summary>Повторить</summary>'.cm_form('retry',['id'=>$j['id']],'cm-stack').cm_check('checked','Убедился, что операция не выполнена',false,true).cm_end('Повторить операцию',false).'</details>';
    echo '</div>';
}
if(count($jobs)>40)echo '<a href="?'.h(http_build_query(['page'=>$offset/40+2]+$_GET)).'">Следующие операции</a>';
?></section>
