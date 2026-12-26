<?php
/**
 * Первые новости — о том, что действительно появилось на сайте (без выдуманных акций и цифр:
 * количества считаются по каталогу в момент обновления). Добавляются один раз, если новостей ещё нет.
 */
if (!defined('AVTOM')) { http_response_code(404); exit; }

function seed_news(PDO $pdo) {
  if ((int)$pdo->query('SELECT COUNT(*) FROM news')->fetchColumn() > 0) return;
  $val = function ($sql, $p = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($p); $r = $s->fetchColumn(); return $r === false ? null : $r; };
  $photoOf = fn($sku) => $val('SELECT pp.photo_id FROM product_photos pp JOIN products p ON p.id = pp.product_id WHERE p.sku = ? ORDER BY pp.sort LIMIT 1', [$sku]);
  $catPhoto = fn($slug) => $val('SELECT COALESCE(photo_id, cover_id) FROM categories WHERE slug = ?', [$slug]);
  // фото из начального наполнения, если у товара его ещё нет (на новой установке фото товаров догружаются позже)
  $seedPhoto = function ($file) { $f = APP_DIR . '/seed/photos/' . $file; if (!is_file($f)) return null; try { return image_import($f, basename($f)); } catch (Throwable $e) { return null; } };

  $struts = (int)$val("SELECT COUNT(*) FROM products p JOIN brands b ON b.id = p.brand_id WHERE b.slug = 'stellox' AND p.published = 1 AND p.category_id IN (SELECT id FROM categories WHERE slug IN ('gazovye-upory-bagazhnika', 'gazovye-upory-kapota'))");
  $makes = (int)$val("SELECT COUNT(DISTINCT m.make_id) FROM compat c JOIN models m ON m.id = c.model_id JOIN products p ON p.id = c.product_id WHERE p.published = 1 AND p.category_id IN (SELECT id FROM categories WHERE slug IN ('gazovye-upory-bagazhnika', 'gazovye-upory-kapota'))");
  $hood = (int)$val("SELECT COUNT(*) FROM products WHERE published = 1 AND category_id = (SELECT id FROM categories WHERE slug = 'gazovye-upory-kapota')");

  $items = [
    ['2026-12-02 00:20:00', 'svetlaya-i-temnaya-tema', 'Светлая и тёмная тема',
      'Сайт сам переключается на тёмное оформление вечером или если так настроен ваш телефон. Можно выбрать и вручную.',
      "Вечером и ночью яркий белый экран утомляет глаза, поэтому у сайта появилась тёмная тема. Все страницы, карточки товаров, формы и фильтры продуманы и для неё: текст остаётся контрастным и читается легко.\n\n## Как это работает\n\n- **Авто** — по умолчанию: тёмная, если тёмное оформление включено на вашем телефоне или компьютере, а иначе — с 21:00 до 7:00.\n- **Светлая** или **Тёмная** — выберите сами: кнопка с солнцем или луной в шапке сайта или «Оформление» внизу страницы и в меню.\n\nСайт запомнит выбор на этом устройстве.",
      null],
    ['2026-12-02 00:10:00', 'podbor-po-vin', 'Подбор по VIN-номеру и номеру кузова',
      'Пришлите VIN или номер кузова — подберём детали по каталогу производителя и перезвоним.',
      "Самый точный способ подобрать деталь — по VIN-номеру. Он указан в свидетельстве о регистрации (СТС) и в ПТС, это 17 латинских букв и цифр. У японских машин вместо VIN бывает номер кузова, например GX110-6012345 — его тоже принимаем.\n\n## Где отправить номер\n\n- на главной — вкладка «По VIN или номеру кузова» в блоке «Ваш автомобиль»;\n- на странице [«Подбор»](/podbor);\n- в карточке любой детали — кнопка «Помогите подобрать» или «Задать вопрос».\n\nМенеджер проверит применимость по каталогу и перезвонит в рабочее время.",
      $val("SELECT id FROM photos WHERE orig_name IN ('gen3-car.png', 'tile-car.png', 'banner-car.png') ORDER BY id DESC LIMIT 1") ?: $seedPhoto('tile-car.png')],
    ['2026-12-01 18:00:00', 'gazovye-upory-stellox', 'В каталоге — газовые упоры Stellox',
      $struts ? "Добавили $struts " . plural($struts, 'позицию', 'позиции', 'позиций') . ' упоров багажника и капота' . ($makes ? " для $makes " . plural($makes, 'марки', 'марок', 'марок') . ' автомобилей' : '') . '.' : 'Добавили упоры багажника и капота Stellox.',
      "AVTO-M — официальный дилер Stellox. В каталоге появились газовые упоры крышки багажника, капота и стекла багажника для иномарок: Volkswagen, Audi, BMW, Ford, Nissan, Opel, Renault, Kia, Hyundai и других.\n\nУ каждого упора указаны размеры — длина, ход штока и выталкивающая сила, — оригинальные номера и альтернативные артикулы. По ним удобно сверить деталь со старой.\n\n## Как подобрать\n\n- выберите машину в [подборе](/podbor) — каталог покажет только подходящее;\n- или измерьте старый упор и найдите похожий в блоке «Подберите упор по старому» в разделе [«Газовые упоры багажника»](/catalog/gazovye-upory-bagazhnika).",
      $photoOf('11-10262-HB') ?: $seedPhoto('ozon/oz-11-10262-hb.jpg') ?: $catPhoto('gazovye-upory-bagazhnika')],
    ['2026-12-01 17:00:00', 'upory-kapota-i-ruchki-dverej', 'Новые разделы: упоры капота и ручки дверей',
      ($hood ? "В разделе «Газовые упоры капота» — $hood " . plural($hood, 'позиция', 'позиции', 'позиций') . '. ' : '') . 'Появились наружные ручки дверей для Renault Logan и Lada Largus.',
      "Газовые упоры держат капот открытым — не нужно ставить штангу, руки свободны. На некоторые машины ставится один упор, на другие — два: количество указано в карточке.\n\nНаружные ручки дверей — левые и правые, подходят для передних и задних дверей.\n\nОткрыть разделы: [упоры капота](/catalog/gazovye-upory-kapota) · [ручки дверей](/catalog/ruchki-dverej).",
      $photoOf('77-24718-R') ?: $seedPhoto('ozon/oz-77-24718-r.jpg') ?: $catPhoto('gazovye-upory-kapota')],
  ];
  $st = $pdo->prepare('INSERT OR IGNORE INTO news (slug, title, lead, body, photo_id, published, published_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)');
  foreach ($items as [$at, $slug, $title, $lead, $body, $photo]) $st->execute([$slug, $title, $lead, $body, $photo ?: null, $at, now(), now()]);
}
