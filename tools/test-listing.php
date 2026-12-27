<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
$prior=$GLOBALS['CFG']['commerce'];
$staff=$GLOBALS['avtom_admin_user']??null;
$prev=$_SESSION['cm_preview']??null;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['id'=>1,'name'=>'Владелец','role'=>'owner'];
    $id=$GLOBALS['pid'];$p=cm_item($id);
    $cfg=&$GLOBALS['CFG']['commerce'];$cfg['network']=false;
    $wb=[
        ['subjectID'=>123,'charcID'=>101,'charcType'=>1,'name'=>'Модель','maxCount'=>2,'required'=>true],
        ['subjectID'=>123,'charcID'=>102,'charcType'=>4,'name'=>'Диаметр','unitName'=>'мм','required'=>true],
        ['subjectID'=>123,'charcID'=>103,'charcType'=>0,'name'=>'Служебное']
    ];
    $oz=[
        ['id'=>85,'name'=>'Бренд','type'=>'String','is_required'=>true,'dictionary_id'=>180],
        ['id'=>15,'name'=>'Линейка','type'=>'String','is_collection'=>true,'max_value_count'=>2],
        ['id'=>4191,'name'=>'Описание','type'=>'String','is_required'=>true],
        ['id'=>16,'name'=>'Количество','type'=>'Integer'],
    ];
    $ym=[
        ['id'=>405,'type'=>'NUMERIC','name'=>'Ширина','required'=>true,'unit'=>['defaultUnitId'=>2,'units'=>[['id'=>2,'name'=>'мм']]],'constraints'=>['minValue'=>1,'maxValue'=>300]],
        ['id'=>406,'type'=>'ENUM','name'=>'Модель','required'=>true,'multivalue'=>true,'values'=>[['id'=>4001,'value'=>'Модель A'],['id'=>4002,'value'=>'Модель B']]],
        ['id'=>407,'type'=>'TEXT','name'=>'Комплектация','constraints'=>['maxLength'=>4]],
        ['id'=>408,'type'=>'BOOLEAN','name'=>'С датчиком'],
    ];
    $cfg['http']=function($method,$url,$headers,$body)use(&$wb,&$oz,&$ym){
        if(str_ends_with($url,'/content/v2/object/charcs/123?locale=ru')){
            check($method==='GET'&&str_contains($url,'content-api.wildberries.ru'));
            return ['data'=>$wb,'error'=>false];
        }
        if(str_ends_with($url,'/v1/description-category/attribute')){
            check($method==='POST'&&$body['type_id']===350&&$body['description_category_id']===123);
            return ['result'=>$oz];
        }
        if(str_ends_with($url,'/v1/description-category/attribute/values/search')){
            check($body['attribute_id']===85&&$body['value']==='Тес'&&$body['type_id']===350);
            return ['result'=>[['id'=>501,'value'=>'Тестовый бренд']]];
        }
        if(str_contains($url,'/v2/category/123/parameters?businessId=')){
            check($method==='POST'&&!str_contains($url,'{business}'));
            return ['result'=>['categoryId'=>123,'parameters'=>$ym]];
        }
        throw new LogicException('Unexpected request');
    };
    $base=['task'=>'preview','shop'=>'0','price'=>'1260.50','length'=>'177','width'=>'50','height'=>'39','weight'=>'135',
        'barcode'=>'4600000000000','revision'=>0,'fields'=>'{}','title'=>'Заголовок для магазина','id'=>$id];
    $forms=[];
    foreach(['wb','ozon','ym'] as $m){
        $target="$m.0";$cfg['channels'][$target]['publish']=false;
        $map=cm_listing_map($id,$target);
        $v=$base+['market'=>$m,'destination'=>$target,'map_stamp'=>$map['mapStamp'],'item_stamp'=>cm_listing_source($id)];
        $action=['task'=>'listing_schema']+$v;
        reject(fn()=>cm_admin_action(['map_stamp'=>'other']+$action,'QA'));
        cm_admin_action($action,'QA');
        $schema=cm_listing_schema($map);
        check(!empty($schema['stamp'])&&$schema['checked']>0);
        $v['schema_stamp']=$schema['stamp'];
        reject(fn()=>cm_admin_action($v,'QA'));
        reject(fn()=>cm_admin_action(['market'=>'avito']+$base,'QA'));
        reject(fn()=>cm_admin_action(['map_stamp'=>'stale']+$v,'QA'));
        $forms[$m]=$v;
    }
    $v=$forms['wb'];$map=cm_listing_map($id,'wb.0');$schema=cm_listing_schema($map);
    check(count($schema['fields'])===2);
    check(cm_listing_prefill(['Диаметр'=>'20 мм'],$schema['fields'][102])==='20');
    check(cm_listing_prefill(['Диаметр'=>'20 см'],$schema['fields'][102])==='');
    check(cm_listing_prefill(['Диаметр'=>'20 мм','диаметр'=>'18 мм'],$schema['fields'][102])==='');
    $v['params']=[101=>"A\nB\nA",102=>'13,25'];
    $v['fields']='{"characteristics":[{"id":178,"value":["Сохранить"]},{"id":101,"value":["Заменить"]}]}';
    $preview=cm_admin_action($v,'QA');
    $row=$preview['payload'][0]['variants'][0];
    check($row['title']===$v['title']&&$row['dimensions']['length']===18&&$row['dimensions']['weightBrutto']===0.135);
    check($row['sizes'][0]['price']===1261&&$row['sizes'][0]['skus'][0]===$v['barcode']);
    check(array_column($row['characteristics'],'value','id')===[178=>['Сохранить'],101=>['A','B'],102=>13.25]);
    reject(fn()=>cm_admin_action(['task'=>'publish','token'=>$preview['token']],'QA'));
    foreach([[101=>"A\nB\nC",102=>'2'],[101=>'A',102=>'2 мм'],[101=>'A',102=>'3',401=>'5']] as $args)
        reject(fn()=>cm_admin_action(['params'=>$args]+$v,'QA'));
    reject(fn()=>cm_admin_action(['title'=>str_repeat('а',61)]+$v,'QA'));
    $save=['task'=>'listing_save']+$v;
    cm_admin_action($save,'QA');
    check(cm_listing_profile($id,'wb.0')['revision']===1&&cm_listing_profile($id,'ym.0')===null);
    reject(fn()=>cm_admin_action($save,'QA'));
    reject(fn()=>cm_publication($id,'wb',0,$preview['input']));
    $v['revision']=1;
    $next=cm_admin_action($v,'QA');
    q("UPDATE products SET description='Updated' WHERE id=?",[$id]);
    reject(fn()=>cm_publication($id,'wb',0,$next['input']));
    q('UPDATE products SET description=? WHERE id=?',[$p['description'],$id]);
    check(cm_publication($id,'wb',0,$next['input'])===$next['payload']);
    $wb[0]['name']='Марка';
    cm_listing_refresh($map,'QA');
    reject(fn()=>cm_publication($id,'wb',0,$next['input']));
    $stamp=cm_listing_schema($map)['stamp'];$wb[]=$wb[0];
    reject(fn()=>cm_listing_refresh($map,'QA'));
    check(cm_listing_schema($map)['stamp']===$stamp);
    $v=$forms['ozon']+['vat'=>'0','params'=>[85=>'Тес',15=>"Серия 1\nСерия 2",16=>'2']];
    $r=cm_admin_action(['search_option'=>85]+$v,'QA');
    check($r['options'][501]==='Тестовый бренд');
    $map=cm_listing_map($id,'ozon.0');$schema=cm_listing_schema($map);
    check(cm_listing_suggestions($map,$schema)[85][501]==='Тестовый бренд');
    reject(fn()=>cm_admin_action($v,'QA'));
    $v['params'][85]='501 — Тестовый бренд';$r=cm_admin_action($v,'QA');
    $o=$r['payload']['items'][0];$attrs=array_column($o['attributes'],'values','id');
    check($o['vat']==='0'&&$o['barcode']===$base['barcode']&&$o['depth']===177);
    check($attrs[4191][0]['value']===trim(strip_tags($p['description']))&&$attrs[85][0]['dictionary_value_id']===501);
    check(count($attrs[15])===2);
    reject(fn()=>cm_admin_action(['vat'=>'98']+$v,'QA'));
    reject(fn()=>cm_admin_action(['params'=>[85=>'501 — Другой']]+$v,'QA'));
    reject(fn()=>cm_admin_action(['params'=>[16=>'1.3']+$v['params']]+$v,'QA'));
    q('UPDATE cm_dictionary_option SET checked=1');
    reject(fn()=>cm_admin_action($v,'QA'));
    $v=$forms['ym']+['params'=>[405=>'22,5',406=>"4001 — Модель A\nМодель B",407=>'OK',408=>'false']];
    $r=cm_admin_action($v,'QA');$o=$r['payload']['offerMappings'][0]['offer'];
    check($o['weightDimensions']['length']===17.7&&$o['basicPrice']['value']===1260.5);
    check(count($o['parameterValues'])===5);
    check($o['parameterValues'][0]===['parameterId'=>405,'value'=>'22.5','unitId'=>2]);
    check($o['parameterValues'][1]['valueId']===4001&&$o['parameterValues'][2]['valueId']===4002);
    $opts=cm_admin_action(['search_option'=>406,'params'=>[406=>'модел']]+$v,'QA');
    check(count($opts['options'])===2);
    foreach([[405=>'0.2'],[405=>'310'],[406=>'Модель C'],[407=>'12345'],[408=>'0']] as $bad)
        reject(fn()=>cm_admin_action(['params'=>$bad+$v['params']]+$v,'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action($v,'QA'));
    reject(fn()=>cm_admin_action($save,'QA'));
}finally{
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$staff;
    $GLOBALS['CFG']['commerce']=$prior;
    $_SESSION['cm_preview']=$prev;
}
