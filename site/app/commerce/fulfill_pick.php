<?php
if(!defined('AVTOM'))exit;
require_once APP_DIR.'/lib/mp_identity.php';

const CM_PICK_STATE=['open'=>'В работе','done'=>'Собрано','released'=>'Подбор остановлен'];
const CM_PICK_ACTION=['start'=>'Начат подбор','scan'=>'Проверено','reduce'=>'Убрано','remove'=>'Исключён заказ',
    'print'=>'Печать подтверждена','done'=>'Сборка завершена','release'=>'Подбор остановлен'];

function cm_pick_active(int $id):?int {
    return q_val('SELECT batch FROM cm_pick_member WHERE sale=? AND active=1',[$id]);
}
function cm_pick_eligible(array $order):bool {
    if(!in_array($order['state'],['new','packing'],true))return false;
    if($order['market']==='site')return $order['payment']==='paid'
        ||($order['payment']==='pending'&&$order['method']==='offline'&&$order['delivery']==='pickup');
    return isset(CM_MARKETS[$order['market']])&&$order['delivery']==='market'&&$order['payment']==='external'&&$order['method']==='market';
}
function cm_pick_stamp(array $order):string {
    $id=$order['id'];
    $lines=q_all('SELECT id,product,sku,qty,picked FROM cm_line WHERE sale=? ORDER BY id',[$id]);
    return hash('sha256',cm_json([$id,$order['version'],$order['state'],$order['payment'],$lines,
        q_val('SELECT max(batch) FROM cm_pick_member WHERE sale=?',[$id])]));
}
function cm_pick_partial(int $id):bool {
    return (bool)q_val('SELECT 1 FROM cm_line WHERE sale=? AND picked>0 AND picked<qty LIMIT 1',[$id]);
}
function cm_pick_single_guard(int $id,array $v):void {
    cm_require(cm_pick_eligible(cm_order($id)),'Сначала проверьте оплату и статус заказа.');
    cm_require(!cm_pick_active($id),'Заказ уже в группе подбора. Откройте её для продолжения.');
    cm_require(q_val('SELECT count(*) FROM cm_line WHERE sale=?',[$id])&&!q_val('SELECT 1 FROM cm_line l LEFT JOIN products p ON p.id=l.product
        WHERE l.sale=? AND (p.id IS NULL OR p.sku COLLATE BINARY<>l.sku) LIMIT 1',[$id]),'Сверьте состав и артикулы заказа.');
    cm_require(!cm_pick_partial($id),'Заказ собран частично. Продолжите проверку по коду.');
    cm_require(cm_pick_stamp(cm_order($id))===($v['stamp']??null),'Заказ изменился. Обновите лист подбора.');
}
function cm_pick_url(int $id):string {return cm_page('orders').'?batch='.$id;}
function cm_pick_can_change(array $batch):bool {
    return admin_can('commerce')&&($batch['operator']===admin_user()['id']||is_owner());
}
function cm_pick_event(int $batch,int $revision,string $actor,string $kind,?int $sale=null,?int $product=null,?int $qty=null,string $code=''):void {
    q_ins('cm_pick_action',compact('batch','revision','actor','kind','sale','product','qty','code')+['created'=>time()]);
    cm_log(CM_PICK_ACTION[$kind].($qty?' · '.$qty.' шт.':''),'Подбор №'.$batch.($sale?' · заказ №'.$sale:''),$actor);
}

// Use catalog GTIN fields only. Marketplace IDs, seller codes and size IDs are not barcodes.
function cm_pick_codes(?array $products,?string $needle=null):array {
    if($products===[])return [];
    $ids=[];
    foreach(q_all('SELECT id,code,name FROM attributes') as $a)if(product_trade_code_group($a)==='trade-ean')$ids[]=$a['id'];
    if(!$ids)return [];
    $where='attribute_id IN ('.implode(',',$ids).')';
    if($products!==null)$where.=' AND product_id IN ('.implode(',',array_map('intval',$products)).')';
    // Each valid GTIN-8/12/13/14 spelling has the same last eight digits. Decode only possible collisions.
    $params=[];
    if($needle!==null){$where.=' AND instr(value_text,?)>0';$params[]=substr($needle,-8);}
    $out=[];
    foreach(q('SELECT product_id,value_text FROM product_attrs WHERE '.$where.' ORDER BY product_id,attribute_id',$params) as $attr){
        foreach(preg_split('/[,;\s]+/u',(string)$attr['value_text'],-1,PREG_SPLIT_NO_EMPTY) as $value){
            $gtin=mp_verified_gtins([$value])[0]??null;
            if($gtin!==null)$out[$attr['product_id']][$gtin]=$value;
        }
    }
    return $out;
}
function cm_pick_identify(string $code,array $groups):int {
    $code=mb_strtoupper($code);
    $gtin=preg_match('/^\d{8,14}$/D',$code)?(mp_verified_gtins([$code])[0]??null):null;
    $matches=[];
    foreach($groups as $group){
        if($code===mb_strtoupper($group['sku'])||($gtin!==null&&isset($group['codes'][$gtin])))$matches[$group['product']]=true;
    }
    cm_require($matches,'Код не найден в выбранных заказах. Сверьте артикул с сохранением дефисов и начальных нулей.');
    // Also reject collisions with another product outside the selected orders.
    cm_wh_register();
    foreach(q('SELECT id FROM products WHERE wh_upper(sku)=?',[$code]) as $p)$matches[$p['id']]=true;
    if($gtin!==null)foreach(cm_pick_codes(null,$gtin) as $product=>$codes)if(isset($codes[$gtin]))$matches[$product]=true;
    cm_require(count($matches)===1,'Один код относится к нескольким товарам. Проверьте точный артикул и исправьте штрихкоды в каталоге.');
    return (int)array_key_first($matches);
}
// One physical item can occupy two lines when a marketplace total was split into whole kopecks.
function cm_pick_data(int $id):array {
    $batch=q_one('SELECT * FROM cm_pick_batch WHERE id=?',[$id]);
    cm_require($batch,'Группа подбора не найдена.');
    $orders=array_column(q_all('SELECT o.id,o.market,o.shop,o.remote,o.version,o.delivery,o.method,o.payment,o.state FROM cm_pick_member m
        JOIN cm_order o ON o.id=m.sale WHERE m.batch=? AND m.active=1 ORDER BY o.id',[$id]),null,'id');
    $lines=q_all('SELECT l.id,l.sale,l.product,l.sku,l.title,l.qty,l.picked,p.sku current_sku FROM cm_pick_member m
        JOIN cm_line l ON l.sale=m.sale LEFT JOIN products p ON p.id=l.product
        WHERE m.batch=? AND m.active=1 ORDER BY l.sale,l.id',[$id]);
    $codes=cm_pick_codes(array_unique(array_column($lines,'product')));
    $groups=[];$blocked=[];$totals=[];$picked=0;$qty=0;
    foreach($orders as $sale=>$o)if($o['state']!=='packing'||!cm_pick_eligible($o))$blocked[$sale]=true;
    foreach($lines as $l){
        $sale=$l['sale'];$product=$l['product'];$key=$sale.'-'.$product;
        $groups[$key]??=['sku'=>$l['sku'],'title'=>$l['title'],'codes'=>$codes[$product]??[],'qty'=>0,'picked'=>0,
            'sale'=>$sale,'product'=>$product,'lines'=>[]];
        if($l['current_sku']!==$l['sku']||$l['picked']<0||$l['picked']>$l['qty']||$l['qty']<1)$blocked[$sale]=true;
        $groups[$key]['qty']+=$l['qty'];$groups[$key]['picked']+=$l['picked'];$groups[$key]['lines'][]=$l;
    }
    foreach($groups as $g){
        $product=$g['product'];
        if(isset($blocked[$g['sale']]))continue;
        $totals[$product]??=['sku'=>$g['sku'],'title'=>$g['title'],'codes'=>$g['codes'],'qty'=>0,'picked'=>0];
        $totals[$product]['qty']+=$g['qty'];$totals[$product]['picked']+=$g['picked'];
        $qty+=$g['qty'];$picked+=$g['picked'];
    }
    uasort($totals,fn($a,$b)=>strnatcasecmp($a['sku'],$b['sku']));
    foreach($orders as &$o)if($o['market']!=='site'){
        $route=cm_dispatch_route($o);
        $o['origin']=cm_dispatch_origin($o,$route).($route['verified']?'':' · проверьте склад');
        $o['route_stamp']=$route['stamp'];
    }
    unset($o);
    $stamp=hash('sha256',cm_json([$batch['id'],$batch['revision'],$orders,$lines,$codes]));
    return compact('batch','orders','blocked','groups','totals','picked','qty','stamp');
}
function cm_pick_start(array $v,string $actor):array {
    $sales=$v['sales']??null;
    cm_require(is_array($sales)&&count($sales)>=1&&count($sales)<=40,'Выберите от одного до 40 заказов.');
    $orders=[];$count=0;
    foreach($sales as $key=>$stamp){
        $sale=cm_int($key,1,2147483647);
        $o=cm_order($sale);
        cm_require(!isset($orders[$sale])&&cm_pick_eligible($o)&&!cm_pick_active($sale)&&cm_pick_stamp($o)===$stamp,
            "Заказ №$sale изменился, недоступен или уже в группе. Обновите список.");
        $items=q_all('SELECT l.*,p.sku current_sku FROM cm_line l LEFT JOIN products p ON p.id=l.product WHERE l.sale=?',[$sale]);
        cm_require($items,"Заказ №$sale без позиций.");
        $count+=count($items);
        cm_require($count<=400,'Разделите заказы на группы до 400 строк.');
        foreach($items as $line)cm_require($line['sku']===$line['current_sku']&&$line['sku']!==''&&$line['qty']>0
            &&$line['picked']>=0&&$line['picked']<=$line['qty'],"Сверьте товар и количество в заказе №$sale.");
        $orders[$sale]=$o;
    }
    $now=time();
    $id=q_ins('cm_pick_batch',['operator'=>admin_user()['id'],'actor'=>$actor,'state'=>'open','created'=>$now,'updated'=>$now]);
    foreach($orders as $sale=>$o){
        q_ins('cm_pick_member',['batch'=>$id,'sale'=>$sale]);
        if($o['state']==='new')cm_state($sale,'packing',$actor);
    }
    cm_pick_event($id,1,$actor,'start');
    return ['redirect'=>cm_pick_url($id),'text'=>'Открыта группа №'.$id.'. Сверяйте код с упаковкой.'];
}
function cm_pick_quantity(array $group,int $amount,bool $reduce):void {
    $left=$amount;
    $available=$reduce?$group['picked']:$group['qty']-$group['picked'];
    cm_require($available>=$amount,$reduce?'Собрано меньше деталей. Проверьте количество.':'Превышено количество в заказе. Осталось проверить '.$available.' шт.');
    $lines=$reduce?array_reverse($group['lines']):$group['lines'];
    foreach($lines as $line){
        $n=min($left,$reduce?$line['picked']:$line['qty']-$line['picked']);
        if($n)q_upd('cm_line',['picked'=>$line['picked']+($reduce?-$n:$n)],$line['id']);
        $left-=$n;
        if(!$left)break;
    }
}
function cm_pick_action(array $v,string $actor):array {
    cm_require(admin_can('commerce'),'Нет доступа к сборке.');
    return cm_tx(function()use($v,$actor){
        $task=$v['task'];
        if($task==='fulfill_pick_start')return cm_pick_start($v,$actor);
        $id=cm_int($v['id']??0,1,2147483647);
        $data=cm_pick_data($id);
        $batch=$data['batch'];
        cm_require(cm_pick_can_change($batch),'Изменить подбор может его сотрудник или владелец.');
        cm_require($batch['state']==='open'&&$data['stamp']===($v['stamp']??null),
            'Группа или заказ уже изменились. Сверьте отмеченное количество перед повторным сканированием.');
        $orders=$data['orders'];
        $groups=$data['groups'];
        $confirmed=cm_conn_tick($v,'confirm');
        $revision=$batch['revision']+1;
        $state='open';
        $redirect=cm_pick_url($id);
        $sale=$product=$qty=null;$code='';
        if(!in_array($task,['fulfill_pick_release','fulfill_pick_remove'],true))
            cm_require($orders&&!$data['blocked'],'Статус заказа или товар изменился. Исключите выделенный заказ и сверьте детали.');
        switch($task){
            case 'fulfill_pick_scan':
                $kind='scan';
                $code=cm_text($v['code']??'',100);
                $product=cm_pick_identify($code,$groups);
                $sale=cm_int($v['sale']??0,0,2147483647);
                $qty=cm_int($v['qty']??0,1,1000000);
                $matches=array_filter($groups,fn($g)=>$g['product']===$product&&(!$sale||$sale===$g['sale']));
                cm_require($matches,'Этой детали нет в выбранном заказе. Сверьте номер заказа.');
                cm_require(count($matches)===1,'Одинаковая деталь в нескольких заказах. Выберите номер заказа перед сканированием.');
                $group=reset($matches);$sale=$group['sale'];
                cm_pick_quantity($group,$qty,false);
                $text='Заказ №'.$sale.' · '.$group['sku'].' · принято '.$qty.' шт.';
                $redirect.=((int)($v['sale']??0)?'&sale='.$sale:'').'#scan';
                break;
            case 'fulfill_pick_reduce':
                $kind='reduce';
                $sale=cm_int($v['sale']??0,1,2147483647);
                $product=cm_int($v['product']??0,1,2147483647);
                $qty=cm_int($v['qty']??0,1,1000000);
                $g=$groups[$sale.'-'.$product]??null;
                cm_require($confirmed&&$g,'Подтвердите исправление количества для выбранного заказа.');
                cm_pick_quantity($g,$qty,true);
                $code=$g['sku'];
                $text='Отметка исправлена. Складской остаток сохранён.';
                break;
            case 'fulfill_pick_printed':
                $kind='print';
                $proof=$_SESSION['cm_pick_print'][$id]??null;
                cm_require($confirmed&&$proof&&$proof['stamp']===$data['stamp']&&$proof['until']>time()&&$proof['actor']===$actor
                    &&($v['proof']??null)===$proof['token'],'Откройте текущий лист группы и подтвердите успешную печать.');
                if(q_val("SELECT 1 FROM cm_pick_action WHERE batch=? AND kind='print' LIMIT 1",[$id])){
                    $code=cm_text($v['reason']??'',200);
                    cm_require(mb_strlen($code)>=4,'Укажите причину повторной печати листа.');
                    cm_log('Повторная печать листа',"Группа №$id · ".$code,$actor);
                }
                foreach($orders as $o)q_ins('cm_print',['sale'=>$o['id'],'kind'=>'Лист подбора · группа №'.$id.($code?' · '.$code:''),'actor'=>$actor,'created'=>time()]);
                unset($_SESSION['cm_pick_print'][$id]);
                $text='Печать листа отмечена в заказах группы.';
                break;
            case 'fulfill_pick_remove':
                $kind='remove';
                $sale=cm_int($v['sale']??0,1,2147483647);
                cm_require($confirmed&&isset($orders[$sale]),'Подтвердите исключение заказа.');
                q('UPDATE cm_pick_member SET active=0 WHERE batch=? AND sale=?',[$id,$sale]);
                if(count($orders)===1)$state='released';
                $text='Заказ исключён. Отложите его детали отдельно и проверьте статус.';
                break;
            case 'fulfill_pick_release':
                $kind='release';$state='released';
                cm_require($confirmed,'Подтвердите остановку подбора.');
                $text='Подбор остановлен. Отмеченные количества остались в заказах.';
                break;
            case 'fulfill_pick_done':
                $kind='done';$state='done';
                cm_require($confirmed&&$data['qty']>0&&$data['qty']===$data['picked'],'Проверьте все позиции и подтвердите завершение сборки.');
                foreach($orders as $o)cm_state($o['id'],'packed',$actor);
                $text='Сборка завершена. Проверьте дальнейшие действия в заказах.';
                break;
            default:throw new DomainException('Проверьте действие с подбором.');
        }
        if($state!=='open')q('UPDATE cm_pick_member SET active=0 WHERE batch=?',[$id]);
        q_upd('cm_pick_batch',compact('state','revision')+['updated'=>time()],$id);
        cm_pick_event($id,$revision,$actor,$kind,$sale,$product,$qty,$code);
        return compact('text','redirect');
    });
}
function cm_pick_print(int $id):void {
    $data=cm_pick_data($id);
    cm_require(cm_pick_can_change($data['batch'])&&$data['batch']['state']==='open'&&$data['orders']&&!$data['blocked'],
        'Печать недоступна. Проверьте сотрудника и состояние заказов.');
    $proof=cm_id();
    $_SESSION['cm_pick_print']=array_filter($_SESSION['cm_pick_print']??[],fn($p)=>$p['until']>time());
    $_SESSION['cm_pick_print'][$id]=['token'=>$proof,'stamp'=>$data['stamp'],'until'=>time()+900,
        'actor'=>admin_user()['name'].' · №'.admin_user()['id']];
    private_headers();
    require __DIR__.'/fulfill_pick_print.php';
}
