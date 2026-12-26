<?php
if (!defined('AVTOM')) exit;

/** Однозначные размеры детали из именованных характеристик, без габаритов упаковки и хода штока. */
function strut_measure_values(array $attrs, array $fields = [], bool $wb = false): array {
  $values = [];
  foreach ($attrs as $key => $raw) {
    $field = $fields[$key] ?? null;
    $name = $field['name'] ?? $key;
    $unit = $field['unit'] ?? '';
    // WB передаёт длину предмета в см, а усилие — с единицей в самом значении (например, «400 N»).
    $maximum = $wb && product_spec_label_key($name) === 'максимальнаядлинапредмета';
    if ($maximum) $name = 'Длина предмета';
    if ($wb && product_spec_label_key($name) === 'длинапредмета') $unit = 'см';
    $definition = avito_description_field($name, $unit);
    if (!$definition || !in_array($definition[0], ['Длина', 'Усилие'], true)) continue;
    [$label, $unit] = $definition;
    $code = $label === 'Длина' ? 'length' : 'force';
    foreach (mp_fact_values($raw) as $v) {
      $clean = avito_description_value($label, $unit, $v);
      if (!$clean) continue;
      [$number, $measure] = explode(' ', $clean);
      $value = (float)str_replace(',', '.', $number);
      if ($code === 'length') $value *= match (mb_strtolower($measure)) { 'м'=>1000, 'см'=>10, default=>1 };
      $value = round($value, 3);
      if ($value > 0) $values[$maximum ? 'extended' : $code][(string)$value] = $value;
    }
  }
  // Замер делается в выдвинутом положении. Длина предмета в карточке может быть округлена.
  if (isset($values['extended'])) {
    $values['length'] = $values['extended'];
    unset($values['extended']);
  }
  $result = [];
  foreach ($values as $code => $options) $result[$code] = count($options) === 1 ? reset($options) : null;
  return $result;
}

/** Только опубликованные упоры. Одна выборка уже загруженных карточек с действующей привязкой. */
function catalog_strut_measurements(): array {
  static $measurements;
  if (isset($measurements)) return $measurements;
  $measurements = [];
  $fields = product_spec_fields();
  foreach (products_all() as $id => $p) {
    if (!catalog_category_matches('struts', $p)) continue;
    $measurements[$id] = strut_measure_values($p['attrs'], $fields);
  }
  if (!$measurements) return [];
  $ids = implode(',', array_map('intval', array_keys($measurements)));
  foreach (q("SELECT c.product_id, i.shop_id, i.external_id, json_extract(c.payload,'$.attributes') AS attrs
      FROM mp_product_content c JOIN mp_product_ids i
      ON i.product_id=c.product_id AND i.market=c.market AND i.external_id=c.external_id AND i.retired=0
      WHERE c.market='wb' AND c.product_id IN ($ids)") as $row) {
    if (isset(setting_global("mp_missing_ids.{$row['shop_id']}.wb")[$row['external_id']])) continue;
    $attrs = json_decode($row['attrs'] ?? '', true);
    if (!is_array($attrs)) continue;
    $measurements[$row['product_id']] += strut_measure_values($attrs, wb:true);
  }
  return $measurements;
}
