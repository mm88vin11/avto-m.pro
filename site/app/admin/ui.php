<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function a_url($path = '') { return '/admin' . $path; }
function a_icon($n) { return '<svg class="i" aria-hidden="true"><use href="#i-' . h($n) . '"/></svg>'; }

function a_nav() {
  $new = (int)q_val("SELECT COUNT(*) FROM leads WHERE status = 'new'");
  $drafts = (int)q_val("SELECT COUNT(*) FROM drafts");
  return [
    ['', 'home', 'Сводка', null],
    ['/products', 'kit', 'Товары', $drafts ? ['draft', $drafts] : null],
    ['/categories', 'catalog', 'Категории', null],
    ['/cars', 'car', 'Автомобили', null],
    ['/attributes', 'filter', 'Фильтры', null],
    ['/brands', 'shield', 'Марки деталей', null],
    ['/pages', 'clipboard', 'Страницы', null],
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
  ?><!doctype html>
<html lang="ru" data-base="<?= h(BASE) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= h($title) ?> · Админка AVTO-M</title>
<meta name="robots" content="noindex, nofollow"><link rel="icon" href="/favicon.ico"><link rel="stylesheet" href="<?= asset('css/admin.css') ?>"><script src="<?= asset('js/admin.js') ?>" defer></script></head>
<body class="adm" data-csrf="<?= h(csrf_token()) ?>">
<?php require APP_DIR . '/views/_icons.php'; ?>
<?php if ($u): ?>
<header class="a-top">
  <button class="a-burger" type="button" data-a-menu aria-label="Меню"><?= a_icon('menu') ?></button>
  <a class="a-logo" href="/admin"><img class="logo-img" src="<?= h(site_img('logo')) ?>" alt="AVTO-M" width="220" height="68"><span>Управление</span></a>
  <div class="a-top-r">
    <a class="a-btn a-btn-ghost" href="/" target="_blank" rel="noopener" data-tour-id="open-site"><?= a_icon('external') ?><span>Открыть сайт</span></a>
    <a class="a-user" href="/admin/account" title="Мой профиль"><span><?= h(mb_substr($u['name'], 0, 1)) ?></span><b><?= h($u['name']) ?></b></a>
  </div>
</header>
<div class="a-wrap">
<nav class="a-side" aria-label="Разделы">
  <?php foreach (a_nav() as [$p, $ic, $t, $b]): $on = $active === $p; ?>
    <a href="/admin<?= $p ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= a_icon($ic) ?><span><?= h($t) ?></span><?php if ($b): ?><b class="a-badge a-badge-<?= $b[0] ?>"><?= (int)$b[1] ?></b><?php endif; ?></a>
  <?php endforeach; ?>
  <div class="a-side-sep"></div>
  <a href="/admin/history"<?= $active === '/history' ? ' aria-current="page"' : '' ?>><?= a_icon('clock') ?><span>История правок</span></a>
  <a href="/admin/backups"<?= $active === '/backups' ? ' aria-current="page"' : '' ?>><?= a_icon('lock') ?><span>Резервные копии</span></a>
  <?php if (is_owner()): ?><a href="/admin/users"<?= $active === '/users' ? ' aria-current="page"' : '' ?>><?= a_icon('building') ?><span>Сотрудники</span></a><?php endif; ?>
  <a href="/admin/help"<?= $active === '/help' ? ' aria-current="page"' : '' ?>><?= a_icon('info') ?><span>Инструкция</span></a>
  <form method="post" action="/admin/logout"><?= csrf_field() ?><button type="submit"><?= a_icon('arrow-left') ?><span>Выйти</span></button></form>
</nav>
<main class="a-main" id="main">
<?php $stour = a_section_tour($active); if ($stour && !a_tour_due($u)): $sk = 'tour.' . (int)$u['id'] . '.' . ($active === '' ? 'home' : preg_replace('~[^a-z/]~', '', $active)); ?><script type="application/json" id="a-stour" data-sec="<?= h($active === '' ? 'home' : $active) ?>"<?= !setting_raw($sk) || !empty($_GET['stour']) ? ' data-auto' : '' ?>><?= json_encode($stour, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script><?php endif; ?>
<?php if (a_tour_due($u)): ?><script type="application/json" id="a-tour"><?= json_encode(a_tour_steps(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script><?php endif; ?>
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
  } else $out .= '<input id="' . $id . '" type="' . h($type) . '" name="' . h($name) . '" value="' . h($value) . '"' . $req . $ph . $extra . '>';
  if ($hint) $out .= '<p class="a-hint">' . $hint . '</p>';
  if ($err) $out .= '<p class="a-err">' . h($err) . '</p>';
  return $out . '</div>';
}
function a_check($name, $label, $checked, $hint = '') {
  return '<label class="a-switch"><input type="checkbox" name="' . h($name) . '" value="1"' . ($checked ? ' checked' : '') . '><span class="a-sw" aria-hidden="true"></span><span><b>' . h($label) . '</b>' . ($hint ? '<small>' . h($hint) . '</small>' : '') . '</span></label>';
}

/** Выбор фото: превью + кнопка загрузки, значение — id фото */
function a_photo_pick($name, $photoId, $label = 'Фото') {
  $ph = $photoId ? photo_row($photoId) : null;
  return '<div class="a-field"><span class="a-lbl">' . h($label) . '</span><div class="a-photo-pick" data-photo-pick><input type="hidden" name="' . h($name) . '" value="' . (int)$photoId . '">'
    . '<div class="a-photo-prev">' . ($ph ? '<img src="' . h(img_url($ph, 400)) . '" alt="">' : a_icon('photo')) . '</div>'
    . '<div class="a-photo-btns"><label class="a-btn a-btn-soft"><input type="file" accept="image/jpeg,image/png,image/webp" hidden data-photo-file>' . a_icon('plus') . 'Загрузить</label>'
    . '<button type="button" class="a-btn a-btn-ghost" data-photo-clear' . ($ph ? '' : ' hidden') . '>Убрать</button></div></div></div>';
}

function a_status_badge($p, $hasDraft) {
  if (!$p['published']) return '<span class="a-pill a-pill-gray">' . ($hasDraft ? 'Черновик' : 'Скрыт') . '</span>';
  return $hasDraft ? '<span class="a-pill a-pill-warn">Есть изменения</span>' : '<span class="a-pill a-pill-ok">На сайте</span>';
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
      ['css:.a-steps-nav', 'Шаги карточки', 'Нажмите на шаг, чтобы перейти к нему. Номера — порядок заполнения.'],
      ['css:#photos', 'Фото', 'Перетащите фото в рамку. Первое — главное, порядок меняется перетаскиванием.'],
      ['css:#mp', 'Цена и где купить', 'Вставьте ссылки на товар на Wildberries и Ozon прямо из адресной строки браузера.'],
      ['css:#compat', 'К каким машинам подходит', 'Добавьте марку, модель, годы и кузов. По этим данным работает подбор на сайте.'],
      ['css:button.a-btn|Сохранить черновик', 'Черновик', 'Сохраняет правки, но сайт пока не меняется.'],
      ['css:button.a-btn|Предпросмотр', 'Предпросмотр', 'Покажет сайт с вашими правками — видите только вы.'],
      ['css:button.a-btn|Опубликовать', 'Опубликовать', 'Правки сразу появятся на сайте. Ошиблись — верните прошлую версию в «Истории».'],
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
      ['css:.a-main h1', 'Марки деталей', 'Производители: описание, логотип и факты для блока «Марки в каталоге».'],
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
    ],
    '/users' => [
      ['css:form.a-card h2|Добавить сотрудника', 'Сотрудники', 'Имя, логин и роль. Пароль покажется один раз — передайте его лично.'],
    ],
  ];
}
function a_section_tour($active) { $t = a_section_tours(); return $t[$active] ?? null; }

/* ---------- обучение при первом входе ----------
   Показывается каждому сотруднику один раз: после «Понятно» или «Пропустить» отметка пишется в базу
   (настройка tour.<id пользователя>), поэтому обучение не всплывает снова ни на этом, ни на другом устройстве.
   Пройти заново можно из «Инструкции» (ссылка с ?tour=1). */
function a_tour_due($u) {
  if (!$u) return false;
  if (!empty($_GET['tour'])) return true;
  return !setting_raw('tour.' . (int)$u['id']);
}
function a_tour_done($u, $sec = null) { if ($u) setting_save('tour.' . (int)$u['id'] . ($sec !== null && $sec !== '' ? '.' . preg_replace('~[^a-z/]~', '', $sec) : ''), now()); }
function a_tour_steps() {
  return [
    ['', 'Добро пожаловать в управление сайтом', 'За минуту покажем, где что находится. Всё, что вы меняете здесь, сначала сохраняется черновиком — на сайт попадает только после кнопки «Опубликовать».'],
    ['/admin', 'Сводка', 'Главная страница админки: новые заявки, черновики и подсказки, что ещё заполнить.'],
    ['/admin/leads', 'Заявки', 'Сюда приходят заявки с сайта. Открывайте, звоните клиенту и меняйте статус: «Новая» → «В работе» → «Выполнена».'],
    ['/admin/products', 'Товары', 'Фото, цены, ссылки на Wildberries и Ozon, характеристики и автомобили, к которым подходит деталь. Найти товар можно по артикулу.'],
    ['/admin/pages', 'Страницы', 'Тексты всех страниц, баннеры главной и скорость их смены, порядок блоков. Кнопка «Предпросмотр» покажет страницу до публикации.'],
    ['/admin/images', 'Картинки сайта', 'Логотип, значок во вкладке браузера, здание в «О компании», 3D-значки и картинки пустых страниц. Загрузите новую — сайт сам её уменьшит и сожмёт.'],
    ['/admin/settings', 'Настройки', 'Телефон, адрес, часы работы, почта для заявок и номер Яндекс Метрики.'],
    ['/admin/history', 'История правок', 'Любую правку видно здесь, и её можно вернуть. Ошибиться не страшно.'],
    ['open-site', 'Открыть сайт', 'Проверьте, как всё выглядит для покупателей. Обучение можно пройти ещё раз в разделе «Инструкция».'],
  ];
}

