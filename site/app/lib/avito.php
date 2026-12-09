<?php
/**
 * AVTO-M · интеграция с Авито (договор от 08.12.2026, ТЗ «Интеграция AVTO-M с Авито»).
 *
 * Как устроено.
 *  - Карточки из панели управления собираются в файл автозагрузки (XML, формат Авито) по адресу /avito/feed.xml?k=…
 *    Авито забирает файл сам по расписанию профиля автозагрузки и по кнопке «Загрузить сейчас» (метод upload, не чаще раза в час).
 *  - Статусы и ошибки объявлений берутся методами загрузок v4 (/autoload/v4/uploads/…). Методы отчётов v2/v3 не используются.
 *  - Цена на Авито = цена покупателя на Wildberries − скидка для Авито (товар → категория → общая), можно задать свою цену.
 *  - Постоянный идентификатор объявления (Id в файле) = «avtom-<id товара>»: при правках дублей не появляется.
 *  - Снятая с публикации, исключённая или удалённая карточка пропадает из файла — Авито снимает объявление при следующей загрузке.
 *  - Фото передаются ссылками с сайта: /avito/photo/<id фото>.jpg (Авито принимает только JPEG и PNG, фото товаров — WebP).
 *  - Ключи client_id и client_secret хранятся в базе, секрет — зашифрованным (AES-256-GCM, ключ — файл соли в папке данных).
 * Данные покупателей, сообщения и заказы Авито модуль не обрабатывает.
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

const AVITO_API = 'https://api.avito.ru';
const AVITO_TEST_LIMIT = 10;            // пробная партия по договору — до 10 карточек
const AVITO_TITLE_MAX = 50;             // название объявления — до 50 символов
const AVITO_DESC_MAX = 7500;            // описание — до 7500 символов
const AVITO_PHOTOS_MAX = 10;            // не более 10 фото
const AVITO_CARS_MAX = 20;              // не более 20 совместимых авто
const AVITO_FEED_TTL = 900;             // файл пересобирается не чаще раза в 15 минут
const AVITO_FEED_NAME = 'AVTO-M · сайт avto-m.pro';

/* ================= настройки ================= */

function avito_defaults(): array {
  return [
    'client_id' => '', 'secret' => '', 'enabled' => false, 'mode' => 'test', 'interval' => 3,
    'address' => '', 'phone' => '', 'manager' => '', 'contact_method' => 'По телефону и в сообщениях',
    'condition' => 'Новое', 'ad_type' => 'Товар приобретен на продажу', 'availability' => 'auto',
    'delivery' => [], 'country' => '', 'discount' => 0, 'rounding' => 1, 'no_wb' => 'skip',
    'compat_all' => false, 'site_link' => true, 'report_email' => '', 'feed_key' => '', 'brand_map' => [],
    // название и описание
    'title_mode' => 'name', 'desc_intro' => '', 'desc_footer' => '',
    'desc_sku' => true, 'desc_brand' => true, 'desc_oem' => true, 'desc_cars' => true,
    // поля карточки → поля Авито
    'oem_source' => 'auto', 'country_attr' => '', 'nds' => 'attr', 'cars' => true,
    'dims' => true, 'dim_weight' => 'package-weight', 'dim_length' => 'package-length', 'dim_width' => 'package-width', 'dim_height' => 'package-height',
    // отбор и размещение
    'only_in_stock' => false, 'min_price' => 0, 'listing_fee' => '',
  ];
}

function avito_settings(): array {
  if (isset($GLOBALS['avito_memo']['s'])) return $GLOBALS['avito_memo']['s'];
  $s = array_replace(avito_defaults(), (array)(setting_raw('avito') ?: []));
  if ($s['feed_key'] === '') { $s['feed_key'] = bin2hex(random_bytes(12)); setting_save('avito', $s); }
  if ($s['address'] === '') $s['address'] = (string)site('address');
  if ($s['phone'] === '') $s['phone'] = (string)site('phone');
  if ($s['report_email'] === '') $s['report_email'] = (string)site('email');
  return $GLOBALS['avito_memo']['s'] = $s;
}
function avito_settings_save(array $patch): void {
  $raw = array_replace(avito_defaults(), (array)(setting_raw('avito') ?: []), $patch);
  setting_save('avito', $raw);
  avito_touch();
}
/** Способы доставки Авито для запчастей (поле Delivery) */
function avito_delivery_options(): array {
  return ['ПВЗ', 'Курьер', 'Постамат', 'Свой курьер', 'Свой партнер СДЭК', 'Свой партнер Деловые Линии', 'Свой партнер DPD', 'Свой партнер ПЭК', 'Свой партнер Почта России', 'Свой партнер Boxberry', 'Свой партнер СДЭК курьер', 'Самовывоз с онлайн-оплатой'];
}
function delete_avito_token(): void { setting_save('avito_token', null); }
/** Что-то поменялось (настройки, скидки, отметки) — файл соберётся заново при следующем обращении */
function avito_touch(): void { setting_save('avito_feed_dirty', time()); unset($GLOBALS['avito_memo']); }
function avito_key() { return hash('sha256', 'avtom-avito|' . secret_salt(), true); }
function avito_secret_enc(string $plain): string {
  if ($plain === '') return '';
  if (!function_exists('openssl_encrypt')) throw new RuntimeException('На хостинге нет OpenSSL — ключ нельзя сохранить в защищённом виде.');
  $iv = random_bytes(12); $tag = '';
  $c = openssl_encrypt($plain, 'aes-256-gcm', avito_key(), OPENSSL_RAW_DATA, $iv, $tag);
  if ($c === false) throw new RuntimeException('Не получилось зашифровать ключ.');
  return 'g1:' . base64_encode($iv . $tag . $c);
}
function avito_secret_dec(string $v): string {
  if (strpos($v, 'g1:') !== 0 || !function_exists('openssl_decrypt')) return '';
  $r = base64_decode(substr($v, 3));
  $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', avito_key(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16));
  return $p === false ? '' : $p;
}
/** Ключи из config.php (avito_client_id / avito_client_secret) важнее админки */
function avito_credentials(): array {
  $s = avito_settings();
  return [(string)(cfg('avito_client_id') ?: $s['client_id']), (string)(cfg('avito_client_secret') ?: avito_secret_dec((string)$s['secret']))];
}
function avito_configured(): bool { [$id, $sec] = avito_credentials(); return $id !== '' && $sec !== ''; }
function avito_feed_url(): string { return site_url('/avito/feed.xml?k=' . avito_settings()['feed_key']); }

/** Журнал раздела «Авито»: ошибки связи, загрузки, изменения настроек */
function avito_log(string $text, string $level = 'info'): void {
  try { q('INSERT INTO avito_log (at, level, text) VALUES (?, ?, ?)', [now(), $level, mb_substr($text, 0, 1000)]); } catch (Throwable $e) { log_err('avito log: ' . $e->getMessage()); }
  if ($level === 'error') log_err('Авито: ' . $text);
}

/* ================= справочники Авито (app/lib/avito-ref, обновляются из API) ================= */

function avito_ref(string $name): array {
  static $cache = [];
  if (isset($cache[$name])) return $cache[$name];
  $fresh = cfg('data_dir') . '/avito-ref/' . $name . '.json';
  $file = is_file($fresh) ? $fresh : __DIR__ . '/avito-ref/' . $name . '.json';
  $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
  return $cache[$name] = is_array($data) ? $data : [];
}
function avito_leaves(): array {
  $out = [];
  foreach (avito_ref('leaves')['leaves'] ?? [] as $l) $out[$l['slug']] = $l;
  return $out;
}
function avito_norm(string $s): string { return preg_replace('~[^a-z0-9а-яё]~u', '', mb_strtolower($s)); }

/** Название бренда на сайте → значение из справочника производителей Авито (или '' — нет в справочнике) */
function avito_brand(string $name): string {
  static $idx = null;
  if ($name === '') return '';
  $map = avito_settings()['brand_map'];
  if (isset($map[$name]) && $map[$name] !== '') return (string)$map[$name];
  if ($idx === null) { $idx = []; foreach (avito_ref('brands')['values'] ?? [] as $v) $idx[avito_norm($v)] ??= $v; }
  return $idx[avito_norm($name)] ?? '';
}
/** Похожие значения справочника брендов Авито (подсказка при ручном сопоставлении) */
function avito_brand_suggest(string $name, int $limit = 8): array {
  $n = avito_norm($name);
  if ($n === '') return [];
  $first = mb_substr($n, 0, 3); $out = [];
  foreach (avito_ref('brands')['values'] ?? [] as $v) {
    $k = avito_norm($v);
    if ($k !== '' && (str_contains($k, $n) || str_contains($n, $k) && mb_strlen($k) > 3 || str_starts_with($k, $first))) $out[] = $v;
    if (count($out) >= $limit) break;
  }
  return $out;
}
function avito_country(string $name): string {
  static $idx = null;
  if ($idx === null) { $idx = []; foreach (avito_ref('countries')['values'] ?? [] as $v) $idx[avito_norm($v)] = $v; }
  $alias = ['кнр' => 'китай', 'рф' => 'россия', 'корея' => 'южнаякорея', 'республикакорея' => 'южнаякорея', 'сша' => 'соединённыештатыамерики'];
  $k = avito_norm($name); $k = $alias[$k] ?? $k;
  return $idx[$k] ?? '';
}

/* ================= категории ================= */

/** Подсказка раздела Авито по названию категории сайта (владелец проверяет и меняет в «Авито → Категории») */
function avito_cat_guess(string $name): array {
  $n = mb_strtolower($name);
  $rules = [
    ['~щетк|щётк|стеклоочист~u', null, []],
    ['~фильтр.*(акпп|кпп)|(акпп|кпп).*фильтр~u', 'transmissiia_i_privod', ['TransmissionSparePartType' => 'Система смазки и охлаждения КПП']],
    ['~упор.*капот~u', 'kuzov', ['BodySparePartType' => 'Капот']],
    ['~упор|багажн~u', 'kuzov', ['BodySparePartType' => 'Крышка, дверь багажника']],
    ['~ручк.*двер|замк|зеркал~u', 'kuzov', ['BodySparePartType' => 'Двери']],
    ['~крепеж|крепёж|клипс|пистон~u', 'kuzov', ['BodySparePartType' => 'Крепления']],
    ['~тормоз|колодк|суппорт|ручного~u', 'tormoznaia_sistema_5539', []],
    ['~рулев|наконечник~u', 'rulevoe_upravlenie', []],
    ['~шрус|привод|полуос|сцеплен|кпп|акпп~u', 'transmissiia_i_privod', ['TransmissionSparePartType' => 'Приводные валы, полуоси и ШРУСы']],
    ['~бачк|радиатор|помп|насосы водян|термостат|охлажд~u', 'sistema_oxlazdeniia', []],
    ['~глушител|гофр|выхлоп|топлив~u', 'toplivnaia_i_vyxlopnaia_sistemy', []],
    ['~свеч|катушк|зажиган~u', 'dvigatel', ['EngineSparePartType' => 'Катушка зажигания, свечи, электрика']],
    ['~грм|ремн~u', 'dvigatel', ['EngineSparePartType' => 'Ремни, цепи, элементы ГРМ']],
    ['~прокладк|сальник~u', 'dvigatel', ['EngineSparePartType' => 'Прокладки и ремкомплекты']],
    ['~опоры двигат~u', 'dvigatel', ['EngineSparePartType' => 'Крепление двигателя']],
    ['~коллектор~u', 'dvigatel', ['EngineSparePartType' => 'Коллекторы']],
    ['~фильтр|винт|сливн|масл~u', 'dvigatel', ['EngineSparePartType' => 'Масляный насос, система смазки']],
    ['~клапан~u', 'dvigatel', ['EngineSparePartType' => 'Блок цилиндров, головка, картер']],
    ['~датчик|омывател|электр~u', 'elektrooborudovanie', []],
    ['~стойк|шаров|втулк|пружин|амортиз|сайлент|рычаг|ступиц|подшипник|пыльник|опоры амортиз|подвеск|гайк~u', 'podveska', []],
  ];
  foreach ($rules as [$re, $leaf, $choose]) if (preg_match($re, $n)) return ['leaf' => $leaf, 'choose' => $choose, 'guess' => true];
  return ['leaf' => null, 'choose' => [], 'guess' => true];
}
/** Почему категорию нельзя выгрузить автоматически (пусто — можно). Щётки на Авито — отдельный раздел «Аксессуары»
 *  с обязательными полями (место установки, тип крепления из списка Авито, длина каждой щётки); в карточках этого нет */
function avito_cat_note(string $name): string {
  if (preg_match('~щетк|щётк|стеклоочист~u', mb_strtolower($name)))
    return 'На Авито щётки — отдельный раздел со своими полями: стекло, тип крепления, длина щёток. В карточках их нет — разместите щётки в кабинете Авито вручную';
  return '';
}
/** Правило категории: раздел Авито, значения обязательных полей, «не выгружать», скидка категории */
function avito_cat_rules(): array {
  if (isset($GLOBALS['avito_memo']['rules'])) return $GLOBALS['avito_memo']['rules'];
  $saved = (array)(setting_raw('avito_cats') ?: []);
  $out = [];
  foreach (categories_all(false) as $id => $c) {
    $r = $saved[$id] ?? null;
    $out[$id] = is_array($r) ? $r + ['leaf' => null, 'choose' => [], 'off' => false, 'discount' => null, 'guess' => false]
      : avito_cat_guess($c['name']) + ['off' => false, 'discount' => null];
    if (!$out[$id]['leaf'] && !is_array($r)) $out[$id]['off'] = true; // щётки и непонятное — выключено, пока владелец не выберет раздел
  }
  return $GLOBALS['avito_memo']['rules'] = $out;
}

/* ================= товары: строки модуля ================= */

function avito_item_id(int $productId): string { return 'avtom-' . $productId; }

/** Строки avito_items для набора товаров; недостающие создаются */
function avito_items(array $ids): array {
  $ids = array_values(array_unique(array_map('intval', $ids)));
  if (!$ids) return [];
  $have = [];
  foreach (array_chunk($ids, 500) as $chunk)
    foreach (q_all('SELECT * FROM avito_items WHERE product_id IN (' . implode(',', $chunk) . ')') as $r) $have[(int)$r['product_id']] = $r;
  $missing = array_diff($ids, array_keys($have));
  if ($missing) {
    $ins = db()->prepare('INSERT OR IGNORE INTO avito_items (product_id, ad_id, created_at) VALUES (?, ?, ?)');
    foreach ($missing as $id) $ins->execute([$id, avito_item_id($id), now()]);
    foreach (array_chunk(array_values($missing), 500) as $chunk)
      foreach (q_all('SELECT * FROM avito_items WHERE product_id IN (' . implode(',', $chunk) . ')') as $r) $have[(int)$r['product_id']] = $r;
  }
  return $have;
}

/* ================= цена ================= */

/** Цена покупателя на Wildberries: из сохранённых цен WB или подтверждённая вручную в «Товарах» */
function avito_wb_price(array $p, array $snapshots, array $manual): ?float {
  $in = mp_calculation_inputs($snapshots, $p, $manual);
  return $in['wb'] ?? null;
}
/**
 * Цена для Авито. Возвращает ['wb','base','base_from','discount','discount_from','price','fixed'].
 * price = null — цены нет (товар не выгружается).
 */
function avito_price(array $p, array $item, ?array $catRule, array $s, array $snapshots, array $manual): array {
  $wb = avito_wb_price($p, $snapshots, $manual);
  $out = ['wb' => $wb, 'base' => null, 'base_from' => '', 'discount' => 0.0, 'discount_from' => '', 'price' => null, 'fixed' => false];
  if ($wb !== null) { $out['base'] = $wb; $out['base_from'] = 'Цена Wildberries'; }
  elseif ($s['no_wb'] === 'site' && (float)($p['price_from'] ?? 0) > 0) { $out['base'] = (float)$p['price_from']; $out['base_from'] = 'Цена сайта (нет цены WB)'; }
  if ($item['price_fixed'] !== null && (int)$item['price_fixed'] > 0) {
    $out['price'] = (int)$item['price_fixed']; $out['fixed'] = true; $out['discount_from'] = 'своя цена';
    return $out;
  }
  if ($out['base'] === null) return $out;
  if ($item['discount'] !== null) { $out['discount'] = (float)$item['discount']; $out['discount_from'] = 'товара'; }
  elseif ($catRule && $catRule['discount'] !== null && $catRule['discount'] !== '') { $out['discount'] = (float)$catRule['discount']; $out['discount_from'] = 'категории'; }
  else { $out['discount'] = (float)$s['discount']; $out['discount_from'] = 'общая'; }
  $out['discount'] = max(0, min(90, $out['discount']));
  $raw = $out['base'] * (100 - $out['discount']) / 100;
  $step = max(1, (int)$s['rounding']);
  $price = (int)(floor(round($raw, 2) / $step) * $step);
  if ($price < 1) $price = (int)ceil($raw);
  $out['price'] = max(1, $price);
  return $out;
}
function avito_discount_value($v): ?float {
  $v = trim(num_clean((string)$v));
  if ($v === '') return null;
  if (!is_numeric($v) || (float)$v < 0 || (float)$v > 90) throw new DomainException('Скидка для Авито — от 0 до 90 %.');
  return round((float)$v, 2);
}

/* ================= объявление ================= */

function avito_title(array $p, array $item): string {
  $t = (string)($item['title'] ?? '');
  if ($t === '') {
    $t = (string)$p['name'];
    $mode = avito_settings()['title_mode'];
    $brand = (string)(product_brand($p)['name'] ?? '');
    if ($mode === 'name_sku' && mb_stripos($t, (string)$p['sku']) === false) $t .= ' ' . $p['sku'];
    elseif ($mode === 'brand_name' && $brand !== '' && mb_stripos($t, $brand) === false) $t = $brand . ' ' . $t;
  }
  $t = trim(preg_replace('~\s+~u', ' ', $t));
  $t = preg_replace('~\b(продам|продаю)\b~iu', '', $t);
  if (mb_strlen($t) <= AVITO_TITLE_MAX) return trim($t);
  $cut = mb_substr($t, 0, AVITO_TITLE_MAX + 1);
  $sp = mb_strrpos($cut, ' ');
  $cut = $sp > 20 ? mb_substr($cut, 0, $sp) : mb_substr($t, 0, AVITO_TITLE_MAX);
  return rtrim($cut, " ,.;:-–—(/");
}

function avito_attr(array $p, array $names) {
  static $byName = null;
  if ($byName === null) { $byName = []; foreach (attributes_all() as $a) $byName[mb_strtolower(attr_name($a))][] = $a['code']; }
  foreach ($names as $n) foreach ($byName[mb_strtolower($n)] ?? [] as $code)
    if (isset($p['attrs'][$code]) && trim((string)$p['attrs'][$code]) !== '') return $p['attrs'][$code];
  return null;
}

function avito_attr_code(array $p, string $code) {
  $v = $p['attrs'][$code] ?? null;
  return $v === null || trim((string)$v) === '' ? null : $v;
}
/** Номер детали для поля OEM: номер производителя из карточки, иначе артикул. Цифры, латиница, дефис, до 50 знаков */
function avito_oem(array $p): string {
  $src = avito_settings()['oem_source'];
  $auto = [$p['oem'] ?? '', avito_attr($p, ['ОЕМ номер', 'OEM-номер', 'OEM номер', 'Номер OEM']), avito_attr($p, ['Партномер (артикул производителя)', 'Артикул производителя']), $p['sku']];
  $cands = match (true) {
    $src === 'none' => [],
    $src === 'oem' => [$p['oem'] ?? '', avito_attr($p, ['ОЕМ номер', 'OEM-номер', 'OEM номер', 'Номер OEM'])],
    $src === 'sku' => [$p['sku']],
    str_starts_with($src, 'attr:') => [avito_attr_code($p, substr($src, 5))],
    default => $auto,
  };
  foreach ($cands as $c) {
    foreach (list_split((string)$c) as $one) {
      $v = strtoupper(preg_replace('~[^A-Za-z0-9-]+~', '', str_replace([' ', '.', '/'], '-', $one)));
      $v = trim(preg_replace('~-+~', '-', $v), '-');
      if ($v !== '' && strlen($v) <= 50) return $v;
    }
  }
  return '';
}

function avito_description(array $p, string $brand, string $oem): string {
  $d = (string)($p['description'] ?: $p['short']);
  $d = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i', "\n", $d)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $d = preg_replace('~https?://\S+|www\.\S+~iu', '', $d);                 // ссылки в описании Авито запрещены
  $d = preg_replace('~[ \t\x{00A0}]+~u', ' ', $d);
  $d = trim(preg_replace("~\n{3,}~", "\n\n", str_replace("\r", '', $d)));
  if ($d === '') $d = $p['name'];
  $s = avito_settings();
  $tail = [];
  if ($s['desc_sku'] && mb_stripos($d, $p['sku']) === false) $tail[] = 'Артикул: ' . $p['sku'];
  if ($s['desc_brand'] && $brand !== '' && mb_stripos($d, $brand) === false) $tail[] = 'Производитель: ' . $brand;
  if ($s['desc_oem'] && $oem !== '' && $oem !== strtoupper($p['sku']) && mb_stripos($d, $oem) === false) $tail[] = 'Номер детали: ' . $oem;
  $cars = $s['desc_cars'] ? compat_makes($p) : [];
  if ($cars && !preg_match('~подходит~iu', $d)) $tail[] = 'Подходит для: ' . implode(', ', array_slice($cars, 0, 12));
  if ($tail) $d .= "\n\n" . implode("\n", $tail);
  $clean = fn($t) => trim(preg_replace('~https?://\S+|www\.\S+~iu', '', str_replace("\r", '', (string)$t)));
  if ($clean($s['desc_intro']) !== '') $d = $clean($s['desc_intro']) . "\n\n" . $d;
  if ($clean($s['desc_footer']) !== '') $d .= "\n\n" . $clean($s['desc_footer']);
  if (mb_strlen($d) > AVITO_DESC_MAX) $d = rtrim(mb_substr($d, 0, AVITO_DESC_MAX - 1)) . '…';
  return $d;
}

/** Совместимые авто из справочника Авито (Make/Model/Generation). Только при известных годах, если не включено «все поколения» */
/** Поколения Авито по обозначению из названия модели: «II», «H», «Mk4», «T250», «V40», «BK» */
function avito_gens_pick(array $gens, string $rest): array {
  $tokens = array_filter(preg_split('~[\s,/()\[\]]+~u', mb_strtoupper($rest)), fn($t) => $t !== '' && preg_match('~^[A-ZА-Я0-9-]{1,8}$~u', $t));
  if (!$tokens) return [];
  $out = [];
  foreach ($gens as $g) {
    $label = mb_strtoupper(trim(preg_replace('~\s*\(\d{4}.*$~u', '', $g[0]))); // «II рестайлинг», «XV40», «G»
    $head = (string)strtok($label, ' ');
    foreach ($tokens as $t) {
      $roman = preg_match('~^[IVX]+$~', $t);
      $short = mb_strlen($t) === 1;
      if ($head === $t || (!$roman && !$short && str_contains(avito_norm($label), avito_norm($t))) || ($head === 'MK' . $t)) { $out[] = $g; break; }
    }
  }
  return $out;
}
function avito_cars(array $p, bool $allGens): array {
  static $makes = null;
  if ($makes === null) {
    $makes = [];
    foreach (avito_ref('autocatalog')['makes'] ?? [] as $mk => $models) {
      $mm = []; foreach ($models as $mo => $gens) $mm[avito_norm($mo)] = [$mo, $gens];
      $makes[avito_norm($mk)] = [$mk, $mm];
    }
    $alias = ['lada' => 'вазlada', 'ваз' => 'вазlada', 'ranault' => 'renault', 'zaz' => 'заз', 'gaz' => 'газ', 'uaz' => 'уаз', 'mercedes' => 'mercedesbenz'];
    foreach ($alias as $a => $real) if (isset($makes[$real])) $makes[$a] = $makes[$real];
  }
  $out = []; $seen = [];
  foreach ($p['compat'] ?? [] as $c) {
    $mk = $makes[avito_norm((string)($c['make_name'] ?? ''))] ?? null;
    if (!$mk) continue;
    $model = (string)($c['model_name'] ?? '');
    $mo = $mk[1][avito_norm($model)] ?? $mk[1][avito_norm(preg_replace('~\s*[\(\[].*$~u', '', $model))] ?? null;
    $rest = '';
    if (!$mo) { // «Focus II» → модель «Focus», поколение «II»; «Aveo II (T250)» → «Aveo», «II», «T250»
      $first = avito_norm((string)strtok($model, ' ('));
      $mo = $mk[1][$first] ?? null;
      $rest = trim(mb_substr($model, mb_strlen((string)strtok($model, ' ('))));
    } elseif (preg_match('~[\(\[]([^)\]]+)~u', $model, $m)) $rest = $m[1];
    if (!$mo) continue;
    $yf = (int)($c['year_from'] ?? 0); $yt = (int)($c['year_to'] ?? 0);
    $gens = $mo[1];
    if (!$yf && !$yt) {
      $picked = avito_gens_pick($gens, $rest);
      if ($picked) $gens = $picked;
      elseif (count($gens) > 1 && !$allGens) continue; // поколение не понять — машина остаётся только в описании
    }
    foreach ($gens as [$gen, $gf, $gt]) {
      $gt = $gt ?: 9999;
      if (($yf || $yt) && !(($yf ?: 0) <= $gt && ($yt ?: 9999) >= $gf)) continue;
      $k = $mk[0] . '|' . $mo[0] . '|' . $gen;
      if (isset($seen[$k])) continue;
      $seen[$k] = 1; $out[] = ['Make' => $mk[0], 'Model' => $mo[0], 'Generation' => $gen];
      if (count($out) >= AVITO_CARS_MAX) return $out;
    }
  }
  return $out;
}

function avito_photo_url(array $ph): string { return site_url('/avito/photo/' . (int)$ph['id'] . '.jpg'); }

/**
 * Объявление для товара: ['ad' => поля, 'problems' => причины, по которым не выгружается, 'warnings' => замечания].
 */
function avito_build_ad(array $p, array $item, array $s, array $rules, array $leaves, array $price): array {
  $problems = []; $warnings = [];
  $cat = $rules[(int)$p['category_id']] ?? null;
  $leaf = $cat && $cat['leaf'] ? ($leaves[$cat['leaf']] ?? null) : null;
  if (!$cat) $problems[] = 'Товар без категории';
  elseif (!$leaf) $problems[] = 'Для категории не выбран раздел Авито';
  if ($price['price'] === null) $problems[] = 'Нет цены Wildberries';
  if (!$p['photos']) $problems[] = 'Нет фото';
  if (trim($s['address']) === '') $problems[] = 'Не указан адрес в настройках';
  $title = avito_title($p, $item);
  if ($title === '') $problems[] = 'Пустое название';
  elseif (!$item['title'] && mb_strlen(trim($p['name'])) > AVITO_TITLE_MAX) $warnings[] = 'Название сокращено до 50 знаков';
  $brandName = (string)(product_brand($p)['name'] ?? avito_attr($p, ['Бренд']) ?? '');
  $brand = avito_brand($brandName);
  if ($s['condition'] === 'Новое') {
    if ($brandName === '') $problems[] = 'Нет бренда (Авито требует производителя для новых запчастей)';
    elseif ($brand === '') $problems[] = 'Бренда «' . $brandName . '» нет в справочнике Авито — сопоставьте его в настройках';
  }
  $oem = avito_oem($p);
  $ad = [
    'Id' => (string)$item['ad_id'],
    'Address' => $s['address'],
    'Title' => $title,
    'Description' => avito_description($p, $brand ?: $brandName, $oem),
    'Price' => $price['price'],
    'Condition' => $s['condition'],
    'AdType' => $s['ad_type'],
  ];
  if ($leaf) {
    foreach ($leaf['fixed'] as $tag => $v) $ad[$tag] = $v;
    foreach ($leaf['choose'] as $f) {
      $v = (string)($cat['choose'][$f['tag']] ?? '');
      if ($v === '' || ($f['values'] && !in_array($v, $f['values'], true))) $problems[] = 'В категории не выбрано поле «' . $f['label'] . '»';
      else $ad[$f['tag']] = $v;
    }
  }
  if ($s['phone'] !== '') $ad['ContactPhone'] = $s['phone'];
  if ($s['manager'] !== '') $ad['ManagerName'] = $s['manager'];
  if ($s['contact_method'] !== '') $ad['ContactMethod'] = $s['contact_method'];
  if ($brand !== '') $ad['Brand'] = $brand;
  if ($oem !== '') $ad['OEM'] = $oem;
  elseif ($s['condition'] === 'Новое') $problems[] = 'Нет номера детали OEM — для новых запчастей Авито его требует. Проверьте «Номер детали OEM» в «Авито» → «Настройки» → «Поля карточки»';
  $avail = $s['availability'];
  if ($avail === 'auto') $avail = ($p['stock'] ?? '') === 'in' ? 'В наличии' : 'Под заказ';
  if (in_array($avail, ['В наличии', 'Под заказ'], true)) $ad['Availability'] = $avail;
  $country = avito_country((string)(($s['country_attr'] !== '' ? avito_attr_code($p, $s['country_attr']) : avito_attr($p, ['Страна производства', 'Страна-изготовитель', 'Страна происхождения'])) ?? ''));
  if ($country === '' && $s['country'] !== '') $country = $s['country'];
  if ($country !== '') $ad['CountryExpedition'] = $country;
  else $problems[] = 'Не указана страна происхождения — Авито требует её с 01.12.2026. Укажите страну в карточке товара или в «Авито» → «Настройки» → «Поля карточки»';
  $nds = $s['nds'] === 'attr' ? (string)(avito_attr($p, ['Ставка НДС']) ?? '') : (string)$s['nds'];
  if ($nds !== '') { $n = preg_match('~без~iu', $nds) ? 'Без НДС' : preg_replace('~\D~', '', $nds); if (in_array($n, ['Без НДС', '0', '5', '7', '10', '22'], true)) $ad['NDS'] = $n; }
  if ($s['delivery']) $ad['Delivery'] = array_values($s['delivery']);
  // вес (кг, дробный) и размеры упаковки (см, Авито принимает только целые — округляем вверх)
  $dims = $s['dims'] ? ['WeightForDelivery' => $s['dim_weight'], 'LengthForDelivery' => $s['dim_length'], 'HeightForDelivery' => $s['dim_height'], 'WidthForDelivery' => $s['dim_width']] : [];
  foreach ($dims as $tag => $code) {
    $v = $code !== '' && isset($p['attrs'][$code]) ? (float)str_replace(',', '.', (string)$p['attrs'][$code]) : 0;
    if ($v <= 0) continue;
    $ad[$tag] = $tag === 'WeightForDelivery' ? rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') : (string)(int)ceil($v - 1e-9);
  }
  $images = [];
  foreach (array_slice($p['photos'], 0, AVITO_PHOTOS_MAX) as $ph) $images[] = avito_photo_url($ph);
  if ($images) $ad['Images'] = $images;
  if (in_array($s['listing_fee'], ['Package', 'PackageBBL', 'BBL'], true)) $ad['ListingFee'] = $s['listing_fee'];
  $cars = $s['cars'] ? avito_cars($p, (bool)$s['compat_all']) : [];
  if ($cars) $ad['CompatibleCars'] = $cars;
  return ['ad' => $ad, 'problems' => $problems, 'warnings' => $warnings];
}

/* ================= отбор и сборка файла ================= */

/** Почему товар не в выгрузке (пусто — в выгрузке, если нет проблем в данных) */
function avito_scope_reason(array $p, array $item, array $rules, array $s): string {
  if (!(int)$p['published']) return 'Скрыт на сайте';
  if ((int)$item['excluded']) return 'Отмечен «Не выгружать на Авито»';
  $cat = $rules[(int)$p['category_id']] ?? null;
  if ($cat && ($cat['off'] || !$cat['leaf'])) {
    $name = (string)(categories_all(false)[(int)$p['category_id']]['name'] ?? '');
    if (!$cat['leaf']) return avito_cat_note($name) ?: 'Для категории не выбран раздел Авито — выберите его в «Авито» → «Категории»';
    return 'Категория выключена в «Авито» → «Категории»';
  }
  if ($s['only_in_stock'] && ($p['stock'] ?? '') !== 'in') return 'Нет в наличии (в настройках — только товары в наличии)';
  if ($s['mode'] === 'test' && !(int)$item['test']) return 'Не в пробной партии';
  return '';
}

/**
 * Полный расчёт по каталогу: для каждого товара — строка модуля, цена, объявление, причина исключения.
 * Используется списком в админке, проверкой и сборкой файла.
 */
/** Все товары с расчётом для Авито; $only — только эти товары (строка списка, предпросмотр), без запоминания */
function avito_catalog(?array $only = null): array {
  if ($only === null && isset($GLOBALS['avito_memo']['catalog'])) return $GLOBALS['avito_memo']['catalog'];
  if ($only !== null && isset($GLOBALS['avito_memo']['catalog'])) return array_intersect_key($GLOBALS['avito_memo']['catalog'], array_flip($only));
  $s = avito_settings();
  $products = products_all(true);
  if ($only !== null) $products = array_intersect_key($products, array_flip(array_map('intval', $only)));
  @ini_set('memory_limit', '512M'); // 3000+ карточек с характеристиками и фото
  $published = array_flip(array_map('intval', array_column(q_all('SELECT id FROM products WHERE published = 1 AND NOT EXISTS (SELECT 1 FROM categories c WHERE c.id=products.category_id AND c.published=0)'), 'id')));
  $items = avito_items(array_keys($products));
  $rules = avito_cat_rules();
  $leaves = avito_leaves();
  $snap = setting_raw('mp_display_prices') ?: [];
  $manual = mp_manual_price_rows(array_keys($products));
  $out = [];
  foreach ($products as $id => $p) {
    $p['published'] = isset($published[$id]) ? 1 : 0; // скрытая категория = скрытый товар
    $item = $items[$id];
    $price = avito_price($p, $item, $rules[(int)$p['category_id']] ?? null, $s, $snap, $manual[$id] ?? []);
    $reason = avito_scope_reason($p, $item, $rules, $s);
    if ($reason === '' && (int)$s['min_price'] > 0 && $price['price'] !== null && $price['price'] < (int)$s['min_price']) $reason = 'Цена ниже минимальной для Авито (' . (int)$s['min_price'] . ' ₽)';
    $built = avito_build_ad($p, $item, $s, $rules, $leaves, $price);
    $out[$id] = ['p' => $p, 'item' => $item, 'price' => $price, 'reason' => $reason, 'ad' => $built['ad'], 'problems' => $built['problems'], 'warnings' => $built['warnings'],
      'in_feed' => $reason === '' && !$built['problems']];
  }
  if ($only !== null) return $out;
  return $GLOBALS['avito_memo']['catalog'] = $out;
}
/** Сброс расчёта после правок (настройки, скидки, отметки) — следующий вызов посчитает заново */
function avito_catalog_reset(): void { unset($GLOBALS['avito_memo']); $GLOBALS['avtom_settings_cache'] = []; }

function avito_xml_ad(XMLWriter $w, array $ad): void {
  $w->startElement('Ad');
  foreach ($ad as $tag => $v) {
    if ($tag === 'Images') {
      $w->startElement('Images');
      foreach ($v as $u) { $w->startElement('Image'); $w->writeAttribute('url', $u); $w->endElement(); }
      $w->endElement();
    } elseif ($tag === 'Delivery') {
      $w->startElement('Delivery'); foreach ($v as $o) $w->writeElement('Option', $o); $w->endElement();
    } elseif ($tag === 'CompatibleCars') {
      $w->startElement('CompatibleCars');
      foreach ($v as $car) { $w->startElement('CompatibleCar'); foreach ($car as $k => $x) $w->writeElement($k, $x); $w->endElement(); }
      $w->endElement();
    } elseif ($tag === 'Description') {
      $w->startElement('Description'); $w->writeCdata(str_replace(']]>', ']] >', $v)); $w->endElement();
    } else $w->writeElement($tag, (string)$v);
  }
  $w->endElement();
}

/**
 * Собирает файл автозагрузки, отмечает в avito_items, что ушло в файл и что изменилось.
 * Возвращает ['file','count','at'].
 */
function avito_feed_build(): array {
  $lock = fopen(cfg('data_dir') . '/avito-feed.lock', 'c');
  if ($lock) flock($lock, LOCK_EX);
  try {
    $cat = avito_catalog();
    $tmp = cfg('data_dir') . '/avito-feed.xml.tmp';
    $w = new XMLWriter();
    $w->openUri($tmp);
    $w->setIndent(true);
    $w->startDocument('1.0', 'UTF-8');
    $w->startElement('Ads');
    $w->writeAttribute('formatVersion', '3');
    $w->writeAttribute('target', 'Avito.ru');
    $n = 0; $at = now();
    $upd = db()->prepare('UPDATE avito_items SET in_feed=1, feed_hash=?, feed_price=?, feed_at=CASE WHEN feed_hash IS ? THEN feed_at ELSE ? END, removed_at=NULL WHERE product_id=?');
    $off = db()->prepare('UPDATE avito_items SET in_feed=0, removed_at=? WHERE product_id=? AND in_feed=1');
    db()->beginTransaction();
    foreach ($cat as $id => $row) {
      if ($row['in_feed']) {
        avito_xml_ad($w, $row['ad']);
        $hash = substr(hash('sha256', json_encode($row['ad'], JSON_UNESCAPED_UNICODE)), 0, 16);
        $upd->execute([$hash, $row['price']['price'], $hash, $at, $id]);
        $n++;
      } else $off->execute([$at, $id]);
    }
    // удалённые из панели товары — тоже сняты
    q('UPDATE avito_items SET in_feed=0, removed_at=? WHERE in_feed=1 AND product_id NOT IN (SELECT id FROM products)', [$at]);
    db()->commit();
    $w->endElement();
    $w->endDocument();
    $w->flush();
    $file = cfg('data_dir') . '/avito-feed.xml';
    rename($tmp, $file);
    setting_save('avito_feed', ['at' => $at, 'count' => $n, 'size' => filesize($file)]);
    return ['file' => $file, 'count' => $n, 'at' => $at];
  } catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    throw $e;
  } finally { if ($lock) fclose($lock); }
}
/** Файл для Авито: свежий (не старше 15 минут и без правок настроек после сборки) или пересобранный */
function avito_feed_file(): string {
  $file = cfg('data_dir') . '/avito-feed.xml';
  $meta = setting_raw('avito_feed');
  $dirty = (int)setting_raw('avito_feed_dirty');
  $fresh = is_file($file) && $meta && strtotime($meta['at']) > time() - AVITO_FEED_TTL && strtotime($meta['at']) >= $dirty;
  if (!$fresh) avito_feed_build();
  return $file;
}

/* ================= API Авито ================= */

function avito_http(string $method, string $path, array $opt = []): array {
  $url = AVITO_API . $path;
  $hdr = ['Accept: application/json'];
  if (!empty($opt['token'])) $hdr[] = 'Authorization: Bearer ' . $opt['token'];
  $body = null;
  if (isset($opt['form'])) { $body = http_build_query($opt['form']); $hdr[] = 'Content-Type: application/x-www-form-urlencoded'; }
  elseif (isset($opt['json'])) { $body = json_encode($opt['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $hdr[] = 'Content-Type: application/json'; }
  if (!function_exists('curl_init')) throw new RuntimeException('на хостинге нет cURL');
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => $opt['timeout'] ?? 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'AVTO-M/' . APP_VERSION]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  elseif ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, '');
  $raw = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($raw === false) throw new AvitoError('нет связи с Авито: ' . $err, 0);
  $j = json_decode((string)$raw, true);
  if ($code >= 400) {
    $msg = $j['error']['message'] ?? $j['message'] ?? $j['error_description'] ?? (is_string($j['error'] ?? null) ? $j['error'] : '') ?: mb_substr(trim(strip_tags((string)$raw)), 0, 200);
    if ($code === 429) $msg = 'Авито просит подождать: слишком частые запросы. ' . $msg;
    throw new AvitoError(trim((string)$msg) ?: 'ответ ' . $code, $code);
  }
  return is_array($j) ? $j : [];
}
class AvitoError extends RuntimeException {}

function avito_token(bool $refresh = false): string {
  [$id, $secret] = avito_credentials();
  if ($id === '' || $secret === '') throw new AvitoError('Укажите client_id и client_secret в настройках раздела «Авито».', 0);
  $cache = setting_raw('avito_token');
  if (!$refresh && is_array($cache) && ($cache['id'] ?? '') === $id && ($cache['exp'] ?? 0) > time() + 300) {
    $t = avito_secret_dec((string)$cache['t']); if ($t !== '') return $t;
  }
  try { $r = avito_http('POST', '/token', ['form' => ['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $secret]]); }
  catch (AvitoError $e) { throw new AvitoError('Ключи не подошли: ' . $e->getMessage(), $e->getCode()); }
  $t = (string)($r['access_token'] ?? '');
  if ($t === '') throw new AvitoError('Авито не выдал ключ доступа. Проверьте client_id и client_secret.', 0);
  setting_save('avito_token', ['id' => $id, 't' => avito_secret_enc($t), 'exp' => time() + (int)($r['expires_in'] ?? 3600)]);
  return $t;
}
/** Запрос с ключом доступа; при 401 ключ получаем заново один раз */
function avito_api(string $method, string $path, array $opt = []): array {
  try { return avito_http($method, $path, $opt + ['token' => avito_token()]); }
  catch (AvitoError $e) {
    if ($e->getCode() !== 401) throw $e;
    return avito_http($method, $path, ['token' => avito_token(true)] + $opt);
  }
}
/** Понятный текст для частых ответов Авито */
function avito_human_error(Throwable $e): string {
  $m = $e->getMessage();
  if (preg_match('~оплатить тариф|автозагрузка вам недоступна|Получение профиля недоступно~u', $m))
    return 'Автозагрузка на аккаунте Авито не подключена: нужен тариф Авито с автозагрузкой. Подключите его в кабинете Авито (раздел «Тарифы»), затем нажмите «Проверить подключение» ещё раз.';
  if (($e->getCode() === 401 || $e->getCode() === 403) && preg_match('~^(forbidden|access denied)\.?$~i', trim($m)))
    return 'Авито не дал доступ к автозагрузке: на аккаунте нужен тариф Авито с автозагрузкой. Подключите его в кабинете Авито (раздел «Тарифы»), затем нажмите «Проверить подключение».';
  if ($e->getCode() === 401 || $e->getCode() === 403) return 'Авито не дал доступ (' . $e->getCode() . '): ' . $m . '. Проверьте тариф с автозагрузкой и ключи.';
  return $m;
}

/** Проверка подключения: ключи, аккаунт, доступ к автозагрузке, профиль */
function avito_check(): array {
  $r = ['token' => false, 'account' => null, 'autoload' => false, 'profile' => null, 'error' => '', 'checked_at' => now()];
  try {
    avito_token(true);
    $r['token'] = true;
    $acc = avito_api('GET', '/core/v1/accounts/self');
    $r['account'] = ['id' => $acc['id'] ?? null, 'name' => $acc['name'] ?? '', 'profile_url' => $acc['profile_url'] ?? ''];
    try { $r['profile'] = avito_api('GET', '/autoload/v2/profile'); $r['autoload'] = true; }
    catch (AvitoError $e) {
      if ($e->getCode() === 404) { $r['autoload'] = true; $r['profile'] = null; } // профиля ещё нет — создадим при подключении
      else throw $e;
    }
  } catch (Throwable $e) { $r['error'] = avito_human_error($e); }
  setting_save('avito_check', $r);
  avito_log('Проверка подключения: ' . ($r['error'] ?: 'ключи подходят, автозагрузка доступна'), $r['error'] ? 'error' : 'info');
  return $r;
}

/** Расписание профиля: каждые N часов, все дни; rate — сколько объявлений за период */
function avito_schedule(int $interval, int $count): array {
  $interval = max(1, min(24, $interval));
  $slots = range(0, 23, $interval);
  return [['rate' => max(100, $count + 50), 'weekdays' => range(0, 6), 'time_slots' => $slots]];
}
/**
 * Подключает файл сайта к профилю автозагрузки. Другие файлы профиля сохраняются.
 * $agree — владелец подтвердил согласие с правилами автозагрузки (нужно, если профиля ещё нет).
 */
function avito_profile_connect(bool $agree): array {
  $s = avito_settings();
  $meta = setting_raw('avito_feed') ?: avito_feed_build();
  $exists = true;
  try { $prof = avito_api('GET', '/autoload/v2/profile'); }
  catch (AvitoError $e) { if ($e->getCode() !== 404) throw $e; $prof = []; $exists = false; }
  if (!$exists && !$agree) throw new DomainException('Профиль автозагрузки Авито создаётся впервые: в «Настройках» → «Профиль автозагрузки» отметьте согласие с правилами и нажмите «Подключить файл к Авито».');
  $feeds = [];
  foreach ((array)($prof['feeds_data'] ?? []) as $f) {
    if (($f['feed_name'] ?? '') === AVITO_FEED_NAME || str_contains((string)($f['feed_url'] ?? ''), '/avito/feed.xml')) continue;
    $feeds[] = ['feed_name' => (string)$f['feed_name'], 'feed_url' => (string)$f['feed_url']];
  }
  $feeds[] = ['feed_name' => AVITO_FEED_NAME, 'feed_url' => avito_feed_url()];
  $body = ['autoload_enabled' => (bool)$s['enabled'], 'feeds_data' => $feeds, 'report_email' => $s['report_email'],
    'schedule' => avito_schedule((int)$s['interval'], (int)($meta['count'] ?? 0) + (int)q_val('SELECT COUNT(*) FROM avito_items WHERE in_feed=0 AND removed_at IS NOT NULL'))];
  if (!$exists) $body['agreement'] = true;
  avito_api('POST', '/autoload/v2/profile', ['json' => $body]);
  setting_save('avito_profile', ['at' => now(), 'enabled' => (bool)$s['enabled'], 'interval' => (int)$s['interval'], 'rate' => $body['schedule'][0]['rate'], 'feeds' => count($feeds)]);
  avito_log('Профиль автозагрузки обновлён: файл сайта подключён, выгрузка ' . ($s['enabled'] ? 'включена' : 'выключена') . ', каждые ' . (int)$s['interval'] . ' ч.');
  return $body;
}

/** Ручной запуск загрузки (метод upload). Авито разрешает не чаще раза в час */
function avito_upload_wait(): int {
  $last = setting_raw('avito_upload_last');
  return $last ? max(0, 3600 - (time() - (int)$last['ts'])) : 0;
}
function avito_upload(string $kind = 'manual'): array {
  if ($w = avito_upload_wait()) throw new DomainException('Авито разрешает запускать загрузку не чаще раза в час. Можно снова через ' . ceil($w / 60) . ' мин.');
  $feed = avito_feed_build();
  try {
    if (!setting_raw('avito_profile')) avito_profile_connect(false);
    avito_api('POST', '/autoload/v1/upload');
    setting_save('avito_upload_last', ['ts' => time(), 'at' => now(), 'kind' => $kind, 'count' => $feed['count']]);
    q('INSERT INTO avito_runs (at, kind, ads, result) VALUES (?, ?, ?, ?)', [now(), $kind, $feed['count'], 'Запущена']);
    avito_log(($kind === 'test' ? 'Пробная загрузка' : 'Загрузка') . ' запущена: объявлений в файле — ' . $feed['count'] . '.');
  } catch (Throwable $e) {
    q('INSERT INTO avito_runs (at, kind, ads, result, error) VALUES (?, ?, ?, ?, ?)', [now(), $kind, $feed['count'], 'Ошибка', avito_human_error($e)]);
    avito_log('Загрузка не запустилась: ' . avito_human_error($e), 'error');
    throw $e;
  }
  return $feed;
}

/** История загрузок с Авито (v4) */
function avito_uploads_fetch(int $perPage = 20): array {
  $r = avito_api('GET', '/autoload/v4/uploads?' . http_build_query(['perPage' => $perPage, 'page' => 1]));
  $list = [];
  foreach ($r['uploads'] ?? [] as $u) {
    $sections = [];
    foreach ($u['stats']['sections'] ?? [] as $sec) $sections[] = ['slug' => $sec['slug'], 'title' => $sec['title'], 'count' => (int)$sec['count'], 'sub' => array_map(fn($x) => ['title' => $x['title'], 'count' => (int)$x['count']], $sec['sections'] ?? [])];
    $list[] = ['id' => $u['upload_id'], 'at' => $u['started_at'] ?? null, 'status' => $u['status'] ?? '', 'source' => $u['source'] ?? '', 'count' => (int)($u['stats']['count'] ?? 0), 'sections' => $sections,
      'events' => array_map(fn($e) => ['type' => $e['type'] ?? '', 'text' => $e['description'] ?? ''], $u['events'] ?? [])];
  }
  setting_save('avito_uploads', ['at' => now(), 'list' => $list]);
  return $list;
}

/** Статусы объявлений из текущей (или последней успешной) загрузки, все страницы */
function avito_sync_statuses(): array {
  $res = ['items' => 0, 'source' => '', 'error' => ''];
  try {
    avito_uploads_fetch();
    $items = [];
    foreach (['current', 'last_successful'] as $which) {
      try {
        for ($page = 1; $page <= 200; $page++) {
          $r = avito_api('GET', '/autoload/v4/uploads/' . $which . '/items?' . http_build_query(['perPage' => 100, 'page' => $page]), ['timeout' => 40]);
          foreach ($r['items'] ?? [] as $it) $items[(string)$it['ad_id']] ??= $it;
          if ($page >= (int)($r['meta']['pages'] ?? 1)) break;
        }
        $res['source'] = $res['source'] ?: $which;
      } catch (AvitoError $e) { if ($e->getCode() !== 404) throw $e; }
    }
    $s = avito_settings();
    $upd = db()->prepare('UPDATE avito_items SET avito_id=?, avito_url=?, avito_status=?, section=?, section_title=?, messages=?, status_at=? WHERE ad_id=?');
    db()->beginTransaction();
    foreach ($items as $adId => $it) {
      $msgs = array_map(fn($m) => ['type' => $m['type'] ?? '', 'title' => $m['title'] ?? '', 'text' => $m['description'] ?? ''], $it['messages'] ?? []);
      $upd->execute([$it['avito_id'] ?? null, $it['url'] ?? null, $it['avito_status'] ?? null, $it['section']['slug'] ?? null, $it['section']['title'] ?? null, json_encode($msgs, JSON_UNESCAPED_UNICODE), now(), $adId]);
    }
    db()->commit();
    $res['items'] = count($items);
    // ссылка на объявление — в карточку сайта (кнопка «Авито»), если там пусто
    if ($s['site_link']) {
      $mp = marketplaces_all()['avito'] ?? null;
      if ($mp) foreach (q_all("SELECT ai.product_id, ai.avito_url FROM avito_items ai JOIN products p ON p.id=ai.product_id WHERE ai.avito_status='active' AND ai.avito_url LIKE 'https://www.avito.ru/%' AND NOT EXISTS (SELECT 1 FROM product_links pl WHERE pl.product_id=ai.product_id AND pl.mp_id=?)", [(int)$mp['id']]) as $r) {
        try { if (mp_link_ok($r['avito_url'], 'avito')) mp_link_set((int)$r['product_id'], 'avito', $r['avito_url']); } catch (Throwable $e) {}
      }
    }
    setting_save('avito_sync', ['at' => now(), 'items' => $res['items'], 'source' => $res['source']]);
    avito_log('Статусы объявлений обновлены: ' . $res['items'] . '.');
  } catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    $res['error'] = avito_human_error($e);
    setting_save('avito_sync', ['at' => now(), 'items' => 0, 'error' => $res['error']]);
    avito_log('Статусы не обновились: ' . $res['error'], 'error');
  }
  return $res;
}

/** Статус для списка: опубликовано / на проверке / отклонено / снято / не выгружается */
function avito_status(array $row): array {
  $it = $row['item'];
  $msgs = json_decode((string)($it['messages'] ?? '[]'), true) ?: [];
  $errors = array_values(array_filter($msgs, fn($m) => in_array($m['type'], ['error'], true)));
  $warn = array_values(array_filter($msgs, fn($m) => in_array($m['type'], ['warning', 'alarm'], true)));
  $text = implode(' · ', array_map(fn($m) => trim($m['title'] . ($m['text'] && $m['text'] !== $m['title'] ? ': ' . $m['text'] : '')), $errors ?: $warn));
  $st = (string)($it['avito_status'] ?? '');
  if (!$row['in_feed']) {
    if ((int)$it['avito_id'] && !in_array($st, ['removed', 'archived', 'old'], true) && $it['removed_at']) return ['k' => 'off', 'label' => 'Снимается', 'pill' => 'warn', 'why' => $row['reason'] ?: implode('; ', $row['problems'])];
    if ((int)$it['avito_id'] || ($it['removed_at'] && $st !== '')) return ['k' => 'off', 'label' => 'Снято', 'pill' => 'gray', 'why' => $row['reason'] ?: implode('; ', $row['problems'])];
    if ($row['problems'] && $row['reason'] === '') return ['k' => 'problem', 'label' => 'Не готово', 'pill' => 'err', 'why' => implode('; ', $row['problems'])];
    return ['k' => 'out', 'label' => 'Не выгружается', 'pill' => 'gray', 'why' => $row['reason']];
  }
  if ($errors || in_array($st, ['rejected', 'blocked'], true)) return ['k' => 'rejected', 'label' => $st === 'blocked' ? 'Заблокировано' : 'Отклонено', 'pill' => 'err', 'why' => $text ?: 'Авито отклонил объявление'];
  if ($st === 'active') return ['k' => 'active', 'label' => 'Опубликовано', 'pill' => 'ok', 'why' => $text];
  if (in_array($st, ['old', 'archived', 'removed'], true)) return ['k' => 'off', 'label' => 'Снято', 'pill' => 'gray', 'why' => $text ?: 'Срок размещения истёк или объявление в архиве'];
  if ($it['status_at']) return ['k' => 'review', 'label' => 'На проверке', 'pill' => 'warn', 'why' => $text];
  return ['k' => 'wait', 'label' => 'Ждёт загрузки', 'pill' => 'warn', 'why' => ''];
}

/* ================= фото в JPEG ================= */

function avito_photo_dir(): string { $d = cfg('data_dir') . '/avito-photos'; if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }
/** Готовит JPEG для фото (из WebP сайта или по ссылке маркетплейса), возвращает путь к файлу */
function avito_photo_file(int $id): ?string {
  $file = avito_photo_dir() . '/' . $id . '.jpg';
  if (is_file($file) && filesize($file) > 0) return $file;
  $ph = q_one('SELECT * FROM photos WHERE id=? AND EXISTS (SELECT 1 FROM product_photos WHERE photo_id=photos.id)', [$id]);
  if (!$ph) return null;
  if ($ph['ext'] === 'cdn') {
    if (!mp_photo_url_ok($ph['file'])) return null;
    $ch = curl_init($ph['file']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_MAXFILESIZE => 15 * 1024 * 1024, CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'AVTO-M/' . APP_VERSION]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($raw === false || $code !== 200 || strlen($raw) > 15 * 1024 * 1024) return null;
  } else {
    $src = null;
    foreach ([1400, 800, 400] as $w) { $f = uploads_dir() . '/' . $ph['file'] . '-' . $w . '.' . $ph['ext']; if (is_file($f)) { $src = $f; break; } }
    if (!$src) return null;
    $raw = file_get_contents($src);
  }
  @ini_set('memory_limit', '512M');
  $im = @imagecreatefromstring($raw);
  if (!$im) return null;
  $w = imagesx($im); $h = imagesy($im);
  $scale = min(1, 1600 / max($w, $h));
  $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
  $out = imagecreatetruecolor($nw, $nh);
  imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // прозрачный фон → белый
  imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
  $tmp = $file . '.tmp';
  imagejpeg($out, $tmp, 88);
  imagedestroy($im); imagedestroy($out);
  rename($tmp, $file);
  return $file;
}
/** Заранее готовит JPEG для объявлений в файле (по времени), чтобы Авито получил фото сразу */
function avito_photos_prewarm(int $seconds = 40): int {
  $t = microtime(true); $n = 0;
  $ids = array_column(q_all('SELECT pp.photo_id FROM avito_items ai JOIN product_photos pp ON pp.product_id=ai.product_id WHERE ai.in_feed=1 AND pp.sort < 10 ORDER BY ai.product_id, pp.sort'), 'photo_id');
  $dir = avito_photo_dir();
  foreach ($ids as $id) {
    if (microtime(true) - $t > $seconds) break;
    if (is_file($dir . '/' . (int)$id . '.jpg')) continue;
    if (avito_photo_file((int)$id)) $n++;
  }
  return $n;
}

/* ================= публичные адреса: файл и фото ================= */

function avito_route(array $seg): void {
  while (ob_get_level()) ob_end_clean(); // большой файл и фото — напрямую, без фильтра адресов
  if (($seg[1] ?? '') === 'feed.xml') {
    $s = avito_settings();
    if (!hash_equals((string)$s['feed_key'], (string)($_GET['k'] ?? ''))) not_found();
    $file = avito_feed_file();
    header('Content-Type: application/xml; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
  }
  if (($seg[1] ?? '') === 'photo' && preg_match('~^(\d{1,10})\.jpg$~', $seg[2] ?? '', $m)) {
    $file = avito_photo_file((int)$m[1]);
    if (!$file) not_found();
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=2592000, immutable');
    header('X-Robots-Tag: noindex');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
  }
  not_found();
}

/* ================= расписание (cron) ================= */

/**
 * Вызывается из /cron и app/jobs/avito.php: пересобирает файл, готовит фото, обновляет статусы.
 * Если Авито давно не забирал файл по расписанию профиля — запускает загрузку сам (не чаще раза в час).
 */
function avito_cron(): string {
  if (!avito_configured()) return 'avito: not configured';
  $lock = fopen(cfg('data_dir') . '/avito-cron.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'avito: already running';
  @set_time_limit(600);
  $s = avito_settings();
  $out = [];
  try {
    $feed = avito_feed_build();
    $out[] = 'feed ' . $feed['count'];
    $out[] = 'photos ' . avito_photos_prewarm(40);
    $prof = setting_raw('avito_profile');
    // расписание профиля должно вмещать все объявления файла и совпадать с настройками раздела
    $stale = $prof && (($prof['rate'] ?? 0) < $feed['count'] + 50 || (bool)$prof['enabled'] !== (bool)$s['enabled'] || (int)$prof['interval'] !== (int)$s['interval']);
    if ($stale) {
      try { avito_profile_connect(false); $out[] = 'profile updated'; } catch (Throwable $e) { avito_log('Профиль не обновился: ' . avito_human_error($e), 'error'); }
    }
    $sync = setting_raw('avito_sync');
    if (!$sync || strtotime($sync['at']) < time() - 1800) { $r = avito_sync_statuses(); $out[] = 'statuses ' . $r['items'] . ($r['error'] ? ' error' : ''); }
    if ($s['enabled'] && $prof) {
      $last = setting_raw('avito_upload_last');
      $lastAvito = 0;
      foreach ((setting_raw('avito_uploads')['list'] ?? []) as $u) if ($u['at']) { $lastAvito = max($lastAvito, (int)strtotime($u['at'])); }
      $since = max($lastAvito, (int)($last['ts'] ?? 0));
      if (time() - $since > (int)$s['interval'] * 3600 * 1.5 && !avito_upload_wait()) {
        try { avito_upload('auto'); $out[] = 'upload started'; } catch (Throwable $e) { $out[] = 'upload error'; }
      }
    }
  } catch (Throwable $e) {
    avito_log('Плановый запуск: ' . avito_human_error($e), 'error');
    $out[] = 'error';
  }
  return 'avito: ' . implode(', ', $out);
}
