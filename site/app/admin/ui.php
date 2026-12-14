<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function a_url($path = '') { return '/admin' . $path; }
function a_icon($n) { return '<svg class="i" aria-hidden="true"><use href="#i-' . h($n) . '"/></svg>'; }

function a_nav() {
  $new = (int)q_val("SELECT COUNT(*) FROM leads WHERE status = 'new'");
  $drafts = (int)q_val("SELECT COUNT(*) FROM drafts WHERE entity='product'");
  return [
    ['', 'home', 'Сводка', null],
    ['/products', 'kit', 'Товары', $drafts ? ['draft', $drafts] : null],
    ['/avito', 'bag', 'Авито', null],
    ['/categories', 'catalog', 'Категории', null],
    ['/cars', 'car', 'Автомобили', null],
    ['/attributes', 'filter', 'Фильтры', null],
    ['/brands', 'shield', 'Бренды', null],
    ['/pages', 'clipboard', 'Страницы', null],
    ['/news', 'list', 'Новости', null],
    ['/images', 'photo', 'Картинки сайта', null],
    ['/leads', 'chat', 'Заявки', $new ? ['new', $new] : null],
    ['/settings', 'wrench', 'Настройки', null],
  ];
}

/** Шапка админки */
function a_head($title, $active = '') {
  private_headers();
  header('Content-Type: text/html; charset=utf-8');
  $u = admin_user();
  $mailUnread=$u ? admin_mail_unread((int)$u['id']) : 0;
  ?><!doctype html>
<html lang="ru" data-base="<?= h(BASE) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= h($title) ?> · Админка AVTO-M</title>
<meta name="robots" content="noindex, nofollow"><link rel="manifest" href="/assets/admin.webmanifest"><link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png"><link rel="icon" href="/favicon.ico"><script><?= JS_THEME_BOOT ?></script><link rel="stylesheet" href="<?= asset('css/admin-style.css') ?>"><script src="<?= asset('js/admin.js') ?>" defer></script><script defer src="<?= asset('js/scroll-controls.js') ?>"></script></head>
<body class="adm" data-csrf="<?= h(csrf_token()) ?>">
<?php if ($u && $title !== 'Авито'): ?><script src="<?= asset('js/avito-progress.js') ?>" defer></script><?php endif; ?>
<?php require APP_DIR . '/views/_icons.php'; ?>
<?php if ($u && ($nt = setting_raw('admin_notice'))) { q('DELETE FROM settings WHERE key = ?', ['admin_notice']); flash((string)$nt); } ?>
<?php if ($u): ?>
<header class="a-top">
  <button class="a-burger" type="button" data-a-menu aria-label="Меню"><?= a_icon('menu') ?></button>
  <a class="a-logo" href="/admin"><img class="logo-img" src="<?= h(site_img('logo')) ?>" alt="AVTO-M" width="220" height="68"><span>Управление</span></a>
  <?php require __DIR__.'/setting_search.php'; ?>
  <div class="a-top-r"><a class="a-btn a-btn-ghost" href="/admin/notifications" aria-label="<?= $mailUnread ? 'Уведомления, новых ошибок почты: '.$mailUnread : 'Уведомления' ?>"><?= a_icon('mail') ?><span>Уведомления</span><?php if ($mailUnread): ?><b class="a-mail-badge"><?= $mailUnread ?></b><?php endif; ?></a>
    <button class="a-theme" type="button" data-a-theme aria-label="Светлая или тёмная тема" title="Светлая или тёмная тема"><span class="th-moon"><?= a_icon('moon') ?></span><span class="th-sun"><?= a_icon('sun') ?></span></button>
    <a class="a-btn a-btn-ghost" href="/" target="_blank" rel="noopener" data-tour-id="open-site"><?= a_icon('external') ?><span>Открыть сайт</span></a>
    <a class="a-user" href="/admin/account" title="Мой профиль"><span><?= h(mb_substr($u['name'], 0, 1)) ?></span><b><?= h($u['name']) ?></b></a>
  </div>
</header>
<div class="a-wrap">
<nav class="a-side" aria-label="Разделы">
  <?php foreach (a_nav() as [$p, $ic, $t, $b]): $on = $active === $p; ?>
    <a href="/admin<?= $p ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= a_icon($ic) ?><span><?= h($t) ?></span><?php if ($b): ?><?php if ($b[0] === 'draft'): ?><span class="a-nav-attention" title="Есть товары к публикации" role="img" aria-label="Есть товары к публикации"></span><?php else: ?><b class="a-badge a-badge-<?= $b[0] ?>"><?= (int)$b[1] ?></b><?php endif; ?><?php endif; ?></a>
  <?php endforeach; ?>
  <a href="/admin/notifications"><?= a_icon('mail') ?> Уведомления и почта<?php if ($mailUnread): ?><b class="a-mail-badge"><?= $mailUnread ?></b><?php endif; ?></a><div class="a-side-sep"></div>
  <a href="/admin/history"<?= $active === '/history' ? ' aria-current="page"' : '' ?>><?= a_icon('clock') ?><span>История правок</span></a>
  <a href="/admin/backups"<?= $active === '/backups' ? ' aria-current="page"' : '' ?>><?= a_icon('lock') ?><span>Резервные копии</span></a>
  <?php if (is_owner()): ?><a href="/admin/users"<?= $active === '/users' ? ' aria-current="page"' : '' ?>><?= a_icon('building') ?><span>Менеджеры</span></a><?php endif; ?>
  <a href="/admin/help"<?= $active === '/help' ? ' aria-current="page"' : '' ?>><?= a_icon('info') ?><span>Инструкция</span></a>
  <form method="post" action="/admin/logout"><?= csrf_field() ?><button type="submit"><?= a_icon('arrow-left') ?><span>Выйти</span></button></form>
</nav>
<main class="a-main" id="main">
<p class="product-list-loading" data-product-loading hidden role="status"><span aria-hidden="true"></span> Загружаем товары…</p>
<?php $stour = a_section_tour($active); if ($stour): ?><script type="application/json" id="a-stour" data-sec="<?= h($active === '' ? 'home' : $active) ?>"><?= json_encode($stour, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script><?php endif; ?>
<?= a_onboard_html($u) ?>
<?= a_section_help($active) ?>
<?php foreach (flash() as [$k, $m]): ?><div class="a-flash a-flash-<?= h($k) ?>" role="status"><?= a_icon($k === 'ok' ? 'check-circle' : 'alert') ?><span><?= $m ?></span></div><?php endforeach; ?>
<?php else: ?>
<main class="a-auth">
<?php endif;
}

function a_foot() {
  if (admin_user()) echo '</main></div>';
  else echo '</main>';
  echo '<div class="a-toast" id="a-toast" hidden role="status"></div></body></html>';
}

function flash($msg = null, $kind = 'ok') {
  session_start_admin();
  if ($msg !== null) { $_SESSION['flash'][] = [$kind, $msg]; return []; }
  $f = $_SESSION['flash'] ?? [];
  unset($_SESSION['flash']);
  return $f;
}

/** Поле формы */
function a_market_product_sources(array $sources, int $productId): void {
  if (!$sources) return;
  $labels = ['wb' => 'Wildberries', 'ozon' => 'Ozon', 'ymarket' => 'Яндекс Маркет'];
  $docLabels = ['Certificate' => 'Сертификат', 'Declaration' => 'Декларация'];
  $statuses = ['approved' => 'одобрен', 'listed' => 'указан в кабинете', 'awaiting_verification' => 'ожидает проверки',
    'verification' => 'на проверке', 'declined' => 'отклонён', 'wb:unverified'=>'WB не подтвердил документ'];
  ?>
  <section class="a-step">
    <h3>Данные из кабинетов продавца</h3>
    <?php foreach ($sources as $market => $facts): ?>
      <details class="a-details">
        <summary><?= h($labels[$market] ?? $market) ?> · <?= h($facts['fetched_at']) ?></summary>
        <?php if (!empty($facts['offer_code'])): ?><p class="a-hint">Артикул на площадке <b><?= h($facts['offer_code']) ?></b></p><?php endif; ?>
        <?php if (!empty($facts['wb_exclude_documents'])): ?>
          <p class="a-hint">В WB продавец указал, что документы не требуются. Для Авито подтвердите это отдельно после проверки товара.</p>
        <?php endif; ?>
        <?php if (($facts['attributes_complete'] ?? true) === false || ($facts['documents_complete'] ?? true) === false): ?>
          <p class="a-hint">Площадка вернула неполный ответ. Данные, полученные ранее, сохранены.</p>
        <?php endif; ?>
        <p><b>ТН ВЭД</b> <?= h(implode(', ', $facts['codes']['TNVED'] ?? []) ?: '—') ?>
          · <b>ОКПД 2</b> <?= h(implode(', ', $facts['codes']['OKPD2'] ?? []) ?: '—') ?></p>
        <?php if (!empty($facts['documents'])): ?><ul class="import-results">
          <?php foreach ($facts['documents'] as $document): ?>
          <li><?= h($docLabels[$document['kind']] ?? 'Документ, уточните тип') ?>
            <?= h($document['number']) ?>
            <?php if (!empty($document['status'])): ?> · <?= h($statuses[$document['status']] ?? $document['status']) ?><?php endif; ?>
            <?php if (!empty($document['expires'])): ?> · действует до <?= h($document['expires']) ?><?php endif; ?>
            <?php if (!empty($document['url'])): ?> <a href="<?= h($document['url']) ?>" target="_blank" rel="noopener">В реестре</a><?php endif; ?>
          </li>
          <?php endforeach; ?>
        </ul><?php endif; ?>
        <?php if (!empty($facts['attributes'])): ?><div class="a-table-wrap"><table class="a-table a-table-compact"><tbody>
          <?php foreach ($facts['attributes'] as $name => $values): ?>
            <tr><th><?= h($name) ?></th><td><?= h(implode(', ', $values)) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
        <?php if (is_owner() && !empty($facts['payload_sections'])): ?>
          <p><a class="a-btn a-btn-soft a-btn-sm" href="/admin/avito/source-data/<?= $productId ?>/<?= h($market) ?>">Скачать ответ API</a></p>
        <?php endif; ?>
      </details>
    <?php endforeach; ?>
  </section>
  <?php
}

function a_field($name, $label, $value, $opts = []) {
  $type = $opts['type'] ?? 'text';
  $id = 'f_' . preg_replace('~[^a-z0-9_]~i', '_', $name);
  $err = $opts['error'] ?? '';
  $hint = $opts['hint'] ?? '';
  $req = !empty($opts['required']) ? ' required' : '';
  $ph = isset($opts['placeholder']) ? ' placeholder="' . h($opts['placeholder']) . '"' : '';
  $extra = $opts['attrs'] ?? '';
  $out = '<div class="a-field' . ($err ? ' is-err' : '') . (!empty($opts['wide']) ? ' a-wide' : '') . '"><label for="' . $id . '">' . h($label) . (!empty($opts['optional']) ? ' <span class="a-opt">необязательно</span>' : '') . '</label>';
  if ($type === 'textarea') $out .= '<textarea id="' . $id . '" name="' . h($name) . '" rows="' . ($opts['rows'] ?? 4) . '"' . $req . $ph . $extra . '>' . h($value) . '</textarea>';
  elseif ($type === 'select') {
    $out .= '<select id="' . $id . '" name="' . h($name) . '"' . $req . $extra . '>';
    foreach ($opts['options'] as $k => $v) $out .= '<option value="' . h($k) . '"' . ((string)$k === (string)$value ? ' selected' : '') . '>' . h($v) . '</option>';
    $out .= '</select>';
  } else {
    $input = '<input id="' . $id . '" type="' . h($type) . '" name="' . h($name) . '" value="' . h($value) . '"' . $req . $ph . $extra . '>';
    $out .= empty($opts['leading_icon']) ? $input : '<span class="a-field-icon">' . a_icon($opts['leading_icon']) . $input . '</span>';
  }
  if ($hint) $out .= '<p class="a-hint">' . $hint . '</p>';
  if ($err) $out .= '<p class="a-err">' . h($err) . '</p>';
  return $out . '</div>';
}
function a_check($name, $label, $checked, $hint = '') {
  return '<label class="a-switch"><input type="checkbox" name="' . h($name) . '" value="1"' . ($checked ? ' checked' : '') . '><span class="a-sw" aria-hidden="true"></span><span><b>' . h($label) . '</b>' . ($hint ? '<small>' . h($hint) . '</small>' : '') . '</span></label>';
}

/** Выбор фото: превью + кнопка загрузки, значение — id фото */
function a_photo_pick($name, $photoId, $label = 'Фото', $size = null) {
  $ph = $photoId ? photo_row($photoId) : null;
  if ($size === null) {
    $sizes = ['banner_id'=>'1600 × 600','banner_m_id'=>'900 × 780','bg_id'=>'1600 × 600','bg_m_id'=>'900 × 780','img_id'=>'800 × 800'];
    preg_match('~(?:^|\[)([a-z_]+)\]?$~D',$name,$field);
    $size = $sizes[$field[1] ?? $name] ?? '1200 × 900';
  }
  return '<div class="a-field"><span class="a-lbl">' . h($label) . '</span><div class="a-photo-pick" data-photo-pick><input type="hidden" name="' . h($name) . '" value="' . (int)$photoId . '">'
    . '<div class="a-photo-prev">' . ($ph ? '<img src="' . h(img_url($ph, 400)) . '" alt="">' : a_icon('photo')) . '</div>'
    . '<div class="a-photo-btns"><label class="a-btn a-btn-soft"><input type="file" accept="image/jpeg,image/png,image/webp" hidden data-photo-file>' . a_icon('plus') . 'Загрузить</label>'
    . '<button type="button" class="a-btn a-btn-ghost" data-photo-clear' . ($ph ? '' : ' hidden') . '>Убрать</button></div></div><small class="a-hint">Рекомендуемый размер '.h($size).' px</small></div>';
}

function a_status_badge($p, $hasDraft) {
  if (!$p['published']) return '<span class="a-pill a-pill-gray">' . ($hasDraft ? 'Скрыт · есть черновик' : 'Скрыт') . '</span>';
  return $hasDraft ? '<span class="a-pill a-pill-warn" title="Витрина показывает последнюю опубликованную версию">Правки ждут публикации</span>' : '<span class="a-pill a-pill-ok">На сайте</span>';
}

function a_require_post() {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return false;
  if (!csrf_ok()) { http_response_code(400); a_head('Ошибка'); echo '<div class="a-card"><h1>Страница устарела</h1><p>Обновите страницу и повторите действие.</p></div>'; a_foot(); exit; }
  return true;
}

/* ---------- инструкция по разделам (30.11) ----------
   ADMIN_GUIDE.md: «## Название {/адрес}». На странице «Инструкция» — раскрывающиеся разделы с кнопкой «Открыть раздел»,
   в каждом разделе админки сверху — подсказка «Как работает этот раздел» с тем же текстом */
function a_guide() {
  static $g = null;
  if ($g !== null) return $g;
  $g = [];
  $md = is_file(APP_DIR . '/ADMIN_GUIDE.md') ? file_get_contents(APP_DIR . '/ADMIN_GUIDE.md') : '';
  $parts = preg_split('~^## ~m', str_replace("\r", '', $md));
  array_shift($parts);
  foreach ($parts as $part) {
    $nl = strpos($part, "\n"); $head = trim($nl === false ? $part : substr($part, 0, $nl)); $body = $nl === false ? '' : trim(substr($part, $nl + 1));
    $route = null;
    if (preg_match('~^(.*?)\s*\{([^}]*)\}$~u', $head, $m)) { $head = trim($m[1]); $route = $m[2]; }
    $g[] = ['title' => $head, 'route' => $route, 'md' => $body];
  }
  return $g;
}
function a_guide_for($active) {
  foreach (a_guide() as $s) if ($s['route'] !== null && $s['route'] === $active) return $s;
  return null;
}
function a_section_help($active) {
  if ($active === '/help') return '';
  $s = a_guide_for($active); if (!$s) return '';
  return '<details class="a-help"><summary>' . a_icon('info') . '<span>Как работает раздел «' . h($s['title']) . '»</span>' . a_icon('chevron-r') . '</summary><div class="a-prose">' . md($s['md']) . '<p class="a-help-btns">' . (a_section_tour($active) ? '<button type="button" class="a-btn a-btn-primary a-btn-sm" data-stour>Показать по шагам</button>' : '') . '<a href="/admin/help#g-' . h(trim($s['route'], '/') ?: 'home') . '">Вся инструкция</a></p></div></details>';
}

/* ---------- пошаговые туры по разделам (30.11) ----------
   При первом заходе сотрудника в раздел тур запускается сам (отметка tour.<id>.<раздел>), потом — кнопкой
   «Показать по шагам» в подсказке раздела. Цели — элементы самой страницы; если элемента нет, шаг пропускается */
function a_section_tours() {
  return [
    '' => [
      ['css:.a-main h1', 'Сводка', 'Здесь начинается рабочий день: всё важное на одной странице.'],
      ['css:.a-card h2|Последние заявки', 'Последние заявки', 'Новые обращения покупателей. Нажмите на заявку, чтобы открыть её и позвонить.'],
      ['css:.a-card h2|Требуют внимания', 'Требуют внимания', 'Товары без фото и без ссылок на маркетплейсы. Нажмите на товар — и заполните недостающее.'],
      ['css:.a-card h2|Переходы на маркетплейсы', 'Переходы на маркетплейсы', 'Сколько раз покупатели нажимали кнопки Wildberries и Ozon на сайте.'],
      ['css:.a-card h2|Искали и не нашли', 'Искали и не нашли', 'Что люди искали на сайте и не нашли. Подсказка, какие товары или названия добавить.'],
      ['css:.a-main a.a-btn|Добавить товар', 'Быстрое действие', 'Новый товар можно добавить прямо отсюда.'],
    ],
    '/products' => [
      ['css:.a-filters input[name="q"]', 'Поиск товара', 'Введите артикул, номер или часть названия — список сразу отфильтруется.'],
      ['css:.a-main a.a-btn|Добавить товар', 'Новый товар', 'Откроется карточка по шагам: основное, фото, цена и ссылки, характеристики, машины.'],
      ['css:.a-main a.a-btn|Выгрузить в Excel', 'Правка в таблице', 'Выгрузите товары, поправьте цены и ссылки в Excel и загрузите обратно кнопкой «Загрузить таблицу».'],
      ['css:.market-grid', 'Цены площадок', 'В строке четыре площадки. Отметьте те, чьи подтверждённые цены должны участвовать в медиане. Справочная цена продавца в расчёт не входит.'],
      ['css:.bulk-product-tools', 'Групповые действия', 'Примените скидку к отмеченным или ко всему каталогу. Перенос в другую категорию применяется к отмеченным товарам.'],
      ['css:.a-product-statuses', 'Импорт и черновики', 'Быстрые фильтры показывают добавленные и обновлённые импортом товары, а также правки, которые ждут публикации.'],
      ['css:.a-steps-nav', 'Шаги карточки', 'Нажмите на шаг, чтобы перейти к нему. Номера — порядок заполнения.'],
      ['css:#photos', 'Фото', 'Перетащите фото в рамку. Первое — главное, порядок меняется перетаскиванием.'],
      ['css:#mp', 'Цена и где купить', 'Вставьте ссылки на товар на Wildberries и Ozon прямо из адресной строки браузера.'],
      ['css:#compat', 'К каким машинам подходит', 'Добавьте марку, модель, годы и кузов. По этим данным работает подбор на сайте.'],
      ['css:button.a-btn|Сохранить черновик', 'Черновик', 'Сохраняет правки, но сайт пока не меняется.'],
      ['css:button.a-btn|Предпросмотр', 'Предпросмотр', 'Покажет сайт с вашими правками — видите только вы.'],
      ['css:button.a-btn|Опубликовать', 'Опубликовать', 'Правки сразу появятся на сайте. Ошиблись — верните прошлую версию в «Истории».'],
    ],
    '/avito' => [
      ['css:.a-main h1', 'Авито', 'Объявления на Авито: какие товары уходят, по какой цене и что ответил Авито.'],
      ['css:.av-statuses', 'Сводка', 'Нажмите на плитку — список покажет только такие объявления: опубликованные, на проверке, отклонённые.'],
      ['css:.av-filters', 'Поиск и фильтры', 'Артикул, номер, название, статус и категория.'],
      ['css:.av-bulk', 'Групповые действия', 'Выберите страницу или все результаты фильтра. Отметки сохраняются при переходе между страницами. Смена фильтра снимает выбор. В «Действиях» можно изменить скидку и подтвердить документы.'],
      ['css:.av-price', 'Цена товара', 'Цена Wildberries, скидка для Авито и итог. Пустая скидка — действует скидка категории или общая.'],
      ['css:.av-tabs', 'Вкладки', 'Категории — разделы Авито. Настройки — ключи, расписание, общая скидка. История — загрузки и ошибки.'],
    ],
    '/categories' => [
      ['css:.a-main h1', 'Категории', 'Разделы каталога. Порядок меняется перетаскиванием строк.'],
      ['css:.a-main a.a-btn|Добавить', 'Новая категория', 'Название, текст, фото детали для плитки и адрес страницы.'],
    ],
    '/cars' => [
      ['css:.a-main h1', 'Справочник автомобилей', 'Слева марки, справа модели выбранной марки. По ним работает подбор на сайте.'],
      ['css:form.a-inline-add', 'Новая марка', 'Впишите марку и нажмите «Добавить».'],
      ['css:form.a-card-flush', 'Модели', 'Годы выпуска и кузова модели. «Как ещё ищут» — русское написание и сленг для поиска.'],
      ['css:button.a-btn|Сохранить модели', 'Сохранить', 'Не забудьте сохранить после правки моделей.'],
    ],
    '/attributes' => [
      ['css:.a-main h1', 'Фильтры и характеристики', 'Длина, сила и другие характеристики товаров.'],
      ['css:.a-main button.a-btn|Сохранить', 'Сохранить', '«Фильтр в каталоге» добавит поле «от — до» в категорию, «В карточке» — покажет характеристику в карточке.'],
    ],
    '/brands' => [
      ['css:.a-main h1', 'Бренды', 'Производители: описание, логотип и факты для блока «Бренды в каталоге».'],
      ['css:.a-main a.a-btn|Добавить', 'Новая марка', 'Добавьте производителя и загрузите логотип.'],
    ],
    '/pages' => [
      ['css:.a-main h1', 'Страницы и тексты', 'Нажмите на страницу, чтобы изменить тексты, баннеры главной и порядок блоков. Правки сохраняются черновиком, как у товаров.'],
    ],
    '/images' => [
      ['css:.a-card h2|Логотип и значок', 'Логотип и значок', 'Логотип сайта и значок во вкладке браузера.'],
      ['css:form.a-img-btns', 'Заменить картинку', 'Нажмите «Заменить» и выберите файл — картинка обновится на сайте сразу.'],
      ['css:.a-main h2|Где меняются остальные картинки', 'Остальные картинки', 'Баннеры — в «Страницах», категории — в «Категориях», фото товаров — в карточке товара.'],
    ],
    '/leads' => [
      ['css:.a-tabs', 'Статусы', 'Заявки по статусам: новые, в работе, ждём клиента, выполненные.'],
      ['css:.a-filters input[name="q"]', 'Поиск заявки', 'По имени, телефону или артикулу.'],
      ['css:.a-main table', 'Список заявок', 'Новые выделены синим. Откройте заявку — статус сменится на «В работе».'],
      ['css:.a-main a.a-btn|Выгрузить в Excel', 'Выгрузка', 'Все заявки таблицей — для отчёта или учёта.'],
    ],
    '/settings' => [
      ['css:.a-card h2|Контакты на сайте', 'Контакты', 'Телефон, почта и часы работы — обновятся в шапке, подвале и на странице контактов.'],
      ['css:.a-card h2|Заявки и аналитика', 'Заявки и аналитика', 'Куда присылать заявки и номер счётчика Яндекс Метрики.'],
      ['css:button.a-btn|Проверить почту', 'Проверить почту', 'Отправит тестовое письмо на адреса для заявок.'],
      ['css:.a-main button.a-btn|Сохранить', 'Сохранить', 'Настройки применяются сразу после сохранения.'],
    ],
    '/backups' => [
      ['css:button.a-btn|Создать копию сейчас', 'Копия сейчас', 'Копия базы и фото создаётся сама раз в сутки, а здесь — сразу.'],
      ['css:a.a-btn|Скачать', 'Скачать', 'Раз в неделю скачивайте последнюю копию и храните у себя.'],
      ['css:.a-restore', 'Восстановить из копии', 'Выберите скачанный файл — вернётся всё на день копии. Текущее состояние сохранится отдельной копией.'],
    ],
    '/users' => [
      ['css:#a-add-user', 'Добавить менеджера', 'Имя, логин, роль и пароль. Пароль можно задать самому или оставить пустым — тогда придумаем надёжный и покажем один раз.'],
      ['css:.a-plist', 'Список менеджеров', 'У каждого — роль и дата последнего входа. «Изменить» — имя и роль, «Новый пароль» — сброс, «Отключить» — закрыть доступ, не удаляя.'],
    ],
  ];
}
function a_section_tour($active) { $t = a_section_tours(); return $t[$active] ?? null; }

/* ---------- обучение (1.12): одно сквозное обучение по всему интерфейсу ----------
   При входе нового сотрудника или входе с нового устройства — плашка «Пройти обучение (≈5 минут) / Пропустить полностью».
   Устройство узнаём по cookie avm_dev_<id пользователя> (2 года): любой ответ на плашке её ставит, и на этом устройстве
   плашка больше не появляется. Пройденное или пропущенное обучение — отметка tour.<id> в базе.
   Само обучение идёт залпом по всем разделам подряд: шаги с адресами, при смене адреса страница открывается сама,
   место в обучении хранится в браузере (localStorage), «Назад» возвращает и на прошлую страницу. */
function a_dev_cookie($u) { return 'avm_dev_' . (int)$u['id']; }
function a_dev_known($u) { return $u && !empty($_COOKIE[a_dev_cookie($u)]); }
function a_dev_mark($u) {
  if (!$u) return;
  setcookie(a_dev_cookie($u), '1', ['expires' => time() + 86400 * 730, 'path' => BASE . '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
}
/** 'new' — сотрудник ещё не проходил и не пропускал обучение; 'device' — проходил, но зашёл с нового устройства; '' — ничего не показываем */
function a_onboard_state($u) {
  if (!$u) return '';
  if (!setting_raw('tour.' . (int)$u['id'])) return 'new';
  return a_dev_known($u) ? '' : 'device';
}
function a_tour_done($u, $sec = null) { if ($u) setting_save('tour.' . (int)$u['id'] . ($sec !== null && $sec !== '' ? '.' . preg_replace('~[^a-z/]~', '', $sec) : ''), now()); }
/** Плашка выбора и данные обучения — в каждой странице админки */
function a_onboard_html($u) {
  $state = a_onboard_state($u);
  $auto = !empty($_GET['tour']);
  $out = '<script type="application/json" id="a-tour" data-uid="' . (int)$u['id'] . '"' . ($auto ? ' data-start' : '') . '>' . json_encode(a_tour_steps(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';
  if ($state === '' || $auto) return $out;
  $first = h(explode(' ', trim((string)$u['name']))[0] ?? '');
  $title = $state === 'new' ? 'Добро пожаловать' . ($first !== '' ? ', ' . $first : '') . '!' : 'Вы зашли с нового устройства';
  $text = $state === 'new'
    ? 'Покажем весь интерфейс за один проход: все разделы по порядку — заявки, товары, карточка товара, справочники, страницы, картинки, настройки, история и резервные копии.'
    : 'На этом устройстве обучение ещё не открывали. Можно пройти его заново — все разделы по порядку — или сразу перейти к работе.';
  return $out . '<div class="a-onb" id="a-onb" role="dialog" aria-modal="true" aria-labelledby="a-onb-t" hidden><div class="a-onb-card">'
    . '<span class="a-onb-ic">' . a_icon($state === 'new' ? 'info' : 'lock') . '</span>'
    . '<h2 id="a-onb-t">' . $title . '</h2><p>' . $text . '</p>'
    . '<ul class="a-onb-facts"><li>' . a_icon('clock') . '<span>Около 5 минут</span></li><li>' . a_icon('check-circle') . '<span>Весь интерфейс, от начала до конца</span></li><li>' . a_icon('arrow-left') . '<span>Можно вернуться на шаг назад или выйти в любой момент</span></li></ul>'
    . '<div class="a-onb-btns"><button type="button" class="a-btn a-btn-primary" data-onb="start">Пройти обучение</button><button type="button" class="a-btn a-btn-ghost" data-onb="skip">Пропустить полностью</button></div>'
    . '<p class="a-onb-note">Пройти обучение позже можно в разделе «Инструкция».</p></div></div>';
}
/** Все шаги по порядку: [адрес страницы, цель, заголовок, текст]. Шаги, чьих элементов на странице нет, пропускаются */
function a_tour_steps() {
  $pid = (int)q_val('SELECT id FROM products ORDER BY id LIMIT 1');
  $card = '/admin/products/' . ($pid ?: 'new');
  $t = a_section_tours();
  // шаги раздела; шаг «заголовок страницы» не повторяем — его текст уже в шаге раздела из меню (см. $join)
  $sec = function ($route, $key, $only = null) use ($t) { $o = []; foreach ($t[$key] ?? [] as $i => $st) if (($only === null || in_array($i, $only, true)) && ($st[0] !== 'css:.a-main h1' || $key === '')) $o[] = [$route, $st[0], $st[1], $st[2]]; return $o; };
  $h1 = function ($key) use ($t) { foreach ($t[$key] ?? [] as $st) if ($st[0] === 'css:.a-main h1') return ' ' . $st[2]; return ''; };
  $steps = [
    ['/admin', '', 'Обучение: весь интерфейс за 5 минут', 'Пройдём все разделы по порядку. Нажимайте «Дальше» или стрелку вправо на клавиатуре. Нужные страницы откроются сами.'],
    ['/admin', 'css:.a-side', 'Меню разделов', 'Все разделы админки. На телефоне меню открывается кнопкой в левом верхнем углу.'],
    ['/admin', 'open-site', 'Открыть сайт', 'Сайт глазами покупателя — откроется в новой вкладке.'],
    ['/admin', 'css:.a-user', 'Ваш профиль', 'Имя и пароль. Здесь же можно сменить пароль.'],
  ];
  $steps = array_merge($steps, $sec('/admin', ''),
    [['/admin', 'css:.a-help', 'Подсказка в каждом разделе', 'Сверху каждого раздела — «Как работает раздел». Раскройте, если что-то забыли.']],
    [['/admin/leads', '/admin/leads', 'Заявки', 'Сюда приходят заявки с сайта: звонок, подбор, вопрос по товару.' . $h1('/leads')]], $sec('/admin/leads', '/leads'),
    [['/admin/products', '/admin/products', 'Товары', 'Каталог: фото, цены, ссылки на Wildberries и Ozon, совместимость с машинами.' . $h1('/products')]], $sec('/admin/products', '/products', [0, 1, 2]),
    [[$card, 'css:.a-main h1', 'Карточка товара', $pid ? 'Так выглядит карточка товара изнутри. Пройдём её по шагам — ничего не сохранится, пока вы не нажмёте кнопку.' : 'Так выглядит новая карточка товара. Пройдём её по шагам — ничего не сохранится, пока вы не нажмёте кнопку.']], $sec($card, '/products', [3, 4, 5, 6, 7, 8, 9]),
    [['/admin/avito', '/admin/avito', 'Авито', 'Выгрузка товаров на Авито.' . $h1('/avito')]], $sec('/admin/avito', '/avito'),
    [['/admin/categories', '/admin/categories', 'Категории', 'Разделы каталога на сайте.' . $h1('/categories')]], $sec('/admin/categories', '/categories'),
    [['/admin/cars', '/admin/cars', 'Автомобили', 'Марки и модели для подбора по машине.' . $h1('/cars')]], $sec('/admin/cars', '/cars'),
    [['/admin/attributes', '/admin/attributes', 'Фильтры', 'Характеристики товаров и фильтры каталога.' . $h1('/attributes')]], $sec('/admin/attributes', '/attributes'),
    [['/admin/brands', '/admin/brands', 'Бренды', 'Производители, которых вы продаёте.' . $h1('/brands')]], $sec('/admin/brands', '/brands'),
    [['/admin/pages', '/admin/pages', 'Страницы', 'Все тексты сайта.' . $h1('/pages')]], $sec('/admin/pages', '/pages'),
    [['/admin/pages/home', 'css:.a-main h1', 'Главная страница', 'Баннеры, тексты и порядок блоков главной. Правки тоже идут через черновик.'],
     ['/admin/pages/home', 'css:button.a-btn|Предпросмотр', 'Предпросмотр страницы', 'Покажет страницу с правками до публикации.'],
     ['/admin/pages/home', 'css:button.a-btn|Опубликовать', 'Публикация', 'Только после этой кнопки правки появятся на сайте.']],
    [['/admin/images', '/admin/images', 'Картинки сайта', 'Логотип, значок вкладки и оформление.' . $h1('/images')]], $sec('/admin/images', '/images'),
    [['/admin/settings', '/admin/settings', 'Настройки', 'Контакты, почта для заявок, Яндекс Метрика.' . $h1('/settings')]], $sec('/admin/settings', '/settings'),
    [['/admin/history', '/admin/history', 'История правок', 'Каждая публикация записывается. Любую можно открыть и вернуть прошлую версию — ошибиться не страшно.']],
    [['/admin/backups', '/admin/backups', 'Резервные копии', 'Копия базы и фото — раз в сутки сама.' . $h1('/backups')]], $sec('/admin/backups', '/backups'),
  );
  if (is_owner()) $steps = array_merge($steps, [['/admin/users', '/admin/users', 'Менеджеры', 'Здесь владелец добавляет менеджеров, выдаёт и сбрасывает пароли, отключает доступ.' . $h1('/users')]], $sec('/admin/users', '/users'));
  $steps[] = ['/admin/account', 'css:.a-main h1', 'Профиль', 'Смените выданный пароль на свой — от 10 символов.'];
  $steps[] = ['/admin/help', '/admin/help', 'Инструкция', 'Подробное описание каждого раздела. Здесь же — кнопка «Пройти обучение заново».'];
  $steps[] = ['/admin', '', 'Готово!', 'Вы прошли весь интерфейс. Если что-то забудется — подсказка «Как работает раздел» есть наверху каждой страницы.'];
  return $steps;
}

function a_settings_fields() {
  return [
    'Тексты шапки и подвала' => [['tagline', 'Девиз', 'Качество по доступной цене'], ['header_note', 'Подпись рядом с логотипом в шапке'], ['footer_text', 'Текст под логотипом в подвале']],
    'Контакты на сайте' => [['phone', 'Телефон'], ['email', 'Почта на сайте'], ['hours', 'Часы работы — полностью', 'Ежедневно с 9:00 до 18:00'], ['hours_short', 'Часы работы — коротко', 'Пн–Вс 9:00–18:00'], ['hours_open', 'Открываемся (для поисковиков)', '09:00'], ['hours_close', 'Закрываемся', '18:00']],
    'Адрес' => [['address', 'Адрес полностью'], ['address_short', 'Адрес коротко (в шапке)'], ['region', 'Регион'], ['city', 'Город'], ['street', 'Улица и дом'], ['map_query', 'Адрес здания для Яндекс Карт'], ['map_latitude','Широта здания','Заполните вместе с долготой при смене адреса'], ['map_longitude','Долгота здания','Координаты в десятичных градусах'], ['map_api_key','Ключ JavaScript API Яндекс Карт','Ограничьте ключ доменом магазина в кабинете Яндекса']],
    'Реквизиты и документы' => [['org_name', 'Продавец полностью'], ['org_short', 'Коротко'], ['inn', 'ИНН'], ['ogrnip', 'ОГРНИП'], ['legal_address', 'Адрес для документов', 'Пусто — берётся адрес выше'], ['privacy_email', 'Почта для вопросов о персональных данных', 'Пусто — почта на сайте'], ['consent_version', 'Дата редакции документов', 'Меняйте, когда правите политику: дата попадёт в документы и в согласия заявок']],
    'Заявки и аналитика' => [['notify_emails', 'Куда присылать заявки', 'Можно несколько адресов через запятую'], ['metrika_id', 'Номер счётчика Яндекс Метрики', 'Только цифры. Счётчик включается после согласия посетителя на cookie'], ['gtm_id', 'Контейнер Google Tag Manager', 'Формат GTM-XXXXXXXX. Оставьте пустым для отключения'], ['yandex_verification', 'Код подтверждения Яндекс Вебмастера', 'Из мета-тега yandex-verification, только значение content']],
    'Ссылки' => [['delivery_url', 'Страница «Условия доставки»', 'Куда ведёт ссылка «Условия доставки» в карточке товара. Пусто — раздел «Доставка» на странице «Как купить»'], ['wb_store_url', 'Магазин на Wildberries', 'Необязательно'], ['ozon_store_url', 'Магазин на Ozon', 'Необязательно'], ['vk_url', 'ВКонтакте', 'Необязательно'], ['tg_url', 'Телеграм-канал', 'Необязательно'], ['max_url', 'MAX', 'Необязательно'], ['mp_tags', 'Метки переходов на Wildberries и Ozon', 'Например: utm_source=avto-m.pro&utm_medium=referral&utm_campaign=site. Добавляются к ссылке, если в ней нет своих меток. По ним в кабинетах WB и Ozon видно продажи с сайта. Пусто — без меток']],
  ];
}
