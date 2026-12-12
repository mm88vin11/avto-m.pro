<?php
if (!defined('AVTOM')) exit;

/** Ozon Seller OpenAPI product attributes and certificate links. */
function mp_ozon_attributes(array $card, array $names): array {
  $attrs = [];
  $groups = [(array)($card['attributes'] ?? [])];
  foreach ($card['complex_attributes'] ?? [] as $group) $groups[] = (array)($group['attributes'] ?? []);
  foreach ($groups as $group) foreach ($group as $field) {
    $id = (int)($field['id'] ?? $field['attribute_id'] ?? 0);
    if (!$id) continue;
    $name = $names[$id] ?? [85=>'Бренд',4191=>'Описание',7324=>'Оригинальный номер OEM',4389=>'Страна производства'][$id] ?? 'Ozon · характеристика №' . $id;
    $attrs[$name] = array_values(array_unique(array_merge($attrs[$name] ?? [], mp_fact_values($field['values'] ?? []))));
  }
  foreach ($card['attributes_with_defaults'] ?? [] as $field) {
    $id = (int)($field['id'] ?? 0);
    if (!$id) continue;
    $name = $names[$id] ?? 'характеристика №' . $id;
    $attrs['Ozon · по умолчанию: ' . $name] = mp_fact_values($field['values'] ?? []);
  }
  $attrs['trade-ean'] = $card['barcodes'] ?? $card['barcode'] ?? [];
  foreach (['depth' => 'package-length', 'height' => 'package-height', 'width' => 'package-width', 'weight' => 'package-weight'] as $name => $code) {
    $unit = $name === 'weight' ? ($card['weight_unit'] ?? '') : ($card['dimension_unit'] ?? '');
    $unit = strtr((string)$unit, ['mm' => 'мм', 'cm' => 'см', 'kg' => 'кг', 'g' => 'г']);
    if ($unit && !empty($card[$name])) $attrs[$code] = product_dimension_amount($card[$name] . ' ' . $unit, PRODUCT_DIMENSIONS[$code][1]);
  }
  return $attrs;
}

function mp_ozon_certificates(string $base, array $headers, array &$payloads = [], array &$byProduct = []): array {
  $failures = [];
  for ($page = 1; $page <= 100; $page++) {
    $result = mp_http('POST', $base . '/v1/product/certificate/list', $headers, ['page' => $page, 'page_size' => 1000])['result'] ?? [];
    if (!is_array($result['certificates'] ?? null)) throw new RuntimeException('Ozon не вернул список документов.');
    foreach ($result['certificates'] as $certificate) {
      $id = mp_external_id($certificate['certificate_id'] ?? '');
      try {
        if ($id === '') throw new RuntimeException('Документ Ozon без ID. Привязки неполные.');
        $kind = match (strtolower((string)($certificate['type_code'] ?? ''))) {
          'certificate_of_conformity' => 'Certificate',
          'declaration' => 'Declaration',
          default => '',
        };
        $record = mp_document_record((string)($certificate['certificate_number'] ?? ''), $kind, '', strtolower(trim((string)($certificate['status_code'] ?? ''))), (string)($certificate['expire_date'] ?? ''));
        // Other document types are kept for review, even if a number looks like a declaration.
        if ($record && !$kind) $record['kind'] = '';
        $last = '';
        $seenProducts = [];
        $expected = (int)($certificate['products_count'] ?? 0);
        for ($batch = 0; $batch < 100; $batch++) {
          $body = ['certificate_id' => (int)$id, 'limit' => 1000];
          if ($last !== '') $body['last_id'] = (int)$last;
          $resultLinks = mp_http('POST', $base . '/v1/product/certificate/products/list', $headers, $body)['result'] ?? [];
          $links = $resultLinks['items'] ?? null;
          $expected = max($expected, (int)($resultLinks['count'] ?? 0));
          if (!is_array($links)) throw new RuntimeException('Ozon не вернул товарные привязки документов.');
          foreach ($links as $link) {
            $productId = mp_external_id($link['product_id'] ?? '');
            if (!$productId) throw new RuntimeException('В привязке нет ID товара.');
            $seenProducts[$productId] = true;
            $payloads[$productId][] = ['certificate' => $certificate, 'binding' => $link];
            if (!$record) continue;
            $doc = $record;
            if (!empty($certificate['issue_date'])) $doc['starts'] = mp_fact_text($certificate['issue_date']);
            $status = strtolower(trim((string)($link['product_status_code'] ?? '')));
            if ($status !== 'approved') $doc['status'] = 'link:' . ($status ?: 'unknown');
            $byProduct[$productId][] = $doc;
          }
          if (count($links) < 1000 && count($seenProducts) >= $expected) break;
          if (!$links) throw new RuntimeException('Документ Ozon №' . $id . ': получено привязок ' . count($seenProducts) . ' из ' . $expected . '.');
          $next = mp_external_id(end($links)['product_id'] ?? '');
          if ($next === '' || $next === $last || $batch === 99) throw new RuntimeException('Не удалось дочитать товары документа Ozon.');
          $last = $next;
        }
      } catch (RuntimeException $error) {
        if ($error->getCode() === 429 || count($failures) >= 5) throw $error;
        $failures[] = ($id !== '' ? 'ID ' . $id . ' · ' : '') . $error->getMessage();
      }
    }
    $pages = (int)($result['page_count'] ?? 0);
    if ($pages ? $page >= $pages : count($result['certificates']) < 1000) {
      if ($failures) throw new RuntimeException(implode('; ', $failures));
      return $byProduct;
    }
  }
  throw new RuntimeException('Не удалось дочитать список документов Ozon.');
}

function mp_ozon_product_details(string $base, array $headers, array $offerIds, array &$errors): array {
  $names = [];
  $out = [];
  foreach (array_chunk($offerIds, 100) as $chunk) {
    try {
      $response = mp_http('POST', $base . '/v4/product/info/attributes', $headers, [
        'filter' => ['offer_id' => array_map('strval', $chunk), 'visibility' => 'ALL'], 'limit' => 100,
      ]);
      if (!is_array($response['result'] ?? null)) throw new RuntimeException('Ozon не вернул характеристики товаров.');
    } catch (RuntimeException $error) {
      $errors[] = 'Ozon · характеристики: ' . $error->getMessage();
      continue;
    }
    foreach ($response['result'] as $card) {
      $category = (int)($card['description_category_id'] ?? 0);
      $type = (int)($card['type_id'] ?? 0);
      $key = $category . ':' . $type;
      if ($category && $type && !isset($names[$key])) {
        try {
          $request = ['description_category_id' => $category, 'type_id' => $type, 'language' => 'RU'];
          $fields = mp_http('POST', $base . '/v1/description-category/attribute', $headers, $request)['result'] ?? [];
          $names[$key] = array_column($fields, 'name', 'id');
          if (!$names[$key]) throw new RuntimeException('Пустой справочник характеристик. Использованы известные ID полей.');
        } catch (RuntimeException $error) {
          $names[$key] = [];
          $errors[] = 'Ozon · справочник ' . $key . ': ' . $error->getMessage();
        }
      }
      $offer = (string)($card['offer_id'] ?? '');
      if ($offer !== '') $out[$offer] = ['card' => $card, 'attrs' => mp_ozon_attributes($card, $names[$key] ?? []), 'complete' => !empty($names[$key])];
    }
  }
  return $out;
}

/** Yandex Market offer-mappings and offer-cards values, keyed by offerId within the configured business. */
function mp_ymarket_card_facts(array $offer, array $card, array $parameters): array {
  $attrs = [];
  foreach ($offer['params'] ?? [] as $param) if (!empty($param['name'])) $attrs[$param['name']][] = $param['value'] ?? '';
  foreach ($card['parameterValues'] ?? [] as $param) {
    $id = (int)($param['parameterId'] ?? 0);
    if (!$id) continue;
    $field = $parameters[$id] ?? [];
    $name = $field['name'] ?? 'Яндекс Маркет · характеристика №' . $id;
    $value = $param['value'] ?? (array_column((array)($field['values'] ?? []), 'value', 'id')[$param['valueId'] ?? 0] ?? '');
    if ($value !== '') $attrs[$name][] = $value;
  }
  $attrs['trade-ean'] = $offer['barcodes'] ?? [];
  $attrs['Артикул производителя'] = $offer['vendorCode'] ?? '';
  $attrs['Страна производства'] = $offer['manufacturerCountries'] ?? [];
  $codes = [];
  foreach ($offer['commodityCodes'] ?? [] as $row) {
    if (($row['type'] ?? '') === 'CUSTOMS_COMMODITY_CODE') $codes['TNVED'][] = $row['code'] ?? '';
    elseif (!empty($row['type'])) $attrs['Яндекс Маркет · код ' . $row['type']][] = $row['code'] ?? '';
  }
  if (empty($codes['TNVED']) && !empty($offer['customsCommodityCode'])) $codes['TNVED'] = [$offer['customsCommodityCode']];
  $docs = [];
  foreach ($offer['certificates'] ?? [] as $number) {
    if ($record = mp_document_record(mp_fact_text($number), '', '', 'listed')) $docs[] = $record;
  }
  return [$attrs, $codes, $docs];
}

function mp_ymarket_parameters(string $base, array $headers, int $category): array {
  $result = mp_http('POST', $base . '/v2/category/' . $category . '/parameters', $headers, new stdClass)['result'] ?? [];
  return array_column((array)($result['parameters'] ?? []), null, 'id');
}
