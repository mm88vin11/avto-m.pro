<?php
if(!defined('AVTOM'))exit;

const CM_PLACEMENT_STAGE=['queued'=>'Ожидает отправки','sending'=>'Ждём подтверждения','sent'=>'Передано площадке',
    'cancelled'=>'Передача отменена','verified'=>'Проверено в кабинете'];
function cm_placement_scope(string $market,int $shop):string {
    // Another PHP request may have changed the account since the last status lookup.
    unset($GLOBALS['avtom_settings_cache'][$shop ? "shop.$shop.mp_api" : 'mp_api']);
    cm_conn_read(true);
    $cred=mp_api_for_shop($shop);
    $scope=match($market){
        'wb'=>[$cred['wb_token']??''],
        'ozon'=>[$cred['ozon_client_id']??'',$cred['ozon_api_key']??''],
        'ym'=>[$cred['ymarket_business_id']??'',$cred['ymarket_token']??''],
        default=>[]
    };
    if(!$scope||array_filter($scope,static fn($n)=>!is_scalar($n)||trim((string)$n)===''))return '';
    return hash('sha256',cm_json([$market,$shop,$scope]));
}
function cm_placement_validate(array $job):void {
    $scope=$job['scope']??'';
    cm_require(is_string($scope)&&$scope!==''&&hash_equals($scope,cm_placement_scope($job['market'],$job['shop'])),
        'Изменились реквизиты магазина. Сверьте кабинет в «Подключениях» и откройте новый предпросмотр.');
    cm_require(!empty(cm_feed($job['market'],$job['shop'])['publish']),'Размещение в этом магазине выключено. Проверьте подключение.');
}
function cm_placement_record(int $id,string $event,string $actor,string $note='',array $change=[]):void {
    $rev=q_val('SELECT revision FROM cm_placement WHERE id=?',[$id]);
    cm_require($rev,'Запись отправки не найдена.');
    if($change){$rev++;q_upd('cm_placement',$change+['revision'=>$rev,'updated'=>time()],$id);}
    q_ins('cm_placement_event',['placement'=>$id,'revision'=>$rev,'created'=>time()]+compact('event','actor','note'));
}
function cm_placement_job(array $job,bool $check=true):array {
    if($check)cm_placement_validate($job);
    $rec=q_one('SELECT * FROM cm_placement WHERE ticket=?',[$job['ticket']??'']);
    cm_require($rec&&$rec['market']===$job['market']&&$rec['shop']===$job['shop']&&$rec['product']===$job['product']
        &&$rec['digest']===$job['digest']&&$rec['scope']===($job['scope']??null)&&$rec['scope']!=='',
        'Версия отправки не подтверждена. Сверьте её в истории карточек.');
    return $rec;
}
function cm_placement_enqueue(array $job,string $actor):array {
    return cm_tx(static function()use($job,$actor){
        cm_placement_validate($job);
        ['market'=>$market,'shop'=>$shop,'product'=>$product,'digest'=>$digest,'scope'=>$scope]=$job;
        $sku=cm_item($product)['sku'];
        $previous=q_one("SELECT id FROM cm_placement WHERE market=? AND shop=? AND (product=? OR sku=?)
            AND stage IN ('queued','sending') LIMIT 1",[$market,$shop,$product,$sku]);
        cm_require(!$previous,'У этого товара ещё есть незавершённая отправка. Проверьте её в истории карточек.');
        $uniq="publish:$market:$shop:$digest";
        $state=q_val('SELECT state FROM cm_job WHERE uniq=?',[$uniq]);
        cm_require(!$state,match($state){
            'done'=>'Эта версия уже принята площадкой. Проверьте её статус в магазине.',
            'review'=>'Задание уже есть в очереди. Проверьте ответ площадки перед повтором.',
            default=>'Эта версия уже в очереди. Повторное задание не создано.'});
        $data=cm_publication($product,$market,$shop,$job['input']);
        cm_require(hash_equals($digest,cm_publication_digest($product,$market,$job['input'],$data)),
            'Карточка изменилась. Заново проверьте её перед отправкой.');
        $ticket=cm_id();$job['ticket']=$ticket;$job['actor']=$actor;
        unset($job['token']);
        cm_queue('publish',$uniq,$job);
        $pk=q_val('SELECT id FROM cm_job WHERE uniq=?',[$uniq]);
        $id=q_ins('cm_placement',compact('market','shop','product','sku','digest','scope','ticket','actor')+
            ['stage'=>'queued','created'=>time(),'updated'=>time(),'job'=>$pk]);
        cm_placement_record($id,'Подтверждено в предпросмотре',$actor);
        cm_publication_record($job,'queued');
        return $job;
    });
}
/** One durable hand-off. Neither a repeated admin request nor a restarted worker can replay an uncertain write. */
function cm_placement_begin(array $job,bool $photo=false):void {
    cm_tx(static function()use($job,$photo){
        $record=cm_placement_job($job);
        $product=cm_item($job['product']);
        cm_require($record['sku']===$product['sku'],'Артикул изменился после проверки. Сверьте карточку в кабинете.');
        cm_media_dispatch_guard($product['id'],$job['input']);
        if($photo){
            cm_require($record['stage']==='sent'&&$record['photo_state']===''&&$record['market']==='wb',
                'Фотографии уже передавались. Сверьте галерею WB перед повторным действием.');
            cm_require($job['images']===cm_media_images($product['id'],$job['input']),'Изменилась галерея. Сверьте фотографии.');
            cm_placement_record($record['id'],'Начата передача фото','Планировщик','',['photo_state'=>'sending']);
            return;
        }
        cm_require($record['stage']==='queued','Эта версия уже передавалась. Сверьте результат в истории.');
        $data=cm_publication($job['product'],$job['market'],$job['shop'],$job['input']);
        cm_require(hash_equals($record['digest'],cm_publication_digest($job['product'],$job['market'],$job['input'],$data)),
            'За время проверки изменились данные товара. Старая версия не отправлена.');
        cm_placement_record($record['id'],'Начата передача карточки','Планировщик','',['stage'=>'sending']);
    });
}
function cm_placement_finish(array $job,array $data,array $r):void {
    cm_tx(static function()use($job,$data,$r){
        $record=cm_placement_job($job,false);
        cm_require($record['stage']==='sending','Сверьте отправку в истории карточек.');
        ['market'=>$m,'shop'=>$s,'product'=>$id,'digest'=>$hash,'input'=>$input]=$job;
        $task=(string)($r['result']['task_id']??'');
        cm_placement_record($record['id'],'Площадка подтвердила приём','Планировщик','',['stage'=>'sent']);
        cm_publication_record($job,'accepted','',$task);
        $next=array_intersect_key($job,array_flip(['product','market','shop','digest','ticket','scope']))+['sku'=>$record['sku']];
        if($m==='ozon')cm_queue('ozon_import',"ozon_import:$s:$hash",$next,60);
        if($m==='wb')cm_queue('wb_media',"media:$s:$hash",$next+['category'=>$data[0]['subjectID'],
            'images'=>cm_media_images($id,$input),'input'=>$input],90);
        cm_log('Принято API, ожидает проверки',"$m.$s / №$id ".$task);
    });
}
function cm_placement_photo_done(array $job,bool $kept):void {
    cm_tx(static function()use($job,$kept){
        $rec=cm_placement_job($job,false);
        cm_require($rec['stage']==='sent','Сверьте историю размещения.');
        if($rec['photo_state']==='done')return;
        $detail=$kept?'Фотографии на WB уже есть. Сохранена галерея площадки.':'WB принял фотографии. Проверьте модерацию.';
        cm_placement_record($rec['id'],$detail,'Планировщик','',['photo_state'=>'done']);
        cm_publication_record($job,$kept?'kept':'photos',$detail);
    });
}

/** A read-only poll can be repeated only for a task that belongs to this seller. */
function cm_placement_pollable(string $payload):bool {
    $p=json_decode($payload,true);
    if(!is_array($p)||($p['market']??'')!=='ozon'||!is_int($p['shop']??null)||!is_int($p['product']??null)
        ||empty($p['ticket'])||empty($p['digest'])||!is_string($p['scope']??null))return false;
    try{$rec=cm_placement_job($p);}
    catch(DomainException $e){return false;}
    return $rec['stage']==='sent'&&$rec['sku']===($p['sku']??'')&&
        (bool)q_val("SELECT 1 FROM cm_publication WHERE product=? AND shop=? AND market='ozon' AND digest=? AND task<>''",
        [$p['product'],$p['shop'],$p['digest']]);
}
function cm_placement_info(array $j):array {
    $p=json_decode($j['payload'],true)?:[];
    $main=$j['kind']==='publish';
    $record=$main?q_one('SELECT * FROM cm_placement WHERE job=?',[$j['id']]):
        q_one('SELECT * FROM cm_placement WHERE ticket=?',[$p['ticket']??'']);
    $pub=q_one('SELECT * FROM cm_publication WHERE market=? AND shop=? AND product=? AND digest=?',
        [$p['market']??'',$p['shop']??-1,$p['product']??0,$p['digest']??'']);
    $sku=$record['sku']??$p['sku']??q_val('SELECT sku FROM products WHERE id=?',[$p['product']??0]);
    $actions=[];
    if($main&&($record['stage']??'')==='queued'&&in_array($j['state'],['pending','review','retry'],true)){
        $actions=['cancel'=>'Отменить до отправки'];
    }elseif($j['state']==='review'){
        if($main&&(!$record||$record['stage']==='sending')){
            $actions=['exists'=>'Карточка принята площадкой','absent'=>'Площадка не приняла эту версию'];
        }else $actions=['checked'=>'Результат проверен в кабинете'];
    }
    $stamp=hash('sha256',cm_json([$j['id'],$j['state'],$j['updated'],$j['attempts'],$record['revision']??0,$pub['state']??'']));
    return compact('record','pub','sku','actions','stamp','main');
}
function cm_placement_action(array $v,string $actor):array {
    cm_require(is_owner(),'Проверять отправку может только владелец.');
    return cm_tx(static function()use($v,$actor){
        $id=cm_int($v['id']??'',1,2147483647);
        $j=q_one("SELECT * FROM cm_job WHERE id=? AND kind IN ('publish','wb_media','ozon_import')",[$id]);
        cm_require($j,'Отправка не найдена.');
        $info=cm_placement_info($j);
        $choice=cm_text($v['decision']??'',20);
        cm_require(isset($info['actions'][$choice])&&$info['stamp']===($v['stamp']??''),'Состояние изменилось. Обновите историю и сверьте результат.');
        cm_require(($v['checked']??'')==='1','Поставьте отметку о проверке.');
        $note=$choice==='cancel'?'':cm_text($v['note']??'',200);
        $event=$info['actions'][$choice];
        $rec=$info['record'];
        $release=in_array($choice,['absent','cancel'],true);
        $stage=$release?'cancelled':'verified';
        if($rec){
            $change=$info['main']?['stage'=>$stage]:($j['kind']==='wb_media'?['photo_state'=>'verified']:[]);
            cm_placement_record($rec['id'],$event,$actor,$note,$change+['updated'=>time()]);
        }
        if($info['pub'])q_upd('cm_publication',['state'=>$stage,'detail'=>$event,'updated'=>time()],$info['pub']['id']);
        $archive=$release?['uniq'=>'closed:publish:'.$id]:[];
        q_upd('cm_job',$archive+['state'=>$release?'skipped':'done','updated'=>time(),'error'=>''],$id);
        cm_log($event,'Задание №'.$id.($note!==''?' · '.$note:''),$actor);
        return ['text'=>$release?'Задание закрыто. Для отправки ещё раз проверьте карточку и магазин.':'Проверка записана. Данные на площадке не менялись.'];
    });
}
