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
  $out = [];
  foreach ((array)$values as $value) {
    $text = mp_fact_text(is_array($value) ? ($value['value'] ?? null) : $value);
    if ($text !== '' && mb_strlen($text) <= 2000) $out[$text] = $text;
  }
  return array_values($out);
}

function mp_regulatory_kind(string $label): string {
  $key = avito_attr_key($label);
  return match (true) {
    in_array($key, ['тнвэд', 'тнвэдеаэс', 'кодтнвэд', 'кодтнвэдеаэс', 'tnved', 'customscommoditycode'], true) => 'TNVED',
    in_array($key, ['окпд2', 'кодокпд2', 'okpd2'], true) => 'OKPD2',
    (bool)preg_match('~^(?:номер|ссылкана|url)?(?:сертификат|сертификата|сертификаты)(?:соответствия|качества)?$~uD', $key) => 'Certificate',
    (bool)preg_match('~^(?:номер|ссылкана|url)?деклараци[яию](?:осоответствии|соответствия)?$~uD', $key) => 'Declaration',
    in_array($key, ['кодмаркировки', 'номермаркировки'], true) => 'Marking',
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
  $documents = array_values(array_unique($documents, SORT_REGULAR));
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
    if (!$documentsComplete) $facts['documents'] = array_values(array_unique(array_merge($facts['documents'], $previousFacts['documents'] ?? []), SORT_REGULAR));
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

function mp_product_sources(?array $ids = null): array {
  if ($ids === []) return [];
  $where = $ids === null ? '' : ' WHERE c.product_id IN (' . implode(',', array_map('intval', $ids)) . ')';
  $out = [];
  foreach (q_all('SELECT c.* FROM mp_product_content c JOIN mp_product_ids i
    ON i.product_id=c.product_id AND i.market=c.market AND i.external_id=c.external_id AND i.retired=0' . $where . ' ORDER BY c.market') as $row) {
    $facts = json_decode($row['payload'], true);
    if (is_array($facts)) $out[(int)$row['product_id']][$row['market']] = $facts + ['fetched_at' => $row['fetched_at']];
  }
  return $out;
}
