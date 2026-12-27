<?php
if(!defined('AVTOM'))exit;
function cm_stock_guard_detail(array $m,bool $preview=false):void {
    $root=$m['root'];$id=$root['product'];$channels=cm_wh_channels();
    $minutes=$m['minutes'];
    ?>
    <section class="cm-sheet">
    <div class="cm-row"><h2><?= h($root['sku']) ?></h2><a href="<?= h(cm_wh_url('stock',['sku'=>$root['sku']])) ?>">Карточка остатка</a></div>
    <p><?= h($root['name']) ?></p>
    <div class="cm-row"><strong>Доступно <?= $m['free'] ?> шт.</strong><span>Остаток <?= $root['qty'] ?> · запас <?= $root['buffer'] ?></span></div>
    <?php if($m['exposure']>$m['free']): ?>
    <p class="cm-warning">Если все включённые площадки одновременно продадут заявленное количество, потребуется <?= $m['exposure'] ?> шт. Этой детали может не хватить на <?= $m['exposure']-$m['free'] ?> шт.</p>
    <?php endif ?>
    <p>Для всех включённых привязок потребуется <?= $m['exposure'] ?> шт. По последним успешным отправкам учтено <?= $m['committed'] ?> шт.<?= $m['unknown']?' Без отметки отправки · '.$m['unknown'].'.':'' ?></p>
    <small>Расчёт предполагает одновременную продажу каждого предложения. Остатки на площадках могли измениться. Заказы сайта и отключённые привязки в сумму не входят.</small>
    <h3>Какие товары используют деталь</h3>
    <?php foreach($m['items'] as $r): ?>
    <div class="cm-row"><a href="<?= h(cm_wh_url('stock',['sku'=>$r['sku']])) ?>"><?= h($r['sku']) ?></a>
    <span><?= $r['product']===$id?'Поштучно':'На комплект · '.$r['units'].' шт.' ?></span>
    <b>В продаже <?= max(0,$r['qty']-$r['buffer']) ?> шт.</b></div>
    <?php endforeach ?>
    <h3>Заказы и отправка</h3>
    <?php if($m['review']): ?><a href="<?= cm_page('jobs') ?>?job=<?= $m['review'] ?>">Проверить задание №<?= $m['review'] ?></a><?php endif ?>
    <?php if(!$m['links'])cm_empty('Товар и его комплекты пока не связаны с площадками.'); ?>
    <?php foreach($m['links'] as $l):
        $key=$l['channel'];$stream=$m['streams'][$key]??null;
        $sent=$l['sent']?($l['sent_qty'].' шт. · '.cm_time($l['sent_at']).($l['revision']===$l['sent_revision']?'':' · старая версия')):'нет отметки';
        ?>
        <div class="cm-row"><div><strong><?= h(($channels[$key]??$key).' · '.$l['sku']) ?></strong>
        <small>Передача <?= $l['active']?'включена':'отключена' ?> · рассчитано <?= $l['available'] ?> шт.</small>
        <small>Отправлено · <?= h($sent) ?></small>
        <?php if($stream&&$stream['checked']): ?><small>Заказы проверены по <?= cm_time($stream['checked']) ?></small><?php endif ?>
        <?php if(isset($m['reasons'][$key])): ?><b><?= h($m['reasons'][$key]) ?></b><?php endif ?></div>
        <div class="cm-actions">
        <?php if(!$l['verified']&&$l['active']): ?><a href="<?= h(cm_stock_guard_url(['channel'=>$key])) ?>">Сверить кабинет</a><?php endif ?>
        <a href="<?= h(cm_wh_url('inventory',['channel'=>$key,'sku'=>$l['sku']])) ?>">Сверить остаток</a></div></div>
    <?php endforeach ?>
    </section>
    <section class="cm-sheet"><h2><?= $preview?'Проверка изменения':'Защита от устаревших данных' ?></h2>
    <p><?= $preview?'Будет':'Сейчас' ?> · <strong><?= h(CM_STOCK_GUARD_MIN[$minutes]) ?></strong></p>
    <?php if($minutes&&$m['reasons']): ?>
    <p class="cm-warning">При такой настройке передача количества больше нуля остановится. Проверьте заказы и подключение перед повтором в очереди.</p>
    <?php elseif($minutes): ?><p>По этой детали нет препятствий для передачи. Дополнительно проверяются остальные детали комплекта.</p>
    <?php endif ?>
    <p>Защита действует на саму деталь и все комплекты с ней. Если импорт выключен, данные старше выбранного срока, произошла ошибка или остался неразобранный заказ, положительное количество попадёт на проверку. Ноль можно передать на подтверждённый склад.</p>
    <small>Защита не снимает товары с продажи, не меняет количество на сайте и не распределяет остатки между площадками. Уже отправленные остатки сохраняются.</small>
    <?php if(!$preview): ?>
    <?= cm_form('stock_guard_preview',['type'=>'policy','product'=>$id],'cm-actions').
        cm_select('minutes','Допустимая давность заказов',CM_STOCK_GUARD_MIN,$minutes?:60).cm_end('Проверить изменение') ?>
    <?php endif ?>
    </section>
    <?php
}
function cm_stock_guard_page(array $v,array $result):void {
    cm_require(is_owner(),'Управлять защитой остатков может только владелец.');
    $channels=cm_wh_channels();
    $plan=$result['guard_preview']??[];
    $channel=cm_text($v['channel']??'',40,true);
    $sku=cm_text($v['sku']??'',120,true);
    echo '<div class="cm-top"><a href="'.cm_page('inventory').'">Сверить остатки</a><a href="'.cm_stock_guard_url().'">Все риски</a><a href="'.cm_page('jobs').'">Очередь</a></div>';
    if($plan){
        $account=$plan['type']==='account';
        if($account){
            echo '<section class="cm-sheet"><h2>Привязки магазина</h2><strong>'.h($channels[$plan['channel']]).'</strong>';
            foreach($plan['items'] as $l){
                echo '<div class="cm-row"><div><b>'.h($l['sku']).'</b><small>Код на площадке · '.h($l['remote']).
                    ($l['warehouse']!==''?' · склад или кампания '.h($l['warehouse']):'').'</small></div><span>Сейчас доступно '.$l['site'].' шт.</span></div>';
                if($l['jobs'])cm_empty('Задания, которые будут пропущены · '.implode(', ',array_column($l['jobs'],'id')));
            }
            echo '<p class="cm-warning">Вручную сверьте кабинет, склад и все коды в кабинете площадки. После подтверждения новые движения смогут изменить остатки в этом магазине. Прежние задания будут пропущены. Сверка количества выполняется отдельно.</p></section>';
        }else cm_stock_guard_detail($plan['model'],true);
        echo '<section class="cm-sheet">'.cm_form('stock_guard_apply',['token'=>$result['token']],'cm-stack').
            cm_check('confirm',$account?'Проверил кабинет, склад и соответствие каждого кода':'Проверил состав, влияние на комплекты и выбранный срок',false,true).
            cm_end($account?'Подтвердить привязки':'Сохранить настройку').'<a href="'.h(cm_stock_guard_url($account?['channel'=>$plan['channel']]:['sku'=>$plan['model']['root']['sku']])).'">Отменить</a></section>';
        return;
    }
    ?>
    <section class="cm-sheet">
    <h2>Риски при передаче остатков</h2>
    <p>После обновления или смены ключа проверьте действующие привязки. Выберите магазин для сверки кабинета или найдите физическую деталь, чтобы оценить риск перепродажи.</p>
    <details><summary>Что проверить перед включением</summary>
    <p>Проверьте ключ и склад каждого магазина, сверьте заказы и откройте очередь ошибок. На новой привязке с включённой передачей количество может уйти на площадку сразу после сохранения.</p>
    <p>Для прежних привязок выберите магазин, сверьте коды с кабинетом и подтвердите выбранные строки. При смене настроек Маркета дополнительно проверьте склад или группу. Подтверждение разрешает будущие обновления. Чтобы передать остаток сейчас, выполните сверку количества.</p>
    </details>
    <form method="get" class="cm-grid">
    <?= cm_hidden('guard',1).cm_select('channel','Раздел',[''=>'Риски по товарам']+$channels,$channel).
        cm_field('sku','Точный артикул или часть названия',$sku,'search',false).cm_button('Показать') ?>
    </form>
    </section>
    <?php
    $params=[];cm_wh_register();
    $where='';
    if($sku!==''){
        $where=' AND (wh_upper(p.sku)=wh_upper(?) OR instr(wh_upper(p.name),wh_upper(?))>0)';
        $params=[$sku,$sku];
    }
    if($channel!==''){
        cm_require(isset($channels[$channel]),'Выберите существующий магазин.');
        $ctx=cm_stock_guard_context($channel);
        if(!$ctx||!$ctx['enabled']){
            echo '<section class="cm-sheet"><p>Передача отключена или склад не указан. Сначала сверьте склад, товары и очередь. После включения проверьте прежние привязки здесь.</p>'.
                '<a href="'.h(cm_wh_url('connections',['section'=>'channels','key'=>$channel])).'">Настройки магазина</a></section>';return;
        }
        $sql='SELECT l.*,p.sku FROM cm_link l JOIN products p ON p.id=l.product JOIN cm_stock s ON s.product=l.product
            WHERE l.market=? AND l.shop=? AND l.enabled=1'.$where;
        $page=cm_wh_page($sql,array_merge(explode('.',$channel),$params),'p.sku,l.id',['size'=>25]+$v);
        echo '<section class="cm-sheet"><div class="cm-row"><h2>'.h($channels[$channel]).'</h2>'.
            '<a href="'.h(cm_wh_url('inventory',compact('channel'))).'">Проверить количество</a></div>';
        echo '<p>Показываем включённые привязки с учётом остатков. Каждый код нужно сверить в кабинете площадки. На этой странице нет отправки или загрузки данных.</p>';
        $count=0;
        echo cm_form('stock_guard_preview',['type'=>'account','channel'=>$channel],'cm-stack');
        foreach($page['rows'] as $l){
            $scope=cm_stock_guard_scope($l,$ctx);
            echo '<div class="cm-row"><div><strong>'.h($l['sku']).'</strong><small>Код на площадке · '.h($l['remote']).
                ($l['warehouse']!==''?' · склад или кампания '.h($l['warehouse']):'').'</small></div>';
            if(!$scope)echo '<a href="'.h(cm_wh_url('stock',['sku'=>$l['sku']])).'">Проверить склад</a>';
            elseif(cm_stock_guard_token($l,$ctx)!=='')echo '<b>Подтверждено</b>';
            else{
                $count++;
                echo '<label class="cm-check"><input type="checkbox" name="ids['.$l['id'].']" value="'.$l['binding_rev'].'">Сверить '.h($l['sku']).'</label>';
            }
            echo '</div>';
        }
        if($count)echo cm_button('Проверить выбранные');
        echo '</form>';
    }else{
        if($sku!==''&&($id=q_val('SELECT p.id FROM products p JOIN cm_stock s ON s.product=p.id WHERE wh_upper(p.sku)=wh_upper(?)',[$sku]))){
            $parts=cm_package_parts($id);
            if(!$parts){cm_stock_guard_detail(cm_stock_guard_model($id));return;}
            echo '<section class="cm-sheet"><h2>Детали комплекта '.h($sku).'</h2>';
            foreach($parts as $r)echo '<a href="'.h(cm_stock_guard_url(['sku'=>$r['sku']])).'">'.h($r['sku']).' × '.$r['units'].' шт.</a>';
            echo '</section>';return;
        }
        $sql='SELECT s.product,p.sku FROM cm_stock s JOIN products p ON p.id=s.product WHERE
            NOT EXISTS(SELECT 1 FROM cm_package_parts a WHERE a.product=s.product)
            AND (EXISTS(SELECT 1 FROM cm_package_parts a WHERE a.component=s.product)
            OR EXISTS(SELECT 1 FROM cm_link l WHERE l.product=s.product AND l.enabled=1)
            OR EXISTS(SELECT 1 FROM cm_stock_guard g WHERE g.product=s.product AND g.minutes>0))'.$where;
        $page=cm_wh_page($sql,$params,'p.sku,s.product',['size'=>25]+$v);
        echo '<section class="cm-sheet"><h2>Общие детали и товары площадок</h2>';
        cm_empty('Сравниваем свободный остаток с суммой количеств, рассчитанных для всех включённых привязок. Для товаров без защиты проверяем давность заказов за последний час.');
        foreach($page['rows'] as $row){
            $m=cm_stock_guard_model($row['product']);
            echo '<div class="cm-row"><div><a href="'.h(cm_stock_guard_url(['sku'=>$row['sku']])).'">'.h($row['sku']).
                '</a><small>Доступно '.$m['free'].' · все привязки '.$m['exposure'].' · комплектов '.(count($m['items'])-1).'</small></div>';
            $alert=[];
            if($m['root']['qty']<0)$alert[]='Дефицит '.abs($m['root']['qty']).' шт.';
            if($m['exposure']>$m['free'])$alert[]='Возможна перепродажа';
            if($m['reasons'])$alert[]='Сверьте заказы';
            if(array_filter($m['links'],fn($l)=>$l['active']&&!$l['verified']))$alert[]='Сверьте кабинет';
            echo '<div>'.h(implode(' · ',$alert)).'<small>'.h(CM_STOCK_GUARD_MIN[$m['minutes']]).'</small></div></div>';
        }
    }
    cm_wh_pager('inventory',['guard'=>1]+compact('sku','channel'),$page);
    echo '</section>';
}
