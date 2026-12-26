<?php
if (!defined('AVTOM')) exit;

function cm_admin_action(array $v,string $actor):array {
    $op=(string)($v['task']??'');
    $id=(int)($v['id']??0);
    $shop=(int)($v['shop']??0);$m=(string)($v['market']??'');
    if(str_starts_with($op,'fulfill_'))return cm_fulfill_action($v,$actor);
    if(!is_owner())cm_require(in_array($op,['pick','state','print','reply','stock','request','return','parcel'],true),'Это действие доступно владельцу.');
    if(str_starts_with($op,'conn_'))return cm_connections_action($v,$actor);
    if(str_starts_with($op,'wh_'))return cm_warehouse_action($v,$actor);
    if(str_starts_with($op,'fin_'))return cm_fin_action($v,$actor);
    switch($op){
        case 'stock':
            cm_tx(function()use($id,$v,$actor){
                $old=q_one('SELECT * FROM cm_stock WHERE product=?',[$id]);
                if(is_owner()&&array_key_exists('seen_price',$v))
                    cm_require((string)$v['seen_price']===(string)($old['price']??''),'Цена уже изменилась. Обновите страницу перед сохранением.');
                $price=is_owner()?(($v['price']??'')!==''?cm_cents($v['price']):null):($old['price']??null);
                cm_stock($id,cm_int($v['qty']),cm_int($v['buffer']),$price,$actor,cm_int($v['rev']));
            });
            return ['text'=>'Остаток записан. Для выбранных каналов созданы задания.'];
        case 'link':
            cm_link($id,$m,$shop,$v['remote'],$v['warehouse'],isset($v['enabled']));break;
        case 'toggle':throw new DomainException('Привязка могла измениться. Откройте остатки заново и проверьте площадку.');
        case 'supplier':
            $id=cm_supplier($v);break;
        case 'offer':
            cm_offer((int)$v['supplier'],$v);break;
        case 'refresh':
            cm_supplier_load((int)$v['supplier'],$v['sku'],$v['brand']);break;
        case 'draft':
            $product=cm_product_draft($id);
            return ['redirect'=>'/admin/products/'.$product,'text'=>'Черновик создан. Проверьте характеристики, бренд, фотографии и категорию.'];
        case 'part':
            cm_part($id,cm_int($v['offer'],1),cm_int($v['units'],0,1000));break;
        case 'estimate':case 'tariff':
            return cm_fin_estimate($v,$actor);
        case 'pick':
            cm_tx(function()use($id,$v,$actor){
                $o=cm_order($id);
                cm_require(in_array($o['state'],['new','packing'],true),'Заказ больше не на сборке.');
                foreach(q_all('SELECT * FROM cm_line WHERE sale=?',[$id]) as $line){
                    q_upd('cm_line',['picked'=>isset($v['picked'][$line['id']])?$line['qty']:0],$line['id']);
                }
                if($o['state']==='new')cm_state($id,'packing',$actor);
                cm_log('Лист подбора',"№$id",$actor);
            });break;
        case 'state':
            cm_state($id,$v['state'],$actor);break;
        case 'print':
            cm_order($id);
            cm_require(in_array($v['kind'],['Товарная','Транспортная','Лист подбора'],true),'Выберите документ.');
            q_ins('cm_print',['sale'=>$id,'kind'=>$v['kind'],'actor'=>$actor,'created'=>time()]);break;
        case 'payment_check':
            return ['text'=>cm_reconcile_payment($id,cm_int($v['payment_id']??'',1,2147483647),$v['external']??'',$actor)];
        case 'cash':
            cm_tx(function()use($id,$actor,$v){
                $o=cm_order($id);
                cm_require($o['method']==='offline'&&$o['payment']==='pending'&&$o['state']!=='cancelled','Проверьте способ и статус оплаты.');
                cm_paid($id,cm_cents($v['amount']),'Оплата при получении · '.$actor);
            });break;
        case 'refund':
            cm_cancel_refund($id,$v['ref'],$actor);break;
        case 'discount':
            cm_discount($id,cm_cents($v['discount']),$actor);break;
        case 'return':
            cm_require(($v['state']??'')!=='closed','Проверьте возврат денег и поступление товара.');
            cm_return_update($id,$v['state'],$actor);break;
        case 'reply':
            cm_reply($id,$v['answer']);return ['text'=>'Ответ в очереди. Статус изменится после подтверждения площадки.'];
        case 'template':
            q('INSERT INTO cm_template(title,body) VALUES(?,?) ON CONFLICT(title) DO UPDATE SET body=excluded.body',[cm_text($v['title'],80),cm_text($v['body'],1500)]);break;
        case 'coupon':cm_coupon($v['code'],$v['percent'],$v['expires'],cm_int($v['quota'],1));break;
        case 'campaign':
            cm_require(isset($v['confirm']),'Подтвердите рассылку.');
            $n=cm_campaign($v['batch'],$v['subject'],$v['body'],$v['code'],cm_cents($v['bonus']));
            cm_log('Рассылка',"$n получателей",$actor);
            return ['text'=>"Писем поставлено в очередь — $n."];
        case 'bonus':
            $points=cm_cents($v['bonus']);cm_require($points>0,'Укажите сумму.');
            cm_entry($id,null,'Бонус от магазина',0,$points,'gift:'.$id.':'.cm_text($v['nonce'],32));break;
        case 'retry':
            cm_require(!empty($v['checked']),'Сначала убедитесь, что операция ещё не выполнена.');
            q("UPDATE cm_job SET state='pending', next=?, error='',attempts=0 WHERE id=? AND state='review'",[time(),$id]);break;
        case 'request':
            q_upd('cm_request',['state'=>'done'],$id);break;
        case 'parcel':
            $o=cm_order($id);
            cm_require($o['market']==='site'&&$o['delivery']!=='pickup'&&!$o['tracking'],'Проверьте доставку.');
            $phone=preg_replace('/[\s()\-]/','',$v['phone']);
            cm_require(preg_match('/^\+[1-9]\d{9,14}$/D',$phone),'Проверьте номер получателя с кодом страны.');
            q('INSERT OR REPLACE INTO cm_parcel(sale,recipient,phone,length,width,height,weight) VALUES(?,?,?,?,?,?,?)',
                [$id,cm_text($v['recipient'],80),$phone,cm_int($v['length'],1,500),cm_int($v['width'],1,500),cm_int($v['height'],1,500),cm_int($v['weight'],1,100000)]);
            break;
        case 'delivery':
            $o=cm_order($id);
            cm_require(q_val('SELECT sale FROM cm_parcel WHERE sale=?',[$id])&&$o['state']==='packed'&&$o['payment']==='paid'&&!$o['tracking'],'Сначала сохраните данные посылки и проверьте оплату и сборку.');
            cm_queue('delivery',"delivery:$id",compact('id'));break;
        case 'card_edit':
            $d=cm_card_edit($id,cm_int($v['draft'],1,2147483647),$v,$actor);
            return ['redirect'=>cm_page('cards').'?sku='.rawurlencode(cm_item($id)['sku']).'&draft='.$d,'text'=>'Новая версия сохранена. Текст на сайте не изменился.'];
        case 'creative':
            $d=cm_creative($id,isset($v['ai']),cm_int($v['count'],5,7));
            return ['redirect'=>cm_page('cards').'?sku='.rawurlencode(cm_item($id)['sku']).'&draft='.$d,'text'=>'Макет готов. Сверьте с исходными данными.'];
        case 'preview':
            $fields=json_decode($v['fields']??'{}',true);
            cm_require(is_array($fields),'Проверьте формат характеристик.');
            $input=['price'=>$v['price'],'fields'=>$fields];
            foreach(['weight','length','width','height'] as $k)if(($v[$k]??'')!=='')$input['package'][$k]=cm_int($v[$k],1,500000);
            if(!empty($v['barcode']))$input['barcode']=cm_text($v['barcode'],32);
            if(($v['vat']??'')!=='')$input['vat']=$v['vat'];
            if(!empty($v['draft']))$input['draft']=cm_int($v['draft'],1,2147483647);
            $payload=cm_publication($id,$m,$shop,$input);
            $token=cm_id();
            $_SESSION['cm_preview']=['token'=>$token,'market'=>$m,'shop'=>$shop,'product'=>$id,'input'=>$input,'digest'=>hash('sha256',cm_json($payload)),'at'=>time()];
            return compact('payload','token','m','shop');
        case 'publish':
            $job=$_SESSION['cm_preview']??[];
            cm_require($job&&hash_equals($job['token'],$v['token'])&&time()-$job['at']<1800,'Повторите предпросмотр карточки.');
            cm_require(!empty(cm_feed($job['market'],$job['shop'])['publish']),'Публикация в этом магазине не подключена.');
            cm_queue('publish','publish:'.$job['market'].':'.$job['shop'].':'.$job['digest'],$job);
            unset($_SESSION['cm_preview']);
            return ['text'=>'Карточка в очереди. Проверьте приём задания и модерацию у площадки.'];
        default:throw new DomainException('Проверьте выбранную операцию.');
    }
    cm_log($op,(string)$id,$actor);
    return [];
}
