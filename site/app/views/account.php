<?php
if(!defined('AVTOM'))exit;
$heading=$tabs[$section]??(['checkout'=>'Оформление заказа','request'=>'Запрос поставки','login'=>'Личный кабинет','register'=>'Регистрация','forgot'=>'Восстановление пароля','verify'=>'Подтверждение почты','reset'=>'Новый пароль'][$section]);
meta('title',$heading.' | AVTO-M');meta('robots','noindex, nofollow');meta('commerce',true);
?>
<div class="wrap cm cm-public">
<?php if($clear): ?><span data-ordered="<?= h(cm_json($clear)) ?>" hidden></span><?php endif ?>
<?php if($client): ?>
<div class="cm-top"><h1><?= h($heading) ?></h1><a href="/account/profile"><?= h($client['name']) ?></a></div>
<?php cm_nav($tabs,$section,'/account/'); ?>
<?php if(!$client['verified']): ?><p class="cm-warning">Подтвердите почту, чтобы оформить заказ. <a href="/account/profile">Запросить письмо</a></p><?php endif ?>
<?php endif ?>
<?php if($note): ?><p role="status" class="cm-notice"><?= h($note) ?></p><?php endif ?>
<?php if($error): ?><p role="alert" class="cm-warning"><?= h($error) ?></p><?php endif ?>
<?php if(in_array($section,['login','register','forgot','reset','verify'],true)): ?>
<section class="cm-sheet cm-auth">
<h1><?= h($heading) ?></h1>
<?php
if($section==='login'){
    if(str_starts_with($_SESSION['destination']??'','/checkout'))cm_empty('Войдите или создайте аккаунт. Выбранные товары останутся в корзине.');
    else cm_empty('Заказы, возвраты и автомобили в одном месте.');
}
echo cm_form($section,[],'cm-stack');
if($section==='register')echo cm_field('name','Ваше имя','','text',true,'autocomplete="given-name"');
if(in_array($section,['login','register','forgot']))echo cm_field('email','Электронная почта','','email',true,'autocomplete="email"');
else echo cm_hidden('token',$_GET['token']??'');
if($section!=='forgot')echo cm_field('password',in_array($section,['register','reset'])?'Пароль от 10 символов':'Пароль','','password',true,in_array($section,['register','reset'])?'minlength="10" autocomplete="new-password"':'autocomplete="current-password"');
if($section==='register'){
    echo '<a href="/legal/consent" target="_blank">Условия обработки персональных данных</a>'.
        cm_check('terms','Согласен на обработку персональных данных',false,true).cm_check('consent','Хочу получать предложения и промокоды по почте');
}
echo cm_end(['login'=>'Войти','register'=>'Создать аккаунт','forgot'=>'Отправить ссылку','verify'=>'Подтвердить адрес','reset'=>'Сохранить пароль'][$section]);
?>
<div class="cm-row"><?php if($section==='login'): ?><a href="/account/register">Создать аккаунт</a><a href="/account/forgot">Забыли пароль?</a><?php else: ?><a href="/account/login">Вернуться ко входу</a><?php endif ?></div>
</section>
<?php elseif($section==='orders'): ?>
<?php if($payUrl): ?><section class="cm-sheet"><h2>Счёт готов</h2><a rel="noopener noreferrer" class="cm-button cm-primary" href="<?= h($payUrl) ?>">Перейти на страницу оплаты</a></section><?php endif ?>
<?php
$offset=max(0,((int)($_GET['page']??1)-1))*20;
$orders=q_all("SELECT * FROM cm_order WHERE customer=? ORDER BY id DESC LIMIT 21 OFFSET $offset",[$cid]);
if(!$orders)echo '<section class="cm-sheet"><h2>У вас пока нет заказов</h2><p>Выберите детали и перейдите к оформлению из корзины.</p><a class="cm-button cm-primary" href="/catalog">Открыть каталог</a></section>';
foreach(array_slice($orders,0,20) as $o)cm_customer_order($o);
if(count($orders)>20)echo '<a href="?page='.($offset/20+2).'">Следующие заказы</a>';
$requests=q_all('SELECT r.*,o.sku,o.brand FROM cm_request r JOIN cm_offer o ON o.id=r.offer WHERE r.customer=? ORDER BY r.id DESC',[$cid]);
if($requests){
    echo '<section class="cm-sheet"><h2>Запросы поставщикам</h2>';
    foreach($requests as $r)echo '<div class="cm-row"><strong>'.h($r['brand'].' '.$r['sku']).'</strong><span>'.$r['qty'].' шт.</span><span>'.cm_rub($r['price']*$r['qty']).'</span><span>'.($r['state']==='new'?'На рассмотрении':'Обработан').'</span></div>';
    echo '</section>';
}
?>
<?php elseif($section==='garage'): ?>
<section class="cm-sheet">
<?php $cars=q_all('SELECT * FROM cm_car WHERE customer=? ORDER BY id DESC',[$cid]);
foreach($cars as $car){
    echo '<div class="cm-row"><strong>'.h($car['model'].' · '.$car['year'].' '.$car['engine']).'</strong><a href="/search?q='.rawurlencode($car['model']).'">Подобрать детали</a>'.cm_form('removeCar',['id'=>$car['id']],'').cm_end('Удалить',false,'data-confirm="Удалить автомобиль из гаража?"').'</div>';
}
?>
<h2>Добавить автомобиль</h2>
<?= cm_form('car').cm_field('model','Марка и модель').cm_field('year','Год выпуска','','number',true,'min="1900"').cm_field('engine','Двигатель или модификация','','text',false).cm_end('Сохранить автомобиль') ?>
</section>
<?php elseif($section==='profile'): ?>
<section class="cm-sheet"><h2><?= h($client['email']) ?></h2>
<?php if(!$client['verified'])echo cm_form('resend',[],'cm-row').cm_end('Отправить письмо повторно'); ?>
<?php if($client['verified']): ?>
<?= cm_form('profile',[],'cm-stack') ?>
<div class="cm-grid"><?= cm_field('name','Ваше имя',$client['name'],'text',true,'autocomplete="name" maxlength="80"').cm_field('phone','Контактный телефон',$client['phone'],'tel',false,'autocomplete="tel" maxlength="40"') ?></div>
<?= cm_field('address','Адрес для курьера',$client['address'],'text',false,'autocomplete="street-address" maxlength="400"') ?>
<small>Эти данные подставятся в новые заказы. Уже оформленные заказы останутся без изменений.</small>
<?= cm_end('Сохранить контакты') ?><?php endif ?>
<?= cm_form('consent',[],'cm-row').cm_check('consent','Получать новости, бонусы и промокоды по почте',(bool)$client['consent']).cm_end('Сохранить') ?>
<?= cm_form('logout',[],'cm-row').cm_end('Выйти из кабинета',false) ?>
</section>
<?php elseif($section==='balance'): $b=cm_balance($cid); ?>
<section class="cm-sheet"><div class="cm-row"><h2>Бонусы на <?= cm_rub($b['points']) ?></h2><strong>К выплате магазином <?= cm_rub($b['money']) ?></strong></div>
<?php $entries=q_all('SELECT * FROM cm_ledger WHERE customer=? ORDER BY id DESC LIMIT 200',[$cid]);
if(!$entries)cm_empty('Здесь будут отражены оплаты заказов, возвраты и бонусы.');
foreach($entries as $e): ?>
<div class="cm-row"><span><?= cm_time($e['created']) ?></span><strong><?= h($e['kind']) ?></strong><span><?= $e['sale']?'Заказ №'.$e['sale']:'' ?></span><b><?= cm_rub($e['amount']?:$e['bonus']) ?></b></div>
<?php endforeach ?></section>
<?php elseif($section==='returns'): ?>
<section class="cm-sheet">
<?php $returns=q_all('SELECT r.*,l.title,f.ref,f.created payout FROM cm_return r JOIN cm_order o ON r.sale=o.id JOIN cm_line l ON r.line=l.id LEFT JOIN cm_refund f ON f.claim=r.id WHERE o.customer=? ORDER BY r.id DESC',[$cid]);
if(!$returns)cm_empty('Заявок пока нет. Чтобы оформить возврат, найдите товар в полученном заказе.');
foreach($returns as $r): ?>
<div class="cm-row"><div><strong>Заявка №<?= $r['id'] ?> · заказ №<?= $r['sale'] ?></strong>
<small><?= h($r['title']).' · '.$r['qty'].' шт. · '.cm_time($r['created']) ?></small>
<p><?= nl2br(h($r['reason'])) ?></p>
<?php if($r['amount']!==null): ?>
<p><?= $r['ref']!==null?'Магазин записал выплату':'К выплате' ?> <?= cm_rub($r['amount']) ?> · Возвращено бонусов на <?= cm_rub($r['bonus']) ?></p>
<?php if($r['ref']!==null): ?><small>Документ <?= h($r['ref']) ?> · <?= cm_time($r['payout']) ?></small><?php endif ?>
<?php endif ?></div><b><?= CM_RET[$r['state']] ?></b></div>
<?php endforeach ?>
<a href="/account/orders">К заказам</a></section>
<?php elseif($section==='request'): ?>
<section class="cm-sheet"><?php try{
    $o=cm_request_offer((int)($_GET['offer']??0));
    echo '<h2>'.h($o['title']).'</h2><p>'.h($o['brand'].' · '.$o['sku']).' · '.cm_rub($o['retail']).' за шт.</p>';
    echo cm_form('request',['id'=>$o['id'],'price'=>$o['retail']]).cm_field('qty','Количество',1,'number',true,'min="1" max="'.$o['qty'].'"').cm_end('Запросить поставку');
}catch(Throwable $e){cm_empty(cm_safe($e));} ?></section>
<?php elseif($section==='checkout'): ?>
<section class="cm-sheet">
<?php if(!$quote): ?>
<?php
$contact=q_one("SELECT recipient,phone FROM cm_order WHERE customer=? AND phone<>'' ORDER BY id DESC LIMIT 1",[$cid]);
$direct=$buy===null?null:(products_all(false,false,[$buy],false)[$buy]??null);
$predefined=['pickup'];$routes=[];
foreach(cm_delivery() as $key=>$d){
    $r=cm_cfg('delivery',[])[$key]??[];
    $point=($r['driver']??'')==='ozon-delivery';
    if($point)$predefined[]=$key;
    $routes[$key]=$d['label'].($point?' · ПВЗ '.($r['point_id']??''):'').' · '.cm_rub($d['price']);
}
?>
<?= cm_form('quote',[],'cm-stack',$checkoutPath) ?>
<?php if($buy!==null): ?>
<div class="cm-row"><div><strong><?= h($direct['name']??'Товар недоступен') ?></strong><small><?= h($direct['sku']??'') ?></small></div>
<?= cm_field('qty','Количество, шт.',$values['qty']??1,'number',true,'min="1" max="99"') ?></div>
<?php else: ?>
<input type="hidden" name="cart" data-selection="<?= h($selection) ?>">
<div class="cm-row"><strong data-selected-summary></strong><a href="/cart">Изменить корзину</a></div>
<noscript>Для загрузки выбранных товаров включите JavaScript.</noscript>
<?php endif ?>
<h2>Получатель</h2>
<div class="cm-grid">
<?= cm_field('recipient','Имя и фамилия',$values['recipient']??($client['phone']?$client['name']:($contact['recipient']??$client['name'])),'text',true,'autocomplete="name" maxlength="80"') ?>
<?= cm_field('phone','Телефон с кодом страны',$values['phone']??($client['phone']?:($contact['phone']??'')),'tel',true,'autocomplete="tel" maxlength="40" placeholder="+7 900 000-00-00"') ?>
</div>
<h2>Доставка и оплата</h2>
<div class="cm-grid">
<?= cm_select('delivery','Как получить',$routes,$values['delivery']??'','data-points="'.h(cm_json($predefined)).'"') ?>
<?= cm_select('method','Как оплатить',cm_methods(),$values['method']??'') ?>
</div>
<?php if(site('address')): ?><small data-pickup>Самовывоз · <?= h(site('address')) ?></small><?php endif ?>
<?php if(count($routes)>1)echo cm_field('address','Город, улица, дом, квартира',$values['address']??$client['address'],'text',false,'autocomplete="street-address" maxlength="400"'); ?>
<div class="cm-grid">
<?= cm_field('coupon','Промокод',$values['coupon']??'','text',false,'maxlength="32"') ?>
<?= cm_field('bonus','Списать бонусы, ₽ (до '.cm_rub(cm_balance($cid)['points']).')',$values['bonus']??'','money',false) ?>
</div>
<div class="cm-row"><a href="/cart">В корзину</a><?= cm_button('Проверить заказ') ?></div></form>
<?php else: ?>
<h2>Проверьте заказ</h2>
<div class="cm-row"><strong><?= h($quote['recipient']) ?></strong><span><?= h($quote['phone']) ?></span></div>
<?php foreach($quote['lines'] as $l): ?><div class="cm-row"><div><strong><?= h($l['title']) ?></strong><small><?= h($l['sku']) ?></small></div><span><?= $l['qty'] ?> шт.</span><b><?= cm_rub($l['qty']*$l['price']) ?></b></div><?php endforeach ?>
<div class="cm-row"><span><?= h(cm_destination($quote)) ?></span><span><?= cm_rub($quote['freight']) ?></span></div>
<?php if($quote['discount']+$quote['bonus']): ?><div class="cm-row">Скидка и бонусы <b>−<?= cm_rub($quote['discount']+$quote['bonus']) ?></b></div><?php endif ?>
<div class="cm-row"><span><?= h(cm_methods()[$quote['method']]) ?></span><h2>Итого <?= cm_rub($quote['total']) ?></h2></div>
<?= cm_form('buy',['nonce'=>$_SESSION['checkout']['nonce']],'cm-stack',$checkoutPath).cm_check('agreement','Подтверждаю заказ и принимаю условия покупки',false,true) ?>
<div class="cm-row"><a target="_blank" href="/legal/terms">Условия покупки</a><a href="<?= h($checkoutPath) ?>">Изменить</a><?= cm_button('Оформить заказ') ?></div></form>
<?php endif ?></section>
<?php endif ?>
</div>
