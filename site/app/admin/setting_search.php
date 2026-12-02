<?php
if (!defined('AVTOM')) exit;
$entries = [
 ['Маркетплейсы и ссылки магазинов','/products/mp#stores','где изменить кнопки площадок авито avito яндекс маркет озон вайлдберриз wb цвета логотипы'],
 ['Импорт фото и новых товаров','/products/mp#card-content','загрузить картинки описание характеристики из маркетплейсов автоматически'],
 ['Цены и артикулы','/products','изменить стоимость удалить отметить товар массовое удаление'],
 ['Обновить цены из Excel','/products/import','загрузить прайс xlsx эксель таблица csv'],
 ['Телефон компании','/settings#f_phone','поменять номер связь позвонить контакты'],
 ['Почта для заявок','/settings#f_notify_emails','куда приходят письма email адрес получателя'],
 ['Почтовый сервер','/settings#f_mail_host','настроить отправку писем smtp почта домен'],
 ['Пароль и профиль','/account','сменить пароль имя пользователя'],
];
foreach (a_guide() as $guide) {
  $route=$guide['route'];
  if ($route===null || (!is_owner() && $route==='/users')) continue;
  $entries[]=[$guide['title'],$route,mb_substr(strip_tags($guide['md']),0,1200)];
}
?>
<div class="setting-finder"><input type="search" aria-label="Найти настройку" placeholder="Найти настройку" autocomplete="off" data-setting-search>
<div class="setting-results" hidden><?php foreach ($entries as [$title,$route,$terms]): ?><a hidden href="/admin<?= h($route) ?>" data-terms="<?= h($title.' '.$terms) ?>"><?= h($title) ?></a><?php endforeach; ?><span hidden>Совпадений нет</span></div></div>
