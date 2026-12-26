<?php
if (!defined('AVTOM')) exit;
$entries = [
 ['Уведомления и входящие ответы','/notifications','telegram телеграм бот push пуш оповещения iphone айфон телефон экран домой письма ответы imap'],
 ['Цены по картам WB и Ozon','/products/import','кошелек кошелёк зеленая зелёная медиана по карте покупателя цена с карты таблица'],
 ['Маркетплейсы и ссылки магазинов','/products/mp#stores','где изменить кнопки площадок авито avito яндекс маркет озон вайлдберриз wb цвета логотипы'],
 ['Импорт фото и новых товаров','/products/mp#card-content','загрузить картинки описание характеристики из маркетплейсов автоматически'],
 ['Цена и артикул в списке','/products','изменить стоимость вручную поменять ценник код SKU карточка'],
 ['Скидка от цены маркетплейса','/products','поставить процент наценка массово снизить цены озон авито яндекс маркет всем оптом акция вайлдберриз валберес WB'],
 ['Удалить товары','/products','убрать позицию избранные галочки удалить несколько артикулов массовая очистка'],
 ['Ключи API маркетплейсов','/products/mp#mp-access','подключить токен озон вайлдберриз синхронизация client id права'],
 ['Обновить цены из Excel','/products/import','загрузить прайс xlsx эксель таблица csv'],
 ['Телефон компании','/settings#f_phone','поменять номер связь позвонить контакты'],
 ['Почта для заявок','/settings#f_notify_emails','куда приходят письма email адрес получателя'],
 ['Почтовый сервер','/settings#f_mail_host','настроить отправку писем smtp почта домен'],
 ['Пароль и профиль','/account','сменить пароль имя пользователя'],
];
if (is_owner()) {
  $entries[] = ['Добавить или выбрать магазин','/products/mp#mp-shops','профиль продавца API ключи ещё один WB Ozon Яндекс Маркет'];
  $entries[] = ['Яндекс Маркет и ID бизнеса','/products/mp#ymarket-access','проверить привязки ключ токен кабинет продавца'];
  $entries[] = ['Добавить менеджера','/users?new=1','новый сотрудник права доступ логин пароль'];
  $entries[] = ['Права менеджеров','/users','отключить доступ выдать пароль сотруднику изменить разделы'];
  $entries[] = ['Передать права владельца','/users?transfer=1','сменить владельца руководителя передача прав'];
} else {
  $entries = array_filter($entries, static fn($entry) => !in_array($entry[1], [
    '/products/mp#mp-access', '/products/mp#card-content', '/settings#f_notify_emails', '/settings#f_mail_host',
  ], true));
}
if (admin_can('settings')) foreach (a_settings_fields() as $group=>$fields) foreach ($fields as $f) {
  $entries[]=[$f[1],'/settings#f_'.$f[0],$group.' '.($f[2] ?? '')];
}
foreach (a_guide() as $guide) {
  $route=$guide['route'];
  if ($route===null || (!is_owner() && $route==='/users')) continue;
  if (in_array($route,['/start','/trouble'],true)) $route='/help#g-'.trim($route,'/');
  $entries[]=[$guide['title'],$route,mb_substr(strip_tags($guide['md']),0,1200)];
}
$entries = array_filter($entries, static fn($entry) => admin_route_allowed($entry[1]));
?>
<div class="setting-finder"><input type="search" aria-label="Найти настройку" placeholder="Найти настройку" autocomplete="off" data-setting-search>
<div class="setting-results" hidden><?php foreach ($entries as [$entryTitle,$route,$terms]): ?><a hidden href="/admin<?= h($route) ?>" data-terms="<?= h($entryTitle.' '.$terms) ?>"><?= h($entryTitle) ?></a><?php endforeach; ?><span hidden>Совпадений нет</span></div></div>
