<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||function_exists('curl_init'))exit(2);
$cfg=&$GLOBALS['CFG']['commerce'];
$old=$cfg;
$staff=$GLOBALS['avtom_admin_user']??null;
db()->beginTransaction();
try{
    $GLOBALS['avtom_admin_user']=['id'=>1,'name'=>'QA','role'=>'owner'];
    $keys=['wb_token'=>'test-1','ozon_client_id'=>'1','ozon_api_key'=>'test-1'];
    setting_save('mp_api',$keys);
    $cfg['network']=true;
    $product=(int)q_val("SELECT id FROM products WHERE published=1 ORDER BY id LIMIT 1");
    $p=cm_item($product);
    q("UPDATE products SET description='Test fixture' WHERE id=?",[$product]);
    $input=['price'=>'178.13','package'=>['length'=>150,'height'=>50,'width'=>100,'weight'=>300],'fields'=>[],'vat'=>'0','barcode'=>'4600000000000'];
    foreach(['wb','ozon'] as $m){
        $cfg['channels'][$m.'.0']=['publish'=>true,'categories'=>[$p['category_id']=>['category'=>123,'type'=>350,
            'defaults'=>['attributes'=>[],'characteristics'=>[]]]]];
    }
    $preview=static function($market)use($product,$input){
        $scope=cm_placement_scope($market,0);
        $digest=cm_publication_digest($product,$market,$input,cm_publication($product,$market,0,$input));
        return compact('market','product','input','scope','digest')+['shop'=>0];
    };
    $form=static function($id){
        $info=cm_placement_info(q_one('SELECT * FROM cm_job WHERE id=?',[$id]));
        return ['id'=>$id,'stamp'=>$info['stamp'],'checked'=>'1','note'=>'Сверено с кабинетом'];
    };
    $act=static fn($f)=>cm_placement_action($f,'QA');
    $raw=$preview('wb');
    $job=cm_placement_enqueue($raw,'QA');
    $id=cm_placement_job($job)['job'];
    $cancel=$form($id)+['decision'=>'cancel'];
    reject(fn()=>cm_placement_enqueue($raw,'QA'));
    $GLOBALS['avtom_admin_user']['role']='manager';
    reject(fn()=>$act($cancel));
    $GLOBALS['avtom_admin_user']['role']='owner';
    reject(fn()=>$act(['checked'=>'0']+$cancel));
    q("UPDATE cm_job SET state='running' WHERE id=?",[$id]);
    reject(fn()=>$act($cancel));
    q("UPDATE cm_job SET state='pending' WHERE id=?",[$id]);
    $act($cancel);
    reject(fn()=>$act($cancel));
    reject(fn()=>cm_publish($job));
    check(cm_placement_job($job)['stage']==='cancelled');
    $job=cm_placement_enqueue($raw,'QA2');
    $id=cm_placement_job($job)['job'];
    check(q_val('SELECT actor FROM cm_publication WHERE digest=?',[$job['digest']])==='QA2');
    $calls=0;
    $cfg['http']=static function($verb,$url)use(&$calls,$keys){
        ++$calls;
        check(str_contains($url,'get/cards/list'));
        q('UPDATE settings SET value=? WHERE key=?',[cm_json(['wb_token'=>'test-2']+$keys),'mp_api']);
        return ['cards'=>[]];
    };
    reject(fn()=>cm_publish($job));
    check($calls===1&&cm_placement_job($job,false)['stage']==='queued');
    q("UPDATE cm_job SET state='review' WHERE id=?",[$id]);
    reject(fn()=>cm_retry_job($id,'QA'));
    $act($form($id)+['decision'=>'cancel']);
    reject(fn()=>cm_placement_enqueue($raw,'QA'));
    $cfg['http']=static function($verb,$url)use(&$calls){
        ++$calls;
        if(str_contains($url,'get/cards/list'))return ['cards'=>[]];
        throw new CmTransient('lost after POST');
    };
    $new=$preview('wb');
    $job=cm_placement_enqueue($new,'QA');
    $id=cm_placement_job($job)['job'];
    try{cm_publish($job);check(false);}catch(CmTransient $e){check(true);}
    q("UPDATE cm_job SET state='review' WHERE id=?",[$id]);
    check(cm_placement_job($job)['stage']==='sending');
    reject(fn()=>cm_retry_job($id,'QA'));
    reject(fn()=>cm_placement_enqueue($new,'QA'));
    reject(fn()=>cm_publish($job));
    check($calls===3);
    $r=$form($id)+['decision'=>'absent'];
    reject(fn()=>$act(['note'=>'']+$r));
    reject(fn()=>$act(['decision'=>'cancel']+$r));
    $act($r);
    $again=cm_placement_enqueue($new,'QA');
    reject(fn()=>cm_publish($job));
    cm_placement_begin($again);
    $id=cm_placement_job($again)['job'];
    q("UPDATE cm_job SET state='review' WHERE id=?",[$id]);
    $act($form($id)+['decision'=>'exists']);
    reject(fn()=>cm_placement_enqueue($new,'QA'));
    check(cm_placement_job($again)['stage']==='verified'&&$calls===3);
    $job=cm_placement_enqueue($preview('ozon'),'QA');
    cm_placement_begin($job);
    cm_placement_finish($job,[],['result'=>['task_id'=>582]]);
    $j=q_one("SELECT * FROM cm_job WHERE uniq=?",['ozon_import:0:'.$job['digest']]);
    q("UPDATE cm_job SET state='review' WHERE id=?",[$j['id']]);
    check(cm_placement_pollable($j['payload']));
    q('UPDATE settings SET value=? WHERE key=?',[cm_json(['ozon_api_key'=>'new']+$keys),'mp_api']);
    check(!cm_placement_pollable($j['payload']));
    reject(fn()=>cm_retry_job($j['id'],'QA'));
    $act($form($j['id'])+['decision'=>'checked']);
    check(q_val("SELECT state FROM cm_job WHERE id=?",[$j['id']])==='done'&&$calls===3);
}finally{
    db()->rollBack();$GLOBALS['avtom_admin_user']=$staff;$cfg=$old;
    unset($GLOBALS['avtom_settings_cache']['mp_api'],$GLOBALS['cm_conn_cache']);
}
