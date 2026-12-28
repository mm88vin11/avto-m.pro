<?php
if(!defined('AVTOM'))exit;

const CM_ALBUM=['gallery'=>'Только фото товара','mixed'=>'Главное фото, затем слайды и остальные фото','slides'=>'Только выбранные слайды'];

function cm_media_path(string $file,bool $public=false):string {
    cm_require(preg_match('/^card-[0-9a-f]{32}\.jpg$/D',$file),'Пересоберите файлы карточки.');
    $dir=$public?uploads_dir():cfg('data_dir').'/cm-slides';
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new DomainException('Нет папки для макетов. Обратитесь к специалисту.');
    return $dir.'/'.$file;
}
function cm_media_file(array $asset,bool $public=false):string {
    $path=cm_media_path($asset['filename'],$public);
    cm_require(is_file($path)&&hash_equals($asset['digest'],(string)hash_file('sha256',$path)),
        'Файл слайда недоступен. Проверьте макеты заново.');
    return $path;
}
function cm_media_write(string $path,string $jpeg,bool $public=false):void {
    $tmp=$path.'.'.cm_id().'.tmp';
    try{
        cm_require(file_put_contents($tmp,$jpeg,LOCK_EX)===strlen($jpeg)&&@chmod($tmp,$public?0644:0600)&&@rename($tmp,$path),
            'Не удалось сохранить слайд. Попросите специалиста проверить свободное место и доступ к файлам.');
    }finally{if(is_file($tmp))@unlink($tmp);}
}
/** Materialize only requested slides. Never hold the SQLite writer lock during CDN reads or rendering. */
function cm_media_stage(int $product,int $draft,array $indices,bool $localOnly=false):array {
    $b=cm_card_version($product,$draft);
    cm_require($indices&&count($indices)<=7&&$b['pictures'],'Выберите слайды и проверьте фотографии товара.');
    $photos=cm_studio_gallery($product);
    $planned=[];
    foreach($indices as $index){
        $i=cm_int($index,0,6);
        cm_require(isset($b['slides'][$i])&&!isset($planned[$i]),'Список слайдов изменился. Откройте версию заново.');
        $old=q_one('SELECT * FROM cm_media_asset WHERE draft=? AND position=?',[$draft,$i]);
        if($old){
            try{cm_media_file($old,$old['visible']!==null);$planned[$i]=$old;continue;}
            catch(DomainException $e){/* Re-render a missing file only from its original sources. */}
        }
        $slide=$b['slides'][$i];
        $jpeg=cm_slide($slide,cm_slide_photo($photos,$slide,$i,$localOnly),$i+1,count($b['slides']));
        $filename='card-'.cm_id().'.jpg';
        $path=cm_media_path($filename);
        cm_media_write($path,$jpeg);
        try {
            $row=cm_tx(function()use($draft,$i,$filename,$jpeg,$old){
                if($old)q('DELETE FROM cm_media_asset WHERE id=? AND filename=?',[$old['id'],$old['filename']]);
                q('INSERT INTO cm_media_asset(draft,position,filename,digest,created) VALUES(?,?,?,?,?)
                   ON CONFLICT(draft,position) DO NOTHING',[$draft,$i,$filename,hash('sha256',$jpeg),time()]);
                return q_one('SELECT * FROM cm_media_asset WHERE draft=? AND position=?',[$draft,$i]);
            });
        }catch(Throwable $e){@unlink($path);throw $e;}
        if($row['filename']!==$filename)@unlink($path);
        $planned[$i]=$row;
    }
    cm_card_version($product,$draft);
    return array_values(array_column($planned,'filename'));
}
function cm_media_set(int $product,array $input):array {
    $album=$input['album']??'gallery';
    cm_require(is_string($album)&&isset(CM_ALBUM[$album]),'Уточните состав фотографий.');
    if($album==='gallery')return [];
    $draft=cm_int($input['slides_version']??0,1,2147483647);
    cm_card_version($product,$draft);
    $files=$input['assets']??[];
    cm_require(is_array($files)&&$files&&count($files)<=7&&count(array_unique($files))===count($files),'Выберите хотя бы один слайд.');
    $assets=[];
    foreach($files as $file){
        $asset=q_one('SELECT * FROM cm_media_asset WHERE draft=? AND filename=?',[$draft,$file]);
        cm_require($asset,'Слайды не найдены. Проверьте карточку повторно.');
        cm_media_file($asset,$asset['visible']!==null);
        $assets[]=$asset;
    }
    return $assets;
}
function cm_media_images(int $product,array $input):array {
    cm_media_recheck($product,$input);
    $pictures=cm_pictures($product);
    $assets=cm_media_set($product,$input);
    if(!$assets)return $pictures;
    $urls=array_map(fn($a)=>site_url('/uploads/p/'.$a['filename']),$assets);
    if($input['album']==='slides')return $urls;
    cm_require(!empty($pictures),'Установите главное фото в карточке.');
    return array_slice(array_merge([array_shift($pictures)],$urls,$pictures),0,10);
}
/** No public file is created by editing, rendering a preview or downloading an archive. */
function cm_media_release(int $product,array $input):void {
    $mirror=files_mirror_dir();
    foreach(cm_media_set($product,$input) as $asset){
        if($asset['visible']!==null)continue;
        $target=cm_media_path($asset['filename'],true);
        $source=cm_media_file($asset);
        $jpeg=file_get_contents($source);
        cm_require(is_string($jpeg)&&hash_equals($asset['digest'],hash('sha256',$jpeg)),'Перепроверьте фотографии товара.');
        cm_media_write($target,$jpeg,true);
        cm_media_file($asset,true);
        if($mirror){
            $dir=$mirror.'/p';
            cm_require(is_dir($dir)||@mkdir($dir,0750,true)||is_dir($dir),'Проверьте доступ к резервной папке фотографий.');
            cm_media_write($dir.'/'.$asset['filename'],$jpeg);
        }
        $n=q('UPDATE cm_media_asset SET visible=? WHERE id=? AND filename=?',[time(),$asset['id'],$asset['filename']])->rowCount();
        cm_require($n===1,'Версия слайда устарела. Проверьте карточку ещё раз.');
    }
}
function cm_media_clean():void {
    $until=time()-7*86400;
    // A delayed approval protects only its own slides, even past the default retention period.
    if(q_val('SELECT 1 FROM cm_media_asset WHERE visible IS NULL AND created<? LIMIT 1',[$until])){
        $stale=cm_tx(function()use($until){
            $rows=q_all("SELECT id,filename FROM cm_media_asset a WHERE created<? AND visible IS NULL
                AND filename NOT IN (
                    SELECT f.value FROM cm_media_bundle b,json_each(b.assets) f WHERE f.type='text'
                    UNION
                    SELECT DISTINCT f.value FROM cm_job j,json_each(j.payload,'$.input.assets') f
                    WHERE j.kind IN ('publish','wb_media') AND j.state IN ('pending','running','retry','review')
                    AND f.type='text'
                ) ORDER BY created,id LIMIT 100",[$until]);
            foreach($rows as $a)q('DELETE FROM cm_media_asset WHERE id=? AND visible IS NULL',[$a['id']]);
            return $rows;
        });
        foreach($stale as $a){
            $p=cm_media_path($a['filename']);if(is_file($p))@unlink($p);
        }
    }
    // Keep public JPEGs referenced by marketplaces. Clean private copies and orphaned work files.
    $folder=cfg('data_dir').'/cm-slides';
    if(!is_dir($folder))return;
    $n=0;
    foreach(new DirectoryIterator($folder) as $file){
        if(!$file->isFile()||$file->getMTime()>=$until||!preg_match('/^card-[0-9a-f]{32}\.jpg(?:\.[0-9a-f]{32}\.tmp)?$/D',$file->getFilename()))continue;
        if(q_val('SELECT 1 FROM cm_media_asset WHERE filename=? AND visible IS NULL',[$file->getFilename()]))continue;
        @unlink($file->getPathname());
        if(++$n===150)break;
    }
}
function cm_publication_digest(int $product,string $market,array $input,array $payload):string {
    // WB receives photos in a separate request. Cover those with the same owner approval.
    if($market==='wb'&&isset($input['album']))$payload=[$payload,cm_media_images($product,$input)];
    return hash('sha256',cm_json($payload));
}
function cm_publication_record(array $job,string $state,string $detail='',string $task=''):void {
    q("INSERT INTO cm_publication(product,market,shop,digest,actor,task,state,detail,created,updated)
        VALUES(?,?,?,?,?,?,?,?,?,?) ON CONFLICT(market,shop,digest) DO UPDATE SET
        state=excluded.state, detail=excluded.detail, updated=excluded.updated,
        actor=CASE WHEN excluded.state='queued' THEN excluded.actor ELSE cm_publication.actor END,
        task=CASE WHEN excluded.state='queued' OR excluded.task<>'' THEN excluded.task ELSE cm_publication.task END",
        [$job['product'],$job['market'],$job['shop'],$job['digest'],$job['actor']??'Система',$task,$state,mb_substr($detail,0,500),time(),time()]);
}

const CM_PUB_STATE=['verified'=>'Проверено в кабинете','cancelled'=>'Закрыто без отправки','unchanged'=>'Без изменений','queued'=>'В очереди','accepted'=>'Площадка приняла задание','kept'=>'Сохранены фото WB','photos'=>'Фотографии приняты','review'=>'Нужна проверка','failed'=>'Отклонено','imported'=>'Товар импортирован','processing'=>'Идёт проверка'];
function cm_media_preview(int $product,int $draft,string $file):never {
    $asset=q_one('SELECT a.* FROM cm_media_asset a JOIN cm_draft d ON d.id=a.draft WHERE d.product=? AND d.id=? AND a.filename=?',[$product,$draft,$file]);
    cm_require($asset,'Откройте сохранённую версию слайда.');
    $path=cm_media_file($asset,$asset['visible']!==null);
    private_headers();header('Content-Type: image/jpeg');readfile($path);exit;
}

function cm_media_ozon_status(array $job):bool {
    cm_require(($job['market']??null)==='ozon','Проверьте магазин в истории отправок.');
    $shop=cm_int($job['shop'],0,2147483647);
    if(empty(cm_feed('ozon',$shop)['publish']))return false;
    $binding=cm_placement_job($job);
    cm_require($binding['stage']==='sent'&&$binding['sku']===($job['sku']??''),'Сверьте артикул задания Ozon.');
    $rec=q_one("SELECT * FROM cm_publication WHERE product=? AND shop=? AND market='ozon' AND digest=?",
        [$job['product'],$shop,$job['digest']]);
    cm_require($rec&&preg_match('/^[1-9]\d{0,17}$/D',$rec['task']),'Проверьте номер задания в кабинете Ozon.');
    if(in_array($rec['state'],['imported','failed','unchanged'],true))return false;
    $reply=cm_api('ozon',$shop,'POST','/v1/product/import/info',['task_id'=>(int)$rec['task']]);
    $rows=$reply['result']['items']??[];
    if(!$rows||!is_array($rows))throw new CmTransient('Ozon ещё не вернул результат. Карточка повторно не отправится.');
    $items=array_filter($rows,fn($i)=>($i['offer_id']??'')===$job['sku']);
    cm_require(count($items)===1,'Артикул в результате Ozon другой. Проверьте номер задания.');
    $item=reset($items);
    $state=$item['status']??'';
    if($state==='pending'){
        cm_publication_record($job,'processing');
        throw new CmTransient('Ozon обрабатывает карточку. Повторим запрос статуса.');
    }
    cm_require(in_array($state,['skipped','imported','failed'],true),'Проверьте результат импорта в Ozon. Статус пока неизвестен.');
    $detail=match($state){
        'imported'=>'Импорт завершён. Видимость в продаже и модерацию проверьте в Ozon.',
        'failed'=>'Исправьте карточку по отчёту в кабинете Ozon и проверьте заново.',
        'skipped'=>'Ozon не нашёл изменений в карточке.'};
    if(!empty($item['errors'])){
        $codes=[];
        foreach(array_slice($item['errors'],0,3) as $error){
            $code=$error['code']??'';
            if(is_scalar($code)&&preg_match('/^[a-zA-Z_0-9.-]{1,64}$/D',(string)$code))$codes[]=$code;
        }
        $detail.=' Замечаний — '.count($item['errors']).($codes?' ('.implode(', ',$codes).')':'').'.';
    }
    cm_publication_record($job,$state==='skipped'?'unchanged':$state,$detail);
    cm_log('Результат импорта Ozon','№'.$rec['task'].' · '.$job['sku'].' · '.$detail);
    return true;
}
