<?php
/** Полный и отфильтрованный CSV. Исходные столбцы сохранены, сводка сверки добавлена справа. */
if (!defined('AVTOM')) { http_response_code(404); exit; }

$tagsById = [];
foreach ($rows as $row) {
  $slug = (string)($rules[(int)$row['p']['category_id']]['leaf'] ?? '');
  $docs = $documentTags[$slug] ??= avito_schema_document_tags(avito_schema_fields($slug));
  $tagsById[$row['item']['ad_id']] = ($classificationTags[$slug] ?? []) + $docs + [
    'TNVED'=>'TNVED', 'OKPD2'=>'OKPD2', 'Certificate'=>'Certificate', 'Declaration'=>'Declaration',
    'NoDocuments'=>'NoDocuments', 'MarkingCode'=>'Marking', 'ProductMarkingCode'=>'Marking',
  ];
}
$savedXml = avito_audit_saved_xml(shop_av_path('avito-feed.xml'), $tagsById);
$savedAt = setting_raw('avito_feed')['at'] ?? '';
$json = static fn(array $value) => json_encode(mp_clean_product_payload($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
require_once APP_DIR.'/lib/xlsx.php';
$markets = ['wb'=>'Wildberries', 'ozon'=>'Ozon', 'ymarket'=>'Яндекс Маркет'];
$stores = shop_list('mp');
$profile = shop_list('avito')[shop_id('avito')];
$columns = [
  'ID товара','Артикул','Категория','На сайте','ID объявления','В предыдущем XML','В текущем расчёте','Причина отбора',
  'Заголовок','OEM','Источник OEM','Найденные номера','Бренд','Страна','ТН ВЭД','ОКПД 2','Цена','Наличие','Вес, кг',
  'Длина, см','Ширина, см','Высота, см','Фото','Совместимые авто','Описание','Ошибки','Предупреждения','Статус Авито',
  'Источник описания','Удалено фрагментов','Исходное описание','Состояние','Вид объявления','Раздел Авито','Уточнение раздела',
  'Способ связи','Адрес','Доставка','Оригинальность','НДС','Оплата размещения','Номер оригинала из карточки','Номер сертификата',
  'Номер декларации','Все поля XML (JSON)','Wildberries · данные API (JSON)','Ozon · данные API (JSON)','Яндекс Маркет · данные API (JSON)',
  'Коды на карточке сайта (JSON)','Разрешительные документы на сайте (JSON)','Есть в сохранённом XML',
  'Сохранённый XML · коды и документы (JSON)','Дата сохранённого XML','Последние сообщения Авито (JSON)','Дата статуса Авито',
  'Номер WB','Базовая цена WB','Источник цены WB','Кабинет Авито','ID XML','ID Авито','На Авито','Проверка XML',
  'Причины','Подробности','Что сделать','Сверка источников (JSON)',
];
foreach ($markets as $name) array_push($columns, 'ID '.$name, $name.' · магазин', $name.' · артикул', $name.' · дата данных');
array_push($columns, 'XML · Номер', 'XML · Номер оригинала', 'XML · Происхождение', 'Название WB', 'Название Ozon');
$out = new AdminTableExport('avito-catalog-audit', 'Проверка каталога', $columns, [16,22,56]);
$states = ['blocked'=>'Нужны данные', 'schema'=>'Ожидает схему', 'excluded'=>'Вне отбора', 'ready'=>'Готово к XML'];

// Не загружаем в память все подробные ответы продавцов при тёплом кэше. Ошибки повторов
// и результат отбора берём из расчёта по всему кабинету, где проверены и соседние партии.
foreach (array_chunk(array_keys($rows), 150) as $ids) {
  $batch = avito_catalog($ids);
  foreach ($ids as $id) {
    if (!isset($batch[$id])) continue;
    $row = $rows[$id];
    $p = $batch[$id]['p'];
    $ad = $batch[$id]['ad'];
    $it = $batch[$id]['item'];
    $o = $row['oem_info'];
    $tags = $tagsById[$it['ad_id']] ?? [];
    $documentValues = static fn($kind) => implode(', ', array_intersect_key($ad, array_filter($tags, static fn($tagKind) => $tagKind === $kind)));
    $description = avito_description_info($p);
    $v = [
      $id, $p['sku'], $cats[$p['category_id']]['name'] ?? '', $p['published'] ? 'Да' : 'Нет', $it['ad_id'],
      !empty($it['in_feed']) ? 'Да' : 'Нет', $row['in_feed'] ? 'Да' : 'Нет', $row['reason'], $ad['Title'] ?? '',
      $o['original'] ?? '', $o['source'], implode(', ', $o['candidates']), $ad['Brand'] ?? '', $ad['CountryExpedition'] ?? '',
      $row['xml_codes']['TNVED'] ?? '', $row['xml_codes']['OKPD2'] ?? '', $ad['Price'] ?? '', $ad['Availability'] ?? '',
      $ad['WeightForDelivery'] ?? '', $ad['LengthForDelivery'] ?? '', $ad['WidthForDelivery'] ?? '', $ad['HeightForDelivery'] ?? '',
      count($ad['Images'] ?? []), implode('; ', array_map(fn($c) => implode(' ', $c), $ad['CompatibleCars'] ?? [])),
      $ad['Description'] ?? '', implode('; ', $row['problems']), implode('; ', $row['warnings']), $row['st']['label'],
      $description['source'], $description['removed'], $p['description'] ?? '', $ad['Condition'] ?? '', $ad['AdType'] ?? '',
      $ad['SparePartType'] ?? '', implode('; ', array_intersect_key($ad, array_flip(['BodySparePartType','EngineSparePartType','TransmissionSparePartType']))),
      $ad['ContactMethod'] ?? '', $ad['Address'] ?? '', implode('; ', $ad['Delivery'] ?? []), $ad['Originality'] ?? '', $ad['NDS'] ?? '',
      $ad['ListingFee'] ?? '', $o['original'] ?? '', $documentValues('Certificate'), $documentValues('Declaration'), $json($ad),
    ];
    $sources = avito_product_sources($p);
    foreach ($markets as $market => $name) {
      $facts = $sources[$market] ?? [];
      if (isset($facts['documents'])) {
        $docKeys = array_flip(['kind','number','starts','expires','status']);
        $facts['documents'] = array_map(static fn($doc) => array_intersect_key((array)$doc, $docKeys), (array)$facts['documents']);
      }
      $v[] = $facts ? $json(array_intersect_key($facts, array_flip(['codes','documents','attributes_complete',
        'documents_complete','wb_exclude_documents','fetched_at','offer_code','payload_sections']))) : '';
    }
    $visibleCodes = array_intersect_key(product_public_specs($p), array_flip(['trade-tnved', 'trade-okpd2', 'trade-ean']));
    $saved = $savedXml[$it['ad_id']] ?? null;
    $messages = json_decode((string)($it['messages'] ?? ''), true);
    $issues = $row['_diagnostic_issues'];
    $detail = static fn($field) => implode(' · ', array_unique(array_filter(array_column($issues, $field))));
    $diagnostics = avito_diagnostic_sources($batch[$id]);
    $sourceIds = array_column($diagnostics, 'id', 'code');
    $public = array_flip(['market','id','sku','tnved','okpd2','documents','oem','at','status']);
    $diagnostics = array_map(static fn($source) => array_intersect_key($source, $public), $diagnostics);
    array_push($v, $p['published'] ? $json($visibleCodes) : '', $p['published'] ? $json(product_public_documents($p)) : '',
      $savedXml === null ? 'XML недоступен' : ($saved === null ? 'Нет' : 'Да'), $saved === null ? '' : $json($saved),
      $savedXml === null ? '' : $savedAt, is_array($messages) ? $json($messages) : '', $it['status_at'] ?? '',
      mp_wb_product_nm($p), $row['price']['wb'] ?? '', $row['price']['wb_basis'] ?? '', $profile,
      $it['ad_id'], $it['avito_id'] ?? '', ($it['avito_status'] ?? '') === 'active' ? 'Опубликовано' : ($it['avito_status'] ?? ''),
      $states[$row['audit_state']], $detail('label'), $detail('detail'), $detail('action'), $json($diagnostics));
    foreach ($markets as $market => $name) {
      $shop = $p['market_shops'][$market] ?? null;
      array_push($v, $sourceIds[$market] ?? $p['market_ids'][$market] ?? '', $shop === null ? '' : ($stores[$shop] ?? ''),
        $sources[$market]['offer_code'] ?? '', $sources[$market]['fetched_at'] ?? '');
    }
    $xmlNumbers=avito_xml_numbers($ad,$numberTags[(string)($rules[(int)$p['category_id']]['leaf']??'')]??[]);
    array_push($v,$xmlNumbers['number'],$xmlNumbers['original'],$ad['Originality']??'',$sources['wb']['title']??'',$sources['ozon']['title']??'');
    $out->row(array_map('av_audit_text', array_map('strval',$v)));
  }
  unset($batch);
}
$out->download();
