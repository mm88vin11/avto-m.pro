<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
$prior=$GLOBALS['CFG']['commerce'];$staff=$GLOBALS['avtom_admin_user']??null;
$source=tempnam(cfg('data_dir'),'studio-');$zip=tempnam(cfg('data_dir'),'zip-');
db()->beginTransaction();
try{
    $id=$GLOBALS['pid'];$p=cm_item($id);$calls=[];$reply=[];
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'QA','id'=>1];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['network'=>false,'test'=>true,'http'=>static function($verb,$url,$headers,$body)use(&$calls,&$reply){
        $calls[]=$body;
        check($verb==='POST'&&$url==='https://model.example.invalid/v1/chat/completions');
        check($headers===['Authorization: Bearer mock']&&$body['response_format']===['type'=>'json_object']);
        if(!$reply)throw new DomainException('Secret mock failure');
        return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>cm_json($reply)]]]];
    }];
    $facts=cm_studio_facts(cm_facts($id));
    $sample=cm_studio_facts(['A'=>'0','B'=>'слово','C'=>str_repeat('x',111),'D'=>'0']);
    check(array_column($sample,'value')===['0','слово']);
    check(count(cm_studio_slides($sample,2,0,[],'auto','plain'))===2);
    $local=cm_creative($id,false,7,['palette'=>'steel','branding'=>'plain']);
    $b=cm_card_version($id,$local);
    $n=count($b['slides']);
    check(!$calls&&$n===min(7,count($facts))&&$n>=5);
    check(count(array_unique(array_column($b['slides'],'layout')))===$n);
    check(array_unique(array_column($b['slides'],'tone'))===['steel']);
    foreach($b['slides'] as $i=>$entry){
        check($entry['title']===$facts[$i]['title']&&$entry['value']===$facts[$i]['value']&&$entry['brand']==='plain');
    }
    reject(fn()=>cm_creative($id,false,5,['palette'=>'red']));
    reject(fn()=>cm_creative($id,false,6,['vision'=>'1']));
    reject(fn()=>cm_creative($id,true,6));
    reject(fn()=>cm_creative($id,false,4));
    $edit=static fn($changes)=>cm_card_edit($id,$local,$changes+['description'=>'Approved'],'Test');
    reject(fn()=>$edit(['pic'=>[0=>999]]));
    reject(fn()=>$edit(['layout'=>[1=>'invalid']]));
    reject(fn()=>$edit(['fact'=>[0=>9999]]));
    reject(fn()=>$edit(['drop'=>array_fill(0,$n,1)]));
    reject(fn()=>$edit(['approve_copy'=>'1','proposal'=>'injected']));
    $child=$edit(['drop'=>[0=>1],'tone'=>[1=>'royal'],'layout'=>[1=>'spec'],'fact'=>[1=>'0'],'pic'=>[1=>'0']]);
    $c=cm_card_version($id,$child);
    check(count($c['slides'])===$n-1&&$c['slides'][0]['value']===$facts[0]['value']);
    check($c['slides'][0]['tone']==='royal'&&$c['slides'][0]['layout']==='spec'&&$c['slides'][0]['photo']===0);
    $added=cm_card_edit($id,$child,['description'=>'New','add'=>'1'],'Test');
    check(count(cm_card_version($id,$added)['slides'])===$n&&cm_card_version($id,$local)===$b);
    $cfg['ai']=['url'=>'https://model.example.invalid/v1/chat/completions','model'=>'mock','key'=>'mock','vision'=>false];
    $one=['fact'=>1,'photo'=>0,'layout'=>'center','tone'=>'royal'];
    $reply=['slides'=>[$one]];
    reject(fn()=>cm_creative($id,true,6,['vision'=>'1']));
    check(!$calls);
    $planned=cm_card_version($id,cm_creative($id,true,6));
    check($planned['slides'][0]['title']===$facts[1]['title']&&$planned['slides'][0]['layout']==='center');
    $data=$calls[0]['messages'][1]['content'];
    check(is_string($data)&&!isset(json_decode($data,true)['description'])&&!str_contains($data,'image_url'));
    check($planned['description']===$b['description']&&!$planned['proposal']);
    foreach([[$one,$one],[['fact'=>-1]+$one],[['photo'=>99]+$one],[['layout'=>'unknown']+$one],
              [['tone'=>'other']+$one],[['value'=>'Invented']+$one],[['fact'=>'1']+$one],[]] as $bad){
        $reply=['slides'=>$bad];reject(fn()=>cm_creative($id,true,5));
    }
    $consent=['ai_text'=>'1','studio_token'=>cm_studio_fingerprint($id)];
    $reply=['slides'=>[$one],'description'=>'Новый факт 999999999.'];
    reject(fn()=>cm_creative($id,true,5,$consent));
    $reply['description']='https://example.invalid';
    reject(fn()=>cm_creative($id,true,5,$consent));
    $reply=[];try{cm_creative($id,true,5);check(false);}catch(DomainException $e){check(!str_contains(cm_safe($e),'Secret'));}
    $cfg['ai']['vision']=true;
    $reply=['slides'=>[$one],'description'=>'Текст на проверку'];
    $before=count($calls);
    reject(fn()=>cm_creative($id,true,5,['ai_text'=>'1','vision'=>'1']));
    reject(fn()=>cm_creative($id,true,5,['vision'=>'1','studio_token'=>'stale']));
    check(count($calls)===$before);
    $ai=cm_creative($id,true,5,$consent+['vision'=>'1']);
    $msg=end($calls)['messages'][1]['content'];
    check($msg[0]['type']==='text'&&count($msg)===min(7,count($b['pictures']))+1);
    foreach(array_slice($msg,1) as $part){
        $url=$part['image_url']['url'];
        check($part['type']==='image_url'&&str_starts_with($url,'data:image/jpeg;base64,')&&$part['image_url']['detail']==='low');
        $dims=getimagesizefromstring(base64_decode(explode(',',$url)[1],true));
        check($dims[0]===512&&$dims[1]===512);
    }
    $unapproved=cm_card_version($id,$ai);
    check($unapproved['description']===$b['description']&&$unapproved['proposal']==='Текст на проверку');
    $new=cm_card_edit($id,$ai,['description'=>'Not chosen','approve_copy'=>'1','proposal'=>'Проверенная редакция'],'Test');
    check(cm_card_version($id,$new)['description']==='Проверенная редакция'&&cm_item($id)['description']===$p['description']);
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>cm_admin_action(['task'=>'creative','id'=>$id,'ai'=>'1','count'=>'5'],'Test'));
    // Four saturated corners on a non-square test frame make clipping observable.
    $im=imagecreatetruecolor(360,200);imagefill($im,0,0,0xffffff);
    foreach([[0,0],[338,0],[0,178],[338,178]] as [$x,$y])imagefilledrectangle($im,$x,$y,$x+21,$y+21,0xf20e18);
    imagepng($im,$source);
    foreach(array_keys(CM_STUDIO_LAYOUTS) as $i=>$layout){
        $s=['title'=>str_repeat('Щ',36),'value'=>str_repeat('Щ',110),'layout'=>$layout,'tone'=>'steel'];
        $jpeg=cm_slide($s,$source,$i+1,7);
        $img=imagecreatefromstring($jpeg);
        check(imagesx($img)===1080&&imagesy($img)===1440);
        $points=[];
        for($y=0;$y<1440;$y+=8)for($x=0;$x<1080;$x+=8){
            $color=imagecolorat($img,$x,$y);
            if(($color>>16)>220&&(($color>>8)&255)<45&&($color&255)<45)$points[]=[$x,$y];
        }
        $xs=array_column($points,0);$ys=array_column($points,1);
        check($points&&max($xs)-min($xs)>=708&&max($ys)-min($ys)>=388);
        foreach([min($xs),max($xs)] as $x)foreach([min($ys),max($ys)] as $y)check(in_array([$x,$y],$points,true));
    }
    cm_zip_slides($id,$local,$zip);
    $z=new ZipArchive();check($z->open($zip)===true&&$z->numFiles===$n);
    $first=$b['slides'][0];
    check($z->getFromIndex(0)===cm_slide($first,cm_slide_photo(cm_studio_gallery($id),$first,0),1,$n));
    $z->close();
}finally{
    db()->rollBack();
    @unlink($source);@unlink($zip);
    $GLOBALS['CFG']['commerce']=$prior;$GLOBALS['avtom_admin_user']=$staff;
}
