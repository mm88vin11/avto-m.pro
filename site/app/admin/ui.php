<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function a_url($path = '') { return '/admin' . $path; }
function a_icon($n) { return '<svg class="i" aria-hidden="true"><use href="#i-' . h($n) . '"/></svg>'; }

function a_nav() {
  $new = admin_can('leads') ? (int)q_val("SELECT COUNT(*) FROM leads WHERE status = 'new'") : 0;
  $drafts = admin_can('products') ? (int)q_val("SELECT COUNT(*) FROM drafts WHERE entity='product'") : 0;
  $sections = [
    ['', 'home', 'Сводка', null],
    ['/products', 'kit', 'Товары', $drafts ? ['draft', $drafts] : null],
    ['/products/mp', 'price', 'Маркетплейсы', null],
    ['/commerce', 'clipboard', 'Продажи', null],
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
  return array_values(array_filter($sections, static fn($section) => admin_route_allowed($section[0])));
}

/** Шапка админки */
function a_head($title, $active = '') {
  private_headers();
  header('Content-Type: text/html; charset=utf-8');
  $u = admin_user();
  $avitoList = $active === '/avito' && $title === 'Авито';
  $mailUnread=$u && admin_can('leads') ? admin_mail_unread((int)$u['id']) : 0;
  ?><!doctype html>
<html lang="ru" data-base="<?= h(BASE) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= h($title) ?> · Админка AVTO-M</title>
<meta name="robots" content="noindex, nofollow"><link rel="manifest" href="/assets/admin.webmanifest"><link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png"><link rel="icon" href="/favicon.ico"><script><?= JS_THEME_BOOT ?></script>
<?php if ($avitoList): ?>
<link rel="preload" as="style" href="<?= asset('css/admin-style.css') ?>">
<?php else: ?>
<link rel="stylesheet" href="<?= asset('css/admin-style.css') ?>">
<script src="<?= asset('js/avito-progress.js') ?>" defer></script><?php endif; ?>
<?php if ($active==='/commerce'): ?><link rel="stylesheet" href="<?= asset('css/commerce.css') ?>"><script defer src="<?= asset('js/commerce.js') ?>"></script><link rel="stylesheet" href="<?= asset('css/business.css') ?>"><script defer src="<?= asset('js/business.js') ?>"></script><?php endif; ?>
<?php if ($active==='/commerce' && str_starts_with($_SERVER['REQUEST_URI']??'','/admin/commerce/cards')): ?>
<link rel="stylesheet" href="<?= asset('css/studio.css') ?>"><script defer src="<?= asset('js/studio.js') ?>"></script>
<?php endif ?>
<script src="<?= asset('js/admin.js') ?>" defer></script><script defer src="<?= asset('js/scroll-controls.js') ?>"></script></head>
<body class="adm" data-csrf="<?= h(csrf_token()) ?>">
<?php if ($avitoList): ?>
<?php av_progress_entry_script(); ?>
<link rel="stylesheet" href="<?= asset('css/admin-style.css') ?>">
<?php endif; ?>
<?php require APP_DIR . '/views/_icons.php'; ?>
<?php if ($u && is_owner() && ($nt = setting_raw('admin_notice'))) { q('DELETE FROM settings WHERE key = ?', ['admin_notice']); flash((string)$nt); } ?>
<?php if ($u): ?>
<a class="a-skip" href="#main">Перейти к содержанию</a>
<header class="a-top">
  <button class="a-burger" type="button" data-a-menu aria-label="Открыть меню" aria-expanded="false" aria-controls="a-sections"><?= a_icon('menu') . a_icon('close') ?></button>
  <a class="a-logo" href="/admin"><img class="logo-img" src="<?= h(site_img('logo')) ?>" alt="AVTO-M" width="220" height="68"><span>Управление</span></a>
  <?php require __DIR__.'/setting_search.php'; ?>
  <div class="a-top-r"><?php if (admin_can('leads')): ?><a class="a-btn a-btn-ghost" href="/admin/notifications" aria-label="<?= $mailUnread ? 'Уведомления, новых ошибок почты: '.$mailUnread : 'Уведомления' ?>"><?= a_icon('mail') ?><span>Уведомления</span><?php if ($mailUnread): ?><b class="a-mail-badge"><?= $mailUnread ?></b><?php endif; ?></a><?php endif; ?>
    <button class="a-theme" type="button" data-a-theme aria-label="Светлая или тёмная тема" title="Светлая или тёмная тема"><span class="th-moon"><?= a_icon('moon') ?></span><span class="th-sun"><?= a_icon('sun') ?></span></button>
    <a class="a-btn a-btn-ghost" href="/" target="_blank" rel="noopener" aria-label="Открыть сайт в новой вкладке" data-tour-id="open-site"><?= a_icon('external') ?><span>Открыть сайт</span></a>
    <a class="a-user" href="/admin/account" title="Мой профиль · <?= h($u['name']) ?>" aria-label="Мой профиль"><span><?= h(mb_substr($u['name'], 0, 1)) ?></span><b><?= h($u['name']) ?></b></a>
  </div>
</header>
<div class="a-wrap">
<div class="a-menu-shade" aria-hidden="true"></div>
<nav class="a-side" id="a-sections" aria-label="Разделы">
  <?php foreach (a_nav() as [$p, $ic, $t, $b]): $on = $active === $p; ?>
    <a href="/admin<?= $p ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= a_icon($ic) ?><span><?= h($t) ?></span><?php if ($b): ?><?php if ($b[0] === 'draft'): ?><span class="a-nav-attention" title="Есть товары к публикации" role="img" aria-label="Есть товары к публикации"></span><?php else: ?><b class="a-badge a-badge-<?= $b[0] ?>"><?= (int)$b[1] ?></b><?php endif; ?><?php endif; ?></a>
  <?php endforeach; ?>
  <?php if (admin_can('leads')): ?><a href="/admin/notifications"<?= $active === '/notifications' ? ' aria-current="page"' : '' ?>><?= a_icon('mail') ?><span>Уведомления<span class="a-mail-label"> и почта</span></span><?php if ($mailUnread): ?><b class="a-mail-badge"><?= $mailUnread ?></b><?php endif; ?></a><?php endif; ?><div class="a-side-sep"></div>
  <?php if (admin_can('history')): ?><a href="/admin/history"<?= $active === '/history' ? ' aria-current="page"' : '' ?>><?= a_icon('clock') ?><span>История правок</span></a><?php endif; ?>
  <?php if (is_owner()): ?><a href="/admin/backups"<?= $active === '/backups' ? ' aria-current="page"' : '' ?>><?= a_icon('lock') ?><span>Резервные копии</span></a><?php endif; ?>
  <?php if (is_owner()): ?><a href="/admin/users"<?= $active === '/users' ? ' aria-current="page"' : '' ?>><?= a_icon('building') ?><span>Менеджеры</span></a><?php endif; ?>
  <a href="/admin/account"<?= $active === '/account' ? ' aria-current="page"' : '' ?>><?= a_icon('shield') ?><span>Мой профиль</span></a>
  <a href="/admin/help"<?= $active === '/help' ? ' aria-current="page"' : '' ?>><?= a_icon('info') ?><span>Инструкция</span></a>
  <form method="post" action="/admin/logout"><?= csrf_field() ?><button type="submit"><?= a_icon('arrow-left') ?><span>Выйти</span></button></form>
</nav>
<main class="a-main" id="main" tabindex="-1">
<?php $stour = a_section_tour($active); if ($stour): ?><script type="application/json" id="a-stour" data-sec="<?= h($active === '' ? 'home' : $active) ?>"><?= json_encode($stour, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script><?php endif; ?>
<?= a_onboard_html($u) ?>
<?php if (($active === '/products' && $title === 'Товары') || ($active === '/avito' && $title === 'Авито')): ?>
  <?php if ($chapter = a_guide_for($active)): ?>
    <dialog class="a-list-guide" aria-labelledby="a-guide-title">
      <div class="a-guide-bar">
        <h2 id="a-guide-title"><?= h($chapter['title']) ?></h2>
        <form method="dialog"><button type="submit" class="a-btn a-btn-ghost" aria-label="Закрыть справку" autofocus><?= a_icon('close') ?></button></form>
      </div>
      <div class="a-prose">
        <?= a_help_actions($chapter['route'], (bool)$stour) ?>
        <?= a_list_help_topics($chapter['md']) ?>
      </div>
    </dialog>
  <?php endif; ?>
<?php else: ?>
  <?= a_section_help($active) ?>
<?php endif; ?>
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
  // В общих главах скрываем инструкции к формам, доступным только владельцу.
  $md = is_owner() ? str_replace(['<!-- owner -->', '<!-- /owner -->'], '', $md)
    : preg_replace('~<!-- owner -->.*?<!-- /owner -->~s', '', $md);
  $parts = preg_split('~^## ~m', str_replace("\r", '', $md));
  array_shift($parts);
  foreach ($parts as $part) {
    $nl = strpos($part, "\n"); $head = trim($nl === false ? $part : substr($part, 0, $nl)); $body = $nl === false ? '' : trim(substr($part, $nl + 1));
    $route = null;
    if (preg_match('~^(.*?)\s*\{([^}]*)\}$~u', $head, $m)) { $head = trim($m[1]); $route = $m[2]; }
    if (!in_array($route, [null, '', '/start', '/trouble'], true) && !admin_route_allowed($route)) continue;
    $g[] = ['title' => $head, 'route' => $route, 'md' => $body];
  }
  return $g;
}
function a_guide_for($active) {
  foreach (a_guide() as $s) if ($s['route'] !== null && $s['route'] === $active) return $s;
  return null;
}
function a_help_actions(string $route, bool $tour): string {
  $steps = $tour ? '<button type="button" class="a-btn a-btn-primary" data-stour>Показать по шагам</button>' : '';
  return '<p class="a-btns">' . $steps . '<a href="/admin/help#g-' . h(trim($route, '/') ?: 'home') . '">Вся инструкция</a></p>';
}

// В окне над списком открываем только нужную задачу. В полной инструкции сохраняем главы для поиска по странице.
function a_list_help_topics(string $text): string {
  $topics = preg_split('~^### (.+)$~m', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
  $out = md($topics[0]);
  for ($i = 1; $i < count($topics); $i += 2) {
    $out .= '<details class="a-details"><summary>' . h(trim($topics[$i])) . '</summary>' . md($topics[$i + 1]) . '</details>';
  }
  return $out;
}

function a_section_help($active, bool $compact = false) {
  // При фильтрации списка возвращается только ссылка. Инструкция уже есть на странице.
  if ($compact) return '<a class="a-guide-link" data-list-guide href="/admin/help#g-'.h(trim($active,'/')).'" aria-label="Справка по разделу" title="Справка по разделу">'.a_icon('info').'</a>';
  if ($active === '/help') return '';
  $s = a_guide_for($GLOBALS['route'] ?? $active) ?? a_guide_for($active);
  if (!$s) return '';
  return '<details class="a-help"><summary>' . a_icon('info') . '<span>Как работает раздел «' . h($s['title']) . '»</span>' . a_icon('chevron-r') . '</summary><div class="a-prose">'
    . a_help_actions($s['route'], (bool)a_section_tour($active)) . md($s['md']) . '</div></details>';
}

require_once __DIR__ . '/tour.php';

function a_settings_fields() {
  $fields = [
    'Тексты шапки и подвала' => [['tagline', 'Девиз', 'Качество по доступной цене'], ['header_note', 'Подпись рядом с логотипом в шапке'], ['footer_text', 'Текст под логотипом в подвале']],
    'Контакты на сайте' => [['phone', 'Телефон'], ['email', 'Почта на сайте'], ['hours', 'Часы работы — полностью', 'Ежедневно с 9:00 до 18:00'], ['hours_short', 'Часы работы — коротко', 'Пн–Вс 9:00–18:00'], ['hours_open', 'Открываемся (для поисковиков)', '09:00'], ['hours_close', 'Закрываемся', '18:00']],
    'Адрес' => [['address', 'Адрес полностью'], ['address_short', 'Адрес коротко (в шапке)'], ['region', 'Регион'], ['city', 'Город'], ['street', 'Улица и дом'], ['map_query', 'Адрес здания для Яндекс Карт'], ['map_latitude','Широта здания','Заполните вместе с долготой при смене адреса'], ['map_longitude','Долгота здания','Координаты в десятичных градусах'], ['map_api_key','Ключ JavaScript API Яндекс Карт','Ограничьте ключ доменом магазина в кабинете Яндекса']],
    'Реквизиты и документы' => [['org_name', 'Продавец полностью'], ['org_short', 'Коротко'], ['inn', 'ИНН'], ['ogrnip', 'ОГРНИП'], ['legal_address', 'Адрес для документов', 'Пусто — берётся адрес выше'], ['privacy_email', 'Почта для вопросов о персональных данных', 'Пусто — почта на сайте'], ['consent_version', 'Дата редакции документов', 'Меняйте, когда правите политику: дата попадёт в документы и в согласия заявок']],
    'Заявки и аналитика' => [['notify_emails', 'Куда присылать заявки', 'Можно несколько адресов через запятую'], ['metrika_id', 'Номер счётчика Яндекс Метрики', 'Только цифры. Счётчик включается после согласия посетителя на cookie'], ['gtm_id', 'Контейнер Google Tag Manager', 'Формат GTM-XXXXXXXX. Оставьте пустым для отключения'], ['yandex_verification', 'Код подтверждения Яндекс Вебмастера', 'Из мета-тега yandex-verification, только значение content']],
    'Ссылки' => [['delivery_url', 'Страница «Условия доставки»', 'Куда ведёт ссылка «Условия доставки» в карточке товара. Пусто — раздел «Доставка» на странице «Как купить»'], ['wb_store_url', 'Магазин на Wildberries', 'Необязательно'], ['ozon_store_url', 'Магазин на Ozon', 'Необязательно'], ['vk_url', 'ВКонтакте', 'Необязательно'], ['tg_url', 'Телеграм-канал', 'Необязательно'], ['max_url', 'MAX', 'Необязательно'], ['mp_tags', 'Метки переходов на Wildberries и Ozon', 'Например: utm_source=avto-m.pro&utm_medium=referral&utm_campaign=site. Добавляются к ссылке, если в ней нет своих меток. По ним в кабинетах WB и Ozon видно продажи с сайта. Пусто — без меток']],
  ];
  if (!is_owner()) {
    // Одинаковый список для отображения, поиска настроек и приёма полей POST.
    $ownerFields = ['notify_emails', 'map_api_key', 'gtm_id', 'yandex_verification'];
    foreach ($fields as $name => $group) {
      $fields[$name] = array_values(array_filter($group, static fn($field) => !in_array($field[0], $ownerFields, true)));
    }
  }
  return $fields;
}
