<?php
if (!defined('AVTOM')) exit;

function cm_admin_action(array $v,string $actor):array {
    $op=(string)($v['task']??'');
    $id=(int)($v['id']??0);
    $shop=(int)($v['shop']??0);$m=(string)($v['market']??'');
    if(str_starts_with($op,'supply_'))return cm_supply_action($v,$actor);
    if(str_starts_with($op,'dispatch_'))return cm_dispatch_action($v,$actor);
    if(str_starts_with($op,'fulfill_'))return cm_fulfill_action($v,$actor);
    if(!is_owner())cm_require(in_array($op,['pick','state','print','reply','reply_draft','reply_cancel','stock','return','parcel'],true),'Это действие доступно владельцу.');
    if(str_starts_with($op,'rates_'))return cm_rate_action($v,$actor);
    if(str_starts_with($op,'cf_'))return cm_cf_action($v,$actor);
    if(str_starts_with($op,'stock_guard_'))return cm_stock_guard_action($v,$actor);
    if(str_starts_with($op,'watch_'))return cm_watch_change($v,$actor);
    if($op==='queue_poll')return cm_queue_poll($v,$actor);
    if(str_starts_with($op,'ozon_delivery_'))return cm_ozon_delivery_action($v,$actor);
    if(str_starts_with($op,'media_set_'))return cm_media_set_action($v,$actor);
    if($op==='yoo_receipts')return cm_yoo_receipts_action($v,$actor);
    if($op==='receipt_review')return cm_receipt_action($v,$actor);
    if(str_starts_with($op,'procurement_'))return cm_procurement_action($v,$actor);
    if(str_starts_with($op,'package_'))return cm_package_action($v,$actor);
    if(str_starts_with($op,'supplier_rest_'))return cm_supplier_rest_action($v,$actor);
    if($op==='preview'&&isset($v['search_option'])){
        $v['task']='listing_options';$v['attribute']=cm_listing_id($v['search_option']);
        $terms=preg_split('/\R/u',(string)($v['params'][$v['attribute']]??''));
        $v['term']=trim(end($terms));
        return cm_listing_action($v,$actor);
    }
    if(str_starts_with($op,'listing_'))return cm_listing_action($v,$actor);
    if(str_starts_with($op,'points_'))return cm_points_action($v,$actor);
    if(str_starts_with($op,'payback_'))return cm_payback_action($v,$actor);
    if(str_starts_with($op,'inventory_'))return cm_inventory_action($v,$actor);
    if(str_starts_with($op,'fbo_'))return cm_fbo_action($v,$actor);
    if(str_starts_with($op,'conn_'))return cm_connections_action($v,$actor);
    if(str_starts_with($op,'wh_'))return cm_warehouse_action($v,$actor);
    if(str_starts_with($op,'plan_'))return cm_plan_action($v,$actor);
    if(str_starts_with($op,'mkt_'))return cm_marketing_action($v,$actor);
    if(str_starts_with($op,'charge_'))return cm_charge_action($v,$actor);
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
                cm_pick_single_guard($id,$v);
                cm_require(in_array($o['state'],['new','packing'],true),'Заказ больше не на сборке.');
                foreach(q_all('SELECT * FROM cm_line WHERE sale=?',[$id]) as $line){
                    q_upd('cm_line',['picked'=>isset($v['picked'][$line['id']])?$line['qty']:0],$line['id']);
                }
                if($o['state']==='new')cm_state($id,'packing',$actor);
                cm_log('Лист подбора',"№$id",$actor);
            });break;
        case 'state':
            cm_tx(function()use($id,$v,$actor){
                if(in_array($v['state']??'',['packing','packed'],true))
                    cm_require(!cm_pick_active($id),'Заказ уже в группе подбора. Откройте её для продолжения.');
                cm_state($id,$v['state'],$actor);
            });break;
        case 'print':return cm_dispatch_confirm($v,$actor);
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
        case 'reply':case 'reply_draft':case 'reply_cancel':case 'reply_settle':
            return cm_reply_action($v,$actor);
        case 'template':
            q('INSERT INTO cm_template(title,body) VALUES(?,?) ON CONFLICT(title) DO UPDATE SET body=excluded.body',[cm_text($v['title'],80),cm_text($v['body'],1500)]);break;
        case 'coupon':cm_coupon($v['code'],$v['percent'],$v['expires'],cm_int($v['quota'],1));break;
        case 'campaign':throw new DomainException('Сначала проверьте получателей и бюджет в разделе рассылок.');
        case 'bonus':
            $points=cm_cents($v['bonus']);cm_require($points>0,'Укажите сумму.');
            cm_entry($id,null,'Бонус от магазина',0,$points,'gift:'.$id.':'.cm_text($v['nonce'],32));break;
        case 'retry':
            cm_require(!empty($v['checked']),'Сначала убедитесь, что операция ещё не выполнена.');
            cm_retry_job($id,$actor);
            return ['text'=>'Операция снова в очереди.'];
        case 'parcel':case 'delivery':case 'shipping_quote':case 'shipping_status':case 'shipping_reconcile':
            return cm_shipping_action($v,$actor);
        case 'card_edit':
            $d=cm_card_edit($id,cm_int($v['draft'],1,2147483647),$v,$actor);
            return ['redirect'=>cm_page('cards').'?sku='.rawurlencode(cm_item($id)['sku']).'&draft='.$d,'text'=>'Новая версия сохранена. Текст на сайте не изменился.'];
        case 'creative':
            $d=cm_creative($id,isset($v['ai']),cm_int($v['count'],5,7),$v);
            return ['redirect'=>cm_page('cards').'?sku='.rawurlencode(cm_item($id)['sku']).'&draft='.$d,'text'=>'Макет готов. Сверьте с исходными данными.'];
        case 'preview':
            $json=cm_text($v['fields']??'',24000,true)?:'{}';
            $fields=json_decode($json,true,20);
            cm_require(is_array($fields)&&str_starts_with($json,'{'),'Проверьте формат полей API. Для обычной формы очистите расширенные настройки.');
            $input=['price'=>$v['price']]+cm_listing_prepare($id,$m,$shop,$v,$fields);
            foreach(['weight','length','width','height'] as $k)if(($v[$k]??'')!=='')$input['package'][$k]=cm_int($v[$k],1,500000);
            if(!empty($v['barcode']))$input['barcode']=cm_text($v['barcode'],32);
            if(($v['vat']??'')!=='')$input['vat']=$v['vat'];
            if(!empty($v['draft']))$input['draft']=cm_int($v['draft'],1,2147483647);
            $input+=cm_media_selection($id,$v,true);
            $payload=cm_publication($id,$m,$shop,$input);
            $images=cm_media_images($id,$input);
            $token=cm_id();
            $_SESSION['cm_preview']=['token'=>$token,'market'=>$m,'shop'=>$shop,'product'=>$id,'input'=>$input,'digest'=>cm_publication_digest($id,$m,$input,$payload),'at'=>time(),'actor'=>$actor];
            return compact('payload','token','m','shop','images','input');
        case 'publish':
            $job=$_SESSION['cm_preview']??[];
            cm_require($job&&hash_equals($job['token'],$v['token'])&&time()-$job['at']<1800,'Повторите предпросмотр карточки.');
            cm_media_confirm($job,$v);
            cm_require(!empty(cm_feed($job['market'],$job['shop'])['publish']),'Публикация в этом магазине не подключена.');
            cm_tx(function()use($job){
                $uniq='publish:'.$job['market'].':'.$job['shop'].':'.$job['digest'];
                $state=q_val('SELECT state FROM cm_job WHERE uniq=?',[$uniq]);
                cm_require(!$state,match($state){
                    'done'=>'Эта версия уже принята площадкой. Проверьте её статус в магазине.',
                    'review'=>'Задание уже есть в очереди. Проверьте ответ площадки перед повтором.',
                    default=>'Эта версия уже в очереди. Повторное задание не создано.'});
                $data=cm_publication($job['product'],$job['market'],$job['shop'],$job['input']);
                cm_require(hash_equals($job['digest'],cm_publication_digest($job['product'],$job['market'],$job['input'],$data)),
                    'Карточка изменилась. Заново проверьте её перед отправкой.');
                cm_queue('publish',$uniq,$job);
                cm_publication_record($job,'queued');
            });
            unset($_SESSION['cm_preview']);
            return ['text'=>'Карточка в очереди. Проверьте приём задания и модерацию у площадки.'];
        default:throw new DomainException('Проверьте выбранную операцию.');
    }
    cm_log($op,(string)$id,$actor);
    return [];
}
