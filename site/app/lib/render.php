<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

$GLOBALS['META'] = [];

// Встроенный скрипт в <head>. Страница всегда открывается с начала, в том числе при перезагрузке:
// браузер сам прокрутку не восстанавливает. Для «Назад» место запоминаем сами и возвращаем до первой отрисовки.
// Ленивые картинки помечаются загруженными (CSS проявляет их плавно) — слушатель стоит до первой картинки.
const JS_THEME_BOOT = "(function(){var d=document.documentElement,m=null;try{m=document.cookie.match(/(?:^|; )avtom_theme=(light|dark|auto)/)}catch(e){}var c=m?m[1]:'auto',t=c;if(c==='auto'){var q=window.matchMedia&&matchMedia('(prefers-color-scheme: dark)').matches,h=new Date().getHours();t=q||h>=21||h<7?'dark':'light'}d.setAttribute('data-theme',t);d.setAttribute('data-theme-choice',c)})();";
const JS_BOOT = JS_THEME_BOOT . "document.documentElement.classList.add('js');var L=function(e){var t=e.target;if(t.tagName==='IMG')t.classList.add('is-loaded')};document.addEventListener('load',L,true);document.addEventListener('error',L,true);try{history.scrollRestoration='manual';var n=performance.getEntriesByType('navigation')[0],k='y:'+location.pathname+location.search;if(n&&n.type==='back_forward'){var y=+sessionStorage.getItem(k);if(y)addEventListener('DOMContentLoaded',function(){scrollTo(0,y)})}addEventListener('pagehide',function(){try{sessionStorage.setItem(k,Math.round(scrollY))}catch(e){}})}catch(e){}";
function js_boot_hash() { return "'sha256-" . base64_encode(hash('sha256', JS_BOOT, true)) . "'"; }

function site_headers() {
  header('Content-Type: text/html; charset=utf-8');
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: strict-origin-when-cross-origin');
  header('X-Frame-Options: SAMEORIGIN');
  header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
  header("Content-Security-Policy: default-src 'self'; script-src 'self' " . js_boot_hash() . " https://mc.yandex.ru https://yastatic.net https://www.googletagmanager.com; style-src 'self' 'unsafe-inline'; img-src 'self' " . mp_photo_csp() . " data: https://mc.yandex.ru https://mc.yandex.com https://*.google-analytics.com https://*.googletagmanager.com; font-src 'self'; connect-src 'self' https://mc.yandex.ru https://mc.yandex.com https://*.google-analytics.com https://*.analytics.google.com https://*.googletagmanager.com https://*.webvisor.org https://*.webvisor.com; frame-src 'self' https://yandex.ru https://mc.yandex.ru https://mc.yandex.com; frame-ancestors 'self'; form-action 'self'; base-uri 'self'; object-src 'none'");
  if (is_https()) header('Strict-Transport-Security: max-age=31536000');
  if (preview_mode() || subfolder_noindex()) header('X-Robots-Tag: noindex, nofollow');
}
/**
 * Копия сайта в подпапке чужого домена (например, домен-студии.ру/avto-m) не индексируется,
 * чтобы поисковики не считали её дублем avto-m.pro. Включить индексацию: 'index_in_subfolder' => true в config.php.
 */
function subfolder_noindex() { return BASE !== '' && !cfg('index_in_subfolder'); }

function meta($k, $v = null) { if ($v === null) return $GLOBALS['META'][$k] ?? null; $GLOBALS['META'][$k] = $v; }
function jsonld($data) { $GLOBALS['META']['jsonld'][] = $data; }

/** Рендер страницы: вид из app/views/{name}.php внутри общего шаблона */
function page($name, $vars = []) {
  extract($vars);
  ob_start();
  require APP_DIR . '/views/' . $name . '.php';
  $content = ob_get_clean();
  if ($name==='catalog' && ($_SERVER['HTTP_X_CATALOG_CARDS'] ?? '')==='1') {
    header('Vary: X-Catalog-Cards', false);
    echo $content;
    return;
  }
  if ($name==='catalog') header('Vary: X-Catalog-Cards', false);
  require APP_DIR . '/views/layout.php';
}
function partial($name, $vars = []) { extract($vars); require APP_DIR . '/views/_' . $name . '.php'; }

function not_found() {
  if (!headers_sent()) { site_headers(); http_response_code(404); }
  meta('robots', 'noindex, follow');
  page('404');
  exit;
}

/** Картинка пустого состояния (корзина, сравнение, поиск, 404) — меняется в админке: «Картинки сайта» */
function empty_art($name, $icon) {
  $u = site_img('empty-' . $name);
  if ($u) return '<img class="empty-art" src="' . h($u) . '" alt="" width="240" height="240" loading="lazy" decoding="async">';
  return '<div class="empty-ic" aria-hidden="true">' . icon($icon) . '</div>';
}
/** 3D-значок по имени значка из админки (картинки меняются в «Картинках сайта»); если картинки нет — контурный значок */
function icon3d($name, $size = 48) {
  static $map = ['shield' => 'shield', 'truck' => 'truck', 'kit' => 'box', 'chat' => 'chat', 'price' => 'tag', 'car' => 'car', 'filter' => 'sliders', 'wrench' => 'gear', 'pin' => 'location', 'check' => 'warranty', 'building' => 'location', 'clipboard' => 'order-confirmed', 'bag' => 'payment', 'route' => 'location', 'sparkle' => 'favorites', 'check-circle' => 'warranty', 'gauge' => 'sliders', 'clock' => 'order-confirmed'];
  $u = site_img('ui-' . ($map[$name] ?? $name));
  if ($u) return '<img class="i3d" src="' . h($u) . '" alt="" width="' . (int)$size . '" height="' . (int)$size . '" loading="lazy" decoding="async">';
  return icon(in_array($name, ['support', 'payment'], true) ? 'chat' : $name);
}
function icon($name, $cls = '') { return '<svg class="i ' . h($cls) . '" aria-hidden="true" focusable="false"><use href="#i-' . h($name) . '"/></svg>'; }

function breadcrumbs(array $items) {
  // $items: [[название, адрес|null], ...]; первый — «Главная»
  $all = array_merge([['Главная', '/']], $items);
  $ld = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => []];
  $html = '<nav class="crumbs" aria-label="Навигационная цепочка"><ol>';
  foreach ($all as $i => [$t, $u]) {
    $last = $i === count($all) - 1;
    $html .= '<li>' . ($u && !$last ? '<a href="' . h($u) . '">' . h($t) . '</a>' : '<span' . ($last ? ' aria-current="page"' : '') . '>' . h($t) . '</span>') . '</li>';
    $ld['itemListElement'][] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $t] + ($u ? ['item' => site_url($u)] : []);
  }
  jsonld($ld);
  return $html . '</ol></nav>';
}

/** Фото товара с адаптивными размерами */
function picture($ph, $alt, $sizes = '(max-width: 640px) 50vw, 300px', $eager = false, $cls = '') {
  if (!$ph) return '<div class="ph-empty ' . h($cls) . '" role="img" aria-label="' . h($alt) . ' — фото скоро появится">' . icon('photo') . '<span>Фото скоро появится</span></div>';
  $w = 800; $hgt = $ph['h'] && $ph['w'] ? (int)round($ph['h'] * 800 / $ph['w']) : 1067;
  return '<img class="' . h($cls) . '" src="' . h(img_url($ph, 800)) . '" srcset="' . h(img_srcset($ph)) . '" sizes="' . h($sizes) . '" width="' . $w . '" height="' . $hgt . '" alt="' . h($alt) . '"'
    . ($eager ? ' fetchpriority="high"' : ' loading="lazy" decoding="async"') . '>';
}

/** Кнопки маркетплейсов */
function mp_buttons($p, $size = '', $short = false) {
  return implode('', array_map(fn($m) => mp_button($m, $size, $short), product_mp_list($p)));
}

/** Короткое имя только для превью. Не обрезаем годы, артикулы и резьбу вроде М14 × 1,5. */
function product_preview_name(string $name): string {
  $pattern = '~(?:\s++|\s*[,;·]\s*|\s*\()\(?\s*
      (?:(?:вес|масса|длина|высота|ширина|диаметр|размеры?|габариты)
        (?:\s+(?:упаковки|с\s+упаковкой|без\s+упаковки|детали|изделия))?\s*[:=]?\s*)?
      \d+(?:[.,]\d+)?(?:\s*[xх×*]\s*\d+(?:[.,]\d+)?){0,2}\s*
      (?:мм|см|кг|mm|cm|kg)\.?\s*\)?\s*$~iuxD';
  while (preg_match($pattern, $name, $match, PREG_OFFSET_CAPTURE)) {
    $short = rtrim(substr($name, 0, $match[0][1]));
    if ($short === '' || substr_count($short, '(') !== substr_count($short, ')')
        || preg_match('~(?:\d\s*[хx]|[×*])$~iuD', $short)) break;
    $name = $short;
  }
  return $name;
}

function legal_tokens($text) {
  $s = site();
  $map = [
    '{org_name}' => $s['org_name'], '{inn}' => $s['inn'], '{ogrnip}' => $s['ogrnip'], '{address}' => $s['legal_address'] ?: $s['address'],
    '{email}' => $s['email'], '{privacy_email}' => $s['privacy_email'] ?: $s['email'], '{phone}' => $s['phone'],
    '{site}' => preg_replace('~^https?://~', '', site_url()), '{date}' => date('d.m.Y', strtotime($s['consent_version'] ?: 'today')),
  ];
  return strtr($text, $map);
}

/** Данные для подбора (встраиваются в страницу, без лишних запросов) */
function car_tree_json() {
  $out = [];
  foreach (car_tree() as $mk) {
    $models = [];
    foreach ($mk['models'] as $m) $models[] = ['s' => $m['slug'], 'n' => $m['name'], 'yf' => $m['yf'], 'yt' => $m['yt'], 'b' => $m['bodies'], 'e' => $m['engines']];
    $out[] = ['s' => $mk['slug'], 'n' => $mk['name'], 'm' => $models];
  }
  return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
}

function org_jsonld() {
  $s = site();
  return [
    '@context' => 'https://schema.org', '@type' => 'AutoPartsStore', '@id' => site_url('/#org'), 'name' => $s['name'],
    'slogan' => $s['tagline'], 'url' => site_url('/'), 'logo' => site_url(site_icon(512)), 'image' => site_url(site_img('og')),
    'telephone' => preg_replace('~[^\d+]~', '', $s['phone']), 'email' => $s['email'],
    'address' => ['@type' => 'PostalAddress', 'addressCountry' => 'RU', 'addressRegion' => $s['region'], 'addressLocality' => $s['city'], 'streetAddress' => $s['street']],
    'openingHoursSpecification' => [['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], 'opens' => $s['hours_open'], 'closes' => $s['hours_close']]],
    'taxID' => $s['inn'],
  ];
}

/** Нормализованная строка запроса без служебных параметров — для canonical и ссылок */
function qs_without(array $drop, array $extra = []) {
  $q = $_GET;
  foreach ($drop as $k) unset($q[$k]);
  $q = array_merge($q, $extra);
  $q = array_filter($q, fn($v) => $v !== '' && $v !== null && $v !== []);
  return $q ? '?' . http_build_query($q) : '';
}
