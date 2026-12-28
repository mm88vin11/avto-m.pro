<?php
if(!defined('AVTOM'))exit;

// All commerce dates use Europe/Moscow (bootstrap). Receiving and sending days belong to the supplier.
const CM_VENDOR_WEEK=['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];

function cm_vendor_exceptions($input):array {
    $list=preg_split('/[\s;,]+/u',cm_text($input,2500,true),-1,PREG_SPLIT_NO_EMPTY);
    cm_require(count($list)<=160,'Допустимо до 160 исключений в каждом списке.');
    $dates=[];
    foreach($list as $value){
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        cm_require($d&&$d->format('Y-m-d')===$value,'Проверьте даты. Формат ГГГГ-ММ-ДД, по одной дате в строке.');
        $dates[$value]=true;
    }
    ksort($dates);
    return array_keys($dates);
}
function cm_vendor_calendar_save(array $v,string $actor):array {
    cm_require(is_owner(),'Расписание меняет владелец.');
    $supplier=cm_int($v['supplier']??0,1,2147483647);
    $revision=cm_int($v['revision']??-1,0,2147483647);
    $enabled=(int)cm_conn_tick($v,'enabled');
    $workdays=(int)cm_conn_tick($v,'workdays');
    $days=$v['week']??[];
    cm_require(is_array($days)&&!array_diff_key($days,CM_VENDOR_WEEK),'Проверьте дни отгрузки.');
    $week=0;
    foreach(CM_VENDOR_WEEK as $i=>$name)if(cm_conn_tick($days,(string)$i))$week|=1<<$i;
    cm_require($week>0,'Выберите хотя бы один день отгрузки.');
    $cutoff=cm_text($v['cutoff']??'',5);
    $departure=cm_text($v['departure']??'',5);
    foreach([$cutoff,$departure] as $time)cm_require(preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time),'Укажите время в формате ЧЧ:ММ.');
    cm_require($departure>=$cutoff,'Отгрузка должна быть после окончания приёма заказов или одновременно с ним.');
    $holidays=cm_vendor_exceptions($v['holidays']??'');
    $working=cm_vendor_exceptions($v['working']??'');
    cm_require(!array_intersect($holidays,$working),'Одну и ту же дату указали как рабочую и выходную. Оставьте её в одном списке.');
    $name=q_val('SELECT name FROM cm_supplier WHERE id=?',[$supplier]);
    cm_require($name,'Поставщик не найден.');
    cm_require($revision===(int)q_val('SELECT revision FROM cm_supplier_calendar WHERE supplier=?',[$supplier]),
        'Расписание уже изменилось. Обновите страницу и сверьте условия.');
    q('INSERT INTO cm_supplier_calendar(supplier,enabled,week,cutoff,departure,holidays,working,workdays,revision,actor,updated)
       VALUES(?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(supplier) DO UPDATE SET
       enabled=excluded.enabled,week=excluded.week,cutoff=excluded.cutoff,departure=excluded.departure,
       holidays=excluded.holidays,working=excluded.working,workdays=excluded.workdays,
       revision=excluded.revision,actor=excluded.actor,updated=excluded.updated',
       [$supplier,$enabled,$week,$cutoff,$departure,cm_json($holidays),cm_json($working),$workdays,$revision+1,$actor,time()]);
    cm_log($enabled?'Расписание отгрузок сохранено':'Сроки без расписания',$name,$actor);
    return ['redirect'=>cm_page('suppliers').'?calendar='.$supplier,
        'text'=>'Условия применены к новым расчётам. Даты подтверждённых поставок сохранятся.'];
}

// Fetch once per list. A calendar is evaluated against one timestamp even across a cutoff.
function cm_vendor_routes(?int $now=null):array {
    $now??=time();
    $base=strtotime('today',$now);
    $routes=['base'=>$base];
    foreach(q('SELECT * FROM cm_supplier_calendar WHERE enabled=1') as $r){
        $open=array_fill_keys(json_decode($r['working'],true),true);
        $closed=array_fill_keys(json_decode($r['holidays'],true),true);
        $week=$r['week'];
        $isOpen=static function(int $day)use($week,$open,$closed):bool {
            $date=date('Y-m-d',$day);
            return isset($open[$date])||(!isset($closed[$date])&&($week&(1<<((int)date('N',$day)-1)))!==0);
        };
        $ship=$base+(date('H:i',$now)>=$r['cutoff']?86400:0);
        while(!$isOpen($ship))$ship+=86400;
        // Cache the next 365 working dates lazily, shared by rows of one supplier.
        $workingDay=static function(int $days)use($ship,$isOpen):int {
            static $dates=[];
            $dates[0]=$ship;
            while(count($dates)<=$days){
                $day=end($dates);
                do{$day+=86400;}while(!$isOpen($day));
                $dates[]=$day;
            }
            return $dates[$days];
        };
        $routes[$r['supplier']]=['ship'=>$ship,'workingDay'=>$workingDay,'workdays'=>$r['workdays'],
            'slot'=>$r['revision'].'/'.date('Y-m-d',$ship).'/'.$r['cutoff'].'/'.$r['departure'],
            'dispatch'=>date('d.m.Y',$ship).' в '.$r['departure'].' МСК','cutoff'=>date('d.m.Y',$ship).' до '.$r['cutoff'].' МСК',
            'window'=>date('d.m.Y',$ship).' · приём до '.$r['cutoff'].', отгрузка в '.$r['departure'].' МСК'];
    }
    return $routes;
}
function cm_vendor_slot(array $o,array $routes):array {
    $r=$routes[$o['supplier']]??null;
    $arrival=$r['ship']??$routes['base'];
    if(!empty($r['workdays'])){
        $arrival=($r['workingDay'])($o['days']);
    }else $arrival+=$o['days']*86400;
    // The shop buffer always counts calendar days.
    $arrival+=$o['delay']*86400;
    return ['eta'=>intdiv($arrival-$routes['base'],86400),'arrival'=>date('Y-m-d',$arrival),
        'supplier_slot'=>$r['slot']??'','dispatch'=>$r['dispatch']??'','cutoff'=>$r['cutoff']??'','window'=>$r['window']??''];
}
function cm_vendor_rank(array $offers,array $routes,bool $timeFirst=false):array {
    foreach($offers as &$o)$o+=cm_vendor_slot($o,$routes);
    unset($o);
    $a=$timeFirst?'arrival':'cost';
    $b=$timeFirst?'cost':'arrival';
    usort($offers,static fn($x,$y)=>[$x[$a],$x[$b],$x['id']]<=>[$y[$a],$y[$b],$y['id']]);
    return $offers;
}

// Only plain values from already defined, buyer-visible characteristics can reach a draft.
// No new attributes, compliance codes, prices, URLs, remote media or documents.
function cm_vendor_attributes($raw):array {
    if(!is_array($raw)||!$raw||count($raw)>100)return [];
    $fields=[];$names=[];
    foreach(q('SELECT id,name,code,type,unit FROM attributes WHERE in_card=1 ORDER BY id') as $a){
        if(product_spec_internal($a)||!in_array($a['type'],['number','text'],true))continue;
        $fields[$a['code']]=$a;
        $names[$a['name']][]=$a['code'];
    }
    $result=[];$seen=[];
    foreach($raw as $key=>$payload){
        $hint=null;
        if(is_array($payload)){
            // A supplied code must be a code, and a conflicting name must not override it.
            if(array_key_exists('code',$payload)){
                if(!is_string($payload['code'])||!isset($fields[$payload['code']]))continue;
                $hint=$payload['name']??null;
            }
            $key=$payload['code']??$payload['name']??$key;
            $unit=$payload['unit']??'';
            $value=$payload['value']??null;
        }else{
            $unit='';
            $value=$payload;
        }
        if(!is_string($key)||!is_string($unit)||!is_scalar($value)||is_bool($value))continue;
        $code=isset($fields[$key])?$key:(count($names[$key]??[])===1?$names[$key][0]:null);
        if($code===null)continue;
        if(isset($seen[$code])){unset($result[$code]);continue;}
        $seen[$code]=true;
        $a=$fields[$code];
        if($hint!==null&&$a['name']!==$hint)continue;
        $requiredUnit=trim((string)$a['unit']);
        // No guessing millimetres vs centimetres or kilograms vs grams.
        if(trim($unit)!==$requiredUnit)continue;
        $s=trim((string)$value);
        if($s===''||mb_strlen($s)>180||preg_match('~[<>\x00-\x1f]|://|www\.|data:|javascript:~iu',$s))continue;
        if($a['type']==='number'){
            $s=str_replace(',','.',$s);
            if(!preg_match('/^\d{1,8}(?:\.\d{1,5})?$/D',$s))continue;
        }
        $result[$code]=['code'=>$code,'value'=>$s,'unit'=>$requiredUnit];
    }
    return array_values(array_slice($result,0,40));
}
function cm_vendor_snapshot(int $offer,string $key,array $api,$attributes):void {
    $rows=cm_vendor_attributes($attributes);
    if(!$rows)return;
    q_ins('cm_supplier_card',['offer'=>$offer,'scope'=>cm_supplier_scope($key,$api),'fields'=>cm_json($rows),'updated'=>time()]);
}
function cm_vendor_card(int $offer):array {
    cm_require(is_owner()&&admin_can('products')&&admin_can('commerce'),'Проверять данные поставщика может владелец с доступом к карточкам.');
    cm_conn_read(true);
    $o=q_one('SELECT o.*,s.name,s.connector,c.fields,c.scope,c.updated fetched FROM cm_offer o
        JOIN cm_supplier s ON s.id=o.supplier LEFT JOIN cm_supplier_card c ON c.offer=o.id WHERE o.id=?',[$offer]);
    cm_require($o,'Предложение не найдено. Обновите прайс.');
    $key=$o['connector'];
    $api=cm_cfg('suppliers',[])[$key]??null;
    $attrs=[];
    if($o['fields']&&$api&&$o['scope']===cm_supplier_scope($key,$api)){
        foreach(cm_vendor_attributes(json_decode($o['fields'],true)) as $entry){
            $a=q_one('SELECT id,name,type FROM attributes WHERE code=?',[$entry['code']]);
            if($a)$attrs[$a['id']]=$a+$entry;
        }
    }
    ksort($attrs);
    $o['title']=trim(strip_tags($o['title']));
    $o['description']=trim(strip_tags($o['description']));
    $stamp=hash('sha256',cm_json([$o,$attrs]));
    return compact('o','attrs','stamp');
}
function cm_supplier_review_action(array $v,string $actor):array {
    cm_require(is_owner(),'Доступно только владельцу.');
    return cm_tx(function()use($v,$actor){
        if(($v['task']??'')==='supplier_review_calendar')return cm_vendor_calendar_save($v,$actor);
        cm_require(($v['task']??'')==='supplier_review_create','Проверьте действие.');
        $offer=cm_int($v['offer']??0,1,2147483647);
        ['o'=>$o,'attrs'=>$attrs,'stamp'=>$stamp]=cm_vendor_card($offer);
        cm_require($stamp===($v['stamp']??null)&&$o['updated']>=cm_wh_cutoff(),'Прайс или характеристики изменились. Обновите предложение и проверьте ещё раз.');
        cm_require(cm_conn_tick($v,'confirm'),'Подтвердите артикул, бренд, выбранные характеристики и право на текст.');
        $chosen=$v['attr']??[];
        cm_require(is_array($chosen)&&!array_diff_key($chosen,$attrs),'Набор характеристик изменился. Обновите страницу.');
        $copy=[];
        foreach($chosen as $id=>$flag){
            cm_require(cm_conn_tick($chosen,(string)$id),'Проверьте выбранные характеристики.');
            $copy[$id]=$attrs[$id];
        }
        $withText=cm_conn_tick($v,'description');
        $product=cm_product_draft($offer,$withText);
        foreach($copy as $id=>$a){
            $num=$a['type']==='number';
            q('INSERT INTO product_attrs(product_id,attribute_id,value_num,value_text) VALUES(?,?,?,?)',
                [$product,$id,$num?(float)$a['value']:null,$num?null:$a['value']]);
        }
        $note=cm_json(['attributes'=>array_keys($copy),'description'=>$withText,'captured'=>$o['updated']]);
        q_ins('cm_supplier_check',compact('offer','stamp','product','actor','note')+['outcome'=>'draft','created'=>time()]);
        cm_log('Черновик из прайса · характеристик '.count($copy),$o['name'].' · '.$o['brand'].' · '.$o['sku'],$actor);
        return ['redirect'=>'/admin/products/'.$product,'text'=>'Создан скрытый черновик. Проверьте категорию, совместимость и фотографии.'];
    });
}
function cm_vendor_calendar_screen(int $supplier):void {
    cm_require(is_owner(),'Расписание меняет владелец.');
    $s=q_one('SELECT * FROM cm_supplier WHERE id=?',[$supplier]);
    cm_require($s,'Поставщик не найден.');
    $r=q_one('SELECT * FROM cm_supplier_calendar WHERE supplier=?',[$supplier])?:[
        'week'=>31,'enabled'=>0,'cutoff'=>'14:00','departure'=>'17:00','holidays'=>'[]','working'=>'[]','workdays'=>0,'revision'=>0];
    $routes=cm_vendor_routes();
    $link=cm_page('suppliers').'?supplier='.$supplier;
    echo '<section class="cm-sheet"><div class="cm-row"><h2>Расписание · '.h($s['name']).'</h2><a href="'.h($link).'">К предложениям</a></div>';
    if($r['enabled']){
        echo '<p>Ближайшая отгрузка '.h($routes[$supplier]['dispatch']).'. Подтвердите заказ '.h($routes[$supplier]['cutoff']).'.</p>';
    }else echo '<p>Сейчас срок равен числу дней в прайсе плюс запас магазина.</p>';
    // Keep entered values after validation errors, except after a concurrent save.
    if(($_POST['task']??null)==='supplier_review_calendar'&&($_POST['supplier']??null)===(string)$supplier
        &&($_POST['revision']??null)===(string)$r['revision']){
        foreach(['enabled','workdays'] as $field)$r[$field]=cm_conn_tick($_POST,$field);
        foreach(['cutoff','departure'] as $field)if(is_string($_POST[$field]??null))$r[$field]=mb_substr($_POST[$field],0,5);
        foreach(['holidays','working'] as $field)if(is_string($_POST[$field]??null))$r[$field]=cm_json([mb_substr($_POST[$field],0,2500)]);
        $r['week']=0;
        foreach(CM_VENDOR_WEEK as $i=>$name)if(is_array($_POST['week']??null)&&cm_conn_tick($_POST['week'],(string)$i))$r['week']|=1<<$i;
    }
    echo cm_form('supplier_review_calendar',['supplier'=>$supplier,'revision'=>$r['revision']],'cm-stack')
        .cm_check('enabled','Учитывать расписание в поиске и закупках',(bool)$r['enabled'])
        .'<h3>Дни отгрузки</h3><div class="cm-actions">';
    foreach(CM_VENDOR_WEEK as $i=>$name)echo cm_check('week['.$i.']',$name,(bool)($r['week']&(1<<$i)));
    echo '</div><div class="cm-grid">'.cm_field('cutoff','Приём заказов до, МСК',$r['cutoff'],'time')
        .cm_field('departure','Отгрузка, МСК',$r['departure'],'time').'</div>'
        .cm_check('workdays','Считать срок из прайса только по дням отгрузки',(bool)$r['workdays'])
        .'<small>При сроке 0 дней товар ожидается в день отгрузки. Сверху добавим запас магазина · '.$s['delay'].' календ. дн.</small>'
        .'<h3>Исключения</h3><small>Даты в формате ГГГГ-ММ-ДД, по одной в строке. Оставьте пустыми для обычной недели.</small>'
        .'<div class="cm-grid">';
    foreach(['holidays'=>'Выходные дни','working'=>'Дополнительные рабочие дни'] as $field=>$label){
        echo cm_field($field,$label,implode("\n",json_decode($r[$field],true)),'textarea',false,'maxlength="2500"');
    }
    echo '</div>'.cm_end('Сохранить расписание').'</section>';
}
function cm_vendor_review_screen(int $offer):void {
    ['o'=>$o,'attrs'=>$attrs,'stamp'=>$stamp]=cm_vendor_card($offer);
    $link=cm_page('suppliers').'?'.http_build_query(['supplier'=>$o['supplier'],'brand'=>$o['brand'],'sku'=>$o['sku']]);
    echo '<section class="cm-sheet"><div class="cm-row"><h2>Проверка карточки</h2><a href="'.h($link).'">К предложению</a></div>'
        .'<div class="cm-row"><b>'.h($o['brand'].' · '.$o['sku']).'</b><span>'.h($o['name']).' · '.cm_time($o['updated']).'</span></div>'
        .'<p>'.h($o['title']).'</p>';
    if($o['updated']<cm_wh_cutoff()){
        echo '<p class="cm-warning">Цена устарела. Обновите предложение у поставщика.</p></section>';
        return;
    }
    cm_wh_register();
    if($id=q_val('SELECT id FROM products WHERE wh_upper(sku)=?',[$o['sku']])){
        echo '<p>Такой артикул уже есть. Проверьте бренд и карточку.</p><a href="/admin/products/'.$id.'">Открыть товар</a></section>';
        return;
    }
    echo cm_form('supplier_review_create',compact('offer','stamp'),'cm-stack');
    if($o['description']!=='')echo cm_check('description','Перенести описание поставщика',false).'<p>'.nl2br(h($o['description'])).'</p>';
    if($attrs){
        echo '<h3>Выберите характеристики</h3>';
        foreach($attrs as $id=>$a)echo cm_check('attr['.$id.']',$a['name'].' · '.$a['value'].' '.$a['unit'],true);
    }else cm_empty('Нет подтверждённых характеристик. Их можно заполнить вручную в черновике.');
    echo '<p>Предложение станет основой закупочной цены. Фотографии, категории и документы нужно проверить отдельно. Товар останется скрытым.</p>'
        .cm_check('confirm','Проверил бренд, артикул, выбранные поля и права на текст',false,true)
        .cm_end('Создать скрытый черновик').'</section>';
}
