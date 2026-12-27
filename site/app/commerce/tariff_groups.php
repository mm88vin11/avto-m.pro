<?php
if(!defined('AVTOM'))exit;

const CM_RATE_MODE=['once'=>'Запросить один раз','daily'=>'Обновлять ежедневно','off'=>'Отключить обновление'];
const CM_RATE_FILTER=['all'=>'Все тарифы','due'=>'Ждут расчёта','done'=>'Обновлены','attention'=>'Требуют проверки','off'=>'Без расписания'];
function cm_rate_scopes(string $channel,array $ids):array {
    if(!$ids)return [];
    [$m,$shop]=explode('.',$channel);
    $map=cm_cfg('channels',[])[$channel]['categories']??[];
    $in=implode(',',array_map('intval',$ids));
    $rows=q_all("SELECT p.id,p.sku,p.category_id,p.published,p.brand_id,b.remote FROM products p LEFT JOIN cm_link b
        ON b.product=p.id AND b.market=? AND b.shop=? WHERE p.id IN ($in)",[$m,(int)$shop]);
    $out=[];
    foreach($rows as $r){
        $r['mapped']=$map[$r['category_id']]['category']??null;
        $r['digest']=hash('sha256',cm_json($r));
        $out[$r['id']]=$r;
    }
    return $out;
}
function cm_rate_bind(string $m,array $r,array $fees):array {
    $input=[];
    if($m==='ozon'){
        $offer=trim((string)($fees['offer']??''));
        $link=(string)($r['remote']??'');
        cm_require($offer!==''||$link!=='','Укажите артикул Ozon в расчёте или свяжите товар со складом.');
        cm_require($offer===''||$link===''||$link===$offer,'Артикул в расчёте отличается от связи со складом Ozon.');
        $input['offer']=$link!==''?$link:$offer;
    }else{
        $id=trim((string)($fees['category']??''));
        $mapped=(string)($r['mapped']??'');
        cm_require($id!==''||$mapped!=='','Выберите категорию площадки в расчёте или настройте соответствие категорий.');
        cm_require($id===''||$mapped===''||(int)$id===(int)$mapped,'Категория тарифа отличается от настройки подключения.');
        $input['category']=$id!==''?$id:$mapped;
        if($m==='ym'){
            foreach(['length','width','height','weight','price'] as $k)
                cm_require(trim((string)($fees[$k]??''))!=='','В расчёте Маркета укажите пробную цену, размеры и массу.');
        }
    }
    cm_tariff_input($m,$input+$fees);
    return $input;
}
function cm_rate_status(array $rule,int $now):string {
    if(!$rule)return 'off';
    if($rule['paused']||$rule['note']!=='')return 'attention';
    return $rule['next_try']<=$now||!$rule['updated']?'due':'done';
}
function cm_rate_names(array $ids,string $channel):array {
    if(!$ids)return [];
    $in=implode(',',array_map('intval',$ids));
    return array_column(q_all("SELECT * FROM cm_rateload WHERE product IN ($in) AND channel=?",[$channel]),null,'product');
}
function cm_rate_filtered(array $rows,array $params):array {
    $key=$params['rate_state']??'all';
    if(!is_string($key)||!isset(CM_RATE_FILTER[$key])||$key==='all')return $rows;
    $rules=cm_rate_names(array_keys($rows),cm_fin_channel($params));
    $now=time();
    return array_filter($rows,static fn($r)=>cm_rate_status($rules[$r['id']]??[],$now)===$key);
}
function cm_rate_review(array $rows,string $channel,string $mode):array {
    cm_require(isset(CM_RATE_MODE[$mode])&&preg_match('/^(wb|ozon|ym)\.\d+$/D',$channel),'Выберите действие и площадку для тарифа.');
    cm_require($rows&&count($rows)<=5000,'Выберите от одного до 5 000 товаров. Для большого каталога используйте фильтры.');
    [$m,$shop]=explode('.',$channel);
    $stamp=$mode==='off'?'':cm_tariff_stamp($m,(int)$shop);
    $scopes=cm_rate_scopes($channel,array_keys($rows));
    $rules=cm_rate_names(array_keys($rows),$channel);
    $ready=[];$skip=[];
    foreach($rows as $id=>$r){
        $rule=$rules[$id]??null;
        $scope=$scopes[$id]??null;
        $label=['sku'=>$r['sku'],'title'=>$r['title']];
        try{
            cm_require($scope,'Карточка больше не найдена.');
            if($mode==='off'){
                cm_require($rule,'Обновление уже выключено.');
                $preset=[];$cycle='';
            }else{
                cm_require($r['fees'],'Сначала сохраните условия расчёта в этом магазине.');
                cm_require($r['cost']&&!$r['stale'],'Обновите закупку товара.');
                $preset=cm_rate_bind($m,$scope,$r['fees']);
                $cycle=cm_tariff_cycle_key($m,$r['fees']);
            }
            $once=$mode==='once'&&(!$rule||$rule['once_only']||$rule['paused']);
            $digest=hash('sha256',cm_json([$stamp,$scope['digest'],$r['fees'],$r['cost'],$rule,$mode,$preset,$cycle]));
            $ready[$id]=$label+compact('preset','cycle','once','digest')+['scope'=>$scope['digest'],'basis'=>$r['fees']['price']??null];
        }catch(DomainException $e){$skip[$id]=$label+['note'=>$e->getMessage()];}
    }
    return compact('ready','skip','mode','channel','stamp');
}

function cm_rate_action(array $v,string $actor):array {
    cm_require(is_owner(),'Управлять тарифами может только владелец.');
    $token=cm_text($v['rate_key']??'',40,true);
    if(($v['task']??'')==='rates_review'){
        $channel=cm_fin_channel($v);
        $mode=cm_text($v['rate_mode']??'',8);
        if(!empty($v['entire']))$rows=cm_fin_filtered(['channel'=>$channel]+$_GET);
        else $rows=cm_fin_filtered(['channel'=>$channel],array_keys((array)($v['ids']??[])));
        $check=cm_rate_review($rows,$channel,$mode);
        $token=cm_id();
        if($check['ready']){
            $entries=array_map(static fn($item)=>$item['digest'],$check['ready']);
            $_SESSION['cm_rate_check']=['key'=>$token,'expires'=>time()+900]+compact('channel','mode','entries');
        }else unset($_SESSION['cm_rate_check']);
        unset($check['stamp']);
        return ['rates'=>$check,'rate_key'=>$token];
    }
    $check=$_SESSION['cm_rate_check']??null;
    cm_require(($v['task']??'')==='rates_apply'&&!empty($v['confirm'])&&$check&&hash_equals($check['key'],$token)&&$check['expires']>time(),
        'Проверьте выбор ещё раз. Список действует 15 минут.');
    $channel=$check['channel'];$mode=$check['mode'];
    $count=cm_tx(static function()use($check,$channel,$mode,$actor){
        $entries=$check['entries'];
        $rows=cm_fin_filtered(['channel'=>$channel],array_keys($entries));
        if(!$rows)return 0;
        $review=cm_rate_review($rows,$channel,$mode);
        $count=0;$now=time();
        foreach($review['ready'] as $id=>$item){
            if(!isset($entries[$id])||!hash_equals($entries[$id],$item['digest']))continue;
            if($mode==='off')q('DELETE FROM cm_rateload WHERE product=? AND channel=?',[$id,$channel]);
            else q('INSERT OR REPLACE INTO cm_rateload(product,channel,next_try,cycle,stamp,preset,scope,once_only) VALUES(?,?,?,?,?,?,?,?)',
                [$id,$channel,$now,$item['cycle'],$review['stamp'],cm_json($item['preset']),$item['scope'],(int)$item['once']]);
            $count++;
        }
        cm_log('Тарифы · '.CM_RATE_MODE[$mode],$channel.' · '.$count,$actor);
        return $count;
    });
    unset($_SESSION['cm_rate_check']);
    $skip=count($check['entries'])-$count;
    $message=$mode==='off'?"Обновление отключено для товаров · $count.":"В очереди на запрос тарифа · $count. Цены останутся прежними.";
    if($skip)$message.=" За время проверки изменились данные у $skip. Их пропустили.";
    return ['text'=>$message];
}
