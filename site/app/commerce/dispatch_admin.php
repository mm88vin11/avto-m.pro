<?php
if(!defined('AVTOM'))exit;

function cm_dispatch_review(array $o,array $route):void {
    $id=$o['id'];
    echo '<h3>Сверка отправления</h3><p>'.h(cm_dispatch_origin($o,$route)).' · '.h($o['remote']).'</p>';
    if(!is_owner()){cm_empty('Попросите владельца подтвердить магазин и склад в заказе.');return;}
    if(!$route['configured']||($route['row']&&$route['source']!==$route['row']['source'])){
        echo '<p class="cm-warning">Восстановите исходные привязки всех товаров, магазин и склад в разделах <a href="/admin/commerce/stock">Остатки</a> и <a href="/admin/commerce/connections">Подключения</a>.</p>';
        if($route['row'])foreach(json_decode($route['row']['source'],true) as $row)
            cm_empty('Товар №'.$row['product'].' · код на площадке '.$row['remote'].($row['warehouse']!==''?' · склад '.$row['warehouse']:''));
        return;
    }
    echo '<p>До печати проверьте в кабинете отправление, товарные коды и склад. В заказе может не быть данных склада или могли измениться настройки.</p>';
    foreach(q_all('SELECT DISTINCT a.sku,l.remote,l.warehouse FROM cm_line a JOIN cm_link l
       ON l.market=? AND l.shop=? AND l.product=a.product WHERE a.sale=? ORDER BY a.sku',[$o['market'],$o['shop'],$id]) as $line)
        cm_empty($line['sku'].' · код на площадке '.$line['remote'].($line['warehouse']!==''?' · '.($o['market']==='ym'?'кампания ':'склад ').$line['warehouse']:''));
    echo cm_form('dispatch_route',['id'=>$id,'stamp'=>$route['stamp']],'cm-stack').
        cm_field('reason','По какому документу или экрану сверили','','text',true,'minlength="8" maxlength="400"').
        cm_check('confirm','Проверил кабинет, склад и состав отправления',false,true).cm_end('Подтвердить привязки заказа',false);
}
function cm_dispatch_handoff_form(array $o,array $s,string $scan=''):void {
    $id=$o['id'];$stamp=$s['stamp'];
    if($s['active']){
        echo '<p><strong>Передача проверена</strong> · '.h($s['last']['actor']).' · '.cm_time($s['last']['updated']).'</p>';
        cm_empty('Не передавайте посылку повторно. Проверьте статус получения или доставки в заказе.');
        if(is_owner()&&!in_array($o['state'],['shipped','done','cancelled'],true))
            echo '<details><summary>Исправить отметку</summary>'.cm_form('dispatch_undo',compact('id','stamp'),'cm-stack').
                cm_field('reason','Причина и где сейчас товар','','text',true,'minlength="8" maxlength="400"').
                cm_check('confirm','Товар у нас, ошибочную отметку можно снять',false,true).cm_end('Снять отметку',false).'</details>';
        return;
    }
    if(in_array($o['state'],['shipped','done','cancelled'],true))return;
    if($s['issues']){
        echo '<ul>';
        foreach($s['issues'] as $issue)echo '<li>'.h($issue).'</li>';
        echo '</ul>';return;
    }
    echo cm_form('dispatch_handoff',compact('id','stamp'),'cm-stack').
        ($scan?cm_hidden('code',$scan):cm_field('code','Код D… с товарной наклейки','','text',true,'autocomplete="off" maxlength="40"')).
        ($s['pickup']?'':cm_field('reference',$o['market']==='site'?'Трек-номер с посылки':'Номер отправления с упаковки','','text',true,'autocomplete="off" maxlength="200"')).
        cm_check('confirm','Сверил все места и получателя. Передаю заказ №'.$id,false,true).cm_end('Отметить передачу');
    cm_empty('Сохранится отметка магазина. Статус заказа нужно обновить отдельно.');
}
function cm_dispatch_documents(array $o,string $actor):void {
    $id=$o['id'];$s=cm_dispatch_status($o);
    echo '<section class="cm-sheet" id="prints"><div class="cm-row"><h2>Печать</h2><a href="?dispatch=1">Контроль отгрузки</a></div>';
    if($o['state']!=='cancelled'&&$s['items']){
        $p=cm_dispatch_ticket_state($o,'item');
        $printed=array_column(q_all("SELECT DISTINCT part FROM cm_dispatch_print WHERE sale=? AND document='item' AND stamp=?",[$id,$p['stamp']]),'part','part');
        $part=1;while(isset($printed[$part]))$part++;
        if($part>$p['pages'])$part=1;
        echo '<div class="cm-actions"><a href="?id='.$id.'&amp;print=pick" target="_blank">Лист подбора</a>'.
            '<a href="?id='.$id.'&amp;print=item&amp;part='.$part.'" target="_blank">Товарные наклейки'.($p['pages']>1?' · часть '.$part:'').'</a></div>';
        if($p['pages']>1){
            echo '<form method="get" target="_blank" class="cm-actions">'.cm_hidden('id',$id).cm_hidden('print','item').
                cm_field('part','Часть от 1 до '.$p['pages'],$part,'number',true,'min="1" max="'.$p['pages'].'"').cm_end('Открыть часть',false);
        }
        cm_empty('Подтвердите печать в окне документа в течение 15 минут. Для повторной печати укажите причину.');
        if(!$s['route']&&!$s['pickup']&&isset($s['receipts']['shipping']))cm_empty('Транспортную этикетку может получить владелец в разделе доставки этого заказа.');
        if($s['route']){
            if($s['route']['verified']){
                echo '<p>'.h(cm_dispatch_origin($o,$s['route'])).' · '.h($o['remote']).'</p>';
                cm_dispatch_pdf_controls($o,$actor,'label','Получить транспортную этикетку');
            }else cm_dispatch_review($o,$s['route']);
        }
        echo '<h3>Передача заказа</h3>';
        foreach($s['receipts'] as $doc=>$row)cm_empty((['item'=>'Товарные наклейки','label'=>'Транспортная этикетка','shipping'=>'Этикетка доставки'][$doc]).' · подтверждено '.$row['actual'].' из '.$row['pages']);
        cm_dispatch_handoff_form($o,$s);
    }
    $rows=q_all("SELECT p.kind,p.actor,p.created,d.reason FROM cm_print p LEFT JOIN cm_dispatch_print d ON d.printed=p.id WHERE p.sale=?
        UNION ALL SELECT kind,actor,created,details FROM cm_dispatch_event WHERE sale=? ORDER BY created DESC",[$id,$id]);
    if($rows){
        echo '<details><summary>История печати и передачи · '.count($rows).'</summary>';
        foreach($rows as $r)cm_empty($r['kind'].' · '.$r['actor'].' · '.cm_time($r['created']).($r['reason']===null&&!str_starts_with($r['kind'],'Лист подбора · группа')?' · без проверки версии':($r['reason']?' · '.$r['reason']:'')));
        echo '</details>';
    }
    echo '</section>';
}
function cm_dispatch_board(array $v):void {
    $url=cm_page('orders');
    $scan=strtoupper(cm_text($v['scan']??'',40,true));
    echo '<div class="cm-top"><a href="'.$url.'">Все заказы</a><a href="?batch=0">Группы подбора</a></div>'.
        '<section class="cm-sheet"><h2>Контроль отгрузки</h2>'.
        '<form method="get" class="cm-actions">'.cm_hidden('dispatch',1).
        cm_field('scan','Код D… с наклейки или листа подбора','','text',true,'maxlength="40" autocomplete="off" autocapitalize="characters"'.($scan?'':' autofocus')).
        cm_end('Проверить посылку');
    cm_empty('Сканирование открывает один заказ. Отметка передачи сохраняется в магазине без списания и запроса к площадке.');
    echo '</section>';
    if($scan!==''){
        $sale=preg_match('/^D([1-9][0-9]{0,9})-[0-9]{5}$/D',$scan,$m)?(int)$m[1]:0;
        $o=$sale&&cm_dispatch_code($sale)===$scan?q_one('SELECT * FROM cm_order WHERE id=?',[$sale]):null;
        echo '<section class="cm-sheet">';
        if(!$o)echo '<p class="cm-warning">Не удалось найти заказ по этому коду. Проверьте наклейку.</p>';
        else{
            $s=cm_dispatch_status($o);
            echo '<div class="cm-top"><h2><a href="?id='.$sale.'#prints">Заказ №'.$sale.'</a> · '.h($scan).'</h2><b>'.CM_STATE[$o['state']].'</b></div>'.
                '<p>'.h(cm_dispatch_origin($o,$s['route'])).' · '.cm_rub($o['total']).'</p>';
            foreach($s['items'] as $item)echo '<div class="cm-row"><span>'.h($item['sku'].' · '.$item['title']).'</span><b>'.$item['qty'].' шт.</b></div>';
            cm_dispatch_handoff_form($o,$s,$scan);
        }
        echo '<a href="?dispatch=1">К списку отгрузок</a></section>';return;
    }
    $channels=[''=>'Все источники','site.0'=>'Сайт']+cm_wh_channels();
    $stages=[''=>'К передаче','active'=>'Уже проверены'];
    $channel=cm_text($v['channel']??'',40,true);$location=cm_text($v['location']??'',40,true);
    $date=cm_text($v['day']??'',10,true);$stage=cm_text($v['stage']??'',20,true);
    $page=cm_int($v['page']??1,1,10000000);
    cm_require(isset($channels[$channel],$stages[$stage]),'Проверьте магазин и этап передачи.');
    $where=[$stage==='active'?'h.active=1':"COALESCE(h.active,0)=0 AND o.state IN ('new','packing','packed','ready')"];
    $params=[];
    if($channel!==''){$where[]='o.market=? AND o.shop=?';$params=explode('.',$channel);}
    if($location!==''){$where[]='r.location=?';$params[]=$location;}
    if($date!==''){$where[]='o.created>=? AND o.created<?';$start=cm_fin_date($date);$params[]=$start;$params[]=$start+86400;}
    $orders=q_all('SELECT o.* FROM cm_order o LEFT JOIN cm_dispatch_route r ON r.sale=o.id LEFT JOIN cm_dispatch_handoff h ON h.sale=o.id WHERE '.
        implode(' AND ',$where).' ORDER BY '.($stage?'h.updated DESC,o.id DESC':'o.created,o.id').' LIMIT 26 OFFSET '.(($page-1)*25),$params);
    echo '<section class="cm-sheet"><form method="get" class="cm-grid">'.cm_hidden('dispatch',1).
        cm_select('channel','Источник',$channels,$channel).cm_field('location','ID склада или кампании',$location,'text',false).
        cm_field('day','Дата заказа',$date,'date',false).cm_select('stage','Передача',$stages,$stage).cm_end('Показать заказы',false);
    if(!$orders)cm_empty('Заказов по этим условиям нет. Проверьте дату, источник или склад.');
    else{
        echo '<table><thead><tr><th>Заказ</th><th>Источник</th><th>Сборка</th><th>Передача</th></tr></thead><tbody>';
        foreach(array_slice($orders,0,25) as $o){
            $s=cm_dispatch_status($o);
            echo '<tr><td data-title="Заказ"><a href="?id='.$o['id'].'#prints">№'.$o['id'].'</a><small>'.cm_time($o['created']).'</small></td>'.
                '<td data-title="Источник">'.h(cm_dispatch_origin($o,$s['route'])).($o['market']==='site'?'':'<small>'.h($o['remote']).'</small>').'</td>'.
                '<td data-title="Сборка">'.CM_STATE[$o['state']].'<small>'.array_sum(array_column($s['items'],'qty')).' шт.</small></td><td data-title="Передача">';
            if($s['active'])echo h($s['last']['actor']).'<small>'.cm_time($s['last']['updated']).'</small>';
            elseif($s['issues'])echo h(implode(' · ',$s['issues']));
            else echo '<strong>Можно передавать</strong>';
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<div class="cm-actions">';
    if($page>1)echo '<a href="?'.h(http_build_query(['page'=>$page-1]+$v)).'">Предыдущие заказы</a>';
    if(count($orders)>25)echo '<a href="?'.h(http_build_query(['page'=>$page+1]+$v)).'">Следующие заказы</a>';
    echo '<a href="?dispatch=1">Сбросить фильтры</a></div></section>';
}
