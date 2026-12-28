<?php
if(!defined('AVTOM'))exit;

$channel=cm_fin_channel($_GET);$ch=cm_channels_list();$local=$channel==='site.0';
$base=cm_page('cost');
$plan=json_decode(q_val('SELECT params FROM cm_rate_plan WHERE channel=?',[$channel])?:'[]',true);
$costUrl=fn($a)=>h($base.'?'.http_build_query($a+['channel'=>$channel]));
if($pid&&isset($_GET['plan'])){require __DIR__.'/admin_planner.php';return;}
$fields=static function(array $fees){
    echo '<div class="biz-fields">';
    foreach(CM_RATE_FIELDS as $k=>$label)echo cm_field($k,$label.', %',$fees[$k]??0,'money');
    echo '</div><div class="biz-fields">';
    foreach(CM_FIXED_FIELDS+['reverse'=>'За один возврат'] as $k=>$label)echo cm_field($k,$label.', ₽',$fees[$k]??0,'money');
    echo '</div><div class="biz-fields">';
    foreach(['return_rate'=>'Доля возвратов','target'=>'Целевая маржа','markup'=>'Мин. наценка'] as $k=>$label)echo cm_field($k,$label.', %',$fees[$k]??0,'money');
    echo cm_select('step','Округление вверх',[1=>'До копейки',100=>'До рубля',500=>'До 5 ₽',1000=>'До 10 ₽',5000=>'До 50 ₽',10000=>'До 100 ₽'],$fees['step']??100).'</div>';
};
$sources=static function(array $fees,array $quotes=[]){
    echo '<fieldset class="biz-checks"><legend>Цены для медианы</legend>';
    foreach(mp_price_markets() as $k=>$title){
        $q=$quotes[$k]??null;$on=in_array($k,$fees['sources']??[],true);
        echo '<label class="cm-check"><input type="checkbox" name="sources[]" value="'.$k.'" data-quote="'.($q&&!$q['stale']?$q['price']:0).'"'.($on?' checked':'').'><span>'.$title.($q?' · '.cm_rub($q['price']):'');
        if($quotes)echo '<small>'.($q?h($q['stale']?'Цена устарела':$q['basis']).($q['at']?' · '.date('d.m',$q['at']):''):'Нет цены').'</small>';
        echo '</span></label>';
    }
    echo '</fieldset>';
};
if(isset($result['rates'])){require __DIR__.'/admin_tariff_review.php';return;}
$apiRates=preg_match('/^(wb|ozon|ym)\./D',$channel);
if(isset($result['batch'])){
    $b=$result['batch'];
    echo '<section class="cm-sheet"><div class="cm-row"><h2>Изменения на сайте · '.count($b['actions']).'</h2><a href="'.$costUrl([]).'">К списку цен</a></div>';
    cm_empty('Изменится только цена на витрине и в корзине. Оформленные заказы и цены на площадках останутся прежними.');
    foreach($b['actions'] as $line)echo '<div class="cm-row"><div><b>'.h($line['sku']).'</b><small>Закупка '.cm_rub($line['cost']).' · минимум '.cm_rub($line['floor']).' · медиана '.cm_rub($line['median']).'</small></div><span>'.cm_rub($line['current']?:null).' → <b>'.cm_rub($line['new']).'</b></span></div>';
    if($b['skip']){
        echo '<details><summary>Без изменения · '.count($b['skip']).'</summary>';
        foreach($b['skip'] as $row)echo '<div class="cm-row"><a href="'.$costUrl(['sku'=>$row['sku']]).'">'.h($row['sku']).'</a><span>'.h($row['why']).'</span></div>';
        echo '</details>';
    }
    if($b['actions'])echo cm_form('fin_apply',['digest'=>$b['digest']],'cm-row').cm_check('confirm','Проверил новые цены',false,true).cm_end('Изменить цены на сайте · '.count($b['actions']));
    echo '</section>';return;
}
if(!$pid){
    $rows=cm_fin_filtered($_GET);$page=max(1,(int)($_GET['page']??1));$size=35;
    $counts=array_count_values(array_column($rows,'status'));
    $sums=0;$units=0;
    foreach($rows as $r)if($r['stock']&&$r['cost']&&!$r['stale']&&$local){
        $n=max(0,$r['stock']['qty']-$r['stock']['buffer']);$units+=$n;$sums+=$n*$r['cost'];
    }
    $filters=array_intersect_key($_GET,array_flip(['q','category','brand','channel','status','all','rate_state']));
    echo '<form method="get" class="biz-fields biz-filters">'.cm_select('channel','Канал продаж',$ch,$channel).cm_field('q','Артикул или название',$_GET['q']??'','text',false);
    foreach(['category'=>['categories','Категория','Все категории'],'brand'=>['brands','Бренд','Все бренды']] as $key=>[$table,$label,$empty]){
        echo cm_select($key,$label,[0=>$empty]+array_column(q_all("SELECT id,name FROM $table ORDER BY name"),'name','id'),$_GET[$key]??0);
    }
    if($apiRates)echo cm_select('rate_state','Тарифы площадки',CM_RATE_FILTER,$_GET['rate_state']??'all');
    echo cm_select('status','Результат',[''=>'Все товары']+CM_FIN_STATUSES,$_GET['status']??'').'<div class="cm-actions cm-wide">'.cm_check('all','Включая скрытые',isset($_GET['all'])).cm_button('Применить фильтры').'<a href="'.$base.'">Сбросить</a></div></form>';
    echo '<section class="cm-sheet"><div class="cm-row"><h2>Цены · '.count($rows).'</h2><a href="'.$costUrl(['fin_export'=>1]+$filters).'">Скачать CSV</a></div>';
    if($rows){
        if($units)cm_empty('Свободный остаток с известной закупкой — '.$units.' шт. на '.cm_rub($sums).'.');
        echo '<div class="cm-actions">';
        foreach(CM_FIN_STATUSES as $key=>$name)if(!empty($counts[$key]))echo '<a class="cm-button" href="'.$costUrl(['status'=>$key]+$filters).'">'.$name.' · '.$counts[$key].'</a>';
        echo '</div>';
    }
    echo '<details><summary>Общие условия для новых расчётов</summary>';
    cm_empty('Подставляются при открытии нового расчёта в этом магазине. Для выбранных позиций со свежей закупкой поставщика их можно применить сразу.');
    echo cm_form('fin_plan',['channel'=>$channel],'cm-stack');$fields($plan);$sources($plan);echo cm_end('Сохранить условия',false).'</details>';
    if(!$rows){cm_empty('Нет подходящих товаров. Проверьте фильтры.');echo '</section>';return;}
    $onPage=array_slice($rows,($page-1)*$size,$size,true);
    $autoRules=$apiRates?cm_rate_names(array_keys($onPage),$channel):[];
    echo cm_form('fin_preview',['channel'=>$channel,'plan'=>hash('sha256',cm_json($plan))],'cm-stack biz-price-list');
    echo '<div class="cm-actions"><label class="cm-check"><input type="checkbox" data-price-all>Вся страница</label>';
    if($plan)echo cm_button('Задать условия выбранным',false,'name="task" value="fin_group"');
    if($apiRates)echo cm_check('entire','Все по фильтру · '.count($rows)).cm_select('rate_mode','Тарифы выбранных',CM_RATE_MODE,'once')
        .cm_button('Проверить выбор',true,'name="task" value="rates_review" data-rate-review');
    if($local)echo cm_button('Проверить новые цены',true,'data-preview').cm_check('entire','Все по фильтру · '.count($rows));
    echo '</div><table><thead><tr><th>Товар</th><th>Закупка</th><th>Цена</th><th>Медиана</th><th>Маржа</th><th>Рекомендация</th></tr></thead><tbody>';
    foreach($onPage as $id=>$r){
        $m=$r['calc'];$st=$r['status'];
        $basis=cm_tariff_basis($r['fees']);
        $unverified=$basis&&$m&&$basis!==$m['recommended'];
        echo '<tr><td data-title="Товар"><div class="cm-actions"><label class="cm-check"><input data-price-row type="checkbox" name="ids['.$id.']" value="1" aria-label="'.h($r['sku']).'"></label><div><a href="'.$costUrl(['sku'=>$r['sku']]).'">'.h($r['sku']).'</a><small>'.h($r['title']).'</small>';
        if(isset($autoRules[$id])){
            $rule=$autoRules[$id];
            $hint=$rule['paused']?'Проверить подключение':($rule['once_only']?'Разовый запрос':'Ежедневная проверка');
            echo '<small>'.h($hint.($rule['note']?' · '.$rule['note']:($rule['updated']?' · '.cm_time($rule['updated']):' · В очереди'))).'</small>';
        }
        echo '</div></div></td>';
        foreach(['Закупка'=>'cost','Цена'=>'current','Медиана'=>'median'] as $title=>$k)echo '<td data-title="'.$title.'">'.cm_rub($r[$k]?:null).'</td>';
        echo '<td data-title="Маржа" class="'.(in_array($st,['below','loss'])?'cm-negative':'').'"><span>'.($m&&$r['current']?str_replace('.',',',$m['margin']).'%':'—').'<small>'.CM_FIN_STATUSES[$st].'</small></span></td><td data-title="Рекомендация"><a href="'.$costUrl(['sku'=>$r['sku']]).'">'.($unverified?'Сверить тариф':($m?cm_rub($m['recommended']):'Рассчитать')).'</a></td></tr>';
    }
    echo '</tbody></table></form><div class="cm-actions">';
    foreach([-1=>'Назад',1=>'Далее'] as $i=>$text)if($page+$i>0&&($page+$i-1)*$size<count($rows))echo '<a href="'.$costUrl(['page'=>$page+$i]+$filters).'">'.$text.'</a>';
    echo '</div></section>';return;
}
$r=cm_fin_one($pid,$channel);$parts=cm_cost($pid);
$revision=cm_fin_revision($r,$channel);
$fees=$r['fees']?:($plan?:['sources'=>array_keys(array_filter($r['quotes'],fn($q)=>$q['used']))]);
$load=q_one('SELECT * FROM cm_rateload WHERE product=? AND channel=?',[$pid,$channel]);
if($apiRates&&!$why){
    $src=cm_rate_scopes($channel,[$pid])[$pid];
    if(str_starts_with($channel,'ozon.')&&empty($fees['offer'])&&!empty($src['remote']))$fees['offer']=$src['remote'];
    if(!str_starts_with($channel,'ozon.')&&empty($fees['category'])&&$src['mapped'])$fees['category']=$src['mapped'];
    if(str_starts_with($channel,'ym.')){
        $listing=cm_listing_profile($pid,$channel);
        try{
            if($listing&&cm_listing_map($pid,$channel)['mapStamp']===$listing['map_stamp']&&($listing['data']['source']??null)===cm_listing_source($pid)){
                foreach(['length','height','width','weight'] as $k){
                    if(!empty($fees[$k])||empty($listing['data'][$k]))continue;
                    $size=cm_int($listing['data'][$k],1);
                    $fees[$k]=$k==='weight'?$size:$size/10;
                }
            }
        }catch(DomainException){}
    }
}
if($why&&($_POST['calc_rev']??null)===$revision&&in_array($_POST['task']??'',['estimate','tariff'],true))$fees=$_POST+['sources'=>[]]+$fees;
echo '<div class="cm-row"><a href="'.$costUrl([]).'">← Все цены</a><form method="get" class="cm-actions">'.cm_hidden('sku',$sku).cm_select('channel','Канал продаж',$ch,$channel).cm_button('Открыть расчёт',false).'</form></div>';
echo '<section class="cm-sheet"><details'.(!empty($_GET['find'])?' open':'').'><summary>Состав и закупка'.($parts['rows']?' · '.cm_rub($parts['cost']).' · доступно '.$parts['capacity'].' компл.':' у поставщиков').'</summary>';
foreach($parts['rows'] as $part)echo '<div class="cm-row"><div>'.h($part['sku'].' · '.$part['name']).'</div><span>'.$part['units'].' шт. × '.cm_rub($part['cost']).'</span><strong>'.cm_rub($part['units']*$part['cost']).'</strong>'.cm_form('part',['id'=>$pid,'offer'=>$part['id'],'units'=>0],'').cm_end('Убрать',false).'</div>';
$find=cm_text($_GET['find']??$sku,150,true);
echo '<form method="get" class="cm-actions">'.cm_hidden('sku',$sku).cm_hidden('channel',$channel).cm_field('find','Артикул или бренд поставщика',$find,'text',false).cm_button('Искать',false).'</form>';
$options=[];cm_wh_register();
foreach(q_all('SELECT o.*,s.name FROM cm_offer o JOIN cm_supplier s ON o.supplier=s.id WHERE instr(wh_upper(o.sku),wh_upper(?)) OR instr(wh_upper(o.brand),wh_upper(?)) ORDER BY o.sku LIMIT 100',[$find,$find]) as $o)$options[$o['id']]=$o['sku'].' · '.$o['brand'].' · '.$o['name'].' · '.cm_rub($o['cost']);
if($options)echo cm_form('part',['id'=>$pid]).cm_select('offer','Позиция поставщика',$options).cm_field('units','Штук в комплекте',1,'number',true,'min="1"').cm_end('Задать количество',false);
else echo '<a href="/admin/commerce/suppliers">Добавить предложение поставщика</a>';
echo '</details></section>';
if($parts['stale'])echo '<p class="cm-warning">Закупочные цены устарели. Обновите прайс перед переоценкой.</p>';
if(!empty($load['note']))echo '<p class="cm-warning">'.h($load['note']).'</p>';
if($r['status']==='stale'&&$r['reason'])echo '<p class="cm-warning">'.h($r['reason']).'</p>';
$initial=null;
if(!$initial&&$r['fees'])try{$initial=cm_fin_simulate($r,$r['fees']);}catch(DomainException $e){cm_empty($e->getMessage());}
if($initial&&(cm_tariff_basis($r['fees'])||$r['status']==='stale'))$initial['discount']=null;
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Экономика одной продажи</h2><a class="cm-button" href="<?= $costUrl(['sku'=>$sku,'plan'=>1]) ?>">Сравнить магазины и скидки</a><strong>Цена сейчас · <?= cm_rub($r['current']?:null) ?></strong></div>
<?= cm_form('estimate',['id'=>$pid,'channel'=>$channel,'calc_rev'=>$revision],'cm-stack biz-calc') ?>
<div class="biz-report">
<?php foreach(['recommended'=>cm_tariff_basis($r['fees'])||$r['status']==='stale'?'Пробная оценка цены':'Рекомендуемая цена','profit'=>'Прибыль с продажи','margin'=>'Маржа','roi'=>'Прибыль к закупке'] as $k=>$label)
    echo '<div><small>'.$label.'</small><strong data-sum="'.$k.'">'.($initial?(in_array($k,['margin','roi'])?str_replace('.',',',$initial[$k]).'%':cm_rub($initial[$k])):'—').'</strong></div>'; ?>
</div>
<p data-calc-help <?= $r['status']==='stale'?'data-expired':'' ?> class="cm-quiet">Проверьте условия и сохраните расчёт.</p>
<div class="biz-fields">
<?php if($parts['rows'])echo cm_field('cost','Закупка комплекта, ₽',cm_decimal($parts['cost']),'money',true,'readonly');
else echo cm_field('cost','Закупка, ₽',$fees['cost']??'','money'); ?>
<?= cm_field('price','Пробная цена, ₽',$fees['price']??($r['current']?cm_decimal($r['current']):''),'money',false,'data-current="'.$r['current'].'"') ?>
</div>
<?php $fields($fees);$sources($fees,$r['quotes']); ?>
<?php require __DIR__.'/admin_tariffs.php'; ?>
<div class="biz-output" aria-live="polite">
<?php foreach(['price'=>'Цена для расчёта','expenses'=>'Расходы сверх закупки','reserve'=>'Из них резерв на возвраты','breakEven'=>'Цена без убытка','minPrice'=>'Минимум по целевой марже','discount'=>'Запас для скидки до цели','markupPrice'=>'Цена с наценкой','median'=>'Медиана выбранных площадок'] as $k=>$label)
    echo '<div class="cm-row"><span>'.$label.'</span><b data-sum="'.$k.'">'.cm_rub($initial[$k]??null).'</b></div>'; ?>
</div>
<details><summary>Как получилась рекомендация</summary><p>Берём наибольшую из трёх цен — с минимальной наценкой, с целевой маржой и по медиане. Округляем вверх. В резерв закладываем расходы на возвраты в расчёте на одну оставшуюся продажу. Цены API старше двух суток пропускаем.</p></details>
<div class="cm-row"><small>Сохранятся условия расчёта. Цены не изменятся.</small><?= cm_button('Сохранить расчёт') ?></div></form>
</section>
<?php if($local&&$r['fees']):
$watch=q_one('SELECT * FROM cm_price_watch WHERE product=?',[$pid]); ?>
<section class="cm-sheet">
<div class="cm-row"><div><h2>Цена на сайте</h2><small>По сохранённым условиям · <?= cm_rub($r['calc']['recommended']??null) ?></small></div>
<?= cm_form('fin_preview',['ids['.$pid.']'=>1],'').cm_end('Проверить изменение цены',false) ?></div>
<details><summary>Автопересчёт · <?= !empty($watch['running'])?'включён':'выключен' ?></summary>
<p class="cm-quiet">Проверка по очереди с интервалом от часа. Цена меняется максимум раз в сутки. Если превышен предел, решение остаётся за вами.</p>
<?php if(!empty($watch['checked']))cm_empty(cm_time($watch['checked']).' · '.$watch['note']); ?>
<?= cm_form('fin_watch',['id'=>$pid]).cm_field('limit','Предел изменения, %',cm_decimal($watch['max_move']??500),'money').cm_check('running','Разрешить менять цену сайта',!empty($watch['running'])).cm_end('Сохранить правило',false) ?></details>
<?php $logs=q_all('SELECT * FROM cm_price_log WHERE product=? AND channel=? ORDER BY id DESC LIMIT 25',[$pid,$channel]);$first=true;
foreach($logs as $e){
    $price=$e['before_price']!==null||$e['after_price']!==null;
    echo '<div class="cm-row"><div>'.h($e['kind']).'<small>'.cm_time($e['created']).' · '.h($e['actor']).'</small></div>';
    if($price){
        echo '<span>'.($e['before_price']===null?'По каталогу':cm_rub($e['before_price'])).' → '.($e['after_price']===null?'По каталогу':cm_rub($e['after_price'])).'</span>';
        if($first&&$e['kind']!=='Отмена')echo cm_form('fin_undo',['id'=>$pid,'log'=>$e['id']],'').cm_end('Вернуть цену и выключить правило',false);
        $first=false;
    }
    echo '</div>';
}
echo '</section>';endif;
