<?php
/**
 * Ассортимент из выгрузки Ozon (01.12.2026): газовые упоры Stellox и BSG, ручки дверей.
 * Данные — site/app/seed/ozon.json (собирает tools/import-ozon.py), фото — site/app/seed/photos/ozon (tools/ozon-photos.py).
 * Запускается один раз при обновлении базы до версии 4. Товары, которые уже есть (по артикулу), не трогает.
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

function seed_ozon(PDO $pdo) {
  @set_time_limit(600);
  $file = APP_DIR . '/seed/ozon.json';
  if (!is_file($file)) return;
  $data = json_decode(file_get_contents($file), true);
  if (!$data) return;
  $t = now();
  $one = function ($sql, $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); $r = $s->fetchColumn(); return $r === false ? null : $r; };
  $ins = function ($table, $row) use ($pdo) {
    $cols = array_keys($row);
    $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
    return (int)$pdo->lastInsertId();
  };
  $exec = function ($sql, $p = []) use ($pdo) { $pdo->prepare($sql)->execute($p); };

  /* --- характеристика «Ход штока» --- */
  $attr = [];
  foreach ($pdo->query('SELECT id, code FROM attributes')->fetchAll() as $a) $attr[$a['code']] = (int)$a['id'];
  if (!isset($attr['stroke'])) $attr['stroke'] = $ins('attributes', ['code' => 'stroke', 'name' => 'Ход штока', 'unit' => 'мм', 'type' => 'number', 'filter' => 0, 'in_card' => 1, 'sort' => 25]);

  /* --- марки --- */
  $brand = function ($slug, $row) use ($one, $ins) {
    return (int)($one('SELECT id FROM brands WHERE slug = ?', [$slug]) ?: $ins('brands', ['slug' => $slug] + $row));
  };
  $brands = [
    'Stellox' => $brand('stellox', ['name' => 'Stellox', 'tagline' => 'Газовые упоры багажника и капота. AVTO-M — официальный дилер',
      'description' => "Stellox — марка автозапчастей немецкой компании ATH&S GmbH, офис и склад которой находятся в Билефельде. Детали выпускают на заводах в двенадцати странах — на тех же площадках, где делают комплектующие для автопроизводителей. Производства сертифицированы по стандартам ISO 9001, IATF 16949 и ISO 14001.\n\nAVTO-M — официальный дилер Stellox. Сертификат выдан ООО «А.П.Р.» — официальным дистрибьютором Stellox в России.\n\nГазовые упоры Stellox продаются комплектом из двух штук, капотные — комплектом или по одному. В карточке каждого упора — оригинальные номера и номера аналогов, по ним удобно сверить деталь со старой.",
      'facts' => json_encode([['Марка', 'Германия'], ['Упоры сделаны', 'в Китае'], ['AVTO-M', 'официальный дилер'], ['В комплекте', 'обычно 2 упора']], JSON_UNESCAPED_UNICODE),
      'country' => '', 'sort' => 5, 'published' => 1, 'seo_title' => 'Газовые упоры Stellox — официальный дилер AVTO-M',
      'seo_desc' => 'Газовые упоры багажника и капота Stellox для иномарок: подбор по марке, модели и кузову, оригинальные номера и аналоги. AVTO-M — официальный дилер Stellox.', 'updated_at' => now()]),
    'BSG' => $brand('bsg', ['name' => 'BSG', 'tagline' => 'Газовые упоры для Ford Focus II',
      'description' => "Газовые упоры BSG для Ford Focus II в кузовах седан и хэтчбек. Сделаны в Турции, продаются комплектом из двух штук.",
      'facts' => json_encode([['Упоры сделаны', 'в Турции'], ['В комплекте', '2 упора']], JSON_UNESCAPED_UNICODE),
      'country' => 'Турция', 'sort' => 30, 'published' => 1, 'updated_at' => now()]),
  ];

  /* --- категории --- */
  $catTrunk = (int)$one('SELECT id FROM categories WHERE slug = ?', ['gazovye-upory-bagazhnika']);
  $catHood = (int)$one('SELECT id FROM categories WHERE slug = ?', ['gazovye-upory-kapota']);
  $catHandle = (int)$one('SELECT id FROM categories WHERE slug = ?', ['ruchki-dverej']);
  if (!$catHandle) $catHandle = $ins('categories', ['slug' => 'ruchki-dverej', 'name' => 'Ручки дверей', 'h1' => 'Наружные ручки дверей',
    'intro' => 'Левые и правые, для передних и задних дверей. Подбор по марке и модели.',
    'description' => "Наружная ручка двери чаще всего ломается зимой: пластик дубеет на морозе, и ручка трескается, если дёрнуть примёрзшую дверь. Новая ставится на штатное место.\n\nПри выборе важна сторона: левая ручка — для дверей со стороны водителя, правая — со стороны пассажира.",
    'sort' => 50, 'published' => 1, 'seo_title' => 'Ручки дверей наружные — купить с подбором по авто',
    'seo_desc' => 'Наружные ручки дверей для Renault Logan и Lada Largus: левые и правые, для передних и задних дверей. Подбор по марке и модели, помощь по VIN-номеру.', 'updated_at' => $t]);
  // у упоров багажника теперь несколько марок — убираем из текстов единственную марку
  $exec("UPDATE categories SET intro = ?, seo_desc = ? WHERE id = ? AND (seo_desc LIKE '%LIFTAUTOPRO комплектом%' OR seo_desc IS NULL OR seo_desc = '')", [
    'Stellox, LIFTAUTOPRO и BSG — обычно комплектом из двух штук. Подбор по марке, модели, году выпуска и кузову.',
    'Газовые упоры крышки багажника Stellox, LIFTAUTOPRO и BSG для иномарок. Подбор по марке, модели, году и кузову, оригинальные номера и аналоги.', $catTrunk]);
  if ($catHood) $exec("UPDATE categories SET intro = ?, description = ?, seo_title = ?, seo_desc = ? WHERE id = ? AND COALESCE(description, '') = ''", [
    'Stellox — комплектом или по одному. Подбор по марке, модели и году выпуска.',
    "Газовые упоры держат капот открытым — не нужно ставить штангу, руки свободны. Изношенный упор капот не держит: тот опускается сам или падает от ветра, а это опасно.\n\nМенять упоры лучше парой, если их два. Проверьте количество в карточке: на некоторые машины ставится один упор.",
    'Газовые упоры капота — купить с подбором по авто', 'Газовые упоры капота Stellox для Volkswagen, Audi, BMW, Ford, Nissan, Opel и других марок. Подбор по марке, модели и году, оригинальные номера.', $catHood]);

  /* --- справочник автомобилей: дополняем, существующие марки и модели не меняем --- */
  $md = [];
  $mkSort = (int)$one('SELECT COALESCE(MAX(sort), 0) FROM makes');
  foreach ($data['makes'] as $make => $m) {
    $mid = (int)$one('SELECT id FROM makes WHERE name = ? COLLATE NOCASE', [$make]);
    if (!$mid) $mid = (int)$one('SELECT id FROM makes WHERE slug = ?', [slugify($make)]);
    if (!$mid) $mid = $ins('makes', ['slug' => slugify($make), 'name' => $make, 'aliases' => $m['aliases'], 'sort' => $mkSort += 10]);
    $ms = (int)$one('SELECT COALESCE(MAX(sort), 0) FROM models WHERE make_id = ?', [$mid]);
    foreach ($m['models'] as $name => $mo) {
      $id = (int)$one('SELECT id FROM models WHERE make_id = ? AND name = ? COLLATE NOCASE', [$mid, $name]);
      if (!$id) $id = (int)$one('SELECT id FROM models WHERE make_id = ? AND slug = ?', [$mid, slugify($name)]);
      if (!$id) $id = $ins('models', ['make_id' => $mid, 'slug' => slugify($name), 'name' => $name, 'aliases' => $mo['aliases'], 'year_from' => $mo['year_from'], 'year_to' => $mo['year_to'], 'bodies' => $mo['bodies'], 'sort' => $ms += 10]);
      $md["$make|$name"] = $id;
    }
  }

  /* --- товары --- */
  $place = ['trunk' => 'Крышка багажника', 'glass' => 'Стекло крышки багажника', 'hood' => 'Капот', 'handle' => 'Дверь'];
  $sort = (int)$one('SELECT COALESCE(MAX(sort), 0) FROM products');
  $pending = [];
  foreach ($data['products'] as $p) {
    if ($one('SELECT id FROM products WHERE sku = ?', [$p['sku']])) continue;
    $cat = $p['kind'] === 'hood' ? $catHood : ($p['kind'] === 'handle' ? $catHandle : $catTrunk);
    $analogs = implode('; ', array_values(array_unique(array_filter(array_merge(list_split($p['partnumber']), list_split($p['cross']))))));
    $codes = array_unique(array_filter(array_map('norm_code', array_merge(list_split($p['oem']), list_split($analogs)))));
    $name = $p['name'];
    $slug = slugify($name . ' ' . $p['sku']);
    if ($one('SELECT id FROM products WHERE slug = ?', [$slug])) $slug .= '-' . substr(md5($p['sku']), 0, 4);
    $pid = $ins('products', [
      'slug' => $slug, 'sku' => $p['sku'], 'sku_norm' => norm_code($p['sku']), 'name' => $name,
      'category_id' => $cat ?: $catTrunk, 'brand_id' => $brands[$p['brand']] ?? null,
      'short' => ozon_short($p), 'description' => ozon_description($p),
      'oem' => str_replace(';', ',', $p['oem']), 'analogs' => $analogs, 'oem_norm' => implode(' ', $codes), 'kit' => $p['kit'],
      'wb_url' => '', 'ozon_url' => '', 'stock' => 'request', 'published' => (int)$p['published'], 'sort' => $sort += 10,
      'created_at' => $t, 'updated_at' => $t, 'published_at' => $p['published'] ? $t : null,
    ]);
    $attrs = $p['attrs'] + ['place' => $place[$p['kind']]];
    foreach ($attrs as $code => $v) {
      if (!isset($attr[$code])) continue;
      $exec('INSERT INTO product_attrs (product_id, attribute_id, value_num, value_text) VALUES (?, ?, ?, ?)', [$pid, $attr[$code], is_numeric($v) ? $v : null, is_numeric($v) ? null : $v]);
    }
    foreach ($p['compat'] as $i => $c) {
      $mid = $md[$c['make'] . '|' . $c['model']] ?? null;
      if ($mid) $ins('compat', ['product_id' => $pid, 'model_id' => $mid, 'year_from' => $c['year_from'], 'year_to' => $c['year_to'], 'bodies' => $c['bodies'], 'engines' => '', 'note' => $c['note'], 'sort' => $i]);
    }
    $ph = 'ozon/' . $p['photo_key'] . '.jpg';
    if (is_file(APP_DIR . '/seed/photos/' . $ph)) $pending[] = [$pid, $ph, $name];
  }
  seed_ozon_texts($pdo);
  // фото обрабатываются порциями на следующих открытиях страниц (ozon_photos_step), чтобы не упереться в лимит времени хостинга
  if ($pending) $exec('REPLACE INTO settings (key, value, updated_at) VALUES (?, ?, ?)', ['seed.photos_pending', json_encode($pending, JSON_UNESCAPED_UNICODE), $t]);
}

/** Догружает фото товаров из начального наполнения: не больше $max за один запрос */
function ozon_photos_step(PDO $pdo, $max = 4) {
  $lock = @fopen(cfg('data_dir') . '/ozon-photos.lock', 'c');
  if (!$lock) return;
  try {
    if (!flock($lock, LOCK_EX | LOCK_NB)) return;
    $raw = $pdo->query("SELECT value FROM settings WHERE key = 'seed.photos_pending'")->fetchColumn();
    $list = $raw ? json_decode($raw, true) : [];
    if (!$list) return;
    $exists = $pdo->prepare('SELECT 1 FROM products WHERE id = ? AND NOT EXISTS (SELECT 1 FROM product_photos WHERE product_id = ?)');
    $link = $pdo->prepare('INSERT INTO product_photos (product_id, photo_id, sort, alt) VALUES (?, ?, 0, ?)');
    for ($i = 0; $list && $i < $max; $i++) {
      [$pid, $file, $alt] = $list[0];
      $path = APP_DIR . '/seed/photos/' . $file;
      $exists->execute([$pid, $pid]);
      $needsPhoto = $exists->fetchColumn();
      $exists->closeCursor();
      if ($needsPhoto && is_file($path)) {
        // одно битое фото не должно останавливать остальные и повторяться на каждом открытии
        try { $phId = image_import($path, basename($path)); $link->execute([$pid, $phId, $alt]); }
        catch (Throwable $e) { log_err('seed photo ' . $file . ': ' . $e->getMessage()); }
      }
      array_shift($list);
    }
    if ($list) $pdo->prepare("UPDATE settings SET value = ? WHERE key = 'seed.photos_pending'")->execute([json_encode($list, JSON_UNESCAPED_UNICODE)]);
    else $pdo->exec("DELETE FROM settings WHERE key = 'seed.photos_pending'");
  } catch (Throwable $e) {
    log_err('seed photo: ' . $e->getMessage());
  } finally {
    fclose($lock);
  }
}

/** Строка под названием: что в комплекте и куда ещё подходит */
function ozon_short($p) {
  $n = (int)$p['kit'];
  $cars = [];
  foreach ($p['compat'] as $c) { $s = $c['make'] . ' ' . $c['model']; if (!in_array($s, $cars, true)) $cars[] = $s; }
  if ($p['kind'] === 'handle') return 'Наружная ' . (str_contains($p['name'], 'левая') ? 'левая' : 'правая') . ' ручка для передней и задней двери.';
  $s = $n === 1 ? 'Один упор.' : ($n === 2 ? 'Комплект из двух упоров.' : "В комплекте $n шт.");
  if (count($cars) > 1) $s .= ' Подходит для ' . implode(', ', array_slice($cars, 0, 5)) . (count($cars) > 5 ? ' и других' : '') . '.';
  return $s;
}

/** Описание товара: назначение, особенности из карточки Ozon, советы продавца по морозу и установке */
function ozon_description($p) {
  $notes = $p['notes'] ?? [];
  if ($p['kind'] === 'handle') {
    $side = str_contains($p['name'], 'левая') ? 'левая' : 'правая';
    return "Наружная ручка двери, $side. Подходит для передней и задней двери. Материал — " . ($p['material'] ? str_replace('abs пластик', 'АБС-пластик', mb_strtolower($p['material'])) : 'пластик') . ".\n\n"
      . "Такая же ручка стоит на некоторых Renault Clio и Megane — перед покупкой для этих машин сверьте оригинальный номер или пришлите нам VIN-номер.\n\n"
      . "## Перед покупкой\n\nСверьте оригинальный номер со старой ручки или пришлите VIN-номер — проверим применимость по каталогу.";
  }
  $hood = $p['kind'] === 'hood';
  $what = $hood ? 'капот' : ($p['kind'] === 'glass' ? 'стекло крышки багажника' : 'крышку багажника');
  $n = (int)$p['kit'];
  $s = 'Газовые упоры поднимают ' . $what . ' плавно и без усилий, держат открытым и не дают резко захлопнуться.';
  if ($p['kind'] === 'glass') $s = 'Газовые упоры поднимают заднее стекло в крышке багажника и держат его открытым. Это упоры именно для стекла, а не для всей крышки.';
  $s .= $n === 2 ? ' В комплекте два упора — меняйте их парой, чтобы ' . ($hood ? 'капот' : 'крышка') . ' не перекашивал' . ($hood ? 'ся' : 'ась') . '.' : ($n === 1 ? ' В комплекте один упор.' : '');
  $out = [$s];
  $imp = array_filter($notes, fn($x) => str_contains($x, 'стекл') && $x !== 'упоры стекла крышки багажника');
  if ($imp) $out[] = '**Обратите внимание:** ' . implode('; ', $imp) . '.';
  $out[] = "## Перед покупкой\n\nСверьте оригинальный номер со старого упора или пришлите нам VIN-номер — проверим применимость по каталогу. Номера аналогов других производителей — в характеристиках.";
  $out[] = "## Зимой\n\nСила упора указана для +20 °C. В мороз она снижается — примерно на 0,34 % на каждый градус. Это свойство газа, а не поломка: в тепле упор снова работает в полную силу.";
  $out[] = "## Как установить\n\nУпор можно ставить в любом положении, но лучше штоком вниз: шток крепится к кузову, цилиндр — к " . ($hood ? 'капоту' : 'крышке') . ". Так в конце хода правильно работает гидравлический тормоз, а шток лучше смазывается и служит дольше. Если нужно, наконечники на концах упора меняются местами руками, без инструмента.";
  if ($p['country']) $out[] = 'Страна производства — ' . $p['country'] . '.';
  return implode("\n\n", $out);
}

/** Стандартные тексты главной, «О компании» и «Сотрудничества» под новый ассортимент.
 *  Меняются только те, что остались как при запуске: правки из админки не трогаем. */
function seed_ozon_texts(PDO $pdo) {
  $pairs = array (
  'Автозапчасти AVTO-M: газовые упоры LIFTAUTOPRO, расширительные бачки AUTOPLASTIC и другие детали с подбором по марке, модели и году. Покупка на Wildberries и Ozon или по заявке.' => 'Автозапчасти AVTO-M: газовые упоры Stellox и LIFTAUTOPRO, расширительные бачки AUTOPLASTIC, ручки дверей. Подбор по марке, модели и году. Официальный дилер Stellox. Покупка на Wildberries и Ozon или по заявке.',
  'Газовые упоры, расширительные бачки и другие детали с подбором по марке и модели. Купить — на Wildberries, Ozon или по заявке.' => 'Газовые упоры, расширительные бачки и ручки дверей для Ford, Volkswagen, Audi, BMW, Nissan, Opel и других марок. Купить — на Wildberries, Ozon или по заявке.',
  'комплектом из двух штук' => 'багажника и капота',
  'LIFTAUTOPRO для крышки багажника — прямая замена штатных, гарантия 1 год.' => 'Stellox, LIFTAUTOPRO и BSG — обычно комплектом из двух штук. AVTO-M — официальный дилер Stellox.',
  'Гарантия качества' => 'Официальный дилер Stellox',
  'AVTO-M — продажа автозапчастей: газовые упоры, расширительные бачки и комплектующие. Больше пяти лет на рынке, прямые поставки, помощь с подбором. Балашиха.' => 'AVTO-M — продажа автозапчастей: газовые упоры, расширительные бачки, ручки дверей. Официальный дилер Stellox. Больше пяти лет на рынке, прямые поставки, помощь с подбором. Балашиха.',
  'Поставляем газовые упоры и расширительные бачки оптом. Работаем с организациями и предпринимателями, условия обсуждаем индивидуально: объём, ассортимент, порядок поставки и оплаты.

- автосервисы и СТО;
- магазины автозапчастей;
- компании со своим автопарком.' => 'Поставляем газовые упоры Stellox и LIFTAUTOPRO, расширительные бачки и ручки дверей оптом. AVTO-M — официальный дилер Stellox. Работаем с организациями и предпринимателями, условия обсуждаем индивидуально: объём, ассортимент, порядок поставки и оплаты.

- автосервисы и СТО;
- магазины автозапчастей;
- компании со своим автопарком.',
  '## На маркетплейсе

В карточке товара нажмите кнопку «Wildberries» или «Ozon» — откроется страница этой детали на маркетплейсе. Оплата, доставка в пункт выдачи и возврат — по правилам выбранной площадки.

## По заявке

Добавьте детали в список запроса или нажмите «Уточнить наличие» в карточке. Укажите телефон — менеджер перезвонит в рабочее время, проверит совместимость и расскажет о наличии и способах получения.

## Если сомневаетесь в совместимости

Напишите в комментарии к заявке VIN-номер, марку, модель, год выпуска, кузов и двигатель. Проверим применимость по каталогу производителя.

## Оптом

Автосервисам, магазинам и компаниям с автопарком — на странице [Сотрудничество](/partners).' => '## На маркетплейсе

В карточке товара нажмите кнопку «Wildberries», «Ozon» или «Авито» — откроется страница этой детали на маркетплейсе. Оплата, доставка в пункт выдачи и возврат — по правилам выбранной площадки.

## Доставка

По всей России. На Wildberries, Ozon и Авито — в пункт выдачи или курьером: срок и стоимость покажет площадка при оформлении. По заявке на сайте способ и срок доставки согласует менеджер, перед визитом за самовывозом позвоните — подготовим деталь.

## По заявке

Добавьте детали в список запроса или нажмите «Уточнить наличие» в карточке. Укажите телефон — менеджер перезвонит в рабочее время, проверит совместимость и расскажет о наличии и способах получения.

## Если сомневаетесь в совместимости

Напишите в комментарии к заявке VIN-номер, марку, модель, год выпуска, кузов и двигатель. Проверим применимость по каталогу производителя.

## Оптом

Автосервисам, магазинам и компаниям с автопарком — на странице [Сотрудничество](/partners).',
  'brands' => 'about',
  'about' => 'brands',
  'Выберите марку, модель и год выпуска — покажем подходящие детали.' => 'Покажем детали, которые подходят',
  'По марке, модели и году — или по длине и усилию' => 'По длине и усилию',
  'Не уверены, что подойдёт? Перезвоним и поможем' => 'Перезвоним и подберём',
  'AVTO-M продаёт автозапчасти для автовладельцев и автосервисов: газовые упоры, расширительные бачки, крепления, а дальше — новые категории. Наш принцип простой: качественная деталь не должна стоить дорого. Работаем напрямую с производителями и помогаем с подбором.' => 'Продаём автозапчасти для автовладельцев и автосервисов. Работаем напрямую с производителями, поэтому держим доступную цену и отвечаем за качество.',
  'Не знаете, что искать? Ответьте на пару вопросов' => 'Не знаете, что искать?',
  'Покажем детали, которые подходят к вашей машине. Можно начать с признаков поломки или с номера со старой детали.' => 'Ответьте на пару вопросов.',
  'AVTO-M продаёт автозапчасти и автотовары для автовладельцев и профессионалов. Девиз — «Качество по доступной цене».' => 'Продаём автозапчасти и автотовары для автовладельцев и автосервисов.',
  'Редакция от {date}.

Cookie — небольшие файлы, которые сайт сохраняет в браузере. Сайт {site} использует их минимально.

## Необходимые — работают всегда

- **avtom_consent** — запоминает ваш выбор в окне о cookie, хранится 1 год.
- Сессия панели управления — только для сотрудников, которые вошли в систему.

Корзина, сравнение и выбранный автомобиль хранятся в памяти вашего браузера (localStorage) и никуда не отправляются, пока вы сами не отправите заявку.

## Аналитические — только с вашего согласия

Сервис «Яндекс Метрика» (ООО «Яндекс») помогает понять, какие страницы полезны, а какие нужно улучшить. Он подключается, только если вы нажали «Разрешить» в окне о cookie. Метрика устанавливает файлы _ym_uid, _ym_d, _ym_isad и другие с префиксом _ym. Подробнее — в [условиях использования Яндекс Метрики](https://yandex.ru/legal/metrica_termsofuse/).

## Карта

Карта на странице контактов загружается только после нажатия кнопки «Показать карту». После этого «Яндекс Карты» могут установить свои cookie.

## Как изменить выбор

Нажмите «Настройки cookie» внизу любой страницы или удалите cookie в настройках браузера.' => 'Редакция от {date}.

Cookie — небольшие файлы, которые сайт сохраняет в браузере. Сайт {site} использует их минимально.

## Необходимые — работают всегда

- **avtom_consent** — запоминает ваш выбор в окне о cookie, хранится 1 год.
- Сессия панели управления — только для сотрудников, которые вошли в систему.

Корзина, сравнение и выбранный автомобиль хранятся в памяти вашего браузера (localStorage) и никуда не отправляются, пока вы сами не отправите заявку.

## Аналитические — только с вашего согласия

Сервис «Яндекс Метрика» (ООО «Яндекс») помогает понять, какие страницы полезны, а какие нужно улучшить. Он подключается, только если вы нажали «Принять» в плашке о cookie. Метрика устанавливает файлы _ym_uid, _ym_d, _ym_isad и другие с префиксом _ym. Подробнее — в [условиях использования Яндекс Метрики](https://yandex.ru/legal/metrica_termsofuse/).

## Карта

На странице «Контакты» встроена карта сервиса «Яндекс Карты» (ООО «Яндекс»), чтобы было видно, как нас найти. Карта загружается, когда вы открываете эту страницу, и может установить свои cookie.

## Как изменить выбор

Нажмите «Настройки cookie» внизу любой страницы или удалите cookie в настройках браузера.',
);
  $walk = function ($v) use (&$walk, $pairs) {
    if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = $walk($x); return $v; }
    return is_string($v) && isset($pairs[$v]) ? $pairs[$v] : $v;
  };
  foreach ($pdo->query("SELECT key, value FROM settings WHERE key IN ('content.home', 'content.about', 'content.partners', 'content.howto')")->fetchAll() as $r) {
    $data = json_decode($r['value'], true);
    if (!is_array($data)) continue;
    $new = $walk($data);
    if ($new !== $data) $pdo->prepare('UPDATE settings SET value = ?, updated_at = ? WHERE key = ?')->execute([json_encode($new, JSON_UNESCAPED_UNICODE), now(), $r['key']]);
  }
}
