<?php
if(!defined('AVTOM'))exit;

// Resolve URLs, picker positions, local images and AI thumbnails from one catalogue order.
// Apply the same source preference and duplicate rules as the public gallery first.
function cm_media_gallery(int $product):array {
    $rows=q_all('SELECT p.* FROM product_photos t JOIN photos p ON t.photo_id=p.id
        WHERE t.product_id=? ORDER BY t.sort,p.id',[$product]);
    $gallery=[];
    foreach(product_gallery_unique($rows) as $p){
        if(!img_url($p))continue;
        if($p['ext']!=='cdn'&&(!in_array($p['ext'],['jpg','jpeg','webp','png'],true)||
            !preg_match('/^[a-zA-Z0-9_-]+$/D',$p['file'])))continue;
        $gallery[]=$p;
        if(count($gallery)===10)break;
    }
    return $gallery;
}
function cm_media_photo_file(array $p):?string {
    if($p['ext']==='cdn')return null;
    if(!in_array($p['ext'],['jpg','jpeg','webp','png'],true)||!preg_match('/^[a-zA-Z0-9_-]+$/D',$p['file']))return null;
    foreach([1400,800,400] as $width){
        $file=uploads_dir().'/'.$p['file'].'-'.$width.'.'.$p['ext'];
        if(is_file($file)&&!is_link($file))return $file;
    }
    return null;
}
function cm_media_source(int $product):string {
    $item=cm_item($product);$files=[];
    foreach(cm_media_gallery($product) as $ph){
        $file=cm_media_photo_file($ph);
        $variant=$file?uploads_dir().'/'.$ph['file'].'-800.'.$ph['ext']:null;
        $files[]=[$ph['id'],$ph['file'],$ph['ext'],$file?hash_file('sha256',$file):null,
            $variant&&is_file($variant)&&$variant!==$file?hash_file('sha256',$variant):null];
    }
    return hash('sha256',cm_json([$product,$item['sku'],cm_facts($product),$files]));
}
function cm_media_current(int $product,array $body):bool {
    if(!$body||($body['facts']??null)!==cm_facts($product)||($body['pictures']??null)!==cm_pictures($product))return false;
    if(isset($body['media_source']))return hash_equals($body['media_source'],cm_media_source($product));
    // A legacy slide referred to a raw SQL position, which could include a filtered-out photo.
    $ids=array_column(q_all('SELECT photo_id FROM product_photos WHERE product_id=? ORDER BY sort,photo_id LIMIT 7',[$product]),'photo_id');
    return $ids===array_column(cm_studio_gallery($product),'id');
}
function cm_media_bundle(int $product):?array {
    $r=q_one('SELECT * FROM cm_media_bundle WHERE product=?',[$product]);
    if(!$r)return null;
    foreach(['positions','assets'] as $k)$r[$k]=json_decode($r[$k],true,8,JSON_THROW_ON_ERROR);
    return $r;
}
function cm_media_bundle_guard(int $product,string $ticket):?array {
    $current=cm_media_bundle($product);
    cm_require(hash_equals($current['ticket']??'',$ticket),'Другой сотрудник изменил набор. Обновите страницу и сверьте выбор.');
    return $current;
}
function cm_media_checked(array $set):array {
    cm_require(hash_equals($set['source'],cm_media_source($set['product'])),'Товар или фотографии изменились. Подготовьте набор заново.');
    $rows=cm_media_set($set['product'],['album'=>'slides','slides_version'=>$set['draft'],'assets'=>$set['assets']]);
    cm_require(array_column($rows,'position')===$set['positions'],'Состав набора изменился. Подготовьте слайды заново.');
    return $rows;
}
function cm_media_indices($selected):array {
    cm_require(is_array($selected)&&count($selected)>0&&count($selected)<=7,'Выберите от одного до семи слайдов.');
    $indices=[];
    foreach($selected as $key=>$v){
        $index=cm_int($key,0,6);
        cm_require((string)$key===(string)$index&&($v===1||$v==='1'),'Проверьте выбор слайдов.');
        $indices[]=$index;
    }
    sort($indices,SORT_NUMERIC);
    return $indices;
}
function cm_media_bundle_zip(array $set,string $path):void {
    $rows=cm_media_checked($set);
    cm_require(class_exists('ZipArchive'),'Попросите специалиста включить ZIP на сервере.');
    $zip=new ZipArchive;
    cm_require($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Проверьте доступ к архивам.');
    try{
        foreach($rows as $i=>$row){
            $bytes=file_get_contents(cm_media_file($row,$row['visible']!==null));
            cm_require(is_string($bytes)&&hash_equals($row['digest'],hash('sha256',$bytes))&&
                $zip->addFromString(sprintf('%02d-slide-%02d.jpg',$i+1,$row['position']+1),$bytes),'Слайд изменился. Обновите набор.');
        }
    }finally{$ok=$zip->close();}
    cm_require($ok,'Не удалось создать архив. Проверьте свободное место.');
}
function cm_media_set_action(array $v,string $actor):array {
    cm_require(is_owner(),'Управление наборами доступно владельцу.');
    $pid=cm_int($v['id']??0,1,2147483647);
    $ticket=$v['ticket']??null;
    cm_require(is_string($ticket),'Откройте текущий набор.');
    $set=cm_media_bundle_guard($pid,$ticket);
    $url=cm_page('cards').'?sku='.rawurlencode(cm_item($pid)['sku']);
    cm_require(($v['checked']??'')==='1','Подтвердите изменение набора.');
    if(($v['task']??'')==='media_set_remove'){
        cm_require($set,'Набор уже удалён.');
        cm_tx(function()use($pid,$ticket,$actor){
            cm_media_bundle_guard($pid,$ticket);
            q('DELETE FROM cm_media_bundle WHERE product=?',[$pid]);
            cm_log('Снята привязка слайдов','Товар №'.$pid,$actor);
        });
        return ['redirect'=>$url.'#media-set','text'=>'Набор отвязан. Ранее отправленные изображения сохранены.'];
    }
    cm_require(($v['task']??'')==='media_set_save','Проверьте действие с набором.');
    $draft=cm_int($v['draft']??0,1,2147483647);
    $source=$v['source']??'';
    cm_require(is_string($source)&&hash_equals(cm_media_source($pid),$source),'Изменились фотографии или карточка. Обновите страницу.');
    $indices=cm_media_indices($v['pick']??[]);
    $assets=cm_media_stage($pid,$draft,$indices,true);
    cm_tx(function()use($pid,$ticket,$draft,$source,$indices,$assets,$actor){
        cm_media_bundle_guard($pid,$ticket);
        $new=['product'=>$pid,'draft'=>$draft,'ticket'=>cm_id(),'source'=>$source,'positions'=>$indices,'assets'=>$assets];
        cm_media_checked($new);
        q('INSERT INTO cm_media_bundle(product,draft,ticket,source,positions,assets,actor,updated) VALUES(?,?,?,?,?,?,?,?)
            ON CONFLICT(product) DO UPDATE SET draft=excluded.draft,ticket=excluded.ticket,source=excluded.source,
            positions=excluded.positions,assets=excluded.assets,actor=excluded.actor,updated=excluded.updated',
            [$pid,$draft,$new['ticket'],$source,cm_json($indices),cm_json($assets),$actor,time()]);
        cm_log('Сохранён набор слайдов','Товар №'.$pid.' · версия №'.$draft,$actor);
    });
    return ['redirect'=>$url.'&draft='.$draft.'#media-set','text'=>'Набор сохранён. Галерея сайта и магазины без изменений.'];
}
// The listing retains a stable version and checked positions. Actual paths are resolved
// server-side only during preview. Never trust a URL or filename posted by the browser.
function cm_media_visible(int $pid):bool {
    return (bool)q_val('SELECT 1 FROM products p JOIN categories c ON c.id=p.category_id
        WHERE p.id=? AND p.published=1 AND c.published=1',[$pid]);
}
function cm_media_scope(int $pid):string {
    $item=cm_item($pid);
    $category=q_val('SELECT published FROM categories WHERE id=?',[$item['category_id']]);
    return hash('sha256',cm_json([cm_media_source($pid),$item['category_id'],$item['published'],$category]));
}
function cm_media_recheck(int $pid,array $input):void {
    if(isset($input['media_scope']))cm_require(hash_equals($input['media_scope'],cm_media_scope($pid)),
        'Изменились фотографии, товар или видимость категории. Откройте предпросмотр заново.');
    if(isset($input['bundle_ticket']))cm_media_bundle_guard($pid,$input['bundle_ticket']);
}
function cm_media_dispatch_guard(int $pid,array $input):void {
    cm_media_recheck($pid,$input);
    cm_require(cm_media_visible($pid)||!empty($input['hidden_ok']),'Товар или категория скрыты. Откройте карточку и подтвердите размещение вручную.');
    cm_require(empty($input['assets'])||!empty($input['media_ok']),'Заново подтвердите открытые ссылки для выбранных слайдов.');
}
function cm_media_selection(int $pid,array $v,bool $stage=false):array {
    $album=$v['album']??'gallery';
    cm_require(is_string($album)&&isset(CM_ALBUM[$album]),'Уточните состав фотографий.');
    $input=['album'=>$album,'media_scope'=>cm_media_scope($pid)];
    if(!empty($v['draft'])){
        $input['draft']=cm_int($v['draft'],1,2147483647);
        cm_card_version($pid,$input['draft']);
    }
    if($album==='gallery')return $input;
    $bundle=null;
    if(($v['slides_version']??'')==='bundle'){
        $ticket=$v['bundle_ticket']??null;
        cm_require(is_string($ticket)&&$ticket!=='','Обновите набор слайдов.');
        $bundle=cm_media_bundle_guard($pid,$ticket);
        $files=array_column(cm_media_checked($bundle),'filename','position');
        $draft=$bundle['draft'];$input['bundle_ticket']=$ticket;
        $indices=cm_media_indices($v['pick_bundle']??[]);
        cm_require(!array_diff($indices,$bundle['positions']),'Сверьте выбранные слайды с набором.');
    }else{
        $draft=cm_int($v['slides_version']??0,1,2147483647);
        $indices=cm_media_indices($v['pick_version'][$draft]??$v['include_slide']??[]);
    }
    $body=cm_card_version($pid,$draft);
    foreach($indices as $i)cm_require(isset($body['slides'][$i]),'Проверьте номера слайдов.');
    $input['slides_version']=$draft;
    if(!$stage)$input['include_slide']=array_fill_keys($indices,1);
    elseif($bundle)$input['assets']=array_map(fn($i)=>$files[$i],$indices);
    else $input['assets']=cm_media_stage($pid,$draft,$indices);
    return $input;
}
function cm_media_confirm(array &$job,array $v):void {
    cm_media_recheck($job['product'],$job['input']);
    if(!cm_media_visible($job['product'])){
        cm_require(($v['hidden_approved']??'')==='1','Товар или его категория скрыты на сайте. Подтвердите размещение в выбранном магазине.');
        $job['input']['hidden_ok']=true;
    }
    if(empty($job['input']['assets']))return;
    cm_require(($v['media_approved']??'')==='1','Подтвердите состав и создание открытых ссылок на изображения для площадки.');
    $job['input']['media_ok']=true;
}
