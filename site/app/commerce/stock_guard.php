<?php
if(!defined('AVTOM'))exit;

const CM_STOCK_GUARD_MIN=[0=>'Только предупреждения',15=>'15 минут',60=>'1 час',240=>'4 часа'];
function cm_stock_guard_url(array $params=[]):string {
    return cm_wh_url('inventory',['guard'=>1]+$params);
}
function cm_stock_guard_link(int $id):?array {
    return q_one('SELECT l.*,s.qty,s.buffer,s.revision,p.sku FROM cm_link l JOIN cm_sale_stock s ON s.product=l.product
        JOIN products p ON p.id=l.product WHERE l.id=?',[$id]);
}
// Authentication material never leaves the connection helper, and is never copied into a job.
function cm_stock_guard_context(string $channel):?array {
    try{return cm_inventory_context($channel);}
    catch(DomainException $e){return null;}
}
function cm_stock_guard_scope(array $l,?array $context):string {
    if(!$context||$l['warehouse']!==$context['location'])return '';
    return hash('sha256',cm_json([$context['identity'],$l['id'],$l['market'],$l['shop'],$l['warehouse'],$l['remote'],$l['product']]));
}
function cm_stock_guard_bind(array $link,string $scope,string $actor):void {
    cm_require($scope!=='','Проверьте склад и подключение магазина.');
    q('INSERT INTO cm_stock_account(link,scope,token,actor,updated) VALUES(?,?,?,?,?)
        ON CONFLICT(link) DO UPDATE SET scope=excluded.scope,token=excluded.token,actor=excluded.actor,updated=excluded.updated',
        [$link['id'],$scope,cm_id(),$actor,time()]);
}
function cm_stock_guard_initial(int $id):void {
    $l=cm_stock_guard_link($id);
    if(!$l||!$l['enabled'])return;
    $context=cm_stock_guard_context($l['market'].'.'.$l['shop']);
    $scope=cm_stock_guard_scope($l,$context);
    if($scope!==''&&$context['enabled'])cm_stock_guard_bind($l,$scope,'Новая привязка');
}
function cm_stock_guard_token(array $link,?array $ctx):string {
    $scope=cm_stock_guard_scope($link,$ctx);
    return $scope!==''&&$ctx['enabled']?(string)q_val('SELECT token FROM cm_stock_account WHERE link=? AND scope=?',[$link['id'],$scope]):'';
}
// A full scan starts with a fixed upper bound, even if pagination takes several worker cycles.
function cm_stock_stream_scope(string $channel,?array $context=null):string {
    $context??=cm_stock_guard_context($channel);
    $channelCfg=cm_cfg('channels',[])[$channel]??[];
    if(!$context||empty($channelCfg['order'])||empty($channelCfg['since'])||$channelCfg['since']>time())return '';
    return hash('sha256',cm_json([$context['identity'],(int)$channelCfg['since']]));
}
function cm_stock_stream_check(string $channel,?array $ctx,int $minutes):array {
    $scope=cm_stock_stream_scope($channel,$ctx);
    $stream=q_one('SELECT s.updated,s.error,d.scope,d.checked FROM cm_sync s LEFT JOIN cm_stock_stream d ON d.name=s.name WHERE s.name=?',
        [$channel.'.order']);
    $checked=$scope!==''&&$scope===($stream['scope']??null)?$stream['checked']:null;
    $reason=match(true){
        $scope==='' => 'Проверьте подключение и импорт заказов',
        !empty($stream['error']) => 'Ошибка импорта заказов',
        !$checked => 'Магазин ещё не загрузил все страницы заказов',
        $checked>time()||$checked<time()-$minutes*60 => 'Данные заказов устарели',
        default=>''
    };
    return compact('scope','checked','reason');
}
function cm_stock_guard_review(int $product):?int {
    // Disabled outgoing links can still match an incoming order.
    return q_val("SELECT j.id FROM cm_job j JOIN cm_link l
        ON l.market=json_extract(j.payload,'$.market') AND l.shop=json_extract(j.payload,'$.shop')
        JOIN json_each(j.payload,'$.event.items') e ON l.remote=CAST(json_extract(e.value,'$.remote') AS TEXT)
        WHERE j.kind='order' AND j.state IN ('pending','running','retry','review')
        AND (l.product=? OR l.product IN (SELECT product FROM cm_package_parts WHERE component=?))
        ORDER BY j.id LIMIT 1",[$product,$product]);
}
function cm_stock_guard_model(int $product,?int $minutes=null):array {
    $root=q_one('SELECT s.product,s.qty,s.buffer,s.revision,p.sku,p.name FROM cm_stock s JOIN products p ON p.id=s.product WHERE s.product=?',[$product]);
    cm_require($root&&!cm_package_parts($product),'Выберите физическую деталь. Для комплекта откройте состав и выберите деталь.');
    $policy=q_one('SELECT * FROM cm_stock_guard WHERE product=?',[$product]);
    $minutes??=$policy['minutes']??0;
    $items=q_all('SELECT s.product,s.qty,s.buffer,s.revision,p.sku,coalesce(a.units,1) units FROM cm_sale_stock s
        JOIN products p ON p.id=s.product LEFT JOIN cm_package_parts a ON a.product=s.product AND a.component=?
        WHERE s.product IN (SELECT ? UNION ALL SELECT product FROM cm_package_parts WHERE component=?) ORDER BY s.product',[$product,$product,$product]);
    $links=q_all('SELECT l.*,p.sku,s.revision,max(0,s.qty-s.buffer) available,s.qty,s.buffer,coalesce(a.units,1) units,
        r.scope sent_scope,r.updated sent_at,r.qty sent_qty,r.revision sent_revision FROM cm_link l
        JOIN products p ON p.id=l.product JOIN cm_sale_stock s ON s.product=l.product
        LEFT JOIN cm_package_parts a ON a.product=l.product AND a.component=?
        LEFT JOIN cm_stock_receipt r ON r.link=l.id
        WHERE l.product IN (SELECT ? UNION ALL SELECT product FROM cm_package_parts WHERE component=?) ORDER BY l.market,l.shop,l.id',[$product,$product,$product]);
    $reasons=[];$streams=[];$contexts=[];$exposure=0;$committed=0;$unknown=0;
    foreach($links as &$l){
        $key=$l['market'].'.'.$l['shop'];
        $ctx=$contexts[$key]??=cm_stock_guard_context($key);
        $l['channel']=$key;
        $l['scope']=cm_stock_guard_scope($l,$ctx);
        $l['active']=$l['enabled']&&!empty($ctx['enabled']);
        $l['verified']=cm_stock_guard_token($l,$ctx)!=='';
        $l['sent']=$l['sent_scope']===$l['scope']&&$l['sent_at'];
        if($l['active']){
            $exposure+=$l['available']*$l['units'];
            if($l['sent'])$committed+=$l['sent_qty']*$l['units'];
            else $unknown++;
        }
        $cfg=cm_cfg('channels',[])[$key]??[];
        if(!$l['enabled']&&empty($cfg['order']))continue;
        if(!isset($streams[$key]))$streams[$key]=cm_stock_stream_check($key,$ctx,$minutes?:60);
        if(!$l['scope'])$reasons[$key]='Склад привязки отличается от настроек';
        elseif($streams[$key]['reason'])$reasons[$key]=$streams[$key]['reason'];
    }
    unset($l);
    $review=cm_stock_guard_review($product);
    if($review)$reasons['review']='Нужна сверка заказа в задании №'.$review;
    $free=max(0,$root['qty']-$root['buffer']);
    return compact('root','policy','minutes','items','links','reasons','review','streams','free','exposure','committed','unknown');
}
function cm_stock_guard_allow(int $product,int $qty):void {
    if($qty<=0)return;
    foreach(q_all('SELECT product FROM cm_stock_guard WHERE minutes>0 AND
        (product=? OR product IN (SELECT component FROM cm_package_parts WHERE product=?))',[$product,$product]) as $row){
        $data=cm_stock_guard_model($row['product']);
        if($data['reasons'])throw new DomainException('Защита остатка · '.$data['root']['sku'].' · '.reset($data['reasons']).
            '. Откройте «Сверить остатки → Риски». После проверки повторите задание.');
    }
}
// Every check here is local. Re-run it after a remote lookup, immediately before sending.
function cm_stock_guard_check(array $job,array $l,?string $original=null):string {
    $current=cm_stock_guard_link($l['id']);
    if(!$current||$current!==$l||!$l['enabled']||$l['revision']!==$job['revision'])return '';
    $channel=$l['market'].'.'.$l['shop'];
    $ctx=cm_stock_guard_context($channel);
    $scope=cm_stock_guard_scope($l,$ctx);
    cm_require($scope!==''&&$ctx['enabled'],'Передача отключена или склад изменился. Сверьте настройки магазина и привязку.');
    if($original!==null&&$original!==$scope)return '';
    if($l['market']==='ym'&&isset($job['ym_route'],$job['account'])&&preg_match('/^[a-f0-9]{32}$/D',$job['ym_route'])
        &&cm_inventory_route_stamp($l)!==$job['ym_route'])return '';
    if(isset($job['inventory'])){
        $r=q_one('SELECT * FROM cm_inventory WHERE id=? AND stamp=?',[$l['id'],$job['inventory']]);
        if(!$r||$r['checked']<time()-CM_INVENTORY_TTL||$r['scope']!==cm_inventory_scope($ctx,$l)||
            $r['job']!=='inventory:'.$l['id'].':'.$job['inventory'])return '';
    }elseif($l['market']!=='ym'||array_key_exists('account',$job)){
        $token=cm_stock_guard_token($l,$ctx);
        cm_require($token!==''&&$token===($job['account']??null),
            'Кабинет или привязка требуют сверки. Откройте «Сверить остатки → Риски». После проверки нужна новая передача.');
    }
    cm_stock_guard_allow($l['product'],max(0,$l['qty']-$l['buffer']));
    return cm_stock_guard_link($l['id'])===$l?$scope:'';
}
function cm_stock_guard_receipt(array $link,string $scope,int $qty):bool {
    q('INSERT INTO cm_stock_receipt(link,scope,revision,qty,updated) VALUES(?,?,?,?,?)
        ON CONFLICT(link) DO UPDATE SET scope=excluded.scope,revision=excluded.revision,qty=excluded.qty,updated=excluded.updated',
        [$link['id'],$scope,$link['revision'],$qty,time()]);
    return true;
}

function cm_stock_guard_plan(array $input):array {
    $type=$input['type']??'';
    if($type==='policy'){
        $product=cm_int($input['product']??0,1,2147483647);
        $minutes=cm_int($input['minutes']??'',0,240);
        cm_require(isset(CM_STOCK_GUARD_MIN[$minutes]),'Выберите допустимую давность заказов.');
        $model=cm_stock_guard_model($product,$minutes);
        cm_require(($model['policy']['minutes']??0)!==$minutes,'Для товара уже выбрана такая защита.');
        return compact('type','product','minutes','model');
    }
    cm_require($type==='account'&&is_array($input['ids']??null),'Отметьте привязки одного магазина.');
    $channel=cm_text($input['channel']??'',40);
    $ctx=cm_inventory_context($channel);
    cm_require($ctx['enabled'],'Сначала проверьте и включите передачу для магазина в разделе «Подключения».');
    $items=cm_inventory_select($ctx,$input['ids']);
    if($ctx['market']==='ym')cm_require(cm_inventory_route($ctx['shop'],(int)$ctx['location']),
        'Для этого кабинета сначала подтвердите склад Маркета.');
    foreach($items as &$l){
        cm_require(cm_stock_guard_token($l,$ctx)==='','Эта привязка уже подтверждена. Обновите страницу.');
        $l['account_scope']=cm_stock_guard_scope($l,$ctx);
        $l['previous']=q_val('SELECT token FROM cm_stock_account WHERE link=?',[$l['id']]);
        cm_require(!q_val("SELECT 1 FROM cm_job WHERE kind='stock' AND state='running' AND json_extract(payload,'$.link')=?+0",[$l['id']]),
            'Дождитесь завершения отправки остатка и повторите проверку.');
        $l['jobs']=q_all("SELECT id,state FROM cm_job WHERE kind='stock' AND state IN ('pending','retry','review')
            AND uniq GLOB 'stock:*' AND json_extract(payload,'$.link')=?+0 ORDER BY id",[$l['id']]);
    }
    unset($l);
    return compact('type','items','channel');
}
function cm_stock_guard_action(array $v,string $actor):array {
    cm_require(is_owner(),'Управлять защитой остатков может только владелец.');
    $saved=$_SESSION['cm_stock_guard']??null;
    unset($_SESSION['cm_stock_guard']);
    if($v['task']==='stock_guard_preview'){
        $input=array_intersect_key($v,array_flip(['type','channel','ids','product','minutes']));
        $plan=cm_stock_guard_plan($input);
        $token=cm_id();$digest=hash('sha256',cm_json($plan));
        $_SESSION['cm_stock_guard']=compact('input','actor','digest','token')+['expires'=>time()+300];
        return ['guard_preview'=>$plan,'token'=>$token];
    }
    cm_require($v['task']==='stock_guard_apply'&&$saved&&$saved['actor']===$actor&&$saved['expires']>time()
        &&($v['token']??null)===$saved['token']&&cm_conn_tick($v,'confirm'),
        'Откройте проверку заново и подтвердите решение в течение пяти минут.');
    return cm_tx(function()use($saved,$actor){
        $plan=cm_stock_guard_plan($saved['input']);
        cm_require($saved['digest']===hash('sha256',cm_json($plan)),'Изменились данные склада, очередь или настройки. Повторите проверку.');
        if($plan['type']==='policy'){
            $product=$plan['product'];$minutes=$plan['minutes'];
            $sku=$plan['model']['root']['sku'];
            q('INSERT INTO cm_stock_guard(product,minutes,revision,actor,updated) VALUES(?,?,1,?,?)
                ON CONFLICT(product) DO UPDATE SET revision=revision+1,minutes=excluded.minutes,actor=excluded.actor,updated=excluded.updated',
                [$product,$minutes,$actor,time()]);
            cm_log('Защита остатка',$sku.' · '.CM_STOCK_GUARD_MIN[$minutes],$actor);
            return ['redirect'=>cm_stock_guard_url(compact('sku')),'text'=>'Настройка сохранена. Количество и очередь не изменились.'];
        }
        $channel=$plan['channel'];
        foreach($plan['items'] as $id=>$link){
            cm_stock_guard_bind($link,$link['account_scope'],$actor);
            foreach($link['jobs'] as $old)q("UPDATE cm_job SET state='skipped',updated=?,error='Сверен кабинет. Для отправки нужна новая сверка количества.'
                WHERE id=? AND state=?",[time(),$old['id'],$old['state']]);
            cm_log('Подтверждена привязка остатков',$channel.' · '.$link['sku'].' · №'.$id,$actor);
        }
        return ['redirect'=>cm_stock_guard_url(compact('channel')),'text'=>'Подтверждено привязок · '.count($plan['items']).
            '. Изменения действуют для будущих движений. Чтобы обновить количество сейчас, выполните сверку остатков.'];
    });
}
