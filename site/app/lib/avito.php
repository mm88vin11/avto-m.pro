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
require_once __DIR__ . '/api_access.php';
require_once __DIR__ . '/avito_description_override.php';
require_once __DIR__ . '/avito_price_batch.php';

require_once __DIR__.'/avito_external.php';
require_once __DIR__.'/avito_selection.php';
require_once __DIR__.'/avito_stock.php';
require_once __DIR__.'/avito_inbound.php';
const AVITO_API = 'https://api.avito.ru';
const AVITO_TITLE_MAX = 50;             // название объявления — до 50 символов
const AVITO_DESC_MAX = 7500;            // описание — до 7500 символов
const AVITO_PHOTOS_MAX = 10;            // не более 10 фото
const AVITO_CARS_MAX = 20;              // не более 20 совместимых авто
const AVITO_FEED_TTL = 900;             // файл пересобирается не чаще раза в 15 минут
const AVITO_FEED_NAME = 'AVTO-M · сайт avto-m.pro';

/* ================= настройки ================= */

function avito_defaults(): array {
  return [
    'client_id' => '', 'secret' => '', 'enabled' => false, 'mode' => 'selected', 'interval' => 3, 'auto_trigger' => false,
    'address' => '', 'seller_address_id' => '', 'phone' => '', 'manager' => '', 'contact_method' => 'По телефону и в сообщениях',
    'condition' => 'Новое', 'ad_type' => 'Товар приобретен на продажу', 'availability' => 'auto',
    'delivery' => [], 'country' => '', 'discount' => 0, 'rounding' => 1, 'no_wb' => 'skip',
    'compat_all' => false, 'site_link' => true, 'report_email' => '', 'feed_key' => '', 'brand_map' => [],
    // название и описание
    'title_mode' => 'name', 'desc_intro' => '', 'desc_footer' => '',
    'desc_sku' => true, 'desc_brand' => true, 'desc_oem' => true, 'desc_cars' => true,
    // поля карточки → поля Авито
    'oem_source' => 'auto', 'parts_origin' => '', 'country_attr' => '', 'nds' => 'attr', 'cars' => true,
    'dims' => true, 'dim_weight' => 'package-weight', 'dim_length' => 'package-length', 'dim_width' => 'package-width', 'dim_height' => 'package-height',
    // отбор и размещение
    'only_in_stock' => false, 'min_price' => 0, 'listing_fee' => '',
  ];
}

function avito_settings(): array {
  if (isset($GLOBALS['avito_memo']['s'])) return $GLOBALS['avito_memo']['s'];
  $s = array_replace(avito_defaults(), (array)(setting_raw('avito') ?: ['no_wb'=>'site']));
  $s['existing_policy'] ??= $s['mode']==='all' ? 'automatic' : 'manual';
  if ($s['feed_key'] === '' && !(defined('AVTOM_AUDIT_DB') && PHP_SAPI === 'cli')) {
    $s['feed_key'] = bin2hex(random_bytes(12));
    setting_save('avito', $s);
  }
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
function avito_touch(): void {
  $time=microtime(true);
  setting_save('avito_feed_dirty',$time);
  if (!shop_id('avito')) foreach(shop_list('avito') as $id=>$_) if ($id) setting_save("shop.$id.avito_feed_dirty",$time);
  unset($GLOBALS['avito_memo']);
}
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
  if (shop_id('avito')) return [(string)$s['client_id'],avito_secret_dec((string)$s['secret'])];
  return [(string)(cfg('avito_client_id') ?: $s['client_id']), (string)(cfg('avito_client_secret') ?: avito_secret_dec((string)$s['secret']))];
}
function avito_configured(): bool { [$id, $sec] = avito_credentials(); return $id !== '' && $sec !== ''; }
function avito_feed_url(): string { return site_url('/avito/feed.xml?k=' . avito_settings()['feed_key'].(shop_id('avito')?'&shop='.shop_id('avito'):'')); }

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
  foreach((array)(setting_raw('avito_custom_leaves')?:[]) as $slug=>$leaf) if(!isset($out[$slug])) $out[$slug]=$leaf;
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
  $alias = ['кнр'=>'китай','рф'=>'россия','российскаяфедерация'=>'россия','корея'=>'южнаякорея',
    'республикакорея'=>'южнаякорея','кореяреспублика'=>'южнаякорея','сша'=>'соединённыештатыамерики',
    'тайвань'=>'тайванькитай','белоруссия'=>'беларусь','республикабеларусь'=>'беларусь'];
  $k = avito_norm($name);
  if (isset($idx[$k])) return $idx[$k];
  $k = $alias[$k] ?? $k;
  return $idx[$k] ?? '';
}

/* ================= категории ================= */

/** Подсказка раздела Авито по названию категории сайта (владелец проверяет и меняет в «Авито → Категории») */
function avito_cat_guess(string $name): array {
  $n = mb_strtolower($name);
  foreach(avito_leaves() as $slug=>$leaf) if(avito_norm((string)$leaf['path'])===avito_norm($name)) return ['leaf'=>$slug,'choose'=>[],'guess'=>true];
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
    return 'На Авито щётки — отдельный раздел со своими полями: стекло, тип крепления, длина щёток. Добавьте конечный раздел из API и сопоставьте реальные характеристики';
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
  if ($missing && defined('AVTOM_AUDIT_DB') && PHP_SAPI === 'cli') {
    // Изолированный аудит снимка не создаёт строки учёта публикаций.
    foreach ($missing as $id) $have[$id] = [
      'product_id'=>$id, 'ad_id'=>avito_item_id($id), 'excluded'=>0, 'test'=>0, 'in_feed'=>0,
      'discount'=>null, 'price_fixed'=>null, 'title'=>null, 'feed_hash'=>null, 'feed_price'=>null,
      'feed_at'=>null, 'removed_at'=>null, 'avito_id'=>null, 'avito_url'=>null, 'avito_status'=>null,
      'section'=>null, 'section_title'=>null, 'messages'=>null, 'status_at'=>null, 'created_at'=>null,
    ];
    return $have;
  }
  if ($missing) {
    $conn=db(); $ownTx=!$conn->inTransaction();
    if($ownTx)$conn->beginTransaction();
    try {
      $ins=db()->prepare(shop_sql('INSERT OR IGNORE INTO avito_items (product_id, ad_id, created_at) VALUES (?, ?, ?)'));
      $at=now(); foreach ($missing as $id) $ins->execute([$id,avito_item_id($id),$at]);
      if($ownTx)$conn->commit();
    } catch(Throwable $e){if($ownTx&&$conn->inTransaction())$conn->rollBack();throw $e;}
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
/** Явный резерв владельца. Не берём цену с похожим SKU, из архива или другого магазина. */
function avito_linked_price(array $product,array $settings,array $snapshots,array $inputs): ?array {
  $selected=shop_source_selection($settings);
  $now=time();
  foreach (['ozon'=>'Ozon','ymarket'=>'Яндекс Маркет'] as $code=>$label) {
    $id=(string)($product['market_ids'][$code]??'');
    $shop=(int)($product['market_shops'][$code]??0);
    $amount=$inputs['automatic'][$code]??null;
    if ($id==='' || !($amount>0) || ($selected!==null && !in_array($shop,$selected,true))
        || isset(setting_global("mp_missing_ids.$shop.$code")[$id])) continue;
    $market=$snapshots[$code]??[];
    $snap=$shop ? ($market['shops'][$shop]??[]) : $market;
    if (!isset($snap['external_skus'][$id])) continue;
    $cfg=setting_global($shop ? "shop.$shop.mp_api" : 'mp_api') ?: [];
    $scope=(string)($cfg[$code==='ozon'?'ozon_client_id':'ymarket_business_id']??'');
    if ($scope==='' || $scope!==(string)($snap['scope']??'') ||
        empty($cfg[$code==='ozon'?'ozon_api_key':'ymarket_token']) ||
        ($code==='ymarket' && !str_starts_with($id,$scope.':'))) continue;
    // Неизменившийся снимок не перезаписывается. Время успешной проверки хранится отдельно.
    $checked=max((int)($snap['at']??0),(int)(setting_global(mp_price_checks_key($shop))[$code]??0));
    if ($checked>$now || $checked<=$now-86400) continue;
    $pair=mp_price_snapshot_pair($market,$product,$code);
    if (!empty($pair['archived']) || (string)($pair['external_id']??'')!==$id) continue;
    return ['base'=>$amount,'base_from'=>'Цена '.$label.' по API (нет цены WB)'];
  }
  return null;
}

/**
 * Цена для Авито. Возвращает ['wb','base','base_from','discount','discount_from','price','fixed'].
 * price = null — цены нет (товар не выгружается).
 */
function avito_price(array $p, array $item, ?array $catRule, array $s, array $snapshots, array $manual): array {
  $inputs = mp_calculation_inputs($snapshots, $p, $manual);
  $wb = $inputs['wb'] ?? null;
  $out = ['wb' => $wb, 'wb_basis'=>$inputs['basis']['wb'], 'base' => null, 'base_from' => '', 'discount' => 0.0, 'discount_from' => '', 'price' => null, 'fixed' => false];
  if ($wb !== null) { $out['base'] = $wb; $out['base_from'] = 'Цена Wildberries'; }
  elseif ($s['no_wb'] === 'site' && (float)($p['price_from'] ?? 0) > 0) { $out['base'] = (float)$p['price_from']; $out['base_from'] = 'Цена сайта (нет цены WB)'; }
  elseif ($s['no_wb']==='linked') {
    $linked=avito_linked_price($p,$s,$snapshots,$inputs);
    if ($linked) $out=$linked+$out;
  }
  // The editable discount always inherits category/general settings when cleared,
  // even when a fixed price currently takes precedence.
  $categoryDiscount = $catRule && $catRule['discount'] !== null && $catRule['discount'] !== '';
  $out['inherited_discount'] = max(0, min(90, (float)($categoryDiscount ? $catRule['discount'] : $s['discount'])));
  $out['inherited_from'] = $categoryDiscount ? 'категории' : 'общая';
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

/** Справочник нужен только для распознавания уже написанной марки, не для подбора модели. */
function avito_title_make_pattern(): string {
  static $pattern;
  if ($pattern===null) {
    $names=array_filter(array_keys(avito_ref('autocatalog')['makes']??[]),static fn($v)=>mb_strlen((string)$v)>=3 && !is_numeric($v));
    $names=array_merge($names,['VW','Lada','ZAZ','Citroën','Ford','Toyota','Nissan','Hyundai','Лада','ВАЗ','Тойота','Хендай','Хёндай','Хундай','Киа','Ниссан','Рено','Фольксваген','Шкода','Мерседес','БМВ','Ауди','Форд','Шевроле','Мазда','Митсубиси','Хонда','Опель']);
    usort($names,static fn($a,$b)=>strlen($b)<=>strlen($a));
    $pattern='~(?<![\p{L}\p{N}])(?:'.implode('|',array_map(static fn($v)=>preg_quote($v,'~'),$names)).')(?![\p{L}\p{N}])~iu';
  }
  return $pattern;
}

/** Одна деталь и её автомобиль. Не переносим списки ключей, контакты или предложения о продаже. */
function avito_single_product_name(string $raw): string {
  $raw=html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');
  $raw=strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~isu','',$raw));
  $raw=preg_split('~[\r\n;|#]|\b(?:применяемость|аналоги|кросс[- ]?номера|ключевые\s+слова|поисковые\s+запросы|для\s+поиска|купить|продам|продажа)\b~iu',$raw,2)[0];
  $raw=preg_split('~(?:https?://|www\.|\b(?:t\.me|wa\.me|vk\.com|avto-m\.pro)/?|[\w.%+-]*@[\w.-]+|(?:\+7|8)[\s(.-]*\d{3}[\s).-]*\d{3}[\s.-]*\d{2}[\s.-]*\d{2}|\b(?:whatsapp|telegram|телеграм|ватсап|viber)\b)~iu',$raw,2)[0];
  $raw=trim(preg_replace('~[\s\p{C}]+~u',' ',$raw));
  // Mixed alphabets are common in seller titles. Correct a whole make
  // only, never a model, chassis number or the seller's stored reference.
  $raw=preg_replace([
    '~(?<![\p{L}\p{N}-])(?:hyund[aа][iі]|huyndai)(?=\s|$)~iu',
    '~(?<![\p{L}\p{N}-])[тt][oо]y[oо][тt][aа](?=\s|$)~iu',
    '~(?<![\p{L}\p{N}-])n[iі]ss[aа]n(?=\s|$)~iu',
    '~\bФордс(?=\s+Фокус\b)~iu',
  ],['Hyundai','Toyota','Nissan','Форд'],$raw);
  // Запятая перед автомобилем или количеством — часть названия, а не начало списка.
  $raw=preg_replace('~\b(тормозные|стабилизатора)(?=передние\b|задние\b)~iu','$1 ',$raw);
  // (GJ, GL) and (E28, E34) are chassis codes for one make, not a list of cars.
  $parts=preg_split('~\([a-z0-9_. -]{1,15}(?:,\s*[a-z0-9_. -]{1,15})+\)(*SKIP)(*F)|((?<!\d),\s*|,(?!\d)\s*|\s+/\s+)~iu',$raw,5,PREG_SPLIT_DELIM_CAPTURE);
  $name=$parts[0];
  for ($i=2;$i<count($parts);$i+=2) {
    $piece=trim($parts[$i]);
    $spec=preg_match('~^(?:\d+(?:[.,]\d+)?\s*(?:шт\.?|мм|см|л|кг|г)|(?:19|20)\d\d(?:\s*[-–—]\s*(?:19|20)\d\d)?|(?:передн|задн|лев|прав)(?:ая|яя|ый|ий|ие|ые|ее|ое)|универсал|седан|хэтчбек)$~iuD',$piece);
    if (!$spec) {
      if (preg_match(avito_title_make_pattern(),$name) || !preg_match(avito_title_make_pattern(),$piece,$make,PREG_OFFSET_CAPTURE)) break;
      $intro=trim(substr($piece,0,$make[0][1]));
      if ($intro!=='' && !preg_match('~^(?:подход(?:ит|ят)\s+)?для$~iuD',$intro)) break;
    }
    $name.=$parts[$i-1].$piece;
  }
  $name=preg_replace('~\s+для\s*$~iu','',$name);
  $name=preg_replace('~^[\s.,:;/–—-]+|[\s,:;/–—-]+$~u','',$name);
  return avito_title_words($name,250);
}

/** Используем только действующие привязки. Дополняем сокращённое название
 * с другой площадки лишь при совпадении самой детали и явной марки машины. */
function avito_full_product_name(array $p): string {
  if (isset($p['_avito_full_name'])) return $p['_avito_full_name'];
  $sources=avito_product_sources($p);
  $name='';
  foreach ([$sources['wb']['title']??'', $sources['ozon']['title']??'', $p['name']??''] as $raw) {
    if (!is_string($raw) || $raw==='' || $raw===$name) continue;
    $candidate=avito_single_product_name($raw);
    if ($candidate==='') continue;
    if ($name==='') $name=$candidate;
    if (preg_match(avito_title_make_pattern(),$candidate,$match,PREG_OFFSET_CAPTURE)) {
      $part=preg_replace('~(?:\s+для)?[\s,/–—-]*$~iu','',substr($candidate,0,$match[0][1]));
      $make=$match[0][0];
      if ($name!==$candidate && avito_norm($part)!==avito_norm($name) && avito_norm($part.' '.$make)!==avito_norm($name)) continue;
      // Одной марки в заголовке WB недостаточно, если следующее название содержит и модель.
      if (!str_ends_with($candidate,$make)) return $candidate;
      $name=$candidate;
    }
  }
  return $name;
}

/** One model from the product card. Generation matching in the Avito directory is separate. */
function avito_product_vehicle(array $p): string {
  if (isset($p['_avito_vehicle'])) return $p['_avito_vehicle'];
  $models = [];
  foreach ($p['compat'] ?? [] as $car) {
    $make = trim((string)($car['make_name'] ?? ''));
    $model = trim((string)($car['model_name'] ?? ''));
    if ($make === '' || $model === '') continue;
    $label = preg_match('~^' . preg_quote($make, '~') . '\\s~iu', $model) ? $model : $make . ' ' . $model;
    if (!empty($car['inferred']) && empty($car['marketplace_compat'])) {
      $name ??= avito_full_product_name($p);
      if (!preg_match('~(?<![\\p{L}\\p{N}])' . preg_quote($label, '~') . '(?![\\p{L}\\p{N}])~iu', $name)) continue;
    }
    if (preg_match('~^[\\p{L}\\p{N} .()/-]+$~uD', $label)) $models[avito_norm($label)] = $label;
  }
  if (!$models && empty($p['compat'])) {
    foreach ($p['_avito_dated_cars'] ?? avito_dated_cars((string)($p['description'] ?? '')) as $car) {
      $label=$car['Make'].' '.$car['Model'];
      $models[avito_norm($label)]=$label;
    }
  }
  return count($models) === 1 ? (string)reset($models) : '';
}

function avito_title_words(string $title, int $limit): string {
  if ($limit<=0) return '';
  if (mb_strlen($title) <= $limit) return $title;
  $prefix = mb_substr($title, 0, $limit + 1);
  $space = mb_strrpos($prefix, ' ');
  $cut=rtrim($space ? mb_substr($prefix, 0, $space) : mb_substr($title, 0, $limit), ' ,.;:-/(');
  if (substr_count($cut,'(')>substr_count($cut,')')) $cut=rtrim(preg_replace('~\s*\([^()]*$~u','',$cut),' ,;:-');
  return preg_replace('~\s+(?:в|с|для|от|на|по|к|и|из)$~u','',$cut);
}

/** При сокращении резервируем место и для названия детали, и для модели.
 * Например, длинный бренд производителя не должен вытеснять Ford Focus II. */
function avito_compact_title(string $title,string $brand,string $vehicle): string {
  if (mb_strlen($title)<=AVITO_TITLE_MAX) return $title;
  $tail='';
  if (preg_match(avito_title_make_pattern(),$title,$match,PREG_OFFSET_CAPTURE) && $match[0][1]>0) {
    $tail=substr($title,$match[0][1]);
  } elseif ($vehicle!=='' && ($offset=mb_stripos($title,$vehicle))>0) {
    $tail=mb_substr($title,$offset);
  }
  $part=$tail===''?$title:substr($title,0,-strlen($tail));
  $part=preg_replace('~(?:\s+для)?[\s,/–—-]*$~iu','',$part);
  if ($brand!=='' && !preg_match(avito_title_make_pattern(),$part)) {
    $clean=trim(preg_replace('~(?<![\p{L}\p{N}])'.preg_quote($brand,'~').'(?![\p{L}\p{N}])~iu','',$part));
    if ($clean!=='') $part=$clean;
  }
  $part=preg_replace(['~\bкрышки\s+багажника\b~iu','~\b(?:газовые|газовый)\s+(?=упор)~iu','~\s{2,}~u'],['багажника','',' '],$part);
  $part=mb_strtoupper(mb_substr($part,0,1)).mb_substr($part,1);
  if ($tail==='') return avito_title_words($part,AVITO_TITLE_MAX);

  // Сохраняем начало автомобильной части, включая поколение, когда оно указано.
  $words=explode(' ',$tail);
  $make=$match[0][0]??'';
  $n=substr_count($make,' ')+1;
  $model=implode(' ',array_slice($words,0,$n+2));
  // Не отрезаем часть составной модели, например Range Rover Sport или Santa Fe.
  $models=avito_ref('autocatalog')['makes'][$make]??[];
  for ($i=min(4,count($words)-$n);$i>0;--$i) {
    if (!isset($models[implode(' ',array_slice($words,$n,$i))])) continue;
    $generation=preg_match('~^(?:[IVX]{1,5}|[A-Z]{0,3}\d{1,3}|[A-Z])$~D',$words[$n+$i]??'');
    $model=implode(' ',array_slice($words,0,$n+$i+$generation));
    break;
  }
  if ($vehicle!=='' && mb_stripos($tail,$vehicle)===0 && mb_strlen($vehicle)>mb_strlen($model)) $model=$vehicle;
  $room=AVITO_TITLE_MAX-1-min(31,mb_strlen($model));
  // Prefer established short part names before dropping a word that
  // identifies the assembly (e.g. guides alone do not identify the caliper).
  if (mb_strlen($part)>$room) {
    if (str_contains($part,' вентилируемые') && mb_strlen(str_replace(' вентилируемые','',$part))<=$room) {
      $part=str_replace(' вентилируемые','',$part);
    }
    $part=preg_replace([
      '~тормозных колодок~iu','~направляющих тормозного суппорта~iu','~охлаждающей жидкости~iu',
      '~тормозного механизма~iu','~колодки тормозные~iu',
      '~\s+\((?:сталь|полимер)\)$~iu',
    ],['колодок','направляющих суппорта','ОЖ','торм. механизма','Колодки',''],$part);
    foreach ([
      '~^Датчик износа (?=(?:задних|передних) колодок)~iu'=>'Датчик ',
      '~\bтормозного\b~iu'=>'торм.',
      '~\bпередн(?:его|их|ие)\b~iu'=>'пер.',
      '~\bзадн(?:его|их|ие)\b~iu'=>'задн.',
      '~\bстабилизатора\b~iu'=>'стаб.',
      '~\bвпускного\b~iu'=>'впуск.',
      '~\bвыпускного\b~iu'=>'выпуск.',
      '~\bдроссельной\b~iu'=>'дросс.',
      '~\bнаправляющих\b~iu'=>'направл.',
      '~\bРемкомплект\b~u'=>'Ремк-т',
      '~\bамортизатора\b~iu'=>'аморт.',
    ] as $pattern=>$replacement) {
      if (mb_strlen($part)<=$room) break;
      $part=preg_replace($pattern,$replacement,$part);
    }
  }
  if (mb_strlen($part)>$room) {
    // Сторону установки нельзя отбрасывать при сокращении названия.
    $side='';
    if (preg_match('~\s+((?:(?:передн|задн)[а-я]{2,3}\s+)?(?:лев[а-я]{2,3}|прав[а-я]{2,3}|слева|справа|передн[а-я]{2,3}|задн[а-я]{2,3}))\b~iu',$part,$m)) {
      $side=' '.$m[1];
      $part=str_replace($m[0],'',$part);
      // Не оставляем заголовок вида «Комплект передних» без названия детали.
      preg_match('~^(?:(?:комплект|набор|пара)\s+)?\S+~iu',$part,$subject);
      $room=max($room,mb_strlen($side)+min(16,mb_strlen($subject[0]??'')));
    }
    $part=avito_title_words($part,$room-mb_strlen($side)).$side;
  }
  return trim($part.' '.avito_title_words($tail,AVITO_TITLE_MAX-1-mb_strlen($part)));
}

/** A second vehicle from fitment cannot supersede the one named by the seller. */
function avito_vehicle_label_matches(string $name,string $vehicle): bool {
  if (!preg_match(avito_title_make_pattern(),$name,$match,PREG_OFFSET_CAPTURE)) return true;
  $label=substr($name,$match[0][1]);
  return str_starts_with(avito_norm($label),avito_norm($vehicle))
    || avito_norm($label)===avito_norm($match[0][0]) && mb_stripos($vehicle,$match[0][0].' ')===0;
}

function avito_title(array $p, array $item): string {
  $custom=trim((string)($item['title']??''));
  if ($custom!=='') return avito_title_words(avito_single_product_name($custom),AVITO_TITLE_MAX);

  $name=avito_full_product_name($p);
  if ($name==='') return '';
  $vehicle=avito_product_vehicle($p);
  if ($vehicle!=='' && !str_contains(avito_norm($name),avito_norm($vehicle))) {
    if (!preg_match(avito_title_make_pattern(),$name,$m,PREG_OFFSET_CAPTURE)) {
      // A single verified model may already be in the title without its make.
      // Preserve the seller's body style and generation instead of appending a second model.
      if (preg_match('~^([a-z]{3,})\s+([a-z]{3,})\b~iu',$vehicle,$parts)
          && preg_match('~\b'.preg_quote($parts[2],'~').'\b~iu',$name,$model,PREG_OFFSET_CAPTURE)) {
        $make=mb_convert_case($parts[1],MB_CASE_TITLE,'UTF-8');
        $name=substr_replace($name,$make.' ',$model[0][1],0);
      } else $name.=' '.$vehicle;
    }
    elseif (mb_stripos($vehicle,$m[0][0].' ')===0 && str_ends_with($name,$m[0][0])) {
      $name.=mb_substr($vehicle,mb_strlen($m[0][0]));
    }
  }
  $mode=avito_settings()['title_mode'];
  $brand=trim((string)(product_brand($p)['name']??''));
  $sku=trim((string)($p['sku']??''));
  if ($mode==='name_sku' && $sku!=='' && mb_stripos($name,$sku)===false && mb_strlen($name.' '.$sku)<=AVITO_TITLE_MAX) return $name.' '.$sku;
  if ($mode==='brand_name' && $brand!=='' && mb_stripos($name,$brand)===false && mb_strlen($brand.' '.$name)<=AVITO_TITLE_MAX) return $brand.' '.$name;
  return avito_compact_title($name,$brand,$vehicle);
}

/** Сравниваем подписи полей без различий в регистрах, пробелах и дефисах. */
function avito_attr_key(string $name): string {
  static $keys = [];
  if (count($keys) > 8192) $keys = [];
  return $keys[$name] ??= preg_replace('~[^a-z0-9а-я]~u', '', str_replace('ё', 'е', mb_strtolower($name)));
}
function avito_attr(array $p, array $names) {
  static $byName = null;
  if ($byName === null) { $byName = []; foreach (attributes_all() as $a) $byName[avito_attr_key(attr_name($a))][] = $a['code']; }
  foreach ($names as $n) foreach ($byName[avito_attr_key($n)] ?? [] as $code)
    if (isset($p['attrs'][$code]) && trim((string)$p['attrs'][$code]) !== '') return $p['attrs'][$code];
  return null;
}
function avito_attr_code(array $p, string $code) {
  $v = $p['attrs'][$code] ?? null;
  return $v === null || trim((string)$v) === '' ? null : $v;
}
/** OEM и артикул производителя — не ID маркетплейса, EAN, кросс-артикул или код продавца. */
function avito_oem_kind(string $label): int {
  static $kinds = [];
  $k = avito_attr_key($label);
  if (isset($kinds[$k])) return $kinds[$k];
  if (count($kinds) >= 8192) $kinds = [];
  return $kinds[$k] = avito_oem_key_kind($k);
}
function avito_oem_key_kind(string $k): int {
  if (preg_match('~(?:альтернатив|аналог|неоригинал|кросс|штрих|баркод|продавц|склад|поставщик|wb|wildberries|ozon|тнв|okpd|окпд|ean|gtin|barcode|seller|crossreference|default|поумолчанию|alternative|analog|aftermarket|vendorcode)~u', $k)) return 0;
  if (preg_match('~(?:[oо][eеэ][mм]|^[oо][eеэ](?:номер|код|артикул|number|no|code|partnumber)?$|^(?:номер|код|артикул)[oо][eеэ]$)~u', $k) || preg_match('~(?:оригинальн.*(?:номер|артикул|код)|(?:номер|артикул|код).*оригинал|^original(?:part)?(?:number|code|no)$)~u', $k)) return 1;
  if (preg_match('~^(?:партномер(?:артикулпроизводителя|производителя|артикулдетали|изготовителя)?|артикулпроизводителяпартномер|(?:manufacturer|mfr)?part(?:number|no|code)|mpn|(?:номер|артикул|код)(?:детали|запчасти|производителя|изготовителя|заводаизготовителя)|артикул(?:детали|запчасти)(?:производителя|изготовителя)|каталожныйномер(?:детали|производителя|запчасти)?|заводскойномердетали|номерпокаталогу)$~uD', $k)) return 2;
  return 0;
}
/** Только поля самой привязанной карточки. Например, vendorCode у WB — артикул
 * продавца, а в offer Яндекс Маркета — артикул производителя. */
function avito_part_payload_attributes(string $market, array $card): array {
  $out = [];
  $add = static function(string $label,$values) use (&$out): void {
    if ($label === '' || (!avito_oem_kind($label) && !avito_part_attribute_kind($label))) return;
    if (is_array($values) && !array_is_list($values) && !isset($values['value']) && !isset($values['values']) && !isset($values['text'])) return;
    $values = mp_fact_values($values);
    if ($values) $out[$label] = array_values(array_unique(array_merge($out[$label] ?? [],$values)));
  };
  if ($market === 'ozon') {
    $add('Бренд',$card['brand'] ?? []);
    foreach (mp_ozon_explicit_attributes($card) as $field) {
      $id=(int)($field['id'] ?? $field['attribute_id'] ?? 0);
      $label=$field['name'] ?? $field['attribute_name'] ?? [85=>'Бренд',4389=>'Страна-изготовитель'][$id] ?? '';
      if (is_string($label)) $add($label,$field['values'] ?? []);
    }
  } elseif ($market === 'wb') {
    $add('Бренд',$card['brand'] ?? []);
    foreach ($card['characteristics'] ?? [] as $field) {
      if (is_string($field['name'] ?? null)) $add($field['name'],$field['value'] ?? $field['values'] ?? []);
    }
  } elseif ($market === 'ymarket') {
    $add('Бренд',$card['vendor'] ?? []);
    $add('Артикул производителя',$card['vendorCode'] ?? []);
    $add('Страна производства',$card['manufacturerCountries'] ?? []);
    foreach ($card['params'] ?? [] as $param) {
      if (is_string($param['name'] ?? null)) $add($param['name'],$param['value'] ?? []);
    }
  } else return [];
  foreach (['oem','oemNumber','originalPartNumber','partNumber','manufacturerPartNumber','mpn'] as $key) {
    if (isset($card[$key])) $add($key,$card[$key]);
  }
  return $out;
}

/** Не использовать марку машины, страну регистрации бренда, продавца или склада. */
function avito_part_attribute_kind(string $label): string {
  static $kinds=[];
  if (count($kinds)>8192) $kinds=[];
  return $kinds[$label] ??= match(avito_attr_key($label)) {
    'бренд','производитель','торговаямарка','брендзапчасти','производительдетали','бренддетали','brand','manufacturer'=>'Brand',
    'странапроизводства','странаизготовитель','странапроисхождения','странапроисхождениятовара','странаизготовления','странапроизводитель',
    'странапроизводстватовара','странапроизводствадетали','countryoforigin','countryofmanufacture','manufacturercountries'=>'CountryExpedition',
    'сторонаустановки','сторонамонтажа','сторонаустановкидетали','монтажнаясторона','установочнаясторона','fittingside'=>'Side',
    'количествовкомплекте','количествовкомплектешт','количествовнаборе','количествоизделийвкомплекте','количестводеталейвкомплекте'=>'Quantity',
    default=>'',
  };
}

/** Уточняем ось до стороны только по одной явно названной опоре в упаковке WB. */
function avito_wb_joint_side(array $product,array $sources,string $manualTitle): string {
  $name=trim((string)($product['name']??''));
  if (!preg_match('~^шаровая\s+опора\s+(передняя|задняя)\b~iu',$name,$axis)) return '';
  $wb=$sources['wb']['attributes']??[];
  $contents=mp_fact_values($wb['Комплектация']??[]);
  if (count($contents)!==1 || !preg_match('~^шаровая\s+опора\s+(передняя|задняя)\s+(левая|правая)\s*[-–—]\s*1\s*шт\.?$~iuD',$contents[0],$m)) return '';
  $axle=mb_strtolower($m[1]);
  $side=mb_strtolower($m[2]);
  $installation=mp_fact_values($wb['Сторона установки']??[]);
  if ($axle!==mb_strtolower($axis[1]) || count($installation)!==1 || mb_strtolower($installation[0])!==$axle) return '';
  $single='~^1\s*(?:шт\.?|штука)?$~iuD';
  $quantity=mp_fact_values($wb['Количество предметов в упаковке (шт.)']??[]);
  if (count($quantity)!==1 || !preg_match($single,$quantity[0])) return '';
  foreach ([$name,$manualTitle,(string)($sources['wb']['title']??'')] as $text) {
    if (preg_match('~\b(?:комплект\w*|набор\w*|пар[аыу]|креп[её]ж\w*|болт\w*|гайк\w*|рычаг\w*|kit|set|pair|lh|rh|left|right)\b|[+&/]|(?<!\d)(?!1\b)\d+\s*шт~iu',$text)) return '';
    if (preg_match_all('~\b(лев\w*|прав\w*|слева|справа|передн\w*|задн\w*)\b~iu',$text,$words)) {
      foreach ($words[1] as $word) if (!in_array(mb_strtolower($word),[$axle,$side],true)) return '';
    }
  }
  $kit=trim((string)($product['kit']??''));
  if ($kit!=='' && $kit!==$contents[0] && !preg_match($single,$kit)) return '';
  // The description builder can also read a labelled package size from an editor's text.
  $description=strip_tags((string)($product['description']??''));
  if (preg_match_all('~Количество\s+в\s+комплекте\s*[:=]\s*(\d+(?:[.,]\d+)?)\s*шт~iu',$description,$counts)) {
    foreach ($counts[1] as $count) if ($count!=='1') return '';
  }
  $site=$product['attrs']??[];
  $groups=[$site,...array_column($sources,'attributes')];
  foreach ($site ? attributes_all() : [] as $a) {
    if (isset($site[$a['code']])) $groups[]=[attr_name($a)=>$site[$a['code']]];
  }
  foreach ($groups as $fields) foreach ($fields as $label=>$raw) {
    $key=avito_attr_key($label);
    $kind=avito_part_attribute_kind($label);
    if (in_array($key,['количество','количествошт','количествовупаковке','количествовупаковкешт','количествопредметоввупаковкешт','quantity'],true)) $kind='Quantity';
    if (in_array($key,['местоустановки','расположение','сторона','side'],true)) $kind='Side';
    if (in_array($key,['комплектация','вкомплекте','составкомплекта'],true)) $kind='Kit';
    if (!in_array($kind,['Quantity','Side','Kit'],true)) continue;
    foreach (mp_fact_values($raw) as $value) {
      if ($kind==='Quantity' && !preg_match($single,$value)) return '';
      if ($kind==='Side' && !in_array(mb_strtolower($value),[$axle,$side,$axle.' '.$side],true)) return '';
      if ($kind==='Kit' && $value!==$contents[0] && !preg_match($single,$value)) return '';
    }
  }
  return $axle.' '.$side;
}

function avito_part_source_attributes(array $product,string $manualTitle=''): array {
  $attrs=[];
  $sources=avito_product_sources($product);
  foreach ($sources as $market=>$facts) foreach ($facts['attributes'] ?? [] as $label=>$raw) {
    $kind = avito_part_attribute_kind($label);
    if (!$kind && $market==='ozon' && preg_match('~^Ozon · характеристика №(85|4389)$~uD',$label,$m)) {
      $kind=$m[1]==='85'?'Brand':'CountryExpedition';
    }
    if (!$kind) continue;
    foreach (mp_fact_values($raw) as $value) $attrs[$kind][$value]=$value;
  }
  if (isset($sources['wb']['attributes']['Комплектация']) && ($side=avito_wb_joint_side($product,$sources,$manualTitle))!=='') {
    $attrs['Side']=[$side=>$side];
    $attrs['wb_joint_side']=$side;
  }
  return $attrs;
}

function avito_part_title(array $p,array $item): string {
  $side=$p['_avito_part_attrs']['wb_joint_side']??'';
  if ($side==='' || trim((string)($item['title']??''))!=='') return avito_title($p,$item);
  [$axle,$position]=explode(' ',$side);
  $name=avito_full_product_name($p);
  if (!preg_match('~\b(?:левая|правая)\b~iu',$name)) {
    $p['_avito_full_name']=preg_replace('~\b'.$axle.'\b~iu',$side,$name,1);
  }
  // Уточняем название до подбора модели и сокращения до лимита Авито.
  return avito_title($p,$item);
}

/** Одно непротиворечивое значение по всем подтверждённым источникам товара. */
function avito_part_source_value(array $product,string $kind): string {
  $candidates=[];
  $attributes = $product['_avito_part_attrs'] ?? avito_part_source_attributes($product);
  foreach ($attributes[$kind] ?? [] as $value) {
    $normalized = match ($kind) {
      'Brand'=>avito_brand($value),
      'CountryExpedition'=>avito_country($value),
      'Quantity'=>preg_match('~^([1-9][0-9]{0,3})\s*(?:шт\.?|штук[аи]?)?$~iuD',$value,$m) ? $m[1].' шт.' : '',
      'Side'=>match(avito_attr_key($value)) {
        'слева','левая','левый','левое','left'=>'левая',
        'справа','правая','правый','правое','right'=>'правая',
        'передняялевая','леваяпередняя','передняяслева','переднийлевый','frontleft'=>'передняя левая',
        'передняяправая','праваяпередняя','передняясправа','переднийправый','frontright'=>'передняя правая',
        'задняялевая','леваязадняя','задняяслева','заднийлевый','rearleft'=>'задняя левая',
        'задняяправая','праваязадняя','задняясправа','заднийправый','rearright'=>'задняя правая',
        default=>'',
      },
      default=>'',
    };
    if ($normalized==='') return '';
    $candidates[$normalized]=true;
    if (count($candidates)>1) return '';
  }
  return (string)(array_key_first($candidates) ?? '');
}
/** Нормализуем только известные разделители номера; слова/несколько номеров не склеиваем. */
function avito_oem_values($raw): array {
  if (is_array($raw)) {
    if (!array_is_list($raw)) return avito_oem_values($raw['value'] ?? $raw['values'] ?? $raw['text'] ?? '');
    $out = []; foreach ($raw as $v) foreach (avito_oem_values($v) as $n) $out[$n] = $n;
    return array_values($out);
  }
  if (!is_string($raw) && !is_int($raw)) return [];
  $raw = html_entity_decode(strip_tags((string)$raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  if (preg_match('~^\s*\[.*\]\s*$~s', $raw)) { $json = json_decode($raw, true); if (is_array($json)) return avito_oem_values($json); }
  $raw = str_replace(["\xC2\xA0", '‑', '–', '—', '−'], [' ', '-', '-', '-', '-'], $raw);
  $out = [];
  foreach (preg_split('~[,;|\r\n]+|\s+/\s+~u', $raw) ?: [] as $v) {
    $v = trim($v, " \t\r\n\"'[]");
    $v = preg_replace('~^(?:[oо][eеэ][mм](?:[ -]?(?:номер|number))?|[oо][eеэ](?:[ -]?номер)?|арт(?:икул)?\.?|№|номер(?: детали)?)[\s:№=#]+~iu', '', $v);
    // В номерах встречаются кириллические омоглифы латиницы, но не кириллические слова.
    $v = strtr(mb_strtoupper(trim($v)), ['А'=>'A','В'=>'B','Е'=>'E','К'=>'K','М'=>'M','Н'=>'H','О'=>'O','Р'=>'P','С'=>'C','Т'=>'T','У'=>'Y','Х'=>'X']);
    if (!preg_match('~^[A-Z0-9][A-Z0-9 .-]*[A-Z0-9]$~D', $v) || !preg_match('~[0-9]~', $v)) continue;
    // Два полноценных номера, разделённых пробелом, не считаем единым номером.
    $chunks = preg_split('~\s+~', $v);
    if (count($chunks) > 1 && count(array_filter($chunks, fn($x) => preg_match('~^[A-Z]{3,}$~D', $x)))) continue;
    if (count($chunks) > 1 && count(array_filter($chunks, fn($x) => strlen($x) >= 5 && preg_match('~\d~', $x))) > 1) continue;
    $v = preg_replace('~[ .]+~', '', $v);
    if (!preg_match('~^[A-Z0-9][A-Z0-9-]{1,48}[A-Z0-9]$~D', $v) || preg_match('~^0+$~D', $v)) continue;
    $out[$v] = $v;
  }
  return array_values($out);
}
/**
 * В одном ответе Маркета могут одновременно присутствовать «OEM номер» из
 * параметров товара и «OEM-номер» из другой группы. Различаем их по значениям,
 * не по пробелу. Копия альтернативного артикула или партномера не подтверждает OE.
 */
function avito_market_numbers(array $attrs,string $sku,string $title): array {
  $found=[1=>[],2=>[]];
  $alternatives=$seen=$dimensions=[];
  $invalid=$invalidPart=false;
  $hasOem=$multiple=false;
  foreach ($attrs as $name=>$raw) {
    $kind=avito_oem_kind((string)$name);
    if (!$kind) {
      if (preg_match('~^(?:альтернативн|аналог|кросс|crossreference)~u',avito_attr_key((string)$name))) {
        foreach (avito_oem_values($raw) as $v) $alternatives[str_replace('-','',$v)]=true;
      }
      continue;
    }
    if ($kind===1) $hasOem=true;
    $unique=[];
    foreach (mp_fact_values($raw) as $field) {
      foreach (preg_split('~[,;|\r\n]+|\s+/\s+~u',$field,-1,PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
        if (trim($token)==='') continue;
        $numbers=avito_oem_values($token);
        if (count($numbers)!==1) {
          if ($kind===1) $invalid=true;
          else $invalidPart=true;
        }
        foreach ($numbers as $v) {
          $seen[$v]=$unique[$v]=true;
          $found[$kind][$v]=$name;
        }
      }
    }
    if ($kind===1 && count($unique)>1) $multiple=true;
  }
  $allowed=[1=>[],2=>[]];
  if (!$seen && !$invalid && !$invalidPart) return [$allowed,[],''];
  if (preg_match_all('~(?<!\d)(\d{1,4})\s*[xх×*]\s*(\d{1,4})\s*мм\b~iu',$title,$sizes,PREG_SET_ORDER)) {
    foreach ($sizes as $size) $dimensions[$size[1].$size[2]]=true;
  }
  $reject=$secondary='';
  $parts=[];
  foreach ($found[2] as $v=>$name) $parts[str_replace('-','',(string)$v)]=true;
  $seller=mb_strtoupper(trim($sku));
  foreach ($found as $kind=>$group) foreach ($group as $v=>$name) {
    $plain=str_replace('-','',(string)$v);
    if (isset($dimensions[preg_replace('~^[A-Z]{0,4}~','',$plain)])) {
      $reject='Партномер Яндекса повторяет размер детали. Сверьте OEM по маркировке.';
    } elseif (isset($alternatives[$plain])) {
      $reject='В поле Яндекса указан артикул аналога. Нужен оригинальный номер детали.';
    } elseif ($kind===1 && isset($parts[$plain])) {
      $secondary='Поле OEM в Яндексе повторяет партномер производителя.';
    } elseif ($seller!=='' && ($plain===str_replace('-','',$seller)
        || ($kind===2 && preg_match('~(?:^|[-_+/])'.preg_quote((string)$v,'~').'(?:$|[-_+/])~D',$seller)))) {
      $secondary='Номер из Яндекса совпал с артикулом продавца или его частью.';
    } else $allowed[$kind][$v]=$name;
  }
  $reject=$reject ?: $secondary;
  if ($multiple || $invalid || count($allowed[1])>1) {
    $reject=$invalid ? 'Проверьте формат OEM в Яндексе. Авито принимает цифры, латиницу и дефис.' :
      'В Яндексе несколько вариантов OEM. Укажите в карточке один номер с детали или упаковки.';
    $allowed[1]=[];
  }
  if ($invalidPart || count($allowed[2])>1 || ($hasOem && !$allowed[1])) {
    $allowed[2]=[];
    $reject=$reject ?: 'Проверьте партномер в Яндексе. Нужен один номер в формате Авито.';
  }
  return [$allowed,$seen,($allowed[1] || $allowed[2]) ? '' : $reject];
}

function avito_oem_info(array $p, ?array $s = null): array {
  $s ??= avito_settings();
  static $fields = null;
  if ($fields === null) { $fields = []; foreach (attributes_all() as $a) { $kind = avito_oem_kind(attr_name($a)); if ($kind) $fields[$a['code']] = [$kind, attr_name($a)]; } }
  $groups = [1 => [], 2 => []];
  $add = function ($value, string $source, int $kind) use (&$groups) {
    foreach (avito_oem_values($value) as $v) if (!isset($groups[$kind][$v])) $groups[$kind][$v] = $source;
  };
  $add($p['oem'] ?? '', 'OEM в карточке товара', 1);
  $explicitOem = $groups[1];
  foreach ($p['attrs'] ?? [] as $code => $value) if (isset($fields[$code])) $add($value, 'Характеристика: ' . $fields[$code][1], $fields[$code][0]);
  $localFields = $groups[1];
  // Источник импортированного номера иногда — строка описания, а не поле products.oem.
  foreach (['description', 'short'] as $field) {
    $plain = html_entity_decode(strip_tags(preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', "\n", (string)($p[$field] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    foreach (preg_split('~\R~u', $plain) ?: [] as $line) {
      if (!preg_match('~^\s*[-*•]?\s*\*{0,2}([^:：=]{2,100})[:：=]\s*(.{1,300})$~u', trim($line), $m)) continue;
      if ($kind = mp_description_oem_kind(trim($m[1], " *"),$m[2])) $add($m[2], 'Подписанная строка карточки: ' . trim($m[1], " *"), $kind);
    }
  }
  $local = $groups;
  $groups = [1 => [], 2 => []];
  $wbExplicit = [];
  $originals = $explicitOem;
  $note='';
  foreach (avito_product_sources($p) as $source => $facts) {
    $attrs=$facts['attributes']??[];
    if ($source==='wb') {
      foreach ($facts['wb_oem_fields']??[] as $label=>$values) {
        if (avito_oem_kind($label)!==1) continue;
        $add($values, 'Данные Wildberries: '.$label, 1);
      }
      $wbExplicit = $groups[1];
      if ($wbExplicit) $originals = $wbExplicit;
    }
    if ($source==='ymarket') {
      [$selected,$seen,$message]=avito_market_numbers($attrs,(string)(($facts['offer_code']??'') ?: ($p['sku']??'')),(string)($p['name']??''));
      // Не возвращаем через резерв из product_attrs копию уже отклонённого поля.
      foreach ([1,2] as $kind) {
        $local[$kind]=($kind===1 ? $explicitOem : []) + array_diff_key($local[$kind],$seen);
        foreach ($selected[$kind] as $v=>$label) $groups[$kind][$v]??='Данные '.mp_source_label($source).': '.$label;
      }
      if ($message!=='') $note=$message;
      continue;
    }
    foreach ($attrs as $label=>$values) {
      if (!($kind=avito_oem_kind($label))) continue;
      $add($values, 'Данные ' . mp_source_label($source) . ': ' . $label, $kind);
      if (!$groups[$kind] && preg_match('~[a-z0-9]/[a-z0-9]~i',implode(' ',mp_fact_values($values)))) {
        $note='В номере из '.mp_source_label($source).' есть знак «/». Сверьте формат по каталогу производителя. Авито принимает цифры, латиницу и дефис.';
      }
    }
    // Сохраняем список одного источника. Следующие площадки могут содержать
    // устаревшие копии, которые нужны только для сверки в админке.
    if (!$originals) $originals = $groups[1];
  }
  // У Яндекса свой отбор выше. Не дополняем местные поля строками описания.
  if (!$originals) $originals = $groups[1] ?: array_intersect_key($localFields, $local[1]);
  foreach ([1, 2] as $kind) {
    if ($kind === 1 && $wbExplicit) $groups[$kind] += $local[$kind];
    elseif ($kind === 1 && $explicitOem) $groups[$kind] = $local[$kind] + $groups[$kind];
    elseif (!$groups[$kind]) $groups[$kind] = $local[$kind];
  }
  // В исходном наполнении партномер производителя был записан вместе с аналогами.
  // Используем исходник только если SKU, название и бренд совпадают, и только если в текущей карточке нет номера.
  if (!$groups[1] && !$groups[2] && $note==='') {
    static $seed = null;
    if ($seed === null) {
      $data = json_decode((string)@file_get_contents(dirname(__DIR__) . '/seed/ozon.json'), true);
      $seed = array_column($data['products'] ?? [], null, 'sku');
    }
    $original = $seed[(string)($p['sku'] ?? '')] ?? null;
    $brand = $original && !empty($p['brand_id']) ? trim((string)(product_brand($p)['name'] ?? '')) : '';
    if ($original && $brand !== '' && avito_norm($brand) === avito_norm((string)$original['brand']) && avito_attr_key((string)$p['name']) === avito_attr_key((string)$original['name'])) {
      $add($original['oem'] ?? '', 'Исходная карточка Ozon: OEM', 1);
      $add($original['partnumber'] ?? '', 'Исходная карточка Ozon: партномер производителя', 2);
    }
  }
  // Старые режимы «Артикул» и «Не передавать» не отключают автоматический поиск.
  // Никакого автоматического подставления складского артикула вместо OEM.
  $candidates = $groups[1] + $groups[2];
  $value = (string)(array_key_first($candidates) ?? '');
  // В поле OriginalOEM допустим один номер. В описании перечисляем все
  // подтверждённые оригиналы, отдельно от партномеров и прочих кандидатов.
  $originals = array_map('strval', array_keys($originals ?: $groups[1]));
  return ['value' => $value, 'original' => $originals[0] ?? '', 'originals' => $originals,
    'part' => (string)(array_key_first($groups[2]) ?? ''),
    'source' => $value !== '' ? $candidates[$value] : ($note ?: 'Не найден подтверждённый номер'),
    'candidates' => array_keys($candidates)];
}
function avito_oem(array $p): string { return avito_oem_info($p)['value']; }

/** Только факты о конкретной детали. Исходные SEO-тексты и общие шаблоны не передаются. */
function avito_fact_text(string $v, int $max = 100): string {
  $v = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $v = strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~isu', '', $v));
  $v = preg_replace('~https?://\S+|www\.\S+~iu', '', $v);
  $v = preg_split('~(?:[\r\n|;#]|(?:ключевые\s+слова|поисковые\s+запросы|теги\s*:|хештеги\s*:|для\s+поиска\s*:))~iu', $v, 2)[0];
  $v = trim(preg_replace('~[\s\p{C}]+~u', ' ', $v));
  if (substr_count($v, ',') >= 2) $v = trim(explode(',', $v, 2)[0]);
  return mb_strlen($v) <= $max ? $v : rtrim(mb_substr($v, 0, $max), ' ,.;:-');
}
/** Сохраняем авторский текст, удаляя только явно рискованные для Авито фрагменты.
 * Не меняет карточку в базе. Не пытается угадать семантическую релевантность текста. */
function avito_clean_card_description(string $raw): array {
  $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $raw = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~isu', '', $raw);
  $raw = preg_replace('~<li\b[^>]*>~iu', "\n• ", $raw);
  $raw = preg_replace('~<(?:br\b[^>]*|/?(?:p|div|ul|ol|li|h[1-6])\b[^>]*)>~iu', "\n", $raw);
  $raw = strip_tags($raw);
  $raw = str_replace(["\xC2\xA0", "\r\n", "\r"], [' ', "\n", "\n"], $raw);
  $raw = preg_replace('~[^\P{C}\n\t]~u', '', $raw);
  $out=[]; $removed=0; $skip=false; $skippedBody=false; $seen=[];
  foreach (explode("\n", $raw) as $line) {
    $line=trim(preg_replace('~[\t ]+~u', ' ', $line));
    if ($line==='') { if ($skippedBody) { $skip=false; $skippedBody=false; } $out[]=''; continue; }
    $probe=trim($line, " *-•\t");
    // Явные SEO-блоки и списки совместимости передаются не текстом, а структурой.
    if (preg_match('~^(?:ключевые\s+слова|поисковые\s+(?:запросы|слова|фразы)|теги|х[эе]штеги|для\s+поиска|seo(?:\s*[- ]?\s*(?:текст|слова))?)\s*(?:[:：=]|$)~iu', $probe)) { $skip=true; $skippedBody=false; $removed++; continue; }
    if (preg_match('~^(?:совместимость(?:\s+с\s+автомобилями)?|совместимые\s+(?:автомобили|модели|марки)|марки\s+авто(?:мобилей)?|список\s+(?:марок|автомобилей|моделей)|применяемость|подходит\s+для\s+(?:автомобилей|марок|моделей))\s*(?:[:：=]|$)~iu', $probe)) { $skip=true; $skippedBody=false; $removed++; continue; }
    if ($skip && preg_match('~^(?:характеристики|технические\s+характеристики|комплектация|преимущества|материал|размеры|длина|ширина|высота|усилие|диаметр|производитель|бренд|артикул|номер\s+детали|oem|состояние|страна\s+производства|описание|назначение)\s*(?:[:：=]|$)~iu', $probe)) $skip=false;
    if ($skip) { $skippedBody=true; $removed++; continue; }
    // Встроенные SEO-хвосты, внешние контакты и ссылки.
    $clean=preg_split('~\b(?:ключевые\s+слова|поисковые\s+(?:запросы|фразы)|х[эе]штеги|теги\s+для\s+поиска|для\s+поиска)\s*[:：=]~iu', $line, 2)[0];
    if (preg_match('~(?:https?://|www\.|(?:t\.me|wa\.me|vk\.com|vk\.ru|avto-m\.pro)/?|\b[\w.%+\-]+@[\w.\-]+\.[a-zа-я]{2,}\b|(?<!\w)@[\w.]{3,}|(?:\+7|8)[\s(.-]*\d{3}[\s).-]*\d{3}[\s.-]*\d{2}[\s.-]*\d{2}(?!\d)|\b(?:whatsapp|telegram|телеграм|ватсап|вайбер|viber)\b)~iu', $clean)) { $removed++; continue; }
    if (preg_match('~^(?:телефон|тел\.?|контакты|номер\s+телефона|сайт|ссылка\s+на\s+(?:товар|магазин)|электронная\s+почта|e-?mail)\s*[:：=]~iu', $probe)) { $removed++; continue; }
    $clean=trim(preg_replace('~(?<!\w)#[\p{L}\p{N}_]+~u','',$clean));
    if ($clean!==$line) $removed++;
    if ($clean==='') continue;
    $key=mb_strtolower($clean); if (isset($seen[$key])) { $removed++; continue; } $seen[$key]=true;
    $out[]=$clean;
  }
  $text=trim(preg_replace('~\n{3,}~', "\n\n", implode("\n",$out)));
  return ['text'=>$text,'removed'=>$removed];
}
function avito_description_info(array $p): array {
  // The storefront remains untouched; the feed uses only verifiable product facts.
  $raw=(string)($p['description']??''); if(trim($raw)==='') $raw=(string)($p['short']??'');
  // Shared descriptions for variants are common. Cache only pure text processing
  // within this request, never a product decision or a rendered listing.
  static $cleaned=[];
  if (count($cleaned)>=64) $cleaned=[];
  $plain=strlen($raw)<=16384 ? ($cleaned[$raw]??=avito_clean_card_description($raw)) : avito_clean_card_description($raw);
  return ['text'=>$plain['text'],'source'=>'Назначение детали, данные карточки и рекомендации по подбору','removed'=>$plain['removed']];
}
function avito_description_cta(array $s): string {
  $method=$s['contact_method']??'';
  return match ($method) {
    'По телефону' => 'Нужна помощь с подбором? Позвоните через Авито — уточним совместимость, наличие и комплектацию.',
    'В сообщениях' => 'Нужна помощь с подбором? Напишите нам в сообщения Авито — уточним совместимость, наличие и комплектацию.',
    default => 'Нужна помощь с подбором? Напишите нам в сообщения Авито или позвоните — уточним совместимость, наличие и комплектацию.',
  };
}
/** Исходное написание для поиска и копирования в объявлении.
 * Никаких ссылок, контактов или произвольного многострочного текста. */
function avito_description_sku(array $p): string {
  $sku=trim((string)($p['sku']??''));
  if (!preg_match('~^(?=.*[a-zа-яё0-9])[a-zа-яё0-9 .+/_!\\\\-]{1,100}$~iuD',$sku)
    || preg_match('~(?:\b(?:обнулить|удалить|отключить)\b|www\.|(?:\.(?:ru|рф|su|com|net|org|pro|me|io|shop|online|рб|by|kz|site|cc|link|click|app|store))(?:[/ ]|$)|^[78](?:[ -]*\d){10}$)~iu',$sku)) return '';
  return 'Артикул: '.$sku;
}

/** Учитываем лимит категории, не разрезая номер посередине. */
function avito_description_oem(array $originals,int $max = AVITO_DESC_MAX): string {
  $numbers = [];
  $length = 0;
  foreach ($originals as $number) {
    if (!preg_match('~^[A-Z0-9-]{3,50}$~D',$number) || preg_match('~^[78](?:-*[0-9]){10}$~D',$number)) continue;
    $length += strlen($number) + ($numbers ? 2 : 0);
    $label = $numbers ? 'Номера OEM: ' : 'Номер OEM: ';
    if (mb_strlen($label) + $length > $max) break;
    $numbers[] = $number;
  }
  if (!$numbers) return '';
  return (count($numbers)>1 ? 'Номера OEM: ' : 'Номер OEM: ').implode(', ',$numbers);
}

/** Keep a single, unambiguous application. Do not expand a production range,
 * guess a trim or convert an exclusion into compatibility. */
function avito_description_fitment(array $p,string $name): string {
  $label=avito_product_vehicle($p);
  if ($label==='' || mb_strlen($label)>80 || !avito_vehicle_label_matches($name,$label)
      || preg_match('~(?:\d[ ().-]*){7,}|\.[a-zа-я]{2,}\b|\b(?:sale|акция|цена|звоните|скидка|телефон|whatsapp|telegram|телеграм|viber)\b~iu',$label)) return '';
  $versions=[];
  foreach ($p['compat']??[] as $entry) {
    if (!empty($entry['inferred']) && empty($entry['marketplace_compat'])) continue;
    $make=trim((string)($entry['make_name']??''));
    $model=trim((string)($entry['model_name']??''));
    $full=mb_stripos($model,$make.' ')===0 ? $model : $make.' '.$model;
    if (avito_norm($full)!==avito_norm($label)) continue;
    $parts=[];
    $from=(int)($entry['year_from']??0); $to=(int)($entry['year_to']??0);
    if ($from>=1900 && $to>=$from && $to<=(int)date('Y')+1)
      $parts[]=$from===$to ? "$from г." : "{$from}–{$to} гг.";
    $bodies=$entry['bodies']??[];
    if (!is_array($bodies)) $bodies=list_split($bodies);
    if (count($bodies)===1 && preg_match('~^(?:хэтчбек|универсал|седан|купе|кабриолет|лифтбек|пикап|фургон|минивэн|родстер|кроссовер|внедорожник)$~iuD',trim((string)reset($bodies)))) {
      $body=mb_strtolower(trim((string)reset($bodies)));
      if (mb_stripos($name,$body)===false) $parts[]=$body;
    }
    if ($parts) $versions[implode(', ',$parts)]=true;
  }
  if (count($versions)===1) return 'Применимость: '.$label.', '.array_key_first($versions);
  return str_contains(avito_norm($name),avito_norm($label)) ? '' : 'Применимость: '.$label;
}

/** Keep the article and complete data blocks when a category uses a smaller
 * description field. A limit shorter than the required header must surface
 * in schema validation rather than silently cutting off the identifying SKU. */
function avito_description_limit(string $text,int $max): string {
  if (mb_strlen($text)<=$max) return $text;
  // Keep complete identifiers, then fit whole sections in their original order.
  if (str_starts_with($text,'🛠️ ') && preg_match(AVITO_DESCRIPTION_SKU_LINE,$text,$sku)) {
    $blocks=explode("\n\n",$text);
    $id=trim($sku[0]);
    $first=explode('. ',explode(' — ',$blocks[0],2)[0],2)[0];
    $title=mb_strlen($first."\n".$id)<=$max?$first:'';
    $head=$title!==''?$title."\n":'';
    if (preg_match('~^🔧 Оригинальн(?:ый номер|ые номера) \(OEM\): (.+)$~mu',$text,$m)) {
      $numbers=[];
      foreach (explode(', ',$m[1]) as $number) {
        $numbers[]=$number;
        $line=trim($sku[0])."\n".avito_originals_line($numbers);
        if (mb_strlen($head.$line)>$max) break;
        $id=$line;
      }
    }
    if ($title==='') return $id;
    $keep=[0=>$title];
    if (mb_strlen($title."\n\n".$id)>$max) return $head.$id;
    foreach ($blocks as $index=>$block) if (str_starts_with($block,trim($sku[0]))) $keep[$index]=$id;
    if (count($keep)===1) return $head.$id;
    foreach ($blocks as $index=>$block) {
      if (isset($keep[$index]) && $index!==0) continue;
      $try=[$index=>$block]+$keep;
      if (mb_strlen(implode("\n\n",$try))<=$max) $keep=$try;
    }
    ksort($keep);
    return implode("\n\n",$keep);
  }
  // Keep the new structured identification block intact under short category limits.
  if (str_contains($text,'📌 Совместимость:') && preg_match(AVITO_DESCRIPTION_SKU_LINE,$text,$sku)) {
    $title=explode('. ',explode("\n",$text)[0],2)[0];
    $result=$title."\n".rtrim($sku[0]);
    if (mb_strlen($result)>$max) $result=trim($sku[0]);
    if (preg_match('~^Номер[^\n]*\(OEM\): (.+)\.$~mu',$text,$match)) {
      $numbers=[];$line='';
      foreach (explode(', ',$match[1]) as $number) {
        $numbers[]=$number;
        $next=(count($numbers)>1?'Номера оригинальных запчастей':'Номер оригинальной запчасти').' (OEM): '.implode(', ',$numbers).'.';
        if (mb_strlen($result."\n".$next)>$max) break;
        $line=$next;
      }
      if ($line!=='') $result.="\n".$line;
    }
    foreach (array_slice(explode("\n\n",$text),1) as $block)
      if (!preg_match('~^(?:Артикул|Номер|- ✅)|:$~u',$block) && mb_strlen($result."\n\n".$block)<=$max) $result.="\n\n".$block;
    return $result;
  }
  // In a long narrative the identification block follows fitment. Reserve
  // its space first when the category has a smaller description field.
  if (preg_match('~\n\n(Артикул: [^\n]+(?:\nНомер(?:а)? OEM: [^\n]+)?)~u',$text,$codes)) {
    $text=str_replace($codes[0],'',$text);
    [$intro,$tail]=array_pad(explode("\n\n",$text,2),2,'');
    if (mb_strlen($intro."\n".$codes[1])>$max)
      $intro=explode('. ',$intro,2)[0];
    $text=$intro."\n".$codes[1]."\n\n".$tail;
  }
  $blocks=explode("\n\n",$text);
  $header=explode("\n",array_shift($blocks));
  $result=array_shift($header);
  foreach ($header as $line) {
    if (str_starts_with($line,'Номера OEM: ')) {
      $line=avito_description_oem(explode(', ',substr($line,strlen('Номера OEM: '))),$max-mb_strlen($result)-1);
      if ($line==='') break;
    }
    if (!str_starts_with($line,'Артикул: ') && mb_strlen($result."\n".$line)>$max) break;
    $result.="\n".$line;
  }
  foreach ($blocks as $block)
    if (mb_strlen($result."\n\n".$block)<=$max) $result.="\n\n".$block;
  return $result;
}

/** Equivalent technical labels from WB, Ozon and local attributes share
 * the same validators. Cache only label parsing, never seller values. */
function avito_description_field(string $name,string $unit=''): array {
  static $cache=[];
  $key=$name."\0".$unit;
  if (isset($cache[$key])) return $cache[$key];
  if (count($cache)>=2048) $cache=[];
  static $patterns = [
    'Длина' => '~^(?:длина(?:упора|изделия|предмета|детали)?)(?:мм|см)?$~uD', 'Ход штока' => '~^ходштока(?:мм|см)?$~uD',
    'Усилие' => '~^(?:усилие|сила|выталкивающаясила|усилиевыталкивания|подъемнаясила|жесткостьамортизаторов)(?:н|n)?$~uD',
    'Диаметр корпуса' => '~^диаметркорпуса(?:мм|см)?$~uD', 'Диаметр штока' => '~^диаметрштока(?:мм|см)?$~uD',
    'Диаметр' => '~^диаметр(?:мм|см)?$~uD', 'Наружный диаметр' => '~^(?:наружныйдиаметр|внешнийдиаметр|диаметрвнешний|диаметрнаружный)(?:мм|см)?$~uD', 'Внутренний диаметр' => '~^внутреннийдиаметр(?:мм|см)?$~uD',
    'Ширина' => '~^ширина(?:изделия|предмета|детали)?(?:мм|см)?$~uD', 'Высота' => '~^высота(?:изделия|предмета|детали)?(?:мм|см)?$~uD',
    'Объём' => '~^объем(?:бачка|изделия)?(?:л|мл)?$~uD', 'Количество в комплекте' => '~^количество(?:предметов)?(?:в(?:комплекте|упаковке|наборе))?(?:шт)?$~uD',
    'Толщина диска' => '~^толщина(?:тормозного)?диска(?:мм)?$~uD', 'Толщина' => '~^толщина(?:мм|см)?$~uD',
    'Минимальная толщина' => '~^(?:минимальнаятолщина(?:диска)?|минтолщина)(?:мм)?$~uD',
    'Наружный диаметр диска' => '~^(?:наружныйдиаметр(?:тормозного)?диска|диаметр(?:тормозного)?диска)(?:мм)?$~uD',
    'Диаметр центрирования' => '~^(?:диаметрцентрирования|диаметрцентральногоотверстия|диаметрступичногоотверстия|dia)(?:мм)?$~uD',
    'Количество отверстий' => '~^(?:количество(?:крепежных|крепежныхболтовых|болтовых)?отверстий|числоотверстий)(?:шт)?$~uD',
    'Диаметр расположения отверстий' => '~^(?:диаметррасположения(?:крепежных|болтовых)?отверстий|диаметррасположенияотверстийподболты|pcd)(?:мм)?$~uD',
    'Высота диска' => '~^высота(?:тормозного)?диска(?:мм)?$~uD',
    'Диаметр обода' => '~^(?:диаметр(?:колесного)?обода|посадочныйдиаметр)(?:дюйм(?:ов)?)?$~uD',
    'Ширина обода' => '~^ширинаобода(?:дюйм(?:ов)?)?$~uD',
    'Вылет' => '~^(?:вылет(?:диска|колеса)?|et)(?:мм)?$~uD',
    'Тип тормозного диска' => '~^типтормозногодиска$~uD',
    'Материал' => '~^материал(?:изделия|товара)?$~uD', 'Сторона установки' => '~^(?:сторонаустановки|сторона|расположение(?:ступицы|тормозногодиска)?|местоустановки)$~uD',
    'Диаметр фланца'=>'~^диаметрфланца(?:мм|см)?$~uD',
    'Количество контактов'=>'~^количествоконтактов(?:шт)?$~uD',
    'Количество зубцов'=>'~^количество(?:зубцов|зубьев)(?:шт)?$~uD',
    'Наружные шлицы'=>'~^наружныешлицы$~uD','Внутренние шлицы'=>'~^внутренниешлицы$~uD',
    'Напряжение'=>'~^(?:номинальное)?напряжение[вv]?$~uD',
    'Резьба'=>'~^(?:диаметришагрезьбы|резьба)$~uD',
    'Наружная резьба'=>'~^наружнаярезьба$~uD','Внутренняя резьба'=>'~^внутренняярезьба$~uD',
    'Тип фильтра'=>'~^(?:тип|вид)фильтра$~uD',
    'Мощность'=>'~^(?:номинальная)?мощность(?:к?вт|k?w)?$~uD',
    'Сила тока'=>'~^(?:номинальныйток|силатока)(?:а|a)?$~uD',
    'Давление'=>'~^(?:рабочее)?давление(?:бар|bar|кпа|мпа)?$~uD',
    'Ёмкость'=>'~^(?:номинальная)?емкость(?:аккумулятора)?(?:ач|ah)?$~uD',
    'Сопротивление'=>'~^сопротивление(?:ом)?$~uD',
    'Температура открытия'=>'~^температура(?:начала)?открытия(?:термостата)?[сc]?$~uD',
  ];
  $k=avito_attr_key($name);
  foreach ($patterns as $label=>$re) if (preg_match($re,$k)) {
    if ($unit==='' && preg_match('~(?:[\s,(/]|^)(мм|см|мл|л|Н|N|В|V|к?Вт|k?W|А|A|бар|bar|кПа|МПа|Ач|Ah|Ом|шт\.?|дюйм(?:ов|а)?|°[СC])[)]?\s*$~iu',$name,$m)) $unit=$m[1];
    return $cache[$key]=[$label,$unit];
  }
  return $cache[$key]=[];
}

/** No free-form seller text, marketing, links or package dimensions. */
function avito_description_value(string $label,string $unit,string $v): string {
  $v=trim($v);
  if ($label==='Материал')
    return preg_match('~^(?:сталь|нержавеющая сталь|алюминий|металл|пластик|резина|силикон|латунь|чугун|полимер|полиуретан|полипропилен|абс-пластик|ABS-пластик|нейлон|полиамид|поликарбонат|фильтровальная бумага|сплав|полимерный материал|фрикционный материал|хромированная сталь|никелированная сталь)$~iuD',$v) ? $v : '';
  if ($label==='Тип тормозного диска')
    return preg_match('~^(?:вентилируемый|невентилируемый|перфорированный|сплошной)$~iuD',$v) ? $v : '';
  if ($label==='Тип фильтра')
    return preg_match('~^(?:угольный|противопылевой|салонный|воздушный|масляный|топливный|панельный|картридж|вставка|фильтрующий элемент)$~iuD',$v) ? $v : '';
  if ($label==='Сторона установки')
    return preg_match('~^(?:лев(?:ый|ая|ое)|прав(?:ый|ая|ое)|передн(?:ий|яя|ее)|задн(?:ий|яя|ее)|слева|справа|спереди|сзади)(?:\s+(?:лев(?:ый|ая|ое)|прав(?:ый|ая|ое)|передн(?:ий|яя|ее)|задн(?:ий|яя|ее)|ось))?$~iuD',$v) ? $v : '';
  if (mb_stripos($label,'резьба')!==false)
    return preg_match('~^[MМ]([1-9]\d{0,2})\h*[xх×]\h*([0-9](?:[.,]\d{1,3})?)(?:\h*мм)?$~iuD',$v,$m) ? 'М'.$m[1].'×'.str_replace('.',',',$m[2]) : '';
  if (!preg_match('~^(-?\d{1,5}(?:[.,]\d{1,3})?)\s*(мм|см|м|л|мл|н|N|В|V|к?Вт|k?W|А|A|бар|bar|кПа|МПа|Ач|Ah|Ом|шт\.?|дюйм(?:ов|а)?|"|°[СC])?$~iuD',$v,$m)) return '';
  $unit=$m[2]??$unit;
  if ($label!=='Вылет' && (float)str_replace(',','.',$m[1])<=0) return '';
  $valid=match($label) {
    'Усилие'=>'~^[НN]$~iuD',
    'Объём'=>'~^м?л$~iuD',
    'Температура открытия'=>'~^°[СC]$~iuD',
    'Напряжение'=>'~^[ВV]$~iuD',
    'Мощность'=>'~^(?:к?Вт|k?W)$~iuD',
    'Сила тока'=>'~^[АA]$~iuD',
    'Давление'=>'~^(?:бар|bar|кПа|МПа)$~iuD',
    'Ёмкость'=>'~^(?:Ач|Ah)$~iuD',
    'Сопротивление'=>'~^Ом$~iuD',
    'Количество отверстий','Количество в комплекте','Количество контактов','Количество зубцов','Наружные шлицы','Внутренние шлицы'=>'~^(?:шт\.?)?$~iuD',
    'Диаметр обода','Ширина обода'=>'~^(?:дюйм(?:ов|а)?|")$~iuD',
    default=>'~^(?:мм|см|м)$~iuD',
  };
  if (!preg_match($valid,$unit)) return '';
  if (str_starts_with($label,'Количество') || str_ends_with($label,'шлицы')) {
    if (!ctype_digit($m[1])) return '';
    return $m[1].($label==='Количество в комплекте'?' шт.':'');
  }
  return $m[1].' '.$unit;
}

/** A field belongs to the first active source supplying it. Conflicting
 * values on that source must not be silently resolved by another shop. */
function avito_description_parameters(array $p,array $sources,string $text): array {
  static $siteFields=null;
  if ($siteFields===null) {
    $siteFields=[];
    foreach (attributes_all() as $a)
      $siteFields[$a['code']]=[attr_name($a),(string)($a['unit']??'')];
  }
  $tech=[];
  $groups=[];
  foreach (['wb','ozon'] as $market) if (isset($sources[$market]['attributes'])) $groups[$market]=$sources[$market]['attributes'];
  $groups['site']=$p['attrs']??[];
  if (isset($sources['ymarket']['attributes'])) $groups['ymarket']=$sources['ymarket']['attributes'];
  foreach ($groups as $market=>$attrs) {
    $values=[];
    foreach ($attrs as $code=>$raw) {
      [$name,$unit]=$market==='site' ? ($siteFields[$code]??[$code,'']) : [$code,''];
      $definition=avito_description_field((string)$name,$unit);
      if (!$definition) continue;
      [$label,$unit]=$definition;
      if (isset($tech[$label])) continue;
      foreach (mp_fact_values($raw) as $v) {
        $clean=avito_description_value($label,$unit,$v);
        if ($clean!=='') $values[$label][mb_strtolower($clean)]=$clean;
      }
    }
    foreach ($values as $label=>$group) {
      $tech[$label]=count($group)===1 ? reset($group) : '';
      if ($label==='Материал' && count($group)<=3) $tech[$label]=implode(', ',array_keys($group));
    }
  }
  if (!isset($tech['Количество в комплекте']) && preg_match('~^([1-9]\d{0,3})\s*(?:шт\.?|штук[аи]?)$~iuD',trim((string)($p['kit']??'')),$m))
    $tech['Количество в комплекте']=$m[1].' шт.';
  // Only isolated, labelled values. Keep decimal separators and units intact.
  $values=[];
  foreach (preg_split('~\R|;\h*|[,.]\h+(?=[а-яёa-zØ])~iu',$text)?:[] as $line) {
    if (!preg_match('~^\h*[-•*]?\h*([а-яёa-zØ ,()°]{2,42})\h*[:=–—-]\h*(.{1,50})$~iuD',$line,$m)) continue;
    $definition=avito_description_field(str_replace('Ø','Диаметр',trim($m[1])));
    if (!$definition) continue;
    [$label,$unit]=$definition;
    if (isset($tech[$label])) continue;
    $clean=avito_description_value($label,$unit,rtrim($m[2],'.'));
    if ($clean!=='') $values[$label][mb_strtolower($clean)]=$clean;
  }
  foreach ($values as $label=>$group) if (count($group)===1) $tech[$label]=reset($group);
  foreach (['Side'=>'Сторона установки','Quantity'=>'Количество в комплекте'] as $kind=>$label) {
    if (empty($p['_avito_part_attrs'][$kind])) continue;
    if ($kind==='Quantity' && isset($tech[$label])) continue;
    $value=avito_part_source_value($p,$kind);
    if ($value!=='') $tech[$label]=$value;
  }
  return array_filter($tech,'strlen');
}

/** Перечисляем только явно указанные комплектующие. Количество фильтров
 * не обязано совпадать с количеством деталей (например, вместе с прокладкой). */
function avito_description_kit(array $sources): array {
  $components=[];
  foreach ($sources as $source) {
    foreach ($source['attributes']??[] as $key=>$raw)
      if (in_array(avito_attr_key((string)$key),['комплектация','составкомплекта','составнабора'],true))
        $components=array_merge($components,mp_fact_values($raw));
    if ($components) break;
  }
  if (count($components)===1) $components=preg_split('~\R|[;,]\h*~u',trim($components[0]),14,PREG_SPLIT_NO_EMPTY);
  if (count($components)<2 || count($components)>12) return [];
  $items=[];
  foreach ($components as $line) {
    // Do not emit a partial kit if an item, its count or a conflicting value is unclear.
    if (!preg_match('~^([а-яё ]{3,54}?)\h*[-–—:]\h*([1-9]\d{0,2})\h*шт\.?$~iuD',$line,$m)) return [];
    $part=mb_strtolower(trim($m[1]));
    if (in_array($part,['салонный фильтр угольный','угольный салонный фильтр','фильтр салонный угольный'],true))
      $part='салонный фильтр угольный';
    // Counted, short component names can come from a new product family.
    // Reject the entire list on an unsafe or ambiguous entry.
    if (!preg_match('~^[а-яё]{2,24}(?: [а-яё]{1,24}){0,4}$~uD',$part)
        || preg_match('~скид|цен[аыу]|подар|бесплат|выгод|акци|лучш|распрод|продаж|зака[зж]|контакт|пишите|достав|телефон|звон|гарант|магазин|сайт|ссылк|промо|реклам|ватсап|телеграм|подпис|внимани|покуп|рубл|бонус|сертификат|отзыв|продав|завтра|сегодня|оплат|\b(?:без|нет|или|не|до|от|кроме|для)\b~u',$part)) return [];
    $part=preg_replace('~^стойки стабилизатора (передняя|задняя|правая|левая)~u','стойка стабилизатора $1',$part);
    $part=match($part) {
      'фильтр воздушный'=>'Воздушный фильтр','фильтр масляный'=>'Масляный фильтр',
      'фильтр салонный'=>'Салонный фильтр','фильтр топливный'=>'Топливный фильтр',
      'фильтр акпп'=>'Фильтр АКПП','пробка сливная'=>'Сливная пробка',
      'прокладка поддона акпп'=>'Прокладка поддона АКПП','ремень грм'=>'Ремень ГРМ','пыльник шруса'=>'Пыльник ШРУСа',
      default=>str_replace('Шрус','ШРУС',mb_strtoupper(mb_substr($part,0,1)).mb_substr($part,1)),
    };
    if (isset($items[$part]) && $items[$part]!==$m[2]) return [];
    $items[$part]=$m[2];
  }
  if (isset($items['Салонный фильтр угольный'],$items['Салонный фильтр'])) return [];
  return count($items)>1 ? $items : [];
}

/** Только цельный блок двигателей, следующий сразу за одной подтверждённой
 * машиной. Если условие, код или единица не распознаны, пропускаем весь блок. */
function avito_description_engines(string $text,string $name,string $car): string {
  if (!preg_match('~^Комплект фильтров[^\n]* для:\n+([^\n]+)\n([^\n]+(?:\n[^\n]+){0,5})(?=\n\n|$)~iu',$text,$block)
      || !str_starts_with($block[1],$car)) return '';
  if (!preg_match('~^(?:[cс]|для)\h+(?:(бензинов|дизельн)ыми?\h+)?(?:двигател(?:ем|ями)|двс)\h*:?\s*(?:двс\s+)?(.+)$~isuD',$block[2],$m)) return '';
  $fuel=mb_strtolower($m[1]);
  $engines=$volumes=$powers=[];
  foreach (preg_split('~,\h*\n|\n|\h+и\h+|\h+/\h+|,\h+(?=\d[.,]\d)~u',$m[2]) as $line) {
    $valves='';
    if (preg_match('~\h+(8|12|16|20|24|32) клапанов\.?$~iuD',trim($line),$vc)) {
      $line=substr(trim($line),0,-strlen($vc[0]));
      $valves=', '.$vc[1].' '.($vc[1]==='24' || $vc[1]==='32'?'клапана':'клапанов');
    }
    if (!preg_match('~^(?:([A-Z0-9-]{2,10})\h+)?(?:объ[её]мом\h+)?([0-8][.,]\d)\h*[лl]\.?(?:\h+\(([A-Z0-9-]{2,10})\))?(?:\h*(?:[-–—]|мощностью)?\h*(\d{2,3})\h*л\.\h*[сc]\.?)?$~iuD',trim($line),$e)) return '';
    $code=$e[1]?:($e[3]??'');
    if ($code!=='' && (!preg_match('~[0-9]~',$code) || !preg_match('~[A-Z]~',$code) || ($e[1]!=='' && !empty($e[3])))) return '';
    if ((float)str_replace(',','.',$e[2])<=0 || (isset($e[4]) && (int)$e[4]===0)) return '';
    $volume=str_replace('.',',',$e[2]);
    $volumes[$volume]=true;
    $row=$code!=='' ? $code.', ' : '';
    $row.=$volume.' л';
    if (isset($e[4])) {
      $powers[$e[4]]=true;
      $row.=', '.$e[4].' л. с.';
    }
    $engines[$row.$valves]=true;
  }
  if (!$engines || count($engines)>5 || ($fuel==='бензинов' && preg_match('~дизель|diesel~iu',$name))
      || ($fuel==='дизельн' && preg_match('~бензин~iu',$name))) return '';
  preg_match_all('~\b([0-8][.,]\d)\h*[лl]\b~iu',$name,$litres);
  foreach ($litres[1] as $v) if (!isset($volumes[str_replace('.',',',$v)])) return '';
  preg_match_all('~\b(\d{2,3})\h*л\.\h*[сc]\b~iu',$name,$hp);
  foreach ($hp[1] as $v) if (!isset($powers[$v])) return '';
  if (count($engines)===1) {
    $label=match($fuel){'бензинов'=>'Бензиновый двигатель','дизельн'=>'Дизельный двигатель',default=>'Двигатель'};
    return $label.': '.array_key_first($engines);
  }
  $label=match($fuel){'бензинов'=>'Бензиновые двигатели','дизельн'=>'Дизельные двигатели',default=>'Двигатели'};
  return $label.":\n• ".implode("\n• ",array_keys($engines));
}

/** Из начала описания берём только полные строки с годами, подтверждённой
 * моделью и явной привязкой сборки к этой же машине. Не переносим списки SEO. */
function avito_description_applications(string $text,array $sources,string $name): string {
  $attributes=$sources['wb']['attributes']??$sources['ozon']['attributes']??[];
  $models=[];
  foreach (mp_fact_values($attributes['Модель']??[]) as $model) $models[avito_norm($model)]=true;
  $makes=array_map('avito_norm',mp_fact_values($attributes['Марка автомобиля']??[]));
  $vehicles=array_map('avito_norm',mp_fact_values($attributes['Модель автомобиля']??[]));
  if (!$models && (!$makes || !$vehicles)) return '';
  $lines=$cars=[];
  foreach (array_slice(explode("\n",$text,10),0,9) as $line) {
    if (preg_match('~^(?:внимание|для проверки|описание|бренд|характеристики|комплектация)\b~iu',$line)) break;
    $vehicle='([a-z][a-z0-9 -]{2,46}?(?:\([a-z0-9 ,/_-]{1,18}\))?)';
    if (preg_match('~^'.$vehicle.',?\h+((?:19|20)\d\d)\h*[-–—]\h*((?:19|20)\d\d)(?=,|$|\s)~iu',$line,$m)) {
      if ((int)$m[2]>(int)$m[3] || (int)$m[3]>(int)date('Y')+1) continue;
      $details=$m[2].'–'.$m[3].' гг.';
    } elseif (preg_match('~^'.$vehicle.',\h*с\h+((?:19|20)\d\d)\h*г\.?(?=,|$)~iu',$line,$m)) {
      // Preserve the seller's open start date. Never infer an end date or generation.
      if ((int)$m[2]>(int)date('Y')+1) continue;
      $details='с '.$m[2].' г.';
    } elseif (preg_match('~^'.$vehicle.'\h+[cс]\h+ДВС\h+([1-8][.,]\d)\h*[лl]\h+\(([A-Z0-9-]{2,10})\)$~iuD',$line,$m)) {
      if (!preg_match('~[A-Z]~',$m[3]) || !preg_match('~\d~',$m[3])) continue;
      $details='двигатель '.$m[3].', '.str_replace('.',',',$m[2]).' л';
    } else continue;
    $car=trim($m[1]);
    if (!preg_match(avito_title_make_pattern(),$car,$make) || !str_starts_with($car,$make[0].' ')) continue;
    if (preg_match('~(?:\d[ -]*){7,}|\b(?:sale|discount|whatsapp|telegram|phone|call|viber)\b~iu',$car)) continue;
    $key=avito_norm($car);
    if (!isset($models[$key]) && !(in_array(avito_norm($make[0]),$makes,true) &&
        in_array(avito_norm(substr($car,strlen($make[0]))),$vehicles,true))) continue;
    $item=$car.', '.$details;
    if (preg_match('~,\h*(южнокорейская|словацкая|чешская|российская|китайская|японская|германская|немецкая) сборка\.?$~iuD',$line,$a))
      $item.=', '.mb_strtolower($a[1]).' сборка';
    elseif (preg_match('~,\h*сборка\h*[-:–—]?\h*(Южная Корея|Россия|Словакия|Чехия|Япония|Китай|Германия)\.?$~iuD',$line,$a))
      $item.=', сборка — '.$a[1];
    elseif (mb_stripos($line,'сборк')!==false) continue;
    if (preg_match('~\bс (бензиновым|дизельным) двигателем\.?$~iuD',$line,$e))
      $item.=', '.(mb_strtolower($e[1])==='бензиновым'?'бензиновый':'дизельный').' двигатель';
    if (isset($lines[$key]) && $lines[$key]!==$item) return '';
    $lines[$key]=$item;
    $cars[$key]=$car;
  }
  if (!$lines || count($lines)>3) return '';
  // A model mentioned in the title must also be the first one in the block.
  $first=reset($lines);
  if (preg_match(avito_title_make_pattern(),$name,$make,PREG_OFFSET_CAPTURE)) {
    $named=substr($name,$make[0][1]);
    $normal=static fn($s)=>trim(preg_replace('~[^a-z0-9]+~iu',' ',mb_strtolower(preg_replace_callback('~\b(?:II|III|IV|V|VI|VII|VIII|IX)\b~',
      static fn($m)=>['II'=>2,'III'=>3,'IV'=>4,'V'=>5,'VI'=>6,'VII'=>7,'VIII'=>8,'IX'=>9][$m[0]],$s))));
    $a=$normal($named).' '; $b=$normal(reset($cars)).' ';
    if (!str_starts_with($a,$b) && !str_starts_with($b,$a)) return '';
    if (preg_match('~((?:19|20)\d\d)\s*[-–—]\s*((?:19|20)\d\d)~u',$named,$years)
        && !str_contains($first,$years[1].'–'.$years[2])) return '';
  }
  if (count($lines)>1) return "Применимость:\n• ".implode("\n• ",$lines);
  $engines=avito_description_engines($text,$name,reset($cars));
  return 'Применимость: '.$first.($engines!=='' ? "\n".$engines : '');
}

/**
 * Короткое объяснение назначения и подбора. Свободный текст магазина
 * не копируем. Из него допускаются только распознанные признаки детали.
 * Для чисел используются уже проверенные параметры и состав комплекта.
 */
function avito_part_story(string $name,string $text,array $kit,array &$tech,array $sources,string &$fit): string {
  $type=str_replace('ё','е',mb_strtolower(trim($name)));
  $start=mb_substr($text,0,380);
  $qty=(int)($tech['Количество в комплекте']??0);
  $front=str_contains($type,'передн');
  $rear=str_contains($type,'задн');
  $axle=$front===$rear ? '' : ($front ? 'передней' : 'задней');
  if ($axle && !empty($tech['Сторона установки']) && str_contains(mb_strtolower($tech['Сторона установки']),$front?'задн':'передн')) $axle='';
  $suspension=$axle ? " для $axle подвески" : '';
  $wheels=$axle ? " для ".($front?'передних':'задних')." колёс" : '';
  $length=$tech['Длина']??'';
  if (str_starts_with($type,'комплект фильтров') || str_starts_with($type,'набор фильтров')) {
    if (!isset($kit['Воздушный фильтр'],$kit['Масляный фильтр']))
      return 'Для подбора комплекта важны модификация двигателя и год выпуска автомобиля. У разных версий одной модели могут отличаться форма корпуса фильтра и размеры посадочного места.';
    $intro='Комплект для планового технического обслуживания';
    if (preg_match('~^Применимость: ([^\n]+?), ((?:19|20)\d\d–(?:19|20)\d\d гг\.(?:, [^\n]+)?)$~uD',$fit,$vehicle)) {
      $intro.=' '.$vehicle[1].' ('.$vehicle[2].')';
      $fit='';
    }
    $story=$intro.'. Вместе с масляным фильтром можно заменить воздушный фильтр двигателя';
    $story.=match((int)($kit['Салонный фильтр']??$kit['Салонный фильтр угольный']??0)){
      1=>' и салонный фильтр.',2=>' и оба салонных фильтра.',default=>'.',
    };
    if (isset($kit['Прокладка сливной пробки'])) $story.=' Прокладка сливной пробки уже в комплекте, отдельно подбирать её не придётся.';
    elseif (isset($kit['Сливная пробка'])) $story.=' В набор также входит сливная пробка.';
    elseif (isset($kit['Уплотнительное кольцо сливной пробки'])) $story.=' Для сливной пробки предусмотрено уплотнительное кольцо.';
    elseif (isset($kit['Прокладка сливного отверстия'])) $story.=' В набор входит прокладка для сливного отверстия.';
    elseif (isset($kit['Уплотнительное кольцо'])) $story.=' В набор также входит уплотнительное кольцо.';
    if (isset($tech['Масляный фильтр'])) $story.=' Масляный фильтр меняется целиком вместе с корпусом.';
    return $story;
  }
  if (preg_match('~^стойк[аи] стабилизатора~u',$type)) {
    $story=$qty===2 ? "В комплекте две стойки$suspension. " : '';
    $story.=$qty===2 ? 'Они связывают стабилизатор с подвеской и передают усилие при крене кузова.' : 'Стойка связывает стабилизатор с подвеской и передаёт усилие при крене кузова.';
    if ($length!=='') return $story.' Длина стойки — '.$length.'. При подборе сравните расположение креплений со старой деталью.';
    return $story.' Для подбора важны длина стойки и расположение креплений на её концах.';
  }
  if (preg_match('~^колодки (?:тормоз|ручного|стояночного|дисковые|барабанные|задние|передние)~u',$type)) {
    if (preg_match('~ручного тормоза|стояночн~u',$type))
      return 'Колодки удерживают автомобиль на месте при включённом стояночном тормозе. Сверьте диаметр рабочей поверхности и ширину колодок с установленными.';
    $pack=$qty===4 ? "В наборе четыре колодки$wheels. " : '';
    if (str_contains($type,'барабан') || preg_match('~^Колодки [^.\n]{0,24}барабанн~iu',$start))
      return $pack.'При торможении накладки прижимаются к внутренней поверхности барабана. Для подбора сравните диаметр барабана, ширину колодок и точки крепления пружин.';
    return $pack.'При торможении фрикционные накладки создают трение, которое замедляет вращение колеса. На одну модель автомобиля могут ставиться разные тормозные механизмы. Сравните форму колодок, размеры накладок и расположение креплений со старым комплектом.';
  }
  if (str_starts_with($type,'диски тормоз') || str_starts_with($type,'диск тормоз')) {
    $components=mp_fact_values($sources['wb']['attributes']['Комплектация']??[]);
    $pair=$qty===2 || (!$qty && count($components)===1 && preg_match('~^диск тормозной(?: передний| задний)?\h*[-–—:]\h*2\h*шт\.?$~iuD',reset($components)));
    $diameter=$tech['Наружный диаметр диска']??'';
    $story=$pair ? "В комплекте два тормозных диска$wheels. " : '';
    if ($diameter!=='') $story.='Наружный диаметр диска — '.$diameter.'. ';
    return $story.'При подборе сверьте '.($diameter===''?'диаметр, ':'').'толщину и высоту диска, а также расположение крепёжных отверстий. У разных версий автомобиля эти размеры могут отличаться.';
  }
  if (preg_match('~^(?:амортизатор(?:ы)? (?:стекла|крышки|капота|упор|багажника|(?:задней |пятой )?двери)|газовы[ей] упор)~u',$type)) {
    $part=match(true){
      str_contains($type,'стекла')=>'стекло крышки багажника',
      str_contains($type,'капота')=>'капот',
      str_contains($type,'двери')=>'дверь',
      str_contains($type,'багажник')=>'крышку багажника',
      default=>'',
    };
    $story=$qty===2 ? 'В комплекте два упора. ' : '';
    if ($part!=='') $story.="Газовый упор помогает поднять $part и удерживает ".(in_array($part,['крышку багажника','дверь'],true)?'её':'его').' в открытом положении. ';
    return $story.'Проверьте расстояние между центрами креплений в разложенном состоянии и усилие на маркировке старого упора.';
  }
  if (preg_match('~^щетк[аи] стеклоочистителя~u',$type)) {
    if (preg_match('~^Бескаркасные щ[её]тки стеклоочистителя\.(?: Всесезонные\.)? Комплект 2 шт\. ([2-8]\d\d) мм \+ ([2-8]\d\d) мм\. Крепление side pin\.~iu',$start,$m)
        && (!$qty || $qty===2) && ($length==='' || in_array($length,[$m[1].' мм',$m[2].' мм'],true))) {
      unset($tech['Длина']); // В паре два размера, в одиночном поле WB только один.
      return "В наборе две бескаркасные щётки длиной {$m[1]} и {$m[2]} мм. Крепление Side Pin рассчитано на поводок с боковым штифтом. Сравните длину обеих щёток и тип крепления с установленными на автомобиле.";
    }
    return 'При выборе щёток важны длина и тип крепления к поводку. На водительской и пассажирской сторонах длина щёток может различаться.';
  }
  if (str_starts_with($type,'гайки колесные')) {
    if (preg_match('~^Кол[её]сные гайки закрытые для крепления стальных дисков[^!]{0,170}Прижимная поверхность: конус\. Ключ: (17|19|21|22) мм\.~iu',$start,$m))
      return "Закрытые гайки для крепления стальных дисков. Посадочная поверхность коническая, размер под ключ — {$m[1]} мм. При подборе проверьте резьбу шпильки и форму посадочного места на диске.";
    return 'Гайки крепят колесо к ступице. Уточните диаметр и шаг резьбы шпильки, а также форму посадочного места на диске.';
  }
  if (str_starts_with($type,'подшипник ступицы')) {
    $story=preg_match('~^Подшипник ступицы (?:передний |задний )?с интегрированным датчиком ABS\b~iu',$start) && !preg_match('~без (?:датчика )?ABS~iu',$text)
      ? 'В ступичный подшипник встроен датчик ABS.' : 'Подшипник обеспечивает вращение ступицы колеса.';
    if (isset($kit['Стопорное кольцо'],$kit['Шплинт'])) $story.=' Вместе с подшипником поставляются стопорное кольцо и шплинт.';
    return $story.' Для подбора сравните оба диаметра и ширину подшипника с размерами снятой детали.';
  }
  if (preg_match('~^(?:ремкомплект направляющих|направляющие тормозного)~u',$type)) {
    $story='Направляющие позволяют подвижной части суппорта перемещаться при торможении.';
    if (preg_match('~^Комплект направляющие тормозного суппорта [^\n]{1,90}\s+Ремкомплект направляющих на два тормозных суппорта\b~iu',$start))
      $story.=' Набор рассчитан на два суппорта.';
    return $story.' Сверьте конструкцию суппорта, диаметр и длину направляющих.';
  }
  if (preg_match('~^(?:автомобильная (?:галогенная|галогеновая) лампа|ламп[аы] (?:автомобильн|ксенон))~u',$type))
    return 'Сравните маркировку и цоколь лампы со штатной. Для одного автомобиля могут использоваться разные типы ламп в зависимости от комплектации и исполнения фары.';
  if (preg_match('~^(?:цилиндр тормозной|тормозной цилиндр|главный тормозной цилиндр)\b~u',$type)) {
    if (str_contains($type,'главн')) return 'Главный цилиндр создаёт давление в гидроприводе тормозов. При подборе сверьте диаметр цилиндра, расположение выходов и крепление бачка.';
    if (preg_match('~\b(?:задн|рабоч|колесн)~u',$type)) return 'Рабочий цилиндр передаёт усилие от тормозной жидкости к колодкам. Сверьте диаметр цилиндра и расположение креплений.';
    return 'Для подбора тормозного цилиндра сверьте диаметр, расположение креплений и резьбу соединений.';
  }
  if (preg_match('~^рычаг\b.*\bподвески\b~u',$type))
    return 'Рычаг задаёт траекторию движения колеса при работе подвески. Сравните форму рычага и расположение креплений.';
  if (preg_match('~^амортизатор (?:передний|задний|передней подвески|задней подвески)\b~u',$type) && !preg_match('~двер|стекл|багаж|капот~u',$type))
    return 'Амортизатор гасит колебания кузова после проезда неровностей. При подборе проверьте исполнение подвески, сторону установки и крепления.';
  // Назначение детали и критерии подбора. Узкие группы идут перед общими.
  static $selection=[
    'втулки стабилизатора'=>'Втулки удерживают штангу стабилизатора в скобах и смягчают вибрацию. Перед заказом измерьте диаметр штанги в месте установки втулки и сравните форму скобы.',
    'наконечник рулев'=>'Рулевой наконечник соединяет тягу с поворотным кулаком. При подборе учитывайте сторону установки, резьбу тяги и размер конуса пальца.',
    'шаровая опора'=>'Шаровая опора соединяет рычаг подвески с поворотным кулаком и позволяет колесу поворачиваться при ходе подвески. Сравните форму крепления к рычагу и размеры пальца.',
    'клипс'=>'Клипса фиксирует детали в монтажном отверстии. Для подбора измерьте диаметр отверстия и длину рабочей части старой клипсы, сравните форму шляпки.',
    'гофра глушителя'=>'Гофра образует гибкое соединение между участками выхлопной системы и помогает уменьшить передачу вибраций двигателя на кузов. При подборе учитывайте диаметр трубы и длину участка под замену.',
    'термостат'=>'Термостат регулирует поток охлаждающей жидкости через радиатор по мере прогрева двигателя. Проверьте температуру начала открытия и форму посадочного места.',
    'бачок расширительный'=>'Бачок принимает избыток охлаждающей жидкости при нагреве двигателя. Для подбора сравните расположение патрубков и точек крепления на корпусе.',
    'крышка расширитель'=>'Крышка герметизирует горловину расширительного бачка. Сверьте тип горловины и рабочее давление по маркировке штатной крышки.',
    'пружины подвески'=>'Пружина поддерживает кузов и смягчает удары на неровностях. При подборе учитывайте тип кузова, нагрузку на ось и маркировку штатной пружины.',
    'трос ручного'=>'Трос передаёт усилие от привода стояночного тормоза к тормозному механизму. Сравните длину оболочки и форму наконечников на обоих концах троса.',
    'трос сцепления'=>'Трос передаёт усилие от педали к механизму выключения сцепления. Сверьте длину оболочки и тип крепления с обеих сторон.',
    'пробка сливная'=>'Пробка закрывает сливное отверстие. Перед заменой проверьте длину резьбовой части, диаметр и шаг резьбы.',
    'прокладка сливн'=>'Прокладка уплотняет соединение между сливной пробкой и поддоном. Сверьте внутренний и наружный диаметры шайбы с размерами штатной прокладки.',
    'шрус'=>'Шарнир передаёт вращение от трансмиссии к колесу при изменении угла привода. Уточните место установки и число шлицев с обеих сторон.',
    'барабаны тормозные'=>'При торможении колодки прижимаются к рабочей поверхности внутри барабана. Сверьте внутренний диаметр, высоту и расположение крепёжных отверстий.',
    'датчик износа'=>'Датчик сообщает об износе тормозных колодок. Сравните форму разъёма, длину провода и способ крепления к колодке.',
    'ремкомплект пружин'=>'Набор предназначен для замены пружин тормозного механизма. Сравните форму скоб и точек крепления с установленным комплектом.',
    'ремкомплект тормозного суппорта'=>'Набор для обслуживания тормозного суппорта. Проверьте тип суппорта и размеры заменяемых деталей по маркировке тормозной системы.',
    'фильтр акпп'=>'Фильтр задерживает частицы износа в жидкости автоматической коробки передач. Для подбора важны код коробки и форма посадочного места.',
    'фильтр масляный'=>'Фильтр задерживает загрязнения в системе смазки двигателя. При подборе учитывайте код двигателя, размеры корпуса и тип крепления.',
    'фильтр воздушный'=>'Фильтр очищает воздух на впуске двигателя. Сравните форму и размеры фильтрующего элемента с корпусом на автомобиле.',
    'фильтр топливный'=>'Фильтр задерживает частицы загрязнений в топливе. Сверьте тип двигателя, габариты фильтра и расположение соединений.',
    'ступица'=>'Ступица служит для крепления колеса. При подборе проверьте размеры фланца, расположение креплений и исполнение системы ABS.',
    'насос водяной'=>'Помпа обеспечивает циркуляцию охлаждающей жидкости в двигателе. Сравните привод насоса и расположение крепёжных отверстий.',
    'насос топливный'=>'Насос подаёт топливо из бака. Для подбора важны рабочее давление, тип разъёма и размеры посадочного места.',
    'прокладка корпуса масляного фильтра'=>'Прокладка герметизирует стык корпуса масляного фильтра с двигателем. Перед заказом сравните контур прокладки, форму масляных каналов и расположение креплений.',
    'прокладка корпуса термостата'=>'Прокладка герметизирует стык корпуса термостата. Сравните форму канавки под уплотнение и размеры корпуса.',
    'прокладка клапанной крышки'=>'Прокладка уплотняет стык деталей двигателя. Сопоставьте её контур и расположение отверстий с деталями именно вашей модификации двигателя.',
    'опора двигател'=>'Опора удерживает двигатель и снижает передачу вибраций на кузов. Сверьте положение опоры, форму кронштейна и точки крепления.',
    'опора кпп'=>'Опора удерживает коробку передач и смягчает вибрации. Учитывайте тип коробки и расположение креплений на кронштейне.',
    'опора амортизатора'=>'Опора соединяет амортизатор с кузовом. При подборе сверьте расположение креплений, диаметр штока и конструкцию верхнего узла стойки.',
    'пыльник отбойник'=>'Пыльник защищает шток амортизатора от пыли и дорожной грязи. Сравните диаметр штока и форму крепления защитного чехла.',
    'сайлентблок'=>'Сайлентблок позволяет рычагу подвески двигаться и смягчает вибрации. Сверьте наружный диаметр, ширину и диаметр внутренней втулки.',
    'тяга рулевая'=>'Тяга передаёт движение от рулевой рейки к наконечнику. До заказа проверьте длину и параметры резьбы с обоих концов.',
    'комплект ремня грм'=>'Ремень синхронизирует вращение коленчатого и распределительного валов двигателя. Для подбора комплекта сверяют код двигателя, ширину и число зубьев ремня.',
    'мотор стеклоомывателя'=>'Насос подаёт жидкость из бачка к форсункам омывателя. Сравните разъём и количество выходов под шланги.',
    'датчик температуры ож'=>'Датчик измеряет температуру охлаждающей жидкости. Сверьте тип крепления и количество контактов разъёма.',
    'свечи зажигания'=>'Свеча создаёт искру для воспламенения смеси в цилиндре. При подборе учитывайте длину резьбы и калильное число.',
    'катушки зажигания'=>'Катушка зажигания создаёт высокое напряжение для свечи. Сверьте разъём и исполнение системы зажигания двигателя.',
    'радиатор кондиционера'=>'В этом радиаторе хладагент отдаёт тепло наружному воздуху и переходит в жидкое состояние. При подборе сравните размеры радиатора, расположение штуцеров и креплений.',
    'крышка термостата'=>'Крышка закрывает корпус термостата в системе охлаждения двигателя. Сравните форму уплотнения и расположение крепёжных отверстий со штатной крышкой.',
    'радиатор охлаждения'=>'Радиатор отводит тепло от охлаждающей жидкости двигателя. Сверьте размеры сердцевины и расположение патрубков.',
    'шланг тормозной'=>'Гибкий шланг передаёт давление тормозной жидкости к колёсному механизму. Сравните длину и форму соединений на обоих концах.',
    'сальник привода'=>'Сальник уплотняет выход привода из коробки передач. Сравните диаметры, ширину и сторону установки.',
    'клапан рециркуляции'=>'Клапан регулирует возврат части отработавших газов во впуск. Проверьте код двигателя и конструкцию привода клапана.',
    'подшипник опоры'=>'Подшипник позволяет стойке поворачиваться вместе с колесом. Сравните конструкцию верхней опоры и посадочные размеры.',
    'подшипник подвесной'=>'Подшипник поддерживает промежуточный вал привода. Сравните посадочные диаметры и ширину подшипника.',
    'ручка двери'=>'Для подбора ручки важны сторона автомобиля и положение двери. Сверьте форму креплений и конструкцию привода замка.',
  ];
  // Другие формы названий сводим к тому же виду детали, без привязки к ID категорий.
  static $aliases=[
    'наконечники рулев'=>'наконечник рулев','шаровые опоры'=>'шаровая опора','пробка поддона'=>'пробка сливная',
    'ремкомплект суппорта'=>'ремкомплект тормозного суппорта','пружина подвески'=>'пружины подвески',
    'пружина задней подвески'=>'пружины подвески','опора переднего амортизатора'=>'опора амортизатора',
    'опора заднего амортизатора'=>'опора амортизатора','пыльники отбойник'=>'пыльник отбойник',
    'свеча зажигания'=>'свечи зажигания','катушка зажигания'=>'катушки зажигания',
    'прокладки клапанной'=>'прокладка клапанной крышки','прокладка впускного'=>'прокладка клапанной крышки',
    'датчик температуры охлаждающей жидкости'=>'датчик температуры ож',
    'прокладки впускного коллектора'=>'прокладка клапанной крышки',
    'прокладка выпускного'=>'прокладка клапанной крышки','прокладка дроссельной'=>'прокладка клапанной крышки',
  ];
  foreach ($selection as $prefix=>$copy) if (str_starts_with($type,$prefix)) return $copy;
  foreach ($aliases as $prefix=>$key) if (str_starts_with($type,$prefix)) return $selection[$key];
  return '';
}

/** Compact only explicit year ranges for the same vehicle and modification.
 * Do not combine inferred catalogue years or different engines into a range. */
function avito_description_years(array $p,string $fit,string $name): string {
  if ($fit!=='' || count($p['compat']??[])<2 || !preg_match(avito_title_make_pattern(),$name)) return '';
  $model=avito_product_vehicle($p);
  if ($model==='' || mb_stripos($name,$model)===false || preg_match('~(?:19|20)\d\d~',$name)) return '';
  $years=[];
  foreach ($p['compat']??[] as $entry) {
    if (!empty($entry['inferred']) && empty($entry['marketplace_compat'])) continue;
    if (!empty($entry['bodies']) || !empty($entry['engines']) || !empty($entry['note'])) return '';
    $from=(int)($entry['year_from']??0); $to=(int)($entry['year_to']??0);
    if ($from<1900 || $from>$to || $to>(int)date('Y')+1) return '';
    $years[$from===$to?(string)$from:"{$from}–{$to}"]=true;
  }
  if (count($years)<2 || count($years)>5) return '';
  ksort($years);
  return "📅 Годы выпуска:\n✅ ".implode("\n✅ ",array_keys($years));
}

/** Match one dated line at a time in the WB compatibility section. Keep
 * the body and generation on that line. Never widen or merge model years. */
function avito_wb_model_key(string $label): string {
  $label=mb_strtolower($label);
  $label=strtr($label,['форд'=>'ford','фокус'=>'focus','рено'=>'renault','логан'=>'logan','дастер'=>'duster',
    'сандеро'=>'sandero','лада'=>'lada','веста'=>'vesta','киа'=>'kia','ниссан'=>'nissan','мазда'=>'mazda','хетчбек'=>'хэтчбек','sedan'=>'седан','hatchback'=>'хэтчбек','universal'=>'универсал']);
  return trim(preg_replace_callback('~\b(?:i|ii|iii|iv|v|vi|vii|viii|ix|x)\b~',
    static fn($m)=>(string)array_search($m[0],['','i','ii','iii','iv','v','vi','vii','viii','ix','x'],true),
    preg_replace('~[^a-zа-яё0-9]+~u',' ',$label)));
}

function avito_wb_ranges(string $text,string $vehicle): array {
  if ($vehicle==='' || !preg_match('~(?:19|20)\d{2}~',$text)) return [];
  $key=avito_wb_model_key(preg_replace('~\b(?:19|20)\d{2}\s*[-–—].*$~u','',$vehicle));
  if (substr_count($key,' ')<1) return [];
  $ranges=[];
  foreach (array_slice(explode("\n",$text,42),0,40) as $line) {
    if (preg_match('~^(?:внимание|для провер|характеристик|бренд|производител|комплектац|описание|компания)~iu',$line)) break;
    if (!preg_match('~^[-• ]*([A-ZА-ЯЁ][a-zа-яё0-9() .+,_/-]{2,70}?),?\h+((?:19|20)\d\d)\h*[-–—]\h*((?:19|20)\d\d|н\.в\.)(.*)$~iuD',$line,$m)) continue;
    $car=trim($m[1]," ,");
    if (!preg_match(avito_title_make_pattern(),$car,$make) || !str_starts_with($car,$make[0].' ')) continue;
    if (preg_match('~\d{6}|(?:телефон|телеграм|купить|скидк|сайт|sale|www|https?|whatsapp|цена|комплект|продаж)~iu',$car)) continue;
    $tail=trim($m[4]," .,");
    if ($tail!=='' && (!preg_match('~^[а-яё]~iu',$tail) || preg_match('~сборк|двигател|только|кроме|для |двс|кузов|седан|х[еэ]тчбек|универсал|\d[.,]\d|мотор|огранич|рестайлинг~iu',$tail))) continue;
    $row=avito_wb_model_key($car);
    if (!str_starts_with($row.' ',$key.' ')) continue;
    $start=(int)$m[2]; $open=$m[3]==='н.в.'; $end=$open?(int)date('Y'):(int)$m[3];
    if ($start>$end || $end>(int)date('Y')+1) continue;
    if (preg_match('~\b(?:19|20)\d{2}\b~',$vehicle) && !str_contains($vehicle,$m[2].'–'.$m[3]) && !str_contains($vehicle,$m[2].'-'.$m[3])) continue;
    $year=$open?'с '.$start.' г.':($start===$end?(string)$start:$start.'–'.$end);
    $ranges[$year.' ('.$car.')']=true;
  }
  return count($ranges)<=5?array_keys($ranges):[];
}

/** Product-specific explanation followed by a practical check. Treat the
 * WB text as data. Avoid appending unverified seller boilerplate. */
function avito_description_prose(string $name,string $text,array $kit,array &$tech,array $sources,bool $filters): array {
  $type=str_replace('ё','е',mb_strtolower($name));
  $fit='';
  if ($filters) {
    $story='основные фильтры для планового ТО в одной упаковке. Их можно заменить за один визит в сервис или своими руками.';
    $check='Перед покупкой сверьте модификацию двигателя и форму воздушного фильтра. В зависимости от года выпуска могут отличаться корпус фильтра и размеры посадочного места.';
    return [$story,$check];
  }
  $story=avito_part_story($name,$text,$kit,$tech,$sources,$fit);
  if (str_starts_with($type,'стойки стабилизатора'))
    $story=str_replace('Стойка связывает стабилизатор с подвеской и передаёт','Стойки связывают стабилизатор с подвеской и передают',$story);
  $parts=preg_split('~(?<=\.) (?=(?:Сравните|Сверьте|Проверьте|Уточните|На одну модель|При выборе|Для подбора|При подборе|Перед заказом|При установке)\b)~u',$story,2);
  $intro=$parts[0];$check=$parts[1]??'';
  if (preg_match('~^(?:Проверьте|Сравните|Сверьте|Для подбора|При выборе|При подборе)\b~u',$intro)) {
    $check=$story;$intro='';
  }
  if (preg_match('~^(?:диски? тормоз|(?:передние |задние )?тормозные диски)~u',$type)) {
    $pair=($tech['Количество в комплекте']??'')==='2 шт.' || str_starts_with($intro,'В комплекте два тормозных диска');
    if ($pair) $tech['Количество в комплекте']='2 шт.';
    $intro=($tech['Тип тормозного диска']??'')==='вентилируемый'
      ? 'Внутренние каналы в дисках помогают отводить тепло при торможении.'
      : 'При замене дисков проверьте состояние колодок на той же оси.';
    $check='Перед покупкой сверьте диаметр, толщину и высоту диска, а также расположение крепёжных отверстий. У разных версий автомобиля размеры могут отличаться.';
  } elseif (preg_match('~^(?:амортизатор(?:ы)? (?:стекла|крышки|капота|упор|багажника|(?:задней |пятой )?двери)|газовы[ей] упор)~u',$type)) {
    $check='Перед покупкой проверьте расстояние между центрами креплений в разложенном состоянии и усилие на маркировке старого упора. Даже при одинаковой длине могут отличаться наконечники и усилие выталкивания. Ориентируйтесь на значение в ньютонах на корпусе.';
    $intro=str_replace('В комплекте два упора. ','',$intro);
  } elseif (preg_match('~^(?:бачок расширит|расширительный бачок)~u',$type)) {
    $intro.=' При остывании жидкость возвращается из бачка в систему охлаждения.';
    $check.=' Обратите внимание на форму горловины, число штуцеров и их диаметр. Даже у одной модели они могут различаться в зависимости от двигателя.';
  } elseif (str_contains($type,'крышка расширительного')) {
    $intro.=' В системе охлаждения важно поддерживать давление, предусмотренное производителем автомобиля.';
    $check.=' Совпадения одной только резьбы недостаточно. Учитывайте модель двигателя и исполнение бачка.';
  } elseif (str_starts_with($type,'шланг тормоз')) {
    $check.=' Сравните резьбу штуцеров и положение промежуточных креплений. Уточните ось и сторону установки.';
  } elseif (str_starts_with($type,'стойк') && str_contains($type,'стабилизатор')) {
    if (str_contains($intro,'Длина стойки —')) unset($tech['Длина']);
    $check.=' Уточните ось и сторону установки. Для стоек с шаровыми пальцами важно также направление пальцев относительно друг друга.';
  } elseif (str_contains($type,'сцепления') && str_contains($type,'трос')) {
    $intro.=' Важно, чтобы после установки педаль проходила полный ход, а трос свободно перемещался внутри оболочки.';
    $check.=' Сопоставьте крепления со стороны педали и механизма выключения сцепления.';
  } elseif (str_starts_with($type,'щетк')) {
    $intro=$intro?:'Щётки отводят воду и очищают стекло при работе стеклоочистителя. Важно, чтобы рабочая кромка равномерно прилегала к стеклу по всей длине.';
  } elseif (str_starts_with($type,'ручка двери')) {
    $intro=$intro?:'Ручка передаёт движение на механизм замка и позволяет открывать дверь. У передней и задней двери могут различаться посадочные места.';
  } elseif (str_starts_with($type,'ламп') || str_contains($type,' лампа')) {
    $intro=$intro?:'Лампу подбирают для конкретного светового прибора автомобиля.';
  }
  if (str_starts_with($type,'газовый упор') && str_starts_with($intro,'Газовый упор помогает')) $intro=preg_replace('~^Газовый упор помогает~u','Помогает',$intro);
  if (trim($intro)==='') {
    $intro=match(true) {
      (bool)$kit=>'Детали для замены собраны в один набор.',
      isset($tech['Напряжение'])=>'Перед подключением убедитесь, что рабочее напряжение совпадает с напряжением бортовой сети.',
      isset($tech['Давление'])=>'При подборе учитывайте рабочее давление, указанное производителем автомобиля.',
      isset($tech['Количество контактов'])=>'Для подключения важны форма разъёма и расположение контактов.',
      isset($tech['Резьба'])=>'Для соединения должны совпадать диаметр и шаг резьбы.',
      isset($tech['Сторона установки'])=>'При подборе учитывайте сторону установки по ходу движения автомобиля.',
      default=>'У одной модели автомобиля могут быть разные исполнения этой детали.',
    };
  }
  if (trim($check)==='') $check='Перед покупкой сверьте маркировку и размеры снятой детали, расположение креплений и исполнение узла.';
  if (mb_strlen($check)<110) $check.=' Учитывайте год выпуска и комплектацию автомобиля, особенно если модель выпускалась в нескольких версиях.';
  return [trim($intro),trim($check)];
}

function avito_originals_line(array $numbers): string {
  return '🔧 '.(count($numbers)===1?'Оригинальный номер':'Оригинальные номера').' (OEM): '.implode(', ',$numbers);
}

/** One confirmed application belongs on the compatibility line. Keep distinct
 * versions separate, including any restrictions on engine or body. */
function avito_copy_fit(string $target,array &$versions): string {
  $versions=array_values(array_unique($versions));
  if (count($versions)!==1) return $target;
  $value=$versions[0];
  if (preg_match('~^((?:19|20)\d\d–(?:19|20)\d\d) \((.+)\)$~uD',$value,$m)) {
    $value=$m[2].', '.$m[1].' г.в.';
  }
  if ($target==='' || preg_match('~^'.preg_quote($target,'~').'(?:$|[ ,(])~iu',$value)) {
    $versions=[];
    return $value;
  }
  if (preg_match('~^(?:19|20)\d\d–(?:19|20)\d\d(?: гг\.)?$~uD',$value)) {
    $versions=[];
    return $target.', '.rtrim($value,' г.').' гг.';
  }
  return $target;
}

/** Order dimensions by their use when ordering the part, independently of
 * the order in which the seller's API returned attributes. */
function avito_copy_specs(array $tech,bool $disc,bool $strut,bool $pair,string $name): array {
  if ($disc) {
    foreach (['Тип тормозного диска'=>'Тип','Наружный диаметр диска'=>'Наружный диаметр','Толщина диска'=>'Толщина'] as $old=>$label)
      if (isset($tech[$old])) { $tech[$label]=$tech[$old]; unset($tech[$old]); }
  }
  $order=$disc?['Тип','Наружный диаметр','Толщина','Количество отверстий','Материал']:['Усилие','Количество в комплекте','Диаметр корпуса','Длина'];
  $spec=[];
  foreach (array_replace(array_fill_keys($order,''),$tech) as $label=>$value) {
    if ($value==='') continue;
    if ($label==='Количество в комплекте') {
      $label='В комплекте';
      if ($strut && $pair) $value.=' (пара) — при парной замене нагрузка распределяется между двумя упорами';
    }
    if ($label==='Сторона установки' && preg_match('~^(передн|задн)[а-я]+$~iu',$value,$side)
        && mb_stripos($name,$side[1])!==false) continue;
    $spec[]='- ✅ '.$label.': '.$value;
  }
  return $spec;
}

/** Единый генератор для предпросмотра и XML. Исходный текст служит
 * источником проверяемых фактов, а не готовым рекламным объявлением. */
function avito_description(array $p, string $brand, string|array $oem, string $title = '', ?array $s = null): string {
  return avito_description_fallback($p,$brand,$oem,$title,$s);
}

function avito_description_fallback(array $p, string $brand, string|array $oem, string $title = '', ?array $s = null): string {
  $s??=avito_settings();
  $sources=avito_product_sources($p);
  $p['_mp_sources']=$sources;
  $p['_avito_part_attrs']??=avito_part_source_attributes($p);
  $name=avito_full_product_name($p);
  if ($name==='') $name=avito_single_product_name($title);
  $headline=preg_split('~\b(?:цена|акция|скидка|распродажа|телефон|позвоните|сайт|звоните|контакты|бесплатно|whatsapp|telegram|вотсап|телеграм)\b|\b\d[\d .,]*\h*(?:₽|руб(?:лей|ля)?\b)|\b[a-zа-я0-9-]+\.(?:ru|рф|com|net|pro|shop|online|store|org)\b~iu',$name,2);
  if (count($headline)>1) $name=rtrim($headline[0]," ,.-");
  $skuLine=avito_description_sku($p);
  // Старый строковый аргумент мог содержать только партномер производителя.
  $oemInfo=is_array($oem) ? $oem : avito_oem_info($p,$s);
  $oemLine=avito_description_oem($oemInfo['originals']);
  $brand=avito_fact_text($brand,80);
  // Keep the manufacturer's own spelling when the card confirms it.
  if (mb_strtolower($brand)==='zekkert') $brand='Zekkert';
  $maker='';
  if ($brand!=='' && preg_match('~^[\p{L}\p{N} &()/-]+$~uD',$brand)
      && !preg_match('~\d{6}|\b(?:телефон|скидка|акция|цена|руб|продам|купить)\b~iu',$brand))
    $maker=$brand;
  $manufacturerName=$maker;
  if ($maker!=='' && mb_stripos($name,$maker)!==false) $maker='';
  $country=avito_part_source_value($p,'CountryExpedition');
  $fit='';
  // Synchronized product text is available in bulk. Use an active WB body
  // when provided by the importer, without fetching cards one by one.
  $wbText=$sources['wb']['description']??null;
  if (is_string($wbText) && trim($wbText)!=='') $p['description']=$wbText;
  $text=avito_description_info($p)['text'];
  $excludePattern='~(?:не\s+подход|кроме|исключая|исключение|несовместим|не\s+совместим|не\s+применя)~iu';
  $excluded=preg_match($excludePattern,$text) || preg_match($excludePattern,strip_tags((string)($p['description']??'')));
  if (!$excluded) {
    $fit=avito_description_applications($text,$sources,$name) ?: avito_description_fitment($p,$name);
  }
  $tech=avito_description_parameters($p,$sources,$text);
  $kit=avito_description_kit($sources);
  // A single counted line can describe a pair, not a multi-component kit.
  if (!$kit && !isset($tech['Количество в комплекте']) && preg_match('~^(?:амортизатор|упор|газовый упор)\b~iu',$name)) {
    $pack=mp_fact_values($sources['wb']['attributes']['Комплектация']??[]);
    if (count($pack)===1 && preg_match('~^(?:упор амортизатор|упор|амортизатор) (крышки багажника|капота)\h*[-–—:]\h*([12])\h*шт\.?$~iuD',$pack[0],$count)
        && mb_stripos($name,$count[1])!==false) $tech['Количество в комплекте']=$count[2].' шт.';
  }
  if ($kit) {
    unset($tech['Количество в комплекте']);
    if (isset($kit['Масляный фильтр'])
        && preg_match('~^Комплект фильтров \([^\n)]*\+\h*вкручиваемый масляный(?: фильтр)?\h*[+)]~iu',$text)
        && !preg_match('~картридж|невкручиваем|не вкручиваем|вставка~iu',$text))
      $tech['Масляный фильтр']='вкручиваемый';
    if (isset($kit['Воздушный фильтр']) && preg_match('~^Комплект фильтров с (овальным|круглым|прямоугольным) воздушным фильтром\b~iu',$text,$shape)) {
      $shapes=['овальным'=>'овальная','круглым'=>'круглая','прямоугольным'=>'прямоугольная'];
      $value=mb_strtolower($shape[1]);
      preg_match_all('~\b(?:овальн|кругл|прямоугольн)[а-яё]* воздушн[а-яё]* фильтр[а-яё]*\b~iu',$text,$matches);
      if (count(array_unique(array_map('mb_strtolower',$matches[0])))===1)
        $tech['Форма воздушного фильтра']=$shapes[$value];
    }
  }
  $filters=isset($kit['Воздушный фильтр'],$kit['Масляный фильтр'])
    && preg_match('~^(Комплект|Набор) фильтров\b~iu',$name);
  $years=$excluded?'':avito_description_years($p,$fit,$name);
  [$intro,$check]=avito_description_prose($name,$text,$kit,$tech,$sources,$filters);
  $vehicle='';
  $part=$name?:'Автозапчасть';
  if (preg_match(avito_title_make_pattern(),$name,$m,PREG_OFFSET_CAPTURE) && $m[0][1]>0) {
    $vehicle=trim(substr($name,$m[0][1]));
    $vehicle=trim(preg_replace('~[, ]+\d+\s*шт\.?$~iu','',$vehicle));
    $part=preg_replace('~(?:\s+для)?[ ,/-]*$~iu','',trim(substr($name,0,$m[0][1])));
  }
  if ($vehicle==='' && preg_match('~^(.+?) (Деу Матиз|Дэу Матиз|Focus [23] (?:hatchback|universal)|VAG)$~iuD',$part,$known)) {
    $part=$known[1];
    $vehicle=$known[2];
    if (preg_match('~^Focus ([23])~iu',$vehicle,$focus) && preg_match('~\bFord Focus (?:'.$focus[1].'|'.($focus[1]==='3'?'III':'II').')\b~iu',mb_substr($text,0,270))) $vehicle='Ford '.$vehicle;
  }
  if ($vehicle!=='' && preg_match('~^(Chevrolet) (Opel)$~iuD',$vehicle,$makes)) $vehicle=$makes[1].' и '.$makes[2];
  $vehicle=str_ireplace(['hatchback','sedan','universal'],['хэтчбек','седан','универсал'],$vehicle);
  $part=preg_replace('~^Крышка расширительно бачка~iu','Крышка расширительного бачка',$part);
  $new=($s['condition']??'')==='Новое';
  $origin=avito_part_origin($p,$s);
  $isSet=(bool)$kit || preg_match('~^(?:комплект|ремкомплект|набор)\b~iu',$name);
  $disc=(bool)preg_match('~^(?:диски? тормоз|(?:передние |задние )?тормозные диски)~iu',$part);
  $strut=!$kit && preg_match('~^(?:амортизатор(?:ы)? (?:крышки )?багажника|газовы[ей] упор[ы]? (?:крышки )?багажника)$~iuD',$part);
  $pair=($tech['Количество в комплекте']??'')==='2 шт.';
  $prefix='';
  if ($strut) {
    $part=($pair?'Газовые упоры':'Газовый упор').($maker!==''?' '.$maker:'').' для крышки багажника';
    $intro=($pair?'Помогают':'Помогает').' плавно поднимать крышку багажника и удерживать её в открытом положении.';
    if ($pair) $prefix=($new?'новая пара':'пара упоров').($origin==='Аналог'?', аналог штатной детали':'');
  } elseif ($disc && preg_match('~^(?:диски? тормозны[ей]|тормозные диски) (передние|задние)$~iuD',$part,$axle)) {
    $front=mb_strtolower($axle[1])==='передние';
    $part=($new?'Новые ':'').($front?'передние':'задние').' тормозные диски';
    $part=mb_strtoupper(mb_substr($part,0,1)).mb_substr($part,1);
    if ($pair) $prefix='пара для обоих '.($front?'передних':'задних').' колёс';
  }
  $headline=trim($part.' '.($strut?'':$maker));
  $vehicle=preg_replace('~\s+((?:19|20)\d\d)\h*[-–—]\h*((?:19|20)\d\d)$~u',' ($1–$2)',$vehicle);

  if ($vehicle!=='') $headline.=($strut?' ':' для ').$vehicle;
  $headline=rtrim($headline,' .').'.';
  $engine='';
  if ($filters && preg_match('~^Применимость: ([^\n,]+), двигатель ([A-Z0-9-]+), ([1-8],\d) л$~uD',$fit,$inline)
      && avito_norm($vehicle)===avito_norm($inline[1])) {
    $engine=$inline[2].' ('.str_replace(',','.',$inline[3]).' л)';
    $headline=rtrim($headline,'.').' с двигателем '.$engine.'.';
    $fit='';
  }

  $versions=[];
  $target=$excluded?'':$vehicle;
  if ($target!=='' && ($target==='VAG' || (preg_match(avito_title_make_pattern(),$target,$make) && $target===$make[0]))) $target='отдельные модели '.$target;
  if ($engine!=='') $target.=', двигатель '.$engine;
  $fitLines=preg_split('~\n(?:• )?~u',preg_replace('~^Применимость:\s*(?:• )?~u','',$fit));
  $fuel='';
  foreach ($fitLines as $line) {
    $line=trim($line);
    if ($line==='') continue;
    if (preg_match('~^(?:Бензиновые |Дизельные )?двигатели:$~iu',$line)) {
      $fuel=str_ireplace(['Бензиновые двигатели:', 'Дизельные двигатели:', 'Двигатели:'],['бензин','дизель',''],$line);
      continue;
    }
    if (preg_match('~(?:19|20)\d\d|двигател|\d[.,]\d л\b~iu',$line)) {
      $versions[]=$line.($fuel!==''?', '.$fuel:'');
    } elseif ($target==='') $target=$line;
    elseif (avito_norm($target)!==avito_norm($line)) $versions[]=$line;
  }
  if (!$excluded && !$versions && $engine==='') {
    $versions=avito_wb_ranges($text,$vehicle);
    if (!$versions && $years!=='') $versions=array_slice(explode("\n✅ ",$years),1);
  }
  foreach ($versions as $key=>$version) {
    $versions[$key]=str_ireplace(['hatchback','sedan','universal'],['хэтчбек','седан','универсал'],$version);
    if (preg_match('~(19\d\d|20\d\d)–(19\d\d|20\d\d)~u',$version,$dates))
      $target=trim(str_replace([$dates[0],$dates[1].'-'.$dates[2]],'',$target),' ,');
  }
  $target=trim(str_replace('()','',$target));
  $target=avito_copy_fit($target,$versions);
  $opening=rtrim($headline,'.');
  if ($prefix!=='') $opening.=' — '.$prefix;
  if ($disc && $pair && $prefix!=='') unset($tech['Количество в комплекте']);
  // Do not immediately repeat the noun at the start of the next sentence.
  foreach (['Шаровая опора','Стойки','Стойка','Клипса','Крышка','Термостат','Подшипник','Втулки','Насос','Трос','Шланг','Рычаг','Датчик'] as $noun) {
    if (!str_starts_with($opening,$noun.' ') || !str_starts_with($intro,$noun.' ')) continue;
    $verb=mb_substr($intro,mb_strlen($noun)+1);
    if (preg_match('~^[а-яё]+(?:ет|ит|ют|ат|ят|ут)\h~u',$verb)) $intro=mb_strtoupper(mb_substr($verb,0,1)).mb_substr($verb,1);
    break;
  }
  $blocks=['🛠️ '.$opening.($filters?' — ':'. ').$intro];
  if ($kit) {
    $lines=[];
    foreach ($kit as $component=>$qty) $lines[]="- ✅ $component — $qty шт.";
    $blocks[]='📦 Что входит'.($new?' (всё новое)':'').":\n".implode("\n",$lines);
  }
  $blocks[]=($isSet?'🚗':'📌').' Совместимость: '.($target!==''?rtrim($target,' .').'. ':'').$check;
  if ($versions) {
    $hasYears=preg_match('~(?:19|20)\d\d~',implode(' ',$versions));
    $blocks[]=($hasYears?'📅 Годы выпуска и модификации:':'📅 Модификации:')."\n- ✅ ".implode("\n- ✅ ",$versions);
  }
  if (preg_match('~(?:В комплекте две стойки|В наборе четыре колодки|В наборе две бескаркасные щётки)~u',$intro)) unset($tech['Количество в комплекте']);
  $spec=avito_copy_specs($tech,$disc,$strut,$pair,$name);
  if (!$kit && ($new || ($s['condition']??'')==='Б/у')) $spec[]='- ✅ Состояние: '.($new?'новое':'б/у');
  $manufacturer=$manufacturerName!==''?'Производитель: '.$manufacturerName.($country!==''?' ('.$country.')':''):($country!==''?'Страна производства: '.$country:'');
  if ($strut && $manufacturer!=='') $spec[]='- ✅ '.$manufacturer;
  if ($spec) $blocks[]=($kit?'⚙️':'📦')." Характеристики:\n".implode("\n",$spec);
  $numberLines=[];
  if ($skuLine!=='') $numberLines[]=($isSet?'🔧 Артикул комплекта: ':'🔧 Артикул: ').substr($skuLine,strlen('Артикул: '));
  if ($oemLine!=='') $numberLines[]=avito_originals_line(explode(', ',explode(': ',$oemLine,2)[1]));
  if ($numberLines) $blocks[]=implode("\n",$numberLines);
  $identity=[];
  if (!$strut && $manufacturer!=='') $identity[]=$manufacturer.'.';
  if ($new && $origin==='Аналог' && !($strut && $pair))
    $identity[]=$kit?'В набор входят аналоги штатных деталей.':($disc && $pair?'Аналоги штатных дисков.':'Аналог штатной детали.');
  if ($kit && ($s['condition']??'')==='Б/у') $identity[]='Состояние: б/у.';
  if ($identity) $blocks[]=($manufacturer!=='' && !$strut?'🏭 ':'').implode(' ',$identity);
  $blocks[]=($s['contact_method']??'')==='По телефону'
    ? '📞 Позвоните через Авито, если нужно уточнить детали или проверить совместимость.'
    : '📩 Напишите, если нужно уточнить детали или проверить совместимость с вашим авто.';
  return avito_description_limit(implode("\n\n",$blocks),AVITO_DESC_MAX);
}

/** Товарные коды хранятся строками, включая ведущие нули. */
function avito_code_value(string $kind, string $raw): string {
  $value = preg_split('~\s+[—–-]\s+~u', $raw, 2)[0];
  $value = preg_replace('~^\s+|\s+$~u', '', $value);
  if ($kind === 'TNVED') {
    $value = preg_replace('~[\s\x{00A0}]+~u', '', $value);
    return $value !== '0000000000' && preg_match('~^[0-9]{10}$~D', $value) ? $value : '';
  }
  if (mb_strtolower($value) === 'не требуется') return 'Не требуется';
  // Spreadsheet and seller copy often put non-breaking spaces around dots.
  // Never join separate numbers or guess a missing digit.
  $value = preg_replace('~\h*\.\h*~u', '.', $value);
  if (preg_match('~^[0-9]{9}$~D', $value)) $value = substr($value, 0, 2) . '.' . substr($value, 2, 2) . '.' . substr($value, 4, 2) . '.' . substr($value, 6);
  return $value !== '00.00.00.000' && preg_match('~^[0-9]{2}\.[0-9]{2}\.[0-9]{2}\.[0-9]{3}$~D', $value) ? $value : '';
}

function avito_code_pair(string $tnved, string $okpd2): array {
  if (trim($tnved) === '' && trim($okpd2) === '') return [];
  $tnved = avito_code_value('TNVED', $tnved);
  $okpd2 = avito_code_value('OKPD2', $okpd2);
  if ($tnved === '') throw new DomainException('ТН ВЭД: нужен один код из 10 цифр.');
  if ($okpd2 === '') throw new DomainException('ОКПД 2: укажите код из классификатора или «Не требуется», если это разрешено Авито для данного ТН ВЭД.');
  return ['TNVED' => $tnved, 'OKPD2' => $okpd2];
}

/** An untouched template row may contain just one known code. Do not turn
 * unchanged marketplace values into owner overrides on a bulk round trip. */
function avito_import_code_pair(array $product, string $tnved, string $okpd2): array {
  if (trim($tnved)==='' && trim($okpd2)==='') return [];
  $values=avito_codes($product)['values'];
  if (trim($tnved)===($values['TNVED'] ?? '') && trim($okpd2)===($values['OKPD2'] ?? '')) return [];
  $pair=avito_code_pair($tnved,$okpd2);
  return $pair===$values ? [] : $pair;
}

/** Read facts in seller priority order. Old bindings remain visible to diagnostics only. */
function avito_product_sources(array $product, ?array &$unavailable = null): array {
  $id = (int)($product['id'] ?? 0);
  $sources = $product['_mp_sources'] ?? ($id ? (mp_product_sources([$id],withWbDescription:true)[$id] ?? []) : []);
  $out = $unavailable = [];
  foreach (['wb','ozon','ymarket'] as $market) {
    if (!isset($sources[$market])) continue;
    $facts = $sources[$market];
    $external = (string)($product['market_ids'][$market] ?? $facts['external_id'] ?? '');
    $shop = (int)($product['market_shops'][$market] ?? $facts['shop_id'] ?? 0);
    $missing = $facts['missing'] ?? ($external !== '' && isset(setting_global("mp_missing_ids.$shop.$market")[$external]));
    if ($missing || (isset($facts['external_id'],$product['market_ids']) && (string)$facts['external_id'] !== (string)($product['market_ids'][$market] ?? ''))
        || (isset($facts['shop_id']) && (int)$facts['shop_id'] !== $shop)) {
      $unavailable[$market] = $facts;
      continue;
    }
    $out[$market] = $facts;
  }
  return $out;
}
/** Only for the owner's code review. A shared barcode is evidence, never a new binding. */
function avito_wb_code_matches(array $p): array {
  $sources = avito_product_sources($p, $unavailable);
  if (isset($sources['wb']) || isset($unavailable['wb']) || !isset($sources['ymarket']['shop_id'])) return [];
  require_once __DIR__.'/mp_identity.php';
  $ym = $sources['ymarket'];
  $gtins = mp_verified_gtins(mp_fact_values($ym['attributes']['trade-ean'] ?? []));
  if (!$gtins) return [];
  $shop = (int)$ym['shop_id'];
  $missing = setting_global("mp_missing_ids.$shop.wb") ?: [];
  $matches = [];
  // Avoid decoding the whole WB catalogue. A suffix only shortlists rows for exact GTIN verification.
  $probe = count($gtins) === 1 ? ' AND instr(c.payload,?)>0' : '';
  $args = [$shop, $p['id']];
  if ($probe !== '') $args[] = substr($gtins[0], -8);
  foreach (q("SELECT i.product_id, i.external_id, i.offer_code, c.payload
      FROM mp_product_ids i JOIN mp_product_content c
      ON c.product_id=i.product_id AND c.market=i.market AND c.external_id=i.external_id
      WHERE i.shop_id=? AND i.market='wb' AND i.retired=0 AND i.product_id<>?
      $probe", $args) as $row) {
    if (isset($missing[$row['external_id']])) continue;
    $facts = json_decode($row['payload'], true);
    $wbCodes = mp_verified_gtins(mp_fact_values($facts['attributes']['trade-ean'] ?? []));
    if (!array_intersect($gtins, $wbCodes)) continue;
    $codes = [];
    foreach (['TNVED','OKPD2'] as $kind) {
      foreach (mp_fact_values($facts['codes'][$kind] ?? []) as $raw) {
        $code = avito_code_value($kind, $raw);
        if ($code !== '') $codes[$kind][] = $code;
      }
    }
    unset($row['payload']);
    $matches[] = $row + ['codes'=>$codes];
  }
  return $matches;
}

/** Compare identity fields as sets. Neither response order nor prices change a part's identity. */
function avito_review_identity(array $attributes): array {
  $result=[];
  foreach ($attributes as $label=>$raw) {
    $label=(string)$label;
    static $keys=[];
    if (count($keys)>8192) $keys=[];
    if (!isset($keys[$label])) {
      $kind=avito_oem_kind($label);
      $key=$kind?'number'.$kind:avito_part_attribute_kind($label);
      if ($key==='' && in_array(avito_attr_key($label),['tradeean','ean','gtin','штрихкод','комплектация'],true)) $key=avito_attr_key($label);
      $keys[$label]=$key;
    }
    $key=$keys[$label];
    if ($key==='') continue;
    foreach (mp_fact_values($raw) as $value) $result[$key][$value]=$value;
  }
  ksort($result);
  foreach ($result as &$values) sort($values,SORT_STRING);
  return $result;
}

/** Codes and consent use the same labelled fields. Reuse only an exact match,
 * bounded to one card so long descriptions do not accumulate in memory. */
function avito_labelled_fields(array $p): array {
  static $last=null, $fields=[];
  $text=($p['description']??'')."\n".($p['short']??'');
  if ($last!==$text) {
    $fields=mp_labelled_product_fields($text);
    $last=$text;
  }
  return $fields;
}

/** A manual decision belongs to a product and the facts reviewed, not the next product under a recycled SKU. */
function avito_code_context(array $p): string {
  $bindings=[];
  $sources=avito_product_sources($p,$unavailable);
  foreach (($p['market_ids']??[])+$sources+$unavailable as $market=>$_) {
    $facts=$sources[$market]??[];
    $bindings[$market]=[(int)($p['market_shops'][$market]??$facts['shop_id']??0),(string)($p['market_ids'][$market]??$facts['external_id']??'')];
    if (isset($unavailable[$market])) $bindings[$market]['missing']=true;
    $bindings[$market][]=(string)($facts['offer_code']??'');
    $bindings[$market][]=avito_review_identity($facts['attributes']??[]);
    $docs=[];
    foreach ($facts['documents']??[] as $record) {
      $doc=[(string)($record['kind']??''),(string)($record['number']??''),(string)($record['status']??''),(string)($record['expires']??'')];
      if (!empty($record['starts'])) $doc[]=(string)$record['starts'];
      $docs[serialize($doc)]=true;
    }
    ksort($docs);
    $bindings[$market][]=array_keys($docs);
    foreach (['TNVED','OKPD2'] as $kind) {
      $set=[];
      foreach ($sources[$market]['codes'][$kind]??[] as $raw) {
        $value=avito_code_value($kind,(string)$raw);
        if ($value!=='') $set[$value]=$value;
      }
      sort($set,SORT_STRING);
      $bindings[$market][]=$set;
    }
  }
  ksort($bindings);
  $local=product_trade_code_values($p['attrs']??[]);
  ksort($local);
  $named=avito_labelled_fields($p);
  static $names=null;
  if ($names===null) {
    $names=[];
    foreach (attributes_all() as $attribute) {
      $label=attr_name($attribute);
      if (avito_oem_kind($label) || avito_part_attribute_kind($label) || mp_regulatory_kind($label)) $names[$attribute['code']]=$label;
    }
  }
  foreach ($p['attrs']??[] as $key=>$value) if (isset($names[$key])) $named=mp_merge_named_values($named,[$names[$key]=>$value]);
  $labels=$named?mp_product_facts($named)['codes']:[];
  foreach ($labels as &$values) sort($values,SORT_STRING);
  return hash('sha256',serialize([(int)$p['id'],(string)$p['sku'],(int)($p['brand_id']??0),
    (int)($p['category_id']??0),(string)($p['oem']??''),$local,$bindings,avito_review_identity($named),
    $labels,(string)($p['cert_no']??'')]));
}

/** The first seller with a code must give one unambiguous value.
 * A disagreement with a lower-priority seller remains visible in the audit. */
function avito_codes(array $p): array {
  $saved = setting_raw('avito_product_codes')[(int)$p['id']] ?? null;
  $online=avito_online_override($p);
  if ($online) $saved=$online;
  $stale = is_array($saved) && (($saved['sku'] ?? null) !== (string)$p['sku']
    || ($saved['context'] ?? '') !== avito_code_context($p));
  $manual = [];
  if (is_array($saved) && !$stale) {
    try {
      $manual = avito_code_pair((string)($saved['TNVED'] ?? ''), (string)($saved['OKPD2'] ?? ''));
    } catch (DomainException $ignored) {}
  }

  $sources = avito_product_sources($p, $unavailable);
  $legacy = product_trade_code_values($p['attrs'] ?? []);
  // A copied seller description can outlive a removed link.
  $labels = $unavailable ? ['TNVED'=>[], 'OKPD2'=>[]] : mp_product_facts(avito_labelled_fields($p))['codes'];
  $sources['Каталог']['codes'] = [
    'TNVED' => isset($legacy['trade-tnved']) ? [$legacy['trade-tnved']] : $labels['TNVED'],
    'OKPD2' => isset($legacy['trade-okpd2']) ? [$legacy['trade-okpd2']] : $labels['OKPD2'],
  ];
  $names = ['TNVED'=>'ТН ВЭД', 'OKPD2'=>'ОКПД 2'];
  $options = $byMarket = $values = $conflicts = $origins = $alternatives = $warnings = [];
  foreach ($unavailable as $market=>$_) {
    $warnings[] = 'Изменилась привязка или товар отсутствует в последнем полном ответе '.mp_source_label($market).'. Данные этого источника пропущены.';
  }
  foreach ($sources as $market=>$facts) {
    foreach ($names as $kind=>$label) {
      if ($market === 'Каталог' && !empty($options[$kind])) continue;
      foreach ($facts['codes'][$kind] ?? [] as $raw) {
        $value = avito_code_value($kind, (string)$raw);
        // An exemption must be confirmed by the owner and allowed by the active schema.
        if ($value === '' || $value === 'Не требуется') continue;
        if ($market === 'ozon' && in_array($value, $facts['ozon_default_codes'][$kind] ?? [], true)) continue;
        $byMarket[$market][$kind][$value] = $value;
        $options[$kind][$value][$market] = $market;
      }
    }
  }
  foreach ($names as $kind=>$label) {
    $codes = array_map('array_values', $options[$kind] ?? []);
    if ($manual) {
      $values[$kind] = $manual[$kind];
      $origins[$kind] = ['Владелец'];
    } else {
      $other = $kind === 'TNVED' ? 'OKPD2' : 'TNVED';
      foreach ($byMarket as $market=>$fields) {
        if (empty($fields[$kind])) continue;
        // Don't build an unreported pair from sellers who disagree on the other half.
        $incompatible = false;
        foreach ($byMarket as $earlier=>$prior) {
          if ($earlier === $market) break;
          if (empty($prior[$other])) continue;
          $incompatible = !empty($fields[$other]) && (count($fields[$other]) !== 1 || !array_intersect_key($prior[$other], $fields[$other]));
          break;
        }
        if ($incompatible) {
          $warnings[] = $label.' из '.mp_source_label($market).' пропущен. Источники расходятся по коду «'.$names[$other].'».';
          continue;
        }
        $value = reset($fields[$kind]);
        $current = ($sources[$market]['attributes_complete'] ?? true)
          || ($market==='wb' && ($sources[$market]['wb_direct_codes'][$kind] ?? null)===$value);
        if (count($fields[$kind]) !== 1 || (count($codes)>1 && !$current)) {
          $conflicts[$kind] = $codes;
          break;
        }
        $values[$kind] = $value;
        $origins[$kind] = $codes[$value];
        break;
      }
    }
    if (!isset($values[$kind])) continue;
    $value = $values[$kind];
    $rest = array_diff_key($codes, [$value=>true]);
    if (!$rest) continue;
    $alternatives[$kind] = [$value=>$origins[$kind]] + $rest;
    $details = [];
    foreach ($rest as $number=>$markets) $details[] = $number.' ('.implode(', ', array_map('mp_source_label',$markets)).')';
    $warnings[] = 'Расхождение по коду «'.$label.'». Выбран '.$value.' ('.mp_source_label($origins[$kind][0]).'). Другие значения — '.implode(', ', $details).'.';
  }

  $pair = count($values) === 2 ? $values : [];
  $source = match (true) {
    (bool)$online => 'Онлайн-таблица Авито',
    (bool)$manual => 'Подтверждено в админке',
    (bool)$conflicts => 'Источник передал разные коды или неполные данные. Сверьте их с документами товара.',
    (bool)$alternatives => 'Использован приоритет источников',
    (bool)$pair => 'Данные площадок и карточки товара',
    (bool)$values => 'Найден один код',
    default => 'Коды пока не получены',
  };
  if ($stale) $source = 'Состав данных изменился. Прежнее подтверждение кодов не применяется. '.$source;
  return compact('values','pair','source','conflicts','origins','alternatives','warnings') + ['stale_manual'=>$stale];
}

/** Reject invalid dates instead of letting strtotime roll 31 February over to March. */
function avito_document_date_valid(string $date, bool $end, ?int &$nextChange = null): bool {
  if ($date === '') return true;
  if (!preg_match('~^(\d{4})-(\d{2})-(\d{2})(?:[T ](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:0\d|1[0-4]):?[0-5]\d)?)?$~D', $date, $m)
      || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return false;
  $timestamp = strtotime($date);
  if ($timestamp === false) return false;
  // A date without time includes the entire last day. Keep precise API timestamps.
  if ($end) $timestamp = strlen($date) === 10 ? strtotime('+1 day',$timestamp) : $timestamp + 1;
  $upcoming = $timestamp > time();
  if ($upcoming) $nextChange = min($nextChange ?? PHP_INT_MAX, $timestamp);
  return $end ? $upcoming : !$upcoming;
}

/** Keep the strongest verified source per document type and all its valid numbers. */
function avito_documents(array $p, ?array &$review = null): array {
  $out=[];$lists=['Certificate'=>[],'Declaration'=>[]];
  $split=fn($v)=>array_values(array_filter(array_map('trim',preg_split('~[,;\r\n]+~u',(string)$v)?:[])));
  foreach(['Certificate'=>['Номер сертификата','Номер сертификата соответствия','Сертификат соответствия','Certificate'],'Declaration'=>['Номер декларации','Номер декларации о соответствии','Декларация соответствия','Declaration']] as $tag=>$names) foreach($split(avito_attr($p,$names)??'') as $v) $lists[$tag][]=$v;
  // Explicit document numbers in the admin description are a secondary source, not a guessed certificate.
  $plain=html_entity_decode(strip_tags(preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu',"\n",(string)($p['description']??''))),ENT_QUOTES|ENT_HTML5,'UTF-8');
  foreach(preg_split('~\R~u',$plain)?:[] as $line) if(preg_match('~^\s*[-•*]?\s*(?:номер\s+)?(сертификат(?:\s+соответствия)?|деклараци[яи](?:\s+о?\s*соответстви[яи])?)\s*[:=]\s*(.+?)\s*$~iuD',$line,$m)) {
    $tag=preg_match('~^сертификат~iu',$m[1])?'Certificate':'Declaration';
    foreach($split($m[2]) as $v)if(preg_match('~\d~u',$v)&&!preg_match('~https?://|<|>~iu',$v))$lists[$tag][]=$v;
  }
  $url=(string)($p['cert_url']??'');
  foreach($split($p['cert_no']??'') as $number) {
    if(preg_match('~(?:^|\s)[ДD][\-–]|^Декларация~iu',$number))$lists['Declaration'][]=$number;
    elseif(preg_match('~(?:^|\s)[СC][\-–]|^Сертификат~iu',$number))$lists['Certificate'][]=$number;
    elseif(str_contains($url,'/rds/declaration/'))$lists['Declaration'][]=$number;
    elseif(str_contains($url,'/rss/certificate/'))$lists['Certificate'][]=$number;
  }
  $sources = avito_product_sources($p, $unavailable);
  $blocked = $unknown = $approved = $groups = $origins = $warnings = [];
  $nextChange = null;
  $failed = ($sources['wb']['wb_verdict']['status'] ?? null) === 2;
  // Do not resurrect the cached copy of a missing seller's document from the description.
  foreach ($unavailable as $facts) foreach ($facts['documents'] ?? [] as $doc) {
    $unknown[cert_number_key($doc['number'] ?? '')] = true;
  }
  foreach ($sources as $market=>$facts) foreach ($facts['documents'] ?? [] as $document) {
    $kind = $document['kind'] ?? '';
    $number = trim((string)($document['number'] ?? ''));
    $key = cert_number_key($number);
    if ($key === '') continue;
    $status = mb_strtolower(trim((string)($document['status'] ?? '')));
    if (!avito_document_date_valid(trim((string)($document['starts'] ?? '')), false, $nextChange)
        || !avito_document_date_valid(trim((string)($document['expires'] ?? '')), true, $nextChange)) {
      $blocked[$key] = true;
      $warnings[] = 'Документ из '.mp_source_label($market).' пропущен. Проверьте начало и конец срока действия.';
      continue;
    }
    // A missing link cannot cancel a positive verdict. Revocation or rejection always wins.
    if ($status !== 'approved' || !isset($lists[$kind])) {
      if (in_array($status,['','listed','link:unknown','ymarket:unknown','ymarket:ambiguous','ozon:unknown','unknown'],true)) {
        $unknown[$key] = true;
      } else {
        $blocked[$key] = true;
        $warnings[] = 'Документ из '.mp_source_label($market).' не прошёл проверку. Сверьте статус документа и его привязку.';
      }
      continue;
    }
    if (isset($approved[$key]) && $approved[$key] !== $kind) {
      $blocked[$key] = true;
      $warnings[] = 'Тип документа с одним номером различается на площадках. Номер пропущен.';
    }
    $approved[$key] = $kind;
    // A positive verdict for an individual WB attachment cannot cancel a failed card check.
    if ($failed && $market === 'wb') continue;
    $groups[$kind][$market][] = $number;
  }
  $unverified = array_diff_key($unknown, $approved);
  $blocked += $unverified;
  if ($unverified) $warnings[] = 'У части документов нет подтверждённой привязки к товару. Эти номера пропущены.';
  foreach ($lists as $tag=>$local) {
    if (!$failed) $groups[$tag]['Каталог'] = $local;
    $chosen = [];
    foreach ($groups[$tag] ?? [] as $market=>$values) {
      $valid = [];
      foreach ($values as $number) {
        $key = cert_number_key($number);
        $type = mp_document_kind($number);
        if (($type !== '' && $type !== $tag) || isset($valid[$key]) || isset($blocked[$key]) || mb_strlen($number) < 5
            || !preg_match('~\d~u', $number) || preg_match('~https?://|<|>|^(?:нет|не требуется|не указан|n/a|none|0+)(?:\s|$)~iu', $number)) continue;
        $valid[$key] = $number;
      }
      if (!$valid) continue;
      if ($chosen) {
        if (array_diff_key($valid, $chosen)) {
          $label = $tag === 'Certificate' ? 'сертификаты' : 'декларации';
          $warnings[] = 'Для поля «'.$label.'» использованы документы из '.mp_source_label($origins[$tag]).'. В источнике «'.mp_source_label($market).'» есть другие номера.';
        }
        continue;
      }
      ksort($valid, SORT_STRING);
      $chosen = $valid;
      $origins[$tag] = $market;
      $value = implode(', ', $chosen);
      if (mb_strlen($value) <= 500) $out[$tag] = $value;
      else $warnings[] = 'Список номеров документов длиннее 500 знаков. Проверьте документы по этой модели.';
      if ($market === 'Каталог') $warnings[] = 'Номер документа взят из карточки сайта. Проверьте срок действия и применимость к этой модели.';
    }
  }
  $hold = $failed && !$out
    ? 'Wildberries не подтвердил документы карточки. В других магазинах нет проверенного документа. Сверьте номер и статус у продавца.'
    : '';
  $review = compact('origins','warnings','hold','nextChange');
  return $out;
}

/** A marking requirement, a GTIN and a confirmation of reporting to GIS are separate facts. */
function avito_marking_state(array $p): array {
  $sources = avito_product_sources($p);
  $wb = $sources['wb'] ?? [];
  $ozon = $sources['ozon'] ?? [];
  $required = $wb['wb_need_kiz'] ?? null;
  $flags = [];
  if (is_bool($required)) $flags[(int)$required] = true;
  if (!empty($ozon['ozon_marking_required_pending'])) $flags[1] = true;
  $candidates = [];
  $complete = ($ozon['ozon_marking_complete'] ?? false) === true;
  foreach ($ozon['ozon_marking'] ?? [] as $record) {
    $flag = $record['is_marking'] ?? null;
    if (is_bool($flag)) $flags[(int)$flag] = true;
    if ($flag !== true || empty($record['gtins']) || !empty($record['validation_statuses']) ||
        in_array($record['blocked_status'] ?? '', ['HIDDEN','HIDE_SOON'], true)) $complete = false;
    foreach ($record['gtins'] ?? [] as $code) $candidates[] = $code;
  }
  $required = isset($flags[1]);
  $conflict = count($flags) > 1;
  $gtins = [];
  if ($required && !$conflict) {
    // Only an explicit slot from the API. Never expand trade-ean, size SKUs or a seller's text.
    $values = !empty($wb['wb_gtin']) ? [$wb['wb_gtin']] : ($complete ? $candidates : []);
    foreach ($values as $code) {
      if (!is_string($code) || !preg_match('~^(?:[0-9]{8}|[0-9]{12,14})$~D',$code) || !($valid=mp_verified_gtins([$code]))) {
        $gtins = [];
        break;
      }
      $gtins[$valid[0]] = $valid[0];
    }
    sort($gtins, SORT_STRING);
  }
  $warning = match (true) {
    $conflict => 'Площадки расходятся по требованию маркировки. Сверьте «Честный знак» и GTIN товара.',
    $required => 'Требуется маркировка. Проверьте нанесение и передачу сведений в ГИС мониторинга. «Честный знак» автоматически не подтверждается.',
    default => '',
  };
  // The absence of a seller declaration (kizMarked=false) does not prove the product is unmarked.
  $canExempt = !$required && ($wb['wb_verdict']['status'] ?? null) !== 2;
  return ['gtin'=>implode(', ', $gtins), 'can_exempt'=>$canExempt, 'warning'=>$warning];
}

function avito_documents_context(array $p, array $category, array $fields, array $documents, array $codes): string {
  $tags = avito_schema_document_tags($fields);
  if (!in_array('NoDocuments', $tags, true)) return '';
  if (!avito_marking_state($p)['can_exempt']) return '';
  $relevant = array_filter($fields, static fn($field) => isset($tags[$field['tag']]));
  $marking = [];
  foreach ($relevant as $field) if ($tags[$field['tag']] === 'Marking') {
    $marking[$field['tag']] = avito_marking_value($p, $field['label'] ?? $field['tag']);
  }
  $documents = array_map(static function (string $value): array {
    $numbers = explode(', ', $value);
    sort($numbers, SORT_STRING);
    return $numbers;
  }, $documents);
  // A change of order in the WB array does not change the set of conflicting codes.
  foreach ($codes[1]??[] as $kind=>$variants) {
    ksort($variants,SORT_STRING);
    foreach ($variants as &$vendors) sort($vendors,SORT_STRING);
    unset($vendors);
    $codes[1][$kind]=$variants;
  }
  $context = [
    $p['id'], $p['sku'], $p['name'], $p['category_id'], $category['leaf'], $category['choose'] ?? [],
    $category['field_fixed'] ?? [], $category['field_map'] ?? [], $documents, $codes, $marking, $relevant,
  ];
  // An exemption cannot follow a recycled external ID, another shop, or a changed part.
  $context['part']=avito_code_context($p);
  return hash('sha256', serialize($context));
}

function avito_documents_confirmed(int $id, string $context): bool {
  $record = setting_raw('avito_no_documents')[$id] ?? [];
  if ($context==='' || empty($record['confirmed'])) return false;
  if (($record['context']??'')===$context) return true;
  $table=setting_raw('avito_online')['codes'][$id]??null;
  return !empty($table['confirmed']) && $table['confirmed']===$context && $table['original']===($record['context']??'');
}

function avito_save_documents_confirmation(array $ids, int $owner, bool $confirmed, string|array|null $expectedContext = null,array $filters=[]): int {
  // Recheck the actual document inputs without rendering titles, photos and XML for the batch.
  avito_catalog_reset();
  @ini_set('memory_limit','512M');
  $rows = products_all(true, true, $ids, false);
  if (!$ids || count($rows) !== count($ids)) throw new DomainException('Часть выбранных товаров не найдена. Обновите список.');
  $rules = avito_cat_rules();
  $leaves = avito_leaves();
  $sources = mp_product_sources($ids);
  $progress = $GLOBALS['avito_progress'] ?? null;
  $changes = [];
  foreach ($rows as $id => $p) {
    if ($progress && count($changes)%16===0) $progress('Проверяем документы', count($changes), count($rows));
    $p['_mp_sources'] = $sources[$id] ?? [];
    $cat = $rules[(int)$p['category_id']] ?? [];
    $leaf = $leaves[$cat['leaf'] ?? ''] ?? null;
    $fields = $leaf ? avito_schema_fields((string)$leaf['slug']) : [];
    if ($confirmed && !avito_marking_state($p)['can_exempt']) {
      throw new DomainException('Для товара «'.$p['sku'].'» требуется маркировка или не пройдена проверка документов. Сначала сверьте данные продавца.');
    }
    $codes = avito_codes($p);
    $context = $fields ? avito_documents_context($p,$cat,$fields,avito_documents($p),[$codes['values'],$codes['conflicts']]) : '';
    if ($confirmed && $context === '') throw new DomainException('Схема Авито для товара «' . $p['sku'] . '» не содержит поля подтверждения. Проверьте раздел и схему.');
    $batch = is_array($expectedContext);
    $expected = $batch ? ($expectedContext[$id] ?? null) : $expectedContext;
    if ($confirmed && $expectedContext !== null && (!is_string($expected) || !hash_equals($batch ? substr($context,0,24) : $context, $expected))) {
      throw new DomainException('Данные товара изменились. Сверьте коды и документы и подтвердите ещё раз.');
    }
    $changes[$id] = $confirmed ? ['confirmed' => true, 'context' => $context, 'owner' => $owner, 'at' => now()] : null;
  }
  db()->beginTransaction();
  try {
    avito_check_bulk_filters($ids,$filters);
    unset($GLOBALS['avtom_settings_cache']['avito_no_documents']);
    $records = (array)(setting_raw('avito_no_documents') ?: []);
    foreach ($changes as $id => $record) {
      if ($record === null) unset($records[$id]);
      else $records[$id] = $record;
    }
    setting_save('avito_no_documents', $records);
    avito_touch();
    db()->commit();
  } catch (Throwable $e) {
    db()->rollBack();
    unset($GLOBALS['avtom_settings_cache']['avito_no_documents'], $GLOBALS['avtom_settings_cache']['avito_feed_dirty']);
    throw $e;
  }
  return count($changes);
}
function avito_code_warning_text(): string {return 'Не заполнены ТН ВЭД и ОКПД 2. Проверьте коды по документам поставщика в разделе «Коды товара».';}
function avito_has_previous_listing(array $item): bool {return !empty($item['in_feed']) || !empty($item['avito_id']);}
/** Кэш схем, полученный с API, а не предположения о названиях XML-тегов. */
function avito_schema_fields(string $slug): array {
  $schemas=(array)(setting_raw('avito_field_schemas')?:[]);
  $fields=(array)($schemas[$slug]['fields']??[]);
  $indexed = $GLOBALS['avito_memo']['schemas'][$slug] ?? null;
  if ($indexed !== null) return $indexed;
  foreach($fields as &$f) {
    $f['_label_key']=avito_attr_key((string)($f['label']??$f['tag']??''));
    if(!isset($f['content'])||!is_array($f['content']))continue;
    foreach($f['content'] as &$rule) {
      $allowed=array_map('strval',array_column((array)($rule['values']??[]),'value'));
      if($allowed)$rule['_allowed']=array_fill_keys($allowed,true);
    } unset($rule);
  } unset($f);
  return $GLOBALS['avito_memo']['schemas'][$slug] = $fields;
}
function avito_parts_leaves(array $nodes, array $parents = []): array {
  $leaves = [];
  foreach ($nodes as $node) {
    $name = trim((string)($node['name'] ?? ''));
    if ($name === '') continue;
    $path = array_merge($parents, [$name]);
    $children = [];
    foreach ((array)($node['nested'] ?? []) as $child) {
      if (!is_array($child)) continue;
      if (isset($child['name'])) $children[] = $child;
      else foreach ($child as $group) foreach ((array)$group as $entry) if (is_array($entry)) $children[] = $entry;
    }
    if ($children) {
      $leaves += avito_parts_leaves($children, $path);
      continue;
    }
    $slug = (string)($node['slug'] ?? '');
    if (in_array('Запчасти и аксессуары', $path, true) && preg_match('~^[A-Za-z0-9_-]{1,100}$~D', $slug)) {
      $leaves[$slug] = implode(' → ', $path);
    }
  }
  return $leaves;
}

function avito_refresh_tree(): int {
  $response = avito_api('GET', '/autoload/v1/user-docs/tree');
  $leaves = avito_parts_leaves((array)($response['categories'] ?? []));
  if (!$leaves) throw new DomainException('API не вернул конечные разделы «Запчасти и аксессуары».');
  setting_save('avito_parts_tree', ['at' => now(), 'leaves' => $leaves]);
  return count($leaves);
}

function avito_schema_refresh(): array {
  $saved=(array)(setting_raw('avito_field_schemas')?:[]); $ok=0;$errs=[];
  foreach (avito_leaves() as $slug=>$leaf) {
    try { $r=avito_api('GET','/autoload/v1/user-docs/node/'.rawurlencode($slug).'/fields');
      if (empty($r['fields']) || !is_array($r['fields'])) throw new DomainException('Нет списка полей');
      $saved[$slug]=['at'=>now(),'fields'=>$r['fields']];$ok++;
    } catch(Throwable $e){$errs[]=$leaf['path'].': '.avito_human_error($e);}
  }
  setting_save('avito_field_schemas',$saved);avito_touch();return ['ok'=>$ok,'errors'=>$errs];
}
/** Плановая актуализация: не более двух устаревших схем за запуск, не в запросе админки. */
function avito_schema_refresh_pending(int $limit = 8): array {
  $saved=(array)(setting_raw('avito_field_schemas')?:[]);$leaves=avito_leaves();$wanted=[];
  foreach(avito_cat_rules() as $rule)if(empty($rule['off'])&&!empty($rule['leaf'])&&isset($leaves[$rule['leaf']]))$wanted[$rule['leaf']]=true;
  $attempt=(array)(setting_raw('avito_schema_attempt')?:[]);$updated=0;$errors=[];
  foreach(array_keys($wanted) as $slug){
    $at=strtotime((string)($saved[$slug]['at']??''))?:0;
    if($at>time()-7*86400 || (int)($attempt[$slug]??0)>time()-86400)continue;
    if($limit--<=0)break;
    $attempt[$slug]=time();
    try{$r=avito_api('GET','/autoload/v1/user-docs/node/'.rawurlencode($slug).'/fields',['timeout'=>8]);
      if(empty($r['fields'])||!is_array($r['fields']))throw new DomainException('API не вернул поля категории.');
      $saved[$slug]=['at'=>now(),'fields'=>$r['fields']];$updated++;
    }catch(Throwable $e){$errors[]=$slug.': '.avito_human_error($e);}
  }
  setting_save('avito_schema_attempt',$attempt);
  if($updated){setting_save('avito_field_schemas',$saved);avito_touch();}
  return ['ok'=>$updated,'errors'=>$errors];
}
/** Добавление нового раздела только по подтверждённой схеме API. */
function avito_custom_leaf(string $slug,array $response): array {
  if(!preg_match('~^[a-zA-Z0-9_-]{1,100}$~D',$slug)) throw new DomainException('Неверный идентификатор раздела API.');
  $fields=$response['fields']??[]; if(!$fields||!is_array($fields))throw new DomainException('API не вернул поля раздела.');
  $fixed=[];$choose=[];$optional=[];
  $hierarchy=['Category','GoodsType','ProductType','SparePartType','EngineSparePartType','BodySparePartType','TransmissionSparePartType','AccessoryType','AccessoriesType'];
  foreach($fields as $f){$rule=avito_schema_scalar_rule($f);if(!$rule)continue;$tag=$f['tag'];$optional[]=$tag;
    if(!in_array($tag,$hierarchy,true))continue;
    $vals=array_values(array_unique(array_filter(array_map('strval',array_column((array)($rule['values']??[]),'value')))));
    if(count($vals)===1)$fixed[$tag]=$vals[0];
    elseif($vals && (in_array($tag,['Category','GoodsType','ProductType'],true)||!empty($rule['required']))) $choose[]=['tag'=>$tag,'label'=>$f['label']??$tag,'values'=>$vals];
  }
  if(($fixed['Category']??'')!=='Запчасти и аксессуары')throw new DomainException('Нужен конечный раздел Авито «Запчасти и аксессуары» с однозначной категорией в схеме API.');
  return ['slug'=>$slug,'path'=>(string)($response['node']['name']??$slug),'fixed'=>$fixed,'choose'=>$choose,'optional'=>$optional];
}
function avito_add_leaf(string $slug): void {
  if(!preg_match('~^[a-zA-Z0-9_-]{1,100}$~D',$slug))throw new DomainException('Введите slug раздела из API Авито.');
  if(isset(avito_leaves()[$slug]))throw new DomainException('Раздел уже доступен. Используйте обновление полей.');
  $r=avito_api('GET','/autoload/v1/user-docs/node/'.rawurlencode($slug).'/fields');$leaf=avito_custom_leaf($slug,$r);
  $custom=(array)(setting_raw('avito_custom_leaves')?:[]);$custom[$slug]=$leaf;setting_save('avito_custom_leaves',$custom);
  $saved=(array)(setting_raw('avito_field_schemas')?:[]);$saved[$slug]=['at'=>now(),'fields'=>$r['fields']];setting_save('avito_field_schemas',$saved);avito_touch();
}
/** Только простые скалярные поля верхнего уровня. Сложные зависимости не угадываем. */
function avito_schema_scalar_rule(array $field): ?array {
  if (!preg_match('~^[A-Za-z][A-Za-z0-9_]*$~D',(string)($field['tag']??'')) || !empty($field['children'])) return null;
  if (!empty($field['feed_format']) && !in_array('xml', array_map('strtolower', (array)$field['feed_format']), true)) return null;
  foreach ($field['content']??[] as $c) if (in_array($c['field_type']??'', ['input','select'],true)) return $c;
  return null;
}
function avito_category_fixed_allowed(array $f): bool {
  // Не переносим разрешительные документы, номера, состояние или страну на всю категорию.
  return in_array($f['tag']??'', ['GoodsType','ProductType','SparePartType','BodySparePartType','EngineSparePartType','TransmissionSparePartType','AccessoryType','AccessoriesType'],true);
}
function avito_schema_dependency_matches(array $dep,array $ad): ?bool {
  if (!in_array($dep['clause'] ?? 'and', ['and', 'or'], true)) return null;
  $results=[];
  foreach ($dep['pairs']??[] as $pair) {
    $v=$ad[$pair['source_field_tag']??'']??null;
    if (is_array($v)) {
      $results[] = match ($pair['clause'] ?? '') {
        'empty' => !$v,
        'filled' => (bool)$v,
        // Для группы флажков важен любой отмеченный вариант из условия.
        'value' => (bool)array_intersect(array_filter($v, 'is_scalar'), array_map('strval', $pair['values'] ?? [])),
        default => null,
      };
      continue;
    }
    $results[]=match($pair['clause']??'') {'filled'=>$v!==null&&$v!=='','empty'=>$v===null||$v==='','value'=>in_array((string)$v,array_map('strval',$pair['values']??[]),true),default=>null};
  }
  if (!$results || in_array(null,$results,true)) return null;
  return ($dep['clause']??'and')==='or' ? in_array(true,$results,true) : !in_array(false,$results,true);
}
function avito_schema_rules_for_payload(array $rules, array $types, array $ad, ?bool &$ambiguous = null): ?array {
  $ambiguous = false;
  $matches = [];
  foreach ($rules as $rule) {
    if (!in_array($rule['field_type'] ?? '', $types, true)) continue;
    $required = !empty($rule['required']);
    foreach ($rule['dependencies'] ?? [] as $dependency) {
      $match = avito_schema_dependency_matches($dependency, $ad);
      if ($match === null) { $ambiguous = true; continue 2; }
      switch ($dependency['action'] ?? '') {
        case 'visible': if (!$match) continue 3; break;
        case 'hidden': if ($match) continue 3; break;
        case 'required': if ($match) $required = true; break;
        default: $ambiguous = true; continue 3;
      }
    }
    $match = $rule + ['_required' => $required];
    // Схемы запчастей содержат повторные правила для Title и Description.
    // У VideoURL последняя копия отличается только информационным текстом.
    if ($matches && array_diff_key($matches[0],['warnings'=>true]) === array_diff_key($match,['warnings'=>true])) continue;
    $matches[] = $match;
  }
  if (count($matches) > 1) $ambiguous = true;
  return !$ambiguous && count($matches) === 1 ? $matches[0] : null;
}

function avito_schema_active_rule(array $field, array $ad): ?array {
  return avito_schema_scalar_rule($field) ?
    avito_schema_rules_for_payload($field['content'] ?? [], ['input', 'select'], $ad) : null;
}

function avito_schema_is_checkbox(array $field): bool {
  if (!preg_match('~^[A-Za-z][A-Za-z0-9_]*$~D', (string)($field['tag'] ?? ''))) return false;
  $children = array_column((array)($field['children'] ?? []), 'tag');
  return $children === ['Option'] || (!$children && in_array('checkbox', array_column($field['content'] ?? [], 'field_type'), true));
}
function avito_schema_checkbox_options(array $field, array $ad): ?array {
  if (!avito_schema_is_checkbox($field)) return null;
  $rule = avito_schema_rules_for_payload($field['content'] ?? [], ['checkbox'], $ad);
  if (!$rule) return null;
  $values = array_column((array)($rule['values'] ?? []), 'value');
  if (!$values) {
    $child = avito_schema_rules_for_payload($field['children'][0]['content'] ?? [], ['input', 'select', 'checkbox'], $ad);
    $values = array_column((array)($child['values'] ?? []), 'value');
  }
  return $values ? array_map('strval', $values) : null;
}

function avito_schema_nested_problems(array $fields, array $ad): array {
  $problems = [];
  foreach ($fields as $field) {
    $tag = (string)($field['tag'] ?? '');
    $formats = array_map('strtolower', (array)($field['feed_format'] ?? []));
    if ($formats && !in_array('xml', $formats, true)) continue;
    $unsupported = !avito_schema_scalar_rule($field);
    if (!$unsupported) continue;
    $required = false;
    $maxCars = AVITO_CARS_MAX;
    foreach ($field['content'] ?? [] as $rule) {
      $conditional = false;
      foreach ($rule['dependencies'] ?? [] as $dep) {
        $matches = avito_schema_dependency_matches($dep, $ad);
        if (($dep['action'] ?? '') === 'required' && $matches !== false) $conditional = true;
        if ((($dep['action'] ?? '') === 'visible' && $matches === false) || (($dep['action'] ?? '') === 'hidden' && $matches === true)) continue 2;
      }
      $required = $required || !empty($rule['required']) || $conditional;
      if ($tag === 'CompatibleCars') $maxCars = min($maxCars, (int)($rule['values_range']['max'] ?? $maxCars));
    }
    if ($required && (!isset($ad[$tag]) || $ad[$tag] === '' || $ad[$tag] === [])) $problems[] = 'API: обязательное составное поле «' . ($field['label'] ?? $tag) . '» не заполнено.';
    if ($tag === 'CompatibleCars' && !empty($ad[$tag])) {
      if (!is_array($ad[$tag]) || count($ad[$tag]) > $maxCars) {
        $problems[] = 'API: проверьте список совместимости. Авито принимает до '.$maxCars.' автомобилей.';
        continue;
      }
      foreach ($ad[$tag] as $car) foreach (['Make','Model','Generation'] as $part) {
        if (!is_scalar($car[$part] ?? null) || trim((string)$car[$part]) === '') {
          $problems[] = 'API: для каждого совместимого автомобиля нужны марка, модель и поколение.';
          break 2;
        }
      }
    }
  }
  return $problems;
}

function avito_schema_number_tags(array $fields): array {
  static $previous = null, $result = [];
  if ($fields === $previous) return $result;
  $previous = $fields;
  return $result = avito_schema_number_tags_build($fields);
}
function avito_schema_number_tags_build(array $fields): array {
  $numbers = $originals = $inputs = [];
  foreach ($fields as $field) {
    if (!avito_schema_scalar_rule($field)) continue;
    $tag = $field['tag'];
    $inputs[$tag] = true;
    // AvitoId, Id, NumberRU and contacts are unrelated to the part number.
    if (in_array($tag, ['AvitoId','Id','NumberRU','Title','Price','Address','SellerAddressID','ContactPhone','Brand','OriginalVendor','Barcode','CodeGTIN'], true)) continue;
    $names = [$field['label'] ?? '', ...array_column($field['content'] ?? [], 'name_in_catalog')];
    foreach ($names as $label) {
      $key = avito_attr_key((string)$label);
      if (in_array($key,['номер','номердетали','номерзапчасти','артикул','артикулпродавца'],true)) $numbers[$tag]=true;
      if (in_array($key,['номероригинала','оригинальныйномер','оригинальныйномердетали','номероригинальнойдетали','номероригинальнойзапчасти','oemномероригинала','номероригиналаoem','номероригинальнойдеталиoem'],true)) $originals[$tag]=true;
    }
  }
  // GET /autoload/v1/user-docs/node/{slug}/fields for car parts. The label
  // of OEM is «Номер детали OEM» even when the listing calls it «Номер».
  // A standalone OEM field in an unrelated schema retains its own semantics.
  if (isset($inputs['OEM'],$inputs['OriginalOEM'])) return ['number'=>'OEM','original'=>'OriginalOEM'];
  if (isset($inputs['OriginalOEM'])) $originals['OriginalOEM']=true;
  if (isset($inputs['PartNumber'],$inputs['OriginalNumber'])) return ['number'=>'PartNumber','original'=>'OriginalNumber'];
  $number = count($numbers)===1 ? array_key_first($numbers) : null;
  $original = count($originals)===1 ? array_key_first($originals) : null;
  return ['number'=>$number===$original ? null : $number,'original'=>$original];
}

function avito_xml_numbers(array $ad,array $tags): array {
  return ['number'=>(string)($ad[$tags['number']??'']??''), 'original'=>(string)($ad[$tags['original']??'']??'')];
}

/** A catalogue number must not silently become an external ID or a stripped OEM. */
function avito_internal_number(string $sku): string {
  $sku=trim($sku);
  if (preg_match('~^(?=.*[a-zA-Z0-9])[a-zA-Z0-9-]{1,50}$~D',$sku)) return $sku;
  // Only delimiters of complete components are eligible. Cyrillic, spaces
  // and ambiguous options must be corrected at source, never guessed here.
  $value=str_replace(['/', '+', '.'], '-', $sku);
  return is_string($value) && preg_match('~^[a-zA-Z0-9][a-zA-Z0-9-]{0,48}[a-zA-Z0-9]$~D',$value)
    && !str_contains($value,'--') ? $value : '';
}

/** Run against all products even for a partial manual export. An unchanged
 * literal SKU wins over a different formatted one, never over a different product ID. */
function avito_number_collisions(iterable $rows): array {
  $seen=$conflicts=[];
  foreach ($rows as $row) {
    $sku=trim((string)$row['sku']);
    $number=avito_internal_number($sku);
    if ($number==='') continue;
    $key=strtoupper($number);
    $id=(int)$row['id'];
    $changed=$number!==$sku;
    if (isset($seen[$key])) {
      [$prior,$formatted]=$seen[$key];
      if ($formatted) $conflicts[$prior]=true;
      if ($changed) $conflicts[$id]=true;
    } else $seen[$key]=[$id,$changed];
  }
  return $conflicts;
}

/** Use the actual origin of the part. An OEM reference by itself proves nothing. */
function avito_part_origin(array $p,array $s): string {
  if (($s['condition']??'Новое')!=='Новое') return '';
  $names=['Происхождение','Оригинальность','Тип запчасти','Происхождение запчасти','Originality'];
  $decode=static function ($raw): string {
    return match(avito_attr_key(trim((string)$raw))) {
      'оригинал','оригинальнаязапчасть','оригинальнаядеталь','original'=>'Оригинал',
      'аналог','неоригинал','неоригинальнаязапчасть','неоригинальнаядеталь','aftermarket'=>'Аналог',
      'незнаю'=>'Не знаю',
      default=>'',
    };
  };
  static $keys;
  $keys ??= array_flip(array_map('avito_attr_key',$names));
  foreach (avito_product_sources($p) as $facts) {
    $found=[];
    foreach ($facts['attributes']??[] as $label=>$values) {
      if (!isset($keys[avito_attr_key($label)])) continue;
      foreach (mp_fact_values($values) as $value) if ($v=$decode($value)) $found[$v]=true;
    }
    if ($found) return count($found)===1 ? array_key_first($found) : 'Не знаю';
  }
  $local=$decode(avito_attr($p,$names));
  return $local!=='' ? $local : ($s['parts_origin']??'');
}

/** Названия характеристик разных импортов. Используем только при наличии поля в схеме API. */
function avito_schema_attr_aliases(string $tag): array {
  return match($tag) {
    'RimDiameter'=>['Диаметр обода','Посадочный диаметр','Диаметр колесного диска'],
    'RimWidth'=>['Ширина обода','Ширина колесного диска'],
    'RimBoltsDiameter'=>['Диаметр расположения отверстий под болты','Диаметр расположения отверстий','PCD'],
    'RimBoltsCount','RimBoltsNumber'=>['Количество крепежных отверстий','Количество болтовых отверстий','Количество отверстий'],
    'RimOffset'=>['Вылет диска','Вылет','ET'],
    'RimCenterBore','RimDIA'=>['Диаметр центрального отверстия','DIA','Диаметр центрирования'],
    'RimType'=>['Тип колесного диска','Тип диска'],
    'TireSectionWidth'=>['Ширина профиля','Ширина шины'],
    'TireAspectRatio'=>['Высота профиля','Профиль шины'],
    default=>[],
  };
}
function avito_schema_classification_tags(array $fields): array {
  static $previous = null, $result = [];
  if ($fields === $previous) return $result;
  $previous = $fields;
  return $result = avito_schema_classification_tags_build($fields);
}
function avito_schema_classification_tags_build(array $fields): array {
  $tags = [];
  foreach ($fields as $field) {
    if (!avito_schema_scalar_rule($field)) continue;
    $tag = $field['tag'];
    foreach ([$tag, (string)($field['label'] ?? '')] as $name) {
      $kind = mp_regulatory_kind($name);
      if (in_array($kind, ['TNVED', 'OKPD2'], true)) $tags[$tag] = $kind;
    }
  }
  return $tags;
}

function avito_schema_document_tags(array $fields): array {
  static $previous = null, $result = [];
  if ($fields === $previous) return $result;
  $previous = $fields;
  return $result = avito_schema_document_tags_build($fields);
}
function avito_schema_document_tags_build(array $fields): array {
  $out = [];
  foreach ($fields as $field) {
    $tag = (string)($field['tag'] ?? '');
    if (!preg_match('~^[A-Za-z][A-Za-z0-9_]*$~D', $tag)) continue;
    $label = (string)($field['label'] ?? '');
    $formats = array_map('strtolower', (array)($field['feed_format'] ?? []));
    if ($formats && !in_array('xml', $formats, true)) continue;
    $fieldNames = [$tag, $label, ...array_column($field['content'] ?? [], 'name_in_catalog')];
    $confirmation = preg_grep('~^(?:NoDocuments(?:Required)?)$|документ.*(?:не требуют(?:ся)?|не нужны)~iu', $fieldNames);
    if ($confirmation) {
      $out[$tag] = 'NoDocuments';
      continue;
    }
    if (!avito_schema_scalar_rule($field)) continue;
    $kind = '';
    foreach ($fieldNames as $name) {
      $kind = mp_regulatory_kind((string)$name);
      if ($kind !== '') break;
    }
    if (in_array($tag, ['Certificate', 'Declaration'], true)) $kind = $tag;
    if (in_array($tag, ['MarkingCode', 'ProductMarkingCode'], true)) $kind = 'Marking';
    if (in_array($kind, ['Certificate', 'Declaration', 'Marking'], true)) $out[$tag] = $kind;
  }
  return $out;
}

function avito_indexed_attribute(array $index, string ...$labels): ?string {
  $candidates = [];
  foreach (array_filter(array_map('avito_attr_key', $labels)) as $key) $candidates += $index[$key] ?? [];
  return count($candidates) === 1 ? reset($candidates) : null;
}

/** Match API values against category options, preserving the spelling used by Avito. */
function avito_schema_option(string $value, array $allowed): ?string {
  if (isset($allowed[$value])) return $value;
  $key = static fn($text) => mb_strtolower(trim(preg_replace('~\s+~u', ' ', $text) ?? ''));
  $needle=$key($value);
  if (count($allowed) > 4) {
    // Normalize each large dictionary once. Ambiguous spellings must still be rejected.
    static $indexes = [];
    $bucket = count($allowed).'|'.array_key_first($allowed).'|'.array_key_last($allowed);
    if (($indexes[$bucket]['allowed'] ?? null) !== $allowed) {
      $map = [];
      foreach ($allowed as $option => $_) {
        $normalized = $key((string)$option);
        $map[$normalized] = array_key_exists($normalized, $map) ? null : (string)$option;
      }
      if (count($indexes) >= 12) array_shift($indexes);
      $indexes[$bucket] = ['allowed'=>$allowed,'map'=>$map];
    }
    return $indexes[$bucket]['map'][$needle] ?? null;
  }
  $matches = [];
  foreach ($allowed as $option => $_) if ($key((string)$option) === $needle) $matches[] = (string)$option;
  return count($matches) === 1 ? $matches[0] : null;
}

function avito_schema_checkbox_value(array $p, array $category, array $field, array $options, $preset): array {
  $tag = $field['tag'];
  $label = $field['label'] ?? $tag;
  $mapping = $category['field_map'][$tag] ?? '';
  $manual = $mapping !== '' ? avito_attr_code($p, $mapping) : avito_attr($p, [$label]);
  $allowed = array_fill_keys($options, true);
  $parse = static function (array $raw) use ($allowed): array {
    $values = [];
    foreach ($raw as $entry) {
      $parts = avito_schema_option($entry, $allowed) !== null ? [$entry] : preg_split('~\s*[;,]\s*~u', $entry);
      foreach ($parts ?: [] as $part) {
        $value = avito_schema_option($part, $allowed);
        if ($value === null) return [];
        $values[$value] = $value;
      }
    }
    return array_values(array_intersect(array_map('strval', array_keys($allowed)), $values));
  };
  if ($preset || $manual !== null || $mapping !== '') return $parse(mp_fact_values($preset ?: $manual));

  $keys = array_map('avito_attr_key', [$tag, $label]);
  $sets = [];
  foreach (avito_product_sources($p) as $facts) foreach ($facts['attributes'] ?? [] as $name => $raw) {
    if (!in_array(avito_attr_key($name), $keys, true)) continue;
    $values = $parse(mp_fact_values($raw));
    if (!$values) return [];
    $sets[json_encode($values)] = $values;
  }
  return count($sets) === 1 ? reset($sets) : [];
}

function avito_marking_value(array $p, string $label): ?string {
  static $markingLabels = [];
  if (isset($p['_avito_marking']) && array_key_exists($label,$p['_avito_marking'])) return $p['_avito_marking'][$label];
  $validate = static function ($value): ?string {
    $value = is_scalar($value) ? trim((string)$value) : '';
    return preg_match('~^[\p{L}\p{N}][\p{L}\p{N} ()._+/-]{4,499}$~uD', $value)
      && preg_match('~[0-9]~', $value) ? $value : null;
  };
  $manual = avito_attr_code($p, 'compliance-marking') ?? avito_attr($p, [$label]);
  if ($manual !== null && $manual !== '') return $validate($manual);
  $labelKey = avito_attr_key($label);
  if (count($markingLabels) >= 8192) $markingLabels = [];
  $candidates = [];
  foreach (avito_product_sources($p) as $facts) foreach ($facts['attributes'] ?? [] as $name => $raw) {
    if (!($markingLabels[$name] ??= mp_regulatory_kind($name) === 'Marking') && avito_attr_key($name) !== $labelKey) continue;
    foreach (mp_fact_values($raw) as $entry) if ($value = $validate($entry)) $candidates[$value] = $value;
  }
  return count($candidates) === 1 ? reset($candidates) : null;
}

function avito_document_confirmation_value(array $options): ?string {
  foreach (['подтверждаю', 'да'] as $short) {
    foreach ($options as $option) if (mb_strtolower(trim($option)) === $short) return $option;
  }
  $affirmative = array_values(array_filter($options, static fn($value) =>
    preg_match('~^(?:подтверждаю[, .]+что\s+.*документ.*не требуют(?:ся)?|документы не нужны\s*[—–-]\s*подтверждаю)[.!]?$~iu', trim($value))));
  return count($affirmative) === 1 ? $affirmative[0] : null;
}

/** Несколько условий раздела запчастей API возвращает только текстом.
 * Дополняем только известные формулировки, оставляя остальные правила нетронутыми. */
function avito_schema_parts_rules(array $field): array {
  $tag = $field['tag'] ?? '';
  if (!in_array($tag,['CompatibleCars','OEM','Originality'],true)) return $field;
  $used = ['source_field_tag'=>'Condition','clause'=>'value','values'=>['Б/у','Б/У']];
  foreach ($field['content'] ?? [] as $index=>$rule) {
    $texts = $rule['dependencies_text'] ?? [];
    if (!$texts) continue;
    $needsCars = "Обязательно, если в поле Condition указано значение 'Б/У' и не указаны 'Brand' и 'OEM'";
    $needsNumber = "Обязательно, если в поле Condition указано значение 'Б/У' и не указано 'Для чего подходит'";
    if ($tag==='CompatibleCars' && $texts===[$needsCars] && empty($rule['dependencies'])) {
      // required=true относится к случаю, описанному в dependencies_text.
      $rule['required'] = false;
      $rule['dependencies'][] = ['action'=>'required','clause'=>'and','pairs'=>[
        $used, ['source_field_tag'=>'Brand','clause'=>'empty'], ['source_field_tag'=>'OEM','clause'=>'empty'],
      ]];
    } elseif ($tag==='OEM' && in_array($needsNumber,$texts,true)) {
      $rule['dependencies'][] = ['action'=>'required','clause'=>'and','pairs'=>[
        $used, ['source_field_tag'=>'CompatibleCars','clause'=>'empty'],
      ]];
    } elseif ($tag==='Originality' && in_array("Неприменимо, если в поле Condition указано значение 'Б/у'",$texts,true)) {
      $rule['dependencies'][] = ['action'=>'hidden','clause'=>'and','pairs'=>[$used]];
    }
    $field['content'][$index] = $rule;
  }
  return $field;
}

/** Структура правил одна на раздел. Значения товара и решения об обязательности
 * зависимых полей сюда не входят. Исходную схему и хеш подтверждения не меняем. */
function avito_schema_plan(array $fields): array {
  $all = $dynamic = $nested = $xmlTags = $sourceKeys = [];
  foreach ($fields as $field) {
    $tag = (string)($field['tag'] ?? '');
    if ($tag === '' || (!empty($field['feed_format']) && !in_array('xml',array_map('strtolower',(array)$field['feed_format']),true))) continue;
    $xmlTags[$tag] = true;
    $field = avito_schema_parts_rules($field);
    $field['_scalar'] = (bool)avito_schema_scalar_rule($field);
    if (!$field['_scalar']) $nested[] = $field;
    $label = (string)($field['label'] ?? $tag);
    $field['_names'] = [$label, ...avito_schema_attr_aliases($tag)];
    $field['_keys'] = array_filter(array_map('avito_attr_key', [$tag, ...$field['_names']]));
    foreach ($field['_keys'] as $key) $sourceKeys[$key] = true;
    $depends = [];
    foreach ([$field, ...($field['children'] ?? [])] as $node) {
      foreach ($node['content'] ?? [] as $rule) {
        if (!empty($rule['name_in_catalog'])) $sourceKeys[avito_attr_key($rule['name_in_catalog'])] = true;
        foreach ($rule['dependencies'] ?? [] as $dep) foreach ($dep['pairs'] ?? [] as $pair) {
          $depends[$pair['source_field_tag'] ?? ''] = true;
        }
      }
    }
    $field['_depends'] = array_keys($depends);
    $index = count($all);
    if ($depends) $dynamic[$index] = $field;
    else $field['_rule'] = avito_schema_active_rule($field,[]);
    $all[$index] = $field;
  }
  return compact('all','dynamic','nested','xmlTags','sourceKeys');
}

function avito_schema_apply(array $p, array $cat, array $fields, array $ad, array $numbersFromProduct, array $codes, array $documents, bool $confirmed, ?array $plan = null): array {
  $plan ??= avito_schema_plan($fields);
  $warnings=[];$problems=[];$numbers=avito_schema_number_tags($fields);
  $hasPair=$numbers['number']!==null&&$numbers['original']!==null&&$numbers['number']!==$numbers['original'];
  if($hasPair && !in_array('OEM',[$numbers['number'],$numbers['original']],true) && !in_array('OEM',array_column($fields,'tag'),true))unset($ad['OEM']);
  $coreTags = array_fill_keys(['Id', 'Address', 'Category', 'Title', 'Description', 'Price', 'Images'], true);
  // У продавца на площадке могут быть одноимённые характеристики. Они не управляют
  // идентификаторами, тарифом, расписанием, контактами или ценой объявления.
  $ownerTags = $coreTags + array_fill_keys([
    'AvitoId', 'Address', 'ContactPhone', 'ContactMethod', 'ManagerName', 'Email', 'Phone',
    'Price', 'PriceType', 'AdStatus', 'ListingFee', 'DateBegin', 'DateEnd', 'AdType', 'Condition',
    'Delivery', 'Availability', 'NDS', 'ContactPerson', 'AllowEmail', 'Promo', 'PromoAuto',
    'PromoAutoOptions','PromoManualOptions','PromoBidcorrectionsPlacement','DeliverySubsidy',
    'SellerAddressID','Latitude','Longitude','Addresses','DeliveryAddresses','OEM','OriginalOEM',
    'Brand','CountryExpedition','CodeGTIN','SquareSymbol','Originality',
  ], true);
  $ad = array_intersect_key($ad, $plan['xmlTags'] + $coreTags);
  // Seller attributes, category mappings and retained XML cannot certify a transfer to GIS.
  unset($ad['SquareSymbol'], $ad['CodeGTIN']);
  $marking = avito_marking_state($p);
  $confirmed = $confirmed && $marking['can_exempt'];
  $classification = avito_schema_classification_tags($fields);
  $documentTags = avito_schema_document_tags($fields);
  $presets = $ad;
  $sourceAttributes = [];
  foreach (avito_product_sources($p) as $facts) foreach ($facts['attributes'] ?? [] as $name => $values) {
    $key = avito_attr_key($name);
    if (!isset($plan['sourceKeys'][$key])) continue;
    foreach ($values as $value) $sourceAttributes[$key][$value] = (string)$value;
  }

  // Сохраняем порядок полей XML и диагностики. Заново рассчитываем только правила,
  // для которых с предыдущего прохода изменились входные значения.
  $inputs = [];
  $maxPasses = min(16, count($fields) + 1);
  for ($pass = 0; $pass <= $maxPasses + 1; $pass++) {
    $previous = $ad;
    foreach (($pass ? $plan['dynamic'] : $plan['all']) as $index=>$f) {
      $tag=$f['tag']; $label=(string)($f['label']??$tag);
      if ($tag === 'Images' && !empty($presets['Images'])) continue;
      // SellerAddressID replaces the otherwise required free-text address.
      if ($tag === 'Address' && isset($presets['SellerAddressID'])) continue;
      if ($f['_depends']) {
        $state = [];
        foreach ($f['_depends'] as $key) $state[] = $ad[$key] ?? null;
        if ($pass && $inputs[$index] === $state) continue;
        $inputs[$index] = $state;
        unset($warnings[$index], $problems[$index]);
        $rule = $f['_scalar'] ? avito_schema_rules_for_payload($f['content'],['input','select'],$ad) : null;
      } else $rule = $f['_rule'];
      if (!$rule) {
        if (!empty($f['content'])) {
          avito_schema_rules_for_payload($f['content'], ['input','select','checkbox'], $ad, $ambiguous);
          if ($ambiguous) {
            $message = 'API: не удалось однозначно определить правило для поля «' . $label . '». Обновите схему категории.';
            $required = isset($coreTags[$tag]);
            foreach ($f['content'] as $candidate) {
              if (!empty($candidate['required']) || !empty($candidate['required_by_dependency']) ||
                  in_array('required',array_column($candidate['dependencies'] ?? [],'action'),true)) $required = true;
            }
            if ($required) $problems[$index][] = $message;
            else $warnings[$index][] = $message;
          }
        }
        if (isset($coreTags[$tag])) continue;
        if (avito_schema_is_checkbox($f)) {
          $options = avito_schema_checkbox_options($f, $ad);
          $values = [];
          if ($options && ($documentTags[$tag] ?? '') === 'NoDocuments') {
            $option = $confirmed ? avito_document_confirmation_value($options) : null;
            if ($option !== null) $values = [$option];
          } elseif ($options && (!isset($ownerTags[$tag]) || isset($presets[$tag]))) {
            $values = avito_schema_checkbox_value($p, $cat, $f, $options, $presets[$tag] ?? null);
          }
          if ($values) $ad[$tag] = $values;
          else unset($ad[$tag]);
        } elseif ($f['_scalar'] || ($documentTags[$tag] ?? '') === 'NoDocuments') unset($ad[$tag]);
        continue;
      }
      $mapping=$cat['field_map'][$tag]??'';
      $value=null;
      if ($tag === 'SquareSymbol') {
        $value = null;
      } elseif ($tag === 'CodeGTIN') {
        $value = $marking['gtin'];
      } elseif (isset($classification[$tag])) {
        $value = $codes[$classification[$tag]] ?? '';
        if ($value === '') unset($ad[$tag]);
      } elseif ($tag === $numbers['number'] && $tag !== $numbers['original']) {
        // The listing's «Номер» is the seller's catalogue article.
        $sku = trim((string)($p['sku']??''));
        $value = $tag==='OEM' ? avito_internal_number($sku) : $sku;
        if ($value === '') {
          unset($ad[$tag]);
          if (!empty($rule['_required'])) {
            $problems[$index][] = 'Внутренний артикул не подходит для поля «Номер». Нужны латинские буквы, цифры или дефис, до 50 знаков.';
          }
          continue;
        }
        if ($value !== $sku && !empty($p['_avito_number_collision'])) {
          unset($ad[$tag]);
          $problems[$index][] = 'Внутренний артикул после форматирования совпадает с другим товаром. Уточните его перед отправкой.';
          continue;
        }
        if ($value !== $sku) $warnings[$index][] = 'Артикул для поля «Номер» приведён к формату Авито. Проверьте значение «'.$value.'».';
      } elseif ($tag === $numbers['original']) {
        $value = $numbersFromProduct['original'] ?? '';
        if ($value === '') {
          unset($ad[$tag]);
          if (empty($rule['_required'])) $warnings[$index][] = 'Не найден OEM для поля «Номер оригинала». Поле необязательное, внутренний артикул его не заменяет.';
        }
      }
      elseif (($documentTags[$tag] ?? '') === 'NoDocuments') {
        $options = array_map('strval', array_column((array)($rule['values'] ?? []), 'value'));
        if ($confirmed) $value = $options ? avito_document_confirmation_value($options) :
          (($rule['field_type'] ?? '') === 'input' ? 'Подтверждаю' : null);
        if ($value === null) unset($ad[$tag]);
      } elseif (in_array($documentTags[$tag] ?? '', ['Certificate', 'Declaration'], true)) {
        $value = $documents[$documentTags[$tag]] ?? '';
        if ($value === '') unset($ad[$tag]);
      } elseif (($documentTags[$tag] ?? '') === 'Marking') {
        $value = avito_marking_value($p, $label);
        if ($value === null) unset($ad[$tag]);
      } elseif (isset($presets[$tag]) && is_scalar($presets[$tag])) {
        // В начале прохода поле могло быть скрыто зависимостью от более позднего тега.
        $value = $presets[$tag];
        if ($tag==='Description' && is_numeric($rule['values_range']['max']??null))
          $value=avito_description_limit((string)$value,(int)$rule['values_range']['max']);
      } elseif (!isset($ownerTags[$tag]) || ($mapping !== '' && in_array($tag,['Brand','CountryExpedition'],true))) {
        $value=$mapping!=='' ? avito_attr_code($p,$mapping) : avito_attr($p,$f['_names']);
        if (($value === null || $value === '') && $mapping === '') {
          $candidates = [];
          foreach ($f['_keys'] as $key) $candidates += $sourceAttributes[$key] ?? [];
          if (!empty($rule['name_in_catalog'])) $candidates += $sourceAttributes[avito_attr_key($rule['name_in_catalog'])] ?? [];
          $value = count($candidates) === 1 ? reset($candidates) : null;
        }
        if (($value===null||$value==='') && isset($cat['field_fixed'][$tag])) $value=$cat['field_fixed'][$tag];
      }
      if ($value!==null && is_scalar($value) && trim((string)$value)!=='') {
        $v=trim((string)$value);
        if(in_array($tag,['RimDiameter','RimWidth','RimBoltsDiameter','RimBoltsCount','RimBoltsNumber','RimOffset','RimCenterBore','RimDIA','TireSectionWidth','TireAspectRatio'],true) && preg_match('~^(-?\d+(?:[.,]\d+)?)\s*(?:мм|дюйм(?:ов|а)?|шт\.?|%)?$~iuD',$v,$m)) $v=str_replace(',','.',$m[1]);
        $allowed=$rule['_allowed']??(empty($rule['values']) ? [] : array_fill_keys(array_map('strval',array_column($rule['values'],'value')),true));
        if (!$allowed && ($rule['field_type'] ?? '') === 'select') {
          // Когда выбор вынесен во внешний справочник, сырые атрибуты площадки
          // не подтверждают, что Авито принимает это написание страны или бренда.
          if ($tag === 'Brand' || $tag === 'OriginalVendor') $v = avito_brand($v);
          if ($tag === 'CountryExpedition') $v = avito_country($v);
        }
        if (($classification[$tag] ?? '') === 'OKPD2' && $v === 'Не требуется' && !isset($allowed[$v])) {
          unset($ad[$tag]);
          if (!empty($rule['_required'])) $problems[$index][] = 'Авито не подтвердил исключение «Не требуется» для ОКПД 2. Укажите код.';
          else $warnings[$index][] = 'Значение «Не требуется» для ОКПД 2 отсутствует в схеме Авито.';
          continue;
        }
        if ($allowed && !isset($classification[$tag]) && !isset($documentTags[$tag])) $v = avito_schema_option($v, $allowed) ?? $v;
        $type=$rule['data_type']??'string';$range=$rule['values_range']??[];$n=$type==='string'?mb_strlen($v):(float)$v;
        $error=($allowed && !isset($allowed[$v])) || ($type==='integer'&&!preg_match('~^-?\d+$~D',$v)) || (in_array($type,['float','number','decimal'],true)&&!is_numeric($v)) || (isset($range['min'])&&$n<$range['min']) || (isset($range['max'])&&$n>$range['max']);
        if ($v === '' || ($tag === 'Id' && $v !== (string)($presets['Id'] ?? ''))) $error = true;
        if (in_array($tag,['OEM','OriginalOEM'],true) && !preg_match('~^[a-zA-Z0-9-]{1,50}$~D',$v)) $error = true;
        if ($error) {
          unset($ad[$tag]);
          if ($rule['_required']) $problems[$index][] = 'API: проверьте значение «' . $label . '»';
          else $warnings[$index][] = 'API: проверьте значение «' . $label . '»';
        } else $ad[$tag] = $v;
      } else unset($ad[$tag]);
      if (!empty($rule['_required']) && !isset($ad[$tag])) {
        $problems[$index][] = ($documentTags[$tag] ?? '') === 'NoDocuments'
          ? 'Авито требует отметку о документах. Проверьте требования и подтвердите сведения в предпросмотре.'
          : 'API: обязательное поле «' . $label . '» не заполнено';
      }
    }
    if (!$plan['dynamic'] || $ad === $previous) break;
    if ($pass === $maxPasses + 1) $problems[count($fields)][] = 'API: зависимости полей не согласованы. Проверьте схему категории.';
  }
  ksort($warnings); ksort($problems);
  $warnings = array_merge(...array_values($warnings));
  $problems = array_merge(...array_values($problems));
  foreach (['Id'=>'Id', 'Category'=>'Категория', 'Address'=>'Адрес', 'SellerAddressID'=>'ID адреса', 'Price'=>'Цена', 'Title'=>'Заголовок','Description'=>'Описание','Images'=>'Фотографии'] as $tag=>$label) {
    if (array_key_exists($tag, $presets) && empty($ad[$tag])) $problems[]='Проверьте поле «'.$label.'» после применения схемы Авито.';
  }
  $problems = array_merge($problems, avito_schema_nested_problems($plan['nested'], $ad));
  return ['ad' => $ad, 'warnings' => array_values(array_unique($warnings)), 'problems' => array_values(array_unique($problems))];
}
/** Дополняем описание фактами, проверенными по схеме конкретного раздела (включая новые разделы).
 * Не переносим произвольные строки, совместимость, номера документов, контакты и списки значений. */
function avito_schema_description_facts(string $description,array $ad,array $fields): string {
  $facts=[];$seen=[];$documentTags=avito_schema_document_tags($fields);
  foreach($fields as $f){
    $tag=(string)($f['tag']??'');$label=trim((string)($f['label']??''));$v=$ad[$tag]??null;
    if(isset($documentTags[$tag])||!is_scalar($v)||$label===''||mb_strlen($label)>65||in_array($tag,['Category','GoodsType','ProductType','SparePartType','BodySparePartType','EngineSparePartType','TransmissionSparePartType','AccessoryType','AccessoriesType','Brand','OEM','Originality','Condition','Price','ContactMethod','Title','Description','NDS','Availability','AdType','ListingFee','TNVED','OKPD2','Certificate','Declaration','NoDocuments','WeightForDelivery','LengthForDelivery','WidthForDelivery','HeightForDelivery'],true))continue;
    if(!preg_match('~^(?:тип|вид|материал|цвет|размер|посадочный|наружный|внутренний|центральный|диаметр|ширина|длина|высота|толщина|минимальная|количество|число|объ[её]м|мощность|напряжение|сопротивление|вылет|усилие|сечение|сезонность|сторона|масса|вес|шаг|резьба)\b~iu',$label))continue;
    if(preg_match('~(?:автомобил|марок|модел|документ|сертификат|декларац|упаковк|доставк|компан|продавц|ключев|поиск)~iu',$label))continue;
    if(!preg_match('~^[\p{L}\p{N} ()/,.%°-]+$~uD',$label))continue;
    $rule=avito_schema_active_rule($f,$ad);if(!$rule)continue;
    $v=trim((string)$v);if($v===''||mb_strlen($v)>65)continue;
    $allowed=$rule['_allowed']??array_fill_keys(array_map('strval',array_column((array)($rule['values']??[]),'value')),true);
    $numeric=(bool)preg_match('~^-?\d{1,7}(?:[.,]\d{1,4})?$~D',$v);
    if(!$numeric&&(!$allowed||!isset($allowed[$v])||!preg_match('~^[\p{L}\p{N} ()/,.%°-]+$~uD',$v)||substr_count($v,',')>0))continue;
    $field=avito_description_field($label)[0]??$label;
    if ($field==='Количество в комплекте' && (str_contains($description,'В комплекте:') || str_contains($description,'Состав комплекта') || str_contains($description,'В комплекте два') || str_contains($description,'В наборе четыре'))) continue;
    $key=avito_attr_key($field);if(isset($seen[$key])||mb_stripos($description,$field.':')!==false)continue;
    if (mb_stripos($description,$label.':')!==false || mb_stripos($description,$field.' —')!==false) continue;
    $seen[$key]=true;$facts[]=(str_contains($description,'📌 Совместимость:')?'- ✅ ':'• ').$label.': '.$v;
    if(count($facts)>=12)break;
  }
  if(!$facts)return $description;
  $at=strrpos($description,"\n\nПроизводитель:");
  if ($at===false) $at=strrpos($description,"\n\n");
  $block="\n\n".implode("\n",$facts);
  $result=$at===false?$description.$block:substr($description,0,$at).$block.substr($description,$at);
  $max=AVITO_DESC_MAX;
  foreach($fields as $f)if(($f['tag']??'')==='Description'){
    $rule=avito_schema_active_rule($f,$ad);
    if(isset($rule['values_range']['max']) && is_numeric($rule['values_range']['max']))$max=min($max,(int)$rule['values_range']['max']);
  }
  return mb_strlen($result)<=$max?$result:$description;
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
/** Match only explicit fitment lines with dates, never bare keywords in advertising text. */
function avito_dated_cars(string $description): array {
  static $index;
  if (!$description) return [];
  // Only entries with two explicit production years are eligible below.
  $text=html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~iu',"\n",$description)),ENT_QUOTES|ENT_HTML5,'UTF-8');
  if (!preg_match('~(?:19|20)\d\d~u',$text)) return [];
  if ($index === null) {
    $index=[];
    foreach (avito_ref('autocatalog')['makes'] ?? [] as $make=>$models) {
      $names=[$make];
      if ($make==='ВАЗ (LADA)') $names[]='Lada';
      foreach ($names as $name) foreach ($models as $model=>$gens) {
        $index[avito_norm($name)][avito_norm((string)$model)]=[$make,(string)$model,$gens];
      }
    }
  }
  $result=[];
  $text=preg_replace('~[\h]+~u',' ',$text);
  $section = '';
  $excluded = false;
  foreach (preg_split('~\R|;~u',$text) as $line) {
    $line = trim($line);
    if ($line === '') continue;
    if (preg_match('~(?:не\s+подход|кроме|исключая|исключение|несовместим|не\s+совместим|не\s+применя)~iu',$line)) {
      $section = '';
      $excluded = true;
      continue;
    }
    if (preg_match('~^.*?\b(?:подходят для|подходит для|применяемость|совместимость)\s*:\s*~iu',$line,$intro)) {
      $section = '';
      $excluded = false;
      $line = substr($line,strlen($intro[0]));
    }
    if ($excluded || $line === '') continue;
    // Seller lists often have a separate bilingual make heading, e.g. "AUDI — АУДИ:".
    if (preg_match('~^([A-Za-z0-9-]+)(?:[ –—/-]+[А-Яа-яЁё-]+)?\s*:?$~uD',$line,$header)
        && isset($index[avito_norm($header[1])])) {
      $section = $header[1];
      continue;
    }
    $line = preg_replace('~^[-•* ]+~u','',$line);
    // TecDoc body codes are separate from the generation and may contain commas.
    $line = preg_replace('~\s*\((?=[A-Z0-9_/,-]*[_,/])[A-Z0-9_/,-]{2,12}\),?(?=\s|$)~u',' ', $line);
    $line = preg_replace('~\h+~u',' ', $line);
    $first = avito_norm((string)strtok($line,' '));
    if (isset($index[$first])) $section = '';
    elseif ($section !== '') $line = $section.' '.$line;
    if (!preg_match('~^([\pL\d-]+) +([^,;:]{1,65}?)\s*[-–—( ]+((?:19|20)\d\d)\s*[-–—]\s*((?:19|20)\d\d)(?!\d)~u',$line,$m)) {
      if (!preg_match('~(?:19|20)\d\d~',$line)) $section = '';
      continue;
    }
    $models=$index[avito_norm($m[1])] ?? [];
    $from=(int)$m[3];$to=(int)$m[4];
    if (!$models || $to<$from) continue;
    $parts=explode(' ',trim($m[2]));$rest=[];
    while ($parts && !isset($models[avito_norm(implode(' ',$parts))])) array_unshift($rest,array_pop($parts));
    if (!$parts) continue;
    [$make,$model,$gens]=$models[avito_norm(implode(' ',$parts))];
    $hint=trim(preg_replace('~\b(?:suv|sedan|hatchback|wagon|coupe|седан|хэтчбек|универсал)\b~iu','',implode(' ',$rest)));
    if ($hint!=='') {
      $selected=avito_gens_pick($gens,$hint);
      if ($selected) $gens=$selected;
      elseif (!preg_match('~^\([A-Z0-9-]{2,8}\)$~uD',$hint)) continue;
    }
    $exact=$cover=[];
    foreach ($gens as [$gen,$start,$end]) {
      if ($start==$from && $end==$to) $exact[]=$gen;
      if ($start<=$from && (!$end || $end>=$to)) $cover[]=$gen;
    }
    $choices=$exact ?: $cover;
    if (count($choices)!==1) {
      // Split a dated range only when every selected variant is fully covered
      // and all belong to the same explicitly named generation.
      if (!$hint || !preg_match('~^[A-Z]|^[ivx]~i',$hint)) continue;
      $covered=[]; $families=[];
      foreach ($gens as [$gen,$start,$end]) {
        if (!$end || $start<$from || $end>$to || $end<=$start) continue;
        $families[strtok($gen,' ')]=true;
        $covered[]=$gen;
      }
      if (!$covered || count($families)!==1 || !preg_match('~^'.preg_quote((string)array_key_first($families),'~').'(?:\s|$)~iu',$hint)) continue;
      foreach($covered as $generation) {
        $result[$make.'|'.$model.'|'.$generation]=['Make'=>$make,'Model'=>$model,'Generation'=>$generation];
        if(count($result)>=AVITO_CARS_MAX) break 2;
      }
      continue;
    }
    $result[$make.'|'.$model.'|'.$choices[0]]=['Make'=>$make,'Model'=>$model,'Generation'=>$choices[0]];
    if (count($result)>=AVITO_CARS_MAX) break;
  }
  return array_values($result);
}

/** Only explicit make/model/generation matches. Do not infer fitment from part keywords. */
function avito_seller_cars(array $p): array {
  static $index=null, $aliases=[];
  if ($index===null) {
    $index=[];
    foreach(avito_ref('autocatalog')['makes']??[] as $make=>$models) {
      $mk=avito_norm((string)$make);
      $aliases[$mk]=$mk;
      foreach($models as $model=>$gens) {
        $index[avito_norm((string)$model)][$mk]=[(string)$make,(string)$model,$gens];
      }
    }
    $aliases+=['лада'=>'вазlada','lada'=>'вазlada','ваз'=>'вазlada','форд'=>'ford','опель'=>'opel','рено'=>'renault','хендай'=>'hyundai','киа'=>'kia','мерседес'=>'mercedesbenz','mazda'=>'mazda'];
  }
  $sources=avito_product_sources($p);
  $sources['site']=['attributes'=>['Полное название'=>[$p['name']??'']]];
  $out=[];
  foreach ($sources as $source) {
    $values=[]; $brands=[];
    foreach ($source['attributes']??[] as $label=>$raw) {
      $key=avito_attr_key((string)$label);
      if(!in_array($key,['модельавтомобиля','маркаавтомобиля','маркаимодельавтомобиля','совместимыеавтомобили','совместимостьсавтомобилями','модель','применяемость','полноеназвание'],true)) continue;
      foreach(mp_fact_values($raw) as $value) {
        if (preg_match('~не подходит|не совместим|несовместим|кроме|исключ|не примен~iu',$value)) continue;
        foreach(preg_split('~[,;\n]+~u',$value) as $v) {
          $v=trim($v);
          if ($v==='' || mb_strlen($v)>180) continue;
          $words=preg_split('~\s+~u',$v);
          $mk=$aliases[avito_norm($words[0])]??'';
          if($mk!=='') $brands[$mk]=true;
          $values[$v]=[$words,$mk,$key];
        }
      }
    }
    foreach($values as $v=>[$words,$mk,$key]) {
      $title=$key==='полноеназвание';
      if($title) {
        foreach($words as $i=>$w) if(isset($aliases[avito_norm($w)])) {
          $mk=$aliases[avito_norm($w)]; $words=array_slice($words,$i); break;
        }
        if(!$mk) continue;
      }
      if($mk) array_shift($words);
      elseif ($key==='модель') continue;
      if(!$words) continue;
      $options=null;
      for($n=min(4,count($words));$n>0;$n--) {
        $models=$index[avito_norm(implode(' ',array_slice($words,0,$n)))]??[];
        if(!$models) continue;
        if($mk) $models=array_intersect_key($models,[$mk=>true]);
        elseif ($brands) $models=array_intersect_key($models,$brands);
        else continue;
        if(count($models)!==1) continue;
        $options=reset($models);break;
      }
      if(!$options) continue;
      [$make,$model,$gens]=$options;
      $rest=array_slice($words,$n);
      if ($rest) {
        $token=mb_strtoupper(trim($rest[0],'().,[]'));
        if (!preg_match('~^(?:[1-9]|1[0-2]|[IVX]{1,5}|[A-Z]|[A-Z]{1,3}[0-9]{1,3})$~D',$token)) continue;
        if(ctype_digit($token)) $token=['','I','II','III','IV','V','VI','VII','VIII','IX','X','XI','XII'][(int)$token];
        $gens=array_filter($gens,static fn($g)=>mb_strtoupper(strtok($g[0],' '))===$token);
        if ($title && (count($rest)>1 || count($gens)!==1)) continue;
        if (count($rest)>1 && !preg_match('~^(?:\([A-Z0-9_/-]+\)|поколени[ея])$~iuD',implode(' ',array_slice($rest,1)))) continue;
        // A trim or facelift must not be chosen by guessing.
        if(count($gens)>1) continue;
      } elseif ($title || count($gens)!==1) continue;
      foreach($gens as [$generation]) {
        $out[$make.'|'.$model.'|'.$generation]=['Make'=>$make,'Model'=>$model,'Generation'=>$generation];
        if(count($out)>=AVITO_CARS_MAX) break 3;
      }
    }
  }
  return array_values($out);
}

function avito_cars(array $p, bool $allGens = false): array {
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
    if (!empty($c['inferred']) && empty($c['marketplace_compat'])) continue;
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
    if ($rest !== '') {
      $picked = avito_gens_pick($gens, $rest);
      if (!$picked) continue;
      $gens = $picked;
    }
    if (!$yf && !$yt && count($gens) > 1) continue; // не расширяем на все поколения
    foreach ($gens as [$gen, $gf, $gt]) {
      $gt = $gt ?: 9999;
      if (($yf || $yt) && !(($yf ?: 0) <= $gt && ($yt ?: 9999) >= $gf)) continue;
      $k = $mk[0] . '|' . $mo[0] . '|' . $gen;
      if (isset($seen[$k])) continue;
      $seen[$k] = 1; $out[] = ['Make' => $mk[0], 'Model' => $mo[0], 'Generation' => $gen];
      if (count($out) >= AVITO_CARS_MAX) return $out;
    }
  }
  if (!$out) {
    $manual=array_filter($p['compat'] ?? [], static fn($c)=>empty($c['inferred']));
    $allowed=[];
    foreach ($manual as $entry) {
      if (!empty($entry['year_from']) || !empty($entry['year_to'])) continue;
      $make=$makes[avito_norm((string)($entry['make_name']??''))][0]??'';
      $allowed[$make.'|'.avito_norm((string)($entry['model_name']??''))]=true;
    }
    if ($manual && !$allowed) return [];
    $dated=$p['_avito_dated_cars'] ?? avito_dated_cars((string)($p['description'] ?? ''));
    if (!$dated && !preg_match('~(?:не подходит|несовместим|не совместим|исключая|кроме)~iu',(string)($p['description']??'')))
      $dated=avito_seller_cars($p);
    if (!$manual) return $dated;
    return array_values(array_filter($dated,static fn($car)=>isset($allowed[$car['Make'].'|'.avito_norm($car['Model'])])));
  }
  return $out;
}

function avito_photo_version(array $ph): string {
  return substr(hash('sha256', $ph['ext']."\0".$ph['file']), 0, 16);
}
function avito_photo_url(array $ph): string {
  return site_url('/avito/photo/' . (int)$ph['id'] . '.jpg?v='.avito_photo_version($ph));
}
function avito_photo_cache_path(array $ph): string {
  return cfg('data_dir').'/avito-photos/'.(int)$ph['id'].'-'.avito_photo_version($ph).'.jpg';
}

function avito_report_required_codes(array $item): array {
  $notes = json_decode((string)($item['messages'] ?? '[]'), true);
  if (!is_array($notes)) return [];
  $required = [];
  foreach ($notes as $note) {
    // По контракту v4 warning и alarm сами по себе не отклоняют объявление.
    if (($note['type'] ?? '') !== 'error') continue;
    $text = ($note['title'] ?? '') . ' ' . ($note['text'] ?? $note['description'] ?? '');
    if (!preg_match('~добавьте|заполните|укажите|отсутствует|не указан|не заполнен~iu', $text)) continue;
    if (preg_match('~тн[\s.-]*вэд|tnved~iu', $text)) $required['TNVED'] = 'ТН ВЭД ЕАЭС';
    if (preg_match('~окпд|okpd2~iu', $text)) $required['OKPD2'] = 'ОКПД 2';
    if (preg_match('~добавьте\s+коды\s+товара~iu', $text)) {
      $required += ['TNVED' => 'ТН ВЭД ЕАЭС', 'OKPD2' => 'ОКПД 2'];
    }
  }
  return $required;
}

function avito_valid_address_id(string $value): bool {
  return (bool)preg_match('~^[1-9][0-9]{0,19}$~D', $value);
}

/**
 * Объявление для товара: ['ad' => поля, 'problems' => причины, по которым не выгружается, 'warnings' => замечания].
 */
function avito_build_ad(array $p, array $item, array $s, array $rules, array $leaves, array $price): array {
  $problems = []; $warnings = [];
  $cat = $rules[(int)$p['category_id']] ?? null;
  $leaf = $cat && $cat['leaf'] ? ($leaves[$cat['leaf']] ?? null) : null;
  if (!$cat) $problems[] = 'Товар без категории';
  elseif (!$leaf) $problems[] = 'Для категории не выбран раздел Авито';
  if ($price['price'] === null || !is_numeric($price['price']) || (float)$price['price'] <= 0) $problems[] = 'Нет положительной цены для Авито';
  if (!$p['photos']) $problems[] = 'Нет фото';
  $addressId = trim((string)($s['seller_address_id'] ?? ''));
  if ($addressId !== '' && !avito_valid_address_id($addressId)) $problems[] = 'Проверьте ID адреса в настройках Авито';
  if ($addressId === '' && trim($s['address']) === '') $problems[] = 'Не указан адрес в настройках';
  // Заголовок, описание и список совместимости используют один разбор карточки.
  $p['_avito_full_name'] = avito_full_product_name($p);
  if (empty($p['compat'])) $p['_avito_dated_cars'] = avito_dated_cars((string)($p['description'] ?? ''));
  $p['_avito_vehicle'] = avito_product_vehicle($p);
  $p['_avito_part_attrs'] = avito_part_source_attributes($p,(string)($item['title']??''));
  $title = avito_part_title($p, $item);
  $manual = avito_description_override($p);
  if ($title === '') $problems[] = 'Пустое название';
  elseif (!$item['title'] && $manual === '' && mb_strlen($p['_avito_full_name']) > AVITO_TITLE_MAX) $warnings[] = 'Для заголовка оставлено до 50 знаков. Полное название указано в описании.';
  $brandName = trim((string)(product_brand($p)['name'] ?? ''));
  if ($brandName === '') $brandName = trim((string)(avito_attr($p, ['Бренд', 'Производитель', 'Торговая марка']) ?? ''));
  $brand = $brandName === '' ? avito_part_source_value($p,'Brand') : avito_brand($brandName);
  $spare = !$leaf || (($leaf['fixed']['GoodsType']??$cat['choose']['GoodsType']??'')==='Запчасти');
  $schema = $leaf ? avito_schema_fields((string)$leaf['slug']) : [];
  if (!$schema && $spare && $s['condition'] === 'Новое') {
    if ($brandName === '' && $brand === '') $problems[] = 'Нет бренда (Авито требует производителя для новых запчастей)';
    elseif ($brand === '') $problems[] = 'Бренда «' . $brandName . '» нет в справочнике Авито — сопоставьте его в настройках';
  }
  $oemInfo = avito_oem_info($p, $s); $oem = $oemInfo['value'];
  $manualDescription = $manual !== '' ? avito_description_manual_build($manual, $p, $oemInfo) : null;
  $ad = [
    'Id' => (string)$item['ad_id'],
    ($addressId === '' ? 'Address' : 'SellerAddressID') => $addressId === '' ? $s['address'] : $addressId,
    'Title' => $title,
    'Description' => $manualDescription ?? avito_description($p, $brand, $oemInfo, $title, $s),
    'Price' => $price['price'],
    'Condition' => $s['condition'],
    'AdType' => $s['ad_type'],
  ];
  if ($leaf) {
    foreach ($leaf['fixed'] as $tag => $v) $ad[$tag] = $v;
    foreach ($leaf['choose'] as $f) {
      $v = (string)($cat['choose'][$f['tag']] ?? '');
      // Если у API есть правило, обязательность и разрешённые варианты определяем
      // после применения зависимостей. Встроенный справочник может отставать.
      if ($schema && in_array($f['tag'], array_column($schema, 'tag'), true)) {
        if ($v !== '') $ad[$f['tag']] = $v;
      } elseif ($v === '' || ($f['values'] && !in_array($v, $f['values'], true))) $problems[] = 'В категории не выбрано поле «' . $f['label'] . '»';
      else $ad[$f['tag']] = $v;
    }
  }
  if ($s['phone'] !== '') $ad['ContactPhone'] = $s['phone'];
  if (in_array($s['contact_method'], ['По телефону', 'По телефону и в сообщениях'], true) && !preg_match('~^(?:7|8)[0-9]{10}$~D', preg_replace('~\D~', '', (string)$s['phone']))) $problems[] = 'Проверьте телефон в настройках Авито: требуется действительный номер для звонков';
  if (!in_array($s['contact_method'], ['По телефону', 'В сообщениях', 'По телефону и в сообщениях'], true)) $problems[] = 'Проверьте способ связи в настройках Авито';
  if ($s['manager'] !== '') $ad['ManagerName'] = $s['manager'];
  if ($s['contact_method'] !== '') $ad['ContactMethod'] = $s['contact_method'];
  if ($brand !== '') $ad['Brand'] = $brand;
  if ($leaf && ($schema ? in_array('Originality', array_column($schema,'tag'),true) : in_array('Originality',$leaf['optional']??[],true))) {
    $ov = avito_part_origin($p,$s);
    if ($ov !== '') $ad['Originality'] = $ov;
    if ($s['condition']==='Новое' && !in_array($ov,['Аналог','Оригинал'],true)) {
      $warnings[] = 'Происхождение детали не подтверждено. Авито принимает номер оригинала только для аналога.';
    }
  }
  // An unmapped category has no XML number field. Its reference stays in oem_info.
  if ($leaf && $oem !== '' && ($spare || in_array('OEM',$leaf['optional']??[],true))) $ad['OEM'] = $oem;
  elseif ($leaf && !$schema && $spare && $s['condition'] === 'Новое') $problems[] = 'Нет подтверждённого номера детали OEM / артикула производителя. Заполните номер в карточке товара; складской артикул не подставляется автоматически';
  $codes = avito_codes($p);
  if (!empty($codes['stale_manual'])) $warnings[]='Изменилась привязка или данные товара. Прежнее подтверждение кодов не применяется. Проверьте текущие значения.';
  foreach ($codes['pair'] as $tag => $v) $ad[$tag] = $v;
  $documents = avito_documents($p, $documentReview);
  $warnings = array_merge($warnings, $codes['warnings'], $documentReview['warnings']);
  if ($documentReview['hold'] !== '') $problems[] = $documentReview['hold'];
  if ($warning = avito_marking_state($p)['warning']) $warnings[] = $warning;
  foreach ($documents as $tag => $v) $ad[$tag] = $v;
  $documentTags = avito_schema_document_tags($schema);
  if (in_array('Marking',$documentTags,true) && in_array('NoDocuments',$documentTags,true)) {
    foreach ($schema as $field) if (($documentTags[$field['tag'] ?? ''] ?? '') === 'Marking') {
      $label = $field['label'] ?? $field['tag'];
      $p['_avito_marking'][$label] = avito_marking_value($p,$label);
    }
  }
  foreach (avito_product_sources($p) as $facts) {
    if (($facts['wb_verdict']['status'] ?? null) === 2 && !$documentReview['hold']) $warnings[] = 'Wildberries сообщил о проблеме проверки документов. Сверьте разрешительные документы и товарные коды.';
  }
  $context = $schema ? avito_documents_context($p, $cat, $schema, $documents, [$codes['values'], $codes['conflicts']]) : '';
  $confirmed = avito_documents_confirmed((int)$p['id'], $context);
  if (!$documents && !$confirmed && !$documentReview['hold']) $warnings[] = 'Разрешительные документы не найдены. Проверьте требования к товару.';
  if (!$confirmed && !empty(setting_raw('avito_no_documents')[$p['id']])) {
    $warnings[] = 'Подтвердите заново, какие документы не требуются. Предыдущая отметка устарела.';
  }
  $avail = $s['availability'];
  if ($avail === 'auto') $avail = ($p['stock'] ?? '') === 'in' ? 'В наличии' : 'Под заказ';
  if (in_array($avail, ['В наличии', 'Под заказ'], true)) $ad['Availability'] = $avail;
  $country = $s['country_attr'] !== '' ? avito_country((string)avito_attr_code($p, $s['country_attr'])) : '';
  if ($country === '') $country = avito_country((string)(avito_attr($p, ['Страна производства', 'Страна-изготовитель', 'Страна происхождения', 'Страна происхождения товара', 'Страна изготовления', 'Страна производитель', 'Страна']) ?? ''));
  if ($country === '') $country = avito_part_source_value($p,'CountryExpedition');
  if ($country === '' && $s['country'] !== '') $country = avito_country((string)$s['country']);
  if ($country !== '') $ad['CountryExpedition'] = $country;
  elseif (!$schema) $problems[] = 'Не указана страна происхождения — Авито требует её с 01.12.2026. Укажите страну в карточке товара или в «Авито» → «Настройки» → «Поля карточки»';
  $nds = $s['nds'] === 'attr' ? (string)(avito_attr($p, ['Ставка НДС']) ?? '') : (string)$s['nds'];
  if ($nds !== '') { $n = preg_match('~без~iu', $nds) ? 'Без НДС' : preg_replace('~\D~', '', $nds); if (in_array($n, ['Без НДС', '0', '5', '7', '10', '22'], true)) $ad['NDS'] = $n; }
  if ($s['delivery']) $ad['Delivery'] = array_values($s['delivery']);
  // вес (кг, дробный) и размеры упаковки (см, Авито принимает только целые — округляем вверх)
  $dims = $s['dims'] ? ['WeightForDelivery' => $s['dim_weight'], 'LengthForDelivery' => $s['dim_length'], 'HeightForDelivery' => $s['dim_height'], 'WidthForDelivery' => $s['dim_width']] : [];
  foreach ($dims as $tag => $code) {
    if ($code === '') continue;
    $canonical = ['WeightForDelivery'=>'package-weight','LengthForDelivery'=>'package-length','HeightForDelivery'=>'package-height','WidthForDelivery'=>'package-width'][$tag];
    if ($code === $canonical) { $dimensionValues ??= product_dimension_values($p['attrs'] ?? []); $v = $dimensionValues[$code] ?? 0; }
    else { $field = product_spec_fields()[$code] ?? []; $v = product_dimension_amount($p['attrs'][$code] ?? null, (string)(($field['unit'] ?? '') ?: ($tag === 'WeightForDelivery' ? 'кг' : 'см'))) ?? 0; }
    if ($v <= 0) continue;
    $ad[$tag] = $tag === 'WeightForDelivery' ? rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') : (string)(int)ceil($v - 1e-9);
  }
  $images = [];
  $gallery=isset($p['_avito_gallery'])?$p['_avito_gallery']:(function_exists('product_gallery_unique')?product_gallery_unique($p['photos']):$p['photos']);
  foreach (array_slice($gallery,0,AVITO_PHOTOS_MAX) as $ph) if((int)($ph['id']??0)>0) $images[]=avito_photo_url($ph);
  $images=array_values(array_unique($images));
  if(!$images) $problems[]='Нет доступных фото';
  if ($images) $ad['Images'] = $images;
  if (in_array($s['listing_fee'], ['Package', 'PackageBBL', 'BBL'], true)) $ad['ListingFee'] = $s['listing_fee'];
  $supportsCars=$leaf && ($schema?in_array('CompatibleCars',array_column($schema,'tag'),true):in_array('CompatibleCars',$leaf['optional']??[],true));
  $cars = $s['cars'] && $supportsCars ? avito_cars($p) : [];
  if ($cars) $ad['CompatibleCars'] = $cars;
  if (!in_array($ad['Condition'], ['Новое','Б/у'], true)) $warnings[] = 'Проверьте состояние товара в настройках';
  $descInfo = avito_description_info($p);
  if ($descInfo['removed']) $warnings[] = 'В исходном тексте найдены рискованные фрагменты. В описание для Авито вошли только сведения о детали и её подборе.';
  if (mb_strlen((string)$ad['Description']) > AVITO_DESC_MAX || trim((string)$ad['Description']) === '') $problems[] = 'Некорректная длина описания';
  if (count(array_intersect(['WeightForDelivery','LengthForDelivery','HeightForDelivery','WidthForDelivery'], array_keys($ad))) < 4) $warnings[] = 'Не все параметры упаковки заполнены';
  if ($s['cars'] && $supportsCars && !$cars && !empty($p['compat'])) $warnings[] = 'Совместимость не подтверждена справочником Авито (модель / поколение)';
  if ($fields = $schema) {
    $plan = $GLOBALS['avito_memo']['schema_plans'][$leaf['slug']] ??= avito_schema_plan($fields);
    if (avito_omit_reviewed_certificate($p,$documents,$confirmed)) {
      unset($documents['Certificate'],$ad['Certificate']);
      $warnings[]='В онлайн-таблице Авито подтверждено «Документы не нужны». Сертификат остаётся в карточке сайта.';
    }
    $extra = avito_schema_apply($p, $cat, $fields, $ad, $oemInfo, $codes['values'], $documents, $confirmed, $plan);
    $ad=$extra['ad'];
    if ($confirmed && !array_intersect_key($ad, array_flip(array_keys(array_filter(avito_schema_document_tags($schema), static fn($kind) => $kind === 'NoDocuments'))))) {
      $warnings[] = 'Отметка сохранена. По текущей схеме Авито поле недоступно для этой карточки.';
    }
    $warnings=array_merge($warnings,$extra['warnings']);$problems=array_merge($problems,$extra['problems']);
    if ($manualDescription !== null) {
      if (($ad['Description'] ?? '') !== $manualDescription)
        $problems[] = 'Своё описание не помещается в поле категории Авито. Сократите текст в предпросмотре.';
    } elseif (isset($ad['Description'])) {
      $ad['Description'] = avito_schema_description_facts((string)$ad['Description'], $ad, $fields);
    }
  } else {
    $warnings[] = 'Актуальные поля категории не получены из API. Обновите их в «Авито → Категории»; используется встроенный справочник.';
  }
  if ($addressId !== '' && (!$schema || ($ad['SellerAddressID'] ?? null) !== $addressId || isset($ad['Address']))) {
    $problems[] = 'Схема категории не подтвердила ID адреса. Обновите поля Авито или укажите адрес текстом.';
  }
  if ($leaf && !$schema) $problems[] = 'Для категории ещё нет схемы XML от Авито. Обновите поля в разделе «Категории».';
  if ($schema) {
    $sentCodes = [];
    $activeCodes = [];
    $classTags=avito_schema_classification_tags($schema);
    foreach ($schema as $field) {
      $tag=$field['tag']??'';
      if (isset($classTags[$tag]) && avito_schema_active_rule($field,$ad)) $activeCodes[$classTags[$tag]]=true;
    }
    foreach (avito_schema_classification_tags($schema) as $tag => $kind) {
      if (!empty($ad[$tag])) $sentCodes[$kind] = true;
      if (empty($codes['conflicts'][$kind])) continue;
      foreach ($schema as $field) if (($field['tag'] ?? '') === $tag && ($rule = avito_schema_active_rule($field, $ad))) {
        $options=[];
        foreach ($codes['conflicts'][$kind] as $value=>$markets) $options[]=$value.' ('.implode(', ',array_unique($markets)).')';
        $message = 'Разные значения «' . ($field['label'] ?? $tag) . '» в ответах площадок. '.implode(' / ',$options);
        if (!empty($rule['_required']) || count($activeCodes)===2) $problems[] = $message;
        else $warnings[] = $message;
        break;
      }
    }
    // Store policy: when both fields are applicable never submit a partial pair.
    if (isset($activeCodes['TNVED'],$activeCodes['OKPD2'])) {
      foreach(array_diff_key(['TNVED'=>'ТН ВЭД','OKPD2'=>'ОКПД 2'],$sentCodes,$codes['conflicts']) as $label)
        $problems[]='Для выгрузки не хватает кода «'.$label.'». Сверьте данные площадок и карточки товара.';
    }
    foreach (array_diff_key(avito_report_required_codes($item), $sentCodes) as $kind => $label) {
      if (isset($activeCodes[$kind])) $problems[] = 'По отчёту Авито требуется «' . $label . '», но этого значения нет в XML. Проверьте код и поля категории.';
      else $warnings[] = 'В предыдущем отчёте Авито запрашивал «' . $label . '». В текущей категории это поле недоступно.';
    }
  }
  return ['ad' => $ad, 'problems' => array_values(array_unique($problems)), 'warnings' => array_values(array_unique($warnings)), 'oem_info' => $oemInfo, 'schema_missing' => !$schema, 'document_context' => $context, 'document_tags' => array_keys(array_filter(avito_schema_document_tags($schema), static fn($kind) => $kind === 'NoDocuments')), 'documents_until'=>$documentReview['nextChange']];

}

/* ================= отбор и сборка файла ================= */

/** Почему товар не в выгрузке (пусто — в выгрузке, если нет проблем в данных) */
/** A corrected rejection can be retried with the original ID. A block or an
 * explicit account deletion is a separate decision and must be resolved on Avito. */
function avito_moderation_hold(array $item): string {
  $status=$item['avito_status']??'';
  if ($status==='blocked') return 'Авито заблокировал объявление. Проверьте решение в кабинете и обновите статусы.';
  if ($status==='removed') return 'Объявление удалено. Возможность восстановления уточните в Авито, затем обновите статусы. Новый ID не создаётся.';
  if ($status==='unknown') return 'Авито не подтвердил статус объявления. Повторите сверку, прежде чем менять XML.';
  if (in_array($status,['archived','old'],true)) {
    $decision=setting_raw('avito_resubmit')[$item['ad_id']??'']??null;
    if ($decision!==[$status,(string)($item['avito_id']??'')])
      return 'Для повторной проверки с прежним ID отметьте товар и выберите «Действия» → «Вернуть в выгрузку».';
  }
  return '';
}

/** Only an explicit return may re-enable an expired or archived listing.
 * A removed or blocked ID is never recycled. No title or provider status is edited here. */
function avito_change_selection(array $ids, bool $include,array $filters=[]): int {
  $ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
  if (!$ids) return 0;
  db()->beginTransaction();
  try {
    avito_check_bulk_filters($ids,$filters);
    $decisions=setting_raw('avito_resubmit') ?: [];
    $accepted=[];
    foreach (q_all('SELECT product_id,ad_id,avito_id,avito_status FROM avito_items WHERE product_id IN ('.implode(',',$ids).')') as $r) {
      $key=$r['ad_id'];
      if ($include && in_array($r['avito_status'],['removed','blocked','unknown'],true)) continue;
      unset($decisions[$key]);
      if ($include && in_array($r['avito_status'],['old','archived'],true))
        $decisions[$key]=[$r['avito_status'],(string)$r['avito_id']];
      $accepted[]=(int)$r['product_id'];
    }
    if ($accepted) {
      if ($decisions!==(setting_raw('avito_resubmit')?:[])) setting_save('avito_resubmit',$decisions);
      q('UPDATE avito_items SET '.($include?'excluded=0,test=1':'excluded=1,test=0').' WHERE product_id IN ('.implode(',',$accepted).')');
      avito_touch();
    }
    db()->commit();
    return count($accepted);
  } catch(Throwable $e) { if (db()->inTransaction()) db()->rollBack(); throw $e; }
}
function avito_scope_reason(array $p, array $item, array $rules, array $s): string {
  if (!(int)$p['published']) return 'Скрыт на сайте';
  if (!shop_source_matches($p, $s)) return 'Магазин товара не выбран в настройках Авито';
  if ((int)$item['excluded']) return 'Отмечен «Не выгружать на Авито»';
  if ($hold=avito_moderation_hold($item)) return $hold;
  if (empty($item['in_feed']) && ($item['avito_status']??'')!=='active' && shop_sources_missing($p,$s))
    return 'Товар отсутствует в последних полных ответах выбранных магазинов. Проверьте привязку и ключ продавца.';
  $cat = $rules[(int)$p['category_id']] ?? null;
  if ($cat && ($cat['off'] || !$cat['leaf'])) {
    $name = (string)(categories_all(false)[(int)$p['category_id']]['name'] ?? '');
    if (!$cat['leaf']) return avito_cat_note($name) ?: 'Для категории не выбран раздел Авито — выберите его в «Авито» → «Категории»';
    return 'Категория выключена в «Авито» → «Категории»';
  }
  if ($s['only_in_stock'] && ($p['stock'] ?? '') !== 'in') return 'Нет в наличии (в настройках — только товары в наличии)';
  if (in_array($s['mode'], ['test','selected'], true) && !(int)$item['test'] && !(int)$item['in_feed'] && ($item['avito_status']??'')!=='active') return 'Не выбрано для выгрузки';
  return '';
}

/**
 * Полный расчёт по каталогу: для каждого товара — строка модуля, цена, объявление, причина исключения.
 * Используется списком в админке, проверкой и сборкой файла.
 */
/** Все товары с расчётом для Авито; $only — только эти товары (строка списка, предпросмотр), без запоминания */
/** Кеш только для чтения списка: не участвует в публикации и не хранит ключи API. */
function avito_view_context(array $s,array $leaves): string {
  // Changes to schema, category, attribute definitions, manufacturer mapping and dictionaries invalidate the view.
  $refs=[];
  foreach (['autocatalog','brands','countries','leaves'] as $name) {
    $fresh=cfg('data_dir').'/avito-ref/'.$name.'.json';
    $f=is_file($fresh)?$fresh:__DIR__.'/avito-ref/'.$name.'.json';
    $refs[$name]=is_file($f)?hash_file('sha256',$f):'';
  }
  $public=$s; unset($public['secret'],$public['client_id'],$public['feed_key']);
  return hash('sha256',serialize([APP_VERSION,date('Y-m-d'),site_url(),$public,$leaves,$refs,attributes_all(),brands_all(false),setting_raw('avito_field_schemas')]));
}
function avito_view_key(array $p,array $item,array $price,?array $rule,$codes,$docs): string {
  // Include all actual input fields (not just updated_at, because import and bulk edits can bypass it).
  unset($p['views']);
  return hash('sha256',serialize([$p,$price,$rule,$codes,$docs,avito_description_override($p),$item['ad_id'],$item['title'],$item['messages']??'',avito_has_previous_listing($item)]));
}
function avito_view_read(string $context): array {
  $file=shop_av_path('avito-view-cache.json');
  if (!is_file($file) || filesize($file)>32*1024*1024) return [];
  $data=json_decode((string)@file_get_contents($file),true);
  return is_array($data)&&($data['context']??'')===$context&&is_array($data['rows']??null)?$data['rows']:[];
}
function avito_view_write(string $context,array $rows): void {
  $json=json_encode(['context'=>$context,'rows'=>$rows],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  if ($json===false||strlen($json)>32*1024*1024) return;
  $dir=cfg('data_dir');$tmp=@tempnam($dir,'avito-view-');if(!$tmp)return;
  @chmod($tmp,0600);
  if (@file_put_contents($tmp,$json)===strlen($json)) @rename($tmp,shop_av_path('avito-view-cache.json'));
  if(is_file($tmp)) @unlink($tmp);
}
/** A dependency on specific photos requires the same gallery as the final XML.
 * A plain required Images field only distinguishes an empty gallery from a nonempty one. */
function avito_schema_needs_gallery(array $nodes): bool {
  foreach ($nodes as $node) {
    if (!is_array($node)) continue;
    if (($node['source_field_tag']??null)==='Images' || avito_schema_needs_gallery($node)) return true;
  }
  return false;
}

/** Only genuinely new WB cards after opt-in. Never infer identity from an offer code. */
function avito_new_wb_candidates(array $s): array {
  $after=(int)($s['new_wb_after']??0);
  if (!$after || $s['mode']!=='selected' || avito_status_review_needed()) return [];
  $selected=shop_source_selection($s);
  $out=[];
  foreach (shop_list('mp') as $shop=>$_) {
    if ($selected!==null && !in_array($shop,$selected,true)) continue;
    $prefix=$shop ? "shop.$shop." : '';
    if (setting_global($prefix.'mp_content_requested')) continue;
    $proof=setting_global('mp_wb_created.'.$shop);
    if (empty($proof['verified']) || $proof['verified']<time()-86400*2) continue;
    foreach ($proof['cards']??[] as $id=>[$nm,$at]) {
      if ($at>$after && $nm!=='') $out[$id]=[(int)$shop,(string)$nm];
    }
  }
  return $out;
}

/** $viewProduct is only for a compact admin projection: 0 for the list or a
 * positive product ID to keep that preview's gallery complete. Full catalogues,
 * audits of live data and XML generation use the default null. */
function avito_catalog(?array $only = null, bool $refresh = false, bool $viewCache = false, ?callable $previewSources = null, ?int $viewProduct = null, array $addToFeed = [], bool $feedOnly = false, bool $isolate = false): array {
  if (($feedOnly || $addToFeed) && (!$refresh || $only!==null || $viewCache || $previewSources!==null)) {
    throw new LogicException('Выбор объявлений требует полной проверки каталога.');
  }
  if ($viewProduct!==null && (!$viewCache || $only!==null || $refresh || $previewSources!==null)) {
    throw new LogicException('Сокращённая галерея допустима только в списке объявлений.');
  }
  // Source replay is only for an isolated CLI reader. Never let it leak into the live XML or view cache.
  if ($previewSources !== null && (PHP_SAPI!=='cli' || !defined('AVTOM_AUDIT_DB') || $viewCache || $refresh || $only!==null || isset($GLOBALS['avito_memo']['catalog']))) {
    throw new LogicException('Повторный разбор доступен только в отдельной проверке для чтения.');
  }
  if ($refresh) avito_catalog_reset();
  if ($only === null && isset($GLOBALS['avito_memo']['catalog'])) return $GLOBALS['avito_memo']['catalog'];
  if ($only !== null && isset($GLOBALS['avito_memo']['catalog'])) return array_intersect_key($GLOBALS['avito_memo']['catalog'], array_flip($only));
  $s = avito_settings();
  @ini_set('memory_limit', '512M');
  $progress = $GLOBALS['avito_progress'] ?? null;
  if ($progress) $progress('Читаем карточки и цены');
  $wbNew=$addToFeed ? [] : avito_new_wb_candidates($s);
  // In manual mode only explicitly picked, active and previous items can enter
  // this file. All of them must still take part in the same duplicate checks.
  if ($isolate && $feedOnly && $addToFeed && in_array($s['mode'],['selected','test'],true)) {
    // All three duplicate checks require identical internal SKUs. Keep those
    // competitors, but never regenerate unrelated published ads from drafts.
    $target=implode(',',array_map('intval',array_keys($addToFeed)));
    $prior=q_all("SELECT a.product_id FROM avito_items a JOIN products p ON p.id=a.product_id
        WHERE (a.in_feed=1 OR a.avito_status='active') AND p.sku IN (SELECT sku FROM products WHERE id IN ($target))");
    $only=array_values(array_unique(array_merge(array_keys($addToFeed),array_column($prior,'product_id'))));
  } elseif ($feedOnly && in_array($s['mode'],['selected','test'],true)) {
    // A pending flag on an unrelated, never-published row must not expand a
    // manual batch. Active and previous ads still participate in duplicate checks.
    $pending=$addToFeed ? '' : 'test=1 OR ';
    $prior = array_column(q_all("SELECT product_id FROM avito_items WHERE {$pending}in_feed=1 OR avito_status='active'"),'product_id');
    $only = array_values(array_unique(array_merge($prior,array_keys($addToFeed),array_keys($wbNew))));
  }
  $products = products_all(true, $refresh, $only);
  if (!$products) return [];
  @ini_set('memory_limit', '512M'); // 3000+ карточек с характеристиками и фото
  $published = array_flip(array_map('intval', array_column(q_all('SELECT id FROM products WHERE published = 1 AND NOT EXISTS (SELECT 1 FROM categories c WHERE c.id=products.category_id AND c.published=0)' . ($only !== null ? ' AND id IN (' . implode(',', array_map('intval',array_keys($products))) . ')' : '')), 'id')));
  $items = avito_items(array_keys($products));
  $rules = avito_cat_rules();
  $leaves = avito_leaves();
  $snap = setting_raw('mp_display_prices') ?: [];
  $manual = mp_manual_price_rows(array_keys($products));
  $cacheEnabled=$viewCache && $only===null && !$refresh;
  $context=$cacheEnabled?avito_view_context($s,$leaves):'';
  $old=$cacheEnabled?avito_view_read($context):[]; $next=[];$miss=0;
  $codesMap=$cacheEnabled?(array)(setting_raw('avito_product_codes')?:[]):[];
  if ($cacheEnabled) foreach (setting_raw('avito_online')['codes']??[] as $id=>$entry) $codesMap[$id]=[$codesMap[$id]??null,$entry];
  $docsMap=$cacheEnabled?(array)(setting_raw('avito_no_documents')?:[]):[];
  $out = [];
  $sources = mp_product_sources(array_keys($products),withWbDescription:true);
  $collisions=avito_number_collisions(q('SELECT id,sku FROM products'));
  if ($previewSources !== null) $previewSources($sources,$published);
  $fullGallery=$products;
  if ($viewProduct!==null) {
    $fullGallery=[];
    $needsGallery=[];
    foreach ($products as $id=>$product) {
      $leaf=$rules[(int)$product['category_id']]['leaf']??'';
      $slug=$leaves[$leaf]['slug']??'';
      $needsGallery[$slug]??=$slug!=='' && avito_schema_needs_gallery(avito_schema_fields($slug));
      if ($id===$viewProduct || $needsGallery[$slug]) $fullGallery[$id]=$product;
    }
  }
  $fingerprints=function_exists('gallery_fingerprints_for_products')?gallery_fingerprints_for_products($fullGallery):null;
  $processed=0;
  foreach ($products as $id => $p) {
    if ($processed%16===0 && isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    if ($progress && $processed%16===0) $progress($feedOnly && $addToFeed ? 'Сверяем выбор с каталогом' : 'Проверяем карточки', $processed, count($products));
    $processed++;
    $p['_mp_sources'] = $sources[$id] ?? [];
    if (isset($collisions[$id])) $p['_avito_number_collision']=true;
    if ($fingerprints!==null) {
      // Keep the exact source preference and URL checks. A pixel duplicate can
      // only remove a later image, never the first valid one. Lists do not use
      // the image count here. Shared galleries are checked separately below.
      $p['_avito_gallery']=isset($fullGallery[$id])
        ? product_gallery_unique($p['photos'],$fingerprints)
        : array_slice(product_gallery_unique($p['photos'],[]),0,1);
    }
    $p['published'] = isset($published[$id]) ? 1 : 0; // скрытая категория = скрытый товар
    $item = $items[$id];
    // A proposed selection is temporary until the same XML passes validation and is committed.
    // Keep explicit exclusions, archived items and moderation decisions outside bulk adds.
    if (isset($addToFeed[$id]) && empty($item['excluded'])) $item['test']=1;
    if (isset($wbNew[$id]) && !$item['excluded'] && !avito_has_history($item)) {
      $wb=avito_product_sources($p)['wb']??null;
      if ($wb && $wbNew[$id]=== [(int)($wb['shop_id']??0),(string)($wb['external_id']??'')])
        $item['test']=1;
    }
    $price = avito_price($p, $item, $rules[(int)$p['category_id']] ?? null, $s, $snap, $manual[$id] ?? []);
    $reason = avito_scope_reason($p, $item, $rules, $s);
    $baseReason=avito_scope_reason($p, array_replace($item,['excluded'=>0,'test'=>1]),$rules,$s);
    if ($baseReason==='' && (int)$s['min_price']>0 && $price['price']!==null && $price['price']<(int)$s['min_price']) {
      $baseReason='Цена ниже минимальной для Авито (' . (int)$s['min_price'] . ' ₽)';
      if (empty($item['excluded'])) $reason=$baseReason;
    }
    if ($cacheEnabled) {
      $key=avito_view_key($p,$item,$price,$rules[(int)$p['category_id']]??null,$codesMap[$id]??null,$docsMap[$id]??null);
      if (($old[$id]['key']??'')===$key && isset($old[$id]['built']['ad'],$old[$id]['built']['oem_info'])
          && ($old[$id]['built']['documents_until'] ?? PHP_INT_MAX)>time()) $built=$old[$id]['built'];
      else { $built=avito_build_ad($p,$item,$s,$rules,$leaves,$price); $miss++; }
      $next[$id]=['key'=>$key,'built'=>$built];
    } else $built = avito_build_ad($p, $item, $s, $rules, $leaves, $price);
    $out[$id] = ['p' => $p, 'item' => $item, 'price' => $price, 'reason' => $reason, 'base_reason'=>$baseReason, 'ad' => $built['ad'], 'problems' => $built['problems'], 'warnings' => $built['warnings'],
      'oem_info' => $built['oem_info'], 'schema_missing' => $built['schema_missing'], 'document_context' => $built['document_context'], 'document_tags' => $built['document_tags'], 'documents_until'=>$built['documents_until'] ?? null, 'in_feed' => $reason === '' && !$built['problems']];
  }
  if ($progress) $progress($feedOnly && $addToFeed ? 'Сверка каталога завершена' : 'Карточки проверены', $processed, count($products));
  if ($cacheEnabled && ($miss || count($old)!==count($next))) avito_view_write($context,$next);
  if ($only === null || $feedOnly) avito_check_duplicates($out,$viewProduct===null?$fingerprints:null);
  // A reduced view must never become the full catalogue in a later call.
  if ($only !== null || $previewSources!==null || $viewProduct!==null || $addToFeed || $feedOnly) return $out;
  return $GLOBALS['avito_memo']['catalog'] = $out;
}
/**
 * A filter kit can share an original number with a kit containing a different
 * filter. Only compare fully recognisable lists on the linked WB card. A
 * seller suffix, barcode or list of compatible cars is not a component.
 */
function avito_filter_kit_evidence(array $p): ?array {
  $pattern='~\b(?:комплект|набор)\s+(?:автомобильных\s+)?фильтров\b~iu';
  if (!preg_match($pattern,(string)($p['name']??''))) return null;
  $empty=['parts'=>[],'seal'=>'','numbers'=>[],'properties'=>[]];
  if (!isset($p['_mp_sources']['wb'])) return $empty;
  $wb=avito_product_sources($p)['wb']??[];
  $sku=trim((string)($p['sku']??''));
  if (!preg_match('~^[1-9]\d{0,19}$~D',(string)($wb['external_id']??'')) ||
      !preg_match($pattern,(string)($wb['title']??'')) || $sku==='' || strlen($sku)>120 ||
      $sku!==trim((string)($wb['offer_code']??''))) return $empty;
  // A hyphen within a code separates digits or a letter prefix from
  // digits. Keep final letters like OF4319E; strip only a model suffix
  // attached to the last component. Never rewrite the actual seller SKU.
  $tokens=explode('/',strtoupper($sku));
  $empty['properties']=avito_description_parameters($p,['wb'=>$wb],'');
  ksort($empty['properties']);
  if (count($tokens)<3 || count($tokens)>8) return $empty;
  $last=array_key_last($tokens);
  $tokens[$last]=preg_replace('~-[A-Z][A-Z0-9.]{0,15}$~D','',$tokens[$last]);
  $parts=$families=[];
  foreach ($tokens as $token) {
    if (preg_match('~^([A-Z]{1,4})-?[0-9]{3,8}[A-Z]{0,2}$~D',$token,$m)) $families[$m[1]]=true;
    elseif (!preg_match('~^(?=(?:-?[0-9]){6,10}$)[0-9]{2,10}(?:-[0-9]{2,8}){0,2}$~D',$token)) return $empty;
    $parts[]=str_replace('-','',$token);
  }
  if (count($families)<3) return $empty;
  sort($parts,SORT_STRING);
  $contents=implode(' ',mp_fact_values($wb['attributes']['Комплектация']??[]));
  preg_match('~\b(?:прокладка(?:\s+сливной\s+пробки)?|уплотнительное\s+кольцо)\b~iu',$contents,$found);
  $seal=mb_strtolower($found[0]??'');
  $numbers=[];
  foreach ($wb['wb_oem_fields']??[] as $label=>$values) {
    if (avito_oem_kind($label)!==1) continue;
    foreach (avito_oem_values($values) as $value) $numbers[$value]=true;
  }
  $properties=$empty['properties'];
  $quantity=$properties['Количество в комплекте']??'';
  // "Количество в наборе" sometimes counts filters alone, sometimes the
  // seal as well. Prefer explicit per-filter counts when present.
  $filters=[];
  foreach (avito_description_kit(['wb'=>$wb]) as $part=>$count) {
    if (mb_stripos($part,'фильтр')!==false) $filters[$part]=$count;
  }
  if (count($filters)>=3) {
    unset($properties['Количество в комплекте']);
    $properties+=$filters;
    ksort($properties);
  }
  return compact('parts','seal','numbers','properties','quantity');
}

/** Compare positive evidence on both sides. Unknown formats keep the normal safeguards. */
function avito_different_filter_kits(array $kits,int $a,int $b): bool {
  if (!isset($kits[$a],$kits[$b])) return false;
  if ($kits[$a]['parts'] && $kits[$b]['parts'] && $kits[$a]['parts']!==$kits[$b]['parts']) return true;
  foreach ($kits[$a]['properties'] as $key=>$value) {
    if (isset($kits[$b]['properties'][$key]) && $kits[$b]['properties'][$key]!==$value) return true;
  }
  return false;
}

function avito_duplicate_explanation(array $catalog,array $kits,int $id,int $other,string $photos='',string $common=''): string {
  $prior=$catalog[$other]['p']['sku'];
  $result='Повтор карточки «'.$prior.'» возможен. У товара №'.$other.' совпадают производитель';
  $oem=$catalog[$id]['oem_info']['original']??'';
  if ($common!=='') $result.=' и один из номеров оригинала в WB ('.$common.')';
  else $result.=$oem!==''?' и номер оригинала '.$oem:' и номер детали';
  $result.=$photos===''?'.':'. Совпадают фото ('.$photos.').';
  if (!isset($kits[$id],$kits[$other])) return $result.' Сверьте комплектацию и сторону установки. Для одной детали оставьте одно объявление.';
  if (!empty($kits[$id]['parts']) && $kits[$id]['parts']===$kits[$other]['parts']) {
    $result.=' В обоих артикулах указаны '.implode(', ',$kits[$id]['parts']).'.';
    if ((bool)$kits[$id]['seal']!==(bool)$kits[$other]['seal']) {
      $with=$kits[$id]['seal']?$id:$other;
      return $result.' Только у №'.$with.' в комплектации WB есть «'.$kits[$with]['seal'].'». Проверьте наличие этой детали. Если состав отличается, уточните коды и комплектацию в WB и повторите импорт.';
    }
    if ($kits[$id]['quantity'] && $kits[$other]['quantity'] && $kits[$id]['quantity']!==$kits[$other]['quantity']) {
      $result.=' Число фильтров в списке комплектации совпадает, но поле «Количество в наборе» различается. Уточните подсчёт в WB.';
    }
  } else $result.=' Проверьте коды отдельных фильтров в обоих комплектах.';
  return $result.' Для одинакового комплекта укажите все подходящие автомобили в одном объявлении.';
}

function avito_duplicate_priority(array $row):int {
  $status=$row['item']['avito_status']??'';
  if ($status==='active') return 3;
  if (avito_has_previous_listing($row['item']) &&
      !in_array($status,['rejected','blocked','removed','archived','old'],true)) return 2;
  return (int)$row['in_feed'];
}

/** Similar OEMs are often legitimate variants. Block only a repeat of the same product facts. */
function avito_check_duplicates(array &$catalog, ?array $fingerprints=null): void {
  $similar = [];
  $same = [];
  $kits=$compositions=[];
  foreach ($catalog as $id => $row) {
    $ad = $row['ad'];
    $product = $row['p'];
    $number = avito_norm($row['oem_info']['original'] ?: $row['oem_info']['value']);
    $brand = avito_norm((string)($ad['Brand'] ?? ''));
    if (!$product['published'] || $brand === '' || $number === '') continue;
    // Compare the exact site SKU before any lossy conversion to Avito's OEM format.
    // WB identity during import is still store + nmID.
    $sku=(string)($product['sku']??'');
    $similar[$brand . '|' . $number][] = $id;
    if (($kit=avito_filter_kit_evidence($product))!==null) $kits[$id]=$kit;
    // В файл может попасть и старая полная версия проблемного объявления.
    if (!empty($row['item']['excluded']) || ($row['problems'] && !avito_oem_guard_count([$row])) || $row['base_reason'] !== '') continue;
    $cars=$ad['CompatibleCars'] ?? [];
    sort($cars);
    // Text about a particular car may vary even for the very same kit.
    // Use the structured source rather than the newly generated prose.
    if (isset($kits[$id])) {
      $details=$kit['properties'];
      // Do not depend on which filter's OEM happens to be first in WB.
      if ($kit['parts'] && $kit['numbers']) {
        $key=serialize([$sku,$brand,(int)$product['category_id'],avito_norm($row['oem_info']['part']??''),
          avito_norm((string)($product['kit']??'')),$kit['parts'],$details]);
        $compositions[$key][]=$id;
      }
    } else {
      // Seller references are compared separately, without normalising punctuation.
      $description=(string)($ad['Description']??'');
      $details=avito_description_without_numbers(explode("\n",$description,2)[1]??$description);
      $details=preg_replace('~^Артикул: [^\n]*(?:\n|$)~u','',$details,1);
      $details=preg_replace('~^Номер(?:а)? OEM: [^\n]*(?:\n|$)~u','',$details,1);
      // Рекомендации по подбору не отличают две одинаковые детали.
      $details=preg_replace('~^\n(?!Применимость:|Производитель:|В комплекте:|Характеристики:|Страна производства:|Состояние:)[^\n]+\n\n~u',"\n",$details,1);
    }
    $signature = [
      $sku, $brand,
      avito_norm($row['oem_info']['part'] ?: $number),
      $number,
      (int)$product['category_id'],
      avito_norm((string)$product['name']),
      avito_norm((string)($product['kit'] ?? '')),
      $details,
      $cars,
    ];
    $same[hash('sha256', serialize($signature))][] = $id;
  }
  foreach ($similar as $ids) {
    if (count($ids) < 2) continue;
    foreach ($ids as $id) {
      if (isset($kits[$id])) $catalog[$id]['warnings'][] = 'Этот OEM встречается у нескольких комплектов. Сверьте состав перед отправкой. Один и тот же товар нельзя размещать повторно.';
      else $catalog[$id]['warnings'][] = 'Совпадают производитель и номер детали. Сверьте комплектность и сторону установки.';
    }
  }
  $matched=[];
  foreach ($compositions+$same as $group=>$ids) {
    if (count($ids) < 2) continue;
    $ids=array_values(array_filter($ids,static fn($id)=>!isset($matched[$id])));
    if (count($ids)<2) continue;
    usort($ids,static fn($a,$b)=>(avito_duplicate_priority($catalog[$b])<=>avito_duplicate_priority($catalog[$a])) ?: ($a<=>$b));
    // Keep the highest priority listing per verified set of components.
    // Without reliable codes on both sides the original safeguards apply.
    $first=$ids[0];
    $primaries=[];
    foreach ($ids as $id) {
      $primary=$first;
      $common=$photos='';
      if (isset($compositions[$group])) {
        $numbers=$kits[$id]['numbers'];
        $primary=$id;
        foreach ($numbers as $n=>$_) {
          if (!isset($primaries[$n])) continue;
          $primary=$primaries[$n];
          $common=(string)$n;
          break;
        }
        if ($primary===$id) foreach ($numbers as $n=>$_) $primaries[$n]=$id;
      } elseif (!empty($kits[$first]['parts']) && !empty($kits[$id]['parts'])) {
        $key=implode('/',$kits[$id]['parts']);
        $primary=$primaries[$key]??=$id;
      }
      if ($primary===$id) continue;
      $matched[$id]=true;
      if ($common!=='' && $fingerprints) {
        [$selected,$hashes]=avito_duplicate_photos($catalog[$id]['p'],$fingerprints);
        [, $prior]=avito_duplicate_photos($catalog[$primary]['p'],$fingerprints);
        $n=count(array_intersect_key($hashes,$prior));
        if ($n>=4) $photos=$n.' из '.$selected;
      }
      $message=avito_duplicate_explanation($catalog,$kits,$id,$primary,$photos,$common);
      if (avito_duplicate_priority($catalog[$id])>=2) {
        $catalog[$id]['warnings'][] = $message . ' Сверьте опубликованные объявления перед ручным исключением.';
        continue;
      }
      $catalog[$id]['problems'][] = $message;
      $catalog[$id]['in_feed'] = false;
    }
  }
  avito_check_shared_galleries($catalog,$similar,$fingerprints,$kits,$matched);
}

function avito_duplicate_photos(array $product,array $fingerprints): array {
  $photos=array_slice(product_gallery_unique($product['photos']??[],$fingerprints),0,AVITO_PHOTOS_MAX);
  $hashes=[];
  foreach ($photos as $photo) {
    $signature=$fingerprints[(int)$photo['id']]??'';
    if (strlen($signature)===1540) $hashes[hash('sha256',$signature)]=true;
  }
  return [count($photos),$hashes];
}

/**
 * An OEM may fit many cars. Detect the same kit advertised with a different
 * vehicle title using the photos actually eligible for the Avito gallery.
 * Compare exact stored signatures only. Common banners alone are insufficient.
 * Never merge products, change seller identities or remove an existing placement.
 */
function avito_check_shared_galleries(array &$catalog, array $similar, ?array $fingerprints, array $kits=[], array $matched=[]): void {
  if (!function_exists('gallery_fingerprints_for_products')) return;
  $groups=$load=[];
  foreach ($similar as $ids) {
    if (count($ids)<2) continue;
    $candidates=[];
    foreach ($ids as $id) {
      $row=$catalog[$id];
      if (isset($matched[$id]) || !empty($row['item']['excluded']) || count($row['p']['photos']??[])<4) continue;
      if ($row['base_reason']!=='' && !avito_moderation_hold($row['item'])) continue;
      $p=$row['p'];
      $attrs=avito_part_source_attributes($p);
      $p['_avito_part_attrs']=$attrs;
      $key=serialize([(string)($p['sku']??''),(int)$p['category_id'],avito_norm((string)($p['kit']??'')),
        avito_norm((string)($row['oem_info']['part']??'')),avito_part_source_value($p,'Side'),avito_part_source_value($p,'Quantity')]);
      $candidates[$key][]=$id;
    }
    foreach ($candidates as $group) {
      if (count($group)<2) continue;
      $groups[]=$group;
      if ($fingerprints===null) foreach ($group as $id) $load[$id]=['photos'=>$catalog[$id]['p']['photos']];
    }
  }
  if (!$groups) return;
  $fingerprints??=gallery_fingerprints_for_products($load);
  $rank=static function($row) {
    if ($row['base_reason']!=='') return 0;
    if (($priority=avito_duplicate_priority($row))>=2) return $priority;
    if ($row['problems']) return 0;
    return $row['in_feed'] ? 1 : -1;
  };
  foreach ($groups as $ids) {
    usort($ids,static fn($a,$b)=>($rank($catalog[$b])<=>$rank($catalog[$a])) ?: ($a<=>$b));
    $known=$sizes=[];
    foreach ($ids as $id) {
      if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
      [$size,$hashes]=avito_duplicate_photos($catalog[$id]['p'],$fingerprints);
      if (count($hashes)<4) continue;
      $votes=[];
      foreach ($hashes as $key=>$_) foreach ($known[$key]??[] as $other) $votes[$other]=1+($votes[$other]??0);
      arsort($votes);
      foreach ($votes as $other=>$count) {
        if ($count<4 || $count*5 < max($sizes[$other],$size)*4) continue;
        if (avito_different_filter_kits($kits,$id,$other)) continue;
        $message=avito_duplicate_explanation($catalog,$kits,$id,$other,$count.' из '.$size);
        if (abs($rank($catalog[$id]))===1) {
          $catalog[$id]['problems'][]=$message;
          $catalog[$id]['in_feed']=false;
        } else $catalog[$id]['warnings'][]=$message;
        break;
      }
      // Existing and selected items were sorted first. Keep unselected candidates
      // in the index as well, so the manual list reveals duplicates before selection.
      if ($rank($catalog[$id])===0) continue;
      $sizes[$id]=$size;
      foreach ($hashes as $key=>$_) $known[$key][]=$id;
    }
  }
}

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
    } elseif (is_array($v)) {
      $w->startElement($tag);
      foreach ($v as $option) $w->writeElement('Option', (string)$option);
      $w->endElement();
    } else $w->writeElement($tag, preg_replace('~[^\\x{9}\\x{A}\\x{D}\\x{20}-\\x{D7FF}\\x{E000}-\\x{FFFD}\\x{10000}-\\x{10FFFF}]~u', '', (string)$v) ?? '');
  }
  $w->endElement();
}

/**
 * Собирает файл автозагрузки, отмечает в avito_items, что ушло в файл и что изменилось.
 * Возвращает ['file','count','at'].
 */
class AvitoOemGuard extends DomainException {}
final class AvitoPartialSelection extends DomainException {
  public function __construct(public readonly array $issues,public readonly array $remaining,public readonly string $readyHash) {
    parent::__construct('Для выбранных полей не хватает данных. '.implode(' — ',reset($issues)));
  }
}
class AvitoDocumentGuard extends AvitoOemGuard {}
class AvitoBuildBusy extends AvitoOemGuard {}
class AvitoSnapshotChanged extends AvitoBuildBusy {}
class AvitoSelectionChanged extends AvitoBuildBusy {}

// Brief contention at the end of a background import is normal. Share one
// bounded deadline across the feed and both import locks, before any write.
function avito_snapshot_lock($handle,int $mode,int $deadline): bool {
  while (!flock($handle,$mode|LOCK_NB,$busy)) {
    $left=$deadline-hrtime(true);
    if (!$busy || $left<=0) return false;
    usleep(min(50000,max(1,intdiv($left,1000))));
  }
  return true;
}

// В фильтре используется производитель детали из каталога, не марка автомобиля.
function avito_brand_id(array $p): int {
  return (int)($p['brand_id']??0) ?: -1;
}
/** История выгрузки не зависит от готовности товара к следующей отправке. */
function avito_has_history(array $item): bool {
  return !empty($item['in_feed']) || !empty($item['feed_at']) || !empty($item['avito_id'])
    || !empty($item['avito_status']) || !empty($item['removed_at']);
}

function avito_matches_history(array $item, string $history): bool {
  return match ($history) {
    '' => true,
    'new' => !avito_has_history($item),
    'prior' => avito_has_history($item),
    'in_file' => !empty($item['in_feed']),
    'limited' => !empty($item['in_feed']) && avito_edit_limit($item)>0,
    'active_out' => empty($item['in_feed']) && ($item['avito_status'] ?? '') === 'active',
    default => false,
  };
}

// Проверяем снимок в той же транзакции, в которой меняем отметки, цены или документы.
/** The GET filter and pre-publication check use the same exact brand IDs. */
function avito_brand_matches(array $p,int|string $brands): bool {
  return !$brands || str_contains(','.$brands.',',','.avito_brand_id($p).',');
}
function avito_check_bulk_filters(array $ids,array $filters): void {
  $history=($filters['history']??'')!=='' || ($filters['multiple']??'')!=='';
  if (!$ids || (!$history && empty($filters['brand']) && empty($filters['category']))) return;
  $sql=$history
    ? 'SELECT p.id,p.category_id,p.brand_id,a.in_feed,a.feed_at,a.removed_at,a.avito_id,a.avito_status,a.messages
       FROM products p JOIN avito_items a ON a.product_id=p.id WHERE p.id IN ('
    : 'SELECT id,category_id,brand_id FROM products WHERE id IN (';
  $products=array_column(q_all($sql.implode(',',array_map('intval',$ids)).')'),null,'id');
  foreach ($ids as $id) avito_check_selection($filters,$products[$id]??null,$products[$id]??null);
}
function avito_check_selection(array $batch, ?array $product, ?array $item=null): void {
  if (!empty($batch['category']) && (int)($product['category_id']??0)!==(int)$batch['category'])
    throw new AvitoBuildBusy('Состав категории изменился. Примените фильтр заново и повторите выбор.');
  if (!empty($batch['brand']) && (!$product || !avito_brand_matches($product,$batch['brand'])))
    throw new AvitoBuildBusy('Бренд товара изменился. Примените фильтр заново и повторите выбор.');
  if (($batch['multiple']??'')!=='' && !avito_multiple_matches($batch['multiple'],$item,avito_multiple_snapshot()))
    throw new AvitoBuildBusy('У выбранного товара изменилась отметка «Несколько штук». Обновите список и проверьте выбор.');
  if (($batch['history']??'')!=='' && (!$item || !avito_matches_history($item,$batch['history'])))
    throw new AvitoBuildBusy('История выгрузки изменилась. Примените фильтр заново и повторите выбор.');
}

/** Explicit maintenance hold covers direct API writes and scheduled HTTP pulls. */
function avito_require_release(): void {
  clearstatcache(true,cfg('data_dir').'/.avito-hold');
  if (cfg('avito_hold',false) || is_file(cfg('data_dir').'/.avito-hold')) throw new AvitoBuildBusy('Отправка и выдача XML приостановлены в конфигурации сайта.');
}
// Never start a bulk release from historic statuses. A completed upload and Core
// must cover the already known ads. A brand-new feed has no statuses to check.
function avito_status_review_needed(): bool {
  if (!avito_configured() || !q_val("SELECT 1 FROM avito_items WHERE in_feed=1 AND
       (coalesce(avito_id,'')<>'' OR coalesce(avito_status,'')<>'') LIMIT 1")) return false;
  $sync=setting_raw('avito_sync') ?: [];
  return !empty($sync['error']) || !empty($sync['live_error']) || !empty($sync['report_error'])
    || !isset($sync['unchecked']) || (int)$sync['unchecked']!==0 || empty($sync['report_verified'])
    || (strtotime($sync['at']??'') ?: 0)<time()-7200;
}
function avito_require_complete_import(bool $all=false): void {
  $settings=setting_raw('avito') ?: [];
  if (($all || ($settings['mode']??'')==='all') && avito_status_review_needed()) {
    throw new AvitoBuildBusy('Перед выгрузкой всего каталога обновите статусы Авито. Нужны полный отчёт и проверка ранее размещённых объявлений.');
  }
  if (($all || ($settings['mode']??'')==='all') && !market_sources_ready(shop_source_selection($settings))) {
    throw new AvitoBuildBusy('Импорт выбранных магазинов не завершён. Проверьте ошибки и совпадения товаров в разделе «Маркетплейсы».');
  }
}
function avito_oem_guard_count(array $catalog): int {
  $n = 0;
  foreach ($catalog as $row) {
    if (empty($row['item']['in_feed']) || !$row['problems']) continue;
    // Если последняя правка отклонена, предыдущее объявление всё ещё может быть активно.
    $status = $row['item']['avito_status'] ?? '';
    if ($status !== 'active' && in_array($row['st']['k'] ?? avito_status($row)['k'], ['rejected', 'hidden', 'off'], true)) continue;
    $reason = $row['reason'];
    if ($reason === '' || str_contains(mb_strtolower($reason), 'не выбран раздел') || str_contains($reason, 'отдельный раздел')) $n++;
  }
  return $n;
}
function avito_ad_hash(array $ad): string {
  return substr(hash('sha256',json_encode($ad,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),0,16);
}

/** Читаем прежние XML-записи только для проблемных ранее отправленных товаров.
 * Не переносим чужие объявления и не пытаемся реконструировать отсутствующие данные. */
function avito_previous_ads(string $file,array $ids,array $confirmationTags,array $documentTags=[]): array {
  if(!$ids || !is_file($file) || !class_exists('XMLReader'))return [];
  $wanted=array_fill_keys(array_map('strval',$ids),true);$found=[];
  $reader=new XMLReader();
  if(!@$reader->open($file,null,LIBXML_NONET))return [];
  try {
    while($reader->read()){
      if($reader->nodeType!==XMLReader::ELEMENT||$reader->localName!=='Ad'||$reader->depth!==1)continue;
      $xml=$reader->readOuterXml();
      if($xml===''||strlen($xml)>2*1024*1024)continue;
      // ID первого уровня написан нашим XMLWriter; DOM нужен только для отдельных заблокированных записей.
      if(!class_exists('DOMDocument'))break;
      $doc=new DOMDocument();if(!@$doc->loadXML($xml,LIBXML_NONET))continue;
      foreach($doc->documentElement->childNodes as $child)if($child instanceof DOMElement&&$child->tagName==='Id'){
        $id=$child->textContent;
        if (isset($wanted[$id])) {
          $hasConfirmation = false; $documents = []; $ad=[];
          foreach ($doc->documentElement->childNodes as $field) if ($field instanceof DOMElement) {
            if (isset($confirmationTags[$field->tagName])) $hasConfirmation = true;
            if (isset($documentTags[$field->tagName])) $documents[$field->tagName] = $field->textContent;
            $tag=$field->tagName;
            if (isset($ad[$tag])) throw new AvitoOemGuard('В прежней записи Авито повторяется поле XML.');
            $children=[];
            foreach ($field->childNodes as $node) if ($node instanceof DOMElement) {
              if ($tag==='Images' && $node->tagName==='Image') $children[]=$node->getAttribute('url');
              elseif ($tag==='CompatibleCars' && $node->tagName==='CompatibleCar') {
                $car=[];
                foreach ($node->childNodes as $part) if ($part instanceof DOMElement) $car[$part->tagName]=$part->textContent;
                $children[]=$car;
              } elseif ($node->tagName==='Option') $children[]=$node->textContent;
              else throw new AvitoOemGuard('Неизвестная структура сохранённого объявления Авито.');
            }
            $ad[$tag]=$children ?: $field->textContent;
          }
          $found[$id] = ['xml'=>$doc->saveXML($doc->documentElement), 'confirmed'=>$hasConfirmation, 'documents'=>$documents,'ad'=>$ad];
          unset($wanted[$id]);
        }
        break;
      }
      if(!$wanted)break;
    }
  } finally {$reader->close();}
  return $found;
}

/** A retained automatic code belongs to the same part, shop and listing, even when its price changes. */
function avito_binding_signature(array $p): string {
  $sources = avito_product_sources($p, $unavailable);
  $links = [];
  foreach (($p['market_ids'] ?? []) + $sources + $unavailable as $market=>$_) {
    $facts = $sources[$market] ?? [];
    $links[$market] = [
      (int)($p['market_shops'][$market] ?? $facts['shop_id'] ?? 0),
      (string)($p['market_ids'][$market] ?? $facts['external_id'] ?? ''),
      (string)($facts['offer_code'] ?? ''), isset($unavailable[$market]),
    ];
  }
  ksort($links);
  return substr(hash('sha256',serialize([(int)$p['id'],(string)$p['sku'],(int)($p['brand_id'] ?? 0),
    (int)($p['category_id'] ?? 0),(string)($p['oem'] ?? ''),$links])),0,32);
}

// A copy change alone cannot invalidate an otherwise identical, currently
// validated ad. Keep the old text. Never reuse stale manual codes or let this
// comparison justify a changed number, certificate, photo or listing ID.
function avito_same_except_copy(array $old,array $current): bool {
  if (!is_string($old['Description']??null) || trim($old['Description'])==='' ||
      mb_strlen($old['Description'])>AVITO_DESC_MAX || empty($current['Description'])) return false;
  unset($old['Description'],$current['Description']);
  ksort($old);ksort($current);
  return avito_same_except_price($old,$current);
}

// A reviewed Avito spreadsheet may omit the exact certificate while
// keeping NoDocuments. Apply the same decision to both XML validation paths.
function avito_omit_reviewed_certificate(array $p,array $documents,bool $confirmed): bool {
  if (!$confirmed || empty($documents['Certificate'])) return false;
  $external=avito_online_override($p);
  return ($external['omit']??null)===$documents['Certificate'];
}

/** Only refresh classifications on a verified, selected listing. The archive
 * is the baseline for everything else. Never infer an exemption from a code. */
function avito_refresh_classification(array $row,array $old,array $tags): array {
  $p=$row['p'];$ad=$row['ad'];
  if (!$tags || !$row['in_feed'] || !empty($row['problems']) || $row['item']['avito_status']!=='active') return [];
  $changes=[];
  foreach ($tags as $tag=>$kind) {
    $next=(string)($ad[$tag]??'');
    if ($next==='' || ($old[$tag]??'')===$next || !avito_edit_code_tag($tag,$kind)) continue;
    $codes??=avito_codes($p);
    if ($codes['conflicts'] || !$codes['pair'] || !array_intersect(['wb','ozon'],$codes['origins'][$kind]??[])) return [];
    $value=avito_code_value($kind,$next);
    if ($value==='' || $value==='Не требуется' || $value!==$codes['pair'][$kind]) return [];
    $changes[$tag]=$next;
  }
  if (!$changes) {
    // A change in source data can also retire just the optional exemption.
    // Do not derive a new document decision from a classification.
    if (!array_intersect_key($old,array_fill_keys($row['document_tags'],true))) return [];
    $codes=avito_codes($p);
    if ($codes['conflicts'] || !$codes['pair']) return [];
    foreach ($tags as $tag=>$kind) {
      if (!isset($old[$tag]) || !avito_edit_code_tag($tag,$kind)
          || $old[$tag]!==($codes['pair'][$kind]??null)
          || !array_intersect(['wb','ozon'],$codes['origins'][$kind]??[])) return [];
    }
  }
  // An old review can be stale because the external seller linkage changed.
  // Require a matching literal seller reference and the same actual part.
  foreach (['Id','Category','Brand','OEM','OriginalOEM','Originality','Condition'] as $tag)
    if (($old[$tag]??null)!==($ad[$tag]??null)) return [];
  if (empty($old['OEM']) || !preg_match(AVITO_DESCRIPTION_SKU_LINE,$old['Description']??'') ||
      !avito_inbound_sku_matches($old['Description'],(string)$p['sku'])) return [];
  foreach ($tags as $tag=>$kind)
    if (isset($old[$tag]) && !isset($ad[$tag])) return [];
  // Remove only a stale absence statement, never a certificate or a marking.
  foreach ($row['document_tags'] as $tag)
    if (isset($old[$tag]) && !isset($ad[$tag])) $changes[$tag]=null;
  return $changes;
}

/** A valid certificate already in the archive does not need a newly checked
 * optional "no documents" flag. The schema is still run without that flag. */
function avito_existing_certificate(array $row,array $old): bool {
  if (!$row['in_feed'] || !empty($row['problems']) || empty($old['Certificate']) || $row['item']['avito_status']!=='active') return false;
  $current=$row['ad'];
  $optional=array_fill_keys($row['document_tags'],true);
  if (!array_intersect_key($current,$optional) || array_intersect_key($old,$optional)) return false;
  return avito_same_except_copy($old,array_diff_key($current,$optional));
}

/** A historical approval may stay in the audit trail even after the XML
 * was rebuilt using current WB/Ozon codes. Validate the actual archived
 * fields rather than treating the presence of a stale decision as its use. */
function avito_retained_market_codes(array $row,array $old,array $codes,array $tags): bool {
  if (empty($row['in_feed']) || $row['problems'] || $row['item']['avito_status']!=='active'
      || !$codes['pair'] || $codes['conflicts'] || empty($old['OEM'])
      || array_intersect_key($old,array_fill_keys($row['document_tags'],true))
      || !preg_match(AVITO_DESCRIPTION_SKU_LINE,$old['Description']??'')
      || !avito_inbound_sku_matches($old['Description']??'',(string)$row['p']['sku'])) return false;
  foreach (['Id','Category','Brand','OEM','OriginalOEM','Originality','Condition'] as $key)
    if (($old[$key]??null)!==($row['ad'][$key]??null)) return false;
  $seen=[];
  foreach ($tags as $tag=>$kind) {
    if (!isset($old[$tag]) && !isset($row['ad'][$tag])) continue;
    if (!avito_edit_code_tag($tag,$kind) || empty($old[$tag])
        || $old[$tag]!==($row['ad'][$tag]??null) || $old[$tag]!==($codes['pair'][$kind]??null)
        || !array_intersect(['wb','ozon'],$codes['origins'][$kind]??[])) return false;
    $seen[$kind]=true;
  }
  return isset($seen['TNVED'],$seen['OKPD2']);
}

/** Recheck the last ad without editing it. Only a temporarily missing automatic code
 * may be recovered from the old XML. Manual approvals cannot outlive their inputs. */
function avito_check_retained(array $row,array $old,array $meta,?string $approval,bool $copyOnly=false,bool $fresh=false,bool $certified=false): void {
  $p=$row['p'];
  $id=$row['item']['ad_id'];
  $codes=avito_codes($p);
  $prior=$meta['manual_codes'][$id]??null;
  $cat=avito_cat_rules()[(int)$p['category_id']]??[];
  $slug=avito_leaves()[$cat['leaf']??'']['slug']??'';
  $schema=$slug!=='' ? avito_schema_fields($slug) : [];
  if (!$schema) throw new AvitoOemGuard('Нет актуальной схемы для прежней записи «'.$p['sku'].'».');
  $tags=avito_schema_classification_tags($schema);
  if ($codes['conflicts'] || (!$fresh && (
      (!empty($codes['stale_manual']) && !$copyOnly && !avito_retained_market_codes($row,$old,$codes,$tags)) || (!$certified && $prior!==$approval) ||
      ($meta['bindings'][$id] ?? null)!==avito_binding_signature($p)))) {
    throw new AvitoDocumentGuard('У товара «'.$p['sku'].'» изменились коды или их подтверждение. Проверьте данные перед выгрузкой.');
  }
  $values=$codes['values'];
  foreach ($tags as $tag=>$kind) {
    if (!isset($old[$tag]) || isset($values[$kind])) continue;
    $value=avito_code_value($kind,(string)$old[$tag]);
    if ($fresh || $approval!==null || !isset($meta['manual_codes']) || $value==='' || $value==='Не требуется') {
      throw new AvitoDocumentGuard('Не удалось подтвердить источник прежнего кода товара «'.$p['sku'].'».');
    }
    $values[$kind]=$value;
  }
  // Preserve the previous title/price/photos. Schema exclusions, allowed options,
  // dependencies and mandatory fields must still accept the entire existing record.
  $plan=$GLOBALS['avito_memo']['schema_plans'][$slug]??=avito_schema_plan($schema);
  $documents=avito_documents($p,$review);
  if ($review['hold']!=='') throw new AvitoDocumentGuard($review['hold']);
  $confirmed=!$certified && avito_documents_confirmed((int)$p['id'],$row['document_context']);
  if (avito_omit_reviewed_certificate($p,$documents,$confirmed)) unset($documents['Certificate']);
  $checked=avito_schema_apply($p,$cat,$schema,$old,$row['oem_info'],$values,$documents,$confirmed,$plan);
  ksort($old);
  ksort($checked['ad']);
  if ($checked['problems'] || $checked['ad']!==$old) {
    throw new AvitoOemGuard('Прежняя запись «'.$p['sku'].'» не соответствует текущей схеме или данным. Проверьте объявление перед выгрузкой.');
  }
}
/** Reads the stored feed without rebuilding it or changing listing status. */
function avito_audit_saved_xml(string $file, array $tagsById): ?array {
  if (!is_file($file) || !class_exists('XMLReader') || !class_exists('DOMDocument')) return null;
  $xml = new XMLReader();
  if (!@$xml->open($file, null, LIBXML_NONET)) return null;
  $seen = $rows = [];
  $isFeed = false;
  $errorsBefore = libxml_use_internal_errors(true);
  libxml_clear_errors();
  try {
    while ($xml->read()) {
      if ($xml->nodeType !== XMLReader::ELEMENT) continue;
      if ($xml->depth === 0) $isFeed = $xml->name === 'Ads';
      if ($xml->depth !== 1 || $xml->name !== 'Ad') continue;
      $entry = $xml->readOuterXml();
      if ($entry === '') return null;
      $doc = new DOMDocument();
      if (!$doc->loadXML($entry, LIBXML_NONET)) return null;
      $fields = [];
      foreach ($doc->documentElement->childNodes as $node) {
        if ($node instanceof DOMElement) $fields[$node->tagName] = trim($node->textContent);
      }
      $id = $fields['Id'] ?? '';
      if ($id === '' || isset($seen[$id])) return null;
      $seen[$id] = true;
      if (!isset($tagsById[$id])) continue;
      $row = [];
      foreach ($tagsById[$id] as $tag => $kind) {
        if (($fields[$tag] ?? '') !== '') $row[$kind][$tag] = $fields[$tag];
      }
      $rows[$id] = $row;
    }
    return $isFeed && !libxml_get_errors() ? $rows : null;
  } finally {
    $xml->close();
    libxml_clear_errors();
    libxml_use_internal_errors($errorsBefore);
  }
}

function avito_blocked_previous(array $catalog): array {
  $out=[];foreach($catalog as $id=>$row)if(avito_oem_guard_count([$row]))$out[$id]=(string)$row['item']['ad_id'];return $out;
}
/** Do not replace the live file if XML is malformed or contains duplicate listing IDs. */
function avito_validate_xml(string $file, int $count): void {
  $reader = new XMLReader();
  if (!$reader->open($file, null, LIBXML_NONET)) throw new DomainException('Не удалось открыть готовый XML для проверки.');
  $oldErrors = libxml_use_internal_errors(true);
  libxml_clear_errors();
  $ids = []; $root = false; $fields = []; $hasImage = false;
  $ads = 0;
  try {
    while ($reader->read()) {
      if ($reader->nodeType === XMLReader::DOC_TYPE) throw new DomainException('В файле Авито недопустим DTD.');
      if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 1) {
        if (isset($fields['SellerAddressID'])
          ? isset($fields['Address']) || !avito_valid_address_id($fields['SellerAddressID'])
          : ($fields['Address'] ?? '') === '') {
          throw new DomainException('Укажите один адрес в записи XML №'.$ads.' — Address или SellerAddressID.');
        }
        foreach (['Id','Category','Title','Description','Price'] as $key) {
          if (($fields[$key] ?? '') === '') throw new DomainException('В записи XML №'.$ads.' отсутствует поле '.$key.'.');
        }
        if (!$hasImage || !preg_match('~^[1-9][0-9]*$~D', $fields['Price'])) throw new DomainException('Проверьте фото и цену записи XML №'.$ads.'.');
        if (isset($ids[$fields['Id']])) throw new DomainException('В готовом XML найден повторный Id объявления.');
        $ids[$fields['Id']] = true;
      }
      if ($reader->nodeType !== XMLReader::ELEMENT) continue;
      if ($reader->depth === 0) {
        $root = $reader->name === 'Ads' && $reader->getAttribute('formatVersion') === '3' && $reader->getAttribute('target') === 'Avito.ru';
      } elseif ($reader->depth === 1) {
        if ($reader->name !== 'Ad' || $reader->isEmptyElement) throw new DomainException('XML содержит некорректную запись объявления.');
        $ads++; $fields = []; $hasImage = false; $parent = '';
      } elseif ($reader->depth === 2) {
        $parent = $reader->name;
        if (isset($fields[$parent])) throw new DomainException('В записи XML №'.$ads.' найдено повторное поле '.$parent.'.');
        $fields[$parent] = in_array($parent, ['Id','Category','Title','Description','Address','SellerAddressID','Price'], true) ? trim($reader->readString()) : true;
      } elseif ($reader->depth === 3 && $parent === 'Images' && $reader->name === 'Image') {
        if (trim((string)$reader->getAttribute('url')) === '') throw new DomainException('В записи XML №'.$ads.' пустая ссылка на фото.');
        $hasImage = true;
      }
    }
    if (!$root || libxml_get_errors() || $ads !== $count || count($ids) !== $count) throw new DomainException('Готовый XML не прошёл проверку структуры.');
  } finally {
    $reader->close();
    libxml_clear_errors();
    libxml_use_internal_errors($oldErrors);
  }
}

function avito_feed_fresh(): bool {
  $meta=setting_raw('avito_feed');
  $file=shop_av_path('avito-feed.xml');
  clearstatcache(true, $file);
  return is_array($meta['manual_codes']??null) && is_file($file) && filesize($file) === ($meta['size'] ?? -1) && ($meta['generator']??'')===APP_VERSION
    && ($meta['documents_until'] ?? PHP_INT_MAX)>time()
    && substr($meta['at'],0,10)===date('Y-m-d') && strtotime($meta['at'])>time()-AVITO_FEED_TTL
    && ($meta['built_dirty']??-1)>=(float)setting_raw('avito_feed_dirty') && !setting_raw('avito_feed_error')
    && isset($meta['checksum']) && hash_equals($meta['checksum'],hash_file('sha256',$file));
}
/**
 * A reviewed batch is calculated under the same lock and rules as the real feed.
 * Only the final, identical batch may persist a selection. A draft is never served
 * by the feed URL, never updates feed metadata and never queues a seller request.
 */
function avito_feed_build(bool $reuse=false, array $batch=[], ?callable $api=null, ?AvitoSelectionBackup $backup=null): array {
  // Only restart a local build cancelled BEFORE it wrote anything. An
  // upload, an API error or an expired confirmation is never retried here.
  try {
    return avito_feed_attempt($reuse,$batch,$api,$backup,false);
  } catch (AvitoSnapshotChanged $e) {
    if (!$batch || db()->inTransaction()) throw $e;
    avito_catalog_reset();
    $progress=$GLOBALS['avito_progress']??null;
    if ($progress) $progress('Каталог обновился. Сверяем выбранные товары ещё раз');
    return avito_feed_attempt($reuse,$batch,$api,$backup,true);
  }
}

function avito_feed_attempt(bool $reuse,array $batch,?callable $api,?AvitoSelectionBackup $backup,bool $second): array {
  $intent=$batch['intent']??'';
  $scope=$batch['scope']??'current';
  if ($batch && (!in_array($intent,['review','save','send','download','direct'],true) || !in_array($scope,['current','picked','selected','all','prices'],true))) {
    throw new DomainException('Уточните состав выгрузки.');
  }
  $review=$intent==='review';
  // A selection-only file is a private export. Replacing the linked feed
  // with it could archive every ad outside the filter.
  $picked=$scope==='picked';
  $proof=$batch['proof']??null;
  $retired=$proof['retired']??[];
  $patch=$proof['patch']??'';
  $edit=avito_edit_options($patch);
  $editPrices=[];
  $liveFields=($edit || $patch==='codes') ? ($proof['live_fields']??[]) : [];
  $preservedFields=$proof['preserved']??[];
  $reconciled=[];
  if ($patch==='description_live' || $patch==='retry') {
    $patch='description';
    $liveFields=$proof['live_fields'];
  }
  $patched=$patchTags=$codeChanges=[];
  if ($proof!==null && ($scope!=='selected' || !empty($batch['refresh_others']) || !in_array($intent,['review','save'],true)))
    throw new AvitoBuildBusy('Сначала сверьте выбор с последней загрузкой.');
  if (!empty($batch['selection_only'])) throw new DomainException('Старая команда выгрузки отключена. Подготовьте товары заново.');
  $prices=$scope==='prices';
  if ($intent==='direct' && !$prices) throw new DomainException('Уточните способ передачи цен.');
  $direct=[];
  if ($picked && !$review && $intent!=='download')
    throw new DomainException('Файл выбранных товаров доступен только для скачивания. Сначала проверьте общий XML.');
  avito_require_release();
  if (!class_exists('XMLWriter') || !class_exists('XMLReader')) throw new DomainException('На хостинге нужны PHP-модули XMLWriter и XMLReader для сборки Авито.');
  $deadline=hrtime(true)+($batch?1500000000:0);
  $lock = fopen(shop_av_path('avito-feed.lock'), 'c');
  if (!$lock || !avito_snapshot_lock($lock,LOCK_EX,$deadline)) { if ($lock) fclose($lock); throw new AvitoBuildBusy('Файл Авито уже собирается. Повторите позже.'); }
  $guards=[];
  $snapshot=false;
  try {
    // A verified publication already owns avito-upload.lock through avito_upload.
    // Other manual writes must not replace its file. Reviews do not publish.
    if ($batch && !$backup && !$review && $intent!=='download') $guards[]=avito_claim_edit();
    foreach (['mp-content.lock','mp-price-refresh.lock'] as $name) {
      $handle=fopen(cfg('data_dir').'/'.$name,'c');
      if (!$handle || !avito_snapshot_lock($handle,LOCK_SH,$deadline)) {
        if ($handle) fclose($handle);
        throw new AvitoBuildBusy('Идёт импорт карточек или цен. Повторите сборку после его завершения.');
      }
      $guards[]=$handle;
    }
    // Снимок каталога берём после получения блокировки, включая изменения текущего cron.
    avito_catalog_reset();
    if ($proof!==null && (empty(setting_raw('avito_online')['hold'])
        || ($proof['account']??'')!==avito_selection_account() || ($proof['hash']??'')!==(setting_raw('avito_feed')['checksum']??null)))
      throw new AvitoBuildBusy('Файл или кабинет изменился. Проверьте выбор заново.');
    if (!$picked) avito_require_complete_import($scope==='all');
    if (!$review && $intent!=='download') {
      // Only an explicitly reviewed local save or a price-only request may
      // prepare a protected file. A GET, cron or upload never gets this flag.
      $local=$intent==='save' && !empty($batch['protected']) && !empty($batch['digest']);
      if ($proof!==null) {
        // The verified path already compared every field against the archive.
        // Re-check that exact upload instead of requiring a second, separate
        // approval of the spreadsheet (which cannot include unsent drafts).
        $latest=avito_selection_latest($api??'avito_api');
        if (!$local || $latest['status']==='processing' || avito_selection_identity($latest)!==($proof['identity']??null))
          throw new AvitoBuildBusy('Последняя загрузка изменилась или ещё не завершена. Проверьте выбор заново.');
      } elseif ($intent!=='direct' || empty($batch['chosen_prices'])) {
        avito_online_guard($api,privateWrite:$local || $intent==='direct');
      }
    }
    if (!$batch && $reuse && avito_feed_fresh()) return setting_raw('avito_feed')+['file'=>shop_av_path('avito-feed.xml')];
    // Создание ключа и постоянных Id меняет поколение каталога. Делаем это до снимка.
    avito_settings();
    $missing = array_column(q_all('SELECT p.id FROM products p LEFT JOIN avito_items a ON a.product_id=p.id WHERE a.product_id IS NULL'), 'id');
    if ($missing) avito_items($missing);
    // WAL readers can pin a consistent preview without blocking the importer.
    // Start after one-time ID initialization. Never hold a read transaction
    // during HTTP, for confirmation writes, or for the public feed.
    if ($review && !db()->inTransaction()) {
      db()->beginTransaction();
      $snapshot=true;
      avito_catalog_reset();
    }
    if ($prices && !empty($batch['chosen_prices'])) return avito_selected_prices($batch);
    $generation = q_val('SELECT token FROM catalog_generation WHERE id=1');
    $dirty = (float)setting_raw('avito_feed_dirty');
    $selection=[];
    if ($picked || $scope==='selected') {
      if (!$picked && avito_settings()['mode']==='all') throw new DomainException('Включён весь каталог. Для отправки отдельных товаров выберите «Только выбранные товары» в настройках Авито.');
      $selection=array_fill_keys(array_map('intval',$batch['ids']??[]),true);
      if (!$selection || min(array_keys($selection))<1) throw new DomainException('Выберите товары для выгрузки.');
    } elseif ($scope==='all') {
      $selection=array_fill_keys(array_column(q_all('SELECT product_id FROM avito_items WHERE excluded=0'),'product_id'),true);
    }
    $productCount=(int)q_val('SELECT COUNT(*) FROM products');
    $isolated=$picked || $proof!==null;
    $cat = avito_catalog(null, true, addToFeed:$selection, feedOnly:true, isolate:$isolated);
    if ($isolated) $cat=array_intersect_key($cat,$selection);
    $included=[]; $skipped=[]; $pickedHashes=[]; $notices=[];
    foreach ($selection as $id=>$_) {
      $row=$cat[$id]??null;
      avito_check_selection($batch,$row['p']??null,$row['item']??null);
      if (!empty($batch['only_new'])) {
        $wb=$row ? (avito_product_sources($row['p'])['wb']??null) : null;
        if (!$wb || avito_has_history($row['item']) || ($batch['only_new'][$id]??null)!==[(int)($wb['shop_id']??0),(string)$wb['external_id']])
          throw new AvitoBuildBusy('Изменилась привязка новой карточки WB.');
      }
      if ($row && $row['in_feed']) {
        $included[]=(int)$id;
        if ($isolated && !empty($row['warnings'])) $notices[$id]=[$row['p']['sku'],implode(' ',array_unique($row['warnings']))];
        if ($picked || $scope==='selected') $pickedHashes[$id]=hash('sha256',serialize($row['ad']));
      } elseif ($picked || $scope==='selected') {
        $skipped[$id]=[$row['p']['sku']??('№ '.$id),($row['reason']??'') ?: ($row['problems'][0]??'Карточка недоступна')];
      }
    }
    $historyCount=$pickedActive=0;
    foreach ($included as $id) {
      $it=$cat[$id]['item'];
      if (avito_has_history($it)) $historyCount++;
      if (($it['avito_status']??'')==='active' && !empty($it['avito_id'])) $pickedActive++;
    }
    $pickedHash=hash('sha256',serialize([shop_id('avito'),$pickedHashes,$skipped,$historyCount]));
    if (isset($batch['picked_hash']) && !hash_equals($batch['picked_hash'],$pickedHash))
      throw new AvitoSelectionChanged('Выбранные товары изменились. Проверьте новые данные перед отправкой.');
    if ($picked) {
      // Limit the actual output after duplicate detection, before reading
      // any retained versions. A non-ready selection is never substituted.
      $cat=array_intersect_key($cat,$pickedHashes);
      if (!$included && $review) return ['count'=>0,'selected'=>0,'skipped'=>count($skipped),'problems'=>$skipped,
        'picked_hash'=>$pickedHash,'digest'=>$pickedHash,'ready'=>[]];
    }
    if (!$prices && $scope!=='current' && !$included) {
      $example=$skipped?implode(' — ',reset($skipped)):'Проверьте данные и настройки категорий.';
      throw new DomainException('Нет готовых выбранных товаров. '.$example);
    }
    // Missing evidence cannot be interpreted as permission to unpublish.
    if (!$picked) foreach ($cat as $row) {
      $old=$row['item'];
      if (!empty($old['in_feed']) && empty($old['excluded']) && ($old['avito_status']??'')==='unknown')
        throw new AvitoBuildBusy('Статус «'.$row['p']['sku'].'» не подтверждён. Обновите статусы или явно исключите товар из общего XML.');
    }
    $settings=avito_settings();
    // An ad restored outside the XML participates in duplicate checks, but needs explicit selection.
    if (!$picked && $settings['mode']!=='all') foreach ($cat as $id=>$row) {
      if (!isset($selection[$id]) && empty($row['item']['in_feed']) && ($row['item']['avito_status']??'')==='active')
        unset($cat[$id]);
    }
    $plan=[];
    if ($prices) {
      $plan=avito_price_batch_plan($cat,$batch,$settings,$skipped);
      $included=array_keys($plan);
      $cat=array_filter($cat,static fn($r)=>!empty($r['item']['in_feed']));
    }
    $blocked=avito_blocked_previous($cat);
    $meta = setting_raw('avito_feed') ?: [];
    $original=$frozen=[];
    if ($proof!==null) {
      avito_selection_unique_links($included);
      $path=shop_av_path('avito-feed.xml');
      if (!hash_equals($proof['hash'],hash_file('sha256',$path)) || $skipped)
        throw new AvitoBuildBusy('Не все выбранные карточки готовы или изменился исходный файл.');
      $original=avito_selection_bytes($path,(int)$meta['count']);
      $links=q_all('SELECT product_id,ad_id,avito_id,avito_status FROM avito_items WHERE in_feed=1 ORDER BY product_id');
      $frozen=avito_frozen_ids($proof,$links,$original,$selection);
    }
    $keep=[];
    $protect=($scope==='selected' && empty($batch['refresh_others']))
      || (!$batch && $settings['existing_policy']!=='automatic');
    if ($protect) foreach ($cat as $id=>$row) {
      if (!$row['in_feed'] || isset($selection[$id]) || empty($row['item']['in_feed'])) continue;
      if ($proof!==null || $row['item']['feed_hash']!==avito_ad_hash($row['ad'])) $keep[$id]=$row['item']['ad_id'];
    }
    if ($prices) {
      foreach ($cat as $id=>$row) if ($row['in_feed']) $keep[$id]=$row['item']['ad_id'];
      if (count($keep)+count($blocked)!==count($cat) || count($cat)!==(int)($meta['count']??0))
        throw new AvitoBuildBusy('Изменился состав файла. Проверьте снятия через «Обновить общий XML» перед изменением цен.');
    }
    $unavailable=[];
    $preserve=$blocked+$keep;
    if ($patch) foreach ($included as $id) {
      $it=$cat[$id]['item'];
      if (isset($edit['price'])) {
        try { $price=avito_selection_price((int)$id,$cat[$id],$edit['source']); }
        catch (DomainException $e) {
          if (!$review) throw $e;
          $unavailable[$id]=[$cat[$id]['p']['sku'],$e->getMessage()];
          continue;
        }
        $cat[$id]['ad']['Price']=(string)$price;
        $cat[$id]['price']['price']=$price;
        $editPrices[$id]=[$cat[$id]['p']['sku'],null,$price];
      }
      if ($edit && (!$it['in_feed'] || in_array($it['ad_id'],$proof['pending']??[],true))) {
        if (!empty($it['avito_id']) || !empty($it['avito_status']))
          throw new AvitoBuildBusy('Для повторного размещения выберите «Карточка целиком».');
        continue;
      }
      if (!$it['in_feed'] || $it['avito_status']!=='active' || !$it['avito_id'] || !isset($original[$it['ad_id']]))
        throw new AvitoBuildBusy('Выберите только активные объявления из последней загрузки.');
      $preserve[$id]=$it['ad_id'];
    }
    if ($preserve) {
      $priorFile=shop_av_path('avito-feed.xml');
      if (!is_file($priorFile) || empty($meta['checksum']) || hash_file('sha256',$priorFile)!==$meta['checksum'])
        throw new AvitoOemGuard('Не удалось подтвердить предыдущий XML. Проверьте общий файл перед обновлением.');
    }
    if (!$cat && (!empty($meta['count']) || q_val('SELECT 1 FROM avito_items WHERE in_feed=1 LIMIT 1'))) {
      throw new AvitoOemGuard('Каталог пуст. Автоматическое снятие всех объявлений приостановлено, прежний XML сохранён.');
    }
    $oldConfirmations = $meta['document_confirmations'] ?? [];
    $tableFields=$proof['table_fields']??[];
    $chosenTable=$proof['chosen_table']??[];
    $tableBasis=[];
    if ($tableFields && (($proof['identity'][1]??'')!=='OnlineTables' || ($proof['patch']??'')==='retry'))
      throw new AvitoBuildBusy('Проверьте источник таблицы Авито.');

    $manualCodes=[];
    foreach ((array)setting_raw('avito_product_codes') as $id=>$decision) {
      if (isset($cat[$id]) && ($cat[$id]['in_feed'] || isset($blocked[$id]))) {
        $manualCodes[$cat[$id]['item']['ad_id']]=hash('sha256',serialize($decision));
      }
    }
    // Older code-only exports accidentally wrote classification keys into
    // this list. They must never be treated as a document exemption.
    $tags = ['NoDocuments'=>true];
    foreach ($meta['document_tags']??[] as $tag)
      if (!avito_edit_code_tag($tag,'OKPD2') && !avito_edit_code_tag($tag,'TNVED')) $tags[$tag]=true;
    foreach ($cat as $row) foreach ($row['document_tags'] as $tag) $tags[$tag] = true;
    $documentTags = array_fill_keys(['Certificate','Declaration','MarkingCode','SquareSymbol','CodeGTIN', ...($meta['evidence_tags'] ?? [])], true);
    foreach ((array)setting_raw('avito_field_schemas') as $schema) {
      foreach (avito_schema_document_tags($schema['fields'] ?? []) as $tag=>$kind) {
        if ($kind !== 'NoDocuments') $documentTags[$tag] = true;
      }
    }
    $overlay=$preservedFields+$tableFields;
    if (array_diff_key($overlay,array_flip($frozen))) throw new AvitoBuildBusy('Изменилась выборка Авито.');
    $previous = avito_previous_ads(shop_av_path('avito-feed.xml'), array_merge(array_values($preserve),array_keys($overlay)), $tags, $documentTags);
    foreach ($overlay as $key=>$_) {
      if (!isset($previous[$key])) throw new AvitoBuildBusy('Не удалось прочитать предыдущую загрузку.');
      $reconciled[$key]=avito_snapshot_fields($previous[$key]['ad'],$tableFields[$key]??[],$preservedFields[$key]??[]);
      unset($previous[$key]);
    }
    foreach ($preserve as $id => $adId) {
      $row = $cat[$id];
      $partial=$proof && $patch && isset($selection[$id]);
      try {
        $copy=$partial && !isset($edit['codes']) && $patch!=='codes';
        if ($partial && isset($chosenTable[$adId],$previous[$adId])) {
          $previous[$adId]['ad']=avito_snapshot_fields($previous[$adId]['ad'],$chosenTable[$adId],[]);
        }
        if (!$copy) foreach ($previous[$adId]['documents'] ?? [] as $tag=>$number) {
          if (($row['ad'][$tag] ?? null) !== $number) {
            throw new AvitoDocumentGuard('У товара «'.$row['p']['sku'].'» изменились сведения о документах или маркировке. Проверьте карточку перед повторной отправкой.');
          }
        }
        $current = array_intersect_key($row['ad'], array_fill_keys($row['document_tags'], true));
        $prior = $oldConfirmations[$adId] ?? null;
        $fresh=[];$certified=false;
        if ($partial && isset($previous[$adId])) {
          $base=$previous[$adId]['ad'];
          if (($base['Id']??'')!==avito_item_id((int)$id) || ($base['Category']??'')!==($row['ad']['Category']??'') ||
              (($base['OEM']??null)!==($row['ad']['OEM']??null) && !isset($edit['numbers'])))
            throw new AvitoBuildBusy('У выбранного товара «'.$row['p']['sku'].'» изменился номер или категория. Проверьте карточку целиком.');
        }
        if (!$copy && $proof && isset($previous[$adId])) {
          $certified=avito_existing_certificate($row,$previous[$adId]['ad']);
          if ($partial && ($proof['patch']??'')!=='retry') {
            $rule=avito_cat_rules()[(int)$row['p']['category_id']]??[];
            $slug=avito_leaves()[$rule['leaf']??'']['slug']??'';
            $fresh=avito_refresh_classification($row,$previous[$adId]['ad'],$slug!==''?avito_schema_classification_tags(avito_schema_fields($slug)):[]);
          }
        }
        $removedExemption=$fresh && !$current && in_array(null,$fresh,true);
        if (!$copy && !$removedExemption && ($prior || !empty($previous[$adId]['confirmed'])) &&
            (!$current || $prior !== [$row['document_context'], $current])) {
          throw new AvitoDocumentGuard('Для товара «' . $row['p']['sku'] . '» изменилось подтверждение о документах. Исправьте данные в предпросмотре, чтобы обновить XML.');
        }
        if (isset($previous[$adId])) {
          $old=$previous[$adId]['ad'];
          if ($patch && isset($selection[$id])) {
            if ((int)$old['Price']!==(int)$row['item']['feed_price']) throw new AvitoBuildBusy('Не совпадает прежняя цена XML.');
            if (isset($liveFields[$adId])) {
              $values=$liveFields[$adId];
              if (array_diff_key($values,['Title'=>1,'Price'=>1])) throw new AvitoBuildBusy('Недопустимые поля из Авито.');
              $old=array_replace($old,$values);
            }
            if (isset($editPrices[$id])) $editPrices[$id][1]=(int)$old['Price'];
            if ($fresh) {
              foreach ($fresh as $field=>$value) {
                $codeChanges[$adId][$field]=[$row['p']['sku'],$old[$field]??null,$value];
                if ($value===null) unset($old[$field]); else $old[$field]=$value;
              }
            }
            $patched[$adId]=$old;
            $rule=avito_cat_rules()[(int)$row['p']['category_id']]??[];
            $slug=avito_leaves()[$rule['leaf']??'']['slug']??'';
            $classTags=($patch==='codes' || isset($edit['codes'])) && $slug!=='' ? avito_schema_classification_tags(avito_schema_fields($slug)) : [];
            $patchTags[$adId]=$classTags;
            $old=avito_selection_patch($patch,$old,$row['ad'],$classTags);
            $cat[$id]['ad']=$old;
            $cat[$id]['price']['price']=(int)$old['Price'];
          }
          // Current ready fields have passed all checks, including current documents.
          // Old binding metadata is needed only if reusing different historical fields.
          // Normalize XML scalar types, but never compare numeric-looking strings loosely.
          $sameFields=$row['in_feed'] && avito_same_except_price($old,$row['ad']);
          $copyOnly=$proof!==null && isset($keep[$id]) && $row['in_feed'] && !$sameFields &&
            !isset($selection[$id]) && avito_same_except_copy($old,$row['ad']);
          if (($edit || $patch==='codes') && isset($selection[$id]) && avito_same_except_copy($old,$row['ad'])) $copyOnly=true;
          if (!$copy && !$sameFields) {
            $changedCode=(bool)array_filter($fresh,static fn($value)=>$value!==null);
            avito_check_retained($row,$old,$meta,$manualCodes[$adId]??null,$copyOnly,$changedCode,$certified);
          }
          if (isset($plan[$id])) {
            if ((int)($old['Price']??0)!==$plan[$id]['before'][0]) throw new AvitoBuildBusy('Цена в XML изменилась. Повторите проверку.');
            if ($sameFields) $old=$row['ad'];
            $old['Price']=$plan[$id]['after'][0];
            $cat[$id]['ad']=$old;
            $cat[$id]['price']['price']=$old['Price'];
            $plan[$id]['hash']=$plan[$id]['before'][0]===$old['Price'] ? $row['item']['feed_hash']
              : avito_ad_hash($old);
            unset($keep[$id]);
          }
          unset($previous[$adId]['ad']);
        }
      } catch (DomainException $e) {
        if (!$partial || !$review || $backup || !empty($batch['consent'])) throw $e;
        $unavailable[$id]=[$row['p']['sku'],$e->getMessage()];
      }
    }
    if ($unavailable) {
      // No temporary XML or writes yet. The controller must re-prove the
      // smaller selection, including the newly unselected active ads.
      $remaining=array_values(array_diff($included,array_keys($unavailable)));
      $hashes=array_diff_key($pickedHashes,$unavailable);
      $prior=0;
      foreach ($remaining as $pid) if (avito_has_history($cat[$pid]['item'])) $prior++;
      throw new AvitoPartialSelection($unavailable,$remaining,hash('sha256',serialize([shop_id('avito'),$hashes,[],$prior])));
    }
    if(count($previous)!==count($preserve)) {
      $examples=[]; foreach($preserve as $id=>$adId) if(!isset($previous[$adId])) { $examples[]=$cat[$id]['p']['sku'].': '.implode('; ',$cat[$id]['problems']); if(count($examples)>=3)break; }
      throw new AvitoOemGuard('Не удалось безопасно сохранить прежние объявления в XML. '.implode(' · ',$examples).'. Старый файл сохранён.');
    }
    $tmp = shop_av_path('avito-feed.xml.tmp');
    $w = new XMLWriter();
    if (!$w->openUri($tmp)) throw new DomainException('Не удалось создать временный XML.');
    $w->setIndent(true);
    $w->startDocument('1.0', 'UTF-8');
    $w->startElement('Ads');
    $w->writeAttribute('formatVersion', '3');
    $w->writeAttribute('target', 'Avito.ru');
    $n = 0; $eligibleUpdates = 0; $at = now(); $confirmations = [];
    $newIds=[]; $changedIds=[]; $activeCount=0; $outside=[]; $otherChanges=[];
    $updates = []; $bindings = [];
    $removed = $isolated ? [] : array_map('intval',array_column(q_all('SELECT product_id FROM avito_items WHERE in_feed=1 AND product_id NOT IN (SELECT id FROM products) ORDER BY product_id'), 'product_id')); $documentsUntil = null;
    $progress=$GLOBALS['avito_progress'] ?? null;
    $processed=0;
    // Keep original order and bytes for untouched records. Never sign a prior
    // document decision with data from the currently edited product.
    if ($frozen) {
      $priorIds=array_flip($frozen);
      $order=[];
      foreach ($original as $key=>$_) {
        if (isset($priorIds[$key])) $order[$priorIds[$key]]=null;
        else {
          $pid=(int)substr($key,6);
          if (isset($cat[$pid])) $order[$pid]=$cat[$pid];
        }
      }
      $cat=$order+$cat;
      if (($meta['documents_until']??0)>time()) $documentsUntil=$meta['documents_until'];
    }
    foreach ($cat as $id => $row) {
      if (isset($frozen[$id])) {
        if ($progress && $processed%64===0) $progress('Сохраняем опубликованные объявления', $processed, count($cat));
        $processed++;
        $adId=$frozen[$id];
        $outside[]=(int)$id;$activeCount++;$n++;
        if (isset($meta['bindings'][$adId])) $bindings[$adId]=$meta['bindings'][$adId];
        $regulatory=array_intersect_key($tableFields[$adId]??[],array_flip(['NoDocuments','TNVED','OKPD2']));
        if (!$regulatory) {
          if (isset($oldConfirmations[$adId])) $confirmations[$adId]=$oldConfirmations[$adId];
          if (isset($meta['manual_codes'][$adId])) $manualCodes[$adId]=$meta['manual_codes'][$adId];
          if (isset($meta['table_basis'][$adId])) $tableBasis[$adId]=$meta['table_basis'][$adId];
        }
        if (isset($reconciled[$adId])) {
          $synced=$reconciled[$adId];
          avito_xml_ad($w,$synced);
          $hash=avito_ad_hash($synced);
          $updates[]=[$hash,(int)$synced['Price'],$hash,$at,$id];
        } elseif (!$w->writeRaw($original[$adId])) throw new DomainException('Не удалось скопировать объявление из файла Авито.');
        if ($n%32===0 && isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
        continue;
      }
      if ($processed%16===0 && isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
      if ($progress && $processed%16===0) $progress($picked ? 'Готовим выбранные товары' : 'Формируем XML', $processed, count($cat));
      $processed++;
      if ($row['in_feed'] || isset($blocked[$id])) {
        $bindings[$row['item']['ad_id']] = avito_binding_signature($row['p']);
        if (isset($row['documents_until'])) $documentsUntil = min($documentsUntil ?? PHP_INT_MAX, $row['documents_until']);
      }
      if ($row['in_feed'] && !isset($keep[$id])) {
        avito_xml_ad($w, $row['ad']);
        $confirmation = array_intersect_key($row['ad'], array_fill_keys($row['document_tags'], true));
        $key=$row['ad']['Id'];
        if (isset($patched[$key]) && $patch!=='codes' && !isset($edit['codes'])) {
          // A copy-only edit cannot grant or renew an exemption.
          if (isset($oldConfirmations[$key]) && !array_intersect_key($chosenTable[$key]??[],array_flip(['TNVED','OKPD2','NoDocuments'])))
            $confirmations[$key]=$oldConfirmations[$key];
        } elseif ($confirmation) $confirmations[$key] = [$row['document_context'], $confirmation];
        $hash = $plan[$id]['hash'] ?? avito_ad_hash($row['ad']);
        $it=$row['item'];
        $active=($it['avito_status']??'')==='active';
        if ($active) $activeCount++;
        if (empty($it['in_feed'])) $newIds[]=(int)$id;
        elseif ($it['feed_hash']!==$hash) $changedIds[]=(int)$id;
        if ($scope==='selected' && !isset($selection[$id])) {
          $outside[]=(int)$id;
          if (empty($it['in_feed']) || $it['feed_hash']!==$hash) $otherChanges[]=(int)$id;
        }
        if ((empty($it['feed_at']) && empty($it['avito_id'])) ||
            ($it['feed_hash'] !== $hash && in_array(avito_status($row)['k'], ['active','rejected','hidden'], true))) $eligibleUpdates++;
        if (empty($row['item']['in_feed']) || $row['item']['feed_hash'] !== $hash ||
            (int)$row['item']['feed_price'] !== (int)$row['price']['price'] || !empty($row['item']['removed_at']))
          $updates[] = [$hash, $row['price']['price'], $hash, $at, $id];
        $n++;
      } elseif(isset($preserve[$id])) {
        // Standard site-wide (unverified) build may retain prior validated rows.
        $adId = $preserve[$id];
        if (($row['item']['avito_status']??'')==='active') $activeCount++;
        if ($scope==='selected' && !isset($selection[$id])) $outside[]=(int)$id;
        if (isset($oldConfirmations[$adId])) $confirmations[$adId]=$oldConfirmations[$adId];
        if (!$w->writeRaw($original[$adId]??$previous[$adId]['xml'])) throw new DomainException('Не удалось сохранить прежнюю запись XML.');
        $n++;
      } elseif (!empty($row['item']['in_feed'])) $removed[] = $id;
    }
    $w->endElement();
    $w->endDocument();
    clearstatcache(true, $tmp);
    if ($w->flush() === false || !is_file($tmp) || filesize($tmp)===0) throw new DomainException('Не удалось записать XML. Обратитесь к техническому специалисту.');
    unset($w);
    avito_validate_xml($tmp, $n);
    if (!$n && !empty($meta['count'])) throw new AvitoOemGuard('В следующем XML нет объявлений. Пустой файл не выдаётся. Выберите товары и нажмите «Выгрузить на Авито».');
    if ($prices && ($removed || $newIds)) throw new AvitoBuildBusy('Изменился состав XML. Снова проверьте список объявлений.');
    $changes=['added'=>count($newIds),'changed'=>count($changedIds),'removed'=>count($removed),
      'selected'=>count($included),'skipped'=>count($skipped),'active'=>$activeCount,'outside'=>count($outside),
      'other_changes'=>count($otherChanges),'unchanged'=>$n-count($newIds)-count($changedIds),'preserved'=>$prices?0:count($keep)+count($frozen)];
    // A later cron or HTTP refresh has no batch and also reads test=1.
    // Retire obsolete pending flags only after confirming the combined XML.
    // Bind that list to the review so concurrent changes require a new review.
    $resetPending=[];
    // With verified publication the permanent hold excludes background
    // rebuilds. A manager's unrelated draft is not an edit to this file.
    if ($scope==='selected' && $proof===null) {
      $pending=q_all("SELECT product_id FROM avito_items WHERE test=1 AND in_feed=0
        AND COALESCE(avito_status,'')<>'active' ORDER BY product_id");
      $resetPending=array_values(array_diff(array_map('intval',array_column($pending,'product_id')),$included));
    }
    $verifiedDelta=[];
    if ($proof!==null) {
      if (isset($batch['consent']) && ($batch['consent']!==setting_raw('avito_new_verified') || !avito_new_consent($batch['consent'])))
        throw new AvitoBuildBusy('Изменились условия автопубликации новых товаров.');
      if ($resetPending || $removed || $otherChanges || count($included)!==count($selection))
        throw new AvitoBuildBusy('Вне выбора есть изменения или снятия. Отправка отменена.');
      $pickedAdIds=array_fill_keys(array_map('avito_item_id',$included),true);
      foreach ($proof['pending']??[] as $draftId) {
        if (!isset($original[$draftId]) || !isset($pickedAdIds[$draftId]))
          throw new AvitoBuildBusy('Не все сохранённые позиции выбраны заново.');
        unset($original[$draftId]);
      }
      $candidate=avito_selection_bytes($tmp,$n);
      // Reconcile only the IDs already stopped on Avito. The strict byte
      // comparison below still protects every other unselected record.
      foreach ($retired as $pid=>$retiredRow) {
        $key=$retiredRow[0];
        if (!isset($original[$key]) || isset($candidate[$key]) || isset($pickedAdIds[$key])
            || $key!==avito_item_id((int)$pid)) throw new AvitoStatusConflict();
        unset($original[$key]);
      }
      if (array_diff_key($preservedFields+$tableFields,$reconciled)) throw new AvitoBuildBusy('Не подтверждены цены и названия Авито.');
      if ($reconciled) {
        // Compare every field against the archive plus verified corrections.
        $written=avito_previous_ads($tmp,array_keys($reconciled),[]);
        foreach ($reconciled as $key=>$expectedRecord) {
          if (!isset($original[$key],$candidate[$key],$reconciled[$key]) || isset($pickedAdIds[$key])
              || ($written[$key]['ad']??null)!==$reconciled[$key])
            throw new AvitoBuildBusy('Не подтверждено сохранение полей Авито для '.$key.'. Проверьте выбор заново.');
          $original[$key]=$candidate[$key];
        }
      }
      $verifiedDelta=avito_selection_diff($original,$candidate,$included);
      unset($candidate);
      if ($patch) {
        if ((!$edit && $verifiedDelta['added']) || count($patched)+$verifiedDelta['added']!==count($included)) throw new AvitoBuildBusy('Не подтверждены все прежние объявления.');
        $output=avito_previous_ads($tmp,array_keys($pickedAdIds),[]);
        foreach ($editPrices as $pid=>[$sku,,$price]) {
          if ((string)$price!==($output[avito_item_id($pid)]['ad']['Price']??null))
            throw new AvitoBuildBusy('Не удалось проверить цену «'.$sku.'».');
        }
        foreach (array_intersect_key($codeChanges,$pickedAdIds) as $key=>$fields) foreach ($fields as $field=>[,,$expected]) {
          if (($output[$key]['ad'][$field]??null)!==$expected)
            throw new AvitoBuildBusy('Не удалось проверить актуальные коды в XML.');
        }
        foreach ($patched as $key=>$before) avito_verify_patch($before,$output[$key]['ad']??[],$patch,$patchTags[$key]);
      }
      if (($proof['patch']??'')==='retry') {
        $ids=array_keys($proof['limits']??[]);
        if (!$ids || array_diff($ids,$included) || array_diff($included,$ids)
            || $verifiedDelta['same']!==count($ids) || $proof['hash']!==hash_file('sha256',$tmp))
          throw new AvitoBuildBusy('Файл изменился. Повтор остановлен, проверьте отличия перед обычной отправкой.');
        $verifiedDelta['retry']=count($ids);
      }
      unset($original);
    }
    if ($batch) {
      if (!$n) throw new DomainException('Отметьте товары и нажмите «Выгрузить на Авито».');
      $digest=hash('sha256',serialize([shop_id('avito'),$proof,!empty(setting_raw('avito_online')['hold']),$scope,$changes,$included,$skipped,$removed,
        $newIds,$changedIds,$outside,$blocked,$keep,$plan,$resetPending,hash_file('sha256',$tmp)]));
      if ($documentsUntil!==null && $documentsUntil<=time())
        throw new AvitoSnapshotChanged('Во время проверки изменился срок действия документа. Проверьте документы выбранных товаров.');
      if ($generation !== q_val('SELECT token FROM catalog_generation WHERE id=1'))
        throw new AvitoSnapshotChanged('Каталог продолжает обновляться. Выбор сохранён. Дождитесь окончания импорта. Ничего не отправлено.');
      if ($snapshot) {
        db()->rollBack();
        $snapshot=false;
        // Refresh once on contention. On the second preview a later unrelated
        // write cannot invalidate the coherent snapshot just read. Save and
        // download ALWAYS rebuild and compare the digest on current data.
        if (!$second && $generation!==q_val('SELECT token FROM catalog_generation WHERE id=1'))
          throw new AvitoSnapshotChanged('Каталог обновился во время проверки.');
      }
      if ($intent==='download') {
        if (isset($batch['digest']) && !hash_equals($digest,$batch['digest'])) throw new AvitoBuildBusy('Состав XML изменился. Проверьте его снова.');
        // Opening the validated draft here lets finally unlink the private temporary file.
        $stream=fopen($tmp,'rb');
        if (!$stream) throw new AvitoBuildBusy('Не удалось прочитать XML. Обратитесь к техническому специалисту.');
        return ['stream'=>$stream,'count'=>$n];
      }
      if ($review) {
        // Historical XML membership is not the same as an active placement.
        // Count statuses from the exact rows that this review would remove.
        $inactive=['archived'=>0,'removed'=>0];
        foreach ($removed as $id) {
          $status=$cat[$id]['item']['avito_status']??'';
          if (isset($inactive[$status])) $inactive[$status]++;
        }
        $examples=static function(array $ids) use (&$cat): array {
          $list=[];
          foreach (array_slice($ids,0,10) as $id) $list[$id]=$cat[$id]['p']['sku']??null;
          return $list;
        };
        $cards=[];
        if ($picked) {
          $page=max(1,min((int)($batch['page']??1),(int)ceil($n/10)));
          foreach (array_slice($cat,($page-1)*10,10,true) as $pid=>$r) {
            $cards[$pid]=['ad'=>$r['ad'],'item'=>$r['item'],'category_id'=>$r['p']['category_id']];
          }
        }
        // Show only texts read back from the verified XML. Its digest is checked again on save.
        $descriptions=[]; $descriptionCount=0;
        if (isset($edit['description']) || in_array($proof['patch']??'', ['description_live','description'],true)) {
          foreach ($included as $pid) {
            $key=$cat[$pid]['item']['ad_id'];
            $ad=$output[$key]['ad'];
            if (($patched[$key]['Description']??'')===$ad['Description']) continue;
            $descriptionCount++;
            if (count($descriptions)<5)
              $descriptions[]=[$cat[$pid]['p']['sku'],$ad['Title'],$ad['Description']];
          }
        }
        return $changes+['outside_codes'=>count(array_intersect_key($codeChanges,$reconciled)),'code_changes'=>$codeChanges,'edit_prices'=>$editPrices,'description_samples'=>$descriptions,'description_count'=>$descriptionCount,
          'verified_delta'=>$verifiedDelta,'cards'=>$cards,'page'=>$page??1,'prior'=>$historyCount,'active_count'=>$pickedActive,'digest'=>$digest,'count'=>$n,'retained'=>count($blocked),'inactive'=>$inactive,
          'samples'=>['added'=>$examples($newIds),'changed'=>$examples($changedIds),'removed'=>$examples($removed),
            'retained'=>$examples(array_keys($blocked)),'outside'=>$examples($outside)],
          'ready_ids'=>$included,'ready_hash'=>hash('sha256',serialize([shop_id('avito'),$pickedHashes,[],$historyCount])),
          'picked_hash'=>$pickedHash,'ready'=>$picked ? array_map(static fn($r)=>[$r['p']['sku'],$r['ad']['Title']],$cat) : [],
          'problems'=>$skipped,'notices'=>$notices,'price_plan'=>$plan];
      }
      if (!hash_equals($digest,(string)($batch['digest']??''))) {
        throw new AvitoSelectionChanged('После проверки изменились карточки или состав XML. Файл не заменён. Проверьте список заново.');
      }
    }
    // Проверка файла не удерживает SQLite. Изменившийся при сборке каталог нельзя
    // выдавать за одну загрузку, особенно если в этот момент шёл импорт остатков.
    db()->beginTransaction();
    if ($generation !== q_val('SELECT token FROM catalog_generation WHERE id=1') || $productCount !== (int)q_val('SELECT COUNT(*) FROM products')) {
      throw new AvitoSnapshotChanged('Каталог изменился перед сохранением. Предыдущий файл сохранён. Дождитесь окончания импорта.');
    }
    avito_require_release();
    if ($backup) {
      if (!$proof || $prices || $removed || $resetPending) throw new AvitoBuildBusy('Состав выбранных товаров изменился.');
      $backup->capture(array_merge($included,array_column($updates,4),array_keys($retired)));
    }
    if ($retired) {
      if (!$backup || $intent!=='save') throw new AvitoStatusConflict();
      // Keep public IDs, history and any explicit future return request.
      $resubmit=setting_raw('avito_resubmit')?:[];
      $retire=db()->prepare(shop_sql('UPDATE avito_items SET in_feed=0,test=?,removed_at=? WHERE product_id=? AND ad_id=? AND avito_id=? AND avito_status=? AND in_feed=1'));
      foreach ($retired as $pid=>[$key,$public,$status]) {
        $return=(int)(($resubmit[$key]??null)===[$status,$public]);
        $retire->execute([$return,$at,$pid,$key,$public,$status]);
        if ($retire->rowCount()!==1) throw new AvitoStatusConflict();
      }
    }
    foreach (array_chunk($resetPending,500) as $ids) {
      q('UPDATE avito_items SET test=0 WHERE product_id IN ('.implode(',', $ids).')');
    }
    if ($prices) {
      if ($intent==='direct') $direct=['token'=>bin2hex(random_bytes(24)),'remaining'=>avito_price_direct_targets($plan)];
      setting_save('avito_price_operation',$direct['token']??null);
      avito_price_batch_commit($plan,!empty($batch['undo']),$at);
    }
    foreach (array_chunk($prices?[]:$included,500) as $ids) {
      q('UPDATE avito_items SET test=1 WHERE test=0 AND excluded=0 AND product_id IN ('.implode(',', $ids).')');
    }
    if ($included) {
      $dirty=microtime(true);
      setting_save('avito_feed_dirty',$dirty);
    }
    $upd = db()->prepare(shop_sql('UPDATE avito_items SET in_feed=1, feed_hash=?, feed_price=?, feed_at=CASE WHEN feed_hash IS ? THEN feed_at ELSE ? END, removed_at=NULL WHERE product_id=?'));
    foreach ($updates as $update) $upd->execute($update);
    foreach (array_chunk($removed,500) as $ids) q('UPDATE avito_items SET in_feed=0, removed_at=? WHERE product_id IN ('.implode(',', $ids).')', [$at]);
    $file = shop_av_path('avito-feed.xml');
    $settings = avito_settings();
    if ($eligibleUpdates && !empty($settings['enabled']) && !empty($settings['auto_trigger']) && $settings['mode'] === 'all') {
      setting_save('avito_auto_pending', ['dirty' => $dirty, 'at' => $at]);
    }
    if ($documentsUntil!==null && $documentsUntil<=time()) throw new AvitoDocumentGuard('Срок действия документа изменился при сборке XML. Повторите проверку.');
    setting_save('avito_feed', ['at'=>$at, 'count'=>$n, 'size'=>filesize($tmp), 'generator'=>APP_VERSION,
      'changes'=>$changes,'checksum'=>$checksum=hash_file('sha256',$tmp),
      'built_dirty'=>$dirty, 'retained'=>count($blocked), 'document_confirmations'=>$confirmations,
      'table_basis'=>$tableBasis, 'manual_codes'=>$manualCodes, 'document_tags'=>array_keys($tags), 'evidence_tags'=>array_keys($documentTags),
      'documents_until'=>$documentsUntil, 'bindings'=>$bindings,'retired'=>$retired]);
    setting_save('avito_feed_error', null);
    setting_save('avito_selection_window',null);
    if ($proof!==null) {
      $chosen=[];
      foreach ($included as $pid) {
        $chosen[$pid]=[$pickedHashes[$pid],(string)$cat[$pid]['item']['avito_id'],avito_binding_signature($cat[$pid]['p']),$editPrices[$pid][2]??null];
      }
      setting_save('avito_selection_review',['hash'=>$checksum,'chosen'=>$chosen,'settings'=>avito_dispatch_settings(),'proof'=>$proof,'consent'=>$batch['consent']??null,'until'=>time()+900,'delta'=>$verifiedDelta]);
    } else setting_save('avito_selection_review',null);
    $backup?->seal();
    if (!rename($tmp, $file)) throw new DomainException('Не удалось заменить XML. Обратитесь к техническому специалисту.');
    try { db()->commit(); }
    catch (Throwable $e) { $backup?->rollbackFile(); throw $e; }
    if($blocked) avito_log('Обновлены готовые объявления. У '.count($blocked).' ранее отправленных товаров оставлена прежняя запись XML: не хватает обязательных данных. Проверьте каталог.','warning');
    return ['file' => $file, 'count' => $n, 'at' => $at, 'retained'=>count($blocked), 'built_dirty' => $dirty, 'changes'=>$changes,'checksum'=>$checksum,'direct'=>$direct];
  } catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    if (!$batch && !($e instanceof AvitoBuildBusy)) setting_save('avito_feed_error', ['at'=>now(),'message'=>avito_human_error($e)]);
    throw $e;
  } finally {
    if ($snapshot && db()->inTransaction()) db()->rollBack();
    if (isset($tmp) && is_file($tmp)) @unlink($tmp);
    foreach ($guards as $guard) fclose($guard);
    if ($lock) fclose($lock);
  }
}
/** Файл для Авито: свежий (не старше 15 минут и без правок настроек после сборки) или пересобранный */
function avito_feed_file(): string {
  avito_require_release();
  if (!empty(setting_raw('avito_online')['hold'])) {
    if (avito_selection_window() && avito_verified_file(setting_raw('avito_selection_window')['hash'])) return shop_av_path('avito-feed.xml');
    throw new AvitoBuildBusy('Общий файл защищён.');
  }
  avito_require_complete_import();
  $file = shop_av_path('avito-feed.xml');
  // A failed build may follow a source change or revoked permission. Returning
  // the old file wholesale would bypass the per-ad checks and the current scope.
  if (!avito_feed_fresh()) avito_feed_build(true);
  else avito_online_guard();
  return $file;
}

/* ================= API Авито ================= */

function avito_http(string $method, string $path, array $opt = []): array {
  if ($method!=='GET' && $path!=='/token') {
    avito_require_release();
    if (str_starts_with($path,'/autoload/') && !empty(setting_raw('avito_online')['hold'])
        && !($method==='POST' && $path==='/autoload/v1/upload' && !empty($opt['verified_selection']) && avito_selection_window()))
      throw new AvitoBuildBusy('Общий файл защищён. Запуск автозагрузки недоступен.');
  }
  // The v4 upload history, header and item endpoints share one account quota.
  // Pace reads when the bucket is nearly empty. Never retry a publication.
  static $nextRead=[], $window=[];
  $metered=$method==='GET' && str_starts_with($path,'/autoload/v4/uploads');
  $account=shop_id('avito');
  if ($metered && ($delay=($nextRead[$account]??0)-microtime(true))>0) usleep((int)ceil($delay*1000000));
  if ($metered && ($window[$account]??0)<microtime(true)-60) $window[$account]=microtime(true);
  $url = AVITO_API . $path;
  $hdr = ['Accept: application/json'];
  if (!empty($opt['token'])) $hdr[] = 'Authorization: Bearer ' . $opt['token'];
  $body = null;
  if (isset($opt['form'])) { $body = http_build_query($opt['form']); $hdr[] = 'Content-Type: application/x-www-form-urlencoded'; }
  elseif (isset($opt['json'])) { $body = json_encode($opt['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $hdr[] = 'Content-Type: application/json'; }
  if (!function_exists('curl_init')) throw new RuntimeException('на хостинге нет cURL');
  $ch = curl_init($url);
  $requestId = '';
  $retryAfter=0;
  $limit=$remaining=null;
  curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$requestId,&$limit,&$remaining,&$retryAfter): int {
    if (stripos($line,'Retry-After:')===0) $retryAfter=avito_retry_after($line);
    if (preg_match('~^x-ratelimit-limit:\s*(\d+)$~i',trim($line),$m)) $limit=(int)$m[1];
    if (preg_match('~^x-ratelimit-remaining:\s*(\d+)$~i',trim($line),$m)) $remaining=(int)$m[1];
    if (preg_match('~^(?:x-request-id|x-trace-id|request-id|x-correlation-id):\s*([A-Za-z0-9_.:/-]{1,160})\s*$~i', trim($line), $m)) $requestId = $m[1];
    return strlen($line);
  });
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => $opt['timeout'] ?? 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'AVTO-M/' . APP_VERSION]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  elseif ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, '');
  $raw = curl_exec($ch);
  if ($metered && $limit>0 && $remaining!==null) {
    // Avito reports the balance BEFORE the current read. Leave the last
    // request available to the public XML guard until the next minute.
    $nextRead[$account]=$remaining<=2 ? max(microtime(true)+1,$window[$account]+61)
      : microtime(true)+($remaining<=3 ? 60/$limit+0.15 : 0);
  }
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  if ($raw === false) {
    api_record_connection($ch,$url,$code,false);
    $error=in_array(curl_errno($ch),[6,7,18,28,52,55,56],true)?AvitoConnectionError::class:AvitoError::class;
    throw new $error('нет связи с Авито (cURL '.curl_errno($ch).')',0);
  }
  $j = json_decode((string)$raw, true);
  $denied=api_explicit_ip_denial($code,$j);
  api_record_connection($ch,$url,$code,$denied);
  if ($code < 200 || $code >= 300) {
    // OAuth failures, HTML pages and echoed request bodies must not enter admin logs.
    $msg=match(true) {
      $denied=>'Авито сообщил об ограничении IP',
      $code===429=>'Авито просит подождать из-за частых запросов',
      $code===401=>'Авито не подтвердил авторизацию',
      $code===403=>'Авито запретил доступ к методу',
      $path==='/token'=>'Авито не выдал токен',
      $code===404=>'Авито не нашёл запрошенный ресурс',
      in_array($code,[400,422],true)=>'Авито отклонил параметры запроса',
      default=>'Ошибка обращения к Авито',
    };
    $failure=$denied?AvitoIpDenied::class:AvitoError::class;
    $error=new $failure($msg.' (HTTP '.$code.')'.($requestId!==''?' (ID запроса: '.$requestId.')':''),$code);
    $error->retryAfter=$retryAfter;
    throw $error;
  }
  if (trim((string)$raw) !== '' && !is_array($j)) throw new AvitoError('Авито вернул неожиданный формат ответа.', $code);
  return is_array($j) ? $j : [];
}
class AvitoError extends RuntimeException { public int $retryAfter=0; }
class AvitoConnectionError extends AvitoError {}
class AvitoPageOverlap extends AvitoError {}
class AvitoIpDenied extends AvitoError {}
class AvitoTokenError extends AvitoError {}

function avito_token(bool $refresh = false): string {
  [$id, $secret] = avito_credentials();
  if ($id === '' || $secret === '') throw new AvitoError('Укажите client_id и client_secret в настройках раздела «Авито».', 0);
  $cache = setting_raw('avito_token');
  if (!$refresh && is_array($cache) && ($cache['id'] ?? '') === $id && ($cache['exp'] ?? 0) > time() + 300) {
    $t = avito_secret_dec((string)$cache['t']); if ($t !== '') return $t;
  }
  try { $r = avito_http('POST', '/token', ['form' => ['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $secret]]); }
  catch (AvitoIpDenied $e) { throw $e; }
  catch (AvitoError $e) { throw new AvitoTokenError('Запрос токена. ' . $e->getMessage(), $e->getCode()); }
  $t = (string)($r['access_token'] ?? '');
  if ($t === '') throw new AvitoError('Авито не выдал ключ доступа. Проверьте client_id и client_secret.', 0);
  setting_save('avito_token', ['id' => $id, 't' => avito_secret_enc($t), 'exp' => time() + (int)($r['expires_in'] ?? 3600)]);
  return $t;
}
/** A lost response to a publication is not permission to repeat the command.
 * Share the retry budget across all pages of one request, including downloads. */
function avito_read_resilient(callable $read): mixed {
  static $remaining=3;
  try { return $read(false); }
  catch (AvitoError $e) {
    if ($remaining<1 || $e instanceof AvitoIpDenied || $e instanceof AvitoTokenError ||
        !in_array($e->getCode(),[408,429,500,502,503,504],true) && !$e instanceof AvitoConnectionError) throw $e;
    // Do not guess a quota reset time. Long limits belong to a later run.
    if ($e->retryAfter>4 || ($e->getCode()===429 && $e->retryAfter<1)) throw $e;
    --$remaining;
    $progress=$GLOBALS['avito_progress']??null;
    if ($progress) $progress('Авито временно недоступен. Повторяем проверку');
    usleep(1000000*max(0,$e->retryAfter)+random_int(300000,500000));
    return $read(true);
  }
}

function avito_retry_after(string $line): int {
  $v=trim(substr($line,strlen('Retry-After:')));
  if (ctype_digit($v)) return min(86400,(int)$v);
  $at=DateTimeImmutable::createFromFormat(DATE_RFC7231,$v,new DateTimeZone('GMT'));
  return $at ? max(0,$at->getTimestamp()-time()) : 86400;
}

/** Запрос с ключом доступа; при 401 ключ получаем заново один раз */
function avito_api(string $method, string $path, array $opt = []): array {
  $refreshed=false;
  $request=static function(bool $retry) use ($method,$path,$opt,&$refreshed) {
    if ($retry) $opt['timeout']=min(10,$opt['timeout']??30);
    try { return avito_http($method,$path,$opt+['token'=>avito_token()]); }
    catch (AvitoError $e) {
      if ($e->getCode()!==401 || $refreshed || $e instanceof AvitoIpDenied || $e instanceof AvitoTokenError) throw $e;
      $refreshed=true;
      return avito_http($method,$path,['token'=>avito_token(true)]+$opt);
    }
  };
  return $method==='GET' ? avito_read_resilient($request) : $request(false);
}
/** Не делаем вывод о наличии подписки по HTTP-коду или общей ошибке профиля. */
function avito_human_error(Throwable $e): string {
  $code=(int)$e->getCode();
  if ($e instanceof AvitoIpDenied)
    return 'Авито отклонил подключение с адреса сервера. Обратитесь к техническому специалисту для проверки IP.';
  if ($e instanceof AvitoTokenError || ($e instanceof AvitoError && $code===401))
    return 'Авито не подтвердил доступ к кабинету. Попросите владельца проверить ключи в настройках Авито.';
  if ($e instanceof AvitoError && ($code===403 || preg_match('~оплатить тариф|автозагрузка вам недоступна|получение профиля недоступно~iu',$e->getMessage())))
    return 'Авито запретил действие (403). Проверьте, включена ли автозагрузка в нужном кабинете Авито. Если включена, обратитесь к техническому специалисту.';
  if ($e instanceof AvitoError && $code===429)
    return 'Авито временно ограничил число запросов. Дождитесь окончания паузы и повторите проверку.';
  if ($e instanceof AvitoConnectionError || ($e instanceof AvitoError && in_array($code,[408,500,502,503,504],true)))
    return 'Не удалось получить ответ от Авито. Повторите проверку через минуту.';
  // Never expose arbitrary PHP, storage or transport diagnostics to the seller.
  if (!$e instanceof AvitoError && !$e instanceof DomainException) {
    log_err('avito internal: '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
    return 'Сайт не смог завершить операцию. Обратитесь к техническому специалисту и укажите время ошибки.';
  }
  return $e->getMessage();
}

/** Отдельно проверяем профиль и историю. Успешное чтение истории не даёт права менять профиль. */
function avito_probe_access(callable $api): array {
  $r = ['autoload' => false, 'profile' => null, 'profile_state' => 'unknown', 'history_state' => 'unknown', 'diagnostics' => []];
  try {
    $r['profile'] = $api('GET', '/autoload/v2/profile');
    $r['autoload'] = true; $r['profile_state'] = 'available';
    $r['diagnostics'][] = ['name' => 'Профиль автозагрузки · GET /autoload/v2/profile', 'state' => 'ok', 'message' => 'HTTP 200 — профиль доступен'];
  } catch (Throwable $e) {
    if ($e instanceof AvitoError && $e->getCode() === 404) {
      $r['profile_state'] = 'missing';
      $r['diagnostics'][] = ['name' => 'Профиль автозагрузки · GET /autoload/v2/profile', 'state' => 'warning', 'message' => 'HTTP 404 — профиль не найден. Его создание проверяется отдельно. Ответ: ' . $e->getMessage()];
    } else {
      $r['profile_state'] = $e instanceof AvitoError && in_array($e->getCode(), [401, 403], true) ? 'denied' : 'error';
      $r['diagnostics'][] = ['name' => 'Профиль автозагрузки · GET /autoload/v2/profile', 'state' => 'error', 'message' => ($e->getCode() ? 'HTTP ' . $e->getCode() . ' — ' : '') . $e->getMessage()];
    }
  }
  try {
    $api('GET', '/autoload/v4/uploads?perPage=1&page=1');
    $r['history_state'] = 'available';
    $r['diagnostics'][] = ['name' => 'История загрузок · GET /autoload/v4/uploads', 'state' => 'ok', 'message' => 'HTTP 200 — история доступна'];
  } catch (Throwable $e) {
    $r['history_state'] = $e instanceof AvitoError && $e->getCode() === 404 ? 'missing' : 'error';
    $r['diagnostics'][] = ['name' => 'История загрузок · GET /autoload/v4/uploads', 'state' => $r['history_state'] === 'missing' ? 'warning' : 'error', 'message' => ($e->getCode() ? 'HTTP ' . $e->getCode() . ' — ' : '') . $e->getMessage()];
  }
  return $r;
}

/** Старые результаты содержат недостоверное утверждение о тарифе: запрашиваем повторную проверку. */
function avito_check_snapshot(): ?array {
  $r = setting_raw('avito_check');
  if (!is_array($r)) return null;
  if (($r['check_version'] ?? 0) !== 4) {
    if (!empty($r['token']) && !empty($r['account']['id'])) { $r['error'] = ''; $r['check_version'] = 4; return $r; }
    $r['autoload'] = false;
    $r['error'] = 'Проверка подключения обновлена. Нажмите «Проверить ключи», чтобы получить актуальные ответы Авито.';
    $r['diagnostics'] = [];
    $r['profile_state'] = 'unknown'; $r['history_state'] = 'unknown';
  }
  return $r;
}

/** Проверка только чтением: не меняет профиль и не запускает платное размещение. */
function avito_check(bool $details = false): array {
  $r = ['check_version' => 4, 'token' => false, 'account' => null, 'autoload' => false, 'profile' => null, 'profile_state' => 'unknown', 'history_state' => 'unknown', 'diagnostics' => [], 'error' => '', 'checked_at' => now()];
  try {
    avito_token(true);
    $r['token'] = true;
    try {
      $acc = avito_api('GET', '/core/v1/accounts/self');
      $r['account'] = ['id' => $acc['id'] ?? null, 'name' => $acc['name'] ?? '', 'profile_url' => $acc['profile_url'] ?? ''];
    } catch (Throwable $e) {
      $r['error'] = 'Не удалось определить аккаунт: ' . avito_human_error($e);
    }
    if ($details) $r = array_replace($r, avito_probe_access('avito_api'));
  } catch (Throwable $e) { $r['error'] = avito_human_error($e); }
  setting_save('avito_check', $r);
  avito_log('Проверка подключения: ' . ($r['error'] ?: 'ключи подходят'), $r['error'] ? 'error' : 'info');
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
function avito_profile_manual(): bool { return (setting_raw('avito_profile')['method'] ?? '') === 'manual'; }
function avito_profile_confirm_manual(): array {
  $s = avito_settings();
  $profile = ['method' => 'manual', 'source_hash'=>hash('sha256', avito_feed_url()), 'at' => now(), 'enabled' => (bool)$s['enabled'], 'interval' => (int)$s['interval']];
  setting_save('avito_profile', $profile);
  avito_log('Владелец подтвердил добавление ссылки на XML в кабинете Авито. Подключение через кабинет, не проверено API.');
  return $profile;
}
function avito_profile_connect(bool $agree): array {
  $s = avito_settings();
  $meta = avito_feed_build(true);
  if (empty($meta['count']) && !empty($s['enabled'])) throw new DomainException('Нет готовых объявлений. Пустой файл не подключён.');
  $exists = true;
  try { $prof = avito_api('GET', '/autoload/v2/profile'); }
  catch (AvitoError $e) { if ($e->getCode() !== 404) throw new AvitoError('GET /autoload/v2/profile: ' . $e->getMessage() . '. Чтобы подключить XML без изменения профиля через API, добавьте ссылку в кабинете Авито и подтвердите подключение в настройках сайта.', $e->getCode()); $prof = []; $exists = false; }
  if (!$exists && !$agree) throw new DomainException('Профиль автозагрузки Авито создаётся впервые: в «Настройках» → «Профиль автозагрузки» отметьте согласие с правилами и нажмите «Подключить файл к Авито».');
  $feeds = []; $previous = (string)(setting_raw('avito_profile')['source_hash'] ?? '');
  if ($exists && !array_key_exists('feeds_data',$prof)) throw new DomainException('Авито не вернул список источников. Профиль не изменён.');
  foreach ((array)($prof['feeds_data'] ?? []) as $f) {
    if (empty($f['feed_url']) || empty($f['feed_name'])) throw new DomainException('Неполные данные источников. Профиль не изменён.');
    if ($f['feed_url'] === avito_feed_url() || hash_equals($previous,hash('sha256',$f['feed_url']))) continue;
    if ($f['feed_name'] === AVITO_FEED_NAME || avito_same_endpoint($f['feed_url'], avito_feed_url())) {
      throw new DomainException('В профиле Авито уже есть другой файл с этого сайта или с тем же именем. Сверьте источники в кабинете, чтобы избежать повторов. Профиль не изменён.');
    }
    $feeds[] = ['feed_name' => (string)$f['feed_name'], 'feed_url' => (string)$f['feed_url']];
  }
  $feeds[] = ['feed_name' => AVITO_FEED_NAME, 'feed_url' => avito_feed_url()];
  $body = ['autoload_enabled' => (bool)$s['enabled'], 'feeds_data' => $feeds, 'report_email' => $s['report_email'],
    'schedule' => avito_schedule((int)$s['interval'], (int)($meta['count'] ?? 0) + (int)q_val('SELECT COUNT(*) FROM avito_items WHERE in_feed=0 AND removed_at IS NOT NULL'))];
  if (!$exists) $body['agreement'] = true;
  try { avito_api('POST', '/autoload/v2/profile', ['json' => $body]); }
  catch (AvitoError $e) { throw new AvitoError('POST /autoload/v2/profile: ' . $e->getMessage(), $e->getCode()); }
  setting_save('avito_profile', ['method' => 'api', 'source_hash'=>hash('sha256',avito_feed_url()), 'at' => now(), 'enabled' => (bool)$s['enabled'], 'interval' => (int)$s['interval'], 'rate' => $body['schedule'][0]['rate'], 'feeds' => count($feeds)]);
  avito_log('Профиль автозагрузки обновлён: файл сайта подключён, выгрузка ' . ($s['enabled'] ? 'включена' : 'выключена') . ', каждые ' . (int)$s['interval'] . ' ч.');
  return $body;
}

/** Разные ключи или выбор магазина на том же адресе могут выгружать пересекающиеся Id. */
function avito_same_endpoint(string $left, string $right): bool {
  $a = parse_url($left); $b = parse_url($right);
  return !empty($a['host']) && isset($a['path'], $b['host'], $b['path']) &&
    strcasecmp($a['host'], $b['host']) === 0 && $a['path'] === $b['path'];
}
/** Проверка источника: только чтение, без публикации или изменения чужих файлов. */
function avito_source_state(callable $api, string $url, bool $manual): array {
  try {
    $p = $api('GET', '/autoload/v2/profile');
    $found = 0; $others = 0; $name = '';
    foreach ((array)($p['feeds_data'] ?? []) as $f) {
      $link = (string)($f['feed_url'] ?? '');
      if ($link === $url) { $found++; $name = (string)($f['feed_name'] ?? ''); }
      elseif (avito_same_endpoint($link, $url)) return ['state'=>'duplicate','message'=>'В профиле есть другая ссылка на XML этого сайта. Сверьте выбранный магазин и ключ файла в кабинете Авито.'];
      else $others++;
    }
    if ($found > 1) return ['state' => 'duplicate', 'message' => 'В профиле Авито одна и та же ссылка XML добавлена несколько раз. Оставьте один источник.'];
    if (!$found) return ['state'=>'missing','message'=>'В профиле Авито нет ссылки именно на этот сайт. Подключите её в настройках.'];
    // A manually managed link and the remote upload mode are independent.
    // Older profiles did not expose uploadMode at all.
    $autoload=($p['autoload_enabled']??false)===true;
    $modeKey=array_key_exists('uploadMode',$p)?'uploadMode':(array_key_exists('upload_mode',$p)?'upload_mode':null);
    $mode=$modeKey===null?'':(is_string($p[$modeKey])?strtolower(trim($p[$modeKey])):'unknown');
    if ($modeKey!==null && !preg_match('/^[a-z0-9_-]{1,48}$/D',$mode)) $mode='unknown';
    $scheduled=$autoload && $modeKey===null;
    $message=match (true) {
      !$autoload => 'Ссылка найдена. Автозагрузка в Авито выключена или не подтверждена.',
      $mode==='manual' => 'В Авито выбран ручной режим. Запрос с сайта может быть отклонён. Для запуска по расписанию переключите способ загрузки в профиле Авито.',
      !$scheduled => 'Ссылка найдена. Проверьте способ загрузки в профиле Авито. Работа по расписанию не подтверждена.',
      default => 'Ссылка найдена, расписание включено.',
    };
    if ($others) $message.=' В профиле есть другие источники. Сайт не запустит обработку всего профиля.';
    return ['state'=>'verified','enabled'=>$scheduled,'autoload_enabled'=>$autoload,'upload_mode'=>$mode,
      'other_feeds'=>$others,'feed_name'=>$name,'message'=>$message];
  } catch (Throwable $e) {
    return ['state'=>$manual && $e instanceof AvitoError && in_array($e->getCode(),[401,403],true)?'manual':'unknown','message'=>avito_human_error($e)];
  }
}
function avito_verify_source(?callable $api=null): array {
  $prof=setting_raw('avito_profile');
  $r = avito_source_state($api??'avito_api', avito_feed_url(), avito_profile_manual());
  if ($r['state']==='verified' && !$prof) setting_save('avito_profile',[
    'method'=>'manual','source_hash'=>hash('sha256',avito_feed_url()),'at'=>now(),
    'enabled'=>$r['enabled'],'autoload_enabled'=>$r['autoload_enabled'],'upload_mode'=>$r['upload_mode'],
    'interval'=>(int)avito_settings()['interval'],
  ]);
  setting_save('avito_source_check', $r + ['at'=>now()]);
  return $r;
}
/** Результат отправки — не результат модерации. */
function avito_send_notice(?array $feed = null,?callable $api=null): array {
  if (!empty(setting_raw('avito_online')['hold'])) return ['state'=>'protected','message'=>'Общий файл защищён. Запрос в Авито не отправлен.'];
  if (!avito_configured()) return ['state'=>'not_connected','message'=>setting_raw('avito_profile')
    ? 'Файл готов. Без доступа к API запустите загрузку в кабинете Авито.'
    : 'Файл готов, но источник не подключён. Откройте настройки подключения.'];
  if ($w=avito_upload_wait()) return ['state'=>'waiting','message'=>'Файл обновлён. Новый запрос не отправлен. Повторите запуск через '.ceil($w/60).' мин.'];
  try {
    avito_upload('manual',$feed,$api);
    return ['state'=>'accepted','message'=>'Авито принял запрос на обработку файла. Публикация ещё не подтверждена.'.(!empty($feed['retained'])?' У '.$feed['retained'].' товаров оставлены прежние записи из-за недостающих данных.':'')];
  } catch(DomainException $e) {
    return ['state'=>'not_connected','message'=>'Запуск отменён. '.avito_human_error($e)];
  } catch(Throwable $e) {
    return ['state'=>'failed','message'=>'Авито не подтвердил запуск. '.rtrim(avito_human_error($e),'.').'. Проверьте историю загрузок в кабинете Авито.'];
  }
}

/** Ручной запуск загрузки (метод upload). Авито разрешает не чаще раза в час */
function avito_upload_wait(): int {
  $last = max((int)(setting_raw('avito_upload_last')['ts'] ?? 0), (int)(setting_raw('avito_upload_attempt')['ts'] ?? 0));
  return $last ? max(0, 3600 - (time() - $last)) : 0;
}
function avito_upload(string $kind = 'manual', ?array $prepared = null, ?callable $api=null, ?array $selection=null,?array $receipt=null): array {
  avito_require_release();
  $api??='avito_api';
  $lock = fopen(shop_av_path('avito-upload.lock'), 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); throw new DomainException('Запуск выгрузки уже выполняется.'); }
  try {
    avito_catalog_reset();
    $single=$kind==='verified';
    $backup=null;
    $attempted=$opened=$confirmed=false;
    $priorAttempt=setting_raw('avito_upload_attempt');
    if ($selection!==null) {
      if (!$single || $prepared || empty($selection['proof']) || empty($selection['protected'])
          || empty($selection['digest']) || ($selection['scope']??'')!=='selected'
          || empty(setting_raw('avito_online')['hold']) || avito_selection_window())
        throw new AvitoBuildBusy('Нужна новая проверка выбранных объявлений.');
      if ($w=avito_upload_wait()) throw new DomainException('Следующий запуск доступен через '.ceil($w/60).' мин.');
      $backup=new AvitoSelectionBackup();
      $prepared=avito_feed_build(false,['intent'=>'save']+$selection,$api,$backup);
    }
    try {
      $review=setting_raw('avito_selection_review');
      if ($single && (!$prepared || empty(setting_raw('avito_online')['hold']) || avito_selection_window()
          || empty($review['proof']) || ($review['until']??0)<time() || $review['hash']!==$prepared['checksum']
          || $review['proof']['account']!==avito_selection_account() || $review['delta']['added']+$review['delta']['changed']+($review['delta']['retry']??0)===0))
        throw new AvitoBuildBusy('Нужна новая проверка выбранных объявлений.');
      if (!$single && !empty(setting_raw('avito_online')['hold'])) throw new AvitoBuildBusy('Общий файл защищён. Запрос в Авито не отправлен.');
      avito_require_complete_import();
      if ($w = avito_upload_wait()) throw new DomainException('Авито разрешает запускать загрузку не чаще раза в час. Можно снова через ' . ceil($w / 60) . ' мин.');
      $feed = $prepared ?? avito_feed_build();
      if ($kind === 'auto' && !avito_auto_upload_due(avito_settings(), $feed)) throw new DomainException('Нет готовых новых товаров для автоматического запуска.');
      if ($feed['count'] < 1) throw new DomainException('В файле нет готовых товаров. Отправка не запущена.');
      // The API starts the entire profile. Never rely on a previous UI check,
      // including a manual link confirmation when the profile GET was denied.
      $source = avito_verify_source($api);
      if ($source['state']!=='verified') throw new DomainException('Источник Авито не подтверждён. '.$source['message']);
      if ($source['other_feeds']!==0) throw new DomainException('В профиле Авито есть другие источники. Запрос затронет их все. Проверьте список файлов в кабинете.');
      if (!$source['autoload_enabled'] || ($kind==='auto' && !$source['enabled'])) throw new DomainException($source['message']);
      // За время обращения к профилю могла смениться версия XML или настройка источника.
      avito_catalog_reset();
      $meta = setting_raw('avito_feed');
      if ((!$single && !avito_feed_fresh()) || ($feed['at'] ?? null) !== $meta['at'] ||
          (float)($feed['built_dirty'] ?? -1) !== (float)$meta['built_dirty'] || $feed['count'] !== $meta['count'] ||
          empty($feed['checksum']) || $feed['checksum']!==($meta['checksum']??null) ||
          !hash_equals($feed['checksum'],hash_file('sha256',shop_av_path('avito-feed.xml')))) {
        throw new DomainException('Данные XML изменились. Повторите сборку перед запуском.');
      }
      if ($single) {
        // This runs before opening the public XML window and before any
        // launch attempt, so a stale Core response takes the rollback path.
        // Confirmation already obtained live Core data in this request.
        // Re-read it only if the build was slow or no fresh receipt exists.
        if (!avito_core_recent($review['proof'],$receipt)) avito_confirm_core($review['proof'],$api);
        $u=avito_selection_latest($api);
        if ($u['status']==='processing' || $review['proof']['identity']!==avito_selection_identity($u)
            || $review['proof']['mode']!==$source['upload_mode'])
          throw new AvitoBuildBusy('Профиль или история Авито изменились. Отправка отменена.');
        avito_check_dispatch($review);
        if (isset($review['consent']) && ($review['consent']!==setting_raw('avito_new_verified') || !avito_new_consent($review['consent'])))
          throw new AvitoBuildBusy('Владелец отключил автоматическую публикацию или сменил кабинет.');
        setting_save('avito_selection_review',null);
        setting_save('avito_selection_window',['account'=>$review['proof']['account'],'hash'=>$review['hash'],'until'=>time()+600]);
        $opened=true;
      } else avito_online_guard($api);
      // Сохраняем попытку до HTTP: при таймауте сервер мог уже принять запрос.
      setting_save('avito_upload_attempt', ['ts'=>time(),'at'=>now(),'kind'=>$kind]);
      $attempted=true;
      if ($single) $api('POST','/autoload/v1/upload',['verified_selection'=>true]);
      else $api('POST', '/autoload/v1/upload');
    } catch (Throwable $e) {
      $refused=!$attempted || $e instanceof AvitoTokenError || ($e instanceof AvitoError && in_array($e->getCode(),[400,401,403,404,422,429],true));
      if ($refused) {
        if ($opened) setting_save('avito_selection_window',null);
        if ($attempted && $e->getCode()!==429) setting_save('avito_upload_attempt',$priorAttempt);
        $message=avito_human_error($e);
        if ($backup) {
          $restored=$backup->restore();
          $message=($restored ? 'Прежний XML восстановлен. ' : 'Сайт не смог вернуть прежний файл. Перед повтором обратитесь к техническому специалисту. ').$message;
        }
      } elseif ($single && avito_selection_acknowledged($review['proof'],$feed,$api)) {
        $confirmed=true;
      } else {
        // Avito may still fetch the exact approved file. Keep its short read
        // window and the attempt cooldown; do not start a second upload.
        $message='Авито пока не подтвердил запуск. Откройте «Историю загрузок». Если загрузка там есть, повторно отправлять не нужно.';
      }
      if (!$confirmed) {
        if (isset($feed)) {
          q('INSERT INTO avito_runs (at, kind, ads, result, error) VALUES (?, ?, ?, ?, ?)', [now(), $kind, $feed['count'], $refused?'Ошибка':'Нет подтверждения', $message]);
          avito_log($message,'error');
        }
        if (!$refused && $single) throw new AvitoLaunchUnconfirmed($message,0,$e);
        if ($backup && $restored && $e instanceof AvitoStatusConflict) throw $e;
        if ($backup) throw new DomainException($message,0,$e);
        throw $e;
      }
    }
    // A successful remote launch must not be reported as a refusal if
    // subsequent local bookkeeping fails. The persisted attempt guards replay.
    try {
      setting_save('avito_upload_last', ['ts' => time(), 'at' => now(), 'kind' => $kind, 'count' => $feed['count'], 'built_dirty' => (float)($feed['built_dirty'] ?? 0)]);
      q('INSERT INTO avito_runs (at, kind, ads, result) VALUES (?, ?, ?, ?)', [now(), $kind, $feed['count'], 'Запущена']);
      avito_log(($kind === 'test' ? 'Пробная загрузка' : 'Загрузка') . ' запущена: объявлений в файле — ' . $feed['count'] . '.');
    } catch (Throwable $e) {
      log_err('Avito upload accepted, failed to record history: '.get_class($e));
      if ($single) throw new AvitoLaunchUnconfirmed('Авито принял запрос. Повторно не отправляйте. Журнал сайта не обновился, обратитесь к техническому специалисту.',0,$e);
      throw $e;
    }
    return $feed;
  } finally { fclose($lock); }
}

/** История загрузок с Авито (v4) */
function avito_uploads_fetch(int $perPage = 20, ?callable $api = null): array {
  $api ??= 'avito_api';
  $r = $api('GET', '/autoload/v4/uploads?' . http_build_query(['perPage' => max(1, min(50, $perPage)), 'page' => 1]));
  if (!isset($r['uploads']) || !is_array($r['uploads'])) throw new AvitoError('Нет списка загрузок в ответе Авито.');
  $list = [];
  foreach ($r['uploads'] ?? [] as $u) {
    $sections = [];
    foreach ($u['stats']['sections'] ?? [] as $sec) $sections[] = ['slug' => $sec['slug'], 'title' => $sec['title'], 'count' => (int)$sec['count'], 'sub' => array_map(fn($x) => ['slug'=>$x['slug']??'', 'title' => $x['title'], 'count' => (int)$x['count']], $sec['sections'] ?? [])];
    $list[] = ['id' => $u['upload_id'], 'at' => $u['started_at'] ?? null, 'status' => $u['status'] ?? '', 'source' => $u['source'] ?? '', 'count' => (int)($u['stats']['count'] ?? 0), 'sections' => $sections,
      'events' => array_map(fn($e) => ['type' => $e['type'] ?? '', 'code'=>$e['code']??null, 'text' => $e['description'] ?? ''], $u['events'] ?? [])];
  }
  setting_save('avito_uploads', ['at' => now(), 'list' => $list]);
  return $list;
}

/** Текущие статусы из Core API, независимо от отчётов автозагрузки. */
function avito_live_items(callable $api): array {
  // Параметр per_page у Core строго меньше 100, в отчётах v4 допускается 100.
  $out=[]; $size=99;
  for ($page=1;$page<=200;$page++) {
    $r=$api('GET','/core/v1/items?'.http_build_query(['status'=>'active,removed,old,blocked,rejected','per_page'=>$size,'page'=>$page]));
    if (!isset($r['resources']) || !is_array($r['resources'])) throw new AvitoStatusConflict('Не удалось прочитать список объявлений Авито. Обновите статусы.');
    $batch=$r['resources']; $before=count($out);
    foreach ($batch as $it) {
      if (!is_array($it) || (!is_int($it['id']??null) && !is_string($it['id']??null)) || mp_external_id($it['id'])==='' ||
          !in_array($it['status']??'', ['active','removed','old','blocked','rejected','hidden','archived'],true))
        throw new AvitoStatusConflict('Авито вернул неполный список. Обновите статусы.');
      $key=(string)$it['id'];
      if (isset($out[$key])) throw new AvitoStatusConflict('В ответе Авито есть повтор. Обновите статусы.');
      $out[$key]=$it;
    }
    if (count($batch)<$size) return $out;
    if (count($out)===$before) throw new AvitoStatusConflict('В ответе Авито повторилась страница. Обновите статусы.');
    if ($page<200) usleep(2600000);
  }
  throw new DomainException('Сайт не смог проверить весь кабинет. Обратитесь к техническому специалисту.');
}
/** Получаем ровно одну завершённую загрузку. Авито не привязывает страницы /items
 * к конкретному upload_id, поэтому проверяем снимок и до, и после пагинации. */
function avito_report_snapshot(callable $api, string $which, ?array &$processing=null): ?array {
  $processing=null;
  // The same page boundary can return the same overlap on every request. Restart
  // at page one with another boundary, pinning the original upload across attempts.
  $snapshot = null;
  foreach ([100,97,50] as $size) {
    if ($snapshot !== null) usleep(750000);
    try { return avito_report_read($api, $which, $size, $snapshot, $processing); }
    catch (AvitoPageOverlap $e) {
      $overlap = $e;
      // For a matching local file, request disjoint sets of exact XML IDs instead
      // of relying on Avito's page order. Never combine these with partial pages.
      if ($size===100 && $snapshot['count']>100 && ($ids=avito_report_feed_ids($snapshot['count'],true))) {
        return avito_report_by_ids($api,$which,$snapshot,$ids);
      }
    }
  }
  throw $overlap;
}
function avito_report_identity(array $upload, bool $processing=false): array {
  $id = $upload['upload_id'] ?? null;
  $status = $upload['status'] ?? '';
  $count = $upload['stats']['count'] ?? null;
  if (!is_int($id) || $id<1 || !is_int($count) || $count<0 || !in_array($status,$processing?['processing']:['success','success_warning'],true)) {
    throw new AvitoError('Авито не подтвердил завершение обработки файла.');
  }
  return ['id'=>$id,'status'=>$status,'count'=>$count,'started_at'=>$upload['started_at'] ?? null];
}

/** Only canonical XML IDs belonging to the selected shop. A v4 report can also
 * include a whole batch of entries removed from a previous file. */
function avito_report_feed_ids(int $count, bool $withRemoved=false): array {
  if ($count<1 || $count>50000) return [];
  $ids = [];
  foreach (q('SELECT product_id,ad_id FROM avito_items WHERE in_feed=1 ORDER BY product_id LIMIT '.($count+1)) as $row) {
    $product = (int)$row['product_id'];
    if ($product<1 || $row['ad_id']!==avito_item_id($product)) return [];
    $ids[] = $row['ad_id'];
  }
  if ($withRemoved && count($ids)>$count) {
    // A protected local XML may already contain unsent drafts. Only use
    // this candidate set for the exact per-ID report check, never for upload.
    $rows=q_all("SELECT product_id,ad_id FROM avito_items WHERE in_feed=1 AND
      (coalesce(avito_id,'')<>'' OR coalesce(avito_status,'')<>'' OR removed_at IS NOT NULL)
      ORDER BY product_id LIMIT ".($count+1));
    if (count($rows)!==$count) return [];
    $ids=[];
    foreach ($rows as $row) {
      if ($row['ad_id']!==avito_item_id((int)$row['product_id'])) return [];
      $ids[]=$row['ad_id'];
    }
  }
  if ($withRemoved && $ids && count($ids)<$count) {
    // Never infer membership from a matching number alone. This is only a
    // candidate set. The API must return every exact ID in the same upload.
    $remaining=$count-count($ids);
    $removed=q_all('SELECT product_id,ad_id,removed_at FROM avito_items WHERE in_feed=0 AND removed_at IS NOT NULL
      ORDER BY removed_at DESC,product_id LIMIT '.($remaining+1));
    if (count($removed)<$remaining || (isset($removed[$remaining]) &&
        $removed[$remaining]['removed_at']===$removed[$remaining-1]['removed_at'])) return [];
    foreach (array_slice($removed,0,$remaining) as $row) {
      $product=(int)$row['product_id'];
      if ($product<1 || $row['ad_id']!==avito_item_id($product)) return [];
      $ids[]=$row['ad_id'];
    }
  }
  return count($ids)===$count ? $ids : [];
}

function avito_report_collect(array $rows, array &$items, ?array $expected=null): void {
  foreach ($rows as $it) {
    $id = $it['ad_id'] ?? '';
    if (is_string($id) && isset($items[$id])) {
      throw new AvitoPageOverlap('Авито повторил ID в отчёте. Предыдущие данные сохранены.');
    }
    if (!is_string($id) || trim($id) === '' || !is_array($it['messages'] ?? null) || !array_is_list($it['messages']) ||
        (isset($it['avito_id']) && (!is_int($it['avito_id']) || $it['avito_id']<1)) ||
        !is_string($it['section']['slug'] ?? null) || trim($it['section']['slug']) === '') {
      throw new AvitoError('В отчёте Авито неполные данные объявления.');
    }
    if ($expected!==null && !isset($expected[$id])) {
      throw new AvitoError('Авито вернул объявление вне запрошенного списка. Предыдущие данные сохранены.');
    }
    foreach ($it['messages'] as $message) {
      if (!in_array($message['type'] ?? '', ['error','warning','alarm','info'], true) ||
          (!isset($message['title']) && !isset($message['description'])) ||
          !is_string($message['title'] ?? '') || !is_string($message['description'] ?? '')) {
        throw new AvitoError('В отчёте Авито неизвестный формат сообщения. Предыдущие данные сохранены.');
      }
    }
    $items[$id] = $it;
  }
}

/** V4 query accepts comma-separated file IDs. Require an exact, single-page answer for every group. */
function avito_report_by_ids(callable $api, string $which, array $snapshot, array $ids): array {
  $path = '/autoload/v4/uploads/'.$which;
  $shop = shop_id('avito');
  $progress=$snapshot['status']==='processing';
  if (!$ids || ($progress ? count($ids)>$snapshot['count'] : count($ids)!==$snapshot['count']) ||
      (!$progress && avito_report_identity($api('GET',$path),false)!==$snapshot)) {
    throw new AvitoError('Отчёт Авито изменился перед проверкой по ID. Повторите обновление.');
  }
  $items = [];
  // A processing report of 650 rows fits seven item requests. Keep long
  // IDs under the previous URL bound even with encoded comma separators.
  $batchSize=max(array_map('strlen',$ids))<=15 ? 100 : 50;
  foreach (array_chunk($ids,$batchSize) as $group) {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    $query = http_build_query(['query'=>implode(',',$group),'perPage'=>100,'page'=>1]);
    $r = $api('GET',$path.'/items?'.$query,['timeout'=>40]);
    $meta = $r['meta'] ?? [];
    $n = count($group);
    if (($meta['page'] ?? null)!==1 || ($meta['pages'] ?? null)!==1 || ($meta['total'] ?? null)!==$n ||
        !is_int($meta['perPage'] ?? null) || $meta['perPage']<$n || $meta['perPage']>100 ||
        !is_array($r['items'] ?? null) || !array_is_list($r['items']) || count($r['items'])!==$n) {
      throw new AvitoError('Авито не подтвердил полный список запрошенных ID. Предыдущие данные сохранены.');
    }
    avito_report_collect($r['items'],$items,array_fill_keys($group,true));
  }
  if (count($items)!==count($ids) || avito_report_identity($api('GET',$path),$progress)!==$snapshot ||
      $shop!==shop_id('avito') || avito_report_feed_ids(count($ids),!$progress)!==$ids) {
    throw new AvitoError('Отчёт Авито или состав файла изменился во время проверки по ID. Повторите обновление.');
  }
  return ['id'=>$snapshot['id'],'items'=>$items,'processing'=>$progress];
}
function avito_report_read(callable $api, string $which, int $perPage=100, ?array &$snapshot=null, ?array &$processing=null): ?array {
  $path = '/autoload/v4/uploads/'.$which;
  try { $upload = $api('GET', $path); }
  catch (AvitoError $e) { if ($snapshot === null && $e->getCode() === 404) return null; throw $e; }
  if ($snapshot === null && ($upload['status'] ?? '') === 'processing') {
    $processing=$upload;
    return null;
  }
  $identity = avito_report_identity($upload);
  $snapshot ??= $identity;
  if ($identity !== $snapshot) {
    throw new AvitoError('Отчёт Авито изменился между попытками. Повторите обновление.');
  }
  $items = []; $pages = $size = null; $total = $upload['stats']['count'];
  for ($page = 1; ; $page++) {
    $r = $api('GET', $path.'/items?'.http_build_query(['perPage'=>$perPage,'page'=>$page]), ['timeout'=>40]);
    $meta = $r['meta'] ?? [];
    if (!is_array($r['items'] ?? null) || !array_is_list($r['items']) || !is_int($meta['pages'] ?? null) ||
        ($meta['total'] ?? null) !== $total || !is_int($meta['perPage'] ?? null) || ($meta['page'] ?? null) !== $page ||
        $meta['perPage'] < 1 || $meta['perPage'] > $perPage || $meta['pages'] > 1000 || $meta['pages'] < 0 ||
        ($pages !== null && ($meta['pages'] !== $pages || $meta['perPage'] !== $size))) {
      throw new AvitoError('Не удалось сверить страницы отчёта Авито. Предыдущие данные сохранены.');
    }
    $pages = $meta['pages']; $size = $meta['perPage'];
    if (($total > 0 ? $pages !== (int)ceil($total / $size) : $pages > 1) ||
        count($r['items']) !== min($size, $total - count($items))) {
      throw new AvitoError('Авито вернул неполную страницу отчёта. Предыдущие данные сохранены.');
    }
    avito_report_collect($r['items'],$items);
    if ($page >= $pages) break;
  }
  $end = $api('GET', $path);
  if (count($items) !== $total || avito_report_identity($end) !== $snapshot) {
    throw new AvitoError('Отчёт Авито изменился во время чтения. Повторите обновление.');
  }
  return ['id'=>$upload['upload_id'], 'items'=>$items];
}

/** Статусы объявлений из единого отчёта и независимая сверка активных позиций. */
// Isolated CLI poll. This path must never build the feed or POST an upload.
function avito_poll_statuses(?callable $api=null): string {
  if (!$api && !avito_configured()) return 'not configured';
  $last=strtotime(setting_raw('avito_sync')['at']??'')?:0;
  // Allow one earlier reconciliation for a newly accepted or uncertain
  // launch. After the first check, even on failure, use the normal interval.
  $launch=max((int)(setting_raw('avito_upload_last')['ts']??0),(int)(setting_raw('avito_upload_attempt')['ts']??0));
  $now=time();
  $afterLaunch=$launch>$last && $launch<=$now-90 && $last<=$now-180;
  if (!$afterLaunch && $last>$now-900) return 'recent';
  if (!q_val("SELECT 1 FROM avito_items WHERE in_feed=1 OR avito_id IS NOT NULL OR avito_status IS NOT NULL LIMIT 1")) {
    // The owner may have uploaded a downloaded selection without ever committing the common file.
    $source=setting_raw('avito_source_check');
    if (($source['state']??'')!=='verified' || !empty($source['other_feeds']) || !q_val('SELECT 1 FROM avito_items LIMIT 1')) return 'empty';
  }
  $r=avito_sync_statuses($api);
  return 'checked '.(int)$r['items'].' unresolved '.(int)($r['unchecked']??0).
    (!empty($r['error'])||!empty($r['live_error'])||!empty($r['report_error'])?' error':'');
}

/** A manual upload can be missing from the latest report altogether, and a
 * restoration can leave it pointing at a retired public ID. Match only active
 * Core listings via both directions of the XML ID API. Never infer membership
 * of the common file or a match from a name, SKU, local selection or photo. */
function avito_restored_ids(callable $api, array $live, array $items): array {
  $source=setting_raw('avito_source_check');
  if (($source['state']??'')!=='verified' || !empty($source['other_feeds'])) return [];
  $active=[];
  foreach ($live as $id=>$row) if ($row['status']==='active') $active[$id]=true;
  foreach ($items as $it) if (isset($it['avito_id'])) unset($active[$it['avito_id']]);
  if (!$active) return [];
  $candidates=[];
  foreach (q('SELECT ad_id,product_id,avito_id,avito_status FROM avito_items') as $row) {
    $ad=$row['ad_id'];
    $old=$row['avito_id'];
    $reported=$items[$ad]['avito_id']??null;
    unset($active[$old]);
    if (($live[$old]['status']??'')==='active' || ($live[$reported]['status']??'')==='active') continue;
    if ($row['avito_status']==='blocked' || ($items[$ad]['avito_status']??'')==='blocked') continue;
    if ((int)$row['product_id']>0 && $ad===avito_item_id((int)$row['product_id'])) $candidates[$ad]=true;
  }
  if (!$active || !$candidates) return [];
  $possible=[]; $ambiguous=[]; $seen=[];
  foreach (array_chunk(array_keys($active),50) as $group) {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    $r=$api('GET','/autoload/v2/items/ad_ids?'.http_build_query(['query'=>implode(',',$group)]));
    if (!is_array($r['items']??null) || !array_is_list($r['items'])) throw new AvitoError('Нет списка соответствий ID Авито.');
    foreach ($r['items'] as $binding) {
      $ad=$binding['ad_id']??'';
      $id=$binding['avito_id']??null;
      if (!is_int($id) || !in_array($id,$group,true) || !is_string($ad) || isset($seen[$id]))
        throw new AvitoError('Неоднозначное соответствие ID Авито.');
      $seen[$id]=true;
      if (!isset($candidates[$ad])) continue;
      if (isset($possible[$ad])) $ambiguous[$ad]=true;
      $possible[$ad]=$id;
    }
  }
  $possible=array_diff_key($possible,$ambiguous);
  $restored=[]; $checked=[];
  foreach (array_chunk(array_keys($possible),50) as $group) {
    if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
    $r=$api('GET','/autoload/v2/items/avito_ids?'.http_build_query(['query'=>implode(',',$group)]));
    if (!is_array($r['items']??null) || !array_is_list($r['items'])) throw new AvitoError('Нет списка соответствий XML.');
    foreach ($r['items'] as $binding) {
      $ad=$binding['ad_id']??'';
      if (!in_array($ad,$group,true) || isset($checked[$ad])) throw new AvitoError('Неоднозначное соответствие ID Авито.');
      $checked[$ad]=true;
      if (($binding['avito_id']??null)===$possible[$ad]) $restored[$ad]=$possible[$ad];
    }
  }
  if (count($restored)!==count(array_unique($restored))) throw new AvitoError('Один ID Авито соответствует нескольким товарам.');
  return $restored;
}

/** Last confirmed title for this seller and live public ID, never a site fallback. */
function avito_live_title(array $item): ?string {
  if (($item['avito_status']??'')!=='active') return null;
  $id=(string)($item['avito_id']??'');
  if (!preg_match('/^[1-9][0-9]*$/D',$id)) return null;
  $snapshot=setting_raw('avito_live_prices');
  $title=$snapshot['titles'][$id]??null;
  $at=(int)($snapshot['at']??0);
  if (!is_string($title) || trim($title)==='' || $at<time()-7200 || $at>time()
      || !empty(setting_raw('avito_sync')['error']) || !empty(setting_raw('avito_sync')['live_error'])
      || ($snapshot['account']??null)!==avito_selection_account()) return null;
  return $title;
}

function avito_sync_statuses(?callable $api = null): array {
  $api ??= 'avito_api';
  @set_time_limit(600);
  $res = ['items' => 0, 'source' => '', 'error' => ''];
  // Ручная проверка и cron должны делить лимит запросов одного профиля.
  $lock = fopen(shop_av_path('avito-status.lock'),'c');
  if (!$lock || !flock($lock,LOCK_EX | LOCK_NB)) {
    if ($lock) fclose($lock);
    $res['error'] = 'Обновление статусов уже выполняется. Проверьте результат позже.';
    return $res;
  }
  try {
    // API reads can span several minutes. Recheck the credentials, selected
    // profile and committed file inside the transaction before applying IDs.
    $s = avito_settings();
    $context=static function(): string {
      $rows=q_all('SELECT key,value FROM settings WHERE key IN (?,?,?) ORDER BY key',
        [shop_key('avito'),shop_key('avito_feed'),shop_key('avito_source_check')]);
      return hash('sha256',serialize([shop_id('avito'),$rows]));
    };
    $initial=$context();
    $originAccount=avito_selection_account();
    if (strtotime(setting_raw('avito_uploads')['at']??'')<time()-3600)
      try { avito_uploads_fetch(20, $api); } catch (Throwable $e) { avito_log('История загрузок: ' . avito_human_error($e), 'error'); }
    $items = []; $sourceErrors = []; $processing = false;
    foreach (['current', 'last_successful'] as $which) {
      try {
        $report = avito_report_snapshot($api, $which, $pending);
        if ($which==='current' && $pending) {
          // During staged publication v4 already lists active and deferred
          // entries. Read only the current file's IDs, never the older removals.
          $processing=true;
          $count=(int)q_val('SELECT COUNT(*) FROM avito_items WHERE in_feed=1');
          if ($count && ($pending['stats']['count']??0)>=$count && ($ids=avito_report_feed_ids($count))) {
            $report=avito_report_by_ids($api,$which,avito_report_identity($pending,true),$ids);
          }
        }
        if ($report === null) continue;
        // A public ID must never migrate between products just because an
        // edited file claims it, or get assigned to the first row by order.
        $owners=[];
        foreach (q('SELECT ad_id,avito_id FROM avito_items WHERE avito_id IS NOT NULL') as $owner)
          $owners[$owner['avito_id']]=$owner['ad_id'];
        foreach ($report['items'] as $entry) {
          if (!isset($entry['avito_id'])) continue;
          $public=$entry['avito_id'];
          if (isset($owners[$public]) && $owners[$public]!==$entry['ad_id'])
            throw new AvitoError('Один ID Авито соответствует нескольким товарам. Проверьте ID в файле.');
          $owners[$public]=$entry['ad_id'];
        }
        $res['source'] = $which;
        $items = $report['items'];
        break;
      } catch (AvitoError $e) {
        $report=null;
        $sourceErrors[] = $which . ': ' . avito_human_error($e);
        // Не заменяем оборвавшийся отчёт устаревшими данными.
        break;
      }
    }
    if ($sourceErrors) $res['report_error'] = implode('; ', $sourceErrors);
    if ($sourceErrors) avito_log('Часть статусов недоступна: ' . implode('; ', $sourceErrors), 'error');
    // Core описывает текущую публикацию, отчёт — результат последней правки.
    // Активное объявление может иметь отклонённую правку. Сообщения сохраняются.
    $live = [];
    try {
      @set_time_limit(600);
      $live=avito_live_items($api);
      $res['source'] = ($res['source'] !== '' ? $res['source'].'+' : '').'core';
    } catch (Throwable $e) { $res['live_error']=avito_human_error($e); avito_log('Текущие статусы недоступны: '.$res['live_error'],'error'); }
    if ($res['source']==='') throw new DomainException(($res['report_error'] ?? 'Готового отчёта Авито пока нет.').' '.($res['live_error']??''));
    $reportNotes = []; $changed = false; $manualStops=[];
    $source = setting_raw('avito_source_check');
    $name = ($source['state'] ?? '') === 'verified' ? ($source['feed_name'] ?? '') : '';
    $restored=[];
    try { $restored=avito_restored_ids($api,$live,$items); }
    catch (AvitoError $e) {
      $sourceErrors[] = 'Сверка ID объявлений. '.avito_human_error($e);
      $res['report_error'] = implode('; ', $sourceErrors);
    }
    $upd = db()->prepare(shop_sql('UPDATE avito_items SET avito_id=?, avito_url=?, avito_status=?, section=?, section_title=?, messages=?, status_at=? WHERE ad_id=?'));
    db()->beginTransaction();
    if ($context()!==$initial) throw new DomainException('Во время сверки изменился кабинет или файл Авито. Обновите статусы ещё раз.');
    $unchecked=0;
    unset($GLOBALS['avtom_settings_cache'][shop_key('avito_resubmit')]);
    $decisions=setting_raw('avito_resubmit')?:[];
    $auto=!shop_id('avito') && !empty($s['site_link']);
    foreach (q_all('SELECT product_id,excluded,ad_id,avito_id,avito_url,avito_status,section,section_title,messages,status_at,in_feed FROM avito_items') as $old) {
      $adId = $old['ad_id'];
      $check=!empty($old['avito_id']) || (!empty($old['in_feed']) && !empty($old['avito_status']));
      $it = $items[$adId] ?? null;
      if ($it && $name !== '' && !empty($it['feed_name']) && $it['feed_name'] !== $name) $it=null;
      // A historical upload cannot override a newer link to a live listing.
      if (isset($restored[$adId])) $it=null;
      $id = $restored[$adId] ?? $it['avito_id'] ?? $old['avito_id'];
      if ($old['avito_id'] && (string)$id!==(string)$old['avito_id'] && isset($live[$old['avito_id']])
          && (!isset($live[$id]) || $live[$old['avito_id']]['status']==='active')) {
        $it=null;
        $id=$old['avito_id'];
      }
      $actual = $live[$id] ?? null;
      $past=(string)$old['avito_status'];
      $reported=(string)($it['avito_status']??'');
      if (!$id && !$it) { if ($check) ++$unchecked; continue; }
      // Core does not list permanently deleted IDs. A matching terminal
      // decision in the current completed v4 upload is sufficient to keep
      // that ID out. Never treat absence itself as a terminal decision.
      if (!$it && !$actual && empty($old['in_feed']) && in_array($past,['removed','blocked'],true)) continue;
      $current=!$processing && $res['source']==='current+core' && !empty($it['avito_id']) && (string)$it['avito_id']===(string)$id;
      $terminal=$current && in_array($reported,['removed','blocked'],true);
      if (!$actual && !$terminal && ($id || ($check && !$reported))) ++$unchecked;
      // Core is the live view. An old successful upload cannot resurrect an
      // absent item, even if that upload is still the newest v4 report.
      if ($actual) {
        $status=$actual['status'];
        // Core has no separate archive filter. Only a matching current
        // report can distinguish an archived ID from a permanent removal.
        if ($status==='removed' && $current && $reported==='archived'
            && !str_starts_with($it['section']['slug']??'','error')) $status='archived';
        if ($reported==='blocked' && $status==='active') $status='blocked';
      } elseif ($terminal) {
        $status=$reported;
      } elseif (in_array($past,['removed','blocked','archived','old'],true)) {
        $status=$past;
      } elseif (in_array($reported,['removed','blocked','archived','old','rejected','hidden'],true)) {
        $status=$reported;
      } elseif (isset($res['live_error']) && $past!=='') {
        $status=$past;
      } else {
        $status=($id || $reported==='active') ? 'unknown' : ($reported ?: $past);
      }
      // A completed upload may still show success after a manual stop in
      // the seller account. Record only explicit Core states with both IDs.
      if ($current && $reported==='active' && ($it['section']['slug']??null)==='success_published'
          && $old['in_feed'] && (string)$old['avito_id']===(string)$id
          && in_array($actual['status']??'',['old','removed'],true))
        $manualStops[$adId]=[(string)$id,$actual['status']];
      if ($status!==$past || (string)$id!==(string)$old['avito_id']) unset($decisions[$adId]);
      $url = mp_avito_status_url($id,$actual['url']??null,$it['url']??null,$old['avito_url']);
      $messages = $old['messages'];
      if ($it) {
        if ($it['messages']) $reportNotes[$adId] = $it['messages'];
        $messages = json_encode(array_map(static fn($m) => [
          'type'=>$m['type'] ?? '', 'title'=>$m['title'] ?? '', 'text'=>$m['description'] ?? '',
          'code'=>$m['code'] ?? null, 'updated_at'=>$m['updated_at'] ?? null,
        ], $it['messages']), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      }
      $res['items']++;
      $section = $it['section']['slug'] ?? $old['section'];
      $sectionTitle = $it['section']['title'] ?? $old['section_title'];
      // An old deletion is not a rejection of the restored listing's latest
      // edit. Keep genuine rejected edits and the original report history.
      if ($status==='active' && (isset($restored[$adId]) ||
          in_array($section,['error_deleted','removed_from_file','removed_complete','stopped_by_avito'],true))) {
        $section=$sectionTitle=null;
        $messages='[]';
      }
      $diff = $old['messages'] !== $messages || $old['avito_status'] !== $status || (string)$old['avito_id'] !== (string)$id || $old['section'] !== $section;
      $after=['avito_id'=>$id,'avito_url'=>$url,'avito_status'=>$status];
      if ($diff || $old['avito_url'] !== $url || $old['section_title'] !== $sectionTitle || !$old['status_at']) {
        $changed=true;
        $upd->execute([$id,$url,$status,$section,$sectionTitle,$messages,now(),$adId]);
      }
      if ($actual || $status!=='active') mp_avito_sync_link($old,$after,$auto);
    }
    if (!$processing && isset($report['id']) && (setting_raw('avito_report_notes')['upload_id'] ?? null) !== $report['id']) {
      setting_save('avito_report_notes',['at'=>now(), 'upload_id'=>$report['id'], 'items'=>$reportNotes]);
    }
    if ($decisions!==(setting_raw('avito_resubmit')?:[])) setting_save('avito_resubmit',$decisions);
    if ($changed) avito_touch();
    $res['unchecked']=$unchecked;
    $res['processing']=$processing;
    // Core returns prices and titles together. Never copy them into the site catalogue.
    $livePrices=[]; $titles=[]; $described=[];
    if (empty($res['live_error'])) foreach ($live as $publicId=>$entry) {
      if ($entry['status']!=='active') continue;
      if (is_string($entry['description']??null) && trim($entry['description'])!=='') $described[$publicId]=true;
      $title=$entry['title']??null;
      if (is_string($title) && trim($title)!=='' && mb_strlen($title)<=512 && !preg_match('~[<>[:cntrl:]]~u',$title))
        $titles[$publicId]=trim($title,' ');
      $amount=$entry['price']??null;
      if (is_numeric($amount) && $amount>0 && $amount<=1000000000)
        $livePrices[$publicId]=(float)$amount;
    }
    setting_save('avito_live_prices',['at'=>time(),'values'=>$livePrices,'titles'=>$titles,'described'=>$described,'account'=>avito_selection_account()]);
    $res['report_verified']=!$processing && isset($report['id']) && !$sourceErrors && !isset($res['live_error']);
    setting_save('avito_sync', ['at'=>now(), 'stops'=>$manualStops, 'stop_upload'=>$report['id']??null,
      'stop_account'=>$originAccount, 'stop_time'=>time(), 'unchecked'=>$unchecked, 'processing'=>$processing, 'report_verified'=>$res['report_verified'], 'items' => $res['items'], 'source' => $res['source'], 'live_error'=>$res['live_error']??'', 'report_error'=>$res['report_error']??'']);
    db()->commit();
    avito_log('Статусы объявлений обновлены: ' . $res['items'] . '.');
    if (PHP_SAPI==='cli' && empty($res['live_error']) && $live) {
      try { avito_inbound_core($live,$originAccount); }
      catch (Throwable $e) { avito_log('Авито не подтвердило описание. Сохранена предыдущая версия.','warning'); }
    }
  } catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    $res['error'] = avito_human_error($e);
    setting_save('avito_sync', ['at' => now(), 'items' => 0, 'error' => $res['error']]);
    avito_log('Статусы не обновились: ' . $res['error'], 'error');
  } finally { fclose($lock); }
  return $res;
}

/** Статус для списка: опубликовано / на проверке / отклонено / снято / не выгружается */
function avito_status(array $row): array {
  $it = $row['item'];
  $msgs = json_decode((string)($it['messages'] ?? '[]'), true);
  if (!is_array($msgs)) $msgs = [];
  $errors = array_filter($msgs, fn($m) => ($m['type'] ?? '') === 'error');
  $warn = array_filter($msgs, fn($m) => in_array($m['type'] ?? '', ['warning', 'alarm'], true));
  $text = implode(' · ', array_filter(array_map(static function ($m) {
    $title = trim($m['title'] ?? '');
    $detail = trim($m['text'] ?? $m['description'] ?? '');
    return $title && $detail && $detail !== $title ? $title.': '.$detail : ($title ?: $detail);
  }, $errors ?: $warn)));
  $st = (string)($it['avito_status'] ?? '');
  if (!empty($it['in_feed']) && !$errors && in_array($it['section']??'',['publish_later','will_publish_later'],true)
      && !in_array($st,['blocked','rejected','removed','archived','old','hidden'],true)) {
    if ($st==='active') return ['k'=>'active','label'=>'Опубликовано','pill'=>'ok','why'=>'Авито отложил обработку изменений. Объявление активно.'];
    return ['k'=>'review','label'=>'Отложено Авито','pill'=>'warn','why'=>'Авито публикует объявления по частям. Повторно отправлять товар не нужно.'];
  }
  if (in_array($st,['removed','old','archived'],true)) {
    $reason=avito_moderation_hold($it);
    return ['k'=>'off','label'=>['removed'=>'Удалено на Авито','archived'=>'В архиве','old'=>'Снято с публикации'][$st],
      'pill'=>'gray','why'=>$reason ?: 'Повторная выгрузка разрешена. Проверьте XML и результат загрузки.'];
  }
  if ($st==='unknown') return ['k'=>'unknown','label'=>'Нет подтверждения','pill'=>'warn','why'=>avito_moderation_hold($it)];
  if ($st === 'hidden' || preg_match('~^скрыто\s*:~iu', $text)) return ['k'=>'hidden','label'=>'Скрыто','pill'=>'warn','why'=>$text ?: 'Авито сообщил о скрытии объявления'];
  if (in_array($st,['rejected','blocked'],true) || $errors || preg_match('~^error(?:_|$)~', $it['section'] ?? '')) {
    if ($st === 'active') return ['k'=>'rejected','label'=>'Правки отклонены','pill'=>'err','why'=>'Предыдущая версия активна. '.($text ?: 'Авито не принял изменения.')];
    return ['k'=>'rejected','label'=>$st==='blocked'?'Заблокировано':'Отклонено','pill'=>'err','why'=>$text?:'Авито отклонил объявление'];
  }
  if ($st === '' && empty($it['avito_id']) && empty($it['in_feed']) && empty($it['excluded']) && !$row['problems'] && ($row['base_reason']??$row['reason'])==='') return ['k'=>'ready','label'=>'Готов к отправке','pill'=>'ok','why'=>'Ещё не подтверждён в файле'];
  if ($until=avito_edit_limit($it)) {
    $date=(new DateTimeImmutable('@'.$until))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i:s');
    return ['k'=>'active','label'=>'Лимит правок','pill'=>'warn','why'=>'Прежняя версия активна. Авито разрешает повтор с '.$date.' мск.'];
  }
  if ($st==='active' && !empty($it['in_feed']) && ($errors || in_array('alarm',array_column($warn,'type'),true)))
    return ['k'=>'active','label'=>'Есть замечание','pill'=>'warn','why'=>'Объявление активно. Проверьте результат последней правки. '.$text];
  if ($st === 'active' && empty($it['in_feed']) && !empty($it['removed_at'])) return ['k'=>'active','label'=>'Активно вне XML','pill'=>'warn','why'=>'На Авито объявление активно. В последнем файле его нет. Перед обновлением проверьте выбор товара.'];
  if (!$row['in_feed'] && $st === 'active' && empty($it['removed_at'])) return ['k'=>'active','label'=>'Опубликовано','pill'=>'ok','why'=>$text ?: 'На Авито активно. Проверьте готовность следующей выгрузки'];
  if (!$row['in_feed']) {
    if (!empty($it['avito_id']) && !empty($it['removed_at'])) return ['k' => 'off', 'label' => 'Снимается', 'pill' => 'warn', 'why' => $row['reason'] ?: implode('; ', $row['problems'])];
    if (!empty($row['schema_missing']) && ($row['base_reason'] ?? $row['reason']) === '') return ['k' => 'schema', 'label' => 'Ожидает схему', 'pill' => 'warn', 'why' => 'Загрузите схему XML категории Авито.'];
    if ($row['problems'] && ($row['base_reason']??$row['reason']) === '') return ['k' => 'problem', 'label' => 'Нужны данные', 'pill' => 'warn', 'why' => implode('; ', $row['problems'])];
    return ['k' => 'out', 'label' => 'Не выгружается', 'pill' => 'gray', 'why' => $row['reason']];
  }
  if ($st === 'active') return ['k' => 'active', 'label' => 'Опубликовано', 'pill' => 'ok', 'why' => $text ?: implode('; ', $row['problems'])];
  if (!empty($it['status_at'])) return ['k' => 'review', 'label' => 'На проверке', 'pill' => 'warn', 'why' => $text];
  return ['k' => 'wait', 'label' => 'Ждёт загрузки', 'pill' => 'warn', 'why' => ''];
}

/* ================= фото в JPEG ================= */

function avito_photo_dir(): string { $d = cfg('data_dir') . '/avito-photos'; if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }
/** Готовит JPEG для фото (из WebP сайта или по ссылке маркетплейса), возвращает путь к файлу */
function avito_photo_file(int $id, ?string $version = null): ?string {
  $ph = q_one('SELECT * FROM photos WHERE id=? AND EXISTS (SELECT 1 FROM product_photos WHERE photo_id=photos.id)', [$id]);
  if (!$ph || ($version !== null && $version !== avito_photo_version($ph))) return null;
  $file = avito_photo_cache_path($ph);
  if (is_file($file) && filesize($file) > 0) return $file;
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
  $tmp = tempnam(avito_photo_dir(), 'jpeg-');
  if (!$tmp) return null;
  try {
    if (!imagejpeg($out, $tmp, 88) || !filesize($tmp) || !rename($tmp, $file)) return null;
    return $file;
  } finally {
    if (is_file($tmp)) @unlink($tmp);
  }
}
/** Заранее готовит JPEG для объявлений в файле (по времени), чтобы Авито получил фото сразу */
function avito_photos_prewarm(int $seconds = 40): int {
  $t = microtime(true); $n = 0;
  $photos = q_all('SELECT DISTINCT ph.id, ph.file, ph.ext FROM avito_items ai
    JOIN product_photos pp ON pp.product_id=ai.product_id JOIN photos ph ON ph.id=pp.photo_id
    WHERE ai.in_feed=1 AND pp.sort < 10 ORDER BY ph.id');
  foreach ($photos as $ph) {
    if (microtime(true) - $t > $seconds) break;
    if (is_file(avito_photo_cache_path($ph))) continue;
    if (avito_photo_file((int)$ph['id'])) $n++;
  }
  return $n;
}

/* ================= публичные адреса: файл и фото ================= */

function avito_route(array $seg): void {
  while (ob_get_level()) ob_end_clean(); // большой файл и фото — напрямую, без фильтра адресов
  if (($seg[1] ?? '') === 'feed.xml') {
    if (isset($_GET['shop'])) {
      $id=filter_var($_GET['shop'],FILTER_VALIDATE_INT);
      if (!$id || !isset(shop_list('avito')[$id])) not_found();
      shop_select('avito',$id);
    }
    $s = avito_settings();
    if (!hash_equals((string)$s['feed_key'], (string)($_GET['k'] ?? ''))) not_found();
    try { $file = avito_feed_file(); } catch (AvitoOemGuard $e) { http_response_code(503); header('Retry-After: 900'); header('Cache-Control: no-store'); header('Content-Type: text/plain; charset=utf-8'); echo 'Feed temporarily unavailable: catalog validation required.'; exit; }
    // A concurrent rename cannot replace the already verified stream.
    $stream=@fopen($file,'rb');
    if (!$stream) { http_response_code(503); exit; }
    if (!empty(setting_raw('avito_online')['hold'])) {
      $digest=hash_init('sha256');
      hash_update_stream($digest,$stream);
      if (!avito_selection_window() || !hash_equals(setting_raw('avito_selection_window')['hash'],hash_final($digest)) || !rewind($stream)) {
        fclose($stream); http_response_code(503); header('Cache-Control: no-store'); exit;
      }
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
      try { $m=setting_raw('avito_feed'); $last=setting_raw('avito_feed_read'); if (!$last || time()-(int)($last['ts']??0)>=60 || ($last['built_at']??null)!==($m['at']??null)) setting_save('avito_feed_read', ['ts'=>time(),'at'=>now(),'count'=>$m['count']??null,'built_at'=>$m['at']??null,'stale'=>(bool)setting_raw('avito_feed_error')]); } catch(Throwable $ignored) {}
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Content-Length: ' . fstat($stream)['size']);
    fpassthru($stream);
    fclose($stream);
    exit;
  }
  if (($seg[1] ?? '') === 'photo' && preg_match('~^(\d{1,10})\.jpg$~', $seg[2] ?? '', $m)) {
    $file = avito_photo_file((int)$m[1], isset($_GET['v']) ? (string)$_GET['v'] : null);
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
function avito_auto_upload_due(array $settings, array $feed): bool {
  if (empty($settings['enabled']) || empty($settings['auto_trigger']) || $settings['mode'] !== 'all' || $feed['count'] < 1) return false;
  $pending = setting_raw('avito_auto_pending');
  $sent = setting_raw('avito_upload_last');
  return $pending && (float)$pending['dirty'] > (float)($sent['built_dirty'] ?? -1)
    && (float)$pending['dirty'] <= (float)($feed['built_dirty'] ?? -1);
}

function avito_dispatch(?array $feed = null): string {
  if (cfg('avito_hold',false)) return '';
  // Also covers --dispatch and a prepared feed handed off by an earlier job.
  unset($GLOBALS['avtom_settings_cache'][shop_key('avito_online')]);
  if (!empty(setting_raw('avito_online')['hold'])) return '';
  $settings = avito_settings();
  if (empty($settings['enabled']) || empty($settings['auto_trigger']) || $settings['mode'] !== 'all'
      || !avito_configured() || !setting_raw('avito_profile')) return '';
  if (avito_upload_wait() || time() - (int)setting_raw('avito_auto_checked') < 900) return '';
  if ($feed === null) {
    $meta = setting_raw('avito_feed');
    if (avito_feed_fresh()) $feed = $meta;
    else $feed = avito_feed_build();
  }
  if (!avito_auto_upload_due($settings, $feed)) return '';
  setting_save('avito_auto_checked', time());
  try {
    avito_upload('auto', $feed);
    setting_save('avito_send_result', ['at' => now(), 'state' => 'accepted', 'message' => 'Авито принял автоматический запрос на обработку новых товаров.']);
    return 'auto upload';
  } catch (Throwable $error) {
    setting_save('avito_send_result', ['at' => now(), 'state' => 'failed', 'message' => avito_human_error($error)]);
    throw $error;
  }
}

function avito_cron(): string {
  if (cfg('avito_hold',false)) return 'avito: paused';
  if (!avito_configured() && !avito_profile_manual()) return 'avito: not configured';
  $lock = fopen(shop_av_path('avito-cron.lock'), 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return 'avito: already running'; }
  @set_time_limit(600);
  $out = []; $errors = []; $feed = null; $started = now();
  try {
    // Статусы нужны до сборки XML, чтобы не возвращать заблокированные объявления.
    $sync = setting_raw('avito_sync');
    if (avito_configured() && (!$sync || avito_status_review_needed() || !empty($sync['error']) || !empty($sync['live_error']) || !empty($sync['report_error']) || strtotime($sync['at']) < time() - 1800)) {
      $res = avito_sync_statuses(); $out[] = 'statuses ' . $res['items'] . ($res['error'] ? ' error' : '');
      foreach (['error','live_error','report_error'] as $k) if (!empty($res[$k])) $errors[] = 'Статусы: ' . $res[$k];
    }
    if(avito_configured()) {
      try{$schemas=avito_schema_refresh_pending();if($schemas['ok'])$out[]='schemas '.$schemas['ok'];foreach($schemas['errors'] as $err)$errors[]='Схема категории: '.$err;}
      catch(Throwable $e){$errors[]='Схема категории: '.avito_human_error($e);}
    }
    // An owner may have enabled protection while the API reads were in flight.
    // Keep any real sync errors in the report, but don't attempt a protected build.
    unset($GLOBALS['avtom_settings_cache'][shop_key('avito_online')]);
    if (!empty(setting_raw('avito_online')['hold'])) {
      $out[] = 'feed protected';
      return 'avito: ' . implode(', ', $out) . ($errors ? ', warnings' : '');
    }
    try {
      $feed=avito_feed_build(true);
      $out[] = 'feed ' . $feed['count'];
      $out[] = 'photos ' . avito_photos_prewarm(5);
    } catch (Throwable $e) {
      $errors[] = 'XML / фото: ' . avito_human_error($e);
      avito_log(end($errors), 'error');
      $out[] = 'feed error';
    }
    $s = avito_settings();
    $prof = setting_raw('avito_profile');
    if ($feed && !$errors) {
      try { if ($result = avito_dispatch($feed)) $out[] = $result; }
      catch (Throwable $error) { $errors[] = 'Автозапуск: ' . avito_human_error($error); }
    }
    if ($prof && $feed && !$errors && !empty($s['enabled']) && !avito_profile_manual()) {
      $stale = (($feed !== null && ($prof['rate'] ?? 0) < $feed['count'] + 50) || (bool)$prof['enabled'] !== (bool)$s['enabled'] || (int)$prof['interval'] !== (int)$s['interval']);
      if ($stale) {
        try { avito_profile_connect(false); $out[] = 'profile updated'; }
        catch (Throwable $e) { $errors[] = 'Профиль: ' . avito_human_error($e); avito_log(end($errors), 'error'); }
      }
    }
  } catch (Throwable $e) {
    $errors[] = avito_human_error($e); avito_log('Плановый запуск: ' . end($errors), 'error'); $out[] = 'error';
  } finally {
    try { setting_save('avito_cron_last', ['started'=>$started,'finished'=>now(),'count'=>$feed['count']??null,'errors'=>$errors]); }
    finally { fclose($lock); }
  }
  return 'avito: ' . implode(', ', $out) . ($errors ? ', warnings' : '');
}
