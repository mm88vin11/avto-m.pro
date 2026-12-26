<?php
if (!defined('AVTOM')) { http_response_code(404); exit; }

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function now() { return date('Y-m-d H:i:s'); }
function is_https() { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (($_SERVER['SERVER_PORT'] ?? '') == 443); }
function site_url($path = '') { if (str_starts_with($path, 'https://') && mp_photo_url_ok($path)) return $path; return rtrim(cfg('site_url'), '/') . $path; }
function asset($path) {
  $f = WEB_DIR . '/assets/' . $path;
  static $versions = [];
  $v = $versions[$path] ??= is_file($f) ? substr(hash_file('sha256', $f), 0, 12) : APP_VERSION;
  return '/assets/' . $path . '?v=' . $v; // подпапку добавит base_filter()
}
function json_out($data, $code = 200) {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}
function redirect($to, $code = 302) { header('Location: ' . base_url(shop_url($to)), true, $code); exit; }
/** Адрес от корня сайта с учётом подпапки: '/catalog' → '/avto-m/catalog' */
function base_url($u) {
  $u = (string)$u;
  if (BASE === '' || $u === '' || $u[0] !== '/' || (isset($u[1]) && $u[1] === '/')) return $u;
  if ($u === BASE || strpos($u, BASE . '/') === 0 || strpos($u, BASE . '?') === 0) return $u;
  return BASE . $u;
}
/**
 * Фильтр вывода для сайта в подпапке: адреса от корня в HTML (href, src, action, srcset, data-*, url() в стилях)
 * и в ответах JSON получают подпапку. Файлы (выгрузки, копии) не трогает.
 */
function base_filter($buf) {
  if (shop_id('avito') || shop_id('mp')) {
    $buf=preg_replace_callback('~((?:href|action|formaction|data-[a-z-]+)=")(/admin/(?:avito|products/mp))(?=[/?#"])~',static fn($m)=>$m[1].shop_url($m[2]),$buf);
  }
  if (BASE === '' || $buf === '') return $buf;
  $type = 'text/html';
  foreach (headers_list() as $hd) if (stripos($hd, 'content-type:') === 0) $type = strtolower(trim(substr($hd, 13)));
  $b = BASE;
  if (strpos($type, 'text/html') === 0) {
    $buf = preg_replace_callback('~(\s(?:href|src|action|formaction|poster|content|data-(?!base=)[a-z0-9-]+)=)(["\'])/(?!/)~i', fn($m) => $m[1] . $m[2] . $b . '/', $buf);
    $buf = preg_replace_callback('~(\s(?:srcset|imagesrcset)=)(["\'])([^"\']*)\2~i', fn($m) => $m[1] . $m[2] . preg_replace('~(^|,\s*)/(?!/)~', '$1' . $b . '/', $m[3]) . $m[2], $buf);
    $buf = preg_replace('~url\((["\']?)/(?!/)~', 'url($1' . $b . '/', $buf);
    // адреса внутри встроенных данных JSON (<script type="application/json">)
    $buf = preg_replace_callback('~(<script type="application/json"[^>]*>)(.*?)(</script>)~s', fn($m) => $m[1] . base_json($m[2]) . $m[3], $buf);
    // повтор подпапки, если адрес уже был с ней
    $buf = str_replace(['"' . $b . $b . '/', "'" . $b . $b . '/'], ['"' . $b . '/', "'" . $b . '/'], $buf);
    return $buf;
  }
  if (strpos($type, 'application/json') === 0) return base_json($buf);
  return $buf;
}
function base_json($s) {
  $b = BASE;
  $eb = str_replace('/', '\\/', $b); // та же подпапка в JSON с экранированными косыми: \/avto-m
  $nb = preg_quote(ltrim($b, '/'), '~');
  return preg_replace_callback('~((?::|\[|,)\s*")(\\\\?/)(?!\\\\?/)(?!' . $nb . '(?:\\\\?/|"))~', function ($m) use ($b, $eb) {
    return $m[1] . ($m[2] === '/' ? $b : $eb) . $m[2];
  }, $s);
}
/** Адрес посетителя. За прокси хостинга (nginx перед Apache) REMOTE_ADDR — локальный адрес прокси, один на всех:
    тогда берём адрес, который проставил прокси (X-Real-IP или последний в X-Forwarded-For — первые подделываются). */
function client_ip() {
  $ra = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  if ($ra !== '' && filter_var($ra, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $ra;
  $xr = trim((string)($_SERVER['HTTP_X_REAL_IP'] ?? ''));
  if ($xr !== '' && filter_var($xr, FILTER_VALIDATE_IP)) return $xr;
  $xf = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
  $last = end($xf);
  if ($last !== false && $last !== '' && filter_var($last, FILTER_VALIDATE_IP)) return $last;
  return $ra !== '' ? $ra : '0.0.0.0';
}
/** Оценка заявки на спам по содержимому: много ссылок, ссылка/почта вместо имени, явные спам-предложения,
    текст сплошь на чужой письменности. ≥ 3 — заявка сохраняется отменённой с пометкой и без письма. */
function spam_score(array $texts, $name = '') {
  $all = mb_strtolower(implode("\n", array_map('strval', $texts)) . "\n" . $name);
  $score = 0;
  $links = preg_match_all('~(https?://|www\.|\b[a-z0-9-]+\.(ru|com|net|org|info|xyz|top|site|online|shop|io|biz|pro|club)\b(/|\s|$))~iu', $all);
  if ($links >= 3) $score += 3; elseif ($links >= 2) $score += 1;
  if ($name !== '' && preg_match('~https?://|www\.|@|\.(ru|com|net|xyz|top)\b|\d{5,}~iu', $name)) $score += 2;
  $strong = ['casino', 'казино', 'viagra', 'виагр', 'porn', 'порно', 'xxx', 'escort', 'эскорт', 'вебкам', 'webcam', 'backlink', 'обратные ссылки', 'прогон по базам', 'базы данных email', 'email рассылк', 'рассылку по базе', 'рассылка по базе'];
  $weak = ['ставк', 'букмекер', 'bitcoin', 'биткоин', 'криптовал', 'crypto', 'forex', 'форекс', 'заработок в интернете', 'пассивный доход', 'loan', 'seo', 'продвижение сайт'];
  foreach ($strong as $w) if (mb_strpos($all, $w) !== false) $score += 2;
  foreach ($weak as $w) if (mb_strpos($all, $w) !== false) $score += 1;
  $letters = preg_match_all('/\p{L}/u', $all); $known = preg_match_all('/[a-zа-яё]/u', $all);
  if ($letters >= 12 && $known / max(1, $letters) < 0.5) $score += 3;
  if (preg_match('/(.)\1{9,}/u', $all)) $score += 1;
  return $score;
}
function ip_hash() { return substr(hash('sha256', client_ip() . '|' . secret_salt()), 0, 16); }
function secret_salt(bool $create=true): string {
  $file = cfg('data_dir') . '/salt.txt';
  $audit = defined('AVTOM_AUDIT_DB') && PHP_SAPI==='cli';
  if (!is_file($file) && $create && !$audit) {
    // Create one fully written key even if the first requests arrive concurrently.
    $lock = @fopen($file.'.lock','c');
    if (!$lock) throw new RuntimeException('Хранилище сайта недоступно.');
    try {
      if (!flock($lock,LOCK_EX)) throw new RuntimeException('Хранилище сайта занято.');
      clearstatcache(true,$file);
      if (!is_file($file)) {
        $tmp = tempnam(dirname($file),'salt-');
        if (!$tmp || @file_put_contents($tmp,bin2hex(random_bytes(24)))!==48 || !@rename($tmp,$file)) {
          if ($tmp) @unlink($tmp);
          throw new RuntimeException('Не удалось создать файл соли в хранилище.');
        }
      }
    } finally { fclose($lock); }
  }
  $salt = @file_get_contents($file);
  if ($salt===false || $salt==='') throw new RuntimeException('Восстановите файл соли в хранилище сайта.');
  return $salt;
}

/** Транслит для адресов страниц */
function slugify($s) {
  $map = ['а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'h','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya'];
  $s = mb_strtolower(trim((string)$s));
  $s = strtr($s, $map);
  $s = preg_replace('~[^a-z0-9]+~', '-', $s);
  return trim(preg_replace('~-+~', '-', $s), '-') ?: 'item';
}
/** Поле формы, которое браузер прислал закодированным (поле_e, base64): ключи API не похожи для фильтра хостинга на атаку */
function post_plain(string $k): string {
  if (isset($_POST[$k . '_e'])) { $v = base64_decode(strtr((string)$_POST[$k . '_e'], '-_', '+/'), true); return $v === false ? '' : $v; }
  return is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
}
/** Список по алфавиту для выпадающих списков админки: без учёта регистра, ё = е, ключи сохраняются */
function names_alpha(array $rows, string $key = 'name'): array {
  $norm = fn($v) => str_replace('ё', 'е', mb_strtolower(trim((string)$v)));
  uasort($rows, fn($x, $y) => strcmp($norm(is_array($x) ? ($x[$key] ?? '') : $x), $norm(is_array($y) ? ($y[$key] ?? '') : $y)));
  return $rows;
}
/** Артикул/OEM для поиска: без пробелов, дефисов и точек */
function norm_code($s) { return preg_replace('~[^a-z0-9а-я]~u', '', mb_strtolower((string)$s)); }

function plural($n, $one, $few, $many) {
  $n = abs((int)$n) % 100; $n1 = $n % 10;
  if ($n > 10 && $n < 20) return $many;
  if ($n1 > 1 && $n1 < 5) return $few;
  if ($n1 == 1) return $one;
  return $many;
}
/** Число из поля формы: «1 000», «1 000» (неразрывный пробел), «0,6» → «1000», «0.6» */
function num_clean($v) { return str_replace(',', '.', preg_replace('~[\s\x{00A0}\x{202F}\x{2009}]+~u', '', (string)$v)); }
function fmt_num($n) { return rtrim(rtrim(number_format((float)$n, 1, ',', ' '), '0'), ','); }
function fmt_price($n) { return number_format(ceil((float)$n), 0, ',', ' ') . ' ₽'; }
function phone_href($p) { $d = preg_replace('~\D~', '', (string)$p); if (strlen($d) == 11 && $d[0] == '8') $d = '7' . substr($d, 1); return 'tel:+' . $d; }
function ru_date($dt, $time = true) {
  if (!$dt) return '';
  $t = strtotime($dt);
  $m = ['', 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
  $s = date('j', $t) . ' ' . $m[(int)date('n', $t)];
  if (date('Y', $t) != date('Y')) $s .= ' ' . date('Y', $t);
  return $time ? $s . ', ' . date('H:i', $t) : $s;
}

/**
 * Простая разметка текстов из админки:
 * пустая строка — абзац; «- » — список; «## » — подзаголовок; **жирный**; [текст](ссылка).
 */
function md($text) {
  $text = str_replace("\r", '', (string)$text);
  $blocks = preg_split("~\n{2,}~", trim($text));
  $out = '';
  foreach ($blocks as $b) {
    $b = trim($b);
    if ($b === '') continue;
    $lines = explode("\n", $b);
    if (preg_match('~^#{2,3}\s+~', $b)) {
      $lvl = strpos($b, '###') === 0 ? 3 : 2;
      $ht = preg_replace('~^#{2,3}\s+~', '', $lines[0]);
      $out .= "<h$lvl id=\"" . h(slugify($ht)) . "\">" . md_inline($ht) . "</h$lvl>";
      if (count($lines) > 1) $out .= md(implode("\n", array_slice($lines, 1)));
      continue;
    }
    if (preg_match('~^(-|\d+\.)\s+~', $lines[0])) {
      $ol = (bool)preg_match('~^\d+\.~', $lines[0]);
      $out .= $ol ? '<ol>' : '<ul>';
      foreach ($lines as $l) {
        if (preg_match('~^(-|\d+\.)\s+(.*)$~', $l, $m)) $out .= '<li>' . md_inline($m[2]) . '</li>';
        else $out = preg_replace('~</li>$~', ' ' . md_inline($l) . '</li>', $out);
      }
      $out .= $ol ? '</ol>' : '</ul>';
      continue;
    }
    $out .= '<p>' . implode('<br>', array_map('md_inline', $lines)) . '</p>';
  }
  return $out;
}
function md_inline($s) {
  $s = h($s);
  $s = preg_replace('~\*\*(.+?)\*\*~u', '<strong>$1</strong>', $s);
  $s = preg_replace_callback('~\[([^\]]+)\]\(([^)\s]+)\)~u', function ($m) {
    $url = html_entity_decode($m[2], ENT_QUOTES);
    if (!preg_match('~^(https?://|/|mailto:|tel:|#)~i', $url)) return $m[1];
    $ext = preg_match('~^https?://~i', $url) && strpos($url, site_url()) !== 0;
    return '<a href="' . h($url) . '"' . ($ext ? ' target="_blank" rel="noopener"' : '') . '>' . $m[1] . '</a>';
  }, $s);
  return $s;
}
function md_plain($text, $len = 160) {
  $t = preg_replace(['~\*\*~', '~\[([^\]]+)\]\([^)]+\)~', '~^#+\s*~m', '~^-\s+~m', '~\s+~u'], ['', '$1', '', '', ' '], (string)$text);
  $t = trim($t);
  if (mb_strlen($t) > $len) $t = rtrim(mb_substr($t, 0, $len - 1), " ,.;:—-") . '…';
  return $t;
}

/** Проверка адреса маркетплейса: только https и только домены WB/Ozon */
/** Ссылка на сертификат: только реестр Росаккредитации (pub.fsa.gov.ru) или другой адрес по https */
/** Номер сертификата без случайных пробелов вокруг точек, дефисов и косой черты */
function cert_clean($s) { $s = trim(preg_replace('~\s+~u', ' ', (string)$s)); return preg_replace('~\s*([./-])\s*~u', '$1', $s); }
function cert_registry_url(string $url): string {
  $parts = parse_url(trim($url));
  if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' ||
    strtolower($parts['host'] ?? '') !== 'pub.fsa.gov.ru' || isset($parts['user']) || isset($parts['port'])) return '';
  $path = $parts['path'] ?? '';
  if (!preg_match('~^/(rss/certificate|rds/declaration)/view/([1-9][0-9]*)(?:/[a-z0-9_-]+)*/?$~iD',$path,$match)) return '';
  return 'https://pub.fsa.gov.ru/'.strtolower($match[1]).'/view/'.$match[2].'/baseInfo';
}
function cert_registry_document(string $url): bool { return cert_registry_url($url) !== ''; }

function product_certificate_url(array $product): string {
  $direct = cert_registry_url($product['cert_url'] ?? '');
  $number = cert_number_key($product['cert_no'] ?? '');
  if ($direct!=='' || $number==='') return $direct;
  static $known;
  if ($known===null) {
    $known=[];
    foreach (q_all("SELECT DISTINCT cert_no,cert_url FROM products WHERE trim(coalesce(cert_url,''))<>''") as $row) {
      $key=cert_number_key($row['cert_no']);
      $url=cert_registry_url($row['cert_url']);
      if ($key!=='' && $url!=='') $known[$key][$url]=true;
    }
  }
  return count($known[$number] ?? [])===1 ? array_key_first($known[$number]) : '';
}
function cert_number_key($value): string {
  return norm_code(strtr(mb_strtoupper(cert_clean($value)),['С'=>'C','А'=>'A','В'=>'B','Н'=>'H','Е'=>'E','К'=>'K','М'=>'M','О'=>'O','Р'=>'P','Т'=>'T','Х'=>'X']));
}
function product_oem_field(array $product): string {
  if (!empty($product['oem'])) return $product['oem'];
  $values=[];
  foreach (attributes_all() as $at) {
    if (preg_match('~(?:[oо][eеэ][mм]|оригинальн.*номер|номер.*оригинал)~iu',$at['name']) && !empty($product['attrs'][$at['code']])) {
      $values=array_merge($values,list_split($product['attrs'][$at['code']]));
    }
  }
  if (!$values && preg_match_all('~(?:^|[\r\n;])\s*(?:[oо][eеэ][mм](?:[ -]?номер)?|оригинальн\p{L}* номер)\s*[:=]\s*([a-zа-я0-9, /.-]{3,100})~imu',$product['description'] ?? '',$m)) {
    foreach ($m[1] as $entry) $values=array_merge($values,list_split($entry));
  }
  return implode(', ',array_unique($values));
}
function cert_url_ok($url) {
  if ($url === '') return true;
  $p = parse_url($url);
  return $p && ($p['scheme'] ?? '') === 'https' && !empty($p['host']);
}
function mp_url_ok($url, $mp) {
  if ($url === '') return true;
  $p = parse_url($url);
  if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return false;
  $host = strtolower($p['host']);
  $allowed = ['wb' => ['wildberries.ru', 'wb.ru'], 'ozon' => ['ozon.ru'], 'avito' => ['avito.ru']][$mp] ?? [];
  foreach ($allowed as $d) if ($host === $d || substr($host, -strlen('.' . $d)) === '.' . $d) return true;
  return false;
}
/** Убираем служебные метки поиска маркетплейса. Метки utm_* оставляем: ими WB и Ozon считают внешний трафик продавца */
function mp_clean($url) {
  $url = trim((string)$url);
  if ($url === '') return '';
  $p = parse_url($url);
  if (!$p) return $url;
  $q = [];
  if (!empty($p['query'])) parse_str($p['query'], $q);
  foreach (['at', 'sh', 'from', 'asb', 'asb2', 'keywords', 'targetUrl'] as $k) unset($q[$k]);
  $s = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . ($p['path'] ?? '');
  if ($q) $s .= '?' . http_build_query($q);
  return $s;
}

/** Метки перехода с сайта (Настройки → «Метки переходов»), если в ссылке своих меток нет */
function mp_tagged($url) {
  $tags = trim((string)site('mp_tags'), " ?&");
  if ($tags === '' || preg_match('~[?&]utm_source=~', $url)) return $url;
  parse_str($tags, $t); $t = array_filter($t, fn($v, $k) => preg_match('~^utm_(source|medium|campaign|content|term)$~', $k) && is_string($v) && $v !== '', ARRAY_FILTER_USE_BOTH);
  return $t ? $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($t) : $url;
}

function log_err($msg) { error_log('[avtom] ' . $msg); }


function contact_map_coordinates(array $site): ?array {
  $lat=trim((string)($site['map_latitude'] ?? ''));
  $lon=trim((string)($site['map_longitude'] ?? ''));
  if ($lat!=='' || $lon!=='') {
    if (is_numeric($lat) && is_numeric($lon) && abs((float)$lat)<=90 && abs((float)$lon)<=180) return [(float)$lat,(float)$lon];
    return null;
  }
  $address=search_norm((string)($site['address'] ?? ''));
  $mapAddress=search_norm((string)($site['map_query'] ?? ''));
  $building='~балашиха.*граничная(?: улица)?(?: д| дом)? 36(?: помещение 4)?$~uD';
  return preg_match($building,$address) && ($mapAddress==='' || preg_match($building,$mapAddress)) ? [55.7440001,37.9827828] : null;
}
