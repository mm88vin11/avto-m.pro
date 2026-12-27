<?php
if (!defined('AVTOM')) exit;

const CM_SUPPLY_ACTIVE=['new','review','confirmed','ready'];
const CM_SUPPLY_STATE=[
    'new'=>'Ждём ответа','review'=>'Уточняем поставку','confirmed'=>'Поставка подтверждена','ready'=>'Можно оформить',
    'declined'=>'Покупатель отказался','rejected'=>'Поставка невозможна','purchased'=>'Заказ оформлен','done'=>'Обработан ранее'
];

function cm_request_offer(int $id):array {
    $sku=q_val('SELECT sku FROM cm_offer WHERE id=?',[$id]);
    foreach(cm_public_offers((string)$sku) as $o)if($o['id']===$id)return $o;
    throw new DomainException('Предложение больше недоступно. Повторите поиск по артикулу.');
}
function cm_supply_offer_stamp(array $o):string {
    return hash('sha256',cm_json([$o['id'],$o['sku'],$o['brand'],$o['title'],$o['qty'],$o['retail'],$o['eta']]));
}
function cm_supply_get(int $id,?int $customer=null):array {
    $r=q_one('SELECT * FROM cm_request WHERE id=?',[$id]);
    cm_require($r&&($customer===null||$r['customer']===$customer),'Запрос не найден.');
    return $r;
}
function cm_supply_open(array $r,array $in):void {
    cm_require(in_array($r['state'],CM_SUPPLY_ACTIVE,true)&&$r['sale']===null,'Запрос уже закрыт.');
    cm_require($r['revision']===cm_int($in['rev']??0,1,2147483647),'Ответ уже изменился. Откройте запрос заново.');
}
function cm_supply_record(array $r,string $actor,string $message='',bool $internal=false):void {
    q_ins('cm_request_history',[
        'request'=>$r['id'],'revision'=>$r['revision'],'state'=>$r['state'],'created'=>$r['updated'],
        'actor'=>$actor,'message'=>$message,'internal'=>(int)$internal,'agreed'=>$r['agreed'],
        'expected'=>$r['expected'],'expires'=>$r['expires']
    ]);
    cm_log($internal?'Создан черновик товара':CM_SUPPLY_STATE[$r['state']],"Запрос поставки №".$r['id'],$actor);
}
// Called only under cm_tx, after checking the revision. The draft is an internal event.
function cm_supply_change(array $r,array $patch,string $actor,string $message='',bool $internal=false):void {
    $patch['revision']=$r['revision']+1;
    $patch['updated']=time();
    q_upd('cm_request',$patch,$r['id']);
    cm_supply_record($patch+$r,$actor,$message,$internal);
}
function cm_supply_create(int $customer,array $in):int {
    return cm_tx(function()use($customer,$in){
        cm_require(q_val('SELECT verified FROM cm_customer WHERE id=?',[$customer]),'Подтвердите почту в личном кабинете.');
        $offer=cm_int($in['id']??0,1,2147483647);
        $qty=cm_int($in['qty']??0,1,99);
        $price=cm_int($in['price']??0,1,intdiv(1000000000,$qty));
        $nonce=cm_text($in['nonce']??'',32);
        cm_require(preg_match('/^[a-f0-9]{32}$/D',$nonce),'Откройте предложение заново.');
        $old=q_one('SELECT id,offer,qty,price FROM cm_request WHERE customer=? AND nonce=?',[$customer,$nonce]);
        if($old){
            cm_require($old['offer']===$offer&&$old['qty']===$qty&&$old['price']===$price,'Форма уже отправлена. Откройте свои запросы.');
            return $old['id'];
        }
        $o=cm_request_offer($offer);
        cm_require($qty<=$o['qty']&&$price===$o['retail']&&cm_supply_offer_stamp($o)===($in['offer_stamp']??null),
            'Предложение изменилось. Проверьте цену, количество и срок поставки.');
        $old=q_one("SELECT id,qty,price FROM cm_request WHERE customer=? AND offer=? AND state IN ('new','review','confirmed','ready') ORDER BY id DESC LIMIT 1",[$customer,$offer]);
        if($old){
            cm_require($old['qty']===$qty&&$old['price']===$price,'Уже есть запрос №'.$old['id'].'. Если нужны другие условия, сначала откажитесь от прежнего запроса.');
            return $old['id'];
        }
        $now=time();
        $id=q_ins('cm_request',compact('customer','offer','qty','price','nonce')+[
            'state'=>'new','created'=>$now,'updated'=>$now,'sku'=>$o['sku'],'brand'=>$o['brand'],'title'=>$o['title'],'days'=>$o['eta']
        ]);
        cm_supply_record(cm_supply_get($id),'Покупатель №'.$customer);
        return $id;
    });
}
// A proposal can only become a purchase of the very same article and brand. Never match by normalized code alone.
function cm_supply_items(array $requests):array {
    $codes=array_values(array_unique(array_column($requests,'sku')));
    if(!$codes)return [];
    cm_wh_register();
    $args=implode(',',array_fill(0,count($codes),'?'));
    $matches=q_all("SELECT p.id,p.name,p.sku,p.slug,p.published,b.name brand,s.revision,s.qty,s.buffer,s.price
        FROM products p JOIN brands b ON b.id=p.brand_id LEFT JOIN cm_sale_stock s ON s.product=p.id
        WHERE wh_upper(p.sku) IN ($args)",$codes);
    $cards=$matches?products_all(false,true,array_column($matches,'id'),false):[];
    $byCode=[];$out=[];
    foreach($matches as $p){
        $card=$cards[$p['id']]??null;
        $p['published']=(bool)$card;
        $p['available']=max(0,($p['qty']??0)-($p['buffer']??0));
        $p['usual']=$p['price']??(int)round(100*($card['site_offer']['current']??0));
        $p['stamp']=hash('sha256',cm_json($p));
        $byCode[mb_strtoupper(trim($p['sku']))][mb_strtoupper(trim($p['brand']))][]=$p;
    }
    foreach($requests as $r){
        $found=$byCode[$r['sku']][$r['brand']]??[];
        if(count($found)===1)$out[$r['id']]=$found[0];
    }
    return $out;
}
function cm_supply_item(array $r):?array {
    return cm_supply_items([$r])[$r['id']]??null;
}
function cm_supply_has_sku(array $r):bool {
    cm_wh_register();
    return (bool)q_val('SELECT 1 FROM products WHERE wh_upper(sku)=? LIMIT 1',[$r['sku']]);
}
function cm_supply_available(array $r,?array $p):bool {
    return $p&&$p['published']&&$p['usual']>0&&$p['available']>=$r['qty']&&$r['qty']>0&&$r['qty']<=99;
}
function cm_supply_problem(array $r,?array $items=null):string {
    if($r['state']==='confirmed'&&$r['expected']<=time())return 'Срок поставки прошёл. Уточните новую дату.';
    if($r['state']!=='ready')return '';
    if($r['expires']<=time())return 'Срок предложения истёк. Запросите новые условия.';
    $p=$items===null?cm_supply_item($r):($items[$r['id']]??null);
    if(!cm_supply_available($r,$p)||$r['product']!==$p['id']||$p['stamp']!==$r['item_stamp']
       ||$p['usual']!==$r['usual']||$p['revision']!==$r['stock_revision'])
        return 'Изменились товар, цена или остаток. Запросите новые условия.';
    return '';
}
function cm_supply_terms(int $customer,string $supply,int $product):array {
    cm_require(preg_match('/^([1-9]\d{0,9})\.([1-9]\d{0,9})$/D',$supply,$m),'Откройте запрос заново.');
    $r=cm_supply_get((int)$m[1],$customer);
    cm_require($r['state']==='ready'&&$r['sale']===null&&$r['product']===$product&&$r['revision']===(int)$m[2]&&$r['agreed']>0,
        'Предложение недоступно. Проверьте последнюю версию в запросах поставки.');
    $problem=cm_supply_problem($r);
    cm_require($problem==='',$problem);
    return ['qty'=>$r['qty'],'price'=>$r['agreed'],'expires'=>$r['expires'],'id'=>$r['id']];
}
// Hook in cm_quote. Both preview and the final purchase check the same server-side terms.
function cm_supply_price(int $customer,array $in,int $product,int $qty):int {
    cm_require(is_string($in['supply'])&&count($in['items'])===1,'Оформите предложение отдельным заказом.');
    $terms=cm_supply_terms($customer,$in['supply'],$product);
    cm_require($qty===$terms['qty'],'Количество изменилось. Вернитесь к запросу поставки.');
    return $terms['price'];
}
// Hook inside cm_checkout, after cm_move. The stock revision has already advanced at this point.
function cm_supply_purchased(int $customer,array $in,int $sale):void {
    cm_require(db()->inTransaction()&&is_string($in['supply'])&&preg_match('/^([1-9]\d{0,9})\.([1-9]\d{0,9})$/D',$in['supply'],$m),
        'Откройте запрос заново.');
    $r=cm_supply_get((int)$m[1],$customer);
    cm_supply_open($r,['rev'=>$m[2]]);
    $line=q_one("SELECT l.product,l.qty,l.price FROM cm_line l JOIN cm_order o ON o.id=l.sale
        WHERE o.id=? AND o.customer=? AND o.market='site' AND (SELECT count(*) FROM cm_line WHERE sale=o.id)=1",[$sale,$customer]);
    cm_require($r['state']==='ready'&&$r['expires']>time()&&$line&&$line['product']===$r['product']&&$line['qty']===$r['qty']&&$line['price']===$r['agreed'],
        'Условия запроса изменились. Проверьте предложение ещё раз.');
    cm_supply_change($r,['state'=>'purchased','sale'=>$sale],'Покупатель №'.$customer,'Заказ №'.$sale);
}
function cm_supply_customer(int $customer,array $in):string {
    return cm_tx(function()use($customer,$in){
        $r=cm_supply_get(cm_int($in['id']??0,1,2147483647),$customer);
        cm_supply_open($r,$in);
        $actor='Покупатель №'.$customer;
        switch($in['task']??''){
            case 'supply_decline':
                cm_require(($in['confirm']??'')==='1','Подтвердите отказ от поставки.');
                cm_supply_change($r,['state'=>'declined'],$actor,cm_text($in['message']??'',400,true));
                return 'Вы отказались от поставки. Запрос закрыт.';
            case 'supply_refresh':
                cm_require(cm_supply_problem($r)!=='','Обновите страницу и проверьте актуальные условия.');
                cm_supply_change($r,['state'=>'new','agreed'=>null,'expected'=>null,'expires'=>null,'item_stamp'=>null,'usual'=>null,'stock_revision'=>null],
                    $actor,'Покупатель запросил новые условия.');
                return 'Магазин получил запрос на уточнение условий.';
        }
        throw new DomainException('Проверьте действие.');
    });
}
function cm_supply_source(array $r):array {
    $o=q_one('SELECT o.*,s.name,s.tiers,s.delay,s.visible FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier WHERE o.id=?',[$r['offer']]);
    cm_require($o&&$o['brand']===$r['brand']&&$o['sku']===$r['sku'],'Исходное предложение изменилось. Сверьте артикул и бренд.');
    $o['retail']=cm_retail($o['cost'],json_decode($o['tiers'],true));
    $o['eta']=$o['days']+$o['delay'];
    $o['stamp']=hash('sha256',cm_json($o));
    $o['current']=$o['visible']&&$o['qty']>=$r['qty']&&$o['updated']>=time()-cm_cfg('offer_ttl',86400);
    return $o;
}
function cm_supply_action(array $in,string $actor):array {
    cm_require(admin_can('commerce'),'Нет доступа к запросам поставки.');
    return cm_tx(function()use($in,$actor){
        $id=cm_int($in['id']??0,1,2147483647);
        $r=cm_supply_get($id);
        cm_supply_open($r,$in);
        $redirect=cm_page('requests').'?id='.$id;
        $task=$in['task']??'';
        $message=cm_text($in['message']??'',600,true);
        $consent=($in['confirm']??'')==='1';
        $owner=is_owner();
        cm_require($owner||(in_array($task,['supply_review','supply_reject'],true)&&in_array($r['state'],['new','review'],true)),
            'Только владелец может менять условия поставки.');
        switch($task){
            case 'supply_review':
                cm_require(in_array($r['state'],['new','review'],true)&&$message!=='','Напишите, что уточняете и когда вернётесь с ответом.');
                $patch=['state'=>'review'];
                break;
            case 'supply_reject':
                cm_require($consent&&$message!=='','Укажите причину и подтвердите закрытие запроса.');
                $patch=['state'=>'rejected'];
                break;
            case 'supply_draft':
            case 'supply_confirm':
                $o=cm_supply_source($r);
                cm_require($o['current']&&$o['stamp']===($in['source']??null),'Прайс изменился, устарел или не хватает товара. Сверьте данные поставщика.');
                if($task==='supply_draft'){
                    cm_require($consent,'Подтвердите создание черновика.');
                    cm_require(!cm_supply_has_sku($r),'Артикул уже в каталоге. Сверьте бренд и карточку.');
                    $product=cm_product_draft($r['offer']);
                    cm_supply_change($r,compact('product'),$actor,'Создан черновик товара №'.$product,true);
                    return compact('redirect')+['text'=>'Черновик создан. Проверьте карточку, опубликуйте товар и оформите приёмку отдельно.'];
                }
                $date=cm_text($in['date']??'',10);
                $expected=strtotime($date.' 23:59:59');
                cm_require($expected!==false&&date('Y-m-d',$expected)===$date&&$expected>time()&&$expected<=strtotime('+730 days 23:59:59'),
                    'Проверьте ожидаемую дату поставки. Укажите сегодня или одну из следующих 730 дат.');
                cm_require($consent,'Подтвердите цену, наличие и срок у поставщика.');
                $patch=['state'=>'confirmed','expected'=>$expected,'expires'=>null,'item_stamp'=>null,'stock_revision'=>null,'usual'=>null];
                break;
            case 'supply_ready':
                $p=cm_supply_item($r);
                cm_require(cm_supply_available($r,$p)&&$p['id']===cm_int($in['product']??0,1,2147483647)&&$p['stamp']===($in['item']??null),
                    'Товар или остаток изменился. Сверьте артикул, бренд, публикацию, количество и цену.');
                cm_require($consent,'Подтвердите соответствие товара, цену и наличие на складе.');
                $hours=cm_int($in['hours']??0,1,168);
                $patch=['state'=>'ready','product'=>$p['id'],'item_stamp'=>$p['stamp'],'stock_revision'=>$p['revision'],
                    'usual'=>$p['usual'],'expires'=>time()+$hours*3600,'expected'=>null];
                break;
            default:throw new DomainException('Проверьте действие.');
        }
        if(in_array($task,['supply_confirm','supply_ready'],true)){
            $qty=cm_int($r['qty'],1,99);
            $agreed=cm_cents(cm_text($in['price']??'',16),intdiv(1000000000,$qty));
            cm_require($agreed>0,'Укажите цену за штуку.');
            $patch['agreed']=$agreed;
        }
        cm_supply_change($r,$patch,$actor,$message);
        if(q_val('SELECT verified FROM cm_customer WHERE id=?',[$r['customer']])){
            // The queue may be delayed. Keep all terms and deadlines on the current authenticated page.
            cm_queue('email','supply:'.$id.':'.($r['revision']+1),['customer'=>$r['customer'],'subject'=>'Запрос поставки №'.$id,
                'text'=>'Магазин обновил ответ. Посмотрите текущие условия в личном кабинете.','url'=>'/account/requests?id='.$id]);
        }
        return compact('redirect')+['text'=>'Ответ сохранён в кабинете покупателя.'];
    });
}
// Batch validation keeps the list consistent with the detail and checkout without one catalog load per request.
function cm_supply_list_issues(array $rows):array {
    $ready=array_filter($rows,fn($r)=>$r['state']==='ready'&&$r['expires']>time());
    $items=cm_supply_items($ready);
    $issues=[];
    foreach($rows as $r)$issues[$r['id']]=cm_supply_problem($r,$items);
    return $issues;
}
function cm_supply_deadline(array $r):string {
    return match($r['state']){
        'confirmed'=>'Поступление до '.date('d.m.Y',$r['expected']),
        'ready'=>'Оформление до '.cm_time($r['expires']),
        default=>''
    };
}
function cm_supply_history(array $r,bool $staff=false):void {
    $events=q_all('SELECT * FROM cm_request_history WHERE request=?'.($staff?'':' AND internal=0').' ORDER BY revision DESC',[$r['id']]);
    echo '<details><summary>История запроса · '.count($events).'</summary>';
    foreach($events as $e){
        echo '<div class="cm-row"><div><small>'.cm_time($e['created']).($staff?' · '.h($e['actor']):'').'</small>';
        if(!$e['internal'])echo '<strong>'.CM_SUPPLY_STATE[$e['state']].'</strong>';
        if($e['message']!=='')echo '<p>'.nl2br(h($e['message'])).'</p>';
        echo '</div>';
        if(!$e['internal']&&in_array($e['state'],['confirmed','ready'],true))
            echo '<div><b>'.cm_rub($e['agreed']).' за шт.</b><small>'.cm_supply_deadline($e).'</small></div>';
        echo '</div>';
    }
    echo '</details>';
}
