<?php
if(!defined('AVTOM'))exit;

const CM_LIST_FIELDS=['wb'=>'characteristics','ozon'=>'attributes','ym'=>'parameterValues'];
const CM_LIST_VAT=[''=>'Из настроек категории','0'=>'Без НДС','0.05'=>'5%','0.07'=>'7%','0.1'=>'10%','0.2'=>'20%','0.22'=>'22%'];

function cm_listing_id($v):int {
    cm_require((is_int($v)||is_string($v))&&preg_match('/^[1-9][0-9]{0,18}$/D',(string)$v)&&(string)(int)$v===(string)$v,
        'Площадка вернула некорректный номер характеристики. Запросите требования заново.');
    return (int)$v;
}
function cm_listing_channels():array {
    return array_filter(cm_channels_list(),fn($k)=>isset(CM_LIST_FIELDS[explode('.',$k)[0]]),ARRAY_FILTER_USE_KEY);
}
function cm_listing_map(int $product,string $channel):array {
    cm_require(isset(cm_listing_channels()[$channel]),'Выберите площадку и магазин.');
    [$m,$shop]=explode('.',$channel);$shop=(int)$shop;
    $p=cm_item($product);$cfg=cm_feed($m,$shop);$map=$cfg['categories'][$p['category_id']]??null;
    cm_require(isset($map['category']),'Укажите соответствие категории в настройках подключения.');
    $category=cm_listing_id($map['category']);
    $type=$m==='ozon'?cm_listing_id($map['type']??null):0;
    $scope=[$channel,$category,$type];
    $mapStamp=hash('sha256',cm_json([$p['id'],$p['category_id'],$p['sku'],$channel,$map]));
    $live=!empty($cfg['publish']);
    return compact('product','channel','scope','m','shop','category','type','map','mapStamp','live');
}
function cm_listing_clean_name($s):string {
    return preg_replace('/\s+/u',' ',trim(mb_strtolower((string)$s)));
}
function cm_listing_field(string $m,array $v):?array {
    $required=(bool)($v[$m==='ozon'?'is_required':'required']??false);
    if($m==='wb'&&($v['charcType']??null)===0)return null;
    $id=cm_listing_id($v[$m==='wb'?'charcID':'id']??null);
    $name=cm_text($v['name']??'',200);
    $unit='';$limit=1;$values=[];$custom=false;$complex=0;$rules=[];$unitId=null;$restricted=false;
    if($m==='wb'){
        $kind=match($v['charcType']??null){1=>'text',4=>'number',default=>'special'};
        $unit=cm_text($v['unitName']??'',70,true);
        if($kind==='text')$limit=max(1,min(100,(int)($v['maxCount']??0)?:100));
    }elseif($m==='ozon'){
        $kind=match(strtolower($v['type']??'')){
            'integer'=>'integer','decimal','float','number'=>'number','boolean'=>'boolean','string','text'=>'text',default=>'special'
        };
        if(!empty($v['dictionary_id']))$kind='dictionary';
        if(!empty($v['is_collection']))$limit=max(1,min(100,(int)($v['max_value_count']??0)?:100));
        $complex=(int)($v['attribute_complex_id']??0);
        if($complex>0)$kind='special';
        if($id===4191)$kind='description';
    }else{
        $kind=match($v['type']??null){'NUMERIC'=>'number','BOOLEAN'=>'boolean','TEXT'=>'text','ENUM'=>'enum',default=>'special'};
        if(!empty($v['multivalue']))$limit=100;
        $custom=!empty($v['allowCustomValues']);
        $rules=array_intersect_key($v['constraints']??[],array_flip(['minValue','maxValue','maxLength']));
        $restricted=!empty($v['valueRestrictions']);
        $unitId=$v['unit']['defaultUnitId']??null;
        if($unitId!==null){
            $unitId=cm_listing_id($unitId);
            foreach($v['unit']['units']??[] as $entry)if(($entry['id']??null)===$unitId)$unit=cm_text($entry['name'],70,true);
        }
        foreach($v['values']??[] as $item){
            $option=cm_listing_id($item['id']??null);
            $values[$option]=cm_text($item['value']??'',1000);
        }
    }
    return compact('id','name','kind','unit','unitId','limit','values','complex','rules','custom','required','restricted');
}
function cm_listing_refresh(array $map,string $actor):array {
    ['category'=>$cat,'type'=>$type,'m'=>$m,'shop'=>$shop]=$map;
    $response=match($m){
        'wb'=>cm_api($m,$shop,'GET',"/content/v2/object/charcs/$cat?locale=ru"),
        'ym'=>cm_api($m,$shop,'POST',"/v2/category/$cat/parameters?businessId={business}"),
        'ozon'=>cm_api($m,$shop,'POST','/v1/description-category/attribute',['description_category_id'=>$cat,'type_id'=>$type,'language'=>'DEFAULT'])
    };
    if($m==='ym')cm_require((int)($response['result']['categoryId']??0)===$cat,'Маркет вернул параметры другой категории. Сверьте настройки.');
    $list=match($m){'wb'=>$response['data']??null,'ym'=>$response['result']['parameters']??null,'ozon'=>$response['result']??null};
    cm_require(is_array($list)&&array_is_list($list)&&count($list)>0&&count($list)<=750,'Площадка не вернула список требований. Прежние данные сохранены.');
    $fields=[];
    foreach($list as $item){
        cm_require(is_array($item)&&($m!=='wb'||(int)($item['subjectID']??$cat)===$cat),'Проверьте категорию площадки в настройках.');
        $field=cm_listing_field($m,$item);if(!$field)continue;
        cm_require(!isset($fields[$field['id']]),'Площадка вернула два описания одной характеристики. Обновите требования позже.');
        $fields[$field['id']]=$field;
    }
    cm_require($fields,'Нет доступных характеристик категории. Проверьте её номер.');
    ksort($fields,SORT_NUMERIC);
    $json=cm_json($fields);$stamp=hash('sha256',$json);
    cm_tx(function()use($map,$stamp,$json,$actor,$cat){
        $again=cm_listing_map($map['product'],$map['channel']);
        cm_require($again['mapStamp']===$map['mapStamp'],'Категория изменилась. Откройте размещение заново.');
        q('INSERT INTO cm_category_schema(channel,category,type_id,fingerprint,fields,checked) VALUES(?,?,?,?,?,?)
           ON CONFLICT(channel,category,type_id) DO UPDATE SET fields=excluded.fields, fingerprint=excluded.fingerprint, checked=excluded.checked',
            [...$map['scope'],$stamp,$json,time()]);
        q('DELETE FROM cm_dictionary_option WHERE channel=? AND category=? AND type_id=? AND schema_stamp<>?',[...$map['scope'],$stamp]);
        cm_log('Обновлены требования категории',$map['channel'].' · №'.$cat,$actor);
    });
    return ['fields'=>$fields,'stamp'=>$stamp];
}
function cm_listing_schema(array $map):array {
    $r=q_one('SELECT * FROM cm_category_schema WHERE channel=? AND category=? AND type_id=?',$map['scope']);
    return $r?['fields'=>json_decode($r['fields'],true,24,JSON_THROW_ON_ERROR),'stamp'=>$r['fingerprint'],'checked'=>$r['checked']]:['fields'=>[],'stamp'=>'','checked'=>null];
}
function cm_listing_options(array $map,array $schema,int $attribute,string $search):array {
    cm_require($map['m']==='ozon'&&($schema['fields'][$attribute]['kind']??'')==='dictionary','Выберите характеристику со справочником Ozon.');
    $q=cm_text($search,100);
    cm_require(mb_strlen($q)>=2,'Введите два знака или больше.');
    $reply=cm_api('ozon',$map['shop'],'POST','/v1/description-category/attribute/values/search',[
        'description_category_id'=>$map['category'],'type_id'=>$map['type'],'attribute_id'=>$attribute,'limit'=>50,'value'=>$q
    ]);
    $list=$reply['result']??[];
    cm_require(is_array($list)&&array_is_list($list)&&count($list)<=50,'Ozon не вернул справочник. Повторите поиск.');
    $options=[];
    foreach($list as $entry){
        $vid=cm_listing_id($entry['id']??null);
        $options[$vid]=cm_text($entry['value']??'',1000);
    }
    cm_tx(function()use($map,$schema,$options,$attribute){
        cm_require(cm_listing_schema($map)['stamp']===$schema['stamp'],'Изменились требования категории. Загрузите форму повторно.');
        foreach($options as $id=>$label)q('INSERT OR REPLACE INTO cm_dictionary_option(channel,category,type_id,attribute,value_id,value,schema_stamp,checked)
            VALUES(?,?,?,?,?,?,?,?)',[...$map['scope'],$attribute,$id,$label,$schema['stamp'],time()]);
        q('DELETE FROM cm_dictionary_option WHERE rowid IN (SELECT rowid FROM cm_dictionary_option WHERE checked<? LIMIT 500)',[time()-30*86400]);
    });
    return $options;
}

/** Blank input means keep the exact category default if present. A supplied field replaces that ID alone. */
function cm_listing_attr_key(string $market,array $value):int {
    return cm_listing_id($value[$market==='ym'?'parameterId':'id']??null);
}
function cm_listing_option_list(array $map,array $schema,int $attribute):array {
    return array_column(q_all('SELECT value_id,value FROM cm_dictionary_option WHERE channel=? AND category=? AND type_id=? AND attribute=?
        AND schema_stamp=? AND checked>=? ORDER BY checked DESC,value LIMIT 200',
        [...$map['scope'],$attribute,$schema['stamp'],time()-30*86400]),'value','value_id');
}
function cm_listing_values(array $map,array $schema,array $field,string $txt):array {
    $name=$field['name'];$values=[];$kind=$field['kind'];$id=$field['id'];
    $lines=$field['limit']===1?[trim($txt)]:preg_split('/\R/u',$txt);
    $choices=$kind==='dictionary'?cm_listing_option_list($map,$schema,$id):$field['values'];
    $seen=[];
    foreach($lines as $line){
        $line=trim($line);if($line==='')continue;
        $value=cm_text($line,2000);$choice=null;
        if($kind==='number'||$kind==='integer'){
            $value=str_replace(',','.',$value);
            cm_require(preg_match($kind==='integer'?'/^-?\d{1,14}$/D':'/^-?\d{1,14}(?:\.\d{1,8})?$/D',$value),"«{$name}» — укажите число без единиц измерения.");
            if(isset($field['rules']['minValue']))cm_require($value>=$field['rules']['minValue'],"«{$name}» меньше допустимого значения.");
            if(isset($field['rules']['maxValue']))cm_require($value<=$field['rules']['maxValue'],"«{$name}» больше допустимого значения.");
        }elseif($kind==='boolean'){
            cm_require(in_array($value,['true','false'],true),"«{$name}» — выберите да или нет.");
        }elseif($kind==='dictionary'||$kind==='enum'){
            if(preg_match('/^([1-9]\d{0,18}) — (.+)$/uD',$value,$matches)){
                $choice=cm_listing_id($matches[1]);
                if($kind==='dictionary'&&!isset($choices[$choice])){
                    // A saved choice remains valid after paging through a large dictionary.
                    $choices[$choice]=q_val('SELECT value FROM cm_dictionary_option WHERE channel=? AND category=? AND type_id=? AND attribute=? AND value_id=?
                        AND schema_stamp=? AND checked>=?',[...$map['scope'],$id,$choice,$schema['stamp'],time()-30*86400]);
                }
                cm_require(isset($choices[$choice])&&$choices[$choice]===$matches[2],"«{$name}» — повторите поиск и выберите точное значение.");
                $value=$choices[$choice];
            }else{
                $found=array_keys($choices,$value,true);
                if(count($found)===1)$choice=$found[0];
                else cm_require(!$found&&$field['custom'],"«{$name}» — выберите значение из справочника площадки.");
            }
        }else cm_require($kind==='text',"«{$name}» требует расширенных настроек категории.");
        if(!empty($field['rules']['maxLength']))cm_require(mb_strlen($value)<=$field['rules']['maxLength'],"Сократите значение «{$name}».");
        $key=$choice===null?'v:'.$value:'id:'.$choice;
        if(isset($seen[$key]))continue;
        $seen[$key]=true;
        $values[]=compact('value','choice');
    }
    cm_require(count($values)>0&&count($values)<=$field['limit'],"«{$name}» — проверьте число значений. Максимум ".$field['limit'].'.');
    return $values;
}
function cm_listing_wire(string $m,array $f,array $values):array {
    $id=$f['id'];
    if($m==='wb'){
        $value=$f['kind']==='number'?$values[0]['value']+0:array_column($values,'value');
        return [compact('id','value')];
    }
    if($m==='ozon'){
        $pack=[];
        foreach($values as $entry){
            $row=['value'=>$entry['value']];
            if($entry['choice']!==null)$row['dictionary_value_id']=$entry['choice'];
            $pack[]=$row;
        }
        return [['id'=>$id,'complex_id'=>$f['complex'],'values'=>$pack]];
    }
    $out=[];
    foreach($values as $entry){
        $row=['parameterId'=>$id,'value'=>$entry['value']];
        if($entry['choice']!==null)$row['valueId']=$entry['choice'];
        if($f['unitId']!==null)$row['unitId']=$f['unitId'];
        $out[]=$row;
    }
    return $out;
}
function cm_listing_fields(array $map,array $schema,array $form,array $expert=[]):array {
    $m=$map['m'];$key=CM_LIST_FIELDS[$m];$merged=$expert+($map['map']['defaults']??[]);
    $base=$merged[$key]??[];$rows=[];$missing=[];
    cm_require(is_array($base)&&array_is_list($base),'Проверьте список характеристик в настройках категории.');
    foreach($base as $old){
        cm_require(is_array($old),'Проверьте формат характеристики категории.');
        $rows[cm_listing_attr_key($m,$old)][]=$old;
    }
    foreach($form as $id=>$raw)cm_require(isset($schema['fields'][$id])&&is_string($raw),'Требования обновились. Заново выберите характеристики.');
    foreach($schema['fields'] as $id=>$field){
        if($field['kind']==='description')continue;
        $input=trim($form[$id]??'');
        if($input!==''){
            $values=cm_listing_values($map,$schema,$field,$input);
            $rows[$id]=cm_listing_wire($m,$field,$values);
        }
        if(!$field['required']||isset($rows[$id]))continue;
        if($m==='ozon'&&$id===85&&$field['kind']==='text')continue;
        $missing[]=$field['name'];
    }
    cm_require(!$missing,'Заполните обязательные поля — '.implode(', ',array_slice($missing,0,5)).
        (count($missing)>5?' и ещё '.(count($missing)-5):'').'.');
    $merged[$key]=array_merge(...array_values($rows));
    return $merged;
}
function cm_listing_profile(int $id,string $channel):?array {
    $row=q_one('SELECT * FROM cm_listing WHERE product=? AND channel=?',[$id,$channel]);
    if(!$row)return null;
    $row['data']=json_decode($row['data'],true,24,JSON_THROW_ON_ERROR);
    return $row;
}
function cm_listing_form_data(array $v):array {
    $keys=['title','price','length','width','height','weight','barcode','vat','fields'];
    $data=[];
    foreach($keys as $k)if(array_key_exists($k,$v)){
        $limit=match($k){'title'=>300,'fields'=>24000,default=>36};
        $data[$k]=cm_text($v[$k],$limit,true);
    }
    $data['params']=[];
    cm_require(is_array($v['params']??[]),'Проверьте перечень характеристик.');
    foreach($v['params']??[] as $id=>$text){
        $value=cm_text($text,8000,true);
        if($value!=='')$data['params'][cm_listing_id($id)]=$value;
    }
    cm_require(strlen(cm_json($data))<200000,'Слишком много текста. Сократите значения параметров.');
    return $data;
}
function cm_listing_source(int $pid):string {
    $p=cm_item($pid);
    return hash('sha256',cm_json([cm_facts($pid),$p['description'],$p['category_id'],cm_pictures($pid)]));
}
function cm_listing_check(array $map,array $schema,array $v):void {
    cm_require(isset($v['map_stamp'],$v['schema_stamp'],$v['item_stamp'])&&$map['mapStamp']===$v['map_stamp']&&
        $v['schema_stamp']===$schema['stamp']&&$v['item_stamp']===cm_listing_source($map['product']),
        'Товар или требования изменились. Обновите форму и проверьте данные этого товара.');
}
function cm_listing_save(array $v,string $actor):array {
    return cm_tx(function()use($v,$actor){
        $pid=cm_listing_id($v['id']??0);$channel=cm_text($v['destination']??'',35);
        $map=cm_listing_map($pid,$channel);$schema=cm_listing_schema($map);
        cm_listing_check($map,$schema,$v);
        $profile=cm_listing_profile($pid,$channel);
        $revision=cm_int($v['revision']??-1,0,2147483647);
        cm_require($revision===($profile['revision']??0),'Сотрудник уже изменил этот черновик. Обновите страницу и сверьте условия.');
        $data=cm_listing_form_data($v);
        $data['source']=$v['item_stamp'];
        $fields=['map_stamp'=>$map['mapStamp'],'stamp'=>$schema['stamp'],'revision'=>$revision+1,'actor'=>$actor,'data'=>cm_json($data)];
        if(!$profile)$id=q_ins('cm_listing',$fields+['product'=>$pid,'channel'=>$channel,'updated'=>time()]);
        else{$id=$profile['id'];q_upd('cm_listing',$fields+['updated'=>time()],$id);}
        q_ins('cm_listing_revision',$fields+['listing'=>$id,'created'=>time()]);
        cm_log('Черновик размещения',$channel.' · товар №'.$pid.' · версия '.($revision+1),$actor);
        return ['text'=>'Условия для выбранного магазина сохранены. На площадку ничего не отправлено.'];
    });
}
function cm_listing_action(array $v,string $actor):array {
    cm_require(is_owner(),'Управлять размещениями может владелец.');
    if($v['task']==='listing_save')return cm_listing_save($v,$actor);
    $map=cm_listing_map(cm_listing_id($v['id']??0),cm_text($v['destination']??'',35));
    cm_require($map['mapStamp']===($v['map_stamp']??''),'Выберите категорию заново.');
    if($v['task']==='listing_schema'){
        $r=cm_listing_refresh($map,$actor);
        return ['text'=>'Получены характеристики · '.count($r['fields']).'. Проверьте обязательные поля.'];
    }
    cm_require($v['task']==='listing_options','Выберите действие.');
    $attribute=cm_listing_id($v['attribute']??null);$schema=cm_listing_schema($map);
    cm_require(($v['schema_stamp']??null)===$schema['stamp'],'Требования изменились. Откройте форму повторно.');
    $term=cm_text($v['term']??'',100);
    $field=$schema['fields'][$attribute]??[];
    if(($field['kind']??null)==='enum'){
        $options=[];
        foreach($field['values'] as $key=>$label){
            if(mb_stripos($label,$term)!==false)$options[$key]=$label;
            if(count($options)===50)break;
        }
    }else $options=cm_listing_options($map,$schema,$attribute,$term);
    return ['options'=>$options,'attribute'=>$attribute];
}

function cm_listing_prepare(int $pid,string $m,int $shop,array $v,array $expert):array {
    $map=cm_listing_map($pid,"$m.$shop");
    $schema=cm_listing_schema($map);
    if(!isset($v['destination'])){
        cm_require(!$schema['fields'],'Откройте форму размещения для выбранной площадки и заполните характеристики.');
        return ['fields'=>$expert];
    }
    cm_require($v['destination']===$map['channel'],'Магазин изменился. Проверьте назначение.');
    cm_listing_check($map,$schema,$v);
    $current=cm_listing_profile($pid,$map['channel']);
    cm_require(($current['revision']??0)===cm_int($v['revision']??-1,0,2147483647),'Появилась новая версия условий размещения. Откройте её и сверьте значения.');
    $title=cm_text($v['title']??cm_item($pid)['name'],$m==='wb'?60:($m==='ozon'?200:256));
    cm_require(is_array($v['params']??[]),'Проверьте форму параметров.');
    $prepared=cm_listing_fields($map,$schema,$v['params']??[],$expert);
    $guard=['map'=>$map['mapStamp'],'schema'=>$schema['stamp'],'item'=>$v['item_stamp'],'revision'=>$current['revision']??0];
    if(($v['vat']??'')!=='')cm_require(isset(CM_LIST_VAT[$v['vat']]),'Выберите ставку НДС.');
    return ['fields'=>$prepared,'listing'=>$guard,'title'=>$title];
}
function cm_listing_verify(int $pid,string $m,int $shop,array $guard):void {
    $map=cm_listing_map($pid,"$m.$shop");
    cm_require($guard['map']===$map['mapStamp']&&$guard['schema']===cm_listing_schema($map)['stamp']&&$guard['item']===cm_listing_source($pid),
        'После проверки изменились данные этого товара или требования категории. Проверьте карточку ещё раз.');
    cm_require((cm_listing_profile($pid,$map['channel'])['revision']??0)===$guard['revision'],
        'Условия этой карточки уже изменены. Перед отправкой откройте последнюю версию.');
}
function cm_listing_prefill(array $facts,array $field):string {
    if(!in_array($field['kind'],['integer','number','text','enum'],true))return '';
    $possibilities=[];
    foreach($facts as $name=>$value)if(cm_listing_clean_name($field['name'])===cm_listing_clean_name($name))$possibilities[]=$value;
    if(count($possibilities)!==1)return '';
    $value=trim($possibilities[0]);
    if($field['kind']==='enum'){
        $matches=array_keys($field['values'],$value,true);
        return count($matches)===1?$matches[0].' — '.$value:'';
    }
    if(in_array($field['kind'],['number','integer'],true)){
        $unit=$field['unit'];
        if($unit!==''){
            if(!str_ends_with($value,' '.$unit))return '';
            $value=trim(substr($value,0,-strlen($unit)));
        }
        return preg_match($field['kind']==='integer'?'/^-?\d+$/D':'/^-?\d+(?:[.,]\d+)?$/D',$value)?$value:'';
    }
    if(mb_strlen($value)>min(2000,(int)($field['rules']['maxLength']??2000))||str_contains($value,"\n"))return '';
    return $value;
}
function cm_listing_default_ids(array $map,array $form):array {
    $key=CM_LIST_FIELDS[$map['m']];$raw=json_decode($form['fields']??'{}',true)?:[];
    $values=$raw[$key]??$map['map']['defaults'][$key]??[];
    $ids=[];
    if(is_array($values))foreach($values as $row){
        if(!is_array($row))continue;
        try{$ids[cm_listing_attr_key($map['m'],$row)]=true;}catch(DomainException){}
    }
    return $ids;
}
function cm_listing_suggestions(array $map,array $schema):array {
    if($map['m']!=='ozon'||!$schema['stamp'])return [];
    $rows=q_all('SELECT attribute,value_id,value FROM cm_dictionary_option WHERE channel=? AND category=? AND type_id=?
        AND schema_stamp=? AND checked>=? ORDER BY checked DESC,attribute,value LIMIT 600',
        [...$map['scope'],$schema['stamp'],time()-30*86400]);
    $options=[];
    foreach($rows as $row){
        $id=$row['attribute'];
        if(count($options[$id]??[])<30)$options[$id][$row['value_id']]=$row['value'];
    }
    return $options;
}
