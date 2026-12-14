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
  $s = array_replace(avito_defaults(), (array)(setting_raw('avito') ?: ['no_wb'=>'site']));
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
  $alias = ['кнр' => 'китай', 'рф' => 'россия', 'корея' => 'южнаякорея', 'республикакорея' => 'южнаякорея', 'сша' => 'соединённыештатыамерики'];
  $k = avito_norm($name); $k = $alias[$k] ?? $k;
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

/** Название одной детали, без поисковых хвостов. Совместимость передаётся отдельно. */
function avito_single_product_name(string $raw, array $p = [], bool $stripCars = true): string {
  $raw=html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');
  $raw=strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~isu','',$raw));
  $raw=preg_split('~[\r\n;|#]|(?<!\d),|,(?!\d)|\s+/\s+|\s+(?:подходит\s+для|совместим[а-я]*\s+с|применяемость|аналоги|кросс[- ]?номера|ключевые\s+слова|поисковые\s+запросы|купить|продам|продажа)\b~iu',$raw,2)[0];
  $raw=preg_split('~(?:https?://|www\.|[\w.%+-]+@[\w.-]+\.[\p{L}]+|(?:\+7|8)[\s(.-]*\d{3}[\s).-]*\d{3}[\s.-]*\d{2}[\s.-]*\d{2}|\b(?:whatsapp|telegram|телеграм|ватсап|viber)\b)~iu',$raw,2)[0];
  // Марка из структурной совместимости — граница названия, не источник списка ключей.
  foreach ($stripCars ? ($p['compat'] ?? []) : [] as $c) {
    $make=trim((string)($c['make_name']??$c['make']??''));
    if($make!=='' && preg_match('~\s+'.preg_quote($make,'~').'(?=\s|$)~iu',$raw,$m,PREG_OFFSET_CAPTURE)) $raw=substr($raw,0,$m[0][1]);
  }
  static $makes=null;
  if($makes===null) {
    $names=array_keys(avito_ref('autocatalog')['makes']??[]);
    $names=array_filter(array_merge($names,['Лада','ВАЗ','Тойота','Хендай','Хундай','Киа','Ниссан','Рено','Фольксваген','Шкода','Мерседес','БМВ','Ауди','Форд','Шевроле','Мазда','Митсубиси','Хонда','Опель']),fn($v)=>mb_strlen($v)>=3);
    usort($names,fn($a,$b)=>strlen($b)<=>strlen($a));
    $makes='~(?<![\p{L}\p{N}])(?:'.implode('|',array_map(fn($v)=>preg_quote($v,'~'),$names)).')(?![\p{L}\p{N}])~iu';
  }
  // Убираем сырую применяемость из названия, но не теряем «для двигателя», «для АКПП» и т. п.
  if ($stripCars && preg_match_all($makes, $raw, $matches, PREG_OFFSET_CAPTURE)) {
    foreach($matches[0] as [$make,$offset]) {
      if($offset===0)continue; // марка в начале может быть производителем детали
      $prefix=rtrim(substr($raw,0,$offset));
      // Не вырезаем производителя, если название заканчивается на него. Иначе убираем весь хвост.
      if(trim(substr($raw,$offset+strlen($make)))==='' && !preg_match('~\bдля$~iu',$prefix))continue;
      if(preg_match('~[\p{L}]{3}~u',$prefix)){$raw=$prefix;break;}
    }
  }
  $raw=preg_replace('~\s+для\s*$~iu','',$raw);
  $raw=preg_replace('~^[\s.,:;/–—-]+|[\s.,:;/–—-]+$~u','',preg_replace('~[\s\p{C}]+~u',' ',$raw));
  return mb_strlen($raw)>180?rtrim(mb_substr($raw,0,180),' ,.;:-'):$raw;
}
/** One model from the product card. Generation matching in the Avito directory is separate. */
function avito_product_vehicle(array $p): string {
  $models = [];
  $name = avito_single_product_name((string)($p['name'] ?? ''), [], false);
  foreach ($p['compat'] ?? [] as $car) {
    $make = trim((string)($car['make_name'] ?? ''));
    $model = trim((string)($car['model_name'] ?? ''));
    if ($make === '' || $model === '') continue;
    $label = preg_match('~^' . preg_quote($make, '~') . '\\s~iu', $model) ? $model : $make . ' ' . $model;
    if (!empty($car['inferred']) && empty($car['marketplace_compat']) && !preg_match('~(?<![\\p{L}\\p{N}])' . preg_quote($label, '~') . '(?![\\p{L}\\p{N}])~iu', $name)) continue;
    if (preg_match('~^[\\p{L}\\p{N} .()/-]+$~uD', $label)) $models[avito_norm($label)] = $label;
  }
  if (!$models && empty($p['compat'])) {
    foreach (avito_dated_cars((string)($p['description'] ?? '')) as $car) {
      $label=$car['Make'].' '.$car['Model'];
      $models[avito_norm($label)]=$label;
    }
  }
  return count($models) === 1 ? (string)reset($models) : '';
}

function avito_title_words(string $title, int $limit): string {
  if (mb_strlen($title) <= $limit) return $title;
  $prefix = mb_substr($title, 0, $limit + 1);
  $space = mb_strrpos($prefix, ' ');
  return rtrim($space ? mb_substr($prefix, 0, $space) : mb_substr($title, 0, $limit), ' ,.;:-/(');
}

function avito_title(array $p, array $item): string {
  $custom = trim((string)($item['title'] ?? ''));
  if ($custom !== '') return avito_title_words(avito_single_product_name($custom, [], false), AVITO_TITLE_MAX);

  $name = avito_single_product_name((string)$p['name'], $p);
  $vehicle = avito_product_vehicle($p);
  if ($vehicle === '' && empty($p['compat'])) {
    // With no matching card data, preserve a short descriptive title as entered.
    $full = avito_single_product_name((string)$p['name'], [], false);
    if (mb_strlen($full) <= AVITO_TITLE_MAX) $name = $full;
  }
  $mode = avito_settings()['title_mode'];
  $brand = trim((string)(product_brand($p)['name'] ?? ''));
  $sku = trim((string)($p['sku'] ?? ''));
  $suffix = $vehicle !== '' && !str_contains(avito_norm($name), avito_norm($vehicle)) ? ' ' . $vehicle : '';
  $withModel = $name . $suffix;
  if ($mode === 'name_sku' && $sku !== '' && mb_stripos($withModel, $sku) === false && mb_strlen($withModel . ' ' . $sku) <= AVITO_TITLE_MAX) return $withModel . ' ' . $sku;
  if ($mode === 'brand_name' && $brand !== '' && mb_stripos($withModel, $brand) === false && mb_strlen($brand . ' ' . $withModel) <= AVITO_TITLE_MAX) return $brand . ' ' . $withModel;
  if (mb_strlen($withModel) <= AVITO_TITLE_MAX) return $withModel;

  if ($suffix === '' && $vehicle !== '') {
    $withoutVehicle = preg_replace('~(?<![\p{L}\p{N}])' . preg_quote($vehicle, '~') . '(?![\p{L}\p{N}])~iu', '', $name, 1, $matches);
    if ($matches && trim($withoutVehicle) !== '') {
      $name = trim($withoutVehicle);
      $suffix = ' ' . $vehicle;
    }
  }
  if ($brand !== '') $name = trim(preg_replace('~(?<![\\p{L}\\p{N}])' . preg_quote($brand, '~') . '(?![\\p{L}\\p{N}])~iu', '', $name));
  $name = preg_replace(['~\\bкрышки\\s+багажника\\b~iu', '~\\b(?:газовые|газовый)\\s+(?=упор)~iu', '~\\s+для\\s*$~iu', '~\\s{2,}~u'], ['багажника', '', '', ' '], $name);
  if ($name !== '') $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);

  $budget = AVITO_TITLE_MAX - mb_strlen($suffix);
  if ($budget < 10) return avito_title_words($name, AVITO_TITLE_MAX);
  return avito_title_words($name, $budget) . $suffix;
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
  $k = avito_attr_key($label);
  $n = $k;
  if (preg_match('~(?:альтернатив|аналог|кросс|штрих|баркод|продавц|wb|wildberries|ozon|тнв|okpd|окпд|ean|gtin)~u', $n)) return 0;
  if (preg_match('~(?:[oо][eеэ][mм]|^[oо][eеэ](?:номер|код|артикул|number)?$|^(?:номер|код|артикул)[oо][eеэ]$)~u', $k) || preg_match('~(?:оригинальн.*(?:номер|артикул)|(?:номер|артикул).*оригинал)~u', avito_attr_key($label))) return 1;
  $n = avito_attr_key($label);
  if (preg_match('~^(?:партномер(?:артикулпроизводителя|производителя)?|артикулпроизводителяпартномер|partnumber|manufacturerpartnumber|mpn|(?:номер|артикул|код)(?:детали|запчасти|производителя|изготовителя)|каталожныйномер(?:детали|производителя)?|номерпокаталогу)$~uD', $n)) return 2;
  return 0;
}
/** Нормализуем только известные разделители номера; слова/несколько номеров не склеиваем. */
function avito_oem_values($raw): array {
  if (is_array($raw)) { $out = []; foreach ($raw as $v) foreach (avito_oem_values($v) as $n) $out[$n] = $n; return array_values($out); }
  if (!is_scalar($raw)) return [];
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
function avito_oem_info(array $p, ?array $s = null): array {
  $s ??= avito_settings();
  static $fields = null;
  if ($fields === null) { $fields = []; foreach (attributes_all() as $a) { $kind = avito_oem_kind(attr_name($a)); if ($kind) $fields[$a['code']] = [$kind, attr_name($a)]; } }
  $groups = [1 => [], 2 => []];
  $add = function ($value, string $source, int $kind) use (&$groups) {
    foreach (avito_oem_values($value) as $v) if (!isset($groups[$kind][$v])) $groups[$kind][$v] = $source;
  };
  $add($p['oem'] ?? '', 'OEM в карточке товара', 1);
  foreach ($p['attrs'] ?? [] as $code => $value) if (isset($fields[$code])) $add($value, 'Характеристика: ' . $fields[$code][1], $fields[$code][0]);
  // Источник импортированного номера иногда — строка описания, а не поле products.oem.
  foreach (['description', 'short'] as $field) {
    $plain = html_entity_decode(strip_tags(preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', "\n", (string)($p[$field] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    foreach (preg_split('~\R~u', $plain) ?: [] as $line) {
      if (!preg_match('~^\s*[-*•]?\s*\*{0,2}([^:：=]{2,100})[:：=]\s*(.{1,300})$~u', trim($line), $m)) continue;
      if ($kind = avito_oem_kind(trim($m[1], " *"))) $add($m[2], 'Подписанная строка карточки: ' . trim($m[1], " *"), $kind);
    }
  }
  $local = $groups;
  $groups = [1 => [], 2 => []];
  foreach (avito_product_sources($p) as $source => $facts) foreach ($facts['attributes'] ?? [] as $label => $values) {
    if ($kind = avito_oem_kind($label)) $add($values, 'Данные ' . mp_source_label($source) . ': ' . $label, $kind);
  }
  foreach ([1, 2] as $kind) {
    if ($kind === 1 && avito_oem_values($p['oem'] ?? '')) $groups[$kind] = $local[$kind] + $groups[$kind];
    elseif (!$groups[$kind]) $groups[$kind] = $local[$kind];
  }
  // В исходном наполнении партномер производителя был записан вместе с аналогами.
  // Используем исходник только если SKU, название и бренд совпадают, и только если в текущей карточке нет номера.
  if (!$groups[1] && !$groups[2]) {
    static $seed = null;
    if ($seed === null) {
      $data = json_decode((string)@file_get_contents(dirname(__DIR__) . '/seed/ozon.json'), true);
      $seed = array_column($data['products'] ?? [], null, 'sku');
    }
    $original = $seed[(string)($p['sku'] ?? '')] ?? null;
    $brand = trim((string)(product_brand($p)['name'] ?? ''));
    if ($original && $brand !== '' && avito_norm($brand) === avito_norm((string)$original['brand']) && avito_attr_key((string)$p['name']) === avito_attr_key((string)$original['name'])) {
      $add($original['oem'] ?? '', 'Исходная карточка Ozon: OEM', 1);
      $add($original['partnumber'] ?? '', 'Исходная карточка Ozon: партномер производителя', 2);
    }
  }
  // Старые режимы «Артикул» и «Не передавать» не отключают автоматический поиск.
  // Никакого автоматического подставления складского артикула вместо OEM.
  $candidates = $groups[1] + $groups[2];
  $value = (string)(array_key_first($candidates) ?? '');
  return ['value' => $value, 'original' => (string)(array_key_first($groups[1])??''), 'part' => (string)(array_key_first($groups[2]) ?? ''), 'source' => $value !== '' ? $candidates[$value] : 'Не найден подтверждённый номер', 'candidates' => array_keys($candidates)];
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
  $plain=avito_clean_card_description($raw);
  return ['text'=>$plain['text'],'source'=>'Автоматически: название и проверенные характеристики карточки','removed'=>$plain['removed']];
}
function avito_description_cta(array $s): string {
  $method=$s['contact_method']??'';
  return match ($method) {
    'По телефону' => 'Нужна помощь с подбором? Позвоните через Авито — уточним совместимость, наличие и комплектацию.',
    'В сообщениях' => 'Нужна помощь с подбором? Напишите нам в сообщения Авито — уточним совместимость, наличие и комплектацию.',
    default => 'Нужна помощь с подбором? Напишите нам в сообщения Авито или позвоните — уточним совместимость, наличие и комплектацию.',
  };
}
/** Единый автоматический генератор из проверенных фактов для всех разделов. */
function avito_description(array $p, string $brand, string $oem, string $title = '', ?array $s = null): string {
  // Never reuse free-form marketplace copy: unlabelled search lists cannot be reliably filtered.
  return avito_description_fallback($p,$brand,$oem,$title,$s);
}
/** Формирует предметное описание без копирования свободного текста. */
function avito_description_fallback(array $p, string $brand, string $oem, string $title = '', ?array $s = null): string {
  $s ??= avito_settings();
  $name=avito_single_product_name((string)($p['name']??''),$p);
  if($name==='') $name=avito_single_product_name($title,$p);
  $lines=[$name!==''?$name:'Автозапчасть'];
  $brand=avito_fact_text($brand,80);
  if($brand!=='' && mb_stripos($name,$brand)===false && !preg_match('~[;|#@]~u',$brand)) $lines[]='Производитель: '.$brand.'.';
  if (($s['condition'] ?? '') === 'Новое') $lines[]='Состояние: новое.';
  elseif (($s['condition'] ?? '') === 'Б/у') $lines[]='Состояние: б/у.';
  $vehicle = avito_product_vehicle($p);
  if ($vehicle !== '') $lines[] = 'Совместимость по карточке: ' . $vehicle . '.';
  $tech = [];
  static $technical = null;
  if ($technical === null) {
    $technical = [];
    $patterns = [
      'Длина' => '~^(?:длина(?:упора|изделия|детали)?)(?:мм|см)?$~uD', 'Ход штока' => '~^ходштока(?:мм|см)?$~uD',
      'Усилие' => '~^(?:усилие|сила|выталкивающаясила|усилиевыталкивания|подъемнаясила)(?:н|n)?$~uD',
      'Диаметр корпуса' => '~^диаметркорпуса(?:мм|см)?$~uD', 'Диаметр штока' => '~^диаметрштока(?:мм|см)?$~uD',
      'Диаметр' => '~^диаметр(?:мм|см)?$~uD', 'Наружный диаметр' => '~^(?:наружныйдиаметр|внешнийдиаметр)(?:мм|см)?$~uD', 'Внутренний диаметр' => '~^внутреннийдиаметр(?:мм|см)?$~uD',
      'Ширина' => '~^ширина(?:изделия|детали)?(?:мм|см)?$~uD', 'Высота' => '~^высота(?:изделия|детали)?(?:мм|см)?$~uD',
      'Объём' => '~^объем(?:бачка|изделия)?(?:л|мл)?$~uD', 'Количество в комплекте' => '~^количество(?:в(?:комплекте|упаковке|наборе))?(?:шт)?$~uD',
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
      'Материал' => '~^материал(?:изделия|товара)?$~uD', 'Сторона установки' => '~^(?:сторонаустановки|сторона|расположение|местоустановки)$~uD',
    ];
    foreach (attributes_all() as $a) {
      $k = avito_attr_key(attr_name($a));
      foreach ($patterns as $label => $re) if (preg_match($re, $k)) {
        $unit=(string)($a['unit']??'');
        if($unit==='' && preg_match('~(?:[\s,(/]|^)(мм|см|мл|л|Н|N|шт\.?|дюйм(?:ов|а)?)[)]?\s*$~iu',attr_name($a),$m))$unit=$m[1];
        $technical[$a['code']]=[$label,$unit];break;
      }
    }
  }
  foreach ($p['attrs'] ?? [] as $code => $value) {
    if (!isset($technical[$code]) || !is_scalar($value)) continue;
    [$label, $unit] = $technical[$code]; $v = trim((string)$value);
    if (isset($tech[$label])) continue;
    if ($label === 'Материал') { if (!preg_match('~^(?:сталь|нержавеющая сталь|алюминий|металл|пластик|резина|силикон|латунь|чугун|полимер|полиуретан|полипропилен|абс-пластик|ABS-пластик)$~iuD', $v)) continue; }
    elseif ($label === 'Тип тормозного диска') { if (!preg_match('~^(?:вентилируемый|невентилируемый|перфорированный|сплошной)$~iuD',$v)) continue; }
    elseif ($label === 'Сторона установки') { if (!preg_match('~^(?:лев[а-я]+|прав[а-я]+|передн[а-я]+|задн[а-я]+|слева|справа|спереди|сзади)(?:\s+(?:лев[а-я]+|прав[а-я]+|передн[а-я]+|задн[а-я]+))?$~iuD', $v)) continue; }
    else {
      if (!preg_match('~^(-?\d{1,7}(?:[.,]\d{1,3})?)\s*(мм|см|м|л|мл|н|N|шт\.?|дюйм(?:ов|а)?|\")?$~iuD', $v, $m)) continue;
      if ($label!=='Вылет' && (float)str_replace(',', '.', $m[1]) <= 0) continue;
      $unit = $m[2] ?? $unit;
      if ($unit !== '' && !preg_match('~^(?:мм|см|м|л|мл|н|N|шт\.?|дюйм(?:ов|а)?|\")$~iuD', $unit)) continue;
      $v = $m[1] . ($unit !== '' ? ' ' . $unit : '');
    }
    $tech[$label] = $v;
  }
  // Комплектность берём из отдельного поля карточки, только явно заданное количество.
  if (preg_match('~^\s*(\d{1,4})\s*(?:шт\.?|штук[аи]?)\s*$~iuD', (string)($p['kit'] ?? ''), $m)) $tech['Количество в комплекте'] = $m[1] . ' шт.';
  // Extract only strictly formatted dimensions/force/quantity from admin text if missing in attributes.
  $plain=html_entity_decode(strip_tags(preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu',"\n",(string)($p['description']??''))),ENT_QUOTES|ENT_HTML5,'UTF-8');
  foreach(preg_split('~\R~u',$plain)?:[] as $line) {
    if(!preg_match('~^\s*[-•*]?\s*(Длина|Ход штока|Усилие|Диаметр корпуса|Диаметр штока|Диаметр|Ширина|Высота|Объ[её]м|Количество в комплекте|Толщина диска|Минимальная толщина|Наружный диаметр диска|Диаметр центрирования|Высота диска|Диаметр расположения отверстий|Количество отверстий)\s*[:=]\s*(\d{1,7}(?:[.,]\d{1,3})?\s*(?:мм|см|мл|л|Н|N|шт\.?))\s*$~iuD',$line,$m))continue;
    if((float)str_replace(',','.',$m[2])<=0)continue;
    foreach(['Длина','Ход штока','Усилие','Диаметр корпуса','Диаметр штока','Диаметр','Ширина','Высота','Объём','Количество в комплекте','Толщина диска','Минимальная толщина','Наружный диаметр диска','Диаметр центрирования','Высота диска','Диаметр расположения отверстий','Количество отверстий'] as $label) if(avito_attr_key($label)===avito_attr_key($m[1])&&!isset($tech[$label]))$tech[$label]=trim($m[2]);
  }
  if ($tech) { $lines[] = ''; $lines[] = 'Характеристики:'; foreach ($tech as $label => $v) $lines[] = '• ' . $label . ': ' . $v; }
  $lines[] = '';
  $lines[] = match ($s['contact_method'] ?? '') {
    'По телефону' => 'Если нужно уточнить параметры или комплектацию, позвоните через Авито.',
    'В сообщениях' => 'Если нужно уточнить параметры или комплектацию, напишите в сообщения Авито.',
    default => 'Напишите в сообщения Авито или позвоните, если нужно уточнить параметры и комплектацию детали.',
  };
  return implode("\n", $lines);
}

/** Товарные коды хранятся строками, включая ведущие нули. */
function avito_code_value(string $kind, string $raw): string {
  $value = trim(preg_split('~\s+[—–-]\s+~u', trim($raw), 2)[0]);
  if ($kind === 'TNVED') {
    $value = preg_replace('~[\s\x{00A0}]+~u', '', $value);
    return preg_match('~^[0-9]{10}$~D', $value) ? $value : '';
  }
  if (mb_strtolower($value) === 'не требуется') return 'Не требуется';
  if (preg_match('~^[0-9]{9}$~D', $value)) $value = substr($value, 0, 2) . '.' . substr($value, 2, 2) . '.' . substr($value, 4, 2) . '.' . substr($value, 6);
  return preg_match('~^[0-9]{2}\.[0-9]{2}\.[0-9]{2}\.[0-9]{3}$~D', $value) ? $value : '';
}

function avito_code_pair(string $tnved, string $okpd2): array {
  if (trim($tnved) === '' && trim($okpd2) === '') return [];
  $tnved = avito_code_value('TNVED', $tnved);
  $okpd2 = avito_code_value('OKPD2', $okpd2);
  if ($tnved === '') throw new DomainException('ТН ВЭД: нужен один код из 10 цифр.');
  if ($okpd2 === '') throw new DomainException('ОКПД 2: укажите код из классификатора или «Не требуется», если это разрешено Авито для данного ТН ВЭД.');
  return ['TNVED' => $tnved, 'OKPD2' => $okpd2];
}

function avito_product_sources(array $product): array {
  if (isset($product['_mp_sources'])) return $product['_mp_sources'];
  $id = (int)($product['id'] ?? 0);
  return $id ? (mp_product_sources([$id])[$id] ?? []) : [];
}
function avito_codes(array $p): array {
  $saved = (array)(setting_raw('avito_product_codes') ?: []);
  $manual = $saved[(int)$p['id']] ?? null;
  if (is_array($manual) && ($manual['sku'] ?? null) === (string)$p['sku']) {
    try {
      $pair = avito_code_pair((string)($manual['TNVED'] ?? ''), (string)($manual['OKPD2'] ?? ''));
      if ($pair) return ['values' => $pair, 'pair' => $pair, 'source' => 'Подтверждено в админке', 'conflicts' => []];
    } catch (DomainException $ignored) {}
  }

  $legacy = product_trade_code_values($p['attrs'] ?? []);
  $labels = mp_labelled_product_fields((string)($p['description'] ?? '') . "\n" . (string)($p['short'] ?? ''));
  $legacyFacts = mp_product_facts($labels);
  $catalog = [
    'TNVED' => isset($legacy['trade-tnved']) ? [$legacy['trade-tnved']] : $legacyFacts['codes']['TNVED'],
    'OKPD2' => isset($legacy['trade-okpd2']) ? [$legacy['trade-okpd2']] : $legacyFacts['codes']['OKPD2'],
  ];
  $candidates = ['TNVED' => [], 'OKPD2' => []];
  foreach (avito_product_sources($p) as $market => $facts) {
    foreach ($candidates as $kind => $_) foreach ($facts['codes'][$kind] ?? [] as $raw) {
      if ($value = avito_code_value($kind, (string)$raw)) $candidates[$kind][$value][] = $market;
    }
  }
  $values = [];
  $conflicts = [];
  $origins = [];
  foreach ($candidates as $kind => $codes) {
    if (!$codes) foreach ($catalog[$kind] as $raw) {
      if ($value = avito_code_value($kind, (string)$raw)) $codes[$value][] = 'Каталог';
    }
    if (count($codes) > 1) $conflicts[$kind] = $codes;
    if (count($codes) === 1) {
      $value = array_key_first($codes);
      $values[$kind] = (string)$value;
      $origins[$kind] = $codes[$value];
    }
  }
  $pair = count($values) === 2 ? $values : [];
  $source = $conflicts ? 'Источники расходятся. Сверьте коды с документами товара.' :
    ($pair ? 'Данные площадок и карточки товара' : ($values ? 'Найден один код' : 'Коды пока не получены'));
  return ['values' => $values, 'pair' => $pair, 'source' => $source, 'conflicts' => $conflicts, 'origins' => $origins];
}

/** Разрешительные документы: только явно указанные сведения. */
function avito_documents(array $p): array {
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
  $blocked = $approved = [];
  foreach (avito_product_sources($p) as $facts) foreach ($facts['documents'] ?? [] as $document) {
    $kind = $document['kind'] ?? '';
    $number = (string)($document['number'] ?? '');
    $key = cert_number_key($number);
    if ($key && str_starts_with($document['status'] ?? '', 'wb:')) $blocked[$key] = true;
    if (!isset($lists[$kind]) || $key === '') continue;
    $expires = trim((string)($document['expires'] ?? ''));
    $expiry = $expires !== '' ? strtotime($expires) : null;
    $status = mb_strtolower(trim((string)($document['status'] ?? '')));
    $start = trim((string)($document['starts'] ?? ''));
    if (($start !== '' && (strtotime($start) === false || strtotime($start)>time())) ||
        !in_array($status, ['', 'listed', 'approved'], true) ||
        ($expires !== '' && ($expiry === false || $expiry < strtotime('today')))) {
      $blocked[$key] = true;
      continue;
    }
    if ($status === 'approved') $approved[$key] = true;
    $lists[$kind][] = $number;
  }
  $blocked = array_diff_key($blocked, $approved);
  foreach ($lists as $tag => $values) {
    $valid = [];
    foreach ($values as $number) {
      $key = cert_number_key($number);
      if (isset($valid[$key]) || isset($blocked[$key]) || mb_strlen($number) < 5
          || !preg_match('~\d~u', $number) || preg_match('~https?://|<|>|^(?:нет|не требуется|не указан|n/a|none|0+)(?:\s|$)~iu', $number)) continue;
      $valid[$key] = $number;
    }
    $value = implode(', ', $valid);
    if ($value !== '' && mb_strlen($value) <= 500) $out[$tag] = $value;
  }
  return $out;
}
function avito_documents_context(array $p, array $category, array $fields, array $documents, array $codes): string {
  $tags = avito_schema_document_tags($fields);
  if (!in_array('NoDocuments', $tags, true)) return '';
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
  return hash('sha256', serialize([
    $p['id'], $p['sku'], $p['name'], $p['category_id'], $category['leaf'], $category['choose'] ?? [],
    $category['field_fixed'] ?? [], $category['field_map'] ?? [], $documents, $codes, $marking, $relevant,
  ]));
}

function avito_documents_confirmed(int $id, string $context): bool {
  $record = setting_raw('avito_no_documents')[$id] ?? [];
  return $context !== '' && !empty($record['confirmed']) && ($record['context'] ?? '') === $context;
}

function avito_save_documents_confirmation(array $ids, int $owner, bool $confirmed, string|array|null $expectedContext = null): int {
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
  $results=[];
  foreach ($dep['pairs']??[] as $pair) {
    $v=$ad[$pair['source_field_tag']??'']??null;
    if (is_array($v)) {
      $results[] = match ($pair['clause'] ?? '') {
        'empty' => !$v,
        'filled' => (bool)$v,
        'value' => !array_diff($v, array_map('strval', $pair['values'] ?? [])),
        default => null,
      };
      continue;
    }
    $results[]=match($pair['clause']??'') {'filled'=>$v!==null&&$v!=='','empty'=>$v===null||$v==='','value'=>in_array((string)$v,array_map('strval',$pair['values']??[]),true),default=>null};
  }
  if (!$results || in_array(null,$results,true)) return null;
  return ($dep['clause']??'and')==='or' ? in_array(true,$results,true) : !in_array(false,$results,true);
}
function avito_schema_rules_for_payload(array $rules, array $types, array $ad): ?array {
  $matches = [];
  foreach ($rules as $rule) {
    if (!in_array($rule['field_type'] ?? '', $types, true)) continue;
    $required = !empty($rule['required']);
    foreach ($rule['dependencies'] ?? [] as $dependency) {
      $match = avito_schema_dependency_matches($dependency, $ad);
      if ($match === null) continue 2;
      switch ($dependency['action'] ?? '') {
        case 'visible': if (!$match) continue 3; break;
        case 'hidden': if ($match) continue 3; break;
        case 'required': if ($match) $required = true; break;
        default: continue 3;
      }
    }
    $matches[] = $rule + ['_required' => $required];
  }
  return count($matches) === 1 ? $matches[0] : null;
}

function avito_schema_active_rule(array $field, array $ad): ?array {
  return avito_schema_scalar_rule($field) ?
    avito_schema_rules_for_payload($field['content'] ?? [], ['input', 'select'], $ad) : null;
}

function avito_schema_checkbox_options(array $field, array $ad): ?array {
  if (array_column((array)($field['children'] ?? []), 'tag') !== ['Option']) return null;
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
    foreach ($field['content'] ?? [] as $rule) {
      $conditional = false;
      foreach ($rule['dependencies'] ?? [] as $dep) {
        $matches = avito_schema_dependency_matches($dep, $ad);
        if (($dep['action'] ?? '') === 'required' && $matches !== false) $conditional = true;
        if ((($dep['action'] ?? '') === 'visible' && $matches === false) || (($dep['action'] ?? '') === 'hidden' && $matches === true)) continue 2;
      }
      $required = $required || !empty($rule['required']) || $conditional;
    }
    if ($required && empty($ad[$tag])) $problems[] = 'API: обязательное составное поле «' . ($field['label'] ?? $tag) . '» не заполнено.';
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
  $numbers=[];$originals=[];
  foreach($fields as $f) {
    if(!avito_schema_scalar_rule($f))continue;
    $key=$f['_label_key']??avito_attr_key((string)($f['label']??''));
    if(in_array($key,['номер','номердетали','номерзапчасти','артикул','артикулпродавца'],true))$numbers[]=$f['tag'];
    if(in_array($key,['номероригинала','оригинальныйномер','оригинальныйномердетали','номероригинальнойдетали','номероригинальнойзапчасти','oemномероригинала','номероригиналаoem'],true))$originals[]=$f['tag'];
  }
  return ['number'=>count($numbers)===1?$numbers[0]:null,'original'=>count($originals)===1?$originals[0]:null];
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
  if (count($allowed) > 64) {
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
  $validate = static function ($value): ?string {
    $value = is_scalar($value) ? trim((string)$value) : '';
    return preg_match('~^[\p{L}\p{N}][\p{L}\p{N} ()._+/-]{4,499}$~uD', $value)
      && preg_match('~[0-9]~', $value) ? $value : null;
  };
  $manual = avito_attr_code($p, 'compliance-marking') ?? avito_attr($p, [$label]);
  if ($manual !== null && $manual !== '') return $validate($manual);
  $candidates = [];
  foreach (avito_product_sources($p) as $facts) foreach ($facts['attributes'] ?? [] as $name => $raw) {
    if (mp_regulatory_kind($name) !== 'Marking' && avito_attr_key($name) !== avito_attr_key($label)) continue;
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

function avito_schema_apply(array $p, array $cat, array $fields, array $ad, array $numbersFromProduct, array $codes, array $documents, bool $confirmed): array {
  $warnings=[];$problems=[];$numbers=avito_schema_number_tags($fields);
  $hasPair=$numbers['number']!==null&&$numbers['original']!==null&&$numbers['number']!==$numbers['original'];
  if($hasPair && !in_array('OEM',[$numbers['number'],$numbers['original']],true) && !in_array('OEM',array_column($fields,'tag'),true))unset($ad['OEM']);
  $xmlTags = [];
  foreach ($fields as $field) {
    if (!empty($field['tag']) && (empty($field['feed_format']) || in_array('xml', array_map('strtolower', (array)$field['feed_format']), true))) $xmlTags[$field['tag']] = true;
  }
  $coreTags = array_fill_keys(['Id', 'Address', 'Category', 'Title', 'Description', 'Price', 'Images'], true);
  $ad = array_intersect_key($ad, $xmlTags + $coreTags);
  $classification = avito_schema_classification_tags($fields);
  $documentTags = avito_schema_document_tags($fields);
  $presets = $ad;
  $sourceAttributes = [];
  foreach (avito_product_sources($p) as $facts) foreach ($facts['attributes'] ?? [] as $name => $values) {
    $key = avito_attr_key($name);
    foreach ($values as $value) $sourceAttributes[$key][$value] = (string)$value;
  }

  // Resolve dependency chains until the payload stabilizes, then report problems once.
  $diagnostics = false;
  $maxPasses = min(16, count($fields) + 1);
  for ($pass = 0; $pass <= $maxPasses + 1; $pass++) {
    $previous = $ad;
    foreach ($fields as $f) {
      $tag=(string)($f['tag']??'');$label=(string)($f['label']??$tag);$rule=avito_schema_active_rule($f,$ad);
      if ($tag === 'Images' && !empty($presets['Images'])) continue;
      if (!$rule) {
        if (isset($coreTags[$tag])) continue;
        if (isset($xmlTags[$tag]) && array_column((array)($f['children'] ?? []), 'tag') === ['Option']) {
          $options = avito_schema_checkbox_options($f, $ad);
          $values = [];
          if ($options && ($documentTags[$tag] ?? '') === 'NoDocuments') {
            $option = $confirmed ? avito_document_confirmation_value($options) : null;
            if ($option !== null) $values = [$option];
          } elseif ($options) {
            $values = avito_schema_checkbox_value($p, $cat, $f, $options, $presets[$tag] ?? null);
          }
          if ($values) $ad[$tag] = $values;
          else unset($ad[$tag]);
        } elseif (avito_schema_scalar_rule($f) || ($documentTags[$tag] ?? '') === 'NoDocuments') unset($ad[$tag]);
        continue;
      }
      $key=$f['_label_key']??avito_attr_key($label);$mapping=$cat['field_map'][$tag]??'';
      $value=null;
      if (isset($classification[$tag])) {
        $value = $codes[$classification[$tag]] ?? '';
        if ($value === '') unset($ad[$tag]);
      } elseif ($tag === $numbers['number'] && $tag !== $numbers['original']) {
        // The listing's «Номер» is the seller's catalogue article.
        $value = trim((string)$p['sku']);
        if ($value === '') unset($ad[$tag]);
      } elseif ($tag === $numbers['original']) { $value = $numbersFromProduct['original']; if ($value === '') unset($ad[$tag]); }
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
      } elseif (!isset($ad[$tag])) {
        $value=$mapping!=='' ? avito_attr_code($p,$mapping) : avito_attr($p,array_merge([$label],avito_schema_attr_aliases($tag)));
        if (($value === null || $value === '') && $mapping === '') {
          $value = avito_indexed_attribute($sourceAttributes, $label, $tag, (string)($rule['name_in_catalog'] ?? ''), ...avito_schema_attr_aliases($tag));
        }
        if (($value===null||$value==='') && isset($cat['field_fixed'][$tag])) $value=$cat['field_fixed'][$tag];
      }
      if ($value===null && isset($ad[$tag]) && is_scalar($ad[$tag])) $value=$ad[$tag];
      if ($value!==null && is_scalar($value) && trim((string)$value)!=='') {
        $v=trim((string)$value);
        if(in_array($tag,['RimDiameter','RimWidth','RimBoltsDiameter','RimBoltsCount','RimBoltsNumber','RimOffset','RimCenterBore','RimDIA','TireSectionWidth','TireAspectRatio'],true) && preg_match('~^(-?\d+(?:[.,]\d+)?)\s*(?:мм|дюйм(?:ов|а)?|шт\.?|%)?$~iuD',$v,$m)) $v=str_replace(',','.',$m[1]);
        $allowed=$rule['_allowed']??array_fill_keys(array_map('strval',array_column((array)($rule['values']??[]),'value')),true);
        if (($classification[$tag] ?? '') === 'OKPD2' && $v === 'Не требуется' && !isset($allowed[$v])) {
          unset($ad[$tag]);
          if ($diagnostics) {
            if (!empty($rule['_required'])) $problems[] = 'Авито не подтвердил исключение «Не требуется» для ОКПД 2. Укажите код.';
            else $warnings[] = 'Значение «Не требуется» для ОКПД 2 отсутствует в схеме Авито.';
          }
          continue;
        }
        if ($allowed && !isset($classification[$tag]) && !isset($documentTags[$tag])) $v = avito_schema_option($v, $allowed) ?? $v;
        $type=$rule['data_type']??'string';$range=$rule['values_range']??[];$n=$type==='string'?mb_strlen($v):(float)$v;
        $error=($allowed && !isset($allowed[$v])) || ($type==='integer'&&!preg_match('~^-?\d+$~D',$v)) || (in_array($type,['float','number','decimal'],true)&&!is_numeric($v)) || (isset($range['min'])&&$n<$range['min']) || (isset($range['max'])&&$n>$range['max']);
        if ($error) {
          unset($ad[$tag]);
          if ($diagnostics) {
            if ($rule['_required']) $problems[] = 'API: проверьте значение «' . $label . '»';
            else $warnings[] = 'API: проверьте значение «' . $label . '»';
          }
        } else $ad[$tag] = $v;
      }
      if ($diagnostics && !empty($rule['_required']) && (!isset($ad[$tag]) || $ad[$tag] === '')) {
        $problems[] = ($documentTags[$tag] ?? '') === 'NoDocuments'
          ? 'Авито требует отметку о документах. Проверьте требования и подтвердите сведения в предпросмотре.'
          : 'API: обязательное поле «' . $label . '» не заполнено';
      }
    }
    if ($diagnostics) break;
    $diagnostics = $ad === $previous || $pass === $maxPasses;
  }
  // A scalar field whose XML rule is inactive must not survive from the default payload.
  foreach ($fields as $field) if (!isset($coreTags[$field['tag'] ?? '']) && avito_schema_scalar_rule($field) && !avito_schema_active_rule($field, $ad)) unset($ad[$field['tag']]);
  foreach (['Title'=>'Заголовок','Description'=>'Описание','Images'=>'Фотографии'] as $tag=>$label) {
    if (!empty($presets[$tag]) && empty($ad[$tag])) $problems[]='Проверьте поле «'.$label.'» после применения схемы Авито.';
  }
  $problems = array_merge($problems, avito_schema_nested_problems($fields, $ad));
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
    $key=avito_attr_key($label);if(isset($seen[$key])||mb_stripos($description,$label.':')!==false)continue;
    $seen[$key]=true;$facts[]='• '.$label.': '.$v;
    if(count($facts)>=12)break;
  }
  if(!$facts)return $description;
  $at=strrpos($description,"\n\n");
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
  $text=html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~iu',"\n",$description)),ENT_QUOTES|ENT_HTML5,'UTF-8');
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
  $sources=$p['_mp_sources']??[];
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
    $dated=avito_dated_cars((string)($p['description'] ?? ''));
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
  $notes = json_decode((string)($item['messages'] ?? '[]'), true) ?: [];
  $required = [];
  foreach ($notes as $note) {
    if (!in_array($note['type'] ?? '', ['warning', 'alarm', 'error'], true)) continue;
    $text = ($note['title'] ?? '') . ' ' . ($note['text'] ?? '');
    if (!preg_match('~добавьте|заполните|укажите|отсутствует|не указан|не заполнен~iu', $text)) continue;
    if (preg_match('~тн[\s.-]*вэд|tnved~iu', $text)) $required['TNVED'] = 'ТН ВЭД ЕАЭС';
    if (preg_match('~окпд|okpd2~iu', $text)) $required['OKPD2'] = 'ОКПД 2';
    if (preg_match('~добавьте\s+коды\s+товара~iu', $text)) {
      $required += ['TNVED' => 'ТН ВЭД ЕАЭС', 'OKPD2' => 'ОКПД 2'];
    }
  }
  return $required;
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
  if (trim($s['address']) === '') $problems[] = 'Не указан адрес в настройках';
  $title = avito_title($p, $item);
  if ($title === '') $problems[] = 'Пустое название';
  elseif (!$item['title'] && mb_strlen(trim($p['name'])) > AVITO_TITLE_MAX) $warnings[] = 'Название сокращено до 50 знаков';
  $brandName = trim((string)(product_brand($p)['name'] ?? ''));
  if ($brandName === '') $brandName = trim((string)(avito_attr($p, ['Бренд', 'Производитель', 'Торговая марка']) ?? ''));
  $brand = avito_brand($brandName);
  $spare = !$leaf || (($leaf['fixed']['GoodsType']??$cat['choose']['GoodsType']??'')==='Запчасти');
  $schema = $leaf ? avito_schema_fields((string)$leaf['slug']) : [];
  if (!$schema && $spare && $s['condition'] === 'Новое') {
    if ($brandName === '') $problems[] = 'Нет бренда (Авито требует производителя для новых запчастей)';
    elseif ($brand === '') $problems[] = 'Бренда «' . $brandName . '» нет в справочнике Авито — сопоставьте его в настройках';
  }
  $oemInfo = avito_oem_info($p, $s); $oem = $oemInfo['value'];
  $ad = [
    'Id' => (string)$item['ad_id'],
    'Address' => $s['address'],
    'Title' => $title,
    'Description' => avito_description($p, $brand, $oem, $title, $s),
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
  if (in_array($s['contact_method'], ['По телефону', 'По телефону и в сообщениях'], true) && !preg_match('~^(?:7|8)[0-9]{10}$~D', preg_replace('~\D~', '', (string)$s['phone']))) $problems[] = 'Проверьте телефон в настройках Авито: требуется действительный номер для звонков';
  if (!in_array($s['contact_method'], ['По телефону', 'В сообщениях', 'По телефону и в сообщениях'], true)) $problems[] = 'Проверьте способ связи в настройках Авито';
  if ($s['manager'] !== '') $ad['ManagerName'] = $s['manager'];
  if ($s['contact_method'] !== '') $ad['ContactMethod'] = $s['contact_method'];
  if ($brand !== '') $ad['Brand'] = $brand;
  // Не определяем оригинальность по бренду или наличию OEM. Только явно заданная характеристика.
  $originality = mb_strtolower(trim((string)(avito_attr($p, ['Оригинальность', 'Тип запчасти', 'Происхождение запчасти', 'Originality']) ?? '')));
  if ($leaf && in_array('Originality', $leaf['optional'] ?? [], true)) {
    $ov = match ($originality) { 'оригинал', 'оригинальная запчасть' => 'Оригинал', 'аналог', 'неоригинал', 'неоригинальная запчасть' => 'Аналог', default => '' };
    if ($ov !== '') $ad['Originality'] = $ov;
    else $warnings[] = 'Оригинальность не указана явно в характеристиках; не подставляется наугад';
  }
  if ($oem !== '' && ($spare || in_array('OEM',$leaf['optional']??[],true))) $ad['OEM'] = $oem;
  elseif (!$schema && $spare && $s['condition'] === 'Новое') $problems[] = 'Нет подтверждённого номера детали OEM / артикула производителя. Заполните номер в карточке товара; складской артикул не подставляется автоматически';
  $codes = avito_codes($p);
  foreach ($codes['pair'] as $tag => $v) $ad[$tag] = $v;
  $documents = avito_documents($p);
  foreach ($documents as $tag => $v) $ad[$tag] = $v;
  $context = $schema ? avito_documents_context($p, $cat, $schema, $documents, [$codes['values'], $codes['conflicts']]) : '';
  $confirmed = avito_documents_confirmed((int)$p['id'], $context);
  if (!$documents && !$confirmed) $warnings[] = 'Разрешительные документы не найдены. Проверьте требования к товару.';
  if (!$confirmed && !empty(setting_raw('avito_no_documents')[$p['id']])) {
    $warnings[] = 'Подтвердите заново, какие документы не требуются. Предыдущая отметка устарела.';
  }
  $avail = $s['availability'];
  if ($avail === 'auto') $avail = ($p['stock'] ?? '') === 'in' ? 'В наличии' : 'Под заказ';
  if (in_array($avail, ['В наличии', 'Под заказ'], true)) $ad['Availability'] = $avail;
  $country = $s['country_attr'] !== '' ? avito_country((string)avito_attr_code($p, $s['country_attr'])) : '';
  if ($country === '') $country = avito_country((string)(avito_attr($p, ['Страна производства', 'Страна-изготовитель', 'Страна происхождения', 'Страна изготовления', 'Страна производитель', 'Страна']) ?? ''));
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
  if ($descInfo['removed']) $warnings[] = 'В исходном тексте найдены рискованные фрагменты. Описание для Авито собрано из характеристик.';
  if (mb_strlen((string)$ad['Description']) > AVITO_DESC_MAX || trim((string)$ad['Description']) === '') $problems[] = 'Некорректная длина описания';
  if (count(array_intersect(['WeightForDelivery','LengthForDelivery','HeightForDelivery','WidthForDelivery'], array_keys($ad))) < 4) $warnings[] = 'Не все параметры упаковки заполнены';
  if ($s['cars'] && $supportsCars && !$cars && !empty($p['compat'])) $warnings[] = 'Совместимость не подтверждена справочником Авито (модель / поколение)';
  if ($fields = $schema) {
    $extra = avito_schema_apply($p, $cat, $fields, $ad, $oemInfo, $codes['values'], $documents, $confirmed);
    $ad=$extra['ad'];
    if ($confirmed && !array_intersect_key($ad, array_flip(array_keys(array_filter(avito_schema_document_tags($schema), static fn($kind) => $kind === 'NoDocuments'))))) {
      $warnings[] = 'Отметка сохранена. По текущей схеме Авито поле недоступно для этой карточки.';
    }
    $warnings=array_merge($warnings,$extra['warnings']);$problems=array_merge($problems,$extra['problems']);
    if(isset($ad['Description']))$ad['Description']=avito_schema_description_facts((string)$ad['Description'],$ad,$fields);
  } else {
    $warnings[] = 'Актуальные поля категории не получены из API. Обновите их в «Авито → Категории»; используется встроенный справочник.';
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
    foreach (array_diff_key(avito_report_required_codes($item), $sentCodes) as $label) {
      $problems[] = 'По отчёту Авито требуется «' . $label . '», но этого значения нет в XML. Проверьте код и поля категории.';
    }
  }
  return ['ad' => $ad, 'problems' => array_values(array_unique($problems)), 'warnings' => array_values(array_unique($warnings)), 'oem_info' => $oemInfo, 'schema_missing' => !$schema, 'document_context' => $context, 'document_tags' => array_keys(array_filter(avito_schema_document_tags($schema), static fn($kind) => $kind === 'NoDocuments'))];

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
  return hash('sha256',serialize([$p,$price,$rule,$codes,$docs,$item['ad_id'],$item['title'],$item['messages']??'',avito_has_previous_listing($item)]));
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
function avito_catalog(?array $only = null, bool $refresh = false, bool $viewCache = false): array {
  if ($refresh) avito_catalog_reset();
  if ($only === null && isset($GLOBALS['avito_memo']['catalog'])) return $GLOBALS['avito_memo']['catalog'];
  if ($only !== null && isset($GLOBALS['avito_memo']['catalog'])) return array_intersect_key($GLOBALS['avito_memo']['catalog'], array_flip($only));
  $s = avito_settings();
  @ini_set('memory_limit', '512M');
  $progress = $GLOBALS['avito_progress'] ?? null;
  if ($progress) $progress('Читаем карточки и цены');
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
  $docsMap=$cacheEnabled?(array)(setting_raw('avito_no_documents')?:[]):[];
  $out = [];
  $sources = mp_product_sources(array_keys($products));
  $fingerprints=function_exists('gallery_fingerprints_for_products')?gallery_fingerprints_for_products($products):null;
  $processed=0;
  foreach ($products as $id => $p) {
    if ($progress && $processed%16===0) $progress('Проверяем карточки', $processed, count($products));
    $processed++;
    $p['_mp_sources'] = $sources[$id] ?? [];
    if($fingerprints!==null) $p['_avito_gallery']=product_gallery_unique($p['photos'],$fingerprints);
    $p['published'] = isset($published[$id]) ? 1 : 0; // скрытая категория = скрытый товар
    $item = $items[$id];
    $price = avito_price($p, $item, $rules[(int)$p['category_id']] ?? null, $s, $snap, $manual[$id] ?? []);
    $reason = avito_scope_reason($p, $item, $rules, $s);
    $baseReason=avito_scope_reason($p, array_replace($item,['excluded'=>0,'test'=>1]),$rules,$s);
    if ($baseReason==='' && (int)$s['min_price']>0 && $price['price']!==null && $price['price']<(int)$s['min_price']) $baseReason='Цена ниже минимальной';
    if ($reason === '' && (int)$s['min_price'] > 0 && $price['price'] !== null && $price['price'] < (int)$s['min_price']) $reason = 'Цена ниже минимальной для Авито (' . (int)$s['min_price'] . ' ₽)';
    if ($cacheEnabled) {
      $key=avito_view_key($p,$item,$price,$rules[(int)$p['category_id']]??null,$codesMap[$id]??null,$docsMap[$id]??null);
      if (($old[$id]['key']??'')===$key && isset($old[$id]['built']['ad'],$old[$id]['built']['oem_info'])) $built=$old[$id]['built'];
      else { $built=avito_build_ad($p,$item,$s,$rules,$leaves,$price); $miss++; }
      $next[$id]=['key'=>$key,'built'=>$built];
    } else $built = avito_build_ad($p, $item, $s, $rules, $leaves, $price);
    $out[$id] = ['p' => $p, 'item' => $item, 'price' => $price, 'reason' => $reason, 'base_reason'=>$baseReason, 'ad' => $built['ad'], 'problems' => $built['problems'], 'warnings' => $built['warnings'],
      'oem_info' => $built['oem_info'], 'schema_missing' => $built['schema_missing'], 'document_context' => $built['document_context'], 'document_tags' => $built['document_tags'], 'in_feed' => $reason === '' && !$built['problems']];
  }
  if ($progress) $progress('Карточки проверены', $processed, count($products));
  if ($cacheEnabled && ($miss || count($old)!==count($next))) avito_view_write($context,$next);
  if ($only === null) avito_check_duplicates($out);
  if ($only !== null) return $out;
  return $GLOBALS['avito_memo']['catalog'] = $out;
}
/** Similar OEMs are often legitimate variants. Block only a repeat of the same product facts. */
function avito_check_duplicates(array &$catalog): void {
  $similar = [];
  $same = [];
  foreach ($catalog as $id => $row) {
    $ad = $row['ad'];
    $product = $row['p'];
    $number = avito_norm($row['oem_info']['original'] ?: $row['oem_info']['value']);
    $brand = avito_norm((string)($ad['Brand'] ?? ''));
    if (!$product['published'] || $brand === '' || $number === '') continue;
    $similar[$brand . '|' . $number][] = $id;
    if (!empty($row['item']['excluded']) || $row['problems'] || $row['base_reason'] !== '') continue;
    $signature = [
      $brand,
      avito_norm($row['oem_info']['part'] ?: $number),
      (int)$product['category_id'],
      avito_norm((string)$product['name']),
      avito_norm((string)($product['kit'] ?? '')),
      (string)($ad['Description'] ?? ''),
      $ad['CompatibleCars'] ?? [],
    ];
    $same[hash('sha256', serialize($signature))][] = $id;
  }
  foreach ($similar as $ids) {
    if (count($ids) < 2) continue;
    foreach ($ids as $id) $catalog[$id]['warnings'][] = 'Совпадают производитель и номер детали. Сверьте комплектность и сторону установки.';
  }
  foreach ($same as $ids) {
    if (count($ids) < 2) continue;
    usort($ids, function ($a, $b) use ($catalog) {
      $priority = static function ($row) {
        if (avito_has_previous_listing($row['item'])) return 2;
        return (int)$row['in_feed'];
      };
      return ($priority($catalog[$b]) <=> $priority($catalog[$a])) ?: ($a <=> $b);
    });
    $primary = array_shift($ids);
    foreach ($ids as $id) {
      $message = 'Повтор карточки «' . $catalog[$primary]['p']['sku'] . '» с теми же данными производителя, детали и комплектации.';
      if (avito_has_previous_listing($catalog[$id]['item'])) {
        $catalog[$id]['warnings'][] = $message . ' Сверьте опубликованные объявления перед ручным исключением.';
        continue;
      }
      $catalog[$id]['problems'][] = $message;
      $catalog[$id]['in_feed'] = false;
    }
  }
}

/** Сброс расчёта после правок (настройки, скидки, отметки) — следующий вызов посчитает заново */
/** Добавить выбранные позиции к постоянному списку. Не удаляет другие объявления. */
function avito_selection_plan(array $catalog, array $ids): array {
  $selected = array_fill_keys(array_map('intval', $ids), true); $keep = []; $add = []; $skip = [];
  foreach ($catalog as $id => $r) {
    $i = $r['item'];
    if (empty($i['excluded']) && (!empty($i['test']) || !empty($i['in_feed']) || ($i['avito_status']??'')==='active')) $keep[] = (int)$id;
    if (!isset($selected[$id])) continue;
    if (!empty($r['problems']) || ($r['base_reason']??$r['reason'])!=='') $skip[] = (int)$id;
    else $add[] = (int)$id;
  }
  return ['keep'=>array_values(array_unique(array_merge($keep,$add))), 'add'=>$add,'skip'=>$skip];
}
/** Выбор отдельных позиций не отключает уже включённый автоматический каталог. */
function avito_mode_after_publish(string $current, bool $all): string {
  return $all || $current === 'all' ? 'all' : 'selected';
}
function avito_select_publish(array $ids, bool $all = false): array {
  $catalog = avito_catalog();
  $plan = avito_selection_plan($catalog, $all ? array_values(array_filter($ids, fn($id)=>empty($catalog[$id]['item']['excluded']))) : $ids);
  if (!$plan['add']) throw new DomainException('Нет готовых выбранных товаров. Проверьте поля и категории в «Проверка каталога».');
  db()->beginTransaction();
  try {
    foreach (array_chunk($plan['keep'],500) as $chunk) q('UPDATE avito_items SET test=1 WHERE product_id IN ('.implode(',', $chunk).')');
    foreach (array_chunk($plan['add'],500) as $chunk) q('UPDATE avito_items SET excluded=0,test=1 WHERE product_id IN ('.implode(',', $chunk).')');
    avito_settings_save(['mode'=>avito_mode_after_publish((string)avito_settings()['mode'], $all)]);
    db()->commit();
  } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); avito_catalog_reset(); throw $e; }
  avito_catalog_reset();
  return $plan;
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
class AvitoDocumentGuard extends AvitoOemGuard {}
function avito_oem_guard_count(array $catalog): int {
  $n = 0;
  foreach ($catalog as $row) {
    if (empty($row['item']['in_feed']) || !$row['problems']) continue;
    if (in_array($row['st']['k'] ?? avito_status($row)['k'], ['rejected', 'hidden', 'off'], true)) continue;
    $reason = $row['reason'];
    if ($reason === '' || str_contains(mb_strtolower($reason), 'не выбран раздел') || str_contains($reason, 'отдельный раздел')) $n++;
  }
  return $n;
}
/** Читаем прежние XML-записи только для проблемных ранее отправленных товаров.
 * Не переносим чужие объявления и не пытаемся реконструировать отсутствующие данные. */
function avito_previous_ads(string $file,array $ids,array $confirmationTags): array {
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
          $hasConfirmation = false;
          foreach ($doc->documentElement->childNodes as $field) if ($field instanceof DOMElement && isset($confirmationTags[$field->tagName])) {
            $hasConfirmation = true;
            break;
          }
          $found[$id] = ['xml' => $doc->saveXML($doc->documentElement), 'confirmed' => $hasConfirmation];
          unset($wanted[$id]);
        }
        break;
      }
      if(!$wanted)break;
    }
  } finally {$reader->close();}
  return $found;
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
  $ids = [];
  $ads = 0;
  try {
    while ($reader->read()) {
      if ($reader->nodeType !== XMLReader::ELEMENT) continue;
      if ($reader->depth === 1 && $reader->name === 'Ad') $ads++;
      if ($reader->depth !== 2 || $reader->name !== 'Id') continue;
      $id = $reader->readString();
      if ($id === '' || isset($ids[$id])) throw new DomainException('В готовом XML найден пустой или повторный Id объявления.');
      $ids[$id] = true;
    }
    if (libxml_get_errors() || $ads !== $count || count($ids) !== $count) throw new DomainException('Готовый XML не прошёл проверку структуры.');
  } finally {
    $reader->close();
    libxml_clear_errors();
    libxml_use_internal_errors($oldErrors);
  }
}

function avito_feed_fresh(): bool {
  $meta=setting_raw('avito_feed');
  return $meta && is_file(shop_av_path('avito-feed.xml')) && ($meta['generator']??'')===APP_VERSION
    && substr($meta['at'],0,10)===date('Y-m-d') && strtotime($meta['at'])>time()-AVITO_FEED_TTL
    && ($meta['built_dirty']??-1)>=(float)setting_raw('avito_feed_dirty') && !setting_raw('avito_feed_error');
}
function avito_feed_build(bool $reuse=false): array {
  if (!class_exists('XMLWriter') || !class_exists('XMLReader')) throw new DomainException('На хостинге нужны PHP-модули XMLWriter и XMLReader для сборки Авито.');
  $lock = fopen(shop_av_path('avito-feed.lock'), 'c');
  if (!$lock || !flock($lock, LOCK_EX)) { if ($lock) fclose($lock); throw new DomainException('Не удалось заблокировать сборку XML. Повторите позже.'); }
  try {
    // Снимок каталога берём после получения блокировки, включая изменения текущего cron.
    avito_catalog_reset();
    if ($reuse && avito_feed_fresh()) return setting_raw('avito_feed')+['file'=>shop_av_path('avito-feed.xml')];
    $dirty = (float)setting_raw('avito_feed_dirty');
    $cat = avito_catalog(null, true);
    $blocked=avito_blocked_previous($cat);
    $meta = setting_raw('avito_feed') ?: [];
    $oldConfirmations = $meta['document_confirmations'] ?? [];
    $tags = array_fill_keys(['NoDocuments', ...($meta['document_tags'] ?? [])], true);
    foreach ($cat as $row) foreach ($row['document_tags'] as $tag) $tags[$tag] = true;
    $previous = avito_previous_ads(shop_av_path('avito-feed.xml'), array_values($blocked), $tags);
    foreach ($blocked as $id => $adId) {
      $row = $cat[$id];
      $current = array_intersect_key($row['ad'], array_fill_keys($row['document_tags'], true));
      $prior = $oldConfirmations[$adId] ?? null;
      if (($prior || !empty($previous[$adId]['confirmed'])) &&
          (!$current || $prior !== [$row['document_context'], $current])) {
        throw new AvitoDocumentGuard('Для товара «' . $row['p']['sku'] . '» изменилось подтверждение о документах. Исправьте данные в предпросмотре, чтобы обновить XML.');
      }
    }
    if(count($previous)!==count($blocked)) {
      $examples=[]; foreach($blocked as $id=>$adId) if(!isset($previous[$adId])) { $examples[]=$cat[$id]['p']['sku'].': '.implode('; ',$cat[$id]['problems']); if(count($examples)>=3)break; }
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
    $upd = db()->prepare(shop_sql('UPDATE avito_items SET in_feed=1, feed_hash=?, feed_price=?, feed_at=CASE WHEN feed_hash IS ? THEN feed_at ELSE ? END, removed_at=NULL WHERE product_id=?'));
    $off = db()->prepare(shop_sql('UPDATE avito_items SET in_feed=0, removed_at=? WHERE product_id=? AND in_feed=1'));
    db()->beginTransaction();
    $progress=$GLOBALS['avito_progress'] ?? null;
    $processed=0;
    foreach ($cat as $id => $row) {
      if ($progress && $processed%16===0) $progress('Формируем XML', $processed, count($cat));
      $processed++;
      if ($row['in_feed']) {
        avito_xml_ad($w, $row['ad']);
        $confirmation = array_intersect_key($row['ad'], array_fill_keys($row['document_tags'], true));
        if ($confirmation) $confirmations[$row['ad']['Id']] = [$row['document_context'], $confirmation];
        $hash = substr(hash('sha256', json_encode($row['ad'], JSON_UNESCAPED_UNICODE)), 0, 16);
        if ((empty($row['item']['feed_at']) && empty($row['item']['avito_id'])) ||
            ($row['item']['feed_hash'] !== $hash && in_array(avito_status($row)['k'], ['rejected', 'hidden'], true))) $eligibleUpdates++;
        if (empty($row['item']['in_feed']) || $row['item']['feed_hash'] !== $hash ||
            (int)$row['item']['feed_price'] !== (int)$row['price']['price'] || !empty($row['item']['removed_at']))
          $upd->execute([$hash, $row['price']['price'], $hash, $at, $id]);
        $n++;
      } elseif(isset($blocked[$id])) {
        // Сохраняем старую запись без изменения её hash/статуса; другие товары обновляются.
        $adId = $blocked[$id];
        if (isset($oldConfirmations[$adId])) $confirmations[$adId] = $oldConfirmations[$adId];
        if(!$w->writeRaw($previous[$adId]['xml'])) throw new DomainException('Не удалось сохранить прежнюю запись XML.');
        $n++;
      } else $off->execute([$at, $id]);
    }
    // удалённые из панели товары — тоже сняты
    q('UPDATE avito_items SET in_feed=0, removed_at=? WHERE in_feed=1 AND product_id NOT IN (SELECT id FROM products)', [$at]);
    $w->endElement();
    $w->endDocument();
    if ($w->flush() === false || !is_file($tmp) || filesize($tmp)===0) throw new DomainException('Не удалось записать XML.');
    avito_validate_xml($tmp, $n);
    $file = shop_av_path('avito-feed.xml');
    if (!rename($tmp, $file)) throw new DomainException('Не удалось заменить XML.');
    $settings = avito_settings();
    if ($eligibleUpdates && !empty($settings['enabled']) && !empty($settings['auto_trigger']) && $settings['mode'] === 'all') {
      setting_save('avito_auto_pending', ['dirty' => $dirty, 'at' => $at]);
    }
    db()->commit();
    setting_save('avito_feed', ['at' => $at, 'count' => $n, 'size' => filesize($file), 'generator' => APP_VERSION, 'built_dirty' => $dirty, 'retained' => count($blocked), 'document_confirmations' => $confirmations, 'document_tags' => array_keys($tags)]);
    setting_save('avito_feed_error', null);
    if($blocked) avito_log('Обновлены готовые объявления. У '.count($blocked).' ранее отправленных товаров оставлена прежняя запись XML: не хватает обязательных данных. Проверьте каталог.','warning');
    return ['file' => $file, 'count' => $n, 'at' => $at, 'retained'=>count($blocked), 'built_dirty' => $dirty];
  } catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    setting_save('avito_feed_error', ['at'=>now(),'message'=>avito_human_error($e)]);
    throw $e;
  } finally { if ($lock) fclose($lock); }
}
/** Файл для Авито: свежий (не старше 15 минут и без правок настроек после сборки) или пересобранный */
function avito_feed_file(): string {
  $file = shop_av_path('avito-feed.xml');
  $meta = setting_raw('avito_feed');
  if (!avito_feed_fresh()) {
    try { avito_feed_build(true); }
    catch (AvitoOemGuard $e) {
      if ($e instanceof AvitoDocumentGuard || !is_file($file) || !isset($meta['document_confirmations']) || $meta['document_confirmations']) throw $e;
      avito_log($e->getMessage(), 'error');
    }
  }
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
  $requestId = '';
  curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$requestId): int {
    if (preg_match('~^(?:x-request-id|x-trace-id|request-id|x-correlation-id):\s*([A-Za-z0-9_.:/-]{1,160})\s*$~i', trim($line), $m)) $requestId = $m[1];
    return strlen($line);
  });
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => $opt['timeout'] ?? 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'AVTO-M/' . APP_VERSION]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  elseif ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, '');
  $raw = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $err = curl_error($ch);
  curl_close($ch);
  if ($raw === false) throw new AvitoError('нет связи с Авито: ' . $err, 0);
  $j = json_decode((string)$raw, true);
  if ($code < 200 || $code >= 300) {
    // Avito returns different error shapes depending on the API method.
    $error = is_array($j) ? ($j['error'] ?? null) : null;
    $msg = (is_array($error) ? ($error['message'] ?? null) : null)
      ?? (is_array($j) ? ($j['message'] ?? $j['error_description'] ?? null) : null)
      ?? (is_string($error) ? $error : null);
    if (!is_string($msg) || trim($msg) === '') $msg = mb_substr(trim(strip_tags((string)$raw)), 0, 300);
    if ($code === 429) $msg = 'Авито просит подождать: слишком частые запросы. ' . $msg;
    throw new AvitoError((trim($msg) ?: 'ответ ' . $code) . ($requestId !== '' ? ' (ID запроса: ' . $requestId . ')' : ''), $code);
  }
  if (trim((string)$raw) !== '' && !is_array($j)) throw new AvitoError('Авито вернул неожиданный формат ответа.', $code);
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
/** Не делаем вывод о наличии подписки по HTTP-коду или общей ошибке профиля. */
function avito_human_error(Throwable $e): string {
  $m = $e->getMessage();
  $code = (int)$e->getCode();
  if ($e instanceof AvitoError && ($code === 401 || $code === 403 || preg_match('~оплатить тариф|автозагрузка вам недоступна|получение профиля недоступно~iu', $m))) {
    return 'Авито не предоставил доступ к этому методу API' . ($code ? ' (HTTP ' . $code . ')' : '') . ': ' . $m . '. Это не подтверждает отсутствие тарифа. Проверьте, что ключи относятся к нужному аккаунту и автозагрузка доступна в его кабинете. Если тариф уже действует, передайте этот ответ в поддержку Авито.';
  }
  return $m;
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
  $meta = setting_raw('avito_feed') ?: avito_feed_build();
  $exists = true;
  try { $prof = avito_api('GET', '/autoload/v2/profile'); }
  catch (AvitoError $e) { if ($e->getCode() !== 404) throw new AvitoError('GET /autoload/v2/profile: ' . $e->getMessage() . '. Чтобы подключить XML без изменения профиля через API, добавьте ссылку в кабинете Авито и подтвердите подключение в настройках сайта.', $e->getCode()); $prof = []; $exists = false; }
  if (!$exists && !$agree) throw new DomainException('Профиль автозагрузки Авито создаётся впервые: в «Настройках» → «Профиль автозагрузки» отметьте согласие с правилами и нажмите «Подключить файл к Авито».');
  $feeds = [];
  foreach ((array)($prof['feeds_data'] ?? []) as $f) {
    if (($f['feed_name'] ?? '') === AVITO_FEED_NAME || (string)($f['feed_url'] ?? '') === avito_feed_url()) continue;
    $feeds[] = ['feed_name' => (string)$f['feed_name'], 'feed_url' => (string)$f['feed_url']];
  }
  $feeds[] = ['feed_name' => AVITO_FEED_NAME, 'feed_url' => avito_feed_url()];
  $body = ['autoload_enabled' => (bool)$s['enabled'], 'feeds_data' => $feeds, 'report_email' => $s['report_email'],
    'schedule' => avito_schedule((int)$s['interval'], (int)($meta['count'] ?? 0) + (int)q_val('SELECT COUNT(*) FROM avito_items WHERE in_feed=0 AND removed_at IS NOT NULL'))];
  if (!$exists) $body['agreement'] = true;
  try { avito_api('POST', '/autoload/v2/profile', ['json' => $body]); }
  catch (AvitoError $e) { throw new AvitoError('POST /autoload/v2/profile: ' . $e->getMessage(), $e->getCode()); }
  setting_save('avito_profile', ['method' => 'api', 'at' => now(), 'enabled' => (bool)$s['enabled'], 'interval' => (int)$s['interval'], 'rate' => $body['schedule'][0]['rate'], 'feeds' => count($feeds)]);
  avito_log('Профиль автозагрузки обновлён: файл сайта подключён, выгрузка ' . ($s['enabled'] ? 'включена' : 'выключена') . ', каждые ' . (int)$s['interval'] . ' ч.');
  return $body;
}

/** Проверка источника: только чтение, без публикации или изменения чужих файлов. */
function avito_source_state(callable $api, string $url, bool $manual): array {
  try {
    $p = $api('GET', '/autoload/v2/profile');
    $found = 0;
    foreach ((array)($p['feeds_data'] ?? []) as $f) if (($f['feed_url'] ?? '') === $url) $found++;
    if ($found > 1) return ['state' => 'duplicate', 'message' => 'В профиле Авито одна и та же ссылка XML добавлена несколько раз. Оставьте один источник.'];
    if (!$found) return ['state'=>'missing','message'=>'В профиле Авито нет ссылки именно на этот сайт. Подключите её в настройках.'];
    return ['state'=>'verified','enabled'=>!empty($p['autoload_enabled']),'message'=>!empty($p['autoload_enabled']) ? 'Ссылка найдена, расписание включено.' : 'Ссылка найдена, расписание в Авито выключено.'];
  } catch (Throwable $e) {
    return ['state'=>$manual && $e instanceof AvitoError && in_array($e->getCode(),[401,403],true)?'manual':'unknown','message'=>avito_human_error($e)];
  }
}
function avito_verify_source(): array {
  $prof=setting_raw('avito_profile');
  $r = avito_source_state('avito_api', avito_feed_url(), avito_profile_manual());
  if ($r['state']==='verified' && !$prof) setting_save('avito_profile',['method'=>'manual','source_hash'=>hash('sha256',avito_feed_url()),'at'=>now(),'enabled'=>!empty($r['enabled']),'interval'=>(int)avito_settings()['interval']]);
  setting_save('avito_source_check', $r + ['at'=>now()]);
  return $r;
}
/** Результат отправки — не результат модерации. */
function avito_send_notice(?array $feed = null): array {
  $prof=setting_raw('avito_profile');
  if (!$prof && avito_configured()) {
    $source=avito_verify_source();
    if ($source['state']==='verified') { $prof=['method'=>'manual','source_hash'=>hash('sha256',avito_feed_url()),'at'=>now(),'enabled'=>!empty($source['enabled']),'interval'=>(int)avito_settings()['interval']]; setting_save('avito_profile',$prof); }
  }
  if (!$prof) return ['state'=>'not_connected','message'=>'Файл готов, но источник не подключён. Откройте настройки подключения.'];
  if (!avito_configured()) return ['state'=>'scheduled','message'=>'Файл готов. Запустите загрузку в кабинете Авито или дождитесь его расписания.'];
  if ($w=avito_upload_wait()) return ['state'=>'waiting','message'=>'Файл обновлён. Повторный запуск доступен через '.ceil($w/60).' мин. Авито также забирает файл по своему расписанию.'];
  try {
    $source=avito_verify_source();
    if ($source['state']==='manual' && !empty($prof['source_hash']) && !hash_equals($prof['source_hash'],hash('sha256',avito_feed_url()))) return ['state'=>'not_connected','message'=>'Ссылка XML изменилась. Подключите новый адрес в кабинете Авито.'];
    if (!in_array($source['state'],['verified','manual'],true)) return ['state'=>'not_connected','message'=>'Файл готов, но отправка не запущена: '.$source['message']];
    avito_upload('manual',$feed);
    return ['state'=>'accepted','message'=>'Авито принял запрос на обработку файла. Публикация ещё не подтверждена.'.(!empty($feed['retained'])?' У '.$feed['retained'].' товаров оставлены прежние записи из-за недостающих данных.':'')];
  } catch(Throwable $e) { return ['state'=>'failed','message'=>'Файл готов, но Авито не принял запуск: '.avito_human_error($e).'. Откройте кабинет Авито для проверки.']; }
}

/** Ручной запуск загрузки (метод upload). Авито разрешает не чаще раза в час */
function avito_upload_wait(): int {
  $last = max((int)(setting_raw('avito_upload_last')['ts'] ?? 0), (int)(setting_raw('avito_upload_attempt')['ts'] ?? 0));
  return $last ? max(0, 3600 - (time() - $last)) : 0;
}
function avito_upload(string $kind = 'manual', ?array $prepared = null): array {
  $lock = fopen(shop_av_path('avito-upload.lock'), 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); throw new DomainException('Запуск выгрузки уже выполняется.'); }
  try {
  $GLOBALS['avtom_settings_cache'] = [];
  if ($w = avito_upload_wait()) throw new DomainException('Авито разрешает запускать загрузку не чаще раза в час. Можно снова через ' . ceil($w / 60) . ' мин.');
  $feed = $prepared ?? avito_feed_build();
  if ($kind === 'auto' && !avito_auto_upload_due(avito_settings(), $feed)) throw new DomainException('Нет готовых новых товаров для автоматического запуска.');
  if ($feed['count'] < 1) throw new DomainException('В файле нет готовых товаров. Отправка не запущена.');
  try {
    if (!setting_raw('avito_profile')) throw new DomainException('Сначала подключите источник в настройках Авито.');
    if ($kind === 'auto') {
      $source = avito_verify_source();
      if ($source['state'] !== 'verified' || empty($source['enabled'])) {
        throw new DomainException('Авито не подтвердил активное расписание и единственный источник XML.');
      }
    }
    // Сохраняем попытку до HTTP: при таймауте сервер мог уже принять запрос.
    setting_save('avito_upload_attempt', ['ts'=>time(),'at'=>now(),'kind'=>$kind]);
    avito_api('POST', '/autoload/v1/upload');
    setting_save('avito_upload_last', ['ts' => time(), 'at' => now(), 'kind' => $kind, 'count' => $feed['count'], 'built_dirty' => (float)($feed['built_dirty'] ?? 0)]);
    q('INSERT INTO avito_runs (at, kind, ads, result) VALUES (?, ?, ?, ?)', [now(), $kind, $feed['count'], 'Запущена']);
    avito_log(($kind === 'test' ? 'Пробная загрузка' : 'Загрузка') . ' запущена: объявлений в файле — ' . $feed['count'] . '.');
  } catch (Throwable $e) {
    if ($e instanceof AvitoError && in_array($e->getCode(),[400,401,403,404,422],true)) setting_save('avito_upload_attempt',null);
    q('INSERT INTO avito_runs (at, kind, ads, result, error) VALUES (?, ?, ?, ?, ?)', [now(), $kind, $feed['count'], 'Ошибка', avito_human_error($e)]);
    avito_log('Загрузка не запустилась: ' . avito_human_error($e), 'error');
    throw $e;
  }
  return $feed;
  } finally { fclose($lock); }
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

/** Текущие статусы из Core API, независимо от отчётов автозагрузки. */
function avito_live_items(callable $api): array {
  $out=[]; $size=100;
  for ($page=1;$page<=200;$page++) {
    $r=$api('GET','/core/v1/items?'.http_build_query(['status'=>'active,removed,old,blocked,rejected','per_page'=>$size,'page'=>$page]));
    if (!isset($r['resources']) || !is_array($r['resources'])) throw new DomainException('Core API вернул неизвестный формат списка объявлений.');
    $batch=$r['resources']; $before=count($out);
    foreach ($batch as $it) if (!empty($it['id']) && in_array($it['status']??'', ['active','removed','old','blocked','rejected','hidden'],true)) $out[(string)$it['id']]=$it;
    if (count($batch)<$size) return $out;
    if (count($out)===$before) throw new DomainException('Core API повторил страницу; статусы не применены.');
    if ($page<200) usleep(2600000);
  }
  throw new DomainException('Лимит страниц Core API достигнут; статусы не применены.');
}
/** Статусы объявлений из текущей (или последней успешной) загрузки, все страницы */
function avito_sync_statuses(): array {
  @set_time_limit(600);
  $res = ['items' => 0, 'source' => '', 'error' => ''];
  try {
    try { avito_uploads_fetch(); } catch (Throwable $e) { avito_log('История загрузок: ' . avito_human_error($e), 'error'); }
    $items = []; $sourceErrors = [];
    foreach (['current', 'last_successful'] as $which) {
      try {
        for ($page = 1; $page <= 200; $page++) {
          $r = avito_api('GET', '/autoload/v4/uploads/' . $which . '/items?' . http_build_query(['perPage' => 50, 'page' => $page]), ['timeout' => 40]);
          if (!isset($r['items']) || !is_array($r['items'])) throw new AvitoError('Неизвестный формат ответа отчёта Авито.', 0);
          foreach ($r['items'] as $it) $items[(string)$it['ad_id']] ??= $it;
          if ($page >= (int)($r['meta']['pages'] ?? 1)) break;
        }
        $res['source'] = $res['source'] ?: $which;
      } catch (AvitoError $e) { if ($e->getCode() !== 404) $sourceErrors[] = $which . ': ' . $e->getMessage(); }
    }
    if ($sourceErrors) $res['report_error'] = implode('; ', $sourceErrors);
    if ($sourceErrors) avito_log('Часть статусов недоступна: ' . implode('; ', $sourceErrors), 'error');
    $s = avito_settings();
    $reportNotes=[]; foreach($items as $adId=>$it) if(!empty($it['messages'])) $reportNotes[$adId]=$it['messages'];
    if($items) setting_save('avito_report_notes',['at'=>now(),'items'=>$reportNotes]);
    $upd = db()->prepare(shop_sql('UPDATE avito_items SET avito_id=COALESCE(?,avito_id), avito_url=COALESCE(?,avito_url), avito_status=?, section=?, section_title=?, messages=?, status_at=? WHERE ad_id=?'));
    db()->beginTransaction();
    foreach ($items as $adId => $it) {
      $msgs = array_map(fn($m) => ['type' => $m['type'] ?? '', 'title' => $m['title'] ?? '', 'text' => $m['description'] ?? ''], $it['messages'] ?? []);
      $upd->execute([$it['avito_id'] ?? null, $it['url'] ?? null, $it['avito_status'] ?? null, $it['section']['slug'] ?? null, $it['section']['title'] ?? null, json_encode($msgs, JSON_UNESCAPED_UNICODE), now(), $adId]);
    }
    db()->commit();
    if ($items) avito_touch();
    $res['items'] = count($items);
    // Отчёт описывает последнюю выгрузку, а не текущую публикацию.
    try {
      @set_time_limit(600);
      $live=avito_live_items('avito_api');
      $updLive=db()->prepare(shop_sql("UPDATE avito_items SET avito_status=?, avito_url=COALESCE(?,avito_url), messages=CASE WHEN ?=1 THEN '[]' ELSE messages END, status_at=? WHERE avito_id=?"));
      $oldMessages=[]; foreach(q_all('SELECT avito_id,messages FROM avito_items WHERE avito_id IS NOT NULL') as $r) $oldMessages[(string)$r['avito_id']]=(string)$r['messages'];
      db()->beginTransaction(); $nLive=0;
      foreach ($live as $id=>$it) { $keepHidden=preg_match('~скрыто|коды\s+товара|тн\s*вэд|окпд|tnved|okpd2~iu',$oldMessages[(string)$id]??''); $updLive->execute([$it['status'],$it['url']??null,(int)($it['status']==='active'&&!$keepHidden),now(),$id]); $nLive += $updLive->rowCount(); }
      db()->commit(); $res['items']=max($res['items'],$nLive); $res['source'].='+core';
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); $res['live_error']=avito_human_error($e); avito_log('Текущие статусы недоступны: '.$res['live_error'],'error'); }
    if (!empty($res['report_error']) && $res['source']==='') throw new DomainException($res['report_error'].'; '.($res['live_error']??''));
    // ссылка на объявление — в карточку сайта (кнопка «Авито»), если там пусто
    if (!shop_id('avito') && $s['site_link']) {
      $mp = marketplaces_all()['avito'] ?? null;
      if ($mp) foreach (q_all("SELECT ai.product_id, ai.avito_url FROM avito_items ai JOIN products p ON p.id=ai.product_id WHERE ai.avito_status='active' AND ai.avito_url LIKE 'https://www.avito.ru/%' AND NOT EXISTS (SELECT 1 FROM product_links pl WHERE pl.product_id=ai.product_id AND pl.mp_id=?)", [(int)$mp['id']]) as $r) {
        try { if (mp_link_ok($r['avito_url'], 'avito')) mp_link_set((int)$r['product_id'], 'avito', $r['avito_url']); } catch (Throwable $e) {}
      }
    }
    setting_save('avito_sync', ['at' => now(), 'items' => $res['items'], 'source' => $res['source'], 'live_error'=>$res['live_error']??'', 'report_error'=>$res['report_error']??'']);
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
  if ($st === '' && empty($it['in_feed']) && empty($it['excluded']) && !$row['problems'] && ($row['base_reason']??$row['reason'])==='') return ['k'=>'ready','label'=>'Готов к отправке','pill'=>'ok','why'=>'Ещё не подтверждён в файле'];
  if ($st === 'hidden' || preg_match('~скрыто\s*:|добавьте\s+коды\s+товара|заполните.{0,60}(?:тн\s*вэд|окпд|tnved|okpd2)~iu', $text)) return ['k'=>'hidden','label'=>'Скрыто','pill'=>'warn','why'=>$text ?: 'Авито сообщил о скрытии объявления'];
  if (in_array($st,['rejected','blocked'],true) || $errors) return ['k'=>'rejected','label'=>$st==='blocked'?'Заблокировано':'Отклонено','pill'=>'err','why'=>$text?:'Авито отклонил объявление'];
  if (!$row['in_feed'] && $st === 'active' && empty($it['removed_at'])) return ['k'=>'active','label'=>'Опубликовано','pill'=>'ok','why'=>'На Авито активно; проверьте готовность следующей выгрузки'];
  if (!$row['in_feed']) {
    if ((int)$it['avito_id'] && !in_array($st, ['removed', 'archived', 'old'], true) && $it['removed_at']) return ['k' => 'off', 'label' => 'Снимается', 'pill' => 'warn', 'why' => $row['reason'] ?: implode('; ', $row['problems'])];
    if ((int)$it['avito_id'] || ($it['removed_at'] && $st !== '')) return ['k' => 'off', 'label' => 'Снято', 'pill' => 'gray', 'why' => $row['reason'] ?: implode('; ', $row['problems'])];
    if (!empty($row['schema_missing']) && ($row['base_reason'] ?? $row['reason']) === '') return ['k' => 'schema', 'label' => 'Ожидает схему', 'pill' => 'warn', 'why' => 'Загрузите схему XML категории Авито.'];
    if ($row['problems'] && ($row['base_reason']??$row['reason']) === '') return ['k' => 'problem', 'label' => 'Нужны данные', 'pill' => 'warn', 'why' => implode('; ', $row['problems'])];
    return ['k' => 'out', 'label' => 'Не выгружается', 'pill' => 'gray', 'why' => $row['reason']];
  }
  $allText = implode(' ', array_map(fn($m) => ($m['title'] ?? '') . ' ' . ($m['text'] ?? ''), $msgs));
  if ($st === 'hidden' || preg_match('~скрыто\s*:|добавьте\s+коды\s+товара~iu', $allText)) return ['k' => 'hidden', 'label' => 'Скрыто', 'pill' => 'warn', 'why' => $allText ?: 'Авито скрыл объявление — проверьте его в кабинете'];
  if ($errors || in_array($st, ['rejected', 'blocked'], true)) return ['k' => 'rejected', 'label' => $st === 'blocked' ? 'Заблокировано' : 'Отклонено', 'pill' => 'err', 'why' => $text ?: 'Авито отклонил объявление'];
  if ($st === 'active') return ['k' => 'active', 'label' => 'Опубликовано', 'pill' => 'ok', 'why' => $text ?: implode('; ', $row['problems'])];
  if (in_array($st, ['old', 'archived', 'removed'], true)) return ['k' => 'off', 'label' => 'Снято', 'pill' => 'gray', 'why' => $text ?: 'Срок размещения истёк или объявление в архиве'];
  if ($it['status_at']) return ['k' => 'review', 'label' => 'На проверке', 'pill' => 'warn', 'why' => $text];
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
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
      try { $m=setting_raw('avito_feed'); $last=setting_raw('avito_feed_read'); if (!$last || time()-(int)($last['ts']??0)>=60 || ($last['built_at']??null)!==($m['at']??null)) setting_save('avito_feed_read', ['ts'=>time(),'at'=>now(),'count'=>$m['count']??null,'built_at'=>$m['at']??null,'stale'=>(bool)setting_raw('avito_feed_error')]); } catch(Throwable $ignored) {}
    }
    header('Content-Type: application/xml; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Content-Length: ' . filesize($file));
    readfile($file);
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
  if (!avito_configured() && !avito_profile_manual()) return 'avito: not configured';
  $lock = fopen(shop_av_path('avito-cron.lock'), 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return 'avito: already running'; }
  @set_time_limit(600);
  $out = []; $errors = []; $feed = null; $started = now();
  try {
    if(avito_configured()) {
      try{$schemas=avito_schema_refresh_pending();if($schemas['ok'])$out[]='schemas '.$schemas['ok'];foreach($schemas['errors'] as $err)$errors[]='Схема категории: '.$err;}
      catch(Throwable $e){$errors[]='Схема категории: '.avito_human_error($e);}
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
    if ($feed) {
      try { if ($result = avito_dispatch($feed)) $out[] = $result; }
      catch (Throwable $error) { $errors[] = 'Автозапуск: ' . avito_human_error($error); }
    }
    // История и текущие статусы должны обновляться даже при ошибке сборки XML.
    $sync = setting_raw('avito_sync');
    if (avito_configured() && (!$sync || !empty($sync['error']) || strtotime($sync['at']) < time() - 1800)) {
      $res = avito_sync_statuses(); $out[] = 'statuses ' . $res['items'] . ($res['error'] ? ' error' : '');
      foreach (['error','live_error','report_error'] as $k) if (!empty($res[$k])) $errors[] = 'Статусы: ' . $res[$k];
    }
    if ($prof && !avito_profile_manual()) {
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
