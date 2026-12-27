<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/lib/mp_content.php';
require_once APP_DIR.'/lib/product_list_edit.php';
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$old=$GLOBALS['avtom_admin_user']??null;
$session=$_SESSION??[];
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'Проверка','id'=>1];
    $_SESSION=['csrf'=>'test'];
    $owner='Владелец №1';
    $sp=cm_supplier(['name'=>'Комплекты WB','delay'=>0,'tiers'=>'0=0']);
    $make=function($sku,$qty)use($sp){
        $p=cm_product_draft(cm_offer($sp,['sku'=>$sku,'brand'=>'PLAST','qty'=>10,'cost'=>30,'days'=>1,'title'=>'Стойка '.$sku]));
        cm_stock($p,$qty,0,11000,'QA');
        return $p;
    };
    $child=$make('WB-XA-8713',16);$kit=$make('WB-XS-8714',0);$other=$make('WB-XB-8715',4);
    $set=function($mode)use($kit,$owner){
        $plan=cm_package_action(['id'=>$kit,'mode'=>$mode,'revision'=>cm_package_card($kit)['revision'],'task'=>'package_preview',
            'parts'=>[['sku'=>'WB-XA-8713','units'=>2]]],$owner);
        cm_package_action(['task'=>'package_apply','token'=>$plan['token'],'confirm'=>'1'],$owner);
    };
    $set('assemble');
    check(product_package_active($kit)&&product_package_active($child)&&!product_package_active($other));
    reject(fn()=>list_edit_product($child,'INVALID-CODE',110));
    reject(fn()=>list_delete_product($child));
    check((bool)product_package_change($child,['brand_id'=>0]));
    check(!product_package_change($child,['sku'=>'WB-XA-8713']));
    $nm='981761558';$link='https://www.wildberries.ru/catalog/'.$nm.'/detail.aspx';
    mp_identity_save($child,'wb',$nm,'WB-XA-8713',$link);
    $previous=cm_item($child);
    setting_save('mp_import_stamp.'.$child,['fields'=>['name'=>['wb',hash('sha256',$previous['name'])],'brand'=>['wb',hash('sha256',$previous['brand'])]]]);
    $refresh=function()use($child,$nm,$link){
        $id=$child;$guard=new MpImportGuard();$sku='WB-XF-8754';
        mp_fill_card($id,$sku,'Стойка двери','Автозапчасти','wb',$link,'Новое описание',[],[],'MECHANIC',$nm,false,'',null,true,true,
            ['card'=>['nmID'=>(int)$nm,'vendorCode'=>$sku,'title'=>'Стойка двери','brand'=>'MECHANIC']],null,null,$guard,true);
        return $guard;
    };
    $guard=$refresh();
    $saved=cm_item($child);
    check($saved['sku']==='WB-XA-8713'&&$saved['brand']==='PLAST'&&$saved['name']==='Стойка двери');
    check(str_contains($guard->wbHeld[0]??'','складской сборке'));
    check(q_val("SELECT offer_code FROM mp_product_ids WHERE product_id=? AND market='wb'",[$child])==='WB-XF-8754');
    check(cm_package_card($kit)['available']===8);
    $stockScreen=static function(int $pid):string{
        $sku=cm_item($pid)['sku'];$result=[];
        ob_start();
        try{require APP_DIR.'/commerce/admin_stock.php';return ob_get_contents();}
        finally{ob_end_clean();}
    };
    $screen=$stockScreen($child);
    check(str_contains($screen,'WB-XF-8754')&&str_contains($screen,'активных комплектов'));
    $customer=q_ins('cm_customer',['email'=>'wb-return@example.invalid','name'=>'Проверка','password'=>'-','created'=>time(),'verified'=>1]);
    q_upd('products',['published'=>1],$kit);
    $in=['items'=>[['id'=>$kit,'qty'=>1]]];
    $sale=cm_checkout($customer,$in,cm_id(),hash('sha256',cm_json(cm_quote($customer,$in))));
    $line=q_val('SELECT id FROM cm_line WHERE sale=?',[$sale]);
    cm_paid($sale,cm_order($sale)['total'],'Касса');
    cm_state($sale,'packing',$owner);
    q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);
    foreach(['packed','ready','done'] as $state)cm_state($sale,$state,$owner);
    $qty=fn()=>q_val('SELECT qty FROM cm_stock WHERE product=?',[$child]);
    check($qty()===14);
    $set('separate');
    $guard=$refresh();
    $saved=cm_item($child);
    check($saved['sku']==='WB-XF-8754'&&$saved['brand']==='MECHANIC'&&$saved['id']===$child);
    check(($guard->wbRenames[0]['id']??0)===$child);
    check(!product_package_active($child)&&product_package_active($child,true));
    check(!str_contains($stockScreen($child),'новый артикул продавца'));
    $claim=cm_return($customer,$line,1,'Исправный комплект');
    foreach(['approved','received'] as $state)cm_return_update($claim,$state,$owner);
    q_upd('products',['sku'=>'WRONG-ARTICLE'],$child);
    reject(fn()=>cm_inspect_return($claim,1,'',$owner));
    check($qty()===14);
    q_upd('products',['sku'=>$saved['sku']],$child);
    cm_inspect_return($claim,1,'',$owner);
    reject(fn()=>cm_inspect_return($claim,1,'',$owner));
    check($qty()===16&&q_val('SELECT qty FROM cm_stock WHERE product=?',[$kit])===0);
    reject(fn()=>list_delete_product($child));
}finally{
    $GLOBALS['avtom_admin_user']=$old;$_SESSION=$session;
}
