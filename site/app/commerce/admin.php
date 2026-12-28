<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/core.php';
require_once __DIR__.'/forms.php';
require_once __DIR__.'/admin_actions.php';
$tabs=['orders'=>'Заказы','requests'=>'Запросы поставки','fbo'=>'Склады площадок','stock'=>'Остатки','messages'=>'Вопросы, отзывы и чаты','returns'=>'Возвраты'];
if(is_owner())$tabs=['overview'=>'Рабочий день','finance'=>'Финансы','cost'=>'Цены и маржа']+$tabs+['inventory'=>'Сверить остатки','packages'=>'Складские комплекты','suppliers'=>'Поставщики','purchase'=>'Закупки','cards'=>'Карточки','crm'=>'Клиенты и акции','jobs'=>'Очередь','connections'=>'Подключения'];
if(is_owner())$tabs['settlement']='Сверка заказов';
$tab=$a[1]??array_key_first($tabs);
if(!isset($tabs[$tab])||count($a)>2)not_found();
if(($tab==='settlement'||($tab==='orders'&&isset($_GET['unified']))||($tab==='connections'&&($_GET['section']??'')==='trial'))&&$isPost){private_headers();header('Allow: GET, HEAD');http_response_code(405);exit;}
$actor=admin_user()['name'].' · №'.admin_user()['id'];
$id=(int)($_GET['id']??0);
$sku=trim((string)($_GET['sku']??''));
$why='';$result=[];$pid=0;
try{
    if($sku!==''&&in_array($tab,['stock','cost','cards'],true))$pid=cm_product($sku);
    if($isPost&&a_require_post()){
        if($tab==='orders'&&in_array($_POST['task']??'',['shipping_label','dispatch_label'],true)){
            cm_require($id===cm_int($_POST['id']??'',1,2147483647),'Обновите заказ перед печатью.');
            $pdf=cm_dispatch_pdf($_POST,$actor);
            if($pdf===null){
                flash('СДЭК готовит этикетку. Через несколько секунд нажмите «Скачать этикетку» в посылке.');
                redirect(cm_page('orders').'?id='.$id,303);
            }
            private_headers();header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="shipping-'.$id.'.pdf"');
            echo $pdf;exit;
        }
        $result=cm_admin_action($_POST,$actor);
        if(isset($result['redirect'])){
            flash($result['text']??'Изменения сохранены.');
            redirect($result['redirect'],303);
        }
        if(isset($result['text'])) flash($result['text']);
        if(!$result||isset($result['text'])){
            if(!$result)flash('Изменения сохранены.');
            redirect(cm_page($tab).($_GET?'?'.http_build_query($_GET):''),303);
        }
    }
    if(!empty($_GET['wh_export'])&&is_owner()&&!$isPost)cm_warehouse_download($tab);
    if($tab==='fbo'&&isset($_GET['fbo_export'])&&is_owner()&&!$isPost)cm_fbo_export($_GET);
    if(isset($_GET['watch_export'])&&$tab==='finance'&&is_owner()&&!$isPost)cm_watch_csv(cm_int($_GET['report']??0,1,2147483647),$_GET);
    if(isset($_GET['cash_sheet'])&&$tab==='finance'&&is_owner()&&!$isPost)cm_cf_sheet($_GET);
    if(isset($_GET['cash_csv'])&&$tab==='finance'&&is_owner()&&!$isPost)cm_cf_csv($_GET);
    if(isset($_GET['charge_export'])&&$tab==='finance'&&is_owner()&&!$isPost)cm_charge_csv((int)($_GET['report']??0));
    if(isset($_GET['fin_export'])&&is_owner()&&!$isPost)cm_fin_export($tab,$_GET);
    if($tab==='cards'&&!$isPost&&isset($_GET['staged']))cm_media_preview($pid,(int)($_GET['draft']??0),(string)$_GET['staged']);
    if($tab==='cards'&&isset($_GET['render'],$_GET['draft'])&&!$isPost)cm_render_card($pid,(int)$_GET['draft'],cm_int($_GET['render'],0,6));
    if($tab==="cards"&&isset($_GET["slides"])) cm_download_slides($pid,(int)$_GET["slides"]);
    if($tab==='orders'&&isset($_GET['pick_print'])&&!$isPost){
        cm_pick_print(cm_int($_GET['pick_print'],1,2147483647));exit;
    }
    if(isset($_GET['print'])&&$tab==='orders'&&!$isPost){
        $sale=cm_order($id);$format=$_GET['print'];
        if($format==='label')redirect(cm_dispatch_url($id).'#prints',303);
        cm_require(in_array($format,['pick','item'],true),'Выберите лист подбора или наклейки.');
        require __DIR__.'/print.php';exit;
    }
}catch(Throwable $e){$why=cm_safe($e);}
a_head('Продажи','/commerce');
echo '<div class="cm"><div class="cm-top"><h1>'.h($tabs[$tab]).'</h1>';
if(is_owner()&&$tab!=='overview'&&($count=q_val("SELECT COUNT(*) FROM cm_job WHERE state='review'")))echo '<a href="/admin/commerce/jobs?state=review">Требуют проверки · '.$count.'</a>';
echo '</div>';
cm_business_nav($tabs,$tab);
if($why)echo '<p class="cm-warning" role="alert">'.h($why).'</p>';
try{
    if($tab==='cards'||($pid&&in_array($tab,['stock','cost'],true))){
        echo '<form class="cm-actions" method="get">'.cm_field('sku','Артикул товара',$sku).cm_button('Найти товар').'<a href="/admin/products">Открыть каталог</a></form>';
        if($pid){
            $p=cm_item($pid);
            echo '<div class="cm-sheet"><div class="cm-row"><h2>'.h($p['name']).'</h2><strong>'.h($p['sku']).'</strong></div><div class="cm-actions">';
            foreach(['stock','cost','cards'] as $t)if($tab!==$t&&isset($tabs[$t]))echo '<a href="'.cm_page($t).'?sku='.rawurlencode($sku).'">'.$tabs[$t].'</a>';
            if(admin_can('products'))echo '<a href="/admin/products/'.$pid.'">Редактировать товар</a>';
            echo '</div></div>';
        }
    }
    require __DIR__.'/admin_'.$tab.'.php';
}catch(Throwable $e){echo '<p class="cm-warning" role="alert">'.h(cm_safe($e)).'</p>';}
echo '</div>';
a_foot();
exit;
