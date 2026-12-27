<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/pull.php';
function cm_api(string $m,int $shop,string $method,string $path,?array $data=null,bool $pdf=false) {
    $c=cm_feed($m,$shop);
    if($m==='avito'){
        $prev=$GLOBALS['integration_shop']??[];
        try{
            shop_select('avito',$shop);
            if(cfg('dev')&&cm_cfg('http') instanceof Closure)return cm_http($method,AVITO_API.$path,[],$data,$pdf);
            cm_require(cm_cfg('network')===true,'Внешние подключения отключены.');
            if($method!=='GET')avito_require_release();
            if($pdf)return cm_http('GET',AVITO_API.$path,['Authorization: Bearer '.avito_token()],null,true);
            return avito_api($method,$path,($data===null?[]:['json'=>$data])+['timeout'=>16]);
        }finally{$GLOBALS['integration_shop']=$prev;avito_catalog_reset();}
    }
    $a=mp_api_for_shop($shop);
    if($m==='wb'){
        cm_require(!empty($a['wb_token']),'Подключите ключ Wildberries.');
        $host=match(true){
            str_starts_with($path,'/api/finance/')=>'finance-api',
            str_starts_with($path,'/api/v1/supplier/')=>'statistics-api',
            str_starts_with($path,'/api/v1/tariffs/')=>'common-api',
            str_starts_with($path,'/api/v1/')=>'feedbacks-api',
            str_starts_with($path,'/content/')=>'content-api',default=>'marketplace-api'};
        $url="https://$host.wildberries.ru";$headers=['Authorization: '.$a['wb_token']];
    }elseif($m==='ozon'){
        cm_require(!empty($a['ozon_client_id'])&&!empty($a['ozon_api_key']),'Подключите Ozon Seller.');
        $url='https://api-seller.ozon.ru';$headers=['Client-Id: '.$a['ozon_client_id'],'Api-Key: '.$a['ozon_api_key']];
    }elseif($m==='ym'){
        cm_require(!empty($a['ymarket_token'])&&!empty($a['ymarket_business_id']),'Подключите кабинет Яндекс Маркета.');
        $url='https://api.partner.market.yandex.ru';$headers=['Api-Key: '.$a['ymarket_token']];
        $path=str_replace(['{business}','{campaign}'],[(int)$a['ymarket_business_id'],(int)($c['campaign']??0)],$path);
    }else throw new DomainException('Метод для этой площадки недоступен.');
    $r=cm_http($method,$url.$path,$headers,$data,$pdf);
    if(!$pdf) cm_require(empty($r['error'])&&empty($r['errors'])&&($r['status']??'')!=='ERROR','Площадка отклонила данные. Сверьте права и заполнение полей.');
    return $r;
}
function cm_stock_send(array $job):bool {
    $l=q_one('SELECT l.*,s.qty,s.buffer,s.revision,p.sku FROM cm_link l JOIN cm_sale_stock s ON s.product=l.product JOIN products p ON p.id=l.product WHERE l.id=?',[$job['link']]);
    if(!$l||!$l['enabled']||$l['revision']!==$job['revision'])return false;
    if(isset($job['inventory'])&&!cm_inventory_guard($job,$l))return false;
    $qty=max(0,$l['qty']-$l['buffer']);$wh=(int)$l['warehouse'];$remote=$l['remote'];$m=$l['market'];$shop=$l['shop'];
    $cfg=cm_feed($m,$shop);
    cm_require(!empty($cfg['stock']),'Передача остатков отключена для этого магазина.');
    if(in_array($m,['wb','ozon'],true)&&!empty($cfg['warehouse']))
        cm_require($wh===(int)$cfg['warehouse'],'Склад получателя отличается от склада заказов. Сверьте привязку.');
    if($m==='wb'){
        cm_api($m,$shop,'PUT',"/api/v3/stocks/$wh",['stocks'=>[['chrtId'=>(int)$remote,'amount'=>$qty]]]);
    }elseif($m==='ozon'){
        $r=cm_api($m,$shop,'POST','/v3/product/info/list',['offer_id'=>[$remote]]);
        $items=array_filter($r['items']??[],fn($v)=>($v['offer_id']??'')===$remote&&!empty($v['id']));
        cm_require(count($items)===1,'Проверьте привязку товара Ozon.');
        $pid=(int)reset($items)['id'];
        if(isset($job['inventory']))cm_require($pid===($job['target']['product_id']??null),'У товара Ozon изменился идентификатор. Повторите сверку.');
        $r=cm_api($m,$shop,'POST','/v2/products/stocks',['stocks'=>[['product_id'=>$pid,'offer_id'=>$remote,'stock'=>$qty,'warehouse_id'=>$wh]]]);
        $record=$r['result'][0]??[];
        cm_require(!empty($record['updated'])&&empty($record['errors'])&&(int)($record['product_id']??0)===$pid&&(int)($record['warehouse_id']??0)===$wh,'Ozon не подтвердил остаток. Проверьте склад и товар.');
    }elseif($m==='ym'){
        cm_require($wh===(int)($cfg['campaign']??0)&&$wh>0,'Кампания Маркета не совпадает с магазином.');
        if(isset($job['inventory']))return cm_inventory_send_ym($job,$l);
        return cm_inventory_regular_ym($job,$l);
    }else{
        cm_require(cm_cfg('network')===true,'Внешние подключения отключены.');
        $prev=$GLOBALS['integration_shop']??[];
        try{
            shop_select('avito',$shop);
            avito_require_release();
            $bound=avito_stock_bindings([$l['product']=>['sku'=>$l['sku'],'quantity'=>($qty===0?null:$qty)]]);
            cm_require(isset($bound[$remote]),'Обновите статусы Авито и проверьте привязку.');
            $uid=(int)(avito_api('GET','/core/v1/accounts/self',['timeout'=>8])['id']??0);
            cm_require($uid>0,'Авито не подтвердил кабинет.');
            $active=avito_api('GET','/core/v1/accounts/'.$uid.'/items/'.(int)$remote.'/', ['timeout'=>8]);
            $ad=q_val('SELECT ad_id FROM avito_items WHERE product_id=? AND avito_id=?',[$l['product'],$remote]);
            cm_require(($active['status']??'')==='active'&&(empty($active['autoload_item_id'])||$active['autoload_item_id']===$ad),'Авито не подтвердил активное объявление. Проверьте статус.');
            $r=avito_api('PUT','/stock-management/1/stocks',['json'=>['stocks'=>[['item_id'=>(int)$remote,'quantity'=>$qty]]]]);
            cm_require(($r['stocks'][0]['success']??false)&&($r['stocks'][0]['item_id']??null)===(int)$remote,'Авито не подтвердил изменение.');
            $read=avito_stock_read($bound,'avito_api');
            cm_require(isset($read[$remote])&&$read[$remote]['quantity']===$qty,'Проверьте остаток в кабинете Авито.');
        }finally{$GLOBALS['integration_shop']=$prev;avito_catalog_reset();}
    }
    return true;
}
function cm_message(string $m,int $shop,string $kind,array $r):void {
    cm_scope($m,$shop);
    cm_require(in_array($kind,$m==='avito'?['chat','review']:['question','review'],true),'Проверьте тип сообщения.');
    cm_tx(fn()=>cm_inbox_save($m,$shop,$kind,$r));
}
function cm_reply(int $id,string $answer,string $actor='Сотрудник'):void {
    cm_tx(function()use($id,$answer,$actor){
        $t=q_one("SELECT * FROM cm_thread WHERE id=? AND head=1 AND state='open'",[$id]);
        cm_require($t,'Ответ уже обработан или диалог обновился. Проверьте переписку.');
        cm_scope($t['market'],$t['shop']);
        cm_inbox_require_reply($t);
        $answer=cm_text($answer,$t['kind']==='chat'?1000:1500);
        cm_require(!q_val('SELECT id FROM cm_job WHERE uniq=?',["reply:$id"]),'По обращению уже есть задание. Проверьте очередь.');
        q("UPDATE cm_thread SET answer=?,state='pending' WHERE id=?",[$answer,$id]);
        cm_queue('reply',"reply:$id",compact('id'));
        cm_log('Ответ в очереди',"Обращение №$id",$actor);
    });
}
function cm_send_answer(int $id):void {
    $t=q_one("SELECT * FROM cm_thread WHERE id=? AND state='pending'",[$id]);
    cm_require($t,'Ответ уже обработан.');
    $m=$t['market'];$s=$t['shop'];$remote=$t['remote'];$text=$t['answer'];$question=$t['kind']==='question';
    cm_inbox_require_reply($t);
    if($t['kind']==='chat')cm_inbox_send_chat($t);
    elseif($m==='wb'){
        if($question){
            $r=cm_api($m,$s,'PATCH','/api/v1/questions',['id'=>$remote,'answer'=>['text'=>$text],'state'=>'wbRu']);
            cm_require(($r['error']??null)===false||($r['status']??'')==='OK','WB не подтвердил ответ на вопрос. Проверьте кабинет.');
        }
        else cm_api($m,$s,'POST','/api/v1/feedbacks/answer',['id'=>$remote,'text'=>$text]);
    }elseif($m==='ozon'){
        $r=$question?cm_api($m,$s,'POST','/v1/question/answer/create',['question_id'=>$remote,'sku'=>(int)$t['sku'],'text'=>$text]):
            cm_api($m,$s,'POST','/v1/review/comment/create',['review_id'=>$remote,'text'=>$text,'mark_review_as_processed'=>true]);
        cm_require(!empty($r[$question?'answer_id':'comment_id']),'Нет номера ответа от Ozon. Проверьте кабинет.');
    }elseif($m==='ym'){
        $r=$question?cm_api($m,$s,'POST','/v1/businesses/{business}/goods-questions/update',['operationType'=>'CREATE','parentEntityId'=>['id'=>(int)$remote,'type'=>'QUESTION'],'text'=>$text]):
            cm_api($m,$s,'POST','/v2/businesses/{business}/goods-feedback/comments/update',['feedbackId'=>(int)$remote,'comment'=>['text'=>$text]]);
        cm_require(($r['status']??'')==='OK','Маркет не подтвердил ответ.');
    }elseif($m==='avito'&&!$question){
        $r=cm_api($m,$s,'POST','/ratings/v1/answers',['reviewId'=>(int)$remote,'message'=>$text]);
        cm_require(!empty($r['id']),'Авито не подтвердил ответ.');
    }else throw new DomainException('Для этого канала используйте кабинет продавца.');
    q("UPDATE cm_thread SET state='sent' WHERE id=? AND state='pending'",[$id]);
}
function cm_label(array $order):string {
    $m=$order['market'];$s=$order['shop'];$id=$order['remote'];
    $file=match($m){
        'wb'=>base64_decode(cm_api('wb',$s,'POST','/api/v3/orders/stickers?type=pdf&width=58&height=40',['orders'=>[(int)$id]])['stickers'][0]['file']??'',true),
        'ozon'=>cm_api('ozon',$s,'POST','/v2/posting/fbs/package-label',['posting_number'=>[$id]],true),
        'ym'=>cm_api('ym',$s,'GET','/v2/campaigns/{campaign}/orders/'.rawurlencode($id).'/delivery/labels',null,true),
        'avito'=>cm_avito_label($order),
        default=>null
    };
    cm_require(is_string($file)&&str_starts_with($file,'%PDF-')&&strlen($file)<12000000,'Площадка ещё не отдала PDF. Проверьте статус сборки и доступ к этикеткам.');
    return $file;
}
function cm_tariff(string $m,int $shop,array $in):array {
    if($m==='ozon'){
        $offer=cm_text($in['offer']);
        $r=cm_api($m,$shop,'POST','/v5/product/info/prices',['filter'=>['offer_id'=>[$offer]],'limit'=>1]);
        $i=$r['items'][0]??[]; $c=$i['commissions']??[];
        cm_require(($i['offer_id']??null)===$offer&&isset($c['sales_percent_fbs'],$c['fbs_direct_flow_trans_max_amount'],$c['fbs_deliv_to_customer_amount']),'Ozon не вернул тариф FBS по этому артикулу.');
        return ['commission'=>$c['sales_percent_fbs'],'logistics'=>cm_decimal(cm_cents($c['fbs_direct_flow_trans_max_amount'])+cm_cents($c['fbs_deliv_to_customer_amount'])+cm_cents($c['fbs_first_mile_max_amount']??0))];
    }
    if($m==='wb'){
        $r=cm_api($m,$shop,'GET','/api/v1/tariffs/commission?locale=ru');
        foreach($r['report']??[] as $row) if((int)$row['subjectID']===(int)$in['category']&&isset($row['kgvpMarketplace'])) return ['commission'=>$row['kgvpMarketplace']];
        throw new DomainException('Проверьте ID предмета Wildberries. Комиссия FBS не найдена.');
    }
    cm_require($m==='ym','Выберите Wildberries, Ozon или Маркет.');
    $f=cm_feed($m,$shop);
    $offer=['categoryId'=>cm_int($in['category'],1,2147483647),'price'=>cm_cents($in['price'])/100];
    foreach(['length','width','height','weight'] as $k) $offer[$k]=cm_int($in[$k],1)/($k==='weight'?1000:1);
    cm_require($offer['price']>0,'Укажите цену продажи.');
    $r=cm_api('ym',$shop,'POST','/v2/tariffs/calculate',['parameters'=>['campaignId'=>(int)$f['campaign']],'offers'=>[$offer]]);
    $rows=$r['result']['offers'][0]['tariffs']??[];
    cm_require($rows,'Маркет не вернул тарифы. Проверьте габариты и категорию.');
    $total=0;
    foreach($rows as $row){cm_require(($row['currency']??'RUB')==='RUB','Поддерживаются тарифы в рублях.');$total+=cm_cents($row['amount']);}
    return ['commission'=>0,'logistics'=>cm_decimal($total),'acquiring'=>0];
}


function cm_avito_label(array $order):string {
    $task=q_val('SELECT task FROM cm_label WHERE sale=?',[$order['id']]);
    if(!$task){
        $r=cm_api('avito',$order['shop'],'POST','/order-management/1/orders/labels',['orderIDs'=>[$order['remote']]]);
        $task=cm_text($r['taskID']??'');
        q('INSERT OR IGNORE INTO cm_label(sale,task) VALUES(?,?)',[$order['id'],$task]);
    }
    return cm_api('avito',$order['shop'],'GET','/order-management/1/orders/labels/'.rawurlencode($task).'/download',null,true);
}
