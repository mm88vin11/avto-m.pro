<?php
/** Offline verification with generated test data and a representative XML schema. Run with PHP CLI. */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../site/app/lib/bootstrap.php';
require APP_DIR . '/lib/mp_content.php';

function avito_check_test(bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
}

$testDir = sys_get_temp_dir() . '/avtom-avito-' . bin2hex(random_bytes(6));
if (!mkdir($testDir, 0700)) throw new RuntimeException('Cannot create a test data directory.');
register_shutdown_function(static function () use ($testDir): void {
  foreach (glob($testDir . '/*') as $file) if (is_file($file)) unlink($file);
  rmdir($testDir);
});
$GLOBALS['CFG']['data_dir'] = $testDir;
$GLOBALS['CFG']['site_url'] = 'https://avto-m.example';
ini_set('error_log', $testDir . '/php-error.log');
$schema = new PDO('sqlite:' . $testDir . '/avtom.sqlite');
db_migrate($schema, 0);
unset($schema);

$catId = q_ins('categories', ['name' => 'Газовые упоры багажника', 'slug' => 'test-struts']);
$brandId = q_ins('brands', ['name' => 'Stellox', 'slug' => 'stellox']);
$makeId = q_ins('makes', ['name' => 'Ford', 'slug' => 'ford']);
$modelId = q_ins('models', ['make_id' => $makeId, 'name' => 'Focus II', 'slug' => 'focus-2']);
$photoId = q_ins('photos', ['file' => 'test.webp']);
$partAttr = q_ins('attributes', ['code' => 'test-part', 'name' => 'Артикул производителя', 'type' => 'text']);
$tnAttr = (int)q_val('SELECT id FROM attributes WHERE code=?', ['trade-tnved']);
$okAttr = (int)q_val('SELECT id FROM attributes WHERE code=?', ['trade-okpd2']);
$rule = avito_cat_rules()[$catId];
$leaf = avito_leaves()[$rule['leaf']];
avito_check_test(!empty($leaf['slug']), 'The reference material did not resolve the test category.');
$rule['choose'] = array_column(array_map(fn($f) => ['tag' => $f['tag'], 'value' => $f['values'][0]], $leaf['choose']), 'value', 'tag');
setting_save('avito_cats', [$catId => $rule]);
avito_settings_save(['mode' => 'all', 'contact_method' => 'В сообщениях', 'address' => 'Москва, Тестовая улица, 1']);

$field = static fn($tag, $label, $required = false, $format = ['xml']) => [
  'tag' => $tag, 'label' => $label, 'feed_format' => $format,
  'content' => [['field_type' => 'input', 'data_type' => 'string', 'required' => $required]],
];
$fields = [
  $field('Brand', 'Производитель', true),
  $field('PartNumber', 'Номер', true),
  $field('OriginalNumber', 'Номер оригинала', true),
  $field('TestCustomTnCode', 'Код ТН ВЭД ЕАЭС', true),
  $field('OKPD2', 'ОКПД 2', true),
  $field('ContactMethod', 'Способ связи'),
  $field('Certificate', 'Номер сертификата соответствия'),
  $field('Declaration', 'Номер декларации о соответствии'),
  $field('MarkingCode', 'Код маркировки'),
  $field('Warranty', 'Гарантия', true, ['xlsx']),
];
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => $fields]]);

$create = static function (string $sku, bool $codes, string $name, string $oem, string $kit = '2 шт.') use ($catId, $brandId, $modelId, $photoId, $partAttr, $tnAttr, $okAttr): int {
  $id = q_ins('products', ['slug' => strtolower($sku), 'sku' => $sku, 'name' => $name, 'published' => 1,
    'category_id' => $catId, 'brand_id' => $brandId, 'oem' => $oem, 'kit' => $kit,
    'description' => '<p>https://example.invalid</p><p>Ключевые слова: запчасти, авто</p>',
    'cert_no' => 'ЕАЭС RU С-TEST.АА01.00001']);
  q_ins('compat', ['product_id' => $id, 'model_id' => $modelId, 'year_from' => 2005, 'year_to' => 2010]);
  q_ins('product_photos', ['product_id' => $id, 'photo_id' => $photoId]);
  q_ins('product_attrs', ['product_id' => $id, 'attribute_id' => $partAttr, 'value_text' => 'ST-12345']);
  if ($codes) {
    // Fixture values test transport and formatting only.
    q_ins('product_attrs', ['product_id' => $id, 'attribute_id' => $tnAttr, 'value_text' => '8708990000']);
    q_ins('product_attrs', ['product_id' => $id, 'attribute_id' => $okAttr, 'value_text' => '293230000']);
  }
  avito_items([$id]);
  q('UPDATE avito_items SET price_fixed = 1200 WHERE product_id = ?', [$id]);
  return $id;
};
$name = 'Газовые упоры крышки багажника Stellox усиленные для Ford Focus II';
$good = $create('FIXTURE-1', true, $name, '4M51-A406A10-AA');
$repeat = $create('FIXTURE-2', true, $name, '4M51-A406A10-AA');
$variant = $create('FIXTURE-3', true, $name, '4M51-A406A10-AA', '1 шт.');
$missing = $create('FIXTURE-4', false, 'Упор багажника Stellox Ford Focus II', '4M51-A406A10-AB');
$catalog = avito_catalog(null, true);
$ad = $catalog[$good]['ad'];
avito_check_test(!$catalog[$good]['problems'], implode('; ', $catalog[$good]['problems']));
avito_check_test(str_contains($ad['Title'], 'Ford Focus II') && mb_strlen($ad['Title']) <= AVITO_TITLE_MAX, $ad['Title']);
avito_check_test(avito_title($catalog[$good]['p'], ['title' => 'Упоры Ford Focus II']) === 'Упоры Ford Focus II', 'Manual title lost the vehicle.');
avito_check_test(str_contains($ad['Description'], 'Ford Focus II') && !str_contains($ad['Description'], 'https://'), 'Unsafe or incomplete description.');
avito_check_test($ad['PartNumber'] === 'FIXTURE-1' && $ad['OriginalNumber'] === '4M51-A406A10-AA', 'Product number and OEM were confused.');
avito_check_test($ad['TestCustomTnCode'] === '8708990000' && $ad['OKPD2'] === '29.32.30.000' && !isset($ad['TNVED']) && !isset($ad['Warranty']), 'Unexpected XML code mapping.');
avito_check_test(!$catalog[$repeat]['in_feed'] && $catalog[$variant]['in_feed'], 'Repeat or pack-size handling is wrong.');
avito_check_test(!$catalog[$missing]['in_feed'] && str_contains(implode(' ', $catalog[$missing]['problems']), 'ОКПД'), 'A missing required classification was not blocked.');
$feed = avito_feed_build();
$xml = simplexml_load_file($feed['file']);
avito_check_test($feed['count'] === 2 && count($xml->Ad) === 2, 'The feed must include the main item and its variant.');
avito_check_test((string)$xml->Ad[0]->Id === avito_item_id($good), 'Listing ID changed.');

q('UPDATE avito_items SET avito_status = ?, title = ? WHERE product_id = ?', ['active', 'Упоры Ford Focus II', $good]);
q('DELETE FROM product_attrs WHERE product_id=? AND attribute_id=?', [$good, $tnAttr]);
$feed = avito_feed_build();
$xml = simplexml_load_file($feed['file']);
$byId = [];
foreach ($xml->Ad as $entry) $byId[(string)$entry->Id] = (string)$entry->Title;
avito_check_test($feed['retained'] === 1 && $byId[avito_item_id($good)] === $ad['Title'], 'An active listing lost its last complete XML.');

q('UPDATE avito_items SET avito_status = ? WHERE product_id = ?', ['rejected', $good]);
$feed = avito_feed_build();
$xml = simplexml_load_file($feed['file']);
avito_check_test($feed['retained'] === 0 && !in_array(avito_item_id($good), array_map('strval', $xml->xpath('/Ads/Ad/Id')), true), 'Rejected incomplete XML must not be sent again.');
$state = avito_source_state(static fn() => ['feeds_data' => [['feed_url' => 'fixture'], ['feed_url' => 'fixture']]], 'fixture', false);
avito_check_test($state['state'] === 'duplicate', 'Duplicate feed source was not detected.');
$wb = mp_product_facts(['ТН ВЭД ЕАЭС' => ['0123456789'], 'Номер сертификата' => 'ЕАЭС RU С-TEST.АА01.00002']);
avito_check_test($wb['codes']['TNVED'] === ['0123456789'] && $wb['documents'][0]['kind'] === 'Certificate', 'WB source facts lost a code or document.');
$ozon = mp_ozon_attributes(['attributes' => [['id' => 81, 'values' => [['value' => '29.32.30.000']]]], 'barcodes' => ['4600000000000']], [81 => 'Код ОКПД 2']);
$ozonFacts = mp_product_facts($ozon, [], [mp_document_record('ЕАЭС RU Д-TEST.АА01.00002', 'Declaration', '', 'approved', '2099-12-31'),
  mp_document_record('ЕАЭС RU Д-TEST.АА01.00003', 'Declaration', '', 'approved', '2000-01-01')]);
avito_check_test($ozonFacts['codes']['OKPD2'] === ['29.32.30.000'], 'Ozon dictionary values lost the classification.');
[$attrs,$codes,$docs] = mp_ymarket_card_facts(['commodityCodes' => [['code' => '0123456789', 'type' => 'CUSTOMS_COMMODITY_CODE'],
    ['code' => '12345678901234567', 'type' => 'IKPU_CODE']], 'certificates' => ['ЕАЭС RU Д-TEST.АА01.00004']],
    ['parameterValues' => [['parameterId' => 23, 'value' => '29.32.30.000']]], [23 => ['name' => 'ОКПД 2']]);
$ym = mp_product_facts($attrs, $codes, $docs);
avito_check_test($ym['codes']['TNVED'] === ['0123456789'] && $ym['codes']['OKPD2'] === ['29.32.30.000'], 'Yandex classification lost its meaning.');
avito_check_test($ym['documents'][0]['kind'] === 'Declaration', 'Yandex declaration was not recognized.');

mp_identity_save($missing, 'ozon', '123456', 'FIXTURE-4', '');
mp_identity_save($missing, 'ymarket', '123:offer', 'FIXTURE-4', '');
mp_save_product_facts($missing, 'ozon', '123456', $ozonFacts);
mp_save_product_facts($missing, 'ymarket', '123:offer', $ym);
$recovered = avito_catalog(null, true)[$missing];
avito_check_test($recovered['in_feed'] && $recovered['ad']['TestCustomTnCode'] === '0123456789', 'Two linked marketplaces did not supply the missing codes.');
avito_check_test(str_contains($recovered['ad']['Declaration'], '00002') && !str_contains($recovered['ad']['Declaration'], '00003'), 'Expired Ozon document leaked into XML.');
mp_save_product_facts($missing, 'ozon', '123456', mp_product_facts([], ['TNVED' => '1111111111']), false, false);
$conflict = avito_catalog(null, true)[$missing];
avito_check_test(!$conflict['in_feed'] && str_contains(implode(' ', $conflict['problems']), 'Разные значения'), 'Conflicting sources should block the outgoing row.');
avito_check_test(count(mp_product_sources([$missing])[$missing]['ozon']['documents']) === 2, 'Partial Ozon refresh erased existing documents.');
setting_save('avito_product_codes', [$missing => ['sku'=>'FIXTURE-4', 'TNVED'=>'0123456789', 'OKPD2'=>'29.32.30.000']]);
avito_settings_save(['enabled' => true, 'auto_trigger' => true]);
$autoFeed = avito_feed_build();
avito_check_test(avito_auto_upload_due(avito_settings(), $autoFeed), 'A newly eligible product was not queued.');
setting_save('avito_upload_last', ['ts'=>time(),'built_dirty'=>$autoFeed['built_dirty']]);
avito_check_test(!avito_auto_upload_due(avito_settings(), $autoFeed), 'Accepted feed should not queue a second request.');
q("UPDATE mp_product_ids SET retired=1 WHERE market='ozon' AND product_id=?", [$missing]);
avito_check_test(!isset(mp_product_sources([$missing])[$missing]['ozon']), 'Unlinked data leaked into the product.');
$tree = [['name' => 'Транспорт', 'nested' => [
  ['name' => 'Запчасти и аксессуары', 'nested' => [['name' => 'Новый раздел', 'slug' => 'new-parts']]],
  ['name' => 'Другой раздел', 'slug' => 'unrelated'],
]]];
avito_check_test(array_keys(avito_parts_leaves($tree)) === ['new-parts'], 'Category discovery escaped the spare parts branch.');
setting_save('avito_field_schemas', []);
$withoutSchema = avito_catalog(null, true)[$missing];
avito_check_test(!$withoutSchema['in_feed'] && str_contains(implode(' ', $withoutSchema['problems']), 'нет схемы XML'), 'Unknown category schema was treated as ready.');
// Only active rules in the category can block the product.
setting_save('avito_product_codes', []);
$optional = [$fields[0], $field('OptionalTnved', 'ТН ВЭД'), $field('Certificate', 'Номер сертификата')];
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => $optional]]);
q("UPDATE products SET cert_no='' WHERE id=?", [$missing]);
$optionalRow = avito_catalog(null, true)[$missing];
avito_check_test(!$optionalRow['problems'], 'Optional data blocked the product: ' . implode('; ', $optionalRow['problems']));

$required = [$fields[0], $field('TNVED', 'ТН ВЭД', true), $field('Certificate', 'Номер сертификата')];
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => $required]]);
$latest = mp_product_facts(['ОЕМ-номер' => 'YZ-412345'], ['TNVED' => '8765432100']);
mp_save_product_facts($missing, 'ymarket', '123:offer', $latest);
q("UPDATE products SET oem='' WHERE id=?", [$missing]);
$replacement = avito_catalog(null, true)[$missing];
avito_check_test($replacement['in_feed'] && $replacement['ad']['TNVED'] === '8765432100', 'Fresh matching source value did not replace the earlier value.');
avito_check_test($replacement['oem_info']['original'] === 'YZ-412345', 'OEM from linked marketplace was lost.');

mp_save_product_payloads($missing, 'ymarket', '123:offer', ['offer' => [
  'authorization' => 'never-store', 'regulatory' => ['fields' => [1, 2, 3]],
  'url' => 'https://market.yandex.ru/card/1?access_token=never-store',
]]);
$data = mp_product_payloads($missing, 'ymarket')['ymarket']['offer']['data'];
avito_check_test($data['regulatory']['fields'] === [1, 2, 3] && !str_contains(json_encode($data), 'never-store'), 'Raw product data was lost or a credential was stored.');

$attributes = mp_structured_product_attributes(['classification' => ['TNVEDCode' => ['value' => '8777777777']]]);
$attributes = mp_merge_named_values($attributes, mp_labelled_product_fields("<p>**Код ОКПД 2:** 29.32.30.000</p>"));
$got = mp_product_facts($attributes);
avito_check_test($got['codes']['TNVED'] === ['8777777777'] && $got['codes']['OKPD2'] === ['29.32.30.000'], 'Nested or explicitly labelled classification was not read.');

$ymLink = 'https://market.yandex.ru/card/gazovyy-upor/900111';
$oldYm = mp_ymarket_offer_id('123', 'old-article');
$newYm = mp_ymarket_offer_id('123', 'new-article');
mp_link_set($good, 'ymarket', $ymLink);
mp_identity_save($good, 'ymarket', $oldYm, 'old-article', $ymLink);
mp_save_product_facts($good, 'ymarket', $oldYm, mp_product_facts(['trade-ean' => ['4006381333931']]));
mp_save_product_payloads($good, 'ymarket', $oldYm, ['offer' => ['offerId' => 'old-article', 'fields' => ['a']]]);
$newCard = ['new-article', '', ['trade-ean'=>['4006381333931']], [], 'Газовый упор', '', $ymLink, '', $newYm];
$oldCard = $newCard;
$oldCard[0] = 'old-article';
$oldCard[8] = $oldYm;
avito_check_test(mp_ymarket_renames('123', [$newCard, $oldCard]) === [], 'Two coexisting variants were treated as a rename.');
$unknown = $newCard;
$unknown[2] = ['trade-ean'=>['4006381333930']];
avito_check_test(mp_ymarket_renames('123', [$unknown]) === [], 'An invalid GTIN was used to merge products.');
$renames = mp_ymarket_renames('123', [$newCard]);
avito_check_test(isset($renames[$newYm]), 'Verified Yandex rename was not recognized.');
db()->beginTransaction();
mp_apply_ymarket_rename($renames[$newYm], $newYm, 'new-article');
db()->commit();
avito_check_test((int)mp_resolve_product('ymarket', $newYm, 'new-article', $ymLink)['id'] === $good, 'Yandex relink changed the product ID.');
avito_check_test(mp_product_payloads($good, 'ymarket')['ymarket']['offer']['data']['fields'] === ['a'], 'Rename dropped previously stored source data.');

mp_identity_save($good, 'ozon', '1234', 'old-article', '');
avito_check_test(mp_resolve_product('ozon', '1234', 'FIXTURE-2', '')['id'] === $good, 'A renamed Ozon article hijacked another product.');
avito_check_test(avito_items([$good])[$good]['ad_id'] === avito_item_id($good), 'Marketplace rename changed the Avito ID.');
$declined = mp_document_record('ЕАЭС RU Д-TEST.AA01.00123', 'Declaration', '', 'declined');
$approved = mp_document_record('ЕАЭС RU Д-TEST.AA01.00123', 'Declaration', '', 'approved');
$generic = mp_document_record('ЕАЭС RU Д-TEST.AA01.00123', 'Declaration');
avito_check_test(mp_merge_documents([$approved], [$declined, $generic])[0]['status'] === 'declined',
  'An old approval or generic field hid a newly reported rejection.');
echo "OK: catalogue export, schema requirements, raw product payloads, codes, conflicts and stable marketplace identities\n";

$checkbox = [
  'tag' => 'DocumentExemption', 'label' => 'Документы не нужны', 'feed_format' => ['xml'],
  'content' => [['field_type' => 'checkbox', 'required' => true,
    'values' => [['value' => 'Документы не нужны — подтверждаю']]]],
  'children' => [['tag' => 'Option']],
];
$batchFields = array_merge($fields, [$checkbox, ['tag' => 'CompatibleCars', 'label' => 'Совместимые автомобили']]);
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => $batchFields]]);
$batch = [];
$expected = [];
$batchSources = ['wb', 'ozon', 'ymarket'];
$suppliedCertificate = 'ЕАЭС RU С-TEST.АА01.00001';
for ($i = 1; $i <= 300; $i++) {
  $sku = 'BATCH-' . $i;
  $id = $create($sku, false, 'Газовые упоры крышки багажника Stellox усиленные для Ford Focus II', 'OEM-BATCH-' . $i, $i . ' шт.');
  q("UPDATE products SET cert_no='' WHERE id=?", [$id]);
  $market = $batchSources[($i - 1) % count($batchSources)];
  $externalId = $market === 'ymarket' ? mp_ymarket_offer_id('123', $sku) : (string)(998000 + $i);
  mp_identity_save($id, $market, $externalId, $sku, '');
  $codes = ['TNVED' => '8708990000', 'OKPD2' => $i === 300 ? '' : '29.32.30.000'];
  mp_save_product_facts($id, $market, $externalId, mp_product_facts([], $codes, [
    mp_document_record($suppliedCertificate, 'Certificate', '', 'approved'),
  ]));
  $batch[] = $id;
  $expected[avito_item_id($id)] = [$sku, 'OEM-BATCH-' . $i];
}
$sample = $batch[0];
q('DELETE FROM compat WHERE product_id=?', [$sample]);
$completeCodes = ['TNVED' => '8708990000', 'OKPD2' => '29.32.30.000'];
$fitAttrs = ['Совместимые автомобили' => ['Ford Focus II (2005–2010)', 'Автомобиль без подтверждённой модели']];
mp_save_product_facts($sample, 'wb', '998001', mp_product_facts($fitAttrs, $completeCodes, [
  mp_document_record($suppliedCertificate, 'Certificate', '', 'approved'),
  mp_document_record('ЕАЭС RU Д-TEST.AA01.00124', 'Declaration', '', 'approved', '2099-12-31'),
]));
avito_touch();
$sourceFit = products_all(true, true, [$sample])[$sample]['compat'];
avito_check_test(count($sourceFit) === 1 && $sourceFit[0]['year_from'] === 2005 && $sourceFit[0]['year_to'] === 2010,
  'Named source compatibility was not resolved, or an unknown vehicle was guessed.');
avito_check_test(count(avito_cars(['compat' => $sourceFit])) > 0, 'Market vehicle was not resolved in the Avito reference.');
setting_save('avito_no_documents', [$sample => ['sku' => 'BATCH-1', 'confirmed' => true]]);
$unconfirmed = avito_catalog([$sample], true)[$sample];
avito_check_test(!isset($unconfirmed['ad']['DocumentExemption']) && $unconfirmed['problems'], 'A legacy record or provider value was used as fresh consent.');

avito_check_test(avito_save_documents_confirmation($batch, 1, true) === 300, 'Bulk confirmation did not cover the whole selected batch.');
$full = avito_catalog(null, true);
avito_check_test(!isset($full[$batch[299]]['ad']['OKPD2']) && !$full[$batch[299]]['in_feed'], 'Missing required data escaped validation.');
avito_check_test(isset($full[$sample]['ad']['CompatibleCars']), 'Checked marketplace fit is missing from outgoing data.');
$feed = avito_feed_build();
$xml = simplexml_load_file($feed['file']);
$seen = [];
foreach ($xml->Ad as $entry) {
  $adId = (string)$entry->Id;
  if (!isset($expected[$adId])) continue;
  avito_check_test(!isset($seen[$adId]), 'Duplicate ID in the batch.');
  $seen[$adId] = true;
  avito_check_test([(string)$entry->PartNumber, (string)$entry->OriginalNumber] === $expected[$adId], 'A batch article was confused with OEM.');
  avito_check_test((string)$entry->DocumentExemption->Option === 'Документы не нужны — подтверждаю' &&
    (string)$entry->TestCustomTnCode === '8708990000' && (string)$entry->OKPD2 === '29.32.30.000' &&
    (string)$entry->Certificate === 'ЕАЭС RU С-TEST.АА01.00001' &&
    str_contains((string)$entry->Title, 'Ford Focus II'), 'A required XML value was lost from a ready item.');
  if ($adId === avito_item_id($sample)) {
    avito_check_test((string)$entry->Declaration === 'ЕАЭС RU Д-TEST.AA01.00124' && (string)$entry->CompatibleCars->CompatibleCar->Make === 'Ford',
      'The document or resolved vehicle was lost alongside the checkbox.');
  }
}
avito_check_test(count($seen) === 299 && !isset($seen[avito_item_id($batch[299])]), 'Batch count or missing-field isolation is wrong.');

$savedTags = [];
foreach ($expected as $adId => $_) {
  $savedTags[$adId] = ['TestCustomTnCode' => 'TNVED', 'DocumentExemption' => 'NoDocuments', 'Declaration' => 'Declaration'];
}
$fileHash = hash_file('sha256', $feed['file']);
$savedRows = avito_audit_saved_xml($feed['file'], $savedTags);
avito_check_test(count($savedRows) === 299 && !isset($savedRows[avito_item_id($batch[299])]),
  'Stored XML audit counted a missing or blocked listing.');
$sampleSaved = $savedRows[avito_item_id($sample)];
avito_check_test($sampleSaved['TNVED']['TestCustomTnCode'] === '8708990000'
  && $sampleSaved['NoDocuments']['DocumentExemption'] === 'Документы не нужны — подтверждаю'
  && $sampleSaved['Declaration']['Declaration'] === 'ЕАЭС RU Д-TEST.AA01.00124',
  'Stored XML audit did not read an alias, a checkbox or a document.');
avito_check_test(hash_file('sha256', $feed['file']) === $fileHash, 'Audit modified the stored XML.');
$invalid = $testDir . '/invalid-feed.xml';
file_put_contents($invalid, '<Ads><Ad><Id>A</Id></Ad><Ad><Id>A</Id></Ad></Ads>');
avito_check_test(avito_audit_saved_xml($invalid, []) === null, 'Duplicate IDs were accepted in the stored XML audit.');
file_put_contents($invalid, '<Ads><Ad><Id>A</Id></Ad>');
avito_check_test(avito_audit_saved_xml($invalid, []) === null, 'A partial XML was reported as complete.');
echo "OK: read-only audit of current stored XML, aliases, blocked ads and invalid files\n";

q('UPDATE avito_items SET avito_status=? WHERE product_id=?', ['active', $sample]);
$oldContext = $full[$sample]['document_context'];
mp_save_product_facts($sample, 'wb', '998001', mp_product_facts($fitAttrs, $completeCodes, [
  mp_document_record($suppliedCertificate, 'Certificate', '', 'approved'),
  mp_document_record('ЕАЭС RU Д-TEST.AA01.00124', 'Declaration', '', 'declined'),
]));
avito_touch();
$stale = avito_catalog([$sample], true)[$sample];
avito_check_test(!isset($stale['ad']['DocumentExemption']) && !isset($stale['ad']['Declaration']) && $stale['document_context'] !== $oldContext,
  'Changed documentation did not invalidate the confirmation.');
try {
  avito_save_documents_confirmation([$sample], 1, true, $oldContext);
  throw new RuntimeException('An outdated confirmation request was accepted.');
} catch (DomainException $expectedError) {}
try {
  avito_feed_file();
  throw new RuntimeException('The old statement escaped through the retained XML.');
} catch (AvitoDocumentGuard $expectedError) {}
avito_save_documents_confirmation([$sample], 1, true, $stale['document_context']);
avito_feed_build();

$scalar = $field('NoDocuments', 'Документы не нужны', true);
$scalar['content'][0]['field_type'] = 'select';
$scalar['content'][0]['values'] = [['value' => 'Нет'], ['value' => 'Да']];
$certificate = $field('Certificate', 'Номер сертификата', true);
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => [$scalar, $certificate]]]);
mp_save_product_facts($sample, 'wb', '998001', mp_product_facts($fitAttrs, $completeCodes, [
  mp_document_record($suppliedCertificate, 'Certificate', '', 'declined'),
]));
mp_identity_save($sample, 'ozon', '998501', 'BATCH-1', '');
mp_save_product_facts($sample, 'ozon', '998501', mp_product_facts(['Номер сертификата' => $suppliedCertificate]));
avito_save_documents_confirmation([$sample], 1, true);
$scalarRow = avito_catalog([$sample], true)[$sample];
avito_check_test($scalarRow['ad']['NoDocuments'] === 'Да' && !$scalarRow['in_feed'] &&
  str_contains(implode(' ', $scalarRow['problems']), 'Номер сертификата'), 'Confirmation bypassed another applicable required field.');
avito_save_documents_confirmation([$sample], 1, false);
avito_check_test(!isset(avito_catalog([$sample], true)[$sample]['ad']['NoDocuments']), 'Revoked confirmation is still present.');
echo "OK: 300-item batch, 299 unique complete XML ads, missing-code block, marketplace compatibility and document confirmation\n";

$optionalCodeFields = [$field('TNVED', 'ТН ВЭД ЕАЭС'), $field('OKPD2', 'ОКПД 2')];
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => $optionalCodeFields]]);
$reported = $batch[299];
avito_check_test(!avito_catalog([$reported], true)[$reported]['in_feed'], 'Store policy must prevent incomplete code pairs before the first report.');
q('UPDATE avito_items SET messages=? WHERE product_id=?', [json_encode([
  ['type' => 'error', 'title' => 'Скрыто: добавьте коды товара'],
], JSON_UNESCAPED_UNICODE), $reported]);
$reportedRow = avito_catalog([$reported], true)[$reported];
avito_check_test(!$reportedRow['in_feed'] && str_contains(implode(' ', $reportedRow['problems']), 'ОКПД 2'),
  'An explicit requirement from the Avito report allowed incomplete XML.');
$reportedSku = $reportedRow['p']['sku'];
mp_save_product_facts($reported, 'ymarket', mp_ymarket_offer_id('123', $reportedSku), mp_product_facts([], $completeCodes));
avito_check_test(avito_catalog([$reported], true)[$reported]['in_feed'], 'Old report blocked a corrected XML record.');
echo "OK: explicit requirements from Avito reports block incomplete ads and allow corrected ads\n";

$publicId = $batch[2];
$publicCard = avito_catalog([$publicId], true)[$publicId]['p'];
$publicFields = product_public_specs($publicCard);
avito_check_test($publicFields['trade-tnved'][1] === '8708990000' && $publicFields['trade-okpd2'][1] === '29.32.30.000',
  'Imported product codes did not reach the public card.');
avito_check_test(product_public_documents($publicCard)[0]['number'] === $suppliedCertificate,
  'Imported certificate did not reach the public card.');
$declinedForPublic = avito_catalog([$sample], true)[$sample]['p'];
avito_check_test(!product_public_documents($declinedForPublic), 'Declined certificate was displayed in the public card.');
echo "OK: validated marketplace codes and documents on the public product page\n";

$technical = mp_structured_product_attributes(['compliance' => [
  'certificateNumber' => 'ЕАЭС RU С-TEST.АА01.01991', 'declarationNumber' => 'ЕАЭС RU Д-TEST.AA01.01992',
  'productMarkingCode' => '4605690182345',
]]);
$technicalFacts = mp_product_facts($technical);
avito_check_test(array_column($technicalFacts['documents'], 'kind') === ['Certificate', 'Declaration'],
  'Explicit API document-number fields were not recognized.');
$publicCard['_mp_sources'] = ['ozon' => $technicalFacts];
avito_check_test(avito_marking_value($publicCard, 'Код маркировки') === '4605690182345',
  'Explicit API product marking did not reach the XML field resolver.');
$publicCard['_mp_sources']['wb'] = mp_product_facts(['Код маркировки' => '4605690182346']);
avito_check_test(avito_marking_value($publicCard, 'Код маркировки') === null, 'Conflicting marking codes were treated as verified.');
avito_check_test(products_all(true, true, [$sample], false)[$sample]['compat'] === [] &&
  count(products_all(true, false, [$sample])[$sample]['compat']) === 1, 'Admin attention mode corrupted the compatibility view.');
echo "OK: explicit API document and marking fields, conflicting codes and isolated admin catalogue loads\n";

$availability = [
  'tag' => 'Axles', 'label' => 'Оси установки', 'feed_format' => ['xml'],
  'content' => [['field_type' => 'checkbox', 'required' => true,
    'values' => [['value' => 'Передняя'], ['value' => 'Задняя']]]],
  'children' => [['tag' => 'Option']],
];
$width = $field('FrontWidth', 'Ширина передней детали');
$width['content'][0]['data_type'] = 'integer';
$width['content'][0]['dependencies'] = [
  ['action' => 'required', 'pairs' => [['clause' => 'filled', 'source_field_tag' => 'Axles']]],
];
$choiceFields = [$width, $availability];
$sourceProduct = $publicCard;
$sourceProduct['_mp_sources'] = [
  'wb' => mp_product_facts(['Оси установки' => ['задняя', 'передняя']]),
  'ozon' => mp_product_facts(['Axles' => ['Передняя', 'Задняя']]),
];
$choice = avito_schema_apply($sourceProduct, [], $choiceFields, [], ['original' => ''], [], [], false);
avito_check_test($choice['ad']['Axles'] === ['Передняя', 'Задняя'] && str_contains(implode(' ', $choice['problems']), 'Ширина передней детали'),
  'Marketplace checkbox did not activate the dependent required field.');
$sourceProduct['_mp_sources']['wb'] = mp_product_facts(['Оси установки' => ['Задняя', 'Передняя'], 'Ширина передней детали' => '45']);
$choice = avito_schema_apply($sourceProduct, [], $choiceFields, [], ['original' => ''], [], [], false);
avito_check_test($choice['ad']['FrontWidth'] === '45' && !$choice['problems'], 'Corrected attribute did not clear the dependency error.');
$sourceProduct['_mp_sources']['ozon'] = mp_product_facts(['Axles' => 'Задняя']);
$choice = avito_schema_apply($sourceProduct, [], $choiceFields, [], ['original' => ''], [], [], false);
avito_check_test(!isset($choice['ad']['Axles']) && $choice['problems'], 'Conflicting checkbox sets were silently combined.');
echo "OK: multiple marketplace values, Avito option spelling, dependencies and conflict handling\n";

$nested = mp_structured_documents(['certification' => ['documents' => ['items' => [[
  'document_type' => 'declaration', 'document_number' => $generic['number'], 'valid_until' => '2001-01-01',
]]]]]);
$merged = mp_product_facts(['Номер декларации' => $generic['number']], [], $nested);
avito_check_test(($merged['documents'][0]['expires'] ?? '') === '2001-01-01' &&
  !avito_documents(['_mp_sources'=>['wb'=>$merged]]), 'A plain duplicate restored an expired document.');
mp_save_product_payloads($good, 'ozon', '1234', ['certificates_partial'=>[['id'=>123]]]);
mp_save_product_payloads($good, 'ozon', '1234', ['certificates'=>[]]);
avito_check_test(!isset(mp_product_payloads($good, 'ozon')['ozon']['certificates_partial']), 'Old partial response remained after full import.');
echo "OK: document expiry retained and superseded partial response cleared\n";

$core=['Title'=>'Газовый упор Hyundai Tucson','Description'=>'Описание детали','Images'=>['https://avto-m.example/p.jpg']];
$ambiguous=array_map(static fn($tag)=>['tag'=>$tag,'content'=>[['field_type'=>'input'],['field_type'=>'input']]],array_keys($core));
$resolved=avito_schema_apply($sourceProduct, [], $ambiguous, $core, ['original'=>''], [], [], false);
avito_check_test($resolved['ad']===$core,'Overlapping schema rules erased the core listing.');
$writer=new XMLWriter();
$writer->openMemory();
avito_xml_ad($writer,$resolved['ad']);
$written=simplexml_load_string($writer->outputMemory());
avito_check_test((string)$written->Title===$core['Title'] && (string)$written->Description===$core['Description'] &&
  (string)$written->Images->Image['url']===$core['Images'][0],'Incomplete XML after applying schema.');
$wbDoc=['type'=>2,'number'=>'ЕАЭС RU Д-TEST.AA01.00977','verdict'=>['verified'=>true,'status'=>1],'endDate'=>'2099-01-01'];
foreach (['approved','expired','rejected','future'] as $state) {
  $entry=$wbDoc;
  if ($state==='expired') $entry['endDate']='2001-01-01';
  if ($state==='rejected') $entry['verdict']['verified']=false;
  if ($state==='future') $entry['startDate']='2098-01-01';
  $docs=mp_wb_documents(['documents'=>['items'=>[$entry]]]);
  $validated=avito_documents(['_mp_sources'=>['wb'=>['documents'=>$docs]]]);
  avito_check_test(isset($validated['Declaration'])===($state==='approved'),'Wrong document state: '.$state);
}
avito_check_test(!avito_dated_cars('Не подходит для: Hyundai Tucson SUV 2004-2010') &&
  !avito_dated_cars('Hyundai Tucson 2010-2012') &&
  count(avito_dated_cars('Подходят для: Volkswagen Passat B5 sedan 2000-2005'))===1,'Fitment inference is ambiguous.');
echo "OK: XML core fields, WB document verification, vehicle fitment and exclusions\n";

require_once APP_DIR.'/admin/list-cache.php';
require_once APP_DIR.'/admin/product-attention.php';
avito_catalog(null,true);
$first = admin_avito_list();
$warm = admin_avito_list();
avito_check_test(count($first) === count($warm) && $first[$sample]['st'] === $warm[$sample]['st'], 'Warm status mismatch');
$generation = fn() => q_val('SELECT token FROM catalog_generation WHERE id=1');
$initial = $generation();
q('UPDATE products SET views=views+1 WHERE id=?',[$sample]);
avito_check_test($initial === $generation(), 'Pageviews caused cache invalidation');
db()->beginTransaction();
q('UPDATE products SET sku=? WHERE id=?',['QA-CHANGED',$sample]);
avito_check_test($initial !== $generation(), 'SKU change missed');
db()->rollBack();
avito_check_test($initial === $generation(), 'Rolled back import invalidated list');
q('UPDATE avito_items SET price_fixed=8123, title=? WHERE product_id=?',['QA title',$sample]);
avito_check_test($initial !== $generation(), 'Manual price change missed');
avito_catalog_reset();
$updated = admin_avito_list()[$sample];
avito_check_test((int)$updated['item']['price_fixed'] === 8123 && $updated['item']['title'] === 'QA title', 'Stale admin listing');
$initial = $generation();
setting_save('product_attention.'.$sample,['sku'=>1]);
avito_check_test($initial !== $generation(), 'Dismissed issue did not invalidate list');
$allowed = array_fill_keys(array_merge(range(1,100),['Large Brand','LARGE BRAND','Other Brand']),true);
avito_check_test(avito_schema_option('large brand',$allowed) === null && avito_schema_option('other brand',$allowed) === 'Other Brand','Dictionary lookup changed');
echo "OK: admin list cache, price, title, SKU, settings, rollback, view counters and dictionary lookup\n";

$ozFields = [
  ['id'=>22232,'values'=>[['dictionary_value_id'=>123,'value'=>'4016995709 - Изделия из резины']]],
  ['id'=>23541,'values'=>[['value'=>'29.32.30.210 — Подвески']]],
  ['id'=>123,'values'=>[['value'=>'0000000000']]],
];
$expectedCodes = ['TNVED'=>['4016995709'],'OKPD2'=>['29.32.30.210']];
avito_check_test(mp_ozon_classifications($ozFields)===$expectedCodes, 'Ozon numeric attributes');
avito_check_test(!mp_ozon_classifications([['id'=>22232,'values'=>[['dictionary_value_id'=>1234567890]]]]),'Ozon dictionary ID used as a code');
$oid = $create('QA-OZ-NUMERIC',false,'Втулка подвески','TEST-31231');
mp_identity_save($oid,'ozon','7777777777','QA-OZ-NUMERIC','');
mp_save_product_facts($oid,'ozon','7777777777',mp_product_facts([]),false,false);
foreach (['8888888888','7777777777'] as $external) {
  mp_save_product_payloads($oid,'ozon','7777777777',['attributes'=>['id'=>$external,'attributes'=>$ozFields]]);
  $source=mp_product_sources([$oid])[$oid]['ozon'];
  avito_check_test(($source['codes']===$expectedCodes)===($external==='7777777777'),'Cached Ozon codes crossed an identity boundary');
}
mp_save_product_facts($oid,'ozon','7777777777',mp_product_facts([]),true,true);
avito_check_test(!mp_product_sources([$oid])[$oid]['ozon']['codes']['TNVED'],'Complete removal resurrected an old code');
$sectionCars = avito_dated_cars("Подходит для:\nAUDI — АУДИ:\nA2 2000–2005\nA2 2000–2005\nНе подходит для:\nHyundai Tucson (JM) SUV 2004-2010");
avito_check_test(count($sectionCars)===1 && $sectionCars[0]['Model']==='A2','Bilingual make, repeated rows or excluded section');
$gallery = [
 ['id'=>101,'ext'=>'cdn','file'=>'https://basket-01.wbbasket.ru/vol1/part1/1001/images/big/1.webp'],
 ['id'=>102,'ext'=>'cdn','file'=>'https://basket-02.wbbasket.ru/vol1/part1/1001/images/c516x688/1.jpg'],
 ['id'=>103,'ext'=>'cdn','file'=>'https://basket-02.wbbasket.ru/vol1/part1/1001/images/big/2.webp'],
 ['id'=>104,'ext'=>'cdn','file'=>'https://basket-02.wbbasket.ru/vol1/part1/1001/images/big/3.webp'],
];
$red = '0100'.str_repeat('ff0000',256);
$blue = '0100'.str_repeat('0000ff',256);
avito_check_test(array_column(product_gallery_unique($gallery,[101=>$red,103=>$red,104=>$blue]),'id')===[101,104],'CDN duplicate, identical pixels or distinct angle');
$old=$gallery[0];$new=$gallery[3];$new['id']=$old['id'];
avito_check_test(avito_photo_url($old)!==avito_photo_url($new) && avito_photo_cache_path($old)!==avito_photo_cache_path($new),'Stale JPEG cache key');
q('INSERT OR REPLACE INTO photo_fingerprints(photo_id,signature,retry_at) VALUES (?,?,0)',[$photoId,$red]);
q('UPDATE photos SET file=? WHERE id=?',['replacement',$photoId]);
avito_check_test(!gallery_fingerprints([$photoId]), 'Stale signature after photo replacement');
echo "OK: Ozon fallback and identity, compatibility sections, photo deduplication and invalidation\n";

$published = $create('QA-REPUBLISH', true, 'Тест обновления упора', 'UNIQUE-REPUBLISH');
setting_save('avito_field_schemas',[$leaf['slug']=>['at'=>now(),'fields'=>[$field('Title','Название'), $field('Price','Цена'), $field('NoDocuments','Документы не нужны')]]]);
q("UPDATE avito_items SET avito_status='active', avito_id=890123, in_feed=1 WHERE product_id=?",[$published]);
$publishedRow=avito_catalog([$published],true)[$published];
$snapshot=[$published=>substr($publishedRow['document_context'],0,24)];
avito_check_test(avito_save_documents_confirmation([$published],1,true,$snapshot)===1,'Published selection could not confirm documents');
try {
  avito_save_documents_confirmation([$published],1,true,[$published=>'stale']);
  throw new RuntimeException('Stale documents accepted');
} catch (DomainException $expectedError) {}
$publishedRow=avito_catalog([$published],true)[$published];
$stableId=$publishedRow['ad']['Id'];
q('UPDATE avito_items SET price_fixed=1960 WHERE product_id=?',[$published]);
$edited=avito_catalog([$published],true)[$published];
avito_check_test($edited['ad']['Id']===$stableId && (int)$edited['ad']['Price']===1960 && (int)$edited['item']['avito_id']===890123,'Listing identity changed on update');
echo "OK: published document confirmation, stale selection rejected, price updated under existing listing ID\n";

$initial=$generation();
setting_save('avito_cron_last',['finished'=>now()]);
setting_save('shop.17.avito_sync',['items'=>42]);
q('UPDATE avito_items SET status_at=? WHERE product_id=?',[now(),$published]);
avito_check_test($initial===$generation(),'Heartbeat or identical status invalidated list');
q('UPDATE avito_items SET avito_status=? WHERE product_id=?',['changed',$published]);
avito_check_test($initial!==$generation(),'Changed status ignored');
$fit=['_mp_sources'=>[['attributes'=>['Марка автомобиля'=>['Hyundai'],'Модель автомобиля'=>['Elantra IV (HD)']]]]];
avito_check_test((avito_seller_cars($fit)[0]['Model']??'')==='Elantra','Structured generation not matched');
avito_check_test(!avito_cars($fit+['compat'=>[['make_name'=>'Ford','model_name'=>'Focus']]]),'Overrode manual compatibility');
avito_check_test(!avito_seller_cars(['name'=>'Не подходит Ford Focus 3']),'Excluded model matched');
avito_check_test(!avito_seller_cars(['name'=>'Ford Focus 3']),'Ambiguous generation matched');
echo "OK: background cache stability, status updates, ambiguous and manual fitment\n";
