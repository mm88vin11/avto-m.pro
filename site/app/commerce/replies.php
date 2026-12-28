<?php
if(!defined('AVTOM'))exit;

// A seller article, a WB size ID, an Ozon SKU and an offer_id have distinct namespaces.
function cm_reply_product(array $t):?array {
    $market=$t['market'];$shop=$t['shop'];$sku=$t['sku'];
    if($sku==='')return null;
    $ids=[];
    if(in_array($market,['ym','avito'],true)){
        $product=q_val('SELECT product FROM cm_link WHERE market=? AND shop=? AND remote=?',[$market,$shop,$sku]);
        if($product)$ids[]=$product;
    }
    if($market==='avito'&&isset(shop_list('avito')[$shop])){
        $prev=$GLOBALS['integration_shop']??[];
        try{
            shop_select('avito',$shop);
            $found=q_all('SELECT product_id FROM avito_items WHERE avito_id=? AND excluded=0 AND test=0 LIMIT 2',[$sku]);
            $ids=array_merge($ids,array_column($found,'product_id'));
        }finally{$GLOBALS['integration_shop']=$prev;avito_catalog_reset();}
    }
    if(in_array($market,['wb','ym'],true)){
        $wbNumber=$market==='wb'&&preg_match('/^WB №([0-9]+)$/D',$sku,$match);
        $key=$wbNumber?'external_id':'offer_code';
        $found=q_all("SELECT product_id FROM mp_product_ids WHERE market=? AND shop_id=? AND retired=0
            AND product_id IS NOT NULL AND $key=? LIMIT 2",[$market==='ym'?'ymarket':'wb',$shop,$wbNumber?$match[1]:$sku]);
        $ids=array_merge($ids,array_column($found,'product_id'));
    }elseif($market==='ozon'){
        // Only local, active, seller-scoped product snapshots can prove a SKU match.
        $found=q_all("SELECT DISTINCT m.product_id FROM mp_product_ids m JOIN mp_product_payloads a
            ON m.product_id=a.product_id AND m.market=a.market AND m.external_id=a.external_id
            WHERE m.market='ozon' AND m.shop_id=? AND m.retired=0 AND a.section IN ('offer','card')
            AND CAST(json_extract(CASE WHEN json_valid(a.payload) THEN a.payload END,'$.sku') AS TEXT)=? LIMIT 2",[$shop,$sku]);
        $ids=array_column($found,'product_id');
    }
    if(count(array_unique($ids))!==1)return null;
    return q_one('SELECT p.id,p.sku,p.name,p.oem,b.name brand,p.published,s.qty,s.buffer,s.updated
        FROM products p LEFT JOIN brands b ON b.id=p.brand_id LEFT JOIN cm_sale_stock s ON s.product=p.id WHERE p.id=?',[$ids[0]]);
}
function cm_reply_context(array $t):string {
    $market=$t['market'];$shop=$t['shop'];
    $setting=($shop?"shop.$shop.":'').($market==='avito'?'avito':'mp_api');
    unset($GLOBALS['avtom_settings_cache'][$setting]);
    $keys=setting_global($setting)?:[];
    $identity=match($market){
        'ym'=>[$keys['ymarket_business_id']??'',$keys['ymarket_token']??''],
        'wb'=>[$keys['wb_token']??''],
        'ozon'=>[$keys['ozon_client_id']??'',$keys['ozon_api_key']??''],
        'avito'=>[$keys['client_id']??'',$keys['secret']??'',$shop?'':cfg('avito_client_id'),$shop?'':cfg('avito_client_secret')]
    };
    $source=array_intersect_key($t,array_flip(['id','market','shop','remote','kind','sku','body','rating','created','account','dialog','direction','head','moderation','detail_key']));
    ksort($source);
    $parts=$t['kind']==='chat'?
        q_all("SELECT remote,body,direction,created FROM cm_thread WHERE kind='chat' AND shop=? AND account=? AND dialog=? AND head=0 ORDER BY created DESC,id DESC LIMIT 25",[$shop,$t['account'],$t['dialog']]):
        q_all('SELECT remote,role,body,moderation,created FROM cm_inbox_part WHERE thread=? ORDER BY remote',[$t['id']]);
    return hash('sha256',cm_json([$source,$parts,cm_reply_product($t),$identity]));
}
function cm_reply_stamp(array $t,?array $work):string {
    return hash('sha256',cm_json([cm_reply_context($t),$work['version']??0,$t['state']]));
}
function cm_reply_text(array $t,$answer):string {
    cm_require(is_string($answer)&&mb_check_encoding($answer,'UTF-8'),'Проверьте кодировку ответа.');
    $text=cm_text(str_replace(["\r\n","\r"],"\n",$answer),$t['kind']==='chat'?1000:1500);
    cm_require(!preg_match('/[\x{202a}-\x{202e}\x{2066}-\x{2069}\x{200b}\x{feff}]/u',$text),
        'В тексте есть скрытые знаки. Удалите их перед сохранением.');
    return $text;
}
function cm_reply_issues(array $t,string $answer):array {
    $issues=[];
    if($t['market']==='ozon'&&$t['kind']==='question'&&mb_strlen($answer)<2)$issues[]='Для Ozon укажите хотя бы два знака.';
    if(preg_match('~\{\{|\}\}|\[\[|\]\]|<[/!a-z][^>]*>~iu',$answer))$issues[]='Замените поля шаблона и удалите HTML.';
    if(preg_match('~(?:https?://|www\.|t\.me/|wa\.me/|[\pL\d._%+-]+@[\pL\d.-]+\.[\pL]{2,}|(?:\+7|8)[\s().-]*9(?:[\s().-]*\d){9}(?!\d))~iu',$answer))
        $issues[]='Уберите контакты, номер телефона и внешние ссылки из ответа.';
    return $issues;
}
function cm_reply_work(int $id):?array {
    return q_one('SELECT * FROM cm_reply_work WHERE thread=?',[$id]);
}
function cm_reply_draft(array $t,string $answer,string $actor):array {
    $id=$t['id'];$text=cm_reply_text($t,$answer);
    cm_require($t['state']==='open'&&$t['head'],'Обращение уже обработано или диалог обновился.');
    $existing=cm_reply_work($id);
    cm_require(!$existing||$existing['outcome']==='draft','Для этого обращения уже была попытка отправки. Сверьте площадку.');
    q("INSERT INTO cm_reply_work(thread,version,context,body,editor,edited,outcome) VALUES(?,1,?,?,?,?,'draft')
        ON CONFLICT(thread) DO UPDATE SET version=version+1,context=excluded.context,body=excluded.body,
        editor=excluded.editor,edited=excluded.edited,approver='',approved=NULL",
        [$id,cm_reply_context($t),$text,$actor,time()]);
    cm_log('Сохранён черновик ответа',"Обращение №$id",$actor);
    return cm_reply_work($id);
}
function cm_reply_approve(array $t,array $work,string $actor):void {
    $id=$t['id'];
    cm_require($t['state']==='open'&&$t['head']&&$work['outcome']==='draft'&&$work['started']===null
        &&hash_equals($work['context'],cm_reply_context($t)),'Переписка, карточка или магазин изменились. Сверьте текст и сохраните черновик заново.');
    cm_scope($t['market'],$t['shop']);
    cm_inbox_require_reply($t);
    $answer=cm_reply_text($t,$work['body']);
    $issues=cm_reply_issues($t,$answer);
    cm_require(!$issues,implode(' ',$issues));
    $job=q_one('SELECT id,state,kind FROM cm_job WHERE uniq=?',["reply:$id"]);
    cm_require(!$job||($job['kind']==='reply'&&$job['state']==='skipped'),'По обращению уже есть задание. Проверьте очередь.');
    q("UPDATE cm_reply_work SET version=version+1,outcome='queued',approved=?,approver=? WHERE thread=?",[time(),$actor,$id]);
    q("UPDATE cm_thread SET answer=?,state='pending' WHERE id=?",[$answer,$id]);
    if($job)q("UPDATE cm_job SET state='pending',payload=?,error='',attempts=0,next=?,updated=? WHERE id=?",
        [cm_json(compact('id')),time(),time(),$job['id']]);
    else cm_queue('reply',"reply:$id",compact('id'));
    cm_log('Ответ в очереди',"Обращение №$id",$actor);
}
function cm_reply_cancel(array $t,array $work,string $actor):void {
    $id=$t['id'];
    cm_require($work['outcome']==='queued'&&$work['started']===null&&$t['state']==='pending','Отменить можно до начала отправки.');
    cm_require(q("UPDATE cm_job SET state='skipped',updated=?,error='Ответ возвращён в черновик.'
        WHERE uniq=? AND kind='reply' AND state IN ('pending','retry','review')",[time(),"reply:$id"])->rowCount()===1,
        'Задание уже выполняется или завершено. Сверьте результат на площадке.');
    q("UPDATE cm_thread SET answer=NULL,state='open' WHERE id=?",[$id]);
    q("UPDATE cm_reply_work SET version=version+1,outcome='draft',approver='',approved=NULL WHERE thread=?",[$id]);
    cm_log('Ответ возвращён в черновик',"Обращение №$id",$actor);
}
function cm_reply_action(array $v,string $actor):array {
    return cm_tx(function()use($v,$actor){
        $id=cm_int($v['id']??'',1,2147483647);
        $t=q_one('SELECT * FROM cm_thread WHERE id=?',[$id]);
        $work=cm_reply_work($id);
        cm_require($t&&($t['head']||$v['task']==='reply_settle')&&is_string($v['stamp']??null)&&hash_equals(cm_reply_stamp($t,$work),$v['stamp']),
            'Страница устарела. Сверьте обращение, карточку и последнюю версию черновика.');
        $result=['redirect'=>cm_page('messages').'?thread='.$id];
        if($v['task']==='reply_draft'){
            cm_reply_draft($t,cm_reply_text($t,$v['answer']??null),$actor);
            return $result+['text'=>'Черновик сохранён. Проверьте текст перед отправкой.'];
        }
        cm_require($work&&($v['confirm']??'')==='1','Подтвердите действие с сохранённым ответом.');
        if($v['task']==='reply'){
            cm_require(!isset($v['answer']),'Сохраните обновлённый текст перед подтверждением.');
            cm_reply_approve($t,$work,$actor);
            return $result+['text'=>'Ответ поставлен в очередь. Перед передачей сверим обращение на площадке.'];
        }
        if($v['task']==='reply_cancel'){
            cm_reply_cancel($t,$work,$actor);
            return $result+['text'=>'Отправка отменена. Текст сохранён в черновиках.'];
        }
        cm_require(is_owner()&&$v['task']==='reply_settle'&&$t['state']==='pending'&&$work['started']!==null
            &&in_array($work['outcome'],['review','sending'],true),'Сверка недоступна.');
        $outcome=$v['outcome']??null;
        cm_require(in_array($outcome,['closed','confirmed'],true),'Отметьте фактический результат проверки.');
        $known=$outcome==='confirmed';$now=time();
        $job=q_one('SELECT * FROM cm_job WHERE uniq=?',["reply:$id"]);
        cm_require(!$job||$job['state']==='review','Дождитесь завершения обработки и обновите страницу.');
        if($job)q("UPDATE cm_job SET state=?,updated=?,error='' WHERE id=?",[$known?'done':'skipped',$now,$job['id']]);
        q("UPDATE cm_reply_work SET version=version+1,outcome=?,resolver=?,settled=? WHERE thread=?",[$outcome,$actor,$now,$id]);
        q('UPDATE cm_thread SET state=?,answer=? WHERE id=?',[$known?'sent':'archive',$known?$work['body']:null,$id]);
        cm_log($known?'Ответ проверен на площадке':'Обращение закрыто без повтора',"Обращение №$id",$actor);
        return $result+['text'=>'Результат сверки сохранён. Новых отправок нет.'];
    });
}
function cm_reply_retry(array $job):void {
    $id=json_decode($job['payload'],true,8,JSON_THROW_ON_ERROR)['id']??0;
    $w=cm_reply_work($id);
    cm_require($w&&$w['started']===null&&$w['outcome']==='queued'&&$job['uniq']==="reply:$id",
        'Ответ уже мог уйти. Сверьте обращение на площадке и отметьте результат в переписке.');
    cm_reply_ready($id);
}
function cm_reply_ready(int $id):array {
    $t=q_one("SELECT * FROM cm_thread WHERE id=? AND head=1 AND state='pending'",[$id]);
    $w=cm_reply_work($id);
    cm_require($t&&$w&&$w['outcome']==='queued'&&$w['started']===null&&$w['body']===$t['answer'],
        'Ответ уже обработан или требует сверки.');
    cm_conn_read(true);
    cm_inbox_require_reply($t);
    cm_require(hash_equals($w['context'],cm_reply_context($t)),
        'Изменились сообщение, карточка или подключение. Верните ответ в черновики и повторите проверку.');
    return $t+['version'=>$w['version']];
}

// Re-read the actual remote object before claiming the single write. A failed
// read remains safe to retry. No lookup traverses the entire history.
function cm_reply_preflight(array $t):void {
    $market=$t['market'];$shop=$t['shop'];$id=$t['remote'];$question=$t['kind']==='question';
    $warning='На площадке изменились данные или статус обращения. Сверьте переписку в кабинете.';
    if($t['kind']==='chat'){cm_inbox_check_chat($t);return;}
    $rating=null;$count=0;
    if($market==='wb'){
        $path=$question?'question':'feedback';
        $v=cm_api($market,$shop,'GET',"/api/v1/$path?id=".rawurlencode($id))['data']??[];
        cm_require(($v['id']??null)===$id&&($v['state']??'')===($question?'suppliersPortalSynch':'none')
            &&!isset($v['answer']),$warning);
        $sku=cm_inbox_wb_article($v);
        $body=cm_inbox_body([$v['text']??'',$v['pros']??'',$v['cons']??'']);
        $rating=$v['productValuation']??null;
    }elseif($market==='ozon'){
        $v=$question?cm_api($market,$shop,'POST','/v1/question/info',['question_id'=>$id]):
            cm_api($market,$shop,'POST','/v2/review/info',['review_id'=>$id]);
        cm_require(($v['id']??null)===$id&&in_array($v['status']??'',['NEW','UNPROCESSED','VIEWED'],true),$warning);
        $sku=cm_inbox_number($v['sku']??null);$body=cm_text($v['text']??'',12000,true);$rating=$v['rating']??null;
        $count=cm_int($v[$question?'answers_count':'comments_amount']??null);
        // Ozon answer lists do not identify the author. Never assume a second response is safe.
        if($question)cm_require(!$count,'На вопрос Ozon уже есть ответ. Проверьте автора в кабинете.');
    }elseif($market==='ym'){
        $key=$question?'questions':'feedbacks';
        $request=$question?['questionIds'=>[cm_inbox_number($id)],'needAnswer'=>true,
            'dateFrom'=>date('Y-m-d',$t['created']-86400),'dateTo'=>date('Y-m-d',min(time(),$t['created']+86400))]:
            ['feedbackIds'=>[cm_inbox_number($id)]];
        $res=cm_api($market,$shop,'POST',cm_inbox_ym_path($question,[]),$request);
        $rows=cm_inbox_list($res['result'][$key]??null,1);
        cm_require(($res['status']??null)==='OK'&&count($rows)===1,$warning);
        $v=$rows[0];$d=$v['description']??[];
        cm_require((string)($v['questionIdentifiers']['id']??$v['feedbackId']??'')===$id&&($question||($v['needReaction']??null)===true),$warning);
        $sku=$v['questionIdentifiers']['offerId']??$v['identifiers']['offerId']??'';
        $body=$v['text']??cm_inbox_body([$d['comment']??'',$d['advantages']??'',$d['disadvantages']??'']);
        $rating=$v['statistics']['rating']??null;
        if(!$question)$count=cm_int($v['statistics']['commentsCount']??null);
    }elseif($market==='avito'){
        [$list]=cm_inbox_avito($shop,false,['offset'=>$t['source_page']]);
        $rows=array_values(array_filter($list,static fn($entry)=>(string)$entry['id']===$id));
        cm_require(count($rows)===1&&$rows[0]['state']==='open',$warning);
        $sku=$rows[0]['sku'];$body=$rows[0]['body'];$rating=$rows[0]['rating'];
    }else throw new DomainException($warning);
    cm_require((string)$sku===$t['sku']&&cm_text($body,36002,true)===$t['body']&&
        ($rating===null?null:cm_int($rating,0,5))===$t['rating'],$warning);
    if($count){
        // One bounded page can prove that comments are unchanged. Otherwise a person checks the platform.
        cm_require($count<=50,$warning);
        [$parts,$next]=cm_inbox_detail_page($t,[]);
        $local=q_all('SELECT remote,body,role,moderation FROM cm_inbox_part WHERE thread=?',[$t['id']]);
        cm_require(!$next&&count($parts)===$count&&count($local)===$count,$warning);
        $stored=array_column($local,null,'remote');
        foreach($parts as $part){
            $key=cm_text($part['id']??'');$prev=$stored[$key]??null;
            cm_require($prev&&!in_array($part['role'],['shop','business'],true)&&$prev['body']===cm_text($part['text']??'',12000,true)
                &&$prev['role']===$part['role']&&$prev['moderation']===$part['moderation'],$warning);
            unset($stored[$key]);
        }
    }elseif(!$question&&in_array($market,['ozon','ym'],true)){
        cm_require(!q_val('SELECT 1 FROM cm_inbox_part WHERE thread=?',[$t['id']]),$warning);
    }
}
function cm_reply_send(int $id,callable $deliver):void {
    $snapshot=cm_reply_ready($id);
    cm_reply_preflight($snapshot);
    cm_tx(function()use($id,$snapshot){
        $current=cm_reply_ready($id);
        cm_require($snapshot['version']===$current['version']
            &&q("UPDATE cm_reply_work SET version=version+1,outcome='sending',started=?
                WHERE thread=? AND version=? AND outcome='queued' AND started IS NULL",[time(),$id,$snapshot['version']])->rowCount()===1,
            'Ответ уже отправляется или изменён. Проверьте переписку.');
    });
    try{$deliver($snapshot);}
    catch(Throwable){
        q("UPDATE cm_reply_work SET outcome='review',version=version+1 WHERE thread=? AND outcome='sending'",[$id]);
        throw new DomainException('Площадка не подтвердила попытку отправки. Повтор отключён. Сверьте переписку в кабинете.');
    }
    cm_tx(function()use($id){
        q("UPDATE cm_reply_work SET version=version+1,outcome='sent',settled=? WHERE thread=? AND outcome='sending'",[time(),$id]);
        q("UPDATE cm_thread SET state='sent' WHERE id=? AND state='pending'",[$id]);
    });
}
