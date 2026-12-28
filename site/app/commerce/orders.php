<?php
if (!defined('AVTOM')) exit;

function cm_enqueue_stock(int $product):void {
    shop_sale_reset();
    $rev=q_val('SELECT revision FROM cm_stock WHERE product=?',[$product]);
    if(!$rev) return;
    foreach(q_all('SELECT * FROM cm_link WHERE product=? AND enabled=1',[$product]) as $link){
        $id=$link['id'];
        $ctx=cm_stock_guard_context($link['market'].'.'.$link['shop']);
        $payload=['link'=>$id,'revision'=>$rev,'account'=>cm_stock_guard_token($link,$ctx)];
        if($link['market']==='ym')$payload['ym_route']=cm_inventory_route_stamp($link);
        cm_queue('stock',"stock:$id:$rev",$payload);
    }
}
function cm_link_location(string $market,int $shop,string $warehouse,bool $enabled):void {
    if($market==='avito')return;
    $feed=cm_cfg('channels',[])["$market.$shop"]??[];
    $location=$feed[$market==='ym'?'campaign':'warehouse']??0;
    if($location&&(!empty($feed['order'])||($enabled&&!empty($feed['stock']))))
        cm_require($warehouse===(string)$location,'Склад или кампания не совпадают с настройками магазина. Проверьте «Подключения».');
}
function cm_link_values(string $market,int $shop,string $remote,string $warehouse):array {
    cm_scope($market,$shop);
    $remote=cm_text($remote,100);
    $warehouse=cm_text($warehouse,40,!in_array($market,['ozon','wb','ym'],true));
    cm_require(!in_array($market,['wb','avito'])||ctype_digit($remote),'Требуется числовой идентификатор варианта или объявления.');
    cm_require($warehouse===''||(ctype_digit($warehouse)&&(int)$warehouse>0),'Укажите положительный ID склада или кампании.');
    cm_require(!in_array($market,['wb','avito'],true)||(int)$remote>0,'Проверьте ID товара на площадке.');
    if($warehouse!=='')cm_inventory_id($warehouse);
    if(in_array($market,['wb','avito'],true))cm_inventory_id($remote);
    return [$remote,$warehouse];
}
function cm_link(int $product,string $market,int $shop,string $remote,string $warehouse,bool $enabled):void {
    [$remote,$warehouse]=cm_link_values($market,$shop,$remote,$warehouse);
    cm_tx(function()use($product,$market,$shop,$remote,$warehouse,$enabled){
        $old=q_one('SELECT * FROM cm_link WHERE market=? AND shop=? AND (remote=? OR product=?)',[$market,$shop,$remote,$product]);
        cm_require(!$old||($old['product']===$product&&$old['remote']===$remote&&$old['warehouse']===$warehouse),'Привязка уже существует. Проверьте магазин, склад и ID товара.');
        if(!$old||$enabled){
            cm_conn_read(true);
            cm_link_location($market,$shop,$warehouse,$enabled);
        }
        if($old) q_upd('cm_link',['enabled'=>(int)$enabled,'binding_rev'=>$old['binding_rev']+1],$old['id']);
        else {
            $id=q_ins('cm_link',compact('product','market','shop','remote','warehouse')+['enabled'=>(int)$enabled]);
            if($enabled)cm_stock_guard_initial($id);
        }
        q('UPDATE cm_stock SET revision=revision+1 WHERE product=?',[$product]);
        cm_enqueue_stock($product);
    });
}
function cm_stock(int $product,int $qty,int $buffer,?int $price,string $actor,?int $expected=null):void {
    cm_int($qty);cm_int($buffer);
    if($price!==null)cm_int($price,1,1000000000);
    cm_tx(function()use($product,$qty,$buffer,$price,$actor,$expected){
        cm_package_physical($product);
        $old=q_one('SELECT * FROM cm_stock WHERE product=?',[$product]);
        cm_require($expected===null||$expected===($old['revision']??0),'Пока вы редактировали остаток, он изменился. Сверьте количество и сохраните ещё раз.');
        q('INSERT INTO cm_stock(product,qty,buffer,price,revision,updated) VALUES(?,?,?,?,1,?)
            ON CONFLICT(product) DO UPDATE SET qty=excluded.qty,buffer=excluded.buffer,price=excluded.price,revision=revision+1,updated=excluded.updated',
            [$product,$qty,$buffer,$price,time()]);
        q_ins('cm_movement',compact('product','actor','qty')+['reason'=>'Установка остатка','delta'=>$qty-($old['qty']??0),'created'=>time()]);
        cm_enqueue_stock($product);
        if(!$old||$old['qty']!==$qty||$old['buffer']!==$buffer)cm_package_dependents($product);
    });
}
// Negative quantity is an external oversale. Keep the debt for correct compensation, publish zero.
function cm_move(int $product,int $delta,string $reason,string $actor,bool $external=false):void {
    cm_package_physical($product);
    $s=q_one('SELECT * FROM cm_stock WHERE product=?',[$product]);
    cm_require($s,'Остаток ещё не задан. Откройте раздел «Остатки».');
    $qty=$s['qty']+$delta;
    cm_require($external||$delta>0||$qty>=$s['buffer'],'Доступное количество изменилось. Обновите корзину.');
    q('UPDATE cm_stock SET qty=?,revision=revision+1,updated=? WHERE product=?',[$qty,time(),$product]);
    q_ins('cm_movement',compact('product','delta','qty','reason','actor')+['created'=>time()]);
    cm_enqueue_stock($product);
    if($delta)cm_package_dependents($product);
}
function cm_balance(int $customer):array {
    return q_one('SELECT COALESCE(SUM(amount),0) money,COALESCE(SUM(bonus),0) points FROM cm_ledger WHERE customer=?',[$customer]);
}
function cm_entry(int $customer,?int $sale,string $kind,int $amount,int $bonus,string $ref):void {
    q('INSERT INTO cm_ledger(customer,sale,kind,amount,bonus,ref,created) VALUES(?,?,?,?,?,?,?) ON CONFLICT(ref) DO NOTHING',
        [$customer,$sale,$kind,$amount,$bonus,$ref,time()]);
}
function cm_methods():array {
    $methods=['offline'=>'Оплата при получении'];
    foreach(['yoo'=>'Карта','sbp'=>'СБП • QR-код','yandex'=>'Яндекс Пэй','ozon-checkout'=>'Ozon Pay Checkout','ozon'=>'Ozon Pay'] as $id=>$label)
        if(cm_ready_payment($id))$methods[$id]=$label;
    return $methods;
}
function cm_delivery():array {
    $all=['pickup'=>['label'=>'Самовывоз','price'=>0]];
    if(count(cm_methods())<=1||cm_cfg('network')!==true)return $all;
    foreach(cm_cfg('delivery',[]) as $k=>$d){
        if(empty($d['enabled'])||(($d['driver']??'')==='cdek-v2'&&!cm_cdek_ready($d)))continue;
        if(!empty($d['dynamic_points'])&&!cm_points_active($k,$d))continue;
        $all[$k]=['label'=>cm_text($d['label']),'price'=>cm_cents($d['price'])];
    }
    return $all;
}
function cm_quote(int $customer,array $in,?array $verified=null):array {
    $cart=$in['items']??[];
    cm_require(is_array($cart)&&count($cart)>0&&count($cart)<=100,'Выберите от 1 до 100 позиций в корзине.');
    $items=[];
    foreach($cart as $item) {
        $id=cm_int($item['id']??0,1,2147483647);
        $items[$id]=cm_int(($items[$id]??0)+cm_int($item['qty']??0,1,99),1,99);
    }
    ksort($items);
    $all=products_all(false,true,array_keys($items),false);
    $lines=[];$subtotal=0;$packages=[];
    foreach($items as $product=>$qty){
        $p=$all[$product]??null;
        cm_require($p&&$p['published'],'Товар недоступен. Вернитесь в корзину и проверьте список.');
        $s=q_one('SELECT * FROM cm_sale_stock WHERE product=?',[$product]);
        if(!empty($s['package_version']))$packages[$product]=$s['package_version'];
        $price=$s['price']??(int)round(100*($p['site_offer']['current']??0));
        cm_require($price>0&&$s&&$qty<=$s['qty']-$s['buffer'],'По артикулу '.$p['sku'].' нужно уточнить цену или наличие. Уменьшите количество или оставьте заявку в корзине.');
        if(isset($in['supply']))$price=cm_supply_price($customer,$in,$product,$qty);
        $lines[]=compact('product','qty','price')+['sku'=>$p['sku'],'title'=>$p['name']];
        $subtotal+=$price*$qty;
    }
    if($packages)cm_package_cart($items,$packages);
    cm_require($subtotal<=1000000000,'Разделите заказ на несколько частей.');
    $delivery=cm_text($in['delivery']??'pickup',80);$method=cm_text($in['method']??'offline',40);
    // Older internal callers can still generate a quote without submitting a contact form.
    $contact=array_key_exists('recipient',$in)||array_key_exists('phone',$in);
    $recipient=$contact?cm_recipient($in['recipient']??''):'';
    $phone=$contact?cm_phone($in['phone']??''):'';
    $routes=cm_delivery();
    cm_require(isset(cm_methods()[$method],$routes[$delivery]),'Выберите доступные способы оплаты и доставки.');
    cm_require($delivery==='pickup'||$method!=='offline','Для доставки выберите онлайн-оплату. Оплатить при получении можно при самовывозе.');
    $freight=$routes[$delivery]['price'];
    $route=cm_cfg('delivery',[])[$delivery]??[];
    $chosen=!empty($route['dynamic_points'])?cm_point_choice($customer,$delivery,$in,$route):null;
    $point=$chosen['code']??cm_shipping_point($route);
    $shipping_postcode='';
    if(($route['driver']??'')==='cdek-v2'&&!$point){
        $shipping_postcode=cm_shipping_postcode($in['shipping_postcode']??'');
    }
    $delivery_label=$routes[$delivery]['label'];
    $address=$delivery==='pickup'?trim((string)site('address')):($point?$delivery_label.' · ПВЗ '.$point:cm_address($in['address']??''));
    if($chosen)$address=$chosen['address'].' · ПВЗ '.$point;
    if($shipping_postcode!=='')cm_require(mb_strlen($address)<=255,'Для СДЭК сократите адрес до 255 символов.');
    $discount=0;$coupon=mb_strtoupper(cm_text($in['coupon']??'',32,true));
    if($coupon!=='') {
        $rule=q_one('SELECT * FROM cm_coupon WHERE code=? AND expires>=? AND quota>0',[$coupon,time()]);
        cm_require($rule&&!q_val('SELECT sale FROM cm_use WHERE code=? AND customer=?',[$coupon,$customer]),'Промокод недействителен или уже использован.');
        $discount=intdiv($subtotal*$rule['bp'],10000);
    }
    $bonus=cm_cents(($in['bonus']??'')?:0);
    cm_require($bonus<=min($subtotal-$discount,cm_balance($customer)['points']),'Проверьте сумму списания бонусов.');
    $total=$subtotal-$discount-$bonus+$freight;
    if(($route['driver']??'')==='cdek-v2')cm_require($total>$freight,
        'Для СДЭК нужна положительная стоимость товаров. Уменьшите списание бонусов или выберите самовывоз.');
    $quote=compact('lines','subtotal','discount','bonus','coupon','delivery','delivery_label','recipient','phone','address','shipping_postcode','freight','method','total');
    if($delivery!=='pickup'&&!$chosen)$quote['route_ref']=cm_shipping_route_ref($route);
    if($packages)$quote['packages']=$packages;
    if($chosen)$quote=cm_point_rate($customer,$quote,$in,$route,$chosen,$verified);
    if($method!=='offline'&&$quote['total']>0)cm_billing_basket($quote+compact('customer'),cm_payment_config($method));
    return $quote;
}
function cm_notify(int $id,string $event):void {
    $o=q_one('SELECT * FROM cm_order WHERE id=?',[$id]);
    if(!$o['customer']) return;
    cm_phone_notify($o,$event);
    cm_notice_order($o,$event);
}
function cm_checkout_existing(int $customer,$nonce):?int {
    cm_require($customer>0&&is_string($nonce)&&preg_match('/^[a-f0-9]{32}$/D',$nonce),'Откройте корзину заново.');
    return q_val("SELECT id FROM cm_order WHERE customer=? AND market='site' AND shop=0 AND remote=?",[$customer,$customer.'-'.$nonce]);
}
function cm_checkout(int $customer,array $input,string $nonce,string $check):int {
    if($id=cm_checkout_existing($customer,$nonce))return $id;
    $verified=null;
    if(!empty(cm_cfg('delivery',[])[$input['delivery']??'']['dynamic_points'])){
        $verified=cm_quote($customer,$input);
        cm_require(hash_equals(hash('sha256',cm_json($verified)),$check),'Тариф, срок или состав заказа изменились. Проверьте итог ещё раз.');
    }
    return cm_tx(function()use($customer,$input,$nonce,$check,$verified){
        $remote=$customer.'-'.$nonce;
        if($id=cm_checkout_existing($customer,$nonce))return $id;
        cm_require(q_val('SELECT verified FROM cm_customer WHERE id=?',[$customer]),'Подтвердите почту в личном кабинете.');
        cm_conn_read(true);
        $quote=cm_quote($customer,$input,$verified);
        cm_require(hash_equals(hash('sha256',cm_json($quote)),$check),'Данные заказа изменились. Сверьте получателя, товары и итог ещё раз.');
        $lines=$quote['lines'];unset($quote['lines'],$quote['packages']);
        $sale=q_ins('cm_order',$quote+compact('remote','customer')+['market'=>'site','shop'=>0,'state'=>'new','version'=>1,
            'payment'=>$quote['total']?'pending':'paid','created'=>time(),'updated'=>time()]);
        foreach($lines as $l){
            $line=q_ins('cm_line',['sale'=>$sale]+$l);
            cm_package_reserve($line,$l,$sale,'Сайт');
        }
        if($code=$quote['coupon']){
            cm_require(q('UPDATE cm_coupon SET quota=quota-1 WHERE code=? AND quota>0',[$code])->rowCount(),'Лимит промокода исчерпан.');
            q_ins('cm_use',compact('customer','code','sale'));
        }
        if($quote['bonus']) cm_entry($customer,$sale,'Списание бонусов',0,-$quote['bonus'],"use:$sale");
        if(isset($input['supply']))cm_supply_purchased($customer,$input,$sale);
        cm_notify($sale,'Заказ принят');
        return $sale;
    });
}
function cm_order(int $id,?int $customer=null):array {
    $o=q_one('SELECT * FROM cm_order WHERE id=?',[$id]);
    cm_require($o&&($customer===null||$o['customer']===$customer),'Заказ не найден.');
    return $o;
}
function cm_paid(int $sale,int $amount,string $ref):void {
    cm_tx(function()use($sale,$amount,$ref){
        $o=cm_order($sale);
        cm_require($o['customer']&&$o['total']===$amount&&$amount>0,'Сумма не совпадает с заказом. Обратитесь к специалисту.');
        if(in_array($o['payment'],['paid','refund_due','refunded'],true)) return;
        $cancelled=$o['state']==='cancelled';
        q_upd('cm_order',['payment'=>$cancelled?'refund_due':'paid','updated'=>time()],$sale);
        cm_entry($o['customer'],$sale,'Поступление',$amount,0,"in:$sale");
        if(!$cancelled)cm_entry($o['customer'],$sale,'Оплата заказа',-$amount,0,"out:$sale");
        cm_log('Оплата подтверждена',"$sale / $ref");
        cm_notify($sale,$cancelled?'Оплата после отмены. Проверяем возврат':'Оплата получена');
    });
}
function cm_cancel(array $o,string $actor):void {
    $sale=$o['id'];$o=cm_order($sale);
    if($o['state']==='cancelled')return;
    cm_require(!cm_dispatch_active($sale),'В заказе есть отметка передачи. Проверьте фактическое возвращение посылки и снимите отметку у владельца перед отменой.');
    foreach(q_all('SELECT * FROM cm_line WHERE sale=?',[$sale]) as $l) cm_package_restore($l,$l['qty'],"Отмена №$sale",$actor);
    if($o['coupon']){
        q('DELETE FROM cm_use WHERE sale=?',[$sale]);
        q('UPDATE cm_coupon SET quota=quota+1 WHERE code=?',[$o['coupon']]);
    }
    if($o['bonus']) cm_entry($o['customer'],$sale,'Восстановление бонусов',0,$o['bonus'],"undo:$sale");
    $paid=$o['payment']==='paid'&&$o['total']>0;
    if($paid)cm_entry($o['customer'],$sale,'Отмена заказа',$o['total'],0,"cancel:$sale");
    q_upd('cm_order',['payment'=>$paid?'refund_due':($o['market']==='site'?'void':'external'),'state'=>'cancelled','updated'=>time()],$sale);
    cm_notify($sale,'Заказ отменён');
}
function cm_state(int $id,string $state,string $actor):void {
    cm_tx(function()use($id,$state,$actor){
        $o=cm_order($id);
        $routes=['new'=>['packing','cancelled'],'packing'=>['packed','cancelled'],'packed'=>[$o['delivery']==='pickup'?'ready':'shipped','cancelled'],'ready'=>['done','cancelled'],'shipped'=>['done']];
        cm_require(in_array($state,$routes[$o['state']]??[],true),'Статус уже изменился. Проверьте заказ.');
        cm_require($o['market']==='site'||in_array($state,['packing','packed'],true),'Изменение статуса доставки нужно подтвердить на площадке.');
        if(in_array($state,['packing','packed'],true))cm_require(cm_pick_eligible($o),'Проверьте оплату и состояние заказа перед сборкой.');
        if($state==='packed')cm_require(!q_val('SELECT COUNT(*) FROM cm_line WHERE sale=? AND picked<>qty',[$id]),'Сначала отметьте все позиции в листе подбора.');
        if($o['market']==='site'&&$o['delivery']!=='pickup')cm_shipping_transition($o,$state);
        if($state==='cancelled')cm_cancel($o,$actor);
        else {
            if($state==='done'||(in_array($state,['shipped','ready'],true)&&$o['method']!=='offline'))cm_require($o['payment']==='paid','Сначала проверьте оплату.');
            q_upd('cm_order',['state'=>$state,'updated'=>time()],$id);
            cm_notify($id,CM_STATE[$state]);
        }
        cm_log(CM_STATE[$state],"№$id",$actor);
    });
}
// A second tab, double click or retry must never add a second discount to the same quote.
function cm_discount_apply(int $sale,array $v,string $actor):void {
    cm_require(is_owner(),'Изменить сумму может владелец.');
    cm_tx(function()use($sale,$v,$actor){
        $o=cm_order($sale);
        cm_require(in_array($v['seen_total']??null,[$o['total'],(string)$o['total']],true)
            &&in_array($v['seen_discount']??null,[$o['discount'],(string)$o['discount']],true),
            'Сейчас к оплате '.cm_rub($o['total']).'. Дополнительную скидку не применили. Обновите заказ и проверьте сумму.');
        cm_discount($sale,cm_cents($v['discount']??''),$actor);
    });
}
function cm_discount(int $sale,int $amount,string $actor):void {
    cm_tx(function()use($sale,$amount,$actor){
        $o=cm_order($sale);
        cm_require($o['market']==='site'&&$o['payment']==='pending'&&!q_val('SELECT id FROM cm_payment WHERE sale=?',[$sale])&&$amount>0&&$amount<$o['total']-$o['freight'],'Проверьте скидку. Сумму можно снизить только до выставления счёта.');
        $changes=['discount'=>$o['discount']+$amount,'total'=>$o['total']-$amount,'updated'=>time()];
        if($o['method']!=='offline')cm_billing_basket($changes+$o,cm_payment_config($o['method']));
        q_upd('cm_order',$changes,$sale);
        cm_log('Дополнительная скидка '.cm_rub($amount),"№$sale",$actor);
        cm_notify($sale,'Итого '.cm_rub($o['total']-$amount));
    });
}
function cm_return(int $customer,int $line,int $qty,string $reason,?string $token=null):int {
    $reason=cm_text($reason,1200);
    cm_require($token===null||preg_match('/^[a-f0-9]{32}$/D',$token),'Откройте заявку на возврат заново.');
    return cm_tx(function()use($customer,$line,$qty,$reason,$token){
        $l=q_one('SELECT * FROM cm_line WHERE id=?',[$line]);
        $o=$l?cm_order($l['sale'],$customer):null;
        if($token!==null&&($prev=q_one('SELECT * FROM cm_return WHERE request_token=?',[$token]))){
            cm_require($o&&$prev['sale']===$o['id']&&$prev['line']===$line&&$prev['qty']===$qty&&$prev['reason']===$reason,
                'По этой форме уже есть другая заявка. Проверьте раздел «Возвраты».');
            return $prev['id'];
        }
        cm_require($o&&$o['state']==='done'&&$o['payment']==='paid','Возврат возможен по полученному заказу.');
        $pending=q_val("SELECT COALESCE(SUM(qty),0) FROM cm_return WHERE line=? AND state<>'rejected'",[$line]);
        cm_require($qty>0&&$qty<=$l['qty']-$pending,'Проверьте количество. По этой позиции уже есть заявка.');
        $id=q_ins('cm_return',compact('qty','line','reason')+['sale'=>$l['sale'],'request_token'=>$token,'state'=>'new','created'=>time(),'updated'=>time()]);
        cm_notify($l['sale'],"Заявка на возврат №$id принята");
        return $id;
    });
}
function cm_return_update(int $id,string $state,string $actor):void {
    cm_tx(function()use($id,$state,$actor){
        $r=q_one('SELECT * FROM cm_return WHERE id=?',[$id]);
        $next=['new'=>['approved','rejected'],'approved'=>['received','rejected'],'received'=>['closed']];
        cm_require($r&&in_array($state,$next[$r['state']]??[],true),'Проверьте статус заявки.');
        if($state==='closed')cm_require($r['restock']!==null&&q_val('SELECT 1 FROM cm_refund WHERE claim=? AND sale=? AND amount=? AND bonus=?',
            [$id,$r['sale'],$r['amount'],$r['bonus']]),'Сначала запишите осмотр и зарегистрируйте расчёт по заявке.');
        q_upd('cm_return',['state'=>$state,'updated'=>time()],$id);
        cm_log(CM_RET[$state],"Возврат №$id",$actor);
        cm_notify($r['sale'],"Возврат №$id — ".CM_RET[$state]);
    });
}
