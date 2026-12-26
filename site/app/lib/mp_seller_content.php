<?php
if (!defined('AVTOM')) exit;

/** Ozon Seller OpenAPI product attributes and certificate links. */
function mp_ozon_attributes(array $card, array $names): array {
  $attrs = [];
  $defaults = mp_ozon_default_ids($card);
  $groups = [(array)($card['attributes'] ?? [])];
  foreach ($card['complex_attributes'] ?? [] as $group) $groups[] = (array)($group['attributes'] ?? []);
  foreach ($groups as $group) foreach ($group as $field) {
    $id = (int)($field['id'] ?? $field['attribute_id'] ?? 0);
    if (!$id) continue;
    $name = $names[$id] ?? $field['name'] ?? $field['attribute_name'] ?? [85=>'Бренд',4191=>'Описание',4389=>'Страна-изготовитель'][$id] ?? 'Ozon · характеристика №' . $id;
    if (isset($defaults[$id])) $name = 'Ozon · по умолчанию: '.$name;
    $attrs[$name] = array_values(array_unique(array_merge($attrs[$name] ?? [], mp_fact_values($field['values'] ?? []))));
  }
  foreach ($card['attributes_with_defaults'] ?? [] as $field) {
    if (!is_array($field)) continue;
    $id = (int)($field['id'] ?? 0);
    if (!$id) continue;
    $name = $names[$id] ?? 'характеристика №' . $id;
    $attrs['Ozon · по умолчанию: ' . $name] = mp_fact_values($field['values'] ?? []);
  }
  $attrs['trade-ean'] = mp_fact_values(array_merge((array)($card['barcodes'] ?? []), (array)($card['barcode'] ?? [])));
  foreach (['depth' => 'package-length', 'height' => 'package-height', 'width' => 'package-width', 'weight' => 'package-weight'] as $name => $code) {
    $unit = $name === 'weight' ? ($card['weight_unit'] ?? '') : ($card['dimension_unit'] ?? '');
    $unit = strtr((string)$unit, ['mm' => 'мм', 'cm' => 'см', 'kg' => 'кг', 'g' => 'г']);
    if ($unit && !empty($card[$name])) $attrs[$code] = product_dimension_amount($card[$name] . ' ' . $unit, PRODUCT_DIMENSIONS[$code][1]);
  }
  return $attrs;
}

/** v2 links a certificate to an Ozon SKU, not to a seller product_id. */
function mp_ozon_binding_index(array $offers): array {
  $index = ['offers'=>[], 'skus'=>[]];
  foreach ($offers as $offer => $entry) {
    $id = mp_external_id($entry['external_id'] ?? '');
    if ($id === '') continue;
    $info = $entry['payload'] ?? [];
    $skus = [$info['sku'] ?? '', $info['fbo_sku'] ?? '', $info['fbs_sku'] ?? '', $entry['listing_payload']['sku'] ?? '', $entry['attribute_sku'] ?? ''];
    foreach ($info['sources'] ?? [] as $source) $skus[] = $source['sku'] ?? '';
    $index['offers'][$offer] = ['id'=>$id, 'skus'=>[]];
    foreach ($skus as $value) {
      $sku = mp_external_id($value);
      if ($sku === '') continue;
      $index['offers'][$offer]['skus'][$sku] = true;
      $index['skus'][$sku][$id] = true;
    }
  }
  return $index;
}

function mp_ozon_binding_product(array $link, array $index): string {
  $sku = mp_external_id($link['sku'] ?? '');
  $offer = (string)($link['offer_id'] ?? '');
  $byOffer = $index['offers'][$offer] ?? null;
  $bySku = $index['skus'][$sku] ?? [];
  if ($sku === '' || count($bySku)>1) return '';
  if ($byOffer) {
    if (!isset($byOffer['skus'][$sku],$bySku[$byOffer['id']])) return '';
    return $byOffer['id'];
  }
  // Without an offer ID there must be exactly one verified SKU owner.
  return $offer === '' && count($bySku)===1 ? (string)array_key_first($bySku) : '';
}

/** A SKU is scoped to this exact Seller API response. Never match a marking row by offer_id or product_id. */
function mp_ozon_marking_by_product(string $base, array $headers, array $offers, array &$errors): array {
  $index = mp_ozon_binding_index($offers);
  $expected = $ambiguous = $owners = [];
  foreach ($index['offers'] as $offer) {
    $id = $offer['id'];
    if (isset($expected[$id])) $ambiguous[$id] = true;
    $expected[$id] = $offer['skus'];
    foreach ($offer['skus'] as $sku => $_) {
      if (count($index['skus'][$sku]) !== 1) $ambiguous[$id] = true;
      else $owners[$sku] = $id;
    }
  }
  unset($index);
  if ($ambiguous) $errors[] = 'Ozon · маркировка · неоднозначная связь SKU у товаров: '.count($ambiguous).'.';
  $eligible = array_filter($owners,static fn($id)=>!isset($ambiguous[$id]));
  $received = [];
  $requestCount = 0;
  foreach (array_chunk(array_keys($eligible), 100) as $chunk) {
    $requested = array_fill_keys($chunk,true);
    $body = ['limit'=>100,'skus'=>array_map('strval',$chunk)];
    $pages = $batch = [];
    try {
      do {
        if (isset($GLOBALS['avtom_budget'])) ($GLOBALS['avtom_budget'])();
        if ($requestCount++) usleep(200000);
        $page = mp_ozon_read($base,'/v1/product/marking/info/list',$headers,$body);
        $rows = $page['response'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) throw new RuntimeException('Нет списка сведений о маркировке.');
        foreach ($rows as $row) {
          $raw = $row['sku'] ?? null;
          $sku = is_int($raw) || is_string($raw) ? mp_external_id($raw) : '';
          if (!isset($requested[$sku]) || isset($batch[$sku])) {
            throw new RuntimeException('Получен посторонний или повторный SKU. Данные этой группы не применены.');
          }
          $batch[$sku] = mp_ozon_marking_row($row,$sku);
        }
        $cursor = $page['cursor'] ?? '';
        if ($cursor === '') break;
        if (!is_string($cursor) || !$rows || isset($pages[$cursor]) || count($pages)>=count($chunk)) {
          throw new RuntimeException('Не удалось дочитать сведения о маркировке.');
        }
        if (count($batch)===count($requested)) break;
        $pages[$cursor] = true;
        $body['cursor'] = $cursor;
      } while (true);
      foreach ($batch as $sku => $row) $received[$owners[$sku]][$sku] = $row;
    } catch (RuntimeException $error) {
      $errors[] = 'Ozon · маркировка · '.$error->getMessage();
      break;
    }
  }
  // Missing variants cannot establish codes or an exemption. Keep a known obligation for review.
  foreach ($received as $id => $rows) {
    if (count($rows)!==count($expected[$id])) {
      $rows = array_filter($rows,static fn($row)=>!empty($row['is_marking']));
      if (!$rows) { unset($received[$id]); continue; }
      $rows = array_map(static fn($row)=>['sku'=>$row['sku'],'is_marking'=>true,'partial'=>true,'gtins'=>[]], $rows);
    }
    ksort($rows,SORT_STRING);
    $received[$id] = array_values($rows);
  }
  return $received;
}

/** is_marking describes a requirement. It does not certify transmission to the state monitoring system. */
function mp_ozon_marking_row(array $row,string $sku): array {
  $out = ['sku'=>$sku,'gtins'=>[]];
  if (is_bool($row['is_marking'] ?? null)) $out['is_marking'] = $row['is_marking'];
  $statuses = $row['validation_statuses'] ?? [];
  $blocked = $row['blocked_status'] ?? 'UNSPECIFIED';
  $out['blocked_status'] = in_array($blocked,['UNSPECIFIED','ON_MARKET','HIDE_SOON','HIDDEN'],true) ? $blocked : 'UNKNOWN';
  $out['validation_statuses'] = [];
  if (!is_array($statuses) || !array_is_list($statuses)) $statuses = ['UNKNOWN'];
  foreach ($statuses as $status) {
    $out['validation_statuses'][] = in_array($status,['INN_NOT_REGISTERED','GTIN_NOT_REGISTERED','TNVED_IS_EMPTY',
      'MULTIPLE_REGISTERED_GTINS','INN_PENDING','GTIN_PENDING','UNSPECIFIED'],true) ? $status : 'UNKNOWN';
  }
  if ($statuses || !in_array($out['blocked_status'],['UNSPECIFIED','ON_MARKET'],true)) return $out;
  foreach (['tnved'=>'TNVED','okpd2'=>'OKPD2'] as $key=>$kind) {
    $raw = $row[$key] ?? '';
    if (!is_string($raw) || !preg_match('~^[0-9. ]{9,20}$~D',$raw)) continue;
    if ($value = avito_code_value($kind,$raw)) $out[$key] = $value;
  }
  if (empty($out['is_marking'])) return $out;
  $codes = [];
  foreach ((array)($row['gtins'] ?? []) as $gtin) {
    $code = $gtin['gtin'] ?? null;
    if (($gtin['validation_status'] ?? null)!=='VALID' || ($gtin['recommendation'] ?? 'UNSPECIFIED')!=='UNSPECIFIED'
        || !is_string($code) || !preg_match('~^[0-9]{14}$~D',$code)) continue;
    $codes[] = $code;
  }
  $out['gtins'] = mp_verified_gtins($codes);
  return $out;
}

function mp_ozon_add_marking(array &$facts,array $rows): void {
  if (!$rows) return;
  $facts['ozon_marking'] = $rows;
  $facts['ozon_marking_complete'] = !array_column($rows,'partial');
  if (!$facts['ozon_marking_complete']) return;
  foreach ($rows as $row) {
    if (!empty($row['validation_statuses']) || !in_array($row['blocked_status'],['UNSPECIFIED','ON_MARKET'],true)) return;
  }
  foreach (['tnved'=>'TNVED','okpd2'=>'OKPD2'] as $key=>$kind) {
    $previous = array_map(static fn($raw)=>avito_code_value($kind,(string)$raw),$facts['codes'][$kind] ?? []);
    foreach (array_unique(array_column($rows,$key)) as $value) {
      // A repeated default does not turn into a seller declaration. Keep distinct explicit values for conflict review.
      if (in_array($value,$previous,true) || in_array($value,$facts['ozon_default_codes'][$kind] ?? [],true)) continue;
      $facts['codes'][$kind][] = $value;
      $facts['ozon_marking_codes'][$kind][] = $value;
    }
  }
}

function mp_ozon_certificate_document(array $certificate,array $binding): ?array {
  $kind=match(strtolower((string)($certificate['type_code'] ?? ''))) {
    'certificate_of_conformity'=>'Certificate',
    'declaration'=>'Declaration',
    default=>'',
  };
  $record=mp_document_record((string)($certificate['certificate_number'] ?? ''),$kind,'',
    strtolower(trim((string)($certificate['status_code'] ?? ''))) ?: 'ozon:unknown',(string)($certificate['expire_date'] ?? ''));
  if (!$record) return null;
  if (!$kind) $record['kind']='';
  if (!empty($certificate['issue_date'])) $record['starts']=mp_fact_text($certificate['issue_date']);
  $status=strtolower(trim((string)($binding['status'] ?? $binding['product_status_code'] ?? '')));
  if ($status!=='approved' && $record['status']==='approved') $record['status']='link:'.($status ?: 'unknown');
  return $record;
}

function mp_ozon_certificates(string $base, array $headers, array &$payloads = [], array &$byProduct = [], array $offers = []): array {
  $failures = [];
  $index = mp_ozon_binding_index($offers);
  $legacy = false;
  $seenIds = [];
  for ($page = 1; $page <= 100; $page++) {
    $result = mp_ozon_read($base,'/v1/product/certificate/list',$headers,['page'=>$page,'page_size'=>1000])['result'] ?? [];
    if (!is_array($result['certificates'] ?? null)) throw new RuntimeException('Ozon не вернул список документов.');
    foreach ($result['certificates'] as $certificate) {
      $id = mp_external_id($certificate['certificate_id'] ?? '');
      try {
        if ($id === '') throw new RuntimeException('Документ Ozon без ID. Привязки неполные.');
        if (isset($seenIds[$id])) throw new RuntimeException('Ozon повторил документ на следующей странице.');
        $seenIds[$id] = true;
        $last = '';
        $seenProducts = []; $skipped = 0; $cursors = [];
        $expected = (int)($certificate['products_count'] ?? 0);
        for ($batch = 0; $batch < 100; $batch++) {
          $body = ['certificate_id' => (int)$id, 'limit' => 1000];
          if ($last !== '') $body['last_id'] = (int)$last;
          if (!$legacy) {
            $resultLinks = mp_ozon_read($base,'/v2/product/certificate/products/list',$headers,$body);
            // A configured local proxy may still expose only the former v1 contract.
            if ($batch === 0 && $resultLinks === [] && parse_url($base,PHP_URL_HOST) !== 'api-seller.ozon.ru') $legacy = true;
          }
          if ($legacy) $resultLinks = mp_ozon_read($base,'/v1/product/certificate/products/list',$headers,$body)['result'] ?? [];
          $links = $resultLinks[$legacy ? 'items' : 'products'] ?? null;
          $expected = max($expected, (int)($resultLinks[$legacy ? 'count' : 'total'] ?? 0));
          if (!is_array($links)) throw new RuntimeException('Ozon не вернул товарные привязки документов.');
          foreach ($links as $link) {
            $productId = $legacy ? mp_external_id($link['product_id'] ?? '') : mp_ozon_binding_product($link, $index);
            $key = $legacy ? $productId : mp_external_id($link['sku'] ?? '');
            if (!$productId || isset($seenProducts[$key])) { $skipped++; continue; }
            $seenProducts[$key] = true;
            $payloads[$productId][] = ['certificate' => $certificate, 'binding' => $link];
            if ($doc=mp_ozon_certificate_document($certificate,$link)) $byProduct[$productId][]=$doc;
          }
          if (($expected > 0 && count($seenProducts)+$skipped >= $expected) || (!$expected && count($links)<1000)) break;
          if (!$links) throw new RuntimeException('Документ Ozon №' . $id . ': получено привязок ' . count($seenProducts) . ' из ' . $expected . '.');
          $next = mp_external_id(end($links)[$legacy ? 'product_id' : 'sku'] ?? '');
          if ($next === '' || isset($cursors[$next]) || $batch === 99) throw new RuntimeException('Не удалось дочитать товары документа Ozon.');
          $cursors[$next] = true;
          $last = $next;
        }
        if ($skipped) throw new RuntimeException('Не удалось однозначно сопоставить привязки сертификата Ozon: '.$skipped.'.');
      } catch (RuntimeException $error) {
        if (in_array($error->getCode(),[401,403,429],true) || count($failures)>=5) throw $error;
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

function mp_ozon_product_details(string $base, array $headers, array $offerIds, array &$errors, ?callable $consume = null): array {
  $names = [];
  $out = [];
  $lookupAllowed = $attributesAllowed = true;
  foreach (array_chunk($offerIds, 100) as $chunk) {
    if (!$attributesAllowed) break;
    $requested = array_fill_keys($chunk, true);
    $pages = []; $last = ''; $items = [];
    try {
      do {
        $response = mp_ozon_read($base,'/v4/product/info/attributes',$headers,[
          'filter' => ['offer_id' => array_map('strval', $chunk), 'visibility' => 'ALL'], 'limit' => 100, 'last_id' => $last,
        ]);
        if (!is_array($response['result'] ?? null)) throw new RuntimeException('Ozon не вернул характеристики товаров.');
        foreach ($response['result'] as $card) {
          $offer = (string)($card['offer_id'] ?? '');
          if (!isset($requested[$offer])) continue;
          if (isset($items[$offer]) && ($items[$offer]['id'] ?? '') !== ($card['id'] ?? '')) {
            unset($items[$offer]);
            throw new RuntimeException('Ozon вернул разные ID характеристик для одного артикула.');
          }
          $items[$offer] = $card;
        }
        if (count($items) === count($requested)) break;
        $last = (string)($response['last_id'] ?? '');
        if (!$response['result'] || $last === '' || isset($pages[$last]) || count($pages) >= count($chunk)) {
          throw new RuntimeException('Неполный ответ Ozon. Получено '.count($items).' из '.count($requested).' карточек.');
        }
        $pages[$last] = true;
      } while (true);
    } catch (RuntimeException $error) {
      $errors[] = 'Ozon · характеристики: ' . $error->getMessage();
      if (in_array($error->getCode(), [401,403,429], true)) $attributesAllowed=false;
    }
    foreach ($items as $card) {
      $category = (int)($card['description_category_id'] ?? 0);
      $type = (int)($card['type_id'] ?? 0);
      $key = $category . ':' . $type;
      if ($lookupAllowed && $category && $type && !isset($names[$key])) {
        try {
          $request = ['description_category_id' => $category, 'type_id' => $type, 'language' => 'RU'];
          $fields = mp_ozon_read($base,'/v1/description-category/attribute',$headers,$request)['result'] ?? [];
          $names[$key] = array_column($fields, 'name', 'id');
          if (!$names[$key]) throw new RuntimeException('Пустой справочник характеристик. Использованы известные ID полей.');
        } catch (RuntimeException $error) {
          $names[$key] = [];
          if (in_array($error->getCode(),[401,403,429],true)) $lookupAllowed=false;
          $errors[] = 'Ozon · справочник · ' . $error->getMessage().' (категория '.$category.', тип '.$type.').'
            .($lookupAllowed?'':' До следующего импорта используем известные ID характеристик. Документы проверяем отдельно.');
        }
      }
      $offer = (string)($card['offer_id'] ?? '');
      $description = '';
      // Long annotations exceed the limit for single attribute values and must be read directly.
      foreach (mp_ozon_explicit_attributes($card) as $field) {
        $id = (int)($field['id'] ?? 0);
        if ($id !== 4191 && !in_array($names[$key][$id] ?? '', ['Аннотация','Описание'],true)) continue;
        $description = mp_card_text($field['values'][0]['value'] ?? '');
        if ($description !== '') break;
      }
      if ($offer === '') continue;
      $detail = ['card'=>$card,'attrs'=>mp_ozon_attributes($card,$names[$key] ?? []),
        'description'=>$description,'complete'=>!empty($names[$key]) && is_array($card['attributes'] ?? null)];
      if ($consume) $consume($offer,$detail);
      else $out[$offer]=$detail;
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
    $value = $param['value'] ?? $field['selected'][$param['valueId'] ?? 0] ?? '';
    if ($value !== '') $attrs[$name][] = $value;
  }
  // An offer can omit fields present in the card dictionary. Keep discrepancies for validation.
  $attrs = mp_merge_named_values($attrs, [
    'Артикул производителя' => $offer['vendorCode'] ?? [],
    'Страна производства' => $offer['manufacturerCountries'] ?? [],
  ]);
  // Only the offer's explicit barcodes may establish that a renamed SKU is the same product.
  $attrs['trade-ean'] = mp_fact_values($offer['barcodes'] ?? []);
  $codes = [];
  foreach ($offer['commodityCodes'] ?? [] as $row) {
    if (($row['type'] ?? '') === 'CUSTOMS_COMMODITY_CODE') $codes['TNVED'][] = $row['code'] ?? '';
    elseif (($row['type'] ?? '') === 'OKPD2_CODE') $codes['OKPD2'][] = $row['code'] ?? '';
    elseif (!empty($row['type'])) $attrs['Яндекс Маркет · код ' . $row['type']][] = $row['code'] ?? '';
  }
  if (empty($codes['TNVED']) && !empty($offer['customsCommodityCode'])) $codes['TNVED'] = [$offer['customsCommodityCode']];
  $docs = [];
  foreach ($offer['certificates'] ?? [] as $number) {
    if ($record = mp_document_record(mp_fact_text($number), '', '', 'listed')) $docs[] = $record;
  }
  return [$attrs, $codes, $docs];
}

function mp_ymarket_parameters(string $base, array $headers, int $category, array $needed): array {
  $result = mp_http('POST', $base . '/v2/category/' . $category . '/parameters', $headers, new stdClass)['result'] ?? [];
  if (empty($result['parameters'])) throw new RuntimeException('Пустой справочник характеристик.');
  // A single category can carry thousands of options. Retain labels and selected IDs only.
  $parameters = [];
  foreach ($result['parameters'] as $field) {
    $id = (int)($field['id'] ?? 0);
    if (!isset($needed[$id]) || empty($field['name'])) continue;
    $parameters[$id] = ['name'=>$field['name']];
    if (!$needed[$id]) continue;
    foreach ($field['values'] ?? [] as $option) {
      $valueId = (int)($option['id'] ?? 0);
      if (isset($needed[$id][$valueId],$option['value'])) $parameters[$id]['selected'][$valueId]=$option['value'];
    }
  }
  return $parameters;
}

/** Query only numbers attached to offers. Never attach the whole business registry to one SKU. */
function mp_ymarket_documents(string $base, array $headers, string $business, array $numbers, array &$errors): array {
  $out = [];
  foreach (array_chunk(array_values(array_unique($numbers)), 100) as $batch) {
    $token = ''; $seen = [];
    try {
      do {
        if (isset($seen[$token]) || count($seen)>=100) throw new RuntimeException('Не удалось дочитать документы.');
        $seen[$token] = true;
        $url = $base.'/v1/businesses/'.$business.'/offers/documents?limit=100'.($token === '' ? '' : '&pageToken='.rawurlencode($token));
        $result = mp_http('POST',$url,$headers,['documentNumbers'=>$batch])['result'] ?? [];
        if (!is_array($result['documents'] ?? null)) throw new RuntimeException('Нет списка документов.');
        foreach ($result['documents'] as $row) {
          $number = mp_fact_text($row['number'] ?? '');
          if (!in_array($number,$batch,true)) continue;
          $out[$number][] = $row;
        }
        $token = (string)($result['paging']['nextPageToken'] ?? '');
      } while ($token !== '');
    } catch (RuntimeException $e) {
      $errors[] = 'Яндекс Маркет · документы · POST /v1/businesses/{businessId}/offers/documents · '.$e->getMessage();
      break;
    }
  }
  return $out;
}

function mp_ymarket_verified_document(array $row): ?array {
  $kind = match ($row['type'] ?? '') {
    'CONFORMITY_CERTIFICATE'=>'Certificate',
    'CONFORMITY_DECLARATION'=>'Declaration',
    default=>'',
  };
  $status = (string)($row['status'] ?? '');
  $record = mp_document_record(mp_fact_text($row['number'] ?? ''), $kind, '',
    $kind && $status === 'ACTIVE' ? 'approved' : 'ymarket:'.($status ?: 'unknown'),
    mp_fact_text($row['activeToDate'] ?? ''));
  if (!$record) return null;
  if (!$kind) $record['kind'] = '';
  $record['starts'] = mp_fact_text($row['activeFromDate'] ?? '');
  return $record;
}
