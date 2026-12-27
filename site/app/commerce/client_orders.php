<?php
if(!defined('AVTOM'))exit;

if($payUrl)echo '<section class="cm-sheet"><h2>Счёт готов</h2><a rel="noopener noreferrer" class="cm-button cm-primary" href="'.h($payUrl).'">Перейти на страницу оплаты</a></section>';
try{$list=cm_client_list($cid,$_GET);}catch(DomainException $e){
    echo '<p class="cm-warning">'.h($e->getMessage()).'</p><a href="/account/orders">Все заказы</a>';return;
}
$makeLink=fn($page)=>h('/account/orders?'.http_build_query(['state'=>$list['status'],'query'=>$list['needle'],'page'=>$page]));
if(!$list['sale']): ?>
<section class="cm-sheet">
<form method="get" action="/account/orders" class="cm-buyer-filter">
<?= cm_field('query','Номер заказа, артикул или название',$list['needle'],'search',false,'maxlength="120"') ?>
<?= cm_select('state','Статус',CM_BUYER_STATES,$list['status']) ?>
<?= cm_button('Найти заказы') ?>
</form>
<div class="cm-row"><strong>Заказов · <?= $list['total'] ?></strong>
<?php if($list['needle']!==''||$list['status']!=='all'): ?><a href="/account/orders">Сбросить фильтры</a><?php endif ?>
<?php if(q_val('SELECT 1 FROM cm_request WHERE customer=? LIMIT 1',[$cid])): ?><a href="/account/requests">Мои запросы поставки</a><?php endif ?></div>
</section>
<?php else: ?><div class="cm-row"><a href="/account/orders">← Ко всем заказам</a></div><?php endif ?>
<?php if(!$list['orders']): ?>
<section class="cm-sheet">
<?php if($list['sale']): ?><h2>Заказ не найден</h2><p>Проверьте номер и аккаунт, с которого оформляли покупку.</p>
<?php elseif($list['needle']!==''||$list['status']!=='all'): ?><h2>Таких заказов нет</h2><p>Проверьте артикул или выберите другой статус.</p>
<?php else: ?><h2>У вас пока нет заказов</h2><p>Выберите детали и перейдите к оформлению из корзины.</p><a class="cm-button cm-primary" href="/catalog">Открыть каталог</a><?php endif ?>
</section>
<?php endif ?>
<?php foreach($list['orders'] as $o)cm_customer_order($o); ?>
<?php if($list['pages']>1): ?><nav class="cm-row" aria-label="Страницы заказов">
<?php if($list['page']>1): ?><a href="<?= $makeLink($list['page']-1) ?>">← Назад</a><?php endif ?>
<span><?= $list['page'] ?> из <?= $list['pages'] ?></span>
<?php if($list['page']<$list['pages']): ?><a href="<?= $makeLink($list['page']+1) ?>">Следующие заказы →</a><?php endif ?>
</nav><?php endif ?>
