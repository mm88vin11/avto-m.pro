<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
$prior=$GLOBALS['CFG']['commerce'];
$staff=$GLOBALS['avtom_admin_user']??null;
$preview=$_SESSION['cm_preview']??null;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'QA','id'=>1];
    $id=$GLOBALS['pid'];$product=cm_item($id);
    $gallery=cm_pictures($id);
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg['network']=false;
    $v=['task'=>'preview','market'=>'ozon','shop'=>'0','id'=>$id,'price'=>'874.11','length'=>'160',
        'width'=>'55','height'=>'34','weight'=>'320','vat'=>'0','album'=>'mixed','include_slide'=>[0=>1,2=>1]];
    $v['slides_version']=cm_creative($id,false,5);
    reject(fn()=>cm_media_stage($id,$v['slides_version'],[]));
    reject(fn()=>cm_media_stage($id,$v['slides_version'],[6]));
    reject(fn()=>cm_media_stage($id,$v['slides_version'],[0,0]));
    reject(fn()=>cm_media_path('../test.jpg'));
    $prev=cm_admin_action($v,'Редактор');
    $img=$prev['images'];$files=$prev['input']['assets'];
    check($img[0]===$gallery[0]&&count($files)===2&&str_ends_with($img[1],$files[0])&&str_ends_with($img[2],$files[1]));
    check($prev['payload']['items'][0]['images']===$img);
    foreach($files as $name){
        check(!is_file(cm_media_path($name,true)));
        check(getimagesize(cm_media_path($name))[1]===1440);
    }
    $again=cm_admin_action($v,'Редактор');
    check($prev['images']===$again['images']);
    reject(fn()=>cm_admin_action(['task'=>'publish','token'=>$prev['token']],'Менеджер'));
    $command=['task'=>'publish','token'=>$again['token']];
    reject(fn()=>cm_admin_action($command,'QA'));
    $command['media_approved']='1';
    $pending=$_SESSION['cm_preview'];
    $before=cm_item($id);
    q_upd('products',['name'=>'Другая деталь'],$id);
    reject(fn()=>cm_admin_action($command,'Менеджер'));
    q_upd('products',['name'=>$before['name']],$id);
    cm_admin_action($command,'Менеджер');
    $_SESSION['cm_preview']=$pending;
    reject(fn()=>cm_admin_action($command,'Менеджер'));
    $uniq='publish:ozon:0:'.$pending['digest'];
    $job=q_one('SELECT * FROM cm_job WHERE uniq=?',[$uniq]);
    check($job['state']==='pending'&&q_val('SELECT count(*) FROM cm_job WHERE uniq=?',[$uniq])===1);
    $state=fn()=>q_val('SELECT state FROM cm_publication WHERE digest=?',[$pending['digest']]);
    check($state()==='queued');
    $cfg['http']=function($verb,$url,$headers,$body)use($img){
        check(str_ends_with($url,'/v3/product/import')&&$body['items'][0]['images']===$img);
        foreach(array_slice($img,1,2) as $url)check(is_file(cm_media_path(basename($url),true)));
        return ['result'=>['task_id'=>324]];
    };
    cm_job($job);
    check($state()==='accepted'&&cm_pictures($id)===$gallery&&cm_item($id)['description']===$before['description']);
    $ack=q_one('SELECT * FROM cm_job WHERE uniq=?',['ozon_import:0:'.$pending['digest']]);
    $sku=$product['sku'];$status='pending';
    $cfg['http']=function($verb,$url,$headers,$body)use(&$status,&$sku){
        check(str_ends_with($url,'/v1/product/import/info')&&$body===['task_id'=>324]);
        return ['result'=>['items'=>[['offer_id'=>$sku,'status'=>$status,'errors'=>[]]]]];
    };
    reject(fn()=>cm_job($ack));check($state()==='processing');
    $status='imported';$sku.='-x';
    reject(fn()=>cm_job($ack));
    $sku=$product['sku'];
    check(cm_job($ack)&&$state()==='imported'&&!cm_job($ack));
    $v['market']='wb';$v['album']='slides';$v['barcode']='4600000000000';
    $a=cm_admin_action($v,'QA');$digest=$_SESSION['cm_preview']['digest'];
    check(count($a['images'])===2);
    unset($v['include_slide'][0]);
    $b=cm_admin_action($v,'QA');
    check(count($b['images'])===1&&$digest!==$_SESSION['cm_preview']['digest'],'WB covers picture list in review');
    $v['market']='ym';$y=cm_admin_action($v,'QA');
    check($y['payload']['offerMappings'][0]['offer']['pictures']===$y['images']);
    $other=cm_creative($id,false,6);
    reject(fn()=>cm_media_images($id,['slides_version'=>$other]+$prev['input']));
    $unused=cm_media_stage($id,$other,[1])[0];
    q('UPDATE cm_media_asset SET created=0');
    cm_media_clean();
    check(!is_file(cm_media_path($unused))&&!q_val('SELECT 1 FROM cm_media_asset WHERE filename=?',[$unused]));
    check(is_file(cm_media_path($files[0],true)));
    check(cm_media_images($id,$prev['input'])===$img);
    file_put_contents(cm_media_path($files[0],true),'changed');
    reject(fn()=>cm_media_images($id,$prev['input']));
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action($v,'QA'));
} finally {
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$staff;
    $GLOBALS['CFG']['commerce']=$prior;
    $_SESSION['cm_preview']=$preview;
}
