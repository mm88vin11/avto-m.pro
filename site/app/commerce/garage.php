<?php
if(!defined('AVTOM'))exit;

/** A garage record belongs to a customer. Free-form engine codes must not turn into volumes. */
function cm_garage_names():array {
    $names=[];
    foreach(q("SELECT m.id, mk.name||' '||m.name AS label FROM models m JOIN makes mk ON mk.id=m.make_id ORDER BY mk.name,m.name") as $m){
        $key=mb_strtolower(trim($m['label']));
        $names[$key]=array_key_exists($key,$names)?null:$m;
    }
    return array_filter($names);
}
function cm_garage_record(int $cid,int $id):array {
    $car=q_one('SELECT * FROM cm_car WHERE customer=? AND id=?',[$cid,$id]);
    cm_require($cid>0&&$car,'Автомобиль не найден. Вернитесь в гараж и откройте нужную запись.');
    return $car;
}
function cm_garage_reference(array $q):array {
    $params=[];
    foreach(['make','model','year','engine','body'] as $k){
        if(!isset($q[$k])||!is_string($q[$k])||trim($q[$k])==='')continue;
        $v=trim($q[$k]);
        if(in_array($k,['make','model'],true)&&!preg_match('/^[a-z0-9-]{1,150}$/D',$v))return [];
        if($k==='year'&&(!preg_match('/^\d{4}$/D',$v)||(int)$v<1900||(int)$v>(int)date('Y')+1))continue;
        if(mb_strlen($v)>150||preg_match('/[\x00-\x1f]/',$v))return [];
        $params[$k]=$v;
    }
    return isset($params['make'],$params['model'])?$params:[];
}
function cm_garage_prefill(array $q):array {
    $src=cm_garage_reference($q);
    if(!$src)return [];
    $model=q_one("SELECT m.id, mk.name||' '||m.name AS label FROM models m JOIN makes mk ON mk.id=m.make_id WHERE mk.slug=? AND m.slug=?",
        [$src['make'],$src['model']]);
    cm_require($model,'Модель больше не найдена. Укажите её вручную.');
    return ['model'=>$model['label'],'model_id'=>$model['id']]+array_intersect_key($src,array_flip(['year','body','engine']));
}
function cm_garage_volume(string $engine):string {
    if(!preg_match('/^(\d{1,2}(?:[.,]\d{1,2})?)\s*(?:л\.?|l)?$/iuD',trim($engine),$m))return '';
    $v=str_replace(',','.',$m[1]);
    return (float)$v>0&&(float)$v<=25?$v:'';
}
function cm_garage_destination(int $cid,int $id):string {
    $car=cm_garage_record($cid,$id);
    $m=q_one("SELECT mk.slug AS make,m.slug AS model, mk.name||' '||m.name AS label FROM models m JOIN makes mk ON mk.id=m.make_id WHERE m.id=?",[$car['model_id']]);
    cm_require($m&&mb_strtolower($m['label'])===mb_strtolower($car['model']),'Сверьте название автомобиля с каталогом. Откройте «Изменить» и выберите модель из подсказок.');
    cm_require(car_tree_find($m['make'],$m['model']),'Для этой модели пока нет опубликованных деталей. Уточните подбор у продавца.');
    $params=['make'=>$m['make'],'model'=>$m['model'],'year'=>$car['year']];
    if($car['body']!=='')$params['body']=$car['body'];
    if($v=cm_garage_volume($car['engine']))$params['engine']=$v;
    return '/catalog?'.http_build_query($params);
}
function cm_garage_action(int $cid,string $op,array $in):string {
    cm_require($cid>0&&in_array($op,['car','removeCar','chooseCar'],true),'Войдите и выберите действие в гараже.');
    $id=cm_int($in['id']??0,$op==='car'?0:1,2147483647);
    return cm_tx(function()use($cid,$op,$in,$id){
        $old=null;
        if($id){
            $old=cm_garage_record($cid,$id);
            cm_require(cm_int($in['revision']??0,0,999999999999)===$old['revision'],'Гараж изменился в другом окне. Откройте автомобиль заново.');
        }
        if($op==='removeCar'){
            q('DELETE FROM cm_car WHERE customer=? AND id=?',[$cid,$id]);
            if($old['chosen'])q('UPDATE cm_car SET chosen=1,revision=revision+1 WHERE id=(SELECT MAX(id) FROM cm_car WHERE customer=?)',[$cid]);
            return 'Автомобиль удалён из гаража.';
        }
        if($op==='chooseCar'){
            q('UPDATE cm_car SET chosen=0,revision=revision+1 WHERE customer=? AND chosen=1',[$cid]);
            q('UPDATE cm_car SET chosen=1,revision=revision+1 WHERE id=? AND customer=?',[$id,$cid]);
            return 'Теперь этот автомобиль будет первым в гараже.';
        }
        $model=cm_text($in['model']??'',100);
        $engine=cm_text($in['engine']??'',100,true);
        $body=cm_text($in['body']??'',40,true);
        $year=cm_int($in['year']??'',1900,(int)date('Y')+1);
        cm_require(!preg_match('/[\r\n\t]/',$model.$engine.$body),'Проверьте название, двигатель и кузов.');
        $catalog=cm_garage_names()[mb_strtolower($model)]??null;
        $model=$catalog['label']??$model;
        $data=compact('model','engine','year','body')+['model_id'=>$catalog['id']??null];
        foreach(q_all('SELECT id,model,body,engine FROM cm_car WHERE customer=? AND year=? AND id<>?',[$cid,$year,$id]) as $record){
            if(mb_strtolower($record['model'])!==mb_strtolower($model)||mb_strtolower($record['body'])!==mb_strtolower($body))continue;
            $a=cm_garage_volume($record['engine']);$b=cm_garage_volume($engine);
            $same=$a!==''&&$b!==''?(float)$a===(float)$b:mb_strtolower($record['engine'])===mb_strtolower($engine);
            cm_require(!$same,'Такой автомобиль уже есть в гараже. Можно изменить существующую запись.');
        }
        if($id){
            q_upd('cm_car',$data+['revision'=>$old['revision']+1],$id);
            return 'Данные автомобиля обновлены.';
        }
        $total=q_one('SELECT count(*) n,COALESCE(sum(chosen),0) pri FROM cm_car WHERE customer=?',[$cid]);
        cm_require($total['n']<100,'В гараже уже 100 автомобилей. Удалите устаревшие записи.');
        q_ins('cm_car',$data+['customer'=>$cid,'chosen'=>$total['pri']?0:1,'revision'=>random_int(10000,2147483647)]);
        return 'Автомобиль добавлен в гараж.';
    });
}
