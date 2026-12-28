<?php
if (!defined('AVTOM')) exit;
require_once __DIR__.'/replies.php';

// Each list owns its checkpoint. Page validation and writes succeed or roll back together.
function cm_inbox_pull(string $market,int $shop,string $kind,bool $history=false):int {
    $channel=cm_feed($market,$shop);
    $allowed=$market==='avito'?['chat','review']:['question','review'];
    cm_require(in_array($kind,$allowed,true)&&!empty($channel[$kind]),'Импорт сообщений выключен.');
    $name="$market.$shop.$kind".($history?'.history':'');
    $before=(string)q_val('SELECT cursor FROM cm_sync WHERE name=?',[$name]);
    $checkpoint=$before!==''?json_decode($before,true,8,JSON_THROW_ON_ERROR):[];
    $cursor=$checkpoint['next']??'';
    [$rows,$next]=cm_page_messages($market,$shop,$kind,$cursor,$history);
    $after=cm_inbox_checkpoint($cursor,$next,$checkpoint['seen']??[]);
    return cm_tx(function()use($market,$shop,$kind,$rows,$before,$after,$name){
        if((string)q_val('SELECT cursor FROM cm_sync WHERE name=?',[$name])!==$before)return 0;
        foreach($rows as $row)cm_message($market,$shop,$kind,$row);
        q("INSERT INTO cm_sync(name,cursor,updated,error) VALUES(?,?,?,'')
           ON CONFLICT(name) DO UPDATE SET cursor=excluded.cursor,updated=excluded.updated,error=''",[$name,$after,time()]);
        return count($rows);
    });
}
function cm_inbox_checkpoint(string $cursor,string $next,array $seen):string {
    if($next==='')return '';
    $seen[]=hash('sha256',$cursor);
    cm_require(strlen($next)<=8192&&!in_array(hash('sha256',$next),$seen,true),
        'Площадка повторила страницу переписки. Обмен остановлен до успешной проверки.');
    return cm_json(['next'=>$next,'seen'=>array_slice($seen,-16)]);
}

function cm_inbox_list($list,int $limit=100):array {
    cm_require(is_array($list)&&array_is_list($list)&&count($list)<=$limit,'Площадка не подтвердила список сообщений.');
    foreach($list as $item)cm_require(is_array($item),'Площадка вернула неполное сообщение.');
    return $list;
}
function cm_inbox_time($date):int {
    if(is_int($date))$ts=$date;
    else $ts=is_string($date)&&preg_match('/^\d{4}-\d\d-\d\dT/',$date)?strtotime($date):false;
    cm_require($ts&&$ts>0,'Проверьте дату сообщения на площадке.');
    return $ts;
}
function cm_inbox_number($id):int {
    cm_require((is_string($id)||is_int($id))&&(int)$id>0&&(string)(int)$id===(string)$id,'Площадка не подтвердила номер записи.');
    return (int)$id;
}
function cm_inbox_token($value):string {
    cm_require(is_string($value)&&strlen($value)<=4096&&trim($value)===$value&&!preg_match('/[\x00-\x1f]/',$value),
        'Проверьте идентификатор страницы переписки.');
    return $value;
}
function cm_inbox_body(array $values):string {
    $lines=[];
    foreach($values as $value){
        $text=cm_text($value??'',12000,true);
        if($text!=='')$lines[]=$text;
    }
    return implode("\n",$lines);
}
function cm_inbox_account(int $shop):int {
    return cm_inbox_number(cm_api('avito',$shop,'GET','/core/v1/accounts/self')['id']??null);
}
function cm_inbox_chat_id($value):string {
    $id=cm_text($value);
    cm_require($id!=='.'&&$id!=='..'&&!strpbrk($id,'/\\?#'),'Проверьте идентификатор чата Авито.');
    return $id;
}
function cm_inbox_chat_row(int $account,string $dialog,string $sku,array $msg,bool $head):array {
    $direction=$msg['direction']??'';
    $type=$msg['type']??'';
    $body=match($type){
        'text'=>cm_text($msg['content']['text']??'',12000),
        'deleted'=>'Сообщение удалено', 'system'=>'Служебное сообщение Авито',
        'image'=>'Фотография', 'link'=>'Ссылка', 'item'=>'Объявление',
        'location'=>'Геопозиция', 'voice'=>'Голосовое сообщение', 'call'=>'Звонок',
        default=>'Вложение в Авито'
    };
    if(in_array($type,['system','deleted'],true))$direction='system';
    cm_require(in_array($direction,['in','out','system'],true),'Авито не подтвердил направление сообщения.');
    $state=$direction==='out'?'answered':($head&&$direction==='in'?'open':'archive');
    return compact('account','dialog','sku','direction','head','body','state')+[
        'created'=>cm_inbox_time($msg['created']??null),
        'id'=>cm_json([$account,$dialog,cm_text($msg['id']??'')]),'detail'=>$head?'chat':''];
}
function cm_inbox_chat_head(int $account,array $chat):?array {
    $item=$chat['context']['value']??[];
    // Limit the shared staff inbox to our own ads, excluding private and service chats.
    if(empty($chat['last_message'])||(string)($item['user_id']??'')!==(string)$account)return null;
    return cm_inbox_chat_row($account,cm_inbox_chat_id($chat['id']??''),(string)cm_inbox_number($item['id']??null),
        $chat['last_message'],true);
}
function cm_inbox_wb_article(array $v):string {
    $owner=cm_text($v['productDetails']['supplierArticle']??'',255,true);
    if($owner!=='')return $owner;
    return isset($v['productDetails']['nmId'])?'WB №'.cm_inbox_number($v['productDetails']['nmId']):'';
}
function cm_inbox_wb(int $shop,bool $question,array $page,bool $history):array {
    $key=$question?'questions':'feedbacks';
    $archive=!empty($page['archive']);
    $offset=$page['offset']??0;
    $until=$page['until']??time();
    $path=$archive?"$key/archive?":$key.'?isAnswered='.($history?'true':'false')."&dateTo=$until&";
    $result=cm_api('wb',$shop,'GET',"/api/v1/{$path}take=100&skip=$offset&order=dateDesc");
    $rows=[];$next=[];
    foreach(cm_inbox_list($result['data'][$key]??null) as $v){
        $answer=cm_text($v['answer']['text']??'',12000,true);
        $rows[]=['id'=>$v['id']??'','created'=>cm_inbox_time($v['createdDate']??null),
            'sku'=>cm_inbox_wb_article($v),'moderation'=>$v['answer']['state']??'',
            'body'=>cm_inbox_body([$v['text']??'',$v['pros']??'',$v['cons']??'']),'rating'=>$v['productValuation']??null,
            'answer'=>$answer,'state'=>$answer!==''?'answered':($history?'archive':'open')];
    }
    if(count($rows)===100){
        $offset+=100;
        // Restart inside the oldest second at the provider's skip cap, retaining ties.
        if(!$archive&&$offset>=($question?10000:199900)){
            $last=end($rows)['created'];
            cm_require($last<$until,'Слишком много сообщений WB за одну секунду. Сверьте архив в кабинете.');
            $until=$last;$offset=0;
        }
        $next=compact('offset','until','archive');
    }elseif($history&&!$question&&!$archive)$next=['archive'=>true];
    return [$rows,$next];
}
function cm_inbox_ozon(int $shop,bool $question,array $page,bool $history):array {
    $key=$question?'questions':'reviews';
    // The v2 reviews enum has NEW / VIEWED / PROCESSED, not UNPROCESSED.
    $status=$history?'ALL':($question?'UNPROCESSED':'NEW');
    $body=['limit'=>50,'sort_dir'=>'DESC',($question?'filter':'filters')=>compact('status')];
    if(isset($page['token']))$body['last_id']=$page['token'];
    $r=cm_api('ozon',$shop,'POST',$question?'/v1/question/list':'/v2/review/list',$body);
    $rows=[];$next=[];
    foreach(cm_inbox_list($r[$key]??null,50) as $v){
        $status=$v['status']??($history?'':'NEW');
        $count=(int)($question?($v['answers_count']??0):($v['comments_amount']??0));
        $state=in_array($status,['NEW','VIEWED','UNPROCESSED'],true)?'open':'archive';
        $rows[]=['id'=>$v['id']??'','created'=>cm_inbox_time($v['published_at']??null),
            'sku'=>cm_inbox_number($v['sku']??null),'body'=>$v['text']??'','rating'=>$v['rating']??null,
            'state'=>$state,'detail'=>$count>0||$status==='PROCESSED'?"$status.$count":''];
    }
    cm_require(is_bool($r['has_next']??null),'Ozon не подтвердил окончание списка.');
    if($r['has_next']){
        $token=cm_inbox_token($r['last_id']??null);
        cm_require($token!==''&&$rows,'Ozon не вернул следующую страницу.');
        $next=compact('token');
    }
    return [$rows,$next];
}
function cm_inbox_ym_path(bool $question,array $page,bool $details=false):string {
    $path=$question?'/v1/businesses/{business}/goods-questions':'/v2/businesses/{business}/goods-feedback';
    if($details)$path.=$question?'/answers':'/comments';
    return $path.'?limit=50'.(isset($page['token'])?'&pageToken='.rawurlencode($page['token']):'');
}
function cm_inbox_ym(int $shop,bool $question,array $page,bool $history):array {
    // needAnswer=false returns all questions without a per-row flag. Read the
    // open subset of non-empty historical windows explicitly, including older questions.
    $openOnly=!$history||!empty($page['openOnly']);
    $body=$question?['needAnswer'=>$openOnly]:['reactionStatus'=>$history?'ALL':'NEED_REACTION'];
    $until=$page['until']??time();
    $since=max(0,min($until,(int)(cm_feed('ym',$shop)['inbox_since']??strtotime('2000-01-01'))));
    $from=max($since,$until-($question?27:170)*86400);
    if($history){
        $body+=$question?['dateFrom'=>date('Y-m-d',$from),'dateTo'=>date('Y-m-d',$until)]:
            ['dateTimeFrom'=>date('c',$from-1),'dateTimeTo'=>date('c',$until)];
    }
    $r=cm_api('ym',$shop,'POST',cm_inbox_ym_path($question,$page),$body);
    $rows=[];$next=[];
    foreach(cm_inbox_list($r['result'][$question?'questions':'feedbacks']??null,50) as $v){
        $d=$v['description']??[];
        $need=$openOnly||(!$question&&!empty($v['needReaction']));
        $comments=(int)($v['statistics']['commentsCount']??0);
        $rows[]=['id'=>cm_inbox_number($question?($v['questionIdentifiers']['id']??null):($v['feedbackId']??null)),
            'created'=>cm_inbox_time($v['createdAt']??null),
            'sku'=>$v['questionIdentifiers']['offerId']??$v['identifiers']['offerId']??'',
            'body'=>$v['text']??cm_inbox_body([$d['comment']??'',$d['advantages']??'',$d['disadvantages']??'']),
            'rating'=>$v['statistics']['rating']??null,'state'=>$need?'open':'archive',
            'detail'=>($question&&!$openOnly)||$comments>0?'ym.'.$comments:''];
    }
    $token=cm_inbox_token($r['result']['paging']['nextPageToken']??'');
    if($token!=='')$next=$history?compact('until','token','openOnly'):compact('token');
    elseif($history&&$question&&!$openOnly&&($rows||isset($page['token'])))$next=['until'=>$until,'openOnly'=>true];
    elseif($history){
        // The API limits a request to one month (questions) or six months (reviews).
        if($from>$since)$next=['until'=>$from];
    }
    return [$rows,$next];
}
function cm_inbox_avito(int $shop,bool $chat,array $page):array {
    $offset=$page['offset']??0;
    $rows=[];$next=[];
    if($chat){
        $account=cm_inbox_account($shop);
        cm_require(!isset($page['account'])||$page['account']===$account,'При обмене сменился кабинет Авито. Проверьте подключение.');
        $r=cm_api('avito',$shop,'GET',"/messenger/v2/accounts/$account/chats?chat_types=u2i&limit=50&offset=$offset");
        $list=cm_inbox_list($r['chats']??null,50);
        foreach($list as $v)if($row=cm_inbox_chat_head($account,$v))$rows[]=$row;
        if(count($list)===50){
            // Filtered-out chats still count towards the remote offset.
            $stamp=hash('sha256',cm_json(array_column($list,'id')));
            $next=['offset'=>$offset+50,'account'=>$account,'stamp'=>$stamp];
        }
    }else{
        $r=cm_api('avito',$shop,'GET',"/ratings/v1/reviews?limit=20&offset=$offset");
        foreach(cm_inbox_list($r['reviews']??null,20) as $v){
            $answer=cm_text($v['answer']['text']??'',12000,true);
            $rows[]=['id'=>cm_inbox_number($v['id']??null),'created'=>cm_inbox_time($v['createdAt']??null),
                'source_page'=>$offset,'sku'=>$v['item']['id']??'','body'=>$v['text']??'','rating'=>$v['score']??null,'answer'=>$answer,
                'moderation'=>$v['answer']['status']??'',
                'state'=>isset($v['answer'])?'answered':(($v['canAnswer']??false)===true?'open':'archive')];
        }
        cm_require(is_int($r['total']??null)&&$r['total']>=0,'Авито не подтвердил число отзывов.');
        if($offset+count($rows)<$r['total']){
            cm_require($rows,'Авито не вернуло страницу отзывов.');
            $next=['offset'=>$offset+count($rows)];
        }
    }
    return [$rows,$next];
}

function cm_inbox_close(array $thread,string $state,?string $answer=null):void {
    if($thread['state']==='sent')return;
    // A changed status does not establish the outcome of a network write.
    if($thread['state']==='pending'&&q_val('SELECT started FROM cm_reply_work WHERE thread=?',[$thread['id']]))return;
    q("UPDATE cm_reply_work SET outcome='external',settled=?,version=version+1
        WHERE thread=? AND outcome IN ('draft','queued','review')",[time(),$thread['id']]);
    if($thread['state']==='pending'){
        q("UPDATE cm_job SET state='skipped',updated=?,error='Обращение изменилось на площадке. Новый ответ не отправлен.'
           WHERE uniq=? AND state IN ('review','pending','retry')",[time(),'reply:'.$thread['id']]);
        cm_log('Ответ снят из очереди','Обращение №'.$thread['id']);
    }
    q('UPDATE cm_thread SET state=?,answer=? WHERE id=?',[$state,$answer,$thread['id']]);
}
function cm_inbox_save(string $m,int $shop,string $kind,array $row):void {
    $chat=$kind==='chat';
    $remote=cm_text($row['id']??'',$chat?1024:180);
    $state=$row['state']??'open';
    cm_require(in_array($state,['open','answered','archive'],true),'Проверьте статус сообщения.');
    $answer=cm_text($row['answer']??'',12000,true);
    if($answer!=='')$state='answered';
    $created=cm_inbox_time($row['created']??time());
    $head=(int)($row['head']??true);
    $source_page=cm_int($row['source_page']??0,0,2147483647);
    $sku=cm_text($row['sku']??'',255,true);
    $body=cm_text($row['body']??'',36002,true);
    $rating=isset($row['rating'])?cm_int($row['rating'],0,5):null;
    $account=$chat?cm_inbox_number($row['account']??null):0;
    $dialog=$chat?cm_inbox_chat_id($row['dialog']??''):'';
    $direction=$chat?$row['direction']:'';
    $moderation=cm_text($row['moderation']??'',60,true);
    $old=q_one('SELECT * FROM cm_thread WHERE market=? AND shop=? AND kind=? AND remote=?',[$m,$shop,$kind,$remote]);
    if($chat&&$head){
        $last=q_one("SELECT * FROM cm_thread WHERE kind='chat' AND shop=? AND account=? AND dialog=? AND head=1",[$shop,$account,$dialog]);
        if($last&&$last['remote']!==$remote){
            if($last['created']>$created||($old&&$last['created']===$created))return;
            if(in_array($last['state'],['open','pending'],true))cm_inbox_close($last,'archive');
            q('UPDATE cm_thread SET head=0 WHERE id=?',[$last['id']]);
            q('DELETE FROM cm_inbox_fetch WHERE thread=?',[$last['id']]);
        }
    }
    if(!$old){
        $id=q_ins('cm_thread',['market'=>$m]+compact('shop','kind','remote','sku','body','rating','answer','state','created',
            'account','dialog','direction','head','moderation','source_page'));
    }else{
        $id=$old['id'];
        // Older chat pages can include the current message. Only the list determines the head.
        if($chat&&!$head){
            if($direction==='system')q_upd('cm_thread',compact('body','direction'),$id);
            return;
        }
        // The approved context is immutable. A changed message must invalidate it before dispatch.
        q_upd('cm_thread',compact('sku','body','rating','direction','head','moderation','source_page'),$id);
        if($state==='answered'||($state==='archive'&&!in_array($old['state'],['answered','archive'],true)
            &&!($m==='ym'&&$kind==='question'))){
            cm_inbox_close($old,$state,$answer);
        }elseif($state==='open'&&$old['state']==='archive'&&!cm_reply_work($id)){
            q_upd('cm_thread',compact('state'),$id);
        }
    }
    // Processed, viewed or commented does not by itself confirm a seller response.
    $detail=cm_text($row['detail']??'',100,true);
    if($m==='ym'&&$kind==='question'&&$detail!==''&&($old['state']??'')==='open'){
        // The question list has no answer counter. Check again on the next history pass.
        q('INSERT OR IGNORE INTO cm_inbox_fetch(thread,due) VALUES(?,?)',[$id,time()]);
    }
    if($detail!==''&&$detail!==($old['detail_key']??'')){
        q_upd('cm_thread',['detail_key'=>$detail],$id);
        q("INSERT INTO cm_inbox_fetch(thread,due) VALUES(?,?) ON CONFLICT(thread) DO UPDATE SET cursor='',due=excluded.due,error=''",[$id,time()]);
    }
}
function cm_inbox_reply_enabled(array $t):bool {
    $f=cm_cfg('channels',[])[$t['market'].'.'.$t['shop']]??[];
    return !empty($f['reply'])&&($t['kind']!=='chat'||(!empty($f['chat'])&&$t['direction']==='in'&&$t['head']));
}
function cm_inbox_require_reply(array $t):void {
    cm_require(cm_inbox_reply_enabled($t),'Отправка ответов не разрешена в настройках канала.');
    cm_require($t['kind']==='chat'||!q_val('SELECT 1 FROM cm_inbox_fetch WHERE thread=?',[$t['id']]),
        'Сначала дождитесь загрузки ответов с площадки. Проверьте переписку перед отправкой.');
}
function cm_inbox_check_chat(array $t):void {
    $shop=$t['shop'];
    $account=cm_inbox_account($shop);
    cm_require($t['account']===$account,'Сменился кабинет Авито. Сверьте получателя.');
    $dialog=rawurlencode(cm_inbox_chat_id($t['dialog']));
    $chat=cm_api('avito',$shop,'GET',"/messenger/v2/accounts/$account/chats/$dialog");
    $latest=cm_inbox_chat_head($account,$chat);
    cm_require($latest&&$latest['id']===$t['remote']&&$latest['sku']===$t['sku']&&$latest['state']==='open'&&$latest['body']===$t['body'],
        'Диалог Авито изменился. Обновите переписку и проверьте последнее сообщение.');
}
function cm_inbox_send_chat(array $t):void {
    $shop=$t['shop'];$account=$t['account'];$dialog=rawurlencode(cm_inbox_chat_id($t['dialog']));
    $text=cm_text($t['answer'],1000);
    $result=cm_api('avito',$shop,'POST',"/messenger/v1/accounts/$account/chats/$dialog/messages",['message'=>compact('text'),'type'=>'text']);
    cm_require(!empty($result['id'])&&($result['direction']??'')==='out'&&($result['type']??'')==='text'
        &&($result['content']['text']??null)===$text,'Авито не подтвердил отправку. Проверьте переписку в кабинете.');
}

// Each Avito page verifies the current shop account before reading the dialog.
function cm_inbox_detail_page(array $t,array $page):array {
    $m=$t['market'];$shop=$t['shop'];$remote=$t['remote'];
    $question=$t['kind']==='question';
    $offset=$page['offset']??0;
    $next=[];$rows=[];
    if($t['kind']==='chat'){
        $account=cm_inbox_account($shop);
        cm_require($account===$t['account'],'Сменился кабинет Авито. Проверьте подключение.');
        $path="/messenger/v3/accounts/$account/chats/".rawurlencode($t['dialog'])."/messages/?limit=50&offset=$offset";
        $list=cm_inbox_list(cm_api('avito',$shop,'GET',$path),50);
        foreach($list as $msg)$rows[]=cm_inbox_chat_row($account,$t['dialog'],$t['sku'],$msg,false);
        if(count($list)===50)$next=['offset'=>$offset+50];
    }elseif($m==='ym'){
        $parent=$question?'questionId':'feedbackId';
        $r=cm_api($m,$shop,'POST',cm_inbox_ym_path($question,$page,true),[$parent=>cm_inbox_number($remote)]);
        $list=cm_inbox_list($r['result'][$question?'answers':'comments']??null,50);
        foreach($list as $v){
            cm_require((string)($v[$parent]??'')===$remote,'Маркет вернул ответ на другое обращение.');
            $role=($v['canModify']??false)===true?'shop':match($v['author']['type']??''){
                'BUSINESS'=>'business','USER'=>'user',default=>'other'};
            $rows[]=['role'=>$role,'moderation'=>$v['status']??'','created'=>$v['createdAt']??null]+$v;
        }
        $token=cm_inbox_token($r['result']['paging']['nextPageToken']??'');
        if($token!=='')$next=compact('token');
    }elseif($m==='ozon'&&$question){
        $body=['question_id'=>$remote,'sku'=>cm_inbox_number($t['sku'])];
        if(isset($page['token']))$body['last_id']=$page['token'];
        $r=cm_api($m,$shop,'POST','/v1/question/answer/list',$body);
        $list=cm_inbox_list($r['answers']??null);
        foreach($list as $v){
            cm_require((string)($v['question_id']??'')===$remote&&(string)($v['sku']??'')===$t['sku'],
                'Ozon вернул ответ на другой вопрос или товар.');
            // Ozon doesn't identify the owner of an answer here.
            $rows[]=['role'=>'answer','moderation'=>$v['status_publication']??'','created'=>$v['published_at']??null]+$v;
        }
        $token=cm_inbox_token($r['last_id']??'');
        if($list&&$token!=='')$next=compact('token');
    }elseif($m==='ozon'){
        $r=cm_api($m,$shop,'POST','/v1/review/comment/list',['review_id'=>$remote,'limit'=>50,'sort_dir'=>'DESC','offset'=>$offset]);
        $list=cm_inbox_list($r['comments']??null,50);
        foreach($list as $v){
            $role=($v['is_owner']??false)===true?'shop':'other';
            $moderation=!empty($v['is_rejected'])?'rejected':(!empty($v['is_published'])?'published':'');
            $rows[]=['role'=>$role,'moderation'=>$moderation,'created'=>$v['published_at']??null]+$v;
        }
        if(count($list)===50)$next=['offset'=>$offset+50];
    }else throw new DomainException('Недоступный тип переписки.');
    if(isset($next['offset'])){
        $next['stamp']=hash('sha256',cm_json(array_column($rows,'id')));
        cm_require($next['stamp']!==($page['stamp']??''),'Площадка повторила страницу комментариев.');
    }
    return [$rows,$next];
}
function cm_inbox_detail(int $thread):int {
    $t=q_one('SELECT t.*,f.cursor FROM cm_inbox_fetch f JOIN cm_thread t ON t.id=f.thread WHERE f.thread=?',[$thread]);
    if(!$t)return 0;
    cm_require(!empty(cm_feed($t['market'],$t['shop'])[$t['kind']]),'Импорт переписки отключён.');
    $checkpoint=$t['cursor']!==''?json_decode($t['cursor'],true,8,JSON_THROW_ON_ERROR):[];
    $cursor=$checkpoint['next']??'';
    [$rows,$next]=cm_inbox_detail_page($t,$cursor===''?[]:json_decode($cursor,true,4,JSON_THROW_ON_ERROR));
    $after=cm_inbox_checkpoint($cursor,$next?cm_json($next):'',$checkpoint['seen']??[]);
    return cm_tx(function()use($thread,$t,$rows,$after){
        $current=q_one('SELECT t.*,f.cursor FROM cm_inbox_fetch f JOIN cm_thread t ON t.id=f.thread WHERE f.thread=?',[$thread]);
        if(!$current||$current['cursor']!==$t['cursor']||$current['detail_key']!==$t['detail_key'])return 0;
        $answered=false;
        foreach($rows as $v){
            if($t['kind']==='chat'){
                cm_message($t['market'],$t['shop'],'chat',$v);
                continue;
            }
            $role=$v['role'];
            $moderation=cm_text($v['moderation'],60,true);
            $body=cm_text($v['text']??'',12000,$moderation==='DELETED');
            $created=isset($v['created'])?cm_inbox_time($v['created']):null;
            $remote=cm_text($v['id']??'');
            q('INSERT INTO cm_inbox_part(thread,remote,role,body,moderation,created) VALUES(?,?,?,?,?,?)
               ON CONFLICT(thread,remote) DO UPDATE SET role=excluded.role,body=excluded.body,moderation=excluded.moderation,
               created=excluded.created',[$thread,$remote,$role,$body,$moderation,$created]);
            if(in_array($role,['shop','business','answer'],true))$answered=true;
        }
        if($answered)cm_inbox_close($current,'answered');
        if($after!==''){
            q("UPDATE cm_inbox_fetch SET cursor=?,due=?,error='' WHERE thread=?",[$after,time()+30,$thread]);
        }else{
            q('DELETE FROM cm_inbox_fetch WHERE thread=?',[$thread]);
        }
        return count($rows);
    });
}
function cm_inbox_history(int $deadline):int {
    $n=0;$streams=[];$active=[];
    foreach(cm_cfg('channels',[]) as $key=>$c){
        if(!preg_match('/^(wb|ym|ozon|avito)\.(\d+)$/D',$key,$a))continue;
        foreach($a[1]==='avito'?['chat','review']:['question','review'] as $kind){
            if(empty($c[$kind]))continue;
            $active[]=$key.'.'.$kind;
            if($a[1]==='avito')continue; // Both lists already contain all records.
            $name=$key.'.'.$kind.'.history';
            $last=q_one('SELECT * FROM cm_sync WHERE name=?',[$name]);
            $interval=($last['error']??'')!==''?900:(($last['cursor']??'')!==''?30:21600);
            $due=($last['updated']??0)+$interval;
            if($due<=time())$streams[$name]=[$due,$a[1],(int)$a[2],$kind];
        }
    }
    if(!$active||time()>=$deadline)return 0;
    // Read a bounded number of pages each run. Errors retain the old cursor, never raw data.
    $slots=implode(',',array_fill(0,count($active),'?'));
    $pending=q_all("SELECT f.thread FROM cm_inbox_fetch f JOIN cm_thread t ON t.id=f.thread
        WHERE f.due<=? AND t.market||'.'||t.shop||'.'||t.kind IN ($slots) ORDER BY t.state IN ('open','pending') DESC,f.due,f.thread LIMIT 3",
        [time(),...$active]);
    foreach($pending as $job){
        if(time()>=$deadline)break;
        try{$n+=cm_inbox_detail($job['thread']);}
        catch(Throwable $e){
            q('UPDATE cm_inbox_fetch SET due=?,error=? WHERE thread=?',[time()+900,cm_safe($e),$job['thread']]);
        }
    }
    asort($streams);
    foreach(array_slice($streams,0,2,true) as $name=>[, $m,$shop,$kind]){
        if(time()>=$deadline)break;
        try{$n+=cm_inbox_pull($m,$shop,$kind,true);}
        catch(Throwable $e){
            q("INSERT INTO cm_sync(name,cursor,updated,error) VALUES(?,'',?,?)
                ON CONFLICT(name) DO UPDATE SET updated=excluded.updated,error=excluded.error",[$name,time(),cm_safe($e)]);
        }
    }
    return $n;
}
