<?php
if(!defined('AVTOM'))exit;
$heading=$tabs[$section]??(['checkout'=>'Оформление заказа','request'=>'Запрос поставки','login'=>'Личный кабинет','register'=>'Регистрация','forgot'=>'Восстановление пароля','verify'=>'Подтверждение почты','reset'=>'Новый пароль'][$section]);
$smsAvailable=in_array($section,['login','profile'],true)&&cm_phone_enabled();
$smsLogin=$smsAvailable&&$section==='login'&&($_GET['phone']??'')==='1';
if($smsLogin)$heading='Вход по SMS';
$smsFields=static function(?array $pending,bool $profile=false,bool $change=false):string {
    if($pending){
        $token=['challenge'=>$pending['id']];
        $hint=$profile?'Если номер свободен, на него придёт SMS.':'Если вы привязали этот номер, на него придёт SMS.';
        return '<p>'.h($hint).' Номер '.h($pending['mask']).'. Код действует 5 минут с момента запроса.</p>'.
            cm_form('phone_confirm',$token,'cm-stack').
            cm_field('code','Код из SMS','','text',true,'inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="6 цифр"').
            cm_end($profile?'Подтвердить номер':'Войти').
            '<small>Не пришёл код? Через минуту можно ввести номер повторно.</small>'.
            cm_form('phone_cancel',$token,'cm-stack').cm_end('Вернуться к вводу номера',false);
    }
    $form=cm_form('phone_request',[],'cm-stack').
        cm_field('mobile',$change?'Новый мобильный номер':'Мобильный номер','','tel',true,'autocomplete="tel" maxlength="40" placeholder="+7 900 000-00-00"');
    if($profile)$form.=cm_field('password','Текущий пароль кабинета','','password',true,'autocomplete="current-password"').
        cm_check('agree',$change?'Заменить номер после проверки кода и отключить SMS о заказах':'Подключить вход по SMS на мой номер',false,true);
    return $form.cm_end('Получить код');
};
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
<?php if($smsLogin): ?>
<?php if(!cm_phone_pending('login'))cm_empty('Введите номер, который вы подтвердили в профиле.'); ?>
<?= $smsFields(cm_phone_pending('login')) ?>
<a class="cm-button" href="/account/login">Войти по почте и паролю</a>
<?php else: ?>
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
<?php if($section==='login'&&$smsAvailable): ?><a class="cm-button" href="/account/login?phone=1">Войти по SMS</a><?php endif ?>
<div class="cm-row"><?php if($section==='login'): ?><a href="/account/register">Создать аккаунт</a><a href="/account/forgot">Забыли пароль?</a><?php else: ?><a href="/account/login">Вернуться ко входу</a><?php endif ?></div>
<?php endif ?>
</section>
<?php elseif($section==='orders'): ?>
<?php if($payUrl): ?><section class="cm-sheet"><h2>Счёт готов</h2><a rel="noopener noreferrer" class="cm-button cm-primary" href="<?= h($payUrl) ?>">Перейти на страницу оплаты</a></section><?php endif ?>
<?php
$offset=max(0,((int)($_GET['page']??1)-1))*20;
$orders=q_all("SELECT * FROM cm_order WHERE customer=? ORDER BY id DESC LIMIT 21 OFFSET $offset",[$cid]);
if(!$orders)echo '<section class="cm-sheet"><h2>У вас пока нет заказов</h2><p>Выберите детали и перейдите к оформлению из корзины.</p><a class="cm-button cm-primary" href="/catalog">Открыть каталог</a></section>';
foreach(array_slice($orders,0,20) as $o)cm_customer_order($o);
if(count($orders)>20)echo '<a href="?page='.($offset/20+2).'">Следующие заказы</a>';
if(q_val('SELECT 1 FROM cm_request WHERE customer=? LIMIT 1',[$cid]))echo '<p><a href="/account/requests">Мои запросы поставки</a></p>';
?>
<?php elseif($section==='requests'): require APP_DIR.'/commerce/client_requests.php'; ?>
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
<?php $smsLink=$client['verified']?cm_phone_link($cid):null; ?>
<?php if($client['verified']&&($smsAvailable||$smsLink)): ?>
<section id="sms" class="cm-sheet">
<h2>Вход по SMS</h2>
<?php if($smsLink): ?>
<p>Номер для входа <strong><?= h($smsLink['mask']) ?></strong>. Телефон в заказах можно менять отдельно.</p>
<?php if(!$smsAvailable): ?><p class="cm-warning">Отправка SMS приостановлена. Используйте почту и пароль.</p><?php endif ?>
<?php if(cm_phone_enabled(true)||$smsLink['opted']): ?>
<?= cm_form('phone_notices',[],'cm-row').cm_check('notices','Получать SMS о выдаче, отправке и отмене заказов',$smsLink['opted']).cm_end('Сохранить настройки SMS',false) ?>
<?php endif ?>
<?php else: ?>
<p>Вместо пароля можно вводить код из SMS. Привяжите личный номер. Он хранится отдельно от контактов для доставки.</p>
<?php endif ?>
<small>Вход по почте останется доступен. Сброс пароля по почте также отключит вход по SMS.</small>
<?php if($smsAvailable): ?>
<?php if($pending=cm_phone_pending('bind')): ?>
<?= $smsFields($pending,true) ?>
<?php else: ?>
<details<?= $error&&($_POST['task']??'')==='phone_request'?' open':'' ?>><summary><?= $smsLink?'Изменить номер':'Привязать номер' ?></summary>
<?= $smsFields(null,true,(bool)$smsLink) ?>
</details>
<?php endif ?>
<?php endif ?>
<?php if($smsLink): ?>
<details<?= $error&&($_POST['task']??'')==='phone_remove'?' open':'' ?>><summary>Отключить вход по SMS</summary>
<?= cm_form('phone_remove',[],'cm-stack').cm_field('password','Текущий пароль кабинета','','password',true,'autocomplete="current-password"').
    cm_check('remove','Отвязать номер и отключить SMS о заказах',false,true).cm_end('Отвязать номер',false) ?>
</details>
<?php endif ?>
</section>
<?php endif ?>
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
    $days=(int)$o['eta'];
    echo '<div class="cm-row"><span>Количество у поставщика</span><strong>'.(int)$o['qty'].' шт.</strong></div>';
    echo '<div class="cm-row"><span>Ожидаемый срок поставки</span><strong>'.($days?$days.' '.plural($days,'день','дня','дней'):'Сегодня').'</strong></div>';
    echo '<p>Товар пока не резервируется. Магазин подтвердит цену и срок в вашем кабинете.</p>';
    echo cm_form('request',['id'=>$o['id'],'price'=>$o['retail'],'nonce'=>cm_id(),'offer_stamp'=>cm_supply_offer_stamp($o)]).cm_field('qty','Количество',1,'number',true,'min="1" max="'.min(99,$o['qty']).'"').cm_end('Запросить поставку');
    echo '<a href="/account/requests">Мои запросы поставки</a>';
}catch(Throwable $e){cm_empty(cm_safe($e));} ?></section>
<?php elseif($section==='checkout'): ?>
<section class="cm-sheet">
<?php if(!$quote): ?>
<?php
$contact=q_one("SELECT recipient,phone FROM cm_order WHERE customer=? AND phone<>'' ORDER BY id DESC LIMIT 1",[$cid]);
$direct=$buy===null?null:(products_all(false,false,[$buy],false)[$buy]??null);
$predefined=['pickup'];$routes=[];$postcodes=[];$searchable=[];$checkOzon=[];
foreach(cm_delivery() as $key=>$d){
    $r=cm_cfg('delivery',[])[$key]??[];
    if(!empty($r['dynamic_points'])){
        $searchable[]=$predefined[]=$key;
        if(!empty($r['auto_rate'])&&$r['driver']==='ozon-delivery')$checkOzon[]=$key;
        $routes[$key]=$d['label'].' · '.(!empty($r['auto_rate'])?'расчёт по адресу':cm_rub($d['price']));
        continue;
    }
    $point=cm_shipping_point($r);
    if(!$point&&($r['driver']??'')==='cdek-v2')$postcodes[]=$key;
    if($point)$predefined[]=$key;
    $routes[$key]=$d['label'].($point?' · ПВЗ '.$point:'').' · '.cm_rub($d['price']);
}
?>
<?php if($supply!==null)try{$terms=cm_supply_terms($cid,$supply,$buy);}catch(Throwable $e){
    cm_empty(cm_safe($e));echo '<a href="/account/requests">Мои запросы</a></section></div>';return;
} ?>
<?= cm_form('quote',[],'cm-stack',$checkoutPath) ?>
<?php if($buy!==null): ?>
<div class="cm-row"><div><strong><?= h($direct['name']??'Товар недоступен') ?></strong><small><?= h($direct['sku']??'') ?></small></div>
<?php if($supply!==null): ?>
<input type="hidden" name="qty" value="<?= (int)$terms['qty'] ?>"><span><?= (int)$terms['qty'] ?> шт. по <?= cm_rub($terms['price']) ?></span>
<?php else: ?>
<?= cm_field('qty','Количество, шт.',$values['qty']??1,'number',true,'min="1" max="99"') ?>
<?php endif ?></div>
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
<?= cm_select('delivery','Как получить',$routes,$values['delivery']??'','data-points="'.h(cm_json($predefined)).'" data-postcodes="'.h(cm_json($postcodes)).'"') ?>
<?= cm_select('method','Как оплатить',cm_methods(),$values['method']??'') ?>
</div>
<?php if($searchable):
    $result=$_SESSION['cm_points']??[];
    $selectedRoute=$values['delivery']??'';
    $show=($result['customer']??null)===$cid&&($result['route']??null)===$selectedRoute&&($result['expire']??0)>=time();
    ?>
    <div class="cm-stack" data-search-points="<?= h(cm_json($searchable)) ?>" data-check-ozon="<?= h(cm_json($checkOzon)) ?>">
        <div class="cm-actions">
            <?= cm_field('point_query','Город и улица, индекс или код ПВЗ',$values['point_query']??'','search',false,'maxlength="100" autocomplete="off"') ?>
            <?= cm_button('Найти пункты выдачи',false,'name="find_points" value="1" formnovalidate') ?>
        </div>
        <?php if($show): ?>
            <div data-points-for="<?= h($result['route']) ?>">
                <?php if($result['more']): ?><small>Показаны первые 50 пунктов. Уточните улицу или дом для более точного поиска.</small><?php endif ?>
                <?php $choices=[''=>'Выберите адрес'];
                foreach($result['choices'] as $token=>$point)$choices[$token]=$point['address'].' · '.$point['code'];
                echo cm_select('point_choice','Пункт выдачи',$choices,$values['point_choice']??''); ?>
                <small data-selected-point></small>
            </div>
        <?php endif ?>
        <small>Выбор действует 10 минут. Проверьте адрес и цену перед оформлением. При смене адреса повторите поиск.</small>
        <?php if($checkOzon)echo cm_check('ozon_check','Разрешаю передать телефон в Ozon Доставку для проверки доступности',!empty($values['ozon_check'])); ?>
    </div>
<?php endif ?>
<?php if(site('address')): ?><small data-pickup>Самовывоз · <?= h(site('address')) ?></small><?php endif ?>
<?php if($postcodes)echo cm_field('shipping_postcode','Почтовый индекс для курьера СДЭК',$values['shipping_postcode']??'','text',false,'autocomplete="postal-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6"'); ?>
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
<?php if(!empty($quote['point_details'])): $details=json_decode($quote['point_details'],true); ?>
    <p><?= h($details['term']?$details['term'].' · ':'') ?>Пункт и цена проверены до <?= date('H:i',$details['expire']) ?>. При оформлении проверим их ещё раз.</p>
<?php endif ?>
<?php if($quote['discount']+$quote['bonus']): ?><div class="cm-row">Скидка и бонусы <b>−<?= cm_rub($quote['discount']+$quote['bonus']) ?></b></div><?php endif ?>
<div class="cm-row"><span><?= h(cm_methods()[$quote['method']]) ?></span><h2>Итого <?= cm_rub($quote['total']) ?></h2></div>
<?= cm_form('buy',['nonce'=>$_SESSION['checkout']['nonce']],'cm-stack',$checkoutPath).cm_check('agreement','Подтверждаю заказ и принимаю условия покупки',false,true) ?>
<div class="cm-row"><a target="_blank" href="/legal/terms">Условия покупки</a><a href="<?= h($checkoutPath) ?>">Изменить</a><?= cm_button('Оформить заказ') ?></div></form>
<?php endif ?></section>
<?php endif ?>
</div>
