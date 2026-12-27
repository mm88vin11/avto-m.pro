<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/studio.php';

function cm_facts(int $product):array {
    $p=cm_item($product);
    $facts=['Товар'=>$p['name'],'Артикул'=>$p['sku'],'Бренд'=>$p['brand'],'OEM'=>$p['oem'],'Комплектация'=>$p['kit']];
    foreach(q_all('SELECT a.name,a.unit,v.value_text,v.value_num FROM product_attrs v JOIN attributes a ON a.id=v.attribute_id WHERE v.product_id=? ORDER BY a.sort',[$product]) as $a){
        $value=trim((string)$a['value_text']);
        if($value==='')$value=trim((string)$a['value_num']);
        if($value!==''&&trim((string)($facts[$a['name']]??''))==='')$facts[$a['name']]=trim($value.' '.$a['unit']);
    }
    $fit=q_all('SELECT DISTINCT m.name||" "||v.name vehicle FROM compat c JOIN models v ON v.id=c.model_id JOIN makes m ON m.id=v.make_id WHERE c.product_id=? LIMIT 6',[$product]);
    if($fit)$facts['Совместимость']=implode(', ',array_column($fit,'vehicle'));
    return array_filter(array_map(fn($s)=>trim(strip_tags((string)$s)),$facts),'strlen');
}
function cm_pictures(int $id):array {
    return array_map(fn($p)=>site_url(img_url($p)),cm_media_gallery($id));
}
function cm_creative(int $product,bool $ai,int $count=6,array $options=[]):int {
    cm_int($count,5,7);
    $p=cm_item($product);$facts=cm_facts($product);$pictures=cm_pictures($product);
    $description=trim(strip_tags((string)$p['description']));
    $media_source=cm_media_source($product);
    $brand=cm_studio_option($options['branding']??'logo',CM_STUDIO_BRAND);
    $tone=cm_studio_option($options['palette']??'auto',['auto'=>'Авто']+CM_STUDIO_TONES);
    $choices=cm_studio_facts($facts);
    $n=min(count($choices),$count);$photos=min(7,count($pictures));
    $plan=[];$proposal='';$source='По данным товара';
    $vision=isset($options['vision']);$copy=isset($options['ai_text']);
    cm_require($ai||(!$vision&&!$copy),'Включите планирование с ИИ или снимите отметки передачи данных.');
    if($ai){
        $snapshot=cm_studio_fingerprint($product);
        if($vision||$copy)cm_require(is_string($options['studio_token']??null)&&hash_equals($snapshot,$options['studio_token']),
            'Данные товара изменились. Обновите страницу и проверьте состав отправки.');
        [$plan,$proposal]=cm_studio_plan($product,$choices,$n,$photos,$description,$vision,$copy,$snapshot);
        cm_require(hash_equals($snapshot,cm_studio_fingerprint($product)),'Товар изменился во время запроса. Проверьте данные заново.');
        $source=($vision?'ИИ по фото и фактам':'ИИ по фактам').' · '.count($plan).' из '.$n;
    }
    $slides=cm_studio_slides($choices,$n,$photos,$plan,$tone,$brand);
    return q_ins('cm_draft',['product'=>$product,'source'=>$source,'body'=>cm_json(compact('description','slides','pictures','facts','proposal','media_source')),'created'=>time()]);
}
function cm_publication(int $product,string $m,int $shop,array $extra):array {
    $p=cm_item($product);$cfg=cm_feed($m,$shop);
    $map=$cfg['categories'][$p['category_id']]??[];
    $images=cm_media_images($product,$extra);
    if(isset($extra['listing']))cm_listing_verify($product,$m,$shop,$extra['listing']);
    $name=cm_text($extra['title']??$p['name'],300);
    $sku=$p['sku'];$desc=trim(strip_tags((string)$p['description']));
    if(!empty($extra['draft'])){
        $b=cm_card_version($product,cm_int($extra['draft'],1,2147483647));
        $desc=cm_text(trim(strip_tags((string)$b['description'])),8000);
    }
    cm_require($desc!==''&&$p['brand']&&$p['category_id'],'Заполните описание, бренд и категорию в карточке.');
    $price=cm_cents($extra['price']??'');
    cm_require($price>0&&$images,'Укажите цену и загрузите хотя бы одно фото.');
    $fields=$extra['fields']??[];
    cm_require(is_array($fields)&&isset($map['category']),'Настройте соответствие категории в магазине.');
    $category=cm_int($map['category'],1,2147483647);
    $fields+=($map['defaults']??[]);
    $pack=$extra['package']??[];
    $barcode=$extra['barcode']??'';
    if($pack){
        cm_require(count($pack)===4,'Укажите длину, высоту, ширину и массу упаковки.');
        $dims=['length'=>$pack['length']/10,'width'=>$pack['width']/10,'height'=>$pack['height']/10];
        if($m==='wb')$fields['dimensions']=array_map(static fn($size)=>(int)ceil($size),$dims)+['weightBrutto'=>$pack['weight']/1000];
        if($m==='ym')$fields['weightDimensions']=$dims+['weight'=>$pack['weight']/1000];
        if($m==='ozon')$fields=['depth'=>$pack['length'],'width'=>$pack['width'],'height'=>$pack['height'],'weight'=>$pack['weight']]+$fields;
    }
    if($barcode!==''){
        cm_require(preg_match('/^\d{8,14}$/D',$barcode),'Сверьте штрихкод с упаковкой.');
        if($m==='wb'){
            cm_require(count($fields['sizes']??[])<=1,'В категории несколько размеров. Укажите штрихкоды каждого размера в расширенных настройках.');
            $fields['sizes']=[['skus'=>[$barcode]]+($fields['sizes'][0]??['techSize'=>'0'])];
        }
        if($m==='ozon')$fields['barcode']=$barcode;
        if($m==='ym')$fields['barcodes']=[$barcode];
    }
    if(!empty($extra['vat'])||($extra['vat']??null)==='0')$fields['vat']=$extra['vat'];
    if($m==='wb'){
        cm_require(mb_strlen($name)<=60&&isset($fields['dimensions'],$fields['sizes'],$fields['characteristics']),'WB требует название до 60 знаков, габариты, характеристики и размеры с баркодами.');
        $variant=['vendorCode'=>$sku,'title'=>$name,'description'=>$desc,'brand'=>$p['brand'],'dimensions'=>$fields['dimensions'],
            'characteristics'=>$fields['characteristics'],'sizes'=>$fields['sizes']];
        foreach($variant['sizes'] as &$size)$size['price']=(int)ceil($price/100);
        unset($size);
        return [[ 'subjectID'=>$category,'variants'=>[$variant] ]];
    }
    if($m==='ozon'){
        cm_require(isset($map['type'],$fields['attributes'],$fields['weight'],$fields['depth'],$fields['height'],$fields['width'],$fields['vat']),'Укажите тип Ozon, габариты, вес, НДС и характеристики.');
        $attrs=$fields['attributes'];
        if(!empty($extra['draft']))$attrs=array_values(array_filter($attrs,fn($a)=>(int)$a['id']!==4191));
        foreach([85=>$p['brand'],4191=>$desc] as $id=>$val){
            if(!in_array($id,array_column($attrs,'id'))) $attrs[]=['id'=>$id,'complex_id'=>0,'values'=>[['value'=>$val]]];
        }
        return ['items'=>[['offer_id'=>$sku,'name'=>$name,'description_category_id'=>$category,'type_id'=>(int)$map['type'],'images'=>$images,
            'price'=>cm_decimal($price),'currency_code'=>'RUB','attributes'=>$attrs,'dimension_unit'=>'mm','weight_unit'=>'g']+array_intersect_key($fields,array_flip(['barcode','weight','depth','width','height','vat']))]];
    }
    cm_require($m==='ym'&&isset($fields['weightDimensions']),'Укажите вес и габариты для Маркета.');
    $offer=['offerId'=>$sku,'name'=>$name,'description'=>$desc,'vendor'=>$p['brand'],'marketCategoryId'=>$category,'pictures'=>$images,
        'basicPrice'=>['value'=>$price/100,'currencyId'=>'RUR'],'weightDimensions'=>$fields['weightDimensions']]+array_intersect_key($fields,array_flip(['barcodes','parameterValues','manufacturerCountries']));
    return ['offerMappings'=>[['offer'=>$offer]]];
}
function cm_publish(array $job):void {
    ['market'=>$m,'shop'=>$s,'product'=>$id,'input'=>$input,'digest'=>$hash]=$job;
    $cfg=cm_feed($m,$s);
    cm_require(!empty($cfg['publish']),'Размещение в этом магазине отключено.');
    cm_media_dispatch_guard($id,$input);
    $data=cm_publication($id,$m,$s,$input);
    cm_require(hash_equals($hash,cm_publication_digest($id,$m,$input,$data)),'Карточка изменилась. Заново проверьте её перед отправкой.');
    $path=match($m){'wb'=>'/content/v2/cards/upload','ozon'=>'/v3/product/import','ym'=>'/v2/businesses/{business}/offer-mappings/update'};
    if($m==='wb'){
        $sku=cm_item($id)['sku'];
        cm_require(!cm_wb_lookup($s,$sku),'Карточка уже есть на WB. Добавление остановлено, чтобы исключить дубль.');
    }
    cm_media_release($id,$input);
    $r=cm_api($m,$s,'POST',$path,$data);
    if($m==='ozon')cm_require(!empty($r['result']['task_id']),'Ozon не вернул номер задания.');
    if($m==='ym')cm_require(($r['status']??'')==='OK'&&empty($r['results'][0]['errors'])&&empty($r['result']['results'][0]['errors']),'Проверьте соответствие категории Маркета.');
    if($m==='wb')cm_require(($r['error']??true)===false,'WB не подтвердил приём карточки.');
    cm_publication_record($job,'accepted','',(string)($r['result']['task_id']??''));
    if($m==='ozon')cm_queue('ozon_import',"ozon_import:$s:$hash",['product'=>$id,'market'=>'ozon','shop'=>$s,'digest'=>$hash,'sku'=>$data['items'][0]['offer_id']],60);
    if($m==='wb')cm_queue('wb_media',"media:$s:$hash",['product'=>$id,'shop'=>$s,'market'=>'wb','digest'=>$hash,'sku'=>$sku,
        'category'=>$data[0]['subjectID'],'images'=>cm_media_images($id,$input),'input'=>$input],90);
    cm_log('Принято API, ожидает проверки',"$m.$s / №$id ".($r['result']['task_id']??''));
}


function cm_lines(string $text,string $font,int $size,int $max):array {
    $line='';$lines=[];
    foreach(preg_split('/\s+/u',trim($text)) as $word){
        $trial=trim($line.' '.$word);
        if(imagettfbbox($size,0,$font,$trial)[2]<=$max){$line=$trial;continue;}
        if($line!=='')$lines[]=$line;
        $line='';
        foreach(mb_str_split($word) as $ch){
            if(imagettfbbox($size,0,$font,$line.$ch)[2]>$max){$lines[]=$line;$line='';}
            $line.=$ch;
        }
    }
    if($line!=='')$lines[]=$line;
    return $lines;
}
function cm_card_version(int $product,int $draft):array {
    $body=json_decode(q_val('SELECT body FROM cm_draft WHERE product=? AND id=?',[$product,$draft])?:'[]',true);
    cm_require(is_array($body)&&cm_media_current($product,$body),'Карточка или фотографии изменились. Соберите макеты заново.');
    return $body;
}
function cm_card_edit(int $product,int $draft,array $v,string $actor):int {
    return cm_tx(function()use($product,$draft,$v,$actor){
        $body=cm_studio_edit(cm_card_version($product,$draft),$v);
        cm_log('Правки макетов','Товар №'.$product.' · версия '.$draft,$actor);
        return q_ins('cm_draft',['product'=>$product,'source'=>'Правки из версии №'.$draft,'body'=>cm_json($body),'created'=>time()]);
    });
}
function cm_slide_photo(array $photos,array $slide,int $i,bool $localOnly=false):string {
    $index=$slide['photo']??($i%max(1,count($photos)));
    $ph=$photos[$index]??null;
    cm_require($ph,'Добавьте снимок товара или обновите выбор фотографий.');
    if($local=cm_media_photo_file($ph))return $local;
    cm_require($ph['ext']==='cdn','Исходный снимок недоступен. Проверьте галерею товара.');
    $cached=avito_photo_cache_path($ph);
    if(is_file($cached)&&!is_link($cached)&&filesize($cached)>0)return $cached;
    cm_require(!$localOnly&&cm_cfg('network')===true,'Снимка нет в локальном хранилище. Выберите другое фото или загрузите его в галерею.');
    $photo=avito_photo_file($ph['id'],avito_photo_version($ph));
    cm_require($photo,'Фотография недоступна. Проверьте галерею.');
    return $photo;
}
function cm_render_card(int $product,int $draft,int $i):never {
    $body=cm_card_version($product,$draft);
    cm_require(isset($body['slides'][$i]),'Откройте сохранённую версию макета.');
    $photos=cm_studio_gallery($product);
    $slide=$body['slides'][$i];
    $jpeg=cm_slide($slide,cm_slide_photo($photos,$slide,$i),$i+1,count($body['slides']));
    private_headers();header('Content-Type: image/jpeg');echo $jpeg;exit;
}
function cm_slide(array $slide,string $photo,int $index,int $total):string {
    return cm_studio_render($slide,$photo,$index,$total);
}
function cm_zip_slides(int $product,int $draft,string $file):void {
    $body=json_decode(q_val('SELECT body FROM cm_draft WHERE product=? AND id=?',[$product,$draft])?:'[]',true);
    cm_require($body&&$body['slides']&&$body['pictures'],'Добавьте фото товара в галерею и соберите макеты заново.');
    cm_require(cm_media_current($product,$body),'Данные изменились. Соберите слайды заново.');
    $photos=cm_studio_gallery($product);
    $zip=new ZipArchive();
    cm_require($zip->open($file,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Нет места для архива.');
    try{
        foreach($body['slides'] as $i=>$slide){
            $photo=cm_slide_photo($photos,$slide,$i);
            $zip->addFromString(sprintf('slide-%02d.jpg',$i+1),cm_slide($slide,$photo,$i+1,count($body['slides'])));
        }
    }finally{$zip->close();}
}
function cm_download_slides(int $product,int $draft):never {
    $file=tempnam(cfg('data_dir'),'slides');
    try{
        if(isset($_GET['bundle'])){
            cm_require(is_owner()&&is_string($_GET['bundle']),'Откройте набор в кабинете владельца.');
            $set=cm_media_bundle_guard($product,$_GET['bundle']);
            cm_require($set&&$set['draft']===$draft,'Набор изменился. Откройте текущую версию.');
            cm_media_bundle_zip($set,$file);
            cm_media_bundle_guard($product,$set['ticket']);
        }else cm_zip_slides($product,$draft,$file);
        private_headers();header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="AVTO-M-'.$product.'-slides.zip"');
        readfile($file);
    }finally{if(is_file($file))unlink($file);}
    exit;
}

function cm_wb_lookup(int $shop,string $sku):?array {
    $r=cm_api('wb',$shop,'POST','/content/v2/get/cards/list',['settings'=>['cursor'=>['limit'=>100],
        'filter'=>['textSearch'=>$sku,'withPhoto'=>-1,'allowedCategoriesOnly'=>false]]]);
    cm_require(is_array($r['cards']??null)&&count($r['cards'])<100,'WB не подтвердил однозначный поиск товара.');
    $cards=array_filter($r['cards'],fn($c)=>($c['vendorCode']??'')===$sku);
    cm_require(count($cards)<2,'WB вернул несколько вариантов. Проверьте артикул.');
    return $cards?reset($cards):null;
}
function cm_wb_media(array $job):bool {
    $s=$job['shop'];$id=$job['product'];
    $p=cm_item($id);
    cm_require(cm_feed('wb',$s)['publish']??false,'Публикация WB выключена.');
    cm_require($p['sku']===$job['sku']&&$job['images']===cm_media_images($id,$job['input']??[]),'Изменилась карточка или галерея. Сверьте фотографии.');
    $card=cm_wb_lookup($s,$p['sku']);
    if(!$card)throw new CmTransient('WB ещё не выдал номер карточки. Проверим позже.');
    cm_require(!empty($card['nmID'])&&(int)($card['subjectID']??0)===$job['category']&&mb_strtolower($card['brand']??'')===mb_strtolower($p['brand']),
        'Номер карточки получен, но категория или бренд не совпадают. Сверьте привязку.');
    if(!empty($card['photos'])){
        if(isset($job['digest']))cm_publication_record($job,'kept','Фотографии на WB уже есть. Сохранена галерея площадки.');
        return false;
    }
    cm_media_dispatch_guard($id,$job['input']??[]);
    $r=cm_api('wb',$s,'POST','/content/v3/media/save',['nmId'=>(int)$card['nmID'],'data'=>$job['images']]);
    cm_require(($r['error']??true)===false,'WB не подтвердил загрузку фотографий.');
    if(isset($job['digest']))cm_publication_record($job,'photos','WB принял фотографии. Проверьте модерацию.');
    return true;
}
