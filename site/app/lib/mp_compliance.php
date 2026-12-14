<?php
if (!defined('AVTOM')) exit;

const PRODUCT_COMPLIANCE_FIELDS = [
  'compliance-certificate' => 'Номер сертификата соответствия',
  'compliance-declaration' => 'Номер декларации о соответствии',
  'compliance-marking' => 'Код маркировки',
];

/** Only named product data is retained. Seller API responses and credentials are never stored wholesale. */
function mp_fact_text($value): string {
  if (!is_scalar($value) || is_bool($value)) return '';
  return trim(html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

function mp_fact_values($values): array {
  if (!is_array($values)) $values = [$values];
  $out = [];
  if (isset($values['value']) || isset($values['text']) || isset($values['values'])) {
    return mp_fact_values($values['values'] ?? $values['value'] ?? $values['text']);
  }
  foreach ($values as $value) {
    $items = is_array($value) ? mp_fact_values($value['values'] ?? $value['value'] ?? $value['text'] ?? []) : [mp_fact_text($value)];
    foreach ($items as $item) if ($item !== '' && mb_strlen($item) <= 2000) $out[$item] = $item;
  }
  return array_values($out);
}

function mp_regulatory_kind(string $label): string {
  $key = avito_attr_key($label);
  return match (true) {
    in_array($key, ['тнвэд', 'тнвэдеаэс', 'кодтнвэд', 'кодтнвэдеаэс', 'тнвед', 'кодтнвед', 'tnved', 'tnvedcode', 'codetnved', 'tnvedcodes', 'tnvedeaes', 'кодтоваратнвэд', 'кодтоваратнвэдеаэс', 'customscommoditycode', 'hscode'], true) => 'TNVED',
    in_array($key, ['окпд2', 'окпд', 'кодокпд', 'кодокпд2', 'okpd2', 'okpd2code','okpd2codes','codeokpd2','кодтовараокпд2','окпд2код'], true) => 'OKPD2',
    in_array($key, ['certificatenumber', 'conformitycertificatenumber'], true),
    (bool)preg_match('~^(?:номер|ссылкана|url)?(?:сертификат|сертификата|сертификаты)(?:соответствия|качества)?$~uD', $key) => 'Certificate',
    in_array($key, ['declarationnumber', 'conformitydeclarationnumber'], true),
    (bool)preg_match('~^(?:номер|ссылкана|url)?деклараци[яию](?:осоответствии|соответствия)?$~uD', $key) => 'Declaration',
    in_array($key, ['кодмаркировки', 'номермаркировки', 'markingcode', 'productmarkingcode'], true) => 'Marking',
    default => '',
  };
}

function mp_document_kind(string $number): string {
  if (preg_match('~(?:^|[\s.])[ДD][\-–]|^Декларация~iu', $number)) return 'Declaration';
  if (preg_match('~(?:^|[\s.])[СC][\-–]|^Сертификат~iu', $number)) return 'Certificate';
  return '';
}

function mp_document_record(string $number, string $kind = '', string $url = '', string $status = '', string $expires = ''): ?array {
  $number = cert_clean(mp_fact_text($number));
  $url = cert_registry_url($url);
  if ($number === '' && $url === '') return null;
  if (mb_strlen($number) > 160 || str_contains($number, '://')) return null;
  if ($kind === '' && $url !== '') $kind = str_contains($url, '/rds/') ? 'Declaration' : 'Certificate';
  if ($kind === '') $kind = mp_document_kind($number);
  $numberKind = mp_document_kind($number);
  if ($numberKind && $numberKind !== $kind) $kind = '';
  return ['number' => $number, 'kind' => $kind, 'url' => $url, 'status' => $status, 'expires' => $expires];
}

/** Public numbers come from the same document validation used for Avito. */
function product_public_documents(array $product): array {
  $knownUrls = [];
  foreach (avito_product_sources($product) as $facts) foreach ($facts['documents'] ?? [] as $document) {
    $key = cert_number_key($document['number'] ?? '');
    $url = cert_registry_url($document['url'] ?? '');
    if ($key !== '' && $url !== '') $knownUrls[$key][$url] = true;
  }
  $documents = [];
  $manualUrl = product_certificate_url($product);
  $manualNumber = cert_number_key($product['cert_no'] ?? '');
  foreach (avito_documents($product) as $kind => $values) foreach (explode(', ', $values) as $number) {
    $key = cert_number_key($number);
    $links = $knownUrls[$key] ?? [];
    $url = $key === $manualNumber && $manualUrl ? $manualUrl : (count($links) === 1 ? array_key_first($links) : '');
    $documents[] = [
      'label' => $kind === 'Certificate' ? 'Номер сертификата соответствия' : 'Номер декларации о соответствии',
      'number' => $number, 'url' => $url,
    ];
  }
  return $documents;
}

function mp_source_label(string $market): string {
  return ['wb' => 'Wildberries', 'ozon' => 'Ozon', 'ymarket' => 'Яндекс Маркет'][$market] ?? $market;
}

/** These are explicit labels, never numbers inferred from unlabelled text. */
function mp_labelled_product_fields(string $description): array {
  $plain = preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~iu', "\n", $description);
  $plain = html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $out = [];
  foreach (preg_split('~\R~u', $plain) ?: [] as $line) {
    if (!preg_match('~^\s*[-*•\s]*([^:：=]{2,100})[:：=]\s*(.{1,500})$~uD', $line, $match)) continue;
    $label = trim($match[1], " *\t");
    if (mp_regulatory_kind($label) || avito_oem_kind($label)) $out[$label][] = trim($match[2], " *\t");
  }
  return $out;
}

function mp_merge_named_values(array $attributes, array $new): array {
  foreach ($new as $name => $values) $attributes[$name] = array_values(array_unique(array_merge(mp_fact_values($attributes[$name] ?? []), mp_fact_values($values))));
  return $attributes;
}

function mp_structured_product_attributes(array $card, int $depth=0): array {
  $out=[];
  // Only traverse sections of this specific product, never recommendations or other offers.
  foreach ($card as $key=>$value) {
    if (is_array($value) && $depth<5 && (is_int($key) || in_array($key,[
      'classification','classifications','compliance','certification','codes','commodityCodes',
      'attributes','characteristics','parameterValues','customs','productCodes'
    ],true))) {
      $out=mp_merge_named_values($out,mp_structured_product_attributes($value,$depth+1));
    }
    if (is_array($value) && (is_int($key) || isset($value['type'],$value['code']))) {
      $key=$value['type']??$value['name']??$value['label']??'';
      $value=$value['code']??$value['values']??$value['value']??$value['text']??'';
    }
    if (!is_string($key) || (!mp_regulatory_kind($key) && !avito_oem_kind($key))) continue;
    if (is_array($value) && isset($value['code'])) $value=$value['code'];
    $out=mp_merge_named_values($out,[$key=>$value]);
  }
  return $out;
}

function mp_wb_documents(array $card): array {
  $items = $card['documents']['items'] ?? null;
  if (!is_array($items)) return mp_structured_documents($card);
  unset($card['documents']);
  $docs=mp_structured_documents($card);
  foreach ($items as $item) {
    $type=(string)($item['type'] ?? '');
    if (!ctype_digit($type)) {
      $docs=array_merge($docs,mp_structured_documents(['documents'=>[$item]]));
      continue;
    }
    $kind=['1'=>'Certificate','2'=>'Declaration'][$type] ?? '';
    if (!$kind) continue;
    $verdict=$item['verdict'] ?? [];
    $passed=($verdict['verified'] ?? true) === true && ($verdict['status'] ?? 1) === 1
      && (isset($verdict['verified']) || isset($verdict['status']));
    $doc=mp_document_record(mp_fact_text($item['number'] ?? ''),$kind,'',$passed?'approved':'wb:unverified',
      !empty($item['isEndless']) ? '' : mp_fact_text($item['endDate'] ?? ''));
    if ($doc) $docs[]=$doc+['starts'=>mp_fact_text($item['startDate'] ?? '')];
  }
  return $docs;
}

function mp_structured_documents(array $card): array {
  $documents = [];
  foreach (['compliance','certification'] as $container) {
    if (isset($card[$container]) && is_array($card[$container])) $documents = array_merge($documents, mp_structured_documents($card[$container]));
  }
  foreach (['certificates' => '', 'declarations' => 'Declaration', 'certificate' => 'Certificate', 'declaration' => 'Declaration', 'documents' => ''] as $key => $type) {
    $value = $card[$key] ?? [];
    if (is_array($value) && isset($value['items']) && is_array($value['items'])) $value = $value['items'];
    $items = is_array($value) && array_is_list($value) ? $value : [$value];
    foreach ($items as $item) {
      $row = is_array($item) ? $item : ['number' => $item];
      $kind = match (avito_attr_key((string)($row['type'] ?? $row['type_code'] ?? $row['documentType'] ?? $row['document_type'] ?? ''))) {
        'certificate', 'certificateofconformity', 'сертификат', 'сертификатсоответствия' => 'Certificate',
        'declaration', 'declarationofconformity', 'декларация', 'декларацияосоответствии' => 'Declaration',
        '' => $type,
        default => '',
      };
      $record = mp_document_record(
        mp_fact_text($row['number'] ?? $row['certificate_number'] ?? $row['certificateNumber'] ?? $row['declarationNumber'] ?? $row['declaration_number'] ?? $row['documentNumber'] ?? $row['document_number'] ?? ''),
        $kind, mp_fact_text($row['url'] ?? $row['registryUrl'] ?? $row['link_to_registry'] ?? ''),
        mp_fact_text($row['status'] ?? $row['status_code'] ?? $row['statusCode'] ?? ''),
        mp_fact_text($row['expire_date'] ?? $row['expireDate'] ?? $row['validUntil'] ?? $row['expired_date'] ?? $row['valid_until'] ?? '')
      );
      if ($record) $documents[] = $record;
    }
  }
  foreach (['certificateNumber' => 'Certificate', 'certificate_number' => 'Certificate', 'declarationNumber' => 'Declaration', 'declaration_number' => 'Declaration'] as $key => $type) {
    if ($record = mp_document_record(mp_fact_text($card[$key] ?? ''), $type)) $documents[] = $record;
  }
  return $documents;
}

/** Preserve product payloads, with authentication material removed from properties and signed URLs. */
function mp_clean_product_payload(array $payload): array {
  $out = [];
  foreach ($payload as $key => $value) {
    $field = strtolower(preg_replace('~[^a-zA-Z]~', '', (string)$key));
    if (in_array($field, ['authorization', 'apikey', 'clientsecret', 'accesstoken', 'refreshtoken', 'token', 'password', 'secret', 'credentials', 'cookie', 'setcookie'], true)) continue;
    if (is_array($value)) $value = mp_clean_product_payload($value);
    elseif (is_string($value) && preg_match('~^https?://~i', $value)) {
      if (parse_url($value, PHP_URL_USER) !== null || preg_match('~[?&](?:token|access_token|auth|api_key|x-amz-[^=]+|signature|sig|key-pair-id|policy)=~i', $value)) {
        $parts = parse_url($value);
        $value = isset($parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . ($parts['path'] ?? '') : '';
      }
    }
    $out[$key] = $value;
  }
  if (!array_is_list($out)) ksort($out);
  return $out;
}

function mp_save_product_payloads(int $id, string $market, string $externalId, array $sections): void {
  if ($externalId === '') return;
  foreach ($sections as $section => $payload) {
    if (!is_array($payload)) continue;
    $json = json_encode(mp_clean_product_payload($payload), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    if (strlen($json) > 2_000_000) {
      log_err($market . ' · товар ' . $id . ': раздел ответа API слишком велик для сохранения.');
      continue;
    }
    q('INSERT INTO mp_product_payloads (product_id,market,external_id,section,payload,fetched_at) VALUES (?,?,?,?,?,?)
      ON CONFLICT(product_id,market,section) DO UPDATE SET external_id=excluded.external_id,payload=excluded.payload,fetched_at=excluded.fetched_at',
      [$id, $market, $externalId, $section, $json, now()]);
    if ($section === 'certificates') {
      q("DELETE FROM mp_product_payloads WHERE product_id=? AND market=? AND external_id=? AND section='certificates_partial'", [$id, $market, $externalId]);
    }
  }
}

function mp_pending_card_sections(string $market, string $id): array {
  $stored = q_val('SELECT payload FROM mp_pending_cards WHERE market=? AND external_id=?', [$market, $id]);
  return $stored ? (json_decode($stored, true)['sections'] ?? []) : [];
}

/** Preserve an unlinked seller card for inspection without attaching it to a site product. */
function mp_save_pending_card(string $market, string $id, string $sku, array $sections): void {
  if ($id === '') throw new DomainException('API не вернул ID предложения.');
  $hasCompleteCertificates = array_key_exists('certificates', $sections);
  $sections = array_replace(mp_pending_card_sections($market, $id), mp_clean_product_payload($sections));
  if ($hasCompleteCertificates) unset($sections['certificates_partial']);
  $payload = json_encode(['sku' => $sku, 'sections' => $sections], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
  if (strlen($payload) > 8_000_000) throw new DomainException('Ответ площадки слишком большой для сохранения предложения.');
  q('INSERT INTO mp_pending_cards (market,external_id,payload,fetched_at) VALUES (?,?,?,?)
    ON CONFLICT(market,external_id) DO UPDATE SET payload=excluded.payload,fetched_at=excluded.fetched_at', [$market, $id, $payload, now()]);
}

function mp_product_payloads(int $id, ?string $market = null): array {
  $params = [$id];
  if ($market !== null) $params[] = $market;
  $out = [];
  foreach (q_all('SELECT p.* FROM mp_product_payloads p JOIN mp_product_ids i
    ON i.product_id=p.product_id AND i.market=p.market AND i.external_id=p.external_id AND i.retired=0
    WHERE p.product_id=?' . ($market === null ? '' : ' AND p.market=?') . ' ORDER BY p.market,p.section', $params) as $row) {
    $out[$row['market']][$row['section']] = ['fetched_at' => $row['fetched_at'], 'data' => json_decode($row['payload'], true)];
  }
  return $out;
}

function mp_merge_documents(array $older, array $newer): array {
  $docs = [];
  foreach (array_merge($older, $newer) as $doc) {
    $id = cert_number_key($doc['number'] ?? '') ?: (string)($doc['url'] ?? '');
    if ($id === '') continue;
    $prior = $docs[$id] ?? [];
    // A card label cannot override the status read from the document API.
    if (!empty($prior['status']) && in_array($doc['status'] ?? '', ['', 'listed'], true)) continue;
    // A bare duplicate in the description must not strip a known expiry or registry URL.
    foreach (['starts', 'expires', 'url'] as $field) {
      if (empty($doc[$field]) && !empty($prior[$field])) $doc[$field] = $prior[$field];
    }
    $docs[$id] = $doc;
  }
  return array_values($docs);
}

function mp_product_facts(array $attributes, array $codes = [], array $documents = []): array {
  $clean = [];
  foreach ($attributes as $label => $raw) {
    $label = mp_fact_text($label);
    if ($label === '' || mb_strlen($label) > 200) continue;
    $values = mp_fact_values($raw);
    if (!$values) continue;
    $clean[$label] = array_values(array_unique(array_merge($clean[$label] ?? [], $values)));
    $kind = mp_regulatory_kind($label);
    if (in_array($kind, ['TNVED', 'OKPD2'], true)) $codes[$kind] = array_merge((array)($codes[$kind] ?? []), $values);
    if (in_array($kind, ['Certificate', 'Declaration'], true)) {
      foreach ($values as $value) {
        $url = cert_registry_url($value);
        $record = mp_document_record($url ? '' : $value, $kind, $url);
        if ($record) $documents[] = $record;
      }
    }
  }
  ksort($clean);
  $documents = mp_merge_documents([], $documents);
  return [
    'attributes' => $clean,
    'codes' => ['TNVED' => mp_fact_values($codes['TNVED'] ?? []), 'OKPD2' => mp_fact_values($codes['OKPD2'] ?? [])],
    'documents' => $documents,
  ];
}

function mp_save_product_facts(int $id, string $market, string $externalId, array $facts, bool $documentsComplete = true, bool $attributesComplete = true): bool {
  if ($externalId === '') return false;
  $previous = q_one('SELECT external_id, payload FROM mp_product_content WHERE product_id=? AND market=?', [$id, $market]);
  if (($previous['external_id'] ?? '') === $externalId && (!$documentsComplete || !$attributesComplete)) {
    $previousFacts = json_decode($previous['payload'], true);
    if (!$documentsComplete) $facts['documents'] = mp_merge_documents($previousFacts['documents'] ?? [], $facts['documents']);
    if (!$attributesComplete) {
      $facts['attributes'] += $previousFacts['attributes'] ?? [];
      foreach ($facts['codes'] as $code => $values) if (!$values) $facts['codes'][$code] = $previousFacts['codes'][$code] ?? [];
    }
  }
  $facts['attributes_complete'] = $attributesComplete;
  $facts['documents_complete'] = $documentsComplete;
  $payload = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
  if (strlen($payload) > 2_000_000) throw new DomainException('Ответ площадки слишком большой для сохранения карточки.');
  q('INSERT INTO mp_product_content (product_id, market, external_id, payload, fetched_at) VALUES (?,?,?,?,?)
    ON CONFLICT(product_id,market) DO UPDATE SET external_id=excluded.external_id, payload=excluded.payload, fetched_at=excluded.fetched_at',
    [$id, $market, $externalId, $payload, now()]);
  return ($previous['payload'] ?? null) !== $payload || ($previous['external_id'] ?? null) !== $externalId;
}

// Ozon Seller v4 returns numeric attribute IDs even when the category dictionary is unavailable.
// Read only explicit values, never dictionary_value_id, defaults, other products or unlabelled text.
function mp_ozon_classifications(array $attributes): array {
  $codes = [];
  foreach ($attributes as $field) {
    $kind = [22232=>'TNVED',23541=>'OKPD2'][(int)($field['id'] ?? $field['attribute_id'] ?? 0)] ?? null;
    if (!$kind) continue;
    foreach (mp_fact_values($field['values'] ?? []) as $raw) {
      $value = avito_code_value($kind, $raw);
      if ($value !== '' && $value !== 'Не требуется') $codes[$kind][] = $value;
    }
  }
  return $codes;
}

function mp_product_sources(?array $ids = null): array {
  if ($ids === []) return [];
  $where = $ids === null ? '' : ' WHERE c.product_id IN (' . implode(',', array_map('intval', $ids)) . ')';
  $out = [];
  $saved = "CASE WHEN c.market='ozon' AND NOT coalesce(json_extract(c.payload,'$.attributes_complete'),0)
    THEN (SELECT json_extract(a.payload,'$.attributes') FROM mp_product_payloads a
      WHERE a.product_id=c.product_id AND a.market=c.market AND a.section='attributes'
      AND a.external_id=c.external_id AND CAST(json_extract(a.payload,'$.id') AS TEXT)=c.external_id) END";
  foreach (q_all('SELECT c.*, i.offer_code, '.$saved.' AS saved_attrs, EXISTS(SELECT 1 FROM mp_product_payloads r WHERE r.product_id=c.product_id AND r.market=c.market AND r.external_id=c.external_id) AS payload_sections
    FROM mp_product_content c JOIN mp_product_ids i
    ON i.product_id=c.product_id AND i.market=c.market AND i.external_id=c.external_id AND i.retired=0' . $where . ' ORDER BY c.market') as $row) {
    $facts = json_decode($row['payload'], true);
    if (is_array($facts) && !empty($row['saved_attrs'])) {
      foreach (mp_ozon_classifications(json_decode($row['saved_attrs'],true) ?: []) as $kind=>$values) {
        if (empty($facts['codes'][$kind])) $facts['codes'][$kind] = array_values(array_unique($values));
      }
    }
    if (is_array($facts)) $out[(int)$row['product_id']][$row['market']] = $facts + ['fetched_at' => $row['fetched_at'], 'payload_sections' => (int)$row['payload_sections'], 'offer_code' => $row['offer_code']];
  }
  return $out;
}
