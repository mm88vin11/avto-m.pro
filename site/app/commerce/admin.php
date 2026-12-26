<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/core.php';
require_once __DIR__.'/forms.php';
require_once __DIR__.'/admin_actions.php';
$tabs=['orders'=>'Заказы','stock'=>'Остатки','messages'=>'Вопросы и отзывы','returns'=>'Возвраты'];
if(is_owner())$tabs=['finance'=>'Финансы','cost'=>'Цены и маржа']+$tabs+['suppliers'=>'Поставщики','purchase'=>'Закупки','cards'=>'Карточки','crm'=>'Клиенты и акции','jobs'=>'Очередь','connections'=>'Подключения'];
$tab=$a[1]??array_key_first($tabs);
if(!isset($tabs[$tab])||count($a)>2)not_found();
$actor=admin_user()['name'].' · №'.admin_user()['id'];
$id=(int)($_GET['id']??0);
$sku=trim((string)($_GET['sku']??''));
$why='';$result=[];$pid=0;
try{
    if($sku!==''&&in_array($tab,['stock','cost','cards'],true))$pid=cm_product($sku);
    if($isPost&&a_require_post()){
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
    if(isset($_GET['fin_export'])&&is_owner()&&!$isPost)cm_fin_export($tab,$_GET);
    if($tab==='cards'&&isset($_GET['render'],$_GET['draft'])&&!$isPost)cm_render_card($pid,(int)$_GET['draft'],cm_int($_GET['render'],0,6));
    if($tab==="cards"&&isset($_GET["slides"])) cm_download_slides($pid,(int)$_GET["slides"]);
    if(isset($_GET['print'])&&$tab==='orders'){
        $sale=cm_order($id);$format=$_GET['print'];
        if($format==='label'){
            $pdf=cm_label($sale);
            private_headers();header('Content-Type: application/pdf');header('Content-Disposition: inline; filename="label-'.$id.'.pdf"');
            echo $pdf;exit;
        }
        cm_require(in_array($format,['pick','item'],true),'Выберите лист подбора или наклейки.');
        require __DIR__.'/print.php';exit;
    }
}catch(Throwable $e){$why=cm_safe($e);}
a_head('Продажи','/commerce');
echo '<div class="cm"><div class="cm-top"><h1>'.h($tabs[$tab]).'</h1>';
if(is_owner()&&($count=q_val("SELECT COUNT(*) FROM cm_job WHERE state='review'")))echo '<a href="/admin/commerce/jobs">Требуют проверки · '.$count.'</a>';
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
