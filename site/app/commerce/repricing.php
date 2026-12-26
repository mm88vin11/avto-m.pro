<?php
if(!defined('AVTOM'))exit;

function cm_fin_filtered(array $d,?array $ids=null):array {
    $where=['1'];$args=[];
    if($ids!==null){
        if(!$ids)return [];
        $where[]='id IN ('.implode(',',array_map('intval',$ids)).')';
    }else{
        if(empty($d['all']))$where[]='published=1';
        foreach(['brand','category'] as $k)if(!empty($d[$k])){$where[]=$k.'_id=?';$args[]=cm_int($d[$k],1,2147483647);}
        $query=cm_text($d['q']??'',150,true);
        if($query!==''){
            cm_wh_register();
            $where[]="(instr(wh_upper(sku),wh_upper(?)) OR instr(wh_upper(name),wh_upper(?)))";$args[]=$query;$args[]=$query;
        }
    }
    $items=q_all('SELECT id,sku,name,price_from,wb_url,ozon_url,avito_url,published FROM products WHERE '.implode(' AND ',$where).' ORDER BY sku,id',$args);
    $rs=cm_fin_catalog(array_column($items,null,'id'),cm_fin_channel($d));
    if($ids===null&&!empty($d['status']))$rs=array_filter($rs,fn($x)=>$x['status']===$d['status']);
    return $rs;
}
function cm_fin_reason(array $r):string {
    if(!$r['published'])return 'Карточка скрыта';
    if(!$r['stock'])return 'Задайте остаток на складе';
    if(!$r['calc'])return $r['reason']?:'Заполните закупку и расходы';
    if($r['status']==='stale')return 'Обновите закупку или тариф';
    if(empty($r['fees']['ignore_median'])&&!empty($r['fees']['sources'])&&!$r['median'])return 'Нет свежих цен для медианы';
    return '';
}
function cm_fin_batch(array $ids):array {
    $actions=$skip=$sign=[];
    foreach(cm_fin_filtered([], $ids) as $id=>$r){
        $why=cm_fin_reason($r);
        $new=$r['calc']['recommended']??0;
        if(!$why&&$new===$r['current'])$why='Цена уже совпадает';
        if($why){$skip[$id]=['sku'=>$r['sku'],'why'=>$why];continue;}
        $actions[$id]=['sku'=>$r['sku'],'current'=>$r['current'],'old'=>$r['stock']['price'],'new'=>$new,
            'cost'=>$r['cost'],'floor'=>$r['calc']['minPrice'],'median'=>$r['median']];
        $sign[$id]=$r['fees'];
    }
    $digest=hash('sha256',cm_json([$actions,$skip,$sign]));
    return compact('actions','skip','digest','ids');
}
function cm_fin_replace(int $id,?int $old,?int $price,string $actor,string $kind,array $details):void {
    $ok=q('UPDATE cm_stock SET price=?,updated=? WHERE product=? AND price IS ?',[$price,time(),$id,$old]);
    cm_require($ok->rowCount()===1,'Цена успела измениться. Снова проверьте расчёт.');
    q_ins('cm_price_log',['product'=>$id,'channel'=>'site.0','actor'=>$actor,'kind'=>$kind,'before_price'=>$old,'after_price'=>$price,'details'=>cm_json($details),'created'=>time()]);
}
function cm_fin_action(array $v,string $actor):array {
    switch($v['task']){
        case 'fin_import':
            $f=$_FILES['sheet']??null;
            cm_require($f&&$f['error']===UPLOAD_ERR_OK&&$f['size']<=5242880&&is_uploaded_file($f['tmp_name']),'Прикрепите таблицу CSV до 5 МБ.');
            $file=fopen($f['tmp_name'],'rb');
            try{return cm_docs_preview($file,cm_fin_period($_GET));}finally{fclose($file);}
        case 'fin_commit':return cm_docs_apply($v,$actor);
        case 'fin_expense': cm_fin_expense($v,$actor);return ['text'=>'Расход записан.'];
        case 'fin_void':
            cm_require(!empty($v['confirm']),'Подтвердите отмену расхода.');
            cm_tx(function()use($v,$actor){
                $id=cm_int($v['id'],1,2147483647);
                cm_require(q('UPDATE cm_expense SET voided=? WHERE id=? AND voided IS NULL',[time(),$id])->rowCount()===1,'Расход уже отменён.');
                cm_log('Отмена расхода',"№$id",$actor);
            });
            return ['text'=>'Расход исключён из отчёта.'];
        case 'fin_settle':cm_fin_settle($v,$actor);return ['text'=>'Заказ сверен. Расходы учтены в отчёте.'];
        case 'fin_plan':
            $channel=cm_fin_channel($v);$params=cm_fin_params($v);
            q('INSERT OR REPLACE INTO cm_rate_plan(channel,params,actor,updated) VALUES(?,?,?,?)',[$channel,cm_json($params),$actor,time()]);
            return ['text'=>'Условия сохранены для новых расчётов этого магазина.'];
        case 'fin_group':
            $channel=cm_fin_channel($v);
            $plan=json_decode(q_val('SELECT params FROM cm_rate_plan WHERE channel=?',[$channel])?:'[]',true);
            cm_require($plan&&hash_equals(hash('sha256',cm_json($plan)),(string)($v['plan']??'')),'Сначала проверьте и сохраните общие условия.');
            $n=cm_tx(function()use($v,$channel,$plan,$actor){
                $n=0;
                $ids=!empty($v['entire'])?array_keys(cm_fin_filtered(['channel'=>$channel]+$_GET)):array_keys($v['ids']??[]);
                cm_require($ids,'Отметьте товары в списке.');
                foreach(cm_fin_filtered(['channel'=>$channel],$ids) as $id=>$r){
                    if($r['fees']||!$r['parts']||$r['stale'])continue;
                    cm_fin_simulate($r,$plan);
                    cm_fin_store($id,$channel,$plan,$actor,'Общие условия');$n++;
                }
                return $n;
            });
            return ['text'=>"Добавлено расчётов по закупкам поставщиков — $n. Прежние расчёты сохранены."];
        case 'fin_preview':
            cm_require(cm_fin_channel($v)==='site.0','Откройте цены сайта.');
            $ids=!empty($v['entire'])?array_keys(cm_fin_filtered($_GET)):array_keys((array)($v['ids']??[]));
            cm_require($ids,'Отметьте товары в списке.');
            $batch=cm_fin_batch($ids);
            $_SESSION['cm_prices']=['digest'=>$batch['digest'],'ids'=>$ids,'expires'=>time()+900];
            return ['batch'=>$batch];
        case 'fin_apply':
            $token=$_SESSION['cm_prices']??[];
            cm_require(!empty($v['confirm'])&&($token['expires']??0)>time()&&hash_equals($token['digest'],$v['digest']??''),'Снова проверьте цены перед изменением.');
            $n=cm_tx(function()use($token,$actor){
                $batch=cm_fin_batch($token['ids']);
                cm_require(hash_equals($token['digest'],$batch['digest']),'Изменились условия расчёта. Откройте свежий список цен.');
                foreach($batch['actions'] as $id=>$line)cm_fin_replace($id,$line['old'],$line['new'],$actor,'Цена сайта',$line);
                return count($batch['actions']);
            });
            unset($_SESSION['cm_prices']);
            return ['text'=>"На сайте изменено цен — $n. Цены маркетплейсов сохранены."];
        case 'fin_undo':
            cm_tx(function()use($v,$actor){
                $id=cm_int($v['id'],1,2147483647);
                $entry=q_one("SELECT * FROM cm_price_log WHERE product=? AND (after_price IS NOT NULL OR before_price IS NOT NULL) ORDER BY id DESC LIMIT 1",[$id]);
                cm_require($entry&&$entry['id']==($v['log']??0)&&$entry['kind']!=='Отмена','История изменилась. Проверьте цену.');
                cm_fin_replace($id,$entry['after_price'],$entry['before_price'],$actor,'Отмена',['log'=>$entry['id']]);
                q('UPDATE cm_price_watch SET running=0 WHERE product=?',[$id]);
            });
            return ['text'=>'Предыдущая цена восстановлена. Автопересчёт выключен.'];
        case 'fin_watch':
            $id=cm_int($v['id'],1,2147483647);$on=!empty($v['running']);$limit=cm_cents($v['limit']??0,5000);
            $r=cm_fin_one($id,'site.0');
            if($on){
                cm_require($limit&&$r['current']>0,'Задайте цену и допустимое изменение до 50%.');
                cm_require(!cm_fin_reason($r),cm_fin_reason($r));
            }
            q("INSERT INTO cm_price_watch(product,running,max_move) VALUES(?,?,?) ON CONFLICT(product) DO UPDATE SET running=excluded.running,max_move=excluded.max_move,note='',checked=0",[$id,(int)$on,$limit]);
            cm_log('Автоцена '.($on?'включена':'выключена'),$r['sku'],$actor);
            return ['text'=>$on?'Пересчёт включён. Планировщик проверит цену по очереди с интервалом от часа.':'Пересчёт выключен.'];
        default:throw new DomainException('Обновите страницу расчётов.');
    }
}
function cm_fin_cycle():void {
    $due=q_one('SELECT t.*,p.fees FROM cm_rateload t JOIN cm_price p USING(product,channel) WHERE t.updated<? ORDER BY t.updated LIMIT 1',[time()-86400]);
    if($due){
        $note='';$keys=[$due['product'],$due['channel']];
        try{
            [$market,$shop]=explode('.',$due['channel']);
            $fees=json_decode($due['fees'],true);
            $fees=array_replace($fees,cm_tariff($market,(int)$shop,$fees));$fees['tariff_at']=time();
            cm_fin_rate($fees);
            cm_tx(function()use($keys,$fees,$due){
                if(q_val('SELECT p.fees FROM cm_price p JOIN cm_rateload t USING(product,channel) WHERE product=? AND channel=?',$keys)===$due['fees'])
                    cm_fin_store($keys[0],$keys[1],$fees,'Планировщик','Тариф API');
            });
        }catch(Throwable $e){$note=cm_safe($e);}
        q('UPDATE cm_rateload SET updated=?,note=? WHERE product=? AND channel=? AND updated=?',[time(),$note,...$keys,$due['updated']]);
    }
    $ids=array_column(q_all('SELECT product FROM cm_price_watch WHERE running=1 AND checked<? ORDER BY checked LIMIT 40',[time()-3600]),'product');
    if(!$ids)return;
    cm_tx(function()use($ids){
        foreach(cm_fin_filtered([],$ids) as $id=>$r){
            $w=q_one('SELECT * FROM cm_price_watch WHERE product=? AND running=1 AND checked<?',[$id,time()-3600]);
            if(!$w)continue;
            $note=cm_fin_reason($r);$changed=$w['changed'];
            if(!$note){
                $next=$r['calc']['recommended'];$now=$r['current'];
                if(!$now||abs($next-$now)*10000>$now*$w['max_move'])$note='Превышен предел изменения. Проверьте вручную.';
                elseif($now===$next)$note='Цена в пределах цели';
                elseif($changed>time()-86400)$note='Цена уже менялась за сутки';
                else{
                    cm_fin_replace($id,$r['stock']['price'],$next,'Планировщик','Автопересчёт',['previous'=>$now,'cost'=>$r['cost'],'median'=>$r['median']]);
                    $changed=time();$note='Новая цена '.cm_rub($next);
                }
            }
            q('UPDATE cm_price_watch SET note=?,changed=?,checked=? WHERE product=?',[$note,$changed,time(),$id]);
        }
    });
}
function cm_business_nav(array $tabs,string $tab):void {
    echo '<nav class="biz-nav" aria-label="Управление продажами">';
    foreach([['finance','cost'],['orders','returns','messages','crm'],['stock','purchase','suppliers','cards'],['jobs','connections']] as $keys){
        $group=array_intersect($keys,array_keys($tabs));if(!$group)continue;
        echo '<div>';
        foreach($group as $key)echo '<a href="'.cm_page($key).'"'.($tab===$key?' aria-current="page"':'').'>'.h($tabs[$key]).'</a>';
        echo '</div>';
    }
    echo '</nav>';
}
