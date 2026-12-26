<?php
/** @var string $content */
$s = site();
$M = $GLOBALS['META'];
$title = $M['title'] ?? ($s['name'] . ' — ' . $s['tagline']);
$desc = $M['desc'] ?? content('home')['seo_desc'];
$canon = $M['canonical'] ?? null;
$og = social_url($M['og_image'] ?? site_img('og'));
$robots = (preview_mode() || subfolder_noindex()) ? 'noindex, nofollow' : ($M['robots'] ?? 'index, follow, max-image-preview:large');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$cats = categories_visible();
$navActive = fn($p) => ($path === $p || ($p !== '/' && strpos($path, $p . '/') === 0)) ? ' aria-current="page"' : '';
$logo = site_img('logo');
$sections = [['/', 'Главная'], ['/catalog', 'Продукция'], ['/podbor', 'Подбор по авто'], ['/about', 'О компании'], ['/partners', 'Автосервисам'], ['/how-to-buy', 'Как купить'], ['/contacts', 'Контакты']];
?><!doctype html>
<html lang="ru" data-base="<?= h(BASE) ?>">
<head>
<meta charset="utf-8">
<script><?= JS_BOOT ?></script>
<meta name="viewport" content="width=device-width, initial-scale=1, minimum-scale=1, viewport-fit=cover">
<title><?= h($title) ?></title>
<meta name="description" content="<?= h($desc) ?>">
<meta name="robots" content="<?= h($robots) ?>">
<?php if ($canon): ?><link rel="canonical" href="<?= h(social_url($canon)) ?>">
<?php endif; ?>
<meta name="theme-color" content="#0a1f4d">
<meta name="format-detection" content="telephone=no">
<link rel="icon" href="<?= h(site_icon('ico')) ?>" sizes="48x48">
<link rel="icon" type="image/png" sizes="16x16" href="<?= h(site_icon(16)) ?>">
<link rel="icon" type="image/png" sizes="32x32" href="<?= h(site_icon(32)) ?>">
<link rel="icon" type="image/png" sizes="192x192" href="<?= h(site_icon(192)) ?>">
<link rel="apple-touch-icon" href="<?= h(site_icon(180)) ?>">
<link rel="manifest" href="/site.webmanifest">
<meta property="og:type" content="<?= h($M['og_type'] ?? 'website') ?>">
<meta property="og:site_name" content="AVTO-M">
<meta property="og:locale" content="ru_RU">
<meta property="og:title" content="<?= h($M['og_title'] ?? $title) ?>">
<meta property="og:description" content="<?= h($desc) ?>">
<?php if ($canon): ?><meta property="og:url" content="<?= h(social_url($canon)) ?>">
<?php endif; ?>
<meta property="og:image" content="<?= h($og) ?>">
<?php
$ogPath = parse_url($og, PHP_URL_PATH);
$ogLocal = str_starts_with($og,social_url('/')) && $ogPath ? substr($ogPath,strlen(BASE)) : '';
$ogSize = preg_match('~^/share/[0-9]+-[a-f0-9]{16}\.jpg$~D',$ogLocal)
  ? [1200,630,'mime'=>'image/jpeg'] : ($ogLocal!=='' ? @getimagesize(WEB_DIR.$ogLocal) : false);
if (str_starts_with($og,'https://')): ?>
<meta property="og:image:secure_url" content="<?= h($og) ?>">
<?php endif;

if ($ogSize): ?>
<meta property="og:image:width" content="<?= (int)$ogSize[0] ?>">
<meta property="og:image:height" content="<?= (int)$ogSize[1] ?>">
<meta property="og:image:type" content="<?= h($ogSize['mime']) ?>">
<?php endif; ?>
<meta property="og:image:alt" content="<?= h($M['og_title'] ?? $title) ?>">
<meta name="twitter:image:alt" content="<?= h($M['og_title'] ?? $title) ?>">
<meta name="twitter:image" content="<?= h($og) ?>">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= h($M['og_title'] ?? $title) ?>">
<meta name="twitter:description" content="<?= h($desc) ?>">
<meta name="application-name" content="AVTO-M">
<meta name="apple-mobile-web-app-title" content="AVTO-M">
<?php if ($s['yandex_verification']): ?><meta name="yandex-verification" content="<?= h($s['yandex_verification']) ?>">
<?php endif; ?>
<link rel="preload" href="/assets/fonts/onest-cyrillic-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/montserrat-cyrillic-800-italic.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= asset('css/style.css') ?>">
<?php if(!empty($M['commerce'])): ?><link rel="stylesheet" href="<?= asset('css/commerce.css') ?>"><script src="<?= asset('js/commerce.js') ?>" defer></script><?php endif; ?>
<script src="<?= asset('js/site.js') ?>" defer></script>
<script src="<?= asset('js/avito-progress.js') ?>" defer></script>
<script src="<?= asset('js/interactive.js') ?>" defer></script>
<?php foreach (array_merge([org_jsonld(), ['@context' => 'https://schema.org', '@type' => 'WebSite', 'url' => site_url('/'), 'name' => 'AVTO-M', 'inLanguage' => 'ru', 'potentialAction' => ['@type' => 'SearchAction', 'target' => site_url('/search?q={q}'), 'query-input' => 'required name=q']]], $M['jsonld'] ?? []) as $ld): ?>
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<?php endforeach; ?>
<script defer src="<?= asset('js/scroll-controls.js') ?>"></script></head>
<body class="<?= h($M['body_class'] ?? '') ?>" data-gtm="<?= (preview_mode()||!empty($M['commerce'])) ? '' : h($s['gtm_id']) ?>" data-metrika="<?= h((preview_mode()||!empty($M['commerce'])) ? '' : $s['metrika_id']) ?>">
<?php require __DIR__ . '/_icons.php'; ?>
<a class="skip" href="#main">Перейти к содержимому</a>
<?php if (preview_mode()): ?>
<div class="preview-bar" role="status"><?= icon('info') ?> Предпросмотр: показан черновик. Посетители видят опубликованную версию. <a href="/admin">Вернуться в админку</a></div>
<?php endif; ?>

<header class="hd" id="top">
  <div class="wrap hd-top">
    <a class="hd-company-logo" href="/" aria-label="AVTO-M — на главную"><img src="<?= h($logo) ?>" alt="AVTO-M" width="220" height="68"></a>
    <span class="hd-info"><?= icon('pin') ?><span><?= h($s['address_short']) ?><small><?= h($s['region']) ?></small></span></span>
    <span class="hd-info"><?= icon('clock') ?><span><?= h($s['hours']) ?><small>Перед визитом позвоните</small></span></span>
    <div class="hd-contacts">
      <a class="hd-phone" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click"><?= icon('phone') ?><b><?= h($s['phone']) ?></b></a>
      <a class="hd-mail" href="mailto:<?= h($s['email']) ?>"><?= icon('mail') ?><?= h($s['email']) ?></a>
    </div>
  </div>
</header>
<div class="head" id="header" data-head>
<div class="hbar">
  <div class="wrap">
    <div class="hbar-shell">
      <div class="hbar-in">
        <a class="hb-logo" href="/" aria-label="AVTO-M — на главную"><img src="<?= h($logo) ?>" width="220" height="68" alt="AVTO-M"></a>
        <button class="hd-cat" type="button" aria-expanded="false" aria-controls="menu" data-menu-open><span class="burger" aria-hidden="true"><i></i><i></i><i></i></span><span>Каталог</span></button>
        <nav class="hb-nav" aria-label="Основное меню">
          <a class="hb-vin-link" href="/podbor" data-lead="vin">Подбор по VIN</a>
          <?php foreach (array_slice($sections, 2) as [$url, $label]): ?>
            <a href="<?= h($url) ?>"<?= $navActive($url) ?>><?= h($label) ?></a>
          <?php endforeach; ?>
        </nav>
        <div class="hb-actions">
          <a class="hb-btn hb-call" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click" aria-label="Позвонить: <?= h($s['phone']) ?>"><?= icon('phone') ?><span><?= h($s['phone']) ?></span></a>
          <button class="hd-ic hd-ic-theme" type="button" data-theme-toggle aria-label="Тёмная тема" aria-pressed="false" title="Светлая или тёмная тема"><span class="th-ic th-ic-moon"><?= icon('moon') ?></span><span class="th-ic th-ic-sun"><?= icon('sun') ?></span><span class="th-l">Тема</span></button>
          <a class="hd-ic hd-ic-cmp" href="/compare" aria-label="Сравнение" title="Сравнение"><?= icon('compare') ?><span>Сравнение</span><b class="badge" data-count="compare" hidden>0</b></a>
          <a class="hd-ic hd-ic-cart" href="/cart" aria-label="Корзина" title="Корзина" data-cart-target><?= icon('bag') ?><span>Корзина</span><b class="badge" data-count="cart" hidden>0</b></a>
          <button class="hb-btn hb-menu" type="button" aria-expanded="false" aria-controls="menu" aria-label="Меню" data-menu-open><span class="burger" aria-hidden="true"><i></i><i></i><i></i></span><span>Меню</span></button>
        </div>
      </div>
      <?php if (isset($M['product_back'])): $return = $M['product_back']; ?>
      <a class="hb-btn product-back" href="<?= h($return['url']) ?>" aria-label="Назад <?= h($return['destination']) ?>"><?= icon('arrow-left') ?><span>Назад<span> <?= h($return['destination']) ?></span></span></a>
      <?php endif; ?>
      <form class="search" action="/search" method="get" role="search" data-search>
        <label class="sr" for="q">Поиск по названию, артикулу или номеру</label>
        <input id="q" name="q" type="search" maxlength="160" placeholder="<?= isset($M['product_back']) ? 'Поиск' : 'Название или артикул' ?>" autocomplete="off" aria-autocomplete="list" aria-controls="suggest" aria-expanded="false" enterkeyhint="search" spellcheck="false" value="<?= h(is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>">
        <button class="search-go" type="submit" aria-label="Найти"><?= icon('search') ?><span>Найти</span></button>
        <div class="suggest" id="suggest" role="listbox" hidden></div>
      </form>
    </div>
  </div>
</div>
</div>

<?php $cookieNotice=static function(){ ?>
  <div class="cookie" id="cookie" hidden role="region" aria-label="Файлы cookie">
    <p>Сайт использует файлы cookie и сервисы аналитики.</p>
    <button class="cookie-ok" type="button" data-cookie="all">Принять</button>
  </div>
<?php }; ?>
<main id="main" tabindex="-1">
<?php if(!empty($M['commerce']))$cookieNotice(); ?>
<?= $content ?>
</main>

<footer class="ft">
  <div class="wrap">
    <div class="ft-card">
      <div class="ft-in">
        <div class="ft-brand">
          <img src="<?= h($logo) ?>" width="220" height="68" alt="AVTO-M — Качество по доступной цене" decoding="async" loading="lazy">
          <p><?= h($s['footer_text']) ?></p>
        </div>
        <nav class="ft-col" aria-label="Каталог">
          <p class="ft-h">Каталог</p>
          <?php foreach ($cats as $c): ?><a href="/catalog/<?= h($c['slug']) ?>"><?= h($c['name']) ?></a><?php endforeach; ?>
          <a href="/podbor">Подбор по автомобилю</a>
          <a href="/podbor#vin">Подбор по VIN-номеру</a>
          <a href="/catalog">Весь каталог</a>
        </nav>
        <nav class="ft-col" aria-label="Покупателям">
          <p class="ft-h">Покупателям</p>
          <a href="/about">О компании</a>
<?php if(shop_checkout_open()): ?>          <a href="/account">Личный кабинет</a><?php endif ?>
          <a href="/partners">Автосервисам</a>
          <a href="/how-to-buy">Как купить</a>
          <a href="/novosti">Новости</a>
          <a href="/podderzhka" data-lead="support" data-title="Обращение в поддержку">Обратиться в поддержку</a>
          <a href="/contacts">Контакты</a>
          <a href="/karta-sajta">Карта сайта</a>
        </nav>
        <div class="ft-col ft-contacts">
          <p class="ft-h">Связаться</p>
          <a class="ft-phone" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click"><?= h($s['phone']) ?></a>
          <a href="mailto:<?= h($s['email']) ?>"><?= h($s['email']) ?></a>
          <span><?= h($s['address']) ?></span>
          <span><?= h($s['hours']) ?></span>
        </div>
      </div>
      <div class="ft-preferences">
        <div class="theme-pick" role="radiogroup" aria-label="Оформление сайта">
          <span class="theme-pick-l">Оформление</span>
          <div class="theme-seg">
            <button type="button" role="radio" aria-checked="false" data-theme-set="auto" title="Авто — как на устройстве" aria-label="Автоматическая тема"><?= icon('auto') ?></button>
            <button type="button" role="radio" aria-checked="false" data-theme-set="light" title="Светлая тема" aria-label="Светлая тема"><?= icon('sun') ?></button>
            <button type="button" role="radio" aria-checked="false" data-theme-set="dark" title="Тёмная тема" aria-label="Тёмная тема"><?= icon('moon') ?></button>
          </div>
        </div>
        <a class="ft-studio" href="https://bazadigital.ru/" target="_blank" rel="noopener">
          <img src="/assets/img/baza-studio.webp" alt="" width="28" height="28" loading="lazy" decoding="async">
          <span class="ft-studio-credit">Сайт создан креативной студией разработки <strong>Baza Digital</strong></span>
          <span class="ft-studio-link">Хочу такой сайт</span>
        </a>
      </div>
      <div class="ft-bottom">
        <p>© <?= date('Y') ?> AVTO-M · <?= h($s['org_name']) ?> · ИНН <?= h($s['inn']) ?> · ОГРНИП <?= h($s['ogrnip']) ?>. Информация на сайте не является публичной офертой. Wildberries и Ozon — товарные знаки их правообладателей.</p>
        <nav aria-label="Документы">
          <a href="/legal/privacy">Политика обработки данных</a>
          <a href="/legal/consent">Согласие на обработку</a>
          <a href="/legal/cookies">Cookie</a>
          <a href="/legal/terms">Правовая информация</a>
          <button type="button" class="linklike" data-cookie-settings aria-haspopup="dialog" aria-controls="cookie-settings">Настройки cookie</button>
        </nav>
      </div>
    </div>
  </div>
</footer>

<div class="dock">
  <?php if(empty($M['commerce']))$cookieNotice(); ?>
  <nav class="tabbar" aria-label="Быстрые разделы">
    <?php foreach ([['/', 'home', 'Главная', ['/']], ['/catalog', 'catalog', 'Каталог', ['/catalog', '/product', '/brand', '/search']], ['/podbor', 'car', 'Подбор', ['/podbor', '/avto']], ['/compare', 'compare', 'Сравнение', ['/compare']], ['/cart', 'bag', 'Корзина', ['/cart']]] as [$u, $ic, $t, $match]):
      $on = false; foreach ($match as $m) if ($path === $m || ($m !== '/' && strpos($path, $m . '/') === 0)) $on = true; ?>
      <a href="<?= $u ?>"<?= $on ? ' aria-current="page"' : '' ?><?= $u === '/cart' ? ' data-cart-target' : '' ?>><span class="tab-ic"><?= icon($ic) ?><?php if ($u === '/cart' || $u === '/compare'): ?><b class="badge" data-count="<?= $u === '/cart' ? 'cart' : 'compare' ?>" hidden>0</b><?php endif; ?></span><span><?= $t ?></span></a>
    <?php endforeach; ?>
  </nav>
</div>

<dialog class="modal cookie-settings" id="cookie-settings" aria-labelledby="cookie-title">
  <div class="modal-box">
    <button type="button" class="icon-btn modal-close" data-cookie-close aria-label="Закрыть без изменений"><?= icon('close') ?></button>
    <h2 id="cookie-title">Настройки cookie</h2>
    <p>Необходимые файлы cookie сохраняют ваши настройки и работают всегда.</p>
    <label><input type="checkbox" data-cookie-analytics aria-describedby="cookie-services">Разрешить аналитику</label>
    <p id="cookie-services">Яндекс Метрика с Вебвизором и Google Tag Manager помогают понять, как посетители пользуются сайтом. <a href="/legal/cookies">Как используются данные</a></p>
    <button type="button" class="btn btn-primary btn-block" data-cookie-save>Сохранить</button>
  </div>
</dialog>

<div class="drawer" id="menu" hidden>
  <div class="drawer-scrim" data-menu-close></div>
  <div class="drawer-panel" role="dialog" aria-modal="true" aria-labelledby="menu-title">
    <div class="drawer-head">
      <a class="drawer-logo" href="/"><img src="<?= h($logo) ?>" width="220" height="68" alt="AVTO-M — на главную"></a>
      <h2 class="sr" id="menu-title">Меню</h2>
      <button class="drawer-close" type="button" aria-label="Закрыть меню" data-menu-close><?= icon('close') ?></button>
    </div>
    <div class="drawer-body">
      <nav class="drawer-nav drawer-tools" aria-label="Каталог и подбор">
<?php if(shop_checkout_open()): ?>        <a href="/account"<?= $navActive('/account') ?>><?= icon('bag') ?><span>Личный кабинет и заказы</span><?= icon('chevron-r') ?></a><?php endif ?>
        <a href="/catalog"<?= $path === '/catalog' ? ' aria-current="page"' : '' ?>><?= icon('catalog') ?><span>Весь каталог</span><?= icon('chevron-r') ?></a>
        <a href="/podbor"<?= $navActive('/podbor') ?>><?= icon('car') ?><span>Подбор по автомобилю</span><?= icon('chevron-r') ?></a>
        <a href="/podbor#vin"><?= icon('hash') ?><span>Подбор по VIN-номеру</span><?= icon('chevron-r') ?></a>
      </nav>
      <?php if ($cats): ?>
      <p class="drawer-h" id="drawer-catalog">Запчасти</p>
      <nav class="drawer-nav" aria-labelledby="drawer-catalog">
        <?php foreach ($cats as $c): $url = '/catalog/' . $c['slug']; ?>
          <a href="<?= h($url) ?>"<?= $navActive($url) ?>><span><?= h($c['name']) ?></span><small><?= (int)$c['cnt'] ?><span class="sr"> <?= plural($c['cnt'], 'товар', 'товара', 'товаров') ?></span></small><?= icon('chevron-r') ?></a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>
      <p class="drawer-h" id="drawer-sections">Покупателям</p>
      <nav class="drawer-nav" aria-labelledby="drawer-sections">
        <?php foreach ($sections as [$u, $t]): if ($u === '/catalog' || $u === '/podbor') continue; ?>
          <a href="<?= h($u) ?>"<?= $navActive($u) ?>><?= h($t) ?><?= icon('chevron-r') ?></a>
        <?php endforeach; ?>
        <a href="/novosti"<?= $navActive('/novosti') ?>>Новости<?= icon('chevron-r') ?></a>
        <a href="/podderzhka" data-lead="support" data-title="Обращение в поддержку">Обратиться в поддержку<?= icon('chevron-r') ?></a>
      </nav>
      <?php $tree = car_tree(); if ($tree): ?>
      <p class="drawer-h">Марки автомобилей</p>
      <div class="drawer-makes"><?php foreach ($tree as $mk): ?><a href="/avto/<?= h($mk['slug']) ?>"><?= h($mk['name']) ?></a><?php endforeach; ?></div>
      <?php endif; ?>

      <div class="theme-pick theme-pick-drawer" role="radiogroup" aria-label="Оформление сайта">
        <span class="theme-pick-l">Оформление</span>
        <div class="theme-seg">
          <button type="button" role="radio" aria-checked="false" data-theme-set="auto"><?= icon('auto') ?><span>Авто</span></button>
          <button type="button" role="radio" aria-checked="false" data-theme-set="light"><?= icon('sun') ?><span>Светлая</span></button>
          <button type="button" role="radio" aria-checked="false" data-theme-set="dark"><?= icon('moon') ?><span>Тёмная</span></button>
        </div>
      </div>

      <div class="drawer-contacts">
        <a class="btn btn-primary btn-lg btn-block" href="<?= h(phone_href($s['phone'])) ?>" data-goal="phone_click"><?= icon('phone') ?><?= h($s['phone']) ?></a>
        <p><?= icon('clock') ?><span><?= h($s['hours']) ?></span></p>
        <p><?= icon('pin') ?><span><?= h($s['address_short']) ?>, <?= h($s['region']) ?></span></p>
        <a class="drawer-mail" href="mailto:<?= h($s['email']) ?>"><?= icon('mail') ?><?= h($s['email']) ?></a>
      </div>
    </div>
  </div>
</div>

<?php partial('lead_modal'); ?>
<?php $pp = content('popup'); $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$force = !empty($_GET['xpop']);
if (($pp['on'] ?? '0') === '1' && trim($pp['title'] ?? '') !== '' && ($force || !preg_match('~^/(cart|legal|account|checkout|lead|karta-sajta)~', $path))): $pimg = !empty($pp['img_id']) ? photo_row($pp['img_id']) : null; ?>
<dialog class="modal xpop" aria-labelledby="xpop-title" data-xpop data-days="<?= (int)$pp['days'] ?>" data-delay="<?= (int)$pp['delay'] ?>" data-mobile="<?= (int)$pp['mobile'] ?>"<?= $force ? ' data-force' : '' ?>>
  <div class="xpop-box">
    <button class="icon-btn modal-close" type="button" data-xpop-close aria-label="Закрыть"><?= icon('close') ?></button>
    <?php if ($pimg): ?><div class="xpop-art" aria-hidden="true"><img src="<?= h(img_url($pimg, 400)) ?>" srcset="<?= h(img_url($pimg, 400)) ?> 400w, <?= h(img_url($pimg, 800)) ?> 800w" sizes="220px" alt="" loading="lazy"></div><?php endif; ?>
    <div class="xpop-copy">
      <?php if (!empty($pp['badge'])): ?><span class="xpop-badge"><?= h($pp['badge']) ?></span><?php endif; ?>
      <h2 id="xpop-title"><?= h($pp['title']) ?></h2>
      <?php if (!empty($pp['text'])): ?><p class="xpop-text"><?= h($pp['text']) ?></p><?php endif; ?>
      <?php if (!empty($pp['code'])): ?><div class="xpop-code"><span>Промокод</span><b data-xpop-code><?= h($pp['code']) ?></b><button class="btn btn-sm btn-soft" type="button" data-xpop-copy>Скопировать</button></div><?php endif; ?>
      <div class="xpop-btns">
        <?php if (($pp['action'] ?? 'lead') === 'url'): ?><a class="btn btn-primary btn-lg" href="<?= h($pp['url'] ?: '/catalog') ?>" data-goal="xpop_click"><?= h($pp['btn'] ?: 'Подробнее') ?><?= icon('arrow') ?></a>
        <?php else: ?><button class="btn btn-primary btn-lg" type="button" data-lead="question" data-title="<?= h($pp['btn'] ?: 'Перезвоните мне') ?>" data-goal="xpop_click"> <?= h($pp['btn'] ?: 'Перезвоните мне') ?><?= icon('arrow') ?></button><?php endif; ?>
        <?php if (!empty($pp['btn2'])): ?><a class="btn btn-soft btn-lg" href="<?= h($pp['url2'] ?: '/catalog') ?>"><?= h($pp['btn2']) ?></a><?php endif; ?>
      </div>
      <?php if (!empty($pp['note'])): ?><p class="xpop-note"><?= h($pp['note']) ?></p><?php endif; ?>
    </div>
  </div>
</dialog>
<?php endif; ?>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>
<script type="application/json" id="car-tree"><?= car_tree_json() ?></script>
</body>
</html>
