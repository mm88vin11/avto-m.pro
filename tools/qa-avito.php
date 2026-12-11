<?php
/** Offline verification with generated test data and a representative XML schema. Run with PHP CLI. */
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../site/app/lib/bootstrap.php';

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
  $field('Warranty', 'Гарантия', true, ['xlsx']),
];
setting_save('avito_field_schemas', [$leaf['slug'] => ['at' => now(), 'fields' => $fields]]);

$create = static function (string $sku, bool $codes, string $name, string $oem, string $kit = '2 шт.') use ($catId, $brandId, $modelId, $photoId, $partAttr, $tnAttr, $okAttr): int {
  $id = q_ins('products', ['slug' => strtolower($sku), 'sku' => $sku, 'name' => $name, 'published' => 1,
    'category_id' => $catId, 'brand_id' => $brandId, 'oem' => $oem, 'kit' => $kit,
    'description' => '<p>https://example.invalid</p><p>Ключевые слова: запчасти, авто</p>']);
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
avito_check_test($ad['PartNumber'] === 'ST-12345' && $ad['OriginalNumber'] === '4M51-A406A10-AA', 'Product number and OEM were confused.');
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
echo "OK: title, description, identifiers, codes, variants, duplicate detection and XML retention\n";
